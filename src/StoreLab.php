<?php
namespace Jimmy\AffiliateBox;

defined( 'ABSPATH' ) || exit;

final class StoreLab {
	public const VERSION  = '2026.11.3';
	public const TYPE     = 'storelab';
	public const TAXONOMY = 'storelab_category';
	public const BLOCK    = 'storelab/product-link';
	public const TAG      = 'storelab';
	public const SOURCE   = '_jab_storelab_source';

	public static function available(): bool {
		return defined( 'STORELAB_VERSION' ) && self::VERSION === STORELAB_VERSION && class_exists( '\StoreLab_Card' ) && class_exists( '\StoreLab_Meta_Fields' );
	}

	public static function resolve( array $attrs ): int {
		$id = absint( $attrs['productId'] ?? 0 );
		if ( self::TYPE === get_post_type( $id ) ) {
			return $id;
		}
		$slug = sanitize_title( $attrs['productSlug'] ?? '' );
		if ( $slug ) {
			$record = get_page_by_path( $slug, OBJECT, self::TYPE );
			return $record ? (int) $record->ID : 0;
		}
		return 0;
	}

	public static function candidates( int $cursor, int $limit ): array {
		global $wpdb;
		return array_map(
			'intval',
			$wpdb->get_col(
				$wpdb->prepare(
					"SELECT ID FROM $wpdb->posts WHERE post_type=%s AND post_status NOT IN ('trash','auto-draft') AND ID>%d ORDER BY ID LIMIT %d",
					self::TYPE,
					$cursor,
					$limit
				)
			)
		);
	}

