<?php

namespace Tests;

use PHPUnit\Framework\TestCase;

use AdminService\Cache\CompileStore;
use AdminService\Config\Bootstrapper;
use AdminService\Config\Env;
use AdminService\Config\Repository;
use AdminService\Console\Command\CacheBuildCommand;
use AdminService\ContainerMetadata;
use AdminService\ReflectionCache;
use AdminService\Console\Command\CacheClearCommand;
use AdminService\Console\Command\CacheStatusCommand;
use AdminService\Console\Input;
use AdminService\Console\Output;
use AdminService\Router\RouterFactory;
use AdminService\Runtime;
use AdminService\View\Cache\FileCache;
use AdminService\View\Compiler\PhpCompiler;
use AdminService\View\Source\FileSource;
use Tests\Fixtures\FirstMiddleware;
use Tests\Fixtures\ModelBindingWarmController;
use Tests\Fixtures\RouteCacheController;

use function AdminService\env_reset;
use function array_column;
use function basename;
use function clearstatcache;
use function copy;
use function file_get_contents;
use function file_put_contents;
use function filemtime;
use function getenv;
use function is_dir;
use function is_file;
use function is_link;
use function mkdir;
use function putenv;
use function realpath;
use function rmdir;
use function scandir;
use function sha1;
use function sha1_file;
use function str_ends_with;
use function symlink;
use function sys_get_temp_dir;
use function time;
use function touch;
use function uniqid;
use function unlink;
use function var_export;

/**
 * 编译缓存命令测试
 */
class CacheCommandTest extends TestCase {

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
     * 用例前的环境快照路径覆盖
     * @var string|false
     */
    private string|false $old_env_cache=false;

    /**
     * 测试配置
     * @var Repository
     */
    private Repository $config;

    /**
     * 路由文件
     * @var string
     */
    private string $route_file;

    /**
     * 初始化隔离目录
     *
     * @return void
     */
    protected function setUp(): void {
        $this->dir=sys_get_temp_dir().'/adminservice_console_'.uniqid('',true);
        mkdir($this->dir,0755,true);
        $this->route_file=$this->dir.'/routes.php';
        file_put_contents($this->route_file,"<?php\n\nreturn function(\\AdminService\\Router\\Router \$router): void {\n"
            ."    \$router->get('/cli',array(\\Tests\\Fixtures\\RouteCacheController::class,'index'));\n};\n");
        $this->old_runtime=Runtime::path();
        Runtime::setPath($this->dir.'/runtime');
        // 清理命令的用例不能删掉本地真实的环境快照
        $this->old_env_cache=getenv('ADMINSERVICE_TEST_ENV_CACHE');
        putenv('ADMINSERVICE_TEST_ENV_CACHE='.$this->dir.'/env.cache.php');
        $this->config=$this->makeConfig();
    }

    /**
     * 清理临时目录
     *
     * @return void
     */
    protected function tearDown(): void {
        if($this->old_env_cache===false)
            putenv('ADMINSERVICE_TEST_ENV_CACHE');
        else
            putenv('ADMINSERVICE_TEST_ENV_CACHE='.$this->old_env_cache);
        Runtime::setPath($this->old_runtime);
        $this->removePath($this->dir);
    }

    /**
     * 构造配置
     *
     * @return Repository
     */
    private function makeConfig(): Repository {
        return new Repository(array(
            'app'=>array(
                'debug'=>false,
                'timezone'=>'Asia/Shanghai',
                'path'=>dirname(__DIR__).'/AdminService/app',
                'classes'=>array(RouteCacheController::class),
                'alias'=>array(),
                'param_cast'=>true
            ),
            'cache'=>array(
                'path'=>$this->dir.'/cache',
                'compile'=>array(
                    'enabled'=>true,
                    'mode'=>'always',
                    'config'=>true,
                    'route'=>true,
                    'container'=>true
                )
            ),
            'route'=>array(
                'files'=>array($this->route_file),
                'attributes'=>array('scan'=>false,'classes'=>array())
            ),
            'middlewares'=>array('controller'=>array(),'request'=>array()),
            'view'=>array('allowed_paths'=>array()),
            'console'=>array(
                'default_command'=>'list',
                'commands'=>array(),
                'shortcuts'=>array()
            )
        ));
    }

