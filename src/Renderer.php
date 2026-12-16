<?php
namespace Jimmy\AffiliateBox;

defined( 'ABSPATH' ) || exit;

final class Renderer {
	public const BLOCK               = 'jimmy-affiliate-box/product';
	private static array $placements = array();

	public static function register(): void {
		wp_register_style( 'jab-box', JAB_URL . 'assets/box.css', array(), JAB_VERSION );
		wp_register_script( 'jab-box', JAB_URL . 'assets/box.js', array(), JAB_VERSION, true );
		wp_script_add_data( 'jab-box', 'strategy', 'defer' );
		wp_register_script( 'jab-fields', JAB_URL . 'assets/fields.js', array( 'wp-element', 'wp-i18n' ), JAB_VERSION, true );
		wp_register_script( 'jab-editor', JAB_URL . 'assets/editor.js', array( 'jab-fields', 'jab-box', 'wp-blocks', 'wp-block-editor', 'wp-components', 'wp-data', 'wp-editor', 'wp-plugins' ), JAB_VERSION, true );
		register_block_type( JAB_DIR . 'blocks/product', array( 'render_callback' => array( self::class, 'block' ) ) );
		add_shortcode( 'jimmy_affiliate_box', array( self::class, 'shortcode' ) );
		add_shortcode( 'jimmy_affiliate_coupon', array( self::class, 'couponShortcode' ) );
		add_action( 'wp_loaded', array( Coupons::class, 'legacy' ) );
		add_filter( 'the_content', array( self::class, 'amazonArticleNote' ), 25 );
	}

	public static function block( array $attributes, string $content, \WP_Block $block ): string {
		$article = (int) ( $block->context['postId'] ?? get_the_ID() );
		$id      = absint( $attributes['productId'] ?? 0 );
		$raw     = $block->parsed_block['attrs']['productId'] ?? '';
		if ( ! $id && is_string( $raw ) && preg_match( '/^[1-9][0-9]{0,17}$/D', $raw ) ) {
			$id = (int) $raw;
		}
		if ( ! $id && is_array( $attributes['inlineProduct'] ?? null ) && $article ) {
			$product = Products::articleCard( $attributes['inlineProduct'] );
			if ( $product ) {
				$product['article'] = $article;
				return self::card( 0, $product, $attributes, $article, false );
			}
		}
		return self::render( $id, $attributes, $article );
	}

	public static function shortcode( array|string $attributes ): string {
		$attributes = shortcode_atts(
			array(
				'id'       => 0,
				'instance' => '',
			),
			(array) $attributes
		);
		return self::render( absint( $attributes['id'] ), array( 'instanceId' => $attributes['instance'] ), (int) get_the_ID() );
	}

	public static function couponShortcode( array|string $attributes ): string {
		$atts    = (array) $attributes;
		$id      = absint( $atts['id'] ?? 0 );
		$kind    = 'sale' === ( $atts['kind'] ?? '' ) ? 'sale' : 'coupon';
		$product = $id ? Products::get( $id ) : null;
		if ( $id && ! $product ) {
			return '';
		}
		$campaign = $product ? $product[ $kind ] ?? array() : $atts;
		$settings = Model::settings();
		$ticket   = Coupons::render( $campaign, $kind, $settings );
		if ( ! $ticket ) {
			return '';
		}
		self::assets( true );
		$article       = (int) get_the_ID();
		$placement     = self::placement( $article, $id, (string) ( $atts['instance'] ?? '' ), $kind );
		$ticket_config = self::configuration( (array) $campaign );
		$data          = Analytics::attributes( $article, $id, $placement, $ticket_config, array( $kind ), false );
		return '<div class="jab-shell jab-standalone" ' . $data . '>' . $ticket . '</div>';
	}

	private static function configuration( array $effective ): string {
		return substr( hash( 'sha256', (string) wp_json_encode( $effective ) ), 0, 20 );
	}

	private static function placement( int $article, int $product, string $requested, string $kind ): string {
		$key                                  = preg_match( '/^[a-zA-Z0-9_-]{8,62}$/D', $requested ) ? $requested : "$kind-$product";
		$offset                               = self::$placements[ $article ][ $key ] ?? 0;
		self::$placements[ $article ][ $key ] = $offset + 1;
		return $offset ? $key . '-' . ( $offset + 1 ) : $key;
	}

	private static function assets( bool $script ): void {
		wp_enqueue_style( 'jab-box' );
		if ( $script ) {
			wp_enqueue_script( 'jab-box' );
		}
	}

	public static function render( int $id, array $attributes, int $article, bool $preview = false, ?array &$preview_status = null, ?array &$destinations = null, ?int $preview_at = null ): string {
		$editable = $preview ? Products::get( $id, true ) : null;
		$product  = $editable ?? Products::get( $id );
		if ( ! $product ) {
			return '';
		}
		if ( $editable || ( $preview && current_user_can( 'edit_posts' ) ) ) {
			return self::card( $id, $product, $attributes, $article, $preview, $destinations, $preview_status, $preview_at );
		}
		return self::card( $id, $product, $attributes, $article, $preview, $destinations, preview_at: $preview_at );
	}

	public static function draft( int $id, array $input, array $overrides = array(), ?array &$destinations = null, ?array &$image_status = null, ?int $preview_at = null, string $preview_appearance = '' ): string|\WP_Error {
		$existing = $id ? Products::get( $id, true ) : null;
		if ( $id ? ! $existing : ! current_user_can( 'publish_jab_products' ) ) {
			return new \WP_Error( 'jab_permission', __( '商品をプレビューする権限がありません。', 'jimmy-affiliate-box' ) );
		}
		$allow_snippet   = current_user_can( 'manage_options' ) && current_user_can( 'unfiltered_html' );
		$product         = Products::sanitize( $input, $allow_snippet );
		$product['name'] = Model::text( $input['name'] ?? '' ) ?: __( '公開用の商品名', 'jimmy-affiliate-box' );
		$product['libraryPhotoSource'] = Products::findLibraryPhoto( $product, $id, (int) ( $existing['libraryPhotoSource'] ?? 0 ) );
		$product['id']       = $id;
		$product['revision'] = $existing['revision'] ?? '';
		$product['storeLabImported'] = $existing['storeLabImported'] ?? false;
		if ( ! $allow_snippet && $existing ) {
			foreach ( $existing['buttons'] ?? array() as $key => $button ) {
				if ( isset( $button['snippet'] ) ) {
					$product['buttons'][ $key ]['snippet'] = $button['snippet'];
				}
			}
		}
		return self::card( $id, $product, array( 'overrides' => $overrides, 'previewAppearance' => $preview_appearance ), 0, true, $destinations, $image_status, $preview_at );
	}

	public static function productButtons( array $product, array $settings, array $overrides = array() ): array {
		$buttons = $product['buttons'] ?? array();
		if ( ! empty( $product['storeLabImported'] ) ) {
			$buttons = Affiliate::importedButtons( $buttons, $settings );
		}
		return Model::mergeButtons( $settings['buttons'], $buttons, $overrides );
	}

	private static function primaryStore( array $product, array $links ): string {
		return ( $product['catalogProvider'] ?? '' ) ?: ( $product['catalogSources'][0] ?? '' )
			?: ( ! empty( $product['asin'] ) && isset( $links['amazon'] ) ? 'amazon' : '' );
	}

	private static function canShowStoredPrice( array $product, string $primary, array $links, ?int $start, ?int $end ): bool {
		return empty( $product['manual'] ) && ! $primary && ! isset( $links['amazon'] )
			&& ! empty( $product['price'] ) && $start && $end && $start <= $end;
	}

