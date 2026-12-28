/**
 * report-api.js - 统一举报接口封装（App 端）
 * 新客户端走 reports.php（PRD v1.1 / OpenAPI v1.0.x）：
 *   { target_type: content|comment|user, target_id, reason: spam|porn|abuse|infringement|other, detail }
 *   鉴权：Authorization: Bearer <token>；成功 code=201；24h 重复 code=400，message 直接展示。
 * 旧接口 report.php 保留给 article / message 两类（本迭代未迁）。
 */

import apiConfig from './api.js'

const NEW_BASE = apiConfig.baseUrl + 'reports.php'
const LEGACY_BASE = apiConfig.baseUrl + 'report.php'

// 原因枚举（PRD v1.1 §5.3）：label 给用户看，value 给新接口，legacyLabel 给旧接口
const REASONS = [
  { label: '垃圾广告', value: 'spam', legacyLabel: '垃圾广告' },
  { label: '色情低俗', value: 'porn', legacyLabel: '色情低俗' },
  { label: '人身攻击', value: 'abuse', legacyLabel: '辱骂攻击' },
  { label: '侵权', value: 'infringement', legacyLabel: '侵权' },
  { label: '其他', value: 'other', legacyLabel: '其他' }
]

const NEW_TARGETS = ['content', 'comment', 'user']

function parse(res) {
  if (typeof res.data === 'string') {
    try { return JSON.parse(res.data) } catch (e) { return { code: -1, message: '数据解析失败' } }
  }
  return res.data
}

function postJson(url, data, withAuth) {
  const header = { 'Content-Type': 'application/json' }
  if (withAuth) header.Authorization = 'Bearer ' + (uni.getStorageSync('token') || '')
  return new Promise((resolve, reject) => {
    uni.request({
      url, method: 'POST', header, data,
      success: (res) => {
        const r = parse(res)
        if (r && (r.code === 200 || r.code === 201)) resolve(r)
        else reject(r || { code: -1, message: '请求失败' })
      },
      fail: () => reject({ code: -1, message: '网络异常' })
    })
  })
}

/**
 * 新举报：reports.php（需登录，reason 传枚举值）
 */
function submitReport(targetType, targetId, reasonValue, detail) {
  return postJson(NEW_BASE, {
    target_type: targetType,
    target_id: targetId,
    reason: reasonValue || 'other',
    detail: detail || ''
  }, true)
}

/**
 * 旧举报：report.php（article/message 兼容，未登录也能提）
 */
function submitLegacyReport(targetType, targetId, reasonLabel, detail) {
  const reporterId = uni.getStorageSync('userId') || 0
  return postJson(LEGACY_BASE, {
    reporter_id: reporterId,
    target_type: targetType,
    target_id: targetId,
    reason: reasonLabel || '其他',
    detail: detail || ''
  }, false)
}

/**
 * 弹出举报流程（原因选择 + 确认）
 * @param {string} targetType - content/comment/user（新）/ article/message（旧）
 * @param {number} targetId
 * @param {string} targetLabel - 举报对象描述，如「这条评论」「这条内容」
 */
function showReportFlow(targetType, targetId, targetLabel) {
  const isNew = NEW_TARGETS.indexOf(targetType) >= 0
  return new Promise((resolve, reject) => {
    uni.showActionSheet({
      title: '举报' + (targetLabel || ''),
      itemList: REASONS.map(r => r.label),
      success: (res) => {
        const item = REASONS[res.tapIndex]
        if (!item) { reject({ code: -1, canceled: true }); return }
        uni.showModal({
          title: '确认举报',
          content: `将以「${item.label}」举报${targetLabel || '该内容'}，管理员会尽快处理。`,
          confirmColor: '#e64340',
          success: (r) => {
            if (!r.confirm) { reject({ code: -1, canceled: true }); return }
            uni.showLoading({ title: '提交中...' })
            const p = isNew
              ? submitReport(targetType, targetId, item.value, '')
              : submitLegacyReport(targetType, targetId, item.legacyLabel, '')
            p.then((data) => {
              uni.hideLoading()
              uni.showToast({ title: isNew ? '已收到，我们会尽快处理' : '已举报', icon: 'none' })
              resolve(data)
            }).catch((e) => {
              uni.hideLoading()
              uni.showToast({ title: (e && e.message) || '举报失败', icon: 'none' })
              reject(e)
            })
          },
          fail: () => reject({ code: -1, canceled: true })
        })
      },
      fail: () => reject({ code: -1, canceled: true })
    })
  })
}

const reportApi = {
  submitReport,
  submitLegacyReport,
  showReportFlow,
  REASONS,
  // 便捷方法
  reportUser: (userId, reason, detail) => submitReport('user', userId, reason, detail),
  reportContent: (contentId, reason, detail) => submitReport('content', contentId, reason, detail),
  reportComment: (commentId, reason, detail) => submitReport('comment', commentId, reason, detail),
  reportArticle: (articleId, reason, detail) => submitLegacyReport('article', articleId, reason, detail),
  reportMessage: (msgId, reason, detail) => submitLegacyReport('message', msgId, reason, detail),
}

export default reportApi;
