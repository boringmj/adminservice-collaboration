<?php

namespace base\Dto;

use BackedEnum;
use LogicException;
use ReflectionClass;
use ReflectionProperty;

use base\Attribute\MapTo;
use base\Orm\Model;

use function array_key_exists;
use function class_exists;
use function get_debug_type;
use function is_array;
use function is_object;
use function is_subclass_of;

/**
 * 请求 DTO 模型绑定默认实现
 *
 * - 目标模型类由 `modelClass()` 声明; DTO 同时实现 `RequestDtoModelInterface`
 * - 默认按构造函数参数名读取同名属性; `#[MapFrom]` 只映射请求键, 不影响模型属性名
 * - 写入走 `Model::fill()`, 受模型 `$fillable` 白名单约束
 * - 需要改字段名或转换嵌套对象时重写 `toModelData()`
 */
trait RequestDtoModelTrait {

    /**
     * 数组递归转换深度上限
     * @var int
     */
    private const MAX_MODEL_ARRAY_DEPTH=8;

    /**
     * 转为新的模型实例(不保存)
     *
     * @access public
     * @return Model
     * @throws LogicException 模型类无效或 DTO 字段不可映射
     */
    public function toModel(): Model {
        $class=static::modelClass();
        if(!class_exists($class)||!is_subclass_of($class,Model::class))
            throw new LogicException(
                'Request DTO "'.static::class.'" model class "'.$class.'" must be a subclass of '.Model::class.'.'
            );
        $reflection=new ReflectionClass($class);
        if(!$reflection->isInstantiable())
            throw new LogicException(
                'Request DTO "'.static::class.'" model class "'.$class.'" must be instantiable.'
            );
        $constructor=$reflection->getConstructor();
        if($constructor!==null&&$constructor->getNumberOfRequiredParameters()>0)
            throw new LogicException(
                'Request DTO "'.static::class.'" model class "'.$class.'" must not require constructor arguments.'
            );
        return $this->fillModel($reflection->newInstance());
    }

    /**
     * 将 DTO 字段写入已有模型实例(不保存)
     *
     * @template T of Model
     * @access public
     * @param T $model 目标模型
     * @return T 传入的模型实例
     */
    public function fillModel(Model $model): Model {
        $model->fill($this->toModelData());
        return $model;
    }

    /**
     * 取写入模型的字段数组
     *
     * - 默认按构造函数参数名读取同名属性; 参数缺少同名属性或属性未初始化时抛异常
     * - 构造参数可加 `#[MapTo('模型属性名')]` 改写写入的模型属性名; 重复映射同一属性抛异常
     * - `BackedEnum` 转为 backing 值, 数组递归转换; 数组嵌套超过 8 层抛异常
     * - 其他对象不自动转换
     * - 覆盖本方法可改名、过滤字段或自定义嵌套对象转换
     *
     * @access protected
     * @return array<string,mixed>
     * @throws LogicException DTO 字段不可读取或映射冲突
     * @throws \InvalidArgumentException 字段值包含不支持自动转换的对象
     */
    protected function toModelData(): array {
        $reflection=new ReflectionClass($this);
        $constructor=$reflection->getConstructor();
        if($constructor===null)
            return array();
        // 继承的构造函数对应声明类的属性; 父类私有属性不能从子类反射视图读取
        $declaring=$constructor->getDeclaringClass();
        $data=array();
        $sources=array();
        foreach($constructor->getParameters() as $param) {
            if($param->isVariadic())
                throw new LogicException(
                    'Request DTO "'.static::class.'" constructor parameter "'.$param->getName().'" must not be variadic.'
                );
            $name=$param->getName();
            $property=self::resolveModelProperty($declaring,$reflection,$name);
            if($property===null)
                throw new LogicException(
                    'Request DTO "'.static::class.'" constructor parameter "'.$name.'" has no matching property.'
                );
            if($property->isStatic())
                throw new LogicException(
                    'Request DTO "'.static::class.'" property "'.$name.'" must not be static.'
                );
            if(!$property->isInitialized($this))
                throw new LogicException(
                    'Request DTO "'.static::class.'" property "'.$name.'" is not initialized.'
                );
            $target=$name;
            $map_to=$param->getAttributes(MapTo::class);
            if($map_to!==array())
                $target=$map_to[0]->newInstance()->getField();
            if(array_key_exists($target,$data))
                throw new LogicException(
                    'Request DTO "'.static::class.'" fields "'.$sources[$target].'" and "'.$name.
                    '" map duplicate model attribute "'.$target.'".'
                );
            $data[$target]=$this->convertModelValue($property->getValue($this),$name);
            $sources[$target]=$name;
        }
        return $data;
    }

