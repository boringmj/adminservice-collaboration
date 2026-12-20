<?php

namespace Tests\Fixtures;

use base\Dto\RequestDtoInterface;

/**
 * 可空枚举字段的 DTO
 */
final class NullableEnumDto implements RequestDtoInterface {

    /**
     * 构造方法
     *
     * @access public
     * @param OrderStatus|null $status 订单状态
     */
    public function __construct(
        public ?OrderStatus $status=null
    ) {
    }

}
