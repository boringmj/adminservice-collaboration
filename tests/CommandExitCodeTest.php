<?php

namespace Tests;

use PHPUnit\Framework\TestCase;

use base\AbstractCommand;
use base\CommandExitCode;

/**
 * 命令退出码枚举测试
 *
 * - 枚举值与 `AbstractCommand` 公开整数常量一致
 * - 旧常量保持整数类型, 枚举支持整数查找
 */
class CommandExitCodeTest extends TestCase {

    /**
     * 测试: 枚举值与命令常量一致且旧常量仍为整数
     *
     * @access public
     * @return void
     */
    public function testEnumValuesMatchCommandConstants(): void {
        $this->assertSame(0,CommandExitCode::Success->value);
        $this->assertSame(1,CommandExitCode::Failure->value);
        $this->assertSame(2,CommandExitCode::Invalid->value);
        $this->assertSame(CommandExitCode::Success->value,AbstractCommand::SUCCESS);
        $this->assertSame(CommandExitCode::Failure->value,AbstractCommand::FAILURE);
        $this->assertSame(CommandExitCode::Invalid->value,AbstractCommand::INVALID);
        $this->assertIsInt(AbstractCommand::SUCCESS);
        $this->assertIsInt(AbstractCommand::FAILURE);
        $this->assertIsInt(AbstractCommand::INVALID);
    }

    /**
     * 测试: 枚举支持按整数查找与非法值判断
     *
     * @access public
     * @return void
     */
    public function testEnumBackedLookup(): void {
        $this->assertSame(CommandExitCode::Success,CommandExitCode::from(0));
        $this->assertSame(CommandExitCode::Failure,CommandExitCode::from(1));
        $this->assertSame(CommandExitCode::Invalid,CommandExitCode::from(2));
        $this->assertNull(CommandExitCode::tryFrom(3));
    }

}
