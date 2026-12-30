<?php

namespace base\Database\Type;

/**
 * 语句类型
 *
 * - 查询对象与语句定义入口同时接受枚举与原有整数(内部仍以整数保存)
 */
enum StatementType: int {

    /**
     * 查询多条记录
     */
    case SELECT=1;

    /**
     * 查询单条记录(编译器自动附加 LIMIT 1)
     */
    case FIND=2;

    /**
     * 统计记录数(编译器生成 COUNT 语句)
     */
    case COUNT=3;

    /**
     * 插入记录
     */
    case INSERT=4;

    /**
     * 更新记录
     */
    case UPDATE=5;

    /**
     * 删除记录
     */
    case DELETE=6;

}
