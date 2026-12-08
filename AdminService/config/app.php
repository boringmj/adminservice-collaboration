<?php

namespace AdminService\config;

use AdminService\View;
use AdminService\Error;
use AdminService\Route;
use AdminService\Cookie;
use AdminService\Response;
use AdminService\HttpRequest;
use AdminService\Cache;
use AdminService\Config\Repository;
use AdminService\RuntimePath;

use function AdminService\env;

// app 相关配置
return array(
    'debug'=>env('APP_DEBUG',false), // 是否开启调试模式
    'timezone'=>env('APP_TIMEZONE','Asia/Shanghai'), // 默认时区(CLI/HTTP/测试统一)
    'param_cast'=>true, // 是否允许标量参数静默转换(对齐 PHP 弱类型,反射调用默认为严格类型,关闭后参数类型不匹配将抛出异常)
    'error_template'=>__DIR__.'/../view/error.html', // 错误页面模板路径
    'exception_status'=>array( // 非 HttpStatusExceptionInterface 异常的 HTTP 状态映射: 类名或接口名 => 400-599
        // \Vendor\Package\NotFoundException::class => 404,
    ),
    'path'=>__DIR__.'/../app', // app 目录
    'classes'=>array( // 需要直接绑定到容器的真实类或接口,这些类会自动绑定到容器中(用于解决按需引入导致继承关系无法识别的问题,这些类会被强加载)
        // \base\View::class, // 这是一个例子
    ),
    'alias'=>array( // 别名,使用场景: 依赖注入,为父类(抽象类或接口)绑定一个固定的子类,或者为一个类绑定一个别名,一定程度上支持多层嵌套
        \base\View::class=>View::class,
        \base\Error::class=>Error::class,
        \base\Route::class=>Route::class,
        \base\Cookie::class=>Cookie::class,
        \base\Response::class=>Response::class,
        \base\Request::class=>HttpRequest::class,
        \base\ConfigInterface::class=>Repository::class,
        \base\CacheInterface::class=>Cache::class,
        \base\LogInterface::class=>\AdminService\Log\Logger::class,
        \base\RuntimePathInterface::class=>RuntimePath::class,
    )
);