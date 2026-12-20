<?php

namespace Tests\Fixtures;

use base\Dto\RequestDtoInterface;
use base\Dto\RequestDtoSceneValidationInterface;

/**
 * 场景遗漏必填构造参数的 DTO
 */
final class SceneRequiredDto implements RequestDtoInterface,RequestDtoSceneValidationInterface {

    /**
     * 构造方法
     *
     * @access public
     * @param string $token 令牌
     * @param string $name 名称
     */
    public function __construct(
        public string $token,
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
        return array('name'=>'required','token'=>'required');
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

    /**
     * 场景字段
     *
     * @access public
     * @return array<string,list<string>>
     */
    public static function scenes(): array {
        return array('update'=>array('name'));
    }

}