    /**
     * 解析构造函数参数对应的属性
     *
     * - 先沿构造函数声明类向上查找, 保证声明类及其祖先的私有属性优先
     * - 再沿实际 DTO 类向上查找至声明类之前, 覆盖子类声明的属性
     * - 只匹配在所在类自身声明的属性; 同名遮蔽时按上述顺序取先命中项
     *
     * @access private
     * @param ReflectionClass<object> $declaring 构造函数声明类
     * @param ReflectionClass<object> $runtime 实际 DTO 类
     * @param string $name 属性名
     * @return ReflectionProperty|null
     */
    private static function resolveModelProperty(ReflectionClass $declaring,ReflectionClass $runtime,string $name): ?ReflectionProperty {
        for($class=$declaring;$class!==false;$class=$class->getParentClass()) {
            $property=self::declaredProperty($class,$name);
            if($property!==null)
                return $property;
        }
        for($class=$runtime;$class!==false&&$class->getName()!==$declaring->getName();$class=$class->getParentClass()) {
            $property=self::declaredProperty($class,$name);
            if($property!==null)
                return $property;
        }
        return null;
    }

    /**
     * 取类自身声明的指定名称属性
     *
     * @access private
     * @param ReflectionClass<object> $class 类反射
     * @param string $name 属性名
     * @return ReflectionProperty|null
     */
    private static function declaredProperty(ReflectionClass $class,string $name): ?ReflectionProperty {
        foreach($class->getProperties() as $property) {
            if($property->getName()===$name
                &&$property->getDeclaringClass()->getName()===$class->getName())
                return $property;
        }
        return null;
    }

    /**
     * 转换单个 DTO 字段值
     *
     * - `BackedEnum` 转为 backing 值; 数组递归处理, 超过深度上限抛异常
     * - 其他对象(嵌套 DTO、UnitEnum、上传对象等)抛出异常, 避免未转换对象进入模型属性
     *
     * @access private
     * @param mixed $value 字段值
     * @param string $field 字段名(数组元素带索引)
     * @param int $depth 当前数组嵌套深度
     * @return mixed
     * @throws \InvalidArgumentException 字段值包含不支持自动转换的对象或数组过深
     */
    private function convertModelValue(mixed $value,string $field,int $depth=0): mixed {
        if($value instanceof BackedEnum)
            return $value->value;
        if(is_array($value)) {
            if($depth>=self::MAX_MODEL_ARRAY_DEPTH)
                throw new \InvalidArgumentException(
                    'Request DTO "'.static::class.'" field "'.$field.'" nested array depth exceeds '.
                    self::MAX_MODEL_ARRAY_DEPTH.'.'
                );
            $converted=array();
            foreach($value as $key=>$item)
                $converted[$key]=$this->convertModelValue($item,$field.'.'.$key,$depth+1);
            return $converted;
        }
        if(is_object($value))
            throw new \InvalidArgumentException(
                'Request DTO "'.static::class.'" field "'.$field.'" of type "'.get_debug_type($value).
                '" cannot be mapped to a model attribute; override toModelData() to convert it.'
            );
        return $value;
    }

    /**
     * 目标模型类名
     *
     * @access protected
     * @return class-string<Model>
     */
    abstract protected static function modelClass(): string;

}
