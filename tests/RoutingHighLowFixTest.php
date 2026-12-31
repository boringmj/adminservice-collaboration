<?php

namespace Tests;

use PHPUnit\Framework\TestCase;

use AdminService\App;
use AdminService\Application;
use AdminService\Config;
use AdminService\Console;
use AdminService\Console\Output;
use AdminService\Container;
use AdminService\ContextStorage;
use AdminService\Error;
use AdminService\Router\Router;
use AdminService\Router\RouteItem;
use AdminService\Runtime;
use Tests\Fixtures\ConcreteService;
use base\AbstractCommand;
use base\AbstractSession;
use base\Console\InputInterface;
use base\Console\OutputInterface;
use InvalidArgumentException;

use function explode;
use function fclose;
use function is_resource;
use function proc_close;
use function proc_open;
use function stream_get_contents;
use function str_starts_with;
use function strpos;
use function strtolower;
use function substr;

/**
 * 路由、应用、错误与控制台低风险修复回归
 */
class RoutingHighLowFixTest extends TestCase {

    /**
     * 每个用例使用干净的应用与错误状态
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
        ProbeSession::$records=array();
    }

    /**
     * 清理全局状态并恢复配置
     *
     * @return void
     */
    protected function tearDown(): void {
        Error::reset();
        Error::setContainer(null);
        ContextStorage::reset();
        Runtime::reset();
        load_test_config();
        App::setInstance(new Container());
        App::init();
        ProbeSession::$records=array();
        parent::tearDown();
    }

    /**
     * 测试: 嵌套 handle 装配期间门面解析到内层容器与请求配置
     *
     * @return void
     */
    public function testNestedHandleBootSeesInnerContainerAndRequestConfig(): void {
        Config::setValue('session.class',ProbeSession::class);
        $application=new Application();
        $outer_container=null;
        $inner_container=null;

        $application->handle(function() use ($application,&$outer_container,&$inner_container): void {
            $outer_container=App::getInstance();
            Config::setValue('app.debug',true);
            $this->assertTrue((bool)Config::get('app.debug'));

            $application->handle(function() use (&$inner_container): void {
                $inner_container=App::getInstance();
                $this->assertFalse((bool)Config::get('app.debug'),'内层请求配置应基于应用级基线');
            });

            $this->assertTrue((bool)Config::get('app.debug'),'内层请求不能影响外层配置');
            $this->assertSame($outer_container,App::getInstance(),'内层结束后门面应恢复外层容器');
        });

        $this->assertCount(2,ProbeSession::$records);
        $this->assertSame($outer_container,ProbeSession::$records[0]['container']);
        $this->assertFalse(ProbeSession::$records[0]['debug']);
        $this->assertNotSame($outer_container,ProbeSession::$records[1]['container'],'内层装配应解析到内层容器');
        $this->assertSame($inner_container,ProbeSession::$records[1]['container']);
        $this->assertFalse(ProbeSession::$records[1]['debug'],'内层装配应读到应用级配置基线');
        $this->assertFalse((bool)Config::get('app.debug'),'外层请求修改不得泄漏到应用级配置');
    }

    /**
     * 测试: FPM 错误出口对 HEAD 不输出正文
     *
     * @return void
     */
    public function testFpmErrorOutletSuppressesBodyForHead(): void {
        list($status,$stdout,$stderr)=$this->runFixture(
            __DIR__.'/fixtures/error_fpm_outlet.php',
            array('HEAD','html500')
        );
        $this->assertSame(0,$status,$stderr);
        $this->assertStringNotContainsString('|PAGE|',$stdout);
        $this->assertStringNotContainsString('server boom',$stdout);
        $this->assertStringContainsString('|DONE|',$stdout);
        $headers=$this->fixtureHeaders($stdout);
        $this->assertSame('text/html; charset=utf-8',$headers['content-type']??null);
        $this->assertSame('1',$headers['x-test']??null);
        $this->assertSame('true',$headers['is-error']??null);

        list($status,$stdout,$stderr)=$this->runFixture(
            __DIR__.'/fixtures/error_fpm_outlet.php',
            array('HEAD','notfound')
        );
        $this->assertSame(0,$status,$stderr);
        $this->assertStringNotContainsString('missing record',$stdout);
        $this->assertStringContainsString('|DONE|',$stdout);
        $headers=$this->fixtureHeaders($stdout);
        $this->assertSame('text/plain; charset=utf-8',$headers['content-type']??null);
        $this->assertSame('30',$headers['retry-after']??null);
        $this->assertSame('true',$headers['is-error']??null);
    }

