<?php

namespace AdminService;

use ReflectionType;
use ReflectionClass;
use ReflectionMethod;
use ReflectionParameter;
use ReflectionNamedType;
use ReflectionUnionType;
use ReflectionIntersectionType;
use ReflectionProperty;
use base\AutowireInterface;
use base\ArgumentResolverInterface;
use base\ExecutionFlow;
use base\ProxyInterface;
use base\RequestCacheInterface;
use AdminService\DynamicProxy;
use base\Attribute\AutowireMode;
use base\Attribute\AutowireSetter;
use base\Attribute\AutowireProperty;
use base\Attribute\PostConstruct;
use AdminService\exception\AutowireException;
use AdminService\exception\CircularDependencyException;
use AdminService\exception\ClassUnavailableException;
use Closure;

use function array_merge;
use function array_unique;
use function array_values;
use function class_exists;
use function count;
use function implode;
use function in_array;
use function interface_exists;
use function is_a;

/**
 * 自动装配器
 *
 * - 装配入口: 属性(`#[AutowireProperty]`)、Setter(`#[AutowireSetter]`)、构造后初始化方法(`#[PostConstruct]`)
 * - 注入模式: `Normal` / `Proxy` / `Deferred`; 代理类型不兼容直接抛异常, 延迟任务在根对象登记后统一刷新
 * - 初始化任务排在延迟注入任务之后, 同一对象的全部注入(含 Deferred)完成后才执行初始化
 * - 依赖方向: 本类**不依赖容器**; "类名解析(`getRealClass`)"与"按类名装配实例(`make`)"由容器以回调回填,
 *   于是 容器 → 装配器 是单向的
 * - 构建标识 `$flags` 仍以引用传递(防止依赖注入死循环), 与调用方共用同一份栈
 *
 * @access public
 * @package AdminService
 * @version 1.0.0
 */
final class Autowire implements AutowireInterface {

    /**
     * 自动注入目标注解及报错名
     *
     * 集中维护, 避免新增目标注解时漏掉 `#[Config]` 冲突检测。
     * @var array<class-string,string>
     */
    private const AUTOWIRE_TARGET_ATTRIBUTES=array(
        AutowireProperty::class=>'#[AutowireProperty]',
        AutowireSetter::class=>'#[AutowireSetter]',
        PostConstruct::class=>'#[PostConstruct]'
    );

    /**
     * 反射缓存
     * @var ReflectionCache
     */
    private ReflectionCache $reflections;

    /**
     * 容器反射元数据缓存
     * @var ContainerMetadata|null
     */
    private ?ContainerMetadata $metadata=null;

    /**
     * 真实类名解析回调(签名: string $class => string)
     * @var (Closure(string):string)|null
     */
    private ?Closure $class_resolver=null;

    /**
     * 实例解析回调(签名: string $class => object)
     * @var (Closure(string,bool,array<mixed>):object)|null
     */
    private ?Closure $instance_resolver=null;

    /**
     * 类型列表解析回调(签名: array<string>, array<mixed> => object|null)
     * @var (Closure(array<string>,array<mixed>):?object)|null
     */
    private ?Closure $type_resolver=null;

    /**
     * 非共享实例解析回调(签名: array<string> => ?object)
     * @var (Closure(array<string>):?object)|null
     */
    private ?Closure $non_shared_resolver=null;

    /**
     * 参数解析器(初始化方法的形参按类型注入时复用同一套合并规则)
     * @var ArgumentResolverInterface|null
     */
    private ?ArgumentResolverInterface $arguments=null;

    /**
     * 代理创建器回调(签名: string $class, array $args => DynamicProxy)
     * @var (Closure(string,array<mixed>):DynamicProxy)|null
     */
    private ?Closure $proxy_resolver=null;

    /**
     * 各执行流的延迟注入任务队列
     *
     * 任务只在最外层容器入口成功构建后执行; 任务内可以继续追加任务。
     * @var array<string,array<int,Closure():void>>
     */
    private array $deferred=array();

    /**
     * 各执行流是否正在刷新延迟队列(防止任务内的公共容器调用再次刷新)
     * @var array<string,bool>
     */
    private array $flushing_deferred=array();

    /**
     * 各执行流的构造后初始化任务队列
     *
     * 任务排在延迟注入任务之后执行; 一个对象自身的全部注入(含 Deferred)完成后才执行它的初始化。
     * @var array<string,array<int,Closure():void>>
     */
    private array $initializers=array();

    /**
     * 执行用户代码时压入构建栈帧的回调(签名: string $class => 弹出帧的回调或 null)
     *
     * 用于延迟 Setter 方法体与初始化方法: 执行期间压帧, 方法内的容器调用保持嵌套语义。
     * @var (Closure(string):?Closure)|null
     */
    private ?Closure $frame_resolver=null;

    /**
     * 延迟与初始化任务是否由调用方(容器)统一刷新
     *
     * 容器回填 true, 由根构建收尾统一刷新; 默认 false, 最外层 autowire() 结束即刷新。
     * @var bool
     */
    private bool $external_flush=false;

    /**
     * 当前装配调用深度(嵌套 autowire() 只在最外层刷新)
     * @var int
     */
    private int $autowire_depth=0;

    /**
     * 构造方法
     *
     * @access public
     * @param ReflectionCache|null $reflections 反射缓存(默认新建)
     * @param ContainerMetadata|null $metadata 容器反射元数据缓存
     */
    public function __construct(?ReflectionCache $reflections=null,?ContainerMetadata $metadata=null) {
        $this->reflections=$reflections??new ReflectionCache();
        $this->metadata=$metadata;
    }

    /**
     * 设置容器反射元数据缓存
     *
     * @access public
     * @param ContainerMetadata $metadata 元数据缓存
     * @return void
     */
    public function setMetadata(ContainerMetadata $metadata): void {
        $this->metadata=$metadata;
    }

