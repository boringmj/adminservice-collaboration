<?php

namespace base\Dto;

use BackedEnum;
use InvalidArgumentException;
use LogicException;
use ReflectionClass;
use ReflectionEnum;
use ReflectionIntersectionType;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionUnionType;
use Stringable;

use base\Attribute\MapFrom;
use base\Attribute\MapTo;
use base\Orm\Model;

use function array_key_exists;
use function enum_exists;
use function get_debug_type;
use function in_array;
use function is_array;
use function is_bool;
use function is_callable;
use function is_finite;
use function is_float;
use function is_int;
use function is_iterable;
use function is_numeric;
use function is_object;
use function is_scalar;
use function is_string;
use function is_subclass_of;
use function ltrim;
use function preg_match;
use function strtolower;
use function substr;
use function trim;
use function var_export;

/**
 * 响应 DTO 模型绑定默认实现
 *
 * - 按构造函数参数名读取模型属性或数组键; 可用 `#[MapFrom]` 指定模型属性键
 * - 需要关联转换或复杂字段逻辑时单独实现 `fromModel()`
 * - 标量按弱类型规则转换; `BackedEnum` 按 backing 值转换; 其他类类型要求已是实例
 * - 输出字段仍由 `toArray()` 决定, 本 trait 不导出属性
 */
trait ResponseDtoModelTrait {

    /**
     * 从模型构造响应 DTO
     *
     * @access public
     * @param Model $model 数据源模型
     * @return static
     * @throws InvalidArgumentException 字段缺失或类型无法转换
     * @throws LogicException DTO 声明不受支持
     */
    public static function fromModel(Model $model): static {
        return static::fromArray($model->getAttributes());
    }

    /**
     * 从字段数组构造响应 DTO
     *
     * - 按构造函数参数名取数组键; 构造参数可用 `#[MapFrom('模型属性名')]` 改读取键
     * - 缺键依次使用参数默认值、可空 `null`; 多余数据键忽略; 构造函数参数不能声明为可变参数
     * - 两个字段映射到同一源键时抛异常; 响应 DTO 构造参数不能使用 `#[MapTo]`
     *
     * @access public
     * @param array<string,mixed> $data 字段数组
     * @return static
     * @throws InvalidArgumentException 字段缺失或类型无法转换
     * @throws LogicException DTO 声明不受支持
     */
    public static function fromArray(array $data): static {
        $class=static::class;
        $reflection=new ReflectionClass($class);
        if(!$reflection->isInstantiable())
            throw new LogicException('Response DTO "'.$class.'" is not instantiable.');
        $constructor=$reflection->getConstructor();
        if($constructor===null)
            return $reflection->newInstance();
        $declaring=$constructor->getDeclaringClass()->getName();
        $parameters=$constructor->getParameters();
        $keys=array();
        $sources=array();
        foreach($parameters as $index=>$param) {
            if($param->isVariadic())
                throw new LogicException(
                    'Response DTO "'.$class.'" constructor parameter "'.$param->getName().'" must not be variadic.'
                );
            if($param->getAttributes(MapTo::class)!==array())
                throw new LogicException(
                    'Response DTO "'.$class.'" field "'.$param->getName().
                    '" cannot use MapTo; use MapFrom for model attribute mapping.'
                );
            $name=$param->getName();
            $key=$name;
            $map_from=$param->getAttributes(MapFrom::class);
            if($map_from!==array())
                $key=$map_from[0]->newInstance()->getKey();
            if(isset($sources[$key]))
                throw new LogicException(
                    'Response DTO "'.$class.'" fields "'.$sources[$key].'" and "'.$name.
                    '" map duplicate source key "'.$key.'".'
                );
            $sources[$key]=$name;
            $keys[$index]=$key;
        }
        $values=array();
        foreach($parameters as $index=>$param) {
            $name=$param->getName();
            $key=$keys[$index];
            if(array_key_exists($key,$data)) {
                $values[]=self::convertValue($param,$data[$key],$declaring,$class);
                continue;
            }
            if($param->isDefaultValueAvailable()) {
                $values[]=$param->getDefaultValue();
                continue;
            }
            if(self::isExplicitlyNullable($param)) {
                $values[]=null;
                continue;
            }
            if($key!==$name)
                throw new InvalidArgumentException(
                    'Response DTO "'.$class.'" field "'.$name.'" (source key "'.$key.'") is missing.'
                );
            throw new InvalidArgumentException(
                'Response DTO "'.$class.'" field "'.$name.'" is missing.'
            );
        }
        return $reflection->newInstanceArgs($values);
    }

