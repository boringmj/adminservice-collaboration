<?php

namespace AdminService;

use AdminService\Cache\CompileStore;
use AdminService\Runtime;
use base\Attribute\AutowireProperty;
use base\Attribute\AutowireSetter;
use base\Attribute\PostConstruct;
use base\Attribute\Config as ConfigAttribute;
use base\Attribute\DtoArray as DtoArrayAttribute;
use base\Attribute\MapFrom as MapFromAttribute;
use base\Attribute\MapTo as MapToAttribute;
use base\Attribute\NonShared as NonSharedAttribute;
use base\Attribute\RequestCacheScope as RequestCacheScopeAttribute;
use base\Attribute\Scene as SceneAttribute;
use base\Attribute\Source as SourceAttribute;
use base\AbstractUploadFiles;
use base\AbstractUploadFilesForm;
use base\ConfigInterface;
use base\Dto\RequestDtoInterface;
use base\Dto\RequestDtoModelInterface;
use base\Dto\RequestDtoSceneValidationInterface;
use base\Dto\ResponseDtoModelInterface;
use BackedEnum;
use Closure;
use ReflectionClass;
use ReflectionFunctionAbstract;
use ReflectionMethod;
use ReflectionParameter;
use ReflectionProperty;

use function array_flip;
use function array_key_exists;
use function array_map;
use function array_unique;
use function array_values;
use function class_exists;
use function count;
use function enum_exists;
use function interface_exists;
use function is_a;
use function is_array;
use function is_object;
use function is_resource;
use function is_string;
use function is_subclass_of;
use function ltrim;
use function sha1_file;
use function str_replace;
use function strtolower;

/**
 * 容器反射元数据缓存
 *
 * - 缓存类的自动装配成员名与方法参数描述符
 * - debug / always 按自身、父类与 trait 源文件内容指纹校验; 生产 auto 直接信任已加载元数据
 * - 无注解类只记录空列表, 装配时不再扫描全部属性/方法
 * - 元数据先在内存累积, 由容器根构建结束后批量落盘
 *
 * @access public
 * @package AdminService
 * @version 1.0.0
 */
final class ContainerMetadata {

    /**
     * 缓存格式版本
     */
    private const VERSION=13;

    /**
     * 反射缓存
     * @var ReflectionCache
     */
    private ReflectionCache $reflections;

    /**
     * 编译缓存存储
     * @var CompileStore
     */
    private CompileStore $store;

    /**
     * store 是否由构造方注入
     * @var bool
     */
    private bool $store_injected=false;

    /**
     * 元数据缓存使用的配置契约
     * @var ConfigInterface|null
     */
    private ?ConfigInterface $config=null;

    /**
     * 是否已加载磁盘缓存
     * @var bool
     */
    private bool $loaded=false;

    /**
     * 是否有尚未落盘的元数据变更
     * @var bool
     */
    private bool $dirty=false;

    /**
     * 当前配置是否需要校验源文件(null = 尚未解析)
     * @var bool|null
     */
    private ?bool $validate_sources=null;

    /**
     * 已加载的类元数据
     *
     * @var array<string,array{
     *     files:array<string,string>,
     *     properties:array<array{name:string,declaring:string}>,
     *     setters:array<string>,
     *     methods:array<string>,
     *     source:int|null,
     *     params:array<string,array<array<string,mixed>>>
     * }>
     */
    private array $classes=array();

    /**
     * 构造方法
     *
     * @access public
     * @param ReflectionCache|null $reflections 反射缓存
     * @param ConfigInterface|null $config 配置契约(null = 使用门面配置)
     * @param CompileStore|null $store 编译缓存存储(null = 按配置新建)
     */
    public function __construct(?ReflectionCache $reflections=null,?ConfigInterface $config=null,?CompileStore $store=null) {
        $this->reflections=$reflections??new ReflectionCache();
        $this->config=$config;
        $this->store_injected=$store!==null;
        $this->store=$store??new CompileStore($config);
    }

    /**
     * 更新元数据缓存使用的配置
     *
     * - 容器登记配置实例后调用, 避免容器缓存错误回落到全局门面配置
     * - 配置对象变化时清空已加载的类元数据, 下次访问按新 cache.path 重新加载
     *
     * @access public
     * @param ConfigInterface $config 配置契约
     * @return void
     */
    public function setConfig(ConfigInterface $config): void {
        if($this->config===$config)
            return;
        $this->flush();
        $this->config=$config;
        if(!$this->store_injected)
            $this->store=new CompileStore($config);
        $this->loaded=false;
        $this->dirty=false;
        $this->validate_sources=null;
        $this->classes=array();
    }

    /**
     * 获取类的自动装配元数据
     *
     * @access public
     * @param class-string $class 类名
     * @return array{properties:array<array{name:string,declaring:string}>,setters:array<string>,methods:array<string>}
     */
    public function getClass(string $class): array {
        $entry=$this->entry($class);
        return array(
            'properties'=>$entry['properties'],
            'setters'=>$entry['setters'],
            'methods'=>$entry['methods']
        );
    }

    /**
     * 获取方法参数描述符
     *
     * @access public
     * @param ReflectionMethod $method 方法
     * @param class-string|null $target_class 目标类名(继承构造函数时用具体 DTO 类)
     * @return array<array<string,mixed>>
     */
    public function methodParams(ReflectionMethod $method,?string $target_class=null): array {
        if($method->isConstructor()&&$target_class!==null
            &&$target_class!==$method->getDeclaringClass()->getName())
            return $this->constructorParams($target_class);
        $class=$method->getDeclaringClass()->getName();
        $this->entry($class);
        $name=$method->getName();
        if(!isset($this->classes[$class]['params'][$name])
            ||!is_array($this->classes[$class]['params'][$name])) {
            $this->classes[$class]['params'][$name]=$this->buildParams($method,$target_class??$class);
            $this->dirty=true;
        }
        return $this->classes[$class]['params'][$name];
    }

