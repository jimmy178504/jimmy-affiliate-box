<?php
/** Import supported, intact Moshimo ad sources as reusable products. */

namespace Jimmy\AffiliateBox;

defined( 'ABSPATH' ) || exit;

final class MoshimoImport {
	public const SOURCE = '_jab_moshimo_source';
	public const MARKER = 'af.moshimo.com/af/c/click';

	public static function handle(): void {
		Admin::requireAdmin( 'jab_moshimo_import' );
		$name  = Model::text( wp_unslash( $_POST['product_name'] ?? '' ) );
		$store = sanitize_key( wp_unslash( $_POST['store'] ?? '' ) );
		$code  = wp_unslash( $_POST['ad_code'] ?? '' );
		$result = self::import( $name, $store, is_string( $code ) ? $code : '' );
		set_transient( 'jab_moshimo_import_' . get_current_user_id(), is_wp_error( $result ) ? $result->get_error_message() : $result, 90 );
		wp_safe_redirect( AdminUi::url( 'jab-migration', array( 'scope' => 'products' ) ) . '#jab-moshimo-import' );
		exit;
	}

	public static function import( string $name, string $store, string $code ): int|\WP_Error {
		if ( ! current_user_can( 'manage_options' ) || ! current_user_can( 'unfiltered_html' ) || ! current_user_can( 'publish_jab_products' ) ) {
			return new \WP_Error( 'jab_permission', __( '広告コードで商品を登録する権限がありません。', 'jimmy-affiliate-box' ) );
		}
		if ( ! $name || 'aliexpress' === $store || ! isset( Model::labels()[ $store ] ) ) {
			return new \WP_Error( 'jab_moshimo_input', __( '商品名と販売サイトを指定してください。', 'jimmy-affiliate-box' ) );
		}
		$hash = self::fingerprint( $code );
		if ( ! $hash ) {
			return new \WP_Error( 'jab_moshimo_code', __( '対応する公式テキスト広告・画像広告のソースを貼り付けてください。スクリプト付きのかんたんリンクは記事のカスタムHTMLで掲載できます。', 'jimmy-affiliate-box' ) );
		}
		$lock = DatabaseLock::acquire( 'moshimo:' . $hash );
		if ( ! $lock ) {
			return new \WP_Error( 'jab_moshimo_busy', __( '同じ広告の登録処理が実行中です。', 'jimmy-affiliate-box' ) );
		}
		try {
			$matches = self::ids( $hash );
			if ( $matches ) {
				if ( 1 === count( $matches ) && self::hasSnippet( Products::get( (int) $matches[0] ) ?? array(), $hash ) ) {
					return (int) $matches[0];
				}
				return new \WP_Error( 'jab_moshimo_conflict', __( '同じ広告の取込履歴があります。商品一覧・ゴミ箱で該当商品を確認してください。', 'jimmy-affiliate-box' ) );
			}
			$buttons = array_fill_keys( array_keys( Model::settings()['buttons'] ), array( 'enabled' => false ) );
			$buttons[ $store ] = array(
				'enabled'      => true,
				'mode'         => 'moshimo',
				'url'          => '',
				'affiliateUrl' => '',
				'permitted'    => false,
				'snippet'      => $code,
			);
			return Products::write( 0, array( 'name' => $name, 'buttons' => $buttons, 'design' => array( 'showPrice' => false ) ), 0, $hash );
		} finally {
			DatabaseLock::release( $lock );
		}
	}

	private static function hasSnippet( array $product, string $hash ): bool {
		foreach ( $product['buttons'] ?? array() as $button ) {
			if ( $hash === self::fingerprint( $button['snippet'] ?? '' ) ) {
				return true;
			}
		}
		return false;
	}

