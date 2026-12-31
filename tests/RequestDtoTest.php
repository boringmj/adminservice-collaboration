<?php

namespace Tests;

use PHPUnit\Framework\TestCase;

use AdminService\ArgumentResolver;
use AdminService\Config\Repository;
use AdminService\Container;
use AdminService\ContainerMetadata;
use AdminService\Dto\RequestDtoHydrator;
use AdminService\Error;
use AdminService\Exception;
use AdminService\Http\ValidationException;
use AdminService\HttpRequest;
use AdminService\ReflectionCache;
use base\ConfigInterface;
use base\Request;
use Tests\Fixtures\BaseRefDto;
use Tests\Fixtures\CustomUploadDto;
use Tests\Fixtures\DirectInterfaceParamDto;
use Tests\Fixtures\DtoArrayBadDefaultDto;
use Tests\Fixtures\DtoArrayInterfaceItemDto;
use Tests\Fixtures\DtoArrayInvalidTypeDto;
use Tests\Fixtures\DtoArrayItemDto;
use Tests\Fixtures\DtoArrayMethodParam;
use Tests\Fixtures\DtoArrayUnionDto;
use Tests\Fixtures\DtoController;
use Tests\Fixtures\DuplicateMapDto;
use Tests\Fixtures\EmptyMapFromDto;
use Tests\Fixtures\LogStub;
use Tests\Fixtures\MapFromMethodParam;
use Tests\Fixtures\NestedDepthDto;
use Tests\Fixtures\NestedInterfaceDto;
use Tests\Fixtures\NestedUserRuleDto;
use Tests\Fixtures\OrderStatus;
use Tests\Fixtures\Priority;
use Tests\Fixtures\SceneConstructorParamDto;
use Tests\Fixtures\SceneMethodParam;
use Tests\Fixtures\SceneRequiredMethod;
use Tests\Fixtures\SelfUnionDto;
use Tests\Fixtures\SourceMethodParam;
use Tests\Fixtures\UnionDtoParamDto;
use Tests\Fixtures\UploadSourceDto;
use Tests\Fixtures\UploadUnionDto;
use Tests\Fixtures\VariadicDto;
use ReflectionMethod;

use function file_get_contents;
use function file_put_contents;
use function ini_set;
use function is_file;
use function json_decode;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;

/**
 * 请求 DTO 装配测试
 */
class RequestDtoTest extends TestCase {

    /**
     * 每个用例前复位配置
     *
     * @access protected
     * @return void
     */
    protected function setUp(): void {
        load_test_config();
    }

    /**
     * 测试临时文件
     * @var array<int,string>
     */
    private array $temp_files=array();

    /**
     * 每个用例后清理临时文件
     *
     * @access protected
     * @return void
     */
    protected function tearDown(): void {
        foreach($this->temp_files as $file)
            if(is_file($file))
                unlink($file);
        $this->temp_files=array();
    }

    /**
     * 测试: 从查询串装配并按类型转换
     *
     * @access public
     * @return void
     */
    public function testHydratesFromQueryWithCasting(): void {
        $container=$this->container(array(
            'query'=>array('page'=>'2','size'=>'5','keyword'=>'abc')
        ));
        $result=$this->exec($container,'filter');
        $this->assertSame(2,$result['page']);
        $this->assertSame(5,$result['size']);
        $this->assertSame('abc',$result['keyword']);
        $this->assertNull($result['email']);
    }

    /**
     * 测试: 缺键使用构造函数默认值
     *
     * @access public
     * @return void
     */
    public function testMissingKeysUseDefaults(): void {
        $container=$this->container();
        $result=$this->exec($container,'filter');
        $this->assertSame(1,$result['page']);
        $this->assertSame(10,$result['size']);
        $this->assertSame('',$result['keyword']);
        $this->assertNull($result['email']);
    }

    /**
     * 测试: 属性区(路由占位符)优先于输入区
     *
     * @access public
     * @return void
     */
    public function testAttributeValuesWinOverInput(): void {
        $request=new HttpRequest(array(
            'query'=>array('id'=>'3','keyword'=>'kw'),
            'server'=>array()
        ));
        $request->setAttribute('id','7');
        $container=$this->container();
        $container->instance(Request::class,$request);
        $result=$this->exec($container,'routeId');
        $this->assertSame(7,$result['id']);
        $this->assertSame('kw',$result['keyword']);
    }

    /**
     * 测试: 声明数据区后只读该区
     *
     * @access public
     * @return void
     */
    public function testSourceMaskRestrictsRegions(): void {
        $request=new HttpRequest(array(
            'query'=>array('page'=>'2'),
            'post'=>array('page'=>'9'),
            'server'=>array()
        ));
        $request->setAttribute('page','5');
        $container=$this->container();
        $container->instance(Request::class,$request);
        $this->assertSame(2,$this->exec($container,'restricted')['page']);

        $request=new HttpRequest(array(
            'post'=>array('page'=>'9'),
            'server'=>array()
        ));
        $request->setAttribute('page','5');
        $container=$this->container();
        $container->instance(Request::class,$request);
        $this->assertSame(1,$this->exec($container,'restricted')['page']);
    }

    /**
     * 测试: 类型不符产生字段错误
     *
     * @access public
     * @return void
     */
    public function testInvalidScalarProducesFieldError(): void {
        $container=$this->container(array('query'=>array('page'=>'abc')));
        try {
            $this->exec($container,'filter');
            $this->fail('应当抛出校验异常');
        } catch(ValidationException $e) {
            $this->assertSame(422,$e->statusCode());
            $this->assertArrayHasKey('page',$e->errors());
            $this->assertStringContainsString('类型无效',$e->errors()['page'][0]);
        }
    }

    /**
     * 测试: 无默认值且不可空的字段缺失时报错
     *
     * @access public
     * @return void
     */
    public function testMissingRequiredParameterProducesError(): void {
        $container=$this->container();
        try {
            $this->exec($container,'required');
            $this->fail('应当抛出校验异常');
        } catch(ValidationException $e) {
            $this->assertArrayHasKey('name',$e->errors());
            $this->assertSame('字段 "name" 不能为空',$e->errors()['name'][0]);
            // 已记为缺失的字段不再重复执行 required 规则
            $this->assertCount(1,$e->errors()['name']);
        }
    }

    /**
     * 测试: 复用规则校验并收集全部字段错误
     *
     * @access public
     * @return void
     */
    public function testValidationRulesCollectFieldErrors(): void {
        $container=$this->container(array(
            'query'=>array('username'=>'ab','password'=>'123')
        ));
        try {
            $this->exec($container,'login');
            $this->fail('应当抛出校验异常');
        } catch(ValidationException $e) {
            $this->assertArrayHasKey('username',$e->errors());
            $this->assertArrayHasKey('password',$e->errors());
        }
    }

