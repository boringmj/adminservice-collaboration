<?php

namespace Tests;

use PHPUnit\Framework\TestCase;

use Tests\Fixtures\AbstractService;
use Tests\Fixtures\AbstractStatus;
use Tests\Fixtures\ConcreteService;
use Tests\Fixtures\ServiceInterface;
use Tests\Fixtures\UserInfo;
use Tests\Fixtures\UserStatus;
use AdminService\App;
use AdminService\Container;
use AdminService\Exception;
use AdminService\exception\AutowireException;
use base\Attribute\AutowireProperty;
use base\Attribute\AutowireSetter;
use base\Container as ContainerContract;

use function class_exists;

/**
 * 容器绑定与解析语义用例
 *
 * - 覆盖 S5 补全的绑定 API:instance / bind / alias / singleton / bindAll / has / make / fresh / build
 * - 覆盖解析语义:`get()`/`make()` 复用实例、`fresh()` 每次新建、`build()` 带参且不登记
 */
class ContainerBindingTest extends TestCase {

    /**
     * 类初始化前执行
     * @return void
     */
    public static function setUpBeforeClass(): void {
        load_test_config();
    }

    /**
     * 每个用例用一个干净的容器(实例状态,互不污染)
     * @return void
     */
    protected function setUp(): void {
        App::setInstance(new Container());
    }

    /**
     * 测试 bind:抽象名绑定实现类,取用与复用
     * @return void
     */
    public function testBindAndReuse(): void {
        App::bind(ServiceInterface::class,ConcreteService::class);
        $this->assertTrue(App::has(ServiceInterface::class));
        $this->assertInstanceOf(ConcreteService::class,App::get(ServiceInterface::class));
        // 复用:同一实现只构建一次
        $this->assertSame(App::make(ServiceInterface::class),App::make(ServiceInterface::class));
    }

    /**
     * 测试 instance:登记现成对象,并在别名/契约名下都能取到
     * @return void
     */
    public function testInstanceRegistration(): void {
        $service=new ConcreteService();
        App::instance(ServiceInterface::class,$service);
        $this->assertSame($service,App::get(ServiceInterface::class));
    }

    /**
     * 测试 alias:别名与绑定分表,支持链式解析
     * @return void
     */
    public function testAliasChain(): void {
        App::bind(AbstractService::class,ConcreteService::class);
        App::alias('service','service.alias');
        App::alias('service.alias',AbstractService::class);
        $this->assertTrue(App::has('service'));
        $this->assertInstanceOf(ConcreteService::class,App::get('service'));
    }

    /**
     * 测试 singleton:抽象名与实现类名指向同一实例
     * @return void
     */
    public function testSingletonSharesInstance(): void {
        App::singleton(ServiceInterface::class,ConcreteService::class);
        $by_abstract=App::get(ServiceInterface::class);
        $by_class=App::get(ConcreteService::class);
        $this->assertSame($by_abstract,$by_class);
    }

    /**
     * 测试 make 与 fresh 的差别(复用 vs 每次新建)
     * @return void
     */
    public function testMakeReusesFreshDoesNot(): void {
        App::bind(AbstractService::class,ConcreteService::class);
        $this->assertSame(App::make(AbstractService::class),App::make(AbstractService::class));
        $this->assertNotSame(App::fresh(AbstractService::class),App::fresh(AbstractService::class));
    }

    /**
     * 测试 build:带构造参数、做完整装配、但不登记
     * @return void
     */
    public function testBuildWithArgsAndAutowire(): void {
        // UserInfo 的 status 属性按 AbstractStatus 注入,明确给出实现,避免依赖其他用例先加载 UserStatus
        App::bind(AbstractStatus::class,UserStatus::class);
        // build 会做属性装配(#[AutowireProperty]),与 make 的装配一致
        $user=App::build(UserInfo::class);
        $this->assertInstanceOf(UserInfo::class,$user);
        $this->assertNotNull($user->name);
        // 不登记:build 出来的对象不会成为后续 get/build 的复用对象
        $this->assertNotSame($user,App::build(UserInfo::class));
    }

    /**
     * 测试 bindAll:批量绑定
     * @return void
     */
    public function testBindAll(): void {
        App::getInstance()->bindAll(array(
            ServiceInterface::class=>ConcreteService::class,
            AbstractService::class=>ConcreteService::class,
        ));
        $this->assertInstanceOf(ConcreteService::class,App::get(ServiceInterface::class));
        $this->assertInstanceOf(ConcreteService::class,App::get(AbstractService::class));
    }

