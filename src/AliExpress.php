<?php
namespace Jimmy\AffiliateBox;

defined( 'ABSPATH' ) || exit;

final class AliExpress {
	public const OPTION = 'jab_aliexpress_credentials';
	public const PORTALS = 'https://portals.aliexpress.com/';
	private const API = 'https://api-sg.aliexpress.com/sync';
	private const METHOD = 'aliexpress.affiliate.link.generate';

	public static function url( array $args = array() ): string {
		return AdminUi::url( 'jab-settings', array( 'affiliate' => 'aliexpress' ) + $args );
	}

	private static function credentials(): array {
		return (array) get_option( self::OPTION, array() );
	}

	public static function configured(): bool {
		$saved = self::credentials();
		return ! empty( $saved['app_key'] ) && ! empty( $saved['secret'] ) && ! empty( $saved['tracking_id'] );
	}

	public static function catalogKey(): string {
		return self::configured() ? wp_hash( serialize( self::credentials() ) ) : '';
	}

	public static function itemId( mixed $url ): string {
		$path = wp_parse_url( self::productUrl( $url ), PHP_URL_PATH );
		return preg_match( '~^/item/([0-9]{5,24})\.html$~D', (string) $path, $match ) ? $match[1] : '';
	}

	public static function productUrl( mixed $value ): string {
		$url = Model::url( $value );
		$parts = wp_parse_url( $url );
		if ( ! $url || 'https' !== strtolower( $parts['scheme'] ?? '' ) || isset( $parts['port'] )
			|| ! in_array( strtolower( $parts['host'] ?? '' ), array( 'www.aliexpress.com', 'aliexpress.com', 'ja.aliexpress.com', 'm.aliexpress.com' ), true )
			|| ! preg_match( '~^/(?:item|i)/([0-9]{5,24})\.html/?$~D', $parts['path'] ?? '', $matches ) ) {
			return '';
		}
		parse_str( $parts['query'] ?? '', $query );
		$sku = $query['sku_id'] ?? '';
		return 'https://www.aliexpress.com/item/' . $matches[1] . '.html'
			. ( is_string( $sku ) && preg_match( '/^[0-9]{1,24}$/D', $sku ) ? '?sku_id=' . $sku : '' );
	}

	public static function promotionUrl( mixed $value ): string {
		$url = Model::url( $value );
		$parts = wp_parse_url( $url );
		if ( 's.click.aliexpress.com' !== strtolower( $parts['host'] ?? '' ) || isset( $parts['port'] ) || isset( $parts['fragment'] )
			|| ! preg_match( '~^/e/[A-Za-z0-9_-]+/?$~D', $parts['path'] ?? '' ) ) {
			return '';
		}
		// The API reference also shows HTTP links. The official short-link host serves HTTPS.
		return preg_replace( '/^http:/i', 'https:', $url ) ?? '';
	}

	public static function registerLink( mixed $product, mixed $promotion ): array|\WP_Error {
		$product = self::productUrl( $product );
		$promotion = self::promotionUrl( $promotion );
		if ( ! $product ) {
			return new \WP_Error( 'jab_ali_product', __( 'AliExpressの商品ページを開き、アドレス欄のURLを貼り付けてください。', 'jimmy-affiliate-box' ) );
		}
		if ( ! $promotion ) {
			return new \WP_Error( 'jab_ali_promotion', __( 'AliExpress Portalsが発行した s.click.aliexpress.com の広告URLを貼り付けてください。', 'jimmy-affiliate-box' ) );
		}
		return array( 'url' => $product, 'affiliateUrl' => $promotion );
	}

