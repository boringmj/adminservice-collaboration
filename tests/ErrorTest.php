<?php

namespace Tests;

use PHPUnit\Framework\TestCase;

use AdminService\ArraySession;
use AdminService\Config;
use AdminService\Config\Repository;
use AdminService\Container;
use AdminService\Error;
use AdminService\Exception;
use AdminService\HttpRequest;
use base\LogInterface;
use Tests\Fixtures\LogStub;
use AdminService\RequestContext;
use AdminService\Response;
use base\ConfigInterface;
use ReflectionMethod;
use ReflectionProperty;

use function error_reporting;
use function fclose;
use function file_get_contents;
use function ini_set;
use function is_file;
use function is_resource;
use function proc_close;
use function proc_open;
use function restore_error_handler;
use function set_error_handler;
use function stream_get_contents;
use function strpos;
use function sys_get_temp_dir;
use function tempnam;
use function trigger_error;
use function unlink;

/**
 * 错误处理用例
 *
 * - 覆盖"容器注入"这条新链路: 错误路径不再经静态门面
 * - 重点覆盖**容器不可用时的错误出口**: 仍能渲染出内置错误页(不依赖容器与配置)
 */
class ErrorTest extends TestCase {

    /**
     * 类初始化前执行
     * @return void
     */
    public static function setUpBeforeClass(): void {
        load_test_config();
    }

    /**
     * 每个用例前复位请求级容器, 避免其它用例的 Application::handle() 残留影响
     * @return void
     */
    protected function setUp(): void {
        Error::reset();
    }

    /**
     * 每个用例后复位错误收集与容器引用, 避免影响其它用例
     * @return void
     */
    protected function tearDown(): void {
        Error::reset();
        Error::setContainer(null);
    }

    /**
     * 测试: 调试模式异常写日志失败时不再向输出流回显消息
     *
     * - 日志后端抛错时走 `error_log`, 不破坏未发送的响应头, 消息不直接暴露
     *
     * @return void
     */
    public function testExceptionLogFailureDoesNotEcho(): void {
        $container=new Container();
        $container->instance(ConfigInterface::class,new Repository(array('app'=>array('debug'=>true))));
        $container->instance(LogInterface::class,new class extends LogStub {

            /**
             * 写入日志时抛错(测试桩)
             * @param string $message 内容
             * @param array<string,mixed> $vars 变量
             * @return void
             */
            public function error(string $message,array $vars=array()): void {
                throw new \RuntimeException('log backend broken');
            }
        });
        Error::setContainer($container);
        $this->expectOutputString('');
        new Exception('敏感信息不应回显');
    }

    /**
     * 引导期错误在首个请求开始时写入日志
     *
     * @return void
     */
    public function testBootErrorsAreLoggedBeforeFirstRequest(): void {
        Error::reset();
        $previous=error_reporting(E_ALL);
        $log=tempnam(sys_get_temp_dir(),'boot_error_');
        $old_log=ini_set('error_log',$log);
        try {
            Error::handleError(E_USER_WARNING,'boot warning',__FILE__,1);
            Error::beginRequest();
            $this->assertStringContainsString('boot warning',(string)file_get_contents($log));
            Error::endRequest();
        } finally {
            error_reporting($previous);
            if($old_log!==false)
                ini_set('error_log',$old_log);
            if(is_file($log))
                unlink($log);
        }
    }

    /**
     * 嵌套请求开始与结束只影响内层错误状态
     *
     * @return void
     */
    public function testNestedRequestKeepsOuterErrors(): void {
        $previous=error_reporting(E_ALL);
        Error::beginRequest();
        try {
            Error::handleError(E_USER_WARNING,'outer warning',__FILE__,1);
            $outer=Error::getErrors();
            $this->assertCount(1,$outer);

            Error::beginRequest();
            $this->assertSame(array(),Error::getErrors(),'内层请求应从空状态开始');
            Error::handleError(E_USER_WARNING,'inner warning',__FILE__,2);
            $this->assertCount(1,Error::getErrors());
            Error::endRequest();

            $this->assertSame($outer,Error::getErrors(),'内层结束不得清空外层错误');
        } finally {
            Error::endRequest();
            error_reporting($previous);
        }
        $this->assertSame(array(),Error::getErrors());
    }