    /**
     * 获取类声明的请求数据区位掩码
     *
     * @access public
     * @param class-string $class 类名
     * @return int|null 位掩码(null = 未声明)
     */
    public function sourceMask(string $class): ?int {
        $entry=$this->entry($class);
        return $entry['source']??null;
    }

    /**
     * 获取构造参数描述符
     *
     * - 无构造函数时返回空数组
     * - 结果与类元数据一起落盘, 并随源文件指纹失效
     *
     * @access public
     * @param class-string $class 类名
     * @return array<array<string,mixed>>
     * @throws Exception 请求 DTO 存在不受支持的参数类型
     */
    public function constructorParams(string $class): array {
        $reflection=$this->reflections->getClass($class);
        $name=$reflection->getName();
        $this->entry($name);
        $constructor=$reflection->getConstructor();
        $declaring=$constructor===null?$name:$constructor->getDeclaringClass()->getName();
        if(!isset($this->classes[$name]['params']['__construct'])
            ||!is_array($this->classes[$name]['params']['__construct'])) {
            $params=$constructor===null?array():$this->buildParams($constructor,$name);
            // 先校验再落盘, 不受支持的声明不写入缓存
            $this->assertConstructorParams($name,$params,$declaring);
            $this->classes[$name]['params']['__construct']=$params;
            $this->dirty=true;
            return $params;
        }
        $params=$this->classes[$name]['params']['__construct'];
        $this->assertConstructorParams($name,$params,$declaring);
        return $params;
    }

    /**
     * 校验 DTO 构造函数参数声明
     *
     * - 请求 DTO 校验参数类型、请求键重复与模型属性重复映射
     * - 响应模型绑定 DTO 校验可变参数与重复源键
     *
     * @access private
     * @param class-string $class DTO 类名
     * @param array<array<string,mixed>> $params 构造参数描述符
     * @param class-string|null $declaring 构造函数声明类(继承构造函数时可能不是 DTO 类本身)
     * @return void
     * @throws Exception 存在不受支持的声明
     */
    private function assertConstructorParams(string $class,array $params,?string $declaring=null): void {
        if(is_subclass_of($class,RequestDtoInterface::class))
            $this->assertDtoConstructorParams($class,$params,$declaring);
        if(is_subclass_of($class,ResponseDtoModelInterface::class))
            $this->assertResponseDtoModelConstructorParams($class,$params);
    }

    /**
     * 校验响应模型绑定 DTO 构造参数声明
     *
     * @access private
     * @param class-string $class DTO 类名
     * @param array<array<string,mixed>> $params 构造参数描述符
     * @return void
     * @throws Exception 可变参数或重复源键
     */
    private function assertResponseDtoModelConstructorParams(string $class,array $params): void {
        $keys=array();
        foreach($params as $meta) {
            $name=(string)($meta['name']??'');
            if(!empty($meta['is_variadic']))
                throw new Exception(
                    'Response DTO "'.$class.'" constructor parameter "'.$name.'" must not be variadic.'
                );
            $map=(string)($meta['map']??'');
            $key=$map===''?$name:$map;
            if(isset($keys[$key]))
                throw new Exception(
                    'Response DTO "'.$class.'" constructor parameter "'.$name.
                    '" maps duplicate source key "'.$key.'".'
                );
            $keys[$key]=true;
        }
    }

