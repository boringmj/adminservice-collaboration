<?php

namespace AdminService;

use base\AbstractSession;
use base\ConfigInterface;
use base\Container as ContainerContract;
use base\Request;
use base\RequestCacheInterface;
use base\Response;
use InvalidArgumentException;

/**
 * 请求级上下文
 *
 * - 持有一次请求内需要跨组件共享的请求级对象
 * - 由 Application::handle() 创建，供 Response / Error / 门面解析使用
 */
final class RequestContext {

    /**
     * 请求级容器
     * @var ContainerContract
     */
    private ContainerContract $container;

    /**
     * 请求对象(装配完成前为 null)
     * @var Request|null
     */
    private ?Request $request=null;

    /**
     * 响应对象(装配完成前为 null)
     * @var Response|null
     */
    private ?Response $response=null;

    /**
     * 会话对象(装配完成前为 null)
     * @var AbstractSession|null
     */
    private ?AbstractSession $session=null;

    /**
     * 请求级配置
     * @var ConfigInterface
     */
    private ConfigInterface $config;

    /**
     * 构造方法
     *
     * - 装配期可只传容器与配置, 请求 / 响应 / 会话随后由 `complete()` 补齐
     *
     * @access public
     * @param ContainerContract $container 请求级容器
     * @param Request|null $request 请求对象
     * @param Response|null $response 响应对象
     * @param AbstractSession|null $session 会话对象
     * @param ConfigInterface|null $config 请求级配置
     * @throws InvalidArgumentException 缺少配置
     */
    public function __construct(
        ContainerContract $container,
        ?Request $request=null,
        ?Response $response=null,
        ?AbstractSession $session=null,
        ?ConfigInterface $config=null
    ) {
        if($config===null)
            throw new InvalidArgumentException('RequestContext requires config.');
        $this->container=$container;
        $this->request=$request;
        $this->response=$response;
        $this->session=$session;
        $this->config=$config;
    }

    /**
     * 补齐装配完成后的请求 / 响应 / 会话对象
     *
     * @access public
     * @param Request $request 请求对象
     * @param Response $response 响应对象
     * @param AbstractSession $session 会话对象
     * @return void
     */
    public function complete(Request $request,Response $response,AbstractSession $session): void {
        $this->request=$request;
        $this->response=$response;
        $this->session=$session;
    }

    /**
     * 获取请求级容器
     *
     * @access public
     * @return ContainerContract
     */
    public function container(): ContainerContract {
        return $this->container;
    }

    /**
     * 获取请求对象
     *
     * @access public
     * @return Request
     * @throws Exception 装配尚未完成
     */
    public function request(): Request {
        if($this->request===null)
            throw new Exception('Request is not available yet.');
        return $this->request;
    }

    /**
     * 获取响应对象
     *
     * @access public
     * @return Response
     * @throws Exception 装配尚未完成
     */
    public function response(): Response {
        if($this->response===null)
            throw new Exception('Response is not available yet.');
        return $this->response;
    }

    /**
     * 获取会话对象
     *
     * @access public
     * @return AbstractSession
     * @throws Exception 装配尚未完成
     */
    public function session(): AbstractSession {
        if($this->session===null)
            throw new Exception('Session is not available yet.');
        return $this->session;
    }

    /**
     * 获取请求级配置
     *
     * @access public
     * @return ConfigInterface
     */
    public function config(): ConfigInterface {
        return $this->config;
    }

    /**
     * 获取请求级缓存
     *
     * - 从请求容器解析; 请求外调用因容器未登记而抛异常
     *
     * @access public
     * @return RequestCacheInterface
     * @throws Exception 请求级缓存未登记
     */
    public function cache(): RequestCacheInterface {
        if(!$this->container->hasInstance(RequestCacheInterface::class))
            throw new Exception('Request cache is not available.');
        return $this->container->get(RequestCacheInterface::class);
    }

}
