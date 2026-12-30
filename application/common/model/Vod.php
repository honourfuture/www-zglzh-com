<?php
namespace app\common\model;
use think\Db;
use think\Cache;
use app\common\util\Pinyin;
use app\common\validate\Vod as VodValidate;

class Vod extends Base {
    // 仅详情、静态生成和采集接口需要完整记录。卡片、榜单、筛选页不取任何 TEXT 列。
    const LIST_FIELDS = 'vod_id,type_id,type_id_1,group_id,vod_name,vod_sub,vod_en,vod_pic,vod_pic_thumb,vod_pic_slide,'
        . 'vod_actor,vod_director,vod_blurb,vod_remarks,vod_serial,vod_total,vod_year,vod_area,vod_lang,vod_class,'
        . 'vod_time,vod_time_add,vod_duration,vod_version,vod_state,vod_level,vod_isend,vod_color,vod_pubdate,'
        . 'vod_hits,vod_hits_day,vod_hits_week,vod_hits_month,vod_douban_score,vod_score,vod_douban_id';
    const SHOW_PAGES = 100;

    // 设置数据表（不含前缀）
    protected $name = 'vod';

    // 定义时间戳字段名
    protected $createTime = '';
    protected $updateTime = '';

    // 自动完成
    protected $auto       = [];
    protected $insert     = [];
    protected $update     = [];

    // 上线时可以先更新模板，再由 CLI 创建信号表。每次请求只探测一次。
    public static function hasSignals()
    {
        static $available = null;
        if ($available === null) {
            try {
                Db::name('VodSignal')->field('signal_vod_id,tmdb_score,rank_week,rank_popular')
                    ->where('1=0')->select();
                $available = true;
            } catch (\Exception $e) {
                $available = false;
            }
        }
        return $available;
    }

    // 海螺页面和 AJAX 共用相同口径。旧 vod_score 和投票统计都可能是随机数。
    public static function withPublicScores(array $rows)
    {
        $ids = [];
        foreach ($rows as &$row) {
            $score = (float)$row['vod_douban_score'];
            if ($score <= 0 || $score > 10) {
                $row['vod_douban_score'] = 0;
                if (!array_key_exists('tmdb_score', $row)) {
                    $ids[] = (int)$row['vod_id'];
                }
            }
        }
        unset($row);
        $tmdb = [];
        if ($ids && self::hasSignals()) {
            foreach (array_chunk(array_unique($ids), 100) as $batch) {
                $tmdb += Db::name('VodSignal')->where('signal_vod_id', 'in', $batch)
                    ->column('tmdb_score', 'signal_vod_id');
            }
        }
        foreach ($rows as &$row) {
            $score = (float)$row['vod_douban_score'];
            $source = '豆瓣';
            if (!$score) {
                $score = (float)($row['tmdb_score'] ?? $tmdb[$row['vod_id']] ?? 0);
                $score = $score > 0 && $score <= 10 ? $score : 0;
                $source = $score ? 'TMDB' : '';
            }
            $row['display_score'] = $score ? number_format($score, 1, '.', '') : 0;
            $row['score_source'] = $source;
        }
        unset($row);
        return $rows;
    }

    public function countData($where, $bind = null)
    {
        return (new VodListQuery($where, $bind))->count();
    }

    private function listResult($list, $page, $limit, $total, $addition)
    {
        if ($list && $addition) {
            $types = model('Type')->getCache('type_list');
            $groups = model('Group')->getCache('group_list');
            foreach ($list as &$row) {
                if (!empty($row['type_id'])) {
                    $row['type'] = $types[$row['type_id']] ?? [];
                    $row['type_1'] = $types[$row['type']['type_pid'] ?? 0] ?? [];
                }
                if (!empty($row['group_id'])) {
                    $row['group'] = $groups[$row['group_id']] ?? [];
                }
            }
            unset($row);
        }
        return ['code'=>1, 'msg'=>lang('data_list'), 'page'=>$page, 'pagecount'=>ceil($total/$limit),
            'limit'=>$limit, 'total'=>$total, 'list'=>$list];
    }

