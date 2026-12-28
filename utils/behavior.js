/**
 * behavior.js - 客户端埋点上报（OpenAPI v1.0.1 user_behavior.php）
 * 5 个事件：feed_view_item / content_click / comment_submit / post_publish / follow_toggle
 * sort_rule 一律 'simple'（PRD v1.1 §9）；未登录静默跳过，不阻断交互。
 */
import apiConfig from './api.js'

function track(type, payload) {
  const token = uni.getStorageSync('token')
  if (!token) return
  const data = Object.assign({ type }, payload || {})
  uni.request({
    url: apiConfig.baseUrl + 'user_behavior.php',
    method: 'POST',
    header: { 'Content-Type': 'application/json', 'Authorization': 'Bearer ' + token },
    data,
    fail: () => {}
  })
}

const behavior = {
  track,
  // 首页/发现卡片曝光（position 从 1 开始，按列表顺序）
  feedView(contentId, position) {
    if (!contentId) return
    track('feed_view_item', { content_id: contentId, position: position || 1, sort_rule: 'simple' })
  },
  // 点卡片进详情
  contentClick(contentId, position, fromPage) {
    if (!contentId) return
    track('content_click', { content_id: contentId, position: position || 1, sort_rule: 'simple', from_page: fromPage || 'home' })
  },
  // 评论/回复发送成功
  commentSubmit(contentId, isReply) {
    if (!contentId) return
    track('comment_submit', { content_id: contentId, is_reply: isReply ? 1 : 0 })
  },
  // 图文帖发布成功
  postPublish(contentId, imageCount) {
    if (!contentId) return
    track('post_publish', { content_id: contentId, image_count: imageCount || 0 })
  },
  // 关注/取关成功
  followToggle(targetUserId, action) {
    if (!targetUserId) return
    track('follow_toggle', { target_user_id: targetUserId, action: action === 'unfollow' ? 'unfollow' : 'follow' })
  }
}

export default behavior
