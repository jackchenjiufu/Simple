<template>
  <div>
    <div class="header-row">
      <h2 style="margin:0">系统监控</h2>
      <div class="header-controls">
        <span class="hint-text">更新于 {{ updatedAt || '—' }}</span>
        <el-switch v-model="auto" active-text="自动刷新" size="small" style="margin-right:12px" />
        <el-button size="small" :loading="probing" @click="doProbe">立即探测</el-button>
        <el-button type="primary" size="small" :loading="refreshing" @click="loadAll()">刷新</el-button>
      </div>
    </div>

    <!-- 鉴权/权限错误态 -->
    <el-alert
      v-if="authError"
      :type="authError.type"
      :title="authError.title"
      :description="authError.desc"
      show-icon
      :closable="false"
      style="margin-top:12px"
    />
    <!-- 一般错误态 -->
    <el-alert
      v-else-if="errMsg"
      type="error"
      :title="errMsg"
      show-icon
      :closable="false"
      style="margin-top:12px"
    >
      <template #default>
        <el-button size="small" style="margin-top:6px" @click="loadAll()">重试</el-button>
      </template>
    </el-alert>

    <!-- 概览卡片 -->
    <el-row :gutter="16" style="margin-top:12px" v-loading="loading">
      <el-col :xs="12" :sm="6">
        <el-card shadow="never" body-style="padding:14px 18px">
          <div class="stat-label">服务在线</div>
          <div class="stat-value">
            <span :class="svcTotal && svcOnline === svcTotal ? 'txt-ok' : 'txt-warn'">{{ svcOnline ?? '-' }}</span>
            <span class="stat-sub">/ {{ svcTotal ?? '-' }}</span>
          </div>
          <div class="stat-foot">{{ groupSummary }}</div>
        </el-card>
      </el-col>
      <el-col :xs="12" :sm="6">
        <el-card shadow="never" body-style="padding:14px 18px">
          <div class="stat-label">今日告警</div>
          <div class="stat-value">{{ alertToday.today_total ?? 0 }}</div>
          <div class="stat-foot">真人 {{ alertToday.today_human ?? 0 }} · 待处理 {{ alertToday.today_pending ?? 0 }}</div>
        </el-card>
      </el-col>
      <el-col :xs="12" :sm="6">
        <el-card shadow="never" body-style="padding:14px 18px">
          <div class="stat-label">主机在线</div>
          <div class="stat-value">
            <span :class="hosts.length && hostsUp === hosts.length ? 'txt-ok' : 'txt-warn'">{{ hostsUp }}</span>
            <span class="stat-sub">/ {{ hosts.length }}</span>
          </div>
          <div class="stat-foot">数据源 {{ dashboard?.source || '—' }}</div>
        </el-card>
      </el-col>
      <el-col :xs="12" :sm="6">
        <el-card shadow="never" body-style="padding:14px 18px">
          <div class="stat-label">今日推送 / 已过滤</div>
          <div class="stat-value">{{ alertToday.today_pushed ?? 0 }}<span class="stat-sub"> / {{ alertToday.today_filtered ?? 0 }}</span></div>
          <div class="stat-foot">告警通知</div>
        </el-card>
      </el-col>
    </el-row>

    <!-- 主机 -->
    <div class="section-title">主机 <span class="section-sub">CPU / 内存 / 磁盘 / 负载</span></div>
    <el-empty v-if="!loading && !hosts.length" description="暂无主机数据" :image-size="60" />
    <el-row v-else :gutter="16">
      <el-col v-for="h in hosts" :key="h.host" :xs="24" :sm="12" :lg="8">
        <el-card shadow="never" class="host-card" body-style="padding:14px 16px">
          <div class="host-hd">
            <div class="host-name-wrap">
              <div class="host-name">{{ h.host }}</div>
              <div class="host-ip">{{ h.ip || '—' }}</div>
            </div>
            <el-tag :type="h.up ? 'success' : 'danger'" size="small">{{ h.up ? '在线' : '离线' }}</el-tag>
          </div>

          <div class="metric" v-for="m in hostMetrics(h)" :key="m.label">
            <div class="metric-top">
              <span>{{ m.label }}</span>
              <b :style="{ color: barColor(m.value) }">{{ fmtPct(m.value) }}</b>
            </div>
            <el-progress :percentage="clampPct(m.value)" :stroke-width="8" :show-text="false" :color="barColor(m.value)" />
          </div>

          <div class="host-foot">
            <span>负载 {{ numOr(h.load) }}</span>
            <span>温度 {{ h.temp == null ? '—' : h.temp + '°C' }}</span>
            <span>运行 {{ h.uptime_days == null ? '—' : h.uptime_days + ' 天' }}</span>
            <span>↓ {{ mbps(h.net_rx) }} · ↑ {{ mbps(h.net_tx) }}</span>
            <el-button link type="primary" size="small" class="host-detail-btn" @click="openHost(h)">详情 ›</el-button>
          </div>
        </el-card>
      </el-col>
    </el-row>

    <!-- 服务探测 -->
    <div class="section-title svc-title">
      <div>
        服务探测
        <span class="section-sub">共 {{ svcList.length }} 项 · 在线 {{ svcOnline ?? '-' }}</span>
      </div>
      <el-button v-if="canManage" size="small" @click="openSvcMgr">管理</el-button>
    </div>
    <el-card shadow="never" body-style="padding:0">
      <el-table :data="svcList" v-loading="loading" stripe :empty-text="loading ? '加载中…' : '暂无服务数据'">
        <el-table-column label="服务" min-width="150">
          <template #default="{ row }">
            <b>{{ row.name }}</b>
            <span class="muted" style="margin-left:6px">{{ row.skey }}</span>
          </template>
        </el-table-column>
        <el-table-column label="分组" width="90">
          <template #default="{ row }">
            <el-tag size="small" effect="plain" :type="row.grp === 'cloud' ? 'primary' : 'info'">
              {{ row.grp === 'cloud' ? '云端' : row.grp === 'lan' ? '内网' : row.grp }}
            </el-tag>
          </template>
        </el-table-column>
        <el-table-column label="方式" width="76">
          <template #default="{ row }">{{ (row.kind || '').toUpperCase() }}</template>
        </el-table-column>
        <el-table-column label="探测目标" min-width="240" show-overflow-tooltip>
          <template #default="{ row }">{{ row.check_url || row.target || '—' }}</template>
        </el-table-column>
        <el-table-column label="状态" width="82">
          <template #default="{ row }">
            <el-tag size="small" :type="row.ok ? 'success' : 'danger'">{{ row.ok ? '正常' : '异常' }}</el-tag>
          </template>
        </el-table-column>
        <el-table-column label="延迟" width="96">
          <template #default="{ row }">
            <span :style="{ color: latencyColor(row.latency_ms) }">
              {{ row.latency_ms == null ? '—' : row.latency_ms + ' ms' }}
            </span>
          </template>
        </el-table-column>
        <el-table-column label="启用" width="70">
          <template #default="{ row }">{{ row.enabled ? '是' : '否' }}</template>
        </el-table-column>
        <el-table-column label="检测时间" width="170">
          <template #default="{ row }">{{ fmtTime(row.checked_at) }}</template>
        </el-table-column>
      </el-table>
    </el-card>

    <!-- 告警 -->
    <div class="section-title">
      告警 <span class="section-sub">最近 {{ alerts.length }} 条</span>
    </div>
    <el-card shadow="never" body-style="padding:4px 16px">
      <el-empty v-if="!loading && !alerts.length" description="暂无告警" :image-size="60" />
      <div v-for="a in alerts" :key="a.id" class="alert-item">
        <div class="alert-dot" :class="'kind-' + (a.kind || 'other')"></div>
        <div class="alert-main">
          <div class="alert-line1">
            <el-tag size="small" :type="kindTag(a.kind)" effect="light">{{ kindText(a.kind) }}</el-tag>
            <span class="alert-ch">{{ a.channel || a.camera || '—' }}</span>
            <span class="alert-time">{{ fmtTime(a.created_at || a.ts) }}</span>
            <span v-if="a.pushed" class="muted">已推送</span>
            <span v-if="a.verdict" class="muted">裁决：{{ a.verdict }}</span>
          </div>
          <div class="alert-note">{{ plain(a.meta && a.meta.note) || (a.meta && a.meta.event) || '—' }}</div>
        </div>
        <el-image
          v-if="a.image_path"
          :src="imgUrl(a.image_path)"
          :preview-src-list="[imgUrl(a.image_path)]"
          preview-teleported
          fit="cover"
          class="alert-img"
          lazy
        />
      </div>
    </el-card>

    <!-- 主机详情（网口 / 端口 / 日志） -->
    <el-dialog v-model="hostDlg" :title="hostTitle" width="min(760px, 94vw)" append-to-body>
      <div v-loading="hostLoading" class="host-dlg-body">
        <el-alert
          v-if="hostHint"
          type="info"
          :title="hostHint"
          show-icon
          :closable="false"
          style="margin-bottom:12px"
        />

        <h4 class="dlg-sec">网口状态 <span class="muted">({{ hostNet.length }})</span></h4>
        <div v-if="!hostNet.length" class="dlg-empty">暂无网口数据</div>
        <div v-for="d in hostNet" :key="d.dev" class="nic-row">
          <el-tag size="small" :type="d.up ? 'success' : 'info'">{{ d.up ? '已连接' : '未连接' }}</el-tag>
          <b>{{ d.dev }}</b>
          <span class="muted">{{ d.speed_mbps ? d.speed_mbps + ' Mbps' : d.duplex === 'full' ? '全双工' : '速率未知' }}</span>
          <span>↓ {{ rateFmt(d.rx_bps) }}　↑ {{ rateFmt(d.tx_bps) }}</span>
          <span class="muted mono">{{ d.mac || '—' }}</span>
        </div>

        <h4 class="dlg-sec">监听端口 <span class="muted">({{ hostPorts.items.length }})</span></h4>
        <div v-if="!hostPorts.items.length" class="dlg-empty">暂无端口数据</div>
        <div v-for="p in hostPorts.items" :key="p.proto + '-' + p.port" class="port-row">
          <span class="port-no mono">{{ p.proto ? p.proto + ':' : ':' }}{{ p.port }}</span>
          <span class="port-proc">{{ p.proc || p.addr || '—' }}</span>
          <span v-if="p.note" class="muted">{{ p.note }}</span>
          <el-tag v-else-if="p.ok === false" type="danger" size="small">不通</el-tag>
        </div>

        <h4 class="dlg-sec">日志 <span class="muted">({{ hostLogs.items.length }})</span></h4>
        <div class="log-box">
          <div v-if="!hostLogs.items.length" class="dlg-empty">暂无日志{{ hostLogs.hint ? '：' + hostLogs.hint : '' }}</div>
          <div v-for="(l, i) in hostLogs.items" :key="i" class="log-line">
            <span class="log-t">{{ shortTime(l.t) }}</span>
            <span :class="'log-lv-' + (l.level || 'info')">{{ l.msg }}</span>
          </div>
        </div>
      </div>
      <template #footer>
        <el-button size="small" :loading="hostLoading" @click="reloadHost">刷新</el-button>
        <el-button size="small" @click="hostDlg = false">关闭</el-button>
      </template>
    </el-dialog>

    <!-- 服务管理（新增 / 编辑 / 删除 / 启用 / 单条探测） -->
    <el-dialog v-model="svcMgrDlg" title="服务管理" width="min(920px, 96vw)" append-to-body>
      <div class="svc-mgr-bar">
        <span class="muted" style="font-size:12px">共 {{ svcList.length }} 项；停用后不再探测，也不计入在线与告警</span>
        <el-button type="primary" size="small" @click="openSvcCreate">+ 新增服务</el-button>
      </div>
      <el-table :data="svcList" stripe v-loading="loading" max-height="56vh" :empty-text="loading ? '加载中…' : '暂无服务，点右上「新增服务」添加'">
        <el-table-column label="服务" min-width="140">
          <template #default="{ row }">
            <b>{{ row.name }}</b>
            <span class="muted" style="margin-left:6px">{{ row.skey }}</span>
          </template>
        </el-table-column>
        <el-table-column label="分组" width="76">
          <template #default="{ row }">
            <el-tag size="small" effect="plain" :type="row.grp === 'cloud' ? 'primary' : 'info'">
              {{ row.grp === 'cloud' ? '云端' : row.grp === 'lan' ? '内网' : row.grp }}
            </el-tag>
          </template>
        </el-table-column>
        <el-table-column label="方式" width="62">
          <template #default="{ row }">{{ (row.kind || '').toUpperCase() }}</template>
        </el-table-column>
        <el-table-column label="探测目标" min-width="180" show-overflow-tooltip>
          <template #default="{ row }">{{ row.check_url || row.target || '—' }}</template>
        </el-table-column>
        <el-table-column label="排序" width="60" prop="sort" />
        <el-table-column label="启用" width="70">
          <template #default="{ row }">
            <el-switch :model-value="isEnabled(row)" :loading="svcBusyId === row.id" @change="(v) => toggleSvc(row, v)" />
          </template>
        </el-table-column>
        <el-table-column label="操作" width="166" fixed="right">
          <template #default="{ row }">
            <el-button link type="primary" size="small" @click="openSvcEdit(row)">编辑</el-button>
            <el-button link type="primary" size="small" :loading="svcProbingId === row.id" @click="probeSvc(row)">探测</el-button>
            <el-button link type="danger" size="small" @click="removeSvc(row)">删除</el-button>
          </template>
        </el-table-column>
      </el-table>
      <template #footer>
        <el-button size="small" @click="svcMgrDlg = false">关闭</el-button>
      </template>
    </el-dialog>

    <!-- 新增 / 编辑服务 -->
    <el-dialog v-model="svcFormDlg" :title="svcForm.id ? '编辑服务' : '新增服务'" width="min(560px, 94vw)" append-to-body :close-on-click-modal="false">
      <el-form :model="svcForm" label-width="96px" @submit.prevent>
        <el-form-item label="标识 skey" required>
          <el-input v-model="svcForm.skey" placeholder="唯一英文标识，如 nas-web" :disabled="!!svcForm.id" />
          <div class="form-hint">用于唯一标识该服务，建议小写英文/数字/连字符{{ svcForm.id ? '；创建后不可修改' : '' }}</div>
        </el-form-item>
        <el-form-item label="名称" required>
          <el-input v-model="svcForm.name" placeholder="显示名称，如 群晖 NAS" />
        </el-form-item>
        <el-form-item label="分组" required>
          <el-select v-model="svcForm.grp" filterable allow-create default-first-option style="width:100%" placeholder="选择或输入分组">
            <el-option label="内网 (lan)" value="lan" />
            <el-option label="云端 (cloud)" value="cloud" />
          </el-select>
        </el-form-item>
        <el-form-item label="探测方式" required>
          <el-radio-group v-model="svcForm.kind">
            <el-radio value="http">HTTP(S)</el-radio>
            <el-radio value="tcp">TCP 端口</el-radio>
          </el-radio-group>
        </el-form-item>
        <el-form-item label="探测目标" required>
          <el-input v-model="svcForm.target" :placeholder="svcForm.kind === 'tcp' ? '例如 192.168.1.32:8096' : '例如 https://example.com/health'" />
          <div class="form-hint">{{ svcForm.kind === 'tcp' ? '填 host:port' : '填完整 URL（http:// 或 https:// 开头）' }}</div>
        </el-form-item>
        <el-form-item v-if="svcForm.kind === 'http'" label="检测地址">
          <el-input v-model="svcForm.check_url" placeholder="可选；留空则用探测目标" />
        </el-form-item>
        <el-form-item label="排序">
          <el-input-number v-model="svcForm.sort" :min="0" :max="9999" controls-position="right" />
          <div class="form-hint" style="width:100%">数字越小排越前</div>
        </el-form-item>
        <el-form-item label="启用">
          <el-switch v-model="svcForm.enabled" />
          <span class="form-hint" style="margin-left:8px">停用后不再探测，也不计入在线与告警</span>
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button size="small" @click="svcFormDlg = false">取消</el-button>
        <el-button type="primary" size="small" :loading="svcSaving" @click="saveSvc">保存</el-button>
      </template>
    </el-dialog>
  </div>