    /**
     * 校验请求 DTO 构造参数类型
     *
     * - 只接受具体枚举类; `BackedEnum` / `UnitEnum` / `Enum` 接口与无 backing 枚举直接拒绝
     * - 嵌套 DTO 参数必须是具体且可实例化的类
     * - 对象数组元素类必须是具体且可实例化的请求 DTO 类, 参数类型必须是 array
     * - 可变参数构造函数直接拒绝
     * - 同一构造函数内的字段名映射键不能重复
     *
     * @access private
     * @param class-string $class DTO 类名
     * @param array<array<string,mixed>> $params 构造参数描述符
     * @param class-string|null $declaring 构造函数声明类(继承构造函数时可能不是 DTO 类本身)
     * @return void
     * @throws Exception 存在不受支持的声明
     */
    private function assertDtoConstructorParams(string $class,array $params,?string $declaring=null): void {
        $declaring??=$class;
        $keys=array();
        $model_keys=array();
        foreach($params as $meta) {
            if(!empty($meta['is_variadic']))
                throw new Exception(
                    'Request DTO "'.$class.'" constructor parameter "'.(string)($meta['name']??'').
                    '" must not be variadic.'
                );
            $name=(string)($meta['name']??'');
            if(TypeExpression::hasIntersection((array)($meta['types']??array())))
                throw new Exception(
                    'Request DTO "'.$class.'" parameter "'.$name.'" must not use intersection types.'
                );
            $map=(string)($meta['map']??'');
            $key=$map===''?$name:$map;
            if(isset($keys[$key]))
                throw new Exception(
                    'Request DTO "'.$class.'" constructor parameter "'.$name.
                    '" maps duplicate request key "'.$key.'".'
                );
            $keys[$key]=true;
            if(is_subclass_of($class,RequestDtoModelInterface::class)) {
                $map_to=(string)($meta['map_to']??'');
                $model_key=$map_to===''?$name:$map_to;
                if(isset($model_keys[$model_key]))
                    throw new Exception(
                        'Request DTO "'.$class.'" constructor parameters "'.$model_keys[$model_key].'" and "'.
                        $name.'" map duplicate model attribute "'.$model_key.'".'
                    );
                $model_keys[$model_key]=$name;
            }
            $dto_array=(string)($meta['dto_array']??'');
            if($dto_array!=='') {
                $array_types=array();
                foreach((array)($meta['types']??array()) as $type)
                    if(is_string($type)&&$type!==''&&$type!=='NULL'&&$type!=='mixed')
                        $array_types[]=$type;
                if($array_types!==array('array'))
                    throw new Exception(
                        'Request DTO "'.$class.'" parameter "'.$name.'" with DtoArray must be typed array.'
                    );
                if(interface_exists($dto_array)
                    &&($dto_array===RequestDtoInterface::class||is_subclass_of($dto_array,RequestDtoInterface::class)))
                    throw new Exception(
                        'Request DTO "'.$class.'" parameter "'.$name.
                        '" must use a concrete Request DTO class, "'.$dto_array.'" is an interface.'
                    );
                if(!class_exists($dto_array)||!is_subclass_of($dto_array,RequestDtoInterface::class))
                    throw new Exception(
                        'Request DTO "'.$class.'" parameter "'.$name.
                        '" must use a concrete Request DTO class, "'.$dto_array.'" is not supported.'
                    );
                if(!(new ReflectionClass($dto_array))->isInstantiable())
                    throw new Exception(
                        'Request DTO "'.$class.'" parameter "'.$name.
                        '" must use an instantiable Request DTO class, "'.$dto_array.'" is not instantiable.'
                    );
            }
            $value_types=array();
            $dto_types=array();
            $upload_types=array();
            foreach((array)($meta['types']??array()) as $type) {
                if(!is_string($type)||$type===''||$type==='NULL'||$type==='mixed'||$type==='object')
                    continue;
                $resolved=$type;
                $lower=strtolower($type);
                if($lower==='self'||$lower==='static') {
                    $resolved=$declaring;
                } elseif($lower==='parent') {
                    $parent=(new ReflectionClass($declaring))->getParentClass();
                    if($parent!==false)
                        $resolved=$parent->getName();
                }
                $value_types[]=$resolved;
                if(class_exists($resolved)&&is_subclass_of($resolved,RequestDtoInterface::class))
                    $dto_types[]=$resolved;
                if(class_exists($resolved)
                    &&(is_a($resolved,AbstractUploadFiles::class,true)
                        ||is_a($resolved,AbstractUploadFilesForm::class,true)))
                    $upload_types[]=$resolved;
            }
            if($dto_types!==array()&&count($value_types)>1)
                throw new Exception(
                    'Request DTO "'.$class.'" parameter "'.$name.
                    '" must not combine a nested DTO with other types.'
                );
            if($upload_types!==array()&&count($value_types)>1)
                throw new Exception(
                    'Request DTO "'.$class.'" parameter "'.$name.
                    '" must not combine an upload type with other types.'
                );
            $allowed_upload=array(
                AbstractUploadFiles::class,
                AbstractUploadFilesForm::class,
                UploadFiles::class,
                UploadFilesForm::class
            );
            foreach($upload_types as $upload_type)
                if(!in_array($upload_type,$allowed_upload,true))
                    throw new Exception(
                        'Request DTO "'.$class.'" parameter "'.$name.
                        '" must use AbstractUploadFiles, AbstractUploadFilesForm, '.
                        'AdminService\UploadFiles or AdminService\UploadFilesForm.'
                    );
            if($upload_types!==array()&&($meta['source']??null)!==null)
                throw new Exception(
                    'Request DTO "'.$class.'" parameter "'.$name.
                    '" must not use a parameter-level Source with an upload type.'
                );
            foreach((array)($meta['types']??array()) as $type) {
                if(!is_string($type))
                    continue;
                if($type===''||$type==='NULL'||$type==='mixed'||$type==='object')
                    continue;
                if($type==='BackedEnum'||$type==='UnitEnum'||$type==='Enum'
                    ||(enum_exists($type)&&!is_subclass_of($type,BackedEnum::class)))
                    throw new Exception(
                        'Request DTO "'.$class.'" parameter "'.(string)($meta['name']??'').
                        '" must use a concrete BackedEnum, "'.$type.'" is not supported.'
                    );
                if(interface_exists($type)
                    &&($type===RequestDtoInterface::class||is_subclass_of($type,RequestDtoInterface::class)))
                    throw new Exception(
                        'Request DTO "'.$class.'" parameter "'.$name.
                        '" must use a concrete Request DTO class, "'.$type.'" is an interface.'
                    );
                if(class_exists($type)&&is_subclass_of($type,RequestDtoInterface::class)
                    &&!(new ReflectionClass($type))->isInstantiable())
                    throw new Exception(
                        'Request DTO "'.$class.'" parameter "'.$name.
                        '" must use an instantiable Request DTO class, "'.$type.'" is not instantiable.'
                    );
            }
        }
    }

    /**
     * 只读检查容器元数据缓存状态
     *
     * - 供诊断命令使用, 类源文件比对不受 `shouldValidate()` 门控: 零探测模式下过期也报 `stale`
     *
     * @access public
     * @return array<string,mixed>
     * @throws Exception
     */
    public function inspect(): array {
        $enabled=$this->store->enabled('container');
        $inspect=$this->store->inspect('container',$enabled);
        $status='valid';
        $reason=null;
        if(!$enabled) {
            $status='disabled';
            $reason='配置中已禁用容器缓存';
        } elseif(!$inspect['exists']) {
            $status='missing';
            $reason=$inspect['reason'];
        } elseif(!$inspect['valid']) {
            $status='corrupted';
            $reason=$inspect['reason'];
        } else {
            $payload=$inspect['payload'];
            if(!is_array($payload)
                ||(int)($payload['version']??0)!==self::VERSION
                ||!isset($payload['classes'])
                ||!is_array($payload['classes'])) {
                $status='corrupted';
                $reason='容器缓存内容无效';
            } elseif($inspect['context']!==$this->context()) {
                $status='stale';
                $reason='容器缓存上下文已变化';
            } elseif($inspect['fingerprint']!==(string)self::VERSION) {
                $status='stale';
                $reason='容器缓存版本已变化';
            } else {
                foreach($payload['classes'] as $entry) {
                    if(!$this->validEntry($entry)) {
                        $status='corrupted';
                        $reason='容器缓存条目无效';
                        break;
                    }
                    if(!$this->entryFilesMatch($entry['files'])) {
                        $status='stale';
                        $reason='容器类源文件已变化';
                        break;
                    }
                }
            }
        }
        $inspect['status']=$status;
        $inspect['reason']=$reason;
        return $inspect;
    }

