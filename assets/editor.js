(() => {
	'use strict';

	const { createElement: h, Fragment, useEffect, useId, useRef, useState, useSyncExternalStore } = wp.element;
	const { InspectorControls, useBlockProps } = wp.blockEditor;
	const { PanelBody, Button } = wp.components;
	const { useSelect, dispatch } = wp.data;
	const { request, Display, ProductForm, ResultGrid, SearchBar, previewClick, catalogNotice, LinkCheck, PreviewDate, AppearancePicker, t } = window.jabFields;
	const blockName = 'jimmy-affiliate-box/product';
	const defaults = {};
	let cardReports = {};
	const reportListeners = new Set();
	const subscribeReports = (callback) => {
		reportListeners.add(callback);
		return () => reportListeners.delete(callback);
	};
	const getReports = () => cardReports;

	function reportCard(id, data) {
		cardReports = { ...cardReports };
		if (data) cardReports[id] = data;
		else delete cardReports[id];
		reportListeners.forEach((callback) => callback());
	}

	function flatten(blocks) {
		return blocks.flatMap((block) => [block, ...flatten(block.innerBlocks || [])]);
	}

	function ArticleCardReview() {
		const ids = useSelect((select) => {
			const editor = select('core/block-editor');
			return editor.getClientIdsWithDescendants().filter((id) => editor.getBlockName(id) === blockName);
		}, []);
		const reports = useSyncExternalStore(subscribeReports, getReports);
		const [onlyIssues, setOnlyIssues] = useState(false);
		const states = { matched: 'もしも適用済み', normal: '通常リンク', other: '別の広告リンク', mismatch: 'もしもIDが不一致', unregistered: 'もしもID未設定', unverified: 'もしもリンクを要確認', missing: 'リンク未設定' };
		const warn = new Set(['mismatch', 'unregistered', 'unverified', 'missing']);
		const rows = ids.map((id, index) => {
			const result = reports[id];
			const links = Object.entries(result?.destinations || {}).filter(([, link]) => link.enabled);
			const issues = [];
			if (result?.error) issues.push(result.error);
			else if (result?.empty) issues.push(t('商品を選んでください'));
			else if (result) {
				if (result.visibility && result.visibility !== 'publish') issues.push(t('商品が未公開です'));
				if (result.image?.nameMissing) issues.push(t('商品名を確認してください'));
				if (['missing', 'unavailable'].includes(result.image?.status)) issues.push(t('商品画像を確認してください'));
				if (!links.length || links.some(([, link]) => warn.has(link.check?.state) || link.check?.hint || link.destination === 'hidden')) {
					issues.push(t('購入リンクを確認してください'));
				}
			}
			return { id, index, result, links, issues };
		});
		if (!ids.length) return null;
		const issueCount = rows.filter(({ issues }) => issues.length).length;
		function jumpTo(id) {
			dispatch('core/block-editor').selectBlock(id);
			const canvas = document.querySelector('iframe[name="editor-canvas"]')?.contentDocument || document;
			canvas.getElementById('block-' + id)?.scrollIntoView({ block: 'center' });
		}
		return h(wp.editor.PluginDocumentSettingPanel, { name: 'jab-article-cards', title: t('商品カードを一括確認'), className: 'jab-article-review' },
			h('p', { role: 'status' }, ids.length + t('件の商品カード') + ' · ' + t('要確認') + ' ' + issueCount + t('件')),
			h('label', { className: 'jab-article-filter' }, h('input', { type: 'checkbox', checked: onlyIssues, onChange: (event) => setOnlyIssues(event.target.checked) }), t('要確認だけ表示')),
			h('ol', { className: 'jab-article-cards' }, rows.filter(({ issues }) => !onlyIssues || issues.length).map(({ id, index, result, links, issues }) => h('li', { key: id },
				h(Button, { variant: 'link', onClick: () => jumpTo(id) }, result?.image?.cardTitle || t('商品カード') + ' ' + (index + 1)),
				!result && h('p', null, t('確認中…')),
				!issues.length && result?.image?.status === 'pending' && h('p', null, t('画像を取得中です')),
				issues.length > 0 && h('p', { className: 'jab-article-warning' }, issues.join('。')),
				links.length > 0 && h('ul', null, links.map(([store, link]) => h('li', { key: store },
					h('strong', null, link.label || store), ' · ', t(link.destination === 'search' ? '検索結果' : link.destination === 'hidden' ? 'リンク未設定' : '商品ページ'),
					link.check && h('small', null, t(states[link.check.state] || '要確認')),
					link.previewUrl && h('a', { href: link.previewUrl, target: '_blank', rel: 'noopener noreferrer' }, t('行き先を確認')),
					link.check?.hint && h('small', null, link.check.hint))))))));
	}

	function SelectProduct({ pick }) {
		const id = useId();
		const [search, setSearch] = useState('');
		const [page, setPage] = useState(1);
		const [result, setResult] = useState(null);
		const [error, setError] = useState('');
		const [retry, setRetry] = useState(0);
		const loaded = result?.search === search && result?.page === page && result?.retry === retry;
		useEffect(() => {
			const controller = new AbortController();
			const timeout = setTimeout(() => request('list', { query: search, page }, controller.signal).then((response) => {
				setResult({ ...response, search, page, retry });
			}).catch((requestError) => {
				if (requestError.name !== 'AbortError') setError(requestError.message);
			}), 240);
			return () => { clearTimeout(timeout); controller.abort(); };
		}, [search, page, retry]);

		return h('section', { className: 'jab-discovery jab-selector', 'aria-labelledby': id + '-heading' },
			h('div', { className: 'jab-discovery-head' }, h('h3', { id: id + '-heading' }, t('登録済みの商品を探す'))),
			h('div', { className: 'jab-discovery-panel' },
				h(SearchBar, { label: '登録済み商品を検索', placeholder: '商品名・型番・商品コード', value: search, change: (value) => {
					setSearch(value);
					setPage(1);
					setError('');
				}, submit: () => { setError(''); setRetry(retry + 1); }, button: '検索' }),
				error ? h('p', { role: 'alert', className: 'jab-search-error' }, error)
					: !loaded ? h('p', { role: 'status', className: 'jab-search-help' }, t('登録済み商品を読み込んでいます…'))
						: !result.items.length ? h('p', { role: 'status', className: 'jab-search-empty' }, t('一致する登録済み商品がありません。'))
							: h(Fragment, null,
								h(ResultGrid, { items: result.items, select: (item) => pick(item.id) }),
								result.pages > 1 && h('div', { className: 'jab-result-pagination' },
									h(Button, { variant: 'secondary', disabled: page === 1, onClick: () => setPage(page - 1) }, t('前へ')),
									h('span', null, page + ' / ' + result.pages),
									h(Button, { variant: 'secondary', disabled: page >= result.pages, onClick: () => setPage(page + 1) }, t('次へ'))))));
	}

	function Edit({ attributes, setAttributes, clientId }) {
		const blockProps = useBlockProps();
		const { productId, inlineProduct, instanceId, overrides = defaults } = attributes;
		const hasCard = productId > 0 || Boolean(inlineProduct);
		const [selecting, setSelecting] = useState(!hasCard);
		const [editing, setEditing] = useState(false);
		const [creating, setCreating] = useState(false);
		const [product, setProduct] = useState(null);
		const [status, setStatus] = useState('');
		const [busy, setBusy] = useState(false);
		const [html, setHtml] = useState(null);
		const [previewNotice, setPreviewNotice] = useState('');
		const [visibility, setVisibility] = useState('');
		const [update, setUpdate] = useState(0);
		const [canEdit, setCanEdit] = useState(false);
		const [editUrl, setEditUrl] = useState('');
		const [destinations, setDestinations] = useState(null);
		const [previewAt, setPreviewAt] = useState('');
		const [appearance, setAppearance] = useState('standard');
		const displayMode = overrides.design?.displayMode ?? (inlineProduct || product)?.design?.displayMode ?? window.jabAdmin.design.displayMode;
		const varied = displayMode === 'random' || displayMode === 'ab';
		const previewAppearance = varied ? appearance : '';
		const hasUninsertedProduct = editing && (creating || inlineProduct) && Boolean(product?.name?.trim());
		const firstForId = useSelect((select) => instanceId && flatten(select('core/block-editor').getBlocks()).find((block) =>
			block.name === blockName && block.attributes.instanceId === instanceId)?.clientId, [instanceId]);

		useEffect(() => {
			if (!hasUninsertedProduct) return undefined;
			const editor = dispatch('core/editor');
			const lock = 'jab-product-insert-' + clientId;
			editor?.lockPostSaving?.(lock);
			return () => editor?.unlockPostSaving?.(lock);
		}, [clientId, hasUninsertedProduct]);
		useEffect(() => {
			if (!instanceId || (firstForId && firstForId !== clientId)) {
				setAttributes({ instanceId: window.crypto?.randomUUID?.() || clientId });
			}
		}, [instanceId, firstForId, clientId]);
		useEffect(() => {
			if (!productId) return undefined;
			const refreshOnFocus = () => setUpdate((current) => current + 1);
			window.addEventListener('focus', refreshOnFocus);
			return () => window.removeEventListener('focus', refreshOnFocus);
		}, [productId]);
		useEffect(() => {
			if (!productId || editing) return undefined;
			const controller = new AbortController();
			request('get', { id: productId }, controller.signal).then((result) => {
				setProduct(result.product);
				setCanEdit(result.editable);
				setEditUrl(result.editUrl || '');
			}).catch((error) => { if (error.name !== 'AbortError') setStatus(error.message); });
			return () => controller.abort();
		}, [productId, update, editing]);
		useEffect(() => {
			if (!hasCard) { setHtml(''); setPreviewNotice(''); reportCard(clientId, { empty: true }); return () => reportCard(clientId); }
			if (!previewAt) reportCard(clientId);
			setDestinations(null);
			const controller = new AbortController();
			let timeout;
			function load(retries, delay) {
				timeout = setTimeout(async () => {
					try {
						const result = inlineProduct
							? await request('preview_draft', { product: inlineProduct, overrides, previewAt, previewAppearance }, controller.signal)
							: await request('preview', { id: productId, overrides, previewAt, previewAppearance }, controller.signal);
						if (controller.signal.aborted) return;
						setHtml(result.html);
						setVisibility(result.visibility || '');
						setDestinations(result.destinations);
						setPreviewNotice(catalogNotice(result.image));
						reportCard(clientId, { image: result.image, destinations: result.destinations, visibility: result.visibility });
						if (!previewAt && result.image?.refresh && retries) load(retries - 1, 2200);
						else if (!previewAt && result.image?.until) load(2, Math.max(100, result.image.until * 1000 - Date.now() + 100));
					} catch (error) {
						if (error.name !== 'AbortError') { setStatus(error.message); reportCard(clientId, { error: error.message }); }
					}
				}, delay);
			}
			load(2, 250);
			return () => { clearTimeout(timeout); controller.abort(); };
		}, [clientId, hasCard, productId, inlineProduct, overrides, update, previewAt, previewAppearance]);
		const previewRef = useRef(null);
		useEffect(() => { if (html) window.jimmyAffiliateBox?.refresh(previewRef.current); }, [html, editing, selecting]);
		useEffect(() => () => reportCard(clientId), [clientId]);

		function finishSelection() {
			setHtml(null);
			setVisibility('');
			setPreviewNotice('');
			setDestinations(null);
			setEditing(false);
			setCreating(false);
			setSelecting(false);
			setStatus('');
		}

		function pick(id) {
			if (id !== productId || inlineProduct) finishSelection();
			else {
				setSelecting(false);
				setEditing(false);
			}
			setAttributes({ productId: id, inlineProduct: undefined });
		}

		async function save(title, scope = 'library', listTitle = product?.name, publish = false) {
			const editor = dispatch('core/editor');
			const lock = 'jab-product-save-' + clientId;
			editor?.lockPostSaving?.(lock);
			setBusy(true);
			try {
				if (scope === 'article' || (inlineProduct && !creating)) {
					const article = wp.data.select('core/editor').getCurrentPostId();
					const result = await request('article_card', { article, product: { ...product, name: listTitle || product?.name || title }, title });
					finishSelection();
					setAttributes({ productId: 0, inlineProduct: result.product });
					setStatus(t(creating ? 'この記事だけにカードを追加しました。' : 'カードを更新しました。'));
				} else {
					const result = await request('save', { id: creating ? 0 : productId, product: { ...product, name: listTitle }, title, publish });
					pick(result.product.id);
					setUpdate((current) => current + 1);
					setStatus(t(publish ? '商品を公開しました。' : creating ? '商品一覧に保存し、記事に追加しました。' : '商品を保存しました。'));
				}
			} catch (error) { setStatus(error.message); }
			finally { editor?.unlockPostSaving?.(lock); setBusy(false); }
		}

		const canPublish = canEdit && window.jabAdmin.canCreate && ['draft', 'pending'].includes(visibility);
		return h(Fragment, null,
			hasCard && h(InspectorControls, null, h(PanelBody, { title: t('このカードの表示を変える') },
				h(Display, { value: overrides, product: inlineProduct || product || defaults, change: (value) => setAttributes({ overrides: value }) }))),
			h('div', blockProps,
				h('section', { className: 'jab-editor-control' },
					h('div', { className: 'jab-editor-head' },
						h('strong', null, creating ? t('商品を登録する') : 'Affiliate Box'),
						h('div', { className: 'jab-editor-actions' },
							(hasCard || !selecting) && !creating && h(Button, { variant: 'secondary', 'aria-pressed': selecting, onClick: () => { setSelecting(!selecting); setEditing(false); setCreating(false); } }, t(selecting ? '選択をキャンセル' : hasCard ? '商品を選び直す' : '登録済み商品')),
							window.jabAdmin.canCreate && !editing && !hasCard && !creating && h(Button, { variant: 'tertiary', onClick: () => { setProduct({}); setCreating(true); setSelecting(false); setEditing(true); } }, t('新しい商品を登録')),
							canEdit && editUrl && !selecting && !editing && h(Button, { variant: 'secondary', href: editUrl, target: '_blank',
								rel: 'noopener noreferrer' }, t('商品編集を開く')),
							inlineProduct && !selecting && !editing && h(Button, { variant: 'tertiary', onClick: () => {
								setProduct(inlineProduct); setEditing(true); setStatus('');
							} }, t('このカードを編集')))),
					status && h('p', { className: 'jab-editor-status', role: 'status' }, status),
					productId > 0 && visibility && visibility !== 'publish' && !selecting && h('div', { className: 'jab-search-error', role: 'status' },
						h('p', null, t(canPublish ? 'この商品は未公開です。商品を公開すると記事に表示されます。' :
							'この記事には表示できない商品です。公開済みの商品を選び直してください。')),
						canPublish && !editing && h(Button, { variant: 'secondary', disabled: busy || !product, onClick: () => save(product.displayName || product.name, 'library', product.name, true) }, t('商品を公開'))),
					selecting && h(SelectProduct, { pick }),
					editing && (creating || inlineProduct) && h(Button, { variant: 'tertiary', disabled: busy, onClick: () => {
						setCreating(false); setEditing(false); setSelecting(!hasCard); setStatus('');
					} }, t('登録をキャンセル')),
					editing && product && h(ProductForm, { value: product, change: setProduct, save, busy, overrides, insert: creating, inline: Boolean(inlineProduct) }),
					!editing && !selecting && html && previewNotice && h('p', { className: 'jab-editor-status', role: 'status' }, previewNotice),
					!editing && !selecting && hasCard && h(PreviewDate, { value: previewAt, change: setPreviewAt }),
					!editing && !selecting && hasCard && varied && h(AppearancePicker, { value: appearance, change: setAppearance, preview: true }),
					!editing && !selecting && hasCard && (html
						? h('div', { className: 'jab-editor-preview', ref: previewRef, onClick: previewClick, onAuxClick: previewClick,
							dangerouslySetInnerHTML: { __html: html } })
						: h('p', { className: 'jab-editor-status', role: 'status' }, t(html === null
							? '商品プレビューを準備しています。' : '商品を表示できません。商品を選び直すか、公開状態を確認してください。'))),
					!editing && !selecting && html && !(inlineProduct?.manual || product?.manual) && h(LinkCheck, { destinations,
						refresh: () => setUpdate((current) => current + 1) }))));
	}

	wp.blocks.registerBlockType(blockName, {
		apiVersion: 3, title: t('Affiliate Box'), category: 'widgets', icon: 'cart', supports: { html: false },
		attributes: {
			productId: { type: 'integer', default: 0 }, instanceId: { type: 'string', default: '' },
			inlineProduct: { type: 'object' }, settingsVersion: { type: 'integer', default: 1 }, overrides: { type: 'object', default: {} },
		},
		edit: Edit,
		save: () => null,
	});
	wp.plugins.registerPlugin('jab-article-cards', { render: ArticleCardReview });
})();

