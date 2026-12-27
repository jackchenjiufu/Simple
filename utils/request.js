/**
 * API请求工具
 * 用于处理API请求，集成缓存功能，减少网络请求，提高应用性能
 * 支持 query 参数、超时、401 处理；admin-api.js 复用本内核
 */

import apiConfig from './api.js';
import cache from './cache.js';
import { debounce } from './debounce-throttle.js';

// 请求队列管理
const requestQueue = new Map();

// 重试配置
const DEFAULT_RETRY_COUNT = 3;
const DEFAULT_RETRY_DELAY = 1000;

/**
 * 发送API请求
 * @param {string} endpoint - API端点
 * @param {Object} options - 请求选项
 * @param {string} options.method - 请求方法，默认为GET
 * @param {Object} options.data - 请求数据
 * @param {Object} options.query - URL查询参数（拼到地址栏，如 admin_token）
 * @param {Object} options.header - 请求头
 * @param {number} options.timeout - 超时（毫秒）
 * @param {boolean} options.cache - 是否使用缓存，默认为false
 * @param {number} options.cacheTime - 缓存时间（毫秒），默认为30分钟
 * @param {boolean} options.debounce - 是否使用防抖，默认为false
 * @param {number} options.debounceTime - 防抖时间（毫秒），默认为300ms
 * @param {number} options.retry - 重试次数，默认为3
 * @param {number} options.retryDelay - 重试延迟（毫秒），默认为1000ms
 * @param {boolean} options.onUnauthorized - 401时提示并回调（管理员接口使用）
 * @returns {Promise<Object>} 请求结果
 */
async function request(endpoint, options = {}) {
  const {
    method = 'GET',
    data = {},
    query = {},
    header = {},
    timeout = 15000,
    cache: useCache = false,
    cacheTime = 30 * 60 * 1000,
    debounce: useDebounce = false,
    debounceTime = 300,
    retry = DEFAULT_RETRY_COUNT,
    retryDelay = DEFAULT_RETRY_DELAY,
    onUnauthorized = null
  } = options;

  // 构建请求URL
  let url = apiConfig.getUrl(endpoint);
  // 拼 query 到 URL
  const qs = Object.keys(query)
    .filter(k => query[k] !== undefined && query[k] !== null && query[k] !== '')
    .map(k => `${encodeURIComponent(k)}=${encodeURIComponent(query[k])}`)
    .join('&');
  if (qs) url += (url.includes('?') ? '&' : '?') + qs;

  // 构建缓存键名，基于端点、方法、请求数据和查询参数
  const cacheKey = `${endpoint}_${method}_${qs}_${JSON.stringify(data)}`;

  // 检查是否需要使用缓存
  if (useCache) {
    // 从缓存获取数据
    const cachedData = cache.getCache(cacheKey);
    if (cachedData) {
      console.log('使用缓存数据:', cacheKey);
      return cachedData;
    }
  }

  // 自动附加 Token
  const token = uni.getStorageSync('token');
  const authHeader = token ? { 'Authorization': 'Bearer ' + token } : {};

  // 构建请求参数
  const requestOptions = {
    url: url,
    method: method,
    data: data,
    timeout: timeout,
    header: {
      'Content-Type': 'application/json',
      ...authHeader,
      ...header
    }
  };

  /**
   * 发送请求的核心函数
   * @param {number} attempt - 当前尝试次数
   * @returns {Promise<Object>} 请求结果
   */
  const sendRequest = async (attempt = 0) => {
    return new Promise((resolve, reject) => {
      uni.request({
        ...requestOptions,
        success: (res) => {
          // 检查响应状态
          if (res.statusCode === 200) {
            const result = res.data;

            // 检查是否需要缓存数据
            if (useCache && result.code === 200) {
              // 缓存请求结果
              cache.setCache(cacheKey, result, cacheTime);
            }

            resolve(result);
          } else if (res.statusCode === 401) {
            if (onUnauthorized) onUnauthorized(res.data);
            reject(new Error('未授权，请重新登录'));
          } else {
            const error = new Error(`请求失败，状态码：${res.statusCode}`);
            console.error('API请求失败:', error);

            // 检查是否需要重试
            if (attempt < retry) {
              console.log(`请求失败，正在重试（${attempt + 1}/${retry}）...`);
              setTimeout(() => {
                sendRequest(attempt + 1)
                  .then(resolve)
                  .catch(reject);
              }, retryDelay * Math.pow(2, attempt)); // 指数退避
            } else {
              reject(error);
            }
          }
        },
        fail: (err) => {
          const error = new Error(`请求失败: ${err.errMsg}`);
          console.error('API请求失败:', error);

          // 检查是否需要重试
          if (attempt < retry) {
            console.log(`请求失败，正在重试（${attempt + 1}/${retry}）...`);
            setTimeout(() => {
              sendRequest(attempt + 1)
                .then(resolve)
                .catch(reject);
            }, retryDelay * Math.pow(2, attempt)); // 指数退避
          } else {
            reject(error);
          }
        }
      });
    });
  };

  // 检查是否已经有相同的请求在进行中
  const queueKey = `${endpoint}_${method}_${qs}_${JSON.stringify(data)}`;
  if (requestQueue.has(queueKey)) {
    console.log('使用队列中的请求:', queueKey);
    return requestQueue.get(queueKey);
  }

  // 创建请求Promise并加入队列
  const requestPromise = (async () => {
    try {
      // 根据配置选择是否使用防抖或节流
      if (useDebounce) {
        // 使用防抖，避免频繁请求
        const debouncedRequest = debounce(sendRequest, debounceTime);
        return await debouncedRequest();
      } else {
        // 直接发送请求
        return await sendRequest();
      }
    } finally {
      // 请求完成后从队列中移除
      requestQueue.delete(queueKey);
    }
  })();

  // 将请求加入队列
  requestQueue.set(queueKey, requestPromise);
  return requestPromise;
}