    public function listData($where,$order,$page=1,$limit=20,$start=0,$field=self::LIST_FIELDS,$addition=1,$totalshow=1,$bind=null)
    {
        $where = is_array($where) ? $where : json_decode($where, true);
        $query = new VodListQuery($where, $bind);
        $limit = max(1, (int)$limit);
        $offset = $limit * max(0, (int)$page - 1) + max(0, (int)$start);
        $total = $totalshow ? $query->count() : 0;
        $ids = $query->ids($order, $offset, $limit);
        return $this->listResult($query->rows($ids, $field), $page, $limit, $total, $addition);
    }

    public function listRepeatData($where,$order,$page=1,$limit=20,$start=0,$field=self::LIST_FIELDS,$addition=1)
    {
        $where = is_array($where) ? $where : json_decode($where, true);
        $where['_string'] = (empty($where['_string']) ? '' : '(' . $where['_string'] . ') AND ')
            . 'vod_name IN (SELECT name1 FROM ' . config('database.prefix') . 'tmpvod)';
        return $this->listData($where, $order, $page, $limit, $start, $field, $addition);
    }

    // 冷查只扫演员索引中的字符串。在 PHP 中按完整成员精确比较，复用跨分类的 ID 集合。
    private static function actorIds(string $actor): array
    {
        if ($actor === '' || strpos(mac_format_text($actor, true), ',') !== false) {
            return [];
        }
        return VodListCache::remember('count:actor:' . $actor, 600, static function () use ($actor) {
            $credits = Db::name('Vod')->where('LOCATE(BINARY :actor, BINARY vod_actor) > 0', ['actor' => $actor])
                ->column('vod_actor');
            $matches = [];
            foreach (array_unique($credits) as $credit) {
                foreach (preg_split('~[,，、/|]~u', $credit) as $name) {
                    if (preg_replace('/^[\s　]+|[\s　]+$/u', '', $name) === $actor) {
                        $matches[$credit] = true;
                        break;
                    }
                }
            }
            $ids = [];
            foreach (array_chunk(array_keys($matches), 100) as $batch) {
                $rows = Db::name('Vod')->where('vod_actor', 'in', $batch)->field('vod_id,vod_actor')->select();
                foreach ($rows as $row) {
                    // SQL 排序规则可能忽略大小写或尾部空格。
                    if (isset($matches[$row['vod_actor']])) {
                        $ids[$row['vod_id']] = true;
                    }
                }
            }
            return array_keys($ids);
        });
    }

    private static function restrictIds(array &$where, array $ids)
    {
        if (isset($where['vod_id'])) {
            list($operator, $values) = $where['vod_id'];
            $ids = $operator === 'in' ? array_intersect($ids, $values) : array_diff($ids, $values);
        }
        $where['vod_id'] = ['in', array_values(array_unique($ids))];
    }

