<template>
  <div>
    <!-- ==================== 移动端（窄屏 <768px） ==================== -->
    <div v-if="isMobile" class="mc-wrap">
      <div class="mc-toolbar">
        <div class="mc-search" style="pointer-events:none;opacity:.8">摄像头监控 · 告警 / 识别</div>
        <div class="mc-fbtn" @click="load">{{ loading ? '刷新中...' : '刷新' }}</div>
      </div>
      <div class="mc-filters">
        <div class="mc-stat" style="flex:1">相机在线 {{ net.online }}/{{ net.total }}</div>
        <div class="mc-stat" style="flex:1">识别缓冲 {{ items.length }}</div>
      </div>
      <div v-if="errors.length" class="mc-card" style="border-left:3px solid #e5484d">
        <div class="mc-title" style="color:#e5484d">采集有失败</div>
        <div class="mc-meta" v-for="(e, i) in errors" :key="'e' + i" style="word-break:break-all">{{ e }}</div>
      </div>
      <div class="mc-list">
        <div class="mc-card" v-for="f in items" :key="'f' + f.id">
          <div class="mc-card-top">
            <div class="mc-title" style="flex:1">{{ f.name || ('通道 ' + f.ch) }} · {{ f.ts }}</div>
            <span class="mc-mod" :class="f.hit ? 'm-warn' : ''">{{ f.hit ? '命中' : '未命中' }}</span>
          </div>
          <img v-if="frames[f.id]" :src="frames[f.id]" style="width:100%;border-radius:8px;margin-top:8px;display:block" @click="open(f)" />
          <div class="mc-meta" style="margin-top:4px;color:#909399;font-size:12px">
            {{ kindName(f.kind) }}<span v-if="f.plate"> · 车牌 {{ f.plate }}</span>
            <span v-if="f.best != null"> · 置信 {{ f.best }}</span>
            <span v-if="f.thr != null"> / 门槛 {{ f.thr }}</span>
          </div>
        </div>
        <div class="mc-card" v-if="!items.length" style="color:#909399;font-size:12px">识别缓冲区为空（相机离线或近期无事件）</div>
        <div class="mc-card">
          <div class="mc-card-top">
            <div class="mc-title" style="flex:1">画面预览 · {{ pvChName }}</div>
            <span class="mc-mod" @click="previewing ? stopPreview() : startPreview()">{{ previewing ? '停止' : '预览' }}</span>
          </div>
          <img v-if="pvUrl" :src="pvUrl" style="width:100%;border-radius:8px;margin-top:8px;display:block" />
          <div v-else class="mc-meta" style="color:#909399;font-size:12px;margin-top:6px">{{ pvErr || '点右上「预览」抓一帧' }}</div>
          <div v-if="pvAt" class="mc-meta" style="color:#b3b6bf;font-size:12px;margin-top:4px">最近 {{ pvAt }} · {{ pvMs }} ms</div>
        </div>
        <div class="mc-card" v-if="plateTotal">
          <div class="mc-card-top">
            <div class="mc-title" style="flex:1">车牌识别 · 近 {{ plateDays }} 天</div>
            <span class="mc-mod">{{ plateDistinct }} 个牌</span>
          </div>
          <div class="mc-meta" style="color:#606266;font-size:12px;margin-top:4px">记录 {{ plateTotal }} · 认出 {{ plateTotal - plateUnmatched }}</div>
          <div class="mc-meta" style="color:#909399;font-size:12px;margin-top:4px">{{ plates.slice(0, 5).map(p => p.plate + '×' + p.n).join(' · ') }}</div>
        </div>
        <div class="mc-card" v-for="c in carShots.slice(0, 6)" :key="'mc' + c.id">
          <div class="mc-card-top">
            <div class="mc-title" style="flex:1">{{ c.plate }}</div>
            <span class="mc-mod">{{ (c.ts || '').slice(5, 16) }}</span>
          </div>
          <img :src="c.img" style="width:100%;border-radius:8px;margin-top:8px;display:block" />
        </div>
        <div class="mc-card" v-if="today.length">
          <div class="mc-title">今日告警</div>
          <div class="mc-meta" style="color:#606266;font-size:12px;margin-top:4px">机动车 {{ todayN('机动车') }} · 行人 {{ todayN('行人') }} · 非机动车 {{ todayN('非机动车') }}</div>
        </div>
        <div class="mc-card" v-for="(d, di) in daily.slice(0, 6)" :key="'d' + di">
          <div class="mc-card-top">
            <div class="mc-title" style="flex:1">{{ d.day }} · {{ d.class }}</div>
            <span class="mc-mod">{{ d.n }}</span>
          </div>
        </div>
        <div class="mc-card" v-for="t in net.targets" :key="'t' + t.key">
          <div class="mc-card-top">
            <div class="mc-title" style="flex:1">{{ t.name }}</div>
            <span class="mc-mod" :class="t.ok ? 'm-safe' : ''">{{ t.ok ? '在线' : '离线' }}</span>
          </div>
          <div class="mc-meta" style="color:#909399;font-size:12px">{{ t.host }} · 延迟 {{ t.ms != null ? t.ms + ' ms' : '-' }} · 丢包 {{ t.loss != null ? t.loss + '%' : '-' }}</div>
        </div>
        <div class="mc-card" v-for="(a, ai) in alerts" :key="'a' + ai">
          <div class="mc-card-top">
            <div class="mc-title" style="flex:1">{{ a.cam }} · {{ a.class }}</div>
            <span class="mc-mod">{{ a.n }}</span>
          </div>
        </div>
      </div>
      <div class="mc-tip" style="padding:8px 4px 0;color:#909399;font-size:12px">
        每 {{ autoSec }}s 自动刷新 · 最近 {{ probedAt || '-' }}
      </div>
    </div>

    <!-- ==================== 桌面端 ==================== -->
    <template v-else>
      <div class="header-row">
        <h2 style="margin:0">摄像头监控 · 告警 / 识别</h2>
        <div class="header-controls">
          <el-tag :type="net.online > 0 ? 'success' : 'danger'" size="small" style="margin-right:10px">相机在线 {{ net.online }}/{{ net.total }}</el-tag>
          <span style="color:#909399;font-size:12px;margin-right:10px">道路主相机 {{ cam.ip || '-' }} {{ cam.online ? '在线' : '离线' }}</span>
          <span v-if="probedAt" style="color:#909399;font-size:12px;margin-right:10px">最近 {{ probedAt }}</span>
          <el-switch v-model="auto" active-text="自动刷新" size="small" style="margin-right:12px" />
          <el-button type="primary" size="small" :loading="loading" @click="load">刷新</el-button>
        </div>
      </div>

      <el-alert v-if="errors.length" type="warning" :closable="false" show-icon style="margin-top:12px" title="camctl 部分接口失败" :description="errors.join('；')" />

      <el-row :gutter="16" style="margin-top:14px">
        <el-col :span="6">
          <el-card shadow="never" body-style="padding:14px 18px">
            <div class="stat-label">相机在线</div>
            <div class="stat-val">{{ net.online }}<span class="stat-sub"> / {{ net.total }}</span></div>
          </el-card>
        </el-col>
        <el-col :span="6">
          <el-card shadow="never" body-style="padding:14px 18px">
            <div class="stat-label">道路主相机 {{ cam.ip || '' }}</div>
            <div class="stat-val" :style="{ color: cam.online ? '#1a7f3a' : '#e5484d', fontSize: '22px' }">{{ cam.online ? '在线' : '离线' }}</div>
            <div class="stat-sub2">{{ cam.online ? ('事件流 ' + (cam.event_connected ? '已连' : '未连')) : (cam.error || '未响应') }}</div>
          </el-card>
        </el-col>
        <el-col :span="6">
          <el-card shadow="never" body-style="padding:14px 18px">
            <div class="stat-label">告警计数</div>
            <div class="stat-val">{{ alertTotal }}<span class="stat-sub"> 次</span></div>
            <div class="stat-sub2">{{ alerts.length }} 类（来自相机上传中心）</div>
          </el-card>
        </el-col>
        <el-col :span="6">
          <el-card shadow="never" body-style="padding:14px 18px">
            <div class="stat-label">识别缓冲区</div>
            <div class="stat-val">{{ items.length }}<span class="stat-sub"> 条</span></div>
            <div class="stat-sub2">命中 {{ hitCount }} 条 · 人形/车牌 自动跟播</div>
          </el-card>
        </el-col>
      </el-row>

      <el-card shadow="never" body-style="padding:14px 18px" style="margin-top:16px">
        <div class="sec-title">
          相机在线状态
          <span style="color:#909399;font-size:12px;font-weight:400">ping 探活 · 每 10s 一次</span>
        </div>
        <div v-if="!net.targets.length" style="color:#909399;font-size:12px">暂无数据</div>
        <div v-else class="cam-grid">
          <div v-for="t in net.targets" :key="t.key" class="cam-cell">
            <div class="cam-name">{{ t.name }}</div>
            <div class="cam-host">{{ t.host }}</div>
            <div class="cam-row">
              <el-tag :type="t.ok ? 'success' : 'info'" size="small">{{ t.ok ? '在线' : '离线' }}</el-tag>
              <span class="cam-meta">{{ t.ms != null ? t.ms + ' ms' : '-' }} · 丢包 {{ t.loss != null ? t.loss + '%' : '-' }}</span>
            </div>
          </div>
        </div>
      </el-card>

      <el-card shadow="never" body-style="padding:14px 18px" style="margin-top:16px">
        <div class="sec-title">
          识别记录（人形 / 车牌 自动跟播）
          <span style="color:#909399;font-size:12px;font-weight:400">盒子 camctl 环形缓冲 · 最近 40 条</span>
        </div>
        <div v-if="!items.length" style="color:#909399;font-size:12px">识别缓冲区为空（相机离线或近期无事件）</div>
        <div v-else class="see-grid">
          <div v-for="f in items" :key="'d' + f.id" class="see-cell">
            <div class="see-imgwrap" @click="open(f)">
              <img v-if="frames[f.id]" :src="frames[f.id]" class="see-img" />
              <div v-else class="see-ph">加载中</div>
            </div>
            <div class="see-meta">
              <div class="see-l1">
                <el-tag :type="f.hit ? 'warning' : 'info'" size="small">{{ f.hit ? '命中' : '未命中' }}</el-tag>
                <span class="see-name">{{ f.name || ('通道 ' + f.ch) }}</span>
                <span class="see-ts">{{ f.ts }}</span>
              </div>
              <div class="see-l2">
                {{ kindName(f.kind) }}<span v-if="f.plate"> · 车牌 {{ f.plate }}</span>
                <span v-if="f.best != null"> · 置信 {{ f.best }}</span>
                <span v-if="f.thr != null"> / 门槛 {{ f.thr }}</span>
                <span v-if="f.shade"> · {{ f.shade }}</span>
              </div>
            </div>
          </div>
        </div>
      </el-card>

      <el-card shadow="never" body-style="padding:14px 18px" style="margin-top:16px">
        <div class="sec-title">
          画面预览（抓帧）
          <span class="pv-ctl">
            <el-select v-model="pvCh" size="small" style="width:104px" @change="onPvChange">
              <el-option v-for="c in channels" :key="c.id" :value="c.id" :label="c.name" />
            </el-select>
            <el-select v-model="pvMode" size="small" style="width:96px;margin-left:8px" @change="onPvChange">
              <el-option value="person" label="人形" />
              <el-option value="ocr" label="车牌" />
            </el-select>
            <el-button size="small" type="primary" style="margin-left:8px" @click="previewing ? stopPreview() : startPreview()">{{ previewing ? '停止' : '打开预览' }}</el-button>
          </span>
        </div>
        <div style="color:#909399;font-size:12px;margin:-4px 0 10px">每次抓 1 帧 RTSP 画面并跑识别画框（约 1~3 秒），不是视频流；按 HLS 已关闭的约定，只做抓帧。</div>
        <div class="pv-box">
          <img v-if="pvUrl" :src="pvUrl" class="pv-img" />
          <div v-else class="pv-ph">{{ pvErr || (previewing ? '抓帧中...' : '点「打开预览」开始抓帧') }}</div>
        </div>
        <div v-if="pvErr && pvUrl" style="color:#e5484d;font-size:12px;margin-top:6px">{{ pvErr }}</div>
        <div v-if="pvAt" style="color:#909399;font-size:12px;margin-top:6px">最近抓帧 {{ pvAt }} · 耗时 {{ pvMs }} ms</div>
      </el-card>

      <el-card shadow="never" body-style="padding:14px 18px" style="margin-top:16px">
        <div class="sec-title">
          告警按天（近 7 天）
          <span style="color:#909399;font-size:12px;font-weight:400">今日 机动车 {{ todayN('机动车') }} · 行人 {{ todayN('行人') }} · 非机动车 {{ todayN('非机动车') }}</span>
        </div>
        <el-table v-if="daily.length" :data="daily" size="small" stripe max-height="360">
          <el-table-column prop="day" label="日期" width="120" />
          <el-table-column prop="class" label="类别" width="120" />
          <el-table-column prop="camera" label="相机" min-width="130" />
          <el-table-column prop="n" label="次数" width="110" />
        </el-table>
        <div v-else style="color:#909399;font-size:12px">暂无按天数据（Prometheus 没返回 hik_alert_daily）</div>
      </el-card>

      <el-card shadow="never" body-style="padding:14px 18px" style="margin-top:16px">
        <div class="sec-title">
          车牌识别（过车记录 · 近 {{ plateDays }} 天）
          <span style="color:#909399;font-size:12px;font-weight:400">记录 {{ plateTotal }} · 认出 {{ plateTotal - plateUnmatched }} · 未认出 {{ plateUnmatched }} · 不同车牌 {{ plateDistinct }}</span>
        </div>
        <div v-if="!plates.length && !carShots.length" style="color:#909399;font-size:12px">近 {{ plateDays }} 天没有过车记录</div>
        <template v-else>
          <el-table v-if="plates.length" :data="plates" size="small" stripe max-height="300">
            <el-table-column prop="plate" label="车牌" width="140" />
            <el-table-column prop="color" label="颜色" width="80" />
            <el-table-column prop="n" label="次数" width="90" />
            <el-table-column prop="last" label="最近出现" min-width="170" />
          </el-table>
          <div style="font-size:12px;color:#909399;margin:14px 0 8px">最近过车（带抓拍图，点图看大图）</div>
          <div v-if="carShots.length" class="see-grid">
            <div v-for="c in carShots" :key="'c' + c.id" class="see-cell">
              <div class="see-imgwrap" @click="openCar(c)"><img :src="c.img" class="see-img" loading="lazy" /></div>
              <div class="see-meta">
                <div class="see-l1">
                  <el-tag size="small" type="warning">{{ c.plate }}</el-tag>
                  <span class="see-name">{{ c.color ? c.color + '牌' : '' }}</span>
                  <span class="see-ts">{{ (c.ts || '').slice(11, 16) }}</span>
                </div>
                <div class="see-l2">{{ (c.ts || '').slice(0, 10) }} · {{ c.channel }}<span v-if="c.car"> · {{ c.car }}</span><span v-if="c.dir"> · {{ c.dir }}</span></div>
              </div>
            </div>
          </div>
        </template>
      </el-card>

      <el-card shadow="never" body-style="padding:14px 18px" style="margin-top:16px">
        <div class="sec-title">告警计数（按相机 × 类别）</div>
        <el-table v-if="alerts.length" :data="alerts" size="small" stripe>
          <el-table-column prop="cam" label="相机 IP" min-width="140" />
          <el-table-column prop="class" label="类别" min-width="120" />
          <el-table-column prop="n" label="累计次数" min-width="120" />
        </el-table>
        <div v-else style="color:#909399;font-size:12px">暂无告警计数</div>
      </el-card>

      <el-dialog v-model="carDlg" :title="carCur ? (carCur.plate + ' · ' + carCur.ts) : ''" width="720px">
        <img v-if="carCur" :src="carCur.img" style="width:100%;display:block;border-radius:6px" />
        <div v-if="carCur" style="margin-top:10px;color:#606266;font-size:13px">{{ carCur.channel }}<span v-if="carCur.color"> · {{ carCur.color }}牌</span><span v-if="carCur.car"> · {{ carCur.car }}</span><span v-if="carCur.dir"> · {{ carCur.dir }}</span></div>
      </el-dialog>

      <el-dialog v-model="dlg" :title="cur ? ((cur.name || ('通道 ' + cur.ch)) + ' · ' + cur.ts) : ''" width="720px">
        <img v-if="cur && frames[cur.id]" :src="frames[cur.id]" style="width:100%;display:block;border-radius:6px" />
        <div v-if="cur" style="margin-top:10px;color:#606266;font-size:13px;line-height:1.8">
          <div>{{ kindName(cur.kind) }} · {{ cur.hit ? '命中' : '未命中' }}<span v-if="cur.plate"> · 车牌 {{ cur.plate }}</span></div>
          <div v-if="cur.best != null">置信 {{ cur.best }}<span v-if="cur.thr != null"> / 门槛 {{ cur.thr }}</span><span v-if="cur.shade"> · {{ cur.shade }}</span></div>
          <div v-if="cur.persons && cur.persons.length">人形候选：{{ cur.persons.join(', ') }}</div>
          <div v-if="cur.plates && cur.plates.length">车牌候选：{{ cur.plates.map(p => p.code + '(' + p.conf + ')').join('、') }}</div>
        </div>
      </el-dialog>
    </template>
  </div>
