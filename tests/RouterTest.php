<?php

namespace Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

use AdminService\App;
use AdminService\Container;
use AdminService\exception\RouteException;
use AdminService\HttpRequest;
use AdminService\Pipeline;
use AdminService\Router\RouteItem;
use AdminService\Router\Router;
use base\Attribute\Method;
use Tests\Fixtures\AbstractResourceController;
use Tests\Fixtures\ApiResourceController;
use Tests\Fixtures\EmptyRouteNameController;
use Tests\Fixtures\ExceptApiResourceController;
use Tests\Fixtures\FirstMiddleware;
use Tests\Fixtures\GroupedController;
use Tests\Fixtures\InaccessibleResourceController;
use Tests\Fixtures\InheritedResourceController;
use Tests\Fixtures\MethodRouteController;
use Tests\Fixtures\MiddlewareLog;
use Tests\Fixtures\MultiApiResourceController;
use Tests\Fixtures\MultiResourceController;
use Tests\Fixtures\NoResourceActionController;
use Tests\Fixtures\NoSlashGroupedController;
use Tests\Fixtures\PartialResourceController;
use Tests\Fixtures\ResourceController;
use Tests\Fixtures\RouteBindingController;
use Tests\Fixtures\RouteController;
use Tests\Fixtures\SecondMiddleware;

use function file_put_contents;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;

/**
 * 路由模块测试
 *
 * - 覆盖注册、分组、资源、命名、属性声明、匹配与中间件管道
 */
class RouterTest extends TestCase {

    /**
     * 类初始化前执行
     *
     * - 中间件管道经容器解析请求对象, 需先注册容器别名(与 Main::init 一致)
     *
     * @return void
     */
    public static function setUpBeforeClass(): void {
        App::init();
    }

    /**
     * 测试方法区分
     * @return void
     */
    public function testMethodDistinction(): void {
        $router=new Router();
        $router->get('/user',array('C','index'));
        $router->post('/user',array('C','store'));
        $this->assertSame(array('C','index'),$router->find('GET','/user')[0]->getHandler());
        $this->assertSame(array('C','store'),$router->find('POST','/user')[0]->getHandler());
        // 未注册的方法不命中
        $this->assertNull($router->find('DELETE','/user'));
    }

    /**
     * 测试不限方法的路由
     * @return void
     */
    public function testAnyMethod(): void {
        $router=new Router();
        $router->any('/ping',array('C','ping'));
        $this->assertNotNull($router->find('GET','/ping'));
        $this->assertNotNull($router->find('POST','/ping'));
        $this->assertNotNull($router->find('DELETE','/ping'));
    }

    /**
     * 测试路径参数提取
     * @return void
     */
    public function testPathParameterExtraction(): void {
        $router=new Router();
        $router->get('/user/{id}',array('C','show'));
        $found=$router->find('GET','/user/42');
        $this->assertInstanceOf(RouteItem::class,$found[0]);
        $this->assertSame(array('id'=>'42'),$found[1]);
        // 参数段不跨斜杠
        $this->assertNull($router->find('GET','/user/42/extra'));
    }

    /**
     * 测试静态字面量路由接受浏览器百分号编码
     *
     * - 空格/非 ASCII 字符按标准编码后仍应命中
     * - `%2F` 不参与静态路径解码, 避免改变路径分段
     *
     * @return void
     */
    public function testStaticPathAcceptsPercentEncodedLiteral(): void {
        $router=new Router();
        $router->get('/hello world',array('C','space'))->name('space');
        $router->get('/你好',array('C','unicode'))->name('unicode');
        $router->get('/a/b',array('C','slash'));

        $this->assertSame('/hello%20world',$router->url('space'));
        $this->assertSame('/%E4%BD%A0%E5%A5%BD',$router->url('unicode'));

        $space=$router->find('GET','/hello%20world');
        $this->assertNotNull($space);
        $this->assertSame('/hello world',$space[0]->getPath());

        $unicode=$router->find('GET','/%E4%BD%A0%E5%A5%BD');
        $this->assertNotNull($unicode);
        $this->assertSame('/你好',$unicode[0]->getPath());

        $this->assertSame(array('GET','HEAD'),$router->allowedMethods('/hello%20world'));
        $this->assertNull($router->find('GET','/a%2Fb'),'编码斜杠不能改变静态路径分段');
    }

    /**
     * 测试根级通配与可选路由的反向生成返回根路径
     *
     * - 根级路由省略参数时不得生成空串(空串在模板里指向当前页)
     *
     * @return void
     */
    public function testRootRouteBuildsRootUri(): void {
        $router=new Router();
        $router->any('/*',array('C','wild'))->name('root_wild');
        $router->get('/{page?}',array('C','page'))->name('root_optional');
        $this->assertSame('/',$router->url('root_wild'));
        $this->assertSame('/',$router->url('root_optional'));
        $this->assertSame('/x',$router->url('root_wild',array('any'=>'x')));
        $this->assertSame('/x?extra=1',$router->url('root_wild',array('any'=>'x','extra'=>1)));
    }

    /**
     * 测试多段参数提取
     * @return void
     */
    public function testMultiplePathParameters(): void {
        $router=new Router();
        $router->get('/user/{userId}/post/{postId}',array('C','show'));
        $found=$router->find('GET','/user/1/post/9');
        $this->assertSame(array('userId'=>'1','postId'=>'9'),$found[1]);
    }

    /**
     * 测试动态参数按命中的候选解码一次后返回
     *
     * - 原始候选与解码候选命中都只解码一次
     *
     * @return void
     */
    public function testDynamicParamsAreDecodedOnceByMatchedCandidate(): void {
        $router=new Router();
        $router->get('/hello world/{name}',array('C','space'));
        $router->get('/raw/{name}',array('C','raw'));
        $decoded=$router->find('GET','/hello%20world/a%2520b');
        $this->assertSame(array('name'=>'a%20b'),$decoded[1]);
        $raw=$router->find('GET','/raw/a%2520b');
        $this->assertSame(array('name'=>'a%20b'),$raw[1]);
    }

    /**
     * 测试正则约束中的花括号量词
     *
     * @return void
     */
    public function testRegexQuantifierConstraint(): void {
        $router=new Router();
        $router->get('/items/{id:\d{2}}',array('C','show'));
        $this->assertNotNull($router->find('GET','/items/12'));
        $this->assertNull($router->find('GET','/items/1'));
    }

    /**
     * 测试参数正则约束
     * @return void
     */
    public function testRegexConstraint(): void {
        $router=new Router();
        $router->get('/user/{id:\d+}',array('C','show'));
        $this->assertNotNull($router->find('GET','/user/42'));
        $this->assertNull($router->find('GET','/user/abc'));
    }

    /**
     * 测试静态路径优先于含参路径
     * @return void
     */
    public function testStaticPathBeforeDynamic(): void {
        $router=new Router();
        // 动态路由先注册, 静态路由仍应优先命中
        $router->get('/article/{id}',array('C','show'));
        $router->get('/article/create',array('C','create'));
        $this->assertSame(array('C','create'),$router->find('GET','/article/create')[0]->getHandler());
        $found=$router->find('GET','/article/7');
        $this->assertSame(array('C','show'),$found[0]->getHandler());
        $this->assertSame(array('id'=>'7'),$found[1]);
    }

    /**
     * 测试请求路径规范化(查询串与末尾斜杠)
     * @return void
     */
    public function testUriNormalization(): void {
        $router=new Router();
        $router->get('/user/{id}',array('C','show'));
        $this->assertNotNull($router->find('GET','/user/42?sort=desc'));
        $this->assertNotNull($router->find('GET','/user/42/'));
    }

    /**
     * 测试分组前缀与中间件继承
     * @return void
     */
    public function testGroupPrefixAndMiddleware(): void {
        $router=new Router();
        $router->group(array('prefix'=>'/api/v1','middleware'=>FirstMiddleware::class),function(Router $r): void {
            $r->get('/profile',array('C','profile'));
            $r->group(array('prefix'=>'/admin'),function(Router $r): void {
                $r->get('/users',array('C','users'));
            });
        });
        $profile=$router->find('GET','/api/v1/profile');
        $this->assertNotNull($profile);
        $this->assertSame(array(FirstMiddleware::class),$profile[0]->getMiddlewares());
        // 嵌套分组: 前缀拼接, 中间件继承
        $users=$router->find('GET','/api/v1/admin/users');
        $this->assertSame(array(FirstMiddleware::class),$users[0]->getMiddlewares());
        // 分组结束后前缀不再生效
        $router->get('/profile',array('C','root'));
        $this->assertSame(array('C','root'),$router->find('GET','/profile')[0]->getHandler());
    }

