<?php

namespace Tests\Fixtures;

use base\Attribute\MapFrom;
use base\Dto\RequestDtoInterface;

/**
 * 嵌套 DTO 的子对象
 */
final class NestedUserDto implements RequestDtoInterface {

    /**
     * 构造方法
     *
     * @access public
     * @param string $name 名称
     * @param int $id 标识
     */
    public function __construct(
        #[MapFrom('user_name')]
        public string $name='',
        public int $id=0
    ) {
    }

}
