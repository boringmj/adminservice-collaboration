<?php

namespace app\demo\dto;

use base\Attribute\MapFrom;
use base\Attribute\Source;
use base\Dto\RequestDtoInterface;
use base\RequestSource;

/**
 * 字段级数据区请求 DTO
 *
 * - 类级只读查询串, `fromPost` 改读表单体
 */
#[Source(RequestSource::Get)]
final class SourceDemoDto implements RequestDtoInterface {

    /**
     * 构造方法
     *
     * @access public
     * @param string $fromGet 查询串字段
     * @param string $fromPost 表单体字段
     */
    public function __construct(
        #[MapFrom('from_get')]
        public string $fromGet='',
        #[Source(RequestSource::Post)]
        #[MapFrom('from_post')]
        public string $fromPost=''
    ) {
    }

}
