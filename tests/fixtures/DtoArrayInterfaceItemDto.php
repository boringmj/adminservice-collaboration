<?php

namespace Tests\Fixtures;

use base\Attribute\DtoArray;
use base\Dto\RequestDtoInterface;

/**
 * DtoArray 元素为接口的请求对象
 */
final class DtoArrayInterfaceItemDto implements RequestDtoInterface {

    /**
     * 构造方法
     *
     * @access public
     * @param list<UserDtoInterface> $items 元素列表
     */
    public function __construct(
        #[DtoArray(UserDtoInterface::class)]
        public array $items=array()
    ) {
    }

}
