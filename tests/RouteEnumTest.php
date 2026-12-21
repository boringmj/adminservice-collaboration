<?php

namespace Tests;

use PHPUnit\Framework\TestCase;

use AdminService\ArgumentResolver;
use AdminService\App;
use AdminService\Config;
use AdminService\Container;
use AdminService\Exception;
use AdminService\Http\BadRequestException;
use AdminService\HttpRequest;
use AdminService\Main;
use AdminService\Response as HttpResponse;
use AdminService\Router\Router;
use base\Request;
use base\Response;

use function file_put_contents;
use function http_build_query;
use function is_file;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;

/**
 * 路由与实参枚举转换测试
 */
class RouteEnumTest extends TestCase {

    /**
     * 临时路由文件路径
     * @var array<int,string>
     */
    private array $routesFiles=array();

    /**
     * 入口实例
     * @var Main|null
     */
    private ?Main $main=null;

    /**
     * 类初始化前执行
     *
     * @return void
     */
    public static function setUpBeforeClass(): void {
        App::init();
    }

    /**
     * 每个测试后清理临时文件并恢复配置
     *
     * @return void
     */
    protected function tearDown(): void {
        foreach($this->routesFiles as $file)
            if(is_file($file))
                unlink($file);
        $this->routesFiles=array();
        load_framework_config();
    }

    /**
     * 入口实例(每个测试方法内复用)
     *
     * @access private
     * @return Main
     */
    private function main(): Main {
        return $this->main??=new Main();
    }

    /**
     * 写入临时路由文件并指向配置
     *
     * @access private
     * @param string $body 路由文件内容(不含 `<?php`)
     * @return void
     */
    private function useRoutes(string $body): void {
        $file=tempnam(sys_get_temp_dir(),'route_enum_');
        file_put_contents($file,"<?php\nreturn function(\\AdminService\\Router\\Router \$router): void {\n".$body."\n};\n");
        $this->routesFiles[]=$file;
        $configs=Config::all();
        $configs['route']['files']=$this->routesFiles;
        set_config($configs);
    }

    /**
     * 分发一次请求
     *
     * @access private
     * @param string $uri 请求路径
     * @return mixed 控制器返回值
     */
    private function dispatch(string $uri): mixed {
        $this->main()->application()->seedRequest(
            new HttpRequest(array(
                'server'=>array(
                    'REQUEST_URI'=>$uri,
                    'REQUEST_METHOD'=>'GET'
                )
            )),
            new HttpResponse()
        );
        $this->main()->run();
        return $this->response()->body();
    }

    /**
     * 获取当前响应实例
     *
     * @access private
     * @return Response
     */
    private function response(): Response {
        return $this->main()->application()->requestContainer()->get(Response::class);
    }

    /**
     * 测试: 路由路径参数转换为 BackedEnum 与 UnitEnum
     *
     * @access public
     * @return void
     */
    public function testRouteParametersConvertEnums(): void {
        $this->useRoutes(
            "\$router->get('/enum/status/{status}',array(\\Tests\\RouteEnumController::class,'status'));".
            "\$router->get('/enum/priority/{priority}',array(\\Tests\\RouteEnumController::class,'priority'));".
            "\$router->get('/enum/offset/{offset}',array(\\Tests\\RouteEnumController::class,'offset'));".
            "\$router->get('/enum/direction/{direction}',array(\\Tests\\RouteEnumController::class,'direction'));".
            "\$router->get('/enum/optional/{status?}',array(\\Tests\\RouteEnumController::class,'optional'));".
            "\$router->get('/enum/nullable/{status?}',array(\\Tests\\RouteEnumController::class,'nullable'));"
        );
        $this->assertSame('status:open',$this->dispatch('/enum/status/open'));
        $this->assertSame('status:closed',$this->dispatch('/enum/status/closed'));
        $this->assertSame('priority:2',$this->dispatch('/enum/priority/2'));
        $this->assertSame('offset:-1',$this->dispatch('/enum/offset/-1'));
        $this->assertSame('offset:0',$this->dispatch('/enum/offset/0'));
        $this->assertSame('direction:Up',$this->dispatch('/enum/direction/Up'));
        $this->assertSame('optional:open',$this->dispatch('/enum/optional'));
        $this->assertSame('optional:closed',$this->dispatch('/enum/optional/closed'));
        $this->assertSame('nullable:null',$this->dispatch('/enum/nullable'));
        $this->assertSame('nullable:closed',$this->dispatch('/enum/nullable/closed'));
    }