/**
 * 发送GET请求
 * @param {string} endpoint - API端点
 * @param {Object} data - 请求数据
 * @param {Object} options - 请求选项
 * @returns {Promise<Object>} 请求结果
 */
async function get(endpoint, data = {}, options = {}) {
  return request(endpoint, {
    method: 'GET',
    data: data,
    ...options
  });
}

/**
 * 发送POST请求
 * @param {string} endpoint - API端点
 * @param {Object} data - 请求数据
 * @param {Object} options - 请求选项
 * @returns {Promise<Object>} 请求结果
 */
async function post(endpoint, data = {}, options = {}) {
  return request(endpoint, {
    method: 'POST',
    data: data,
    ...options
  });
}

/**
 * 发送PUT请求
 * @param {string} endpoint - API端点
 * @param {Object} data - 请求数据
 * @param {Object} options - 请求选项
 * @returns {Promise<Object>} 请求结果
 */
async function put(endpoint, data = {}, options = {}) {
  return request(endpoint, {
    method: 'PUT',
    data: data,
    ...options
  });
}

/**
 * 发送DELETE请求
 * @param {string} endpoint - API端点
 * @param {Object} data - 请求数据
 * @param {Object} options - 请求选项
 * @returns {Promise<Object>} 请求结果
 */
async function del(endpoint, data = {}, options = {}) {
  return request(endpoint, {
    method: 'DELETE',
    data: data,
    ...options
  });
}

// 导出请求方法
export default {
  /**
   * 通用请求方法
   */
  request,
  /**
   * GET请求方法
   */
  get,
  /**
   * POST请求方法
   */
  post,
  /**
   * PUT请求方法
   */
  put,
  /**
   * DELETE请求方法
   */
  delete: del
};

/**
 * 全局拦截：自动为所有 uni.request 注入 Token
 *
 * 小程序端（MP-WEIXIN）额外走云函数代理：
 *   真机/体验版无法 request 未备案 + http 的地址，而 wx.cloud.callFunction 不受
 *   业务域名白名单限制，故统一转给云函数 apiProxy 代为请求后端（代码见
 *   cloudfunctions/apiProxy）。页面里 69 处直接 uni.request 的调用全部经过这里，
 *   业务代码零改动。
 *
 * 两种调用形态都要支持（原实现只支持回调式，导致 login.vue 里
 * `const res = await uni.request(...)` 拿到空对象 → 报「网络错误，请检查后端服务」）：
 *   1) 回调式  uni.request({ url, success, fail })   → 返回 { abort() }，与 RequestTask 同形
 *   2) Promise uni.request({ url }).then(res => ...) → 返回 Promise，resolve 出 { statusCode, data }
 *
 * 小程序端 uni.uploadFile 同样要代理（云函数收不了文件，走两步）：
 *   文件 → wx.cloud.uploadFile 传到微信云存储 → 拿临时链 → 后端 upload_remote.php 拉取落盘。
 *   4 处上传（头像、个人资料、我的页背景、轮播图/启动图）业务代码零改动。
 *
 * 临时排查时把 USE_CLOUD_PROXY 改成 false 即可退回直连（仅开发者工具有效，
 * 真机会被微信拦）。
 */
