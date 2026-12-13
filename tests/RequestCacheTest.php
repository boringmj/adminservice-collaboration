<?php

namespace Tests;

use PHPUnit\Framework\TestCase;

use AdminService\App;
use AdminService\Application;
use AdminService\Container;
use AdminService\ContextStorage;
use AdminService\Error;
use AdminService\Exception;
use AdminService\RequestCache;
use AdminService\RequestContext;
use AdminService\Runtime;
use base\RequestCacheInterface;
use stdClass;

/**
 * 请求级缓存测试
 *
 * - 内存存取与记忆化
 * - 请求容器共享同一实例
 * - 请求之间与嵌套请求隔离
 */
class RequestCacheTest extends TestCase {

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
     * 测试基本存取、删除与清空
     *
     * @return void
     */
    public function testGetSetHasDeletePullAndClear(): void {
        $cache=new RequestCache();
        $this->assertFalse($cache->has('name'));
        $this->assertSame('fallback',$cache->get('name','fallback'));

        $cache->set('name','demo');
        $this->assertTrue($cache->has('name'));
        $this->assertSame('demo',$cache->get('name'));
        $this->assertSame('demo',$cache->pull('name'));
        $this->assertFalse($cache->has('name'));
        $this->assertSame('fallback',$cache->pull('name','fallback'));

        $cache->set('name','demo');
        $cache->delete('name');
        $this->assertFalse($cache->has('name'));

        $cache->set('a',1);
        $cache->set('b',2);
        $cache->clear();
        $this->assertFalse($cache->has('a'));
        $this->assertFalse($cache->has('b'));
    }

    /**
     * 测试缓存 `null` 与缺键的区分
     *
     * @return void
     */
    public function testCachedNullIsDistinguishedFromMissing(): void {
        $cache=new RequestCache();
        $cache->set('null',null);
        $this->assertTrue($cache->has('null'));
        $this->assertNull($cache->get('null','fallback'));
    }

    /**
     * 测试 `remember()` 命中后不再执行回调
     *
     * @return void
     */
    public function testRememberCachesResultAndSkipsCallback(): void {
        $cache=new RequestCache();
        $calls=0;
        $first=$cache->remember('value',function() use (&$calls): string {
            $calls++;
            return 'computed';
        });
        $second=$cache->remember('value',function() use (&$calls): string {
            $calls++;
            return 'other';
        });

        $this->assertSame('computed',$first);
        $this->assertSame('computed',$second);
        $this->assertSame(1,$calls);
    }

    /**
     * 测试回调异常不写入缓存
     *
     * @return void
     */
    public function testRememberDoesNotCacheException(): void {
        $cache=new RequestCache();
        try {
            $cache->remember('bad',function(): string {
                throw new \RuntimeException('fail');
            });
            $this->fail('应当抛出异常');
        } catch(\RuntimeException $e) {
            $this->assertSame('fail',$e->getMessage());
        }
        $this->assertFalse($cache->has('bad'));
    }

    /**
     * 测试对象按引用返回、数组按写时复制返回
     *
     * @return void
     */
    public function testObjectIdentityAndArrayCopy(): void {
        $cache=new RequestCache();
        $object=new stdClass();
        $object->name='demo';
        $cache->set('object',$object);
        $this->assertSame($object,$cache->get('object'));

        $cache->set('array',array('value'=>1));
        $copy=(array)$cache->get('array');
        $copy['value']=2;
        $this->assertSame(array('value'=>1),$cache->get('array'));
    }

    /**
     * 测试空键抛异常
     *
     * @return void
     */
    public function testEmptyKeyIsRejected(): void {
        $cache=new RequestCache();
        $this->expectException(Exception::class);
        $cache->get('');
    }

    /**
     * 测试同一请求内接口名、实现类名与上下文指向同一实例
     *
     * @return void
     */
    public function testRequestContainerSharesOneInstance(): void {
        $application=new Application();
        $by_interface=null;
        $by_class=null;
        $by_context=null;

        $application->handle(function() use (&$by_interface,&$by_class,&$by_context): void {
            $by_interface=App::get(RequestCacheInterface::class);
            $by_class=App::get(RequestCache::class);
            $by_context=App::get(RequestContext::class)->cache();
        });

        $this->assertInstanceOf(RequestCache::class,$by_interface);
        $this->assertSame($by_interface,$by_class);
        $this->assertSame($by_interface,$by_context);
    }

