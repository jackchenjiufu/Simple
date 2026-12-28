<?php $f = __DIR__ . "/api/v2/admin_database.php"; $c = "<?php
/**
 * v2/admin_database.php - v2 版本（转发到 v1 实现）
 * 后台「v2 接口迁移」创建
 */
require_once dirname(__DIR__) . "/admin_database.php";
"; file_put_contents($f, $c); echo "FWD OK
";