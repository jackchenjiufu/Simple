<template>
	<view class="content">
		<view class="status-bar" :style="{ height: statusBarHeight + 'px' }"></view>
		<view class="nav-bar">
			<view class="nav-back" @click="goBack">
				<text class="back-arrow">‹</text>
			</view>
			<text class="nav-title">黑名单</text>
			<view class="nav-placeholder"></view>
		</view>

		<view v-if="!isLoggedIn" class="state-box">
			<text class="state-text">登录后查看黑名单</text>
			<button class="login-btn" @click="goLogin">去登录</button>
		</view>

		<scroll-view
			v-else
			class="body"
			scroll-y="true"
			show-scrollbar="false"
			:refresher-enabled="true"
			:refresher-triggered="refreshing"
			@refresherrefresh="onRefresh"
			@scrolltolower="loadMore"
		>
			<view v-if="loading && list.length === 0" class="skeleton">
				<view class="sk-item" v-for="n in 4" :key="n">
					<view class="sk-avatar"></view>
					<view class="sk-col">
						<view class="sk-line w60"></view>
						<view class="sk-line w80"></view>
					</view>
				</view>
			</view>

			<view v-else-if="error && list.length === 0" class="state-box">
				<text class="state-text">{{ error }}</text>
				<view class="retry-btn" @click="load(true)">重试</view>
			</view>

			<view v-else-if="!loading && list.length === 0" class="state-box">
				<text class="state-text">黑名单是空的</text>
			</view>

			<view v-else class="list">
				<view class="row" v-for="it in list" :key="it.id">
					<image v-if="it.avatar" class="avatar" :src="it.avatar" mode="aspectFill"></image>
					<view v-else class="avatar avatar-ph"><text>{{ (it.nickname || '?').charAt(0) }}</text></view>
					<view class="info">
						<text class="nick">{{ it.nickname || ('用户' + it.blocked_id) }}</text>
						<text class="time">{{ it.created_at }}</text>
					</view>
					<view class="unblock-btn" @click="unblock(it)">
						<text>解除</text>
					</view>
				</view>
				<view class="more-tip" v-if="loadingMore"><text>加载中...</text></view>
				<view class="more-tip" v-else-if="!hasMore && list.length"><text>— 没有更多了 —</text></view>
			</view>
		</scroll-view>
	</view>
</template>

<script>
import apiConfig from '../../utils/api.js';

const PAGE_SIZE = 20;

