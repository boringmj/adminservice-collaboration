<?php

namespace Tests;

use PHPUnit\Framework\TestCase;

use AdminService\App;
use AdminService\Application;
use AdminService\Config;
use AdminService\Config\Repository;
use AdminService\Console;
use AdminService\Console\CommandRegistry;
use AdminService\Console\Input;
use AdminService\Console\Output;
use AdminService\exception\ConsoleException;
use AdminService\Runtime;
use base\AbstractCommand;
use base\Console\InputInterface;
use base\Console\OutputInterface;
use InvalidArgumentException;
use Tests\Fixtures\command\FailCommand;
use Tests\Fixtures\command\GreetCommand;

use function array_slice;
use function clearstatcache;
use function file_get_contents;
use function file_put_contents;
use function getenv;
use function implode;
use function is_array;
use function is_dir;
use function is_file;
use function mkdir;
use function proc_close;
use function proc_open;
use function rmdir;
use function scandir;
use function str_replace;
use function stream_get_contents;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;

/**
 * 命令行基础设施与入口测试
 */
class ConsoleTest extends TestCase {

    /**
     * 测试前的容器
     * @var mixed
     */
    private $old_container=null;

    /**
     * 测试前的配置
     * @var Repository|null
     */
    private ?Repository $old_config=null;

    /**
     * 测试开始时配置缓存是否已存在
     * @var bool
     */
    private bool $config_cache_existed=false;

    /**
     * 配置缓存路径
     * @var string
     */
    private string $config_cache_path='';

    /**
     * 子进程测试使用的临时工作区
     * @var string|null
     */
    private ?string $workspace_dir=null;

    /**
     * 保存测试环境
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->old_container=App::hasInstance()?App::getInstance():null;
        $this->old_config=Config::repository();
        $this->config_cache_path=Runtime::path().'/cache/compile/config.cache.php';
        $this->config_cache_existed=is_file($this->config_cache_path);
    }

    /**
     * 恢复测试环境
     *
     * @return void
     */
    protected function tearDown(): void {
        if(!$this->config_cache_existed&&is_file($this->config_cache_path))
            @unlink($this->config_cache_path);
        if($this->old_config!==null)
            Config::setRepository($this->old_config);
        if($this->old_container!==null)
            App::setInstance($this->old_container);
        if($this->workspace_dir!==null) {
            $this->removeDirectory($this->workspace_dir);
            $this->workspace_dir=null;
        }
        parent::tearDown();
    }

    /**
     * 创建测试应用
     *
     * @param array<string,mixed> $console console 配置覆盖
     * @return Application
     */
    private function application(array $console=array()): Application {
        $configs=Config::all();
        $configs['app']['debug']=false;
        $configs['console']['default_command']='list';
        $configs['console']['commands']=array();
        $configs['console']['shortcuts']=array();
        foreach($console as $key=>$value)
            $configs['console'][$key]=$value;
        $config=$configs=Config::new($configs);
        return (new Application(null,$config))->init();
    }

    /**
     * 测试命令注册表最长路径、别名、快捷绑定与冒号写法
     *
     * @return void
     */
    public function testRegistryResolvesAliasesShortcutsAndColonSyntax(): void {
        $registry=new CommandRegistry();
        $registry->register($this->serverCommand());
        $registry->register($this->cacheCommand());
        $registry->shortcut('start','server start');
        $expected=array(
            array('server','start'),
            array('start'),
            array('serve'),
            array('server:start')
        );
        foreach($expected as $tokens) {
            $result=$registry->resolve($tokens);
            $this->assertSame('command',$result['type']);
            $this->assertSame('server start',$result['name']);
        }
        $result=$registry->resolve(array('cache:build','--force'));
        $this->assertSame('cache build',$result['name']);
        $this->assertSame(array('--force'),$result['remaining']);
        $this->assertSame(1,$result['consumed']);
        $group=$registry->resolve(array('server'));
        $this->assertSame('group',$group['type']);
        $this->assertSame('server',$group['name']);
    }

