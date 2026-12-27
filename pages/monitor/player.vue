<template>
  <view class="page">
    <!-- 顶部：状态栏下一条 48rpx 薄黑条（返回 + 剧名）+ 16:9 画面，固定不滚
         返回必须留在 video 外面的普通 view 里：App 端 video 是原生层，
         cover-view 和 plus.nativeObj.View 都压不上去（真机实测都点不到/看不到） -->
    <view class="top" :style="{ paddingTop: safeTop + 'px' }">
      <view class="tbar">
        <view class="tb-back" hover-class="tb-hv" :hover-stay-time="60" @tap="goBack">
          <image class="tb-back-i" src="/static/img/icons/back-white.png" mode="aspectFit" />
        </view>
        <text class="tb-name">{{ seriesName || name }}</text>
      </view>

      <view class="stage" data-sr="1" :style="{ height: stageH + 'px' }">
        <view v-if="loading" class="st-msg">
          <text class="st-msg-t">正在准备播放…</text>
          <text v-if="stage" class="st-msg-s">{{ stage }}</text>
        </view>

        <view v-else-if="err" class="st-msg">
          <text class="st-msg-t">播放失败</text>
          <text class="st-msg-s">{{ err }}</text>
          <view class="st-btns">
            <view class="st-btn" hover-class="st-btn-hv" :hover-stay-time="60" @tap="play">
              <text class="st-btn-t">重试</text>
            </view>
            <view v-if="fallbackUrl" class="st-btn" hover-class="st-btn-hv" :hover-stay-time="60" @tap="openExternal">
              <text class="st-btn-t">用浏览器打开</text>
            </view>
          </view>
        </view>

        <!-- 已切到原生横屏全屏：视频不再渲染，避免原生层盖住提示 -->
        <view v-else-if="nativeOn" class="st-full">
          <text class="st-full-t">正在全屏播放…</text>
          <text class="st-full-s">从全屏返回，这里接着竖屏看</text>
        </view>

        <video
          v-else
          id="pg-video"
          :key="url"
          class="stage-video"
          :src="url"
          :autoplay="true"
          codec="hardware"
          :controls="true"
          :show-fullscreen-btn="true"
          :show-play-btn="true"
          :show-center-play-btn="false"
          :enable-progress-gesture="true"
          :vslide-gesture="true"
          :vslide-gesture-in-fullscreen="true"
          :object-fit="'contain'"
          :style="{ height: stageH + 'px' }"
          @error="onVideoError"
          @timeupdate="onProgress"
          @play="onVideoPlay"
        ></video>
      </view>
    </view>

    <view class="body" :style="{ paddingTop: bodyTop + 'px' }">
      <text class="ep-t">{{ epTitle || name }}</text>

      <view v-if="seriesScore || subLine" class="sub">
        <block v-if="seriesScore">
          <text class="sub-n">{{ seriesScore }}</text>
          <text class="sub-u">分</text>
          <view class="sub-sep"></view>
        </block>
        <text v-if="subLine" class="sub-m">{{ subLine }}</text>
      </view>

      <view v-if="isSeries" class="tabs">
        <view class="tab" :class="{ on: tab === 'select' }" @tap="tab = 'select'">
          <text class="tab-t">选集</text>
          <view v-if="tab === 'select'" class="tab-bar"></view>
        </view>
        <view class="tab" :class="{ on: tab === 'intro' }" @tap="tab = 'intro'">
          <text class="tab-t">简介</text>
          <view v-if="tab === 'intro'" class="tab-bar"></view>
        </view>
      </view>

      <!-- 选集 -->
      <block v-if="isSeries && tab === 'select'">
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
        <view v-else class="eps">
          <view
            v-for="(ep, i) in episodes"
            :key="ep.Id"
            class="ep"
            hover-class="ep-hv"
            :hover-stay-time="60"
            @tap="playEp(ep)"
          >
            <view class="ep-pic" :class="{ now: ep.Id === itemId }">
              <image v-if="epImg(ep)" class="ep-pic-i" :src="epImg(ep)" mode="aspectFill" />
              <view v-else class="ep-pic-i ep-pic-ph"></view>
              <view class="ep-n">
                <text class="ep-n-t">第 {{ epNum(ep, i) }} 集</text>
              </view>
              <view v-if="epPct(ep) > 0" class="ep-bar">
                <view class="ep-bar-i" :style="{ width: epPct(ep) + '%' }"></view>
              </view>
            </view>
            <text class="ep-name" :class="{ now: ep.Id === itemId }">{{ epTitleOf(ep) }}</text>
            <text class="ep-sub">{{ epSubOf(ep) }}</text>
          </view>
        </view>
      </block>

      <!-- 简介 -->
      <block v-else>
        <text class="overview">{{ overview || '暂无简介' }}</text>
      </block>

      <view class="ext" hover-class="btn-hv" :hover-stay-time="60" @tap="pickExternal">
        <text class="ext-t">卡顿或没声音？用外部播放器打开 ›</text>
      </view>
      <text v-if="dbg" class="dbg">{{ dbg }}</text>
    </view>
  </view>
