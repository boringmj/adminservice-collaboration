<?php

namespace Tests\Fixtures;

/**
 * 整数边界枚举
 */
enum BoundaryStatus: int {

    case Min=PHP_INT_MIN;
    case Max=PHP_INT_MAX;

}
