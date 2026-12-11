<?php

namespace AdminService\Dto;

use AdminService\ArgumentResolver;
use AdminService\ContainerMetadata;
use AdminService\Exception;
use AdminService\FormValidator;
use AdminService\Http\ValidationException;
use AdminService\ReflectionCache;
use base\Request;
use base\RequestDtoValidationInterface;
use BackedEnum;
use ReflectionMethod;

use function array_diff_key;
use function array_filter;
use function array_flip;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_unique;
use function array_values;
use function enum_exists;
use function get_debug_type;
use function implode;
use function in_array;
use function is_int;
use function is_scalar;
use function is_string;
use function is_subclass_of;
use function ltrim;
use function preg_match;
use function substr;
use function trim;
use function var_export;

/**
 * 请求 DTO 装配器
 *
 * - 按构造函数参数装配: 参数名即请求键名, `MapFrom` 可改名; 支持 `Source` 类级数据区声明
 * - 缺键时取构造函数默认值或 null; 既无默认值也不可空的参数记为字段错误
 * - 类型转换与参数解析器口径一致; `BackedEnum` 用 `tryFrom()` 转换
 * - 实现了 `RequestDtoValidationInterface` 时复用 `FormValidator` 执行规则校验
 * - 字段错误一次性收集, 以 `ValidationException`(422) 抛出
 *
 * @access public
 * @package AdminService\Dto
 * @version 1.0.0
 */
final class RequestDtoHydrator {

    /**
     * 请求对象
     * @var Request
     */
    private Request $request;

    /**
     * 参数解析器(复用类型判断与标量转换)
     * @var ArgumentResolver
     */
    private ArgumentResolver $arguments;

    /**
     * 容器元数据缓存(构造参数与数据区位掩码)
     * @var ContainerMetadata
     */
    private ContainerMetadata $metadata;

    /**
     * 反射缓存
     * @var ReflectionCache
     */
    private ReflectionCache $reflections;

    /**
     * 构造方法
     *
     * @access public
     * @param Request $request 当前请求
     * @param ArgumentResolver $arguments 参数解析器
     * @param ContainerMetadata $metadata 容器元数据缓存
     * @param ReflectionCache $reflections 反射缓存
     */
    public function __construct(
        Request $request,
        ArgumentResolver $arguments,
        ContainerMetadata $metadata,
        ReflectionCache $reflections
    ) {
        $this->request=$request;
        $this->arguments=$arguments;
        $this->metadata=$metadata;
        $this->reflections=$reflections;
    }

    /**
     * 从请求数据装配 DTO
     *
     * @access public
     * @param class-string $class DTO 类名
     * @return object
     * @throws Exception|ValidationException
     */
    public function hydrate(string $class): object {
        $reflection=$this->reflections->getClass($class);
        if(!$reflection->isInstantiable())
            throw new Exception('Request DTO "'.$class.'" is not instantiable.');
        $params=$this->metadata->constructorParams($class);
        $constructor=$reflection->getConstructor();
        $mask=$this->metadata->sourceMask($class)??Request::ALL_PARAM;
        // self / parent 以构造函数声明类为准, 继承而来的构造函数不能按当前 DTO 解析
        $declaring_class=$constructor===null?$class:$constructor->getDeclaringClass()->getName();
        // 缺键与显式 null 必须区分, 用独立对象作为缺省标记
        $sentinel=new \stdClass();
        $values=array();
        $data=array();
        $errors=array();
        $missing_fields=array();
        foreach($params as $index=>$meta) {
            $name=(string)$meta['name'];
            if(!empty($meta['is_variadic']))
                throw new Exception('Request DTO "'.$class.'" constructor parameter "'.$name.'" must not be variadic.');
            $types=$this->resolveTypes((array)$meta['types'],$declaring_class);
            $key=(string)($meta['map']??'');
            if($key==='')
                $key=$name;
            $raw=$this->request->param($key,$mask,$sentinel);
            $missing=$raw===$sentinel;
            $data[$name]=$missing?null:self::validationValue($raw);
            if($missing) {
                if(!empty($meta['has_default'])) {
                    // 对象默认值(枚举 case / new 表达式)不在元数据中缓存, 从反射实时读取
                    $default=!empty($meta['default_object'])
                        ?$this->reflectionDefault($constructor,$index)
                        :$meta['default'];
                    $values[]=$default;
                    // 校验看到的是实际生效的默认值, 而不是缺失的 null
                    $data[$name]=self::validationValue($default);
                } elseif(!empty($meta['allows_null'])) {
                    $values[]=null;
                } else {
                    $errors[$name][]=self::requiredMessage($name);
                    $missing_fields[]=$name;
                }
                continue;
            }
            $result=$this->castValue($types,$name,$raw);
            if($result['ok'])
                $values[]=$result['value'];
            else
                $errors[$name][]=$result['error'];
        }
        $this->collectRuleData($class,$mask,$sentinel,$data);
        $this->validate($class,$data,$errors,$missing_fields);
        // 有字段错误时不构造对象, 避免产生部分初始化的 DTO
        if($errors!==array())
            throw $this->validationException($errors);
        return $reflection->newInstanceArgs($values);
    }

