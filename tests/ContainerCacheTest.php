<?php

namespace Tests;

use PHPUnit\Framework\TestCase;

use AdminService\Config\Repository;
use AdminService\Container;
use AdminService\ContainerMetadata;
use AdminService\ReflectionCache;
use Tests\Fixtures\ConfigConsumer;
use Tests\Fixtures\UserInfo;
use Tests\Fixtures\UserProfile;

use function array_column;
use function clearstatcache;
use function file_get_contents;
use function file_put_contents;
use function filemtime;
use function is_dir;
use function is_file;
use function is_link;
use function mkdir;
use function rmdir;
use function scandir;
use function sys_get_temp_dir;
use function touch;
use function uniqid;
use function unlink;
use function var_export;

/**
 * 容器反射元数据编译缓存测试
 *
 * - 无注解类不产生注入项
 * - 属性 / Setter / 初始化方法元数据可命中
 * - 方法参数描述符可命中, 容器装配行为不变
 */
class ContainerCacheTest extends TestCase {

    /**
     * 临时目录
     * @var string
     */
    private string $dir;

    /**
     * 测试配置
     * @var Repository
     */
    private Repository $config;

    /**
     * 每个用例前创建隔离目录与配置
     *
     * @return void
     */
    protected function setUp(): void {
        $this->dir=sys_get_temp_dir().'/adminservice_container_cache_'.uniqid('',true);
        mkdir($this->dir,0755,true);
        $this->config=new Repository(array(
            'app'=>array('debug'=>false),
            'data'=>array('ext_name'=>'txt','dir_mode'=>0755),
            'log'=>array('path'=>'test-log'),
            'cache'=>array(
                'path'=>$this->dir.'/cache',
                'dir_mode'=>0755,
                'compile'=>array(
                    'enabled'=>true,
                    'mode'=>'always',
                    'config'=>true,
                    'route'=>true,
                    'container'=>true
                )
            )
        ));
    }

    /**
     * 每个用例后清理临时目录
     *
     * @return void
     */
    protected function tearDown(): void {
        $this->removePath($this->dir);
    }

    /**
     * 测试: 注解成员与方法参数写入容器元数据
     *
     * @return void
     */
    public function testMetadataCollectsAnnotatedMembersAndParams(): void {
        $metadata=new ContainerMetadata(new ReflectionCache(),$this->config);

        $userInfo=$metadata->getClass(UserInfo::class);
        $this->assertEqualsCanonicalizing(array('name','status','id'),array_column($userInfo['properties'],'name'));
        $this->assertSame(array(),$userInfo['methods']);

        $profile=$metadata->getClass(UserProfile::class);
        $this->assertSame(array(),$profile['properties']);
        $this->assertEqualsCanonicalizing(array('init'),$profile['methods']);
        $this->assertEqualsCanonicalizing(array('boot'),$profile['setters']);

        $consumer=$metadata->getClass(ConfigConsumer::class);
        $this->assertContains('ext_name',array_column($consumer['properties'],'name'));
        $this->assertContains('setLogPath',$consumer['setters']);

        $params=$metadata->methodParams(new \ReflectionMethod(ConfigConsumer::class,'methodParamInjected'));
        $this->assertSame(array('ext','explicit'),array_column($params,'name'));
        $this->assertSame('data.ext_name',$params[0]['config']['key']);
        $this->assertSame(array('string'),$params[0]['types']);

        $cached=include $this->dir.'/cache/compile/container.cache.php';
        $this->assertSame(array(),$cached['payload']['classes'],'首次加载不应因扫描单个类就写入类元数据');
        $metadata->flush();
        $this->assertFileExists($this->dir.'/cache/compile/container.cache.php');
        $cached=include $this->dir.'/cache/compile/container.cache.php';
        $this->assertArrayHasKey(UserInfo::class,$cached['payload']['classes']);
    }

    /**
     * 测试: 关闭容器编译缓存时不写文件
     *
     * @return void
     */
    public function testContainerCacheOffDoesNotWrite(): void {
        $config=new Repository(array(
            'app'=>array('debug'=>false),
            'cache'=>array(
                'path'=>$this->dir.'/cache-off',
                'compile'=>array(
                    'enabled'=>true,
                    'mode'=>'off',
                    'container'=>true
                )
            )
        ));
        $metadata=new ContainerMetadata(new ReflectionCache(),$config);
        $metadata->getClass(UserInfo::class);
        $metadata->flush();

        $this->assertFileDoesNotExist($this->dir.'/cache-off/compile/container.cache.php');
    }

