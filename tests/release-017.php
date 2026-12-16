<?php
/** Test 0.1.7 with a disposable installation and verified Pochipp Free active. */
if ( 'cli' !== PHP_SAPI || empty( $argv[1] ) ) {
	exit( 1 );
}
require rtrim( $argv[1], '/' ) . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';
require_once ABSPATH . 'wp-admin/includes/post.php';

use Jimmy\AffiliateBox\Catalog;
use Jimmy\AffiliateBox\Migration;
use Jimmy\AffiliateBox\Model;
use Jimmy\AffiliateBox\OfferRefresh;
use Jimmy\AffiliateBox\Pochipp;
use Jimmy\AffiliateBox\Products;
use Jimmy\AffiliateBox\Renderer;
use Jimmy\AffiliateBox\Search;
use Jimmy\AffiliateBox\StoreLab;

function verify_017( bool $condition, string $label ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $label );
	}
	echo "PASS $label\n";
}

function migration_017( string $scope, bool $apply = false, bool $api = false ): array {
	$job = Migration::process( 'dry', '', false, $scope );
	foreach ( $apply ? array( 'dry', 'apply' ) : array( 'dry' ) as $mode ) {
		if ( 'apply' === $mode ) {
			$job = Migration::process( 'apply', $job['id'], $api, $scope );
		}
		for ( $attempt = 0; $attempt < 100; ++$attempt ) {
			if ( is_wp_error( $job ) ) {
				throw new RuntimeException( $job->get_error_message() );
			}
			if ( 'done' === $job['phase'] ) {
				break;
			}
			$job = Migration::process( 'next', $job['id'] );
		}
	}
	if ( 'done' !== $job['phase'] ) {
		throw new RuntimeException( "Migration did not finish: $scope" );
	}
	return $job;
}