    /**
     * 设置真实类名解析回调
     *
     * @access public
     * @param callable $resolver 回调(接收类名, 返回解析别名与绑定后的类名)
     * @return void
     */
    public function setClassResolver(callable $resolver): void {
        $this->class_resolver=$resolver(...);
    }

    /**
     * 设置实例解析回调
     *
     * @access public
     * @param callable $resolver 回调(接收类名, 返回可注入的实例)
     * @return void
     */
    public function setInstanceResolver(callable $resolver): void {
        $this->instance_resolver=$resolver(...);
    }

    /**
     * 设置类型列表解析回调
     *
     * @access public
     * @param callable $resolver 回调(接收类型列表与构建栈, 返回可注入实例或 null)
     * @return void
     */
    public function setTypeResolver(callable $resolver): void {
        $this->type_resolver=$resolver(...);
    }

    /**
     * 设置非共享实例解析回调
     *
     * - 由容器回填; `#[NonShared]` 标注的注入点走该回调, 每次返回新实例
     *
     * @access public
     * @param callable $resolver 回调(接收类型列表, 返回新实例或 null)
     * @return void
     */
    public function setNonSharedResolver(callable $resolver): void {
        $this->non_shared_resolver=$resolver(...);
    }

    /**
     * 设置参数解析器
     *
     * - 初始化方法的形参"按类型注入"时复用参数解析器, 与构造函数注入保持同一套规则
     * - 必须在调用 `autowire()` 之前回填
     *
     * @access public
     * @param ArgumentResolverInterface $arguments 参数解析器
     * @return void
     */
    public function setArgumentResolver(ArgumentResolverInterface $arguments): void {
        $this->arguments=$arguments;
    }

    /**
     * 设置执行用户代码时的构建栈帧回调
     *
     * - 由容器回填; 延迟 Setter 方法体与初始化方法执行期间把对象类名压入构建栈,
     *   方法内的容器调用保持嵌套语义, 自身重入仍被构建栈截断
     * - 回调接收类名, 返回弹出栈帧的回调(null 表示不入栈)
     *
     * @access public
     * @param callable $resolver 回调
     * @return void
     */
    public function setFrameResolver(callable $resolver): void {
        $this->frame_resolver=$resolver(...);
    }

    /**
     * 设置延迟与初始化任务由调用方统一刷新
     *
     * - 容器回填 true: autowire() 不自行刷新, 由根构建收尾统一刷新
     * - 默认 false: autowire() 结束即刷新, 独立使用时初始化方法无需调用方额外处理
     *
     * @access public
     * @param bool $external 是否由调用方刷新
     * @return void
     */
    public function setExternalFlush(bool $external): void {
        $this->external_flush=$external;
    }

    /**
     * 刷新延迟注入与初始化队列
     *
     * - 由容器在最外层构建成功、根对象登记之后调用
     * - 先清空延迟注入队列, 再执行一条初始化任务; 初始化可能追加新任务, 每条执行前都先清空注入队列
     * - 任务抛异常时清空剩余队列, 避免失败请求的任务污染后续请求
     *
     * @access public
     * @param string|null $key 执行流标识(null = 当前执行流)
     * @return void
     */
    public function flushDeferred(?string $key=null): void {
        $key??=ExecutionFlow::key();
        if($this->flushing_deferred[$key]??false)
            return;
        $this->flushing_deferred[$key]=true;
        try {
            while(true) {
                while(($this->deferred[$key]??array())!==array()) {
                    $task=array_shift($this->deferred[$key]);
                    $task();
                }
                unset($this->deferred[$key]);
                if(($this->initializers[$key]??array())===array())
                    break;
                $task=array_shift($this->initializers[$key]);
                $task();
            }
        } finally {
            unset($this->deferred[$key]);
            unset($this->initializers[$key]);
            unset($this->flushing_deferred[$key]);
        }
    }

    /**
     * 清空尚未执行的延迟注入与初始化任务
     *
     * 根对象构建失败时由容器调用, 避免把半成品对象的任务留到后续请求。
     *
     * @access public
     * @param string|null $key 执行流标识(null = 当前执行流)
     * @return void
     */
    public function clearDeferred(?string $key=null): void {
        $key??=ExecutionFlow::key();
        unset($this->deferred[$key]);
        unset($this->initializers[$key]);
    }

    /**
     * 追加一个延迟注入任务
     *
     * @access private
     * @param Closure $task 任务
     * @return void
     */
    private function defer(Closure $task): void {
        $this->deferred[ExecutionFlow::key()][]=$task;
    }

    /**
     * 查找目标上的自动注入注解
     *
     * @access private
     * @param ReflectionProperty|ReflectionMethod $target 属性或方法
     * @return string|null 注解名; 没有时返回 null
     */
    private function findAutowireTargetAttribute(
        ReflectionProperty|ReflectionMethod $target
    ): ?string {
        foreach(self::AUTOWIRE_TARGET_ATTRIBUTES as $attribute=>$label)
            if($target->getAttributes($attribute)!==array())
                return $label;
        return null;
    }

    /**
     * 解析真实类名(别名与绑定)
     *
     * @access private
     * @param string $class 类名或别名
     * @return string
     */
    private function resolveClass(string $class): string {
        if($this->class_resolver===null)
            return $class;
        return ($this->class_resolver)($class);
    }

    /**
     * 按类名装配出实例(由容器回填的回调完成)
     *
     * - `$is_force` 与 `$flags` 必须一并透传: `$flags` 是**引用**的构建栈, 用于阻断依赖注入死循环
     *   (丢了这个参数, 相互依赖的属性注入会无限递归)
     *
     * @access private
     * @param string $class 类名或别名
     * @param bool $is_force 是否强制新建
     * @param array<mixed> $flags 构建标识(引用传递)
     * @return object
     */
    private function resolveInstance(string $class,bool $is_force=false,array &$flags=array()): object {
        if($this->instance_resolver!==null)
            return ($this->instance_resolver)($class,$is_force,$flags);
        // 未回填回调时退化为无参实例化(与"容器未就绪"的旧行为一致)
        return $this->reflections->getClass($class)->newInstance();
    }

