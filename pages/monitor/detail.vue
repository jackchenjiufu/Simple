<template>
  <view class="page">
    <!-- 顶部剧照：全宽铺满，底部渐隐进白底 -->
    <view class="hero">
      <image v-if="backdrop" class="hero-img" :src="backdrop" mode="aspectFill" />
      <view v-else class="hero-img hero-empty"></view>
      <view class="hero-top"></view>
      <view class="hero-fade"></view>

      <view class="hd" :style="{ paddingTop: statusBar + 'px' }">
        <view class="back" hover-class="back-hv" :hover-stay-time="60" @tap="goBack">
          <image class="back-i" src="/static/img/icons/back.png" mode="aspectFit" />
        </view>
        <view class="hd-ph"></view>
      </view>
    </view>

    <view v-if="loading" class="state">
      <text class="state-t">正在读取影片信息…</text>
    </view>

    <view v-else-if="err" class="state">
      <text class="state-t">打不开这个页面</text>
      <text class="state-s">{{ err }}</text>
      <view class="btn-retry" hover-class="btn-hv" :hover-stay-time="60" @tap="load">
        <text class="btn-retry-t">重试</text>
      </view>
    </view>

    <view v-else class="body">
      <text class="title">{{ item.Name }}</text>
      <text v-if="tagline" class="tagline">{{ tagline }}</text>

      <!-- 评分 + 年份/时长 -->
      <view class="scoreline">
        <block v-if="score">
          <text class="sc-num">{{ score }}</text>
          <text class="sc-unit">分</text>
          <view class="sc-sep"></view>
        </block>
        <text v-if="metaLine" class="sc-meta">{{ metaLine }}</text>
      </view>

      <!-- 类型 / 分级 -->
      <view v-if="genres.length || item.OfficialRating" class="chips">
        <text v-for="g in genres" :key="g" class="chip">{{ g }}</text>
        <text v-if="item.OfficialRating" class="chip chip-rate">{{ item.OfficialRating }}</text>
      </view>

      <!-- 播放 -->
      <view class="playwrap">
        <view class="play" hover-class="play-hv" :hover-stay-time="60" @tap="playMain">
          <text class="play-i">▶</text>
          <text class="play-t">{{ playLabel }}</text>
          <text v-if="playSub" class="play-s">{{ playSub }}</text>
        </view>
        <view
          v-if="resumeSec > 60 && !played && !isSeries"
          class="restart"
          hover-class="btn-hv"
          :hover-stay-time="60"
          @tap="playFromStart"
        >
          <text class="restart-t">从头播放</text>
        </view>
      </view>

      <!-- 选集：季 + 两列卡片 -->
      <view v-if="isSeries" class="sec">
        <view class="sec-hd">
          <text class="sec-h">选集</text>
          <text v-if="episodes.length" class="sec-sub">共 {{ episodes.length }} 集</text>
        </view>

        <scroll-view v-if="seasons.length > 1" scroll-x class="seasons" :show-scrollbar="false">
          <view
            v-for="s in seasons"
            :key="s.Id"
            class="season"
            :class="{ on: s.Id === curSeason }"
            hover-class="btn-hv"
            :hover-stay-time="60"
            @tap="pickSeason(s.Id)"
          >
            <text class="season-t">{{ s.Name || '第 ' + s.IndexNumber + ' 季' }}</text>
          </view>
        </scroll-view>

        <text v-if="epLoading" class="ep-tip">正在读取分集…</text>
        <text v-else-if="epErr" class="ep-err">{{ epErr }}</text>
        <view v-else class="eps">
          <view
            v-for="(ep, i) in episodes"
            :key="ep.Id"
            class="ep"
            hover-class="ep-hv"
            :hover-stay-time="60"
            @tap="playEpisode(ep)"
          >
            <view class="ep-pic">
              <image v-if="epImg(ep)" class="ep-pic-i" :src="epImg(ep)" mode="aspectFill" />
              <view v-else class="ep-pic-i ep-pic-ph"></view>
              <view class="ep-n">
                <text class="ep-n-t">第 {{ epNum(ep, i) }} 集</text>
              </view>
              <view v-if="epPct(ep) > 0" class="ep-bar">
                <view class="ep-bar-i" :style="{ width: epPct(ep) + '%' }"></view>
              </view>
            </view>
            <text v-if="epName(ep)" class="ep-name">{{ epName(ep) }}</text>
            <text class="ep-sub">{{ epSub(ep) }}</text>
          </view>
        </view>
      </view>

      <!-- 简介 -->
      <view v-if="item.Overview" class="sec">
        <view class="sec-hd">
          <text class="sec-h">简介</text>
        </view>
        <text class="overview" :class="{ clamp: !ovOpen }">{{ item.Overview }}</text>
        <text v-if="overviewLong" class="more" @tap="ovOpen = !ovOpen">{{ ovOpen ? '收起' : '展开全部' }}</text>
      </view>

      <!-- 演职员 -->
      <view v-if="people.length" class="sec">
        <view class="sec-hd">
          <text class="sec-h">演职员</text>
        </view>
        <scroll-view scroll-x class="people" :show-scrollbar="false">
          <view v-for="p in people" :key="p.Id + p.Name" class="person">
            <image v-if="personImg(p)" class="person-i" :src="personImg(p)" mode="aspectFill" />
            <view v-else class="person-i person-ph">
              <text class="person-ph-t">{{ (p.Name || '?').slice(0, 1) }}</text>
            </view>
            <text class="person-n">{{ p.Name }}</text>
            <text v-if="p.Role" class="person-r">{{ p.Role }}</text>
          </view>
        </scroll-view>
      </view>

      <view class="foot"></view>
    </view>
  </view>
