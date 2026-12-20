<?php

namespace Tests\Fixtures;

use base\Dto\ResponseDtoInterface;
use base\Dto\ResponseDtoTrait;

/**
 * 循环引用的响应对象
 */
final class ResponseCycleDto implements ResponseDtoInterface {

    use ResponseDtoTrait;

    /**
     * 转为可编码的数组
     *
     * @access public
     * @return array<string,mixed>
     */
    public function toArray(): array {
        return array('self'=>$this);
    }

}
