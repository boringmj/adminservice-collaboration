<?php

namespace Tests\Fixtures;

use base\ResponseDtoInterface;
use base\ResponseDtoModelInterface;
use base\ResponseDtoModelTrait;
use base\ResponseDtoTrait;

/**
 * 必填 mixed 字段响应 DTO 用例
 */
final class ModelBindingRequiredMixedResponseDto implements ResponseDtoInterface,ResponseDtoModelInterface {

    use ResponseDtoTrait;
    use ResponseDtoModelTrait;

    /**
     * 构造方法
     *
     * @access public
     * @param mixed $payload 任意值
     */
    public function __construct(
        private mixed $payload
    ) {
    }

    /**
     * 转为可编码的数组
     *
     * @access public
     * @return array<string,mixed>
     */
    public function toArray(): array {
        return array('payload'=>$this->payload);
    }

}
