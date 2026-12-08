<?php

namespace AdminService;
use AdminService\Config\Repository;
use AdminService\Http\HttpError;
use base\Attribute\AutowireProperty;
use base\ConfigInterface;
use base\Container as ContainerContract;

use base\Response;
use base\Route as BaseRoute;
use AdminService\Router\RouteItem;
use AdminService\Router\Router;
use AdminService\Router\RouterFactory;
use base\RouteContextInterface;
use base\RoutingInterface;
use ReflectionException;

use function array_merge;
use function array_key_exists;
use function array_map;
use function count;
use function explode;
use function implode;
use function in_array;
use function is_array;
use function is_string;
use function rawurldecode;
use function strtolower;
use function trim;

/**
 * 路由协调器
 *
 * - 显式路由由路由文件与控制器 `#[Route]` / `#[Resource]` / `#[ApiResource]` 属性声明, 未命中即 404
 * - 路由协调器持有请求对象, 是**请求级对象**: 每请求新建
 * - 路由表本身由应用级 `RouterFactory` 缓存: **同一 Application/进程内**复用同一 `Router`;
 *   默认 HTTP 入口每请求新建 `Main`, 因此不会跨请求复用; `Config::setRepository()` 替换配置对象时重建
 * - 处理器与中间件声明必须与请求无关: 优先用类名; 已实例化对象不得持有请求状态; 闭包不得捕获请求对象
 */
final class Route extends BaseRoute {
    /**
     * 配置(由容器装配时注入; 直接 new 时为 null → 每次回落门面当前那份)
     * @var ConfigInterface|null
     */
    #[AutowireProperty(ConfigInterface::class)]
    private ?ConfigInterface $config=null;

    /**
     * 请求级容器(容器装配时注入; 直接 new 时回落当前上下文)
     * @var ContainerContract|null
     */
    #[AutowireProperty(ContainerContract::class)]
    private ?ContainerContract $container=null;

    /**
     * 取请求级容器
     *
     * @access private
     * @return ContainerContract
     * @throws Exception
     */
    private function container(): ContainerContract {
        $container=$this->container??ContextStorage::current()?->container();
        if($container===null)
            throw new Exception('Route 需要容器: 请经容器构建或传入请求上下文');
        return $container;
    }

    /**
     * 取配置契约实例
     *
     * @access private
     * @return ConfigInterface
     */
    private function config(): ConfigInterface {
        return $this->config??Config::repository()??new Repository(array());
    }


    /**
     * 显式路由表
     * @var Router|null
     */
    private ?Router $router=null;

    /**
     * 运行请求
     *
     * @access public
     * @return void
     * @throws Exception|ReflectionException
     */
    public function run(): void {
        $uri=$this->request->uri();
        $method=$this->request->method();
        $match=$this->router()->find($method,$uri);
        if($match!==null) {
            $this->runRoute($match[0],$match[1]);
            return;
        }
        // 路径存在但方法不符: 告知允许的方法; OPTIONS 以 204 应答
        $allowed=$this->router()->allowedMethods($uri);
        if($allowed!==array()) {
            // 自动 OPTIONS 同样属于该路径支持的方法
            if(!in_array('OPTIONS',$allowed,true))
                $allowed[]='OPTIONS';
            if($method==='OPTIONS')
                $this->options($allowed);
            else
                $this->methodNotAllowed($allowed);
            return;
        }
        $this->notFound();
    }

    /**
     * 方法不被允许时的响应
     *
     * @access private
     * @param array<string> $allowed 允许的请求方法
     * @return void
     * @throws Exception|ReflectionException
     */
    private function methodNotAllowed(array $allowed): void {
        HttpError::methodNotAllowed($allowed)->apply($this->container()->get(Response::class));
    }

    /**
     * OPTIONS 自动应答
     *
     * - 204 仍带 `Allow` 头, 客户端据此得知可用方法
     *
     * @access private
     * @param array<string> $allowed 允许的请求方法
     * @return void
     * @throws Exception|ReflectionException
     */
    private function options(array $allowed): void {
        $response=$this->container()->get(Response::class);
        $response->header('Allow',implode(', ',$allowed));
        $response->status(204);
        $response->body('');
    }

