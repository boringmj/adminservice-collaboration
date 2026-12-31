<?php

namespace AdminService;

use AdminService\exception\RouteException;
use base\Container as ContainerContract;
use base\Request;

use function array_key_exists;
use function array_merge;
use function array_reverse;
use function get_debug_type;
use function is_array;
use function is_object;
use function is_scalar;
use function is_string;
use function usort;
use function var_export;

/**
 * 中间件管道
 *
 * - 按声明顺序包裹执行, 最先声明的中间件在最外层
 * - 中间件经注入容器实例化, 支持构造函数依赖注入; 容器中已登记实例时直接取用
 * - 只负责执行与层内排序, 不关心层间顺序(请求 / 分组 / 路由 / 控制器由调用方组装)
 * - 请求对象显式传入; 缺省从注入容器或当前请求上下文取请求
 */
final class Pipeline {

    /**
     * 中间件列表
     * @var array<string|object>
     */
    private array $middlewares;

    /**
     * 请求对象
     * @var Request
     */
    private Request $request;

    /**
     * 请求级容器
     * @var ContainerContract
     */
    private ContainerContract $container;

    /**
     * 构造方法
     *
     * @access public
     * @param array<string|object> $middlewares 中间件列表(类名或实例)
     * @param Request|null $request 请求对象(null 时取容器中的当前请求)
     * @param ContainerContract|null $container 请求级容器(null 时取当前请求上下文)
     * @throws Exception 没有容器或请求时
     */
    public function __construct(
        array $middlewares=array(),
        ?Request $request=null,
        ?ContainerContract $container=null
    ) {
        $container??=ContextStorage::current()?->container();
        if($container===null)
            throw new Exception('Pipeline 需要容器: 请传入容器或经 Application::handle() 执行');
        $this->middlewares=$middlewares;
        $this->container=$container;
        $this->request=$request??$container->get(Request::class);
    }

    /**
     * 归一化中间件声明
     *
     * - 接受 类名 / 实例 / 数组 三种写法, 数组为「条目列表」
     * - 条目写法用于声明层内优先级: `array('middleware'=>类名或实例, 'priority'=>10)`
     * - 含 `middleware` 键的数组视为**单条条目**, 其余数组视为条目列表
     * - 非类名 / 实例 / 数组的条目抛异常, 不再静默丢弃
     *
     * @access public
     * @param mixed $middleware 中间件声明
     * @return array<array{middleware:string|object,priority:int}> 归一化条目
     * @throws RouteException 条目类型非法
     */
    public static function normalize(mixed $middleware): array {
        if($middleware===null||$middleware===array())
            return array();
        // 类名或实例: 默认优先级
        if(is_string($middleware)||is_object($middleware))
            return array(array('middleware'=>$middleware,'priority'=>0));
        if(!is_array($middleware))
            throw new RouteException('Invalid middleware declaration: expected class name, instance or array.',0,array(
                'type'=>get_debug_type($middleware),
                'value'=>is_scalar($middleware)?var_export($middleware,true):null
            ));
        // 单条带优先级的条目: `middleware` 亦可为列表, 共用该条目的优先级
        if(array_key_exists('middleware',$middleware)) {
            $priority=(int)($middleware['priority']??0);
            $entries=array();
            foreach(self::normalize($middleware['middleware']) as $entry)
                $entries[]=array('middleware'=>$entry['middleware'],'priority'=>$priority);
            return $entries;
        }
        // 条目列表
        $entries=array();
        foreach($middleware as $item)
            $entries=array_merge($entries,self::normalize($item));
        return $entries;
    }

    /**
     * 层内排序并展开为可执行列表
     *
     * - `priority` 大者靠外(先执行); 同 `priority` 保持声明顺序
     * - 排序只作用于同一层: 层与层的先后由调用方组装决定
     *
     * @access public
     * @param array<array{middleware:string|object,priority:int}> $entries 归一化条目
     * @return array<string|object> 中间件列表(由外向内)
     */
    public static function order(array $entries): array {
        // usort 为稳定排序: 同优先级保持传入顺序
        usort($entries,static function(array $a,array $b): int {
            return $b['priority']<=>$a['priority'];
        });
        $middlewares=array();
        foreach($entries as $entry)
            $middlewares[]=$entry['middleware'];
        return $middlewares;
    }

    /**
     * 执行管道
     *
     * - 处理器返回值由核心逻辑自行处置(如写入响应对象), 不经管道回传
     *
     * @access public
     * @param callable $core 核心逻辑
     * @return void
     */
    public function then(callable $core): void {
        $next=$core;
        foreach(array_reverse($this->middlewares) as $middleware)
            $next=$this->wrap($middleware,$next);
        $next();
    }

    /**
     * 将单个中间件包裹到下一层处理器外层
     *
     * - 参数按名注入, 与容器 `exec_class_function()` 约定一致
     *
     * @access private
     * @param string|object $middleware 中间件(类名或实例)
     * @param callable $next 下一层处理器
     * @return callable
     */
    private function wrap(string|object $middleware,callable $next): callable {
        return function() use ($middleware,$next): void {
            $instance=is_object($middleware)?$middleware:$this->container->get($middleware);
            $this->container->exec_class_function($instance,'handle',array(
                'request'=>$this->request,
                'next'=>$next
            ));
        };
    }

}
