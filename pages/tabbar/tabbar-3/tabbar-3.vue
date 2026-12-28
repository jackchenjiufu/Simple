<template>
	<view class="content">
		<view class="status-bar" :style="{ height: statusBarHeight + 'px' }"></view>
		<view class="nav-bar">
			<text class="nav-title">发现</text>
		</view>

		<!-- 搜索框：按当前来源匹配标题/正文（服务端 q 参数，300ms 防抖） -->
		<view class="search-row">
			<view class="search-box">
				<text class="search-icon">⌕</text>
				<input class="search-input" v-model="keyword" placeholder="搜索当前来源的标题/正文" placeholder-class="search-ph" confirm-type="search" @confirm="onSearchNow" />
				<text class="search-clear" v-if="keyword" @click="clearSearch">×</text>
			</view>
		</view>

		<!-- 来源切换：7 个来源，横向滑动 -->
		<scroll-view class="source-tabs" scroll-x="true" show-scrollbar="false">
			<view class="source-tab-row">
				<view
					v-for="s in sources"
					:key="s"
					class="source-tab"
					:class="{ active: activeSource === s }"
					@click="switchSource(s)"
				>
					<text>{{ s }}</text>
				</view>
			</view>
		</scroll-view>

		<scroll-view
			class="body"
			scroll-y="true"
			show-scrollbar="false"
			:scroll-top="scrollTop"
			:refresher-enabled="true"
			:refresher-triggered="refreshing"
			@refresherrefresh="onRefresh"
			@scrolltolower="loadMore"
			@scroll="onScroll"
		>
			<!-- 加载态：骨架屏 -->
			<view v-if="loading && list.length === 0" class="skeleton">
				<view class="sk-item" v-for="n in 4" :key="n">
					<view class="sk-line sk-title"></view>
					<view class="sk-line sk-excerpt w80"></view>
					<view class="sk-line sk-excerpt w60"></view>
				</view>
			</view>

			<!-- 失败态 -->
			<view v-else-if="error && list.length === 0" class="state-box">
				<text class="state-text">{{ error }}</text>
				<view class="retry-btn" @click="reload(true)">重试</view>
			</view>

			<!-- 空态 -->
			<view v-else-if="!loading && list.length === 0" class="state-box">
				<text class="state-text">{{ keyword ? '没有匹配「' + keyword + '」的资讯' : '还没有内容，去逛逛热榜' }}</text>
				<text class="state-sub" v-if="keyword" @click="clearSearch">清除搜索</text>
			</view>

			<!-- 正常态 -->
			<view v-else class="list">
				<view class="item" v-for="it in list" :key="it.id" @click="openArticle(it)">
					<image v-if="it.image_url" class="src-logo thumb" :src="it.image_url" mode="aspectFill"></image>
					<view v-else class="src-logo" :class="srcClass(it)"><text>{{ srcChar(it) }}</text></view>
					<view class="item-main">
						<text class="item-title">{{ it.title }}</text>
						<text class="item-excerpt" v-if="it.excerpt">{{ cleanExcerpt(it.excerpt) }}</text>
						<view class="item-foot">
							<text class="item-src">{{ it.category || activeSource }}</text>
							<text class="foot-dot">·</text>
							<text class="item-date">{{ it.date || (it.created_at || '').substring(0, 10) }}</text>
							<block v-if="it.comments > 0">
								<text class="foot-dot">·</text>
								<text class="item-comments">评论 {{ it.comments }}</text>
							</block>
						</view>
					</view>
				</view>
				<view class="more-tip" v-if="loadingMore"><text>加载中...</text></view>
				<view class="more-tip" v-else-if="!hasMore && list.length"><text>— 没有更多了 —</text></view>
			</view>
		</scroll-view>
	</view>
</template>

<script>
import apiConfig from '../../../utils/api.js';

const PAGE_SIZE = 20;
const SOURCES = ['微博', '头条', '知乎', '小红书', 'HackerNews', '国际新闻', '抖音', '36氪', '掘金', '少数派', 'B站'];