    /**
     * 测试 has:未登记但可构建的类同样为真(容器能给出它)
     * @return void
     */
    public function testHasForBuildableClass(): void {
        $this->assertTrue(App::has(ConcreteService::class));
        $this->assertFalse(App::has('ThisClassDoesNotExist'));
    }

    /**
     * 测试循环校验:自绑定与别名成环都在注册期报错
     * @return void
     */
    public function testCircularBindingRejected(): void {
        $this->expectException(Exception::class);
        App::bind(ConcreteService::class,ConcreteService::class);
    }

    /**
     * 测试别名成环在注册期报错
     * @return void
     */
    public function testCircularAliasRejected(): void {
        App::alias('a','b');
        $this->expectException(Exception::class);
        App::alias('b','a');
    }

    /**
     * 测试 get(): 未登记时做完整装配(构造参数也要注入)
     *
     * - 旧实现只 `newInstance()`(零参),有必填构造依赖时会直接 ArgumentCountError
     *
     * @return void
     */
    public function testGetPerformsFullAssembly(): void {
        $consumer=App::getInstance()->get(RegressionConstructorConsumer::class);
        $this->assertInstanceOf(RegressionConstructorConsumer::class,$consumer);
        $this->assertInstanceOf(ConcreteService::class,$consumer->service);
    }

    /**
     * 测试抽象类依赖不会在构建栈里残留
     *
     * - 旧实现解析完抽象类后把抽象名留在 `$flags` 里,同一类型的第二个属性会被误判成循环依赖
     *
     * @return void
     */
    public function testAbstractDependencyDoesNotLeakIntoBuildStack(): void {
        App::bind(AbstractStatus::class,UserStatus::class);
        $consumer=App::make(RegressionDoubleStatusConsumer::class);
        $this->assertInstanceOf(UserStatus::class,$consumer->first);
        $this->assertSame($consumer->first,$consumer->second,'同一抽象类型的第二个属性不应被误判为循环');
    }

    /**
     * 测试显式实现类优先于按类型绑定解析
     *
     * - 旧实现的 `is_a()` 参数方向写反,显式实现类会被静默换成绑定里的实现
     *
     * @return void
     */
    public function testExplicitImplementationWinsOverBoundImplementation(): void {
        App::bind(RegressionExplicitInterface::class,RegressionBoundImplementation::class);
        $consumer=App::make(RegressionExplicitConsumer::class);
        $this->assertInstanceOf(RegressionAlternateService::class,$consumer->service,'显式指定的实现类不能被绑定解析结果顶掉');
    }

    /**
     * 测试显式实现类与声明类型不兼容时直接报错
     *
     * - 不能静默改注入另一个实现(那会让调用方以为注入的是自己指定的类)
     *
     * @return void
     */
    public function testExplicitIncompatibleClassIsRejected(): void {
        App::bind(RegressionExplicitInterface::class,RegressionBoundImplementation::class);
        $this->expectException(AutowireException::class);
        App::make(RegressionIncompatibleConsumer::class);
    }

    /**
     * 测试 has(): 有可实例化实现的接口也算"能给出"
     *
     * @return void
     */
    public function testHasInterfaceWithImplementation(): void {
        $container=App::getInstance();
        // 确保实现类已声明(ClassFinder 只在已声明类里查找)
        $this->assertTrue(class_exists(ConcreteService::class));
        $this->assertTrue($container->has(ServiceInterface::class));
        $this->assertInstanceOf(ServiceInterface::class,$container->get(ServiceInterface::class));
        $this->assertFalse($container->has(RegressionMissingInterface::class),'没有任何实现的接口仍然不可构建');
    }

    /**
     * 测试 fresh() 对无绑定接口同样强制新建实现类实例
     *
     * @return void
     */
    public function testFreshInterfaceBuildsNewImplementationInstance(): void {
        $container=App::getInstance();
        $old=$container->make(RegressionFreshImplementation::class);
        $first=$container->fresh(RegressionFreshInterface::class);
        $second=$container->fresh(RegressionFreshInterface::class);
        $this->assertInstanceOf(RegressionFreshImplementation::class,$first);
        $this->assertNotSame($old,$first);
        $this->assertNotSame($first,$second);
    }

    /**
     * 测试 fresh() 对无绑定抽象类同样强制新建实现类实例
     *
     * @return void
     */
    public function testFreshAbstractBuildsNewImplementationInstance(): void {
        $container=App::getInstance();
        $old=$container->make(RegressionFreshConcrete::class);
        $fresh=$container->fresh(RegressionFreshAbstract::class);
        $this->assertInstanceOf(RegressionFreshConcrete::class,$fresh);
        $this->assertNotSame($old,$fresh);
    }

