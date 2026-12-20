<?php

namespace Tests\Fixtures;

use base\Dto\RequestDtoInterface;

/**
 * 嵌套 DTO 必填的父对象
 */
final class NestedRequiredDto implements RequestDtoInterface {

    /**
     * 构造方法
     *
     * @access public
     * @param NestedUserDto $user 用户
     */
    public function __construct(
        public NestedUserDto $user
    ) {
    }

}
