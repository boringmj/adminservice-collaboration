<?php

namespace AdminService;

use ReflectionEnum;
use ReflectionParameter;
use ReflectionProperty;
use ReflectionMethod;
use ReflectionFunctionAbstract;
use ReflectionException;
use Closure;
use BackedEnum;
use UnitEnum;
use base\ArgumentResolverInterface;
use base\Attribute\Config;
use base\RequestCacheInterface;
use AdminService\Http\BadRequestException;
use AdminService\exception\CircularDependencyException;

use function array_filter;
use function array_key_exists;
use function array_merge;
use function array_unique;
use function array_values;
use function count;
use function enum_exists;
use function get_debug_type;
use function gettype;
use function implode;
use function in_array;
use function is_bool;
use function is_callable;
use function is_finite;
use function is_float;
use function is_int;
use function is_iterable;
use function is_numeric;
use function is_scalar;
use function is_string;
use function is_subclass_of;
use function ltrim;
use function preg_match;
use function str_replace;
use function substr;
use function trim;
use function var_export;

/**
 * 参数解析器
 *
 * - 职责: 参数合并(按名 / 按位 / 可变参数)、类型校验与静默转换、类型的标准化
 * - 依赖方向: 本类**不依赖容器**; "按类型取实例"由容器在构造时回填一个解析回调
 *   (`setInstanceResolver()`), 于是 容器 → 参数解析器 是单向的
 * - 状态(参数转换开关)是实例状态
 *
 * @access public
 * @package AdminService
 * @version 1.0.0
 */
final class ArgumentResolver implements ArgumentResolverInterface {

    /**
     * 反射缓存
     * @var ReflectionCache
     */
    private ReflectionCache $reflections;

    /**
     * 容器反射元数据缓存
     * @var ContainerMetadata|null
     */
    private ?ContainerMetadata $metadata=null;

    /**
     * 实例解析回调(签名: array<string> $types, ReflectionParameter|null $param => ?object)
     * @var (Closure(array<string>,ReflectionParameter|null):?object)|null
     */
    private ?Closure $instance_resolver=null;

    /**
     * 非共享实例解析回调(签名: array<string> $types => ?object)
     * @var (Closure(array<string>):?object)|null
     */
    private ?Closure $non_shared_resolver=null;

    /**
     * 请求 DTO 装配回调(签名: array<string> $types, ReflectionParameter|null $param => ?object)
     * @var (Closure(array<string>,ReflectionParameter|null):?object)|null
     */
    private ?Closure $dto_resolver=null;

    /**
     * 配置取值回调(签名: string $key, mixed $default => mixed)
     * @var (Closure(string,mixed):mixed)|null
     */
    private ?Closure $value_resolver=null;

    /**
     * 是否允许标量参数静默转换(对齐 PHP 弱类型)
     * @var bool
     */
    private bool $enable_param_cast=true;

    /**
     * 构造方法
     *
     * @access public
     * @param ReflectionCache|null $reflections 反射缓存(默认新建)
     * @param ContainerMetadata|null $metadata 容器反射元数据缓存
     */
    public function __construct(?ReflectionCache $reflections=null,?ContainerMetadata $metadata=null) {
        $this->reflections=$reflections??new ReflectionCache();
        $this->metadata=$metadata;
    }

    /**
     * 设置容器反射元数据缓存
     *
     * @access public
     * @param ContainerMetadata $metadata 元数据缓存
     * @return void
     */
    public function setMetadata(ContainerMetadata $metadata): void {
        $this->metadata=$metadata;
    }

    /**
     * 设置实例解析回调
     *
     * @access public
     * @param callable $resolver 回调(接收类型数组, 返回可实例化对象或 null)
     * @return void
     */
    public function setInstanceResolver(callable $resolver): void {
        $this->instance_resolver=$resolver(...);
    }

    /**
     * 设置非共享实例解析回调
     *
     * - 由容器回填; `#[NonShared]` 标注的形参走该回调, 每次返回新实例
     *
     * @access public
     * @param callable $resolver 回调(接收类型数组, 返回新实例或 null)
     * @return void
     */
    public function setNonSharedResolver(callable $resolver): void {
        $this->non_shared_resolver=$resolver(...);
    }

    /**
     * 设置请求 DTO 装配回调
     *
     * - 由容器回填; 形参类型实现请求 DTO 契约时优先于按类型实例解析
     *
     * @access public
     * @param callable $resolver 回调(接收类型数组与形参, 返回装配后的对象或 null)
     * @return void
     */
    public function setDtoResolver(callable $resolver): void {
        $this->dto_resolver=$resolver(...);
    }

