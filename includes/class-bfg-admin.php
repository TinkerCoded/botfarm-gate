<?php
/**
 * Admin: Settings → BotFarm Gate, plus the admin-bar counter.
 *
 * @package BotFarmGate
 */

defined( 'ABSPATH' ) || exit;

class BFG_Admin {

    const SLUG = 'botfarm-gate';

    public static function init(): void {
        add_action( 'admin_menu', [ __CLASS__, 'menu' ] );
        add_action( 'admin_bar_menu', [ __CLASS__, 'admin_bar' ], 999 );
        foreach ( [ 'save_rule', 'delete_rule', 'set_mode', 'apply_pending', 'export', 'import',
                    'save_gate', 'save_cf', 'test_cf', 'prune_cf', 'save_diag', 'clear_diag',
                    'check_updates', 'apply_updates', 'save_general' ] as $a ) {
            add_action( 'admin_post_bfg_' . $a, [ __CLASS__, 'post_' . $a ] );
        }
    }

    public static function menu(): void {
        add_options_page( 'BotFarm Gate', 'BotFarm Gate', 'manage_options', self::SLUG, [ __CLASS__, 'page' ] );
    }

    private static function url( string $tab = 'rules', array $args = [] ): string {
        return add_query_arg( array_merge( [ 'page' => self::SLUG, 'tab' => $tab ], $args ), admin_url( 'options-general.php' ) );
    }

    private static function guard( string $action ): void {
        if ( ! current_user_can( 'manage_options' ) ) wp_die( 'Not allowed.' );
        check_admin_referer( 'bfg_' . $action );
    }

    private static function back( string $tab, string $msg, bool $error = false ): void {
        wp_safe_redirect( self::url( $tab, [ 'bfg_msg' => rawurlencode( $msg ), 'bfg_err' => $error ? 1 : 0 ] ) );
        exit;
    }

    private static function form_open( string $action ): void {
        echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
        echo '<input type="hidden" name="action" value="bfg_' . esc_attr( $action ) . '">';
        wp_nonce_field( 'bfg_' . $action );
    }

    /* ── Page ────────────────────────────────────────── */

    public static function page(): void {
        if ( ! current_user_can( 'manage_options' ) ) return;
        $tab  = sanitize_key( $_GET['tab'] ?? 'rules' ); // phpcs:ignore
        $tabs = [ 'rules' => 'Rules', 'gate' => 'Beacon Gate', 'cloudflare' => 'Cloudflare', 'diagnostics' => 'Diagnostics', 'updates' => 'Rule Updates' ];
        echo '<div class="wrap"><h1>BotFarm Gate <small style="font-size:13px;color:#646970">v' . esc_html( BFG_VERSION ) . '</small></h1>';
        if ( defined( 'BFG_DISABLE' ) && BFG_DISABLE ) {
            echo '<div class="notice notice-warning"><p><strong>BFG_DISABLE</strong> is set in wp-config.php: detection, the beacon gate and Cloudflare are all bypassed.</p></div>';
        }
        if ( isset( $_GET['bfg_msg'] ) ) { // phpcs:ignore
            $cls = ! empty( $_GET['bfg_err'] ) ? 'notice-error' : 'notice-success'; // phpcs:ignore
            echo '<div class="notice ' . esc_attr( $cls ) . ' is-dismissible"><p>' . esc_html( wp_unslash( rawurldecode( (string) $_GET['bfg_msg'] ) ) ) . '</p></div>'; // phpcs:ignore
        }
        echo '<nav class="nav-tab-wrapper">';
        foreach ( $tabs as $k => $label ) {
            echo '<a class="nav-tab' . ( $tab === $k ? ' nav-tab-active' : '' ) . '" href="' . esc_url( self::url( $k ) ) . '">' . esc_html( $label ) . '</a>';
        }
        echo '</nav><div style="margin-top:16px">';
        $fn = 'tab_' . ( isset( $tabs[ $tab ] ) ? $tab : 'rules' );
        self::$fn();
        echo '</div></div>';
    }

    /* ── Rules tab ───────────────────────────────────── */