</template>

<script setup>
import { ref, computed } from 'vue';
import { onLoad, onShow, onUnload } from '@dcloudio/uni-app';
import { guardMonitor } from '../../utils/perm.js';

// 状态栏（刘海）高度：画面贴顶后，返回胶囊要落在状态栏下面一点，不能压住时间/电量
const safeTop = (() => {
  try {
    const s = uni.getSystemInfoSync();
    const si = s.safeAreaInsets || {};
    return Math.max(si.top || 0, s.statusBarHeight || 0);
  } catch (e) {
    return 0;
  }
})();

// 播放区高度（rpx）：默认 16:9 = 422rpx；拿到片源真实宽高后按实际比例收紧，
// 2.39:1 电影 → 314rpx（上下各少 92px 黑边），4:3 → 562rpx（去掉左右黑边）
const STAGE_MIN = 280;
const STAGE_MAX = 620;
const stageRpx = ref(422);
const stageH = computed(() => {
  try {
    return Math.round(uni.upx2px(stageRpx.value));
  } catch (e) {
    return Math.round(stageRpx.value / 2);
  }
});
function setStageRatio(ratio) {
  const r = Number(ratio);
  if (!r || !isFinite(r) || r <= 0.2 || r > 4) return;
  let h = Math.round(750 / r);
  if (h < STAGE_MIN) h = STAGE_MIN;
  if (h > STAGE_MAX) h = STAGE_MAX;
  if (Math.abs(h - stageRpx.value) > 4) stageRpx.value = h;
}

// 播放器下方内容的起点：状态栏 + 薄标题条(44rpx) + 播放区(随片源比例) + 间距(24rpx)
const bodyTop = computed(() => {
  try {
    return safeTop + Math.round(uni.upx2px(68)) + stageH.value;
  } catch (e) {
    return safeTop + 34 + stageH.value;
  }
});

const HEAD_RPX = 88;
const headH = (() => {
  try {
    return uni.upx2px(HEAD_RPX);
  } catch (e) {
    return HEAD_RPX / 2;
  }
})();

const name = ref('播放');
const url = ref('');
const modeText = ref('');
const loading = ref(true);
const err = ref('');
const dbg = ref('');
const stage = ref('');
const fallbackUrl = ref('');
const nativeOn = ref(false);
let itemId = '';

/* ---- 竖屏播放页：标题 / 评分 / 选集 / 简介 ---- */
const epTitle = ref('');
const seriesName = ref('');
const seriesScore = ref('');
const overview = ref('');
const seasons = ref([]);
const curSeason = ref('');
const episodes = ref([]);
const epLoading = ref(false);
const isSeries = ref(false);
const tab = ref('select');
let seriesId = '';
let nativeTried = false;

function jfBase() {
  return (uni.getStorageSync('jf_base') || '').replace(/\/+$/, '');
}
function jfToken() {
  return uni.getStorageSync('jf_token') || '';
}
function jfUid() {
  return uni.getStorageSync('jf_uid') || '';
}

function jfGet(path) {
  return req(`${jfBase()}${path}`, 'GET', null, jfToken());
}

function epImg(ep) {
  const tag = ep && ep.ImageTags && ep.ImageTags.Primary;
  if (!tag) return '';
  return `${jfBase()}/Items/${ep.Id}/Images/Primary?fillHeight=200&tag=${tag}&ApiKey=${encodeURIComponent(jfToken())}`;
}

function epNum(ep, i) {
  return (ep && ep.IndexNumber) || i + 1;
}
// 卡片标题：剥掉「第 N 集：」这种前缀（角标已经写了第几集）
function epTitleOf(ep) {
  let n = ((ep && ep.Name) || '').trim();
  if (!n) return `第 ${epNum(ep, 0)} 集`;
  const t = n.replace(/^第\s*\d+\s*集\s*[：:·\-—]?\s*/, '');
  return t || n;
}
function epPct(ep) {
  const total = (ep && ep.RunTimeTicks) || 0;
  const u = (ep && ep.UserData) || {};
  if (!total || !u.PlaybackPositionTicks || u.Played) return 0;
  return Math.min(100, Math.round((u.PlaybackPositionTicks / total) * 100));
}
function epSubOf(ep) {
  if (ep && ep.Id === itemId) return '正在播放';
  const parts = [];
  const u = (ep && ep.UserData) || {};
  if (u.Played) parts.push('已看完');
  else if (u.PlaybackPositionTicks) {
    parts.push(`看到 ${Math.round(u.PlaybackPositionTicks / 600000000)} 分`);
  }
  const min = ep && ep.RunTimeTicks ? Math.round(ep.RunTimeTicks / 600000000) : 0;
  if (min) parts.push(`${min} 分钟`);
  return parts.join(' · ') || '未看';
}

