<?php

namespace AdminService\Dto;

use AdminService\ArgumentResolver;
use AdminService\ContainerMetadata;
use AdminService\Exception;
use AdminService\FormValidator;
use AdminService\Http\ValidationException;
use AdminService\ReflectionCache;
use AdminService\TypeExpression;
use base\AbstractUploadFiles;
use base\AbstractUploadFilesForm;
use base\Request;
use base\Dto\RequestDtoInterface;
use base\Dto\RequestDtoSceneValidationInterface;
use base\Dto\RequestDtoValidationInterface;
use BackedEnum;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;

use function array_diff_key;
use function array_filter;
use function array_is_list;
use function array_flip;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_unique;
use function array_values;
use function class_exists;
use function count;
use function enum_exists;
use function get_debug_type;
use function implode;
use function in_array;
use function is_a;
use function is_array;
use function is_int;
use function is_scalar;
use function is_string;
use function is_subclass_of;
use function var_export;

/**
 * 请求 DTO 装配器
 *
 * - 按构造函数参数装配: 参数名即请求键名, `MapFrom` 可改名; 支持 `Source` 类级数据区声明
 * - 参数类型实现 `RequestDtoInterface` 时按同名子数组递归装配, 错误键使用 `父字段.子字段`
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
     * 嵌套深度上限
     * @var int
     */
    private int $max_depth;

    /**
     * 构造方法
     *
     * @access public
     * @param Request $request 当前请求
     * @param ArgumentResolver $arguments 参数解析器
     * @param ContainerMetadata $metadata 容器元数据缓存
     * @param ReflectionCache $reflections 反射缓存
     * @param int $max_depth 嵌套深度上限
     * @throws Exception 嵌套深度上限小于 1
     */
    public function __construct(
        Request $request,
        ArgumentResolver $arguments,
        ContainerMetadata $metadata,
        ReflectionCache $reflections,
        int $max_depth=8
    ) {
        if($max_depth<1)
            throw new Exception('Request DTO max depth must be greater than or equal to 1.');
        $this->request=$request;
        $this->arguments=$arguments;
        $this->metadata=$metadata;
        $this->reflections=$reflections;
        $this->max_depth=$max_depth;
    }

    /**
     * 从请求数据装配 DTO
     *
     * @access public
     * @param class-string $class DTO 类名
     * @param Input|null $input 数据源(null 时读取当前请求)
     * @param string $prefix 字段错误前缀
     * @param int $depth 当前嵌套深度
     * @param string|null $scene 校验场景(仅顶层)
     * @return object
     * @throws Exception|ValidationException
     */
    public function hydrate(
        string $class,
        ?Input $input=null,
        string $prefix='',
        int $depth=0,
        ?string $scene=null
    ): object {
        $reflection=$this->reflections->getClass($class);
        if(!$reflection->isInstantiable())
            throw new Exception('Request DTO "'.$class.'" is not instantiable.');
        $params=$this->metadata->constructorParams($class);
        $constructor=$reflection->getConstructor();
        $class_mask=null;
        if($input===null) {
            $class_mask=$this->metadata->sourceMask($class)??Request::ALL_PARAM;
            $input=new RequestInput($this->request,$class_mask);
        }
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
            $field=$prefix.$name;
            if(!empty($meta['is_variadic']))
                throw new Exception('Request DTO "'.$class.'" constructor parameter "'.$name.'" must not be variadic.');
            $types=$this->resolveTypes((array)$meta['types'],$declaring_class);
            $key=(string)($meta['map']??'');
            if($key==='')
                $key=$name;
            $upload=$this->uploadKind($types);
            if($upload!==null) {
                if(!($input instanceof RequestInput))
                    throw new Exception('Upload fields are only supported in top-level request DTOs.');
                $value=$upload==='form'
                    ?$this->request->files()
                    :$this->request->files()->getFilesByField($key);
                if($value===null) {
                    if(!empty($meta['has_default'])) {
                        $default=!empty($meta['default_object'])
                            ?$this->reflectionDefault($constructor,$index)
                            :$meta['default'];
                        $values[]=$default;
                        $data[$name]=self::validationValue($default);
                    } elseif(!empty($meta['allows_null'])) {
                        $values[]=null;
                        $data[$name]=null;
                    } else {
                        $errors[$field][]=self::requiredMessage($field);
                        $missing_fields[]=$name;
                    }
                    continue;
                }
                if(!$this->arguments->isValidType($value,$types)) {
                    $errors[$field][]=self::typeMessage($field,$value,$types);
                    continue;
                }
                $count=$this->uploadCount($value);
                if($count===0&&!empty($meta['has_default'])) {
                    $default=!empty($meta['default_object'])
                        ?$this->reflectionDefault($constructor,$index)
                        :$meta['default'];
                    $values[]=$default;
                    $data[$name]=$default instanceof AbstractUploadFiles
                        ||$default instanceof AbstractUploadFilesForm
                        ?$this->uploadCount($default)
                        :self::validationValue($default);
                    continue;
                }
                if($count===0&&!empty($meta['allows_null'])) {
                    $values[]=null;
                    $data[$name]=null;
                    continue;
                }
                $values[]=$value;
                $data[$name]=$count===0?null:$count;
                continue;
            }
            $mask=(int)($meta['source']??$class_mask??Request::ALL_PARAM);
            $raw=$input instanceof RequestInput
                ?$input->valueWithMask($key,$mask,$sentinel)
                :$input->value($key,$sentinel);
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
                    if($default instanceof RequestDtoInterface) {
                        if($depth+1>$this->max_depth)
                            $errors[$field][]='字段 "'.$field.'" 嵌套层级超过上限';
                        else
                            self::mergeErrors($errors,$this->validateObject(
                                $default::class,
                                $default,
                                $field.'.',
                                $depth+1
                            ));
                    }
                    $dto_array=(string)($meta['dto_array']??'');
                    if($dto_array!==''&&is_array($default))
                        self::mergeErrors($errors,$this->validateDtoArrayInstances(
                            $dto_array,
                            $field,
                            $default,
                            $depth
                        ));
                } elseif(!empty($meta['allows_null'])) {
                    $values[]=null;
                } else {
                    $errors[$field][]=self::requiredMessage($field);
                    $missing_fields[]=$name;
                }
                continue;
            }
            $dto_array=(string)($meta['dto_array']??'');
            // 显式 null 交给 castValue, 由类型是否允许 null 决定
            $result=($dto_array===''||$raw===null)
                ?$this->castValue($types,$field,$raw,$depth)
                :$this->castDtoArray($dto_array,$field,$raw,$depth);
            if($result['ok'])
                $values[]=$result['value'];
            elseif(isset($result['errors']))
                self::mergeErrors($errors,$result['errors']);
            else
                $errors[$field][]=$result['error'];
        }
        $this->collectRuleData($class,$input,$sentinel,$data);
        $this->validate($class,$data,$errors,$missing_fields,$prefix,$scene);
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
     * @param string $name 字段名(含嵌套前缀)
     * @param mixed $value 请求值
     * @param int $depth 当前嵌套深度
     * @return array{ok:bool,value?:mixed,error?:string,errors?:array<string,list<string>>}
     */
    private function castValue(array $types,string $name,mixed $value,int $depth): array {
        if($types===array()||in_array('',$types,true)||in_array('mixed',$types,true))
            return array('ok'=>true,'value'=>$value);
        // 显式 null 且类型允许 null: 直接接受, 不进入嵌套与枚举转换
        if($value===null&&in_array('NULL',$types,true))
            return array('ok'=>true,'value'=>null);
        // 请求 DTO 类型优先递归装配
        foreach($types as $type) {
            if($type===''||$type==='NULL'||$type==='mixed'||$type==='object')
                continue;
            if(!class_exists($type)||!is_subclass_of($type,RequestDtoInterface::class))
                continue;
            if($value instanceof $type) {
                if($depth+1>$this->max_depth)
                    return array('ok'=>false,'error'=>'字段 "'.$name.'" 嵌套层级超过上限');
                $nested_errors=$this->validateObject($value::class,$value,$name.'.',$depth+1);
                if($nested_errors!==array())
                    return array('ok'=>false,'errors'=>$nested_errors);
                return array('ok'=>true,'value'=>$value);
            }
            if(!is_array($value)||($value!==array()&&array_is_list($value)))
                return array('ok'=>false,'error'=>self::typeMessage($name,$value,array($type)));
            if($depth+1>$this->max_depth)
                return array('ok'=>false,'error'=>'字段 "'.$name.'" 嵌套层级超过上限');
            try {
                return array('ok'=>true,'value'=>$this->hydrate(
                    $type,
                    new ArrayInput($value),
                    $name.'.',
                    $depth+1
                ));
            } catch(ValidationException $e) {
                return array('ok'=>false,'errors'=>$e->errors());
            }
        }
        $enum_types=array();
        foreach($types as $type) {
            if($type===''||$type==='NULL'||$type==='mixed'||$type==='object')
                continue;
            if(enum_exists($type))
                $enum_types[]=$type;
        }
        // BackedEnum 按声明顺序逐个尝试, 全部失败时回落到联合类型中的其余成员
        if($enum_types!==array()) {
            $first_error=null;
            foreach($enum_types as $enum_type) {
                $result=$this->castEnum($enum_type,$value,$name);
                if($result['ok'])
                    return $result;
                if($first_error===null)
                    $first_error=$result;
            }
            $others=array_values(array_filter($types,static function(string $type) use($enum_types): bool {
                return !in_array($type,$enum_types,true);
            }));
            if($others!==array()&&$this->arguments->isValidType($value,$others))
                return array('ok'=>true,'value'=>$this->arguments->castParam($value,$others));
            if(count($enum_types)===1&&$first_error!==null)
                return $first_error;
            return array('ok'=>false,'error'=>self::enumMessage($enum_types,$name,$value));
        }
        if(!$this->arguments->isValidType($value,$types))
            return array('ok'=>false,'error'=>self::typeMessage($name,$value,$types));
        return array('ok'=>true,'value'=>$this->arguments->castParam($value,$types));
    }

    /**
     * 转换请求 DTO 数组
     *
     * @access private
     * @param class-string $element_class 元素 DTO 类名
     * @param string $field 字段名(含嵌套前缀)
     * @param mixed $value 请求值
     * @param int $depth 当前嵌套深度
     * @return array{ok:bool,value?:list<object>,error?:string,errors?:array<string,list<string>>}
     */
    private function castDtoArray(string $element_class,string $field,mixed $value,int $depth): array {
        if(!is_array($value))
            return array('ok'=>false,'error'=>self::typeMessage($field,$value,array('array')));
        if(!array_is_list($value))
            return array('ok'=>false,'error'=>'字段 "'.$field.'" 必须是顺序数组');
        $items=array();
        $errors=array();
        foreach($value as $index=>$item) {
            $item_field=$field.'.'.$index;
            if($item instanceof $element_class) {
                if($depth+1>$this->max_depth) {
                    $errors[$item_field][]='字段 "'.$item_field.'" 嵌套层级超过上限';
                    continue;
                }
                $nested_errors=$this->validateObject($item::class,$item,$item_field.'.',$depth+1);
                if($nested_errors!==array()) {
                    self::mergeErrors($errors,$nested_errors);
                    continue;
                }
                $items[]=$item;
                continue;
            }
            if(!is_array($item)) {
                $errors[$item_field][]=self::typeMessage($item_field,$item,array($element_class));
                continue;
            }
            if($item!==array()&&array_is_list($item)) {
                $errors[$item_field][]='字段 "'.$item_field.'" 必须是对象数组';
                continue;
            }
            if($depth+1>$this->max_depth) {
                $errors[$item_field][]='字段 "'.$item_field.'" 嵌套层级超过上限';
                continue;
            }
            try {
                $items[]=$this->hydrate($element_class,new ArrayInput($item),$item_field.'.',$depth+1);
            } catch(ValidationException $e) {
                self::mergeErrors($errors,$e->errors());
            }
        }
        if($errors!==array())
            return array('ok'=>false,'errors'=>$errors);
        return array('ok'=>true,'value'=>$items);
    }

    /**
     * 校验默认 DTO 数组中的实例
     *
     * @access private
     * @param class-string $element_class 元素类名
     * @param string $field 字段名
     * @param array<mixed> $items 默认值
     * @param int $depth 当前嵌套深度
     * @return array<string,list<string>> 字段错误
     * @throws Exception 默认值包含非元素类实例
     */
    private function validateDtoArrayInstances(string $element_class,string $field,array $items,int $depth): array {
        $errors=array();
        foreach($items as $index=>$item) {
            if(!($item instanceof $element_class))
                throw new Exception(
                    'Request DTO default array field "'.$field.'" must contain "'.$element_class.'" instances.'
                );
            $item_field=$field.'.'.$index;
            if($depth+1>$this->max_depth) {
                $errors[$item_field][]='字段 "'.$item_field.'" 嵌套层级超过上限';
                continue;
            }
            self::mergeErrors($errors,$this->validateObject(
                $item::class,
                $item,
                $item_field.'.',
                $depth+1
            ));
        }
        return $errors;
    }

    /**
     * 判断参数类型是否为上传文件类型
     *
     * @access private
     * @param array<string> $types 已解析的类型列表
     * @return string|null `form` / `files` / null
     */
    private function uploadKind(array $types): ?string {
        foreach($types as $type) {
            if($type===''||$type==='NULL'||$type==='mixed'||$type==='object')
                continue;
            if(class_exists($type)&&is_a($type,AbstractUploadFilesForm::class,true))
                return 'form';
            if(class_exists($type)&&is_a($type,AbstractUploadFiles::class,true))
                return 'files';
        }
        return null;
    }

    /**
     * 统计上传文件数量
     *
     * - 表单类型按全部字段的文件总数统计
     *
     * @access private
     * @param AbstractUploadFiles|AbstractUploadFilesForm $value 上传对象
     * @return int
     */
    private function uploadCount(AbstractUploadFiles|AbstractUploadFilesForm $value): int {
        if($value instanceof AbstractUploadFilesForm) {
            $count=0;
            foreach($value->getFiles() as $files)
                $count+=$files->count();
            return $count;
        }
        return $value->count();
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
        $original=$value;
        $backing=(string)(new \ReflectionEnum($enum_class))->getBackingType();
        if($backing==='int') {
            if(is_string($value)) {
                $int=$this->arguments->intFromString($value);
                if($int===null)
                    return array('ok'=>false,'error'=>self::enumMessage(array($enum_class),$name,$original));
                $value=$int;
            } elseif(!is_int($value))
                return array('ok'=>false,'error'=>self::enumMessage(array($enum_class),$name,$original));
        } else {
            if(is_int($value))
                $value=(string)$value;
            elseif(!is_string($value))
                return array('ok'=>false,'error'=>self::enumMessage(array($enum_class),$name,$original));
        }
        $case=$enum_class::tryFrom($value);
        if($case===null)
            return array('ok'=>false,'error'=>self::enumMessage(array($enum_class),$name,$original));
        return array('ok'=>true,'value'=>$case);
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
        if(!TypeExpression::hasRelative($types))
            return $types;
        return TypeExpression::resolveRelative($types,$this->reflections->getClass($declaring));
    }

    /**
     * 补充规则字段的校验数据
     *
     * - 规则可以包含不进入构造函数的字段(如确认密码), 按同一数据源读取
     *
     * @access private
     * @param string $class DTO 类名
     * @param Input $input 数据源
     * @param object $sentinel 缺省标记
     * @param array<string,mixed> $data 校验数据(追加)
     * @return void
     */
    private function collectRuleData(string $class,Input $input,object $sentinel,array &$data): void {
        if(!is_subclass_of($class,RequestDtoValidationInterface::class))
            return;
        foreach(array_keys($class::rules()) as $field) {
            $field=(string)$field;
            if(array_key_exists($field,$data))
                continue;
            $raw=$input->value($field,$sentinel);
            $data[$field]=$raw===$sentinel?null:self::validationValue($raw);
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
     * @param string $prefix 字段错误前缀
     * @param string|null $scene 校验场景
     * @return void
     * @throws Exception 场景不受支持或字段缺少规则
     */
    private function validate(
        string $class,
        array $data,
        array &$errors,
        array $skip_rules=array(),
        string $prefix='',
        ?string $scene=null
    ): void {
        if($scene!==null) {
            if(!is_subclass_of($class,RequestDtoSceneValidationInterface::class))
                throw new Exception('Request DTO "'.$class.'" does not support validation scenes.');
            $scenes=$class::scenes();
            if(!array_key_exists($scene,$scenes))
                throw new Exception('Unknown validation scene "'.$scene.'" for request DTO "'.$class.'".');
        }
        if(!is_subclass_of($class,RequestDtoValidationInterface::class))
            return;
        $rules=$class::rules();
        if($scene!==null) {
            if(!is_array($scenes[$scene]))
                throw new Exception('Scene "'.$scene.'" for request DTO "'.$class.'" must be a list of fields.');
            $scene_rules=array();
            foreach($scenes[$scene] as $field) {
                $field=(string)$field;
                if(!array_key_exists($field,$rules))
                    throw new Exception('Scene "'.$scene.'" field "'.$field.'" has no validation rule.');
                $scene_rules[$field]=$rules[$field];
            }
            $rules=$scene_rules;
        }
        if($skip_rules!==array())
            $rules=array_diff_key($rules,array_flip($skip_rules));
        $validator=new FormValidator($data,$rules,$class::messages());
        $validator->validate();
        foreach($validator->getErrors(true) as $field=>$messages) {
            $field=$prefix.(string)$field;
            if(!isset($errors[$field]))
                $errors[$field]=array();
            foreach((array)$messages as $message)
                $errors[$field][]=(string)$message;
        }
    }

    /**
     * 校验已构造的 DTO 实例
     *
     * - 默认对象与调用方直接传入的对象没有经过装配, 从属性读取字段后执行规则
     * - 构造函数参数没有对应属性时抛异常, 不静默跳过
     * - 继承构造函数时属性沿构造函数声明类解析, 覆盖父类私有提升属性
     *
     * @access private
     * @param class-string $class DTO 类名
     * @param object $object 实例
     * @param string $prefix 字段错误前缀
     * @param int $depth 当前嵌套深度
     * @return array<string,list<string>> 字段错误
     * @throws Exception 实例字段不可读取
     */
    private function validateObject(string $class,object $object,string $prefix,int $depth): array {
        $errors=array();
        $reflection=$this->reflections->getClass($class);
        $constructor=$reflection->getConstructor();
        // 继承构造函数对应的属性在声明类上; 子类反射看不到父类私有属性
        $declaring=$constructor===null?$reflection:$constructor->getDeclaringClass();
        $params=$this->metadata->constructorParams($class);
        $needs_validation=is_subclass_of($class,RequestDtoValidationInterface::class);
        $data=array();
        foreach($params as $meta) {
            $name=(string)$meta['name'];
            $property=self::resolveProperty($declaring,$reflection,$name);
            if($property===null) {
                $is_nested=false;
                foreach((array)($meta['types']??array()) as $type) {
                    if(is_string($type)&&class_exists($type)
                        &&is_subclass_of($type,RequestDtoInterface::class)) {
                        $is_nested=true;
                        break;
                    }
                }
                if($needs_validation||$is_nested)
                    throw new Exception(
                        'Request DTO "'.$class.'" instance cannot be validated: constructor parameter "'.$name.'" has no property.'
                    );
                $data[$name]=null;
                continue;
            }
            $value=$property->isInitialized($object)?$property->getValue($object):null;
            $data[$name]=$value instanceof AbstractUploadFiles
                ||$value instanceof AbstractUploadFilesForm
                ?$this->uploadCount($value)
                :self::validationValue($value);
            if(is_array($value)) {
                foreach($value as $index=>$item) {
                    if(!($item instanceof RequestDtoInterface))
                        continue;
                    $field=$prefix.$name.'.'.$index;
                    if($depth+1>$this->max_depth) {
                        $errors[$field][]='字段 "'.$field.'" 嵌套层级超过上限';
                        continue;
                    }
                    self::mergeErrors($errors,$this->validateObject(
                        $item::class,
                        $item,
                        $field.'.',
                        $depth+1
                    ));
                }
                continue;
            }
            if(!($value instanceof RequestDtoInterface))
                continue;
            $field=$prefix.$name;
            if($depth+1>$this->max_depth) {
                $errors[$field][]='字段 "'.$field.'" 嵌套层级超过上限';
                continue;
            }
            self::mergeErrors($errors,$this->validateObject(
                $value::class,
                $value,
                $field.'.',
                $depth+1
            ));
        }
        if($needs_validation) {
            foreach(array_keys($class::rules()) as $field) {
                $field=(string)$field;
                if(array_key_exists($field,$data))
                    continue;
                $property=self::resolveProperty($declaring,$reflection,$field);
                if($property===null) {
                    $data[$field]=null;
                    continue;
                }
                $data[$field]=$property->isInitialized($object)
                    ?self::validationValue($property->getValue($object))
                    :null;
            }
            $this->validate($class,$data,$errors,array(),$prefix);
        }
        return $errors;
    }

    /**
     * 解析构造函数参数对应的属性
     *
     * - 优先取实际 DTO 类到构造函数声明类之前声明的属性, 子类同名公开属性不被父类私有属性遮蔽
     * - 子类未声明时沿构造函数声明类及其祖先查找, 覆盖继承构造函数的私有提升属性
     *
     * @access private
     * @param ReflectionClass<object> $declaring 构造函数声明类
     * @param ReflectionClass<object> $runtime 实际 DTO 类
     * @param string $name 属性名
     * @return ReflectionProperty|null
     */
    private static function resolveProperty(ReflectionClass $declaring,ReflectionClass $runtime,string $name): ?ReflectionProperty {
        for($class=$runtime;$class!==false&&$class->getName()!==$declaring->getName();$class=$class->getParentClass()) {
            $property=self::declaredProperty($class,$name);
            if($property!==null)
                return $property;
        }
        for($class=$declaring;$class!==false;$class=$class->getParentClass()) {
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
     * 合并字段错误
     *
     * @access private
     * @param array<string,list<string>> $errors 目标错误
     * @param array<string,list<string>> $incoming 新错误
     * @return void
     */
    private static function mergeErrors(array &$errors,array $incoming): void {
        foreach($incoming as $field=>$messages) {
            $field=(string)$field;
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
     * @param array<class-string<BackedEnum>> $enum_classes 枚举类名列表
     * @param string $name 字段名
     * @param mixed $value 请求值
     * @return string
     */
    private static function enumMessage(array $enum_classes,string $name,mixed $value): string {
        $expected=array();
        foreach($enum_classes as $enum_class) {
            $allowed=implode(', ',array_map(static function(BackedEnum $case): string {
                return (string)$case->value;
            },$enum_class::cases()));
            $expected[]=$enum_class.' ('.$allowed.')';
        }
        return '字段 "'.$name.'" 的值无效, '.self::valueText($value).' 不能转换为 '.implode(' 或 ',$expected);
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
