<?php

namespace base;

/**
 * Cookie SameSite 策略
 *
 * - 配置 `cookie.samesite` 与 `CookieOptions` 同时接受枚举与字符串
 * - `CookieOptions` 的 `samesite` 为 `null` 时使用配置默认值, 空串表示不设置
 */
enum SameSite: string {

    /**
     * 仅同站请求携带
     */
    case Lax='Lax';

    /**
     * 仅完全相同站点携带
     */
    case Strict='Strict';

    /**
     * 跨站请求携带, 必须同时启用 secure
     */
    case None='None';

}
