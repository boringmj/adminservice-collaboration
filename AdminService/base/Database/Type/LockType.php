<?php

namespace base\Database\Type;

/**
 * 行锁类型
 *
 * - 行锁入口同时接受枚举与原有字符串(字符串不区分大小写)
 */
enum LockType: string {

    /**
     * 共享锁
     */
    case Shared='shared';

    /**
     * 排他锁
     */
    case Update='update';

}
