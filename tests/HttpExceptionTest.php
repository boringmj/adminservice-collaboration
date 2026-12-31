<?php

namespace Tests;

use PHPUnit\Framework\TestCase;

use AdminService\Application;
use AdminService\Config\Repository;
use AdminService\Container;
use AdminService\Error;
use AdminService\Exception;
use AdminService\HttpRequest;
use AdminService\Http\BadRequestException;
use AdminService\Http\ConflictException;
use AdminService\Http\ForbiddenException;
use AdminService\Http\HttpException;
use AdminService\Http\InvalidInputException;
use AdminService\Http\MethodNotAllowedException;
use AdminService\Http\NotFoundException;
use AdminService\Http\TooManyRequestsException;
use AdminService\Http\UnauthorizedException;
use AdminService\Http\UnprocessableEntityException;
use base\ConfigInterface;
use base\Request;
use Tests\Fixtures\LogStub;
use InvalidArgumentException;
use RuntimeException;

use function error_reporting;
use function ini_set;
use function is_file;
use function json_decode;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;

use const E_ALL;

/**
 * HTTP 异常与错误出口 4xx 响应测试
 */
class HttpExceptionTest extends TestCase {

    /**
     * 类初始化前加载测试配置
     *
     * @return void
     */
    public static function setUpBeforeClass(): void {
        load_test_config();
    }

    /**
     * 每个用例前复位错误状态
     *
     * @return void
     */
    protected function setUp(): void {
        Error::reset();
    }

    /**
     * 每个用例后复位错误状态与全局设置
     *
     * @return void
     */
    protected function tearDown(): void {
        Error::reset();
        Error::setContainer(null);
        Error::setInitialized(false);
        load_test_config();
    }

    /**
     * 测试: 标准异常的状态码
     *
     * @return void
     */
    public function testStandardExceptionsExposeStatusCodes(): void {
        $cases=array(
            array(new BadRequestException('bad'),400),
            array(new UnauthorizedException('auth'),401),
            array(new ForbiddenException('forbidden'),403),
            array(new NotFoundException('missing'),404),
            array(new MethodNotAllowedException('method'),405),
            array(new ConflictException('conflict'),409),
            array(new UnprocessableEntityException('invalid'),422),
            array(new TooManyRequestsException('slow down'),429)
        );
        foreach($cases as $case)
            $this->assertSame($case[1],$case[0]->statusCode());
    }

    /**
     * 测试: 405 提供 Allow 头
     *
     * @return void
     */
    public function testMethodNotAllowedProvidesAllowHeader(): void {
        $exception=MethodNotAllowedException::forAllowed(array('GET','POST'));
        $this->assertSame(405,$exception->statusCode());
        $this->assertSame('GET, POST',$exception->headers()['Allow']);
    }

    /**
     * 测试: 401 与 429 的响应头
     *
     * @return void
     */
    public function testChallengeAndRetryHeaders(): void {
        $this->assertSame('Bearer',$this->headersOf(UnauthorizedException::withChallenge('Bearer'))['WWW-Authenticate']);
        $this->assertSame('30',$this->headersOf(TooManyRequestsException::withRetryAfter(30))['Retry-After']);
    }

    /**
     * 测试: 非法状态码在构造期抛异常
     *
     * @return void
     */
    public function testInvalidStatusIsRejected(): void {
        $this->expectException(InvalidArgumentException::class);
        HttpException::withStatus(200,'ok');
    }

    /**
     * 测试: 配置映射把第三方异常转成 HTTP 状态
     *
     * @return void
     */
    public function testConfiguredExceptionMapping(): void {
        $container=$this->container(array(
            'app'=>array(
                'debug'=>false,
                'exception_status'=>array(RuntimeException::class=>404)
            )
        ));
        $this->assertSame(404,Error::statusFor(new RuntimeException('missing'),$container));
        $this->assertSame(500,Error::statusFor(new \LogicException('boom'),$container));
    }

    /**
     * 测试: 异常自身的状态码优先于配置映射
     *
     * @return void
     */
    public function testExceptionStatusWinsOverMapping(): void {
        $container=$this->container(array(
            'app'=>array(
                'debug'=>false,
                'exception_status'=>array(InvalidInputException::class=>418)
            )
        ));
        $this->assertSame(400,Error::statusFor(new InvalidInputException('bad'),$container));
    }

