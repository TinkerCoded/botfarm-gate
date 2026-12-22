<?php
/**
 * Plugin Name:       BotFarm Gate
 * Plugin URI:        https://github.com/TinkerCoded/botfarm-gate
 * Description:       Stops bot-farm traffic from poisoning engagement signals, ad quality and analytics. Fingerprint rules kill farm page loads before ads and analytics fire, drop beacon-only farms at your analytics proxy, and optionally feed a Cloudflare IP list.
 * Version:           1.0.2
 * Requires at least: 6.3
 * Requires PHP:      7.4
 * Author:            TinkerCoded
 * Author URI:        https://tinkercoded.com
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       botfarm-gate
 * Update URI:        https://github.com/TinkerCoded/botfarm-gate
 *
 * @package BotFarmGate
 */

defined( 'ABSPATH' ) || exit;

define( 'BFG_VERSION', '1.0.2' );
define( 'BFG_DIR', plugin_dir_path( __FILE__ ) );

/*
 * Ed25519 public key (base64) for verifying pulled rule updates.
 * Empty = the "Check for rule updates" button is disabled; rule updates
 * still arrive with plugin releases. Set by the maintainer per release.
 */
if ( ! defined( 'BFG_RULES_PUBKEY' ) ) {
    define( 'BFG_RULES_PUBKEY', 'SRlujY2pm3de5AMUOvRnfaFbuBTYjhd8ivwjTNpkrgU=' );
}

require_once BFG_DIR . 'includes/class-bfg-matcher.php';
require_once BFG_DIR . 'includes/class-bfg-counters.php';
require_once BFG_DIR . 'includes/class-bfg-rules.php';
require_once BFG_DIR . 'includes/class-bfg-detector.php';
require_once BFG_DIR . 'includes/class-bfg-report.php';
require_once BFG_DIR . 'includes/class-bfg-cloudflare.php';
require_once BFG_DIR . 'includes/class-bfg-gate.php';
require_once BFG_DIR . 'includes/class-bfg-updates.php';
require_once BFG_DIR . 'includes/class-bfg-updater.php';
if ( is_admin() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
    require_once BFG_DIR . 'includes/class-bfg-admin.php';
}

BFG_Detector::init();
BFG_Report::init();
BFG_Cloudflare::init();
BFG_Gate::init();
BFG_Updater::init();
if ( class_exists( 'BFG_Admin' ) ) {
    BFG_Admin::init();
} else {
    // Admin bar shows on the front end too.
    add_action( 'admin_bar_menu', function ( $bar ) {
        require_once BFG_DIR . 'includes/class-bfg-admin.php';
        BFG_Admin::admin_bar( $bar );
    }, 999 );
}

// After a plugin update: merge the bundled rule set (additive/corrective) and refresh the drop-in.
add_action( 'admin_init', function () {
    if ( get_option( 'bfg_version' ) !== BFG_VERSION ) {
        BFG_Rules::install();
        BFG_Rules::maybe_merge_bundled();
        BFG_Gate::deploy();
        update_option( 'bfg_version', BFG_VERSION, false );
    }
} );

register_activation_hook( __FILE__, function () {
    if ( ! function_exists( 'sodium_crypto_secretbox' ) ) {
        deactivate_plugins( plugin_basename( __FILE__ ) );
        wp_die( 'BotFarm Gate needs PHP\'s sodium extension (bundled with PHP 7.2+).' );
    }
    BFG_Rules::install();
    BFG_Rules::maybe_merge_bundled();
    if ( get_option( 'bfg_skip_admins', null ) === null ) {
        add_option( 'bfg_skip_admins', true, '', false );
    }
    BFG_Gate::deploy();
    update_option( 'bfg_version', BFG_VERSION, false );
} );

register_deactivation_hook( __FILE__, function () {
    BFG_Gate::remove();
    wp_clear_scheduled_hook( BFG_Cloudflare::PRUNE_HOOK );
} );