    /**
     * 校验条目记录的类源文件指纹
     *
     * @access private
     * @param array<string,string> $files 文件指纹
     * @return bool
     */
    private function entryFilesMatch(array $files): bool {
        foreach($files as $file=>$expected) {
            if(!is_string($file)||!is_string($expected))
                return false;
            $hash=@sha1_file($file);
            if($hash===false||$hash!==$expected)
                return false;
        }
        return true;
    }

    /**
     * 预热类元数据
     *
     * - 为指定类的构造函数和指定方法生成参数描述符缓存, 完成后统一落盘
     * - `$methods` 为 null 时保留旧的“全部 public 方法”预热行为
     * - 无法加载的类名会被跳过, 由调用方决定是否视为失败
     *
     * @access public
     * @param array<int,class-string> $classes 类名
     * @param array<string,array<string,bool>>|null $methods 类 => 方法名集合(null = 全部 public 方法)
     * @return array{skipped:array<int,string>,failed:array<int,string>}
     */
    public function warm(array $classes,?array $methods=null): array {
        $skipped=array();
        $failed=array();
        foreach($classes as $class) {
            if(!is_string($class)||$class==='')
                continue;
            if(!class_exists($class)&&!interface_exists($class)) {
                $skipped[]=$class;
                continue;
            }
            try {
                $reflection=$this->reflections->getClass($class);
                $this->getClass($class);
                // DTO 类自身在此完成参数类型校验, 不受支持的声明让缓存构建失败
                if(is_subclass_of($class,RequestDtoInterface::class)
                    ||is_subclass_of($class,ResponseDtoModelInterface::class))
                    $this->constructorParams($class);
                $constructor=$reflection->getConstructor();
                if($constructor!==null)
                    $this->warmDtoTypes($this->methodParams($constructor,$class));
                if($methods===null) {
                    foreach($reflection->getMethods() as $method)
                        if($method->isPublic()&&!$method->isConstructor())
                            $this->warmDtoTypes($this->methodParams($method,$class));
                } else {
                    foreach(($methods[$class]??$methods[ltrim($class,'\\')]??array()) as $name=>$enabled) {
                        if(!$enabled)
                            continue;
                        $name=(string)$name;
                        if($reflection->hasMethod($name))
                            $this->warmDtoTypes($this->methodParams($reflection->getMethod($name),$class));
                    }
                }
            } catch(\Throwable) {
                // 单个类预热失败不阻断其余类; 由调用方汇总并决定是否失败
                $failed[]=$class;
                continue;
            }
        }
        $this->flush();
        return array(
            'skipped'=>$skipped,
            'failed'=>$failed
        );
    }

    /**
     * 预热参数类型中的请求 DTO 构造元数据
     *
     * - 由路由方法参数发现 DTO 类型, 使不受支持的声明在构建缓存时暴露
     * - 递归预热嵌套 DTO, 用已访问集合避免自引用重复
     *
     * @access private
     * @param array<array<string,mixed>> $params 参数描述符
     * @param array<class-string,true>|null $seen 已访问的 DTO 类名
     * @return void
     * @throws Exception 请求 DTO 声明不受支持
     */
    private function warmDtoTypes(array $params,?array &$seen=null): void {
        if($seen===null)
            $seen=array();
        foreach($params as $meta) {
            foreach((array)($meta['types']??array()) as $type) {
                if(!is_string($type))
                    continue;
                foreach(TypeExpression::members($type) as $member) {
                    if($member===''||$member==='NULL'||$member==='mixed'||$member==='object')
                        continue;
                    if(!class_exists($member)||!is_subclass_of($member,RequestDtoInterface::class))
                        continue;
                    if(!TypeExpression::matchesClass($member,array($type)))
                        continue;
                    $this->warmDtoClass($member,$seen);
                }
            }
            $dto_array=(string)($meta['dto_array']??'');
            if($dto_array!==''&&class_exists($dto_array)&&is_subclass_of($dto_array,RequestDtoInterface::class))
                $this->warmDtoClass($dto_array,$seen);
        }
    }

    /**
     * 预热单个 DTO 类
     *
     * @access private
     * @param class-string $type DTO 类名
     * @param array<class-string,true> $seen 已访问的 DTO 类名
     * @return void
     * @throws Exception 请求 DTO 声明不受支持
     */
    private function warmDtoClass(string $type,array &$seen): void {
        if(isset($seen[$type]))
            return;
        $seen[$type]=true;
        $this->constructorParams($type);
        $constructor=$this->reflections->getClass($type)->getConstructor();
        if($constructor!==null)
            $this->warmDtoTypes($this->methodParams($constructor,$type),$seen);
    }

    /**
     * 加载类条目(必要时重建并落盘)
     *
     * @access private
     * @param class-string $class 类名
     * @return array{
     *     files:array<string,string>,
     *     properties:array<array{name:string,declaring:string}>,
     *     setters:array<string>,
     *     methods:array<string>,
     *     source:int|null,
     *     params:array<string,array<array<string,mixed>>>
     * }
     */
    private function entry(string $class): array {
        $this->load();
        $reflection=$this->reflections->getClass($class);
        $name=$reflection->getName();
        $files=null;
        if(isset($this->classes[$name])&&$this->validEntry($this->classes[$name])) {
            // 非校验模式直接信任已加载元数据, 不读取源文件内容
            if(!$this->shouldValidate())
                return $this->classes[$name];
            $files=$this->classFiles($reflection);
            if($this->classes[$name]['files']===$files)
                return $this->classes[$name];
        }
        if($files===null)
            $files=$this->classFiles($reflection);
        $this->classes[$name]=$this->build($reflection,$files);
        $this->dirty=true;
        return $this->classes[$name];
    }

