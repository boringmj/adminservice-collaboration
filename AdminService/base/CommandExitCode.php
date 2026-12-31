<?php

namespace base;

/**
 * 命令行退出码
 *
 * - 数值与 `AbstractCommand::SUCCESS` / `FAILURE` / `INVALID` 一致
 * - 命令 `execute()` 保持返回整数; 使用枚举时返回 `->value`
 */
enum CommandExitCode: int {

    /**
     * 成功
     */
    case Success=0;

    /**
     * 执行失败
     */
    case Failure=1;

    /**
     * 参数或命令无效
     */
    case Invalid=2;

}