    /**
     * 测试: 校验通过后正常装配
     *
     * @access public
     * @return void
     */
    public function testValidationPasses(): void {
        $container=$this->container(array(
            'query'=>array('username'=>'alice','password'=>'secret1')
        ));
        $result=$this->exec($container,'login');
        $this->assertSame('alice',$result['username']);
        $this->assertSame('secret1',$result['password']);
    }

    /**
     * 测试: 字符串 backing 枚举按值转换
     *
     * @access public
     * @return void
     */
    public function testStringBackedEnum(): void {
        $container=$this->container(array('query'=>array('status'=>'closed','priority'=>'2')));
        $result=$this->exec($container,'enums');
        $this->assertSame(OrderStatus::Closed->value,$result['status']);
        $this->assertSame(Priority::High->value,$result['priority']);
    }

    /**
     * 测试: 枚举缺键使用默认值
     *
     * @access public
     * @return void
     */
    public function testEnumDefaults(): void {
        $container=$this->container();
        $result=$this->exec($container,'enums');
        $this->assertSame(OrderStatus::Open->value,$result['status']);
        $this->assertSame(Priority::Low->value,$result['priority']);
    }

    /**
     * 测试: 非法枚举值产生字段错误
     *
     * @access public
     * @return void
     */
    public function testInvalidEnumValueProducesError(): void {
        $container=$this->container(array('query'=>array('status'=>'nope')));
        try {
            $this->exec($container,'enums');
            $this->fail('应当抛出校验异常');
        } catch(ValidationException $e) {
            $this->assertArrayHasKey('status',$e->errors());
            $this->assertStringContainsString('open, closed',$e->errors()['status'][0]);
        }

        $container=$this->container(array('query'=>array('priority'=>'2.5')));
        try {
            $this->exec($container,'enums');
            $this->fail('应当抛出校验异常');
        } catch(ValidationException $e) {
            $this->assertArrayHasKey('priority',$e->errors());
            $this->assertStringContainsString('2.5',$e->errors()['priority'][0]);
        }
    }

    /**
     * 测试: 无 backing 枚举在装配期被拒绝
     *
     * @access public
     * @return void
     */
    public function testUnitEnumIsRejected(): void {
        $container=$this->container(array('query'=>array('status'=>'A')));
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('concrete BackedEnum');
        $this->exec($container,'unitEnum');
    }

    /**
     * 测试: 可空枚举接受显式 null
     *
     * @access public
     * @return void
     */
    public function testNullableEnumAcceptsExplicitNull(): void {
        $container=$this->container(array('query'=>array('status'=>null)));
        $result=$this->exec($container,'nullableEnum');
        $this->assertNull($result['status']);
    }

    /**
     * 测试: 枚举联合类型在枚举转换失败时回落到标量
     *
     * @access public
     * @return void
     */
    public function testEnumUnionFallsBackToScalar(): void {
        $container=$this->container(array('query'=>array('status'=>'5')));
        $this->assertSame(5,$this->exec($container,'unionEnum')['status']);

        $container=$this->container(array('query'=>array('status'=>'open')));
        $this->assertSame('open',$this->exec($container,'unionEnum')['status']);
    }

    /**
     * 测试: 继承构造函数的 self 参数按声明类解析
     *
     * @access public
     * @return void
     */
    public function testInheritedConstructorSelfUsesDeclaringClass(): void {
        $base=new BaseRefDto();
        $container=$this->container(array('query'=>array('ref'=>$base)));
        $result=$this->exec($container,'inheritedRef');
        $this->assertSame($base,$result['ref']);
    }

    /**
     * 测试: 枚举接口类型在装配期被拒绝
     *
     * @access public
     * @return void
     */
    public function testBackedEnumInterfaceIsRejected(): void {
        $container=$this->container(array('query'=>array('status'=>'open')));
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('concrete BackedEnum');
        $this->exec($container,'backedEnumInterface');
    }

    /**
     * 测试: 请求 DTO 接口形参在装配期被拒绝
     *
     * @access public
     * @return void
     */
    public function testInterfaceDtoIsRejected(): void {
        $container=$this->container(array('query'=>array('page'=>'5')));
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('must be a concrete class');
        $this->exec($container,'interfaceDto');
    }

    /**
     * 测试: 规则字段可以不出现在构造函数中
     *
     * @access public
     * @return void
     */
    public function testRuleFieldsWithoutConstructorParameter(): void {
        $container=$this->container(array(
            'query'=>array('password'=>'abc','password_confirmation'=>'abc')
        ));
        $this->assertSame('abc',$this->exec($container,'confirmPassword')['password']);

        $container=$this->container(array(
            'query'=>array('password'=>'abc','password_confirmation'=>'xyz')
        ));
        try {
            $this->exec($container,'confirmPassword');
            $this->fail('应当抛出校验异常');
        } catch(ValidationException $e) {
            $this->assertArrayHasKey('password_confirmation',$e->errors());
        }
    }

    /**
     * 测试: 缺键时默认值参与校验
     *
     * @access public
     * @return void
     */
    public function testDefaultValueParticipatesInValidation(): void {
        $container=$this->container();
        try {
            $this->exec($container,'defaultRule');
            $this->fail('应当抛出校验异常');
        } catch(ValidationException $e) {
            $this->assertArrayHasKey('page',$e->errors());
        }
    }

    /**
     * 测试: 无构造参数的 DTO 同样执行规则校验
     *
     * @access public
     * @return void
     */
    public function testRulesOnlyDtoIsValidated(): void {
        $container=$this->container();
        try {
            $this->exec($container,'rulesOnly');
            $this->fail('应当抛出校验异常');
        } catch(ValidationException $e) {
            $this->assertArrayHasKey('token',$e->errors());
        }

        $container=$this->container(array('query'=>array('token'=>'abc')));
        $this->assertTrue($this->exec($container,'rulesOnly')['ok']);
    }

    /**
     * 测试: 枚举默认值按 backing 值参与校验
     *
     * @access public
     * @return void
     */
    public function testEnumDefaultUsesBackingValueInValidation(): void {
        $container=$this->container();
        $this->assertSame('open',$this->exec($container,'enumRule')['status']);

        $container=$this->container(array('query'=>array('status'=>'closed')));
        $this->assertSame('closed',$this->exec($container,'enumRule')['status']);
    }

    /**
     * 测试: 字段级数据区覆盖类级数据区
     *
     * @access public
     * @return void
     */
    public function testFieldSourceOverridesClassMask(): void {
        $request=new HttpRequest(array(
            'query'=>array('fromGet'=>'Q','fromPost'=>'Q2'),
            'post'=>array('fromGet'=>'P0','fromPost'=>'P'),
            'server'=>array()
        ));
        $request->setAttribute('fromGet','A');
        $container=$this->container();
        $container->instance(Request::class,$request);
        $result=$this->exec($container,'fieldSource');
        $this->assertSame('Q',$result['fromGet']);
        $this->assertSame('P',$result['fromPost']);
    }

