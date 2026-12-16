<?php
namespace Jimmy\AffiliateBox;

defined( 'ABSPATH' ) || exit;

final class Search {
	public const OPTION     = 'jab_search_credentials';
	private const ENDPOINTS = array(
		'amazon_auth'    => 'https://api.amazon.co.jp/auth/o2/token',
		'amazon_search'  => 'https://creatorsapi.amazon/catalog/v1/searchItems',
		'amazon_get'     => 'https://creatorsapi.amazon/catalog/v1/getItems',
		'amazon_variations' => 'https://creatorsapi.amazon/catalog/v1/getVariations',
		'rakuten_search' => 'https://openapi.rakuten.co.jp/ichibams/api/IchibaItem/Search/20260701',
		'rakuten_jan'    => 'https://openapi.rakuten.co.jp/ichibaproduct/api/Product/Search/20250801',
		'yahoo_search'   => 'https://shopping.yahooapis.jp/ShoppingWebService/V3/itemSearch',
		'yahoo_lookup'   => 'https://shopping.yahooapis.jp/ShoppingWebService/V1/itemLookup',
	);

	private const REQUIRED = array(
		'amazon'  => array( 'id', 'secret', 'partner' ),
		'rakuten' => array( 'id', 'secret' ),
		'yahoo'   => array( 'id' ),
	);

	public static function available( bool $include_aliexpress = false ): array {
		$result = array();
		foreach ( self::REQUIRED as $provider => $fields ) {
			$credentials = self::credentials( $provider );
			$configured = self::configured( $provider, $credentials );
			$result[ $provider ] = array(
				'label'      => Model::labels()[ $provider ],
				'configured' => $configured,
				'enabled'    => $configured && ! empty( $credentials['enabled'] ),
				'catalog'    => $configured && ! empty( $credentials['enabled'] ) && ! empty( $credentials['catalog'] ),
			);
		}
		if ( $include_aliexpress ) {
			$configured = AliExpress::configured();
			$result['aliexpress'] = array( 'label' => 'AliExpress', 'configured' => $configured, 'enabled' => $configured, 'catalog' => $configured );
		}
		return $result;
	}

	private static function configured( string $provider, array $credentials ): bool {
		foreach ( self::REQUIRED[ $provider ] as $field ) {
			if ( empty( $credentials[ $field ] ) ) {
				return false;
			}
		}
		return true;
	}

	public static function configurationStatus( string $provider ): array {
		$credentials = self::credentials( $provider );
		$status = array( 'enabled' => ! empty( $credentials['enabled'] ), 'catalog' => ! empty( $credentials['catalog'] ) );
		foreach ( self::fields( $provider ) as $field ) {
			$status[ $field ] = array(
				'present' => ! empty( $credentials[ $field ] ),
				'constant' => defined( 'JAB_' . strtoupper( $provider . '_' . $field ) ),
			);
		}
		return $status;
	}

	private static function fields( string $provider ): array {
		return match ( $provider ) {
			'rakuten' => array( 'id', 'secret', 'partner' ),
			'yahoo' => array( 'id', 'partner' ),
			default => self::REQUIRED[ $provider ],
		};
	}

	private static function credentials( string $provider ): array {
		$options = (array) get_option( self::OPTION, array() );
		$prefix  = 'JAB_' . strtoupper( $provider ) . '_';
		$result  = (array) ( $options[ $provider ] ?? array() );
		// Older versions removed the field when an active API's display option was unchecked.
		$result['catalog'] = $result['catalog'] ?? empty( $result['enabled'] );
		foreach ( array( 'id', 'secret', 'partner' ) as $field ) {
			$constant = $prefix . strtoupper( $field );
			if ( defined( $constant ) ) {
				$result[ $field ] = (string) constant( $constant );
			}
		}
		return $result;
	}