    /**
     * 当前配置是否需要校验源文件
     *
     * @access private
     * @return bool
     */
    private function shouldValidate(): bool {
        return $this->validate_sources??=$this->store->shouldValidate();
    }

    /**
     * 读取容器编译缓存
     *
     * @access private
     * @return void
     */
    private function load(): void {
        if($this->loaded)
            return;
        $this->loaded=true;
        $payload=$this->store->load('container',function(): string {
            return (string)self::VERSION;
        },function(): array {
            return array('version'=>self::VERSION,'classes'=>array());
        },$this->context());
        if(is_array($payload)
            &&isset($payload['version'],$payload['classes'])
            &&(int)$payload['version']===self::VERSION
            &&is_array($payload['classes']))
            $this->classes=$payload['classes'];
    }

    /**
     * 判断缓存条目结构是否有效
     *
     * @access private
     * @param mixed $entry 缓存条目
     * @return bool
     */
    private function validEntry(mixed $entry): bool {
        if(!is_array($entry)
            ||!isset($entry['files'],$entry['properties'],$entry['setters'],$entry['methods'],$entry['params'])
            ||!is_array($entry['files'])
            ||!is_array($entry['properties'])
            ||!is_array($entry['setters'])
            ||!is_array($entry['methods'])
            ||!is_array($entry['params'])
            ||!array_key_exists('source',$entry)
            ||($entry['source']!==null&&!is_int($entry['source'])))
            return false;
        foreach($entry['properties'] as $property)
            if(!is_array($property)
                ||!isset($property['name'],$property['declaring'])
                ||!is_string($property['name'])
                ||!is_string($property['declaring']))
                return false;
        return true;
    }

    /**
     * 构建类元数据
     *
     * @access private
     * @param ReflectionClass<object> $reflection 类反射
     * @param array<string,string> $files 类及父类/ trait 文件指纹
     * @return array{
     *     files:array<string,string>,
     *     properties:array<array{name:string,declaring:string}>,
     *     setters:array<string>,
     *     methods:array<string>,
     *     source:int|null,
     *     params:array<string,array<array<string,mixed>>>
     * }
     */
    private function build(ReflectionClass $reflection,array $files): array {
        $properties=array();
        for($current=$reflection;$current!==false;$current=$current->getParentClass()) {
            foreach($current->getProperties() as $property) {
                // getProperties() 会带回继承成员, 这里只收集当前声明类自己的属性
                if($property->getDeclaringClass()->getName()!==$current->getName())
                    continue;
                if(!$property->isPromoted()
                    &&$this->hasAttribute($property,RequestCacheScopeAttribute::class)
                    &&(!$this->hasAttribute($property,AutowireProperty::class)
                        ||$this->hasAttribute($property,ConfigAttribute::class)))
                    throw new \InvalidArgumentException(
                        'RequestCacheScope on property "'.$property->getName().'" of class "'.$current->getName().
                        '" requires #[AutowireProperty] and cannot be combined with #[Config].'
                    );
                if($property->isPromoted()
                    &&$this->hasAttribute($property,RequestCacheScopeAttribute::class)
                    &&$this->hasAttribute($property,AutowireProperty::class))
                    throw new \InvalidArgumentException(
                        'RequestCacheScope on promoted property "'.$property->getName().'" of class "'.$current->getName().
                        '" must be declared on the constructor parameter without #[AutowireProperty].'
                    );
                if($this->hasAttribute($property,NonSharedAttribute::class)
                    &&$this->hasAttribute($property,RequestCacheScopeAttribute::class))
                    throw new \InvalidArgumentException(
                        'NonShared cannot be combined with RequestCacheScope on property "'.$property->getName().
                        '" of class "'.$current->getName().'".'
                    );
                if(!$property->isPromoted()
                    &&$this->hasAttribute($property,NonSharedAttribute::class)
                    &&(!$this->hasAttribute($property,AutowireProperty::class)
                        ||$this->hasAttribute($property,ConfigAttribute::class)))
                    throw new \InvalidArgumentException(
                        'NonShared on property "'.$property->getName().'" of class "'.$current->getName().
                        '" requires #[AutowireProperty] and cannot be combined with #[Config].'
                    );
                if($property->isPromoted()
                    &&$this->hasAttribute($property,NonSharedAttribute::class)
                    &&$this->hasAttribute($property,AutowireProperty::class))
                    throw new \InvalidArgumentException(
                        'NonShared on promoted property "'.$property->getName().'" of class "'.$current->getName().
                        '" must be declared on the constructor parameter without #[AutowireProperty].'
                    );
                if($this->hasAttribute($property,ConfigAttribute::class)
                    ||$this->hasAttribute($property,AutowireProperty::class))
                    $properties[]=array(
                        'name'=>$property->getName(),
                        'declaring'=>$current->getName()
                    );
            }
        }

        $setters=array();
        $methods=array();
        foreach($reflection->getMethods() as $method) {
            $name=$method->getName();
            if($this->hasAttribute($method,ConfigAttribute::class)
                ||$this->hasAttribute($method,AutowireSetter::class))
                $setters[]=$name;
            if($this->hasAttribute($method,PostConstruct::class))
                $methods[]=$name;
        }
        return array(
            'files'=>$files,
            'properties'=>$properties,
            'setters'=>$setters,
            'methods'=>$methods,
            'source'=>$this->sourceMeta($reflection),
            'params'=>array()
        );
    }

    /**
     * 构建请求数据区位掩码元数据
     *
     * @access private
     * @param ReflectionClass<object> $reflection 类反射
     * @return int|null 位掩码(null = 未声明)
     */
    private function sourceMeta(ReflectionClass $reflection): ?int {
        $attributes=$reflection->getAttributes(SourceAttribute::class);
        if($attributes===array())
            return null;
        return $attributes[0]->newInstance()->getMask();
    }