    public function listCacheData($lp)
    {
        if(!is_array($lp)){
            $lp = json_decode($lp,true);
        }

        $order = $lp['order'] ?? '';
        $by = $lp['by'] ?? '';
        $type = $lp['type'] ?? '';
        $ids = $lp['ids'] ?? '';
        $rel = $lp['rel'] ?? '';
        $paging = $lp['paging'] ?? '';
        $pageurl = $lp['pageurl'] ?? '';
        $show = $pageurl === 'vod/show';
        $level = $lp['level'] ?? '';
        $area = $lp['area'] ?? '';
        $lang = $lp['lang'] ?? '';
        $state = $lp['state'] ?? '';
        $wd = $lp['wd'] ?? '';
        $tag = $lp['tag'] ?? '';
        $class = $lp['class'] ?? '';
        $letter = $lp['letter'] ?? '';
        $actor = $lp['actor'] ?? '';
        $director = $lp['director'] ?? '';
        $version = $lp['version'] ?? '';
        $year = $lp['year'] ?? '';
        $start = abs((int)($lp['start'] ?? 0));
        $num = abs((int)($lp['num'] ?? 0));
        $half = abs((int)($lp['half'] ?? 0));
        $weekday = $lp['weekday'] ?? '';
        $tv = $lp['tv'] ?? '';
        $timeadd = $lp['timeadd'] ?? '';
        $timehits = $lp['timehits'] ?? '';
        $time = $lp['time'] ?? '';
        $hitsmonth = $lp['hitsmonth'] ?? '';
        $hitsweek = $lp['hitsweek'] ?? '';
        $hitsday = $lp['hitsday'] ?? '';
        $hits = $lp['hits'] ?? '';
        $not = $lp['not'] ?? '';
        $cachetime = $lp['cachetime'] ?? '';
        $isend = $lp['isend'] ?? '';
        $plot = $lp['plot'] ?? '';
        $typenot = $lp['typenot'] ?? '';
        $name = $lp['name'] ?? '';

        $page = 1;
        $where=[];
        $totalshow = 0;

        if(empty($num)){
            $num = 20;
        }
        if($start>1){
            $start--;
        }

        if(!in_array($paging, ['yes', 'no'])) {
            $paging = 'no';
        }

        $param = mac_param_url();
        if($paging=='yes') {
            $param = mac_search_len_check($param);
            $totalshow = 1;
            if ($show && !self::validShowFilters($param)) {
                abort(404, lang('page_not_found'));
            }
            if(!empty($param['id'])){
                //$type = intval($param['id']);
            }
            if(!empty($param['level'])){
                $level = $param['level'];
            }
            if(!empty($param['ids'])){
                $ids = $param['ids'];
            }
            if(!empty($param['tid'])) {
                $tid = intval($param['tid']);
            }
            if(!empty($param['year'])){
                if(strlen($param['year'])==4){
                    $year = intval($param['year']);
                }
                elseif(strlen($param['year'])==9){
                    $s=substr($param['year'],0,4);
                    $e=substr($param['year'],5,4);
                    $s1 = intval($s);$s2 = intval($e);
                    if($s1>$s2){
                        $s1 = intval($e);$s2 = intval($s);
                    }

                    $tmp=[];
                    for($i=$s1;$i<=$s2;$i++){
                        $tmp[] = $i;
                    }
                    $year = join(',',$tmp);
                }
            }
            if(!empty($param['area'])){
                $area = $param['area'];
            }
            if(!empty($param['lang'])){
                $lang = $param['lang'];
            }
            if(!empty($param['tag'])){
                $tag = $param['tag'];
            }
            if(!empty($param['class'])){
                $class = $param['class'];
            }
            if(!empty($param['state'])){
                $state = $param['state'];
            }
            if(!empty($param['letter'])){
                $letter = $param['letter'];
            }
            if(!empty($param['version'])){
                $version = $param['version'];
            }
            if(!empty($param['actor'])){
                $actor = $param['actor'];
            }
            if(!empty($param['director'])){
                $director = $param['director'];
            }
            if(!empty($param['wd'])){
                $wd = $param['wd'];
            }
            if(!empty($param['name'])){
                $name = $param['name'];
            }
            if(!empty($param['by'])){
                $by = $param['by'];
            }
            if(!empty($param['order'])){
                $order = $param['order'];
            }
            if(!empty($param['page'])){
                $page = intval($param['page']);
            }
            if(isset($param['isend'])){
                $isend = intval($param['isend']);
            }

            foreach($param as $k=>$v){
                if(empty($v)){
                    unset($param[$k]);
                }
            }
            if(empty($pageurl)){
                $pageurl = 'vod/type';
            }
            $param['page'] = 'PAGELINK';

            if($pageurl=='vod/type' || $pageurl=='vod/show'){
                $type = intval( $GLOBALS['type_id'] );
                $type_list = model('Type')->getCache('type_list');
                $type_info = $type_list[$type];
                $flag='type';
                if($pageurl == 'vod/show'){
                    $flag='show';
                }
                $pageurl = mac_url_type($type_info,$param,$flag);
            }
            else{
                $pageurl = mac_url($pageurl,$param);
            }
        }
        $where['vod_status'] = ['eq',1];
        if(!empty($ids)) {
            if($ids!='all'){
                $where['vod_id'] = ['in',explode(',',$ids)];
            }
        }
        if(!empty($not)){
            $where['vod_id'] = ['not in',explode(',',$not)];
        }
        if(!empty($rel)){
            $tmp = explode(',',$rel);
            if(is_numeric($rel) || mac_array_check_num($tmp)==true  ){
                $where['vod_id'] = ['in',$tmp];
            }
            else{
                $where['vod_rel_vod'] = ['like', mac_like_arr($rel),'OR'];
            }
        }
        if(!empty($level)) {
            if($level=='all'){
                $level = '1,2,3,4,5,6,7,8,9';
            }
            $where['vod_level'] = ['in',explode(',',$level)];
        }
        if(!empty($year)) {
            $where['vod_year'] = ['in',explode(',',$year)];
        }
        if(!empty($area)) {
            $where['vod_area'] = ['in',explode(',',$area)];
        }
        if(!empty($lang)) {
            $where['vod_lang'] = ['in',explode(',',$lang)];
        }
        if(!empty($state)) {
            $where['vod_state'] = ['in',explode(',',$state)];
        }
        if(!empty($version)) {
            $where['vod_version'] = ['in',explode(',',$version)];
        }
        if(!empty($weekday)){
            //$where['vod_weekday'] = ['in',explode(',',$weekday)];
            $where['vod_weekday'] = ['like', mac_like_arr($weekday),'OR'];
        }
        if(!empty($tv)){
            $where['vod_tv'] = ['in',explode(',',$tv)];
        }
        if(!empty($timeadd)){
            $s = intval(strtotime($timeadd));
            $where['vod_time_add'] =['gt',$s];
        }
        if(!empty($timehits)){
            $s = intval(strtotime($timehits));
            $where['vod_time_hits'] =['gt',$s];
        }
        if(!empty($time)){
            $s = intval(strtotime($time));
            $where['vod_time'] =['gt',$s];
        }
        if(!empty($letter)){
            if(substr($letter,0,1)=='0' && substr($letter,2,1)=='9'){
                $letter='0,1,2,3,4,5,6,7,8,9';
            }
            $where['vod_letter'] = ['in',explode(',',$letter)];
        }
        if(!empty($type)) {
            if($type=='current'){
                $type = intval( $GLOBALS['type_id'] );
            }
            if($type!='all') {
                $tmp_arr = explode(',',$type);
                $type_list = model('Type')->getCache('type_list');
                $type = [];
                foreach($type_list as $k2=>$v2){
                    if(in_array($v2['type_id'].'',$tmp_arr) || in_array($v2['type_pid'].'',$tmp_arr)){
                        $type[]=$v2['type_id'];
                    }
                }
                $type = array_unique($type);
                $where['type_id'] = ['in', implode(',',$type) ];
            }
        }
        if(!empty($typenot)){
            $where['type_id'] = ['not in',$typenot];
        }
        if(!empty($tid)) {
            $where['type_id|type_id_1'] = ['eq',$tid];
        }

        if(!empty($hitsmonth)){
            $tmp = explode(' ',$hitsmonth);
            if(count($tmp)==1){
                $where['vod_hits_month'] = ['gt', $tmp[0]];
            }
            else{
                $where['vod_hits_month'] = [$tmp[0],$tmp[1]];
            }
        }
        if(!empty($hitsweek)){
            $tmp = explode(' ',$hitsweek);
            if(count($tmp)==1){
                $where['vod_hits_week'] = ['gt', $tmp[0]];
            }
            else{
                $where['vod_hits_week'] = [$tmp[0],$tmp[1]];
            }
        }
        if(!empty($hitsday)){
            $tmp = explode(' ',$hitsday);
            if(count($tmp)==1){
                $where['vod_hits_day'] = ['gt', $tmp[0]];
            }
            else{
                $where['vod_hits_day'] = [$tmp[0],$tmp[1]];
            }
        }
        if(!empty($hits)){
            $tmp = explode(' ',$hits);
            if(count($tmp)==1){
                $where['vod_hits'] = ['gt', $tmp[0]];
            }
            else{
                $where['vod_hits'] = [$tmp[0],$tmp[1]];
            }
        }

        if(in_array($isend,['0','1'])){
            $where['vod_isend'] = $isend;
        }

        $exact = null;
        if (array_key_exists('actorexact', $lp)) {
            $actor = '';
            $exact = is_string($lp['actorexact']) ? (string)preg_replace('/^\s+|\s+$/u', '', $lp['actorexact']) : '';
        }
        $search = [];
        if (!empty($wd)) {
            $role = 'vod_name';
            if (!empty($GLOBALS['config']['app']['search_vod_rule'])) {
                $role .= '|' . $GLOBALS['config']['app']['search_vod_rule'];
            }
            $search[] = [$role, $wd, false, ['like', '%' . $wd . '%']];
        }
        foreach (['vod_name'=>$name, 'vod_tag'=>$tag, 'vod_class'=>$class, 'vod_actor'=>$actor, 'vod_director'=>$director] as $field=>$value) {
            if (!empty($value)) {
                $search[] = [$field, $value, $field !== 'vod_name', ['like', mac_like_arr($value), 'OR']];
            }
        }
        if(in_array($plot,['0','1'])){
            $where['vod_plot'] = $plot;
        }

        if(defined('ENTRANCE') && ENTRANCE == 'index' && !empty($GLOBALS['config']['app']['popedom_filter'])){
            $type_ids = mac_get_popedom_filter($GLOBALS['user']['group']['group_type']);
            if(!empty($type_ids)){
                if(!empty($where['type_id'])){
                    $where['type_id'] = [ $where['type_id'],['not in', explode(',',$type_ids)] ];
                }
                else{
                    $where['type_id'] = ['not in', explode(',',$type_ids)];
                }
            }
        }
        if (!in_array($by, ['id','time','time_add','score','hits','hits_day','hits_week','hits_month','up','down','level','rnd'], true)
            || ($by === 'rnd' && $totalshow)) {
            $by = 'time';
        }
        $order = $order === 'asc' ? 'asc' : 'desc';
        $rank = ($lp['fields'] ?? '') === 'rank' && in_array($by, ['hits','hits_month','hits_week'], true);
        $ttl = (int)($cachetime ?: ($GLOBALS['config']['app']['cache_time'] ?? 0));
        $ttl = $ttl > 0 ? min($ttl, 60) : 60;
        $optimise = $search && model('VodSearch')->isFrontendEnabled();
        // 不含 pageurl、跟踪参数、随机起点。权限已反映在 where 中，页码、排序、榜单口径分别隔离。
        $key = serialize([$where, $search, $optimise, $exact, $order, $by, $rank, $totalshow, $page, $num, $start,
            in_array($by, ['hits_week','hits_month'], true) ? date('Ymd') : '']);
        $res = VodListCache::remember(($show ? 'show:' : 'list:') . $key, $ttl, function () use (
            $where, $search, $optimise, $exact, $by, $order, $rank, $totalshow, $page, $num, $start
        ) {
            foreach ($search as $filter) {
                list($field, $word, $multiple, $like) = $filter;
                if ($optimise) {
                    $model = model('VodSearch');
                    $ids = $model->getResultIdList($word, $field, $multiple);
                    if (count($ids) <= $model->maxIdCount) {
                        self::restrictIds($where, $ids);
                        continue;
                    }
                }
                $where[$field] = $like;
            }
            if ($exact !== null) {
                self::restrictIds($where, self::actorIds($exact));
            }
            $query = new VodListQuery($where);
            $total = 0;
            if ($totalshow) {
                // 筛选条件相同的页和排序复用精确统计，不为计数联表。
                $total = VodListCache::remember('count:vod:' . serialize($where), 120, [$query, 'count']);
            }
            $offset = ($page - 1) * $num + $start;
            if ($totalshow && $total <= 1000 && ($search || isset($where['vod_area']) || isset($where['vod_lang'])
                || isset($where['vod_year']) || isset($where['vod_letter']))) {
                $query->narrowCandidates();
            }
            $ids = $query->publicIds($by, $order, $rank, (bool)$totalshow, $offset, $num);
            $rows = self::withPublicScores($query->rows($ids, self::LIST_FIELDS, $by));
            return $this->listResult($rows, $page, $num, $total, true);
        });
        $res['pageurl'] = $pageurl;
        $res['half'] = $half;
        if ($show) {
            $res['pagecount'] = min(self::SHOW_PAGES, $res['pagecount']);
        }
        return $res;
    }

