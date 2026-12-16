<?php
/** Aggregate contract and reach regression tests. Run on a disposable WP installation. */
if ( 'cli' !== PHP_SAPI || empty( $argv[1] ) ) {
	exit( 1 );
}
require rtrim( $argv[1], '/' ) . '/wp-load.php';

use Jimmy\AffiliateBox\{Analytics,CardAudit,Insights,InsightView,Plugin,Products,PvBridge,Reports};

function verify_033( $ok, $label ) {
	if ( ! $ok ) {
		throw new RuntimeException( 'FAIL ' . $label );
	}
	echo 'PASS ' . $label . "\n";
}

$admin = get_users( array( 'role' => 'administrator', 'number' => 1 ) )[0];
wp_set_current_user( $admin->ID );
Plugin::upgrade();
verify_033( '3' === get_option( 'jab_schema' ) && get_option( 'jab_campaign_schema' ), 'compatible event schema' );
$ids = array();
$filters = array( 'view' => 'product', 'days' => 1, 'from' => current_datetime()->modify( '-3 days' )->setTime( 0, 0 ), 'focus' => 0 );
$filters['to'] = $filters['from']->setTime( 23, 59, 59 );
try {
	$asin = 'B0QA33TEST';
	$pid = $ids[] = Products::write( 0, array( 'name' => '65W 充電器', 'asin' => $asin, 'buttons' => array( 'amazon' => array( 'url' => "https://www.amazon.co.jp/dp/$asin", 'mode' => 'normal' ) ) ) );
	$filters['focus'] = $pid;
	$a = $ids[] = wp_insert_post( array( 'post_title' => '比較記事', 'post_status' => 'publish', 'post_content' => "[jimmy_affiliate_box id=\"$pid\"]" ) );
	$b = $ids[] = wp_insert_post( array( 'post_title' => '実機レビュー', 'post_status' => 'publish', 'post_content' => '<!-- wp:group --><div><!-- wp:jimmy-affiliate-box/product {"productId":' . $pid . '} /--></div><!-- /wp:group -->' ) );
	$c = $ids[] = wp_insert_post( array( 'post_title' => '旅行に持って行くもの', 'post_status' => 'publish' ) );
	$ref = $ids[] = wp_insert_post( array( 'post_type' => 'wp_block', 'post_title' => '同期', 'post_status' => 'publish', 'post_content' => get_post( $a )->post_content ) );
	verify_033( array( $pid ) === CardAudit::find( get_post( $b )->post_content ) && array( $pid ) === CardAudit::find( '<!-- wp:block {"ref":' . $ref . '} /-->' ), 'nested blocks, synced content and shortcode' );
	verify_033( ! PvBridge::shop( 'https://www.amazon.co.jp.example.org/dp/' . $asin ), 'unrelated domain excluded' );
	$provider = static function ( $unused, $request ) use ( $a, $b, $c, $asin ) {
		$pages = array( array( 'post_id' => $a, 'pv' => $request['details'] ? 200 : 100 ), array( 'post_id' => $b, 'pv' => 200 ), array( 'post_id' => $c, 'pv' => 100 ) );
		return array(
			'version' => 1, 'pages' => $pages,
			'links' => array( array( 'post_id' => $c, 'target_url' => "https://www.amazon.co.jp/dp/$asin?tag=never-export", 'clicks' => 36 ) ),
			'paths' => array( array( 'from_post_id' => $c, 'to_post_id' => $b, 'count' => 8 ) ),
		);
	};
	add_filter( PvBridge::FILTER, $provider, 10, 2 );
	$add = static function ( $article, $view, $slot, $event, $promo = '', $prior = false ) use ( $filters, $pid, $wpdb ) {
		$at = $filters['from']->modify( $prior ? '-1 day' : '+1 hour' );
		$ok = $wpdb->insert( Analytics::table(), array(
			'event_id' => wp_generate_uuid4(), 'article_id' => $article, 'product_id' => $pid, 'placement' => $slot,
			'page_view' => $view, 'event_type' => $event, 'occurred_utc' => gmdate( 'Y-m-d H:i:s', $at->getTimestamp() ),
			'campaign' => $promo, 'variant' => 'jab-ab-flyer', 'store_key' => 'copy' === $event ? 'coupon' : 'amazon',
			'source' => 'direct', 'device' => 'mobile', 'session_hash' => 'anonymous-test',
		) );
		if ( ! $ok ) {
			throw new RuntimeException( $wpdb->last_error );
		}
	};
	$add( $a, wp_generate_uuid4(), 'first', 'impression', '', true );
	foreach ( array( $a => 30, $b => 100 ) as $article => $views ) {
		for ( $i = 0; $i < $views; ++$i ) {
			$view = wp_generate_uuid4();
			$add( $article, $view, 'first', 'impression', array( 'both', 'standard', 'sale', 'coupon' )[ $i % 4 ] );
			if ( 0 === $i ) {
				$add( $article, $view, 'another', 'impression' );
				foreach ( array( 'copy', 'click', 'click', 'after_copy' ) as $event ) {
					$add( $article, $view, 'first', $event );
				}
			}
		}
	}
	$report = Insights::build( $filters );
	$totals = $report['products'][ $pid ];
	verify_033( 132 === $totals['views'] && 130 === $totals['reached'] && 400 === $totals['pv'], 'two slots counted once for reach, twice for impressions' );
	verify_033( 4 === $totals['clicks'] && 2 === $totals['matched'], 'repeat clicks do not inflate CTR' );
	verify_033( array( 2, 1 ) === array_column( $report['ideas'], 'rank' ), 'position vs purchase information advice' );
	verify_033( 2 === $report['promos']['unknown'] && 4 === count( $report['promos']['summary'] ) && 2 === $report['promos']['summary']['both']['after_copy'] && 2 === (int) $report['promos']['arms']['both']['jab-ab-flyer']['copies'], 'unknown excluded, four groups, coupon and A/B breakdown' );
	verify_033( array( $c, $b, 8, 2 ) === $report['paths'][0], 'transitions and destination clicks separate' );
	verify_033( 1 === count( $report['trends'] ) && 100 === $report['trends'][0][1]['pv'], 'previous period total' );
	ob_start();
	InsightView::output( $filters, true );
	$md = ob_get_clean();
	verify_033( str_contains( $md, '36回' ) && str_contains( $md, '1,000 PV' ) && ! str_contains( $md, 'never-export' ) && ! str_contains( $md, 'anonymous-test' ), 'exact ASIN opportunity and identifier-free Markdown' );
	$_GET = array( 'insights' => '1', 'period' => '7', 'focus' => $pid, 'page' => 'jab-analytics' );
	ob_start();
	Reports::page();
	$html = ob_get_clean();
	verify_033( str_contains( $html, 'jab-advice' ) && str_contains( $html, '記事を編集' ) && str_contains( $html, '商品を編集' ), 'dashboard and edit actions' );
	wp_set_current_user( 0 );
	verify_033( ! Insights::build( $filters ) && ! PvBridge::read( $filters['from'], $filters['to'], true )['pv'], 'admin only' );
	wp_set_current_user( $admin->ID );
	remove_filter( PvBridge::FILTER, $provider, 10 );
	$failure = static function () { throw new RuntimeException( 'fixture' ); };
	add_filter( PvBridge::FILTER, $failure );
	$partial = Insights::build( $filters );
	verify_033( 'error' === $partial['traffic']['status'] && null === $partial['products'][ $pid ]['pv'] && 4 === $partial['products'][ $pid ]['clicks'], 'provider unavailable preserves local counts' );
	remove_filter( PvBridge::FILTER, $failure );
	verify_033( '—' === Insights::percent( 1, 0 ) && '—' === Insights::percent( 101, 100 ), 'unreliable denominator suppressed' );
} finally {
	wp_set_current_user( $admin->ID );
	if ( ! empty( $pid ) && is_int( $pid ) ) {
		$wpdb->delete( Analytics::table(), array( 'product_id' => $pid ) );
	}
	foreach ( $ids as $id ) {
		if ( is_int( $id ) && $id ) {
			wp_delete_post( $id, true );
		}
	}
}