    /**
     * 测试 fresh() 刷新接口名上的已登记实例
     *
     * @return void
     */
    public function testFreshInterfaceReplacesRegisteredInstance(): void {
        $container=App::getInstance();
        $old=new RegressionFreshImplementation();
        $container->instance(RegressionFreshInterface::class,$old);
        $fresh=$container->fresh(RegressionFreshInterface::class);
        $this->assertNotSame($old,$fresh);
        $this->assertSame($fresh,$container->make(RegressionFreshInterface::class));
        $this->assertSame($fresh,$container->make(RegressionFreshImplementation::class));
    }

    /**
     * 测试 fresh() 刷新抽象类名上的已登记实例
     *
     * @return void
     */
    public function testFreshAbstractReplacesRegisteredInstance(): void {
        $container=App::getInstance();
        $old=new RegressionFreshConcrete();
        $container->instance(RegressionFreshAbstract::class,$old);
        $fresh=$container->fresh(RegressionFreshAbstract::class);
        $this->assertNotSame($old,$fresh);
        $this->assertSame($fresh,$container->make(RegressionFreshAbstract::class));
        $this->assertSame($fresh,$container->make(RegressionFreshConcrete::class));
    }

    /**
     * 测试 fresh() 在子容器刷新父容器的接口登记
     *
     * @return void
     */
    public function testFreshInterfaceReplacesParentRegisteredInstance(): void {
        $parent=new Container();
        $old=new RegressionFreshImplementation();
        $parent->instance(RegressionFreshInterface::class,$old);
        $child=$parent->fork();
        $fresh=$child->fresh(RegressionFreshInterface::class);
        $this->assertSame($fresh,$child->make(RegressionFreshInterface::class));
        $this->assertSame($old,$parent->make(RegressionFreshInterface::class));
    }

    /**
     * 测试 fresh() 同步刷新容器自身的两个登记键
     *
     * @return void
     */
    public function testFreshContainerReplacesSelfRegistrations(): void {
        $container=new Container();
        $fresh=$container->fresh(Container::class);
        $this->assertNotSame($container,$fresh);
        $this->assertSame($fresh,$container->get(Container::class));
        $this->assertSame($fresh,$container->get(ContainerContract::class));
        $fresh_again=$container->fresh(Container::class);
        $this->assertSame($fresh_again,$container->get(Container::class));
        $this->assertSame($fresh_again,$container->get(ContainerContract::class));
        $fresh_from_contract=$container->fresh(ContainerContract::class);
        $this->assertSame($fresh_from_contract,$container->get(Container::class));
        $this->assertSame($fresh_from_contract,$container->get(ContainerContract::class));
    }

    /**
     * 测试接口注入优先使用已登记的实现类实例
     *
     * @return void
     */
    public function testInterfaceInjectionPrefersRegisteredImplementation(): void {
        $registered=new RegressionRegisteredHandler();
        App::instance(RegressionRegisteredHandler::class,$registered);
        $handler=App::make(RegressionHandlerInterface::class);
        $this->assertInstanceOf(RegressionSelfReferencingHandler::class,$handler);
        $this->assertSame($registered,$handler->inner);
    }

    /**
     * 测试属性与 Setter 的联合类型选择可解析分支
     *
     * @return void
     */
    public function testPropertyAndSetterUnionUseResolvableBranch(): void {
        $property=App::make(RegressionUnionPropertyConsumer::class);
        $setter=App::make(RegressionUnionSetterConsumer::class);
        $this->assertInstanceOf(RegressionUnionFallback::class,$property->service);
        $this->assertInstanceOf(RegressionUnionFallback::class,$setter->service);
    }

    /**
     * 测试属性与 Setter 接口注入优先使用已登记实现
     *
     * @return void
     */
    public function testPropertyAndSetterPreferRegisteredImplementation(): void {
        $registered=new RegressionRegisteredHandler();
        App::instance(RegressionRegisteredHandler::class,$registered);
        $property=App::make(RegressionRegisteredPropertyConsumer::class);
        $setter=App::make(RegressionRegisteredSetterConsumer::class);
        $this->assertSame($registered,$property->service);
        $this->assertSame($registered,$setter->service);
    }