    /**
     * 测试: 路由枚举参数值非法时返回 400 并给出参数与允许值
     *
     * @access public
     * @return void
     */
    public function testInvalidRouteEnumValueReturnsBadRequest(): void {
        $this->useRoutes(
            "\$router->get('/enum/status/{status}',array(\\Tests\\RouteEnumController::class,'status'));".
            "\$router->get('/enum/priority/{priority}',array(\\Tests\\RouteEnumController::class,'priority'));".
            "\$router->get('/enum/offset/{offset}',array(\\Tests\\RouteEnumController::class,'offset'));".
            "\$router->get('/enum/direction/{direction}',array(\\Tests\\RouteEnumController::class,'direction'));"
        );
        $cases=array(
            array('/enum/status/Open','status','RouteEnumStatus',"'Open'"),
            array('/enum/status/bad','status','RouteEnumStatus',"'bad'"),
            array('/enum/priority/01','priority','RouteEnumPriority',"'01'"),
            array('/enum/priority/+2','priority','RouteEnumPriority',"'+2'"),
            array('/enum/priority/1.0','priority','RouteEnumPriority',"'1.0'"),
            array('/enum/priority/3','priority','RouteEnumPriority',"'3'"),
            array('/enum/offset/-0','offset','RouteEnumOffset',"'-0'"),
            array('/enum/offset/00','offset','RouteEnumOffset',"'00'"),
            array('/enum/direction/up','direction','RouteEnumDirection',"'up'"),
            array('/enum/direction/1','direction','RouteEnumDirection',"'1'")
        );
        foreach($cases as $case) {
            try {
                $this->dispatch($case[0]);
                $this->fail('枚举参数值非法时应抛出 400 异常: '.$case[0]);
            } catch(BadRequestException $e) {
                $this->assertSame(400,$e->statusCode());
                $this->assertStringContainsString('"'.$case[1].'"',$e->getMessage());
                $this->assertStringContainsString($case[2],$e->getMessage());
                $this->assertStringContainsString($case[3],$e->getMessage());
            }
        }
    }

    /**
     * 测试: 联合与 DNF 分支按现有精确匹配及枚举分支顺序转换
     *
     * @access public
     * @return void
     */
    public function testRouteEnumUnionAndDnfBranches(): void {
        $this->useRoutes(
            "\$router->get('/enum/union/{value}',array(\\Tests\\RouteEnumController::class,'union'));".
            "\$router->get('/enum/int-union/{value}',array(\\Tests\\RouteEnumController::class,'intUnion'));".
            "\$router->get('/enum/dnf/{value}',array(\\Tests\\RouteEnumController::class,'dnf'));".
            "\$router->get('/enum/closure/{status}',function(\\Tests\\RouteEnumStatus \$status): string { return 'closure:'.\$status->value; });"
        );
        $this->assertSame('string:open',$this->dispatch('/enum/union/open'));
        $this->assertSame('int:2',$this->dispatch('/enum/int-union/2'));
        $this->assertSame('marked:open',$this->dispatch('/enum/dnf/open'));
        $this->assertSame('priority:2',$this->dispatch('/enum/dnf/2'));
        $this->assertSame('closure:open',$this->dispatch('/enum/closure/open'));

        $this->expectException(BadRequestException::class);
        $this->dispatch('/enum/closure/bad');
    }

    /**
     * 测试: 显式调用参数支持枚举转换、枚举实例原样保留与非法值 400
     *
     * @access public
     * @return void
     */
    public function testExplicitArgumentsConvertEnums(): void {
        $container=new Container();
        $controller=new RouteEnumController();
        $this->assertSame(
            RouteEnumStatus::Open,
            $container->exec_class_function($controller,'explicit',array('status'=>'open'))
        );
        $this->assertSame(
            RouteEnumStatus::Closed,
            $container->exec_class_function($controller,'explicit',array('status'=>RouteEnumStatus::Closed))
        );
        $resolver=new ArgumentResolver();
        $this->assertSame(
            RouteEnumStatus::Open,
            $resolver->call($controller,'explicit',array('status'=>'open'))
        );
        try {
            $container->exec_class_function($controller,'explicit',array('status'=>'bad'));
            $this->fail('显式枚举参数非法时应抛出 400 异常');
        } catch(BadRequestException $e) {
            $this->assertSame(400,$e->statusCode());
            $this->assertStringContainsString('"status"',$e->getMessage());
            $this->assertStringContainsString(RouteEnumStatus::class,$e->getMessage());
            $this->assertStringContainsString('open, closed',$e->getMessage());
            $this->assertStringContainsString("'bad'",$e->getMessage());
        }
    }

    /**
     * 测试: 关闭参数转换时拒绝枚举字符串转换, 枚举实例仍可传入
     *
     * @access public
     * @return void
     */
    public function testEnumConversionRespectsParamCastSwitch(): void {
        $container=new Container();
        $container->setParamCast(false);
        $controller=new RouteEnumController();
        try {
            $container->exec_class_function($controller,'explicit',array('status'=>'open'));
            $this->fail('关闭参数转换时不应转换枚举字符串');
        } catch(Exception $e) {
            $this->assertNotInstanceOf(BadRequestException::class,$e);
        }
        $this->assertSame(
            RouteEnumStatus::Open,
            $container->exec_class_function($controller,'explicit',array(
                'status'=>RouteEnumStatus::Open
            ))
        );
    }