    /**
     * 测试: 新的元数据实例可从缓存恢复
     *
     * @return void
     */
    public function testMetadataReloadsFromCache(): void {
        $first=new ContainerMetadata(new ReflectionCache(),$this->config);
        $expected=$first->getClass(UserInfo::class);
        $first->flush();

        $second=new ContainerMetadata(new ReflectionCache(),$this->config);
        $this->assertSame($expected,$second->getClass(UserInfo::class));
        $this->assertFileExists($this->dir.'/cache/compile/container.cache.php');
    }

    /**
     * 测试: 同一配置下复用源文件校验结果
     *
     * @return void
     */
    public function testMetadataCachesSourceValidationMode(): void {
        $config=new class($this->dir.'/cache-spy') implements \base\ConfigInterface {
            private string $cache_path;
            public int $reads=0;

            public function __construct(string $cache_path) {
                $this->cache_path=$cache_path;
            }

            public function get(string $key,mixed $default=null): mixed {
                $this->reads++;
                return match($key) {
                    'app.debug'=>true,
                    'cache.path'=>$this->cache_path,
                    'cache.compile.enabled'=>true,
                    'cache.compile.mode'=>'always',
                    'cache.compile.container'=>true,
                    default=>$default
                };
            }

            public function has(string $key): bool {
                return false;
            }

            public function all(): array {
                return array();
            }
        };

        $metadata=new ContainerMetadata(new ReflectionCache(),$config);
        $metadata->getClass(UserInfo::class);
        $metadata->getClass(UserInfo::class);
        $reads=$config->reads;
        $metadata->getClass(UserInfo::class);

        $this->assertSame($reads,$config->reads,'同一配置下不应重复解析源文件校验模式');
    }

    /**
     * 测试: auto + 非 debug 直接信任已加载元数据, 不探测源文件
     *
     * @return void
     */
    public function testAutoProductionTrustsCachedMetadataWithoutSourceStat(): void {
        $short='ContainerCacheTemp'.uniqid();
        $class='Tests\\CacheTemp\\'.$short;
        $source=$this->dir.'/'.$short.'.php';
        file_put_contents(
            $source,
            "<?php\nnamespace Tests\\CacheTemp;\n\nuse base\\Attribute\\AutowireProperty;\n\nclass {$short} {\n    #[AutowireProperty(\\stdClass::class)]\n    public mixed \$dependency=null;\n}\n"
        );
        require $source;

        $config=new Repository(array(
            'app'=>array('debug'=>false),
            'cache'=>array(
                'path'=>$this->dir.'/cache-auto',
                'compile'=>array(
                    'enabled'=>true,
                    'mode'=>'auto',
                    'container'=>true
                )
            )
        ));
        $first=new ContainerMetadata(new ReflectionCache(),$config);
        $first->getClass($class);
        $first->flush();

        $cache_file=$this->dir.'/cache-auto/compile/container.cache.php';
        $cached=include $cache_file;
        $sentinel=array(array('name'=>'sentinel','declaring'=>$class));
        $cached['payload']['classes'][$class]['properties']=$sentinel;
        file_put_contents($cache_file,"<?php\n\nreturn ".var_export($cached,true).";\n");
        unlink($source);

        $second=new ContainerMetadata(new ReflectionCache(),$config);
        $this->assertSame($sentinel,$second->getClass($class)['properties']);
    }

    /**
     * 测试: 零探测模式下诊断仍比对类源文件指纹并报告过期
     *
     * - 读取路径零探测不变(另行用例钉住); `inspect()` 无条件比对源文件
     *
     * @return void
     */
    public function testInspectDetectsSourceChangeInZeroProbeMode(): void {
        $short='ContainerCacheZeroProbe'.uniqid();
        $class='Tests\\CacheTemp\\'.$short;
        $source=$this->dir.'/'.$short.'.php';
        file_put_contents(
            $source,
            "<?php\nnamespace Tests\\CacheTemp;\n\nclass {$short} {\n    public mixed \$dependency=null;\n}\n"
        );
        require $source;

        $config=new Repository(array(
            'app'=>array('debug'=>false),
            'cache'=>array(
                'path'=>$this->dir.'/cache-zeroprobe',
                'compile'=>array(
                    'enabled'=>true,
                    'mode'=>'auto',
                    'container'=>true
                )
            )
        ));
        $first=new ContainerMetadata(new ReflectionCache(),$config);
        $first->getClass($class);
        $first->flush();
        $this->assertSame('valid',$first->inspect()['status']);

        file_put_contents(
            $source,
            "<?php\nnamespace Tests\\CacheTemp;\n\nclass {$short} {\n    public mixed \$dependencz=null;\n}\n"
        );
        clearstatcache(true,$source);

        $status=$first->inspect();
        $this->assertSame('stale',$status['status'],'零探测模式下诊断仍应比对类源文件指纹');
        $this->assertSame('容器类源文件已变化',$status['reason']);
    }

