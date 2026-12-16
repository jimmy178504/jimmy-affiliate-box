<?php
/**
 * Execute with php tests/integration.php /absolute/path/to/disposable/wordpress.
 * The test creates test content and changes options. Use an isolated install.
 */
if ( 'cli' !== PHP_SAPI || empty( $argv[1] ) ) {
	exit( 1 );
}
require rtrim( $argv[1], '/' ) . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';
require_once ABSPATH . 'wp-admin/includes/post.php';

use Jimmy\AffiliateBox\Affiliate;
use Jimmy\AffiliateBox\Analytics;
use Jimmy\AffiliateBox\Catalog;
use Jimmy\AffiliateBox\Content;
use Jimmy\AffiliateBox\Migration;
use Jimmy\AffiliateBox\Model;
use Jimmy\AffiliateBox\MoshimoImport;
use Jimmy\AffiliateBox\Products;
use Jimmy\AffiliateBox\Renderer;
use Jimmy\AffiliateBox\Search;
use Jimmy\AffiliateBox\StoreLab;
use Jimmy\AffiliateBox\StoreLabApi;

function verify( bool $ok, string $label ): void {
	if ( ! $ok ) {
		fwrite( STDERR, "FAIL $label\n" );
		exit( 2 );
	}
	echo "PASS $label\n";
}

$admins = get_users( array( 'role' => 'administrator', 'number' => 1 ) );
wp_set_current_user( $admins[0]->ID );
if ( ! is_plugin_active( 'jimmy-affiliate-box/jimmy-affiliate-box.php' ) ) {
	activate_plugin( 'jimmy-affiliate-box/jimmy-affiliate-box.php' );
}
if ( ! post_type_exists( Products::TYPE ) ) {
	Jimmy\AffiliateBox\Plugin::register();
	Products::register();
	Renderer::register();
}
global $wpdb, $wp_version;
echo "WordPress $wp_version PHP " . PHP_VERSION . ' DB ' . $wpdb->get_var( 'SELECT VERSION()' ) . "\n";
verify( post_type_exists( Products::TYPE ) && \WP_Block_Type_Registry::get_instance()->is_registered( Renderer::BLOCK ), 'registered WordPress post type and dynamic block' );
verify( (string) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( Analytics::table() ) ) ) === Analytics::table(), 'analytics table created' );
verify( (string) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( Migration::table() ) ) ) === Migration::table(), 'migration journal created' );

