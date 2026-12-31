<?php

namespace Tests;

use PHPUnit\Framework\TestCase;

use AdminService\Cache;
use AdminService\Cache\CompileStore;
use AdminService\Config\Bootstrapper;
use AdminService\Config\Env;
use AdminService\Config\Repository;
use AdminService\Cookie;
use AdminService\exception\RouteException;
use AdminService\HttpRequest;
use AdminService\Log;
use AdminService\Log\Manager;
use AdminService\Response;
use AdminService\ResponseProcessor\Http;
use AdminService\Worker\WorkerResponse;
use base\CacheCompileMode;
use base\CookieOptions;
use base\LogLevel;
use base\NegotiationPolicy;
use base\SameSite;
use base\StreamDisconnectPolicy;

use function array_merge;
use function file_get_contents;
use function is_dir;
use function is_file;
use function is_link;
use function mkdir;
use function rmdir;
use function scandir;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;

/**
 * 公开选项枚举兼容入口测试
 */
class OptionEnumTest extends TestCase {

    /**
     * 临时目录
     * @var string
     */
    private string $dir;

    /**
     * 每个用例前创建隔离目录
     *
     * @return void
     */
    protected function setUp(): void {
        $this->dir=sys_get_temp_dir().'/adminservice_option_enum_'.uniqid('',true);
        mkdir($this->dir,0755,true);
    }

    /**
     * 每个用例后清理临时目录与门面状态
     *
     * @return void
     */
    protected function tearDown(): void {
        Log::reset();
        $this->removePath($this->dir);
    }

    /**
     * 递归清理临时目录
     *
     * @access private
     * @param string $path 路径
     * @return void
     */
    private function removePath(string $path): void {
        if(is_file($path)||is_link($path)) {
            @unlink($path);
            return;
        }
        if(!is_dir($path))
            return;
        foreach(scandir($path)?:array() as $entry) {
            if($entry==='.'||$entry==='..')
                continue;
            $this->removePath($path.'/'.$entry);
        }
        @rmdir($path);
    }

    /**
     * 构造日志配置
     *
     * @access private
     * @param array<string,mixed> $log 覆盖项
     * @return Repository
     */
    private function logConfig(array $log=array()): Repository {
        return new Repository(array('log'=>array_merge(array(
            'path'=>$this->dir,
            'ext_name'=>'.log',
            'dir_mode'=>0755,
            'max_size'=>104857600,
            'level'=>LogLevel::Debug,
            'flush_lines'=>0,
            'flush_bytes'=>0,
            'rule'=>array('file'=>'/^[a-zA-Z0-9_\-]+$/'),
            'row'=>'[{level}] {msg}',
            'default_file'=>'default'
        ),$log)));
    }

    /**
     * 构造响应
     *
     * @access private
     * @param mixed $negotiation 内容协商策略
     * @return Response
     */
    private function response(mixed $negotiation): Response {
        return new Response(new Repository(array(
            'response'=>array('default'=>array(
                'negotiation'=>$negotiation,
                'type'=>array(
                    'text/html'=>array('class'=>Http::class),
                    'text/plain'=>array('class'=>Http::class)
                )
            ))
        )));
    }

    /**
     * 测试: 日志级别接受枚举与字符串配置, 并按级别过滤
     *
     * @return void
     */
    public function testLogLevelEnumAndStringCompatibility(): void {
        $manager=new Manager($this->logConfig(array('level'=>LogLevel::Warning)));
        $manager->write('app',LogLevel::Info,'filtered');
        $manager->write('app','error','kept');
        $manager->flush();
        $content=(string)file_get_contents($this->dir.'/app.log');
        $this->assertStringNotContainsString('filtered',$content);
        $this->assertStringContainsString('kept',$content);

        Log::configure($this->logConfig());
        Log::writeTo(null,LogLevel::Info,'from facade enum');
        Log::flush();
        $content=(string)file_get_contents($this->dir.'/default.log');
        $this->assertStringContainsString('[info] from facade enum',$content);
    }

