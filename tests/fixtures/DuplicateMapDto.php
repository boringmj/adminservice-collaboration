<?php

namespace Tests\Fixtures;

use base\Attribute\MapFrom;
use base\Dto\RequestDtoInterface;

/**
 * 映射键重复的 DTO
 */
final class DuplicateMapDto implements RequestDtoInterface {

    /**
     * 构造方法
     *
     * @access public
     * @param string $first 第一个字段
     * @param string $second 第二个字段
     */
    public function __construct(
        #[MapFrom('value')]
        public string $first='',
        #[MapFrom('value')]
        public string $second=''
    ) {
    }

}