    /**
     * 未命中路由时的响应
     *
     * - 直接返回 404: 不回显请求路径, 也不泄漏目录结构
     *
     * @access private
     * @return void
     * @throws Exception|ReflectionException
     */
    private function notFound(): void {
        HttpError::notFound()->apply($this->container()->get(Response::class));
    }

    /**
     * 获取路由表(应用级缓存)
     *
     * - 优先复用应用容器里的 `RouterFactory`; 独立使用 `Route`(没有应用容器)时退回局部提供器
     * - 同一配置对象只装配一次; 配置对象被替换时由 `RouterFactory` 重建
     * - 仍登记到当前请求容器, 供运行时(控制器/视图)反向生成 URL
     * - 同时以 `base\RoutingInterface` 暴露同一实例, 控制器只依赖契约
     *
     * @access private
     * @return Router
     * @throws Exception
     */
    private function router(): Router {
        if($this->router!==null)
            return $this->router;
        $container=$this->container();
        $factory=$container->hasInstance(RouterFactory::class)
            ? $container->get(RouterFactory::class)
            : new RouterFactory();
        $this->router=$factory->get($this->config());
        $container->instance(Router::class,$this->router);
        $container->instance(RoutingInterface::class,$this->router);
        return $this->router;
    }

    /**
     * 执行命中的路由
     *
     * - 路径参数写入请求的 attributes 区(路由上下文), 不并入 GET
     * - 中间件按 group → route → controller 顺序包裹(请求级已在匹配前执行)
     *
     * @access private
     * @param RouteItem $route 命中的路由
     * @param array<string,string> $params 路径参数
     * @return void
     * @throws Exception|ReflectionException
     */
    private function runRoute(RouteItem $route,array $params): void {
        $handler=$route->getHandler();
        // 路径参数写入属性区(不并入GET): 参数检索时属性优先, 同名查询参数仍按查询参数读取
        foreach($params as $name=>$value)
            $this->request->setAttribute($name,$value);
        // 注册路由上下文(**请求级**对象): 控制器基类、视图路径推断与 App::getAppName 系列都从它取值
        $container=$this->container();
        $container->instance(RouteContextInterface::class,RouteContext::fromHandler($handler,$params));
        $response=$container->get(Response::class);
        // 声明了可生产类型时: 处理器执行前完成协商, 不可接受直接 406
        if(!$this->negotiateProduces($route,$response))
            return;
        $controller_middlewares=$route->getCompiledControllerMiddlewares();
        if($controller_middlewares===null)
            $controller_middlewares=$route->compileControllerMiddlewares($this->config()->get('middlewares.controller',array()));
        $middlewares=array_merge(
            $route->getGroupMiddlewares(),
            $route->getRouteMiddlewares(),
            $controller_middlewares
        );
        (new Pipeline($middlewares,$this->request,$container))->then(function() use ($route,$handler,$response): void {
            $response->body($this->callHandler($route,$handler));
        });
        $this->assertProduces($route,$response);
    }

    /**
     * 按路由声明的可生产类型完成前置协商
     *
     * @access private
     * @param RouteItem $route 命中的路由
     * @param Response $response 当前请求响应
     * @return bool 是否继续执行处理器(false = 已应用 406)
     * @throws Exception
     */
    private function negotiateProduces(RouteItem $route,Response $response): bool {
        $produces=$route->getProduces();
        if($produces===array())
            return true;
        $policy=(string)$this->config()->get('response.default.negotiation','strict');
        if(!in_array($policy,array('off','fallback','strict'),true))
            throw new Exception('Response produces negotiation policy must be one of "off", "fallback", "strict".',-427,array(
                'key'=>'response.default.negotiation',
                'policy'=>$policy,
                'allowed'=>array('off','fallback','strict')
            ));
        // off: 不读 Accept、不追加 Vary、不返回 406
        if($policy==='off') {
            $response->contentType($produces[0]);
            return true;
        }
        $this->addVaryAccept($response);
        $accept=trim((string)$this->request->header('accept'));
        if($accept==='') {
            $response->contentType($produces[0]);
            return true;
        }
        $type=Negotiator::best(Negotiator::parse($accept),$produces);
        if($type!==null) {
            $response->contentType($type);
            return true;
        }
        if($policy==='fallback') {
            $response->contentType($produces[0]);
            return true;
        }
        HttpError::notAcceptable()->apply($response);
        return false;
    }

