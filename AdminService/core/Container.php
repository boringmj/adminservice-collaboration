<?php

namespace AdminService;

use Closure;
use ReflectionClass;
use ReflectionParameter;
use base\Attribute\Scene as SceneAttribute;
use base\ConfigInterface;
use base\ExecutionFlow;
use base\Request;
use ReflectionException;
use AdminService\Dto\RequestDtoHydrator;
use AdminService\Exception;
use AdminService\exception\CircularDependencyException;
use AdminService\exception\ClassUnavailableException;

use function array_key_exists;
use function array_key_last;
use function array_merge;
use function array_pop;
use function array_unique;
use function class_exists;
use function implode;
use function in_array;
use function interface_exists;
use function is_array;
use function is_int;
use function is_object;
use function is_string;
use function preg_match;
use function spl_object_id;

/**
 * 容器实现
 *
 * - 实例表按容器隔离; 请求级容器由 `fork()` 派生, 实例查找会回落父容器
 * - 绑定 / 别名 / 单例表 / 闭包工厂表及缓存标记在 `fork()` 时复制, 之后父容器的变更不回溯; 显式登记的实例对象仍共享
 * - 闭包工厂缓存只在所属容器内生效, 子容器不回退祖先缓存; 反射缓存由派生容器共享; 内核组件以回调方式取得解析能力, 不反向依赖容器
 *
 * @access public
 * @package AdminService
 * @version 2.0.0
 */
final class Container implements \base\Container {

    /**
     * 父容器(请求级容器 fork 自应用级容器)
     *
     * - 实例查找: 先查自身, 未命中再查父容器
     * - 绑定 / 别名 / 单例表 / 闭包工厂表及缓存标记: fork 时复制, 不随父容器后续变更
     * - `instance()` **只写自身**, 因此请求级容器不会污染应用级
     *
     * @var Container|null
     */
    private ?Container $parent=null;

    /**
     * 各执行流的构建栈
     *
     * - 键为 `base\ExecutionFlow::key()`, 值是该执行流当前的构建标识
     * - 参数解析器回调与嵌套公共入口据此解析依赖; 顶层调用为空数组
     *
     * @var array<string,array<int,string>>
     */
    private array $build_stacks=array();

    /**
     * 各执行流的根构建回滚日志
     *
     * - 键为 `base\ExecutionFlow::key()`, 值是该执行流本轮根构建触碰过的键及其旧状态(每键只记一次)
     * - 根构建失败时只回滚日志内的键; 并发执行流各自登记的实例互不受回滚影响
     * - 表名与实例属性一一对应: container / resolved_container / factory_singleton_class / factory_cache_entries
     *
     * @var array<string,array<string,array<string,array{exists:bool,value:mixed}>>>
     */
    private array $build_journals=array();

    /**
     * 对象实例容器
     * @var array<string,object>
     */
    private array $container=array();

    /**
     * 自动解析 / 缓存生成的实例标记(名称 → true)
     *
     * - `instance()` 显式登记会清除标记; 重新绑定时只清理这些自动缓存
     * @var array<string,true>
     */
    private array $resolved_container=array();

    /**
     * 当前容器本地绑定名(用于覆盖父容器已登记实例)
     *
     * - 子容器重新绑定同名服务时, 应优先使用本地绑定, 而不是父容器旧实例
     * - 不随 `fork()` 复制: 子容器仍应优先读取父容器的已登记实例
     * @var array<string,true>
     */
    private array $local_bindings=array();

    /**
     * 未被实例化的类容器(绑定表: 抽象名 → 实现类)
     * @var array<string,class-string>
     */
    private array $class_container=array();

    /**
     * 别名表(与绑定分表: 名字 → 名字)
     * @var array<string,string>
     */
    private array $alias_container=array();

    /**
     * 单例表(抽象名 → 真实类名)
     * @var array<string,class-string>
     */
    private array $singleton_container=array();

    /**
     * 闭包工厂表(抽象名 → 工厂)
     * @var array<string,Closure(Container):object>
     */
    private array $factory_container=array();

    /**
     * 闭包工厂缓存标记(抽象名 → true)
     * @var array<string,true>
     */
    private array $factory_cached=array();

    /**
     * 由闭包工厂缓存写入实例表的条目(实例表键名 → true)
     *
     * - 子容器不回落祖先的这些条目; 显式 `instance()` 或类路径覆盖后清除
     * - 不随 `fork()` 复制: 子容器只标记自身缓存的闭包实例
     * @var array<string,true>
     */
    private array $factory_cache_entries=array();

    /**
     * 单例闭包标记(抽象名 → true)
     * @var array<string,true>
     */
    private array $factory_singleton=array();

    /**
     * 单例闭包首次解析出的真实类名(抽象名 → 类名)
     *
     * 用于在重新绑定时清理旧实现类上的自动缓存。
     * @var array<string,class-string>
     */
    private array $factory_singleton_class=array();

    /**
     * 单契约绑定约束缓存(契约名 → 约束数组, 空数组表示无约束)
     *
     * - 只依赖当前容器的绑定 / 别名 / 闭包工厂表, 不缓存候选实例的接受结果
     * - 绑定 / 别名 / 闭包工厂变更时清空; `fork()` 复制快照; `reset()` 保留
     * @var array<string,array<string,class-string|null>>
     */
    private array $binding_constraint_cache=array();

    /**
     * 名称解析结果缓存(原名 → 解析后的真实类名)
     *
     * - 只依赖当前容器的绑定 / 别名表; 绑定 / 别名 / 闭包工厂变更时清空
     * - `fork()` 复制快照; `reset()` 保留
     * @var array<string,string>
     */
    private array $resolve_cache=array();

    /**
     * 反射缓存(实例状态)
     * @var ReflectionCache
     */
    private ReflectionCache $reflections;

    /**
     * 容器反射元数据缓存
     * @var ContainerMetadata
     */
    private ContainerMetadata $metadata;

    /**
     * 是否延迟到请求结束统一落盘容器元数据
     * @var bool
     */
    private bool $defer_metadata_flush=false;

    /**
     * 参数解析器(参数合并 / 类型校验 / 类型转换 / 类型标准化)
     * @var ArgumentResolver
     */
    private ArgumentResolver $arguments;

    /**
     * 类查找器(可实例化子类 / 实现类)
     * @var ClassFinder
     */
    private ClassFinder $classes;

    /**
     * 自动装配器(三路装配: 属性 / Setter / 初始化方法)
     * @var Autowire
     */
    private Autowire $autowire;

    /**
     * 契约解析器(已登记实例 / 交叉类型 / 请求 DTO 类型)
     * @var ContractResolver
     */
    private ContractResolver $contracts;

