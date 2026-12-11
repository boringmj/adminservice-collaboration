<?php

namespace Tests;

use PHPUnit\Framework\TestCase;

use AdminService\App;
use AdminService\Exception;
use AdminService\Response;
use AdminService\ResponseProcessor\Http;
use AdminService\ResponseProcessor\Json;
use Tests\Fixtures\ResponseCycleDto;
use Tests\Fixtures\ResponseDto;
use Tests\Fixtures\ResponseNestedDto;

/**
 * 响应 DTO 渲染测试
 */
class ResponseDtoTest extends TestCase {

    /**
     * 类初始化前执行
     *
     * @access public
     * @return void
     */
    public static function setUpBeforeClass(): void {
        App::init();
    }

    /**
     * 测试: JSON 处理器使用 toArray() 的输出字段
     *
     * @access public
     * @return void
     */
    public function testJsonProcessorUsesToArray(): void {
        $response=new Response();
        $response->body(new ResponseDto());
        $processor=App::new(Json::class,response:$response,config:array('flag'=>JSON_UNESCAPED_UNICODE));
        $processor->handle();
        $this->assertSame('{"id":7,"name":"x"}',$response->rendered());
    }

    /**
     * 测试: HTML/纯文本处理器同样使用 toArray()
     *
     * @access public
     * @return void
     */
    public function testHttpProcessorUsesToArray(): void {
        $response=new Response();
        $response->body(new ResponseDto());
        $processor=App::new(Http::class,response:$response,config:array());
        $processor->handle();
        $this->assertSame('{"id":7,"name":"x"}',$response->rendered());
    }

    /**
     * 测试: 未实现契约的对象保持原有编码行为
     *
     * @access public
     * @return void
     */
    public function testObjectWithoutContractIsUnchanged(): void {
        $response=new Response();
        $response->body(new class {

            /**
             * 标识
             * @var int
             */
            public int $id=1;

            /**
             * 内部字段
             * @var string
             */
            public string $secret='hidden';

        });
        $processor=App::new(Json::class,response:$response,config:array('flag'=>0));
        $processor->handle();
        $this->assertSame('{"id":1,"secret":"hidden"}',$response->rendered());
    }

    /**
     * 测试: JSON 处理器递归序列化嵌套 DTO
     *
     * @access public
     * @return void
     */
    public function testJsonProcessorSerializesNestedDto(): void {
        $response=new Response();
        $response->body(new ResponseNestedDto(
            new ResponseDto(),
            array(new ResponseDto(8,'y'))
        ));
        $processor=App::new(Json::class,response:$response,config:array('flag'=>JSON_UNESCAPED_UNICODE));
        $processor->handle();
        $this->assertSame(
            '{"user":{"id":7,"name":"x"},"items":[{"id":8,"name":"y"}]}',
            $response->rendered()
        );
    }

    /**
     * 测试: HTTP 处理器递归序列化嵌套 DTO
     *
     * @access public
     * @return void
     */
    public function testHttpProcessorSerializesNestedDto(): void {
        $response=new Response();
        $response->body(new ResponseNestedDto(new ResponseDto()));
        $processor=App::new(Http::class,response:$response,config:array());
        $processor->handle();
        $this->assertSame(
            '{"user":{"id":7,"name":"x"},"items":[]}',
            $response->rendered()
        );
    }

    /**
     * 测试: 嵌套普通对象仍按公开属性编码
     *
     * @access public
     * @return void
     */
    public function testNestedPlainObjectKeepsPublicProperties(): void {
        $response=new Response();
        $response->body(new ResponseNestedDto(
            new ResponseDto(),
            array(new class {

                /**
                 * 标识
                 * @var int
                 */
                private int $id=1;

                /**
                 * 名称
                 * @var string
                 */
                public string $name='x';

            })
        ));
        $processor=App::new(Json::class,response:$response,config:array('flag'=>0));
        $processor->handle();
        $this->assertSame(
            '{"user":{"id":7,"name":"x"},"items":[{"name":"x"}]}',
            $response->rendered()
        );
    }

    /**
     * 测试: 循环引用由 json_encode 报错
     *
     * @access public
     * @return void
     */
    public function testCircularReferenceThrows(): void {
        $response=new Response();
        $response->body(new ResponseCycleDto());
        $processor=App::new(Json::class,response:$response,config:array('flag'=>0));
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('JSON 响应序列化失败');
        $processor->handle();
    }

}