    /**
     * 非共享解析: 每次返回一个新实例
     *
     * - 未回填回调(独立使用本组件)时返回 null, 由调用方按"无可注入类型"报错
     *
     * @access private
     * @param array<string> $types 类型列表
     * @return object|null
     */
    private function resolveNonShared(array $types): ?object {
        if($this->non_shared_resolver===null)
            return null;
        return ($this->non_shared_resolver)($types);
    }

    /**
     * 自动注入
     * 
     * @access protected
     * @param object $instance 需要注入属性的对象实例
     * @param array<mixed> $flags 标识(请不要传入该参数,该参数主要用于防止依赖注入死循环)
     * @throws Exception
     * @return void
     */
    public function autowire(object $instance,array &$flags=[]): void {
        $outermost=$this->autowire_depth===0;
        $this->autowire_depth++;
        try {
            // 获取对象的反射
            $ref=$this->reflections->getObject($instance);
            if($this->metadata!==null) {
                $meta=$this->metadata->getClass($ref->getName());
                if($meta['properties']!==array()||$meta['setters']!==array()||$meta['methods']!==array()) {
                    $properties=array();
                    foreach($meta['properties'] as $property_meta) {
                        $declaring=$property_meta['declaring'];
                        $declaring_ref=$this->reflections->getClass($declaring);
                        if($declaring_ref->hasProperty($property_meta['name']))
                            $properties[]=$declaring_ref->getProperty($property_meta['name']);
                    }
                    $setters=array();
                    foreach($meta['setters'] as $name)
                        $setters[]=$ref->getMethod($name);
                    $methods=array();
                    foreach($meta['methods'] as $name)
                        $methods[]=$ref->getMethod($name);
                    $this->autowireProperty($properties,$instance,$ref,$flags);
                    $this->autowireSetter($setters,$instance,$ref,$flags);
                    $this->autowireInitializer($methods,$instance,$ref);
                }
            } else {
                // 获取类及父类声明的属性
                $properties=$this->collectProperties($ref);
                // 自动注入属性
                $this->autowireProperty($properties,$instance,$ref,$flags);
                // 获取类的所有方法
                $methods=$ref->getMethods();
                // 自动注入Setter方法
                $this->autowireSetter($methods,$instance,$ref,$flags);
                // 登记初始化方法任务(#[PostConstruct])
                $this->autowireInitializer($methods,$instance,$ref);
            }
        } finally {
            $this->autowire_depth--;
        }
        // 独立使用(无容器)时只在最外层装配成功后刷新; 容器路径由根构建收尾统一刷新
        if($outermost&&!$this->external_flush)
            $this->flushDeferred();
    }

    /**
     * 收集类及父类声明的属性
     *
     * @access private
     * @param ReflectionClass<object> $ref 类反射
     * @return array<ReflectionProperty>
     */
    private function collectProperties(ReflectionClass $ref): array {
        $properties=array();
        for($class=$ref;$class!==false;$class=$class->getParentClass()) {
            foreach($class->getProperties() as $property) {
                if($property->getDeclaringClass()->getName()!==$class->getName())
                    continue;
                $properties[]=$property;
            }
        }
        return $properties;
    }

    /**
     * 将反射类型转为类型数组
     *
     * @access protected
     * @param ?ReflectionType $type 反射类型实例
     * @param bool $allow_builtin 是否允许返回内置类型
     * @return array<string> 类型名数组(交叉分支成员以 `&` 连接)
     */
    private function reflectionTypeToArray(
        ?ReflectionType $type,
        bool $allow_builtin=true
    ): array {
        if($type instanceof ReflectionNamedType) {
            $name=$type->getName();
            if(!$allow_builtin&&$type->isBuiltin())
                return [];
            $types=[$name];
            if($allow_builtin&&$type->allowsNull()&&$name!=='null') {
                $types[]='null';
            }
            return $types;
        }
        if($type instanceof ReflectionIntersectionType) {
            $members=[];
            foreach($type->getTypes() as $t) {
                if(!$t instanceof ReflectionNamedType)
                    continue;
                if(!$allow_builtin&&$t->isBuiltin())
                    return [];
                $members[]=$t->getName();
            }
            return $members===[]?[]:[implode('&',$members)];
        }
        if($type instanceof ReflectionUnionType) {
            $types=[];
            foreach($type->getTypes() as $t) {
                $types=array_merge($types,$this->reflectionTypeToArray($t,$allow_builtin));
            }
            // 去重
            return array_values(array_unique($types));
        }
        // 其他
        return [];
    }

    /**
     * 将 self / parent / static 解析为声明类对应的真实类名
     *
     * @access private
     * @param array<string> $types 类型列表
     * @param ReflectionClass $declaring 声明类
     * @return array<string>
     */
    private function resolveRelativeTypes(array $types,ReflectionClass $declaring): array {
        return TypeExpression::resolveRelative($types,$declaring);
    }

    /**
     * 取注入目标的声明类
     *
     * @access private
     * @param ReflectionProperty|ReflectionParameter $parameter 属性或形参
     * @param ReflectionClass $fallback 回退类
     * @return ReflectionClass
     */
    private function declaringClassFor(ReflectionProperty|ReflectionParameter $parameter,ReflectionClass $fallback): ReflectionClass {
        if($parameter instanceof ReflectionProperty)
            return $parameter->getDeclaringClass()??$fallback;
        $function=$parameter->getDeclaringFunction();
        if($function instanceof ReflectionMethod)
            return $function->getDeclaringClass();
        return $fallback;
    }

