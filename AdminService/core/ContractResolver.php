<?php

namespace AdminService;

use Closure;
use base\Dto\RequestDtoInterface;

use function array_unique;
use function array_values;
use function class_exists;
use function interface_exists;
use function is_subclass_of;

/**
 * 契约解析器
 *
 * - 职责: 按类型分支查找已登记实例、交叉类型实例或绑定实现; 解析请求 DTO 类型分支
 * - 依赖方向: 本类不依赖容器; 类名解析、实例查找、实例扫描与工厂构建由容器以回调注入
 * - 只服务 `core/` 内部, 因此不抽契约
 *
 * @access public
 * @package AdminService
 * @version 1.0.0
 */
final class ContractResolver {

    /**
     * 反射缓存
     * @var ReflectionCache
     */
    private ReflectionCache $reflections;

    /**
     * 请求 DTO 类型解析缓存(类型表达式 → [候选类, 是否命中 DTO 接口])
     *
     * - 仅依赖已加载的类层级, 进程内只读
     * @var array<string,array{0:class-string|null,1:bool}>
     */
    private array $dto_class_cache=array();

    /**
     * 真实类名解析回调(签名: string $class => string)
     * @var (Closure(string):string)|null
     */
    private ?Closure $class_resolver=null;

    /**
     * 按名称查已登记实例的回调(签名: string $name => object|null)
     * @var (Closure(string):?object)|null
     */
    private ?Closure $instance_finder=null;

    /**
     * 扫描满足条件的已登记实例的回调(签名: (callable(object):bool, list<string>): ?object)
     * @var (Closure(callable(object):bool,list<string>):?object)|null
     */
    private ?Closure $matching_instance_finder=null;

    /**
     * 校验候选实例是否可用于本次查询的回调(签名: (object, list<string>): bool)
     * @var (Closure(object,list<string>):bool)|null
     */
    private ?Closure $instance_acceptor=null;

    /**
     * 按名称构建工厂绑定的回调(签名: (string $name, ?string $key): ?object)
     * @var (Closure(string,?string):?object)|null
     */
    private ?Closure $factory_builder=null;

    /**
     * 构造方法
     *
     * @access public
     * @param ReflectionCache|null $reflections 反射缓存(默认新建)
     */
    public function __construct(?ReflectionCache $reflections=null) {
        $this->reflections=$reflections??new ReflectionCache();
    }

    /**
     * 设置真实类名解析回调
     *
     * @access public
     * @param callable(string):string $resolver 回调(接收类名, 返回解析别名与绑定后的类名)
     * @return void
     */
    public function setClassResolver(callable $resolver): void {
        $this->class_resolver=$resolver(...);
    }

    /**
     * 设置已登记实例查找回调
     *
     * @access public
     * @param callable(string):?object $finder 回调(接收名称, 返回已登记实例)
     * @return void
     */
    public function setInstanceFinder(callable $finder): void {
        $this->instance_finder=$finder(...);
    }

    /**
     * 设置满足条件的实例扫描回调
     *
     * @access public
     * @param callable(callable(object):bool,list<string>):?object $finder 回调(接收判定回调与查询契约名, 返回首个满足条件的已登记实例)
     * @return void
     */
    public function setMatchingInstanceFinder(callable $finder): void {
        $this->matching_instance_finder=$finder(...);
    }

    /**
     * 设置候选实例校验回调
     *
     * @access public
     * @param callable(object,list<string>):bool $acceptor 回调(接收候选实例与查询契约名, 返回是否可复用)
     * @return void
     */
    public function setInstanceAcceptor(callable $acceptor): void {
        $this->instance_acceptor=$acceptor(...);
    }

    /**
     * 设置工厂绑定构建回调
     *
     * - 回调在名称未绑定闭包工厂时返回 null
     *
     * @access public
     * @param callable(string,?string):?object $builder 回调(接收绑定名与执行流标识, 返回工厂构建结果)
     * @return void
     */
    public function setFactoryBuilder(callable $builder): void {
        $this->factory_builder=$builder(...);
    }

