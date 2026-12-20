<?php

namespace Tests\Fixtures;

use base\Dto\RequestDtoInterface;

/**
 * 嵌套字段声明为 DTO 接口的父对象
 */
final class NestedInterfaceDto implements RequestDtoInterface {

    /**
     * 构造方法
     *
     * @access public
     * @param UserDtoInterface $user 用户
     */
    public function __construct(
        public UserDtoInterface $user
    ) {
    }

}
