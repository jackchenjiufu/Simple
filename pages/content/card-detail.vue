<template>
	<view class="content">
 <NavBar mode="back" title="详情" />

		<!-- 图片显示区域（视频时渲染播放器） -->
		<view class="image-container">
			<video
				v-if="videoUrl"
				:src="videoUrl"
				:poster="imageUrl || ''"
				controls
				autoplay
				object-fit="contain"
				style="width:100%;border-radius:12upx;background:#000"
			></video>
			<image 
				v-else
				:src="imageUrl" 
				mode="widthFix"
				@load="onImageLoad"
				@error="onImageError"
				@longpress="longPressImage"
				></image>
		</view>

		<!-- 内容信息与互动（PRD v1.1 §3④：点赞 / 评论 / 收藏 / 关注作者 / 举报 / 拉黑） -->
		<view class="detail-box" v-if="detail">
			<text class="d-title" v-if="detail.title">{{ detail.title }}</text>
			<text class="d-content" v-if="detail.content">{{ detail.content }}</text>
			<view class="d-meta">
				<text class="d-src" v-if="detail.source_name">{{ detail.source_name }}</text>
				<text class="d-time">{{ (detail.published_at || detail.created_at || '').substring(0, 16) }}</text>
			</view>
			<view class="d-actions">
				<view class="act" :class="{ on: liked }" @click="toggleLike">
					<text class="act-icon">♥</text><text>{{ likes }}</text>
				</view>
				<view class="act" :class="{ on: collected }" @click="toggleCollect">
					<text class="act-icon">★</text><text>{{ collected ? '已收藏' : '收藏' }}</text>
				</view>
				<view class="act" v-if="detail.user_id && detail.user_id != myUid" :class="{ on: following }" @click="toggleFollow">
					<text>{{ following ? '已关注' : '关注' }}</text>
				</view>
				<view class="act" @click="reportContentFn"><text>举报</text></view>
			</view>
		</view>

	</view>
</template>

