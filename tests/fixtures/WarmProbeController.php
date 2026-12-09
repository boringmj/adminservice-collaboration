<?php

namespace Tests\Fixtures;

/**
 * 预热夹具: 记录构造次数
 */
final class WarmProbeController {

    /**
     * 构造次数
     * @var int
     */
    public static int $constructed=0;

    /**
     * 构造方法
     */
    public function __construct() {
        self::$constructed++;
    }

    /**
     * 测试动作
     *
     * @return string
     */
    public function index(): string {
        return 'warm';
    }

}