    /**
     * 测试: 字段级 ALL_PARAM 覆盖类级限制
     *
     * @access public
     * @return void
     */
    public function testFieldSourceAllParamOverridesClassMask(): void {
        $request=new HttpRequest(array(
            'query'=>array('queryOnly'=>'Q','anywhere'=>'Q2'),
            'server'=>array()
        ));
        $request->setAttribute('anywhere','A');
        $container=$this->container();
        $container->instance(Request::class,$request);
        $result=$this->exec($container,'fieldSourceOverride');
        $this->assertSame('Q',$result['queryOnly']);
        $this->assertSame('A',$result['anywhere']);
    }

    /**
     * 测试: 来源枚举声明与位掩码组合按字段生效
     *
     * @access public
     * @return void
     */
    public function testEnumSourceAttributesApplyMasks(): void {
        $request=new HttpRequest(array(
            'query'=>array('fromGet'=>'Q','fromPost'=>'Q2','fromBoth'=>'Q3'),
            'post'=>array('fromGet'=>'P0','fromPost'=>'P','fromBoth'=>'P2'),
            'server'=>array()
        ));
        $request->setAttribute('fromGet','A');
        $container=$this->container();
        $container->instance(Request::class,$request);
        $result=$this->exec($container,'enumSource');
        $this->assertSame('Q',$result['fromGet']);
        $this->assertSame('P',$result['fromPost']);
        $this->assertSame('Q3',$result['fromBoth']);

        // 组合掩码在查询串缺键时回落到 POST 位
        $post_only=new HttpRequest(array(
            'query'=>array('fromPost'=>'Q2'),
            'post'=>array('fromBoth'=>'P2'),
            'server'=>array()
        ));
        $container=$this->container();
        $container->instance(Request::class,$post_only);
        $result=$this->exec($container,'enumSource');
        $this->assertSame('P2',$result['fromBoth']);
    }

    /**
     * 测试: 嵌套 DTO 忽略字段级数据区
     *
     * @access public
     * @return void
     */
    public function testNestedFieldSourceIsIgnored(): void {
        $container=$this->container(array(
            'query'=>array('child'=>array('value'=>'here'))
        ));
        $this->assertSame('here',$this->exec($container,'nestedSource')['value']);
    }

    /**
     * 测试: 非 DTO 方法参数上的 Source 被拒绝
     *
     * @access public
     * @return void
     */
    public function testSourceOnNonDtoMethodParamIsRejected(): void {
        $metadata=new ContainerMetadata(new ReflectionCache());
        $method=new ReflectionMethod(SourceMethodParam::class,'run');
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('only supported');
        $metadata->methodParams($method);
    }

    /**
     * 测试: create 场景校验令牌
     *
     * @access public
     * @return void
     */
    public function testSceneCreateRequiresToken(): void {
        $container=$this->container(array('query'=>array('name'=>'alice')));
        try {
            $this->exec($container,'sceneCreate');
            $this->fail('应当抛出校验异常');
        } catch(ValidationException $e) {
            $this->assertArrayHasKey('token',$e->errors());
        }
    }

    /**
     * 测试: update 场景跳过令牌
     *
     * @access public
     * @return void
     */
    public function testSceneUpdateSkipsToken(): void {
        $container=$this->container(array('query'=>array('name'=>'alice')));
        $this->assertSame('alice',$this->exec($container,'sceneUpdate')['name']);
    }

    /**
     * 测试: 未知场景抛异常
     *
     * @access public
     * @return void
     */
    public function testUnknownSceneThrows(): void {
        $container=$this->container(array('query'=>array(
            'name'=>'alice','token'=>'t'
        )));
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Unknown validation scene');
        $this->exec($container,'sceneUnknown');
    }

    /**
     * 测试: 未实现场景契约的 DTO 拒绝场景选择
     *
     * @access public
     * @return void
     */
    public function testSceneWithoutSupportThrows(): void {
        $container=$this->container();
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('does not support validation scenes');
        $this->exec($container,'sceneNoSupport');
    }

    /**
     * 测试: 场景字段缺少规则抛异常
     *
     * @access public
     * @return void
     */
    public function testSceneFieldWithoutRuleThrows(): void {
        $container=$this->container(array('query'=>array('name'=>'alice')));
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('has no validation rule');
        $this->exec($container,'sceneBadRules');
    }

    /**
     * 测试: 场景必须包含必填构造参数
     *
     * @access public
     * @return void
     */
    public function testSceneMustIncludeRequiredConstructorParams(): void {
        $metadata=new ContainerMetadata(new ReflectionCache());
        $method=new ReflectionMethod(SceneRequiredMethod::class,'run');
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('must include required constructor parameter "token"');
        $metadata->methodParams($method);
    }

    /**
     * 测试: 非 DTO 方法参数上的 Scene 被拒绝
     *
     * @access public
     * @return void
     */
    public function testSceneOnNonDtoMethodParamIsRejected(): void {
        $metadata=new ContainerMetadata(new ReflectionCache());
        $method=new ReflectionMethod(SceneMethodParam::class,'run');
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('only supported on request DTO parameters');
        $metadata->methodParams($method);
    }

    /**
     * 测试: 构造函数参数上的 Scene 被拒绝
     *
     * @access public
     * @return void
     */
    public function testSceneOnConstructorParamIsRejected(): void {
        $metadata=new ContainerMetadata(new ReflectionCache());
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('not supported on constructor parameters');
        $metadata->constructorParams(SceneConstructorParamDto::class);
    }

    /**
     * 测试: 元数据构建拒绝可变参数构造函数
     *
     * @access public
     * @return void
     */
    public function testMetadataRejectsVariadicConstructor(): void {
        $metadata=new ContainerMetadata(new ReflectionCache());
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('must not be variadic');
        $metadata->constructorParams(VariadicDto::class);
    }

    /**
     * 测试: 整数枚举拒绝越界数字字符串
     *
     * @access public
     * @return void
     */
    public function testIntEnumRejectsOutOfRangeStrings(): void {
        foreach(array((string)PHP_INT_MAX.'0','-'.(string)PHP_INT_MAX.'0') as $value) {
            $container=$this->container(array('query'=>array('status'=>$value)));
            try {
                $this->exec($container,'boundaryEnum');
                $this->fail('应当抛出校验异常: '.$value);
            } catch(ValidationException $e) {
                $this->assertArrayHasKey('status',$e->errors());
            }
        }

        $container=$this->container(array('query'=>array('status'=>(string)PHP_INT_MAX)));
        $this->assertSame(PHP_INT_MAX,$this->exec($container,'boundaryEnum')['status']);

        $container=$this->container(array('query'=>array('status'=>(string)PHP_INT_MIN)));
        $this->assertSame(PHP_INT_MIN,$this->exec($container,'boundaryEnum')['status']);
    }

