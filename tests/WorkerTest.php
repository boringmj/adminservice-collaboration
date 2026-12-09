<?php

namespace Tests;

use PHPUnit\Framework\TestCase;

use AdminService\App;
use AdminService\Application;
use AdminService\Config;
use AdminService\Config\Repository;
use AdminService\Container;
use AdminService\ContextStorage;
use AdminService\Error;
use AdminService\Exception;
use AdminService\Http\NotFoundException;
use AdminService\NativeSession;
use AdminService\RequestContext;
use AdminService\Response;
use AdminService\Worker\RequestFactory;
use AdminService\Worker\Worker;
use AdminService\Worker\WorkerResponse;
use base\AbstractInputProcessor;
use base\AbstractSession;
use base\Controller;
use base\Database\Connection\PdoConnectionManager;
use base\Database\Connection\PdoConnectionPool;
use base\Database\Connection\PdoConnectionSession;
use base\Database\Db;
use base\Database\Sql\Compiler\MysqlCompiler;
use base\Database\Sql\Dialect\MysqlDialect;
use Fiber;
use ReflectionProperty;
use RuntimeException;
use Tests\Fixtures\FakePdo;
use Tests\Fixtures\InitThrowingNotFoundSession;
use Tests\Fixtures\InitThrowingSession;
use Tests\Fixtures\RenderProbeController;
use Tests\Fixtures\RenderScopeProcessor;
use Tests\Fixtures\StreamProbeController;
use Tests\Fixtures\ThrowingHasInstanceContainer;
use Tests\Fixtures\ThrowingSession;
use Tests\Fixtures\WarmProbeController;

use function AdminService\env_reset;
use function class_exists;
use function dirname;
use function file_get_contents;
use function file_put_contents;
use function is_dir;
use function is_file;
use function json_decode;
use function mkdir;
use function rmdir;
use function sys_get_temp_dir;
use function tempnam;
use function uniqid;
use function unlink;

use const PHP_EOL;

/**
 * 常驻 worker 核心测试
 */
class WorkerTest extends TestCase {

    /**
     * 测试: worker 配置的 env 布尔语义与请求包上限默认值
     *
     * - 引号 `"false"` 是字符串, 必须按布尔假值处理, 不能当成真值开启压缩
     * - `package_max_length` 默认值与请求上传上限(100 MiB)对齐
     *
     * @return void
     */
    public function testWorkerConfigEnvSemantics(): void {
        $env_file=tempnam(sys_get_temp_dir(),'worker_env_');
        file_put_contents($env_file,'WORKER_COMPRESSION="false"'.PHP_EOL);
        $old_env=getenv('ADMINSERVICE_TEST_ENV_FILE');
        putenv('ADMINSERVICE_TEST_ENV_FILE='.$env_file);
        try {
            env_reset();
            $config=require dirname(__DIR__).'/AdminService/config/worker.php';
            $this->assertFalse($config['compression'],'引号 false 应按布尔假值处理');
            $this->assertSame(104857600,$config['package_max_length'],'默认包上限应与请求上传上限对齐');
        } finally {
            putenv('ADMINSERVICE_TEST_ENV_FILE');
            if($old_env!==false)
                putenv('ADMINSERVICE_TEST_ENV_FILE='.$old_env);
            env_reset();
            if(is_file($env_file))
                unlink($env_file);
        }
    }

    /**
     * 测试: TLS 终结代理回源时按 X-Forwarded-Proto 判定 HTTPS
     *
     * @return void
     */
    public function testNormalizeServerUsesForwardedProtoForTlsTermination(): void {
        $server=RequestFactory::normalizeServer(
            array('server_port'=>8443,'request_method'=>'GET'),
            array('x-forwarded-proto'=>'https')
        );
        $this->assertSame('on',$server['HTTPS']);
        $this->assertSame('https',$server['REQUEST_SCHEME']);
    }

