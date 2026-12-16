<?php
namespace Jimmy\AffiliateBox;

defined( 'ABSPATH' ) || exit;

final class Products {
	public const TYPE     = 'jab_product';
	public const CATEGORY = 'jab_category';
	public const META     = '_jab_product';

	public static function register(): void {
		$labels = AdminUi::labels();
		register_post_type(
			self::TYPE,
			array(
				'labels'              => array(
					'name'          => $labels[''],
					'menu_name'     => __( 'Affiliate Box', 'jimmy-affiliate-box' ),
					'singular_name' => __( '商品', 'jimmy-affiliate-box' ),
					'all_items'     => $labels[''],
					'add_new'       => $labels['new'],
					'add_new_item'  => $labels['new'],
					'edit_item'     => __( '商品を編集', 'jimmy-affiliate-box' ),
				),
				'public'              => false,
				'show_ui'             => true,
				'show_in_menu'        => true,
				'show_in_rest'        => false,
				'query_var'           => false,
				'rewrite'             => false,
				'exclude_from_search' => true,
				'menu_icon'           => 'dashicons-cart',
				'menu_position'       => 25,
				'supports'            => array( 'title' ),
				'capability_type'     => array( 'jab_product', 'jab_products' ),
				'map_meta_cap'        => true,
			)
		);
		register_taxonomy(
			self::CATEGORY,
			self::TYPE,
			array(
				'label'             => $labels['category'],
				'public'            => false,
				'show_ui'           => true,
				'show_admin_column' => true,
				'hierarchical'      => true,
				'capabilities'      => array( 'assign_terms' => 'edit_jab_products' ),
			)
		);
	}

	public static function grantCapabilities(): void {
		$role = get_role( 'administrator' );
		if ( ! $role ) {
			return;
		}
		foreach ( array( 'edit', 'edit_others', 'edit_published', 'edit_private', 'publish', 'read_private', 'delete', 'delete_others', 'delete_private', 'delete_published' ) as $verb ) {
			$role->add_cap( $verb . '_jab_products' );
		}
	}

	public static function get( int $id, bool $editable = false ): ?array {
		$post = get_post( $id );
		if ( ! $post || self::TYPE !== $post->post_type || ( $editable ? ! current_user_can( 'edit_post', $id ) : 'publish' !== $post->post_status || '' !== $post->post_password ) ) {
			return null;
		}
		$data = get_post_meta( $id, self::META, true );
		return array(
			'id'       => $id,
			'name'     => 'auto-draft' === $post->post_status ? '' : $post->post_title,
			'revision' => self::revision( $post, $data ),
			'storeLabImported' => (bool) get_post_meta( $id, StoreLab::SOURCE, true ),
			'visibility' => '' !== $post->post_password ? 'protected' : $post->post_status,
		) + ( is_array( $data ) ? $data : array() );
	}

	public static function imported( int $id ): bool {
		return $id > 0 && (bool) ( get_post_meta( $id, StoreLab::SOURCE, true ) || get_post_meta( $id, Pochipp::SOURCE, true ) );
	}

	public static function fallbackName( array $product ): string {
		if ( ! empty( $product['displayName'] ) ) {
			return $product['displayName'];
		}
		$name = $product['name'] ?? '';
		if ( $name && ! preg_match( '~^(?:Amazon|楽天市場|Yahoo!ショッピング|AliExpress)\s*/\s*\S+$~uD', $name ) ) {
			return $name;
		}
		return $product['keywords'] ?? '';
	}

	private static function revision( \WP_Post $post, mixed $data ): string {
		$terms = wp_get_object_terms( $post->ID, self::CATEGORY, array( 'fields' => 'ids', 'orderby' => 'term_id' ) );
		return hash( 'sha256', serialize( array( $post->post_title, $data, is_array( $terms ) ? $terms : array() ) ) );
	}

