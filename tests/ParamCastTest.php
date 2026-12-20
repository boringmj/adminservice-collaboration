<?php

namespace Tests;

use PHPUnit\Framework\TestCase;

use AdminService\App;
use AdminService\Exception;

use Tests\Fixtures\ConcreteService;
use Tests\Fixtures\ServiceInterface;

use function array_sum;

/**
 * 标量参数静默转换目标类
 */
final class ParamCastTarget {

    public function toInt(int $x): int {
        return $x;
    }

    public function toFloat(float $x): float {
        return $x;
    }

    public function toString(string $x): string {
        return $x;
    }

    public function toBool(bool $x): bool {
        return $x;
    }

    public function sum(int ...$nums): int {
        return array_sum($nums);
    }

    public function withDefault(int $x=7): int {
        return $x;
    }

    public function union(int|string $x): int|string {
        return $x;
    }

    public function unionIntFloat(int|float $x): int|float {
        return $x;
    }

    public function unionFloatString(float|string $x): float|string {
        return $x;
    }

    public function unionIntFloatString(int|float|string $x): int|float|string {
        return $x;
    }

    public function takeService(ServiceInterface $service): ServiceInterface {
        return $service;
    }

    public function takeIterable(iterable $value): string {
        return get_debug_type($value);
    }

    public function takeFalse(false $value): bool {
        return $value;
    }

    public function takeTrue(true $value): bool {
        return $value;
    }

    public function takeStringable(string $value): string {
        return $value;
    }

}

/**
 * self/parent 类型测试父类
 */
class ParamCastParent {
}

/**
 * self/parent 类型测试目标
 */
class ParamCastRelativeTarget extends ParamCastParent {

    public function takeSelf(self $value): string {
        return $value::class;
    }

    public function takeParent(parent $value): string {
        return $value::class;
    }

}

/**
 * Stringable 弱转换测试值
 */
class ParamCastStringable {

    public function __toString(): string {
        return 'stringable';
    }

}

/**
 * 测试容器标量参数静默转换开关(param_cast)
 *
 * 反射调用默认为严格类型,开启 param_cast 后通过 castParam 对齐 PHP 弱类型行为,
 * 关闭后参数类型不匹配将抛出异常
 */
class ParamCastTest extends TestCase {

    /**
     * 类初始化前执行
     * @return void
     */
    public static function setUpBeforeClass(): void {
        load_test_config();
        App::init();
    }

    /**
     * 每个用例前确保开关为开启状态
     * @return void
     */
    protected function setUp(): void {
        App::setParamCast(true);
    }

    /**
     * 每个用例后恢复默认,避免影响其他测试类(容器为静态状态)
     * @return void
     */
    protected function tearDown(): void {
        App::setParamCast(true);
    }

    /**
     * 测试默认开启静默转换
     * @return void
     */
    public function testCastParamDefaultEnabled(): void {
        $this->assertTrue(App::getParamCast());
    }

    /**
     * 测试开关存取
     * @return void
     */
    public function testSetParamCastRoundTrip(): void {
        App::setParamCast(false);
        $this->assertFalse(App::getParamCast());
        App::setParamCast(true);
        $this->assertTrue(App::getParamCast());
    }

    /**
     * 测试数字字符串转 int(按参数名匹配)
     * @return void
     */
    public function testDigitStringToInt(): void {
        $target=new ParamCastTarget();
        $this->assertSame(2,App::exec_class_function($target,'toInt',array(
            'x'=>'2'
        )));
    }

    /**
     * 测试数字字符串转 int(按顺位参数匹配)
     * @return void
     */
    public function testDigitStringToIntPositional(): void {
        $target=new ParamCastTarget();
        $this->assertSame(2,App::exec_class_function($target,'toInt',array(0=>'2')));
    }

    /**
     * 测试换页符数值空白遵循 PHP 数值字符串规则
     * @return void
     */
    public function testFormFeedNumericWhitespaceToInt(): void {
        $target=new ParamCastTarget();
        $this->assertSame(5,App::exec_class_function($target,'toInt',array('x'=>"\f5")));
        $this->assertSame(5,App::exec_class_function($target,'unionIntFloat',array('x'=>"\f5")));
    }

