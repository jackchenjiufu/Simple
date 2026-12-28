-- 私聊体系建表 SQL（最小可用版：文本消息 + 会话 + 拉黑 + 举报）
-- 执行方式：php 脚本经站点自身连接执行

-- 会话表：user_a < user_b 保证唯一会话
CREATE TABLE IF NOT EXISTS `conversations` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `user_a` INT NOT NULL COMMENT '较小用户ID',
  `user_b` INT NOT NULL COMMENT '较大用户ID',
  `last_message` VARCHAR(500) DEFAULT '' COMMENT '最后一条消息摘要',
  `last_sender_id` INT DEFAULT 0,
  `last_time` DATETIME DEFAULT NULL,
  `unread_a` INT DEFAULT 0 COMMENT 'user_a 未读数',
  `unread_b` INT DEFAULT 0 COMMENT 'user_b 未读数',
  `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY `uk_ab` (`user_a`, `user_b`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 消息表：sender_id/receiver_id 与 admin_messages.php 管理端结构兼容
CREATE TABLE IF NOT EXISTS `messages` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `conversation_id` INT NOT NULL,
  `sender_id` INT NOT NULL,
  `receiver_id` INT NOT NULL,
  `content` VARCHAR(500) NOT NULL,
  `is_read` TINYINT DEFAULT 0,
  `reported` TINYINT DEFAULT 0 COMMENT '被举报标记 0=正常 1=被举报',
  `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
  KEY `idx_conv` (`conversation_id`, `id`),
  KEY `idx_sender` (`sender_id`),
  KEY `idx_receiver` (`receiver_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 拉黑表
CREATE TABLE IF NOT EXISTS `user_blocks` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `user_id` INT NOT NULL COMMENT '发起拉黑的用户',
  `blocked_id` INT NOT NULL COMMENT '被拉黑的用户',
  `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY `uk_block` (`user_id`, `blocked_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