    /**
     * 测试快捷绑定指向分组后仍可继续解析子命令
     *
     * @return void
     */
    public function testRegistryShortcutToGroupResolvesChildCommand(): void {
        $registry=new CommandRegistry();
        $registry->register($this->serverCommand());
        $registry->register($this->cacheCommand());
        $registry->shortcut('c','cache');
        $result=$registry->resolve(array('c','build','--force'));
        $this->assertSame('command',$result['type']);
        $this->assertSame('cache build',$result['name']);
        $this->assertSame(2,$result['consumed']);
        $this->assertSame(array('--force'),$result['remaining']);

        $colon=$registry->resolve(array('c:build','--force'));
        $this->assertSame('command',$colon['type']);
        $this->assertSame('cache build',$colon['name']);
        $this->assertSame(1,$colon['consumed']);
        $this->assertSame(array('--force'),$colon['remaining']);
        $group=$registry->resolve(array('c'));
        $this->assertSame('group',$group['type']);
        $this->assertSame('cache',$group['name']);
    }

    /**
     * 测试别名与快捷绑定冲突
     *
     * @return void
     */
    public function testRegistryRejectsConflicts(): void {
        $registry=new CommandRegistry();
        $registry->register($this->serverCommand());
        $registry->shortcut('server','server start');
        try {
            $registry->finalize();
            $this->fail('Expected ConsoleException.');
        } catch(ConsoleException $e) {
            $this->assertSame('Command shortcut conflicts with a command, alias or group: server',$e->getMessage());
            $this->assertSame(array('shortcut'=>'server'),$e->getData());
        }
    }

    /**
     * 测试 ConsoleException 继承与数据保留
     *
     * @return void
     */
    public function testConsoleExceptionCarriesData(): void {
        $e=new ConsoleException('console failed',0,array('command'=>'demo'));
        $this->assertInstanceOf(\AdminService\Exception::class,$e);
        $this->assertSame('console failed',$e->getMessage());
        $this->assertSame(array('command'=>'demo'),$e->getData());
    }

    /**
     * 测试 Console 初始化校验非法配置
     *
     * @return void
     */
    public function testConsoleInitRejectsInvalidConfig(): void {
        $cases=array(
            array('commands','invalid','console.commands must be an array.',array()),
            array('commands',array(''),'console.commands contains an invalid class name.',array()),
            array('commands',array(Output::class),'Console command must implement base\\CommandInterface: '.Output::class,array('command'=>Output::class)),
            array('shortcuts','invalid','console.shortcuts must be an array.',array()),
            array('shortcuts',array('demo'=>array('bad')),'console.shortcuts contains an invalid entry.',array())
        );
        foreach($cases as [$key,$value,$message,$data]) {
            $app=$this->application(array($key=>$value));
            $console=new Console($app,Output::buffer());
            try {
                $console->init();
                $this->fail('Expected ConsoleException: '.$message);
            } catch(ConsoleException $e) {
                $this->assertSame($message,$e->getMessage());
                $this->assertSame($data,$e->getData());
            }
        }
    }

    /**
     * 测试输入选项解析和 `--` 透传
     *
     * @return void
     */
    public function testInputParsesValuesAndDoesNotSwallowBooleanArguments(): void {
        $input=new Input(array('--port=8000','--force','build','--','-x','tail'),array('port','p'));
        $this->assertSame('8000',$input->option('port'));
        $this->assertTrue($input->option('force'));
        $this->assertSame(array('build','-x','tail'),$input->arguments());
        $this->assertSame(array('-x','tail'),$input->passthrough());

        $input=new Input(array('-p','8000','--port','8001'),array('port','p'));
        $this->assertSame('8001',$input->option('port','p'));
        $input=new Input(array('-p=8000'),array('port','p'));
        $this->assertSame('8000',$input->option('port','p'));
        $input=new Input(array('--name',''),array('name'));
        $this->assertSame('',$input->option('name'));
        $input=new Input(array('--name='),array('name'));
        $this->assertSame('',$input->option('name'));
    }

    /**
     * 测试选项缺值
     *
     * @return void
     */
    public function testInputRejectsMissingValue(): void {
        $this->expectException(InvalidArgumentException::class);
        new Input(array('--port'),array('port'));
    }