</template>

<script setup>
import { ref, computed, watch, onMounted, onUnmounted } from 'vue'
import { ElMessage, ElMessageBox } from 'element-plus'
import {
  fetchOverview,
  fetchServices,
  probeServices,
  fetchAlerts,
  fetchDashboard,
  fetchHostDetail,
  fetchHostLogs,
  createService,
  updateService,
  deleteService,
  probeService,
} from '@/api/monitor'

const loading = ref(false)
const refreshing = ref(false)
const probing = ref(false)
const auto = ref(true)
const overview = ref(null)
const dashboard = ref(null)
const services = ref([])
const alerts = ref([])
const updatedAt = ref('')
const errMsg = ref('')
const authError = ref(null)
let timer = null

const svcTotal = computed(() => overview.value?.services?.total ?? (services.value.length || null))
const svcOnline = computed(() => overview.value?.services?.online ?? svcList.value.filter((s) => s.ok).length)
const alertToday = computed(() => overview.value?.alerts || {})
const hosts = computed(() => (Array.isArray(dashboard.value?.hosts) ? dashboard.value.hosts : []))
const hostsUp = computed(() => hosts.value.filter((h) => h.up).length)
const svcList = computed(() => {
  const list = services.value.length ? services.value : (overview.value?.services?.list || [])
  return Array.isArray(list) ? list : []
})
const groupSummary = computed(() => {
  const gs = overview.value?.services?.groups
  if (!Array.isArray(gs) || !gs.length) return '服务健康探测'
  return gs.map((g) => `${g.grp === 'cloud' ? '云端' : g.grp === 'lan' ? '内网' : g.grp} ${g.online}/${g.total}`).join(' · ')
})

