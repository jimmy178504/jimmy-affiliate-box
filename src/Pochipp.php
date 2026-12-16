<?php
namespace Jimmy\AffiliateBox;

defined( 'ABSPATH' ) || exit;

/** Reads the verified Pochipp Free format and compares its rendered sales links. */
final class Pochipp {
	public const VERSION = '1.20.3';
	public const BLOCK   = 'pochipp/linkbox';
	public const TAG     = 'pochipp';
	public const TYPE    = 'pochipps';
	public const SOURCE  = '_jab_pochipp_source';
	private const STORES = array(
		'amazon'   => 'amazon',
		'rakuten'  => 'rakuten',
		'yahoo'    => 'yahoo',
		'custom'   => 'custom-1',
		'custom_2' => 'custom-2',
	);

	public static function available(): bool {
		return defined( 'POCHIPP_PATH' ) && function_exists( '\POCHIPP\cb_pochipp_block' )
			&& self::VERSION === ( get_file_data( POCHIPP_PATH . 'pochipp.php', array( 'version' => 'Version' ) )['version'] ?? '' );
	}

	public static function candidates( int $cursor, int $limit ): array {
		global $wpdb;
		return array_map(
			'intval',
			$wpdb->get_col(
				$wpdb->prepare(
					"SELECT ID FROM $wpdb->posts WHERE post_type=%s AND post_status NOT IN ('trash','auto-draft','inherit') AND ID>%d ORDER BY ID LIMIT %d",
					self::TYPE,
					$cursor,
					$limit
				)
			)
		);
	}

	public static function shortcodeAttributes( array $attrs ): ?array {
		if ( empty( $attrs['id'] ) || array_diff( array_keys( $attrs ), array( 'id', 'title', 'info' ) ) ) {
			return null;
		}
		$attrs['pid'] = absint( $attrs['id'] );
		unset( $attrs['id'] );
		return $attrs;
	}