	public static function generate( mixed $input, bool $test = false ): array|\WP_Error {
		$product = self::productUrl( $input );
		if ( ! $product ) {
			return new \WP_Error( 'jab_ali_product', __( 'AliExpressの商品ページを開き、アドレス欄のURLを貼り付けてください。', 'jimmy-affiliate-box' ) );
		}
		if ( ! self::configured() ) {
			return new \WP_Error( 'jab_ali_api', __( 'AliExpressのAPI設定を保存してください。Portalsで発行したリンクも使えます。', 'jimmy-affiliate-box' ) );
		}
		$saved = self::credentials();
		$cache = 'jab_ali_' . hash_hmac( 'sha256', $saved['app_key'] . '|' . $saved['tracking_id'] . '|' . $product, $saved['secret'] );
		$cached = $test ? false : get_transient( $cache );
		if ( is_string( $cached ) && self::promotionUrl( $cached ) ) {
			return self::registerLink( $product, $cached );
		}
		$limit = 'jab_ali_wait_' . get_current_user_id();
		if ( get_transient( $limit ) ) {
			return new \WP_Error( 'jab_ali_limit', __( '少し待ってから、もう一度お試しください。', 'jimmy-affiliate-box' ) );
		}
		set_transient( $limit, 1, 4 );
		$result = self::request( self::METHOD, array(
			'promotion_link_type' => '0',
			'source_values'       => $product,
		), $saved, __( 'AliExpressで広告リンクを発行できませんでした。APIの利用権限、App Key、App Secret、Tracking IDを確認してください。', 'jimmy-affiliate-box' ) );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$links = $result['promotion_links']['promotion_link'] ?? array();
		$tracking_id = $result['tracking_id'] ?? $saved['tracking_id'];
		if ( $saved['tracking_id'] === $tracking_id && is_array( $links ) ) {
			foreach ( $links as $link ) {
				if ( $product === self::productUrl( $link['source_value'] ?? '' ) && ( $promotion = self::promotionUrl( $link['promotion_link'] ?? '' ) ) ) {
					set_transient( $cache, $promotion, 10 * MINUTE_IN_SECONDS );
					return self::registerLink( $product, $promotion );
				}
			}
		}
		return new \WP_Error( 'jab_ali_no_link', __( 'この商品の広告URLを受け取れませんでした。Portalsでリンクを発行できるか確認してください。', 'jimmy-affiliate-box' ) );
	}

	public static function products( string $query, bool $exact ): array|\WP_Error {
		if ( $exact && ! preg_match( '/^[0-9]{5,24}$/D', $query ) ) {
			return array();
		}
		$method = $exact ? 'aliexpress.affiliate.productdetail.get' : 'aliexpress.affiliate.product.query';
		$parameters = $exact
			? array( 'product_ids' => $query, 'country' => 'JP' )
			: array( 'keywords' => $query, 'ship_to_country' => 'JP', 'page_no' => '1', 'page_size' => '10' );
		$result = self::request( $method, $parameters + array( 'target_currency' => 'JPY', 'target_language' => 'JA' ), self::credentials(),
			__( 'AliExpressの商品情報を取得できませんでした。アプリに商品検索の利用権限があるか、API設定を確認してください。', 'jimmy-affiliate-box' ) );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$rows = array();
		foreach ( array_slice( (array) ( $result['products']['product'] ?? array() ), 0, 10 ) as $product ) {
			$id = $product['product_id'] ?? '';
			$id = is_int( $id ) || is_string( $id ) ? (string) $id : '';
			$url = self::productUrl( $product['product_detail_url'] ?? '' );
			$name = Model::text( $product['product_title'] ?? '' );
			$promotion = self::promotionUrl( $product['promotion_link'] ?? '' );
			if ( ! $name || ! $promotion || ! $id || $id !== self::itemId( $url ) || ( $exact && $id !== $query ) ) {
				continue;
			}
			$rows[ $id ] = array(
				'key' => 'aliexpressId', 'id' => $id, 'name' => $name, 'normalUrl' => $url, 'affiliateUrl' => $promotion,
				'image' => Search::thumbnail( array( $product['product_main_image_url'] ?? '' ), 'alicdn.com' ),
			) + Catalog::offer( 'aliexpressId', $product );
		}
		return array_values( $rows );
	}

