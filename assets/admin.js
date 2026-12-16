(() => {
	'use strict';

	const { createElement: h, createRoot, useEffect, useRef, useState } = wp.element;
	const { request, Display, ProductForm, t } = window.jabFields;

	function Product({ id, initial }) {
		const [value, setValue] = useState(initial);
		const savedState = new URL(location.href).searchParams.get('jab_saved');
		const [status, setStatus] = useState(savedState === 'draft' ? t('下書きを保存しました。')
			: savedState === 'publish' ? t('商品を保存しました。記事のAffiliate Boxブロックから選べます。') : '');
		const [failed, setFailed] = useState(false);
		const [busy, setBusy] = useState(false);
		const [dirty, setDirty] = useState(initial?.visibility === 'auto-draft');
		const [retry, setRetry] = useState(0);
		const saving = useRef(false);
		useEffect(() => {
			const leave = (event) => {
				if (!saving.current) return;
				event.preventDefault();
				event.returnValue = '';
			};
			const form = document.getElementById('post');
			const preventSubmit = (event) => event.preventDefault();
			form?.addEventListener('submit', preventSubmit);
			window.addEventListener('beforeunload', leave);
			return () => {
				form?.removeEventListener('submit', preventSubmit);
				window.removeEventListener('beforeunload', leave);
			};
		}, []);
		useEffect(() => {
			if (initial) return undefined;
			const controller = new AbortController();
			request('get', { id }, controller.signal).then(({ product, editable }) => {
				if (!editable || !product) throw new Error(t('この商品を編集する権限がありません。'));
				setValue(product);
				setDirty(product.visibility === 'auto-draft');
			}).catch((error) => { if (!controller.signal.aborted) { setFailed(true); setStatus(error.message); } });
			return () => controller.abort();
		}, [id, initial, retry]);

		async function save(title, listTitle) {
			if (saving.current) return;
			saving.current = true;
			setBusy(true);
			setStatus('');
			setFailed(false);
			try {
				const checklist = document.getElementById('taxonomy-jab_category');
				const categories = checklist ? [...new Set([...checklist.querySelectorAll('input[type="checkbox"]:checked')].map((item) => Number(item.value)).filter((item) => item > 0))] : undefined;
				const publish = configCanPublish();
				const response = await request('save', { id, product: { ...value, name: listTitle }, title, publish, categories });
				setValue(response.product);
				setDirty(false);
				const postTitle = document.getElementById('title');
				if (postTitle) postTitle.value = response.product.name;
				if (document.body.classList.contains('post-new-php')) {
					const target = new URL(response.editUrl || ('post.php?post=' + id + '&action=edit'), location.href);
					target.searchParams.set('jab_saved', response.product.visibility === 'publish' ? 'publish' : 'draft');
					saving.current = false;
					location.assign(target.href);
					return;
				}
				setStatus(t(response.product.visibility === 'publish'
					? '商品を保存しました。記事のAffiliate Boxブロックから選べます。'
					: '下書きを保存しました。'));
			} catch (error) { setFailed(true); setStatus(error.message); }
			finally { saving.current = false; setBusy(false); }
		}
		const configCanPublish = () => window.jabAdmin.canCreate && ['auto-draft', 'draft', 'pending'].includes(value?.visibility);
		return h('div', null, status && h('p', { role: failed ? 'alert' : 'status', className: failed ? 'jab-search-error' : 'jab-search-success' }, status),
			!value && (failed ? h('button', { type: 'button', className: 'button', onClick: () => { setFailed(false); setStatus(''); setRetry(retry + 1); } }, t('読み込みをやり直す'))
				: h('p', { role: 'status' }, t('商品情報を読み込んでいます…'))),
			value && h(ProductForm, { admin: true, dirty, value, change: (next) => { setValue(next); setDirty(true); },
				save: (title, _scope, listTitle) => save(title, listTitle), busy }));
	}

	function Settings() {
		const [value, setValue] = useState({ buttons: window.jabAdmin.buttons, design: window.jabAdmin.design });
		return h('div', null, h('input', { type: 'hidden', name: 'jab[display]', value: JSON.stringify(value) }),
			h(Display, { value, change: setValue, global: true }));
	}
	const settingsNav = document.querySelector('[data-jab-settings-nav]');
	if (settingsNav) {
		const anchors = [...settingsNav.querySelectorAll('a[href^="#"]')];
		function selectSettings() {
			const requested = location.hash === '#jab-auto-offers' ? '#jab-coupons' : location.hash;
			const active = anchors.find((link) => link.getAttribute('href') === requested) || anchors[0];
			for (const link of anchors) {
				document.getElementById(link.hash.slice(1)).hidden = link !== active;
				if (link === active) link.setAttribute('aria-current', 'page');
				else link.removeAttribute('aria-current');
			}
		}
		window.addEventListener('hashchange', selectSettings);
		selectSettings();
	}

	const merchantHosts = {
		amazon: ['www.amazon.co.jp', 'amazon.co.jp'],
		rakuten: ['item.rakuten.co.jp', 'search.rakuten.co.jp', 'www.rakuten.co.jp'],
		yahoo: ['shopping.yahoo.co.jp', 'store.shopping.yahoo.co.jp'],
	};

	for (const reader of document.querySelectorAll('[data-jab-moshimo]')) {
		const button = reader.querySelector('[data-jab-moshimo-read]');
		const code = reader.querySelector('[data-jab-moshimo-code]');
		const status = reader.querySelector('[data-jab-moshimo-status]');
		const shopChoice = reader.querySelector('[data-jab-moshimo-store]');
		const select = reader.querySelector('[data-jab-moshimo-merchant]');
		const fields = reader.closest('section').querySelectorAll('[data-jab-moshimo-id]');
		const validId = /^[1-9][0-9]{0,19}$/;
		code.addEventListener('input', () => { select.value = ''; shopChoice.hidden = true; status.textContent = ''; });
		button.addEventListener('click', () => {
			const ids = new Map();
			const conflicts = new Set();
			const input = code.value.trim();
			if (!input || input.length > 32768) {
				status.textContent = t('公式の広告コード全体か広告リンクを貼り付けてください。');
				return;
			}
			const template = document.createElement('template');
			template.innerHTML = input;
			const source = template.content.textContent || input;
			const match = /\bmsmaflink\s*\(\s*(\{[^<]*?\})\s*\)\s*;?/is.exec(source) ||
				/\bmsmaflink\s*\(\s*(\{[^<]*?\})\s*\)\s*;?/is.exec(input);
			if (match) {
				try {
					const data = JSON.parse(match[1].replace(/("a_id"\s*:\s*)([0-9]+)(?=\s*[,}])/g, '$1"$2"'));
					for (const row of Array.isArray(data.b_l) ? data.b_l : []) {
						const shop = row?.s_n;
						const id = String(row?.a_id ?? '');
						if (!Object.hasOwn(merchantHosts, shop) || !validId.test(id)) continue;
						if (ids.has(shop) && ids.get(shop) !== id) conflicts.add(shop);
						ids.set(shop, id);
					}
				} catch { /* Incomplete or altered copy. */ }
			} else {
				const links = [...template.content.querySelectorAll('a[href]')].map((element) => element.getAttribute('href'));
				for (const candidate of links.length ? links : [source.trim()]) {
					let url;
					try { url = new URL(candidate); } catch { continue; }
					const values = url.searchParams.getAll('a_id');
					if (url.origin !== 'https://af.moshimo.com' || url.pathname !== '/af/c/click' || url.username || url.password ||
						values.length !== 1 || !validId.test(values[0]) || [...url.searchParams.keys()].some((key) => key.startsWith('a_id['))) continue;
					let inferred;
					try {
						const target = new URL(url.searchParams.get('url'));
						inferred = Object.keys(merchantHosts).find((shop) => merchantHosts[shop].includes(target.hostname));
					} catch { /* Some ads identify only the advertiser. */ }
					if (!inferred && !select.value && links.length <= 1) {
						shopChoice.hidden = false;
						status.textContent = t('この広告リンクのECサイトを選んで、もう一度読み取ってください。');
						return;
					}
					const shop = inferred || select.value;
					if (!Object.hasOwn(merchantHosts, shop)) continue;
					if (ids.has(shop) && ids.get(shop) !== values[0]) conflicts.add(shop);
					ids.set(shop, values[0]);
				}
			}
			const applied = [];
			for (const field of fields) {
				const store = field.dataset.jabMoshimoId;
				if (!conflicts.has(store) && ids.has(store)) {
					field.value = ids.get(store);
					applied.push(window.jabAdmin.providers[store].label);
				}
			}
			const result = applied.length ? applied.join('、') + ' ' + t('のIDを入力しました。「設定を保存」で確定します。') : '';
			const conflict = conflicts.size ? [...conflicts].map((store) => window.jabAdmin.providers[store].label).join('、') +
				' ' + t('に異なるIDが含まれています。対象の欄はそのままです。') : '';
			status.textContent = [result, conflict].filter(Boolean).join(' ') ||
				t('IDを読み取れませんでした。公式の「かんたんリンク」のコード全体か、発行済み広告リンクを貼り付けてください。');
		});
	}
	const check = document.querySelector('[data-jab-api-test]');
	if (check) {
		const message = document.querySelector('[data-jab-api-test-message]');
		check.addEventListener('click', async () => {
			check.disabled = true;
			message.className = 'jab-api-test-msg';
			message.textContent = t('保存済みのキーで接続を確認しています…');
			try {
				await request('api_test', { provider: check.dataset.jabApiTest });
				message.classList.add('jab-search-success');
				message.textContent = t('接続できました。商品登録画面でこのストアを検索できます。');
			} catch (error) {
				message.classList.add('jab-search-error');
				message.textContent = error.message;
			} finally {
				check.disabled = false;
			}
		});
	}

	const product = document.querySelector('[data-jab-product-form]');
	const settings = document.querySelector('[data-jab-settings-form]');
	for (const aliTest of document.querySelectorAll('[data-jab-test-aliexpress]')) {
		const search = aliTest.dataset.test === 'search';
		const input = aliTest.querySelector('input');
		const button = aliTest.querySelector('button');
		const status = aliTest.querySelector('[role="status"]');
		button.addEventListener('click', async () => {
			if (!input.value.trim()) { input.focus(); return; }
			button.disabled = true;
			status.textContent = t(search ? '商品検索を確認しています…' : '広告リンクを確認しています…');
			try {
				const result = await request(search ? 'aliexpress_test_search' : 'aliexpress_test', { [search ? 'query' : 'url']: input.value.trim() });
				status.textContent = search
					? (result ? t('接続できました。広告リンク付きの商品が見つかりました。') : t('接続できました。このキーワードでは広告リンク付きの商品が見つかりませんでした。'))
					: t('接続できました。商品編集画面で広告リンクを作成できます。');
			} catch (failure) {
				status.textContent = failure.message;
			} finally {
				button.disabled = false;
			}
		});
	}
	if (product) {
		let initial = null;
		try { initial = JSON.parse(product.dataset.product || 'null'); } catch { /* Load from WordPress if the page has an old template. */ }
		createRoot(product).render(h(Product, { id: Number(product.dataset.productId), initial }));
	}
	if (settings) createRoot(settings).render(h(Settings));

	const pending = new Map([...document.querySelectorAll('[data-jab-pending-card]')]
		.map((thumbnail) => [Number(thumbnail.dataset.jabPendingCard), thumbnail]));
	async function refreshCards(retries) {
		const ids = [...pending.keys()];
		for (let offset = 0; offset < ids.length; offset += 20) {
			let items;
			try { ({ items } = await request('list_cards', { ids: ids.slice(offset, offset + 20) })); }
			catch { continue; }
			for (const item of items) {
				const thumbnail = pending.get(item.id);
				if (!thumbnail || item.pending) continue;
				const title = thumbnail.closest('tr')?.querySelector('.row-title');
				if (title && item.name) title.textContent = item.name;
				if (item.image) {
					const img = document.createElement('img');
					img.alt = '';
					img.loading = 'lazy';
					img.referrerPolicy = 'no-referrer';
					img.src = item.image;
					thumbnail.replaceChildren(img);
				} else thumbnail.textContent = t('画像なし');
				pending.delete(item.id);
			}
		}
		if (pending.size && retries) { setTimeout(() => refreshCards(retries - 1), 4000); return; }
		for (const thumbnail of pending.values()) {
			if (!thumbnail.querySelector('img')) thumbnail.textContent = t('画像の確認待ち');
		}
	}
	if (pending.size) setTimeout(() => refreshCards(2), 2000);
})();
