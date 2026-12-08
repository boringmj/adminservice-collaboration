<?php

/**
 * 5xx 异常的错误出口夹具
 *
 * - 带状态码的 5xx 异常仍应渲染 HTML 错误页
 */

require dirname(__DIR__,2).'/vendor/autoload.php';

use AdminService\Error;
use AdminService\exception\HttpException;

Error::register(null,false);
Error::handleException(new HttpException('server boom',500));
echo '|STATUS|'.http_response_code();
