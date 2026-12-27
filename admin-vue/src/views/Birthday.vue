<template>
  <div class="bd-page">
    <div class="bd-head">
      <div>
        <h2 class="bd-title">生日祝福</h2>
        <p class="bd-sub">用户生日当天打开 App，首页会弹出祝福卡片。祝福语支持 {name} 占位符。</p>
      </div>
      <div class="bd-head-actions">
        <el-switch v-model="form.enabled" :active-value="1" :inactive-value="0" active-text="启用" />
        <el-button type="primary" :loading="saving" @click="handleSave">保存</el-button>
      </div>
    </div>

    <div class="bd-grid">
      <!-- 预览 -->
      <div class="bd-card">
        <div class="bd-card-title">效果预览</div>
        <div class="bd-phone" :style="{ background: `linear-gradient(160deg, ${form.bg_from}, ${form.bg_to})` }">
          <div class="bd-emoji">{{ form.emoji || '🎂' }}</div>
          <div class="bd-card-main">{{ renderText(form.title) }}</div>
          <div class="bd-card-msg">{{ renderText(form.message) }}</div>
          <div class="bd-card-sub" v-if="form.sub_message">{{ renderText(form.sub_message) }}</div>
          <div class="bd-card-btn">{{ form.button_text || '谢谢' }}</div>
        </div>
        <div class="bd-preview-tip">预览中的 {name} 用「小明」示例</div>
      </div>

      <!-- 表单 -->
      <div class="bd-card">
        <div class="bd-card-title">文案设置</div>
        <div class="bd-field">
          <label>卡片标题</label>
          <el-input v-model="form.title" maxlength="40" placeholder="生日快乐" />
        </div>
        <div class="bd-field">
          <label>祝福语</label>
          <el-input v-model="form.message" type="textarea" :rows="3" maxlength="200" show-word-limit
                    placeholder="今天是你的生日，愿你..." />
        </div>
        <div class="bd-field">
          <label>副文案</label>
          <el-input v-model="form.sub_message" maxlength="60" placeholder="祝你天天开心" />
        </div>
        <div class="bd-field bd-field-row">
          <div style="flex:1">
            <label>按钮文字</label>
            <el-input v-model="form.button_text" maxlength="20" />
          </div>
          <div style="width:110px">
            <label>图标</label>
            <el-input v-model="form.emoji" maxlength="4" />
          </div>
        </div>
        <div class="bd-field bd-field-row">
          <div style="flex:1">
            <label>渐变起始色</label>
            <el-color-picker v-model="form.bg_from" />
          </div>
          <div style="flex:1">
            <label>渐变结束色</label>
            <el-color-picker v-model="form.bg_to" />
          </div>
        </div>
      </div>
    </div>

    <!-- 数据 -->
    <div class="bd-card">
      <div class="bd-card-title">生日数据</div>
      <div class="bd-stats">
        <div class="bd-stat">
          <div class="bd-stat-num">{{ stats.total || 0 }}</div>
          <div class="bd-stat-label">已填写生日</div>
        </div>
        <div class="bd-stat">
          <div class="bd-stat-num">{{ stats.today || 0 }}</div>
          <div class="bd-stat-label">今日寿星</div>
        </div>
      </div>
      <div class="bd-list" v-if="stats.upcoming && stats.upcoming.length">
        <div class="bd-list-row" v-for="u in stats.upcoming" :key="u.id">
          <span class="bd-list-name">{{ u.nickname || u.username }}</span>
          <span class="bd-list-date">{{ u.md }}</span>
          <span class="bd-list-days" :class="{ now: Number(u.days_left) === 0 }">
            {{ Number(u.days_left) === 0 ? '今天' : '还有 ' + u.days_left + ' 天' }}
          </span>
        </div>
      </div>
      <div class="bd-empty" v-else>还没有用户填写生日</div>
      <div class="bd-tip">用户可在「个人中心 → 个人信息 → 生日」中填写，填写后到期自动弹卡。</div>
    </div>
  </div>
</template>

<script setup>
import { ref, reactive, onMounted } from 'vue'
import { getBirthdayConfig, saveBirthdayConfig, getBirthdayStats } from '@/api'

const saving = ref(false)
const form = reactive({
  enabled: 1,
  title: '生日快乐',
  message: '今天是你的生日，DOO 全体祝你生日快乐！愿新的一岁，所愿皆所得。',
  sub_message: '祝你天天开心，事事顺利',
  emoji: '🎂',
  bg_from: '#2E6BF0',
  bg_to: '#8B5CF6',
  button_text: '谢谢，收下啦'
})
const stats = ref({ total: 0, today: 0, upcoming: [] })

