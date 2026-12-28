<template>
	<view class="content">
		<view class="status-bar" :style="{ height: statusBarHeight + 'px' }"></view>
		<view class="nav-bar">
			<view class="nav-back" @click="goBack"><text class="back-arrow">‹</text></view>
			<text class="nav-title">发布视频</text>
			<view class="nav-placeholder"></view>
		</view>

		<scroll-view class="body" scroll-y="true" show-scrollbar="false">
			<view class="form-card">
				<!-- 视频选择 -->
				<view class="video-box" v-if="videoUrl" @click="playPreview">
					<video class="video-prev" :src="videoUrl" :poster="coverUrl || ''" controls object-fit="contain"></video>
					<view class="video-change" @click.stop="chooseVideo"><text>更换视频</text></view>
				</view>
				<view class="video-pick" v-else @click="chooseVideo">
					<text class="pick-plus">＋</text>
					<text class="pick-txt">{{ uploading ? '上传中...' : '选择视频（MP4/MOV，≤50MB，≤5 分钟）' }}</text>
				</view>

				<!-- 封面（可选） -->
				<view class="cover-row">
					<view class="cover-cell" v-if="coverUrl" @click="chooseCover">
						<image class="cover-img" :src="coverUrl" mode="aspectFill"></image>
						<text class="cover-tip">更换封面</text>
					</view>
					<view class="cover-add" v-else @click="chooseCover">
						<text class="cover-plus">＋</text>
						<text class="cover-tip">封面图（选填）</text>
					</view>
				</view>

				<input class="title-input" v-model="title" maxlength="40" placeholder="标题（选填，最多 40 字）" placeholder-class="ph" />
				<textarea class="content-input" v-model="content" maxlength="1000" placeholder="说点什么…（必填，1-1000 字）" placeholder-class="ph" />
				<input class="tags-input" v-model="tagsText" maxlength="60" placeholder="话题标签，逗号分隔，最多 3 个（选填）" placeholder-class="ph" />

				<view class="err-tip" v-if="error"><text>{{ error }}</text></view>

				<button class="submit-btn" :class="{ disabled: !canSubmit || submitting }" @click="submit">
					{{ submitting ? '发布中...' : '发布' }}
				</button>
			</view>
		</scroll-view>
	</view>
</template>

<script>
import apiConfig from '../../utils/api.js';
import behavior from '../../utils/behavior.js';

export default {
	data() {
		return {
			statusBarHeight: 0,
			videoUrl: '',
			coverUrl: '',
			title: '',
			content: '',
			tagsText: '',
			uploading: false,
			submitting: false,
			error: ''
		};
	},
	computed: {
		tags() {
			return (this.tagsText || '').split(/[,，\s]+/).map(t => t.trim()).filter(Boolean).slice(0, 3);
		},
		canSubmit() {
			return !!this.videoUrl && this.content.trim().length >= 1;
		}
	},
	onLoad() {
		const info = uni.getSystemInfoSync();
		this.statusBarHeight = info.statusBarHeight || 0;
	},
	methods: {
		goBack() {
			uni.navigateBack({ delta: 1 });
		},
		playPreview() {},
		uploadFile(filePath, label) {
			return new Promise((resolve, reject) => {
				uni.uploadFile({
					url: apiConfig.baseUrl + 'upload.php',
					filePath,
					name: 'file',
					success: (res) => {
						try {
							const d = JSON.parse(res.data);
							if (d && d.code === 200 && d.data && d.data.url) resolve(d.data.url);
							else reject(new Error((d && d.message) || (label + '上传失败')));
						} catch (e) { reject(new Error(label + '上传失败')); }
					},
					fail: () => reject(new Error('网络异常，' + label + '上传失败'))
				});
			});
		},
		chooseVideo() {
			if (this.uploading) return;
			uni.chooseVideo({
				count: 1,
				sourceType: ['album', 'camera'],
				maxDuration: 300,
				compressed: true,
				success: (res) => {
					const path = res.tempFilePath;
					if (!path) return;
					this.uploading = true;
					uni.showLoading({ title: '视频上传中...' });
					this.uploadFile(path, '视频').then((url) => {
						this.videoUrl = url;
						// 未选封面时用视频缩略图做封面
						if (!this.coverUrl && res.thumbTempFilePath) {
							this.uploadFile(res.thumbTempFilePath, '封面').then((turl) => {
								this.coverUrl = turl;
							}).catch(() => {});
						}
					}).catch((e) => {
						uni.showToast({ title: (e && e.message) || '视频上传失败', icon: 'none' });
					}).finally(() => {
						this.uploading = false;
						uni.hideLoading();
					});
				}
			});
		},
		chooseCover() {
			uni.chooseImage({
				count: 1,
				sizeType: ['compressed'],
				sourceType: ['album'],
				success: (res) => {
					const p = (res.tempFilePaths || [])[0];
					if (!p) return;
					uni.showLoading({ title: '封面上传中...' });
					this.uploadFile(p, '封面').then((url) => {
						this.coverUrl = url;
					}).catch((e) => {
						uni.showToast({ title: (e && e.message) || '封面上传失败', icon: 'none' });
					}).finally(() => uni.hideLoading());
				}
			});
		},
		async submit() {
			if (this.submitting) return;
			this.error = '';
			if (!this.videoUrl) { this.error = '请先选择视频'; return; }
			if (this.title.length > 40) { this.error = '标题最多 40 字'; return; }
			const body = (this.content || '').trim();
			if (body.length < 1 || body.length > 1000) { this.error = '内容需 1-1000 字'; return; }
			if (!uni.getStorageSync('token')) { uni.navigateTo({ url: '/pages/auth/login' }); return; }
			this.submitting = true;
			try {
				const res = await new Promise((resolve) => {
					uni.request({
						url: apiConfig.baseUrl + 'content.php',
						method: 'POST',
						header: {
							'Content-Type': 'application/json',
							'Authorization': 'Bearer ' + (uni.getStorageSync('token') || '')
						},
						data: {
							type: 'video',
							title: this.title.trim(),
							content: (this.content || '').trim(),
							image_url: this.coverUrl || '',
							video_url: this.videoUrl,
							tags: this.tags,
							category: 'video'
						},
						success: (r) => {
							let d = r.data;
							if (typeof d === 'string') { try { d = JSON.parse(d); } catch (e) { d = null; } }
							resolve(d || {});
						},
						fail: () => resolve({ code: -1, message: '网络异常' })
					});
				});
				if (res && (res.code === 201 || res.code === 200)) {
					const newId = res.data && (res.data.id || res.data.content_id);
					behavior.postPublish(newId, 0);
					uni.showToast({ title: '已提交，审核通过后展示', icon: 'none' });
					this.title = '';
					this.content = '';
					this.videoUrl = '';
					this.coverUrl = '';
					this.tagsText = '';
					setTimeout(() => uni.switchTab({ url: '/pages/tabbar/tabbar-1/tabbar-1' }), 800);
				} else if (res && res.code === 401) {
					uni.navigateTo({ url: '/pages/auth/login' });
				} else {
					this.error = (res && res.message) || '发布失败，请稍后重试';
				}
			} catch (e) {
				this.error = '网络异常，请稍后重试';
			} finally {
				this.submitting = false;
			}
		}
	}
};
</script>

