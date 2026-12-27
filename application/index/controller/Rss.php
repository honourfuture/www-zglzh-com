<?php
namespace app\index\controller;
use think\Controller;

class Rss extends Base
{
    public function __construct()
    {
        parent::__construct();
        header("Content-Type:text/xml");
    }

    public function index()
    {
        $this->feed('index');
    }

    public function baidu()
    {
        $this->feed('baidu');
    }

    public function google()
    {
        $this->feed('google');
    }

    // 与前台共用实时准入清单。先复核再读整页缓存，避免影片已下架而 XML 仍引用旧词或片单。
    private function feed(string $name): void
    {
        $enabled = model('SeoLinks')->enabled();
        $tagFeedMode = $name === 'index' ? 'rss' : 'urlset';
        $kwItems = model('VodLongtail')->sitemap($enabled && $tagFeedMode === 'rss');
        $tagItems = $enabled ? model('VodTagPage')->sitemapItems($tagFeedMode) : [];
        echo $this->landingPage('rss/' . $name, compact('kwItems', 'tagItems', 'tagFeedMode'), []);
    }

    public function so()
    {
        $html = $this->label_fetch('rss/so');
        echo $html;
    }

    public function sogou()
    {
        $html = $this->label_fetch('rss/sogou');
        echo $html;
    }

    public function bing()
    {
        $html = $this->label_fetch('rss/bing');
        echo $html;
    }

    public function sm()
    {
        $html = $this->label_fetch('rss/sm');
        echo $html;
    }

}
