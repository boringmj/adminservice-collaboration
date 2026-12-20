<?php

namespace Tests\Fixtures;

use base\Dto\RequestDtoInterface;
use BackedEnum;

/**
 * 参数类型为 BackedEnum 接口的 DTO
 */
final class BackedEnumInterfaceDto implements RequestDtoInterface {

    /**
     * 构造方法
     *
     * @access public
     * @param BackedEnum $status 枚举接口
     */
    public function __construct(
        public BackedEnum $status
    ) {
    }

}