    /**
     * 测试: X-Forwarded-Proto 的边界处理
     *
     * - 多级代理逗号列表取第一段
     * - 显式 `HTTPS` 键优先, 不被代理头覆盖
     * - 无头且非 443 端口时维持 http
     *
     * @return void
     */
    public function testNormalizeServerHandlesForwardedProtoEdgeCases(): void {
        $server=RequestFactory::normalizeServer(
            array('server_port'=>8080),
            array('X-Forwarded-Proto'=>'HTTPS, http')
        );
        $this->assertSame('on',$server['HTTPS'],'多级代理取第一段');
        $this->assertSame('https',$server['REQUEST_SCHEME']);

        $server=RequestFactory::normalizeServer(
            array('server_port'=>8080),
            array('x-forwarded-proto'=>'http')
        );
        $this->assertArrayNotHasKey('HTTPS',$server);
        $this->assertSame('http',$server['REQUEST_SCHEME']);

        $server=RequestFactory::normalizeServer(
            array('HTTPS'=>'off'),
            array('x-forwarded-proto'=>'https')
        );
        $this->assertSame('off',$server['HTTPS'],'显式 HTTPS 键优先');
        $this->assertSame('http',$server['REQUEST_SCHEME']);

        $server=RequestFactory::normalizeServer(array('server_port'=>443),array());
        $this->assertSame('on',$server['HTTPS'],'443 端口无头仍判 https');
    }

    /**
     * 测试: 连续请求复用同一应用, 请求结束后不保留上下文
     *
     * @return void
     */
    public function testHandlesRequestsInSequence(): void {
        $old_config=Config::repository();
        $old_app=App::hasInstance()?App::getInstance():null;
        $config=Config::new(Config::all());
        $app=(new Application(new Container(),$config))->init();
        $worker=new Worker($app);
        try {
            $first=$worker->handle(RequestFactory::create('GET','/demo/index/index'));
            $this->assertSame(200,$first->status());
            $this->assertSame('Hello World!',trim($first->body()));
            $this->assertNull($app->requestContext(),'请求结束后不应保留请求上下文');

            $second=$worker->handle(RequestFactory::create('GET','/demo/index/index'));
            $this->assertSame(200,$second->status());
            $this->assertSame('Hello World!',trim($second->body()));
            $this->assertNull($app->requestContext());
        } finally {
            $worker->shutdown();
            if($old_app!==null)
                App::setInstance($old_app);
            if($old_config!==null)
                Config::setRepository($old_config);
        }
    }

    /**
     * 测试: 预热装配路由与请求作用域, 不实例化控制器
     *
     * @return void
     */
    public function testWarmBuildsRouteTableWithoutInstantiatingController(): void {
        $old_config=Config::repository();
        $old_app=App::hasInstance()?App::getInstance():null;
        $route=tempnam(sys_get_temp_dir(),'worker_warm_route_');
        $log_dir=sys_get_temp_dir().'/adminservice_worker_log_'.uniqid();
        file_put_contents($route,"<?php\nreturn function(\\AdminService\\Router\\Router \$router): void {\n"
            ."\$router->get('/warm',array(\\Tests\\Fixtures\\WarmProbeController::class,'index'));\n"
            ."};\n");
        mkdir($log_dir);
        $configs=Config::all();
        $configs['route']['files']=array($route);
        $configs['log']['path']=$log_dir;
        $configs['log']['default_file']='worker_test';
        $configs['app']['debug']=false;
        $config=Config::new($configs);
        $app=(new Application(new Container(),$config))->init();
        $worker=new Worker($app);
        $before=ContextStorage::current();
        try {
            $this->assertFalse(class_exists(WarmProbeController::class,false),'预热前处理器类不应已加载');
            $worker->warm();
            $this->assertTrue(class_exists(WarmProbeController::class,false),'预热应加载处理器类');
            $this->assertSame(0,WarmProbeController::$constructed,'预热不应实例化控制器');
            $this->assertSame($before,ContextStorage::current(),'预热不应遗留请求上下文');

            $worker->warm();
            $this->assertSame(0,WarmProbeController::$constructed,'重复预热不应实例化控制器');

            $response=$worker->handle(RequestFactory::create('GET','/warm'));
            $this->assertSame(200,$response->status());
            $this->assertSame('warm',trim($response->body()));
            $this->assertSame(1,WarmProbeController::$constructed,'首个请求才实例化控制器');
        } finally {
            $worker->shutdown();
            WarmProbeController::$constructed=0;
            if($old_app!==null)
                App::setInstance($old_app);
            if($old_config!==null)
                Config::setRepository($old_config);
            if(is_file($route))
                unlink($route);
            if(is_file($log_dir.'/worker_test.log'))
                unlink($log_dir.'/worker_test.log');
            if(is_dir($log_dir))
                rmdir($log_dir);
        }
    }

