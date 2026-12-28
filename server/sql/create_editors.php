<?php
/**
 * create_editors.php — 创建10个编辑账号，每人一个标签
 * 密码统一: doo123456
 * 用法: php create_editors.php
 */
require __DIR__ . '/../config/Database.php';

$db = new Database();
$pdo = $db->getConnection();

$PASS = 'doo123456';
$hash = password_hash($PASS, PASSWORD_DEFAULT);
$avatar = 'http://139.196.185.197:7070/doo/server/uploads/default_avatar.png';

$accounts = [
    ['username' => 'weibo_editor',    'nickname' => '微博小编',     'tag' => '微博'],
    ['username' => 'douyin_editor',   'nickname' => '抖音小编',     'tag' => '抖音'],
    ['username' => 'toutiao_editor',  'nickname' => '头条小编',     'tag' => '头条'],
    ['username' => 'zhihu_editor',    'nickname' => '知乎小编',     'tag' => '知乎'],
    ['username' => 'rednote_editor',  'nickname' => '小红书小编',   'tag' => '小红书'],
    ['username' => 'intl_editor',     'nickname' => '国际新闻小编', 'tag' => '国际新闻'],
    ['username' => 'hn_editor',       'nickname' => 'HN小编',      'tag' => 'HackerNews'],
    ['username' => 'jttoutiao_editor','nickname' => '今日头条小编', 'tag' => '今日头条'],
    ['username' => 'notice_editor',   'nickname' => '公告小编',     'tag' => '公告'],
    ['username' => 'life_editor',     'nickname' => '生活小编',     'tag' => '生活'],
];

$ins = $pdo->prepare(
    'INSERT INTO users (username, password, role, nickname, avatar, followers, created_at)
     VALUES (:u, :p, :r, :n, :a, 100, NOW())
     ON DUPLICATE KEY UPDATE nickname = VALUES(nickname), role = VALUES(role)'
);

$ok = 0; $exists = 0;
foreach ($accounts as $acc) {
    $ins->execute([
        ':u' => $acc['username'],
        ':p' => $hash,
        ':r' => 'editor',
        ':n' => $acc['nickname'],
        ':a' => $avatar,
    ]);
    if ($ins->rowCount() === 0) {
        $exists++; // 已存在则更新了昵称/角色
    } else {
        $ok++;
    }
    echo "{$acc['username']}  ->  {$acc['nickname']}  (标签: {$acc['tag']})\n";
}
echo "完成: 新建 {$ok} 个, 已存在更新 {$exists} 个 | 统一密码: {$PASS}\n";