    /**
     * 测试 NUL 填充不视为数值空白
     * @return void
     */
    public function testNullByteIsNotNumericWhitespace(): void {
        $target=new ParamCastTarget();
        $this->expectException(Exception::class);
        App::exec_class_function($target,'toInt',array('x'=>"5\0"));
    }

    /**
     * 测试越界整数字符串不被夹取为 int
     *
     * @access public
     * @return void
     */
    public function testIntOutOfRangeStringIsRejected(): void {
        $target=new ParamCastTarget();
        foreach(array((string)PHP_INT_MAX.'0','-'.(string)PHP_INT_MAX.'0') as $value) {
            try {
                App::exec_class_function($target,'toInt',array('x'=>$value));
                $this->fail('应当拒绝越界整数: '.$value);
            } catch(Exception $e) {
                $this->assertInstanceOf(Exception::class,$e);
            }
        }
    }

    /**
     * 测试指数形式的越界数字字符串同样被拒绝
     *
     * @access public
     * @return void
     */
    public function testIntExponentialOutOfRangeStringIsRejected(): void {
        $target=new ParamCastTarget();
        foreach(array('1e400','9.3e18') as $value) {
            try {
                App::exec_class_function($target,'toInt',array('x'=>$value));
                $this->fail('应当拒绝越界整数: '.$value);
            } catch(Exception $e) {
                $this->assertInstanceOf(Exception::class,$e);
            }
        }
        $this->assertSame(1000,App::exec_class_function($target,'toInt',array(
            'x'=>'1e3'
        )));
    }

    /**
     * 测试越界浮点值不被夹取为 int
     *
     * @access public
     * @return void
     */
    public function testIntOutOfRangeFloatIsRejected(): void {
        $target=new ParamCastTarget();
        foreach(array(9.3e18,-9.3e18,INF) as $value) {
            try {
                App::exec_class_function($target,'toInt',array('x'=>$value));
                $this->fail('应当拒绝越界整数');
            } catch(Exception $e) {
                $this->assertInstanceOf(Exception::class,$e);
            }
        }
    }

    /**
     * 测试 int|float 联合类型的越界整数字符串转 float
     *
     * @access public
     * @return void
     */
    public function testIntFloatUnionOutOfRangeStringBecomesFloat(): void {
        $target=new ParamCastTarget();
        $value=(string)PHP_INT_MAX.'0';
        $this->assertSame((float)$value,App::exec_class_function($target,'unionIntFloat',array(
            'x'=>$value
        )));
    }

    /**
     * 测试 int|float 联合类型优先保持 PHP 弱类型语义
     *
     * - 整数字符串应转 int
     * - 小数字符串应转 float, 不能被先命中的 int 分支截断
     *
     * @return void
     */
    public function testNumericStringToIntFloatUnion(): void {
        $target=new ParamCastTarget();
        $this->assertSame(1.5,App::exec_class_function($target,'unionIntFloat',array(
            'x'=>'1.5'
        )));
        $this->assertSame(1,App::exec_class_function($target,'unionIntFloat',array(
            'x'=>'1'
        )));
        $this->assertSame(1000.0,App::exec_class_function($target,'unionIntFloat',array(
            'x'=>'1e3'
        )));
    }

    /**
     * 测试数字字符串转 float
     * @return void
     */
    public function testFloatStringToFloat(): void {
        $target=new ParamCastTarget();
        $this->assertEquals(3.14,App::exec_class_function($target,'toFloat',array(
            'x'=>'3.14'
        )));
    }

    /**
     * 测试 int 转 string
     * @return void
     */
    public function testIntToString(): void {
        $target=new ParamCastTarget();
        $this->assertSame('123', App::exec_class_function($target,'toString',array(
            'x'=>123
        )));
    }

    /**
     * 测试字符串转 bool('0'为false,'1'为true)
     * @return void
     */
    public function testStringToBool(): void {
        $target=new ParamCastTarget();
        $this->assertFalse(App::exec_class_function($target,'toBool',array(
            'x'=>'0'
        )));
        $this->assertTrue(App::exec_class_function($target,'toBool',array(
            'x'=>'1'
        )));
    }

