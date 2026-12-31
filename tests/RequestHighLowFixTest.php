<?php

namespace Tests;

use PHPUnit\Framework\TestCase;

use AdminService\ArgumentResolver;
use AdminService\Config\Env;
use AdminService\Config\Repository;
use AdminService\ContainerMetadata;
use AdminService\Dto\ArrayInput;
use AdminService\Dto\RequestDtoHydrator;
use AdminService\FormValidator;
use AdminService\Http\ValidationException;
use AdminService\HttpRequest;
use AdminService\ReflectionCache;
use AdminService\UploadFiles;
use AdminService\UploadFilesForm;
use base\Attribute\DtoArray;
use base\Dto\RequestDtoInterface;
use base\Dto\RequestDtoValidationInterface;

use function count;
use function file_put_contents;
use function is_file;
use function strlen;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;

/**
 * 父类构造函数使用私有提升属性且由子类继承的 DTO 基类
 */
class InheritedPrivateBaseDto implements RequestDtoInterface {

    /**
     * 构造方法
     *
     * @access public
     * @param string $name 名称
     */
    public function __construct(
        private string $name=''
    ) {
    }

}

/**
 * 继承父类构造函数私有提升属性的带规则 DTO
 */
final class InheritedPrivateRuleDto extends InheritedPrivateBaseDto implements RequestDtoValidationInterface {

    /**
     * 校验规则
     *
     * @access public
     * @return array<string,string>
     */
    public static function rules(): array {
        return array('name'=>'required|min_length:2');
    }

    /**
     * 自定义消息
     *
     * @access public
     * @return array<string,string>
     */
    public static function messages(): array {
        return array();
    }

}

/**
 * 默认嵌套对象为继承私有提升属性 DTO 的请求对象
 */
final class InheritedPrivateDefaultOuterDto implements RequestDtoInterface {

    /**
     * 构造方法
     *
     * @access public
     * @param InheritedPrivateRuleDto $user 用户
     */
    public function __construct(
        public InheritedPrivateRuleDto $user=new InheritedPrivateRuleDto('x')
    ) {
    }

}

/**
 * 传入实例为继承私有提升属性 DTO 的请求对象
 */
final class InheritedPrivateInstanceOuterDto implements RequestDtoInterface {

    /**
     * 构造方法
     *
     * @access public
     * @param InheritedPrivateRuleDto|null $user 用户
     */
    public function __construct(
        public ?InheritedPrivateRuleDto $user=null
    ) {
    }

}

/**
 * 传入 DtoArray 实例为继承私有提升属性 DTO 的请求对象
 */
final class InheritedPrivateArrayOuterDto implements RequestDtoInterface {

    /**
     * 构造方法
     *
     * @access public
     * @param list<InheritedPrivateRuleDto> $items 元素列表
     */
    public function __construct(
        #[DtoArray(InheritedPrivateRuleDto::class)]
        public array $items=array()
    ) {
    }

}

/**
 * 默认 DtoArray 实例为继承私有提升属性 DTO 的请求对象
 */
final class InheritedPrivateArrayDefaultOuterDto implements RequestDtoInterface {

    /**
     * 构造方法
     *
     * @access public
     * @param list<InheritedPrivateRuleDto> $items 元素列表
     */
    public function __construct(
        #[DtoArray(InheritedPrivateRuleDto::class)]
        public array $items=array(new InheritedPrivateRuleDto('x'))
    ) {
    }

}

/**
 * 子类同名公开属性遮蔽父类私有提升属性的 DTO 基类
 */
class ShadowedPrivateBaseDto implements RequestDtoInterface {

    /**
     * 构造方法
     *
     * @access public
     * @param string $name 名称
     */
    public function __construct(
        private string $name='base'
    ) {
    }

}

/**
 * 子类声明同名公开属性并带规则的 DTO
 */
final class ShadowedPrivateChildDto extends ShadowedPrivateBaseDto implements RequestDtoValidationInterface {

    /**
     * 子类同名公开属性
     * @var string
     */
    public string $name='x';

    /**
     * 校验规则
     *
     * @access public
     * @return array<string,string>
     */
    public static function rules(): array {
        return array('name'=>'min_length:2');
    }

    /**
     * 自定义消息
     *
     * @access public
     * @return array<string,string>
     */
    public static function messages(): array {
        return array();
    }

}

/**
 * 传入同名属性遮蔽 DTO 实例的请求对象
 */