    /**
     * 测试: 流式生成器在请求收尾前执行, 能读到请求上下文
     *
     * @return void
     */
    public function testStreamProducerRunsBeforeTeardown(): void {
        $old_config=Config::repository();
        $old_app=App::hasInstance()?App::getInstance():null;
        $route=tempnam(sys_get_temp_dir(),'worker_stream_route_');
        file_put_contents($route,"<?php\nreturn function(\\AdminService\\Router\\Router \$router): void {\n"
            ."\$router->get('/stream-probe',array(\\Tests\\Fixtures\\StreamProbeController::class,'index'));\n"
            ."};\n");
        $configs=Config::all();
        $configs['route']['files']=array($route);
        $config=Config::new($configs);
        $app=(new Application(new Container(),$config))->init();
        $worker=new Worker($app);
        StreamProbeController::$calls=0;
        $context_during_stream=null;
        $scope_during_stream=array();
        StreamProbeController::$probe=static function() use($app,&$context_during_stream,&$scope_during_stream): void {
            $context_during_stream=$app->requestContext();
            $scope_during_stream=array(
                'container'=>App::getInstance(),
                'context'=>App::get(RequestContext::class),
                'session'=>App::get(AbstractSession::class),
                'config'=>Config::repository()
            );
        };
        try {
            $chunks='';
            $response=$worker->handle(RequestFactory::create('GET','/stream-probe'),static function(WorkerResponse $worker_response) use(&$chunks): void {
                $stream=$worker_response->stream();
                if($stream!==null)
                    $stream(static function(string $chunk) use(&$chunks): void {
                        $chunks.=$chunk;
                    });
            });
            $this->assertSame(200,$response->status());
            $this->assertSame(1,StreamProbeController::$calls);
            $this->assertNotNull($context_during_stream,'生成器执行时应仍保留请求上下文');
            $this->assertSame($context_during_stream->container(),$scope_during_stream['container'],'生成器应处于请求级容器作用域');
            $this->assertSame($context_during_stream,$scope_during_stream['context'],'门面应取到本请求上下文');
            $this->assertSame($context_during_stream->session(),$scope_during_stream['session'],'门面应取到本请求会话');
            $this->assertSame($context_during_stream->config(),$scope_during_stream['config'],'门面应取到请求级配置');
            $this->assertSame('probe',$chunks);
            $this->assertNull($app->requestContext());
        } finally {
            StreamProbeController::$probe=null;
            $worker->shutdown();
            if($old_app!==null)
                App::setInstance($old_app);
            if($old_config!==null)
                Config::setRepository($old_config);
            if(is_file($route))
                unlink($route);
        }
    }

    /**
     * 测试: 请求收尾异常不影响已生成的响应
     *
     * @return void
     */
    public function testTeardownFailureDoesNotAffectResponse(): void {
        $old_config=Config::repository();
        $old_app=App::hasInstance()?App::getInstance():null;
        $configs=Config::all();
        $configs['session']['class']=ThrowingSession::class;
        $config=Config::new($configs);
        $app=(new Application(new Container(),$config))->init();
        $worker=new Worker($app);
        try {
            $response=$worker->handle(RequestFactory::create('GET','/demo/index/index'));
            $this->assertSame(200,$response->status());
            $this->assertSame('Hello World!',trim($response->body()));
            $this->assertNull($app->requestContext());
        } finally {
            $worker->shutdown();
            if($old_app!==null)
                App::setInstance($old_app);
            if($old_config!==null)
                Config::setRepository($old_config);
        }
    }

    /**
     * 测试: 请求装配失败后不残留错误状态
     *
     * @return void
     */
    public function testBootFailureClearsErrorState(): void {
        $old_config=Config::repository();
        $old_app=App::hasInstance()?App::getInstance():null;
        $configs=Config::all();
        $configs['session']['class']=InitThrowingSession::class;
        $configs['session']['start']=true;
        $config=Config::new($configs);
        $app=(new Application(new Container(),$config))->init();
        $worker=new Worker($app);
        Error::reset();
        try {
            $response=$worker->handle(RequestFactory::create('GET','/demo/index/index'));
            $this->assertSame(500,$response->status());
            $headers=array_change_key_case($response->headers(),CASE_LOWER);
            $this->assertStringContainsString('text/html',(string)($headers['content-type'][0]??''));
            $this->assertSame('true',(string)($headers['is-error'][0]??''));
            $this->assertNotSame('',$response->body());
            $property=new ReflectionProperty(Error::class,'states');
            $property->setAccessible(true);
            $states=$property->getValue();
            $this->assertSame(array(),$states['main']??array(),'失败请求不应留下错误状态');
        } finally {
            $worker->shutdown();
            if($old_app!==null)
                App::setInstance($old_app);
            if($old_config!==null)
                Config::setRepository($old_config);
        }
    }