const renderText = (t) => String(t || '').replace(/\{name\}/g, '小明')

const load = async () => {
  try {
    const res = await getBirthdayConfig()
    if (res.data.code === 200 && res.data.data) {
      const d = res.data.data
      Object.keys(form).forEach(k => { if (d[k] !== undefined && d[k] !== null) form[k] = k === 'enabled' ? Number(d.enabled) : d[k] })
    }
  } catch (e) { ElMessage.error('加载配置失败') }
}
const loadStats = async () => {
  try {
    const res = await getBirthdayStats()
    if (res.data.code === 200) stats.value = res.data.data || stats.value
  } catch (e) { /* 无权限时静默 */ }
}

const handleSave = async () => {
  saving.value = true
  try {
    const res = await saveBirthdayConfig({ ...form })
    ElMessage.success(res.data.message || '保存成功')
    loadStats()
  } catch (e) { ElMessage.error('保存失败') }
  saving.value = false
}

onMounted(() => { load(); loadStats() })
</script>

<style scoped>
.bd-page { padding: 4px 0 24px; }
.bd-head { display: flex; align-items: flex-start; justify-content: space-between; gap: 12px; flex-wrap: wrap; margin-bottom: 16px; }
.bd-title { margin: 0; font-size: 20px; color: #1a1a2e; }
.bd-sub { margin: 6px 0 0; font-size: 13px; color: #8a94a6; line-height: 1.6; }
.bd-head-actions { display: flex; align-items: center; gap: 14px; }
.bd-grid { display: grid; grid-template-columns: 320px 1fr; gap: 16px; }
@media (max-width: 760px) { .bd-grid { grid-template-columns: 1fr; } }
.bd-card { background: #fff; border-radius: 14px; padding: 18px; box-shadow: 0 2px 12px rgba(20, 30, 60, .06); margin-bottom: 16px; }
.bd-card-title { font-size: 15px; font-weight: 600; color: #1a1a2e; margin-bottom: 14px; }
.bd-phone { border-radius: 18px; padding: 28px 20px; color: #fff; text-align: center; box-shadow: 0 10px 24px rgba(46, 107, 240, .28); }
.bd-emoji { font-size: 40px; line-height: 1; margin-bottom: 14px; }
.bd-card-main { font-size: 18px; font-weight: 700; margin-bottom: 10px; }
.bd-card-msg { font-size: 13px; line-height: 1.7; color: rgba(255, 255, 255, .92); }
.bd-card-sub { font-size: 12px; margin-top: 8px; color: rgba(255, 255, 255, .75); }
.bd-card-btn { margin-top: 18px; display: inline-block; padding: 9px 26px; border-radius: 999px; background: #fff; color: #2e6bf0; font-size: 13px; font-weight: 600; }
.bd-preview-tip { margin-top: 10px; font-size: 12px; color: #a6adbb; text-align: center; }
.bd-field { margin-bottom: 12px; }
.bd-field label { display: block; font-size: 12px; color: #7b8494; margin-bottom: 6px; }
.bd-field-row { display: flex; gap: 12px; align-items: flex-end; }
.bd-stats { display: flex; gap: 12px; margin-bottom: 14px; }
.bd-stat { flex: 1; background: #f6f8ff; border: 1px solid #e6ecff; border-radius: 12px; padding: 12px 16px; }
.bd-stat-num { font-size: 24px; font-weight: 700; color: #2e6bf0; }
.bd-stat-label { font-size: 12px; color: #8a94a6; margin-top: 2px; }
.bd-list { border-top: 1px solid #f2f4f8; }
.bd-list-row { display: flex; align-items: center; padding: 10px 2px; border-bottom: 1px solid #f5f7fa; font-size: 13px; }
.bd-list-name { flex: 1; color: #333b4a; }
.bd-list-date { width: 70px; color: #8a94a6; }
.bd-list-days { width: 90px; text-align: right; color: #8a94a6; }
.bd-list-days.now { color: #e6592f; font-weight: 600; }
.bd-empty { font-size: 13px; color: #a6adbb; padding: 10px 0; }
.bd-tip { margin-top: 10px; font-size: 12px; color: #a6adbb; }
</style>
