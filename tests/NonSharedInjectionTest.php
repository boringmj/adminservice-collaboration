<?php

namespace Tests;

use PHPUnit\Framework\TestCase;

use AdminService\App;
use AdminService\Container;
use AdminService\ContextStorage;
use AdminService\DynamicProxy;
use AdminService\Error;
use AdminService\Exception;
use AdminService\RequestCache;
use AdminService\Runtime;
use AdminService\exception\AutowireException;
use AdminService\exception\CircularDependencyException;
use base\Attribute\AutowireLifecycle;
use base\Attribute\AutowireMethod;
use base\Attribute\AutowireMode;
use base\Attribute\AutowireProperty;
use base\Attribute\AutowireSetter;
use base\Attribute\Config;
use base\Attribute\NonShared;
use base\Attribute\RequestCacheScope;
use base\RequestDtoInterface;

/**
 * 非共享注入的探测目标
 */
final class NonSharedProbe {

    public int $touched=0;

}

/**
 * 带普通依赖的探测目标
 */
final class NonSharedProbeWithInner {

    public function __construct(
        public NonSharedProbe $inner
    ) { }

}

/**
 * 非共享契约
 */
interface NonSharedContract { }

/**
 * 非共享契约实现
 */
final class NonSharedImpl implements NonSharedContract { }

/**
 * 构造注入: A
 */
final class NonSharedConsumerA {

    public function __construct(
        #[NonShared]
        public NonSharedProbe $probe
    ) { }

}

/**
 * 构造注入: B
 */
final class NonSharedConsumerB {

    public function __construct(
        #[NonShared]
        public NonSharedProbe $probe
    ) { }

}

/**
 * 普通构造注入: A
 */
final class SharedConsumerA {

    public function __construct(
        public NonSharedProbe $probe
    ) { }

}

/**
 * 普通构造注入: B
 */
final class SharedConsumerB {

    public function __construct(
        public NonSharedProbe $probe
    ) { }

}

/**
 * 非共享契约构造注入: A
 */
final class NonSharedInterfaceConsumerA {

    public function __construct(
        #[NonShared]
        public NonSharedContract $contract
    ) { }

}

/**
 * 非共享契约构造注入: B
 */
final class NonSharedInterfaceConsumerB {

    public function __construct(
        #[NonShared]
        public NonSharedContract $contract
    ) { }

}

/**
 * 非共享契约构造注入: 闭包绑定场景
 */
final class NonSharedInterfaceClosureConsumer {

    public function __construct(
        #[NonShared]
        public NonSharedContract $contract
    ) { }

}

/**
 * 带普通依赖的非共享构造注入
 */
final class NonSharedWrapperConsumer {

    public function __construct(
        #[NonShared]
        public NonSharedProbeWithInner $probe
    ) { }

}

/**
 * 无法构造的非共享依赖
 */
final class NonSharedUnbuildableDependency {

    public function __construct(
        public string $required
    ) { }

}

/**
 * 联合类型部分分支失败的非共享注入
 */
final class NonSharedUnionConsumer {

    public function __construct(
        public NonSharedProbe $shared,
        #[NonShared]
        public NonSharedUnbuildableDependency|NonSharedProbe $probe
    ) { }

}

/**
 * Setter 可变参数上的非共享标注
 */
final class NonSharedSetterVariadicConsumer {

    /** @var array<int,NonSharedProbe> */
    public array $probes=array();

    #[AutowireSetter(NonSharedProbe::class)]
    public function setProbe(#[NonShared] NonSharedProbe ...$probes): void {
        $this->probes=$probes;
    }

}

/**
 * 非共享注入冲突的请求 DTO
 */
final class NonSharedConflictDto implements RequestDtoInterface {

    public function __construct(
        public string $name='World'
    ) { }

}

/**
 * 请求 DTO 非共享注入目标
 */
final class NonSharedDtoConsumer {

    public function __construct(
        #[NonShared]
        public NonSharedConflictDto $dto
    ) { }

}

/**
 * 属性注入
 */
final class NonSharedPropertyConsumer {

    #[AutowireProperty(NonSharedProbe::class)]
    #[NonShared]
    public NonSharedProbe $probe;

}