    /**
     * 设置是否允许标量参数静默转换
     *
     * @access public
     * @param bool $enable 是否允许
     * @return void
     */
    public function setParamCast(bool $enable): void {
        $this->enable_param_cast=$enable;
    }

    /**
     * 获取是否允许标量参数静默转换
     *
     * @access public
     * @return bool
     */
    public function getParamCast(): bool {
        return $this->enable_param_cast;
    }

    /**
     * 整理和合并参数
     *
     * - 合并顺序: 具名实参 → 顺位实参 → `#[Config]` 配置项(仅 `$allow_config` 为真)→ 请求 DTO 装配 → 按类型注入 → 形参默认值 → null
     * - `$allow_config` 在容器构建对象、初始化方法、控制器/函数调用时为真;
     *   是否真正注入仍取决于形参上有没有显式 `#[Config]` —— **未标注**的控制器形参不会拿到配置值
     *
     * @access public
     * @param array<ReflectionParameter> $params 参数
     * @param array<mixed> $args 参数
     * @param bool $allow_config 是否允许 `#[Config]` 配置项注入
     * @param ReflectionFunctionAbstract|null $function 参数所属函数(用于命中编译元数据)
     * @param class-string|null $target_class 目标类名(继承构造函数时用具体类)
     * @return array<int|string,mixed>
     * @throws Exception
     * @throws ReflectionException
     */
    public function merge(array $params,array $args,bool $allow_config=false,?ReflectionFunctionAbstract $function=null,?string $target_class=null): array {
        $params_temp=array();
        $arg_count=0;
        $meta_list=null;
        if($this->metadata!==null) {
            if($function instanceof ReflectionMethod) {
                $meta_list=$this->metadata->methodParams($function,$target_class);
            } elseif($function===null&&isset($params[0])&&$params[0] instanceof ReflectionParameter) {
                $declaring=$params[0]->getDeclaringFunction();
                if($declaring instanceof ReflectionMethod) {
                    $declared=$declaring->getParameters();
                    $same=count($declared)===count($params);
                    if($same) {
                        foreach($params as $index=>$param)
                            if(!isset($declared[$index])||$declared[$index]->getName()!==$param->getName()) {
                                $same=false;
                                break;
                            }
                    }
                    if($same)
                        $meta_list=$this->metadata->methodParams($declaring,$target_class);
                }
            }
        }
        foreach($params as $index=>$param) {
            $meta=$meta_list[$index]??null;
            if($meta!==null) {
                $types=$meta['types'];
                $name=$meta['name'];
                $is_variadic=$meta['is_variadic'];
                $allows_null=$meta['allows_null'];
                $has_default=$meta['has_default'];
                // 对象默认值(枚举 case / new 表达式)不缓存, 从反射实时读取
                $default=!empty($meta['default_object'])
                    ?($has_default?$param->getDefaultValue():null)
                    :$meta['default'];
            } else {
                $type=$param->getType();
                $types=$type===null?array(''):$this->getStandardTypes(TypeExpression::parse($type));
                $name=$param->getName();
                $allows_null=$param->allowsNull();
                if($allows_null)
                    $types[]='NULL';
                $types=array_unique($types);
                $is_variadic=$param->isVariadic();
                $has_default=$param->isDefaultValueAvailable();
                $default=$has_default?$param->getDefaultValue():null;
            }
            // self/parent 是相对于声明类的类型, 不能直接拿去 class_exists()
            $types=$this->resolveTypesForParameter($types,$param);
            $request_cache_scope=$meta!==null&&array_key_exists('request_cache_scope',$meta)
                ?$meta['request_cache_scope']
                :RequestCacheScopeResolver::forParameter($param);
            if($request_cache_scope!==null&&!is_string($request_cache_scope))
                throw new Exception('RequestCacheScope metadata is invalid for parameter "'.$param->getName().'".');
            $non_shared=$meta!==null&&array_key_exists('non_shared',$meta)
                ?(bool)$meta['non_shared']
                :NonSharedResolver::forParameter($param);
            if($non_shared&&$request_cache_scope!==null)
                throw new Exception(
                    'Parameter "'.$param->getName().'" cannot be annotated with both NonShared and RequestCacheScope.'
                );
            if($is_variadic&&$request_cache_scope!==null)
                throw new Exception('Variadic parameter "'.$param->getName().'" cannot be annotated with RequestCacheScope.');
            if($is_variadic&&$non_shared)
                throw new Exception('Variadic parameter "'.$param->getName().'" cannot be annotated with NonShared.');
            // 判断参数类型是否为可变参数
            if($is_variadic) {
                $numeric_args=array_values(array_filter($args,'is_numeric',ARRAY_FILTER_USE_KEY));
                $assoc_args=array_filter($args,'is_string',ARRAY_FILTER_USE_KEY);
                $temp_args=array_merge($numeric_args,$assoc_args);
                // 判断是否有类型限制
                if(count($types)===1&&$types[0]==='') {
                    $params_temp=array_merge($params_temp,$temp_args);
                    break;
                }
                // 判断每个参数是否符合类型限制
                foreach($temp_args as $key=>$value) {
                    $prepared=$this->prepareExplicitArgument($value,$types,$param);
                    if($prepared['ok']) {
                        $value=$prepared['value'];
                        if(is_numeric($key))
                            $params_temp[]=$value;
                        else
                            $params_temp[$key]=$value;
                        unset($args[$key]);
                    } else {
                        throw new Exception('Parameter "'.$param->getName().'" of "'.$param.'" is not valid.',0,array(
                            'class'=>$param,
                            'parameter'=>$param->getName(),
                            'error'=>'The parameter type is not valid.'
                        ));
                    }
                }
                break;
            }
            // 先尝试在参数数组通过参数名查找
            if(array_key_exists($name,$args)) {
                if($non_shared)
                    throw new Exception('Parameter "'.$param->getName().'" annotated with NonShared cannot receive an explicit value.');
                if($request_cache_scope!==null)
                    throw new Exception('Parameter "'.$param->getName().'" annotated with RequestCacheScope cannot receive an explicit value.');
                $prepared=$this->prepareExplicitArgument($args[$name],$types,$param);
                if($prepared['ok']) {
                    $params_temp[]=$prepared['value'];
                    unset($args[$name]);
                    continue;
                }
                // 显式给了值但类型不符: 不能静默改用默认值, 否则调用方永远发现不了传错
                throw new Exception('Parameter "'.$param->getName().'" of "'.$param.'" is not valid.',0,array(
                    'class'=>$param,
                    'parameter'=>$param->getName(),
                    'error'=>'The parameter type is not valid.'
                ));
            }
            // 判断是否存在顺位参数
            if(array_key_exists($arg_count,$args)) {
                if($non_shared)
                    throw new Exception('Parameter "'.$param->getName().'" annotated with NonShared cannot receive an explicit value.');
                if($request_cache_scope!==null)
                    throw new Exception('Parameter "'.$param->getName().'" annotated with RequestCacheScope cannot receive an explicit value.');
                $prepared=$this->prepareExplicitArgument($args[$arg_count],$types,$param);
                if($prepared['ok']) {
                    $params_temp[]=$prepared['value'];
                    unset($args[$arg_count]);
                    // 顺位参数自增
                    $arg_count++;
                    continue;
                }
                throw new Exception('Parameter "'.$param->getName().'" of "'.$param.'" is not valid.',0,array(
                    'class'=>$param,
                    'parameter'=>$param->getName(),
                    'error'=>'The parameter type is not valid.'
                ));
            }
            // 配置项注入(仅显式标注 #[Config] 的形参; 具名/顺位实参已在上方优先消费)
            if($allow_config) {
                $config=$meta!==null?$this->configFromMeta($meta['config'],$param):$this->configAttribute($param);
                if($config!==null) {
                    if($non_shared)
                        throw new Exception('Parameter "'.$param->getName().'" annotated with NonShared cannot use #[Config] injection.');
                    if($request_cache_scope!==null)
                        throw new Exception('Parameter "'.$param->getName().'" annotated with RequestCacheScope cannot use #[Config] injection.');
                    $params_temp[]=$this->configValue($config,$types,$has_default?$default:null);
                    continue;
                }
            }
            // 请求 DTO 装配: 类型实现请求 DTO 契约时从请求数据构造
            if($this->dto_resolver!==null) {
                $dto=($this->dto_resolver)($types,$param);
                if($dto!==null) {
                    if($non_shared)
                        throw new Exception('Parameter "'.$param->getName().'" annotated with NonShared cannot use request DTO injection.');
                    if($request_cache_scope!==null)
                        throw new Exception('Parameter "'.$param->getName().'" annotated with RequestCacheScope cannot use request DTO injection.');
                    $params_temp[]=$dto;
                    continue;
                }
            }
            // 获取第一个可实例化的类
            try {
                $real_class=$this->resolveInstance($types,$param,$non_shared);
            } catch(CircularDependencyException $e) {
                if($request_cache_scope!==null)
                    throw $e;
                if($has_default) {
                    $params_temp[]=$default;
                    continue;
                }
                if($allows_null) {
                    $params_temp[]=null;
                    continue;
                }
                throw $e;
            }
            if($real_class!==null) {
                if($request_cache_scope!==null)
                    $real_class=$this->scopeRequestCache($real_class,$request_cache_scope,$param);
                $params_temp[]=$real_class;
                continue;
            }
            if($request_cache_scope!==null)
                throw new Exception('Parameter "'.$param->getName().'" annotated with RequestCacheScope did not resolve to a request cache.');
            elseif($has_default)
                $params_temp[]=$default;
            else if($allows_null)
                $params_temp[]=null;
            else
                throw new Exception('Parameter "'.$param->getName().'" of "'.$param.'" is not valid.',0,array(
                    'class'=>$param,
                    'parameter'=>$param->getName(),
                    'error'=>'The parameter type is not valid or the parameter value is not set.'
                ));
        }
        return $params_temp;
    }

