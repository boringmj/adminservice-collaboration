<?php

namespace base;

use function strcasecmp;

/**
 * 请求参数来源
 *
 * - 单个来源可用枚举表示, 位掩码组合仍使用 `Request::GET_PARAM` / `POST_PARAM` / `COOKIE_PARAM`
 * - `base\Request` 的参数方法保持整数掩码签名; `#[Source]` 与配置 `request.default.param.input` 接受枚举或整数, 配置还接受来源名
 */
enum RequestSource: int {

    /**
     * 查询串来源
     */
    case Get=1;

    /**
     * POST 表单来源
     */
    case Post=2;

    /**
     * Cookie 来源
     */
    case Cookie=4;

    /**
     * 合并多个来源为位掩码
     *
     * - 不传来源时返回 `Request::ALL_PARAM`(0)
     *
     * @access public
     * @param self ...$sources 来源
     * @return int 位掩码
     */
    public static function mask(self ...$sources): int {
        $mask=Request::ALL_PARAM;
        foreach($sources as $source)
            $mask|=$source->value;
        return $mask;
    }

    /**
     * 按名称解析来源
     *
     * - 名称不区分大小写; 只接受枚举 case 名 `Get` / `Post` / `Cookie`
     *
     * @access public
     * @param string $name 来源名
     * @return self|null 未知名称返回 null
     */
    public static function tryFromName(string $name): ?self {
        foreach(self::cases() as $case)
            if(strcasecmp($case->name,$name)===0)
                return $case;
        return null;
    }

}
