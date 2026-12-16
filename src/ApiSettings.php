<?php
namespace Jimmy\AffiliateBox;

defined( 'ABSPATH' ) || exit;

final class ApiSettings {
	public static function url( string $provider = '' ): string {
		return AdminUi::url( 'jab-search-api', $provider ? array( 'store' => $provider ) : array() );
	}

	public static function save(): void {
		Admin::requireAdmin( 'jab_save_api' );
		$provider = sanitize_key( wp_unslash( $_POST['provider'] ?? '' ) );
		$entry    = (array) wp_unslash( $_POST['credentials'] ?? array() );
		$lock     = DatabaseLock::acquire( 'search-api-settings' );
		if ( ! $lock ) {
			wp_safe_redirect( add_query_arg( 'api-notice', 'busy', self::url( $provider ) ) );
			exit;
		}
		try {
			$saved = Search::save( $provider, $entry );
		} finally {
			DatabaseLock::release( $lock );
		}
		wp_safe_redirect( add_query_arg( 'api-notice', $saved ? 'saved' : 'invalid', self::url( $provider ) ) );
		exit;
	}

	private static function guide( string $provider ): array {
		return match ( $provider ) {
			'amazon' => array(
				'api'    => 'Creators API 3.3',
				'url'    => 'https://affiliate.amazon.co.jp/creatorsapi/docs/en-us/onboarding/register-for-creators-api',
				'link'   => __( 'Amazonの公式登録手順を開く', 'jimmy-affiliate-box' ),
				'steps'  => array(
					__( '日本のAmazonアソシエイト・セントラルに、承認済みアカウントの所有者としてログインします。', 'jimmy-affiliate-box' ),
					__( '「ツール」から「Creators API」を開き、アプリを作成して認証情報を追加します。日本向けのバージョン3.3を使用してください。', 'jimmy-affiliate-box' ),
					__( '発行された認証情報IDとシークレット、日本のアソシエイトのトラッキングIDを入力します。', 'jimmy-affiliate-box' ),
				),
				'fields' => array(
					'id'      => array( __( '認証情報ID', 'jimmy-affiliate-box' ), 'Credential ID / Client ID' ),
					'secret'  => array( __( 'シークレット', 'jimmy-affiliate-box' ), 'Credential Secret / Client Secret' ),
					'partner' => array( __( 'トラッキングID', 'jimmy-affiliate-box' ), 'Partner Tag' ),
				),
				'note'   => __( 'Creators APIの利用資格はAmazonアソシエイト側で確認してください。もしもアフィリエイトのIDは広告設定で使用します。', 'jimmy-affiliate-box' ),
			),
			'rakuten' => array(
				'api'    => __( '楽天ウェブサービス', 'jimmy-affiliate-box' ),
				'url'    => 'https://webservice.rakuten.co.jp/',
				'link'   => __( '楽天ウェブサービスを開く', 'jimmy-affiliate-box' ),
				'steps'  => array(
					__( '楽天ウェブサービスに楽天会員アカウントでログインし、アプリ登録を開きます。', 'jimmy-affiliate-box' ),
					__( '検索を使うアプリを登録し、楽天側で求められるサイト情報には、このWordPressサイトのURLを入力します。', 'jimmy-affiliate-box' ),
					__( '発行されたアプリIDとアクセスキーを入力します。', 'jimmy-affiliate-box' ),
				),
				'fields' => array(
					'id'     => array( __( 'アプリID', 'jimmy-affiliate-box' ), 'Application ID' ),
					'secret' => array( __( 'アクセスキー', 'jimmy-affiliate-box' ), 'Access Key' ),
					'partner' => array( __( '楽天アフィリエイトID（任意）', 'jimmy-affiliate-box' ), 'Affiliate ID' ),
				),
				'note'   => __( '検索にはアプリIDとアクセスキーの両方が必要です。楽天アフィリエイトのIDは購入リンクの設定で使用します。', 'jimmy-affiliate-box' ),
			),
			'yahoo' => array(
				'api'    => __( 'Yahoo! 商品検索 API v3', 'jimmy-affiliate-box' ),
				'url'    => 'https://developer.yahoo.co.jp/start/',
				'link'   => __( 'Yahoo! JAPANの公式登録手順を開く', 'jimmy-affiliate-box' ),
				'steps'  => array(
					__( 'Yahoo! JAPAN IDでYahoo!デベロッパーネットワークにログインします。', 'jimmy-affiliate-box' ),
					__( '公式手順の「アプリケーションを登録」からアプリを登録します。', 'jimmy-affiliate-box' ),
					__( '発行されたClient ID（アプリケーションID）を入力します。', 'jimmy-affiliate-box' ),
				),
				'fields' => array(
					'id'      => array( __( 'アプリケーションID', 'jimmy-affiliate-box' ), 'Client ID / appid' ),
					'partner' => array( __( 'バリューコマースの自由テキストリンクURL（任意）', 'jimmy-affiliate-box' ), __( '末尾が vc_url= の発行済みURL', 'jimmy-affiliate-box' ) ),
				),
				'note'   => __( '商品検索にはClient IDが必要です。対応カードには、選んだ商品の画像・価格と提供元を表示します。購入ボタンにバリューコマースを使う場合は、発行済みの自由テキストリンクのURLを設定します。', 'jimmy-affiliate-box' ),
			),
		};
	}

