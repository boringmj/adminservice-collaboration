<?php

namespace Tests;

use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\TestCase;
use stdClass;

use AdminService\ContainerMetadata;
use AdminService\ReflectionCache;
use app\demo\dto\UserBindingRequestDto;
use app\demo\dto\UserBindingResponseDto;
use app\demo\model\User as DemoUser;
use base\Attribute\MapFrom;
use base\Attribute\MapTo;
use Tests\Fixtures\ChildModelBindingDto;
use Tests\Fixtures\ChildModelBindingPropertyDto;
use Tests\Fixtures\ChildOverrideModelBindingDto;
use Tests\Fixtures\DtoBindingModel;
use Tests\Fixtures\InheritedMapFromChildResponseDto;
use Tests\Fixtures\InheritedMapToChildDto;
use Tests\Fixtures\InvalidMapToDto;
use Tests\Fixtures\ModelBindingAbstractModelDto;
use Tests\Fixtures\ModelBindingCustomDto;
use Tests\Fixtures\ModelBindingDto;
use Tests\Fixtures\ModelBindingDuplicateMapFromResponseDto;
use Tests\Fixtures\ModelBindingDuplicateMapToDto;
use Tests\Fixtures\ModelBindingFilteredDto;
use Tests\Fixtures\ModelBindingFloatResponseDto;
use Tests\Fixtures\ModelBindingIntFloatResponseDto;
use Tests\Fixtures\ModelBindingInvalidModelDto;
use Tests\Fixtures\ModelBindingMappedDto;
use Tests\Fixtures\ModelBindingMappedResponseDto;
use Tests\Fixtures\ModelBindingMapToResponseDto;
use Tests\Fixtures\ModelBindingMissingPropertyDto;
use Tests\Fixtures\ModelBindingNonModelMapToDto;
use Tests\Fixtures\ModelBindingParentTypeResponseDto;
use Tests\Fixtures\ModelBindingPreferenceResponseDto;
use Tests\Fixtures\ModelBindingRequiredConstructorDto;
use Tests\Fixtures\ModelBindingRequiredMixedResponseDto;
use Tests\Fixtures\ModelBindingResponseDto;
use Tests\Fixtures\ModelBindingStaticPropertyDto;
use Tests\Fixtures\ModelBindingUnionResponseDto;
use Tests\Fixtures\ModelBindingUninitializedDto;
use Tests\Fixtures\ModelBindingUnsupportedObjectDto;
use Tests\Fixtures\ModelBindingUppercaseParentResponseDto;
use Tests\Fixtures\ModelBindingVariadicRequestDto;
use Tests\Fixtures\ModelBindingVariadicResponseDto;
use Tests\Fixtures\NestedUserDto;
use Tests\Fixtures\OrderStatus;
use Tests\Fixtures\User;

/**
 * DTO 与模型可选绑定测试
 */
class DtoModelBindingTest extends TestCase {

    /**
     * 测试: 请求 DTO 转为新模型并转换枚举与数组
     *
     * @access public
     * @return void
     */
    public function testRequestDtoToModelMapsFieldsAndConvertsValues(): void {
        $dto=new ModelBindingDto(
            'alice',
            20,
            OrderStatus::Open,
            array(OrderStatus::Closed,'raw'),
            'secret-token',
            'extra'
        );
        $model=$dto->toModel();
        $this->assertInstanceOf(DtoBindingModel::class,$model);
        $this->assertSame(array(
            'name'=>'alice',
            'age'=>20,
            'status'=>'open',
            'flags'=>array('closed','raw'),
            'token'=>'secret-token',
            'ignored'=>'extra'
        ),$model->getAttributes());
        $this->assertFalse($model->exists());
    }

    /**
     * 测试: 默认值映射且 MapFrom 不影响模型属性名
     *
     * @access public
     * @return void
     */
    public function testRequestDtoToModelUsesDefaultsAndFieldNames(): void {
        $model=(new ModelBindingDto())->toModel();
        $this->assertSame(array(
            'name'=>'',
            'age'=>0,
            'status'=>null,
            'flags'=>array(),
            'token'=>'token',
            'ignored'=>'ignored'
        ),$model->getAttributes());
    }

