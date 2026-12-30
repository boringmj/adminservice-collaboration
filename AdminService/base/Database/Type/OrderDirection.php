<?php

namespace base\Database\Type;

/**
 * 排序方向
 *
 * - 排序入口的方向参数同时接受枚举与字面量字符串(内部统一转大写)
 */
enum OrderDirection: string {

    /**
     * 升序
     */
    case ASC='ASC';

    /**
     * 降序
     */
    case DESC='DESC';

}