    /**
     * 测试子类构建时注入父类私有属性
     *
     * @return void
     */
    public function testChildBuildsParentPrivateProperty(): void {
        $child=App::make(RegressionChildPrivate::class);
        $this->assertInstanceOf(ConcreteService::class,$child->service());
    }

    /**
     * 测试多层派生容器仍可读取祖先实例
     *
     * @return void
     */
    public function testNestedForkFindsAncestorInstance(): void {
        $root=new Container();
        $marker=new \stdClass();
        $root->instance('marker',$marker);
        $child=$root->fork();
        $grandchild=$child->fork();
        $this->assertTrue($grandchild->hasInstance('marker'));
        $this->assertSame($marker,$grandchild->get('marker'));
    }

    /**
     * 测试子容器本地绑定优先于父容器已登记的交叉类型旧实例
     *
     * @return void
     */
    public function testLocalBindOverridesParentInstanceForIntersection(): void {
        $parent=new Container();
        $old=new RegressionLocalOldBoth();
        $parent->instance(RegressionLocalOldBoth::class,$old);
        $child=$parent->fork();
        $child->bind(RegressionLocalFirstInterface::class,RegressionLocalNewBoth::class);
        $service=$child->make(RegressionLocalIntersectionConsumer::class)->service;
        $this->assertInstanceOf(RegressionLocalNewBoth::class,$service);
        $this->assertNotSame($old,$service);
        $this->assertSame($old,$parent->make(RegressionLocalIntersectionConsumer::class)->service);
    }

    /**
     * 测试父容器按另一成员接口登记的旧实例同样让位于子容器本地绑定
     *
     * @return void
     */
    public function testLocalBindOverridesParentInstanceRegisteredByOtherMember(): void {
        $parent=new Container();
        $old=new RegressionLocalOldBoth();
        $parent->instance(RegressionLocalSecondInterface::class,$old);
        $child=$parent->fork();
        $child->bind(RegressionLocalFirstInterface::class,RegressionLocalNewBoth::class);
        $service=$child->make(RegressionLocalIntersectionConsumer::class)->service;
        $this->assertInstanceOf(RegressionLocalNewBoth::class,$service);
        $this->assertNotSame($old,$service);
    }

    /**
     * 测试子容器本地工厂绑定优先于父容器已登记的交叉类型旧实例
     *
     * @return void
     */
    public function testLocalFactoryOverridesParentInstanceForIntersection(): void {
        $parent=new Container();
        $old=new RegressionLocalOldBoth();
        $parent->instance(RegressionLocalOldBoth::class,$old);
        $child=$parent->fork();
        $built=0;
        $child->factory(RegressionLocalFirstInterface::class,function() use(&$built): object {
            $built++;
            return new RegressionLocalNewBoth();
        });
        $service=$child->make(RegressionLocalIntersectionConsumer::class)->service;
        $this->assertInstanceOf(RegressionLocalNewBoth::class,$service);
        $this->assertNotSame($old,$service);
        $this->assertSame(1,$built);
    }

    /**
     * 测试同一容器重新绑定后交叉类型注入不复用重新绑定前的自动实例
     *
     * @return void
     */
    public function testLocalRebindIgnoresOldResolvedInstanceForIntersection(): void {
        $container=new Container();
        $container->bind(RegressionLocalFirstInterface::class,RegressionLocalOldBoth::class);
        $old=$container->make(RegressionLocalFirstInterface::class);
        $container->bind(RegressionLocalFirstInterface::class,RegressionLocalNewBoth::class);
        $service=$container->make(RegressionLocalIntersectionConsumer::class)->service;
        $this->assertInstanceOf(RegressionLocalNewBoth::class,$service);
        $this->assertNotSame($old,$service);
    }

    /**
     * 测试多层派生容器继承绑定表后仍按绑定目标过滤祖先旧实例
     *
     * @return void
     */
    public function testGrandchildInheritsBindingTargetForIntersection(): void {
        $root=new Container();
        $old=new RegressionLocalOldBoth();
        $root->instance(RegressionLocalOldBoth::class,$old);
        $child=$root->fork();
        $child->bind(RegressionLocalFirstInterface::class,RegressionLocalNewBoth::class);
        $grandchild=$child->fork();
        $service=$grandchild->make(RegressionLocalIntersectionConsumer::class)->service;
        $this->assertInstanceOf(RegressionLocalNewBoth::class,$service);
        $this->assertNotSame($old,$service);
    }

