<template>
  <div>
    <!-- ==================== 移动端（App web-view / 窄屏 <768px） ==================== -->
    <div v-if="isMobile" class="mc-wrap">
      <div class="mc-toolbar">
        <div class="mc-search" style="pointer-events:none;opacity:.8">IOT 管理 · 4DI/4DO</div>
        <div class="mc-fbtn" @click="load">{{ loading ? '刷新中...' : '刷新' }}</div>
      </div>
      <div class="mc-filters">
        <div class="mc-stat" style="flex:1">
          <span :class="['dot', online ? 'dot-ok' : 'dot-bad']"></span>
          {{ online ? '设备在线' : '设备离线' }} · {{ device || '-' }}
        </div>
      </div>
      <div v-if="!online" class="mc-card" style="border-left:3px solid #e5484d">
        <div class="mc-title" style="color:#e5484d">设备离线</div>
        <div class="mc-meta" style="word-break:break-all">{{ errText || '设备未响应' }}</div>
        <div class="mc-tip" style="padding-top:6px">链路：io-service（IO_SERVICE_URL）→ 汇控模块 {{ device || '未配置' }}</div>
      </div>

      <div class="mc-list">
        <div class="mc-card" v-for="(sc, si) in sensors" :key="'s' + si">
          <div class="mc-card-top">
            <div class="mc-title" style="flex:1">{{ sc.name }}</div>
            <span class="mc-mod" :class="sc.online ? 'm-safe' : ''">{{ sc.online ? '在线' : '离线' }}</span>
          </div>
          <div class="mc-data" style="margin-top:6px">
            温度 <b style="font-size:16px;color:#3071f6">{{ sc.temperature != null ? sc.temperature : '-' }}°C</b>
            <span style="color:#b3b6bf"> · 湿度 </span><b>{{ sc.humidity != null ? sc.humidity : '-' }}%</b>
            <span style="color:#b3b6bf"> · 电量 {{ sc.battery != null ? sc.battery + '%' : '-' }}</span>
          </div>
          <div class="mc-meta" style="margin-top:4px;color:#b3b6bf;font-size:12px">{{ sc.room || '' }}<span v-if="sc.error"> · {{ sc.error }}</span></div>
        </div>
        <div class="mc-card" v-for="(a, ai) in air" :key="'a' + ai">
          <div class="mc-card-top">
            <div class="mc-title" style="flex:1">{{ a.name }}</div>
            <span class="mc-mod" :class="a.online ? 'm-safe' : ''">{{ a.online ? '在线' : '离线' }}</span>
          </div>
          <div class="mc-data" style="margin-top:6px">
            PM2.5 <b :style="{ fontSize: '16px', color: pmColor(a.pm25) }">{{ a.pm25 != null ? a.pm25 : '-' }}</b> µg/m³
            <span style="color:#b3b6bf"> · </span>{{ a.temperature != null ? a.temperature : '-' }}°C
            <span style="color:#b3b6bf"> · </span>{{ a.humidity != null ? a.humidity : '-' }}%
          </div>
          <div class="mc-meta" style="margin-top:4px;color:#b3b6bf;font-size:12px">{{ a.room || '' }} · {{ a.power ? '运行中' : '已关机' }}<span v-if="a.mode_name"> · {{ a.mode_name }}</span> · 滤芯 {{ a.filter_life != null ? a.filter_life + '%' : '-' }}<span v-if="a.error"> · {{ a.error }}</span></div>
        </div>
        <div class="mc-card" v-for="(v, i) in 4" :key="'i' + i">
          <div class="mc-card-top">
            <div class="mc-title" style="flex:1">输入 {{ i + 1 }}</div>
            <span class="mc-mod" :class="inputs[i] === 1 ? 'm-warn' : ''">{{ inputs[i] === 1 ? '已触发' : (online ? '未触发' : '-') }}</span>
          </div>
        </div>
        <div class="mc-card" v-for="(v, i) in 4" :key="'o' + i">
          <div class="mc-card-top">
            <div class="mc-title" style="flex:1">输出 {{ i + 1 }}<span v-if="modes && modes[i] === 1" class="mc-mod m-safe" style="margin-left:6px">联动</span></div>
            <el-switch :model-value="outputs[i] === 1" :disabled="!online || busy === i + 1" @change="val => onToggle(i + 1, val)" />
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
        <h2 style="margin:0">IOT 管理 · 汇控 4DI/4DO</h2>
        <div class="header-controls">
          <el-tag :type="online ? 'success' : 'danger'" size="small" style="margin-right:10px">{{ online ? '设备在线' : '设备离线' }}</el-tag>
          <span style="color:#909399;font-size:12px;margin-right:10px">设备 {{ device || '-' }}</span>
          <span v-if="probedAt" style="color:#909399;font-size:12px;margin-right:10px">最近 {{ probedAt }}</span>
          <el-switch v-model="auto" active-text="自动刷新" size="small" style="margin-right:12px" />
          <el-button type="primary" size="small" :loading="loading" @click="load">刷新</el-button>
        </div>
      </div>

      <el-alert
        v-if="!online"
        type="error"
        :closable="false"
        show-icon
        style="margin-top:12px"
        title="设备离线 / 采集服务不可达"
        :description="(errText || '设备未响应') + '　链路：io-service（IO_SERVICE_URL，默认 127.0.0.1:19097）→ 汇控模块 ' + (device || '-')"
      />

      <el-row :gutter="16" style="margin-top:14px">
        <el-col :span="12">
          <el-card shadow="never" body-style="padding:14px 18px">
            <div class="sec-title">数字量输入（DI）</div>
            <div class="io-grid">
              <div v-for="(v, i) in 4" :key="'di' + i" class="io-cell">
                <div class="io-cell-name">输入 {{ i + 1 }}</div>
                <el-tag :type="inputs[i] === 1 ? 'warning' : 'info'" size="small">{{ inputs[i] === 1 ? '已触发' : (online ? '未触发' : '-') }}</el-tag>
              </div>
            </div>
          </el-card>
        </el-col>
        <el-col :span="12">
          <el-card shadow="never" body-style="padding:14px 18px">
            <div class="sec-title">
              数字量输出（DO）
              <span class="sec-actions">
                <el-button size="small" :disabled="!online" @click="onAll(true)">全开</el-button>
                <el-button size="small" :disabled="!online" @click="onAll(false)">全关</el-button>
              </span>
            </div>
            <div class="io-grid">
              <div v-for="(v, i) in 4" :key="'do' + i" class="io-cell">
                <div class="io-cell-name">输出 {{ i + 1 }}</div>
                <el-switch :model-value="outputs[i] === 1" :disabled="!online || busy === i + 1" @change="val => onToggle(i + 1, val)" />
              </div>
            </div>
          </el-card>
        </el-col>
      </el-row>

      <el-card shadow="never" body-style="padding:14px 18px" style="margin-top:16px">
        <div class="sec-title">通道工作模式</div>
        <div style="color:#909399;font-size:12px;margin:-4px 0 10px">只开放 普通 / 联动（联动＝输入 N 触发输出 N，断网也能本地动作）。点动 / 自锁 / 自动复位 实测该固件不支持，已禁用。</div>
        <div class="io-grid">
          <div v-for="(v, i) in 4" :key="'m' + i" class="io-cell" style="align-items:flex-start">
            <div class="io-cell-name">输出 {{ i + 1 }}</div>
            <el-select
              :model-value="modes && modes[i] !== undefined ? modes[i] : null"
              size="small"
              style="width:110px"
              :disabled="!online || busy === i + 1"
              placeholder="-"
              @change="val => onMode(i + 1, val)"
            >
              <el-option :value="0" label="普通" />
              <el-option :value="1" label="联动" />
            </el-select>
          </div>
        </div>
      </el-card>
      <el-card shadow="never" body-style="padding:14px 18px" style="margin-top:16px">
        <div class="sec-title">
          温湿度计
          <span style="color:#909399;font-size:12px;font-weight:400">更新 {{ sensorsTime || '-' }}</span>
        </div>
        <div v-if="!sensors.length" style="color:#909399;font-size:12px">暂无传感器数据</div>
        <div v-else class="io-grid">
          <div v-for="(sc, si) in sensors" :key="'s' + si" class="io-cell" style="flex-direction:column;align-items:flex-start;gap:6px">
            <div style="display:flex;align-items:center;justify-content:space-between;width:100%">
              <span class="io-cell-name">{{ sc.name }}</span>
              <el-tag :type="sc.online ? 'success' : 'info'" size="small">{{ sc.online ? '在线' : '离线' }}</el-tag>
            </div>
            <div style="display:flex;align-items:baseline;gap:18px">
              <div><span style="font-size:26px;font-weight:700;color:#3071f6">{{ sc.temperature != null ? sc.temperature : '-' }}</span><span style="font-size:12px;color:#909399"> °C</span></div>
              <div><span style="font-size:18px;font-weight:600;color:#67c23a">{{ sc.humidity != null ? sc.humidity : '-' }}</span><span style="font-size:12px;color:#909399"> %RH</span></div>
              <div style="color:#909399;font-size:12px">电量 {{ sc.battery != null ? sc.battery + '%' : '-' }}</div>
            </div>
            <div style="color:#b3b6bf;font-size:12px">{{ sc.room || '' }}<span v-if="sc.error"> · {{ sc.error }}</span></div>
          </div>
        </div>
      </el-card>

      <el-card shadow="never" body-style="padding:14px 18px" style="margin-top:16px">
        <div class="sec-title">
          空气质量（米家空气净化器）
          <span style="color:#909399;font-size:12px;font-weight:400">更新 {{ sensorsTime || '-' }}</span>
        </div>
        <div v-if="!air.length" style="color:#909399;font-size:12px">暂无数据</div>
        <div v-else class="io-grid">
          <div v-for="(a, ai) in air" :key="'a' + ai" class="io-cell" style="flex-direction:column;align-items:flex-start;gap:6px">
            <div style="display:flex;align-items:center;justify-content:space-between;width:100%">
              <span class="io-cell-name">{{ a.name }}</span>
              <el-tag :type="a.online ? 'success' : 'info'" size="small">{{ a.online ? '在线' : '离线' }}</el-tag>
            </div>
            <div style="display:flex;align-items:baseline;gap:18px;flex-wrap:wrap">
              <div><span style="font-size:12px;color:#909399">PM2.5 </span><span style="font-size:26px;font-weight:700" :style="{ color: pmColor(a.pm25) }">{{ a.pm25 != null ? a.pm25 : '-' }}</span><span style="font-size:12px;color:#909399"> µg/m³</span></div>
              <div style="color:#909399;font-size:12px">温度 {{ a.temperature != null ? a.temperature : '-' }}°C · 湿度 {{ a.humidity != null ? a.humidity : '-' }}%</div>
              <div style="color:#909399;font-size:12px">滤芯 {{ a.filter_life != null ? a.filter_life + '%' : '-' }}</div>
            </div>
            <div style="color:#b3b6bf;font-size:12px">{{ a.room || '' }} · {{ a.power ? '运行中' : '已关机' }}<span v-if="a.mode_name"> · {{ a.mode_name }}</span><span v-if="a.filter_used"> · 滤芯已用 {{ a.filter_used }}h</span><span v-if="a.error"> · {{ a.error }}</span></div>
          </div>
        </div>
      </el-card>
    </template>
  </div>