    /**
     * 写入临时配置目录的路由配置
     *
     * @param string $config_dir 配置目录
     * @param string $route_file 路由文件
     * @return void
     */
    private function writeRouteConfig(string $config_dir,string $route_file): void {
        file_put_contents(
            $config_dir.'/route.php',
            "<?php\n\nreturn ".var_export(array(
                'files'=>array($route_file),
                'attributes'=>array('scan'=>false,'classes'=>array())
            ),true).";\n"
        );
    }

    /**
     * 测试: 全部强制构建使用重建后的配置
     *
     * @return void
     */
    public function testForceAllBuildUsesRebuiltConfig(): void {
        $config_dir=$this->dir.'/config';
        mkdir($config_dir,0755,true);
        foreach(scandir(dirname(__DIR__).'/AdminService/config') as $file)
            if(str_ends_with($file,'.php'))
                copy(dirname(__DIR__).'/AdminService/config/'.$file,$config_dir.'/'.$file);

        $old=$this->dir.'/old-routes.php';
        $new=$this->dir.'/new-routes.php';
        $body=function(string $name): string {
            return "<?php\n\nreturn function(\\AdminService\\Router\\Router \$router): void {\n"
                ."    \$router->get('/".$name."',array(\\Tests\\Fixtures\\RouteCacheController::class,'index'));\n};\n";
        };
        file_put_contents($old,$body('old'));
        file_put_contents($new,$body('new'));
        $this->writeRouteConfig($config_dir,$old);

        $env=new Env();
        $bootstrapper=new Bootstrapper($config_dir);
        $config=$bootstrapper->loadConfig($env);
        $command=new CacheBuildCommand($bootstrapper,$config);
        $output=Output::buffer();
        $this->assertSame(0,$command->execute(new Input(array('all','--force')),$output));

        $this->writeRouteConfig($config_dir,$new);
        $this->assertSame(0,$command->execute(new Input(array('all','--force')),$output));

        $current=$bootstrapper->loadConfig($env);
        $inspect=(new CompileStore($current))->inspect('routes');
        $paths=array_column($inspect['payload']['routes']??array(),'path');
        $this->assertContains('/new',$paths);
        $this->assertNotContains('/old',$paths);
    }

    /**
     * 测试清理编译缓存不影响 kv
     *
     * @return void
     */
    public function testClearCompileKeepsKv(): void {
        $compile=$this->dir.'/cache/compile';
        $kv=$this->dir.'/cache/kv/default';
        mkdir($compile,0755,true);
        mkdir($kv,0755,true);
        file_put_contents($compile.'/config.cache.php','<?php return array();');
        file_put_contents($compile.'/routes.cache.php','<?php return array();');
        file_put_contents($kv.'/business.data.json','business');
        $command=new CacheClearCommand($this->config);
        $output=Output::buffer();
        $this->assertSame(0,$command->execute(new Input(array('routes')),$output));
        $this->assertFileDoesNotExist($compile.'/routes.cache.php');
        $this->assertFileExists($compile.'/config.cache.php');
        $this->assertFileExists($kv.'/business.data.json');

        $output=Output::buffer();
        $this->assertSame(0,$command->execute(new Input(array()),$output));
        $this->assertFileDoesNotExist($compile.'/config.cache.php');
        $this->assertFileExists($kv.'/business.data.json');
    }

    /**
     * 测试缓存构造失败时返回失败码
     *
     * @return void
     */
    public function testClearReportsInvalidPool(): void {
        $config=new Repository(array(
            'cache'=>array(
                'path'=>$this->dir.'/cache',
                'default_pool'=>'bad pool'
            )
        ));
        $command=new CacheClearCommand($config);
        $output=Output::buffer();
        $this->assertSame(1,$command->execute(new Input(array('routes')),$output));
        $this->assertStringContainsString('缓存清理失败',$output->stderr());
    }

