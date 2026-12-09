<?php

namespace Tests;

use PHPUnit\Framework\TestCase;

use AdminService\Cache\EnvCache;
use AdminService\Config\Bootstrapper;
use AdminService\Config\Env;
use AdminService\Runtime;

use function AdminService\env;
use function AdminService\env_reset;
use function AdminService\env_snapshot;
use function clearstatcache;
use function file_put_contents;
use function filemtime;
use function fileperms;
use function getenv;
use function is_dir;
use function is_file;
use function putenv;
use function rmdir;
use function str_replace;
use function sys_get_temp_dir;
use function tempnam;
use function touch;
use function uniqid;
use function unlink;

/**
 * 进程级环境快照与 Runtime 路径复位测试
 */
class EnvSnapshotTest extends TestCase {

    /**
     * 测试: env_reset 重新读取环境文件
     *
     * @return void
     */
    public function testEnvResetReloadsSnapshot(): void {
        $file=tempnam(sys_get_temp_dir(),'env_snapshot_');
        $previous=getenv('ADMINSERVICE_TEST_ENV_FILE');
        try {
            file_put_contents($file,"KEY=one\n");
            putenv('ADMINSERVICE_TEST_ENV_FILE='.$file);
            env_reset();
            $this->assertSame('one',env('KEY'));

            file_put_contents($file,"KEY=two\n");
            $this->assertSame('one',env('KEY'),'未复位前应继续使用旧快照');
            env_reset();
            $this->assertSame('two',env('KEY'));
        } finally {
            if($previous===false)
                putenv('ADMINSERVICE_TEST_ENV_FILE');
            else
                putenv('ADMINSERVICE_TEST_ENV_FILE='.$previous);
            env_reset();
            Runtime::reset();
            if(is_file($file))
                unlink($file);
        }
    }

    /**
     * 测试: 测试引导把环境快照隔离到临时目录
     *
     * - 用例与子进程不写项目 runtime 下的 `env.cache.php`
     *
     * @return void
     */
    public function testBootstrapIsolatesEnvCachePath(): void {
        $this->assertTrue(EnvCache::hasPathOverride(),'测试引导应指定环境快照路径');
        $this->assertFalse(test_is_inside_project(EnvCache::path(),dirname(__DIR__)),'环境快照不应落在项目目录内');
    }

    /**
     * 测试: Runtime::reload 重新读取 env 并重算路径
     *
     * @return void
     */
    public function testRuntimeReloadReadsNewEnvPath(): void {
        $file=tempnam(sys_get_temp_dir(),'env_runtime_');
        $previous=getenv('ADMINSERVICE_TEST_ENV_FILE');
        $path_a=str_replace('\\','/',sys_get_temp_dir().'/runtime_a');
        $path_b=str_replace('\\','/',sys_get_temp_dir().'/runtime_b');
        try {
            file_put_contents($file,"RUNTIME_PATH={$path_a}\n");
            putenv('ADMINSERVICE_TEST_ENV_FILE='.$file);
            env_reset();
            Runtime::reset();
            $this->assertSame($path_a,Runtime::path());

            file_put_contents($file,"RUNTIME_PATH={$path_b}\n");
            $this->assertSame($path_a,Runtime::path(),'未 reload 前应继续使用旧缓存');
            $this->assertSame($path_b,Runtime::reload());
        } finally {
            if($previous===false)
                putenv('ADMINSERVICE_TEST_ENV_FILE');
            else
                putenv('ADMINSERVICE_TEST_ENV_FILE='.$previous);
            env_reset();
            Runtime::reset();
            if(is_file($file))
                unlink($file);
        }
    }