</template>

<script setup>
import { ref, computed } from 'vue';
import { onLoad, onShow } from '@dcloudio/uni-app';
import { guardMonitor } from '../../utils/perm.js';

const statusBar = (() => {
  try {
    return uni.getSystemInfoSync().statusBarHeight || 0;
  } catch (e) {
    return 0;
  }
})();

const item = ref(null);
const loading = ref(true);
const err = ref('');
const ovOpen = ref(false);

const seasons = ref([]);
const curSeason = ref('');
const episodes = ref([]);
const epLoading = ref(false);
const epErr = ref('');

let itemId = '';
let fromPlayer = false; // 从播放器返回时只刷新进度，不整页重来

/* ---------------- Jellyfin ---------------- */

function deviceId() {
  let d = uni.getStorageSync('jf_device_id');
  if (!d) {
    d = 'simple-' + Math.random().toString(36).slice(2, 10);
    uni.setStorageSync('jf_device_id', d);
  }
  return d;
}

function base() {
  return (uni.getStorageSync('jf_base') || '').replace(/\/+$/, '');
}

function token() {
  return uni.getStorageSync('jf_token') || '';
}

function uid() {
  return uni.getStorageSync('jf_uid') || '';
}

function jfReq(path, method, body) {
  const b = base();
  const t = token();
  return new Promise((resolve, reject) => {
    uni.request({
      url: path.indexOf('http') === 0 ? path : `${b}${path}`,
      method: method || 'GET',
      data: body || undefined,
      timeout: 15000,
      header: {
        'Content-Type': 'application/json',
        Authorization:
          `MediaBrowser Client="Simple", Device="App", DeviceId="${deviceId()}", ` +
          `Version="2.8.1", Token="${t}"`,
      },
      success: (res) => {
        if (res.statusCode >= 200 && res.statusCode < 300) resolve(res.data);
        else reject(new Error(`HTTP ${res.statusCode}`));
      },
      fail: (e) => reject(new Error((e && e.errMsg) || '网络异常')),
    });
  });
}

/* ---------------- 图片 ---------------- */