    /**
     * 不同 Fiber 的错误状态互不影响
     *
     * @return void
     */
    public function testFiberErrorStatesAreIsolated(): void {
        $previous=error_reporting(E_ALL);
        $fiber_errors=null;
        $fiber=new \Fiber(function() use (&$fiber_errors): void {
            Error::beginRequest();
            Error::handleError(E_USER_WARNING,'fiber warning',__FILE__,1);
            $fiber_errors=Error::getErrors();
            Error::endRequest();
        });
        Error::beginRequest();
        try {
            $fiber->start();
            $this->assertCount(1,$fiber_errors);
            $this->assertSame(array(),Error::getErrors(),'Fiber 内错误不得进入主流程');
        } finally {
            Error::endRequest();
            error_reporting($previous);
        }
    }

    /**
     * 带上下文的 endRequest 按对象同一性跨执行流清理
     *
     * - 请求状态可能登记在其它执行流的栈上; 只查当前执行流会让条目永久残留
     *
     * @return void
     */
    public function testEndRequestWithContextCleansAcrossFlows(): void {
        $states=new ReflectionProperty(Error::class,'states');
        $config=new class implements ConfigInterface {
            public function get(string $key,mixed $default=null): mixed {
                return $default;
            }
            public function has(string $key): bool {
                return false;
            }
            public function all(): array {
                return array();
            }
        };
        $context=new RequestContext(
            new Container(),
            new HttpRequest(array()),
            new Response(),
            new ArraySession(),
            $config
        );
        // 伪造另一执行流的状态栈(context 只按对象同一性比较)
        $states->setValue(null,array('other:flow'=>array(
            array('errors'=>array(),'handled'=>false,'logged'=>0,'container'=>null,'context'=>null),
            array('errors'=>array(),'handled'=>false,'logged'=>0,'container'=>null,'context'=>$context),
        )));
        Error::endRequest($context);
        $this->assertArrayNotHasKey('other:flow',$states->getValue(null),'跨执行流的请求状态应被清理');
    }

    /**
     * 渲染出口之后新发生的错误在 shutdown 时补写日志
     *
     * - 已渲染(handled)后新收集的错误不能被静默吞掉
     *
     * @return void
     */
    public function testHandleShutdownLogsNewErrorsAfterHandled(): void {
        Error::reset();
        $previous=error_reporting(E_ALL);
        $log=tempnam(sys_get_temp_dir(),'error_handled_');
        $old_log=ini_set('error_log',$log);
        try {
            Error::handleError(E_USER_WARNING,'first warning',__FILE__,1);
            Error::renderRequestPage();
            Error::handleError(E_USER_WARNING,'second warning after handled',__FILE__,2);
            Error::handleShutdown();
            $this->assertStringContainsString(
                'second warning after handled',
                (string)file_get_contents($log),
                '已渲染后新发生的错误应补写日志'
            );
        } finally {
            error_reporting($previous);
            if($old_log!==false)
                ini_set('error_log',$old_log);
            if(is_file($log))
                unlink($log);
        }
    }

    /**
     * endRequest 丢弃的未记录错误写入日志
     *
     * - 请求结束时状态条目里未写日志的错误不能被静默丢弃
     *
     * @return void
     */
    public function testEndRequestLogsDiscardedUnloggedErrors(): void {
        Error::reset();
        $previous=error_reporting(E_ALL);
        $log=tempnam(sys_get_temp_dir(),'error_discard_');
        $old_log=ini_set('error_log',$log);
        try {
            Error::beginRequest();
            Error::handleError(E_USER_WARNING,'discarded warning',__FILE__,1);
            Error::endRequest();
            $this->assertStringContainsString(
                'discarded warning',
                (string)file_get_contents($log),
                '被丢弃的未记录错误应写入日志'
            );
        } finally {
            error_reporting($previous);
            if($old_log!==false)
                ini_set('error_log',$old_log);
            if(is_file($log))
                unlink($log);
        }
    }

