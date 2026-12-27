/**
 * 告警「系统通知」提醒（App 端本地通知）
 *
 * 为什么是本地通知：iPhone 上装的是 HBuilder 标准基座 + 免费账号 7 天签名（tmp_prov.mobileprovision
 * 没有 aps-environment），APNs 远程推送走不通；所以这里有且只有一条路 —— App 自己轮询告警接口，
 * 发现新告警就用 plus.push.createMessage 发一条系统通知（能进通知中心 / 锁屏）。
 *
 * 局限（写在这里免得后面误判）：iOS 把 App 挂起/杀掉之后就轮询不到了，
 * 那段时间的告警要等下次打开 App 才会补提醒；要「关掉 App 也能收到」必须走 APNs（需要付费开发者账号 + 重打包）。
 *
 * 轮询直接打 v3/monitor 接口，不走 utils/monitor-api.js：那边的 401 会 reLaunch 到登录页，
 * 后台定时任务里跳登录页是很糟的体验。
 */
import config from './config.js';

const MON = `http://${config.host}:${config.port}${config.sitePath}/server/api/v3/monitor`;
const POLL_MS = 60 * 1000;
const K_SEEN = 'apush_seen'; // 已见过的告警 id（最近 60 条），用来判断「新」
const K_SENT = 'apush_sent_at'; // 上次发通知时间，只用于调试
const K_SW = 'apush_switch'; // 本机开关（默认开）
const DEF_SETTINGS = { enabled: true, human: true, pending: true, quiet_start: '', quiet_end: '' };

let timer = null;
let busy = false;
let settings = null;
let settingsAt = 0;

function token() {
  return uni.getStorageSync('token') || '';
}

function pad2(n) {
  return n < 10 ? '0' + n : '' + n;
}

function parseTs(ts) {
  if (ts === null || ts === undefined || ts === '') return null;
  let d = null;
  if (typeof ts === 'number') d = new Date(ts < 1e12 ? ts * 1000 : ts);
  else if (typeof ts === 'string') {
    if (/^\d+$/.test(ts)) {
      const n = Number(ts);
      d = new Date(n < 1e12 ? n * 1000 : n);
    } else if (ts.indexOf('T') >= 0 || ts.indexOf('Z') >= 0) d = new Date(ts);
    else d = new Date(ts.replace(/-/g, '/'));
  }
  return d && !isNaN(d.getTime()) ? d : null;
}

function hhmm(ts) {
  const d = parseTs(ts);
  return d ? pad2(d.getHours()) + ':' + pad2(d.getMinutes()) : '';
}

function pct(score) {
  if (score === null || score === undefined || score === '') return '';
  const n = Number(score);
  if (!isFinite(n)) return '';
  if (n <= 1) return Math.round(n * 100) + '%';
  if (n <= 100) return Math.round(n) + '%';
  return '';
}

function req(path) {
  return new Promise((resolve, reject) => {
    uni.request({
      url: MON + path,
      method: 'GET',
      header: { 'Content-Type': 'application/json', Authorization: 'Bearer ' + token() },
      timeout: 12000,
      success: (res) => {
        const b = res.data || {};
        if (res.statusCode >= 200 && res.statusCode < 300 && Number(b.code) === 200) resolve(b.data);
        else reject(new Error(b.message || 'HTTP ' + res.statusCode));
      },
      fail: (e) => reject(new Error((e && e.errMsg) || '网络异常')),
    });
  });
}

/** 静默时段：支持 23:00-07:00 这种跨零点的写法 */
function inQuiet(s) {
  const a = String((s && s.quiet_start) || '').trim();
  const b = String((s && s.quiet_end) || '').trim();
  const m1 = /^(\d{1,2}):(\d{2})$/.exec(a);
  const m2 = /^(\d{1,2}):(\d{2})$/.exec(b);
  if (!m1 || !m2) return false;
  const now = new Date();
  const cur = now.getHours() * 60 + now.getMinutes();
  const from = Number(m1[1]) * 60 + Number(m1[2]);
  const to = Number(m2[1]) * 60 + Number(m2[2]);
  if (from === to) return false;
  return from < to ? cur >= from && cur < to : cur >= from || cur < to;
}