const backdrop = computed(() => {
  const it = item.value;
  const tags = (it && it.BackdropImageTags) || [];
  if (!tags.length) return '';
  return `${base()}/Items/${it.Id}/Images/Backdrop/0?maxWidth=1400&tag=${tags[0]}&ApiKey=${token()}`;
});

function personImg(p) {
  if (!p || !p.PrimaryImageTag) return '';
  return `${base()}/Items/${p.Id}/Images/Primary?maxWidth=200&tag=${p.PrimaryImageTag}&ApiKey=${token()}`;
}

function epImg(ep) {
  const tag = ep && ep.ImageTags && ep.ImageTags.Primary;
  if (!tag) return '';
  return `${base()}/Items/${ep.Id}/Images/Primary?fillHeight=200&tag=${tag}&ApiKey=${token()}`;
}

/* ---------------- 展示字段 ---------------- */

const isSeries = computed(() => !!item.value && item.value.Type === 'Series');

const tagline = computed(() => {
  const t = (item.value && item.value.Taglines) || [];
  return t[0] || '';
});

const genres = computed(() => {
  const g = (item.value && item.value.Genres) || [];
  return g.slice(0, 3);
});

const runtimeMin = computed(() => {
  const t = (item.value && item.value.RunTimeTicks) || 0;
  return t ? Math.round(t / 600000000) : 0;
});

const score = computed(() => {
  const c = item.value && item.value.CommunityRating;
  return c ? Number(c).toFixed(1) : '';
});

const overviewLong = computed(() => {
  const o = (item.value && item.value.Overview) || '';
  return o.length > 110;
});

const people = computed(() => {
  const arr = (item.value && item.value.People) || [];
  const cast = arr.filter((p) => p.Type === 'Actor').slice(0, 16);
  const dir = arr.filter((p) => p.Type === 'Director').slice(0, 2);
  return [...dir, ...cast];
});

const resumeSec = computed(() => {
  const u = (item.value && item.value.UserData) || {};
  return u.PlaybackPositionTicks ? Math.round(u.PlaybackPositionTicks / 10000000) : 0;
});

const played = computed(() => {
  const u = (item.value && item.value.UserData) || {};
  return !!u.Played;
});

// 剧集：主按钮要播的那一集（接着上次看的，没有就第一集）
const nextEp = computed(() => {
  if (!isSeries.value) return null;
  const list = episodes.value || [];
  return (
    list.find((e) => {
      const u = e.UserData || {};
      return !u.Played && u.PlaybackPositionTicks;
    }) ||
    list.find((e) => !(e.UserData || {}).Played) ||
    list[0] ||
    null
  );
});

function clock(sec) {
  const n = Math.max(0, Math.round(sec || 0));
  const m = Math.floor(n / 60);
  const s2 = n % 60;
  return `${m}:${String(s2).padStart(2, '0')}`;
}

const playLabel = computed(() => {
  if (isSeries.value) {
    const ep = nextEp.value;
    const u = (ep && ep.UserData) || {};
    if (u.PlaybackPositionTicks && !u.Played) return '继续观看';
    return '播放';
  }
  if (played.value) return '重新播放';
  if (resumeSec.value > 60) return '继续观看';
  return '播放';
});

const playSub = computed(() => {
  if (isSeries.value) {
    const ep = nextEp.value;
    if (!ep) return '';
    const u = ep.UserData || {};
    const sec = Math.round((u.PlaybackPositionTicks || 0) / 10000000);
    const base = `第 ${ep.IndexNumber || 1} 集`;
    return sec > 5 ? `${base} · ${clock(sec)}` : base;
  }
  if (resumeSec.value > 60 && !played.value) return `看到 ${clock(resumeSec.value)}`;
  return '';
});

const metaLine = computed(() => {
  const it = item.value || {};
  const parts = [];
  if (it.ProductionYear) parts.push(String(it.ProductionYear));
  if (runtimeMin.value) parts.push(`${runtimeMin.value} 分钟`);
  return parts.join(' · ');
});

/* ---------------- 加载 ---------------- */