	public static function sanitize( array $input, bool $allowSnippet ): array {
		$output = array();
		foreach ( Model::PRODUCT_FIELDS as $key ) {
			$value = $input[ $key ] ?? '';
			switch ( $key ) {
				case 'images':
					$ids            = array_map( 'absint', is_array( $value ) ? $value : explode( ',', (string) $value ) );
					$output[ $key ] = array_values( array_unique( array_filter( array_slice( $ids, 0, 12 ), 'wp_attachment_is_image' ) ) );
					break;
				case 'imageUrls':
					$urls           = is_array( $value ) ? $value : preg_split( '/\R/', (string) $value );
					$output[ $key ] = array_values( array_unique( array_filter( array_map( array( Model::class, 'url' ), array_slice( $urls, 0, 12 ) ) ) ) );
					break;
				case 'description':
					$output[ $key ] = is_string( $value ) ? sanitize_textarea_field( $value ) : '';
					break;
				case 'officialUrl':
				case 'reviewUrl':
					$output[ $key ] = Model::url( $value );
					break;
				case 'asin':
					$asin           = strtoupper( Model::text( $value ) );
					$output[ $key ] = preg_match( '/^[A-Z0-9]{10}$/D', $asin ) ? $asin : '';
					break;
				case 'jan':
					$jan            = Model::text( $value );
					$output[ $key ] = preg_match( '/^(?:\d{8}|\d{13})$/D', $jan ) ? $jan : '';
					break;
				case 'aliexpressId':
					$ali_id = Model::text( $value );
					$output[ $key ] = preg_match( '/^[0-9]{5,24}$/D', $ali_id ) ? $ali_id : '';
					break;
				default:
					$output[ $key ] = Model::text( $value );
			}
		}
		$output['buttons'] = Model::buttons( $input['buttons'] ?? array(), $allowSnippet );
		$provider          = $input['catalogProvider'] ?? '';
		$output['catalogProvider'] = is_string( $provider ) && isset( Catalog::FIELDS[ $provider ] ) ? $provider : '';
		$sources = (array) ( $input['catalogSources'] ?? array() );
		$output['catalogSources'] = array_values( array_filter( array_keys( Catalog::FIELDS ), static fn ( string $source ): bool => in_array( $source, $sources, true ) ) );
		$output['catalogTitle'] = Model::bool( $input['catalogTitle'] ?? false );
		$output['manual'] = Model::bool( $input['manual'] ?? false );
		$output['manualPriceVisible'] = Model::bool( $input['manualPriceVisible'] ?? false );
		$amount = $input['manualPrice'] ?? '';
		$output['manualPrice'] = is_scalar( $amount ) && preg_match( '/^[0-9]{1,9}$/D', (string) $amount ) ? (string) (int) $amount : '';
		if ( $output['manual'] ) {
			$output['catalogProvider'] = '';
			$output['catalogSources'] = array();
			$output['catalogTitle'] = false;
		}
		$output['design']  = Model::design( $input['design'] ?? array() );
		$output['storeSaleVisibility'] = Model::storeSaleVisibility( $input['storeSaleVisibility'] ?? array() );
		$output['variants'] = $output['manual'] ? array() : Variants::sanitize( $input['variants'] ?? array() );
		$output['variantDefault'] = Model::text( $input['variantDefault'] ?? $output['asin'] );
		$output['variantSwatches'] = Variants::swatches( $input['variantSwatches'] ?? array(), $output['variants'] );
		$format = $input['colorFormat'] ?? '';
		$output['colorFormat'] = in_array( $format, array( 'dot', 'name', 'both' ), true ) ? $format : 'both';
		foreach ( array( 'coupon', 'sale' ) as $type ) {
			$output[ $type ] = Model::campaign( (array) ( $input[ $type ] ?? array() ) );
		}
		$output['buttonSales'] = array();
		foreach ( array_intersect_key( (array) ( $input['buttonSales'] ?? array() ), $output['buttons'] ) as $key => $entry ) {
			$campaign = Model::campaign( (array) $entry );
			$start = Model::timestamp( $campaign['starts'] );
			$end = Model::timestamp( $campaign['expires'], true );
			$has_discount = Model::discount( $campaign['regularPrice'] ?? 0, $campaign['salePrice'] ?? 0 );
			if ( ( $campaign['title'] || $has_discount ) && $start && $end && $start < $end ) {
				$output['buttonSales'][ $key ] = $campaign;
			}
		}
		return $output;
	}

