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

    /** Base64 Ed25519 public key for the rules signing key. Empty = updates disabled. */
    public static function public_key(): string {
        return defined( 'BFG_RULES_PUBKEY' ) ? (string) BFG_RULES_PUBKEY : '';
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
        if ( ! self::verify( $body, (string) wp_remote_retrieve_body( $s ), self::public_key() ) ) {
            return new WP_Error( 'bfg_upd', 'Signature check FAILED. The downloaded rules were rejected and nothing was changed.' );
        }
        $set = json_decode( $body, true );
        if ( ! is_array( $set ) || ! isset( $set['rules'] ) ) {
            return new WP_Error( 'bfg_upd', 'Rule set is not valid JSON.' );
        }
        $preview = BFG_Rules::merge( BFG_Rules::all(), (array) $set['rules'] );
        set_transient( self::PENDING, [ 'version' => (string) ( $set['version'] ?? '' ), 'rules' => $set['rules'] ], HOUR_IN_SECONDS );
        return [ 'version' => (string) ( $set['version'] ?? '' ), 'report' => $preview['report'] ];
    }

    /** Apply the staged set (re-merged against current rules). */
    public static function apply(): bool {
        $p = get_transient( self::PENDING );
        if ( ! is_array( $p ) ) return false;
        $res = BFG_Rules::merge( BFG_Rules::all(), (array) $p['rules'] );
        BFG_Rules::save( $res['rules'] );
        delete_transient( self::PENDING );
        update_option( 'bfg_last_merge', [ 'source' => 'pull', 'version' => $p['version'], 'time' => time(), 'report' => $res['report'] ], false );
        return true;
    }
}
