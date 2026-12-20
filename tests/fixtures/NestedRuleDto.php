<?php

namespace Tests\Fixtures;

use base\Dto\RequestDtoInterface;

/**
 * 含规则子对象的父对象
 */
final class NestedRuleDto implements RequestDtoInterface {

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