    /**
     * 测试 float 转 int 的截断行为(对齐 PHP 弱类型)
     * @return void
     */
    public function testFloatToIntTruncation(): void {
        $target=new ParamCastTarget();
        $this->assertSame(3,App::exec_class_function($target,'toInt',array(
            'x'=>3.9
        )));
    }

    /**
     * 测试 int 转 float
     * @return void
     */
    public function testIntToFloat(): void {
        $target=new ParamCastTarget();
        $this->assertSame(3.0,App::exec_class_function($target,'toFloat',array(
            'x'=>3
        )));
    }

    /**
     * 测试可变参数(int ...$nums)也执行静默转换
     * @return void
     */
    public function testDigitStringToVariadicInt(): void {
        $target=new ParamCastTarget();
        $this->assertSame(6,App::exec_class_function($target,'sum',array(
            0=>'1',1=>'2',2=>'3'
        )));
    }

    /**
     * 测试关闭静默转换后可变参数类型不匹配抛出异常
     * @return void
     */
    public function testStrictModeRejectsVariadicMismatch(): void {
        App::setParamCast(false);
        $target=new ParamCastTarget();
        $this->expectException(Exception::class);
        App::exec_class_function($target,'sum',array(0=>'1',1=>'2'));
    }

    /**
     * 测试关闭静默转换后类型不匹配抛出异常
     * @return void
     */
    public function testStrictModeRejectsTypeMismatch(): void {
        App::setParamCast(false);
        $target=new ParamCastTarget();
        $this->expectException(Exception::class);
        App::exec_class_function($target,'toInt',array('x'=>'2'));
    }

    /**
     * 测试关闭静默转换后正确的类型仍可正常调用
     * @return void
     */
    public function testStrictModeAcceptsCorrectType(): void {
        App::setParamCast(false);
        $target=new ParamCastTarget();
        $this->assertSame(2,App::exec_class_function($target,'toInt',array('x'=>2)));
        $this->assertSame('abc', App::exec_class_function($target,'toString',array(
            'x'=>'abc'
        )));
    }

    /**
     * 测试关闭静默转换后所有标量方向均被严格拒绝
     * @return void
     */
    public function testStrictModeRejectsAllScalarDirections(): void {
        App::setParamCast(false);
        $target=new ParamCastTarget();
        $cases=array(
            array($target,'toInt',array('x'=>1.5)),
            array($target,'toFloat',array('x'=>1)),
            array($target,'toString',array('x'=>123)),
            array($target,'toBool',array('x'=>1))
        );
        foreach($cases as $case) {
            try {
                App::exec_class_function($case[0],$case[1],$case[2]);
                $this->fail('期望抛出 Exception,但调用成功: '.$case[1]);
            } catch(Exception $e) {
                $this->assertInstanceOf(Exception::class,$e);
            }
        }
    }

    /**
     * 测试对象实参按接口类型校验(接口不是 class_exists 的范畴)
     *
     * - 旧实现用 `class_exists()` 过滤类型, 接口永远不匹配, 传入的对象会被忽略后重新注入
     *
     * @return void
     */
    public function testInterfaceTypedArgumentKeepsProvidedObject(): void {
        $target=new ParamCastTarget();
        $service=new ConcreteService();
        $this->assertSame($service,App::exec_class_function($target,'takeService',array($service)));
    }

    /**
     * 测试显式具名实参类型不符时不再静默落默认值
     *
     * @return void
     */
    public function testInvalidNamedArgumentDoesNotFallBackToDefault(): void {
        $target=new ParamCastTarget();
        $this->expectException(Exception::class);
        App::exec_class_function($target,'withDefault',array('x'=>'not-an-int'));
    }

    /**
     * 测试显式顺位实参类型不符时同样直接报错
     *
     * @return void
     */
    public function testInvalidPositionalArgumentDoesNotFallBackToDefault(): void {
        $target=new ParamCastTarget();
        $this->expectException(Exception::class);
        App::exec_class_function($target,'withDefault',array(0=>'not-an-int'));
    }