const FIELDS =
  'Overview,Genres,People,ProductionYear,OfficialRating,CommunityRating,' +
  'RunTimeTicks,ImageTags,BackdropImageTags,UserData,ChildCount,Taglines';

async function load() {
  itemId = itemId || '';
  if (!base() || !token() || !uid()) {
    err.value = '还没有连接视频站，回到视频页点右上角 ＋ 添加';
    loading.value = false;
    return;
  }
  if (!itemId) {
    err.value = '缺少影片 ID';
    loading.value = false;
    return;
  }
  loading.value = true;
  err.value = '';
  try {
    const r = await jfReq(`/Users/${uid()}/Items/${itemId}?Fields=${FIELDS}`);
    item.value = r || null;
    if (!r) throw new Error('影片不存在');
    if (r.Type === 'Series') await loadSeasons();
  } catch (e) {
    err.value = (e && e.message) || '网络异常';
  } finally {
    loading.value = false;
  }
}

async function loadSeasons() {
  try {
    const r = await jfReq(`/Shows/${itemId}/Seasons?UserId=${uid()}&Fields=ItemCounts`);
    seasons.value = (r && r.Items) || [];
    if (seasons.value.length) {
      // 默认停在「有未看完」的那一季，否则第一季
      curSeason.value = seasons.value[0].Id;
      await loadEpisodes(curSeason.value);
    }
  } catch (e) {
    epErr.value = (e && e.message) || '读取季失败';
  }
}

async function loadEpisodes(seasonId) {
  epLoading.value = true;
  epErr.value = '';
  episodes.value = [];
  try {
    const q =
      `UserId=${uid()}&SeasonId=${seasonId}` +
      '&Fields=Overview,RunTimeTicks,UserData,ImageTags' +
      '&SortBy=IndexNumber&SortOrder=Ascending';
    const r = await jfReq(`/Shows/${itemId}/Episodes?${q}`);
    episodes.value = (r && r.Items) || [];
    if (!episodes.value.length) epErr.value = '这一季没有可播放的分集';
  } catch (e) {
    epErr.value = (e && e.message) || '读取分集失败';
  } finally {
    epLoading.value = false;
  }
}

function pickSeason(id) {
  if (id === curSeason.value) return;
  curSeason.value = id;
  loadEpisodes(id);
}

/* ---------------- 分集信息 ---------------- */

function epNum(ep, i) {
  const n = ep && ep.IndexNumber;
  return n || i + 1;
}

// 卡片标题：把「第 1 集：」这种前缀剥掉（角标已经写了第几集）
function epName(ep) {
  let n = ((ep && ep.Name) || '').trim();
  if (!n) return '';
  n = n.replace(/^第\s*\d+\s*集\s*[：:·\-—]?\s*/, '');
  return n;
}

function epNo(ep) {
  const s = ep && ep.ParentIndexNumber;
  const n = ep && ep.IndexNumber;
  if (s && n) return `S${String(s).padStart(2, '0')}E${String(n).padStart(2, '0')}`;
  if (n) return `第 ${n} 集`;
  return '·';
}

function epSub(ep) {
  const parts = [];
  const u = (ep && ep.UserData) || {};
  const posMin = u.PlaybackPositionTicks ? Math.round(u.PlaybackPositionTicks / 600000000) : 0;
  if (u.Played) parts.push('已看完');
  else if (posMin) parts.push(`看到 ${posMin} 分`);
  const min = ep && ep.RunTimeTicks ? Math.round(ep.RunTimeTicks / 600000000) : 0;
  if (min) parts.push(`${min} 分钟`);
  return parts.join(' · ');
}

function epPct(ep) {
  const total = (ep && ep.RunTimeTicks) || 0;
  const u = (ep && ep.UserData) || {};
  if (!total || !u.PlaybackPositionTicks || u.Played) return 0;
  return Math.min(100, Math.round((u.PlaybackPositionTicks / total) * 100));
}

