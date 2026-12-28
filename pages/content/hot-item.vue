<template>
	<view class="hi-page">
		<view class="status-bar" :style="{ height: statusBarHeight + 'px' }"></view>
		<view class="hi-nav">
			<view class="nav-back" @click="goBack"><text class="back-arrow">‹</text></view>
			<text class="nav-title">热榜条目</text>
			<view class="nav-placeholder"></view>
		</view>

		<scroll-view class="hi-body" scroll-y="true" show-scrollbar="false" :scroll-top="scrollTop">
			<!-- 加载骨架 -->
			<view class="hi-skeleton" v-if="loading">
				<view class="sk-row">
					<view class="sk-chip"></view>
					<view class="sk-chip short"></view>
				</view>
				<view class="sk-title"></view>
				<view class="sk-title w70"></view>
				<view class="sk-img"></view>
				<view class="sk-line"></view>
				<view class="sk-line"></view>
				<view class="sk-line w80"></view>
				<view class="sk-line w60"></view>
			</view>

			<!-- 失败 / 未整理 -->
			<view class="hi-state" v-else-if="state === 'fail' || state === 'notfound'">
				<text class="hi-state-title">{{ state === 'fail' ? '加载失败' : '这条还没有整理好' }}</text>
				<text class="hi-state-sub">{{ state === 'fail' ? '请检查网络后重试' : '该条热榜内容还在整理中，可以先看原文' }}</text>
				<view class="hi-btn primary" @click="reload">重新加载</view>
				<view class="hi-btn" v-if="sourceUrl" @click="openOrigin">查看原文</view>
				<text class="hi-link" @click="searchSite">站内搜索这条</text>
			</view>

			<!-- 正常 -->
			<block v-else>
				<view class="hi-head">
					<view class="hi-chips">
						<view class="hi-chip"><view class="hi-dot" :style="{ background: srcColor }"></view><text>{{ source || '来源' }}</text></view>
						<view class="hi-chip"><text>热榜 第 {{ itemNo }} 位</text></view>
					</view>
					<text class="hi-hot" v-if="hot">{{ hot }}</text>
				</view>

				<text class="hi-title">{{ title || '无标题' }}</text>

				<view class="hi-image-wrap" v-if="imageUrl">
					<image class="hi-image" :src="imageUrl" mode="aspectFill"></image>
				</view>

				<!-- 正文（readability 抽取，OpenAPI v1.0.7）；没有正文时回退摘要 -->
				<view class="hi-content" v-if="safeContent">
					<view class="hi-html" v-html="safeContent"></view>
					<text class="hi-note">内容由公开信息整理，完整内容请以原文为准</text>
				</view>
				<view class="hi-summary" v-else-if="summary">
					<text class="hi-summary-text">{{ summary }}</text>
					<text class="hi-note">摘要由公开信息整理，完整内容请以原文为准</text>
				</view>
				<view class="hi-summary" v-else>
					<text class="hi-summary-text">{{ summaryText }}</text>
				</view>

				<view class="hi-actions">
					<view class="hi-btn primary" @click="openOrigin">{{ isWeibo ? '在浏览器打开原文' : '查看原文 ›' }}</view>
					<text class="hi-link" v-if="isWeibo || !sourceUrl" @click="searchSite">站内搜索这条</text>
				</view>

				<!-- 同榜其他条目 -->
				<view class="hi-others" v-if="others.length">
					<view class="hi-others-head">
						<text class="hi-others-title">{{ source }}热榜 · 其他条目</text>
						<text class="hi-others-count">共 {{ total }} 条</text>
					</view>
					<view class="hi-other" v-for="(o, i) in others" :key="o.item_no" @click="switchItem(o)">
						<text class="hi-other-no">{{ i + 1 }}</text>
						<text class="hi-other-title">{{ o.title }}</text>
						<text class="hi-other-hot" v-if="o.hot">{{ o.hot }}</text>
					</view>
				</view>

				<view class="hi-footer">
					<text class="hi-foot-line">内容由公开信息整理，以原文为准 · 更新于 {{ fetchedAt }}</text>
					<text class="hi-foot-line">— 已经到底了 —</text>
				</view>
			</block>
		</scroll-view>
	</view>
</template>

<script>
import apiConfig from '../../utils/api.js';
import DOMPurify from 'dompurify';