    public static function validShowFilters(array $param): bool
    {
        if (($param['page'] ?? 1) > self::SHOW_PAGES || substr_count($param['ids'] ?? '', ',') >= 100) {
            return false;
        }
        $year = $param['year'] ?? '';
        if (strlen($year) === 9 && abs((int)substr($year, 5) - (int)substr($year, 0, 4)) > 100) {
            return false;
        }
        foreach (['area','lang','letter','class','tag','state','version','actor','director','name','wd'] as $field) {
            if (substr_count($param[$field] ?? '', ',') > 9) {
                return false;
            }
        }
        return true;
    }

    public function infoData($where,$field='*',$cache=0)
    {
        if(empty($where) || !is_array($where)){
            return ['code'=>1001,'msg'=>lang('param_err')];
        }
        $data_cache = false;
        $key = $GLOBALS['config']['app']['cache_flag']. '_'.'vod_detail_'.$where['vod_id'][1].'_'.$where['vod_en'][1];
        if($where['vod_id'][0]=='eq' || $where['vod_en'][0]=='eq'){
            $data_cache = true;
        }
        if($GLOBALS['config']['app']['cache_core']==1 && $data_cache) {
            $info = Cache::get($key);
        }

        if($GLOBALS['config']['app']['cache_core']==0 || $cache==0 || empty($info['vod_id'])) {
            $info = $this->field($field)->where($where)->find();
            if (empty($info)) {
                return ['code' => 1002, 'msg' => lang('obtain_err')];
            }
            $info = $info->toArray();
            $info['vod_play_list']=[];
            $info['vod_down_list']=[];
            $info['vod_plot_list']=[];
            $info['vod_pic_screenshot_list']=[];

            if (!empty($info['vod_play_from'])) {
                $info['vod_play_list'] = mac_play_list($info['vod_play_from'], $info['vod_play_url'], $info['vod_play_server'], $info['vod_play_note'], 'play');
            }
            if (!empty($info['vod_down_from'])) {
                $info['vod_down_list'] = mac_play_list($info['vod_down_from'], $info['vod_down_url'], $info['vod_down_server'], $info['vod_down_note'], 'down');
            }
            if (!empty($info['vod_plot_name'])) {
                $info['vod_plot_list'] = mac_plot_list($info['vod_plot_name'], $info['vod_plot_detail']);
            }
            if(!empty($info['vod_pic_screenshot'])){
                $info['vod_pic_screenshot_list'] = mac_screenshot_list($info['vod_pic_screenshot']);
            }


            //分类
            if (!empty($info['type_id'])) {
                $type_list = model('Type')->getCache('type_list');
                $info['type'] = $type_list[$info['type_id']];
                $info['type_1'] = $type_list[$info['type']['type_pid']];
            }
            //用户组
            if (!empty($info['group_id'])) {
                $group_list = model('Group')->getCache('group_list');
                $info['group'] = $group_list[$info['group_id']];
            }
            if($GLOBALS['config']['app']['cache_core']==1 && $data_cache && $cache==1) {
                Cache::set($key, $info);
            }
        }
        return ['code'=>1,'msg'=>lang('obtain_ok'),'info'=>$info];
    }