	public static function save( string $provider, array $entry ): bool {
		if ( ! isset( self::REQUIRED[ $provider ] ) ) {
			return false;
		}
		$options = (array) get_option( self::OPTION, array() );
		$stored = (array) ( $options[ $provider ] ?? array() );
		if ( Model::bool( $entry['clear'] ?? false ) ) {
			$stored = array();
		} else {
			foreach ( self::fields( $provider ) as $field ) {
				$value = $entry[ $field ] ?? '';
				if ( ! is_string( $value ) ) {
					return false;
				}
				$value = trim( $value );
				if ( '' === $value ) {
					continue;
				}
				if ( ! preg_match( '/^[!-~]{1,512}$/D', $value ) || ( 'yahoo' === $provider && 'partner' === $field && ! Catalog::valueCommercePrefix( $value ) ) ) {
					return false;
				}
				if ( ! defined( 'JAB_' . strtoupper( $provider . '_' . $field ) ) ) {
					$stored[ $field ] = $value;
				}
			}
		}
		$stored['enabled'] = ! Model::bool( $entry['clear'] ?? false ) && Model::bool( $entry['enabled'] ?? false );
		$stored['catalog'] = Model::bool( $entry['catalog'] ?? self::credentials( $provider )['catalog'] );
		$options[ $provider ] = $stored;
		update_option( self::OPTION, $options, false );
		return true;
	}

	public static function catalogKey( string $provider, bool $editor = false ): string {
		if ( 'aliexpress' === $provider ) {
			return AliExpress::catalogKey();
		}
		if ( ! isset( self::REQUIRED[ $provider ] ) ) {
			return '';
		}
		$entry = self::credentials( $provider );
		return ! empty( $entry['enabled'] ) && ( $editor || ! empty( $entry['catalog'] ) ) && self::configured( $provider, $entry ) ? wp_hash( serialize( $entry ) ) : '';
	}

	public static function amazonCatalogUrl( string $asin ): string {
		$partner = self::credentials( 'amazon' )['partner'] ?? '';
		return $partner && preg_match( '/^[A-Z0-9]{10}$/D', $asin )
			? 'https://www.amazon.co.jp/dp/' . $asin . '/ref=nosim?tag=' . rawurlencode( $partner ) : '';
	}

	/** Validate an API-issued store link independently of the Moshimo account settings. */
	public static function nativeLink( string $store, string $url, string $destination ): bool {
		if ( ! $url || ! $destination || ! self::catalogKey( $store, true ) ) {
			return false;
		}
		$path = (string) wp_parse_url( $destination, PHP_URL_PATH );
		$partner = self::credentials( $store )['partner'] ?? '';
		if ( ! $partner ) {
			return false;
		}
		switch ( $store ) {
			case 'amazon':
				return (bool) preg_match( '~/(?:dp|gp/product|gp/aw/d)/([A-Z0-9]{10})(?:/|$)~D', $path, $match )
					&& self::amazonProductLink( $destination, $match[1] ) && self::amazonCatalogLink( $url, $match[1] );
			case 'rakuten':
				if ( 'hb.afl.rakuten.co.jp' !== wp_parse_url( $url, PHP_URL_HOST ) || ! preg_match( '~^/([\w-]+)/([\w-]+)/?$~D', $path, $match ) ) {
					return false;
				}
				$item = $match[1] . ':' . $match[2];
				$target = Catalog::rakutenDestination( $destination, $item );
				return $target && $target === Catalog::rakutenDestination( $url, $item );
			case 'yahoo':
				return (bool) preg_match( '~^/([\w-]+)/([\w-]+)\.html$~D', $path, $match )
					&& (bool) Catalog::yahooAffiliateUrl( $url, $match[1] . '_' . $match[2], $partner )
					&& (bool) Catalog::yahooProductUrl( $destination, $match[1] . '_' . $match[2] );
		}
		return false;
	}

	public static function amazonProductLink( string $url, string $asin ): bool {
		return self::amazonStoreUrl( $url )
			&& (bool) preg_match( '~/(?:dp|gp/product|gp/aw/d)/' . preg_quote( $asin, '~' ) . '(?:/|$)~D', (string) wp_parse_url( $url, PHP_URL_PATH ) );
	}

	public static function amazonCatalogLink( string $url, string $asin ): bool {
		if ( ! self::amazonProductLink( $url, $asin ) ) {
			return false;
		}
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		$partner = self::credentials( 'amazon' )['partner'] ?? '';
		return $partner && $partner === ( $query['tag'] ?? '' );
	}