$administrator = get_users( array( 'role' => 'administrator', 'number' => 1 ) );
wp_set_current_user( $administrator[0]->ID );
verify_017( Pochipp::available(), 'verified Pochipp Free installed' );
$original_search = get_option( Search::OPTION );
$original_settings = get_option( Model::SETTINGS );
$original_pochipp = get_option( \POCHIPP::DB_NAME );
$ids = array();
try {
	update_option( 'timezone_string', 'Asia/Tokyo' );
	update_option( Model::SETTINGS, Model::defaults(), false );
	update_option( Search::OPTION, array(), false );
	\POCHIPP::$setting_data = array_replace( \POCHIPP::$setting_data, array(
		'amazon_traccking_id' => 'affiliate-fixture',
		'amazon_creators_client_id' => 'creators-fixture',
		'amazon_creators_client_secret' => 'creators-secret-fixture',
		'yahoo_app_id' => 'yahoo-fixture',
	) );
	$image = wp_insert_attachment( array(
		'post_title' => 'Private QA image', 'post_mime_type' => 'image/png', 'post_status' => 'inherit',
	), '2026/12/release-017.png' );
	$ids[] = $image;
	$pid = wp_insert_post( array( 'post_type' => Pochipp::TYPE, 'post_status' => 'publish', 'post_title' => '登録済み移行商品 QA' ) );
	$ids[] = $pid;
	$original_url = 'https://example.com/product?raw=keep%2F&tag=own-id';
	$source_data = array(
		'info' => '移行する説明', 'keywords' => '試験商品', 'asin' => 'B0PC017ABC', 'hideReviewUrl' => true,
		'image_id' => $image, 'custom_btn_url' => $original_url,
		'custom_btn_text' => 'メーカー直販', 'custom_btn_sale_text' => '期間限定テスト',
		'custom_btn_sale_start' => wp_date( 'Y-m-d H:i', time() - 120 ),
		'custom_btn_sale_end' => wp_date( 'Y-m-d H:i', time() + 120 ),
	);
	update_post_meta( $pid, 'pochipp_data', wp_slash( wp_json_encode( $source_data ) ) );
	$inline = serialize_block( array(
		'blockName' => Pochipp::BLOCK, 'attrs' => array( 'title' => '記事登録だけの商品 QA ' . $pid, 'custom_btn_url' => 'https://example.com/inline', 'custom_btn_text' => '個別' ),
		'innerBlocks' => array(), 'innerHTML' => '', 'innerContent' => array(),
	) );
	$source_block = '<!-- wp:pochipp/linkbox ' . wp_json_encode( array( 'pid' => $pid ) ) . ' /-->';
	$before = '<!-- wp:group --><div class="wp-block-group">' . $source_block . $inline . '</div><!-- /wp:group -->';
	$posted = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => '記事移行 QA', 'post_content' => wp_slash( $before ) ) );
	$ids[] = $posted;
	$pattern = wp_insert_post( array( 'post_type' => 'wp_block', 'post_status' => 'publish', 'post_title' => 'パターン QA', 'post_content' => '[pochipp id="' . $pid . '"]' ) );
	$ids[] = $pattern;
	$held = wp_insert_post( array( 'post_status' => 'publish', 'post_title' => '保留対象 QA', 'post_content' => $source_block . '[pochipp_btn id="' . $pid . '"]' ) );
	$ids[] = $held;
	$draft = migration_017( 'pochipp_products' );
	verify_017( $draft['products'] >= 2 && ! Pochipp::find( 'p:' . $pid ) && $before === get_post_field( 'post_content', $posted, 'raw' ), 'product dry run detects library and inline products without writes' );
	$applied = migration_017( 'pochipp_products', true, true );
	$product_id = Pochipp::find( 'p:' . $pid );
	$data = Products::get( $product_id );
	verify_017( $applied['changes'] >= 2 && in_array( $image, $data['images'], true ) && $data['description'] === '移行する説明' && $data['asin'] === 'B0PC017ABC', 'Pochipp fields and media transferred' );
	verify_017( $original_url === $data['buttons']['custom-1']['affiliateUrl'] && str_contains( Renderer::render( $product_id, array(), 0 ), '期間限定テスト' ), 'custom affiliate URL and timed sale retained' );
	verify_017( 'copied' === $applied['api']['amazon'] && 'copied' === $applied['api']['yahoo'] && ! Search::available()['amazon']['enabled'], 'Pochipp API keys copied with search disabled for setup' );
	verify_017( 0 === migration_017( 'pochipp_products', true )['changes'], 'Pochipp product import is idempotent' );
	verify_017( $before === get_post_field( 'post_content', $posted, 'raw' ), 'product import does not modify page content' );

	$run = migration_017( 'pochipp_articles', true );
	$converted = get_post_field( 'post_content', $posted, 'raw' );
	verify_017( $converted !== $before && 2 === substr_count( $converted, 'wp:jimmy-affiliate-box/product' ) && str_contains( get_post_field( 'post_content', $pattern, 'raw' ), '[jimmy_affiliate_box' ), 'nested blocks, pages, and pattern shortcodes migrated independently' );
	verify_017( str_contains( get_post_field( 'post_content', $held, 'raw' ), '[pochipp_btn' ) && str_contains( get_post_field( 'post_content', $held, 'raw' ), 'wp:pochipp/linkbox' ), 'unsupported mixed content preserves whole source article' );
	$old_links = Pochipp::card( array( 'pid' => $pid ) )['urls'];
	deactivate_plugins( 'pochipp/pochipp.php' );
	verify_017( $old_links === StoreLab::buttonUrls( do_blocks( $converted ), true ) || $old_links === array_slice( StoreLab::buttonUrls( do_blocks( $converted ), true ), 0, count( $old_links ) ), 'converted card links still match after Pochipp deactivation' );
	activate_plugin( 'pochipp/pochipp.php' );
	wp_update_post( array( 'ID' => $pattern, 'post_content' => 'Owner edit after migration' ) );
	$rollback = Migration::process( 'rollback', $run['id'], false, 'pochipp_articles' );
	while ( ! is_wp_error( $rollback ) && 'done' !== $rollback['phase'] ) {
		$rollback = Migration::process( 'next', $rollback['token'] );
	}
	verify_017( $before === get_post_field( 'post_content', $posted, 'raw' ) && 'Owner edit after migration' === get_post_field( 'post_content', $pattern, 'raw' ), 'Pochipp rollback restores untouched content and holds post-migration edits' );

	\POCHIPP::$setting_data['moshimo_amazon_aid'] = '12345';
	$tracked = Pochipp::card( array( 'pid' => $pid ) );
	verify_017( $tracked['blocked'] && ! $tracked['data']['buttons']['amazon']['enabled'] && str_contains( $tracked['data']['buttons']['amazon']['affiliateUrl'], 'a_id=12345' ), 'unverified Moshimo impression-tag cards are held with affiliate data retained' );

	$now = time();
	$period = Catalog::offer( 'rakutenId', array( 'availability' => 1, 'itemPrice' => 3300, 'taxFlag' => 0,
		'startTime' => wp_date( 'Y-m-d H:i', $now - 120 ), 'endTime' => wp_date( 'Y-m-d H:i', $now + 120 ) ) );
	verify_017( $period['sale']['start'] <= $now && $period['sale']['end'] > $now, 'Rakuten limited sale times parsed in JST' );

	Search::save( 'yahoo', array( 'id' => 'local-qa', 'enabled' => true ) );
	$ids[] = Products::write( 0, array( 'name' => '価格チェック QA', 'yahooId' => 'fixture_p017' ) );
	$sample = end( $ids );
	$http = static function ( $pre, $args, $url ) {
		if ( str_contains( $url, '/V1/itemLookup?' ) ) {
			$xml = '<ResultSet xmlns="urn:yahoo:jp:itemLookup"><Result><ItemCode><Codes><Code>fixture_p017</Code></Codes></ItemCode><Hit><Url>https://store.shopping.yahoo.co.jp/fixture/p017.html</Url><Price currency="JPY">4900</Price><PriceLabel taxIncluded="true"><DefaultPrice>6500</DefaultPrice><SalePrice>4900</SalePrice><PeriodStart>' . ( time() - 60 ) . '</PeriodStart><PeriodEnd>' . ( time() + 600 ) . '</PeriodEnd></PriceLabel></Hit></Result></ResultSet>';
			return array( 'response' => array( 'code' => 200 ), 'body' => $xml );
		}
		return $pre;
	};
	add_filter( 'pre_http_request', $http, 200, 3 );
	delete_transient( 'jab_api_pause_yahoo' );
	$lookup = Search::query( 'yahoo', 'fixture_p017', true );
	verify_017( is_array( $lookup ) && '4,900円（税込）' === $lookup['items'][0]['price'] && ! empty( $lookup['items'][0]['sale']['end'] ), 'official Yahoo item lookup fixture parses exact product and timed sale' );
	delete_transient( 'jab_api_pause_yahoo' );
	update_option( OfferRefresh::JOB, array( 'started' => time(), 'manual' => true, 'cursor' => $sample - 1, 'product' => 0, 'provider' => 0, 'retries' => 0, 'checked' => 0, 'offers' => 0, 'sales' => 0, 'failed' => 0, 'skipped' => 0 ) );
	OfferRefresh::work();
	OfferRefresh::work();
	$job = get_option( OfferRefresh::JOB );
	$statuses = OfferRefresh::status( $sample );
	verify_017( ! empty( $job['completed'] ) && $job['offers'] >= 1 && $job['sales'] >= 1 && $statuses['yahoo']['price'] && $statuses['yahoo']['sale'], 'offer worker records result and completes without public Yahoo pricing' );
	verify_017( ! str_contains( Renderer::render( $sample, array(), 0 ), '¥4,900' ), 'Yahoo offer is excluded from the public card' );
	remove_filter( 'pre_http_request', $http, 200 );
} finally {
	foreach ( array_reverse( $ids ) as $id ) {
		wp_delete_post( $id, true );
	}
	update_option( Search::OPTION, $original_search, false );
	update_option( Model::SETTINGS, $original_settings, false );
	update_option( \POCHIPP::DB_NAME, $original_pochipp, false );
}