    public function saveData($data)
    {
        $validate = \think\Loader::validate('Vod');
        if(!$validate->check($data)){
            return ['code'=>1001,'msg'=>lang('param_err').'：'.$validate->getError() ];
        }
        $key = 'vod_detail_'.$data['vod_id'];
        Cache::rm($key);
        $key = 'vod_detail_'.$data['vod_en'];
        Cache::rm($key);
        $key = 'vod_detail_'.$data['vod_id'].'_'.$data['vod_en'];
        Cache::rm($key);

        $type_list = model('Type')->getCache('type_list');
        $type_info = $type_list[$data['type_id']];
        $data['type_id_1'] = $type_info['type_pid'];

        if(empty($data['vod_en'])){
            $data['vod_en'] = Pinyin::get($data['vod_name']);
        }

        if(empty($data['vod_letter'])){
            $data['vod_letter'] = strtoupper(substr($data['vod_en'],0,1));
        }

        if(!empty($data['vod_content'])) {
            $pattern_src = '/<img[\s\S]*?src\s*=\s*[\"|\'](.*?)[\"|\'][\s\S]*?>/';
            @preg_match_all($pattern_src, $data['vod_content'], $match_src1);
            if (!empty($match_src1)) {
                foreach ($match_src1[1] as $v1) {
                    $v2 = str_replace($GLOBALS['config']['upload']['protocol'] . ':', 'mac:', $v1);
                    $data['vod_content'] = str_replace($v1, $v2, $data['vod_content']);
                }
            }
            unset($match_src1);
        }

        if(empty($data['vod_blurb'])){
            $data['vod_blurb'] = mac_substring( strip_tags($data['vod_content']) ,100);
        }

        if(empty($data['vod_play_url'])){
            $data['vod_play_url'] = '';
        }
        if(empty($data['vod_down_url'])){
            $data['vod_down_url'] = '';
        }
        if(!empty($data['vod_pic_screenshot'])){
            $data['vod_pic_screenshot'] = str_replace( array(chr(10),chr(13)), array('','#'),$data['vod_pic_screenshot']);
        }
        if(!empty($data['vod_play_from'])) {
            $data['vod_play_from'] = join('$$$', $data['vod_play_from']);
            $data['vod_play_server'] = join('$$$', $data['vod_play_server']);
            $data['vod_play_note'] = join('$$$', $data['vod_play_note']);
            $data['vod_play_url'] = join('$$$', $data['vod_play_url']);
            $data['vod_play_url'] = str_replace( array(chr(10),chr(13)), array('','#'),$data['vod_play_url']);
        }
        else{
            $data['vod_play_from'] = '';
            $data['vod_play_server'] = '';
            $data['vod_play_note'] = '';
            $data['vod_play_url'] = '';
        }

        if(!empty($data['vod_down_from'])) {
            $data['vod_down_from'] = join('$$$', $data['vod_down_from']);
            $data['vod_down_server'] = join('$$$', $data['vod_down_server']);
            $data['vod_down_note'] = join('$$$', $data['vod_down_note']);
            $data['vod_down_url'] = join('$$$', $data['vod_down_url']);
            $data['vod_down_url'] = str_replace(array(chr(10),chr(13)), array('','#'),$data['vod_down_url']);
        }else{
            $data['vod_down_from']='';
            $data['vod_down_server']='';
            $data['vod_down_note']='';
            $data['vod_down_url']='';
        }
        
        if($data['uptime']==1){
            $data['vod_time'] = time();
        }
        if($data['uptag']==1){
            $data['vod_tag'] = mac_get_tag($data['vod_name'], $data['vod_content']);
        }
        unset($data['uptime']);
        unset($data['uptag']);

        $data = VodValidate::formatDataBeforeDb($data);
        if(!empty($data['vod_id'])){
            $where=[];
            $where['vod_id'] = ['eq',$data['vod_id']];
            $res = $this->allowField(true)->where($where)->update($data);
        }
        else{
            $data['vod_plot'] = 0;
            $data['vod_plot_name']='';
            $data['vod_plot_detail']='';
            $data['vod_time_add'] = time();
            $data['vod_time'] = time();
            $res = $this->allowField(true)->insert($data, false, true);
            if ($res > 0 && model('VodSearch')->isFrontendEnabled()) {
                model('VodSearch')->checkAndUpdateTopResults(['vod_id' => $res] + $data);
            }
        }
        if(false === $res){
            return ['code'=>1002,'msg'=>lang('save_err').'：'.$this->getError() ];
        }
        return ['code'=>1,'msg'=>lang('save_ok')];
    }

