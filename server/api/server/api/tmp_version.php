<?php
require_once __DIR__ . "/../config/Database.php";
$db = (new Database())->getConnection();
$stmt = $db->prepare("INSERT INTO app_versions (version, description, created_at) VALUES (?, ?, NOW())");
$version = $_POST["version"] ?? "1.2.4";
$desc = $_POST["description"] ?? "热更新改为后台静默下载，下次启动自动安装";
$stmt->execute([$version, $desc]);
echo json_encode(["code"=>200,"message"=>"ok","version"=>$version]);