    /**
     * 类型是否包含交叉类型(含 DNF 分支)
     *
     * 交叉类型当前未实现 AND 语义; 代理注入至少不能把它误当成"无类型"而静默放行。
     *
     * @access private
     * @param ReflectionType|null $type 反射类型
     * @return bool
     */
    private function hasIntersectionType(?ReflectionType $type): bool {
        if($type instanceof ReflectionIntersectionType)
            return true;
        if($type instanceof ReflectionUnionType) {
            foreach($type->getTypes() as $t)
                if($this->hasIntersectionType($t))
                    return true;
        }
        return false;
    }

    /**
     * 代理声明类型是否兼容
     *
     * - 未声明类型: 兼容
     * - 代理契约 / `DynamicProxy` / `mixed` / `object`: 兼容
     * - 联合类型: 必须包含代理契约或 `DynamicProxy`
     * - 交叉类型 / DNF: 当前不支持
     *
     * @access private
     * @param ReflectionType|null $type 反射类型
     * @param array<string> $type_array 已解析的非内置类型
     * @return bool
     */
    private function isProxyTypeCompatible(?ReflectionType $type,array $type_array): bool {
        if($type===null)
            return true;
        if($this->hasIntersectionType($type))
            return false;
        if($type instanceof ReflectionNamedType) {
            if($type->isBuiltin())
                return in_array($type->getName(),array('mixed','object'),true);
            return $this->isProxyType($type->getName())
                ||$this->hasProxyType($type_array);
        }
        if($type instanceof ReflectionUnionType)
            return $this->hasProxyType($type_array);
        return false;
    }

    /**
     * 类名是否为代理类型
     *
     * @access private
     * @param string $name 类名
     * @return bool
     */
    private function isProxyType(string $name): bool {
        return $name===DynamicProxy::class||$name===ProxyInterface::class;
    }

    /**
     * 类型列表是否包含代理类型
     *
     * @access private
     * @param array<string> $type_array 类型名列表
     * @return bool
     */
    private function hasProxyType(array $type_array): bool {
        foreach($type_array as $name) {
            if($this->isProxyType($name))
                return true;
        }
        return false;
    }

    /**
     * 通过类型和注解构造一个自动注入的参数
     *
     * - `Normal`: 直接解析真实对象
     * - `Proxy`: 严格校验代理类型; 失败直接抛异常, 不回落普通注入
     * - `Deferred`: 不在这里解析, 由调用方登记延迟任务
     *
     * @access protected
     * @param ReflectionProperty|ReflectionParameter $parameter 反射参数实例
     * @param ReflectionClass<object> $ref 需要注入属性的反射类实例
     * @param ?string $explicit_class 显式标注的类名
     * @param AutowireMode $mode 注入模式
     * @param array<mixed> $flags 标识(请不要传入该参数,该参数主要用于防止依赖注入死循环)
     * @param bool $non_shared 是否要求独立实例
     * @throws AutowireException
     * @return object
     */
    private function getReflectionPropertyValue(
        ReflectionProperty|ReflectionParameter $parameter,
        ReflectionClass $ref,
        ?string $explicit_class=null,
        AutowireMode $mode=AutowireMode::Normal,
        array &$flags=[],
        bool $non_shared=false
    ): object {
        try {
            // 获取属性的类型
            $type=$parameter->getType();
            $type_array=$this->reflectionTypeToArray($type,false);
            $type_array=$this->resolveRelativeTypes(
                $type_array,
                $this->declaringClassFor($parameter,$ref)
            );
            if($mode===AutowireMode::Deferred)
                throw new AutowireException(
                    'Deferred injection for parameter "'.$parameter->getName().'" of class "'.
                    $ref->getName().'" must be queued by the autowire layer.',
                );
            if($mode===AutowireMode::Proxy) {
                // 代理必须有显式目标类; 不能从 DynamicProxy 类型或属性名猜目标
                if($explicit_class===null)
                    throw new AutowireException(
                        'Dynamic proxy injection for parameter "'.$parameter->getName().'" of class "'.
                        $ref->getName().'" requires an explicit class name.',
                    );
                // 交叉类型当前没有 AND 解析, 不能把它当"无类型"静默放行
                if($this->hasIntersectionType($type))
                    throw new AutowireException(
                        'Dynamic proxy injection for parameter "'.$parameter->getName().'" of class "'.
                        $ref->getName().'" does not support intersection types.',
                    );
                // 只允许未声明类型、DynamicProxy / mixed / object 类型, 或包含 DynamicProxy 的联合类型
                if(!$this->isProxyTypeCompatible($type,$type_array))
                    throw new AutowireException(
                        'Dynamic proxy injection for parameter "'.$parameter->getName().'" of class "'.
                        $ref->getName().'" is not compatible with type "'.(string)$type.'"; '.
                        'the type must be DynamicProxy, mixed, object, untyped, '.
                        'or a union containing DynamicProxy.',
                    );
                $explicit_class=$this->resolveClass($explicit_class);
                return $this->proxy($explicit_class);
            }
            if($explicit_class!==null) {
                $explicit_class=$this->resolveClass($explicit_class);
                if(!empty($type_array)) {
                    if(TypeExpression::matchesClass($explicit_class,$type_array)) {
                        // 直接注入并跳出循环
                        return $non_shared
                            ?$this->nonSharedValue(array($explicit_class),$parameter,$ref)
                            :$this->resolveInstance($explicit_class,false,$flags);
                    }
                    // 显式指定的类与声明类型不兼容: 不能静默改注入另一个实现
                    throw new AutowireException(
                        'Explicit class "'.$explicit_class.'" is not compatible with parameter "'.
                        $parameter->getName().'" of class "'.$ref->getName().'".',
                    );
                }
                // 未声明类型: 使用显式类
                return $non_shared
                    ?$this->nonSharedValue(array($explicit_class),$parameter,$ref)
                    :$this->resolveInstance($explicit_class,false,$flags);
            }
            // 判断允许的类型是否为空
            if(empty($type_array))
                throw new AutowireException(
                'Parameter "'.$parameter->getName().'" of class "'.$ref->getName().
                '" has no type declaration and no class name is specified.',
            );
            // 如果没有指定类名,则按可解析性选择类型分支
            if($non_shared) {
                $instance=$this->resolveNonShared($type_array);
                if($instance!==null)
                    return $instance;
                throw new AutowireException(
                    'No injectable type found for parameter "'.$parameter->getName().'" of class "'.
                    $ref->getName().'".',
                );
            }
            if($this->type_resolver!==null) {
                $instance=($this->type_resolver)($type_array,$flags);
                if($instance!==null)
                    return $instance;
            } else {
                $first_failure=null;
                foreach($type_array as $type) {
                    try {
                        $class_name=$this->resolveStandaloneClass($type);
                        if($class_name===null)
                            continue;
                        return $this->resolveInstance($class_name,false,$flags);
                    } catch(AutowireException|CircularDependencyException|ClassUnavailableException|\ReflectionException|\ArgumentCountError $e) {
                        // 只有"该分支无法构造"时继续尝试; 构造过程的其它异常直接外抛
                        $first_failure??=$e;
                        continue;
                    }
                }
                throw new AutowireException(
                    'No injectable type found for parameter "'.$parameter->getName().'" of class "'.
                    $ref->getName().'".',
                    0,
                    array(
                        'parameter'=>$parameter->getName(),
                        'class'=>$ref->getName(),
                        'types'=>$type_array
                    ),
                    $first_failure
                );
            }
            throw new AutowireException(
                'No injectable type found for parameter "'.$parameter->getName().'" of class "'.
                $ref->getName().'".',
            );
        } catch(CircularDependencyException $e) {
            // 循环依赖按异常类型驱动可选参数回落, 包裹成 AutowireException 会使回落失效
            throw $e;
        } catch(Exception $e) {
            $data=$e instanceof AutowireException?$e->getData():array();
            $data['property']=$parameter->getName();
            $data['class']=$ref->getName();
            throw new AutowireException(
                $e->getMessage(),
                0,
                $data,
                $e
            );
        }
    }

