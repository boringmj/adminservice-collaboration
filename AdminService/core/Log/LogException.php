<?php

namespace AdminService\Log;

use RuntimeException;

/**
 * 日志模块异常
 *
 * - 不继承 `AdminService\Exception`: 后者在调试模式下会再写日志,
 *   日志后端失败时会造成“写日志失败 → 异常写日志 → 再失败”的递归
 *
 * @access public
 * @package AdminService\Log
 * @version 1.0.0
 */
final class LogException extends RuntimeException {
}