    /**
     * @ 抑制的警告不应进入错误收集
     * @return void
     */
    public function testAtSuppressedWarningIsNotCollected(): void {
        Error::reset();
        $previous=error_reporting(E_ALL);
        set_error_handler(array(Error::class,'handleError'),E_ALL);
        try {
            @trigger_error('suppressed warning',E_USER_WARNING);
        } finally {
            restore_error_handler();
            error_reporting($previous);
        }
        $this->assertSame(array(),Error::getErrors());
    }

    /**
     * 普通警告仍应被错误处理器收集
     * @return void
     */
    public function testNormalWarningIsCollected(): void {
        Error::reset();
        $previous=error_reporting(E_ALL);
        set_error_handler(array(Error::class,'handleError'),E_ALL);
        try {
            trigger_error('normal warning',E_USER_WARNING);
        } finally {
            restore_error_handler();
            error_reporting($previous);
        }
        $errors=Error::getErrors();
        $this->assertCount(1,$errors);
        $this->assertSame('normal warning',$errors[0]['message']);
    }

    /**
     * 测试容器注入接口
     * @return void
     */
    public function testContainerSeam(): void {
        $container=new Container();
        Error::setContainer($container);
        $this->assertSame($container,Error::container());
        Error::setContainer(null);
        $this->assertNull(Error::container());
    }

    /**
     * 测试正常结束时后续 shutdown 回调仍会执行
     * @return void
     */
    public function testShutdownCallbacksContinueAfterNormalExit(): void {
        $marker=tempnam(sys_get_temp_dir(),'shutdown_normal_');
        try {
            list($status,,$stderr)=$this->runFixture(
                __DIR__.'/fixtures/shutdown_callbacks.php',
                array($marker,'normal')
            );
            $this->assertSame(0,$status,$stderr);
            $this->assertSame('ok',(string)file_get_contents($marker));
        } finally {
            if(is_file($marker))
                unlink($marker);
        }
    }

    /**
     * 测试错误出口渲染后后续 shutdown 回调仍会执行
     * @return void
     */
    public function testShutdownCallbacksContinueAfterCollectedError(): void {
        $marker=tempnam(sys_get_temp_dir(),'shutdown_warning_');
        try {
            list($status,,$stderr)=$this->runFixture(
                __DIR__.'/fixtures/shutdown_callbacks.php',
                array($marker,'warning')
            );
            $this->assertSame(0,$status,$stderr);
            $this->assertSame('ok',(string)file_get_contents($marker));
        } finally {
            if(is_file($marker))
                unlink($marker);
        }
    }

    /**
     * 测试未捕获异常出口不阻止后续 shutdown 回调
     * @return void
     */
    public function testShutdownCallbacksContinueAfterException(): void {
        $marker=tempnam(sys_get_temp_dir(),'shutdown_exception_');
        try {
            list($status,,$stderr)=$this->runFixture(
                __DIR__.'/fixtures/shutdown_callbacks.php',
                array($marker,'exception')
            );
            $this->assertSame(0,$status,$stderr);
            $this->assertSame('ok',(string)file_get_contents($marker));
        } finally {
            if(is_file($marker))
                unlink($marker);
        }
    }

    /**
     * 测试错误日志先于错误页输出
     *
     * - 客户端断连导致输出失败时, 不能把日志写入留到之后
     *
     * @return void
     */
    public function testErrorLogIsWrittenBeforeOutput(): void {
        list($status,$stdout,$stderr)=$this->runFixture(
            __DIR__.'/fixtures/error_log_order.php'
        );
        $this->assertSame(0,$status,$stderr);
        $logPos=strpos($stdout,'|LOG|');
        $errorPos=strpos($stdout,'|PAGE|');
        $this->assertNotFalse($logPos,'未调用日志写入');
        $this->assertNotFalse($errorPos,'错误页未输出');
        $this->assertLessThan($errorPos,$logPos,'日志必须先于错误页输出');
    }

