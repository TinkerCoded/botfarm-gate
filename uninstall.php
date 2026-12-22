<?php
/**
 * Uninstall: removes BotFarm Gate's settings, counters, samples, drop-in and
 * sidecar. The Cloudflare IP list itself is left alone (it's the site
 * owner's data in their Cloudflare account).
 *
 * @package BotFarmGate
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

foreach ( [
    'bfg_rules', 'bfg_rules_set_version', 'bfg_counts', 'bfg_diag', 'bfg_diag_cfg',
    'bfg_cf', 'bfg_cf_hour', 'bfg_cf_last_prune', 'bfg_gate', 'bfg_skip_admins',
    'bfg_version', 'bfg_last_merge',
] as $bfg_opt ) {
    delete_option( $bfg_opt );
}

// phpcs:ignore WordPress.DB.DirectDatabaseQuery
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\_transient\_bfg\_%' OR option_name LIKE '\_transient\_timeout\_bfg\_%'" );

wp_clear_scheduled_hook( 'bfg_cf_prune' );
delete_site_transient( 'bfg_release' );

$bfg_mu = ( defined( 'WPMU_PLUGIN_DIR' ) ? WPMU_PLUGIN_DIR : WP_CONTENT_DIR . '/mu-plugins' ) . '/bfg-gate.php';
@unlink( $bfg_mu ); // phpcs:ignore
@unlink( WP_CONTENT_DIR . '/bfg-gate/config.json' ); // phpcs:ignore
@unlink( WP_CONTENT_DIR . '/bfg-gate/config.php' ); // phpcs:ignore
@unlink( WP_CONTENT_DIR . '/bfg-gate/index.php' ); // phpcs:ignore
@rmdir( WP_CONTENT_DIR . '/bfg-gate' ); // phpcs:ignore