    /**
     * 测试: 构造参数按 MapFrom 读取请求键
     *
     * @access public
     * @return void
     */
    public function testMappedFieldNames(): void {
        $container=$this->container(array(
            'query'=>array('user_name'=>'alice','page_no'=>'3')
        ));
        $result=$this->exec($container,'mapped');
        $this->assertSame('alice',$result['userName']);
        $this->assertSame(3,$result['page']);
    }

    /**
     * 测试: 映射后不再读取参数名同名键
     *
     * @access public
     * @return void
     */
    public function testMappedFieldIgnoresParameterNameKey(): void {
        $container=$this->container(array(
            'query'=>array('userName'=>'alice','page'=>'3')
        ));
        $result=$this->exec($container,'mapped');
        $this->assertSame('',$result['userName']);
        $this->assertSame(1,$result['page']);
    }

    /**
     * 测试: 映射字段缺失时错误键使用 DTO 字段名
     *
     * @access public
     * @return void
     */
    public function testMappedRequiredErrorUsesFieldName(): void {
        $container=$this->container();
        try {
            $this->exec($container,'mappedRequired');
            $this->fail('应当抛出校验异常');
        } catch(ValidationException $e) {
            $this->assertArrayHasKey('userName',$e->errors());
            $this->assertSame('字段 "userName" 不能为空',$e->errors()['userName'][0]);
        }
    }

    /**
     * 测试: 空映射键在元数据构建期被拒绝
     *
     * @access public
     * @return void
     */
    public function testEmptyMapFromKeyIsRejected(): void {
        $metadata=new ContainerMetadata(new ReflectionCache());
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('must not be empty');
        $metadata->constructorParams(EmptyMapFromDto::class);
    }

    /**
     * 测试: 重复映射键在元数据构建期被拒绝
     *
     * @access public
     * @return void
     */
    public function testDuplicateMapFromKeysAreRejected(): void {
        $metadata=new ContainerMetadata(new ReflectionCache());
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('duplicate request key');
        $metadata->constructorParams(DuplicateMapDto::class);
    }

    /**
     * 测试: 非 DTO 构造函数参数上的 MapFrom 被拒绝
     *
     * @access public
     * @return void
     */
    public function testMapFromOutsideDtoConstructorIsRejected(): void {
        $metadata=new ContainerMetadata(new ReflectionCache());
        $method=new ReflectionMethod(MapFromMethodParam::class,'run');
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('only supported on request DTO');
        $metadata->methodParams($method);
    }

    /**
     * 测试: 首尾空白的映射键被拒绝
     *
     * @access public
     * @return void
     */
    public function testMapFromWhitespaceKeyIsRejected(): void {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('leading or trailing whitespace');
        new \base\Attribute\MapFrom(' user_name ');
    }

    /**
     * 测试: 规则字段的枚举值按 backing 值参与校验
     *
     * @access public
     * @return void
     */
    public function testRuleFieldEnumUsesBackingValueInValidation(): void {
        $request=new HttpRequest(array('server'=>array()));
        $request->setAttribute('status',OrderStatus::Open);
        $container=$this->container();
        $container->instance(Request::class,$request);
        $this->assertSame('',$this->exec($container,'ruleEnum')['name']);

        $request=new HttpRequest(array('server'=>array()));
        $request->setAttribute('status','nope');
        $container=$this->container();
        $container->instance(Request::class,$request);
        try {
            $this->exec($container,'ruleEnum');
            $this->fail('应当抛出校验异常');
        } catch(ValidationException $e) {
            $this->assertArrayHasKey('status',$e->errors());
        }
    }

    /**
     * 测试: 标量整数字段拒绝越界数字字符串
     *
     * @access public
     * @return void
     */
    public function testScalarIntOutOfRangeIsRejected(): void {
        foreach(array(
            (string)PHP_INT_MAX.'0',
            '-'.(string)PHP_INT_MAX.'0',
            '9.3e18',
            '1e400'
        ) as $value) {
            $container=$this->container(array('query'=>array('page'=>$value)));
            try {
                $this->exec($container,'scalarInt');
                $this->fail('应当抛出校验异常: '.$value);
            } catch(ValidationException $e) {
                $this->assertArrayHasKey('page',$e->errors());
                $this->assertStringContainsString('类型无效',$e->errors()['page'][0]);
            }
        }

        $container=$this->container(array(
            'query'=>array('page'=>(string)PHP_INT_MAX)
        ));
        $this->assertSame(PHP_INT_MAX,$this->exec($container,'scalarInt')['page']);
    }

    /**
     * 测试: JSON 大数解码为浮点后被整数目标拒绝
     *
     * @access public
     * @return void
     */
    public function testScalarIntJsonFloatOutOfRangeIsRejected(): void {
        $request=new HttpRequest(array(
            'headers'=>array('Content-Type'=>'application/json'),
            'rawInput'=>'{"page":9300000000000000000}',
            'server'=>array()
        ));
        $container=$this->container();
        $container->instance(Request::class,$request);
        try {
            $this->exec($container,'scalarInt');
            $this->fail('应当抛出校验异常');
        } catch(ValidationException $e) {
            $this->assertArrayHasKey('page',$e->errors());
            $this->assertStringContainsString('类型无效',$e->errors()['page'][0]);
        }
    }

    /**
     * 测试: 嵌套 DTO 按子数组装配并支持映射
     *
     * @access public
     * @return void
     */
    public function testNestedDtoHydratesFromSubArray(): void {
        $container=$this->container(array('query'=>array(
            'uuid'=>'u1',
            'user'=>array('user_name'=>'alice','id'=>'3')
        )));
        $result=$this->exec($container,'nested');
        $this->assertSame('u1',$result['uuid']);
        $this->assertSame('alice',$result['name']);
        $this->assertSame(3,$result['id']);
    }

    /**
     * 测试: JSON 请求体中的嵌套对象参与装配
     *
     * @access public
     * @return void
     */
    public function testNestedDtoHydratesFromJson(): void {
        $request=new HttpRequest(array(
            'headers'=>array('Content-Type'=>'application/json'),
            'rawInput'=>'{"uuid":"u2","user":{"user_name":"bob","id":4}}',
            'server'=>array()
        ));
        $container=$this->container();
        $container->instance(Request::class,$request);
        $result=$this->exec($container,'nested');
        $this->assertSame('u2',$result['uuid']);
        $this->assertSame('bob',$result['name']);
        $this->assertSame(4,$result['id']);
    }

    /**
     * 测试: 嵌套对象缺失时产生父字段错误
     *
     * @access public
     * @return void
     */
    public function testMissingNestedObjectProducesParentError(): void {
        $container=$this->container();
        try {
            $this->exec($container,'nestedRequired');
            $this->fail('应当抛出校验异常');
        } catch(ValidationException $e) {
            $this->assertArrayHasKey('user',$e->errors());
            $this->assertSame('字段 "user" 不能为空',$e->errors()['user'][0]);
        }
    }

