<?php if ( ! defined( 'FW' ) ) {
	die( 'Forbidden' );
}

/**
 * Delay chosen scripts until the visitor does something, or a few seconds pass.
 *
 * Some scripts are not needed to show or use the page: visitor counters, chat
 * widgets, advertising and social embeds. Loaded with the page they compete
 * with it for the processor, and a slow one keeps the page unresponsive long
 * after it looks finished. A delayed script is left out of the first load and
 * started on the visitor's first scroll, tap or key press, or after a set
 * number of seconds once the page has finished loading, whichever comes first.
 *
 * Two jobs, both on the finished page (so every script is seen, however it got
 * there: enqueued, printed by a plugin, pasted into a Custom Scripts box):
 *
 *  - remember()  notes each script the page carries, so the settings screen can
 *                list them. A script loaded by an inline snippet has no tag of
 *                its own, so an inline script is listed by the other hosts it
 *                names ("inline snippet that loads from <host>").
 *  - filter()    rewrites the chosen scripts to an inert type and prints a small
 *                loader that runs them later, in their original order.
 *
 * Nothing is delayed until the site owner picks it: delaying the wrong script
 * (a consent banner, a form, anything the first screen needs) breaks the page.
 */
if ( ! class_exists( 'FW_AO_Delay' ) ) :
class FW_AO_Delay {

	const SEEN_OPTION = 'fw_ao_seen_scripts';
	const SEEN_MAX    = 150;
	const INERT_TYPE  = 'text/fw-ao-delayed';

	/** Hosts an inline script may name without loading a script from them. */
	private static $ignored_hosts = array( 'www.w3.org', 'w3.org', 'schema.org', 'www.schema.org', 'ogp.me', 'gmpg.org' );

	/**
	 * Every script seen on the front end: key => [ 'label', 'kind', 'seen' ].
	 *
	 * @return array
	 */
	public static function seen() {
		$seen = get_option( self::SEEN_OPTION, array() );
		return is_array( $seen ) ? $seen : array();
	}

	/**
	 * The id a script key is saved under in the settings (keys hold dots and
	 * slashes, which are not safe as form field names).
	 *
	 * @param string $key
	 * @return string
	 */
	public static function id( $key ) {
		return 's' . substr( md5( (string) $key ), 0, 12 );
	}

	/** Forget the remembered scripts (the list refills as pages are viewed). */
	public static function forget() {
		delete_option( self::SEEN_OPTION );
	}

	/**
	 * Each classic script on the page, as [ full tag, attributes, body ].
	 *
	 * Data blocks (JSON, speculation rules, templates) are not scripts and are
	 * left out, and so is anything already marked as never to be delayed.
	 *
	 * @param string $html
	 * @return array
	 */
	private static function scripts( $html ) {
		if ( ! preg_match_all( '#<script\b([^>]*)>(.*?)</script>#is', $html, $all, PREG_SET_ORDER ) ) {
			return array();
		}
		$out = array();
		foreach ( $all as $m ) {
			$attrs = $m[1];
			if ( preg_match( '/\stype\s*=\s*(["\']?)([^"\'\s>]+)\1/i', $attrs, $t ) ) {
				$type = strtolower( $t[2] );
				if ( ! in_array( $type, array( 'text/javascript', 'application/javascript', 'module' ), true ) ) {
					continue;
				}
			}
			if ( preg_match( '/\sdata-no-delay\b|\sid\s*=\s*(["\'])fw-ao-/i', $attrs ) ) {
				continue;
			}
			$out[] = array( $m[0], $attrs, $m[2] );
		}
		return $out;
	}