update_option( 'timezone_string', 'Asia/Tokyo' );
verify( Model::timestamp( '2026-06-01T00:00' ) === strtotime( '2026-05-31T15:00:00Z' ), 'WordPress timezone' );
verify( Model::timestamp( '2026-06-01', true ) === strtotime( '2026-06-01T14:59:59Z' ), 'date-only end inclusive' );
verify( null === Model::timestamp( '2026-02-30' ), 'reject invalid date' );
$affiliate = 'https://www.amazon.co.jp/dp/B012345678?tag=sample-22&other=%2F%3D';
verify( $affiliate === Model::url( $affiliate ) && '' === Model::url( 'javascript:alert(1)' ), 'exact query and unsafe scheme rejection' );
$ad = '<a href="https://af.moshimo.com/af/c/click?a_id=123&amp;p_id=5">Official offer</a><img src="https://i.moshimo.com/af/i/impression?a_id=123&amp;p_id=5" width="1" height="1" alt="">';
verify( Affiliate::snippet( $ad ) && ! Affiliate::snippet( str_replace( 'width=', 'onerror=', $ad ) ), 'ad grammar and event-handler rejection' );
verify( '123' === Affiliate::adId( $ad ) && '' === Affiliate::adId( str_replace( 'af.moshimo.com', 'example.com', $ad ) ), 'a_id extraction uses official redirect link' );
$easy = '<script>msmaflink(' . wp_json_encode( array( 'n' => 'テスト); 商品', 'b_l' => array(
	array( 's_n' => 'amazon', 'a_id' => 101 ),
	array( 's_n' => 'rakuten', 'a_id' => 202 ),
	array( 's_n' => 'yahoo', 'a_id' => '303' ),
	array( 's_n' => 'official', 'a_id' => 404 ),
) ) ) . ');</script>';
verify( array( 'amazon' => '101', 'rakuten' => '202', 'yahoo' => '303' ) === Affiliate::easyLinkIds( $easy ), 'EasyLink reader extracts three retailer IDs without running its script' );
verify( array() === Affiliate::easyLinkIds( '<script>msmaflink({"b_l":[{"s_n":"amazon","a_id":1},{"s_n":"amazon","a_id":2}]});</script>' ), 'conflicting IDs are not applied' );
$moshimo_settings = Model::defaults();
$moshimo_destinations = array(
	'amazon'  => array( '101', 27060, 'https://www.amazon.co.jp/dp/B012345678', 'https://www.amazon.co.jp/s?k=%E5%85%85%E9%9B%BB%E5%99%A8' ),
	'rakuten' => array( '202', 27059, 'https://item.rakuten.co.jp/fixture/charger/', 'https://search.rakuten.co.jp/search/mall/charger/' ),
	'yahoo'   => array( '303', 27061, 'https://store.shopping.yahoo.co.jp/fixture/charger.html', 'https://shopping.yahoo.co.jp/search?first=1&p=charger%2065w' ),
);
foreach ( $moshimo_destinations as $merchant => [ $aid, $placement, $product_page, $search_page ] ) {
	$moshimo_settings['affiliates'][ $merchant ] = array( 'approved' => true, 'aid' => $aid );
	foreach ( array( $product_page, $search_page ) as $target ) {
		$button = array_replace( $moshimo_settings['buttons'][ $merchant ], array( 'url' => $target ) );
		$link = Affiliate::link( $button, $merchant, $moshimo_settings );
		parse_str( (string) wp_parse_url( $link['url'], PHP_URL_QUERY ), $click );
		parse_str( (string) wp_parse_url( $link['impressionUrl'] ?? '', PHP_URL_QUERY ), $impression );
		verify( 'af.moshimo.com' === wp_parse_url( $link['url'], PHP_URL_HOST ) && 'i.moshimo.com' === wp_parse_url( $link['impressionUrl'], PHP_URL_HOST )
			&& (string) $placement === $click['pl_id'] && $target === $click['url'] && $aid === $click['a_id']
			&& array_diff_key( $click, array( 'url' => true ) ) === $impression
			&& $target === Affiliate::previewUrl( $button, $merchant, $link ), 'auto Moshimo preserves destination and matching click/impression IDs for ' . $merchant );
		$check = Affiliate::purchaseCheck( $link, $button, $merchant, $moshimo_settings );
		verify( 'matched' === $check['state'] && $aid === $check['aid'] && $link['url'] === $check['url'], 'purchase link check reports the public URL and ID for ' . $merchant );
	}
}
$normal = $moshimo_settings['buttons']['amazon'];
$normal['url'] = 'https://www.amazon.co.jp/dp/B012345678?tag=existing-22';
verify( $normal['url'] === Affiliate::link( $normal, 'amazon', $moshimo_settings )['url'], 'existing affiliate URLs are not rewritten or double-wrapped' );
$normal['url'] = 'https://amazon.co.jp.redirect.example/dp/B012345678';
verify( empty( Affiliate::link( $normal, 'amazon', $moshimo_settings )['impressionUrl'] ), 'unrelated domains cannot generate Moshimo ad links' );
$normal['url'] = 'https://www.amazon.co.jp/dp/B012345678';
$normal['mode'] = 'normal';
verify( empty( Affiliate::link( $normal, 'amazon', $moshimo_settings )['impressionUrl'] ), 'explicit ordinary button opts out of Moshimo' );
$normal['mode'] = 'moshimo';
$normal['snippet'] = $ad;
$check = Affiliate::purchaseCheck( Affiliate::link( $normal, 'amazon', $moshimo_settings ), $normal, 'amazon', $moshimo_settings );
verify( 'mismatch' === $check['state'] && '123' === $check['aid'], 'official HTML with a different account reports the mismatch' );
$check = Affiliate::purchaseCheck( array( 'url' => 'https://af.moshimo.com/af/c/click?a_id=101&a_id=101' ), $normal, 'amazon', $moshimo_settings );
verify( 'unverified' === $check['state'], 'ambiguous Moshimo URL cannot appear verified' );
verify( $ad === Affiliate::link( $normal, 'amazon', $moshimo_settings )['html'], 'a manually issued ad retains its original source and takes precedence over an automatic method' );
$old_moshimo_settings = get_option( Model::SETTINGS );
update_option( Model::SETTINGS, $moshimo_settings );
$moshimo_product = Products::write( 0, array( 'name' => '3ストアの自動広告', 'buttons' => array(
	'amazon' => array( 'url' => $moshimo_destinations['amazon'][2] ), 'rakuten' => array( 'url' => $moshimo_destinations['rakuten'][3] ),
	'yahoo' => array( 'url' => $moshimo_destinations['yahoo'][3] ),
) ) );
verify( is_int( $moshimo_product ), 'product with automatic merchant destinations saves' );
try {
	$public_ad = Renderer::render( $moshimo_product, array(), 0 );
	$preview_ad = Renderer::render( $moshimo_product, array(), 0, true );
	verify( 3 === substr_count( $public_ad, 'https://i.moshimo.com/af/i/impression' ) && 3 === substr_count( $public_ad, 'https://af.moshimo.com/af/c/click' )
		&& ! str_contains( $preview_ad, 'moshimo.com/af/' ) && str_contains( $preview_ad, 'target="_blank"' ), 'impressions and tracked links are only emitted on the public card' );
} finally {
	wp_delete_post( $moshimo_product, true );
	update_option( Model::SETTINGS, $old_moshimo_settings );
}
verify( 'https://www.amazon.co.jp/dp/B012345678?th=1' === Affiliate::previewUrl( array(), 'amazon', array( 'url' => 'https://www.amazon.co.jp/dp/B012345678?tag=fixture-22&th=1', 'sponsored' => true ) ), 'Amazon preview removes the affiliate ID and keeps the variation query' );
verify( '' === Affiliate::previewUrl( array(), 'amazon', array( 'url' => 'https://amzn.to/opaque', 'sponsored' => true ) ), 'opaque advertising redirects are not opened in the preview' );
$settings = Model::defaults();
$settings['affiliates']['amazon'] = array( 'approved' => true, 'aid' => '123' );
$settings['tracking'] = true;
$settings['legacyCoupon'] = true;
update_option( Model::SETTINGS, $settings, false );
Jimmy\AffiliateBox\Coupons::legacy();
verify( str_contains( do_shortcode( '[jimmy_coupon title="Legacy" code="TESTCODE" discount="5%" expires="2099-12-31" theme="red"]' ), 'TESTCODE' ), 'legacy shortcode attributes' );
add_shortcode( 'jimmy_coupon', static fn (): string => 'Existing theme callback' );
Jimmy\AffiliateBox\Coupons::legacy();
verify( 'Existing theme callback' === do_shortcode( '[jimmy_coupon]' ), 'existing theme shortcode is preserved' );
$product = Products::write( 0, array(
	'name' => '持ち運び用の充電スタンドとケーブルセット・ロングタイトルの表示確認',
	'maker' => 'Jimmy Test Lab', 'description' => "USB-C充電スタンドと絡みにくいケーブルをまとめたセット。\n比較記事で寸法と使い方を確認できます。",
	'asin' => 'B012345678', 'jan' => '4900000000000',
	'buttons' => array(
		'amazon' => array( 'mode' => 'custom', 'affiliateUrl' => $affiliate, 'permitted' => true ),
		'rakuten' => array( 'url' => 'https://item.rakuten.co.jp/example/jab-test/', 'order' => 0 ),
		'yahoo' => array( 'enabled' => false, 'url' => 'https://store.shopping.yahoo.co.jp/example/jab-test.html' ),
	),
	'coupon' => array( 'title' => '期間限定クーポン', 'discount' => '15% OFF', 'code' => 'JIMMY15', 'expires' => '2099-12-31', 'theme' => 'navy' ),
	'sale' => array( 'title' => 'セット割', 'discount' => '¥1,000 OFF', 'expires' => '2000-01-01', 'end' => 'message' ),
	'reviewUrl' => home_url( '/?jab-review=1' ),
) );
verify( is_int( $product ), 'save shared product' . ( is_wp_error( $product ) ? ': ' . $product->get_error_code() . ' ' . $product->get_error_message() : '' ) );
$copy = Products::get( $product, true );
$conflict = Products::write( $product, array_replace( $copy, array( 'revision' => 'outdated' ) ) );
verify( is_wp_error( $conflict ) && 'jab_conflict' === $conflict->get_error_code(), 'reject outdated edit' );
$html = Renderer::render( $product, array(), 0 );
verify( StoreLab::buttonUrls( $html, true ) === array( 'https://item.rakuten.co.jp/example/jab-test/', $affiliate ), 'order, visibility and exact affiliate URL' );
verify( str_contains( $html, 'sponsored nofollow noopener' ) && str_contains( $html, 'JIMMY15' ) && str_contains( $html, 'data-state="ended"' ), 'sponsored rel and coupon states' );
$ad_product = Products::write( 0, array( 'name' => '原文広告', 'buttons' => array( 'amazon' => array( 'mode' => 'moshimo', 'snippet' => $ad ) ) ) );
verify( is_int( $ad_product ) && str_contains( Renderer::render( $ad_product, array(), 0 ), $ad ), 'exact official ad HTML and tracking tag' );
$html = Renderer::render( $product, array( 'overrides' => array( 'buttons' => array( 'rakuten' => array( 'enabled' => false ) ) ) ), 0 );
verify( StoreLab::buttonUrls( $html, true ) === array( $affiliate ), 'block wins over product and site defaults' );
$draft        = Renderer::draft( $product, array( 'name' => '未保存のカード', 'buttons' => array( 'amazon' => array( 'url' => 'https://www.amazon.co.jp/dp/B012345678' ) ) ), array( 'design' => array( 'buttonSize' => 70 ) ) );
$brand_colors = Model::brandColors();
verify( is_string( $draft ) && str_contains( $draft, '未保存のカード' ) && str_contains( $draft, '--jab-hit:70px' ) && ! str_contains( $draft, 'data-jab-track' ), 'draft preview uses public renderer and draft changes without tracking' );
verify( ! str_contains( get_the_title( $product ), '未保存のカード' ) && is_wp_error( Renderer::draft( 99999999, array( 'name' => '未保存のカード' ) ) ), 'draft preview does not persist and checks product permission' );
verify( '#fa5e00' === $brand_colors['amazon']['bg'] && '#ffffff' === $brand_colors['amazon']['fg']
	&& '#bf0000' === $brand_colors['rakuten']['bg'] && '#ffffff' === $brand_colors['rakuten']['fg']
	&& '#0265f6' === $brand_colors['yahoo']['bg'] && '#ffffff' === $brand_colors['yahoo']['fg'], 'approved brand colors and readable labels are the defaults' );

