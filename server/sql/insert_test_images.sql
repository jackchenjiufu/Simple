-- 向content表中插入测试图片数据

-- 插入10条测试数据，包含不同的图片URL和用户ID
INSERT INTO content (user_id, title, content, image_url, status) VALUES
(1, '美丽的自然风光', '这是一张美丽的自然风光照片，展示了大自然的壮丽景色。', 'https://picsum.photos/id/10/800/600', 'published'),
(1, '城市夜景', '这是一张城市夜景照片，展示了城市的繁华景象。', 'https://picsum.photos/id/11/800/600', 'published'),
(2, '山脉风景', '这是一张山脉风景照片，展示了山脉的雄伟壮观。', 'https://picsum.photos/id/12/800/600', 'published'),
(2, '海滩日落', '这是一张海滩日落照片，展示了日落时分的美丽景象。', 'https://picsum.photos/id/13/800/600', 'published'),
(3, '森林小径', '这是一张森林小径照片，展示了森林的宁静与美丽。', 'https://picsum.photos/id/14/800/600', 'published'),
(3, '湖泊风景', '这是一张湖泊风景照片，展示了湖泊的清澈与宁静。', 'https://picsum.photos/id/15/800/600', 'published'),
(1, '瀑布景观', '这是一张瀑布景观照片，展示了瀑布的壮观景象。', 'https://picsum.photos/id/16/800/600', 'published'),
(2, '沙漠风光', '这是一张沙漠风光照片，展示了沙漠的广阔与神秘。', 'https://picsum.photos/id/17/800/600', 'published'),
(3, '极光照片', '这是一张极光照片，展示了极光的绚丽多彩。', 'https://picsum.photos/id/18/800/600', 'published'),
(1, '星空夜景', '这是一张星空夜景照片，展示了星空的美丽与神秘。', 'https://picsum.photos/id/19/800/600', 'published');

-- 插入更多测试数据，确保有足够的图片显示瀑布流
INSERT INTO content (user_id, title, content, image_url, status) VALUES
(2, '乡村风光', '这是一张乡村风光照片，展示了乡村的宁静与美丽。', 'https://picsum.photos/id/20/800/600', 'published'),
(3, '城市天际线', '这是一张城市天际线照片，展示了城市的现代与繁华。', 'https://picsum.photos/id/21/800/600', 'published'),
(1, '高山雪景', '这是一张高山雪景照片，展示了高山的壮丽与纯净。', 'https://picsum.photos/id/22/800/600', 'published'),
(2, '海洋风光', '这是一张海洋风光照片，展示了海洋的广阔与深邃。', 'https://picsum.photos/id/23/800/600', 'published'),
(3, '草原风光', '这是一张草原风光照片，展示了草原的辽阔与生机。', 'https://picsum.photos/id/24/800/600', 'published'),
(1, '花园美景', '这是一张花园美景照片，展示了花园的多彩与美丽。', 'https://picsum.photos/id/25/800/600', 'published'),
(2, '古建筑', '这是一张古建筑照片，展示了古建筑的历史与文化。', 'https://picsum.photos/id/26/800/600', 'published'),
(3, '现代建筑', '这是一张现代建筑照片，展示了现代建筑的创新与设计。', 'https://picsum.photos/id/27/800/600', 'published'),
(1, '桥梁景观', '这是一张桥梁景观照片，展示了桥梁的工程与美学。', 'https://picsum.photos/id/28/800/600', 'published'),
(2, '公园美景', '这是一张公园美景照片，展示了公园的休闲与美丽。', 'https://picsum.photos/id/29/800/600', 'published');

-- 插入更多测试数据，确保瀑布流有足够的内容
INSERT INTO content (user_id, title, content, image_url, status) VALUES
(3, '火车站', '这是一张火车站照片，展示了火车站的繁忙与活力。', 'https://picsum.photos/id/30/800/600', 'published'),
(1, '机场', '这是一张机场照片，展示了机场的现代与便捷。', 'https://picsum.photos/id/31/800/600', 'published'),
(2, '港口', '这是一张港口照片，展示了港口的繁忙与重要性。', 'https://picsum.photos/id/32/800/600', 'published'),
(3, '地铁站', '这是一张地铁站照片，展示了地铁站的便捷与现代。', 'https://picsum.photos/id/33/800/600', 'published'),
(1, '体育场', '这是一张体育场照片，展示了体育场的宏伟与活力。', 'https://picsum.photos/id/34/800/600', 'published'),
(2, '博物馆', '这是一张博物馆照片，展示了博物馆的文化与艺术。', 'https://picsum.photos/id/35/800/600', 'published'),
(3, '图书馆', '这是一张图书馆照片，展示了图书馆的知识与宁静。', 'https://picsum.photos/id/36/800/600', 'published'),
(1, '大学', '这是一张大学照片，展示了大学的学术与青春。', 'https://picsum.photos/id/37/800/600', 'published'),
(2, '医院', '这是一张医院照片，展示了医院的专业与关怀。', 'https://picsum.photos/id/38/800/600', 'published'),
(3, '购物中心', '这是一张购物中心照片，展示了购物中心的繁华与多样。', 'https://picsum.photos/id/39/800/600', 'published');

-- 插入一些用户数据，确保关联查询能获取到真实的用户名
INSERT INTO users (username, password, nickname, avatar) VALUES
('admin', '$2y$10$eXAMPLEHASH', '系统管理员', '/static/img/logo.png'),
('user1', '$2y$10$eXAMPLEHASH', '用户1', '/static/img/logo.png'),
('user2', '$2y$10$eXAMPLEHASH', '用户2', '/static/img/logo.png'),
('user3', '$2y$10$eXAMPLEHASH', '用户3', '/static/img/logo.png');

-- 显示插入结果
SELECT COUNT(*) AS total_images FROM content WHERE status = 'published';
SELECT COUNT(*) AS total_users FROM users;