    /**
     * 测试: 环境快照命中、锁定语义与损坏回落
     *
     * @return void
     */
    public function testEnvSnapshotIsLockedUntilRebuilt(): void {
        $env_file=tempnam(sys_get_temp_dir(),'env_snapshot_src_');
        $cache_file=sys_get_temp_dir().'/env_snapshot_cache_'.uniqid('',true).'.php';
        $previous_env=getenv('ADMINSERVICE_TEST_ENV_FILE');
        $previous_cache=getenv('ADMINSERVICE_TEST_ENV_CACHE');
        try {
            file_put_contents($env_file,"KEY=one\n");
            putenv('ADMINSERVICE_TEST_ENV_FILE='.$env_file);
            putenv('ADMINSERVICE_TEST_ENV_CACHE='.$cache_file);
            env_reset();
            $this->assertSame('one',env('KEY'));
            $this->assertFalse(env_snapshot()->compiled(),'未构建快照前应实时读取');

            $result=(new Bootstrapper())->buildEnvCache();
            $this->assertSame('built',$result['status']);
            $this->assertTrue($result['env']->compiled());
            $this->assertFileExists($cache_file);

            env_reset();
            $this->assertSame('one',env('KEY'));
            $this->assertTrue(env_snapshot()->compiled(),'构建后应使用快照');

            // 快照是权威值: 来源变化不会自动生效
            file_put_contents($env_file,"KEY=two-longer\n");
            env_reset();
            $this->assertSame('one',env('KEY'),'快照建立后应锁定来源文件');
            $status=EnvCache::status($env_file);
            $this->assertSame('stale',$status['status'],'状态检查应发现来源已变化');

            $result=(new Bootstrapper())->buildEnvCache();
            $this->assertSame('built',$result['status']);
            env_reset();
            $this->assertSame('two-longer',env('KEY'),'重新构建后应使用新值');

            file_put_contents($cache_file,'<?php return array("bad" => true);');
            env_reset();
            $this->assertSame('two-longer',env('KEY'),'损坏快照应回落实时读取');
        } finally {
            if($previous_env===false)
                putenv('ADMINSERVICE_TEST_ENV_FILE');
            else
                putenv('ADMINSERVICE_TEST_ENV_FILE='.$previous_env);
            if($previous_cache===false)
                putenv('ADMINSERVICE_TEST_ENV_CACHE');
            else
                putenv('ADMINSERVICE_TEST_ENV_CACHE='.$previous_cache);
            env_reset();
            Runtime::reset();
            if(is_file($cache_file))
                unlink($cache_file);
            if(is_file($env_file))
                unlink($env_file);
        }
    }

    /**
     * 测试: 快照来源路径不符时重建快照, 本次进程按快照读取
     *
     * - 来源路径变化(例如快照由其它环境写入)视为不可用, 实时解析后覆盖
     * - 覆盖成功后当前进程按快照读取, 与后续进程一致
     *
     * @return void
     */
    public function testForeignSnapshotIsRebuiltAndUsedByCurrentProcess(): void {
        $env_file=tempnam(sys_get_temp_dir(),'env_snapshot_foreign_src_');
        $cache_file=sys_get_temp_dir().'/env_snapshot_cache_'.uniqid('',true).'.php';
        $other_file=tempnam(sys_get_temp_dir(),'env_snapshot_foreign_other_');
        $previous_env=getenv('ADMINSERVICE_TEST_ENV_FILE');
        $previous_cache=getenv('ADMINSERVICE_TEST_ENV_CACHE');
        try {
            file_put_contents($env_file,"KEY=one\n");
            file_put_contents($other_file,"KEY=foreign\n");
            putenv('ADMINSERVICE_TEST_ENV_FILE='.$env_file);
            putenv('ADMINSERVICE_TEST_ENV_CACHE='.$cache_file);
            $this->assertTrue(EnvCache::write($other_file,Env::fromFile($other_file)));
            $this->assertSame('stale',EnvCache::status($env_file)['status'],'来源路径不符应判为不可用');

            env_reset();
            $this->assertSame('one',env('KEY'));
            $this->assertTrue(env_snapshot()->compiled(),'覆盖重建后本次进程应按快照读取');
            $this->assertSame('valid',EnvCache::status($env_file)['status']);
        } finally {
            if($previous_env===false)
                putenv('ADMINSERVICE_TEST_ENV_FILE');
            else
                putenv('ADMINSERVICE_TEST_ENV_FILE='.$previous_env);
            if($previous_cache===false)
                putenv('ADMINSERVICE_TEST_ENV_CACHE');
            else
                putenv('ADMINSERVICE_TEST_ENV_CACHE='.$previous_cache);
            env_reset();
            Runtime::reset();
            if(is_file($cache_file))
                unlink($cache_file);
            if(is_file($env_file))
                unlink($env_file);
            if(is_file($other_file))
                unlink($other_file);
        }
    }

