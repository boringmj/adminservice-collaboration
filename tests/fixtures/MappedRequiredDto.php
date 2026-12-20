<?php

namespace Tests\Fixtures;

use base\Attribute\MapFrom;
use base\Dto\RequestDtoInterface;

/**
 * 映射字段必填的 DTO
 */
final class MappedRequiredDto implements RequestDtoInterface {

    /**
     * 构造方法
     *
     * @access public
     * @param string $userName 用户名
     */
    public function __construct(
        #[MapFrom('user_name')]
        public string $userName
    ) {
    }

}