    /**
     * 构造方法
     *
     * - 内核组件(反射缓存 / 参数解析器 / 类查找器 / 装配器 / 契约解析器)都是实例对象; 依赖方向为 容器 → 组件(单向)
     * - 组件需要的"类名解析""按类型取实例"能力由容器以回调回填, 避免组件反向依赖容器
     *
     * @access public
     * @param ReflectionCache|null $reflections 反射缓存(请求级容器与父容器共享同一份缓存)
     */
    public function __construct(?ReflectionCache $reflections=null) {
        $this->reflections=$reflections??new ReflectionCache();
        $this->metadata=new ContainerMetadata($this->reflections);
        $this->arguments=new ArgumentResolver($this->reflections,$this->metadata);
        $this->classes=new ClassFinder($this->reflections);
        $this->autowire=new Autowire($this->reflections,$this->metadata);
        $this->contracts=new ContractResolver($this->reflections);
        $this->contracts->setClassResolver($this->resolve(...));
        $this->contracts->setInstanceFinder($this->findInstance(...));
        $this->contracts->setMatchingInstanceFinder($this->findFirstInstance(...));
        $this->contracts->setInstanceAcceptor($this->acceptsBindingConstraints(...));
        $this->contracts->setFactoryBuilder($this->buildFactoryBinding(...));
        // 装配器: 类名解析 + 按类名装配实例 + 参数解析(初始化方法注入) + 代理创建(注入容器)
        $this->autowire->setArgumentResolver($this->arguments);
        // 参数解析器: 配置项取值(接到"容器里登记的配置实例"; 组件因此既不依赖配置实现, 也不依赖配置门面)
        // - 只认**已登记**的实例(不构建类), 且按契约名与"别名解析后的实现类名"都查一遍(`ContractResolver::getBoundInstance()`):
        //   实例是按实现类名登记的, 直接查契约名会漏(那会让 `#[Config]` 静默退回默认值)
        // - 别名只是"契约名 → 实现类名"的快捷方式, 不是唯一入口: 别名缺失时再找可实例化实现类,
        //   并取它**已登记**的实例。这样 `app.alias` 漏配不会让 `#[Config]` 悄悄变成默认值。
        // - 仍查不到时回落默认值(而不是抛): 引导期就会走到这里, 抛异常会把真正的错误盖掉;
        //   裸容器(没有任何配置实例)保持"给默认值"的既有语义。
        $this->arguments->setValueResolver(function(string $key,mixed $default=null): mixed {
            $config=$this->contracts->getBoundInstance(array(ConfigInterface::class));
            if($config===null)
                $config=$this->contracts->findBoundImplementation(ConfigInterface::class);
            if($config===null) {
                $real_class=$this->classes->getFirstInstantiableClass(array(ConfigInterface::class));
                if($real_class!==null)
                    $config=$this->findInstance($real_class);
            }
            return $config instanceof ConfigInterface?$config->get($key,$default):$default;
        });
        $this->autowire->setProxyResolver(function(string $class,array $args=array()): DynamicProxy {
            $proxy=new DynamicProxy($class,...$args);
            $proxy->setContainer($this);
            return $proxy;
        });
        $this->autowire->setClassResolver(function(string $class): string {
            return $this->resolve($class);
        });
        $this->autowire->setInstanceResolver(function(string $class,bool $is_force=false,array &$flags=array()): object {
            return $this->makeInternal($class,$is_force,$flags);
        });
        // 属性/Setter 与构造参数共用“已登记实例优先、再逐分支尝试可实例化类型”的规则
        // 分支失败(装配异常 / 循环依赖 / 类不可用 / 反射 / 参数不足)时尝试下一分支;
        // 全部分支失败时原样抛出首个失败原因(保持 CircularDependencyException 的异常类型)
        $this->autowire->setTypeResolver(function(array $types,array &$flags): ?object {
            $bound=$this->contracts->getBoundInstance($types);
            if($bound!==null)
                return $bound;
            $first_failure=null;
            foreach($types as $type) {
                if($type===''||$type==='NULL'||$type==='mixed')
                    continue;
                try {
                    $real_class=$this->classes->getFirstInstantiableClass(array($type));
                    if($real_class===null)
                        continue;
                    return $this->makeInternal($real_class,false,$flags);
                } catch(Exception|ReflectionException|\ArgumentCountError $e) {
                    $first_failure??=$e;
                    continue;
                }
            }
            if($first_failure!==null)
                throw $first_failure;
            return null;
        });
        // 类查找器: 别名与绑定解析
        $this->classes->setClassResolver(function(string $class): string {
            return $this->resolve($class);
        });
        // 参数解析器: 按类型解析出实例(先看容器里已有的实例, 再逐分支尝试可实例化的类交给容器装配)
        // 构造参数与初始化方法参数沿用当前执行流的构建栈
        $this->arguments->setInstanceResolver(function(array $types,?ReflectionParameter $param=null): ?object {
            $bound=$this->contracts->getBoundInstance($types);
            if($bound!==null)
                return $bound;
            $first_failure=null;
            foreach($types as $type) {
                if($type===''||$type==='NULL'||$type==='mixed')
                    continue;
                try {
                    $real_class=$this->classes->getFirstInstantiableClass(array($type));
                    if($real_class===null)
                        continue;
                    $key=ExecutionFlow::key();
                    $stack=&$this->currentBuildStack($key);
                    // 可选的自引用参数交给参数解析器取默认值 / null, 不生成裸实例
                    if(in_array($real_class,$stack,true)
                        &&$param!==null
                        &&($param->isDefaultValueAvailable()||$param->allowsNull()))
                        return null;
                    return $this->makeInternal($real_class,false,$stack,$key);
                } catch(Exception|ReflectionException|\ArgumentCountError $e) {
                    $first_failure??=$e;
                    continue;
                }
            }
            if($first_failure!==null)
                throw $first_failure;
            return null;
        });
        // 非共享注入: 跳过已登记实例与闭包绑定, 每次构建新对象(根对象不登记)
        $this->arguments->setNonSharedResolver(function(array $types): ?object {
            return $this->buildNonShared($types);
        });
        $this->autowire->setNonSharedResolver(function(array $types): ?object {
            return $this->buildNonShared($types);
        });
        // 初始化方法在根构建收尾执行, 延迟与初始化队列由容器统一刷新
        $this->autowire->setExternalFlush(true);
        // 延迟 Setter 方法体与初始化方法执行期间把对象类名压入构建栈, 方法内的容器调用保持嵌套语义
        $this->autowire->setFrameResolver(function(string $class): ?Closure {
            return $this->pushBuildFrame($class);
        });
        // 请求 DTO 装配: 形参类型实现 `base\Dto\RequestDtoInterface` 时从当前请求数据构造, 不再走自动装配
        $this->arguments->setDtoResolver(function(array $types,?ReflectionParameter $param=null): ?object {
            $dto_interface_type=null;
            foreach($types as $type) {
                if($type===''||$type==='NULL'||$type==='mixed')
                    continue;
                $dto_class=$this->contracts->resolveRequestDtoClass((string)$type,$dto_interface_type);
                if($dto_class===null)
                    continue;
                if($param!==null&&NonSharedResolver::forParameter($param))
                    throw new Exception(
                        'Parameter "'.$param->getName().'" annotated with NonShared cannot use request DTO injection.'
                    );
                $request=$this->contracts->getBoundInstance(array(Request::class));
                if(!$request instanceof Request)
                    throw new Exception('Request DTO "'.$dto_class.'" requires an active request.');
                $config=$this->contracts->getBoundInstance(array(ConfigInterface::class));
                $raw_depth=$config instanceof ConfigInterface
                    ?$config->get('request.default.dto.max_depth',8)
                    :8;
                if(is_int($raw_depth))
                    $max_depth=$raw_depth;
                elseif(is_string($raw_depth)&&preg_match('/^\d+$/',$raw_depth)===1)
                    $max_depth=(int)$raw_depth;
                else
                    $max_depth=null;
                if($max_depth===null||$max_depth<1)
                    throw new Exception(
                        'Config "request.default.dto.max_depth" must be an integer greater than or equal to 1.'
                    );
                $scene=null;
                if($param!==null) {
                    $attributes=$param->getAttributes(SceneAttribute::class);
                    if($attributes!==array())
                        $scene=$attributes[0]->newInstance()->getName();
                }
                return (new RequestDtoHydrator(
                    $request,
                    $this->arguments,
                    $this->metadata,
                    $this->reflections,
                    $max_depth
                ))->hydrate($dto_class,null,'',0,$scene);
            }
            if($dto_interface_type!==null)
                throw new Exception('Request DTO "'.$dto_interface_type.'" must be a concrete class.');
            return null;
        });
        // 容器自身登记: 按契约 `base\Container` 或按实现类名都能取到"当前容器"
        // (控制器/路由基类按契约依赖它)
        $this->container[\base\Container::class]=$this;
        $this->container[static::class]=$this;
    }

    /**
     * 延迟容器元数据落盘
     *
     * - 请求级容器在请求处理期间调用, 结束时用 flushMetadata() 统一落盘
     *
     * @access public
     * @param bool $defer 是否延迟
     * @return void
     */
    public function deferMetadataFlush(bool $defer=true): void {
        $this->defer_metadata_flush=$defer;
    }

    /**
     * 立即落盘容器元数据
     *
     * - 结束延迟模式并写入尚未落盘的元数据
     *
     * @access public
     * @return bool 是否成功落盘(无脏数据也算成功)
     */
    public function flushMetadata(): bool {
        $this->defer_metadata_flush=false;
        return $this->metadata->flush();
    }

    /**
     * 根构建结束后批量落盘容器反射元数据
     *
     * - 嵌套构建不落盘, 避免同一次对象图构建中反复重写整份缓存
     * - 延迟模式下只保留 dirty, 由 flushMetadata() 统一落盘
     *
     * @access private
     * @param string $key 执行流标识
     * @return void
     */
    private function flushMetadataIfRoot(string $key): void {
        if($this->buildStack($key)!==array()||$this->defer_metadata_flush)
            return;
        $this->metadata->flush();
    }

    /**
     * 刷新抽象类或接口名上的实例登记
     *
     * - 仅 `fresh()` 且原抽象名已有登记时使用
     * - 写入当前容器, 子容器会覆盖父容器的同名实例
     *
     * @access private
     * @param string $name 抽象类或接口名
     * @param object $object 新实例
     * @param object|null $bound 原登记实例
     * @param bool $is_force 是否强制新建
     * @param string $key 执行流标识
     * @return void
     */
    private function refreshAbstractRegistration(string $name,object $object,?object $bound,bool $is_force,string $key): void {
        if(!$is_force||$bound===null)
            return;
        $this->buildSet($name,$object,$key);
        $this->refreshSelfRegistration($name,$object,$is_force,$key);
    }

