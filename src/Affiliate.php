<?php
namespace Jimmy\AffiliateBox;

defined( 'ABSPATH' ) || exit;

final class Affiliate {
	private const RETAILERS = array(
		'amazon' => array( 'www.amazon.co.jp', 'amazon.co.jp' ),
		'rakuten' => array( 'item.rakuten.co.jp', 'search.rakuten.co.jp', 'product.rakuten.co.jp', 'books.rakuten.co.jp' ),
		'yahoo' => array( 'store.shopping.yahoo.co.jp', 'shopping.yahoo.co.jp' ),
	);
	private const TRACKING_ARGS = array(
		'tag', 'linkCode', 'linkId', 'creative', 'creativeASIN', 'ascsubtag', 'camp',
		'a_id', 'p_id', 'pl_id', 'pc_id', 'afid', 'aflid', 'sid', 'pid', 'vc_url', 'sc_e', 'sc_i', 'affiliate', 'affiliate_id',
	);
	// Campaign, program category, and placement published by Moshimo's Easy Link widget.
	private const EASY_LINK = array(
		'amazon'  => array( 'p_id' => 170, 'pc_id' => 185, 'pl_id' => 27060 ),
		'rakuten' => array( 'p_id' => 54, 'pc_id' => 54, 'pl_id' => 27059 ),
		'yahoo'   => array( 'p_id' => 1225, 'pc_id' => 1925, 'pl_id' => 27061 ),
	);

	public static function plainRetailerUrl( string $store, string $url ): bool {
		$parts = wp_parse_url( $url );
		parse_str( $parts['query'] ?? '', $query );
		return 'https' === ( $parts['scheme'] ?? '' ) && 443 === ( $parts['port'] ?? 443 )
			&& in_array( $parts['host'] ?? '', self::RETAILERS[ $store ] ?? array(), true )
			&& ! isset( $parts['user'] ) && ! isset( $parts['pass'] )
			&& ! array_intersect( self::TRACKING_ARGS, array_keys( $query ) );
	}

	public static function previewUrl( array $button, string $merchant, array $link ): string {
		if ( 'aliexpress' === $merchant ) {
			return AliExpress::productUrl( $button['url'] ?? '' );
		}
		$ad = self::clickUrl( ( $link['html'] ?? '' ) ?: ( $link['url'] ?? '' ) );
		$host = wp_parse_url( $ad, PHP_URL_HOST );
		$destination_key = match ( $host ) {
			'af.moshimo.com' => 'url',
			'hb.afl.rakuten.co.jp' => 'pc',
			'ck.jp.ap.valuecommerce.com' => 'vc_url',
			default => '',
		};
		if ( $destination_key ) {
			parse_str( (string) wp_parse_url( $ad, PHP_URL_QUERY ), $params );
			$ad = $params[ $destination_key ] ?? '';
		}
		foreach ( array( $ad, $button['url'] ?? '' ) as $candidate ) {
			$url = Model::url( $candidate );
			if ( ! $url ) {
				continue;
			}
			$domain = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
			if ( isset( self::RETAILERS[ $merchant ] ) && ! in_array( $domain, self::RETAILERS[ $merchant ], true ) ) {
				continue;
			}
			if ( ! isset( self::RETAILERS[ $merchant ] ) && ( $destination_key || ! empty( $link['sponsored'] ) ) && $candidate === $ad ) {
				continue;
			}
			if ( in_array( $domain, array( 'af.moshimo.com', 'hb.afl.rakuten.co.jp', 'ck.jp.ap.valuecommerce.com', 'amzn.to', 'a.r10.to' ), true ) ) {
				continue;
			}
			parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
			$tracking = array_intersect( self::TRACKING_ARGS, array_keys( $query ) );
			return isset( self::RETAILERS[ $merchant ] ) && $tracking ? remove_query_arg( $tracking, $url ) : $url;
		}
		return '';
	}