    /**
     * 测试联合类型保留值原本的类型
     *
     * - `int|string` 收到 `"5"` 时它已经是合法的 string, 不能因为 `integer` 也在类型列表里就强转
     *
     * @return void
     */
    public function testUnionTypeKeepsOriginalValueType(): void {
        $target=new ParamCastTarget();
        $this->assertSame('5',App::exec_class_function($target,'union',array('x'=>'5')));
        $this->assertSame(5,App::exec_class_function($target,'union',array('x'=>5)));
    }

    /**
     * 测试 `int|string` 按 PHP 联合类型偏好顺序转换
     *
     * - 无精确匹配时先尝试 int, 超出 int 表示范围再回落 string
     *
     * @access public
     * @return void
     */
    public function testIntStringUnionPrefersInt(): void {
        $target=new ParamCastTarget();
        $this->assertSame(3,App::exec_class_function($target,'union',array('x'=>3.7)));
        $this->assertSame(1,App::exec_class_function($target,'union',array('x'=>true)));
        $this->assertSame(0,App::exec_class_function($target,'union',array('x'=>false)));
        $this->assertSame('1.0E+100',App::exec_class_function($target,'union',array('x'=>1e100)));
        $this->assertSame('INF',App::exec_class_function($target,'union',array('x'=>INF)));
    }

    /**
     * 测试 `float|string` 按 PHP 联合类型偏好顺序转换
     *
     * - 无精确匹配时先尝试 float, 再回落 string
     *
     * @access public
     * @return void
     */
    public function testFloatStringUnionPrefersFloat(): void {
        $target=new ParamCastTarget();
        $this->assertSame(5.0,App::exec_class_function($target,'unionFloatString',array('x'=>5)));
        $this->assertSame(1.0,App::exec_class_function($target,'unionFloatString',array('x'=>true)));
        $this->assertSame('5',App::exec_class_function($target,'unionFloatString',array('x'=>'5')));
    }

    /**
     * 测试 `int|float|string` 按 PHP 联合类型偏好顺序转换
     *
     * @access public
     * @return void
     */
    public function testIntFloatStringUnionPrefersInt(): void {
        $target=new ParamCastTarget();
        $this->assertSame(1,App::exec_class_function($target,'unionIntFloatString',array('x'=>true)));
        $this->assertSame(1.5,App::exec_class_function($target,'unionIntFloatString',array('x'=>1.5)));
    }

    /**
     * 测试: iterable 接受数组与 Traversable
     *
     * @return void
     */
    public function testIterableType(): void {
        $target=new ParamCastTarget();
        $this->assertSame('array',App::exec_class_function($target,'takeIterable',array('value'=>array(1,2))));
        $this->assertSame(
            \ArrayIterator::class,
            App::exec_class_function($target,'takeIterable',array('value'=>new \ArrayIterator(array(1,2))))
        );
    }

    /**
     * 测试: false / true 字面量类型精确匹配
     *
     * @return void
     */
    public function testLiteralBooleanTypes(): void {
        $target=new ParamCastTarget();
        $this->assertFalse(App::exec_class_function($target,'takeFalse',array('value'=>false)));
        $this->assertTrue(App::exec_class_function($target,'takeTrue',array('value'=>true)));
    }

    /**
     * 测试: self / parent 相对类型按声明类解析
     *
     * @return void
     */
    public function testRelativeTypes(): void {
        $target=new ParamCastRelativeTarget();
        $this->assertSame(
            ParamCastRelativeTarget::class,
            App::exec_class_function($target,'takeSelf',array('value'=>$target))
        );
        $this->assertSame(
            ParamCastParent::class,
            App::exec_class_function($target,'takeParent',array('value'=>new ParamCastParent()))
        );
    }

    /**
     * 测试: Stringable 到 string 的弱转换
     *
     * @return void
     */
    public function testStringableToString(): void {
        $target=new ParamCastTarget();
        $this->assertSame(
            'stringable',
            App::exec_class_function($target,'takeStringable',array('value'=>new ParamCastStringable()))
        );
    }

}