</template>

<script setup>
import { ref, computed, onMounted, onUnmounted } from 'vue'
import { apiV4 } from '@/api'
import { useMobile } from '@/composables/useMobile'

const { isMobile } = useMobile()
const online = ref(false)
const errText = ref('')
const device = ref('')
const inputs = ref([])
const outputs = ref([])
const modes = ref(null)
const sensors = ref([])
const air = ref([])
const sensorsTime = ref('')
const probedAt = ref('')
const loading = ref(false)
const busy = ref(0)
const auto = ref(true)
const autoSec = 10
let timer = null

// PM2.5 配色：≤35 优(绿) / ≤75 良(橙) / >75 差(红)
const pmColor = (v) => {
  const n = Number(v)
  if (v == null || Number.isNaN(n)) return '#909399'
  if (n <= 35) return '#10b981'
  if (n <= 75) return '#f59e0b'
  return '#e5484d'
}

const errMsgOf = (e) => {
  const d = e?.response?.data
  return (d && (d.message || d.error)) || e?.message || '请求失败'
}

const load = async () => {
  if (loading.value) return
  loading.value = true
  try {
    const r = await apiV4.get('/admin_iot')
    const d = r.data?.data || {}
    online.value = !!d.online
    errText.value = d.error || ''
    device.value = d.device || ''
    inputs.value = Array.isArray(d.inputs) ? d.inputs : []
    outputs.value = Array.isArray(d.outputs) ? d.outputs : []
    modes.value = Array.isArray(d.modes) ? d.modes : null
    sensors.value = Array.isArray(d.sensors) ? d.sensors : []
    air.value = Array.isArray(d.air) ? d.air : []
    sensorsTime.value = d.sensors_time || ''
    probedAt.value = new Date().toTimeString().slice(0, 8)
  } catch (e) {
    online.value = false
    errText.value = errMsgOf(e)
  }
  loading.value = false
}