    /**
     * 测试: 嵌套子对象的值不是数组时产生类型错误
     *
     * @access public
     * @return void
     */
    public function testNestedObjectRequiresArrayValue(): void {
        foreach(array('alice',array('alice')) as $value) {
            $container=$this->container(array('query'=>array('user'=>$value)));
            try {
                $this->exec($container,'nestedRequired');
                $this->fail('应当抛出校验异常');
            } catch(ValidationException $e) {
                $this->assertArrayHasKey('user',$e->errors());
                $this->assertStringContainsString('类型无效',$e->errors()['user'][0]);
            }
        }
    }

    /**
     * 测试: 嵌套 DTO 的规则错误带父字段前缀
     *
     * @access public
     * @return void
     */
    public function testNestedRulesUsePrefixedErrorKeys(): void {
        $container=$this->container(array('query'=>array(
            'user'=>array('name'=>'a')
        )));
        try {
            $this->exec($container,'nestedRule');
            $this->fail('应当抛出校验异常');
        } catch(ValidationException $e) {
            $this->assertArrayHasKey('user.name',$e->errors());
            $this->assertArrayHasKey('user.token',$e->errors());
        }

        $container=$this->container(array('query'=>array(
            'user'=>array('name'=>'alice','token'=>'t')
        )));
        $this->assertSame('alice',$this->exec($container,'nestedRule')['name']);
    }

    /**
     * 测试: 可空嵌套 DTO 接受缺键与显式 null
     *
     * @access public
     * @return void
     */
    public function testNullableNestedDtoAcceptsNull(): void {
        $container=$this->container();
        $this->assertNull($this->exec($container,'nestedNullable')['name']);

        $container=$this->container(array('query'=>array('user'=>null)));
        $this->assertNull($this->exec($container,'nestedNullable')['name']);
    }

    /**
     * 测试: 嵌套默认对象同样执行子 DTO 规则
     *
     * @access public
     * @return void
     */
    public function testNestedDefaultObjectRulesAreValidated(): void {
        $container=$this->container();
        try {
            $this->exec($container,'nestedDefaultRule');
            $this->fail('应当抛出校验异常');
        } catch(ValidationException $e) {
            $this->assertArrayHasKey('user.name',$e->errors());
            $this->assertArrayHasKey('user.token',$e->errors());
        }
    }

    /**
     * 测试: 无规则且无嵌套 DTO 的默认对象允许构造函数参数无属性
     *
     * @access public
     * @return void
     */
    public function testNestedPlainDefaultWithoutPropertyIsAllowed(): void {
        $container=$this->container();
        $this->assertTrue($this->exec($container,'nestedPlain')['ok']);
    }

    /**
     * 测试: 直接传入的嵌套 DTO 实例同样执行规则
     *
     * @access public
     * @return void
     */
    public function testNestedInstanceRulesAreValidated(): void {
        $container=$this->container(array(
            'query'=>array('user'=>new NestedUserRuleDto())
        ));
        try {
            $this->exec($container,'nestedRule');
            $this->fail('应当抛出校验异常');
        } catch(ValidationException $e) {
            $this->assertArrayHasKey('user.name',$e->errors());
            $this->assertArrayHasKey('user.token',$e->errors());
        }
    }

    /**
     * 测试: 默认嵌套深度上限生效
     *
     * @access public
     * @return void
     */
    public function testNestedDepthLimit(): void {
        $depth=array();
        $cursor=&$depth;
        for($i=0;$i<9;$i++) {
            $cursor['child']=array();
            $cursor=&$cursor['child'];
        }
        unset($cursor);

        $container=$this->container(array('query'=>$depth));
        try {
            $this->exec($container,'nestedDepth');
            $this->fail('应当抛出校验异常');
        } catch(ValidationException $e) {
            $errors=$e->errors();
            $this->assertNotEmpty($errors);
            $first=array_key_first($errors);
            $this->assertStringContainsString('child',$first);
            $this->assertStringContainsString('嵌套层级超过上限',$errors[$first][0]);
        }
    }

    /**
     * 测试: 配置的嵌套深度上限生效
     *
     * @access public
     * @return void
     */
    public function testNestedDepthConfigOverride(): void {
        $container=$this->container(array('query'=>array(
            'child'=>array('child'=>array())
        )));
        $container->instance(ConfigInterface::class,new Repository(array(
            'request'=>array('default'=>array('dto'=>array('max_depth'=>1)))
        )));
        try {
            $this->exec($container,'nestedDepth');
            $this->fail('应当抛出校验异常');
        } catch(ValidationException $e) {
            $errors=$e->errors();
            $this->assertNotEmpty($errors);
            $first=array_key_first($errors);
            $this->assertStringContainsString('嵌套层级超过上限',$errors[$first][0]);
        }
    }

    /**
     * 测试: 非法嵌套深度配置被拒绝
     *
     * @access public
     * @return void
     */
    public function testInvalidNestedDepthConfigIsRejected(): void {
        foreach(array(0,true,8.0) as $value) {
            $container=$this->container(array('query'=>array('child'=>array())));
            $container->instance(ConfigInterface::class,new Repository(array(
                'request'=>array('default'=>array('dto'=>array('max_depth'=>$value)))
            )));
            try {
                $this->exec($container,'nestedDepth');
                $this->fail('应当拒绝非法嵌套深度配置');
            } catch(Exception $e) {
                $this->assertStringContainsString('max_depth',$e->getMessage());
            }
        }
    }

    /**
     * 测试: 嵌套字段声明为 DTO 接口在元数据构建期被拒绝
     *
     * @access public
     * @return void
     */
    public function testNestedInterfaceIsRejected(): void {
        $metadata=new ContainerMetadata(new ReflectionCache());
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('concrete Request DTO');
        $metadata->constructorParams(NestedInterfaceDto::class);
    }

    /**
     * 测试: 嵌套字段直接声明根接口在元数据构建期被拒绝
     *
     * @access public
     * @return void
     */
    public function testDirectInterfaceNestedIsRejected(): void {
        $metadata=new ContainerMetadata(new ReflectionCache());
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('concrete Request DTO');
        $metadata->constructorParams(DirectInterfaceParamDto::class);
    }

    /**
     * 测试: 形参直接声明 DTO 根接口在装配期被拒绝
     *
     * @access public
     * @return void
     */
    public function testDirectInterfaceDtoIsRejected(): void {
        $container=$this->container();
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('must be a concrete class');
        $this->exec($container,'directInterface');
    }

    /**
     * 测试: 装配器拒绝小于 1 的嵌套深度上限
     *
     * @access public
     * @return void
     */
    public function testHydratorRejectsInvalidMaxDepth(): void {
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('max depth');
        new RequestDtoHydrator(
            new HttpRequest(array('server'=>array())),
            new ArgumentResolver(),
            new ContainerMetadata(new ReflectionCache()),
            new ReflectionCache(),
            0
        );
    }

