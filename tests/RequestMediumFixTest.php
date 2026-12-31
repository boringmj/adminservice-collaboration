<?php

namespace Tests;

use PHPUnit\Framework\TestCase;

use AdminService\ArgumentResolver;
use AdminService\Container;
use AdminService\ContainerMetadata;
use AdminService\Dto\ArrayInput;
use AdminService\Dto\RequestDtoHydrator;
use AdminService\Exception;
use AdminService\FormValidator;
use AdminService\Http\ValidationException;
use AdminService\HttpRequest;
use AdminService\ReflectionCache;
use AdminService\UploadFile;
use AdminService\UploadFiles;
use base\AbstractUploadFile;
use base\Dto\RequestDtoInterface;
use Tests\Fixtures\NotAnUploadFile;

use function file_put_contents;
use function is_file;
use function sys_get_temp_dir;
use function tempnam;
use function uniqid;
use function unlink;

/**
 * 多 BackedEnum 联合类型 DTO 测试用枚举
 */
enum MediumRequestAlpha: string {

    case Open='open';
    case Closed='closed';

}

/**
 * 多 BackedEnum 联合类型测试用整数枚举
 */
enum MediumRequestBeta: int {

    case Low=1;
    case High=2;

}

/**
 * 两个 BackedEnum 组成的联合类型 DTO
 */
final class MediumRequestEnumDto implements RequestDtoInterface {

    /**
     * 构造方法
     *
     * @access public
     * @param MediumRequestAlpha|MediumRequestBeta $value 枚举值
     */
    public function __construct(
        public MediumRequestAlpha|MediumRequestBeta $value=MediumRequestAlpha::Open
    ) {
    }

}

/**
 * 多个 BackedEnum 与字符串联合的 DTO
 */
final class MediumRequestEnumFallbackDto implements RequestDtoInterface {

    /**
     * 构造方法
     *
     * @access public
     * @param MediumRequestAlpha|MediumRequestBeta|string $value 枚举或字符串
     */
    public function __construct(
        public MediumRequestAlpha|MediumRequestBeta|string $value=''
    ) {
    }

}

/**
 * 请求/DTO/校验/上传中风险修复回归
 */
class RequestMediumFixTest extends TestCase {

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
     * 测试: 联合类型中的每个 BackedEnum 都参与转换
     *
     * @access public
     * @return void
     */
    public function testUnionOfMultipleBackedEnumsTriesEveryBranch(): void {
        $hydrator=$this->hydrator();
        $result=$hydrator->hydrate(
            MediumRequestEnumDto::class,
            new ArrayInput(array('value'=>'closed'))
        );
        $this->assertSame(MediumRequestAlpha::Closed,$result->value);

        $result=$hydrator->hydrate(
            MediumRequestEnumDto::class,
            new ArrayInput(array('value'=>'2'))
        );
        $this->assertSame(MediumRequestBeta::High,$result->value);

        $result=$hydrator->hydrate(
            MediumRequestEnumDto::class,
            new ArrayInput(array('value'=>1))
        );
        $this->assertSame(MediumRequestBeta::Low,$result->value);
    }

    /**
     * 测试: 多枚举联合仍回落到标量分支
     *
     * @access public
     * @return void
     */
    public function testUnionOfMultipleBackedEnumsStillFallsBackToScalar(): void {
        $result=$this->hydrator()->hydrate(
            MediumRequestEnumFallbackDto::class,
            new ArrayInput(array('value'=>'plain'))
        );
        $this->assertSame('plain',$result->value);
    }

    /**
     * 测试: 多枚举联合的失败消息列出全部枚举允许值
     *
     * @access public
     * @return void
     */
    public function testUnionOfMultipleBackedEnumsErrorListsAllAllowedValues(): void {
        $exception=$this->captureThrowable(function(): void {
            $this->hydrator()->hydrate(
                MediumRequestEnumDto::class,
                new ArrayInput(array('value'=>'nope'))
            );
        });
        $this->assertInstanceOf(ValidationException::class,$exception);
        $message=$exception->errors()['value'][0];
        $this->assertStringContainsString('open, closed',$message);
        $this->assertStringContainsString('1, 2',$message);
        $this->assertStringContainsString('MediumRequestAlpha',$message);
        $this->assertStringContainsString('MediumRequestBeta',$message);
    }

