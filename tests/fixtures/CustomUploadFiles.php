<?php

namespace Tests\Fixtures;

use base\AbstractUploadFiles;

/**
 * 自定义上传文件集合
 */
final class CustomUploadFiles extends AbstractUploadFiles {

    /**
     * 转为数组
     *
     * @access public
     * @return array<int,mixed>
     */
    public function toArray(): array {
        return array();
    }

    /**
     * 解析上传列表
     *
     * @access protected
     * @param array<mixed> $files 上传列表
     * @return void
     */
    protected function parse(array $files): void {
    }

}
