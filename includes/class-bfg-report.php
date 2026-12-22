<?php
/**
 * Report endpoint and diagnostics.
 *
 * The site's own visitors' browsers report rule matches here. No token is
 * printed in the page (anything in the HTML is readable by any bot), so the
 * endpoint protects itself:
 *   - per-IP rate limit
 *   - one Cloudflare action per IP per rule per UTC day
 *   - hourly cap on Cloudflare list additions (BFG_Cloudflare)
 *   - the IP acted on is always the requester's own
 *
 * @package BotFarmGate
 */

defined( 'ABSPATH' ) || exit;

class BFG_Report {

    const RATE_PER_MIN = 30;
    const DIAG_OPTION  = 'bfg_diag';
    const DIAG_CFG     = 'bfg_diag_cfg';
    const DIAG_KEEP    = 100;
    const DIAG_HOURS   = 24;

    /** Cloudflare's published edge ranges (cloudflare.com/ips, Dec 2026). */
    const CF_RANGES = [
        '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22',
        '141.101.64.0/18', '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20',
        '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13',
        '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
        '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32',
        '2405:8100::/32', '2a06:98c0::/29', '2c0f:f248::/32',
    ];

    public static function init(): void {
        add_action( 'rest_api_init', function () {
            register_rest_route( 'bfg/v1', '/report', [
                'methods'             => 'POST',
                'callback'            => [ __CLASS__, 'handle' ],
                'permission_callback' => '__return_true',
            ] );
        } );
    }

    /**
     * Requester IP. CF-Connecting-IP is trusted only when the direct peer is
     * a Cloudflare edge; otherwise REMOTE_ADDR is used as-is (this also
     * covers servers whose nginx real_ip module already rewrote it).
     */
    public static function client_ip( array $server ): string {
        $remote = (string) ( $server['REMOTE_ADDR'] ?? '' );
        $cf     = (string) ( $server['HTTP_CF_CONNECTING_IP'] ?? '' );
        if ( $cf !== '' && filter_var( $cf, FILTER_VALIDATE_IP ) && self::in_ranges( $remote, self::CF_RANGES ) ) {
            return $cf;
        }
        return filter_var( $remote, FILTER_VALIDATE_IP ) ? $remote : '';
    }

    public static function in_ranges( string $ip, array $ranges ): bool {
        $bin = @inet_pton( $ip );
        if ( false === $bin ) return false;
        foreach ( $ranges as $cidr ) {
            [ $net, $bits ] = explode( '/', $cidr );
            $nbin = @inet_pton( $net );
            if ( false === $nbin || strlen( $nbin ) !== strlen( $bin ) ) continue;
            $bits  = (int) $bits;
            $bytes = intdiv( $bits, 8 );
            if ( substr( $bin, 0, $bytes ) !== substr( $nbin, 0, $bytes ) ) continue;
            $rem = $bits % 8;
            if ( $rem === 0 ) return true;
            $mask = chr( ( 0xff << ( 8 - $rem ) ) & 0xff );
            if ( ( $bin[ $bytes ] & $mask ) === ( $nbin[ $bytes ] & $mask ) ) return true;
        }
        return false;
    }

    public static function handle( WP_REST_Request $req ) {
        if ( defined( 'BFG_DISABLE' ) && BFG_DISABLE ) {
            return new WP_REST_Response( null, 204 );
        }
        $ip = self::client_ip( $_SERVER );
        if ( $ip === '' || ! self::rate_ok( $ip ) ) {
            return new WP_REST_Response( null, 429 );
        }

        $body = json_decode( $req->get_body(), true );
        if ( ! is_array( $body ) ) {
            return new WP_REST_Response( null, 400 );
        }

        if ( isset( $body['d'] ) && is_array( $body['d'] ) ) {
            self::store_diag( $body['d'], $ip );
            return new WP_REST_Response( null, 204 );
        }

        $id   = isset( $body['r'] ) ? (string) $body['r'] : '';
        $rule = $id !== '' ? BFG_Rules::find( $id ) : null;
        if ( ! $rule || $rule['mode'] === 'off' || $rule['scope'] === 'beacon' ) {
            return new WP_REST_Response( null, 204 );
        }

        BFG_Counters::bump( $rule['id'], 'page' );

        if ( $rule['mode'] === 'on' && ! empty( $rule['cf_list'] ) && BFG_Cloudflare::configured() ) {
            $seen = 'bfg_seen_' . md5( $ip . '|' . $rule['id'] . '|' . gmdate( 'Y-m-d' ) );
            if ( ! get_transient( $seen ) ) {
                set_transient( $seen, 1, DAY_IN_SECONDS );
                BFG_Cloudflare::add_ip( $ip, $rule['id'] );
            }
        }
        return new WP_REST_Response( null, 204 );
    }

    private static function rate_ok( string $ip ): bool {
        $key = 'bfg_rl_' . md5( $ip . '|' . gmdate( 'YmdHi' ) );
        $n   = (int) get_transient( $key );
        if ( $n >= self::RATE_PER_MIN ) return false;
        set_transient( $key, $n + 1, 2 * MINUTE_IN_SECONDS );
        return true;
    }

    /* ── Diagnostics ─────────────────────────────────── */

    /** Screen sizes currently sampled ('375x812' …); empty when off or expired. */
    public static function diag_sizes(): array {
        $cfg = get_option( self::DIAG_CFG, [] );
        if ( empty( $cfg['sizes'] ) || (int) ( $cfg['until'] ?? 0 ) < time() ) {
            return [];
        }
        return array_values( (array) $cfg['sizes'] );
    }

    public static function set_diag( array $sizes ): void {
        $clean = [];
        foreach ( $sizes as $s ) {
            $s = strtolower( str_replace( ' ', '', (string) $s ) );
            if ( preg_match( '/^\d{2,5}x\d{2,5}$/', $s ) ) $clean[] = $s;
        }
        update_option( self::DIAG_CFG, [
            'sizes' => array_values( array_unique( $clean ) ),
            'until' => $clean ? time() + self::DIAG_HOURS * HOUR_IN_SECONDS : 0,
        ], false );
    }

    private static function store_diag( array $d, string $ip ): void {
        $size = (int) ( $d['sw'] ?? 0 ) . 'x' . (int) ( $d['sh'] ?? 0 );
        if ( ! in_array( $size, self::diag_sizes(), true ) ) {
            return;
        }
        $clip = function ( $v ) {
            if ( is_bool( $v ) ) return $v ? 'true' : 'false';
            if ( null === $v ) return '';
            return is_scalar( $v ) ? substr( sanitize_text_field( (string) $v ), 0, 300 ) : '';
        };
        $row = [
            'time'   => gmdate( 'Y-m-d H:i:s' ),
            'ip'     => $ip,
            'screen' => $size,
            'hdr_ua' => substr( sanitize_text_field( (string) ( $_SERVER['HTTP_USER_AGENT'] ?? '' ) ), 0, 300 ),
        ];
        foreach ( [ 'ua', 'pf', 'tp', 'wd', 'uad', 'mob', 'dpr', 'lang' ] as $k ) {
            $row[ $k ] = $clip( $d[ $k ] ?? null );
        }
        $list = get_option( self::DIAG_OPTION, [] );
        if ( ! is_array( $list ) ) $list = [];
        array_unshift( $list, $row );
        update_option( self::DIAG_OPTION, array_slice( $list, 0, self::DIAG_KEEP ), false );
    }
}