    /**
     * 同步容器自身的两个登记键
     *
     * - 仅 `fresh()` 重建当前容器对象时使用
     * - 不依赖登记实例是否仍是当前容器: 连续 `fresh()` 时两个键都要指向最新容器
     *
     * @access private
     * @param string $name 对象名
     * @param object $object 新实例
     * @param bool $is_force 是否强制新建
     * @param string $key 执行流标识
     * @return void
     */
    private function refreshSelfRegistration(string $name,object $object,bool $is_force,string $key): void {
        if(!$is_force)
            return;
        if($name!==static::class&&$name!==\base\Container::class)
            return;
        $this->journalOld('container',\base\Container::class,$key);
        $this->journalOld('container',static::class,$key);
        $this->container[\base\Container::class]=$object;
        $this->container[static::class]=$object;
    }

    /**
     * 按名称取"已登记的实例"(先自身, 再父容器)
     *
     * - 请求级容器因此能看到应用级登记的对象(如配置、日志、数据库);`instance()` 只写自身
     * - 不把父容器的实例复制到自身: 父容器换实例后请求级容器立刻看到新的
     * - 子容器本地重新绑定同名服务后, 本地绑定优先于父容器旧实例
     * - 当前容器绑定表约束候选实例; 祖先非当前容器缓存的闭包实例不回落
     * - 祖先闭包工厂缓存对象(含单例的实际实现类映射)不向子容器回落
     *
     * @access private
     * @param string $name 名称(类名 / 接口名 / 别名, 需已是真实类名或原名)
     * @param string|null $contract 查询契约名; 传入时在按名称找到实例后额外校验其绑定约束
     * @param bool $from_ancestor 是否由子容器发起查找
     * @return object|null
     */
    private function findInstance(string $name,?string $contract=null,bool $from_ancestor=false): ?object {
        $instance=null;
        if(isset($this->container[$name])
            &&(!$from_ancestor||!$this->isFactoryCacheEntry($name))) {
            if(!$from_ancestor&&!isset($this->resolved_container[$name]))
                $instance=$this->container[$name];
            else {
                $constraints=$this->binding_constraint_cache[$name]??$this->bindingConstraintFor($name);
                if($constraints===array()||$this->acceptsBindingConstraintSet($this->container[$name],$constraints))
                    $instance=$this->container[$name];
            }
        }
        if($instance===null
            &&$this->parent!==null
            &&!isset($this->local_bindings[$name])) {
            $instance=$this->parent->findInstance($name,null,true);
            if($instance!==null) {
                $constraints=$this->binding_constraint_cache[$name]??$this->bindingConstraintFor($name);
                if($constraints!==array()&&!$this->acceptsBindingConstraintSet($instance,$constraints))
                    $instance=null;
            }
        }
        if($instance===null||$contract===null||$contract===$name)
            return $instance;
        $constraints=$this->binding_constraint_cache[$contract]??$this->bindingConstraintFor($contract);
        if($constraints===array()||$this->acceptsBindingConstraintSet($instance,$constraints))
            return $instance;
        return null;
    }

    /**
     * 判断实例表条目是否由本容器的闭包工厂缓存写入
     *
     * @access private
     * @param string $name 实例表键名
     * @return bool
     */
    private function isFactoryCacheEntry(string $name): bool {
        return isset($this->factory_cache_entries[$name],$this->container[$name]);
    }

    /**
     * 查找首个满足条件的已登记实例(先自身, 再父容器)
     *
     * - 当前容器绑定表涉及的查询契约按目标类或闭包缓存过滤祖先与旧自动实例
     * - 当前容器显式 `instance()` 登记实例不受约束; 祖先显式实例仍按绑定约束过滤
     * - 祖先闭包工厂缓存对象不参与子容器的类型扫描
     *
     * @access private
     * @param callable(object):bool $predicate 判定回调
     * @param list<string> $contracts 本次查询的契约名
     * @return object|null
     */
    private function findFirstInstance(callable $predicate,array $contracts=array()): ?object {
        $constraints=$this->bindingConstraints($contracts);
        $explicit=$constraints===array()?array():$this->explicitInstanceIds();
        for($container=$this;$container!==null;$container=$container->parent) {
            foreach($container->container as $name=>$object) {
                if($container!==$this&&$container->isFactoryCacheEntry($name))
                    continue;
                if(!$predicate($object))
                    continue;
                if($constraints===array()
                    ||($container===$this&&isset($explicit[spl_object_id($object)]))
                    ||$this->matchesBindingConstraints($object,$constraints))
                    return $object;
            }
        }
        return null;
    }

    /**
     * 判断按名称找到的候选实例是否符合当前容器的绑定约束
     *
     * - 当前容器显式 `instance()` 登记的实例保持优先
     *
     * @access private
     * @param object $object 候选实例
     * @param list<string> $contracts 本次查询的契约名
     * @return bool
     */
    private function acceptsBindingConstraints(object $object,array $contracts): bool {
        return $this->acceptsBindingConstraintSet($object,$this->bindingConstraints($contracts));
    }

    /**
     * 按已解析的约束集合判断候选实例是否可用
     *
     * @access private
     * @param object $object 候选实例
     * @param array<string,class-string|null> $constraints 契约名 → 绑定目标类( null 表示闭包绑定)
     * @return bool
     */
    private function acceptsBindingConstraintSet(object $object,array $constraints): bool {
        if($constraints===array())
            return true;
        if($this->matchesBindingConstraints($object,$constraints))
            return true;
        return $this->isExplicitInstance($object);
    }

    /**
     * 收集本次查询契约在当前容器绑定表中的约束
     *
     * - 别名链或类绑定解析到不同目标类时, 候选实例须满足目标类
     * - 当前容器或解析后目标名存在闭包绑定时, 只接受当前容器已缓存的工厂结果
     * - 无绑定的契约不产生约束
     *
     * @access private
     * @param list<string> $contracts 本次查询的契约名
     * @return array<string,class-string|null> 契约名 → 绑定目标类( null 表示闭包绑定)
     */
    private function bindingConstraints(array $contracts): array {
        $constraints=array();
        foreach($contracts as $name)
            $constraints+=$this->bindingConstraintFor($name);
        return $constraints;
    }

    /**
     * 取单契约的绑定约束命中缓存
     *
     * @access private
     * @param string $name 契约名
     * @return array<string,class-string|null> 契约名 → 绑定目标类( null 表示闭包绑定)
     */
    private function bindingConstraintFor(string $name): array {
        if(isset($this->binding_constraint_cache[$name]))
            return $this->binding_constraint_cache[$name];
        $constraint=array();
        if($name!==''&&$name!=='NULL'&&$name!=='mixed') {
            $target=$this->resolve($name);
            if(isset($this->factory_container[$name])||isset($this->factory_container[$target]))
                $constraint=array($name=>null);
            elseif($target!==$name&&(class_exists($target)||interface_exists($target)))
                $constraint=array($name=>$target);
        }
        $this->binding_constraint_cache[$name]=$constraint;
        return $constraint;
    }

    /**
     * 判断对象是否由当前容器显式登记
     *
     * @access private
     * @param object $object 候选对象
     * @return bool
     */
    private function isExplicitInstance(object $object): bool {
        foreach($this->container as $name=>$instance) {
            if($instance===$object&&!isset($this->resolved_container[$name]))
                return true;
        }
        return false;
    }

    /**
     * 契约解析器按名称构建闭包工厂绑定
     *
     * @access private
     * @param string $name 绑定名
     * @param string|null $key 执行流标识
     * @return object|null 未绑定闭包工厂时返回 null
     * @throws Exception
     */
    private function buildFactoryBinding(string $name,?string $key): ?object {
        if(!isset($this->factory_container[$name]))
            return null;
        $key??=ExecutionFlow::key();
        $stack=&$this->currentBuildStack($key);
        return $this->makeInternal($name,false,$stack,$key);
    }

    /**
     * 判断候选实例是否满足绑定约束
     *
     * @access private
     * @param object $object 候选实例
     * @param array<string,class-string|null> $constraints 契约名 → 绑定目标类( null 表示闭包绑定)
     * @return bool
     */
    private function matchesBindingConstraints(object $object,array $constraints): bool {
        foreach($constraints as $name=>$target) {
            if($target===null) {
                if(!$this->isCurrentFactoryInstance($object,$name)
                    &&!$this->isAncestorExplicitInstance($object,$name))
                    return false;
            } elseif(!$object instanceof $target)
                return false;
        }
        return true;
    }

    /**
     * 判断对象是否为祖先容器在指定契约名上的显式登记实例
     *
     * - 祖先显式 `instance()` 覆盖同名闭包绑定时, 子容器沿用该覆盖实例
     * - 当前容器本地重新绑定时不沿用祖先显式实例
     *
     * @access private
     * @param object $object 候选实例
     * @param string $name 契约名
     * @return bool
     */
    private function isAncestorExplicitInstance(object $object,string $name): bool {
        if(isset($this->local_bindings[$name]))
            return false;
        $resolved=$this->resolve($name);
        foreach(array($name,$resolved) as $key) {
            for($container=$this;$container!==null;$container=$container->parent) {
                if(isset($container->container[$key])
                    &&$container->container[$key]===$object
                    &&!isset($container->resolved_container[$key]))
                    return true;
            }
        }
        return false;
    }

