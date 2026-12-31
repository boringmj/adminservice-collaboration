<?php

namespace AdminService\common;

use AdminService\App;
use AdminService\Exception;

use function array_values;
use function call_user_func;
use function curl_close;
use function curl_error;
use function curl_exec;
use function curl_getinfo;
use function curl_init;
use function curl_setopt;
use function in_array;
use function is_array;
use function is_numeric;
use function is_string;
use function json_encode;
use function json_last_error_msg;
use function strcasecmp;
use function strlen;
use function strpos;
use function strstr;
use function strtolower;
use function strtoupper;
use function substr;
use function trim;

/**
 * http请求工具类
 *
 * - URL 原样交给 cURL, 不限制 scheme 或目标网段; 传入不可信地址前由调用方校验
 */
class HttpHelper {

    /**
     * 请求参数
     * @var array
     */
    protected array $request=array();

    /**
     * 响应参数
     * @var array
     */
    protected array $response=array(
        'status_code'=>0,
        'headers'=>array(),
        'body'=>'',
        'error'=>null
    );

    /**
     * HttpHelper constructor.
     *
     * @access public
     * @param string|null $url 请求地址
     * @param string|null $method 请求方法
     * @param array|null $headers 请求头
     * @param string|null $body 请求体
     * @param int $timeout 超时时间
     */
    public function __construct(
        ?string $url=null,
        ?string $method=null,
        ?array $headers=null,
        ?string $body=null,
        int $timeout=30
    ) {
        $this->setUrl($url??'');
        $this->setMethod($method??'GET');
        $this->setHeaders($headers??array());
        $this->setBody($body??'');
        $this->setTimeout($timeout);
        $this->request['disable_ssl_verify']=false;
        $this->response['stream']=array(
            'open'=>false,
            'callback'=>null
        );
    }

    /**
     * 设置请求地址
     * 
     * @access public
     * @param string $url 请求地址
     * @return self
     */
    public function setUrl(string $url): self {
        $this->request['url']=$url;
        return $this;
    }

    /**
     * 设置请求方法
     * 
     * @access public
     * @param string $method 请求方法
     * @return self
     */
    public function setMethod(string $method): self {
        $this->request['method']=$method;
        return $this;
    }

    /**
     * 设置请求头
     * 
     * @access public
     * @param array<string,mixed> $headers 请求头
     * @return self
     */
    public function setHeaders(array $headers): self {
        foreach($headers as $key=>$value)
            if(is_numeric($key))
                $this->request['headers'][]=$value;
            else
                $this->request['headers'][]="{$key}: {$value}";
        return $this;
    }

    /**
     * 设置请求体
     * 
     * @access public
     * @param string $body 请求体
     * @return self
     */
    public function setBody(string $body): self {
        $this->request['body']=$body;
        return $this;
    }

    /**
     * 设置超时时间
     * 
     * @access public
     * @param int $timeout 超时时间
     * @return self
     */
    public function setTimeout(int $timeout): self {
        $this->request['timeout']=$timeout;
        return $this;
    }

    /**
     * 设置流式请求(仅生效一次,请求完成后会自动关闭)
     * 
     * @access public
     * @param callable $callback 回调函数
     * @return self
     */
    public function setStream(callable $callback): self {
        $this->response['stream']['open']=true;
        $this->response['stream']['callback']=$callback;
        return $this;
    }

    /**
     * 禁用ssl验证
     * 
     * @access public
     * @param bool $disable 是否禁用
     * @return self
     */
    public function disableSslVerify(bool $disable=true): self {
        $this->request['disable_ssl_verify']=$disable;
        return $this;
    }

    /**
     * 执行请求
     *
     * @access public
     * @return self
     */
    public function execute(): self {
        $this->response['status_code']=0;
        $this->response['headers']=array();
        $this->response['body']='';
        $this->response['info']=array();
        $this->response['error']=null;
        $streamOpen=$this->response['stream']['open']??false;
        $callback=$this->response['stream']['callback']??null;
        $ch=curl_init();
        try {
            curl_setopt($ch,CURLOPT_URL,$this->request['url']);
            // 检查是否需要开启ssl
            if($this->request['disable_ssl_verify']??false) {
                curl_setopt($ch,CURLOPT_SSL_VERIFYPEER,false);
                curl_setopt($ch,CURLOPT_SSL_VERIFYHOST,false);
            }
            $method=strtoupper($this->request['method']??'GET');
            curl_setopt($ch,CURLOPT_CUSTOMREQUEST,$method);
            curl_setopt($ch,CURLOPT_HTTPHEADER,$this->dedupeHeaders($this->request['headers']??array()));
            $body=$this->request['body']??'';
            // POST 始终设置请求体; 其余可带体的方法仅在请求体非空时设置
            if($method=='POST'||($body!==''&&in_array($method,array('PUT','PATCH','DELETE'),true)))
                curl_setopt($ch,CURLOPT_POSTFIELDS,$body);
            curl_setopt($ch,CURLOPT_RETURNTRANSFER,true);
            curl_setopt($ch,CURLOPT_TIMEOUT,$this->request['timeout']??30);
            // 收集响应头行(与响应体分开, 不混入正文)
            $raw_headers=array();
            curl_setopt($ch,CURLOPT_HEADERFUNCTION,function($ch,string $line) use (&$raw_headers): int {
                $raw_headers[]=$line;
                return strlen($line);
            });
            // 判断是否为流式请求
            if($streamOpen) {
                curl_setopt($ch,CURLOPT_WRITEFUNCTION,function($ch,$data) use ($callback) {
                    // 执行回调函数
                    call_user_func($callback,$data);
                    return strlen($data);
                });
            }
            $response=curl_exec($ch);
            if($response===false)
                $this->response['error']=curl_error($ch);
            $this->response['status_code']=curl_getinfo($ch,CURLINFO_HTTP_CODE);
            $this->response['headers']=self::parseRawHeaders($raw_headers);
            $this->response['info']=curl_getinfo($ch);
            // 流式响应体已交给回调, curl_exec 返回 true, 不能写入响应体
            $this->response['body']=$streamOpen?'':(is_string($response)?$response:'');
            return $this;
        } catch(\Throwable $e) {
            $this->response['error']=$e->getMessage();
            throw $e;
        } finally {
            // 流式标记仅生效一次, 异常路径同样复位
            $this->response['stream']['open']=false;
            $this->response['stream']['callback']=null;
            curl_close($ch);
        }
    }