</template>

<script setup>
import { ref, reactive, computed, onMounted, onUnmounted } from 'vue'
import { apiV4 } from '@/api'
import { useMobile } from '@/composables/useMobile'

const { isMobile } = useMobile()
const net = reactive({ total: 0, online: 0, updated: 0, targets: [] })
const cam = reactive({ online: false, error: '', ip: '', event_connected: false, event_error: '', push_count: 0 })
const alerts = ref([])
const items = ref([])
const errors = ref([])
const frames = reactive({})
const dlg = ref(false)
const cur = ref(null)
const probedAt = ref('')
const daily = ref([])
const today = ref([])
const plates = ref([])
const carShots = ref([])
const plateDays = ref(30)
const plateTotal = ref(0)
const plateUnmatched = ref(0)
const plateDistinct = ref(0)
const carDlg = ref(false)
const carCur = ref(null)
// 抓帧预览
const channels = ref([{ id: '33', name: '鹅厂前' }, { id: '38', name: '鹅厂后' }, { id: '37', name: '道路' }])
const pvCh = ref('33')
const pvMode = ref('person')
const previewing = ref(false)
const pvUrl = ref('')
const pvErr = ref('')
const pvAt = ref('')
const pvMs = ref(0)
let pvTimer = null
let pvUrlOld = ''
const loading = ref(false)
const auto = ref(true)
const autoSec = 10
let timer = null
const fetched = new Set()
const urls = []