    /**
     * 测试: DTO 数组按顺序数组装配
     *
     * @access public
     * @return void
     */
    public function testDtoArrayHydratesElements(): void {
        $container=$this->container(array('query'=>array(
            'items'=>array(
                array('item_name'=>'a','id'=>'1'),
                array('item_name'=>'b','id'=>'2')
            )
        )));
        $result=$this->exec($container,'dtoArray');
        $this->assertSame(array(
            array('name'=>'a','id'=>1),
            array('name'=>'b','id'=>2)
        ),$result['items']);
    }

    /**
     * 测试: JSON 数组参与 DTO 数组装配
     *
     * @access public
     * @return void
     */
    public function testDtoArrayHydratesFromJson(): void {
        $request=new HttpRequest(array(
            'headers'=>array('Content-Type'=>'application/json'),
            'rawInput'=>'{"items":[{"item_name":"a","id":1},{"item_name":"b","id":2}]}',
            'server'=>array()
        ));
        $container=$this->container();
        $container->instance(Request::class,$request);
        $result=$this->exec($container,'dtoArray');
        $this->assertCount(2,$result['items']);
        $this->assertSame('b',$result['items'][1]['name']);
    }

    /**
     * 测试: DTO 数组接受空数组与缺键默认值
     *
     * @access public
     * @return void
     */
    public function testDtoArrayAcceptsEmptyAndDefault(): void {
        $container=$this->container(array('query'=>array('items'=>array())));
        $this->assertSame(array(),$this->exec($container,'dtoArray')['items']);

        $container=$this->container();
        $this->assertSame(array(),$this->exec($container,'dtoArray')['items']);
    }

    /**
     * 测试: 可空 DTO 数组接受缺键与显式 null
     *
     * @access public
     * @return void
     */
    public function testNullableDtoArrayAcceptsNull(): void {
        $container=$this->container();
        $this->assertNull($this->exec($container,'dtoArrayNullable')['count']);

        $container=$this->container(array('query'=>array('items'=>null)));
        $this->assertNull($this->exec($container,'dtoArrayNullable')['count']);

        $container=$this->container(array('query'=>array(
            'items'=>array(array('item_name'=>'a','id'=>'1'))
        )));
        $this->assertSame(1,$this->exec($container,'dtoArrayNullable')['count']);
    }

    /**
     * 测试: DTO 数组必填字段缺失
     *
     * @access public
     * @return void
     */
    public function testDtoArrayRequired(): void {
        $container=$this->container();
        try {
            $this->exec($container,'dtoArrayRequired');
            $this->fail('应当抛出校验异常');
        } catch(ValidationException $e) {
            $this->assertArrayHasKey('items',$e->errors());
            $this->assertSame('字段 "items" 不能为空',$e->errors()['items'][0]);
        }
    }

    /**
     * 测试: DTO 数组字段必须是顺序数组
     *
     * @access public
     * @return void
     */
    public function testDtoArrayRejectsNonList(): void {
        foreach(array(
            array('x','类型无效'),
            array(array('name'=>'a'),'必须是顺序数组')
        ) as $case) {
            $container=$this->container(array('query'=>array('items'=>$case[0])));
            try {
                $this->exec($container,'dtoArray');
                $this->fail('应当抛出校验异常');
            } catch(ValidationException $e) {
                $this->assertArrayHasKey('items',$e->errors());
                $this->assertStringContainsString($case[1],$e->errors()['items'][0]);
            }
        }
    }

    /**
     * 测试: DTO 数组元素必须是对象数组
     *
     * @access public
     * @return void
     */
    public function testDtoArrayRejectsInvalidElement(): void {
        $container=$this->container(array('query'=>array('items'=>array('x'))));
        try {
            $this->exec($container,'dtoArray');
            $this->fail('应当抛出校验异常');
        } catch(ValidationException $e) {
            $this->assertArrayHasKey('items.0',$e->errors());
            $this->assertStringContainsString('类型无效',$e->errors()['items.0'][0]);
        }
    }

    /**
     * 测试: DTO 数组元素规则错误带索引前缀
     *
     * @access public
     * @return void
     */
    public function testDtoArrayElementRulesUseIndexedKeys(): void {
        $container=$this->container(array('query'=>array('items'=>array(
            array('name'=>'a'),
            array()
        ))));
        try {
            $this->exec($container,'dtoArrayRule');
            $this->fail('应当抛出校验异常');
        } catch(ValidationException $e) {
            $this->assertArrayHasKey('items.0.name',$e->errors());
            $this->assertArrayHasKey('items.0.token',$e->errors());
            $this->assertArrayHasKey('items.1.name',$e->errors());
            $this->assertArrayHasKey('items.1.token',$e->errors());
        }
    }

    /**
     * 测试: DTO 数组元素可以是已构造实例
     *
     * @access public
     * @return void
     */
    public function testDtoArrayAcceptsInstances(): void {
        $container=$this->container(array('query'=>array(
            'items'=>array(new DtoArrayItemDto('a',1))
        )));
        $this->assertSame(
            array(array('name'=>'a','id'=>1)),
            $this->exec($container,'dtoArray')['items']
        );
    }

    /**
     * 测试: DTO 数组元素受深度上限约束
     *
     * @access public
     * @return void
     */
    public function testDtoArrayElementDepthLimit(): void {
        $container=$this->container(array('query'=>array(
            'items'=>array(array('child'=>array('child'=>array())))
        )));
        $container->instance(ConfigInterface::class,new Repository(array(
            'request'=>array('default'=>array('dto'=>array('max_depth'=>1)))
        )));
        try {
            $this->exec($container,'dtoArrayDepth');
            $this->fail('应当抛出校验异常');
        } catch(ValidationException $e) {
            $this->assertArrayHasKey('items.0.child',$e->errors());
            $this->assertStringContainsString(
                '嵌套层级超过上限',
                $e->errors()['items.0.child'][0]
            );
        }
    }

    /**
     * 测试: DTO 数组实例元素受深度上限约束
     *
     * @access public
     * @return void
     */
    public function testDtoArrayInstanceDepthLimit(): void {
        $container=$this->container(array('query'=>array(
            'items'=>array(new NestedDepthDto(new NestedDepthDto()))
        )));
        $container->instance(ConfigInterface::class,new Repository(array(
            'request'=>array('default'=>array('dto'=>array('max_depth'=>1)))
        )));
        try {
            $this->exec($container,'dtoArrayDepth');
            $this->fail('应当抛出校验异常');
        } catch(ValidationException $e) {
            $this->assertArrayHasKey('items.0.child',$e->errors());
            $this->assertStringContainsString(
                '嵌套层级超过上限',
                $e->errors()['items.0.child'][0]
            );
        }
    }

    /**
     * 测试: 默认 DTO 数组中的元素同样执行规则
     *
     * @access public
     * @return void
     */
    public function testDtoArrayDefaultElementsAreValidated(): void {
        $container=$this->container();
        try {
            $this->exec($container,'dtoArrayDefaultRule');
            $this->fail('应当抛出校验异常');
        } catch(ValidationException $e) {
            $this->assertArrayHasKey('items.0.name',$e->errors());
            $this->assertArrayHasKey('items.0.token',$e->errors());
        }
    }