    /**
     * 判断参数是否显式声明可空类型
     *
     * - `?T` / `T|null` 返回 true
     * - `mixed` 与无类型参数虽然 `allowsNull()` 为真, 缺键仍按缺失处理
     *
     * @access private
     * @param ReflectionParameter $param 构造函数参数
     * @return bool
     */
    private static function isExplicitlyNullable(ReflectionParameter $param): bool {
        $type=$param->getType();
        if($type===null)
            return false;
        if($type instanceof ReflectionNamedType) {
            $name=strtolower($type->getName());
            return $name!=='mixed'&&$name!=='null'&&$type->allowsNull();
        }
        if($type instanceof ReflectionUnionType) {
            foreach($type->getTypes() as $member) {
                if($member instanceof ReflectionNamedType&&strtolower($member->getName())==='null')
                    return true;
            }
        }
        return false;
    }

    /**
     * 转换单个构造参数值
     *
     * @access private
     * @param ReflectionParameter $param 构造函数参数
     * @param mixed $value 字段值
     * @param class-string $declaring 构造函数声明类
     * @param class-string $dto_class 响应 DTO 类名
     * @return mixed
     * @throws InvalidArgumentException 类型不匹配或无法转换
     */
    private static function convertValue(ReflectionParameter $param,mixed $value,string $declaring,string $dto_class): mixed {
        $type=$param->getType();
        $field=$param->getName();
        if($type===null)
            return $value;
        if($value===null) {
            if($type->allowsNull())
                return null;
            throw new InvalidArgumentException(
                'Response DTO "'.$dto_class.'" field "'.$field.'" must not be null.'
            );
        }
        if($type instanceof ReflectionNamedType) {
            $name=self::resolveTypeName($type->getName(),$declaring);
            return $type->isBuiltin()
                ?self::castBuiltin($name,$value,$field,$dto_class)
                :self::castClass($name,$value,$field,$dto_class);
        }
        if($type instanceof ReflectionUnionType) {
            foreach($type->getTypes() as $member) {
                if($member instanceof ReflectionNamedType&&self::matchesNamedType($member,$value,$declaring))
                    return $value;
                if($member instanceof ReflectionIntersectionType
                    &&self::matchesIntersectionType($member,$value,$declaring))
                    return $value;
            }
            $last=null;
            $scalar=array();
            $others=array();
            foreach($type->getTypes() as $member) {
                if(!$member instanceof ReflectionNamedType||$member->getName()==='null')
                    continue;
                if($member->isBuiltin()&&in_array($member->getName(),array('int','float','string','bool'),true))
                    $scalar[$member->getName()]=$member;
                else
                    $others[]=$member;
            }
            // 标量联合按 PHP 弱类型偏好顺序尝试: int → float → string → bool
            if(is_string($value)&&is_numeric($value)&&isset($scalar['int'])&&isset($scalar['float'])) {
                if(preg_match('/^[+-]?\d+$/',self::numericTrim($value))!==1)
                    return (float)$value;
                $int=self::intFromString($value);
                return $int!==null?$int:(float)$value;
            }
            foreach(array('int','float','string','bool') as $name) {
                if(!isset($scalar[$name]))
                    continue;
                try {
                    return self::castBuiltin($name,$value,$field,$dto_class);
                } catch(InvalidArgumentException $e) {
                    $last=$e;
                }
            }
            foreach($others as $member) {
                $name=self::resolveTypeName($member->getName(),$declaring);
                try {
                    return $member->isBuiltin()
                        ?self::castBuiltin($name,$value,$field,$dto_class)
                        :self::castClass($name,$value,$field,$dto_class);
                } catch(InvalidArgumentException $e) {
                    $last=$e;
                }
            }
            throw new InvalidArgumentException(
                'Response DTO "'.$dto_class.'" field "'.$field.'" value '.self::valueText($value).
                ' does not match declared type "'.(string)$param->getType().'".',
                0,
                $last
            );
        }
        if($type instanceof ReflectionIntersectionType) {
            if(!is_object($value)||!self::matchesIntersectionType($type,$value,$declaring))
                throw new InvalidArgumentException(
                    'Response DTO "'.$dto_class.'" field "'.$field.'" value '.self::valueText($value).
                    ' does not satisfy type "'.(string)$param->getType().'".'
                );
            return $value;
        }
        throw new LogicException(
            'Response DTO "'.$dto_class.'" field "'.$field.'" has an unsupported type declaration.'
        );
    }

    /**
     * 判断对象是否满足交叉类型全部成员
     *
     * @access private
     * @param ReflectionIntersectionType $type 交叉类型
     * @param mixed $value 字段值
     * @param class-string $declaring 构造函数声明类
     * @return bool
     */
    private static function matchesIntersectionType(ReflectionIntersectionType $type,mixed $value,string $declaring): bool {
        if(!is_object($value))
            return false;
        foreach($type->getTypes() as $member) {
            if(!$member instanceof ReflectionNamedType||$member->isBuiltin())
                continue;
            $name=self::resolveTypeName($member->getName(),$declaring);
            if(!$value instanceof $name)
                return false;
        }
        return true;
    }

