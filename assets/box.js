(() => {
	'use strict';

	const observed = new WeakSet();
	const copied = new WeakSet();
	const view = randomId();
	const sessionKey = 'jab-session-v1';
	let sessionInMemory;
	let timer;
	let consent = true;

	function randomId() {
		if (!window.crypto?.getRandomValues) return '';
		const bytes = window.crypto.getRandomValues(new Uint8Array(16));
		bytes[6] = (bytes[6] & 15) | 64;
		bytes[8] = (bytes[8] & 63) | 128;
		const value = Array.from(bytes, (byte) => byte.toString(16).padStart(2, '0')).join('');
		return value.replace(/^(........)(....)(....)(....)(............)$/, '$1-$2-$3-$4-$5');
	}

	function session() {
		const now = Date.now();
		let entry = sessionInMemory;
		try {
			entry = JSON.parse(window.sessionStorage.getItem(sessionKey)) || entry;
		} catch {}
		if (!entry || now - entry.at >= 30 * 60 * 1000) entry = { id: randomId(), source: sourceType(), at: now };
		entry.at = now;
		sessionInMemory = entry;
		try {
			window.sessionStorage.setItem(sessionKey, JSON.stringify(entry));
		} catch {}
		return entry;
	}

	function sourceType() {
		try {
			const referrer = new URL(document.referrer);
			if (referrer.origin === location.origin) return 'internal';
			if (/^([a-z]+\.)?(google\.(com|co\.jp)|bing\.com|search\.yahoo\.co\.jp|duckduckgo\.com)$/.test(referrer.hostname)) return 'search';
			if (/(^|\.)(x\.com|twitter\.com|facebook\.com|instagram\.com|threads\.net|bsky\.app)$/.test(referrer.hostname)) return 'social';
			return 'referral';
		} catch {
			return 'direct';
		}
	}

	function consentAllowed(shell) {
		if (!consent || shell?.dataset.jabPvConsent !== '1') return consent;
		try {
			return window.jimmyPvPro?.hasConsent?.() === true;
		} catch {
			return false;
		}
	}

	const designKey = 'jab-display-ab-v1';
	const flyerSelector = '.jab-box[data-jab-appearance="flyer"]';
	const priceSelector = '.jab-price-highlight strong, .jab-manual-price strong';
	const flyerCards = new Map();
	let randomDesign;
	const isDesign = (design) => design === 'standard' || design === 'flyer';
	const chooseDesign = () => Math.random() < .5 ? 'standard' : 'flyer';

	function updateDesigns() {
		for (const shell of document.querySelectorAll('[data-jab-display-mode]')) {
			if (shell.dataset.jabDisplayMode === 'random') {
				if (!randomDesign) {
					try {
						const previous = window.sessionStorage.getItem('jab-display-random');
						randomDesign = isDesign(previous) ? previous : chooseDesign();
						window.sessionStorage.setItem('jab-display-random', randomDesign);
					} catch { randomDesign ||= chooseDesign(); }
				}
				shell.dataset.jabAppearance = randomDesign;
				continue;
			}
			if (shell.dataset.jabAbDesign || !shell.dataset.jabToken || !consentAllowed(shell) ||
				navigator.doNotTrack === '1' || navigator.globalPrivacyControl === true) continue;
			try {
				const key = shell.dataset.jabExperiment ? designKey + '-' + shell.dataset.jabExperiment : designKey;
				const previous = window.localStorage.getItem(key);
				const design = isDesign(previous) ? previous : chooseDesign();
				window.localStorage.setItem(key, design);
				shell.dataset.jabAbDesign = design;
				if (shell.dataset.jabExperiment) applyExperiment(shell, design === 'flyer');
				else shell.dataset.jabAppearance = design;
			} catch { /* The card remains readable if browser storage is unavailable. */ }
		}
	}

	function centerFlyer(card) {
		const box = card.getBoundingClientRect();
		const amount = Array.from(card.querySelectorAll(priceSelector), (node) => node.getBoundingClientRect())
			.find((rect) => rect.width && rect.height);
		if (!amount || !box.width || !box.height) {
			card.style.removeProperty('--jab-flyer-focus');
			return;
		}
		const x = (amount.left + amount.width / 2 - box.left) / box.width * 100;
		const y = (amount.top + amount.height / 2 - box.top) / box.height * 100;
		card.style.setProperty('--jab-flyer-focus', `${x.toFixed(3)}% ${y.toFixed(3)}%`);
	}

	const flyerObserver = typeof window.ResizeObserver === 'function' ? new window.ResizeObserver((entries) => {
		const cards = new Set(entries.map(({ target }) => target.closest(flyerSelector)));
		for (const card of cards) {
			if (card?.isConnected) centerFlyer(card);
		}
	}) : null;

	function refreshFlyerCenters(root) {
		for (const [card, targets] of flyerCards) {
			if (card.isConnected && card.matches(flyerSelector)) continue;
			targets.forEach((target) => flyerObserver.unobserve(target));
			flyerCards.delete(card);
		}
		for (const card of root.querySelectorAll(flyerSelector)) {
			if (flyerObserver && !flyerCards.has(card)) {
				const targets = [card, ...card.querySelectorAll(`${priceSelector}, .jab-product-summary, .jab-amount-row, .jab-catalog-sale`)];
				targets.forEach((target) => flyerObserver.observe(target));
				flyerCards.set(card, targets);
			}
			centerFlyer(card);
		}
	}

	function campaignAtView(shell) {
		const shown = selector => Array.from(shell.querySelectorAll(selector)).some(node =>
			!node.closest('[hidden]') && node.getClientRects().length > 0);
		const sale = shown('[data-jab-ticket="sale"][data-state="active"], [data-jab-catalog-sale], [data-jab-secondary-sale], [data-jab-promotion], [data-jab-flyer-sale], [data-jab-focus-manual], .jab-sale-flag');
		const coupon = shown('[data-jab-ticket="coupon"][data-state="active"]');
		if (sale) return coupon ? 'both' : 'sale';
		if (shell.hasAttribute('data-jab-catalog') && shell.dataset.jabOfferReady !== '1') return '';
		return coupon ? 'coupon' : 'standard';
	}

	// Give the initial catalog response a short window. Never guess "standard" on timeout.
	const waiting = new Map();
	function flushView(shell, force) {
		if (!waiting.has(shell)) return;
		const status = shell.isConnected ? campaignAtView(shell) : '';
		if (!status && !force) return;
		clearTimeout(waiting.get(shell));
		waiting.delete(shell);
		send(shell, 'impression', '', status);
	}
	document.addEventListener('jab:offers-rendered', () => waiting.forEach((_, shell) => flushView(shell, false)));
	document.addEventListener('visibilitychange', () => {
		if (document.hidden) waiting.forEach((_, shell) => flushView(shell, true));
	});
	window.addEventListener('pagehide', () => waiting.forEach((_, shell) => flushView(shell, true)));

	function send(shell, type, store = '', campaign = '') {
		if (!consentAllowed(shell) || !view || !shell?.dataset.jabToken || navigator.doNotTrack === '1' || navigator.globalPrivacyControl === true) return;
		if (shell.dataset.jabDisplayMode === 'ab' && !shell.dataset.jabAbDesign) return;
		const current = session();
		const device = matchMedia('(max-width: 599px)').matches ? 'mobile' :
			matchMedia('(max-width: 1023px)').matches ? 'tablet' : 'desktop';
		const payload = JSON.stringify({ token: shell.dataset.jabToken, design: shell.dataset.jabAbDesign, type, store, view,
			session: current.id, id: randomId(), device, source: current.source, campaign });
		const body = new URLSearchParams({ action: 'jab_event', payload });
		try {
			if (navigator.sendBeacon?.(shell.dataset.jabEndpoint, body)) return;
		} catch {}
		fetch(shell.dataset.jabEndpoint, { method: 'POST', body, credentials: 'same-origin', keepalive: true }).catch(() => {});
	}

	function visibleEntries(entries) {
		if (document.visibilityState === 'hidden') return;
		for (const entry of entries) {
			const item = entry.target;
			const rect = entry.intersectionRect;
			if (observed.has(item) || !entry.isIntersecting || !rect.width ||
				(rect.height < Math.min(100, entry.boundingClientRect.height / 2))) continue;
			const kind = item.dataset.jabTicket;
			const shell = item.closest('[data-jab-token]');
			if ((kind && item.dataset.state !== 'active') || !consentAllowed(shell) ||
				(shell?.dataset.jabDisplayMode === 'ab' && !shell.dataset.jabAbDesign)) continue;
			const status = kind ? '' : campaignAtView(shell);
			if (!kind && !status) {
				waiting.set(shell, setTimeout(() => flushView(shell, true), 1500));
			} else {
				send(shell, kind ? 'coupon_view' : 'impression', kind || '', status);
			}
			observed.add(item);
			observer.unobserve(item);
		}
	}

	const observer = 'IntersectionObserver' in window
		? new IntersectionObserver(visibleEntries, { threshold: [0, .03, .1, .25, .5, 1] })
		: null;

	function observeElements() {
		if (!observer) return;
		document.querySelectorAll('[data-jab-token][data-jab-kind="box"], [data-jab-token] [data-jab-ticket][data-state="active"]:not(.jab-ticket--store-sale)').forEach((item) => {
			if (!observed.has(item) && consentAllowed(item.closest('[data-jab-token]'))) observer.observe(item);
		});
	}

	function replaySaleMessages(root) {
		for (const button of root.querySelectorAll('.jab-button:has(.jab-button-sale-caption:not([hidden]))')) {
			button.classList.remove('jab-sale-intro');
			button.getBoundingClientRect();
			button.classList.add('jab-sale-intro');
		}
	}

	const saleObserver = 'IntersectionObserver' in window
		? new IntersectionObserver((entries) => {
			for (const { target, isIntersecting } of entries) {
				if (isIntersecting && !target.hidden && !target.dataset.jabPlayed) {
					target.dataset.jabPlayed = '1';
					target.closest('.jab-button').classList.add('jab-sale-intro');
					saleObserver.unobserve(target);
				}
			}
		})
		: null;

	function resetDesignConsent() {
		try {
			window.localStorage.removeItem(designKey);
			for (const key of ['order','label','sticky','coupon']) window.localStorage.removeItem(designKey+'-'+key);
		} catch {}
		for (const shell of document.querySelectorAll('[data-jab-ab-design]')) {
			if (shell.dataset.jabExperiment) applyExperiment(shell, false);
			delete shell.dataset.jabAbDesign;
			shell.dataset.jabAppearance = 'standard';
		}
	}

	function updateFlyers(now) {
		let next = Infinity;
		for (const card of document.querySelectorAll('[data-jab-flyer]')) {
			const preview = card.hasAttribute('data-jab-preview-at');
			const at = preview ? Number(card.dataset.jabPreviewAt) * 1000 : now;
			const active = (start, end) => {
				if (!preview) {
					if (start > at) next = Math.min(next, start);
					if (end > at) next = Math.min(next, end);
				}
				return end > at && start <= at;
			};
			const candidates = [...card.querySelectorAll('[data-jab-flyer-offer]')];
			let productSale;
			let storeSale;
			for (const candidate of candidates) {
				for (const label of candidate.querySelectorAll('[data-jab-flyer-sale]')) {
					label.hidden = true;
					if (!active(Number(label.dataset.start) * 1000, Number(label.dataset.end) * 1000)) continue;
					if (label.dataset.jabFlyerSale === 'store') storeSale ||= label;
					else productSale ||= label;
				}
			}
			const sale = productSale || storeSale;
			const mode = card.dataset.jabFlyer;
			const flyer = mode === 'flyer_always' || (mode === 'flyer_sale' && sale) ||
				(mode === 'flyer_dates' && active(Number(card.dataset.jabFlyerStart) * 1000, Number(card.dataset.jabFlyerEnd) * 1000));
			const manual = card.querySelector('[data-jab-focus-manual]');
			const focused = mode === 'sale_focus' && (sale || (manual && active(Number(manual.dataset.start) * 1000, Number(manual.dataset.end) * 1000)));
			const featured = (flyer || focused) && sale ? sale.closest('[data-jab-flyer-offer]') : null;
			card.dataset.jabAppearance = focused ? 'sale' : flyer ? 'flyer' : 'standard';
			const primary = card.querySelector('[data-jab-primary-offer]');
			if (primary) primary.hidden = Boolean(featured);
			for (const candidate of candidates) candidate.hidden = candidate !== featured;
			for (const button of card.querySelectorAll('[data-jab-store-button]')) {
				button.toggleAttribute('data-jab-featured', button.dataset.jabStoreButton === featured?.dataset.jabFlyerOffer);
			}
			if (featured) sale.hidden = false;
		}
		return next;
	}

	function updateDates() {
		clearTimeout(timer);
		document.querySelectorAll('.jab-list-entry[data-jab-until]').forEach(entry => {
			const end = Number(entry.dataset.jabUntil) * 1000;
			if (end > 0) entry.hidden = end <= Date.now();
		});
		updateDesigns();
		const now = Date.now();
		let next = updateFlyers(now);
		document.querySelectorAll('.jab-list-entry[data-jab-until]:not([hidden])').forEach(entry => {
			const end = Number(entry.dataset.jabUntil) * 1000;
			if (end > now) next = Math.min(next, end);
		});
		document.querySelectorAll('.jab-shell [data-jab-ticket], .jab-shell [data-jab-price], .jab-shell [data-jab-promotion]').forEach((item) => {
			const preview = item.closest('[data-jab-preview-at]');
			const at = preview ? Number(preview.dataset.jabPreviewAt) * 1000 : now;
			const start = Number(item.dataset.start) * 1000;
			const end = Number(item.dataset.end) * 1000;
			const pending = start > 0 && start > at;
			const expired = end > 0 && end + 1000 <= at;
			if (!preview && pending) next = Math.min(next, start);
			if (!preview && end > 0 && !expired) next = Math.min(next, end + 1000);
			if (item.hasAttribute('data-jab-promotion')) {
				item.hidden = pending || expired;
				if (saleObserver && item.classList.contains('jab-button-sale-caption') && !item.closest('.jab-editor-preview')) {
					if (item.hidden || item.dataset.jabPlayed) saleObserver.unobserve(item);
					else saleObserver.observe(item);
				}
				return;
			}
			if (item.hasAttribute('data-jab-price')) {
				const price = item.querySelector('[data-jab-price-value]');
				if (price) price.hidden = pending || expired;
				const fallback = item.querySelector('[data-jab-price-fallback]');
				if (fallback && price) fallback.hidden = !price.hidden;
				return;
			}
			const active = !pending && !expired;
			item.dataset.state = pending ? 'pending' : expired ? 'ended' : 'active';
			const mode = item.dataset.endMode;
			item.hidden = pending || (expired && mode === 'hide');
			item.querySelector('.jab-ticket-main').hidden = expired && mode === 'message';
			item.querySelector('.jab-ticket-ended').hidden = !expired || mode === 'hide';
			item.querySelectorAll('.jab-coupon-code, code, .jab-copy, .jab-ticket-link').forEach((part) => { part.hidden = !active; });
		});
		refreshFlyerCenters(document);
		observeElements();
		if (Number.isFinite(next)) timer = setTimeout(updateDates, Math.min(2147483000, Math.max(30, next - now + 10)));
	}

	function markCopied(ticket) {
		ticket.dataset.copied = '1';
		const control = ticket.querySelector('[data-jab-copy]');
		control.setAttribute('aria-label', control.dataset.copiedLabel || 'コピー済み。もう一度コピーする');
		const shell = ticket.closest('.jab-shell');
		if (shell) copied.add(shell);
	}

	async function copy(event) {
		const control = event.target.closest?.('[data-jab-copy]');
		if (!control || control.disabled) return;
		const ticket = control.closest('[data-jab-ticket]');
		updateDates();
		if (ticket.dataset.state !== 'active') return;
		const code = ticket.querySelector('code');
		const status = ticket.querySelector('.jab-copy-error');
		const variants = ticket.closest('[data-jab-variants]');
		control.disabled = true;
		try {
			if (!navigator.clipboard?.writeText) throw new Error('clipboard');
			await navigator.clipboard.writeText(code.textContent);
			updateDates();
			if (ticket.dataset.state !== 'active') return;
			markCopied(ticket);
			if (variants) {
				// Only the visible ticket announces the copy. Inactive panels keep the same state.
				const panels = [variants, ...Array.from(variants.querySelectorAll('template[data-jab-variant-template]'), (node) => node.content)];
				for (const panel of panels) {
					const other = panel.querySelector('[data-jab-ticket="coupon"]');
					if (other && other !== ticket && other.querySelector('code')?.textContent === code.textContent &&
						other.querySelector('[data-jab-copy]')) markCopied(other);
				}
			}
			status.classList.add('jab-copy-announcement');
			status.textContent = ticket.dataset.copySuccess || 'クーポンコードをコピーしました。';
			const shell = ticket.closest('.jab-shell');
			send(shell, 'copy', ticket.dataset.jabTicket);
		} catch {
			status.classList.remove('jab-copy-announcement');
			status.textContent = ticket.dataset.copyError || 'コピーできませんでした。コードを手動で選択してください。';
		} finally {
			control.disabled = false;
		}
	}

	const stickyShells = new WeakMap();
	function applyExperiment(shell, groupB) {
		const key = shell.dataset.jabExperiment;
		shell.dataset.jabArm = groupB ? 'b' : 'a';
		if (key === 'order') {
			const links = shell.querySelector('.jab-links');
			if (links && links.children.length > 1 && (links.dataset.swapped === '1') !== groupB) {
				links.insertBefore(links.children[1],links.children[0]);
				links.dataset.swapped = groupB ? '1' : '0';
			}
		}
		if (key === 'label') {
			for (const label of shell.querySelectorAll('.jab-button-label')) {
				const node = label.firstChild;
				if (node?.nodeType !== 3 || node.nodeValue.trim().endsWith('で探す')) continue;
				label.dataset.original ??= node.nodeValue;
				node.nodeValue = groupB ? label.dataset.original.trim() + 'で見る' : label.dataset.original;
			}
		}
	}

	function setupSticky() {
		const selector = '[data-jab-sticky] .jab-box, .jab-box[data-jab-experiment="sticky"]';
		if (!document.querySelector(selector) || document.body.classList.contains('wp-admin') || document.body.classList.contains('editor-styles-wrapper')) return;
		const bar = document.createElement('aside');
		bar.className = 'jab-sticky-bar';
		bar.hidden = true;
		const caption = document.createElement('span');
		caption.textContent = '購入先';
		const buy = document.createElement('a');
		buy.target = '_blank';
		const close = document.createElement('button');
		close.type = 'button';
		close.setAttribute('aria-label','購入欄を閉じる');
		close.textContent = '×';
		let dismissed = false;
		close.addEventListener('click',()=>{dismissed=true;bar.hidden=true;});
		bar.append(caption,buy,close);
		document.body.append(bar);
		const mobile = matchMedia('(max-width: 599px)');
		const refresh = () => {
			if (dismissed || !mobile.matches) {bar.hidden=true;return;}
			let active;
			for (const box of document.querySelectorAll('.jab-shell.jab-box')) {
				const rect = box.getBoundingClientRect();
				if (!rect.height) continue;
				if (rect.top < window.innerHeight && rect.bottom > 0) {bar.hidden=true;return;}
				if (rect.bottom <= 0) active = box;
			}
			const target = active?.matches(selector) && active.querySelector('.jab-links a.jab-button[data-jab-store]');
			if (!target || (active.dataset.jabExperiment && active.dataset.jabArm !== 'b') ||
				target.dataset.jimmyPvTrackClick === '1' || Number(target.dataset.jimmyPvLinkId)>0 || !target.getClientRects().length) {
				bar.hidden=true;return;
			}
			if (buy.href !== target.href || stickyShells.get(buy) !== active) {
				buy.href = target.href;
				buy.rel = target.rel || 'noopener';
				buy.dataset.jabStore = target.dataset.jabStore;
				buy.textContent = target.querySelector('.jab-button-label')?.firstChild?.textContent.trim() || '商品を見る';
				buy.style.backgroundColor = target.style.getPropertyValue('--jab-button-bg');
				buy.style.color = target.style.getPropertyValue('--jab-button-ink');
				stickyShells.set(buy,active);
			}
			bar.hidden=false;
		};
		let frame;
		const schedule = () => {
			if (!frame && !dismissed) frame = window.requestAnimationFrame(()=>{frame=0;refresh();});
		};
		window.addEventListener('scroll',schedule,{passive:true});
		window.addEventListener('resize',schedule);
		for (const event of ['jab:variant','jab:offers-rendered','visibilitychange']) document.addEventListener(event,schedule);
		window.addEventListener('jimmyPvProConsentRevoked',schedule);
		schedule();
	}

	function link(event) {
		if ((event.type === 'auxclick' && event.button !== 1) || (event.type === 'click' && event.button !== 0)) return;
		const anchor = event.target.closest?.('a[href]');
		const store = anchor?.closest('[data-jab-store]')?.dataset.jabStore;
		const shell = stickyShells.get(anchor) || anchor?.closest('[data-jab-token]');
		if (!store || !shell) return;
		const ticket = anchor.closest('[data-jab-ticket]');
		if (ticket && (ticket.dataset.state !== 'active' || (Number(ticket.dataset.end) > 0 && Date.now() >= (Number(ticket.dataset.end) + 1) * 1000))) {
			event.preventDefault();
			updateDates();
			return;
		}
		if (store === 'review') {
			send(shell, 'review', store);
			return;
		}
		if (anchor.dataset.jimmyPvTrackClick === '1' || Number(anchor.dataset.jimmyPvLinkId) > 0) return;
		send(shell, 'click', store);
		if (copied.has(shell)) send(shell, 'after_copy', store);
	}

	function selectVariant(event) {
		const input = event.target;
		if (!input.matches?.('[data-jab-dimension]')) return;
		const group = input.closest('[data-jab-variants]');
		const rows = JSON.parse(group.dataset.jabVariants);
		const previous = Number(group.dataset.jabSelected);
		const current = rows[previous];
		const dimension = input.dataset.jabDimension;
		const options = rows.map((row, index) => ({ row, index }))
			.filter(({ row }) => row[dimension] === input.value);
		const selected = options.find(({ row }) => Object.keys(row).every((key) => key === dimension || row[key] === current[key])) || options[0];
		if (!selected || selected.index === previous) return;
		const panel = group.querySelector('[data-jab-variant-panel]');
		const template = group.querySelector('template[data-jab-variant-template="' + selected.index + '"]');
		if (!template) return;
		const controls = input.closest('.jab-variant-controls');
		const slot = template.content.querySelector('[data-jab-variant-slot]');
		const restoreFocus = slot && document.activeElement === input;
		if (slot) slot.append(controls);
		const inactive = document.createElement('template');
		inactive.dataset.jabVariantTemplate = String(previous);
		for (const observedItem of panel.querySelectorAll('[data-jab-token], [data-jab-ticket]')) observer?.unobserve(observedItem);
		while (panel.firstChild) inactive.content.append(panel.firstChild);
		group.append(inactive);
		panel.append(template.content);
		template.remove();
		group.dataset.jabSelected = String(selected.index);
		for (const option of group.querySelectorAll('[data-jab-dimension]')) {
			option.checked = selected.row[option.dataset.jabDimension] === option.value;
		}
		if (restoreFocus) input.focus({ preventScroll: true });
		updateDates();
		group.dispatchEvent(new window.CustomEvent('jab:variant', { bubbles: true }));
	}

	window.jimmyAffiliateBox = {
		setConsent(value) {
			consent = value === true;
			if (!consent) {
				sessionInMemory = null;
				try { window.sessionStorage.removeItem(sessionKey); } catch {}
				resetDesignConsent();
			}
			if (consent) updateDates();
		},
		refresh(root) {
			updateDates();
			if (root && root.ownerDocument !== document) refreshFlyerCenters(root);
		},
		replaySaleMessages,
	};
	document.addEventListener('click', copy);
	document.addEventListener('change', selectVariant);
	document.addEventListener('click', link, true);
	document.addEventListener('auxclick', link, true);
	document.addEventListener('visibilitychange', () => {
		if (!document.hidden) {
			document.querySelectorAll('[data-jab-token] [data-jab-ticket], [data-jab-token]').forEach((item) => {
				if (!observed.has(item)) observer?.unobserve(item);
			});
			updateDates();
		}
	});
	window.addEventListener('jimmyPvProConsentGranted', () => setTimeout(updateDates, 0));
	window.addEventListener('jimmyPvProConsentRevoked', () => {
		sessionInMemory = null;
		try { window.sessionStorage.removeItem(sessionKey); } catch {}
		resetDesignConsent();
	});
	const hideBrokenImage = (image) => {
		if (image.matches?.('.jab-box .jab-images > img, .jab-box .jab-library-photo img')) image.hidden = true;
	};
	document.addEventListener('error', (event) => hideBrokenImage(event.target), true);
	document.querySelectorAll('.jab-box .jab-images > img, .jab-box .jab-library-photo img').forEach((image) => {
		if (image.complete && !image.naturalWidth && image.getAttribute('src')) hideBrokenImage(image);
	});
	window.addEventListener('pageshow', updateDates);
	updateDates();
	setupSticky();
})();
