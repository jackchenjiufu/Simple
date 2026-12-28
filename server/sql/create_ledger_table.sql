-- 记账本表
CREATE TABLE IF NOT EXISTS `ledger` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `user_id` INT NOT NULL COMMENT '用户ID',
  `type` ENUM('income', 'expense') NOT NULL COMMENT '收入/支出',
  `amount` DECIMAL(10,2) NOT NULL COMMENT '金额',
  `category` VARCHAR(50) NOT NULL COMMENT '分类',
  `note` TEXT COMMENT '备注',
  `record_date` DATE NOT NULL COMMENT '记账日期',
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_user_date` (`user_id`, `record_date`),
  INDEX `idx_user_category` (`user_id`, `category`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