async function loadSettings(force) {
  const fresh = settings && Date.now() - settingsAt < 10 * 60 * 1000;
  if (fresh && !force) return settings;
  try {
    const o = await req('/settings/push');
    settings = Object.assign({}, DEF_SETTINGS, o && typeof o === 'object' ? o : {});
    settingsAt = Date.now();
  } catch (e) {
    if (!settings) settings = Object.assign({}, DEF_SETTINGS);
  }
  return settings;
}

function kindText(k) {
  if (k === 'human') return '真人告警';
  if (k === 'pending') return '待裁决';
  return '告警';
}

/** 诊断上报（写进 wgt_installs，wgt_name=apush-xxx），线上没日志只能靠它看卡在哪一步 */
function report(tag, ok, msg) {
  try {
    const sys = uni.getSystemInfoSync();
    let dev = uni.getStorageSync('wgtDeviceId') || '';
    if (!dev) {
      dev = (typeof plus !== 'undefined' && plus.device && plus.device.uuid) ? plus.device.uuid : ('dev-' + Date.now());
      uni.setStorageSync('wgtDeviceId', dev);
    }
    uni.request({
      url: `http://${config.host}:${config.port}${config.sitePath}/server/api/wgt_report.php`,
      method: 'POST',
      header: { 'Content-Type': 'application/json' },
      data: {
        device: dev,
        wgt: tag,
        status: ok ? 'ok' : 'fail',
        msg: String(msg === undefined || msg === null ? '' : msg).slice(0, 300),
        ver: sys.appVersion || '',
        model: sys.model || '',
        sysVersion: sys.system || '',
      },
      timeout: 8000,
    });
  } catch (e) {}
}

/**
 * Android 原生通知（不走 plus.push.createMessage）。
 * 实测（2.9.4.1755）：本机 com.simple.app 里 plus.push.createMessage 不抛错也不出通知，
 * dumpsys notification 里没有记录、也没建任何 channel —— 离线打包的壳没配推送通道，本地消息是空转。
 * 所以 Android 直接用 NotificationManager 自己建通道、自己 post，通道重要级别 HIGH（会响铃/横幅）。
 */