    /**
     * 测试短选项不支持粘连值
     *
     * @return void
     */
    public function testInputRejectsAttachedShortValue(): void {
        $this->expectException(InvalidArgumentException::class);
        new Input(array('-p8000'),array('port','p'));
    }

    /**
     * 测试自定义命令构造注入、属性注入与参数解析
     *
     * @return void
     */
    public function testConsoleRunsCustomCommand(): void {
        $app=$this->application(array(
            'commands'=>array(GreetCommand::class)
        ));
        $output=Output::buffer();
        $console=new Console($app,$output);
        $code=$console->run(array('console','demo','greet','--name=OpenCode'));
        $this->assertSame(0,$code);
        $this->assertStringContainsString('Hello OpenCode',$output->stdout());
        $this->assertStringContainsString('timezone=Asia/Shanghai',$output->stdout());
        $this->assertStringContainsString('default=list',$output->stdout());
    }

    /**
     * 测试命令异常只写 STDERR, verbose 才输出堆栈
     *
     * @return void
     */
    public function testConsoleErrorExitAndVerbose(): void {
        $app=$this->application(array(
            'commands'=>array(FailCommand::class)
        ));
        $output=Output::buffer();
        $console=new Console($app,$output);
        $code=$console->run(array('console','--verbose','demo','fail'));
        $this->assertSame(1,$code);
        $this->assertStringContainsString('command boom',$output->stderr());
        $this->assertStringContainsString('RuntimeException',$output->stderr());
        $this->assertStringNotContainsString('<html',$output->stdout().$output->stderr());
    }

    /**
     * 测试: app.debug 不替代 --verbose 输出堆栈
     *
     * @return void
     */
    public function testDebugConfigDoesNotPrintStackWithoutVerbose(): void {
        $configs=Config::all();
        $configs['app']['debug']=true;
        $configs['console']['default_command']='list';
        $configs['console']['commands']=array(FailCommand::class);
        $configs['console']['shortcuts']=array();
        $config=new Repository($configs);
        $app=(new Application(null,$config))->init();
        $output=Output::buffer();
        $console=new Console($app,$output);
        $this->assertSame(1,$console->run(array('console','demo','fail')));
        $this->assertStringContainsString('command boom',$output->stderr());
        $this->assertStringNotContainsString('RuntimeException',$output->stderr());
    }

    /**
     * 测试: 全局 --help 不校验原命令选项
     *
     * @return void
     */
    public function testHelpIgnoresOtherCommandOptions(): void {
        $app=$this->application();
        $output=Output::buffer();
        $console=new Console($app,$output);
        $this->assertSame(0,$console->run(array('console','cache','build','--force','--help')));
        $this->assertStringContainsString('cache build',$output->stdout());
        $this->assertSame('',$output->stderr());
    }

    /**
     * 测试: 全局 --help 注入按目标命令或分组校验选项
     *
     * - 未知选项与直接调用一致返回 2
     * - 目标的合法选项仍输出帮助
     *
     * @return void
     */
    public function testGlobalHelpValidatesTargetOptions(): void {
        $app=$this->application();
        $output=Output::buffer();
        $console=new Console($app,$output);
        $this->assertSame(2,$console->run(array('console','--help','cache','build','--bogus')));
        $this->assertStringContainsString('Unknown option',$output->stderr());

        $output=Output::buffer();
        $console=new Console($app,$output);
        $this->assertSame(0,$console->run(array('console','--help','cache','build','--force')));
        $this->assertStringContainsString('cache build',$output->stdout());
        $this->assertSame('',$output->stderr());

        $output=Output::buffer();
        $console=new Console($app,$output);
        $this->assertSame(2,$console->run(array('console','--help','cache','--bogus')));
        $this->assertStringContainsString('Unknown option',$output->stderr());
    }

    /**
     * 测试: 显式 help 命令仍校验选项
     *
     * @return void
     */
    public function testExplicitHelpValidatesOptions(): void {
        $app=$this->application();
        $output=Output::buffer();
        $console=new Console($app,$output);
        $this->assertSame(2,$console->run(array('console','help','cache','build','--froce')));
        $this->assertStringContainsString('Unknown option',$output->stderr());
    }