    /**
     * 判断值是否已符合某个声明类型
     *
     * @access private
     * @param ReflectionNamedType $type 声明类型
     * @param mixed $value 字段值
     * @param class-string $declaring 构造函数声明类
     * @return bool
     */
    private static function matchesNamedType(ReflectionNamedType $type,mixed $value,string $declaring): bool {
        $name=self::resolveTypeName($type->getName(),$declaring);
        if($type->isBuiltin()) {
            return match($name) {
                'mixed'=>true,
                'int'=>is_int($value),
                'float'=>is_float($value),
                'string'=>is_string($value),
                'bool'=>is_bool($value),
                'array'=>is_array($value),
                'object'=>is_object($value),
                'iterable'=>is_iterable($value),
                'callable'=>is_callable($value),
                'true'=>$value===true,
                'false'=>$value===false,
                default=>false,
            };
        }
        return $value instanceof $name;
    }

    /**
     * 转换内置类型
     *
     * - 标量按弱类型规则转换: 整数字符串转 int, 数字字符串转 float, 标量转 string, 标量转 bool
     * - 整数字符串超出 int 范围或非法数值不静默夹取
     *
     * @access private
     * @param string $type 内置类型名
     * @param mixed $value 字段值
     * @param string $field 字段名
     * @param class-string $dto_class 响应 DTO 类名
     * @return mixed
     * @throws InvalidArgumentException 类型不匹配
     */
    private static function castBuiltin(string $type,mixed $value,string $field,string $dto_class): mixed {
        switch($type) {
            case 'mixed':
                return $value;
            case 'int':
                if(is_int($value))
                    return $value;
                if(is_string($value)) {
                    $int=self::intFromString($value);
                    if($int!==null)
                        return $int;
                    if(is_numeric($value)) {
                        // 整数字符串超出 int 范围时直接拒绝, 不能经 float 舍入回退
                        if(preg_match('/^[+-]?\d+$/',self::numericTrim($value))===1)
                            throw self::invalidType($dto_class,$field,'int',$value);
                        $float=(float)$value;
                        if(is_finite($float)&&$float>=(float)PHP_INT_MIN&&$float<(float)PHP_INT_MAX)
                            return (int)$float;
                    }
                } elseif(is_float($value)&&is_finite($value)
                    &&$value>=(float)PHP_INT_MIN&&$value<(float)PHP_INT_MAX) {
                    return (int)$value;
                } elseif(is_bool($value)) {
                    return (int)$value;
                }
                throw self::invalidType($dto_class,$field,'int',$value);
            case 'float':
                if(is_float($value))
                    return $value;
                if(is_int($value)||is_bool($value))
                    return (float)$value;
                if(is_string($value)&&is_numeric($value)) {
                    return (float)$value;
                }
                throw self::invalidType($dto_class,$field,'float',$value);
            case 'string':
                if(is_string($value))
                    return $value;
                if(is_int($value)||is_float($value))
                    return (string)$value;
                if(is_bool($value))
                    return $value?'1':'';
                if($value instanceof Stringable)
                    return (string)$value;
                throw self::invalidType($dto_class,$field,'string',$value);
            case 'bool':
                if(is_bool($value))
                    return $value;
                if(is_int($value)||is_float($value)||is_string($value))
                    return (bool)$value;
                throw self::invalidType($dto_class,$field,'bool',$value);
            case 'array':
                if(is_array($value))
                    return $value;
                throw self::invalidType($dto_class,$field,'array',$value);
            case 'object':
                if(is_object($value))
                    return $value;
                throw self::invalidType($dto_class,$field,'object',$value);
            case 'iterable':
                if(is_iterable($value))
                    return $value;
                throw self::invalidType($dto_class,$field,'iterable',$value);
            case 'callable':
                if(is_callable($value))
                    return $value;
                throw self::invalidType($dto_class,$field,'callable',$value);
            case 'true':
                if($value===true)
                    return true;
                throw self::invalidType($dto_class,$field,'true',$value);
            case 'false':
                if($value===false)
                    return false;
                throw self::invalidType($dto_class,$field,'false',$value);
            case 'null':
                throw self::invalidType($dto_class,$field,'null',$value);
        }
        throw new LogicException(
            'Response DTO "'.$dto_class.'" field "'.$field.'" has unsupported builtin type "'.$type.'".'
        );
    }

