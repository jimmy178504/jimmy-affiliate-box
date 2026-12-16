<?php
/** Verify signed inline reads without contacting a store. Disposable WordPress only. */
if ( 'cli' !== PHP_SAPI || empty( $argv[1] ) ) {
	exit( 1 );
}
define( 'DOING_AJAX', true );
require rtrim( $argv[1], '/' ) . '/wp-load.php';

use Jimmy\AffiliateBox\Catalog;
use Jimmy\AffiliateBox\Model;
use Jimmy\AffiliateBox\Search;

$previous = array();
foreach ( array( Search::OPTION, Model::SETTINGS, 'jab_catalog_watch_rakuten' ) as $name ) {
	$previous[ $name ] = get_option( $name );
}
$stop = static fn () => static function () {
	throw new RuntimeException( 'finished-json' );
};
add_filter( 'wp_die_ajax_handler', $stop );
$post_id = wp_insert_post( array( 'post_type' => 'post', 'post_title' => '商品番号の確認', 'post_status' => 'publish' ) );
$cache_key = '';
try {
	Search::save( 'rakuten', array( 'id' => 'test032', 'secret' => 'test032', 'enabled' => true, 'catalog' => true ) );
	update_option( Model::SETTINGS, Model::defaults() );
	$item = 'store:' . str_repeat( 'a', 122 );
	$cache_key = 'jab_catalog_' . md5( Search::catalogKey( 'rakuten' ) . '|' . $item );
	$now = time();
	$end = $now + 1800;
	Catalog::remember( 'rakuten', array( array(
		'key' => 'rakutenId', 'id' => $item, 'at' => $now, 'price' => '1,200円',
		'normalUrl' => 'https://item.rakuten.co.jp/store/test/', 'sale' => array( 'start' => $now - 900, 'end' => $end ),
	) ) );
	$key = "inline:$post_id:rakuten:$item";
	$sign = new ReflectionMethod( Catalog::class, 'signature' );
	$signature = $sign->invoke( null, array( 'article' => $post_id, 'rakutenId' => $item ), 'rakuten' );
	$read = static function ( array $items ): array {
		$_POST['items'] = wp_slash( wp_json_encode( $items ) );
		ob_start();
		try {
			Catalog::ajax();
		} catch ( RuntimeException $error ) {
			if ( 'finished-json' !== $error->getMessage() ) {
				throw $error;
			}
		} finally {
			$json = ob_get_clean();
			unset( $_POST['items'] );
		}
		return json_decode( $json, true, 512, JSON_THROW_ON_ERROR )['data'];
	};
	$data = $read( array( $key => $signature ) );
	$invalid = $read( array( $key => 'invalid', $key . 'x' => $signature ) );
	if ( '¥1,200' !== ( $data[ $key ]['displayAmount'] ?? '' ) || $end !== ( $data[ $key ]['refreshAt'] ?? 0 ) || $invalid ) {
		throw new RuntimeException( 'Invalid catalog response, refresh time or signature handling' );
	}
	echo "PASS 128-byte inline catalog ID resolves with signed price and sale refresh time, invalid references are rejected\n";
} finally {
	remove_filter( 'wp_die_ajax_handler', $stop );
	if ( $cache_key ) {
		delete_transient( $cache_key );
	}
	if ( $post_id ) {
		wp_delete_post( $post_id, true );
	}
	foreach ( $previous as $name => $value ) {
		false === $value ? delete_option( $name ) : update_option( $name, $value, false );
	}
}
