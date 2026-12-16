<?php
/** Flyer scheduling, store selection, and link output on a disposable WordPress site. */
if ( 'cli' !== PHP_SAPI || empty( $argv[1] ) ) {
	exit( 1 );
}
require rtrim( $argv[1], '/' ) . '/wp-load.php';

use Jimmy\AffiliateBox\Catalog;
use Jimmy\AffiliateBox\Flyer;
use Jimmy\AffiliateBox\Model;
use Jimmy\AffiliateBox\Products;
use Jimmy\AffiliateBox\Renderer;
use Jimmy\AffiliateBox\Search;

function verify_flyer( bool $condition, string $check ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $check );
	}
	echo "PASS $check\n";
}

function flyer_dom( string $html ): DOMXPath {
	$dom = new DOMDocument();
	$dom->loadHTML( '<meta charset="utf-8">' . $html, LIBXML_NOERROR | LIBXML_NOWARNING );
	return new DOMXPath( $dom );
}

$admin = get_users( array( 'role' => 'administrator', 'number' => 1 ) );
wp_set_current_user( $admin[0]->ID );
$options = array( Model::SETTINGS, Search::OPTION, 'timezone_string' );
$old = array_combine( $options, array_map( 'get_option', $options ) );
$browser = 'browser' === ( $argv[2] ?? '' );
$seeded = array();
try {
	update_option( 'timezone_string', 'Asia/Tokyo' );
	$minute = (int) floor( time() / 60 ) * 60;
	$starts = $minute - 120;
	$ends = $minute + 420;
	$store_end = $minute + 719;
	$before = $starts - 60;
	$after = $ends + 60;
	$date = static fn( int $at ): string => wp_date( 'Y-m-d\TH:i', $at );
	$settings = Model::defaults();
	$settings['storeSales']['rakuten'] = Model::storeSale( array( 'title' => '楽天の全店セール', 'starts' => $date( $starts ), 'expires' => wp_date( 'Y-m-d\TH:i:s', $store_end ) ) );
	$settings['storeSales']['yahoo'] = Model::storeSale( array( 'title' => 'Yahoo!の全店セール', 'starts' => $date( $starts ), 'expires' => wp_date( 'Y-m-d\TH:i:s', $store_end ) ) );
	$settings['affiliates']['rakuten'] = array( 'approved' => true, 'aid' => '300030' );
	$settings['affiliates']['yahoo'] = array( 'approved' => true, 'aid' => '400030' );
	$settings['dailyOffers'] = false;
	update_option( Model::SETTINGS, $settings );
	Search::save( 'rakuten', array( 'enabled' => true, 'catalog' => true, 'id' => 'fixture-030', 'secret' => 'fixture', 'partner' => 'test-rakuten-030' ) );
	Search::save( 'yahoo', array( 'enabled' => true, 'catalog' => true, 'id' => 'fixture-030' ) );
	$rakuten = 'https://item.rakuten.co.jp/jabqa030/charger/';
	$yahoo = 'https://store.shopping.yahoo.co.jp/jabqa030/charger.html';
	$native = 'https://hb.afl.rakuten.co.jp/hgc/sample/redirect/?pc=' . rawurlencode( $rakuten );
	$price = array( 'rakuten' => '3,090円', 'yahoo' => '3,900円' );
	$data = array(
		'name' => '検証用充電器 030',
		'displayName' => 'ワイヤレス充電器 030',
		'keywords' => 'ワイヤレス充電器',
		'catalogProvider' => 'yahoo',
		'catalogSources' => array( 'yahoo', 'rakuten' ),
		'rakutenId' => 'jabqa030:charger',
		'yahooId' => 'jabqa030_charger',
		'buttons' => array(
			'rakuten' => array( 'url' => $rakuten, 'nativeUrl' => $native, 'mode' => 'moshimo', 'explicitMode' => true ),
			'yahoo' => array( 'url' => $yahoo, 'mode' => 'normal', 'explicitMode' => true ),
		),
		'design' => array( 'displayMode' => 'flyer_sale' ),
	);
	foreach ( array( 'rakuten' => $rakuten, 'yahoo' => $yahoo ) as $store => $url ) {
		$key = Catalog::FIELDS[ $store ];
		Catalog::remember( $store, array( array(
			'key' => $key, 'id' => $data[ $key ], 'name' => $data['displayName'], 'normalUrl' => $url,
			'at' => $before - 60, 'price' => $price[ $store ], 'maker' => 'QA',
			'image' => 'rakuten' === $store ? 'https://thumbnail.image.rakuten.co.jp/fixture-030.png' : 'https://item-shopping.c.yimg.jp/fixture-030.png',
			'sale' => 'rakuten' === $store ? array( 'start' => $starts, 'end' => $ends ) : null,
			'discount' => 'rakuten' === $store ? array( 'basis' => '過去価格', 'regular' => '4,120円', 'off' => '1,030円引き', 'percent' => '25%OFF', 'timed' => true ) : array(),
		) ) );
	}
	if ( $browser ) {
		$product = Products::write( 0, $data );
		if ( ! is_int( $product ) ) {
			throw new RuntimeException( $product->get_error_message() );
		}
		echo wp_json_encode( compact( 'product', 'starts', 'ends', 'before', 'after', 'store_end', 'rakuten', 'yahoo' ), JSON_UNESCAPED_SLASHES );
	} else {
		$show = static fn( array $input, int $at ): DOMXPath => flyer_dom( Renderer::draft( 0, $input, preview_at: $at ) );
		$appearance = 'string(//*[@data-jab-flyer]/@data-jab-appearance)';
		$focus = '//*[@data-jab-flyer-offer and not(@hidden)]';
		$store = "string($focus/@data-jab-flyer-offer)";
		$amount = "normalize-space($focus//*[@data-jab-catalog-price and not(@hidden)]//*[@data-jab-amount])";
		$cta = "string($focus//a[contains(@class, 'jab-flyer-destination')]/@href)";
		$special = $data;
		$special['design']['displayMode'] = 'sale_focus';
		$sale = $show( $special, $starts );
		verify_flyer( 'standard' === $show( $special, $before )->evaluate( $appearance ), 'sale focus inactive before start' );
		verify_flyer( 'sale' === $sale->evaluate( $appearance ) && 'rakuten' === $sale->evaluate( $store ), 'sale focus prioritizes a product sale' );
		verify_flyer( '¥3,090' === $sale->evaluate( $amount ) && $rakuten === $sale->evaluate( $cta ), 'sale heading and price point to same offer' );
		verify_flyer( 1 === $sale->query( "$focus//*[@data-jab-flyer-sale and not(@hidden)]//time" )->length && '25%OFF' === $sale->evaluate( "normalize-space($focus//*[@data-jab-discount-rate])" ), 'sale deadline and discount in preview' );
		$remaining = $show( $special, $ends );
		verify_flyer( 'yahoo' === $remaining->evaluate( $store ) && '¥3,900' === $remaining->evaluate( $amount ), 'sale focus switches store and price together' );
		verify_flyer( 'standard' === $show( $special, $store_end + 1 )->evaluate( $appearance ), 'sale focus ends after last sale' );
		$special['design']['showPrice'] = false;
		verify_flyer( '' === $show( $special, $starts )->evaluate( $amount ), 'hidden price in sale focus' );
		$special['design']['showSale'] = false;
		verify_flyer( 'standard' === $show( $special, $starts )->evaluate( $appearance ), 'hidden sales never trigger sale focus' );
		verify_flyer( 'standard' === $show( $data, $before )->evaluate( $appearance ), 'standard before any sale' );
		$live = $show( $data, $starts );
		verify_flyer( 'flyer' === $live->evaluate( $appearance ) && 'rakuten' === $live->evaluate( $store ), 'Rakuten item sale takes priority over the primary Yahoo store campaign' );
		verify_flyer( '¥3,090' === $live->evaluate( $amount ) && $rakuten === $live->evaluate( $cta ), 'flyer price and preview text link use the same Rakuten listing' );
		$secondary = $show( $data, $ends );
		verify_flyer( 'yahoo' === $secondary->evaluate( $store ) && '¥3,900' === $secondary->evaluate( $amount ), 'expired product sale yields to the primary store campaign' );
		verify_flyer( 'standard' === $show( $data, $store_end + 1 )->evaluate( $appearance ), 'standard after all sales' );
		$hidden = $data;
		$hidden['storeSaleVisibility']['rakuten'] = false;
		verify_flyer( 'yahoo' === $show( $hidden, $starts )->evaluate( $store ), 'hidden Rakuten promotions do not drive the flyer' );
		$hidden['buttons']['yahoo']['enabled'] = false;
		verify_flyer( 'standard' === $show( $hidden, $starts )->evaluate( $appearance ), 'a disabled purchase button cannot drive the flyer' );
		$search = $data;
		$search['buttons']['yahoo'] = array( 'url' => 'https://shopping.yahoo.co.jp/search?p=charger', 'searchPage' => true, 'mode' => 'normal' );
		$no_price = $show( $search, $after );
		verify_flyer( 'yahoo' === $no_price->evaluate( $store ) && '' === $no_price->evaluate( $amount ) && $search['buttons']['yahoo']['url'] === $no_price->evaluate( $cta ), 'search-only campaign shows a Yahoo search link without a product price' );
		$scheduled = $data;
		$scheduled['design'] = array( 'displayMode' => 'flyer_dates', 'flyerStart' => $date( $starts ), 'flyerEnd' => $date( $starts ) );
		verify_flyer( array( $starts, $starts + 60 ) === Flyer::window( $scheduled['design'] ), 'date window uses the WordPress timezone and inclusive end minute' );
		verify_flyer( 'standard' === $show( $scheduled, $starts - 1 )->evaluate( $appearance ) && 'flyer' === $show( $scheduled, $starts )->evaluate( $appearance ) && 'flyer' === $show( $scheduled, $starts + 59 )->evaluate( $appearance ) && 'standard' === $show( $scheduled, $starts + 60 )->evaluate( $appearance ), 'scheduled design starts and ends at the selected minute' );
		$scheduled['design']['flyerEnd'] = $date( $before );
		verify_flyer( is_wp_error( Products::write( 0, $scheduled ) ), 'server rejects a reversed schedule before saving' );
		$id = Products::write( 0, $data );
		if ( ! is_int( $id ) ) {
			throw new RuntimeException( $id->get_error_message() );
		}
		$seeded[] = $id;
		verify_flyer( array( 'amount' => '¥3,090', 'store' => '楽天市場' ) === Renderer::listingPrice( Products::get( $id ) ), 'product list shows the current highlighted store and price' );
		$article = flyer_dom( Renderer::render( $id, array(), 0 ) );
		$buy = 'string(//a[contains(@class, "jab-button") and @data-jab-store="rakuten"]/@href)';
		$text = 'string(//a[contains(@class, "jab-flyer-destination") and @data-jab-store="rakuten"]/@href)';
		$rakuten_purchase = $article->evaluate( $buy );
		parse_str( wp_parse_url( $rakuten_purchase, PHP_URL_QUERY ) ?: '', $tracked );
		verify_flyer( $rakuten_purchase === $article->evaluate( $text ) && 'af.moshimo.com' === wp_parse_url( $rakuten_purchase, PHP_URL_HOST ) && '300030' === ( $tracked['a_id'] ?? '' ) && $rakuten === ( $tracked['url'] ?? '' ), 'published Rakuten text and purchase links use the same configured Moshimo URL' );
		verify_flyer( $yahoo === $article->evaluate( str_replace( 'rakuten', 'yahoo', $buy ) ), 'independent Yahoo button stays ordinary when Yahoo has a configured Moshimo account' );
		$overridden = flyer_dom( Renderer::render( $id, array( 'overrides' => array( 'design' => array( 'displayMode' => 'sale_focus' ) ) ), 0 ) );
		verify_flyer( $rakuten_purchase === $overridden->evaluate( $text ) && $overridden->query( '//*[@data-jab-flyer="sale_focus"]' )->length > 0, 'sale focus block override retains configured affiliate link' );
		$data['buttons']['rakuten']['mode'] = 'rakuten';
		$data['revision'] = Products::get( $id, true )['revision'];
		verify_flyer( $id === Products::write( $id, $data ), 'native retailer mode saves independently' );
		$article = flyer_dom( Renderer::render( $id, array(), 0 ) );
		verify_flyer( $native === $article->evaluate( $buy ) && $native === $article->evaluate( $text ), 'published native Rakuten link stays native with Moshimo configured' );
		$manual = array(
			'name' => '手動のセール', 'manual' => true, 'manualPrice' => '9800', 'manualPriceVisible' => true,
			'buttons' => array( 'custom-example' => array( 'label' => '公式', 'url' => 'https://example.invalid/product', 'mode' => 'normal', 'enabled' => true ) ),
			'sale' => array( 'title' => '特別販売', 'starts' => $date( $starts ), 'expires' => $date( $ends ) ),
			'coupon' => array( 'code' => 'TEST035', 'discount' => '5% OFF' ),
			'design' => array( 'displayMode' => 'sale_focus' ),
		);
		$manual_card = $show( $manual, $starts );
		verify_flyer( 'sale' === $manual_card->evaluate( $appearance ) && '¥9,800' === $manual_card->evaluate( 'normalize-space(//*[@data-jab-primary-offer]//*[@data-jab-price-value])' ), 'manual sale keeps manual price' );
		verify_flyer( 1 === $manual_card->query( '//*[@data-jab-ticket="coupon"]' )->length && 'standard' === $show( $manual, $ends + 60 )->evaluate( $appearance ), 'manual sale coexists with coupon and expires' );
		$special['design'] = array( 'displayMode' => 'sale_focus' );
		$row = array( 'key' => 'rakutenId', 'id' => $data['rakutenId'], 'normalUrl' => $rakuten, 'at' => $before, 'price' => $price['rakuten'] );
		$row['sale'] = array( 'start' => $starts, 'end' => $ends, 'endUnknown' => true );
		Catalog::remember( 'rakuten', array( $row ) );
		$unknown = $show( $special, $starts );
		$deadline = "$focus//*[@data-jab-flyer-sale='api' and not(@hidden)]//*[@data-jab-catalog-sale-end and not(@hidden)]";
		verify_flyer( 'rakuten' === $unknown->evaluate( $store ) && 0 === $unknown->query( $deadline )->length, 'unknown sale end has no deadline' );
		$row['sale'] = array( 'start' => $starts, 'end' => $ends + 3 * DAY_IN_SECONDS );
		Catalog::remember( 'rakuten', array( $row ) );
		verify_flyer( wp_date( 'n/j H:i', $row['sale']['end'] ) === $show( $special, $starts )->evaluate( "normalize-space($deadline/time)" ), 'cache expiry is never substituted for a sale deadline' );
	}
} finally {
	if ( ! $browser ) {
		foreach ( $seeded as $id ) {
			wp_delete_post( $id, true );
		}
		foreach ( $old as $key => $value ) {
			false === $value ? delete_option( $key ) : update_option( $key, $value );
		}
	}
}
