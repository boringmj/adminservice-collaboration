<?php

namespace Tests\Fixtures;

use base\Attribute\DtoArray;
use base\Dto\RequestDtoInterface;

/**
 * DTO 数组必填的请求对象
 */
final class DtoArrayRequiredDto implements RequestDtoInterface {

    /**
     * 构造方法
     *
     * @access public
     * @param list<DtoArrayItemDto> $items 元素列表
     */
    public function __construct(
        #[DtoArray(DtoArrayItemDto::class)]
        public array $items
    ) {
    }

}
