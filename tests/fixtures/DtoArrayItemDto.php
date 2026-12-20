<?php

namespace Tests\Fixtures;

use base\Attribute\MapFrom;
use base\Dto\RequestDtoInterface;

/**
 * DTO 数组元素
 */
final class DtoArrayItemDto implements RequestDtoInterface {

    /**
     * 构造方法
     *
     * @access public
     * @param string $name 名称
     * @param int $id 标识
     */
    public function __construct(
        #[MapFrom('item_name')]
        public string $name='',
        public int $id=0
    ) {
    }

}