    /**
     * 测试: 请求装配阶段抛 4xx 时返回简短正文
     *
     * @return void
     */
    public function testBootFailureClientExceptionReturnsConciseResponse(): void {
        $old_config=Config::repository();
        $old_app=App::hasInstance()?App::getInstance():null;
        $log=tempnam(sys_get_temp_dir(),'worker_boot_log_');
        $old_log=ini_set('error_log',$log);
        $configs=Config::all();
        $configs['session']['class']=InitThrowingNotFoundSession::class;
        $configs['session']['start']=true;
        $config=Config::new($configs);
        $app=(new Application(new Container(),$config))->init();
        $worker=new Worker($app);
        Error::reset();
        Error::setContainer(null);
        Error::setInitialized(false);
        try {
            $response=$worker->handle(RequestFactory::create('GET','/demo/index/index'));
            $headers=array_change_key_case($response->headers(),CASE_LOWER);
            $this->assertSame(404,$response->status());
            $this->assertStringContainsString('text/plain',(string)($headers['content-type'][0]??''));
            $this->assertSame('true',(string)($headers['is-error'][0]??''));
            $this->assertSame('session not found',$response->body());
        } finally {
            $worker->shutdown();
            if($old_app!==null)
                App::setInstance($old_app);
            if($old_config!==null)
                Config::setRepository($old_config);
            if($old_log!==false)
                ini_set('error_log',$old_log);
            if(is_file($log))
                unlink($log);
        }
    }

    /**
     * 测试: 响应渲染阶段处于请求上下文内
     *
     * @return void
     */
    public function testResponseRenderingRunsInRequestContext(): void {
        $old_config=Config::repository();
        $old_app=App::hasInstance()?App::getInstance():null;
        $route=tempnam(sys_get_temp_dir(),'worker_render_route_');
        file_put_contents($route,"<?php\nreturn function(\\AdminService\\Router\\Router \$router): void {\n"
            ."\$router->get('/render-probe',array(\\Tests\\Fixtures\\RenderProbeController::class,'index'));\n"
            ."};\n");
        $configs=Config::all();
        $configs['route']['files']=array($route);
        $configs['probe']=array('render'=>'app');
        $configs['response']['default']['type']['text/html']['class']=RenderScopeProcessor::class;
        $config=Config::new($configs);
        $app=(new Application(new Container(),$config))->init();
        $worker=new Worker($app);
        RenderScopeProcessor::$marker=null;
        RenderScopeProcessor::$has_context=false;
        try {
            $response=$worker->handle(RequestFactory::create('GET','/render-probe'));
            $this->assertSame(200,$response->status());
            $this->assertTrue(RenderScopeProcessor::$has_context,'渲染阶段应存在请求上下文');
            $this->assertSame('request',RenderScopeProcessor::$marker,'渲染阶段门面应读取请求级配置');
            $this->assertSame('request',$response->body());
        } finally {
            $worker->shutdown();
            if($old_app!==null)
                App::setInstance($old_app);
            if($old_config!==null)
                Config::setRepository($old_config);
            if(is_file($route))
                unlink($route);
        }
    }

    /**
     * 测试: 未命中路由仍返回框架响应
     *
     * @return void
     */
    public function testHandlesMissingRoute(): void {
        $old_config=Config::repository();
        $old_app=App::hasInstance()?App::getInstance():null;
        $config=Config::new(Config::all());
        $app=(new Application(new Container(),$config))->init();
        $worker=new Worker($app);
        try {
            $response=$worker->handle(RequestFactory::create('GET','/missing'));
            $this->assertSame(404,$response->status());
            $this->assertNotSame('',$response->body());
        } finally {
            $worker->shutdown();
            if($old_app!==null)
                App::setInstance($old_app);
            if($old_config!==null)
                Config::setRepository($old_config);
        }
    }