$current_post = static function ( string $content, string $title, string $type = 'post' ): int {
	return wp_insert_post( wp_slash( array( 'post_title' => $title, 'post_content' => $content, 'post_status' => 'publish', 'post_type' => $type ) ) );
};
$make_block = static fn ( int $id, string $instance ): string => get_comment_delimited_block_content( Renderer::BLOCK, array( 'productId' => $id, 'instanceId' => $instance ), '' );
$manual_data = array(
	'name' => '手動で登録したカード', 'manual' => true, 'manualPrice' => '29800', 'manualPriceVisible' => true,
	'buttons' => array(
		'amazon' => array( 'url' => 'https://www.amazon.co.jp/dp/B012345678' ),
		'custom-campaign' => array( 'label' => '先行支援する', 'url' => 'https://example.invalid/funding', 'mode' => 'normal', 'snippet' => $ad ),
	),
	'coupon' => array( 'code' => 'EARLY15', 'discount' => '15% OFF' ),
);
$manual_card = Products::articleCard( $manual_data );
verify( empty( $manual_card['buttons']['custom-campaign']['snippet'] ) && array() === Products::articleCard( array( 'name' => '<br>' ) ), 'inline card sanitizes markup and requires a product name' );
$manual_post = $current_post( get_comment_delimited_block_content( Renderer::BLOCK, array( 'inlineProduct' => $manual_card, 'instanceId' => 'manual-card-1' ), '' ), 'Inline product integration' );
try {
	$manual_block = parse_blocks( get_post_field( 'post_content', $manual_post ) )[0];
	$manual_html = ( new \WP_Block( $manual_block, array( 'postId' => $manual_post ) ) )->render();
	verify( str_contains( $manual_html, '手動で登録したカード' ) && str_contains( $manual_html, '¥29,800' ) &&
		str_contains( $manual_html, 'EARLY15' ) && array( 'https://example.invalid/funding' ) === StoreLab::buttonUrls( $manual_html, true ), 'article-only manual card renders its coupon, optional price and custom destination' );
	$manual_block['attrs']['inlineProduct']['manualPriceVisible'] = false;
	$manual_html = ( new \WP_Block( $manual_block, array( 'postId' => $manual_post ) ) )->render();
	verify( ! str_contains( $manual_html, '¥29,800' ), 'manual price can be hidden without discarding its value' );
} finally {
	wp_delete_post( $manual_post, true );
}
$browser_post = $current_post( '<!-- wp:paragraph --><p>使用感と価格はレビューもご覧ください。</p><!-- /wp:paragraph -->' . $make_block( $product, 'browser-place-1' ) . "\n" . $make_block( $product, 'browser-place-2' ) . "\n<!-- wp:shortcode -->[jimmy_affiliate_coupon expires=\"2000-01-01\" title=\"終了済みクーポン\" code=\"OLD-CODE\" end=\"grey\"]<!-- /wp:shortcode -->", '充電スタンドの商品リンクとクーポン' );
$plain_post = $current_post( '<!-- wp:paragraph --><p>表示確認。</p><!-- /wp:paragraph -->', '通常ページ' );
verify( Content::uses( get_post_field( 'post_content', $browser_post ), $product ), 'usage lookup' );
verify( str_contains( do_blocks( get_comment_delimited_block_content( Renderer::BLOCK, array( 'productId' => (string) $product ), '' ) ), 'jab-box' ), 'legacy string product ID renders the published product' );
$unpublished = Products::write( 0, array( 'name' => '未公開の商品カード', 'buttons' => array( 'rakuten' => array( 'url' => 'https://item.rakuten.co.jp/example/draft/' ) ) ) );
wp_update_post( array( 'ID' => $unpublished, 'post_status' => 'draft' ) );
$unpublished_block = $make_block( $unpublished, 'draft-placement-1' );
$draft_product = Products::get( $unpublished, true );
verify( 'draft' === $draft_product['visibility'] && '' === do_blocks( $unpublished_block ) && str_contains( Renderer::render( $unpublished, array(), 0, true ), '未公開の商品カード' ), 'draft is visible in the editor but is excluded from published articles' );
verify( $unpublished === Products::write( $unpublished, $draft_product, publish: true ) && str_contains( do_blocks( $unpublished_block ), '未公開の商品カード' ), 'explicit product publication shows the same existing article placement' );

