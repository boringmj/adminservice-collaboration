<?php

namespace base\Dto;

/**
 * 请求 DTO 场景校验契约
 *
 * - 在 `rules()` 之上声明场景包含的字段
 * - 场景只缩小校验字段, 不改变规则
 */
interface RequestDtoSceneValidationInterface extends RequestDtoValidationInterface {

    /**
     * 场景字段映射
     *
     * @access public
     * @return array<string,list<string>> 场景名 => 字段名列表
     */
    public static function scenes(): array;

}