	public static function amazonStoreUrl( string $url ): bool {
		$parts = wp_parse_url( $url );
		return 'https' === ( $parts['scheme'] ?? '' ) && 443 === ( $parts['port'] ?? 443 )
			&& in_array( strtolower( $parts['host'] ?? '' ), array( 'www.amazon.co.jp', 'amazon.co.jp' ), true )
			&& ! isset( $parts['user'] ) && ! isset( $parts['pass'] )
			&& (bool) preg_match( '~^/(?:(?:(?:[^/]+/)?dp|gp/product|product-reviews|gp/aw/d)/[A-Z0-9]{10}(?:/|$)|s/?$)~iD', $parts['path'] ?? '' );
	}

	public static function isAmazonImageUrl( string $url ): bool {
		$host = strtolower( rtrim( (string) wp_parse_url( $url, PHP_URL_HOST ), '.' ) );
		foreach ( array( 'media-amazon.com', 'images-amazon.com', 'ssl-images-amazon.com', 'amazon-adsystem.com' ) as $domain ) {
			if ( $host === $domain || str_ends_with( $host, '.' . $domain ) ) {
				return true;
			}
		}
		return false;
	}

	public static function query( string $provider, string $query, bool $exact = false, string $jan_hint = '' ): array|\WP_Error {
		if ( ( ! isset( self::REQUIRED[ $provider ] ) && 'aliexpress' !== $provider ) || '' === $query ) {
			return self::fail( __( '商品名や型番を入力してください。', 'jimmy-affiliate-box' ) );
		}
		if ( strlen( $query ) > ( 'rakuten' === $provider ? 128 : 500 ) ) {
			return self::fail( sprintf(
				/* translators: %s: store name. */
				__( '%sで検索するには検索語を短くしてください。商品名や型番だけで検索できます。例「USB-C 充電器 65W」', 'jimmy-affiliate-box' ),
				Model::labels()[ $provider ]
			) );
		}
		$ali = 'aliexpress' === $provider;
		$credentials = $ali ? array( 'enabled' => true ) : self::credentials( $provider );
		if ( $ali ? ! AliExpress::configured() : ! self::configured( $provider, $credentials ) ) {
			return self::fail( __( 'API設定で必要なキーを入力してください。', 'jimmy-affiliate-box' ) );
		}
		if ( empty( $credentials['enabled'] ) ) {
			return self::fail( __( 'API設定でこのストアの商品検索を有効にしてください。', 'jimmy-affiliate-box' ) );
		}
		$lock = DatabaseLock::acquire( 'search-request:' . $provider );
		if ( ! $lock ) {
			return self::fail( __( 'このストアを検索中です。しばらく待ってからお試しください。', 'jimmy-affiliate-box' ), 429 );
		}
		try {
			return self::request( $provider, $query, $credentials, $exact, $jan_hint );
		} finally {
			DatabaseLock::release( $lock );
		}
	}

	private static function request( string $provider, string $query, array $credentials, bool $exact, string $jan_hint ): array|\WP_Error {
		$key = 'aliexpress' === $provider ? 'jab_ali_search_' . md5( AliExpress::catalogKey() . '|' . (int) $exact . '|' . $query ) : '';
		$cached = $key ? get_transient( $key ) : false;
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$cooldown = 'jab_api_pause_' . $provider;
		$now      = microtime( true );
		if ( (float) get_transient( $cooldown ) > $now ) {
			return self::fail( __( '検索間隔を空けて再試行してください。手動登録も利用できます。', 'jimmy-affiliate-box' ), 429 );
		}
		set_transient( $cooldown, (string) ( $now + 2 ), 3 );
		$jan    = preg_match( '/^(?:\d{8}|\d{13})$/D', $query );
		$result = match ( $provider ) {
			'amazon' => self::amazon( $credentials, $query, $exact ),
			'rakuten' => self::rakuten( $credentials, $query, (bool) $jan ),
			'yahoo' => $exact ? self::yahooOffer( $credentials, $query, $jan_hint ) : self::yahoo( $credentials, $query, (bool) $jan ),
			'aliexpress' => AliExpress::products( $query, $exact ),
		};
		if ( is_wp_error( $result ) ) {
			if ( $key && 429 === $result->get_error_data() ) {
				set_transient( $cooldown, (string) ( $now + 60 ), 61 );
			}
			return $result;
		}
		Catalog::remember( $provider, array_filter( $result, static fn ( array $row ): bool => ! empty( $row['normalUrl'] ) ) );
		$result = array( 'items' => array_values( array_filter( $result ) ) );
		if ( $key && ! $exact ) {
			set_transient( $key, $result, 5 * MINUTE_IN_SECONDS );
		}
		return $result;
	}

