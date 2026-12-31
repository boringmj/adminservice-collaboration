<?php

namespace Tests;

use PHPUnit\Framework\TestCase;

use AdminService\Config\Env;
use AdminService\Config\Repository;
use AdminService\ContainerMetadata;
use AdminService\HttpRequest;
use AdminService\JsonInput;
use AdminService\ReflectionCache;
use base\Attribute\Source;
use base\Request;
use base\RequestSource;
use InvalidArgumentException;
use Tests\Fixtures\EnumSourceDto;

/**
 * 请求参数来源枚举测试
 *
 * - 枚举值与 `Request` 整数常量一致
 * - `#[Source]` 与配置 `request.default.param.input` 同时接受枚举与整数
 */
class RequestSourceTest extends TestCase {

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
     * 测试: 枚举值与原有整数常量一致, mask() 按位组合
     *
     * @access public
     * @return void
     */
    public function testEnumValuesAndMaskCombination(): void {
        $this->assertSame(Request::GET_PARAM,RequestSource::Get->value);
        $this->assertSame(Request::POST_PARAM,RequestSource::Post->value);
        $this->assertSame(Request::COOKIE_PARAM,RequestSource::Cookie->value);
        $this->assertSame(Request::ALL_PARAM,RequestSource::mask());
        $this->assertSame(Request::GET_PARAM,RequestSource::mask(RequestSource::Get));
        $this->assertSame(
            Request::GET_PARAM|Request::POST_PARAM,
            RequestSource::mask(RequestSource::Get,RequestSource::Post)
        );
        $this->assertSame(
            Request::GET_PARAM|Request::POST_PARAM|Request::COOKIE_PARAM,
            RequestSource::mask(RequestSource::Get,RequestSource::Post,RequestSource::Cookie)
        );
        $this->assertSame(RequestSource::Get,RequestSource::tryFromName('Get'));
        $this->assertSame(RequestSource::Post,RequestSource::tryFromName('post'));
        $this->assertSame(RequestSource::Cookie,RequestSource::tryFromName('COOKIE'));
        $this->assertNull(RequestSource::tryFromName('all'));
    }

    /**
     * 测试: Source 注解接受枚举与整数掩码, getMask() 返回整数
     *
     * @access public
     * @return void
     */
    public function testSourceAttributeAcceptsEnumAndIntegerMasks(): void {
        $this->assertSame(Request::ALL_PARAM,(new Source())->getMask());
        $this->assertSame(Request::GET_PARAM,(new Source(RequestSource::Get))->getMask());
        $this->assertSame(Request::POST_PARAM,(new Source(Request::POST_PARAM))->getMask());
        $this->assertSame(
            Request::GET_PARAM|Request::POST_PARAM,
            (new Source(RequestSource::Get->value|RequestSource::Post->value))->getMask()
        );
    }

    /**
     * 测试: Source 注解仍拒绝未定义位掩码
     *
     * @access public
     * @return void
     */
    public function testSourceAttributeRejectsUndefinedMaskBits(): void {
        foreach(array(-1,8) as $mask) {
            try {
                new Source($mask);
                $this->fail('未定义位掩码应被拒绝');
            } catch(InvalidArgumentException $e) {
                $this->assertStringContainsString('Source mask',$e->getMessage());
            }
        }
    }

    /**
     * 测试: DTO 元数据把枚举来源归一化为整数掩码
     *
     * @access public
     * @return void
     */
    public function testDtoMetadataReadsEnumSourceAttributes(): void {
        $metadata=new ContainerMetadata(new ReflectionCache());
        $this->assertSame(Request::GET_PARAM,$metadata->sourceMask(EnumSourceDto::class));
        $sources=array();
        foreach($metadata->constructorParams(EnumSourceDto::class) as $param)
            $sources[$param['name']]=$param['source']??null;
        $this->assertNull($sources['fromGet']);
        $this->assertSame(Request::POST_PARAM,$sources['fromPost']);
        $this->assertSame(Request::GET_PARAM|Request::POST_PARAM,$sources['fromBoth']);
    }

    /**
     * 测试: request.default.param.input 接受来源枚举并合并请求体字段
     *
     * @access public
     * @return void
     */
    public function testInputConfigAcceptsRequestSourceEnum(): void {
        foreach(array(
            array(RequestSource::Get,'query'),
            array(RequestSource::Post,'post'),
            array(RequestSource::Cookie,'cookie')
        ) as $case) {
            [$source,$reader]=$case;
            $config=new Repository(array('request'=>array('default'=>array(
                'input'=>array('application/json'=>JsonInput::class),
                'param'=>array('input'=>$source)
            ))));
            $request=new HttpRequest(array(
                'server'=>array('REQUEST_METHOD'=>'POST'),
                'headers'=>array('Content-Type'=>'application/json'),
                'rawInput'=>'{"name":"fromjson"}'
            ),config:$config);
            $this->assertSame('fromjson',$request->{$reader}('name'));
        }
    }

    /**
     * 测试: 枚举配置被 .env 路径键覆盖为来源名或数字字符串时仍生效
     *
     * @access public
     * @return void
     */
    public function testInputConfigEnumEnvOverrideAcceptsNameAndNumericString(): void {
        $configs=array('request'=>array('default'=>array(
            'input'=>array('application/json'=>JsonInput::class),
            'param'=>array('input'=>RequestSource::Post)
        )));
        foreach(array(
            array('Get','query'),
            array('1','query'),
            array('cookie','cookie')
        ) as $case) {
            [$override,$reader]=$case;
            $config=new Repository($configs,new Env('request.default.param.input='.$override));
            $request=new HttpRequest(array(
                'server'=>array('REQUEST_METHOD'=>'POST'),
                'headers'=>array('Content-Type'=>'application/json'),
                'rawInput'=>'{"name":"fromjson"}'
            ),config:$config);
            $this->assertSame('fromjson',$request->{$reader}('name'));
            foreach(array('query','post','cookie') as $other)
                if($other!==$reader)
                    $this->assertNull($request->{$other}('name'));
        }
        // 小数形式的字符串不应被截断为合法来源
        $config=new Repository($configs,new Env('request.default.param.input=1.5'));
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