    /**
     * 测试环境快照的构建、状态与清理
     *
     * @return void
     */
    public function testEnvTargetBuildStatusAndClear(): void {
        $previous_env=getenv('ADMINSERVICE_TEST_ENV_FILE');
        $previous_cache=getenv('ADMINSERVICE_TEST_ENV_CACHE');
        $env_file=$this->dir.'/env-src';
        $cache_file=$this->dir.'/env.cache.php';
        file_put_contents($env_file,"APP_DEBUG=false\n");
        putenv('ADMINSERVICE_TEST_ENV_FILE='.$env_file);
        putenv('ADMINSERVICE_TEST_ENV_CACHE='.$cache_file);
        env_reset();
        try {
            $build=new CacheBuildCommand(new Bootstrapper(),$this->config);
            $output=Output::buffer();
            $this->assertSame(0,$build->execute(new Input(array('env')),$output));
            $this->assertFileExists($cache_file);
            $this->assertStringContainsString('包含敏感值',$output->stdout());

            $status=new CacheStatusCommand($this->config);
            $output=Output::buffer();
            $this->assertSame(0,$status->execute(new Input(array('env')),$output));
            $this->assertStringContainsString('valid',$output->stdout());

            $clear=new CacheClearCommand($this->config);
            $output=Output::buffer();
            $this->assertSame(0,$clear->execute(new Input(array('env')),$output));
            $this->assertFileDoesNotExist($cache_file);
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
        }
    }

    /**
     * 测试状态 missing / corrupted / valid / stale
     *
     * @return void
     */
    public function testCacheStatusStates(): void {
        $command=new CacheStatusCommand($this->config);
        $output=Output::buffer();
        $this->assertSame(0,$command->execute(new Input(array('routes')),$output));
        $this->assertStringContainsString('missing',$output->stdout());

        $compile=$this->dir.'/cache/compile';
        mkdir($compile,0755,true);
        file_put_contents($compile.'/routes.cache.php','<?php return array("bad" => true);');
        $output=Output::buffer();
        $this->assertSame(0,$command->execute(new Input(array('routes')),$output));
        $this->assertStringContainsString('corrupted',$output->stdout());

        file_put_contents($compile.'/routes.cache.php','<?php return array("fingerprint"=>"x","payload"=>array("version"=>1,"routes"=>array(),"sources"=>array()));');
        $store=new CompileStore($this->config);
        (new RouterFactory($store))->get($this->config);
        $output=Output::buffer();
        $this->assertSame(0,$command->execute(new Input(array('routes')),$output));
        $this->assertStringContainsString('valid',$output->stdout());

        file_put_contents($this->route_file,file_get_contents($this->route_file)."\n// changed");
        touch($this->route_file,time()+3);
        $output=Output::buffer();
        $this->assertSame(0,$command->execute(new Input(array('routes')),$output));
        $this->assertStringContainsString('stale',$output->stdout());
    }

    /**
     * 测试只构建容器时不隐式生成路由缓存
     *
     * @return void
     */
    public function testContainerBuildDoesNotCreateRouteCache(): void {
        $command=new CacheBuildCommand(new Bootstrapper(),$this->config);
        $output=Output::buffer();
        $this->assertSame(0,$command->execute(new Input(array('container','--force')),$output));
        $this->assertFileDoesNotExist($this->dir.'/cache/compile/routes.cache.php');
        $this->assertFileExists($this->dir.'/cache/compile/container.cache.php');
    }

    /**
     * 测试容器预热覆盖条目写法与控制器属性中间件
     *
     * @return void
     */
    public function testContainerBuildWarmsConfiguredAndAttributeMiddlewares(): void {
        $this->config->put('middlewares.request',array(
            array('middleware'=>FirstMiddleware::class,'priority'=>10)
        ));
        $command=new CacheBuildCommand(new Bootstrapper(),$this->config);
        $output=Output::buffer();
        $this->assertSame(0,$command->execute(new Input(array('container','--force')),$output));
        $cache=(string)file_get_contents($this->dir.'/cache/compile/container.cache.php');
        // 缓存文件由 var_export 写出, 类名中的反斜杠会被转义
        $this->assertStringContainsString('FirstMiddleware',$cache,'条目写法的中间件应被预热');
        $this->assertStringContainsString('RouteCacheMiddleware',$cache,'控制器属性中间件应被预热');
    }