    /**
     * 解析独立装配时的单个联合分支
     *
     * - 非交叉分支沿用类名解析回调
     * - 交叉分支先检查成员中的具体类, 再通过类查找器查找同时满足全部成员的实现
     *
     * @access private
     * @param string $type 类型分支
     * @return string|null 可解析的类名
     */
    private function resolveStandaloneClass(string $type): ?string {
        if(!TypeExpression::isIntersection($type))
            return $this->resolveClass($type);
        $members=array();
        foreach(TypeExpression::members($type) as $member) {
            $resolved=$this->resolveClass($member);
            if(!class_exists($resolved)&&!interface_exists($resolved))
                return null;
            $members[]=$resolved;
        }
        $members=array_values(array_unique($members));
        foreach($members as $member) {
            if(!class_exists($member)||!$this->reflections->getClass($member)->isInstantiable())
                continue;
            $ok=true;
            foreach($members as $required) {
                if(!is_a($member,$required,true)) {
                    $ok=false;
                    break;
                }
            }
            if($ok)
                return $member;
        }
        $finder=new ClassFinder($this->reflections);
        if($this->class_resolver!==null)
            $finder->setClassResolver($this->class_resolver);
        return $finder->getFirstInstantiableClass(array($type));
    }

    /**
     * 非共享解析结果(不可解析时抛异常)
     *
     * @access private
     * @param array<string> $types 类型列表
     * @param ReflectionProperty|ReflectionParameter $parameter 注入目标
     * @param ReflectionClass<object> $ref 目标对象反射类
     * @return object
     * @throws AutowireException 没有可注入类型
     */
    private function nonSharedValue(array $types,ReflectionProperty|ReflectionParameter $parameter,ReflectionClass $ref): object {
        $instance=$this->resolveNonShared($types);
        if($instance!==null)
            return $instance;
        throw new AutowireException(
            'No injectable type found for parameter "'.$parameter->getName().'" of class "'.
            $ref->getName().'".',
        );
    }

    /**
     * 登记属性延迟注入任务
     *
     * @access private
     * @param ReflectionProperty $property 属性
     * @param object $instance 目标对象
     * @param ReflectionClass<object> $ref 目标对象的反射类
     * @param ?string $explicit_class 显式类名
     * @return void
     */
    private function deferProperty(
        ReflectionProperty $property,
        object $instance,
        ReflectionClass $ref,
        ?string $explicit_class
    ): void {
        $this->defer(function() use($property,$instance,$ref,$explicit_class): void {
            try {
                $flags=array();
                $value=$this->getReflectionPropertyValue(
                    $property,
                    $ref,
                    $explicit_class,
                    AutowireMode::Normal,
                    $flags
                );
                $property->setValue($instance,$value);
            } catch(\Throwable $e) {
                throw new AutowireException(
                    'Deferred injection failed for property "'.$property->getName().'" of class "'.
                    $ref->getName().'": '.$e->getMessage(),
                    0,
                    array(
                        'property'=>$property->getName(),
                        'class'=>$ref->getName(),
                        'mode'=>AutowireMode::Deferred->value
                    ),
                    $e
                );
            }
        });
    }

