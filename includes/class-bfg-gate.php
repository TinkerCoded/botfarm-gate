<?php
/**
 * Deploys the beacon-gate must-use drop-in and its config sidecar.
 *
 * @package BotFarmGate
 */

defined( 'ABSPATH' ) || exit;

class BFG_Gate {

    const OPTION   = 'bfg_gate';
    const DROPIN   = 'bfg-gate.php';
    const CFG_DIR  = 'bfg-gate';

    public static function init(): void {
        add_action( 'admin_init', [ __CLASS__, 'maybe_redeploy' ] );
    }

    public static function settings(): array {
        $s = get_option( self::OPTION, [] );
        return array_merge( [
            'tsfr'    => true,
            'generic' => [ 'enabled' => false, 'path' => '', 'w_field' => 'screenWidth', 'h_field' => 'screenHeight' ],
        ], is_array( $s ) ? $s : [] );
    }

    private static function dropin_path(): string {
        return ( defined( 'WPMU_PLUGIN_DIR' ) ? WPMU_PLUGIN_DIR : WP_CONTENT_DIR . '/mu-plugins' ) . '/' . self::DROPIN;
    }

    private static function cfg_path(): string {
        return WP_CONTENT_DIR . '/' . self::CFG_DIR . '/config.php';
    }

    /** First line stops PHP if the file is requested over the web; JSON follows. */
    const CFG_GUARD = "<?php exit; ?>\n";

    /** True when Tinker Stats for Rybbit with the 1.6.0 hook is active. */
    public static function tsfr_hook_available(): bool {
        return defined( 'TINKER_STATS_VERSION' ) && version_compare( TINKER_STATS_VERSION, '1.6.0', '>=' );
    }

    public static function write_config(): bool {
        $s   = self::settings();
        $dir = dirname( self::cfg_path() );
        if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) return false;
        if ( ! file_exists( $dir . '/index.php' ) ) {
            @file_put_contents( $dir . '/index.php', "<?php // Silence is golden.\n" ); // phpcs:ignore
        }
        $cfg = [
            'plugin_dir' => BFG_DIR,
            'tsfr'       => (bool) $s['tsfr'],
            'generic'    => $s['generic'],
            'rules'      => BFG_Rules::beacon_rules(),
        ];
        @unlink( $dir . '/config.json' ); // phpcs:ignore -- pre-1.0.5 location, was web-readable.
        return false !== @file_put_contents( self::cfg_path(), self::CFG_GUARD . wp_json_encode( $cfg ), LOCK_EX ); // phpcs:ignore
    }

    public static function deploy(): bool {
        $target = self::dropin_path();
        $dir    = dirname( $target );
        if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) return false;
        $ok = @copy( BFG_DIR . 'mu/bfg-gate-template.php', $target ); // phpcs:ignore
        self::write_config();
        return (bool) $ok;
    }

    public static function maybe_redeploy(): void {
        $target = self::dropin_path();
        $src    = BFG_DIR . 'mu/bfg-gate-template.php';
        if ( ! file_exists( $target ) || md5_file( $target ) !== md5_file( $src ) ) {
            self::deploy();
        } elseif ( ! file_exists( self::cfg_path() ) ) {
            self::write_config();
        }
    }

    public static function status(): array {
        return [
            'dropin' => file_exists( self::dropin_path() ),
            'config' => file_exists( self::cfg_path() ),
            'path'   => self::dropin_path(),
        ];
    }

    public static function remove(): void {
        @unlink( self::dropin_path() ); // phpcs:ignore
        @unlink( self::cfg_path() ); // phpcs:ignore
        @unlink( dirname( self::cfg_path() ) . '/index.php' ); // phpcs:ignore
        @rmdir( dirname( self::cfg_path() ) ); // phpcs:ignore
    }
}
