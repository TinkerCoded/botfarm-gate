<?php
/**
 * Rule storage, validation, compilation and update merging.
 *
 * Update policy (releases and the signed pull alike) is additive/corrective:
 *   - new rule id                       → added in 'log' mode
 *   - default rule, not owner-modified  → conditions corrected, owner's mode kept
 *   - default rule, owner-modified      → untouched, update parked as 'pending'
 *   - custom rule                       → never touched
 *   - default rule gone upstream        → flagged 'retired', never deleted
 * Nothing is ever deleted or switched on by an update.
 *
 * @package BotFarmGate
 */

defined( 'ABSPATH' ) || exit;

class BFG_Rules {

    const OPTION       = 'bfg_rules';
    const SET_VERSION  = 'bfg_rules_set_version';
    const MODES        = [ 'on', 'log', 'off' ];
    const SCOPES       = [ 'page', 'beacon', 'both' ];
    const RULE_FIELDS  = [ 'label', 'scope', 'cf_list', 'cond' ];

    /** @return array<int,array> */
    public static function all(): array {
        $r = get_option( self::OPTION, [] );
        return is_array( $r ) ? array_values( $r ) : [];
    }

    public static function save( array $rules ): void {
        update_option( self::OPTION, array_values( $rules ), false );
        if ( class_exists( 'BFG_Gate' ) ) {
            BFG_Gate::write_config();
        }
    }

    public static function find( string $id ) {
        foreach ( self::all() as $r ) {
            if ( $r['id'] === $id ) return $r;
        }
        return null;
    }

    /** Bundled rule set shipped with this release. */
    public static function bundled(): array {
        $raw = @file_get_contents( BFG_DIR . 'rules/default.json' ); // phpcs:ignore
        $set = json_decode( (string) $raw, true );
        return is_array( $set ) ? $set : [ 'version' => '', 'rules' => [] ];
    }

    /**
     * Normalise and validate one rule. Returns null when invalid.
     */
    public static function sanitize( array $in ) {
        $id = strtolower( preg_replace( '/[^a-z0-9_-]/i', '', (string) ( $in['id'] ?? '' ) ) );
        if ( $id === '' || strlen( $id ) > 64 ) return null;

        $c      = (array) ( $in['cond'] ?? [] );
        $screen = strtolower( str_replace( [ ' ', '×' ], [ '', 'x' ], (string) ( $c['screen'] ?? '' ) ) );
        if ( ! preg_match( '/^(\d{2,5})x(\d{2,5})$/', $screen ) ) return null;

        $cond = [ 'screen' => $screen ];
        $os   = (string) ( $c['os'] ?? 'any' );
        if ( $os !== 'any' && in_array( $os, BFG_Matcher::OS_VALUES, true ) ) {
            $cond['os'] = $os;
        }
        $browsers = array_values( array_intersect( (array) ( $c['browser'] ?? [] ), BFG_Matcher::BROWSER_VALUES ) );
        if ( $browsers ) {
            $cond['browser'] = $browsers;
            foreach ( [ 'min', 'max' ] as $k ) {
                if ( isset( $c[ $k ] ) && $c[ $k ] !== '' && is_numeric( $c[ $k ] ) ) {
                    $cond[ $k ] = max( 0, (int) $c[ $k ] );
                }
            }
        }
        if ( ! empty( $c['ios_major'] ) && is_numeric( $c['ios_major'] ) ) {
            $cond['ios_major'] = (int) $c['ios_major'];
        }
        if ( ( $c['touch'] ?? '' ) === 'none' ) {
            $cond['touch'] = 'none';
        }

        $mode  = in_array( $in['mode'] ?? '', self::MODES, true ) ? $in['mode'] : 'log';
        $scope = in_array( $in['scope'] ?? '', self::SCOPES, true ) ? $in['scope'] : 'page';

        $rule = [
            'id'       => $id,
            'label'    => substr( sanitize_text_field( (string) ( $in['label'] ?? $id ) ), 0, 140 ),
            'mode'     => $mode,
            'scope'    => $scope,
            'cf_list'  => ! empty( $in['cf_list'] ),
            'cond'     => $cond,
            'source'   => ( ( $in['source'] ?? '' ) === 'default' ) ? 'default' : 'custom',
            'modified' => ! empty( $in['modified'] ),
        ];
        if ( ! empty( $in['retired'] ) ) $rule['retired'] = true;
        if ( ! empty( $in['pending'] ) && is_array( $in['pending'] ) ) $rule['pending'] = $in['pending'];
        return $rule;
    }

    /** First install: bundled rules with their shipped modes. */
    public static function install(): void {
        if ( get_option( self::OPTION, null ) !== null ) {
            return;
        }
        $set   = self::bundled();
        $rules = [];
        foreach ( (array) $set['rules'] as $r ) {
            $r['source'] = 'default';
            $s = self::sanitize( $r );
            if ( $s ) $rules[] = $s;
        }
        update_option( self::OPTION, $rules, false );
        update_option( self::SET_VERSION, (string) ( $set['version'] ?? '' ), false );
    }