    /**
     * 解析响应头行
     *
     * - 状态行与空行跳过, 同名头后者覆盖前者
     *
     * @access private
     * @param array<string> $lines 响应头行
     * @return array<string,string> 头名 => 头值
     */
    private static function parseRawHeaders(array $lines): array {
        $headers=array();
        foreach($lines as $line) {
            $colon=strpos($line,':');
            if($colon===false)
                continue;
            $name=trim(substr($line,0,$colon));
            if($name==='')
                continue;
            $headers[$name]=trim(substr($line,$colon+1));
        }
        return $headers;
    }

    /**
     * 去除重复的请求头
     *
     * 按请求头名称(冒号前的部分,大小写不敏感)去重,后添加的覆盖先添加的
     * 无法解析名称的请求头(不含冒号)原样保留
     *
     * @access private
     * @param array<string,mixed> $headers 请求头数组
     * @return array
     */
    private function dedupeHeaders(array $headers): array {
        $result=array();
        foreach($headers as $header) {
            // 提取请求头名称(冒号前的部分)
            $name=strstr($header,':',true);
            // 无法解析名称的请求头原样保留
            if($name===false||trim($name)==='') {
                $result[]=$header;
                continue;
            }
            // 请求头名称大小写不敏感,后添加的覆盖先添加的
            $result[strtolower(trim($name))]=$header;
        }
        return array_values($result);
    }

    /**
     * 获取响应体
     * 
     * @access public
     * @return string
     */
    public function getBody(): string {
        return $this->response['body'];
    }

    /**
     * 获取响应状态码
     * 
     * @access public
     * @return int
     */
    public function getStatusCode(): int {
        return $this->response['status_code'];
    }

    /**
     * 获取响应头(头名 => 头值)
     *
     * @access public
     * @return array<string,string>
     */
    public function getHeaders(): array {
        return $this->response['headers'];
    }

    /**
     * 获取响应头中的某个值
     *
     * - 头名大小写不敏感; 未执行请求或无该头时返回空串
     *
     * @access public
     * @param string $key 响应头名
     * @return string
     */
    public function getHeader(string $key): string {
        foreach($this->response['headers'] as $name=>$value)
            if(strcasecmp($name,$key)===0)
                return $value;
        return '';
    }

    /**
     * 获取响应错误
     *
     * @access public
     * @return string|null
     */
    public function getError(): ?string {
        return $this->response['error'];
    }

    /**
     * 获取传输信息(curl_getinfo 结果)
     *
     * @access public
     * @return array
     */
    public function getInfo(): array {
        return $this->response['info']??array();
    }

    /**
     * 快速发起get请求
     * 
     * @access public
     * @param string $url 请求地址
     * @param array<string,mixed> $headers 请求头
     * @param int $timeout 超时时间
     * @param callable|null $error_callback 错误回调(支持的参数:code,body,headers,error)
     * @param bool $disable_ssl_verify 是否禁用ssl验证
     * @return string
     */
    public static function get(
        string $url,
        array $headers=array(),
        int $timeout=30,
        ?callable $error_callback=null,
        bool $disable_ssl_verify=false
    ): string {
        $response=App::new(
            HttpHelper::class,$url,'GET',$headers,null,$timeout
        )->disableSslVerify($disable_ssl_verify)->execute();
        if($response->getStatusCode()!=200&&$error_callback!=null) {
            App::exec_function($error_callback,array(
                'code'=>$response->getStatusCode(),
                'body'=>$response->getBody(),
                'headers'=>$response->getHeaders(),
                'error'=>$response->getError()
            ));
        }
        return $response->getBody();
    }

    /**
     * 快速发起post请求
     * 
     * @access public
     * @param string $url 请求地址
     * @param string|array $data 请求体(传入数组则会自动转为json字符串)
     * @param array<string,mixed> $headers 请求头
     * @param int $timeout 超时时间
     * @param callable|null $error_callback 错误回调(支持的参数:code,body,headers,error)
     * @param bool $disable_ssl_verify 是否禁用ssl验证
     * @return string
     */
    public static function post(
        string $url,
        string|array $data,
        array $headers=array(),
        int $timeout=30,
        ?callable $error_callback=null,
        bool $disable_ssl_verify=false
    ): string {
        if(is_array($data)) {
            $data=json_encode($data);
            if($data===false)
                throw new Exception('POST data cannot be encoded as JSON: '.json_last_error_msg().'.');
        }
        $response=App::new(
            HttpHelper::class,$url,'POST',$headers,$data,$timeout
        )->disableSslVerify($disable_ssl_verify)->execute();
        if($response->getStatusCode()!=200&&$error_callback!=null) {
            App::exec_function($error_callback,array(
                'code'=>$response->getStatusCode(),
                'body'=>$response->getBody(),
                'headers'=>$response->getHeaders(),
                'error'=>$response->getError()
            ));
        }
        return $response->getBody();
    }

}