	private static function snapshotMatches( array $target, array $entry ): bool {
		return ! $target['page'] || $target['page'] === ( $entry['normalUrl'] ?? '' );
	}

	private static function snapshotAt( array $entry, int $at ): array {
		if ( ! $entry ) {
			return $entry;
		}
		if ( $at < $entry['at'] || $entry['until'] <= $at ) {
			unset( $entry['price'], $entry['discount'], $entry['sale'] );
		} elseif ( Flyer::active( $entry['sale'] ?? array(), $entry['at'] ) && $entry['sale']['end'] <= $at ) {
			unset( $entry['price'], $entry['discount'] );
		}
		return $entry;
	}

	/** The main offer on a card, without queuing catalog lookups from the product list. */
	public static function listingPrice( array $product ): array {
		$settings = Model::settings();
		$design = array_replace( $settings['design'], $product['design'] ?? array() );
		if ( ! $design['showPrice'] ) {
			return array( 'hidden' => true );
		}
		$variants = $product['variants'] ?? array();
		if ( count( $variants ) > 1 ) {
			$product = Variants::product( $product, $variants[ Variants::defaultIndex( $variants, $product['variantDefault'] ?? '' ) ] );
		}
		if ( ! empty( $product['manual'] ) ) {
			if ( empty( $product['manualPriceVisible'] ) ) {
				return array( 'hidden' => true );
			}
			return '' === ( $product['manualPrice'] ?? '' ) ? array()
				: array( 'amount' => '¥' . number_format_i18n( (int) $product['manualPrice'] ) );
		}

		$buttons = self::productButtons( $product, $settings );
		$links = array();
		foreach ( array_intersect_key( $buttons, Variants::FIELDS ) as $store => $button ) {
			if ( $button['enabled'] ) {
				$link = Affiliate::link( $button, $store, $settings );
				if ( $link['html'] || $link['url'] ) {
					$links[ $store ] = $link;
				}
			}
		}
		$primary = self::primaryStore( $product, $links );
		$targets = Catalog::targets( $product, $buttons, $links );
		$primary = $primary ?: ( 1 === count( $targets ) ? array_key_first( $targets ) : '' );
		$start = Model::timestamp( $product['priceAt'] ?? '' );
		$end = Model::timestamp( $product['priceEnd'] ?? '', true );
		$now = time();
		$snapshots = array();
		if ( $design['showSale'] && self::usesFlyerOffers( $design, $now ) ) {
			$search_links = array();
			foreach ( $links as $store => $link ) {
				$search_links[ $store ] = Affiliate::searchPage( $buttons[ $store ], $store, $link['destination'] ?? $link['url'] );
			}
			foreach ( $targets as $store => $target ) {
				$entry = Catalog::snapshot( $store, $target['item'] );
				if ( self::snapshotMatches( $target, $entry ) ) {
					$snapshots[ $store ] = self::snapshotAt( $entry, $now );
				}
			}
			$items = self::flyerItems( $links, array(), $search_links, $settings, $targets, $snapshots, $product['storeSaleVisibility'] ?? array(), $product, $product['sale'] ?? array(), $primary, false );
			list( $featured ) = Flyer::focus( $items, $now );
			if ( $featured ) {
				return self::listingAmount( $items[ $featured ]['snapshot'], $featured );
			}
		}
		if ( self::canShowStoredPrice( $product, $primary, $links, $start, $end ) && $start <= $now && $now <= $end ) {
			return array( 'amount' => Model::displayPrice( $product['price'] ) );
		}
		if ( ! isset( $targets[ $primary ] ) ) {
			return array();
		}
		$target = $targets[ $primary ];
		$entry = $snapshots[ $primary ] ?? Catalog::snapshot( $primary, $target['item'] );
		return self::snapshotMatches( $target, $entry ) ? self::listingAmount( self::snapshotAt( $entry, $now ), $primary ) : array();
	}

	private static function listingAmount( array $entry, string $store ): array {
		if ( empty( $entry['price'] ) ) {
			return array();
		}
		list( $amount, $tax ) = Catalog::priceParts( $entry['price'] );
		return array( 'amount' => $amount . $tax, 'store' => Model::labels()[ $store ] );
	}

	private static function usesFlyerOffers( array $design, int $at ): bool {
		if ( 'flyer_dates' === $design['displayMode'] ) {
			list( $start, $end ) = Flyer::window( $design );
			return $start <= $at && $at < $end;
		}
		return match ( $design['displayMode'] ) {
			'fixed' => 'flyer' === $design['appearance'],
			'flyer_sale', 'sale_focus' => true,
			default => false,
		};
	}