async function loadAll(silent = false) {
  if (refreshing.value) return
  refreshing.value = true
  if (!silent) loading.value = true
  errMsg.value = ''
  authError.value = null

  const results = await Promise.allSettled([
    fetchOverview(),
    fetchDashboard(),
    fetchServices(true),
    fetchAlerts(30),
  ])
  const keys = ['overview', 'dashboard', 'services', 'alerts']
  let firstErr = null
  results.forEach((r, i) => {
    if (r.status === 'fulfilled') {
      if (keys[i] === 'overview') overview.value = r.value || null
      if (keys[i] === 'dashboard') dashboard.value = r.value || null
      if (keys[i] === 'services') services.value = Array.isArray(r.value) ? r.value : []
      if (keys[i] === 'alerts') alerts.value = Array.isArray(r.value) ? r.value : []
    } else if (!firstErr) {
      firstErr = r.reason
    }
  })

  const allFailed = results.every((r) => r.status === 'rejected')
  const authFailed = allFailed && firstErr && (firstErr.code === 401 || firstErr.code === 403)
  if (authFailed) {
    if (firstErr.code === 403) {
      authError.value = {
        type: 'warning',
        title: '该功能仅超级管理员可见（403）',
        desc: '系统监控接口只对 super_admin 开放，请用超级管理员账号登录。',
      }
    } else {
      authError.value = {
        type: 'error',
        title: '监控接口未授权（401）',
        desc:
          (firstErr.message || '登录已失效') +
          '。监控接口只认 DOO 用户登录 token（Authorization: Bearer），网页后台的全局管理 token 会被拒；需后端放行或在 App 内打开。',
      }
    }
  } else if (allFailed) {
    errMsg.value = '加载失败：' + (firstErr?.message || '网络异常')
  } else if (firstErr) {
    errMsg.value = '部分数据加载失败：' + (firstErr.message || '网络异常')
  }

  loading.value = false
  refreshing.value = false
  updatedAt.value = nowStr()
}