    private static function describe( array $c ): string {
        $p = [ $c['screen'] ];
        if ( ! empty( $c['os'] ) ) $p[] = 'OS: ' . $c['os'];
        if ( ! empty( $c['browser'] ) ) {
            $b = implode( '/', $c['browser'] );
            if ( isset( $c['min'] ) || isset( $c['max'] ) ) $b .= ' ' . ( $c['min'] ?? '0' ) . '–' . ( $c['max'] ?? '∞' );
            $p[] = $b;
        }
        if ( ! empty( $c['ios_major'] ) ) $p[] = 'iOS ' . $c['ios_major'];
        if ( ( $c['touch'] ?? '' ) === 'none' ) $p[] = 'no touch';
        return implode( ' · ', $p );
    }

    private static function tab_rules(): void {
        $today = BFG_Counters::day();
        $week  = BFG_Counters::week();
        $last  = get_option( 'bfg_last_merge' );
        if ( is_array( $last ) && ( time() - (int) $last['time'] ) < 7 * DAY_IN_SECONDS ) {
            $r = $last['report'];
            echo '<div class="notice notice-info inline"><p>Rule set ' . esc_html( $last['version'] ) . ' merged (' . esc_html( $last['source'] ) . '): '
                . (int) count( $r['added'] ) . ' added in log mode, ' . (int) count( $r['corrected'] ) . ' corrected, '
                . (int) count( $r['pending'] ) . ' waiting on your edits, ' . (int) count( $r['retired'] ) . ' retired upstream.</p></div>';
        }
        self::form_open( 'save_general' );
        echo '<p><label><input type="checkbox" name="skip_admins" value="1" ' . checked( get_option( 'bfg_skip_admins', true ), true, false ) . '> Skip detection for administrators</label> ';
        submit_button( 'Save', 'secondary small', 'submit', false );
        echo '</p></form>';

        echo '<table class="widefat striped"><thead><tr><th>Rule</th><th>Matches</th><th>Runs on</th><th>Mode</th><th>Today (page / beacon)</th><th>7 days</th><th></th></tr></thead><tbody>';
        foreach ( BFG_Rules::all() as $r ) {
            $t  = $today[ $r['id'] ] ?? [];
            $wk = $week[ $r['id'] ] ?? [];
            $flags = [];
            if ( $r['source'] === 'default' ) $flags[] = $r['modified'] ? 'default (edited)' : 'default';
            else $flags[] = 'custom';
            if ( ! empty( $r['cf_list'] ) ) $flags[] = 'CF list';
            if ( ! empty( $r['retired'] ) ) $flags[] = '<strong>retired upstream</strong>';
            echo '<tr><td><strong>' . esc_html( $r['id'] ) . '</strong><br><span class="description">' . esc_html( $r['label'] ) . '</span><br><small>' . wp_kses_post( implode( ' · ', $flags ) ) . '</small>';
            if ( ! empty( $r['pending'] ) ) {
                echo '<div style="margin-top:4px;padding:4px 6px;background:#fcf9e8;border-left:3px solid #dba617"><small>Update available: ' . esc_html( self::describe( (array) $r['pending']['cond'] ) ) . '</small> ';
                self::form_open( 'apply_pending' );
                echo '<input type="hidden" name="id" value="' . esc_attr( $r['id'] ) . '">';
                submit_button( 'Apply update', 'secondary small', 'submit', false );
                echo '</form></div>';
            }
            echo '</td><td>' . esc_html( self::describe( $r['cond'] ) ) . '</td><td>' . esc_html( $r['scope'] ) . '</td><td>';
            self::form_open( 'set_mode' );
            echo '<input type="hidden" name="id" value="' . esc_attr( $r['id'] ) . '"><select name="mode" onchange="this.form.submit()">';
            foreach ( BFG_Rules::MODES as $m ) echo '<option value="' . esc_attr( $m ) . '"' . selected( $r['mode'], $m, false ) . '>' . esc_html( $m ) . '</option>';
            echo '</select></form></td>';
            echo '<td>' . (int) ( $t['page'] ?? 0 ) . ' / ' . (int) ( $t['beacon'] ?? 0 ) . '</td>';
            echo '<td>' . (int) ( $wk['page'] ?? 0 ) . ' / ' . (int) ( $wk['beacon'] ?? 0 ) . '</td><td>';
            echo '<a href="' . esc_url( self::url( 'rules', [ 'edit' => $r['id'] ] ) ) . '">Edit</a>';
            if ( $r['source'] === 'custom' || ! empty( $r['retired'] ) ) {
                self::form_open( 'delete_rule' );
                echo '<input type="hidden" name="id" value="' . esc_attr( $r['id'] ) . '"><button class="button-link button-link-delete" onclick="return confirm(\'Delete this rule?\')">Delete</button></form>';
            }
            echo '</td></tr>';
        }
        echo '</tbody></table>';
        echo '<p class="description">Modes: <strong>on</strong> blocks (page blanked / beacon dropped), <strong>log</strong> only counts, <strong>off</strong> ignores. New rules start in log: promote to on after the counts look right.</p>';

        $edit = sanitize_key( $_GET['edit'] ?? '' ); // phpcs:ignore
        $r    = $edit ? BFG_Rules::find( $edit ) : null;
        self::rule_form( $r );

        echo '<h2>Export / import</h2><p><a class="button" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=bfg_export' ), 'bfg_export' ) ) . '">Export rules (JSON)</a></p>';
        echo '<form method="post" enctype="multipart/form-data" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="bfg_import">';
        wp_nonce_field( 'bfg_import' );
        echo '<input type="file" name="rules_file" accept="application/json"> ';
        submit_button( 'Import', 'secondary', 'submit', false );
        echo '<p class="description">Imported rules are added as custom rules. Default rules are never changed by an import.</p></form>';
    }

    private static function rule_form( $r ): void {
        $c = $r ? $r['cond'] : [];
        echo '<h2>' . ( $r ? 'Edit rule: ' . esc_html( $r['id'] ) : 'Add a rule' ) . '</h2>';
        if ( $r && $r['source'] === 'default' ) {
            echo '<p class="description">Editing a default rule marks it as yours: future rule updates won\'t change it, they\'ll offer an "Apply update" instead.</p>';
        }
        self::form_open( 'save_rule' );
        echo '<table class="form-table"><tbody>';
        echo '<tr><th>ID</th><td><input name="id" value="' . esc_attr( $r['id'] ?? '' ) . '" ' . ( $r ? 'readonly' : '' ) . ' pattern="[a-z0-9_-]+" required class="regular-text"><p class="description">Lowercase letters, digits, - and _.</p></td></tr>';
        echo '<tr><th>Label</th><td><input name="label" value="' . esc_attr( $r['label'] ?? '' ) . '" class="large-text"></td></tr>';
        echo '<tr><th>Screen</th><td><input name="screen" value="' . esc_attr( $c['screen'] ?? '' ) . '" placeholder="375x812" required pattern="\d{2,5}x\d{2,5}"> <span class="description">Exact width x height. Required.</span></td></tr>';
        echo '<tr><th>Operating system</th><td><select name="os">';
        foreach ( BFG_Matcher::OS_VALUES as $o ) echo '<option value="' . esc_attr( $o ) . '"' . selected( $c['os'] ?? 'any', $o, false ) . '>' . esc_html( $o ) . '</option>';
        echo '</select> <span class="description">desktop = Windows, Mac or Linux.</span></td></tr>';
        echo '<tr><th>Browser</th><td>';
        foreach ( BFG_Matcher::BROWSER_VALUES as $b ) {
            echo '<label style="margin-right:10px"><input type="checkbox" name="browser[]" value="' . esc_attr( $b ) . '"' . checked( in_array( $b, (array) ( $c['browser'] ?? [] ), true ), true, false ) . '> ' . esc_html( $b ) . '</label>';
        }
        echo '<br>Major version <input name="min" type="number" min="0" style="width:80px" value="' . esc_attr( $c['min'] ?? '' ) . '"> to <input name="max" type="number" min="0" style="width:80px" value="' . esc_attr( $c['max'] ?? '' ) . '"> <span class="description">Blank = any. crios = Chrome on iOS.</span></td></tr>';
        echo '<tr><th>iOS major</th><td><input name="ios_major" type="number" min="0" style="width:80px" value="' . esc_attr( $c['ios_major'] ?? '' ) . '"></td></tr>';
        echo '<tr><th>Touch</th><td><label><input type="checkbox" name="touch_none" value="1"' . checked( ( $c['touch'] ?? '' ) === 'none', true, false ) . '> Only when the device has no touch points</label> <span class="description">(in-page only; ignored for beacons)</span></td></tr>';
        echo '<tr><th>Runs on</th><td><select name="scope">';
        foreach ( [ 'page' => 'page (in-page detector)', 'beacon' => 'beacon (gate)', 'both' => 'both' ] as $k => $l ) echo '<option value="' . esc_attr( $k ) . '"' . selected( $r['scope'] ?? 'page', $k, false ) . '>' . esc_html( $l ) . '</option>';
        echo '</select></td></tr>';
        echo '<tr><th>Mode</th><td><select name="mode">';
        foreach ( BFG_Rules::MODES as $m ) echo '<option value="' . esc_attr( $m ) . '"' . selected( $r['mode'] ?? 'log', $m, false ) . '>' . esc_html( $m ) . '</option>';
        echo '</select></td></tr>';
        echo '<tr><th>Cloudflare list</th><td><label><input type="checkbox" name="cf_list" value="1"' . checked( ! empty( $r['cf_list'] ), true, false ) . '> Add matching visitor IPs to the Cloudflare list (in-page matches in on mode)</label><p class="description">Only for farms that reuse IPs. Rotating residential proxies just fill the list.</p></td></tr>';
        echo '</tbody></table>';
        submit_button( $r ? 'Save rule' : 'Add rule' );
        if ( $r ) echo ' <a href="' . esc_url( self::url() ) . '">Cancel</a>';
        echo '</form>';
    }

    public static function post_save_general(): void {
        self::guard( 'save_general' );
        update_option( 'bfg_skip_admins', ! empty( $_POST['skip_admins'] ) );
        self::back( 'rules', 'Saved.' );
    }

    public static function post_save_rule(): void {
        self::guard( 'save_rule' );
        $p    = wp_unslash( $_POST );
        $id   = sanitize_key( $p['id'] ?? '' );
        $prev = BFG_Rules::find( $id );
        $in   = [
            'id'      => $id,
            'label'   => $p['label'] ?? '',
            'mode'    => $p['mode'] ?? 'log',
            'scope'   => $p['scope'] ?? 'page',
            'cf_list' => ! empty( $p['cf_list'] ),
            'cond'    => [
                'screen'    => $p['screen'] ?? '',
                'os'        => $p['os'] ?? 'any',
                'browser'   => (array) ( $p['browser'] ?? [] ),
                'min'       => $p['min'] ?? '',
                'max'       => $p['max'] ?? '',
                'ios_major' => $p['ios_major'] ?? '',
                'touch'     => ! empty( $p['touch_none'] ) ? 'none' : '',
            ],
            'source'  => $prev['source'] ?? 'custom',
        ];
        $rule = BFG_Rules::sanitize( $in );
        if ( ! $rule ) self::back( 'rules', 'Rule not saved: an ID and an exact screen size (e.g. 375x812) are required.', true );

        $rules = BFG_Rules::all();
        $found = false;
        foreach ( $rules as $i => $r ) {
            if ( $r['id'] !== $rule['id'] ) continue;
            $changed = false;
            foreach ( BFG_Rules::RULE_FIELDS as $f ) {
                if ( $f !== 'label' && wp_json_encode( $r[ $f ] ) !== wp_json_encode( $rule[ $f ] ) ) $changed = true;
            }
            $rule['modified'] = $r['modified'] || ( $r['source'] === 'default' && $changed );
            if ( isset( $r['pending'] ) ) $rule['pending'] = $r['pending'];
            if ( isset( $r['retired'] ) ) $rule['retired'] = $r['retired'];
            $rules[ $i ] = $rule;
            $found       = true;
        }
        if ( ! $found ) $rules[] = $rule;
        BFG_Rules::save( $rules );
        self::back( 'rules', 'Rule ' . $rule['id'] . ' saved.' );
    }

    public static function post_delete_rule(): void {
        self::guard( 'delete_rule' );
        $id    = sanitize_key( $_POST['id'] ?? '' );
        $rules = array_filter( BFG_Rules::all(), function ( $r ) use ( $id ) {
            return ! ( $r['id'] === $id && ( $r['source'] === 'custom' || ! empty( $r['retired'] ) ) );
        } );
        BFG_Rules::save( $rules );
        self::back( 'rules', 'Rule deleted.' );
    }

    public static function post_set_mode(): void {
        self::guard( 'set_mode' );
        $id   = sanitize_key( $_POST['id'] ?? '' );
        $mode = sanitize_key( $_POST['mode'] ?? '' );
        if ( ! in_array( $mode, BFG_Rules::MODES, true ) ) self::back( 'rules', 'Bad mode.', true );
        $rules = BFG_Rules::all();
        foreach ( $rules as $i => $r ) if ( $r['id'] === $id ) $rules[ $i ]['mode'] = $mode;
        BFG_Rules::save( $rules );
        self::back( 'rules', $id . ' set to ' . $mode . '. If you use page caching, purge it so cached pages carry the change.' );
    }

    public static function post_apply_pending(): void {
        self::guard( 'apply_pending' );
        $ok = BFG_Rules::apply_pending( sanitize_key( $_POST['id'] ?? '' ) );
        self::back( 'rules', $ok ? 'Update applied. Your mode was kept.' : 'No update to apply.', ! $ok );
    }

    public static function post_export(): void {
        if ( ! current_user_can( 'manage_options' ) ) wp_die( 'Not allowed.' );
        check_admin_referer( 'bfg_export' );
        nocache_headers();
        header( 'Content-Type: application/json' );
        header( 'Content-Disposition: attachment; filename=botfarm-gate-rules-' . gmdate( 'Y-m-d' ) . '.json' );
        echo wp_json_encode( BFG_Rules::export(), JSON_PRETTY_PRINT ); // phpcs:ignore
        exit;
    }

    public static function post_import(): void {
        self::guard( 'import' );
        $tmp = $_FILES['rules_file']['tmp_name'] ?? ''; // phpcs:ignore
        $set = ( $tmp && is_uploaded_file( $tmp ) ) ? json_decode( (string) file_get_contents( $tmp ), true ) : null; // phpcs:ignore
        if ( ! is_array( $set ) ) self::back( 'rules', 'That file is not a rules JSON export.', true );
        $n = BFG_Rules::import( $set );
        self::back( 'rules', $n . ' rule(s) imported as custom rules.' );
    }

    /* ── Beacon gate tab ─────────────────────────────── */

    private static function tab_gate(): void {
        $s  = BFG_Gate::settings();
        $st = BFG_Gate::status();
        echo '<p>Some farms never load pages: they post analytics beacons straight to the tracking endpoint, so the in-page detector never runs. The gate drops those beacons before they reach your analytics. It applies rules whose "Runs on" is beacon or both, using the beacon\'s reported screen size and the request\'s user-agent header.</p>';
        echo '<p>Drop-in: <code>' . esc_html( $st['path'] ) . '</code> ' . ( $st['dropin'] ? '✔ installed' : '✖ missing (visit this page again or re-save)' ) . '</p>';
        self::form_open( 'save_gate' );
        echo '<table class="form-table"><tbody>';
        echo '<tr><th>Tinker Stats for Rybbit</th><td><label><input type="checkbox" name="tsfr" value="1"' . checked( $s['tsfr'], true, false ) . '> Gate beacons through its built-in proxy</label><p class="description">';
        echo BFG_Gate::tsfr_hook_available() ? 'Detected, hook available.' : 'Needs Tinker Stats for Rybbit 1.6.0 or newer with its proxy enabled.';
        echo '</p></td></tr>';
        $g = $s['generic'];
        echo '<tr><th>Other analytics</th><td><label><input type="checkbox" name="g_enabled" value="1"' . checked( ! empty( $g['enabled'] ), true, false ) . '> Gate POST requests to this path</label><br>';
        echo 'Path regex <input name="g_path" class="regular-text" value="' . esc_attr( $g['path'] ) . '" placeholder="^/stats/api/event$"><br>';
        echo 'Screen width field <input name="g_w" value="' . esc_attr( $g['w_field'] ) . '"> height field <input name="g_h" value="' . esc_attr( $g['h_field'] ) . '">';
        echo '<p class="description">For a first-party analytics proxy whose JSON beacon carries the screen size. The request must reach WordPress (PHP) for the gate to see it.</p></td></tr>';
        echo '</tbody></table>';
        submit_button( 'Save gate settings' );
        echo '</form>';
    }

    public static function post_save_gate(): void {
        self::guard( 'save_gate' );
        $p    = wp_unslash( $_POST );
        $path = (string) ( $p['g_path'] ?? '' );
        if ( $path !== '' && @preg_match( '#' . str_replace( '#', '\#', $path ) . '#', '' ) === false ) {
            self::back( 'gate', 'That path regex is invalid.', true );
        }
        update_option( BFG_Gate::OPTION, [
            'tsfr'    => ! empty( $p['tsfr'] ),
            'generic' => [
                'enabled' => ! empty( $p['g_enabled'] ),
                'path'    => $path,
                'w_field' => sanitize_key( $p['g_w'] ?? 'screenWidth' ) ?: 'screenWidth',
                'h_field' => sanitize_key( $p['g_h'] ?? 'screenHeight' ) ?: 'screenHeight',
            ],
        ], false );
        BFG_Gate::deploy();
        self::back( 'gate', 'Gate settings saved.' );
    }

    /* ── Cloudflare tab ──────────────────────────────── */

    private static function tab_cloudflare(): void {
        $s = BFG_Cloudflare::settings();
        echo '<p>Optional. Rules with "Cloudflare list" ticked add matching visitor IPs to a Cloudflare IP List, so a WAF rule can block them at the edge on later visits. Nothing happens here until you enter your own credentials.</p>';
        echo '<p>Use a <strong>dedicated</strong> list: entries older than the prune age are removed weekly. Then add a WAF custom rule: <code>ip.src in $your_list_name</code> → Block.</p>';
        self::form_open( 'save_cf' );
        echo '<table class="form-table"><tbody>';
        echo '<tr><th>API token</th><td><input type="password" name="token" class="regular-text" autocomplete="off" placeholder="' . ( $s['token'] ? '•••••• saved' : '' ) . '"><p class="description">Needs Account → Account Filter Lists → Edit. Stored encrypted. Leave blank to keep the saved token.</p></td></tr>';
        echo '<tr><th>Account ID</th><td><input name="account" class="regular-text" value="' . esc_attr( $s['account'] ) . '"></td></tr>';
        echo '<tr><th>List ID</th><td><input name="list" class="regular-text" value="' . esc_attr( $s['list'] ) . '"></td></tr>';
        echo '<tr><th>Prune after (days)</th><td><input name="prune_days" type="number" min="1" max="90" value="' . esc_attr( $s['prune_days'] ) . '"></td></tr>';
        echo '<tr><th>Max additions per hour</th><td><input name="hourly_cap" type="number" min="1" max="5000" value="' . esc_attr( $s['hourly_cap'] ) . '"><p class="description">Caps API use and list growth if many IPs report at once.</p></td></tr>';
        echo '</tbody></table>';
        submit_button( 'Save Cloudflare settings' );
        echo '</form>';
        if ( BFG_Cloudflare::configured() ) {
            self::form_open( 'test_cf' );
            submit_button( 'Test connection', 'secondary', 'submit', false );
            echo '</form> ';
            self::form_open( 'prune_cf' );
            submit_button( 'Prune now', 'secondary', 'submit', false );
            echo '</form>';
            $lp = get_option( 'bfg_cf_last_prune' );
            if ( is_array( $lp ) ) echo '<p class="description">Last prune: ' . esc_html( wp_date( 'Y-m-d H:i', (int) $lp['time'] ) ) . ', removed ' . (int) $lp['removed'] . '.</p>';
        }
    }

    public static function post_save_cf(): void {
        self::guard( 'save_cf' );
        $p = wp_unslash( $_POST );
        $s = BFG_Cloudflare::settings();
        $t = trim( (string) ( $p['token'] ?? '' ) );
        if ( $t !== '' ) $s['token'] = BFG_Cloudflare::encrypt( $t );
        $s['account']    = preg_replace( '/[^a-f0-9]/i', '', (string) ( $p['account'] ?? '' ) );
        $s['list']       = preg_replace( '/[^a-f0-9]/i', '', (string) ( $p['list'] ?? '' ) );
        $s['prune_days'] = max( 1, min( 90, (int) ( $p['prune_days'] ?? 7 ) ) );
        $s['hourly_cap'] = max( 1, min( 5000, (int) ( $p['hourly_cap'] ?? 200 ) ) );
        update_option( BFG_Cloudflare::OPTION, $s, false );
        self::back( 'cloudflare', 'Cloudflare settings saved.' );
    }

    public static function post_test_cf(): void {
        self::guard( 'test_cf' );
        $r = BFG_Cloudflare::test();
        if ( is_wp_error( $r ) ) self::back( 'cloudflare', 'Cloudflare test failed: ' . $r->get_error_message(), true );
        $warn = $r['items'] > 9000 ? ' Close to the 10,000-item Pro limit.' : '';
        self::back( 'cloudflare', sprintf( 'Connected. List "%s" (%s) holds %d items.%s', $r['name'], $r['kind'], $r['items'], $warn ) );
    }

    public static function post_prune_cf(): void {
        self::guard( 'prune_cf' );
        $n = BFG_Cloudflare::prune();
        self::back( 'cloudflare', 'Pruned ' . $n . ' entries.' );
    }

    /* ── Diagnostics tab ─────────────────────────────── */

    private static function tab_diagnostics(): void {
        $cfg   = get_option( BFG_Report::DIAG_CFG, [] );
        $sizes = BFG_Report::diag_sizes();
        echo '<p>For finding a farm\'s fingerprint. For each listed screen size, visitors that match <strong>no</strong> rule send one sample of what their browser reports. Nothing is blocked. Turns itself off after ' . (int) BFG_Report::DIAG_HOURS . ' hours.</p>';
        echo '<p>Status: ' . ( $sizes ? 'sampling <strong>' . esc_html( implode( ', ', $sizes ) ) . '</strong> until ' . esc_html( wp_date( 'Y-m-d H:i', (int) $cfg['until'] ) ) : 'off' ) . '</p>';
        self::form_open( 'save_diag' );
        echo '<p>Screen sizes (comma-separated): <input name="sizes" class="regular-text" value="' . esc_attr( implode( ', ', (array) ( $cfg['sizes'] ?? [] ) ) ) . '" placeholder="375x812, 800x600"> ';
        submit_button( 'Start / restart (24 h)', 'primary', 'submit', false );
        echo '</p><p class="description">Leave empty and save to stop. If you use page caching, purge it after starting so cached pages carry the change.</p></form>';
        $rows = get_option( BFG_Report::DIAG_OPTION, [] );
        echo '<h2>Samples (' . count( (array) $rows ) . ')</h2>';
        if ( $rows ) {
            self::form_open( 'clear_diag' );
            submit_button( 'Clear samples', 'secondary small', 'submit', false );
            echo '</form>';
            echo '<table class="widefat striped" style="font-size:12px"><thead><tr><th>Time (UTC)</th><th>Screen</th><th>IP</th><th>Browser user agent</th><th>Header user agent</th><th>Platform</th><th>Touch</th><th>webdriver</th><th>UA-CH</th><th>DPR</th></tr></thead><tbody>';
            foreach ( (array) $rows as $r ) {
                $same = ( $r['ua'] === $r['hdr_ua'] ) ? '<em>same</em>' : esc_html( $r['hdr_ua'] );
                echo '<tr><td>' . esc_html( $r['time'] ) . '</td><td>' . esc_html( $r['screen'] ) . '</td><td>' . esc_html( $r['ip'] ) . '</td><td>' . esc_html( $r['ua'] ) . '</td><td>' . $same . '</td><td>' . esc_html( $r['pf'] ) . '</td><td>' . esc_html( $r['tp'] ) . '</td><td>' . esc_html( $r['wd'] ) . '</td><td>' . esc_html( $r['uad'] . ( $r['mob'] !== '' ? ' / mobile=' . $r['mob'] : '' ) ) . '</td><td>' . esc_html( $r['dpr'] ) . '</td></tr>';
            }
            echo '</tbody></table>';
        }
        echo '<p class="description">No samples while your analytics still shows that screen size? Those clients aren\'t loading pages: they post beacons directly. Use a beacon-side rule and the Beacon Gate.</p>';
    }

    public static function post_save_diag(): void {
        self::guard( 'save_diag' );
        $sizes = array_filter( array_map( 'trim', explode( ',', (string) wp_unslash( $_POST['sizes'] ?? '' ) ) ) );
        BFG_Report::set_diag( $sizes );
        self::back( 'diagnostics', $sizes ? 'Diagnostics running for 24 hours.' : 'Diagnostics stopped.' );
    }

    public static function post_clear_diag(): void {
        self::guard( 'clear_diag' );
        delete_option( BFG_Report::DIAG_OPTION );
        self::back( 'diagnostics', 'Samples cleared.' );
    }

    /* ── Updates tab ─────────────────────────────────── */

    private static function tab_updates(): void {
        echo '<p>Rule updates ship with plugin releases. Between releases you can pull the current default rule set from the project repository. Either way, updates only add or correct:</p><ul style="list-style:disc;margin-left:20px">'
            . '<li>New rules arrive in <strong>log</strong> mode.</li>'
            . '<li>Default rules you haven\'t edited get corrected conditions; your mode is kept.</li>'
            . '<li>Default rules you edited are left alone, with an "Apply update" offer.</li>'
            . '<li>Your own rules are never touched. Nothing is deleted or switched on.</li></ul>';
        echo '<p>Installed rule set: <strong>' . esc_html( get_option( BFG_Rules::SET_VERSION, '—' ) ) . '</strong></p>';
        if ( ! BFG_Updates::available() ) {
            echo '<p><em>Pulling updates is not enabled in this build (no signing key).</em></p>';
            return;
        }
        echo '<p class="description">Downloads are verified against a signature made with the maintainer\'s private key. A file that fails the check is rejected and nothing changes.</p>';
        $p = get_transient( BFG_Updates::PENDING );
        if ( is_array( $p ) ) {
            $prev = BFG_Rules::merge( BFG_Rules::all(), (array) $p['rules'] )['report'];
            echo '<h2>Verified rule set ' . esc_html( $p['version'] ) . ' ready</h2><ul style="list-style:disc;margin-left:20px">';
            foreach ( [ 'added' => 'Added (log mode)', 'corrected' => 'Corrected', 'pending' => 'Update offered (you edited these)', 'retired' => 'Flagged retired upstream' ] as $k => $l ) {
                echo '<li>' . esc_html( $l ) . ': ' . ( $prev[ $k ] ? esc_html( implode( ', ', $prev[ $k ] ) ) : 'none' ) . '</li>';
            }
            echo '</ul>';
            self::form_open( 'apply_updates' );
            submit_button( 'Apply these changes' );
            echo '</form>';
        }
        self::form_open( 'check_updates' );
        submit_button( 'Check for rule updates', 'secondary' );
        echo '</form>';
    }

    public static function post_check_updates(): void {
        self::guard( 'check_updates' );
        $r = BFG_Updates::fetch();
        if ( is_wp_error( $r ) ) self::back( 'updates', $r->get_error_message(), true );
        $n = array_sum( array_map( 'count', $r['report'] ) );
        self::back( 'updates', $n ? 'Verified. Review the changes below.' : 'Verified. Your rules are already up to date.' );
    }

    public static function post_apply_updates(): void {
        self::guard( 'apply_updates' );
        $ok = BFG_Updates::apply();
        self::back( 'rules', $ok ? 'Rule update applied. If you use page caching, purge it.' : 'Nothing to apply (it may have expired, check again).', ! $ok );
    }

    /* ── Admin bar ───────────────────────────────────── */

    public static function admin_bar( WP_Admin_Bar $bar ): void {
        if ( ! current_user_can( 'manage_options' ) ) return;
        $today = BFG_Counters::day();
        $rows  = [];
        $total = 0;
        foreach ( BFG_Rules::all() as $r ) {
            if ( $r['mode'] === 'off' ) continue;
            $p      = (int) ( $today[ $r['id'] ]['page'] ?? 0 );
            $b      = (int) ( $today[ $r['id'] ]['beacon'] ?? 0 );
            $total += $p + $b;
            $rows[] = [ $r['id'], $p, $b, $r['mode'] ];
        }
        $bar->add_node( [
            'id'    => 'bfg',
            'title' => 'BFG: ' . number_format_i18n( $total ) . ' today',
            'href'  => self::url(),
            'meta'  => [ 'title' => 'BotFarm Gate matches today (UTC)' ],
        ] );
        foreach ( $rows as [ $id, $p, $b, $mode ] ) {
            $bar->add_node( [
                'parent' => 'bfg',
                'id'     => 'bfg-' . $id,
                'title'  => esc_html( $id ) . ': ' . number_format_i18n( $p ) . ' page / ' . number_format_i18n( $b ) . ' beacon' . ( $mode === 'log' ? ' (log)' : '' ),
                'href'   => self::url(),
            ] );
        }
    }
}
