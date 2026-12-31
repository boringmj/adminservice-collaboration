<?php

namespace base;

use base\Console\InputInterface;
use base\Console\OutputInterface;

/**
 * 命令行命令基类
 *
 * - 子类只需实现 `name()`、`description()` 与 `execute()`
 * - 退出码语义: `SUCCESS=0`、`FAILURE=1`、`INVALID=2`, 数值与 `CommandExitCode` 枚举一致
 *
 * @access public
 * @package base
 * @version 1.0.0
 */
abstract class AbstractCommand implements CommandInterface {

    /**
     * 成功
     */
    public const SUCCESS=CommandExitCode::Success->value;

    /**
     * 执行失败
     */
    public const FAILURE=CommandExitCode::Failure->value;

    /**
     * 参数或命令无效
     */
    public const INVALID=CommandExitCode::Invalid->value;

    /**
     * 命令别名
     *
     * @access public
     * @return array<int,string>
     */
    public function aliases(): array {
        return array();
    }

    /**
     * 需要接收值的选项
     *
     * @access public
     * @return array<int,string>
     */
    public function valueOptions(): array {
        return array();
    }

    /**
     * 布尔选项
     *
     * - 用于命令行拒绝未知选项; 普通命令按需覆盖
     *
     * @access public
     * @return array<int,string>
     */
    public function booleanOptions(): array {
        return array();
    }

    /**
     * 选项说明
     *
     * - 只用于帮助展示, 不参与参数解析
     * - `names` 第一项为长选项, 其余为短选项; `value` 为 null 表示布尔选项
     * - 返回空数组时帮助回退到 `valueOptions()` / `booleanOptions()` 的扁平列表
     *
     * @access public
     * @return array<int,array{names:array<int,string>,value:string|null,description:string}>
     */
    public function optionHelp(): array {
        return array();
    }

    /**
     * 简短用法
     *
     * @access public
     * @return string
     */
    public function usage(): string {
        return $this->name().' [arguments] [options]';
    }

    /**
     * 执行命令
     *
     * @access public
     * @param InputInterface $input 已解析参数
     * @param OutputInterface $output 输出
     * @return int
     */
    abstract public function execute(InputInterface $input,OutputInterface $output): int;

}
