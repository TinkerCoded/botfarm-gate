<?php
/**
 * Optional "Check for rule updates": fetches the default rule set from the
 * GitHub repo, verifies its Ed25519 signature against the public key shipped
 * in this release, previews the merge, and applies it only on confirmation.
 *
 * A hijacked repo can change the file but cannot sign it, so every install
 * rejects it. Merging follows BFG_Rules::merge() (additive/corrective only).
 *
 * @package BotFarmGate
 */

defined( 'ABSPATH' ) || exit;

class BFG_Updates {

    const RULES_URL = 'https://raw.githubusercontent.com/TinkerCoded/botfarm-gate/main/rules/default.json';
    const SIG_URL   = 'https://raw.githubusercontent.com/TinkerCoded/botfarm-gate/main/rules/default.json.sig';
    const PENDING   = 'bfg_update_pending';

    /**
     * Maintainer's Ed25519 public key (base64). Verifies pulled rule sets and
     * release packages. A class constant on purpose: nothing defined earlier
     * (wp-config, another plugin) can swap the trusted key.
     */
    const PUBKEY = 'SRlujY2pm3de5AMUOvRnfaFbuBTYjhd8ivwjTNpkrgU=';

    public static function public_key(): string {
        return self::PUBKEY;
    }

    /** True when rule-set version $a is newer than $b (versions are YYYY-MM-DD, optionally -N). */
    public static function set_newer( string $a, string $b ): bool {
        if ( $b === '' ) return $a !== '';
        return version_compare( str_replace( '-', '.', $a ), str_replace( '-', '.', $b ), '>' );
    }

    /** Signature + JSON + not-older checks, shared by fetch() and apply(). */
    private static function check_set( string $body, string $sig ) {
        if ( ! self::verify( $body, $sig, self::public_key() ) ) {
            return new WP_Error( 'bfg_upd', 'Signature check FAILED. The downloaded rules were rejected and nothing was changed.' );
        }
        $set = json_decode( $body, true );
        if ( ! is_array( $set ) || ! isset( $set['rules'] ) || ! is_string( $set['version'] ?? null )
            || ! preg_match( '/^\d{4}-\d{2}-\d{2}(-\d+)?$/', $set['version'] ) ) {
            return new WP_Error( 'bfg_upd', 'Rule set is not valid.' );
        }
        $have = (string) get_option( BFG_Rules::SET_VERSION, '' );
        if ( $have !== '' && self::set_newer( $have, $set['version'] ) ) {
            return new WP_Error( 'bfg_upd', 'The published rule set (' . $set['version'] . ') is older than yours (' . $have . '). Refused; nothing was changed.' );
        }
        return $set;
    }

    public static function available(): bool {
        return self::public_key() !== '' && function_exists( 'sodium_crypto_sign_verify_detached' );
    }

    /** Pure check, used by fetch() and the tests. */
    public static function verify( string $body, string $sig_b64, string $pub_b64 ): bool {
        $sig = base64_decode( trim( $sig_b64 ), true );
        $pub = base64_decode( trim( $pub_b64 ), true );
        if ( false === $sig || false === $pub
            || strlen( $sig ) !== SODIUM_CRYPTO_SIGN_BYTES
            || strlen( $pub ) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES ) {
            return false;
        }
        return sodium_crypto_sign_verify_detached( $sig, $body, $pub );
    }

    /**
     * Fetch, verify and stage. Returns the merge preview or an error.
     *
     * @return array|WP_Error
     */
    public static function fetch() {
        if ( ! self::available() ) {
            return new WP_Error( 'bfg_upd', 'Rule updates are not enabled in this build.' );
        }
        $r = wp_remote_get( self::RULES_URL, [ 'timeout' => 15 ] );
        $s = wp_remote_get( self::SIG_URL, [ 'timeout' => 15 ] );
        if ( is_wp_error( $r ) ) return $r;
        if ( is_wp_error( $s ) ) return $s;
        if ( 200 !== (int) wp_remote_retrieve_response_code( $r ) || 200 !== (int) wp_remote_retrieve_response_code( $s ) ) {
            return new WP_Error( 'bfg_upd', 'Could not download the rule set.' );
        }
        $body = (string) wp_remote_retrieve_body( $r );
        $sig  = (string) wp_remote_retrieve_body( $s );
        $set  = self::check_set( $body, $sig );
        if ( is_wp_error( $set ) ) return $set;
        $preview = BFG_Rules::merge( BFG_Rules::all(), (array) $set['rules'] );
        // Stage the signed bytes, not decoded rules: apply() verifies them again.
        set_transient( self::PENDING, [ 'body' => $body, 'sig' => $sig ], HOUR_IN_SECONDS );
        return [ 'version' => $set['version'], 'report' => $preview['report'] ];
    }

    /** Apply the staged set after re-verifying it (re-merged against current rules). */
    public static function apply(): bool {
        $p = get_transient( self::PENDING );
        delete_transient( self::PENDING );
        if ( ! is_array( $p ) || ! isset( $p['body'], $p['sig'] ) ) return false;
        $set = self::check_set( (string) $p['body'], (string) $p['sig'] );
        if ( is_wp_error( $set ) ) return false;
        $res = BFG_Rules::merge( BFG_Rules::all(), (array) $set['rules'] );
        BFG_Rules::save( $res['rules'] );
        update_option( BFG_Rules::SET_VERSION, $set['version'], false );
        update_option( 'bfg_last_merge', [ 'source' => 'pull', 'version' => $set['version'], 'time' => time(), 'report' => $res['report'] ], false );
        return true;
    }
}
