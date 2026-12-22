<?php

namespace Tests;

use PHPUnit\Framework\TestCase;

use AdminService\Cache;
use AdminService\Cache\CompileStore;
use AdminService\Config\Repository;
use AdminService\Console\Command\CacheCommandSupport;
use base\CacheTarget;
use InvalidArgumentException;

use function array_merge;
use function file_put_contents;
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
 * 编译缓存目标枚举测试
 */
class CacheTargetTest extends TestCase {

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
        $this->dir=sys_get_temp_dir().'/adminservice_cache_target_'.uniqid('',true);
        mkdir($this->dir,0755,true);
    }

    /**
     * 每个用例后清理临时目录
     *
     * @return void
     */
    protected function tearDown(): void {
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
     * 构造缓存配置
     *
     * @access private
     * @param array<string,mixed> $compile 编译缓存覆盖项
     * @return Repository
     */
    private function config(array $compile=array()): Repository {
        return new Repository(array(
            'cache'=>array(
                'path'=>$this->dir.'/cache',
                'dir_mode'=>0755,
                'compile'=>array_merge(array(
                    'enabled'=>true,
                    'mode'=>'always',
                    'config'=>true,
                    'route'=>true,
                    'container'=>true,
                    'view'=>true
                ),$compile)
            )
        ));
    }

    /**
     * 测试: 目标枚举值与兼容别名
     *
     * @return void
     */
    public function testEnumValuesAndAlias(): void {
        $this->assertSame('env',CacheTarget::Env->value);
        $this->assertSame('config',CacheTarget::Config->value);
        $this->assertSame('routes',CacheTarget::Routes->value);
        $this->assertSame('container',CacheTarget::Container->value);
        $this->assertSame('view',CacheTarget::View->value);
        $this->assertSame(CacheTarget::Routes,CacheTarget::tryFromName('route'));
        $this->assertSame(CacheTarget::Routes,CacheTarget::tryFromName('routes'));
        $this->assertNull(CacheTarget::tryFromName('ROUTE'));
        $this->assertNull(CacheTarget::tryFromName('bogus'));
    }

    /**
     * 测试: 命令行目标解析接受枚举与别名
     *
     * @return void
     */
    public function testCommandSupportAcceptsEnumAndAlias(): void {
        $this->assertSame('routes',CacheCommandSupport::normalize(CacheTarget::Routes));
        $this->assertSame('routes',CacheCommandSupport::normalize('route'));
        $this->assertNull(CacheCommandSupport::normalize('all'));
        $this->assertSame('routes',CacheCommandSupport::label(CacheTarget::Routes));
        $this->assertSame('all',CacheCommandSupport::label(null));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Cache target is invalid');
        CacheCommandSupport::normalize('bogus');
    }

    /**
     * 测试: 清理编译缓存接受枚举目标
     *
     * @return void
     */
    public function testClearCompileAcceptsEnumTargets(): void {
        $compile=$this->dir.'/cache/compile';
        mkdir($compile,0755,true);
        $config_file=$compile.'/config.cache.php';
        $route_file=$compile.'/routes.cache.php';
        $container_file=$compile.'/container.cache.php';
        file_put_contents($config_file,'<?php return array();');
        file_put_contents($route_file,'<?php return array();');
        file_put_contents($container_file,'<?php return array();');

        $cache=new Cache($this->config());
        $this->assertTrue($cache->clearCompile(CacheTarget::Routes));
        $this->assertFileDoesNotExist($route_file);
        $this->assertFileExists($config_file);
        $this->assertFileExists($container_file);

        $this->assertTrue($cache->clearCompile(CacheTarget::Container));
        $this->assertFileDoesNotExist($container_file);
        $this->assertFileExists($config_file);
    }

    /**
     * 测试: debug 跳过名单接受枚举目标并保持别名兼容
     *
     * @return void
     */
    public function testSkipOnDebugAcceptsEnumTargets(): void {
        $store=new CompileStore($this->config(array(
            'mode'=>'auto',
            'skip_on_debug'=>array(CacheTarget::Config,'route')
        )));
        $configs=$store->config();
        $this->assertSame('auto',$store->mode());
        // debug 关闭时不跳过
        $this->assertTrue($store->enabled('config'));
        $this->assertTrue($store->enabled('routes'));
        $this->assertTrue($store->enabled('container'));

        $debug_config=new Repository(array(
            'app'=>array('debug'=>true),
            'cache'=>$configs->get('cache')
        ));
        $store=new CompileStore($debug_config);
        $this->assertFalse($store->enabled('config'));
        $this->assertFalse($store->enabled('routes'));
        $this->assertFalse($store->enabled('route'));
        $this->assertTrue($store->enabled('container'));

        $single=new CompileStore(new Repository(array(
            'app'=>array('debug'=>true),
            'cache'=>array(
                'path'=>$this->dir.'/cache',
                'dir_mode'=>0755,
                'compile'=>array(
                    'enabled'=>true,
                    'mode'=>'auto',
                    'config'=>true,
                    'route'=>true,
                    'container'=>true,
                    'view'=>true,
                    'skip_on_debug'=>CacheTarget::Routes
                )
            )
        )));
        $this->assertTrue($single->enabled('config'));
        $this->assertFalse($single->enabled('routes'));
        $this->assertTrue($single->enabled('container'));
    }

}