    /**
     * 测试: JSON 请求返回结构化 4xx 正文
     *
     * @return void
     */
    public function testHttpResponseForJsonRequest(): void {
        $container=$this->container(array('app'=>array('debug'=>false)));
        $container->instance(Request::class,new HttpRequest(array(
            'headers'=>array('Accept'=>'application/json'),
            'server'=>array()
        )));
        $response=Error::httpResponseFor(new NotFoundException('missing'),$container);
        $this->assertIsArray($response);
        $this->assertSame(404,$response['status']);
        $this->assertSame('application/json',$response['content_type']);
        $this->assertSame(
            array('error'=>array('status'=>404,'message'=>'missing')),
            json_decode($response['body'],true)
        );
    }

    /**
     * 测试: 非 JSON 请求返回纯文本正文
     *
     * @return void
     */
    public function testHttpResponseForPlainRequest(): void {
        $container=$this->container(array('app'=>array('debug'=>false)));
        $response=Error::httpResponseFor(new NotFoundException('missing'),$container);
        $this->assertIsArray($response);
        $this->assertSame('text/plain',$response['content_type']);
        $this->assertSame('missing',$response['body']);
    }

    /**
     * 测试: 非 4xx 异常不返回简短响应
     *
     * @return void
     */
    public function testNonClientExceptionHasNoHttpResponse(): void {
        $container=$this->container(array('app'=>array('debug'=>false)));
        $this->assertNull(Error::httpResponseFor(new RuntimeException('boom'),$container));
        $this->assertNull(Error::httpResponseFor(new HttpException('boom',500),$container));
    }

    /**
     * 测试: 4xx 日志按 warning 记录且不带堆栈
     *
     * @return void
     */
    public function testClientExceptionIsLoggedAsWarningWithoutStack(): void {
        $log=new class extends LogStub {

            /**
             * 记录调用
             * @var array<int,array{0:string,1:string,2:array<string,mixed>}>
             */
            public array $calls=array();

            /**
             * 警告级别
             * @param string $message 内容
             * @param array<string,mixed> $vars 变量
             * @return void
             */
            public function warning(string $message,array $vars=array()): void {
                $this->calls[]=array('warning',$message,$vars);
            }

            /**
             * 错误级别
             * @param string $message 内容
             * @param array<string,mixed> $vars 变量
             * @return void
             */
            public function error(string $message,array $vars=array()): void {
                $this->calls[]=array('error',$message,$vars);
            }
        };
        $container=$this->container(array('app'=>array('debug'=>false)));
        $container->instance(\base\LogInterface::class,$log);
        Error::setInitialized(true);
        $result=Error::renderRequestResponse(new NotFoundException('missing'),$container);
        $this->assertSame('text/plain',$result['content_type']);
        $this->assertCount(1,$log->calls);
        $this->assertSame('warning',$log->calls[0][0]);
        $this->assertStringContainsString('HTTP 404',$log->calls[0][1]);
        $this->assertSame('missing',$log->calls[0][2]['message']);
        $this->assertStringNotContainsString('Stack Trace',$log->calls[0][1]);
    }

    /**
     * 测试: 4xx 日志展示异常类但不展开 previous 链与堆栈
     *
     * @return void
     */
    public function testClientExceptionLogShowsClassWithoutPreviousChain(): void {
        $log=new class extends LogStub {

            /**
             * 记录调用
             * @var array<int,array{0:string,1:string,2:array<string,mixed>}>
             */
            public array $calls=array();

            /**
             * 警告级别
             * @param string $message 内容
             * @param array<string,mixed> $vars 变量
             * @return void
             */
            public function warning(string $message,array $vars=array()): void {
                $this->calls[]=array('warning',$message,$vars);
            }

            /**
             * 错误级别
             * @param string $message 内容
             * @param array<string,mixed> $vars 变量
             * @return void
             */
            public function error(string $message,array $vars=array()): void {
                $this->calls[]=array('error',$message,$vars);
            }
        };
        $container=$this->container(array('app'=>array('debug'=>false)));
        $container->instance(\base\LogInterface::class,$log);
        Error::setInitialized(true);
        $exception=new NotFoundException('missing',array(),0,array(),new RuntimeException('inner cause'));
        $result=Error::renderRequestResponse($exception,$container);
        $this->assertSame(404,$result['status']);
        $this->assertCount(1,$log->calls);
        $this->assertSame('warning',$log->calls[0][0]);
        $this->assertStringContainsString(NotFoundException::class,$log->calls[0][1]);
        $this->assertStringContainsString('HTTP 404',$log->calls[0][1]);
        $this->assertStringNotContainsString('Stack Trace',$log->calls[0][1]);
        $this->assertStringNotContainsString('Previous Exceptions',$log->calls[0][1]);
        $this->assertStringNotContainsString('inner cause',$log->calls[0][1]);
        $this->assertSame(NotFoundException::class,$log->calls[0][2]['exception_class']??null);
        $this->assertSame('missing',$log->calls[0][2]['message']);
    }