    /**
     * 测试: DtoArray 参数必须是 array 类型
     *
     * @access public
     * @return void
     */
    public function testDtoArrayRequiresArrayType(): void {
        $metadata=new ContainerMetadata(new ReflectionCache());
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('typed array');
        $metadata->constructorParams(DtoArrayInvalidTypeDto::class);
    }

    /**
     * 测试: DtoArray 参数不能与其他类型组成联合类型
     *
     * @access public
     * @return void
     */
    public function testDtoArrayUnionIsRejected(): void {
        $metadata=new ContainerMetadata(new ReflectionCache());
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('typed array');
        $metadata->constructorParams(DtoArrayUnionDto::class);
    }

    /**
     * 测试: DtoArray 默认数组元素必须是元素类实例
     *
     * @access public
     * @return void
     */
    public function testDtoArrayBadDefaultIsRejected(): void {
        $metadata=new ContainerMetadata(new ReflectionCache());
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('default must contain');
        $metadata->constructorParams(DtoArrayBadDefaultDto::class);
    }

    /**
     * 测试: 嵌套 DTO 不能与其他类型组成联合类型
     *
     * @access public
     * @return void
     */
    public function testUnionDtoParamIsRejected(): void {
        $metadata=new ContainerMetadata(new ReflectionCache());
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('must not combine');
        $metadata->constructorParams(UnionDtoParamDto::class);
    }

    /**
     * 测试: self 与标量组成联合类型同样被拒绝
     *
     * @access public
     * @return void
     */
    public function testSelfUnionDtoParamIsRejected(): void {
        $metadata=new ContainerMetadata(new ReflectionCache());
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('must not combine');
        $metadata->constructorParams(SelfUnionDto::class);
    }

    /**
     * 测试: 自定义上传文件集合类型被拒绝
     *
     * @access public
     * @return void
     */
    public function testCustomUploadSubclassIsRejected(): void {
        $metadata=new ContainerMetadata(new ReflectionCache());
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('must use AbstractUploadFiles');
        $metadata->constructorParams(CustomUploadDto::class);
    }

    /**
     * 测试: DtoArray 元素不能是接口
     *
     * @access public
     * @return void
     */
    public function testDtoArrayRejectsInterfaceElement(): void {
        $metadata=new ContainerMetadata(new ReflectionCache());
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('concrete Request DTO');
        $metadata->constructorParams(DtoArrayInterfaceItemDto::class);
    }

    /**
     * 测试: 非 DTO 构造函数参数上的 DtoArray 被拒绝
     *
     * @access public
     * @return void
     */
    public function testDtoArrayOutsideDtoConstructorIsRejected(): void {
        $metadata=new ContainerMetadata(new ReflectionCache());
        $method=new ReflectionMethod(DtoArrayMethodParam::class,'run');
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('only supported');
        $metadata->methodParams($method);
    }

    /**
     * 测试: 单字段上传文件装配
     *
     * @access public
     * @return void
     */
    public function testUploadFieldHydrates(): void {
        $container=$this->container();
        $container->instance(Request::class,$this->uploadRequest(array('files'=>'abc')));
        $this->assertSame(1,$this->exec($container,'upload')['count']);
    }

    /**
     * 测试: 上传文件的规则按文件数量校验
     *
     * @access public
     * @return void
     */
    public function testUploadFieldRequired(): void {
        $container=$this->container();
        $container->instance(Request::class,$this->uploadRequest(array()));
        try {
            $this->exec($container,'upload');
            $this->fail('应当抛出校验异常');
        } catch(ValidationException $e) {
            $this->assertArrayHasKey('files',$e->errors());
        }
    }

    /**
     * 测试: 上传表单装配
     *
     * @access public
     * @return void
     */
    public function testUploadFormHydrates(): void {
        $container=$this->container();
        $container->instance(Request::class,$this->uploadRequest(array(
            'avatar'=>'a',
            'document'=>'b'
        )));
        $this->assertSame(2,$this->exec($container,'uploadForm')['fields']);
    }

    /**
     * 测试: 可空上传缺文件时为 null
     *
     * @access public
     * @return void
     */
    public function testNullableUploadMissingIsNull(): void {
        $container=$this->container();
        $container->instance(Request::class,$this->uploadRequest(array()));
        $this->assertTrue($this->exec($container,'uploadNullable')['null']);
    }

    /**
     * 测试: 嵌套 DTO 中不允许上传字段
     *
     * @access public
     * @return void
     */
    public function testNestedUploadIsRejected(): void {
        $container=$this->container(array(
            'query'=>array('child'=>array())
        ));
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('top-level');
        $this->exec($container,'nestedUpload');
    }

    /**
     * 测试: 上传类型不能与其他类型组成联合类型
     *
     * @access public
     * @return void
     */
    public function testUploadUnionIsRejected(): void {
        $metadata=new ContainerMetadata(new ReflectionCache());
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('must not combine an upload type');
        $metadata->constructorParams(UploadUnionDto::class);
    }

    /**
     * 测试: 上传字段不允许参数级数据区
     *
     * @access public
     * @return void
     */
    public function testUploadWithParamSourceIsRejected(): void {
        $metadata=new ContainerMetadata(new ReflectionCache());
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('parameter-level Source');
        $metadata->constructorParams(UploadSourceDto::class);
    }

    /**
     * 测试: 缓存预热拒绝不受支持的 DTO 参数类型
     *
     * @access public
     * @return void
     */
    public function testWarmRejectsUnsupportedDtoTypes(): void {
        $metadata=new ContainerMetadata(new ReflectionCache());
        $warm=$metadata->warm(array(DtoController::class),array(
            DtoController::class=>array('unitEnum'=>true)
        ));
        $this->assertContains(DtoController::class,$warm['failed']);
    }

    /**
     * 测试: 丢弃的错误同样带字段错误日志
     *
     * @access public
     * @return void
     */
    public function testDiscardedValidationErrorsIncludeFieldErrors(): void {
        $log=new class extends LogStub {

            /**
             * 日志上下文
             * @var array<int,array<string,mixed>>
             */
            public array $contexts=array();

            /**
             * 日志消息
             * @var array<int,string>
             */
            public array $messages=array();

            /**
             * 警告级别
             * @param string $message 内容
             * @param array<string,mixed> $vars 变量
             * @return void
             */
            public function warning(string $message,array $vars=array()): void {
                $this->messages[]=$message;
                $this->contexts[]=$vars;
            }

            /**
             * 错误级别
             * @param string $message 内容
             * @param array<string,mixed> $vars 变量
             * @return void
             */
            public function error(string $message,array $vars=array()): void {
                $this->messages[]=$message;
                $this->contexts[]=$vars;
            }
        };
        $container=new Container();
        $container->instance(ConfigInterface::class,new Repository(array('app'=>array('debug'=>false))));
        $container->instance(\base\LogInterface::class,$log);
        Error::setInitialized(true);
        try {
            $method=new ReflectionMethod(Error::class,'logDiscardedErrors');
            $method->setAccessible(true);
            $method->invoke(null,array(array(
                'type'=>E_ERROR,
                'message'=>'page: 类型无效',
                'file'=>__FILE__,
                'line'=>1,
                'is_exception'=>true,
                'status'=>422,
                'errors'=>array('page'=>array('类型无效'),'size'=>array('必须是整数'))
            )),$container);
            $this->assertCount(1,$log->messages);
            $this->assertStringContainsString('Errors: {errors}',$log->messages[0]);
            $this->assertSame(
                array('page'=>array('类型无效'),'size'=>array('必须是整数')),
                $log->contexts[0]['errors']
            );
        } finally {
            Error::setInitialized(false);
        }
    }