    /**
     * 测试: HTML 错误页强制 Content-Type 且保留异常自带头
     *
     * @return void
     */
    public function testFpmErrorOutletForcesHtmlContentType(): void {
        list($status,$stdout,$stderr)=$this->runFixture(
            __DIR__.'/fixtures/error_fpm_outlet.php',
            array('GET','html500')
        );
        $this->assertSame(0,$status,$stderr);
        $this->assertStringContainsString('|PAGE|',$stdout);
        $headers=$this->fixtureHeaders($stdout);
        $this->assertSame('text/html; charset=utf-8',$headers['content-type']??null);
        $this->assertSame('1',$headers['x-test']??null);
        $this->assertSame('true',$headers['is-error']??null);
    }

    /**
     * 测试: 字面量需解码的路由可匹配含编码斜杠的参数
     *
     * @return void
     */
    public function testEncodedSlashMatchesLiteralRouteWithDecodedSegment(): void {
        $router=new Router();
        $router->get('/hello world/{name}',array('C','space'));
        $router->get('/你好/{name}',array('C','unicode'));
        $router->get('/raw/{name}',array('C','raw'));

        $found=$router->find('GET','/hello%20world/a%2Fb');
        $this->assertNotNull($found);
        $this->assertSame(array('C','space'),$found[0]->getHandler());
        $this->assertSame(array('name'=>'a/b'),$found[1]);

        $found=$router->find('GET','/%E4%BD%A0%E5%A5%BD/x%2Fy');
        $this->assertNotNull($found);
        $this->assertSame(array('C','unicode'),$found[0]->getHandler());
        $this->assertSame(array('name'=>'x/y'),$found[1]);

        $found=$router->find('GET','/hello%20world/a%252Fb');
        $this->assertNotNull($found);
        $this->assertSame(array('name'=>'a%2Fb'),$found[1],'编码斜杠不得重复解码');
        $found=$router->find('GET','/raw/a%252Fb');
        $this->assertSame(array('name'=>'a%2Fb'),$found[1],'编码斜杠不得重复解码');

        $this->assertNull($router->find('GET','/a%2Fb'),'编码斜杠不能改变静态路径分段');
        $this->assertSame(array('C','space'),$router->find('GET','/hello%20world/a%2fb')[0]->getHandler());
        $this->assertSame(array('name'=>'a/b'),$router->find('GET','/hello%20world/a%2fb')[1]);
    }

    /**
     * 测试: 懒加载路由同样支持字面量解码与编码斜杠参数
     *
     * @return void
     */
    public function testLazyRouterSupportsEncodedSlashWithDecodedLiteral(): void {
        $source=new Router();
        $source->get('/hello world/{name}',array(ConcreteService::class,'execute'));
        $source->get('/raw/{name}',array(ConcreteService::class,'execute'));
        $router=new Router();
        $router->import($source->export(),true);

        $found=$router->find('GET','/hello%20world/a%2Fb');
        $this->assertNotNull($found);
        $this->assertSame(array('name'=>'a/b'),$found[1]);

        $found=$router->find('GET','/hello%20world/a%252Fb');
        $this->assertSame(array('name'=>'a%2Fb'),$found[1]);
        $found=$router->find('GET','/raw/a%252Fb');
        $this->assertSame(array('name'=>'a%2Fb'),$found[1]);
    }

    /**
     * 测试: 命令执行期 InvalidArgumentException 返回执行失败码
     *
     * @return void
     */
    public function testConsoleExecuteInvalidArgumentExceptionReturnsFailure(): void {
        $application=$this->consoleApplication();
        $output=Output::buffer();
        $console=new Console($application,$output);
        $console->init();
        $console->register(new class extends AbstractCommand {
            public function name(): string {
                return 'demo invalid';
            }
            public function description(): string {
                return '执行期抛 InvalidArgumentException';
            }
            public function execute(InputInterface $input,OutputInterface $output): int {
                throw new InvalidArgumentException('invalid during execute');
            }
        });

        $code=$console->run(array('console','demo','invalid'));
        $this->assertSame(1,$code);
        $this->assertStringContainsString('invalid during execute',$output->stderr());
    }