<style scoped>
.content { height: 100vh; background: #f8f9fb; display: flex; flex-direction: column; overflow: hidden; }
.status-bar { width: 100%; background: #ffffff; flex-shrink: 0; }
.nav-bar { display: flex; align-items: center; justify-content: space-between; height: 88upx; background: #ffffff; border-bottom: 1px solid #f0f0f0; padding: 0 24upx; flex-shrink: 0; }
.nav-back { width: 64upx; height: 64upx; display: flex; align-items: center; justify-content: center; }
.back-arrow { font-size: 40upx; color: #303132; }
.nav-title { font-size: 30upx; font-weight: 600; color: #303132; }
.nav-placeholder { width: 64upx; }
.body { flex: 1; min-height: 0; }
.form-card { background: #ffffff; margin: 20upx; border-radius: 16upx; padding: 24upx; }
.video-pick { height: 300upx; border: 1px dashed #c0c4cc; border-radius: 16upx; display: flex; flex-direction: column; align-items: center; justify-content: center; }
.video-box { position: relative; border-radius: 16upx; overflow: hidden; background: #000; }
.video-prev { width: 100%; height: 360upx; }
.video-change { position: absolute; right: 16upx; top: 16upx; background: rgba(0,0,0,0.6); color: #fff; font-size: 22upx; padding: 6upx 18upx; border-radius: 24upx; }
.pick-plus { font-size: 48upx; color: #909398; line-height: 1; }
.pick-txt { font-size: 24upx; color: #909398; margin-top: 8upx; }
.cover-row { margin-top: 16upx; display: flex; }
.cover-add, .cover-cell { width: 200upx; height: 200upx; border-radius: 12upx; border: 1px dashed #c0c4cc; display: flex; flex-direction: column; align-items: center; justify-content: center; position: relative; overflow: hidden; }
.cover-img { width: 200upx; height: 200upx; }
.cover-cell .cover-tip { position: absolute; bottom: 0; left: 0; right: 0; text-align: center; font-size: 20upx; color: #fff; background: rgba(0,0,0,0.5); padding: 4upx 0; }
.cover-plus { font-size: 40upx; color: #909398; line-height: 1; }
.cover-tip { font-size: 20upx; color: #909398; }
.title-input { font-size: 30upx; font-weight: 600; color: #303132; padding: 16upx 0; border-bottom: 1px solid #f0f0f0; margin-top: 12upx; }
.content-input { width: 100%; min-height: 160upx; font-size: 28upx; color: #303132; padding: 16upx 0; line-height: 1.6; box-sizing: border-box; }
.ph { color: #c0c4cc; font-weight: normal; }
.tags-input { font-size: 26upx; color: #303132; padding: 16upx 0; border-top: 1px solid #f0f0f0; }
.err-tip { margin: 8upx 0; font-size: 24upx; color: #e64340; }
.submit-btn { margin-top: 24upx; background: #1b44a6; color: #ffffff; font-size: 30upx; border-radius: 40upx; line-height: 2.2; border: none; }
.submit-btn.disabled { opacity: 0.5; }
</style>