function sendAndroid(title, content) {
  const info = [];
  try {
    const main = plus.android.runtimeMainActivity();
    if (!main) return { ok: false, msg: 'no activity' };
    const Context = plus.android.importClass('android.content.Context');
    const nm = main.getSystemService(Context.NOTIFICATION_SERVICE);
    if (!nm) return { ok: false, msg: 'no NotificationManager' };
    plus.android.importClass(nm);
    const CH = 'doo_alert';
    // 别用 Build.VERSION.SDK_INT 判版本：plus.android 取不到静态字段会得到 NaN，把建通道整段跳过，
    // 没有通道 Android 8+ 会静默丢通知。直接 try 建（低版本会抛，忽略即可）。
    try {
      const NotificationChannel = plus.android.importClass('android.app.NotificationChannel');
      const ch = new NotificationChannel(CH, '告警通知', 4);
      ch.setDescription('监控告警（真人 / 待裁决）');
      ch.enableVibration(true);
      nm.createNotificationChannel(ch);
      info.push('ch=ok');
    } catch (e1) {
      info.push('ch:fail ' + (e1 && e1.message ? e1.message : String(e1)));
    }
    const Builder = plus.android.importClass('android.app.Notification$Builder');
    let b = null;
    try {
      b = new Builder(main, CH);
      info.push('ctor2');
    } catch (e2) {
      info.push('ctor2:fail ' + (e2 && e2.message ? e2.message : String(e2)));
    }
    if (!b) {
      b = new Builder(main);
      info.push('ctor1');
      try { b.setChannelId(CH); info.push('setCh'); } catch (e3) { info.push('setCh:fail'); }
    }
    b.setContentTitle(title);
    b.setContentText(content);
    // 小图标必须给：没有 smallIcon 时 Android 会直接丢弃这条通知（报 Invalid notification），
    // 而 main.getApplicationInfo().icon 在 plus.android 里是 undefined，得先 importClass 再取字段。
    let icon = 0;
    try {
      const ai = plus.android.invoke(main, 'getApplicationInfo');
      plus.android.importClass(ai);
      if (ai && ai.icon) icon = ai.icon;
    } catch (e4) {}
    if (!icon) {
      try {
        const res = plus.android.invoke(main, 'getResources');
        plus.android.importClass(res);
        const pkg = plus.android.invoke(main, 'getPackageName');
        const id1 = plus.android.invoke(res, 'getIdentifier', 'icon', 'mipmap', pkg);
        icon = id1 || plus.android.invoke(res, 'getIdentifier', 'icon', 'drawable', pkg);
      } catch (e5) {}
    }
    info.push('icon=' + icon);
    if (icon) b.setSmallIcon(icon);
    b.setAutoCancel(true);
    b.setDefaults(-1);
    // 点通知回到 App（不设 contentIntent 的话点了没反应）
    try {
      const Intent = plus.android.importClass('android.content.Intent');
      const PendingIntent = plus.android.importClass('android.app.PendingIntent');
      const it = new Intent();
      const pkg = plus.android.invoke(main, 'getPackageName');
      let cls = '';
      try {
        const c = plus.android.invoke(main, 'getClass');
        plus.android.importClass(c);
        cls = c.getName();
      } catch (e8) {}
      if (!cls) cls = 'io.dcloud.PandoraEntryActivity';
      it.setClassName(pkg, cls);
      it.setFlags(268435456);
      const pi = PendingIntent.getActivity(main, 0, it, 201326592);
      b.setContentIntent(pi);
      info.push('pi=ok');
    } catch (e9) {
      info.push('pi:fail');
    }
    const n = b.build();
    nm.notify(1001, n);
    let cnt = -1;
    try {
      const act = plus.android.invoke(nm, 'getActiveNotifications');
      cnt = act ? act.length : -2;
    } catch (e6) {}
    if (cnt <= 0) {
      // 再试一次 invoke 形式（个别基座对动态对象的重载解析有问题）
      try {
        plus.android.invoke(nm, 'notify', 1001, n);
        const act2 = plus.android.invoke(nm, 'getActiveNotifications');
        cnt = act2 ? act2.length : -2;
        info.push('retry');
      } catch (e7) {}
    }
    info.push('active=' + cnt);
    return { ok: cnt > 0, msg: info.join(' ') };
  } catch (e) {
    return { ok: false, msg: info.join(' ') + ' ERR ' + (e && (e.message || e.errMsg) ? (e.message || e.errMsg) : String(e)) };
  }
}

function send(title, content) {
  try {
    if (typeof plus === 'undefined') {
      report('apush-sent', false, 'no plus');
      return false;
    }
    const isAndroid = plus.os && String(plus.os.name).toLowerCase() === 'android';
    if (isAndroid) {
      const r = sendAndroid(title, content);
      report('apush-sent', r.ok, 'native ' + r.msg + ' | ' + title + ' | ' + content);
      if (r.ok) uni.setStorageSync(K_SENT, Date.now());
      return r.ok;
    }
    if (!plus.push || !plus.push.createMessage) {
      report('apush-sent', false, 'no plus.push');
      return false;
    }
    plus.push.createMessage(content, JSON.stringify({ t: 'alert' }), {
      title: title,
      sound: 'system',
      cover: false,
    });
    uni.setStorageSync(K_SENT, Date.now());
    report('apush-sent', true, 'plus.push | ' + title + ' | ' + content);
    return true;
  } catch (e) {
    report('apush-sent', false, 'ERR ' + (e && (e.message || e.errMsg) ? (e.message || e.errMsg) : String(e)));
    return false;
  }
}

function readSeen() {
  const raw = uni.getStorageSync(K_SEEN);
  if (Array.isArray(raw)) return raw.map(String);
  if (raw && typeof raw === 'string') {
    try {
      const p = JSON.parse(raw);
      if (Array.isArray(p)) return p.map(String);
    } catch (e) {}
  }
  return null;
}

function notifyNew(items) {
  if (!items.length) return;
  const head = items[0];
  const title = items.length > 1 ? `${kindText(head.kind)} 等 ${items.length} 条` : kindText(head.kind);
  const parts = [];
  if (head.channel) parts.push(String(head.channel));
  const t = hhmm(head.ts);
  if (t) parts.push(t);
  const p = pct(head.score);
  if (p) parts.push('置信度 ' + p);
  const content = `${kindText(head.kind)} · ${parts.join(' · ')}`;
  send('DOO 监控', content);
}

