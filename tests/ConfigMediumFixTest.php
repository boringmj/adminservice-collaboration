<?php

namespace Tests;

use PHPUnit\Framework\TestCase;

use AdminService\App;
use AdminService\Application;
use AdminService\Cache;
use AdminService\Config\Env;
use AdminService\Config\EnvSnapshot;
use AdminService\Config\Repository;
use AdminService\Container;
use AdminService\ContextStorage;
use AdminService\Error;
use AdminService\Log;
use AdminService\Runtime;
use base\CacheTarget;
use base\ConfigInterface;
use base\Container as ContainerContract;
use base\LogInterface;
use Tests\Fixtures\LogStub;

use function AdminService\env;
use function AdminService\env_snapshot;
use function error_reporting;
use function file_get_contents;
use function file_put_contents;
use function getenv;
use function ini_set;
use function is_dir;
use function is_file;
use function is_link;
use function mkdir;
use function putenv;
use function rmdir;
use function scandir;
use function symlink;
use function sys_get_temp_dir;
use function tempnam;
use function uniqid;
use function unlink;

/**
 * 配置、缓存与日志域中风险修复回归
 *
 * - 缓存清理不跟随符号链接
 * - Runtime::reload($env) 替换环境快照
 * - 自定义日志实现 flush 失败不被回落掩盖
 */
class ConfigMediumFixTest extends TestCase {

    /**
     * 临时目录
     * @var string
     */
    private string $dir;

    /**
     * 用例前的 Runtime 路径
     * @var string
     */
    private string $old_runtime;

    /**
     * 用例前的环境快照
     * @var Env
     */
    private Env $old_snapshot;

    /**
     * 用例前的环境快照路径覆盖
     * @var string|false
     */
    private string|false $old_env_cache=false;

    /**
     * 用例前的应用容器
     * @var \base\Container|null
     */
    private ?\base\Container $old_app=null;

    /**
     * 每个用例前准备隔离目录与进程状态
     *
     * @return void
     */
    protected function setUp(): void {
        $this->dir=sys_get_temp_dir().'/adminservice_medium_config_'.uniqid('',true);
        mkdir($this->dir,0755,true);
        $this->old_runtime=Runtime::path();
        $this->old_snapshot=env_snapshot();
        $this->old_env_cache=getenv('ADMINSERVICE_TEST_ENV_CACHE');
        $this->old_app=App::hasInstance()?App::getInstance():null;
        putenv('ADMINSERVICE_TEST_ENV_CACHE='.$this->dir.'/env.cache.php');
        Runtime::setPath($this->dir.'/runtime');
        Error::reset();
        Error::setContainer(null);
        ContextStorage::reset();
        Log::reset();
    }

    /**
     * 每个用例后恢复进程状态并清理临时目录
     *
     * @return void
     */
    protected function tearDown(): void {
        Error::reset();
        Error::setContainer(null);
        Error::setInitialized(false);
        ContextStorage::reset();
        Log::reset();
        if($this->old_app!==null)
            App::setInstance($this->old_app);
        if($this->old_env_cache===false)
            putenv('ADMINSERVICE_TEST_ENV_CACHE');
        else
            putenv('ADMINSERVICE_TEST_ENV_CACHE='.$this->old_env_cache);
        EnvSnapshot::replace($this->old_snapshot);
        Runtime::setPath($this->old_runtime);
        $this->removePath($this->dir);
    }

    /**
     * 测试: clearAll 不跟随 runtime 编译根符号链接
     *
     * @return void
     */
    public function testClearAllDoesNotFollowSymlinkedRuntimeCompileRoot(): void {
        $runtime=$this->dir.'/runtime';
        $target=$this->dir.'/runtime_target';
        mkdir($runtime.'/cache',0755,true);
        mkdir($target,0755,true);
        $config_file=$target.'/config.cache.php';
        file_put_contents($config_file,'<?php return array();');
        if(!@symlink($target,$runtime.'/cache/compile'))
            $this->markTestSkipped('当前系统无法创建目录符号链接');
        Runtime::setPath($runtime);
        $cache=new Cache($this->makeConfig(array('path'=>$this->dir.'/custom_cache')));

        $this->assertFalse($cache->clearAll(),'runtime 编译根为符号链接应返回失败');
        $this->assertTrue(is_file($config_file),'符号链接目标中的配置快照不得被删除');
        $this->assertTrue(is_link($runtime.'/cache/compile'),'符号链接本身应保留');
    }