    /**
     * 测试: 多余位置参数统一报错并返回 2
     *
     * - 不接收位置参数的命令与只接收一个位置参数的命令同报
     *
     * @return void
     */
    public function testCommandsRejectUnexpectedPositionalArguments(): void {
        $app=$this->application();
        $cases=array(
            array('console','server','start','foo','--dry-run'),
            array('console','worker','start','foo','--dry-run'),
            array('console','list','cache','foo'),
            array('console','cache','status','config','foo')
        );
        foreach($cases as $argv) {
            $output=Output::buffer();
            $console=new Console($app,$output);
            $this->assertSame(2,$console->run($argv),'多余位置参数应返回 2: '.implode(' ',$argv));
            $this->assertStringContainsString('多余位置参数',$output->stderr(),implode(' ',$argv));
            $this->assertStringContainsString('foo',$output->stderr(),implode(' ',$argv));
        }
    }

    /**
     * 测试未知选项返回 2
     *
     * @return void
     */
    public function testConsoleRejectsUnknownOption(): void {
        $app=$this->application();
        $output=Output::buffer();
        $console=new Console($app,$output);
        $this->assertSame(2,$console->run(array('console','server','start','--unknown')));
        $this->assertStringContainsString('Unknown option',$output->stderr());
        $this->assertStringNotContainsString('<html',$output->stdout().$output->stderr());
    }

    /**
     * 测试未知命令与组帮助
     *
     * @return void
     */
    public function testConsoleUnknownAndGroupHelp(): void {
        $app=$this->application();
        $output=Output::buffer();
        $console=new Console($app,$output);
        $this->assertSame(2,$console->run(array('console','unknown')));
        $this->assertStringContainsString('Unknown command',$output->stderr());

        $output=Output::buffer();
        $console=new Console($app,$output);
        $this->assertSame(0,$console->run(array('console','cache')));
        $this->assertStringContainsString('分组(Group): cache',$output->stdout());
        $this->assertStringContainsString('cache build',$output->stdout());

        $output=Output::buffer();
        $console=new Console($app,$output);
        $this->assertSame(2,$console->run(array('console','cache','--bogus')));
        $this->assertStringContainsString('Unknown option',$output->stderr());
    }

    /**
     * 测试无 bin 启动器的自定义分组使用 console 形式帮助
     *
     * @return void
     */
    public function testHelpUsesConsoleForCustomGroup(): void {
        $app=$this->application(array(
            'commands'=>array(GreetCommand::class)
        ));
        $output=Output::buffer();
        $console=new Console($app,$output);
        $this->assertSame(0,$console->run(array('console','help','demo')));
        $this->assertStringContainsString('用法(Usage): php console demo [arguments] [options]',$output->stdout());
        $this->assertStringNotContainsString('php bin/demo',$output->stdout());
    }

    /**
     * 测试帮助显示布尔选项与 bin 入口用法
     *
     * @return void
     */
    public function testHelpShowsBooleanOptionsAndBinUsage(): void {
        $app=$this->application();
        $output=Output::buffer();
        $console=new Console($app,$output);
        $this->assertSame(0,$console->run(array('console','help','server','start')));
        $this->assertStringContainsString('用法(Usage): php bin/server start',$output->stdout());
        $this->assertStringContainsString('选项(Options):',$output->stdout());
        $this->assertStringContainsString('--host, -H <地址>',$output->stdout());
        $this->assertStringContainsString('--dry-run',$output->stdout());

        $output=Output::buffer();
        $console=new Console($app,$output);
        $this->assertSame(0,$console->run(array('console','help','server')));
        $this->assertStringContainsString('php bin/server <command> --help',$output->stdout());
    }