	/** Refresh up to ten items through the Creators API GetItems operation. */
	public static function amazonItems( array $items ): array|\WP_Error {
		$items = array_values( array_filter( $items, static fn ( $id ): bool => is_string( $id ) && 1 === preg_match( '/^[A-Z0-9]{10}$/D', $id ) ) );
		if ( count( $items ) < 2 ) {
			return self::query( 'amazon', $items[0] ?? '', true );
		}
		$credentials = self::credentials( 'amazon' );
		if ( ! self::configured( 'amazon', $credentials ) || empty( $credentials['enabled'] ) ) {
			return self::fail( __( 'Amazonの商品検索API設定を確認してください。', 'jimmy-affiliate-box' ), 403 );
		}
		$lock = DatabaseLock::acquire( 'search-request:amazon' );
		if ( ! $lock ) {
			return self::fail( __( 'Amazonを検索中です。', 'jimmy-affiliate-box' ), 429 );
		}
		try {
			$now = microtime( true );
			if ( (float) get_transient( 'jab_api_pause_amazon' ) > $now ) {
				return self::fail( __( 'Amazonの検索間隔を空けて再試行します。', 'jimmy-affiliate-box' ), 429 );
			}
			set_transient( 'jab_api_pause_amazon', (string) ( $now + 2 ), 3 );
			$rows = self::amazon( $credentials, array_slice( $items, 0, 10 ) );
			if ( is_wp_error( $rows ) ) {
				return $rows;
			}
			Catalog::remember( 'amazon', $rows );
			return array( 'items' => $rows );
		} finally {
			DatabaseLock::release( $lock );
		}
	}

	public static function variations( string $asin, int $page ): array|\WP_Error {
		if ( ! preg_match( '/^[A-Z0-9]{10}$/D', $asin ) || $page < 1 || $page > 20 ) {
			return self::fail( __( '色・容量を取得する商品のASINを確認してください。', 'jimmy-affiliate-box' ), 400 );
		}
		$account = self::catalogKey( 'amazon', true );
		if ( ! $account ) {
			return self::fail( __( 'Amazonの商品検索API設定を確認してください。', 'jimmy-affiliate-box' ), 403 );
		}
		$key = 'jab_variations_' . md5( $account . '|' . $asin . '|' . $page );
		$cached = get_transient( $key );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$lock = DatabaseLock::acquire( 'search-request:amazon' );
		if ( ! $lock ) {
			return self::fail( __( 'Amazonを検索中です。時間をおいて再試行してください。', 'jimmy-affiliate-box' ), 429 );
		}
		try {
			$now = microtime( true );
			if ( (float) get_transient( 'jab_api_pause_amazon' ) > $now ) {
				return self::fail( __( '少し待ってから色・容量を再取得してください。', 'jimmy-affiliate-box' ), 429 );
			}
			set_transient( 'jab_api_pause_amazon', (string) ( $now + 2 ), 3 );
			$result = self::amazon( self::credentials( 'amazon' ), $asin, true, $page );
			if ( ! is_wp_error( $result ) ) {
				Catalog::remember( 'amazon', $result['items'] );
				set_transient( $key, $result, 5 * MINUTE_IN_SECONDS );
			}
			return $result;
		} finally {
			DatabaseLock::release( $lock );
		}
	}