	public static function product( int $id, bool $library_only = false ): array|\WP_Error {
		$source = get_post( $id );
		if ( ! self::available() || ! $source || self::TYPE !== $source->post_type || ! \StoreLab_Helpers::is_public_card( $source ) ) {
			return new \WP_Error( 'jab_missing', __( '対応版で商品が公開されていません。', 'jimmy-affiliate-box' ) );
		}
		$meta     = \StoreLab_Meta_Fields::get_product_data( $id );
		$options  = \StoreLab::get_option();
		$captured = array();
		$filter   = static function ( array $data, $product_id ) use ( &$captured, $id ): array {
			if ( $id === (int) $product_id ) {
				$captured = $data;
			}
			return $data;
		};
		add_filter( 'storelab_template_data', $filter, PHP_INT_MAX, 2 );
		try {
			$html = \StoreLab_Card::render( $id );
		} finally {
			remove_filter( 'storelab_template_data', $filter, PHP_INT_MAX );
		}
		$buttons  = array();
		$keys     = array( 'amazon', 'rakuten', 'yahoo', 'official' );
		$custom   = 0;
		$warnings = array();
		$urls     = self::buttonUrls( $html, false );
		$expected = array();
		$incomplete = false;
		$data     = array(
			'name'        => $source->post_title,
			'description' => $meta['subtitle'] ?? '',
			'keywords'    => $meta['search_keyword'] ?? '',
			'asin'        => $meta['amazon_item_id'] ?? '',
			'rakutenId'   => $meta['rakuten_item_id'] ?? '',
			'yahooId'     => $meta['yahoo_item_id'] ?? '',
			'design'      => array(
				'showPrice' => true,
				'showImage' => true,
				'radius'    => (int) ( $options['btn_radius'] ?? 12 ),
			),
		);
		foreach ( array_unique( array_merge( $keys, array_keys( Model::settings()['buttons'] ) ) ) as $key ) {
			if ( 'aliexpress' === $key ) {
				continue;
			}
			$saved_url       = Model::url( $meta[ $key . '_url' ] ?? '' );
			$sponsored       = $saved_url && self::sponsored( $key, $saved_url, $meta );
			$buttons[ $key ] = array(
				'enabled'      => false,
				'mode'         => $sponsored ? 'custom' : 'normal',
				'order'        => 90 + count( $buttons ),
				'url'          => $sponsored ? '' : $saved_url,
				'affiliateUrl' => $sponsored ? $saved_url : '',
				'permitted'    => $sponsored,
			);
		}
		foreach ( (array) ( $captured['buttons'] ?? array() ) as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			$store = $entry['store'] ?? '';
			if ( 'mercari' === $store && empty( $entry['is_custom'] ) ) {
				if ( ! $library_only ) {
					return new \WP_Error( 'jab_link', __( '元の記事に移行対象外の販売ボタンがあるため、差し替えを保留します。', 'jimmy-affiliate-box' ) );
				}
				$warnings['unsupported-button'] = __( '移行対象外の販売ボタンがありました。移行元のカードに残しています。', 'jimmy-affiliate-box' );
				$original = Model::url( $entry['url'] ?? '' );
				$position = array_search( $original, $urls, true );
				if ( false !== $position ) {
					array_splice( $urls, $position, 1 );
				} else {
					$incomplete = true;
				}
				continue;
			}
			$key   = in_array( $store, $keys, true ) && empty( $entry['is_custom'] ) ? $store : 'custom-' . ++$custom;
			if ( $custom > 15 || ( 'yahoo' === $store && \StoreLab_Meta_Fields::vc_pid_active( $options ) ) ) {
				if ( $library_only ) {
					$incomplete = true;
					continue;
				}
				return new \WP_Error( 'jab_link', __( 'LinkSwitch依存のYahoo!リンク、またはボタン上限超過です。記事を変換せず、登録済み広告URLを個別に確認してください。', 'jimmy-affiliate-box' ) );
			}
			$url = Model::url( $entry['url'] ?? '' );
			if ( ! $url ) {
				if ( $library_only ) {
					$incomplete = true;
					continue;
				}
				return new \WP_Error( 'jab_link', __( '有効な販売リンクを確定できませんでした。', 'jimmy-affiliate-box' ) );
			}
			$expected[]      = $url;
			$sponsored       = self::sponsored( $store, $url, $meta );
			$buttons[ $key ] = array(
				'enabled'      => true,
				'order'        => count( $expected ),
				'label'        => $entry['text'] ?? $store,
				'mode'         => $sponsored ? 'custom' : 'normal',
				'url'          => Model::url( $meta[ $store . '_url' ] ?? '' ) ?: ( $sponsored ? '' : $url ),
				'affiliateUrl' => $sponsored ? $url : '',
				'permitted'    => $sponsored,
				'bg'           => $entry['color'] ?? '',
				'icon'         => false,
			);
			if ( ! $sponsored ) {
				$buttons[ $key ]['url'] = $url;
			}
		}
		if ( $incomplete || ! $expected || $urls !== $expected ) {
			if ( ! $library_only ) {
				return new \WP_Error( 'jab_link', __( '元カードの公開ボタンとURLを一致させられませんでした。記事は変換しません。', 'jimmy-affiliate-box' ) );
			}
			foreach ( $buttons as &$button ) {
				$button['enabled'] = false;
			}
			unset( $button );
			$urls       = array();
			$warnings[] = __( '販売リンクは要確認です。商品情報を取り込み、販売ボタンを非表示にします。', 'jimmy-affiliate-box' );
		}
		$data['buttons'] = $buttons;
		$attachment      = absint( $meta['custom_image_id'] ?? 0 );
		if ( ! $attachment && empty( $meta['default_image_key'] ) ) {
			$attachment = get_post_thumbnail_id( $id );
		}
		if ( $attachment && wp_attachment_is_image( $attachment ) ) {
			$data['images'] = array( $attachment );
		} elseif ( empty( $meta['default_image_key'] ) ) {
			$sources = array();
			foreach ( array( 'rakuten' => 'rakutenId', 'amazon' => 'asin' ) as $store => $id_field ) {
				if ( ! empty( $data[ $id_field ] ) && ! empty( $buttons[ $store ]['enabled'] ) && ! empty( $buttons[ $store ]['permitted'] ) ) {
					$sources[] = $store;
				}
			}
			$data['catalogSources'] = $sources;
			if ( ! empty( $meta['thumbnail_url'] ) ) {
				$warnings[] = __( '外部画像は公開条件を満たす販売先から再取得できます。移行後のプレビューで画像を確認してください。', 'jimmy-affiliate-box' );
			}
		}
		if ( ! empty( $captured['show_review_link'] ) ) {
			$data['reviewUrl'] = Model::url( $captured['review_link_url'] ?? '' );
		}
		if ( ! empty( $meta['coupon_code'] ) && empty( $meta['coupon_paused'] ) ) {
			$campaign = self::coupon( $captured, $meta );
			if ( $campaign ) {
				$data['coupon'] = $campaign;
			} else {
				$warnings[] = __( 'クーポンが保存されています。表示条件または遷移先を手動確認してください。', 'jimmy-affiliate-box' );
			}
		}
		if ( ! empty( $captured['event_active'] ) || array_filter( (array) ( $captured['buttons'] ?? array() ), static fn ( $row ): bool => ! empty( $row['on_sale'] ) || ! empty( $row['event_target'] ) ) ) {
			$warnings[] = __( 'API価格・動的セール情報は元データに保持されます。新しい掲載条件を確認してください。', 'jimmy-affiliate-box' );
		}
		return array(
			'data'     => $data,
			'urls'     => $urls,
			'warnings' => $warnings,
		);
	}

