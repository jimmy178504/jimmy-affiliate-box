<?php
namespace Jimmy\AffiliateBox;

defined( 'ABSPATH' ) || exit;

/** Local ledger. Only publisher-confirmed mappings, never inferred conversions. */
final class Earnings {
	public const NETWORKS = array( 'moshimo' => 'もしもアフィリエイト', 'amazon' => 'Amazonアソシエイト', 'rakuten' => '楽天アフィリエイト', 'vc' => 'バリューコマース', 'aliexpress' => 'AliExpress', 'other' => 'その他' );
	public const STATES = array( 'pending' => '未確定', 'approved' => '承認', 'denied' => '否認', 'cancelled' => '取消・全額返金' );
	public const STORES = array( 'amazon' => 'Amazon', 'rakuten' => '楽天市場', 'yahoo' => 'Yahoo!ショッピング', 'aliexpress' => 'AliExpress', 'other' => 'その他・不明' );

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'jab_earnings';
	}

	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table = self::table();
		dbDelta( "CREATE TABLE $table (
entry_hash char(64) NOT NULL,
network varchar(16) NOT NULL,
merchant varchar(16) NOT NULL,
occurred date NOT NULL,
approved date DEFAULT NULL,
state varchar(16) NOT NULL,
amount bigint unsigned NOT NULL,
article_id bigint unsigned NOT NULL DEFAULT 0,
product_id bigint unsigned NOT NULL DEFAULT 0,
PRIMARY KEY  (entry_hash),
KEY occurred (occurred),
KEY approved (approved)
) ENGINE=InnoDB " . $wpdb->get_charset_collate() . ';' );
		if ( $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM %i LIKE 'entry_hash'", $table ) ) ) {
			add_option( 'jab_earnings_key', wp_generate_password( 48, false ), '', false );
			update_option( 'jab_earnings_schema', 1, false );
		}
	}

	public static function date( string $raw ): string {
		if ( ! preg_match( '~^(\d{4})[-/](\d{1,2})[-/](\d{1,2})(?:[ T](?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?)?$~D', trim( $raw ), $m ) || $m[1] < 2000 || ! checkdate( $m[2], $m[3], $m[1] ) ) {
			return '';
		}
		return sprintf( '%04d-%02d-%02d', $m[1], $m[2], $m[3] );
	}

	private static function reference( string $raw, bool $product ): int {
		if ( '' === $raw || '0' === $raw ) {
			return 0;
		}
		$p = ctype_digit( $raw ) ? get_post( (int) $raw ) : null;
		if ( ! $p || ( $product ? Products::TYPE !== $p->post_type : ! in_array( $p->post_type, array( 'post', 'page' ), true ) ) || ! current_user_can( 'read_post', $p->ID ) ) {
			throw new \InvalidArgumentException( $product ? '商品IDが見つかりません。' : '記事IDが見つかりません。' );
		}
		return (int) $p->ID;
	}

	public static function normalize( string $network, string $account, array $rows ): array {
		$key = get_option( 'jab_earnings_key' );
		if ( ! $key || ! isset( self::NETWORKS[ $network ] ) || ! $rows || count( $rows ) > 1000 || strlen( $account ) > 100 ) {
			throw new \InvalidArgumentException( 'ASPとデータを確認してください。一度に1〜1,000件まで取り込めます。' );
		}
		$result = array();
		foreach ( array_values( $rows ) as $i => $row ) {
			$prefix = '明細' . ( $i + 1 ) . '行目の';
			if ( ! is_array( $row ) || array_filter( $row, static fn ( $v ) => ! is_scalar( $v ) ) ) {
				throw new \InvalidArgumentException( $prefix . 'データが正しくありません。' );
			}
			$r = array_map( static fn ( $v ) => trim( (string) $v ), $row );
			$ref = $r['ref'] ?? '';
			$date = self::date( $r['occurred'] ?? '' );
			$approved = self::date( $r['approved'] ?? '' );
			$merchant = $r['merchant'] ?? 'other';
			$status = $r['state'] ?? '';
			$amount = $r['amount'] ?? '';
			if ( '' === $ref || strlen( $ref ) > 200 || ! isset( self::STORES[ $merchant ], self::STATES[ $status ] ) ) {
				throw new \InvalidArgumentException( $prefix . '成果ID・販売先・状態を確認してください。' );
			}
			if ( ! $date || $date > wp_date( 'Y-m-d' ) || ( '' !== ( $r['approved'] ?? '' ) && ( ! $approved || $approved < $date || $approved > wp_date( 'Y-m-d' ) || 'approved' !== $status ) ) ) {
				throw new \InvalidArgumentException( $prefix . '発生日と承認日を確認してください。承認日は承認済みの行だけに指定します。' );
			}
			if ( ! preg_match( '/^[¥￥]?(?:[0-9]+|[0-9]{1,3}(?:,[0-9]{3})+)円?$/uD', $amount ) || strlen( preg_replace( '/[^0-9]/', '', $amount ) ) > 10 ) {
				throw new \InvalidArgumentException( $prefix . '報酬額は日本円の整数で指定してください。' );
			}
			$hash = hash_hmac( 'sha256', wp_json_encode( array( $network, trim( $account ), $ref ) ), $key );
			if ( isset( $result[ $hash ] ) ) {
				throw new \InvalidArgumentException( $prefix . '成果IDが重複しています。明細単位で一意のIDを指定してください。' );
			}
			$result[ $hash ] = array(
				'entry_hash' => $hash, 'network' => $network, 'merchant' => $merchant, 'occurred' => $date,
				'approved' => $approved ?: null, 'state' => $status, 'amount' => (int) preg_replace( '/[^0-9]/', '', $amount ),
				'article_id' => self::reference( $r['article'] ?? '', false ), 'product_id' => self::reference( $r['product'] ?? '', true ),
			);
		}
		return $result;
	}

	private static function lookup( array $keys ): array {
		global $wpdb;
		$slots = implode( ',', array_fill( 0, count( $keys ), '%s' ) );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE entry_hash IN ($slots) ORDER BY entry_hash", array_merge( array( self::table() ), $keys ) ), ARRAY_A );
		if ( $wpdb->last_error ) {
			throw new \RuntimeException( '成果を読み込めませんでした。' );
		}
		return array_column( $rows, null, 'entry_hash' );
	}

	public static function preview( array $rows ): array {
		$before = self::lookup( array_keys( $rows ) );
		$same = $changed = 0;
		foreach ( $rows as $hash => &$row ) {
			if ( ! isset( $before[ $hash ] ) ) {
				continue;
			}
			$was = $before[ $hash ];
			if ( $row['occurred'] !== $was['occurred'] || ( 'pending' === $row['state'] && 'pending' !== $was['state'] ) ) {
				throw new \InvalidArgumentException( '既存の成果と発生日が異なるか、確定済みの成果を未確定に戻そうとしています。アカウントと明細を確認してください。' );
			}
			foreach ( array( 'article_id', 'product_id' ) as $field ) {
				$row[ $field ] = $row[ $field ] ?: (int) $was[ $field ];
			}
			if ( 'other' === $row['merchant'] ) {
				$row['merchant'] = $was['merchant'];
			}
			if ( 'approved' === $row['state'] ) {
				$row['approved'] ??= $was['approved'];
			}
			if ( $row == $was ) {
				++$same;
			} else {
				++$changed;
			}
		}
		unset( $row );
		$added = count( $rows ) - $same - $changed;
		return compact( 'rows', 'before', 'same', 'added', 'changed' );
	}

	/** One batch at a time, including undo. The snapshot contains no original ASP IDs. */
	public static function commit( array $batch, bool $undo = false ): void {
		global $wpdb;
		$lock = DatabaseLock::acquire( 'earnings' );
		if ( ! $lock ) {
			throw new \RuntimeException( '別の取り込みが進行中です。' );
		}
		try {
			if ( ! $batch || empty( $batch['rows'] ) || ( $undo && $batch !== get_option( 'jab_earnings_undo' ) ) ) {
				throw new \RuntimeException( 'プレビューの有効期限が切れました。もう一度確認してください。' );
			}
			$current = self::lookup( array_keys( $batch['rows'] ) );
			$expected = $undo ? $batch['rows'] : $batch['before'];
			if ( $current != $expected ) {
				throw new \RuntimeException( '確認後に明細が変更されました。もう一度確認してください。' );
			}
			if ( ! $batch['added'] && ! $batch['changed'] ) {
				return;
			}
			if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
				throw new \RuntimeException( '取り込みを開始できませんでした。' );
			}
			foreach ( $batch['rows'] as $hash => $new ) {
				$value = $undo ? ( $batch['before'][ $hash ] ?? null ) : $new;
				if ( $value == ( $current[ $hash ] ?? null ) ) {
					continue;
				}
				$ok = $value ? $wpdb->replace( self::table(), $value ) : $wpdb->delete( self::table(), array( 'entry_hash' => $hash ) );
				if ( false === $ok ) {
					throw new \RuntimeException( '明細を保存できませんでした。' );
				}
			}
			if ( ! update_option( 'jab_earnings_undo', $undo ? array() : $batch, false ) || false === $wpdb->query( 'COMMIT' ) ) {
				throw new \RuntimeException( '取り込みを確定できませんでした。' );
			}
		} catch ( \Throwable $e ) {
			$wpdb->query( 'ROLLBACK' );
			wp_cache_delete( 'jab_earnings_undo', 'options' );
			throw $e;
		} finally {
			DatabaseLock::release( $lock );
		}
	}

	public static function summary( string $first, string $last, string $group = '' ): array {
		global $wpdb;
		$column = match ( $group ) {
			'day' => 'occurred', 'month' => 'LEFT(occurred,7)', 'year' => 'LEFT(occurred,4)',
			'network', 'merchant', 'article_id', 'product_id' => $group, default => '',
		};
		$select = $column ? "$column AS item," : '';
		$group_by = $column ? " GROUP BY $column ORDER BY " . ( in_array( $group, array( 'day', 'month', 'year' ), true ) ? 'item DESC' : 'confirmed DESC' ) : '';
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT $select COUNT(*) AS entries, SUM(amount) AS gross, SUM(state='approved') AS accepted,
			SUM(state='pending') AS waiting,SUM(state='denied') AS declined,SUM(state='cancelled') AS cancelled,
			SUM(IF(state='approved',amount,0)) AS confirmed,SUM(IF(state='pending',amount,0)) AS pending
			FROM %i WHERE occurred BETWEEN %s AND %s $group_by", self::table(), $first, $last
		), ARRAY_A );
		return (array) $rows;
	}

	public static function byApproval( string $first, string $last ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT SUM(amount) FROM %i WHERE state='approved' AND approved BETWEEN %s AND %s", self::table(), $first, $last ) );
	}
}