export default {
	data() {
		return {
			statusBarHeight: 0,
			isLoggedIn: false,
			list: [],
			total: 0,
			page: 1,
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
		this.isLoggedIn = !!(uni.getStorageSync('token') && uni.getStorageSync('isLoggedIn'));
		if (this.isLoggedIn) this.load(true);
	},
	methods: {
		goBack() {
			uni.navigateBack({ delta: 1 });
		},
		goLogin() {
			uni.navigateTo({ url: '/pages/auth/login' });
		},
		req(method, data) {
			return new Promise((resolve, reject) => {
				uni.request({
					url: apiConfig.baseUrl + 'user_blocks.php',
					method,
					data,
					header: {
						'Content-Type': 'application/json',
						'Authorization': 'Bearer ' + (uni.getStorageSync('token') || '')
					},
					success: (res) => {
						let r = res.data;
						if (typeof r === 'string') {
							try { r = JSON.parse(r); } catch (e) { r = { code: -1, message: '数据解析失败' }; }
						}
						resolve(r || { code: -1, message: '请求失败' });
					},
					fail: () => reject(new Error('network'))
				});
			});
		},
		async load(firstPage) {
			if (this.loading) return;
			this.loading = true;
			this.error = '';
			const page = firstPage ? 1 : this.page;
			try {
				const r = await this.req('GET', { page, page_size: PAGE_SIZE });
				if (r.code === 401) { this.isLoggedIn = false; return; }
				if (r.code === 200 && r.data) {
					const arr = r.data.list || [];
					this.list = firstPage ? arr : this.list.concat(arr);
					this.total = r.data.total || 0;
					this.page = page + 1;
					this.hasMore = !!r.data.has_more && arr.length > 0;
				} else {
					this.error = r.message || '加载失败，请稍后重试';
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
			try { await this.load(false); } finally { this.loadingMore = false; }
		},
		async onRefresh() {
			this.refreshing = true;
			try { await this.load(true); } finally { this.refreshing = false; }
		},
		unblock(it) {
			uni.showModal({
				title: '解除拉黑',
				content: '解除后可以再次看到对方的评论和私信。',
				success: async (res) => {
					if (!res.confirm) return;
					try {
						const r = await this.req('POST', { blocked_id: it.blocked_id });
						if (r.code === 200) {
							this.list = this.list.filter(x => x.id !== it.id);
							uni.showToast({ title: r.message || '已解除', icon: 'none' });
						} else {
							uni.showToast({ title: r.message || '操作失败', icon: 'none' });
						}
					} catch (e) {
						uni.showToast({ title: '网络异常', icon: 'none' });
					}
				}
			});
		}
	}
};
</script>

<style scoped>
.content { height: 100vh; background: #f8f9fb; display: flex; flex-direction: column; overflow: hidden; }
.status-bar { width: 100%; background: #ffffff; flex-shrink: 0; }
.nav-bar { display: flex; align-items: center; justify-content: space-between; height: 88upx; background: #ffffff; border-bottom: 1px solid #f0f0f0; flex-shrink: 0; padding: 0 24upx; }
.nav-back { width: 64upx; height: 64upx; display: flex; align-items: center; justify-content: center; }
.back-arrow { font-size: 40upx; color: #303132; }
.nav-title { font-size: 30upx; font-weight: 600; color: #303132; }
.nav-placeholder { width: 64upx; }
.body { flex: 1; min-height: 0; }
.list { padding: 12upx 0 40upx; }
.row { display: flex; align-items: center; background: #ffffff; padding: 22upx 28upx; border-bottom: 1px solid #f5f5f5; }
.avatar { width: 80upx; height: 80upx; border-radius: 50%; margin-right: 20upx; flex-shrink: 0; }
.avatar-ph { display: flex; align-items: center; justify-content: center; background: linear-gradient(135deg, #1b44a6, #3071f6); color: #ffffff; font-size: 30upx; font-weight: 700; }
.info { flex: 1; min-width: 0; }
.nick { display: block; font-size: 28upx; font-weight: 600; color: #303132; }
.time { display: block; font-size: 22upx; color: #c0c4cc; margin-top: 4upx; }
.unblock-btn { padding: 10upx 28upx; border: 1px solid #c0c4cc; border-radius: 28upx; font-size: 24upx; color: #606266; flex-shrink: 0; }
.skeleton { padding: 20upx 28upx; }
.sk-item { display: flex; align-items: center; background: #ffffff; border-radius: 12upx; padding: 24upx; margin-bottom: 16upx; }
.sk-avatar { width: 80upx; height: 80upx; border-radius: 50%; background: #eef0f4; margin-right: 20upx; }
.sk-col { flex: 1; }
.sk-line { height: 24upx; background: #eef0f4; border-radius: 6upx; margin-bottom: 12upx; }
.w60 { width: 50%; }
.w80 { width: 80%; }
.state-box { padding: 140upx 0; display: flex; flex-direction: column; align-items: center; }
.state-text { font-size: 26upx; color: #909398; margin-bottom: 24upx; }
.retry-btn { padding: 14upx 48upx; border-radius: 32upx; background: #1b44a6; color: #ffffff; font-size: 26upx; }
.login-btn { padding: 16upx 64upx; border-radius: 32upx; background: #1b44a6; color: #ffffff; font-size: 26upx; line-height: 1.6; border: none; }
.more-tip { text-align: center; padding: 24upx 0; font-size: 22upx; color: #c0c4cc; }
</style>