    /**
     * 测试: buildUri 按枚举 backing 值与名称生成路径及额外查询参数
     *
     * @access public
     * @return void
     */
    public function testBuildUriEncodesEnums(): void {
        $router=new Router();
        $router->get('/enum/status/{status}',array(RouteEnumController::class,'status'))->name('enum.status');
        $router->get('/enum/priority/{priority}',array(RouteEnumController::class,'priority'))->name('enum.priority');
        $router->get('/enum/offset/{offset}',array(RouteEnumController::class,'offset'))->name('enum.offset');
        $router->get('/enum/direction/{direction}',array(RouteEnumController::class,'direction'))->name('enum.direction');
        $router->get('/enum/constrained/{status:open|closed}',array(RouteEnumController::class,'status'))->name('enum.constrained');
        $router->get('/enum/extra',array(RouteEnumController::class,'extra'))->name('enum.extra');

        $this->assertSame('/enum/status/open',$router->url('enum.status',array('status'=>RouteEnumStatus::Open)));
        $this->assertSame('/enum/priority/2',$router->url('enum.priority',array('priority'=>RouteEnumPriority::High)));
        $this->assertSame('/enum/offset/-1',$router->url('enum.offset',array('offset'=>RouteEnumOffset::Negative)));
        $this->assertSame('/enum/direction/Up',$router->url('enum.direction',array('direction'=>RouteEnumDirection::Up)));
        $this->assertSame('/enum/constrained/closed',$router->url('enum.constrained',array('status'=>RouteEnumStatus::Closed)));
        $this->assertSame(
            '/enum/extra?status=closed&priority=1',
            $router->url('enum.extra',array(
                'status'=>RouteEnumStatus::Closed,
                'priority'=>RouteEnumPriority::Low
            ))
        );
        $filters=array(
            RouteEnumStatus::Open,
            RouteEnumPriority::High,
            RouteEnumDirection::Down,
            array('status'=>RouteEnumStatus::Closed)
        );
        $this->assertSame(
            '/enum/extra?'.http_build_query(array(
                'filters'=>array('open',2,'Down',array('status'=>'closed'))
            )),
            $router->url('enum.extra',array('filters'=>$filters))
        );

        try {
            $router->url('enum.constrained',array('status'=>RouteEnumDirection::Up));
            $this->fail('枚举转换后的值不满足路径约束时应抛出异常');
        } catch(Exception $e) {
            $this->assertStringContainsString('does not match constraint',$e->getMessage());
        }
    }

}

/**
 * 字符串 backing 枚举
 */
enum RouteEnumStatus: string {

    case Open='open';
    case Closed='closed';

}

/**
 * 整数 backing 枚举
 */
enum RouteEnumPriority: int {

    case Low=1;
    case High=2;

}

/**
 * 含负值与零的整数枚举
 */
enum RouteEnumOffset: int {

    case Negative=-1;
    case Zero=0;

}

/**
 * 无 backing 枚举
 */
enum RouteEnumDirection {

    case Up;
    case Down;

}

/**
 * 枚举交叉分支标记接口
 */
interface RouteEnumMarker {
}

/**
 * 带标记接口的字符串枚举
 */
enum RouteEnumMarked: string implements RouteEnumMarker {

    case Open='open';

}

/**
 * 路由枚举转换测试控制器
 */
final class RouteEnumController {

    public function status(RouteEnumStatus $status): string {
        return 'status:'.$status->value;
    }

    public function priority(RouteEnumPriority $priority): string {
        return 'priority:'.$priority->value;
    }

    public function offset(RouteEnumOffset $offset): string {
        return 'offset:'.$offset->value;
    }

    public function direction(RouteEnumDirection $direction): string {
        return 'direction:'.$direction->name;
    }

    public function optional(RouteEnumStatus $status=RouteEnumStatus::Open): string {
        return 'optional:'.$status->value;
    }

    public function nullable(?RouteEnumStatus $status=null): string {
        return 'nullable:'.($status===null?'null':$status->value);
    }

    public function union(RouteEnumStatus|string $value): string {
        return $value instanceof RouteEnumStatus?'enum:'.$value->value:'string:'.$value;
    }

    public function intUnion(RouteEnumPriority|int $value): string {
        return $value instanceof RouteEnumPriority?'enum:'.$value->value:get_debug_type($value).':'.$value;
    }

    public function dnf((RouteEnumMarked&RouteEnumMarker)|RouteEnumPriority $value): string {
        return $value instanceof RouteEnumMarked?'marked:'.$value->value:'priority:'.$value->value;
    }

    public function explicit(RouteEnumStatus $status): RouteEnumStatus {
        return $status;
    }

    public function extra(): string {
        return 'extra';
    }

}