/**
 * Setter 注入
 */
final class NonSharedSetterConsumer {

    public NonSharedProbe $probe;

    #[AutowireSetter(NonSharedProbe::class)]
    public function setProbe(#[NonShared] NonSharedProbe $probe): void {
        $this->probe=$probe;
    }

}

/**
 * 单依赖方法注入
 */
final class NonSharedMethodConsumer {

    public NonSharedProbe $probe;

    #[AutowireMethod(NonSharedProbe::class)]
    public function setProbe(#[NonShared] NonSharedProbe $probe): void {
        $this->probe=$probe;
    }

}

/**
 * 生命周期方法注入
 */
final class NonSharedLifecycleConsumer {

    public NonSharedProbe $probe;

    #[AutowireLifecycle]
    public function init(#[NonShared] NonSharedProbe $probe): void {
        $this->probe=$probe;
    }

}

/**
 * 显式实参与非共享冲突的目标
 */
final class NonSharedExplicitArgumentTarget {

    public function take(#[NonShared] NonSharedProbe $probe): NonSharedProbe {
        return $probe;
    }

}

/**
 * 非共享与配置注入冲突的目标
 */
final class NonSharedConfigTarget {

    public function __construct(
        #[NonShared]
        #[Config('app.timezone')]
        public string $timezone
    ) { }

}

/**
 * 非共享标注在可变参数上
 */
final class NonSharedVariadicTarget {

    public function __construct(
        #[NonShared]
        NonSharedProbe ...$probes
    ) { }

}

/**
 * 只有非共享注解、没有注入注解的属性
 */
final class NonSharedOrphanTarget {

    #[NonShared]
    public NonSharedProbe $probe;

}

/**
 * promoted 属性同时声明 AutowireProperty
 */
final class NonSharedPromotedAutowireTarget {

    public function __construct(
        #[AutowireProperty(NonSharedProbe::class)]
        #[NonShared]
        public NonSharedProbe $probe
    ) { }

}

/**
 * 非共享与代理模式冲突
 */
final class NonSharedProxyTarget {

    #[AutowireProperty(NonSharedProbe::class,mode:AutowireMode::Proxy)]
    #[NonShared]
    public DynamicProxy $probe;

}

/**
 * 非共享与延迟模式冲突
 */
final class NonSharedDeferredTarget {

    #[AutowireProperty(NonSharedProbe::class,mode:AutowireMode::Deferred)]
    #[NonShared]
    public NonSharedProbe $probe;

}

/**
 * 非共享与请求缓存作用域冲突
 */
final class NonSharedScopeTarget {

    public function __construct(
        #[RequestCacheScope]
        #[NonShared]
        public RequestCache $cache
    ) { }

}

/**
 * 必填循环依赖: A
 */
final class NonSharedCircularA {

    public function __construct(
        #[NonShared]
        public NonSharedCircularB $b
    ) { }

}

/**
 * 必填循环依赖: B
 */
final class NonSharedCircularB {

    public function __construct(
        #[NonShared]
        public NonSharedCircularA $a
    ) { }

}

/**
 * 可选循环依赖
 */
final class NonSharedCircularOptional {

    public ?NonSharedCircularOptional $self=null;

    public function __construct(
        #[NonShared]
        ?NonSharedCircularOptional $self=null
    ) {
        $this->self=$self;
    }

}

/**
 * 非共享注入测试
 */
class NonSharedInjectionTest extends TestCase {

    /**
     * 每个用例使用干净的应用容器
     *
     * @return void
     */
    protected function setUp(): void {
        load_test_config();
        App::setInstance(new Container());
        App::init();
        Error::reset();
        Error::setContainer(null);
        ContextStorage::reset();
    }

    /**
     * 清理请求与错误状态
     *
     * @return void
     */
    protected function tearDown(): void {
        Error::reset();
        Error::setContainer(null);
        ContextStorage::reset();
        Runtime::reset();
        parent::tearDown();
    }

    /**
     * 测试构造注入的注入点之间不共享实例
     *
     * @return void
     */
    public function testConstructorInjectionCreatesIndependentInstances(): void {
        $a=App::get(NonSharedConsumerA::class);
        $b=App::get(NonSharedConsumerB::class);

        $this->assertInstanceOf(NonSharedProbe::class,$a->probe);
        $this->assertInstanceOf(NonSharedProbe::class,$b->probe);
        $this->assertNotSame($a->probe,$b->probe);
    }

