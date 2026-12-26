<?php
namespace app\index;

use think\Error;
use think\Response;
use think\exception\HttpException;
use think\exception\PDOException;

class SearchResponse
{
    public static function registerErrorPage()
    {
        $level = ob_get_level();
        Error::getExceptionHandler()->setRender(function ($exception) use ($level) {
            if ($exception instanceof HttpException && $exception->getStatusCode() < 500) {
                return null;
            }
            // PHP Error 可能留下未结束的模板缓冲区，不把部分搜索页拼到错误响应中。
            while (ob_get_level() > $level && ob_end_clean()) {
            }
            $code = $exception->getCode();
            if ($exception instanceof PDOException) {
                $data = $exception->getData();
                if (isset($data['PDO Error Info']['Driver Error Code'])) {
                    $code = $data['PDO Error Info']['Driver Error Code'];
                }
            }
            // 默认日志驱动为 Test。只记录定位信息，避免把搜索词、SQL 或凭据写进日志。
            error_log(sprintf('[vodsearch] %s code=%s %s:%d', get_class($exception), $code,
                basename($exception->getFile()), $exception->getLine()));
            return self::create(503, lang('search_unavailable', [30]), 30);
        });
    }

    public static function create($status, $message, $wait = 0)
    {
        $headers = ['Cache-Control' => 'no-store', 'X-Robots-Tag' => 'noindex'];
        if ($wait > 0) {
            $headers['Retry-After'] = (string)$wait;
        }
        if (request()->isAjax()) {
            return Response::create(['code' => 0, 'msg' => $message, 'wait' => $wait], 'json', $status, $headers);
        }

        // 海螺公共头尾也要查询数据库。降级页面独立输出，不经过模板或页面缓存。
        $title = htmlspecialchars($message, ENT_QUOTES, 'UTF-8');
        $html = '<!doctype html><html lang="zh"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>' . $title . '</title></head><body><main style="margin:12vh auto;padding:1rem;max-width:36rem">'
            . '<h1 style="font-size:1.25rem">' . $title . '</h1>'
            . '<a href="' . htmlspecialchars(MAC_PATH, ENT_QUOTES, 'UTF-8') . '">' . lang('menu/index') . '</a>'
            . '</main></body></html>';
        return Response::create($html, 'html', $status, $headers);
    }
}
