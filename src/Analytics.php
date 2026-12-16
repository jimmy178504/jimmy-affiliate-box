<?php
namespace Jimmy\AffiliateBox;

defined( 'ABSPATH' ) || exit;

final class Analytics {
	private const TYPES   = array( 'impression', 'click', 'coupon_view', 'copy', 'after_copy', 'review' );
	private const DEVICES = array( 'desktop', 'tablet', 'mobile' );
	private const SOURCES = array( 'direct', 'internal', 'search', 'social', 'referral' );

	public static function register(): void {
		add_action( 'wp_ajax_jab_event', array( self::class, 'receive' ) );
		add_action( 'wp_ajax_nopriv_jab_event', array( self::class, 'receive' ) );
		add_filter( 'the_content', array( self::class, 'deduplicate' ), 99 );
		add_action( 'admin_post_jab_report', array( self::class, 'export' ) );
		add_action(
			'admin_init',
			static function (): void {
				wp_add_privacy_policy_content( 'Affiliate Box', esc_html__( '計測を有効化した場合、商品枠の閲覧、クリック、クーポンのコピーを集計します。記事ID、商品ID、設置ID、画面幅の区分、流入種別、タブ内の一時識別子を保存します。A/Bテストでは表示したデザイン名を集計し、同じデザインで表示するためにブラウザに割り当て先のみを保存します。IPアドレス、参照元URL、クーポンコードは記録しません。', 'jimmy-affiliate-box' ) );
			}
		);
	}

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'jab_events';
	}

	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table = self::table();
		dbDelta(
			"CREATE TABLE $table (
event_id char(36) NOT NULL,
occurred_utc datetime NOT NULL,
article_id bigint unsigned NOT NULL,
product_id bigint unsigned NOT NULL,
placement varchar(80) NOT NULL,
variant char(20) NOT NULL,
page_view char(36) NOT NULL,
session_hash char(32) NOT NULL,
event_type varchar(16) NOT NULL,
store_key varchar(32) NOT NULL,
device varchar(8) NOT NULL,
source varchar(8) NOT NULL,
review_target bigint unsigned NOT NULL DEFAULT 0,
campaign varchar(12) NOT NULL DEFAULT '',
PRIMARY KEY  (event_id),
KEY occurred_utc (occurred_utc),
KEY article_placement (article_id,placement,occurred_utc),
KEY session_hash (session_hash,occurred_utc),
KEY view_click (page_view,article_id,product_id,placement,event_type,occurred_utc)
) " . $wpdb->get_charset_collate() . ';'
		);
		if ( $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM %i LIKE 'campaign'", $table ) ) ) {
			update_option( 'jab_campaign_schema', '1', false );
		}
	}

	public static function purge(): void {
		global $wpdb;
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS * (int) Model::settings()['retention'] );
		for ( $batch = 0; $batch < 20; ++$batch ) {
			if ( 5000 !== $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE occurred_utc < %s LIMIT 5000', self::table(), $cutoff ) ) ) {
				break;
			}
		}
	}

	public static function compatibility(): string {
		if ( has_filter( PvBridge::FILTER ) ) {
			return 'Jimmy PV Monitorの集計連携 v1 を検出。商品クリックと訪問終了を分けて表示します。';
		}
		if ( ! did_action( 'jimmy_pv_loaded' ) ) {
			return __( 'Jimmy PV Monitor未稼働。独立計測が利用できます。', 'jimmy-affiliate-box' );
		}
		if ( ! PvBridge::known() ) {
			return __( 'Jimmy PV Monitorの未検証版。既存の計測マーカーを優先します。', 'jimmy-affiliate-box' );
		}
		return did_action( 'jimmy_pv_pro_loaded' )
			? __( 'FreeとProを検出。商品クリックとProの訪問終了イベントを別々に集計します。訪問IDの統合は未対応です。', 'jimmy-affiliate-box' )
			: sprintf( __( 'Free %sを検出。商品クリックの計測を有効にすると、商品ボタンをAffiliate Boxが担当します。', 'jimmy-affiliate-box' ), JIMMY_PV_VERSION );
	}

	private static function knownFree(): bool {
		return did_action( 'jimmy_pv_loaded' ) && defined( 'JIMMY_PV_VERSION' ) && '0.5.34' === JIMMY_PV_VERSION
			&& defined( 'JIMMY_PV_API_VERSION' ) && 1 === JIMMY_PV_API_VERSION;
	}

	public static function deduplicate( string $content ): string {
		if ( ! self::knownFree() || ! str_contains( $content, 'jab-shell' ) ) {
			return $content;
		}
		$take_clicks = Model::settings()['tracking'] && str_contains( $content, 'data-jab-token=' );
		$tags        = new \WP_HTML_Tag_Processor( $content );
		$ad          = false;
		while ( $tags->next_tag() ) {
			if ( $tags->has_class( 'jab-ad' ) && 'SPAN' === $tags->get_tag() ) {
				$ad = true;
				continue;
			}
			if ( 'A' !== $tags->get_tag() ) {
				$ad = false;
				continue;
			}
			$store = $tags->get_attribute( 'data-jab-store' );
			if ( $ad || ( $take_clicks && is_string( $store ) && 'review' !== $store ) ) {
				$tags->remove_attribute( 'data-jimmy-pv-link-id' );
				$tags->remove_attribute( 'data-jimmy-pv-track-click' );
			}
			$ad = false;
		}
		return $tags->get_updated_html();
	}

	public static function attributes( int $article, int $product, string $placement, string $variant, array $stores, bool $box, int $review_target = 0 ): string {
		if ( is_admin() || ! $article || ! is_singular() || is_preview() || is_feed() || ! Model::settings()['tracking']
			|| 'publish' !== get_post_status( $article ) || post_password_required( $article )
			|| ! apply_filters( 'jab_tracking_allowed_v1', true, $article ) ) {
			return '';
		}
		// If consent was requested, a Pro upgrade must never silently opt the visitor in.
		$pro_consent = Model::settings()['followPvConsent'] && did_action( 'jimmy_pv_pro_loaded' );
		$body        = wp_json_encode( array( $article, $product, $placement, $variant, $stores, $box, $review_target ) );
		$code        = rtrim( strtr( base64_encode( $body ), '+/', '-_' ), '=' );
		$token       = $code . '.' . hash_hmac( 'sha256', $code, wp_salt( 'auth' ) );
		return sprintf( 'data-jab-token="%s" data-jab-endpoint="%s" data-jab-kind="%s"%s', esc_attr( $token ), esc_url( admin_url( 'admin-ajax.php', 'relative' ) ), $box ? 'box' : 'ticket', $pro_consent ? ' data-jab-pv-consent="1"' : '' );
	}

	private static function origin( string $url ): string {
		$parts = wp_parse_url( $url );
		return isset( $parts['scheme'], $parts['host'] ) ? $parts['scheme'] . '://' . $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' ) : '';
	}

	public static function receive(): void {
		global $wpdb;
		$site   = self::origin( home_url() );
		$origin = sanitize_text_field( wp_unslash( $_SERVER['HTTP_ORIGIN'] ?? '' ) );
		$ref    = sanitize_text_field( wp_unslash( $_SERVER['HTTP_REFERER'] ?? '' ) );
		if ( 'post' !== sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? '' ) ) || ! Model::settings()['tracking']
			|| ( $origin ? $site !== $origin : $site !== self::origin( $ref ) ) ) {
			wp_send_json_error( null, 403 );
		}
		$raw     = wp_unslash( $_POST['payload'] ?? '' );
		$request = is_string( $raw ) && strlen( $raw ) <= 3500 ? json_decode( $raw, true ) : null;
		if ( ! is_array( $request ) ) {
			wp_send_json_error( null, 400 );
		}
		$token = $request['token'] ?? '';
		$parts = is_string( $token ) ? explode( '.', $token, 2 ) : array();
		if ( count( $parts ) !== 2 || ! hash_equals( hash_hmac( 'sha256', $parts[0], wp_salt( 'auth' ) ), $parts[1] ) ) {
			wp_send_json_error( null, 403 );
		}
		$context = json_decode( (string) base64_decode( strtr( $parts[0], '-_', '+/' ), true ), true );
		if ( ! is_array( $context ) || ! in_array( count( $context ), array( 6, 7 ), true ) ) {
			wp_send_json_error( null, 400 );
		}
		list( $article, $product, $placement, $variant, $stores, $box ) = $context;
		$review_target = (int) ( $context[6] ?? 0 );
		if ( 'publish' !== get_post_status( $article ) || post_password_required( $article ) || ( $product && ! Products::get( $product ) )
			|| ! apply_filters( 'jab_tracking_allowed_v1', true, $article ) ) {
			wp_send_json_error( null, 403 );
		}
		$type   = $request['type'] ?? '';
		$store  = $request['store'] ?? '';
		$device = $request['device'] ?? '';
		$source = $request['source'] ?? '';
		if ( ! in_array( $type, self::TYPES, true ) || ! in_array( $device, self::DEVICES, true ) || ! in_array( $source, self::SOURCES, true )
			|| ! is_string( $store ) || ( 'impression' === $type ? ! $box || '' !== $store : ! in_array( $store, $stores, true ) )
			|| ( in_array( $type, array( 'coupon_view', 'copy' ), true ) && ! in_array( $store, array( 'coupon', 'sale' ), true ) )
			|| ( 'review' === $type && 'review' !== $store ) ) {
			wp_send_json_error( null, 400 );
		}
		foreach ( array( 'id', 'view', 'session' ) as $field ) {
			if ( ! isset( $request[ $field ] ) || ! is_string( $request[ $field ] ) || ! wp_is_uuid( $request[ $field ] ) ) {
				wp_send_json_error( null, 400 );
			}
		}
		// Check the request's authenticated user because article HTML can be shared through a page cache.
		if ( current_user_can( 'manage_options' ) ) {
			wp_send_json_success();
		}
		if ( 'jab-ab' === $variant || str_starts_with( $variant, 'jab-x-' ) ) {
			$design = $request['design'] ?? '';
			if ( ! in_array( $design, array( 'standard', 'flyer' ), true ) ) {
				wp_send_json_error( null, 400 );
			}
			$variant .= 'jab-ab' === $variant ? '-' . $design : ( 'standard' === $design ? '-a' : '-b' );
		}
		// Limit by a short-lived keyed hash. Do not store an IP or include it in reports.
		$rate_id  = 'jab_rate_' . substr( hash_hmac( 'sha256', sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ?? '' ) ), wp_salt( 'nonce' ) ), 0, 18 ) . '_' . floor( time() / 60 );
		$requests = (int) get_transient( $rate_id );
		if ( $requests >= 180 ) {
			wp_send_json_error( null, 429 );
		}
		set_transient( $rate_id, $requests + 1, MINUTE_IN_SECONDS );
		$event_id = $request['id'];
		if ( in_array( $type, array( 'impression', 'coupon_view' ), true ) ) {
			$event_id = substr( hash( 'sha256', implode( '|', array( $article, $placement, $request['view'], $type, $store ) ) ), 0, 36 );
		}
		$session = substr( hash_hmac( 'sha256', $request['session'], wp_salt( 'auth' ) ), 0, 32 );
		$campaign = $request['campaign'] ?? '';
		$extra = '';
		$value = '';
		if ( 'impression' === $type && get_option( 'jab_campaign_schema' ) && in_array( $campaign, array( 'standard', 'sale', 'coupon', 'both' ), true ) ) {
			$extra = ',campaign';
			$value = $wpdb->prepare( ',%s', $campaign );
		}
		$written = $wpdb->query(
			$wpdb->prepare(
				"INSERT INTO %i (event_id,occurred_utc,article_id,product_id,placement,variant,page_view,session_hash,event_type,store_key,device,source,review_target$extra) VALUES (%s,%s,%d,%d,%s,%s,%s,%s,%s,%s,%s,%s,%d$value) ON DUPLICATE KEY UPDATE event_id = event_id",
				self::table(),
				$event_id,
				gmdate( 'Y-m-d H:i:s' ),
				$article,
				$product,
				$placement,
				$variant,
				$request['view'],
				$session,
				$type,
				$store,
				$device,
				$source,
				'review' === $type ? $review_target : 0
			)
		);
		if ( false === $written ) {
			wp_send_json_error( null, 503 );
		}
		wp_send_json_success();
	}

	public static function reviewTarget( string $url ): int {
		static $resolved = array();
		if ( ! $url || self::origin( $url ) !== self::origin( home_url() ) ) {
			return 0;
		}
		return $resolved[ $url ] ??= url_to_postid( $url );
	}

	public static function page(): void {
		Reports::page();
	}

	public static function export(): void {
		Reports::export();
	}
}