    /**
     * 测试容器状态能识别类源文件变化
     *
     * @return void
     */
    public function testContainerStatusDetectsClassSourceChanges(): void {
        $command=new CacheBuildCommand(new Bootstrapper(),$this->config);
        $output=Output::buffer();
        $this->assertSame(0,$command->execute(new Input(array('container','--force')),$output));

        $file=(new \ReflectionClass(RouteCacheController::class))->getFileName();
        $this->assertIsString($file);
        $original=file_get_contents($file);
        $this->assertIsString($original);
        try {
            file_put_contents($file,$original."\n// status probe\n");
            $status=new CacheStatusCommand($this->config);
            $output=Output::buffer();
            $this->assertSame(0,$status->execute(new Input(array('container')),$output));
            $this->assertStringContainsString('stale',$output->stdout());
        } finally {
            file_put_contents($file,$original);
        }
    }

    /**
     * 回归: 缓存含已移除类的条目时, 重建应整份刷新而不是保留旧指纹
     *
     * - 预热只覆盖当前可达的类, 已删除类的条目会一直保留, 使缓存永久过期
     *
     * @return void
     */
    public function testContainerBuildDropsEntriesForRemovedClasses(): void {
        $command=new CacheBuildCommand(new Bootstrapper(),$this->config);
        $this->assertSame(0,$command->execute(new Input(array('container','--force')),Output::buffer()));

        // 伪造一条指向已移除类的旧条目
        $removed='Tests\\CacheTemp\\Removed'.uniqid();
        $source=$this->dir.'/'.basename(str_replace('\\','/',$removed)).'.php';
        file_put_contents($source,"<?php\n");
        $cache_file=$this->dir.'/cache/compile/container.cache.php';
        $cached=include $cache_file;
        $cached['payload']['classes'][$removed]=array(
            'files'=>array($source=>sha1_file($source)),
            'properties'=>array(),
            'setters'=>array(),
            'methods'=>array(),
            'params'=>array()
        );
        file_put_contents($cache_file,"<?php\n\nreturn ".var_export($cached,true).";\n");
        file_put_contents($source,"<?php\n// changed\n");
        clearstatcache(true,$source);

        $output=Output::buffer();
        $this->assertSame(0,$command->execute(new Input(array('container')),$output));
        $this->assertStringContainsString('已构建',$output->stdout());
        $this->assertStringNotContainsString($removed,(string)file_get_contents($cache_file));
        $this->assertSame('valid',(new ContainerMetadata(new ReflectionCache(),$this->config))->inspect()['status']);
    }

    /**
     * 回归: 零探测模式下源文件变化后, 重建仍应刷新条目指纹
     *
     * @return void
     */
    public function testContainerBuildRefreshesFingerprintsInZeroProbeMode(): void {
        $short='ContainerBuildStale'.uniqid();
        $class='Tests\\CacheTemp\\'.$short;
        $source=$this->dir.'/'.$short.'.php';
        $body=function(string $property) use ($short): string {
            return "<?php\nnamespace Tests\\CacheTemp;\n\nuse base\\Attribute\\AutowireProperty;\n\nclass {$short} {\n    #[AutowireProperty(\\stdClass::class)]\n    public mixed \${$property}=null;\n}\n";
        };
        file_put_contents($source,$body('dependency'));
        require $source;

        $this->config->put('app.classes',array(RouteCacheController::class,$class));
        $this->config->put('app.debug',false);
        $this->config->put('cache.compile.mode','auto');

        $command=new CacheBuildCommand(new Bootstrapper(),$this->config);
        $this->assertSame(0,$command->execute(new Input(array('container','--force')),Output::buffer()));

        file_put_contents($source,$body('dependencz'));
        clearstatcache(true,$source);

        $output=Output::buffer();
        $this->assertSame(0,$command->execute(new Input(array('container')),$output));
        $this->assertStringContainsString('已构建',$output->stdout());
        $this->assertSame('valid',(new ContainerMetadata(new ReflectionCache(),$this->config))->inspect()['status']);
    }

