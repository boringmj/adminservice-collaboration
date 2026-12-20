<?php

namespace Tests\Fixtures;

use base\Dto\RequestDtoInterface;

/**
 * 含嵌套 DTO 的父对象
 */
final class NestedOrderDto implements RequestDtoInterface {

    /**
     * 构造方法
     *
     * @access public
     * @param string $uuid 订单标识
     * @param NestedUserDto $user 用户
     */
    public function __construct(
        public string $uuid='',
        public NestedUserDto $user=new NestedUserDto()
    ) {
    }

}