<script>
import NavBar from '../../components/modules/nav-bar/nav-bar.vue';
import apiConfig from '../../utils/api.js';
import behavior from '../../utils/behavior.js';
import reportApi from '../../utils/report-api.js';
export default {
	components: { NavBar },
	data() {
		return {

			cardData: {
				id: 0,
				title: '',
				cover: '',
				image: '',
				url: ''
			},
			// 用户信息
			userInfo: null,
			isLoggedIn: false,
			userId: 1,
			// 内容详情与互动状态（content.php 详情 + toggle 接口）
			detail: null,
			liked: false,
			collected: false,
			following: false,
			likes: 0,
			myUid: 0,

		};
	},
	computed: {
		videoUrl() {
			return this.cardData.video_url || '';
		},
		imageUrl() {
				// 尝试多个字段获取图片URL，适配后端返回的数据结构
				let url = this.cardData.image_url || this.cardData.url || this.cardData.image || this.cardData.cover;
				
				// 如果是测试图片URL，移除size参数获取原图
				if (url && url.includes('text_to_image')) {
					// 移除image_size参数
					url = url.replace(/&image_size=[^&]+/, '');
					url = url.replace(/\?image_size=[^&]+/, '?');
					if (url.endsWith('?')) {
						url = url.slice(0, -1);
					}
				}
				
				return url || '/static/img/default-cover.png';
			}
		},
	onLoad(options) {
		this._stayStart = Date.now();
		if (options && options.id) this.reportBehavior('page_view', 0, Number(options.id));
		// 加载用户信息
		this.loadUserInfo();
		
		// 尝试多种方式获取事件通道
		let eventChannel = null;
		try {
			// uni-app 标准方式
			eventChannel = uni.getOpenerEventChannel();
		} catch (e) {
			try {
				// Vue 3 方式
				eventChannel = this.getOpenerEventChannel();
			} catch (e1) {
				try {
					// 兼容 Vue 2 方式
					eventChannel = this.$scope.eventChannel;
				} catch (e2) {
				}
			}
		}
		
		// 优先：query 参数直接带图片数据（首页瀑布流/推荐流跳转）
		if (options && options.image_url) {
			this.cardData = {
				id: Number(options.id) || 0,
				title: decodeURIComponent(options.title || ''),
				image_url: decodeURIComponent(options.image_url),
				video_url: options.video_url ? decodeURIComponent(options.video_url) : ''
			};
		} else if (eventChannel) {
			eventChannel.on('setCard', (data) => {
				this.cardData = data;
			});
		} else {
			// 使用默认数据，确保页面能显示
			this.cardData = {
				id: 1,
				title: '默认图片',
				cover: 'https://trae-api-cn.mchost.guru/api/ide/v1/text_to_image?prompt=beautiful%20landscape%20photography&image_size=square'
			};
		}
		// 拉内容详情（点赞数/来源/时间/作者，用于互动条）
		this.fetchDetail();
	},
	onUnload() { this.reportStay(); },
	onHide() { this.reportStay(); },
	methods: {
		reportBehavior(type, duration, contentId) {
			const token = uni.getStorageSync('token');
			if (!token) return;
			uni.request({
				url: apiConfig.baseUrl + 'user_behavior.php?token=' + token,
				method: 'POST',
				data: { type: type, content_id: contentId || 0, duration: duration || 0 },
				header: { 'Content-Type': 'application/json' },
				fail: () => {}
			});
		},
		reportStay() {
			if (this._stayReported) return;
			this._stayReported = true;
			const sec = Math.round((Date.now() - (this._stayStart || Date.now())) / 1000);
			const id = (this.cardData && this.cardData.id) || 0;
			if (sec >= 2 && id) this.reportBehavior('page_stay', sec, id);
		},
		onImageLoad() {
		},
		onImageError(e) {
		},
		// 加载用户信息
		loadUserInfo() {
			const userInfo = uni.getStorageSync('userInfo');
			const isLoggedIn = uni.getStorageSync('isLoggedIn');
			
			if (isLoggedIn && userInfo) {
				this.isLoggedIn = true;
				this.userInfo = userInfo;
				this.userId = userInfo.id || 1;
				this.myUid = userInfo.id || 0;
			} else {
				this.isLoggedIn = false;
				this.userInfo = null;
				this.userId = 1;
			}
		},
		// 长按图片
		longPressImage() {
			uni.showActionSheet({
				itemList: ['收藏图片', '保存图片'],
				success: (res) => {
					if (res.tapIndex === 0) {
						// 收藏图片
						this.collectImage();
					} else if (res.tapIndex === 1) {
						// 保存图片
						this.saveImage();
					}
				},
				fail: (err) => {
				}
			});
		},
		// 收藏图片
		collectImage() {
			if (!this.cardData.id) {
				uni.showToast({
					title: '图片信息错误',
					icon: 'none'
				});
				return;
			}
			
			uni.request({
				url: apiConfig.getUrl('add_collection.php'),
				method: 'POST',
				header: {
				'Content-Type': 'application/json'
				},
				data: {
					user_id: this.userId,
					image_id: this.cardData.id
				},
				success: (res) => {
					try {
						const result = res.data;
						if (result.code === 200) {
							uni.showToast({
								title: '收藏成功',
								icon: 'success'
							});
						} else {
							uni.showToast({
								title: result.message || '收藏失败',
								icon: 'none'
							});
						}
					} catch (error) {
						uni.showToast({
							title: '收藏失败，请重试',
							icon: 'none'
						});
					}
				},
				fail: (err) => {
					uni.showToast({
						title: '网络错误，请检查连接',
						icon: 'none'
					});
				}
			});
		},

		// ===== 内容详情与互动（content.php / content_likes / content_collections / follows） =====
		apiPost(endpoint, data) {
			return new Promise((resolve, reject) => {
				uni.request({
					url: apiConfig.baseUrl + endpoint,
					method: 'POST',
					header: { 'Content-Type': 'application/json', 'Authorization': 'Bearer ' + (uni.getStorageSync('token') || '') },
					data,
					success: (r) => {
						let d = r.data;
						if (typeof d === 'string') { try { d = JSON.parse(d); } catch (e) { d = null; } }
						resolve(d || { code: -1, message: '请求失败' });
					},
					fail: () => reject(new Error('network'))
				});
			});
		},
		fetchDetail() {
			const id = (this.cardData && this.cardData.id) || 0;
			if (!id) return;
			uni.request({
				url: apiConfig.baseUrl + 'content.php',
				method: 'GET',
				data: { id },
				success: (r) => {
					let d = r.data;
					if (typeof d === 'string') { try { d = JSON.parse(d); } catch (e) { d = null; } }
					if (d && d.code === 200 && d.data) {
						this.detail = d.data;
						this.likes = d.data.likes || 0;
						if (!this.cardData.title && d.data.title) this.cardData.title = d.data.title;
						if (!this.cardData.image_url) {
							const img = d.data.image_url || (Array.isArray(d.data.images) && d.data.images[0]) || '';
							if (img) this.cardData.image_url = img;
						}
						if (!this.cardData.video_url && d.data.video_url) this.cardData.video_url = d.data.video_url;
					}
				},
				fail: () => {}
			});
		},
		requireLogin() {
			if (uni.getStorageSync('token')) return true;
			uni.navigateTo({ url: '/pages/auth/login' });
			return false;
		},
		async toggleLike() {
			if (!this.requireLogin()) return;
			try {
				const r = await this.apiPost('content_likes.php', { content_id: this.detail.id });
				if (r.code === 200) {
					const now = !!(r.data && r.data.liked);
					if (now !== this.liked) this.likes = Math.max(0, this.likes + (now ? 1 : -1));
					this.liked = now;
				} else {
					uni.showToast({ title: r.message || '操作失败', icon: 'none' });
				}
			} catch (e) { uni.showToast({ title: '网络异常', icon: 'none' }); }
		},
		async toggleCollect() {
			if (!this.requireLogin()) return;
			try {
				const r = await this.apiPost('content_collections.php', { content_id: this.detail.id });
				if (r.code === 200) {
					this.collected = !!(r.data && r.data.collected);
					uni.showToast({ title: this.collected ? '已收藏' : '已取消收藏', icon: 'none' });
				} else {
					uni.showToast({ title: r.message || '操作失败', icon: 'none' });
				}
			} catch (e) { uni.showToast({ title: '网络异常', icon: 'none' }); }
		},
		async toggleFollow() {
			if (!this.requireLogin()) return;
			const uid = this.detail && this.detail.user_id;
			if (!uid) return;
			try {
				const r = await this.apiPost('follows.php', { following_id: uid });
				if (r.code === 200) {
					this.following = !!(r.data && r.data.following);
					behavior.followToggle(uid, this.following ? 'follow' : 'unfollow');
				} else {
					uni.showToast({ title: r.message || '操作失败', icon: 'none' });
				}
			} catch (e) { uni.showToast({ title: '网络异常', icon: 'none' }); }
		},
		reportContentFn() {
			if (!this.detail || !this.detail.id) return;
			reportApi.showReportFlow('content', this.detail.id, '这条内容').catch(() => {});
		},

		// 保存图片到本地
		saveImage() {
			uni.showLoading({
				title: '保存中...'
			});
			
			uni.downloadFile({
				url: this.imageUrl,
				success: (downloadRes) => {
					if (downloadRes.statusCode === 200) {
						uni.saveImageToPhotosAlbum({
							filePath: downloadRes.tempFilePath,
							success: () => {
								uni.hideLoading();
								uni.showToast({
									title: '保存成功',
									icon: 'success'
								});
							},
							fail: (err) => {
								uni.hideLoading();
								uni.showToast({
									title: '保存失败',
									icon: 'none'
								});
							}
						});
					} else {
						uni.hideLoading();
						uni.showToast({
							title: '下载失败',
							icon: 'none'
						});
					}
				},
				fail: (err) => {
					uni.hideLoading();
					uni.showToast({
						title: '网络错误',
						icon: 'none'
					});
				}
			});
		}
	}
};
</script>