    /**
     * 测试 fork 前父容器重绑后, 子容器使用派生时绑定目标过滤残留旧实例
     *
     * @return void
     */
    public function testForkAfterParentRebindFiltersOldInstanceForIntersection(): void {
        $parent=new Container();
        $parent->bind(RegressionLocalFirstInterface::class,RegressionLocalOldBoth::class);
        $old=$parent->make(RegressionLocalFirstInterface::class);
        $parent->bind(RegressionLocalFirstInterface::class,RegressionLocalNewBoth::class);
        $child=$parent->fork();
        $service=$child->make(RegressionLocalIntersectionConsumer::class)->service;
        $this->assertInstanceOf(RegressionLocalNewBoth::class,$service);
        $this->assertNotSame($old,$service);
    }

    /**
     * 测试 fork 后父容器重绑不改变子容器的绑定目标
     *
     * @return void
     */
    public function testForkBeforeParentRebindKeepsForkBindingTarget(): void {
        $parent=new Container();
        $parent->bind(RegressionLocalFirstInterface::class,RegressionLocalOldBoth::class);
        $child=$parent->fork();
        $parent->bind(RegressionLocalFirstInterface::class,RegressionLocalNewBoth::class);
        $parent->make(RegressionLocalFirstInterface::class);
        $service=$child->make(RegressionLocalIntersectionConsumer::class)->service;
        $this->assertInstanceOf(RegressionLocalOldBoth::class,$service);
    }

    /**
     * 测试别名链解析到的绑定目标同样约束祖先旧实例
     *
     * @return void
     */
    public function testAliasBindingTargetFiltersParentInstanceForIntersection(): void {
        $parent=new Container();
        $old=new RegressionLocalOldBoth();
        $parent->instance(RegressionLocalOldBoth::class,$old);
        $child=$parent->fork();
        $child->alias(RegressionLocalFirstInterface::class,RegressionLocalAliasInterface::class);
        $child->bind(RegressionLocalAliasInterface::class,RegressionLocalNewBoth::class);
        $service=$child->make(RegressionLocalIntersectionConsumer::class)->service;
        $this->assertInstanceOf(RegressionLocalNewBoth::class,$service);
        $this->assertNotSame($old,$service);
    }

    /**
     * 测试别名链解析到的闭包绑定不复用祖先旧实例
     *
     * @return void
     */
    public function testAliasFactoryTargetOverridesParentInstanceForIntersection(): void {
        $parent=new Container();
        $old=new RegressionLocalOldBoth();
        $parent->instance(RegressionLocalOldBoth::class,$old);
        $child=$parent->fork();
        $child->alias(RegressionLocalFirstInterface::class,RegressionLocalAliasInterface::class);
        $built=0;
        $child->factory(RegressionLocalAliasInterface::class,function() use(&$built): object {
            $built++;
            return new RegressionLocalNewBoth();
        });
        $service=$child->make(RegressionLocalIntersectionConsumer::class)->service;
        $this->assertInstanceOf(RegressionLocalNewBoth::class,$service);
        $this->assertNotSame($old,$service);
        $this->assertSame(1,$built);
    }

    /**
     * 测试继承的闭包绑定在子容器构建并缓存自身实例
     *
     * @return void
     */
    public function testInheritedClosureBindingBuildsChildInstance(): void {
        $parent=new Container();
        $count=0;
        $parent->bind(RegressionLocalFirstInterface::class,function() use(&$count): object {
            $count++;
            return new RegressionLocalNewBoth();
        });
        $parent_service=$parent->make(RegressionLocalFirstInterface::class);
        $child=$parent->fork();
        $this->assertTrue($child->has(RegressionLocalFirstInterface::class));
        $this->assertFalse($child->hasInstance(RegressionLocalFirstInterface::class));
        $child_service=$child->make(RegressionLocalFirstInterface::class);
        $this->assertInstanceOf(RegressionLocalNewBoth::class,$child_service);
        $this->assertNotSame($parent_service,$child_service);
        $this->assertTrue($child->hasInstance(RegressionLocalFirstInterface::class));
        $this->assertSame($parent_service,$parent->make(RegressionLocalFirstInterface::class));
        $this->assertSame($child_service,$child->make(RegressionLocalFirstInterface::class));
        $this->assertSame(2,$count);
    }

