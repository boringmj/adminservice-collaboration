<?php

namespace Tests;

use PHPUnit\Framework\TestCase;

use AdminService\App;
use AdminService\Autowire;
use AdminService\Container;
use AdminService\ContextStorage;
use AdminService\Error;
use AdminService\ReflectionCache;
use AdminService\Runtime;
use AdminService\exception\AutowireException;
use Tests\Fixtures\AbstractStatus;
use Tests\Fixtures\UserName;
use Tests\Fixtures\UserProfile;
use Tests\Fixtures\UserStatus;
use base\Attribute\AutowireMode;
use base\Attribute\AutowireProperty;
use base\Attribute\AutowireSetter;
use base\Attribute\PostConstruct;

/**
 * 构造后初始化测试
 *
 * - 验证 `#[PostConstruct]` 标记的方法在对象全部注入(含 Deferred)完成后自动调用
 * - 验证初始化失败清空剩余任务并回滚本轮登记
 * - 验证独立使用 `Autowire` 时初始化在 `autowire()` 结束即执行
 */
class PostConstructTest extends TestCase {

    /**
     * 每个用例使用干净的应用容器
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
     * 测试初始化方法的基本调用与形参注入
     * @return void
     */
    public function testPostConstructIsInvokedWithParameters(): void {
        $consumer=App::make(PostConstructParamConsumer::class);

        $this->assertTrue($consumer->booted);
        $this->assertInstanceOf(PostConstructDependency::class,$consumer->dependency);
    }

    /**
     * 测试既有夹具: 初始化参数按类型与别名绑定注入, 显式单依赖方法继续工作
     * @return void
     */
    public function testFixtureProfileWithAliasBinding(): void {
        App::bind(AbstractStatus::class,UserStatus::class);
        $profile=App::make(UserProfile::class);

        $this->assertTrue($profile->booted);
        $this->assertInstanceOf(UserName::class,$profile->name);
        $this->assertInstanceOf(AbstractStatus::class,$profile->status);
        $this->assertInstanceOf(UserName::class,$profile->explicit);
    }

    /**
     * 测试初始化在 Deferred 属性与 Deferred Setter 之后执行
     * @return void
     */
    public function testInitializerRunsAfterDeferredInjections(): void {
        $consumer=App::make(PostConstructDeferredConsumer::class);

        $this->assertTrue($consumer->sawAssembled);
        $this->assertSame($consumer->prop,$consumer->fromSetter);
    }

    /**
     * 测试刷新期新建对象的延迟注入与初始化在 make() 返回前完成
     * @return void
     */
    public function testObjectBuiltDuringInitializerIsFullyAssembled(): void {
        $consumer=App::make(PostConstructBuilderConsumer::class);

        $this->assertInstanceOf(PostConstructBuiltDependency::class,$consumer->built);
        $this->assertNotNull($consumer->built->dependency);
        $this->assertTrue($consumer->built->assembled);
    }

    /**
     * 测试多个初始化方法按声明顺序执行
     * @return void
     */
    public function testMultipleInitializersRunInDeclarationOrder(): void {
        PostConstructOrderTarget::$log=array();

        App::make(PostConstructOrderTarget::class);

        $this->assertSame(array('first','second'),PostConstructOrderTarget::$log);
    }

    /**
     * 测试初始化失败清空剩余任务并回滚本轮登记
     * @return void
     */
    public function testInitializerFailureClearsQueueAndRollsBack(): void {
        PostConstructFailureRoot::$laterReached=false;

        try {
            App::make(PostConstructFailureRoot::class);
            $this->fail('预期初始化失败抛异常');
        } catch(AutowireException $e) {
            $this->assertStringContainsString('PostConstruct method "boom"',$e->getMessage());
        }

        $this->assertFalse(App::getInstance()->hasInstance(PostConstructFailureRoot::class));
        $this->assertFalse(App::getInstance()->hasInstance(PostConstructPlainDependency::class));
        $this->assertFalse(PostConstructFailureRoot::$laterReached);

        // 队列已清空: 后续构建不受残留任务影响
        $plain=App::make(PostConstructPlainDependency::class);
        $this->assertInstanceOf(PostConstructPlainDependency::class,$plain);
    }

    /**
     * 测试延迟 Setter 方法体内调用容器入口不破坏外层回滚日志
     * @return void
     */
    public function testDeferredSetterContainerCallKeepsRollbackJournal(): void {
        try {
            App::make(PostConstructSetterApiRoot::class);
            $this->fail('预期初始化失败抛异常');
        } catch(AutowireException $e) {
            $this->assertStringContainsString('PostConstruct method "boom"',$e->getMessage());
        }

        $this->assertFalse(App::getInstance()->hasInstance(PostConstructSetterApiRoot::class));
        $this->assertFalse(App::getInstance()->hasInstance(PostConstructSetterApiDependency::class));
        $this->assertFalse(App::getInstance()->hasInstance(PostConstructSetterApiCreated::class));
    }

