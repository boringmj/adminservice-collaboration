<?php

namespace base\Database\Type;

/**
 * 关联类型
 *
 * - 关联入口同时接受枚举与原有字符串(字符串不区分大小写)
 */
enum JoinType: string {

    /**
     * 内关联
     */
    case Inner='inner';

    /**
     * 左关联
     */
    case Left='left';

    /**
     * 右关联
     */
    case Right='right';

    /**
     * 全关联
     */
    case Full='full';

}
