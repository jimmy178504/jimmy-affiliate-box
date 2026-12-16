<?php
/** Test sale rendering and catalog eligibility on a disposable WordPress site. */
if ( 'cli' !== PHP_SAPI || empty( $argv[1] ) ) {
	exit( 1 );
}
require rtrim( $argv[1], '/' ) . '/wp-load.php';

use Jimmy\AffiliateBox\Catalog;
use Jimmy\AffiliateBox\Coupons;
use Jimmy\AffiliateBox\Model;
use Jimmy\AffiliateBox\Products;
use Jimmy\AffiliateBox\Renderer;
use Jimmy\AffiliateBox\Search;

function verify_offer_ui( bool $condition, string $label ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $label );
	}
	echo "PASS $label\n";
}

$admin = get_users( array( 'role' => 'administrator', 'number' => 1 ) );
wp_set_current_user( $admin[0]->ID );
$original_settings = get_option( Model::SETTINGS );
$original_search   = get_option( Search::OPTION );
$now               = time();
$starts            = wp_date( 'Y-m-d\TH:i:s', $now - 60 );
$expires           = wp_date( 'Y-m-d\TH:i:s', $now + 60 );
$source            = 'fixture_p019';
$normal            = 'https://store.shopping.yahoo.co.jp/fixture/p019.html';
$prefix            = 'https://ck.jp.ap.valuecommerce.com/servlet/referral?sid=101&pid=202&vc_url=';
$affiliate         = $prefix . rawurlencode( $normal );
$settings          = Model::defaults();
$settings['affiliates']['yahoo'] = array( 'approved' => true );

