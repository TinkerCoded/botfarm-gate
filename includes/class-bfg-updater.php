<?php
/**
 * Plugin updates from GitHub releases, through WordPress's own updater.
 *
 * The plugin header carries `Update URI: https://github.com/TinkerCoded/botfarm-gate`,
 * so WordPress never asks wordpress.org about it (and a same-named plugin there
 * can never overwrite it) and instead fires `update_plugins_github.com`.
 *
 * Packages are verified before install. Every release carries `<zip>.vsig`:
 * an Ed25519 signature, by the maintainer's key, over the release's version
 * AND the zip's SHA-256. So a zip can't be swapped, and an older signed zip
 * can't be renamed and re-served as a newer version (rollback). Missing or
 * wrong signature, or a version not newer than the installed one = refused.
 * (`<zip>.sig`, a plain signature, is still attached for installs on 1.0.4
 * and older.)
 *
 * @package BotFarmGate
 */

defined( 'ABSPATH' ) || exit;

class BFG_Updater {

    const REPO      = 'TinkerCoded/botfarm-gate';
    const API       = 'https://api.github.com/repos/TinkerCoded/botfarm-gate/releases/latest';
    const DL_PREFIX = 'https://github.com/TinkerCoded/botfarm-gate/releases/download/';
    const CACHE     = 'bfg_release';
    const SLUG      = 'botfarm-gate';

    public static function init(): void {
        add_filter( 'update_plugins_github.com', [ __CLASS__, 'offer_update' ], 10, 3 );
        // Last on purpose: some plugins return false here for every plugin but their own.
        add_filter( 'plugins_api', [ __CLASS__, 'details' ], PHP_INT_MAX, 3 );
        add_filter( 'upgrader_pre_download', [ __CLASS__, 'verified_download' ], 10, 3 );
        add_action( 'load-update-core.php', function () {
            if ( ! empty( $_GET['force-check'] ) ) delete_site_transient( self::CACHE ); // phpcs:ignore
        } );
    }

    public static function basename(): string {
        return plugin_basename( BFG_DIR . 'botfarm-gate.php' );
    }

    /**
     * Latest release: version, zip + sig URLs, notes. Cached 12 h (1 h after a failure).
     *
     * @return array|null
     */
    public static function release() {
        $c = get_site_transient( self::CACHE );
        if ( is_array( $c ) ) {
            return $c['ok'] ? $c['data'] : null;
        }
        $res  = wp_remote_get( self::API, [
            'timeout' => 10,
            'headers' => [ 'Accept' => 'application/vnd.github+json' ],
        ] );
        $data = null;
        if ( ! is_wp_error( $res ) && 200 === (int) wp_remote_retrieve_response_code( $res ) ) {
            $data = self::parse_release( json_decode( wp_remote_retrieve_body( $res ), true ) );
        }
        set_site_transient( self::CACHE, [ 'ok' => (bool) $data, 'data' => $data ], $data ? 12 * HOUR_IN_SECONDS : HOUR_IN_SECONDS );
        return $data;
    }

    /** Pure: GitHub release JSON → what we need, or null when unusable. */
    public static function parse_release( $j ) {
        if ( ! is_array( $j ) || ! empty( $j['draft'] ) || ! empty( $j['prerelease'] ) ) return null;
        $ver = ltrim( (string) ( $j['tag_name'] ?? '' ), 'vV' );
        if ( ! preg_match( '/^\d+\.\d+\.\d+$/', $ver ) ) return null;
        $zip_name = 'botfarm-gate-v' . $ver . '.zip';
        $zip = $sig = $vsig = '';
        foreach ( (array) ( $j['assets'] ?? [] ) as $a ) {
            $u = (string) ( $a['browser_download_url'] ?? '' );
            if ( strpos( $u, self::DL_PREFIX ) !== 0 ) continue;
            if ( ( $a['name'] ?? '' ) === $zip_name ) $zip = $u;
            if ( ( $a['name'] ?? '' ) === $zip_name . '.sig' ) $sig = $u;
            if ( ( $a['name'] ?? '' ) === $zip_name . '.vsig' ) $vsig = $u;
        }
        if ( $zip === '' || $vsig === '' || $zip !== self::package_url( $ver ) ) return null; // Unsigned releases are never offered.
        return [
            'version'   => $ver,
            'zip'       => $zip,
            'sig'       => $sig,
            'vsig'      => $vsig,
            'notes'     => (string) ( $j['body'] ?? '' ),
            'url'       => (string) ( $j['html_url'] ?? 'https://github.com/' . self::REPO ),
            'published' => (string) ( $j['published_at'] ?? '' ),
        ];
    }

