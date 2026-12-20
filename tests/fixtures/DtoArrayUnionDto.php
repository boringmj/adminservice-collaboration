<?php

namespace Tests\Fixtures;

use base\Attribute\DtoArray;
use base\Dto\RequestDtoInterface;

/**
 * DtoArray 参数与其他类型组成联合类型的请求对象
 */
final class DtoArrayUnionDto implements RequestDtoInterface {

    /**
     * 构造方法
     *
     * @access public
     * @param list<DtoArrayItemDto>|string $items 元素列表
     */
    public function __construct(
        #[DtoArray(DtoArrayItemDto::class)]
        public array|string $items=array()
    ) {
    }

}
