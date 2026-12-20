<?php

namespace Tests\Fixtures;

use base\Dto\RequestDtoInterface;

/**
 * 构造函数参数没有对应属性的子 DTO
 */
final class NestedPlainChildDto implements RequestDtoInterface {

    /**
     * 构造方法
     *
     * @access public
     * @param string $x 值
     */
    public function __construct(
        string $x
    ) {
    }

}
