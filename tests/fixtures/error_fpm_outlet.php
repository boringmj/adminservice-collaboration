<?php

/**
 * FPM 错误出口夹具
 *
 * - 参数 1: 请求方法(GET / HEAD)
 * - 参数 2: 异常类型(html500 / notfound)
 * - 记录错误出口写入的状态码与响应头, 供测试断言正文与头行为
 */

require dirname(__DIR__,2).'/vendor/autoload.php';

use AdminService\Config\Repository;
use AdminService\Container;
use AdminService\Error;
use AdminService\Http\HttpException;
use AdminService\Http\NotFoundException;
use AdminService\HttpRequest;
use Tests\Fixtures\LogStub;

use base\ConfigInterface;
use base\LogInterface;
use base\Request;
use base\Response as BaseResponse;
use base\View;

/**
 * 记录响应状态与响应头的假响应
 *
 * - 预置处理链此前写入的 Content-Type, 验证错误页会覆盖它
 * - `html()` 只记录内容类型属性, 不直接写 Header, 与真实 Response 行为一致
 */
final class OutletResponse {

    /**
     * 状态码
     * @var int
     */
    public int $status=200;

    /**
     * 写入的响应头
     * @var array<string,string>
     */
    public array $headers=array('content-type'=>'application/json');

    /**
     * 内容类型属性
     * @var string
     */
    public string $content_type='*/*';

    public function status(?int $code=null): int {
        if($code!==null)
            $this->status=$code;
        return $this->status;
    }

    public function contentType(?string $type=null): string {
        if($type!==null)
            $this->content_type=$type;
        return $this->content_type;
    }

    public function headers(array $headers): void {
        foreach($headers as $name=>$value) {
            $values=is_array($value)?implode(', ',$value):(string)$value;
            $this->headers[strtolower((string)$name)]=$values;
        }
    }

    public function html(mixed $content=null): mixed {
        $this->content_type='text/html';
        return $content;
    }

    public function header(string $name,string|array|null $value=null): string {
        if(func_num_args()>1&&$value!==null) {
            $values=is_array($value)?implode(', ',$value):$value;
            $this->headers[strtolower($name)]=$values;
        }
        return $this->headers[strtolower($name)]??'';
    }

    public function clearStream(): void {
    }

    public function sendHeaders(): void {
        echo '|STATUS|'.$this->status."\n";
        foreach($this->headers as $name=>$value)
            echo '|H|'.$name.'='.$value."\n";
    }

}

/**
 * 固定输出错误页标记的假视图
 */
final class OutletView {

    public function init(string $template_path,array $data=array()): void {
    }

    public function initWithContent(string $template_content,array $data=array()): void {
    }

    public function render(): string {
        return '|PAGE|';
    }

}

$method=$argv[1]??'GET';
$kind=$argv[2]??'html500';
$container=new Container();
$container->instance(ConfigInterface::class,new Repository(array(
    'app'=>array('debug'=>false)
)));
$container->instance(Request::class,new HttpRequest(array(
    'server'=>array('REQUEST_METHOD'=>$method)
)));
$container->instance(BaseResponse::class,new OutletResponse());
$container->instance(View::class,new OutletView());
$container->instance(LogInterface::class,new LogStub());

Error::reset();
Error::setContainer($container);
Error::register(null,true);
Error::beginRequest($container);
$exception=$kind==='notfound'
    ?new NotFoundException('missing record',array('Retry-After'=>'30'))
    :new HttpException('server boom',500,array('X-Test'=>'1'));
Error::handleException($exception);
echo '|DONE|';