final class ShadowedPrivateOuterDto implements RequestDtoInterface {

    /**
     * 构造方法
     *
     * @access public
     * @param ShadowedPrivateChildDto|null $user 用户
     */
    public function __construct(
        public ?ShadowedPrivateChildDto $user=null
    ) {
    }

}

/**
 * 请求/DTO/校验/上传低风险修复回归
 */
class RequestHighLowFixTest extends TestCase {

    /**
     * 测试临时文件
     * @var array<int,string>
     */
    private array $temp_files=array();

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
     * 测试: 继承构造函数私有提升属性的嵌套默认对象执行规则校验
     *
     * @access public
     * @return void
     */
    public function testInheritedPrivatePropertyValidatedForDefaultObject(): void {
        try {
            $this->hydrator()->hydrate(
                InheritedPrivateDefaultOuterDto::class,
                new ArrayInput(array())
            );
            $this->fail('应当抛出校验异常');
        } catch(ValidationException $e) {
            $this->assertArrayHasKey('user.name',$e->errors());
            $this->assertStringContainsString('长度不能小于2',$e->errors()['user.name'][0]);
        }
    }

    /**
     * 测试: 继承构造函数私有提升属性的传入实例执行规则校验
     *
     * @access public
     * @return void
     */
    public function testInheritedPrivatePropertyValidatedForPassedInstance(): void {
        try {
            $this->hydrator()->hydrate(
                InheritedPrivateInstanceOuterDto::class,
                new ArrayInput(array('user'=>new InheritedPrivateRuleDto('x')))
            );
            $this->fail('应当抛出校验异常');
        } catch(ValidationException $e) {
            $this->assertArrayHasKey('user.name',$e->errors());
        }

        $result=$this->hydrator()->hydrate(
            InheritedPrivateInstanceOuterDto::class,
            new ArrayInput(array('user'=>new InheritedPrivateRuleDto('alice')))
        );
        $this->assertInstanceOf(InheritedPrivateRuleDto::class,$result->user);
    }

    /**
     * 测试: 继承构造函数私有提升属性的 DtoArray 实例执行规则校验
     *
     * @access public
     * @return void
     */
    public function testInheritedPrivatePropertyValidatedForDtoArrayInstances(): void {
        try {
            $this->hydrator()->hydrate(
                InheritedPrivateArrayOuterDto::class,
                new ArrayInput(array('items'=>array(new InheritedPrivateRuleDto('x'))))
            );
            $this->fail('应当抛出校验异常');
        } catch(ValidationException $e) {
            $this->assertArrayHasKey('items.0.name',$e->errors());
            $this->assertStringContainsString('长度不能小于2',$e->errors()['items.0.name'][0]);
        }
    }

    /**
     * 测试: 继承构造函数私有提升属性的默认 DtoArray 实例执行规则校验
     *
     * @access public
     * @return void
     */
    public function testInheritedPrivatePropertyValidatedForDefaultDtoArrayInstances(): void {
        try {
            $this->hydrator()->hydrate(
                InheritedPrivateArrayDefaultOuterDto::class,
                new ArrayInput(array())
            );
            $this->fail('应当抛出校验异常');
        } catch(ValidationException $e) {
            $this->assertArrayHasKey('items.0.name',$e->errors());
            $this->assertStringContainsString('长度不能小于2',$e->errors()['items.0.name'][0]);
        }
    }

    /**
     * 测试: phone 规则拒绝末尾换行
     *
     * @access public
     * @return void
     */
    public function testPhoneRejectsTrailingNewline(): void {
        foreach(array("13800000000\n","13800000000\r\n") as $value) {
            $validator=new FormValidator(
                array('phone'=>$value),
                array('phone'=>'phone')
            );
            $this->assertFalse($validator->validate(),'尾部换行应被拒绝');
            $this->assertArrayHasKey('phone',$validator->getErrors());
        }
        $validator=new FormValidator(
            array('phone'=>'13800000000'),
            array('phone'=>'phone')
        );
        $this->assertTrue($validator->validate());
    }

