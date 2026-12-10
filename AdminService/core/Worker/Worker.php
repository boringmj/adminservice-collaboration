<?php

namespace AdminService\Worker;

use AdminService\Application;
use AdminService\ArraySession;
use AdminService\Config\Bootstrapper;
use AdminService\ContextStorage;
use AdminService\Error;
use AdminService\Exception;
use AdminService\HttpRequest;
use AdminService\Log;
use AdminService\NativeSession;
use AdminService\Pipeline;
use AdminService\RequestContext;
use AdminService\Response;
use AdminService\Router\Router;
use AdminService\Router\RouterFactory;
use base\Container as ContainerContract;
use base\Database\Db as BaseDb;
use base\Orm\Model;
use base\Request;
use Throwable;

use function class_exists;
use function error_log;
use function get_class;
use function is_a;
use function is_array;
use function is_string;

/**
 * 常驻 worker
 *
 * - 启动一次应用, 顺序复用请求级作用域
 * - 不注册 `Error` 的关停出口; 每个请求结束时显式释放
 *
 * @access public
 * @package AdminService\Worker
 * @version 1.1.0
 */
final class Worker {

    /**
     * 应用
     * @var Application|null
     */
    private ?Application $application=null;

    /**
     * 引导器(未注入应用时使用)
     * @var Bootstrapper|null
     */
    private ?Bootstrapper $bootstrapper=null;

    /**
     * 是否已完成启动检查
     * @var bool
     */
    private bool $booted=false;

    /**
     * 构造方法
     *
     * @access public
     * @param Application|null $application 已启动的应用(null = 新建引导器)
     * @param Bootstrapper|null $bootstrapper 引导器(null = 新建)
     */
    public function __construct(?Application $application=null,?Bootstrapper $bootstrapper=null) {
        $this->application=$application;
        $this->bootstrapper=$bootstrapper;
    }

    /**
     * 启动应用
     *
     * @access public
     * @return Application
     * @throws Exception 会话驱动不可用
     */
    public function boot(): Application {
        if($this->application===null) {
            $this->bootstrapper??=new Bootstrapper();
            $this->application=$this->bootstrapper->boot();
        }
        if(!$this->booted) {
            $this->assertSessionDriver($this->application);
            // 错误页与日志出口需要应用级容器; 不注册 PHP 处理器, 避免并发请求共享错误收集
            Error::setContainer($this->application->container());
            Error::setInitialized(true);
            $this->booted=true;
        }
        return $this->application;
    }

    /**
     * 预热进程
     *
     * - 装配路由表并加载处理器 / 中间件类; 不实例化控制器, 避免用户构造器副作用
     * - 用空回调走一次请求作用域, 提前装配请求级对象
     * - 失败向上抛出, 由驱动记录; 首个请求仍会再次尝试 boot()
     *
     * @access public
     * @return void
     * @throws Throwable
     */
    public function warm(): void {
        $app=$this->boot();
        $router=$this->warmRouter($app);
        foreach($router->getRoutes() as $route) {
            self::loadHandler($route->getHandler());
            foreach($route->getMiddlewares() as $middleware)
                self::loadMiddleware($middleware);
            $controller_middlewares=$route->getCompiledControllerMiddlewares();
            if(is_array($controller_middlewares))
                foreach($controller_middlewares as $middleware)
                    self::loadMiddleware($middleware);
        }
        foreach(Pipeline::normalize($app->config()->get('middlewares.request',array())) as $entry)
            self::loadMiddleware($entry['middleware']);
        $sources=RequestFactory::create('GET','/')->sources();
        try {
            $context=$app->handle(
                static fn(ContainerContract $container): RequestContext => $container->get(RequestContext::class),
                true,
                static fn(ContainerContract $container): HttpRequest => $container->build(HttpRequest::class,sources:$sources)
            );
            if($context instanceof RequestContext)
                $app->endRequest($context);
        } catch(Throwable $e) {
            // 预热异常可能留下未结束的请求态; 首个请求不能继承
            Error::resetRequestStates();
            try {
                Log::flush();
            } catch(Throwable $log_failure) {
                error_log('Worker warm-up log flush failed: '.$log_failure->getMessage());
            }
            throw $e;
        }
    }