	/** Sanitize a card stored with a post. Official HTML belongs in a registered product. */
	public static function articleCard( array $input ): array {
		$name = Model::text( $input['name'] ?? '' );
		if ( '' === $name ) {
			return array();
		}
		$product = array( 'name' => $name ) + self::sanitize( $input, false );
		$reference = absint( $input['libraryPhotoSource'] ?? 0 );
		if ( $reference && self::libraryPhoto( $product, $reference ) ) {
			$product['libraryPhotoSource'] = $reference;
		}
		return $product;
	}

	public static function campaignError( array $product, array $input ): ?\WP_Error {
		foreach ( array( 'coupon', 'sale' ) as $type ) {
			$campaign = $product[ $type ];
			$start    = Model::timestamp( $campaign['starts'] );
			$end      = Model::timestamp( $campaign['expires'], true );
			if ( ( $campaign['starts'] && null === $start ) || ( $campaign['expires'] && null === $end ) || ( $start && $end && $start > $end ) ) {
				return new \WP_Error( 'jab_date', __( 'クーポン・セールの期間を確認してください。', 'jimmy-affiliate-box' ) );
			}
			if ( 'sale' === $type && ( ! empty( $input['sale']['regularPrice'] ) || ! empty( $input['sale']['salePrice'] ) )
				&& ( ! $end || ! Model::discount( $campaign['regularPrice'] ?? 0, $campaign['salePrice'] ?? 0 ) ) ) {
				return new \WP_Error( 'jab_sale_prices', __( '割引を表示するには、通常価格より低いセール価格と終了日時を入力してください。', 'jimmy-affiliate-box' ) );
			}
		}
		return null;
	}

	/** Reuse a published product's media for a matching seller ID or verified GTIN. */
	public static function libraryPhoto( array $product, int $source ): array {
		$field = self::listingField( $product );
		if ( ! $field || ! $source || $source === (int) ( $product['id'] ?? 0 ) ) {
			return array();
		}
		$donor = self::get( $source );
		if ( ! $donor ) {
			return array();
		}
		$jan        = $product['jan'] ?? '';
		$donor_jan  = $donor['jan'] ?? '';
		$donor_item = $donor[ $field ] ?? '';
		if ( ( $jan && $donor_jan && $jan !== $donor_jan )
			|| ( $donor_item && $donor_item !== $product[ $field ] )
			|| ( ! $donor_item && ( $donor_jan !== $jan || ! Search::validGtin( $jan ) ) ) ) {
			return array();
		}
		$image = absint( $donor['images'][0] ?? 0 );
		if ( ! $image || ! wp_attachment_is_image( $image ) ) {
			return array();
		}
		return array(
			'image' => $image,
			'name'  => ( $donor['displayName'] ?? '' ) ?: ( empty( $donor['catalogTitle'] ) ? $donor['name'] : '' ),
			'maker' => $donor['maker'] ?? '',
		);
	}

	private static function listingField( array $product ): string {
		$key = Catalog::FIELDS[ $product['catalogProvider'] ?? '' ] ?? '';
		return ! empty( $product[ $key ] ) ? $key : '';
	}

	public static function findLibraryPhoto( array $product, int $id, int $previous ): int {
		$field = self::listingField( $product );
		if ( ! $field || ! empty( $product['images'] ) || empty( $product['catalogTitle'] ) ) {
			return 0;
		}
		if ( $previous && $previous !== $id && self::libraryPhoto( $product, $previous ) ) {
			return $previous;
		}
		$identifiers = array( $product[ $field ] );
		if ( Search::validGtin( $product['jan'] ?? '' ) ) {
			$identifiers[] = $product['jan'];
		}
		foreach ( array_unique( $identifiers ) as $identifier ) {
			$page = 0;
			do {
				$candidates = get_posts( array(
					'post_type' => self::TYPE, 'post_status' => 'publish', 'has_password' => false,
					'posts_per_page' => 30, 'paged' => ++$page, 'orderby' => 'ID', 'order' => 'DESC', 'fields' => 'ids',
					'meta_key' => '_jab_search', 'meta_value' => $identifier, 'meta_compare' => 'LIKE',
				) );
				foreach ( $candidates as $candidate ) {
					if ( $candidate !== $id && self::libraryPhoto( $product, $candidate ) ) {
						return $candidate;
					}
				}
			} while ( count( $candidates ) === 30 );
		}
		return 0;
	}