async function loadSeries() {
  if (!jfBase() || !jfToken() || !jfUid() || !itemId) return;
  try {
    const it = await jfGet(
      `/Users/${jfUid()}/Items/${itemId}?Fields=Overview,SeriesId,SeriesName,SeasonId,ParentIndexNumber,IndexNumber`,
    );
    if (!it) return;
    if (it.Name) epTitle.value = it.Name;
    if (it.Overview) overview.value = it.Overview;
    seriesId = it.SeriesId || '';
    if (!seriesId) return; // 电影：没有选集
    isSeries.value = true;
    if (it.SeriesName) seriesName.value = it.SeriesName;

    jfGet(`/Users/${jfUid()}/Items/${seriesId}?Fields=CommunityRating,ProductionYear,Overview`)
      .then((sr) => {
        if (!sr) return;
        if (sr.CommunityRating) seriesScore.value = Number(sr.CommunityRating).toFixed(1);
        if (!overview.value && sr.Overview) overview.value = sr.Overview;
        if (!seriesName.value && sr.Name) seriesName.value = sr.Name;
      })
      .catch(() => {});

    const r = await jfGet(`/Shows/${seriesId}/Seasons?UserId=${jfUid()}&Fields=ItemCounts`);
    seasons.value = (r && r.Items) || [];
    const cur = seasons.value.find((x) => x.Id === it.SeasonId) || seasons.value[0];
    if (cur) {
      curSeason.value = cur.Id;
      await loadEps(cur.Id);
    }
  } catch (e) {
    /* 选集拉不到不影响播放 */
  }
}

async function loadEps(seasonId) {
  if (!seriesId || !seasonId) return;
  epLoading.value = true;
  try {
    const r = await jfGet(
      `/Shows/${seriesId}/Episodes?UserId=${jfUid()}&SeasonId=${seasonId}` +
        '&Fields=RunTimeTicks,UserData,ImageTags&SortBy=IndexNumber&SortOrder=Ascending',
    );
    episodes.value = (r && r.Items) || [];
  } catch (e) {
    episodes.value = [];
  } finally {
    epLoading.value = false;
  }
}

function pickSeason(id) {
  if (id === curSeason.value) return;
  curSeason.value = id;
  loadEps(id);
}

// 换集：原地重进播放页（不堆页面栈）
function playEp(ep) {
  if (!ep || !ep.Id || ep.Id === itemId) return;
  const u = ep.UserData || {};
  const start = u.Played ? 0 : Math.round((u.PlaybackPositionTicks || 0) / 10000000);
  const label = `${seriesName.value || name.value} 第 ${epNum(ep, 0)} 集`;
  let u2 = `/pages/monitor/player?id=${ep.Id}&name=${encodeURIComponent(label)}`;
  if (start > 5) u2 += `&t=${start}`;
  reportStop();
  uni.redirectTo({ url: u2 });
}

const subLine = computed(() => {
  const parts = [];
  if (seriesName.value) parts.push(seriesName.value);
  const sn = seasons.value.find((s) => s.Id === curSeason.value);
  if (sn) parts.push(sn.Name || `第 ${sn.IndexNumber} 季`);
  if (episodes.value.length) parts.push(`共 ${episodes.value.length} 集`);
  return parts.join(' · ');
});

let cands = [];
let idx = 0;
let externalUrl = '';
let playSessionId = '';
let reported = false;
let stallTimer = null;
let lastProgressAt = 0;
// 记录「什么时候把播放交给原生页」，用来区分 onShow 是首次进入还是从播放器返回
let nativeAt = 0;
// 详情页点「继续观看」时带进来的起播秒数
let startSec = 0;
let seeked = false;

// 这台盒子是 J1900（4 核赛扬），软件转 4K HEVC 只有 0.15 倍速，
// 所以策略是：能用手机解码就绝不转码，转码只作为兜底。
const DIRECT_PLAY = [
  {
    Container: 'mkv,mp4,ts,m4v,mov,webm',
    Type: 'Video',
    VideoCodec: 'h264,hevc,mpeg4,vp9',
    AudioCodec: 'aac,ac3,eac3,mp3,flac,opus,vorbis',
  },
];