    /**
     * 测试视图缓存的构建、状态与清理
     *
     * @return void
     */
    public function testViewCacheBuildStatusAndClear(): void {
        $build=new CacheBuildCommand(new Bootstrapper(),$this->config);
        $output=Output::buffer();
        $this->assertSame(0,$build->execute(new Input(array('view')),$output));
        $this->assertStringContainsString('已构建',$output->stdout());

        $status=new CacheStatusCommand($this->config);
        $output=Output::buffer();
        $this->assertSame(0,$status->execute(new Input(array('view')),$output));
        $this->assertStringContainsString('有效(valid)',$output->stdout());

        $clear=new CacheClearCommand($this->config);
        $output=Output::buffer();
        $this->assertSame(0,$clear->execute(new Input(array('view')),$output));
        $this->assertFileDoesNotExist($this->dir.'/cache/compile/view');
    }

    /**
     * 测试强制构建遇到符号链接视图缓存目录时清理失败并终止
     *
     * @return void
     */
    public function testViewBuildFailsWhenForceClearHitsSymlink(): void {
        $view_dir=$this->dir.'/cache/compile/view';
        $target=$this->dir.'/view-target';
        mkdir($target,0755,true);
        if(!is_dir(dirname($view_dir)))
            mkdir(dirname($view_dir),0755,true);
        if(!@symlink($target,$view_dir))
            $this->markTestSkipped('当前系统无法创建目录符号链接');
        $this->assertTrue(is_link($view_dir));
        $command=new CacheBuildCommand(new Bootstrapper(),$this->config);
        $output=Output::buffer();
        $this->assertSame(CacheBuildCommand::FAILURE,$command->execute(new Input(array('view','--force')),$output));
        $this->assertStringContainsString('模板缓存清理失败',$output->stdout());
    }

    /**
     * 测试视图构建覆盖全部允许根目录
     *
     * @return void
     */
    public function testViewBuildCoversAllAllowedRoots(): void {
        $app=$this->dir.'/work/view/app';
        $themes=$this->dir.'/themes';
        mkdir($app.'/view/nested',0755,true);
        mkdir($app.'/static',0755,true);
        mkdir($themes,0755,true);
        $templates=array(
            $app.'/view/page.html',
            $app.'/view/nested/Upper.html',
            $themes.'/theme.html'
        );
        foreach($templates as $template)
            file_put_contents($template,'{{$name}}');
        $asset=$app.'/static/page.html';
        file_put_contents($asset,'{{ unsupported | syntax }}');
        $this->config->put('app.path',$app);
        $this->config->put('view.allowed_paths',array($themes));

        $command=new CacheBuildCommand(new Bootstrapper(),$this->config);
        $output=Output::buffer();
        $this->assertSame(0,$command->execute(new Input(array('view','--force')),$output));
        $this->assertStringContainsString('3 个模板',$output->stdout());
        foreach($templates as $template) {
            $real=(string)realpath($template);
            $this->assertFileExists($this->dir.'/cache/compile/view/'.sha1($real).'.php');
        }
        $this->assertFileDoesNotExist($this->dir.'/cache/compile/view/'.sha1((string)realpath($asset)).'.php');
    }