	private static function amazon( array $credentials, string|array $query, bool $exact = false, int $variation_page = 0 ): array|\WP_Error {
		$token_key = 'jab_token_' . substr( hash( 'sha256', $credentials['id'] . '|' . $credentials['secret'] ), 0, 28 );
		$token     = get_transient( $token_key );
		if ( ! is_string( $token ) ) {
			$auth = self::http(
				'amazon_auth',
				array(),
				array(
					'grant_type'    => 'client_credentials',
					'client_id'     => $credentials['id'],
					'client_secret' => $credentials['secret'],
					'scope'         => 'creatorsapi::default',
				)
			);
			if ( is_wp_error( $auth ) ) {
				return $auth;
			}
			$token = $auth['access_token'] ?? '';
			if ( ! is_string( $token ) || ! preg_match( '/^[!-~]{20,4096}$/D', $token ) ) {
				return self::fail( __( 'Creators APIの認証に失敗しました。手動登録も利用できます。', 'jimmy-affiliate-box' ) );
			}
			set_transient( $token_key, $token, min( 3300, max( 1, (int) ( $auth['expires_in'] ?? 0 ) - 60 ) ) );
		}
		$is_asin  = is_array( $query ) || ( $exact && preg_match( '/^[A-Z0-9]{10}$/D', strtoupper( $query ) ) )
			|| preg_match( '/^(?:B0[A-Z0-9]{8}|[0-9]{9}[0-9X])$/iD', $query );
		$payload  = array(
			'marketplace' => 'www.amazon.co.jp',
			'partnerTag'  => $credentials['partner'],
			'resources'   => array( 'itemInfo.title', 'itemInfo.byLineInfo', 'itemInfo.externalIds', 'itemInfo.manufactureInfo', 'images.primary.large', 'images.primary.medium', 'offersV2.listings.price', 'offersV2.listings.availability', 'offersV2.listings.condition', 'offersV2.listings.isBuyBoxWinner', 'offersV2.listings.dealDetails', 'offersV2.listings.type' ),
		);
		if ( $variation_page ) {
			$payload += array( 'asin' => $query, 'variationPage' => $variation_page );
			$payload['resources'][] = 'variationSummary.variationDimension';
		} else {
			$payload += $is_asin ? array(
			'itemIds'    => is_array( $query ) ? $query : array( strtoupper( $query ) ),
			'itemIdType' => 'ASIN',
		) : array(
			'keywords'  => $query,
			'itemCount' => 8,
		);
		}
		$api      = self::http(
			$variation_page ? 'amazon_variations' : ( $is_asin ? 'amazon_get' : 'amazon_search' ),
			array(),
			$payload,
			array(
				'Authorization' => 'Bearer ' . $token,
				'x-marketplace' => 'www.amazon.co.jp',
			)
		);
		if ( is_wp_error( $api ) ) {
			if ( 401 === $api->get_error_data() ) {
				delete_transient( $token_key );
			}
			return $api;
		}
		$items = $variation_page ? ( $api['variationsResult']['items'] ?? array() ) : ( $is_asin ? $api['itemsResult']['items'] ?? array() : $api['searchResult']['items'] ?? array() );
		$rows = self::rows( $items, 'asin', 'asin', 'detailPageURL', static fn ( array $row ): mixed => $row['itemInfo']['title']['displayValue'] ?? '',
			static fn ( array $row ): array => array( $row['images']['primary']['large']['url'] ?? '', $row['images']['primary']['medium']['url'] ?? '' ), 'media-amazon.com' );
		if ( $variation_page ) {
			return array( 'items' => $rows, 'pages' => min( 20, max( 1, absint( $api['variationsResult']['variationSummary']['pageCount'] ?? 1 ) ) ) );
		}
		return $rows;
	}

	private static function rakuten( array $credentials, string $query, bool $jan ): array|\WP_Error {
		$args = array(
			'applicationId' => $credentials['id'],
			'format'        => 'json',
			'formatVersion' => 2,
			'hits'          => 8,
			$jan ? 'productCode' : ( preg_match( '/^[\w-]+:[\w-]+$/D', $query ) ? 'itemCode' : 'keyword' ) => $query,
		);
		if ( ! $jan && ! empty( $credentials['partner'] ) ) {
			$args['affiliateId'] = $credentials['partner'];
		}
		$home = wp_parse_url( home_url() );
		$api  = self::http(
			$jan ? 'rakuten_jan' : 'rakuten_search',
			$args,
			null,
			array(
				'accessKey' => $credentials['secret'],
				'Origin'    => $home['scheme'] . '://' . $home['host'],
				'Referer'   => home_url( '/' ),
			)
		);
		if ( is_wp_error( $api ) ) {
			return $api;
		}
		if ( $jan ) {
			return self::rows( $api['Products'] ?? $api['products'] ?? array(), 'jan', 'productCode', 'productUrl',
				static fn ( array $row ): mixed => $row['productName'] ?? '',
				static fn ( array $row ): mixed => $row['mediumImageUrl'] ?? '', 'rakuten.co.jp', $query );
		}
		return self::rows( $api['Items'] ?? $api['items'] ?? array(), 'rakutenId', 'itemCode', 'itemUrl',
			static fn ( array $row ): mixed => $row['itemName'] ?? '',
			static function ( array $row ): array {
				$images = array_merge( (array) ( $row['mediumImageUrls'] ?? array() ), (array) ( $row['smallImageUrls'] ?? array() ) );
				return array_map( static fn ( $image ) => is_array( $image ) ? ( $image['imageUrl'] ?? '' ) : $image, $images );
			}, 'rakuten.co.jp' );
	}