    /**
     * 按类型列表取"容器里已登记的实例"
     *
     * - 类型名与"解析别名/绑定后的真实类名"都查一遍
     * - 已登记的实例优先, 找不到才走闭包工厂或已登记实现; 类查找由调用方负责
     *
     * @access public
     * @param list<string> $types 类型列表
     * @param string|null $key 执行流标识(null = 当前执行流)
     * @return object|null
     */
    public function getBoundInstance(array $types,?string $key=null): ?object {
        $finder=$this->instance_finder;
        $class_resolver=$this->class_resolver;
        $acceptor=$this->instance_acceptor;
        $factory_builder=$this->factory_builder;
        foreach($types as $type) {
            if($type===''||$type==='NULL'||$type==='mixed')
                continue;
            if(TypeExpression::isIntersection($type)) {
                $bound=$this->getBoundIntersection($type,$key);
                if($bound!==null)
                    return $bound;
                continue;
            }
            $bound=$finder===null?null:$finder($type);
            if($bound!==null)
                return $bound;
            $real=$class_resolver===null?$type:$class_resolver($type);
            if($real!==$type) {
                $bound=$finder===null?null:$finder($real);
                if($bound!==null&&($acceptor===null||$acceptor($bound,array($type))))
                    return $bound;
            }
            // 闭包工厂绑定优先于自动实现类查找; 已登记实例仍优先
            $built=$factory_builder===null?null:$factory_builder($real,$key);
            if($built!==null)
                return $built;
            if(interface_exists($real)||(class_exists($real)&&$this->reflections->getClass($real)->isAbstract())) {
                $implementation=$this->findBoundImplementation($real);
                if($implementation!==null)
                    return $implementation;
            }
        }
        return null;
    }

    /**
     * 按交叉分支取已登记实例或绑定提供的对象
     *
     * - 已登记实例与工厂结果只需满足声明的全部成员; 绑定解析后的名字仅用于定位绑定
     *
     * @access private
     * @param string $type 交叉分支
     * @param string|null $key 执行流标识
     * @return object|null
     */
    private function getBoundIntersection(string $type,?string $key=null): ?object {
        $declared=array_values(array_unique(TypeExpression::members($type)));
        $lookup=array();
        foreach($declared as $member) {
            $resolved=$this->resolve($member);
            if(!class_exists($resolved)&&!interface_exists($resolved))
                return null;
            $lookup[]=$member;
            $lookup[]=$resolved;
        }
        $lookup=array_values(array_unique($lookup));
        foreach($lookup as $name) {
            $bound=$this->findInstance($name);
            if($bound!==null
                &&$this->isInstanceOfAll($bound,$declared)
                &&$this->acceptsInstance($bound,$declared))
                return $bound;
        }
        $bound=$this->findBoundIntersection($declared);
        if($bound!==null)
            return $bound;
        foreach($lookup as $name) {
            $object=$this->buildFactory($name,$key);
            if($object!==null&&$this->isInstanceOfAll($object,$declared))
                return $object;
        }
        return null;
    }

    /**
     * 判断对象是否满足全部类型约束
     *
     * @access private
     * @param object $object 对象
     * @param list<string> $names 类型名列表
     * @return bool
     */
    private function isInstanceOfAll(object $object,array $names): bool {
        foreach($names as $name) {
            if(!$object instanceof $name)
                return false;
        }
        return true;
    }

    /**
     * 查找容器中满足全部类型约束的已登记实例
     *
     * @access private
     * @param list<string> $names 类型名列表
     * @return object|null
     */
    private function findBoundIntersection(array $names): ?object {
        return $this->findMatchingInstance(function(object $object) use($names): bool {
            return $this->isInstanceOfAll($object,$names);
        },$names);
    }