    /**
     * 测试响应头发送失败时错误页仍会输出
     *
     * @return void
     */
    public function testErrorPageSurvivesSendHeadersFailure(): void {
        $log_file=tempnam(sys_get_temp_dir(),'error_header_log_');
        try {
            list($status,$stdout,$stderr)=$this->runFixture(
                __DIR__.'/fixtures/error_send_headers_failure.php',
                array($log_file)
            );
            $log=(string)file_get_contents($log_file);
        } finally {
            if(is_file($log_file))
                unlink($log_file);
        }
        $this->assertSame(0,$status,$stderr);
        $this->assertStringContainsString('|PAGE|',$stdout);
        $this->assertStringContainsString('|END|',$stdout);
        $this->assertStringContainsString('响应头发送失败',$stdout);
        $this->assertStringNotContainsString('日志记录失败',$stdout);
        $this->assertStringNotContainsString('headers failed',$stdout);
        $this->assertStringContainsString('error outlet header failed',$log);
        $this->assertStringContainsString('headers failed',$log);
    }

    /**
     * 测试日志写入失败与响应头发送失败分开提示
     * @return void
     */
    public function testLogFailureIsSeparatedFromHeaderFailure(): void {
        $log_file=tempnam(sys_get_temp_dir(),'error_log_failure_');
        try {
            list($status,$stdout,$stderr)=$this->runFixture(
                __DIR__.'/fixtures/error_log_failure.php',
                array($log_file)
            );
            $log=(string)file_get_contents($log_file);
        } finally {
            if(is_file($log_file))
                unlink($log_file);
        }
        $this->assertSame(0,$status,$stderr);
        $this->assertStringContainsString('|PAGE|',$stdout);
        $this->assertStringContainsString('|END|',$stdout);
        $this->assertStringContainsString('日志记录失败',$stdout);
        $this->assertStringNotContainsString('响应头发送失败',$stdout);
        $this->assertStringNotContainsString('log failed',$stdout);
        $this->assertStringContainsString('error outlet log failed',$log);
        $this->assertStringContainsString('log failed',$log);
    }

    /**
     * 测试无响应对象时错误页兜底为 500
     * @return void
     */
    public function testErrorPageFallsBackTo500Status(): void {
        list($status,$stdout,$stderr)=$this->runFixture(
            __DIR__.'/fixtures/error_status_fallback.php'
        );
        $this->assertSame(0,$status,$stderr);
        $this->assertStringContainsString('发生错误',$stdout);
        $this->assertStringContainsString('|STATUS|500',$stdout);
    }

    /**
     * 测试带状态码的异常使用异常自身状态码
     * @return void
     */
    public function testHttpStatusExceptionSetsResponseStatus(): void {
        list($status,$stdout,$stderr)=$this->runFixture(
            __DIR__.'/fixtures/error_http_status_exception.php'
        );
        $this->assertSame(0,$status,$stderr);
        $this->assertStringContainsString('|STATUS|400',$stdout);
    }

    /**
     * 测试 4xx 预期异常输出简短正文
     *
     * @return void
     */
    public function testExpectedHttpExceptionRendersConciseBody(): void {
        list($status,$stdout,$stderr)=$this->runFixture(
            __DIR__.'/fixtures/error_http_exception_body.php'
        );
        $this->assertSame(0,$status,$stderr);
        $this->assertStringContainsString('missing record',$stdout);
        $this->assertStringNotContainsString('发生错误',$stdout);
        $this->assertStringContainsString('|STATUS|404',$stdout);
    }

