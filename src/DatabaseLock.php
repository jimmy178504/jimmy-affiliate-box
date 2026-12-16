<?php
namespace Jimmy\AffiliateBox;

defined( 'ABSPATH' ) || exit;

final class DatabaseLock {
	public static function acquire( string $scope ): ?string {
		global $wpdb;
		$key = 'jab:' . substr( hash( 'sha256', DB_NAME . '|' . $wpdb->prefix . '|' . $scope ), 0, 55 );
		return '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $key ) ) ? $key : null;
	}

	public static function release( string $key ): void {
		global $wpdb;
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $key ) );
	}
}