    /**
     * 测试 server start 的 dry-run 与参数形式
     *
     * @return void
     */
    public function testServerStartDryRun(): void {
        $app=$this->application();
        $output=Output::buffer();
        $console=new Console($app,$output);
        $code=$console->run(array('console','server:start','--dry-run','-p=8012','--docroot='.dirname(__DIR__).'/public'));
        $this->assertSame(0,$code);
        $this->assertStringContainsString('8012',$output->stdout());
        $this->assertStringContainsString('Dry run',$output->stdout());
        $this->assertStringContainsString('-S',$output->stdout());
    }

    /**
     * 测试 worker start 试运行
     *
     * @return void
     */
    public function testWorkerStartDryRun(): void {
        $app=$this->application();
        $output=Output::buffer();
        $console=new Console($app,$output);
        $this->assertSame(0,$console->run(array('console','worker','start','--dry-run')));
        $this->assertStringContainsString('监听(Worker):',$output->stdout());
        $this->assertStringContainsString('压缩(Compression): off',$output->stdout());
        $this->assertStringContainsString('试运行(Dry run)',$output->stdout());
    }

    /**
     * 测试 worker start 拒绝非法压缩级别
     *
     * @return void
     */
    public function testWorkerStartRejectsInvalidCompressionLevel(): void {
        $configs=Config::all();
        $configs['app']['debug']=false;
        $configs['console']['commands']=array();
        $configs['worker']['compression']=true;
        $configs['worker']['compression_level']=10;
        $config=Config::new($configs);
        Config::setRepository($config);
        $app=(new Application(null,$config))->init();
        $output=Output::buffer();
        $console=new Console($app,$output);
        $this->assertSame(2,$console->run(array('console','worker','start','--dry-run')));
        $this->assertStringContainsString('压缩级别无效',$output->stderr());
    }

    /**
     * 测试默认命令为 list
     *
     * @return void
     */
    public function testConsoleDefaultCommand(): void {
        $app=$this->application();
        $output=Output::buffer();
        $console=new Console($app,$output);
        $this->assertSame(0,$console->run(array('console')));
        $this->assertStringContainsString('AdminService Console',$output->stdout());
        $this->assertStringContainsString('用法(Usage):',$output->stdout());
        $this->assertStringContainsString('命令(Commands):',$output->stdout());
        $this->assertStringContainsString('命令(Command)',$output->stdout());
        $this->assertStringContainsString('cache status',$output->stdout());
    }

    /**
     * 创建子进程测试使用的临时工作区
     *
     * @return array{runtime:string,env:string}
     */
    private function processWorkspace(): array {
        $root=str_replace('\\','/',sys_get_temp_dir()).'/adminservice_console_'.uniqid('',true);
        if(!mkdir($root,0700,true))
            $this->fail('Unable to create temporary workspace.');
        $this->workspace_dir=$root;
        $runtime=$root.'/runtime';
        $env=$root.'/env';
        $content="APP_DEBUG=false\n"
            ."CACHE_COMPILE=true\n"
            ."CACHE_COMPILE_MODE=always\n"
            ."RUNTIME_PATH=".$runtime."\n";
        if(file_put_contents($env,$content)===false)
            $this->fail('Unable to create temporary env file.');
        return array(
            'runtime'=>$runtime,
            'env'=>$env
        );
    }

    /**
     * 构造子进程环境, 注入测试环境文件
     *
     * @param string $env_file 临时环境文件路径
     * @return array<string,string>
     */
    private function processEnvironment(string $env_file): array {
        $env=getenv();
        if(!is_array($env))
            $env=array();
        $env['ADMINSERVICE_TEST_ENV_FILE']=$env_file;
        return $env;
    }

    /**
     * 读取项目编译缓存文件快照
     *
     * @param string $dir 编译缓存目录
     * @return array<string,string|null>
     */
    private function compileSnapshot(string $dir): array {
        clearstatcache(true);
        $snapshot=array();
        foreach(array('config','routes','container') as $name) {
            $path=$dir.'/'.$name.'.cache.php';
            $contents=is_file($path)?file_get_contents($path):null;
            $snapshot[$name]=$contents===false?null:$contents;
        }
        return $snapshot;
    }

