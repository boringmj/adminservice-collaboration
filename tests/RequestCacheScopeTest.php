<?php

namespace Tests;

use PHPUnit\Framework\TestCase;

use AdminService\App;
use AdminService\Application;
use AdminService\Container;
use AdminService\ContextStorage;
use AdminService\DynamicProxy;
use AdminService\Error;
use AdminService\Exception;
use AdminService\RequestCache;
use AdminService\RequestCacheScopeResolver;
use AdminService\RequestContext;
use AdminService\Runtime;
use AdminService\exception\AutowireException;
use base\Attribute\AutowireLifecycle;
use base\Attribute\AutowireMethod;
use base\Attribute\AutowireMode;
use base\Attribute\AutowireProperty;
use base\Attribute\AutowireSetter;
use base\Attribute\Config;
use base\Attribute\RequestCacheScope;
use base\RequestCacheInterface;
use ReflectionClass;
use ReflectionFunction;
use stdClass;

/**
 * 无声明类的函数参数
 *
 * @param RequestCacheInterface $cache 请求级缓存
 * @return void
 */
function request_cache_scope_function_target(#[RequestCacheScope] RequestCacheInterface $cache): void { }

/**
 * 自动使用声明类作为作用域的构造目标
 */
final class RequestCacheAutoScopeTarget {

    public function __construct(
        #[RequestCacheScope]
        public RequestCacheInterface $cache
    ) { }

}

/**
 * 显式作用域的构造目标
 */
final class RequestCacheExplicitScopeTarget {

    public function __construct(
        #[RequestCacheScope('explicit')]
        public RequestCacheInterface $cache
    ) { }

}

/**
 * 显式作用域带前导反斜杠的构造目标
 */
final class RequestCacheTrimmedScopeTarget {

    public function __construct(
        #[RequestCacheScope('\Tests\RequestCacheTrimmedScopeTarget')]
        public RequestCacheInterface $cache
    ) { }

}

/**
 * 属性注入作用域目标
 */
final class RequestCachePropertyScopeTarget {

    #[AutowireProperty(RequestCacheInterface::class)]
    #[RequestCacheScope]
    public RequestCacheInterface $cache;

}

/**
 * Setter 注入作用域目标
 */
final class RequestCacheSetterScopeTarget {

    public RequestCacheInterface $cache;

    #[AutowireSetter(RequestCacheInterface::class)]
    public function setCache(#[RequestCacheScope] RequestCacheInterface $cache): void {
        $this->cache=$cache;
    }

}

/**
 * 单依赖方法注入作用域目标
 */
final class RequestCacheMethodScopeTarget {

    public RequestCacheInterface $cache;

    #[AutowireMethod(RequestCacheInterface::class)]
    public function setCache(#[RequestCacheScope] RequestCacheInterface $cache): void {
        $this->cache=$cache;
    }

}

/**
 * 生命周期方法注入作用域目标
 */
final class RequestCacheLifecycleScopeTarget {

    public RequestCacheInterface $cache;

    #[AutowireLifecycle]
    public function init(#[RequestCacheScope] RequestCacheInterface $cache): void {
        $this->cache=$cache;
    }

}

/**
 * promoted 属性同时声明 AutowireProperty 的作用域目标
 */
final class RequestCachePromotedPropertyScopeTarget {

    public function __construct(
        #[AutowireProperty(RequestCacheInterface::class)]
        #[RequestCacheScope]
        public RequestCacheInterface $cache
    ) { }

}

/**
 * 继承作用域父类
 */
class RequestCacheBaseScopeTarget {

    public function __construct(
        #[RequestCacheScope]
        public RequestCacheInterface $cache
    ) { }

}

/**
 * 继承作用域子类
 */
final class RequestCacheChildScopeTarget extends RequestCacheBaseScopeTarget { }

/**
 * trait 注入作用域
 */
trait RequestCacheScopeTrait {

    public function __construct(
        #[RequestCacheScope]
        public RequestCacheInterface $cache
    ) { }

}

/**
 * 使用 trait 的作用域目标
 */
final class RequestCacheTraitScopeTarget {

    use RequestCacheScopeTrait;

}

/**
 * 解析结果不是请求缓存的注入目标
 */
final class RequestCacheInvalidScopeTarget {

    public function __construct(
        #[RequestCacheScope]
        public stdClass $service
    ) { }

}

/**
 * 作用域与配置注入冲突的目标
 */
final class RequestCacheConfigScopeTarget {

    public function __construct(
        #[RequestCacheScope]
        #[Config('app.timezone')]
        public string $timezone
    ) { }

}

/**
 * 只有作用域注解、没有注入注解的属性
 */
final class RequestCacheOrphanScopeTarget {

    #[RequestCacheScope]
    public RequestCacheInterface $cache;

}

/**
 * 作用域与代理模式冲突的目标
 */
final class RequestCacheProxyScopeTarget {

    #[AutowireProperty(RequestCacheInterface::class,mode:AutowireMode::Proxy)]
    #[RequestCacheScope]
    public DynamicProxy $cache;

}

/**
 * 作用域与延迟模式冲突的目标
 */
final class RequestCacheDeferredScopeTarget {

    #[AutowireProperty(RequestCacheInterface::class,mode:AutowireMode::Deferred)]
    #[RequestCacheScope]
    public RequestCacheInterface $cache;

}

/**
 * 显式实参与作用域冲突的目标
 */
final class RequestCacheExplicitArgumentTarget {

    public function take(#[RequestCacheScope] RequestCacheInterface $cache): RequestCacheInterface {
        return $cache;
    }

}

/**
 * 请求级缓存作用域测试
 */
class RequestCacheScopeTest extends TestCase {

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
     * 测试作用域键隔离与嵌套
     *
     * @return void
     */
    public function testScopeIsolatesKeysAndNestedScopes(): void {
        $cache=new RequestCache();
        $a=$cache->scope('a');
        $b=$cache->scope('b');
        $cache->set('id','root');
        $cache->set('a:b','root-colon');
        $a->set('id','a');
        $a->set('b','scoped');
        $b->set('id','b');

        $this->assertSame('root',$cache->get('id'));
        $this->assertSame('root-colon',$cache->get('a:b'));
        $this->assertSame('a',$a->get('id'));
        $this->assertSame('scoped',$a->get('b'));
        $this->assertSame('b',$b->get('id'));

        $nested=$a->scope('c');
        $a->set('c:id','literal');
        $nested->set('id','nested');
        $this->assertSame('literal',$a->get('c:id'));
        $this->assertSame('nested',$nested->get('id'));
    }

    /**
     * 测试子作用域清理只影响本前缀
     *
     * @return void
     */
    public function testScopedClearOnlyClearsItsPrefix(): void {
        $cache=new RequestCache();
        $a=$cache->scope('a');
        $b=$cache->scope('b');
        $cache->set('id','root');
        $cache->set('a:b','root-colon');
        $a->set('id','a');
        $b->set('id','b');

        $a->clear();

        $this->assertFalse($a->has('id'));
        $this->assertSame('root',$cache->get('id'));
        $this->assertSame('root-colon',$cache->get('a:b'));
        $this->assertSame('b',$b->get('id'));
    }

    /**
     * 测试根清理清空全部作用域
     *
     * @return void
     */
    public function testRootClearClearsAllScopes(): void {
        $cache=new RequestCache();
        $a=$cache->scope('a');
        $b=$cache->scope('b');
        $a->set('id','a');
        $b->set('id','b');

        $cache->clear();

        $this->assertFalse($a->has('id'));
        $this->assertFalse($b->has('id'));
        $this->assertFalse($cache->has('a:id'));
    }

    /**
     * 测试作用域规范化前导反斜杠并拒绝非法值
     *
     * @return void
     */
    public function testScopeNormalizesAndRejectsInvalidValues(): void {
        $cache=new RequestCache();
        $view=$cache->scope('\a');
        $view->set('id',1);
        $this->assertSame(1,$cache->scope('a')->get('id'));

        foreach(array('','a:b',"a\nb",' a') as $scope) {
            try {
                $cache->scope($scope);
                $this->fail('非法作用域应当抛出异常: '.$scope);
            } catch(Exception $e) {
                $this->assertInstanceOf(Exception::class,$e);
            }
        }
    }

    /**
     * 测试控制字符键被拒绝
     *
     * @return void
     */
    public function testKeyRejectsControlCharacters(): void {
        $cache=new RequestCache();
        $this->expectException(Exception::class);
        $cache->set("bad\x1Fkey",1);
    }

    /**
     * 测试自动使用声明类名作为作用域
     *
     * @return void
     */
    public function testAutoScopeUsesDeclaringClass(): void {
        $application=new Application();
        $scoped=null;
        $root=null;

        $application->handle(function() use (&$scoped,&$root): void {
            $target=App::get(RequestCacheAutoScopeTarget::class);
            $scoped=$target->cache;
            $root=App::get(RequestCacheInterface::class);
            $scoped->set('id','scoped');
        });

        $this->assertInstanceOf(RequestCacheInterface::class,$scoped);
        $this->assertSame('scoped',$scoped->get('id'));
        $this->assertFalse($root->has('id'));
        $this->assertSame('scoped',$root->scope(RequestCacheAutoScopeTarget::class)->get('id'));
    }

    /**
     * 测试显式作用域与前导反斜杠归一化
     *
     * @return void
     */
    public function testExplicitAndTrimmedScopes(): void {
        $application=new Application();
        $root=null;

        $application->handle(function() use (&$root): void {
            $root=App::get(RequestCacheInterface::class);
            App::get(RequestCacheExplicitScopeTarget::class)->cache->set('id','explicit');
            App::get(RequestCacheTrimmedScopeTarget::class)->cache->set('id','trimmed');
        });

        $this->assertSame('explicit',$root->scope('explicit')->get('id'));
        $this->assertSame('trimmed',$root->scope(RequestCacheTrimmedScopeTarget::class)->get('id'));
    }

    /**
     * 测试属性注入作用域
     *
     * @return void
     */
    public function testPropertyInjectionScope(): void {
        $application=new Application();
        $root=null;

        $application->handle(function() use (&$root): void {
            $root=App::get(RequestCacheInterface::class);
            App::get(RequestCachePropertyScopeTarget::class)->cache->set('id','property');
        });

        $this->assertSame('property',$root->scope(RequestCachePropertyScopeTarget::class)->get('id'));
    }

    /**
     * 测试 Setter 注入作用域
     *
     * @return void
     */
    public function testSetterInjectionScope(): void {
        $application=new Application();
        $root=null;

        $application->handle(function() use (&$root): void {
            $root=App::get(RequestCacheInterface::class);
            App::get(RequestCacheSetterScopeTarget::class)->cache->set('id','setter');
        });

        $this->assertSame('setter',$root->scope(RequestCacheSetterScopeTarget::class)->get('id'));
    }

    /**
     * 测试单依赖方法注入作用域
     *
     * @return void
     */
    public function testMethodInjectionScope(): void {
        $application=new Application();
        $root=null;

        $application->handle(function() use (&$root): void {
            $root=App::get(RequestCacheInterface::class);
            App::get(RequestCacheMethodScopeTarget::class)->cache->set('id','method');
        });

        $this->assertSame('method',$root->scope(RequestCacheMethodScopeTarget::class)->get('id'));
    }

    /**
     * 测试生命周期方法注入作用域
     *
     * @return void
     */
    public function testLifecycleInjectionScope(): void {
        $application=new Application();
        $root=null;

        $application->handle(function() use (&$root): void {
            $root=App::get(RequestCacheInterface::class);
            App::get(RequestCacheLifecycleScopeTarget::class)->cache->set('id','lifecycle');
        });

        $this->assertSame('lifecycle',$root->scope(RequestCacheLifecycleScopeTarget::class)->get('id'));
    }

    /**
     * 测试 promoted 属性同时使用 AutowireProperty 被拒绝
     *
     * @return void
     */
    public function testPromotedPropertyWithAutowirePropertyIsRejected(): void {
        $this->expectException(\InvalidArgumentException::class);
        App::get(RequestCachePromotedPropertyScopeTarget::class);
    }

    /**
     * 测试继承时使用声明类作用域
     *
     * @return void
     */
    public function testInheritedScopeUsesDeclaringClass(): void {
        $application=new Application();
        $root=null;

        $application->handle(function() use (&$root): void {
            $root=App::get(RequestCacheInterface::class);
            App::get(RequestCacheChildScopeTarget::class)->cache->set('id','child');
        });

        $this->assertSame('child',$root->scope(RequestCacheBaseScopeTarget::class)->get('id'));
        $this->assertFalse($root->scope(RequestCacheChildScopeTarget::class)->has('id'));
    }

    /**
     * 测试 trait 使用方类名作为作用域
     *
     * @return void
     */
    public function testTraitScopeUsesUsingClass(): void {
        $application=new Application();
        $root=null;

        $application->handle(function() use (&$root): void {
            $root=App::get(RequestCacheInterface::class);
            App::get(RequestCacheTraitScopeTarget::class)->cache->set('id','trait');
        });

        $this->assertSame('trait',$root->scope(RequestCacheTraitScopeTarget::class)->get('id'));
    }

    /**
     * 测试匿名类自动作用域被拒绝
     *
     * @return void
     */
    public function testAutoScopeRejectsAnonymousClass(): void {
        $target=new class {
            public function __construct(
                #[RequestCacheScope]
                ?RequestCacheInterface $cache=null
            ) { }
        };
        $constructor=(new ReflectionClass($target))->getConstructor();
        $this->assertNotNull($constructor);

        $this->expectException(\InvalidArgumentException::class);
        RequestCacheScopeResolver::forParameter($constructor->getParameters()[0]);
    }

    /**
     * 测试函数参数自动作用域被拒绝
     *
     * @return void
     */
    public function testAutoScopeRejectsFunctionParameter(): void {
        $reflection=new ReflectionFunction('Tests\request_cache_scope_function_target');

        $this->expectException(\InvalidArgumentException::class);
        RequestCacheScopeResolver::forParameter($reflection->getParameters()[0]);
    }

    /**
     * 测试非请求缓存注入点直接抛异常
     *
     * @return void
     */
    public function testNonRequestCacheTargetThrows(): void {
        $application=new Application();

        $this->expectException(Exception::class);
        $application->handle(function(): void {
            App::get(RequestCacheInvalidScopeTarget::class);
        });
    }

    /**
     * 测试作用域与配置注入冲突
     *
     * @return void
     */
    public function testConfigConflictThrows(): void {
        $this->expectException(\InvalidArgumentException::class);
        App::get(RequestCacheConfigScopeTarget::class);
    }

    /**
     * 测试只有作用域注解的属性被拒绝
     *
     * @return void
     */
    public function testOrphanPropertyScopeThrows(): void {
        $this->expectException(\InvalidArgumentException::class);
        App::get(RequestCacheOrphanScopeTarget::class);
    }

    /**
     * 测试作用域与代理模式冲突
     *
     * @return void
     */
    public function testProxyModeConflictThrows(): void {
        $this->expectException(AutowireException::class);
        App::get(RequestCacheProxyScopeTarget::class);
    }

    /**
     * 测试作用域与延迟模式冲突
     *
     * @return void
     */
    public function testDeferredModeConflictThrows(): void {
        $this->expectException(AutowireException::class);
        App::get(RequestCacheDeferredScopeTarget::class);
    }

    /**
     * 测试显式实参与作用域冲突
     *
     * @return void
     */
    public function testExplicitArgumentScopeThrows(): void {
        $application=new Application();

        $this->expectException(Exception::class);
        $application->handle(function(): void {
            $target=new RequestCacheExplicitArgumentTarget();
            App::exec_class_function($target,'take',array(App::get(RequestCacheInterface::class)));
        });
    }

    /**
     * 测试请求结束时清空所有作用域
     *
     * @return void
     */
    public function testEndRequestClearsScopedViews(): void {
        $application=new Application();
        $view=null;

        $context=$application->handle(function() use (&$view): RequestContext {
            $target=App::get(RequestCacheAutoScopeTarget::class);
            $view=$target->cache;
            $view->set('id','scoped');
            return App::get(RequestContext::class);
        });

        $this->assertInstanceOf(RequestCacheInterface::class,$view);
        $this->assertTrue($view->has('id'));
        $this->assertInstanceOf(RequestContext::class,$context);

        $application->endRequest($context);

        $this->assertFalse($view->has('id'));
    }

}
