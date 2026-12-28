/**
 * apiProxy —— 小程序云函数代理
 *
 * 作用：小程序真机/体验版无法请求未备案 + 无 HTTPS 的地址（http://YOUR_SERVER_IP:7070），
 *      但 wx.cloud.callFunction 不受业务域名白名单限制，故由云函数代为请求后端并回传结果。
 *
 * 调用方：utils/request.js 里的全局 uni.request 拦截（#ifdef MP-WEIXIN）
 * 入参：{ url, method, data, header }
 * 出参：{ statusCode, data } ；异常时 { statusCode: 0, error }
 */
const cloud = require('wx-server-sdk')

cloud.init({ env: cloud.DYNAMIC_CURRENT_ENV })

const http = require('http')
const https = require('https')
const { URL } = require('url')

// 允许代理的目标主机（通过云函数环境变量 ALLOWED_HOST 配置，默认为占位符）
const ALLOWED_HOST = process.env.ALLOWED_HOST || 'YOUR_SERVER_IP'

/**
 * 向目标地址发一次请求
 * @returns {Promise<{statusCode:number, body:string}>}
 */
function rawRequest(url, method, body, header, timeout) {
  return new Promise((resolve, reject) => {
    const u = new URL(url)
    const isHttps = u.protocol === 'https:'
    const payload = body
      ? Buffer.from(typeof body === 'string' ? body : JSON.stringify(body))
      : null

    const headers = Object.assign(
      { 'Content-Type': 'application/json' },
      header || {},
      payload ? { 'Content-Length': payload.length } : {}
    )

    const req = (isHttps ? https : http).request(
      {
        hostname: u.hostname,
        port: u.port || (isHttps ? 443 : 80),
        path: u.pathname + u.search,
        method: method,
        timeout: timeout,
        headers: headers
      },
      (res) => {
        const chunks = []
        res.on('data', (c) => chunks.push(c))
        res.on('end', () =>
          resolve({
            statusCode: res.statusCode,
            body: Buffer.concat(chunks).toString('utf8')
          })
        )
      }
    )

    req.on('timeout', () => req.destroy(new Error('upstream timeout')))
    req.on('error', reject)
    if (payload) req.write(payload)
    req.end()
  })
}

exports.main = async (event = {}) => {
  const { url, method = 'GET', data, header } = event

  if (!url || typeof url !== 'string') {
    return { statusCode: 0, error: 'missing url' }
  }
  // 只允许代理到自己的后端，避免被当成公开代理滥用
  if (url.indexOf(ALLOWED_HOST) === -1 && url.indexOf('127.0.0.1') === -1) {
    return { statusCode: 0, error: 'forbidden host' }
  }

  try {
    const r = await rawRequest(
      url,
      String(method).toUpperCase(),
      String(method).toUpperCase() === 'GET' || String(method).toUpperCase() === 'HEAD' ? null : data,
      header,
      15000
    )
    let parsed = r.body
    try {
      parsed = JSON.parse(r.body)
    } catch (e) {
      // 非 JSON 原样返回文本
    }
    return { statusCode: r.statusCode, data: parsed }
  } catch (e) {
    return { statusCode: 0, error: String((e && e.message) || e) }
  }
}