	public static function write( int $id, array $input, int $source = 0, string $moshimo_source = '', bool $publish = false, string $pochipp_source = '', ?array $categories = null ): int|\WP_Error {
		$design = Model::design( $input['design'] ?? array() );
		if ( 'flyer_dates' === ( $design['displayMode'] ?? '' ) && ! Flyer::window( $design )[1] ) {
			return new \WP_Error( 'jab_flyer_dates', __( 'チラシ風の開始日時と、開始以降の終了日時を設定してください。', 'jimmy-affiliate-box' ) );
		}
		global $wpdb;
		$lock = $id ? DatabaseLock::acquire( 'product:' . $id ) : null;
		if ( $id && ! $lock ) {
			return new \WP_Error( 'jab_busy', __( '商品データの保存処理が実行中です。少し待って再試行してください。', 'jimmy-affiliate-box' ) );
		}
		$saved = $id;
		$committed = false;
		$started = false;
		try {
			$started = false !== $wpdb->query( 'START TRANSACTION' );
			if ( ! $started ) {
				return new \WP_Error( 'jab_storage', __( '商品を保存できませんでした。少し待って再試行してください。', 'jimmy-affiliate-box' ) );
			}
			$result = self::save( $id, $input, $source, $moshimo_source, $publish, $pochipp_source, $categories, $saved );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			$committed = false !== $wpdb->query( 'COMMIT' );
			if ( ! $committed ) {
				return new \WP_Error( 'jab_storage', __( '保存結果を確認できませんでした。商品を開き直してください。', 'jimmy-affiliate-box' ) );
			}
		} finally {
			if ( $started && ! $committed ) {
				$wpdb->query( 'ROLLBACK' );
			}
			if ( $saved ) {
				wp_cache_delete( $saved, 'posts' );
				wp_cache_delete( $saved, 'post_meta' );
				clean_object_term_cache( $saved, self::TYPE );
			}
			if ( $lock ) {
				DatabaseLock::release( $lock );
			}
		}
		Catalog::watchProduct( (array) get_post_meta( $result, self::META, true ) );
		do_action( 'jab_product_updated_v1', $result );
		return $result;
	}