    /**
     * 构建方法参数描述符
     *
     * @access private
     * @param ReflectionFunctionAbstract $function 方法
     * @param class-string|null $target_class 目标类名(继承构造函数时用具体 DTO 类)
     * @return array<array<string,mixed>>
     */
    private function buildParams(ReflectionFunctionAbstract $function,?string $target_class=null): array {
        $target_class??=($function instanceof ReflectionMethod?$function->getDeclaringClass()->getName():null);
        $params=array();
        foreach($function->getParameters() as $parameter)
            $params[]=$this->parameterMeta($parameter,$target_class);
        return $params;
    }

    /**
     * 构建单个参数描述符
     *
     * @access private
     * @param ReflectionParameter $parameter 参数
     * @param class-string|null $target_class 目标类名(继承构造函数时用具体 DTO 类)
     * @return array<string,mixed>
     */
    private function parameterMeta(ReflectionParameter $parameter,?string $target_class=null): array {
        $type=$parameter->getType();
        $types=$type===null
            ?array('')
            :array_map(function(string $branch): string {
                return $this->standardType($branch);
            },TypeExpression::parse($type));
        if($parameter->allowsNull())
            $types[]='NULL';
        $has_default=$parameter->isDefaultValueAvailable();
        $default=null;
        $default_object=false;
        $dto_array=$this->dtoArrayMeta($parameter,$target_class);
        if($has_default) {
            $default=$parameter->getDefaultValue();
            if($dto_array!==''&&is_array($default)) {
                foreach($default as $item)
                    if(!($item instanceof $dto_array))
                        throw new \InvalidArgumentException(
                            'Request DTO parameter "'.$parameter->getName().
                            '" default must contain "'.$dto_array.'" instances.'
                        );
            }
            // 对象默认值(枚举 case / new 表达式)不可导出: 不缓存值, 读取方从反射实时取
            if(!$this->isExportableValue($default)) {
                $default_object=true;
                $default=null;
            }
        }
        $config=$this->configMeta($parameter);
        $map=$this->mapMeta($parameter,$target_class);
        $map_to=$this->mapToMeta($parameter,$target_class);
        $request_cache_scope=RequestCacheScopeResolver::forParameter($parameter);
        $non_shared=NonSharedResolver::forParameter($parameter);
        if($non_shared) {
            if($request_cache_scope!==null)
                throw new \InvalidArgumentException(
                    'NonShared cannot be combined with RequestCacheScope on parameter "'.$parameter->getName().'".'
                );
            if($parameter->isVariadic())
                throw new \InvalidArgumentException(
                    'NonShared cannot be used on variadic parameter "'.$parameter->getName().'".'
                );
            if($config!==null)
                throw new \InvalidArgumentException(
                    'NonShared cannot be combined with #[Config] on parameter "'.$parameter->getName().'".'
                );
            $declaring=$target_class??($parameter->getDeclaringClass()?->getName());
            if($declaring!==null&&is_subclass_of($declaring,RequestDtoInterface::class))
                throw new \InvalidArgumentException(
                    'NonShared cannot be used on request DTO parameter "'.$parameter->getName().'".'
                );
        }
        if($request_cache_scope!==null) {
            if($parameter->isVariadic())
                throw new \InvalidArgumentException(
                    'RequestCacheScope cannot be used on variadic parameter "'.$parameter->getName().'".'
                );
            if($config!==null)
                throw new \InvalidArgumentException(
                    'RequestCacheScope cannot be combined with #[Config] on parameter "'.$parameter->getName().'".'
                );
            $declaring=$target_class??($parameter->getDeclaringClass()?->getName());
            if($declaring!==null&&is_subclass_of($declaring,RequestDtoInterface::class))
                throw new \InvalidArgumentException(
                    'RequestCacheScope cannot be used on request DTO parameter "'.$parameter->getName().'".'
                );
        }
        return array(
            'name'=>$parameter->getName(),
            'types'=>array_values(array_unique($types)),
            'allows_null'=>$parameter->allowsNull(),
            'is_variadic'=>$parameter->isVariadic(),
            'has_default'=>$has_default,
            'default'=>$default,
            'default_object'=>$default_object,
            'config'=>$config,
            'map'=>$map,
            'map_to'=>$map_to,
            'dto_array'=>$dto_array,
            'source'=>$this->paramSourceMeta($parameter,$target_class),
            'scene'=>$this->sceneMeta($parameter),
            'request_cache_scope'=>$request_cache_scope,
            'non_shared'=>$non_shared
        );
    }

    /**
     * 构建字段名映射元数据
     *
     * @access private
     * @param ReflectionParameter $parameter 参数
     * @param class-string|null $target_class 目标类名(继承构造函数时用具体 DTO 类)
     * @return string 源键名(请求 DTO 为请求键, 响应模型 DTO 为模型属性名; 空字符串表示使用参数名)
     * @throws \InvalidArgumentException 注解用于非 DTO 构造函数参数, 或键名无效
     */
    private function mapMeta(ReflectionParameter $parameter,?string $target_class=null): string {
        $attributes=$parameter->getAttributes(MapFromAttribute::class);
        if($attributes===array())
            return '';
        $this->assertMapFromParameter($parameter,$target_class);
        return $attributes[0]->newInstance()->getKey();
    }

    /**
     * 校验 MapFrom 注解位置
     *
     * - 允许请求 DTO 构造函数参数
     * - 允许响应模型绑定 DTO 构造函数参数(模型属性名映射)
     *
     * @access private
     * @param ReflectionParameter $parameter 参数
     * @param class-string|null $target_class 目标类名(继承构造函数时用具体 DTO 类)
     * @return void
     * @throws \InvalidArgumentException 注解位置不合法
     */
    private function assertMapFromParameter(ReflectionParameter $parameter,?string $target_class=null): void {
        $function=$parameter->getDeclaringFunction();
        $class=$function instanceof ReflectionMethod
            ?($target_class??$function->getDeclaringClass()->getName())
            :$target_class;
        if(!($function instanceof ReflectionMethod)||!$function->isConstructor()||$class===null)
            throw new \InvalidArgumentException(
                'MapFrom is only supported on request DTO or response model DTO constructor parameters.'
            );
        if(!is_subclass_of($class,RequestDtoInterface::class)
            &&!is_subclass_of($class,ResponseDtoModelInterface::class))
            throw new \InvalidArgumentException(
                'MapFrom is only supported on request DTO or response model DTO constructor parameters.'
            );
    }