    /**
     * 测试: 填充已有模型并返回原实例
     *
     * @access public
     * @return void
     */
    public function testRequestDtoFillModelFillsExistingInstance(): void {
        $model=new DtoBindingModel(array('existing'=>'keep'));
        $result=(new ModelBindingDto('bob',30))->fillModel($model);
        $this->assertSame($model,$result);
        $this->assertSame('keep',$model->getAttribute('existing'));
        $this->assertSame('bob',$model->getAttribute('name'));
        $this->assertFalse($model->exists());
    }

    /**
     * 测试: 模型填充受 fillable 白名单约束
     *
     * @access public
     * @return void
     */
    public function testRequestDtoModelFillRespectsFillable(): void {
        $model=(new ModelBindingFilteredDto('carol',25,'secret'))->toModel();
        $this->assertInstanceOf(User::class,$model);
        $this->assertSame(array('name'=>'carol','age'=>25),$model->getAttributes());
    }

    /**
     * 测试: 重写 toModelData 可自定义字段映射
     *
     * @access public
     * @return void
     */
    public function testRequestDtoCustomToModelDataOverridesDefaultMapping(): void {
        $dto=new ModelBindingCustomDto('dave',new NestedUserDto('nested',1));
        $model=$dto->toModel();
        $this->assertSame(array('name'=>'dave'),$model->getAttributes());
    }

    /**
     * 测试: 构造参数缺少同名属性时抛异常
     *
     * @access public
     * @return void
     */
    public function testRequestDtoMissingMatchingPropertyThrows(): void {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('has no matching property');
        (new ModelBindingMissingPropertyDto())->toModel();
    }

    /**
     * 测试: 构造参数对应的属性未初始化时抛异常
     *
     * @access public
     * @return void
     */
    public function testRequestDtoUninitializedPropertyThrows(): void {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('is not initialized');
        (new ModelBindingUninitializedDto())->toModel();
    }

    /**
     * 测试: 绑定目标不是模型子类时抛异常
     *
     * @access public
     * @return void
     */
    public function testRequestDtoInvalidModelClassThrows(): void {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('must be a subclass of');
        (new ModelBindingInvalidModelDto())->toModel();
    }

    /**
     * 测试: 绑定目标为抽象模型时抛异常
     *
     * @access public
     * @return void
     */
    public function testRequestDtoAbstractModelClassThrows(): void {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('must be instantiable');
        (new ModelBindingAbstractModelDto())->toModel();
    }

    /**
     * 测试: 默认映射遇到不支持的对象时抛异常
     *
     * @access public
     * @return void
     */
    public function testRequestDtoUnsupportedObjectValueThrows(): void {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('field "value"');
        (new ModelBindingUnsupportedObjectDto(new stdClass()))->toModel();
    }

    /**
     * 测试: MapTo 映射请求 DTO 字段到模型属性
     *
     * @access public
     * @return void
     */
    public function testRequestDtoMapToMapsModelFields(): void {
        $model=(new ModelBindingMappedDto('alice',20,1))->toModel();
        $this->assertSame(array('name'=>'alice','age'=>20,'status'=>1),$model->getAttributes());
    }

    /**
     * 测试: MapTo 重复映射同一模型属性时抛异常
     *
     * @access public
     * @return void
     */
    public function testRequestDtoDuplicateMapToModelAttributeThrows(): void {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('map duplicate model attribute "name"');
        (new ModelBindingDuplicateMapToDto('a','b'))->toModel();
    }

    /**
     * 测试: MapTo 拒绝空字段名与首尾空白
     *
     * @access public
     * @return void
     */
    public function testMapToRejectsInvalidFieldName(): void {
        foreach(array('',' name ',"\f","\fname","\0","\0name") as $field) {
            try {
                new MapTo($field);
                $this->fail('MapTo accepted invalid field "'.$field.'".');
            } catch(InvalidArgumentException $e) {
                $this->assertNotSame('',$e->getMessage());
            }
        }
    }

    /**
     * 测试: MapFrom 拒绝空键名与首尾空白(含换页符与 NUL)
     *
     * @access public
     * @return void
     */
    public function testMapFromRejectsInvalidKey(): void {
        foreach(array('',' user_name ',"\f","\fuser_name","\0","\0user_name") as $key) {
            try {
                new MapFrom($key);
                $this->fail('MapFrom accepted invalid key "'.$key.'".');
            } catch(InvalidArgumentException $e) {
                $this->assertNotSame('',$e->getMessage());
            }
        }
    }