    /**
     * 判断对象是否为当前容器对指定契约的闭包绑定缓存
     *
     * @access private
     * @param object $object 候选实例
     * @param string $name 契约名
     * @return bool
     */
    private function isCurrentFactoryInstance(object $object,string $name): bool {
        $resolved=$this->resolve($name);
        foreach(array($name,$resolved) as $factory_name) {
            if(!isset($this->factory_container[$factory_name]))
                continue;
            if(isset($this->container[$factory_name])&&$this->container[$factory_name]===$object)
                return true;
            $class=$this->factory_singleton_class[$factory_name]??null;
            if($class!==null&&isset($this->container[$class])&&$this->container[$class]===$object)
                return true;
        }
        return false;
    }

    /**
     * 当前容器中非自动解析登记的实例标识集合(含容器自身登记)
     *
     * @access private
     * @return array<int,true>
     */
    private function explicitInstanceIds(): array {
        $ids=array();
        foreach($this->container as $name=>$object) {
            if(!isset($this->resolved_container[$name]))
                $ids[spl_object_id($object)]=true;
        }
        return $ids;
    }

    /**
     * 清理某个名字上由容器自动解析产生的实例
     *
     * - 显式 `instance()` 登记的名字没有标记, 因此不会被重新绑定误删
     * - 只清当前容器, 父容器的实例仍按正常回落规则可见
     *
     * @access private
     * @param string $name 名称
     * @return void
     */
    private function clearResolvedInstance(string $name): void {
        if(!isset($this->resolved_container[$name]))
            return;
        unset($this->container[$name],$this->resolved_container[$name],$this->factory_cache_entries[$name]);
    }

    /**
     * 清理旧绑定关联的自动实例
     *
     * - 闭包单例会同时把返回对象的实际类登记进实例表, 这里一并清理
     * - 单例闭包标记本身由调用方负责移除
     *
     * @access private
     * @param string $abstract 抽象名
     * @return void
     */
    private function clearResolvedBinding(string $abstract): void {
        $this->clearResolvedInstance($abstract);
        if(isset($this->factory_singleton_class[$abstract])) {
            $this->clearResolvedInstance($this->factory_singleton_class[$abstract]);
            unset($this->factory_singleton_class[$abstract]);
        }
    }

    /**
     * 设置是否允许标量参数静默转换
     *
     * @access public
     * @param bool $enable 是否允许
     * @return void
     */
    public function setParamCast(bool $enable): void {
        $this->arguments->setParamCast($enable);
    }

    /**
     * 获取是否允许标量参数静默转换
     *
     * @access public
     * @return bool
     */
    public function getParamCast(): bool {
        return $this->arguments->getParamCast();
    }

    /**
     * 通过已有对象获取反射对象(会缓存结果)
     * 
     * @access public
     * @param object $object 对象
     * @throws ReflectionException
     * @return ReflectionClass<object>
     */
     public function getReflectionByObject(object $object): ReflectionClass {
        return $this->reflections->getObject($object);
    }

    /**
     * 按名字取反射类对象(取不到时抛既有的"类不存在"文案)
     *
     * - **这是容器边界上"类是否存在"的唯一判定口**: 不再逐个方法写 `class_exists` / `interface_exists` 预检查
     *   —— 那几个预检查只是"友好报错", 而"取反射"这一步本来就会触发自动加载(该加载的躲不掉),
     *   预检查等于把同一件事做两遍, 还多出几处需要跟 PHP 语义保持同步的地方
     * - 语义与旧写法一致: 不存在的名字 → `Class "X" not found.`;接口/抽象类取得到反射, 由调用方判 `isInstantiable()`
     *
     * @access private
     * @param class-string $name 类名(已解析别名/绑定后的真实名字)
     * @return ReflectionClass<object>
     * @throws Exception 类不存在
     */
    private function getReflection(string $name): ReflectionClass {
        try {
            return $this->reflections->getClass($name);
        } catch(ReflectionException) {
            throw new ClassUnavailableException('Class "'.$name.'" not found.');
        }
    }

    /**
     * 获取对象(如果不存在则自动实例化)
     *
     * - 已登记的实例优先; 否则按绑定路径构建
     * - **类路径**做完整装配(构造参数 / 属性 / Setter / 初始化方法), 并登记解析结果
     * - **闭包工厂**由工厂负责构造, 容器校验类型后同样执行完整装配; `factory()` 瞬态结果不登记
     * - 与 `make()` 的区别只是语义命名: 两者都复用已登记实例; 要每次新建请用 `factory()` 或 `fresh()`
     * - `AutowireMode::Deferred` 的任务只在最外层成功后刷新; 嵌套构建不会提前执行
     * - 根构建失败(包括延迟刷新失败)会回滚本轮新增的实例登记, 已有实例保持不变
     *
     * @access public
     * @template T of object
     * @param class-string<T>|string $name 对象名(类名 / 接口名 / 别名)
     * @return T 返回指定类的实例
     * @throws Exception
     */
    public function get(string $name): object {
        return $this->runRootBuild(function(array &$flags,string $key) use($name): object {
            return $this->makeInternal($name,false,$flags,$key);
        });
    }

    /**
     * 直接实例化(不装配、不递归解析依赖)
     *
     * - 只用于**循环依赖**的回落: 构建栈里已经出现同一类时, 再递归会无限循环,
     *   这里给出一个"裸实例"让对象图能收口
     * - 裸实例只执行无参构造, 不做属性 / Setter / 初始化方法注入; 需要必填构造参数的类
     *   会抛受控异常
     * - 正常构建路径请走 `makeInternal()` / `get()`
     *
     * @access private
     * @param string $name 已解析的真实类名
     * @param string $key 执行流标识
     * @return object
     * @throws Exception
     */
    private function createBare(string $name,string $key): object {
        $name=$this->resolve($name);
        $bound=$this->findInstance($name);
        if($bound!==null)
            return $bound;
        $ref=$this->getReflection($name);
        if(!$ref->isInstantiable())
            throw new ClassUnavailableException('Class "'.$name.'" is not instantiable.');
        $constructor=$ref->getConstructor();
        if($constructor!==null&&$constructor->getNumberOfRequiredParameters()>0) {
            $stack=$this->buildStack($key);
            $stack[]=$name;
            throw new CircularDependencyException(
                'Circular dependency detected while resolving "'.$name.'" ('.implode(' -> ',$stack).
                '): the class has required constructor parameters and cannot be instantiated without them.',
                0,
                array('class'=>$name,'build_stack'=>$stack)
            );
        }
        $instance=$ref->newInstance();
        $this->buildSet($name,$instance,$key);
        $this->registerSingletons($name,$instance,$key);
        return $instance;
    }

    /**
     * 派生一个请求级子容器
     *
     * - **复制一份**: 绑定表 / 别名表 / 单例表 / 闭包工厂表及缓存标记; 已登记的实例对象不复制;
     *   之后父容器的 `bind()` / `alias()` / `singleton()` / `factory()` 不会回溯到已有子容器
     * - **共享**: 反射缓存(同一对象, 不随子容器销毁)
     * - **不共享**: 实例表与闭包工厂缓存(请求级容器读写自己的, 不污染应用级); 子容器首次解析闭包绑定时构建自身缓存
     * - 父容器已登记实例可被子容器读取; 子容器本地重新绑定同名服务后, 本地绑定优先
     * - 内核组件按子容器重新装配(它们的回调必须指向子容器, 否则实例会注册到父容器)
     *
     * @access public
     * @return static
     */
    public function fork(): static {
        $child=new static($this->reflections);
        // 容器元数据与请求无关, 与反射缓存一样跨请求共享, 避免每次 fork 重复 include/stat
        $child->metadata=$this->metadata;
        $child->arguments->setMetadata($this->metadata);
        $child->autowire->setMetadata($this->metadata);
        $child->defer_metadata_flush=$this->defer_metadata_flush;
        $child->parent=$this;
        $child->class_container=$this->class_container;
        $child->alias_container=$this->alias_container;
        $child->singleton_container=$this->singleton_container;
        $child->factory_container=$this->factory_container;
        $child->factory_cached=$this->factory_cached;
        $child->factory_singleton=$this->factory_singleton;
        $child->factory_singleton_class=$this->factory_singleton_class;
        $child->binding_constraint_cache=$this->binding_constraint_cache;
        $child->resolve_cache=$this->resolve_cache;
        // 参数转换开关跟随父容器(它属进程级配置, 不是请求级状态)
        $child->arguments->setParamCast($this->arguments->getParamCast());
        return $child;
    }

