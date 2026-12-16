<?php
/** Verify a single save, rollback, and the public pricing rules in a local test site. */
if ( 'cli' !== PHP_SAPI || empty( $argv[1] ) ) {
	exit( 1 );
}
require rtrim( $argv[1], '/' ) . '/wp-load.php';

use Jimmy\AffiliateBox\Catalog;
use Jimmy\AffiliateBox\Model;
use Jimmy\AffiliateBox\Products;
use Jimmy\AffiliateBox\Renderer;
use Jimmy\AffiliateBox\Search;

function check_026( bool $result, string $message ): void {
	if ( ! $result ) {
		throw new RuntimeException( $message );
	}
	echo "PASS $message\n";
}

$admin = get_users( array( 'role' => 'administrator', 'number' => 1 ) )[0];
wp_set_current_user( $admin->ID );
$settings = get_option( Model::SETTINGS );
$apis = get_option( Search::OPTION );
$created = array();
try {
	$id = wp_insert_post( array( 'post_type' => Products::TYPE, 'post_status' => 'auto-draft', 'post_title' => 'Auto Draft' ) );
	$created[] = $id;
	$input = array(
		'name' => '一覧で使う名前',
		'displayName' => 'カードに表示する名前',
		'price' => '1234',
		'manual' => true,
		'manualPrice' => '1234',
		'manualPriceVisible' => true,
		'design' => array( 'appearance' => 'flyer' ),
		'coupon' => array( 'title' => 'クーポン', 'code' => 'SAVE026' ),
		'buttons' => array( 'official' => array( 'enabled' => true, 'url' => 'https://example.test/product' ) ),
		'revision' => Products::get( $id, true )['revision'],
	);
	check_026( $id === Products::write( $id, $input ) && 'publish' === get_post_status( $id ), 'one save makes a complete card available' );
	clean_post_cache( $id );
	$saved = Products::get( $id );
	check_026( '一覧で使う名前' === $saved['name'] && 'カードに表示する名前' === $saved['displayName'], 'reloaded card keeps its display and library titles' );
	$html = Renderer::render( $id, array(), 0 );
	check_026( str_contains( $html, '¥1,234' ) && str_contains( $html, 'SAVE026' ) && str_contains( $html, 'data-jab-appearance="flyer"' ), 'the saved name, price, coupon and design render together' );
	check_026( is_wp_error( Products::write( $id, $input ) ), 'stale retry does not overwrite the saved product' );

	$failed = wp_insert_post( array( 'post_type' => Products::TYPE, 'post_status' => 'auto-draft', 'post_title' => 'Auto Draft' ) );
	$created[] = $failed;
	$reject = static function ( $check, int $post, string $key ) use ( $failed, $id ) {
		return in_array( $post, array( $failed, $id ), true ) && Products::META === $key ? false : $check;
	};
	add_filter( 'update_post_metadata', $reject, 10, 3 );
	try {
		$failed_input = array_replace( $input, array( 'revision' => Products::get( $failed, true )['revision'] ) );
		$old_input = array_replace( $input, array( 'revision' => $saved['revision'], 'displayName' => '失敗する変更' ) );
		check_026( is_wp_error( Products::write( $failed, $failed_input ) ) && 'auto-draft' === get_post_status( $failed ) && ! get_post_meta( $failed, Products::META, true ), 'failed initial write leaves no half-published card' );
		check_026( is_wp_error( Products::write( $id, $old_input ) ) && $saved['displayName'] === Products::get( $id )['displayName'], 'failed update preserves the already published card' );
	} finally {
		remove_filter( 'update_post_metadata', $reject, 10 );
	}
	$invalid_category = Products::write( $id, array_replace( $input, array( 'revision' => $saved['revision'], 'displayName' => '巻き戻す変更' ) ), categories: array( 99999999 ) );
	check_026( is_wp_error( $invalid_category ) && $saved['displayName'] === Products::get( $id )['displayName'], 'metadata rolls back when taxonomy assignment fails after the write' );

	check_026( Search::amazonProductLink( 'https://www.amazon.co.jp/dp/B0GV3PB2FP?th=1', 'B0GV3PB2FP' ), 'reported Amazon URL resolves to the selected item' );
	$listing = array(
		'isBuyBoxWinner' => true,
		'condition' => array( 'value' => 'New' ),
		'availability' => array( 'type' => 'LEAD_TIME' ),
		'price' => array(
			'money' => array( 'currency' => 'JPY', 'amount' => 5280 ),
			'savingBasis' => array( 'money' => array( 'currency' => 'JPY', 'amount' => 6000 ), 'savingBasisType' => 'WAS_PRICE' ),
		),
	);
	$amazon = static fn ( array $offer ): array => Catalog::offer( 'asin', array( 'offersV2' => array( 'listings' => array( $offer ) ) ) );
	check_026( '5,280円' === $amazon( $listing )['price'] && 'Amazonの過去価格' === $amazon( $listing )['discount']['basis'], 'public lead-time price and correct comparison label' );
	$prime = $listing + array( 'dealDetails' => array( 'accessType' => 'PRIME_EXCLUSIVE' ) );
	check_026( '' === $amazon( $prime )['price'], 'conditional Prime-only price remains outside the public card' );
	$preorder = array_replace( $listing, array( 'availability' => array( 'type' => 'PREORDER' ) ) );
	check_026( '' === $amazon( $preorder )['price'], 'preorder is not displayed as available now' );

	Search::save( 'amazon', array( 'id' => 'release-variations-026', 'secret' => 'fixture', 'partner' => 'fixture-22', 'enabled' => true, 'catalog' => true ) );
	delete_transient( 'jab_api_pause_amazon' );
	$variation_calls = 0;
	$variation_mock = static function ( $response, array $args, string $url ) use ( &$variation_calls ) {
		if ( 'https://api.amazon.co.jp/auth/o2/token' === $url ) {
			return array( 'response' => array( 'code' => 200 ), 'body' => '{"access_token":"release-fixture-variance-026","expires_in":3600}' );
		}
		if ( 'https://creatorsapi.amazon/catalog/v1/getVariations' !== $url ) {
			return $response;
		}
		++$variation_calls;
		$payload = json_decode( $args['body'], true, flags: JSON_THROW_ON_ERROR );
		check_026( 'B0JAB26001' === $payload['asin'] && 1 === $payload['variationPage'], 'official GetVariations request passes the selected ASIN and page' );
		$items = array();
		foreach ( array( 'B0JAB26001' => 'ブラック', 'B0JAB26002' => 'ホワイト' ) as $asin => $color ) {
			$items[] = array(
				'asin' => $asin,
				'detailPageURL' => 'https://www.amazon.co.jp/dp/' . $asin . '?tag=fixture-22',
				'itemInfo' => array( 'title' => array( 'displayValue' => '検証用商品 ' . $color ) ),
				'variationAttributes' => array( array( 'name' => 'color_name', 'value' => $color ), array( 'name' => 'size_name', 'value' => '256GB' ) ),
			);
		}
		$body = array( 'variationsResult' => array( 'items' => $items, 'variationSummary' => array( 'pageCount' => 2 ) ) );
		return array( 'response' => array( 'code' => 200 ), 'body' => wp_json_encode( $body ) );
	};
	add_filter( 'pre_http_request', $variation_mock, 1, 3 );
	try {
		$account = Search::catalogKey( 'amazon', true );
		delete_transient( 'jab_variations_' . md5( $account . '|B0JAB26001|1' ) );
		$variations = Search::variations( 'B0JAB26001', 1 );
		check_026( ! is_wp_error( $variations ) && 2 === $variations['pages'] && array( 'ブラック', 'ホワイト' ) === array_column( array_column( $variations['items'], 'attributes' ), 'color' ), 'official response exposes multiple choices and more pages' );
		check_026( $variations === Search::variations( 'B0JAB26001', 1 ) && 1 === $variation_calls, 'selected variation page uses the validated cache' );
	} finally {
		remove_filter( 'pre_http_request', $variation_mock, 1 );
		delete_transient( 'jab_api_pause_amazon' );
	}

	Search::save( 'rakuten', array( 'id' => 'release-rakuten-026', 'secret' => 'fixture', 'partner' => 'affiliate-fixture', 'enabled' => true, 'catalog' => true ) );
	$page = 'https://item.rakuten.co.jp/fixture/charger026/';
	$photo = 'https://thumbnail.image.rakuten.co.jp/fixture/charger026.jpg';
	$native = 'https://hb.afl.rakuten.co.jp/hgc/fixture/?pc=' . rawurlencode( $page );
	Catalog::remember( 'rakuten', array( array(
		'key' => 'rakutenId', 'id' => 'fixture:charger026', 'name' => '楽天市場の充電器', 'normalUrl' => $page, 'at' => time(), 'image' => $photo,
	) ) );
	$options = Model::defaults();
	$options['affiliates']['rakuten'] = array( 'approved' => true, 'aid' => '99026' );
	update_option( Model::SETTINGS, $options );
	$draft = array(
		'name' => '検索語', 'catalogProvider' => 'rakuten', 'catalogSources' => array( 'rakuten' ), 'catalogTitle' => true,
		'rakutenId' => 'fixture:charger026',
		'buttons' => array( 'rakuten' => array( 'mode' => 'moshimo', 'explicitMode' => true, 'url' => $page, 'nativeUrl' => $native ) ),
	);
	$destinations = $image = array();
	$rakuten = Renderer::draft( 0, $draft, array(), $destinations, $image );
	check_026( str_contains( $rakuten, $photo ) && str_contains( $rakuten, '楽天市場の充電器' ) && 'matched' === $destinations['rakuten']['check']['state'], 'explicit Moshimo purchase link retains matching native Rakuten image and name' );
	unset( $draft['buttons']['rakuten']['nativeUrl'] );
	$rakuten = Renderer::draft( 0, $draft, array(), $destinations, $image );
	check_026( ! str_contains( $rakuten, $photo ) && 'affiliate' === $image['reasons']['rakuten'], 'a Moshimo link alone does not supply native Rakuten catalog permissions' );
} finally {
	foreach ( $created as $product ) {
		wp_delete_post( $product, true );
	}
	update_option( Model::SETTINGS, $settings );
	update_option( Search::OPTION, $apis );
}