    /**
     * 递归删除目录
     *
     * @param string $dir 目录
     * @return void
     */
    private function removeDirectory(string $dir): void {
        if(!is_dir($dir))
            return;
        $items=scandir($dir);
        if($items===false)
            return;
        foreach($items as $item) {
            if($item==='.'||$item==='..')
                continue;
            $path=$dir.'/'.$item;
            if(is_dir($path))
                $this->removeDirectory($path);
            else
                @unlink($path);
        }
        @rmdir($dir);
    }

    /**
     * 子进程运行命令
     *
     * @param array<int,string> $command 命令数组
     * @param string $cwd 工作目录
     * @param array<string,string>|null $env 子进程环境(null = 继承)
     * @return array{code:int,stdout:string,stderr:string}
     */
    private function process(array $command,string $cwd,?array $env=null): array {
        $descriptors=array(
            0=>array('pipe','r'),
            1=>array('pipe','w'),
            2=>array('pipe','w')
        );
        $pipes=array();
        $process=proc_open($command,$descriptors,$pipes,$cwd,$env);
        if(!is_resource($process))
            $this->fail('Unable to start subprocess.');
        fclose($pipes[0]);
        $stdout=stream_get_contents($pipes[1]);
        $stderr=stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code=proc_close($process);
        return array(
            'code'=>$code,
            'stdout'=>$stdout===false?'':$stdout,
            'stderr'=>$stderr===false?'':$stderr
        );
    }

    /**
     * 测试入口子进程与 bin 启动器
     *
     * - 子进程使用受控环境文件与临时 runtime, 不依赖本地 `.env`
     * - 运行期产物不写入项目默认 runtime
     *
     * @return void
     */
    public function testConsoleAndBinSubprocesses(): void {
        $root=dirname(__DIR__);
        $workspace=$this->processWorkspace();
        $runtime=$workspace['runtime'];
        $env=$this->processEnvironment($workspace['env']);
        $project_compile=Runtime::path().'/cache/compile';
        $project_snapshot=$this->compileSnapshot($project_compile);

        $list=$this->process(array(PHP_BINARY,$root.'/console','list'),$root,$env);
        $this->assertSame(0,$list['code'],$list['stderr']);
        $this->assertStringContainsString('AdminService Console',$list['stdout']);

        $build=$this->process(array(PHP_BINARY,$root.'/bin/cache','build','--target=routes','--force'),$root,$env);
        $this->assertSame(0,$build['code'],$build['stderr']);
        $this->assertFileExists($runtime.'/cache/compile/routes.cache.php');

        $console=$this->process(array(PHP_BINARY,$root.'/console','cache','status','--target=config'),$root,$env);
        $bin=$this->process(array(PHP_BINARY,$root.'/bin/cache','status','--target=config'),$root,$env);
        $this->assertSame(0,$console['code'],$console['stderr']);
        $this->assertSame(0,$bin['code'],$bin['stderr']);
        $this->assertSame($console['stdout'],$bin['stdout']);
        $this->assertStringContainsString('运行时路径(Runtime path): '.$runtime,$console['stdout']);

        $server=$this->process(array(PHP_BINARY,$root.'/bin/server','start','--dry-run'),$root.'/tests',$env);
        $this->assertSame(0,$server['code'],$server['stderr']);
        $this->assertStringContainsString('Dry run',$server['stdout']);

        $this->assertSame($project_snapshot,$this->compileSnapshot($project_compile),'子进程不应写入项目默认 compile 缓存');
    }

    /**
     * 测试用 server 命令
     *
     * @return AbstractCommand
     */
    private function serverCommand(): AbstractCommand {
        return new class extends AbstractCommand {
            public function name(): string { return 'server start'; }
            public function description(): string { return 'server'; }
            public function aliases(): array { return array('serve'); }
            public function execute(InputInterface $input,OutputInterface $output): int { return self::SUCCESS; }
        };
    }

    /**
     * 测试用 cache 命令
     *
     * @return AbstractCommand
     */
    private function cacheCommand(): AbstractCommand {
        return new class extends AbstractCommand {
            public function name(): string { return 'cache build'; }
            public function description(): string { return 'cache'; }
            public function execute(InputInterface $input,OutputInterface $output): int { return self::SUCCESS; }
        };
    }

}