    /**
     * Merge an incoming default set into a site's rules (pure — no I/O).
     *
     * @return array{rules:array, report:array}
     */
    public static function merge( array $existing, array $incoming ): array {
        $report = [ 'added' => [], 'corrected' => [], 'pending' => [], 'retired' => [] ];
        $by_id  = [];
        foreach ( $existing as $i => $r ) $by_id[ $r['id'] ] = $i;

        $incoming_ids = [];
        foreach ( $incoming as $raw ) {
            $raw['source'] = 'default';
            $new = self::sanitize( $raw );
            if ( ! $new ) continue;
            $incoming_ids[ $new['id'] ] = true;

            if ( ! isset( $by_id[ $new['id'] ] ) ) {
                $new['mode']     = 'log';
                $new['modified'] = false;
                $existing[]      = $new;
                $report['added'][] = $new['id'];
                continue;
            }

            $i   = $by_id[ $new['id'] ];
            $cur = $existing[ $i ];
            if ( $cur['source'] !== 'default' ) {
                continue; // A custom rule that happens to share an id: never touched.
            }
            unset( $existing[ $i ]['retired'] );

            if ( self::same_definition( $cur, $new ) ) {
                unset( $existing[ $i ]['pending'] );
                continue;
            }
            if ( empty( $cur['modified'] ) ) {
                foreach ( self::RULE_FIELDS as $f ) $existing[ $i ][ $f ] = $new[ $f ];
                unset( $existing[ $i ]['pending'] );
                $report['corrected'][] = $new['id'];
            } else {
                $existing[ $i ]['pending'] = array_intersect_key( $new, array_flip( self::RULE_FIELDS ) );
                $report['pending'][]       = $new['id'];
            }
        }

        foreach ( $existing as $i => $r ) {
            if ( $r['source'] === 'default' && ! isset( $incoming_ids[ $r['id'] ] ) && empty( $r['retired'] ) ) {
                $existing[ $i ]['retired'] = true;
                $report['retired'][]       = $r['id'];
            }
        }
        return [ 'rules' => array_values( $existing ), 'report' => $report ];
    }

    private static function same_definition( array $a, array $b ): bool {
        foreach ( self::RULE_FIELDS as $f ) {
            if ( wp_json_encode( $a[ $f ] ?? null ) !== wp_json_encode( $b[ $f ] ?? null ) ) return false;
        }
        return true;
    }

    /** Merge the bundled set after a plugin update (idempotent). */
    public static function maybe_merge_bundled(): void {
        $set = self::bundled();
        $ver = (string) ( $set['version'] ?? '' );
        if ( $ver === '' || ! BFG_Updates::set_newer( $ver, (string) get_option( self::SET_VERSION, '' ) ) ) {
            return; // Same or older than what this site already has (e.g. a newer pulled set).
        }
        $res = self::merge( self::all(), (array) $set['rules'] );
        self::save( $res['rules'] );
        update_option( self::SET_VERSION, $ver, false );
        update_option( 'bfg_last_merge', [ 'source' => 'release', 'version' => $ver, 'time' => time(), 'report' => $res['report'] ], false );
    }

    /** Apply a parked upstream update to an owner-modified rule. */
    public static function apply_pending( string $id ): bool {
        $rules = self::all();
        foreach ( $rules as $i => $r ) {
            if ( $r['id'] === $id && ! empty( $r['pending'] ) ) {
                foreach ( self::RULE_FIELDS as $f ) {
                    if ( array_key_exists( $f, $r['pending'] ) ) $rules[ $i ][ $f ] = $r['pending'][ $f ];
                }
                unset( $rules[ $i ]['pending'] );
                $rules[ $i ]['modified'] = false;
                self::save( $rules );
                return true;
            }
        }
        return false;
    }

    /** Rules the in-page detector evaluates (on/log, page or both). */
    public static function page_rules(): array {
        $out = [];
        foreach ( self::all() as $r ) {
            if ( $r['mode'] === 'off' || $r['scope'] === 'beacon' ) continue;
            $out[] = [ 'i' => $r['id'], 'm' => $r['mode'], 'c' => $r['cond'] ];
        }
        return $out;
    }

    /** Rules the beacon gate evaluates (on/log, beacon or both). */
    public static function beacon_rules(): array {
        $out = [];
        foreach ( self::all() as $r ) {
            if ( $r['mode'] === 'off' || $r['scope'] === 'page' ) continue;
            $out[] = [ 'id' => $r['id'], 'mode' => $r['mode'], 'cond' => $r['cond'] ];
        }
        return $out;
    }

    /** Export shape (portable between sites). */
    public static function export(): array {
        $rules = array_map( function ( $r ) {
            unset( $r['pending'], $r['retired'] );
            return $r;
        }, self::all() );
        return [ 'format' => 1, 'exported' => gmdate( 'c' ), 'rules' => $rules ];
    }

    /**
     * Import: adds new ids, replaces custom rules with the same id, never
     * changes default rules except through the update merge.
     *
     * @return int Rules added or replaced.
     */
    public static function import( array $set ): int {
        $rules = self::all();
        $by_id = [];
        foreach ( $rules as $i => $r ) $by_id[ $r['id'] ] = $i;
        $n = 0;
        foreach ( (array) ( $set['rules'] ?? [] ) as $raw ) {
            $raw['source'] = 'custom';
            $r = self::sanitize( $raw );
            if ( ! $r ) continue;
            if ( isset( $by_id[ $r['id'] ] ) ) {
                if ( $rules[ $by_id[ $r['id'] ] ]['source'] === 'default' ) continue;
                $rules[ $by_id[ $r['id'] ] ] = $r;
            } else {
                $rules[] = $r;
            }
            $n++;
        }
        self::save( $rules );
        return $n;
    }
}
