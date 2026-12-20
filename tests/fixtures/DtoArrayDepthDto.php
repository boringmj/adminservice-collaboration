<?php

namespace Tests\Fixtures;

use base\Attribute\DtoArray;
use base\Dto\RequestDtoInterface;

/**
 * 含自引用元素数组的请求对象
 */
final class DtoArrayDepthDto implements RequestDtoInterface {

    /**
     * 构造方法
     *
     * @access public
     * @param list<NestedDepthDto> $items 元素列表
     */
    public function __construct(
        #[DtoArray(NestedDepthDto::class)]
        public array $items=array()
    ) {
    }

}
