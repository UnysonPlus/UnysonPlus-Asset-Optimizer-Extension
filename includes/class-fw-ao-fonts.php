<?php if ( ! defined( 'FW' ) ) {
	die( 'Forbidden' );
}

/**
 * Serve web fonts from this site instead of a font service.
 *
 * A page that takes its fonts from a font service pays for it three times: a
 * stylesheet on the service's own server, then a connection to a second server
 * for the font files, and only then the files themselves, which the browser
 * could not know about until the stylesheet arrived. A copy kept on this site
 * needs none of that: the list of fonts is written into the page, the files come
 * over the connection that is already open, and the one or two files the first
 * screen needs can be asked for before anything else.
 *
 * How it works, on the finished page:
 *
 *  - filter()   finds each stylesheet link to a font service. When a local copy
 *               exists, the link is replaced by that copy (in the page when it
 *               is small, as a file on this site when it is not), the first
 *               fonts are preloaded and the hints to the service are removed.
 *               When there is none yet, the page is left as it is and the copy
 *               is made after the response has been sent, so no visitor waits
 *               for a download from another server.
 *  - fetch()    downloads the service's stylesheet and every font file it names,
 *               rewrites the addresses and stores the result. The stylesheet is
 *               written last, so a half-finished copy is never served. Fonts for
 *               alphabets the site does not use are left out first (trim_css()):
 *               a face drawn for Japanese comes as over a hundred files, and a
 *               site written in English needs one or two of them.
 *
 * A font service named by an @import is handled too, where the page shows it:
 * inside a <style> block, and at the top of one of this extension's own combined
 * or trimmed stylesheets (the import is taken out of a copy of that file, named
 * "...-lf.css", and the page links the copy). An @import inside any other CSS
 * file, one with a media condition, or a font loaded by a script is left alone.
 */
if ( ! class_exists( 'FW_AO_Fonts' ) ) :
class FW_AO_Fonts {

	const CRON_HOOK   = 'fw_ao_fetch_fonts';
	const MAX_FILES   = 400;
	const MAX_BYTES   = 3145728; // one font file
	const INLINE_MAX  = 12288;   // a longer list of fonts is linked as a file
	const REFRESH_AGE = 7776000; // 90 days
	/** Raised when the stored copy changes shape, so older copies are made again. */
	const FORMAT      = 2;
	const EMBED_MIN   = 4096;    // a smaller embedded font stays in the stylesheet
	/** Sent to the service so it answers with woff2 files split by script, as it does for a current browser. */
	const USER_AGENT  = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';

	/** Links waiting for a local copy, collected while the page is filtered. */
	private static $queue = array();
	private static $hooked = false;

	/** Services whose stylesheets can be copied: stylesheet host => hosts its font files may come from. */
	public static function services() {
		/**
		 * @param array $services Stylesheet host => list of hosts the font files may be downloaded from.
		 */
		return (array) apply_filters( 'fw_ao_local_font_services', array(
			'fonts.googleapis.com' => array( 'fonts.gstatic.com' ),
			'fonts.bunny.net'      => array( 'fonts.bunny.net' ),
		) );
	}

	/** The address as it is fetched: entities decoded, a scheme added. Empty when it is not a font service's. */
	public static function normalise_url( $url ) {
		$url = trim( html_entity_decode( (string) $url, ENT_QUOTES, 'UTF-8' ) );
		if ( 0 === strpos( $url, '//' ) ) {
			$url = 'https:' . $url;
		}
		$url = preg_replace( '#^http://#i', 'https://', $url );
		$host = strtolower( (string) parse_url( $url, PHP_URL_HOST ) );
		return isset( self::services()[ $host ] ) ? $url : '';
	}

	/** The name a link's local copy is stored under. */
	public static function key( $url ) {
		return substr( md5( $url ), 0, 16 );
	}

	/**
	 * Read the @font-face rules of a font service's stylesheet.
	 *
	 * @param string $css
	 * @return array[] One entry per rule: subset (the comment above it), family, style, weight, urls, rule.
	 */
	public static function parse_css( $css ) {
		$faces = array();
		if ( ! preg_match_all( '#(?:/\*\s*([a-z0-9\[\]_-]+)\s*\*/\s*)?@font-face\s*\{([^{}]*)\}#i', (string) $css, $m, PREG_SET_ORDER ) ) {
			return $faces;
		}
		foreach ( $m as $r ) {
			$body = $r[2];
			$get  = function ( $prop ) use ( $body ) {
				return preg_match( '#(?:^|[;{\s])' . $prop . '\s*:\s*([^;]+)#i', $body, $v ) ? trim( $v[1], " \t\r\n'\"" ) : '';
			};
			$urls = array();
			if ( preg_match_all( '#url\(\s*([\'"]?)([^\'")]+)\1\s*\)#i', $body, $u ) ) {
				$urls = $u[2];
			}
			$faces[] = array(
				'subset' => strtolower( $r[1] ),
				'family' => $get( 'font-family' ),
				'style'  => strtolower( $get( 'font-style' ) ) ?: 'normal',
				'weight' => $get( 'font-weight' ) ?: '400',
				'range'  => $get( 'unicode-range' ),
				'urls'   => $urls,
				'rule'   => $r[0],
			);
		}
		return $faces;
	}

