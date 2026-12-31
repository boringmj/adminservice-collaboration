<?php

namespace Tests\Fixtures;

use base\Attribute\Source;
use base\Dto\RequestDtoInterface;
use base\RequestSource;

/**
 * 使用来源枚举声明的请求 DTO
 *
 * - 类级枚举只读查询串, 字段级枚举改读表单体, 位掩码表达式组合查询串与表单体
 */
#[Source(RequestSource::Get)]
final class EnumSourceDto implements RequestDtoInterface {

    /**
     * 构造方法
     *
     * @access public
     * @param string $fromGet 查询串字段(沿用类级来源)
     * @param string $fromPost 表单体字段(字段级枚举覆盖)
     * @param string $fromBoth 查询串或表单体字段(枚举值按位组合)
     */
    public function __construct(
        public string $fromGet='',
        #[Source(RequestSource::Post)]
        public string $fromPost='',
        #[Source(RequestSource::Get->value | RequestSource::Post->value)]
        public string $fromBoth=''
    ) {
    }

}