    /**
     * 测试: MapTo 在元数据构建期校验位置与字段名
     *
     * @access public
     * @return void
     */
    public function testMapToMetadataValidation(): void {
        $metadata=new ContainerMetadata(new ReflectionCache());
        try {
            $metadata->constructorParams(ModelBindingNonModelMapToDto::class);
            $this->fail('MapTo on non-model DTO was accepted.');
        } catch(InvalidArgumentException $e) {
            $this->assertStringContainsString('MapTo is only supported on request model DTO',$e->getMessage());
        }
        try {
            $metadata->constructorParams(InvalidMapToDto::class);
            $this->fail('Empty MapTo field was accepted.');
        } catch(InvalidArgumentException $e) {
            $this->assertStringContainsString('MapTo field must not be empty',$e->getMessage());
        }
    }

    /**
     * 测试: 响应 DTO 的 MapFrom 可通过元数据构建与预热
     *
     * @access public
     * @return void
     */
    public function testResponseDtoMapFromMetadataBuildAndWarm(): void {
        load_test_config();
        $metadata=new ContainerMetadata(new ReflectionCache());
        $params=$metadata->constructorParams(ModelBindingMappedResponseDto::class);
        $this->assertSame('name',$params[0]['map']);
        $this->assertSame('status',$params[1]['map']);
        $result=$metadata->warm(array(
            ModelBindingMappedResponseDto::class,
            ModelBindingMappedDto::class
        ));
        $this->assertSame(array(),$result['failed']);
    }

    /**
     * 测试: 继承构造函数上的 MapTo 按具体 DTO 类校验
     *
     * @access public
     * @return void
     */
    public function testInheritedConstructorMapToValidatedByConcreteDtoClass(): void {
        $metadata=new ContainerMetadata(new ReflectionCache());
        $params=$metadata->constructorParams(InheritedMapToChildDto::class);
        $this->assertSame('name',$params[0]['map_to']);
        $model=(new InheritedMapToChildDto('alice'))->toModel();
        $this->assertSame(array('name'=>'alice'),$model->getAttributes());
    }

    /**
     * 测试: 预热报告响应与模型 DTO 的不受支持声明
     *
     * @access public
     * @return void
     */
    public function testWarmRejectsUnsupportedDtoModelBindings(): void {
        load_test_config();
        $metadata=new ContainerMetadata(new ReflectionCache());
        $classes=array(
            ModelBindingDuplicateMapFromResponseDto::class,
            ModelBindingVariadicResponseDto::class,
            ModelBindingDuplicateMapToDto::class
        );
        $result=$metadata->warm($classes);
        $this->assertSame(array(),$result['skipped']);
        $this->assertSame($classes,$result['failed']);
    }

    /**
     * 测试: 预热继承构造函数的模型 DTO 不误报失败
     *
     * @access public
     * @return void
     */
    public function testWarmInheritedConstructorModelDtos(): void {
        load_test_config();
        $metadata=new ContainerMetadata(new ReflectionCache());
        $result=$metadata->warm(array(
            InheritedMapToChildDto::class,
            InheritedMapFromChildResponseDto::class
        ));
        $this->assertSame(array(),$result['failed']);
    }

    /**
     * 测试: 请求 DTO 自引用数组触发深度保护
     *
     * @access public
     * @return void
     */
    public function testRequestDtoSelfReferentialArrayThrowsDepthError(): void {
        $array=array();
        $array['self']=&$array;
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('nested array depth exceeds');
        (new ModelBindingDto('alice',1,null,$array))->toModel();
    }

    /**
     * 测试: 继承构造函数的父类私有属性可读取
     *
     * @access public
     * @return void
     */
    public function testRequestDtoInheritedParentPrivatePropertyIsMapped(): void {
        $model=(new ChildModelBindingDto('child',3))->toModel();
        $this->assertSame(array('name'=>'child','age'=>3),$model->getAttributes());
    }

    /**
     * 测试: 子类重声明构造函数时父类私有属性仍可读取
     *
     * @access public
     * @return void
     */
    public function testRequestDtoParentPrivatePropertyFoundThroughAncestors(): void {
        $model=(new ChildOverrideModelBindingDto('override'))->toModel();
        $this->assertSame(array('name'=>'override'),$model->getAttributes());
    }