<style lang="scss" scoped>
.content {
	width: 100%;
	height: 100vh;
	background-color: #000000;
	display: flex;
	flex-direction: column;
	overflow: hidden;
}

	.status-bar {
		background-color: var(--bg-color);
	}

	.nav-bar {
		display: flex;
		align-items: center;
		justify-content: space-between;
		height: 44px;
		background-color: var(--bg-color);
		padding: 0 15px;
		border-bottom: 1px solid var(--border-color);
		z-index: 10;
		box-shadow: 0 2px 8px rgba(0, 0, 0, 0.1);
	}

.nav-back {
	width: 72upx;
	height: 72upx;
	display: flex;
	align-items: center;
	justify-content: center;
}

.back-icon {
	width: 48upx;
	height: 48upx;
}

.nav-title {
	flex: 1;
	text-align: center;
	font-size: 18px;
	font-weight: bold;
	color: #303132;
}

.nav-placeholder {
	width: 30px;
}

.image-container {
	flex: 1;
	display: flex;
	align-items: center;
	justify-content: center;
	padding: 0;
	background-color: #000000;
	margin: 0;
	border-radius: 0;
	box-shadow: none;
}

.image-container image {
		width: 100%;
		height: 100%;
		object-fit: contain;
	}

/* 内容信息与互动条 */
.detail-box {
	flex-shrink: 0;
	background: #111111;
	padding: 20upx 28upx 28upx;
	color: #ffffff;
}
.d-title { display: block; font-size: 30upx; font-weight: 600; color: #ffffff; line-height: 1.4; margin-bottom: 8upx; }
.d-content { display: block; font-size: 26upx; color: #d0d0d0; line-height: 1.5; margin-bottom: 10upx; }
.d-meta { display: flex; align-items: center; gap: 12upx; margin-bottom: 16upx; }
.d-src { font-size: 22upx; color: #9fc1ff; background: rgba(27,68,166,0.5); padding: 2upx 10upx; border-radius: 8upx; }
.d-time { font-size: 22upx; color: #8a8a8a; }
.d-actions { display: flex; align-items: center; justify-content: space-between; }
.act { display: flex; align-items: center; gap: 6upx; padding: 10upx 24upx; border-radius: 32upx; background: rgba(255,255,255,0.08); font-size: 24upx; color: #e0e0e0; }
.act.on { background: rgba(27,68,166,0.9); color: #ffffff; }
.act-icon { font-size: 26upx; }

</style>
