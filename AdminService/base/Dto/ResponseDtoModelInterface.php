<?php

namespace base\Dto;

use base\Orm\Model;

/**
 * 响应 DTO 模型绑定契约
 *
 * - 由响应 DTO 选择性实现; 未实现时维持原有构造与序列化行为
 * - 输出字段仍完全由 `toArray()` 决定
 * - 默认实现见 `ResponseDtoModelTrait`
 */
interface ResponseDtoModelInterface {

    /**
     * 从模型构造响应 DTO
     *
     * @access public
     * @param Model $model 数据源模型
     * @return static
     */
    public static function fromModel(Model $model): static;

}