    /**
     * 登记方法延迟注入任务
     *
     * @access private
     * @param ReflectionMethod $method 目标方法
     * @param object $instance 目标对象
     * @param ReflectionClass<object> $ref 目标对象的反射类
     * @param ReflectionParameter $parameter 方法的唯一形参
     * @param ?string $explicit_class 显式类名
     * @return void
     */
    private function deferMethod(
        ReflectionMethod $method,
        object $instance,
        ReflectionClass $ref,
        ReflectionParameter $parameter,
        ?string $explicit_class
    ): void {
        $this->defer(function() use($method,$instance,$ref,$parameter,$explicit_class): void {
            $exit=null;
            try {
                $flags=array();
                $value=$this->getReflectionPropertyValue(
                    $parameter,
                    $ref,
                    $explicit_class,
                    AutowireMode::Normal,
                    $flags
                );
                // Setter 方法体属于用户代码: 压帧后方法内的容器调用保持嵌套语义
                $exit=$this->frame_resolver!==null?($this->frame_resolver)($ref->getName()):null;
                $method->invoke($instance,$value);
            } catch(\Throwable $e) {
                throw new AutowireException(
                    'Deferred injection failed for setter "'.$method->getName().'" of class "'.
                    $ref->getName().'": '.$e->getMessage(),
                    0,
                    array(
                        'method'=>$method->getName(),
                        'class'=>$ref->getName(),
                        'mode'=>AutowireMode::Deferred->value
                    ),
                    $e
                );
            } finally {
                if($exit!==null)
                    $exit();
            }
        });
    }

    /**
     * 登记初始化方法任务
     *
     * - 任务排在延迟注入任务之后, 由 `flushDeferred()` 统一执行
     * - 执行期间压入构建栈帧(容器回填的回调), 方法内的容器调用保持嵌套语义
     *
     * @access private
     * @param ReflectionMethod $method 方法
     * @param object $instance 目标对象
     * @param ReflectionClass<object> $ref 目标对象的反射类
     * @param array<ReflectionParameter> $params 方法形参
     * @return void
     */
    private function deferInitializer(
        ReflectionMethod $method,
        object $instance,
        ReflectionClass $ref,
        array $params
    ): void {
        $this->initializers[ExecutionFlow::key()][]=function() use($method,$instance,$ref,$params): void {
            $exit=$this->frame_resolver!==null
                ?($this->frame_resolver)($ref->getName())
                :null;
            try {
                $args=$params===array()?array():$this->arguments->merge($params,array(),true);
                $method->invokeArgs($instance,$args);
            } catch(CircularDependencyException $e) {
                // 循环依赖按异常类型驱动可选参数回落, 包裹成 AutowireException 会使回落失效
                throw $e;
            } catch(\Throwable $e) {
                throw new AutowireException(
                    'PostConstruct method "'.$method->getName().'" of class "'.$ref->getName().
                    '" failed: '.$e->getMessage(),
                    0,
                    array(
                        'method'=>$method->getName(),
                        'class'=>$ref->getName()
                    ),
                    $e
                );
            } finally {
                if($exit!==null)
                    $exit();
            }
        };
    }

    /**
     * 自动注入属性
     * 
     * @access protected
     * @param array<ReflectionProperty> $properties 需要注入属性的反射实例数组
     * @param object $instance 需要注入属性的对象实例
     * @param ReflectionClass<object> $ref 需要注入属性的反射类实例
     * @param array<mixed> $flags 标识(请不要传入该参数,该参数主要用于防止依赖注入死循环)
     * @throws AutowireException
     * @return void
     */
    private function autowireProperty(
        array $properties,
        object $instance,
        ReflectionClass $ref,
        array &$flags=[]
    ): void {
        foreach($properties as $property) {
            // 配置项注入: #[Config('键')] 标在属性上
            $config=$this->arguments?->configAttribute($property);
            if($config!==null) {
                // 同一属性再标自动注入目标注解属自相矛盾(一个属性不能既是配置值又是注入的服务对象)
                $conflict=$this->findAutowireTargetAttribute($property);
                if($conflict!==null)
                    throw new AutowireException(
                        'Property "'.$property->getName().'" of class "'.$ref->getName().
                        '" cannot be annotated with both #[Config] and '.$conflict.'.',
                    );
                $types=$this->arguments->getStandardTypes($this->reflectionTypeToArray($property->getType(),false));
                // 键缺失时的取值顺序: 注解 default: > 属性自身默认值 > null
                $fallback=$property->hasDefaultValue()?$property->getDefaultValue():null;
                $property->setValue($instance,$this->arguments->configValue($config,$types,$fallback));
                continue;
            }
            // 获取属性是否有 AutowireProperty 标签
            $attributes=$property->getAttributes(AutowireProperty::class);
            if(empty($attributes))
                continue;
            // 获取 AutowireProperty 实例
            $autowire_attr=$attributes[0]->newInstance();
            // 获取需要注入的对象
            $explicit_class=$autowire_attr->getName();
            $mode=$autowire_attr->getMode();
            $scope=RequestCacheScopeResolver::forProperty($property);
            $non_shared=NonSharedResolver::forProperty($property);
            if($property->isPromoted()&&$scope!==null)
                throw new AutowireException(
                    'RequestCacheScope on promoted property "'.$property->getName().'" of class "'.$ref->getName().
                    '" must be declared on the constructor parameter without #[AutowireProperty].',
                );
            if($scope!==null&&$mode!==AutowireMode::Normal)
                throw new AutowireException(
                    'RequestCacheScope on property "'.$property->getName().'" of class "'.$ref->getName().
                    '" only supports AutowireMode::Normal.',
                );
            if($scope!==null&&$non_shared)
                throw new AutowireException(
                    'Property "'.$property->getName().'" of class "'.$ref->getName().
                    '" cannot be annotated with both NonShared and RequestCacheScope.',
                );
            if($property->isPromoted()&&$non_shared)
                throw new AutowireException(
                    'NonShared on promoted property "'.$property->getName().'" of class "'.$ref->getName().
                    '" must be declared on the constructor parameter without #[AutowireProperty].',
                );
            if($non_shared&&$mode!==AutowireMode::Normal)
                throw new AutowireException(
                    'NonShared on property "'.$property->getName().'" of class "'.$ref->getName().
                    '" only supports AutowireMode::Normal.',
                );
            if($mode===AutowireMode::Deferred) {
                $this->deferProperty($property,$instance,$ref,$explicit_class);
                continue;
            }
            $make_object=$this->getReflectionPropertyValue(
                $property,
                $ref,
                $explicit_class,
                $mode,
                $flags,
                $non_shared
            );
            if($scope!==null)
                $make_object=$this->scopeRequestCache(
                    $make_object,
                    $scope,
                    'property "'.$property->getName().'"',
                    $ref
                );
            // 注入对象
            $property->setValue($instance, $make_object);
        }
    }

