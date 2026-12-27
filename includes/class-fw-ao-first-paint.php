<?php if ( ! defined( 'FW' ) ) {
	die( 'Forbidden' );
}

/**
 * Keep the first paint whole: do not let the browser draw the header alone.
 *
 * A script printed in the page before its first headline has to wait for the
 * stylesheet. While it waits the browser has only read the page as far as that
 * script, and it may paint what it has: the header, with the headline arriving
 * a frame or several later. Visitors see the page build up in two steps, and
 * speed tests time the "largest" element from that second step.
 *
 * When a page has that shape, one line in the head asks the browser to hold its
 * first paint until the headline has been read:
 *
 *   <link rel="expect" href="#the-headline" blocking="render">
 *
 * The hold ends as soon as the headline is parsed (or the whole page is), so it
 * cannot hang. Browsers that do not know the line ignore it.
 *
 * Pure string work, no WordPress calls beyond apply_filters: see tests/test-first-paint.php.
 */
if ( ! class_exists( 'FW_AO_First_Paint' ) ) :
class FW_AO_First_Paint {

	/** The id given to a headline that has none. */
	const ID = 'fw-ao-first';

	/**
	 * @param string $html The finished page.
	 * @return string
	 */
	public static function filter( $html ) {
		if ( ! is_string( $html ) || false !== stripos( $html, 'rel="expect"' ) || false !== stripos( $html, "rel='expect'" ) ) {
			return $html;
		}
		$head_end = stripos( $html, '</head>' );
		if ( false === $head_end || ! preg_match( '/<body\b[^>]*>/i', $html, $m, PREG_OFFSET_CAPTURE, $head_end ) ) {
			return $html;
		}
		$body = $m[0][1] + strlen( $m[0][0] );

		if ( ! preg_match( '/<h1\b([^>]*)>/i', $html, $h, PREG_OFFSET_CAPTURE, $body ) ) {
			return $html;
		}
		$h1 = $h[0][1];

		// A headline far down the page is not the first screen: holding the paint for it would only delay it.
		$max = (int) apply_filters( 'fw_ao_first_paint_max_bytes', 65536 );
		if ( $h1 - $body > $max ) {
			return $html;
		}
		if ( ! self::has_blocking_script( substr( $html, $body, $h1 - $body ) ) ) {
			return $html;
		}

		// The headline's own id, or ours when it has none.
		$attrs = $h[1][0];
		if ( preg_match( '/\sid\s*=\s*(["\'])([^"\']+)\1/i', $attrs, $idm ) ) {
			$id = $idm[2];
			if ( ! preg_match( '/^[A-Za-z][\w\-:.]*$/', $id ) ) {
				return $html; // an id that would need escaping in an address: leave the page alone
			}
		} else {
			if ( preg_match( '/\sid\s*=/i', $attrs ) || false !== strpos( $html, 'id="' . self::ID . '"' ) ) {
				return $html;
			}
			$id   = self::ID;
			$html = substr( $html, 0, $h1 ) . '<h1 id="' . $id . '"' . $attrs . '>' . substr( $html, $h1 + strlen( $h[0][0] ) );
		}

		$link = '<link rel="expect" href="#' . $id . '" blocking="render">';
		return substr( $html, 0, $head_end ) . $link . substr( $html, $head_end );
	}

	/**
	 * Is there a script in this stretch of the page that stops the parser?
	 *
	 * That is an inline script, or a linked one without async or defer. Data
	 * blocks (JSON, templates), module scripts and anything inside a comment,
	 * <noscript> or <template> do not stop it.
	 *
	 * @param string $part
	 * @return bool
	 */
	public static function has_blocking_script( $part ) {
		if ( false === stripos( $part, '<script' ) ) {
			return false;
		}
		$part = preg_replace( '/<!--.*?-->/s', '', $part );
		$part = preg_replace( '#<(noscript|template)\b.*?</\1\s*>#is', '', $part );
		if ( ! is_string( $part ) || ! preg_match_all( '/<script\b([^>]*)>/i', $part, $all ) ) {
			return false;
		}
		foreach ( $all[1] as $attrs ) {
			if ( preg_match( '/\stype\s*=\s*["\']?([^"\'\s>]+)/i', $attrs, $t ) ) {
				$type = strtolower( $t[1] );
				if ( 'module' === $type || ( 'text/javascript' !== $type && 'application/javascript' !== $type ) ) {
					continue; // deferred by nature, or not a script the browser runs
				}
			}
			if ( preg_match( '/\ssrc\s*=/i', $attrs ) && preg_match( '/\s(async|defer)\b/i', $attrs ) ) {
				continue;
			}
			return true;
		}
		return false;
	}
}
endif;
