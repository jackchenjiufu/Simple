-- 数据库迁移脚本：为 feedback 表添加回复字段
-- 执行此脚本以支持管理员回复用户反馈

-- 添加 reply 字段（管理员回复内容）
ALTER TABLE `feedback`
ADD COLUMN `reply` text CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '管理员回复内容'
AFTER `status`;

-- 添加 updated_at 字段（更新时间）
ALTER TABLE `feedback`
ADD COLUMN `updated_at` datetime DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间'
AFTER `created_at`;

-- 验证字段是否添加成功
-- SELECT COLUMN_NAME, COLUMN_TYPE, COLUMN_COMMENT
-- FROM INFORMATION_SCHEMA.COLUMNS
-- WHERE TABLE_NAME = 'feedback' AND TABLE_SCHEMA = 'doo-app';