    /**
     * 测试: 缺失上传字段按字段名返回空 UploadFiles
     *
     * @access public
     * @return void
     */
    public function testMissingUploadFieldReturnsEmptyUploadFiles(): void {
        $source=tempnam(sys_get_temp_dir(),'highlow_upload_');
        file_put_contents($source,'content');
        $this->temp_files[]=$source;
        $config=new Repository(array(
            'request'=>array('default'=>array(
                'upload'=>array('save'=>array('dir'=>sys_get_temp_dir()))
            ))
        ));
        $request=new HttpRequest(array(
            'files'=>array('doc'=>array(
                'name'=>'doc.txt',
                'type'=>'text/plain',
                'size'=>strlen('content'),
                'tmp_name'=>$source,
                'error'=>UPLOAD_ERR_OK
            )),
            'trustedFiles'=>true,
            'server'=>array()
        ),null,$config);

        $this->assertInstanceOf(UploadFilesForm::class,$request->file());

        $present=$request->file('doc');
        $this->assertInstanceOf(UploadFiles::class,$present);
        $this->assertNotInstanceOf(UploadFilesForm::class,$present);
        $this->assertSame(1,count($present));
        $this->assertSame($present,$request->file('doc'));

        $missing=$request->file('missing');
        $this->assertInstanceOf(UploadFiles::class,$missing);
        $this->assertNotInstanceOf(UploadFilesForm::class,$missing);
        $this->assertSame(0,count($missing));
        $this->assertSame(array(),$missing->toArray());
    }

    /**
     * 测试: 未知规则在空值跳过之前报错
     *
     * @access public
     * @return void
     */
    public function testUnknownRuleReportsErrorOnNullValue(): void {
        $validator=new FormValidator(
            array('field'=>null),
            array('field'=>'no_such_rule')
        );
        $this->assertFalse($validator->validate());
        $errors=$validator->getErrors(false,false);
        $this->assertArrayHasKey('field',$errors);
        $this->assertSame("验证规则 'no_such_rule' 不存在",$errors['field'][0]['msg']);
    }

    /**
     * 测试: 可选字段空值时已知规则跳过但未知规则仍报错
     *
     * @access public
     * @return void
     */
    public function testKnownRuleSkipsNullWhileUnknownRuleStillErrors(): void {
        $validator=new FormValidator(
            array('field'=>null),
            array('field'=>'email|no_such_rule')
        );
        $this->assertFalse($validator->validate());
        $errors=$validator->getErrors(false,false);
        $this->assertCount(1,$errors['field']);
        $this->assertSame('no_such_rule',$errors['field'][0]['rule']);
    }

    /**
     * 测试: 子类同名公开属性优先于父类私有提升属性校验
     *
     * @access public
     * @return void
     */
    public function testRuntimePropertyPreferredOverShadowedPrivateProperty(): void {
        try {
            $this->hydrator()->hydrate(
                ShadowedPrivateOuterDto::class,
                new ArrayInput(array('user'=>new ShadowedPrivateChildDto('base')))
            );
            $this->fail('应当按子类公开属性校验并抛出异常');
        } catch(ValidationException $e) {
            $this->assertArrayHasKey('user.name',$e->errors());
            $this->assertStringContainsString('长度不能小于2',$e->errors()['user.name'][0]);
        }
    }

    /**
     * 测试: request.default.param.input 非法字符串不得按松散比较命中来源
     *
     * @access public
     * @return void
     */
    public function testInvalidInputSourceStringDoesNotMerge(): void {
        $cases=array(
            new Repository(array('request'=>array('default'=>array(
                'input'=>array('application/json'=>\AdminService\JsonInput::class),
                'param'=>array('input'=>\base\RequestSource::Post)
            ))),new Env('request.default.param.input=2.0')),
            new Repository(array('request'=>array('default'=>array(
                'input'=>array('application/json'=>\AdminService\JsonInput::class),
                'param'=>array('input'=>true)
            ))),new Env(''))
        );
        foreach($cases as $config) {
            $request=new HttpRequest(array(
                'server'=>array('REQUEST_METHOD'=>'POST'),
                'headers'=>array('Content-Type'=>'application/json'),
                'rawInput'=>'{"name":"fromjson"}'
            ),config:$config);
            $this->assertNull($request->query('name'));
            $this->assertNull($request->post('name'));
            $this->assertNull($request->cookie('name'));
            $this->assertSame('fromjson',$request->input('name'));
        }
    }

    /**
     * 构造请求 DTO 装配器
     *
     * @access private
     * @return RequestDtoHydrator
     */
    private function hydrator(): RequestDtoHydrator {
        return new RequestDtoHydrator(
            new HttpRequest(array('server'=>array())),
            new ArgumentResolver(),
            new ContainerMetadata(new ReflectionCache()),
            new ReflectionCache()
        );
    }

}
