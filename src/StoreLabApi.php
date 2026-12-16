<?php
/** StoreLab product-search settings migration. */

namespace Jimmy\AffiliateBox;

defined( 'ABSPATH' ) || exit;

/** Maps product-search settings from the verified StoreLab release. */
final class StoreLabApi {

	private const FIELDS = array(
		'amazon'  => array(
			'id'      => 'amazon_creators_credential_id',
			'secret'  => 'amazon_creators_credential_secret',
			'partner' => 'amazon_tracking_id',
		),
		'rakuten' => array(
			'id'     => 'rakuten_app_id',
			'secret' => 'rakuten_access_key',
			'partner' => 'rakuten_affiliate_id',
		),
		'yahoo'   => array( 'id' => 'yahoo_app_id' ),
	);

	private const POCHIPP_FIELDS = array(
		'amazon' => array( 'id' => 'amazon_creators_client_id', 'secret' => 'amazon_creators_client_secret', 'partner' => 'amazon_traccking_id' ),
		'rakuten' => array( 'id' => 'rakuten_app_id', 'secret' => 'rakuten_access_key', 'partner' => 'rakuten_affiliate_id' ),
		'yahoo' => array( 'id' => 'yahoo_app_id' ),
	);

	/** Inspect availability without writing keys. */
	public static function inspect( bool $pochipp = false ): array {
		return self::transfer( false, $pochipp );
	}

	/** Copy keys on the same lock as the API settings form. */
	public static function copy( bool $pochipp = false ): array|\WP_Error {
		$lock = DatabaseLock::acquire( 'search-api-settings' );
		if ( ! $lock ) {
			return new \WP_Error( 'jab_api_busy', __( 'API設定を別の画面で保存中です。少し待ってから移行を再開してください。', 'jimmy-affiliate-box' ) );
		}
		try {
			return self::transfer( true, $pochipp );
		} finally {
			DatabaseLock::release( $lock );
		}
	}

	/**
	 * Evaluate each provider and return its status.
	 *
	 * @param bool $write Whether to persist complete credentials.
	 * @return array<string, string>
	 */
	private static function transfer( bool $write, bool $pochipp ): array {
		$result = array();
		foreach ( ( $pochipp ? self::POCHIPP_FIELDS : self::FIELDS ) as $provider => $fields ) {
			if ( self::has_destination_settings( $provider, $fields ) ) {
				$result[ $provider ] = 'kept';
				continue;
			}
			$entry = array();
			foreach ( $fields as $field => $key ) {
				$value = $pochipp ? \POCHIPP::get_setting( $key ) : \StoreLab::get_option( $key );
				if ( is_string( $value ) && preg_match( '/^[!-~]{1,512}$/D', trim( $value ) ) ) {
					$entry[ $field ] = trim( $value );
				}
			}
			$required = 'rakuten' === $provider ? array( 'id' => true, 'secret' => true ) : self::FIELDS[ $provider ];
			if ( array_diff_key( $required, $entry ) ) {
				$result[ $provider ] = $entry ? 'incomplete' : 'missing';
				continue;
			}
			if ( ! $write ) {
				$result[ $provider ] = 'ready';
				continue;
			}
			$saved               = Search::save( $provider, $entry + array( 'enabled' => false ) );
			$result[ $provider ] = $saved && Search::available()[ $provider ]['configured'] ? 'copied' : 'failed';
		}
		return $result;
	}

	/**
	 * Protect even partial settings and settings managed in wp-config.php.
	 *
	 * @param string $provider Search provider key.
	 * @param array  $fields Credential field mapping.
	 */
	private static function has_destination_settings( string $provider, array $fields ): bool {
		$status = Search::configurationStatus( $provider );
		foreach ( array_keys( $fields ) as $field ) {
			if ( $status[ $field ]['present'] || $status[ $field ]['constant'] ) {
				return true;
			}
		}
		return false;
	}
}