    /**
     * 自动Setter注入
     * 
     * @access protected
     * @param array<ReflectionMethod> $methods 需要注入属性的反射实例数组
     * @param object $instance 需要注入属性的对象实例
     * @param ReflectionClass<object> $ref 需要注入属性的反射类实例
     * @param array<mixed> $flags 标识(请不要传入该参数,该参数主要用于防止依赖注入死循环)
     * @throws AutowireException
     * @return void
     */
    private function autowireSetter(
        array $methods,
        object $instance,
        ReflectionClass $ref,
        array &$flags=[]
    ): void {
        $method=null;
        try{
            foreach($methods as $method) {
                // 配置项注入: #[Config('键')] 标在 Setter 方法上, 方法唯一的形参收到配置值
                $config=$this->arguments?->configAttribute($method);
                if($config!==null) {
                    // 一个方法上不能同时挂 #[Config] 与自动注入目标注解:
                    // 前者是"注入配置值的 setter", 后者是"注入服务对象的 setter 或初始化方法", 语义冲突
                    $conflict=$this->findAutowireTargetAttribute($method);
                    if($conflict!==null)
                        throw new AutowireException(
                            'Method "'.$method->getName().'" of class "'.$ref->getName().
                            '" cannot be annotated with both #[Config] and '.$conflict.'.',
                        );
                    $params=$method->getParameters();
                    if(count($params)!==1)
                        throw new AutowireException(
                            'Method "'.$method->getName().'" of class "'.$ref->getName().
                            '" with #[Config] must have exactly one parameter.',
                        );
                    $param=$params[0];
                    if(RequestCacheScopeResolver::forParameter($param)!==null)
                        throw new AutowireException(
                            'RequestCacheScope cannot be combined with #[Config] on parameter "'.$param->getName().
                            '" of method "'.$method->getName().'" of class "'.$ref->getName().'".',
                        );
                    if(NonSharedResolver::forParameter($param))
                        throw new AutowireException(
                            'NonShared cannot be combined with #[Config] on parameter "'.$param->getName().
                            '" of method "'.$method->getName().'" of class "'.$ref->getName().'".',
                        );
                    $types=$this->arguments->getStandardTypes($this->reflectionTypeToArray($param->getType(),false));
                    $method->invoke($instance,$this->arguments->configValue(
                        $config,
                        $types,
                        $param->isDefaultValueAvailable()?$param->getDefaultValue():null
                    ));
                    continue;
                }
                // 获取属性是否有 AutowireSetter 标签
                $attributes=$method->getAttributes(AutowireSetter::class);
                if(empty($attributes))
                    continue;
                // 同一方法既当 Setter 又当初始化方法会被重复处理, 属自相矛盾, 直接报错
                if($method->getAttributes(PostConstruct::class)!==array())
                    throw new AutowireException(
                        'Method "'.$method->getName().'" of class "'.$ref->getName().
                        '" cannot be annotated with both #[AutowireSetter] and #[PostConstruct].',
                    );
                // 判断参数是否为一个类名或接口名
                $params=$method->getParameters();
                if(count($params)!==1)
                    throw new AutowireException(
                        'Setter method "'.$method->getName().'" of class "'.$ref->getName().
                        '" must have exactly one parameter.',
                    );
                $param=$params[0];
                // 形参上的 #[Config] 在"AutowireSetter 注入服务对象"这条路径不会被应用(静默失效), 直接报错
                if($this->arguments?->configAttribute($param)!==null)
                    throw new AutowireException(
                        'Parameter "'.$param->getName().'" of method "'.$method->getName().'" of class "'.$ref->getName().
                        '" is annotated with #[Config], which is not applied here: annotate the method itself with #[Config] to inject a config value.',
                    );
                // 获取 AutowireSetter 实例并注入
                $autowire_attr=$attributes[0]->newInstance();
                $this->injectMethodDependency($method,$instance,$ref,$param,$autowire_attr,$flags);
            }
        } catch(CircularDependencyException $e) {
            // 循环依赖按异常类型驱动可选参数回落, 包裹成 AutowireException 会使回落失效
            throw $e;
        } catch(Exception $e) {
            $data=$e instanceof AutowireException?$e->getData():array();
            $data['property']=$method?->getName();
            $data['class']=$ref->getName();
            throw new AutowireException(
                $e->getMessage(),
                0,
                $data,
                $e
            );
        }
    }

