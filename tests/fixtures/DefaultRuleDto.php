<?php

namespace Tests\Fixtures;

use base\Dto\RequestDtoInterface;
use base\Dto\RequestDtoValidationInterface;

/**
 * 默认值需要参与校验的 DTO
 */
final class DefaultRuleDto implements RequestDtoInterface,RequestDtoValidationInterface {

    /**
     * 构造方法
     *
     * @access public
     * @param int $page 页码
     */
    public function __construct(
        public int $page=-1
    ) {
    }

    /**
     * 校验规则
     *
     * @access public
     * @return array<string,string>
     */
    public static function rules(): array {
        return array('page'=>'min:1');
    }

    /**
     * 自定义消息
     *
     * @access public
     * @return array<string,string>
     */
    public static function messages(): array {
        return array();
    }

}