delete_option( Search::OPTION );
verify( is_wp_error( Search::query( 'yahoo', 'ケーブル' ) ), 'missing API credentials preserve manual mode' );
update_option( Search::OPTION, array( 'yahoo' => array( 'enabled' => true, 'id' => 'test-id' ) ), false );
$yahoo_response = static function ( $response, array $args, string $url ): array {
	verify( str_starts_with( $url, 'https://shopping.yahooapis.jp/ShoppingWebService/V3/itemSearch?' ) && str_contains( $url, 'jan_code=4900000000000' ) && 0 === $args['redirection'], 'fixed API host, request mapping and redirect rejection' );
	return array( 'response' => array( 'code' => 429 ), 'body' => '{}' );
};
add_filter( 'pre_http_request', $yahoo_response, 10, 3 );
delete_transient( 'jab_api_pause_yahoo' );
verify( is_wp_error( Search::query( 'yahoo', '4900000000000' ) ) && get_transient( 'jab_api_pause_yahoo' ), 'API 429 degrades to manual input' );
remove_filter( 'pre_http_request', $yahoo_response, 10 );
$yahoo_hits = static fn (): array => array(
	'response' => array( 'code' => 200 ),
	'body'     => wp_json_encode( array( 'hits' => array(
		array( 'name' => 'Test product', 'code' => 'example_jab-test', 'url' => 'https://store.shopping.yahoo.co.jp/example/jab-test.html', 'exImage' => array( 'url' => 'https://item-shopping.c.yimg.jp/photo.jpg' ) ),
		array( 'name' => 'Tracked product', 'code' => 'example_jab-test', 'url' => 'https://store.shopping.yahoo.co.jp/example/jab-test.html?affiliate=sample' ),
		array( 'name' => 'Mismatched code', 'code' => 'example_other', 'url' => 'https://store.shopping.yahoo.co.jp/example/jab-test.html' ),
		array( 'name' => 'Invalid code', 'code' => array(), 'url' => 'https://store.shopping.yahoo.co.jp/example/jab-test.html' ),
	) ) ),
);
add_filter( 'pre_http_request', $yahoo_hits, 10, 3 );
delete_transient( 'jab_api_pause_yahoo' );
$result = Search::query( 'yahoo', 'ケーブル' );
verify( ! is_wp_error( $result ) && array( 'https://store.shopping.yahoo.co.jp/example/jab-test.html', '', '' ) === array_column( $result['items'], 'normalUrl' ) && str_contains( $result['items'][1]['url'], '?affiliate=sample' ), 'automatic URLs require ordinary matched product links and preserve source URLs' );
verify( 'https://item-shopping.c.yimg.jp/photo.jpg' === $result['items'][0]['image'], 'Yahoo discovery accepts the documented exImage image URL' );
remove_filter( 'pre_http_request', $yahoo_hits, 10 );
delete_option( Search::OPTION );

