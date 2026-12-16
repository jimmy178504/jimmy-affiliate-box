<?php
namespace Jimmy\AffiliateBox;

defined( 'ABSPATH' ) || exit;

final class Plugin {
	public static function register(): void {
		add_action( 'init', array( Products::class, 'register' ) );
		add_action( 'init', array( Renderer::class, 'register' ) );
		add_action( 'admin_init', array( self::class, 'upgrade' ) );
		add_action( 'jab_retention', array( Analytics::class, 'purge' ) );
		Admin::register();
		add_action( 'init', array( Collection::class, 'register' ), 11 );
		Growth::register();
		Analytics::register();
		Migration::register();
		Catalog::register();
		OfferRefresh::register();
	}

	public static function activate( bool $network = false ): void {
		if ( $network ) {
			wp_die( esc_html__( 'サイトごとに有効化してください。', 'jimmy-affiliate-box' ) );
		}
		Products::grantCapabilities();
		self::upgrade();
		if ( ! wp_next_scheduled( 'jab_retention' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'jab_retention' );
		}
	}

	public static function upgrade(): void {
		OfferRefresh::schedule();
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( ! get_option( 'jab_earnings_schema' ) ) {
			Earnings::install();
		}
		if ( get_option( 'jab_schema' ) !== '3' ) {
			Analytics::install();
			Migration::install();
			add_option( 'jab_analytics_admin_excluded_at', time(), '', false );
			update_option( 'jab_schema', '3', false );
		} elseif ( ! get_option( 'jab_campaign_schema' ) ) {
			Analytics::install();
		}
	}

	public static function deactivate(): void {
		wp_clear_scheduled_hook( 'jab_retention' );
		wp_clear_scheduled_hook( 'jab_growth_scan' );
		wp_clear_scheduled_hook( 'jab_growth_step' );
		Catalog::unschedule();
		OfferRefresh::unschedule();
	}
}