    /**
     * 测试: 同秒同长度的来源文件修改仍使快照状态判为 stale
     *
     * @return void
     */
    public function testSameSizeSameMtimeChangeIsStale(): void {
        $env_file=tempnam(sys_get_temp_dir(),'env_snapshot_src_');
        $cache_file=sys_get_temp_dir().'/env_snapshot_cache_'.uniqid('',true).'.php';
        $previous_env=getenv('ADMINSERVICE_TEST_ENV_FILE');
        $previous_cache=getenv('ADMINSERVICE_TEST_ENV_CACHE');
        try {
            file_put_contents($env_file,"KEY=one\n");
            putenv('ADMINSERVICE_TEST_ENV_FILE='.$env_file);
            putenv('ADMINSERVICE_TEST_ENV_CACHE='.$cache_file);
            env_reset();

            $result=(new Bootstrapper())->buildEnvCache();
            $this->assertSame('built',$result['status']);

            $mtime=filemtime($env_file);
            file_put_contents($env_file,"KEY=two\n");
            touch($env_file,$mtime);
            clearstatcache(true,$env_file);

            $status=EnvCache::status($env_file);
            $this->assertSame('stale',$status['status'],'同秒同长度修改应判为已变化');
        } finally {
            if($previous_env===false)
                putenv('ADMINSERVICE_TEST_ENV_FILE');
            else
                putenv('ADMINSERVICE_TEST_ENV_FILE='.$previous_env);
            if($previous_cache===false)
                putenv('ADMINSERVICE_TEST_ENV_CACHE');
            else
                putenv('ADMINSERVICE_TEST_ENV_CACHE='.$previous_cache);
            env_reset();
            Runtime::reset();
            if(is_file($cache_file))
                unlink($cache_file);
            if(is_file($env_file))
                unlink($env_file);
        }
    }

    /**
     * 测试: 自定义环境文件未指定快照路径时完全绕过快照
     *
     * @return void
     */
    public function testCustomEnvFileWithoutCachePathBypassesSnapshot(): void {
        $env_file=tempnam(sys_get_temp_dir(),'env_snapshot_live_');
        $previous_env=getenv('ADMINSERVICE_TEST_ENV_FILE');
        $previous_cache=getenv('ADMINSERVICE_TEST_ENV_CACHE');
        try {
            file_put_contents($env_file,"KEY=live\n");
            putenv('ADMINSERVICE_TEST_ENV_FILE='.$env_file);
            putenv('ADMINSERVICE_TEST_ENV_CACHE');
            env_reset();

            $result=(new Bootstrapper())->buildEnvCache();
            $this->assertSame('skipped',$result['status']);
            $this->assertFalse(env_snapshot()->compiled());
            $this->assertSame('live',env('KEY'));
        } finally {
            if($previous_env===false)
                putenv('ADMINSERVICE_TEST_ENV_FILE');
            else
                putenv('ADMINSERVICE_TEST_ENV_FILE='.$previous_env);
            if($previous_cache===false)
                putenv('ADMINSERVICE_TEST_ENV_CACHE');
            else
                putenv('ADMINSERVICE_TEST_ENV_CACHE='.$previous_cache);
            env_reset();
            Runtime::reset();
            if(is_file($env_file))
                unlink($env_file);
        }
    }

