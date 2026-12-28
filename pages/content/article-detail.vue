<template>
	<view class="page">
		<NavBar mode="back" title="文章详情" />

		<scroll-view
			class="scroll-area"
			scroll-y="true"
			show-scrollbar="false"
			:scroll-top="scrollTop"
			v-if="!articleMissing"
		>
			<!-- 封面大图 -->
			<view class="hero-section" v-if="article.image_url || article.cover">
				<image
					class="hero-image"
					:src="article.image_url || article.cover"
					mode="aspectFill"
				></image>
			</view>

			<!-- 文章头部 -->
			<view class="article-header">
				<view class="meta-line">
					<view class="src-pill" v-if="displaySource">
						<view class="src-dot" :style="{ background: srcColor }"></view>
						<text class="src-name">{{ displaySource }}</text>
					</view>
					<text class="meta-date" v-if="formatDate">{{ formatDate }}</text>
					<text class="meta-chip" v-for="(tg, ti) in headerTags" :key="ti">{{ tg }}</text>
				</view>
				<text class="article-title">{{ article.title || '无标题' }}</text>
				<text class="article-lead" v-if="articleLead">{{ articleLead }}</text>
			</view>

			<!-- 正文 -->
			<view class="article-body" id="article-body">
				<!-- 热榜榜单（原生节点，整行可点） -->
				<block v-if="hotData.items.length">
					<view class="rank-list">
						<view
							class="rank-row"
							:class="{ first: i === 0 }"
							hover-class="rank-hover"
							:hover-stay-time="80"
							v-for="(it, i) in hotData.items"
							:key="i"
							@click="openHotItem(it)"
						>
							<text class="no" :class="noClass(i)">{{ it.no }}</text>
							<view class="rank-main">
								<text class="rank-title">{{ it.title }}</text>
								<view class="rank-meta">
									<text class="hot" v-if="it.hot">{{ it.hot }}</text>
									<text class="go">{{ it.url ? '看原文 ›' : '搜一搜 ›' }}</text>
								</view>
							</view>
						</view>
					</view>
					<view class="rank-foot">共 {{ hotData.items.length }} 条 · 榜单由{{ displaySource }}实时热度生成</view>
				</block>
				<view class="section-text" v-else v-html="sanitizedContent"></view>
			</view>

			<!-- 标签 -->
			<view class="tag-section" v-if="article.tags && article.tags.length">
				<view class="section-divider">
					<text class="divider-text">话题标签</text>
				</view>
				<view class="tag-list">
					<view
						class="tag-item"
						v-for="(tag, index) in article.tags"
						:key="index"
						@click="onTagClick(tag)"
					>
						<text class="tag-icon">#</text>
						<text>{{ tag }}</text>
					</view>
				</view>
			</view>

			<!-- 同源更多 -->
			<view class="related-section" v-if="relatedList.length">
				<view class="sec-head">
					<text class="sec-title">同源更多</text>
					<text class="sec-side">来自 {{ displaySource }}</text>
				</view>
				<view class="related-item" v-for="r in relatedList" :key="r.id" @click="openRelated(r)">
					<text class="related-title">{{ r.title }}</text>
					<text class="related-date">{{ r.date || (r.created_at || '').substring(0, 10) }}</text>
				</view>
			</view>

			<!-- 评论区 -->
			<view class="comment-section">
				<view class="sec-head">
					<text class="sec-title">评论</text>
					<text class="sec-side">{{ commentTotal }} 条</text>
					<text class="comment-refresh" @click="loadComments(true)">刷新</text>
				</view>

				<!-- 评论列表 -->
				<view class="comment-list" v-if="commentList.length">
					<view
						class="comment-item"
						v-for="c in commentList"
						:key="c.id"
						:class="{ 'comment-reply': c.parent_id > 0 }"
						@click="startReply(c)"
					>
						<image class="comment-avatar" :src="getCommentAvatar(c.avatar)" mode="aspectFill" @click.stop="chatWith(c.user_id, c.nickname)"></image>
						<view class="comment-main">
							<view class="comment-head">
									<view class="comment-user">
										<text class="comment-nick">{{ c.nickname }}</text>
										<text class="comment-pin" v-if="c.is_top == 1">置顶</text>
										<text class="role-badge super" v-if="c.role === 'super_admin'">超级管理员</text>
										<text class="role-badge admin" v-if="c.role === 'admin'">管理员</text>
										<text class="role-badge editor" v-if="c.role === 'editor'">编辑</text>
										<text class="role-badge level" v-if="c.level > 0">Lv.{{ c.level }}</text>
									</view>
									<view class="comment-ops">
										<text class="comment-time">{{ c.time }}</text>
										<text class="comment-reply-btn" @click.stop="startReply(c)">回复</text>
										<text class="comment-pin-btn" v-if="isAdminUser" @click.stop="togglePin(c)">{{ c.is_top == 1 ? '取消置顶' : '置顶' }}</text>
										<text class="comment-report" v-if="!isMine(c.user_id)" @click.stop="reportComment(c)">举报</text>
										<text class="comment-del" v-if="isMine(c.user_id)" @click.stop="openDeleteSheet(c)">删除</text>
									</view>
								</view>
							<view class="comment-content">
								<text v-if="c.reply_to" class="comment-at">回复 @{{ c.reply_to }}：</text>
								<text>{{ c.content }}</text>
							</view>
						</view>
					</view>

					<!-- 加载更多 -->
					<view class="comment-more" v-if="hasMoreComments" @click="loadComments(false)">
						<text>加载更多评论</text>
					</view>
					<view class="comment-more" v-else-if="commentList.length > 3">
						<text class="comment-more-end">— 共 {{ commentTotal }} 条评论 —</text>
					</view>
				</view>

				<!-- 空状态 -->
				<view class="comment-empty" v-else-if="!commentLoading">
					<text>还没有评论，快来抢沙发～</text>
				</view>
				<view class="comment-empty" v-else>
					<text>评论加载中...</text>
				</view>
			</view>

			<!-- 底部 -->
			<view class="article-footer">
				<text class="footer-text">— 已经到底了 —</text>
				<text class="footer-report" @click="reportArticleFn">举报文章</text>
			</view>
		</scroll-view>

		<!-- 直接打开/内容缺失兜底 -->
		<view class="article-missing" v-if="articleMissing">
			<text class="missing-text">{{ missingType === 'fail' ? '加载失败，请检查网络' : '内容不存在或已下线' }}</text>
			<view class="missing-btn" v-if="missingType === 'fail'" @click="reloadArticle">重新加载</view>
			<view class="missing-btn ghost" @click="goBack">返回</view>
		</view>

		<!-- 底部评论输入栏 -->
		<view class="comment-bar" v-if="!articleMissing">
			<view class="comment-bar-inner">
				<view class="comment-input-wrap">
					<input
						class="comment-input"
						v-model="commentText"
						:placeholder="replyTarget ? '回复 @' + replyTarget.nickname + '：' : '说点什么...'"
						placeholder-class="comment-input-ph"
						:disabled="commentSending"
						:focus="commentInputFocus"
						@focus="onInputFocus"
						@blur="onInputBlur"
						confirm-type="send"
						@confirm="sendComment"
					/>
					<text class="comment-cancel" v-if="replyTarget" @click="cancelReply">取消</text>
				</view>
				<view class="comment-send" :class="{ 'comment-send-active': commentText.trim() }" @click="sendComment">
					<text>{{ commentSending ? '发送中' : '发送' }}</text>
				</view>
				</view>
			</view>

			<!-- 删除评论确认弹窗（底部弹出） -->
			<view class="sheet-mask" v-if="deleteSheetVisible" @click="closeDeleteSheet">
				<view class="sheet-panel" @click.stop>
					<view class="sheet-title">删除这条评论？</view>
					<view class="sheet-desc">删除后不可恢复，确认要删除吗？</view>
					<view class="sheet-btn sheet-danger" @click="confirmDelete">删除</view>
					<view class="sheet-btn sheet-cancel" @click="closeDeleteSheet">取消</view>
				</view>
			</view>
		</view>
