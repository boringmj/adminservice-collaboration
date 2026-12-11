<?php

namespace AdminService\Dto;

use base\Request;

/**
 * 请求数据源
 *
 * - 按 `Request::param()` 的检索顺序与位掩码取值
 */
final class RequestInput implements Input {

    /**
     * 请求对象
     * @var Request
     */
    private Request $request;

    /**
     * 数据区位掩码
     * @var int
     */
    private int $mask;

    /**
     * 构造方法
     *
     * @access public
     * @param Request $request 请求对象
     * @param int $mask 数据区位掩码
     */
    public function __construct(Request $request,int $mask=Request::ALL_PARAM) {
        $this->request=$request;
        $this->mask=$mask;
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
        return $this->request->param($key,$this->mask,$default);
    }

    /**
     * 按指定数据区读取字段值
     *
     * @access public
     * @param string $key 字段名
     * @param int $mask 数据区位掩码
     * @param mixed $default 缺键时的返回值
     * @return mixed
     */
    public function valueWithMask(string $key,int $mask,mixed $default): mixed {
        return $this->request->param($key,$mask,$default);
    }

}
