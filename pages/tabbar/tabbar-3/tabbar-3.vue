<template>
	<view class="content">
		<view class="status-bar" :style="{ height: statusBarHeight + 'px' }"></view>
		<view class="nav-bar">
			<text class="nav-title">发现</text>
		</view>

		<!-- 三源切换：微博 / 头条 / 知乎（PRD v1.1 §3⑦ 发现页） -->
		<view class="source-tabs">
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

		<scroll-view
			class="body"
			scroll-y="true"
			show-scrollbar="false"
			:refresher-enabled="true"
			:refresher-triggered="refreshing"
			@refresherrefresh="onRefresh"
			@scrolltolower="loadMore"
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
				<view class="retry-btn" @click="load(true)">重试</view>
			</view>

			<!-- 空态 -->
			<view v-else-if="!loading && list.length === 0" class="state-box">
				<text class="state-text">还没有内容，去逛逛热榜</text>
			</view>

			<!-- 正常态 -->
			<view v-else class="list">
				<view class="item" v-for="it in list" :key="it.id" @click="openArticle(it)">
					<view class="item-head">
						<text class="item-src">{{ it.category || activeSource }}</text>
						<text class="item-date">{{ it.date || (it.created_at || '').substring(0, 10) }}</text>
					</view>
					<text class="item-title">{{ it.title }}</text>
					<text class="item-excerpt" v-if="it.excerpt">{{ it.excerpt }}</text>
					<view class="item-foot">
						<text class="item-author">{{ it.author || '未知作者' }}</text>
						<text class="item-comments" v-if="it.comments">评论 {{ it.comments }}</text>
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

export default {
	data() {
		return {
			statusBarHeight: 0,
			sources: ['微博', '头条', '知乎'],
			activeSource: '微博',
			list: [],
			total: 0,
			offset: 0,
			hasMore: true,
			loading: false,
			loadingMore: false,
			refreshing: false,
			error: ''
		};
	},
	onLoad() {
		const info = uni.getSystemInfoSync();
		this.statusBarHeight = info.statusBarHeight || 0;
		this.load(true);
	},
	methods: {
		switchSource(s) {
			if (this.activeSource === s) return;
			this.activeSource = s;
			this.list = [];
			this.offset = 0;
			this.hasMore = true;
			this.error = '';
			this.load(true);
		},
		async load(firstPage) {
			if (this.loading) return;
			this.loading = true;
			this.error = '';
			if (firstPage) this.offset = 0;
			try {
				const res = await uni.request({
					url: apiConfig.baseUrl + 'get_articles.php',
					method: 'GET',
					data: { category: this.activeSource, limit: PAGE_SIZE, offset: firstPage ? 0 : this.offset }
				});
				const result = res.data || {};
				if (result.code === 200 && result.data) {
					const arr = result.data.articles || [];
					const mapped = arr.map(a => ({
						...a,
						date: a.date || a.created_at || ''
					}));
					this.list = firstPage ? mapped : this.list.concat(mapped);
					this.total = result.data.total || 0;
					this.offset = this.list.length;
					this.hasMore = this.list.length < this.total;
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
.nav-bar { display: flex; align-items: center; justify-content: center; height: 88upx; background: #ffffff; border-bottom: 1px solid #f0f0f0; flex-shrink: 0; }
.nav-title { font-size: 30upx; font-weight: 600; color: #303132; }
.source-tabs { display: flex; background: #ffffff; padding: 0 24upx 8upx; flex-shrink: 0; }
.source-tab { flex: 1; display: flex; align-items: center; justify-content: center; height: 68upx; border-radius: 34upx; margin: 0 8upx; font-size: 28upx; color: #606266; background: #f4f6fa; }
.source-tab.active { color: #ffffff; background: #1b44a6; font-weight: 600; }
.body { flex: 1; min-height: 0; }
.list { padding: 0 0 40upx; }
.item { background: #ffffff; padding: 24upx 28upx; border-bottom: 1px solid #f5f5f5; }
.item-head { display: flex; align-items: center; justify-content: space-between; margin-bottom: 8upx; }
.item-src { font-size: 22upx; color: #1b44a6; background: #eef3ff; padding: 2upx 12upx; border-radius: 8upx; }
.item-date { font-size: 22upx; color: #c0c4cc; }
.item-title { display: block; font-size: 30upx; font-weight: 600; color: #303132; line-height: 1.5; margin-bottom: 8upx; }
.item-excerpt { display: block; font-size: 26upx; color: #909398; line-height: 1.5; overflow: hidden; text-overflow: ellipsis; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; }
.item-foot { display: flex; align-items: center; justify-content: space-between; margin-top: 12upx; }
.item-author { font-size: 22upx; color: #909398; }
.item-comments { font-size: 22upx; color: #c0c4cc; }
.skeleton { padding: 24upx 28upx; }
.sk-item { background: #ffffff; border-radius: 12upx; padding: 24upx; margin-bottom: 16upx; }
.sk-line { height: 24upx; background: #eef0f4; border-radius: 6upx; margin-bottom: 14upx; }
.sk-title { width: 70%; height: 30upx; }
.sk-excerpt { height: 22upx; }
.w80 { width: 80%; }
.w60 { width: 60%; }
.state-box { padding: 160upx 0; display: flex; flex-direction: column; align-items: center; }
.state-text { font-size: 26upx; color: #909398; margin-bottom: 24upx; }
.retry-btn { padding: 14upx 48upx; border-radius: 32upx; background: #1b44a6; color: #ffffff; font-size: 26upx; }
.more-tip { text-align: center; padding: 24upx 0; font-size: 22upx; color: #c0c4cc; }
</style>
