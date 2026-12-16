<?php
namespace Jimmy\AffiliateBox;

defined( 'ABSPATH' ) || exit;

/** Bounded WP-Cron checks of registered product identifiers. */
final class OfferRefresh {
	public const JOB     = 'jab_offer_job';
	public const META    = '_jab_offer_status';
	private const DAILY  = 'jab_offer_daily';
	private const STEP   = 'jab_offer_step';
	private const FIELDS = Catalog::FIELDS;

	public static function register(): void {
		add_action( self::DAILY, array( self::class, 'daily' ) );
		add_action( self::STEP, array( self::class, 'work' ) );
		add_action( 'admin_post_jab_check_offers', array( self::class, 'manual' ) );
	}

	public static function schedule(): void {
		if ( ! wp_next_scheduled( self::DAILY ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::DAILY );
		}
	}

	public static function unschedule(): void {
		wp_unschedule_hook( self::DAILY );
		wp_unschedule_hook( self::STEP );
	}

	public static function daily(): void {
		if ( Model::settings()['dailyOffers'] ) {
			self::start();
		}
	}

	public static function manual(): void {
		Admin::requireAdmin( 'jab_check_offers' );
		$started = self::start( true );
		$url     = AdminUi::url( 'jab-settings', array( 'offer-check' => $started ? 'started' : 'failed' ) );
		wp_safe_redirect( $url . '#jab-auto-offers' );
		exit;
	}

	public static function start( bool $manual = false ): bool {
		$lock = DatabaseLock::acquire( 'offer-check' );
		if ( ! $lock ) {
			return ! $manual;
		}
		try {
			$job = get_option( self::JOB, array() );
			if ( empty( $job['started'] ) || ! empty( $job['completed'] ) || ( $manual && empty( $job['manual'] ) ) ) {
				update_option(
					self::JOB,
					array(
						'started'  => time(),
						'manual'   => $manual,
						'cursor'   => 0,
						'product'  => 0,
						'provider' => 0,
						'retries'  => 0,
						'checked'  => 0,
						'offers'   => 0,
						'sales'    => 0,
						'failed'   => 0,
						'skipped'  => 0,
					),
					false
				);
			}
			return self::queue();
		} finally {
			DatabaseLock::release( $lock );
		}
	}

	private static function queue( int $delay = 0 ): bool {
		return (bool) ( wp_next_scheduled( self::STEP ) || wp_schedule_single_event( time() + $delay, self::STEP ) );
	}

	public static function work(): void {
		$lock = DatabaseLock::acquire( 'offer-check' );
		if ( ! $lock ) {
			self::queue( 10 );
			return;
		}
		try {
			$job = get_option( self::JOB, array() );
			if ( empty( $job['started'] ) || ! empty( $job['completed'] ) ) {
				return;
			}
			if ( empty( $job['manual'] ) && ! Model::settings()['dailyOffers'] ) {
				$job['completed'] = time();
				update_option( self::JOB, $job, false );
				return;
			}
			// If a request times out, the next run resumes the last persisted position.
			self::queue( 5 * MINUTE_IN_SECONDS );
			$delay = self::step( $job );
			update_option( self::JOB, $job, false );
			wp_unschedule_hook( self::STEP );
			if ( ! $job['completed'] ) {
				self::queue( $delay );
			}
		} finally {
			DatabaseLock::release( $lock );
		}
	}

	private static function step( array &$job ): int {
		global $wpdb;
		$job['completed'] = 0;
		$providers        = array_keys( self::FIELDS );
		$available        = Search::available( true );
		if ( ! array_filter( array_column( $available, 'enabled' ) ) ) {
			$job['completed'] = time();
			return 0;
		}

		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT ID FROM $wpdb->posts WHERE ID > %d AND post_type=%s AND post_status='publish' AND post_password='' ORDER BY ID LIMIT 40",
				$job['cursor'],
				Products::TYPE
			)
		);
		if ( ! $ids ) {
			$job['completed'] = time();
			return 0;
		}
		foreach ( $ids as $id ) {
			$id       = (int) $id;
			$product  = Products::get( $id );
			if ( ! $product || ! empty( $product['manual'] ) ) {
				$job['cursor'] = $id;
				++$job['skipped'];
				continue;
			}
			if ( empty( $job['manual'] ) ) {
				Catalog::watchProduct( $product ?? array() );
				$job['cursor'] = $id;
				continue;
			}
			$had_item = false;
			if ( $job['product'] !== $id ) {
				$job['product']  = $id;
				$job['provider'] = 0;
				$job['retries']  = 0;
			}
			foreach ( $providers as $index => $provider ) {
				$item = $product[ self::FIELDS[ $provider ] ] ?? '';
				if ( ! $item || empty( $available[ $provider ]['enabled'] ) ) {
					continue;
				}
				$had_item = true;
				if ( $index < $job['provider'] ) {
					continue;
				}
				$result = Search::query( $provider, $item, true, $product['jan'] ?? '' );
				if ( is_wp_error( $result ) && 429 === $result->get_error_data() && ! $job['retries'] ) {
					$job['retries']  = 1;
					$job['provider'] = $index;
					return 65;
				}
				$entry               = ! is_wp_error( $result ) ? current( array_filter( $result['items'], static fn ( array $row ): bool => $item === $row['id'] && ! empty( $row['normalUrl'] ) ) ) : false;
				if ( $entry ) {
					Catalog::watchProduct( array( self::FIELDS[ $provider ] => $item, 'jan' => $product['jan'] ?? '' ) );
				}
				$sale                = $entry['sale'] ?? null;
				$state               = is_wp_error( $result ) ? 'failed' : ( $entry ? 'checked' : 'unmatched' );
				$status              = get_post_meta( $id, self::META, true );
				$status              = is_array( $status ) ? $status : array();
				$status[ $provider ] = array(
					'item'  => $item,
					'at'    => time(),
					'state' => $state,
					'price' => ! empty( $entry['price'] ),
					'sale'  => Flyer::active( $sale ?? array(), time() ),
				);
				update_post_meta( $id, self::META, $status );
				++$job['checked'];
				$job['offers']  += (int) ! empty( $entry['price'] );
				$job['sales']   += (int) $status[ $provider ]['sale'];
				$job['failed']  += (int) ( 'checked' !== $state );
				$job['provider'] = $index + 1;
				$job['retries']  = 0;
				update_option( self::JOB, $job, false );
			}
			$job['cursor'] = $id;
			if ( $had_item ) {
				return 3;
			}
			++$job['skipped'];
		}
		return 3;
	}

	public static function status( int $id ): array {
		$product  = Products::get( $id, true );
		$statuses = get_post_meta( $id, self::META, true );
		return is_array( $statuses ) ? array_filter( $statuses, static fn ( $status, $provider ): bool => is_array( $status ) && isset( self::FIELDS[ $provider ], $status['item'] ) && ( $product[ self::FIELDS[ $provider ] ] ?? '' ) === $status['item'], ARRAY_FILTER_USE_BOTH ) : array();
	}
}
