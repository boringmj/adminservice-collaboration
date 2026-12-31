<?php

namespace AdminService\config;

use base\Request;
use AdminService\FormInput;
use AdminService\JsonInput;
use AdminService\Runtime;

// request 相关配置
return array(
    'default'=>array(
        'upload'=>array(
            'max_size'=>104857600, // 最大上传大小 (字节) 默认100MB
            'name_rule'=>'/[^a-zA-Z\.0-9_\-]/', // 文件名过滤规则 (default: /[^a-zA-Z0-9_\-]/)
            'ext_rule'=>'/[^a-z0-9]/', // 文件扩展名过滤规则 (default: /[^a-z0-9]/)
            'hash'=>array(
                'algo'=>'sha1', // 文件哈希算法 (default: sha1)
                'max_size'=>104857600 // 最大可计算哈希文件大小 (字节, 超过时哈希为空) (default: 100MB)
            ),
            'save'=>array(
                'dir'=>Runtime::path().'/uploads', // 上传目录 (default: runtime/uploads)
                'mode'=>0755 // 自动创建的目录权限(Windows下无效)
            )
        ),
        'input'=>array( // Input解析器(键名为Content-Type的值,统一小写)
            'application/json'=>JsonInput::class, // JSON格式解析器
            'application/x-www-form-urlencoded'=>FormInput::class // 表单请求体(PHP不为PUT/PATCH等填充$_POST)
            // 注意: multipart/form-data 未登记; 非 POST 的 multipart 请求 input() 为空, 原始体用 rawInput()
        ),
        'param'=>array(
            'input'=>Request::POST_PARAM, // 把 input 参数合并进哪个输入区: `0` 不合并, 取 Request::*_PARAM 之一、\base\RequestSource 枚举或来源名(Get/Post/Cookie);这里默认合并进 POST
            'order'=>'CGP' // 参数处理顺序,默认为CGP,即Cookie<Get<Post,目前仅支持Cookie,Get,Post
        ),
        'dto'=>array(
            'max_depth'=>8 // 请求 DTO 嵌套深度上限, 必须是大于等于 1 的整数
        )
    )
);