// 只换封装不重编码：视频直拷，音频必要时转（CPU 开销极小）
const DIRECT_STREAM = [
  {
    Container: 'ts',
    Type: 'Video',
    VideoCodec: 'h264,hevc',
    AudioCodec: 'aac,ac3,eac3,mp3',
    Protocol: 'hls',
    Context: 'Streaming',
  },
];

const PROFILE_HLS = {
  MaxStreamingBitrate: 140000000,
  DirectPlayProfiles: DIRECT_PLAY,
  DirectStreamProfiles: DIRECT_STREAM,
  TranscodingProfiles: [
    {
      Container: 'ts',
      Type: 'Video',
      VideoCodec: 'h264',
      AudioCodec: 'aac',
      Protocol: 'hls',
      Context: 'Streaming',
      MaxAudioChannels: '2',
    },
  ],
};

const PROFILE_MP4 = {
  MaxStreamingBitrate: 140000000,
  DirectPlayProfiles: DIRECT_PLAY,
  DirectStreamProfiles: DIRECT_STREAM,
  TranscodingProfiles: [
    {
      Container: 'mp4',
      Type: 'Video',
      VideoCodec: 'h264',
      AudioCodec: 'aac',
      Protocol: 'http',
      Context: 'Streaming',
      MaxAudioChannels: '2',
    },
  ],
};

onLoad((q) => {
  if (!guardMonitor()) return;
  itemId = (q && q.id) || '';
  name.value = decodeURIComponent((q && q.name) || '播放');
  startSec = Number((q && q.t) || 0) || 0;
  // #ifdef APP-PLUS
  try {
    plus.navigator.setStatusBarStyle('light');
  } catch (e) {}
  // #endif
  play();
  loadSeries();
});

onUnload(() => {
  clearStall();
  reportStop();
  // #ifdef APP-PLUS
  try {
    plus.navigator.setStatusBarStyle('dark');
  } catch (e) {}
  // #endif
});

// 从原生播放页返回时，用户要的是「回到片库」，不是停在「已用内置播放器打开」这一页。
// 首次进入本页时 nativeAt 还是 0，所以不会误触发。
onShow(() => {
  if (!nativeOn.value || !nativeAt) return;
  if (Date.now() - nativeAt < 800) return; // 原生页还没来得及盖上来
  nativeAt = 0;
  nativeOn.value = false; // 从全屏回到竖屏页：留在本页接着看
  if (url.value) {
    try {
      uni.createVideoContext('pg-video').play();
    } catch (e) {}
  }
});

function goBack() {
  uni.navigateBack();
}

function deviceId() {
  let d = uni.getStorageSync('jf_device_id');
  if (!d) {
    d = 'simple-' + Math.random().toString(36).slice(2, 10);
    uni.setStorageSync('jf_device_id', d);
  }
  return d;
}

function authHeader(token) {
  return (
    `MediaBrowser Client="Simple", Device="App", DeviceId="${deviceId()}", ` +
    `Version="2.7.5", Token="${token}"`
  );
}

function req(urlStr, method, body, token) {
  return new Promise((resolve, reject) => {
    uni.request({
      url: urlStr,
      method,
      data: body || undefined,
      timeout: 15000,
      header: {
        'Content-Type': 'application/json',
        Authorization: authHeader(token),
      },
      success: (res) => {
        if (res.statusCode >= 200 && res.statusCode < 300) resolve(res.data);
        else reject(new Error(`HTTP ${res.statusCode}`));
      },
      fail: (e) => reject(new Error((e && e.errMsg) || '网络异常')),
    });
  });
}

// Jellyfin 12 只认 ApiKey（大写 K）
function withKey(u) {
  if (/[?&]ApiKey=/i.test(u)) return u;
  const sep = u.indexOf('?') >= 0 ? '&' : '?';
  return `${u}${sep}ApiKey=${encodeURIComponent(uni.getStorageSync('jf_token') || '')}`;
}