    /**
     * 测试: 构造函数声明类未声明的属性可在子类找到
     *
     * @access public
     * @return void
     */
    public function testRequestDtoChildPropertyFoundWhenDeclaringClassHasNone(): void {
        $model=(new ChildModelBindingPropertyDto('kid'))->toModel();
        $this->assertSame(array('name'=>'kid'),$model->getAttributes());
    }

    /**
     * 测试: 同名静态属性不参与映射
     *
     * @access public
     * @return void
     */
    public function testRequestDtoStaticPropertyRejected(): void {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('must not be static');
        (new ModelBindingStaticPropertyDto())->toModel();
    }

    /**
     * 测试: 模型构造函数要求参数时抛异常
     *
     * @access public
     * @return void
     */
    public function testRequestDtoModelRequiringConstructorArgumentsThrows(): void {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('must not require constructor arguments');
        (new ModelBindingRequiredConstructorDto())->toModel();
    }

    /**
     * 测试: 请求 DTO 可变参数构造函数被拒绝
     *
     * @access public
     * @return void
     */
    public function testRequestDtoVariadicConstructorRejected(): void {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('must not be variadic');
        (new ModelBindingVariadicRequestDto())->toModel();
    }

    /**
     * 测试: 响应 DTO 从模型取值并转换类型
     *
     * @access public
     * @return void
     */
    public function testResponseDtoFromModelConvertsFields(): void {
        $model=new DtoBindingModel(array(
            'id'=>'7',
            'name'=>'alice',
            'status'=>'open',
            'active'=>'1',
            'flags'=>array('a','b'),
            'secret'=>'shown',
            'extra'=>'x'
        ));
        $dto=ModelBindingResponseDto::fromModel($model);
        $this->assertSame(array(
            'id'=>7,
            'name'=>'alice',
            'status'=>'open',
            'active'=>true,
            'flags'=>array('a','b'),
            'secret'=>'shown'
        ),$dto->toArray());
    }

    /**
     * 测试: 响应 DTO 缺键使用参数默认值与可空值
     *
     * @access public
     * @return void
     */
    public function testResponseDtoFromModelUsesDefaultsForMissingKeys(): void {
        $dto=ModelBindingResponseDto::fromModel(new DtoBindingModel(array('id'=>5)));
        $this->assertSame(array(
            'id'=>5,
            'name'=>'',
            'status'=>null,
            'active'=>false,
            'flags'=>array(),
            'secret'=>'hidden'
        ),$dto->toArray());
    }

    /**
     * 测试: 响应 DTO 可直接从数组构造
     *
     * @access public
     * @return void
     */
    public function testResponseDtoFromArrayAcceptsDirectData(): void {
        $dto=ModelBindingResponseDto::fromArray(array(
            'id'=>'9',
            'name'=>'z',
            'status'=>null,
            'active'=>0,
            'flags'=>array(),
            'secret'=>'s'
        ));
        $this->assertSame(array(
            'id'=>9,
            'name'=>'z',
            'status'=>null,
            'active'=>false,
            'flags'=>array(),
            'secret'=>'s'
        ),$dto->toArray());
    }

    /**
     * 测试: 响应 DTO 缺少必填字段时抛异常
     *
     * @access public
     * @return void
     */
    public function testResponseDtoMissingRequiredFieldThrows(): void {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('field "id" is missing');
        ModelBindingResponseDto::fromModel(new DtoBindingModel(array()));
    }

    /**
     * 测试: 响应 DTO 枚举值非法时抛异常
     *
     * @access public
     * @return void
     */
    public function testResponseDtoInvalidEnumValueThrows(): void {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('field "status"');
        ModelBindingResponseDto::fromArray(array('id'=>1,'status'=>'bogus'));
    }

    /**
     * 测试: 响应 DTO 枚举错误消息保留原始值
     *
     * @access public
     * @return void
     */
    public function testResponseDtoEnumErrorKeepsOriginalValue(): void {
        try {
            ModelBindingResponseDto::fromArray(array('id'=>1,'status'=>5));
            $this->fail('Invalid enum value was accepted.');
        } catch(InvalidArgumentException $e) {
            $this->assertStringContainsString('value 5 cannot be converted',$e->getMessage());
        }
    }

