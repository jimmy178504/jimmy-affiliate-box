<?php
/**
 * Plugin Name: Affiliate Box
 * Description: 商品リンク、クーポン、購入導線の計測を管理します。
 * Version: 0.1.35
 * Requires at least: 6.7
 * Requires PHP: 8.3
 * Text Domain: jimmy-affiliate-box
 * License: GPL-2.0-or-later
 */

defined( 'ABSPATH' ) || exit;

define( 'JAB_VERSION', '0.1.35' );
define( 'JAB_DIR', __DIR__ . '/' );
define( 'JAB_URL', plugin_dir_url( __FILE__ ) );

spl_autoload_register(
	static function ( string $class ): void {
		$prefix = 'Jimmy\\AffiliateBox\\';
		if ( str_starts_with( $class, $prefix ) ) {
			$name = substr( $class, strlen( $prefix ) );
			if ( preg_match( '/^[A-Z][A-Za-z]+$/D', $name ) && is_file( JAB_DIR . "src/$name.php" ) ) {
				require JAB_DIR . "src/$name.php";
			}
		}
	}
);

register_activation_hook( __FILE__, array( Jimmy\AffiliateBox\Plugin::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( Jimmy\AffiliateBox\Plugin::class, 'deactivate' ) );
add_action( 'plugins_loaded', array( Jimmy\AffiliateBox\Plugin::class, 'register' ) );