    /**
     * 测试分组前缀与路径缺失斜杠时仍能正确拼接
     *
     * - 旧实现直接 `prefix . path`, `'/api' + 'users'` 会得到 `/apiusers`
     *
     * @return void
     */
    public function testGroupPrefixJoinsMissingSlash(): void {
        $router=new Router();
        $router->group(array('prefix'=>'api/'),function(Router $r): void {
            $r->get('users',array('C','users'));
            $r->group(array('prefix'=>'/v1/'),function(Router $r): void {
                $r->get('list',array('C','list'));
            });
        });
        $this->assertNotNull($router->find('GET','/api/users'));
        $this->assertNotNull($router->find('GET','/api/v1/list'));
    }

    /**
     * 测试空路径与 `/` 等价
     *
     * - 归一化后均为分组前缀本身(`/p` + `''` 与 `/p` + `'/'` 同形)
     *
     * @return void
     */
    public function testEmptyPathEqualsSlash(): void {
        // 分组内两种写法都归一化为分组前缀本身
        $empty=new Router();
        $empty->group(array('prefix'=>'/p'),function(Router $router): void {
            $router->get('',array('C','x'))->name('n');
        });
        $slash=new Router();
        $slash->group(array('prefix'=>'/p'),function(Router $router): void {
            $router->get('/',array('C','x'))->name('n');
        });
        $this->assertSame('/p',$empty->url('n'));
        $this->assertSame('/p',$slash->url('n'));
        // 归一化后形状相同: 同一分组内同时注册即冲突
        $both=new Router();
        $this->expectException(RouteException::class);
        $both->group(array('prefix'=>'/p'),function(Router $router): void {
            $router->get('',array('C','x'));
            $router->get('/',array('C','y'));
        });
    }

    /**
     * 测试分组可多层嵌套(前缀依次拼接, 退出后不再生效)
     * @return void
     */
    public function testNestedGroups(): void {
        $router=new Router();
        $router->group(array('prefix'=>'/a'),function(Router $router): void {
            $router->get('/',array('C','a'));
            $router->group(array('prefix'=>'/b'),function(Router $router): void {
                $router->group(array('prefix'=>'/c'),function(Router $router): void {
                    $router->get('/d',array('C','abcd'));
                });
            });
        });
        $router->get('/top',array('C','top'));
        $this->assertSame(array('C','a'),$router->find('GET','/a')[0]->getHandler());
        $this->assertSame(array('C','abcd'),$router->find('GET','/a/b/c/d')[0]->getHandler());
        // 退出分组后前缀不再生效
        $this->assertSame(array('C','top'),$router->find('GET','/top')[0]->getHandler());
    }

    /**
     * 测试分组中间件合并
     * @return void
     */
    public function testGroupMiddlewareMerge(): void {
        $router=new Router();
        $router->group(array('middleware'=>SecondMiddleware::class),function(Router $r): void {
            $r->get('/mixed',array('C','mixed'));
        });
        $this->assertSame(
            array(SecondMiddleware::class),
            $router->find('GET','/mixed')[0]->getMiddlewares()
        );
    }

    /**
     * 测试中间件层内优先级
     *
     * - 条目写法 `array('middleware'=>...,'priority'=>N)`: 数值大者靠外
     * - 排序只作用于层内: 路由层的优先级再高也不会越过分组层
     *
     * @return void
     */
    public function testMiddlewarePriorityWithinLayer(): void {
        $router=new Router();
        $router->group(array('middleware'=>array(
            array('middleware'=>FirstMiddleware::class,'priority'=>1),
            array('middleware'=>SecondMiddleware::class,'priority'=>5)
        )),function(Router $r): void {
            $r->get('/prio',array('C','prio'))->middleware(array(
                array('middleware'=>'RouteA','priority'=>1),
                array('middleware'=>'RouteB','priority'=>9)
            ));
        });
        $item=$router->find('GET','/prio')[0];
        // 分组层按优先级排序
        $this->assertSame(array(SecondMiddleware::class,FirstMiddleware::class),$item->getGroupMiddlewares());
        // 路由层按优先级排序
        $this->assertSame(array('RouteB','RouteA'),$item->getRouteMiddlewares());
        // 层间顺序固定: 分组层整体仍在路由层之外
        $this->assertSame(array(
            SecondMiddleware::class,FirstMiddleware::class,'RouteB','RouteA'
        ),$item->getMiddlewares());
    }

    /**
     * 测试同优先级保持声明顺序
     * @return void
     */
    public function testMiddlewarePriorityKeepsDeclarationOrder(): void {
        $router=new Router();
        $router->get('/same',array('C','same'))->middleware(array(
            array('middleware'=>'A','priority'=>0),
            array('middleware'=>'B','priority'=>0),
            array('middleware'=>'C','priority'=>0)
        ));
        $this->assertSame(array('A','B','C'),$router->find('GET','/same')[0]->getRouteMiddlewares());
    }

    /**
     * 测试中间件声明归一化与层内排序
     * @return void
     */
    public function testPipelineNormalizeAndOrder(): void {
        // 类名与实例: 默认优先级 0
        $this->assertSame(
            array(array('middleware'=>FirstMiddleware::class,'priority'=>0)),
            Pipeline::normalize(FirstMiddleware::class)
        );
        // 空声明
        $this->assertSame(array(),Pipeline::normalize(null));
        $this->assertSame(array(),Pipeline::normalize(array()));
        // 条目列表: 条目内可放多个中间件(共用该条目的优先级)
        $normalized=Pipeline::normalize(array(
            FirstMiddleware::class,
            array('middleware'=>array('A','B'),'priority'=>3)
        ));
        $this->assertSame(array(
            array('middleware'=>FirstMiddleware::class,'priority'=>0),
            array('middleware'=>'A','priority'=>3),
            array('middleware'=>'B','priority'=>3)
        ),$normalized);
        // 排序: 优先级大者靠前, 同优先级保持顺序
        $this->assertSame(array('A','B',FirstMiddleware::class),Pipeline::order($normalized));
    }

    /**
     * 测试非法中间件条目抛出异常
     *
     * - 不再静默返回空集使中间件凭空消失
     *
     * @return void
     */
    public function testNormalizeRejectsInvalidMiddlewareEntries(): void {
        foreach(array(42,array(FirstMiddleware::class,42)) as $declaration) {
            try {
                Pipeline::normalize($declaration);
                $this->fail('非法中间件声明应抛出异常');
            } catch(RouteException $e) {
                $this->assertSame('Invalid middleware declaration: expected class name, instance or array.',$e->getMessage());
                $this->assertSame(array('type'=>'int','value'=>'42'),$e->getData());
            }
        }
    }

    /**
     * 测试分组未知键抛出异常
     *
     * - 拼错的 `middlewares` 不再被静默忽略
     *
     * @return void
     */
    public function testGroupUnknownKeyThrows(): void {
        $router=new Router();
        try {
            $router->group(array('prefix'=>'/x','middlewares'=>array(FirstMiddleware::class)),static function(Router $router): void {
                $router->get('/y',array('C','y'));
            });
            $this->fail('未知分组属性应抛出异常');
        } catch(RouteException $e) {
            $this->assertSame('Unknown route group attribute.',$e->getMessage());
            $this->assertSame(array('prefix','middleware'),$e->getData()['allowed'] ?? null);
            $this->assertSame(array('middlewares'),$e->getData()['unknown'] ?? null);
        }
    }

    /**
     * 测试命名路由反向生成
     * @return void
     */
    public function testNamedRouteUrlGeneration(): void {
        $router=new Router();
        $router->get('/user/{id:\d+}',array('C','show'))->name('user.show');
        $router->get('/about',array('C','about'))->name('about');
        $router->get('/docs/{name}',array('C','docs'))->name('docs');
        $this->assertSame('/user/42',$router->url('user.show',array('id'=>42)));
        $this->assertSame('/about',$router->url('about'));
        $this->assertSame('/docs/a%3Fadmin%3D1%23fragment',$router->url('docs',array('name'=>'a?admin=1#fragment')));
        // 路径模板之外的参数附加为查询串, 不再静默丢弃
        $this->assertSame('/user/42?tab=profile',$router->url('user.show',array('id'=>42,'tab'=>'profile')));
    }

    /**
     * 测试反向生成缺少参数时抛异常
     * @return void
     */
    public function testUrlGenerationMissingParameter(): void {
        $router=new Router();
        $router->get('/user/{id}',array('C','show'))->name('user.show');
        $this->expectException(RouteException::class);
        $router->url('user.show');
    }

