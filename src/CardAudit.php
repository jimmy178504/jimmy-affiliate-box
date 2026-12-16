<?php
namespace Jimmy\AffiliateBox;

defined( 'ABSPATH' ) || exit;

/** Inspect saved content without rendering dynamic blocks or fetching product data. */
final class CardAudit {
	private static function inspect( string $content, array &$ids, array &$seen, int $depth = 0 ): void {
		if ( $depth > 12 || count( $seen ) > 50 ) {
			$ids[0] = true;
			return;
		}
		$blocks = parse_blocks( $content );
		while ( $blocks ) {
			$block = array_pop( $blocks );
			$name = $block['blockName'];
			if ( Collection::BLOCK === $name ) {
				$ids[0] = true;
				foreach ( Collection::manualIds( $block['attrs'] ?? array() ) as $product_id ) {
					$ids[ $product_id ] = true;
				}
			} elseif ( Renderer::BLOCK === $name ) {
				$ids[ absint( $block['attrs']['productId'] ?? 0 ) ] = true;
			} elseif ( 'core/block' === $name ) {
				$ref = absint( $block['attrs']['ref'] ?? 0 );
				if ( ! isset( $seen[ $ref ] ) ) {
					$seen[ $ref ] = true;
					$post = $ref ? get_post( $ref ) : null;
					if ( $post && 'wp_block' === $post->post_type && 'publish' === $post->post_status ) {
						self::inspect( $post->post_content, $ids, $seen, $depth + 1 );
					} else {
						$ids[0] = true;
					}
				}
			}
			foreach ( $block['innerBlocks'] ?? array() as $child ) {
				$blocks[] = $child;
			}
		}
		if ( str_contains( $content, '[jimmy_affiliate_box' ) ) {
			preg_match_all( '/' . get_shortcode_regex( array( 'jimmy_affiliate_box' ) ) . '/s', $content, $matches, PREG_SET_ORDER );
			foreach ( $matches as $match ) {
				if ( '[' !== $match[1] || ']' !== $match[6] ) {
					$ids[ absint( shortcode_parse_atts( $match[3] )['id'] ?? 0 ) ] = true;
				}
			}
		}
	}

	public static function find( string $content ): array {
		$ids = $seen = array();
		self::inspect( $content, $ids, $seen );
		return array_keys( $ids );
	}

	private static function destinations( array $keys, int $focus ): array {
		if ( ! $keys ) {
			return array();
		}
		$posts = get_posts( array(
			'post_type' => Products::TYPE, 'post_status' => 'publish', 'has_password' => false,
			'numberposts' => 500, 'orderby' => 'modified', 'post__in' => $focus ? array( $focus ) : array(),
			'update_post_term_cache' => false,
		) );
		$index = array();
		foreach ( $posts as $post ) {
			$data = (array) get_post_meta( $post->ID, Products::META, true );
			$targets = array( 'asin:' . ( $data['asin'] ?? '' ) );
			foreach ( $data['buttons'] ?? array() as $button ) {
				$targets[] = PvBridge::shop( $button['url'] ?? '' );
			}
			foreach ( $targets as $key ) {
				if ( isset( $keys[ $key ] ) && ( str_starts_with( $key, 'asin:' ) || str_contains( $key, '/' ) ) ) {
					$index[ $key ][ $post->ID ] = true;
				}
			}
		}
		return $index;
	}

	private static function checks( int $id ): array {
		$data = Products::get( $id );
		if ( ! $data ) {
			return array( '商品の公開状態を確認' );
		}
		$settings = Model::settings();
		$design = array_replace( $settings['design'], $data['design'] ?? array() );
		$issues = array();
		$photo = ! empty( $data['images'] ) || ! empty( $data['imageUrls'] ) || ! empty( $data['libraryPhotoSource'] );
		$buttons = $data['buttons'] ?? array();
		if ( $data['storeLabImported'] ) {
			$buttons = Affiliate::importedButtons( $buttons, $settings );
		}
		foreach ( Model::mergeButtons( $settings['buttons'], $buttons ) as $key => $button ) {
			if ( empty( $button['enabled'] ) || ! isset( Catalog::FIELDS[ $key ] ) ) {
				continue;
			}
			$link = Affiliate::link( $button, $key, $settings );
			if ( $link['url'] && ! $link['html'] && ! $link['sponsored'] ) {
				$issues[] = ( Model::labels()[ $key ] ?? $key ) . 'が通常リンク';
			}
			if ( ! $photo && ! empty( $data[ Catalog::FIELDS[ $key ] ] ) ) {
				$photo = ! empty( Catalog::snapshot( $key, $data[ Catalog::FIELDS[ $key ] ] )['image'] );
			}
		}
		if ( $design['showImage'] && ! $photo && empty( $data['variants'] ) ) {
			$issues[] = '画像を確認';
		}
		if ( ! Renderer::listingPrice( $data ) ) {
			$issues[] = '価格の取得状況を確認';
		}
		return $issues;
	}

	public static function review( array $traffic, array $recorded, int $article, int $product ): array {
		$keys = $issues = $rows = array();
		foreach ( $traffic['links'] as $targets ) {
			$keys += $targets;
		}
		$index = self::destinations( $keys, $product );
		$top = array_slice( $traffic['pv'], 0, 50, true );
		foreach ( $top as $id => $pv ) {
			if ( $article && $article !== $id ) {
				continue;
			}
			$post = get_post( $id );
			if ( ! $post || 'publish' !== $post->post_status || $post->post_password ) {
				continue;
			}
			$ids = self::find( $post->post_content );
			foreach ( $ids as $pid ) {
				if ( ! $pid || ( $product && $product !== $pid ) || ( ! isset( $issues[ $pid ] ) && count( $issues ) >= 100 ) ) {
					continue;
				}
				$issues[ $pid ] ??= self::checks( $pid );
				$notes = $issues[ $pid ];
				if ( $pv >= 50 && empty( $recorded[ $id ][ $pid ] ) && Model::settings()['tracking'] ) {
					$notes[] = '本文にカードがありますが期間内の表示・クリック記録がありません。設置日と計測設定を確認';
				}
				if ( $notes ) {
					$rows[] = array( $id, $pid, $pv, implode( '、', $notes ) . '。商品設定と実際の記事を見比べましょう。' );
				}
			}
			$links = $traffic['links'][ $id ] ?? array();
			$matched = array();
			foreach ( $links as $key => $clicks ) {
				$matches = $index[ $key ] ?? array();
				if ( 1 === count( $matches ) ) {
					$pid = array_key_first( $matches );
					if ( ! in_array( $pid, $ids, true ) && ! isset( $recorded[ $id ][ $pid ] ) && ! in_array( 0, $ids, true ) ) {
						$matched[ $pid ] = ( $matched[ $pid ] ?? 0 ) + $clicks;
					}
				}
			}
			foreach ( $matched as $pid => $count ) {
				$rows[] = array( $id, $pid, $pv, "登録商品と同じ商品ページへの外部リンクが{$count}回クリックされました。紹介箇所にカードを置く候補です。" );
			}
			if ( ! $product && ! $ids && ! $matched && empty( $recorded[ $id ] ) ) {
				$rows[] = array( $id, 0, $pv, ( $links ? 'ECサイトへの外部リンクが' . array_sum( $links ) . '回クリックされました。' : '' ) . '本文にカードが見つかりません。商品を紹介していれば追加を検討しましょう。' );
			}
		}
		return $rows;
	}
}