    /**
     * 测试: 请求异常返回框架错误页并写入应用日志
     *
     * @return void
     */
    public function testErrorRendersFrameworkPageAndWritesLog(): void {
        $old_config=Config::repository();
        $old_app=App::hasInstance()?App::getInstance():null;
        $route=tempnam(sys_get_temp_dir(),'worker_route_');
        $log_dir=sys_get_temp_dir().'/adminservice_worker_log_'.uniqid();
        file_put_contents($route,"<?php\nreturn function(\\AdminService\\Router\\Router \$router): void {\n"
            ."\$router->get('/boom',function(): string { throw new \\RuntimeException('worker boom'); });\n"
            ."};\n");
        mkdir($log_dir);
        $configs=Config::all();
        $configs['route']['files']=array($route);
        $configs['log']['path']=$log_dir;
        $configs['log']['default_file']='worker_test';
        $configs['app']['debug']=false;
        $config=Config::new($configs);
        $app=(new Application(new Container(),$config))->init();
        $worker=new Worker($app);
        try {
            $response=$worker->handle(RequestFactory::create('GET','/boom'));
            $headers=array_change_key_case($response->headers(),CASE_LOWER);
            $this->assertSame(500,$response->status());
            $this->assertStringContainsString('text/html',(string)($headers['content-type'][0]??''));
            $this->assertSame('true',(string)($headers['is-error'][0]??''));
            $this->assertStringContainsString('发生错误',$response->body());
            $this->assertStringContainsString('worker boom',$response->body());

            $log=(string)file_get_contents($log_dir.'/worker_test.log');
            $this->assertStringContainsString('worker boom',$log);
        } finally {
            $worker->shutdown();
            if($old_app!==null)
                App::setInstance($old_app);
            if($old_config!==null)
                Config::setRepository($old_config);
            if(is_file($route))
                unlink($route);
            if(is_file($log_dir.'/worker_test.log'))
                unlink($log_dir.'/worker_test.log');
            if(is_dir($log_dir))
                rmdir($log_dir);
        }
    }

    /**
     * 测试: 4xx 预期异常返回简短正文
     *
     * @return void
     */
    public function testClientExceptionReturnsConciseResponse(): void {
        $old_config=Config::repository();
        $old_app=App::hasInstance()?App::getInstance():null;
        $route=tempnam(sys_get_temp_dir(),'worker_route_');
        $log_dir=sys_get_temp_dir().'/adminservice_worker_log_'.uniqid();
        file_put_contents($route,"<?php\nreturn function(\\AdminService\\Router\\Router \$router): void {\n"
            ."\$router->get('/not-found',function(): string { throw new \\AdminService\\Http\\NotFoundException('no such user'); });\n"
            ."\$router->get('/wrong-method',function(): string { throw \\AdminService\\Http\\MethodNotAllowedException::forAllowed(array('GET','PUT')); });\n"
            ."};\n");
        mkdir($log_dir);
        $configs=Config::all();
        $configs['route']['files']=array($route);
        $configs['log']['path']=$log_dir;
        $configs['log']['default_file']='worker_test';
        $configs['app']['debug']=false;
        $config=Config::new($configs);
        $app=(new Application(new Container(),$config))->init();
        $worker=new Worker($app);
        try {
            $response=$worker->handle(RequestFactory::create('GET','/not-found'));
            $headers=array_change_key_case($response->headers(),CASE_LOWER);
            $this->assertSame(404,$response->status());
            $this->assertStringContainsString('text/plain',(string)($headers['content-type'][0]??''));
            $this->assertSame('true',(string)($headers['is-error'][0]??''));
            $this->assertSame('no such user',$response->body());
            $this->assertStringNotContainsString('发生错误',$response->body());

            $json=$worker->handle(RequestFactory::create('GET','/not-found',array('Accept'=>'application/json')));
            $json_headers=array_change_key_case($json->headers(),CASE_LOWER);
            $this->assertSame(404,$json->status());
            $this->assertStringContainsString('application/json',(string)($json_headers['content-type'][0]??''));
            $this->assertSame(
                array('error'=>array('status'=>404,'message'=>'no such user')),
                json_decode($json->body(),true)
            );

            $method=$worker->handle(RequestFactory::create('GET','/wrong-method'));
            $method_headers=array_change_key_case($method->headers(),CASE_LOWER);
            $this->assertSame(405,$method->status());
            $this->assertSame('GET, PUT',(string)($method_headers['allow'][0]??''));

            $log=(string)file_get_contents($log_dir.'/worker_test.log');
            $this->assertStringContainsString('no such user',$log);
            $this->assertStringContainsString('HTTP 404',$log);
        } finally {
            $worker->shutdown();
            if($old_app!==null)
                App::setInstance($old_app);
            if($old_config!==null)
                Config::setRepository($old_config);
            if(is_file($route))
                unlink($route);
            if(is_file($log_dir.'/worker_test.log'))
                unlink($log_dir.'/worker_test.log');
            if(is_dir($log_dir))
                rmdir($log_dir);
        }
    }

