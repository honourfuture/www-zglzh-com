<?php
// php scripts/tests/video-tag-ddl.php --local-temp
// 每张表都仅存在于本次非持久连接，测试不读取或更新任何业务表。
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
if (array_slice($argv, 1) !== ['--local-temp']) {
    fwrite(STDERR, "仅可显式传入 --local-temp 运行本地临时表测试\n");
    exit(2);
}

function checkTagDdl($condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

try {
    $root = dirname(__DIR__, 2);
    $config = require $root . '/application/database.php';
    $port = (string)$config['hostport'];
    $name = $config['database'];
    checkTagDdl($config['type'] === 'mysql' && $config['dsn'] === ''
        && in_array($config['hostname'], ['127.0.0.1', 'localhost'], true)
        && preg_match('/^[a-zA-Z0-9_-]+$/D', $name)
        && ctype_digit($port) && (int)$port >= 1 && (int)$port <= 65535,
        '只允许本机 MySQL，数据库名和端口必须有效，禁止自定义 DSN');

    // 严格识别三条预期的表结构，只取括号内的定义。绝不直接执行文件中的建表语句。
    $sql = file_get_contents($root . '/docs/sql/2026-12-27-video-tags.sql');
    $statements = explode(';', trim(preg_replace('/^\s*--[^\r\n]*/m', '', $sql)));
    checkTagDdl(array_pop($statements) === '' && count($statements) === 3, '预期三条标签 DDL');
    $prefix = 'test_tag_' . bin2hex(random_bytes(10)) . '_';
    $definitions = [];
    foreach (['page', 'map', 'alias'] as $i => $part) {
        $pattern = "~^CREATE TABLE IF NOT EXISTS mac_vod_tag_$part (\\(.+\\) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4)$~sD";
        checkTagDdl(preg_match($pattern, trim($statements[$i]), $match) === 1, "无法确认 $part 表结构");
        $definitions[$prefix . $part] = $match[1];
    }
    $db = new PDO("mysql:host=127.0.0.1;port=$port;dbname=$name;charset=utf8mb4",
        $config['username'], $config['password'], [
            PDO::ATTR_PERSISTENT => false, PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::MYSQL_ATTR_MULTI_STATEMENTS => false, PDO::ATTR_EMULATE_PREPARES => false,
        ]);
    $version = $db->query('SELECT VERSION()')->fetchColumn();
    $db->exec("SET SESSION sql_mode='STRICT_ALL_TABLES,NO_ENGINE_SUBSTITUTION'");
    foreach ($definitions as $table => $definition) {
        $db->exec("CREATE TEMPORARY TABLE $table $definition");
    }
    [$page, $map, $alias] = array_keys($definitions);

    $insert = $db->prepare("INSERT INTO $page (tag_id,slug,tag_name,category_id,aliases,match_rules,
        seo_title,seo_keywords,seo_description,intro,faq,priority,status,active_version,valid_count,
        batch_id,content_hash,created_at,updated_at,checked_at)
        VALUES (?,?,?,1,'[]','{}','测试','[]','测试','测试','[]',50,?,1,6,'demo',REPEAT('a',64),NOW(),NOW(),NOW())");
    $insert->execute([1, 'test-action', '动作电影', 1]);
    $insert->execute([2, 'test-crime', '犯罪电影', 1]);
    $insert->execute([3, 'test-pending', '待审电影', 0]);
    $insertMap = $db->prepare("INSERT INTO $map (tag_id,version,vod_id,root_id,type_id,hot_rank,score_rank,new_rank)
        VALUES (?,?,?,1,6,?,?,?)");
    foreach ([[1, 1, 100], [1, 2, 200], [2, 1, 100], [3, 1, 100]] as [$tagId, $rev, $start]) {
        for ($rank = 1; $rank <= 6; ++$rank) {
            $insertMap->execute([$tagId, $rev, $start + $rank, $rank, 7 - $rank, ($rank + 2) % 6 + 1]);
        }
    }
    $db->exec("INSERT INTO $alias (word_key,tag_id,label) VALUES ('动作片',1,'动作片')");
    $duplicate = false;
    try {
        $db->exec("INSERT INTO $alias (word_key,tag_id,label) VALUES ('动作片',2,'动作片')");
    } catch (PDOException $e) {
        if ((int)($e->errorInfo[1] ?? 0) !== 1062) {
            throw $e;
        }
        $duplicate = true;
    }
    checkTagDdl($duplicate, '同义词不能同时归属两个标签');

    $join = "FROM $page p JOIN $map m ON m.tag_id=p.tag_id AND m.version=p.active_version WHERE p.status=1";
    $ids = static function (string $sql) use ($db): array {
        return array_map('intval', $db->query($sql)->fetchAll(PDO::FETCH_COLUMN));
    };
    $forward = "SELECT m.vod_id $join AND p.slug='test-action' ORDER BY m.";
    $reverse = "SELECT p.tag_id $join AND m.vod_id=101 ORDER BY p.tag_id";
    $owner = "SELECT tag_id FROM $alias WHERE word_key='动作片'";
    $hot = [101, 102, 103, 104, 105, 106];
    checkTagDdl($ids($forward . 'hot_rank') === $hot, '热度排序或版本隔离失败');
    checkTagDdl($ids($forward . 'score_rank') === array_reverse($hot), '评分排序错误');
    checkTagDdl($ids($forward . 'new_rank') === [104, 105, 106, 101, 102, 103], '最新排序错误');
    checkTagDdl($ids($reverse) === [1, 2] && $ids($owner) === [1], '反查含待审标签或别名归属错误');

    $db->beginTransaction();
    checkTagDdl($db->exec("UPDATE $page SET active_version=2 WHERE tag_id=1 AND active_version=1") === 1,
        '激活第二版失败');
    $db->exec("UPDATE $alias SET tag_id=2 WHERE word_key='动作片'");
    checkTagDdl($ids($forward . 'hot_rank') === [201, 202, 203, 204, 205, 206]
        && $ids($reverse) === [2] && $ids($owner) === [2], '切版后查到了历史映射');
    $db->rollBack();
    checkTagDdl($ids($forward . 'hot_rank') === $hot && $ids($reverse) === [1, 2] && $ids($owner) === [1],
        '回滚未恢复原映射或别名');
    echo "PASS MySQL $version 标签临时表 3 张，正反查、三种排序、别名唯一、切版及事务回滚\n";
} catch (Throwable $e) {
    $message = $e instanceof PDOException
        ? 'SQLSTATE ' . $e->getCode() . ' / MySQL ' . ($e->errorInfo[1] ?? '未知')
        : $e->getMessage();
    fwrite(STDERR, "标签临时表验证失败，$message\n");
    exit(1);
}