async function poll() {
  if (busy) return;
  if (!token() || !uni.getStorageSync('isLoggedIn')) return;
  busy = true;
  try {
    const s = await loadSettings(false);
    if (!s.enabled) return;
    if (inQuiet(s)) return;

    const list = await req('/alerts?limit=20');
    const arr = (Array.isArray(list) ? list : []).filter((it) => it && it.id !== undefined && it.id !== null);
    if (!arr.length) return;

    const seenRaw = uni.getStorageSync(K_SEEN);
    const seen = readSeen();

    // 第一次跑（或刚装/刚清数据）：只建基线，不补发通知，避免一开 App 炸一堆
    if (!seen) {
      report('apush-tick', true, 'baseline n=' + arr.length + ' rawType=' + (Array.isArray(seenRaw) ? 'array' : typeof seenRaw));
      uni.setStorageSync(K_SEEN, arr.map((it) => String(it.id)).slice(0, 60));
      return;
    }

    const fresh = arr.filter((it) => seen.indexOf(String(it.id)) < 0);
    if (!fresh.length) return;
    report('apush-tick', true, 'fresh=' + fresh.length + ' first=' + fresh[0].id + '/' + fresh[0].kind + ' seen=' + seen.length);

    // 无论要不要提醒，都先记下已见（避免静默时段结束后把之前的全补出来）
    const merged = arr.map((it) => String(it.id)).concat(seen);
    const uniq = [];
    merged.forEach((id) => {
      if (uniq.indexOf(id) < 0 && uniq.length < 60) uniq.push(id);
    });
    uni.setStorageSync(K_SEEN, uniq);

    // 只看用户开了的类别
    const want = fresh.filter((it) => (it.kind === 'human' ? s.human : it.kind === 'pending' ? s.pending : false));
    if (!want.length) return;
    want.sort((a, b) => String((b && b.ts) || '').localeCompare(String((a && a.ts) || '')));
    notifyNew(want);
  } catch (e) {
    /* 后台轮询失败静默处理，不打扰用户 */
  } finally {
    busy = false;
  }
}

/** 起轮询（幂等）。App.vue onShow 调一次即可，onHide 不用停 —— 停了后台就收不到通知了 */
export function startAlertWatch() {
  // #ifdef APP-PLUS
  if (uni.getStorageSync(K_SW) === 'off') return;
  if (timer) return;
  // 启动时把「本机到底有没有 Push 模块」上报一条诊断记录（wgt_installs 里 wgt_name=apush-diag）：
  // 离线打包的 Android 壳如果没把 aps 模块打进去，plus.push 就是 undefined，
  // 没这行记录就只能干瞪眼猜为什么没通知。每个 wgt 版本只报一次，避免刷日志。
  try {
    const diagKey = 'apush_diag_' + (uni.getStorageSync('wgtVersion') || '');
    if (!uni.getStorageSync(diagKey)) {
      uni.setStorageSync(diagKey, 1);
      const has = typeof plus !== 'undefined' && plus.push && plus.push.createMessage ? 'yes' : 'no';
      uni.request({
        url: `http://${config.host}:${config.port}${config.sitePath}/server/api/wgt_report.php`,
        method: 'POST',
        header: { 'Content-Type': 'application/json' },
        data: {
          device: uni.getStorageSync('wgtDeviceId') || 'apush',
          wgt: 'apush-diag',
          status: has === 'yes' ? 'ok' : 'fail',
          msg: 'plus.push=' + has,
          ver: (uni.getSystemInfoSync().appVersion || ''),
          model: (uni.getSystemInfoSync().model || ''),
          sysVersion: (uni.getSystemInfoSync().system || ''),
        },
        timeout: 8000,
      });
    }
  } catch (e) {}
  poll();
  timer = setInterval(poll, POLL_MS);
  // #endif
}

export function stopAlertWatch() {
  if (timer) {
    clearInterval(timer);
    timer = null;
  }
}

/** 调试用：立刻跑一次（HBuilder 控制台可调用） */
export function alertWatchNow() {
  return poll();
}
