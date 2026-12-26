<?php
// +----------------------------------------------------------------------
// | ThinkPHP [ WE CAN DO IT JUST THINK ]
// +----------------------------------------------------------------------
// | Copyright (c) 2006~2018 http://thinkphp.cn All rights reserved.
// +----------------------------------------------------------------------
// | Licensed ( http://www.apache.org/licenses/LICENSE-2.0 )
// +----------------------------------------------------------------------
// | Author: liu21st <liu21st@gmail.com>
// +----------------------------------------------------------------------

namespace think\template\driver;

use think\Exception;

class File
{
    protected $cacheFile;

    /**
     * 写入编译缓存
     * @param string $cacheFile 缓存的文件名
     * @param string $content 缓存的内容
     * @return void|array
     */
    public function write($cacheFile, $content)
    {
        // 检测模板目录
        $dir = dirname($cacheFile);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new Exception('cache write error:' . $cacheFile, 11602);
        }
        // 同目录原子替换，避免冷启动时另一个请求 include 尚未写完的编译模板。
        // 临时文件保持 PHP 后缀和普通新文件的 umask，不把源码作为静态文本暴露。
        $pending = $dir . DIRECTORY_SEPARATOR . uniqid('.tpl-', true) . '.php';
        $handle = @fopen($pending, 'xb');
        if (!$handle) {
            throw new Exception('cache write error:' . $cacheFile, 11602);
        }
        try {
            if (fwrite($handle, $content) !== strlen($content) || !fclose($handle)) {
                throw new Exception('cache write error:' . $cacheFile, 11602);
            }
            if (DIRECTORY_SEPARATOR === '/' && is_file($cacheFile)) {
                $mode = fileperms($cacheFile);
                if ($mode === false || !chmod($pending, $mode & 0777)) {
                    throw new Exception('cache write error:' . $cacheFile, 11602);
                }
            }
            if (!@rename($pending, $cacheFile)) {
                throw new Exception('cache write error:' . $cacheFile, 11602);
            }
            $pending = null;
        } finally {
            if (is_resource($handle)) {
                fclose($handle);
            }
            if ($pending !== null) {
                @unlink($pending);
            }
        }
    }

    /**
     * 读取编译编译
     * @param string  $cacheFile 缓存的文件名
     * @param array   $vars 变量数组
     * @return void
     */
    public function read($cacheFile, $vars = [])
    {
        $this->cacheFile = $cacheFile;
        if (!empty($vars) && is_array($vars)) {
            // 模板阵列变量分解成为独立变量
            extract($vars, EXTR_OVERWRITE);
        }
        //载入模版缓存文件
        include $this->cacheFile;
    }

    /**
     * 检查编译缓存是否有效
     * @param string  $cacheFile 缓存的文件名
     * @param int     $cacheTime 缓存时间
     * @return boolean
     */
    public function check($cacheFile, $cacheTime)
    {
        // 缓存文件不存在, 直接返回false
        if (!file_exists($cacheFile)) {
            return false;
        }
        if (0 != $cacheTime && $_SERVER['REQUEST_TIME'] > filemtime($cacheFile) + $cacheTime) {
            // 缓存是否在有效期
            return false;
        }
        return true;
    }
}
