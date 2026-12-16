<?php
namespace Jimmy\AffiliateBox;

use Jimmy\PVMonitor\Database\TableNames;
use Jimmy\PVMonitor\Reporting\AnalyticsRepository;
use Jimmy\PVMonitor\Reporting\DateRange;

defined( 'ABSPATH' ) || exit;

/** Aggregate reads for the admin report only. No visitor identifiers cross this boundary. */
final class PvBridge {
	public const FILTER = 'jimmy_pv_affiliate_box_report_v1';

	public static function known(): bool {
		return did_action( 'jimmy_pv_loaded' ) && defined( 'JIMMY_PV_VERSION' )
			&& in_array( JIMMY_PV_VERSION, array( '0.5.34', '0.5.35' ), true )
			&& defined( 'JIMMY_PV_API_VERSION' ) && 1 === JIMMY_PV_API_VERSION;
	}

	public static function read( \DateTimeImmutable $from, \DateTimeImmutable $to, bool $details ): array {
		$empty = array( 'status' => 'offline', 'pv' => array(), 'links' => array(), 'paths' => null, 'limited' => false );
		if ( ! current_user_can( 'manage_options' ) ) {
			return $empty;
		}
		try {
			$request = array( 'first' => $from->format( 'Y-m-d' ), 'last' => $to->format( 'Y-m-d' ), 'details' => $details );
			$data = apply_filters( self::FILTER, null, $request );
			if ( null === $data ) {
				if ( ! self::known() ) {
					$empty['status'] = did_action( 'jimmy_pv_loaded' ) ? 'unsupported' : 'offline';
					return $empty;
				}
				$data = self::legacy( new DateRange( $from, $to, 'custom' ), $details );
			}
			if ( ! is_array( $data ) || 1 !== ( $data['version'] ?? null ) || ! is_iterable( $data['pages'] ?? null ) ) {
				throw new \UnexpectedValueException();
			}
			$out = $empty;
			$out['status'] = 'ready';
			$out['limited'] = ! empty( $data['limited'] );
			foreach ( $data['pages'] as $page ) {
				$id = (int) ( $page['post_id'] ?? 0 );
				$pv = (int) ( $page['pv'] ?? 0 );
				if ( $id > 0 && $pv > 0 ) {
					$out['pv'][ $id ] = ( $out['pv'][ $id ] ?? 0 ) + $pv;
				}
			}
			arsort( $out['pv'], SORT_NUMERIC );
			if ( ! $details ) {
				return $out;
			}
			$top = array_slice( $out['pv'], 0, 50, true );
			foreach ( $data['links'] ?? array() as $link ) {
				$id = (int) ( $link['post_id'] ?? 0 );
				$clicks = (int) ( $link['clicks'] ?? 0 );
				if ( ! isset( $top[ $id ] ) || $clicks < 1 ) {
					continue;
				}
				$target = self::shop( (string) ( $link['target_url'] ?? '' ) );
				if ( $target ) {
					$out['links'][ $id ][ $target ] = ( $out['links'][ $id ][ $target ] ?? 0 ) + $clicks;
				}
			}
			if ( is_iterable( $data['paths'] ?? null ) ) {
				$out['paths'] = array();
				foreach ( $data['paths'] as $path ) {
					$a = (int) ( $path['from_post_id'] ?? 0 );
					$b = (int) ( $path['to_post_id'] ?? 0 );
					$count = (int) ( $path['count'] ?? 0 );
					if ( $a !== $b && isset( $out['pv'][ $a ], $out['pv'][ $b ] ) && $count > 0 ) {
						$out['paths'][] = array( $a, $b, $count );
					}
				}
			}
			return $out;
		} catch ( \Throwable ) {
			$empty['status'] = 'error';
			return $empty;
		}
	}

	/** Keep only a shop name or an exact product path, never query strings. */
	public static function shop( string $url ): string {
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$path = rtrim( (string) wp_parse_url( $url, PHP_URL_PATH ), '/' );
		if ( in_array( $host, array( 'www.amazon.co.jp', 'amazon.co.jp' ), true ) ) {
			return preg_match( '~/(?:dp|gp/product|gp/aw/d)/([a-z0-9]{10})(?:/|$)~i', $path, $m ) ? 'asin:' . strtoupper( $m[1] ) : $host;
		}
		if ( in_array( $host, array( 'item.rakuten.co.jp', 'store.shopping.yahoo.co.jp', 'www.aliexpress.com', 'ja.aliexpress.com' ), true ) ) {
			return $host . ( preg_match( '~^/[^/]+/[^/]+$~', $path ) ? $path : '' );
		}
		return in_array( $host, array( 'search.rakuten.co.jp', 'shopping.yahoo.co.jp', 'amzn.to' ), true ) ? $host : '';
	}

	/** Isolate the two inspected releases until Monitor supplies the versioned filter. */
	private static function legacy( DateRange $range, bool $details ): array {
		global $wpdb;
		$tables = new TableNames( $wpdb );
		$repo = new AnalyticsRepository( $wpdb, $tables );
		$pages = $links = $map = array();
		$paths = null;
		$limited = false;
		foreach ( $repo->pageExport( $range, false ) as $row ) {
			$post = (int) $row['object_id'];
			$map[ $row['id'] ] = $post;
			$pages[] = array( 'post_id' => $post, 'pv' => $row['period_pv'] );
		}
		if ( $wpdb->last_error ) {
			throw new \RuntimeException();
		}
		if ( $details && $pages ) {
			try {
				$seen = 0;
				foreach ( $repo->clickExport( $range ) as $row ) {
					if ( ++$seen > 5000 ) {
						$limited = true;
						break;
					}
					if ( 'external' === $row['link_type'] ) {
						$links[] = array( 'post_id' => $row['source_object_id'], 'target_url' => $row['target_url'], 'clicks' => $row['raw_clicks'] );
					}
				}
				$limited = $limited || (bool) $wpdb->last_error;
				if ( did_action( 'jimmy_pv_pro_loaded' ) && defined( 'JIMMY_PV_PRO_VERSION' ) && '0.1.39' === JIMMY_PV_PRO_VERSION ) {
					$pro = new \Jimmy\PVMonitorPro\Reporting\AnalyticsRepository( $wpdb, new \Jimmy\PVMonitorPro\Database\TableNames( $wpdb ), $tables );
					$rows = $pro->transitions( $range, 200 );
					$paths = array();
					$limited = $limited || (bool) $wpdb->last_error || count( $rows ) >= 200;
					foreach ( $rows as $row ) {
						$paths[] = array(
							'from_post_id' => $map[ $row['from_page_id'] ] ?? 0,
							'to_post_id'   => $map[ $row['to_page_id'] ] ?? 0,
							'count'        => $row['transitions'],
						);
					}
				}
			} catch ( \Throwable ) {
				$limited = true;
			}
		}
		return array( 'version' => 1 ) + compact( 'pages', 'links', 'paths', 'limited' );
	}
}