    /**
     * 测试: 状态解析自身抛错时仍返回错误响应并完成收尾
     *
     * - 异常分支里解析 HTTP 状态失败不能让异常逃出 `handle()`, 收尾与日志出口照常执行
     *
     * @return void
     */
    public function testStatusResolutionFailureStillReturnsErrorResponse(): void {
        $old_config=Config::repository();
        $old_app=App::hasInstance()?App::getInstance():null;
        $log=tempnam(sys_get_temp_dir(),'worker_status_log_');
        $old_log=ini_set('error_log',$log);
        $route=tempnam(sys_get_temp_dir(),'worker_status_route_');
        file_put_contents($route,"<?php\nreturn function(\\AdminService\\Router\\Router \$router): void {\n"
            ."\$router->get('/status-boom',function(): string {\n"
            ."\\Tests\\Fixtures\\ThrowingHasInstanceContainer::\$armed=true;\n"
            ."throw new \\RuntimeException('route boom');\n"
            ."});\n"
            ."};\n");
        $configs=Config::all();
        $configs['route']['files']=array($route);
        $configs['app']['debug']=false;
        $config=Config::new($configs);
        $app=(new Application(new ThrowingHasInstanceContainer(new Container()),$config))->init();
        $worker=new Worker($app);
        Error::reset();
        Error::setContainer(null);
        Error::setInitialized(false);
        try {
            $response=$worker->handle(RequestFactory::create('GET','/status-boom'));
            $this->assertSame(500,$response->status());
            $this->assertSame('Internal Server Error',$response->body());
            $error_log=(string)file_get_contents($log);
            $this->assertStringContainsString('route boom',$error_log);
            $this->assertStringContainsString('container hasInstance failed',$error_log);
        } finally {
            ThrowingHasInstanceContainer::$armed=false;
            $worker->shutdown();
            if($old_app!==null)
                App::setInstance($old_app);
            if($old_config!==null)
                Config::setRepository($old_config);
            if($old_log!==false)
                ini_set('error_log',$old_log);
            if(is_file($log))
                unlink($log);
            if(is_file($route))
                unlink($route);
        }
    }

    /**
     * 测试: 协程交错时异常请求使用自己的上下文, 不污染另一请求
     *
     * @return void
     */
    public function testInterleavedRequestErrorKeepsOwnContext(): void {
        $old_config=Config::repository();
        $old_app=App::hasInstance()?App::getInstance():null;
        $route=tempnam(sys_get_temp_dir(),'worker_interleave_route_');
        $log_dir=sys_get_temp_dir().'/adminservice_worker_interleave_'.uniqid();
        file_put_contents($route,"<?php\nreturn function(\\AdminService\\Router\\Router \$router): void {\n"
            ."\$router->get('/slow',function(): string { \\Fiber::suspend(); throw new \\RuntimeException('slow boom'); });\n"
            ."\$router->get('/fast',function(): string { \\Tests\\WorkerContextProbe::\$fast_response=\\AdminService\\App::get(\\AdminService\\Response::class); \\Fiber::suspend(); return 'fast-ok'; });\n"
            ."};\n");
        mkdir($log_dir);
        $configs=Config::all();
        $configs['route']['files']=array($route);
        $configs['log']['path']=$log_dir;
        $configs['log']['default_file']='worker_interleave';
        $configs['app']['debug']=false;
        $config=Config::new($configs);
        $app=(new Application(new Container(),$config))->init();
        $worker=new Worker($app);
        WorkerContextProbe::$fast_response=null;
        try {
            $slow=new Fiber(fn(): mixed => $worker->handle(RequestFactory::create('GET','/slow')));
            $fast=new Fiber(fn(): mixed => $worker->handle(RequestFactory::create('GET','/fast')));
            $slow->start();
            $fast->start();
            $slow->resume();
            $slow_response=$slow->getReturn();
            $fast->resume();
            $fast_response=$fast->getReturn();

            $this->assertInstanceOf(WorkerResponse::class,$slow_response);
            $this->assertInstanceOf(WorkerResponse::class,$fast_response);
            $this->assertSame(500,$slow_response->status());
            $this->assertStringContainsString('slow boom',$slow_response->body());
            $this->assertStringContainsString('发生错误',$slow_response->body());
            $this->assertSame(200,$fast_response->status());
            $this->assertSame('fast-ok',trim($fast_response->body()));
            $this->assertSame(200,WorkerContextProbe::$fast_response?->status());
            $this->assertSame('fast-ok',WorkerContextProbe::$fast_response?->rendered());
        } finally {
            $worker->shutdown();
            WorkerContextProbe::$fast_response=null;
            if($old_app!==null)
                App::setInstance($old_app);
            if($old_config!==null)
                Config::setRepository($old_config);
            if(is_file($route))
                unlink($route);
            if(is_file($log_dir.'/worker_interleave.log'))
                unlink($log_dir.'/worker_interleave.log');
            if(is_dir($log_dir))
                rmdir($log_dir);
        }
    }