try {
	$old = $settings;
	$old['buttonPaletteVersion'] = 0;
	$old['buttons']['amazon']['bg'] = '#ff9900';
	$old['buttons']['amazon']['fg'] = '#141414';
	$old['buttons']['yahoo']['fg'] = '#216777';
	update_option( Model::SETTINGS, $old, false );
	$colors = Model::settings();
	verify_offer_ui( '#ffffff' === $colors['buttons']['amazon']['fg'] && '#fa5e00' === $colors['buttons']['amazon']['bg'] && '#216777' === $colors['buttons']['yahoo']['fg'], 'old default palette is updated while custom colors are retained' );
	$old['buttonPaletteVersion'] = 1;
	$old['buttons']['amazon']['bg'] = '#a64b00';
	$old['buttons']['amazon']['fg'] = '#ffffff';
	$old['buttons']['yahoo']['bg'] = '#c6002b';
	$old['buttons']['yahoo']['fg'] = '#ffffff';
	update_option( Model::SETTINGS, $old, false );
	$colors = Model::settings();
	verify_offer_ui( '#fa5e00' === $colors['buttons']['amazon']['bg'] && '#0265f6' === $colors['buttons']['yahoo']['bg'], '0.1.9 site defaults are upgraded on existing cards' );
	$old['buttonPaletteVersion'] = 2;
	update_option( Model::SETTINGS, $old, false );
	verify_offer_ui( '#a64b00' === Model::settings()['buttons']['amazon']['bg'], 'deliberate use of an old color after the upgrade is retained' );
	$old['buttons']['amazon'] = array( 'bg' => '#ff6200', 'fg' => '#161d26' );
	update_option( Model::SETTINGS, $old, false );
	verify_offer_ui( '#ffffff' === Model::settings()['buttons']['amazon']['fg'], 'previous default Amazon text updates to white' );
	$old['buttonPaletteVersion'] = 3;
	update_option( Model::SETTINGS, $old, false );
	$colors = Model::settings();
	verify_offer_ui( '#ff6200' === $colors['buttons']['amazon']['bg'] && '#161d26' === $colors['buttons']['amazon']['fg'], 'custom Amazon colors chosen with palette 3 are preserved' );
	$old['buttons']['amazon']['fg'] = '#ffffff';
	update_option( Model::SETTINGS, $old, false );
	verify_offer_ui( '#fa5e00' === Model::settings()['buttons']['amazon']['bg'], 'the palette 3 Amazon default upgrades to bright orange' );
	$old['buttonPaletteVersion'] = 4;
	update_option( Model::SETTINGS, $old, false );
	verify_offer_ui( '#ff6200' === Model::settings()['buttons']['amazon']['bg'], 'explicitly restoring the previous shade on palette 4 is preserved' );
	update_option( Search::OPTION, array(), false );
	verify_offer_ui( Search::configurationStatus( 'amazon' )['catalog'], 'new API settings enable image and price display by default' );
	update_option( Search::OPTION, array( 'amazon' => array( 'enabled' => true ) ), false );
	verify_offer_ui( ! Search::configurationStatus( 'amazon' )['catalog'], 'legacy active API with image display off keeps its setting' );
	Search::save( 'yahoo', array( 'enabled' => true, 'catalog' => false ) );
	Search::save( 'yahoo', array( 'enabled' => true ) );
	verify_offer_ui( ! Search::configurationStatus( 'yahoo' )['catalog'], 'explicit image display opt-out stays saved' );
	$day = wp_date( 'Y-m-d' );
	$whole_day = Model::storeSale( array( 'title' => 'カレンダー検証', 'starts' => array( 'date' => $day ), 'expires' => array( 'date' => $day ) ) );
	verify_offer_ui( is_array( $whole_day ) && $day === $whole_day['expires'] && '23:59:59' === wp_date( 'H:i:s', Model::timestamp( $whole_day['expires'], true ) ), 'calendar-only end date remains valid through the final local second' );
	$settings['storeSales']['yahoo'] = Model::storeSale( array(
		'title' => '検証用・全店セール', 'starts' => $starts, 'expires' => $expires, 'discount' => '事前エントリーが必要',
	) );
	update_option( Model::SETTINGS, $settings, false );
	verify_offer_ui( Search::save( 'yahoo', array( 'id' => 'fixture-019', 'partner' => $prefix, 'enabled' => true, 'catalog' => true ) ), 'valid ValueCommerce API prefix is accepted' );
	verify_offer_ui( ! Catalog::valueCommercePrefix( $affiliate ) && ! Catalog::yahooAffiliateUrl( str_replace( 'sid=101', 'sid=501', $affiliate ), $source, $prefix ), 'invalid prefix and another affiliate account are rejected' );
	$offer = Catalog::offer( 'yahooId', array(
		'inStock' => true, 'price' => 49000,
		'priceLabel' => array( 'taxable' => true, 'defaultPrice' => 54000, 'discountedPrice' => 49000, 'periodStart' => $now - 60, 'periodEnd' => $now + 60 ),
	) );
	Catalog::remember( 'yahoo', array( $offer + array(
		'id' => $source, 'key' => 'yahooId', 'image' => 'https://item-shopping.c.yimg.jp/p019.jpg',
		'name' => '検証タブレット', 'maker' => 'QA Devices', 'normalUrl' => $normal,
	) ) );
	$input = array(
		'name' => '検証タブレット', 'catalogProvider' => 'yahoo', 'yahooId' => $source,
		'buttons' => array(
			'amazon' => array( 'url' => 'https://www.amazon.co.jp/s?k=tablet' ),
			'yahoo' => array( 'url' => $normal, 'mode' => 'vc', 'permitted' => true, 'affiliateUrl' => $affiliate ),
			'mercari' => array( 'label' => 'Unlisted legacy button', 'enabled' => true, 'url' => 'https://example.test/legacy' ),
		),
	);
	$destinations = $image = array();
	$html = Renderer::draft( 0, $input, array(), $destinations, $image );
	verify_offer_ui( 'ready' === $image['status'] && str_contains( $html, 'p019.jpg' ) && str_contains( $html, 'QA Devices' ) && str_contains( $html, '¥49,000</strong>' ) && str_contains( $html, '（税込）</small>' ), 'approved Yahoo listing shows matching image, brand and price' );
	verify_offer_ui( array( 'amount' => '¥49,000（税込）', 'store' => 'Yahoo!ショッピング' ) === Renderer::listingPrice( Products::sanitize( $input, false ) ), 'list price includes the tax label and the primary marketplace' );
	verify_offer_ui( str_contains( $html, '9%OFF' ) && ! str_contains( $html, '5,000円引き' ) && str_contains( $html, '検証用・全店セール' ) && str_contains( $html, '事前エントリーが必要' ), 'storewide terms and the official discount percentage display without duplicating savings' );
	verify_offer_ui( (bool) preg_match( '~9%OFF</span>\s*<small class="jab-sale-end jab-sale-bubble" data-jab-catalog-sale-end>\s*<time datetime="[^\"]+">' . preg_quote( wp_date( 'n/j H:i', $offer['sale']['end'] ), '~' ) . '</time>~', $html ), 'a known sale deadline follows the product discount in the preview' );
	$ended = Renderer::draft( 0, $input, array(), $destinations, $image, $offer['sale']['end'] );
	verify_offer_ui( str_contains( $ended, 'class="jab-sale-end jab-sale-bubble" data-jab-catalog-sale-end hidden' ) && ! str_contains( $ended, '9%OFF' ), 'the dated preview hides the discount and its bubble when the sale ends' );
	verify_offer_ui( ! str_contains( $html, 'Unlisted legacy button' ) && str_contains( $html, 'Amazonで探す' ) && 'product' === $destinations['yahoo']['destination'], 'obsolete legacy merchant is hidden and search destinations are labeled' );
	verify_offer_ui( 'https://store.shopping.yahoo.co.jp/fixture/p019.html' === Catalog::yahooProductUrl( $affiliate, $source ) && '' === Catalog::yahooProductUrl( $affiliate, 'other_p019' ), 'affiliate target must be the exact store and item' );

	$settings['affiliates']['yahoo']['aid'] = '12345';
	update_option( Model::SETTINGS, $settings, false );
	$automatic = $input;
	$automatic['buttons']['yahoo']['mode'] = 'auto';
	$html = Renderer::draft( 0, $automatic, array(), $destinations, $image );
	verify_offer_ui( 'ready' === $image['status'] && str_contains( $html, 'p019.jpg' ) && str_contains( $html, '¥49,000</strong>' ) && str_contains( $html, '（税込）</small>' )
		&& Model::modes()['moshimo'] === $destinations['yahoo']['type'] && ! str_contains( $html, 'moshimo.com/af/' ), 'Yahoo approved catalog metadata survives an automatic Moshimo buy button' );
	$automatic_id = Products::write( 0, $automatic );
	verify_offer_ui( is_int( $automatic_id ), 'product with an automatic Yahoo advertisement saves' );
	try {
		$html = Renderer::render( $automatic_id, array(), 0 );
		verify_offer_ui( str_contains( $html, 'ck.jp.ap.valuecommerce.com' ) && str_contains( $html, 'data-jab-amount' )
			&& str_contains( $html, 'af.moshimo.com/af/c/click?a_id=12345' ) && str_contains( $html, 'i.moshimo.com/af/i/impression?a_id=12345' ),
			'public Yahoo metadata keeps its authorized link while the buy button and impression use Moshimo' );
	} finally {
		wp_delete_post( $automatic_id, true );
		unset( $settings['affiliates']['yahoo']['aid'] );
		update_option( Model::SETTINGS, $settings, false );
	}

	$input['sale'] = array( 'title' => '商品固有のセール', 'regularPrice' => 12000, 'salePrice' => 9000, 'expires' => $expires );
	$html = Renderer::draft( 0, $input );
	verify_offer_ui( ! str_contains( $html, '25%OFF' ) && ! preg_match( '/¥9,000/', $html ) && str_contains( $html, '検証用・全店セール' ) && str_contains( $html, '9%OFF' ), 'manual sale announcement leaves pricing and the discount to the API' );
	$legacy_coupon = Renderer::couponShortcode( array( 'title' => '検証', 'code' => 'EXAMPLE', 'url' => 'https://example.test/legacy-coupon', 'button' => '販売リンク' ) );
	verify_offer_ui( str_contains( $legacy_coupon, 'コードをコピー' ) && ! str_contains( $legacy_coupon, 'legacy-coupon' ), 'legacy coupon accepts the old link attributes and displays copy alone' );
	$input['coupon'] = array( 'title' => '限定クーポン', 'discount' => '5% OFF', 'code' => 'EXAMPLE', 'expires' => $expires );
	$html = Renderer::draft( 0, $input, array(), $destinations, $image, $now );
	verify_offer_ui( (bool) preg_match( '~class="jab-ticket-offer">.*?5% OFF.*?<time[^>]*>.*?<code\s*>EXAMPLE</code>\s*</div>\s*</div>\s*<div class="jab-ticket-stub">\s*<button[^>]+data-jab-copy~s', $html ), 'the live coupon code and offer remain together, with the copy control in the detachable stub' );
	$legacy_notice = Renderer::couponShortcode( array( 'title' => 'コードのない優待券' ) );
	verify_offer_ui( str_contains( $legacy_notice, 'コードのない優待券' ) && ! str_contains( $legacy_notice, 'data-jab-copy' ) && ! str_contains( $legacy_notice, 'jab-ticket-stub' ), 'a coupon without a code has no empty stub' );
	$legacy_ended = Renderer::couponShortcode( array( 'title' => '終了済みの優待券', 'code' => 'EXPIRED', 'expires' => wp_date( 'Y-m-d\TH:i:s', $now - 60 ), 'end' => 'grey' ) );
	verify_offer_ui( str_contains( $legacy_ended, 'data-state="ended"' ) && (bool) preg_match( '~<code\s+hidden>EXPIRED</code>~', $legacy_ended ), 'an ended coupon retains its ticket and conceals the code' );
	$manual_coupon = array( 'name' => 'クーポン確認用カード', 'manual' => true, 'coupon' => $input['coupon'] );
	$coupon_product = Products::write( 0, $manual_coupon );
	verify_offer_ui( is_int( $coupon_product ), 'a product with the redesigned coupon saves' );
	try {
		$ticket = Coupons::render( $manual_coupon['coupon'], 'coupon', Model::settings(), $now );
		$preview = Renderer::draft( $coupon_product, $manual_coupon, array(), $destinations, $image, $now );
		$block = get_comment_delimited_block_content( Renderer::BLOCK, array( 'productId' => $coupon_product, 'instanceId' => 'coupon-layout-test' ), '' );
		verify_offer_ui( str_contains( $preview, $ticket ) && str_contains( do_blocks( $block ), $ticket ), 'the product preview and WordPress article block share identical coupon markup' );
	} finally {
		wp_delete_post( $coupon_product, true );
	}
	unset( $input['coupon'] );
	$input['sale']['expires'] = '';
	verify_offer_ui( is_wp_error( Products::write( 0, $input ) ), 'undated manual comparative price is rejected' );
	$input['sale']['expires'] = wp_date( 'Y-m-d\TH:i:s', $now - 10 );
	$html = Renderer::draft( 0, $input );
	verify_offer_ui( str_contains( $html, '9%OFF' ) && ! str_contains( $html, '25%OFF' ), 'expired manual sale does not suppress the API discount' );
	$no_compare = Catalog::offer( 'yahooId', array( 'inStock' => true, 'price' => 49000, 'priceLabel' => array(
		'discountedPrice' => 49000, 'periodStart' => $now - 60, 'periodEnd' => $now + 60,
	) ) );
	verify_offer_ui( ! empty( $no_compare['sale'] ) && empty( $no_compare['discount'] ), 'Yahoo sale can be published without estimating a percentage' );
	$no_dates = Catalog::offer( 'asin', array( 'offersV2' => array( 'listings' => array( array(
		'isBuyBoxWinner' => true, 'condition' => array( 'value' => 'New' ), 'availability' => array( 'type' => 'IN_STOCK' ),
		'price' => array( 'money' => array( 'currency' => 'JPY', 'amount' => 3000 ) ), 'dealDetails' => array( 'accessType' => 'ALL' ),
	) ) ) ) );
	verify_offer_ui( ! empty( $no_dates['sale']['endUnknown'] ) && ( $no_dates['sale']['end'] - $no_dates['at'] ) === 30 * MINUTE_IN_SECONDS, 'verified Amazon deals without dates are bounded by API cache validity' );
	verify_offer_ui( Search::save( 'amazon', array( 'id' => 'image-qa', 'secret' => 'image-qa', 'partner' => 'image-qa-22', 'enabled' => true, 'catalog' => false ) ), 'editor can search while automatic public images are disabled' );
	$asin = 'B0000JAB12';
	$amazon_url = 'https://www.amazon.co.jp/dp/' . $asin;
	$amazon_image = 'https://m.media-amazon.com/images/I/jab-image-012.jpg';
	$entry = array( 'key' => 'asin', 'id' => $asin, 'image' => $amazon_image, 'normalUrl' => $amazon_url, 'at' => time(),
		'name' => '検証用スマートウォッチ', 'maker' => 'QA Devices', 'price' => '70,000円',
		'sale' => array( 'start' => time() - 60, 'end' => time() + 120 ),
	);
	Catalog::remember( 'amazon', array( $entry ) );
	$amazon_input = array( 'name' => '検索語のテスト', 'catalogTitle' => true, 'catalogProvider' => 'amazon', 'asin' => $asin,
		'buttons' => array( 'amazon' => array( 'url' => $amazon_url, 'mode' => 'normal' ) ),
	);
	$html = Renderer::draft( 0, $amazon_input, array(), $destinations, $image );
	verify_offer_ui( ! str_contains( $html, $amazon_image ) && ! Catalog::snapshot( 'amazon', $asin ), 'article preview respects disabled public image display' );
	verify_offer_ui( '検証用スマートウォッチ' === $image['listingName'] && ! str_contains( $html, '検証用スマートウォッチ' ) && ! str_contains( $html, '¥70,000' ), 'selected listing suggests a name in the editor without overriding the article card' );
	$html = Renderer::draft( 0, $amazon_input + array( 'displayName' => '指定した表示名' ), array( 'design' => array( 'showPrice' => false, 'showMaker' => false, 'showImage' => false ) ), $destinations, $image );
	verify_offer_ui( str_contains( $html, '指定した表示名' ) && ! str_contains( $html, '¥70,000' ) && ! str_contains( $html, 'QA Devices' ) && ! str_contains( $html, $amazon_image ), 'private preview respects the display name and field visibility overrides' );
	$html = Renderer::draft( 0, $amazon_input + array( 'displayName' => '公開用タイトル' ), array(), $destinations, $image );
	verify_offer_ui( str_contains( $html, '公開用タイトル' ) && ! str_contains( $html, $amazon_image ) && ! str_contains( $html, '¥70,000' ), 'published-view preview shows the editable public title and omits editor-only data' );
	$amazon_input['buttons']['amazon']['url'] = 'https://www.amazon.co.jp/dp/B0000JAB13';
	$html = Renderer::draft( 0, $amazon_input, array(), $destinations, $image );
	verify_offer_ui( '' === $image['listingName'] && ! str_contains( $html, $amazon_image ), 'editing the Amazon destination never shows the previous product information' );
	$amazon_input['buttons']['amazon']['url'] = $amazon_url;
	$amazon_product = Products::write( 0, $amazon_input, 0, '', true );
	verify_offer_ui( is_int( $amazon_product ), 'product with a selected Amazon image source saves' );
	try {
		$preview_status = array();
		$html = Renderer::render( $amazon_product, array(), 0, true, $preview_status );
		verify_offer_ui( '検証用スマートウォッチ' === $preview_status['listingName'] && ! str_contains( $html, '¥70,000' ), 'saved product block preview respects the article display rules' );
		$html = Renderer::render( $amazon_product, array(), 0 );
		verify_offer_ui( ! str_contains( $html, $amazon_image ) && ! str_contains( $html, '検証用スマートウォッチ' ) && ! str_contains( $html, '¥70,000' ), 'public HTML never includes editor-only Amazon product information' );
		$user = get_current_user_id();
		wp_set_current_user( 0 );
		try {
			$preview_status = array();
			$html = Renderer::render( $amazon_product, array(), 0, true, $preview_status );
			verify_offer_ui( ! $preview_status && ! str_contains( $html, '¥70,000' ), 'a preview without product edit permission excludes the editor-only information' );
		} finally {
			wp_set_current_user( $user );
		}
	} finally {
		wp_delete_post( $amazon_product, true );
	}
	Search::save( 'amazon', array( 'enabled' => true, 'catalog' => true ) );
	Catalog::remember( 'amazon', array( $entry ) );
	$html = Renderer::draft( 0, $amazon_input, array(), $destinations, $image );
	verify_offer_ui( 'ready' === $image['status'] && str_contains( $html, $amazon_image ) && str_contains( $html, '¥70,000' ), 'ordinary Amazon button can display the selected Amazon API offer and photo' );
	$amazon_input['buttons']['amazon']['url'] = 'https://www.amazon.co.jp/dp/B0000JAB13';
	$html = Renderer::draft( 0, $amazon_input, array(), $destinations, $image );
	verify_offer_ui( 'unmatched' === $image['reasons']['amazon'] && ! str_contains( $html, $amazon_image ), 'a different ASIN cannot receive the selected product photo or offer' );
	$amazon_input['buttons']['amazon']['url'] = $amazon_url;
	$settings['affiliates']['amazon']['approved'] = true;
	update_option( Model::SETTINGS, $settings, false );
	$amazon_input['buttons']['amazon'] += array( 'affiliateUrl' => $amazon_url . '?tag=image-qa-22', 'permitted' => true );
	$amazon_input['buttons']['amazon']['mode'] = 'amazon';
	$html = Renderer::draft( 0, $amazon_input, array(), $destinations, $image );
	verify_offer_ui( 'ready' === $image['status'] && str_contains( $html, $amazon_image ) && str_contains( $html, '¥70,000' ) && str_contains( $html, 'セール中' ), 'eligible Amazon card displays its official photo, price and sale in the article preview' );
	$list_product = Products::sanitize( $amazon_input, false );
	verify_offer_ui( array( 'amount' => '¥70,000', 'store' => 'Amazon' ) === Renderer::listingPrice( $list_product ), 'the product list uses the available Amazon card price without a refresh' );
	verify_offer_ui( array( 'hidden' => true ) === Renderer::listingPrice( array_replace( $list_product, array( 'design' => array( 'showPrice' => false ) ) ) ), 'the list follows the card price visibility setting' );
	$other_asin = 'B0000JAB13';
	Catalog::remember( 'amazon', array( array_replace( $entry, array( 'id' => $other_asin, 'normalUrl' => 'https://www.amazon.co.jp/dp/' . $other_asin, 'price' => '80,000円' ) ) ) );
	$variants = array(
		array( 'asin' => $asin, 'attributes' => array( 'color' => 'ブラック' ) ),
		array( 'asin' => $other_asin, 'attributes' => array( 'color' => 'ホワイト' ) ),
	);
	$variant_product = Products::sanitize( $amazon_input + array( 'variantDefault' => $other_asin, 'variants' => $variants ), false ) + array( 'name' => $amazon_input['name'] );
	verify_offer_ui( array( 'amount' => '¥80,000', 'store' => 'Amazon' ) === Renderer::listingPrice( $variant_product ), 'the list price is for the default variant' );
	Catalog::remember( 'amazon', array( array_replace( $entry, array( 'at' => $now - 120, 'sale' => array( 'start' => $now - 200, 'end' => $now - 1 ) ) ) ) );
	verify_offer_ui( ! Renderer::listingPrice( $list_product ), 'ending a sale removes the old sale price from the list' );
	verify_offer_ui( array( 'amount' => '¥0' ) === Renderer::listingPrice( array( 'manual' => true, 'manualPrice' => '0', 'manualPriceVisible' => true ) ), 'a free manual card shows a zero price' );
	verify_offer_ui( array( 'hidden' => true ) === Renderer::listingPrice( array( 'manual' => true, 'manualPrice' => '2000', 'manualPriceVisible' => false ) ), 'a private manual price stays hidden' );

	$input['imageUrls'] = array( 'https://example.test/licensed.png', 'javascript:alert(1)' );
	$html = Renderer::draft( 0, $input );
	verify_offer_ui( str_contains( $html, 'https://example.test/licensed.png' ) && ! str_contains( $html, 'javascript:' ), 'licensed direct image URL renders and unsafe URLs are stripped' );
	$input['imageUrls'] = array( 'https://m.media-amazon.com/images/I/unauthorized.jpg' );
	$html = Renderer::draft( 0, $input, array(), $destinations, $image );
	verify_offer_ui( ! str_contains( $html, 'unauthorized.jpg' ) && ! empty( $image['blockedImageUrl'] ) && 'yahoo' === $image['provider'], 'an Amazon CDN URL cannot bypass rules and an eligible alternative still displays' );
	$html = Renderer::draft( 0, array( 'name' => '未登録写真' ) );
	verify_offer_ui( ! str_contains( $html, 'jab-images' ) && ! str_contains( $html, '<img' ), 'unavailable images do not leave an empty image column' );

	$amazon = Catalog::offer( 'asin', array(
		'offersV2' => array( 'listings' => array( array(
			'isBuyBoxWinner' => true, 'condition' => array( 'value' => 'New' ), 'availability' => array( 'type' => 'IN_STOCK' ),
			'price' => array( 'money' => array( 'currency' => 'JPY', 'amount' => 3300 ), 'savingBasis' => array(
				'money' => array( 'currency' => 'JPY', 'amount' => 4500 ), 'savingBasisType' => 'LIST_PRICE',
			) ),
		) ) ),
	) );
	verify_offer_ui( 'Amazon掲載の参考価格' === $amazon['discount']['basis'] && '1,200円引き（26%OFF）' === $amazon['discount']['off'], 'Amazon comparison names the pricing source and computes a conservative percentage' );
} finally {
	update_option( Model::SETTINGS, $original_settings, false );
	update_option( Search::OPTION, $original_search, false );
}
