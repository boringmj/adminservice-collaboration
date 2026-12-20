<?php

namespace base\Dto;

use base\Orm\Model;

/**
 * 请求 DTO 模型绑定契约
 *
 * - 由请求 DTO 选择性实现; 未实现时维持原有仅装配与校验的行为
 * - 转换只构造或填充模型, 不自动保存
 * - 默认实现见 `RequestDtoModelTrait`
 */
interface RequestDtoModelInterface {

    /**
     * 转为新的模型实例(不保存)
     *
     * @access public
     * @return Model
     */
    public function toModel(): Model;

    /**
     * 将 DTO 字段写入已有模型实例(不保存)
     *
     * @template T of Model
     * @access public
     * @param T $model 目标模型
     * @return T 传入的模型实例
     */
    public function fillModel(Model $model): Model;

}