</template>

<script>
import NavBar from '../../components/modules/nav-bar/nav-bar.vue';
import DOMPurify from 'dompurify';
import apiConfig from '../../utils/api.js';
import config from '../../utils/config.js';
import reportApi from '../../utils/report-api.js';
import behavior from '../../utils/behavior.js';
import { loadRoles, isBadgeRole as badgeRoleFn, badgeLabel as badgeLabelFn, badgeStyle as badgeStyleFn } from '../../utils/role-badges.js';

export default {
	components: { NavBar },
	data() {
		return {
			article: {
				title: '',
				date: '',
				tags: [],
				content: '',
				category: '',
				author_avatar: '',
				author: '',
				author_role: '',
				author_level: 0,
				created_at: '',
			},
			// ===== 评论区状态 =====
			scrollTop: 0,
			articleMissing: false,
			missingType: 'gone',
			relatedList: [],
			relatedLoading: false,
			commentList: [],
			commentTotal: 0,
			commentPage: 1,
			hasMoreComments: false,
			commentLoading: false,
			commentText: '',
			commentSending: false,
			replyTarget: null,
			myUserId: 0,
			isAdminUser: false,
			commentInputFocus: false,
			deleteSheetVisible: false,
			deleteTarget: null,
		};
	},
	computed: {
		displaySource() {
			const c = this.article.category || '';
			const tags = Array.isArray(this.article.tags) ? this.article.tags : [];
			if (!c || c === 'document') {
				if (tags[0]) return tags[0];
				if (c === 'document') return '公告';
			}
			return c || this.article.source_name || '';
		},
		sanitizedContent() {
			const hot = this.hotData;
			if (hot && hot.html) return this.purifyHtml(this.enhanceContent(hot.html));
			return this.purifyHtml(this.enhanceContent(this.mdToHtml(this.article.content)));
		},
		hotData() {
			return this.parseHotList(this.article.content);
		},
		articleLead() {
			return (this.hotData && this.hotData.lead) || '';
		},
		isWeibo() {
			return (this.displaySource || '').indexOf('微博') >= 0;
		},
		srcColor() {
			const c = this.displaySource || '';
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
		headerTags() {
			const t = this.article.tags;
			return Array.isArray(t) ? t.slice(0, 2) : [];
		},
		avatarUrl() {
			return this.article.author_avatar
				? apiConfig.getImageUrl(this.article.author_avatar)
				: apiConfig.getServerUrl(config.defaultAvatar);
		},
		formatDate() {
			const d = this.article.date || this.article.created_at || '';
			if (!d) return '';
			return d.substring(0, 10);
		},
		readingTime() {
			const text = this.article.content || '';
			const plain = text.replace(/<[^>]+>/g, '');
			const cn = (plain.match(/[一-鿿]/g) || []).length;
			const en = plain.replace(/[一-鿿]/g, '').split(/\s+/).filter(Boolean).length;
			const total = Math.ceil((cn + en) / 300);
			return Math.max(1, total);
		},
	},
	onLoad(options) {
		this._stayStart = Date.now();
		loadRoles();
		this._pendingId = options && options.id ? options.id : 0;
		this._routeArticleId = this._pendingId;
		try {
			const ec = this.getOpenerEventChannel();
			if (ec) {
				ec.on('setArticle', (data) => {
					this.applyArticle(data);
				});
			}
		} catch (e) { /* silent */ }
		// 直接打开链接（没有列表状态）时按 id 拉取；拉不到给兜底提示
		if (this._pendingId) {
			setTimeout(() => {
				if (!this.article.id && !this.article.title) this.loadArticleById();
			}, 500);
		}
	},
		onUnload() { this.reportStay(); },
		onHide() { this.reportStay(); },
		methods: {
			applyArticle(data) {
				if (!data) return;
				this.article = {
					...this.article,
					...data,
					tags: typeof data.tags === 'string'
						? data.tags.split(',').map(t => t.trim()).filter(Boolean)
						: (Array.isArray(data.tags) ? data.tags : []),
				};
				this._pendingId = 0;
				this.articleMissing = false;
				this.$nextTick(this.bindLinks);
					this.$nextTick(this.bindImagePreview);
				if (data.id) {
					this.reportBehavior('page_view', 0, data.id);
					this.checkLogin();
					this.loadComments(true);
					this.loadRelated();
				}
			},
			loadArticleById() {
				const id = this._pendingId;
				if (!id) { this.missingType = 'gone'; this.articleMissing = true; return; }
				const cats = ['微博', '头条', '知乎', '公告'];
				const PAGE = 50;
				const MAX_PAGES = 8;
				let ci = 0, offset = 0, loaded = false, netFail = 0, anyOk = false;
				const step = () => {
					if (loaded) return;
					if (ci >= cats.length) {
						this.missingType = (!anyOk && netFail > 0) ? 'fail' : 'gone';
						this.articleMissing = true;
						return;
					}
					const cat = cats[ci];
					uni.request({
						url: apiConfig.baseUrl + 'get_articles.php',
						method: 'GET',
						data: { category: cat, limit: PAGE, offset: offset },
						success: (res) => {
							try {
								const r = typeof res.data === 'string' ? JSON.parse(res.data) : res.data;
								const arr = (r && r.data && r.data.articles) || [];
								anyOk = true;
								const hit = arr.find(a => String(a.id) === String(id));
								if (hit) { loaded = true; this.applyArticle(hit); return; }
								offset += PAGE;
								if (arr.length < PAGE || offset >= PAGE * MAX_PAGES) { ci++; offset = 0; }
								step();
							} catch (e) {
								netFail++; ci++; offset = 0; step();
							}
						},
						fail: () => { netFail++; ci++; offset = 0; step(); }
					});
				};
				step();
			},
			reloadArticle() {
				this.articleMissing = false;
				this._pendingId = this._routeArticleId || this._pendingId;
				this.loadArticleById();
			},
			goBack() {
				const pages = getCurrentPages();
				if (pages && pages.length > 1) uni.navigateBack({ delta: 1 });
				else uni.switchTab({ url: '/pages/tabbar/tabbar-1/tabbar-1' });
			},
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
				const id = (this.article && this.article.id) || 0;
				if (sec >= 2 && id) this.reportBehavior('page_stay', sec, id);
			},
		// 点击用户头像 → 私聊（未登录弹窗引导；自己头像不动作）
		chatWith(userId, nickname) {
			if (!userId) {
				uni.showToast({ title: '用户信息缺失', icon: 'none' });
				return;
			}
			const myId = uni.getStorageSync('userId');
			if (!myId) {
				uni.showModal({
					title: '未登录',
					content: '登录后才能私聊，现在去登录？',
					confirmText: '去登录',
					success: (r) => {
						if (r.confirm) uni.navigateTo({ url: '/pages/auth/login' });
					}
				});
				return;
			}
			if (Number(myId) === Number(userId)) {
				uni.showToast({ title: '这是你自己', icon: 'none' });
				return;
			}
			uni.navigateTo({
				url: `/pages/chat/chat?user_id=${userId}&nickname=${encodeURIComponent(nickname || '用户')}`
			});
		},
		// 举报评论
		reportComment(c) {
			if (!uni.getStorageSync('userId')) {
				uni.showModal({
					title: '未登录',
					content: '登录后才能举报，现在去登录？',
					confirmText: '去登录',
					success: (r) => { if (r.confirm) uni.navigateTo({ url: '/pages/auth/login' }); }
				});
				return;
			}
			reportApi.showReportFlow('comment', c.id, '这条评论');
		},
		// 举报文章
		reportArticleFn() {
			if (!this.article.id) {
				uni.showToast({ title: '文章信息缺失', icon: 'none' });
				return;
			}
			if (!uni.getStorageSync('userId')) {
				uni.showModal({
					title: '未登录',
					content: '登录后才能举报，现在去登录？',
					confirmText: '去登录',
					success: (r) => { if (r.confirm) uni.navigateTo({ url: '/pages/auth/login' }); }
				});
				return;
			}
			reportApi.showReportFlow('article', this.article.id, '这篇文章');
		},
		// 角色徽章辅助（注册为实例方法，供模板调用）
		isBadgeRole(name) { return badgeRoleFn(name); },
		badgeLabel(name) { return badgeLabelFn(name); },
		badgeStyle(name) { return badgeStyleFn(name); },
		bindLinks() {
			// 在 DOM 中找到所有 <a> 链接，绑定原生 click 事件
			// uni-app 的 v-html 渲染的元素不经过 Vue 事件系统，需要用原生方式
			// 注意：document 仅 H5 平台存在，App 端无 DOM API，需条件编译隔离
			// #ifdef H5
			const container = document.querySelector('#article-body');
			if (!container) return;
			const links = container.querySelectorAll('a');
			links.forEach((el) => {
				if (el._linkBound) return;
				el._linkBound = true;
				el.addEventListener('click', (e) => {
					e.preventDefault();
					e.stopPropagation();
					const href = el.getAttribute('href') || '';
					if (!href || href.startsWith('#') || href.startsWith('javascript:')) return;
					if (href.startsWith('/')) {
						uni.navigateTo({ url: href });
					} else {
						// H5 新窗口打开，App 用系统浏览器打开
						// #ifdef H5
						window.open(href, '_blank');
						// #endif
						// #ifdef APP-PLUS
						try {
							plus.runtime.openURL(href);
						} catch (e) {
							uni.setClipboardData({ data: href, success: () => uni.showToast({ title: '链接已复制' }) });
						}
						// #endif
					}
				});
			});
			// #endif
		},
		// 热度格式化：1050000 → 105万；139300000 → 1.4亿；1216 points 原样；67万 原样
		fmtHot(raw) {
			let s = String(raw == null ? '' : raw).trim().replace(/^热度\s*/, '');
			if (!s) return '';
			if (/points/i.test(s)) return s;
			const num = parseFloat(s.replace(/,/g, ''));
			if (isNaN(num)) return s;
			const hasWan = s.indexOf('万') >= 0;
			const hasYi = s.indexOf('亿') >= 0;
			if (hasYi) return num + '亿';
			if (hasWan) return num + '万';
			if (num >= 1e8) return (num / 1e8).toFixed(1).replace(/\.0$/, '') + '亿';
			if (num >= 1e4) return Math.round(num / 1e4) + '万';
			return String(num);
		},
		// 热榜条目解析 → { lead, items, html }（细线排行榜）
		parseHotList(md) {
			const empty = { lead: '', items: [], html: '' };
			if (!md) return empty;
			const raw = String(md).replace(/\\n/g, '\n');
			const lines = raw.split(/\r?\n/);
			const items = [];
			const leadLines = [];
			let cur = null;
			const entryRe = /^\s*(?:\*\*)?\s*(\d{1,3})\s*[.、)]\s*(.+?)\s*(?:\*\*)?\s*$/;
			for (let i = 0; i < lines.length; i++) {
				const t = lines[i].trim();
				const m = t ? t.match(entryRe) : null;
				if (m) {
					if (cur) items.push(cur);
					cur = { no: m[1], title: m[2].replace(/\*\*/g, '').trim(), hot: '', url: '' };
					continue;
				}
				if (!cur) {
					if (t) leadLines.push(t.replace(/\*\*/g, '').replace(/^#+\s*/, ''));
					continue;
				}
				if (!t) continue;
				const lm = t.match(/\[([^\]]*)\]\(([^)]+)\)/);
				if (lm) {
					if (!cur.url) cur.url = lm[2].trim();
					if (!cur.hot && lm[1] && lm[1].indexOf('看原文') < 0) cur.hot = lm[1];
					continue;
				}
				const plain = t.replace(/\*\*/g, '').trim();
				if (/^https?:\/\//.test(plain)) { if (!cur.url) cur.url = plain; continue; }
				// 只认真实的「（热度 xxx）」行，其它灌水句丢弃
				const hm = plain.match(/^[（(]\s*热度\s*([^）)]+)[）)]$/);
				if (hm && !cur.hot) {
					const f = this.fmtHot(hm[1]);
					cur.hot = f ? ('热度 ' + f) : '';
				}
			}
			if (cur) items.push(cur);
			if (items.length < 3) return empty;
			const esc = (s) => String(s == null ? '' : s).replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
			const rows = items.map((it, i) => {
				const noCls = i === 0 ? 'top1' : i === 1 ? 'top2' : i === 2 ? 'top3' : 'top';
				const hot = it.hot ? `<span class="hot">${esc(it.hot)}</span>` : '';
				const go = it.url ? `<a class="go" href="${esc(it.url)}">看原文 ›</a>` : '';
				return `<li class="rank-row${i === 0 ? ' first' : ''}"><span class="no ${noCls}">${esc(it.no)}</span><div class="rank-main"><div class="rank-title">${esc(it.title)}</div><div class="rank-meta">${hot}${go}</div></div></li>`;
			}).join('');
			const src = esc(this.article.category || '来源');
			const foot = `<div class="rank-foot">共 ${items.length} 条 · 榜单由${src}实时热度生成</div>`;
			const lead = leadLines.join(' ').trim();
			return { lead, items, html: `<ul class="rank-list">${rows}</ul>${foot}` };
		},
		// Markdown → HTML（轻量转换：标题/链接/图片/加粗/斜体/行内代码/列表/引用）
		mdToHtml(md) {
			if (!md) return '';
			// 兼容字面 \n（数据以 JSON 转义形式存储）
			md = String(md).replace(/\\n/g, '\n');
			const esc = (s) => s.replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
			const inline = (s) => {
				// 图片 ![alt](url)（URL 允许空格）
				s = s.replace(/!\[([^\]]*)\]\(([^)]+)\)/g, (m, alt, u) => `<img src="${esc(u.trim())}" alt="${esc(alt)}" />`);
				// 链接 [text](url)（URL 允许空格）
				s = s.replace(/\[([^\]]+)\]\(([^)]+)\)/g, (m, t, u) => `<a href="${esc(u.trim())}">${t}</a>`);
				// 行内代码 `code`
				s = s.replace(/`([^`]+)`/g, '<code>$1</code>');
				// 加粗 **text**
				s = s.replace(/\*\*([^*]+)\*\*/g, '<strong>$1</strong>');
				// 斜体 *text*
				s = s.replace(/(^|[^*])\*([^*\n]+)\*/g, '$1<em>$2</em>');
				return s;
			};
			const lines = md.split(/\r?\n/);
			const out = [];
			let inList = null; // 'ul' | 'ol'
			const closeList = () => { if (inList) { out.push('</' + inList + '>'); inList = null; } };
			for (let line of lines) {
				const t = line.trim();
				if (!t) { closeList(); continue; }
				let m;
				if ((m = t.match(/^(#{1,4})\s+(.*)/))) {
					closeList();
					const lv = m[1].length;
					out.push(`<h${lv}>${inline(m[2])}</h${lv}>`);
				} else if (/^[-*]\s+/.test(t)) {
					if (inList !== 'ul') { closeList(); out.push('<ul>'); inList = 'ul'; }
					out.push(`<li>${inline(t.replace(/^[-*]\s+/, ''))}</li>`);
				} else if (/^\d+[.、]\s+/.test(t)) {
					if (inList !== 'ol') { closeList(); out.push('<ol>'); inList = 'ol'; }
					out.push(`<li>${inline(t.replace(/^\d+[.、]\s+/, ''))}</li>`);
				} else if (/^>\s?/.test(t)) {
					closeList();
					out.push(`<blockquote>${inline(t.replace(/^>\s?/, ''))}</blockquote>`);
				} else {
					closeList();
					out.push(`<p>${inline(t)}</p>`);
				}
			}
			closeList();
			return out.join('');
		},
		sanitizeHtml(html) {
			if (!html) return '';
			return html
				.replace(/<script[^>]*>[\s\S]*?<\/script>/gi, '')
				.replace(/<style[^>]*>[\s\S]*?<\/style>/gi, '')
				.replace(/<iframe[^>]*>[\s\S]*?<\/iframe>/gi, '')
				.replace(/<object[^>]*>[\s\S]*?<\/object>/gi, '')
				.replace(/<embed[^>]*>/gi, '')
				.replace(/<link[^>]*>/gi, '')
				.replace(/<meta[^>]*>/gi, '')
				.replace(/<form[^>]*>[\s\S]*?<\/form>/gi, '')
				.replace(/\s+on\w+\s*=\s*"[^"]*"/gi, '')
				.replace(/\s+on\w+\s*=\s*'[^']*'/gi, '')
				.replace(/\s+srcdoc\s*=\s*"[^"]*"/gi, '')
				.replace(/\s+srcdoc\s*=\s*'[^']*'/gi, '')
				.replace(/javascript\s*:/gi, '')
				.replace(/data:\s*text\/html/gi, '');
		},
		// 正文图片点击看大图（uni.previewImage，H5/App 原生支持，可缩放）
		bindImagePreview() {
			try {
				if (typeof document === 'undefined') return;
				const root = document.querySelector('#article-body');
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
		// 前端 DOMPurify 白名单净化（后端已净化，前端再兜一层）；外链加 rel/target
		purifyHtml(html) {
			if (!html) return '';
			let out = html;
			try {
				out = DOMPurify.sanitize(html, {
					ALLOWED_TAGS: ['p', 'br', 'h1', 'h2', 'h3', 'h4', 'strong', 'em', 'b', 'i', 'u', 's', 'span', 'div', 'a', 'img', 'ul', 'ol', 'li', 'blockquote', 'code', 'pre', 'table', 'thead', 'tbody', 'tr', 'th', 'td', 'figure', 'figcaption', 'hr', 'sub', 'sup'],
					ALLOWED_ATTR: ['src', 'alt', 'href', 'class', 'colspan', 'rowspan', 'target', 'rel', 'loading']
				});
			} catch (e) { out = this.sanitizeHtml(html); }
			out = out.replace(/<a\b([^>]*)>/gi, (m, attrs) => {
				if (/\brel\s*=/.test(attrs)) attrs = attrs.replace(/\brel\s*=\s*("[^"]*"|'[^']*')/i, 'rel="nofollow noopener"');
				else attrs += ' rel="nofollow noopener"';
				if (!/\btarget\s*=/.test(attrs)) attrs += ' target="_blank"';
				return '<a' + attrs + '>';
			});
			return out;
		},
		enhanceContent(html) {
		if (!html) return '';
		// 去掉空 src 图片（避免 1px 占位）
		html = html.replace(/<img[^>]*\bsrc\s*=\s*["']\s*["'][^>]*>/gi, '');
		let enhanced = html
			.replace(/<img /gi, '<img class="content-image" loading="lazy" ')
			.replace(/<blockquote>/gi, '<blockquote class="content-blockquote">')
			.replace(/<code>/gi, '<code class="content-code">')
			.replace(/<pre>/gi, '<pre class="content-pre">')
			.replace(/<h1>/gi, '<h1 class="content-h1">')
			.replace(/<h2>/gi, '<h2 class="content-h2">')
			.replace(/<h3>/gi, '<h3 class="content-h3">')
			.replace(/<h4>/gi, '<h4 class="content-h4">')
			.replace(/<p>/gi, '<p class="content-p">')
			.replace(/<ul>/gi, '<ul class="content-ul">')
			.replace(/<ol>/gi, '<ol class="content-ol">');
			// 表格外包横向滚动容器，避免撑破屏
			enhanced = enhanced.replace(/<table[\s\S]*?<\/table>/gi, (m) => '<div class="table-wrap">' + m + '</div>');
			if (!/<[a-z][\s\S]*>/i.test(enhanced)) {
				enhanced = enhanced
					.split(/\n{2,}/)
					.filter(Boolean)
					.map(p => `<p class="content-p">${p.replace(/\n/g, '<br/>')}</p>`)
					.join('');
			}
			return enhanced;
		},
		onTagClick(tag) {
			uni.showToast({ title: `#${tag}`, icon: 'none' });
		},
		noClass(i) {
			return i === 0 ? 'top1' : i === 1 ? 'top2' : i === 2 ? 'top3' : 'top';
		},
		openHotItem(it) {
			if (!it || !this.article.id) return;
			// 点热榜条目 → 站内热榜条目详情页（hot_item.php）
			const q = 'article_id=' + this.article.id + '&no=' + encodeURIComponent(it.no) +
				'&hot=' + encodeURIComponent(it.hot || '') +
				'&source=' + encodeURIComponent(this.displaySource || '');
			uni.navigateTo({ url: '/pages/content/hot-item?' + q });
		},
		loadRelated() {
			const cat = this.article.category || '';
			// 公告类（document）没有同源文章可查，直接隐藏「同源更多」
			if (!cat || cat === 'document') { this.relatedList = []; return; }
			if (this.relatedLoading) return;
			this.relatedLoading = true;
			uni.request({
				url: apiConfig.baseUrl + 'get_articles.php',
				method: 'GET',
				data: { category: cat, limit: 6 },
				success: (res) => {
					try {
						const result = typeof res.data === 'string' ? JSON.parse(res.data) : res.data;
						if (result && result.code === 200 && result.data && Array.isArray(result.data.articles)) {
							this.relatedList = result.data.articles
								.filter(a => String(a.id) !== String(this.article.id))
								.slice(0, 5);
						} else {
							this.relatedList = [];
						}
					} catch (e) { this.relatedList = []; }
				},
				fail: () => { this.relatedList = []; },
				complete: () => { this.relatedLoading = false; }
			});
		},
		openRelated(r) {
			this.article = {
				...this.article,
				...r,
				tags: typeof r.tags === 'string'
					? r.tags.split(',').map(t => t.trim()).filter(Boolean)
					: (Array.isArray(r.tags) ? r.tags : []),
			};
			this.reportBehavior('page_view', 0, r.id);
			this.commentList = [];
			this.commentTotal = 0;
			this.commentPage = 1;
			this.loadComments(true);
			this.loadRelated();
			this.$nextTick(this.bindLinks);
					this.$nextTick(this.bindImagePreview);
			this.$nextTick(() => { this.scrollTop = 0; });
		},
			// ===== 评论区方法 =====
			getCommentAvatar(avatar) {
				return avatar
					? apiConfig.getImageUrl(avatar)
					: apiConfig.getServerUrl(config.defaultAvatar);
			},
			checkLogin() {
				const ui = uni.getStorageSync('userInfo');
				const loggedIn = uni.getStorageSync('isLoggedIn');
				if (loggedIn && ui && ui.id) {
					this.myUserId = ui.id;
					this.isAdminUser = (ui.role === 'admin' || ui.role === 'super_admin');
					return true;
				}
				this.isAdminUser = false;
				return false;
			},
			onInputFocus() {
				if (!this.checkLogin()) {
					uni.hideKeyboard();
					uni.showModal({
						title: '提示',
						content: '登录后才能参与评论，是否去登录？',
						confirmText: '去登录',
						success: (res) => {
							if (res.confirm) {
								uni.navigateTo({ url: '/pages/auth/login' });
							}
						},
					});
				}
			},
			loadComments(force) {
				const aid = this.article.id;
				if (!aid || this.commentLoading) return;
				if (force) {
					this.commentPage = 1;
					this.commentList = [];
				}
				this.commentLoading = true;
				const that = this;
				uni.request({
					url: apiConfig.baseUrl + 'comments.php',
					method: 'GET',
					data: { article_id: aid, page: this.commentPage, limit: 20 },
					success: (res) => {
						try {
							const result = typeof res.data === 'string' ? JSON.parse(res.data) : res.data;
							if (result && result.code === 200) {
								const items = result.data || [];
								// 构建 reply_to 映射：parent_id → 父评论昵称
								const idMap = {};
								that.commentList.concat(items).forEach((c) => { idMap[c.id] = c.nickname; });
								items.forEach((c) => {
									// 服务端新增 reply_to_nickname；老接口无此字段时回退用父评论映射
									c.reply_to = c.reply_to_nickname || (c.parent_id > 0 && idMap[c.parent_id]) || '';
								});
								that.commentList = that.commentList.concat(items);
								that.commentTotal = result.total || that.commentList.length;
								that.hasMoreComments = that.commentList.length < that.commentTotal;
								that.commentPage++;
							}
						} catch (e) {
							console.log('Comment parse error', e);
						}
					},
					complete: () => {
						that.commentLoading = false;
					},
				});
			},
			onInputBlur() {
				this.commentInputFocus = false;
			},
			startReply(c) {
				if (!this.checkLogin()) {
					this.onInputFocus();
					return;
				}
				this.replyTarget = c;
				// 触发 input 聚焦（先置 false 再置 true 才能连续触发）
				this.commentInputFocus = false;
				this.$nextTick(() => {
					this.commentInputFocus = true;
				});
			},
			cancelReply() {
				this.replyTarget = null;
				this.commentInputFocus = false;
			},
			isMine(uid) {
				return this.myUserId > 0 && Number(uid) === this.myUserId;
			},
			sendComment() {
				if (this.commentSending) return;
				// 1 秒防连点（PRD v1.1 §5.2）
				if (this._lastCommentAt && Date.now() - this._lastCommentAt < 1000) return;
				const content = (this.commentText || '').trim();
				if (!content) {
					uni.showToast({ title: '请输入评论内容', icon: 'none' });
					return;
				}
				if (!this.checkLogin()) {
					this.onInputFocus();
					return;
				}
				const aid = this.article.id;
				if (!aid) {
					uni.showToast({ title: '文章信息缺失', icon: 'none' });
					return;
				}
				this.commentSending = true;
				this._lastCommentAt = Date.now();
				const that = this;
				const payload = { article_id: aid, content: content };
				if (this.replyTarget) {
					payload.parent_id = this.replyTarget.id;
				}
				uni.request({
					url: apiConfig.baseUrl + 'comments.php',
					method: 'POST',
					header: { 'Content-Type': 'application/json' },
					data: payload,
					success: (res) => {
						try {
							const result = typeof res.data === 'string' ? JSON.parse(res.data) : res.data;
							if (result && result.code === 200) {
								uni.showToast({ title: '评论成功', icon: 'success' });
								// 埋点：comment_submit（是否回复）
								behavior.commentSubmit(aid, !!that.replyTarget);
								that.commentText = '';
								that.replyTarget = null;
								that.commentInputFocus = false;
								that.commentTotal = result.total || that.commentTotal + 1;
								// 重新加载第一页（保证回复分组正确）
								that.commentPage = 1;
								that.commentList = [];
								that.loadComments(true);
							} else if (result && result.code === 401) {
								uni.showToast({ title: '登录已过期，请重新登录', icon: 'none' });
								uni.navigateTo({ url: '/pages/auth/login' });
							} else {
								uni.showToast({ title: (result && result.message) || '评论失败', icon: 'none' });
							}
						} catch (e) {
							console.log('Send comment error', e);
							uni.showToast({ title: '评论失败', icon: 'none' });
						}
					},
					fail: () => {
						uni.showToast({ title: '网络错误', icon: 'none' });
					},
					complete: () => {
						that.commentSending = false;
					},
				});
			},
			togglePin(c) {
				const that = this;
				uni.request({
					url: apiConfig.baseUrl + 'comments.php',
					method: 'POST',
					header: { 'Content-Type': 'application/json' },
					data: { action: 'pin', comment_id: c.id, pinned: c.is_top == 1 ? 0 : 1 },
					success: (res) => {
						try {
							const result = typeof res.data === 'string' ? JSON.parse(res.data) : res.data;
							if (result && result.code === 200) {
								uni.showToast({ title: result.message || '操作成功', icon: 'none' });
								c.is_top = c.is_top == 1 ? 0 : 1;
							} else {
								uni.showToast({ title: (result && result.message) || '操作失败', icon: 'none' });
							}
						} catch (e) {
							uni.showToast({ title: '操作失败', icon: 'none' });
						}
					},
					fail: () => {
						uni.showToast({ title: '网络错误', icon: 'none' });
					},
				});
			},
			openDeleteSheet(c) {
				this.deleteTarget = c;
				this.deleteSheetVisible = true;
			},
			closeDeleteSheet() {
				this.deleteSheetVisible = false;
				this.deleteTarget = null;
			},
			confirmDelete() {
				const c = this.deleteTarget;
				if (!c) return;
				const that = this;
				uni.request({
					url: apiConfig.baseUrl + 'comments.php?id=' + c.id,
					method: 'DELETE',
					success: (r) => {
						try {
							const result = typeof r.data === 'string' ? JSON.parse(r.data) : r.data;
							if (result && result.code === 200) {
								uni.showToast({ title: '已删除', icon: 'success' });
								that.commentList = that.commentList.filter((x) => x.id !== c.id);
								that.commentTotal = Math.max(0, that.commentTotal - 1);
							} else {
								uni.showToast({ title: (result && result.message) || '删除失败', icon: 'none' });
							}
						} catch (e) {
							uni.showToast({ title: '删除失败', icon: 'none' });
						}
					},
					fail: () => {
						uni.showToast({ title: '网络错误', icon: 'none' });
					},
					complete: () => {
						that.closeDeleteSheet();
					},
				});
			},
		},
};
</script>

