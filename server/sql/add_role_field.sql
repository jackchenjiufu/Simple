-- 为 users 表添加 role 字段
ALTER TABLE users ADD COLUMN role VARCHAR(20) DEFAULT 'user' COMMENT '用户角色：user/admin' AFTER password;

-- 更新 admin 用户的角色
UPDATE users SET role = 'admin' WHERE username = 'admin';