    /**
     * 测试路由名不存在时抛异常
     * @return void
     */
    public function testUrlGenerationUnknownName(): void {
        $router=new Router();
        $this->expectException(RouteException::class);
        $router->url('missing');
    }

    /**
     * 测试资源路由
     * @return void
     */
    public function testResourceRoutes(): void {
        $router=new Router();
        $router->resource('/article',ResourceController::class);
        $this->assertCount(7,$router->getRoutes());
        $this->assertSame('index',$router->find('GET','/article')[0]->getHandler()[1]);
        $this->assertSame('store',$router->find('POST','/article')[0]->getHandler()[1]);
        $this->assertSame('create',$router->find('GET','/article/create')[0]->getHandler()[1]);
        $this->assertSame('show',$router->find('GET','/article/5')[0]->getHandler()[1]);
        $this->assertSame('edit',$router->find('GET','/article/5/edit')[0]->getHandler()[1]);
        $this->assertSame('update',$router->find('PUT','/article/5')[0]->getHandler()[1]);
        $this->assertSame('update',$router->find('PATCH','/article/5')[0]->getHandler()[1]);
        $this->assertSame('destroy',$router->find('DELETE','/article/5')[0]->getHandler()[1]);
        // 资源路由自带命名
        $this->assertSame('/article/5',$router->url('article.show',array('id'=>5)));
    }

    /**
     * 测试分组内资源路由名包含分组前缀
     *
     * - 路径与路由名前缀必须一致, 避免 `/index/users` 却生成 `users.*`
     *
     * @return void
     */
    public function testResourceRouteNamesIncludeGroupPrefix(): void {
        $router=new Router();
        $router->group(array('prefix'=>'/index'),function(Router $router): void {
            $router->resource('/users',ResourceController::class);
        });
        $this->assertNotNull($router->find('GET','/index/users/5'));
        $this->assertSame('/index/users/5',$router->url('index.users.show',array('id'=>5)));
        $this->assertSame('/index/users',$router->url('index.users.index'));
    }

    /**
     * 测试类级资源注解
     *
     * - `#[Resource]` 复用 resource() 的注册行为
     * - `#[RouteGroup]` 与资源路径拼接, 路由名同样含分组前缀
     *
     * @return void
     */
    public function testResourceAttribute(): void {
        $router=new Router();
        $router->registerAttributes(array(ResourceController::class));
        $this->assertCount(7,$router->getRoutes());
        $found=$router->find('GET','/index/users');
        $this->assertNotNull($found);
        $this->assertSame(array(ResourceController::class,'index'),$found[0]->getHandler());
        $this->assertSame(array(FirstMiddleware::class),$found[0]->getGroupMiddlewares());
        $this->assertSame('store',$router->find('POST','/index/users')[0]->getHandler()[1]);
        $this->assertSame('show',$router->find('GET','/index/users/5')[0]->getHandler()[1]);
        $this->assertSame('update',$router->find('PATCH','/index/users/5')[0]->getHandler()[1]);
        $this->assertSame('destroy',$router->find('DELETE','/index/users/5')[0]->getHandler()[1]);
        $this->assertSame('/index/users',$router->url('index.users.index'));
        $this->assertSame('/index/users/5/edit',$router->url('index.users.edit',array('id'=>5)));
    }

    /**
     * 测试根资源路由名不带前导点
     *
     * @return void
     */
    public function testRootResourceRouteNames(): void {
        $router=new Router();
        $router->resource('/',ResourceController::class);
        $this->assertCount(7,$router->getRoutes());
        $this->assertNotNull($router->find('GET','/'));
        $this->assertNotNull($router->find('GET','/create'));
        $this->assertSame('/',$router->url('index'));
        $this->assertSame('/create',$router->url('create'));
        $this->assertSame('/5/edit',$router->url('edit',array('id'=>5)));
        $this->assertFalse($router->has('.index'));
    }

    /**
     * 测试同一控制器可声明多个资源根
     *
     * @return void
     */
    public function testResourceAttributeSupportsMultipleRoots(): void {
        $router=new Router();
        $router->registerAttributes(array(MultiResourceController::class));
        $this->assertCount(14,$router->getRoutes());
        $this->assertNotNull($router->find('GET','/alpha'));
        $this->assertNotNull($router->find('GET','/beta'));
        $this->assertSame('/alpha/5',$router->url('alpha.show',array('id'=>5)));
        $this->assertSame('/beta',$router->url('beta.index'));
    }

    /**
     * 测试同一控制器可声明多个 API 资源根
     *
     * @return void
     */
    public function testApiResourceAttributeSupportsMultipleRoots(): void {
        $router=new Router();
        $router->registerAttributes(array(MultiApiResourceController::class));
        $this->assertCount(10,$router->getRoutes());
        $this->assertNotNull($router->find('GET','/gamma'));
        $this->assertNotNull($router->find('GET','/delta'));
        $this->assertSame('/gamma/5',$router->url('gamma.show',array('id'=>5)));
        $this->assertSame('/delta',$router->url('delta.index'));
    }

    /**
     * 测试带资源声明的控制器必须可实例化
     *
     * @return void
     */
    public function testResourceAttributeRejectsNonInstantiableClass(): void {
        $router=new Router();
        $this->expectException(RouteException::class);
        $this->expectExceptionMessage('must be instantiable');
        $router->registerAttributes(array(AbstractResourceController::class));
    }

    /**
     * 测试类级资源注解不随继承传递
     *
     * @return void
     */
    public function testResourceAttributeIsNotInherited(): void {
        $router=new Router();
        $router->registerAttributes(array(InheritedResourceController::class));
        $this->assertCount(0,$router->getRoutes());
    }

    /**
     * 测试资源路由默认按已有 public 动作自动裁剪
     *
     * @return void
     */
    public function testResourceAutoPrunesMissingActions(): void {
        $router=new Router();
        $router->resource('/partial-api',ApiResourceController::class);
        $this->assertCount(5,$router->getRoutes());
        $this->assertNotNull($router->find('GET','/partial-api'));
        $this->assertNotNull($router->find('GET','/partial-api/5'));
        $this->assertFalse($router->has('partial-api.create'));
        $this->assertFalse($router->has('partial-api.edit'));
    }

    /**
     * 测试资源路由默认裁剪只保留已有动作
     *
     * @return void
     */
    public function testResourceAutoPrunesToAvailableActions(): void {
        $router=new Router();
        $router->resource('/partial-default',PartialResourceController::class);
        $this->assertCount(2,$router->getRoutes());
        $this->assertNotNull($router->find('GET','/partial-default'));
        $this->assertNotNull($router->find('GET','/partial-default/5'));
        $this->assertFalse($router->has('partial-default.create'));
        $this->assertFalse($router->has('partial-default.destroy'));
    }

    /**
     * 测试资源路由默认裁剪后没有可注册动作时报错
     *
     * @return void
     */
    public function testResourceAutoPruneRejectsNoActions(): void {
        $router=new Router();
        $this->expectException(RouteException::class);
        $this->expectExceptionMessage('no actions');
        $router->resource('/empty',NoResourceActionController::class);
    }

    /**
     * 测试默认裁剪遇到非 public 标准动作时直接报错
     *
     * @return void
     */
    public function testResourceAutoPruneRejectsNonPublicAction(): void {
        $router=new Router();
        $this->expectException(RouteException::class);
        $this->expectExceptionMessage('destroy');
        $router->resource('/guarded',InaccessibleResourceController::class);
    }

    /**
     * 测试 only 白名单模式及标准顺序归一化
     *
     * @return void
     */
    public function testResourceOnlyWhitelist(): void {
        $router=new Router();
        $router->resource('/only',ResourceController::class,only: array('show','index'));
        $this->assertCount(2,$router->getRoutes());
        $this->assertSame('index',$router->getRoutes()[0]->getHandler()[1]);
        $this->assertSame('show',$router->getRoutes()[1]->getHandler()[1]);
        $this->assertSame('/only',$router->url('only.index'));
        $this->assertSame('/only/5',$router->url('only.show',array('id'=>5)));
        $this->assertFalse($router->has('only.create'));
    }