    /**
     * 测试未标注的注入点继续共享实例
     *
     * @return void
     */
    public function testPlainInjectionStillSharesInstance(): void {
        $a=App::get(SharedConsumerA::class);
        $b=App::get(SharedConsumerB::class);

        $this->assertSame($a->probe,$b->probe);
    }

    /**
     * 测试接口绑定下每次新建实现类实例
     *
     * @return void
     */
    public function testInterfaceBindingCreatesFreshImplementation(): void {
        App::bind(NonSharedContract::class,NonSharedImpl::class);

        $a=App::get(NonSharedInterfaceConsumerA::class);
        $b=App::get(NonSharedInterfaceConsumerB::class);

        $this->assertInstanceOf(NonSharedImpl::class,$a->contract);
        $this->assertInstanceOf(NonSharedImpl::class,$b->contract);
        $this->assertNotSame($a->contract,$b->contract);
    }

    /**
     * 测试已登记的接口实例不会被复用
     *
     * @return void
     */
    public function testRegisteredInstanceIsIgnored(): void {
        $shared=new NonSharedImpl();
        App::instance(NonSharedContract::class,$shared);

        $consumer=App::get(NonSharedInterfaceConsumerA::class);

        $this->assertInstanceOf(NonSharedImpl::class,$consumer->contract);
        $this->assertNotSame($shared,$consumer->contract);
    }

    /**
     * 测试属性注入
     *
     * @return void
     */
    public function testPropertyInjectionCreatesIndependentInstance(): void {
        $shared=App::get(NonSharedProbe::class);
        $consumer=App::get(NonSharedPropertyConsumer::class);

        $this->assertInstanceOf(NonSharedProbe::class,$consumer->probe);
        $this->assertNotSame($shared,$consumer->probe);
    }

    /**
     * 测试 Setter 注入
     *
     * @return void
     */
    public function testSetterInjectionCreatesIndependentInstance(): void {
        $shared=App::get(NonSharedProbe::class);
        $consumer=App::get(NonSharedSetterConsumer::class);

        $this->assertInstanceOf(NonSharedProbe::class,$consumer->probe);
        $this->assertNotSame($shared,$consumer->probe);
    }

    /**
     * 测试单依赖方法注入
     *
     * @return void
     */
    public function testMethodInjectionCreatesIndependentInstance(): void {
        $shared=App::get(NonSharedProbe::class);
        $consumer=App::get(NonSharedMethodConsumer::class);

        $this->assertInstanceOf(NonSharedProbe::class,$consumer->probe);
        $this->assertNotSame($shared,$consumer->probe);
    }

    /**
     * 测试生命周期方法注入
     *
     * @return void
     */
    public function testLifecycleInjectionCreatesIndependentInstance(): void {
        $shared=App::get(NonSharedProbe::class);
        $consumer=App::get(NonSharedLifecycleConsumer::class);

        $this->assertInstanceOf(NonSharedProbe::class,$consumer->probe);
        $this->assertNotSame($shared,$consumer->probe);
    }

    /**
     * 测试新实例不登记到容器
     *
     * @return void
     */
    public function testFreshInstanceIsNotRegistered(): void {
        App::get(NonSharedConsumerA::class);

        $this->assertFalse(App::getInstance()->hasInstance(NonSharedProbe::class));
    }

    /**
     * 测试新实例的普通依赖仍取容器共享实例
     *
     * @return void
     */
    public function testFreshInstanceDependenciesUseSharedInstances(): void {
        $shared=App::get(NonSharedProbe::class);
        $consumer=App::get(NonSharedWrapperConsumer::class);

        $this->assertNotSame($shared,$consumer->probe);
        $this->assertSame($shared,$consumer->probe->inner);
    }

