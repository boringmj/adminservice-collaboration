<?php

namespace base\Database\Type;

/**
 * SQL 操作符
 *
 * - `where()` 与关联条件的操作符参数同时接受枚举与字面量字符串(内部统一转大写)
 */
enum Operator: string {

    /**
     * 等于
     */
    case EQ='=';

    /**
     * 等于(`=` 的兼容别名, 条件构建时按 `=` 处理)
     */
    case EQ_ALT='==';

    /**
     * 不等于
     */
    case NEQ='!=';

    /**
     * 不等于(ANSI 标准拼写, 与 != 同义)
     */
    case NEQ_ANSI='<>';

    /**
     * 大于
     */
    case GT='>';

    /**
     * 大于等于
     */
    case GTE='>=';

    /**
     * 小于
     */
    case LT='<';

    /**
     * 小于等于
     */
    case LTE='<=';

    /**
     * 模糊匹配
     */
    case LIKE='LIKE';

    /**
     * 模糊不匹配
     */
    case NOT_LIKE='NOT LIKE';

    /**
     * 在集合内(whereIn, 或 where(field, 数组, Operator::IN))
     */
    case IN='IN';

    /**
     * 不在集合内
     */
    case NOT_IN='NOT IN';

    /**
     * 区间内(whereBetween, 或 where(field, [min,max], Operator::BETWEEN))
     */
    case BETWEEN='BETWEEN';

    /**
     * 区间外
     */
    case NOT_BETWEEN='NOT BETWEEN';

    /**
     * 为空(where(field, null, Operator::IS_NULL) 或 where(field, null) 自动转)
     */
    case IS_NULL='IS NULL';

    /**
     * 非空
     */
    case IS_NOT_NULL='IS NOT NULL';

}
