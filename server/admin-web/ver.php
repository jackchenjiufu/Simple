<?php
require_once __DIR__ . "/../server/config/Database.php";
$db = (new Database())->getConnection();
$stmt = $db->prepare("INSERT INTO app_versions (version, description, created_at) VALUES (?, ?, NOW())");
$stmt->execute(["1.2.4", "热更新改为后台静默下载，下次启动自动安装"]);
echo json_encode(["code"=>200,"message"=>"ok"]);