    /**
     * 测试: 内容协商策略接受枚举值
     *
     * @return void
     */
    public function testNegotiationPolicyEnum(): void {
        $response=$this->response(NegotiationPolicy::Off);
        $response->body('body');
        $response->prepare(new HttpRequest(array(
            'headers'=>array('Accept'=>'application/xml'),
            'server'=>array('REQUEST_METHOD'=>'GET')
        )));
        $this->assertSame(200,$response->status());
        $this->assertSame('',$response->header('Vary'));

        $response=$this->response(NegotiationPolicy::Fallback);
        $response->body('body');
        $response->prepare(new HttpRequest(array(
            'headers'=>array('Accept'=>'application/xml'),
            'server'=>array('REQUEST_METHOD'=>'GET')
        )));
        $this->assertSame(200,$response->status());
    }

    /**
     * 测试: 内容协商策略非法时抛出路由异常
     *
     * @return void
     */
    public function testNegotiationPolicyInvalidThrows(): void {
        $response=$this->response('strick');
        $response->body('body');
        try {
            $response->prepare(new HttpRequest(array(
                'headers'=>array('Accept'=>'text/html'),
                'server'=>array('REQUEST_METHOD'=>'GET')
            )));
            $this->fail('非法内容协商策略应抛异常');
        } catch(RouteException $e) {
            $this->assertStringContainsString("'strick'",$e->getMessage());
            $this->assertSame('response.default.negotiation',$e->getData()['key'] ?? null);
            $this->assertSame('strick',$e->getData()['policy'] ?? null);
            $this->assertSame(array('off','fallback','strict'),$e->getData()['allowed'] ?? null);
        }
    }

    /**
     * 测试: Cookie SameSite 接受枚举与字符串兼容
     *
     * @return void
     */
    public function testSameSiteEnumAndStringCompatibility(): void {
        $cookie=new Cookie(new Repository(array('cookie'=>array('samesite'=>SameSite::Strict))));
        $built=$cookie->build('name',new CookieOptions('value',samesite:SameSite::Strict));
        $this->assertSame('Strict',$built['samesite']);

        $built=$cookie->buildAll(array('name'=>array(
            'value'=>'value',
            'samesite'=>SameSite::None,
            'secure'=>true
        )));
        $this->assertSame('None',$built['name']['samesite']);
        $this->assertTrue($built['name']['secure']);

        $built=$cookie->build('name',new CookieOptions('value',samesite:'lax'));
        $this->assertSame('Lax',$built['samesite']);

        $cookie=new Cookie(new Repository(array('cookie'=>array('samesite'=>false))));
        $built=$cookie->build('name','value');
        $this->assertSame('',$built['samesite']);
    }

    /**
     * 测试: Cookie 批量选项拒绝非 SameSite 的对象
     *
     * @return void
     */
    public function testCookieOptionsRejectForeignEnum(): void {
        $this->expectException(\InvalidArgumentException::class);
        CookieOptions::fromArray(array('samesite'=>LogLevel::Info));
    }

    /**
     * 测试: 流式断开策略接受枚举值
     *
     * @return void
     */
    public function testStreamDisconnectPolicyEnum(): void {
        $response=$this->response(NegotiationPolicy::Off);
        $response->stream(static function(callable $write): void {
            $write('body');
        },'text/plain',array('on_disconnect'=>StreamDisconnectPolicy::Continue));
        $this->assertSame('continue',$response->streamOnDisconnect());
        $data=$response->export(new HttpRequest(array(
            'server'=>array('REQUEST_METHOD'=>'GET')
        )));
        $this->assertSame('continue',$data['stream_on_disconnect']);

        $worker=new WorkerResponse(200,array(),array(),'',
            static function(callable $write): void {},StreamDisconnectPolicy::Continue);
        $this->assertSame('continue',$worker->streamOnDisconnect());
    }

    /**
     * 测试: 编译缓存模式接受枚举配置并保留字符串返回
     *
     * @return void
     */
    public function testCompileModeEnumConfiguration(): void {
        $store=new CompileStore(new Repository(array(
            'cache'=>array(
                'path'=>$this->dir.'/cache',
                'compile'=>array(
                    'enabled'=>true,
                    'mode'=>CacheCompileMode::Always
                )
            )
        )));
        $this->assertSame('always',$store->mode());
        $this->assertSame(CacheCompileMode::Always,$store->modeEnum());
        $this->assertTrue($store->shouldValidate());

        $store=new CompileStore(new Repository(array(
            'cache'=>array(
                'path'=>$this->dir.'/cache',
                'compile'=>array(
                    'enabled'=>true,
                    'mode'=>'invalid'
                )
            )
        )));
        $this->assertSame('auto',$store->mode());
        $this->assertSame(CacheCompileMode::Auto,$store->modeEnum());
    }