	public static function easyLinkIds( string $input ): array {
		if ( strlen( $input ) > 32768 || ! preg_match( '~\bmsmaflink\s*\(\s*(\{[^<]*\})\s*\)\s*;?\s*</script\s*>~is', $input, $match ) ) {
			return array();
		}
		$data = json_decode( $match[1], true, 32, JSON_BIGINT_AS_STRING );
		if ( ! is_array( $data['b_l'] ?? null ) ) {
			return array();
		}
		$ids = $conflicts = array();
		foreach ( $data['b_l'] as $button ) {
			$merchant = $button['s_n'] ?? '';
			$aid = $button['a_id'] ?? '';
			if ( ! is_string( $merchant ) || ! isset( self::RETAILERS[ $merchant ] ) || ( ! is_string( $aid ) && ! is_int( $aid ) ) || ! preg_match( '/^[1-9][0-9]{0,19}$/D', (string) $aid ) ) {
				continue;
			}
			if ( isset( $ids[ $merchant ] ) && (string) $aid !== $ids[ $merchant ] ) {
				$conflicts[ $merchant ] = true;
			}
			$ids[ $merchant ] = (string) $aid;
		}
		return array_diff_key( $ids, $conflicts );
	}

	public static function searchPage( array $button, string $merchant, string $url ): bool {
		if ( ! empty( $button['searchPage'] ) ) {
			return true;
		}
		$parts = wp_parse_url( $url );
		$host  = $parts['host'] ?? '';
		$path  = $parts['path'] ?? '';
		return match ( $merchant ) {
			'amazon'  => in_array( $host, array( 'www.amazon.co.jp', 'amazon.co.jp' ), true ) && '/s' === rtrim( $path, '/' ),
			'rakuten' => 'search.rakuten.co.jp' === $host && str_starts_with( $path, '/search/mall/' ),
			'yahoo'   => 'shopping.yahoo.co.jp' === $host && '/search' === rtrim( $path, '/' ),
			default   => false,
		};
	}

	/**
	 * Accept the original HTTPS text/banner ad and its optional tracking image.
	 * Check the grammar before rendering unchanged. Script/widget ads use core Custom HTML.
	 */
	public static function snippet( string $html ): bool {
		if ( strlen( $html ) > 8192 || ! preg_match( '~^\s*<a\s+[^<>]+>(?:[^<>]*|\s*<img\s+[^<>]+>\s*)</a>\s*(?:<img\s+[^<>]+>\s*)?$~Di', $html ) ) {
			return false;
		}
		$processor = new \WP_HTML_Tag_Processor( $html );
		while ( $processor->next_tag() ) {
			$is_link = 'A' === $processor->get_tag();
			$keys    = $is_link ? array( 'href', 'title', 'target', 'rel', 'referrerpolicy' ) : array( 'src', 'alt', 'title', 'width', 'height', 'border', 'loading', 'referrerpolicy' );
			foreach ( $processor->get_attribute_names_with_prefix( '' ) ?? array() as $name ) {
				if ( ! in_array( strtolower( $name ), $keys, true ) ) {
					return false;
				}
			}
			$url  = Model::url( $processor->get_attribute( $is_link ? 'href' : 'src' ) );
			$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
			if ( ! str_starts_with( $url, 'https://' ) || ! in_array( $host, array( 'af.moshimo.com', 'image.moshimo.com', 'i.moshimo.com', 'dn.msmstatic.com' ), true ) ) {
				return false;
			}
		}
		return true;
	}

	public static function notice( array $button, string $key, array $settings ): string {
		if ( empty( $button['enabled'] ) || 'normal' === $button['mode'] ) {
			return '';
		}
		if ( 'aliexpress' === $key ) {
			return self::link( $button, $key, $settings )['url'] ? ''
				: __( '商品ページのURLと発行済みの広告URLを登録してください。', 'jimmy-affiliate-box' );
		}
		if ( 'auto' === $button['mode'] && empty( $settings['affiliates'][ $key ]['aid'] ) ) {
			return '';
		}
		if ( 'custom' !== $button['mode'] && empty( $settings['affiliates'][ $key ]['approved'] ) ) {
			return __( '提携・掲載条件を設定画面で確認してください。', 'jimmy-affiliate-box' );
		}
		$link = self::link( $button, $key, $settings );
		if ( ! $link['html'] && ! $link['sponsored'] ) {
			return __( '掲載可能な発行済みURLまたは公式広告コードを登録してください。', 'jimmy-affiliate-box' );
		}
		if ( 'moshimo' === ( $link['mode'] ?? $button['mode'] ) && ! empty( $settings['affiliates'][ $key ]['aid'] ) ) {
			if ( self::adId( $link['html'] ?: $link['url'] ) !== $settings['affiliates'][ $key ]['aid'] ) {
				return __( '発行済み広告の a_id と設定の控えが一致するか確認してください。', 'jimmy-affiliate-box' );
			}
		}
		return '';
	}