    /**
     * 测试独立调用 autowire() 时嵌套装配不提前刷新外层延迟任务
     * @return void
     */
    public function testStandaloneNestedAutowireDoesNotFlushParentEarly(): void {
        $events=array();
        $autowire=new Autowire(new ReflectionCache());
        $autowire->setInstanceResolver(function(string $class,bool $is_force=false,array &$flags=array()) use($autowire,&$events): object {
            $events[]='resolve:'.$class;
            if($class===StandaloneNestedChild::class) {
                // 父对象装配尚未完成时重入 autowire()
                $autowire->autowire(new StandaloneNestedInner());
                $events[]='nested-autowire-done';
            }
            return new $class();
        });
        $parent=new StandaloneNestedDeferredParent();

        $autowire->autowire($parent);

        $this->assertSame(array(
            'resolve:'.StandaloneNestedChild::class,
            'nested-autowire-done',
            'resolve:'.StandaloneNestedDeferredDep::class
        ),$events);
        $this->assertInstanceOf(StandaloneNestedDeferredDep::class,$parent->deferred);
    }

    /**
     * 测试独立使用 Autowire 时初始化在 autowire() 结束即执行
     * @return void
     */
    public function testStandaloneAutowireFlushesInitializers(): void {
        $autowire=new Autowire(new ReflectionCache());
        $target=new PostConstructStandaloneTarget();

        $autowire->autowire($target);

        $this->assertTrue($target->booted);
    }

    /**
     * 测试 Setter 与初始化注解不能同挂一处
     * @return void
     */
    public function testSetterAndPostConstructConflictIsRejected(): void {
        $this->expectException(AutowireException::class);
        $this->expectExceptionMessage('both #[AutowireSetter] and #[PostConstruct]');
        App::make(PostConstructSetterConflictTarget::class);
    }

}

final class PostConstructDependency {
}

final class PostConstructParamConsumer {

    public bool $booted=false;

    public ?PostConstructDependency $dependency=null;

    #[PostConstruct]
    public function boot(PostConstructDependency $dependency): void {
        $this->booted=true;
        $this->dependency=$dependency;
    }

}

final class PostConstructDeferredDependency {

    public bool $assembled=false;

    #[PostConstruct]
    public function init(): void {
        $this->assembled=true;
    }

}

final class PostConstructDeferredConsumer {

    public bool $sawAssembled=false;

    public ?PostConstructDeferredDependency $prop=null;

    public ?PostConstructDeferredDependency $fromSetter=null;

    #[AutowireProperty(PostConstructDeferredDependency::class,mode:AutowireMode::Deferred)]
    public ?PostConstructDeferredDependency $deferredProp=null;

    #[AutowireSetter(PostConstructDeferredDependency::class,mode:AutowireMode::Deferred)]
    public function setDeferred(PostConstructDeferredDependency $dependency): void {
        $this->fromSetter=$dependency;
    }

    #[PostConstruct]
    public function init(): void {
        $this->prop=$this->deferredProp;
        $this->sawAssembled=$this->deferredProp!==null&&$this->fromSetter!==null;
    }

}

final class PostConstructBuiltDependency {

    public bool $assembled=false;

    public ?PostConstructDependency $dependency=null;

    #[AutowireProperty(PostConstructDependency::class,mode:AutowireMode::Deferred)]
    public ?PostConstructDependency $deferredDependency=null;

    #[PostConstruct]
    public function init(): void {
        $this->dependency=$this->deferredDependency;
        $this->assembled=true;
    }

}

final class PostConstructBuilderConsumer {

    public ?PostConstructBuiltDependency $built=null;

    #[PostConstruct]
    public function init(): void {
        $this->built=App::fresh(PostConstructBuiltDependency::class);
    }

}

final class PostConstructOrderTarget {

    /** @var array<int,string> */
    public static array $log=array();

    #[PostConstruct]
    public function first(): void {
        self::$log[]='first';
    }

    #[PostConstruct]
    public function second(): void {
        self::$log[]='second';
    }

}

final class PostConstructPlainDependency {
}

final class PostConstructFailureRoot {

    public static bool $laterReached=false;

    public function __construct(public PostConstructPlainDependency $dependency) {
    }

    #[PostConstruct]
    public function boom(): void {
        throw new \RuntimeException('initializer failed');
    }

    #[PostConstruct]
    public function later(): void {
        self::$laterReached=true;
    }

}

final class PostConstructStandaloneTarget {

    public bool $booted=false;

    #[PostConstruct]
    public function boot(): void {
        $this->booted=true;
    }

}

final class PostConstructSetterConflictTarget {

    #[AutowireSetter(PostConstructDependency::class)]
    #[PostConstruct]
    public function setDependency(PostConstructDependency $dependency): void {
    }

}

final class PostConstructSetterApiDependency {
}

final class PostConstructSetterApiCreated {
}

final class PostConstructSetterApiRoot {

    public ?PostConstructSetterApiCreated $created=null;

    public function __construct(public PostConstructSetterApiDependency $constructorDep) {
    }

    /**
     * 延迟 Setter 方法体内调用容器入口
     *
     * @param PostConstructSetterApiDependency $dependency 依赖
     * @return void
     */
    #[AutowireSetter(PostConstructSetterApiDependency::class,mode:AutowireMode::Deferred)]
    public function setDeferred(PostConstructSetterApiDependency $dependency): void {
        $this->created=App::make(PostConstructSetterApiCreated::class);
    }

    #[PostConstruct]
    public function boom(): void {
        throw new \RuntimeException('initializer failed');
    }

}

final class StandaloneNestedDeferredParent {

    #[AutowireProperty(StandaloneNestedDeferredDep::class,mode:AutowireMode::Deferred)]
    public ?StandaloneNestedDeferredDep $deferred=null;

    #[AutowireProperty]
    public ?StandaloneNestedChild $child=null;

}

final class StandaloneNestedDeferredDep {
}

final class StandaloneNestedChild {
}

final class StandaloneNestedInner {
}