function emptyCache() {
	const m = {};
	SOURCES.forEach(s => { m[s] = { list: [], total: 0, offset: 0, hasMore: true, loaded: false, scrollTop: 0 }; });
	return m;
}

export default {
	data() {
		return {
			statusBarHeight: 0,
			sources: SOURCES,
			activeSource: '微博',
			cache: emptyCache(),
			keyword: '',
			// 搜索结果（服务端 q 过滤）
			searchList: [],
			searchOffset: 0,
			searchTotal: 0,
			searchHasMore: true,
			loading: false,
			loadingMore: false,
			refreshing: false,
			error: '',
			scrollTop: 0,
			_debounceTimer: null
		};
	},
	computed: {
		cur() {
			return this.cache[this.activeSource];
		},
		searchMode() {
			return !!(this.keyword || '').trim();
		},
		list() {
			return this.searchMode ? this.searchList : this.cur.list;
		},
		hasMore() {
			return this.searchMode ? this.searchHasMore : this.cur.hasMore;
		}
	},
	watch: {
		keyword() {
			// 300ms 防抖后重新搜索
			if (this._debounceTimer) clearTimeout(this._debounceTimer);
			this._debounceTimer = setTimeout(() => { this.reload(true); }, 300);
		}
	},
	onLoad() {
		const info = uni.getSystemInfoSync();
		this.statusBarHeight = info.statusBarHeight || 0;
		this.load(true);
	},
	onShow() {
		const ds = uni.getStorageSync('discover_search');
		if (ds && typeof ds === 'object') {
			uni.removeStorageSync('discover_search');
			const src = ds.source || '';
			if (['微博', '头条', '知乎'].indexOf(src) >= 0 && src !== this.activeSource) {
				this.activeSource = src;
				this.searchList = [];
				this.searchOffset = 0;
				this.searchHasMore = true;
				if (!this.cache[src].loaded) this.load(true);
			}
			this.keyword = ds.keyword || '';
		}
	},
	onUnload() {
		if (this._debounceTimer) clearTimeout(this._debounceTimer);
	},
	methods: {
		onScroll(e) {
			if (this.searchMode) return;
			this.cur.scrollTop = e.detail.scrollTop || 0;
		},
		switchSource(s) {
			if (this.activeSource === s) return;
			this.activeSource = s;
			this.error = '';
			this.searchList = [];
			this.searchOffset = 0;
			this.searchHasMore = true;
			this.$nextTick(() => { this.scrollTop = this.searchMode ? 0 : (this.cur.scrollTop || 0); });
			if (this.searchMode || !this.cur.loaded) this.load(true);
		},
		onSearchNow() {
			if (this._debounceTimer) clearTimeout(this._debounceTimer);
			this.reload(true);
		},
		clearSearch() {
			this.keyword = '';
		},
		reload(firstPage) {
			this.loading = false;
			this.load(firstPage);
		},
		srcChar(it) {
			const c = it.category || this.activeSource || '';
			if (c.indexOf('微') >= 0) return '微';
			if (c.indexOf('头') >= 0) return '头';
			if (c.indexOf('知') >= 0) return '知';
			if (c.indexOf('小红书') >= 0) return '书';
			if (/hacker/i.test(c)) return 'H';
			if (c.indexOf('国际') >= 0) return '国';
			if (c.indexOf('抖音') >= 0) return '抖';
			if (c.indexOf('36氪') >= 0) return '氪';
			if (c.indexOf('掘金') >= 0) return '掘';
			if (c.indexOf('少数派') >= 0) return '少';
			if (c.indexOf('B站') >= 0) return 'B';
			return '资';
		},
		srcClass(it) {
			const c = it.category || this.activeSource || '';
			if (c.indexOf('微') >= 0) return 'src-weibo';
			if (c.indexOf('头') >= 0) return 'src-toutiao';
			if (c.indexOf('知') >= 0) return 'src-zhihu';
			if (c.indexOf('小红书') >= 0) return 'src-xhs';
			if (/hacker/i.test(c)) return 'src-hn';
			if (c.indexOf('国际') >= 0) return 'src-intl';
			if (c.indexOf('抖音') >= 0) return 'src-douyin';
			if (c.indexOf('36氪') >= 0) return 'src-36kr';
			if (c.indexOf('掘金') >= 0) return 'src-juejin';
			if (c.indexOf('少数派') >= 0) return 'src-sspai';
			if (c.indexOf('B站') >= 0) return 'src-bilibili';
			return 'src-other';
		},
		cleanExcerpt(t) {
			if (!t) return '';
			return String(t)
				.replace(/\[([^\]]*)\]\([^)]*\)/g, '$1')
				.replace(/[*_>`#]/g, '')
				.replace(/\s+/g, ' ')
				.trim();
		},
		async load(firstPage) {
			if (this.loading) return;
			this.loading = true;
			this.error = '';
			const src = this.activeSource;
			const q = (this.keyword || '').trim().slice(0, 50);
			const useSearch = q.length > 0;
			const offset = useSearch ? (firstPage ? 0 : this.searchOffset) : (firstPage ? 0 : this.cache[src].offset);
			const params = { category: src, limit: PAGE_SIZE, offset };
			if (useSearch) params.keyword = q;
			try {
				const res = await uni.request({
					url: apiConfig.baseUrl + 'get_articles.php',
					method: 'GET',
					data: params
				});
				const result = res.data || {};
				if (result.code === 200 && result.data) {
					let arr = (result.data.articles || []).map(a => ({ ...a, date: a.date || a.created_at || '' }));
					const total = result.data.total || arr.length;
					if (useSearch) {
						// 服务端 keyword 搜索（OpenAPI v1.0.4），客户端不再过滤
						this.searchList = firstPage ? arr : this.searchList.concat(arr);
						this.searchOffset = this.searchList.length;
						this.searchTotal = total;
						this.searchHasMore = arr.length > 0 && this.searchList.length < total;
					} else {
						const c = this.cache[src];
						c.list = firstPage ? arr : c.list.concat(arr);
						c.total = total;
						c.offset = c.list.length;
						c.hasMore = c.list.length < c.total && arr.length > 0;
						c.loaded = true;
						if (firstPage) this.scrollTop = 0;
					}
				} else {
					this.error = result.message || '加载失败，请稍后重试';
				}
			} catch (e) {
				this.error = '网络异常，请检查网络后重试';
			} finally {
				this.loading = false;
			}
		},
		async loadMore() {
			if (this.loading || this.loadingMore || !this.hasMore) return;
			this.loadingMore = true;
			try {
				await this.load(false);
			} finally {
				this.loadingMore = false;
			}
		},
		async onRefresh() {
			this.refreshing = true;
			try {
				this.loading = false;
				await this.load(true);
			} finally {
				this.refreshing = false;
			}
		},
		openArticle(article) {
			uni.navigateTo({
				url: '/pages/content/article-detail',
				success: (res) => res.eventChannel.emit('setArticle', article)
			});
		}
	}
};
</script>

<style scoped>
.content { height: 100vh; background: #f8f9fb; display: flex; flex-direction: column; overflow: hidden; }
.status-bar { width: 100%; background: #ffffff; flex-shrink: 0; }
.nav-bar { display: flex; align-items: center; justify-content: center; height: 88upx; background: #ffffff; flex-shrink: 0; }
.nav-title { font-size: 30upx; font-weight: 600; color: #303132; }
.search-row { background: #ffffff; padding: 8upx 24upx 12upx; flex-shrink: 0; }
.search-box { display: flex; align-items: center; height: 68upx; background: #f4f6fa; border-radius: 34upx; padding: 0 24upx; }
.search-icon { font-size: 30upx; color: #9aa0a8; margin-right: 12upx; }
.search-input { flex: 1; min-width: 0; font-size: 26upx; color: #303132; }
.search-ph { color: #c0c4cc; }
.search-clear { font-size: 34upx; color: #9aa0a8; padding: 0 6upx; }
.source-tabs { background: #ffffff; padding: 0 0 12upx; flex-shrink: 0; border-bottom: 1px solid #f0f0f0; white-space: nowrap; width: 100%; }
.source-tab-row { display: inline-flex; padding: 0 16upx; }
.source-tab { display: flex; align-items: center; justify-content: center; height: 64upx; border-radius: 32upx; margin: 0 8upx; padding: 0 28upx; font-size: 28upx; color: #606266; background: #f4f6fa; flex-shrink: 0; }
.source-tab.active { color: #ffffff; background: #1b44a6; font-weight: 600; }
.body { flex: 1; min-height: 0; }
.list { padding: 8upx 0 40upx; }
.item { display: flex; align-items: flex-start; background: #ffffff; padding: 22upx 24upx; border-bottom: 1px solid #f5f5f5; }
.src-logo { width: 84upx; height: 84upx; border-radius: 16upx; display: flex; align-items: center; justify-content: center; margin-right: 16upx; flex-shrink: 0; color: #ffffff; font-size: 34upx; font-weight: 700; }
.src-weibo { background: linear-gradient(135deg, #f5503c, #ff8a5c); }
.src-toutiao { background: linear-gradient(135deg, #e2453d, #f57a6f); }
.src-zhihu { background: linear-gradient(135deg, #1b62d6, #4f8cf7); }
.src-xhs { background: linear-gradient(135deg, #FF2E4D, #ff6b7a); }
.src-hn { background: linear-gradient(135deg, #FF6600, #ff9447); }
.src-intl { background: linear-gradient(135deg, #128A4A, #35b06e); }
.src-douyin { background: linear-gradient(135deg, #161823, #3a3d52); }
.src-36kr { background: linear-gradient(135deg, #1E6FFF, #5B9BFF); }
.src-juejin { background: linear-gradient(135deg, #1E80FF, #4DA3FF); }
.src-sspai { background: linear-gradient(135deg, #D33A31, #ef6b62); }
.src-bilibili { background: linear-gradient(135deg, #FB7299, #ff9bb6); }
.src-other { background: linear-gradient(135deg, #6b7280, #9ca3af); }
.thumb { background: #eef0f4; }
.item-main { flex: 1; min-width: 0; }
.item-title { display: block; font-size: 29upx; font-weight: 600; color: #303132; line-height: 1.5; margin-bottom: 6upx; }
.item-excerpt { display: block; font-size: 25upx; color: #909398; line-height: 1.5; overflow: hidden; text-overflow: ellipsis; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; }
.item-foot { display: flex; align-items: center; margin-top: 10upx; }
.item-src { font-size: 21upx; color: #1b44a6; }
.item-date { font-size: 22upx; color: #c0c4cc; }
.item-comments { font-size: 22upx; color: #c0c4cc; }
.foot-dot { font-size: 22upx; color: #d0d4da; margin: 0 8upx; }
.skeleton { padding: 24upx 28upx; }
.sk-item { background: #ffffff; border-radius: 12upx; padding: 24upx; margin-bottom: 16upx; }
.sk-line { height: 24upx; background: #eef0f4; border-radius: 6upx; margin-bottom: 14upx; }
.sk-title { width: 70%; height: 30upx; }
.sk-excerpt { height: 22upx; }
.w80 { width: 80%; }
.w60 { width: 60%; }
.state-box { padding: 160upx 0; display: flex; flex-direction: column; align-items: center; }
.state-text { font-size: 26upx; color: #909398; margin-bottom: 20upx; }
.state-sub { font-size: 24upx; color: #1b44a6; }
.retry-btn { padding: 14upx 48upx; border-radius: 32upx; background: #1b44a6; color: #ffffff; font-size: 26upx; }
.more-tip { text-align: center; padding: 24upx 0; font-size: 22upx; color: #c0c4cc; }
</style>