	/**
	 * Where a font file is kept on this site: a short hash of its address, then its own name.
	 *
	 * @param string $url
	 * @return string File name, or '' for an address that is not a font file.
	 */
	public static function local_name( $url ) {
		$path = (string) parse_url( $url, PHP_URL_PATH );
		$base = preg_replace( '#[^A-Za-z0-9._-]#', '', basename( $path ) );
		if ( ! preg_match( '#\.(woff2|woff|ttf|otf)$#i', $base ) ) {
			return '';
		}
		return substr( md5( $url ), 0, 8 ) . '-' . substr( $base, -80 );
	}

	/**
	 * Rewrite a service's stylesheet to name the local files.
	 *
	 * Where a rule offers the same font as woff2 and in an older format, only woff2 is kept: every browser
	 * that can run this page reads it, and the older file would be one more download to store.
	 *
	 * @param string   $css
	 * @param string   $base     The stylesheet's own address (for relative font addresses).
	 * @param string   $url_base Public address of the local font folder, no trailing slash.
	 * @param string[] $hosts    Hosts a font file may come from.
	 * @return array [ css, files ] where files is remote address => local file name.
	 */
	public static function localise_css( $css, $base, $url_base, array $hosts ) {
		$files = array();
		$css   = preg_replace_callback( '#@font-face\s*\{[^{}]*\}#i', function ( $rule ) {
			if ( false === stripos( $rule[0], '.woff2' ) ) {
				return $rule[0];
			}
			// Drop the other formats from a src list that has woff2.
			return preg_replace_callback( '#(src\s*:)([^;}]+)#i', function ( $s ) {
				$parts = preg_split( '#,(?![^()]*\))#', $s[2] );
				$keep  = array_filter( $parts, function ( $p ) { return false !== stripos( $p, '.woff2' ); } );
				return $keep ? $s[1] . implode( ',', $keep ) : $s[0];
			}, $rule[0] );
		}, (string) $css );

		$css = preg_replace_callback( '#url\(\s*([\'"]?)([^\'")]+)\1\s*\)#i', function ( $m ) use ( &$files, $base, $url_base, $hosts ) {
			$u = trim( $m[2] );
			if ( 0 === stripos( $u, 'data:' ) ) {
				return $m[0];
			}
			if ( 0 === strpos( $u, '//' ) ) {
				$u = 'https:' . $u;
			} elseif ( ! preg_match( '#^https?://#i', $u ) ) {
				$root = preg_replace( '#^(https?://[^/]+).*$#i', '$1', $base );
				$u    = '/' === substr( $u, 0, 1 ) ? $root . $u : preg_replace( '#[^/]*(\?.*)?$#', '', $base ) . $u;
			}
			$host = strtolower( (string) parse_url( $u, PHP_URL_HOST ) );
			$name = in_array( $host, $hosts, true ) ? self::local_name( $u ) : '';
			if ( '' === $name ) {
				return $m[0];
			}
			$files[ $u ] = $name;
			return 'url(' . $url_base . '/' . $name . ')';
		}, $css );

		return array( trim( preg_replace( '#\s+#', ' ', $css ) ), $files );
	}

	/** The script the first screen is most likely written in, from the site's language. */
	public static function subset_for_locale( $locale ) {
		$lang = strtolower( substr( (string) $locale, 0, 2 ) );
		$map  = array(
			'ru' => 'cyrillic', 'uk' => 'cyrillic', 'bg' => 'cyrillic', 'sr' => 'cyrillic', 'mk' => 'cyrillic', 'be' => 'cyrillic', 'kk' => 'cyrillic',
			'el' => 'greek', 'vi' => 'vietnamese', 'he' => 'hebrew', 'ar' => 'arabic', 'fa' => 'arabic', 'th' => 'thai',
			'hi' => 'devanagari', 'mr' => 'devanagari', 'ne' => 'devanagari', 'bn' => 'bengali', 'ta' => 'tamil', 'ka' => 'georgian', 'hy' => 'armenian', 'km' => 'khmer',
		);
		return isset( $map[ $lang ] ) ? $map[ $lang ] : 'latin';
	}

	/** One letter of each script, to tell what an unnamed rule's unicode-range is for. */
	private static function sample( $subset ) {
		$map = array(
			'latin' => 0x41, 'latin-ext' => 0x0159, 'cyrillic' => 0x0430, 'cyrillic-ext' => 0x0491, 'greek' => 0x03B1, 'greek-ext' => 0x1F00,
			'vietnamese' => 0x1EA1, 'hebrew' => 0x05D0, 'arabic' => 0x0627, 'thai' => 0x0E01, 'devanagari' => 0x0915, 'bengali' => 0x0995,
			'tamil' => 0x0B95, 'georgian' => 0x10D0, 'armenian' => 0x0561, 'khmer' => 0x1780,
		);
		return isset( $map[ $subset ] ) ? $map[ $subset ] : 0;
	}

