<?php
/**
 * Optional Cloudflare IP List integration. Does nothing until the site owner
 * enters their own API token, account ID and list ID.
 *
 * @package BotFarmGate
 */

defined( 'ABSPATH' ) || exit;

class BFG_Cloudflare {

    const OPTION     = 'bfg_cf';
    const HOUR_COUNT = 'bfg_cf_hour';
    const PRUNE_HOOK = 'bfg_cf_prune';
    const API        = 'https://api.cloudflare.com/client/v4/accounts/';

    public static function init(): void {
        add_action( self::PRUNE_HOOK, [ __CLASS__, 'prune' ] );
        add_action( 'init', function () {
            if ( self::configured() && ! wp_next_scheduled( self::PRUNE_HOOK ) ) {
                wp_schedule_event( time() + HOUR_IN_SECONDS, 'weekly', self::PRUNE_HOOK );
            }
        } );
    }

    public static function settings(): array {
        $s = get_option( self::OPTION, [] );
        return array_merge( [
            'token'      => '',
            'account'    => '',
            'list'       => '',
            'prune_days' => 7,
            'hourly_cap' => 200,
        ], is_array( $s ) ? $s : [] );
    }

    public static function configured(): bool {
        $s = self::settings();
        return $s['token'] !== '' && $s['account'] !== '' && $s['list'] !== '';
    }

    /* ── Token at rest: sodium secretbox keyed from the site's salts ── */

    private static function key(): string {
        return sodium_crypto_generichash( wp_salt( 'auth' ) . 'bfg-cf', '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES );
    }

    public static function encrypt( string $plain ): string {
        $nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
        return base64_encode( $nonce . sodium_crypto_secretbox( $plain, $nonce, self::key() ) );
    }

    public static function decrypt( string $stored ): string {
        $raw = base64_decode( $stored, true );
        if ( false === $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) return '';
        $out = sodium_crypto_secretbox_open(
            substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ),
            substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ),
            self::key()
        );
        return false === $out ? '' : $out;
    }

    /* ── API ─────────────────────────────────────────── */

    private static function request( string $method, string $path, $body = null ) {
        $s     = self::settings();
        $token = self::decrypt( $s['token'] );
        if ( $token === '' ) return new WP_Error( 'bfg_cf', 'Cloudflare token missing or unreadable.' );
        $args = [
            'method'  => $method,
            'timeout' => 15,
            'headers' => [ 'Authorization' => 'Bearer ' . $token, 'Content-Type' => 'application/json' ],
        ];
        if ( null !== $body ) $args['body'] = wp_json_encode( $body );
        $res = wp_remote_request( self::API . rawurlencode( $s['account'] ) . $path, $args );
        if ( is_wp_error( $res ) ) return $res;
        return [
            'code' => (int) wp_remote_retrieve_response_code( $res ),
            'body' => json_decode( wp_remote_retrieve_body( $res ), true ),
        ];
    }

    /** Add one IP, within the hourly cap. Duplicates are fine. */
    public static function add_ip( string $ip, string $rule ): bool {
        $s    = self::settings();
        $hour = gmdate( 'YmdH' );
        $cnt  = get_option( self::HOUR_COUNT, [] );
        $n    = ( ( $cnt['hour'] ?? '' ) === $hour ) ? (int) $cnt['n'] : 0;
        if ( $n >= (int) $s['hourly_cap'] ) return false;
        update_option( self::HOUR_COUNT, [ 'hour' => $hour, 'n' => $n + 1 ], false );

        $res = self::request( 'POST', '/rules/lists/' . rawurlencode( $s['list'] ) . '/items', [
            [ 'ip' => $ip, 'comment' => 'bfg-' . $rule . '-' . gmdate( 'Y-m-d' ) ],
        ] );
        return ! is_wp_error( $res ) && $res['code'] < 400;
    }

    /** Remove list entries older than prune_days. */
    public static function prune(): int {
        if ( ! self::configured() ) return 0;
        $s      = self::settings();
        $cutoff = gmdate( 'Y-m-d\TH:i:s\Z', time() - (int) $s['prune_days'] * DAY_IN_SECONDS );
        $stale  = [];
        $cursor = '';
        do {
            $path = '/rules/lists/' . rawurlencode( $s['list'] ) . '/items?per_page=500' . ( $cursor ? '&cursor=' . rawurlencode( $cursor ) : '' );
            $res  = self::request( 'GET', $path );
            if ( is_wp_error( $res ) || empty( $res['body']['result'] ) ) break;
            foreach ( $res['body']['result'] as $item ) {
                // The list is meant to be dedicated to BFG (the admin says so),
                // so every entry past the cutoff goes, including ones added
                // before BFG (e.g. the px1280 shim's "px1280-" entries).
                if ( ! empty( $item['created_on'] ) && $item['created_on'] < $cutoff ) {
                    $stale[] = [ 'id' => $item['id'] ];
                }
            }
            $cursor = $res['body']['result_info']['cursors']['after'] ?? '';
        } while ( $cursor );

        $n = 0;
        foreach ( array_chunk( $stale, 500 ) as $batch ) {
            $res = self::request( 'DELETE', '/rules/lists/' . rawurlencode( $s['list'] ) . '/items', [ 'items' => $batch ] );
            if ( ! is_wp_error( $res ) && $res['code'] < 400 ) $n += count( $batch );
        }
        update_option( 'bfg_cf_last_prune', [ 'time' => time(), 'removed' => $n ], false );
        return $n;
    }

    /** Verify access and report list size. @return array|WP_Error */
    public static function test() {
        $s   = self::settings();
        $res = self::request( 'GET', '/rules/lists/' . rawurlencode( $s['list'] ) );
        if ( is_wp_error( $res ) ) return $res;
        if ( $res['code'] >= 400 || empty( $res['body']['success'] ) ) {
            $msg = $res['body']['errors'][0]['message'] ?? ( 'HTTP ' . $res['code'] );
            return new WP_Error( 'bfg_cf', $msg );
        }
        $r = $res['body']['result'];
        return [ 'name' => (string) ( $r['name'] ?? '' ), 'items' => (int) ( $r['num_items'] ?? 0 ), 'kind' => (string) ( $r['kind'] ?? '' ) ];
    }
}
