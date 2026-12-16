(() => {
	'use strict';

	const { createElement: h, useEffect, useId, useRef, useState } = wp.element;
	const { __: translate } = wp.i18n;
	const t = (text) => translate(text, 'jimmy-affiliate-box');
	const config = window.jabAdmin;
	const none = {};
	const productKeys = { amazon: 'asin', rakuten: 'rakutenId', yahoo: 'yahooId', aliexpress: 'aliexpressId' };
	const displayPrice = (price) => String(price || '').replace(/^([0-9][0-9,]*)円(?=\s*（|$)/u, '¥$1');
	const textFields = {
		name: '商品名', displayName: 'カードに表示する商品名', maker: 'ブランド・メーカー', model: '型番', asin: 'ASIN', jan: 'JAN',
		rakutenId: '楽天市場の商品識別子', yahooId: 'Yahoo!ショッピングの商品識別子', keywords: '検索キーワード',
		officialUrl: 'メーカー公式URL', reviewUrl: '関連レビューURL', description: '商品説明', images: 'メディアID（カンマ区切り）',
		imageUrls: '利用許諾済み画像URL（1行につき1件）', price: '確認済みの価格（手入力）',
		priceAt: '価格確認日時', priceEnd: '価格の表示期限',
	};
	const designFields = {
		showImage: '画像', showMaker: 'メーカー', showName: '商品名', showPrice: '価格',
		showPriceAt: '価格確認日時', showDescription: '説明', showReview: 'レビュー',
		showCoupon: 'クーポン', showSale: 'セール',
	};
	const sizeFields = { imageSize: '画像の大きさ', buttonSize: 'ボタンの大きさ', radius: '角の丸み', gap: '余白', fontSize: '文字の大きさ' };
	const campaignFields = { title: 'タイトル', code: 'コード', discount: '割引・特典', starts: '開始日時', expires: '終了日時',
		url: 'リンク先', button: 'リンク名', theme: '配色', end: '終了時' };
	const buttonFields = { enabled: '表示する', label: '表示名', caption: '購入ボタンの補足文', bg: '背景色 (#RRGGBB)', fg: '文字色 (#RRGGBB)',
		url: '報酬なしのリンク先URL', mode: 'リンクの種類', affiliateUrl: '発行済み広告URL',
		permitted: '独自ボタンへの掲載許可あり', icon: '矢印アイコン', snippet: '公式広告HTML（改変せず貼り付け）' };
	const choices = {
		theme: { '': '標準', navy: 'ネイビー', black: 'ブラック', red: 'レッド' },
		end: { '': '標準', grey: 'グレー表示', hide: '非表示', message: '終了メッセージ' }, mode: config.modes,
	};
	const booleans = new Set([...Object.keys(designFields).filter((name) => name.startsWith('show')), 'enabled', 'permitted', 'icon']);
	const multiline = new Set(['description', 'imageUrls', 'snippet']);
	const dates = new Set(['starts', 'expires', 'priceAt', 'priceEnd']);

	async function request(task, fields = {}, signal) {
		const body = new URLSearchParams({ action: 'jab_editor', _ajax_nonce: config.nonce,
			payload: JSON.stringify({ task, ...fields }) });
		let response;
		let reply;
		try {
			response = await fetch(config.endpoint, { method: 'POST', body, credentials: 'same-origin', signal });
			reply = await response.json();
		} catch (error) {
			if (signal?.aborted || error.name === 'AbortError') throw error;
			if (response?.redirected || [401, 403].includes(response?.status)) {
				throw new Error(t('操作を受け付けられませんでした。WordPressの管理画面を開き直してから、もう一度お試しください。'));
			}
			throw new Error(t('WordPressから正しい応答を受け取れませんでした。時間をおいて、もう一度お試しください。'));
		}
		if (!response.ok || reply?.success !== true) {
			throw new Error(typeof reply?.data === 'string' ? reply.data : t('操作を実行できませんでした。管理画面を開き直して、もう一度お試しください。'));
		}
		return reply.data;
	}

	function fullHex(value, fallback) {
		if (typeof value !== 'string') return fallback;
		if (/^#[0-9a-f]{6}$/i.test(value)) return value;
		if (/^#[0-9a-f]{3}$/i.test(value)) return '#' + Array.from(value.slice(1), (letter) => letter.repeat(2)).join('');
		return fallback;
	}

	function Field({ label, name, value, inherited, inherit, change }) {
		const tri = inherit && booleans.has(name);
		const options = tri ? { true: '表示・有効', false: '非表示・無効' } : choices[name];
		const unset = value === undefined;
		const displayed = unset ? '' : (Array.isArray(value) ? value.join(name === 'imageUrls' ? '\n' : ', ') : value);
		if (dates.has(name)) {
			const [date = '', time = ''] = String(displayed).split(/[T ]/);
			function select(day, hour) { change(day && hour ? day + 'T' + hour : day); }
			return h('fieldset', { className: 'jab-field jab-date-field' },
				h('legend', null, t(label)),
				h('label', null, t('日付'), h('input', { type: 'date', value: date, onChange: (event) => select(event.target.value, time) })),
				h('label', null, t('時刻（任意）'), h('input', { type: 'time', value: time.slice(0, 5), disabled: !date,
					onChange: (event) => select(date, event.target.value) })),
				inherit && !unset && h('button', { type: 'button', className: 'button', onClick: () => change(undefined) }, t('いつもの設定に戻す')));
		}
		let input;
		if (options) {
			input = h('select', { value: unset ? '__inherit' : String(displayed), onChange: (event) => {
				const chosen = event.target.value;
				change(chosen === '__inherit' ? undefined : tri ? chosen === 'true' : chosen);
			} },
			inherit && h('option', { value: '__inherit' }, t(tri && typeof inherited === 'boolean' ? (inherited ? 'いつもの設定を使う（表示）' : 'いつもの設定を使う（非表示）') : 'いつもの設定を使う')),
			!inherit && !Object.hasOwn(options, '') && h('option', { value: '', disabled: true }, t('選択')),
			Object.entries(options).map(([key, text]) => h('option', { key, value: key }, t(text))));
		} else if (booleans.has(name)) {
			input = h('input', { type: 'checkbox', checked: Boolean(value), onChange: (event) => change(event.target.checked) });
		} else {
			const props = { value: displayed, placeholder: unset && inherited !== undefined ? String(inherited) : '',
				onChange: (event) => change(event.target.value) };
			input = multiline.has(name) ? h('textarea', { ...props, rows: 3 }) :
				h('input', { ...props, type: 'text' });
		}
		const color = name === 'bg' || name === 'fg';
		const fallback = name === 'bg' ? '#18539a' : '#ffffff';
		return h('div', { className: 'jab-field' + (color ? ' jab-field-color' : '') },
			h('label', null, h('span', null, t(label)), input),
			color && h('input', { type: 'color', value: fullHex(value, fullHex(inherited, fallback)), 'aria-label': t(label + 'を選ぶ'),
				onChange: (event) => change(event.target.value) }),
			inherit && !options && !unset && h('button', { type: 'button', className: 'button', onClick: () => change(undefined) }, t('いつもの設定に戻す')));
	}

	function patch(row, key, value) {
		const updated = { ...row };
		if (value === undefined) delete updated[key];
		else updated[key] = value;
		return updated;
	}

	function Fields({ schema, value = none, inherited = none, inherit = false, change }) {
		return h('div', { className: 'jab-fields' }, Object.entries(schema).map(([name, label]) =>
			h(Field, { key: name, name, label, value: value[name], inherited: inherited[name], inherit,
				change: (next) => change(patch(value, name, next)) })));
	}

	function mergeButtons(...layers) {
		const result = {};
		for (const layer of layers) {
			for (const [key, value] of Object.entries(layer || {})) {
				if (Object.hasOwn(config.buttons, key) || /^custom-[a-z0-9-]{1,24}$/.test(key)) result[key] = { ...result[key], ...value };
			}
		}
		return result;
	}

	function VisualDesign({ value, change, buttons, design, inherit, global }) {
		const id = useId();
		const [active, setActive] = useState('');
		const [dragging, setDragging] = useState('');
		const [dropTarget, setDropTarget] = useState('');
		const [announcement, setAnnouncement] = useState('');
		const order = Object.keys(buttons).sort((a, b) => (buttons[a].order ?? 99) - (buttons[b].order ?? 99));
		const shown = order.filter((key) => buttons[key].enabled);
		const selected = shown.includes(active) ? active : shown[0];
		const index = shown.indexOf(selected);
		const layout = design.layout || 'left';
		const labels = { left: '左', top: '上', right: '右' };
		const updateDesign = (key, next) => change({ ...value, design: patch(value.design || none, key, next) });

		function move(from, to) {
			if (!from || !to || from === to) return false;
			const reordered = [...shown];
			reordered.splice(shown.indexOf(from), 1);
			reordered.splice(shown.indexOf(to), 0, from);
			const positions = order.map((key) => buttons[key].enabled ? reordered.shift() : key);
			const updates = Object.fromEntries(positions.map((key, position) => [key, { ...value.buttons?.[key], order: position + 1 }]));
			change({ ...value, buttons: { ...value.buttons, ...updates } });
			setActive(from);
			setAnnouncement(buttons[from].label + ' · ' + (shown.indexOf(to) + 1) + t('番目に移動しました'));
			return true;
		}

		function finishDrag() {
			setDragging('');
			setDropTarget('');
		}

		function chooseLayout(position) {
			updateDesign('layout', position);
			finishDrag();
		}

		function useBrandColors() {
			const colors = Object.entries(config.palette).map(([key, palette]) => [key, { ...value.buttons?.[key], ...palette }]);
			change({ ...value, buttons: { ...value.buttons, ...Object.fromEntries(colors) } });
		}

		const css = {
			'--jab-image': design.imageSize + 'px', '--jab-hit': design.buttonSize + 'px',
			'--jab-radius': design.radius + 'px', '--jab-gap': design.gap + 'px', '--jab-font': design.fontSize + 'px',
		};
		return h('section', { className: 'jab-design-sample', 'aria-labelledby': id + '-heading' },
			h('h3', { id: id + '-heading' }, t('見本で配置を調整')),
			h('p', { className: 'jab-muted' }, t('ボタンをドラッグするか選んで矢印で移動します。画像は位置を選ぶか、左・上・右にドラッグできます。')),
			h('div', { className: 'jab-sample-layout', role: 'group', 'aria-label': t('画像の位置') },
				h('span', null, t('画像の位置')),
				Object.entries(labels).map(([key, label]) => h('button', { className: 'button jab-layout-choice', key, type: 'button',
					'aria-pressed': key === layout, 'data-layout-target': key, 'data-drop': dropTarget === key || undefined,
					onClick: () => chooseLayout(key),
					onDragOver: (event) => { if (dragging === 'image') { event.preventDefault(); setDropTarget(key); } },
					onDragLeave: () => setDropTarget(''),
					onDrop: (event) => { if (dragging === 'image') { event.preventDefault(); chooseLayout(key); } } },
					h('span', { className: 'jab-layout-icon jab-layout-icon-' + key, 'aria-hidden': true }), t(label))),
				inherit && Object.hasOwn(value.design || none, 'layout') && h('button', { className: 'button', type: 'button',
					onClick: () => updateDesign('layout', undefined) }, t('画像の位置を元に戻す'))),
			h('div', { className: 'jab-shell jab-box jab-layout-' + layout + (design.showImage ? ' jab-has-image' : ''), style: css },
				design.showImage && h('div', { className: 'jab-images' },
					h('div', { className: 'jab-sample-image', draggable: true,
						onDragStart: (event) => { event.dataTransfer.setData('text/plain', 'image'); setDragging('image'); },
						onDragEnd: finishDrag }, t('商品画像'))),
				h('div', { className: 'jab-body' },
					design.showMaker && h('span', { className: 'jab-maker' }, t('メーカー名')),
					design.showName && h('p', { className: 'jab-name' }, t('商品名のサンプル')),
					shown.length === 0 ? h('p', null, t('表示する販売ボタンがありません。')) :
						h('div', { className: 'jab-links', 'aria-label': t('販売ボタンの並び順') }, shown.map((key, position) => {
							const button = buttons[key];
							return h('button', { type: 'button', key, className: 'jab-button jab-sample-button', draggable: true,
								'data-store': key, 'aria-pressed': key === selected, 'data-drop': dropTarget === key || undefined,
								style: { '--jab-button-bg': fullHex(button.bg, '#24415e'), '--jab-button-ink': fullHex(button.fg, '#ffffff') },
								onClick: () => setActive(key),
								onDragStart: (event) => { event.dataTransfer.setData('text/plain', key); setDragging(key); setActive(key); },
								onDragEnd: finishDrag,
								onDragOver: (event) => { if (shown.includes(dragging)) { event.preventDefault(); setDropTarget(key); } },
								onDragLeave: () => setDropTarget(''),
								onDrop: (event) => { if (shown.includes(dragging)) { event.preventDefault(); move(dragging, key); finishDrag(); } },
								onKeyDown: (event) => {
									const direction = { ArrowLeft: -1, ArrowUp: -1, ArrowRight: 1, ArrowDown: 1 }[event.key];
									if (!direction) return;
									event.preventDefault();
									const button = event.currentTarget;
									if (move(key, shown[position + direction])) window.window.requestAnimationFrame(() => button.focus());
								} }, button.label || key, button.icon && h('span', { 'aria-hidden': true }, '↗︎'));
						})))),
			h('div', { className: 'jab-sample-toolbar jab-actions' },
				shown.length > 0 && h(wp.element.Fragment, null,
					h('strong', null, buttons[selected].label || selected),
					h('button', { className: 'button', type: 'button', disabled: index <= 0, onClick: () => move(selected, shown[index - 1]) }, t('← 前へ')),
					h('button', { className: 'button', type: 'button', disabled: index >= shown.length - 1, onClick: () => move(selected, shown[index + 1]) }, t('後ろへ →'))),
				global && h('button', { className: 'button', type: 'button', onClick: useBrandColors }, t('3ストアのブランド色を適用'))),
			h('span', { className: 'screen-reader-text', role: 'status' }, announcement),
			h('div', { className: 'jab-sample-sliders' }, Object.entries(sizeFields).map(([key, label]) => {
				const [min, max] = config.limits[key];
				return h('div', { className: 'jab-sample-slider', key },
					h('label', null, h('span', null, t(label)),
						h('input', { type: 'range', min, max, value: design[key], onChange: (event) => updateDesign(key, Number(event.target.value)) })),
					inherit && Object.hasOwn(value.design || none, key) && h('button', { className: 'button', type: 'button',
						'aria-label': t(label + 'をいつもの設定に戻す'), onClick: () => updateDesign(key, undefined) }, t('いつもの設定を使う')));
			})));
	}

	function Buttons({ value = none, parent = config.buttons, inherit, snippet, change }) {
		const effective = mergeButtons(parent, value);
		const rows = Object.keys(effective).sort((a, b) => (effective[a].order ?? 99) - (effective[b].order ?? 99));
		const fields = { ...buttonFields };
		const presentation = ['enabled', 'label', 'caption', 'order', 'bg', 'fg', 'icon'];
		if (!snippet) delete fields.snippet;
		function reset(key) {
			const next = { ...value[key] };
			for (const name of presentation) {
				if (inherit) delete next[name];
				else next[name] = config.buttonDefaults[key][name];
			}
			change(patch(value, key, Object.keys(next).length ? next : undefined));
		}
		function addCustom() {
			const next = Array.from({ length: 15 }, (_, index) => 'custom-' + (index + 1)).find((key) => !effective[key]);
			if (next) change({ ...value, [next]: { label: t('カスタムボタン'), order: rows.length + 1, enabled: true, mode: 'normal' } });
		}
		return h('div', { className: 'jab-button-settings' },
			rows.map((key) => {
				const row = effective[key];
				const label = row.label || key;
				const schema = key === 'aliexpress' ? Object.fromEntries(presentation.filter((name) => name !== 'order').map((name) => [name, fields[name]])) : fields;
				return h('div', { key, className: 'jab-button-row' },
				h('details', { className: 'jab-field-group' },
					h('summary', null,
					h('span', { className: 'jab-button-swatch', style: { backgroundColor: fullHex(row.bg, '#18539a') }, 'aria-hidden': true }),
					h('span', { className: 'jab-button-label' }, label),
					h('span', { className: 'jab-badge' + (row.enabled ? ' jab-badge-good' : '') }, t(row.enabled ? '表示オン' : '非表示'))),
					row.mode === 'moshimo' && snippet && h('p', { className: 'jab-search-help' }, t('もしもの「広告リンク取得」で発行したソース全体を「公式広告HTML」に貼ります。広告内の計測情報で成果を照合します。')),
					h(Fields, { schema, value: value[key], inherited: effective[key], inherit,
						change: (next) => change(patch(value, key, { ...next, ...(next.mode !== value[key]?.mode ? { explicitMode: next.mode !== undefined } : {}) })) }),
					h('div', { className: 'jab-actions' },
						Object.hasOwn(config.buttonDefaults, key) && h('button', { type: 'button', className: 'button',
							'aria-label': label + ' ' + t('デフォルトに戻す'),
							title: t(inherit ? '表示設定を上位の設定に戻す' : '表示設定をプラグインの既定値に戻す'),
							onClick: () => reset(key) }, t('デフォルトに戻す')),
						inherit && Object.hasOwn(value[key] || {}, 'order') && h('button', { type: 'button', className: 'button',
							onClick: () => change(patch(value, key, patch(value[key], 'order', undefined))) }, t('いつもの順番に戻す')),
						key.startsWith('custom-') && value[key] && !parent[key] && h('button', { type: 'button', className: 'button',
							onClick: () => change(patch(value, key, undefined)) }, t('削除')))));
			}),
			rows.length < 20 && h('button', { type: 'button', className: 'button', onClick: addCustom }, t('カスタムボタンを追加')));
	}

	function Campaign({ type, value, change, inherit, label }) {
		const sale = type === 'sale';
		const title = label || (sale ? t('この商品のセール') : t('クーポン'));
		const fields = { ...campaignFields };
		if (sale) {
			delete fields.code;
			delete fields.discount;
			delete fields.url;
			delete fields.button;
			delete fields.theme;
			delete fields.end;
		} else {
			delete fields.url;
			delete fields.button;
		}
		return h('details', { className: 'jab-field-group jab-campaign-group' }, h('summary', null, title,
			h('span', { className: 'jab-badge' + (value?.title || value?.code || value?.discount || value?.salePrice ? ' jab-badge-good' : '') },
				t(value?.title || value?.code || value?.discount || value?.salePrice ? '登録済み' : inherit && !value ? '商品設定を使用' : '未入力'))),
			inherit && h('label', null, h('input', { type: 'checkbox', checked: Boolean(value), onChange: (event) => change(event.target.checked ? {} : undefined) }), t('このブロックで上書き')),
			(!inherit || value) && h(Fields, { schema: fields, value: value || none, change }));
	}

	const appearances = [['standard', '標準'], ['flyer', 'チラシ風']];

	function AppearancePicker({ value, change, preview = false }) {
		return h('div', { className: 'jab-preview-modes', role: 'group',
			'aria-label': t(preview ? 'プレビューする商品カード' : '商品カードのデザイン') },
			appearances.map(([key, label]) => h('button', {
				key, type: 'button', 'aria-pressed': value === key, onClick: () => change(key),
			}, t(label))));
	}

	function DesignChoice({ value, change, inherit = false }) {
		const mode = value.displayMode || (inherit ? '' : 'fixed');
		const style = mode === 'fixed' ? (value.appearance === 'flyer' ? 'flyer' : 'standard') : mode;
		return h('div', { className: 'jab-card-design-settings' },
			h('label', { className: 'jab-control' }, t('デザインと表示期間'),
				h('select', { 'aria-label': t('デザインと表示期間'), value: style, onChange: (event) => {
					const next = event.target.value;
					if (['standard', 'flyer'].includes(next)) change({ ...value, displayMode: 'fixed', appearance: next });
					else if (next) change({ ...value, displayMode: next });
					else {
						const inherited = { ...value };
						for (const key of ['displayMode', 'appearance', 'flyerStart', 'flyerEnd']) delete inherited[key];
						change(inherited);
					}
				} },
				inherit && h('option', { value: '' }, t('商品設定を使う')),
				h('option', { value: 'standard' }, t('標準デザイン')),
				h('option', { value: 'sale_focus' }, t('セール特化型（セール中のみ）')),
				h('option', { value: 'flyer' }, t('常にチラシ風')),
				h('option', { value: 'flyer_dates' }, t('チラシ風（日時指定）')),
				h('option', { value: 'flyer_sale' }, t('チラシ風（セール中のみ）')),
				h('option', { value: 'random' }, t('標準とチラシ風をランダム表示')),
				h('option', { value: 'ab' }, t('標準とチラシ風をA/Bテスト')))),
			mode === 'flyer_dates' && h('fieldset', { className: 'jab-flyer-dates' },
				h('legend', null, t('チラシ風にする日時') + (config.timezone ? '（' + config.timezone + '）' : '')),
				[['flyerStart', '開始日時'], ['flyerEnd', '終了日時']].map(([key, label]) => h('label', { className: 'jab-control', key }, t(label),
					h('input', { type: 'datetime-local', required: true, value: value[key] || '', name: key,
						min: key === 'flyerEnd' ? value.flyerStart || undefined : undefined,
						onChange: (event) => change({ ...value, [key]: event.target.value }) })))),
			mode === 'sale_focus' && h('small', null, t('セール中は対象の販売先と価格を強調し、終了後は標準に戻ります。')),
			mode === 'ab' && h('small', null, t('計測を有効にすると、分析の「デザイン比較」に結果が表示されます。')));
	}

	function Display({ value, change, product, global = false, campaigns = true, allowSnippet = true }) {
		const buttonParent = global ? none : mergeButtons(config.buttons, product?.buttons);
		const designParent = { ...config.design, ...product?.design };
		return h('div', null,
			(global || product) && h(DesignChoice, { value: value.design || none, inherit: !global, change: (design) => change({ ...value, design }) }),
			h(VisualDesign, { value, change, buttons: mergeButtons(buttonParent, value.buttons),
				design: { ...designParent, ...value.design }, inherit: !global, global }),
			h('details', { className: 'jab-field-group' }, h('summary', null, t('販売サイトボタン')),
				h(Buttons, { value: value.buttons, parent: buttonParent, inherit: !global, snippet: allowSnippet && config.canSnippet && !product && !global,
					change: (buttons) => change({ ...value, buttons }) })),
			h('details', { className: 'jab-field-group' }, h('summary', null, t('表示する項目')),
				h(Fields, { schema: designFields, value: value.design, inherited: designParent,
					inherit: !global, change: (design) => change({ ...value, design }) })),
			!global && campaigns && ['coupon', 'sale'].map((type) => h(Campaign, { key: type, type, value: value[type], inherit: Boolean(product),
				change: (next) => change(patch(value, type, next)) })));
	}

	function identify(input) {
		let url;
		try { url = new URL(input); } catch { return null; }
		if (!/^https?:$/.test(url.protocol) || url.username || url.password) return null;
		const host = url.hostname;
		const asin = /\/(?:dp|gp\/product)\/([A-Z0-9]{10})(?:[/?]|$)/i.exec(url.pathname)?.[1];
		const store = /(^|\.)amazon\.co\.jp$/.test(host) || host === 'amzn.to' ? 'amazon' :
			/(^|\.)rakuten\.co\.jp$/.test(host) ? 'rakuten' :
			/(^|\.)shopping\.yahoo\.co\.jp$/.test(host) ? 'yahoo' : 'official';
		return asin && store === 'amazon' ? { store, asin: asin.toUpperCase() } : { store };
	}

	const hints = {
		amazon: { placeholder: '例：Anker 充電器 65W', help: '商品名・型番・ASINで検索' },
		rakuten: { placeholder: '例：ワイヤレスイヤホン', help: '商品名・型番・JAN・楽天の商品コードで検索' },
		yahoo: { placeholder: '例：USB-C モバイルバッテリー', help: '商品名・型番・JANで検索' },
		aliexpress: { placeholder: '例：USB-C 充電器 65W' },
	};

	function SearchBar({ label, placeholder, value, change, submit, button, busy = false, disabled = false, url = false }) {
		return h('div', { className: 'jab-search-bar' },
			h('label', { className: 'jab-search-entry' },
				h('span', { className: 'screen-reader-text' }, t(label)),
				h('span', { className: 'jab-search-icon', 'aria-hidden': true }),
				h('input', { type: url ? 'url' : 'search', value, placeholder: t(placeholder),
					autoComplete: 'off', spellCheck: false, onChange: (event) => change(event.target.value),
					onKeyDown: (event) => {
						if (event.key === 'Enter' && !event.nativeEvent.isComposing && event.keyCode !== 229) {
							event.preventDefault();
							if (!disabled && !busy && value.trim()) submit();
						}
					} })),
			h('button', { type: 'button', className: 'jab-search-submit', disabled: disabled || busy || !value.trim(), onClick: submit },
				t(busy ? '検索中…' : button)));
	}

	function ResultImage({ image }) {
		const [failed, setFailed] = useState(false);
		return h('span', { className: 'jab-result-image', 'aria-hidden': true },
			image && !failed
				? h('img', { src: image, alt: '', loading: 'lazy', decoding: 'async', referrerPolicy: 'no-referrer', onError: () => setFailed(true) })
				: h('span', { className: 'jab-no-product-image' }, t('画像なし')));
	}

	function ResultGrid({ items, provider = '', selected = '', select, action = '' }) {
		return h('ul', { className: 'jab-search-results' }, items.map((item) => {
			const handle = provider ? item.key + ':' + item.id : String(item.id);
			const current = handle === selected;
			return h('li', { key: handle, className: 'jab-result-card', 'data-selected': current || undefined },
				h('button', { type: 'button', className: 'jab-result-select', onClick: () => select(item),
					'aria-label': t(action || (provider ? 'この商品を選ぶ' : 'この商品を挿入')) + ' — ' + item.name },
					h(ResultImage, { key: item.image || 'empty', image: item.image }),
					h('span', { className: 'jab-result-body' },
						h('span', { className: 'jab-result-meta' }, provider ? item.maker : 'ID ' + item.id),
						h('strong', { className: 'jab-result-title' }, item.name),
						provider && item.price && h('span', { className: 'jab-result-price' }, displayPrice(item.price)),
						h('span', { className: 'jab-result-action' }, t(current ? '選択済み' : action || (provider ? 'この商品を選ぶ' : '記事に追加'))))));
		}));
	}

	const normalText = (value = '') => value.normalize('NFKC').toLowerCase().replace(/[^\p{L}\p{N}]/gu, '');
	const modelsIn = (value = '') => (value.normalize('NFKC').toLowerCase().match(/[a-z0-9]+(?:[-_][a-z0-9]+)*/g) || [])
		.map(normalText).filter((word) => word.length >= 5 && /[a-z]/.test(word) && /[0-9]/.test(word));

	function sameProduct(first, candidate) {
		if (first.model && candidate.model && normalText(first.model) !== normalText(candidate.model)) return false;
		const a = (first.codes || []).map((code) => code.padStart(14, '0'));
		const b = (candidate.codes || []).map((code) => code.padStart(14, '0'));
		if (a.length && b.length) return a.some((code) => b.includes(code));
		const name = normalText(first.name);
		const model = normalText(first.model || candidate.model);
		return name.length >= 12 && name === normalText(candidate.name)
			&& modelsIn(first.name).some((word) => !model || word === model)
			&& (!first.maker || !candidate.maker || normalText(first.maker) === normalText(candidate.maker));
	}

	function SourceSearch({ pick, manual, store = '', storeOptions, initialQuery = '', onSearch }) {
		const id = useId();
		const [query, setQuery] = useState(initialQuery);
		const [results, setResults] = useState(null);
		const [busy, setBusy] = useState(false);
		const requestInProgress = useRef(null);
		useEffect(() => () => requestInProgress.current?.abort(), []);
		const stores = store ? [store] : Object.keys(storeOptions);
		const targets = stores.filter((key) => storeOptions[key].enabled);
		const term = query.trim();
		const label = store ? storeOptions[store].label : '';
		const settingsUrl = store === 'aliexpress' ? config.aliExpress?.settings : config.apiSettings;
		const settingsLink = settingsUrl ? new URL(settingsUrl) : null;
		if (settingsLink && store && store !== 'aliexpress') settingsLink.searchParams.set('store', store);

		async function search() {
			if (!term || !targets.length || requestInProgress.current) return;
			onSearch?.(term);
			const controller = new AbortController();
			requestInProgress.current = controller;
			setBusy(true);
			setResults(null);
			try {
				const groups = await Promise.all(targets.map(async (key) => {
					try {
						const response = await request('search', { provider: key, query: term }, controller.signal);
						return { key, items: response.items.filter((item) => item.normalUrl) };
					} catch (error) {
						return { key, items: [], error: error.message };
					}
				}));
				if (!controller.signal.aborted) setResults({ term, groups });
			} finally {
				if (requestInProgress.current === controller) {
					requestInProgress.current = null;
					setBusy(false);
				}
			}
		}

		function choose(key, row) {
			const matches = {};
			for (const group of results.groups) {
				if (group.key === key) continue;
				const candidates = group.items.filter((item) => item.normalUrl && sameProduct(row, item));
				if (candidates.length === 1) matches[group.key] = candidates[0];
			}
			pick({ store: key, result: row, term: results.term, matches, candidates: results.groups, onlyStore: Boolean(store) });
			setResults(null);
		}

		return h('section', { className: store ? 'jab-store-search' : 'jab-discovery', 'aria-labelledby': id },
			h('div', { className: store ? 'jab-store-search-heading' : 'jab-discovery-head' },
				h(store ? 'h4' : 'h3', { id }, store ? label + ' ' + t('で検索') : t('まとめて検索')),
				!store && h('button', { type: 'button', className: 'button', onClick: manual }, t('手動で登録'))),
			h('div', { className: store ? 'jab-store-search-content' : 'jab-discovery-panel' },
				h(SearchBar, { label: store ? label + ' ' + t('の商品を検索') : '商品名・型番・商品コード',
					placeholder: store ? hints[store].placeholder : '商品名で検索　例：Anker 充電器 65W',
					value: query, change: (next) => {
						requestInProgress.current?.abort();
						requestInProgress.current = null;
						setBusy(false);
						setQuery(next);
						setResults(null);
					}, submit: search, button: '検索', busy, disabled: !targets.length }),
				!targets.length && h('p', { className: 'jab-search-empty' },
					settingsLink && h('a', { href: settingsLink.href, target: '_blank', rel: 'noopener noreferrer' }, t('商品検索APIを設定する') + ' ↗︎')),
				store !== 'aliexpress' && term && (!targets.length || results?.groups.every((group) => !group.items.length)) &&
					h('button', { type: 'button', className: 'button jab-use-keyword', onClick: () => pick({ store, term, fallbackOnly: true }) },
						t(store ? 'この検索結果をリンク先にする' : 'この検索語で商品カードを作る')),
				busy && h('p', { role: 'status' }, t('商品を探しています…')),
				results && h('div', { className: 'jab-results-update' },
					h('p', { className: 'jab-result-summary', role: 'status' },
						'「' + results.term + '」 ' + results.groups.reduce((total, group) => total + group.items.length, 0) + ' ' + t('件')),
					results.groups.map(({ key, items, error }) => h('section', { key, className: 'jab-result-group' },
						!store && h('h4', null, storeOptions[key].label),
						items.length ? h(ResultGrid, { items, provider: key, action: store ? 'この商品をリンク先にする' : '', select: (row) => choose(key, row) })
							: h('p', { className: 'jab-search-empty' }, error || t('該当する商品がありません。商品名や型番を変えてお試しください。')),
						items.length > 0 && key === 'yahoo' && h('div', { className: 'jab-search-credit' }, h('a', { href: 'https://developer.yahoo.co.jp/sitemap/', style: { margin: '15px' } }, 'Webサービス by Yahoo! JAPAN')),
						items.length > 0 && key === 'rakuten' && h('div', { className: 'jab-search-credit' }, h('a', { href: 'https://developers.rakuten.com/', target: '_blank', rel: 'noopener noreferrer' }, 'Supported by Rakuten Developers')))))));
	}

	function catalogNotice(status, store) {
		if (!status || (!status.nameMissing && !['missing', 'unavailable'].includes(status.status))) return '';
		const reason = status.reasons?.[store] || Object.values(status.reasons || {})[0];
		const explanations = {
			settings: '商品検索APIの設定で、公開カードへの画像・価格の自動表示がオフです。',
			ordinary_link: store === 'rakuten' ? '楽天市場の公式画像・価格を掲載するには、商品検索APIの楽天市場タブで楽天アフィリエイトIDを設定し、購入リンクを「自動」または「楽天アフィリエイト」にします。'
				: 'この購入リンクでは公式の画像や価格を掲載できません。メディアライブラリの画像を選べます。',
			affiliate: store === 'rakuten' ? 'この商品の楽天アフィリエイトURLを取得できませんでした。商品検索APIの楽天市場タブで、楽天アフィリエイトIDを確認してください。'
				: 'このリンクで記事に掲載できる商品情報を取得できませんでした。',
			unmatched: '公式の商品情報と販売リンクが同じ商品を指すか確認できませんでした。',
		};
		return reason ? t(explanations[reason]) : '';
	}

	function LinkCheck({ destinations, refresh }) {
		const rows = Object.entries(destinations || {}).filter(([, row]) => row.check);
		if (!rows.length) return null;
		const labels = {
			matched: 'もしも適用済み', mismatch: 'もしもIDが不一致', normal: '通常リンク',
			other: '別の広告リンク', unregistered: 'もしもID未設定', unverified: 'もしもリンクを要確認',
			hidden: '非表示', missing: 'リンク未設定',
		};
		const hints = {
			mismatch: '公開リンクのIDを、発行元または設定で確認してください。',
			unregistered: '公開リンクにもしもIDがあります。設定のIDを登録すると照合できます。',
			unverified: '発行済みの広告リンクのURLを確認してください。',
		};
		return h('section', { className: 'jab-product-section jab-link-check', 'aria-label': t('公開時の購入リンク') },
			h('div', { className: 'jab-preview-heading' },
				h('h3', null, t('公開時の購入リンク')),
				refresh && h('button', { type: 'button', className: 'button button-small', onClick: refresh }, t('再確認'))),
			h('ul', { className: 'jab-link-states' }, rows.map(([store, { check, type }]) =>
				h('li', { key: store },
					h('strong', null, config.providers[store].label),
					h('span', { className: 'jab-link-badge', 'data-state': check.state }, check.state === 'other' ? type || t(labels.other) : t(labels[check.state])),
					(hints[check.state] || check.hint) && h('small', null, check.hint || t(hints[check.state]))))),
			h('details', null, h('summary', null, t('リンクの詳細')),
				h('ul', { className: 'jab-link-urls' }, rows.filter(([, row]) => row.check.url).map(([store, { check }]) =>
					h('li', { key: store }, h('strong', null, config.providers[store].label),
						check.aid && h('span', null, 'a_id ' + check.aid),
						h('code', { className: 'jab-checked-url' }, check.url)))),
				rows.some(([store]) => store !== 'aliexpress') && h('p', { className: 'jab-search-help' }, t('もしもアフィリエイトのクリックや成果は、もしものレポートで確認できます。')),
				rows.some(([store]) => store === 'aliexpress') && h('p', { className: 'jab-search-help' }, t('AliExpressのクリックや成果は、AliExpress Portalsで確認できます。')),
				config.affiliateSettings && h('a', { href: config.affiliateSettings, target: '_blank', rel: 'noopener noreferrer' }, t('アフィリエイト設定を開く'))));
	}

	function PreviewDate({ value, change }) {
		const [input, setInput] = useState(value);
		return h('details', { className: 'jab-preview-date' },
			h('summary', null, t('日付を指定してプレビュー')),
			h('div', { className: 'jab-preview-date-controls' },
				h('label', null, t('表示日時') + (config.timezone ? '（' + config.timezone + '）' : ''),
					h('input', { type: 'datetime-local', value: input, onChange: (event) => setInput(event.target.value) })),
				h('button', { className: 'button button-secondary', type: 'button', disabled: !input || input === value, onClick: () => change(input) }, t('この日時で表示')),
				value && h('button', { className: 'button', type: 'button', onClick: () => { setInput(''); change(''); } }, t('現在の表示に戻す'))),
			value && h('p', { className: 'jab-search-help', role: 'status' }, t('指定日時の表示を確認中です。実際の価格・在庫を予測する機能ではありません。')));
	}

	function DraftPreview({ value, selection, overrides, onDestinations, onListingName, onSales, checkSales, previewRef, onEditName, onPickImage, controls }) {
		const [state, setState] = useState(null);
		const [retry, setRetry] = useState(0);
		const [size, setSize] = useState('desktop');
		const [previewAt, setPreviewAt] = useState('');
		const [appearance, setAppearance] = useState('standard');
		const varied = ['ab', 'random'].includes(overrides.design?.displayMode || value.design?.displayMode || config.design.displayMode);
		const previewAppearance = varied ? appearance : '';
		const checked = useRef(0);
		useEffect(() => {
			if (!value.name && !selection) return;
			const controller = new AbortController();
			let timeout;
			function load(retries, delay) {
				timeout = setTimeout(async () => {
					try {
						const refreshSales = !previewAt && checkSales > checked.current;
						const { html, destinations, image } = await request('preview_draft', { id: value.id || 0, product: value, overrides, checkSales: refreshSales, previewAt, previewAppearance }, controller.signal);
						if (refreshSales) checked.current = checkSales;
						if (controller.signal.aborted) return;
						const pending = image?.refresh;
						setState({ html, value, overrides, previewAt, previewAppearance, image, destinations, pending: pending && retries > 0 });
						onDestinations(destinations);
						onListingName(image?.listingName || '');
						onSales(image?.sales || none);
						if (!previewAt && pending && retries) load(retries - 1, Math.min(30000, 2200 * 2 ** (5 - retries)));
					} catch (error) {
						if (!controller.signal.aborted) setState({ error: error.message, value, overrides, previewAt, previewAppearance });
					}
				}, delay);
			}
			load(5, 250);
			return () => { clearTimeout(timeout); controller.abort(); };
		}, [value, selection, overrides, retry, onDestinations, onListingName, onSales, checkSales, previewAt, previewAppearance]);
		const updated = state?.value === value && state?.overrides === overrides && state?.previewAt === previewAt && state?.previewAppearance === previewAppearance;
		useEffect(() => { if (updated && state.html) window.jimmyAffiliateBox?.refresh(previewRef.current); }, [updated, state?.html]);
		const image = updated ? state.image : null;
		useEffect(() => {
			if (previewAt || !image?.until) return undefined;
			const timeout = setTimeout(() => {
				setState(null);
				setRetry((current) => current + 1);
			}, Math.max(0, image.until * 1000 - Date.now() + 100));
			return () => clearTimeout(timeout);
		}, [image, previewAt]);
		const reasonStore = image?.reasons?.[selection?.store] ? selection.store : Object.keys(image?.reasons || {})[0];
		const reason = image?.reasons?.[reasonStore];
		const missingImage = ['unavailable', 'missing'].includes(image?.status);
		const missing = image?.nameMissing || missingImage;
		const notice = (missing && catalogNotice(image, reasonStore)) || (image?.status === 'hidden' ? ''
			: image?.status === 'pending' ? t(state.pending ? '公開用の商品画像を取得しています…' : '商品画像の取得を待っています。時間をおいて再確認できます。')
			: image?.status === 'missing' ? t('公開用の商品画像を取得できませんでした。公開画像を選ぶこともできます。')
			: image?.blockedImageUrl && image.status === 'unavailable' ? t('このカードには指定されたAmazonの画像URLを使用できません。公開画像を選べます。')
			: image?.refresh ? t('選んだ商品の情報を取得しています…')
			: image?.status === 'unavailable' && selection
				? t('公開カードに使える画像を確認できませんでした。メディアライブラリから画像を選べます。')
				: '');
		const incomplete = Boolean(updated && image?.nameMissing && missingImage && !image?.refresh);
		const priceMessage = {
			no_offer: 'Amazonから公開できる新品の価格が返りませんでした。',
			availability: 'Amazonから購入可能な商品の価格を確認できませんでした。',
			conditional: '会員限定など、条件付きの価格は商品カードへの掲載対象外です。',
			missing_amount: 'Amazonから日本円の価格が返りませんでした。',
		}[image?.priceReason || selection?.priceReason];
		const card = updated && state?.html && h('div', { className: 'jab-editor-preview', onClick: previewClick, onAuxClick: previewClick,
			onErrorCapture: (event) => { if (event.target.matches('.jab-images img')) event.target.hidden = true; },
			dangerouslySetInnerHTML: { __html: state.html } });
		return h(wp.element.Fragment, null, h('section', { className: 'jab-product-section jab-draft-preview', ref: previewRef, tabIndex: -1 },
			h('div', { className: 'jab-preview-heading' },
				h('h3', null, t('記事に表示される商品カード')),
				h('div', { className: 'jab-preview-modes', role: 'group', 'aria-label': t('カードを確認する画面サイズ') },
					[['desktop', 'パソコン'], ['phone', 'スマホ']].map(([key, label]) => h('button', {
						key, type: 'button', 'aria-pressed': size === key, onClick: () => setSize(key),
					}, t(label))))),
			varied && h('div', { className: 'jab-card-preview-appearance' }, h('span', null, t('表示を確認するデザイン')),
				h(AppearancePicker, { value: appearance, change: setAppearance, preview: true })),
			updated && state.html?.includes('jab-button-sale-caption') && h('button', { type: 'button', className: 'button',
				onClick: () => window.jimmyAffiliateBox?.replaySaleMessages(previewRef.current) }, t('セール文言を再生')),
			(!value.name && !selection)
				? h('p', { className: 'jab-draft-placeholder' }, t('商品を選ぶか商品名を入力すると、公開カードを確認できます。'))
				: updated && state.error
					? h('div', null, h('p', { role: 'alert' }, state.error), h('button', { className: 'button', type: 'button',
						onClick: () => { setState(null); setRetry(retry + 1); } }, t('再読み込み')))
					: h('div', { 'aria-busy': !updated, className: 'jab-preview-frame', 'data-size': size },
						selection && (!updated || incomplete) && h('div', { className: 'jab-selected-offer', role: 'status' },
							h(ResultImage, { key: selection.image, image: selection.image }),
							h('div', null, h('span', { className: 'jab-muted' }, t('選択した商品') + ' · ' + config.providers[selection.store].label),
								h('strong', null, selection.name), selection.price && h('span', null, displayPrice(selection.price)))),
						incomplete && h('strong', { className: 'jab-incomplete-heading' }, t('記事に表示する商品名と画像が見つかりませんでした')),
						notice && h('p', { className: 'jab-search-help', role: 'status' }, notice),
						updated && priceMessage && h('p', { className: 'jab-search-help', role: 'status' }, t(priceMessage)),
						(image?.nameMissing || (missingImage && onPickImage)) && h('div', { className: 'jab-preview-actions' },
							image.nameMissing && h('button', { className: 'button', type: 'button', onClick: onEditName }, t('公開する商品名を入力')),
							missingImage && onPickImage && h('button', { className: 'button', type: 'button', onClick: onPickImage }, t('公開する画像を選ぶ'))),
						reason === 'settings' && image?.status === 'unavailable' && config.apiSettings &&
							h('a', { href: reasonStore === 'aliexpress' ? config.aliExpress.settings : config.apiSettings + '&store=' + encodeURIComponent(reasonStore),
								target: '_blank', rel: 'noopener noreferrer' }, t('このECサイトの設定を開く')),
						image?.refresh && !state.pending &&
							h('button', { type: 'button', className: 'button', onClick: () => setRetry(retry + 1) }, t('画像を再確認')),
						card || h('p', { role: 'status', className: 'jab-draft-placeholder' }, t('プレビューを読み込んでいます…'))),
			controls,
			(value.name || selection) && h(PreviewDate, { value: previewAt, change: setPreviewAt })),
			updated && !value.manual && h(LinkCheck, { destinations: state.destinations, refresh: () => { setState(null); setRetry(retry + 1); } }));
	}

	function shopSearch(store, term) {
		const keyword = encodeURIComponent(term);
		return {
			amazon: 'https://www.amazon.co.jp/s?k=' + keyword,
			rakuten: 'https://search.rakuten.co.jp/search/mall/' + keyword + '/',
			yahoo: 'https://shopping.yahoo.co.jp/search?p=' + keyword,
		}[store];
	}

	function resetDestination(button, store, term) {
		const url = (term && shopSearch(store, term)) || '';
		const next = { ...button, url, origin: 'search', searchPage: Boolean(url), normalFallback: Boolean(url),
			affiliateUrl: '', nativeUrl: '', snippet: '', permitted: false };
		if (!next.explicitMode) delete next.mode;
		if (!url) next.enabled = false;
		return next;
	}

	function SearchAd({ button, save }) {
		const [url, setUrl] = useState(button.affiliateUrl || '');
		const [allowed, setAllowed] = useState(Boolean(button.permitted));
		let valid = false;
		try {
			const parsed = new URL(url);
			valid = parsed.protocol === 'https:' && !parsed.username && !parsed.password;
		} catch {
			// A full URL is required.
		}
		return h('details', { className: 'jab-search-ad' },
			h('summary', null, t('発行済みの広告URLを使う')),
			h('p', { className: 'jab-search-help' }, t('この検索結果ページを対象に、ASPの広告作成画面で発行したURLを貼り付けます。')),
			h('label', null, t('検索結果の広告URL'), h('input', { type: 'url', value: url,
				onChange: (event) => setUrl(event.target.value), onKeyDown: (event) => {
					if (event.key === 'Enter') event.preventDefault();
				} })),
			h('label', null, h('input', { type: 'checkbox', checked: allowed, onChange: (event) => setAllowed(event.target.checked) }),
				t('ASPの規約で、このURLを商品カードのボタンに掲載できます')),
			h('button', { type: 'button', className: 'button', disabled: !valid || !allowed,
				onClick: () => save({ mode: 'custom', permitted: true, affiliateUrl: url.trim() }) }, t('広告URLを適用')),
			button.affiliateUrl && h('button', { type: 'button', className: 'button', onClick: () => {
				setUrl(''); setAllowed(false); save({ mode: 'normal', permitted: false, affiliateUrl: '' });
			} }, t('通常リンクに戻す')));
	}


	const directAffiliate = (item) => item?.normalUrl && item.affiliateUrl;

	function variantFromRow(row, candidates) {
		const option = { asin: row.id, jan: row.codes?.find((code) => code.length === 8 || code.length === 13) || '',
			attributes: row.attributes, buttons: { amazon: { url: row.normalUrl, nativeUrl: directAffiliate(row) ? row.affiliateUrl : '' } } };
		for (const group of candidates || []) {
			if (group.key === 'amazon' || !row.codes?.length) continue;
			const matches = group.items.filter((item) => item.key === productKeys[group.key] && item.normalUrl &&
				item.codes?.some((code) => row.codes.some((other) => other.padStart(14, '0') === code.padStart(14, '0'))));
			if (matches.length === 1) {
				option[productKeys[group.key]] = matches[0].id;
				option.buttons[group.key] = { url: matches[0].normalUrl, nativeUrl: directAffiliate(matches[0]) ? matches[0].affiliateUrl : '' };
			}
		}
		return option;
	}

	function VariantSwatch({ name, color, change }) {
		const [draft, setDraft] = useState(null);
		const input = draft ?? color;
		const invalid = Boolean(input && (input.length !== 7 || !fullHex(input)));
		return h('li', { className: 'jab-swatch-setting' },
			h('span', null, name),
			h('input', { type: 'color', value: fullHex(color, '#666666'), 'aria-label': name + t('の色見本を選ぶ'),
				onChange: (event) => { setDraft(null); change(event.target.value); } }),
			h('input', { type: 'text', value: input, maxLength: 7, placeholder: '#526071', autoComplete: 'off',
				'aria-label': name + t('のカラーコード'), 'aria-invalid': invalid,
				onChange: (event) => {
					const code = event.target.value.trim();
					setDraft(code);
					if (!code || (code.length === 7 && fullHex(code))) change(code);
				} }),
			(color || draft) && h('button', { className: 'button-link', type: 'button',
				onClick: () => { setDraft(null); change(''); } }, t('解除')),
			invalid && h('small', { className: 'jab-swatch-error' }, t('#から始まる6桁のカラーコードを入力してください。')));
	}

	function VariantSettings({ value, change, picked, storeOptions }) {
		const current = useRef(value);
		const controller = useRef(null);
		const autoLoad = useRef(null);
		const discovered = useRef([]);
		const [busy, setBusy] = useState(false);
		const [notice, setNotice] = useState('');
		const [page, setPage] = useState(0);
		const [pages, setPages] = useState(1);
		const [choice, setChoice] = useState('');
		const asin = value.catalogProvider === 'amazon' ? value.asin : '';
		const canSearch = Boolean(storeOptions.amazon.enabled);
		const variants = value.variants || [];
		current.current = value;

		async function load(next) {
			clearTimeout(autoLoad.current);
			const requestController = new AbortController();
			controller.current?.abort();
			controller.current = requestController;
			setBusy(true);
			setNotice('');
			try {
				const result = await request('variations', { asin, page: next }, requestController.signal);
				if (requestController.signal.aborted || current.current.asin !== asin) return;
				const options = next === 1 ? [] : discovered.current;
				const all = new Map(options.map((row) => [row.id, row]));
				for (const row of result.items) {
					if (row.normalUrl && Object.keys(row.attributes || {}).length) all.set(row.id, row);
				}
				const saved = current.current.variants || [];
				const base = saved.find((row) => row.asin === asin) || all.get(asin);
				discovered.current = [...all.values()];
				setPage(next);
				setPages(result.pages);
				if (!base) {
					setNotice(t(next < result.pages ? '選んだ商品を含む組み合わせを探しています。' : '選んだ商品に追加できる色・容量は見つかりませんでした。'));
					return;
				}
				// One response may cover only part of a product family. Keep saved links and order.
				const dimensions = Object.keys(base.attributes).sort();
				const signature = (row) => JSON.stringify(dimensions.map((key) => row.attributes[key]));
				const seen = new Set(saved.map(signature));
				const collected = new Map(saved.map((row) => [row.asin, row]));
				for (const row of [all.get(asin), ...discovered.current]) {
					if (collected.size >= 20) break;
					if (!row || collected.has(row.id) || Object.keys(row.attributes).sort().join(',') !== dimensions.join(',')) continue;
					if (seen.has(signature(row))) continue;
					seen.add(signature(row));
					collected.set(row.id, variantFromRow(row, picked?.candidates));
				}
				if (collected.size > 1 && collected.size > saved.length) {
					change({ ...current.current, variants: [...collected.values()], variantDefault: current.current.variantDefault || asin });
					setNotice(t('色・容量を追加しました。プレビューで切り替えられます。'));
				} else {
					setNotice(t('選んだ商品に追加できる色・容量は見つかりませんでした。'));
				}
			} catch (error) {
				if (!requestController.signal.aborted) setNotice(error.message);
			} finally {
				if (controller.current === requestController) setBusy(false);
			}
		}

		useEffect(() => {
			discovered.current = [];
			setChoice('');
			setPage(0);
			setPages(1);
			setBusy(false);
			setNotice('');
			autoLoad.current = canSearch && asin && picked?.id === asin && !current.current.variants?.length
				? setTimeout(() => { void load(1); }, 2150) : null;
			return () => { clearTimeout(autoLoad.current); controller.current?.abort(); };
		}, [asin, canSearch]);

		if (!asin || (!canSearch && variants.length < 2)) return null;
		const other = variants.find((item) => item.asin === choice);
		const optionName = (item) => Object.values(item.attributes).join(' / ');
		const colors = [...new Set(variants.map((item) => item.attributes.color).filter(Boolean))];
		function setSwatch(name, color) {
			const swatches = { ...current.current.variantSwatches, [name]: color };
			if (!color) delete swatches[name];
			change({ ...current.current, variantSwatches: swatches });
		}
		function chooseListing(store, selected) {
			const button = selected?.normalUrl ? { url: selected.normalUrl, nativeUrl: directAffiliate(selected) ? selected.affiliateUrl : '' } : undefined;
			const next = { ...other, [productKeys[store]]: button && selected.key === productKeys[store] ? selected.id : '',
				buttons: { ...other.buttons, [store]: button } };
			if (selected && !next[productKeys[store]]) {
				setNotice(t('この検索結果からは商品を特定できませんでした。販売ショップの商品を選んでください。'));
				return;
			}
			change({ ...current.current, variants: variants.map((row) => row.asin === choice ? next : row) });
			setNotice(t(button ? 'この組み合わせのリンク先を設定しました。' : 'この組み合わせのリンクを検索結果に戻しました。'));
		}
		return h('details', { className: 'jab-product-section jab-variant-settings' },
			h('summary', null, t('色・容量など') + (variants.length > 1 ? ' · ' + variants.length + ' ' + t('種類') : '')),
			h('p', null, t('同じ商品の色や容量を、ひとつのカードで選べるようにします。')),
			canSearch && h('button', { className: 'button', type: 'button', disabled: busy || variants.length >= 20, onClick: () => { void load(1); } }, t('Amazonから色・容量を取得')),
			page > 0 && page < pages && variants.length < 20 && h('button', { className: 'button', type: 'button', disabled: busy, onClick: () => { void load(page + 1); } }, t('次の組み合わせを取得')),
			h('p', { className: 'jab-search-help', role: 'status' }, busy ? t('色・容量を取得しています…') : notice),
			variants.length > 1 && h(wp.element.Fragment, null,
				colors.length > 1 && h('label', { className: 'jab-control' }, t('カラーの表示'),
					h('select', { value: value.colorFormat || 'both', onChange: (event) => change({ ...value, colorFormat: event.target.value }) },
						[['dot', '色見本だけ'], ['name', '色名だけ'], ['both', '両方']].map(([style, label]) =>
							h('option', { key: style, value: style }, t(label))))),
				colors.length > 1 && h('details', { className: 'jab-swatch-settings', key: asin },
					h('summary', null, t('色見本を設定')),
					h('p', null, t('メーカーの色に合わせて設定できます。色見本がない色は色名を表示します。')),
					h('ul', null, colors.map((name) => h(VariantSwatch, { key: name, name,
						color: Object.hasOwn(value.variantSwatches || none, name) ? value.variantSwatches[name] : '',
						change: (color) => setSwatch(name, color) })))),
				h('label', { className: 'jab-control' }, t('組み合わせごとの楽天市場・Yahoo!ショッピング'),
					h('select', { value: choice, onChange: (event) => setChoice(event.target.value) },
						h('option', { value: '' }, t('組み合わせを選ぶ')),
						variants.filter((item) => item.asin !== asin).map((item) => h('option', { key: item.asin, value: item.asin }, optionName(item))))),
				other && ['rakuten', 'yahoo'].map((store) => h('div', { key: choice + store, className: 'jab-destination-settings' },
					h('p', null, t(other[productKeys[store]] ? '商品ページへ' : '検索結果へ'),
						other[productKeys[store]] && h('button', { className: 'button-link', type: 'button', onClick: () => chooseListing(store, null) }, ' ' + t('選択を解除'))),
					h(SourceSearch, { store, storeOptions, initialQuery: [value.keywords || value.name, optionName(other)].join(' '),
						pick: ({ result }) => { if (result) chooseListing(store, result); } }))),
				h('p', null, h('button', { className: 'button-link', type: 'button', onClick: () => {
					clearTimeout(autoLoad.current);
					controller.current?.abort();
					discovered.current = [];
					setPage(0);
					setChoice('');
					setBusy(false);
					change({ ...value, variants: [], variantDefault: '', variantSwatches: {} });
					setNotice(t('色・容量の選択を外しました。'));
				} }, t('カードから色・容量の選択を外す')))));
	}

	function AliExpressLink({ button, status, id, update, search }) {
		const options = config.aliExpress || none;
		const [url, setUrl] = useState(button.url || '');
		const [promotion, setPromotion] = useState('');
		const [manual, setManual] = useState(false);
		const [open, setOpen] = useState(Boolean(button.affiliateUrl));
		const [busy, setBusy] = useState(false);
		const [error, setError] = useState('');
		const pending = useRef(null);
		const apply = useRef(update);
		apply.current = update;
		useEffect(() => () => pending.current?.abort(), []);
		useEffect(() => {
			if (button.url) setUrl(button.url);
		}, [button.url]);

		async function register() {
			if (pending.current) return;
			const controller = new AbortController();
			pending.current = controller;
			setBusy(true);
			setError('');
			try {
				const link = await request(manual ? 'aliexpress_register' : 'aliexpress_generate', {
					id, url: url.trim(), ...(manual ? { affiliateUrl: promotion.trim() } : {}),
				}, controller.signal);
				if (!controller.signal.aborted) {
					apply.current({ ...link, mode: 'aliexpress', enabled: true, origin: 'manual' });
					setUrl(link.url);
					setPromotion('');
				}
			} catch (failure) {
				if (!controller.signal.aborted) setError(failure.message);
			} finally {
				pending.current = null;
				if (!controller.signal.aborted) setBusy(false);
			}
		}

		const saved = Boolean(button.url && button.affiliateUrl);
		const published = Boolean(saved && status?.type === options.modeLabel);
		return h('section', { className: search ? 'jab-ali-product' : 'jab-product-section jab-product-extra jab-ali-product' },
			h('div', { className: 'jab-preview-heading' }, h('h3', null, 'AliExpress'),
				h('button', { type: 'button', className: 'button', 'aria-expanded': open, onClick: () => setOpen(!open) }, t(search ? 'URLから登録' : 'AliExpressのボタンを追加'))),
			saved && h('label', { className: 'jab-store-toggle' }, h('input', { type: 'checkbox', checked: Boolean(button.enabled), disabled: busy,
				'aria-label': t('AliExpress のボタンを表示'), onChange: (event) => update({ enabled: event.target.checked }) }), t('表示する')),
			search,
			saved && !open && h('div', { className: 'jab-ali-actions' },
				h('span', { role: 'status', className: 'jab-ali-state' }, t(published ? '公開時に広告リンクを使用' : button.enabled ? '広告URLを登録済み' : '購入ボタンを非表示')),
				h('button', { type: 'button', className: 'button-link', onClick: () => { update({ url: '', affiliateUrl: '', enabled: false }); setUrl(''); } }, t('このリンクを解除'))),
			open && h('div', { className: 'jab-ali-inputs' },
				saved && h('div', { className: 'jab-ali-actions' },
					h('span', { role: 'status', className: 'jab-ali-state' }, t(published ? '公開時に広告リンクを使用' : button.enabled ? '広告URLを登録済み' : '購入ボタンを非表示')),
					h('button', { type: 'button', className: 'button-link', disabled: busy, onClick: () => {
						update({ url: '', affiliateUrl: '', enabled: false });
						setUrl(''); setPromotion(''); setError(''); setManual(false); setOpen(false);
					} }, t('このリンクを解除'))),
				h('label', { className: 'jab-control' }, t('AliExpressの商品ページのURL'),
					h('input', { type: 'url', maxLength: 4096, value: url, disabled: busy, placeholder: 'https://www.aliexpress.com/item/…',
						onChange: (event) => { setUrl(event.target.value); setError(''); } })),
				saved && url.trim() !== button.url && h('small', null, t('変更した商品ページには、新しい広告リンクを登録してください。')),
				manual && h('label', { className: 'jab-control' }, t('Portalsが発行した広告URL'),
					h('input', { type: 'url', maxLength: 4096, value: promotion, disabled: busy, placeholder: 'https://s.click.aliexpress.com/e/…',
						onChange: (event) => { setPromotion(event.target.value); setError(''); } })),
				h('div', { className: 'jab-ali-actions' },
					(manual || options.configured) && h('button', { type: 'button', className: 'button button-primary', disabled: busy || !url.trim() || (manual && !promotion.trim()), onClick: register },
						t(busy ? '確認しています…' : manual ? '広告URLを登録' : '広告リンクを作成')),
					(manual || options.configured) && h('button', { type: 'button', className: 'button-link', disabled: busy, onClick: () => { setManual(!manual); setError(''); } },
						t(manual ? 'URLから作成する' : '発行済みの広告URLを使う')),
					!manual && !options.configured && h('button', { type: 'button', className: 'button', onClick: () => setManual(true) }, t('発行済みの広告URLを使う')),
					!options.configured && options.settings && h('a', { href: options.settings, target: '_blank', rel: 'noopener noreferrer' }, t('API設定を開く')),
					manual && options.portals && h('a', { href: options.portals, target: '_blank', rel: 'noopener noreferrer' }, t('AliExpress Portalsを開く'))),
				error && h('p', { role: 'alert', className: 'jab-search-error' }, error)));
	}

	function ProductForm({ value, change, save, busy, overrides = none, insert = false, inline = false, admin = false, dirty = false }) {
		const previewRef = useRef(null);
		const titleErrorId = useId();
		const titleInput = useRef(null);
		const [selection, setSelection] = useState(null);
		const [listingName, setListingName] = useState('');
		const [sales, setSales] = useState(none);
		const [checkSales, setCheckSales] = useState(0);
		const [listTitleError, setListTitleError] = useState(false);
		const listTitleInput = useRef(null);
		const [lastSearch, setLastSearch] = useState(null);
		const [storeOptions, setStoreOptions] = useState(config.providers);
		const manualOpen = Boolean(value.manual);
		const [titleError, setTitleError] = useState(false);
		const [flyerError, setFlyerError] = useState(false);
		const workspaceRef = useRef(null);
		const [manualUrl, setManualUrl] = useState('');
		const [manualError, setManualError] = useState('');
		useEffect(() => {
			let controller;
			function refresh() {
				controller?.abort();
				controller = new AbortController();
				request('providers', {}, controller.signal).then(setStoreOptions).catch(() => {});
			}
			window.addEventListener('focus', refresh);
			return () => { window.removeEventListener('focus', refresh); controller?.abort(); };
		}, []);
		const [destinations, setDestinations] = useState(none);
		const [customOpen, setCustomOpen] = useState(false);
		const [customName, setCustomName] = useState('');
		const [customUrl, setCustomUrl] = useState('');
		const [customError, setCustomError] = useState('');
		const [linkNotice, setLinkNotice] = useState('');
		const providers = Object.keys(productKeys);
		const retailers = providers.filter((key) => key !== 'aliexpress');
		const buttons = mergeButtons(config.buttons, value.buttons, overrides.buttons);
		const design = { ...config.design, ...value.design };
		function focusPreview() {
			window.requestAnimationFrame(() => previewRef.current?.focus());
		}
		function focusTitle() {
			titleInput.current?.focus();
		}
		function media() {
			if (!wp.media) return;
			const frame = wp.media({ title: t('商品画像を選択'), button: { text: t('この画像を使う') },
				multiple: true, library: { type: 'image' } });
			frame.on('select', () => change({ ...value, images: frame.state().get('selection').map((image) => image.id) }));
			frame.open();
			frame.content.mode('browse');
		}

		function pick({ store, href, result, term, matches, candidates, onlyStore, fallbackOnly, ...ids }) {
			setLinkNotice('');
			const next = { ...value, ...ids, buttons: { ...value.buttons } };
			if (href) {
				if (!next.catalogProvider && providers.includes(store)) next.catalogProvider = store;
				next.buttons[store] = { ...value.buttons?.[store], origin: 'manual', url: href, enabled: true, searchPage: false, normalFallback: true,
					...(value.buttons?.[store]?.url !== href ? { mode: value.buttons?.[store]?.explicitMode ? value.buttons[store].mode : (providers.includes(store) ? 'auto' : 'normal'), affiliateUrl: '', nativeUrl: '', snippet: '', permitted: false } : {}) };
				change(next);
				focusPreview();
				return;
			}
			const previous = mergeButtons(config.buttons, value.buttons);
			if (result && !result.normalUrl) { setLinkNotice(t('商品ページを確認できませんでした。')); return; }
			const hasPrimary = Boolean(selection || value.catalogTitle || value.displayName || value.manual || (value.name && !value.keywords));
			if (onlyStore && result && hasPrimary) {
				const before = previous[store];
				const mode = store === 'aliexpress' ? store : value.imported && before.mode === 'normal' && !before.explicitMode ? 'auto' : before.mode;
				const storeKey = productKeys[store];
				const currentId = value[storeKey];
				const sameListing = currentId === result.id && before.url === result.normalUrl;
				const sameVariant = (selection?.store === value.catalogProvider && sameProduct(selection, result)) ||
					(value.jan && result.codes?.some((code) => code.padStart(14, '0') === value.jan.padStart(14, '0')));
				const useAffiliate = directAffiliate(result);
				next.buttons[store] = { ...value.buttons?.[store], url: result.normalUrl, enabled: true, searchPage: false,
					origin: 'individual', mode, normalFallback: true };
				if (!sameListing) {
					Object.assign(next.buttons[store], { affiliateUrl: '', nativeUrl: '', snippet: '', permitted: false });
				}
				if (useAffiliate) next.buttons[store][store === 'aliexpress' ? 'affiliateUrl' : 'nativeUrl'] = result.affiliateUrl;
				const sources = new Set(value.catalogSources || []);
				const primary = value.catalogProvider || value.catalogSources?.[0];
				if (result.key === storeKey) {
					next[storeKey] = result.id;
					sources.add(store);
				} else {
					delete next[storeKey];
					sources.delete(store);
				}
				if (store === primary && sameListing && store !== 'amazon' && !value.displayName) {
					next.displayName = result.name;
					next.editorTitle = result.name;
				}
				if (store === primary && !sameListing) {
					next.catalogProvider = store;
					next.jan = result.codes?.find((code) => code.length === 8 || code.length === 13) || '';
					if (!sameVariant) {
						next.keywords = term;
						for (const other of providers) {
							if (other === store) continue;
							const button = next.buttons[other];
							if (button?.origin === 'match' || (button?.origin === 'search' && !button.affiliateUrl && !button.snippet)) {
								next.buttons[other] = resetDestination(button, other, term);
							}
						}
						for (const other of sources) {
							if (other !== store) { sources.delete(other); delete next[productKeys[other]]; }
						}
					}
					setSelection({ ...result, store, query: term });
					next.editorTitle = result.name;
					next.displayName = store === 'amazon' ? '' : result.name;
					next.maker = store === 'amazon' ? '' : result.maker || '';
					next.variants = [];
					next.variantDefault = '';
					next.variantSwatches = {};
				}
				next.catalogSources = [...sources];
				change(next);
				return;
			}
			if (fallbackOnly) {
				if (store) { editKeyword(store, term); return; }
				for (const key of store ? [store] : retailers) {
					if (previous[key]?.affiliateUrl || previous[key]?.snippet || (previous[key]?.url && !previous[key]?.searchPage)) continue;
					next.buttons[key] = { ...value.buttons?.[key], url: shopSearch(key, term), origin: 'search', searchPage: true, normalFallback: true };
				}
				change({ ...next, name: value.name || term, keywords: value.keywords || term });
				focusPreview();
				return;
			}
			const chosen = { ...matches, [store]: result };
			const baseWord = term.trim();
			const sameBase = value.catalogProvider === store && value[result.key] === result.id;
			const defaultName = store === 'amazon' ? baseWord : Array.from(result.name).slice(0, 120).join('');
			next.name = value.listTitle ?? (hasPrimary && !legacyName(value.name) && value.name ? value.name : defaultName);
			next.catalogTitle = true;
			next.manual = false;
			next.editorTitle = sameBase && value.displayName ? value.displayName : result.name;
			if (store !== 'amazon' && !next.displayName) next.displayName = result.name;
			if (!sameBase) {
				next.displayName = store === 'amazon' ? '' : result.name;
				next.maker = store === 'amazon' ? '' : result.maker || '';
				next.variants = [];
				next.variantDefault = '';
				next.variantSwatches = {};
			}
			setTitleError(false);
			next.keywords = baseWord;
			next.catalogProvider = store;
			if (!sameBase) {
				next.jan = result.codes?.find((code) => code.length === 8 || code.length === 13) || '';
			}
			const catalog = [];
			for (const key of providers) {
				const item = chosen[key];
				const before = previous[key];
				const existing = value.buttons?.[key] || {};
				const direct = item?.normalUrl;
				if (key !== store && !direct && existing.origin === 'manual' && existing.url) {
					if (sameBase && value.catalogSources?.includes(key)) catalog.push(key);
					if (!sameBase) {
						next[productKeys[key]] = '';
						setLinkNotice(t('手動で登録したリンクは残しています。選んだ商品と一致するか確認してください。'));
					}
					continue;
				}
				if (key === 'aliexpress' && !direct) {
					if (!sameBase) {
						next.aliexpressId = '';
						if (['chosen', 'match', 'individual'].includes(existing.origin)) next.buttons[key] = resetDestination(existing, key, '');
					} else if (value.catalogSources?.includes(key)) catalog.push(key);
					continue;
				}
				if (sameBase && !direct && key !== store && before.url && !before.searchPage) {
					if (value.catalogSources?.includes(key)) catalog.push(key);
					continue;
				}
				const destination = direct || shopSearch(key, baseWord);
				const unchanged = destination === before.url;
				const mode = key === 'aliexpress' ? key : value.imported && before.mode === 'normal' && !before.explicitMode ? 'auto' : before.mode;
				const nativeLink = directAffiliate(item);
				next.buttons[key] = {
					...existing, url: destination, origin: direct ? (key === store ? 'chosen' : 'match') : 'search',
					searchPage: !direct, ...(existing.mode !== undefined || mode !== before.mode ? { mode } : {}), normalFallback: true, enabled: key === store || (existing.enabled ?? before.enabled),
				};
				if (!unchanged && (before.affiliateUrl || before.nativeUrl || before.snippet)) {
					Object.assign(next.buttons[key], { affiliateUrl: '', nativeUrl: '', snippet: '', permitted: false });
				}
				if (nativeLink) next.buttons[key][key === 'aliexpress' ? 'affiliateUrl' : 'nativeUrl'] = item.affiliateUrl;
				next[productKeys[key]] = direct && item.key === productKeys[key] ? item.id : '';
				if (next[productKeys[key]]) catalog.push(key);
			}
			next.catalogSources = catalog;
			change(next);
			setSelection({ ...result, store, query: baseWord, candidates });
			focusPreview();
		}

		const hasImage = Boolean(value.images?.length || value.imageUrls?.length);
		const titleField = 'displayName';
		const title = value.editorTitle ?? (value.displayName || (value.catalogTitle ? selection?.name || listingName : '') ||
			(legacyName(value.name) ? value.keywords : value.name) || '');
		const listTitle = value.listTitle ?? ((legacyName(value.name) ? value.keywords || value.displayName : value.name) || '');
		function legacyName(name) { return /^(?:Amazon|楽天市場|Yahoo!ショッピング|AliExpress)\s*\/\s*\S+$/u.test(name || ''); }
		const foundTitle = selection?.name || listingName;
		const showFields = Boolean(value.name || Object.keys(value.buttons || {}).length || manualOpen || value.id && value.visibility !== 'auto-draft');

		function updateTitle(text) {
			setTitleError(false);
			change({ ...value, editorTitle: text, [titleField]: value.catalogTitle && value.catalogProvider === 'amazon' && text.trim() === foundTitle ? '' : text,
				name: value.listTitle ?? (value.manual && (!value.name || !value.id && value.autoListTitle) ? text : value.name),
				autoListTitle: value.manual && !value.id && !value.listTitle });
		}

		function commit(action, scope) {
			const invalidSwatch = workspaceRef.current?.querySelector('.jab-swatch-setting input[aria-invalid="true"]');
			if (invalidSwatch) {
				for (let parent = invalidSwatch.closest('details'); parent; parent = parent.parentElement?.closest('details')) {
					parent.open = true;
				}
				invalidSwatch.focus();
				return;
			}
			if (!title.trim()) {
				setTitleError(true);
				focusTitle();
				return;
			}
			if (!inline && scope !== 'article' && !listTitle.trim()) {
				setListTitleError(true);
				listTitleInput.current?.focus();
				return;
			}
			if (design.displayMode === 'flyer_dates' && (!design.flyerStart || !design.flyerEnd || design.flyerStart > design.flyerEnd)) {
				setFlyerError(true);
				workspaceRef.current?.querySelector('.jab-card-preview-controls [name="flyerStart"]')?.focus();
				return;
			}
			action(title.trim(), scope, listTitle.trim());
		}

		function updateButton(store, updates) {
			const button = { ...value.buttons?.[store], ...updates };
			if (button.mode === undefined) delete button.mode;
			const next = { ...value, buttons: { ...value.buttons, [store]: button } };
			if (store === 'aliexpress' && updates.url !== undefined && updates.url !== value.buttons?.[store]?.url) {
				next.aliexpressId = '';
				next.catalogSources = (value.catalogSources || []).filter((source) => source !== store);
			}
			change(next);
		}

		function clearDestination(store) {
			const keyword = value.keywords || lastSearch?.term || title;
			const next = { ...value, buttons: { ...value.buttons, [store]: resetDestination(value.buttons?.[store], store, keyword) } };
			if (store !== value.catalogProvider) {
				next[productKeys[store]] = '';
				next.catalogSources = (value.catalogSources || []).filter((source) => source !== store);
			}
			change(next);
			setLinkNotice(config.providers[store].label + ' ' + t('の商品選択を解除しました。'));
		}

		function editKeyword(store, keyword) {
			if (!keyword.trim()) return;
			const term = keyword.trim();
			const url = shopSearch(store, term);
			if (url === buttons[store].url) return;
			change({ ...value, name: value.name || term, keywords: value.keywords || term, buttons: { ...value.buttons,
				[store]: { ...value.buttons?.[store], url, searchPage: true, normalFallback: true, affiliateUrl: '', nativeUrl: '', snippet: '', permitted: false } } });
		}

		function addCustom() {
			let url;
			try { url = new URL(customUrl); } catch { /* Show the inline validation below. */ }
			if (!customName.trim() || !url || !['http:', 'https:'].includes(url.protocol) || url.username || url.password) {
				setCustomError(t('ボタン名と、https:// などで始まるリンク先を入力してください。'));
				return;
			}
			let index = 1;
			while (buttons['custom-' + index]) index++;
			if (Object.keys(buttons).length >= 20) {
				setCustomError(t('追加できるボタンの上限に達しました。'));
				return;
			}
			change({ ...value, buttons: { ...value.buttons,
				['custom-' + index]: { label: customName.trim(), url: url.href, enabled: true, mode: 'normal', order: 5 + index } } });
			setCustomName(''); setCustomUrl(''); setCustomError(''); setCustomOpen(false);
		}
		const origins = { chosen: '選んだ商品', match: '同じ商品を自動で選択', individual: '選び直した商品',
			manual: '入力したリンク' };
		const titleControl = h('label', { className: 'jab-control jab-product-title' },
			h('span', null, t('カードに表示する商品名'), h('small', { className: 'jab-required', 'aria-hidden': true }, t('必須'))),
			h('textarea', { ref: titleInput, rows: 2, value: title, required: true, 'aria-invalid': titleError || undefined,
				'aria-describedby': titleError ? titleErrorId : undefined, onChange: (event) => updateTitle(event.target.value) }));
		const customRows = Object.entries(buttons).filter(([key, button]) =>
			(!manualOpen || Object.hasOwn(value.buttons || none, key) || Object.hasOwn(overrides.buttons || none, key)) &&
			(key.startsWith('custom-') || key === 'official' && button.url));
		const customControls = h('section', { className: 'jab-product-section' },
			h('h3', null, t('カスタムボタン')),
			customRows.map(([key, button]) => h('div', { key, className: 'jab-custom-row' },
				h(Fields, { schema: { label: 'ボタンの文言', url: 'リンク先URL' }, value: button, change: (next) => updateButton(key, next) }),
				h('label', { className: 'jab-store-toggle' }, h('input', { type: 'checkbox', checked: Boolean(button.enabled),
					onChange: (event) => updateButton(key, { enabled: event.target.checked }) }), t('表示')),
				h('button', { type: 'button', className: 'button-link', onClick: () => {
					if (config.buttons[key]) updateButton(key, { enabled: false, url: '', affiliateUrl: '', snippet: '' });
					else change({ ...value, buttons: patch(value.buttons, key, undefined) });
				} }, t('このボタンを削除')))),
			!customOpen && h('button', { type: 'button', className: 'button', onClick: () => setCustomOpen(true) }, t('ボタンを追加')),
			customOpen && h('div', { className: 'jab-custom-button' },
				h('label', null, t('ボタンの文言'), h('input', { type: 'text', value: customName, placeholder: t('例 公式サイトを見る'), onChange: (event) => setCustomName(event.target.value) })),
				h('label', null, t('リンク先URL'), h('input', { type: 'url', value: customUrl, onChange: (event) => setCustomUrl(event.target.value) })),
				h('button', { type: 'button', className: 'button', onClick: addCustom }, t('追加する')),
				h('button', { type: 'button', className: 'button-link', onClick: () => setCustomOpen(false) }, t('キャンセル')),
				customError && h('p', { role: 'alert' }, customError)));
		const imageControl = wp.media && h('div', { className: 'jab-image-actions' },
			h('button', { type: 'button', className: 'button', onClick: media }, t(hasImage ? '画像を変更' : '画像を選ぶ')),
			Boolean(value.images?.length) && h('button', { type: 'button', className: 'button-link', onClick: () => change({ ...value, images: [] }) }, t('画像を外す')));

		const saveActions = h('div', { className: 'jab-product-footer' },
			admin && h('span', { className: 'jab-save-status', role: 'status' }, t(busy ? '保存中' : dirty ? '未保存' : '保存済み')),
			h('button', { type: 'button', className: 'button button-primary', onClick: () => commit(save, 'library'), disabled: busy || !showFields },
				t(busy ? '保存しています…' : insert ? '商品として保存して追加' : inline ? 'カードを更新' : '商品を保存')),
			insert && h('button', { type: 'button', className: 'button', onClick: () => commit(save, 'article'), disabled: busy || !showFields }, t('この記事だけに追加')));
		return h('div', { className: 'jab-product-workspace', ref: workspaceRef },
			admin && h('header', { className: 'jab-product-toolbar' }, h('h1', null, t(value.visibility === 'auto-draft' ? '商品を追加' : '商品を編集')), saveActions),
			h('div', { className: 'jab-product-form' + (!showFields ? ' jab-product-empty' : '') },
			h('div', { className: 'jab-product-controls' },
			manualOpen
				? h('section', { className: 'jab-product-section jab-preview-heading' }, h('h3', null, t('手動で登録')),
					h('button', { type: 'button', className: 'button', onClick: () => change({ ...value, manual: false }) }, t('商品検索に戻る')))
				: h(SourceSearch, { pick, storeOptions, initialQuery: value.keywords,
					onSearch: (term) => setLastSearch((previous) => ({ term, revision: (previous?.revision || 0) + 1 })),
					manual: () => { change({ ...value, manual: true, catalogTitle: false, name: title, displayName: '', editorTitle: title }); window.requestAnimationFrame(focusTitle); } }),
			showFields && h('section', { className: 'jab-product-section jab-product-info' }, h('h3', null, t('商品情報')),
				titleControl,
				!inline && h('label', { className: 'jab-control jab-management-title' },
					t('商品一覧で使う名前'),
					h('input', { ref: listTitleInput, type: 'text', value: listTitle, maxLength: 120, 'aria-invalid': listTitleError || undefined,
						onChange: (event) => { setListTitleError(false); change({ ...value, name: event.target.value, listTitle: event.target.value }); } }),
					h('small', null, t('商品一覧と記事に追加するときの商品検索で使います。'))),
				listTitleError && h('p', { role: 'alert', className: 'jab-search-error' }, t('商品一覧で使う名前を入力してください。')),
				titleError && h('p', { id: titleErrorId, role: 'alert', className: 'jab-search-error' }, t('カードに表示する商品名を入力してください。')),
				!manualOpen && value.catalogProvider && h('div', { className: 'jab-product-source' },
					h('strong', null, config.providers[value.catalogProvider]?.label + ' ' + t('から自動取得')),
					h('span', null, [selection?.maker || value.maker, displayPrice(selection?.price)].filter(Boolean).join(' · ') || t('取得した情報はプレビューで確認できます。'))),
				h('details', { className: 'jab-product-options' },
					h('summary', null, t('説明・関連記事を編集')),
					h(Fields, { schema: { ...(value.catalogTitle ? {} : { maker: textFields.maker }), description: textFields.description,
						reviewUrl: textFields.reviewUrl }, value, change }),
					!manualOpen && imageControl)),
			manualOpen && h('section', { className: 'jab-product-section' }, h('h3', null, t('画像・価格')), imageControl,
				h('div', { className: 'jab-manual-price-fields' },
					h('label', { className: 'jab-control' }, h('span', null, t('価格（任意）')), h('input', { type: 'number', min: 0, max: 999999999, step: 1,
						value: value.manualPrice ?? '', onChange: (event) => change({ ...value, manualPrice: event.target.value }) })),
					h('label', { className: 'jab-store-toggle' }, h('input', { type: 'checkbox', checked: Boolean(value.manualPriceVisible),
						onChange: (event) => change({ ...value, manualPriceVisible: event.target.checked }) }), t('価格を表示')))),
			!manualOpen && (value.name || lastSearch) && h('section', { className: 'jab-product-section jab-product-extra jab-store-settings' },
				h('h3', null, t('各ECサイトへのリンク先')),
				linkNotice && h('p', { role: 'status', className: 'jab-search-help' }, linkNotice),
				h('ul', { className: 'jab-destination-list' }, retailers.map((store) => {
					const button = buttons[store];
					const label = config.providers[store].label;
					const status = destinations[store];
					const term = lastSearch?.term ?? value.keywords ?? '';
					const summary = status?.destination === 'hidden' ? 'リンク未設定・非表示' :
						status?.destination === 'search' ? '検索結果へ' : status?.destination === 'ad' ? '公式広告' : '商品ページへ';
					return h('li', { key: store, className: 'jab-store-' + store },
						h('div', { className: 'jab-destination-heading' }, h('strong', null, label),
							h('span', null, t(status ? summary : 'リンク先を確認中…'))),
						h('div', { className: 'jab-link-actions' },
								origins[button.origin] && h('small', null, t(origins[button.origin])),
							(button.url || button.affiliateUrl || button.snippet) && !button.searchPage &&
								h('button', { type: 'button', className: 'button-link', 'aria-label': label + ' ' + t('の商品選択を解除'),
									onClick: () => clearDestination(store) }, t('選択を解除'))),
						h('label', { className: 'jab-store-toggle' }, h('input', { type: 'checkbox', checked: Boolean(button.enabled),
							disabled: overrides.buttons?.[store]?.enabled !== undefined,
							'aria-label': label + ' ' + t('のボタンを表示'), onChange: (event) => updateButton(store, { enabled: event.target.checked }) }), t('表示する')),
						h('label', { className: 'jab-control jab-purchase-method' }, t('購入リンク'),
							h('select', { value: value.buttons?.[store]?.explicitMode ? button.mode : '',
								onChange: (event) => updateButton(store, { mode: event.target.value || undefined, explicitMode: Boolean(event.target.value) }) },
							h('option', { value: '' }, t('全体設定を使う')),
							['moshimo', store === 'yahoo' ? 'vc' : store, 'normal', ...(button.mode === 'auto' && value.buttons?.[store]?.explicitMode ? ['auto'] : []), ...(button.mode === 'custom' ? ['custom'] : [])].map((mode) =>
								h('option', { key: mode, value: mode }, t(mode === 'normal' ? '通常の商品リンク' : config.modes[mode]))))),
						status?.type && h('p', { className: 'jab-search-help', role: 'status' },
							t('公開時の購入リンク') + ' · ' + status.type,
							button.explicitMode && ['moshimo', store === 'yahoo' ? 'vc' : store].includes(button.mode) &&
								status.type !== t(config.modes[button.mode]) && h('span', null, ' · ' + t('指定した広告リンクを使えません。設定をご確認ください。'))),
						h('details', { className: 'jab-store-search' }, h('summary', null, label + ' ' + t('で個別に検索')),
							h(SourceSearch, { pick, store, storeOptions, key: lastSearch?.revision ?? value.keywords, initialQuery: term })),
						button.searchPage && h('details', { className: 'jab-destination-settings' },
							h('summary', null, t('検索結果へのリンクを編集')),
							h('div', { className: 'jab-destination-keyword', onKeyDown: (event) => {
								if (event.key === 'Enter' && event.target.matches('input') && !event.nativeEvent.isComposing) {
									event.preventDefault();
									editKeyword(store, event.target.value);
								}
							} }, h('input', { key: button.url, type: 'search', 'aria-label': t('検索先のキーワード') + ' – ' + label,
								defaultValue: keywordFrom(button.url, value.keywords || value.name) }),
							h('button', { type: 'button', className: 'button', onClick: (event) => editKeyword(store, event.currentTarget.previousElementSibling.value) }, t('検索語を変更'))),
							h(SearchAd, { key: button.url, button, save: (updates) => updateButton(store, updates) })));
				}), h('li', { className: 'jab-store-aliexpress' }, h(AliExpressLink, {
					key: [value.catalogProvider, value[productKeys[value.catalogProvider]], buttons.aliexpress.url].join('|'),
					id: value.id, button: buttons.aliexpress, status: destinations.aliexpress,
					update: (link) => updateButton('aliexpress', link),
					search: h('details', { className: 'jab-store-search' }, h('summary', null, t('AliExpressで個別に検索')),
						h(SourceSearch, { pick, store: 'aliexpress', storeOptions, key: lastSearch?.revision ?? value.keywords,
							initialQuery: lastSearch?.term ?? value.keywords ?? '' })),
				}))),
				h('details', { className: 'jab-product-options' }, h('summary', null, t('購入ボタンの補足文')),
					providers.map((store) => h('label', { key: store, className: 'jab-control' },
						config.providers[store].label + ' ' + t('の補足文'),
						h('input', { type: 'text', maxLength: 40, value: buttons[store].caption || '',
							onChange: (event) => updateButton(store, { caption: event.target.value }) }))))),
			showFields && h('section', { className: 'jab-product-section jab-product-extra jab-sale-settings' },
				h('div', { className: 'jab-preview-heading' }, h('h3', null, t('セールとクーポン')),
					!manualOpen && h('button', { type: 'button', className: 'button', onClick: () => setCheckSales((count) => count + 1) }, t('セールを確認'))),
				!manualOpen && h('ul', { className: 'jab-destination-list jab-sale-list' }, retailers.map((store) => {
					const entry = sales[store] || none;
					const label = config.providers[store].label;
					return h('li', { key: store, className: 'jab-store-' + store },
						h('div', null, h('strong', null, label),
							entry.item && h('small', null, [t('商品セール'), entry.item.discount, entry.item.end && entry.item.end + ' ' + t('まで')].filter(Boolean).join(' · ')),
							entry.shared && h('small', null, t('サイト共通のセール') + ' · ' + entry.shared.title + ' · ' + entry.shared.end.replace('T', ' ') + ' ' + t('まで')),
							!entry.item && !entry.shared && h('small', null, t(entry.state === 'checked' ? '確認できたセールなし' :
								entry.state === 'pending' ? '商品情報を更新中' : '商品リンクまたはAPI設定を確認')),
							entry.checked && h('small', null, entry.checked + ' ' + t('確認'))),
						h('label', { className: 'jab-store-toggle' }, h('input', { type: 'checkbox', 'aria-label': label + ' ' + t('のセールを記事に表示'),
							checked: value.storeSaleVisibility?.[store] !== false,
							onChange: (event) => change({ ...value, storeSaleVisibility: { ...value.storeSaleVisibility, [store]: event.target.checked } }) }), t('記事に表示')));
				})),
				!manualOpen && config.storeSalesSettings && h('a', { href: config.storeSalesSettings, target: '_blank', rel: 'noopener noreferrer' }, t('サイト共通のセールを設定')),
				['coupon', 'sale'].map((type) => h(Campaign, { key: type, type, value: value[type], change: (next) => change(patch(value, type, next)) })),
				Object.keys(buttons).filter((key) => value.buttonSales?.[key] ||
					(['rakuten', 'yahoo'].includes(key) && value.catalogProvider !== key && destinations[key]?.destination === 'product')).map((key) => {
					const sale = value.buttonSales?.[key];
					return h('section', { key },
						h(Campaign, { type: 'sale', label: buttons[key].label + ' ' + t('の商品セール'), value: sale,
							change: (next) => change({ ...value, buttonSales: patch(value.buttonSales, key, next) }) }),
						sale && h('button', { type: 'button', className: 'button', onClick: () => change({ ...value, buttonSales: patch(value.buttonSales, key, undefined) }) }, t('このセールを表示しない')));
				})),
			!manualOpen && showFields && h(VariantSettings, { value, change, picked: selection, storeOptions }),
			showFields && manualOpen && h(AliExpressLink, { id: value.id, button: buttons.aliexpress || none, status: destinations.aliexpress,
				update: (link) => updateButton('aliexpress', link) }),
			showFields && customControls,
			!manualOpen && h('details', { className: 'jab-product-section jab-product-extra' },
				h('summary', null, t('商品URLから検索・登録')),
				h(SearchBar, { label: '商品ページのURL', placeholder: 'https://…', value: manualUrl, change: setManualUrl, button: 'URLを入力', url: true, submit: () => {
					const product = identify(manualUrl.trim());
					if (!product) { setManualError(t('httpまたはhttpsで始まる商品URLを入力してください。')); return; }
					pick({ ...product, href: manualUrl.trim() });
					setManualError('');
				} }),
				manualError && h('p', { role: 'alert' }, manualError)),

			h('details', { className: 'jab-product-section jab-product-extra' },
				h('summary', null, t('高度な設定')),
				value.affiliateNotices?.length > 0 && h('ul', null, value.affiliateNotices.map((note) => h('li', { key: note }, note))),
				h(Display, { value, change, campaigns: false, allowSnippet: !inline && !insert }))),
			h('div', { className: 'jab-product-preview-pane' },
				h(DraftPreview, { value, selection, overrides, onDestinations: setDestinations, onListingName: setListingName, onSales: setSales, checkSales,
					previewRef, onEditName: focusTitle, onPickImage: wp.media ? media : undefined,
					controls: showFields && h('div', { className: 'jab-card-preview-controls' },
						h(DesignChoice, { value: design, change: (next) => {
							setFlyerError(false);
							const { appearance, displayMode, flyerStart, flyerEnd } = next;
							change({ ...value, design: { ...value.design, appearance, displayMode, flyerStart, flyerEnd } });
						} }),
						flyerError && h('p', { className: 'jab-search-error', role: 'alert' }, t('チラシ風の開始日時と、開始以降の終了日時を設定してください。'))) }),
				!admin && showFields && saveActions)));
	}

	function keywordFrom(url, fallback) {
		try {
			const target = new URL(url);
			return target.searchParams.get('k') || target.searchParams.get('p') || decodeURIComponent(target.pathname.split('/')[3] || '') || fallback;
		} catch {
			return fallback;
		}
	}

	function previewClick(event) {
		const control = event.target.closest('a,button');
		if (control && !control.matches('[data-jab-preview-link], [data-jab-copy]')) event.preventDefault();
	}

	window.jabFields = { request, Display, ProductForm, ResultGrid, SearchBar, previewClick, catalogNotice, LinkCheck, PreviewDate, AppearancePicker, t };
})();
