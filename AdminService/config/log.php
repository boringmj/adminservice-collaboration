<?php

namespace AdminService\config;

use AdminService\Runtime;

use function AdminService\env;

// log 相关配置
return array(
    'path'=>Runtime::path().'/log', // 该目录需要可写权限, 如果目录不存在, 则请赋予其父目录可写权限, 系统会自动创建该目录
    'ext_name'=>'.log', // 文件扩展名
    'dir_mode'=>0755, // 自动创建的目录权限(Windows下无效)
    'max_size'=>104857600, // 单个日志文件最大尺寸(单位: 字节),默认100M (default: 104857600)
    'level'=>env('LOG_LEVEL','debug'), // 最低记录级别: debug / info / warning / error
    'flush_lines'=>env('LOG_FLUSH_LINES',100), // 缓冲达到条数时提前落盘(0 = 不按条数提前)
    'flush_bytes'=>env('LOG_FLUSH_BYTES',65536), // 缓冲达到字节数时提前落盘(0 = 不按字节提前)
    'rule'=>array(
        'file'=>'/^[a-zA-Z0-9_\-]+$/' // 文件名规则
    ),
    'row'=>'[{date}-{time}] [{level}] {msg}', // 日志行格式,支持的变量有: {date}日期,{time}时间,{level}级别,{channel}渠道,{msg}日志内容
    'default_file'=>'{date}' // 默认日志文件名,支持的变量有: {date}日期; 解析结果同样校验 log.rule.file
);