	/**
	 * The keys one script answers to, with a label for each.
	 *
	 * A script with a `src` has one key: its address without the query string
	 * (path only when it is on this site). An inline script has one key per
	 * other host its code names.
	 *
	 * @param string $attrs
	 * @param string $body
	 * @return array key => [ label, kind ]
	 */
	private static function keys( $attrs, $body ) {
		$home = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$keys = array();

		if ( preg_match( '/\ssrc\s*=\s*(["\'])(.*?)\1/is', $attrs, $s ) ) {
			$src  = html_entity_decode( trim( $s[2] ), ENT_QUOTES );
			$bare = strtok( $src, '?#' );
			if ( ! $bare || 0 === stripos( $bare, 'data:' ) ) {
				return $keys;
			}
			$host = strtolower( (string) wp_parse_url( 0 === strpos( $bare, '//' ) ? 'https:' . $bare : $bare, PHP_URL_HOST ) );
			$path = (string) wp_parse_url( 0 === strpos( $bare, '//' ) ? 'https:' . $bare : $bare, PHP_URL_PATH );
			if ( '' === $host || $host === $home ) {
				// The combined bundle changes its name with every rebuild: one entry for all of them.
				$path = preg_replace( '#/asset-optimizer/combined-[a-f0-9]+\.js$#i', '/asset-optimizer/combined-*.js', $path );
				$keys[ $path ] = array( $path, 'site' );
			} else {
				$keys[ $host . $path ] = array( $host . $path, 'other' );
			}
			return $keys;
		}

		if ( '' === trim( $body ) || strlen( $body ) > 60000 ) {
			return $keys;
		}
		if ( preg_match_all( '#(?:https?:)?(?:\\\\?/){2}([a-z0-9][a-z0-9.-]*\.[a-z]{2,})#i', $body, $h ) ) {
			foreach ( array_unique( array_map( 'strtolower', $h[1] ) ) as $host ) {
				if ( $host === $home || in_array( $host, self::$ignored_hosts, true ) ) {
					continue;
				}
				$keys[ 'inline:' . $host ] = array( $host, 'inline' );
				if ( count( $keys ) >= 4 ) {
					break;
				}
			}
		}
		return $keys;
	}

	/**
	 * Note the scripts this page carries, for the settings list.
	 *
	 * Writes only when something new turns up, so an ordinary page view costs
	 * one option read.
	 *
	 * @param string $html
	 */
	public static function remember( $html ) {
		if ( ! is_string( $html ) || false === stripos( $html, '<script' ) ) {
			return;
		}
		$seen  = self::seen();
		$dirty = false;
		foreach ( self::scripts( $html ) as $script ) {
			foreach ( self::keys( $script[1], $script[2] ) as $key => $info ) {
				if ( isset( $seen[ $key ] ) ) {
					continue;
				}
				if ( false !== strpos( $key, 'admin-bar' ) || false !== strpos( $key, 'hoverintent' ) ) {
					continue; // the toolbar's own scripts, only there for signed-in users
				}
				if ( count( $seen ) >= self::SEEN_MAX ) {
					break 2;
				}
				$seen[ $key ] = array(
					'label' => $info[0],
					'kind'  => $info[1],
					'seen'  => time(),
				);
				$dirty = true;
			}
		}
		if ( $dirty ) {
			update_option( self::SEEN_OPTION, $seen, false );
		}
	}

	/**
	 * Hold the chosen scripts back and print the loader.
	 *
	 * @param string   $html
	 * @param string[] $chosen  Ids ( self::id() ) of the scripts ticked in the settings.
	 * @param string[] $extra   Extra text to match in a script's address or code.
	 * @param int      $seconds Start after this many seconds once the page has loaded (0 = wait for the visitor).
	 * @return string
	 */
	public static function filter( $html, $chosen, $extra, $seconds ) {
		if ( ! is_string( $html ) || ( ! $chosen && ! $extra ) || false === stripos( $html, '<script' ) ) {
			return $html;
		}
		$chosen  = array_flip( array_map( 'strval', $chosen ) );
		$delayed = 0;

		foreach ( self::scripts( $html ) as $script ) {
			list( $tag, $attrs, $body ) = $script;

			$hit = false;
			foreach ( self::keys( $attrs, $body ) as $key => $info ) {
				if ( isset( $chosen[ self::id( $key ) ] ) ) {
					$hit = true;
					break;
				}
			}
			if ( ! $hit && $extra ) {
				$hay = preg_match( '/\ssrc\s*=\s*(["\'])(.*?)\1/is', $attrs, $s ) ? html_entity_decode( $s[2], ENT_QUOTES ) : $body;
				foreach ( $extra as $needle ) {
					if ( '' !== $needle && false !== stripos( $hay, $needle ) ) {
						$hit = true;
						break;
					}
				}
			}
			if ( ! $hit ) {
				continue;
			}

			// Keep the original type so a module stays a module, and move the
			// address aside so the browser does not fetch it yet.
			$orig = preg_match( '/\stype\s*=\s*(["\']?)([^"\'\s>]+)\1/i', $attrs, $t ) ? $t[2] : '';
			$new  = preg_replace( '/\stype\s*=\s*(["\']?)[^"\'\s>]+\1/i', '', $attrs );
			$new  = preg_replace( '/\ssrc(\s*=)/i', ' data-fw-ao-src$1', $new, 1 );
			$new  = ' type="' . self::INERT_TYPE . '"' . ( '' !== $orig ? ' data-fw-ao-type="' . esc_attr( $orig ) . '"' : '' ) . $new;

			$pos = strpos( $html, $tag );
			if ( false === $pos ) {
				continue;
			}
			$html = substr_replace( $html, '<script' . $new . '>' . $body . '</script>', $pos, strlen( $tag ) );
			$delayed++;
		}

		if ( ! $delayed ) {
			return $html;
		}
		$loader = self::loader( max( 0, (int) $seconds ) );
		$at     = strripos( $html, '</body>' );
		return false === $at ? $html . $loader : substr_replace( $html, $loader, $at, 0 );
	}