    /**
     * 测试: 失败请求同样落盘容器元数据
     *
     * @return void
     */
    public function testFailedRequestFlushesContainerMetadata(): void {
        $old_config=Config::repository();
        $old_app=App::hasInstance()?App::getInstance():null;
        $route=tempnam(sys_get_temp_dir(),'worker_meta_route_');
        file_put_contents($route,"<?php\nreturn function(\\AdminService\\Router\\Router \$router): void {\n"
            ."\$router->get('/boom',function(): string { throw new \\RuntimeException('meta boom'); });\n"
            ."};\n");
        $log_dir=sys_get_temp_dir().'/adminservice_worker_meta_'.uniqid();
        mkdir($log_dir);
        $configs=Config::all();
        $configs['route']['files']=array($route);
        $configs['log']['path']=$log_dir;
        $configs['log']['default_file']='worker_meta';
        $configs['app']['debug']=false;
        $config=Config::new($configs);
        $app=(new Application(new Container(),$config))->init();
        $worker=new Worker($app);
        try {
            $metadata_property=new ReflectionProperty(Container::class,'metadata');
            $metadata_property->setAccessible(true);
            $metadata=$metadata_property->getValue($app->container());
            $dirty_property=new ReflectionProperty($metadata,'dirty');
            $dirty_property->setAccessible(true);
            $dirty_property->setValue($metadata,true);

            $response=$worker->handle(RequestFactory::create('GET','/boom'));
            $this->assertSame(500,$response->status());
            $this->assertFalse($dirty_property->getValue($metadata),'失败请求应落盘容器元数据');
        } finally {
            $worker->shutdown();
            if($old_app!==null)
                App::setInstance($old_app);
            if($old_config!==null)
                Config::setRepository($old_config);
            if(is_file($route))
                unlink($route);
            if(is_file($log_dir.'/worker_meta.log'))
                unlink($log_dir.'/worker_meta.log');
            if(is_dir($log_dir))
                rmdir($log_dir);
        }
    }

    /**
     * 测试: worker 请求经请求容器构建, 输入解析器可依赖注入
     *
     * @return void
     */
    public function testRequestIsBuiltWithContainer(): void {
        $old_config=Config::repository();
        $old_app=App::hasInstance()?App::getInstance():null;
        $route=tempnam(sys_get_temp_dir(),'worker_input_route_');
        file_put_contents($route,"<?php\nreturn function(\\AdminService\\Router\\Router \$router): void {\n"
            ."\$router->post('/input',array(\\Tests\\WorkerInputController::class,'read'));\n"
            ."};\n");
        $configs=Config::all();
        $configs['route']['files']=array($route);
        $configs['request']['default']['input']['application/json']=WorkerDependentInput::class;
        $configs['app']['debug']=false;
        $config=Config::new($configs);
        $app=(new Application(new Container(),$config))->init();
        $worker=new Worker($app);
        try {
            $response=$worker->handle(RequestFactory::create(
                'POST',
                '/input',
                array('content-type'=>'application/json'),
                array(),
                array(),
                array(),
                '{"x":1}'
            ));
            $this->assertSame(200,$response->status());
            $this->assertStringContainsString('injected:{"x":1}',trim($response->body()));
        } finally {
            $worker->shutdown();
            if($old_app!==null)
                App::setInstance($old_app);
            if($old_config!==null)
                Config::setRepository($old_config);
            if(is_file($route))
                unlink($route);
        }
    }

    /**
     * 测试: Swoole server 数组补齐 $_SERVER 风格大写键
     *
     * @return void
     */
    public function testNormalizeServerAddsUppercaseKeys(): void {
        $server=RequestFactory::normalizeServer(array(
            'remote_addr'=>'203.0.113.9',
            'remote_port'=>54321,
            'server_port'=>443,
            'server_protocol'=>'HTTP/2',
            'request_time'=>1700000000
        ));
        $this->assertSame('203.0.113.9',$server['REMOTE_ADDR']);
        $this->assertSame(54321,$server['REMOTE_PORT']);
        $this->assertSame(443,$server['SERVER_PORT']);
        $this->assertSame('HTTP/2',$server['SERVER_PROTOCOL']);
        $this->assertSame(1700000000,$server['REQUEST_TIME']);
        $this->assertSame('on',$server['HTTPS']);
        $this->assertSame('https',$server['REQUEST_SCHEME']);

        $existing=RequestFactory::normalizeServer(array(
            'remote_addr'=>'10.0.0.1',
            'REMOTE_ADDR'=>'127.0.0.1'
        ));
        $this->assertSame('127.0.0.1',$existing['REMOTE_ADDR'],'已有大写键不得被覆盖');
    }