    /**
     * 测试: 响应 DTO 整数字段非法时抛异常
     *
     * @access public
     * @return void
     */
    public function testResponseDtoInvalidIntValueThrows(): void {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('field "id" must be int');
        ModelBindingResponseDto::fromArray(array('id'=>'abc'));
    }

    /**
     * 测试: 响应 DTO 非空字段显式为 null 时抛异常
     *
     * @access public
     * @return void
     */
    public function testResponseDtoExplicitNullForNonNullableFieldThrows(): void {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('field "name" must not be null');
        ModelBindingResponseDto::fromArray(array('id'=>1,'name'=>null));
    }

    /**
     * 测试: 联合类型保留已匹配的精确类型
     *
     * @access public
     * @return void
     */
    public function testResponseDtoUnionKeepsExactType(): void {
        $dto=ModelBindingUnionResponseDto::fromArray(array(
            'value'=>'5',
            'status'=>(string)PHP_INT_MIN
        ));
        $this->assertSame(array(
            'value'=>'5',
            'status'=>PHP_INT_MIN
        ),$dto->toArray());
        $dto=ModelBindingUnionResponseDto::fromArray(array('value'=>5));
        $this->assertSame(array('value'=>5,'status'=>null),$dto->toArray());
    }

    /**
     * 测试: 响应 DTO 整数枚举拒绝越界字符串
     *
     * @access public
     * @return void
     */
    public function testResponseDtoIntegerEnumRejectsInvalidValue(): void {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('field "status"');
        ModelBindingUnionResponseDto::fromArray(array(
            'value'=>1,
            'status'=>'999999999999999999999999'
        ));
    }

    /**
     * 测试: 响应 DTO 可变参数构造函数被拒绝
     *
     * @access public
     * @return void
     */
    public function testResponseDtoVariadicConstructorRejected(): void {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('must not be variadic');
        ModelBindingVariadicResponseDto::fromArray(array());
    }

    /**
     * 测试: 响应 DTO 数值字符串按弱类型规则转 int
     *
     * @access public
     * @return void
     */
    public function testResponseDtoNumericStringConvertedToInt(): void {
        $dto=ModelBindingResponseDto::fromArray(array('id'=>'1e3'));
        $this->assertSame(1000,$dto->toArray()['id']);
        $dto=ModelBindingResponseDto::fromArray(array('id'=>'5.9'));
        $this->assertSame(5,$dto->toArray()['id']);
    }

    /**
     * 测试: 响应 DTO 联合类型按标量偏好顺序转换
     *
     * @access public
     * @return void
     */
    public function testResponseDtoUnionUsesScalarPreferenceOrder(): void {
        $dto=ModelBindingPreferenceResponseDto::fromArray(array('number'=>5,'flag'=>true));
        $this->assertSame(array('number'=>5.0,'flag'=>1),$dto->toArray());
        $dto=ModelBindingPreferenceResponseDto::fromArray(array('number'=>'2.5','flag'=>5.5));
        $this->assertSame(array('number'=>'2.5','flag'=>5),$dto->toArray());
    }

    /**
     * 测试: int|float 联合类型按数值空白规则转换
     *
     * @access public
     * @return void
     */
    public function testResponseDtoIntFloatUnionUsesNumericWhitespaceRules(): void {
        $dto=ModelBindingIntFloatResponseDto::fromArray(array('number'=>"\x0C5"));
        $this->assertSame(array('number'=>5),$dto->toArray());
        $dto=ModelBindingIntFloatResponseDto::fromArray(array('number'=>'5.0'));
        $this->assertSame(array('number'=>5.0),$dto->toArray());
    }

    /**
     * 测试: 响应 DTO 大写 PARENT 类型按父类解析
     *
     * @access public
     * @return void
     */
    public function testResponseDtoUppercaseParentTypeResolved(): void {
        $dto=ModelBindingUppercaseParentResponseDto::fromArray(array(
            'parent'=>new ModelBindingParentTypeResponseDto(),
            'id'=>'7'
        ));
        $this->assertSame(array('id'=>'7','parent'=>'parent'),$dto->toArray());
    }

    /**
     * 测试: 响应 DTO 整数字符串拒绝 NUL 字节空白
     *
     * @access public
     * @return void
     */
    public function testResponseDtoIntRejectsNullBytePadding(): void {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('field "id" must be int');
        ModelBindingResponseDto::fromArray(array('id'=>"5\0"));
    }