const alertTotal = computed(() => alerts.value.reduce((s, a) => s + (Number(a.n) || 0), 0))
const hitCount = computed(() => items.value.filter(f => f.hit).length)

const kindName = (k) => ({ ocr: '车牌识别', person: '人形识别', both: '人形+车牌' }[k] || k || '识别')
const todayN = (cls) => { const r = today.value.find(t => t.class === cls); return r ? r.n : 0 }
const pvChName = computed(() => { const c = channels.value.find(x => x.id === pvCh.value); return c ? c.name : ('通道 ' + pvCh.value) })

// 抓帧预览：每 3 秒拉一帧（blob → objectURL），页面关闭/停止即停
const pvOnce = async () => {
  const t0 = Date.now()
  try {
    const r = await apiV4.get('/admin_camera/preview', { params: { ch: pvCh.value, mode: pvMode.value }, responseType: 'blob', timeout: 30000 })
    const u = URL.createObjectURL(r.data)
    if (pvUrlOld) { try { URL.revokeObjectURL(pvUrlOld) } catch (e) {} }
    pvUrlOld = u
    pvUrl.value = u
    pvErr.value = ''
    pvAt.value = new Date().toTimeString().slice(0, 8)
    pvMs.value = Date.now() - t0
  } catch (e) {
    let msg = errMsgOf(e)
    try {
      const txt = await e.response.data.text()
      const j = JSON.parse(txt)
      msg = j.message || j.error || msg
    } catch (_) {}
    pvErr.value = msg || '抓帧失败'
  }
}
const startPreview = () => {
  if (previewing.value) return
  previewing.value = true
  pvErr.value = ''
  pvOnce()
  pvTimer = setInterval(pvOnce, 3000)
}
const stopPreview = () => {
  previewing.value = false
  if (pvTimer) { clearInterval(pvTimer); pvTimer = null }
}
const onPvChange = () => { if (previewing.value) { pvErr.value = ''; pvOnce() } }
const errMsgOf = (e) => {
  const d = e?.response?.data
  return (d && (d.message || d.error)) || e?.message || '请求失败'
}