    /**
     * 测试 apiResource only 白名单
     *
     * @return void
     */
    public function testApiResourceOnlyWhitelist(): void {
        $router=new Router();
        $router->apiResource('/api-only',ApiResourceController::class,only: array('show','index'));
        $this->assertCount(2,$router->getRoutes());
        $this->assertSame('index',$router->getRoutes()[0]->getHandler()[1]);
        $this->assertSame('show',$router->getRoutes()[1]->getHandler()[1]);
        $this->assertSame('/api-only/5',$router->url('api-only.show',array('id'=>5)));
        $this->assertFalse($router->has('api-only.store'));
    }

    /**
     * 测试 only 白名单中缺失的动作在装配期报错
     *
     * @return void
     */
    public function testResourceOnlyRequiresActions(): void {
        $router=new Router();
        $this->expectException(RouteException::class);
        $this->expectExceptionMessage('destroy');
        $router->resource('/partial',PartialResourceController::class,only: array('index','destroy'));
    }

    /**
     * 测试 only 中的非法动作名报错
     *
     * @return void
     */
    public function testResourceOnlyRejectsUnknownAction(): void {
        $router=new Router();
        $this->expectException(RouteException::class);
        $this->expectExceptionMessage('create');
        $router->apiResource('/files',ApiResourceController::class,only: array('create'));
    }

    /**
     * 测试 except 中的非法动作名报错
     *
     * @return void
     */
    public function testResourceExceptRejectsUnknownAction(): void {
        $router=new Router();
        $this->expectException(RouteException::class);
        $this->expectExceptionMessage('create');
        $router->apiResource('/files',ApiResourceController::class,except: array('create'));
    }

    /**
     * 测试 except 从全量标准动作排除, 并保留标准顺序
     *
     * @return void
     */
    public function testResourceExceptFromFullStandard(): void {
        $router=new Router();
        $router->resource('/except',ResourceController::class,except: array('destroy','edit'));
        $this->assertCount(5,$router->getRoutes());
        $this->assertNotNull($router->find('GET','/except'));
        $this->assertNotNull($router->find('GET','/except/5'));
        $this->assertNull($router->find('GET','/except/5/edit'));
        $this->assertNull($router->find('DELETE','/except/5'));
        $this->assertFalse($router->has('except.edit'));
        $this->assertFalse($router->has('except.destroy'));
    }

    /**
     * 测试 except 排除后剩余动作缺失时在装配期报错
     *
     * @return void
     */
    public function testResourceExceptRequiresRemainingActions(): void {
        $router=new Router();
        $this->expectException(RouteException::class);
        $this->expectExceptionMessage('create');
        $router->resource('/partial',PartialResourceController::class,except: array('destroy'));
    }

    /**
     * 测试 except 排除全部标准动作时报错
     *
     * @return void
     */
    public function testResourceExceptRejectsEmptyResult(): void {
        $router=new Router();
        $this->expectException(RouteException::class);
        $this->expectExceptionMessage('no actions');
        $router->apiResource('/files',ApiResourceController::class,except: array(
            'index','store','show','update','destroy'
        ));
    }

    /**
     * 测试资源控制器不存在时仍给出明确异常
     *
     * @return void
     */
    public function testResourceMissingControllerThrows(): void {
        $router=new Router();
        $this->expectException(RouteException::class);
        $this->expectExceptionMessage('Class "Tests\\Fixtures\\MissingResourceController" not found.');
        $router->resource('/missing','Tests\\Fixtures\\MissingResourceController');
    }

    /**
     * 测试 only 与 except 不能同时非空
     *
     * @return void
     */
    public function testResourceOnlyAndExceptAreMutuallyExclusive(): void {
        $router=new Router();
        $this->expectException(RouteException::class);
        $this->expectExceptionMessage('both');
        $router->resource('/conflict',ResourceController::class,only: array('index'),except: array('destroy'));
    }

    /**
     * 测试 only 与 except 互斥优先于动作名校验
     *
     * @return void
     */
    public function testResourceOnlyAndExceptMutualCheckPrecedesActionValidation(): void {
        $router=new Router();
        $this->expectException(RouteException::class);
        $this->expectExceptionMessage('both');
        $router->resource('/conflict',ResourceController::class,only: array('invalid'),except: array('destroy'));
    }

    /**
     * 测试资源注解 only 白名单
     *
     * @return void
     */
    public function testResourceAttributeOnly(): void {
        $router=new Router();
        $router->registerAttributes(array(PartialResourceController::class));
        $this->assertCount(2,$router->getRoutes());
        $this->assertNotNull($router->find('GET','/partial'));
        $this->assertNotNull($router->find('GET','/partial/5'));
        $this->assertFalse($router->has('partial.create'));
        $this->assertSame('/partial',$router->url('partial.index'));
        $this->assertSame('/partial/5',$router->url('partial.show',array('id'=>5)));
    }

    /**
     * 测试 API 资源注解 except 排除动作
     *
     * @return void
     */
    public function testApiResourceAttributeExcept(): void {
        $router=new Router();
        $router->registerAttributes(array(ExceptApiResourceController::class));
        $this->assertCount(4,$router->getRoutes());
        $this->assertNotNull($router->find('GET','/partial-api'));
        $this->assertNotNull($router->find('GET','/partial-api/5'));
        $this->assertNull($router->find('DELETE','/partial-api/5'));
        $this->assertFalse($router->has('partial-api.destroy'));
        $this->assertSame('/partial-api/5',$router->url('partial-api.show',array('id'=>5)));
    }

    /**
     * 测试资源注解默认裁剪后无动作时报错
     *
     * @return void
     */
    public function testResourceAttributeRejectsNoActions(): void {
        $router=new Router();
        $this->expectException(RouteException::class);
        $this->expectExceptionMessage('no actions');
        $router->registerAttributes(array(NoResourceActionController::class));
    }

    /**
     * 测试资源注解与嵌套分组组合
     *
     * @return void
     */
    public function testResourceAttributeWithNestedGroup(): void {
        $router=new Router();
        $router->group(array('prefix'=>'/api'),function(Router $router): void {
            $router->registerAttributes(array(ResourceController::class));
        });
        $this->assertCount(7,$router->getRoutes());
        $this->assertNotNull($router->find('GET','/api/index/users'));
        $this->assertSame('/api/index/users',$router->url('api.index.users.index'));
        $this->assertSame('/api/index/users/5/edit',$router->url('api.index.users.edit',array('id'=>5)));
    }

    /**
     * 测试 API 资源注解与分组组合
     *
     * @return void
     */
    public function testApiResourceAttributeWithGroup(): void {
        $router=new Router();
        $router->group(array('prefix'=>'/api'),function(Router $router): void {
            $router->registerAttributes(array(ApiResourceController::class));
        });
        $this->assertCount(5,$router->getRoutes());
        $this->assertNotNull($router->find('GET','/api/files'));
        $this->assertSame('/api/files/5',$router->url('api.files.show',array('id'=>5)));
    }

    /**
     * 测试属性声明注册
     * @return void
     */
    public function testAttributeRegistration(): void {
        $router=new Router();
        $router->registerAttributes(array(RouteController::class));
        $found=$router->find('GET','/hello/world');
        $this->assertNotNull($found);
        $this->assertSame(array(RouteController::class,'hello'),$found[0]->getHandler());
        $this->assertSame(array('name'=>'world'),$found[1]);
        // 不限方法声明
        $this->assertNotNull($router->find('POST','/ping'));
        // 请求方法枚举声明
        $found=$router->find('GET','/enum');
        $this->assertNotNull($found);
        $this->assertSame(array(RouteController::class,'method_enum'),$found[0]->getHandler());
        // 未声明路由的方法不注册
        $this->assertNull($router->find('GET','/ignored'));
    }

    /**
     * 测试属性路由与参数级路由参数绑定
     *
     * - 路由级绑定支持多个参数
     * - 参数级绑定支持多个参数
     * - 同一占位符冲突时参数级覆盖路由级
     *
     * @return void
     */
    public function testAttributeRouteParameterBindings(): void {
        $router=new Router();
        $router->registerAttributes(array(RouteBindingController::class));
        $found=$router->find('GET','/bind/route/Alice/Bob');
        $this->assertNotNull($found);
        $this->assertSame(array('first'=>'first_name','last'=>'last_name'),$found[0]->getBindings());
        $found=$router->find('GET','/bind/param/Alice/Bob');
        $this->assertNotNull($found);
        $this->assertSame(array('first'=>'first_name','last'=>'last_name'),$found[0]->getBindings());
        $found=$router->find('GET','/bind/override/Alice/Bob');
        $this->assertNotNull($found);
        $this->assertSame(array('first'=>'param_first','last'=>'param_last'),$found[0]->getBindings());
        $found=$router->find('GET','/bind/mixed/Alice/Bob');
        $this->assertNotNull($found);
        $this->assertSame(array('first'=>'param_first','last'=>'route_last'),$found[0]->getBindings());
    }

