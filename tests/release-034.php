<?php
/** Use only with isolated WordPress fixtures. */
if ( 'cli' !== PHP_SAPI || empty( $argv[1] ) ) {
	exit( 1 );
}
require rtrim( $argv[1], '/' ) . '/wp-load.php';
use Jimmy\AffiliateBox\{Analytics,Collection,Earnings,Growth,Health,Impact,Plugin,Products,PvBridge};

function check034( $ok, $label ) {
	if ( ! $ok ) {
		throw new RuntimeException( 'FAIL ' . $label );
	}
	echo 'PASS ' . $label . "\n";
}
function reject034( $call, $label ) {
	try {
		$call();
	} catch ( InvalidArgumentException | RuntimeException $e ) {
		check034( true, $label );
		return;
	}
	check034( false, $label );
}
wp_set_current_user( get_users( array( 'role' => 'administrator', 'number' => 1 ) )[0]->ID );
Plugin::upgrade();
$backup = array();
foreach ( array( 'jab_earnings_undo', 'jab_growth_projects', 'jab_growth_notes','jab_growth_work','jab_growth_ranks','jab_growth_scan' ) as $key ) {
	$backup[ $key ] = get_option( $key );
}
$today = wp_date( 'Y-m-d' );
$tomorrow = wp_date( 'Y-m-d', time() + DAY_IN_SECONDS );
$ids = $keys = array();
$ref = wp_generate_uuid4();
$article = wp_insert_post( array( 'post_title' => 'QA034 Review', 'post_status' => 'publish' ) );
$normalize = static fn ( $rows ) => Earnings::normalize( 'moshimo', 'test', $rows );
try {
	check034( get_option( 'jab_earnings_schema' ), 'ledger created on upgrade' );
	$ids[] = $card = Products::write( 0, array( 'name' => 'QA034 Store', 'coupon' => array( 'title' => '特典', 'code' => 'CODE034', 'expires' => $tomorrow ), 'sale' => array( 'title' => '値下げ', 'expires' => $tomorrow ), 'buttons' => array( 'amazon' => array( 'url' => 'https://www.amazon.co.jp/dp/B0QA34TEST', 'mode' => 'normal' ) ) ) );
	$ids[] = Products::write( 0, array( 'name' => 'QA034 Second' ) );
	$row = array( 'ref' => $ref, 'amount' => '¥1,234', 'state' => 'pending', 'merchant' => 'amazon', 'article' => $article, 'product' => $card, 'occurred' => $today );
	reject034( fn () => $normalize( array( $row, $row ) ), 'duplicate source id blocked' );
	foreach ( array( 'amount' => '120.55','state'=>'unknown','occurred'=>'2024/02/31','article'=>$card,'approved'=>$today ) as $field => $v ) {
		reject034( fn () => $normalize( array( array( $field => $v ) + $row ) ), 'bad ' . $field . ' rejected' );
	}
	$batch = Earnings::preview( $normalize( array( $row ) ) );
	$keys = array_keys( $batch['rows'] );
	check034( ! str_contains( serialize( $batch ), $ref ) && 1 === $batch['added'], 'raw ID omitted from batch' );
	$prior = Earnings::byApproval( $today, $today );
	Earnings::commit( $batch );
	reject034( fn () => Earnings::commit( $batch ), 'stale batch rejected' );
	$same = Earnings::preview( $normalize( array( $row ) ) );
	check034( 1 === $same['same'], 'repeat import idempotent' );
	$update = Earnings::preview( $normalize( array( array( 'article' => '', 'approved' => $today, 'state' => 'approved' ) + $row ) ) );
	check034( 1 === $update['changed'] && $article === current( $update['rows'] )['article_id'], 'approval preserves mapping' );
	Earnings::commit( $update );
	check034( $prior + 1234 === Earnings::byApproval( $today, $today ), 'approval day amount' );
	reject034( fn () => Earnings::preview( $normalize( array( $row ) ) ), 'late pending does not replace confirmed' );
	$view = wp_generate_uuid4();
	foreach ( array( 'impression', 'click', 'click', 'copy' ) as $type ) {
		$wpdb->insert( Analytics::table(), array(
			'event_id' => wp_generate_uuid4(), 'page_view' => $view, 'session_hash' => str_repeat( 'b', 32 ), 'article_id' => $article, 'product_id' => $card, 'placement' => 'jab-list-single-' . $card,
			'variant' => 'jab-x-label-b', 'event_type' => $type, 'store_key' => 'copy' === $type ? 'coupon' : 'amazon', 'device' => 'desktop', 'source' => 'internal', 'occurred_utc' => gmdate( 'Y-m-d H:i:s' ), 'review_target' => 0,
		) );
	}
	check034( 2 === ( Impact::clicks( ...Growth::period() )[ $article ] ?? 0 ), 'clicks by article' );
	Health::scan( true );
	for ( $i = 0; get_option( 'jab_growth_work' ) && $i < 50; ++$i ) {
		Health::scan();
	}
	check034( isset( get_option( 'jab_growth_scan' )['issues'][ $ids[1] ] ), 'health scan detects missing links' );
	Health::action( 'done', array( 'id' => $ids[1] ) );
	check034( isset( get_option( 'jab_growth_scan' )['done'][ $ids[1] ] ), 'acknowledgement recorded' );
	Health::action( 'done', array( 'id' => $ids[1], 'restore' => 1 ) );
	check034( ! isset( get_option( 'jab_growth_scan' )['done'][ $ids[1] ] ), 'acknowledgement reversible' );
	$options = array( 'ids' => $ids, 'specs' => array( array( 'label' => 'Weight', 'values' => array( $card => '120g' ) ) ), 'best' => $card );
	$html = do_blocks( '<!-- wp:jimmy-affiliate-box/collection ' . wp_json_encode( array( 'options' => $options ) ) . ' /-->' );
	check034( str_contains( $html, '120g' ) && str_contains( $html, 'jab-difference' ) && str_contains( $html, 'おすすめ' ), 'dynamic comparison' );
	$term = wp_insert_term( $ref, Products::CATEGORY )['term_id'];
	wp_set_object_terms( $card, (int) $term, Products::CATEGORY );
	$options['category'] = (int) $term;
	wp_set_object_terms( $ids[1], (int) $term, Products::CATEGORY );
	$related = Collection::render( array( 'mode' => 'related' ) + $options, $article );
	check034( str_contains( $related, 'QA034 Second' ) && ! str_contains( $related, 'QA034 Store' ), 'category excludes anchor product' );
	check034( '' === Collection::render( array( 'mode' => 'sale', 'min' => '30' ) + $options, $article ), 'unknown discount cannot reach a minimum' );
	$past = Products::get( $card );
	$past['sale']['expires'] = wp_date( 'Y-m-d', time() - DAY_IN_SECONDS );
	check034( ! Collection::offer( $past, '', 0 ), 'expired manual sale excluded' );
	$unsafe = Collection::render( array( 'title'=>'<script>test()</script>', 'mode'=>'compare','names'=>array( $card=>'<img onerror=alert()>' ) ) + $options, $article );
	check034( ! str_contains( $unsafe, '<script>test()' ) && ! str_contains( $unsafe, 'onerror=' ), 'escape edited list headings' );
	foreach ( array( 'picks','coupon','week','copies','month','rising','sale' ) as $mode ) {
		check034( str_contains( Collection::render( array( 'mode' => $mode ) + $options, $article ), 'QA034 Store' ), 'list ' . $mode );
	}
	foreach ( Collection::TESTS as $test => $label ) {
		$o = array( 'mode' => 'single','test' => $test ) + $options;
		check034( str_contains( Collection::render( $o, $article ), 'data-jab-experiment="' . $test . '"' ) && ! str_contains( Collection::render( $o, $article, true ), 'data-jab-experiment' ), 'live experiment ' . $test );
	}
	check034( '' === Collection::render( array( 'mode' => 'picks', 'ids' => array( $article ) ), $article ), 'invalid item omitted' );
	Impact::saveNote( array( 'date' => wp_date( 'Y-m-d', time() - 3 * DAY_IN_SECONDS ), 'article' => $article, 'note' => 'QA034 revised' ) );
	Impact::saveProject( array( 'brand' => 'Private034', 'article' => $article, 'state' => 'draft', 'kind' => 'loan', 'fee' => '95644' ) );
	add_filter( PvBridge::FILTER, static fn () => array( 'version'=>1, 'pages'=>array( array( 'post_id'=>$article, 'pv'=>123 ) ) ) );
	foreach ( array( 'income'=>'EPC', 'import'=>'成果ID', 'changes'=>'QA034 revised', 'health'=>'購入先', 'pr'=>'Private034' ) as $tab => $text ) {
		$_GET = array( 'page' => 'jab-growth', 'tab' => $tab, 'article' => (string) $article );
		ob_start();
		Growth::page();
		$html = ob_get_clean();
		check034( str_contains( $html, $text ) && ! $wpdb->last_error, 'report ' . $tab );
		if ( 'changes' === $tab ) {
			check034( str_contains( $html, 'ボタンの文言' ) && str_contains( $html, '100.00%' ), 'repeated clicks count once for CTR' );
		}
	}
	$report = explode( 'jab-pr-report', $html )[1] ?? '';
	check034( str_contains( $report, '123' ) && ! str_contains( $report, 'Private034' ) && ! str_contains( $report, '95,644' ), 'aggregate only report' );
	Earnings::commit( get_option( 'jab_earnings_undo' ), true );
	check034( $prior === Earnings::byApproval( $today, $today ) && 1 === Earnings::preview( $normalize( array( $row ) ) )['same'], 'undo restores previous row' );
	foreach ( array( 'denied' => 'declined', 'cancelled' => 'cancelled' ) as $state => $column ) {
		Earnings::commit( Earnings::preview( $normalize( array( array( 'state' => $state ) + $row ) ) ) );
		$products = array_column( Earnings::summary( $today, $today, 'product_id' ), null, 'item' );
		check034( 1 === (int) $products[ $card ][ $column ] && ! (int) $products[ $card ]['confirmed'], $state . ' separate from confirmed' );
	}
	$extra = $normalize( array( array( 'ref' => 'new-' . $ref ) + $row ) );
	$keys[] = array_key_first( $extra );
	Earnings::commit( Earnings::preview( $extra ) );
	Earnings::commit( get_option( 'jab_earnings_undo' ), true );
	check034( 1 === Earnings::preview( $extra )['added'], 'undo removes only newly imported row' );
	reject034( fn () => Earnings::commit( array() ), 'expired upload rejected' );
	wp_set_current_user( 0 );
	ob_start();
	Growth::page();
	check034( '' === ob_get_clean(), 'no public access to ledger' );
} finally {
	if ( ! empty( $term ) ) {
		wp_delete_term( $term, Products::CATEGORY );
	}
	foreach ( $keys as $key ) {
		$wpdb->delete( Earnings::table(), array( 'entry_hash' => $key ) );
	}
	$wpdb->delete( Analytics::table(), array( 'article_id' => $article ) );
	foreach ( array_merge( $ids, array( $article ) ) as $id ) {
		wp_delete_post( $id, true );
	}
	foreach ( $backup as $key => $val ) {
		false === $val ? delete_option( $key ) : update_option( $key, $val, false );
	}
}