(() => {
	'use strict';
	const {createElement:h, useState, useEffect} = wp.element;
	const {request, previewClick} = window.jabFields;
	const cfg = window.jabCollections;
	if (!cfg) return;
	function ListEdit({attributes, setAttributes, isSelected}) {
		const o = attributes.options || {};
		const mode = o.mode || 'compare';
		const ids = o.ids || [];
		const specs = o.specs || [];
		const [query, setQuery] = useState('');
		const [items, setItems] = useState([]);
		const [chosen,setChosen] = useState({});
		const idKey=JSON.stringify(ids);
		useEffect(()=>{
			if (!isSelected || !['compare','picks','single','related'].includes(mode) || idKey==='[]') return;
			const ac = new AbortController();
			request('list_cards',{ids:JSON.parse(idKey)},ac.signal).then(r=>{
				if (!ac.signal.aborted) setChosen(Object.fromEntries(r.items.map(it=>[it.id,it.name])));
			}).catch(()=>{});
			return ()=>ac.abort();
		},[isSelected,idKey,mode]);
		const [markup, setMarkup] = useState(null);
		const [error, setError] = useState('');
		const set = patch => setAttributes({options:{...o,...patch}});
		const select = (label,key,options,def='') => h('label',null,label,
			h('select',{value:o[key] ?? def,onChange:e=>set(key==='mode'?{mode:e.target.value,ids:[],specs:[],names:{},best:0,title:'',category:'',test:'',sticky:false}:{[key]:e.target.value})},
			Object.entries(options).map(([value,text])=>h('option',{value,key:value},text))));
		const input = (label,value,change,placeholder='') => h('label',null,label,h('input',{type:'text',value:value??'',placeholder,onChange:e=>change(e.target.value)}));
		const btn=(label,callback,disabled=false)=>h('button',{type:'button',className:'button',onClick:callback,disabled},label);
		const picker=['compare','picks','related','single'].includes(mode);
		const limit=mode==='compare'?4:mode==='picks'?8:1;
		useEffect(()=>{
			if(!picker || !isSelected) return;
			const ac=new AbortController();
			const t=setTimeout(()=>request('list',{query,page:1},ac.signal).then(r=>setItems(r.items)).catch(e=>{if(!ac.signal.aborted)setError(e.message);}),250);
			return ()=>{ac.abort();clearTimeout(t);};
		},[picker,query,isSelected]);
		const payload=JSON.stringify(o);
		useEffect(()=>{
			const ac=new AbortController();
			setError('');
			setMarkup(null);
			const t=setTimeout(()=>request('collection',{options:JSON.parse(payload)},ac.signal).then(r=>{if(!ac.signal.aborted)setMarkup(r.html);}).catch(e=>{if(!ac.signal.aborted)setError(e.message);}),280);
			return ()=>{ac.abort();clearTimeout(t);};
		},[payload]);
		const swap=(i,step)=>{const next=ids.slice();[next[i],next[i+step]]=[next[i+step],next[i]];set({ids:next});};
		const rename=(id,value)=>set({names:{...o.names,[id]:value}});
		const changeSpec=(i,patch)=>set({specs:specs.map((r,n)=>n===i?{...r,...patch}:r)});
		const props=wp.blockEditor.useBlockProps({className:'jab-list-editor'});
		return h('div',props,
			(isSelected||(!markup&&markup!==null))&&h('div',{className:'jab-list-settings'},
				h('strong',null,'Affiliate Box　商品リスト'),
				h('div',{className:'jab-list-tools'},select('表示内容','mode',cfg.modes,'compare'),input('見出し（任意）',o.title,value=>set({title:value}),'例　用途別に選ぶ充電器')),
				picker&&h('div',null,
					h('p',null,mode==='related'?'基準の商品と同じカテゴリから、ほかの商品を自動で紹介します。':mode==='single'?'商品を選び、この記事で試す機能を指定してください。':'登録した商品を選ぶと、下のプレビューに反映されます。'),
					ids.map((id,i)=>h('div',{className:'jab-list-tools',key:id},
						h('b',null,chosen[id]||'#'+id),mode==='compare'&&input('比較表の見出し '+(i+1),o.names?.[id],v=>rename(id,v)),
						limit>1&&btn('↑',()=>swap(i,-1),i===0),limit>1&&btn('↓',()=>swap(i,1),i===ids.length-1),
						btn('解除',()=>set({ids:ids.filter(n=>n!==id),best:Number(o.best)===id?0:o.best})))),
					ids.length<limit&&h('div',null,input('登録商品を検索',query,setQuery,'商品名や型番で検索'),
						h('div',{className:'jab-list-candidates'},items.filter(item=>!ids.includes(item.id)).map(item=>h('button',{type:'button',key:item.id,onClick:()=>set({ids:[...ids,item.id],names:{...o.names,[item.id]:'compare'===mode?'商品 '+(ids.length+1):'#'+item.id}})},
							item.image&&h('img',{src:item.image,alt:''}),h('span',null,item.name),h('b',null,'＋')))))),
				mode==='compare'&&ids.length>0&&h('div',null,
					select('おすすめ','best',{'0':'指定しない',...Object.fromEntries(ids.map(id=>[id,o.names?.[id]||'#'+id]))},'0'),
					h('p',null,'見出しには短い呼び名を入力してください。比較する仕様は任意です。異なる値の行に色が付きます。'),
					specs.map((r,i)=>h('div',{className:'jab-list-tools',key:i},input('項目',r.label,v=>changeSpec(i,{label:v}),'例　最大出力'),
						ids.map(id=>h('div',{key:id},input(o.names?.[id]||'#'+id,r.values?.[id],v=>changeSpec(i,{values:{...r.values,[id]:v}})))),btn('行を削除',()=>set({specs:specs.filter((_,n)=>n!==i)})))),
					btn('＋ 比較項目を追加',()=>set({specs:[...specs,{label:'',values:{}}]}),specs.length>=12)),
				mode==='single'&&h('div',null,select('A/Bテスト','test',{'':'テストしない',...cfg.tests}),
					!o.test&&h('label',null,h('input',{type:'checkbox',checked:!!o.sticky,onChange:e=>set({sticky:e.target.checked})}),' スマホでカード通過後に購入先を画面下に表示'),
					o.test&&h('p',null,'プレビューはAの状態です。計測可能な読者にAとBをランダムに割り当てます。結果は「収益と改善 → 改善の効果」で確認できます。')),
				h('div',{className:'jab-list-tools'},
					!picker&&select('商品カテゴリ','category',{'':'すべて',...cfg.categories}),
					(!picker||mode==='related')&&select('表示件数','limit',Object.fromEntries(Array.from({length:8},(_,i)=>[i+1,(i+1)+'件'])),'3'),
					!['compare','single'].includes(mode)&&select('デザイン','look',{'':'商品に合わせる',standard:'標準',sale_focus:'セール特化型（セール中のみ）',flyer:'チラシ風'}),
					mode==='sale'&&select('販売先','store',{'':'すべて',amazon:'Amazon',rakuten:'楽天市場',yahoo:'Yahoo!ショッピング',aliexpress:'AliExpress'}),
					mode==='sale'&&select('割引率','min',{0:'すべて',10:'10%以上',20:'20%以上',30:'30%以上',50:'50%以上'},'0'))),
			error&&h('p',{role:'alert'},error),
			markup?h('div',{className:'jab-editor-preview',onClick:previewClick,dangerouslySetInnerHTML:{__html:markup}}):
				h('p',{role:'status'},markup===null?'プレビューを準備しています…':picker&&!ids.length?'商品を選択してください。':'対象商品がありません。公開時は表示されません。自動リストは「収益と改善 → 商品を点検」から更新できます。'));
	}
	wp.blocks.registerBlockType('jimmy-affiliate-box/collection',{apiVersion:3,title:'Affiliate Box 商品リスト',description:'商品比較表、ランキング、セール、関連商品、追従表示、A/Bテスト',icon:'list-view',category:'widgets',supports:{html:false},attributes:{options:{type:'object',default:{}}},edit:ListEdit,save:()=>null});
})();