	/** Does a unicode-range value ("U+0000-00FF, U+0131, U+4??") hold this character? */
	public static function range_has( $range, $cp ) {
		foreach ( explode( ',', (string) $range ) as $part ) {
			if ( ! preg_match( '#^\s*U\+([0-9a-f?]{1,6})(?:-([0-9a-f]{1,6}))?\s*$#i', $part, $m ) ) {
				continue;
			}
			$lo = hexdec( str_replace( '?', '0', $m[1] ) );
			$hi = isset( $m[2] ) && '' !== $m[2] ? hexdec( $m[2] ) : hexdec( str_replace( '?', 'F', $m[1] ) );
			if ( $cp >= $lo && $cp <= $hi ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The alphabets whose fonts are kept: Latin, and the script of the site's language.
	 *
	 * A site in Chinese, Japanese or Korean keeps everything, since those fonts come cut into numbered pieces.
	 *
	 * @return string[] Subset names, or array( '*' ) for every font the service lists.
	 */
	public static function keep_subsets() {
		$locale = function_exists( 'get_locale' ) ? (string) get_locale() : 'en_US';
		$lang   = strtolower( substr( $locale, 0, 2 ) );
		if ( in_array( $lang, array( 'ja', 'zh', 'ko' ), true ) ) {
			$keep = array( '*' );
		} else {
			$keep = array( 'latin', 'latin-ext' );
			$own  = self::subset_for_locale( $locale );
			if ( 'latin' !== $own ) {
				$keep[] = $own;
				$keep[] = $own . '-ext';
			}
		}
		/**
		 * @param string[] $keep Subset names as the font service writes them ("latin", "latin-ext", "cyrillic",
		 *                       "greek", "vietnamese", ...). Return array( '*' ) to keep every font.
		 */
		$keep = array_values( array_unique( array_filter( array_map( 'strtolower', array_map( 'strval', (array) apply_filters( 'fw_ao_local_fonts_keep_subsets', $keep ) ) ) ) ) );
		return $keep ? $keep : array( '*' );
	}

	/** The families (lower case) that have at least one rule the service names. */
	private static function named_families( $css ) {
		$out = array();
		foreach ( self::parse_css( $css ) as $f ) {
			if ( '' !== $f['subset'] ) {
				$out[ strtolower( $f['family'] ) ] = true;
			}
		}
		return $out;
	}

	/** Written at the top of a stored font list: how it was made. A copy made another way is made again. */
	public static function marker() {
		return '/*fw-ao-fonts ' . self::FORMAT . ' ' . implode( ',', self::keep_subsets() ) . '*/';
	}

	/**
	 * Leave out the @font-face rules for alphabets that are not kept.
	 *
	 * A rule the service names (the comment above it) is judged by that name. A rule with no name but a
	 * unicode-range is one numbered piece of a large script (Japanese, Chinese, Korean) when its family also has
	 * named rules, and goes; in a family with no named rules it stays when it holds a letter of a kept alphabet.
	 * A rule with neither always stays, and when nothing at all would be left (a font drawn for one script
	 * only) the list is returned whole.
	 *
	 * @param string   $css  A font service's stylesheet.
	 * @param string[] $keep See keep_subsets().
	 * @return string
	 */
	public static function trim_css( $css, array $keep ) {
		if ( in_array( '*', $keep, true ) ) {
			return (string) $css;
		}
		$kept  = 0;
		$named = self::named_families( $css );
		$out   = preg_replace_callback( '#(?:/\*\s*([a-z0-9\[\]_-]+)\s*\*/\s*)?@font-face\s*\{([^{}]*)\}\s*#i', function ( $m ) use ( $keep, &$kept, $named ) {
			$name = strtolower( $m[1] );
			if ( '' !== $name ) {
				$stay = in_array( $name, $keep, true );
			} elseif ( preg_match( '#unicode-range\s*:\s*([^;}]+)#i', $m[2], $r ) ) {
				$stay = false;
				$fam  = preg_match( '#font-family\s*:\s*([^;}]+)#i', $m[2], $f ) ? strtolower( trim( $f[1], " \t\r\n'\"" ) ) : '';
				if ( isset( $named[ $fam ] ) ) {
					return '';
				}
				foreach ( $keep as $k ) {
					$cp = self::sample( $k );
					if ( $cp && self::range_has( $r[1], $cp ) ) {
						$stay = true;
						break;
					}
				}
			} else {
				$stay = true;
			}
			if ( $stay ) {
				$kept++;
				return $m[0];
			}
			return '';
		}, (string) $css );
		return ( null === $out || 0 === $kept ) ? (string) $css : $out;
	}

	/**
	 * The font files worth asking for before anything else: for each family, in the order the stylesheet
	 * names them, its upright file for the page's script (the regular weight when weights are separate files).
	 *
	 * @param string $css    A localised stylesheet.
	 * @param string $subset
	 * @param int    $max
	 * @return string[] Addresses.
	 */
	public static function pick_preloads( $css, $subset, $max ) {
		$best  = array();
		$named = self::named_families( $css );
		foreach ( self::parse_css( $css ) as $f ) {
			if ( 'normal' !== $f['style'] || empty( $f['urls'] ) || '' === $f['family'] ) {
				continue;
			}
			// A rule with no name and no range is the font's only file: take it. Otherwise it must be for this script.
			if ( '' !== $f['subset'] ) {
				if ( $f['subset'] !== $subset ) {
					continue;
				}
			} elseif ( '' !== $f['range'] && ( isset( $named[ strtolower( $f['family'] ) ] ) || ! self::range_has( $f['range'], self::sample( $subset ) ?: 0x41 ) ) ) {
				continue; // a numbered piece of a large script, or a range without this script's letters
			}
			$w = $f['weight'];
			// A variable font covers a range; otherwise the nearer to regular the better.
			$score = false !== strpos( $w, ' ' ) ? 0 : abs( (int) $w - 400 );
			if ( ! isset( $best[ $f['family'] ] ) || $score < $best[ $f['family'] ][0] ) {
				$best[ $f['family'] ] = array( $score, $f['urls'][0] );
			}
		}
		$out = array();
		foreach ( $best as $b ) {
			if ( count( $out ) >= $max ) {
				break;
			}
			if ( preg_match( '#\.woff2(\?|$)#i', $b[1] ) ) {
				$out[] = $b[1];
			}
		}
		return $out;
	}

	/**
	 * Move the fonts a stylesheet embeds (`url(data:font/woff2;base64,...)`) into files of their own.
	 *
	 * An embedded font is part of a stylesheet the page cannot draw without, so the whole font is downloaded
	 * before the first paint, on every page, used there or not. As a file it is fetched beside the stylesheet,
	 * only when the page uses it, and is cached once for every page. Nothing else in the rule changes.
	 *
	 * @param string $css
	 * @param string $dir Local font folder (absolute path, no trailing slash).
	 * @param string $url Its public address (no trailing slash).
	 * @return string
	 */
	public static function unembed( $css, $dir, $url ) {
		$css = (string) $css;
		if ( '' === $dir || '' === $url || false === stripos( $css, ';base64,' ) || false === stripos( $css, '@font-face' ) ) {
			return $css;
		}
		/** @param int $min The smallest embedded font, in bytes, that is moved to a file. */
		$min = max( 0, (int) ( function_exists( 'apply_filters' ) ? apply_filters( 'fw_ao_unembed_fonts_min', self::EMBED_MIN ) : self::EMBED_MIN ) );
		$out = preg_replace_callback( '#@font-face\s*\{[^{}]*+\}#i', function ( $rule ) use ( $dir, $url, $min ) {
			if ( false === stripos( $rule[0], ';base64,' ) ) {
				return $rule[0];
			}
			$done = preg_replace_callback( '#url\(\s*([\'"]?)data:[a-z0-9/.+-]*+(?:;[a-z0-9=-]++)*?;base64,([A-Za-z0-9+/=]++)\1\s*\)#i', function ( $m ) use ( $dir, $url, $min ) {
				$bin = base64_decode( $m[2], true );
				if ( false === $bin || strlen( $bin ) < $min || strlen( $bin ) > self::MAX_BYTES ) {
					return $m[0];
				}
				$magic = substr( $bin, 0, 4 );
				$ext   = 'wOF2' === $magic ? 'woff2' : ( 'wOFF' === $magic ? 'woff' : '' );
				if ( '' === $ext ) {
					return $m[0]; // not a web font this can name
				}
				$name = 'emb-' . substr( md5( $bin ), 0, 16 ) . '.' . $ext;
				$file = $dir . '/' . $name;
				if ( ! is_file( $file ) || filesize( $file ) !== strlen( $bin ) ) {
					if ( ! is_dir( $dir ) && ! ( function_exists( 'wp_mkdir_p' ) ? wp_mkdir_p( $dir ) : @mkdir( $dir, 0755, true ) ) ) {
						return $m[0];
					}
					$tmp = $file . '.' . substr( md5( uniqid( '', true ) ), 0, 8 ) . '.tmp';
					if ( strlen( $bin ) !== @file_put_contents( $tmp, $bin ) || ! @rename( $tmp, $file ) ) {
						@unlink( $tmp );
						if ( ! is_file( $file ) ) {
							return $m[0];
						}
					}
				}
				return 'url(' . $url . '/' . $name . ')';
			}, $rule[0] );
			return null === $done ? $rule[0] : $done;
		}, $css );
		return null === $out ? $css : $out;
	}

	/**
	 * The fonts moved out of a stylesheet that are worth asking for early: upright faces whose family the
	 * stylesheet or the page still names, in the order the stylesheet lists them.
	 *
	 * @param string $css  Stylesheets of the page (with the page's own markup, when it has style blocks).
	 * @param int    $max
	 * @return string[] Addresses.
	 */
	public static function embedded_preloads( $css, $max ) {
		$css = (string) $css;
		if ( $max < 1 || false === strpos( $css, '/emb-' ) ) {
			return array();
		}
		$pattern = '#@font-face\s*\{[^{}]*+\}#i';
		$rest    = strtolower( (string) preg_replace( $pattern, '', $css ) );
		$out     = array();
		if ( ! preg_match_all( $pattern, $css, $rules ) ) {
			return $out;
		}
		foreach ( $rules[0] as $rule ) {
			if ( count( $out ) >= $max ) {
				break;
			}
			if ( ! preg_match( '#url\(\s*[\'"]?([^\'")]+/emb-[a-f0-9]{16}\.woff2)[\'"]?\s*\)#i', $rule, $u ) || in_array( $u[1], $out, true ) ) {
				continue;
			}
			if ( preg_match( '#font-style\s*:\s*(italic|oblique)#i', $rule ) || ! preg_match( '#font-family\s*:\s*([^;}]+)#i', $rule, $fm ) ) {
				continue;
			}
			$family = strtolower( trim( $fm[1], " \t\n\r'\"" ) );
			if ( '' !== $family && false !== strpos( $rest, $family ) ) {
				$out[] = $u[1];
			}
		}
		return $out;
	}

	/**
	 * Preload the fonts that were moved out of the page's stylesheets, within the limit the local fonts share.
	 *
	 * @param string $html
	 * @param string $cache_dir The optimizer's cache folder (absolute path, no trailing slash).
	 * @param string $cache_url Its public address (no trailing slash).
	 * @return string
	 */
	public static function preload_embedded( $html, $cache_dir, $cache_url ) {
		if ( '' === $cache_dir || ! glob( $cache_dir . '/fonts/emb-*.woff2' ) ) {
			return $html;
		}
		$max  = max( 0, (int) apply_filters( 'fw_ao_local_fonts_preload_max', 2 ) );
		$have = preg_match_all( '#<link\b(?=[^>]*\brel=([\'"])preload\1)(?=[^>]*\bas=([\'"])font\2)[^>]*>#i', $html, $already );
		$max -= (int) $have;
		if ( $max < 1 ) {
			return $html;
		}
		$css = '';
		if ( preg_match_all( '#<link\b[^>]*\bhref=([\'"])([^\'"]*/((?:combined|purged)-[a-f0-9]+\.css))(?:\?[^\'"]*)?\1[^>]*>#i', $html, $links ) ) {
			foreach ( array_unique( $links[3] ) as $name ) {
				$css .= (string) @file_get_contents( $cache_dir . '/' . $name );
			}
		}
		if ( false !== strpos( $html, '/emb-' ) || '' !== $css ) {
			$css .= $html; // style blocks of the page, and the names its markup uses
		}
		$tags = '';
		foreach ( self::embedded_preloads( $css, $max ) as $p ) {
			if ( false === strpos( $html, 'href="' . esc_url( $p ) . '"' ) ) {
				$tags .= '<link rel="preload" as="font" type="font/woff2" href="' . esc_url( $p ) . '" crossorigin>' . "\n";
			}
		}
		if ( '' === $tags ) {
			return $html;
		}
		$out = preg_replace( '#(<head\b[^>]*>.*?)(<link\b[^>]*\brel=([\'"])stylesheet\3|<style\b)#is', '$1' . str_replace( '$', '\$', $tags ) . '$2', $html, 1 );
		return null === $out ? $html : $out;
	}

	/**
	 * Replace the page's links to a font service with the local copy.
	 *
	 * @param string $html
	 * @param string $dir  Local font folder (absolute path, no trailing slash).
	 * @param string $url  Its public address (no trailing slash).
	 * @return string
	 */
	public static function filter( $html, $dir, $url ) {
		$services = self::services();
		if ( empty( $services ) || '' === $dir ) {
			return $html;
		}
		$alt = implode( '|', array_map( function ( $h ) { return preg_quote( $h, '#' ); }, array_keys( $services ) ) );
		// This extension's own stylesheets, which may start with an @import the page itself does not show.
		$cache_dir = dirname( $dir );
		$cache_url = (string) substr( $url, 0, (int) strrpos( $url, '/' ) );
		$sheets    = '' === $cache_url ? '' : '#<link\b[^>]*\bhref=([\'"])' . preg_quote( $cache_url, '#' ) . '/((?:combined|purged)-[A-Za-z0-9]+\.css)(?:\?[^\'"]*)?\1[^>]*>#i';
		/** @param bool $on Whether a font service named by an @import is made local too. */
		if ( ! apply_filters( 'fw_ao_local_fonts_imports', true ) ) {
			$sheets = '';
		}
		if ( ! preg_match( '#(?:' . $alt . ')#i', $html ) && ( '' === $sheets || ! preg_match( $sheets, $html ) ) ) {
			return $html;
		}

		// Leave <noscript> blocks out of the search; they are dealt with at the end.
		$held = array();
		$work = preg_replace_callback( '#<noscript\b[^>]*>.*?</noscript>#is', function ( $m ) use ( &$held ) {
			$held[] = $m[0];
			return '<!--fw-ao-fns-' . ( count( $held ) - 1 ) . '-->';
		}, $html );
		if ( null === $work ) {
			return $html;
		}

		$done     = array(); // normalised address => true, for the links replaced
		$missed   = false;
		$preloads = array();
		/** @param int $max How many font files to preload (0 = none). */
		$max    = max( 0, (int) apply_filters( 'fw_ao_local_fonts_preload_max', 2 ) );
		/** @param string $subset The script whose files are preloaded ("latin", "cyrillic", ...). */
		$subset = (string) apply_filters( 'fw_ao_local_fonts_subset', self::subset_for_locale( function_exists( 'get_locale' ) ? get_locale() : 'en_US' ) );

		$pattern = '#<link\b[^>]*\bhref=([\'"])((?:https?:)?//(?:' . $alt . ')/[^\'"]*)\1[^>]*>#i';
		$work    = preg_replace_callback( $pattern, function ( $m ) use ( $dir, $url, &$done, &$missed, &$preloads, $max, $subset ) {
			if ( ! preg_match( '#\brel=([\'"])stylesheet\1#i', $m[0] ) ) {
				return $m[0]; // a preconnect or preload: handled once the stylesheets are known
			}
			$remote = self::normalise_url( $m[2] );
			if ( '' === $remote ) {
				return $m[0];
			}
			$local = self::swap( $remote, $dir, $url, $done, $missed, $preloads, $max, $subset );
			return null === $local ? $m[0] : $local;
		}, $work );
		if ( null === $work ) {
			return $html;
		}

		// A font service named by an @import: in a <style> block of the page...
		$renamed = array(); // stylesheet name => the name of its copy without the imports
		if ( '' !== $sheets || apply_filters( 'fw_ao_local_fonts_imports', true ) ) {
			$next = preg_replace_callback( '#(<style\b[^>]*>)(.*?)(</style>)#is', function ( $m ) use ( $dir, $url, &$done, &$missed, &$preloads, $max, $subset ) {
				if ( false === stripos( $m[2], '@import' ) ) {
					return $m[0];
				}
				$css    = $m[2];
				$before = '';
				foreach ( self::find_imports( $css ) as $imp ) {
					$local = self::swap( $imp[1], $dir, $url, $done, $missed, $preloads, $max, $subset );
					if ( null !== $local ) {
						$css     = str_replace( $imp[0], '', $css );
						$before .= $local;
					}
				}
				return $before . $m[1] . $css . $m[3];
			}, $work );
			if ( null !== $next ) {
				$work = $next;
			}
		}
		// ...and at the top of one of this extension's own stylesheets.
		if ( '' !== $sheets ) {
			$next = preg_replace_callback( $sheets, function ( $m ) use ( $dir, $url, $cache_dir, &$done, &$missed, &$preloads, &$renamed, $max, $subset ) {
				if ( ! preg_match( '#\brel=([\'"])stylesheet\1#i', $m[0] ) && ! ( preg_match( '#\brel=([\'"])preload\1#i', $m[0] ) && preg_match( '#\bas=([\'"])style\1#i', $m[0] ) ) ) {
					return $m[0];
				}
				$name = $m[2];
				if ( isset( $renamed[ $name ] ) ) {
					return str_replace( '/' . $name, '/' . $renamed[ $name ], $m[0] ); // the same file again (a preload and its stylesheet)
				}
				$file = $cache_dir . '/' . $name;
				$head = self::head( $file );
				if ( '' === $head || false === stripos( $head, '@import' ) ) {
					return $m[0];
				}
				$imports = self::find_imports( $head );
				if ( empty( $imports ) ) {
					return $m[0];
				}
				// Every font list the file imports has to be here first: half a swap would still wait for the service.
				foreach ( $imports as $imp ) {
					$copy = $dir . '/' . self::key( $imp[1] ) . '.css';
					if ( ! is_file( $copy ) || ! filesize( $copy ) ) {
						$missed = true;
						self::want( $imp[1], $dir, $url );
						return $m[0];
					}
				}
				$lf = substr( $name, 0, -4 ) . '-lf.css';
				if ( ! is_file( $cache_dir . '/' . $lf ) ) {
					$css = (string) @file_get_contents( $file );
					foreach ( self::find_imports( $css ) as $imp ) {
						$css = str_replace( $imp[0], '', $css );
					}
					if ( '' === $css || false === @file_put_contents( $cache_dir . '/' . $lf . '.tmp', $css ) || ! @rename( $cache_dir . '/' . $lf . '.tmp', $cache_dir . '/' . $lf ) ) {
						@unlink( $cache_dir . '/' . $lf . '.tmp' );
						return $m[0];
					}
				}
				$before = '';
				foreach ( $imports as $imp ) {
					$before .= (string) self::swap( $imp[1], $dir, $url, $done, $missed, $preloads, $max, $subset );
				}
				$renamed[ $name ] = $lf;
				return $before . str_replace( '/' . $name, '/' . $lf, $m[0] );
			}, $work );
			if ( null !== $next ) {
				$work = $next;
			}
		}

		if ( $done ) {
			// With every font list local, the hints to the service only open connections nothing uses.
			if ( ! $missed ) {
				$hosts = array();
				foreach ( $services as $css_host => $file_hosts ) {
					$hosts = array_merge( $hosts, array( $css_host ), $file_hosts );
				}
				$halt = implode( '|', array_map( function ( $h ) { return preg_quote( $h, '#' ); }, array_unique( $hosts ) ) );
				$work = preg_replace( '#<link\b(?=[^>]*\brel=([\'"])(?:preconnect|dns-prefetch)\1)[^>]*\bhref=([\'"])(?:https?:)?//(?:' . $halt . ')/?\2[^>]*>\s*#i', '', $work );
			}
			if ( $preloads ) {
				$tags = '';
				foreach ( $preloads as $p ) {
					$tags .= '<link rel="preload" as="font" type="font/woff2" href="' . esc_url( $p ) . '" crossorigin>' . "\n";
				}
				// Before the first stylesheet or style of the head, so the request leaves early.
				$n    = 0;
				$work = preg_replace( '#(<head\b[^>]*>.*?)(<link\b[^>]*\brel=([\'"])stylesheet\3|<style\b)#is', '$1' . str_replace( '$', '\$', $tags ) . '$2', $work, 1, $n );
			}
		}

		foreach ( $held as $i => $block ) {
			foreach ( $renamed as $name => $lf ) {
				$block = str_replace( '/' . $name, '/' . $lf, $block ); // the no-script copy of a stylesheet that was swapped
			}
			if ( $done ) {
				// A no-script copy of a link that is now local.
				$block = preg_replace_callback( $pattern, function ( $m ) use ( $done ) {
					return isset( $done[ self::normalise_url( $m[2] ) ] ) ? '' : $m[0];
				}, $block );
				if ( preg_match( '#^<noscript\b[^>]*>\s*</noscript>$#is', $block ) ) {
					$block = '';
				}
			}
			$work = str_replace( '<!--fw-ao-fns-' . $i . '-->', $block, $work );
		}
		return $work;
	}

	/**
	 * The local copy of one font list, as it goes into the page.
	 *
	 * @return string|null The markup ('' when this list is already in the page), or null when there is no copy yet.
	 */
	private static function swap( $remote, $dir, $url, &$done, &$missed, &$preloads, $max, $subset ) {
		$file = $dir . '/' . self::key( $remote ) . '.css';
		if ( ! is_file( $file ) ) {
			$missed = true;
			self::want( $remote, $dir, $url );
			return null;
		}
		if ( isset( $done[ $remote ] ) ) {
			return ''; // the same list twice
		}
		$css = (string) @file_get_contents( $file );
		if ( '' === $css ) {
			$missed = true;
			return null;
		}
		if ( filemtime( $file ) < time() - self::REFRESH_AGE || 0 !== strpos( $css, self::marker() ) ) {
			self::want( $remote, $dir, $url ); // too old, or made another way: the copy is still served meanwhile
		}
		$done[ $remote ] = true;
		foreach ( self::pick_preloads( $css, $subset, $max ) as $p ) {
			if ( count( $preloads ) < $max && ! in_array( $p, $preloads, true ) ) {
				$preloads[] = $p;
			}
		}
		if ( strlen( $css ) <= self::INLINE_MAX ) {
			return '<style id="fw-ao-fonts-' . self::key( $remote ) . '">' . str_replace( '</', '<\/', $css ) . '</style>';
		}
		return '<link rel="stylesheet" href="' . esc_url( $url . '/' . self::key( $remote ) . '.css' ) . '" media="all">';
	}

	/**
	 * The @import statements of a stylesheet that name a font service.
	 *
	 * Only a plain import is listed: one with a media, layer or supports condition after the address
	 * cannot be replaced by the list itself, so it is left alone.
	 *
	 * @param string $css
	 * @return array[] One entry per statement: the statement as written, then the normalised address.
	 */
	public static function find_imports( $css ) {
		$out = array();
		if ( ! preg_match_all( '#@import\s*(?:url\(\s*(?:"([^"]*)"|\'([^\']*)\'|([^)\s\'"]*))\s*\)|"([^"]*)"|\'([^\']*)\')\s*;#i', (string) $css, $m, PREG_SET_ORDER ) ) {
			return $out;
		}
		foreach ( $m as $r ) {
			$addr = '';
			for ( $i = 1; $i <= 5; $i++ ) {
				if ( isset( $r[ $i ] ) && '' !== $r[ $i ] ) {
					$addr = $r[ $i ];
					break;
				}
			}
			$remote = self::normalise_url( $addr );
			if ( '' !== $remote ) {
				$out[] = array( $r[0], $remote );
			}
		}
		return $out;
	}

	/** The start of a stylesheet file, where its imports are. */
	private static function head( $file ) {
		$h = is_file( $file ) ? @fopen( $file, 'rb' ) : false;
		if ( ! $h ) {
			return '';
		}
		$head = (string) fread( $h, 8192 );
		fclose( $h );
		return $head;
	}

	/** Ask for a local copy of this font list, once the page has been sent. */
	private static function want( $remote, $dir, $url ) {
		$key = self::key( $remote );
		if ( isset( self::$queue[ $key ] ) || get_transient( 'fw_ao_fonts_fail_' . $key ) ) {
			return;
		}
		self::$queue[ $key ] = array( $remote, $dir, $url );
		// The scheduled run is the safety net when this request cannot do it itself.
		if ( function_exists( 'wp_next_scheduled' ) && ! wp_next_scheduled( self::CRON_HOOK, array( $remote ) ) ) {
			wp_schedule_single_event( time() + 30, self::CRON_HOOK, array( $remote ) );
		}
		if ( ! self::$hooked ) {
			self::$hooked = true;
			register_shutdown_function( array( __CLASS__, 'run_queue' ) );
		}
	}

	/** @internal */
	public static function run_queue() {
		if ( empty( self::$queue ) ) {
			return;
		}
		// Let the visitor go first where the server allows it.
		if ( function_exists( 'fastcgi_finish_request' ) ) {
			@fastcgi_finish_request();
		} elseif ( function_exists( 'litespeed_finish_request' ) ) {
			@litespeed_finish_request();
		}
		@ignore_user_abort( true );
		foreach ( self::$queue as $job ) {
			self::fetch( $job[0], $job[1], $job[2] );
		}
		self::$queue = array();
	}

	/**
	 * Download a font list and its files.
	 *
	 * @param string $remote A normalised address (see normalise_url()).
	 * @param string $dir
	 * @param string $url
	 * @return true|string True, or the reason it failed.
	 */
	public static function fetch( $remote, $dir, $url ) {
		$remote = self::normalise_url( $remote );
		if ( '' === $remote || '' === $dir ) {
			return 'not a font service address';
		}
		$key = self::key( $remote );
		if ( get_transient( 'fw_ao_fonts_lock_' . $key ) ) {
			return 'already being fetched';
		}
		set_transient( 'fw_ao_fonts_lock_' . $key, 1, 5 * MINUTE_IN_SECONDS );
		$result = self::fetch_now( $remote, $dir, $url, $key );
		delete_transient( 'fw_ao_fonts_lock_' . $key );
		if ( true !== $result ) {
			// Do not ask the service again on every page view.
			set_transient( 'fw_ao_fonts_fail_' . $key, $result, HOUR_IN_SECONDS );
		}
		return $result;
	}

	private static function fetch_now( $remote, $dir, $url, $key ) {
		if ( ! wp_mkdir_p( $dir ) ) {
			return 'the font folder could not be made';
		}
		$host  = strtolower( (string) parse_url( $remote, PHP_URL_HOST ) );
		$hosts = self::services()[ $host ];
		$res   = wp_safe_remote_get( $remote, array( 'timeout' => 15, 'user-agent' => self::USER_AGENT ) );
		if ( is_wp_error( $res ) || 200 !== (int) wp_remote_retrieve_response_code( $res ) ) {
			return 'the font list could not be downloaded';
		}
		$css = (string) wp_remote_retrieve_body( $res );
		if ( false === stripos( $css, '@font-face' ) || strlen( $css ) > 2097152 ) {
			return 'the font list is not a list of fonts';
		}
		list( $local, $files ) = self::localise_css( self::trim_css( $css, self::keep_subsets() ), $remote, $url, $hosts );
		if ( empty( $files ) || count( $files ) > self::MAX_FILES ) {
			return empty( $files ) ? 'the font list names no font files' : 'the font list names too many files';
		}
		foreach ( $files as $from => $name ) {
			$to = $dir . '/' . $name;
			if ( is_file( $to ) && filesize( $to ) > 0 ) {
				continue;
			}
			$r = wp_safe_remote_get( $from, array( 'timeout' => 20, 'user-agent' => self::USER_AGENT, 'limit_response_size' => self::MAX_BYTES + 1 ) );
			if ( is_wp_error( $r ) || 200 !== (int) wp_remote_retrieve_response_code( $r ) ) {
				return 'a font file could not be downloaded';
			}
			$data = (string) wp_remote_retrieve_body( $r );
			if ( '' === $data || strlen( $data ) > self::MAX_BYTES ) {
				return 'a font file is empty or too large';
			}
			// A woff2 file says so in its first four bytes; anything else under that name is not stored.
			if ( preg_match( '#\.woff2$#i', $name ) && 'wOF2' !== substr( $data, 0, 4 ) ) {
				return 'a font file is not a font';
			}
			if ( false === @file_put_contents( $to . '.tmp', $data ) || ! @rename( $to . '.tmp', $to ) ) {
				@unlink( $to . '.tmp' );
				return 'a font file could not be saved';
			}
		}
		// Last, so the list is only served once every file it names is here.
		$out = $dir . '/' . $key . '.css';
		if ( false === @file_put_contents( $out . '.tmp', self::marker() . $local ) || ! @rename( $out . '.tmp', $out ) ) {
			@unlink( $out . '.tmp' );
			return 'the font list could not be saved';
		}
		self::prune( $dir );
		return true;
	}

	/**
	 * Remove font files no stored list names any more (the alphabets an older, untrimmed copy brought along).
	 * A file younger than an hour is left: another list may be half-way through its download.
	 */
	private static function prune( $dir ) {
		$used = '';
		foreach ( (array) glob( $dir . '/*.css' ) as $f ) {
			$used .= (string) @file_get_contents( $f );
		}
		if ( '' === $used ) {
			return;
		}
		foreach ( array( 'woff2', 'woff', 'ttf', 'otf' ) as $ext ) {
			foreach ( (array) glob( $dir . '/*.' . $ext ) as $f ) {
				// A font moved out of a stylesheet (emb-...) is named by that stylesheet, not by a list here: it stays.
				if ( 0 !== strpos( basename( $f ), 'emb-' ) && false === strpos( $used, '/' . basename( $f ) . ')' ) && @filemtime( $f ) < time() - HOUR_IN_SECONDS ) {
					@unlink( $f );
				}
			}
		}
	}

	/** Remove every local font, so the next page views fetch them again. */
	public static function clear( $dir ) {
		if ( '' === $dir || ! is_dir( $dir ) ) {
			return;
		}
		// One glob() per kind: GLOB_BRACE does not exist in PHP on some systems.
		foreach ( array( 'css', 'woff2', 'woff', 'ttf', 'otf', 'tmp' ) as $ext ) {
			foreach ( (array) glob( $dir . '/*.' . $ext ) as $f ) {
				@unlink( $f );
			}
		}
	}
}
endif;