    /**
     * 测试 5xx 带状态码异常仍渲染错误页
     *
     * @return void
     */
    public function testServerHttpExceptionStillRendersErrorPage(): void {
        list($status,$stdout,$stderr)=$this->runFixture(
            __DIR__.'/fixtures/error_http_exception_page.php'
        );
        $this->assertSame(0,$status,$stderr);
        $this->assertStringContainsString('发生错误',$stdout);
        $this->assertStringContainsString('|STATUS|500',$stdout);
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
     * 测试注册前 error_reporting 为 0 时普通警告仍会被收集
     * @return void
     */
    public function testRegisterCollectsWarningsWhenReportingWasZero(): void {
        list($status,$stdout,$stderr)=$this->runFixture(
            __DIR__.'/fixtures/register_warning.php'
        );
        $this->assertSame(0,$status,$stderr);
        $this->assertStringContainsString('registered warning',$stdout);
    }

    /**
     * 测试错误出口使用请求级响应
     * @return void
     */
    public function testErrorOutletUsesRequestResponse(): void {
        $marker=tempnam(sys_get_temp_dir(),'error_response_scope_');
        try {
            list($status,,$stderr)=$this->runFixture(
                __DIR__.'/fixtures/error_response_scope.php',
                array($marker)
            );
            $this->assertSame(0,$status,$stderr);
            $this->assertSame("request\n",(string)file_get_contents($marker));
        } finally {
            if(is_file($marker))
                unlink($marker);
        }
    }

    /**
     * 测试容器不可用时的内置错误页(不依赖容器与配置)
     * @return void
     */
    public function testRenderErrorsWithoutContainer(): void {
        Error::setContainer(null);
        self::setErrors(array(self::error('测试错误信息')));
        $html=self::renderErrors();
        $this->assertStringContainsString('发生错误',$html);
        $this->assertStringContainsString('测试错误信息',$html);
    }

    /**
     * 测试引导期未完成时的进程级错误出口
     *
     * - 独立进程模拟 `Main::init()` 早期抛异常(错误处理器已注册, 容器/配置尚未完成)
     * - 必须输出内置最小错误页, 并写出 `[AdminService]` 回落日志
     * @return void
     */
    public function testBootFailureUsesMinimalPageAndFallbackLog(): void {
        $script=__DIR__.'/fixtures/boot_error.php';
        $log_file=tempnam(sys_get_temp_dir(),'boot_error_log_');
        try {
            $process=proc_open(array(PHP_BINARY,'-d','display_errors=0',$script,$log_file),array(
                1=>array('pipe','w'),
                2=>array('pipe','w')
            ),$pipes);
            $this->assertTrue(is_resource($process),'无法启动子进程');
            $stdout=(string)stream_get_contents($pipes[1]);
            $stderr=(string)stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $status=proc_close($process);
            $log=(string)file_get_contents($log_file);
            $this->assertSame(0,$status,'错误出口应以正常退出码结束: '.$stderr);
            $this->assertStringContainsString('发生错误',$stdout);
            $this->assertStringContainsString('引导前错误',$stdout);
            $this->assertStringContainsString('[AdminService]',$log);
            $this->assertStringContainsString('引导前错误',$log);
        } finally {
            if(is_file($log_file))
                unlink($log_file);
        }
    }

    /**
     * 测试调试模式错误页展示异常类与 previous 异常链
     *
     * @return void
     */
    public function testDebugErrorPageShowsExceptionClassAndPreviousChain(): void {
        $configs=Config::all();
        $configs['app']['debug']=true;
        set_config($configs);
        $container=new Container();
        $container->alias(\base\View::class,\AdminService\View::class);
        $container->instance(LogInterface::class,new LogStub());
        Error::setContainer($container);
        Error::setInitialized(true);
        Error::reset();
        try {
            $exception=new Exception('outer failure',0,array('detail'=>'value'),new \RuntimeException('inner cause'));
            $result=Error::renderRequestResponse($exception,$container);
        } finally {
            Error::reset();
            Error::setInitialized(false);
            load_test_config();
        }
        $this->assertSame(500,$result['status']);
        $this->assertStringContainsString(Exception::class,$result['body']);
        $this->assertStringContainsString('outer failure',$result['body']);
        $this->assertStringContainsString(\RuntimeException::class,$result['body']);
        $this->assertStringContainsString('inner cause',$result['body']);
        $this->assertStringContainsString('来源异常 #1',$result['body']);
        $this->assertStringContainsString('堆栈跟踪',$result['body']);
    }

    /**
     * 测试错误模板缺失时调试模式仍用内置模板展示异常链
     *
     * @return void
     */
    public function testDebugErrorPageFallsBackToDefaultTemplateWithChain(): void {
        $configs=Config::all();
        $configs['app']['debug']=true;
        $configs['app']['error_template']='/nonexistent-error-template';
        set_config($configs);
        $container=new Container();
        $container->alias(\base\View::class,\AdminService\View::class);
        $container->instance(LogInterface::class,new LogStub());
        Error::setContainer($container);
        Error::setInitialized(true);
        Error::reset();
        try {
            $exception=new Exception('default outer',0,array(),new \RuntimeException('default inner'));
            $result=Error::renderRequestResponse($exception,$container);
        } finally {
            Error::reset();
            Error::setInitialized(false);
            load_test_config();
        }
        $this->assertSame(500,$result['status']);
        $this->assertStringContainsString(Exception::class,$result['body']);
        $this->assertStringContainsString('default outer',$result['body']);
        $this->assertStringContainsString(\RuntimeException::class,$result['body']);
        $this->assertStringContainsString('default inner',$result['body']);
    }

    /**
     * 测试无容器时调试最小错误页展示异常类、previous 链与当前堆栈
     *
     * @return void
     */
    public function testMinimalDebugErrorPageShowsClassChainAndStack(): void {
        $configs=Config::all();
        $configs['app']['debug']=true;
        set_config($configs);
        $log=tempnam(sys_get_temp_dir(),'error_minimal_');
        $old_log=ini_set('error_log',$log);
        Error::reset();
        Error::setContainer(null);
        Error::setInitialized(false);
        try {
            $exception=new Exception('minimal outer',0,array(),new \RuntimeException('minimal inner'));
            $result=Error::renderRequestResponse($exception,null);
        } finally {
            Error::reset();
            Error::setContainer(null);
            if($old_log!==false)
                ini_set('error_log',$old_log);
            if(is_file($log))
                unlink($log);
            load_test_config();
        }
        $this->assertSame(500,$result['status']);
        $this->assertStringContainsString(Exception::class,$result['body']);
        $this->assertStringContainsString('minimal outer',$result['body']);
        $this->assertStringContainsString(\RuntimeException::class,$result['body']);
        $this->assertStringContainsString('minimal inner',$result['body']);
        $this->assertStringContainsString('错误文件',$result['body']);
        $this->assertStringContainsString('错误行号',$result['body']);
        $this->assertStringContainsString('堆栈跟踪',$result['body']);
        $this->assertStringContainsString('来源异常 #1',$result['body']);
    }

    /**
     * 测试非调试错误页隐藏异常类与 previous 异常链
     *
     * @return void
     */
    public function testProductionErrorPageHidesExceptionClassAndPreviousChain(): void {
        $container=new Container();
        $container->alias(\base\View::class,\AdminService\View::class);
        $container->instance(LogInterface::class,new LogStub());
        Error::setInitialized(true);
        try {
            $exception=new Exception('production-safe message',0,array(),new \RuntimeException('secret-inner-cause'));
            $result=Error::renderRequestResponse($exception,$container);
        } finally {
            Error::reset();
            Error::setInitialized(false);
        }
        $this->assertSame(500,$result['status']);
        $this->assertStringContainsString('production-safe message',$result['body']);
        $this->assertStringNotContainsString(Exception::class,$result['body']);
        $this->assertStringNotContainsString('secret-inner-cause',$result['body']);
        $this->assertStringNotContainsString('来源异常',$result['body']);
    }

    /**
     * 测试回落日志包含异常类、data 与 previous 异常链
     *
     * @return void
     */
    public function testFallbackLogContainsExceptionClassAndPreviousChain(): void {
        $log=tempnam(sys_get_temp_dir(),'error_chain_');
        $old_log=ini_set('error_log',$log);
        Error::reset();
        Error::setContainer(null);
        Error::setInitialized(false);
        try {
            $exception=new Exception('outer fallback',0,array('context_key'=>'context_value'),new \RuntimeException('inner fallback'));
            $result=Error::renderRequestResponse($exception,null);
            $logged=(string)file_get_contents($log);
            $errors=Error::getErrors();
        } finally {
            Error::reset();
            if($old_log!==false)
                ini_set('error_log',$old_log);
            if(is_file($log))
                unlink($log);
        }
        $this->assertSame(500,$result['status']);
        $this->assertCollectedExceptionChain($errors);
        $this->assertStringContainsString(Exception::class,$logged);
        $this->assertStringContainsString('outer fallback',$logged);
        $this->assertStringContainsString(\RuntimeException::class,$logged);
        $this->assertStringContainsString('inner fallback',$logged);
        $this->assertStringContainsString('Previous Exceptions',$logged);
        $this->assertStringContainsString('context_value',$logged);
    }

    /**
     * 断言收集的异常记录保存类名与 previous 链
     *
     * @param array<int,array<string,mixed>> $errors 错误记录
     * @return void
     */
    private function assertCollectedExceptionChain(array $errors): void {
        $this->assertCount(1,$errors);
        $this->assertSame(Exception::class,$errors[0]['exception_class']??null);
        $this->assertSame('context_value',$errors[0]['data']['context_key']??null);
        $this->assertSame(\RuntimeException::class,$errors[0]['exception_chain'][1]['class']??null);
        $this->assertSame('inner fallback',$errors[0]['exception_chain'][1]['message']??null);
    }

    /**
     * 测试容器可用时经视图服务渲染错误页(配置里的 error_template)
     * @return void
     */
    public function testRenderErrorsWithContainer(): void {
        Error::setContainer(new Container());
        self::setErrors(array(self::error('经模板渲染的错误')));
        $html=self::renderErrors();
        $this->assertStringContainsString('经模板渲染的错误',$html);
    }

    /**
     * 调试模式下响应自身渲染失败时，错误页仍须输出
     *
     * @return void
     */
    public function testRenderErrorsSurvivesDebugResponseRenderFailure(): void {
        $configs=Config::all();
        $configs['app']['debug']=true;
        set_config($configs);
        $container=new Container();
        $container->alias(\base\Response::class,\AdminService\Response::class);
        $container->alias(\base\View::class,\AdminService\View::class);
        $response=new \AdminService\Response(new \AdminService\Config\Repository(array(
            'response'=>array('default'=>array('type'=>array(
                'text/html'=>array('class'=>FailingResponseProcessor::class)
            )))
        )));
        $response->body('body');
        $container->instance(\AdminService\Response::class,$response);
        Error::setContainer($container);
        Error::setInitialized(true);
        self::setErrors(array(self::error('响应渲染失败时仍要输出错误页')));
        try {
            $html=self::renderErrors();
        } finally {
            Error::setInitialized(false);
            load_test_config();
        }
        $this->assertStringContainsString('响应渲染失败时仍要输出错误页',$html);
    }

    /**
     * 造一条错误记录
     *
     * @param string $message 错误消息
     * @return array<string,mixed>
     */
    private static function error(string $message): array {
        // 与 handleError() / handleException() 写入的记录同形
        return array(
            'type'=>E_WARNING,
            'message'=>$message,
            'file'=>__FILE__,
            'line'=>__LINE__,
            'is_fatal'=>false,
            'stack_trace'=>'',
            'is_exception'=>false
        );
    }

    /**
     * 写入错误收集区(受保护静态属性)
     *
     * @param array<mixed> $errors 错误列表
     * @return void
     */
    private static function setErrors(array $errors): void {
        Error::reset();
        Error::beginRequest();
        $previous=error_reporting(E_ALL);
        try {
            foreach($errors as $error)
                Error::handleError(
                    (int)$error['type'],
                    (string)$error['message'],
                    (string)$error['file'],
                    (int)$error['line']
                );
        } finally {
            error_reporting($previous);
        }
    }

    /**
     * 调用错误页渲染(私有静态方法)
     *
     * @return string
     */
    private static function renderErrors(): string {
        $method=new ReflectionMethod(Error::class,'renderErrors');
        $method->setAccessible(true);
        return (string)$method->invoke(null);
    }

}

/**
 * 调试错误页用例：响应处理器固定抛错
 */
final class FailingResponseProcessor extends \base\AbstractResponseProcessor {

    /**
     * @return void
     */
    public function handle(): void {
        throw new \RuntimeException('response render failed');
    }

}