    /**
     * 测试: 校验模式在源文件变化后重建元数据
     *
     * @return void
     */
    public function testValidationModeRebuildsWhenSourceChanges(): void {
        $short='ContainerCacheValidation'.uniqid();
        $class='Tests\\CacheTemp\\'.$short;
        $source=$this->dir.'/'.$short.'.php';
        file_put_contents(
            $source,
            "<?php\nnamespace Tests\\CacheTemp;\n\nuse base\\Attribute\\AutowireProperty;\n\nclass {$short} {\n    #[AutowireProperty(\\stdClass::class)]\n    public mixed \$dependency=null;\n}\n"
        );
        require $source;

        $config=new Repository(array(
            'app'=>array('debug'=>false),
            'cache'=>array(
                'path'=>$this->dir.'/cache-validation',
                'compile'=>array(
                    'enabled'=>true,
                    'mode'=>'always',
                    'container'=>true
                )
            )
        ));
        $first=new ContainerMetadata(new ReflectionCache(),$config);
        $first->getClass($class);
        $first->flush();

        $cache_file=$this->dir.'/cache-validation/compile/container.cache.php';
        $cached=include $cache_file;
        $cached['payload']['classes'][$class]['properties']=array(array('name'=>'sentinel','declaring'=>$class));
        file_put_contents($cache_file,"<?php\n\nreturn ".var_export($cached,true).";\n");
        file_put_contents($source,"\n",FILE_APPEND);

        $second=new ContainerMetadata(new ReflectionCache(),$config);
        $this->assertSame(
            array(array('name'=>'dependency','declaring'=>$class)),
            $second->getClass($class)['properties']
        );
    }

    /**
     * 测试: 同秒同长度的源文件修改仍使元数据失效
     *
     * @return void
     */
    public function testValidationRebuildsOnSameSecondSameSizeChange(): void {
        $short='ContainerCacheSameSize'.uniqid();
        $class='Tests\\CacheTemp\\'.$short;
        $source=$this->dir.'/'.$short.'.php';
        file_put_contents(
            $source,
            "<?php\nnamespace Tests\\CacheTemp;\n\nuse base\\Attribute\\AutowireProperty;\n\nclass {$short} {\n    #[AutowireProperty(\\stdClass::class)]\n    public mixed \$dependency=null;\n}\n"
        );
        require $source;

        $config=new Repository(array(
            'app'=>array('debug'=>false),
            'cache'=>array(
                'path'=>$this->dir.'/cache-samesize',
                'compile'=>array(
                    'enabled'=>true,
                    'mode'=>'always',
                    'container'=>true
                )
            )
        ));
        $first=new ContainerMetadata(new ReflectionCache(),$config);
        $first->getClass($class);
        $first->flush();

        $cache_file=$this->dir.'/cache-samesize/compile/container.cache.php';
        $cached=include $cache_file;
        $cached['payload']['classes'][$class]['properties']=array(array('name'=>'sentinel','declaring'=>$class));
        file_put_contents($cache_file,"<?php\n\nreturn ".var_export($cached,true).";\n");

        // 同长度改名属性并强制回写原 mtime, 类已加载, 重建仍从反射读到原属性名
        $mtime=filemtime($source);
        file_put_contents($source,str_replace('$dependency','$dependencz',file_get_contents($source)));
        touch($source,$mtime);
        clearstatcache(true,$source);

        $second=new ContainerMetadata(new ReflectionCache(),$config);
        $this->assertSame(
            array(array('name'=>'dependency','declaring'=>$class)),
            $second->getClass($class)['properties'],
            '同秒同长度修改应重建元数据'
        );
    }

    /**
     * 测试: fork 共享容器元数据, 避免每次请求重新 include/stat
     *
     * @return void
     */
    public function testForkSharesContainerMetadata(): void {
        $container=new Container();
        $child=$container->fork();
        $property=new \ReflectionProperty(Container::class,'metadata');
        $property->setAccessible(true);

        $this->assertSame($property->getValue($container),$property->getValue($child));
    }