    /**
     * 测试路由配置中的参数绑定
     *
     * @return void
     */
    public function testRouteConfigParameterBindings(): void {
        $router=new Router();
        $item=$router->get('/cfg/{first}/{last}',array(RouteBindingController::class,'route'))
            ->bind(array('first'=>'first_name','last'=>'last_name'));
        $this->assertSame(array('first'=>'first_name','last'=>'last_name'),$item->getBindings());
    }

    /**
     * 测试路由参数绑定引用不存在的占位符时直接报错
     *
     * @return void
     */
    public function testRouteParameterBindingRejectsUnknownParameter(): void {
        $router=new Router();
        $this->expectException(RouteException::class);
        $this->expectExceptionMessage('unknown parameter');
        $router->get('/bad/{name}',array(RouteBindingController::class,'route'))
            ->bind(array('missing'=>'first_name'));
    }

    /**
     * 测试多个占位符绑定到同一形参时直接报错
     *
     * @return void
     */
    public function testRouteParameterBindingRejectsDuplicateTarget(): void {
        $router=new Router();
        $this->expectException(RouteException::class);
        $this->expectExceptionMessage('target is duplicated');
        $router->get('/dup/{first}/{last}',array(RouteBindingController::class,'route'))
            ->bind(array('first'=>'same','last'=>'same'));
    }

    /**
     * 测试绑定目标不是处理器形参时报错
     *
     * @return void
     */
    public function testRouteParameterBindingRejectsUnknownHandlerParameter(): void {
        $router=new Router();
        $item=$router->get('/missing/{name}',array(RouteBindingController::class,'route'))
            ->bind(array('name'=>'missing'));
        $this->expectException(RouteException::class);
        $this->expectExceptionMessage('not a handler parameter');
        $item->getBindings();
    }

    /**
     * 测试参数级绑定引用不存在的占位符时直接报错
     *
     * @return void
     */
    public function testParameterBindingRejectsUnknownSource(): void {
        $router=new Router();
        $router->registerAttributes(array(RouteBindingController::class));
        $item=$router->find('GET','/bind/unknown/1')[0];
        $this->expectException(RouteException::class);
        $this->expectExceptionMessage('unknown parameter');
        $item->getBindings();
    }

    /**
     * 测试参数级绑定重复声明同一个占位符时直接报错
     *
     * @return void
     */
    public function testParameterBindingRejectsDuplicateSource(): void {
        $router=new Router();
        $router->registerAttributes(array(RouteBindingController::class));
        $item=$router->find('GET','/bind/duplicate/1')[0];
        $this->expectException(RouteException::class);
        $this->expectExceptionMessage('declared more than once');
        $item->getBindings();
    }

    /**
     * 测试属性路由前缀会将不带前导斜杠的方法路径拼接正确
     *
     * - `#[RouteGroup('/admin')]` + `#[Route('GET','users')]` 必须得到 `/admin/users`
     * - 不能同时产出错误的 `/adminusers`
     *
     * @return void
     */
    public function testAttributeRegistrationJoinsPrefixWithoutLeadingSlash(): void {
        $router=new Router();
        $router->registerAttributes(array(NoSlashGroupedController::class));
        $found=$router->find('GET','/admin/users');
        $this->assertNotNull($found);
        $this->assertSame(array(NoSlashGroupedController::class,'users'),$found[0]->getHandler());
        $this->assertNull($router->find('GET','/adminusers'));
        $this->assertSame('/admin/users',$router->url('admin.users'));
    }

    /**
     * 测试属性注册遇到不存在的类时直接报错, 不再静默跳过
     *
     * @return void
     */
    public function testAttributeRegistrationRejectsMissingClass(): void {
        $router=new Router();
        try {
            $router->registerAttributes(array('Tests\\Fixtures\\NoSuchController'));
            $this->fail('缺失控制器类应抛出 RouteException');
        } catch(RouteException $e) {
            $this->assertInstanceOf(\AdminService\Exception::class,$e);
            $previous=$e->getPrevious();
            $this->assertInstanceOf(\ReflectionException::class,$previous);
            $this->assertSame(array(
                'class'=>'Tests\\Fixtures\\NoSuchController',
                'error'=>$previous->getMessage()
            ),$e->getData());
        }
    }

    /**
     * 测试属性注册遇到非字符串类名时直接报错
     *
     * @return void
     */
    public function testAttributeRegistrationRejectsNonString(): void {
        $router=new Router();
        $this->expectException(RouteException::class);
        $router->registerAttributes(array(123));
    }

    /**
     * 测试中间件管道执行顺序
     * @return void
     */
    public function testPipelineOrder(): void {
        MiddlewareLog::clear();
        $pipeline=new Pipeline(array(FirstMiddleware::class,SecondMiddleware::class),null,App::getInstance());
        $pipeline->then(function(): void {
            MiddlewareLog::$calls[]='core';
        });
        $this->assertSame(
            array('first','second','core','second:after','first:after'),
            MiddlewareLog::$calls
        );
    }

    /**
     * 测试空管道直接执行核心逻辑
     * @return void
     */
    public function testEmptyPipeline(): void {
        MiddlewareLog::clear();
        $pipeline=new Pipeline(array(),null,App::getInstance());
        $pipeline->then(function(): void {
            MiddlewareLog::$calls[]='core';
        });
        $this->assertSame(array('core'),MiddlewareLog::$calls);
    }

    /**
     * 测试: 管道使用显式容器, 不依赖 App 当前指针
     *
     * @return void
     */
    public function testPipelineRunsWithExplicitContainer(): void {
        MiddlewareLog::clear();
        $container=new Container();
        $request=new HttpRequest(array('query'=>array()));
        $pipeline=new Pipeline(array(FirstMiddleware::class),$request,$container);
        $pipeline->then(function(): void {
            MiddlewareLog::$calls[]='core';
        });
        $this->assertSame(array('first','core','first:after'),MiddlewareLog::$calls);
    }

    /**
     * 测试路径写法非法时抛异常
     * @return void
     */
    public function testInvalidRoutePath(): void {
        $router=new Router();
        $this->expectException(RouteException::class);
        $router->get('/user/{bad-name}',array('C','show'));
    }

    /**
     * 测试路径参数名重复时抛异常
     * @return void
     */
    public function testDuplicateRouteParameter(): void {
        $router=new Router();
        $this->expectException(RouteException::class);
        $router->get('/user/{id}/{id}',array('C','show'));
    }

    /**
     * 测试未命中返回 null
     * @return void
     */
    public function testNoMatchReturnsNull(): void {
        $router=new Router();
        $router->get('/user',array('C','index'));
        $this->assertNull($router->find('GET','/missing'));
    }

    /**
     * 测试可选参数(位于末尾时匹配与否均可)
     * @return void
     */
    public function testOptionalParameter(): void {
        $router=new Router();
        $router->get('/opt/{name?}',array('C','index'))->name('opt');
        // 提供与否都命中; 未提供时不注入该参数
        $this->assertSame(array(),$router->find('GET','/opt')[1]);
        $this->assertSame(array('name'=>'x'),$router->find('GET','/opt/x')[1]);
        // 可选参数只占一个路径段
        $this->assertNull($router->find('GET','/opt/x/y'));
        // 反向生成: 缺省时整段省略
        $this->assertSame('/opt',$router->url('opt'));
        $this->assertSame('/opt/x',$router->url('opt',array('name'=>'x')));
    }

    /**
     * 测试可选参数可带约束
     * @return void
     */
    public function testOptionalParameterWithConstraint(): void {
        $router=new Router();
        $router->get('/num/{id?:\d+}',array('C','index'));
        $this->assertSame(array(),$router->find('GET','/num')[1]);
        $this->assertSame(array('id'=>'42'),$router->find('GET','/num/42')[1]);
        $this->assertNull($router->find('GET','/num/abc'));
    }

    /**
     * 测试可选参数不在末尾时抛异常
     * @return void
     */
    public function testOptionalParameterMustBeAtEnd(): void {
        $router=new Router();
        $this->expectException(RouteException::class);
        $router->get('/bad/{x?}/tail',array('C','index'));
    }

