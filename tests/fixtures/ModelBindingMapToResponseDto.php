<?php

namespace Tests\Fixtures;

use base\Attribute\MapTo;
use base\Dto\ResponseDtoInterface;
use base\Dto\ResponseDtoModelInterface;
use base\Dto\ResponseDtoModelTrait;
use base\Dto\ResponseDtoTrait;

/**
 * 响应 DTO 误用 MapTo 的用例
 */
final class ModelBindingMapToResponseDto implements ResponseDtoInterface,ResponseDtoModelInterface {

    use ResponseDtoTrait;
    use ResponseDtoModelTrait;

    /**
     * 构造方法
     *
     * @access public
     * @param string $name 名称
     */
    public function __construct(
        #[MapTo('name')]
        private string $name=''
    ) {
    }

    /**
     * 转为可编码的数组
     *
     * @access public
     * @return array<string,mixed>
     */
    public function toArray(): array {
        return array('name'=>$this->name);
    }

}
