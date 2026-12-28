<template>
	<view class="content">
		<view class="status-bar" :style="{ height: statusBarHeight + 'px' }"></view>
		<view class="nav-bar">
			<view class="nav-back" @click="goBack"><text class="back-arrow">‹</text></view>
			<text class="nav-title">发布图文</text>
			<view class="nav-placeholder"></view>
		</view>

		<scroll-view class="body" scroll-y="true" show-scrollbar="false">
			<view class="form-card">
				<input class="title-input" v-model="title" maxlength="40" placeholder="标题（选填，最多 40 字）" placeholder-class="ph" />
				<textarea class="content-input" v-model="content" maxlength="1000" placeholder="说点什么…（1-1000 字）" placeholder-class="ph" auto-height="true" />
				<view class="count-row"><text class="count">{{ content.length }}/1000</text></view>

				<view class="img-grid">
					<view class="img-cell" v-for="(img, idx) in images" :key="img">
						<image class="img-thumb" :src="img" mode="aspectFill" @click="preview(idx)"></image>
						<view class="img-del" @click.stop="removeImage(idx)"><text>×</text></view>
					</view>
					<view class="img-add" v-if="images.length < 9" @click="chooseImages">
						<text class="img-add-plus">＋</text>
						<text class="img-add-txt">{{ images.length }}/9</text>
					</view>
				</view>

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
			title: '',
			content: '',
			images: [],
			tagsText: '',
			submitting: false,
			error: ''
		};
	},
	computed: {
		tags() {
			return (this.tagsText || '').split(/[,，\s]+/).map(t => t.trim()).filter(Boolean).slice(0, 3);
		},
		canSubmit() {
			return this.content.trim().length >= 1 && this.images.length >= 1 && this.images.length <= 9;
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
		chooseImages() {
			uni.chooseImage({
				count: 9 - this.images.length,
				sizeType: ['compressed'],
				sourceType: ['album', 'camera'],
				success: (res) => {
					// #ifdef H5
					const files = res.tempFiles || [];
					const ok = files.filter(f => !f.size || f.size <= 20 * 1024 * 1024);
					if (ok.length !== files.length) uni.showToast({ title: '单张图片不能超过 20MB', icon: 'none' });
					this.uploadPaths((res.tempFilePaths || []).slice(0, ok.length));
					// #endif
					// #ifndef H5
					this.uploadPaths(res.tempFilePaths || []);
					// #endif
				}
			});
		},
		async uploadPaths(paths) {
			if (!paths || !paths.length) return;
			uni.showLoading({ title: '上传中...' });
			try {
				for (const p of paths) {
					if (this.images.length >= 9) break;
					const r = await new Promise((resolve, reject) => {
						uni.uploadFile({
							url: apiConfig.baseUrl + 'upload.php',
							filePath: p,
							name: 'file',
							success: (res) => {
								try { resolve(JSON.parse(res.data)); } catch (e) { reject(e); }
							},
							fail: () => reject(new Error('upload fail'))
						});
					});
					if (r && r.code === 200 && r.data && r.data.url) {
						this.images.push(r.data.url);
					} else {
						uni.showToast({ title: (r && r.message) || '图片上传失败', icon: 'none' });
					}
				}
			} catch (e) {
				uni.showToast({ title: '图片上传失败', icon: 'none' });
			} finally {
				uni.hideLoading();
			}
		},
		removeImage(idx) {
			this.images.splice(idx, 1);
		},
		preview(idx) {
			uni.previewImage({ urls: this.images, current: this.images[idx] });
		},
		async submit() {
			if (this.submitting) return;
			this.error = '';
			const content = (this.content || '').trim();
			if (!content || content.length > 1000) {
				this.error = '内容需 1-1000 字';
				return;
			}
			if (this.title.length > 40) {
				this.error = '标题最多 40 字';
				return;
			}
			if (this.images.length < 1 || this.images.length > 9) {
				this.error = '图片需 1-9 张';
				return;
			}
			if (!uni.getStorageSync('token')) {
				uni.navigateTo({ url: '/pages/auth/login' });
				return;
			}
			this.submitting = true;
			try {
				const res = await new Promise((resolve, reject) => {
					uni.request({
						url: apiConfig.baseUrl + 'content.php',
						method: 'POST',
						header: {
							'Content-Type': 'application/json',
							'Authorization': 'Bearer ' + (uni.getStorageSync('token') || '')
						},
						data: {
							type: 'image',
							title: this.title.trim(),
							content,
							images: this.images,
							tags: this.tags,
							category: 'photography'
						},
						success: (r) => {
							let d = r.data;
							if (typeof d === 'string') { try { d = JSON.parse(d); } catch (e) { d = null; } }
							resolve(d);
						},
						fail: () => reject(new Error('network'))
					});
				});
				if (res && (res.code === 201 || res.code === 200)) {
					const newId = res.data && res.data.id;
					behavior.postPublish(newId, this.images.length);
					uni.showToast({ title: '已提交，审核通过后展示', icon: 'none' });
					this.title = '';
					this.content = '';
					this.images = [];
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
.title-input { font-size: 30upx; font-weight: 600; color: #303132; padding: 12upx 0; border-bottom: 1px solid #f0f0f0; }
.content-input { width: 100%; min-height: 200upx; font-size: 28upx; color: #303132; padding: 16upx 0; line-height: 1.6; box-sizing: border-box; }
.ph { color: #c0c4cc; font-weight: normal; }
.count-row { display: flex; justify-content: flex-end; }
.count { font-size: 22upx; color: #c0c4cc; }
.img-grid { display: flex; flex-wrap: wrap; margin-top: 12upx; }
.img-cell { position: relative; width: 180upx; height: 180upx; margin: 0 12upx 12upx 0; }
.img-thumb { width: 180upx; height: 180upx; border-radius: 12upx; }
.img-del { position: absolute; top: -10upx; right: -10upx; width: 40upx; height: 40upx; border-radius: 50%; background: rgba(0,0,0,0.6); display: flex; align-items: center; justify-content: center; color: #ffffff; font-size: 26upx; }
.img-add { width: 180upx; height: 180upx; border-radius: 12upx; border: 1px dashed #c0c4cc; display: flex; flex-direction: column; align-items: center; justify-content: center; margin: 0 12upx 12upx 0; }
.img-add-plus { font-size: 48upx; color: #909398; line-height: 1; }
.img-add-txt { font-size: 22upx; color: #909398; }
.tags-input { font-size: 26upx; color: #303132; padding: 16upx 0; border-top: 1px solid #f0f0f0; }
.err-tip { margin: 8upx 0; font-size: 24upx; color: #e64340; }
.submit-btn { margin-top: 24upx; background: #1b44a6; color: #ffffff; font-size: 30upx; border-radius: 40upx; line-height: 2.2; border: none; }
.submit-btn.disabled { opacity: 0.5; }
</style>