    /**
     * 清空实例表(复用容器时调用)
     *
     * - 绑定 / 别名 / 单例表 / 闭包工厂表与反射缓存**保留**(它们属应用级)
     * - 自动实例标记与延迟任务一并清空, 避免重新绑定误判旧缓存
     * - 请求级容器由 `Application::handle()` 在下一次请求开始时调用本方法
     * - 容器自身的登记会重新写回, 因此 `reset()` 后仍可按契约取到自身
     * - 尚未执行的延迟注入与初始化任务会一并丢弃, 避免引用已清空的实例
     *
     * @access public
     * @return void
     */
    public function reset(): void {
        $this->container=array();
        $this->resolved_container=array();
        $this->factory_singleton_class=array();
        $this->factory_cache_entries=array();
        $this->defer_metadata_flush=false;
        $this->container[\base\Container::class]=$this;
        $this->container[static::class]=$this;
        // 丢弃未执行的延迟任务, 避免它们引用已被清空的实例
        $this->autowire->clearDeferred();
    }

    /**
     * 判断容器能否定位到该名称的可实例化类
     *
     * - 检查范围: 先解析本地绑定 / 别名, 再查自身或父容器的实例、已声明的实现类
     * - 不检查构造参数是否可解析
     * - 绑定 / 别名表是 `fork()` 时复制的, 父容器之后新增的名字不会被子容器看到
     *
     * @access public
     * @param string $name 名称(类名 / 接口名 / 别名)
     * @return bool
     */
    public function has(string $name): bool {
        try {
            // 先解析别名 / 绑定, 再按解析结果查实例或闭包工厂, 与 make() 的解析顺序一致
            $real=$this->resolve($name);
            if(isset($this->factory_container[$real]))
                return true;
            if($this->findInstance($real)!==null)
                return true;
            if(interface_exists($real)) {
                if($this->classes->getFirstInstantiableClass(array($real))!==null)
                    return true;
            } elseif(class_exists($real)) {
                $ref=$this->reflections->getClass($real);
                if($ref->isInstantiable()||$this->classes->getFirstInstantiableClass(array($real))!==null)
                    return true;
            }
            return false;
        } catch(\Throwable) {
            return false;
        }
    }

    /**
     * 判断"实例是否已登记"(自身或父容器)
     *
     * @access public
     * @param string $name 名称(类名 / 接口名 / 别名)
     * @return bool
     */
    public function hasInstance(string $name): bool {
        if($this->findInstance($name)!==null)
            return true;
        $real=$this->resolve($name);
        return $real!==$name&&$this->findInstance($real)!==null;
    }

    /**
     * 判断"实例是否只登记在当前容器"
     *
     * - 与 `hasInstance()` 的区别: 不回落父容器
     * - 请求级装配用它区分"本请求已注入"与"父容器残留的请求对象"
     *
     * @access public
     * @param string $name 名称(类名 / 接口名 / 别名)
     * @return bool
     */
    public function hasLocalInstance(string $name): bool {
        if(isset($this->container[$name]))
            return true;
        $real=$this->resolve($name);
        return $real!==$name&&isset($this->container[$real]);
    }

    /**
     * 登记一个已实例化对象(按真实类名存储)
     *
     * - 仅根容器按配置实例切换元数据缓存; 子容器共享父容器元数据, 登记配置不改写它
     *
     * @access public
     * @param string $name 对象名(类名 / 接口名 / 别名)
     * @param object $object 对象
     * @return void
     */
    public function instance(string $name,object $object): void {
        $this->registerInstance($name,$object);
        // 根容器登记配置后, 容器元数据缓存跟随容器配置, 不再使用门面配置
        if($this->parent===null&&$object instanceof ConfigInterface)
            $this->metadata->setConfig($object);
    }

    /**
     * 登记实例但不切换容器元数据配置
     *
     * - 供请求级配置副本使用: 请求容器与父容器共享元数据缓存, 请求配置不应清空
     *   应用级类元数据, 也不应把请求级 cache.path / debug 带入共享缓存
     *
     * @access public
     * @param string $name 对象名(类名 / 接口名 / 别名)
     * @param object $object 对象
     * @return void
     */
    public function instanceWithoutMetadata(string $name,object $object): void {
        $this->registerInstance($name,$object);
    }

    /**
     * 登记实例主体
     *
     * @access private
     * @param string $name 对象名(类名 / 接口名 / 别名)
     * @param object $object 对象
     * @return void
     */
    private function registerInstance(string $name,object $object): void {
        $real=$this->resolve($name);
        // 没有活动根构建时无需执行流键
        if($this->build_journals!==array()) {
            $key=ExecutionFlow::key();
            $this->journalOld('container',$real,$key);
            $this->journalOld('resolved_container',$real,$key);
            if(isset($this->factory_cache_entries[$real]))
                $this->journalOld('factory_cache_entries',$real,$key);
        }
        $this->container[$real]=$object;
        unset($this->resolved_container[$real],$this->factory_cache_entries[$real]);
    }

    /**
     * 解析名称的真实类名(先别名后绑定, 支持嵌套, 带深度保护)
     *
     * - 只看本容器的绑定 / 别名表; 请求级容器的表在 `fork()` 时复制
     * - 内部使用: 对外请用 `has()` 判断存在性、用 `get()` 取用
     *
     * @access private
     * @param string $name 别名 / 抽象类 / 接口 / 类名
     * @param int $max_depth 最大解析深度
     * @return string
     * @throws Exception
     */
    private function resolve(string $name,int $max_depth=255): string {
        $use_cache=$max_depth===255;
        if($use_cache&&isset($this->resolve_cache[$name]))
            return $this->resolve_cache[$name];
        $original=$name;
        while(true) {
            if(isset($this->alias_container[$name]))
                $target=$this->alias_container[$name];
            elseif(isset($this->class_container[$name]))
                $target=$this->class_container[$name];
            else {
                if($use_cache)
                    $this->resolve_cache[$original]=$name;
                return $name;
            }
            // 自身映射(自别名 / 自绑定)原样返回
            if($target===$name) {
                if($use_cache)
                    $this->resolve_cache[$original]=$name;
                return $name;
            }
            if($max_depth--<=0)
                throw new Exception('Maximum recursion depth exceeded while resolving class "'.$name.'"');
            $name=$target;
        }
    }

    /**
     * 为抽象类或接口绑定实现类或闭包工厂(会覆盖已存在的绑定)
     *
     * - 只写当前容器的绑定表; 子类 / 实现类查找由 `ClassFinder` 在解析实例时完成
     * - 字符串实现类: 支持嵌套绑定; 解析结果按**真实类名**复用(同一实现只构建一次)
     * - 闭包工厂: 首次解析后缓存, 后续 `get()` / `make()` 复用; `fresh()` 重新调用并替换; 缓存按容器隔离
     * - 瞬态闭包请使用 `factory()`
     * - 重新绑定时清理该名称下由旧绑定产生的自动缓存; 显式 `instance()` 仍优先
     *
     * @access public
     * @param string $abstract 抽象类或接口名
     * @param class-string|Closure(Container):object $concrete 实现类或工厂
     * @return void
     * @throws Exception
     */
    public function bind(string $abstract,string|Closure $concrete): void {
        $this->binding_constraint_cache=array();
        $this->resolve_cache=array();
        if($concrete instanceof Closure) {
            // 闭包工厂与类绑定互斥; 先清掉旧映射和旧自动缓存, 避免 resolve()/findInstance() 继续返回旧结果
            $this->clearResolvedBinding($abstract);
            unset(
                $this->class_container[$abstract],
                $this->singleton_container[$abstract],
                $this->factory_singleton[$abstract],
                $this->factory_singleton_class[$abstract]
            );
            $this->factory_container[$abstract]=$concrete;
            $this->factory_cached[$abstract]=true;
            $this->local_bindings[$abstract]=true;
            return;
        }
        // 如果类不存在则抛出异常
        if(!class_exists($concrete))
            throw new Exception('Class "'.$concrete.'" not found.');
        // 判断新绑定是否会形成循环关系
        if($this->wouldCycle($abstract,$concrete))
            throw new Exception('Circular dependency detected for "'.$abstract.'" and "'.$concrete.'"');
        $this->clearResolvedBinding($abstract);
        unset(
            $this->factory_container[$abstract],
            $this->factory_cached[$abstract],
            $this->factory_singleton[$abstract],
            $this->factory_singleton_class[$abstract],
            $this->singleton_container[$abstract]
        );
        $this->class_container[$abstract]=$concrete;
        $this->local_bindings[$abstract]=true;
    }

    /**
     * 为名称设置别名(与绑定**分表**)
     *
     * - 别名只描述"名字 → 名字", 不承诺目标是可实例化的类
     * - 支持嵌套与链式解析(解析时先别名后绑定)
     *
     * @access public
     * @param string $alias 别名
     * @param string $abstract 目标名称(类名 / 接口名 / 另一个别名)
     * @return void
     * @throws Exception
     */
    public function alias(string $alias,string $abstract): void {
        if($this->wouldCycle($alias,$abstract))
            throw new Exception('Circular alias detected for "'.$alias.'" and "'.$abstract.'"');
        $this->alias_container[$alias]=$abstract;
        $this->binding_constraint_cache=array();
        $this->resolve_cache=array();
    }