	private static function yahoo( array $credentials, string $query, bool $jan ): array|\WP_Error {
		$args = array( 'appid' => $credentials['id'], $jan ? 'jan_code' : 'query' => $query, 'results' => 8, 'image_size' => 300 );
		$prefix = Catalog::valueCommercePrefix( $credentials['partner'] ?? '' );
		if ( $prefix ) {
			$args['affiliate_type'] = 'vc';
			$args['affiliate_id']   = $prefix;
		}
		$api = self::http( 'yahoo_search', $args );
		return is_wp_error( $api ) ? $api : self::rows( $api['hits'] ?? array(), 'yahooId', 'code', 'url', static fn ( array $row ): mixed => $row['name'] ?? '',
			static fn ( array $row ): array => array( $row['exImage']['url'] ?? '', $row['image']['medium'] ?? '', $row['image']['small'] ?? '' ), 'yimg.jp' );
	}

	private static function yahooOffer( array $credentials, string $query, string $jan_hint ): array|\WP_Error {
		if ( ! preg_match( '/^[\w-]+_[\w-]+$/D', $query ) ) {
			return array();
		}
		if ( self::validGtin( $jan_hint ) ) {
			$matches = self::yahoo( $credentials, $jan_hint, true );
			if ( is_wp_error( $matches ) && 429 === $matches->get_error_data() ) {
				return $matches;
			}
			foreach ( is_array( $matches ) ? $matches : array() as $row ) {
				if ( $query === $row['id'] && $row['normalUrl'] ) {
					return array( $row );
				}
			}
		}

		$api = self::http( 'yahoo_lookup', array( 'appid' => $credentials['id'], 'itemcode' => $query, 'responsegroup' => 'large', 'image_size' => 300 ) );
		if ( is_wp_error( $api ) || ! $api ) {
			return $api;
		}
		if ( $query !== $api['id'] ) {
			return array();
		}
		return array( $api );
	}

	private static function yahooXml( string $body ): ?array {
		if ( ! function_exists( 'simplexml_load_string' ) || str_contains( $body, '<!DOCTYPE' ) || str_contains( $body, '<!ENTITY' ) ) {
			return null;
		}
		$document = simplexml_load_string( $body, \SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING );
		if ( false === $document || 'ResultSet' !== $document->getName() ) {
			return null;
		}
		$hit = $document->Result->Hit;
		$id = (string) $document->Result->ItemCode->Codes->Code;
		if ( ! $id || ! isset( $hit ) ) {
			return array();
		}
		$label = $hit->PriceLabel;
		$tax = (string) $label['taxIncluded'];
		$time = static function ( string $value ): int {
			if ( preg_match( '/^[0-9]{10}$/D', $value ) ) {
				return (int) $value;
			}
			$zone = new \DateTimeZone( 'Asia/Tokyo' );
			foreach ( array( 'Y-m-d H:i:s', 'Y-m-d\TH:i:sP', 'Y-m-d' ) as $format ) {
				$date = \DateTimeImmutable::createFromFormat( '!' . $format, $value, $zone );
				if ( $date && $date->format( $format ) === $value ) {
					return $date->getTimestamp();
				}
			}
			return 0;
		};
		$offer = Catalog::offer( 'yahooId', array(
			'inStock' => 'outofstock' !== strtolower( (string) $hit->Availability ),
			'price' => 'JPY' === (string) $hit->Price['currency'] ? (string) $hit->Price : '',
			'priceLabel' => array(
				'taxable' => in_array( $tax, array( 'true', 'false' ), true ) ? 'true' === $tax : null,
				'defaultPrice' => (int) $label->DefaultPrice, 'discountedPrice' => (int) $label->SalePrice,
				'periodStart' => $time( (string) $label->PeriodStart ), 'periodEnd' => $time( (string) $label->PeriodEnd ),
			),
		) );
		return array(
			'key'       => 'yahooId',
			'id'        => $id,
			'name'      => Model::text( (string) $hit->Name ),
			'image'     => self::thumbnail( array( (string) $hit->ExImage->Url, (string) $hit->Image->Medium, (string) $hit->Image->Small ), 'yimg.jp' ),
			'normalUrl' => Catalog::yahooProductUrl( (string) $hit->Url, $id ),
		) + $offer;
	}