$rakuten_url = 'https://item.rakuten.co.jp/example/charger/';
$rakuten_ad  = 'https://hb.afl.rakuten.co.jp/hgc/example/?pc=' . rawurlencode( $rakuten_url ) . '&link_type=fixture';
Search::save( 'rakuten', array( 'id' => 'rakuten-fixture', 'secret' => 'rakuten-fixture', 'partner' => 'fixture-ad', 'enabled' => true ) );
$rakuten_hits = static function ( $response, array $args, string $url ) use ( $rakuten_ad ): array {
	verify( str_contains( $url, 'affiliateId=fixture-ad' ), 'only requested Rakuten API affiliate ID is forwarded' );
	return array(
		'response' => array( 'code' => 200 ),
		'body'     => wp_json_encode(
			array(
				'items' => array(
					array( 'itemCode' => 'example:10000001', 'itemName' => '検索した商品', 'itemUrl' => $rakuten_ad, 'affiliateUrl' => $rakuten_ad,
						'mediumImageUrls' => array( array( 'imageUrl' => 'https://wrong.example/rakuten.jpg' ) ),
						'smallImageUrls' => array( array( 'imageUrl' => 'https://thumbnail.image.rakuten.co.jp/rakuten.jpg' ) ),
					),
					array( 'itemCode' => 'other:10000002', 'itemName' => '別の販売店', 'itemUrl' => $rakuten_ad, 'affiliateUrl' => $rakuten_ad ),
				),
			)
		),
	);
};
add_filter( 'pre_http_request', $rakuten_hits, 20, 3 );
delete_transient( 'jab_api_pause_rakuten' );
$result = Search::query( 'rakuten', '充電器' );
verify( ! is_wp_error( $result ) && array( $rakuten_url, '' ) === array_column( $result['items'], 'normalUrl' ) && array( $rakuten_ad, '' ) === array_column( $result['items'], 'affiliateUrl' ), 'Rakuten numeric item code can differ from shop slug and ads retain the issued URL' );
verify( 'https://thumbnail.image.rakuten.co.jp/rakuten.jpg' === $result['items'][0]['image'], 'Rakuten discovery uses a verified small image if the medium image is unusable' );
remove_filter( 'pre_http_request', $rakuten_hits, 20 );
delete_option( Search::OPTION );