    /**
     * 单例绑定:解析后**抽象名与实现类名指向同一实例**
     *
     * - `bind()` 只保证"按真实类名复用";`singleton()` 额外把抽象名也指向该实例
     * - **懒解析**:首次解析(经抽象名或实现类名)时登记, 不在绑定时构建
     * - 闭包工厂: 首次 `get()` / `make()` 调用后缓存, 抽象名与返回对象的实际实现类名在同一容器内指向同一实例;
     *   `fresh()` 重新调用并替换; 缓存按容器隔离
     *
     * @access public
     * @param string $abstract 抽象类或接口名
     * @param class-string|Closure(Container):object $concrete 实现类或工厂
     * @return void
     * @throws Exception
     */
    public function singleton(string $abstract,string|Closure $concrete): void {
        $this->bind($abstract,$concrete);
        if($concrete instanceof Closure) {
            $this->factory_singleton[$abstract]=true;
            return;
        }
        $this->singleton_container[$abstract]=$this->resolve($abstract);
    }

    /**
     * 瞬态闭包工厂绑定
     *
     * - 每次 `get()` / `make()` / `fresh()` 都调用, 不写实例表
     * - 工厂返回值会执行与类路径相同的完整自动装配(属性 / Setter / 初始化方法)
     * - 工厂签名 `function(Container $container): object`
     *
     * @access public
     * @param string $abstract 抽象类或接口名(或任意绑定名)
     * @param Closure(Container):object $concrete 工厂
     * @return void
     * @throws Exception
     */
    public function factory(string $abstract,Closure $concrete): void {
        $this->binding_constraint_cache=array();
        $this->resolve_cache=array();
        $this->clearResolvedBinding($abstract);
        unset(
            $this->class_container[$abstract],
            $this->singleton_container[$abstract],
            $this->factory_cached[$abstract],
            $this->factory_singleton[$abstract],
            $this->factory_singleton_class[$abstract]
        );
        $this->factory_container[$abstract]=$concrete;
        $this->local_bindings[$abstract]=true;
    }

    /**
     * 批量绑定(抽象 → 实现类或闭包工厂)
     *
     * @access public
     * @param array<string,class-string|Closure(Container):object> $bindings 绑定表(键为抽象名, 值为实现类或工厂)
     * @return void
     * @throws Exception
     */
    public function bindAll(array $bindings): void {
        foreach($bindings as $abstract=>$concrete)
            $this->bind($abstract,$concrete);
    }

    /**
     * 判断目标是否会造成解析循环(查别名表与绑定表两条链)
     *
     * @access private
     * @param string $abstract 起点名称
     * @param string $concrete 目标名称
     * @return bool
     */
    private function wouldCycle(string $abstract,string $concrete): bool {
        $visited=array($abstract);
        $name=$concrete;
        while(true) {
            if($name===$abstract||in_array($name,$visited,true))
                return true;
            $visited[]=$name;
            if(isset($this->alias_container[$name]))
                $name=$this->alias_container[$name];
            elseif(isset($this->class_container[$name]))
                $name=$this->class_container[$name];
            else
                return false;
        }
    }

    /**
     * 单例登记:把配置为单例的抽象名也指向刚解析出的实例
     *
     * @access private
     * @param string $real_class 真实类名
     * @param object $instance 实例
     * @param string $key 执行流标识
     * @return void
     */
    private function registerSingletons(string $real_class,object $instance,string $key,bool $from_factory=false): void {
        foreach($this->singleton_container as $abstract=>$concrete) {
            if($concrete===$real_class) {
                $this->buildSet($abstract,$instance,$key);
                if($from_factory)
                    $this->markFactoryCacheEntry($abstract,$key);
            }
        }
    }


    /**
     * 获取对象(**复用**已登记实例; 未登记则实例化并做完整装配)
     *
     * - 类路径解析结果按真实类名登记, 因此同一实现**在每个容器实例内**只构建一次;
     *   闭包工厂按绑定语义缓存(`bind()` / `singleton()`)或每次调用(`factory()`)
     * - 类路径与闭包工厂返回值都会执行属性 / Setter / 初始化方法装配
     * - `AutowireMode::Deferred` 的任务在根对象登记后刷新; 嵌套构建不会提前执行
     * - 根构建失败(包括延迟刷新失败)会回滚本轮新增的实例登记, 已有实例保持不变
     * - 依赖简单支持抽象类和接口,重复依赖可能会抛出找不到对象的异常,
     *   这种情况请先使用 App::instance(Class::class,new Class()) 添加到容器中
     * - 循环依赖被截断时, 回落的实例不执行属性 / Setter / 初始化方法注入;
     *   可选构造参数回落默认值 / null, 无法回落时抛 `CircularDependencyException`
     *
     * @access public
     * @template T of object
     * @param class-string<T>|string $name 对象名(类名 / 接口名 / 别名)
     * @return T
     * @throws Exception|ReflectionException
     */
    public function make(string $name): object {
        return $this->runRootBuild(function(array &$flags,string $key) use($name): object {
            return $this->makeInternal($name,false,$flags,$key);
        });
    }

    /**
     * 强制新建对象
     *
     * - 跳过"复用已登记实例", 但仍做完整装配(属性 / Setter / 初始化方法)
     * - 传接口/抽象类名时同样强制新建查找到的实现类, 不复用该实现类的已登记实例
     * - 结果覆盖解析结果的登记(与 `make()` 一致); 接口 / 抽象类名已有实例登记时同步指向新实例
     * - 子容器刷新接口 / 抽象类登记时写入自身, 不修改父容器
     * - 重建容器自身时两个自登记键同步指向新容器
     * - 因此适合"每请求要一个干净实例"的场景
     * - `AutowireMode::Deferred` 的任务在根对象登记后刷新
     * - 根构建失败(包括延迟刷新失败)会回滚本轮新增的实例登记; 若原先已有登记, 失败后保留原实例
     * - 循环依赖回落对象的限制与 `make()` 相同
     *
     * @access public
     * @template T of object
     * @param class-string<T>|string $name 对象名(类名 / 接口名 / 别名)
     * @return T
     * @throws Exception
     */
    public function fresh(string $name): object {
        return $this->runRootBuild(function(array &$flags,string $key) use($name): object {
            return $this->makeInternal($name,true,$flags,$key);
        });
    }

    /**
     * 执行一次根构建
     *
     * - 根构建维护按执行流隔离的回滚日志、延迟与初始化任务刷新、元数据落盘; 嵌套构建不重复执行
     * - `$build` 接收构建栈引用, 返回值原样返回; 延迟注入任务先于初始化任务执行
     *
     * @access private
     * @param callable(array<int,mixed>&,string):object $build 构建回调(构建栈引用与执行流标识)
     * @return object
     * @throws \Throwable
     */
    private function runRootBuild(callable $build): object {
        $key=ExecutionFlow::key();
        $flags=&$this->currentBuildStack($key);
        $is_root=$flags===array();
        if($is_root)
            $this->build_journals[$key]=array(
                'container'=>array(),
                'resolved_container'=>array(),
                'factory_singleton_class'=>array(),
                'factory_cache_entries'=>array()
            );
        try {
            $object=$build($flags,$key);
            if($is_root)
                $this->autowire->flushDeferred($key);
            return $object;
        } catch(\Throwable $e) {
            // 嵌套失败可能被调用方恢复(如联合类型回落), 只回滚根构建
            if($is_root)
                $this->rollbackRootBuild($key);
            throw $e;
        } finally {
            if($is_root) {
                unset($this->build_stacks[$key]);
                unset($this->build_journals[$key]);
            }
            if($is_root)
                $this->flushMetadataIfRoot($key);
        }
    }

    /**
     * 记录构建路径写入口的旧状态(回滚日志)
     *
     * - 仅当前执行流存在根构建日志时记录; 每键只记第一次触碰时的状态
     *
     * @access private
     * @param string $table 表名(container / resolved_container / factory_singleton_class)
     * @param string $name 实例登记键
     * @param string $flow 执行流标识
     * @return void
     */
    private function journalOld(string $table,string $name,string $flow): void {
        if(!isset($this->build_journals[$flow]))
            return;
        $journal=&$this->build_journals[$flow];
        if(array_key_exists($name,$journal[$table]))
            return;
        $current=match($table) {
            'container'=>$this->container,
            'resolved_container'=>$this->resolved_container,
            'factory_singleton_class'=>$this->factory_singleton_class,
            'factory_cache_entries'=>$this->factory_cache_entries
        };
        $journal[$table][$name]=array(
            'exists'=>array_key_exists($name,$current),
            'value'=>$current[$name]??null
        );
    }

