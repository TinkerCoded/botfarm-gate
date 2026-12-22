<?php
/**
 * Per-rule daily counters, kept in one non-autoloaded option (not transients:
 * those live in the object cache and vanish on every cache purge).
 *
 * @package BotFarmGate
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'BFG_Counters' ) ) :

class BFG_Counters {

    const OPTION    = 'bfg_counts';
    const KEEP_DAYS = 8;

    /**
     * @param string $rule Rule id.
     * @param string $kind 'page' (in-page match) or 'beacon' (dropped/logged beacon).
     */
    public static function bump( string $rule, string $kind ): void {
        $day  = gmdate( 'Y-m-d' );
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

    /** @return array<string,array<string,int>> rule => [page=>n, beacon=>n] for one UTC day. */
    public static function day( string $day = '' ): array {
        $day  = $day ?: gmdate( 'Y-m-d' );
        $data = get_option( self::OPTION, [] );
        $out  = [];
        foreach ( (array) ( $data[ $day ] ?? [] ) as $key => $n ) {
            [ $rule, $kind ] = array_pad( explode( '|', $key, 2 ), 2, 'page' );
            $out[ $rule ][ $kind ] = (int) $n;
        }
        return $out;
    }

    /** @return array<string,array<string,int>> Summed over the kept days. */
    public static function week(): array {
        $data = get_option( self::OPTION, [] );
        $out  = [];
        foreach ( (array) $data as $day => $rows ) {
            foreach ( (array) $rows as $key => $n ) {
                [ $rule, $kind ] = array_pad( explode( '|', $key, 2 ), 2, 'page' );
                $out[ $rule ][ $kind ] = (int) ( $out[ $rule ][ $kind ] ?? 0 ) + (int) $n;
            }
        }
        return $out;
    }
}

endif;