$listing = array(
	'isBuyBoxWinner' => true,
	'condition'      => array( 'value' => 'New' ),
	'availability'   => array( 'type' => 'IN_STOCK' ),
	'price'          => array( 'money' => array( 'currency' => 'JPY', 'amount' => 3280 ) ),
	'dealDetails'    => array( 'accessType' => 'ALL', 'startTime' => gmdate( 'c', time() - 30 ), 'endTime' => gmdate( 'c', time() + 120 ) ),
);
$offer = Catalog::offer( 'asin', array( 'offersV2' => array( 'listings' => array( $listing ) ) ) );
verify( '3,280円' === $offer['price'] && $offer['sale']['end'] > time(), 'Amazon official offer price and timed sale' );
$listing['dealDetails']['accessType'] = 'PRIME_EXCLUSIVE';
verify( '' === Catalog::offer( 'asin', array( 'offersV2' => array( 'listings' => array( $listing ) ) ) )['price'], 'restricted Amazon deal is not promoted as general pricing' );
$approved_settings = Model::settings();
$settings_before   = $approved_settings;
$approved_settings['affiliates']['amazon']['approved'] = true;
update_option( Model::SETTINGS, $approved_settings );
Search::save( 'amazon', array( 'id' => 'catalog-example', 'secret' => 'catalog-mock-key', 'partner' => 'sample-22', 'enabled' => true, 'catalog' => true ) );
Catalog::remember( 'amazon', array( $offer + array( 'id' => 'B012345678', 'key' => 'asin', 'image' => 'https://m.media-amazon.com/images/I/catalog-mock.jpg' ) ) );
$catalog_product = array( 'name' => 'テスト価格の公開カード', 'asin' => 'B012345678', 'catalogProvider' => 'amazon', 'buttons' => array( 'amazon' => array( 'mode' => 'amazon', 'permitted' => true, 'affiliateUrl' => $affiliate ) ) );
$catalog_id = Products::write( 0, $catalog_product );
$catalog_html = Renderer::render( $catalog_id, array(), 0 );
$catalog_draft = Renderer::draft( $catalog_id, $catalog_product );
verify( str_contains( $catalog_html, 'data-jab-catalog-token' ) && ! str_contains( $catalog_html, '¥3,280' ) && ! str_contains( $catalog_html, 'catalog-mock.jpg' ), 'cached page markup only carries signed catalog reference' );
verify( str_contains( $catalog_draft, '¥3,280' ) && str_contains( $catalog_draft, 'catalog-mock.jpg' ), 'approved catalog populates image and price in draft preview' );
verify( Search::amazonCatalogLink( 'https://amazon.co.jp/gp/aw/d/B012345678?tag=sample-22', 'B012345678' ), 'Amazon mobile storefront links resolve to the same product and tracking tag' );
set_transient( 'jab_catalog_expiration_fixture', array( 'price' => 'test' ), MINUTE_IN_SECONDS );
update_option( '_transient_timeout_jab_catalog_expiration_fixture', time() - 1, false );
Catalog::purge();
verify( false === get_option( '_transient_jab_catalog_expiration_fixture' ), 'expired catalog data removed from the database' );
$mixed_html = Renderer::render( $catalog_id, array( 'overrides' => array( 'buttons' => array( 'rakuten' => array( 'url' => 'https://item.rakuten.co.jp/example/jab-test/' ) ) ) ), 0 );
$amazon_photo_link = 'href="https://www.amazon.co.jp/dp/B012345678/ref=nosim?tag=sample-22"';
verify( str_contains( $mixed_html, $amazon_photo_link ) && str_contains( $mixed_html, 'data-jab-store="rakuten"' ), 'Amazon image links to the selected Amazon product with another retailer present' );
$additional_amazon = array( 'overrides' => array( 'buttons' => array( 'custom-1' => array(
	'enabled' => true, 'label' => 'Amazonのレビュー', 'url' => 'https://amazon.co.jp/product-reviews/B012345678?tag=sample-22',
) ) ) );
$multiple_amazon_html = Renderer::render( $catalog_id, $additional_amazon, 0 );
verify( str_contains( $multiple_amazon_html, 'data-jab-catalog-token' ) && str_contains( $multiple_amazon_html, 'Amazonのレビュー' ), 'multiple Amazon destinations retain Amazon catalog data' );
$additional_amazon['overrides']['buttons']['custom-1']['url'] = 'https://www.amazon.co.jp/gp/redirect.html?location=https://example.test/';
verify( str_contains( Renderer::render( $catalog_id, $additional_amazon, 0 ), $amazon_photo_link ), 'a custom redirect cannot change the Amazon image destination' );
$additional_amazon['overrides']['buttons']['custom-1']['url'] = 'https://www.amazon.co.jp.evil.test/dp/B012345678?tag=sample-22';
verify( str_contains( Renderer::render( $catalog_id, $additional_amazon, 0 ), $amazon_photo_link ), 'a custom lookalike domain cannot change the Amazon image destination' );
Search::save( 'rakuten', array( 'id' => 'rakuten-fixture', 'secret' => 'rakuten-fixture', 'partner' => 'fixture-ad', 'enabled' => true, 'catalog' => true ) );
$approved_settings['affiliates']['rakuten']['approved'] = true;
update_option( Model::SETTINGS, $approved_settings );
$two_sources = $catalog_product;
$two_sources['rakutenId'] = 'example:10000001';
$two_sources['catalogSources'] = array( 'amazon', 'rakuten' );
$two_sources['buttons']['rakuten'] = array( 'mode' => 'custom', 'permitted' => true, 'url' => $rakuten_url, 'affiliateUrl' => $rakuten_ad );
Catalog::remember( 'rakuten', array( $result['items'][0] ) );
$two_sources_id = Products::write( 0, $two_sources );
$draft_two = Renderer::draft( $two_sources_id, $two_sources );
$public_two = Renderer::render( $two_sources_id, array(), 0 );
$single = Renderer::render( $two_sources_id, array( 'overrides' => array( 'buttons' => array( 'rakuten' => array( 'enabled' => false ) ) ) ), 0 );
verify( str_contains( $draft_two, 'thumbnail.image.rakuten.co.jp/rakuten.jpg' ) && str_contains( $draft_two, 'catalog-mock.jpg' ) && str_contains( $draft_two, 'target="_blank" rel="noopener noreferrer"' ) && ! str_contains( $draft_two, esc_url( $rakuten_ad ) ), 'Amazon and a second retailer supply images to the same card, with ordinary preview button URLs' );
verify( str_contains( $public_two, 'data-jab-photo-provider="rakuten"' ) && str_contains( $public_two, 'data-jab-catalog-price' )
	&& str_contains( $public_two, 'data-jab-catalog-source="amazon"' ) && str_contains( $single, 'data-jab-catalog-source="amazon"' ), 'the first store supplies the primary price with or without a secondary store' );
$approved_settings['storeSales']['amazon'] = Model::storeSale( array( 'title' => '店舗セールの告知', 'starts' => wp_date( 'Y-m-d\TH:i', time() - 180 ), 'expires' => wp_date( 'Y-m-d\TH:i', time() + 180 ) ) );
update_option( Model::SETTINGS, $approved_settings );
verify( str_contains( Renderer::render( $catalog_id, array(), 0 ), '店舗セールの告知' ) && is_wp_error( Model::storeSale( array( 'title' => '期間未指定' ) ) ), 'manual sale is scoped to listed store and requires a valid range' );
update_option( Model::SETTINGS, $settings_before );
delete_option( Search::OPTION );