	private static function rows( mixed $items, string $key, string $id_key, string $url_key, callable $title, callable $image, string $image_host, string $fallback = '' ): array {
		$rows = array();
		foreach ( array_slice( (array) $items, 0, 10 ) as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$row = $row['Item'] ?? $row['item'] ?? $row['Product'] ?? $row['product'] ?? $row;
			if ( ! is_array( $row ) ) {
				continue;
			}
			$name   = Model::text( $title( $row ) );
			$raw_id = $row[ $id_key ] ?? $fallback;
			$id     = Model::text( is_int( $raw_id ) ? (string) $raw_id : $raw_id );
			if ( $name && $id ) {
				$url    = Model::url( $row[ $url_key ] ?? '' );
				$normal = self::ordinaryProductUrl( $key, $id, $url );
				if ( 'yahooId' === $key && $normal ) {
					$path = (string) wp_parse_url( $normal, PHP_URL_PATH );
					$id = str_replace( '/', '_', trim( substr( $path, 0, -5 ), '/' ) );
				}
				$identity = self::identity( $key, $row, $id );
				$affiliate = '';
				if ( 'asin' === $key && self::amazonCatalogLink( $url, $id ) ) {
					$affiliate = $url;
				} elseif ( 'rakutenId' === $key && 'hb.afl.rakuten.co.jp' === wp_parse_url( Model::url( $row['affiliateUrl'] ?? '' ), PHP_URL_HOST ) && '' !== Catalog::rakutenDestination( Model::url( $row['affiliateUrl'] ?? '' ), $id ) ) {
					$affiliate = Model::url( $row['affiliateUrl'] );
				}
				if ( 'yahooId' === $key ) {
					$affiliate = Catalog::yahooAffiliateUrl( $url, $id, self::credentials( 'yahoo' )['partner'] ?? '' );
				}
				$rows[] = array(
					'key'       => $key,
					'id'        => $id,
					'name'      => $name,
					'url'       => $url,
					'image'     => self::thumbnail( $image( $row ), $image_host ),
					'normalUrl' => $normal,
					'affiliateUrl' => $affiliate,
				) + $identity + Catalog::offer( $key, $row );
			}
		}
		return $rows;
	}

	private static function identity( string $key, array $row, string $id ): array {
		$codes = match ( $key ) {
			'asin' => (array) ( $row['itemInfo']['externalIds']['eans']['displayValues'] ?? array() ),
			'jan' => array( $id ),
			'yahooId' => array( $row['janCode'] ?? '' ),
			default => array(),
		};
		$codes = array_values( array_unique( array_filter( $codes, static fn ( $code ): bool => is_string( $code ) && self::validGtin( $code ) ) ) );
		$maker = Model::text( match ( $key ) {
			'asin' => $row['itemInfo']['byLineInfo']['brand']['displayValue'] ?? $row['itemInfo']['byLineInfo']['manufacturer']['displayValue'] ?? '',
			'jan' => $row['brandName'] ?? '',
			'yahooId' => $row['brand']['name'] ?? '',
			default => '',
		} );
		$model = 'asin' === $key ? Model::text( $row['itemInfo']['manufactureInfo']['model']['displayValue'] ?? '' ) : '';
		$attributes = array();
		if ( 'asin' === $key ) {
			foreach ( (array) ( $row['variationAttributes'] ?? array() ) as $attribute ) {
				$name = sanitize_key( is_array( $attribute ) ? ( $attribute['name'] ?? '' ) : '' );
				$value = Model::text( $attribute['value'] ?? '' );
				if ( $name && '' !== $value ) {
					$attributes[ $name ] = $value;
				}
			}
		}
		return array( 'maker' => $maker, 'model' => $model, 'codes' => $codes, 'attributes' => Variants::attributes( $attributes ) );
	}