async function doProbe() {
  if (probing.value) return
  probing.value = true
  try {
    const r = await probeServices()
    ElMessage.success(`探测完成：${r?.online ?? '-'} / ${r?.total ?? '-'} 在线`)
    await loadAll(true)
  } catch (e) {
    if (e?.code === 401 || e?.code === 403) {
      ElMessage.error(e.message || '无权限探测')
    } else {
      ElMessage.error('探测失败：' + (e?.message || '网络异常'))
    }
  } finally {
    probing.value = false
  }
}

function startTimer() {
  stopTimer()
  if (auto.value) timer = setInterval(() => loadAll(true), 30000)
}
function stopTimer() {
  if (timer) {
    clearInterval(timer)
    timer = null
  }
}
watch(auto, startTimer)

/* ---------- 主机详情 ---------- */
const hostDlg = ref(false)
const hostName = ref('')
const hostLoading = ref(false)
const hostNet = ref([])
const hostPorts = ref({ available: false, items: [], hint: '' })
const hostLogs = ref({ available: false, items: [], hint: '' })
const hostHint = computed(() => hostPorts.value.hint || hostLogs.value.hint || '')
const hostTitle = computed(() => (hostName.value ? hostName.value + ' · 详情' : '主机详情'))

async function loadHost() {
  const host = hostName.value
  if (!host) return
  hostLoading.value = true
  hostNet.value = []
  hostPorts.value = { available: false, items: [], hint: '' }
  hostLogs.value = { available: false, items: [], hint: '' }
  const [d, l] = await Promise.allSettled([fetchHostDetail(host), fetchHostLogs(host, 100, 'all')])
  if (hostName.value !== host) return
  if (d.status === 'fulfilled' && d.value) {
    hostNet.value = Array.isArray(d.value.net) ? d.value.net : []
    hostPorts.value = d.value.ports || { available: false, items: [], hint: '' }
  } else if (d.status === 'rejected') {
    hostPorts.value = { available: false, items: [], hint: d.reason?.message || '读取失败' }
  }
  if (l.status === 'fulfilled') {
    hostLogs.value = l.value || { available: false, items: [], hint: '' }
  } else if (l.status === 'rejected') {
    hostLogs.value = { available: false, items: [], hint: l.reason?.message || '读取失败' }
  }
  hostLoading.value = false
}
function openHost(h) {
  hostName.value = h.host
  hostDlg.value = true
  loadHost()
}
function reloadHost() {
  if (!hostLoading.value) loadHost()
}