	public static function purchaseCheck( array $link, array $button, string $store, array $settings ): array {
		$url = self::clickUrl( ( $link['html'] ?? '' ) ?: ( $link['url'] ?? '' ) );
		if ( ! $url ) {
			return array( 'state' => $button['enabled'] ? 'missing' : 'hidden' );
		}

		$result = array( 'url' => $url );
		$parts  = wp_parse_url( $url );
		$aid    = $settings['affiliates'][ $store ]['aid'] ?? '';
		if ( 'af.moshimo.com' !== ( $parts['host'] ?? '' ) ) {
			$result['state'] = empty( $link['sponsored'] ) ? 'normal' : 'other';
			if ( in_array( $button['mode'], array( 'auto', 'moshimo' ), true ) ) {
				if ( ! $aid ) {
					$result['hint'] = __( 'このECサイトのもしもIDが未設定です。', 'jimmy-affiliate-box' );
				} elseif ( empty( $settings['affiliates'][ $store ]['approved'] ) ) {
					$result['hint'] = __( 'もしもの提携確認を設定で有効にしてください。', 'jimmy-affiliate-box' );
				} else {
					$result['hint'] = __( 'このリンク先にはもしもの広告リンクが適用されていません。', 'jimmy-affiliate-box' );
				}
			}
			return $result;
		}

		$actual = self::adId( $url );
		$id_parameters = array_filter( explode( '&', $parts['query'] ?? '' ), static function ( string $pair ): bool {
			$key = urldecode( explode( '=', $pair, 2 )[0] );
			return 'a_id' === $key || str_starts_with( $key, 'a_id[' );
		} );
		if ( ! $actual || 1 !== count( $id_parameters ) || '/af/c/click' !== ( $parts['path'] ?? '' )
			|| 443 !== ( $parts['port'] ?? 443 ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return $result + array( 'state' => 'unverified' );
		}
		return $result + array(
			'state' => ! $aid ? 'unregistered' : ( $aid === $actual ? 'matched' : 'mismatch' ),
			'aid'   => $actual,
		);
	}

	public static function clickUrl( string $input ): string {
		$input = trim( $input );
		if ( str_starts_with( $input, '<' ) ) {
			$tags  = new \WP_HTML_Tag_Processor( $input );
			$input = $tags->next_tag( 'A' ) ? (string) $tags->get_attribute( 'href' ) : '';
		}
		return Model::url( $input );
	}

	public static function adId( string $input ): string {
		if ( strlen( $input ) > 8192 ) {
			return '';
		}
		$url = self::clickUrl( $input );
		$parts = wp_parse_url( $url );
		if ( 'https' !== ( $parts['scheme'] ?? '' ) || 'af.moshimo.com' !== ( $parts['host'] ?? '' ) ) {
			return '';
		}
		parse_str( $parts['query'] ?? '', $query );
		$aid = $query['a_id'] ?? '';
		return is_string( $aid ) && preg_match( '/^\d{1,20}$/D', $aid ) ? $aid : '';
	}

	public static function link( array $button, string $key, array $settings ): array {
		if ( 'aliexpress' === $key ) {
			$destination = AliExpress::productUrl( $button['url'] ?? '' );
			$ad = 'aliexpress' === $button['mode'] ? AliExpress::promotionUrl( $button['affiliateUrl'] ?? '' ) : '';
			return array(
				'url' => $destination ? $ad : '',
				'html' => '',
				'sponsored' => true,
				'mode' => 'aliexpress',
				'destination' => $destination,
			);
		}
		$mode = $button['mode'];
		$approved = ! empty( $settings['affiliates'][ $key ]['approved'] );
		if ( 'moshimo' === $mode && $approved && self::snippet( $button['snippet'] ) ) {
			return array(
				'url'       => '',
				'html'      => $button['snippet'],
				'sponsored' => true,
			);
		}
		$permitted = ( 'custom' === $mode || $approved ) && ! empty( $button['permitted'] );
		$url       = Model::url( $button['affiliateUrl'] );
		if ( 'moshimo' === $mode && $permitted && 'af.moshimo.com' === wp_parse_url( $url, PHP_URL_HOST ) ) {
			return array( 'url' => $url, 'html' => '', 'sponsored' => true );
		}
		if ( $approved && in_array( $mode, array( 'auto', 'moshimo' ), true ) ) {
			$generated = self::automaticMoshimo( $button, $key, $settings['affiliates'][ $key ]['aid'] ?? '' );
			if ( $generated ) {
				return $generated;
			}
		}
		$api_url = Model::url( $button['nativeUrl'] ?? '' );
		$native_url = Search::nativeLink( $key, $api_url, $button['url'] ) ? $api_url : ( $permitted ? $url : '' );
		if ( $native_url ) {
			$native_host = strtolower( (string) wp_parse_url( $native_url, PHP_URL_HOST ) );
			$native = match ( $key ) {
				'amazon' => in_array( $native_host, self::RETAILERS['amazon'], true ) ? 'amazon' : '',
				'rakuten' => 'hb.afl.rakuten.co.jp' === $native_host ? 'rakuten' : '',
				'yahoo' => 'ck.jp.ap.valuecommerce.com' === $native_host ? 'vc' : '',
				default => '',
			};
			if ( $native && in_array( $mode, array( 'auto', $native ), true ) ) {
				return array( 'url' => $native_url, 'html' => '', 'sponsored' => true, 'mode' => $native );
			}
		}
		$explicit = 'custom' === $mode && $permitted && $url;
		return array(
			'url'       => $explicit ? $url : ( in_array( $mode, array( 'normal', 'auto' ), true ) || ! empty( $button['normalFallback'] ) || ( ! empty( $button['explicitMode'] ) && in_array( $mode, array( 'moshimo', 'amazon', 'rakuten', 'vc' ), true ) ) ? $button['url'] : '' ),
			'html'      => '',
			'sponsored' => (bool) $explicit,
		);
	}

	/** Move plain imported retail links to the configured Moshimo program. */
	public static function importedButtons( array $buttons, array $settings ): array {
		foreach ( array_keys( self::EASY_LINK ) as $store ) {
			$button = $buttons[ $store ] ?? array();
			if ( 'normal' !== ( $button['mode'] ?? '' ) || empty( $button['enabled'] ) || ! empty( $button['explicitMode'] )
				|| ! empty( $button['affiliateUrl'] ) || ! empty( $button['snippet'] ) || empty( $settings['affiliates'][ $store ]['approved'] ) ) {
				continue;
			}
			if ( self::automaticMoshimo( $button, $store, $settings['affiliates'][ $store ]['aid'] ?? '' ) ) {
				$buttons[ $store ]['mode'] = 'auto';
			}
		}
		return $buttons;
	}

	/** Accept a changed redirect only when its decoded target exactly matches the previous link. */
	public static function retainsDestinations( array $actual, array $expected ): bool {
		if ( count( $actual ) !== count( $expected ) ) {
			return false;
		}
		foreach ( $actual as $index => $url ) {
			$previous = $expected[ $index ];
			if ( $url === $previous ) {
				continue;
			}
			$parts = wp_parse_url( $url );
			if ( ! self::adId( $url ) || '/af/c/click' !== ( $parts['path'] ?? '' ) ) {
				return false;
			}
			parse_str( $parts['query'] ?? '', $query );
			$host = wp_parse_url( $previous, PHP_URL_HOST );
			$plain_retailer = in_array( $host, array_merge( ...array_values( self::RETAILERS ) ), true );
			if ( ! $plain_retailer || $previous !== ( $query['url'] ?? null ) ) {
				return false;
			}
		}
		return true;
	}

	private static function automaticMoshimo( array $button, string $key, mixed $aid ): array {
		if ( ! isset( self::EASY_LINK[ $key ] ) || ! is_string( $aid ) || ! preg_match( '/^[1-9][0-9]{0,19}$/D', $aid ) ) {
			return array();
		}
		$original = Model::url( $button['url'] ?? '' );
		if ( ! self::plainRetailerUrl( $key, $original ) ) {
			return array();
		}
		$url = self::previewUrl( $button, $key, array() );
		$parts = wp_parse_url( $url );
		if ( 'https' !== ( $parts['scheme'] ?? '' ) || 443 !== ( $parts['port'] ?? 443 )
			|| ( 'amazon' === $key && ! Search::amazonStoreUrl( $url ) ) ) {
			return array();
		}
		$ids = array( 'a_id' => $aid ) + self::EASY_LINK[ $key ];
		return array(
			'url'           => 'https://af.moshimo.com/af/c/click?' . http_build_query( $ids + array( 'url' => $url ), '', '&', PHP_QUERY_RFC3986 ),
			'impressionUrl' => 'https://i.moshimo.com/af/i/impression?' . http_build_query( $ids, '', '&', PHP_QUERY_RFC3986 ),
			'destination'   => $url,
			'html'          => '',
			'sponsored'     => true,
			'mode'          => 'moshimo',
		);
	}
}