export default {
	data() {
		return {
			statusBarHeight: 0,
			scrollTop: 0,
			loading: true,
			state: 'ok',
			articleId: 0,
			itemNo: 0,
			hot: '',
			source: '',
			title: '',
			summary: '',
			content: '',
			imageUrl: '',
			sourceUrl: '',
			fetchedAt: '',
			items: [],
			total: 0
		};
	},
	computed: {
		isWeibo() {
			return (this.source || '').indexOf('微博') >= 0;
		},
		srcColor() {
			const c = this.source || '';
			if (c.indexOf('微博') >= 0) return '#E8552D';
			if (c.indexOf('头条') >= 0) return '#D93B3B';
			if (c.indexOf('知乎') >= 0) return '#1B66F0';
			if (c.indexOf('小红书') >= 0) return '#FF2E4D';
			if (/hacker|黑客/i.test(c)) return '#FF6600';
			if (c.indexOf('AI') >= 0) return '#6B4EFF';
			if (c.indexOf('运营') >= 0) return '#128A4A';
			if (c.indexOf('公告') >= 0) return '#1B44A6';
			return '#9AA1AB';
		},
		summaryText() {
			return '这条暂时没有摘要，点下方查看原文';
		},
		safeContent() {
			let h = this.content || '';
			if (!h) return '';
			h = String(h)
				.replace(/<script[\s\S]*?<\/script>/gi, '')
				.replace(/<style[\s\S]*?<\/style>/gi, '')
				.replace(/<iframe[\s\S]*?<\/iframe>/gi, '');
			try {
				h = DOMPurify.sanitize(h, {
					ALLOWED_TAGS: ['p', 'br', 'h1', 'h2', 'h3', 'h4', 'strong', 'em', 'b', 'i', 'u', 's', 'span', 'div', 'a', 'img', 'ul', 'ol', 'li', 'blockquote', 'code', 'pre', 'table', 'thead', 'tbody', 'tr', 'th', 'td', 'figure', 'figcaption', 'hr', 'sub', 'sup'],
					ALLOWED_ATTR: ['src', 'alt', 'href', 'class', 'colspan', 'rowspan', 'target', 'rel', 'loading']
				});
			} catch (e) { /* keep regex-cleaned */ }
			h = h.replace(/<img /gi, '<img class="hi-img" loading="lazy" ');
			h = h.replace(/<a\b([^>]*)>/gi, (m, attrs) => {
				if (/\brel\s*=/.test(attrs)) attrs = attrs.replace(/\brel\s*=\s*("[^"]*"|'[^']*')/i, 'rel="nofollow noopener"');
				else attrs += ' rel="nofollow noopener"';
				if (!/\btarget\s*=/.test(attrs)) attrs += ' target="_blank"';
				return '<a' + attrs + '>';
			});
			return h;
		},
		others() {
			return (this.items || []).filter(it => String(it.item_no) !== String(this.itemNo)).slice(0, 5);
		}
	},
	onLoad(options) {
		const info = uni.getSystemInfoSync();
		this.statusBarHeight = info.statusBarHeight || 0;
		this.articleId = Number(options.article_id || 0);
		this.itemNo = Number(options.no || options.item_no || 0);
		this.hot = decodeURIComponent(options.hot || '');
		this.source = decodeURIComponent(options.source || '');
		this.loadList();
		this.loadItem();
	},
	watch: {
		safeContent() {
			this.$nextTick(this.bindImagePreview);
		}
	},
	methods: {
		bindImagePreview() {
			try {
				if (typeof document === 'undefined') return;
				const root = document.querySelector('.hi-html');
				if (!root || root._imgPreviewBound) return;
				root._imgPreviewBound = true;
				root.addEventListener('click', (e) => {
					let el = e.target;
					while (el && el !== root && el.tagName !== 'IMG') el = el.parentNode;
					if (!el || el.tagName !== 'IMG') return;
					const imgs = Array.prototype.slice.call(root.querySelectorAll('img')).map(x => x.src).filter(Boolean);
					if (!imgs.length) return;
					let idx = imgs.indexOf(el.src);
					if (idx < 0) idx = 0;
					uni.previewImage({ urls: imgs, current: imgs[idx] });
				});
			} catch (err) { /* silent */ }
		},
		goBack() {
			const pages = getCurrentPages();
			if (pages && pages.length > 1) uni.navigateBack({ delta: 1 });
			else uni.switchTab({ url: '/pages/tabbar/tabbar-3/tabbar-3' });
		},
		reload() {
			this.loading = true;
			this.state = 'ok';
			this.loadItem();
			if (!this.items.length) this.loadList();
		},
		loadItem() {
			if (!this.articleId || !this.itemNo) { this.loading = false; this.state = 'notfound'; return; }
			uni.request({
				url: apiConfig.baseUrl + 'hot_item.php',
				method: 'GET',
				data: { article_id: this.articleId, item_no: this.itemNo },
				success: (res) => {
					let r = res.data;
					if (typeof r === 'string') { try { r = JSON.parse(r); } catch (e) { r = null; } }
					if (r && r.code === 200 && r.data) {
						const d = r.data;
						this.source = d.source || this.source;
						this.title = d.title || '';
						this.summary = d.summary || '';
						this.content = d.content || '';
						this.imageUrl = d.image_url || '';
						this.sourceUrl = d.source_url || '';
						this.fetchedAt = (d.fetched_at || '').substring(0, 16);
						this.state = 'ok';
					} else if (r && r.code === 404) {
						this.state = 'notfound';
						this.loadListFill();
					} else {
						this.state = 'fail';
					}
				},
				fail: () => { this.state = 'fail'; },
				complete: () => { this.loading = false; }
			});
		},
		loadList() {
			if (!this.articleId) return;
			uni.request({
				url: apiConfig.baseUrl + 'hot_item.php',
				method: 'GET',
				data: { article_id: this.articleId },
				success: (res) => {
					let r = res.data;
					if (typeof r === 'string') { try { r = JSON.parse(r); } catch (e) { r = null; } }
					if (r && r.code === 200 && r.data) {
						this.items = r.data.items || [];
						this.total = r.data.total || this.items.length;
						if (!this.source) this.source = r.data.source || '';
						this.fetchedAt = this.fetchedAt || (r.data.fetched_at || '').substring(0, 16);
					}
				}
			});
		},
		loadListFill() {
			// 未整理时，从列表里拿这条的 title/source_url 供「查看原文」
			if (this.items.length) {
				const it = this.items.find(x => String(x.item_no) === String(this.itemNo));
				if (it) {
					this.title = it.title || '';
					this.sourceUrl = it.source_url || '';
					if (!this.source && it.source) this.source = it.source;
				}
			}
		},
		switchItem(o) {
			this.itemNo = Number(o.item_no);
			this.hot = o.hot || '';
			this.title = o.title || '';
			this.summary = '';
			this.content = '';
			this.imageUrl = '';
			this.sourceUrl = o.source_url || '';
			this.scrollTop = 0;
			this.loading = true;
			this.state = 'ok';
			this.loadItem();
		},
		openOrigin() {
			if (!this.sourceUrl) { this.searchSite(); return; }
			if (this.isWeibo) {
				this.openBrowser();
				return;
			}
			// #ifdef H5
			window.open(this.sourceUrl, '_blank');
			// #endif
			// #ifndef H5
			uni.navigateTo({ url: '/pages/info/webview?url=' + encodeURIComponent(this.sourceUrl) + '&title=' + encodeURIComponent((this.source || '原文') + ' · 原文') });
			// #endif
		},
		openBrowser() {
			if (!this.sourceUrl) return;
			// #ifdef APP-PLUS
			try { plus.runtime.openURL(this.sourceUrl); return; } catch (e) {}
			// #endif
			// #ifdef H5
			window.open(this.sourceUrl, '_blank');
			// #endif
		},
		searchSite() {
			const kw = (this.title || this.summary || '').slice(0, 50);
			uni.setStorageSync('discover_search', { keyword: kw, source: this.source || '' });
			uni.switchTab({ url: '/pages/tabbar/tabbar-3/tabbar-3' });
		}
	}
};
</script>

<style scoped>
.hi-page { height: 100vh; background: #ffffff; display: flex; flex-direction: column; overflow: hidden; }
.status-bar { width: 100%; background: #ffffff; flex-shrink: 0; }
.hi-nav { display: flex; align-items: center; justify-content: space-between; height: 88upx; padding: 0 24upx; border-bottom: 1upx solid #F0F2F5; flex-shrink: 0; }
.nav-back { width: 64upx; height: 64upx; display: flex; align-items: center; justify-content: center; }
.back-arrow { font-size: 40upx; color: #14161A; }
.nav-title { font-size: 30upx; font-weight: 600; color: #14161A; }
.nav-placeholder { width: 64upx; }
.hi-body { flex: 1; min-height: 0; }
.hi-head { display: flex; align-items: center; justify-content: space-between; padding: 32upx 32upx 24upx; }
.hi-chips { display: flex; align-items: center; gap: 12upx; }
.hi-chip { display: flex; align-items: center; gap: 8upx; height: 44upx; padding: 0 16upx; border-radius: 12upx; background: #F4F5F7; font-size: 24upx; color: #2B3038; }
.hi-dot { width: 12upx; height: 12upx; border-radius: 50%; }
.hi-hot { font-size: 24upx; color: #9AA1AB; }
.hi-title { display: block; padding: 0 32upx; font-size: 44upx; font-weight: 700; line-height: 1.38; color: #14161A; }
.hi-image-wrap { position: relative; width: calc(100% - 64upx); height: 386upx; margin: 28upx 32upx 0; border-radius: 16upx; overflow: hidden; background: #EEF0F4; }
.hi-image { position: absolute; left: 0; top: 0; width: 100%; height: 100%; }
.hi-content { padding: 24upx 32upx 0; }
.hi-html { font-size: 32upx; line-height: 1.85; color: #2B3038; word-break: break-word; }
.hi-html :deep(p) { margin: 0 0 24upx; font-size: 32upx; line-height: 1.85; }
.hi-html :deep(h1) { font-size: 40upx; font-weight: 700; color: #14161A; margin: 36upx 0 16upx; }
.hi-html :deep(h2) { font-size: 36upx; font-weight: 700; color: #14161A; margin: 32upx 0 14upx; }
.hi-html :deep(h3) { font-size: 32upx; font-weight: 600; color: #1A1D21; margin: 28upx 0 12upx; }
.hi-html :deep(img), .hi-html :deep(.hi-img) { display: block; width: 100%; height: auto; border-radius: 16upx; margin: 16upx 0 24upx; }
.hi-html :deep(a) { color: #1B44A6; text-decoration: underline; }
.hi-html :deep(ul), .hi-html :deep(ol) { padding-left: 40upx; margin: 16upx 0 24upx; }
.hi-html :deep(li) { font-size: 32upx; line-height: 1.85; margin-bottom: 8upx; }
.hi-html :deep(blockquote) { margin: 24upx 0; padding: 20upx 24upx; background: #F7F8FA; border-left: 6upx solid #1B44A6; color: #4A5568; font-size: 28upx; }
.hi-html :deep(pre) { background: #1e293b; color: #e2e8f0; padding: 24upx; border-radius: 12upx; font-size: 24upx; overflow-x: auto; }
.hi-html :deep(figcaption) { font-size: 24upx; color: #9AA1AB; text-align: center; margin-bottom: 20upx; }
.hi-content .hi-note { display: block; margin-top: 12upx; font-size: 24upx; color: #9AA1AB; }
.hi-summary { padding: 24upx 32upx 0; }
.hi-summary-text { display: block; font-size: 32upx; line-height: 1.85; color: #2B3038; }
.hi-note { display: block; margin-top: 12upx; font-size: 24upx; color: #9AA1AB; }
.hi-actions { padding: 36upx 32upx 8upx; display: flex; flex-direction: column; align-items: center; gap: 20upx; }
.hi-btn { width: 100%; height: 92upx; border-radius: 46upx; display: flex; align-items: center; justify-content: center; font-size: 30upx; font-weight: 600; background: #F4F5F7; color: #2B3038; }
.hi-btn.primary { background: #1B44A6; color: #ffffff; }
.hi-link { font-size: 26upx; color: #1B44A6; }
.hi-others { margin-top: 32upx; border-top: 16upx solid #F5F6F8; padding: 28upx 32upx 8upx; }
.hi-others-head { display: flex; align-items: center; justify-content: space-between; margin-bottom: 8upx; }
.hi-others-title { font-size: 32upx; font-weight: 700; color: #14161A; }
.hi-others-count { font-size: 24upx; color: #9AA1AB; }
.hi-other { display: flex; align-items: center; gap: 16upx; padding: 24upx 0; border-bottom: 1upx solid #F0F2F5; }
.hi-other-no { width: 40upx; text-align: right; font-size: 30upx; font-weight: 700; color: #B8BEC7; font-variant-numeric: tabular-nums; }
.hi-other-title { flex: 1; font-size: 30upx; font-weight: 500; color: #1F2328; line-height: 1.5; }
.hi-other-hot { font-size: 24upx; color: #9AA1AB; }
.hi-footer { padding: 40upx 32upx 60upx; display: flex; flex-direction: column; align-items: center; gap: 12upx; }
.hi-foot-line { font-size: 24upx; color: #B4BAC4; text-align: center; }
.hi-state { padding: 160upx 48upx 0; display: flex; flex-direction: column; align-items: center; gap: 20upx; }
.hi-state-title { font-size: 32upx; font-weight: 600; color: #2B3038; }
.hi-state-sub { font-size: 26upx; color: #9AA1AB; margin-bottom: 16upx; text-align: center; }
.hi-state .hi-btn { width: 100%; }
.hi-skeleton { padding: 32upx; }
.sk-row { display: flex; gap: 12upx; margin-bottom: 24upx; }
.sk-chip { width: 140upx; height: 44upx; border-radius: 12upx; background: #EEF0F4; }
.sk-chip.short { width: 180upx; }
.sk-title { height: 44upx; border-radius: 12upx; background: #EEF0F4; margin-bottom: 16upx; }
.sk-title.w70 { width: 70%; }
.sk-img { width: 100%; height: 0; padding-top: 56.25%; border-radius: 16upx; background: #EEF0F4; margin: 24upx 0; }
.sk-line { height: 32upx; border-radius: 12upx; background: #EEF0F4; margin-bottom: 16upx; }
.sk-line.w80 { width: 80%; }
.sk-line.w60 { width: 60%; }
</style>