	private static function sponsored( string $store, string $url, array $meta ): bool {
		if ( \StoreLab_Meta_Fields::url_has_affiliate( $store, $url ) ) {
			return true;
		}
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		return (bool) preg_match( '/(?:amzn\.to|moshimo\.com|hb\.afl\.rakuten\.co\.jp|r10\.to|valuecommerce\.com|a8\.net)$/i', $host )
			|| (bool) array_intersect( array_keys( $query ), array( 'tag', 'afid', 'a_id', 'affiliate_id' ) )
			|| ( ( $meta[ $store . '_url' ] ?? '' ) !== $url && ! Affiliate::plainRetailerUrl( $store, $url ) );
	}

	private static function coupon( array $captured, array $meta ): array {
		if ( empty( $captured['coupon']['visible'] ) ) {
			return array();
		}
		return array(
			'title'    => ( $meta['coupon_note'] ?? '' ) ?: __( 'クーポン', 'jimmy-affiliate-box' ),
			'code'     => $meta['coupon_code'],
			'discount' => $meta['coupon_discount'] ?? '',
			'expires'  => $meta['coupon_expires'] ?? '',
		);
	}

	public static function buttonUrls( string $html, bool $new ): array {
		$urls = array();
		$tags = new \WP_HTML_Tag_Processor( $html );
		while ( $tags->next_tag( 'A' ) ) {
			if ( $tags->has_class( $new ? 'jab-button' : 'storelab-btn' ) ) {
				$urls[] = $tags->get_attribute( 'href' );
			}
		}
		return $urls;
	}

	public static function match( int $source ): int {
		$ids = get_posts(
			array(
				'post_type'      => Products::TYPE,
				'post_status'    => array( 'publish', 'draft', 'private', 'trash' ),
				'meta_key'       => self::SOURCE,
				'meta_value'     => (string) $source,
				'fields'         => 'ids',
				'posts_per_page' => 2,
			)
		);
		return count( $ids ) > 1 ? -1 : (int) ( $ids[0] ?? 0 );
	}

	public static function existing( int $source ): int|\WP_Error {
		$id = self::match( $source );
		if ( $id < 0 || ( $id > 0 && 'trash' === get_post_status( $id ) ) ) {
			return self::matchError( $id );
		}
		if ( ! $id ) {
			return new \WP_Error( 'jab_import_first', __( '対応する商品が見つかりません。先にStoreLabから商品を取り込んでください。', 'jimmy-affiliate-box' ) );
		}
		$product = self::product( $source );
		return is_wp_error( $product ) ? $product : self::verify( $id, $product['urls'] );
	}

	public static function import( int $source, array $product ): int|\WP_Error {
		$id = self::match( $source );
		if ( $id < 0 || ( $id > 0 && 'trash' === get_post_status( $id ) ) ) {
			return self::matchError( $id );
		}
		if ( ! $id ) {
			$id = Products::write( 0, $product['data'], $source );
			if ( is_wp_error( $id ) ) {
				return $id;
			}
			$terms = wp_get_object_terms( $source, self::TAXONOMY );
			$ids   = array();
			foreach ( is_array( $terms ) ? $terms : array() as $term ) {
				$target = term_exists( $term->slug, Products::CATEGORY );
				$target = $target ?: wp_insert_term( $term->name, Products::CATEGORY, array( 'slug' => $term->slug ) );
				if ( is_array( $target ) ) {
					$ids[] = (int) $target['term_id'];
				}
			}
			wp_set_object_terms( $id, $ids, Products::CATEGORY );
			update_post_meta( $id, '_jab_import_review', wp_slash( $product['warnings'] ) );
		}
		return self::verify( $id, $product['urls'] );
	}

	private static function matchError( int $id ): \WP_Error {
		return new \WP_Error( 'jab_existing', $id < 0
			? __( '同じStoreLab商品に対応する商品が複数あります。商品一覧で確認してください。', 'jimmy-affiliate-box' )
			: __( '対応する商品がゴミ箱にあります。必要に応じて商品一覧から復元してください。', 'jimmy-affiliate-box' ) );
	}

	private static function verify( int $id, array $urls ): int|\WP_Error {
		if ( ! Affiliate::retainsDestinations( self::buttonUrls( Renderer::render( $id, array(), 0 ), true ), $urls ) ) {
			return new \WP_Error( 'jab_verify', __( '移行先のボタン順またはURLが元データと一致しません。記事は変換しません。', 'jimmy-affiliate-box' ) );
		}
		return $id;
	}
}