    /**
     * 测试: 请求结束时回滚未提交事务, 事务会话不泄漏到下一请求
     *
     * @return void
     */
    public function testRequestBoundaryReleasesOpenTransaction(): void {
        $old_config=Config::repository();
        $old_app=App::hasInstance()?App::getInstance():null;
        $route=tempnam(sys_get_temp_dir(),'worker_db_route_');
        file_put_contents($route,"<?php\nreturn function(\\AdminService\\Router\\Router \$router): void {\n"
            ."\$router->get('/db/leak',array(\\Tests\\WorkerDbController::class,'leak'));\n"
            ."};\n");
        $pdo=new FakePdo();
        $factory=static function() use($pdo): PdoConnectionSession {
            return new PdoConnectionSession($pdo,new MysqlDialect());
        };
        $db=new Db(new PdoConnectionManager(new PdoConnectionPool($factory),$factory),new MysqlCompiler());
        $instances=new ReflectionProperty(Db::class,'instances');
        $instances->setAccessible(true);
        $configs=Config::all();
        $configs['route']['files']=array($route);
        $config=Config::new($configs);
        $app=(new Application(new Container(),$config))->init();
        $worker=new Worker($app);
        WorkerDbController::$db=$db;
        $instances->setValue(null,array('worker-test'=>$db));
        try {
            $response=$worker->handle(RequestFactory::create('GET','/db/leak'));
            $this->assertSame(200,$response->status());
            $this->assertSame(array('begin','rollback'),$pdo->transactionCalls,'请求边界未回滚未提交事务');
            $this->assertNull($db->getTransactionContext(),'事务会话不得泄漏到下一请求');
        } finally {
            $worker->shutdown();
            WorkerDbController::$db=null;
            $instances->setValue(null,array());
            if($old_app!==null)
                App::setInstance($old_app);
            if($old_config!==null)
                Config::setRepository($old_config);
            if(is_file($route))
                unlink($route);
        }
    }

    /**
     * 测试: worker 拒绝原生会话
     *
     * @return void
     */
    public function testRejectsNativeSession(): void {
        $old_config=Config::repository();
        $old_app=App::hasInstance()?App::getInstance():null;
        $configs=Config::all();
        $configs['session']['class']=NativeSession::class;
        $config=Config::new($configs);
        $app=(new Application(new Container(),$config))->init();
        $worker=new Worker($app);
        try {
            $this->expectException(Exception::class);
            $worker->boot();
        } finally {
            if($old_app!==null)
                App::setInstance($old_app);
            if($old_config!==null)
                Config::setRepository($old_config);
        }
    }

}

/**
 * 协程交错用例的响应探针
 */
final class WorkerContextProbe {

    /**
     * fast 请求的响应对象
     * @var Response|null
     */
    public static ?Response $fast_response=null;

}

/**
 * 输入解析器依赖
 */
final class WorkerInputService {

    /**
     * 标记值
     *
     * @access public
     * @return string
     */
    public function value(): string {
        return 'injected';
    }

}

/**
 * 带构造依赖的输入解析器
 */
final class WorkerDependentInput extends AbstractInputProcessor {

    /**
     * 构造方法
     *
     * @access public
     * @param WorkerInputService $service 依赖
     */
    public function __construct(private WorkerInputService $service) {
    }

    /**
     * 解析输入
     *
     * @access protected
     * @param string $data 原始输入
     * @return array<string,string>
     */
    protected function handle(string $data): array {
        return array('token'=>$this->service->value().':'.$data);
    }

}

/**
 * 输入读取控制器
 */
final class WorkerInputController extends Controller {

    /**
     * 读取解析结果
     *
     * @access public
     * @return string
     */
    public function read(): string {
        return (string)$this->request->input('token');
    }

}

/**
 * 常驻 worker 数据库用例控制器
 *
 * - 在请求内开启事务但不提交, 用于验证请求边界的会话回收
 */
final class WorkerDbController {

    /**
     * 请求内使用的数据库入口(由用例注入)
     * @var Db|null
     */
    public static ?Db $db=null;

    /**
     * 开启事务并写入一行
     *
     * @access public
     * @return void
     */
    public function leak(): void {
        self::$db->beginTransaction();
        self::$db->raw('UPDATE users SET name = ?',array('leak'));
    }

}
