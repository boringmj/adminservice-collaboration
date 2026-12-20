<?php

namespace base\Dto;

/**
 * 请求 DTO 校验契约
 *
 * - 由请求 DTO 选择性实现; 未实现时不执行规则校验, 仍按参数类型装配与转换
 * - 规则与消息的格式沿用 `Validator` 的规则式写法
 */
interface RequestDtoValidationInterface {

    /**
     * 校验规则集
     *
     * @access public
     * @return array<string,string|array<string>> 字段名 => 规则
     */
    public static function rules(): array;

    /**
     * 自定义错误消息
     *
     * @access public
     * @return array<string,string> 字段名或 "字段名.规则名" => 消息
     */
    public static function messages(): array;

}