    /**
     * 测试: 未知命令与非法选项仍返回参数错误码
     *
     * @return void
     */
    public function testConsoleUnknownCommandAndOptionStillInvalid(): void {
        $application=$this->consoleApplication();
        $output=Output::buffer();
        $console=new Console($application,$output);
        $this->assertSame(2,$console->run(array('console','unknown')));
        $this->assertStringContainsString('Unknown command',$output->stderr());

        $output=Output::buffer();
        $console=new Console($application,$output);
        $this->assertSame(2,$console->run(array('console','server','start','--bogus')));
        $this->assertStringContainsString('Unknown option',$output->stderr());
    }

    /**
     * 构造使用当前配置的测试应用
     *
     * @return Application
     */
    private function consoleApplication(): Application {
        $configs=Config::all();
        $configs['app']['debug']=false;
        $configs['console']['default_command']='list';
        $configs['console']['commands']=array();
        $configs['console']['shortcuts']=array();
        $config=(Config::new($configs));
        return (new Application(null,$config))->init();
    }

    /**
     * 匹配失败时清空调用方传入的参数偏移数组
     *
     * @access public
     * @return void
     */
    public function testRouteMatchOffsetsClearedOnFailure(): void {
        $offsets=array();
        $params=RouteItem::matchUriDataOffsets('#^/u/(?P<id>\d+)$#',array('id'),'/u/42',$offsets);
        $this->assertSame(array('id'=>'42'),$params);
        $this->assertSame(array('id'=>3),$offsets);
        $params=RouteItem::matchUriDataOffsets('#^/u/(?P<id>\d+)$#',array('id'),'/no-match',$offsets);
        $this->assertNull($params);
        $this->assertSame(array(),$offsets);
    }

    /**
     * 运行夹具脚本
     *
     * @param string $script 脚本路径
     * @param array<int,string> $args 脚本参数
     * @return array{0:int,1:string,2:string} 状态码 / stdout / stderr
     */
    private function runFixture(string $script,array $args=array()): array {
        $command=array(PHP_BINARY,'-d','display_errors=0',$script);
        foreach($args as $arg)
            $command[]=$arg;
        $process=proc_open($command,array(
            1=>array('pipe','w'),
            2=>array('pipe','w')
        ),$pipes);
        $this->assertTrue(is_resource($process),'无法启动子进程');
        $stdout=(string)stream_get_contents($pipes[1]);
        $stderr=(string)stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $status=proc_close($process);
        return array($status,$stdout,$stderr);
    }

    /**
     * 从夹具输出中解析响应头
     *
     * @param string $stdout 夹具标准输出
     * @return array<string,string>
     */
    private function fixtureHeaders(string $stdout): array {
        $headers=array();
        foreach(explode("\n",$stdout) as $line) {
            if(!str_starts_with($line,'|H|'))
                continue;
            $pair=substr($line,3);
            $position=strpos($pair,'=');
            if($position===false)
                continue;
            $headers[strtolower(substr($pair,0,$position))]=substr($pair,$position+1);
        }
        return $headers;
    }

}

/**
 * 装配期读取门面的测试会话
 */
final class ProbeSession extends AbstractSession {

    /**
     * 构造期观测结果
     * @var array<int,array{debug:bool,container:\base\Container}>
     */
    public static array $records=array();

    /**
     * 构造方法
     */
    public function __construct() {
        self::$records[]=array(
            'debug'=>(bool)Config::get('app.debug',false),
            'container'=>App::getInstance()
        );
    }

    public function init(): void {
    }

    public function getId(): string {
        return '';
    }

    public function set(string|array $params,string $value): void {
    }

    public function get(string $name,mixed $default=null): mixed {
        return $default;
    }

    public function delete(string|array $params): void {
    }

    public function clear(): void {
    }

    public function destroy(): void {
    }

}