    public function savePlot($data)
    {
        $validate = \think\Loader::validate('Vod');
        if(!$validate->check($data)){
            return ['code'=>1001,'msg'=>lang('param_err').'：'.$validate->getError() ];
        }
        $key = 'vod_detail_'.$data['vod_id'];
        Cache::rm($key);
        $key = 'vod_detail_'.$data['vod_en'];
        Cache::rm($key);
        $key = 'vod_detail_'.$data['vod_id'].'_'.$data['vod_en'];
        Cache::rm($key);

        if(!empty($data['vod_plot_name'])) {
            $data['vod_plot'] = 1;
            $data['vod_plot_name'] = join('$$$', $data['vod_plot_name']);
            $data['vod_plot_detail'] = join('$$$', $data['vod_plot_detail']);
        }else{
            $data['vod_plot'] = 0;
            $data['vod_plot_name']='';
            $data['vod_plot_detail']='';
        }

        if(!empty($data['vod_id'])){
            $where=[];
            $where['vod_id'] = ['eq',$data['vod_id']];
            $res = $this->allowField(true)->where($where)->update($data);
        }
        else{
            $res = false;
        }
        if(false === $res){
            return ['code'=>1002,'msg'=>lang('save_err').'：'.$this->getError() ];
        }
        return ['code'=>1,'msg'=>lang('save_ok')];
    }