    /**
     * 判断参数是否符合预期类型
     *
     * @access public
     * @param mixed $arg 参数
     * @param array<string> $types 预期类型
     * @return bool
     */
    public function isValidType(mixed $arg,array $types): bool {
        $arg_type=gettype($arg);
        // 直接匹配 PHP 内置类型
        if(in_array($arg_type,$types,true)) return true;
        // 类型为空字符串(无类型约束)
        if($types===['']||in_array('',$types,true)) return true;
        // mixed 表示任何类型都合法
        if(in_array('mixed',$types,true)) return true;
        // 对象满足类或交叉类型分支(交叉分支需满足全部成员)
        if(is_object($arg)&&TypeExpression::matchesObject($arg,$types)) return true;
        // 处理可执行类型
        if(in_array('callable',$types,true)) {
            if(is_callable($arg)) return true;
        }
        // PHP 8.2 字面量类型与 iterable
        if($arg===false&&in_array('false',$types,true)) return true;
        if($arg===true&&in_array('true',$types,true)) return true;
        if(in_array('iterable',$types,true)&&is_iterable($arg)) return true;
        // 标量弱类型兼容(对齐 PHP 非严格模式,反射调用默认是严格类型)
        // 注意: $types 为 getStandardTypes() 标准化后的 gettype() 风格(integer/double/boolean)
        if($this->enable_param_cast) {
            // 整数目标拒绝超出 int 范围的整数字符串, 避免静默夹取;
            // 存在 string/double/boolean 成员时交给联合类型处理
            if(in_array('integer',$types,true)
                &&!in_array('double',$types,true)
                &&!in_array('string',$types,true)
                &&!in_array('boolean',$types,true)
                &&is_string($arg)&&is_numeric($arg)) {
                if(preg_match('/^[+-]?\d+$/',$this->numericTrim($arg))===1)
                    return $this->intFromString($arg)!==null;
                $float=(float)$arg;
                return is_finite($float)
                    &&$float>=(float)PHP_INT_MIN
                    &&$float<(float)PHP_INT_MAX;
            }
            // 数字字符串 → int/float
            if(is_string($arg)
                &&(in_array('integer',$types,true)||in_array('double',$types,true))
                &&is_numeric($arg))
                return true;
            // int/float/bool/Stringable → string
            if(in_array('string',$types,true)
                &&(is_int($arg)||is_float($arg)||is_bool($arg)||$arg instanceof \Stringable))
                return true;
            // 整数目标拒绝超出 int 范围的浮点值
            if(in_array('integer',$types,true)
                &&!in_array('double',$types,true)
                &&!in_array('string',$types,true)
                &&!in_array('boolean',$types,true)
                &&is_float($arg))
                return is_finite($arg)
                    &&$arg>=(float)PHP_INT_MIN
                    &&$arg<(float)PHP_INT_MAX;
            // float/bool → int
            if(in_array('integer',$types,true)&&(is_float($arg)||is_bool($arg)))
                return true;
            // int/bool → float
            if(in_array('double',$types,true)&&(is_int($arg)||is_bool($arg)))
                return true;
            // int/float/string → bool
            if(in_array('boolean',$types,true)&&(is_int($arg)||is_float($arg)||is_string($arg)))
                return true;
        }
        return false;
    }

