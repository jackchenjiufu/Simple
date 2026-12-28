-- 创建收藏表
CREATE TABLE IF NOT EXISTS collections (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    image_id INT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    -- 添加唯一索引，确保一个用户不会重复收藏同一图片
    UNIQUE KEY unique_user_image (user_id, image_id),
    -- 添加外键约束，关联到images表
    FOREIGN KEY (image_id) REFERENCES images(id) ON DELETE CASCADE
);

-- 为已有的images表添加索引，提高查询性能
CREATE INDEX IF NOT EXISTS idx_images_user_id ON images(user_id);
