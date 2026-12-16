<?php
/** Render the product report with existing, deleted and article-only cards. */
if ( 'cli' !== PHP_SAPI || empty( $argv[1] ) ) {
	exit( 1 );
}
require rtrim( $argv[1], '/' ) . '/wp-load.php';

use Jimmy\AffiliateBox\Analytics;
use Jimmy\AffiliateBox\Admin;
use Jimmy\AffiliateBox\Model;
use Jimmy\AffiliateBox\Products;
use Jimmy\AffiliateBox\Reports;

function verify_product_report( bool $passed, string $message ): void {
	if ( ! $passed ) {
		throw new RuntimeException( $message );
	}
	echo "PASS $message\n";
}

$admin = get_users( array( 'role' => 'administrator', 'number' => 1 ) );
wp_set_current_user( $admin[0]->ID );
$products = array();
$events   = array();
$date     = '2021-08-24';
$when     = gmdate( 'Y-m-d H:i:s', Model::timestamp( $date ) + HOUR_IN_SECONDS );
$query    = $_GET;

try {
	$fixtures = array(
		array( 'name' => 'テスト用の管理名', 'displayName' => 'カードの商品名 & 詳細' ),
		array( 'name' => 'クリックされた登録商品' ),
		array( 'name' => '表示だけの商品' ),
		array( 'name' => '削除済みの商品' ),
	);
	foreach ( $fixtures as $fixture ) {
		$id = Products::write( 0, $fixture );
		verify_product_report( is_int( $id ), 'saved product fixture' );
		$products[] = $id;
	}
	list( $displayed, $saved, $zero, $deleted ) = $products;
	wp_delete_post( $deleted, true );

	foreach ( array( array( $displayed, 'click' ), array( $displayed, 'impression' ), array( $saved, 'click' ), array( $zero, 'impression' ), array( $deleted, 'click' ), array( 0, 'click' ) ) as list( $id, $type ) ) {
		$event_id = wp_generate_uuid4();
		$events[] = $event_id;
		$inserted = $wpdb->insert( Analytics::table(), array(
			'event_id' => $event_id, 'occurred_utc' => $when, 'article_id' => 10,
			'product_id' => $id, 'placement' => 'analytics-fixture-' . $id, 'variant' => 'fixture',
			'page_view' => $event_id, 'session_hash' => substr( md5( $event_id ), 0, 32 ),
			'event_type' => $type, 'store_key' => 'amazon', 'device' => 'desktop', 'source' => 'direct',
		) );
		if ( ! $inserted ) {
			throw new RuntimeException( 'Failed to insert the report fixture.' );
		}
	}

	$_GET = array( 'period' => 'custom', 'first' => $date, 'last' => $date, 'daily' => '1' );
	ob_start();
	Analytics::page();
	$html = ob_get_clean();
	$document = new DOMDocument();
	$document->loadHTML( '<meta charset="UTF-8">' . $html, LIBXML_NOERROR | LIBXML_NOWARNING );
	$xpath = new DOMXPath( $document );
	$table = '//section[contains(concat(" ",normalize-space(@class)," ")," jab-report-breakdown ")]//table';
	verify_product_report( '商品名' === $xpath->evaluate( "normalize-space($table/thead/tr/th[1])" ), 'product table uses the product name heading' );
	$links = $xpath->query( "$table/tbody/tr/th/a[contains(@href,'post.php')]" );
	verify_product_report( 2 === $links->length, 'only the two existing clicked products have edit links' );
	verify_product_report( 'カードの商品名 & 詳細' === trim( $links->item( 0 )->textContent ) && get_edit_post_link( $displayed, 'raw' ) === $links->item( 0 )->getAttribute( 'href' ), 'card display name links to its editor' );
	verify_product_report( 'クリックされた登録商品' === trim( $links->item( 1 )->textContent ) && get_edit_post_link( $saved, 'raw' ) === $links->item( 1 )->getAttribute( 'href' ), 'registered product name is the fallback' );
	verify_product_report( 3 === $xpath->query( "$table/tbody/tr" )->length && str_contains( $xpath->evaluate( "string($table)" ), (string) $deleted ), 'zero clicks and article-only cards are omitted while deleted card history is retained' );
	verify_product_report( 4.0 === $xpath->evaluate( 'number(//details[summary[normalize-space(.)="日別の推移"]]//tbody/tr[1]/td[2])' ), 'all four clicks remain in the daily aggregate' );

	$today = current_datetime();
	$now = gmdate( 'Y-m-d H:i:s', $today->getTimestamp() );
	$previous = gmdate( 'Y-m-d H:i:s', $today->setTime( 0, 0 )->getTimestamp() - 1 );
	$ab_date = '2021-08-25';
	$ab_time = Model::timestamp( $ab_date );
	$fixtures = array_merge(
		array( array( $displayed, 'outside-ab', 20, array( 'click' ), $previous ) ),
		array_map(
			static fn ( array $event ): array => array_merge( $event, array( $now ) ),
			array( array( $displayed, 'outside-ab', 10, array( 'impression', 'click', 'click', 'click', 'click' ) ), array( $saved, 'outside-ab', 10, array( 'click' ) ) )
		),
		array(
			array( $displayed, 'jab-ab-standard', 10, array( 'impression', 'click', 'click' ), gmdate( 'Y-m-d H:i:s', $ab_time + 3600 ) ),
			array( $displayed, 'jab-ab-flyer', 10, array( 'impression' ), gmdate( 'Y-m-d H:i:s', $ab_time + 3600 ) ),
			array( $displayed, 'jab-ab-flyer', 20, array( 'impression', 'click' ), gmdate( 'Y-m-d H:i:s', $ab_time + 3600 ) ),
			array( $saved, 'jab-ab-standard', 10, array( 'impression' ), gmdate( 'Y-m-d H:i:s', $ab_time + 3600 ) ),
			array( $saved, 'jab-ab-flyer', 20, array( 'impression', 'click' ), gmdate( 'Y-m-d H:i:s', $ab_time + 3600 ) ),
			array( $displayed, 'outside-ab', 20, array( 'impression', 'click' ), gmdate( 'Y-m-d H:i:s', $ab_time + 3600 ) ),
			array( $displayed, 'jab-ab-standard', 20, array( 'impression', 'click' ), gmdate( 'Y-m-d H:i:s', $ab_time - 1 ) ),
		)
	);
	foreach ( $fixtures as list( $id, $variant, $article, $types, $at ) ) {
		$view = wp_generate_uuid4();
		foreach ( $types as $type ) {
			$event_id = wp_generate_uuid4();
			$events[] = $event_id;
			$inserted = $wpdb->insert( Analytics::table(), array(
				'event_id' => $event_id, 'occurred_utc' => $at, 'article_id' => $article,
				'product_id' => $id, 'placement' => 'analytics-fixture-' . $id, 'variant' => $variant,
				'page_view' => $view, 'session_hash' => substr( md5( $view ), 0, 32 ),
				'event_type' => $type, 'store_key' => 'amazon', 'device' => 'desktop', 'source' => 'direct',
			) );
			if ( ! $inserted ) {
				throw new RuntimeException( 'Failed to insert the A/B fixture.' );
			}
		}
	}

	$totals = Reports::todayClicks( array( $displayed, $displayed, $saved, $zero ) );
	verify_product_report( array( $displayed => 4, $saved => 1 ) == $totals, 'today counts all and only sales-link clicks since WordPress midnight' );
	$old_posts = $wp_query->posts;
	try {
		$wp_query->posts = array_map( 'get_post', array( $displayed, $saved, $zero ) );
		$queries = $wpdb->num_queries;
		ob_start();
		Admin::productColumn( 'jab_clicks', $displayed );
		Admin::productColumn( 'jab_clicks', $zero );
		$click_markup = ob_get_clean();
		verify_product_report( 1 === $wpdb->num_queries - $queries, 'a single aggregate loads counts for the visible product rows' );
		verify_product_report( str_contains( $click_markup, 'ab_product=' . $displayed ) && str_contains( $click_markup, '>4</a>' ) && str_contains( $click_markup, '>0</a>' ), 'product list clicks link to the selected product including 0' );
	} finally {
		$wp_query->posts = $old_posts;
	}

	$report = static function ( array $args ) use ( $ab_date ): DOMXPath {
		$_GET = $args + array( 'period' => 'custom', 'first' => $ab_date, 'last' => $ab_date );
		ob_start();
		Analytics::page();
		$html = ob_get_clean();
		$document = new DOMDocument();
		$document->loadHTML( '<meta charset="UTF-8">' . $html, LIBXML_NOERROR | LIBXML_NOWARNING );
		return new DOMXPath( $document );
	};
	$ab = '//*[@id="jab-design-comparison"]';
	$rows = "$ab//tbody/tr";
	$first = static fn ( string $label ): string => "{$rows}[normalize-space(th)='$label']";
	$selected = $report( array( 'ab_product' => (string) $displayed ) );
	verify_product_report( 1 === $selected->query( "{$ab}[@open]" )->length && 3 === $selected->query( "$ab//select/option" )->length, 'the comparison opens with all products and each product with A/B data in the selected period' );
	verify_product_report( 'カードの商品名 & 詳細' === $selected->evaluate( "normalize-space($ab//option[@selected])" ), 'selected product retains its label and selection' );
	$standard = $first( '標準' );
	$flyer = $first( 'チラシ風' );
	verify_product_report( '1 2 100.00%' === $selected->evaluate( "concat($standard/td[1], ' ', $standard/td[2], ' ', $standard/td[3])" ), 'product A/B repeats count as clicks while CTR counts clicked impressions' );
	verify_product_report( '2 1 50.00%' === $selected->evaluate( "concat($flyer/td[1], ' ', $flyer/td[2], ' ', $flyer/td[3])" ), 'flyer totals use the selected product across articles' );
	$all = $report( array( 'ab_product' => '0', 'focus' => (string) $displayed ) );
	verify_product_report( '3 2' === $all->evaluate( "concat($flyer/td[1], ' ', $flyer/td[2])" ), 'all products resets the comparison independently of the product detail' );
	$article = $report( array( 'view' => 'article', 'focus' => '10', 'ab_product' => (string) $displayed ) );
	verify_product_report( '1 0' === $article->evaluate( "concat($flyer/td[1], ' ', $flyer/td[2])" ), 'article drilldown compares the selected product on that article' );
	$empty = $report( array( 'ab_product' => (string) $zero ) );
	verify_product_report( '0 0 —' === $empty->evaluate( "concat($flyer/td[1], ' ', $flyer/td[2], ' ', $flyer/td[3])" ), 'a product with no A/B measurements still shows the two designs and empty CTR' );
	wp_set_current_user( 0 );
	verify_product_report( ! Reports::todayClicks( array( $displayed ) ) && ! isset( Admin::productColumns( array() )['jab_clicks'] ), 'analytics permission also gates the click column' );
	wp_set_current_user( $admin[0]->ID );
} finally {
	$_GET = $query;
	foreach ( $events as $id ) {
		$wpdb->delete( Analytics::table(), array( 'event_id' => $id ) );
	}
	foreach ( $products as $id ) {
		wp_delete_post( $id, true );
	}
}