    /**
     * 将参数转换为目标类型(对齐 PHP 非严格模式的标量转换规则)
     *
     * 反射调用为严格类型,当实参类型与目标标量类型不一致时需要在这里显式转换,
     * 否则 invokeArgs 会抛出 TypeError。转换规则与 PHP 直接调用的弱类型行为一致:
     * - 值已符合某个声明类型时保持原类型, 不做转换
     * - 联合类型无精确匹配时按 PHP 偏好顺序选择目标: int → float → string → bool
     * - 数字字符串 → int/float
     * - float/bool → int, int/bool → float
     * - int/float/bool → string
     * - int/float/string → bool
     *
     * 注意: 转换规则必须与 isValidType() 的标量宽松规则保持一一对应,
     * 否则会出现"验证通过但未转换"导致 TypeError 的遗漏。
     * 带小数的 float 转 int 与 PHP 8.1 起的行为一致(截断), 但不产生弃用提示
     *
     * @access public
     * @param mixed $value 实参值
     * @param array<string> $types 目标类型列表
     * @return mixed
     */
    public function castParam(mixed $value,array $types): mixed {
        // 关闭静默转换时原样返回
        if(!$this->enable_param_cast)
            return $value;
        // 值本身已经符合某个声明类型时保持原样: 联合类型(int|string)不能把 "5" 强转成 int
        if(in_array(gettype($value),$types,true))
            return $value;
        // 对象满足类/交叉分支时保持原样, 不按标量分支转换
        if(is_object($value)&&TypeExpression::matchesObject($value,$types))
            return $value;
        // false/true 字面量不能落入普通 boolean 的弱转换分支
        if($value===false&&in_array('false',$types,true))
            return false;
        if($value===true&&in_array('true',$types,true))
            return true;
        // Stringable 在 PHP 非严格模式下可传给 string 形参
        if(in_array('string',$types,true)&&$value instanceof \Stringable)
            return (string)$value;
        // $types 为 getStandardTypes() 标准化后的 gettype() 风格(integer/double/boolean)
        // 无精确匹配时按 PHP 联合类型偏好顺序尝试: int → float → string → bool
        if(is_string($value)) {
            if(is_numeric($value)) {
                $hasInt=in_array('integer',$types,true);
                $hasFloat=in_array('double',$types,true);
                $integer_like=preg_match('/^[+-]?\d+$/',$this->numericTrim($value))===1;
                if($hasInt&&$hasFloat) {
                    if(!$integer_like)
                        return (float)$value;
                    $int=$this->intFromString($value);
                    return $int!==null?$int:(float)$value;
                }
                if($hasInt) {
                    if(!$integer_like) {
                        $float=(float)$value;
                        if(is_finite($float)
                            &&$float>=(float)PHP_INT_MIN
                            &&$float<(float)PHP_INT_MAX)
                            return (int)$value;
                        if(in_array('string',$types,true))
                            return $value;
                        if(in_array('boolean',$types,true))
                            return (bool)$value;
                        throw new Exception('Numeric value "'.$value.'" is out of int range.');
                    }
                    $int=$this->intFromString($value);
                    if($int!==null)
                        return $int;
                    // 越界值: 联合类型有其他成员时交给其他成员, 否则报错
                    if(in_array('string',$types,true))
                        return $value;
                    if(in_array('boolean',$types,true))
                        return (bool)$value;
                    throw new Exception('Numeric value "'.$value.'" is out of int range.');
                }
                if($hasFloat)
                    return (float)$value;
            }
            if(in_array('boolean',$types,true))
                return (bool)$value;
        }
        elseif(is_int($value)) {
            if(in_array('double',$types,true))
                return (float)$value;
            if(in_array('string',$types,true))
                return (string)$value;
            if(in_array('boolean',$types,true))
                return (bool)$value;
        }
        elseif(is_float($value)) {
            if(in_array('integer',$types,true)) {
                if(is_finite($value)
                    &&$value>=(float)PHP_INT_MIN
                    &&$value<(float)PHP_INT_MAX)
                    return (int)$value;
                // 越界值不能转 int: 按偏好顺序回落 string, 再回落 bool
                if(in_array('string',$types,true))
                    return (string)$value;
                if(in_array('boolean',$types,true))
                    return (bool)$value;
                throw new Exception('Numeric value is out of int range.');
            }
            if(in_array('string',$types,true))
                return (string)$value;
            if(in_array('boolean',$types,true))
                return (bool)$value;
        }
        elseif(is_bool($value)) {
            if(in_array('integer',$types,true))
                return (int)$value;
            if(in_array('double',$types,true))
                return (float)$value;
            if(in_array('string',$types,true))
                return $value?'1':'';
        }
        return $value;
    }