const loadFrames = async (list) => {
  for (const f of list) {
    if (!f || f.id == null || fetched.has(f.id)) continue
    fetched.add(f.id)
    try {
      const r = await apiV4.get('/admin_camera/frame', { params: { id: f.id }, responseType: 'blob', timeout: 8000 })
      const u = URL.createObjectURL(r.data)
      urls.push(u)
      frames[f.id] = u
    } catch (e) {
      fetched.delete(f.id)
    }
  }
}

const load = async () => {
  if (loading.value) return
  loading.value = true
  try {
    const r = await apiV4.get('/admin_camera')
    const d = r.data?.data || {}
    const n = d.net || {}
    net.total = n.total || 0
    net.online = n.online || 0
    net.updated = n.updated || 0
    net.targets = Array.isArray(n.targets) ? n.targets : []
    const c = d.cam || {}
    cam.online = !!c.online
    cam.error = c.error || ''
    cam.ip = c.ip || ''
    cam.event_connected = !!c.event_connected
    cam.event_error = c.event_error || ''
    cam.push_count = c.push_count || 0
    alerts.value = Array.isArray(d.alerts) ? d.alerts : []
    const see = d.see || {}
    items.value = (Array.isArray(see.items) ? see.items : []).slice().reverse()
    errors.value = Array.isArray(d.errors) ? d.errors : []
    daily.value = Array.isArray(d.daily) ? d.daily.filter(x => Number(x.n) > 0) : []
    today.value = Array.isArray(d.today) ? d.today : []
    if (Array.isArray(see.channels) && see.channels.length) channels.value = see.channels
    probedAt.value = new Date().toTimeString().slice(0, 8)
    loadFrames(items.value)
    loadPlates()
  } catch (e) {
    errors.value = [errMsgOf(e)]
  }
  loading.value = false
}