    /**
     * 构建模型属性名映射元数据
     *
     * @access private
     * @param ReflectionParameter $parameter 参数
     * @param class-string|null $target_class 目标类名(继承构造函数时用具体 DTO 类)
     * @return string 模型属性名(空字符串表示使用参数名)
     * @throws \InvalidArgumentException 注解位置不合法或字段名无效
     */
    private function mapToMeta(ReflectionParameter $parameter,?string $target_class=null): string {
        $attributes=$parameter->getAttributes(MapToAttribute::class);
        if($attributes===array())
            return '';
        $this->assertMapToParameter($parameter,$target_class);
        return $attributes[0]->newInstance()->getField();
    }

    /**
     * 校验 MapTo 注解位置与字段名
     *
     * - 只允许请求模型绑定 DTO 的构造函数参数
     * - 在元数据构建/预热期实例化注解, 提前暴露空名与首尾空白
     *
     * @access private
     * @param ReflectionParameter $parameter 参数
     * @param class-string|null $target_class 目标类名(继承构造函数时用具体 DTO 类)
     * @return void
     * @throws \InvalidArgumentException 注解位置不合法或字段名无效
     */
    private function assertMapToParameter(ReflectionParameter $parameter,?string $target_class=null): void {
        $attributes=$parameter->getAttributes(MapToAttribute::class);
        if($attributes===array())
            return;
        $function=$parameter->getDeclaringFunction();
        $class=$function instanceof ReflectionMethod
            ?($target_class??$function->getDeclaringClass()->getName())
            :$target_class;
        if(!($function instanceof ReflectionMethod)
            ||!$function->isConstructor()
            ||$class===null
            ||!is_subclass_of($class,RequestDtoInterface::class)
            ||!is_subclass_of($class,RequestDtoModelInterface::class))
            throw new \InvalidArgumentException(
                'MapTo is only supported on request model DTO constructor parameters.'
            );
        $attributes[0]->newInstance();
    }

    /**
     * 构建构造参数的数据区元数据
     *
     * @access private
     * @param ReflectionParameter $parameter 参数
     * @param class-string|null $target_class 目标类名(继承构造函数时用具体 DTO 类)
     * @return int|null 位掩码(null 表示沿用类级声明)
     * @throws \InvalidArgumentException 注解用于非 DTO 构造函数参数
     */
    private function paramSourceMeta(ReflectionParameter $parameter,?string $target_class=null): ?int {
        $attributes=$parameter->getAttributes(SourceAttribute::class);
        if($attributes===array())
            return null;
        $this->assertDtoConstructorParameter($parameter,'Source',$target_class);
        return $attributes[0]->newInstance()->getMask();
    }

    /**
     * 构建校验场景元数据
     *
     * @access private
     * @param ReflectionParameter $parameter 参数
     * @return string 场景名(空字符串表示未声明)
     * @throws \InvalidArgumentException 注解用于非 DTO 形参
     */
    private function sceneMeta(ReflectionParameter $parameter): string {
        $attributes=$parameter->getAttributes(SceneAttribute::class);
        if($attributes===array())
            return '';
        $function=$parameter->getDeclaringFunction();
        if($function instanceof ReflectionMethod&&$function->isConstructor())
            throw new \InvalidArgumentException('Scene is not supported on constructor parameters.');
        $dto_class=null;
        foreach(TypeExpression::parse($parameter->getType()) as $branch) {
            $dto_interface=null;
            $candidate=null;
            foreach(TypeExpression::members($branch) as $member) {
                $member=ltrim($member,'?\\');
                if($member===''||$member==='NULL'||$member==='null'||$member==='mixed'||$member==='object')
                    continue;
                if(class_exists($member)&&is_subclass_of($member,RequestDtoInterface::class)) {
                    if(TypeExpression::matchesClass($member,array($branch))) {
                        $candidate=$member;
                        break;
                    }
                }
                if(interface_exists($member)
                    &&($member===RequestDtoInterface::class||is_subclass_of($member,RequestDtoInterface::class)))
                    $dto_interface=$member;
            }
            if($candidate!==null) {
                $dto_class=$candidate;
                break;
            }
            if(!TypeExpression::isIntersection($branch)&&$dto_interface!==null) {
                $dto_class=$dto_interface;
                break;
            }
        }
        if($dto_class===null)
            throw new \InvalidArgumentException('Scene is only supported on request DTO parameters.');
        $scene=$attributes[0]->newInstance()->getName();
        if(is_subclass_of($dto_class,RequestDtoSceneValidationInterface::class)) {
            $scenes=$dto_class::scenes();
            if(isset($scenes[$scene])&&is_array($scenes[$scene])) {
                $fields=array_flip($scenes[$scene]);
                $constructor=$this->reflections->getClass($dto_class)->getConstructor();
                if($constructor!==null) {
                    foreach($constructor->getParameters() as $param) {
                        if($param->isOptional()||$param->allowsNull())
                            continue;
                        if(!isset($fields[$param->getName()]))
                            throw new \InvalidArgumentException(
                                'Scene "'.$scene.'" for request DTO "'.$dto_class.
                                '" must include required constructor parameter "'.$param->getName().'".'
                            );
                    }
                }
            }
        }
        return $scene;
    }

    /**
     * 构建对象数组元数据
     *
     * @access private
     * @param ReflectionParameter $parameter 参数
     * @param class-string|null $target_class 目标类名(继承构造函数时用具体 DTO 类)
     * @return string 元素类名(空字符串表示不是对象数组)
     * @throws \InvalidArgumentException 注解用于非 DTO 构造函数参数, 或类名为空
     */
    private function dtoArrayMeta(ReflectionParameter $parameter,?string $target_class=null): string {
        $attributes=$parameter->getAttributes(DtoArrayAttribute::class);
        if($attributes===array())
            return '';
        $this->assertDtoConstructorParameter($parameter,'DtoArray',$target_class);
        return $attributes[0]->newInstance()->getClass();
    }

