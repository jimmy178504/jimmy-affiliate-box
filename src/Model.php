<?php
namespace Jimmy\AffiliateBox;

use DateTimeImmutable;

defined( 'ABSPATH' ) || exit;

final class Model {
	public const SETTINGS       = 'jab_settings';
	public const PRODUCT_FIELDS = array(
		'displayName',
		'maker',
		'model',
		'asin',
		'jan',
		'rakutenId',
		'yahooId',
		'aliexpressId',
		'keywords',
		'officialUrl',
		'reviewUrl',
		'description',
		'price',
		'priceAt',
		'priceEnd',
		'images',
		'imageUrls',
	);
	public const DESIGN         = array(
		'showImage'       => true,
		'showMaker'       => true,
		'showName'        => true,
		'showPrice'       => true,
		'showPriceAt'     => true,
		'showDescription' => true,
		'showReview'      => true,
		'showCoupon'      => true,
		'showSale'        => true,
		'showPr'          => true,
		'layout'          => 'left',
		'appearance'      => 'standard',
		'displayMode'     => 'fixed',
		'flyerStart'      => '',
		'flyerEnd'        => '',
		'imageSize'       => 168,
		'buttonSize'      => 46,
		'radius'          => 12,
		'gap'             => 16,
		'fontSize'        => 16,
	);
	private const LIMITS        = array(
		'imageSize'  => array( 72, 480 ),
		'buttonSize' => array( 44, 80 ),
		'radius'     => array( 0, 48 ),
		'gap'        => array( 8, 48 ),
		'fontSize'   => array( 12, 28 ),
	);

	public static function labels(): array {
		return array(
			'amazon'   => 'Amazon',
			'rakuten'  => __( '楽天市場', 'jimmy-affiliate-box' ),
			'yahoo'    => __( 'Yahoo!ショッピング', 'jimmy-affiliate-box' ),
			'official' => __( '公式サイト', 'jimmy-affiliate-box' ),
			'aliexpress' => 'AliExpress',
		);
	}

	public static function modes(): array {
		return array(
			'auto'    => __( '広告リンクを自動で設定', 'jimmy-affiliate-box' ),
			'normal'  => __( '報酬なし', 'jimmy-affiliate-box' ),
			'moshimo' => __( 'もしもアフィリエイト', 'jimmy-affiliate-box' ),
			'amazon'  => __( 'Amazonアソシエイト', 'jimmy-affiliate-box' ),
			'rakuten' => __( '楽天アフィリエイト', 'jimmy-affiliate-box' ),
			'vc'      => __( 'バリューコマース', 'jimmy-affiliate-box' ),
			'custom'  => __( '登録済み広告URL', 'jimmy-affiliate-box' ),
			'aliexpress' => __( 'AliExpress アフィリエイト', 'jimmy-affiliate-box' ),
		);
	}

	public static function defaults(): array {
		$buttons = array();
		$colors  = self::brandColors();
		foreach ( self::labels() as $key => $label ) {
			$i               = count( $buttons );
			$buttons[ $key ] = $colors[ $key ] + self::buttonDefault( $key ) + array(
				'label'   => $label,
				'order'   => $i + 1,
				'enabled' => $i < 3,
			);
		}
		return array(
			'buttons'         => $buttons,
			'design'          => self::DESIGN,
			'pr'              => __( '広告・PR', 'jimmy-affiliate-box' ),
			'legacyCoupon'    => false,
			'couponTheme'     => 'navy',
			'couponEnd'       => 'grey',
			'tracking'        => false,
			'followPvConsent' => false,
			'retention'       => 90,
			'delete'          => false,
			'affiliates'      => array(),
			'buttonModeVersion' => 1,
			'buttonPaletteVersion' => 4,
			'storeSales'      => array(),
			'dailyOffers'     => true,
		);
	}

	public static function storeSale( mixed $input ): array|\WP_Error {
		$sale = self::campaign( (array) $input );
		if ( '' === $sale['title'] && '' === $sale['starts'] && '' === $sale['expires'] ) {
			return array();
		}
		$start = self::timestamp( $sale['starts'] );
		$end   = self::timestamp( $sale['expires'], true );
		if ( '' === $sale['title'] || ! $start || ! $end || $end <= $start ) {
			return new \WP_Error( 'jab_sale_period' );
		}
		return array(
			'title'    => $sale['title'],
			'starts'   => $sale['starts'],
			'expires'  => $sale['expires'],
			'discount' => $sale['discount'],
			'end'      => 'hide',
		);
	}

