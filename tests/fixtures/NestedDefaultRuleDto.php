<?php

namespace Tests\Fixtures;

use base\Dto\RequestDtoInterface;

/**
 * 嵌套默认对象带规则的父对象
 */
final class NestedDefaultRuleDto implements RequestDtoInterface {

    /**
     * 构造方法
     *
     * @access public
     * @param NestedUserRuleDto $user 用户
     */
    public function __construct(
        public NestedUserRuleDto $user=new NestedUserRuleDto()
    ) {
    }

}