    /**
     * 校验响应内容类型是否属于路由声明的可生产类型
     *
     * - 只校验有正文的 2xx; 错误响应、406 与 204 / 205 不受 produces 约束
     *
     * @access private
     * @param RouteItem $route 命中的路由
     * @param Response $response 当前请求响应
     * @return void
     * @throws Exception 响应类型不在 produces 中
     */
    private function assertProduces(RouteItem $route,Response $response): void {
        $produces=$route->getProduces();
        if($produces===array())
            return;
        $status=$response->status();
        if($status<200||$status>=300||$status===204||$status===205)
            return;
        $type=strtolower(trim(explode(';',$response->contentType(),2)[0]));
        if(in_array($type,$produces,true))
            return;
        throw new Exception('Response content type "'.$type.'" is not declared by #[Produces] for route "'.$route->getPath().'".',-425,array(
            'path'=>$route->getPath(),
            'type'=>$type,
            'produces'=>$produces
        ));
    }

    /**
     * 追加 Vary: Accept(已包含 Accept 或 * 时跳过)
     *
     * @access private
     * @param Response $response 当前请求响应
     * @return void
     */
    private function addVaryAccept(Response $response): void {
        $vary=array_map('strtolower',array_map('trim',explode(',',$response->header('Vary'))));
        if(!in_array('accept',$vary,true)&&!in_array('*',$vary,true))
            $response->addHeader('Vary','Accept');
    }

    /**
     * 调用处理器
     *
     * - 控制器是请求级对象: 每次分发都强制新建, 避免复用容器中上一次请求的实例(其请求/响应对象已过期)
     *
     * @access private
     * @param RouteItem $route 命中的路由
     * @param mixed $handler 处理器
     * @return mixed
     * @throws Exception|ReflectionException
     */
    private function callHandler(RouteItem $route,mixed $handler): mixed {
        $container=$this->container();
        if(is_array($handler)&&count($handler)===2) {
            // 控制器实例属**请求级**对象: 每请求新建;`fresh()` 会按处理器类名登记, 供控制器助手按类名取用
            if(is_string($handler[0]))
                $handler[0]=$container->fresh($handler[0]);
            return $container->exec_class_function($handler[0],$handler[1],$this->controllerArgs($route));
        }
        return $container->exec_function($handler,$this->controllerArgs($route));
    }

    /**
     * 提取控制器方法参数
     *
     * - 只注入**路由参数**(属性区): 查询参数等输入不参与形参注入, 须在方法内显式获取
     * - 只读取当前路由自己声明的占位符, 不重命名中间件等写入的其他请求属性
     * - 路由级与参数级绑定把占位符名改写为控制器形参名
     *
     * @access private
     * @param RouteItem $route 命中的路由
     * @return array
     * @throws Exception|ReflectionException
     */
    private function controllerArgs(RouteItem $route): array {
        $attributes=$this->request->attributes();
        $args=array();
        foreach($route->getParamNames() as $name) {
            if(array_key_exists($name,$attributes))
                $args[$name]=$attributes[$name];
        }
        $bindings=$route->getBindings();
        if($bindings===array())
            return $args;
        $mapped=array();
        foreach($args as $name=>$value) {
            $target=$bindings[$name]??$name;
            if(array_key_exists($target,$mapped))
                throw new Exception('Route parameter binding target is duplicated.',-422,array(
                    'name'=>$name,
                    'target'=>$target
                ));
            $mapped[$target]=$value;
        }
        return $mapped;
    }

}