	private static function request( string $method, array $parameters, array $saved, string $message_on_error ): array|\WP_Error {
		$parameters += array(
			'app_key' => $saved['app_key'], 'format' => 'json', 'method' => $method, 'sign_method' => 'sha256',
			'timestamp' => (string) (int) floor( microtime( true ) * 1000 ), 'tracking_id' => $saved['tracking_id'],
		);
		ksort( $parameters, SORT_STRING );
		$message = '';
		foreach ( $parameters as $key => $value ) {
			$message .= $key . $value;
		}
		$parameters['sign'] = strtoupper( hash_hmac( 'sha256', $message, $saved['secret'] ) );
		$response = wp_safe_remote_post(
			self::API,
			array(
				'headers' => array( 'Accept' => 'application/json', 'Content-Type' => 'application/x-www-form-urlencoded; charset=UTF-8' ),
				'body' => http_build_query( $parameters, '', '&', PHP_QUERY_RFC3986 ),
				'redirection' => 0,
				'timeout' => 8,
				'limit_response_size' => self::METHOD === $method ? 65536 : 262144,
			)
		);
		$status = (int) wp_remote_retrieve_response_code( $response );
		if ( 429 === $status ) {
			return new \WP_Error( 'jab_ali_limit', __( 'AliExpressのリクエスト上限に達しました。時間をおいてお試しください。', 'jimmy-affiliate-box' ), 429 );
		}
		if ( ! $status || $status >= 500 ) {
			return new \WP_Error( 'jab_ali_api', __( 'AliExpressに接続できませんでした。時間をおいてお試しください。', 'jimmy-affiliate-box' ) );
		}
		$data = json_decode( wp_remote_retrieve_body( $response ), true, 512, JSON_BIGINT_AS_STRING );
		$result = $data[ str_replace( '.', '_', $method ) . '_response' ]['resp_result'] ?? array();
		if ( 200 !== $status || isset( $data['error_response'] ) || isset( $data['code'] ) || 200 !== (int) ( $result['resp_code'] ?? 0 ) ) {
			return new \WP_Error( 'jab_ali_api', $message_on_error );
		}
		return (array) ( $result['result'] ?? array() );
	}

	public static function save(): void {
		Admin::requireAdmin( 'jab_save_aliexpress' );
		if ( isset( $_POST['clear'] ) && '1' === $_POST['clear'] ) {
			delete_option( self::OPTION );
			$result = 'cleared';
		} else {
			$input = (array) wp_unslash( $_POST['jab_ali'] ?? array() );
			$stored = self::credentials();
			$values = array();
			foreach ( array( 'app_key', 'secret', 'tracking_id' ) as $name ) {
				$values[ $name ] = is_string( $input[ $name ] ?? '' ) ? trim( $input[ $name ] ?? '' ) : '';
			}
			if ( '' === $values['secret'] && $values['app_key'] === ( $stored['app_key'] ?? '' ) ) {
				$values['secret'] = $stored['secret'] ?? '';
			}
			$result = 'saved';
			foreach ( $values as $value ) {
				if ( ! preg_match( '/^[\x21-\x7e]{1,128}$/D', $value ) ) {
					$result = 'invalid';
					break;
				}
			}
			if ( 'saved' === $result ) {
				update_option( self::OPTION, $values, false );
			}
		}
		wp_safe_redirect( self::url( array( 'jab_ali_status' => $result ) ) );
		exit;
	}

