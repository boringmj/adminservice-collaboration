<?php

namespace Tests\Fixtures;

/**
 * 字符串 backing 枚举
 */
enum OrderStatus: string {

    case Open='open';
    case Closed='closed';

}