    /**
     * 测试子容器本地单例绑定优先于父容器已登记的交叉类型旧实例
     *
     * @return void
     */
    public function testLocalSingletonOverridesParentInstanceForIntersection(): void {
        $parent=new Container();
        $old=new RegressionLocalOldBoth();
        $parent->instance(RegressionLocalOldBoth::class,$old);
        $child=$parent->fork();
        $child->singleton(RegressionLocalFirstInterface::class,RegressionLocalNewBoth::class);
        $service=$child->make(RegressionLocalIntersectionConsumer::class)->service;
        $this->assertInstanceOf(RegressionLocalNewBoth::class,$service);
        $this->assertNotSame($old,$service);
        $this->assertSame($service,$child->make(RegressionLocalFirstInterface::class));
    }

    /**
     * 测试抽象类契约的本地绑定优先于父容器旧实现实例
     *
     * @return void
     */
    public function testLocalAbstractContractBindingOverridesParentInstance(): void {
        $parent=new Container();
        $old=new RegressionLocalOldAbstract();
        $parent->instance(RegressionLocalOldAbstract::class,$old);
        $child=$parent->fork();
        $child->bind(RegressionLocalAbstractBase::class,RegressionLocalNewAbstract::class);
        $service=$child->make(RegressionLocalAbstractConsumer::class)->service;
        $this->assertInstanceOf(RegressionLocalNewAbstract::class,$service);
        $this->assertNotSame($old,$service);
    }

    /**
     * 测试 reset() 后本地绑定约束仍过滤祖先旧实例
     *
     * @return void
     */
    public function testResetKeepsLocalBindingConstraints(): void {
        $parent=new Container();
        $old=new RegressionLocalOldBoth();
        $parent->instance(RegressionLocalOldBoth::class,$old);
        $child=$parent->fork();
        $child->bind(RegressionLocalFirstInterface::class,RegressionLocalNewBoth::class);
        $first=$child->make(RegressionLocalIntersectionConsumer::class)->service;
        $child->reset();
        $second=$child->make(RegressionLocalIntersectionConsumer::class)->service;
        $this->assertInstanceOf(RegressionLocalNewBoth::class,$first);
        $this->assertInstanceOf(RegressionLocalNewBoth::class,$second);
        $this->assertNotSame($old,$second);
        $this->assertNotSame($first,$second);
    }

    /**
     * 测试当前容器显式登记实例仍优先于本地绑定目标
     *
     * @return void
     */
    public function testLocalExplicitInstanceRemainsPriorityOverBinding(): void {
        $container=new Container();
        $container->bind(RegressionLocalFirstInterface::class,RegressionLocalNewBoth::class);
        $explicit=new RegressionLocalOldBoth();
        $container->instance(RegressionLocalFirstInterface::class,$explicit);
        $service=$container->make(RegressionLocalIntersectionConsumer::class)->service;
        $this->assertSame($explicit,$service);
    }

    /**
     * 测试本地绑定约束不影响无关祖先服务
     *
     * @return void
     */
    public function testLocalBindingKeepsUnrelatedAncestorInstanceVisible(): void {
        $parent=new Container();
        $shared=new ConcreteService();
        $parent->instance(ConcreteService::class,$shared);
        $child=$parent->fork();
        $child->bind(RegressionLocalFirstInterface::class,RegressionLocalNewBoth::class);
        $this->assertSame($shared,$child->make(ConcreteService::class));
        $service=$child->make(RegressionLocalIntersectionConsumer::class)->service;
        $this->assertInstanceOf(RegressionLocalNewBoth::class,$service);
    }

    /**
     * 测试绑定约束缓存在 bind() 后失效
     *
     * @return void
     */
    public function testLookupConstraintCacheInvalidatesOnBind(): void {
        $parent=new Container();
        $old=new RegressionLocalOldBoth();
        $parent->instance(RegressionLocalFirstInterface::class,$old);
        $child=$parent->fork();
        $this->assertSame($old,$child->make(RegressionLocalFirstInterface::class));
        $child->bind(RegressionLocalFirstInterface::class,RegressionLocalNewBoth::class);
        $this->assertInstanceOf(RegressionLocalNewBoth::class,$child->make(RegressionLocalFirstInterface::class));
    }

    /**
     * 测试绑定约束缓存在 alias() 后失效
     *
     * @return void
     */
    public function testLookupConstraintCacheInvalidatesOnAlias(): void {
        $parent=new Container();
        $old=new RegressionLocalOldBoth();
        $parent->instance(RegressionLocalFirstInterface::class,$old);
        $child=$parent->fork();
        $child->bind(RegressionLocalAliasInterface::class,RegressionLocalNewBoth::class);
        $this->assertSame($old,$child->make(RegressionLocalFirstInterface::class));
        $child->alias(RegressionLocalFirstInterface::class,RegressionLocalAliasInterface::class);
        $this->assertInstanceOf(RegressionLocalNewBoth::class,$child->make(RegressionLocalFirstInterface::class));
    }