	private static function card( int $id, array $product, array $attributes, int $article, bool $preview, ?array &$destinations = null, ?array &$image_status = null, ?int $preview_at = null, string $variant_placement = '', ?string $variant_controls = null ): string {
		if ( count( $product['variants'] ?? array() ) > 1 ) {
			self::assets( true );
			$placement = $preview ? 'preview' : self::placement( $article, $id, (string) ( $attributes['instanceId'] ?? '' ), 'box' );
			return Variants::render( $product['variants'], $product['variantDefault'] ?? '', $product['colorFormat'] ?? 'both', $product['variantSwatches'] ?? array(),
				static function ( array $row, bool $active, string $controls ) use ( $product, $id, $attributes, $article, $preview, $preview_at, $placement, &$destinations, &$image_status ): string {
					$variant_product = Variants::product( $product, $row );
					$variant_attributes = $attributes;
					if ( $row['asin'] !== ( $product['asin'] ?? '' ) ) {
						foreach ( array_keys( Variants::FIELDS ) as $store ) {
							if ( isset( $variant_attributes['overrides']['buttons'][ $store ] ) && is_array( $variant_attributes['overrides']['buttons'][ $store ] ) ) {
								$variant_attributes['overrides']['buttons'][ $store ] = array_intersect_key( $variant_attributes['overrides']['buttons'][ $store ], array_flip( array( 'enabled', 'order', 'label', 'bg', 'fg', 'mode', 'explicitMode', 'icon', 'caption' ) ) );
							}
						}
					}
					if ( $active ) {
						return self::card( $id, $variant_product, $variant_attributes, $article, $preview, $destinations, $image_status, $preview_at, $placement, $controls );
					}
					return self::card( $id, $variant_product, $variant_attributes, $article, $preview, preview_at: $preview_at, variant_placement: $placement, variant_controls: $controls );
				}
			);
		}
		$variant = null !== $variant_controls;
		$preview_at = $preview ? $preview_at : null;
		$at = $preview_at ?? time();
		$settings  = Model::settings();
		$overrides = Model::overrides( $attributes['overrides'] ?? array() );
		$design    = array_replace( $settings['design'], $product['design'] ?? array(), $overrides['design'] );
		$mode = $design['displayMode'];
		$scheduled = in_array( $mode, array( 'flyer_dates', 'flyer_sale', 'sale_focus' ), true );
		$appearance = 'fixed' === $mode ? $design['appearance'] : 'standard';
		if ( $preview && in_array( $mode, array( 'ab', 'random' ), true ) && 'flyer' === ( $attributes['previewAppearance'] ?? '' ) ) {
			$appearance = 'flyer';
		}
		$choose_appearance = ! $preview && ! is_preview() && in_array( $mode, array( 'ab', 'random' ), true );
		$flyer_mode = $scheduled ? $mode : ( 'fixed' === $mode && 'flyer' === $appearance ? 'flyer_always' : '' );
		$buttons = self::productButtons( $product, $settings, $overrides['buttons'] );
		$manual    = ! empty( $product['manual'] );
		$sale_visibility = array_replace( $product['storeSaleVisibility'] ?? array(), $overrides['storeSaleVisibility'] );
		if ( $manual ) {
			$manual_keys = ( $product['buttons'] ?? array() ) + $overrides['buttons'];
			if ( ! empty( $product['officialUrl'] ) ) {
				$manual_keys['official'] = array();
			}
			$buttons = array_intersect_key(
				array_filter( $buttons, static fn ( string $key ): bool => str_starts_with( $key, 'custom-' ) || in_array( $key, array( 'official', 'aliexpress' ), true ), ARRAY_FILTER_USE_KEY ),
				$manual_keys
			);
		}
		if ( isset( $buttons['official'] ) && empty( $buttons['official']['url'] ) ) {
			$buttons['official']['url'] = $product['officialUrl'] ?? '';
		}
		$links = array();
		$search_links = array();
		$preview_links = array();
		foreach ( $buttons as $key => $button ) {
			if ( $button['enabled'] ) {
				$link = Affiliate::link( $button, $key, $settings );
				if ( $link['html'] || $link['url'] ) {
					$links[ $key ] = $link;
					$search_links[ $key ] = Affiliate::searchPage( $button, $key, $link['destination'] ?? $link['url'] );
					if ( $preview ) {
						$preview_links[ $key ] = Affiliate::previewUrl( $button, $key, $link );
						$search_links[ $key ] = $search_links[ $key ] || Affiliate::searchPage( $button, $key, $preview_links[ $key ] );
					}
				}
			}
			if ( null !== $destinations ) {
				$shown = $links[ $key ] ?? array();
				$destinations[ $key ] = array(
					'destination' => ! $shown ? 'hidden' : ( $shown['html'] ? 'ad' : ( $search_links[ $key ] ? 'search' : 'product' ) ),
					'type'        => ! $shown ? '' : ( ! $shown['sponsored'] ? __( '報酬計測なし', 'jimmy-affiliate-box' ) : Model::modes()[ $shown['mode'] ?? $button['mode'] ] ),
					'label'       => $button['label'] ?: $key,
					'previewUrl'  => $preview_links[ $key ] ?? '',
					'enabled'     => (bool) $button['enabled'],
				);
				if ( in_array( $key, array( 'amazon', 'rakuten', 'yahoo' ), true ) || ( 'aliexpress' === $key && ! empty( $button['url'] ) ) ) {
					$destinations[ $key ]['check'] = Affiliate::purchaseCheck( $shown, $button, $key, $settings );
				}
			}
		}
		$primary = self::primaryStore( $product, $links );
		$tickets   = array();
		$campaigns = array();
		foreach ( array( 'coupon', 'sale' ) as $kind ) {
			$campaigns[ $kind ] = $overrides[ $kind ] ?? $product[ $kind ] ?? array();
			if ( $design[ 'show' . ucfirst( $kind ) ] ) {
				$campaign = $campaigns[ $kind ];
				if ( 'sale' === $kind ) {
					unset( $campaign['regularPrice'], $campaign['salePrice'], $campaign['url'], $campaign['button'] );
				}
				$ticket = Coupons::render( $campaign, $kind, $settings, $at );
				if ( $ticket ) {
					$tickets[ $kind ] = $ticket;
				}
			}
		}
		$store_notices = array();
		$item_notices  = array();
		if ( $design['showSale'] ) {
			foreach ( array_keys( $links ) as $key ) {
				if ( false === ( $sale_visibility[ $key ] ?? true ) ) {
					continue;
				}
				$store = Coupons::buttonSale( $settings['storeSales'][ $key ] ?? array() );
				if ( $store ) {
					$store_notices[ $key ] = $store;
				}
				if ( empty( $search_links[ $key ] ) ) {
					$item_campaign = $product['buttonSales'][ $key ] ?? array();
					unset( $item_campaign['regularPrice'], $item_campaign['salePrice'] );
					$item = Coupons::promotion( $item_campaign, false, $at );
					if ( $item ) {
						$item_notices[ $key ] = $item;
					}
				}
			}
		}
		$placement      = $variant_placement ?: ( $preview ? 'preview' : self::placement( $article, $id, (string) ( $attributes['instanceId'] ?? '' ), 'box' ) );
		$store_keys     = array_values( array_unique( array_merge( array_keys( $links ), array_keys( $tickets ), ! empty( $product['reviewUrl'] ) && $design['showReview'] ? array( 'review' ) : array() ) ) );
		$config         = 'ab' === $mode ? 'jab-ab' : self::configuration( array( $design, $buttons, $campaigns, array_keys( $links ) ) );
		$experiment = sanitize_key( $attributes['experiment'] ?? '' );
		if ( ! $preview && ! is_preview() && isset( Collection::TESTS[ $experiment ] ) ) {
			$config = 'jab-x-' . $experiment;
		} else {
			$experiment = '';
		}
		$review_target  = ! $preview && $settings['tracking'] && in_array( 'review', $store_keys, true ) ? Analytics::reviewTarget( $product['reviewUrl'] ) : 0;
		$data           = $preview ? '' : Analytics::attributes( $article, $id, $placement, $config, $store_keys, true, $review_target );
		$price_at       = Model::timestamp( $product['priceAt'] ?? '' );
		$price_end      = Model::timestamp( $product['priceEnd'] ?? '', true );
		$can_show_price = self::canShowStoredPrice( $product, $primary, $links, $price_at, $price_end );
		$price_expired  = ! $can_show_price || $at > $price_end || $at < $price_at;
		$manual_price   = $manual && ! empty( $product['manualPriceVisible'] ) ? ( $product['manualPrice'] ?? '' ) : '';
		$library = Products::libraryPhoto( $product, (int) ( $product['libraryPhotoSource'] ?? 0 ) );
		$library_image = $design['showImage'] && $library ? wp_get_attachment_image( $library['image'], 'medium', false, array( 'loading' => 'lazy' ) ) : '';
		$attachments = array();
		$image_urls  = array();
		if ( $design['showImage'] ) {
			foreach ( $product['images'] ?? array() as $image ) {
				$markup = wp_get_attachment_image( $image, 'medium', false, array( 'loading' => 'lazy', 'decoding' => 'async' ) );
				if ( $markup ) {
					$attachments[] = $markup;
				}
			}
			$image_urls = array_filter( $product['imageUrls'] ?? array(), static fn ( string $url ): bool => ! Search::isAmazonImageUrl( $url ) );
		}
		$has_images = (bool) ( $attachments || $image_urls );
		self::assets( 'flyer' === $appearance || $scheduled || $choose_appearance || $tickets || $store_notices || $item_notices || '' !== $data || ( $design['showPrice'] && $can_show_price ) || $has_images || $library_image );
		$style      = sprintf( '--jab-image:%dpx;--jab-hit:%dpx;--jab-radius:%dpx;--jab-gap:%dpx;--jab-font:%dpx', $design['imageSize'], $design['buttonSize'], $design['radius'], $design['gap'], $design['fontSize'] );
		$name = ( $product['displayName'] ?? '' ) ?: ( ( $library['name'] ?? '' ) ?: Products::fallbackName( $product ) );
		$name = $name ?: __( '商品を見る', 'jimmy-affiliate-box' );
		$reasons    = null === $image_status ? null : array();
		$targets     = $manual ? array() : Catalog::targets( $product, $buttons, $links, $reasons );
		if ( ! $primary && 1 === count( $targets ) ) {
			$primary = array_key_first( $targets );
		}
		$catalog    = $targets[ $primary ] ?? array();
		$live_price = $catalog && $design['showPrice'];
		$primary_sales = $design['showSale'] && ( $sale_visibility[ $primary ] ?? true );
		$live_sale  = $catalog && $primary_sales;
		$catalog    = $catalog ?: ( reset( $targets ) ?: array() );
		$live_name  = isset( $targets[ $primary ] ) && $design['showName'] && ! empty( $product['catalogTitle'] ) && empty( $product['displayName'] );
		$maker      = ( $product['maker'] ?? '' ) ?: ( $catalog ? '' : ( $library['maker'] ?? '' ) );
		$live_maker = $catalog && $design['showMaker'] && '' === $maker;
		$offer      = $live_price || $live_sale || $live_name || $live_maker;
		$amazon_article_note = $offer && 'amazon' === $catalog['provider'] && ! $preview && doing_filter( 'the_content' );
		$photos     = $design['showImage'] ? $targets : array();
		$possible_image = $design['showImage'] && ( $has_images || $photos || $library_image );
		$secondary = $design['showSale'] ? array_filter( array_diff_key( $targets, array( $primary => true ) ), static fn ( string $key ): bool => $sale_visibility[ $key ] ?? true, ARRAY_FILTER_USE_KEY ) : array();
		$amazon_article_note = $amazon_article_note || ( isset( $secondary['amazon'] ) && ! $preview && doing_filter( 'the_content' ) );
		$feeds      = $photos + $secondary + ( $offer ? array( $catalog['provider'] => $catalog ) : array() );
		$live       = (bool) $feeds;
		$snapshots  = array();
		$pending    = array();
		if ( $preview ) {
			foreach ( $feeds as $provider => $target ) {
				$entry = Catalog::snapshot( $provider, $target['item'] );
				if ( ! $entry ) {
					$issue = Catalog::refreshIssue( $provider, $target['item'] );
					if ( $issue ) {
						if ( null !== $reasons ) {
							$reasons[ $provider ] = $issue;
						}
						continue;
					}
					$pending[] = $provider;
					if ( null === $preview_at ) {
						Catalog::queue( $provider, $target['item'], $product['jan'] ?? '' );
					}
				} elseif ( self::snapshotMatches( $target, $entry ) ) {
					$snapshots[ $provider ] = self::snapshotAt( $entry, $at );
				}
			}
		}
		$snapshot = $offer ? ( $snapshots[ $catalog['provider'] ] ?? array() ) : array();
		$photo_provider = '';
		foreach ( array_keys( $photos ) as $provider ) {
			if ( ! empty( $snapshots[ $provider ]['image'] ) ) {
				$photo_provider = $provider;
				break;
			}
		}
		$pending_image = ! $has_images && ! $photo_provider && array_intersect( array_keys( $photos ), $pending );
		if ( null !== $image_status ) {
			$editor_entry = array();
			if ( $preview && ( ! $id || current_user_can( 'edit_post', $id ) ) && ! isset( $snapshots[ $primary ] ) && isset( $buttons[ $primary ] ) ) {
				$selected_url = Affiliate::previewUrl( $buttons[ $primary ], $primary, array() );
				$editor_entry = Catalog::editorListing( $product, $primary, $selected_url, null === $preview_at );
			}
			$expiry = array_column( $snapshots, 'until' );
			if ( ! empty( $editor_entry['until'] ) ) {
				$expiry[] = $editor_entry['until'];
			}
			$image_status = array(
				'status' => match ( true ) {
					! $design['showImage']            => 'hidden',
					$has_images || $library_image || '' !== $photo_provider => 'ready',
					(bool) $pending_image            => 'pending',
					(bool) $photos                   => 'missing',
					default                          => 'unavailable',
				},
				'provider' => $has_images ? '' : $photo_provider,
				'reasons'  => $reasons,
				'refresh'  => (bool) $pending || ! empty( $editor_entry['pending'] ),
				'until'    => $expiry ? min( $expiry ) : 0,
				'sales' => self::editorSales( $product, $settings, $snapshots + ( $editor_entry ? array( $primary => $editor_entry ) : array() ) ),
				'listingName' => $snapshots[ $primary ]['name'] ?? $editor_entry['name'] ?? '',
				'priceReason' => $design['showPrice'] ? ( $snapshot['priceReason'] ?? $editor_entry['priceReason'] ?? '' ) : '',
				'nameMissing' => empty( $library['name'] ) && $design['showName'] && ! empty( $product['catalogTitle'] ) && empty( $product['displayName'] )
					&& ( ! $live_name || ( ! $pending && empty( $snapshot['name'] ) ) ),
				'blockedImageUrl' => count( $image_urls ) < count( $product['imageUrls'] ?? array() ) && $design['showImage'],
				'cardTitle' => $live_name && ! empty( $snapshots[ $primary ]['name'] ) ? $snapshots[ $primary ]['name'] : $name,
			);
		}
		$flyer_items = $flyer_mode && $design['showSale'] ? self::flyerItems( $links, $preview_links, $search_links, $settings, $targets, $snapshots, $sale_visibility, $product, $campaigns['sale'], $primary, $preview ) : array();
		$focus_manual = 'sale_focus' === $mode && $manual && $design['showSale'] ? Flyer::campaign( $campaigns['sale'], false ) : array();
		list( $flyer_store, $flyer_type ) = Flyer::focus( $flyer_items, $at );
		list( $flyer_start, $flyer_end ) = Flyer::window( $design );
		if ( ( 'flyer_dates' === $mode && $flyer_start <= $at && $at < $flyer_end ) || ( 'flyer_sale' === $mode && $flyer_store ) ) {
			$appearance = 'flyer';
		} elseif ( 'sale_focus' === $mode && ( $flyer_store || Flyer::active( $focus_manual, $at ) ) ) {
			$appearance = 'sale';
		}
		if ( 'standard' === $appearance ) {
			$flyer_store = '';
		}
		if ( $live && ! $preview ) {
			Catalog::enqueue();
		}
		ob_start();
		?>
		<div class="jab-card-frame">
		<div class="jab-shell jab-box jab-layout-<?php echo esc_attr( $design['layout'] ); ?><?php echo $possible_image ? ' jab-has-image' : ''; ?>" style="<?php echo esc_attr( $style ); ?>" <?php echo $data; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Analytics produces escaped attributes. ?>
			data-jab-appearance="<?php echo esc_attr( $appearance ); ?>"
			<?php if ( $experiment ) : ?>data-jab-experiment="<?php echo esc_attr( $experiment ); ?>" data-jab-display-mode="ab"<?php endif; ?>
			<?php if ( $flyer_mode ) : ?>data-jab-flyer="<?php echo esc_attr( $flyer_mode ); ?>" data-jab-flyer-start="<?php echo esc_attr( (string) $flyer_start ); ?>" data-jab-flyer-end="<?php echo esc_attr( (string) $flyer_end ); ?>"<?php endif; ?>
			<?php if ( $choose_appearance ) : ?>data-jab-display-mode="<?php echo esc_attr( $mode ); ?>"<?php endif; ?>
			<?php if ( null !== $preview_at ) : ?> data-jab-preview-at="<?php echo esc_attr( (string) $preview_at ); ?>"<?php endif; ?>
			<?php if ( $pending_image ) : ?> data-jab-catalog-pending="true"<?php endif; ?>
			<?php if ( $amazon_article_note ) : ?> data-jab-amazon-note<?php endif; ?>
			<?php if ( $live && ! $preview ) : ?> data-jab-catalog="<?php echo esc_attr( $id ? (string) $id : 'inline:' . $article ); ?>"<?php if ( $variant ) : ?> data-jab-catalog-variant<?php endif; ?>
			<?php if ( $offer ) : ?> data-jab-catalog-token="<?php echo esc_attr( $catalog['signature'] ); ?>"
				data-jab-catalog-source="<?php echo esc_attr( $catalog['provider'] ); ?>"
				<?php if ( ! $id || $variant ) : ?> data-jab-catalog-item="<?php echo esc_attr( $catalog['item'] ); ?>"<?php endif; ?>
				<?php if ( $catalog['page'] ) : ?> data-jab-catalog-page="<?php echo esc_url( $catalog['page'] ); ?>"<?php endif; ?>
			<?php endif; ?>
			<?php endif; ?>>
			<?php if ( $possible_image ) : ?>
				<div class="jab-images">
					<?php foreach ( $attachments as $markup ) : ?>
						<?php echo $markup; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by wp_get_attachment_image(). ?>
					<?php endforeach; ?>
					<?php foreach ( $image_urls as $image ) : ?>
						<img src="<?php echo esc_url( $image ); ?>" alt="<?php echo esc_attr( $name ); ?>" loading="lazy" decoding="async" referrerpolicy="no-referrer">
					<?php endforeach; ?>
					<?php foreach ( $photos as $provider => $target ) : ?>
						<?php $image_url = $snapshots[ $provider ]['image'] ?? ''; ?>
						<div class="jab-catalog-photo" data-jab-photo-provider="<?php echo esc_attr( $provider ); ?>"<?php echo $image_url ? '' : ' hidden'; ?>>
							<a data-jab-catalog-image <?php if ( ! $preview ) : ?>href="<?php echo esc_url( $target['url'] ); ?>" target="_blank" rel="sponsored nofollow noopener"<?php endif; ?> data-jab-store="<?php echo esc_attr( $provider ); ?>"
							<?php if ( ! $preview ) : ?> data-jab-image-token="<?php echo esc_attr( $target['signature'] ); ?>" data-jab-image-page="<?php echo esc_url( $target['page'] ); ?>" data-jab-catalog-item="<?php echo esc_attr( $target['item'] ); ?>"<?php endif; ?>>
								<img <?php if ( $image_url ) : ?>src="<?php echo esc_url( $image_url ); ?>"<?php endif; ?> alt="<?php echo esc_attr( $name ); ?>" loading="lazy" decoding="async" referrerpolicy="no-referrer">
							</a>
						</div>
					<?php endforeach; ?>
					<?php if ( $library_image && ! $has_images ) : ?>
						<span class="jab-library-photo"><?php echo $library_image; /* phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Core attachment markup. */ ?></span>
					<?php endif; ?>
					<span class="jab-image-placeholder"><?php esc_html_e( '商品画像なし', 'jimmy-affiliate-box' ); ?></span>
				</div>
			<?php endif; ?>
			<div class="jab-body">
				<div class="jab-product-summary">
				<?php
				if ( $design['showMaker'] && '' !== $maker ) :
					?>
					<span class="jab-maker"><?php echo esc_html( $maker ); ?></span><?php endif; ?>
				<?php if ( $live_maker ) : ?>
					<a class="jab-maker" data-jab-offer-maker <?php if ( ! $preview ) : ?>href="<?php echo esc_url( $catalog['url'] ); ?>" target="_blank" rel="sponsored nofollow noopener"<?php endif; ?> data-jab-store="<?php echo esc_attr( $catalog['provider'] ); ?>"<?php echo empty( $snapshot['maker'] ) ? ' hidden' : ''; ?>><?php echo esc_html( $snapshot['maker'] ?? '' ); ?></a>
				<?php endif; ?>
				<?php
				if ( $design['showName'] ) :
					?>
					<p class="jab-name">
						<?php if ( $live_name ) : ?>
							<span data-jab-name-fallback<?php echo empty( $snapshot['name'] ) ? '' : ' hidden'; ?>><?php echo esc_html( $name ); ?></span>
							<a data-jab-offer-name <?php if ( ! $preview ) : ?>href="<?php echo esc_url( $catalog['url'] ); ?>" target="_blank" rel="sponsored nofollow noopener"<?php endif; ?> data-jab-store="<?php echo esc_attr( $catalog['provider'] ); ?>"<?php echo empty( $snapshot['name'] ) ? ' hidden' : ''; ?>><?php echo esc_html( $snapshot['name'] ?? '' ); ?></a>
						<?php else : ?>
							<?php echo esc_html( $name ); ?>
						<?php endif; ?>
					</p><?php endif; ?>
				<?php if ( $variant ) : ?>
				</div>
				<div data-jab-variant-slot><?php echo $variant_controls; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by Variants. ?></div>
				<?php endif; ?>
				<?php
				if ( $design['showDescription'] && ! empty( $product['description'] ) ) :
					?>
					<p class="jab-description"><?php echo esc_html( $product['description'] ); ?></p><?php endif; ?>
				<?php if ( ! $variant ) : ?></div><?php endif; ?>
			<?php if ( $flyer_items || $focus_manual ) : ?>
				<div data-jab-primary-offer<?php echo $flyer_store ? ' hidden' : ''; ?>>
				<?php if ( $focus_manual ) : ?>
					<div class="jab-focus-heading" data-jab-focus-manual data-start="<?php echo esc_attr( (string) $focus_manual['start'] ); ?>" data-end="<?php echo esc_attr( (string) $focus_manual['end'] ); ?>">
						<strong><?php echo esc_html( $focus_manual['title'] ); ?></strong>
						<?php Coupons::saleDeadline( $focus_manual['end'] - 1, false ); ?>
					</div>
				<?php endif; ?>
			<?php endif; ?>
			<?php if ( $offer ) : ?>
				<?php self::catalogInfo( $catalog, $snapshot, $live_price, $live_sale, $primary_sales, $design['showPriceAt'], $preview, $at ); ?>
			<?php endif; ?>
			<?php if ( $design['showPrice'] && $can_show_price ) : ?>
					<div class="jab-price jab-manual-price" data-jab-price data-start="<?php echo esc_attr( (string) $price_at ); ?>" data-end="<?php echo esc_attr( (string) $price_end ); ?>">
							<span data-jab-price-value <?php echo $price_expired ? 'hidden' : ''; ?>><strong><?php echo esc_html( Model::displayPrice( $product['price'] ) ); ?></strong>
							<?php
							if ( $design['showPriceAt'] ) :
								?>
								<small><?php echo esc_html( sprintf( __( '%s 時点', 'jimmy-affiliate-box' ), wp_date( 'Y/m/d H:i', $price_at ) ) ); ?></small><?php endif; ?></span>
					</div>
				<?php endif; ?>
				<?php if ( $design['showPrice'] && '' !== $manual_price ) : ?>
				<p class="jab-manual-price"><strong data-jab-price-value><?php echo esc_html( '¥' . number_format_i18n( (int) $manual_price ) ); ?></strong></p>
			<?php endif; ?>
			<?php if ( $flyer_items || $focus_manual ) : ?></div><?php endif; ?>
			<?php foreach ( $flyer_items as $key => $candidate ) : ?>
				<?php self::flyerOffer( $key, $candidate, $flyer_store === $key ? $flyer_type : '', $design, $preview, $at ); ?>
			<?php endforeach; ?>
			<?php if ( ! empty( $tickets['sale'] ) ) : ?>
					<?php echo $tickets['sale']; /* phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by Coupons. */ ?>
				<?php endif; ?>
			</div>
				<?php
				echo $tickets['coupon'] ?? ''; /* phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by Coupons. */
				?>
				<?php if ( $links ) : ?>
					<div class="jab-links">
						<?php
						foreach ( $links as $key => $link ) :
							$button = $buttons[ $key ];
							$store_sale = $store_notices[ $key ] ?? array();
							?>
							<div class="jab-store-button" data-jab-store-button="<?php echo esc_attr( $key ); ?>"<?php echo $key === $flyer_store ? ' data-jab-featured' : ''; ?>>
								<div class="jab-store-offer">
								<?php
								if ( $link['html'] && $store_sale ) {
									// An official advertisement is displayed verbatim.
									echo Coupons::promotion( $settings['storeSales'][ $key ], true, $at ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by Coupons.
								}
								echo $item_notices[ $key ] ?? ''; /* phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by Coupons. */
								if ( isset( $secondary[ $key ] ) ) {
									self::secondarySale( $secondary[ $key ], $snapshots[ $key ] ?? array(), $preview, $at );
								}
								?>
								</div>
							<?php if ( $preview && empty( $preview_links[ $key ] ) ) : ?>
								<span class="jab-ad" aria-disabled="true"><?php echo esc_html( $button['label'] ?: $key ); ?> · <?php esc_html_e( 'リンク先を確認できません', 'jimmy-affiliate-box' ); ?></span>
							<?php elseif ( $link['html'] && ! $preview ) : ?>
								<span class="jab-ad" data-jab-store="<?php echo esc_attr( $key ); ?>">
								<?php
								echo $link['html']; /* phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Strictly validated original affiliate markup. */
									?>
									</span>
							<?php else : ?>
								<?php $rel = $preview ? 'noopener noreferrer' : ( $link['sponsored'] ? 'sponsored nofollow noopener' : 'noopener' ); ?>
								<a class="jab-button" style="<?php echo esc_attr( '--jab-button-bg:' . $button['bg'] . ';--jab-button-ink:' . $button['fg'] ); ?>" href="<?php echo esc_url( $preview ? $preview_links[ $key ] : $link['url'] ); ?>" <?php if ( $preview ) : ?>data-jab-preview-link <?php endif; ?>target="_blank" rel="<?php echo esc_attr( $rel ); ?>" data-jab-store="<?php echo esc_attr( $key ); ?>">
								<?php
								$label = $button['label'] ?: $key;
								if ( $search_links[ $key ] ) {
									/* translators: %s: store name. */
									$label = sprintf( __( '%sで探す', 'jimmy-affiliate-box' ), $label );
								}
								?>
									<span class="jab-button-copy">
										<span class="jab-button-label"><?php echo esc_html( $label ); ?>
											<?php if ( $store_sale ) : ?>
												<small class="jab-button-sale-caption" data-jab-promotion data-start="<?php echo esc_attr( (string) $store_sale['start'] ); ?>" data-end="<?php echo esc_attr( (string) $store_sale['end'] ); ?>"<?php echo $at < $store_sale['start'] || $at > $store_sale['end'] ? ' hidden' : ''; ?>><?php echo esc_html( $store_sale['title'] ); ?></small>
											<?php endif; ?>
										</span>
										<?php if ( $store_sale ) : ?>
											<span class="jab-button-sale-message" aria-hidden="true"><?php echo esc_html( $store_sale['title'] ); ?></span>
										<?php endif; ?>
									</span>
									<?php
									if ( $button['icon'] ) :
										?>
										<span aria-hidden="true">↗︎</span><?php endif; ?>
								</a>
							<?php endif; ?>
							<?php if ( ! $preview && ! empty( $link['impressionUrl'] ) ) : ?>
								<img class="jab-ad-impression" src="<?php echo esc_url( $link['impressionUrl'] ); ?>" width="1" height="1" alt="" aria-hidden="true">
							<?php endif; ?>
								<div class="jab-store-caption"><?php echo esc_html( $button['caption'] ?? '' ); ?></div>
							</div>
						<?php endforeach; ?>
					</div>
				<?php endif; ?>
				<?php if ( $offer || $secondary || $photos ) : ?>
					<div class="jab-offer-credits">
						<?php foreach ( array_intersect_key( $photos, array( 'rakuten' => true, 'yahoo' => true ) ) as $provider => $photo ) : ?>
							<div data-jab-photo-credit="<?php echo esc_attr( $provider ); ?>"><?php self::catalogCredit( $provider ); ?></div>
						<?php endforeach; ?>
						<?php if ( $offer && ! $amazon_article_note && ! ( $preview && 'amazon' === $catalog['provider'] ) ) : ?>
							<div data-jab-catalog-credit="<?php echo esc_attr( $catalog['provider'] ); ?>"<?php echo ( $live_price && ! empty( $snapshot['price'] ) ) || ( $live_sale && self::activeSale( $snapshot, $at ) ) || ( $live_name && ! empty( $snapshot['name'] ) ) || ( $live_maker && ! empty( $snapshot['maker'] ) ) ? '' : ' hidden'; ?>>
								<?php self::catalogCredit( $catalog['provider'] ); ?>
							</div>
						<?php endif; ?>
						<?php foreach ( array_keys( $secondary ) as $provider ) : ?>
							<?php if ( 'amazon' === $provider && ( $amazon_article_note || $preview ) ) { continue; } ?>
							<div data-jab-secondary-credit="<?php echo esc_attr( $provider ); ?>"<?php echo self::activeSale( $snapshots[ $provider ] ?? array(), $at ) && ! empty( $snapshots[ $provider ]['discount']['percent'] ) ? '' : ' hidden'; ?>>
								<?php self::catalogCredit( $provider ); ?>
							</div>
						<?php endforeach; ?>
					</div>
				<?php endif; ?>
				<?php
				if ( $design['showReview'] && ! empty( $product['reviewUrl'] ) ) :
					?>
					<a class="jab-review" href="<?php echo esc_url( $product['reviewUrl'] ); ?>"
					<?php
					if ( ! $review_target && preg_match( '/[?&](?:tag|a_id|afid)=/', $product['reviewUrl'] ) ) {
										echo ' rel="sponsored nofollow noopener"'; }
					?>
data-jab-store="review"><?php esc_html_e( 'レビューを読む', 'jimmy-affiliate-box' ); ?></a><?php endif; ?>
		</div>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	private static function flyerItems( array $links, array $preview_links, array $search_links, array $settings, array $targets, array $snapshots, array $visibility, array $product, array $sale, string $primary, bool $preview ): array {
		$labelled_stores = array_intersect_key( Model::labels(), Catalog::FIELDS );
		$ordered_links = array_intersect_key( $links, array( $primary => true ) ) + $links;
		$items = array();
		foreach ( array_intersect_key( $ordered_links, $labelled_stores ) as $store => $link ) {
			if ( false === ( $visibility[ $store ] ?? true ) ) {
				continue;
			}
			$url = $preview ? ( $preview_links[ $store ] ?? '' ) : Affiliate::clickUrl( $link['html'] ?: $link['url'] );
			if ( ! $url ) {
				continue;
			}
			$search = $search_links[ $store ] ?? false;
			$target = $search ? array() : ( $targets[ $store ] ?? array() );
			$product_sale = $product['buttonSales'][ $store ] ?? array();
			$product_sale = $search ? array() : Flyer::campaign( $product_sale, false );
			$from_card = ! $product_sale && ! $search && $store === $primary;
			if ( $from_card ) {
				$product_sale = Flyer::campaign( $sale, false );
			}
			$store_sale = Flyer::campaign( $settings['storeSales'][ $store ] ?? array(), true );
			if ( ! $target && ! $product_sale && ! $store_sale ) {
				continue;
			}
			$snapshot = $target ? ( $snapshots[ $store ] ?? array() ) : array();
			$api_sale = $snapshot['sale'] ?? array();
			if ( $api_sale ) {
				$api_sale['start'] = max( $snapshot['at'], $api_sale['start'] );
				$api_sale['end']   = min( $snapshot['until'], $api_sale['end'] );
			}
			$items[ $store ] = array(
				'store'     => $store_sale,
				'product'   => $product_sale,
				'fromCard'  => $from_card && $product_sale,
				'api'       => $api_sale,
				'target'    => $target,
				'snapshot'  => $snapshot,
				'url'       => $url,
				'sponsored' => $link['sponsored'],
				'search'    => $search,
				'label'     => $labelled_stores[ $store ],
			);
		}
		return $items;
	}

	private static function flyerOffer( string $store, array $candidate, string $kind, array $design, bool $preview, int $at ): void {
		$focus  = 'sale_focus' === $design['displayMode'];
		$target = $candidate['target'];
		$label  = $candidate['label'];
		$rel    = $candidate['sponsored'] ? 'sponsored nofollow noopener' : 'noopener';
		?>
		<div class="jab-flyer-offer" data-jab-flyer-offer="<?php echo esc_attr( $store ); ?>"
			<?php if ( $target && ! $preview ) : ?>data-jab-flyer-token="<?php echo esc_attr( $target['signature'] ); ?>" data-jab-offer-page="<?php echo esc_url( $target['page'] ); ?>" data-jab-catalog-item="<?php echo esc_attr( $target['item'] ); ?>"<?php endif; ?>
			<?php echo $kind ? '' : 'hidden'; ?>>
			<?php foreach ( array( 'api', 'product', 'store' ) as $type ) : ?>
				<?php
				$window = $candidate[ $type ];
				if ( ! $window && ( 'api' !== $type || ! $target ) ) { continue; }
				$api_label = sprintf( __( '%sでセール中', 'jimmy-affiliate-box' ), $label );
				$title = 'store' === $type ? $label . ' · ' . $window['title'] : $api_label;
				$end = 'api' === $type || empty( $window['end'] ) ? null : $window['end'] - 1;
				if ( $focus ) {
					if ( 'api' === $type ) {
						$title = match ( $store ) {
							'amazon'  => __( 'Amazon タイムセール', 'jimmy-affiliate-box' ),
							'rakuten' => __( '楽天市場 期間限定販売', 'jimmy-affiliate-box' ),
							default   => $api_label,
						};
						// Cache expiry can bound the selection window, but is never a sale deadline.
						$raw_sale = $candidate['snapshot']['sale'] ?? array();
						$end = empty( $raw_sale['endUnknown'] ) ? ( $raw_sale['end'] ?? null ) : null;
					} else {
						$title = str_starts_with( $window['title'], $label ) ? $window['title'] : $label . ' · ' . $window['title'];
					}
				}
				?>
				<div class="jab-flyer-sale-heading<?php echo $focus ? ' jab-focus-heading' : ''; ?>"<?php if ( $focus && 'product' === $type && $candidate['fromCard'] ) : ?> data-jab-from-card<?php endif; ?> data-jab-flyer-sale="<?php echo esc_attr( $type ); ?>" data-start="<?php echo esc_attr( (string) ( $window['start'] ?? 0 ) ); ?>" data-end="<?php echo esc_attr( (string) ( $window['end'] ?? 0 ) ); ?>"<?php echo $kind === $type ? '' : ' hidden'; ?>>
					<?php if ( $focus ) : ?>
						<strong><a class="jab-flyer-destination" href="<?php echo esc_url( $candidate['url'] ); ?>" data-jab-store="<?php echo esc_attr( $store ); ?>" target="_blank" <?php if ( $preview ) : ?>data-jab-preview-link rel="noopener noreferrer"<?php else : ?>rel="<?php echo esc_attr( $rel ); ?>"<?php endif; ?>><?php echo esc_html( $title ); ?></a></strong>
						<?php Coupons::saleDeadline( $end, false, 'api' === $type ); ?>
					<?php else : ?>
						<strong><?php echo esc_html( $title ); ?></strong><?php if ( $end ) { Coupons::saleDeadline( $end, false ); } ?>
					<?php endif; ?>
				</div>
			<?php endforeach; ?>
			<?php if ( $target && $design['showPrice'] ) : ?>
				<?php self::catalogInfo( $target, $candidate['snapshot'], true, ! $focus, true, $design['showPriceAt'], $preview, $at, true ); ?>
			<?php endif; ?>
			<?php if ( ! $focus ) : ?>
			<a class="jab-flyer-destination" href="<?php echo esc_url( $candidate['url'] ); ?>" data-jab-store="<?php echo esc_attr( $store ); ?>" target="_blank" <?php if ( $preview ) : ?>data-jab-preview-link rel="noopener noreferrer"<?php else : ?>rel="<?php echo esc_attr( $rel ); ?>"<?php endif; ?>>
				<?php echo esc_html( sprintf( $candidate['search'] ? __( '%sで探す', 'jimmy-affiliate-box' ) : __( '%sの商品ページへ', 'jimmy-affiliate-box' ), $label ) ); ?><span aria-hidden="true"> ↗</span>
			</a>
			<?php endif; ?>
			<?php if ( $target && $design['showPrice'] && ! in_array( $store, array( 'amazon', 'aliexpress' ), true ) ) : ?>
				<div data-jab-flyer-credit<?php echo empty( $candidate['snapshot']['price'] ) ? ' hidden' : ''; ?>><?php self::catalogCredit( $store ); ?></div>
			<?php endif; ?>
		</div>
		<?php
	}

	private static function editorSales( array $product, array $settings, array $snapshots ): array {
		$sales = array();
		foreach ( Catalog::FIELDS as $store => $field ) {
			$item = $product[ $field ] ?? '';
			if ( 'aliexpress' === $store && ! $item ) {
				continue;
			}
			$snapshot = $snapshots[ $store ] ?? ( $item && Search::catalogKey( $store, true ) ? Catalog::snapshot( $store, $item, true ) : array() );
			$period = $snapshot['sale'] ?? null;
			$end = (int) ( $period['end'] ?? 0 );
			$shared = $settings['storeSales'][ $store ] ?? array();
			$shared_end = Model::timestamp( $shared['expires'] ?? '', true );
			$sales[ $store ] = array(
				'state' => ! empty( $snapshot['at'] ) ? 'checked' : ( $item && Search::catalogKey( $store, true ) ? 'pending' : 'unavailable' ),
				'checked' => ! empty( $snapshot['at'] ) ? wp_date( 'm/d H:i', $snapshot['at'] ) : '',
				'item' => $end > time() && (int) ( $period['start'] ?? 0 ) <= time() ? array(
					'discount' => $snapshot['discount']['percent'] ?? '',
					'end' => empty( $period['endUnknown'] ) ? wp_date( 'n/j H:i', $end ) : '',
				) : null,
				'shared' => $shared_end >= time() ? array(
					'title' => $shared['title'],
					'start' => $shared['starts'],
					'end' => $shared['expires'],
				) : null,
			);
		}
		return $sales;
	}

	private static function activeSale( array $snapshot, ?int $now = null ): bool {
		$now ??= time();
		return ( $snapshot['sale']['start'] ?? PHP_INT_MAX ) <= $now && $now < ( $snapshot['sale']['end'] ?? 0 );
	}

	private static function secondarySale( array $target, array $snapshot, bool $preview, int $at ): void {
		$percent = self::activeSale( $snapshot, $at ) ? ( $snapshot['discount']['percent'] ?? '' ) : '';
		$end     = $percent && empty( $snapshot['sale']['endUnknown'] ) ? (int) $snapshot['sale']['end'] : null;
		?>
		<p class="jab-item-promotion" data-jab-secondary-sale="<?php echo esc_attr( $target['provider'] ); ?>"
			<?php if ( ! $preview ) : ?> data-jab-offer-token="<?php echo esc_attr( $target['signature'] ); ?>" data-jab-offer-page="<?php echo esc_url( $target['page'] ); ?>" data-jab-catalog-item="<?php echo esc_attr( $target['item'] ); ?>"<?php endif; ?>
			<?php echo $percent ? '' : 'hidden'; ?>>
			<?php esc_html_e( '商品セール', 'jimmy-affiliate-box' ); ?>
			<span class="jab-sale-flag"><strong><?php echo esc_html( $percent ); ?></strong><?php Coupons::saleDeadline( $end, true, true ); ?></span>
		</p>
		<?php
	}

	private static function catalogInfo( array $catalog, array $snapshot, bool $price, bool $sale, bool $comparison, bool $show_time, bool $preview, int $at, bool $flyer = false ): void {
		$amazon    = 'amazon' === $catalog['provider'];
		$offer_url = $preview ? Affiliate::previewUrl( array(), $catalog['provider'], array( 'url' => $catalog['url'] ) ) : $catalog['url'];
		$has_price = $price && ! empty( $snapshot['price'] );
		list( $amount, $tax ) = Catalog::priceParts( $snapshot['price'] ?? '' );
		$active    = self::activeSale( $snapshot, $at );
		$has_sale  = $sale && $active;
		$end       = $has_sale && empty( $snapshot['sale']['endUnknown'] ) ? (int) $snapshot['sale']['end'] : null;
		$comparison_data = $flyer && ! $active ? array() : ( $snapshot['discount'] ?? array() );
		$rate      = $comparison && ( empty( $comparison_data['timed'] ) || $active ) ? ( $comparison_data['percent'] ?? '' ) : '';
		$rate_end  = $has_price && $rate ? $end : null;
		?>
		<div class="jab-catalog-offer">
			<div class="jab-offer-line">
			<?php if ( $sale ) : ?>
				<span class="jab-catalog-sale" data-jab-catalog-sale<?php echo $has_sale ? '' : ' hidden'; ?>><?php echo esc_html( 'rakuten' === $catalog['provider'] ? __( '期間限定販売中', 'jimmy-affiliate-box' ) : __( 'セール中', 'jimmy-affiliate-box' ) ); ?></span>
			<?php endif; ?>
			<?php if ( $price ) : ?>
				<div class="jab-catalog-price" data-jab-catalog-price<?php echo $has_price ? '' : ' hidden'; ?>>
					<div class="jab-amount-row">
						<?php if ( $offer_url ) : ?>
							<a class="jab-offer-price-link" href="<?php echo esc_url( $offer_url ); ?>" data-jab-store="<?php echo esc_attr( $catalog['provider'] ); ?>" target="_blank" <?php if ( $preview ) : ?>data-jab-preview-link rel="noopener noreferrer"<?php else : ?>rel="sponsored nofollow noopener"<?php endif; ?>>
						<?php endif; ?>
							<span class="jab-price-highlight"><strong data-jab-amount><?php echo esc_html( $amount ); ?></strong></span><small class="jab-price-tax" data-jab-price-tax<?php echo $tax ? '' : ' hidden'; ?>><?php echo esc_html( $tax ); ?></small>
						<?php if ( $offer_url ) : ?></a><?php endif; ?>
						<?php if ( $comparison ) : ?>
							<span class="jab-sale-flag">
								<span class="jab-discount-rate" data-jab-discount-rate<?php echo $rate ? '' : ' hidden'; ?>><?php echo esc_html( $rate ); ?></span>
								<?php if ( $sale ) { Coupons::saleDeadline( $rate_end, true, true ); } ?>
							</span>
						<?php endif; ?>
					</div>
					<?php if ( $comparison ) { Coupons::discountMarkup( $comparison_data, $active ); } ?>
					<div class="jab-price-checked">
						<span><?php echo esc_html( Model::labels()[ $catalog['provider'] ] ); ?></span>
						<?php if ( $show_time || $amazon ) : ?>
							<small><time><?php echo esc_html( $has_price ? wp_date( 'Y/m/d H:i', $snapshot['at'] ) : '' ); ?></time> <?php esc_html_e( '時点', 'jimmy-affiliate-box' ); ?></small>
							<?php if ( $amazon ) : ?>
								<details class="jab-price-details">
									<summary aria-label="<?php esc_attr_e( 'Amazonの価格について', 'jimmy-affiliate-box' ); ?>">ⓘ</summary>
									<p><?php esc_html_e( '価格および在庫状況は表示された日付・時刻の時点のものであり、変更される場合があります。購入時にAmazon.co.jpに表示される価格および在庫状況が適用されます。', 'jimmy-affiliate-box' ); ?></p>
								</details>
							<?php endif; ?>
						<?php endif; ?>
					</div>
				</div>
			<?php endif; ?>
			</div>
			<?php if ( $sale ) { Coupons::saleDeadline( $rate_end ? null : $end, false, true ); } ?>
		</div>
		<?php
	}

	public static function amazonArticleNote( string $content ): string {
		if ( ! str_contains( $content, 'data-jab-amazon-note' ) || str_contains( $content, 'data-jab-amazon-article-note' ) ) {
			return $content;
		}
		return $content . '<aside data-jab-amazon-article-note class="jab-article-credit" hidden>' . self::amazonDisclaimer() . '</aside>';
	}

	private static function amazonDisclaimer(): string {
		return esc_html__( 'このサイトに掲載される一部のコンテンツはAmazonから提供されています。このコンテンツは現状のまま提供され、随時変更または削除される場合があります。', 'jimmy-affiliate-box' );
	}

	private static function catalogCredit( string $provider ): void {
		if ( 'aliexpress' === $provider ) {
			return;
		}
		?>
		<div class="jab-catalog-credit<?php echo 'yahoo' === $provider ? ' jab-yahoo-credit' : ''; ?>">
			<?php if ( 'amazon' === $provider ) : ?>
				<?php echo self::amazonDisclaimer(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by amazonDisclaimer(). ?>
			<?php elseif ( 'yahoo' === $provider ) : ?>
				<span style="margin:15px 15px 15px 15px"><a href="https://developer.yahoo.co.jp/sitemap/">Webサービス by Yahoo! JAPAN</a></span>
			<?php else : ?>
				<a href="https://developers.rakuten.com/" target="_blank">Supported by Rakuten Developers</a>
			<?php endif; ?>
		</div>
		<?php
	}
}
