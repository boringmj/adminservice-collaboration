<?php

namespace AdminService\Dto;

use function array_key_exists;

/**
 * 子数组数据源
 *
 * - 用于嵌套 DTO, 使用 `array_key_exists()` 区分缺键与显式 null
 */
final class ArrayInput implements Input {

    /**
     * 子数组
     * @var array<string,mixed>
     */
    private array $data;

    /**
     * 构造方法
     *
     * @access public
     * @param array<string,mixed> $data 子数组
     */
    public function __construct(array $data) {
        $this->data=$data;
    }

    /**
     * 读取字段值
     *
     * @access public
     * @param string $key 字段名
     * @param mixed $default 缺键时的返回值
     * @return mixed
     */
    public function value(string $key,mixed $default): mixed {
        return array_key_exists($key,$this->data)?$this->data[$key]:$default;
    }

}
