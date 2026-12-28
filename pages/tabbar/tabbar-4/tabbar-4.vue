<template>
	<view class="content">
		<view class="status-bar" :style="{ height: statusBarHeight + 'px' }"></view>
		<view class="nav-bar">
			<text class="nav-title">消息</text>
			<view class="nav-right" v-if="isLoggedIn && unreadCount > 0" @click="markAllRead">
				<text class="mark-all">全部已读</text>
			</view>
		</view>

		<!-- 未登录态（PRD v1.1 §5.4：未登录 → 「登录后查看消息」） -->
		<view v-if="!isLoggedIn" class="state-box">
			<text class="state-text">登录后查看消息</text>
			<button class="login-btn" @click="goLogin">去登录</button>
		</view>

		<block v-else>
			<!-- 私信入口 -->
			<view class="chat-entry" @click="goChat">
				<view class="chat-icon">
					<text class="chat-icon-text">聊</text>
					<view class="chat-badge" v-if="chatUnread > 0">{{ chatUnread > 99 ? '99+' : chatUnread }}</view>
				</view>
				<view class="chat-entry-info">
					<text class="chat-entry-title">私信</text>
					<text class="chat-entry-desc">{{ chatUnread > 0 ? chatUnread + ' 条未读消息' : '暂无未读消息' }}</text>
				</view>
				<text class="chat-entry-arrow">›</text>
			</view>

			<!-- 筛选：全部 / 评论 / 赞 / 关注 / 公告 -->
			<scroll-view class="type-tabs" scroll-x="true" show-scrollbar="false">
				<view
					v-for="t in types"
					:key="t.key"
					class="type-tab"
					:class="{ active: activeType === t.key }"
					@click="switchType(t.key)"
				>
					<text>{{ t.name }}</text>
				</view>
			</scroll-view>

			<scroll-view
				class="body"
				scroll-y="true"
				show-scrollbar="false"
				:refresher-enabled="true"
				:refresher-triggered="refreshing"
				@refresherrefresh="onRefresh"
				@scrolltolower="loadMore"
			>
				<!-- 加载态 -->
				<view v-if="loading && list.length === 0" class="skeleton">
					<view class="sk-item" v-for="n in 4" :key="n">
						<view class="sk-avatar"></view>
						<view class="sk-col">
							<view class="sk-line w60"></view>
							<view class="sk-line w80"></view>
						</view>
					</view>
				</view>

				<!-- 失败态 -->
				<view v-else-if="error && list.length === 0" class="state-box">
					<text class="state-text">{{ error }}</text>
					<view class="retry-btn" @click="load(true)">重试</view>
				</view>

				<!-- 空态 -->
				<view v-else-if="!loading && list.length === 0" class="state-box">
					<text class="state-text">{{ emptyText }}</text>
				</view>

				<!-- 正常态 -->
				<view v-else class="list">
					<view class="msg-item" v-for="item in list" :key="item.source + '_' + item.id" @click="openItem(item)">
						<view class="msg-avatar-wrap">
							<image v-if="item.actor_avatar" class="msg-avatar-img" :src="item.actor_avatar" mode="aspectFill"></image>
							<view v-else class="msg-avatar" :class="'type-' + item.type">
								<text class="avatar-text">{{ typeIcon(item) }}</text>
							</view>
							<view class="unread-dot" v-if="item.is_read == 0"></view>
						</view>
						<view class="msg-content">
							<text class="msg-title">{{ item.title }}</text>
							<text class="msg-desc" v-if="item.content">{{ item.content }}</text>
							<view class="msg-meta">
								<text class="msg-type">{{ typeLabel(item) }}</text>
								<text class="msg-time">{{ formatTime(item.created_at) }}</text>
							</view>
						</view>
					</view>
					<view class="more-tip" v-if="loadingMore"><text>加载中...</text></view>
					<view class="more-tip" v-else-if="!hasMore && list.length"><text>— 没有更多了 —</text></view>
				</view>
			</scroll-view>
		</block>
		<update-sheet />
	</view>
</template>

<script>
import apiConfig from '../../../utils/api.js';
import chatApi from '../../../utils/chat-api.js';

const PAGE_SIZE = 20;

