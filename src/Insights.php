<?php
namespace Jimmy\AffiliateBox;

defined( 'ABSPATH' ) || exit;

final class Insights {
	public const CAMPAIGNS = array( 'standard' => '通常', 'sale' => 'セール', 'coupon' => 'クーポン', 'both' => 'セール＋クーポン' );
	private const COUNTS = array( 'views', 'clicks', 'matched', 'copies', 'after_copy' );

	/** One row per article and product, or per promotion and experiment arm. */
	private static function events( \DateTimeImmutable $from, \DateTimeImmutable $to, array $filters, bool $promos = false ): array {
		global $wpdb;
		$where = $wpdb->prepare( 'occurred_utc BETWEEN %s AND %s', gmdate( 'Y-m-d H:i:s', $from->getTimestamp() ), gmdate( 'Y-m-d H:i:s', $to->getTimestamp() ) );
		if ( $filters['focus'] ) {
			$where .= $wpdb->prepare( 'article' === $filters['view'] ? ' AND article_id = %d' : ' AND product_id = %d', $filters['focus'] );
		}
		$campaign = $promos && get_option( 'jab_campaign_schema' ) ? "MAX(IF(event_type='impression',campaign,''))" : "''";
		$group = $promos ? 'promo,arm' : 'article_id,product_id';
		$reach = $promos ? '' : ',COUNT(DISTINCT IF(viewed=1,page_view,NULL)) AS reached';
		$design = $promos ? ',variant' : '';
		$having = $promos ? ' HAVING viewed=1' : '';
		$sql = $wpdb->prepare(
			"SELECT $group, SUM(viewed) AS views,SUM(pressed) AS clicks,SUM(viewed=1 AND pressed>0) AS matched,
			SUM(copied) AS copies,SUM(followed) AS after_copy $reach FROM (
				SELECT article_id,product_id,page_view,placement,
				MAX(event_type='impression') AS viewed,SUM(event_type='click') AS pressed,
				SUM(event_type='copy' AND store_key='coupon') AS copied,SUM(event_type='after_copy') AS followed,
				$campaign AS promo,MAX(IF(variant IN ('jab-ab-standard','jab-ab-flyer'),variant,'')) AS arm
				FROM %i WHERE $where AND event_type IN ('impression','click','copy','after_copy')
				GROUP BY article_id,product_id,page_view,placement$design$having
			) events_by_view GROUP BY $group ORDER BY clicks DESC, views DESC",
			Analytics::table()
		);
		$rows = $wpdb->get_results( $sql, ARRAY_A );
		if ( $wpdb->last_error ) {
			throw new \RuntimeException();
		}
		return (array) $rows;
	}

	private static function totals( array $rows, array $pv ): array {
		$sum = array();
		foreach ( $rows as $row ) {
			$p = (int) $row['product_id'];
			$a = (int) $row['article_id'];
			if ( ! $p || ! $a || ( ! $row['views'] && ! $row['clicks'] ) ) {
				continue;
			}
			$sum[ $p ] ??= array( 'product' => $p, 'articles' => 0, 'pv' => 0, 'covered' => 0, 'active' => 0 );
			++$sum[ $p ]['articles'];
			if ( isset( $pv[ $a ] ) ) {
				++$sum[ $p ]['covered'];
				$sum[ $p ]['pv'] += $pv[ $a ];
			}
			if ( $row['clicks'] ) {
				++$sum[ $p ]['active'];
			}
			foreach ( array_merge( self::COUNTS, array( 'reached' ) ) as $key ) {
				$sum[ $p ][ $key ] = ( $sum[ $p ][ $key ] ?? 0 ) + (int) $row[ $key ];
			}
		}
		foreach ( $sum as $p => $product ) {
			if ( $product['covered'] !== $product['articles'] ) {
				$sum[ $p ]['pv'] = null;
			}
		}
		uasort( $sum, static fn ( $a, $b ) => $b['clicks'] <=> $a['clicks'] ?: $b['views'] <=> $a['views'] );
		return $sum;
	}

	private static function advice( array $row, array $total ): array {
		$views = $row['views'];
		$pv = $row['pv'];
		$others = $total['views'] - $views;
		if ( ! $pv || $row['reached'] > $pv ) {
			return array( 0, '計測範囲を確認', '記事PVと表示数の対象期間や計測条件を確認しましょう。到達率は算出していません。' );
		}
		if ( $pv < 50 || $views < 20 || $others < 20 ) {
			return array( 0, '比較データ待ち', '同じ商品の他記事と比較するには、この記事で50 PV以上、双方でカード表示20回以上が目安です。期間を延ばしてみましょう。' );
		}
		$other_pv = $total['pv'] ? $total['pv'] - $pv : 0;
		$other_reach = $total['reached'] - $row['reached'];
		$other_ctr = ( $total['matched'] - $row['matched'] ) / $others;
		if ( $other_pv >= 50 && $other_reach > 0 && $other_reach <= $other_pv && $row['reached'] / $pv <= .75 * $other_reach / $other_pv ) {
			return array( 2, 'カードの位置を見直す', '同じ商品の他記事の推定到達率は' . self::percent( $other_reach, $other_pv ) . 'です。比較表や結論のすぐ下に移して、読者の目に入りやすくしてみましょう。' );
		}
		if ( $other_ctr > 0 && $row['matched'] / $views <= .75 * $other_ctr ) {
			return array( 1, '購入前の疑問に答える', '同じ商品の他記事のCTRは' . self::percent( $total['matched'] - $row['matched'], $others ) . 'です。使い方や注意点をカードの直前で説明し、リンク先も確認しましょう。' );
		}
		return array( 0, '比較の基準に', 'このカードの紹介文や置き場所を、同じ商品を掲載した他の記事と見比べてみましょう。' );
	}

