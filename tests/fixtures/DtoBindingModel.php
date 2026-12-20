<?php

namespace Tests\Fixtures;

use base\Orm\Model;

/**
 * DTO 模型绑定用例模型
 *
 * - 空 `$fillable` 表示允许全部字段, 用于验证默认字段映射
 */
class DtoBindingModel extends Model {

    /**
     * 数据表名
     * @var string
     */
    protected static string $table='dto_binding_models';

}