	public static function validGtin( string $code ): bool {
		if ( ! preg_match( '/^(?:\d{8}|\d{12,14})$/D', $code ) || 0 === (int) $code ) {
			return false;
		}
		$sum = 0;
		foreach ( str_split( strrev( $code ) ) as $offset => $digit ) {
			$sum += (int) $digit * ( $offset % 2 ? 3 : 1 );
		}
		return 0 === $sum % 10;
	}

	private static function ordinaryProductUrl( string $key, string $id, string $url ): string {
		if ( 'asin' === $key && preg_match( '/^[A-Z0-9]{10}$/D', $id ) ) {
			return 'https://www.amazon.co.jp/dp/' . $id;
		}
		// Rakuten ItemCode uses an internal item identifier independent of the shop URL slug.
		if ( 'rakutenId' === $key ) {
			return Catalog::rakutenDestination( $url, $id );
		}
		if ( 'jan' === $key && preg_match( '~^https://product\.rakuten\.co\.jp/product/-/[\w-]+/?$~D', $url ) ) {
			return $url;
		}
		if ( 'yahooId' === $key ) {
			return Catalog::yahooProductUrl( $url, $id, false );
		}
		return '';
	}

	public static function thumbnail( mixed $candidates, string $domain ): string {
		foreach ( (array) $candidates as $candidate ) {
			$url  = Model::url( $candidate );
			$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
			if ( str_starts_with( $url, 'https://' ) && ( $host === $domain || str_ends_with( $host, '.' . $domain ) ) ) {
				return $url;
			}
		}
		return '';
	}

	private static function http( string $route, array $query = array(), ?array $body = null, array $headers = array() ): array|\WP_Error {
		$url = self::ENDPOINTS[ $route ];
		if ( $query ) {
			$url .= '?' . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 );
		}
		$args = array(
			'timeout'             => 5,
			'redirection'         => 0,
			'limit_response_size' => in_array( $route, array( 'amazon_get', 'amazon_variations' ), true ) ? 512000 : ( str_starts_with( $route, 'amazon_' ) ? 40000 : 512000 ),
			'headers'             => $headers,
		);
		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $body );
			$args['method']                  = 'POST';
		}
		$response = wp_safe_remote_request( $url, $args );
		$status   = (int) wp_remote_retrieve_response_code( $response );
		if ( 429 === $status ) {
			set_transient( 'jab_api_pause_' . strtok( $route, '_' ), (string) ( microtime( true ) + 60 ), 61 );
		}
		$body = wp_remote_retrieve_body( $response );
		$parsed = 200 === $status && 'yahoo_lookup' === $route ? self::yahooXml( $body ) : json_decode( $body, true );
		if ( 200 !== $status || ! is_array( $parsed ) || ( ! empty( $parsed['errors'] ) && ! isset( $parsed['itemsResult'] ) && ! isset( $parsed['searchResult'] ) && ! isset( $parsed['variationsResult'] ) ) || ! empty( $parsed['error'] ) ) {
			$message = match ( $status ) {
				401 => __( '認証に失敗しました。キーが正しいか、発行元で有効かを確認してください。', 'jimmy-affiliate-box' ),
				403 => __( 'アクセスが拒否されました。APIの利用資格と登録したサイト・アプリの設定を確認してください。', 'jimmy-affiliate-box' ),
				429 => __( 'ストアの利用制限に達しました。しばらく待ってから再検索してください。', 'jimmy-affiliate-box' ),
				default => __( 'ストアから検索結果を取得できませんでした。時間をおいて再度お試しください。', 'jimmy-affiliate-box' ),
			};
			return self::fail( $message, $status );
		}
		return $parsed;
	}

	private static function fail( string $message, int $status = 0 ): \WP_Error {
		return new \WP_Error( 'jab_search', $message, $status );
	}
}
