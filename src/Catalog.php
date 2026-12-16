<?php
/** Store-specific offer display and short-lived refresh. */

namespace Jimmy\AffiliateBox;

defined( 'ABSPATH' ) || exit;

final class Catalog {
	public const FIELDS    = array( 'amazon' => 'asin', 'rakuten' => 'rakutenId', 'yahoo' => 'yahooId', 'aliexpress' => 'aliexpressId' );
	private const TTL      = DAY_IN_SECONDS;
	private const REFRESH_LEAD = 5 * MINUTE_IN_SECONDS;
	private const UNKNOWN_SALE_TTL = 30 * MINUTE_IN_SECONDS;
	private const REFRESH  = 'jab_refresh_catalog';
	private const PURGE    = 'jab_purge_catalog';
	private const WORK     = 'jab_catalog_refresh_batch';

	public static function register(): void {
		add_action( 'wp_ajax_jab_catalog', array( self::class, 'ajax' ) );
		add_action( 'wp_ajax_nopriv_jab_catalog', array( self::class, 'ajax' ) );
		add_action( self::REFRESH, array( self::class, 'refresh' ), 10, 3 );
		add_action( self::PURGE, array( self::class, 'purge' ) );
		add_action( self::WORK, array( self::class, 'work' ) );
	}

	public static function offer( string $key, array $row ): array {
		$offer = array( 'price' => '', 'sale' => null, 'at' => time() );
		if ( 'asin' === $key ) {
			$offer['priceReason'] = 'no_offer';
			foreach ( (array) ( $row['offersV2']['listings'] ?? array() ) as $listing ) {
				if ( true !== ( $listing['isBuyBoxWinner'] ?? false ) || 'New' !== ( $listing['condition']['value'] ?? '' ) ) {
					continue;
				}
				$availability = str_replace( '_', '', strtoupper( (string) ( $listing['availability']['type'] ?? '' ) ) );
				if ( ! in_array( $availability, array( 'INSTOCK', 'INSTOCKSCARCE', 'LEADTIME' ), true ) ) {
					$offer['priceReason'] = 'availability';
					continue;
				}
				$deal = (array) ( $listing['dealDetails'] ?? array() );
				if ( ! empty( $listing['violatesMAP'] ) || ( ! empty( $listing['type'] ) && ! in_array( $listing['type'], array( 'LIGHTNINGDEAL', 'LIGHTNING_DEAL' ), true ) )
					|| ( $deal && 'ALL' !== ( $deal['accessType'] ?? '' ) ) ) {
					$offer['priceReason'] = 'conditional';
					continue;
				}
				$money = $listing['price']['money'] ?? array();
				if ( 'JPY' === ( $money['currency'] ?? '' ) ) {
					$offer['price'] = self::yen( $money['amount'] ?? null );
				}
				if ( ! $offer['price'] ) {
					$offer['priceReason'] = 'missing_amount';
					continue;
				}
				unset( $offer['priceReason'] );
				$offer['sale'] = $offer['price'] ? self::saleWindow( $deal, $offer['at'] ) : null;
				$reference = $listing['price']['savingBasis'] ?? array();
				$basis = match ( $reference['savingBasisType'] ?? '' ) {
					'WAS_PRICE', 'WASPRICE' => __( 'Amazonの過去価格', 'jimmy-affiliate-box' ),
					'LIST_PRICE', 'LISTPRICE' => 'メーカー希望小売価格' === ( $reference['savingBasisTypeLabel'] ?? '' )
						? __( 'メーカー希望小売価格', 'jimmy-affiliate-box' )
						: __( 'Amazon掲載の参考価格', 'jimmy-affiliate-box' ),
					default => '',
				};
				if ( $offer['price'] && $basis && 'JPY' === ( $reference['money']['currency'] ?? '' ) ) {
					$discount = Model::discount( Model::yenAmount( $reference['money']['amount'] ?? 0 ), Model::yenAmount( $money['amount'] ?? 0 ), $basis );
					if ( $discount ) {
						$offer['discount'] = $discount + array( 'timed' => (bool) $deal );
					}
				}
				break;
			}
		} elseif ( 'aliexpressId' === $key ) {
			if ( 'JPY' === ( $row['target_sale_price_currency'] ?? '' ) ) {
				$offer['price'] = self::yen( $row['target_sale_price'] ?? null );
			}
			if ( ! $offer['price'] && 'JPY' === ( $row['sale_price_currency'] ?? '' ) ) {
				$offer['price'] = self::yen( $row['sale_price'] ?? null );
			}
		} elseif ( 'rakutenId' === $key && 1 === (int) ( $row['availability'] ?? 0 ) ) {
			$price = self::yen( $row['itemPrice'] ?? null );
			$tax   = isset( $row['taxFlag'] ) ? ( 0 === (int) $row['taxFlag'] ? __( '税込', 'jimmy-affiliate-box' ) : __( '税抜', 'jimmy-affiliate-box' ) ) : '';
			$min   = $row['itemPriceMin3'] ?? null;
			$max   = $row['itemPriceMax3'] ?? null;
			$range = is_numeric( $min ) && is_numeric( $max ) && $min < $max;
			$offer['price'] = $price ? ( $range && self::yen( $min ) ? self::yen( $min ) . '〜' : $price ) . ( $tax ? '（' . $tax . '）' : '' ) : '';
			$offer['sale'] = self::period( self::retailDate( $row['startTime'] ?? '' ), self::retailDate( $row['endTime'] ?? '' ) );
		} elseif ( 'yahooId' === $key && true === ( $row['inStock'] ?? false ) ) {
			$price = self::yen( $row['price'] ?? null );
			$tax   = $row['priceLabel']['taxable'] ?? null;
			$offer['price'] = $price . ( $price && is_bool( $tax ) ? '（' . ( $tax ? __( '税込', 'jimmy-affiliate-box' ) : __( '税抜', 'jimmy-affiliate-box' ) ) . '）' : '' );
			$label = $row['priceLabel'] ?? array();
			$sale_amount = Model::yenAmount( $label['discountedPrice'] ?? 0 );
			if ( $sale_amount && Model::yenAmount( $row['price'] ?? 0 ) === $sale_amount ) {
				$offer['sale'] = self::period( absint( $label['periodStart'] ?? 0 ), absint( $label['periodEnd'] ?? 0 ) );
				$discount = Model::discount( Model::yenAmount( $label['defaultPrice'] ?? 0 ), $sale_amount );
				if ( $offer['sale'] && $discount ) {
					$offer['discount'] = $discount + array( 'timed' => true );
				}
			}
		}
		return $offer;
	}