    /**
     * 测试多个末尾可选参数(递进匹配)
     * @return void
     */
    public function testMultipleOptionalParameters(): void {
        $router=new Router();
        $router->get('/a/{b?}/{c?}',array('C','x'))->name('a');
        $this->assertSame(array(),$router->find('GET','/a')[1]);
        $this->assertSame(array('b'=>'1'),$router->find('GET','/a/1')[1]);
        $this->assertSame(array('b'=>'1','c'=>'2'),$router->find('GET','/a/1/2')[1]);
        $this->assertNull($router->find('GET','/a/1/2/3'));
        // 反向生成: 按顺序提供, 缺省则整段省略
        $this->assertSame('/a',$router->url('a'));
        $this->assertSame('/a/1',$router->url('a',array('b'=>'1')));
        $this->assertSame('/a/1/2',$router->url('a',array('b'=>'1','c'=>'2')));
    }

    /**
     * 测试省略靠前的可选参数后不得再提供靠后的
     * @return void
     */
    public function testOptionalParameterOrderViolation(): void {
        $router=new Router();
        $router->get('/a/{b?}/{c?}',array('C','x'))->name('a');
        $this->expectException(RouteException::class);
        $router->url('a',array('c'=>'2'));
    }

    /**
     * 测试可选参数序列不合法时报错(非 `/` 分隔或其后仍有必填参数)
     * @return void
     */
    public function testInvalidOptionalSequenceThrows(): void {
        $router=new Router();
        try {
            $router->get('/bad/{x?}tail',array('C','index'));
            $this->fail('预期抛出异常');
        } catch(RouteException $e) {
            $this->assertStringContainsString('Optional route parameter',$e->getMessage());
        }
        $this->expectException(RouteException::class);
        $router->get('/bad/{x?}/{y}',array('C','index'));
    }

    /**
     * 测试请求方法枚举注册与旧字符串兼容
     *
     * - 枚举与字符串可混用, 注册表统一存为大写字符串
     * - `Method::ANY` 与 `*` 的通配语义一致
     *
     * @return void
     */
    public function testMethodEnumRegistration(): void {
        $router=new Router();
        $item=$router->match(array(Method::GET,'post'),'/method-enum',array('C','enum'));
        $this->assertSame(array('GET','POST'),$item->getMethods());
        $this->assertNotNull($router->find('GET','/method-enum'));
        $this->assertNotNull($router->find('POST','/method-enum'));
        $this->assertNull($router->find('DELETE','/method-enum'));
        $router->any('/method-any',array('C','any'));
        $this->assertNotNull($router->find('DELETE','/method-any'));
        $this->assertSame('GET',Method::GET->value);
        $this->assertSame('*',Method::ANY->value);
    }

    /**
     * 测试请求方法归一化去除空白并拒绝空值与非字符串
     *
     * @return void
     */
    public function testMethodNormalizeRejectsInvalidInput(): void {
        $this->assertSame('GET',Method::normalize('get'));
        $this->assertSame('GET',Method::normalize(' get '));
        $this->assertSame('GET',Method::normalize(Method::GET));
        foreach(array('','   ',"\t\n",123,null,array()) as $invalid) {
            try {
                Method::normalize($invalid);
                $this->fail('非法请求方法应当抛 InvalidArgumentException');
            } catch(InvalidArgumentException $e) {
                $this->assertNotSame('',$e->getMessage());
            }
        }
    }

    /**
     * 测试方法型路由注解注册与叠加
     *
     * @return void
     */
    public function testMethodTypeRouteAttributes(): void {
        $router=new Router();
        $router->registerAttributes(array(MethodRouteController::class));
        foreach(array(
            'GET'=>'/mg',
            'POST'=>'/mp',
            'PUT'=>'/mu',
            'PATCH'=>'/mpa',
            'DELETE'=>'/md',
            'OPTIONS'=>'/mo',
        ) as $method=>$path) {
            $found=$router->find($method,$path);
            $this->assertNotNull($found,$method.' '.$path);
            $this->assertSame(array($method),$found[0]->getMethods(),$method.' '.$path);
        }
        // ANY 通配任意请求方法
        $any=$router->find('PATCH','/ma');
        $this->assertNotNull($any);
        $this->assertSame(array('*'),$any[0]->getMethods());
        // 路由名与反向生成
        $this->assertSame('/mg',$router->url('method.get'));
        // 同一方法叠加两个不同请求方法
        $shared=$router->find('GET','/shared');
        $this->assertNotNull($shared);
        $this->assertNotNull($router->find('POST','/shared'));
        // bind 与 #[Route] 行为一致
        $bound=$router->find('GET','/param/9');
        $this->assertNotNull($bound);
        $this->assertSame(array('id'=>'user_id'),$bound[0]->getBindings());
    }

    /**
     * 测试任意请求方法
     * @return void
     */
    public function testArbitraryMethod(): void {
        $router=new Router();
        $router->match(array('PROPFIND'),'/dav',array('C','dav'));
        $this->assertNotNull($router->find('PROPFIND','/dav'));
        $this->assertNull($router->find('GET','/dav'));
    }

    /**
     * 测试控制器级分组属性(前缀 + 中间件 + 命名 + 可选参数 + 多路径)
     * @return void
     */
    public function testControllerGroupAttribute(): void {
        $router=new Router();
        $router->registerAttributes(array(GroupedController::class));
        // 前缀生效: 方法只声明子路径
        $found=$router->find('GET','/g');
        $this->assertNotNull($found);
        $this->assertSame('hello',$found[0]->getHandler()[1]);
        $this->assertSame(array(),$found[1]);
        $this->assertSame(array('name'=>'x'),$router->find('GET','/g/x')[1]);
        // 分组中间件继承到该控制器下的路由
        $this->assertSame(array(FirstMiddleware::class),$found[0]->getMiddlewares());
        // 类级 #[RouteGroup] 的中间件归入分组层(路由层为空)
        $this->assertSame(array(FirstMiddleware::class),$found[0]->getGroupMiddlewares());
        $this->assertSame(array(),$found[0]->getRouteMiddlewares());
        // 命名可用于反向生成
        $this->assertSame('/g',$router->url('g.hello'));
        $this->assertSame('/g/y',$router->url('g.hello',array('name'=>'y')));
        // 同一处理器的多条路径
        $this->assertSame($router->find('GET','/g/a')[0]->getHandler(),$router->find('GET','/g/b')[0]->getHandler());
    }

    /**
     * 测试更具体的同级路由优先于通用路由
     *
     * - 通用路由先注册也不应遮蔽更具体的同级路由
     *
     * @return void
     */
    public function testSpecificRouteWinsOverCatchAll(): void {
        $router=new Router();
        $router->get('/index/{name?}',array('C','home'));
        $router->get('/index/urlDemo/{name?}',array('C','url_demo'));
        $this->assertSame(array('C','url_demo'),$router->find('GET','/index/urlDemo')[0]->getHandler());
        $this->assertSame(array('C','url_demo'),$router->find('GET','/index/urlDemo/x')[0]->getHandler());
        $this->assertSame(array('C','home'),$router->find('GET','/index')[0]->getHandler());
        $this->assertSame(array('C','home'),$router->find('GET','/index/other')[0]->getHandler());
    }

    /**
     * 测试重复注册(路径与方法均相同)时抛异常
     * @return void
     */
    public function testDuplicateRouteThrows(): void {
        $router=new Router();
        $router->get('/dup',array('C','a'));
        $this->expectException(RouteException::class);
        $router->get('/dup',array('C','b'));
    }

    /**
     * 测试等价动态路由(匹配形状相同)时抛异常
     * @return void
     */
    public function testEquivalentDynamicRouteThrows(): void {
        $router=new Router();
        $router->get('/user/{id}',array('C','a'));
        $this->expectException(RouteException::class);
        $router->get('/user/{uid}',array('C','b'));
    }

    /**
     * 测试同路径不同方法不算冲突
     * @return void
     */
    public function testSamePathDifferentMethodsAllowed(): void {
        $router=new Router();
        $router->get('/same',array('C','index'));
        $router->post('/same',array('C','store'));
        $this->assertSame(array('C','index'),$router->find('GET','/same')[0]->getHandler());
        $this->assertSame(array('C','store'),$router->find('POST','/same')[0]->getHandler());
    }

    /**
     * 测试不限方法的路由与具体方法冲突
     * @return void
     */
    public function testAnyConflictsWithSpecificMethod(): void {
        $router=new Router();
        $router->get('/mix',array('C','index'));
        $this->expectException(RouteException::class);
        $router->any('/mix',array('C','any'));
    }