    /**
     * 校验并转换显式实参
     *
     * - 先走现有类型校验与标量弱转换; 未命中且允许参数转换时再尝试枚举分支
     * - 枚举值无法转换时抛 400, 其余失效由调用方按原有规则报错
     *
     * @access private
     * @param mixed $value 实参值
     * @param array<string> $types 目标类型列表
     * @param ReflectionParameter $param 当前形参
     * @return array{ok:bool,value?:mixed}
     * @throws BadRequestException 枚举值无法转换
     */
    private function prepareExplicitArgument(mixed $value,array $types,ReflectionParameter $param): array {
        if($this->isValidType($value,$types))
            return array('ok'=>true,'value'=>$this->castParam($value,$types));
        if(!$this->enable_param_cast)
            return array('ok'=>false);
        $converted=$this->convertEnumForTypes($value,$types,$param);
        if($converted!==null)
            return array('ok'=>true,'value'=>$converted);
        return array('ok'=>false);
    }

    /**
     * 按声明分支转换枚举实参
     *
     * - 分支含枚举类且枚举类满足分支全部成员时按顺序尝试
     * - 所有枚举分支都失败时抛 400; 声明中没有可转换枚举分支时返回 null
     *
     * @access private
     * @param mixed $value 实参值
     * @param array<string> $types 目标类型列表
     * @param ReflectionParameter $param 当前形参
     * @return UnitEnum|null 转换后的枚举实例
     * @throws BadRequestException 枚举值无法转换
     */
    private function convertEnumForTypes(mixed $value,array $types,ReflectionParameter $param): ?UnitEnum {
        $enum_classes=array();
        $attempted=array();
        foreach($types as $branch) {
            if(!is_string($branch)||$branch==='')
                continue;
            foreach(TypeExpression::members($branch) as $member) {
                if($member===''||!enum_exists($member)||isset($attempted[$member]))
                    continue;
                if(!TypeExpression::matchesClass($member,array($branch)))
                    continue;
                $attempted[$member]=true;
                $enum_classes[]=$member;
                $case=$this->convertEnumValue($member,$value);
                if($case!==null)
                    return $case;
            }
        }
        if($enum_classes===array())
            return null;
        throw new BadRequestException($this->enumFailureMessage($enum_classes,$value,$param));
    }

