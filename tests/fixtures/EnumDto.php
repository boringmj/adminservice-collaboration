<?php

namespace Tests\Fixtures;

use base\Dto\RequestDtoInterface;

/**
 * 含枚举字段的 DTO
 */
final class EnumDto implements RequestDtoInterface {

    /**
     * 构造方法
     *
     * @access public
     * @param OrderStatus $status 订单状态
     * @param Priority $priority 优先级
     */
    public function __construct(
        public OrderStatus $status=OrderStatus::Open,
        public Priority $priority=Priority::Low
    ) {
    }

}
