import axios from 'axios'

// 系统监控接口（Nest 监控模块）：/doo/server/api/v3/monitor
// 鉴权：Authorization: Bearer <super_admin 的 users.auth_token>
// 网页后台登录/App web-view 进来时存的是全局 admin_token（不是用户 token），
// 所以这里自己用 admin_token + admin_uid 去换 monitor_token（admin_my_permissions.php 返回），
// 拿到 401 时也会自动换一次再重试。
const mon = axios.create({ baseURL: '/doo/server/api/v3/monitor', timeout: 15000 })
const api2 = axios.create({ baseURL: '/doo/server/api/v2', timeout: 15000 })

async function fetchMonitorToken() {
  try {
    const r = await api2.get('/admin_my_permissions.php', {
      headers: {
        'X-Admin-Token': localStorage.getItem('admin_token') || '',
        'X-Admin-Uid': localStorage.getItem('admin_uid') || '',
      },
    })
    const d = (r.data && r.data.data) || {}
    const mt = d.monitor_token || ''
    if (mt) localStorage.setItem('monitor_token', mt)
    else localStorage.removeItem('monitor_token')
    return mt
  } catch (e) {
    return ''
  }
}

mon.interceptors.request.use(async (cfg) => {
  let token = localStorage.getItem('monitor_token') || ''
  if (!token) token = await fetchMonitorToken()
  if (token) cfg.headers.Authorization = `Bearer ${token}`
  cfg.headers['x-device-name'] = encodeURIComponent('web-admin')
  return cfg
})

// 401 → 换一次 monitor_token 再重试（只重试一次）
mon.interceptors.response.use(
  (r) => r,
  async (error) => {
    const cfg = error && error.config
    const status = error && error.response && error.response.status
    if (cfg && status === 401 && !cfg._monRetried) {
      cfg._monRetried = true
      localStorage.removeItem('monitor_token')
      const mt = await fetchMonitorToken()
      if (mt) {
        cfg.headers.Authorization = `Bearer ${mt}`
        return mon.request(cfg)
      }
    }
    return Promise.reject(error)
  }
)

function unwrap(p) {
  return p
    .then((r) => {
      const body = r.data || {}
      if (Number(body.code) === 200) return body.data === undefined ? null : body.data
      const err = new Error(body.message || '请求失败')
      err.code = Number(body.code) || 0
      throw err
    })
    .catch((e) => {
      if (e && e.code) throw e
      const resp = e && e.response
      const body = (resp && resp.data) || {}
      const err = new Error(body.message || (e && e.message) || '网络异常')
      err.code = Number(body.code) || (resp && resp.status) || 0
      throw err
    })
}

export const fetchOverview = () => unwrap(mon.get('/overview'))
export const fetchServices = (all = false) =>
  unwrap(mon.get('/services', all ? { params: { all: 1 } } : undefined))
export const probeServices = () => unwrap(mon.post('/services/probe', {}))
export const fetchAlerts = (limit = 30) => unwrap(mon.get('/alerts', { params: { limit } }))
export const fetchAlertStats = (days = 7) => unwrap(mon.get('/alerts/stats', { params: { days } }))
export const fetchDashboard = () => unwrap(mon.get('/dashboard'))
export const fetchHostDetail = (host) => unwrap(mon.get(`/hosts/${encodeURIComponent(host)}/detail`))
export const fetchHostLogs = (host, lines = 100, src = 'all') =>
  unwrap(mon.get(`/hosts/${encodeURIComponent(host)}/logs`, { params: { lines, src } }))

// 服务管理：新增 / 编辑 / 删除 / 单条探测
export const createService = (data) => unwrap(mon.post('/services', data))
export const updateService = (id, data) => unwrap(mon.put(`/services/${encodeURIComponent(id)}`, data))
export const deleteService = (id) => unwrap(mon.delete(`/services/${encodeURIComponent(id)}`))
export const probeService = (id) => unwrap(mon.post(`/services/${encodeURIComponent(id)}/probe`, {}))
