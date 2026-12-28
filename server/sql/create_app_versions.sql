-- 创建应用版本表
CREATE TABLE IF NOT EXISTS app_versions (
    id INT AUTO_INCREMENT PRIMARY KEY COMMENT '版本ID',
    version VARCHAR(20) NOT NULL COMMENT '版本号（格式：X.X.X）',
    description TEXT COMMENT '版本说明',
    download_url VARCHAR(255) NOT NULL COMMENT '下载地址',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='应用版本表';
