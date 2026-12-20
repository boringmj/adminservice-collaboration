<?php

namespace Tests\Fixtures;

use base\Dto\RequestDtoInterface;

/**
 * 含无 backing 枚举字段的 DTO
 */
final class UnitEnumDto implements RequestDtoInterface {

    /**
     * 构造方法
     *
     * @access public
     * @param PlainStatus $status 状态
     */
    public function __construct(
        public PlainStatus $status=PlainStatus::A
    ) {
    }

}
