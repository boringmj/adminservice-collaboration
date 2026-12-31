<?php

namespace AdminService;

use AdminService\exception\UploadException;
use AdminService\UploadFile;
use base\AbstractUploadFile;
use base\AbstractUploadFiles;
use base\Container as ContainerContract;

use function array_keys;
use function array_map;
use function file_exists;
use function get_debug_type;
use function is_array;
use function is_uploaded_file;
use function pathinfo;
use function preg_replace;
use function strtolower;

final class UploadFiles extends AbstractUploadFiles {

    /**
     * 最大文件大小
     * @var int
     */
    protected int $max_size=0;

    /**
     * 文件名过滤规则
     * @var string
     */
    protected string $name_rule='';

    /**
     * 文件扩展名过滤规则
     * @var string
     */
    protected string $ext_rule='';

    /**
     * 默认hash算法
     * @var string
     */
    protected string $hash_algo='';

    /**
     * 可计算哈希的文件大小上限(字节, <=0 表示不限制)
     * @var int
     */
    protected int $hash_max_size=104857600;

    /**
     * 请求级容器(用于构建 UploadFile)
     * @var ContainerContract|null
     */
    private ?ContainerContract $container=null;

    /**
     * 文件是否由驱动托管
     * @var bool
     */
    private bool $trusted_files=false;

    /**
     * 构造方法
     *
     * - 只解析文件列表, 不触碰上传目录(目录由存储方在保存时准备)
     *
     * @access public
     * @param string $dir 上传目录
     * @param array<string,mixed> $files 上传文件列表
     * @param array<string,mixed> $rules 上传规则(对应配置`request.default.upload`)
     * @param ContainerContract|null $container 请求级容器
     * @param bool $trusted_files 文件是否由驱动托管
     */
    public function __construct(
        string $dir,
        array $files,
        array $rules=array(),
        ?ContainerContract $container=null,
        bool $trusted_files=false
    ) {
        $this->max_size=$rules['max_size']??104857600;
        $this->name_rule=$rules['name_rule']??'/[^a-zA-Z\.0-9_\-]/';
        $this->ext_rule=$rules['ext_rule']??'/[^0-9a-z-]/';
        $this->hash_algo=$rules['hash']['algo']??'sha1';
        $this->hash_max_size=(int)($rules['hash']['max_size']??104857600);
        $this->container=$container;
        $this->trusted_files=$trusted_files;
        parent::__construct($dir,$files);
    }

    /**
     * 获取数组形式的上传文件列表
     *
     * @access public
     * @return array
     */
    public function toArray(): array {
        return array_map(function($file) {
            return $file->toArray();
        },$this->files);
    }

    /**
     * 解析文件列表
     *
     * @access protected
     * @param array<string,mixed> $files 文件列表
     * @return void
     * @throws UploadException 文件超限、上传错误、非 SAPI 上传、临时文件缺失或绑定返回类型不符
     */
    protected function parse(array $files): void {
        $file_keys=['name','size','error','tmp_name'];
        // 标准化为多维数组
        if(!is_array($files['name']??[])) {
            $standardized=[];
            foreach($file_keys as $k)
                $standardized[$k]=[$files[$k]];
            $files=$standardized;
        }
        foreach(array_keys($files['name']??[]) as $i) {
            // 验证结构完整性
            foreach($file_keys as $key) {
                if(!isset($files[$key][$i])) {
                    continue 2;
                }
            }
            $file_size=$files['size'][$i];
            // 处理文件大小验证
            if($file_size>$this->max_size)
                throw new UploadException('Uploaded file size exceeded');
            $error=$files['error'][$i];
            $tmp_file=$files['tmp_name'][$i];
            $file_name=$files['name'][$i]??'unknown';
            // 获取MIME类型
            $mime_type=$files['type'][$i]??'application/octet-stream';
            // 仅处理成功上传
            if($error!==UPLOAD_ERR_OK) {
                if($error!==UPLOAD_ERR_NO_FILE) {
                    // 忽略"未选择文件"错误
                    throw new UploadException('Invalid file upload',0,[
                        'index'=>$i,
                        'error'=>$error,
                    ]);
                }
                continue;
            }
            // 安全验证: 驱动托管的文件不经过 SAPI 上传校验
            if(!$this->trusted_files&&!is_uploaded_file($tmp_file))
                throw new UploadException('Uploaded file is not a SAPI upload.',0,array(
                    'index'=>$i,
                    'tmp_name'=>$tmp_file
                ));
            if(!file_exists($tmp_file))
                throw new UploadException('Uploaded temporary file is missing.',0,array(
                    'index'=>$i,
                    'tmp_name'=>$tmp_file
                ));
            // 安全处理扩展名
            $raw_ext=strtolower(pathinfo($file_name,PATHINFO_EXTENSION));
            $safe_ext=preg_replace(
                $this->ext_rule,
                '',
                $raw_ext
            );
            // 过滤文件名
            $file_name=preg_replace(
                $this->name_rule,
                '',
                $file_name
            );
            $arguments=array(
                'name'=>$file_name,
                'type'=>$mime_type,
                'size'=>$file_size,
                'extension'=>$safe_ext,
                'path'=>$tmp_file,
                'confirm_dir'=>$this->dir,
                'hash_algo'=>$this->hash_algo,
                'hash_max_size'=>$this->hash_max_size
            );
            $upload_file=$this->container!==null
                ? $this->container->build(UploadFile::class,...$arguments)
                : new UploadFile(...$arguments);
            if(!$upload_file instanceof AbstractUploadFile)
                throw new UploadException('Upload file binding must return '.AbstractUploadFile::class.', got '.get_debug_type($upload_file).'.');
            $upload_file->setTrusted($this->trusted_files);
            $this->addFile($upload_file);

        }
    }

}
