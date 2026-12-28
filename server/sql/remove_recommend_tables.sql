-- ============================================
-- 移除推荐系统相关表
-- 推荐系统已从项目中完全移除
-- 运行：mysql -u root -p doo-app < remove_recommend_tables.sql
-- ============================================

DROP TABLE IF EXISTS `ab_test_results`;
DROP TABLE IF EXISTS `ab_tests`;
DROP TABLE IF EXISTS `manual_recommendations`;
DROP TABLE IF EXISTS `recommendation_metrics`;
DROP TABLE IF EXISTS `recommendation_versions`;
DROP TABLE IF EXISTS `recommendation_logs`;
DROP TABLE IF EXISTS `recommendations`;

-- 清理 user_behaviors 中的推荐相关数据
DELETE FROM `user_behaviors` WHERE type IN ('recommend_show', 'recommend_click');
DELETE FROM `user_behaviors` WHERE type IS NULL OR type = '';
