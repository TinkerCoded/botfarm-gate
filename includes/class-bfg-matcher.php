<?php
/**
 * Rule matching shared by the beacon gate (mu drop-in, no WordPress
 * dependencies) and the admin. The in-page detector carries an equivalent
 * JavaScript matcher (BFG_Detector::script()).
 *
 * @package BotFarmGate
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'BFG_Matcher' ) ) :

class BFG_Matcher {

    const OS_VALUES      = [ 'any', 'desktop', 'windows', 'mac', 'linux', 'android', 'ios' ];
    const BROWSER_VALUES = [ 'chrome', 'crios', 'safari', 'firefox', 'edge' ];

    /**
     * Parse what the rules need from a user-agent string.
     *
     * @return array{os:string, browsers:array<string,int>, ios_major:int}
     */
    public static function ua_info( string $ua ): array {
        $os = 'other';
        if ( preg_match( '/Android/', $ua ) ) {
            $os = 'android';
        } elseif ( preg_match( '/iPhone|iPad|iPod/', $ua ) ) {
            $os = 'ios';
        } elseif ( preg_match( '/Windows NT/', $ua ) ) {
            $os = 'windows';
        } elseif ( preg_match( '/Macintosh/', $ua ) ) {
            $os = 'mac';
        } elseif ( preg_match( '/X11|Linux/', $ua ) ) {
            $os = 'linux';
        }

        $b = [];
        if ( preg_match( '/CriOS\/(\d+)/', $ua, $m ) ) {
            $b['crios'] = (int) $m[1];
        }
        if ( preg_match( '/Edg(?:e|A|iOS)?\/(\d+)/', $ua, $m ) ) {
            $b['edge'] = (int) $m[1];
        }
        if ( preg_match( '/(?:Firefox|FxiOS)\/(\d+)/', $ua, $m ) ) {
            $b['firefox'] = (int) $m[1];
        }
        if ( preg_match( '/Chrome\/(\d+)/', $ua, $m ) ) {
            $b['chrome'] = (int) $m[1];
        }
        if ( ! isset( $b['chrome'] ) && ! isset( $b['crios'] ) && ! isset( $b['firefox'] )
            && preg_match( '/Version\/(\d+).*Safari\//', $ua, $m ) ) {
            $b['safari'] = (int) $m[1];
        }

        $ios = 0;
        if ( $os === 'ios' && preg_match( '/ OS (\d+)_/', $ua, $m ) ) {
            $ios = (int) $m[1];
        }

        return [ 'os' => $os, 'browsers' => $b, 'ios_major' => $ios ];
    }

    /**
     * Does a rule's condition set match?
     *
     * @param array    $cond  Rule conditions.
     * @param array    $info  ua_info() result.
     * @param int      $w     Screen width.
     * @param int      $h     Screen height.
     * @param int|null $touch maxTouchPoints, or null when unknown (beacon side:
     *                        the touch condition is page-only and is skipped).
     */
    public static function matches( array $cond, array $info, int $w, int $h, $touch = null ): bool {
        $screen = isset( $cond['screen'] ) ? (string) $cond['screen'] : '';
        if ( ! preg_match( '/^(\d+)x(\d+)$/', $screen, $m ) ) {
            return false; // Every rule is screen-pinned.
        }
        if ( (int) $m[1] !== $w || (int) $m[2] !== $h ) {
            return false;
        }

        $os = isset( $cond['os'] ) ? (string) $cond['os'] : 'any';
        if ( $os !== 'any' && $os !== '' ) {
            if ( $os === 'desktop' ) {
                if ( ! in_array( $info['os'], [ 'windows', 'mac', 'linux' ], true ) ) return false;
            } elseif ( $info['os'] !== $os ) {
                return false;
            }
        }

        if ( ! empty( $cond['browser'] ) && is_array( $cond['browser'] ) ) {
            $ver = null;
            foreach ( $cond['browser'] as $name ) {
                if ( isset( $info['browsers'][ $name ] ) ) {
                    $ver = $info['browsers'][ $name ];
                    break;
                }
            }
            if ( null === $ver ) return false;
            if ( isset( $cond['min'] ) && $cond['min'] !== '' && $ver < (int) $cond['min'] ) return false;
            if ( isset( $cond['max'] ) && $cond['max'] !== '' && $ver > (int) $cond['max'] ) return false;
        }

        if ( ! empty( $cond['ios_major'] ) && $info['ios_major'] !== (int) $cond['ios_major'] ) {
            return false;
        }

        if ( isset( $cond['touch'] ) && $cond['touch'] === 'none' && null !== $touch && $touch > 0 ) {
            return false;
        }

        return true;
    }

    /**
     * First decision for a beacon: an 'on' match wins over a 'log' match.
     *
     * @param array $rules Compiled beacon rules: [ ['id','mode','cond'], … ].
     * @return array{0:string,1:string}|null [mode, rule id] or null.
     */
    public static function decide( array $rules, string $ua, int $w, int $h, $touch = null ) {
        $info = self::ua_info( $ua );
        $log  = null;
        foreach ( $rules as $r ) {
            if ( ! self::matches( (array) $r['cond'], $info, $w, $h, $touch ) ) continue;
            if ( $r['mode'] === 'on' ) return [ 'on', (string) $r['id'] ];
            if ( $r['mode'] === 'log' && null === $log ) $log = [ 'log', (string) $r['id'] ];
        }
        return $log;
    }
}

endif;