    /**
     * 测试绑定约束缓存在 factory() 后失效
     *
     * @return void
     */
    public function testLookupConstraintCacheInvalidatesOnFactory(): void {
        $parent=new Container();
        $old=new RegressionLocalOldBoth();
        $parent->instance(RegressionLocalFirstInterface::class,$old);
        $child=$parent->fork();
        $this->assertSame($old,$child->make(RegressionLocalFirstInterface::class));
        $new=new RegressionLocalNewBoth();
        $child->factory(RegressionLocalFirstInterface::class,function() use($new): object {
            return $new;
        });
        $this->assertSame($new,$child->make(RegressionLocalFirstInterface::class));
    }

    /**
     * 测试 fork() 复制绑定约束缓存与分叉时绑定表一致
     *
     * @return void
     */
    public function testLookupConstraintCacheFollowsForkSnapshot(): void {
        $parent=new Container();
        $parent->bind(RegressionLocalFirstInterface::class,RegressionLocalOldBoth::class);
        $this->assertInstanceOf(RegressionLocalOldBoth::class,$parent->make(RegressionLocalFirstInterface::class));
        $child=$parent->fork();
        $parent->bind(RegressionLocalFirstInterface::class,RegressionLocalNewBoth::class);
        $this->assertInstanceOf(RegressionLocalOldBoth::class,$child->make(RegressionLocalFirstInterface::class));
        $this->assertInstanceOf(RegressionLocalNewBoth::class,$parent->make(RegressionLocalFirstInterface::class));
    }

    /**
     * 测试别名契约注入复用本地与祖先的真实类名实例
     *
     * @return void
     */
    public function testAliasInjectionReusesRegisteredTargetInstance(): void {
        $local_target=new RegressionAliasTargetInstance();
        $local=new Container();
        $local->instance(RegressionAliasTarget::class,$local_target);
        $local->alias(RegressionAliasContract::class,RegressionAliasTarget::class);
        $this->assertSame($local_target,$local->make(RegressionAliasConsumer::class)->service);

        $parent_target=new RegressionAliasTargetInstance();
        $parent=new Container();
        $parent->instance(RegressionAliasTarget::class,$parent_target);
        $child=$parent->fork();
        $child->alias(RegressionAliasContract::class,RegressionAliasTarget::class);
        $this->assertSame($parent_target,$child->make(RegressionAliasConsumer::class)->service);
    }

    /**
     * 测试别名契约注入仍按契约目标类过滤祖先旧实例
     *
     * @return void
     */
    public function testAliasInjectionFiltersMismatchedAncestorInstance(): void {
        $parent=new Container();
        $parent->instance(RegressionAliasTarget::class,new \stdClass());
        $child=$parent->fork();
        $child->alias(RegressionAliasContract::class,RegressionAliasTarget::class);
        $service=$child->make(RegressionAliasConsumer::class)->service;
        $this->assertInstanceOf(RegressionAliasTarget::class,$service);
    }

}

/**
 * 构造依赖消费者
 */
final class RegressionConstructorConsumer {
    public function __construct(public ConcreteService $service) {
    }
}

/**
 * 同一抽象类型的两个属性(用于固定构建栈不能残留抽象名)
 */
final class RegressionDoubleStatusConsumer {
    #[AutowireProperty(AbstractStatus::class)]
    public AbstractStatus $first;

    #[AutowireProperty(AbstractStatus::class)]
    public AbstractStatus $second;
}

/**
 * 只用于显式类名用例的接口(避免干扰全局 ClassFinder 对 ServiceInterface 的既有断言)
 */
interface RegressionExplicitInterface {
}

/**
 * 绑定表里的默认实现
 */
final class RegressionBoundImplementation implements RegressionExplicitInterface {
}

/**
 * 显式指定的第二个实现
 */
final class RegressionAlternateService implements RegressionExplicitInterface {
}

/**
 * 显式指定第二个实现
 */
final class RegressionExplicitConsumer {
    #[AutowireProperty(RegressionAlternateService::class)]
    public RegressionExplicitInterface $service;
}

/**
 * 显式指定一个与声明类型无关的类
 */
final class RegressionIncompatibleConsumer {
    #[AutowireProperty(UserStatus::class)]
    public RegressionExplicitInterface $service;
}

/**
 * 没有任何实现类的接口
 */
interface RegressionMissingInterface {
}