    /**
     * 测试视图构建清理源文件已删除的产物
     *
     * @return void
     */
    public function testViewBuildPrunesMissingTemplates(): void {
        $app=$this->dir.'/app';
        mkdir($app.'/view',0755,true);
        $template=$app.'/view/page.html';
        file_put_contents($template,'{{$name}}');
        $this->config->put('app.path',$app);
        $cache_file=$this->dir.'/cache/compile/view/'.sha1((string)realpath($template)).'.php';

        $build=new CacheBuildCommand(new Bootstrapper(),$this->config);
        $output=Output::buffer();
        $this->assertSame(0,$build->execute(new Input(array('view')),$output));
        $this->assertFileExists($cache_file);

        unlink($template);
        $output=Output::buffer();
        $this->assertSame(0,$build->execute(new Input(array('view')),$output));
        $this->assertStringContainsString('清理 1 个过期产物',$output->stdout());
        $this->assertFileDoesNotExist($cache_file);
    }

    /**
     * 测试视图缓存状态能识别源文件变化
     *
     * @return void
     */
    public function testViewStatusDetectsStaleCache(): void {
        $template=$this->dir.'/view-template.html';
        file_put_contents($template,'{{$name}}');
        $cache=new FileCache($this->config);
        $this->assertTrue($cache->build(new FileSource($template),new PhpCompiler()));

        $status=new CacheStatusCommand($this->config);
        $output=Output::buffer();
        $this->assertSame(0,$status->execute(new Input(array('view')),$output));
        $this->assertStringContainsString('有效(valid)',$output->stdout());

        file_put_contents($template,'{{$name}}!!');
        $output=Output::buffer();
        $this->assertSame(0,$status->execute(new Input(array('view')),$output));
        $this->assertStringContainsString('过期(stale)',$output->stdout());
    }

    /**
     * 测试视图缓存状态能识别源模板已删除
     *
     * @return void
     */
    public function testViewStatusDetectsOrphanedCache(): void {
        $template=$this->dir.'/view-orphan.html';
        file_put_contents($template,'{{$name}}');
        $cache=new FileCache($this->config);
        $this->assertTrue($cache->build(new FileSource($template),new PhpCompiler()));
        unlink($template);

        $status=new CacheStatusCommand($this->config);
        $output=Output::buffer();
        $this->assertSame(0,$status->execute(new Input(array('view')),$output));
        $this->assertStringContainsString('源文件缺失(orphaned)',$output->stdout());
    }

    /**
     * 测试视图缓存结构损坏可被识别
     *
     * @return void
     */
    public function testViewStatusDetectsCorruptedCache(): void {
        $dir=$this->dir.'/cache/compile/view';
        if(!is_dir($dir))
            mkdir($dir,0755,true);
        file_put_contents($dir.'/broken.php','<?php return array("version"=>"old");');
        $status=new CacheStatusCommand($this->config);
        $output=Output::buffer();
        $this->assertSame(0,$status->execute(new Input(array('view')),$output));
        $this->assertStringContainsString('损坏(corrupted)',$output->stdout());
    }

    /**
     * 测试非法缓存目标返回 2
     *
     * @return void
     */
    public function testCacheCommandsRejectInvalidTarget(): void {
        $commands=array(
            new CacheStatusCommand($this->config),
            new CacheClearCommand($this->config),
            new CacheBuildCommand(new Bootstrapper(),$this->config)
        );
        foreach($commands as $command) {
            $output=Output::buffer();
            $this->assertSame(2,$command->execute(new Input(array('bogus')),$output));
            $this->assertStringContainsString('Cache target is invalid',$output->stderr());

            $output=Output::buffer();
            $this->assertSame(2,$command->execute(new Input(array('--target=')),$output));
            $this->assertStringContainsString('Cache target requires a value',$output->stderr());
        }
    }

    /**
     * 测试路由与容器预热
     *
     * @return void
     */
    public function testCacheBuildRoutesAndContainer(): void {
        $command=new CacheBuildCommand(new Bootstrapper(),$this->config);
        $output=Output::buffer();
        $this->assertSame(0,$command->execute(new Input(array('routes','--force')),$output));
        $this->assertFileExists($this->dir.'/cache/compile/routes.cache.php');

        $output=Output::buffer();
        $this->assertSame(0,$command->execute(new Input(array('container','--force')),$output));
        $this->assertFileExists($this->dir.'/cache/compile/container.cache.php');
        $this->assertStringContainsString('container',$output->stdout());
    }

