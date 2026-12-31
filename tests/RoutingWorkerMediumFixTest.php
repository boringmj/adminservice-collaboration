<?php

namespace Tests;

use PHPUnit\Framework\TestCase;

use AdminService\HttpRequest;
use AdminService\Router\Router;
use AdminService\Worker\RequestFactory;
use AdminService\Worker\SwooleDriver;

use function dirname;
use function file_get_contents;

/**
 * 路由与 worker 域中风险修复回归
 */
class RoutingWorkerMediumFixTest extends TestCase {

    /**
     * 测试: 根级可选参数路由匹配根路径并省略参数
     *
     * - 反向生成的根路径必须命中同一路由且不注入参数
     * - 带 `.*` 约束时根路径仍按缺省省略, 不得注入空串
     *
     * @return void
     */
    public function testRootOptionalRouteMatchesRootWithoutInjectingParameter(): void {
        $router=new Router();
        $router->get('/{page?}',array('C','page'))->name('root_optional');
        $this->assertSame('/',$router->url('root_optional'));
        $match=$router->find('GET','/');
        $this->assertNotNull($match,'根级可选参数路由应匹配 /');
        $this->assertSame('/{page?}',$match[0]->getPath());
        $this->assertSame(array(),$match[1]);
        $page=$router->find('GET','/about');
        $this->assertNotNull($page);
        $this->assertSame(array('page'=>'about'),$page[1]);
        $this->assertSame('/about',$router->url('root_optional',array('page'=>'about')));

        $constrained=new Router();
        $constrained->get('/{page?:.*}',array('C','page'))->name('root_any');
        $root=$constrained->find('GET','/');
        $this->assertNotNull($root,'带约束的根级可选路由应匹配 /');
        $this->assertSame(array(),$root[1],'约束 .* 不得在根路径注入空串');
        $deep=$constrained->find('GET','/a/b');
        $this->assertNotNull($deep);
        $this->assertSame(array('page'=>'a/b'),$deep[1]);
    }

    /**
     * 测试: 根级多个可选参数逐级匹配且根路径省略全部参数
     *
     * @return void
     */
    public function testRootMultipleOptionalRouteMatchesRoot(): void {
        $router=new Router();
        $router->get('/{b?}/{c?}',array('C','page'));
        $this->assertSame(array(),$router->find('GET','/')[1]);
        $this->assertSame(array('b'=>'1'),$router->find('GET','/1')[1]);
        $this->assertSame(array('b'=>'1','c'=>'2'),$router->find('GET','/1/2')[1]);
        $this->assertNull($router->find('GET','/1/2/3'));
    }

    /**
     * 测试: worker 构造的 REQUEST_URI 包含查询串
     *
     * - 与 FPM 的 REQUEST_URI 及 `HttpRequest::uri()` 契约一致
     *
     * @return void
     */
    public function testWorkerRequestUriIncludesQueryString(): void {
        // 复刻 Swoole 5.1.7: request_uri 只有路径, 查询串在 query_string 中
        $request=RequestFactory::create(
            'GET',
            '/search',
            array(),
            array('q'=>'hello world','page'=>'2'),
            array(),
            array(),
            '',
            array(),
            array('request_uri'=>'/search','query_string'=>'q=hello%20world&page=2'),
            'q=hello%20world&page=2'
        );
        $sources=$request->sources();
        $this->assertSame('/search?q=hello%20world&page=2',$sources['server']['REQUEST_URI']);
        $this->assertSame('q=hello%20world&page=2',$sources['server']['QUERY_STRING']);
        $http=new HttpRequest($sources);
        $this->assertSame('/search?q=hello%20world&page=2',$http->uri());
        $this->assertSame('/search',$http->path());
        $this->assertSame('hello world',$http->query('q'));
        $this->assertSame('2',$http->query('page'));
    }

    /**
     * 测试: 查询串缺失时由参数派生且完整 URI 不重复拼接
     *
     * @return void
     */
    public function testWorkerRequestUriDerivesOrPreservesQueryString(): void {
        $derived=RequestFactory::create('GET','/list',array(),array('a'=>'1'))->sources();
        $this->assertSame('/list?a=1',$derived['server']['REQUEST_URI']);
        $this->assertSame('a=1',$derived['server']['QUERY_STRING']);

        $inline=RequestFactory::create('GET','/x?a=1')->sources();
        $this->assertSame('/x?a=1',$inline['server']['REQUEST_URI']);
        $this->assertSame('a=1',$inline['server']['QUERY_STRING']);

        $root=RequestFactory::create('GET','/',array(),array('a'=>'1'),array(),array(),'',array(),array(),'a=1')->sources();
        $this->assertSame('/?a=1',$root['server']['REQUEST_URI']);
    }

    /**
     * 测试: worker 请求 Cookie 按 PHP SAPI 规则做百分号解码
     *
     * - 空格编码 `%20` 解码为空格, `+` 保持原样
     *
     * @return void
     */
    public function testWorkerRequestDecodesCookieValues(): void {
        $request=RequestFactory::create(
            'GET',
            '/cookie',
            array(),
            array(),
            array(),
            array(
                'theme'=>'dark%20mode',
                'sig'=>'a+b%20c',
                'nested'=>array('v'=>'x%20y')
            )
        );
        $sources=$request->sources();
        $this->assertSame(array(
            'theme'=>'dark mode',
            'sig'=>'a+b c',
            'nested'=>array('v'=>'x y')
        ),$sources['cookie']);
        $http=new HttpRequest($sources);
        $this->assertSame('dark mode',$http->cookie('theme'));
        $this->assertSame('a+b c',$http->cookie('sig'));
    }

    /**
     * 测试: worker 响应 Cookie 值编码与 PHP SAPI 一致
     *
     * - 值按 rawurlencode 编码, 空格为 `%20`, 驱动使用 rawcookie 避免 Swoole 二次编码
     *
     * @return void
     */
    public function testSwooleResponseCookieEncodingMatchesPhpSapi(): void {
        $method=new \ReflectionMethod(SwooleDriver::class,'encodeCookieValue');
        $method->setAccessible(true);
        $this->assertSame('hello%20world',$method->invoke(null,'hello world'));
        $this->assertSame('a%2Bb%25c',$method->invoke(null,'a+b%c'));
        $this->assertSame(
            'a%20b~%21%2A%28%29%27%40%3A%2C%2F%3B%3F%7F',
            $method->invoke(null,"a b~!*()'@:,/;?\x7f")
        );
        $source=(string)file_get_contents(dirname(__DIR__).'/AdminService/core/Worker/SwooleDriver.php');
        $this->assertStringContainsString('->rawcookie(',$source);
        $this->assertStringContainsString('self::encodeCookieValue(',$source);
        $this->assertStringNotContainsString('->cookie(',$source);
    }

}
