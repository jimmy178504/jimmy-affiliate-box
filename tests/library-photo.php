<?php
/** Only run against a disposable WordPress installation. */
if ( 'cli' !== PHP_SAPI || empty( $argv[1] ) ) {
	exit( 1 );
}
require rtrim( $argv[1], '/' ) . '/wp-load.php';
use Jimmy\AffiliateBox\Products;
use Jimmy\AffiliateBox\Renderer;

wp_set_current_user( 1 );
$asin = 'B' . wp_rand( 100000000, 999999999 );
$photo = wp_insert_attachment( array( 'post_title' => '商品写真', 'post_mime_type' => 'image/png', 'guid' => home_url( '/test-photo.png' ) ) );
update_post_meta( $photo, '_wp_attached_file', 'test-photo.png' );
update_post_meta( $photo, '_wp_attachment_metadata', array( 'width' => 200, 'height' => 200, 'file' => 'test-photo.png', 'sizes' => array() ) );
$input = array( 'asin' => $asin, 'catalogProvider' => 'amazon', 'catalogTitle' => true, 'name' => 'Amazon / ' . $asin );
$donor = Products::write( 0, $input + array( 'images' => array( $photo ), 'displayName' => '自社の検証商品名', 'maker' => '検証メーカー', 'jan' => '4905524535815' ) );
$target = 0;
function expect_photo( $html, $expected ) {
	if ( str_contains( $html, 'test-photo.png' ) !== $expected || str_contains( $html, '自社の検証商品名' ) !== $expected || str_contains( $html, '検証メーカー' ) !== $expected ) {
		throw new RuntimeException( '登録済み商品画像と表示名の照合に失敗' );
	}
}
try {
	expect_photo( Renderer::draft( 0, $input ), true );
	expect_photo( Renderer::draft( 0, array_replace( $input, array( 'asin' => 'XXXXXXXXXX' ) ) ), false );
	expect_photo( Renderer::draft( 0, $input + array( 'jan' => '4905524535999' ) ), false );
	$target = Products::write( 0, $input );
	expect_photo( Renderer::render( $target, array(), 0 ), true );
	$cross_store = array( 'name' => 'Yahoo / test', 'catalogTitle' => true, 'catalogProvider' => 'yahoo', 'yahooId' => 'test_variant', 'jan' => '4905524535815' );
	expect_photo( Renderer::draft( 0, $cross_store ), true );
	expect_photo( Renderer::draft( 0, array_replace( $cross_store, array( 'jan' => '1111111111111' ) ) ), false );
	wp_update_post( array( 'ID' => $donor, 'post_status' => 'private' ) );
	expect_photo( Renderer::render( $target, array(), 0 ), false );
	echo "PASS matching public product photo and name in draft and article, variant and private exclusions\n";
} finally {
	if ( is_int( $target ) && $target ) { wp_delete_post( $target, true ); }
	wp_delete_post( $donor, true );
	wp_delete_post( $photo, true );
}