    /**
     * 测试: 5xx 日志展示异常类、data 与 previous 异常链
     *
     * @return void
     */
    public function testServerExceptionLogShowsPreviousChainAndData(): void {
        $log=new class extends LogStub {

            /**
             * 记录调用
             * @var array<int,array{0:string,1:string,2:array<string,mixed>}>
             */
            public array $calls=array();

            /**
             * 警告级别
             * @param string $message 内容
             * @param array<string,mixed> $vars 变量
             * @return void
             */
            public function warning(string $message,array $vars=array()): void {
                $this->calls[]=array('warning',$message,$vars);
            }

            /**
             * 错误级别
             * @param string $message 内容
             * @param array<string,mixed> $vars 变量
             * @return void
             */
            public function error(string $message,array $vars=array()): void {
                $this->calls[]=array('error',$message,$vars);
            }
        };
        $container=$this->container(array('app'=>array('debug'=>false)));
        $container->instance(\base\LogInterface::class,$log);
        Error::setInitialized(true);
        $exception=new Exception('outer failure',0,array('context_key'=>'context_value'),new RuntimeException('inner cause'));
        $result=Error::renderRequestResponse($exception,$container);
        $this->assertSame(500,$result['status']);
        $this->assertStringNotContainsString(Exception::class,$result['body']);
        $this->assertStringNotContainsString('inner cause',$result['body']);
        $this->assertCount(1,$log->calls);
        $this->assertSame('error',$log->calls[0][0]);
        $message=$log->calls[0][1];
        $this->assertStringContainsString(Exception::class,$message);
        $this->assertStringContainsString('{message}',$message);
        $this->assertSame('outer failure',$log->calls[0][2]['message']);
        $this->assertStringContainsString(RuntimeException::class,$message);
        $this->assertStringContainsString('inner cause',$message);
        $this->assertStringContainsString('Stack Trace',$message);
        $this->assertStringContainsString('Previous Exceptions',$message);
        $this->assertSame(Exception::class,$log->calls[0][2]['exception_class']??null);
        $this->assertSame('context_value',$log->calls[0][2]['data']['context_key']??null);
        $this->assertStringContainsString('Previous #1: '.RuntimeException::class.': inner cause',$message);
    }

    /**
     * 测试: 警告与 4xx 异常同时存在时仍走错误页
     *
     * @return void
     */
    public function testMixedErrorsFallBackToErrorPage(): void {
        $container=$this->container(array('app'=>array('debug'=>false)));
        $container->instance(\base\LogInterface::class,new LogStub());
        Error::setInitialized(true);
        $previous=error_reporting(E_ALL);
        try {
            Error::handleError(E_USER_WARNING,'side warning',__FILE__,1);
            $result=Error::renderRequestResponse(new NotFoundException('missing'),$container);
        } finally {
            error_reporting($previous);
        }
        $this->assertSame('text/html',$result['content_type']);
        $this->assertStringContainsString('side warning',$result['body']);
    }

    /**
     * 测试: 非法映射配置在引导期被拒绝
     *
     * @return void
     */
    public function testInvalidExceptionStatusConfigIsRejected(): void {
        $config=new Repository(array('app'=>array(
            'exception_status'=>array('Missing\\ExceptionClass'=>404)
        )));
        $this->expectException(Exception::class);
        Application::validateConfig($config);
    }

    /**
     * 测试: 未走配置缓存的 Application 初始化同样校验映射
     *
     * @return void
     */
    public function testApplicationInitValidatesExceptionStatus(): void {
        $config=new Repository(array('app'=>array(
            'exception_status'=>'not-an-array'
        )));
        $this->expectException(Exception::class);
        (new Application(null,$config))->init();
    }