    /**
     * 测试静态路径与含参路径并存(不算冲突, 匹配时静态优先)
     * @return void
     */
    public function testStaticAndDynamicNotConflict(): void {
        $router=new Router();
        $router->get('/thing/{id}',array('C','show'));
        $router->get('/thing/new',array('C','create'));
        $this->assertSame(array('C','create'),$router->find('GET','/thing/new')[0]->getHandler());
        $this->assertSame(array('C','show'),$router->find('GET','/thing/9')[0]->getHandler());
    }

    /**
     * 测试属性声明与已注册路由冲突时抛异常
     * @return void
     */
    public function testAttributeConflictThrows(): void {
        $router=new Router();
        // RouteController::hello 上声明了 #[Route('GET','/hello/{name}')]
        $router->get('/hello/{name}',array('C','show'));
        $this->expectException(RouteException::class);
        $router->registerAttributes(array(RouteController::class));
    }

    /**
     * 测试末尾 `*` 通配糖等价于 `{any?:.*}`
     * @return void
     */
    public function testWildcardSugar(): void {
        $sugar=new Router();
        $sugar->get('/files/*',array('C','f'));
        $explicit=new Router();
        $explicit->get('/files/{any?:.*}',array('C','f'));
        foreach(array('/files','/files/a','/files/a/b') as $uri) {
            $found=$sugar->find('GET',$uri);
            $this->assertNotNull($found,$uri);
            $this->assertSame($found[0]->getShape(),$explicit->find('GET',$uri)[0]->getShape(),$uri);
        }
    }

    /**
     * 测试通配符不在末尾时抛异常
     * @return void
     */
    public function testWildcardMustBeAtEnd(): void {
        $router=new Router();
        $this->expectException(RouteException::class);
        $router->get('/a/*/b',array('C','x'));
    }

    /**
     * 测试 HEAD 由 GET 路由承接
     * @return void
     */
    public function testHeadServedByGet(): void {
        $router=new Router();
        $router->get('/h',array('C','x'));
        $this->assertNotNull($router->find('HEAD','/h'));
        // 汇总允许方法时一并列出 HEAD
        $this->assertSame(array('GET','HEAD'),$router->allowedMethods('/h'));
    }

    /**
     * 测试汇总路径允许的方法
     * @return void
     */
    public function testAllowedMethods(): void {
        $router=new Router();
        $router->post('/m',array('C','post'));
        $router->delete('/m',array('C','del'));
        $this->assertSame(array('DELETE','POST'),$router->allowedMethods('/m'));
        // 路径不存在
        $this->assertSame(array(),$router->allowedMethods('/nope'));
        // 不限方法的路由无须汇总
        $any=new Router();
        $any->any('/m',array('C','any'));
        $this->assertSame(array(),$any->allowedMethods('/m'));
    }

    /**
     * 测试 current() 返回最近命中的路由
     * @return void
     */
    public function testCurrentRoute(): void {
        $router=new Router();
        $router->get('/c',array('C','x'))->name('c');
        $this->assertNull($router->current());
        $router->find('GET','/c');
        $this->assertSame('c',$router->current()->getName());
        // 未命中时必须复位, 否则调用方会读到上一次命中的路由
        $router->find('GET','/missing');
        $this->assertNull($router->current());
        // 请求结束可显式清理最近命中结果
        $router->find('GET','/c');
        $this->assertNotNull($router->current());
        $router->resetCurrent();
        $this->assertNull($router->current());
    }

    /**
     * 测试路由名重复时抛异常
     * @return void
     */
    public function testDuplicateRouteNameThrows(): void {
        $router=new Router();
        $router->get('/n1',array('C','a'))->name('dup');
        $router->get('/n2',array('C','b'))->name('dup');
        $this->expectException(RouteException::class);
        $router->assertNamesUnique();
    }

    /**
     * 测试显式空路由名在设置时被拒绝
     *
     * @return void
     */
    public function testEmptyRouteNameThrows(): void {
        $router=new Router();
        $route=$router->get('/empty-name',array('C','x'));

        $this->expectException(RouteException::class);
        $this->expectExceptionMessage('Route name must not be empty.');
        $route->name('');
    }

    /**
     * 测试省略路由名仍表示未命名
     *
     * @return void
     */
    public function testOmittedRouteNameRemainsUnnamed(): void {
        $router=new Router();
        $route=$router->get('/unnamed',array('C','x'));

        $this->assertNull($route->getName());
        $this->assertFalse($router->has(''));
    }

    /**
     * 测试属性路由的显式空名在装配期被拒绝
     *
     * @return void
     */
    public function testEmptyRouteNameAttributeThrows(): void {
        $router=new Router();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Route name must not be empty.');
        $router->registerAttributes(array(EmptyRouteNameController::class));
    }

    /**
     * 测试反向生成校验参数约束
     * @return void
     */
    public function testBuildUriValidatesConstraint(): void {
        $router=new Router();
        $router->get('/u/{id:\d+}',array('C','s'))->name('u');
        $this->assertSame('/u/42',$router->url('u',array('id'=>42)));
        $this->expectException(RouteException::class);
        $router->url('u',array('id'=>'abc'));
    }

    /**
     * 测试自定义约束的反向生成结果可被自身路由命中
     *
     * @return void
     */
    public function testBuildUriRoundTripsCustomConstraint(): void {
        $router=new Router();
        $router->get('/tag/{name:[a-z+]+}',array('C','s'))->name('tag');

        $url=$router->url('tag',array('name'=>'c++'));
        $this->assertSame('/tag/c%2B%2B',$url);

        $found=$router->find('GET',$url);
        $this->assertNotNull($found);
        $this->assertSame(array('name'=>'c++'),$found[1]);
    }

    /**
     * 测试 apiResource(不含 create/edit 表单页)
     * @return void
     */
    public function testApiResource(): void {
        $router=new Router();
        $router->apiResource('/article',ApiResourceController::class);
        $this->assertCount(5,$router->getRoutes());
        $this->assertSame('index',$router->find('GET','/article')[0]->getHandler()[1]);
        $this->assertSame('store',$router->find('POST','/article')[0]->getHandler()[1]);
        $this->assertSame('show',$router->find('GET','/article/5')[0]->getHandler()[1]);
        $this->assertSame('update',$router->find('PUT','/article/5')[0]->getHandler()[1]);
        $this->assertSame('destroy',$router->find('DELETE','/article/5')[0]->getHandler()[1]);
        $this->assertSame('/article/5',$router->url('article.show',array('id'=>5)));
        // 不含表单页路由名
        $names=array();
        foreach($router->getRoutes() as $item)
            if($item->getName()!==null)
                $names[]=$item->getName();
        $this->assertNotContains('article.create',$names);
        $this->assertNotContains('article.edit',$names);
    }

    /**
     * 测试类级 API 资源注解
     *
     * - `#[ApiResource]` 复用 apiResource() 的五个动作
     * - 不生成 create/edit 表单页
     *
     * @return void
     */
    public function testApiResourceAttribute(): void {
        $router=new Router();
        $router->registerAttributes(array(ApiResourceController::class));
        $this->assertCount(5,$router->getRoutes());
        $this->assertSame('index',$router->find('GET','/files')[0]->getHandler()[1]);
        $this->assertSame('store',$router->find('POST','/files')[0]->getHandler()[1]);
        $this->assertSame('show',$router->find('GET','/files/5')[0]->getHandler()[1]);
        $this->assertSame('update',$router->find('PUT','/files/5')[0]->getHandler()[1]);
        $this->assertSame('destroy',$router->find('DELETE','/files/5')[0]->getHandler()[1]);
        $this->assertSame('/files/5',$router->url('files.show',array('id'=>5)));
        $names=array();
        foreach($router->getRoutes() as $item)
            if($item->getName()!==null)
                $names[]=$item->getName();
        $this->assertNotContains('files.create',$names);
        $this->assertNotContains('files.edit',$names);
    }

    /**
     * 测试集中式路由文件加载
     * @return void
     */
    public function testLoadRouteFile(): void {
        $file=tempnam(sys_get_temp_dir(),'route_');
        file_put_contents(
            $file,
            "<?php\nreturn function(\\AdminService\\Router\\Router \$router): void {\n"
            ."    \$router->get('/from-file',array('C','file'));\n"
            ."};\n"
        );
        $router=new Router();
        $router->load($file);
        unlink($file);
        $this->assertNotNull($router->find('GET','/from-file'));
    }

    /**
     * 测试路由文件中的显式空名被拒绝
     * @return void
     */
    public function testLoadRouteFileRejectsEmptyRouteName(): void {
        $file=tempnam(sys_get_temp_dir(),'route_');
        file_put_contents(
            $file,
            "<?php\nreturn function(\\AdminService\\Router\\Router \$router): void {\n"
            ."    \$router->get('/empty-name',array('C','file'))->name('');\n"
            ."};\n"
        );
        $router=new Router();
        $this->expectException(RouteException::class);
        $this->expectExceptionMessage('Route name must not be empty.');
        try {
            $router->load($file);
        } finally {
            unlink($file);
        }
    }