if ( ! is_plugin_active( 'storelab/storelab.php' ) ) {
	activate_plugin( 'storelab/storelab.php' );
}
if ( ! StoreLab::available() || ! post_type_exists( StoreLab::TYPE ) ) {
	echo "RETRY once with StoreLab loaded at WordPress bootstrap\n";
	exit( 3 );
}
$old_options = array(
	'enable_store_amazon'               => '1',
	'enable_store_yahoo'                => '1',
	'yahoo_vc_pid'                      => '9000000',
	'amazon_creators_credential_id'     => 'test-creators-id',
	'amazon_creators_credential_secret' => 'test-creators-secret',
	'amazon_tracking_id'               => 'test-partner-22',
	'rakuten_app_id'                    => 'test-rakuten-id',
	'rakuten_access_key'                => 'test-rakuten-secret',
	'yahoo_app_id'                      => 'test-old-yahoo',
);
update_option( 'storelab_options', $old_options );
\StoreLab::clear_option_cache();
delete_option( Migration::JOB ); // Isolated tests may be interrupted between batches.
update_option( Search::OPTION, array( 'yahoo' => array( 'id' => 'test-existing-yahoo', 'enabled' => true ) ), false );
$old_product = wp_insert_post( array( 'post_title' => '以前のストアカード', 'post_type' => StoreLab::TYPE, 'post_status' => 'publish' ) );
update_post_meta( $old_product, '_storelab_amazon_url', $affiliate );
update_post_meta( $old_product, '_storelab_amazon_item_id', 'B012345678' );
$linkswitch_product = wp_insert_post( array( 'post_title' => 'LinkSwitch spec fixture', 'post_type' => StoreLab::TYPE, 'post_status' => 'publish' ) );
update_post_meta( $linkswitch_product, '_storelab_yahoo_url', 'https://store.shopping.yahoo.co.jp/example/jab-test.html' );
$linkswitch_guard = StoreLab::product( $linkswitch_product );
verify( is_wp_error( $linkswitch_guard ) && str_contains( $linkswitch_guard->get_error_message(), 'LinkSwitch' ), 'LinkSwitch-dependent product remains on its original renderer' );
$old_block = get_comment_delimited_block_content( StoreLab::BLOCK, array( 'productId' => $old_product ), '' );
$old_article = '<!-- wp:group --><div class="wp-block-group">' . $old_block . '</div><!-- /wp:group -->';
$first = $current_post( $old_article, '旧ブロックを含む固定ページ', 'page' );
$second = $current_post( '<!-- wp:shortcode -->[storelab id="' . $old_product . '"]<!-- /wp:shortcode -->', '旧ショートコードを含む同期パターン', 'wp_block' );
$unresolved = $current_post( get_comment_delimited_block_content( StoreLab::BLOCK, array( 'productId' => $old_product + 999999 ), '' ), '未解決リンク' );

$sequence = static function ( string $task, bool $copy_api = false, string $scope = '', string $run = '' ): array {
	$job = Migration::process( $task, $run, $copy_api, $scope );
	for ( $step = 0; is_array( $job ) && 'done' !== $job['phase'] && $step < 80; ++$step ) {
		$job = Migration::process( 'next', $job['token'] ?? $job['id'] );
	}
	verify( is_array( $job ) && 'done' === $job['phase'], "$task batches complete" );
	return $job;
};