    /**
     * 自动初始化方法注入(构造后初始化)
     *
     * - `#[PostConstruct]`: 方法在对象全部注入(含 Deferred)完成后调用; 形参按类型注入, 与构造函数注入一致, 形参上的 `#[Config]` 生效
     * - 无参方法不需要参数解析器; 带参方法缺少解析器时直接抛异常
     * - 本阶段只登记任务, 解析与调用由 `flushDeferred()` 统一执行
     *
     * @access private
     * @param array<ReflectionMethod> $methods 需要检查的方法反射实例数组
     * @param object $instance 需要注入方法的对象实例
     * @param ReflectionClass<object> $ref 需要注入方法的反射类实例
     * @throws AutowireException
     * @return void
     */
    private function autowireInitializer(
        array $methods,
        object $instance,
        ReflectionClass $ref
    ): void {
        $method=null;
        try {
            foreach($methods as $method) {
                if($method->getAttributes(PostConstruct::class)===array())
                    continue;
                // 防御性检查: autowireSetter() 已经拒绝 Setter + 初始化, 这里防止绕过入口
                if($method->getAttributes(AutowireSetter::class)!==array())
                    throw new AutowireException(
                        'Method "'.$method->getName().'" of class "'.$ref->getName().
                        '" cannot be annotated with both #[AutowireSetter] and #[PostConstruct].',
                    );
                $params=$method->getParameters();
                if($params!==array()&&$this->arguments===null)
                    throw new AutowireException(
                        'Method "'.$method->getName().'" of class "'.$ref->getName().
                        '" uses #[PostConstruct] but no ArgumentResolver is configured.',
                    );
                $this->deferInitializer($method,$instance,$ref,$params);
            }
        } catch(CircularDependencyException $e) {
            // 循环依赖按异常类型驱动可选参数回落, 包裹成 AutowireException 会使回落失效
            throw $e;
        } catch(Exception $e) {
            $data=$e instanceof AutowireException?$e->getData():array();
            $data['method']=$method?->getName();
            $data['class']=$ref->getName();
            throw new AutowireException(
                $e->getMessage(),
                0,
                $data,
                $e
            );
        }
    }

    /**
     * 注入方法上的单个显式依赖
     *
     * - `Deferred` 登记到当前执行流, 其余模式立即解析并调用
     *
     * @access private
     * @param ReflectionMethod $method 目标方法
     * @param object $instance 目标对象
     * @param ReflectionClass<object> $ref 目标对象的反射类
     * @param ReflectionParameter $parameter 方法的唯一形参
     * @param AutowireSetter $attribute 注入注解
     * @param array<mixed> $flags 标识(请不要传入该参数,该参数主要用于防止依赖注入死循环)
     * @return void
     * @throws AutowireException
     */
    private function injectMethodDependency(
        ReflectionMethod $method,
        object $instance,
        ReflectionClass $ref,
        ReflectionParameter $parameter,
        AutowireSetter $attribute,
        array &$flags
    ): void {
        $explicit_class=$attribute->getName();
        $mode=$attribute->getMode();
        $scope=RequestCacheScopeResolver::forParameter($parameter);
        $non_shared=NonSharedResolver::forParameter($parameter);
        if($scope!==null&&$mode!==AutowireMode::Normal)
            throw new AutowireException(
                'RequestCacheScope on parameter "'.$parameter->getName().'" of method "'.$method->getName().
                '" of class "'.$ref->getName().'" only supports AutowireMode::Normal.',
            );
        if($scope!==null&&$non_shared)
            throw new AutowireException(
                'Parameter "'.$parameter->getName().'" of method "'.$method->getName().'" of class "'.
                $ref->getName().'" cannot be annotated with both NonShared and RequestCacheScope.',
            );
        if($non_shared&&$mode!==AutowireMode::Normal)
            throw new AutowireException(
                'NonShared on parameter "'.$parameter->getName().'" of method "'.$method->getName().
                '" of class "'.$ref->getName().'" only supports AutowireMode::Normal.',
            );
        if($non_shared&&$parameter->isVariadic())
            throw new AutowireException(
                'NonShared cannot be used on variadic parameter "'.$parameter->getName().
                '" of method "'.$method->getName().'" of class "'.$ref->getName().'".',
            );
        if($mode===AutowireMode::Deferred) {
            $this->deferMethod($method,$instance,$ref,$parameter,$explicit_class);
            return;
        }
        $value=$this->getReflectionPropertyValue($parameter,$ref,$explicit_class,$mode,$flags,$non_shared);
        if($scope!==null)
            $value=$this->scopeRequestCache(
                $value,
                $scope,
                'parameter "'.$parameter->getName().'" of method "'.$method->getName().'"',
                $ref
            );
        $method->invoke($instance,$value);
    }

    /**
     * 将请求级缓存解析结果套用作用域
     *
     * @access private
     * @param object $value 解析结果
     * @param string $scope 作用域
     * @param string $target 注入点描述
     * @param ReflectionClass<object> $ref 目标对象反射类
     * @return object
     * @throws AutowireException 结果不是请求级缓存
     */
    private function scopeRequestCache(object $value,string $scope,string $target,ReflectionClass $ref): object {
        if(!$value instanceof RequestCacheInterface)
            throw new AutowireException(
                'RequestCacheScope on '.$target.' of class "'.$ref->getName().'" did not resolve to RequestCacheInterface.',
            );
        return $value->scope($scope);
    }

    /**
     * 生成一个类的代理实例
     *
     * - 与 `#[AutowireProperty(类名, mode: AutowireMode::Proxy)]` 等目标注解配套
     * - 声明类型必须是 `DynamicProxy`、`mixed` / `object`、无类型, 或包含 `DynamicProxy` 的联合类型;
     *   具体类型与交叉类型(如 `A&DynamicProxy`)在装配阶段直接抛 `AutowireException`,
     *   不会退化成普通对象注入
     * - 代理通常由**容器**创建(容器会把自身注入代理, 代理因此不再反向依赖静态门面);
     *   未回填创建器时退化为直接 `new`(此时代理在使用前需要自行绑定容器)
     *
     * @access public
     * @template T of object
     * @param class-string<T> $name 类名
     * @param array<mixed> $args 构造函数参数
     * @return DynamicProxy<T>
     * @throws Exception
     */
    public function proxy(string $name,array $args=array()): DynamicProxy {
        if($this->proxy_resolver!==null)
            return ($this->proxy_resolver)($name,$args);
        return new DynamicProxy($name,...$args);
    }

    /**
     * 设置代理创建器
     *
     * - 由容器回填, 使代理拿到容器(与 `setClassResolver()` / `setInstanceResolver()` 同一套路)
     *
     * @access public
     * @param callable $resolver 回调(接收类名与构造参数, 返回代理实例)
     * @return void
     */
    public function setProxyResolver(callable $resolver): void {
        $this->proxy_resolver=$resolver(...);
    }
}
