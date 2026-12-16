<?php
/** Verify the refresh queue, sale controls and selective imports on an isolated WordPress. */
if ( 'cli' !== PHP_SAPI || empty( $argv[1] ) ) {
	exit( 1 );
}
require rtrim( $argv[1], '/' ) . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';

use Jimmy\AffiliateBox\Affiliate;
use Jimmy\AffiliateBox\Catalog;
use Jimmy\AffiliateBox\Migration;
use Jimmy\AffiliateBox\Model;
use Jimmy\AffiliateBox\OfferRefresh;
use Jimmy\AffiliateBox\Products;
use Jimmy\AffiliateBox\Renderer;
use Jimmy\AffiliateBox\Search;
use Jimmy\AffiliateBox\StoreLab;

$admin = get_users( array( 'role' => 'administrator', 'number' => 1 ) );
wp_set_current_user( $admin[0]->ID );

function verify_019( bool $ok, string $label ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $label );
	}
	echo "PASS $label\n";
}

$watched = 'jab_catalog_watch_amazon';
$saved = array();
foreach ( array( $watched, Search::OPTION, Model::SETTINGS, Migration::JOB, 'jab_last_dry', 'jab_last_apply', 'storelab_options', OfferRefresh::JOB ) as $name ) {
	$saved[ $name ] = get_option( $name );
}
$requests = array();
$retry = false;
$linked = array();
$qa_products = array();
$was_storelab = is_plugin_active( 'storelab/storelab.php' );
$mock = static function ( $response, array $args, string $url ) use ( &$requests, &$retry ) {
	if ( str_contains( $url, '/auth/o2/token' ) ) {
		$body = array( 'access_token' => 'release-test-fixture-access-token019', 'expires_in' => 3600 );
	} elseif ( str_contains( $url, 'creatorsapi.amazon/' ) ) {
		$payload = json_decode( $args['body'], true );
		$ids = $payload['itemIds'] ?? array( 'B030000001' );
		$requests[] = $ids;
		if ( $retry ) {
			return array( 'response' => array( 'code' => 429 ), 'body' => '{}' );
		}
		$rows = array();
		foreach ( $ids as $item ) {
			$rows[] = array(
				'asin' => $item,
				'detailPageURL' => 'https://www.amazon.co.jp/dp/' . $item,
				'itemInfo' => array( 'title' => array( 'displayValue' => 'テスト用の商品名' ) ),
				'images' => array( 'primary' => array( 'large' => array( 'url' => 'https://m.media-amazon.com/images/I/fixture-030.jpg' ) ) ),
			);
		}
		$key = isset( $payload['itemIds'] ) ? 'itemsResult' : 'searchResult';
		$body = array( $key => array( 'items' => $rows ) );
	} else {
		return $response;
	}
	return array( 'response' => array( 'code' => 200 ), 'body' => wp_json_encode( $body ) );
};
add_filter( 'pre_http_request', $mock, 1, 3 );
try {
	delete_option( $watched );
	Search::save( 'amazon', array( 'id' => 'check-019', 'secret' => 'check-019', 'partner' => 'fixture', 'enabled' => true, 'catalog' => true ) );
	$settings = Model::defaults();
	$settings['affiliates']['amazon'] = array( 'aid' => '10101', 'approved' => true );
	$settings['storeSales']['amazon'] = array( 'title' => '検証用ストアのセール', 'starts' => wp_date( 'Y-m-d', time() - DAY_IN_SECONDS ), 'expires' => wp_date( 'Y-m-d', time() + DAY_IN_SECONDS ) );
	update_option( Model::SETTINGS, $settings );

	$account = Search::catalogKey( 'amazon', true );
	for ( $i = 1; $i <= 41; ++$i ) {
		$fixture = sprintf( 'B03%07d', $i );
		delete_transient( 'jab_catalog_' . md5( $account . '|' . $fixture ) );
		Catalog::queue( 'amazon', $fixture );
	}
	Catalog::queue( 'amazon', 'B030000001' );
	verify_019( 41 === count( get_option( $watched ) ), 'identical catalog items are scheduled once' );
	for ( $i = 0; $i < 5; ++$i ) {
		delete_transient( 'jab_api_pause_amazon' );
		Catalog::work( 'amazon' );
	}
	verify_019( array( 10, 10, 10, 10, 1 ) === array_map( 'count', $requests ), '41 items refresh in five API batches' );
	$next = get_option( $watched )['B030000001'];
	$snapshot = Catalog::snapshot( 'amazon', 'B030000001' );
	verify_019( ! empty( $snapshot['image'] ) && abs( $snapshot['until'] - $next['due'] - 300 ) < 6, 'refresh planned five minutes before the usable data expires' );

	Catalog::queue( 'amazon', 'B030000001', '', 0, true, true );
	$retry = true;
	delete_transient( 'jab_api_pause_amazon' );
	Catalog::work( 'amazon' );
	$failed = get_option( $watched )['B030000001'];
	Catalog::queue( 'amazon', 'B030000001' );
	verify_019( $failed['tries'] === 1 && $failed['due'] > time() + 45 && $failed['due'] === get_option( $watched )['B030000001']['due']
		&& ! empty( Catalog::snapshot( 'amazon', 'B030000001' )['image'] ), '429 keeps still-valid imagery and repeated views preserve the retry delay' );

	verify_019( is_wp_error( Search::query( 'rakuten', str_repeat( '商品', 30 ) ) ) &&
		str_contains( Search::query( 'rakuten', str_repeat( '商品', 30 ) )->get_error_message(), '楽天市場' ), 'long Japanese query has a provider-specific and readable limit' );
	$retry = false;
	delete_transient( 'jab_api_pause_amazon' );
	verify_019( ! is_wp_error( Search::query( 'amazon', str_repeat( '充電器', 16 ) ) ), 'Amazon can process a query beyond the previous shared limit' );

	$product = array( 'name' => '机の充電器', 'displayName' => '記事の充電器', 'catalogTitle' => true, 'catalogProvider' => 'amazon',
		'asin' => 'B030000001', 'buttons' => array( 'amazon' => array( 'url' => 'https://www.amazon.co.jp/dp/B030000001' ) ) );
	$html = Renderer::draft( 0, $product );
	$hidden = Renderer::draft( 0, $product + array( 'storeSaleVisibility' => array( 'amazon' => false ) ) );
	verify_019( str_contains( $html, '検証用ストアのセール' ) && ! str_contains( $hidden, '検証用ストアのセール' ) &&
		str_contains( $hidden, 'jab-button' ) && str_contains( $hidden, '記事の充電器' ), 'per-store sale toggle keeps the button and the durable public name' );

	global $wpdb;
	$last_existing_id = (int) $wpdb->get_var( "SELECT MAX(ID) FROM $wpdb->posts" );
	wp_defer_term_counting( true );
	for ( $i = 1; $i <= 350; ++$i ) {
		$qa_products[] = wp_insert_post( array( 'post_type' => Products::TYPE, 'post_status' => 'trash',
			'post_title' => '期限確認テスト用のゴミ箱の商品 ' . $i,
			'meta_input' => array( Products::META => array( 'asin' => 'B030000041' ) ),
		) );
	}
	$published = wp_insert_post( array( 'post_type' => Products::TYPE, 'post_status' => 'publish',
		'post_title' => '期限確認テスト用の公開商品', 'meta_input' => array( Products::META => array( 'asin' => 'B030000001' ) ),
	) );
	$qa_products[] = $published;
	wp_defer_term_counting( false );
	delete_transient( 'jab_api_pause_amazon' );
	delete_option( $watched );
	$request_count = count( $requests );
	update_option( OfferRefresh::JOB, array(
		'started' => time(), 'cursor' => $last_existing_id, 'product' => 0, 'provider' => 0,
		'retries' => 0, 'checked' => 0, 'sales' => 0, 'offers' => 0, 'failed' => 0, 'skipped' => 0,
	) );
	OfferRefresh::work();
	verify_019( $request_count === count( $requests ) && $published === get_option( OfferRefresh::JOB )['cursor'] &&
		array( 'B030000001' ) === array_keys( get_option( $watched ) ), 'daily discovery queues the published product and skips 350 trashed ones without a separate API request' );

	if ( ! $was_storelab ) {
		activate_plugin( 'storelab/storelab.php' );
	}
	if ( ! post_type_exists( StoreLab::TYPE ) ) {
		register_post_type( StoreLab::TYPE );
	}
	verify_019( StoreLab::available(), 'StoreLab source is present' );
	delete_option( Migration::JOB );
	update_option( 'storelab_options', array( 'enable_store_amazon' => '1' ) );
	\StoreLab::clear_option_cache();
	for ( $i = 0; $i < 2; ++$i ) {
		$linked[ $i ] = wp_insert_post( array( 'post_type' => StoreLab::TYPE, 'post_status' => 'publish', 'post_title' => '選択移行の検証商品 ' . $i ) );
		update_post_meta( $linked[ $i ], '_storelab_amazon_url', 'https://www.amazon.co.jp/dp/B030000001' );
		update_post_meta( $linked[ $i ], '_storelab_amazon_item_id', 'B030000001' );
	}
	$dry = Migration::process( 'dry', scope: 'products', selected: array( $linked[0] ) );
	verify_019( is_array( $dry ) && 'done' === $dry['phase'] && 1 === $dry['products'] && ! StoreLab::match( $linked[0] ), 'selective preview reads only the requested product' );
	$apply = Migration::process( 'apply', $dry['id'], scope: 'products', selected: array( $linked[1] ), apply_moshimo: true );
	$migrated = StoreLab::match( $linked[0] );
	verify_019( is_array( $apply ) && 1 === $apply['changes'] && $migrated && ! StoreLab::match( $linked[1] ), 'application uses approved selection, even if a different list is submitted' );
	$urls = StoreLab::buttonUrls( Renderer::render( $migrated, array(), 0 ), true );
	verify_019( in_array( '10101', array_map( array( Affiliate::class, 'adId' ), $urls ), true ) && ! is_wp_error( StoreLab::existing( $linked[0] ) ),
		'selected imported ordinary destination resolves via configured Moshimo and still verifies for article migration' );
} finally {
	foreach ( $qa_products as $id ) {
		wp_delete_post( $id, true );
	}
	foreach ( $linked as $source ) {
		$target = StoreLab::match( $source );
		if ( $target ) {
			wp_delete_post( $target, true );
		}
		wp_delete_post( $source, true );
	}
	if ( ! $was_storelab && is_plugin_active( 'storelab/storelab.php' ) ) {
		deactivate_plugins( 'storelab/storelab.php' );
	}
	foreach ( $saved as $key => $value ) {
		if ( false === $value ) {
			delete_option( $key );
		} else {
			update_option( $key, $value );
		}
	}
	delete_transient( 'jab_api_pause_amazon' );
	remove_filter( 'pre_http_request', $mock, 1 );
}