	private static function yen( mixed $amount ): string {
		return is_numeric( $amount ) && $amount > 0 && $amount <= 100000000 && (float) (int) $amount === (float) $amount ? number_format_i18n( (int) $amount ) . __( '円', 'jimmy-affiliate-box' ) : '';
	}

	private static function saleWindow( array $deal, int $observed_at ): ?array {
		if ( ! $deal ) {
			return null;
		}
		$start = self::instant( $deal['startTime'] ?? '' );
		$end   = self::instant( $deal['endTime'] ?? '' );
		if ( ( ! empty( $deal['startTime'] ) && ! $start ) || ( ! empty( $deal['endTime'] ) && ! $end ) ) {
			return null;
		}
		$period = self::period( $start ?: $observed_at, $end ?: $observed_at + self::UNKNOWN_SALE_TTL );
		return $period && ! $end ? $period + array( 'endUnknown' => true ) : $period;
	}

	private static function retailDate( mixed $value ): int {
		if ( ! is_string( $value ) || ! preg_match( '~^[0-9T:+/Z .-]{8,40}$~D', $value ) ) {
			return 0;
		}
		$iso = self::instant( $value );
		if ( $iso ) {
			return $iso;
		}
		$value = str_replace( 'T', ' ', $value );
		$zone = new \DateTimeZone( 'Asia/Tokyo' );
		foreach ( array( 'Y-m-d H:i', 'Y-m-d H:i:s', 'Y/m/d H:i', 'YmdHi' ) as $format ) {
			$date = \DateTimeImmutable::createFromFormat( '!' . $format, $value, $zone );
			if ( $date && $date->format( $format ) === $value ) {
				return $date->getTimestamp();
			}
		}
		return 0;
	}

	private static function period( int $start, int $end ): ?array {
		return $start && $end && $start < $end ? array( 'start' => $start, 'end' => $end ) : null;
	}

	private static function instant( mixed $value ): int {
		if ( ! is_string( $value ) || ! preg_match( '/^\d{4}-\d\d-\d\dT\d\d:\d\d(?::\d\d(?:\.\d{1,6})?)?(?:Z|[+-]\d\d:\d\d)$/D', $value ) ) {
			return 0;
		}
		return (int) strtotime( $value );
	}

