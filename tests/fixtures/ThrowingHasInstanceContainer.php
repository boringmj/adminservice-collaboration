<?php

namespace Tests\Fixtures;

use Closure;
use ReflectionClass;
use RuntimeException;

use base\ConfigInterface;
use base\Container as ContainerContract;

/**
 * 容器委托, `hasInstance()` 可武装抛错
 *
 * - 其余行为全部转发给被包装容器, 用于复现异常路径上容器自身出错
 * - `$armed` 为 true 时 `hasInstance()` 对配置契约抛 RuntimeException
 *
 * @access public
 * @package Tests\Fixtures
 * @version 1.0.0
 */
final class ThrowingHasInstanceContainer implements ContainerContract {

    /**
     * 是否武装 `hasInstance()` 抛错
     * @var bool
     */
    public static bool $armed=false;

    /**
     * 被包装容器
     * @var ContainerContract
     */
    private ContainerContract $inner;

    /**
     * 构造方法
     *
     * @access public
     * @param ContainerContract $inner 被包装容器
     */
    public function __construct(ContainerContract $inner) {
        $this->inner=$inner;
    }

    /**
     * 派生子容器(保持委托与武装行为)
     *
     * @access public
     * @return static
     */
    public function fork(): static {
        return new self($this->inner->fork());
    }

    /**
     * 实例登记检查(武装时对配置契约抛错)
     *
     * @access public
     * @param string $name 名称(类名 / 接口名 / 别名)
     * @return bool
     */
    public function hasInstance(string $name): bool {
        if(self::$armed&&$name===ConfigInterface::class)
            throw new RuntimeException('container hasInstance failed');
        return $this->inner->hasInstance($name);
    }

    /**
     * 转发设置标量参数静默转换开关
     *
     * @access public
     * @param bool $enable 是否允许
     * @return void
     */
    public function setParamCast(bool $enable): void {
        $this->inner->setParamCast($enable);
    }

    /**
     * 转发读取标量参数静默转换开关
     *
     * @access public
     * @return bool
     */
    public function getParamCast(): bool {
        return $this->inner->getParamCast();
    }

    /**
     * 转发按对象获取反射类
     *
     * @access public
     * @param object $object 对象
     * @return ReflectionClass<object>
     */
    public function getReflectionByObject(object $object): ReflectionClass {
        return $this->inner->getReflectionByObject($object);
    }

    /**
     * 转发解析对象
     *
     * @access public
     * @param string $name 对象名(类名 / 接口名 / 别名)
     * @return object
     */
    public function get(string $name): object {
        return $this->inner->get($name);
    }

    /**
     * 转发判断能否定位到可实例化类
     *
     * @access public
     * @param string $name 名称(类名 / 接口名 / 别名)
     * @return bool
     */
    public function has(string $name): bool {
        return $this->inner->has($name);
    }

    /**
     * 转发登记已实例化对象
     *
     * @access public
     * @param string $name 对象名(类名 / 接口名 / 别名)
     * @param object $object 对象
     * @return void
     */
    public function instance(string $name,object $object): void {
        $this->inner->instance($name,$object);
    }

    /**
     * 转发绑定实现类或闭包工厂
     *
     * @access public
     * @param string $abstract 抽象类或接口名
     * @param class-string|Closure(ContainerContract):object $concrete 实现类或工厂
     * @return void
     */
    public function bind(string $abstract,string|Closure $concrete): void {
        $this->inner->bind($abstract,$concrete);
    }

    /**
     * 转发设置别名
     *
     * @access public
     * @param string $alias 别名
     * @param string $abstract 目标名称
     * @return void
     */
    public function alias(string $alias,string $abstract): void {
        $this->inner->alias($alias,$abstract);
    }

    /**
     * 转发单例绑定
     *
     * @access public
     * @param string $abstract 抽象类或接口名
     * @param class-string|Closure(ContainerContract):object $concrete 实现类或工厂
     * @return void
     */
    public function singleton(string $abstract,string|Closure $concrete): void {
        $this->inner->singleton($abstract,$concrete);
    }

    /**
     * 转发瞬态闭包工厂绑定
     *
     * @access public
     * @param string $abstract 抽象名
     * @param Closure(ContainerContract):object $concrete 工厂
     * @return void
     */
    public function factory(string $abstract,Closure $concrete): void {
        $this->inner->factory($abstract,$concrete);
    }

    /**
     * 转发批量绑定
     *
     * @access public
     * @param array<string,class-string|Closure(ContainerContract):object> $bindings 绑定表
     * @return void
     */
    public function bindAll(array $bindings): void {
        $this->inner->bindAll($bindings);
    }

    /**
     * 转发清空实例表
     *
     * @access public
     * @return void
     */
    public function reset(): void {
        $this->inner->reset();
    }

    /**
     * 转发解析并装配对象
     *
     * @access public
     * @param string $name 对象名(类名 / 接口名 / 别名)
     * @return object
     */
    public function make(string $name): object {
        return $this->inner->make($name);
    }

    /**
     * 转发强制新建对象
     *
     * @access public
     * @param string $name 对象名(类名 / 接口名 / 别名)
     * @return object
     */
    public function fresh(string $name): object {
        return $this->inner->fresh($name);
    }

    /**
     * 转发带构造参数构建对象
     *
     * @access public
     * @param string $__name 对象名(类名 / 接口名 / 别名)
     * @param mixed ...$args 构造参数
     * @return object
     */
    public function build(string $__name,...$args): object {
        return $this->inner->build($__name,...$args);
    }

    /**
     * 转发执行类或对象的方法
     *
     * @access public
     * @param object|string $object 对象或类名
     * @param string $method 方法名
     * @param array<mixed> $args 方法参数
     * @return mixed
     */
    public function exec_class_function(object|string $object,string $method,array $args=array()): mixed {
        return $this->inner->exec_class_function($object,$method,$args);
    }

    /**
     * 转发执行函数
     *
     * @access public
     * @param string|array|callable $function 函数
     * @param array<mixed> $args 函数参数
     * @return mixed
     */
    public function exec_function(string|array|callable $function,array $args=array()): mixed {
        return $this->inner->exec_function($function,$args);
    }

}
