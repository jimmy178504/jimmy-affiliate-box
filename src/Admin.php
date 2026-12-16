<?php
namespace Jimmy\AffiliateBox;

defined( 'ABSPATH' ) || exit;

final class Admin {
	private const MENU = 'edit.php?post_type=' . Products::TYPE;
	private static array $product_results = array();
	private static array $catalog_refreshes = array();
	private static ?array $today_clicks = null;

	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		add_action( 'all_admin_notices', array( self::class, 'productNavigation' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'assets' ) );
		add_action(
			'enqueue_block_assets',
			static function (): void {
				if ( is_admin() ) {
					wp_enqueue_style( 'jab-box' );
					wp_enqueue_script( 'jab-box' );
					self::styles();
				}
			}
		);
		add_action( 'enqueue_block_editor_assets', array( self::class, 'editorAssets' ) );
		add_action( 'add_meta_boxes_' . Products::TYPE, array( self::class, 'productBox' ) );
		add_action( 'wp_ajax_jab_editor', array( self::class, 'ajax' ) );
		add_action( 'admin_post_jab_settings', array( self::class, 'saveSettings' ) );
		add_action( 'admin_post_jab_save_api', array( ApiSettings::class, 'save' ) );
		add_action( 'admin_post_jab_save_aliexpress', array( AliExpress::class, 'save' ) );
		add_action( 'admin_post_jab_products_csv', array( self::class, 'productExport' ) );
		add_action( 'admin_post_jab_duplicate', array( self::class, 'duplicate' ) );
		add_filter( 'post_row_actions', array( self::class, 'rowActions' ), 10, 2 );
		add_filter( 'bulk_actions-edit-' . Products::TYPE, array( self::class, 'bulkActions' ) );
		add_filter( 'handle_bulk_actions-edit-' . Products::TYPE, array( self::class, 'bulkEdit' ), 10, 3 );
		add_action( 'restrict_manage_posts', array( self::class, 'filterProducts' ) );
		add_filter( 'manage_' . Products::TYPE . '_posts_columns', array( self::class, 'productColumns' ) );
		add_action( 'manage_' . Products::TYPE . '_posts_custom_column', array( self::class, 'productColumn' ), 10, 2 );
		add_filter( 'the_title', array( self::class, 'productListTitle' ), 10, 2 );
		add_filter( 'posts_search', array( self::class, 'searchFields' ), 10, 2 );
	}

	public static function menu(): void {
		$labels = AdminUi::labels();
		$pages  = array( 'jab-search-api' => array( ApiSettings::class, 'page' ), 'jab-settings' => array( self::class, 'settingsPage' ), 'jab-analytics' => array( Analytics::class, 'page' ), 'jab-migration' => array( Migration::class, 'page' ) );
		$pages['jab-growth'] = array( Growth::class, 'page' );
		foreach ( $pages as $slug => $callback ) {
			add_submenu_page( self::MENU, $labels[ $slug ], $labels[ $slug ], 'manage_options', $slug, $callback );
		}
		add_submenu_page( self::MENU, __( '使用記事', 'jimmy-affiliate-box' ), '', 'edit_jab_products', 'jab-usage', array( self::class, 'usagePage' ) );
		remove_submenu_page( self::MENU, 'jab-usage' );
	}

	public static function productNavigation(): void {
		$screen = get_current_screen();
		if ( $screen && Products::CATEGORY === $screen->taxonomy ) {
			echo '<div class="jab-list-nav">';
			AdminUi::nav( 'category' );
			echo '</div>';
		}
		if ( $screen && 'edit-' . Products::TYPE === $screen->id ) {
			echo '<div class="jab-list-nav">';
			AdminUi::nav( '' );
			echo '</div>';
			if ( isset( $_GET['jab-moshimo-updated'] ) ) {
				echo '<div class="notice notice-info inline"><p>' . esc_html( sprintf(
					/* translators: %d: number of products. */
					__( '%d件の移行商品にもしもの設定を反映しました。各商品の「公開時の購入リンク」から確認できます。', 'jimmy-affiliate-box' ),
					absint( $_GET['jab-moshimo-updated'] )
				) ) . '</p></div>';
			}
		}
	}

	private static function config(): void {
		$settings = Model::settings();
		foreach ( $settings['buttons'] as &$button ) {
			unset( $button['snippet'] );
		}
		wp_localize_script(
			'jab-fields',
			'jabAdmin',
			array(
				'endpoint'   => admin_url( 'admin-ajax.php', 'relative' ),
				'nonce'      => wp_create_nonce( 'jab_editor' ),
				'buttons'    => $settings['buttons'],
				'buttonDefaults' => Model::defaults()['buttons'],
				'approvals'  => array_map( static fn ( array $status ): bool => ! empty( $status['approved'] ), $settings['affiliates'] ),
				'design'     => $settings['design'],
				'palette'    => array_intersect_key( Model::brandColors(), array_flip( array( 'amazon', 'rakuten', 'yahoo' ) ) ),
				'limits'     => Model::designLimits(),
				'modes'      => array_diff_key( Model::modes(), array( 'aliexpress' => true ) ),
				'canEdit'    => current_user_can( 'edit_jab_products' ),
				'canCreate'  => current_user_can( 'publish_jab_products' ),
				'canSnippet' => current_user_can( 'manage_options' ) && current_user_can( 'unfiltered_html' ),
				'providers'  => Search::available( true ),
				'apiSettings' => current_user_can( 'manage_options' ) ? ApiSettings::url() : '',
				'affiliateSettings' => current_user_can( 'manage_options' ) ? AdminUi::url( 'jab-settings' ) . '#jab-affiliate' : '',
				'aliExpress' => array(
					'configured' => AliExpress::configured(),
					'settings'   => current_user_can( 'manage_options' ) ? AliExpress::url() : '',
					'portals'    => AliExpress::PORTALS,
					'modeLabel'  => Model::modes()['aliexpress'],
				),
				'storeSalesSettings' => current_user_can( 'manage_options' ) ? AdminUi::url( 'jab-settings' ) . '#jab-coupons' : '',
				'timezone' => wp_timezone_string(),
			)
		);
	}

	private static function styles(): void {
		wp_enqueue_style( 'jab-admin', JAB_URL . 'assets/admin.css', array(), JAB_VERSION );
		wp_enqueue_style( 'jab-workspace', JAB_URL . 'assets/workspace.css', array( 'jab-admin' ), JAB_VERSION );
	}

	public static function editorAssets(): void {
		self::config();
		if ( current_user_can( 'upload_files' ) ) {
			wp_enqueue_media();
		}
		wp_enqueue_style( 'jab-box' );
		self::styles();
	}

	public static function assets(): void {
		$screen = get_current_screen();
		if ( ! $screen || ( Products::TYPE !== $screen->post_type && ! str_contains( $screen->id, 'jab-' ) ) ) {
			return;
		}
		self::styles();
		if ( str_contains( $screen->id, 'jab-migration' ) ) {
			wp_enqueue_script( 'jab-migration', JAB_URL . 'assets/migration.js', array(), JAB_VERSION, true );
		}
		if ( 'edit-' . Products::TYPE === $screen->id || 'post' === $screen->base || str_contains( $screen->id, 'jab-settings' ) || str_contains( $screen->id, 'jab-search-api' ) ) {
			wp_enqueue_style( 'jab-box' );
			wp_enqueue_script( 'jab-fields' );
			if ( 'post' === $screen->base ) {
				wp_enqueue_script( 'jab-box' );
			}
			wp_enqueue_script( 'jab-admin', JAB_URL . 'assets/admin.js', array( 'jab-fields' ), JAB_VERSION, true );
			self::config();
			if ( 'edit' !== $screen->base && current_user_can( 'upload_files' ) ) {
				wp_enqueue_media();
			}
		}
	}

	public static function productBox(): void {
		remove_meta_box( 'submitdiv', Products::TYPE, 'side' );
		add_meta_box(
			'jab-product-details',
			__( '商品を登録・編集', 'jimmy-affiliate-box' ),
			static function ( \WP_Post $post ): void {
				$product = self::editableProduct( $post->ID );
				if ( ! $product ) {
					esc_html_e( '商品を編集する権限がありません。', 'jimmy-affiliate-box' );
					return;
				}
				AdminUi::nav( 'auto-draft' === $post->post_status ? 'new' : '' );
				$json = wp_json_encode( $product, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE );
				echo '<div data-jab-product-form data-product-id="' . esc_attr( (string) $post->ID ) . '" data-product="' . esc_attr( (string) $json ) . '"></div>';
			},
			Products::TYPE,
			'normal',
			'high'
		);
	}

	public static function ajax(): void {
		if ( ! check_ajax_referer( 'jab_editor', '_ajax_nonce', false ) || ( ! current_user_can( 'edit_posts' ) && ! current_user_can( 'edit_jab_products' ) ) ) {
			wp_send_json_error( __( '編集権限がありません。', 'jimmy-affiliate-box' ), 403 );
		}
		$raw     = wp_unslash( $_POST['payload'] ?? '' );
		$request = is_string( $raw ) && strlen( $raw ) <= 90000 ? json_decode( $raw, true ) : null;
		if ( ! is_array( $request ) ) {
			wp_send_json_error( __( 'リクエストが無効です。', 'jimmy-affiliate-box' ), 400 );
		}
		$id   = absint( $request['id'] ?? 0 );
		$task = $request['task'] ?? '';
		$preview_at = null;
		if ( in_array( $task, array( 'preview', 'preview_draft' ), true ) && ! empty( $request['previewAt'] ) ) {
			$preview_at = Model::timestamp( $request['previewAt'] );
			if ( null === $preview_at ) {
				wp_send_json_error( __( 'プレビューの日付と時刻を確認してください。', 'jimmy-affiliate-box' ), 400 );
			}
		}
		switch ( $task ) {
			case 'collection':
				wp_send_json_success( array( 'html' => Collection::render( (array) ( $request['options'] ?? array() ), 0, true ) ) );
				break;
			case 'aliexpress_test_search':
				if ( ! current_user_can( 'manage_options' ) ) {
					wp_send_json_error( __( 'この操作を実行する権限がありません。', 'jimmy-affiliate-box' ), 403 );
				}
				$query = Model::text( $request['query'] ?? '' );
				$search = Search::query( 'aliexpress', $query );
				if ( is_wp_error( $search ) ) {
					wp_send_json_error( $search->get_error_message(), 400 );
				}
				wp_send_json_success( count( $search['items'] ) );
				break;
			case 'aliexpress_generate':
			case 'aliexpress_register':
			case 'aliexpress_test':
				if ( ( 'aliexpress_test' === $task && ! current_user_can( 'manage_options' ) )
					|| ( $id && ! self::editableProduct( $id ) ) ) {
					wp_send_json_error( __( 'この操作を実行する権限がありません。', 'jimmy-affiliate-box' ), 403 );
				}
				$result = 'aliexpress_register' === $task
					? AliExpress::registerLink( $request['url'] ?? '', $request['affiliateUrl'] ?? '' )
					: AliExpress::generate( $request['url'] ?? '', 'aliexpress_test' === $task );
				if ( is_wp_error( $result ) ) {
					wp_send_json_error( $result->get_error_message(), 400 );
				}
				wp_send_json_success( $result );
				break;
			case 'list':
				$query = new \WP_Query(
					array(
						'post_type'           => Products::TYPE,
						'post_status'         => 'publish',
						'has_password'        => false,
						's'                   => Model::text( $request['query'] ?? '' ),
						'posts_per_page'      => 20,
						'paged'               => min( 1000, max( 1, absint( $request['page'] ?? 1 ) ) ),
						'ignore_sticky_posts' => true,
					)
				);
				wp_send_json_success(
					array(
						'pages' => $query->max_num_pages,
						'items' => array_map( array( self::class, 'productResult' ), $query->posts ),
					)
				);
				break;
			case 'list_cards':
				$items = array();
				foreach ( wp_parse_id_list( array_slice( (array) ( $request['ids'] ?? array() ), 0, 20 ) ) as $row_id ) {
					$post = $row_id ? get_post( $row_id ) : null;
					if ( $post && Products::TYPE === $post->post_type && current_user_can( 'edit_post', $post->ID ) ) {
						$items[] = self::productResult( $post );
					}
				}
				wp_send_json_success( array( 'items' => $items ) );
				break;
			case 'preview':
				$public   = Products::get( $id );
				$editable = $public ?? Products::get( $id, true );
				$image    = array();
				$destinations = array();
				$html     = Renderer::render( $id, array( 'overrides' => $request['overrides'] ?? array(), 'previewAppearance' => Model::text( $request['previewAppearance'] ?? '' ) ), 0, true, $image, $destinations, $preview_at );
				wp_send_json_success(
					array(
						'html'       => $html,
						'image'      => $image,
						'visibility' => $editable['visibility'] ?? 'unavailable',
							'destinations' => $destinations,
					)
				);
				break;
			case 'preview_draft':
				$destinations = array();
				$image = array();
				$draft_product = (array) ( $request['product'] ?? array() );
				$html = Renderer::draft( $id, $draft_product, (array) ( $request['overrides'] ?? array() ), $destinations, $image, $preview_at, Model::text( $request['previewAppearance'] ?? '' ) );
				if ( is_wp_error( $html ) ) {
					wp_send_json_error( $html->get_error_message(), 403 );
				}
				if ( null === $preview_at && Model::bool( $request['checkSales'] ?? false ) ) {
					foreach ( Catalog::FIELDS as $store => $field ) {
						$item = Model::text( $draft_product[ $field ] ?? '' );
						if ( $item ) {
							Catalog::queue( $store, $item, Model::text( $draft_product['jan'] ?? '' ), 0, true, true );
						}
					}
					$image['refresh'] = true;
				}
				wp_send_json_success( array( 'html' => $html, 'destinations' => $destinations, 'image' => $image ) );
				break;
			case 'providers':
				wp_send_json_success( Search::available( true ) );
				break;
			case 'moshimo_ids':
				if ( ! current_user_can( 'manage_options' ) ) {
					wp_send_json_error( __( '設定を変更する権限がありません。', 'jimmy-affiliate-box' ), 403 );
				}
				$code = $request['code'] ?? '';
				$ids  = is_string( $code ) ? Affiliate::easyLinkIds( $code ) : array();
				if ( ! $ids ) {
					wp_send_json_error( __( 'IDを読み取れませんでした。もしも公式の「かんたんリンク」で発行したコード全体を貼り付けてください。IDの直接入力もできます。', 'jimmy-affiliate-box' ), 400 );
				}
				wp_send_json_success( array( 'ids' => $ids ) );
				break;
			case 'api_test':
				if ( ! current_user_can( 'manage_options' ) ) {
					wp_send_json_error( __( '設定を確認する権限がありません。', 'jimmy-affiliate-box' ), 403 );
				}
				$test = Search::query( Model::text( $request['provider'] ?? '' ), 'USB' );
				if ( is_wp_error( $test ) ) {
					wp_send_json_error( $test->get_error_message(), 400 );
				}
				wp_send_json_success();
				break;
			case 'variations':
				if ( ! current_user_can( 'edit_jab_products' ) ) {
					wp_send_json_error( __( '商品の編集権限がありません。', 'jimmy-affiliate-box' ), 403 );
				}
				$variations = Search::variations( Model::text( $request['asin'] ?? '' ), absint( $request['page'] ?? 1 ) );
				if ( is_wp_error( $variations ) ) {
					wp_send_json_error( $variations->get_error_message(), $variations->get_error_data() ?: 400 );
				}
				wp_send_json_success( $variations );
				break;
			case 'search':
				if ( ! current_user_can( 'edit_jab_products' ) ) {
					wp_send_json_error( __( '商品の編集権限がありません。', 'jimmy-affiliate-box' ), 403 );
				}
				$query  = is_string( $request['query'] ?? null ) ? sanitize_text_field( $request['query'] ) : '';
				$result = Search::query( Model::text( $request['provider'] ?? '' ), $query );
				if ( is_wp_error( $result ) ) {
					wp_send_json_error( $result->get_error_message(), 400 );
				}
				wp_send_json_success( $result );
				break;
			case 'article_card':
				$article = absint( $request['article'] ?? 0 );
				if ( ! $article || ! current_user_can( 'edit_post', $article ) || ! current_user_can( 'publish_jab_products' ) ) {
					wp_send_json_error( __( 'この記事に商品カードを追加する権限がありません。', 'jimmy-affiliate-box' ), 403 );
				}
				$input  = (array) ( $request['product'] ?? array() );
				$inline = Products::articleCard( $input );
				if ( ! $inline || '' === Model::text( $request['title'] ?? '' ) ) {
					wp_send_json_error( __( 'カードに表示する商品名を入力してください。', 'jimmy-affiliate-box' ), 400 );
				}
				$date_error = Products::campaignError( $inline, $input );
				if ( $date_error ) {
					wp_send_json_error( $date_error->get_error_message(), 400 );
				}
				$reference = Products::findLibraryPhoto( $inline, 0, $inline['libraryPhotoSource'] ?? 0 );
				if ( $reference ) {
					$inline['libraryPhotoSource'] = $reference;
				}
				Catalog::watchProduct( $inline );
				wp_send_json_success( array( 'product' => $inline ) );
				break;
			case 'save':
				if ( '' === Model::text( $request['title'] ?? '' ) ) {
					wp_send_json_error( __( 'カードに表示する商品名を入力してください。', 'jimmy-affiliate-box' ), 400 );
				}
				$categories = isset( $request['categories'] ) && is_array( $request['categories'] )
					? array_values( array_filter( wp_parse_id_list( $request['categories'] ) ) )
					: null;
				$result = Products::write( $id, (array) ( $request['product'] ?? array() ), publish: Model::bool( $request['publish'] ?? false ), categories: $categories );
				if ( is_wp_error( $result ) ) {
					wp_send_json_error( $result->get_error_message(), 400 );
				}
				$id = $result;
				// Return the saved product so editors can retain its revision.
				// Fall through to the same response as the get action.
			case 'get':
				$editable = self::editableProduct( $id );
				if ( $editable ) {
					wp_send_json_success(
						array(
							'product'  => $editable,
							'editable' => true,
							'editUrl'  => get_edit_post_link( $id, 'raw' ) ?: '',
						)
					);
				}
				$public = Products::get( $id );
				wp_send_json_success(
					array(
						'product'  => $public ? array(
							'id'   => $id,
							'name' => ( $public['displayName'] ?? '' ) ?: $public['name'],
						) : null,
						'editable' => false,
					)
				);
				break;
		}
		wp_send_json_error( __( '未対応の操作です。', 'jimmy-affiliate-box' ), 400 );
	}

	private static function editableProduct( int $id ): ?array {
		$product = Products::get( $id, true );
		if ( ! $product ) {
			return null;
		}
		if ( ! current_user_can( 'manage_options' ) || ! current_user_can( 'unfiltered_html' ) ) {
			foreach ( array_keys( $product['buttons'] ?? array() ) as $key ) {
				unset( $product['buttons'][ $key ]['snippet'] );
			}
		}
		$settings = Model::settings();
		$product['imported'] = Products::imported( $id );
		$notices = array();
		foreach ( Model::mergeButtons( $settings['buttons'], $product['buttons'] ?? array() ) as $key => $button ) {
			$notice = Affiliate::notice( $button, $key, $settings );
			if ( $notice ) {
				$notices[] = ( $button['label'] ?? $key ) . ' — ' . $notice;
			}
		}
		return $product + array( 'affiliateNotices' => $notices );
	}

	private static function productResult( \WP_Post $post ): array {
		if ( isset( self::$product_results[ $post->ID ] ) ) {
			return self::$product_results[ $post->ID ];
		}
		$data  = get_post_meta( $post->ID, Products::META, true );
		$library = Products::libraryPhoto( (array) $data, (int) ( $data['libraryPhotoSource'] ?? 0 ) );
		$id    = (int) ( $data['images'][0] ?? $library['image'] ?? 0 );
		$image = $id ? wp_get_attachment_image_url( $id, 'thumbnail' ) : false;
		$image = $image ?: Model::url( $data['imageUrls'][0] ?? '' );
		$legacy_title = preg_match( '~^(?:Amazon|楽天市場|Yahoo!ショッピング)\s*/\s*\S+$~uD', $post->post_title );
		$name = $legacy_title ? ( $data['displayName'] ?? '' ) : $post->post_title;
		$store = $data['catalogProvider'] ?? '';
		$listing = array();
		if ( is_string( $store ) && $store && current_user_can( 'edit_post', $post->ID ) && ( ! $image || ( ! $name && ! empty( $data['catalogTitle'] ) ) ) ) {
			$url = Affiliate::previewUrl( $data['buttons'][ $store ] ?? array(), $store, array() );
			$listing = Catalog::editorListing( $data, $store, $url, empty( self::$catalog_refreshes[ $store ] ) );
			if ( ! empty( $listing['pending'] ) ) {
				self::$catalog_refreshes[ $store ] = true;
			}
		}
		if ( ! $name && ! empty( $data['catalogTitle'] ) ) {
			$name = $listing['name'] ?? '';
		}
		return self::$product_results[ $post->ID ] = array(
			'id'    => $post->ID,
			'name'  => $name ?: ( ( $library['name'] ?? '' ) ?: ( Products::fallbackName( (array) $data + array( 'name' => $post->post_title ) ) ?: sprintf( __( '商品 #%d', 'jimmy-affiliate-box' ), $post->ID ) ) ),
			'maker' => ( $data['maker'] ?? '' ) ?: ( $listing['maker'] ?? '' ),
			'image' => $image ?: ( $listing['image'] ?? '' ),
			'pending' => ! empty( $listing['pending'] ),
		);
	}

	public static function productListTitle( string $title, int $id ): string {
		if ( ! $id || ! function_exists( 'get_current_screen' ) || 'edit-' . Products::TYPE !== ( get_current_screen()->id ?? '' ) ) {
			return $title;
		}
		$post = get_post( $id );
		return $post && Products::TYPE === $post->post_type ? esc_html( self::productResult( $post )['name'] ) : $title;
	}

	public static function requireAdmin( string $nonce ): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( '管理権限が必要です。', 'jimmy-affiliate-box' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( $nonce );
	}

	public static function saveSettings(): void {
		self::requireAdmin( 'jab_settings' );
		$input       = (array) wp_unslash( $_POST['jab'] ?? array() );
		$design_json = $input['display'] ?? '';
		$design      = is_string( $design_json ) ? (array) json_decode( $design_json, true ) : array();
		$result      = Model::settings();
		if ( isset( $design['buttons'], $design['design'] ) ) {
			$result['buttons'] = Model::buttons( $design['buttons'] );
			$result['design']  = Model::design( $design['design'] );
		}
		foreach ( array( 'legacyCoupon', 'tracking', 'followPvConsent', 'delete', 'dailyOffers' ) as $field ) {
			$result[ $field ] = Model::bool( $input[ $field ] ?? false );
		}
		$campaign              = Model::campaign(
			array(
				'theme' => $input['couponTheme'] ?? '',
				'end'   => $input['couponEnd'] ?? '',
			)
		);
		$result['couponTheme'] = $campaign['theme'] ?: 'navy';
		$result['couponEnd']   = $campaign['end'] ?: 'grey';
		$result['retention']   = min( 365, max( 7, absint( $input['retention'] ?? 90 ) ) );
		foreach ( array_keys( Search::available() ) as $key ) {
			$aid                          = Model::text( $input['affiliates'][ $key ]['aid'] ?? '' );
			$result['affiliates'][ $key ] = array(
				'approved' => Model::bool( $input['affiliates'][ $key ]['approved'] ?? false ),
				'aid'      => preg_match( '/^[1-9][0-9]{0,19}$/D', $aid ) ? $aid : '',
			);
		}
		$sale_invalid = false;
		if ( isset( $input['storeSales'] ) && is_array( $input['storeSales'] ) ) {
			foreach ( array_keys( Catalog::FIELDS ) as $key ) {
				$sale = Model::storeSale( $input['storeSales'][ $key ] ?? array() );
				if ( is_wp_error( $sale ) ) {
					$sale_invalid = true;
					continue;
				}
				$result['storeSales'][ $key ] = $sale;
			}
		}
		update_option( Model::SETTINGS, $result, false );
		wp_safe_redirect( add_query_arg( array( 'updated' => '1', 'sale-invalid' => $sale_invalid ? '1' : false ), admin_url( self::MENU . '&page=jab-settings' ) ) );
		exit;
	}

	public static function settingsPage(): void {
		if ( 'aliexpress' === sanitize_key( wp_unslash( $_GET['affiliate'] ?? '' ) ) ) {
			AliExpress::page();
			return;
		}
		$options  = Model::settings();
		$sections = array(
			'jab-affiliate'  => __( 'アフィリエイト', 'jimmy-affiliate-box' ),
			'jab-coupons'    => __( 'サイト共通のセール', 'jimmy-affiliate-box' ),
			'jab-appearance' => __( '商品カードの見た目', 'jimmy-affiliate-box' ),
			'jab-privacy'    => __( 'クリック計測', 'jimmy-affiliate-box' ),
			'jab-data'       => __( 'データ管理', 'jimmy-affiliate-box' ),
		);
		?>
		<div class="wrap jab-workspace jab-setting-page">
			<?php AdminUi::heading( 'jab-settings', __( '設定', 'jimmy-affiliate-box' ), __( '商品ボックスの共通設定とサイト全体の計測を管理します。', 'jimmy-affiliate-box' ) ); ?>
			<?php if ( isset( $_GET['updated'] ) ) : ?>
				<div class="notice notice-success inline"><p><?php esc_html_e( '設定を保存しました。キャッシュ利用時は公開ページのキャッシュを更新してください。', 'jimmy-affiliate-box' ); ?></p></div>
			<?php endif; ?>
			<?php if ( isset( $_GET['sale-invalid'] ) ) : ?>
				<div class="notice notice-warning inline"><p><?php esc_html_e( '保存できなかったセールがあります。告知名、開始日時、終了日時を入力し、終了が開始より後になるよう指定してください。', 'jimmy-affiliate-box' ); ?></p></div>
			<?php endif; ?>
			<form id="jab-check-offers" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="jab_check_offers">
				<?php wp_nonce_field( 'jab_check_offers' ); ?>
			</form>
			<div class="jab-settings-layout">
				<nav class="jab-settings-nav jab-card" data-jab-settings-nav aria-label="<?php esc_attr_e( '設定内の項目', 'jimmy-affiliate-box' ); ?>">
					<a href="<?php echo esc_url( ApiSettings::url() ); ?>"><?php esc_html_e( '商品検索API', 'jimmy-affiliate-box' ); ?></a>
					<?php foreach ( $sections as $id => $label ) : ?><a href="#<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $label ); ?></a><?php endforeach; ?>
				</nav>
				<form class="jab-settings-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="jab_settings">
					<?php wp_nonce_field( 'jab_settings' ); ?>
					<section id="jab-appearance" class="jab-card">
						<h2><?php echo esc_html( $sections['jab-appearance'] ); ?></h2>
						<div data-jab-settings-form></div>
					</section>
					<section id="jab-affiliate" class="jab-card">
						<h2><?php echo esc_html( $sections['jab-affiliate'] ); ?></h2>
						<?php AliExpress::tabs( false ); ?>
						<h3><?php esc_html_e( 'もしもアフィリエイトの設定', 'jimmy-affiliate-box' ); ?></h3>
						<ol class="jab-setup-guide">
							<li><?php esc_html_e( 'もしもにブログをメディア登録し、そのブログで利用するECサイトとの提携を済ませます。', 'jimmy-affiliate-box' ); ?></li>
							<li><?php esc_html_e( '公式の「かんたんリンク」で作ったコードを貼ると、含まれるECサイトのIDをまとめて入力できます。IDの直接入力もできます。提携・掲載条件を確認して保存してください。', 'jimmy-affiliate-box' ); ?></li>
							<li><?php esc_html_e( '「広告リンクを自動で設定」を使うボタンでは、設定したIDで商品ページや検索結果へのもしものリンクが入ります。商品の登録ごとに設定する必要はありません。', 'jimmy-affiliate-box' ); ?></li>
						</ol>
						<p><?php esc_html_e( '発生した成果や承認の状況は、もしものレポートで確認できます。発行済みの広告を商品に登録している場合は、その広告が優先されます。', 'jimmy-affiliate-box' ); ?></p>
						<p><a href="https://af.moshimo.com/af/www/guidebook3" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'もしも公式の広告掲載手順を開く', 'jimmy-affiliate-box' ); ?> ↗</a></p>
						<div class="jab-action-box" data-jab-moshimo>
							<label class="jab-control"><?php esc_html_e( 'もしもの「かんたんリンク」のコード、または広告リンク', 'jimmy-affiliate-box' ); ?> <textarea data-jab-moshimo-code rows="4" maxlength="32768"></textarea></label>
							<label class="jab-control" data-jab-moshimo-store hidden><?php esc_html_e( '広告リンクのECサイト', 'jimmy-affiliate-box' ); ?>
								<select data-jab-moshimo-merchant>
									<option value=""><?php esc_html_e( 'ECサイトを選ぶ', 'jimmy-affiliate-box' ); ?></option>
									<?php foreach ( Search::available() as $key => $provider ) : ?>
										<option value="<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $provider['label'] ); ?></option>
									<?php endforeach; ?>
								</select>
							</label>
							<button type="button" class="button button-primary" data-jab-moshimo-read><?php esc_html_e( 'ECサイトのIDを読み取る', 'jimmy-affiliate-box' ); ?></button>
							<p role="status" data-jab-moshimo-status></p>
						</div>
						<div class="jab-affiliate-grid">
							<?php foreach ( Search::available() as $key => $provider ) : ?>
								<div class="jab-affiliate-row">
									<strong><?php echo esc_html( $provider['label'] ); ?></strong>
									<?php if ( ! empty( $options['affiliates'][ $key ]['aid'] ) && empty( $options['affiliates'][ $key ]['approved'] ) ) : ?>
										<span class="jab-badge jab-badge-warn"><?php esc_html_e( '提携の確認が必要', 'jimmy-affiliate-box' ); ?></span>
									<?php endif; ?>
									<label><input type="checkbox" name="jab[affiliates][<?php echo esc_attr( $key ); ?>][approved]" value="1" <?php checked( ! empty( $options['affiliates'][ $key ]['approved'] ) ); ?>><?php esc_html_e( '提携・掲載条件を確認済み', 'jimmy-affiliate-box' ); ?></label>
									<label class="jab-control"><?php esc_html_e( 'もしも a_id', 'jimmy-affiliate-box' ); ?> <input type="text" inputmode="numeric" data-jab-moshimo-id="<?php echo esc_attr( $key ); ?>" name="jab[affiliates][<?php echo esc_attr( $key ); ?>][aid]" value="<?php echo esc_attr( $options['affiliates'][ $key ]['aid'] ?? '' ); ?>"></label>
								</div>
							<?php endforeach; ?>
						</div>
						<p><a class="button" href="<?php echo esc_url( ApiSettings::url() ); ?>"><?php esc_html_e( '商品検索APIの設定へ', 'jimmy-affiliate-box' ); ?></a></p>
					</section>
					<section id="jab-coupons" class="jab-card">
						<h2><?php echo esc_html( $sections['jab-coupons'] ); ?></h2>
						<div class="jab-control-row">
							<label class="jab-control"><?php esc_html_e( '標準配色', 'jimmy-affiliate-box' ); ?>
								<select name="jab[couponTheme]">
									<?php foreach ( array( 'navy' => __( 'ネイビー', 'jimmy-affiliate-box' ), 'black' => __( 'ブラック', 'jimmy-affiliate-box' ), 'red' => __( 'レッド', 'jimmy-affiliate-box' ) ) as $key => $label ) : ?>
										<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $options['couponTheme'], $key ); ?>><?php echo esc_html( $label ); ?></option>
									<?php endforeach; ?>
								</select>
							</label>
							<label class="jab-control"><?php esc_html_e( '終了時の表示', 'jimmy-affiliate-box' ); ?>
								<select name="jab[couponEnd]">
									<?php foreach ( array( 'grey' => __( 'グレー', 'jimmy-affiliate-box' ), 'hide' => __( '非表示', 'jimmy-affiliate-box' ), 'message' => __( 'メッセージ', 'jimmy-affiliate-box' ) ) as $key => $label ) : ?>
										<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $options['couponEnd'], $key ); ?>><?php echo esc_html( $label ); ?></option>
									<?php endforeach; ?>
								</select>
							</label>
						</div>
						<p><label><input type="checkbox" name="jab[legacyCoupon]" value="1" <?php checked( $options['legacyCoupon'] ); ?>><?php esc_html_e( '子テーマ側の登録を外した後に [jimmy_coupon] を引き継ぐ', 'jimmy-affiliate-box' ); ?></label></p>
						<?php self::offerPanel( $options ); ?>
						<h3><?php esc_html_e( 'ストア全体のセール告知', 'jimmy-affiliate-box' ); ?></h3>
						<p><?php esc_html_e( '開催期間中、そのECサイトのボタンの下に告知を表示します。公式発表に沿って開催名と条件を登録してください。', 'jimmy-affiliate-box' ); ?></p>
						<div class="jab-affiliate-grid">
							<?php foreach ( array_intersect_key( Model::labels(), Catalog::FIELDS ) as $key => $label ) : ?>
								<fieldset class="jab-affiliate-row">
									<legend><?php echo esc_html( $label ); ?></legend>
									<label class="jab-control"><?php esc_html_e( '告知名', 'jimmy-affiliate-box' ); ?> <input name="jab[storeSales][<?php echo esc_attr( $key ); ?>][title]" value="<?php echo esc_attr( $options['storeSales'][ $key ]['title'] ?? '' ); ?>"></label>
									<label class="jab-control"><?php esc_html_e( '特典・適用条件（任意）', 'jimmy-affiliate-box' ); ?> <input name="jab[storeSales][<?php echo esc_attr( $key ); ?>][discount]" value="<?php echo esc_attr( $options['storeSales'][ $key ]['discount'] ?? '' ); ?>"></label>
									<?php
									self::dateField( "jab[storeSales][$key][starts]", __( '開始日時', 'jimmy-affiliate-box' ), $options['storeSales'][ $key ]['starts'] ?? '' );
									self::dateField( "jab[storeSales][$key][expires]", __( '終了日時', 'jimmy-affiliate-box' ), $options['storeSales'][ $key ]['expires'] ?? '' );
									?>
								</fieldset>
							<?php endforeach; ?>
						</div>
						<p class="jab-muted"><?php echo esc_html( sprintf( /* translators: %s: WordPress time zone. */ __( '日時は WordPress のタイムゾーン（%s）です。終了時刻を空欄にすると、その日の終わりまで表示します。告知を削除する場合は、そのストアの設定を空欄にして保存してください。', 'jimmy-affiliate-box' ), wp_timezone_string() ) ); ?></p>
					</section>
					<section id="jab-privacy" class="jab-card">
						<h2><?php echo esc_html( $sections['jab-privacy'] ); ?></h2>
						<p><span class="jab-badge<?php echo $options['tracking'] ? ' jab-badge-good' : ''; ?>"><?php echo esc_html( $options['tracking'] ? __( '計測オン', 'jimmy-affiliate-box' ) : __( '計測オフ', 'jimmy-affiliate-box' ) ); ?></span></p>
						<p><label><input type="checkbox" name="jab[tracking]" value="1" <?php checked( $options['tracking'] ); ?>><?php esc_html_e( '商品ボックスの計測を有効にする', 'jimmy-affiliate-box' ); ?></label></p>
						<p><?php esc_html_e( 'ログイン中の管理者による販売リンク・関連レビューのクリックは集計から除外します。', 'jimmy-affiliate-box' ); ?></p>
						<p><label><input type="checkbox" name="jab[followPvConsent]" value="1" <?php checked( $options['followPvConsent'] ); ?>><?php esc_html_e( '対応するJimmy PV Monitor Proの計測同意に従う', 'jimmy-affiliate-box' ); ?></label></p>
						<label class="jab-control"><?php esc_html_e( 'イベントの保持日数', 'jimmy-affiliate-box' ); ?> <input type="number" min="7" max="365" name="jab[retention]" value="<?php echo esc_attr( (string) $options['retention'] ); ?>"></label>
						<p class="jab-muted"><?php echo esc_html( Analytics::compatibility() ); ?></p>
					</section>
					<section id="jab-data" class="jab-card">
						<h2><?php echo esc_html( $sections['jab-data'] ); ?></h2>
						<div class="jab-actions">
							<a class="button" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=jab_products_csv' ), 'jab_products_csv' ) ); ?>"><?php esc_html_e( '商品CSVを保存', 'jimmy-affiliate-box' ); ?></a>
							<a class="button" href="<?php echo esc_url( AdminUi::url( 'jab-migration' ) ); ?>"><?php esc_html_e( '移行と記事バックアップへ', 'jimmy-affiliate-box' ); ?></a>
						</div>
						<p><label><input type="checkbox" name="jab[delete]" value="1" <?php checked( $options['delete'] ); ?>><?php esc_html_e( 'プラグインのアンインストール時に商品・設定・計測・移行履歴を削除する', 'jimmy-affiliate-box' ); ?></label></p>
					</section>
					<div class="jab-action-bar"><button class="button button-primary" type="submit"><?php esc_html_e( '設定を保存', 'jimmy-affiliate-box' ); ?></button></div>
				</form>
			</div>
		</div>
		<?php
	}

	public static function productColumns( array $columns ): array {
		$image = array( 'jab_picture' => __( '画像', 'jimmy-affiliate-box' ) );
		$columns = array_slice( $columns, 0, 1, true ) + $image + $columns;
		$position = array_search( 'title', array_keys( $columns ), true );
		$position = false === $position ? count( $columns ) : $position + 1;
		$summary = array( 'jab_price' => __( '掲載価格', 'jimmy-affiliate-box' ) );
		if ( current_user_can( 'manage_options' ) ) {
			$summary['jab_clicks'] = __( 'クリック数（今日）', 'jimmy-affiliate-box' );
		}
		$summary['jab_listing'] = __( '掲載内容', 'jimmy-affiliate-box' );
		$columns = array_slice( $columns, 0, $position, true ) + $summary + array_slice( $columns, $position, null, true );
		$columns['jab_import_status'] = __( '引き継ぎ状況', 'jimmy-affiliate-box' );
		$columns['jab_offer_status'] = __( '価格の最終確認', 'jimmy-affiliate-box' );
		$columns['jab_product_id'] = __( '商品ID', 'jimmy-affiliate-box' );
		return $columns;
	}

	public static function productColumn( string $column, int $id ): void {
		if ( 'jab_product_id' === $column ) {
			echo '<span class="jab-list-id">#' . esc_html( (string) $id ) . '</span>';
		} elseif ( 'jab_price' === $column ) {
			self::listPrice( $id );
		} elseif ( 'jab_clicks' === $column ) {
			self::listClicks( $id );
		} elseif ( 'jab_listing' === $column ) {
			self::listingSummary( $id );
		} elseif ( 'jab_import_status' === $column ) {
			self::importStatus( $id );
		} elseif ( 'jab_offer_status' === $column ) {
			self::offerStatus( $id );
		} elseif ( 'jab_picture' === $column ) {
			$result = self::productResult( get_post( $id ) );
			echo '<span class="jab-list-thumbnail"' . ( $result['pending'] ? ' data-jab-pending-card="' . esc_attr( (string) $id ) . '"' : '' ) . '>';
			if ( $result['image'] ) {
				echo '<img src="' . esc_url( $result['image'] ) . '" loading="lazy" referrerpolicy="no-referrer" alt="">';
			} elseif ( $result['pending'] ) {
				esc_html_e( '確認中', 'jimmy-affiliate-box' );
			} else {
				esc_html_e( '画像なし', 'jimmy-affiliate-box' );
			}
			echo '</span>';
		}
	}

	private static function listPrice( int $id ): void {
		$product = Products::get( $id, true );
		$price = $product ? Renderer::listingPrice( $product ) : array();
		if ( ! isset( $price['amount'] ) ) {
			echo '<span class="jab-list-secondary">' . esc_html( empty( $price['hidden'] ) ? __( '未取得', 'jimmy-affiliate-box' ) : __( '非表示', 'jimmy-affiliate-box' ) ) . '</span>';
			return;
		}
		echo '<strong>' . esc_html( $price['amount'] ) . '</strong>';
		if ( ! empty( $price['store'] ) ) {
			echo '<span class="jab-list-secondary">' . esc_html( $price['store'] ) . '</span>';
		}
	}

	private static function listClicks( int $id ): void {
		global $wp_query;
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( null === self::$today_clicks ) {
			$ids = wp_list_pluck( $wp_query->posts ?? array(), 'ID' );
			self::$today_clicks = Reports::todayClicks( $ids );
		}
		$count = number_format_i18n( self::$today_clicks[ $id ] ?? 0 );
		printf(
			'<a class="jab-list-clicks" href="%1$s" aria-label="%2$s">%3$s</a>',
			esc_url( Reports::productUrl( $id ) ),
			esc_attr( sprintf(
				/* translators: 1: product title, 2: number of clicks. */
				__( '%1$sの分析を開く（今日 %2$sクリック）', 'jimmy-affiliate-box' ),
				get_the_title( $id ), $count
			) ),
			esc_html( $count )
		);
	}

	private static function dateField( string $name, string $label, string $value ): void {
		$parts = preg_split( '/[T ]/', $value, 2 );
		?>
		<fieldset class="jab-date-field">
			<legend><?php echo esc_html( $label ); ?></legend>
			<label><?php esc_html_e( '日付', 'jimmy-affiliate-box' ); ?> <input type="date" name="<?php echo esc_attr( $name . '[date]' ); ?>" value="<?php echo esc_attr( $parts[0] ); ?>"></label>
			<label><?php esc_html_e( '時刻（任意）', 'jimmy-affiliate-box' ); ?> <input type="time" step="1" name="<?php echo esc_attr( $name . '[time]' ); ?>" value="<?php echo esc_attr( $parts[1] ?? '' ); ?>"></label>
		</fieldset>
		<?php
	}

	private static function offerPanel( array $options ): void {
		$job = get_option( OfferRefresh::JOB, array() );
		$available = array_filter( array_column( Search::available( true ), 'enabled' ) );
		$notice = sanitize_key( wp_unslash( $_GET['offer-check'] ?? '' ) );
		?>
		<div id="jab-auto-offers" class="jab-action-box">
			<h3><?php esc_html_e( '価格・セールの自動確認', 'jimmy-affiliate-box' ); ?></h3>
			<p><label><input type="checkbox" name="jab[dailyOffers]" value="1" <?php checked( $options['dailyOffers'] ); ?>> <?php esc_html_e( '登録商品の価格・セールを毎日確認する', 'jimmy-affiliate-box' ); ?></label></p>
			<p><?php esc_html_e( '通常は1日1回、終了日時が分かる商品セールでは終了時にも価格を確認します。', 'jimmy-affiliate-box' ); ?></p>
			<p><?php esc_html_e( '確認結果は商品一覧に表示します。公開カードには、同じ商品への発行済みリンクなど、公開条件を満たすECサイトの価格・セール情報を有効な間だけ反映します。', 'jimmy-affiliate-box' ); ?></p>
			<?php if ( ! $available ) : ?>
				<p><?php esc_html_e( '確認するECサイトを商品検索の設定で有効にしてください。', 'jimmy-affiliate-box' ); ?> <a href="<?php echo esc_url( ApiSettings::url() ); ?>"><?php esc_html_e( '商品検索の設定を開く', 'jimmy-affiliate-box' ); ?></a></p>
			<?php endif; ?>
			<div class="jab-actions">
				<button type="submit" form="jab-check-offers" class="button button-secondary"<?php disabled( ! $available ); ?>><?php esc_html_e( 'セール情報を今すぐ確認', 'jimmy-affiliate-box' ); ?></button>
				<?php if ( ! empty( $job['started'] ) && empty( $job['completed'] ) ) : ?>
					<a class="button" href="<?php echo esc_url( AdminUi::url( 'jab-settings' ) . '#jab-auto-offers' ); ?>"><?php esc_html_e( '状況を更新', 'jimmy-affiliate-box' ); ?></a>
				<?php endif; ?>
			</div>
			<?php if ( 'failed' === $notice ) : ?>
				<p role="alert"><?php esc_html_e( '確認を開始できませんでした。再度お試しください。', 'jimmy-affiliate-box' ); ?></p>
			<?php endif; ?>
			<?php if ( ! empty( $job['started'] ) ) : ?>
				<p role="status"><?php echo esc_html( empty( $job['completed'] ) ? __( '順番に確認中', 'jimmy-affiliate-box' ) : sprintf( __( '最終確認 %s', 'jimmy-affiliate-box' ), wp_date( 'Y/m/d H:i', $job['completed'] ) ) ); ?>
					<?php if ( ! empty( $job['manual'] ) ) : ?>
						<?php echo esc_html( sprintf( __( '｜照会 %1$d 件、価格あり %2$d 件、セール期間あり %3$d 件、未取得 %4$d 件', 'jimmy-affiliate-box' ), $job['checked'], $job['offers'], $job['sales'], $job['failed'] ) ); ?>
					<?php else : ?>
						<?php esc_html_e( '｜自動更新の取得状況は商品一覧で確認できます。', 'jimmy-affiliate-box' ); ?>
					<?php endif; ?>
				</p>
			<?php endif; ?>
		</div>
		<?php
	}

	private static function importStatus( int $id ): void {
		$source = get_post_meta( $id, Pochipp::SOURCE, true ) ? 'ポチップ' :
			( get_post_meta( $id, StoreLab::SOURCE, true ) ? 'StoreLab' : ( get_post_meta( $id, MoshimoImport::SOURCE, true ) ? 'もしもアフィリエイト' : '' ) );
		if ( ! $source ) {
			esc_html_e( '—', 'jimmy-affiliate-box' );
			return;
		}
		$product = Products::get( $id, true );
		$notes = (array) get_post_meta( $id, '_jab_import_review', true );
		$notes = array_filter( $notes, static fn ( $note ): bool => is_string( $note ) && '' !== $note );
		if ( ! empty( $product['images'] ) || ! empty( $product['imageUrls'] ) ) {
			unset( $notes['image'] );
		}
		printf( '<span class="jab-badge %s">%s</span><br>%s', $notes ? 'jab-badge-warn' : 'jab-badge-good', esc_html( $notes ? __( '要確認', 'jimmy-affiliate-box' ) : __( '取込済み', 'jimmy-affiliate-box' ) ), esc_html( $source ) );
		if ( $notes ) {
			?>
			<details><summary><?php esc_html_e( '確認する項目', 'jimmy-affiliate-box' ); ?></summary>
				<ul><?php foreach ( $notes as $note ) : ?><li><?php echo esc_html( $note ); ?></li><?php endforeach; ?></ul>
				<a href="<?php echo esc_url( get_edit_post_link( $id, 'raw' ) ); ?>"><?php esc_html_e( '商品を確認', 'jimmy-affiliate-box' ); ?></a>
			</details>
			<?php
		}
	}

	private static function offerStatus( int $id ): void {
		$statuses = Catalog::productStatus( Products::get( $id, true ) ?? array() ) + OfferRefresh::status( $id );
		if ( ! $statuses ) {
			esc_html_e( '未確認', 'jimmy-affiliate-box' );
			return;
		}
		$last = max( array_column( $statuses, 'at' ) );
		if ( $last ) {
			echo '<time>' . esc_html( wp_date( 'Y/m/d H:i', $last ) ) . '</time>';
		} else {
			esc_html_e( '更新中', 'jimmy-affiliate-box' );
		}
		?>
		<details><summary><?php esc_html_e( 'ECサイト別の結果', 'jimmy-affiliate-box' ); ?></summary>
			<ul>
			<?php foreach ( $statuses as $store => $status ) : ?>
				<li><?php echo esc_html( Model::labels()[ $store ] . ' · ' . match ( $status['state'] ) {
					'failed'    => __( '取得できませんでした', 'jimmy-affiliate-box' ),
					'pending'   => __( '商品情報を更新中', 'jimmy-affiliate-box' ),
					'retry'     => __( '再取得を予約済み', 'jimmy-affiliate-box' ),
					'settings'  => __( '商品検索APIの設定を確認してください', 'jimmy-affiliate-box' ),
					'unmatched' => __( '同じ商品を確認できませんでした', 'jimmy-affiliate-box' ),
					default     => ( $status['price'] ? __( '価格を取得', 'jimmy-affiliate-box' ) : __( '価格情報なし', 'jimmy-affiliate-box' ) ) . ( $status['sale'] ? __( '・セール期間あり', 'jimmy-affiliate-box' ) : '' ),
				} ); ?></li>
			<?php endforeach; ?>
			</ul>
		</details>
		<?php
	}

	private static function listingSummary( int $id ): void {
		$data = (array) get_post_meta( $id, Products::META, true );
		$settings = Model::settings();
		$design = array_replace( $settings['design'], $data['design'] ?? array() );
		$links = 0;
		foreach ( Model::mergeButtons( $settings['buttons'], $data['buttons'] ?? array() ) as $key => $button ) {
			if ( 'official' === $key && empty( $button['url'] ) ) {
				$button['url'] = $data['officialUrl'] ?? '';
			}
			if ( ! empty( $button['enabled'] ) ) {
				$link = Affiliate::link( $button, $key, $settings );
				$links += (int) ( $link['url'] || $link['html'] );
			}
		}
		echo '<div class="jab-list-content"><span class="jab-badge">' . esc_html( sprintf( __( '販売リンク %d', 'jimmy-affiliate-box' ), $links ) ) . '</span>';
		foreach ( array( 'coupon' => __( 'クーポン', 'jimmy-affiliate-box' ), 'sale' => __( 'セール', 'jimmy-affiliate-box' ) ) as $key => $label ) {
			$campaign = $data[ $key ] ?? array();
			if ( empty( $design[ 'show' . ucfirst( $key ) ] ) || ( empty( $campaign['title'] ) && empty( $campaign['code'] ) && empty( $campaign['discount'] ) ) ) {
				continue;
			}
			$start = Model::timestamp( $campaign['starts'] ?? '' );
			$end = Model::timestamp( $campaign['expires'] ?? '', true );
			$state = $end && time() > $end ? __( '終了', 'jimmy-affiliate-box' ) : ( $start && time() < $start ? __( '開始前', 'jimmy-affiliate-box' ) : '' );
			echo '<span class="jab-badge' . ( $state ? '' : ' jab-badge-good' ) . '">' . esc_html( $state ? $label . ' · ' . $state : $label ) . '</span>';
		}
		echo '</div>';
	}

	public static function filterProducts( string $type ): void {
		if ( Products::TYPE === $type ) {
			wp_dropdown_categories(
				array(
					'taxonomy'        => Products::CATEGORY,
					'name'            => Products::CATEGORY,
					'value_field'     => 'slug',
					'selected'        => sanitize_title( wp_unslash( $_GET[ Products::CATEGORY ] ?? '' ) ),
					'show_option_all' => __( 'すべての商品カテゴリ', 'jimmy-affiliate-box' ),
				)
			);
			if ( current_user_can( 'manage_options' ) ) {
				echo '<a class="button" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=jab_products_csv' ), 'jab_products_csv' ) ) . '">CSV</a>';
			}
		}
	}

	public static function searchFields( string $search, \WP_Query $query ): string {
		global $wpdb;
		if ( Products::TYPE !== $query->get( 'post_type' ) || ! is_admin() || ! $search || ! $query->get( 's' ) ) {
			return $search;
		}
		$like = '%' . $wpdb->esc_like( (string) $query->get( 's' ) ) . '%';
		return ' AND ( ' . preg_replace( '/^\s*AND\s+/', '', $search, 1 ) . $wpdb->prepare( " OR EXISTS (SELECT 1 FROM $wpdb->postmeta WHERE post_id = $wpdb->posts.ID AND meta_key = '_jab_search' AND meta_value LIKE %s))", $like );
	}

	public static function rowActions( array $actions, \WP_Post $post ): array {
		if ( Products::TYPE === $post->post_type && current_user_can( 'edit_post', $post->ID ) ) {
			$actions['jab_usage'] = '<a href="' . esc_url( admin_url( self::MENU . '&page=jab-usage&product=' . $post->ID ) ) . '">' . esc_html__( '使用記事', 'jimmy-affiliate-box' ) . '</a>';
			if ( current_user_can( 'publish_jab_products' ) ) {
				$actions['jab_duplicate'] = '<a href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=jab_duplicate&product=' . $post->ID ), 'jab_duplicate_' . $post->ID ) ) . '">' . esc_html__( '複製', 'jimmy-affiliate-box' ) . '</a>';
			}
		}
		return $actions;
	}

	public static function duplicate(): void {
		$id = absint( $_GET['product'] ?? 0 );
		check_admin_referer( 'jab_duplicate_' . $id );
		$product = Products::get( $id, true );
		if ( ! $product || ! current_user_can( 'publish_jab_products' ) ) {
			wp_die( esc_html__( '複製権限がありません。', 'jimmy-affiliate-box' ), '', array( 'response' => 403 ) );
		}
		$product['name'] .= __( '（複製）', 'jimmy-affiliate-box' );
		$new              = Products::write( 0, $product );
		if ( is_wp_error( $new ) ) {
			wp_die( esc_html( $new->get_error_message() ) );
		}
		$terms = wp_get_object_terms( $id, Products::CATEGORY, array( 'fields' => 'ids' ) );
		if ( is_array( $terms ) ) {
			wp_set_object_terms( $new, array_map( 'intval', $terms ), Products::CATEGORY );
		}
		wp_safe_redirect( get_edit_post_link( $new, 'raw' ) );
		exit;
	}

	public static function bulkActions( array $actions ): array {
		$actions['jab_show_store'] = __( '販売ボタンを既定に戻す', 'jimmy-affiliate-box' );
		$actions['jab_hide_store'] = __( '販売ボタンをすべて非表示', 'jimmy-affiliate-box' );
		$actions['jab_moshimo_imported'] = __( '選択した移行商品の通常リンクにもしもを適用', 'jimmy-affiliate-box' );
		return $actions;
	}

	public static function bulkEdit( string $url, string $action, array $ids ): string {
		if ( ! in_array( $action, array( 'jab_show_store', 'jab_hide_store', 'jab_moshimo_imported' ), true ) ) {
			return $url;
		}
		$updated = 0;
		foreach ( $ids as $id ) {
			$product = Products::get( (int) $id, true );
			if ( ! $product ) {
				continue;
			}
			if ( 'jab_moshimo_imported' === $action ) {
				if ( Products::imported( (int) $id ) ) {
					$buttons = Affiliate::importedButtons( $product['buttons'] ?? array(), Model::settings() );
					if ( $buttons !== ( $product['buttons'] ?? array() ) ) {
						$product['buttons'] = $buttons;
						$result = Products::write( (int) $id, $product );
						$updated += (int) ! is_wp_error( $result );
					}
				}
				continue;
			}
			foreach ( Model::mergeButtons( Model::settings()['buttons'], $product['buttons'] ?? array() ) as $key => $button ) {
				if ( 'jab_hide_store' === $action ) {
					$product['buttons'][ $key ]['enabled'] = false;
				} else {
					unset( $product['buttons'][ $key ]['enabled'] );
				}
			}
			Products::write( (int) $id, $product );
		}
		return 'jab_moshimo_imported' === $action ? add_query_arg( 'jab-moshimo-updated', $updated, $url ) : $url;
	}

	public static function usagePage(): void {
		$id = absint( $_GET['product'] ?? 0 );
		if ( ! current_user_can( 'edit_post', $id ) || Products::TYPE !== get_post_type( $id ) ) {
			wp_die( esc_html__( '使用記事を表示する権限がありません。', 'jimmy-affiliate-box' ), '', array( 'response' => 403 ) );
		}
		$cursor = absint( $_GET['after'] ?? 0 );
		$posts  = Content::candidates( 'jimmy-affiliate-box/product', 'jimmy_affiliate_box', $cursor, 100, true );
		$used   = array_filter( $posts, static fn ( object $post ): bool => current_user_can( 'edit_post', $post->ID ) && Content::uses( $post->post_content, $id ) );
		?>
		<div class="wrap jab-workspace">
			<?php AdminUi::heading( '', __( '使用記事', 'jimmy-affiliate-box' ), '#' . $id . ' · ' . get_the_title( $id ) ); ?>
			<section class="jab-card">
				<div class="jab-card-head">
					<h2><?php esc_html_e( '商品ボックスを掲載している記事', 'jimmy-affiliate-box' ); ?></h2>
					<a class="button" href="<?php echo esc_url( get_edit_post_link( $id, 'raw' ) ); ?>"><?php esc_html_e( '商品を編集', 'jimmy-affiliate-box' ); ?></a>
				</div>
				<?php if ( $used ) : ?>
					<ul class="jab-linked-list">
						<?php foreach ( $used as $post ) : ?>
							<li><a href="<?php echo esc_url( get_edit_post_link( $post->ID, 'raw' ) ); ?>"><?php echo esc_html( get_the_title( $post->ID ) ); ?></a><span class="jab-muted">#<?php echo esc_html( (string) $post->ID ); ?></span></li>
						<?php endforeach; ?>
					</ul>
				<?php else : ?>
					<p class="jab-empty"><?php esc_html_e( '今回の確認範囲には、この商品を掲載した記事が見つかりませんでした。', 'jimmy-affiliate-box' ); ?></p>
				<?php endif; ?>
				<?php if ( count( $posts ) === 100 ) : ?>
					<a class="button" href="<?php echo esc_url( AdminUi::url( 'jab-usage', array( 'product' => $id, 'after' => end( $posts )->ID ) ) ); ?>"><?php esc_html_e( '次の100候補を確認', 'jimmy-affiliate-box' ); ?></a>
				<?php endif; ?>
			</section>
		</div>
		<?php
	}

	public static function csv( string $name ) {
		nocache_headers();
		header( 'Content-Type: text/csv; charset=UTF-8' );
		header( 'Content-Disposition: attachment; filename="' . $name . '"' );
		$stream = fopen( 'php://output', 'wb' );
		fwrite( $stream, "\xEF\xBB\xBF" );
		return $stream;
	}

	public static function csvRow( $stream, array $row ): void {
		fputcsv(
			$stream,
			array_map(
				static function ( $value ): string {
					$value = (string) $value;
					return preg_match( '/^(?:[\x00-\x20]*[=+@-]|[\t\r\n])/', $value ) ? "'" . $value : $value;
				},
				$row
			),
			',',
			'"',
			''
		);
	}

	public static function productExport(): void {
		self::requireAdmin( 'jab_products_csv' );
		$stream = self::csv( 'jimmy-affiliate-box-products.csv' );
		self::csvRow( $stream, array_merge( array( 'id', 'name', 'categories', 'created_gmt', 'modified_gmt' ), Model::PRODUCT_FIELDS, array( 'buttons', 'design', 'coupon', 'sale', 'buttonSales' ) ) );
		$page = 0;
		do {
			$ids = get_posts(
				array(
					'post_type'      => Products::TYPE,
					'post_status'    => array( 'publish', 'private', 'draft', 'pending' ),
					'posts_per_page' => 100,
					'paged'          => ++$page,
					'fields'         => 'ids',
					'orderby'        => 'ID',
					'order'          => 'ASC',
				)
			);
			foreach ( $ids as $id ) {
				$product = Products::get( $id, true );
				if ( ! $product ) {
					continue;
				}
				$terms = wp_get_object_terms( $id, Products::CATEGORY, array( 'fields' => 'names' ) );
				$row   = array( $id, $product['name'], is_array( $terms ) ? implode( ', ', $terms ) : '', get_post_field( 'post_date_gmt', $id ), get_post_field( 'post_modified_gmt', $id ) );
				foreach ( array_merge( Model::PRODUCT_FIELDS, array( 'buttons', 'design', 'coupon', 'sale', 'buttonSales' ) ) as $field ) {
					$value = $product[ $field ] ?? '';
					$row[] = is_array( $value ) ? wp_json_encode( $value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) : $value;
				}
				self::csvRow( $stream, $row );
			}
		} while ( count( $ids ) === 100 );
		exit;
	}
}
