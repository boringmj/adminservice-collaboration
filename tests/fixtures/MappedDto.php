<?php

namespace Tests\Fixtures;

use base\Attribute\MapFrom;
use base\Dto\RequestDtoInterface;

/**
 * 字段名映射的 DTO
 */
final class MappedDto implements RequestDtoInterface {

    /**
     * 构造方法
     *
     * @access public
     * @param string $userName 用户名
     * @param int $page 页码
     */
    public function __construct(
        #[MapFrom('user_name')]
        public string $userName='',
        #[MapFrom('page_no')]
        public int $page=1
    ) {
    }

}