    /**
     * 测试: runtime/cache 中间层为符号链接时清理不跟随
     *
     * @return void
     */
    public function testClearDoesNotFollowSymlinkedRuntimeCacheDir(): void {
        $runtime=$this->dir.'/runtime';
        $target=$this->dir.'/runtime_cache_target';
        mkdir($runtime,0755,true);
        mkdir($target.'/compile',0755,true);
        $config_file=$target.'/compile/config.cache.php';
        file_put_contents($config_file,'<?php return array();');
        if(!@symlink($target,$runtime.'/cache'))
            $this->markTestSkipped('当前系统无法创建目录符号链接');
        Runtime::setPath($runtime);
        $cache=new Cache($this->makeConfig(array('path'=>$this->dir.'/custom_cache')));

        $this->assertFalse($cache->clearAll(),'runtime/cache 为符号链接时 clearAll 应返回失败');
        $this->assertFalse($cache->clearCompile(CacheTarget::Config),'runtime/cache 为符号链接时 config 目标清理应返回失败');
        $this->assertTrue(is_file($config_file),'符号链接目标中的配置快照不得被删除');
        $this->assertTrue(is_link($runtime.'/cache'),'符号链接本身应保留');
    }

    /**
     * 测试: 无根相对路径折叠为空时保持当前目录
     *
     * @return void
     */
    public function testRuntimeRelativeDotPathPreserved(): void {
        $this->assertSame('.',Runtime::path(new Env("RUNTIME_PATH=.\n")));
        $this->assertSame('.',Runtime::path(new Env("RUNTIME_PATH=a/..\n")));
        $this->assertSame('../shared',Runtime::path(new Env("RUNTIME_PATH=../shared\n")));
    }

    /**
     * 测试: clearCompile 与 clear 不跟随 cache.path 符号链接
     *
     * @return void
     */
    public function testClearCompileAndClearDoNotFollowSymlinkedCachePath(): void {
        $target=$this->dir.'/cache_target';
        mkdir($target.'/compile/view',0755,true);
        mkdir($target.'/kv/default',0755,true);
        file_put_contents($target.'/compile/routes.cache.php','<?php return array();');
        file_put_contents($target.'/compile/view/a.php','<?php return array();');
        file_put_contents($target.'/kv/default/entry.cache.php','<?php return array();');
        $link=$this->dir.'/cache_link';
        if(!@symlink($target,$link))
            $this->markTestSkipped('当前系统无法创建目录符号链接');
        $cache=new Cache($this->makeConfig(array('path'=>$link)));

        $this->assertFalse($cache->clearCompile(CacheTarget::Routes),'cache.path 为符号链接时单目标清理应返回失败');
        $this->assertFalse($cache->clearCompile(),'cache.path 为符号链接时全部编译缓存清理应返回失败');
        $this->assertFalse($cache->clearCompile(CacheTarget::View),'cache.path 为符号链接时视图缓存清理应返回失败');
        $this->assertFalse($cache->clear(),'cache.path 为符号链接时池清理应返回失败');
        $this->assertTrue(is_file($target.'/compile/routes.cache.php'),'符号链接目标中的路由缓存不得被删除');
        $this->assertTrue(is_file($target.'/compile/view/a.php'),'符号链接目标中的视图缓存不得被删除');
        $this->assertTrue(is_file($target.'/kv/default/entry.cache.php'),'符号链接目标中的池缓存不得被删除');
        $this->assertTrue(is_link($link),'符号链接本身应保留');
    }

    /**
     * 测试: clear 不跟随 cache/kv 符号链接
     *
     * @return void
     */
    public function testClearDoesNotFollowSymlinkedKvRoot(): void {
        $root=$this->dir.'/cache';
        $target=$this->dir.'/kv_target';
        mkdir($root,0755,true);
        mkdir($target.'/default',0755,true);
        $file=$target.'/default/entry.cache.php';
        file_put_contents($file,'<?php return array();');
        if(!@symlink($target,$root.'/kv'))
            $this->markTestSkipped('当前系统无法创建目录符号链接');
        $cache=new Cache($this->makeConfig(array('path'=>$root)));

        $this->assertFalse($cache->clear(),'cache/kv 为符号链接时应返回失败');
        $this->assertTrue(is_file($file),'符号链接目标中的池缓存不得被删除');
        $this->assertTrue(is_link($root.'/kv'),'符号链接本身应保留');
    }

    /**
     * 测试: reload 显式传入 Env 时替换环境快照
     *
     * @return void
     */
    public function testReloadWithExplicitEnvReplacesSnapshot(): void {
        EnvSnapshot::replace(new Env("RUNTIME_PATH=/tmp/medium_old_runtime\nKEY=old\n"));
        Runtime::setPath('/tmp/medium_old_runtime');
        $env=new Env("RUNTIME_PATH=/tmp/medium_new_runtime\nKEY=new\n");

        $this->assertSame('/tmp/medium_new_runtime',Runtime::reload($env));
        $this->assertSame('new',env('KEY'),'reload 后 env() 应返回传入的快照');
        $this->assertSame('new',env_snapshot()->get('KEY'));
        $this->assertSame('/tmp/medium_new_runtime',Runtime::path());

        Runtime::reset();
        $this->assertSame('/tmp/medium_new_runtime',Runtime::path(),'reset 后路径应仍按新快照计算');
    }