<style>
.page {
	width: 100%;
	height: 100vh;
	background: #ffffff;
	display: flex;
	flex-direction: column;
	overflow: hidden;
}
.scroll-area {
	flex: 1;
	min-height: 0;
}
.article-missing {
	flex: 1;
	display: flex;
	flex-direction: column;
	align-items: center;
	justify-content: center;
	gap: 32upx;
}
.missing-text {
	font-size: 28upx;
	color: #909398;
}
.missing-btn {
	padding: 14upx 56upx;
	border-radius: 999upx;
	background: #1b44a6;
	color: #ffffff;
	font-size: 28upx;
}
.hero-section {
	position: relative;
	width: 100%;
	height: 0;
	padding-top: 56.25%;
	overflow: hidden;
}
.hero-image {
	position: absolute;
	left: 0;
	top: 0;
	width: 100%;
	height: 100%;
}
.hero-overlay {
	position: absolute;
	bottom: 0;
	left: 0;
	right: 0;
	height: 40%;
	background: linear-gradient(transparent, rgba(0,0,0,0.5));
	display: flex;
	align-items: flex-end;
	padding: 24upx 32upx;
}
.hero-category {
	background: rgba(255,255,255,0.2);
	backdrop-filter: blur(8px);
	padding: 6upx 20upx;
	border-radius: 999upx;
	border: 1px solid rgba(255,255,255,0.3);
}
.hero-category text {
	font-size: 22upx;
	color: #ffffff;
	font-weight: 500;
}
.article-header {
	padding: 36upx 32upx 28upx;
	background: #ffffff;
	margin: 0;
}
.article-header { border-top: 0; }
.meta-line {
	display: flex;
	align-items: center;
	flex-wrap: wrap;
	gap: 16upx;
}
.src-pill {
	display: flex;
	align-items: center;
	gap: 8upx;
	height: 44upx;
	padding: 0 16upx;
	border-radius: 12upx;
	background: #F4F5F7;
}
.src-dot {
	width: 12upx;
	height: 12upx;
	border-radius: 50%;
	flex-shrink: 0;
}
.src-name {
	font-size: 24upx;
	font-weight: 500;
	color: #2B3038;
}
.meta-date {
	font-size: 24upx;
	color: #9AA1AB;
	font-variant-numeric: tabular-nums;
}
.meta-chip {
	font-size: 24upx;
	color: #7A828D;
	background: #F4F5F7;
	height: 44upx;
	line-height: 44upx;
	padding: 0 16upx;
	border-radius: 12upx;
}
.article-lead {
	display: block;
	margin-top: 16upx;
	font-size: 30upx;
	line-height: 1.65;
	color: #5B6470;
	font-weight: 500;
}
.header-accent {
	margin-bottom: 20upx;
}
.accent-line {
	width: 60upx;
	height: 6upx;
	background: linear-gradient(90deg, #1b44a6, #3071f6);
	border-radius: 3upx;
}
.rank-list {
	list-style: none;
	padding: 0;
	margin: 0;
}
.rank-row {
	display: flex;
	align-items: flex-start;
	gap: 24upx;
	padding: 28upx 24upx;
	margin: 0 -24upx;
	border-top: 1upx solid #F0F2F5;
	transition: background-color 0.15s;
}
.rank-hover {
	background: #F5F6F8;
	border-radius: 20upx;
}
.rank-row.first {
	border-top: 0;
	padding-top: 20upx;
}
.rank-row .no {
	width: 44upx;
	text-align: right;
	font-size: 34upx;
	font-weight: 700;
	color: #B8BEC7;
	flex-shrink: 0;
	font-variant-numeric: tabular-nums;
	line-height: 1.48;
}
.rank-row .no.top1 { color: #E5484D; }
.rank-row .no.top2 { color: #F76808; }
.rank-row .no.top3 { color: #F5A524; }
.rank-row .rank-main {
	flex: 1;
	min-width: 0;
}
.rank-row .rank-title {
	font-size: 32upx;
	font-weight: 600;
	color: #1A1D21;
	line-height: 1.48;
	word-break: break-word;
}
.rank-row .rank-meta {
	margin-top: 10upx;
	display: flex;
	align-items: center;
	min-height: 36upx;
}
.rank-row .rank-meta .hot {
	font-size: 24upx;
	color: #9AA1AB;
	font-variant-numeric: tabular-nums;
}
.rank-row .rank-meta .go {
	margin-left: auto;
	font-size: 24upx;
	font-weight: 500;
	color: #1B44A6;
	text-decoration: none;
}
.rank-foot {
	text-align: center;
	font-size: 24upx;
	color: #B4BAC4;
	padding: 32upx 32upx 12upx;
}
.related-section {
	background: #ffffff;
	padding: 32upx;
	margin: 0;
	border-top: 16upx solid #F5F6F8;
}
.sec-head {
	display: flex;
	align-items: center;
	margin-bottom: 8upx;
}
.sec-title {
	font-size: 32upx;
	font-weight: 700;
	color: #14161A;
	margin-right: 16upx;
}
.sec-side {
	font-size: 24upx;
	color: #9AA1AB;
}
.related-item {
	padding: 24upx 0;
	border-bottom: 1upx solid #F0F2F5;
	display: flex;
	flex-direction: column;
}
.related-item:last-child { border-bottom: none; }
.related-title {
	font-size: 30upx;
	color: #1F2328;
	line-height: 1.5;
	font-weight: 500;
	overflow: hidden;
	text-overflow: ellipsis;
	display: -webkit-box;
	-webkit-line-clamp: 2;
	-webkit-box-orient: vertical;
}
.related-date {
	font-size: 24upx;
	color: #A3A9B2;
	margin-top: 6upx;
}
.article-title {
	font-size: 44upx;
	font-weight: 700;
	color: #14161A;
	line-height: 1.38;
	display: block;
	margin-top: 20upx;
	letter-spacing: -0.4upx;
}
.author-card {
	display: flex;
	align-items: center;
	gap: 16upx;
}
.author-avatar {
	width: 72upx;
	height: 72upx;
	border-radius: 50%;
	border: 2upx solid #eef1f5;
	flex-shrink: 0;
}
.author-meta {
	flex: 1;
	min-width: 0;
}
.author-name-row {
	display: flex;
	align-items: center;
	gap: 8upx;
	flex-wrap: wrap;
}

.role-badge {
	font-size: 18upx;
	padding: 1upx 10upx;
	border-radius: 20upx;
	flex-shrink: 0;
}
.role-badge.super { color: #b8860b; background: #fff8e6; border: 1upx solid #f0d48a; }
.role-badge.admin { color: #1b44a6; background: #f0f5ff; border: 1upx solid #b8cdf5; }
.role-badge.editor { color: #1a7d3a; background: #e8f8ee; border: 1upx solid #b7e4c7; }
.role-badge.level { color: #7c5cfc; background: #f3f0ff; border: 1upx solid #d4c8f7; }

.author-name {
	font-size: 26upx;
	font-weight: 600;
	color: #2d3748;
	display: block;
	margin-bottom: 4upx;
}
.meta-row {
	display: flex;
	align-items: center;
	gap: 8upx;
	flex-wrap: wrap;
}
.meta-item {
	font-size: 22upx;
	color: #909398;
}
.meta-dot {
	font-size: 22upx;
	color: #d1d5db;
}
.article-body {
	background: #ffffff;
	padding: 0 32upx 32upx;
	margin: 0;
}
.section-text {
	font-size: 32upx;
	color: #2B3038;
	line-height: 1.85;
	word-break: break-word;
}
.section-text :deep(.content-p) {
	margin-bottom: 24upx;
	font-size: 32upx;
	line-height: 1.85;
}
.section-text :deep(.content-h1) {
	font-size: 40upx;
	font-weight: 700;
	color: #1a1a2e;
	margin: 48upx 0 20upx;
	padding-bottom: 16upx;
	border-bottom: 2upx solid #eef1f5;
}
.section-text :deep(.content-h2) {
	font-size: 36upx;
	font-weight: 700;
	color: #14161A;
	margin: 40upx 0 16upx;
}
.section-text :deep(.content-h3) {
	font-size: 30upx;
	font-weight: 600;
	color: #2d3748;
	margin: 32upx 0 12upx;
}
.section-text :deep(.content-h4) {
	font-size: 28upx;
	font-weight: 600;
	color: #2d3748;
	margin: 24upx 0 10upx;
}
.section-text :deep(.content-image) {
	width: 100%;
	height: auto;
	border-radius: 16upx;
	margin: 12upx 0 24upx;
}
.section-text :deep(.table-wrap) {
	width: 100%;
	overflow-x: auto;
	border-radius: 16upx;
	margin: 20upx 0;
}
.section-text :deep(table) {
	border-collapse: collapse;
	width: 100%;
	font-size: 24upx;
}
.section-text :deep(th) {
	background: #F7F8FA;
	font-weight: 600;
	color: #2B3038;
}
.section-text :deep(th),
.section-text :deep(td) {
	padding: 14upx 20upx;
	border: 1upx solid #EEF0F3;
	min-width: 192upx;
	text-align: left;
}
.section-text :deep(.content-blockquote) {
	margin: 28upx 0;
	padding: 24upx 28upx;
	background: #F7F8FA;
	border-left: 6upx solid #1B44A6;
	color: #4A5568;
	font-size: 28upx;
	line-height: 1.75;
}
.section-text :deep(.content-code) {
	background: #f1f5f9;
	padding: 4upx 12upx;
	border-radius: 6upx;
	font-size: 26upx;
	color: #e11d48;
	font-family: 'Courier New', monospace;
}
.section-text :deep(.content-pre) {
	background: #1e293b;
	padding: 28upx;
	border-radius: 12upx;
	overflow-x: auto;
	margin: 24upx 0;
}
.section-text :deep(.content-pre .content-code) {
	background: transparent;
	color: #e2e8f0;
	padding: 0;
	font-size: 24upx;
}
.section-text :deep(a) {
	color: #1B44A6;
	text-decoration: underline;
	text-underline-offset: 4upx;
}
.section-text :deep(.content-ul),
.section-text :deep(.content-ol) {
	padding-left: 40upx;
	margin: 20upx 0;
	font-size: 28upx;
	color: #374151;
	line-height: 1.8;
}
.tag-section {
	background: #ffffff;
	padding: 16upx 32upx 24upx;
	margin: 0;
	border-top: 16upx solid #F5F6F8;
}
.section-divider {
	display: flex;
	align-items: center;
	margin-bottom: 20upx;
}
.divider-text {
	font-size: 24upx;
	color: #909398;
	font-weight: 500;
	position: relative;
	padding-left: 20upx;
}
.divider-text::before {
	content: '';
	position: absolute;
	left: 0;
	top: 50%;
	transform: translateY(-50%);
	width: 4upx;
	height: 20upx;
	background: #1b44a6;
	border-radius: 2upx;
}
.tag-list {
	display: flex;
	flex-wrap: wrap;
	gap: 12upx;
}
.tag-item {
	display: flex;
	align-items: center;
	background: #f0f4ff;
	padding: 8upx 20upx;
	border-radius: 999upx;
	gap: 4upx;
}
.tag-item text {
	font-size: 24upx;
	color: #1b44a6;
}
.tag-icon {
	font-weight: 700;
	opacity: 0.6;
}
.author-section {
	background: #ffffff;
	padding: 24upx 32upx 32upx;
	margin: 0 0 16upx;
}
.author-card-large {
	display: flex;
	align-items: center;
	gap: 24upx;
	padding: 24upx;
	background: #f8f9fb;
	border-radius: 16upx;
}
.author-avatar-lg {
	width: 100upx;
	height: 100upx;
	border-radius: 50%;
	border: 3upx solid #ffffff;
	box-shadow: 0 4upx 12upx rgba(0,0,0,0.08);
	flex-shrink: 0;
}
.author-info-lg {
	flex: 1;
}
.author-name-lg {
	font-size: 30upx;
	font-weight: 700;
	color: #1a1a2e;
	display: block;
}
.author-bio {
	font-size: 24upx;
	color: #909398;
}
.article-footer {
	padding: 40upx 32upx 56upx;
	background: #ffffff;
	border-top: 16upx solid #F5F6F8;
	display: flex;
	flex-direction: column;
	align-items: center;
	gap: 12upx;
}
.footer-divider {
	width: 60upx;
	height: 3upx;
	background: linear-gradient(90deg, #1b44a6, #3071f6);
	border-radius: 2upx;
	margin-bottom: 16upx;
}
.footer-text {
	font-size: 24upx;
	color: #B4BAC4;
}
.footer-sub {
	font-size: 22upx;
	color: #e5e7eb;
}
.footer-report {
	margin-top: 4upx;
	font-size: 22upx;
	color: #B4BAC4;
	text-decoration: underline;
}
/* ===== 评论区样式 ===== */
.comment-section {
	background: #ffffff;
	padding: 32upx;
	margin: 0;
	border-top: 16upx solid #F5F6F8;
}
.comment-refresh {
	font-size: 22upx;
	color: #909398;
	margin-left: auto;
	padding: 4upx 12upx;
}
.comment-list {
	margin-top: 8upx;
}
.comment-item {
	display: flex;
	gap: 20upx;
	padding: 28upx 0;
	border-bottom: 1upx solid #F0F2F5;
}
.comment-item:last-child {
	border-bottom: none;
}
.comment-reply {
	margin-left: 72upx;
	background: #fafbfd;
	border-radius: 12upx;
	padding: 16upx 20upx;
	border-bottom: none;
	margin-bottom: 8upx;
}
.comment-avatar {
	width: 68upx;
	height: 68upx;
	border-radius: 50%;
	background: #eef1f5;
	flex-shrink: 0;
}
.comment-main {
	flex: 1;
	min-width: 0;
}
.comment-head {
	display: flex;
	align-items: center;
	justify-content: space-between;
	gap: 12upx;
}
.comment-user {
	display: flex;
	align-items: center;
	gap: 8upx;
	flex-wrap: wrap;
	min-width: 0;
}
.comment-nick {
	font-size: 26upx;
	font-weight: 600;
	color: #2B3038;
}
.comment-pin {
	font-size: 18upx;
	padding: 1upx 10upx;
	border-radius: 20upx;
	color: #b8860b;
	background: #fff8e6;
	border: 1upx solid #f0d48a;
	flex-shrink: 0;
}
.comment-ops {
	display: flex;
	align-items: center;
	gap: 16upx;
	flex-shrink: 0;
}
.comment-time {
	font-size: 22upx;
	color: #B0B6BF;
}
.comment-pin-btn {
	font-size: 22upx;
	color: #b8860b;
	padding: 4upx 8upx;
}
.comment-del {
	font-size: 22upx;
	color: #e11d48;
	padding: 4upx 8upx;
}
.comment-report {
	font-size: 22upx;
	color: #9ca3af;
	padding: 4upx 8upx;
}
.comment-reply-btn {
	font-size: 22upx;
	color: #1b44a6;
	padding: 4upx 8upx;
}
.comment-content {
	margin-top: 8upx;
	font-size: 28upx;
	color: #2B3038;
	line-height: 1.65;
	word-break: break-word;
}
.comment-at {
	color: #1B44A6;
	font-weight: 500;
}
.comment-more {
	padding: 20upx 0 4upx;
	text-align: center;
}
.comment-more text {
	font-size: 24upx;
	color: #3071f6;
}
.comment-more-end {
	color: #c0c3c9 !important;
}
.comment-empty {
	padding: 56upx 0;
	text-align: center;
}
.comment-empty text {
	font-size: 24upx;
	color: #b0b3ba;
}
/* ===== 底部输入栏 ===== */
.comment-bar {
	background: #ffffff;
	border-top: 1upx solid #EEF0F3;
	padding: 16upx 24upx calc(16upx + env(safe-area-inset-bottom));
}
.comment-bar-inner {
	display: flex;
	align-items: center;
	gap: 16upx;
}
.comment-input-wrap {
	flex: 1;
	display: flex;
	align-items: center;
	background: #F4F5F7;
	border-radius: 999upx;
	padding: 0 28upx;
	height: 76upx;
}
.comment-input {
	flex: 1;
	font-size: 28upx;
	height: 76upx;
	color: #14161A;
}
.comment-input-ph {
	color: #A3A9B2;
}
.comment-cancel {
	font-size: 22upx;
	color: #909398;
	padding-left: 16upx;
	flex-shrink: 0;
}
.comment-send {
	height: 76upx;
	padding: 0 36upx;
	border-radius: 999upx;
	background: #E4E9F2;
	display: flex;
	align-items: center;
	justify-content: center;
	flex-shrink: 0;
}
.comment-send text {
	font-size: 28upx;
	color: #9AA3B2;
}
.comment-send-active {
	background: #1B44A6;
}
.comment-send-active text {
	color: #ffffff;
}
/* ===== 删除确认弹窗 ===== */
.sheet-mask {
	position: fixed;
	top: 0;
	left: 0;
	right: 0;
	bottom: 0;
	background: rgba(0, 0, 0, 0.45);
	z-index: 999;
	display: flex;
	align-items: flex-end;
}
.sheet-panel {
	width: 100%;
	background: #ffffff;
	border-radius: 24upx 24upx 0 0;
	padding: 32upx 32upx calc(32upx + env(safe-area-inset-bottom));
	animation: sheet-up 0.25s ease-out;
}
@keyframes sheet-up {
	from { transform: translateY(100%); }
	to { transform: translateY(0); }
}
.sheet-title {
	font-size: 32upx;
	font-weight: 700;
	color: #1a1a2e;
	text-align: center;
	margin-bottom: 12upx;
}
.sheet-desc {
	font-size: 24upx;
	color: #909398;
	text-align: center;
	margin-bottom: 32upx;
}
.sheet-btn {
	height: 92upx;
	border-radius: 16upx;
	display: flex;
	align-items: center;
	justify-content: center;
	font-size: 30upx;
	margin-bottom: 16upx;
}
.sheet-danger {
	background: #e11d48;
	color: #ffffff;
	font-weight: 600;
}
.sheet-cancel {
	background: #f2f4f8;
	color: #374151;
}
</style>