    /**
     * 构建路径写入实例登记(先记录回滚日志)
     *
     * @access private
     * @param string $name 名称
     * @param object $object 实例
     * @param string $flow 执行流标识
     * @return void
     */
    private function buildSet(string $name,object $object,string $flow): void {
        $this->journalOld('container',$name,$flow);
        $this->journalOld('resolved_container',$name,$flow);
        if(isset($this->factory_cache_entries[$name])) {
            $this->journalOld('factory_cache_entries',$name,$flow);
            unset($this->factory_cache_entries[$name]);
        }
        $this->container[$name]=$object;
        $this->resolved_container[$name]=true;
    }

    /**
     * 标记实例表条目来自闭包工厂缓存
     *
     * @access private
     * @param string $name 实例表键名
     * @param string $flow 执行流标识
     * @return void
     */
    private function markFactoryCacheEntry(string $name,string $flow): void {
        $this->journalOld('factory_cache_entries',$name,$flow);
        $this->factory_cache_entries[$name]=true;
    }

    /**
     * 回滚当前执行流根构建触碰过的实例登记
     *
     * - 只恢复回滚日志内的键; 未触碰的登记(含并发执行流登记的实例)保持原样
     * - 同时清空本执行流的延迟注入任务
     *
     * @access private
     * @param string $flow 执行流标识
     * @return void
     */
    private function rollbackRootBuild(string $flow): void {
        $journal=$this->build_journals[$flow]??null;
        if($journal!==null) {
            foreach(array('container','resolved_container','factory_singleton_class','factory_cache_entries') as $table) {
                foreach($journal[$table] as $key=>$old) {
                    if($old['exists'])
                        $this->{$table}[$key]=$old['value'];
                    else
                        unset($this->{$table}[$key]);
                }
            }
        }
        $this->autowire->clearDeferred($flow);
    }

    /**
     * 当前执行流的构建栈(副本)
     *
     * @access private
     * @param string $key 执行流标识
     * @return array<int,string>
     */
    private function buildStack(string $key): array {
        return $this->build_stacks[$key]??array();
    }

    /**
     * 当前执行流的构建栈(引用)
     *
     * @access private
     * @param string|null $key 执行流标识(null = 当前执行流)
     * @return array<int,string>
     */
    private function &currentBuildStack(?string $key=null): array {
        $key??=ExecutionFlow::key();
        if(!array_key_exists($key,$this->build_stacks))
            $this->build_stacks[$key]=array();
        return $this->build_stacks[$key];
    }

    /**
     * 压入执行用户代码的构建栈帧
     *
     * - 延迟 Setter 方法体与初始化方法在根构建收尾阶段执行, 此时构建栈已空;
     *   不压帧时方法内的容器调用会被当成新的根构建, 覆盖回滚日志且自身重入无法截断
     * - 帧在方法返回后弹出; 帧顶不匹配说明构建栈已损坏, 直接抛异常
     * - 本执行流原本没有构建栈时(根构建外刷新)随帧一起移除
     *
     * @access private
     * @param string $class 目标对象的类名
     * @return Closure 弹出帧的回调
     * @throws Exception 帧顶与压入的类名不匹配
     */
    private function pushBuildFrame(string $class): Closure {
        $key=ExecutionFlow::key();
        $existed=array_key_exists($key,$this->build_stacks);
        if(!$existed)
            $this->build_stacks[$key]=array();
        $this->build_stacks[$key][]=$class;
        return function() use($key,$class,$existed): void {
            $stack=&$this->currentBuildStack($key);
            $last=array_key_last($stack);
            if($last===null)
                throw new Exception(
                    'Build stack frame missing while popping "'.$class.'".'
                );
            if($stack[$last]!==$class)
                throw new Exception(
                    'Build stack frame mismatch while popping "'.$class.'": top is "'.$stack[$last].'".'
                );
            array_pop($stack);
            if(!$existed&&$stack===array())
                unset($this->build_stacks[$key]);
        };
    }

    /**
     * 调用闭包工厂构建对象
     *
     * - 工厂签名为 `function(Container $container): object`
     * - 返回值先做类型校验, 再执行与 `make()` 类路径相同的**全量自动装配**
     *   (属性 / Setter / 初始化方法); 工厂只负责构造, 装配仍由容器完成
     * - `bind()` / `singleton()` 工厂首次成功后缓存; `factory()` 工厂不缓存
     * - 绑定名是类 / 接口时校验返回值类型; 任意字符串名允许返回任意对象
     *
     * @access private
     * @param string $name 已解析的名称
     * @param array<mixed> $flags 构建栈(引用传递)
     * @param string $key 执行流标识
     * @return object
     * @throws Exception|CircularDependencyException
     */
    private function makeFromFactory(string $name,array &$flags,string $key): object {
        $factory=$this->factory_container[$name];
        $cached=isset($this->factory_cached[$name]);
        $singleton=isset($this->factory_singleton[$name]);
        $flags[]=$name;
        try {
            $object=$factory($this);
            if(!is_object($object))
                throw new Exception('Closure binding for "'.$name.'" must return an object.');
            if((class_exists($name)||interface_exists($name))&&!($object instanceof $name))
                throw new Exception('Closure binding for "'.$name.'" must return an instance of "'.$name.'".');
            // 工厂只负责构造; 属性 / Setter / 初始化方法与类路径保持一致
            $this->autowire->autowire($object,$flags);
        } finally {
            $last=array_key_last($flags);
            if($last!==null&&$flags[$last]===$name)
                array_pop($flags);
        }
        if($cached) {
            $this->buildSet($name,$object,$key);
            $this->markFactoryCacheEntry($name,$key);
            // bind/singleton 闭包同样要让已配置的“抽象名 → 实现类”单例映射指向该实例
            $this->registerSingletons($object::class,$object,$key,true);
            if($singleton) {
                // 单例闭包：抽象名与返回对象的实际实现类名指向同一实例
                $this->buildSet($object::class,$object,$key);
                $this->markFactoryCacheEntry($object::class,$key);
                $this->journalOld('factory_singleton_class',$name,$key);
                $this->factory_singleton_class[$name]=$object::class;
            }
        }
        return $object;
    }

    /**
     * 构建对象(内部实现)
     *
     * - `$is_force` 为假时复用已登记实例;`$flags` 为**引用传递**的构建栈, 用于阻断依赖注入死循环
     *
     * @access private
     * @param string $name 对象名(类名 / 接口名 / 别名)
     * @param bool $is_force 是否强制新建
     * @param array<mixed> $flags 构建标识(引用传递)
     * @param string|null $key 执行流标识(null = 当前执行流)
     * @return object
     * @throws Exception
     */
    private function makeInternal(string $name,bool $is_force,array &$flags,?string $key=null): object {
        $key??=ExecutionFlow::key();
        // 根构建外参数解析经 currentBuildStack() 留下的空栈不是进行中的构建, 收尾时移除
        $had_stack=array_key_exists($key,$this->build_stacks)
            &&($this->build_stacks[$key]!==array()||isset($this->build_journals[$key]));
        if($had_stack)
            $previous_stack=&$this->build_stacks[$key];
        $this->build_stacks[$key]=&$flags;
        $pushed=false;
        try {
            $name=$this->resolve($name);
            // 复用规则: 自身或**父容器**已登记则直接返回(除非强制新建)
            $bound=$this->findInstance($name);
            if(!$is_force&&$bound!==null)
                return $bound;
            // 构建栈里出现同一名称: 闭包工厂视为循环; 类路径沿用裸实例兜底
            if(in_array($name,$flags,true)) {
                if(isset($this->factory_container[$name]))
                    throw new CircularDependencyException(
                        'Circular dependency detected while resolving closure binding "'.$name.'".',
                        0,
                        array('class'=>$name,'build_stack'=>$flags)
                    );
                return $bound??$this->createBare($name,$key);
            }
            // 闭包工厂: bind() / singleton() 缓存, factory() 瞬态
            if(isset($this->factory_container[$name]))
                return $this->makeFromFactory($name,$flags,$key);
            // 判断是否为接口
            if(interface_exists($name)) {
                // 寻找一个可实例化的子类
                $real_class=$this->classes->getFirstInstantiableClass(array($name));
                if($real_class===null)
                    throw new ClassUnavailableException('Class "'.$name.'" is not instantiable.');
                $object=$this->makeInternal($real_class,$is_force,$flags,$key);
                $this->refreshAbstractRegistration($name,$object,$bound,$is_force,$key);
                return $object;
            }
            // 判断类或接口是否存在
            if(!class_exists($name))
                throw new ClassUnavailableException('Class "'.$name.'" not found.');
            // 将当前对象添加到标识中
            $flags[]=$name;
            $pushed=true;
            $ref=$this->reflections->getClass($name);
            // 判断自身是否可以被实例化
            if(!$ref->isInstantiable()) {
                // 寻找一个可实例化的子类
                $real_class=$this->classes->getFirstInstantiableClass(array($name));
                if($real_class===null)
                    throw new ClassUnavailableException('Class "'.$name.'" is not instantiable.');
                // 抽象名只是"查找入口", 不能留在构建栈里: 否则同一抽象类型的第二个属性会误判为循环
                array_pop($flags);
                $pushed=false;
                $object=$this->makeInternal($real_class,$is_force,$flags,$key);
                $this->refreshAbstractRegistration($name,$object,$bound,$is_force,$key);
                return $object;
            }
            $constructor=$ref->getConstructor();
            if($constructor!==null) {
                // 构造函数形参统一交给参数解析器(已登记实例优先 / 按类型装配 / #[Config] 配置项注入)
                $args=$this->arguments->merge($constructor->getParameters(),array(),true,null,$ref->getName());
                // 传入构造函数参数实例化一个新的对象
                $object=$ref->newInstanceArgs($args);
            } else
                // 如果没有构造函数则直接实例化一个新的对象
                $object=$ref->newInstance();
            // 自动注入属性
            $this->autowire->autowire($object,$flags);
            // 将对象添加到容器中(并处理单例绑定的抽象名)
            $this->buildSet($name,$object,$key);
            $this->registerSingletons($name,$object,$key);
            $this->refreshSelfRegistration($name,$object,$is_force,$key);
            return $object;
        } finally {
            // 正常路径在 finally 弹出; 抽象类分支已提前弹出, 这里避免重复
            if($pushed) {
                $last=array_key_last($flags);
                if($last!==null&&$flags[$last]===$name)
                    array_pop($flags);
            }
            if($had_stack)
                $this->build_stacks[$key]=&$previous_stack;
            else
                unset($this->build_stacks[$key]);
        }
    }