    /**
     * 测试: 没有 `.env` 时构建会清理旧快照
     *
     * @return void
     */
    public function testBuildEnvCacheClearsSnapshotWhenEnvFileMissing(): void {
        $env_file=tempnam(sys_get_temp_dir(),'env_snapshot_missing_');
        $cache_file=sys_get_temp_dir().'/env_snapshot_cache_'.uniqid('',true).'.php';
        $previous_env=getenv('ADMINSERVICE_TEST_ENV_FILE');
        $previous_cache=getenv('ADMINSERVICE_TEST_ENV_CACHE');
        try {
            file_put_contents($env_file,"KEY=one\n");
            putenv('ADMINSERVICE_TEST_ENV_FILE='.$env_file);
            putenv('ADMINSERVICE_TEST_ENV_CACHE='.$cache_file);
            env_reset();
            $this->assertSame('built',(new Bootstrapper())->buildEnvCache()['status']);
            $this->assertFileExists($cache_file);

            unlink($env_file);
            env_reset();
            $result=(new Bootstrapper())->buildEnvCache();
            $this->assertSame('skipped',$result['status']);
            $this->assertFileDoesNotExist($cache_file);
            env_reset();
            $this->assertFalse(env_snapshot()->compiled());
            $this->assertNull(env('KEY'));
        } finally {
            if($previous_env===false)
                putenv('ADMINSERVICE_TEST_ENV_FILE');
            else
                putenv('ADMINSERVICE_TEST_ENV_FILE='.$previous_env);
            if($previous_cache===false)
                putenv('ADMINSERVICE_TEST_ENV_CACHE');
            else
                putenv('ADMINSERVICE_TEST_ENV_CACHE='.$previous_cache);
            env_reset();
            Runtime::reset();
            if(is_file($cache_file))
                unlink($cache_file);
            if(is_file($env_file))
                unlink($env_file);
        }
    }

    /**
     * 测试: 进程级开关关闭环境快照
     *
     * @return void
     */
    public function testSwitchDisablesSnapshot(): void {
        $env_file=tempnam(sys_get_temp_dir(),'env_snapshot_switch_');
        $cache_file=sys_get_temp_dir().'/env_snapshot_cache_'.uniqid('',true).'.php';
        $previous_env=getenv('ADMINSERVICE_TEST_ENV_FILE');
        $previous_cache=getenv('ADMINSERVICE_TEST_ENV_CACHE');
        $previous_switch=getenv('ADMINSERVICE_ENV_SNAPSHOT');
        try {
            file_put_contents($env_file,"KEY=one\n");
            putenv('ADMINSERVICE_TEST_ENV_FILE='.$env_file);
            putenv('ADMINSERVICE_TEST_ENV_CACHE='.$cache_file);
            env_reset();
            $this->assertSame('built',(new Bootstrapper())->buildEnvCache()['status']);
            $this->assertFileExists($cache_file);

            putenv('ADMINSERVICE_ENV_SNAPSHOT=0');
            env_reset();
            $this->assertFalse(env_snapshot()->compiled(),'开关关闭时不读取快照');
            $this->assertSame('one',env('KEY'));
            $this->assertSame('skipped',(new Bootstrapper())->buildEnvCache()['status'],'开关关闭时不构建快照');
        } finally {
            if($previous_env===false)
                putenv('ADMINSERVICE_TEST_ENV_FILE');
            else
                putenv('ADMINSERVICE_TEST_ENV_FILE='.$previous_env);
            if($previous_cache===false)
                putenv('ADMINSERVICE_TEST_ENV_CACHE');
            else
                putenv('ADMINSERVICE_TEST_ENV_CACHE='.$previous_cache);
            if($previous_switch===false)
                putenv('ADMINSERVICE_ENV_SNAPSHOT');
            else
                putenv('ADMINSERVICE_ENV_SNAPSHOT='.$previous_switch);
            env_reset();
            Runtime::reset();
            if(is_file($cache_file))
                unlink($cache_file);
            if(is_file($env_file))
                unlink($env_file);
        }
    }

