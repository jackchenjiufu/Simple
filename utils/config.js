/**
 * 全局配置（唯一配置源）
 * 域名/API 地址变更只需改这里
 */

const config = {
  /** 服务器域名（不含端口） */
  host: '139.196.185.197',
  /** 服务端口 */
  port: '7070',
  /** 站点根路径前缀 */
  sitePath: '/doo',

  /** API 基础地址（带尾斜杠）
   * 版本段由后端 api_version.php 控制：App 启动时自动拉取并写入 storage('apiVersion')，
   * 1=v1(无版本段) / 2=v2(/api/v2/)；storage 缺失时默认 v1 */
  get baseUrl() {
    const v = Number(uni.getStorageSync('apiVersion') || 1)
    const seg = v > 1 ? ('v' + v + '/') : ''
    return `http://${this.host}:${this.port}${this.sitePath}/server/api/` + seg
  },

  /** 站点根地址（含前缀，无尾斜杠） */
  get siteUrl() {
    return `http://${this.host}:${this.port}${this.sitePath}`
  },

  /** 上传目录地址（含前缀，无尾斜杠） */
  get uploadsUrl() {
    return `${this.siteUrl}/server/uploads`
  },

  /** 默认头像 */
  defaultAvatar: '/server/uploads/default_avatar.png',
  /** 默认封面 */
  defaultCover: '/static/img/default-cover.png',

  /**
   * ---- 私聊 WebSocket 推送配置 ----
   * 对应 websocket/ws-server.js，部署/反代说明见 websocket/README.md
   */
  /** 总开关：未部署 WS 服务或需要退回纯轮询时置 false */
  wsEnabled: true,
  /** 协议：直连用 ws；经 nginx wss 反代时改为 wss */
  wsProtocol: 'ws',
  /** WS 主机：留空则复用上面的 host */
  wsHost: '',
  /** WS 端口：ws-server 默认 1884；nginx wss 反代一般为 443 */
  wsPort: '1884',
  /** WS 路径：直连为 '/'；nginx 反代按实际 location 填写（如 '/doo/ws/'） */
  wsPath: '/',

  /** WebSocket 地址（开关关闭时返回空串） */
  get wsUrl() {
    if (!this.wsEnabled) return ''
    const host = this.wsHost || this.host
    return `${this.wsProtocol}://${host}:${this.wsPort}${this.wsPath}`
  }
}

export default config
