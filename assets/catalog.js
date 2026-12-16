(() => {
	'use strict';

	if (!window.jabCatalog) return;
	const snapshots = new Map();
	let timer;
	let retryTimer;
	let delay = 2200;
	const pending = new Map();
	const inFlight = new Set();
	const postSaleChecks = new Map();
	const sourceKey = (card, provider, element) => {
		const key = card.dataset.jabCatalog + (provider ? ':' + provider : '');
		return key.startsWith('inline:') || card.hasAttribute('data-jab-catalog-variant') ? key + ':' + element.dataset.jabCatalogItem : key;
	};
	const keyFor = (card) => sourceKey(card, card.dataset.jabCatalogSource, card);
	const imageKey = (card, media) => media.dataset.jabImageToken ? sourceKey(card, media.dataset.jabStore, media) : keyFor(card);
	const saleKey = (card, badge) => sourceKey(card, badge.dataset.jabSecondarySale, badge);
	const flyerKey = (card, offer) => sourceKey(card, offer.dataset.jabFlyerOffer, offer);
	const sources = new Map();
	function updateSources() {
		sources.clear();
		for (const card of document.querySelectorAll('[data-jab-catalog]')) {
			if (card.dataset.jabCatalogToken) sources.set(keyFor(card), card.dataset.jabCatalogToken);
			for (const media of card.querySelectorAll('[data-jab-image-token]')) sources.set(imageKey(card, media), media.dataset.jabImageToken);
			for (const badge of card.querySelectorAll('[data-jab-offer-token]')) sources.set(saleKey(card, badge), badge.dataset.jabOfferToken);
			for (const offer of card.querySelectorAll('[data-jab-flyer-token]')) sources.set(flyerKey(card, offer), offer.dataset.jabFlyerToken);
		}
		for (const key of pending.keys()) {
			if (!sources.has(key)) pending.delete(key);
		}
	}
	const activeSale = (item, now) => item?.at <= now && item.sale?.start <= now && item.sale.end > now;

	function renderImage(media, item) {
		const img = media.querySelector('img');
		const frame = media.closest('.jab-catalog-photo') || media;
		const src = item?.image || '';
		if (src && img.getAttribute('src') !== src) {
			img.hidden = false;
			img.src = src;
		}
		if (!src) img.removeAttribute('src');
		frame.hidden = !src;
	}

	function renderDeadline(element, sale) {
		if (!element) return;
		const time = element.querySelector('time');
		const label = sale?.displayEnd || '';
		if (time.textContent !== label) time.textContent = label;
		if (label) time.dateTime = new Date(sale.sale.end * 1000).toISOString();
		else time.removeAttribute('datetime');
		element.hidden = !label;
	}

	function renderOffer(container, item, now, flyer = false) {
		const fresh = item?.at <= now;
		const price = container.querySelector('[data-jab-catalog-price]');
		const sale = container.querySelector('[data-jab-catalog-sale]');
		const discount = container.querySelector('[data-jab-catalog-discount]');
		if (price) {
			const expiredOffer = item?.sale && item.sale.start <= item.at && item.at < item.sale.end && item.sale.end <= now;
			const amount = fresh && !expiredOffer && item.price;
			price.querySelector('[data-jab-amount], strong').textContent = amount ? (item.displayAmount ?? amount) : '';
			const tax = price.querySelector('[data-jab-price-tax]');
			if (tax) {
				tax.textContent = amount ? (item.displayTax || '') : '';
				tax.hidden = !tax.textContent;
			}
			const time = price.querySelector('.jab-price-checked time');
			if (time) time.textContent = amount ? item.displayAt : '';
			price.hidden = !amount;
			const fallback = container.querySelector('[data-jab-price]:has([data-jab-price-fallback])');
			if (fallback) fallback.hidden = Boolean(amount);
		}
		const active = fresh && activeSale(item, now);
		const rate = container.querySelector('[data-jab-discount-rate]');
		if (discount) {
			const expiredOffer = activeSale(item, item?.at) && item.sale.end <= now;
			const value = fresh && !expiredOffer && item.discount;
			const visible = Boolean((!flyer || active) && value && (rate ? value.percent : value.off) && (!value.timed || active));
			for (const part of ['basis', 'regular', 'off']) {
				const label = discount.querySelector('[data-jab-discount-' + part + ']');
				if (label) label.textContent = visible ? value[part] : '';
			}
			discount.hidden = !visible;
			if (rate) {
				rate.textContent = visible ? value.percent : '';
				rate.hidden = !visible;
			}
		}
		if (sale) {
			sale.hidden = !active;
			const bubble = container.querySelector('.jab-catalog-offer .jab-sale-bubble[data-jab-catalog-sale-end]');
			const fallback = container.querySelector('.jab-catalog-offer [data-jab-catalog-sale-end]:not(.jab-sale-bubble)');
			const besideRate = bubble && rate && !rate.hidden && price && !price.hidden;
			renderDeadline(bubble, active && besideRate ? item : null);
			renderDeadline(fallback, active && !besideRate ? item : null);
		}
		return { price, sale };
	}

	function render() {
		clearTimeout(timer);
		const now = Math.floor(Date.now() / 1000);
		let next = Infinity;
		const expired = [];
		for (const [key, item] of snapshots) {
			if (item.until <= now) {
				snapshots.delete(key);
				if (sources.has(key)) expired.push([key, sources.get(key)]);
			} else {
				if (item.refreshAt <= now && sources.has(key)) {
					delete item.refreshAt;
					expired.push([key, sources.get(key)]);
				}
				next = Math.min(item.until, next);
				if (item.at > now) next = Math.min(item.at, next);
				if (item.sale?.start > now) next = Math.min(item.sale.start, next);
				if (item.sale?.end > now) next = Math.min(item.sale.end, next);
			}
		}
		for (const card of document.querySelectorAll('[data-jab-catalog]')) {
			const key = keyFor(card);
			const item = snapshots.get(key);
			const page = card.dataset.jabCatalogPage;
			const fresh = item && (!page || item.normalUrl === page);
			const ready = (!card.dataset.jabCatalogToken || fresh) &&
				Array.from(card.querySelectorAll('[data-jab-offer-token]')).every(badge => snapshots.has(saleKey(card, badge))) &&
				Array.from(card.querySelectorAll('[data-jab-flyer-token]')).every(offer => snapshots.has(flyerKey(card, offer)));
			card.dataset.jabOfferReady = ready ? '1' : '0';
			const credit = card.querySelector('[data-jab-catalog-credit]');
			const name = card.querySelector('[data-jab-offer-name]');
			const maker = card.querySelector('[data-jab-offer-maker]');
			for (const media of card.querySelectorAll('[data-jab-catalog-image]')) {
				const photo = snapshots.get(imageKey(card, media));
				const destination = media.dataset.jabImageToken ? media.dataset.jabImagePage : page;
				renderImage(media, photo && (!destination || photo.normalUrl === destination) ? photo : null);
			}
			const { price, sale } = renderOffer(card.querySelector('[data-jab-primary-offer]') || card, fresh ? item : null, now);
			if (name) {
				name.textContent = fresh && item.name || '';
				name.hidden = !name.textContent;
				card.querySelector('[data-jab-name-fallback]').hidden = !name.hidden;
			}
			if (maker) {
				maker.textContent = fresh && item.maker || '';
				maker.hidden = !maker.textContent;
			}
			if (credit) credit.hidden = ![card.querySelector('.jab-images > [data-jab-catalog-image]'), price, sale, name, maker]
				.some((part) => part && !part.hidden);
			for (const badge of card.querySelectorAll('[data-jab-offer-token]')) {
				const offer = snapshots.get(saleKey(card, badge));
				const matches = offer && (!badge.dataset.jabOfferPage || offer.normalUrl === badge.dataset.jabOfferPage);
				const percent = matches && activeSale(offer, now) && offer.discount?.percent;
				badge.querySelector('strong').textContent = percent || '';
				badge.hidden = !percent;
				renderDeadline(badge.querySelector('[data-jab-catalog-sale-end]'), percent ? offer : null);
				const source = card.querySelector('[data-jab-secondary-credit="' + badge.dataset.jabSecondarySale + '"]');
				if (source) source.hidden = badge.hidden;
			}
			for (const offer of card.querySelectorAll('[data-jab-flyer-token]')) {
				const entry = snapshots.get(flyerKey(card, offer));
				const matches = entry && (!offer.dataset.jabOfferPage || entry.normalUrl === offer.dataset.jabOfferPage);
				const sale = offer.querySelector('[data-jab-flyer-sale="api"]');
				sale.dataset.start = matches && entry.sale ? Math.max(entry.at, entry.sale.start) : 0;
				sale.dataset.end = matches && entry.sale ? Math.min(entry.until, entry.sale.end) : 0;
				renderDeadline(sale.querySelector('[data-jab-catalog-sale-end]'), matches && entry.sale && !entry.sale.endUnknown ? entry : null);
				const { price } = renderOffer(offer, matches ? entry : null, now, true);
				const credit = offer.querySelector('[data-jab-flyer-credit]');
				if (credit) credit.hidden = !price || price.hidden;
			}
		}
		window.jimmyAffiliateBox?.refresh();
		for (const note of document.querySelectorAll('[data-jab-amazon-article-note]')) {
			const related = note.parentElement.querySelectorAll('[data-jab-amazon-note]');
			note.hidden = !Array.from(related).some(card => card.querySelector(
				'[data-jab-store="amazon"][data-jab-offer-name]:not([hidden]), [data-jab-store="amazon"][data-jab-offer-maker]:not([hidden]), [data-jab-catalog-source="amazon"] .jab-catalog-offer:not([data-jab-flyer-offer] *) :is([data-jab-catalog-price], [data-jab-catalog-sale]):not([hidden], [hidden] *), [data-jab-flyer-offer="amazon"] [data-jab-catalog-price]:not([hidden], [hidden] *), [data-jab-secondary-sale="amazon"]:not([hidden])'
			));
		}
		document.dispatchEvent(new window.Event('jab:offers-rendered'));
		if (Number.isFinite(next)) timer = setTimeout(render, Math.max(50, (next - now) * 1000 + 50));
		if (expired.length) enqueue(expired);
	}

	function enqueue(entries) {
		// A new selection must not wait for an unrelated retry or request.
		const ready = [];
		for (const [key, token] of entries) {
			if (inFlight.has(key) || pending.has(key)) continue;
			if (document.hidden) pending.set(key, token);
			else ready.push([key, token]);
		}
		if (ready.length) void load(ready);
	}

	function retry() {
		clearTimeout(retryTimer);
		retryTimer = undefined;
		if (document.hidden || !pending.size) return;
		const entries = [...pending];
		pending.clear();
		enqueue(entries);
	}

	async function load(entries) {
		for (const [key] of entries) inFlight.add(key);
		for (let start = 0; start < entries.length; start += 20) {
			const requested = entries.slice(start, start + 20);
			const controller = new AbortController();
			const timeout = setTimeout(() => controller.abort(), 15000);
			try {
				const items = JSON.stringify(Object.fromEntries(requested));
				const body = new URLSearchParams({ action: 'jab_catalog', items });
				const response = await fetch(window.jabCatalog.url, { method: 'POST', signal: controller.signal,
					credentials: requested.some(([key]) => key.startsWith('inline:')) ? 'same-origin' : 'omit', cache: 'no-store', body });
				const result = await response.json();
				if (response.ok === false || !result.success || !result.data) throw new Error();
				for (const [key, token] of requested) {
					const item = result.data[key];
					if (item?.pending && sources.has(key)) pending.set(key, token);
					if (!item?.until) continue;
					if (item.until <= Date.now() / 1000) {
						// A clock difference must not keep reloading the same expired response.
						if (sources.has(key)) pending.set(key, token);
						continue;
					}
					// Give WP-Cron a short chance to finish, keeping the photo and name visible.
					if (item.refreshAt <= Date.now() / 1000 && sources.has(key)) {
						delete item.refreshAt;
						const checks = postSaleChecks.get(key) || 0;
						if (checks < 4) {
							postSaleChecks.set(key, checks + 1);
							pending.set(key, token);
						}
					} else postSaleChecks.delete(key);
					snapshots.set(key, item);
				}
			} catch {
				for (const [key, token] of requested) {
					if (sources.has(key)) pending.set(key, token);
				}
			} finally {
				clearTimeout(timeout);
				for (const [key] of requested) inFlight.delete(key);
			}
			render();
		}
		if (pending.size && !document.hidden && !retryTimer) {
			retryTimer = setTimeout(retry, delay);
			delay = Math.min(90000, delay * 2);
		} else if (!pending.size) {
			clearTimeout(retryTimer);
			retryTimer = undefined;
			delay = 2200;
		}
	}

	document.addEventListener('error', (event) => {
		if (event.target.matches?.('[data-jab-catalog-image] img')) event.target.hidden = true;
	}, true);
	document.addEventListener('jab:variant', () => {
		updateSources();
		render();
		enqueue([...sources].filter(([key]) => !snapshots.has(key)));
	});
	window.addEventListener('pageshow', render);
	document.addEventListener('visibilitychange', () => {
		if (!document.hidden) { render(); retry(); }
	});
	updateSources();
	enqueue(sources);
})();