	/**
	 * The loader: waits, then runs the held scripts one after another.
	 *
	 * - One at a time and in page order, so a script that needs an earlier one
	 *   still finds it.
	 * - Waits for a prerendered page to be shown before counting, so a page the
	 *   browser loaded ahead of a click is not counted as a visit.
	 * - While they run, document.write() adds its markup next to the script
	 *   instead of replacing the finished page.
	 *
	 * @param int $seconds
	 * @return string
	 */
	private static function loader( $seconds ) {
		$js = '(function(){var T=' . wp_json_encode( self::INERT_TYPE ) . ',S=' . (int) $seconds . ',done=0,ev=["scroll","wheel","pointerdown","touchstart","keydown"];'
			. 'function run(){if(done)return;done=1;ev.forEach(function(e){removeEventListener(e,run,true)});'
			. 'var q=[].slice.call(document.querySelectorAll(\'script[type="\'+T+\'"]\')),w=document.write,wl=document.writeln,cur=null;'
			. 'document.write=document.writeln=function(h){if(cur&&cur.parentNode)cur.insertAdjacentHTML("afterend",String(h))};'
			. 'function late(tg,nm,ok){var ad=tg.addEventListener;tg.addEventListener=function(e,f){if(e===nm&&ok()&&f){var s=this;setTimeout(function(){try{var v=new Event(nm);if(typeof f==="function")f.call(s,v);else if(f.handleEvent)f.handleEvent(v)}catch(x){setTimeout(function(){throw x})}});return}return ad.apply(this,arguments)}}'
			. 'late(document,"DOMContentLoaded",function(){return document.readyState!=="loading"});late(window,"load",function(){return document.readyState==="complete"});'
			. 'function next(){var o=q.shift();if(!o){document.write=w;document.writeln=wl;return}'
			. 'var n=document.createElement("script"),a=o.attributes,i,src=o.getAttribute("data-fw-ao-src"),t=o.getAttribute("data-fw-ao-type");'
			. 'for(i=0;i<a.length;i++){if(a[i].name!=="type"&&a[i].name.indexOf("data-fw-ao-")!==0)n.setAttribute(a[i].name,a[i].value)}'
			. 'if(t)n.type=t;cur=n;'
			. 'if(src){n.async=false;n.onload=n.onerror=next;n.src=src;o.parentNode.replaceChild(n,o)}'
			. 'else{n.text=o.text;o.parentNode.replaceChild(n,o);next()}}'
			. 'next()}'
			. 'function arm(){ev.forEach(function(e){addEventListener(e,run,{capture:true,passive:true})});'
			. 'if(S>0){var t=function(){setTimeout(run,S*1000)};if(document.readyState==="complete")t();else addEventListener("load",t)}}'
			. 'if(document.prerendering)document.addEventListener("prerenderingchange",arm,{once:true});else arm()})();';

		return '<script id="fw-ao-delay">' . $js . '</script>';
	}
}
endif;
