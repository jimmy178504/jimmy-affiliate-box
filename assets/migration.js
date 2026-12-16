(() => {
	'use strict';

	const page = document.querySelector('[data-jab-migration]');
	if (!page || !window.fetch) return;

	const progress = page.querySelector('[data-jab-migration-progress]');
	const status = page.querySelector('[data-jab-migration-status]');
	const errorPanel = page.querySelector('[data-jab-migration-error]');
	const buttons = page.querySelectorAll('[data-jab-migration-form] button[type="submit"]');
	let running = false;

	const picker = page.querySelector('[data-jab-select-products]');
	const selected = new Set();
	if (picker) {
		const form = picker.closest('form');
		const search = picker.querySelector('[data-jab-product-search]');
		const list = picker.querySelector('[data-jab-product-options]');
		const count = picker.querySelector('[data-jab-checked]');
		const previous = picker.querySelector('[data-jab-page-back]');
		const next = picker.querySelector('[data-jab-page-next]');
		const submit = picker.querySelector('[data-jab-preview-selected]');
		let number = 1;
		let pages = 1;
		let request;
		let timeout;

		function updateCount() {
			count.textContent = selected.size + '件を選択中';
			submit.disabled = !selected.size || selected.size > 250;
			if (selected.size > 250) count.textContent += '（一度に250件まで）';
		}

		async function load() {
			request?.abort();
			const controller = new AbortController();
			request = controller;
			const body = new URLSearchParams(new FormData(form));
			body.set('action', 'jab_migration_step');
			body.set('task', 'list_products');
			body.set('query', search.value.trim());
			body.set('page_number', number);
			list.textContent = '商品を確認しています…';
			previous.disabled = next.disabled = true;
			try {
				const response = await fetch(page.dataset.endpoint, { method: 'POST', body, credentials: 'same-origin', signal: controller.signal });
				const reply = await response.json();
				if (!reply.success) throw new Error(typeof reply.data === 'string' ? reply.data : '商品を取得できませんでした。');
				pages = reply.data.pages;
				list.replaceChildren();
				for (const item of reply.data.items) {
					const row = document.createElement('div');
					const label = document.createElement('label');
					const state = document.createElement('small');
					const box = document.createElement('input');
					box.type = 'checkbox';
					box.checked = selected.has(item.id);
					box.disabled = item.existing;
					box.addEventListener('change', () => {
						if (box.checked) selected.add(item.id);
						else selected.delete(item.id);
						updateCount();
					});
					label.append(box, document.createTextNode(item.name));
					state.textContent = item.status || (item.existing ? '取込済み' : '取込可能');
					row.append(label, state);
					list.append(row);
				}
				if (!reply.data.items.length) list.textContent = '一致する商品がありません。';
				previous.disabled = number <= 1;
				next.disabled = number >= pages;
			} catch (error) {
				if (!controller.signal.aborted) list.textContent = error.message;
			}
			updateCount();
		}
		picker.addEventListener('toggle', () => { if (picker.open && !request) load(); });
		search.addEventListener('input', () => {
			number = 1;
			clearTimeout(timeout);
			timeout = setTimeout(load, 250);
		});
		previous.addEventListener('click', () => { if (number > 1) { number -= 1; load(); } });
		next.addEventListener('click', () => { if (number < pages) { number += 1; load(); } });
		updateCount();
	}

	page.addEventListener('submit', async (event) => {
		const form = event.target;
		if (!form.matches('[data-jab-migration-form]') || !event.submitter) return;
		event.preventDefault();
		if (running) return;

		const body = new URLSearchParams(new FormData(form));
		body.set('task', event.submitter.value);
		body.set('action', 'jab_migration_step');
		if (event.submitter.matches('[data-jab-preview-selected]')) {
			if (!selected.size || selected.size > 250) return;
			body.set('selected_only', '1');
			body.set('selected_ids', [...selected].join(','));
		}
		running = true;
		buttons.forEach((button) => { button.disabled = true; });
		progress.hidden = false;
		status.textContent = page.dataset.starting;
		progress.scrollIntoView({ block: 'nearest' });
		try {
			while (running) {
				const response = await fetch(page.dataset.endpoint, { method: 'POST', credentials: 'same-origin', body });
				const result = await response.json();
				if (!result.success) {
					if (typeof result.data === 'string') errorPanel.querySelector('[role="alert"]').textContent = result.data;
					throw new Error('Migration request failed');
				}
				const { done, label, progress: counts, run } = result.data;
				status.textContent = `${label} · ${counts}`;
				if (done) {
					window.location.replace(page.dataset.returnUrl);
					return;
				}
				body.set('task', 'next');
				body.set('run', run);
				body.delete('copy_api');
				body.delete('selected_ids');
			}
		} catch {
			progress.hidden = true;
			const message = errorPanel.querySelector('[role="alert"]');
			message.textContent = message.textContent || page.dataset.interrupted;
			errorPanel.hidden = false;
			errorPanel.querySelector('a').focus();
		}
	});
})();
