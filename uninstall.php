<?php
/**
 * Remove site data only when an administrator selected deletion.
 */
defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

$options = get_option( 'jab_settings', array() );
if ( empty( $options['delete'] ) ) {
	return;
}
global $wpdb;
register_post_type( 'jab_product' );
register_taxonomy( 'jab_category', 'jab_product' );
$cursor = 0;
do {
	$ids = $wpdb->get_col(
		$wpdb->prepare( "SELECT ID FROM $wpdb->posts WHERE post_type=%s AND ID>%d ORDER BY ID LIMIT 100", 'jab_product', $cursor )
	);
	foreach ( $ids as $id ) {
		$cursor = (int) $id;
		wp_delete_post( $cursor, true );
	}
} while ( count( $ids ) === 100 );
$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'jab_earnings' ) );
foreach ( array( 'jab_earnings_schema', 'jab_earnings_key', 'jab_earnings_undo', 'jab_growth_goal', 'jab_growth_scan', 'jab_growth_notes', 'jab_growth_projects', 'jab_growth_ranks', 'jab_growth_work' ) as $option ) {
	delete_option( $option );
}
$terms = get_terms(
	array(
		'taxonomy'   => 'jab_category',
		'fields'     => 'ids',
		'hide_empty' => false,
	)
);
foreach ( is_array( $terms ) ? $terms : array() as $term ) {
	wp_delete_term( $term, 'jab_category' );
}
$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'jab_events' ) );
$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'jab_migration' ) );
foreach ( array( 'jab_settings', 'jab_search_credentials', 'jab_aliexpress_credentials', 'jab_schema', 'jab_campaign_schema', 'jab_analytics_admin_excluded_at', 'jab_migration_job', 'jab_migration_lock', 'jab_last_dry', 'jab_last_apply', 'jab_offer_job', 'jab_catalog_watch_amazon', 'jab_catalog_watch_rakuten', 'jab_catalog_watch_yahoo', 'jab_catalog_watch_aliexpress' ) as $option ) {
	delete_option( $option );
}
foreach ( array( '_transient_jab_', '_transient_timeout_jab_' ) as $prefix ) {
	$wpdb->query( $wpdb->prepare( "DELETE FROM $wpdb->options WHERE option_name LIKE %s", $wpdb->esc_like( $prefix ) . '%' ) );
}
$admin = get_role( 'administrator' );
if ( $admin ) {
	foreach ( array( 'edit', 'edit_others', 'edit_published', 'edit_private', 'publish', 'read_private', 'delete', 'delete_others', 'delete_private', 'delete_published' ) as $verb ) {
		$admin->remove_cap( $verb . '_jab_products' );
	}
}
wp_clear_scheduled_hook( 'jab_retention' );
wp_clear_scheduled_hook( 'jab_growth_scan' );
wp_clear_scheduled_hook( 'jab_growth_step' );
wp_unschedule_hook( 'jab_refresh_catalog' );
wp_unschedule_hook( 'jab_purge_catalog' );
wp_unschedule_hook( 'jab_catalog_refresh_batch' );
wp_unschedule_hook( 'jab_offer_step' );
wp_unschedule_hook( 'jab_offer_daily' );