    /**
     * 测试: UploadFiles 各类错误均满足上传异常契约且保留原消息与数据
     *
     * @access public
     * @return void
     */
    public function testUploadFilesErrorsImplementUploadExceptionContract(): void {
        $source=$this->tempFile('xx');

        $this->assertUploadException(function() use ($source): void {
            new UploadFiles(sys_get_temp_dir(),array(
                'name'=>'big.txt',
                'type'=>'text/plain',
                'size'=>2,
                'tmp_name'=>$source,
                'error'=>UPLOAD_ERR_OK
            ),array('max_size'=>1),null,true);
        },'Uploaded file size exceeded');

        $this->assertUploadException(function(): void {
            new UploadFiles(sys_get_temp_dir(),array(
                'name'=>'err.txt',
                'type'=>'text/plain',
                'size'=>0,
                'tmp_name'=>'',
                'error'=>UPLOAD_ERR_INI_SIZE
            ));
        },'Invalid file upload',array('index','error'));

        $this->assertUploadException(function() use ($source): void {
            new UploadFiles(sys_get_temp_dir(),array(
                'name'=>'plain.txt',
                'type'=>'text/plain',
                'size'=>2,
                'tmp_name'=>$source,
                'error'=>UPLOAD_ERR_OK
            ));
        },'Uploaded file is not a SAPI upload.',array('index','tmp_name'));

        $missing=sys_get_temp_dir().'/medium_request_missing_'.uniqid().'.txt';
        $this->assertUploadException(function() use ($missing): void {
            new UploadFiles(sys_get_temp_dir(),array(
                'name'=>'gone.txt',
                'type'=>'text/plain',
                'size'=>1,
                'tmp_name'=>$missing,
                'error'=>UPLOAD_ERR_OK
            ),array(),null,true);
        },'Uploaded temporary file is missing.',array('index','tmp_name'));
    }

    /**
     * 测试: UploadFiles 绑定返回类型错误满足上传异常契约
     *
     * @access public
     * @return void
     */
    public function testUploadFilesBindingErrorImplementsUploadExceptionContract(): void {
        $source=$this->tempFile('x');
        $container=new Container();
        $container->bind(UploadFile::class,NotAnUploadFile::class);
        $message='Upload file binding must return '.AbstractUploadFile::class.', got '.NotAnUploadFile::class.'.';
        $this->assertUploadException(function() use ($source,$container): void {
            new UploadFiles(sys_get_temp_dir(),array(
                'name'=>'wrong.txt',
                'type'=>'text/plain',
                'size'=>1,
                'tmp_name'=>$source,
                'error'=>UPLOAD_ERR_OK
            ),array(),$container,true);
        },$message);
    }

    /**
     * 测试: integer 规则与 numeric 规则一样拒绝布尔值
     *
     * @access public
     * @return void
     */
    public function testIntegerRuleRejectsBooleansLikeNumeric(): void {
        foreach(array(true,false) as $value) {
            foreach(array('integer','numeric') as $rule) {
                $validator=new FormValidator(
                    array('field'=>$value),
                    array('field'=>$rule)
                );
                $this->assertFalse($validator->validate(),$rule.' 应拒绝布尔值');
                $this->assertArrayHasKey('field',$validator->getErrors());
            }
        }
    }

    /**
     * 测试: integer 规则继续接受整数与整数字符串
     *
     * @access public
     * @return void
     */
    public function testIntegerRuleStillAcceptsIntegers(): void {
        foreach(array(0,'0',1,-2,'42') as $value) {
            $validator=new FormValidator(
                array('field'=>$value),
                array('field'=>'integer')
            );
            $this->assertTrue($validator->validate());
        }
    }

    /**
     * 断言回调抛出满足上传异常契约的异常
     *
     * @access private
     * @param callable():void $callback 触发异常的回调
     * @param string $message 期望消息
     * @param array<string> $data_keys 期望保留的额外数据键
     * @return void
     */
    private function assertUploadException(callable $callback,string $message,array $data_keys=array()): void {
        $exception=$this->captureThrowable($callback);
        $this->assertInstanceOf(\base\UploadExceptionInterface::class,$exception,$message);
        $this->assertInstanceOf(Exception::class,$exception,$message);
        $this->assertSame($message,$exception->getMessage());
        $this->assertSame(0,$exception->getCode());
        foreach($data_keys as $key)
            $this->assertArrayHasKey($key,$exception->getData());
    }

    /**
     * 执行回调并返回其抛出的异常
     *
     * @access private
     * @param callable():void $callback 待执行回调
     * @return \Throwable
     */
    private function captureThrowable(callable $callback): \Throwable {
        try {
            $callback();
        } catch(\Throwable $e) {
            return $e;
        }
        $this->fail('应当抛出异常');
    }

    /**
     * 创建临时文件
     *
     * @access private
     * @param string $content 文件内容
     * @return string
     */
    private function tempFile(string $content): string {
        $path=tempnam(sys_get_temp_dir(),'medium_request_');
        file_put_contents($path,$content);
        $this->temp_files[]=$path;
        return $path;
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
