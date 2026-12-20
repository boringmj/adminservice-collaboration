<?php

namespace Tests\Fixtures;

use base\Dto\ResponseDtoInterface;
use base\Dto\ResponseDtoModelInterface;
use base\Dto\ResponseDtoModelTrait;
use base\Dto\ResponseDtoTrait;

/**
 * 联合类型标量偏好顺序的响应 DTO 用例
 */
final class ModelBindingPreferenceResponseDto implements ResponseDtoInterface,ResponseDtoModelInterface {

    use ResponseDtoTrait;
    use ResponseDtoModelTrait;

    /**
     * 构造方法
     *
     * @access public
     * @param string|float $number 数值
     * @param int|string $flag 标记
     */
    public function __construct(
        private string|float $number,
        private int|string $flag
    ) {
    }

    /**
     * 转为可编码的数组
     *
     * @access public
     * @return array<string,mixed>
     */
    public function toArray(): array {
        return array(
            'number'=>$this->number,
            'flag'=>$this->flag
        );
    }

}
