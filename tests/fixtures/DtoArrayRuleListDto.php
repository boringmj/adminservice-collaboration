<?php

namespace Tests\Fixtures;

use base\Attribute\DtoArray;
use base\Dto\RequestDtoInterface;

/**
 * 含带规则 DTO 数组的请求对象
 */
final class DtoArrayRuleListDto implements RequestDtoInterface {

    /**
     * 构造方法
     *
     * @access public
     * @param list<DtoArrayRuleItemDto> $items 元素列表
     */
    public function __construct(
        #[DtoArray(DtoArrayRuleItemDto::class)]
        public array $items=array()
    ) {
    }

}