    /**
     * 测试: 响应 DTO 浮点字段接受溢出为无穷的数值字符串
     *
     * @access public
     * @return void
     */
    public function testResponseDtoFloatStringCanOverflowToInfinity(): void {
        $dto=ModelBindingFloatResponseDto::fromArray(array('amount'=>'1e400'));
        $this->assertSame(INF,$dto->toArray()['amount']);
    }

    /**
     * 测试: MapFrom 映射模型属性到响应 DTO 字段
     *
     * @access public
     * @return void
     */
    public function testResponseDtoMapFromMapsModelAttributes(): void {
        $dto=ModelBindingMappedResponseDto::fromModel(new DtoBindingModel(array(
            'name'=>'alice',
            'status'=>'open'
        )));
        $this->assertSame(array('displayName'=>'alice','state'=>'open'),$dto->toArray());
        $dto=ModelBindingMappedResponseDto::fromArray(array('name'=>'bob','status'=>'closed'));
        $this->assertSame(array('displayName'=>'bob','state'=>'closed'),$dto->toArray());
    }

    /**
     * 测试: 响应 DTO 缺少映射字段时报告源键名
     *
     * @access public
     * @return void
     */
    public function testResponseDtoMissingMappedFieldReportsSourceKey(): void {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('field "displayName" (source key "name") is missing');
        ModelBindingMappedResponseDto::fromArray(array());
    }

    /**
     * 测试: 响应 DTO 拒绝 MapTo 注解
     *
     * @access public
     * @return void
     */
    public function testResponseDtoMapToIsRejected(): void {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('cannot use MapTo');
        ModelBindingMapToResponseDto::fromArray(array('name'=>'x'));
    }

    /**
     * 测试: 响应 DTO 重复映射同一源键时抛异常
     *
     * @access public
     * @return void
     */
    public function testResponseDtoDuplicateSourceKeyThrows(): void {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('map duplicate source key "name"');
        ModelBindingDuplicateMapFromResponseDto::fromArray(array('name'=>'x'));
    }

    /**
     * 测试: 继承构造函数上的 MapFrom 按具体 DTO 类校验
     *
     * @access public
     * @return void
     */
    public function testInheritedConstructorMapFromValidatedByConcreteDtoClass(): void {
        $metadata=new ContainerMetadata(new ReflectionCache());
        $params=$metadata->constructorParams(InheritedMapFromChildResponseDto::class);
        $this->assertSame('name',$params[0]['map']);
        $dto=InheritedMapFromChildResponseDto::fromArray(array('name'=>'alice'));
        $this->assertSame(array('displayName'=>'alice'),$dto->toArray());
    }

    /**
     * 测试: 必填 mixed 参数缺键时按缺失报错
     *
     * @access public
     * @return void
     */
    public function testResponseDtoMissingRequiredMixedFieldThrows(): void {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('field "payload" is missing');
        ModelBindingRequiredMixedResponseDto::fromArray(array());
    }

    /**
     * 测试: 响应 DTO 整数字段拒绝越界负数与正数字符串
     *
     * @access public
     * @return void
     */
    public function testResponseDtoOutOfRangeIntStringsRejected(): void {
        foreach(array(
            '-9223372036854775809',
            '-0009223372036854775809',
            '9223372036854775808'
        ) as $value) {
            try {
                ModelBindingResponseDto::fromArray(array('id'=>$value));
                $this->fail('Out of range int string "'.$value.'" was accepted.');
            } catch(InvalidArgumentException $e) {
                $this->assertStringContainsString('field "id" must be int',$e->getMessage());
            }
        }
    }

    /**
     * 测试: demo 模型绑定 DTO 与示例模型协同
     *
     * @access public
     * @return void
     */
    public function testDemoModelBindingDtos(): void {
        $model=(new UserBindingRequestDto('alice',20,1,'ignored'))->toModel();
        $this->assertInstanceOf(DemoUser::class,$model);
        $this->assertSame(array('name'=>'alice','age'=>20,'status'=>1),$model->getAttributes());
        $response=UserBindingResponseDto::fromModel($model);
        $this->assertSame(array('name'=>'alice','age'=>20,'status'=>1),$response->toArray());
    }

}