/* ---------- 服务管理（新增 / 编辑 / 删除 / 启用 / 单条探测） ---------- */
const svcMgrDlg = ref(false)
const svcFormDlg = ref(false)
const svcSaving = ref(false)
const svcBusyId = ref(null)
const svcProbingId = ref(null)
// 仅超管可管理（后台菜单本来也只超管可见；拿不到角色时按可见处理，后端仍会鉴权）
const canManage = computed(() => {
  try {
    const info = JSON.parse(localStorage.getItem('adminInfo') || '{}')
    return !info.role || info.role === 'super_admin'
  } catch (e) {
    return true
  }
})
const blankSvc = () => ({ id: null, skey: '', name: '', grp: 'lan', kind: 'http', target: '', check_url: '', sort: 0, enabled: true })
const svcForm = ref(blankSvc())

function isEnabled(row) {
  return row && (Number(row.enabled) === 1 || row.enabled === true)
}
function openSvcMgr() {
  svcMgrDlg.value = true
  loadAll(true)
}
function openSvcCreate() {
  svcForm.value = blankSvc()
  svcFormDlg.value = true
}
function openSvcEdit(row) {
  svcForm.value = {
    id: row.id,
    skey: row.skey || '',
    name: row.name || '',
    grp: row.grp || 'lan',
    kind: row.kind || 'http',
    target: row.target || '',
    check_url: row.check_url || '',
    sort: Number(row.sort) || 0,
    enabled: isEnabled(row),
  }
  svcFormDlg.value = true
}
function validateSvc(f) {
  if (!String(f.skey || '').trim()) return '请填写标识 skey'
  if (!String(f.name || '').trim()) return '请填写名称'
  if (!f.grp) return '请选择分组'
  if (f.kind !== 'http' && f.kind !== 'tcp') return '探测方式只能是 http 或 tcp'
  const t = String(f.target || '').trim()
  if (!t) return '请填写探测目标'
  if (f.kind === 'http' && !/^https?:\/\/\S+$/i.test(t)) return 'HTTP 探测的目标需以 http:// 或 https:// 开头'
  if (f.kind === 'tcp' && !/^[\w.\-[\]]+:\d{1,5}$/.test(t)) return 'TCP 探测的目标格式应为 host:port，如 192.168.1.32:22'
  return ''
}
function svcPayload(f, enabled) {
  return {
    skey: String(f.skey || '').trim(),
    name: String(f.name || '').trim(),
    grp: f.grp,
    kind: f.kind,
    target: String(f.target || '').trim(),
    check_url: f.check_url ? String(f.check_url).trim() : '',
    sort: Number(f.sort) || 0,
    enabled: enabled ? 1 : 0,
  }
}
async function saveSvc() {
  const f = svcForm.value
  const bad = validateSvc(f)
  if (bad) {
    ElMessage.warning(bad)
    return
  }
  svcSaving.value = true
  try {
    const payload = svcPayload(f, f.enabled)
    if (f.id) await updateService(f.id, payload)
    else await createService(payload)
    ElMessage.success(f.id ? '已保存' : '已新增')
    svcFormDlg.value = false
    await loadAll(true)
  } catch (e) {
    ElMessage.error(e?.message || '保存失败')
  } finally {
    svcSaving.value = false
  }
}
async function toggleSvc(row, v) {
  const on = !!v
  if (!on) {
    try {
      await ElMessageBox.confirm(`停用后不再探测「${row.name}」，也不计入在线与告警。确定停用？`, '停用服务', {
        type: 'warning',
        confirmButtonText: '停用',
        cancelButtonText: '取消',
      })
    } catch (e) {
      return
    }
  }
  svcBusyId.value = row.id
  try {
    await updateService(row.id, svcPayload(row, on))
    ElMessage.success(on ? '已启用' : '已停用')
    await loadAll(true)
  } catch (e) {
    ElMessage.error(e?.message || '操作失败')
  } finally {
    svcBusyId.value = null
  }
}
async function removeSvc(row) {
  try {
    await ElMessageBox.confirm(`删除后不可恢复，确定删除服务「${row.name}」（${row.skey}）？`, '删除服务', {
      type: 'warning',
      confirmButtonText: '删除',
      cancelButtonText: '取消',
    })
  } catch (e) {
    return
  }
  svcBusyId.value = row.id
  try {
    await deleteService(row.id)
    ElMessage.success('已删除')
    await loadAll(true)
  } catch (e) {
    ElMessage.error(e?.message || '删除失败')
  } finally {
    svcBusyId.value = null
  }
}
async function probeSvc(row) {
  if (svcProbingId.value) return
  svcProbingId.value = row.id
  try {
    const r = await probeService(row.id)
    const okRaw = r && r.ok !== undefined ? r.ok : (r && r.success !== undefined ? r.success : undefined)
    const ok = okRaw === undefined ? true : okRaw === 1 || okRaw === true
    const ms = r && (r.latency_ms ?? r.latencyMs ?? r.ms)
    const msg = `${row.name} 探测${ok ? '正常' : '异常'}${ms != null ? '，' + ms + ' ms' : ''}`
    if (ok) ElMessage.success(msg)
    else ElMessage.warning(msg)
    await loadAll(true)
  } catch (e) {
    ElMessage.error(e?.message || '探测失败')
  } finally {
    svcProbingId.value = null
  }
}