$sequence( 'dry', false, 'articles' );
$early_apply = $sequence( 'apply', false, 'articles' );
verify( ! StoreLab::match( $old_product ) && 0 === $early_apply['products'] && $old_article === get_post_field( 'post_content', $first, 'raw' ), 'article migration holds unmapped items without creating products' );
$dry = $sequence( 'dry', false, 'products' );
verify( $dry['products'] > 0 && 0 === $dry['articles'] && ! StoreLab::match( $old_product ), 'product preview neither saves products nor scans articles' );
verify( 'jab_prerequisite' === Migration::process( 'apply', $dry['id'], false, 'articles' )->get_error_code(), 'a product preview cannot authorize an article migration' );
verify( array( 'amazon' => 'ready', 'rakuten' => 'ready', 'yahoo' => 'kept' ) === StoreLabApi::inspect() && ! Search::available()['amazon']['configured'], 'API preview leaves credentials unchanged' );
verify( 'jab_stale' === Migration::process( 'apply', wp_generate_uuid4(), true )->get_error_code(), 'stale preview cannot start a new migration' );
$apply = $sequence( 'apply', true, 'products' );
$api_status = Search::available();
$saved      = get_option( Search::OPTION );
verify( array( 'amazon' => 'copied', 'rakuten' => 'copied', 'yahoo' => 'kept' ) === $apply['api'], 'API migration results distinguish copied and kept' );
verify( 'test-creators-secret' === $saved['amazon']['secret'] && 'test-partner-22' === $saved['amazon']['partner'] && 'test-rakuten-secret' === $saved['rakuten']['secret'] && 'test-existing-yahoo' === $saved['yahoo']['id'], 'exact credentials copied and existing setting preserved' );
verify( $api_status['amazon']['configured'] && ! $api_status['amazon']['enabled'] && $api_status['rakuten']['configured'] && ! $api_status['rakuten']['enabled'] && $api_status['yahoo']['enabled'], 'imported search requires activation and existing switch is preserved' );
verify( ! str_contains( wp_json_encode( get_option( Migration::JOB ) ), 'test-creators-secret' ), 'job stores result status only' );
$target = StoreLab::match( $old_product );
verify( $target && StoreLab::buttonUrls( Renderer::render( $target, array(), 0 ), true ) === array( $affiliate ), 'migrated exact affiliate URL' );
verify( 0 === $apply['articles'] && $old_article === get_post_field( 'post_content', $first, 'raw' ) && str_contains( get_post_field( 'post_content', $second, 'raw' ), '[storelab' ), 'product import leaves posts and synced patterns untouched' );
$hold_product = StoreLab::match( $linkswitch_product );
verify( $hold_product && array() === StoreLab::buttonUrls( Renderer::render( $hold_product, array(), 0 ), true ) && is_wp_error( StoreLab::existing( $linkswitch_product ) ), 'LinkSwitch item can enter the library with disabled links and remains ineligible for article conversion' );
$edited_during_review = $current_post( $old_article, '確認と実行の間に編集する記事' );
$dry = $sequence( 'dry', false, 'articles' );
verify( $dry['changes'] >= 2 && $dry['errors'] >= 1 && $old_article === get_post_field( 'post_content', $first, 'raw' ), 'article preview lists changes without altering content' );
$added_during_review = $current_post( $old_article, '確認の後に追加した記事' );
$changed_during_review = $old_article . "\n<!-- wp:paragraph --><p>確認後に追加しました。</p><!-- /wp:paragraph -->";
wp_update_post( wp_slash( array( 'ID' => $edited_during_review, 'post_content' => $changed_during_review ) ) );
$article_run = $sequence( 'apply', true, 'articles' );
verify( $changed_during_review === get_post_field( 'post_content', $edited_during_review, 'raw' ) && $old_article === get_post_field( 'post_content', $added_during_review, 'raw' ), 'articles added or edited after review are held for a fresh review' );
wp_delete_post( $edited_during_review, true );
wp_delete_post( $added_during_review, true );
verify( 0 === $article_run['products'] && empty( $article_run['api'] ) && $saved === get_option( Search::OPTION ), 'article-only apply leaves the product library and credentials alone' );
verify( Content::uses( get_post_field( 'post_content', $first ), $target ) && Content::uses( get_post_field( 'post_content', $second ), $target ), 'nested block and synced pattern shortcode migration' );
verify( str_contains( get_post_field( 'post_content', $unresolved ), StoreLab::BLOCK ), 'unresolved source stays intact' );
$changed = get_post_field( 'post_content', $second, 'raw' ) . "\n<!-- wp:paragraph --><p>移行後に編集しました。</p><!-- /wp:paragraph -->";
wp_update_post( wp_slash( array( 'ID' => $second, 'post_content' => $changed ) ) );
$sequence( 'rollback' );
verify( $old_article === get_post_field( 'post_content', $first, 'raw' ) && $changed === get_post_field( 'post_content', $second, 'raw' ), 'rollback byte equality and post-migration edit protection' );
verify( $saved === get_option( Search::OPTION ), 'article rollback retains API configuration' );
$sequence( 'dry', false, 'products' );
$sequence( 'apply', false, 'products' );
$sequence( 'dry', false, 'articles' );
$sequence( 'apply', false, 'articles' );
verify( $target === StoreLab::match( $old_product ), 'rerun reuses previously migrated product' );
verify( $affiliate === get_post_meta( $old_product, '_storelab_amazon_url', true ), 'source data preserved' );
verify( $old_options === get_option( 'storelab_options' ), 'source API settings untouched' );
unset( $saved['yahoo'], $saved['rakuten'], $old_options['rakuten_access_key'] );
update_option( Search::OPTION, $saved, false );
update_option( 'storelab_options', $old_options );
\StoreLab::clear_option_cache();
verify( array( 'amazon' => 'kept', 'rakuten' => 'incomplete', 'yahoo' => 'ready' ) === StoreLabApi::inspect(), 'incomplete inputs preview safely and imported credentials are reusable' );
$sequence( 'dry', false, 'products' );
$apply = $sequence( 'apply', true, 'products' );
verify( array( 'amazon' => 'kept', 'rakuten' => 'incomplete', 'yahoo' => 'copied' ) === $apply['api'] && 'test-old-yahoo' === get_option( Search::OPTION )['yahoo']['id'], 'Yahoo Client ID imported, incomplete credentials skipped' );
deactivate_plugins( 'storelab/storelab.php' );
verify( StoreLab::buttonUrls( do_blocks( get_post_field( 'post_content', $first, 'raw' ) ), true ) === array( $affiliate ), 'converted block renders after StoreLab deactivation' );

$unique_ad = str_replace( 'Official offer', wp_generate_uuid4(), $ad );
$ad_html   = "<!-- wp:html -->\n" . $unique_ad . "\n<!-- /wp:html -->";
$ad_post   = $current_post( $ad_html, 'もしも公式広告のページ' );
$complex   = $current_post( '<!-- wp:html --><div>' . $unique_ad . '</div><!-- /wp:html -->', '複合HTMLは保留' );
verify( is_wp_error( MoshimoImport::import( '未対応', 'amazon', '<script></script>' . $unique_ad ) ), 'script-based and complex ads are rejected by the importer' );
$imported = MoshimoImport::import( 'もしもの取込商品', 'amazon', $unique_ad );
verify( is_int( $imported ) && $imported === MoshimoImport::import( '同じ計測コード', 'amazon', $unique_ad ) && $ad_html === get_post_field( 'post_content', $ad_post, 'raw' ), 'Moshimo product import is idempotent and never rewrites an article' );
verify( $unique_ad === Products::get( $imported )['buttons']['amazon']['snippet'], 'Moshimo source and its impression tag are saved byte-for-byte' );
$sequence( 'dry', false, 'moshimo_articles' );
$ad_run = $sequence( 'apply', false, 'moshimo_articles' );
verify( Content::uses( get_post_field( 'post_content', $ad_post, 'raw' ), $imported ) && str_contains( do_blocks( get_post_field( 'post_content', $ad_post, 'raw' ) ), $unique_ad ), 'matching standalone Moshimo HTML switches to a product card while preserving its official ad' );
verify( str_contains( get_post_field( 'post_content', $complex, 'raw' ), '<div>' . $unique_ad . '</div>' ), 'mixed Moshimo HTML remains intact' );
$sequence( 'rollback', false, 'moshimo_articles', $ad_run['id'] );
verify( $ad_html === get_post_field( 'post_content', $ad_post, 'raw' ), 'Moshimo article rollback restores the original HTML bytes' );

printf( "FIXTURE %d %d %d %d\n", $browser_post, $plain_post, $product, $first );