    /**
     * 解析类型分支中的请求 DTO 类
     *
     * - 交叉分支要求该类同时满足分支全部成员
     * - 分支包含请求 DTO 接口但无法定位具体类时记录首个接口分支, 由调用方在所有分支尝试完后拒绝
     *
     * @access public
     * @param string $type 类型分支
     * @param string|null $dto_interface_type 首个仅含请求 DTO 接口的分支
     * @return class-string|null 请求 DTO 类名
     */
    public function resolveRequestDtoClass(string $type,?string &$dto_interface_type=null): ?string {
        if(isset($this->dto_class_cache[$type])) {
            [$candidate,$has_interface]=$this->dto_class_cache[$type];
            if($candidate!==null)
                return $candidate;
            if($has_interface&&$dto_interface_type===null)
                $dto_interface_type=$type;
            return null;
        }
        $candidates=array();
        $dto_interface=null;
        foreach(TypeExpression::members($type) as $member) {
            if($member===''||$member==='NULL'||$member==='mixed')
                continue;
            if(interface_exists($member)) {
                if($member===RequestDtoInterface::class||is_subclass_of($member,RequestDtoInterface::class))
                    $dto_interface=$member;
                continue;
            }
            if(class_exists($member)&&is_subclass_of($member,RequestDtoInterface::class))
                $candidates[]=$member;
        }
        foreach($candidates as $candidate) {
            if(TypeExpression::matchesClass($candidate,array($type))) {
                $this->dto_class_cache[$type]=array($candidate,true);
                return $candidate;
            }
        }
        $this->dto_class_cache[$type]=array(null,$dto_interface!==null);
        if($dto_interface!==null&&$dto_interface_type===null)
            $dto_interface_type=$type;
        return null;
    }

    /**
     * 查找容器里已登记的、实现指定接口或抽象类的实例
     *
     * - 用于"契约没有别名、但实现类实例已登记"的多实现场景
     * - 先查自身, 再查父容器; 实例登记顺序决定多份实现时的优先级
     *
     * @access public
     * @param string $interface 接口或抽象类名
     * @return object|null
     */
    public function findBoundImplementation(string $interface): ?object {
        return $this->findMatchingInstance(function(object $object) use($interface): bool {
            return $object instanceof $interface;
        },array($interface));
    }

    /**
     * 按名称取已登记实例
     *
     * @access private
     * @param string $name 名称
     * @return object|null
     */
    private function findInstance(string $name): ?object {
        if($this->instance_finder===null)
            return null;
        return ($this->instance_finder)($name);
    }

    /**
     * 查找满足条件的已登记实例
     *
     * @access private
     * @param callable(object):bool $predicate 判定回调
     * @param list<string> $contracts 本次查询的契约名
     * @return object|null
     */
    private function findMatchingInstance(callable $predicate,array $contracts): ?object {
        if($this->matching_instance_finder===null)
            return null;
        return ($this->matching_instance_finder)($predicate,$contracts);
    }

    /**
     * 判断候选实例是否可用于本次查询
     *
     * @access private
     * @param object $object 候选实例
     * @param list<string> $contracts 本次查询的契约名
     * @return bool
     */
    private function acceptsInstance(object $object,array $contracts): bool {
        if($this->instance_acceptor===null)
            return true;
        return ($this->instance_acceptor)($object,$contracts);
    }

    /**
     * 解析真实类名(别名与绑定)
     *
     * @access private
     * @param string $name 类名或别名
     * @return string
     */
    private function resolve(string $name): string {
        if($this->class_resolver===null)
            return $name;
        return ($this->class_resolver)($name);
    }

    /**
     * 构建闭包工厂绑定的实例
     *
     * @access private
     * @param string $name 已解析的名称
     * @param string|null $key 执行流标识
     * @return object|null 名称未绑定闭包工厂时返回 null
     */
    private function buildFactory(string $name,?string $key): ?object {
        if($this->factory_builder===null)
            return null;
        return ($this->factory_builder)($name,$key);
    }

}