	public static function page(): void {
		$providers = Search::available();
		$provider  = sanitize_key( wp_unslash( $_GET['store'] ?? 'amazon' ) );
		$provider  = isset( $providers[ $provider ] ) ? $provider : 'amazon';
		$guide     = self::guide( $provider );
		$status    = Search::configurationStatus( $provider );
		$notice    = sanitize_key( wp_unslash( $_GET['api-notice'] ?? '' ) );
		?>
		<div class="wrap jab-api-page jab-workspace">
			<?php AdminUi::heading( 'jab-search-api', __( '商品検索API', 'jimmy-affiliate-box' ), __( '商品登録で使うストアの検索を設定します。', 'jimmy-affiliate-box' ) ); ?>
			<?php if ( StoreLab::available() ) : ?>
				<p><a href="<?php echo esc_url( AdminUi::url( 'jab-migration' ) ); ?>"><?php esc_html_e( 'StoreLabからAPI設定を引き継ぐ', 'jimmy-affiliate-box' ); ?></a></p>
			<?php endif; ?>
			<?php if ( Pochipp::available() ) : ?>
				<p><a href="<?php echo esc_url( AdminUi::url( 'jab-migration', array( 'scope' => 'pochipp_products' ) ) ); ?>"><?php esc_html_e( 'ポチップからAPI設定を引き継ぐ', 'jimmy-affiliate-box' ); ?></a></p>
			<?php endif; ?>
			<nav class="jab-api-nav" aria-label="<?php esc_attr_e( '設定するストア', 'jimmy-affiliate-box' ); ?>">
				<?php foreach ( Search::available( true ) as $key => $info ) : ?>
					<a class="jab-api-tab jab-store-<?php echo esc_attr( $key ); ?>" href="<?php echo esc_url( 'aliexpress' === $key ? AliExpress::url() : self::url( $key ) ); ?>" <?php if ( $provider === $key ) : ?>aria-current="page"<?php endif; ?>>
						<strong><?php echo esc_html( $info['label'] ); ?></strong>
						<span class="jab-api-state<?php echo $info['enabled'] ? ' jab-api-state-ready' : ''; ?>"><?php echo esc_html( $info['enabled'] ? __( '検索オン', 'jimmy-affiliate-box' ) : ( $info['configured'] ? __( '検索オフ', 'jimmy-affiliate-box' ) : __( 'キー未設定', 'jimmy-affiliate-box' ) ) ); ?></span>
					</a>
				<?php endforeach; ?>
			</nav>
			<?php if ( 'saved' === $notice ) : ?>
				<div class="notice notice-success inline"><p><?php esc_html_e( 'このストアの設定を保存しました。', 'jimmy-affiliate-box' ); ?></p></div>
			<?php elseif ( 'busy' === $notice ) : ?>
				<div class="notice notice-warning inline"><p><?php esc_html_e( '別の保存処理を実行中です。少し待ってから保存し直してください。', 'jimmy-affiliate-box' ); ?></p></div>
			<?php elseif ( 'invalid' === $notice ) : ?>
				<div class="notice notice-error inline"><p><?php esc_html_e( '設定を保存できませんでした。発行されたキーを空白や改行を挟まずに貼り付けてください。', 'jimmy-affiliate-box' ); ?></p></div>
			<?php endif; ?>
			<div class="jab-api-layout">
				<section class="jab-api-card" aria-labelledby="jab-api-form-title">
					<h2 id="jab-api-form-title"><?php echo esc_html( $guide['api'] ); ?></h2>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="jab_save_api">
						<input type="hidden" name="provider" value="<?php echo esc_attr( $provider ); ?>">
						<?php wp_nonce_field( 'jab_save_api' ); ?>
						<?php foreach ( $guide['fields'] as $key => list( $label, $official_name ) ) : ?>
							<div class="jab-api-field">
								<label for="jab-api-<?php echo esc_attr( $key ); ?>"><strong><?php echo esc_html( $label ); ?></strong> <span><?php echo esc_html( $official_name ); ?></span></label>
								<?php if ( $status[ $key ]['constant'] ) : ?>
									<p><?php esc_html_e( 'wp-config.phpから読み込みます。', 'jimmy-affiliate-box' ); ?></p>
								<?php else : ?>
									<input type="password" id="jab-api-<?php echo esc_attr( $key ); ?>" name="credentials[<?php echo esc_attr( $key ); ?>]" maxlength="512" autocomplete="new-password" autocapitalize="none" spellcheck="false" placeholder="<?php echo esc_attr( $status[ $key ]['present'] ? __( '登録済み • 空欄で維持', 'jimmy-affiliate-box' ) : __( '発行された値を貼り付け', 'jimmy-affiliate-box' ) ); ?>">
								<?php endif; ?>
							</div>
						<?php endforeach; ?>
						<label class="jab-api-toggle"><input type="checkbox" name="credentials[enabled]" value="1" <?php checked( $status['enabled'] ); ?>><?php esc_html_e( '利用条件を確認し、このストアの商品検索を有効にする', 'jimmy-affiliate-box' ); ?></label>
						<input type="hidden" name="credentials[catalog]" value="0">
						<label class="jab-api-toggle"><input type="checkbox" name="credentials[catalog]" value="1" <?php checked( $status['catalog'] ); ?>><?php esc_html_e( '利用条件を確認し、対応カードに価格・画像を自動表示する', 'jimmy-affiliate-box' ); ?></label>
						<p><?php esc_html_e( '新しい設定では自動表示がオンです。利用条件を確認して保存してください。対象のカードには商品を選ぶだけで画像を表示できます。', 'jimmy-affiliate-box' ); ?></p>
						<p><?php echo esc_html( match ( $provider ) {
							'amazon' => __( '選んだAmazon商品の画像と取得できた価格を表示します。画像と価格からは同じ商品のAmazonページに進みます。購入ボタンのリンク方式は各サイトの設定に従います。', 'jimmy-affiliate-box' ),
							'rakuten' => __( '楽天市場の購入ボタンに広告リンクを使う場合は、画像・価格の掲載に同じ商品の楽天アフィリエイトリンクを使用します。', 'jimmy-affiliate-box' ),
							default => __( '選んだ商品ページに対応する画像・価格を表示します。バリューコマースを使う場合は、広告リンクも一緒に取得できます。', 'jimmy-affiliate-box' ),
						} ); ?></p>
						<div class="jab-api-actions">
							<button type="submit" class="button button-primary"><?php esc_html_e( 'このストアの設定を保存', 'jimmy-affiliate-box' ); ?></button>
							<?php if ( $providers[ $provider ]['enabled'] ) : ?>
								<button type="button" class="button" data-jab-api-test="<?php echo esc_attr( $provider ); ?>"><?php esc_html_e( '保存済みの設定で接続テスト', 'jimmy-affiliate-box' ); ?></button>
							<?php endif; ?>
						</div>
						<p class="jab-api-test-msg" role="status" data-jab-api-test-message></p>
						<details class="jab-api-remove">
							<summary><?php esc_html_e( '保存済みのキーを削除する', 'jimmy-affiliate-box' ); ?></summary>
							<label><input type="checkbox" name="credentials[clear]" value="1"><?php esc_html_e( '設定の保存時に、このストアのデータベース内のキーを削除する', 'jimmy-affiliate-box' ); ?></label>
						</details>
					</form>
				</section>
				<section class="jab-api-card jab-api-guide">
					<h2><?php esc_html_e( 'キーの取得手順', 'jimmy-affiliate-box' ); ?></h2>
					<ol>
						<?php foreach ( $guide['steps'] as $step ) : ?><li><?php echo esc_html( $step ); ?></li><?php endforeach; ?>
					</ol>
					<p><?php echo esc_html( $guide['note'] ); ?></p>
					<a class="button" href="<?php echo esc_url( $guide['url'] ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( $guide['link'] ); ?> ↗︎</a>
				</section>
			</div>
		</div>
		<?php
	}
}
