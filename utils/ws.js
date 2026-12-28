/**
 * ws.js - 私聊 WebSocket 推送客户端（模块级单例，多页面共用一条连接）
 *
 * 协议（对应 websocket/ws-server.js）：
 *  - 连接成功后发送 { type:'auth', userId, token }（token = 登录返回的 users.auth_token）
 *  - 服务端查库校验通过后回 { type:'auth_result', success:true }，否则关闭连接
 *  - 业务推送：{ type:'message', conversation_id, message:{...} } / { type:'announcement', ... }
 *  - 心跳：服务端每 8s 发 { type:'ping' }，客户端回 { type:'pong' }；
 *          客户端每 15s 主动发 { type:'ping' }，服务端回 { type:'pong' }
 *
 * 订阅：const unsub = ws.onMessage(cb)，页面卸载时调用 unsub()。
 * cb 收到的消息：
 *  - { type:'open' }               鉴权成功（含重连成功），可用于补拉遗漏数据
 *  - { type:'message', ... }       私聊消息推送
 *  - { type:'announcement', ... }  公告
 *  - { type:'kick' }               同账号在其它设备登录，本端被顶下线（不再自动重连）
 *  - { type:'auth_failed' }        token 无效/过期（不再自动重连，等重新登录）
 *
 * 地址与开关来自 utils/config.js（wsEnabled / wsUrl）。
 * 断线自动重连（指数退避，最长 30s）；页面轮询始终保留作为降级兜底。
 */
import config from './config.js'

const HEARTBEAT_INTERVAL = 15000
const STALE_TIMEOUT = 45000
const CONNECT_TIMEOUT = 10000
const MAX_RECONNECT_DELAY = 30000

let socketTask = null
let status = 'idle' // idle | connecting | authed
let manualClose = false
let kicked = false
let reconnectTimer = null
let reconnectAttempt = 0
let heartbeatTimer = null
let connectTimer = null
let lastMessageAt = 0
const listeners = new Set()

function emit(msg) {
  listeners.forEach((fn) => {
    try { fn(msg) } catch (e) {}
  })
}

function clearHeartbeat() {
  if (heartbeatTimer) {
    clearInterval(heartbeatTimer)
    heartbeatTimer = null
  }
}

function clearConnectTimer() {
  if (connectTimer) {
    clearTimeout(connectTimer)
    connectTimer = null
  }
}

function stopReconnect() {
  if (reconnectTimer) {
    clearTimeout(reconnectTimer)
    reconnectTimer = null
  }
}

function scheduleReconnect() {
  if (manualClose || kicked || !config.wsEnabled) return
  if (reconnectTimer) return
  if (!uni.getStorageSync('token') || !uni.getStorageSync('userId')) return
  const delay = Math.min(MAX_RECONNECT_DELAY, 1000 * Math.pow(2, reconnectAttempt))
  reconnectAttempt++
  reconnectTimer = setTimeout(() => {
    reconnectTimer = null
    connect()
  }, delay)
}

function startHeartbeat(task) {
  clearHeartbeat()
  lastMessageAt = Date.now()
  heartbeatTimer = setInterval(() => {
    if (socketTask !== task) return
    // 长时间没收到任何服务端消息（含服务端 ping）→ 判定连接失效，关闭触发重连
    if (Date.now() - lastMessageAt > STALE_TIMEOUT) {
      try { task.close({ code: 4000, reason: 'stale' }) } catch (e) {}
      cleanupTask(task)
      return
    }
    try { task.send({ data: JSON.stringify({ type: 'ping' }) }) } catch (e) {}
  }, HEARTBEAT_INTERVAL)
}

// 连接结束（error/close/超时）的统一清理：幂等，只处理当前连接，并触发重连
function cleanupTask(task) {
  if (socketTask !== task) return
  socketTask = null
  status = 'idle'
  clearHeartbeat()
  clearConnectTimer()
  scheduleReconnect()
}

function handleMessage(task, raw) {
  let msg
  try {
    msg = typeof raw === 'string' ? JSON.parse(raw) : raw
  } catch (e) {
    return
  }
  if (!msg || typeof msg !== 'object') return
  lastMessageAt = Date.now()

  if (msg.type === 'auth_result') {
    clearConnectTimer()
    if (msg.success) {
      status = 'authed'
      reconnectAttempt = 0
      emit({ type: 'open' })
    } else {
      // 鉴权失败（token 无效/过期）：停止重连，等重新登录后再连
      manualClose = true
      status = 'idle'
      try { task.close({ code: 4001, reason: 'auth failed' }) } catch (e) {}
      cleanupTask(task)
      emit({ type: 'auth_failed' })
    }
    return
  }
  if (msg.type === 'ping') {
    try { task.send({ data: JSON.stringify({ type: 'pong' }) }) } catch (e) {}
    return
  }
  if (msg.type === 'pong') return
  if (msg.type === 'kick') {
    // 同账号在别处登录：本端不再自动重连，避免两端互相顶号
    kicked = true
    manualClose = true
    stopReconnect()
    clearHeartbeat()
    emit({ type: 'kick' })
    return
  }
  // 业务消息：message / announcement 等
  emit(msg)
}

function connect() {
  if (!config.wsEnabled) return
  if (socketTask && (status === 'connecting' || status === 'authed')) return
  if (kicked) return
  const url = config.wsUrl
  if (!url) return
  const token = uni.getStorageSync('token')
  const userId = uni.getStorageSync('userId')
  if (!token || !userId) return // 未登录不连接

  manualClose = false
  status = 'connecting'

  let task
  try {
    task = uni.connectSocket({ url, complete: () => {} })
  } catch (e) {
    status = 'idle'
    scheduleReconnect()
    return
  }
  if (!task || typeof task.onOpen !== 'function') {
    status = 'idle'
    scheduleReconnect()
    return
  }
  socketTask = task

  task.onOpen(() => {
    if (socketTask !== task) return
    lastMessageAt = Date.now()
    try {
      task.send({ data: JSON.stringify({ type: 'auth', userId, token }) })
    } catch (e) {}
    startHeartbeat(task)
  })

  task.onMessage((res) => {
    if (socketTask !== task) return
    handleMessage(task, res && res.data)
  })

  task.onError(() => {
    if (socketTask !== task) return
    try { task.close({ code: 4000, reason: 'error' }) } catch (e) {}
    cleanupTask(task)
  })

  task.onClose(() => {
    cleanupTask(task)
  })

  // 连接/鉴权超时保护：卡住时主动关闭以触发重连
  clearConnectTimer()
  connectTimer = setTimeout(() => {
    connectTimer = null
    if (socketTask === task && status !== 'authed') {
      try { task.close({ code: 4000, reason: 'connect timeout' }) } catch (e) {}
      cleanupTask(task)
    }
  }, CONNECT_TIMEOUT)
}

function disconnect() {
  manualClose = true
  stopReconnect()
  clearHeartbeat()
  clearConnectTimer()
  const task = socketTask
  socketTask = null
  status = 'idle'
  if (task) {
    try { task.close({ code: 1000, reason: 'manual' }) } catch (e) {}
  }
}

function isConnected() {
  return status === 'authed'
}

/** 订阅推送消息，返回取消订阅函数 */
function onMessage(fn) {
  if (typeof fn !== 'function') return () => {}
  listeners.add(fn)
  return () => listeners.delete(fn)
}

/** 清除被顶号/鉴权失败等的停连状态（重新登录后调用） */
function reset() {
  kicked = false
  manualClose = false
  reconnectAttempt = 0
}

export default { connect, disconnect, isConnected, onMessage, reset }
