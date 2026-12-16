<?php
namespace Jimmy\AffiliateBox;

defined( 'ABSPATH' ) || exit;

final class Flyer {
	/** The end of the selected minute is inclusive. All rendered windows use an exclusive end. */
	public static function window( array $design ): array {
		$start = Model::timestamp( $design['flyerStart'] ?? '' );
		$end   = Model::timestamp( $design['flyerEnd'] ?? '' );
		return null !== $start && null !== $end && $start <= $end ? array( $start, $end + MINUTE_IN_SECONDS ) : array( 0, 0 );
	}

	public static function active( array $window, int $at ): bool {
		return ! empty( $window['end'] ) && ( $window['start'] ?? 0 ) <= $at && $at < $window['end'];
	}

	/** The first store is the primary listing. Remaining stores are in button order. */
	public static function focus( array $candidates, int $at ): array {
		foreach ( array( 'product', 'store' ) as $type ) {
			foreach ( $candidates as $key => $candidate ) {
				if ( 'product' === $type && self::active( $candidate['api'], $at ) ) {
					return array( $key, 'api' );
				}
				if ( self::active( $candidate[ $type ], $at ) ) {
					return array( $key, $type );
				}
			}
		}
		return array( '', '' );
	}

	public static function campaign( array $campaign, bool $store ): array {
		$notice = Coupons::promotionData( $campaign, $store );
		if ( $notice ) {
			++$notice['end'];
		}
		return $notice;
	}
}
