<?php

namespace Tests\Fixtures;

use base\Dto\ResponseDtoInterface;
use base\Dto\ResponseDtoModelInterface;
use base\Dto\ResponseDtoModelTrait;
use base\Dto\ResponseDtoTrait;

/**
 * 联合类型响应 DTO 用例
 */
final class ModelBindingUnionResponseDto implements ResponseDtoInterface,ResponseDtoModelInterface {

    use ResponseDtoTrait;
    use ResponseDtoModelTrait;

    /**
     * 构造方法
     *
     * @access public
     * @param int|string $value 联合类型值
     * @param BoundaryStatus|null $status 整数枚举
     */
    public function __construct(
        private int|string $value,
        private ?BoundaryStatus $status=null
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
            'value'=>$this->value,
            'status'=>$this->status?->value
        );
    }

}