export default {
	data() {
		return {
			statusBarHeight: 0,
			isLoggedIn: false,
			types: [
				{ key: 'all', name: '全部' },
				{ key: 'comment', name: '评论' },
				{ key: 'like', name: '赞' },
				{ key: 'follow', name: '关注' },
				{ key: 'system', name: '公告' }
			],
			activeType: 'all',
			list: [],
			total: 0,
			page: 1,
			hasMore: true,
			loading: false,
			loadingMore: false,
			refreshing: false,
			error: '',
			unreadCount: 0,
			chatUnread: 0,
			pollTimer: null
		};
	},
	computed: {
		emptyText() {
			return this.activeType === 'all' ? '还没有消息' : '暂无该类型通知';
		}
	},
	onLoad() {
		const info = uni.getSystemInfoSync();
		this.statusBarHeight = info.statusBarHeight || 0;
		this.checkLogin();
		if (this.isLoggedIn) {
			this.load(true);
			this.loadChat();
		}
		// 未读轮询
		this.pollTimer = setInterval(() => {
			if (uni.getStorageSync('token')) this.loadUnread();
			this.loadChat();
		}, 30000);
	},
	onShow() {
		this.checkLogin();
		if (this.isLoggedIn) {
			this.loadUnread();
			this.loadChat();
		}
	},
	onUnload() {
		if (this.pollTimer) clearInterval(this.pollTimer);
	},
	methods: {
		checkLogin() {
			this.isLoggedIn = !!(uni.getStorageSync('token') && uni.getStorageSync('isLoggedIn'));
		},
		token() {
			return uni.getStorageSync('token') || '';
		},
		req(method, data) {
			return new Promise((resolve, reject) => {
				uni.request({
					url: apiConfig.baseUrl + 'notifications.php',
					method,
					data,
					header: {
						'Content-Type': 'application/json',
						'Authorization': 'Bearer ' + this.token()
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
				const r = await this.req('GET', { page, page_size: PAGE_SIZE, type: this.activeType });
				if (r.code === 401) {
					this.isLoggedIn = false;
					return;
				}
				if (r.code === 200 && r.data) {
					const arr = r.data.list || [];
					this.list = firstPage ? arr : this.list.concat(arr);
					this.total = r.data.total || 0;
					this.page = page + 1;
					this.hasMore = !!r.data.has_more && arr.length > 0;
					this.unreadCount = r.data.unread_count || 0;
					this.syncBadge();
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
			try {
				await this.load(false);
			} finally {
				this.loadingMore = false;
			}
		},
		async onRefresh() {
			this.refreshing = true;
			try {
				await this.load(true);
				this.loadChat();
			} finally {
				this.refreshing = false;
			}
		},
		switchType(key) {
			if (this.activeType === key) return;
			this.activeType = key;
			this.list = [];
			this.page = 1;
			this.hasMore = true;
			this.error = '';
			this.load(true);
		},
		async loadUnread() {
			if (!this.token()) return;
			try {
				const r = await this.req('GET', { page: 1, page_size: 1 });
				if (r.code === 200 && r.data) {
					this.unreadCount = r.data.unread_count || 0;
					this.syncBadge();
				}
			} catch (e) { /* silent */ }
		},
		syncBadge() {
			const n = this.unreadCount || 0;
			try {
				if (n > 0) {
					uni.setTabBarBadge({ index: 2, text: n > 99 ? '99+' : String(n) });
				} else {
					uni.removeTabBarBadge({ index: 2 });
				}
			} catch (e) { /* non-tab env */ }
		},
		async markAllRead() {
			try {
				const r = await this.req('POST', { action: 'read_all' });
				if (r.code === 200) {
					this.unreadCount = (r.data && r.data.unread_count) || 0;
					this.list = this.list.map(i => (i.source === 'notification' ? { ...i, is_read: 1 } : i));
					this.syncBadge();
					uni.showToast({ title: '已全部标为已读', icon: 'none' });
				} else {
					uni.showToast({ title: r.message || '操作失败', icon: 'none' });
				}
			} catch (e) {
				uni.showToast({ title: '网络异常', icon: 'none' });
			}
		},
		async openItem(item) {
			if (item.is_read == 0 && item.source === 'notification') {
				try {
					const r = await this.req('POST', { action: 'read', ids: [item.id] });
					if (r.code === 200) {
						item.is_read = 1;
						this.unreadCount = (r.data && r.data.unread_count) || 0;
						this.syncBadge();
					}
				} catch (e) { /* silent */ }
			}
			if (item.source === 'announcement') {
				uni.navigateTo({ url: '/pages/content/announcement-detail?id=' + item.id });
				return;
			}
			if (!item.content_id) return;
			// 拉内容详情后进入帖子页（card-detail 支持 setCard 事件通道）
			try {
				const res = await new Promise((resolve, reject) => {
					uni.request({
						url: apiConfig.baseUrl + 'content.php',
						method: 'GET',
						data: { id: item.content_id },
						success: (r) => resolve(r.data),
						fail: () => reject(new Error('network'))
					});
				});
				const data = typeof res === 'string' ? JSON.parse(res) : res;
				if (data && data.code === 200 && data.data) {
					uni.navigateTo({
						url: '/pages/content/card-detail?id=' + item.content_id,
						success: (r) => r.eventChannel.emit('setCard', {
							id: data.data.id,
							title: data.data.title || '',
							image_url: data.data.image_url || '',
							video_url: data.data.video_url || ''
						})
					});
				} else {
					uni.showToast({ title: '内容已不存在', icon: 'none' });
				}
			} catch (e) {
				uni.showToast({ title: '内容已不存在', icon: 'none' });
			}
		},
		loadChat() {
			if (!uni.getStorageSync('token')) { this.chatUnread = 0; return; }
			chatApi.getConversations().then((res) => {
				const convs = res.data || [];
				this.chatUnread = convs.reduce((s, c) => s + (c.unread || 0), 0);
			}).catch(() => {});
		},
		goChat() {
			uni.navigateTo({ url: '/pages/chat/conversations' });
		},
		goLogin() {
			uni.navigateTo({ url: '/pages/auth/login' });
		},
		typeIcon(item) {
			if (item.type === 'comment') return '评';
			if (item.type === 'like') return '赞';
			if (item.type === 'follow') return '关';
			return '公';
		},
		typeLabel(item) {
			if (item.type === 'comment') return '评论';
			if (item.type === 'like') return '赞';
			if (item.type === 'follow') return '关注';
			return '公告';
		},
		formatTime(t) {
			if (!t) return '';
			return String(t).substring(0, 16);
		}
	}
};
</script>

<style scoped>
.content { height: 100vh; background: #f8f9fb; display: flex; flex-direction: column; overflow: hidden; }
.status-bar { width: 100%; background: #ffffff; flex-shrink: 0; }
.nav-bar { position: relative; display: flex; align-items: center; justify-content: center; height: 88upx; background: #ffffff; border-bottom: 1px solid #f0f0f0; flex-shrink: 0; }
.nav-title { font-size: 30upx; font-weight: 600; color: #303132; }
.nav-right { position: absolute; right: 24upx; top: 0; bottom: 0; display: flex; align-items: center; }
.mark-all { font-size: 24upx; color: #1b44a6; }
.body { flex: 1; min-height: 0; padding: 0; }

.chat-entry { background: #ffffff; display: flex; align-items: center; padding: 24upx 28upx; margin-bottom: 12upx; flex-shrink: 0; }
.chat-icon { width: 88upx; height: 88upx; border-radius: 50%; background: linear-gradient(135deg, #1b44a6, #3071f6); display: flex; align-items: center; justify-content: center; margin-right: 20upx; position: relative; flex-shrink: 0; }
.chat-icon-text { font-size: 34upx; font-weight: 700; color: #ffffff; }
.chat-badge { position: absolute; top: -6upx; right: -8upx; min-width: 32upx; height: 32upx; border-radius: 16upx; background: #e64340; color: #ffffff; font-size: 20upx; display: flex; align-items: center; justify-content: center; padding: 0 8upx; }
.chat-entry-info { flex: 1; min-width: 0; }
.chat-entry-title { font-size: 30upx; font-weight: 600; color: #303132; display: block; }
.chat-entry-desc { font-size: 24upx; color: #909398; margin-top: 4upx; display: block; }
.chat-entry-arrow { font-size: 34upx; color: #c0c4cc; flex-shrink: 0; }

.type-tabs { display: flex; flex-direction: row; background: #ffffff; white-space: nowrap; flex-shrink: 0; padding: 0 12upx 14upx; border-bottom: 1px solid #f0f0f0; }
.type-tab { display: inline-flex; align-items: center; justify-content: center; padding: 8upx 24upx; margin: 0 8upx; border-radius: 28upx; font-size: 26upx; color: #606266; background: #f4f6fa; }
.type-tab.active { color: #ffffff; background: #1b44a6; font-weight: 600; }

.list { padding: 12upx 0 40upx; }
.msg-item { display: flex; align-items: flex-start; padding: 24upx 28upx; background: #ffffff; border-bottom: 1px solid #f5f5f5; }
.msg-avatar-wrap { position: relative; margin-right: 20upx; flex-shrink: 0; }
.msg-avatar, .msg-avatar-img { width: 84upx; height: 84upx; border-radius: 50%; }
.msg-avatar { display: flex; align-items: center; justify-content: center; background: linear-gradient(135deg, #1b44a6, #3071f6); }
.type-like { background: linear-gradient(135deg, #ef6c6c, #f59e9e); }
.type-follow { background: linear-gradient(135deg, #2f9e6f, #62c79a); }
.type-system { background: linear-gradient(135deg, #6b7280, #9ca3af); }
.avatar-text { font-size: 30upx; font-weight: 700; color: #ffffff; }
.unread-dot { position: absolute; top: 0; right: -2upx; width: 18upx; height: 18upx; border-radius: 50%; background: #e64340; border: 2upx solid #ffffff; }
.msg-content { flex: 1; min-width: 0; }
.msg-title { display: block; font-size: 28upx; font-weight: 600; color: #303132; margin-bottom: 4upx; }
.msg-desc { display: block; font-size: 24upx; color: #909398; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.msg-meta { display: flex; align-items: center; justify-content: space-between; margin-top: 8upx; }
.msg-type { font-size: 22upx; color: #c0c4cc; }
.msg-time { font-size: 22upx; color: #c0c4cc; }

.skeleton { padding: 20upx 28upx; }
.sk-item { display: flex; align-items: center; background: #ffffff; border-radius: 12upx; padding: 24upx; margin-bottom: 16upx; }
.sk-avatar { width: 84upx; height: 84upx; border-radius: 50%; background: #eef0f4; margin-right: 20upx; flex-shrink: 0; }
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
