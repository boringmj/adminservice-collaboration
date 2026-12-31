<?php

namespace AdminService\Worker;

use function array_merge;
use function explode;
use function http_build_query;
use function is_array;
use function is_string;
use function parse_str;
use function parse_url;
use function rawurldecode;
use function strtoupper;

/**
 * 常驻 worker 请求
 *
 * - 与 SAPI 无关, 由驱动从协议请求构造
 * - `sources()` 输出 `HttpRequest` 可接受的输入源
 *
 * @access public
 * @package AdminService\Worker
 * @version 1.0.0
 */
final class WorkerRequest {

    /**
     * 构造方法
     *
     * @access public
     * @param string $method 请求方法
     * @param string $uri 请求 URI
     * @param array<string,mixed> $headers 请求头
     * @param array<string,mixed> $query 查询参数
     * @param array<string,mixed> $post 表单参数
     * @param array<string,mixed> $cookies Cookie
     * @param string $rawInput 原始请求体
     * @param array<string,mixed> $files 上传文件
     * @param array<string,mixed> $server Server 数据
     * @param string|null $queryString 原始查询串(null = 从 URI/参数推导)
     * @param bool $trusted_files 文件是否由驱动托管
     */
    public function __construct(
        private string $method,
        private string $uri,
        private array $headers=array(),
        private array $query=array(),
        private array $post=array(),
        private array $cookies=array(),
        private string $rawInput='',
        private array $files=array(),
        private array $server=array(),
        private ?string $queryString=null,
        private bool $trusted_files=false
    ) {
    }

    /**
     * 请求方法
     *
     * @access public
     * @return string
     */
    public function method(): string {
        return strtoupper($this->method)===''?'GET':strtoupper($this->method);
    }

    /**
     * 请求 URI(含查询串)
     *
     * @access public
     * @return string
     */
    public function uri(): string {
        $path=$this->pathPart();
        $query=$this->resolvedQueryString();
        return $query===''?$path:$path.'?'.$query;
    }

    /**
     * 取 URI 的路径部分
     *
     * @access private
     * @return string
     */
    private function pathPart(): string {
        $uri=$this->uri===''?'/':$this->uri;
        $path=explode('?',$uri,2)[0];
        return $path===''?'/':$path;
    }

    /**
     * 解析原始查询串
     *
     * - 显式传入的 queryString 优先; 否则由查询参数或 URI 自带的查询串推导
     *
     * @access private
     * @return string
     */
    private function resolvedQueryString(): string {
        if($this->queryString!==null)
            return $this->queryString;
        if($this->query!==array())
            return http_build_query($this->query);
        $url=parse_url($this->uri);
        if(is_array($url)&&isset($url['query']))
            return (string)$url['query'];
        return '';
    }

    /**
     * 按 PHP SAPI 规则解码 Cookie 值
     *
     * - 只做百分号解码, `+` 保持原样
     *
     * @access private
     * @param array<string,mixed> $cookies 原始 Cookie
     * @return array<string,mixed>
     */
    private static function decodeCookies(array $cookies): array {
        $decoded=array();
        foreach($cookies as $name=>$value) {
            if(is_string($value))
                $decoded[$name]=rawurldecode($value);
            elseif(is_array($value))
                $decoded[$name]=self::decodeCookies($value);
            else
                $decoded[$name]=$value;
        }
        return $decoded;
    }

    /**
     * 输入源
     *
     * @access public
     * @return array{
     *     server:array<string,mixed>,
     *     headers:array<string,mixed>,
     *     query:array<string,mixed>,
     *     post:array<string,mixed>,
     *     cookie:array<string,mixed>,
     *     rawInput:string,
     *     files:array<string,mixed>,
     *     trustedFiles:bool
     * }
     */
    public function sources(): array {
        $uri=$this->uri();
        $method=$this->method();
        $query_string=$this->resolvedQueryString();
        $query=$this->query;
        if($query===array()&&$query_string!=='')
            parse_str($query_string,$query);
        $server=array_merge($this->server,array(
            'REQUEST_URI'=>$uri,
            'REQUEST_METHOD'=>$method,
            'QUERY_STRING'=>$query_string
        ));
        if(!isset($server['SCRIPT_NAME']))
            $server['SCRIPT_NAME']='/index.php';
        if(!isset($server['PHP_SELF']))
            $server['PHP_SELF']='/index.php';
        return array(
            'server'=>$server,
            'headers'=>$this->headers,
            'query'=>$query,
            'post'=>$this->post,
            'cookie'=>self::decodeCookies($this->cookies),
            'rawInput'=>$this->rawInput,
            'files'=>$this->files,
            'trustedFiles'=>$this->trusted_files
        );
    }

}