    public function delData($where)
    {
        $list = $this->listData($where, '', 1, 9999, 0, 'vod_id,type_id,vod_name,vod_en,vod_time,vod_pic,vod_pic_thumb,vod_pic_slide', 1, 0);
        if($list['code'] !==1){
            return ['code'=>1001,'msg'=>lang('del_err').'：'.$this->getError() ];
        }
        $path = './';
        foreach($list['list'] as $k=>$v){
            $pic = $path.$v['vod_pic'];
            if(file_exists($pic) && (substr($pic,0,8) == "./upload") || count( explode("./",$pic) ) ==1){
                unlink($pic);
            }
            $pic = $path.$v['vod_pic_thumb'];
            if(file_exists($pic) && (substr($pic,0,8) == "./upload") || count( explode("./",$pic) ) ==1){
                unlink($pic);
            }
            $pic = $path.$v['vod_pic_slide'];
            if(file_exists($pic) && (substr($pic,0,8) == "./upload") || count( explode("./",$pic) ) ==1){
                unlink($pic);
            }
            if($GLOBALS['config']['view']['vod_detail'] ==2 ){
                $lnk = mac_url_vod_detail($v);
                $lnk = reset_html_filename($lnk);
                if(file_exists($lnk)){
                    unlink($lnk);
                }
            }
        }
        $res = $this->where($where)->delete();
        if($res===false){
            return ['code'=>1002,'msg'=>lang('del_err').'：'.$this->getError() ];
        }
        return ['code'=>1,'msg'=>lang('del_ok')];
    }

    public function fieldData($where,$update)
    {
        if(!is_array($update)){
            return ['code'=>1001,'msg'=>lang('param_err')];
        }

        $res = $this->allowField(true)->where($where)->update($update);
        if($res===false){
            return ['code'=>1001,'msg'=>lang('set_err').'：'.$this->getError() ];
        }

        $list = $this->field('vod_id,vod_name,vod_en')->where($where)->select();
        foreach($list as $k=>$v){
            $key = 'vod_detail_'.$v['vod_id'];
            Cache::rm($key);
            $key = 'vod_detail_'.$v['vod_en'];
            Cache::rm($key);
        }

        return ['code'=>1,'msg'=>lang('set_ok')];
    }

    public function updateToday($flag='vod')
    {
        $today = strtotime(date('Y-m-d'));
        $where = [];
        $where['vod_time'] = ['gt',$today];
        if($flag=='type'){
            $ids = $this->where($where)->column('type_id');
        }
        else{
            $ids = $this->where($where)->column('vod_id');
        }
        if(empty($ids)){
            $ids = [];
        }else{
            $ids = array_unique($ids);
        }
        return ['code'=>1,'msg'=>lang('obtain_ok'),'data'=> join(',',$ids) ];
    }

}