    /**
     * 转换类类型值
     *
     * - 已是目标类实例时直接返回; `BackedEnum` 按 backing 值转换
     * - 其余类类型不自动转换
     *
     * @access private
     * @param class-string $type 类名(已解析 self / parent / static)
     * @param mixed $value 字段值
     * @param string $field 字段名
     * @param class-string $dto_class 响应 DTO 类名
     * @return object
     * @throws InvalidArgumentException 类型不匹配或枚举值非法
     */
    private static function castClass(string $type,mixed $value,string $field,string $dto_class): object {
        if($value instanceof $type)
            return $value;
        if(enum_exists($type))
            return self::castEnum($type,$value,$field,$dto_class);
        throw new InvalidArgumentException(
            'Response DTO "'.$dto_class.'" field "'.$field.'" must be '.$type.', '.get_debug_type($value).' given.'
        );
    }

    /**
     * 按 backing 值转换枚举
     *
     * - 整数 backing 只接受整数或整数字符串, 不做浮点截断
     * - 非法值抛出异常, 不静默回退为 null
     *
     * @access private
     * @param class-string<BackedEnum> $enum_class 枚举类名
     * @param mixed $value 字段值
     * @param string $field 字段名
     * @param class-string $dto_class 响应 DTO 类名
     * @return BackedEnum
     * @throws InvalidArgumentException 值无法转换为枚举
     */
    private static function castEnum(string $enum_class,mixed $value,string $field,string $dto_class): BackedEnum {
        if(!is_subclass_of($enum_class,BackedEnum::class))
            throw new InvalidArgumentException(
                'Response DTO "'.$dto_class.'" field "'.$field.'" type "'.$enum_class.'" must be a BackedEnum.'
            );
        $original=$value;
        $backing=(string)(new ReflectionEnum($enum_class))->getBackingType();
        if($backing==='int') {
            if(is_string($value)) {
                $int=self::intFromString($value);
                if($int===null)
                    throw new InvalidArgumentException(
                        'Response DTO "'.$dto_class.'" field "'.$field.'" value '.self::valueText($original).
                        ' cannot be converted to "'.$enum_class.'".'
                    );
                $value=$int;
            } elseif(!is_int($value)) {
                throw new InvalidArgumentException(
                    'Response DTO "'.$dto_class.'" field "'.$field.'" value '.self::valueText($original).
                    ' cannot be converted to "'.$enum_class.'".'
                );
            }
        } else {
            if(is_int($value))
                $value=(string)$value;
            elseif(!is_string($value))
                throw new InvalidArgumentException(
                    'Response DTO "'.$dto_class.'" field "'.$field.'" value '.self::valueText($original).
                    ' cannot be converted to "'.$enum_class.'".'
                );
        }
        $case=$enum_class::tryFrom($value);
        if($case===null)
            throw new InvalidArgumentException(
                'Response DTO "'.$dto_class.'" field "'.$field.'" value '.self::valueText($original).
                ' cannot be converted to "'.$enum_class.'".'
            );
        return $case;
    }

    /**
     * 解析 self / parent / static 类型名
     *
     * @access private
     * @param string $name 类型名
     * @param class-string $declaring 构造函数声明类
     * @return class-string|string 解析后的类名或内置类型名
     */
    private static function resolveTypeName(string $name,string $declaring): string {
        $lower=strtolower($name);
        if($lower==='self'||$lower==='static')
            return $declaring;
        if($lower==='parent') {
            $parent=(new ReflectionClass($declaring))->getParentClass();
            if($parent!==false)
                return $parent->getName();
        }
        return $name;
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
        $value=self::numericTrim($value);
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
     * - 不包含 NUL 字节, 与 `is_numeric()` 的空白规则一致
     *
     * @access private
     * @param string $value 字符串
     * @return string
     */
    private static function numericTrim(string $value): string {
        return trim($value," \t\n\r\v\f");
    }

    /**
     * 构造类型不匹配异常
     *
     * @access private
     * @param class-string $dto_class 响应 DTO 类名
     * @param string $field 字段名
     * @param string $expected 期望类型
     * @param mixed $value 实际值
     * @return InvalidArgumentException
     */
    private static function invalidType(string $dto_class,string $field,string $expected,mixed $value): InvalidArgumentException {
        return new InvalidArgumentException(
            'Response DTO "'.$dto_class.'" field "'.$field.'" must be '.$expected.', '.get_debug_type($value).' given.'
        );
    }

    /**
     * 错误消息中的值描述
     *
     * @access private
     * @param mixed $value 字段值
     * @return string
     */
    private static function valueText(mixed $value): string {
        return is_scalar($value)||$value===null?var_export($value,true):get_debug_type($value);
    }

}
