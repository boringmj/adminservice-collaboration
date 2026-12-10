<?php

namespace AdminService\Http;

use base\HttpValidationExceptionInterface;

use function is_array;

/**
 * 422 请求数据校验失败
 *
 * - 错误出口在 JSON 正文中输出 `error.errors` 字段错误
 * - 消息取首个字段错误, 供纯文本正文使用
 */
final class ValidationException extends HttpException implements HttpValidationExceptionInterface {

    /**
     * 字段错误
     * @var array<string,list<string>>
     */
    private array $errors;

    /**
     * 构造方法
     *
     * @access public
     * @param string $message 消息(通常为首个字段错误)
     * @param array<string,string|array<string>> $errors 字段名 => 消息或消息列表
     * @param array<string,string|array<string>> $headers 响应头
     * @param int $error_code 错误码
     * @param array<mixed> $data 额外数据
     * @param \Throwable|null $previous 原始异常
     */
    public function __construct(
        string $message,
        array $errors,
        array $headers=array(),
        int $error_code=0,
        array $data=array(),
        ?\Throwable $previous=null
    ) {
        $normalized=array();
        foreach($errors as $field=>$messages) {
            $list=array();
            foreach(is_array($messages)?$messages:array($messages) as $item)
                $list[]=(string)$item;
            $normalized[(string)$field]=$list;
        }
        $this->errors=$normalized;
        parent::__construct($message,422,$headers,$error_code,$data,$previous);
    }

    /**
     * 获取字段错误
     *
     * @access public
     * @return array<string,list<string>> 字段名 => 消息列表
     */
    public function errors(): array {
        return $this->errors;
    }

}