	public static function remember( string $provider, array $rows ): void {
		$account = Search::catalogKey( $provider, true );
		if ( ! $account ) {
			return;
		}
		if ( $rows && ! wp_next_scheduled( self::PURGE ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', self::PURGE );
		}
		foreach ( $rows as $row ) {
			if ( self::FIELDS[ $provider ] !== $row['key'] || ! self::valid( $provider, $row['id'] ) ) {
				continue;
			}
			$entry = array_intersect_key( $row, array_flip( array( 'image', 'name', 'maker', 'price', 'priceReason', 'at', 'sale', 'discount', 'normalUrl' ) ) );
			$entry['until'] = $entry['at'] + self::TTL;
			set_transient( self::cacheKey( $account, $row['id'] ), $entry, self::TTL );
		}
	}

	public static function targets( array $product, array $buttons, array $links, ?array &$reasons = null ): array {
		$preferred = $product['catalogProvider'] ?? '';
		$sources   = array_unique( array_filter( array_merge( array( $preferred ), $product['catalogSources'] ?? array() ) ) );
		$sources   = $sources ?: array_keys( self::FIELDS );
		$targets   = array();
		foreach ( $sources as $provider ) {
			if ( ! isset( self::FIELDS[ $provider ] ) || empty( $product[ self::FIELDS[ $provider ] ] ) ) {
				continue;
			}
			$reason = '';
			$target = self::source( $provider, $product[ self::FIELDS[ $provider ] ], $buttons[ $provider ] ?? array(), $links[ $provider ] ?? array(), $reason );
			if ( $target ) {
				$signature = self::signature( $product, $provider );
				if ( $signature ) {
					$targets[ $provider ] = $target + array( 'signature' => $signature );
					continue;
				}
				$reason = 'affiliate';
			}
			if ( null !== $reasons ) {
				$reasons[ $provider ] = $reason;
			}
		}
		return $targets;
	}

	private static function source( string $provider, string $item, array $button, array $link, string &$reason ): array {
		if ( ! self::valid( $provider, $item ) ) {
			$reason = 'unmatched';
			return array();
		}
		if ( ! Search::catalogKey( $provider ) ) {
			$reason = 'settings';
			return array();
		}

		if ( 'amazon' === $provider ) {
			$ordinary = Affiliate::previewUrl( $button, $provider, $link );
			if ( $ordinary && ! Affiliate::searchPage( $button, $provider, $ordinary ) && ! Search::amazonProductLink( $ordinary, $item ) ) {
				$reason = 'unmatched';
				return array();
			}
			$url = Search::amazonCatalogUrl( $item );
			return $url ? array( 'provider' => $provider, 'url' => $url, 'item' => $item, 'page' => '' ) : array();
		}

		$url = $link['url'] ?? '';
		$ordinary = $link['destination'] ?? $button['url'] ?? '';
		if ( 'aliexpress' === $provider ) {
			if ( ! $url && 'aliexpress' === ( $button['mode'] ?? '' ) ) {
				$url = $button['affiliateUrl'] ?? '';
			}
			if ( $item === AliExpress::itemId( $ordinary ) && AliExpress::promotionUrl( $url ) ) {
				return array( 'provider' => $provider, 'url' => $url, 'item' => $item, 'page' => AliExpress::productUrl( $ordinary ) );
			}
			$reason = 'unmatched';
			return array();
		}
		if ( 'yahoo' === $provider && ( $destination = self::yahooProductUrl( $ordinary, $item ) ) ) {
			// Yahoo's API also returns ordinary product links. We can attribute and link its product data directly.
			$native = Search::nativeLink( $provider, $button['nativeUrl'] ?? '', $destination ) ? $button['nativeUrl'] : '';
			$allowed = ! empty( $button['permitted'] ) ? ( $button['affiliateUrl'] ?? '' ) : '';
			$catalog_url = $native ?: $destination;
			foreach ( array( $allowed, $url ) as $candidate ) {
				if ( self::valueCommerceTarget( $candidate ) && $destination === self::yahooProductUrl( $candidate, $item ) ) {
					$catalog_url = $candidate;
				}
			}
			return array( 'provider' => $provider, 'url' => $catalog_url, 'item' => $item, 'page' => $destination );
		}
		if ( 'rakuten' === $provider && ( $destination = self::rakutenDestination( $ordinary, $item ) ) ) {
			$native = $button['nativeUrl'] ?? '';
			if ( Search::nativeLink( $provider, $native, $destination ) ) {
				return array( 'provider' => $provider, 'url' => $native, 'item' => $item, 'page' => $destination );
			}
			if ( empty( $link['sponsored'] ) ) {
				return array( 'provider' => $provider, 'url' => $destination, 'item' => $item, 'page' => $destination );
			}
		}
		if ( ! $url || empty( $link['sponsored'] ) ) {
			$reason = $url ? 'ordinary_link' : 'affiliate';
			return array();
		}
		$mode = $link['mode'] ?? $button['mode'] ?? '';
		$native = Search::nativeLink( $provider, $button['nativeUrl'] ?? '', $button['url'] ?? '' )
			? $button['nativeUrl'] : ( ! empty( $button['permitted'] ) ? ( $button['affiliateUrl'] ?? '' ) : '' );
		// Store buttons and catalog content can use separate affiliate links.
		if ( 'moshimo' === $mode && in_array( $button['mode'] ?? '', array( 'auto', 'moshimo' ), true )
			&& ! empty( $link['destination'] ) && $native ) {
			$url  = $native;
			$mode = 'yahoo' === $provider ? 'vc' : $provider;
		}
		$destination = '';
		if ( 'rakuten' === $provider ) {
			$destination = self::rakutenDestination( $url, $item );
			$ordinary    = $link['destination'] ?? $button['url'] ?? '';
			$known       = $ordinary ? self::rakutenDestination( $ordinary, $item ) : '';
			if ( ! in_array( $mode, array( 'rakuten', 'custom' ), true ) || 'hb.afl.rakuten.co.jp' !== wp_parse_url( $url, PHP_URL_HOST ) || ! $destination ) {
				$reason = 'affiliate';
				return array();
			}
			if ( $known ? $destination !== $known : trim( (string) wp_parse_url( $destination, PHP_URL_PATH ), '/' ) !== str_replace( ':', '/', $item ) ) {
				$reason = 'unmatched';
				return array();
			}
		}
		if ( 'yahoo' === $provider ) {
			$destination = self::yahooProductUrl( self::valueCommerceTarget( $url ), $item );
			if ( ! in_array( $mode, array( 'vc', 'custom' ), true ) || ! $destination ) {
				$reason = 'affiliate';
				return array();
			}
			$ordinary = $link['destination'] ?? $button['url'] ?? '';
			if ( $ordinary && $destination !== self::yahooProductUrl( $ordinary, $item ) ) {
				$reason = 'unmatched';
				return array();
			}
		}
		return array( 'provider' => $provider, 'url' => $url, 'item' => $item, 'page' => $destination );
	}

	public static function rakutenDestination( string $url, string $item ): string {
		$parts = wp_parse_url( $url );
		if ( 'https' !== ( $parts['scheme'] ?? '' ) || 443 !== ( $parts['port'] ?? 443 ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return '';
		}
		if ( 'hb.afl.rakuten.co.jp' === ( $parts['host'] ?? '' ) ) {
			parse_str( $parts['query'] ?? '', $query );
			$url = Model::url( $query['pc'] ?? '' );
		}
		$shop = explode( ':', $item, 2 )[0];
		return preg_match( '~^https://item\.rakuten\.co\.jp/([\w-]+)/([\w-]+)/?(?:\?[\w.%=&+-]+)?$~D', $url, $match ) && $shop === $match[1]
			? 'https://item.rakuten.co.jp/' . $match[1] . '/' . $match[2] . '/' : '';
	}

	private static function valueCommerceQuery( string $url ): array {
		$parts = wp_parse_url( $url );
		if ( 'https' !== ( $parts['scheme'] ?? '' ) || 'ck.jp.ap.valuecommerce.com' !== ( $parts['host'] ?? '' )
			|| '/servlet/referral' !== ( $parts['path'] ?? '' ) || 443 !== ( $parts['port'] ?? 443 ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return array();
		}
		parse_str( $parts['query'] ?? '', $query );
		foreach ( array( 'sid', 'pid' ) as $key ) {
			if ( ! is_string( $query[ $key ] ?? null ) || ! preg_match( '/^[0-9]{1,20}$/D', $query[ $key ] ) ) {
				return array();
			}
		}
		return $query;
	}

	private static function valueCommerceTarget( string $url ): string {
		return Model::url( self::valueCommerceQuery( $url )['vc_url'] ?? '' );
	}

	public static function valueCommercePrefix( string $url ): string {
		$query = self::valueCommerceQuery( $url );
		return $query && '' === ( $query['vc_url'] ?? null ) ? $url : '';
	}

	public static function yahooAffiliateUrl( string $url, string $item, string $prefix ): string {
		$account = self::valueCommerceQuery( $prefix );
		$query   = self::valueCommerceQuery( $url );
		return $account && $query && $account['sid'] === $query['sid'] && $account['pid'] === $query['pid']
			&& self::yahooProductUrl( self::valueCommerceTarget( $url ), $item ) ? $url : '';
	}

	public static function yahooProductUrl( string $url, string $item, bool $exact = true ): string {
		$target = self::valueCommerceTarget( $url );
		if ( $target ) {
			$url = $target;
		}
		$parts = wp_parse_url( $url );
		if ( ! in_array( $parts['scheme'] ?? '', array( 'http', 'https' ), true ) || 'store.shopping.yahoo.co.jp' !== ( $parts['host'] ?? '' )
			|| isset( $parts['query'] ) || isset( $parts['fragment'] ) || isset( $parts['port'] ) || isset( $parts['user'] ) || isset( $parts['pass'] )
			|| ! preg_match( '~^/([\w-]+)/([\w-]+)\.html$~D', $parts['path'] ?? '', $match )
			|| ( $item !== $match[1] . '_' . $match[2] && ( $exact || $item !== $match[2] ) ) ) {
			return '';
		}
		return 'https://store.shopping.yahoo.co.jp' . $parts['path'];
	}

	private static function valid( string $provider, string $item ): bool {
		if ( strlen( $item ) > 128 ) {
			return false;
		}
		return match ( $provider ) {
			'amazon'  => (bool) preg_match( '/^[A-Z0-9]{10}$/D', $item ),
			'rakuten' => (bool) preg_match( '/^[\w-]+:[\w-]+$/D', $item ),
			'yahoo'   => (bool) preg_match( '/^[\w-]+_[\w-]+$/D', $item ),
			'aliexpress' => (bool) preg_match( '/^[0-9]{5,24}$/D', $item ),
			default   => false,
		};
	}

	private static function signature( array $product, string $provider, bool $legacy = false ): string {
		$account  = Search::catalogKey( $provider );
		$item     = $product[ self::FIELDS[ $provider ] ?? '' ] ?? '';
		if ( ! $account || ! self::valid( $provider, $item ) ) {
			return '';
		}
		$catalog_button = $product['buttons'][ $provider ] ?? array();
		$button = array_intersect_key( $catalog_button, array_flip( array( 'url', 'affiliateUrl', 'nativeUrl', 'snippet', 'mode', 'enabled', 'permitted' ) ) );
		ksort( $button );
		$owner  = ! empty( $product['article'] ) ? 'article|' . $product['article'] : ( $product['id'] ?? 0 ) . '|'
			. ( $legacy ? ( $product['revision'] ?? '' ) : hash( 'sha256', serialize( $button ) ) );
		return wp_hash( $account . '|' . $owner . '|' . $item, 'auth' );
	}

	private static function cacheKey( string $account, string $item ): string {
		return 'jab_catalog_' . md5( $account . '|' . $item );
	}

	/** Only a confirmed expiry can trigger an extra check for the post-sale price. */
	private static function saleRefreshAt( array $entry ): int {
		$sale = $entry['sale'] ?? array();
		return empty( $sale['endUnknown'] ) && Flyer::active( $sale, $entry['at'] ?? 0 ) ? $sale['end'] : 0;
	}

	private static function refreshAt( array $entry ): int {
		$until = $entry['until'] ?? ( isset( $entry['at'] ) ? $entry['at'] + self::TTL : 0 );
		$daily = max( 0, $until - self::REFRESH_LEAD );
		return min( $daily, self::saleRefreshAt( $entry ) ?: $daily );
	}

	public static function snapshot( string $provider, string $item, bool $editor = false ): array {
		$account = Search::catalogKey( $provider, $editor );
		$entry   = $account ? (array) get_transient( self::cacheKey( $account, $item ) ) : array();
		$now = time();
		if ( ( $entry['until'] ?? 0 ) <= $now ) {
			return array();
		}
		$sale = $entry['sale'] ?? null;
		if ( $sale && $sale['start'] <= $entry['at'] && $entry['at'] < $sale['end'] && $sale['end'] <= $now ) {
			unset( $entry['price'], $entry['discount'] );
		}
		if ( 'amazon' === $provider && isset( $entry['discount']['basis'] ) ) {
			$entry['discount']['basis'] = match ( $entry['discount']['basis'] ) {
				'過去価格' => __( 'Amazonの過去価格', 'jimmy-affiliate-box' ),
				'参考価格' => __( 'Amazon掲載の参考価格', 'jimmy-affiliate-box' ),
				default => $entry['discount']['basis'],
			};
		}
		return $entry;
	}

	/** Look up the selected listing for the authenticated product editor. */
	public static function editorListing( array $product, string $provider, string $url, bool $refresh = true ): array {
		$item = $product[ self::FIELDS[ $provider ] ?? '' ] ?? '';
		if ( ! $url || ! self::valid( $provider, $item ) || ! Search::catalogKey( $provider, true ) ) {
			return array();
		}
		$entry = self::snapshot( $provider, $item, true );
		if ( ! $entry ) {
			if ( self::refreshIssue( $provider, $item ) ) {
				return array();
			}
			if ( $refresh ) {
				self::queue( $provider, $item, $product['jan'] ?? '' );
			}
			return array( 'pending' => true );
		}
		return $url === ( $entry['normalUrl'] ?? '' ) ? $entry : array();
	}

	public static function enqueue(): void {
		if ( wp_script_is( 'jab-catalog', 'enqueued' ) ) {
			return;
		}
		wp_enqueue_script( 'jab-catalog', JAB_URL . 'assets/catalog.js', array( 'jab-box' ), JAB_VERSION, true );
		wp_localize_script(
			'jab-catalog',
			'jabCatalog',
			array( 'url' => admin_url( 'admin-ajax.php', 'relative' ) )
		);
	}

	public static function ajax(): void {
		nocache_headers();
		header( 'Cache-Control: no-store, private, max-age=0' );
		$raw  = wp_unslash( $_POST['items'] ?? '' );
		$list = is_string( $raw ) && strlen( $raw ) < 6000 ? json_decode( $raw, true ) : null;
		if ( ! is_array( $list ) || count( $list ) > 20 ) {
			wp_send_json_error( null, 400 );
		}
		$products = array();
		$result = array();
		foreach ( $list as $key => $signature ) {
			if ( ! is_string( $signature ) ) {
				continue;
			}
			if ( preg_match( '/^inline:([1-9][0-9]*):(amazon|rakuten|yahoo|aliexpress):([\w:-]{1,128})$/D', (string) $key, $parts ) ) {
				$post = get_post( absint( $parts[1] ) );
				if ( ! $post || ( ( ! is_post_publicly_viewable( $post ) || post_password_required( $post ) ) && ! current_user_can( 'edit_post', $post->ID ) ) ) {
					continue;
				}
				$provider = $parts[2];
				$product  = array( 'article' => $post->ID, self::FIELDS[ $provider ] => $parts[3] );
			} elseif ( preg_match( '/^([1-9][0-9]*)(?::(amazon|rakuten|yahoo|aliexpress)(?::([\w:-]{1,128}))?)?$/D', (string) $key, $parts ) ) {
				$id = absint( $parts[1] );
				$product = $products[ $id ] ??= Products::get( $id );
				$provider = $parts[2] ?? ( $product['catalogProvider'] ?? '' );
				if ( $product && isset( $parts[3] ) ) {
					$base = $product;
					$product = null;
					foreach ( $base['variants'] ?? array() as $variant ) {
						$option = Variants::product( $base, $variant );
						if ( $parts[3] === ( $option[ self::FIELDS[ $provider ] ] ?? '' ) && hash_equals( self::signature( $option, $provider ), $signature ) ) {
							$product = $option;
							break;
						}
					}
				}
			} else {
				continue;
			}
			$expected = $product ? self::signature( $product, $provider ) : '';
			if ( ! $expected || ! is_string( $signature ) || ( ! hash_equals( $expected, $signature ) && ! hash_equals( self::signature( $product, $provider, true ), $signature ) ) ) {
				continue;
			}
			$item     = $product[ self::FIELDS[ $provider ] ];
			$snapshot = self::snapshot( $provider, $item );
			if ( Model::settings()['dailyOffers'] ) {
				self::queue( $provider, $item, $product['jan'] ?? '', self::refreshAt( $snapshot ), false );
				$end = self::saleRefreshAt( $snapshot );
				if ( $end && ! self::refreshIssue( $provider, $item ) ) {
					$snapshot['refreshAt'] = $end;
				}
			}
			if ( ( $snapshot['until'] ?? 0 ) > time() ) {
				list( $snapshot['displayAmount'], $snapshot['displayTax'] ) = self::priceParts( $snapshot['price'] ?? '' );
				if ( ! empty( $snapshot['discount']['regular'] ) ) {
					$snapshot['discount']['regular'] = Model::displayPrice( $snapshot['discount']['regular'] );
				}
				$snapshot['displayAt'] = wp_date( 'Y/m/d H:i', $snapshot['at'] );
				$snapshot['displayEnd'] = ! empty( $snapshot['sale'] ) && empty( $snapshot['sale']['endUnknown'] ) ? wp_date( 'n/j H:i', $snapshot['sale']['end'] ) : '';
				$result[ $key ] = $snapshot;
			} elseif ( isset( $parts[2] ) && Model::settings()['dailyOffers'] && ! self::refreshIssue( $provider, $item ) ) {
				$result[ $key ] = array( 'pending' => true );
			}
		}
		wp_send_json_success( (object) $result );
	}

	public static function refreshIssue( string $provider, string $item ): string {
		if ( ! self::valid( $provider, $item ) ) {
			return '';
		}
		$job = get_option( 'jab_catalog_watch_' . $provider, array() )[ $item ] ?? array();
		$state = $job['state'] ?? '';
		return ( $job['expires'] ?? 0 ) > time() && ( $job['account'] ?? '' ) === Search::catalogKey( $provider, true )
			&& in_array( $state, array( 'unmatched', 'settings' ), true ) ? $state : '';
	}

	public static function priceParts( string $price ): array {
		if ( preg_match( '/^(.+円)\s*(（[^（）]+）)$/u', $price, $matches ) ) {
			return array( Model::displayPrice( $matches[1] ), $matches[2] );
		}
		return array( Model::displayPrice( $price ), '' );
	}

	/** Enqueue an exact product, coalescing requests for every card that uses it. */
	public static function queue( string $provider, string $item, string $jan = '', int $due = 0, bool $editor = true, bool $force = false ): void {
		$account = Search::catalogKey( $provider, true );
		if ( ! self::valid( $provider, $item ) || ! $account || ( ! $editor && ! Model::settings()['dailyOffers'] ) ) {
			return;
		}
		$option = 'jab_catalog_watch_' . $provider;
		$lock = DatabaseLock::acquire( $option );
		if ( ! $lock ) {
			return;
		}
		try {
			$now = time();
			$jobs = (array) get_option( $option, array() );
			$job = $jobs[ $item ] ?? array();
			$due = max( $now, $due );
			if ( ( $job['expires'] ?? 0 ) > $now && ( $job['account'] ?? $account ) === $account ) {
				if ( $force && $editor && empty( $job['claimed'] ) && in_array( $job['state'] ?? '', array( 'settings', 'unmatched' ), true ) ) {
					$job['tries'] = 0;
					unset( $job['state'] );
				}
				// A live page must not cancel an existing rate-limit backoff or in-flight claim.
				$due = ! empty( $job['tries'] ) || ! empty( $job['claimed'] ) ? $job['due'] : min( $job['due'], $due );
				if ( ! $force && $job['due'] === $due && $job['expires'] > $now + 12 * HOUR_IN_SECONDS && ( ! $jan || ! empty( $job['jan'] ) ) && ( ! $editor || ! empty( $job['editor'] ) ) ) {
					if ( $due < PHP_INT_MAX ) {
						self::wake( $provider, $due );
					}
					return;
				}
			} else {
				$job = array( 'tries' => 0, 'claimed' => false );
			}
			$jobs[ $item ] = array_replace( $job, array(
				'due' => $due, 'jan' => $jan ?: ( $job['jan'] ?? '' ), 'expires' => $now + 2 * DAY_IN_SECONDS,
				'account' => $account, 'editor' => $editor || ! empty( $job['editor'] ), 'force' => $force || ! empty( $job['force'] ),
			) );
			update_option( $option, $jobs, false );
			if ( $due < PHP_INT_MAX ) {
				self::wake( $provider, $due );
			}
		} finally {
			DatabaseLock::release( $lock );
		}
	}

	private static function wake( string $provider, int $due ): void {
		$args = array( $provider );
		$scheduled = wp_next_scheduled( self::WORK, $args );
		if ( $scheduled && $scheduled <= $due ) {
			return;
		}
		if ( $scheduled ) {
			wp_unschedule_event( $scheduled, self::WORK, $args );
		}
		wp_schedule_single_event( $due, self::WORK, $args );
	}

	public static function watchProduct( array $product ): void {
		if ( ! empty( $product['manual'] ) || ! Model::settings()['dailyOffers'] ) {
			return;
		}
		foreach ( self::FIELDS as $provider => $field ) {
			$item = $product[ $field ] ?? '';
			if ( self::valid( $provider, $item ) && Search::catalogKey( $provider, true ) ) {
				$entry = self::snapshot( $provider, $item, true );
				self::queue( $provider, $item, $product['jan'] ?? '', self::refreshAt( $entry ), false );
			}
		}
		foreach ( $product['variants'] ?? array() as $variant ) {
			if ( $variant['asin'] !== ( $product['asin'] ?? '' ) ) {
				self::watchProduct( Variants::product( $product, $variant ) );
			}
		}
	}

	public static function work( string $provider ): void {
		$account = Search::catalogKey( $provider, true );
		if ( ! isset( self::FIELDS[ $provider ] ) || ! $account ) {
			return;
		}
		$automatic = (bool) Model::settings()['dailyOffers'];
		$option = 'jab_catalog_watch_' . $provider;
		$lock = DatabaseLock::acquire( $option );
		if ( ! $lock ) {
			self::wake( $provider, time() + 5 );
			return;
		}
		try {
			$now = time();
			$jobs = array_filter( (array) get_option( $option, array() ), static fn ( array $job ): bool => $job['expires'] > $now && ( $job['account'] ?? $account ) === $account && ( $automatic || ! empty( $job['editor'] ) ) );
			uasort( $jobs, static fn ( array $a, array $b ): int => $a['due'] <=> $b['due'] );
			$due = array();
			$inspected = 0;
			$batch_size = 'amazon' === $provider ? 10 : 1;
			foreach ( $jobs as $item => &$job ) {
				if ( $job['due'] > $now || count( $due ) >= $batch_size || ++$inspected > 40 ) {
					break;
				}
				if ( empty( $job['claimed'] ) && empty( $job['force'] ) ) {
					$entry = self::snapshot( $provider, (string) $item, true );
					$job['due'] = max( $job['due'], self::refreshAt( $entry ) );
				}
				if ( $job['due'] <= $now ) {
					$due[ $item ] = $job;
				}
			}
			unset( $job );
			foreach ( array_keys( $due ) as $item ) {
				$jobs[ $item ]['claimed'] = true;
				$jobs[ $item ]['due'] = $now + 90;
			}
			update_option( $option, $jobs, false );
			if ( $jobs && min( array_column( $jobs, 'due' ) ) < PHP_INT_MAX ) {
				self::wake( $provider, max( $now + 3, min( array_column( $jobs, 'due' ) ) ) );
			}
		} finally {
			DatabaseLock::release( $lock );
		}
		if ( ! $due ) {
			return;
		}
		// PHP converts numeric string array keys. Retailer identifiers are always strings.
		$items = array_map( 'strval', array_keys( $due ) );
		$result = 'amazon' === $provider && count( $items ) > 1
			? Search::amazonItems( $items )
			: Search::query( $provider, $items[0], true, $due[ $items[0] ]['jan'] );
		$found = is_wp_error( $result ) ? array() : array_column( array_filter( $result['items'], static fn ( array $row ): bool => ! empty( $row['normalUrl'] ) ), null, 'id' );
		$error_code = is_wp_error( $result ) ? $result->get_error_data() : null;

		$lock = DatabaseLock::acquire( $option );
		if ( ! $lock ) {
			return;
		}
		try {
			$now = time();
			$jobs = (array) get_option( $option, array() );
			foreach ( $items as $item ) {
				if ( empty( $jobs[ $item ]['claimed'] ) || ( $jobs[ $item ]['account'] ?? $account ) !== $account ) {
					continue;
				}
				$success = isset( $found[ $item ] );
				$tries = $success ? 0 : min( 5, $jobs[ $item ]['tries'] + 1 );
				$paused = in_array( $error_code, array( 401, 403 ), true );
				if ( ! $automatic && ( $success || $paused || $tries >= 5 || ! is_wp_error( $result ) ) ) {
					unset( $jobs[ $item ] );
					continue;
				}
				$delay = match ( true ) {
					$success => max( 3, self::refreshAt( $found[ $item ] ) - $now ),
					$tries >= 5 || ! is_wp_error( $result ) => DAY_IN_SECONDS,
					default => min( 900, 30 * ( 2 ** $tries ) ),
				};
				$jobs[ $item ]['tries'] = $tries;
				$jobs[ $item ]['claimed'] = false;
				$jobs[ $item ]['editor'] = ! $automatic;
				$jobs[ $item ]['force'] = ! $success && $tries < 5 && ! $paused && is_wp_error( $result ) && ! empty( $jobs[ $item ]['force'] );
				$jobs[ $item ]['state'] = $paused ? 'settings' : ( ! $success && ! is_wp_error( $result ) ? 'unmatched' : 'retry' );
				$jobs[ $item ]['due'] = $paused ? PHP_INT_MAX : $now + $delay;
			}
			update_option( $option, $jobs, false );
			if ( $jobs && min( array_column( $jobs, 'due' ) ) < PHP_INT_MAX ) {
				self::wake( $provider, max( $now + 3, min( array_column( $jobs, 'due' ) ) ) );
			}
		} finally {
			DatabaseLock::release( $lock );
		}
	}

	/** Current catalog status for the product management list. */
	public static function productStatus( array $product ): array {
		$result = array();
		if ( ! empty( $product['manual'] ) ) {
			return $result;
		}
		foreach ( self::FIELDS as $provider => $field ) {
			$item = $product[ $field ] ?? '';
			if ( ! self::valid( $provider, $item ) || ! Search::catalogKey( $provider, true ) ) {
				continue;
			}
			$entry = self::snapshot( $provider, $item, true );
			$job = get_option( 'jab_catalog_watch_' . $provider, array() )[ $item ] ?? array();
			if ( $entry ) {
				$result[ $provider ] = array(
					'at' => $entry['at'], 'state' => 'checked', 'price' => ! empty( $entry['price'] ),
					'sale' => Flyer::active( $entry['sale'] ?? array(), time() ),
				);
			} elseif ( ( $job['expires'] ?? 0 ) > time() ) {
				$result[ $provider ] = array(
					'at' => 0, 'state' => empty( $job['tries'] ) ? 'pending' : ( $job['state'] ?? 'retry' ),
					'price' => false, 'sale' => false,
				);
			}
		}
		return $result;
	}

	/** Accept events left by prior versions. */
	public static function refresh( string $provider, string $item, string $jan = '' ): void {
		self::queue( $provider, $item, $jan, 0, false );
	}

	public static function unschedule(): void {
		wp_unschedule_hook( self::REFRESH );
		wp_unschedule_hook( self::WORK );
		wp_unschedule_hook( self::PURGE );
	}

	public static function purge(): void {
		global $wpdb;
		$prefix = '_transient_timeout_';
		$expired = $wpdb->get_col( $wpdb->prepare(
			'SELECT option_name FROM %i WHERE option_name LIKE %s AND option_value+0 <= %d ORDER BY option_name LIMIT 1000',
			$wpdb->options,
			$wpdb->esc_like( $prefix . 'jab_catalog_' ) . '%',
			time()
		) );
		foreach ( $expired as $name ) {
			get_transient( substr( $name, strlen( $prefix ) ) );
		}
	}
}
