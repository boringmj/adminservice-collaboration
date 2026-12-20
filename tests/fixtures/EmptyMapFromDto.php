<?php

namespace Tests\Fixtures;

use base\Attribute\MapFrom;
use base\Dto\RequestDtoInterface;

/**
 * 映射键为空的 DTO
 */
final class EmptyMapFromDto implements RequestDtoInterface {

    /**
     * 构造方法
     *
     * @access public
     * @param string $name 名称
     */
    public function __construct(
        #[MapFrom('')]
        public string $name=''
    ) {
    }

}
