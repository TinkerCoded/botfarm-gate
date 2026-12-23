<?php
/**
 * Per-rule daily counters, kept in one non-autoloaded option (not transients:
 * those live in the object cache and vanish on every cache purge). Days follow
 * the site's timezone (Settings → General).
 *
 * @package BotFarmGate
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'BFG_Counters' ) ) :

class BFG_Counters {

    const OPTION    = 'bfg_counts';
    const KEEP_DAYS = 8;
    const WEEK_DAYS = 7;

    /** Site-timezone date, today or N days back. Safe at must-use plugin load. */
    private static function date( int $days_ago = 0 ): string {
        return current_datetime()->modify( '-' . $days_ago . ' days' )->format( 'Y-m-d' );
    }

    /**
     * @param string $rule Rule id.
     * @param string $kind 'page' (in-page match) or 'beacon' (dropped/logged beacon).
     */
    public static function bump( string $rule, string $kind ): void {
        $day  = self::date();
        $data = get_option( self::OPTION, [] );
        if ( ! is_array( $data ) ) {
            $data = [];
        }
        $key = $rule . '|' . $kind;
        $data[ $day ][ $key ] = (int) ( $data[ $day ][ $key ] ?? 0 ) + 1;

        if ( count( $data ) > self::KEEP_DAYS ) {
            ksort( $data );
            $data = array_slice( $data, -self::KEEP_DAYS, null, true );
        }
        update_option( self::OPTION, $data, false );
    }

    /** @return array<string,array<string,int>> rule => [page=>n, beacon=>n] for one site day. */
    public static function day( string $day = '' ): array {
        $day  = $day ?: self::date();
        $data = get_option( self::OPTION, [] );
        $out  = [];
        foreach ( (array) ( $data[ $day ] ?? [] ) as $key => $n ) {
            [ $rule, $kind ] = array_pad( explode( '|', $key, 2 ), 2, 'page' );
            $out[ $rule ][ $kind ] = (int) $n;
        }
        return $out;
    }

    /** @return array<string,array<string,int>> Summed over the last 7 site days, today included. */
    public static function week(): array {
        $data = get_option( self::OPTION, [] );
        $from = self::date( self::WEEK_DAYS - 1 );
        $to   = self::date();
        $out  = [];
        foreach ( (array) $data as $day => $rows ) {
            if ( $day < $from || $day > $to ) {
                continue;
            }
            foreach ( (array) $rows as $key => $n ) {
                [ $rule, $kind ] = array_pad( explode( '|', $key, 2 ), 2, 'page' );
                $out[ $rule ][ $kind ] = (int) ( $out[ $rule ][ $kind ] ?? 0 ) + (int) $n;
            }
        }
        return $out;
    }
}

endif;