    /**
     * 将标量值转换为指定枚举 case
     *
     * - `BackedEnum` 整数 backing 只接受 int 或规范十进制整数串, 字符串 backing 按值精确匹配
     * - `UnitEnum` 只按 case 名称精确匹配
     *
     * @access private
     * @param class-string<UnitEnum> $enum_class 枚举类名
     * @param mixed $value 实参值
     * @return UnitEnum|null 对应的枚举 case
     */
    private function convertEnumValue(string $enum_class,mixed $value): ?UnitEnum {
        if(is_subclass_of($enum_class,BackedEnum::class)) {
            $backing=(string)(new ReflectionEnum($enum_class))->getBackingType();
            if($backing==='int') {
                if(is_int($value))
                    $target=$value;
                elseif(is_string($value)) {
                    $target=$this->enumIntFromString($value);
                    if($target===null)
                        return null;
                } else
                    return null;
                $case=$enum_class::tryFrom($target);
                return $case instanceof $enum_class?$case:null;
            }
            if(is_int($value))
                $value=(string)$value;
            elseif(!is_string($value))
                return null;
            $case=$enum_class::tryFrom($value);
            return $case instanceof $enum_class?$case:null;
        }
        if(!is_string($value))
            return null;
        foreach($enum_class::cases() as $case)
            if($case->name===$value)
                return $case;
        return null;
    }

    /**
     * 解析规范十进制整数串
     *
     * - 不接受前导零、加号、空白与浮点写法, 超出 int 范围返回 null
     *
     * @access private
     * @param string $value 字符串
     * @return int|null
     */
    private function enumIntFromString(string $value): ?int {
        if(preg_match('/^(?:0|-?[1-9][0-9]*)$/',$value)!==1)
            return null;
        $int=(int)$value;
        return (string)$int===$value?$int:null;
    }

