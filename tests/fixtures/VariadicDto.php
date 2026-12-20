<?php

namespace Tests\Fixtures;

use base\Dto\RequestDtoInterface;

/**
 * 可变参数构造函数的 DTO
 */
final class VariadicDto implements RequestDtoInterface {

    /**
     * 构造方法
     *
     * @access public
     * @param string ...$tags 标签
     */
    public function __construct(
        string ...$tags
    ) {
    }

}