	public static function percent( int $num, ?int $den ): string {
		return $den && $num <= $den ? number_format_i18n( 100 * $num / $den, 1 ) . '%' : '—';
	}

	private static function campaigns( array $events ): array {
		$summary = $arms = array();
		$unknown = 0;
		foreach ( $events as $row ) {
			$promo = $row['promo'];
			if ( ! isset( self::CAMPAIGNS[ $promo ] ) ) {
				$unknown += $row['views'];
				continue;
			}
			foreach ( self::COUNTS as $key ) {
				$summary[ $promo ][ $key ] = ( $summary[ $promo ][ $key ] ?? 0 ) + (int) $row[ $key ];
			}
			if ( $row['arm'] ) {
				$arms[ $promo ][ $row['arm'] ] = $row;
			}
		}
		return compact( 'summary', 'arms', 'unknown' );
	}

	public static function build( array $filters ): array {
		if ( ! current_user_can( 'manage_options' ) ) {
			return array();
		}
		$from = $filters['from'];
		$to = $filters['to'];
		$days = $filters['days'];
		$start = $from->modify( "-$days days" );
		$end = $from->modify( '-1 second' );
		$traffic = PvBridge::read( $from, $to, true );
		$before = 'ready' === $traffic['status'] ? PvBridge::read( $start, $end, false ) : array();
		$pairs = self::events( $from, $to, $filters );
		$products = self::totals( $pairs, $traffic['pv'] );
		$prior = self::totals( self::events( $start, $end, $filters ), $before['pv'] ?? array() );
		$promos = self::campaigns( self::events( $from, $to, $filters, true ) );
		$product = 'product' === $filters['view'] ? $filters['focus'] : 0;
		$article = 'article' === $filters['view'] ? $filters['focus'] : 0;
		$ideas = $recorded = $clicks = $paths = $trends = $old = array();
		foreach ( $pairs as $row ) {
			$a = (int) $row['article_id'];
			$p = (int) $row['product_id'];
			if ( ! $a || ( ! $row['views'] && ! $row['clicks'] ) ) {
				continue;
			}
			$recorded[ $a ][ $p ] = true;
			$clicks[ $a ] = ( $clicks[ $a ] ?? 0 ) + $row['clicks'];
			if ( ! $p || ! isset( $products[ $p ] ) ) {
				continue;
			}
			$row['pv'] = $traffic['pv'][ $a ] ?? null;
			[ $rank, $label, $detail ] = self::advice( $row, $products[ $p ] );
			$ideas[] = $row + compact( 'rank', 'label', 'detail' );
		}
		usort( $ideas, static fn ( $a, $b ) => $b['rank'] <=> $a['rank'] ?: $b['pv'] <=> $a['pv'] ?: $b['views'] <=> $a['views'] );
		foreach ( array_slice( $ideas, 0, 100 ) as $item ) {
			$a = (int) $item['article_id'];
			if ( $item['pv'] >= 50 && (int) get_post_modified_time( 'U', true, $a ) > 0 && (int) get_post_modified_time( 'U', true, $a ) < time() - 180 * DAY_IN_SECONDS ) {
				$old[ $a ] = array( $a, (int) $item['product_id'], $item['pv'], '最終更新から180日以上です。製品の仕様や販売先が今も有効か確認しましょう。' );
			}
		}
		$audit = array_merge( CardAudit::review( $traffic, $recorded, $article, $product ), array_values( $old ) );
		usort( $audit, static fn ( $a, $b ) => $b[2] <=> $a[2] );
		foreach ( $traffic['paths'] ?? array() as [ $a, $b, $count ] ) {
			if ( isset( $recorded[ $b ] ) ) {
				$paths[] = array( $a, $b, $count, $clicks[ $b ] );
			}
		}
		foreach ( $products as $id => $now ) {
			$prev = $prior[ $id ] ?? array();
			$reasons = array();
			if ( ! $prev ) {
				if ( $now['clicks'] ) {
					$reasons[] = '前期間の記録なし';
				}
			} else {
				if ( $now['pv'] >= 50 && $prev['pv'] && $now['pv'] >= 1.25 * $prev['pv'] ) {
					$reasons[] = $now['clicks'] <= $prev['clicks'] ? 'PV増・クリック横ばい以下' : 'PVが25%以上増加';
				}
				if ( min( $now['views'], $prev['views'] ) >= 20 && $now['matched'] / $now['views'] > $prev['matched'] / $prev['views'] ) {
					$reasons[] = 'CTR上昇';
				}
				if ( $now['clicks'] > $prev['clicks'] ) {
					$reasons[] = $now['active'] >= 2 ? 'クリック増・複数記事から流入' : 'クリック増';
				}
			}
			if ( $reasons ) {
				$trends[] = array( $id, $prev, $now, implode( '、', $reasons ) );
			}
		}
		$comparison = $start->format( 'Y/m/d' ) . ' ～ ' . $end->format( 'Y/m/d' );
		return compact( 'traffic', 'ideas', 'audit', 'products', 'trends', 'promos', 'paths', 'comparison' );
	}
}
