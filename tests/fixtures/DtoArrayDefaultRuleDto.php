<?php

namespace Tests\Fixtures;

use base\Attribute\DtoArray;
use base\Dto\RequestDtoInterface;

/**
 * 默认 DTO 数组带规则的请求对象
 */
final class DtoArrayDefaultRuleDto implements RequestDtoInterface {

    /**
     * 构造方法
     *
     * @access public
     * @param list<DtoArrayRuleItemDto> $items 元素列表
     */
    public function __construct(
        #[DtoArray(DtoArrayRuleItemDto::class)]
        public array $items=array(new DtoArrayRuleItemDto())
    ) {
    }

}