	public static function card( array $attrs ): array|\WP_Error {
		$pid    = absint( $attrs['pid'] ?? 0 );
		$source = $pid ? get_post( $pid ) : null;
		if ( $pid && ( ! $source || self::TYPE !== $source->post_type || 'publish' !== $source->post_status || $source->post_password || ! current_user_can( 'read_post', $pid ) ) ) {
			return new \WP_Error( 'jab_pochipp_record', __( 'ポチップの参照商品を公開済みの状態で確認できません。', 'jimmy-affiliate-box' ) );
		}
		$active = array_filter( $attrs );
		unset( $active['pid'] );
		$metadata  = $pid ? get_post_meta( $pid, 'pochipp_data', true ) : '';
		$meta      = is_string( $metadata ) ? json_decode( $metadata, true ) : null;
		$effective = array_replace( is_array( $meta ) ? $meta : array(), $active );
		$title     = Model::text( $attrs['title'] ?? '' ) ?: ( $source ? get_the_title( $source ) : '' );
		if ( ! $title ) {
			return new \WP_Error( 'jab_pochipp_name', __( 'ポチップの商品名を確認できません。', 'jimmy-affiliate-box' ) );
		}
		ksort( $active );
		$key  = $pid && ! $active ? 'p:' . $pid : 'i:' . hash( 'sha256', (string) wp_json_encode( array( $pid, $active ) ) );
		$html = \POCHIPP\cb_pochipp_block( $attrs, '' );
		list( $buttons, $urls, $blocked, $review, $review_url ) = self::buttons( $html, $effective );
		$data                   = array(
			'name'        => $title,
			'description' => empty( $effective['hideInfo'] ) ? ( $effective['info'] ?? '' ) : '',
			'keywords'    => $effective['keywords'] ?? '',
			'asin'        => $effective['asin'] ?? '',
			'rakutenId'   => $effective['itemcode'] ?? '',
			'yahooId'     => $effective['yahoo_itemcode'] ?? '',
			'reviewUrl'   => $review_url,
			'design'      => array(
				'showImage' => true,
				'showPrice' => empty( $effective['hidePrice'] ),
			),
			'buttons'     => $buttons,
		);
		$source_keys            = array(
			'amazon'  => 'asin',
			'rakuten' => 'rakutenId',
		);
		$data['catalogSources'] = array_values( array_filter( array_keys( $source_keys ), static fn ( string $store ): bool => ! empty( $data[ $source_keys[ $store ] ] ) && ! empty( $buttons[ $store ]['permitted'] ) ) );
		$attachment             = absint( $effective['image_id'] ?? 0 );
		if ( ! $attachment && ! empty( $effective['image_url'] ) ) {
			$attachment = attachment_url_to_postid( Model::url( $effective['image_url'] ) );
		}
		if ( $attachment && wp_attachment_is_image( $attachment ) ) {
			$data['images'] = array( $attachment );
		} elseif ( ! empty( $effective['image_url'] ) ) {
			$review['image'] = __( '外部画像の掲載条件を確認し、公式画像の再取得または画像の設定を行ってください。', 'jimmy-affiliate-box' );
		}
		if ( ! empty( $effective['isCount'] ) && ! empty( $effective['cvKey'] ) ) {
			$blocked            = true;
			$review['tracking'] = __( '元カードに個別の計測設定があるため、差し替えは保留します。', 'jimmy-affiliate-box' );
		}
		if ( $blocked ) {
			$review['links'] = __( '広告の計測タグやリンクの掲載方法を確認してください。該当する元カードは差し替えを保留します。', 'jimmy-affiliate-box' );
		}
		foreach ( self::STORES as $store => $button ) {
			$suffix = 'custom_2' === $store ? '_2' : '';
			$prefix = str_starts_with( $store, 'custom' ) ? 'custom_btn' : $store;
			$text   = $effective[ $prefix . '_sale_text' . $suffix ] ?? '';
			if ( isset( $buttons[ $button ] ) && $text ) {
				$data['buttonSales'][ $button ] = array(
					'title'   => $text,
					'starts'  => self::date( $effective[ $prefix . '_sale_start' . $suffix ] ?? '' ),
					'expires' => self::date( $effective[ $prefix . '_sale_end' . $suffix ] ?? '', true ),
					'end'     => 'hide',
				);
				if ( ! Model::timestamp( $data['buttonSales'][ $button ]['starts'] ) || ! Model::timestamp( $data['buttonSales'][ $button ]['expires'] ) ) {
					unset( $data['buttonSales'][ $button ] );
					$review['sale'] = __( '移行元のセール期間を確認してください。', 'jimmy-affiliate-box' );
				}
			}
		}
		return array(
			'key'     => $key,
			'data'    => $data,
			'urls'    => $urls,
			'blocked' => $blocked,
			'review'  => $review,
		);
	}

	private static function date( mixed $value, bool $end = false ): string {
		$value = preg_replace( '/\D/', '', Model::text( $value ) );
		$zone  = new \DateTimeZone( 'Asia/Tokyo' );
		$date  = \DateTimeImmutable::createFromFormat( '!YmdHi', $value, $zone );
		return $date && $date->format( 'YmdHi' ) === $value
			? wp_date( 'Y-m-d\TH:i:s', $date->getTimestamp() + ( $end ? 60 : 0 ) ) : '';
	}