    /**
     * 测试连续请求不共享缓存
     *
     * @return void
     */
    public function testConsecutiveRequestsUseDifferentCaches(): void {
        $application=new Application();
        $first=null;
        $second=null;

        $application->handle(function() use (&$first): void {
            $first=App::get(RequestCacheInterface::class);
        });
        $application->handle(function() use (&$second): void {
            $second=App::get(RequestCacheInterface::class);
        });

        $this->assertNotSame($first,$second);
    }

    /**
     * 测试嵌套请求使用独立缓存
     *
     * @return void
     */
    public function testNestedRequestUsesItsOwnCache(): void {
        $application=new Application();
        $outer=null;
        $inner=null;

        $application->handle(function() use ($application,&$outer,&$inner): void {
            $outer=App::get(RequestCacheInterface::class);
            $application->handle(function() use (&$inner): void {
                $inner=App::get(RequestCacheInterface::class);
            });
        });

        $this->assertNotSame($outer,$inner);
    }

    /**
     * 测试请求结束时清空缓存
     *
     * @return void
     */
    public function testEndRequestClearsCache(): void {
        $application=new Application();
        $cache=null;

        $context=$application->handle(function() use (&$cache): RequestContext {
            $cache=App::get(RequestCacheInterface::class);
            $cache->set('key','value');
            return App::get(RequestContext::class);
        });

        $this->assertInstanceOf(RequestCache::class,$cache);
        $this->assertTrue($cache->has('key'));
        $this->assertInstanceOf(RequestContext::class,$context);

        $application->endRequest($context);

        $this->assertFalse($cache->has('key'));
    }

    /**
     * 测试请求外解析请求级缓存直接抛出异常
     *
     * @return void
     */
    public function testRequestCacheIsRejectedOutsideRequest(): void {
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Request cache is only available during a request.');
        App::get(RequestCacheInterface::class);
    }

    /**
     * 测试 `remember()` 缓存 `null`
     *
     * @return void
     */
    public function testRememberCachesNull(): void {
        $cache=new RequestCache();
        $calls=0;
        $first=$cache->remember('null',function() use (&$calls): ?string {
            $calls++;
            return null;
        });
        $second=$cache->remember('null',function() use (&$calls): ?string {
            $calls++;
            return 'other';
        });

        $this->assertNull($first);
        $this->assertNull($second);
        $this->assertSame(1,$calls);
        $this->assertTrue($cache->has('null'));
    }

    /**
     * 测试写操作与读取操作都拒绝空键
     *
     * @return void
     */
    public function testEmptyKeyIsRejectedForMutators(): void {
        $cache=new RequestCache();
        $cases=array(
            static fn()=>$cache->set('',1),
            static fn()=>$cache->has(''),
            static fn()=>$cache->delete(''),
            static fn()=>$cache->pull(''),
            static fn()=>$cache->remember('',static fn(): int=>1)
        );

        foreach($cases as $case) {
            try {
                $case();
                $this->fail('空键应当抛出异常');
            } catch(Exception $e) {
                $this->assertInstanceOf(Exception::class,$e);
            }
        }
    }

    /**
     * 测试请求回调抛异常后仍可在结束请求时清空缓存
     *
     * @return void
     */
    public function testEndRequestClearsCacheAfterCallbackException(): void {
        $application=new Application();
        $cache=null;

        try {
            $application->handle(function() use (&$cache): void {
                $cache=App::get(RequestCacheInterface::class);
                $cache->set('key','value');
                throw new \RuntimeException('boom');
            });
            $this->fail('应当抛出异常');
        } catch(\RuntimeException $e) {
            $this->assertSame('boom',$e->getMessage());
        }

        $context=$application->requestContext();
        $this->assertInstanceOf(RequestContext::class,$context);
        $this->assertInstanceOf(RequestCache::class,$cache);
        $this->assertTrue($cache->has('key'));

        $application->endRequest($context);

        $this->assertFalse($cache->has('key'));
    }

    /**
     * 测试控制器方法参数注入解析到请求级缓存
     *
     * @return void
     */
    public function testMethodInjectionResolvesRequestCache(): void {
        $application=new Application();
        $injected=null;
        $resolved=null;

        $application->handle(function() use (&$injected,&$resolved): void {
            $target=new class {
                public function take(RequestCacheInterface $cache): RequestCacheInterface {
                    return $cache;
                }
            };
            $injected=App::exec_class_function($target,'take',array());
            $resolved=App::get(RequestCacheInterface::class);
        });

        $this->assertSame($resolved,$injected);
    }

}