    /**
     * 测试: 请求结束时补写的 4xx 仍按 warning 记录
     *
     * @return void
     */
    public function testDiscardedClientExceptionIsLoggedAsWarning(): void {
        $log=new class extends LogStub {

            /**
             * 警告次数
             * @var int
             */
            public int $warnings=0;

            /**
             * 错误次数
             * @var int
             */
            public int $errors=0;

            /**
             * 警告级别
             * @param string $message 内容
             * @param array<string,mixed> $vars 变量
             * @return void
             */
            public function warning(string $message,array $vars=array()): void {
                $this->warnings++;
                throw new RuntimeException('warn failed');
            }

            /**
             * 错误级别
             * @param string $message 内容
             * @param array<string,mixed> $vars 变量
             * @return void
             */
            public function error(string $message,array $vars=array()): void {
                $this->errors++;
            }
        };
        $container=$this->container(array('app'=>array('debug'=>false)));
        $container->instance(\base\LogInterface::class,$log);
        Error::setInitialized(true);
        $tmp=tempnam(sys_get_temp_dir(),'http_exc_log_');
        $old=ini_set('error_log',$tmp);
        try {
            Error::beginRequest($container);
            $result=Error::renderRequestResponse(new NotFoundException('missing'),$container);
            $this->assertSame(404,$result['status']);
            Error::endRequest();
            $this->assertSame(2,$log->warnings,'出口与丢弃补写都应走 warning');
            $this->assertSame(0,$log->errors);
        } finally {
            Error::reset();
            if($old!==false)
                ini_set('error_log',$old);
            if(is_file($tmp))
                unlink($tmp);
        }
    }

    /**
     * 测试: 非法响应头在构造期被拒绝
     *
     * @return void
     */
    public function testInvalidExceptionHeaderIsRejected(): void {
        $this->expectException(InvalidArgumentException::class);
        new NotFoundException('x',array('Bad:Name'=>'v'));
    }

    /**
     * 测试: 响应头值包含 CR/LF 时被拒绝
     *
     * @return void
     */
    public function testHeaderValueWithCrlfIsRejected(): void {
        $this->expectException(InvalidArgumentException::class);
        new NotFoundException('x',array('X-Test'=>"a\r\nInjected: 1"));
    }

    /**
     * 测试: 空消息使用标准状态短语
     *
     * @return void
     */
    public function testEmptyMessageUsesStatusText(): void {
        $container=$this->container(array('app'=>array('debug'=>false)));
        $result=Error::httpResponseFor(HttpException::withStatus(418),$container);
        $this->assertIsArray($result);
        $this->assertSame("I'm a teapot",$result['body']);
    }

    /**
     * 测试: X-Requested-With 请求返回 JSON 正文
     *
     * @return void
     */
    public function testAjaxRequestPrefersJson(): void {
        $container=$this->container(array('app'=>array('debug'=>false)));
        $container->instance(Request::class,new HttpRequest(array(
            'headers'=>array('X-Requested-With'=>'XMLHttpRequest'),
            'server'=>array()
        )));
        $response=Error::httpResponseFor(new NotFoundException('missing'),$container);
        $this->assertIsArray($response);
        $this->assertSame('application/json',$response['content_type']);
    }

    /**
     * 测试: 映射到 5xx 的异常仍走错误页
     *
     * @return void
     */
    public function testMappedServerExceptionUsesErrorPage(): void {
        $container=$this->container(array('app'=>array(
            'debug'=>false,
            'exception_status'=>array(RuntimeException::class=>503)
        )));
        $container->instance(\base\LogInterface::class,new LogStub());
        Error::setInitialized(true);
        $result=Error::renderRequestResponse(new RuntimeException('busy'),$container);
        $this->assertSame(503,$result['status']);
        $this->assertSame('text/html',$result['content_type']);
        $this->assertStringContainsString('busy',$result['body']);
    }

    /**
     * 测试: 5xx 异常提供的响应头同样返回
     *
     * @return void
     */
    public function testServerExceptionHeadersAreReturned(): void {
        $container=$this->container(array('app'=>array('debug'=>false)));
        $container->instance(\base\LogInterface::class,new LogStub());
        Error::setInitialized(true);
        $result=Error::renderRequestResponse(
            new HttpException('busy',503,array('Retry-After'=>'30')),
            $container
        );
        $this->assertSame('30',$result['headers']['Retry-After']);
    }

    /**
     * 取异常的响应头
     *
     * @param HttpException $exception 异常
     * @return array<string,string|array<string>>
     */
    private function headersOf(HttpException $exception): array {
        return $exception->headers();
    }

    /**
     * 构造带配置的容器
     *
     * @param array<string,mixed> $config 配置
     * @return Container
     */
    private function container(array $config): Container {
        $container=new Container();
        $container->instance(ConfigInterface::class,new Repository($config));
        return $container;
    }

}
