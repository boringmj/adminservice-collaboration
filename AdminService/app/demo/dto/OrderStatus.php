<?php

namespace app\demo\dto;

/**
 * 订单状态
 */
enum OrderStatus: string {

    case Open='open';
    case Closed='closed';

}
