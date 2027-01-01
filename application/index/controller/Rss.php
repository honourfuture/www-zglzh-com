<?php
namespace app\index\controller;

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

    // 全量长尾独立分片。每次只复核请求中的主键范围，避免为每个分片建立整页缓存。
    public function longtail()
    {
        $model = model('VodLongtail');
        $page = request()->get(false)['page'] ?? null;
        $xml = '<?xml version="1.0" encoding="UTF-8"?>';
        $namespace = ' xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"';
        if ($page === null) {
            $base = mac_canonical_url(MAC_PATH . 'rss/longtail.xml');
            $xml .= '<sitemapindex' . $namespace . '>';
            foreach ($model->sitemapPages() as $number) {
                $xml .= '<sitemap><loc>' . htmlspecialchars($base . '?page=' . (int)$number, ENT_XML1 | ENT_QUOTES, 'UTF-8')
                    . '</loc></sitemap>';
            }
            echo $xml . '</sitemapindex>';
            return;
        }
        if (!is_scalar($page) || !preg_match('/^[1-9][0-9]{0,11}$/D', (string)$page)) {
            abort(404);
        }
        $xml .= '<urlset' . $namespace . '>';
        foreach ($model->sitemap(false, (int)$page) as $item) {
            $xml .= '<url><loc>' . htmlspecialchars($item['url'], ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</loc></url>';
        }
        echo $xml . '</urlset>';
    }

    // 与前台共用实时准入清单。先复核再读整页缓存，避免影片已下架而 XML 仍引用旧词或片单。
    private function feed(string $name): void
    {
        $feedItems = model('SeoFeed')->items($name);
        echo $this->landingPage('rss/' . $name, compact('feedItems'), []);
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
