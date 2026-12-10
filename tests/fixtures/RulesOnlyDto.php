<?php

namespace Tests\Fixtures;

use base\RequestDtoInterface;
use base\RequestDtoValidationInterface;

/**
 * 无构造参数的规则 DTO
 */
final class RulesOnlyDto implements RequestDtoInterface,RequestDtoValidationInterface {

    /**
     * 校验规则
     *
     * @access public
     * @return array<string,string>
     */
    public static function rules(): array {
        return array('token'=>'required');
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