const onToggle = async (ch, on) => {
  busy.value = ch
  try {
    await apiV4.post('/admin_iot', { action: 'output', ch, on: !!on })
  } catch (e) {
    ElMessage.error(errMsgOf(e))
  }
  busy.value = 0
  await load()
}

const onAll = async (on) => {
  busy.value = 9
  try {
    await apiV4.post('/admin_iot', { action: 'all', on: !!on })
    ElMessage.success(on ? '已下发全开' : '已下发全关')
  } catch (e) {
    ElMessage.error(errMsgOf(e))
  }
  busy.value = 0
  await load()
}

const onMode = async (ch, mode) => {
  busy.value = ch
  try {
    await apiV4.post('/admin_iot', { action: 'mode', ch, mode })
    ElMessage.success('输出' + ch + ' 已设为' + (mode === 1 ? '联动' : '普通'))
  } catch (e) {
    ElMessage.error(errMsgOf(e))
  }
  busy.value = 0
  await load()
}

onMounted(() => {
  load()
  timer = setInterval(() => { if (auto.value) load() }, autoSec * 1000)
})
onUnmounted(() => { if (timer) clearInterval(timer) })
</script>

<style scoped>
.header-row { display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 8px; }
.header-controls { display: flex; align-items: center; }
.sec-title { font-size: 14px; font-weight: 600; color: #303133; margin-bottom: 10px; display: flex; align-items: center; justify-content: space-between; }
.sec-actions { display: flex; gap: 6px; }
.io-grid { display: grid; grid-template-columns: repeat(2, 1fr); gap: 10px; }
.io-cell { display: flex; align-items: center; justify-content: space-between; gap: 8px; background: #f7f8fa; border-radius: 8px; padding: 10px 12px; }
.io-cell-name { font-size: 13px; color: #606266; }
</style>
