<?php

/**
 * 4xx 预期异常的错误出口夹具
 *
 * - 未捕获的 4xx 异常应输出简短正文, 不再渲染 HTML 错误页
 */

require dirname(__DIR__,2).'/vendor/autoload.php';

use AdminService\Error;
use AdminService\exception\NotFoundException;

Error::register(null,false);
Error::handleException(new NotFoundException('missing record'));
echo '|STATUS|'.http_response_code();