	public static function brandColors(): array {
		return array(
			'amazon'   => array( 'bg' => '#fa5e00', 'fg' => '#ffffff' ),
			'rakuten'  => array( 'bg' => '#bf0000', 'fg' => '#ffffff' ),
			'yahoo'    => array( 'bg' => '#0265f6', 'fg' => '#ffffff' ),
			'official' => array( 'bg' => '#24415e' ),
			'aliexpress' => array( 'bg' => '#c51636' ),
		);
	}

	public static function designLimits(): array {
		return self::LIMITS;
	}

	private static function buttonDefault( string $key ): array {
		return array(
			'mode'         => match ( $key ) {
				'amazon', 'rakuten', 'yahoo' => 'auto',
				'aliexpress' => 'aliexpress',
				default => 'normal',
			},
			'caption'      => match ( $key ) {
				'amazon'  => __( 'プライム対象商品はお急ぎ便も', 'jimmy-affiliate-box' ),
				'rakuten' => __( 'お買い物で楽天ポイントが貯まる', 'jimmy-affiliate-box' ),
				'yahoo'   => __( '条件に応じてPayPayポイント', 'jimmy-affiliate-box' ),
				default   => '',
			},
			'fg'           => '#ffffff',
			'icon'         => false,
			'url'          => '',
			'affiliateUrl' => '',
			'snippet'      => '',
			'permitted'    => false,
		)
			+ ( str_starts_with( $key, 'custom-' ) ? array(
				'label'   => $key,
				'order'   => 90,
				'bg'      => '#24415e',
				'enabled' => true,
			) : array() );
	}

	public static function settings(): array {
		$value             = get_option( self::SETTINGS, array() );
		$defaults          = self::defaults();
		$result            = array_replace( $defaults, is_array( $value ) ? $value : array() );
		if ( empty( $value['buttonModeVersion'] ) ) {
			foreach ( array( 'amazon', 'rakuten', 'yahoo' ) as $store ) {
				if ( 'normal' === ( $result['buttons'][ $store ]['mode'] ?? '' ) ) {
					$result['buttons'][ $store ]['mode'] = 'auto';
				}
			}
		}
		$palette_version = (int) ( $value['buttonPaletteVersion'] ?? 0 );
		if ( $palette_version < 2 ) {
			$old_palette = array(
				'amazon' => array( '#a64b00:#ffffff', '#ff9900:#141414' ),
				'yahoo'  => array( '#c6002b:#ffffff', '#ff0033:#141414' ),
			);
			foreach ( $old_palette as $store => $pairs ) {
				$button = $result['buttons'][ $store ] ?? array();
				$pair   = strtolower( ( $button['bg'] ?? '' ) . ':' . ( $button['fg'] ?? '' ) );
				if ( in_array( $pair, $pairs, true ) ) {
					$result['buttons'][ $store ]['bg'] = $defaults['buttons'][ $store ]['bg'];
					$result['buttons'][ $store ]['fg'] = $defaults['buttons'][ $store ]['fg'];
				}
			}
		}
		if ( $palette_version < 3 ) {
			$amazon = $result['buttons']['amazon'] ?? array();
			if ( '#ff6200' === strtolower( $amazon['bg'] ?? '' ) && '#161d26' === strtolower( $amazon['fg'] ?? '' ) ) {
				$result['buttons']['amazon']['fg'] = $defaults['buttons']['amazon']['fg'];
			}
		}
		if ( $palette_version < 4 ) {
			$amazon = $result['buttons']['amazon'] ?? array();
			if ( '#ff6200' === strtolower( $amazon['bg'] ?? '' ) && '#ffffff' === strtolower( $amazon['fg'] ?? '' ) ) {
				$result['buttons']['amazon']['bg'] = $defaults['buttons']['amazon']['bg'];
			}
		}
		$result['buttonPaletteVersion'] = $defaults['buttonPaletteVersion'];
		$result['buttons'] = self::mergeButtons( $defaults['buttons'], (array) $result['buttons'] );
		$result['design']  = array_replace( self::DESIGN, (array) $result['design'] );
		return $result;
	}

	public static function url( mixed $value ): string {
		if ( ! is_string( $value ) ) {
			return '';
		}
		$value = trim( $value );
		$parts = wp_parse_url( $value );
		if ( strlen( $value ) > 4096 || ! is_array( $parts ) || empty( $parts['host'] ) || isset( $parts['user'], $parts['pass'] )
			|| isset( $parts['user'] ) || ! in_array( strtolower( $parts['scheme'] ?? '' ), array( 'http', 'https' ), true )
			|| preg_match( '/[\x00-\x20\x7f<>\\\\]/', $value ) || esc_url_raw( $value, array( 'http', 'https' ) ) !== $value ) {
			return '';
		}
		return $value;
	}