	public static function page(): void {
		$saved = self::credentials();
		$messages = array(
			'saved'   => __( 'API設定を保存しました。商品検索と広告リンクの発行を確認できます。', 'jimmy-affiliate-box' ),
			'cleared' => __( 'API設定を削除しました。登録済みの広告リンクは引き続き使えます。', 'jimmy-affiliate-box' ),
			'invalid' => __( 'App Key、App Secret、Tracking IDを確認してください。App Keyを変更するときは新しいApp Secretも必要です。', 'jimmy-affiliate-box' ),
		);
		$status = sanitize_key( wp_unslash( $_GET['jab_ali_status'] ?? '' ) );
		?>
		<div class="wrap jab-workspace jab-setting-page">
			<?php AdminUi::heading( 'jab-settings', __( 'アフィリエイト設定', 'jimmy-affiliate-box' ) ); ?>
			<?php self::tabs( true ); ?>
			<?php if ( isset( $messages[ $status ] ) ) : ?>
				<div class="notice <?php echo 'invalid' === $status ? 'notice-error' : 'notice-success'; ?> inline"><p><?php echo esc_html( $messages[ $status ] ); ?></p></div>
			<?php endif; ?>
			<div class="jab-api-columns">
				<section class="jab-card">
					<h2><?php esc_html_e( 'AliExpressのAPI設定', 'jimmy-affiliate-box' ); ?></h2>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="jab_save_aliexpress">
						<?php wp_nonce_field( 'jab_save_aliexpress' ); ?>
						<div class="jab-ali-inputs">
							<label class="jab-control">App Key <input type="text" name="jab_ali[app_key]" value="<?php echo esc_attr( $saved['app_key'] ?? '' ); ?>" maxlength="128" autocomplete="off" spellcheck="false" required></label>
							<label class="jab-control">App Secret <input type="password" name="jab_ali[secret]" maxlength="128" autocomplete="new-password" <?php if ( empty( $saved['secret'] ) ) : ?>required<?php endif; ?>><?php if ( ! empty( $saved['secret'] ) ) : ?><small><?php esc_html_e( '保存済み。同じキーを使う場合は空欄で構いません。', 'jimmy-affiliate-box' ); ?></small><?php endif; ?></label>
							<label class="jab-control">Tracking ID <input type="text" name="jab_ali[tracking_id]" value="<?php echo esc_attr( $saved['tracking_id'] ?? '' ); ?>" maxlength="128" autocomplete="off" spellcheck="false" required></label>
						</div>
						<p><button class="button button-primary" type="submit"><?php esc_html_e( 'API設定を保存', 'jimmy-affiliate-box' ); ?></button>
						<?php if ( $saved ) : ?><button class="button" type="submit" name="clear" value="1" formnovalidate><?php esc_html_e( 'API設定を削除', 'jimmy-affiliate-box' ); ?></button><?php endif; ?></p>
					</form>
				</section>
				<section class="jab-card">
					<h2><?php esc_html_e( '設定方法', 'jimmy-affiliate-box' ); ?></h2>
					<ol class="jab-setup-guide">
						<li><a href="<?php echo esc_url( self::PORTALS ); ?>" target="_blank" rel="noopener noreferrer">AliExpress Portals</a><?php esc_html_e( 'でアフィリエイトプログラムに参加し、Tracking IDを確認します。', 'jimmy-affiliate-box' ); ?></li>
						<li><a href="https://openservice.aliexpress.com/" target="_blank" rel="noopener noreferrer">AliExpress Open Platform</a><?php esc_html_e( 'でAffiliate APIの利用権限を取得し、アプリのApp KeyとApp Secretを確認します。', 'jimmy-affiliate-box' ); ?></li>
						<li><?php esc_html_e( '3項目を保存したあと、商品を検索できるか、商品ページのURLで広告リンクを発行できるか確認します。', 'jimmy-affiliate-box' ); ?></li>
					</ol>
					<p><?php esc_html_e( 'APIを利用できない場合は、Portalsで作った広告リンクを商品編集画面に登録できます。', 'jimmy-affiliate-box' ); ?></p>
				</section>
			</div>
			<?php if ( self::configured() ) : ?>
				<section class="jab-card jab-ali-connection" data-jab-test-aliexpress data-test="search">
					<h2><?php esc_html_e( '商品検索を確認', 'jimmy-affiliate-box' ); ?></h2>
					<label class="jab-control"><?php esc_html_e( '検索キーワード', 'jimmy-affiliate-box' ); ?><input type="search" maxlength="150" placeholder="USB-C"></label>
					<p><button type="button" class="button"><?php esc_html_e( '商品を検索して確認', 'jimmy-affiliate-box' ); ?></button></p>
					<p role="status"></p>
				</section>
				<section class="jab-card jab-ali-connection" data-jab-test-aliexpress>
					<h2><?php esc_html_e( '接続を確認', 'jimmy-affiliate-box' ); ?></h2>
					<label class="jab-control"><?php esc_html_e( 'AliExpressの商品ページのURL', 'jimmy-affiliate-box' ); ?><input type="url" maxlength="4096" placeholder="https://www.aliexpress.com/item/…"></label>
					<p><button type="button" class="button"><?php esc_html_e( '広告リンクを発行して確認', 'jimmy-affiliate-box' ); ?></button></p>
					<p role="status"></p>
				</section>
			<?php endif; ?>
		</div>
		<?php
	}

	public static function tabs( bool $active ): void {
		?>
		<nav class="nav-tab-wrapper jab-ali-tabs" aria-label="<?php esc_attr_e( 'アフィリエイト設定', 'jimmy-affiliate-box' ); ?>">
			<a href="<?php echo esc_url( AdminUi::url( 'jab-settings' ) . '#jab-affiliate' ); ?>" class="nav-tab<?php echo $active ? '' : ' nav-tab-active'; ?>"<?php if ( ! $active ) : ?> aria-current="true"<?php endif; ?>><?php esc_html_e( 'もしもアフィリエイト', 'jimmy-affiliate-box' ); ?></a>
			<a href="<?php echo esc_url( self::url() ); ?>" class="nav-tab<?php echo $active ? ' nav-tab-active' : ''; ?>"<?php if ( $active ) : ?> aria-current="page"<?php endif; ?>>AliExpress</a>
		</nav>
		<?php
	}
}
