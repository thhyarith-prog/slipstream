<?php
/**
 * Uninstall: deactivation already removed the drop-in, the WP_CACHE line, the .htaccess rules
 * and the cached pages. This removes Slipstream's settings.
 *
 * @package Slipstream
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// The shared Prasat Digital dashboard's data (Premium key, last check, plan) goes with the last plugin of the family.
$prasat_others = array_filter(
	array_diff( array( 'bastion-security', 'lifeboat-backup', 'slipstream', 'compass', 'featherweight' ), array( basename( __DIR__ ) ) ),
	function ( $slug ) {
		return is_dir( WP_PLUGIN_DIR . '/' . $slug );
	}
);
if ( ! $prasat_others ) {
	foreach ( is_multisite() ? get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) : array( 0 ) as $prasat_site ) {
		if ( $prasat_site ) {
			switch_to_blog( $prasat_site );
		}
		foreach ( array( 'prasat_premium_key', 'prasat_ai_plan', 'prasat_ai_fixes', 'prasat_site_check', 'prasat_late' ) as $prasat_option ) {
			delete_option( $prasat_option );
		}
		if ( $prasat_site ) {
			restore_current_blog();
		}
	}
}

foreach ( array( 'slipstream_settings', 'slipstream_version', 'slipstream_preload', 'slipstream_last_speed', 'slipstream_db_last' ) as $slipstream_option ) {
	delete_option( $slipstream_option );
}
delete_transient( 'slipstream_stats' );
delete_transient( 'slipstream_welcome' );
foreach ( array( 'slipstream_cleanup', 'slipstream_db_cleanup', 'slipstream_preload_run' ) as $slipstream_hook ) {
	wp_clear_scheduled_hook( $slipstream_hook );
}
