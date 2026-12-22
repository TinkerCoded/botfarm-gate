<?php
/**
 * In-page detector: printed first in <head>, before analytics, ads and
 * Web Vitals load. On an 'on' match it reports, blanks the page and stops
 * pending loads; on a 'log' match it only reports.
 *
 * The JS matcher mirrors BFG_Matcher. Nothing secret is printed: the report
 * endpoint protects itself server-side (BFG_Report).
 *
 * @package BotFarmGate
 */

defined( 'ABSPATH' ) || exit;

class BFG_Detector {

    public static function init(): void {
        add_action( 'wp_head', [ __CLASS__, 'print_script' ], 1 );
    }

    public static function print_script(): void {
        if ( is_admin() || ( defined( 'BFG_DISABLE' ) && BFG_DISABLE ) ) {
            return;
        }
        if ( get_option( 'bfg_skip_admins', true ) && current_user_can( 'manage_options' ) ) {
            return;
        }
        $rules = BFG_Rules::page_rules();
        $diag  = BFG_Report::diag_sizes();
        if ( ! $rules && ! $diag ) {
            return;
        }
        $cfg = [
            'e' => esc_url_raw( rest_url( 'bfg/v1/report' ) ),
            'r' => $rules,
            'd' => $diag,
        ];
        echo "<script>" . self::script( wp_json_encode( $cfg ) ) . "</script>\n"; // phpcs:ignore WordPress.Security.EscapeOutput
    }

    /** The detector, with its config inlined. Kept readable on purpose. */
    public static function script( string $cfg_json ): string {
        return '(function(C){'
            . 'var w=screen.width,h=screen.height,n=navigator,u=n.userAgent||"",tp=n.maxTouchPoints||0;'
            . 'var os=/Android/.test(u)?"android":/iPhone|iPad|iPod/.test(u)?"ios":/Windows NT/.test(u)?"windows":/Macintosh/.test(u)?"mac":/X11|Linux/.test(u)?"linux":"other";'
            . 'var B={},m;'
            . 'if(m=u.match(/CriOS\/(\d+)/))B.crios=+m[1];'
            . 'if(m=u.match(/Edg(?:e|A|iOS)?\/(\d+)/))B.edge=+m[1];'
            . 'if(m=u.match(/(?:Firefox|FxiOS)\/(\d+)/))B.firefox=+m[1];'
            . 'if(m=u.match(/Chrome\/(\d+)/))B.chrome=+m[1];'
            . 'if(B.chrome==null&&B.crios==null&&B.firefox==null&&(m=u.match(/Version\/(\d+).*Safari\//)))B.safari=+m[1];'
            . 'var io=0;if(os==="ios"&&(m=u.match(/ OS (\d+)_/)))io=+m[1];'
            . 'function hit(c){var s=(c.screen||"").split("x");if(+s[0]!==w||+s[1]!==h)return false;'
            . 'var o=c.os||"any";if(o!=="any"){if(o==="desktop"){if(os!=="windows"&&os!=="mac"&&os!=="linux")return false;}else if(os!==o)return false;}'
            . 'if(c.browser&&c.browser.length){var v=null;for(var i=0;i<c.browser.length;i++){if(B[c.browser[i]]!=null){v=B[c.browser[i]];break;}}'
            . 'if(v==null)return false;if(c.min!=null&&v<c.min)return false;if(c.max!=null&&v>c.max)return false;}'
            . 'if(c.ios_major&&io!==c.ios_major)return false;if(c.touch==="none"&&tp>0)return false;return true;}'
            . 'function send(p){try{n.sendBeacon(C.e,JSON.stringify(p));}catch(e){}}'
            . 'var on=null,lg=null;for(var i=0;i<C.r.length;i++){var r=C.r[i];if(!hit(r.c))continue;if(r.m==="on"){on=r.i;break;}if(!lg)lg=r.i;}'
            . 'if(on){send({r:on});document.documentElement.innerHTML="";setTimeout(function(){window.stop();},50);return;}'
            . 'if(lg){send({r:lg});return;}'
            . 'if(C.d.indexOf(w+"x"+h)>-1){var d=n.userAgentData;send({d:{ua:u,pf:n.platform||"",tp:tp,wd:n.webdriver===true,uad:d?d.platform:"",mob:d?d.mobile:null,dpr:window.devicePixelRatio,lang:n.language||"",sw:w,sh:h}});}'
            . '})(' . $cfg_json . ');';
    }
}
