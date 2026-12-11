<?php

namespace AdminService\Dto;

/**
 * DTO 装配数据源
 *
 * - 顶层实现从请求数据区取值, 嵌套实现从父字段的子数组取值
 */
interface Input {

    /**
     * 读取字段值
     *
     * @access public
     * @param string $key 字段名
     * @param mixed $default 缺键时的返回值
     * @return mixed
     */
    public function value(string $key,mixed $default): mixed;

}
