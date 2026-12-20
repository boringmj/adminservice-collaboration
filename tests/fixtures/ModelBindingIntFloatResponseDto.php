<?php

namespace Tests\Fixtures;

use base\ResponseDtoInterface;
use base\ResponseDtoModelInterface;
use base\ResponseDtoModelTrait;
use base\ResponseDtoTrait;

/**
 * int|float 联合类型响应 DTO 用例
 */
final class ModelBindingIntFloatResponseDto implements ResponseDtoInterface,ResponseDtoModelInterface {

    use ResponseDtoTrait;
    use ResponseDtoModelTrait;

    /**
     * 构造方法
     *
     * @access public
     * @param int|float $number 数值
     */
    public function __construct(
        private int|float $number
    ) {
    }

    /**
     * 转为可编码的数组
     *
     * @access public
     * @return array<string,mixed>
     */
    public function toArray(): array {
        return array('number'=>$this->number);
    }

}