    /**
     * 测试: 错误出口不被门面 flush 掩盖自定义日志 flush 失败
     *
     * @return void
     */
    public function testErrorOutletReportsCustomLogFlushFailure(): void {
        $logger=new class extends LogStub {
            /** @var int flush 调用次数 */
            public int $flush_calls=0;

            public function flush(): void {
                $this->flush_calls++;
                throw new \RuntimeException('custom flush failed');
            }
        };
        $container=new Container();
        $container->instance(ConfigInterface::class,new Repository(array('app'=>array('debug'=>false))));
        $container->instance(LogInterface::class,$logger);
        $log_file=tempnam(sys_get_temp_dir(),'medium_config_error_');
        $old_log=ini_set('error_log',$log_file);
        $previous=error_reporting(E_ALL);
        try {
            Error::setContainer($container);
            Error::setInitialized(true);
            Error::beginRequest($container);
            Error::handleError(E_USER_WARNING,'flush failure test',__FILE__,__LINE__);
            $response=Error::renderRequestResponse(null,$container);
            $logged=(string)file_get_contents($log_file);
        } finally {
            error_reporting($previous);
            if($old_log!==false)
                ini_set('error_log',$old_log);
            Error::reset();
            Error::setContainer(null);
            Error::setInitialized(false);
            if(is_file($log_file))
                unlink($log_file);
        }

        $this->assertSame(1,$logger->flush_calls,'自定义日志 flush 应被调用');
        $this->assertStringContainsString('日志记录失败',$response['body']);
        $this->assertStringContainsString('error outlet log failed',$logged);
        $this->assertStringContainsString('custom flush failed',$logged);
    }

    /**
     * 测试: 请求收尾汇报自定义日志 flush 失败
     *
     * @return void
     */
    public function testEndRequestReportsCustomLogFlushFailure(): void {
        load_test_config();
        App::setInstance(new Container());
        App::init();
        Error::reset();
        Error::setContainer(null);
        ContextStorage::reset();
        Log::reset();
        $logger=new class extends LogStub {
            /** @var int flush 调用次数 */
            public int $flush_calls=0;

            public function flush(): void {
                $this->flush_calls++;
                throw new \RuntimeException('custom flush failed');
            }
        };
        $application=new Application();
        $application->handle(function(ContainerContract $container) use ($logger): void {
            $container->instance(LogInterface::class,$logger);
        });
        $context=$application->requestContext();
        $this->assertNotNull($context);
        $log_file=tempnam(sys_get_temp_dir(),'medium_config_request_');
        $old_log=ini_set('error_log',$log_file);
        try {
            $application->endRequest($context);
            $logged=(string)file_get_contents($log_file);
        } finally {
            if($old_log!==false)
                ini_set('error_log',$old_log);
            if(is_file($log_file))
                unlink($log_file);
        }

        $this->assertSame(1,$logger->flush_calls,'请求容器日志 flush 应被调用');
        $this->assertStringContainsString('Log flush failed at request end',$logged);
        $this->assertStringContainsString('custom flush failed',$logged);
    }

    /**
     * 构造缓存配置
     *
     * @param array<string,mixed> $overrides 覆盖项
     * @return Repository
     */
    private function makeConfig(array $overrides=array()): Repository {
        $cache=array_merge(array(
            'path'=>$this->dir.'/cache',
            'dir_mode'=>0755,
            'default_pool'=>'default',
            'default_ttl'=>60,
            'gc_probability'=>0,
            'gc_divisor'=>100,
            'gc_max_files'=>200,
            'compile'=>array(
                'enabled'=>true,
                'mode'=>'auto',
                'config'=>true,
                'route'=>true,
                'container'=>true
            )
        ),$overrides);
        return new Repository(array('cache'=>$cache));
    }

    /**
     * 递归删除临时目录
     *
     * @param string $path 文件或目录
     * @return void
     */
    private function removePath(string $path): void {
        if(is_link($path)||is_file($path)) {
            @unlink($path);
            return;
        }
        if(!is_dir($path))
            return;
        $entries=scandir($path);
        if($entries!==false) {
            foreach($entries as $entry) {
                if($entry==='.'||$entry==='..')
                    continue;
                $this->removePath($path.'/'.$entry);
            }
        }
        @rmdir($path);
    }

}