    /**
     * 测试联合类型分支失败不回滚外层已完成的登记
     *
     * @return void
     */
    public function testFailedUnionBranchKeepsOuterRegistrations(): void {
        $consumer=App::get(NonSharedUnionConsumer::class);

        $this->assertInstanceOf(NonSharedProbe::class,$consumer->probe);
        $this->assertNotSame($consumer->shared,$consumer->probe);
        $this->assertTrue(App::getInstance()->hasInstance(NonSharedProbe::class));
        $this->assertSame($consumer->shared,App::get(NonSharedProbe::class));
    }

    /**
     * 测试 Setter 可变参数上的非共享标注被拒绝
     *
     * @return void
     */
    public function testSetterVariadicIsRejected(): void {
        $this->expectException(AutowireException::class);
        App::get(NonSharedSetterVariadicConsumer::class);
    }

    /**
     * 测试非共享与请求 DTO 冲突优先于请求检查
     *
     * @return void
     */
    public function testRequestDtoConflictIsReportedBeforeRequestCheck(): void {
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('NonShared');
        App::get(NonSharedDtoConsumer::class);
    }

    /**
     * 测试显式实参与非共享冲突
     *
     * @return void
     */
    public function testExplicitArgumentIsRejected(): void {
        $target=new NonSharedExplicitArgumentTarget();

        $this->expectException(Exception::class);
        App::exec_class_function($target,'take',array(new NonSharedProbe()));
    }

    /**
     * 测试闭包绑定被拒绝
     *
     * @return void
     */
    public function testClosureBindingIsRejected(): void {
        App::bind(NonSharedProbe::class,function(): NonSharedProbe {
            return new NonSharedProbe();
        });

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('NonShared');
        App::get(NonSharedConsumerA::class);
    }

    /**
     * 测试接口上的闭包绑定被拒绝
     *
     * @return void
     */
    public function testInterfaceClosureBindingIsRejected(): void {
        App::bind(NonSharedContract::class,function(): NonSharedImpl {
            return new NonSharedImpl();
        });

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('NonShared');
        App::get(NonSharedInterfaceClosureConsumer::class);
    }

    /**
     * 测试与配置注入冲突
     *
     * @return void
     */
    public function testConfigConflictIsRejected(): void {
        $this->expectException(\InvalidArgumentException::class);
        App::get(NonSharedConfigTarget::class);
    }

    /**
     * 测试可变参数被拒绝
     *
     * @return void
     */
    public function testVariadicIsRejected(): void {
        $this->expectException(\InvalidArgumentException::class);
        App::get(NonSharedVariadicTarget::class);
    }

    /**
     * 测试没有注入注解的属性被拒绝
     *
     * @return void
     */
    public function testOrphanPropertyIsRejected(): void {
        $this->expectException(\InvalidArgumentException::class);
        App::get(NonSharedOrphanTarget::class);
    }

    /**
     * 测试 promoted 属性同时标注 AutowireProperty 被拒绝
     *
     * @return void
     */
    public function testPromotedPropertyWithAutowirePropertyIsRejected(): void {
        $this->expectException(\InvalidArgumentException::class);
        App::get(NonSharedPromotedAutowireTarget::class);
    }

    /**
     * 测试与代理模式冲突
     *
     * @return void
     */
    public function testProxyModeConflictIsRejected(): void {
        $this->expectException(AutowireException::class);
        App::get(NonSharedProxyTarget::class);
    }

    /**
     * 测试与延迟模式冲突
     *
     * @return void
     */
    public function testDeferredModeConflictIsRejected(): void {
        $this->expectException(AutowireException::class);
        App::get(NonSharedDeferredTarget::class);
    }

    /**
     * 测试与请求缓存作用域冲突
     *
     * @return void
     */
    public function testScopeConflictIsRejected(): void {
        $this->expectException(\InvalidArgumentException::class);
        App::get(NonSharedScopeTarget::class);
    }

    /**
     * 测试必填循环依赖抛异常
     *
     * @return void
     */
    public function testRequiredCircularDependencyThrows(): void {
        $this->expectException(CircularDependencyException::class);
        App::get(NonSharedCircularA::class);
    }

    /**
     * 测试可选循环依赖回落 null
     *
     * @return void
     */
    public function testOptionalCircularDependencyFallsBackToNull(): void {
        $instance=App::get(NonSharedCircularOptional::class);

        $this->assertNull($instance->self);
    }

}
