<?php
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, POST, PUT, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

require_once __DIR__ . '/../config/Database.php';

// 会话认证
if (session_status() === PHP_SESSION_NONE) {
    require_once __DIR__ . '/../config/Session.php';
    Session::start();
}
$sessionUserId = $_SESSION['user_id'] ?? null;
if (!$sessionUserId) {
    http_response_code(401);
    echo json_encode(['code' => 401, 'message' => '请先登录']);
    exit;
}

$database = new Database();
$db = $database->getConnection();

// 加班记录表
$db->exec("CREATE TABLE IF NOT EXISTS overtime (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    date DATE NOT NULL,
    hours DECIMAL(5,2) NOT NULL DEFAULT 0,
    rate DECIMAL(8,2) NOT NULL DEFAULT 0,
    multiplier DECIMAL(3,1) NOT NULL DEFAULT 1.5,
    salary DECIMAL(10,2) NOT NULL DEFAULT 0,
    note VARCHAR(255) DEFAULT '',
    type VARCHAR(20) NOT NULL DEFAULT 'overtime' COMMENT 'overtime=加班费, comp=调休',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    INDEX idx_user_date (user_id, date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

// 费率配置表
$db->exec("CREATE TABLE IF NOT EXISTS overtime_config (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL UNIQUE,
    normal_rate DECIMAL(3,1) DEFAULT 1.5,
    weekend_rate DECIMAL(3,1) DEFAULT 2.0,
    holiday_rate DECIMAL(3,1) DEFAULT 3.0,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

// 薪资配置表
$db->exec("CREATE TABLE IF NOT EXISTS salary_config (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL UNIQUE,
    base_salary DECIMAL(10,2) DEFAULT 0 COMMENT '底薪',
    bonus DECIMAL(10,2) DEFAULT 0 COMMENT '奖金',
    performance_score DECIMAL(5,2) DEFAULT 0 COMMENT '绩效分',
    performance_rate DECIMAL(3,1) DEFAULT 1.0 COMMENT '绩效系数',
    overtime_rate DECIMAL(8,2) DEFAULT 30 COMMENT '加班时薪',
    social_insurance TINYINT(1) DEFAULT 1 COMMENT '五险一金(1=缴纳,0=不缴纳)',
    si_pension DECIMAL(4,2) DEFAULT 8 COMMENT '养老个人比例%',
    si_medical DECIMAL(4,2) DEFAULT 2 COMMENT '医疗个人比例%',
    si_unemployment DECIMAL(4,2) DEFAULT 0.5 COMMENT '失业个人比例%',
    si_housing DECIMAL(4,2) DEFAULT 8 COMMENT '公积金个人比例%',
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

// 兼容旧表：添加 month 列到 salary_config
try {
    $stmt = $db->query("SHOW COLUMNS FROM salary_config LIKE 'month'");
    if (!$stmt->fetch()) {
        $db->exec("ALTER TABLE salary_config ADD COLUMN month VARCHAR(7) NOT NULL DEFAULT '' COMMENT '月份 YYYY-MM' AFTER user_id, ADD UNIQUE KEY uk_user_month (user_id, month)");
        @$db->exec("ALTER TABLE salary_config DROP INDEX user_id");
    }
} catch (PDOException $e) {}

// 兼容旧表：添加 type 列到 overtime
try {
    $stmt = $db->query("SHOW COLUMNS FROM overtime LIKE 'type'");
    if (!$stmt->fetch()) {
        $db->exec("ALTER TABLE overtime ADD COLUMN type VARCHAR(20) NOT NULL DEFAULT 'overtime' COMMENT 'overtime=加班费, comp=调休' AFTER note");
        $db->exec("UPDATE overtime SET type = 'overtime' WHERE type IS NULL OR type = ''");
    }
} catch (PDOException $e) {}

$userId = $sessionUserId;
$method = $_SERVER['REQUEST_METHOD'];

// ═══ DEBUG: 列出所有加班记录（仅admin）═══
if ($method === 'GET' && isset($_GET['debug']) && $_GET['debug'] === 'all' && $userId == 3) {
    $stmt = $db->query("SELECT o.*, u.username FROM overtime o LEFT JOIN users u ON o.user_id = u.id ORDER BY o.user_id, o.date");
    $all = $stmt->fetchAll(PDO::FETCH_ASSOC);
    echo json_encode(['code'=>200, 'data'=>$all]);
    exit;
}

// php://input 只能读一次
$raw_input = file_get_contents('php://input');
$input = json_decode($raw_input, true);
if (!is_array($input)) $input = [];
$month = $_GET['month'] ?? date('Y-m');

// ====== 编辑加班记录 ======
if ($method === 'PUT' && isset($input['action']) && $input['action'] === 'update_overtime') {
    $id = (int)($input['id'] ?? 0);
    $date = $input['date'] ?? '';
    $hours = (float)($input['hours'] ?? 0);
    $rate = (float)($input['rate'] ?? 0);
    $multiplier = (float)($input['multiplier'] ?? 1.5);
    $note = $input['note'] ?? '';
    $type = $input['type'] ?? 'overtime';
    if (!$id || !$date || $hours <= 0 || $rate <= 0) {
        http_response_code(400);
        echo json_encode(['code'=>400,'message'=>'参数不完整']);
        exit;
    }
    $salary = round($hours * $rate * $multiplier, 2);
    $stmt = $db->prepare("UPDATE overtime SET date=?, hours=?, rate=?, multiplier=?, salary=?, note=?, type=? WHERE id=? AND user_id=?");
    $stmt->execute([$date, $hours, $rate, $multiplier, $salary, $note, $type, $id, $userId]);
    echo json_encode(['code'=>200, 'message'=>'更新成功', 'data'=>['salary'=>$salary]]);
    exit;
}

// ====== 薪资配置 ======
if ($method === 'PUT' && isset($input['action']) && $input['action'] === 'save_salary') {
    if (!$userId) { http_response_code(400); echo json_encode(['code'=>400,'message'=>'缺少用户ID']); exit; }

    $sMonth = $input['month'] ?? date('Y-m');
    $stmt = $db->prepare("INSERT INTO salary_config (user_id, month, base_salary, position_salary, seniority_allowance, bonus, performance_score, performance_rate, overtime_rate, social_insurance, si_pension, si_medical, si_unemployment, si_housing, si_base)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE base_salary=VALUES(base_salary), position_salary=VALUES(position_salary), seniority_allowance=VALUES(seniority_allowance), bonus=VALUES(bonus), performance_score=VALUES(performance_score), performance_rate=VALUES(performance_rate), overtime_rate=VALUES(overtime_rate), social_insurance=VALUES(social_insurance), si_pension=VALUES(si_pension), si_medical=VALUES(si_medical), si_unemployment=VALUES(si_unemployment), si_housing=VALUES(si_housing), si_base=VALUES(si_base)");
    $stmt->execute([
        $userId,
        $sMonth,
        $input['base_salary'] ?? 0,
        $input['position_salary'] ?? 0,
        $input['seniority_allowance'] ?? 0,
        $input['bonus'] ?? 0,
        $input['performance_score'] ?? 0,
        $input['performance_rate'] ?? 1.0,
        $input['overtime_rate'] ?? 30,
        $input['social_insurance'] ?? 1,
        $input['si_pension'] ?? 8,
        $input['si_medical'] ?? 2,
        $input['si_unemployment'] ?? 0.5,
        $input['si_housing'] ?? 8,
        $input['si_base'] ?? 5000
    ]);
    echo json_encode(['code'=>200,'message'=>'薪资配置保存成功']);
    exit;
}

// ====== 获取薪资配置 ======
$salaryConfig = null;
$salaryMonth = $_GET['month'] ?? date('Y-m');
// 先按月查
$stmt = $db->prepare("SELECT * FROM salary_config WHERE user_id = ? AND month = ?");
$stmt->execute([$userId, $salaryMonth]);
$salaryConfig = $stmt->fetch(PDO::FETCH_ASSOC);
// 按月查不到则查最新记录（兼容旧数据）
if (!$salaryConfig) {
    $stmt = $db->prepare("SELECT * FROM salary_config WHERE user_id = ? ORDER BY updated_at DESC LIMIT 1");
    $stmt->execute([$userId]);
    $salaryConfig = $stmt->fetch(PDO::FETCH_ASSOC);
}

// ====== GET ======
if ($method === 'GET') {
    $month = $_GET['month'] ?? date('Y-m');
    if (!$userId) { http_response_code(400); echo json_encode(['code'=>400,'message'=>'缺少用户ID']); exit; }

    // 获取该月记录（包含 type）
    $stmt = $db->prepare("SELECT id, date, hours, rate, multiplier, salary, note, type FROM overtime WHERE user_id = ? AND DATE_FORMAT(date, '%Y-%m') = ? ORDER BY date DESC");
    $stmt->execute([$userId, $month]);
    $records = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $totalHours = 0; $totalSalary = 0; $totalDays = 0;
    $compHours = 0;
    foreach ($records as $r) {
        if ($r['type'] === 'comp') {
            $compHours += (float)$r['hours'];
        } else {
            $totalHours += (float)$r['hours'];
            $totalSalary += (float)$r['salary'];
        }
    }
    // 加班天数：去重日期，只计 overtime 类型
    $overtimeDates = [];
    foreach ($records as $r) {
        if ($r['type'] !== 'comp') {
            $overtimeDates[$r['date']] = true;
        }
    }
    $totalDays = count($overtimeDates);

    // 调休余额 = 当月调休小时总和（按月单独算）
    $stmtComp = $db->prepare("SELECT COALESCE(SUM(hours), 0) as total FROM overtime WHERE user_id = ? AND type = 'comp' AND DATE_FORMAT(date, '%Y-%m') = ?");
    $stmtComp->execute([$userId, $month]);
    $compBalance = (float)$stmtComp->fetchColumn();

    // 计算总薪资
    $baseSalary = (float)($salaryConfig['base_salary'] ?? 0);
    $positionSalary = (float)($salaryConfig['position_salary'] ?? 0);
    $seniorityAllowance = (float)($salaryConfig['seniority_allowance'] ?? 0);
    $bonus = (float)($salaryConfig['bonus'] ?? 0);
    $perfScore = (float)($salaryConfig['performance_score'] ?? 0);
    $perfRate = (float)($salaryConfig['performance_rate'] ?? 1.0);
    $perfPay = $perfScore * $perfRate;
    // 五险一金计算（江苏标准）
    $socialDeduction = 0; $pensionDeduction = 0; $medicalDeduction = 0; $unemploymentDeduction = 0; $housingDeduction = 0;
    if ($salaryConfig && ($salaryConfig['social_insurance'] ?? 1) == 1) {
        $pensionRate = ($salaryConfig['si_pension'] ?? 8) / 100;
        $medicalRate = ($salaryConfig['si_medical'] ?? 2) / 100;
        $unempRate = ($salaryConfig['si_unemployment'] ?? 0.5) / 100;
        $housingRate = ($salaryConfig['si_housing'] ?? 8) / 100;
        // 使用独立的社保基数(si_base)，没有则回退到base_salary
        $siBase = (float)($salaryConfig['si_base'] ?? $baseSalary);
        $pensionDeduction = round($siBase * $pensionRate, 2);
        $medicalDeduction = round($siBase * $medicalRate, 2);
        $unemploymentDeduction = round($siBase * $unempRate, 2);
        $housingDeduction = round($siBase * $housingRate, 2);
        $socialDeduction = $pensionDeduction + $medicalDeduction + $unemploymentDeduction + $housingDeduction;
    }
    // 个人所得税计算（累计预扣法，简化月算）
    $taxableIncome = $baseSalary + $positionSalary + $seniorityAllowance + $bonus + $perfPay + $totalSalary - $socialDeduction - 5000; // 起征点5000
    $tax = 0;
    if ($taxableIncome > 0) {
        if ($taxableIncome <= 3000) { $tax = $taxableIncome * 0.03; }
        elseif ($taxableIncome <= 12000) { $tax = $taxableIncome * 0.1 - 210; }
        elseif ($taxableIncome <= 25000) { $tax = $taxableIncome * 0.2 - 1410; }
        elseif ($taxableIncome <= 35000) { $tax = $taxableIncome * 0.25 - 2660; }
        elseif ($taxableIncome <= 55000) { $tax = $taxableIncome * 0.3 - 4410; }
        elseif ($taxableIncome <= 80000) { $tax = $taxableIncome * 0.35 - 7160; }
        else { $tax = $taxableIncome * 0.45 - 15160; }
        $tax = max(0, round($tax, 2));
    }
    $totalPay = $baseSalary + $positionSalary + $seniorityAllowance + $bonus + $perfPay + $totalSalary - $socialDeduction - $tax;

    // 获取费率配置
    $stmt = $db->prepare("SELECT normal_rate, weekend_rate, holiday_rate FROM overtime_config WHERE user_id = ?");
    $stmt->execute([$userId]);
    $config = $stmt->fetch(PDO::FETCH_ASSOC);

    echo json_encode([
        'code' => 200,
        'data' => [
            'records' => $records,
            'total_days' => $totalDays,
            'total_hours' => number_format($totalHours, 1),
            'total_overtime_salary' => number_format($totalSalary, 2),
            'compHours' => number_format($compHours, 1),
            'compBalance' => number_format($compBalance, 1),
            'salary_config' => $salaryConfig ? [
                'base_salary' => $baseSalary,
                'position_salary' => $positionSalary,
                'seniority_allowance' => $seniorityAllowance,
                'bonus' => $bonus,
                'performance_score' => $perfScore,
                'performance_rate' => $perfRate,
                'performance_pay' => round($perfPay, 2),
                'overtime_rate' => (float)($salaryConfig['overtime_rate'] ?? 30),
                'social_insurance' => (int)($salaryConfig['social_insurance'] ?? 1),
                'si_base' => (float)($salaryConfig['si_base'] ?? $baseSalary),
                'si_config' => ['pension' => (float)($salaryConfig['si_pension'] ?? 8), 'medical' => (float)($salaryConfig['si_medical'] ?? 2), 'unemployment' => (float)($salaryConfig['si_unemployment'] ?? 0.5), 'housing' => (float)($salaryConfig['si_housing'] ?? 8)],
                'social_deduction' => round($socialDeduction ?? 0, 2),
                'pension_deduction' => round($pensionDeduction ?? 0, 2),
                'medical_deduction' => round($medicalDeduction ?? 0, 2),
                'unemployment_deduction' => round($unemploymentDeduction ?? 0, 2),
                'housing_deduction' => round($housingDeduction ?? 0, 2),
                'taxable_income' => round(max(0, $taxableIncome), 2),
                'tax' => $tax,
                'total_pay' => round($totalPay, 2)
            ] : null,
            'rate_config' => $config ? [
                'normal' => (float)$config['normal_rate'],
                'weekend' => (float)$config['weekend_rate'],
                'holiday' => (float)$config['holiday_rate']
            ] : ['normal' => 1.5, 'weekend' => 2.0, 'holiday' => 3.0]
        ]
    ]);

// ====== POST ======
} elseif ($method === 'POST') {
    $date = $input['date'] ?? '';
    $hours = (float)($input['hours'] ?? 0);
    $rate = (float)($input['rate'] ?? 0);
    $multiplier = (float)($input['multiplier'] ?? 1.5);
    $note = $input['note'] ?? '';
    $type = $input['type'] ?? 'overtime';

    if (!$userId || !$date || $hours <= 0 || $rate <= 0) {
        http_response_code(400);
        echo json_encode(['code'=>400,'message'=>'参数不完整']);
        exit;
    }

    $salary = round($hours * $rate * $multiplier, 2);
    $stmt = $db->prepare("INSERT INTO overtime (user_id, date, hours, rate, multiplier, salary, note, type) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
    $stmt->execute([$userId, $date, $hours, $rate, $multiplier, $salary, $note, $type]);

    echo json_encode(['code'=>200, 'message'=>'添加成功', 'data'=>['salary'=>$salary]]);

// ====== DELETE ======
} elseif ($method === 'DELETE') {
    $id = (int)($input['id'] ?? 0);
    $uid = (int)($input['user_id'] ?? 0);
    if (!$id || !$uid) { http_response_code(400); echo json_encode(['code'=>400,'message'=>'参数错误']); exit; }
    $stmt = $db->prepare("DELETE FROM overtime WHERE id = ? AND user_id = ?");
    $stmt->execute([$id, $uid]);
    echo json_encode(['code'=>200, 'message'=>'删除成功']);
}