    /**
     * 生成枚举实参错误消息
     *
     * @access private
     * @param array<class-string<UnitEnum>> $enum_classes 枚举类名列表
     * @param mixed $value 实参值
     * @param ReflectionParameter $param 当前形参
     * @return string
     */
    private function enumFailureMessage(array $enum_classes,mixed $value,ReflectionParameter $param): string {
        $expected=array();
        foreach($enum_classes as $enum_class) {
            $allowed=array();
            if(is_subclass_of($enum_class,BackedEnum::class)) {
                foreach($enum_class::cases() as $case)
                    $allowed[]=(string)$case->value;
            } else {
                foreach($enum_class::cases() as $case)
                    $allowed[]=$case->name;
            }
            $expected[]=$enum_class.' ('.implode(', ',$allowed).')';
        }
        $value_text=$value===null||is_scalar($value)?var_export($value,true):get_debug_type($value);
        return 'Parameter "'.$param->getName().'" of "'.$param.'" has invalid enum value '.$value_text.
            '; expected '.implode(' or ',$expected).'.';
    }

    /**
     * 将整数字符串转为 int
     *
     * - 超出 int 范围的字符串返回 null, 不做夹取
     *
     * @access public
     * @param string $value 整数字符串
     * @return int|null
     */
    public function intFromString(string $value): ?int {
        $value=$this->numericTrim($value);
        if(preg_match('/^[+-]?\d+$/',$value)!==1)
            return null;
        $int=(int)$value;
        $negative=$value[0]==='-';
        $digits=$negative?substr($value,1):$value;
        if($digits!==''&&$digits[0]==='+')
            $digits=substr($digits,1);
        $digits=ltrim($digits,'0');
        if($digits==='')
            $digits='0';
        $canonical=($negative&&$digits!=='0'?'-':'').$digits;
        return (string)$int===$canonical?$int:null;
    }

    /**
     * 去除 PHP 数值字符串允许的首尾空白
     *
     * - 包含换页符, 不含 NUL 字节, 与 `is_numeric()` 的空白规则一致
     *
     * @access private
     * @param string $value 字符串
     * @return string
     */
    private function numericTrim(string $value): string {
        return trim($value," \t\n\r\v\f");
    }

    /**
     * 将 self / parent / static 解析为声明类对应的真实类名
     *
     * @access private
     * @param array<string> $types 类型列表
     * @param ReflectionParameter $parameter 当前形参
     * @return array<string>
     */
    private function resolveTypesForParameter(array $types,ReflectionParameter $parameter): array {
        if(!TypeExpression::hasRelative($types))
            return $types;
        $function=$parameter->getDeclaringFunction();
        $declaring=$function instanceof ReflectionMethod?$function->getDeclaringClass():null;
        if($declaring===null)
            return $types;
        return TypeExpression::resolveRelative($types,$declaring);
    }

    /**
     * 将一个PHP类型转为gettype()返回的类型
     *
     * @access public
     * @param string $type 类型
     * @return string
     */
    public function getStandardType(string $type): string {
        // 清除类型前缀
        $type=str_replace('?','',$type);
        $list=array(
            'int'=>'integer',
            'bool'=>'boolean',
            'float'=>'double',
            'null'=>'NULL'
        );
        if(isset($list[$type]))
            return $list[$type];
        return $type;
    }

    /**
     * 将一组PHP类型转为gettype()返回的类型
     *
     * @access public
     * @param array<string> $types 类型数组
     * @return array<string>
     */
    public function getStandardTypes(array $types): array {
        $result=array();
        foreach($types as $type)
            $result[]=$this->getStandardType($type);
        return $result;
    }

    /**
     * 调用对象的方法(参数按签名合并)
     *
     * @access public
     * @param object $object 对象
     * @param string $method 方法名
     * @param array<mixed> $args 参数
     * @return mixed
     * @throws Exception
     * @throws ReflectionException
     */
    public function call(object $object,string $method,array $args=array()): mixed {
        $ref=$this->reflections->getMethodByObject($object,$method);
        $params=$ref->getParameters();
        // 框架在解析实参 → 显式标注的 #[Config] 一并生效(实参优先级更高)
        return $ref->invokeArgs($object,$this->merge($params,$args,true,$ref,$object::class));
    }

