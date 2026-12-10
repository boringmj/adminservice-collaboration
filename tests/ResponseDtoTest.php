<?php

namespace Tests;

use PHPUnit\Framework\TestCase;

use AdminService\App;
use AdminService\Response;
use AdminService\ResponseProcessor\Http;
use AdminService\ResponseProcessor\Json;
use Tests\Fixtures\ResponseDto;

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

}
