<?php if ( ! defined( 'FW' ) ) {
	die( 'Forbidden' );
}

/**
 * Responsive sizes for hand-written images.
 *
 * WordPress adds `srcset` / `sizes` only to an `<img>` it can tie to an
 * attachment by its `wp-image-<id>` class. An image typed by hand (a Code
 * Block, a template, pasted HTML) carries no such class, so every visitor
 * downloads the full-size original however small the slot it fills.
 *
 * This pass runs on the finished page. For each lazy `<img>` without a
 * `srcset` whose `src` is the ORIGINAL of a Media Library image, it adds the
 * sizes WordPress already made, with `sizes="auto"` so the browser picks by
 * the width the image is really laid out at. Browsers that do not know
 * `auto` read the fallback that follows it (the full width), which is what
 * they got before.
 *
 * Only lazy images are touched: `sizes="auto"` is defined for them alone, and
 * it leaves the hero image (and its preload) exactly as it was.
 */
if ( ! class_exists( 'FW_AO_Srcset' ) ) :
class FW_AO_Srcset {

	const CACHE_KEY = 'fw_ao_srcset_ids';
	const CACHE_MAX = 600;

	/** @var array|null src => attachment id (0 = not in the library) */
	private static $ids = null;

	/** @var bool */
	private static $dirty = false;

	/**
	 * @param string $html
	 * @return string
	 */
	public static function filter_buffer( $html ) {
		if ( ! is_string( $html ) || false === stripos( $html, '<img' ) ) {
			return $html;
		}
		$uploads = wp_get_upload_dir();
		if ( empty( $uploads['baseurl'] ) ) {
			return $html;
		}
		$base = preg_replace( '#^https?:#i', '', $uploads['baseurl'] );
		$path = (string) wp_parse_url( $uploads['baseurl'], PHP_URL_PATH );

		$out = preg_replace_callback(
			'#<img\b[^>]*>#i',
			function ( $m ) use ( $uploads, $base, $path ) {
				$tag = $m[0];
				if ( preg_match( '/\ssrcset\s*=/i', $tag ) || ! preg_match( '/\sloading\s*=\s*(["\']?)lazy\1/i', $tag ) ) {
					return $tag;
				}
				if ( ! preg_match( '/\ssrc\s*=\s*(["\'])(.*?)\1/is', $tag, $s ) ) {
					return $tag;
				}
				$src  = html_entity_decode( trim( $s[2] ), ENT_QUOTES );
				$bare = strtok( $src, '?#' );
				// Same file, whichever way the address was written.
				if ( '' !== $path && 0 === strpos( $bare, $path . '/' ) ) {
					$full = $uploads['baseurl'] . substr( $bare, strlen( $path ) );
				} elseif ( false !== ( $at = strpos( $bare, $base . '/' ) ) && $at <= 6 ) {
					$full = $uploads['baseurl'] . substr( $bare, $at + strlen( $base ) );
				} else {
					return $tag;
				}

				$id = self::attachment_id( $full );
				if ( ! $id ) {
					return $tag;
				}
				$meta = wp_get_attachment_metadata( $id );
				if ( ! is_array( $meta ) || empty( $meta['width'] ) || empty( $meta['height'] ) || empty( $meta['sizes'] ) ) {
					return $tag;
				}
				$srcset = wp_calculate_image_srcset( array( (int) $meta['width'], (int) $meta['height'] ), $full, $meta, $id );
				if ( ! $srcset || false === strpos( $srcset, ',' ) ) {
					return $tag; // nothing smaller to offer
				}
				$w     = (int) $meta['width'];
				$sizes = preg_match( '/\ssizes\s*=/i', $tag ) ? '' : ' sizes="auto, (max-width: ' . $w . 'px) 100vw, ' . $w . 'px"';

				// A lazy image with sizes="auto" and no height is laid out from a placeholder
				// size (300 x 150) instead of its own, so it must carry its proportions.
				if ( ! preg_match( '/\sheight\s*=\s*["\']?\d/i', $tag ) && false === stripos( $tag, 'aspect-ratio' ) ) {
					$ratio = 'aspect-ratio:' . (int) $meta['width'] . '/' . (int) $meta['height'];
					if ( preg_match( '/\sstyle\s*=\s*(["\'])(.*?)\1/is', $tag, $st ) ) {
						$css = rtrim( trim( $st[2] ), ';' );
						$tag = str_replace( $st[0], ' style=' . $st[1] . ( '' === $css ? '' : $css . ';' ) . $ratio . $st[1], $tag );
					} else {
						$tag = preg_replace( '#\s*/?>$#', ' style="' . $ratio . '">', $tag, 1 );
					}
				}

				return preg_replace( '#\s*/?>$#', ' srcset="' . esc_attr( $srcset ) . '"' . $sizes . '>', $tag, 1 );
			},
			$html
		);

		self::save();
		return is_string( $out ) ? $out : $html;
	}