function abs(base, path) {
  if (!path) return '';
  if (/^https?:\/\//i.test(path)) return withKey(path);
  return withKey(`${base}${path}`);
}

function playbackInfo(base, uid, token, profile) {
  return req(
    `${base}/Items/${itemId}/PlaybackInfo?UserId=${uid}&IsPlayback=true&AutoOpenLiveStream=true&MaxStreamingBitrate=140000000`,
    'POST',
    { DeviceProfile: profile },
    token,
  );
}

function reportPlayback(base, token, action, body) {
  try {
    uni.request({
      url: `${base}/Sessions/Playing${action}`,
      method: 'POST',
      data: body,
      timeout: 6000,
      header: { 'Content-Type': 'application/json', Authorization: authHeader(token) },
    });
  } catch (e) {}
}

function reportStart() {
  if (reported) return;
  reported = true;
  const base = (uni.getStorageSync('jf_base') || '').replace(/\/+$/, '');
  const token = uni.getStorageSync('jf_token') || '';
  reportPlayback(base, token, '', {
    ItemId: itemId,
    PlaySessionId: playSessionId,
    CanSeek: true,
    IsPaused: false,
    PlayMethod: 'DirectPlay',
  });
}

function reportStop() {
  if (!reported) return;
  reported = false;
  const base = (uni.getStorageSync('jf_base') || '').replace(/\/+$/, '');
  const token = uni.getStorageSync('jf_token') || '';
  // 停播放：让服务端立刻回收转码进程，不然会堆到把 CPU 拖死
  reportPlayback(base, token, '/Stopped', { ItemId: itemId, PlaySessionId: playSessionId });
}

async function play() {
  const base = (uni.getStorageSync('jf_base') || '').replace(/\/+$/, '');
  const token = uni.getStorageSync('jf_token') || '';
  const uid = uni.getStorageSync('jf_uid') || '';
  if (!base || !token || !uid) {
    err.value = '还没有连接视频站，回到视频页点右上角 ＋ 添加';
    loading.value = false;
    return;
  }
  if (!itemId) {
    err.value = '缺少影片 ID';
    loading.value = false;
    return;
  }

  reportStop();
  clearStall();

  loading.value = true;
  err.value = '';
  dbg.value = '';
  url.value = '';
  modeText.value = '';
  fallbackUrl.value = '';
  cands = [];
  idx = 0;
  playSessionId = '';
  externalUrl = '';

  try {
    stage.value = '向视频站请求播放地址…';

    const [a, b] = await Promise.all([
      playbackInfo(base, uid, token, PROFILE_HLS).catch((e) => ({ __e: e })),
      playbackInfo(base, uid, token, PROFILE_MP4).catch((e) => ({ __e: e })),
    ]);

    if (a && a.__e && b && b.__e) throw a.__e;

    const srcA = (a && a.MediaSources && a.MediaSources[0]) || null;
    const srcB = (b && b.MediaSources && b.MediaSources[0]) || null;
    const src = srcA || srcB;
    if (!srcA && !srcB) throw new Error('没有可用的媒体源');

    // 播放区按片源真实宽高收紧：2.39:1 电影不再上下各留 92px 黑边
    try {
      const vStream = ((src && src.MediaStreams) || []).find((s) => s.Type === 'Video' && s.Width && s.Height);
      if (vStream && vStream.Width && vStream.Height) setStageRatio(vStream.Width / vStream.Height);
    } catch (e) {
      /* 拿不到宽高就按 16:9 播 */
    }

    playSessionId = (a && a.PlaySessionId) || (b && b.PlaySessionId) || '';

    const list = [];
    const seen = {};
    const push = (mode, u) => {
      if (!u || seen[u]) return;
      seen[u] = 1;
      list.push({ mode, u });
    };

    // 这台盒子（J1900 四核）转 4K 只有 0.15 倍速，转码必然卡死；
    // 而且 Jellyfin 因外挂字幕/音轨判定保守，不给 DirectPlay。
    // 但静态流地址是直出原文件（实测 206 + Accept-Ranges），不依赖它的判定。
    const msId = (src && src.Id) || itemId;
    const direct = (srcA && srcA.DirectStreamUrl) || (srcB && srcB.DirectStreamUrl) || '';
    const staticUrl = `${base}/Videos/${itemId}/stream?Static=true&MediaSourceId=${msId}&ApiKey=${encodeURIComponent(token)}`;

    // 音轨：优先挑手机能吃下的（aac/mp3…），否则视频直拷+音频转 aac（几乎不耗 CPU）
    const streams = (src && src.MediaStreams) || [];
    const audios = streams.filter((s) => s.Type === 'Audio');
    const okAudio = /^(aac|mp3|opus|flac|vorbis)$/i;
    const plainAudio = audios.find((a) => okAudio.test(a.Codec || ''));
    const defAudio = audios.find((a) => a.IsDefault) || audios[0];
    const defOk = !!(defAudio && okAudio.test(defAudio.Codec || ''));
    const audioIdx = (plainAudio || defAudio || {}).Index;

    const psq = playSessionId ? `&PlaySessionId=${playSessionId}` : '';
    const remuxUrl =
      audioIdx === undefined
        ? ''
        : `${base}/videos/${itemId}/master.m3u8?DeviceId=${deviceId()}&MediaSourceId=${msId}` +
          `&VideoCodec=copy&AudioCodec=aac&AudioStreamIndex=${audioIdx}&SegmentContainer=ts` +
          `${psq}&ApiKey=${encodeURIComponent(token)}`;

    // 默认音轨手机能放就直连（零开销），放不了就先走「视频直拷+音频AAC」
    if (defOk || !remuxUrl) {
      push('原片直连（不转码）', staticUrl);
      if (remuxUrl) push('视频直拷+音频AAC', remuxUrl);
    } else {
      push('视频直拷+音频AAC（手机解码）', remuxUrl);
      push('原片直连（不转码）', staticUrl);
    }
    if (direct) push('直接串流（换封装不重编码）', abs(base, direct));

    // #ifndef APP-PLUS
    push('转码播放（MP4）', abs(base, srcB && srcB.TranscodingUrl));
    push('转码播放（HLS）', abs(base, srcA && srcA.TranscodingUrl));
    // #endif
    // #ifdef APP-PLUS
    push('转码播放（HLS）', abs(base, srcA && srcA.TranscodingUrl));
    push('转码播放（MP4）', abs(base, srcB && srcB.TranscodingUrl));
    // #endif

    if (!list.length) throw new Error('服务端没有返回播放地址');

    // 外链优先用「视频直拷+音频AAC」：外部播放器里音轨最稳
    externalUrl = remuxUrl || staticUrl;

    cands = list;
    fallbackUrl.value = list[list.length - 1].u;
    stage.value = '';
    loading.value = false;

    // App 端优先交给原生 ExoPlayer（4K HEVC HDR 硬解比 ijkplayer 靠谱）；
    // 老 APK 没有这个 Activity，会抛异常，自动退回页面内 <video>
    // 腾讯视频那套：先就地竖屏播，点「全屏」再切原生横屏
    use(0);
  } catch (e) {
    stage.value = '';
    err.value = (e && e.message) || '网络异常';
    dbg.value = `请求：${base}`;
    loading.value = false;
  }
}

function use(i) {
  if (i >= cands.length) {
    err.value = '所有播放方式都失败了';
    dbg.value = dbg.value || '可点「用浏览器打开」试试';
    loading.value = false;
    return;
  }
  idx = i;
  const c = cands[i];
  modeText.value = c.mode;
  url.value = c.u;
  armStall();
  reportStart();
}

// 转码跟不上时，播放器会一直黑屏等数据，不会报错 —— 用看门狗兜住
function clearStall() {
  if (stallTimer) {
    clearTimeout(stallTimer);
    stallTimer = null;
  }
}

function armStall() {
  clearStall();
  lastProgressAt = Date.now();
  stallTimer = setTimeout(() => {
    const idle = Math.round((Date.now() - lastProgressAt) / 1000);
    if (idle < 16) {
      armStall();
      return;
    }
    onStall(idle);
  }, 18000);
}

function onProgress() {
  lastProgressAt = Date.now();
}

/** 页面内播放也要接住「继续观看」的起播位置 */
function onVideoPlay() {
  onProgress();
  if (seeked || startSec <= 5) return;
  seeked = true;
  try {
    uni.createVideoContext('pg-video').seek(startSec);
  } catch (e) {}
}

function onStall(idle) {
  const cur = cands[idx] && cands[idx].mode;
  if (idx + 1 < cands.length) {
    dbg.value = `「${cur}」${idle} 秒没出画面，改试 ${cands[idx + 1].mode}`;
    use(idx + 1);
    return;
  }
  if (!nativeTried && openNativeFallback()) return;
  err.value = `「${cur}」${idle} 秒没有画面`;
  dbg.value =
    '视频站转码速度跟不上（这台机器是 J1900 四核，转 4K 只有 0.15 倍速）。建议看 1080p 片源，或用浏览器/第三方播放器打开';
  modeText.value = '';
  clearStall();
}

function onVideoError(e) {
  const msg = (e && e.detail && (e.detail.errMsg || e.detail)) || '';
  console.error('[player] video error:', e);
  if (idx + 1 < cands.length) {
    dbg.value = `「${cands[idx].mode}」放不了${msg ? '（' + msg + '）' : ''}，改试 ${cands[idx + 1].mode}`;
    use(idx + 1);
    return;
  }
  // 页面内解不了（多半是 4K HEVC）：自动转原生全屏，别卡在黑屏
  if (!nativeTried && openNativeFallback()) return;
  err.value = '播放器无法解码该视频' + (msg ? `：${msg}` : '');
  dbg.value = '可点「用浏览器打开」在系统播放器里试';
  modeText.value = '';
  clearStall();
}

function openExternal() {
  const u = fallbackUrl.value || url.value;
  if (!u) return;
  // #ifdef H5
  window.open(u, '_blank');
  // #endif
  // #ifdef APP-PLUS
  try {
    plus.runtime.openURL(u);
  } catch (e) {
    uni.setClipboardData({ data: u });
    uni.showToast({ title: '链接已复制', icon: 'none' });
  }
  // #endif
  // #ifdef MP-WEIXIN
  uni.setClipboardData({
    data: u,
    success: () => uni.showToast({ title: '链接已复制，可在浏览器打开', icon: 'none' }),
  });
  // #endif
}

// 原生播放页（ExoPlayer）。传入候选地址列表，Activity 内部逐个试
function launchNative() {
  // #ifndef APP-PLUS
  return false;
  // #endif
  // #ifdef APP-PLUS
  if (!cands || !cands.length) return false;
  try {
    if (typeof plus === 'undefined' || !plus.android) return false;
    const main = plus.android.runtimeMainActivity();
    const Intent = plus.android.importClass('android.content.Intent');
    const it = new Intent();
    it.setClassName('com.simple.app', 'com.simple.app.ExoPlayerActivity');
    it.putExtra('playlist', JSON.stringify(cands.map((c) => c.u)));
    it.putExtra('title', String(name.value || '播放'));
    if (startSec > 5) it.putExtra('startMs', startSec * 1000);
    main.startActivity(it);
    nativeAt = Date.now();
    reportStart();
    return true;
  } catch (e) {
    console.error('[player] native launch failed:', e);
    return false;
  }
  // #endif
}

// 交还给原生播放器的入口：只用于页面内解码失败/卡死的兜底（安卓走 ExoPlayerActivity）。
// 手动全屏由 video 控制条右下角的原生全屏按钮负责（安卓/iOS 通用，能点到）。
function openNativeFallback() {
  nativeTried = true;
  if (launchNative()) {
    nativeOn.value = true;
    return true;
  }
  return false;
}

// 交给外部播放器：VLC / MX Player 对 4K HEVC HDR 硬解和音轨切换都成熟
function pickExternal() {
  if (!externalUrl) {
    uni.showToast({ title: '还没有播放地址', icon: 'none' });
    return;
  }
  // #ifdef H5
  window.open(externalUrl, '_blank');
  return;
  // #endif
  // #ifdef MP-WEIXIN
  uni.setClipboardData({
    data: externalUrl,
    success: () => uni.showToast({ title: '链接已复制，可在浏览器打开', icon: 'none' }),
  });
  return;
  // #endif
  // #ifdef APP-PLUS
  uni.showActionSheet({
    itemList: ['VLC', 'MX Player', '系统浏览器'],
    success: (r) => {
      if (r.tapIndex === 0) openWith('org.videolan.vlc');
      else if (r.tapIndex === 1) openWith('com.mxtech.videoplayer.ad');
      else openExternal();
    },
  });
  // #endif
}

// #ifdef APP-PLUS
function openWith(pkg) {
  const u = externalUrl || fallbackUrl.value || url.value;
  if (!u) return;
  try {
    const main = plus.android.runtimeMainActivity();
    const Intent = plus.android.importClass('android.content.Intent');
    const Uri = plus.android.importClass('android.net.Uri');
    const it = new Intent(Intent.ACTION_VIEW);
    it.setDataAndType(Uri.parse(u), 'video/*');
    it.setPackage(pkg);
    it.addFlags(0x10000000);
    main.startActivity(it);
  } catch (e) {
    uni.showModal({
      title: '打不开',
      content: '没找到这个播放器，可以先装一个（VLC 免费），或者选「系统浏览器」',
      showCancel: false,
    });
  }
}
// #endif
</script>

<style scoped>
.page {
  min-height: 100vh;
  background: #ffffff;
  padding-bottom: 40rpx;
}

/* ---------- 顶部：画面贴顶（16:9·固定），返回胶囊浮在画面左上 ---------- */

.top {
  position: fixed;
  left: 0;
  right: 0;
  top: 0;
  z-index: 20;
  background: #000000;
}

/* 薄标题条：返回 + 剧名，尽量压低总高度（44rpx ≈ 状态栏的一半） */
.tbar {
  height: 44rpx;
  padding: 0 16rpx 0 8rpx;
  display: flex;
  flex-direction: row;
  align-items: center;
}
.tb-back {
  width: 60rpx;
  height: 44rpx;
  display: flex;
  flex-direction: row;
  align-items: center;
  justify-content: center;
}
.tb-back-i {
  width: 26rpx;
  height: 26rpx;
}
.tb-name {
  flex: 1;
  margin-left: 2rpx;
  font-size: 26rpx;
  line-height: 44rpx;
  height: 44rpx;
  color: #ffffff;
  font-weight: 600;
  overflow: hidden;
  white-space: nowrap;
  text-overflow: ellipsis;
}
.tb-hv {
  opacity: 0.6;
}

.stage {
  position: relative;
  width: 750rpx;
  height: 422rpx;
  background: #000000;
  overflow: hidden;
}
.stage-video {
  width: 750rpx;
  height: 422rpx;
  background: #000000;
}

/* 播放区内的状态 / 错误 */
.st-msg {
  position: absolute;
  left: 0;
  right: 0;
  top: 0;
  bottom: 0;
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  padding: 0 48rpx;
}
.st-msg-t {
  font-size: 28rpx;
  color: #e2e8f0;
  font-weight: 600;
}
.st-msg-s {
  margin-top: 12rpx;
  font-size: 23rpx;
  color: #94a3b8;
  text-align: center;
  line-height: 1.6;
}
.st-btns {
  display: flex;
  flex-direction: row;
  margin-top: 24rpx;
}
.st-btn {
  margin: 0 10rpx;
  padding: 12rpx 32rpx;
  border-radius: 999rpx;
  border: 1rpx solid #475569;
}
.st-btn-hv {
  opacity: 0.6;
}
.st-btn-t {
  font-size: 24rpx;
  color: #e2e8f0;
}

/* 已切原生全屏时的提示 */
.st-full {
  position: absolute;
  left: 0;
  right: 0;
  top: 0;
  bottom: 0;
  background: #000000;
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
}
.st-full-t {
  font-size: 28rpx;
  color: #e2e8f0;
  font-weight: 600;
}
.st-full-s {
  margin-top: 12rpx;
  font-size: 23rpx;
  color: #64748b;
}

/* ---------- 视频下方 ---------- */

.body {
  padding: 446rpx 32rpx 0;
}

.ep-t {
  display: block;
  font-size: 36rpx;
  font-weight: 700;
  color: #0f172a;
  line-height: 1.34;
  letter-spacing: 0.4rpx;
}

.sub {
  display: flex;
  flex-direction: row;
  align-items: baseline;
  margin-top: 16rpx;
}
.sub-n {
  font-size: 44rpx;
  font-weight: 700;
  color: #111827;
  line-height: 1;
  letter-spacing: -0.6rpx;
}
.sub-u {
  font-size: 22rpx;
  font-weight: 600;
  color: #111827;
  margin-left: 4rpx;
}
.sub-sep {
  align-self: center;
  width: 2rpx;
  height: 24rpx;
  background: #e2e8f0;
  margin: 0 18rpx;
}
.sub-m {
  font-size: 23rpx;
  color: #94a3b8;
}

/* ---------- 页签 ---------- */

.tabs {
  display: flex;
  flex-direction: row;
  margin-top: 30rpx;
  border-bottom: 1rpx solid #f1f5f9;
}
.tab {
  position: relative;
  padding: 0 0 16rpx;
  margin-right: 44rpx;
  display: flex;
  flex-direction: column;
  align-items: center;
}
.tab-t {
  font-size: 29rpx;
  color: #64748b;
}
.tab.on .tab-t {
  color: #0f172a;
  font-weight: 700;
}
.tab-bar {
  position: absolute;
  left: 50%;
  bottom: -1rpx;
  width: 44rpx;
  height: 6rpx;
  margin-left: -22rpx;
  border-radius: 3rpx;
  background: #1b44a6;
}

/* ---------- 选集 ---------- */

.seasons {
  white-space: nowrap;
  margin-top: 24rpx;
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

.ep-tip {
  display: block;
  margin-top: 22rpx;
  font-size: 25rpx;
  color: #64748b;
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
.ep-pic.now {
  border: 3rpx solid #1b44a6;
  box-sizing: border-box;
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
.ep-name.now {
  color: #1b44a6;
  font-weight: 600;
}
.ep-sub {
  display: block;
  margin-top: 6rpx;
  font-size: 21rpx;
  color: #94a3b8;
}

/* ---------- 简介 / 底部 ---------- */

.overview {
  display: block;
  margin-top: 24rpx;
  font-size: 25rpx;
  color: #475569;
  line-height: 1.72;
}

.ext {
  margin-top: 36rpx;
  padding: 16rpx 0;
}
.ext-t {
  font-size: 24rpx;
  color: #1b44a6;
}
.btn-hv {
  opacity: 0.82;
}
.dbg {
  display: block;
  margin-top: 12rpx;
  font-size: 22rpx;
  line-height: 1.6;
  color: #94a3b8;
  word-break: break-all;
}
</style>
