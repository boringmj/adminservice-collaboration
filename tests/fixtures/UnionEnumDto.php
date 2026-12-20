<?php

namespace Tests\Fixtures;

use base\Dto\RequestDtoInterface;

/**
 * 枚举与标量联合类型的 DTO
 */
final class UnionEnumDto implements RequestDtoInterface {

    /**
     * 构造方法
     *
     * @access public
     * @param OrderStatus|int $status 订单状态或编号
     */
    public function __construct(
        public OrderStatus|int $status=0
    ) {
    }

}
