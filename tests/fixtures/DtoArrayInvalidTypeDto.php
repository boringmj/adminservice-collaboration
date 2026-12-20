<?php

namespace Tests\Fixtures;

use base\Attribute\DtoArray;
use base\Dto\RequestDtoInterface;

/**
 * DtoArray 参数类型不是 array 的请求对象
 */
final class DtoArrayInvalidTypeDto implements RequestDtoInterface {

    /**
     * 构造方法
     *
     * @access public
     * @param string $items 元素列表
     */
    public function __construct(
        #[DtoArray(DtoArrayItemDto::class)]
        public string $items=''
    ) {
    }

}
