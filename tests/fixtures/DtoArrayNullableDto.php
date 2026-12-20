<?php

namespace Tests\Fixtures;

use base\Attribute\DtoArray;
use base\Dto\RequestDtoInterface;

/**
 * 可空 DTO 数组的请求对象
 */
final class DtoArrayNullableDto implements RequestDtoInterface {

    /**
     * 构造方法
     *
     * @access public
     * @param list<DtoArrayItemDto>|null $items 元素列表
     */
    public function __construct(
        #[DtoArray(DtoArrayItemDto::class)]
        public ?array $items=null
    ) {
    }

}
