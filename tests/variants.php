<?php
/** Verify variation storage and card markup on a disposable WordPress installation. */
if ( 'cli' !== PHP_SAPI || empty( $argv[1] ) ) {
	exit( 1 );
}
require rtrim( $argv[1], '/' ) . '/wp-load.php';

use Jimmy\AffiliateBox\Products;
use Jimmy\AffiliateBox\Renderer;

function check_variant( bool $condition, string $label ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $label );
	}
	echo "PASS $label\n";
}

$admin = get_users( array( 'role' => 'administrator', 'number' => 1 ) );
wp_set_current_user( $admin[0]->ID );
$input = array(
	'name' => '商品の種類を検証するカード',
	'displayName' => '検証用タブレット',
	'catalogProvider' => 'amazon',
	'asin' => 'B0JAB31001',
	'variants' => array(
		array( 'asin' => 'B0JAB31001', 'attributes' => array( 'color' => 'ブラック', 'capacity' => '128GB' ) ),
		array( 'asin' => 'B0JAB31002', 'attributes' => array( 'color' => 'モーブグレー', 'capacity' => '256GB' ) ),
		array( 'asin' => 'B0JAB31003', 'attributes' => array( 'color' => 'マットパール', 'capacity' => '256GB' ) ),
	),
	'variantSwatches' => array( 'モーブグレー' => '#857085', 'ブラック' => '#abc;<b>', '商品にない色' => '#f8f8f8', 'マットパール' => array() ),
	'buttons' => array( 'amazon' => array( 'url' => 'https://www.amazon.co.jp/dp/B0JAB31001', 'mode' => 'normal' ) ),
);
$saved = Products::articleCard( $input );
check_variant( array( 'モーブグレー' => '#857085' ) === $saved['variantSwatches'], 'saved metadata contains only valid swatches for existing colors' );
check_variant( empty( Products::articleCard( $input + array( 'manual' => true ) )['variantSwatches'] ), 'manual products have no swatch metadata' );
foreach ( array( 'dot', 'name', 'both' ) as $mode ) {
	$destinations = $image = array();
	$html = Renderer::draft( 0, $input + array( 'colorFormat' => $mode ), array(), $destinations, $image );
	check_variant( is_string( $html ), "$mode preview returns HTML" );
	$doc = new DOMDocument();
	$doc->loadHTML( '<?xml encoding="UTF-8">' . $html, LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET );
	$xpath = new DOMXPath( $doc );
	$slot = $xpath->query( '//*[@data-jab-variant-panel]//*[contains(@class,"jab-body")]/*[@data-jab-variant-slot and preceding-sibling::*[@class="jab-product-summary"]]' );
	check_variant( 1 === $slot->length, "$mode renders a single active slot after the product title" );
	$label = '//label[input[@value="モーブグレー"]]';
	check_variant( ( 'name' === $mode ? 0 : 1 ) === $xpath->query( $label . '//i[@style="background:#857085"]' )->length, "$mode controls whether the custom swatch appears" );
	check_variant( ( 'dot' === $mode ? 0 : 1 ) === $xpath->query( $label . '/span/span[text()="モーブグレー"]' )->length, "$mode controls whether the known color name appears" );
	check_variant( 1 === $xpath->query( '//label[input[@value="マットパール"]]/span/span[text()="マットパール"]' )->length, "$mode keeps unknown colors identifiable" );
	check_variant( 3 === $xpath->query( '//a[contains(@class,"jab-button") and @data-jab-store="amazon" and @target="_blank"]' )->length, "$mode opens the links for each combination in a new tab" );
}