	public static function text( mixed $value ): string {
		return is_string( $value ) ? wp_html_excerpt( sanitize_text_field( $value ), 500 ) : '';
	}

	public static function bool( mixed $value ): bool {
		return in_array( $value, array( 1, '1', true ), true );
	}

	public static function timestamp( mixed $value, bool $end = false ): ?int {
		if ( ! is_string( $value ) || '' === $value ) {
			return null;
		}
		if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/D', $value ) ) {
			$value .= $end ? 'T23:59:59' : 'T00:00:00';
		} elseif ( preg_match( '/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}$/D', $value ) ) {
			$value .= ':00';
		}
		$value = str_replace( ' ', 'T', $value );
		$date  = DateTimeImmutable::createFromFormat( '!Y-m-d\TH:i:s', $value, wp_timezone() );
		return $date && $date->format( 'Y-m-d\TH:i:s' ) === $value ? $date->getTimestamp() : null;
	}

	public static function dateInput( mixed $value ): string {
		if ( ! is_array( $value ) ) {
			return self::text( $value );
		}
		$date = self::text( $value['date'] ?? '' );
		$time = self::text( $value['time'] ?? '' );
		return $date && $time ? $date . 'T' . $time : $date;
	}

	public static function design( mixed $input ): array {
		$output = array();
		foreach ( array_intersect_key( (array) $input, self::DESIGN ) as $key => $value ) {
			if ( is_bool( self::DESIGN[ $key ] ) ) {
				$output[ $key ] = self::bool( $value );
			} elseif ( 'layout' === $key ) {
				$output[ $key ] = in_array( $value, array( 'left', 'right', 'top' ), true ) ? $value : 'left';
			} elseif ( 'appearance' === $key ) {
				$output[ $key ] = 'flyer' === $value ? 'flyer' : 'standard';
			} elseif ( 'displayMode' === $key ) {
				$output[ $key ] = in_array( $value, array( 'random', 'ab', 'flyer_dates', 'flyer_sale', 'sale_focus' ), true ) ? $value : 'fixed';
			} elseif ( in_array( $key, array( 'flyerStart', 'flyerEnd' ), true ) ) {
				$stamp = self::timestamp( $value );
				$output[ $key ] = null === $stamp ? '' : wp_date( 'Y-m-d\TH:i', $stamp );
			} elseif ( isset( self::LIMITS[ $key ] ) && is_numeric( $value ) ) {
				$output[ $key ] = min( self::LIMITS[ $key ][1], max( self::LIMITS[ $key ][0], (int) $value ) );
			}
		}
		return $output;
	}

	public static function buttons( mixed $input, bool $allowSnippet = false ): array {
		$output = array();
		foreach ( array_slice( (array) $input, 0, 20, true ) as $key => $row ) {
			if ( ! self::supportsButton( $key ) || ! is_array( $row ) ) {
				continue;
			}
			foreach ( $row as $field => $value ) {
				switch ( $field ) {
					case 'enabled':
					case 'icon':
					case 'permitted':
					case 'searchPage':
					case 'normalFallback':
					case 'explicitMode':
						$output[ $key ][ $field ] = self::bool( $value );
						break;
					case 'order':
						$output[ $key ][ $field ] = min( 999, absint( $value ) );
						break;
					case 'label':
						$output[ $key ][ $field ] = self::text( $value );
						break;
					case 'caption':
						$output[ $key ][ $field ] = wp_html_excerpt( self::text( $value ), 40 );
						break;
					case 'origin':
						if ( in_array( $value, array( 'manual', 'search', 'individual', 'chosen', 'match' ), true ) ) {
							$output[ $key ][ $field ] = $value;
						}
						break;
					case 'bg':
					case 'fg':
						if ( is_string( $value ) && sanitize_hex_color( $value ) ) {
							$output[ $key ][ $field ] = $value;
						}
						break;
					case 'mode':
						if ( is_string( $value ) && isset( self::modes()[ $value ] ) ) {
							$output[ $key ][ $field ] = $value;
						}
						break;
					case 'url':
					case 'affiliateUrl':
					case 'nativeUrl':
						$output[ $key ][ $field ] = self::url( $value );
						break;
					case 'snippet':
						if ( $allowSnippet && is_string( $value ) ) {
							$output[ $key ][ $field ] = Affiliate::snippet( $value ) ? $value : '';
						}
						break;
				}
			}
		}
		return $output;
	}

	public static function displayPrice( string $price ): string {
		return preg_replace( '/^[¥￥]?([0-9][0-9,]*)(?:円)?(?=\s*（|$)/u', '¥$1', $price ) ?? $price;
	}

	public static function mergeButtons( array ...$layers ): array {
		$buttons = array();
		foreach ( $layers as $layer ) {
			foreach ( $layer as $key => $row ) {
				if ( ! self::supportsButton( $key ) || ! is_array( $row ) ) {
					continue;
				}
				$buttons[ $key ] = array_replace( $buttons[ $key ] ?? self::buttonDefault( $key ), $row );
			}
		}
		uasort( $buttons, static fn ( array $a, array $b ): int => ( $a['order'] ?? 99 ) <=> ( $b['order'] ?? 99 ) );
		return $buttons;
	}

	private static function supportsButton( mixed $key ): bool {
		return is_string( $key ) && ( isset( self::labels()[ $key ] ) || preg_match( '/^custom-[a-z0-9-]{1,24}$/D', $key ) );
	}

	public static function yenAmount( mixed $value ): int {
		$value = ( is_int( $value ) || is_float( $value ) ) && (float) (int) $value === (float) $value ? (int) $value : $value;
		$value = is_string( $value ) ? trim( $value ) : ( is_int( $value ) ? (string) $value : '' );
		return preg_match( '/^[0-9]{1,9}$/D', $value ) && (int) $value <= 100000000 ? (int) $value : 0;
	}

	public static function discount( int $regular, int $current, string $basis = '' ): array {
		if ( $current <= 0 || $regular <= $current ) {
			return array();
		}
		$difference = $regular - $current;
		$percent    = intdiv( $difference * 100, $regular );
		return array(
			'basis'   => $basis ?: __( 'セール前の価格', 'jimmy-affiliate-box' ),
			'regular' => sprintf( __( '%s円', 'jimmy-affiliate-box' ), number_format_i18n( $regular ) ),
			'current' => sprintf( __( '%s円', 'jimmy-affiliate-box' ), number_format_i18n( $current ) ),
			'percent' => $percent ? sprintf( __( '%d%%OFF', 'jimmy-affiliate-box' ), $percent ) : '',
			'off'     => $percent
				? sprintf( __( '%1$s円引き（%2$d%%OFF）', 'jimmy-affiliate-box' ), number_format_i18n( $difference ), $percent )
				: sprintf( __( '%s円引き', 'jimmy-affiliate-box' ), number_format_i18n( $difference ) ),
		);
	}

	public static function campaign( mixed $input ): array {
		$output = array();
		foreach ( array( 'title', 'code', 'discount', 'button' ) as $key ) {
			$output[ $key ] = self::text( $input[ $key ] ?? '' );
		}
		$output['url'] = self::url( $input['url'] ?? '' );
		foreach ( array( 'regularPrice', 'salePrice' ) as $key ) {
			$amount = self::yenAmount( $input[ $key ] ?? '' );
			if ( $amount ) {
				$output[ $key ] = $amount;
			}
		}
		foreach ( array( 'starts', 'expires' ) as $key ) {
			$value          = self::dateInput( $input[ $key ] ?? '' );
			$output[ $key ] = $value;
		}
		foreach ( array(
			'theme' => array( 'navy', 'black', 'red' ),
			'end'   => array( 'grey', 'hide', 'message' ),
		) as $key => $list ) {
			$value          = $input[ $key ] ?? '';
			$output[ $key ] = in_array( $value, $list, true ) ? $value : '';
		}
		return $output;
	}

	public static function storeSaleVisibility( mixed $input ): array {
		return array_map( array( self::class, 'bool' ), array_intersect_key(
			(array) $input,
			Catalog::FIELDS
		) );
	}

	public static function overrides( mixed $input ): array {
		$input  = (array) $input;
		$output = array(
			'buttons' => self::buttons( $input['buttons'] ?? array() ),
			'design'  => self::design( $input['design'] ?? array() ),
			'storeSaleVisibility' => self::storeSaleVisibility( $input['storeSaleVisibility'] ?? array() ),
		);
		foreach ( array( 'coupon', 'sale' ) as $type ) {
			if ( isset( $input[ $type ] ) && is_array( $input[ $type ] ) ) {
				$output[ $type ] = self::campaign( $input[ $type ] );
			}
		}
		return $output;
	}
}
