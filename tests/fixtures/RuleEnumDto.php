<?php

namespace Tests\Fixtures;

use base\Dto\RequestDtoInterface;
use base\Dto\RequestDtoValidationInterface;

/**
 * 规则字段来自属性区的 DTO
 */
final class RuleEnumDto implements RequestDtoInterface,RequestDtoValidationInterface {

    /**
     * 构造方法
     *
     * @access public
     * @param string $name 名称
     */
    public function __construct(
        public string $name=''
    ) {
    }

    /**
     * 校验规则
     *
     * @access public
     * @return array<string,string>
     */
    public static function rules(): array {
        return array('status'=>'in:open,closed');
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