const loadPlates = async () => {
  try {
    const r = await apiV4.get('/admin_camera/plates', { params: { days: plateDays.value } })
    const d = r.data?.data || {}
    plateDays.value = d.days || plateDays.value
    plateTotal.value = d.total || 0
    plateUnmatched.value = d.unmatched || 0
    plateDistinct.value = d.distinct || 0
    plates.value = Array.isArray(d.top) ? d.top : []
    carShots.value = Array.isArray(d.recent) ? d.recent : []
  } catch (e) { /* 忽略：不影响主面板 */ }
}

const openCar = (c) => { carCur.value = c; carDlg.value = true }

const open = (f) => { cur.value = f; dlg.value = true }

onMounted(() => {
  load()
  timer = setInterval(() => { if (auto.value) load() }, autoSec * 1000)
})
onUnmounted(() => {
  if (timer) clearInterval(timer)
  stopPreview()
  if (pvUrlOld) { try { URL.revokeObjectURL(pvUrlOld) } catch (e) {} }
  urls.forEach(u => { try { URL.revokeObjectURL(u) } catch (e) {} })
})
</script>

<style scoped>
.header-row { display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 8px; }
.header-controls { display: flex; align-items: center; }
.sec-title { font-size: 14px; font-weight: 600; color: #303133; margin-bottom: 10px; display: flex; align-items: center; justify-content: space-between; }
.stat-label { font-size: 12px; color: #909399; }
.stat-val { font-size: 26px; font-weight: 700; color: #303133; line-height: 1.5; }
.stat-sub { font-size: 13px; font-weight: 400; color: #909399; }
.stat-sub2 { font-size: 12px; color: #909399; word-break: break-all; }
.cam-grid { display: grid; grid-template-columns: repeat(3, 1fr); gap: 10px; }
.cam-cell { background: #f7f8fa; border-radius: 8px; padding: 10px 12px; }
.cam-name { font-size: 13px; font-weight: 600; color: #303133; }
.cam-host { font-size: 12px; color: #909399; margin: 2px 0 6px; }
.cam-row { display: flex; align-items: center; gap: 8px; }
.cam-meta { font-size: 12px; color: #909399; }
.see-grid { display: grid; grid-template-columns: repeat(4, 1fr); gap: 12px; }
.see-cell { border: 1px solid #eef0f3; border-radius: 8px; overflow: hidden; background: #fff; }
.see-imgwrap { height: 150px; background: #f2f3f5; cursor: pointer; display: flex; align-items: center; justify-content: center; }
.see-img { width: 100%; height: 100%; object-fit: cover; display: block; }
.see-ph { font-size: 12px; color: #b3b6bf; }
.see-meta { padding: 8px 10px; }
.see-l1 { display: flex; align-items: center; gap: 6px; flex-wrap: wrap; }
.see-name { font-size: 12px; color: #303133; }
.see-ts { font-size: 12px; color: #909399; margin-left: auto; }
.see-l2 { font-size: 12px; color: #606266; margin-top: 4px; word-break: break-all; }
.pv-ctl { display: flex; align-items: center; font-weight: 400; }
.pv-box { background: #0f1115; border-radius: 8px; min-height: 300px; display: flex; align-items: center; justify-content: center; overflow: hidden; }
.pv-img { max-width: 100%; max-height: 520px; display: block; }
.pv-ph { color: #8b949e; font-size: 13px; padding: 24px; text-align: center; }
</style>