    /**
     * 测试: Stringable 选项值保持旧强转兼容
     *
     * @return void
     */
    public function testStringableOptionValuesRemainCompatible(): void {
        $same_site=new class implements \Stringable {
            public function __toString(): string {
                return 'lax';
            }
        };
        $cookie=new Cookie(new Repository(array('cookie'=>array('samesite'=>$same_site))));
        $this->assertSame('Lax',$cookie->build('name','value')['samesite']);
        $this->assertSame('Lax',$cookie->build('name',CookieOptions::fromArray(array('samesite'=>$same_site)))['samesite']);

        $policy=new class implements \Stringable {
            public function __toString(): string {
                return 'off';
            }
        };
        $response=$this->response($policy);
        $response->body('body');
        $response->prepare(new HttpRequest(array(
            'headers'=>array('Accept'=>'application/xml'),
            'server'=>array('REQUEST_METHOD'=>'GET')
        )));
        $this->assertSame(200,$response->status());
        $this->assertSame('',$response->header('Vary'));
    }

    /**
     * 测试: WorkerResponse 拒绝非法流式策略
     *
     * @return void
     */
    public function testWorkerResponseRejectsInvalidStreamPolicy(): void {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('on_disconnect');
        new WorkerResponse(200,array(),array(),'',null,'finish');
    }

    /**
     * 测试: 通用缓存默认白名单允许存储公开枚举
     *
     * @return void
     */
    public function testCacheStoresEnumValuesWithDefaultWhitelist(): void {
        $cache=new Cache(new Repository(array(
            'cache'=>array(
                'path'=>$this->dir.'/cache',
                'dir_mode'=>0755,
                'default_ttl'=>60,
                'gc_probability'=>0
            )
        )));
        $this->assertTrue($cache->set('level',LogLevel::Info));
        $this->assertSame(LogLevel::Info,$cache->get('level'));
    }

    /**
     * 测试: 混合枚举与白名单对象的缓存值可读写
     *
     * @return void
     */
    public function testCacheStoresMixedEnumAndWhitelistedObject(): void {
        $cache=new Cache(new Repository(array(
            'cache'=>array(
                'path'=>$this->dir.'/cache',
                'dir_mode'=>0755,
                'default_ttl'=>60,
                'gc_probability'=>0,
                'unserialize_allowed_classes'=>array(\DateTimeImmutable::class)
            )
        )));
        $value=array(
            'level'=>LogLevel::Info,
            'at'=>new \DateTimeImmutable('2026-01-01T00:00:00+00:00')
        );
        $this->assertTrue($cache->set('mixed',$value));
        $loaded=$cache->get('mixed');
        $this->assertIsArray($loaded);
        $this->assertSame(LogLevel::Info,$loaded['level']);
        $this->assertInstanceOf(\DateTimeImmutable::class,$loaded['at']);
    }

    /**
     * 测试: 编译缓存允许导出枚举值
     *
     * @return void
     */
    public function testCompileStoreExportsEnumPayload(): void {
        $store=new CompileStore(new Repository(array(
            'cache'=>array(
                'path'=>$this->dir.'/cache',
                'compile'=>array(
                    'enabled'=>true,
                    'mode'=>CacheCompileMode::Always
                )
            )
        )));
        $this->assertTrue($store->save('config','fp',array('policy'=>NegotiationPolicy::Strict)));
        $loaded=$store->load('config',static fn(): string=>'fp',static fn(): array=>array('policy'=>NegotiationPolicy::Off));
        $this->assertSame(NegotiationPolicy::Strict,$loaded['policy']);
    }

    /**
     * 测试: 引导期环境值仍解析为编译模式枚举
     *
     * @return void
     */
    public function testBootstrapperCompileModeAcceptsEnvString(): void {
        $env=new Env("CACHE_COMPILE_MODE=always\nAPP_DEBUG=false");
        $store=(new Bootstrapper())->configStore($env);
        $this->assertSame('always',$store->mode());
        $this->assertSame(CacheCompileMode::Always,$store->modeEnum());
    }

}