    /**
     * 测试: 容器装配仍按元数据完成
     *
     * @return void
     */
    public function testContainerUsesMetadataWithoutBehaviorChange(): void {
        $container=new Container();
        $container->instance(\base\ConfigInterface::class,$this->config);
        $consumer=$container->make(ConfigConsumer::class);

        $this->assertSame(0755,$consumer->dir_mode);
        $this->assertSame('txt',$consumer->ext_name);
        $this->assertFileExists($this->dir.'/cache/compile/container.cache.php');
    }

    /**
     * 测试: 预热可以只收集构造函数和指定动作方法
     *
     * @return void
     */
    public function testWarmCanLimitMethodsToActionList(): void {
        $metadata=new ContainerMetadata(new ReflectionCache(),$this->config);
        $result=$metadata->warm(
            array(ConfigConsumer::class),
            array(ConfigConsumer::class=>array('methodParamInjected'=>true))
        );

        $this->assertSame(array(),$result['failed']);
        $cache_file=$this->dir.'/cache/compile/container.cache.php';
        $cached=include $cache_file;
        $params=$cached['payload']['classes'][ConfigConsumer::class]['params'];
        $this->assertArrayHasKey('__construct',$params);
        $this->assertArrayHasKey('methodParamInjected',$params);
        $this->assertArrayNotHasKey('setLogPath',$params);
    }

    /**
     * 回归: 延迟模式在请求结束前不写入已收集的类元数据
     *
     * @return void
     */
    public function testMetadataFlushCanBeDeferredToRequestEnd(): void {
        $container=new Container();
        $container->instance(\base\ConfigInterface::class,$this->config);
        $container->deferMetadataFlush();

        $container->make(ConfigConsumer::class);
        $cache_file=$this->dir.'/cache/compile/container.cache.php';
        $cached=include $cache_file;
        $this->assertSame(array(),$cached['payload']['classes']);

        $this->assertTrue($container->flushMetadata());
        $cached=include $cache_file;
        $this->assertArrayHasKey(ConfigConsumer::class,$cached['payload']['classes']);
    }

    /**
     * 测试: 构造参数对象默认值(枚举 case)不阻断元数据落盘
     *
     * @return void
     */
    public function testObjectParameterDefaultDoesNotBlockFlush(): void {
        $metadata=new ContainerMetadata(new ReflectionCache(),$this->config);
        $method=new \ReflectionMethod(ContainerObjectDefaultService::class,'__construct');
        $metadata->methodParams($method);

        $this->assertTrue($metadata->flush(),'对象默认值应可落盘');
        $cache_file=$this->dir.'/cache/compile/container.cache.php';
        $this->assertFileExists($cache_file);
        $cached=include $cache_file;
        $param=$cached['payload']['classes'][ContainerObjectDefaultService::class]['params']['__construct'][0];
        $this->assertTrue($param['default_object']);
        $this->assertNull($param['default']);
    }

    /**
     * 测试: 从缓存恢复后对象默认值经反射注入
     *
     * @return void
     */
    public function testObjectParameterDefaultRestoredFromCache(): void {
        $first=new ContainerMetadata(new ReflectionCache(),$this->config);
        $method=new \ReflectionMethod(ContainerObjectDefaultService::class,'__construct');
        $first->methodParams($method);
        $this->assertTrue($first->flush());

        $second=new ContainerMetadata(new ReflectionCache(),$this->config);
        $arguments=new \AdminService\ArgumentResolver(new ReflectionCache(),$second);
        $args=$arguments->merge($method->getParameters(),array(),false,$method);
        $this->assertSame(ContainerCacheSuit::Hearts,$args[0]);
    }

    /**
     * 递归删除临时目录
     *
     * @param string $path 文件或目录
     * @return void
     */
    private function removePath(string $path): void {
        if(is_link($path)||is_file($path)) {
            @unlink($path);
            return;
        }
        if(!is_dir($path))
            return;
        $entries=scandir($path);
        if($entries!==false) {
            foreach($entries as $entry) {
                if($entry==='.'||$entry==='..')
                    continue;
                $this->removePath($path.'/'.$entry);
            }
        }
        @rmdir($path);
    }

}

enum ContainerCacheSuit {
    case Hearts;
    case Spades;
}

final class ContainerObjectDefaultService {

    public function __construct(public ContainerCacheSuit $suit=ContainerCacheSuit::Hearts) {
    }

}
