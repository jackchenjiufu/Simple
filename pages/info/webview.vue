<template>
	<view class="wv-page">
		<!-- 2px 进度条 -->
		<view class="wv-progress" v-if="loading && !failed">
			<view class="wv-bar"></view>
		</view>

		<!-- 打不开 / 需要登录 状态页 -->
		<view class="wv-state" v-if="failed">
			<text class="wv-state-title">{{ stateTitle }}</text>
			<text class="wv-state-sub">{{ stateSub }}</text>
			<view class="wv-btn primary" @click="reload">重新加载</view>
			<view class="wv-btn" @click="openBrowser">在浏览器打开</view>
			<text class="wv-link" v-if="kw" @click="searchSite">站内搜索这条</text>
		</view>

		<web-view v-if="pageUrl && !failed" :src="pageUrl" @error="onError" @load="onLoaded"></web-view>
	</view>
</template>

<script>
export default {
	data() {
		return {
			pageUrl: '',
			navTitle: '原文',
			kw: '',
			loading: true,
			failed: false,
			stateTitle: '原文页面打不开',
			stateSub: '可能是网络问题，或原网站不允许应用内打开'
		};
	},
	onLoad(options) {
		const url = decodeURIComponent(options.url || 'about:blank');
		const title = options.title ? decodeURIComponent(options.title) : '原文';
		this.navTitle = title;
		this.kw = options.kw ? decodeURIComponent(options.kw) : (options.title ? decodeURIComponent(options.title).replace(/\s*·\s*原文$/, '') : '');
		this.pageUrl = url;
		try { uni.setNavigationBarTitle({ title }); } catch (e) {}
		// 微博登录墙域名直接判失败，给出「在浏览器打开 / 站内搜索这条」
		if (/s\.weibo\.com|passport\.weibo\.com|login\.|passport\./i.test(url)) {
			this.failed = true;
			this.loading = false;
			if (/weibo/i.test(url)) {
				this.stateTitle = '原文需要登录才能查看';
				this.stateSub = '微博等站点不支持应用内直接打开';
			}
		}
	},
	methods: {
		reload() {
			this.failed = false;
			this.loading = true;
			const u = this.pageUrl;
			this.pageUrl = '';
			this.$nextTick(() => { this.pageUrl = u; });
			// #ifdef H5
			setTimeout(() => { try { window.location.reload(); } catch (e) {} }, 60);
			// #endif
		},
		onError() {
			this.loading = false;
			this.failed = true;
			this.stateTitle = '原文页面打不开';
			this.stateSub = '可能是网络问题，或原网站不允许应用内打开';
		},
		onLoaded() {
			this.loading = false;
		},
		openBrowser() {
			if (!this.pageUrl) return;
			// #ifdef APP-PLUS
			try { plus.runtime.openURL(this.pageUrl); return; } catch (e) {}
			// #endif
			// #ifdef H5
			window.open(this.pageUrl, '_blank');
			// #endif
		},
		searchSite() {
			uni.setStorageSync('discover_search', { keyword: this.kw || '', source: '' });
			uni.switchTab({ url: '/pages/tabbar/tabbar-3/tabbar-3' });
		}
	}
};
</script>

<style scoped>
.wv-page { width: 100%; height: 100vh; background: #ffffff; display: flex; flex-direction: column; overflow: hidden; }
.wv-progress { width: 100%; height: 4upx; background: #EEF0F3; overflow: hidden; flex-shrink: 0; }
.wv-bar { width: 40%; height: 4upx; background: #1B44A6; animation: wv-slide 1.1s linear infinite; }
@keyframes wv-slide { 0% { transform: translateX(-100%); } 100% { transform: translateX(350%); } }
.wv-state { flex: 1; display: flex; flex-direction: column; align-items: center; justify-content: center; padding: 0 48upx; }
.wv-state-title { font-size: 32upx; font-weight: 600; color: #2B3038; margin-bottom: 12upx; }
.wv-state-sub { font-size: 26upx; color: #9AA1AB; margin-bottom: 32upx; text-align: center; line-height: 1.5; }
.wv-btn { width: 100%; height: 84upx; border-radius: 42upx; display: flex; align-items: center; justify-content: center; font-size: 28upx; font-weight: 600; background: #F4F5F7; color: #2B3038; margin-bottom: 16upx; }
.wv-btn.primary { background: #1B44A6; color: #ffffff; }
.wv-link { font-size: 26upx; color: #9AA1AB; text-decoration: underline; margin-top: 4upx; }
</style>