    /**
     * 测试: 没有活动请求时拒绝装配
     *
     * @access public
     * @return void
     */
    public function testRequiresActiveRequest(): void {
        $container=new Container();
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('requires an active request');
        $this->exec($container,'filter');
    }

    /**
     * 测试: JSON 错误正文包含字段错误
     *
     * @access public
     * @return void
     */
    public function testJsonErrorBodyContainsFieldErrors(): void {
        $container=new Container();
        $container->instance(ConfigInterface::class,new Repository(array('app'=>array('debug'=>false))));
        $container->instance(Request::class,new HttpRequest(array(
            'headers'=>array('Accept'=>'application/json'),
            'server'=>array()
        )));
        $response=Error::httpResponseFor(
            new ValidationException('page: 类型无效',array('page'=>array('类型无效'))),
            $container
        );
        $this->assertIsArray($response);
        $this->assertSame(422,$response['status']);
        $this->assertSame(
            array('error'=>array(
                'status'=>422,
                'message'=>'page: 类型无效',
                'errors'=>array('page'=>array('类型无效'))
            )),
            json_decode($response['body'],true)
        );
    }

    /**
     * 测试: 纯文本正文只输出消息
     *
     * @access public
     * @return void
     */
    public function testPlainErrorBodyUsesMessage(): void {
        $container=new Container();
        $container->instance(ConfigInterface::class,new Repository(array('app'=>array('debug'=>false))));
        $response=Error::httpResponseFor(
            new ValidationException('page: 类型无效',array('page'=>array('类型无效'))),
            $container
        );
        $this->assertIsArray($response);
        $this->assertSame('text/plain',$response['content_type']);
        $this->assertSame('page: 类型无效',$response['body']);
    }

    /**
     * 测试: 校验异常的全部字段错误写入日志
     *
     * @access public
     * @return void
     */
    public function testValidationErrorsAreLogged(): void {
        $log=new class extends LogStub {

            /**
             * 日志上下文
             * @var array<int,array<string,mixed>>
             */
            public array $contexts=array();

            /**
             * 日志消息
             * @var array<int,string>
             */
            public array $messages=array();

            /**
             * 警告级别
             * @param string $message 内容
             * @param array<string,mixed> $vars 变量
             * @return void
             */
            public function warning(string $message,array $vars=array()): void {
                $this->messages[]=$message;
                $this->contexts[]=$vars;
            }

            /**
             * 错误级别
             * @param string $message 内容
             * @param array<string,mixed> $vars 变量
             * @return void
             */
            public function error(string $message,array $vars=array()): void {
                $this->messages[]=$message;
                $this->contexts[]=$vars;
            }
        };
        $container=new Container();
        $container->instance(ConfigInterface::class,new Repository(array('app'=>array('debug'=>false))));
        $container->instance(\base\LogInterface::class,$log);
        Error::reset();
        Error::setInitialized(true);
        try {
            $result=Error::renderRequestResponse(
                new ValidationException('page: 类型无效',array(
                    'page'=>array('类型无效'),
                    'size'=>array('必须是整数')
                )),
                $container
            );
            $this->assertSame(422,$result['status']);
            $this->assertSame('text/plain',$result['content_type']);
            $this->assertCount(1,$log->contexts);
            $this->assertStringContainsString('Errors: {errors}',$log->messages[0]);
            $this->assertSame(
                array('page'=>array('类型无效'),'size'=>array('必须是整数')),
                $log->contexts[0]['errors']
            );
        } finally {
            Error::reset();
            Error::setInitialized(false);
            load_test_config();
        }
    }

    /**
     * 测试: 回落日志展开字段错误且不抛类型错误
     *
     * @access public
     * @return void
     */
    public function testFallbackLogExpandsFieldErrors(): void {
        $tmp=tempnam(sys_get_temp_dir(),'dto_log_');
        $old=ini_set('error_log',$tmp);
        Error::reset();
        Error::setContainer(null);
        Error::setInitialized(false);
        try {
            $result=Error::renderRequestResponse(
                new ValidationException('page: 类型无效',array(
                    'page'=>array('类型无效'),
                    'size'=>array('必须是整数')
                )),
                null
            );
            $this->assertSame(422,$result['status']);
            $logged=(string)file_get_contents($tmp);
            $this->assertStringContainsString('Errors:',$logged);
            $this->assertStringContainsString('必须是整数',$logged);
        } finally {
            Error::reset();
            Error::setContainer(null);
            Error::setInitialized(false);
            if($old!==false)
                ini_set('error_log',$old);
            if(is_file($tmp))
                unlink($tmp);
            load_test_config();
        }
    }

    /**
     * 构造带上传文件的请求
     *
     * @access private
     * @param array<string,string> $fields 字段名 => 文件内容
     * @return HttpRequest
     */
    private function uploadRequest(array $fields): HttpRequest {
        $files=array();
        foreach($fields as $field=>$content) {
            $source=tempnam(sys_get_temp_dir(),'dto_upload_');
            file_put_contents($source,$content);
            $this->temp_files[]=$source;
            $files[(string)$field]=array(
                'name'=>$field.'.txt',
                'type'=>'text/plain',
                'size'=>strlen($content),
                'tmp_name'=>$source,
                'error'=>UPLOAD_ERR_OK
            );
        }
        return new HttpRequest(array(
            'files'=>$files,
            'trustedFiles'=>true,
            'server'=>array()
        ));
    }

    /**
     * 构造带请求的容器
     *
     * @access private
     * @param array<string,mixed> $sources 请求输入源
     * @return Container
     */
    private function container(array $sources=array()): Container {
        $container=new Container();
        $container->instance(Request::class,new HttpRequest($sources+array('server'=>array())));
        return $container;
    }

    /**
     * 执行控制器方法
     *
     * @access private
     * @param Container $container 容器
     * @param string $method 方法名
     * @return mixed
     */
    private function exec(Container $container,string $method): mixed {
        return $container->exec_class_function(new DtoController(),$method);
    }

}