	/**
	 * The attachment a full-size address belongs to, remembered between requests.
	 *
	 * @param string $url
	 * @return int
	 */
	private static function attachment_id( $url ) {
		if ( null === self::$ids ) {
			$stored    = get_transient( self::CACHE_KEY );
			self::$ids = is_array( $stored ) ? $stored : array();
		}
		if ( isset( self::$ids[ $url ] ) ) {
			return (int) self::$ids[ $url ];
		}
		$id = (int) attachment_url_to_postid( $url );
		if ( ! $id && preg_match( '/\.(webp|avif)$/i', $url ) ) {
			// A WebP / AVIF copy of a JPG or PNG original: look the original up.
			foreach ( array( 'jpg', 'jpeg', 'png' ) as $ext ) {
				$id = (int) attachment_url_to_postid( preg_replace( '/\.(webp|avif)$/i', '.' . $ext, $url ) );
				if ( $id ) {
					break;
				}
			}
		}
		if ( count( self::$ids ) >= self::CACHE_MAX ) {
			self::$ids = array_slice( self::$ids, (int) ( self::CACHE_MAX / 2 ), null, true );
		}
		self::$ids[ $url ] = $id;
		self::$dirty       = true;
		return $id;
	}

	/**
	 * Reserve the space of images that carry no height.
	 *
	 * An `<img>` without both dimensions takes no room until its file arrives, and
	 * the text below it then jumps. For each such image whose file is on this site,
	 * the real proportions are added as an inline `aspect-ratio`. That reserves the
	 * space wherever CSS gives the image a width, and unlike a `height` attribute it
	 * cannot stretch a picture on a theme that sets a width without `height:auto`.
	 *
	 * @param string $html
	 * @return string
	 */
	public static function filter_dimensions( $html ) {
		if ( ! is_string( $html ) || false === stripos( $html, '<img' ) ) {
			return $html;
		}
		$out = preg_replace_callback(
			'#<img\b[^>]*>#i',
			function ( $m ) {
				$tag = $m[0];
				if ( preg_match( '/\sheight\s*=\s*["\']?\d/i', $tag ) || false !== stripos( $tag, 'aspect-ratio' ) ) {
					return $tag;
				}
				if ( ! preg_match( '/\ssrc\s*=\s*(["\'])(.*?)\1/is', $tag, $s ) ) {
					return $tag;
				}
				$size = self::local_size( html_entity_decode( trim( $s[2] ), ENT_QUOTES ) );
				if ( ! $size ) {
					return $tag;
				}
				$ratio = 'aspect-ratio:' . $size[0] . '/' . $size[1];
				if ( preg_match( '/\sstyle\s*=\s*(["\'])(.*?)\1/is', $tag, $st ) ) {
					$css = rtrim( trim( $st[2] ), ';' );
					$new = ' style=' . $st[1] . ( '' === $css ? '' : $css . ';' ) . $ratio . $st[1];
					return str_replace( $st[0], $new, $tag );
				}
				return preg_replace( '#\s*/?>$#', ' style="' . $ratio . '">', $tag, 1 );
			},
			$html
		);
		self::save();
		return is_string( $out ) ? $out : $html;
	}

	/**
	 * Pixel size of an image file that lives on this site, remembered between requests.
	 *
	 * @param string $src
	 * @return array|false [ width, height ]
	 */
	private static function local_size( $src ) {
		$bare = strtok( $src, '?#' );
		if ( ! $bare || ! preg_match( '/\.(jpe?g|png|gif|webp|avif)$/i', $bare ) ) {
			return false;
		}
		$home = wp_parse_url( site_url( '/' ) );
		$u    = wp_parse_url( $bare );
		if ( ! empty( $u['host'] ) && ( empty( $home['host'] ) || strtolower( $u['host'] ) !== strtolower( $home['host'] ) ) ) {
			return false; // another site's file
		}
		if ( empty( $u['path'] ) || '/' !== $u['path'][0] || false !== strpos( $u['path'], '..' ) ) {
			return false;
		}
		$root = isset( $home['path'] ) ? rtrim( $home['path'], '/' ) : '';
		$rel  = rawurldecode( $u['path'] );
		if ( '' !== $root ) {
			if ( 0 !== strpos( $rel, $root . '/' ) ) {
				return false;
			}
			$rel = substr( $rel, strlen( $root ) );
		}
		$file = rtrim( ABSPATH, '/\\' ) . $rel;

		if ( null === self::$ids ) {
			$stored    = get_transient( self::CACHE_KEY );
			self::$ids = is_array( $stored ) ? $stored : array();
		}
		$key = 'size:' . $rel;
		if ( isset( self::$ids[ $key ] ) ) {
			return self::$ids[ $key ] ? self::$ids[ $key ] : false;
		}
		$size = 0;
		if ( is_file( $file ) && is_readable( $file ) ) {
			$info = function_exists( 'wp_getimagesize' ) ? @wp_getimagesize( $file ) : @getimagesize( $file );
			if ( is_array( $info ) && ! empty( $info[0] ) && ! empty( $info[1] ) ) {
				$size = array( (int) $info[0], (int) $info[1] );
			}
		}
		if ( count( self::$ids ) >= self::CACHE_MAX ) {
			self::$ids = array_slice( self::$ids, (int) ( self::CACHE_MAX / 2 ), null, true );
		}
		self::$ids[ $key ] = $size;
		self::$dirty       = true;
		return $size ? $size : false;
	}

	private static function save() {
		if ( self::$dirty ) {
			// A miss is kept for a day only, so an image added to the library later is found.
			set_transient( self::CACHE_KEY, self::$ids, DAY_IN_SECONDS );
			self::$dirty = false;
		}
	}
}
endif;