    /**
     * 测试容器预热校验处理器返回的响应模型 DTO
     *
     * @return void
     */
    public function testContainerWarmRejectsInvalidResponseDtoReturnType(): void {
        file_put_contents($this->route_file,"<?php\n\nreturn function(\\AdminService\\Router\\Router \$router): void {\n"
            ."    \$router->get('/warm',array(\\".ModelBindingWarmController::class."::class,'invalid'));\n"
            ."};\n");
        $command=new CacheBuildCommand(new Bootstrapper(),$this->config);
        $output=Output::buffer();
        $this->assertSame(1,$command->execute(new Input(array('container','--force')),$output));
        $this->assertStringContainsString('容器预热失败',$output->stdout());
    }

    /**
     * 测试 --force 在 debug + skip_on_debug 下仍能生成路由缓存
     *
     * @return void
     */
    public function testCacheBuildForceBypassesDebugSkip(): void {
        $configs=$this->config->all();
        $configs['app']['debug']=true;
        $configs['cache']['compile']['mode']='auto';
        $configs['cache']['compile']['skip_on_debug']=array('config','routes','container');
        $config=new Repository($configs);
        $command=new CacheBuildCommand(new Bootstrapper(),$config);
        $output=Output::buffer();
        $this->assertSame(0,$command->execute(new Input(array('routes','--force')),$output));
        $this->assertFileExists($this->dir.'/cache/compile/routes.cache.php');
        $this->assertStringContainsString('[已构建(BUILT)] routes',$output->stdout());
    }

    /**
     * 测试不可导出的路由处理器输出 SKIP
     *
     * @return void
     */
    public function testCacheBuildSkipsNonExportableRoutes(): void {
        file_put_contents($this->route_file,"<?php\n\nreturn function(\\AdminService\\Router\\Router \$router): void {\n"
            ."    \$router->get('/closure',function(): string { return 'x'; });\n};\n");
        $command=new CacheBuildCommand(new Bootstrapper(),$this->config);
        $output=Output::buffer();
        $this->assertSame(0,$command->execute(new Input(array('routes','--force')),$output));
        $this->assertStringContainsString('SKIP',$output->stdout());
    }

    /**
     * 测试存在 .env 时配置快照被跳过并清理
     *
     * @return void
     */
    public function testConfigBuildSkipsWhenEnvExists(): void {
        $compile=Runtime::path().'/cache/compile';
        mkdir($compile,0755,true);
        file_put_contents($compile.'/config.cache.php','<?php return array("old"=>true);');
        $env=new Env('APP_DEBUG=false', $this->dir.'/.env');
        $bootstrapper=new Bootstrapper();
        $result=$bootstrapper->buildConfigCache($env,true);
        $this->assertSame('skipped',$result['status']);
        $this->assertFileDoesNotExist($compile.'/config.cache.php');
    }

    /**
     * 测试无 .env 时生成配置快照
     *
     * @return void
     */
    public function testConfigBuildCreatesSnapshotWithoutEnv(): void {
        $env=new Env("APP_DEBUG=false\nCACHE_COMPILE_MODE=always");
        $bootstrapper=new Bootstrapper();
        $result=$bootstrapper->buildConfigCache($env,true);
        $this->assertSame('built',$result['status'],$result['reason']??'');
        $this->assertFileExists(Runtime::path().'/cache/compile/config.cache.php');
    }

    /**
     * 测试引导可跳过配置缓存写入
     *
     * @return void
     */
    public function testLoadConfigCanSkipConfigCache(): void {
        $env=new Env("APP_DEBUG=false\nCACHE_COMPILE_MODE=always");
        $bootstrapper=new Bootstrapper();
        $config=$bootstrapper->loadConfig($env,false,false);
        $this->assertIsString($config->get('app.timezone'));
        $this->assertFileDoesNotExist(Runtime::path().'/cache/compile/config.cache.php');
    }

    /**
     * 递归删除
     *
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