/* ---------------- 播放 ---------------- */

function goPlayer(id, label, startSec) {
  let u = `/pages/monitor/player?id=${id}&name=${encodeURIComponent(label)}`;
  if (startSec && startSec > 5) u += `&t=${Math.floor(startSec)}`;
  uni.navigateTo({ url: u });
}

function playMain() {
  if (!item.value) return;
  if (isSeries.value) {
    if (nextEp.value) playEpisode(nextEp.value);
    return;
  }
  goPlayer(itemId, item.value.Name || '播放', resumeSec.value);
}

function playFromStart() {
  if (!item.value) return;
  goPlayer(itemId, item.value.Name || '播放', 0);
}

function playEpisode(ep) {
  if (!ep || !ep.Id) return;
  const u = ep.UserData || {};
  const start = u.Played ? 0 : Math.round((u.PlaybackPositionTicks || 0) / 10000000);
  goPlayer(ep.Id, `${item.value.Name} ${epNo(ep)}`, start);
}

function goBack() {
  uni.navigateBack({
    fail: () => uni.switchTab({ url: '/pages/monitor/index', fail: () => {} }),
  });
}

/* ---------------- 生命周期 ---------------- */

onLoad((q) => {
  if (!guardMonitor()) return;
  itemId = (q && q.id) || '';
  load();
});

onShow(() => {
  // 从播放器回到详情页：静默刷新观看进度
  if (!fromPlayer) {
    fromPlayer = true;
    return;
  }
  if (!item.value) return;
  jfReq(`/Users/${uid()}/Items/${itemId}?Fields=UserData`)
    .then((r) => {
      if (r && item.value) item.value = { ...item.value, UserData: r.UserData || {} };
      if (isSeries.value && curSeason.value) loadEpisodes(curSeason.value);
    })
    .catch(() => {});
});
</script>

<style scoped>
.page {
  min-height: 100vh;
  background: #ffffff;
  padding-bottom: 40rpx;
}

/* ---------- 顶部剧照 ---------- */

