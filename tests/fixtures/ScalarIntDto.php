<?php

namespace Tests\Fixtures;

use base\Dto\RequestDtoInterface;

/**
 * 含标量整数字段的 DTO
 */
final class ScalarIntDto implements RequestDtoInterface {

    /**
     * 构造方法
     *
     * @access public
     * @param int $page 页码
     */
    public function __construct(
        public int $page=1
    ) {
    }

}
