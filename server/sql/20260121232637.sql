/*
MySQL Backup
Database: doo_app
Backup Time: 2026-01-21 23:26:37
*/

SET FOREIGN_KEY_CHECKS=0;
DROP TABLE IF EXISTS `doo_app`.`announcements`;
DROP TABLE IF EXISTS `doo_app`.`app_versions`;
DROP TABLE IF EXISTS `doo_app`.`carousels`;
DROP TABLE IF EXISTS `doo_app`.`follows`;
DROP TABLE IF EXISTS `doo_app`.`messages`;
DROP TABLE IF EXISTS `doo_app`.`users`;
DROP TABLE IF EXISTS `doo_app`.`videos`;
CREATE TABLE `announcements` (
  `id` int NOT NULL AUTO_INCREMENT,
  `title` varchar(255) NOT NULL COMMENT '公告标题',
  `content` text NOT NULL COMMENT '公告内容',
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  `is_active` tinyint(1) DEFAULT '1' COMMENT '是否启用：1启用，0禁用',
  PRIMARY KEY (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=10 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='公告表';
CREATE TABLE `app_versions` (
  `id` int NOT NULL AUTO_INCREMENT COMMENT '版本ID',
  `version` varchar(20) NOT NULL COMMENT '版本号（格式：X.X.X）',
  `description` text COMMENT '版本说明',
  `download_url` varchar(255) NOT NULL COMMENT '下载地址',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  PRIMARY KEY (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=17 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='应用版本表';
CREATE TABLE `carousels` (
  `id` int NOT NULL AUTO_INCREMENT,
  `title` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '轮播图标题',
  `author` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '作者',
  `image_url` varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '图片URL',
  `sort_order` int DEFAULT '0' COMMENT '排序',
  `is_active` tinyint(1) DEFAULT '1' COMMENT '是否启用：1-启用，0-禁用',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`id`),
  KEY `idx_sort_order` (`sort_order`)
) ENGINE=InnoDB AUTO_INCREMENT=7 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='轮播图表';
CREATE TABLE `follows` (
  `id` int NOT NULL AUTO_INCREMENT,
  `follower_id` int NOT NULL COMMENT '关注者ID',
  `following_id` int NOT NULL COMMENT '被关注者ID',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP COMMENT '关注时间',
  PRIMARY KEY (`id`),
  UNIQUE KEY `unique_follow` (`follower_id`,`following_id`),
  KEY `idx_follower` (`follower_id`),
  KEY `idx_following` (`following_id`)
) ENGINE=InnoDB AUTO_INCREMENT=9 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='关注关系表';
CREATE TABLE `messages` (
  `id` int NOT NULL AUTO_INCREMENT,
  `sender_id` int NOT NULL COMMENT '发送者ID',
  `receiver_id` int NOT NULL COMMENT '接收者ID',
  `content` text COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '消息内容',
  `is_read` tinyint(1) DEFAULT '0' COMMENT '是否已读：0-未读，1-已读',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP COMMENT '发送时间',
  PRIMARY KEY (`id`),
  KEY `idx_sender` (`sender_id`),
  KEY `idx_receiver` (`receiver_id`),
  KEY `idx_read` (`is_read`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='消息表';
CREATE TABLE `users` (
  `id` int NOT NULL AUTO_INCREMENT,
  `username` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '用户名',
  `password` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '密码（加密存储）',
  `role` enum('user','admin') COLLATE utf8mb4_unicode_ci DEFAULT 'user' COMMENT '用户角色：user-普通用户，admin-管理员',
  `nickname` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '昵称',
  `avatar` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '头像URL',
  `background_image` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '背景图片URL',
  `followers` int DEFAULT '9999' COMMENT '粉丝数',
  `following` int DEFAULT '0' COMMENT '关注数',
  `likes` int DEFAULT '0' COMMENT '获赞数',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`id`),
  UNIQUE KEY `username` (`username`),
  KEY `idx_username` (`username`)
) ENGINE=InnoDB AUTO_INCREMENT=14 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='用户表';
CREATE TABLE `videos` (
  `id` int NOT NULL AUTO_INCREMENT,
  `user_id` int NOT NULL COMMENT '用户ID',
  `title` varchar(255) NOT NULL COMMENT '视频标题',
  `description` text COMMENT '视频描述',
  `video_url` varchar(500) NOT NULL COMMENT '视频URL',
  `cover_url` varchar(500) DEFAULT NULL COMMENT '封面图URL',
  `tags` varchar(255) DEFAULT NULL COMMENT '话题标签',
  `views` int DEFAULT '0' COMMENT '播放量',
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  PRIMARY KEY (`id`),
  KEY `idx_user_id` (`user_id`)
) ENGINE=InnoDB AUTO_INCREMENT=7 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='视频表';
BEGIN;
LOCK TABLES `doo_app`.`announcements` WRITE;
DELETE FROM `doo_app`.`announcements`;
INSERT INTO `doo_app`.`announcements` (`id`,`title`,`content`,`created_at`,`updated_at`,`is_active`) VALUES (2, '【更新】新版本发布啦！', '### v1.0.0 (2024-01-20)\n- 初始版本发布\n- 实现用户注册/登录\n- 实现视频管理\n- 实现轮播图管理\n- 实现用户关注功能\n- 实现消息功能\n- 实现后台管理系统', '2026-01-21 15:10:28', '2026-01-21 15:10:28', 1),(8, '版本更新V1.0.5', '1.用户主页优化 \n- 修复 Vue 3 兼容性问题（ $on → getOpenerEventChannel ） - 优化布局：背景图独立区域，头像卡片负边距覆盖 \n- 修复背景图显示（后端 API 添加 background_image 字段） \n- 修复导航栏标题居中问题 \n2. 视频播放功能优化 \n- 优化 VideoItem 组件，添加视频播放功能 \n- 实现首页视频自动播放（类似抖音） \n- 修复视频滑动问题（改用 scroll-view） \n- 优化视频显示比例和图层显示 \n- 移除点击视频跳转播放器页面的功能 \n- 底部导航栏修复 \n- 移除测试用的小红点和数字角标', '2026-01-21 20:50:47', '2026-01-21 20:50:47', 1)
;
UNLOCK TABLES;
COMMIT;
BEGIN;
LOCK TABLES `doo_app`.`app_versions` WRITE;
DELETE FROM `doo_app`.`app_versions`;
INSERT INTO `doo_app`.`app_versions` (`id`,`version`,`description`,`download_url`,`created_at`) VALUES (1, '1.0.0', '初始版本', 'http://192.168.1.12/DOO/server/downloads/app_v1_0_0.apk', '2026-01-20 21:53:17'),(8, '1.0.1', '修复了登录bug，优化了性能', 'app_v1_0_1.apk', '2026-01-20 23:47:37'),(9, '1.0.2', '修复BUG！', 'app_v1_0_2.apk', '2026-01-21 00:00:21'),(11, '1.0.3', '修复了BUG 优化了性能', 'app_v1_0_3.apk', '2026-01-21 00:14:59'),(15, '1.0.4', '修复了版本信息的BUG 优化了性能', 'app_v1_0_4.apk', '2026-01-21 00:46:27'),(16, '1.0.5', '用户主页优化\r\n- 修复 Vue 3 兼容性问题（ $on → getOpenerEventChannel ）\r\n- 优化布局：背景图独立区域，头像卡片负边距覆盖\r\n- 修复背景图显示（后端 API 添加 background_image 字段）\r\n- 修复导航栏标题居中问题 2. 视频播放功能优化\r\n- 优化 VideoItem 组件，添加视频播放功能\r\n- 实现首页视频自动播放（类似抖音）\r\n- 修复视频滑动问题（改用 scroll-view）\r\n- 优化视频显示比例和图层显示\r\n- 移除点击视频跳转播放器页面的功能\r\n- 底部导航栏修复\r\n- 移除测试用的小红点和数字角标', 'app_v1_0_5.apk', '2026-01-21 20:48:22')
;
UNLOCK TABLES;
COMMIT;
BEGIN;
LOCK TABLES `doo_app`.`carousels` WRITE;
DELETE FROM `doo_app`.`carousels`;
INSERT INTO `doo_app`.`carousels` (`id`,`title`,`author`,`image_url`,`sort_order`,`is_active`,`created_at`,`updated_at`) VALUES (1, '热门推荐', '官方推荐', 'https://api.elaina.cat/random/pc', 1, 1, '2026-01-19 23:23:47', '2026-01-20 20:35:22'),(2, '精选内容', '编辑精选', 'https://api.elaina.cat/random/pc', 2, 1, '2026-01-19 23:23:47', '2026-01-20 20:35:34'),(5, '编辑推荐', 'admin', 'https://api.elaina.cat/random/pc', 1, 1, '2026-01-19 23:45:28', '2026-01-20 20:57:43'),(6, '热门推荐', 'admin', 'http://192.168.1.12/DOO/server/uploads/1.png', 1, 1, '2026-01-20 00:21:45', '2026-01-20 00:22:35')
;
UNLOCK TABLES;
COMMIT;
BEGIN;
LOCK TABLES `doo_app`.`follows` WRITE;
DELETE FROM `doo_app`.`follows`;
INSERT INTO `doo_app`.`follows` (`id`,`follower_id`,`following_id`,`created_at`) VALUES (7, 1, 3, '2026-01-20 00:51:30'),(8, 1, 4, '2026-01-20 00:55:39')
;
UNLOCK TABLES;
COMMIT;
BEGIN;
LOCK TABLES `doo_app`.`messages` WRITE;
DELETE FROM `doo_app`.`messages`;
UNLOCK TABLES;
COMMIT;
BEGIN;
LOCK TABLES `doo_app`.`users` WRITE;
DELETE FROM `doo_app`.`users`;
INSERT INTO `doo_app`.`users` (`id`,`username`,`password`,`role`,`nickname`,`avatar`,`background_image`,`followers`,`following`,`likes`,`created_at`,`updated_at`) VALUES (1, '123', '$2y$10$hvsQHmzB80DEidoQozjqUe098ptDPKMEBcjGOMc3TU4pJb/l.EWNy', 'admin', '测试账号001', 'http://192.168.1.12/DOO/server/uploads/24c61cee9baa8de41c7636d20deb97f0.png', 'http://192.168.1.12/DOO/server/uploads/7998285045f001c34c105754a32406c3.jpg', 0, 2, 0, '2026-01-18 18:42:56', '2026-01-20 19:13:43'),(2, '456', '$2y$10$82lxZewddJ0jz.tjqpZ6d.Mp5QVuS43bYZFgTxEQe6YQH4N8RNPJW', 'user', '456', 'http://192.168.1.12/DOO/server/uploads/1861c771c48023509badc638cef48475.png', NULL, 9999, 0, 0, '2026-01-19 00:26:49', '2026-01-21 20:53:55'),(3, 'admin', '$2y$10$2HMjufWy9enwCUpes3J3reAbgGICIW2eQzInqkSif4cA.C.5Iotju', 'admin', '系统管理员', 'http://192.168.1.12/DOO/server/uploads/ad19ebfea004bb315d7501e5f08e053a.png', 'http://192.168.1.12/DOO/server/uploads/7e04aa80af34dddb99451e14058e988d.png', 10000, 0, 0, '2026-01-19 23:23:47', '2026-01-21 19:50:43'),(4, '系统更新', '$2y$10$StnNWccj.N4qWPSO4Ad2/eMSTBnywuwQLLSRsPAONHy3LU/mVr1cy', 'user', '系统更新', NULL, NULL, 10000, 0, 0, '2026-01-20 00:44:08', '2026-01-20 00:55:39'),(6, 'DOO', '$2y$10$lDWcs8MpozM2TE1e0sXM/Oy.ojK/XFUGgYPebPFDKP9Y957HJm.X6', 'admin', 'DOO官方账号', 'http://192.168.1.12/DOO/server/uploads/06ecb29b6c41a5e90fc9d3c8fd257a1b.png', 'http://192.168.1.12/DOO/server/uploads/0a428ccae494faf645ce6312e4b74291.png', 9999, 0, 0, '2026-01-21 01:00:30', '2026-01-21 16:22:11')
;
UNLOCK TABLES;
COMMIT;
BEGIN;
LOCK TABLES `doo_app`.`videos` WRITE;
DELETE FROM `doo_app`.`videos`;
INSERT INTO `doo_app`.`videos` (`id`,`user_id`,`title`,`description`,`video_url`,`cover_url`,`tags`,`views`,`created_at`) VALUES (1, 1, '测试视频', '测试视频', 'http://192.168.1.12/DOO/server/uploads/c9d8abf661f6d810dfc537e82b083ac2.mp4', 'http://192.168.1.12/DOO/server/uploads/1.png', '', 0, '2026-01-18 22:38:44'),(6, 1, '编辑推荐', '', 'http://192.168.1.12/DOO/server/uploads/57d57561cd269f5b1ee09f0d1f02b892.mp4', 'http://192.168.1.12/DOO/server/uploads/1.png', '', 0, '2026-01-20 21:05:52')
;
UNLOCK TABLES;
COMMIT;