/* ---------- 展示辅助 ---------- */
function pad2(n) {
  return String(n).padStart(2, '0')
}
function nowStr() {
  const d = new Date()
  return `${pad2(d.getHours())}:${pad2(d.getMinutes())}:${pad2(d.getSeconds())}`
}
function fmtTime(ts) {
  if (!ts) return '—'
  const d = new Date(ts)
  if (isNaN(d.getTime())) return String(ts)
  return `${d.getFullYear()}-${pad2(d.getMonth() + 1)}-${pad2(d.getDate())} ${pad2(d.getHours())}:${pad2(d.getMinutes())}:${pad2(d.getSeconds())}`
}
function shortTime(t) {
  const m = /T(\d{2}:\d{2}:\d{2})/.exec(String(t || ''))
  return m ? m[1] : String(t || '').slice(-8)
}
function hostMetrics(h) {
  return [
    { label: 'CPU', value: h.cpu },
    { label: '内存', value: h.mem },
    { label: '磁盘', value: h.disk_max },
  ]
}
function numOr(v) {
  return v === null || v === undefined || !Number.isFinite(Number(v)) ? '—' : Number(v).toFixed(2).replace(/\.00$/, '').replace(/(\.\d)0$/, '$1')
}
function fmtPct(v) {
  if (v === null || v === undefined || !Number.isFinite(Number(v))) return '—'
  return Number(v).toFixed(1) + '%'
}
function clampPct(v) {
  const n = Number(v)
  if (!Number.isFinite(n)) return 0
  return Math.max(0, Math.min(100, n))
}
function barColor(v) {
  const n = Number(v)
  if (!Number.isFinite(n)) return '#c0c4cc'
  if (n >= 85) return '#f56c6c'
  if (n >= 70) return '#e6a23c'
  return '#3071f6'
}
function latencyColor(ms) {
  const n = Number(ms)
  if (!Number.isFinite(n)) return '#909399'
  if (n > 1000) return '#f56c6c'
  if (n > 300) return '#e6a23c'
  return '#67c23a'
}
function mbps(v) {
  if (v === null || v === undefined || !Number.isFinite(Number(v))) return '—'
  const n = Number(v)
  if (n >= 1000) return `${(n / 1000).toFixed(1)} Gbps`
  if (n < 0.1) return '0 Mbps'
  return `${n.toFixed(n >= 10 ? 0 : 1)} Mbps`
}
function rateFmt(v) {
  const n = Number(v)
  if (!Number.isFinite(n) || n <= 0) return '0 B/s'
  if (n < 1024) return `${Math.round(n)} B/s`
  if (n < 1048576) return `${(n / 1024).toFixed(1)} KB/s`
  return `${(n / 1048576).toFixed(1)} MB/s`
}
const KIND_TEXT = { human: '真人', pending: '待裁决', other: '已过滤' }
function kindText(k) {
  return KIND_TEXT[k] || '已过滤'
}
function kindTag(k) {
  return k === 'human' ? 'danger' : k === 'pending' ? 'warning' : 'info'
}
function plain(s) {
  return String(s || '')
    .replace(/\*\*/g, '')
    .replace(/`/g, '')
    .trim()
}
function imgUrl(p) {
  if (!p) return ''
  const s = String(p)
  return /^https?:\/\//i.test(s) ? s : s.startsWith('/') ? s : '/' + s
}

onMounted(() => {
  loadAll()
  startTimer()
})
onUnmounted(stopTimer)
</script>

<style scoped>
.header-row { display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 8px; }
.svc-title { display: flex; align-items: center; justify-content: space-between; gap: 8px; }
.svc-mgr-bar { display: flex; align-items: center; justify-content: space-between; gap: 8px; margin-bottom: 10px; }
.form-hint { font-size: 12px; color: #909399; line-height: 1.4; margin-top: 2px; }
.header-controls { display: flex; align-items: center; flex-wrap: wrap; gap: 6px; }
.hint-text { color: #909399; font-size: 12px; margin-right: 6px; }
.stat-label { color: #909399; font-size: 13px; }
.stat-value { font-size: 26px; font-weight: 700; line-height: 1.3; }
.stat-sub { font-size: 14px; font-weight: 500; color: #909399; }
.stat-foot { color: #a0a4ad; font-size: 12px; margin-top: 2px; }
.txt-ok { color: #2ecc71; }
.txt-warn { color: #e6a23c; }
.section-title { margin: 20px 0 10px; font-size: 15px; font-weight: 600; color: #303133; }
.section-sub { font-weight: 400; font-size: 12px; color: #909399; margin-left: 8px; }
.host-card { margin-bottom: 16px; }
.host-hd { display: flex; align-items: flex-start; justify-content: space-between; gap: 8px; margin-bottom: 10px; }
.host-name { font-size: 15px; font-weight: 600; color: #1f2937; }
.host-ip { font-size: 12px; color: #909399; margin-top: 2px; }
.metric { margin-bottom: 8px; }
.metric-top { display: flex; justify-content: space-between; font-size: 12px; color: #606266; margin-bottom: 4px; }
.host-foot { display: flex; flex-wrap: wrap; gap: 4px 12px; font-size: 12px; color: #909399; margin-top: 10px; align-items: center; }
.host-detail-btn { margin-left: auto; padding: 0; }
.alert-item { display: flex; align-items: flex-start; gap: 10px; padding: 12px 0; border-bottom: 1px solid #f2f3f5; }
.alert-item:last-child { border-bottom: none; }
.alert-dot { width: 8px; height: 8px; border-radius: 50%; margin-top: 7px; background: #c0c4cc; flex-shrink: 0; }
.alert-dot.kind-human { background: #f56c6c; }
.alert-dot.kind-pending { background: #e6a23c; }
.alert-main { flex: 1; min-width: 0; }
.alert-line1 { display: flex; align-items: center; flex-wrap: wrap; gap: 8px; font-size: 12px; color: #606266; }
.alert-ch { font-weight: 600; color: #303133; }
.alert-time { color: #909399; }
.alert-note { font-size: 13px; color: #303133; margin-top: 4px; line-height: 1.5; word-break: break-word; }
.alert-img { width: 72px; height: 52px; border-radius: 6px; flex-shrink: 0; }
.muted { color: #909399; }
.mono { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: 12px; }
.dlg-sec { margin: 14px 0 8px; font-size: 14px; }
.dlg-empty { color: #909399; font-size: 12px; padding: 4px 0 8px; }
.nic-row { display: flex; flex-wrap: wrap; align-items: center; gap: 6px 12px; font-size: 12px; padding: 6px 0; border-bottom: 1px dashed #f0f1f3; }
.port-row { display: flex; flex-wrap: wrap; align-items: center; gap: 6px 10px; font-size: 12px; padding: 4px 0; }
.port-no { color: #1b44a6; font-weight: 600; }
.port-proc { color: #606266; }
.log-box { background: #1e2430; border-radius: 8px; padding: 10px 12px; max-height: 280px; overflow: auto; }
.log-line { display: flex; gap: 10px; font-size: 12px; line-height: 1.7; font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; color: #cfd8e3; word-break: break-all; }
.log-t { color: #7c8798; flex-shrink: 0; }
.log-lv-error { color: #ff7b72; }
.log-lv-warn { color: #e3b341; }
</style>
