<?php

namespace Tests\Fixtures;

use base\Attribute\DtoArray;

/**
 * 非 DTO 方法参数上的 DtoArray
 */
final class DtoArrayMethodParam {

    /**
     * 测试方法
     *
     * @access public
     * @param list<DtoArrayItemDto> $items 元素列表
     * @return list<DtoArrayItemDto>
     */
    public function run(#[DtoArray(DtoArrayItemDto::class)] array $items=array()): array {
        return $items;
    }

}
