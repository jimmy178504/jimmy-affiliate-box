<?php
/** Regressions in variant persistence and refresh scheduling. Disposable WordPress only. */
if ( 'cli' !== PHP_SAPI || empty( $argv[1] ) ) {
	exit( 1 );
}
require rtrim( $argv[1], '/' ) . '/wp-load.php';

use Jimmy\AffiliateBox\Catalog;
use Jimmy\AffiliateBox\Model;
use Jimmy\AffiliateBox\Products;
use Jimmy\AffiliateBox\Renderer;
use Jimmy\AffiliateBox\Search;
use Jimmy\AffiliateBox\Variants;

$failed = array();
function verify_032( bool $ok, string $label ): void {
	global $failed;
	if ( ! $ok ) {
		$failed[] = $label;
	}
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . "\n";
}

$admin = get_users( array( 'role' => 'administrator', 'number' => 1 ) );
wp_set_current_user( $admin[0]->ID );
$watch = 'jab_catalog_watch_amazon';
$previous = array();
foreach ( array( Search::OPTION, Model::SETTINGS, $watch ) as $option ) {
	$previous[ $option ] = get_option( $option );
}
$asin = 'B0JAB32001';
$card = array(
	'name' => '仕様の検証', 'catalogProvider' => 'amazon', 'asin' => $asin,
	'buttons' => array( 'amazon' => array( 'url' => 'https://www.amazon.co.jp/dp/' . $asin, 'mode' => 'normal' ) ),
	'variants' => array(
		array( 'asin' => $asin, 'attributes' => Variants::attributes( array( 'configuration_name' => 'Wi-Fi' ) ) ),
		array( 'asin' => 'B0JAB32002', 'attributes' => Variants::attributes( array( 'configuration' => 'LTE' ) ) ),
	),
);
$id = 0;
$requests = 0;
$mock = static function ( $response, $args, $url ) use ( &$requests, $asin ) {
	if ( str_contains( $url, '/auth/o2/token' ) ) {
		$body = array( 'access_token' => 'local-fixture-jab-032-token', 'expires_in' => 3600 );
	} elseif ( str_contains( $url, 'creatorsapi.amazon/' ) ) {
		if ( isset( json_decode( $args['body'], true )['variationPage'] ) ) {
			$body = array( 'variationsResult' => array( 'items' => array( array(
				'asin' => $asin, 'itemInfo' => array( 'title' => array( 'displayValue' => 'テスト商品' ) ),
				'variationAttributes' => array( array( 'name' => 'size_name', 'value' => '0' ), array( 'name' => 'configuration', 'value' => 'Wi-Fi' ) ),
			) ) ) );
			return array( 'response' => array( 'code' => 200 ), 'body' => wp_json_encode( $body ) );
		}
		++$requests;
		$body = array( 'itemsResult' => array( 'items' => array( array(
			'asin' => $asin, 'detailPageURL' => 'https://www.amazon.co.jp/dp/' . $asin,
			'itemInfo' => array( 'title' => array( 'displayValue' => '再取得した商品名' ) ),
		) ) ) );
	} else {
		return new WP_Error( 'fixture', 'Unexpected request' );
	}
	return array( 'response' => array( 'code' => 200 ), 'body' => wp_json_encode( $body ) );
};
add_filter( 'pre_http_request', $mock, 1, 3 );
try {
	update_option( Model::SETTINGS, Model::defaults() );
	Search::save( 'amazon', array( 'id' => 'fixture032', 'secret' => 'fixture032', 'partner' => 'fixture', 'enabled' => true, 'catalog' => true ) );
	$inline = Products::articleCard( Products::articleCard( $card ) );
	verify_032( array_column( $inline['variants'], 'attributes' ) === array_column( $card['variants'], 'attributes' ), 'spec-only choices survive repeated article-card sanitization' );
	verify_032( array( 'size' => '0' ) === Variants::attributes( array( 'size_name' => '0' ) ), 'size zero is a valid choice' );
	$cache_key = 'jab_variations_' . md5( Search::catalogKey( 'amazon', true ) . '|' . $asin . '|1' );
	delete_transient( $cache_key );
	delete_transient( 'jab_api_pause_amazon' );
	$api = Search::variations( $asin, 1 );
	delete_transient( $cache_key );
	verify_032( ! is_wp_error( $api ) && array( 'size' => '0', 'spec' => 'Wi-Fi' ) === $api['items'][0]['attributes'], 'API response retains size zero and configuration' );
	$id = Products::write( 0, $card );
	$live = is_int( $id ) ? Renderer::render( $id, array(), 0 ) : '';
	verify_032( 2 === substr_count( $live, 'data-jab-dimension="spec"' ) && str_contains( $live, 'B0JAB32002' ), 'saved card includes both selectable specs and their destinations' );
	$now = time();
	$row = array( 'id' => $asin, 'key' => 'asin', 'at' => $now - 100, 'name' => '検証', 'price' => '980円', 'image' => 'https://m.media-amazon.com/images/I/qa032.jpg', 'normalUrl' => $card['buttons']['amazon']['url'] );
	$product = array( 'asin' => $asin );
	$watch_sale = static function ( array $sale ) use ( $row, $product, $watch, $asin ) {
		delete_option( $watch );
		Catalog::remember( 'amazon', array( $row + array( 'sale' => $sale ) ) );
		Catalog::watchProduct( $product );
		return get_option( $watch )[ $asin ];
	};
	$watch_sale( array( 'start' => $now + 300, 'end' => $now + 3600 ) );
	verify_032( ! Catalog::productStatus( $product )['amazon']['sale'], 'future sale is not marked active in the list' );
	$job = $watch_sale( array( 'start' => $now - 120, 'end' => $now + 900, 'endUnknown' => true ) );
	verify_032( $job['due'] === $row['at'] + DAY_IN_SECONDS - 300, 'unknown end does not cause half-hourly requests' );
	$job = $watch_sale( array( 'start' => $now - 120, 'end' => $now + 900 ) );
	verify_032( $job['due'] === $now + 900, 'known sale end schedules one price refresh' );
	$watch_sale( array( 'start' => $now - 120, 'end' => $now - 10 ) );
	$entry = Catalog::snapshot( 'amazon', $asin );
	verify_032( empty( $entry['price'] ) && $entry['image'] === $row['image'], 'expired sale price is hidden while the image remains available' );
	delete_transient( 'jab_api_pause_amazon' );
	Catalog::work( 'amazon' );
	verify_032( 1 === $requests && '再取得した商品名' === Catalog::snapshot( 'amazon', $asin )['name'], 'worker refreshes the ended offer despite a still-valid image' );
	$job = get_option( $watch )[ $asin ];
	verify_032( $job['due'] > $now + 23 * HOUR_IN_SECONDS, 'regular refresh cadence resumes after a successful check' );
	$job['tries'] = 1;
	$job['due'] = PHP_INT_MAX;
	$job['state'] = 'settings';
	update_option( $watch, array( $asin => $job ) );
	Catalog::watchProduct( $product );
	verify_032( PHP_INT_MAX === get_option( $watch )[ $asin ]['due'], 'automatic refresh respects a credential pause' );
	Catalog::queue( 'amazon', $asin, '', 0, true, true );
	verify_032( get_option( $watch )[ $asin ]['due'] <= time() && ! Catalog::refreshIssue( 'amazon', $asin ), 'explicit retry can resume a paused item after credentials are corrected' );
	$job['state'] = 'retry';
	$job['due'] = $now + 600;
	update_option( $watch, array( $asin => $job ) );
	Catalog::queue( 'amazon', $asin, '', 0, true, true );
	verify_032( $job['due'] === get_option( $watch )[ $asin ]['due'], 'manual retry cannot bypass a rate-limit delay' );
} finally {
	remove_filter( 'pre_http_request', $mock, 1 );
	delete_transient( 'jab_api_pause_amazon' );
	delete_transient( 'jab_catalog_' . md5( Search::catalogKey( 'amazon', true ) . '|' . $asin ) );
	if ( is_int( $id ) && $id ) {
		wp_delete_post( $id, true );
	}
	foreach ( $previous as $name => $value ) {
		false === $value ? delete_option( $name ) : update_option( $name, $value, false );
	}
}
exit( $failed ? 1 : 0 );