/**
 * fresh() 用例接口
 */
interface RegressionFreshInterface {
}

/**
 * fresh() 用例实现类
 */
final class RegressionFreshImplementation implements RegressionFreshInterface {
}

/**
 * fresh() 抽象类用例
 */
abstract class RegressionFreshAbstract {
}

/**
 * fresh() 抽象类实现
 */
final class RegressionFreshConcrete extends RegressionFreshAbstract {
}

/**
 * 多实现接口注入用例
 */
interface RegressionHandlerInterface {
}

/**
 * 自引用实现(ClassFinder 优先命中)
 */
final class RegressionSelfReferencingHandler implements RegressionHandlerInterface {
    public function __construct(public RegressionHandlerInterface $inner) {
    }
}

/**
 * 已登记的多实现候选
 */
final class RegressionRegisteredHandler implements RegressionHandlerInterface {
}

/**
 * 联合类型用例: 无实现接口
 */
interface RegressionUnionMissingInterface {
}

/**
 * 联合类型用例: 可构造候选
 */
final class RegressionUnionFallback {
}

/**
 * 属性联合类型消费者
 */
final class RegressionUnionPropertyConsumer {
    #[AutowireProperty]
    public RegressionUnionMissingInterface|RegressionUnionFallback $service;
}

/**
 * Setter 联合类型消费者
 */
final class RegressionUnionSetterConsumer {
    public RegressionUnionFallback|RegressionUnionMissingInterface $service;

    #[AutowireSetter]
    public function setService(RegressionUnionMissingInterface|RegressionUnionFallback $service): void {
        $this->service=$service;
    }
}

/**
 * 属性接口注入消费者
 */
final class RegressionRegisteredPropertyConsumer {
    #[AutowireProperty]
    public RegressionHandlerInterface $service;
}

/**
 * Setter 接口注入消费者
 */
final class RegressionRegisteredSetterConsumer {
    public RegressionHandlerInterface $service;

    #[AutowireSetter]
    public function setService(RegressionHandlerInterface $service): void {
        $this->service=$service;
    }
}

/**
 * 父类私有属性注入用例
 */
class RegressionParentPrivate {
    #[AutowireProperty]
    private ConcreteService $service;

    public function service(): ConcreteService {
        return $this->service;
    }
}

/**
 * 父类私有属性注入子类
 */
final class RegressionChildPrivate extends RegressionParentPrivate {
}

/**
 * 本地绑定与交叉类型扫描用例: 第一个成员接口
 */
interface RegressionLocalFirstInterface {
}

/**
 * 本地绑定与交叉类型扫描用例: 第二个成员接口
 */
interface RegressionLocalSecondInterface {
}

/**
 * 登记在父容器或重新绑定前的旧实现
 */
final class RegressionLocalOldBoth implements RegressionLocalFirstInterface,RegressionLocalSecondInterface {
}

/**
 * 子容器本地绑定使用的新实现
 */
final class RegressionLocalNewBoth implements RegressionLocalFirstInterface,RegressionLocalSecondInterface,RegressionLocalAliasInterface {
}

/**
 * 交叉类型注入消费者
 */
final class RegressionLocalIntersectionConsumer {
    public function __construct(public RegressionLocalFirstInterface&RegressionLocalSecondInterface $service) {
    }
}

/**
 * 本地绑定与交叉类型扫描用例: 别名链中间契约
 */
interface RegressionLocalAliasInterface {
}

/**
 * 抽象类契约的公共基类
 */
abstract class RegressionLocalAbstractBase {
}

/**
 * 抽象类契约的旧实现
 */
final class RegressionLocalOldAbstract extends RegressionLocalAbstractBase {
}

/**
 * 抽象类契约的新实现
 */
final class RegressionLocalNewAbstract extends RegressionLocalAbstractBase {
}

/**
 * 抽象类契约注入消费者
 */
final class RegressionLocalAbstractConsumer {
    public function __construct(public RegressionLocalAbstractBase $service) {
    }
}

/**
 * 别名契约注入用例: 契约接口
 */
interface RegressionAliasContract {
}

/**
 * 别名契约注入用例: 目标契约
 */
interface RegressionAliasTarget extends RegressionAliasContract {
}

/**
 * 别名契约注入用例: 实现类
 */
final class RegressionAliasTargetInstance implements RegressionAliasTarget {
}

/**
 * 别名契约注入用例: 消费者
 */
final class RegressionAliasConsumer {
    public function __construct(public RegressionAliasContract $service) {
    }
}