    /**
     * 调用函数(参数按签名合并)
     *
     * @access public
     * @param string|callable $function 函数名或闭包
     * @param array<mixed> $args 参数
     * @return mixed
     * @throws Exception
     * @throws ReflectionException
     */
    public function callFunction(string|callable $function,array $args=array()): mixed {
        // 非字符串、非闭包的 callable(可调用对象 / array(对象, 方法))统一转成闭包,
        // 否则 ReflectionFunction 会因类型不符抛 TypeError
        if(!is_string($function)&&!$function instanceof Closure)
            $function=Closure::fromCallable($function);
        $ref=$this->reflections->getFunction($function);
        $params=$ref->getParameters();
        // 同 call(): 框架解析实参时, 显式标注的 #[Config] 生效
        return $ref->invokeArgs($this->merge($params,$args,true,$ref));
    }

    /**
     * 取目标上的 `#[Config]` 注解
     *
     * - 支持三种 target: 属性 / Setter 方法 / 形参;无注解时返回 null
     *
     * @access public
     * @param ReflectionProperty|ReflectionParameter|ReflectionMethod $target 属性、形参或方法
     * @return Config|null
     */
    public function configAttribute(ReflectionProperty|ReflectionParameter|ReflectionMethod $target): ?Config {
        $attributes=$target->getAttributes(Config::class);
        if($attributes===array())
            return null;
        return $attributes[0]->newInstance();
    }

    /**
     * 从编译元数据恢复 `#[Config]` 注解
     *
     * @access private
     * @param array{key:string,has_default:bool,default:mixed,default_object?:true}|null $meta 配置元数据
     * @param ReflectionParameter|null $param 当前形参(对象默认值未缓存时从反射注解重建)
     * @return Config|null
     */
    private function configFromMeta(?array $meta,?ReflectionParameter $param=null): ?Config {
        if($meta===null)
            return null;
        // 对象默认值(枚举 case / new 表达式)不缓存, 从反射注解重建
        if(!empty($meta['default_object'])&&$param!==null)
            return $this->configAttribute($param);
        return $meta['has_default']?new Config($meta['key'],$meta['default']):new Config($meta['key']);
    }

    /**
     * 解析 `#[Config]` 的值(取配置 + 按目标类型做标量转换)
     *
     * - 配置缺失且注解未给默认值: 有**形参默认值**时用形参默认值(由 `$fallback` 传入), 否则为 null
     * - `$types` 为 gettype() 风格的类型列表(与 `castParam()` 对齐)
     *
     * @access public
     * @param Config $config 注解实例
     * @param array<string> $types 目标类型列表(gettype() 风格)
     * @param mixed $fallback 默认值(通常是形参默认值)
     * @return mixed
     */
    public function configValue(Config $config,array $types=array(),mixed $fallback=null): mixed {
        $default=$config->hasDefault()?$config->getDefault():$fallback;
        // 未回填取值回调时退化为默认值(组件仍可单独使用), 转换规则一致
        $value=$this->value_resolver===null?$default:($this->value_resolver)($config->getKey(),$default);
        return $this->castParam($value,$types);
    }

    /**
     * 设置配置取值回调
     *
     * - 由容器回填(接到框架配置), 参数解析器因此不直接依赖配置实现
     *
     * @access public
     * @param callable $resolver 回调(接收配置键与默认值, 返回配置值)
     * @return void
     */
    public function setValueResolver(callable $resolver): void {
        $this->value_resolver=$resolver(...);
    }

    /**
     * 按类型解析出一个实例(由容器回填的回调完成, 未回填时返回 null)
     *
     * - `$non_shared` 为真时走非共享回调, 每次返回新实例
     *
     * @access private
     * @param array<string> $types 类型数组
     * @param ReflectionParameter|null $param 当前形参(供容器识别可选自引用)
     * @param bool $non_shared 是否要求独立实例
     * @return object|null
     */
    private function resolveInstance(array $types,?ReflectionParameter $param=null,bool $non_shared=false): ?object {
        if($non_shared) {
            if($this->non_shared_resolver===null)
                return null;
            return ($this->non_shared_resolver)($types);
        }
        if($this->instance_resolver===null)
            return null;
        return ($this->instance_resolver)($types,$param);
    }

    /**
     * 将请求级缓存解析结果套用作用域
     *
     * @access private
     * @param object $value 解析结果
     * @param string $scope 作用域
     * @param ReflectionParameter $parameter 参数
     * @return object
     * @throws Exception 结果不是请求级缓存
     */
    private function scopeRequestCache(object $value,string $scope,ReflectionParameter $parameter): object {
        if(!$value instanceof RequestCacheInterface)
            throw new Exception(
                'Parameter "'.$parameter->getName().'" annotated with RequestCacheScope did not resolve to RequestCacheInterface.'
            );
        return $value->scope($scope);
    }

}