    /**
     * 测试: 环境快照目录与文件权限
     *
     * @return void
     */
    public function testEnvCachePermissions(): void {
        if(DIRECTORY_SEPARATOR==='\\')
            $this->markTestSkipped('Windows 不保留 Unix 权限');
        $env_file=tempnam(sys_get_temp_dir(),'env_snapshot_perm_src_');
        $dir=sys_get_temp_dir().'/env_snapshot_perm_'.uniqid('',true);
        $cache_file=$dir.'/env.cache.php';
        $previous_env=getenv('ADMINSERVICE_TEST_ENV_FILE');
        $previous_cache=getenv('ADMINSERVICE_TEST_ENV_CACHE');
        try {
            file_put_contents($env_file,"KEY=one\n");
            putenv('ADMINSERVICE_TEST_ENV_FILE='.$env_file);
            putenv('ADMINSERVICE_TEST_ENV_CACHE='.$cache_file);
            env_reset();
            $this->assertSame('built',(new Bootstrapper())->buildEnvCache()['status']);
            clearstatcache(true,$cache_file);
            clearstatcache(true,$dir);
            $this->assertSame(0600,fileperms($cache_file)&0777);
            $this->assertSame(0700,fileperms($dir)&0777);
        } finally {
            if($previous_env===false)
                putenv('ADMINSERVICE_TEST_ENV_FILE');
            else
                putenv('ADMINSERVICE_TEST_ENV_FILE='.$previous_env);
            if($previous_cache===false)
                putenv('ADMINSERVICE_TEST_ENV_CACHE');
            else
                putenv('ADMINSERVICE_TEST_ENV_CACHE='.$previous_cache);
            env_reset();
            Runtime::reset();
            if(is_file($cache_file))
                unlink($cache_file);
            if(is_dir($dir))
                rmdir($dir);
            if(is_file($env_file))
                unlink($env_file);
        }
    }

    /**
     * 测试: 环境快照权限可通过环境变量覆盖
     *
     * @return void
     */
    public function testEnvCachePermissionOverrides(): void {
        if(DIRECTORY_SEPARATOR==='\\')
            $this->markTestSkipped('Windows 不保留 Unix 权限');
        $env_file=tempnam(sys_get_temp_dir(),'env_snapshot_mode_src_');
        $dir=sys_get_temp_dir().'/env_snapshot_mode_'.uniqid('',true);
        $cache_file=$dir.'/env.cache.php';
        $previous_env=getenv('ADMINSERVICE_TEST_ENV_FILE');
        $previous_cache=getenv('ADMINSERVICE_TEST_ENV_CACHE');
        $previous_mode=getenv('ADMINSERVICE_ENV_CACHE_MODE');
        $previous_dir_mode=getenv('ADMINSERVICE_ENV_CACHE_DIR_MODE');
        try {
            file_put_contents($env_file,"KEY=one\n");
            putenv('ADMINSERVICE_TEST_ENV_FILE='.$env_file);
            putenv('ADMINSERVICE_TEST_ENV_CACHE='.$cache_file);
            putenv('ADMINSERVICE_ENV_CACHE_MODE=0640');
            putenv('ADMINSERVICE_ENV_CACHE_DIR_MODE=0750');
            env_reset();
            $this->assertSame('built',(new Bootstrapper())->buildEnvCache()['status']);
            clearstatcache(true,$cache_file);
            clearstatcache(true,$dir);
            $this->assertSame(0640,fileperms($cache_file)&0777);
            $this->assertSame(0750,fileperms($dir)&0777);
        } finally {
            if($previous_env===false)
                putenv('ADMINSERVICE_TEST_ENV_FILE');
            else
                putenv('ADMINSERVICE_TEST_ENV_FILE='.$previous_env);
            if($previous_cache===false)
                putenv('ADMINSERVICE_TEST_ENV_CACHE');
            else
                putenv('ADMINSERVICE_TEST_ENV_CACHE='.$previous_cache);
            if($previous_mode===false)
                putenv('ADMINSERVICE_ENV_CACHE_MODE');
            else
                putenv('ADMINSERVICE_ENV_CACHE_MODE='.$previous_mode);
            if($previous_dir_mode===false)
                putenv('ADMINSERVICE_ENV_CACHE_DIR_MODE');
            else
                putenv('ADMINSERVICE_ENV_CACHE_DIR_MODE='.$previous_dir_mode);
            env_reset();
            Runtime::reset();
            if(is_file($cache_file))
                unlink($cache_file);
            if(is_dir($dir))
                rmdir($dir);
            if(is_file($env_file))
                unlink($env_file);
        }
    }

    /**
     * 测试: Runtime::reset 清除路径缓存
     *
     * @return void
     */
    public function testRuntimeResetClearsCachedPath(): void {
        $default=Runtime::path();
        Runtime::setPath('/tmp/adminservice-runtime-test');
        $this->assertSame('/tmp/adminservice-runtime-test',Runtime::path());

        Runtime::reset();
        $this->assertSame($default,Runtime::path());
    }

}