	private static function buttons( string $html, array $effective ): array {
		$buttons = array_fill_keys( array_unique( array_merge( array_keys( Model::settings()['buttons'] ), array_values( self::STORES ) ) ), array( 'enabled' => false ) );
		$urls    = $review = array();
		$blocked = false;
		$button  = $context = $review_url = '';
		$tags    = new \WP_HTML_Tag_Processor( $html );
		while ( $tags->next_tag( array( 'tag_closers' => 'visit' ) ) ) {
			$tag = $tags->get_tag();
			if ( 'DIV' === $tag && $tags->has_class( 'pochipp-box__btnwrap' ) ) {
				$context = '';
				foreach ( self::STORES as $store => $key ) {
					if ( $tags->has_class( '-' . $store ) ) {
						$context = $store;
						break;
					}
				}
			}
			if ( 'DIV' === $tag && $tags->has_class( 'pochipp-box__review' ) ) {
				$context = 'review';
			}
			if ( 'A' === $tag && $tags->is_tag_closer() ) {
				$button = '';
			} elseif ( 'A' === $tag && 'review' === $context ) {
				$review_url = Model::url( $tags->get_attribute( 'href' ) );
				$context    = '';
			} elseif ( 'A' === $tag && $tags->has_class( 'pochipp-box__btn' ) ) {
				$href   = $tags->get_attribute( 'href' );
				$url    = Model::url( $href );
				$button = self::STORES[ $context ] ?? '';
				if ( ! $button || ! $url || $href !== $url || ! empty( $buttons[ $button ]['enabled'] ) ) {
					$blocked = true;
					continue;
				}
				$host   = wp_parse_url( $url, PHP_URL_HOST );
				$paid   = $tags->get_attribute( 'data-affiliate' ) || preg_match( '/[?&](?:tag|a_id|sid|pid|afid|aflid)=|(?:af\.moshimo\.com|\.valuecommerce\.com|hb\.afl\.rakuten\.co\.jp|amzn\.to)\//i', $url );
				$search = ! empty( $effective['is_all_search_result'] ) || match ( $context ) {
					'amazon'  => empty( $effective['asin'] ),
					'rakuten' => empty( $effective['rakuten_detail_url'] ),
					'yahoo'   => empty( $effective['yahoo_detail_url'] ),
					default   => false,
				};
				$label              = Model::labels()[ $button ] ?? ( $effective[ 'custom-1' === $button ? 'custom_btn_text' : 'custom_btn_text_2' ] ?? $button );
				$buttons[ $button ] = array(
					'enabled'      => true,
					'label'        => $label,
					'order'        => count( $urls ) + 1,
					'icon'         => false,
					'mode'         => $paid ? 'custom' : 'normal',
					'url'          => $paid ? '' : $url,
					'affiliateUrl' => $paid ? $url : '',
					'permitted'    => (bool) $paid,
					'searchPage'   => $search,
				);
				$urls[]             = $url;
				if ( 'af.moshimo.com' === $host || ( 'yahoo' === $context && ! $paid && \POCHIPP::get_setting( 'yahoo_linkswitch' ) ) ) {
					$buttons[ $button ]['enabled'] = false;
					$blocked                       = true;
				}
			} elseif ( $button && 'IMG' === $tag ) {
				$buttons[ $button ]['enabled'] = false;
				$blocked                       = true;
			}
		}
		if ( 'af.moshimo.com' === wp_parse_url( $review_url, PHP_URL_HOST ) ) {
			$review_url = '';
			$blocked    = true;
		}
		return array( $buttons, $urls, $blocked, $review, $review_url );
	}

	public static function find( string $key ): int {
		$ids = get_posts(
			array(
				'post_type'      => Products::TYPE,
				'post_status'    => array( 'publish', 'draft', 'private', 'trash' ),
				'meta_key'       => self::SOURCE,
				'meta_value'     => $key,
				'fields'         => 'ids',
				'posts_per_page' => 2,
			)
		);
		return count( $ids ) > 1 ? -1 : (int) ( $ids[0] ?? 0 );
	}

	public static function verify( array $record ): int {
		$id = self::find( $record['key'] );
		if ( $record['blocked'] || $id < 1 || ! Products::get( $id ) || ! Affiliate::retainsDestinations( StoreLab::buttonUrls( Renderer::render( $id, array(), 0 ), true ), $record['urls'] ) ) {
			return 0;
		}
		return $id;
	}
}