.hero {
  position: relative;
  width: 100%;
  height: 430rpx;
  overflow: hidden;
  background: #0b1020;
}
.hero-img {
  width: 100%;
  height: 100%;
}
.hero-empty {
  background: linear-gradient(135deg, #1b44a6 0%, #0b1020 100%);
}
/* 顶部压一层渐隐，保证状态栏上的图标/返回键在亮剧照上也能看清 */
.hero-top {
  position: absolute;
  left: 0;
  right: 0;
  top: 0;
  height: 240rpx;
  background: linear-gradient(to bottom, rgba(0, 0, 0, 0.42) 0%, rgba(0, 0, 0, 0) 100%);
}
/* 底部渐隐：一直过渡到白底，标题才不会被剧照压住 */
.hero-fade {
  position: absolute;
  left: 0;
  right: 0;
  bottom: 0;
  height: 200rpx;
  background: linear-gradient(to bottom, rgba(255, 255, 255, 0) 0%, rgba(255, 255, 255, 0.7) 45%, #ffffff 78%, #ffffff 100%);
}

.hd {
  position: absolute;
  left: 0;
  right: 0;
  top: 0;
  display: flex;
  flex-direction: row;
  align-items: center;
  padding: 0 24rpx;
}
.hd-ph {
  flex: 1;
}
.back {
  width: 66rpx;
  height: 66rpx;
  border-radius: 33rpx;
  background: rgba(0, 0, 0, 0.32);
  display: flex;
  align-items: center;
  justify-content: center;
  margin-top: 12rpx;
}
.back-hv {
  background: rgba(0, 0, 0, 0.5);
}
.back-i {
  width: 36rpx;
  height: 36rpx;
  filter: invert(1);
}

/* ---------- 状态 ---------- */

.state {
  padding: 120rpx 48rpx;
  display: flex;
  flex-direction: column;
  align-items: center;
}
.state-t {
  font-size: 32rpx;
  color: #0f172a;
  font-weight: 600;
}
.state-s {
  margin-top: 16rpx;
  font-size: 26rpx;
  color: #64748b;
  text-align: center;
  line-height: 1.6;
}
.btn-retry {
  margin-top: 32rpx;
  padding: 18rpx 56rpx;
  border-radius: 999rpx;
  background: #1b44a6;
}
.btn-retry-t {
  color: #fff;
  font-size: 28rpx;
}
.btn-hv {
  opacity: 0.82;
}

/* ---------- 标题 / 评分 ---------- */

.body {
  margin-top: -50rpx;
  position: relative;
  padding: 0 32rpx;
}

.title {
  display: block;
  font-size: 40rpx;
  font-weight: 700;
  color: #0f172a;
  line-height: 1.32;
  letter-spacing: 0.4rpx;
}
.tagline {
  display: block;
  margin-top: 10rpx;
  font-size: 24rpx;
  color: #8a94a6;
  line-height: 1.5;
}

.scoreline {
  display: flex;
  flex-direction: row;
  align-items: baseline;
  margin-top: 20rpx;
}
.sc-num {
  font-size: 48rpx;
  font-weight: 700;
  color: #111827;
  line-height: 1;
  letter-spacing: -0.6rpx;
}
.sc-unit {
  font-size: 23rpx;
  font-weight: 600;
  color: #111827;
  margin-left: 4rpx;
}
.sc-sep {
  align-self: center;
  width: 2rpx;
  height: 26rpx;
  background: #e2e8f0;
  margin: 0 19rpx;
}
.sc-meta {
  font-size: 23rpx;
  color: #94a3b8;
}

.chips {
  display: flex;
  flex-direction: row;
  flex-wrap: wrap;
  margin-top: 20rpx;
}
.chip {
  font-size: 22rpx;
  color: #64748b;
  background: #f1f5f9;
  border-radius: 8rpx;
  padding: 7rpx 15rpx;
  margin: 0 12rpx 12rpx 0;
}
.chip-rate {
  background: #ffffff;
  border: 1rpx solid #dbe2ea;
  border-radius: 6rpx;
  font-size: 21rpx;
  padding: 5rpx 12rpx;
}

/* ---------- 播放按钮 ---------- */

.playwrap {
  margin-top: 27rpx;
}
.play {
  height: 88rpx;
  border-radius: 20rpx;
  background: #1b44a6;
  display: flex;
  flex-direction: row;
  align-items: center;
  justify-content: center;
  box-shadow: 0 12rpx 27rpx rgba(27, 68, 166, 0.22);
}
.play-hv {
  background: #17398f;
}
.play-i {
  font-size: 28rpx;
  color: #ffffff;
  margin-right: 12rpx;
}
.play-t {
  font-size: 29rpx;
  font-weight: 600;
  color: #ffffff;
  letter-spacing: 0.4rpx;
}
.play-s {
  font-size: 24rpx;
  color: rgba(255, 255, 255, 0.72);
  margin-left: 14rpx;
}
.restart {
  margin-top: 21rpx;
  display: flex;
  flex-direction: row;
  justify-content: center;
}
.restart-t {
  font-size: 24rpx;
  color: #1b44a6;
}

/* ---------- 区块 ---------- */

.sec {
  margin-top: 46rpx;
  border-top: 1rpx solid #f1f5f9;
  padding-top: 31rpx;
}
.sec-hd {
  display: flex;
  flex-direction: row;
  align-items: baseline;
}
.sec-h {
  font-size: 29rpx;
  font-weight: 700;
  color: #0f172a;
  letter-spacing: 0.4rpx;
}
.sec-sub {
  margin-left: auto;
  font-size: 23rpx;
  color: #94a3b8;
}
.overview {
  display: block;
  margin-top: 20rpx;
  font-size: 25rpx;
  color: #475569;
  line-height: 1.72;
}
.clamp {
  overflow: hidden;
  text-overflow: ellipsis;
  display: -webkit-box;
  -webkit-line-clamp: 4;
  -webkit-box-orient: vertical;
}
.more {
  display: block;
  margin-top: 15rpx;
  font-size: 24rpx;
  color: #1b44a6;
}

/* ---------- 季 ---------- */

.seasons {
  white-space: nowrap;
  margin-top: 23rpx;
}
.season {
  display: inline-flex;
  align-items: center;
  padding: 12rpx 25rpx;
  border-radius: 999rpx;
  background: #f1f5f9;
  margin-right: 15rpx;
}
.season.on {
  background: #e8effc;
}
.season-t {
  font-size: 24rpx;
  color: #64748b;
}
.season.on .season-t {
  color: #1b44a6;
  font-weight: 600;
}

/* ---------- 分集卡片（两列） ---------- */

.ep-tip,
.ep-err {
  display: block;
  margin-top: 22rpx;
  font-size: 25rpx;
  color: #64748b;
}
.ep-err {
  color: #dc2626;
}
.eps {
  display: flex;
  flex-direction: row;
  flex-wrap: wrap;
  justify-content: space-between;
  margin-top: 23rpx;
}
.ep {
  width: 333rpx;
  margin-bottom: 26rpx;
}
.ep-hv {
  opacity: 0.78;
}
.ep-pic {
  position: relative;
  width: 333rpx;
  height: 188rpx;
  border-radius: 15rpx;
  overflow: hidden;
  background: #334155;
}
.ep-pic-i {
  width: 333rpx;
  height: 188rpx;
  display: block;
}
.ep-pic-ph {
  background: linear-gradient(150deg, #cbd5e1, #94a3b8);
}
.ep-n {
  position: absolute;
  left: 0;
  right: 0;
  bottom: 0;
  height: 42rpx;
  background: linear-gradient(180deg, rgba(0, 0, 0, 0) 0%, rgba(0, 0, 0, 0.62) 100%);
  display: flex;
  flex-direction: row;
  align-items: center;
  padding-left: 12rpx;
}
.ep-n-t {
  font-size: 20rpx;
  color: #ffffff;
  letter-spacing: 0.8rpx;
}
.ep-bar {
  position: absolute;
  left: 0;
  right: 0;
  bottom: 0;
  height: 5rpx;
  background: rgba(255, 255, 255, 0.28);
}
.ep-bar-i {
  height: 5rpx;
  background: #3b82f6;
}
.ep-name {
  display: block;
  margin-top: 12rpx;
  font-size: 24rpx;
  color: #0f172a;
  line-height: 1.4;
  overflow: hidden;
  text-overflow: ellipsis;
  display: -webkit-box;
  -webkit-line-clamp: 2;
  -webkit-box-orient: vertical;
}
.ep-sub {
  display: block;
  margin-top: 6rpx;
  font-size: 21rpx;
  color: #94a3b8;
}

/* ---------- 演职员 ---------- */

.people {
  white-space: nowrap;
  margin-top: 27rpx;
}
.person {
  display: inline-flex;
  flex-direction: column;
  align-items: center;
  width: 112rpx;
  margin-right: 20rpx;
  vertical-align: top;
}
.person-i {
  width: 100rpx;
  height: 100rpx;
  border-radius: 50rpx;
  background: #e2e8f0;
}
.person-ph {
  display: flex;
  align-items: center;
  justify-content: center;
  background: linear-gradient(135deg, #93a7c9, #64748b);
}
.person-ph-t {
  color: #fff;
  font-size: 40rpx;
  font-weight: 600;
}
.person-n {
  display: block;
  margin-top: 12rpx;
  font-size: 22rpx;
  color: #0f172a;
  max-width: 112rpx;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  text-align: center;
}
.person-r {
  display: block;
  margin-top: 4rpx;
  font-size: 20rpx;
  color: #94a3b8;
  max-width: 112rpx;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  text-align: center;
}

.foot {
  height: 40rpx;
}
</style>