	private static function save( int $id, array $input, int $source, string $moshimo_source, bool $publish, string $pochipp_source, ?array $categories, int &$saved ): int|\WP_Error {
		$name = Model::text( $input['name'] ?? '' );
		if ( '' === $name ) {
			return new \WP_Error( 'jab_name', __( '商品名を入力してください。', 'jimmy-affiliate-box' ) );
		}
		$existing = $id ? self::get( $id, true ) : null;
		if ( ( $id && ! $existing ) || ( ! $id && ! current_user_can( 'publish_jab_products' ) ) ) {
			return new \WP_Error( 'jab_permission', __( '商品の保存権限がありません。', 'jimmy-affiliate-box' ) );
		}
		if ( $existing && ( $input['revision'] ?? '' ) !== $existing['revision'] ) {
			return new \WP_Error( 'jab_conflict', __( '商品が別の画面で更新されました。再読み込みしてください。', 'jimmy-affiliate-box' ) );
		}
		if ( $publish && $existing && ( ! current_user_can( 'publish_jab_products' ) || ! in_array( $existing['visibility'], array( 'auto-draft', 'draft', 'pending', 'publish' ), true ) ) ) {
			return new \WP_Error( 'jab_publication', __( '商品の公開権限または公開状態を確認してください。', 'jimmy-affiliate-box' ) );
		}

		$allow_snippet = current_user_can( 'manage_options' ) && current_user_can( 'unfiltered_html' );
		if ( $allow_snippet ) {
			foreach ( (array) ( $input['buttons'] ?? array() ) as $row ) {
				if ( ! empty( $row['snippet'] ) && ( ! is_string( $row['snippet'] ) || ! Affiliate::snippet( $row['snippet'] ) ) ) {
					return new \WP_Error( 'jab_ad', __( '広告コードが対応形式と一致しません。公式コードはカスタムHTMLブロックにも掲載できます。', 'jimmy-affiliate-box' ) );
				}
			}
		}
		$data = self::sanitize( $input, $allow_snippet );
		$reference = self::findLibraryPhoto( $data, $id, (int) ( $existing['libraryPhotoSource'] ?? 0 ) );
		if ( $reference ) {
			$data['libraryPhotoSource'] = $reference;
		}
		if ( ! $allow_snippet && $existing ) {
			foreach ( $existing['buttons'] ?? array() as $key => $button ) {
				if ( isset( $button['snippet'] ) ) {
					$data['buttons'][ $key ]['snippet'] = $button['snippet'];
				}
			}
		}
		$error = self::campaignError( $data, $input );
		if ( $error ) {
			return $error;
		}
		$new_status = '';
		if ( $id ) {
			$result = $id;
			update_post_meta( $id, self::META, wp_slash( $data ) );
			if ( $publish || ( 'auto-draft' === $existing['visibility'] && current_user_can( 'publish_jab_products' ) ) ) {
				$new_status = 'publish';
			} elseif ( 'auto-draft' === $existing['visibility'] ) {
				$new_status = 'draft';
			}
		} else {
			$post = array(
				'post_type' => self::TYPE,
				'post_title' => $name,
				'post_status' => 'draft',
				'meta_input' => array( self::META => $data ),
			);
			if ( $source ) {
				$post['meta_input'][ StoreLab::SOURCE ] = $source;
			}
			if ( $moshimo_source ) {
				$post['meta_input'][ MoshimoImport::SOURCE ] = $moshimo_source;
			}
			if ( $pochipp_source ) {
				$post['meta_input'][ Pochipp::SOURCE ] = $pochipp_source;
			}
			$result = wp_insert_post( wp_slash( $post ), true );
			$new_status = 'publish';
		}
		if ( ! is_wp_error( $result ) && get_post_meta( $result, self::META, true ) !== $data ) {
			$saved = $result;
			return new \WP_Error( 'jab_meta', __( '商品情報の保存結果を確認できませんでした。', 'jimmy-affiliate-box' ) );
		}
		if ( ! is_wp_error( $result ) ) {
			$saved = $result;
			if ( null !== $categories ) {
				$taxonomy = get_taxonomy( self::CATEGORY );
				if ( ! $taxonomy || ! current_user_can( $taxonomy->cap->assign_terms ) ) {
					return new \WP_Error( 'jab_categories', __( '商品カテゴリを変更する権限がありません。', 'jimmy-affiliate-box' ) );
				}
				$terms = wp_set_object_terms( $result, $categories, self::CATEGORY );
				if ( is_wp_error( $terms ) || count( $terms ) !== count( $categories ) ) {
					return new \WP_Error( 'jab_categories', __( '商品カテゴリを保存できませんでした。選択内容を確認してください。', 'jimmy-affiliate-box' ) );
				}
			}
			update_post_meta( $result, '_jab_search', wp_slash( implode( ' ', array_intersect_key( $data, array_flip( array( 'displayName', 'maker', 'model', 'asin', 'jan', 'rakutenId', 'yahooId', 'aliexpressId', 'keywords', 'officialUrl' ) ) ) ) . ' ' . implode( ' ', array_column( $data['buttons'], 'url' ) ) ) );
			$update = array( 'ID' => $result, 'post_title' => $name );
			if ( $new_status ) {
				$update['post_status'] = $new_status;
			}
			$result = wp_update_post( wp_slash( $update ), true );
			if ( ! is_wp_error( $result ) && ( $name !== get_post_field( 'post_title', $result, 'raw' ) || ( $new_status && $new_status !== get_post_status( $result ) ) ) ) {
				return new \WP_Error( 'jab_publication', __( '商品の保存状態を確認できませんでした。画面を開き直してください。', 'jimmy-affiliate-box' ) );
			}
		}
		return $result;
	}
}
