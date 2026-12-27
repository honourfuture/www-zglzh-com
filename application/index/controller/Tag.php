<?php
namespace app\index\controller;

use app\common\util\VideoLanding;
use think\Response;

class Tag extends Base
{
    // 老 runtime/route.php 可能把第二段解析成操作名。身份只取实际路径。
    public function _empty()
    {
        return $this->index();
    }

    public function index()
    {
        $query = request()->get(false);
        $route = VideoLanding::parse(request()->pathinfo(), $query['sort'] ?? 'hot');
        if (!$route || ($route['hub'] ?? 'tag') !== 'tag') {
            return $this->missing();
        }
        // 显式的默认排序、-1 和缺失的尾斜线统一到规范地址，但必须先证明目标可用。
        if (($query['sort'] ?? null) === 'hot') {
            $route['normalize'] = true;
        }
        try {
            $links = model('SeoLinks');
            if (isset($route['hub'])) {
                $blocks = $links->hub('tag');
                if (!$blocks) {
                    return $this->missing();
                }
                if ($route['normalize']) {
                    return Response::create('', 'html', 301, ['Location'=>$route['path'], 'Cache-Control'=>'no-store']);
                }
                $data = VideoLanding::hub('tag', $blocks) + ['hasKw'=>$links->hasKw()];
                return Response::create($this->landingPage('tag/index', $data, $route), 'html', 200);
            }
            $result = model('VodTagPage')->resolve($route);
            $tag = $result['tag'];
            $decision = VideoLanding::decision($route, $tag, $result['replacement']);
            if ($decision['status'] === 301) {
                return Response::create('', 'html', 301, $decision['headers']);
            }
            if ($decision['status'] !== 200 || !$result['films']) {
                return $this->missing();
            }
            $blocks = $links->blocks('tag', $result['context']);
            $data = VideoLanding::detail($tag, $result['films'], $route['page'], (int)$tag['valid_count'], $route['sort'], $blocks);
            $html = $this->landingPage('tag/detail', $data, $route, $tag['active_version']);
            return Response::create($html, 'html', 200, $decision['headers']);
        } catch (\Throwable $error) {
            return $this->landingUnavailable($error);
        }
    }

    private function missing()
    {
        return Response::create('<!doctype html><html lang="zh-CN"><meta charset="utf-8"><title>未找到片单</title>'
            . '<h1>未找到片单</h1><a href="' . htmlspecialchars(MAC_PATH, ENT_QUOTES, 'UTF-8') . '">返回首页</a></html>',
            'html', 404, ['Cache-Control'=>'no-store', 'X-Robots-Tag'=>'noindex']);
    }
}