    /**
     * 读取构造参数的默认值(对象默认值不进元数据)
     *
     * @access private
     * @param ReflectionMethod|null $constructor 构造函数
     * @param int $index 参数位置
     * @return mixed
     */
    private function reflectionDefault(?ReflectionMethod $constructor,int $index): mixed {
        return $constructor===null?null:$constructor->getParameters()[$index]->getDefaultValue();
    }

    /**
     * 转换单个参数值
     *
     * @access private
     * @param array<string> $types 已解析的类型列表
     * @param string $name 字段名
     * @param mixed $value 请求值
     * @return array{ok:bool,value?:mixed,error?:string}
     */
    private function castValue(array $types,string $name,mixed $value): array {
        if($types===array()||in_array('',$types,true)||in_array('mixed',$types,true))
            return array('ok'=>true,'value'=>$value);
        // 显式 null 且类型允许 null: 直接接受, 不进入枚举转换
        if($value===null&&in_array('NULL',$types,true))
            return array('ok'=>true,'value'=>null);
        $enum_type=null;
        foreach($types as $type) {
            if($type===''||$type==='NULL'||$type==='mixed'||$type==='object')
                continue;
            if(enum_exists($type)) {
                $enum_type=$type;
                break;
            }
        }
        // BackedEnum 优先按枚举规则转换, 失败时回落到联合类型中的其余成员
        if($enum_type!==null) {
            $result=$this->castEnum($enum_type,$value,$name);
            if($result['ok'])
                return $result;
            $others=array_values(array_filter($types,static function(string $type) use($enum_type): bool {
                return $type!==$enum_type;
            }));
            if($others!==array()&&$this->arguments->isValidType($value,$others))
                return array('ok'=>true,'value'=>$this->arguments->castParam($value,$others));
            return $result;
        }
        if(!$this->arguments->isValidType($value,$types))
            return array('ok'=>false,'error'=>self::typeMessage($name,$value,$types));
        return array('ok'=>true,'value'=>$this->arguments->castParam($value,$types));
    }

    /**
     * 转换 BackedEnum 参数
     *
     * - 整数 backing 只接受整数或整数字符串, 不做浮点截断
     * - 失败原因是值无法对应到枚举 case
     *
     * @access private
     * @param class-string<BackedEnum> $enum_class 枚举类名
     * @param mixed $value 请求值
     * @param string $name 字段名
     * @return array{ok:bool,value?:mixed,error?:string}
     */
    private function castEnum(string $enum_class,mixed $value,string $name): array {
        if($value instanceof $enum_class)
            return array('ok'=>true,'value'=>$value);
        $backing=(string)(new \ReflectionEnum($enum_class))->getBackingType();
        if($backing==='int') {
            if(is_string($value)) {
                $int=self::intFromString($value);
                if($int===null)
                    return array('ok'=>false,'error'=>self::enumMessage($enum_class,$name,$value));
                $value=$int;
            } elseif(!is_int($value))
                return array('ok'=>false,'error'=>self::enumMessage($enum_class,$name,$value));
        } else {
            if(is_int($value))
                $value=(string)$value;
            elseif(!is_string($value))
                return array('ok'=>false,'error'=>self::enumMessage($enum_class,$name,$value));
        }
        $case=$enum_class::tryFrom($value);
        if($case===null)
            return array('ok'=>false,'error'=>self::enumMessage($enum_class,$name,$value));
        return array('ok'=>true,'value'=>$case);
    }

