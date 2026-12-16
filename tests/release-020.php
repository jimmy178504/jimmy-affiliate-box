<?php
/** Regression checks for daily catalog refresh, migrated links and the preview clock. */
if ( 'cli' !== PHP_SAPI || empty( $argv[1] ) ) {
	exit( 1 );
}
require rtrim( $argv[1], '/' ) . '/wp-load.php';

use Jimmy\AffiliateBox\Affiliate;
use Jimmy\AffiliateBox\Catalog;
use Jimmy\AffiliateBox\Model;
use Jimmy\AffiliateBox\Products;
use Jimmy\AffiliateBox\Renderer;
use Jimmy\AffiliateBox\Search;
use Jimmy\AffiliateBox\StoreLab;

function verify_020( bool $valid, string $message ): void {
	if ( ! $valid ) {
		throw new RuntimeException( $message );
	}
	echo "PASS $message\n";
}

$admin = get_users( array( 'role' => 'administrator', 'number' => 1 ) );
wp_set_current_user( $admin[0]->ID );
$watch = 'jab_catalog_watch_amazon';
$options = array( Model::SETTINGS, Search::OPTION, $watch );
$previous = array();
foreach ( $options as $option ) {
	$previous[ $option ] = get_option( $option, null );
}
$product_ids = array();
try {
	$settings = Model::defaults();
	$settings['affiliates']['amazon'] = array( 'aid' => '190020', 'approved' => true );
	$settings['affiliates']['rakuten'] = array( 'aid' => '190021', 'approved' => true );
	$settings['affiliates']['yahoo'] = array( 'aid' => '190022', 'approved' => true );
	$destinations = array(
		'amazon' => 'https://www.amazon.co.jp/dp/B020020020?th=1',
		'rakuten' => 'https://search.rakuten.co.jp/search/mall/fixture/',
		'yahoo' => 'https://shopping.yahoo.co.jp/search?p=fixture',
	);
	$input = array( 'name' => '0.1.20 移行済み商品' );
	foreach ( $destinations as $store => $url ) {
		$input['buttons'][ $store ] = array( 'url' => $url, 'enabled' => true, 'mode' => 'normal' );
	}
	update_option( Model::SETTINGS, Model::defaults() );
	$id = Products::write( 0, $input, 9000020 );
	verify_020( is_int( $id ), 'old-style imported card saves' );
	$product_ids[] = $id;
	verify_020( StoreLab::buttonUrls( Renderer::render( $id, array(), 0 ), true ) === array_values( $destinations ), 'plain URLs when Moshimo is unconfigured' );
	update_option( Model::SETTINGS, $settings );
	$advertised = StoreLab::buttonUrls( Renderer::render( $id, array(), 0 ), true );
	verify_020( 3 === count( $advertised ) && 3 === count( array_filter( $advertised, array( Affiliate::class, 'adId' ) ) )
		&& Affiliate::retainsDestinations( $advertised, array_values( $destinations ) ), 'three imported URLs pick up Moshimo after the settings change' );
	verify_020( 'normal' === Products::get( $id )['buttons']['amazon']['mode'], 'historical data remains intact' );
	$edit = Renderer::render( $id, array(), 0, true );
	verify_020( ! str_contains( $edit, 'af.moshimo.com' ) && str_contains( $edit, 'target="_blank"' ), 'preview still opens the ordinary URL' );
	$overrides = array( 'overrides' => array( 'buttons' => array( 'amazon' => array( 'mode' => 'normal' ) ) ) );
	verify_020( $destinations['amazon'] === StoreLab::buttonUrls( Renderer::render( $id, $overrides, 0 ), true )[0], 'article override keeps an intentional ordinary link' );
	$other = Products::write( 0, $input, 9000020 );
	verify_020( is_int( $other ), 'duplicate fixture saves' );
	$product_ids[] = $other;
	verify_020( -1 === StoreLab::match( 9000020 ) && is_wp_error( StoreLab::import( 9000020, array( 'data' => $input, 'urls' => array_values( $destinations ) ) ) ), 'duplicate source is reported and no third product is created' );

	$input = array(
		'name' => '0.1.20 日付プレビュー', 'manual' => true,
		'buttons' => array( 'official' => array( 'enabled' => true, 'url' => 'https://example.org/jab-test' ) ),
		'coupon' => array( 'title' => '日時テスト', 'code' => 'DATECHECK', 'starts' => '2099-06-10T09:00', 'expires' => '2099-06-12T20:00', 'end' => 'message' ),
	);
	foreach ( array( '2099-06-09T08:00' => 'pending', '2099-06-10T09:00' => 'active', '2099-06-13T08:00' => 'ended' ) as $date => $state ) {
		$links = $image = array();
		$html = Renderer::draft( 0, $input, array(), $links, $image, Model::timestamp( $date ) );
		verify_020( is_string( $html ) && str_contains( $html, 'data-state="' . $state . '"' ) && str_contains( $html, 'data-jab-preview-at=' ), 'preview clock renders ' . $state );
	}
	$input['coupon']['starts'] = '2099-07-01';
	verify_020( 'jab_date' === Products::campaignError( Products::articleCard( $input ), $input )?->get_error_code(), 'article-only cards reject inverted dates' );

	Search::save( 'amazon', array( 'id' => 'release-020', 'secret' => 'release-020', 'partner' => 'fixture', 'enabled' => true, 'catalog' => true ) );
	delete_option( $watch );
	$at = time() - 31 * MINUTE_IN_SECONDS;
	Catalog::remember( 'amazon', array( array( 'id' => 'B020020020', 'key' => 'asin', 'at' => $at, 'name' => '期限の検証', 'image' => 'https://m.media-amazon.com/images/I/test.jpg', 'price' => '1,000円' ) ) );
	$snapshot = Catalog::snapshot( 'amazon', 'B020020020' );
	verify_020( $at + DAY_IN_SECONDS === $snapshot['until'] && ! empty( $snapshot['image'] ), '31 minutes no longer expires the product photo and metadata' );
	$requests = 0;
	$mock = static function () use ( &$requests ): array {
		++$requests;
		return array( 'response' => array( 'code' => 401 ), 'body' => '{}' );
	};
	add_filter( 'pre_http_request', $mock, -100 );
	try {
		Catalog::queue( 'amazon', 'B020020020', '', 0, false );
		Catalog::work( 'amazon' );
		$due = get_option( $watch )['B020020020']['due'];
		verify_020( 0 === $requests && $snapshot['until'] - 5 * MINUTE_IN_SECONDS === $due, 'scheduled catalog jobs defer to the current snapshot' );
		$settings['dailyOffers'] = false;
		update_option( Model::SETTINGS, $settings );
		Catalog::queue( 'amazon', 'B020020021', '', 0, false );
		Catalog::work( 'amazon' );
		verify_020( 0 === $requests && empty( get_option( $watch ) ), 'disabling daily updates stops automatic catalog jobs' );
	} finally {
		remove_filter( 'pre_http_request', $mock, -100 );
	}
} finally {
	foreach ( $product_ids as $id ) {
		wp_delete_post( $id, true );
	}
	foreach ( $previous as $option => $value ) {
		null === $value ? delete_option( $option ) : update_option( $option, $value );
	}
}
