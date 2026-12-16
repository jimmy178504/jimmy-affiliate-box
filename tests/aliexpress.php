<?php
/** Exercise link generation and card rendering on a disposable WordPress site. */
if ( 'cli' !== PHP_SAPI || empty( $argv[1] ) ) {
	exit( 1 );
}
require rtrim( $argv[1], '/' ) . '/wp-load.php';

use Jimmy\AffiliateBox\Affiliate;
use Jimmy\AffiliateBox\AliExpress;
use Jimmy\AffiliateBox\Catalog;
use Jimmy\AffiliateBox\Model;
use Jimmy\AffiliateBox\OfferRefresh;
use Jimmy\AffiliateBox\Products;
use Jimmy\AffiliateBox\Renderer;
use Jimmy\AffiliateBox\Search;

function verify_ali( bool $pass, string $label ): void {
	if ( ! $pass ) {
		throw new RuntimeException( $label );
	}
	echo "PASS $label\n";
}

$admin = get_users( array( 'role' => 'administrator', 'number' => 1 ) );
wp_set_current_user( $admin[0]->ID );
$original = get_option( AliExpress::OPTION );
$limit = 'jab_ali_wait_' . get_current_user_id();
$product = 'https://www.aliexpress.com/item/1005001234567890.html?sku_id=123456';
$promotion = 'https://s.click.aliexpress.com/e/_Fixture123?x=2&campaign=%2BQA';
$secret = wp_generate_password( 24, false );
$calls = 0;
$reply = 'valid';
$tracking = 'ali_fixture';
$id = 0;
$stub = static function ( mixed $preempt, array $args, string $url ) use ( &$calls, &$reply, &$tracking, $product, $promotion, $secret ): mixed {
	if ( 'https://api-sg.aliexpress.com/sync' !== $url ) {
		return $preempt;
	}
	++$calls;
	parse_str( $args['body'], $body );
	verify_ali( 'POST' === $args['method'] && 0 === $args['redirection'] && ! empty( $args['reject_unsafe_urls'] ) && 8 === $args['timeout'], 'the server calls the fixed official gateway with an HTTPS POST and bounded timeout' );
	verify_ali( 'aliexpress.affiliate.link.generate' === $body['method'] && $product === $body['source_values'] && $tracking === $body['tracking_id'] && '0' === $body['promotion_link_type'], 'the request binds the exact product and SKU to the saved Tracking ID' );
	$payload = 'app_keyfixture-appformatjsonmethodaliexpress.affiliate.link.generatepromotion_link_type0sign_methodsha256source_values' . $product . 'timestamp' . $body['timestamp'] . 'tracking_id' . $tracking;
	verify_ali( 13 === strlen( $body['timestamp'] ) && strtoupper( hash_hmac( 'sha256', $payload, $secret ) ) === $body['sign'] && ! str_contains( $args['body'], $secret ), 'the SHA256 signature covers the application and business parameters without transmitting the App Secret' );
	return match ( $reply ) {
		'timeout' => new WP_Error( 'transport', 'fixture transport error' ),
		'limit' => array( 'response' => array( 'code' => 429 ), 'body' => '{}' ),
		'permission' => array( 'response' => array( 'code' => 200 ), 'body' => wp_json_encode( array( 'code' => 'InvalidAppKey', 'message' => $secret ) ) ),
		default => array( 'response' => array( 'code' => 200 ), 'body' => wp_json_encode( array(
			'aliexpress_affiliate_link_generate_response' => array( 'resp_result' => array( 'resp_code' => 200, 'result' => array(
				'tracking_id' => 'tracking' === $reply ? 'other_account' : $tracking,
				'promotion_links' => array( 'promotion_link' => array( array(
					'source_value' => 'mismatch' === $reply ? str_replace( '123456', '444444', $product ) : $product,
					'promotion_link' => $promotion,
				) ) ),
			) ) ),
		) ) ),
	};
};
add_filter( 'pre_http_request', $stub, 100, 3 );