    /**
     * 装配应用级路由表
     *
     * @access private
     * @param Application $app 应用
     * @return Router
     * @throws Exception
     */
    private function warmRouter(Application $app): Router {
        $container=$app->container();
        if(!$container->hasInstance(RouterFactory::class))
            $container->instance(RouterFactory::class,new RouterFactory());
        return $container->get(RouterFactory::class)->get($app->config());
    }

    /**
     * 加载处理器类
     *
     * @access private
     * @param mixed $handler 处理器(类名 / [类名, 方法] / 对象 / 闭包)
     * @return void
     */
    private static function loadHandler(mixed $handler): void {
        if(is_string($handler))
            class_exists($handler);
        elseif(is_array($handler)&&isset($handler[0])&&is_string($handler[0]))
            class_exists($handler[0]);
    }

    /**
     * 加载中间件类
     *
     * @access private
     * @param mixed $middleware 中间件(类名或实例)
     * @return void
     */
    private static function loadMiddleware(mixed $middleware): void {
        if(is_string($middleware))
            class_exists($middleware);
    }

    /**
     * 处理一个请求
     *
     * - 渲染与写出在请求收尾前、请求上下文作用域内执行, 响应处理器与流式生成器可读取请求级对象
     *
     * @access public
     * @param WorkerRequest $request 请求
     * @param (callable(WorkerResponse):void)|null $emit 响应写出回调(null = 只返回, 由调用方写出)
     * @return WorkerResponse
     */
    public function handle(WorkerRequest $request,?callable $emit=null): WorkerResponse {
        $app=$this->boot();
        // 请求上下文在闭包内捕获: 异常路径不能从进程级最近上下文取, 协程交错时会拿到别的请求
        $context=null;
        $sources=$request->sources();
        $factory=static function(ContainerContract $container) use($sources): HttpRequest {
            return $container->build(HttpRequest::class,sources:$sources);
        };
        try {
            // 异常路径也要拿到本请求上下文: 只能在此捕获, 不能从进程级最近上下文取
            $app->handle(function(ContainerContract $container) use($app,&$context): RequestContext {
                $context=$container->get(RequestContext::class);
                return $app->runRequest($container);
            },true,$factory);
            if(!$context instanceof RequestContext)
                throw new Exception('Worker request produced no context.');
            $core_request=$context->request();
            $core_response=$context->response();
            if(!$core_request instanceof Request||!$core_response instanceof Response)
                throw new Exception('Worker request produced no response.');
            // 渲染阶段同样处于请求上下文内: 响应处理器经门面读取请求级配置与容器
            $response=$this->emitResponse($context,$core_response,$core_request);
        } catch(Throwable $e) {
            // 4xx 是预期结果, 由错误出口按 warning 记录, 不再写系统错误日志; 状态解析自身失败按 5xx 记录并继续生成错误响应
            $server_error=true;
            try {
                $server_error=Error::statusFor($e,$context?->container())>=500;
            } catch(Throwable $status_failure) {
                error_log('Worker status resolution failed: '.get_class($status_failure).': '.$status_failure->getMessage());
            }
            if($server_error)
                error_log('Worker request failed: '.get_class($e).': '.$e->getMessage());
            try {
                $response=$context===null
                    ?$this->errorResponse($e)
                    :ContextStorage::run($context,fn(): WorkerResponse => $this->errorResponse($e,$context));
            } catch(Throwable $response_failure) {
                // 错误响应自身失败时仍要进入写出与收尾流程
                error_log('Worker error response failed: '.get_class($response_failure).': '.$response_failure->getMessage());
                $response=new WorkerResponse(
                    500,
                    array('Content-Type'=>array('text/plain; charset=utf-8')),
                    array(),
                    'Internal Server Error'
                );
            }
        }
        try {
            // 写出阶段恢复请求上下文: 门面仍指向本请求的容器与配置
            if($emit!==null) {
                if($context===null)
                    $emit($response);
                else
                    ContextStorage::run($context,static function() use($emit,$response): void {
                        $emit($response);
                    });
            }
        } finally {
            if($context!==null) {
                // 失败请求同样要落盘元数据
                try {
                    $app->flushRequestMetadata($context->container());
                } catch(Throwable $e) {
                    error_log('Worker metadata flush failed: '.get_class($e).': '.$e->getMessage());
                }
                try {
                    $app->endRequest($context);
                } catch(Throwable $e) {
                    // 响应已写出, 收尾异常只记录, 避免驱动再次写响应
                    error_log('Worker request teardown failed: '.get_class($e).': '.$e->getMessage());
                }
            } else {
                // 请求装配失败(没有上下文): 丢弃残留的错误请求态, 已缓冲日志仍需落盘
                Error::resetRequestStates();
                try {
                    Log::flush();
                } catch(Throwable $e) {
                    error_log('Worker log flush failed: '.$e->getMessage());
                }
            }
        }
        return $response;
    }