    /**
     * 为注入点构建一个不登记的新实例
     *
     * - 跳过已登记实例; 接口 / 抽象类按现有规则取第一个可实例化实现类
     * - 闭包绑定无法重建根对象, 直接报错(`factory()` 本身已是瞬态)
     * - 新实例的依赖仍按正常规则解析并登记
     *
     * @access private
     * @param array<string> $types 类型列表
     * @return object|null 没有可实例化类型时返回 null
     * @throws Exception|ReflectionException
     */
    private function buildNonShared(array $types): ?object {
        $first_failure=null;
        foreach($types as $type) {
            if($type===''||$type==='NULL'||$type==='mixed')
                continue;
            // 闭包绑定必须先按解析后的名字判断: 接口绑定不会出现在实现类查找结果里
            $names=array_merge(array($type),TypeExpression::members($type));
            foreach(array_unique($names) as $name) {
                $resolved=$this->resolve($name);
                if(isset($this->factory_container[$resolved]))
                    throw new Exception(
                        'NonShared cannot be used with closure binding "'.$resolved.
                        '"; use factory() for transient instances.'
                    );
            }
            try {
                $real_class=$this->classes->getFirstInstantiableClass(array($type));
                if($real_class===null)
                    continue;
                return $this->build($real_class);
            } catch(Exception|ReflectionException|\ArgumentCountError $e) {
                $first_failure??=$e;
                continue;
            }
        }
        if($first_failure!==null)
            throw $first_failure;
        return null;
    }

    /**
     * 构建一个新对象
     *
     * - 支持传入构造函数参数($args 中的关系型键按参数名赋值, 索引键按位置赋值)
     * - 与 `new` 的区别: **会做完整装配**(属性 / Setter / 初始化方法注入), 解决"带参构造静默少注入"的问题
     * - 结果**本身不登记**到实例容器; 构造参数与属性依赖仍按 `make()` 解析并登记
     *   (要整体复用的场景请用 `get()` / `make()`)
     * - `AutowireMode::Deferred` 的任务在根构建完成后刷新; 被构建对象本身未登记,
     *   延迟任务若按"自身类型"解析会得到容器中的另一个实例。该实例可无参裸建时由
     *   `createBare()` 创建并登记; 目标有必需构造参数时, 延迟刷新会失败
     * - 根构建失败(包括延迟刷新失败)会回滚本轮新增的实例登记, 已有实例保持不变
     * - 构建过程中调用时沿用当前构建栈; 同一类重入抛 `CircularDependencyException`
     * - 闭包工厂绑定不支持 `build()`; 使用 `get()` / `make()` / `fresh()`
     *
     * @access public
     * @template T of object
     * @param class-string<T>|string $__name 对象名(类名 / 接口名 / 别名)
     * @param mixed ...$args 构造函数参数($args中不允许传入“__name”参数)
     * @return T
     * @throws Exception|ReflectionException
     */
    public function build(string $__name,...$args): object {
        return $this->runRootBuild(function(array &$flags) use($__name,$args): object {
            // 本路径不写实例登记, 不需要执行流键
            // 获取真实类名
            $name=$this->resolve($__name);
            if(isset($this->factory_container[$name]))
                throw new Exception('Closure binding "'.$name.'" cannot be built with build(); use get()/make()/fresh().');
            if(in_array($name,$flags,true)) {
                $stack=$flags;
                $stack[]=$name;
                throw new CircularDependencyException(
                    'Circular dependency detected while building "'.$name.'" ('.implode(' -> ',$stack).').',
                    0,
                    array('class'=>$name,'build_stack'=>$stack)
                );
            }
            // 判断类或接口是否存在(取不到反射即不存在)
            $ref=$this->getReflection($name);
            // 判断是否可以被实例化,如果不能则尝试寻找一个可实例化的子类
            if(!$ref->isInstantiable()) {
                $real_class=$this->classes->getFirstInstantiableClass(array($name));
                if($real_class===null)
                    throw new ClassUnavailableException('Class "'.$name.'" is not instantiable.');
                return $this->build($real_class,...$args);
            }
            // 本对象本身不登记, 但仍以它作为构建栈起点, 让构造参数 / 属性里的自引用能被截断
            $flags[]=$name;
            try {
                // 获取构造函数的参数
                $constructor=$ref->getConstructor();
                if($constructor===null)
                    // 如果构造函数不存在则直接实例化一个对象
                    $object=$ref->newInstance();
                else {
                    $params=$constructor->getParameters();
                    $args_temp=$this->arguments->merge($params,$args,true,null,$ref->getName());
                    $object=$ref->newInstanceArgs($args_temp);
                }
                // 完整装配
                $this->autowire->autowire($object,$flags);
                // 直接返回对象,不添加到实例容器中
                return $object;
            } finally {
                array_pop($flags);
            }
        });
    }

    /**
     * 执行类或对象的方法
     *
     * - 当前执行流没有进行中的根构建时, 成功后刷新延迟注入任务, 失败时丢弃
     *
     * @access public
     * @param object|string $object 对象或者类名
     * @param string $method 方法名
     * @param array<mixed> $args 方法参数(如果为关系型数组,则会将key作为参数名,value作为参数值,如果索引数组,则会逐一赋值,没有赋值的参数会使用默认值)
     * @return mixed
     * @throws Exception|ReflectionException
     */
    public function exec_class_function(object|string $object,string $method,array $args=array()): mixed {
        // 根构建外的装配没有统一收尾点, 成功后刷新 / 失败时丢弃延迟注入任务
        $key=ExecutionFlow::key();
        $in_root=array_key_exists($key,$this->build_stacks);
        try {
            // 判断是否为类名
            if(is_string($object)) {
                // 如果是类名则通过自动依赖注入实例化一个对象
                $object=$this->make($object);
            }
            // 参数合并与调用交给参数解析器
            $result=$this->arguments->call($object,$method,$args);
            if(!$in_root)
                $this->autowire->flushDeferred($key);
            return $result;
        } catch(\Throwable $e) {
            if(!$in_root)
                $this->autowire->clearDeferred($key);
            throw $e;
        } finally {
            $this->flushMetadataIfRoot($key);
        }
    }

    /**
     * 执行函数
     *
     * - 当前执行流没有进行中的根构建时, 成功后刷新延迟注入任务, 失败时丢弃
     *
     * @access public
     * @param string|array|callable $function 函数名(支持数组形式的类方法调用和闭包)
     * @param array<mixed> $args 函数参数(如果为关系型数组,则会将key作为参数名,value作为参数值,如果索引数组,则会逐一赋值,没有赋值的参数会使用默认值)
     * @return mixed
     * @throws Exception|ReflectionException
     */
    public function exec_function(string|array|callable $function,array $args=array()): mixed {
        // 根构建外的装配没有统一收尾点, 成功后刷新 / 失败时丢弃延迟注入任务
        $key=ExecutionFlow::key();
        $in_root=array_key_exists($key,$this->build_stacks);
        try {
            if(is_array($function)) {
                // 类方法调用
                [$classOrObj,$method]=$function;
                return $this->exec_class_function($classOrObj,$method,$args);
            }
            // 参数合并与调用交给参数解析器
            $result=$this->arguments->callFunction($function,$args);
            if(!$in_root)
                $this->autowire->flushDeferred($key);
            return $result;
        } catch(\Throwable $e) {
            if(!$in_root)
                $this->autowire->clearDeferred($key);
            throw $e;
        } finally {
            $this->flushMetadataIfRoot($key);
        }
    }

}