try {
	delete_option( AliExpress::OPTION );
	delete_transient( $limit );
	$regional = 'https://ja.aliexpress.com/item/1005001234567890.html?spm=test&sku_id=123456&aff_fcid=123';
	verify_ali( $product === AliExpress::productUrl( $regional ), 'localized URL is normalized to a product URL with SKU and without tracking' );
	verify_ali( '' === AliExpress::productUrl( 'https://www.aliexpress.com.example.org/item/1005001234567890.html' ) && '' === AliExpress::productUrl( $promotion ), 'lookalike and short links cannot be used as ordinary product links' );
	verify_ali( is_wp_error( AliExpress::generate( $product ) ) && 0 === $calls, 'unconfigured generation does not make an external request' );
	verify_ali( $promotion === AliExpress::registerLink( $regional, $promotion )['affiliateUrl'], 'Portals-issued URL including its complete query can be used without API credentials' );
	verify_ali( is_wp_error( AliExpress::registerLink( $product, 'https://s.click.aliexpress.com.example.org/e/_Fixture123' ) ), 'a lookalike promotion host is rejected' );
	verify_ali( $promotion === AliExpress::promotionUrl( str_replace( 'https:', 'http:', $promotion ) ), 'an official HTTP response link upgrades only its scheme' );

	update_option( AliExpress::OPTION, array( 'app_key' => 'fixture-app', 'secret' => $secret, 'tracking_id' => $tracking ), false );
	$link = AliExpress::generate( $regional );
	verify_ali( array( 'url' => $product, 'affiliateUrl' => $promotion ) === $link, 'the official response yields both plain and affiliate URLs' );
	verify_ali( $link === AliExpress::generate( $regional ) && 1 === $calls, 'a repeat generation reuses only the matching account and product cache' );
	verify_ali( 'jab_ali_limit' === AliExpress::generate( $regional, true )->get_error_code() && 1 === $calls, 'the connection test bypasses cache and still respects request throttling' );
	delete_transient( $limit );
	$tracking = 'second_tracking_id';
	update_option( AliExpress::OPTION, array( 'app_key' => 'fixture-app', 'secret' => $secret, 'tracking_id' => $tracking ), false );
	verify_ali( $link === AliExpress::generate( $regional ) && 2 === $calls, 'a different Tracking ID does not reuse another account’s cached URL' );
	foreach ( array( 'mismatch', 'tracking', 'permission', 'limit', 'timeout' ) as $reply ) {
		delete_transient( $limit );
		$error = AliExpress::generate( $product, true );
		verify_ali( is_wp_error( $error ) && ! str_contains( $error->get_error_message(), $secret ), "test surfaces $reply failure without issuing a link or disclosing secret" );
	}

	$settings = Model::settings();
	verify_ali( true !== $settings['buttons']['aliexpress']['enabled'], 'existing cards do not gain an AliExpress button by default' );
	$button = $link + array( 'enabled' => true, 'mode' => 'aliexpress' );
	verify_ali( '' === Affiliate::notice( $button, 'aliexpress', $settings ), 'AliExpress registration does not depend on Moshimo approval' );
	verify_ali( '' === Affiliate::link( array_replace( $button, array( 'affiliateUrl' => '' ) ), 'aliexpress', $settings )['url'], 'a failed or incomplete registration does not publish a non-affiliate fallback' );

	$data = array( 'name' => '検証用のAliExpress商品', 'manual' => true, 'manualPrice' => '3280', 'manualPriceVisible' => true, 'buttons' => array( 'aliexpress' => $button ) );
	$id = Products::write( 0, $data );
	verify_ali( is_int( $id ) && $id > 0, 'AliExpress-only card can be saved to the product library' );
	delete_option( AliExpress::OPTION );
	$html = Renderer::render( $id, array(), 0 );
	$live = new WP_HTML_Tag_Processor( $html );
	verify_ali( $live->next_tag( array( 'tag_name' => 'A', 'class_name' => 'jab-button' ) ) && $promotion === $live->get_attribute( 'href' ) && 'sponsored nofollow noopener' === $live->get_attribute( 'rel' ) && ! $live->next_tag( array( 'class_name' => 'jab-button' ) ), 'published AliExpress-only card links to the exact sponsored URL even after settings are cleared' );
	$draft = new WP_HTML_Tag_Processor( Renderer::draft( $id, $data ) );
	verify_ali( $draft->next_tag( array( 'tag_name' => 'A', 'class_name' => 'jab-button' ) ) && $product === $draft->get_attribute( 'href' ) && '_blank' === $draft->get_attribute( 'target' ) && true === $draft->get_attribute( 'data-jab-preview-link' ), 'editor preview opens the ordinary product page in a new tab' );
	verify_ali( str_contains( $html, '¥3,280' ) && is_array( Products::get( $id )['buttons']['aliexpress'] ?? null ), 'manual price and AliExpress configuration survive the save cycle' );
	$data['manual'] = false;
	$data['buttons']['amazon'] = array( 'enabled' => true, 'mode' => 'normal', 'url' => 'https://www.amazon.co.jp/dp/B012345678' );
	$combined = new WP_HTML_Tag_Processor( Renderer::draft( $id, $data ) );
	verify_ali( $combined->next_tag( array( 'class_name' => 'jab-button' ) ) && 'amazon' === $combined->get_attribute( 'data-jab-store' )
		&& $combined->next_tag( array( 'class_name' => 'jab-button' ) ) && 'aliexpress' === $combined->get_attribute( 'data-jab-store' ), 'AliExpress can coexist with another retailer on the same card' );
	verify_ali( is_wp_error( Search::query( 'aliexpress', '充電器' ) ), 'AliExpress search without credentials keeps manual registration available' );
	remove_filter( 'pre_http_request', $stub, 100 );
	update_option( AliExpress::OPTION, array( 'app_key' => 'fixture-app', 'secret' => $secret, 'tracking_id' => $tracking ), false );
	$search_calls = array();
	$search_stub = static function ( mixed $preempt, array $args, string $url ) use ( &$search_calls, $promotion ): mixed {
		if ( 'https://api-sg.aliexpress.com/sync' !== $url ) {
			return $preempt;
		}
		parse_str( $args['body'], $body );
		$search_calls[] = $body;
		$row = array(
			'product_id' => 1005001234567890,
			'product_title' => '公式カタログの商品名',
			'product_detail_url' => 'https://www.aliexpress.com/item/1005001234567890.html',
			'product_main_image_url' => 'https://ae01.alicdn.com/kf/card.jpg',
			'promotion_link' => $promotion,
			'target_sale_price_currency' => 'JPY',
			'target_sale_price' => '4110.00',
		);
		return array( 'response' => array( 'code' => 200 ), 'body' => wp_json_encode( array(
			str_replace( '.', '_', $body['method'] ) . '_response' => array( 'resp_result' => array(
				'resp_code' => 200, 'result' => array( 'products' => array( 'product' => array( $row, array_replace( $row, array( 'product_id' => 1234567890 ) ) ) ) ),
			) ),
		) ) );
	};
	add_filter( 'pre_http_request', $search_stub, 100, 3 );
	try {
		delete_transient( 'jab_api_pause_aliexpress' );
		$search = Search::query( 'aliexpress', '充電器' );
		verify_ali( ! is_wp_error( $search ) && 1 === count( $search['items'] ) && '4,110円' === $search['items'][0]['price'], 'AliExpress search accepts Japanese yen and rejects an ID that mismatches its product URL' );
		verify_ali( '充電器' === $search_calls[0]['keywords'] && 'JP' === $search_calls[0]['ship_to_country'] && 'aliexpress.affiliate.product.query' === $search_calls[0]['method'], 'AliExpress keyword search requests products available to ship to Japan' );
		verify_ali( $search === Search::query( 'aliexpress', '充電器' ) && 1 === count( $search_calls ), 'search cache is scoped to the authenticated account and keyword' );
		delete_transient( 'jab_api_pause_aliexpress' );
		$detail = Search::query( 'aliexpress', '1005001234567890', true );
		verify_ali( ! is_wp_error( $detail ) && 1 === count( $detail['items'] ) && '1005001234567890' === $search_calls[1]['product_ids'] && 'aliexpress.affiliate.productdetail.get' === $search_calls[1]['method'], 'scheduled refresh requests the exact AliExpress product ID' );
		verify_ali( '公式カタログの商品名' === Catalog::snapshot( 'aliexpress', '1005001234567890' )['name'], 'daily refresh populates the shared source for editor and article' );
		verify_ali( '' === Catalog::offer( 'aliexpressId', array( 'target_sale_price' => 500, 'target_sale_price_currency' => 'USD' ) )['price'], 'AliExpress does not label a foreign-currency price as Japanese yen' );
		$old_job = get_option( OfferRefresh::JOB );
		$old_watch = get_option( 'jab_catalog_watch_aliexpress' );
		try {
			wp_update_post( array( 'ID' => $id, 'post_status' => 'publish' ) );
			update_post_meta( $id, Products::META, array( 'aliexpressId' => '1005001234567890' ) );
			delete_transient( 'jab_api_pause_aliexpress' );
			delete_option( OfferRefresh::JOB );
			OfferRefresh::start( true );
			$job = get_option( OfferRefresh::JOB );
			$job['cursor'] = $id - 1;
			update_option( OfferRefresh::JOB, $job, false );
			OfferRefresh::work();
			$status = OfferRefresh::status( $id );
			verify_ali( ! empty( $status['aliexpress']['price'] ) && '1005001234567890' === ( $search_calls[2]['product_ids'] ?? '' ), 'manual offer check includes the exact AliExpress listing' );
		} finally {
			foreach ( array( OfferRefresh::JOB => $old_job, 'jab_catalog_watch_aliexpress' => $old_watch ) as $name => $value ) {
				false === $value ? delete_option( $name ) : update_option( $name, $value, false );
			}
		}
	} finally {
		remove_filter( 'pre_http_request', $search_stub, 100 );
		delete_transient( 'jab_api_pause_aliexpress' );
	}
} finally {
	remove_filter( 'pre_http_request', $stub, 100 );
	delete_transient( $limit );
	if ( is_int( $id ) && $id > 0 ) {
		wp_delete_post( $id, true );
	}
	if ( false === $original ) {
		delete_option( AliExpress::OPTION );
	} else {
		update_option( AliExpress::OPTION, $original, false );
	}
}
