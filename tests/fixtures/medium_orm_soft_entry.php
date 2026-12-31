<?php

namespace Tests\Fixtures;

use base\Orm\Model;

/**
 * 测试用软删模型(关闭自动时间戳)
 */
class MediumOrmSoftEntry extends Model {

    /**
     * 数据表名
     * @var string
     */
    protected static string $table='soft_entries';

    /**
     * 关闭自动时间戳
     * @var bool
     */
    protected static bool $timestamps=false;

    /**
     * 启用软删除
     * @var bool
     */
    protected static bool $softDelete=true;

    /**
     * 批量赋值白名单
     * @var array
     */
    protected array $fillable=array('title');

}