	public static function match( string $hash ): int {
		$ids = self::ids( $hash );
		if ( 1 !== count( $ids ) ) {
			return 0;
		}
		$id      = (int) $ids[0];
		$product = Products::get( $id );
		if ( ! $product ) {
			return 0;
		}
		$settings = Model::settings();
		$links    = array();
		foreach ( Model::mergeButtons( $settings['buttons'], $product['buttons'] ?? array() ) as $key => $button ) {
			if ( ! empty( $button['enabled'] ) ) {
				$link = Affiliate::link( $button, $key, $settings );
				if ( $link['html'] || $link['url'] ) {
					$links[] = $link;
				}
			}
		}
		return 1 === count( $links ) && $hash === self::fingerprint( $links[0]['html'] ) ? $id : 0;
	}

	private static function ids( string $hash ): array {
		return get_posts( array(
			'post_type'      => Products::TYPE,
			'post_status'    => array( 'publish', 'draft', 'private', 'pending', 'future', 'trash' ),
			'meta_key'       => self::SOURCE,
			'meta_value'     => $hash,
			'fields'         => 'ids',
			'posts_per_page' => 2,
		) );
	}

	public static function fingerprint( string $code ): string {
		if ( ! Affiliate::snippet( $code ) || ! Affiliate::adId( $code ) ) {
			return '';
		}
		$tags = new \WP_HTML_Tag_Processor( $code );
		if ( ! $tags->next_tag( 'A' ) || '/af/c/click' !== wp_parse_url( (string) $tags->get_attribute( 'href' ), PHP_URL_PATH ) ) {
			return '';
		}
		return hash( 'sha256', trim( str_replace( array( "\r\n", "\r" ), "\n", $code ) ) );
	}

	public static function panel(): void {
		$key    = 'jab_moshimo_import_' . get_current_user_id();
		$result = get_transient( $key );
		delete_transient( $key );
		?>
		<section class="jab-card" id="jab-moshimo-import">
			<h2><?php esc_html_e( 'もしもアフィリエイトから商品を取り込む', 'jimmy-affiliate-box' ); ?></h2>
			<p><?php esc_html_e( 'もしもの管理画面からコピーした公式テキスト広告・画像広告のソースを貼り付け、再利用できる商品として登録します。', 'jimmy-affiliate-box' ); ?></p>
			<?php if ( is_int( $result ) ) : ?>
				<p class="notice notice-success inline"><?php esc_html_e( 'この広告を商品一覧で使えるようにしました。', 'jimmy-affiliate-box' ); ?> <a href="<?php echo esc_url( get_edit_post_link( $result, 'raw' ) ); ?>"><?php esc_html_e( '商品を開く', 'jimmy-affiliate-box' ); ?></a></p>
			<?php elseif ( is_string( $result ) ) : ?>
				<p class="notice notice-error inline"><?php echo esc_html( $result ); ?></p>
			<?php endif; ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="jab_moshimo_import">
				<?php wp_nonce_field( 'jab_moshimo_import' ); ?>
				<div class="jab-control-row">
					<label class="jab-control"><?php esc_html_e( '商品名', 'jimmy-affiliate-box' ); ?><input name="product_name" type="text" maxlength="500" required></label>
					<label class="jab-control"><?php esc_html_e( '販売サイト', 'jimmy-affiliate-box' ); ?><select name="store" required>
						<option value=""><?php esc_html_e( '選択してください', 'jimmy-affiliate-box' ); ?></option>
						<?php foreach ( array_diff_key( Model::labels(), array( 'aliexpress' => true ) ) as $key => $label ) : ?>
							<option value="<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select></label>
				</div>
				<p><label class="jab-control"><?php esc_html_e( '公式広告HTML', 'jimmy-affiliate-box' ); ?><textarea class="large-text code" name="ad_code" rows="4" maxlength="8192" required></textarea></label></p>
				<button class="button button-primary" type="submit"><?php esc_html_e( 'もしもの広告を商品として登録', 'jimmy-affiliate-box' ); ?></button>
			</form>
		</section>
		<?php
	}
}