    /**
     * 当前应用
     *
     * @access public
     * @return Application|null
     */
    public function application(): ?Application {
        return $this->application;
    }

    /**
     * 释放应用与数据库缓存
     *
     * @access public
     * @return void
     */
    public function shutdown(): void {
        if($this->application===null)
            return;
        // 退出前落盘剩余缓冲
        try {
            Log::flush();
        } catch(Throwable $e) {
            error_log('Worker log flush failed on shutdown: '.$e->getMessage());
        }
        BaseDb::clearInstances();
        Model::resetDbCache();
        Error::setContainer(null);
        Error::setInitialized(false);
        $this->application=null;
        $this->booted=false;
    }

    /**
     * 导出响应
     *
     * - 渲染阶段在请求上下文内执行, 与 FPM 响应出口一致
     *
     * @access private
     * @param RequestContext|null $context 当前请求上下文
     * @param Response $response 请求级响应
     * @param Request $request 请求对象
     * @return WorkerResponse
     */
    private function emitResponse(?RequestContext $context,Response $response,Request $request): WorkerResponse {
        $emitter=new ResponseEmitter();
        if($context===null)
            return $emitter->emit($response,$request);
        return ContextStorage::run($context,static fn(): WorkerResponse => $emitter->emit($response,$request));
    }

    /**
     * 生成错误响应
     *
     * @access private
     * @param Throwable $e 异常
     * @param RequestContext|null $context 当前请求上下文
     * @return WorkerResponse
     */
    private function errorResponse(
        Throwable $e,
        ?RequestContext $context=null
    ): WorkerResponse {
        // 请求上下文仍在时按错误出口渲染并写日志; 上下文缺失(启动失败等)同样走错误出口
        if($context!==null) {
            try {
                $result=Error::renderRequestResponse($e,$context->container());
                $response=$context->response();
                if($result['body']!==''&&$response instanceof Response) {
                    $response->status($result['status']);
                    $response->contentType($result['content_type']);
                    if($result['headers']!==array())
                        $response->headers($result['headers']);
                    // 已渲染内容会跳过类型表, 内容类型需显式下发; 框架头最后写入
                    $response->header('Content-Type',$result['content_type'].'; charset=utf-8');
                    // 错误发生前设置的流式生成器不能继续输出
                    $response->clearStream();
                    $response->rendered($result['body']);
                    $response->header('Is-Error','true');
                    return (new ResponseEmitter())->emit($response,$context->request());
                }
            } catch(Throwable $render_failure) {
                error_log('Worker error page failed: '.get_class($render_failure).': '.$render_failure->getMessage());
            }
        }
        // 没有请求上下文时仍走错误出口: 4xx 返回简短正文, 5xx 渲染错误页
        $result=Error::renderRequestResponse($e,null);
        $headers=array();
        foreach($result['headers'] as $name=>$value) {
            $values=array();
            foreach((array)$value as $item)
                $values[]=(string)$item;
            $headers[$name]=$values;
        }
        // 框架头最后写入, 避免异常提供的同名头覆盖
        $headers['Content-Type']=array($result['content_type'].'; charset=utf-8');
        $headers['Is-Error']=array('true');
        return new WorkerResponse($result['status'],$headers,array(),$result['body']);
    }

    /**
     * 检查会话驱动
     *
     * - 原生会话依赖 `$_SESSION` 与 SAPI 会话启动, 常驻模式不接受
     *
     * @access private
     * @param Application $app 应用
     * @return void
     * @throws Exception 会话驱动为原生会话
     */
    private function assertSessionDriver(Application $app): void {
        $class=$app->config()->get('session.class',ArraySession::class);
        if(is_string($class)&&is_a($class,NativeSession::class,true))
            throw new Exception('Worker does not support NativeSession; use ArraySession or a custom session driver.');
    }

}