    /**
     * 将整数字符串转为 int
     *
     * - 超出 int 范围的字符串返回 null, 不做夹取
     *
     * @access private
     * @param string $value 整数字符串
     * @return int|null
     */
    private static function intFromString(string $value): ?int {
        $value=trim($value);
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
     * 解析 self / parent / static 为真实类名
     *
     * @access private
     * @param array<string> $types 类型列表
     * @param string $declaring 构造函数声明类(继承构造函数时不是当前 DTO)
     * @return array<string>
     */
    private function resolveTypes(array $types,string $declaring): array {
        if(!in_array('self',$types,true)&&!in_array('static',$types,true)&&!in_array('parent',$types,true))
            return $types;
        $reflection=$this->reflections->getClass($declaring);
        $resolved=array();
        foreach($types as $type) {
            if($type==='self'||$type==='static') {
                $resolved[]=$reflection->getName();
                continue;
            }
            if($type==='parent') {
                $parent=$reflection->getParentClass();
                if($parent!==false) {
                    $resolved[]=$parent->getName();
                    continue;
                }
            }
            $resolved[]=$type;
        }
        return array_values(array_unique($resolved));
    }

    /**
     * 补充规则字段的校验数据
     *
     * - 规则可以包含不进入构造函数的字段(如确认密码), 按同一数据区掩码读取
     *
     * @access private
     * @param string $class DTO 类名
     * @param int $mask 数据区位掩码
     * @param object $sentinel 缺省标记
     * @param array<string,mixed> $data 校验数据(追加)
     * @return void
     */
    private function collectRuleData(string $class,int $mask,object $sentinel,array &$data): void {
        if(!is_subclass_of($class,RequestDtoValidationInterface::class))
            return;
        foreach(array_keys($class::rules()) as $field) {
            $field=(string)$field;
            if(array_key_exists($field,$data))
                continue;
            $raw=$this->request->param($field,$mask,$sentinel);
            $data[$field]=$raw===$sentinel?null:$raw;
        }
    }

    /**
     * 执行 DTO 规则校验
     *
     * - 只校验已声明规则的字段; 校验数据取请求原值
     * - 装配阶段已记为缺失的字段不再重复执行规则, 避免同一字段出现两条必填消息
     *
     * @access private
     * @param string $class DTO 类名
     * @param array<string,mixed> $data 请求原值
     * @param array<string,list<string>> $errors 字段错误(追加)
     * @param array<string> $skip_rules 跳过规则校验的字段
     * @return void
     */
    private function validate(string $class,array $data,array &$errors,array $skip_rules=array()): void {
        if(!is_subclass_of($class,RequestDtoValidationInterface::class))
            return;
        $rules=$class::rules();
        if($skip_rules!==array())
            $rules=array_diff_key($rules,array_flip($skip_rules));
        $validator=new FormValidator($data,$rules,$class::messages());
        $validator->validate();
        foreach($validator->getErrors(true) as $field=>$messages) {
            if(!isset($errors[$field]))
                $errors[$field]=array();
            foreach((array)$messages as $message)
                $errors[$field][]=(string)$message;
        }
    }

    /**
     * 校验数据中的值
     *
     * - 枚举值(默认值或请求原值)以 backing 值参与校验, 避免 FormValidator 把枚举对象当作非法值
     *
     * @access private
     * @param mixed $value 值
     * @return mixed
     */
    private static function validationValue(mixed $value): mixed {
        return $value instanceof BackedEnum?$value->value:$value;
    }

    /**
     * 构造校验失败异常
     *
     * @access private
     * @param array<string,list<string>> $errors 字段错误
     * @return ValidationException
     */
    private function validationException(array $errors): ValidationException {
        $normalized=array();
        $first='';
        foreach($errors as $field=>$messages) {
            $list=array_values(array_unique(array_map('strval',(array)$messages)));
            $normalized[(string)$field]=$list;
            if($first===''&&$list!==array())
                $first=$field.': '.$list[0];
        }
        return new ValidationException($first,$normalized);
    }

    /**
     * 必填字段错误消息
     *
     * @access private
     * @param string $name 字段名
     * @return string
     */
    private static function requiredMessage(string $name): string {
        return '字段 "'.$name.'" 不能为空';
    }

    /**
     * 类型错误消息
     *
     * @access private
     * @param string $name 字段名
     * @param mixed $value 请求值
     * @param array<string> $types 期望类型
     * @return string
     */
    private static function typeMessage(string $name,mixed $value,array $types): string {
        $expected=implode('|',array_values(array_filter($types,static function(string $type): bool {
            return $type!==''&&$type!=='NULL'&&$type!=='mixed';
        })));
        return '字段 "'.$name.'" 类型无效, 需要 '.($expected===''?'mixed':$expected).
            ', 实际为 '.get_debug_type($value);
    }

    /**
     * 枚举取值错误消息
     *
     * @access private
     * @param class-string<BackedEnum> $enum_class 枚举类名
     * @param string $name 字段名
     * @param mixed $value 请求值
     * @return string
     */
    private static function enumMessage(string $enum_class,string $name,mixed $value): string {
        $allowed=implode(', ',array_map(static function(BackedEnum $case): string {
            return (string)$case->value;
        },$enum_class::cases()));
        return '字段 "'.$name.'" 的值无效, '.self::valueText($value).' 不能转换为 '.$enum_class.
            ' ('.$allowed.')';
    }

    /**
     * 错误消息中的值描述
     *
     * - 标量显示原值, 其余显示类型
     *
     * @access private
     * @param mixed $value 值
     * @return string
     */
    private static function valueText(mixed $value): string {
        return is_scalar($value)||$value===null?var_export($value,true):get_debug_type($value);
    }

}
