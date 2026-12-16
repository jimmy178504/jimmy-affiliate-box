(() => {
	'use strict';
	document.querySelector('[data-jab-print]')?.addEventListener('click', () => window.print());
	for (const id of document.querySelectorAll('.jab-growth input[name="article"]')) {
		const area = document.createElement('div');
		area.className = 'jab-find-post';
		const label = document.createElement('label');
		label.textContent = '記事タイトルで検索';
		const query = document.createElement('input');
		query.type = 'search';
		query.placeholder = '選ぶとIDを入力します';
		query.autocomplete = 'off';
		const matches = document.createElement('div');
		matches.setAttribute('aria-live','polite');
		label.append(query);
		area.append(label,matches);
		id.closest('label').before(area);
		let sequence = 0, timer;
		id.addEventListener('input',()=>{ ++sequence; query.value=''; matches.replaceChildren(); });
		query.addEventListener('input',()=>{
			const run = ++sequence;
			clearTimeout(timer);
			id.value = '';
			matches.replaceChildren();
			if (!query.value.trim()) return;
			timer=setTimeout(async()=>{
				try {
					const body=new URLSearchParams({action:'jab_growth_lookup',term:query.value,_ajax_nonce:window.jabGrowth.nonce});
					const reply=await (await fetch(window.ajaxurl,{method:'POST',body})).json();
					if (run!==sequence) return;
					if (!reply.success) throw Error();
					if (!reply.data.length) matches.textContent='記事が見つかりません。';
					for (const item of reply.data) {
						const choose=document.createElement('button');
						choose.type='button';
						choose.textContent=item.title+'（#'+item.id+'）';
						choose.onclick=()=>{ id.value=item.id; query.value=item.title; matches.replaceChildren(); query.focus(); };
						matches.append(choose);
					}
				} catch { if (run===sequence) matches.textContent='検索できません。記事IDを入力してください。'; }
			},300);
		});
	}
	const form = document.querySelector('.jab-earn-import');
	if (!form) return;
	const file = form.querySelector('[data-jab-file]');
	const mapping = form.querySelector('[data-jab-map]');
	const columns = form.querySelector('[data-jab-columns]');
	const values = form.querySelector('[data-jab-values]');
	const error = form.querySelector('[data-jab-error]');
	const fields = {
		ref: ['成果ID','成果番号','明細ID','取引ID'], occurred: ['発生日','成果発生日','成果発生日時'],
		amount: ['報酬額','報酬金額','成果報酬額'], state: ['状態','ステータス','承認状態'],
		approved: ['承認日','成果承認日','承認日時'], merchant: ['販売先','ECサイト','販売サイト'],
		article: ['WordPress記事ID'], product: ['WordPress商品ID']
	};
	const states = {pending:'未確定',approved:'承認',denied:'否認',cancelled:'取消・全額返金'};
	const stores = {amazon:'Amazon',rakuten:'楽天市場',yahoo:'Yahoo!ショッピング',aliexpress:'AliExpress',other:'その他・不明'};
	function parse(text) {
		const sep = text.split(/\r?\n/, 1)[0].includes('\t') ? '\t' : ',';
		let quoted = false, end = false, word = '', row = [];
		const result = [];
		for (let i = 0; i <= text.length; i++) {
			const ch = text[i] || '\n';
			if (quoted) {
				if (ch === '"' && text[i+1] === '"') { word += '"'; i++; }
				else if (ch === '"') { quoted = false; end = true; }
				else word += ch;
			} else if (ch === sep || ch === '\r' || ch === '\n') {
				row.push(word.trim());
				if (row.length > 200) throw Error('200列以内のCSVにしてください。');
				word = ''; end = false;
				if (ch !== sep) {
					if (row.some(Boolean)) result.push(row);
					row = [];
					if (ch === '\r' && text[i+1] === '\n') i++;
				}
				if (result.length > 1001) throw Error('200列、1,000件以内に分けてください。');
			} else if (end || (ch === '"' && word)) throw Error('ダブルクォートの位置を確認してください。');
			else if (ch === '"') quoted = true;
			else word += ch;
		}
		if (quoted || result.length < 2 || result.some(r => r.length !== result[0].length)) throw Error('1行目に見出しがあり、各行の列数が同じCSVを使用してください。');
		return result;
	}
	function select(root, text, options, current = '', required = true) {
		const label = document.createElement('label');
		label.textContent = text;
		const field = document.createElement('select');
		field.required = required;
		for (const [value, title] of [['',required?'選択してください':'指定しない'], ...Object.entries(options)]) {
			const option = document.createElement('option');
			option.value = value; option.textContent = title;
			field.append(option);
		}
		field.value = String(current);
		label.append(field); root.append(label);
		return field;
	}
	let rows = [], inputs = {}, aliases = {}, request = 0;
	function remap() {
		values.replaceChildren(); aliases = {}; error.textContent = '';
		for (const key of ['state','merchant']) {
			const index = inputs[key].value;
			if (index === '') {
				if (key === 'merchant') aliases.store = select(values,'全行の販売先',stores,'other');
				continue;
			}
			const distinct = new Set(rows.map(row=>row[index]));
			if (distinct.size > 40) { error.textContent = '状態・販売先の種類が多いため、指定した列を確認してください。'; return; }
			const map = new Map(); aliases[key] = map;
			const options = key === 'state' ? states : stores;
			for (const raw of distinct) {
				const exact = Object.keys(options).find(k => raw === options[k] || raw.toLowerCase() === k);
				const matched = ({承認済み:'approved',承認済:'approved',未承認:'pending',承認待ち:'pending',キャンセル:'cancelled',取消:'cancelled'})[raw];
				const choice = exact || (key === 'state' ? matched : '') || '';
				map.set(raw,select(values, fields[key][0]+'「'+(raw || '空欄')+'」の扱い',options,choice));
			}
		}
	}
	file.addEventListener('change', async () => {
		const token = ++request;
		mapping.hidden = true;
		form.elements.data.value = ''; error.textContent = '';
		try {
			const source = file.files[0];
			if (!source) return;
			if (source.size > 2097152) throw Error('2MB以内のCSVを選んでください。');
			const bytes = await source.arrayBuffer();
			if (token !== request) return;
			let text;
			try { text = new window.TextDecoder('utf-8',{fatal:true}).decode(bytes); }
			catch { text = new window.TextDecoder('shift_jis',{fatal:true}).decode(bytes); }
			const [names, ...data] = parse(text);
			rows = data; inputs = {}; columns.replaceChildren();
			for (const [key, labels] of Object.entries(fields)) {
				const matches = names.map((s,i)=>labels.includes(s)?i:-1).filter(i=>i>=0);
				const match = matches.length===1 ? matches[0] : -1;
				const required = ['ref','occurred','amount','state'].includes(key);
				inputs[key] = select(columns,labels[0]+(required?'（必須）':''), names.map((s,i)=> (i+1)+'　'+s),match<0?'':match,required);
			}
			inputs.state.onchange = inputs.merchant.onchange = remap;
			remap(); mapping.hidden = false;
		} catch (e) { error.textContent = e.message; }
	});
	form.addEventListener('submit', e=>{
		try {
			if (mapping.hidden || !aliases.state || (!aliases.merchant && !aliases.store)) throw Error('列の指定を確認してください。');
			const cols = Object.values(inputs).map(i=>i.value).filter(Boolean);
			if (new Set(cols).size !== cols.length) throw Error('同じ列を複数の項目に指定できません。');
			const result = rows.map(row=>{
				const r = Object.fromEntries(Object.entries(inputs).map(([key,input])=>[key,row[input.value] || '']));
				r.state = aliases.state.get(r.state).value;
				r.merchant = aliases.store ? aliases.store.value : aliases.merchant.get(r.merchant).value;
				return r;
			});
			form.elements.data.value = JSON.stringify(result);
		} catch (err) { e.preventDefault(); error.textContent = err.message; }
	});
})();