    /**
     * 校验注解位于请求 DTO 构造函数参数上
     *
     * @access private
     * @param ReflectionParameter $parameter 参数
     * @param string $attribute 注解名
     * @param class-string|null $target_class 目标类名(继承构造函数时用具体 DTO 类)
     * @return void
     * @throws \InvalidArgumentException 注解位置不合法
     */
    private function assertDtoConstructorParameter(ReflectionParameter $parameter,string $attribute,?string $target_class=null): void {
        $function=$parameter->getDeclaringFunction();
        $class=$function instanceof ReflectionMethod
            ?($target_class??$function->getDeclaringClass()->getName())
            :$target_class;
        if(!($function instanceof ReflectionMethod)
            ||!$function->isConstructor()
            ||$class===null
            ||!is_subclass_of($class,RequestDtoInterface::class))
            throw new \InvalidArgumentException(
                $attribute.' is only supported on request DTO constructor parameters.'
            );
    }

    /**
     * 构建 Config 注解元数据
     *
     * @access private
     * @param ReflectionProperty|ReflectionMethod|ReflectionParameter $target 目标
     * @return array{key:string,has_default:bool,default:mixed,default_object?:true}|null
     */
    private function configMeta(ReflectionProperty|ReflectionMethod|ReflectionParameter $target): ?array {
        $attributes=$target->getAttributes(ConfigAttribute::class);
        if($attributes===array())
            return null;
        $config=$attributes[0]->newInstance();
        $has_default=$config->hasDefault();
        $default=$config->getDefault();
        // 对象默认值(枚举 case / new 表达式)不可导出: 不缓存值, 读取方从反射注解重建
        if($has_default&&!$this->isExportableValue($default)) {
            $default=null;
            return array(
                'key'=>$config->getKey(),
                'has_default'=>true,
                'default'=>null,
                'default_object'=>true
            );
        }
        return array(
            'key'=>$config->getKey(),
            'has_default'=>$has_default,
            'default'=>$default
        );
    }

    /**
     * 判断默认值是否可由 var_export 导出
     *
     * @access private
     * @param mixed $value 值
     * @param int $depth 当前深度
     * @return bool
     */
    private function isExportableValue(mixed $value,int $depth=0): bool {
        if(is_object($value)||is_resource($value)||$value instanceof Closure)
            return false;
        if(!is_array($value))
            return true;
        if($depth>=64)
            return false;
        foreach($value as $item)
            if(!$this->isExportableValue($item,$depth+1))
                return false;
        return true;
    }

    /**
     * 类型标准化(与 ArgumentResolver 的口径保持一致)
     *
     * @access private
     * @param string $type 类型
     * @return string
     */
    private function standardType(string $type): string {
        $type=str_replace('?','',$type);
        return match($type) {
            'int'=>'integer',
            'bool'=>'boolean',
            'float'=>'double',
            'null'=>'NULL',
            default=>$type
        };
    }

    /**
     * 判断目标是否有指定注解
     *
     * @access private
     * @param ReflectionProperty|ReflectionMethod $target 目标
     * @param class-string $attribute 注解类名
     * @return bool
     */
    private function hasAttribute(ReflectionProperty|ReflectionMethod $target,string $attribute): bool {
        return $target->getAttributes($attribute)!==array();
    }

    /**
     * 类及父类/trait 文件指纹
     *
     * @access private
     * @param ReflectionClass<object> $reflection 类反射
     * @return array<string,string>
     */
    private function classFiles(ReflectionClass $reflection): array {
        $files=array();
        for($current=$reflection;$current!==false;$current=$current->getParentClass()) {
            $this->addFile($files,$current);
            $this->addTraitFiles($files,$current);
        }
        return $files;
    }

    /**
     * 加入类自身文件
     *
     * - 按文件内容计算指纹, 同秒同长度修改可见
     *
     * @access private
     * @param array<string,string> $files 文件指纹表
     * @param ReflectionClass<object> $reflection 类反射
     * @return void
     */
    private function addFile(array &$files,ReflectionClass $reflection): void {
        $file=$reflection->getFileName();
        if(!is_string($file)||$file===''||isset($files[$file]))
            return;
        $hash=@sha1_file($file);
        if($hash!==false)
            $files[$file]=$hash;
    }

    /**
     * 递归加入 trait 文件
     *
     * @access private
     * @param array<string,string> $files 文件指纹表
     * @param ReflectionClass<object> $reflection 类反射
     * @return void
     */
    private function addTraitFiles(array &$files,ReflectionClass $reflection): void {
        foreach($reflection->getTraits() as $trait) {
            $this->addFile($files,$trait);
            $this->addTraitFiles($files,$trait);
        }
    }

    /**
     * 将尚未落盘的元数据批量写入容器编译缓存
     *
     * - 由容器在根构建结束后调用, 避免每发现一个类就重写整份缓存
     * - 直接使用 `ContainerMetadata` 时可手动调用
     *
     * @access public
     * @return bool 是否成功落盘(无脏数据也算成功)
     */
    public function flush(): bool {
        if(!$this->dirty)
            return true;
        if(!$this->store->enabled('container')) {
            $this->dirty=false;
            return false;
        }
        $ok=$this->store->save('container',(string)self::VERSION,array(
            'version'=>self::VERSION,
            'classes'=>$this->classes
        ),$this->context());
        if($ok)
            $this->dirty=false;
        return $ok;
    }

    /**
     * 缓存上下文
     *
     * @access private
     * @return string
     */
    private function context(): string {
        return $this->store->hash(array(
            'runtime'=>Runtime::path(),
            'version'=>self::VERSION,
            'php'=>PHP_VERSION
        ));
    }

}