    /**
     * 测试路由文件未返回可调用结构时抛异常
     * @return void
     */
    public function testLoadRouteFileWithoutCallableThrows(): void {
        $file=tempnam(sys_get_temp_dir(),'route_');
        file_put_contents($file,"<?php\n// 未返回闭包\n");
        $router=new Router();
        $this->expectException(RouteException::class);
        try {
            $router->load($file);
        } finally {
            unlink($file);
        }
    }

    /**
     * 测试路由文件不存在时抛异常
     * @return void
     */
    public function testLoadMissingRouteFile(): void {
        $router=new Router();
        $this->expectException(RouteException::class);
        $router->load(__DIR__.'/no-such-routes.php');
    }

    /**
     * 显式 HEAD 路由不能被后注册的 GET 兜底覆盖
     *
     * @return void
     */
    public function testExplicitHeadRouteKeepsPriorityOverGetFallback(): void {
        $router=new Router();
        $router->add(array('HEAD'),'/head-priority',array('C','head'));
        $router->get('/head-priority',array('C','get'));

        $this->assertSame(array('C','head'),$router->find('HEAD','/head-priority')[0]->getHandler());

        $reverse=new Router();
        $reverse->get('/head-priority',array('C','get'));
        $reverse->add(array('HEAD'),'/head-priority',array('C','head'));
        $this->assertSame(array('C','head'),$reverse->find('HEAD','/head-priority')[0]->getHandler());
    }

    /**
     * 动态路径上的显式 HEAD 路由优先于 GET 回退
     *
     * @return void
     */
    public function testExplicitDynamicHeadRouteKeepsPriorityOverGetFallback(): void {
        $router=new Router();
        $router->get('/items/{id}',array(RouteController::class,'hello'));
        $router->add(array('HEAD'),'/items/{id}',array(RouteController::class,'ignored'));
        $this->assertSame(
            array(RouteController::class,'ignored'),
            $router->find('HEAD','/items/7')[0]->getHandler()
        );

        $imported=new Router();
        $imported->import($router->export());
        $this->assertSame(
            array(RouteController::class,'ignored'),
            $imported->find('HEAD','/items/7')[0]->getHandler()
        );
    }

    /**
     * 控制器中间件支持已实例化对象, 不能被强转数组后丢弃
     *
     * @return void
     */
    public function testControllerMiddlewareAcceptsObjectInstance(): void {
        $middleware=new FirstMiddleware();
        $route=new RouteItem(array('GET'),'/middleware-object',function(): void {});

        $this->assertSame(array($middleware),$route->compileControllerMiddlewares($middleware));
    }

    /**
     * 测试: 通配(首段为参数)路由与首段桶内路由按全局具体度排序
     *
     * - `/{module}/detail/{id}` 字面量更长, 同命中时必须先于 `/user/{any?:.*}`
     * - 分桶匹配若只按桶分组、丢失跨桶全局序, 此用例失败
     *
     * @return void
     */
    public function testDynamicCatchallOutranksBucketWhenMoreLiteral(): void {
        $router=new Router();
        $router->get('/user/*',array('C','bucket'))->name('bucket');
        $router->get('/{module}/detail/{id}',array('C','catchall'))->name('catchall');

        $found=$router->find('GET','/user/detail/9');
        $this->assertSame(array('C','catchall'),$found[0]->getHandler());
        $this->assertSame(array('module'=>'user','id'=>'9'),$found[1]);
    }

    /**
     * 测试: 桶内路由字面量更长时先于通配路由
     *
     * @return void
     */
    public function testDynamicBucketOutranksCatchallWhenMoreLiteral(): void {
        $router=new Router();
        $router->get('/{a}/{b}/{c}',array('C','catchall'))->name('catchall');
        $router->get('/user/detail/{id}',array('C','bucket'))->name('bucket');

        $found=$router->find('GET','/user/detail/9');
        $this->assertSame(array('C','bucket'),$found[0]->getHandler());
        $this->assertSame(array('id'=>'9'),$found[1]);
    }

    /**
     * 测试: 字面量与参数数同键时按注册序取舍(通配路由 vs 桶内路由)
     *
     * @return void
     */
    public function testDynamicTieBreaksByRegistrationOrderAcrossBuckets(): void {
        $first=new Router();
        $first->get('/{y}/aa',array('C','catchall_first'));
        $first->get('/aa/{x}',array('C','bucket_second'));
        $this->assertSame(
            array('C','catchall_first'),
            $first->find('GET','/aa/aa')[0]->getHandler()
        );

        $second=new Router();
        $second->get('/aa/{x}',array('C','bucket_first'));
        $second->get('/{y}/aa',array('C','catchall_second'));
        $this->assertSame(
            array('C','bucket_first'),
            $second->find('GET','/aa/aa')[0]->getHandler()
        );
    }

    /**
     * 测试: 百分号编码的首段经解码候选命中对应桶
     *
     * - 路由字面量 `hello world` 落在解码后的桶; 原始候选的桶不存在
     *
     * @return void
     */
    public function testDynamicBucketResolvedViaDecodedCandidate(): void {
        $router=new Router();
        $router->get('/hello world/{id}',array('C','space'))->name('space');

        $found=$router->find('GET','/hello%20world/9');
        $this->assertSame(array('C','space'),$found[0]->getHandler());
        $this->assertSame(array('id'=>'9'),$found[1]);
    }

    /**
     * 测试: 路由字面量本身含百分号编码时按原始候选命中
     *
     * @return void
     */
    public function testDynamicBucketWithPercentEncodedLiteralMatchesRawCandidate(): void {
        $router=new Router();
        $router->get('/a%20b/{id}',array('C','encoded'))->name('encoded');

        $found=$router->find('GET','/a%20b/5');
        $this->assertSame(array('C','encoded'),$found[0]->getHandler());
        $this->assertSame(array('id'=>'5'),$found[1]);
    }

    /**
     * 测试: 占位符嵌入段中的路由归入通配桶仍可命中
     *
     * - 首段 `pre{name}` 无法用首段字面量定位桶, 不得因分桶而漏匹配
     *
     * @return void
     */
    public function testDynamicRouteWithParamInsideFirstSegmentStillMatches(): void {
        $router=new Router();
        $router->get('/pre{name}/x',array('C','partial'))->name('partial');

        $found=$router->find('GET','/prefix/x');
        $this->assertSame(array('C','partial'),$found[0]->getHandler());
        $this->assertSame(array('name'=>'fix'),$found[1]);
    }

    /**
     * 测试: 通配糖路由按首段字面量分桶, 匹配自身与任意深度子路径
     *
     * @return void
     */
    public function testDynamicWildcardSugarMatchesViaFirstSegmentBucket(): void {
        $router=new Router();
        $router->get('/files/*',array('C','files'))->name('files');

        $this->assertSame(array(),$router->find('GET','/files')[1]);
        $this->assertSame(array('any'=>'a/b/c'),$router->find('GET','/files/a/b/c')[1]);
        $this->assertNull($router->find('GET','/file/x'));
    }

    /**
     * 测试: 多桶下命中各自的路由, 未注册桶只剩通配路由兜底
     *
     * @return void
     */
    public function testDynamicBucketsRouteToTheirOwnHandlers(): void {
        $router=new Router();
        for($i=0;$i<12;$i++)
            $router->get('/mod'.$i.'/{id}',array('C','mod'.$i));
        $router->get('/{a}/{b}',array('C','fallback'));

        foreach(array(0,4,11) as $i) {
            $found=$router->find('GET','/mod'.$i.'/77');
            $this->assertSame(array('C','mod'.$i),$found[0]->getHandler());
            $this->assertSame(array('id'=>'77'),$found[1]);
        }
        $fallback=$router->find('GET','/unknown/thing');
        $this->assertSame(array('C','fallback'),$fallback[0]->getHandler());
        $this->assertSame(array('a'=>'unknown','b'=>'thing'),$fallback[1]);
    }

    /**
     * 测试: 根路径不会被动态路由命中
     *
     * @return void
     */
    public function testDynamicRoutesNeverMatchRootUri(): void {
        $router=new Router();
        $router->get('/{a}/{b}',array('C','two'));

        $this->assertNull($router->find('GET','/'));
    }

}
