<?php

namespace Tests\Fixtures;

use base\Dto\RequestDtoInterface;

/**
 * 可空嵌套 DTO 的父对象
 */
final class NestedNullableDto implements RequestDtoInterface {

    /**
     * 构造方法
     *
     * @access public
     * @param NestedUserDto|null $user 用户
     */
    public function __construct(
        public ?NestedUserDto $user=null
    ) {
    }

}