(function() {
  const original = uni.request;

  // #ifdef MP-WEIXIN
  const USE_CLOUD_PROXY = true;

  function viaCloud(options) {
    return wx.cloud
      .callFunction({
        name: 'apiProxy',
        data: {
          url: options.url,
          method: options.method || 'GET',
          data: options.data,
          header: options.header
        }
      })
      .then(function(res) {
        const r = (res && res.result) || {};
        if (r.statusCode === 0) {
          throw new Error(r.error || '云函数代理失败');
        }
        return { statusCode: r.statusCode, data: r.data, header: {}, errMsg: 'request:ok' };
      });
  }

  /**
   * upload.php / upload_image.php → upload_remote.php（保留 query）
   */
  function toRemoteEndpoint(url) {
    return String(url).replace(/upload(_image|_file|_article)?\.php/i, 'upload_remote.php');
  }

  /**
   * 小程序端上传：云存储中转 + 服务端拉取
   * @returns {Promise<{statusCode:number, data:string}>} data 为 JSON 字符串（与 uni.uploadFile 一致）
   */
  function viaCloudUpload(options) {
    const filePath = options.filePath;
    const extMatch = /\.([a-zA-Z0-9]+)$/.exec(String(filePath).split('?')[0]);
    const ext = (extMatch ? extMatch[1] : 'jpg').toLowerCase();
    const cloudPath = 'tmp/' + Date.now() + '_' + Math.floor(Math.random() * 1e6) + '.' + ext;

    return wx.cloud
      .uploadFile({ cloudPath: cloudPath, filePath: filePath })
      .then(function(up) {
        return wx.cloud.getTempFileURL({ fileList: [up.fileID] });
      })
      .then(function(x) {
        const item = (x && x.fileList && x.fileList[0]) || {};
        if (!item.tempFileURL) throw new Error('获取云存储临时链接失败');
        return viaCloud({
          url: toRemoteEndpoint(options.url),
          method: 'POST',
          data: { url: item.tempFileURL, ext: ext },
          header: options.header
        });
      })
      .then(function(r) {
        return {
          statusCode: r.statusCode,
          data: typeof r.data === 'string' ? r.data : JSON.stringify(r.data),
          errMsg: 'uploadFile:ok'
        };
      });
  }
  // #endif

  uni.request = function(options) {
    const token = uni.getStorageSync('token');
    if (token) {
      options.header = options.header || {};
      options.header['Authorization'] = options.header['Authorization'] || 'Bearer ' + token;
    }

    // #ifdef MP-WEIXIN
    if (USE_CLOUD_PROXY && typeof wx !== 'undefined' && wx.cloud) {
      // 调用方是否用了回调式（有 success/fail 之一）
      const useCallback =
        typeof options.success === 'function' || typeof options.fail === 'function';

      const p = viaCloud(options)
        .then(function(r) {
          if (typeof options.success === 'function') options.success(r);
          return r;
        })
        .catch(function(e) {
          const err = { errMsg: 'request:fail ' + String((e && e.message) || e) };
          if (typeof options.fail === 'function') options.fail(err);
          throw new Error(err.errMsg);
        });

      if (useCallback) {
        // 已经交给 fail 回调处理，吞掉以避免 unhandled rejection
        p.catch(function() {});
        // 与 uni.request 正常返回 RequestTask 的形态一致（少数调用方会 .abort()）
        return {
          abort: function() {}
        };
      }
      // Promise 式：直接返回，调用方 await 拿到 { statusCode, data }
      return p;
    }
    // #endif

    return original.call(this, options);
  };

  // #ifdef MP-WEIXIN
  if (USE_CLOUD_PROXY && typeof wx !== 'undefined' && wx.cloud && typeof uni.uploadFile === 'function') {
    uni.uploadFile = function(options) {
      const token = uni.getStorageSync('token');
      if (token) {
        options.header = options.header || {};
        options.header['Authorization'] = options.header['Authorization'] || 'Bearer ' + token;
      }

      const useCallback =
        typeof options.success === 'function' || typeof options.fail === 'function';

      const p = viaCloudUpload(options)
        .then(function(r) {
          if (typeof options.success === 'function') options.success(r);
          return r;
        })
        .catch(function(e) {
          const err = { errMsg: 'uploadFile:fail ' + String((e && e.message) || e) };
          if (typeof options.fail === 'function') options.fail(err);
          throw new Error(err.errMsg);
        });

      if (useCallback) {
        p.catch(function() {});
        return { abort: function() {}, onProgressUpdate: function() {} };
      }
      return p;
    };
  }
  // #endif
})();