    public static function offer_update( $update, $plugin_data, $plugin_file ) {
        if ( $plugin_file !== self::basename() ) return $update;
        $r = self::release();
        if ( ! $r || version_compare( $r['version'], BFG_VERSION, '<=' ) ) return $update;
        return [
            'id'           => 'https://github.com/' . self::REPO,
            'slug'         => self::SLUG,
            'version'      => $r['version'],
            'url'          => $r['url'],
            'package'      => $r['zip'],
            'requires_php' => '7.4',
            'requires'     => '6.3',
        ];
    }

    /** "View details" popup, from the GitHub release instead of wordpress.org. */
    public static function details( $result, $action, $args ) {
        if ( $action !== 'plugin_information' || ( $args->slug ?? '' ) !== self::SLUG ) return $result;
        $r = self::release();
        return (object) [
            'name'          => 'BotFarm Gate',
            'slug'          => self::SLUG,
            'version'       => $r['version'] ?? BFG_VERSION,
            'author'        => '<a href="https://tinkercoded.com">TinkerCoded</a>',
            'homepage'      => 'https://github.com/' . self::REPO,
            'requires'      => '6.3',
            'requires_php'  => '7.4',
            'last_updated'  => $r['published'] ?? '',
            'download_link' => $r['zip'] ?? '',
            'sections'      => [
                'description' => '<p>Stops bot-farm traffic from poisoning engagement signals, ad quality and analytics. Full documentation: <a href="https://github.com/' . self::REPO . '">github.com/' . self::REPO . '</a>.</p>',
                'changelog'   => $r ? '<h4>' . esc_html( $r['version'] ) . '</h4>' . wpautop( esc_html( $r['notes'] ) ) : '<p>Release notes unavailable.</p>',
            ],
        ];
    }

    /**
     * Download our package ourselves and verify its signature before
     * WordPress unpacks it. Other packages pass through untouched.
     */
    public static function verified_download( $reply, $package, $upgrader = null ) {
        if ( false !== $reply || ! is_string( $package ) || strpos( $package, self::DL_PREFIX ) !== 0 ) {
            return $reply;
        }
        $ver = self::package_version( $package );
        if ( null === $ver || version_compare( $ver, BFG_VERSION, '<=' ) ) {
            return new WP_Error( 'bfg_bad_package', 'BotFarm Gate update refused: the package is not a newer BotFarm Gate release. Nothing was changed.' );
        }
        if ( ! function_exists( 'download_url' ) ) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
        }
        $file = download_url( $package, 300 );
        if ( is_wp_error( $file ) ) return $file;

        $sig = wp_remote_get( $package . '.vsig', [ 'timeout' => 15 ] );
        $ok  = ! is_wp_error( $sig )
            && 200 === (int) wp_remote_retrieve_response_code( $sig )
            && self::verify_release( $file, $ver, (string) wp_remote_retrieve_body( $sig ), BFG_Updates::public_key() );

        if ( ! $ok ) {
            @unlink( $file ); // phpcs:ignore
            return new WP_Error( 'bfg_bad_signature', 'BotFarm Gate update refused: the package signature is missing or invalid. Nothing was changed.' );
        }
        return $file;
    }

    /** Exact download URL for a version; anything else is not ours. */
    public static function package_url( string $ver ): string {
        return self::DL_PREFIX . 'v' . $ver . '/botfarm-gate-v' . $ver . '.zip';
    }

    /** Version from a package URL, or null if the URL isn't exactly a release zip. */
    public static function package_version( string $url ) {
        if ( ! preg_match( '#/v(\d+\.\d+\.\d+)/botfarm-gate-v(\d+\.\d+\.\d+)\.zip$#', $url, $m ) || $m[1] !== $m[2] ) {
            return null;
        }
        return $url === self::package_url( $m[1] ) ? $m[1] : null;
    }

    /** The exact bytes a release signature (.vsig) covers. */
    public static function release_message( string $ver, string $sha256_hex ): string {
        return "botfarm-gate release v{$ver} sha256:{$sha256_hex}";
    }

    /** Pure check: the signature covers this version and this file's hash. */
    public static function verify_release( string $path, string $ver, string $sig_b64, string $pub_b64 ): bool {
        if ( $pub_b64 === '' || ! is_readable( $path ) ) return false;
        return BFG_Updates::verify( self::release_message( $ver, (string) hash_file( 'sha256', $path ) ), $sig_b64, $pub_b64 );
    }

    /** Plain file signature (the .sig format), kept for tests and tooling. */
    public static function verify_file( string $path, string $sig_b64, string $pub_b64 ): bool {
        if ( $pub_b64 === '' || ! is_readable( $path ) ) return false;
        return BFG_Updates::verify( (string) file_get_contents( $path ), $sig_b64, $pub_b64 );
    }
}
