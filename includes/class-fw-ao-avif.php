<?php if ( ! defined( 'FW' ) ) { die( 'Forbidden' ); }

/**
 * "Serve AVIF images" (Asset Optimizer → General).
 *
 * AVIF is the newer of the two modern photo formats and beats WebP by a useful
 * margin: measured on a real 1024x683 photograph, JPEG q82 was 100.8 KB, WebP q80
 * was 61.0 KB and AVIF q60 was 43.9 KB - 56% under the JPEG and 28% under the WebP.
 *
 * It is NOT built the way "Serve WebP images" is, and the difference is deliberate.
 * WebP encodes fast enough to do a few copies while a page is being rendered: the
 * same photo took 64.7 ms. AVIF took 1,786.9 ms - 27.6x longer. Converting "a few
 * per page view" the way WebP does would therefore add about seven seconds to one
 * visitor's page load, which is the opposite of what this extension is for. So:
 *
 *   - Nothing is ever encoded while a front-end page is rendered, or while an upload
 *     is being processed. Both paths only ever ENQUEUE.
 *   - A WP-Cron job drains the queue in the background under a time budget, and then
 *     walks the existing library with a cursor so an old site catches up by itself.
 *   - `wp fw-ao avif` converts in bulk from the command line when waiting is not
 *     wanted.
 *   - The front end only ever SERVES an AVIF that already exists on disk.
 *
 * Serving uses <picture> rather than swapping the URL the way WebP does, because
 * AVIF support is not universal (Safari gained it in 16.4, well after WebP). A
 * swapped URL would hand an AVIF to a browser that cannot show it. <picture> lets
 * the browser choose, and - unlike deciding from the request's Accept header - the
 * resulting HTML is the same for everyone, so it stays safe to put behind a page
 * cache or a CDN.
 *
 * The originals and any WebP copies are untouched, so switching the option off goes
 * straight back to them. An AVIF that does not come out smaller than the file it
 * would replace is discarded, with a ".noavif" marker so it is not retried forever.
 */
if ( ! class_exists( 'FW_AO_Avif' ) ) :
class FW_AO_Avif {

	/** The cron hook that drains the queue. */
	const CRON_HOOK = 'fw_ao_avif_tick';

	/** Attachment ids waiting to be converted (uploads, and anything asked for by hand). */
	const QUEUE_OPTION = 'fw_ao_avif_queue';

	/**
	 * Individual files waiting to be converted.
	 *
	 * The theme's responsive crops (uploads/unysonplus/image-crops/...) are written by
	 * fw_image_crop_renditions() and are NOT attachment files, so the attachment walk
	 * never reaches them - and on a page built with the builder they are most of what
	 * is actually on screen. They come through here instead.
	 */
	const PATH_QUEUE_OPTION = 'fw_ao_avif_path_queue';

	/** How far the sweep of the crops directory has got (a file name). */
	const SWEEP_OPTION = 'fw_ao_avif_sweep';

	/** How far the walk through the existing library has got. */
	const CURSOR_OPTION = 'fw_ao_avif_cursor';

	/** The quality the copies on disk were encoded at, and when that last changed. */
	const QUALITY_OPTION = 'fw_ao_avif_quality_state';

	/** Don't let the queue option grow without bound; the cursor walk catches the rest. */
	const QUEUE_MAX = 500;

	/** @var array url => avif url|false */
	private static $url_cache = array();

	/** @var array|null */
	private static $upload_dir = null;

	/** Source formats an AVIF copy can be made from. */
	const SOURCE_RE = '/\.(jpe?g|png|webp)$/i';

	/**
	 * Whether this server can write AVIF at all.
	 *
	 * GD gained imageavif() in PHP 8.1, and only when libavif was compiled in, so
	 * this is genuinely absent on a lot of hosting.
	 *
	 * @return bool
	 */
	public static function supported() {
		if ( function_exists( 'imageavif' ) ) {
			return true;
		}
		return class_exists( 'Imagick' ) && in_array( 'AVIF', (array) \Imagick::queryFormats( 'AVIF' ), true );
	}

	/**
	 * Why AVIF is unavailable, for the settings screen. Empty string when it works.
	 *
	 * @return string
	 */
	public static function unsupported_reason() {
		if ( self::supported() ) {
			return '';
		}
		if ( version_compare( PHP_VERSION, '8.1', '<' ) ) {
			return sprintf(
				/* translators: %s: the PHP version running on the server. */
				__( 'This server runs PHP %s. Writing AVIF needs PHP 8.1 or newer (or ImageMagick built with AVIF support), so this setting has no effect here.', 'fw' ),
				PHP_VERSION
			);
		}
		return __( 'This server\'s image library was not built with AVIF support, so this setting has no effect here. Your host can add it by rebuilding PHP\'s GD extension with libavif, or by installing ImageMagick with AVIF support.', 'fw' );
	}

	public static function init() {
		if ( ! self::supported() ) {
			return;
		}

		// Enqueue only - never encode - when an upload finishes or a crop is written.
		add_filter( 'wp_generate_attachment_metadata', array( __CLASS__, 'on_attachment_metadata' ), 25, 2 );
		add_action( 'fw_image_rendition_saved', array( __CLASS__, 'enqueue_path' ) );
		add_action( 'delete_attachment', array( __CLASS__, 'on_delete_attachment' ) );

		// The background worker.
		add_filter( 'cron_schedules', array( __CLASS__, 'cron_schedule' ) );
		add_action( self::CRON_HOOK, array( __CLASS__, 'run_cron' ) );

		// Only ever schedule from a context that is already doing admin-ish work; a
		// front-end request should not be writing options just to arm a timer.
		$may_schedule = is_admin() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI );
		if ( $may_schedule && ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + 60, 'fw_ao_five_minutes', self::CRON_HOOK );
		}
	}

	/** Remove the scheduled job when the option is switched off or the extension deactivated. */
	public static function deactivate() {
		$ts = wp_next_scheduled( self::CRON_HOOK );
		while ( $ts ) {
			wp_unschedule_event( $ts, self::CRON_HOOK );
			$ts = wp_next_scheduled( self::CRON_HOOK );
		}
	}

	/** @internal */
	public static function cron_schedule( $schedules ) {
		if ( ! isset( $schedules['fw_ao_five_minutes'] ) ) {
			$schedules['fw_ao_five_minutes'] = array(
				'interval' => 5 * MINUTE_IN_SECONDS,
				'display'  => __( 'Every five minutes (Asset Optimizer)', 'fw' ),
			);
		}
		return $schedules;
	}

	/* ---------------------------------------------------------------- encoding */

	/**
	 * Write the AVIF copy of one image file. True when a usable copy exists afterwards.
	 *
	 * Slow by nature - budget about two seconds per call. Never call this from a
	 * front-end request.
	 *
	 * @param string $path
	 * @return bool
	 */
	public static function make( $path ) {
		$path = (string) $path;
		if ( ! preg_match( self::SOURCE_RE, $path ) || ! is_readable( $path ) ) {
			return false;
		}
		$out = self::twin_path( $path );
		if ( $out === $path ) {
			return false;
		}
		// "Stale" also covers "encoded before the quality was last changed", so changing
		// the setting actually re-makes what is already on disk.
		if ( file_exists( $out ) && filemtime( $out ) >= max( filemtime( $path ), self::quality_changed_at() ) ) {
			return true;
		}
		// The "not worth it" marker goes stale the same way: it records the verdict for
		// one quality (and one source file). After either changes, try again once.
		$mark = $path . '.noavif';
		if ( file_exists( $mark ) ) {
			if ( filemtime( $mark ) >= max( filemtime( $path ), self::quality_changed_at() ) ) {
				return false;
			}
			@unlink( $mark );
		}

		$editor = wp_get_image_editor( $path );
		if ( is_wp_error( $editor ) || ! $editor->supports_mime_type( 'image/avif' ) ) {
			return false;
		}

		// Set the quality through the filter, not $editor->set_quality(): save()
		// re-derives it whenever the output format differs from the source's, which it
		// always does here, so a value set beforehand is thrown away. (The same trap
		// cost the WebP copies their quality setting for a long time - see
		// FW_AO_Webp::make().)
		$quality = self::quality();
		$set_q   = function ( $q, $mime = '' ) use ( $quality ) {
			return ( '' === $mime || 'image/avif' === $mime ) ? $quality : $q;
		};
		add_filter( 'wp_editor_set_quality', $set_q, PHP_INT_MAX, 2 );
		$saved = $editor->save( $out, 'image/avif' );
		remove_filter( 'wp_editor_set_quality', $set_q, PHP_INT_MAX );

		if ( is_wp_error( $saved ) || ! file_exists( $out ) ) {
			@touch( $path . '.noavif' );
			return false;
		}

		// Keep it only when it beats what would otherwise be served. With "Serve WebP
		// images" also on that is the WebP copy, not the JPEG, so compare against the
		// smallest existing candidate rather than against the source alone.
		$beat = filesize( $path );
		$webp = preg_replace( self::SOURCE_RE, '.webp', $path );
		if ( $webp !== $path && file_exists( $webp ) ) {
			$beat = min( $beat, filesize( $webp ) );
		}
		if ( filesize( $out ) >= $beat ) {
			@unlink( $out );
			@touch( $path . '.noavif' );
			return false;
		}
		return true;
	}

	/**
	 * The AVIF encoder quality to use.
	 *
	 * AVIF numbers are not JPEG or WebP numbers: 60 here is roughly WebP 80 to look at.
	 *
	 * @return int 1-100
	 */
	public static function quality() {
		$ext = function_exists( 'fw_ext' ) ? fw_ext( 'asset-optimizer' ) : null;
		$set = ( $ext && method_exists( $ext, 'avif_quality_setting' ) ) ? (int) $ext->avif_quality_setting() : 0;
		$q   = $set > 0 ? $set : 60;

		/** Filters the AVIF encoder quality (1-100). */
		$q = (int) apply_filters( 'fw:ext:asset-optimizer:avif_quality', $q );

		return max( 1, min( 100, $q ) );
	}

	/** When the quality last changed, as a timestamp. */
	private static function quality_changed_at() {
		$state = get_option( self::QUALITY_OPTION, array() );
		$state = is_array( $state ) ? $state : array();
		$q     = self::quality();

		if ( ! isset( $state['quality'] ) || (int) $state['quality'] !== $q ) {
			$state = array( 'quality' => $q, 'changed_at' => time() );
			update_option( self::QUALITY_OPTION, $state, false );
		}

		return isset( $state['changed_at'] ) ? (int) $state['changed_at'] : 0;
	}

	/** photo.jpg / photo.webp → photo.avif */
	private static function twin_path( $path ) {
		return preg_replace( self::SOURCE_RE, '.avif', $path );
	}

	/* ------------------------------------------------------------------- queue */

	/**
	 * Put an attachment in the queue. Cheap: no encoding happens here.
	 *
	 * @param int $attachment_id
	 */
	public static function enqueue( $attachment_id ) {
		$attachment_id = (int) $attachment_id;
		if ( $attachment_id <= 0 ) {
			return;
		}
		$queue = get_option( self::QUEUE_OPTION, array() );
		$queue = is_array( $queue ) ? $queue : array();
		if ( in_array( $attachment_id, $queue, true ) || count( $queue ) >= self::QUEUE_MAX ) {
			return; // already waiting, or the cursor walk will reach it anyway
		}
		$queue[] = $attachment_id;
		update_option( self::QUEUE_OPTION, $queue, false );
	}

	/** @internal Uploads and re-crops enqueue; they never encode. */
	public static function on_attachment_metadata( $meta, $attachment_id ) {
		self::enqueue( $attachment_id );
		return $meta;
	}

	/**
	 * Put one file in the queue - used for the theme's responsive crops, which are
	 * not attachment files. Cheap: no encoding happens here.
	 *
	 * @param string $path
	 */
	public static function enqueue_path( $path ) {
		$path = (string) $path;
		if ( '' === $path || ! preg_match( self::SOURCE_RE, $path ) ) {
			return;
		}
		$queue = get_option( self::PATH_QUEUE_OPTION, array() );
		$queue = is_array( $queue ) ? $queue : array();
		if ( in_array( $path, $queue, true ) || count( $queue ) >= self::QUEUE_MAX ) {
			return; // already waiting, or the directory sweep will reach it anyway
		}
		$queue[] = $path;
		update_option( self::PATH_QUEUE_OPTION, $queue, false );
	}

	/**
	 * @internal The cron callback.
	 *
	 * Guarded so the encoder can only ever run from a real cron request or WP-CLI.
	 * The hook is only fired by cron today, but a twenty-second job that could be
	 * triggered from a page view is exactly the failure this class exists to avoid,
	 * so it is worth making impossible rather than unlikely.
	 */
	public static function run_cron() {
		if ( ! wp_doing_cron() && ! ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return;
		}
		self::run_queue();
	}

	/**
	 * Convert up to a time budget: the explicit queue first, then the library walk.
	 *
	 * @param int|null $budget Seconds. Null uses the filtered default.
	 * @return array { converted:int, attachments:int, queue_left:int, checked:int, done:bool }
	 */
	public static function run_queue( $budget = null ) {
		if ( ! self::supported() ) {
			return array( 'converted' => 0, 'attachments' => 0, 'queue_left' => 0, 'checked' => 0, 'done' => true );
		}
		/** Filters how many seconds one AVIF background run may spend encoding. */
		$budget = null === $budget ? (int) apply_filters( 'fw:ext:asset-optimizer:avif_budget_seconds', 12 ) : (int) $budget;
		$budget = max( 1, $budget );
		$until  = microtime( true ) + $budget;

		$converted = 0;
		$done_atts = 0;
		$checked   = 0; // files or attachments looked at: tells a caller the run moved on

		// 0. Individual files waiting (the theme's responsive crops).
		$paths = get_option( self::PATH_QUEUE_OPTION, array() );
		$paths = is_array( $paths ) ? $paths : array();
		while ( $paths && microtime( true ) < $until ) {
			$p = (string) array_shift( $paths );
			if ( self::make( $p ) ) {
				$converted++;
			}
			$checked++;
			update_option( self::PATH_QUEUE_OPTION, $paths, false );
		}

		// 1. Anything explicitly waiting (new uploads first).
		$queue = get_option( self::QUEUE_OPTION, array() );
		$queue = is_array( $queue ) ? $queue : array();
		while ( $queue && microtime( true ) < $until ) {
			$id         = (int) array_shift( $queue );
			$complete   = true;
			$converted += self::convert_attachment( $id, $until, $complete );
			$checked++;
			if ( ! $complete ) {
				// Out of time part-way through its sizes: keep it first in line, so the
				// next run finishes it. Dropping it here left pages with some widths in
				// AVIF and some not, and an image is only served as AVIF with all of them.
				array_unshift( $queue, $id );
				update_option( self::QUEUE_OPTION, $queue, false );
				break;
			}
			$done_atts++;
			update_option( self::QUEUE_OPTION, $queue, false );
		}

		// 2. The theme's crops directory, before the library walk: these files belong to
		//    no attachment, and on a builder-built page they are most of what is on
		//    screen, so converting them is what a visitor actually notices.
		$sweep_done = true;
		if ( microtime( true ) < $until ) {
			$swept      = self::sweep_crops( $until );
			$converted += $swept['converted'];
			$checked   += $swept['checked'];
			$sweep_done = $swept['done'];
		}

		// 3. Then walk the existing library, oldest id first, remembering where we got to.
		$done = false;
		if ( microtime( true ) < $until ) {
			global $wpdb;
			$cursor = (int) get_option( self::CURSOR_OPTION, 0 );
			while ( microtime( true ) < $until ) {
				$id = (int) $wpdb->get_var( $wpdb->prepare(
					"SELECT ID FROM {$wpdb->posts}
					 WHERE post_type = 'attachment' AND ID > %d
					   AND post_mime_type IN ('image/jpeg','image/png','image/webp')
					 ORDER BY ID ASC LIMIT 1",
					$cursor
				) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				if ( ! $id ) {
					$done = true;
					break;
				}
				$complete   = true;
				$converted += self::convert_attachment( $id, $until, $complete );
				$checked++;
				if ( ! $complete ) {
					break; // the cursor stays before it: the next run finishes its sizes
				}
				$done_atts++;
				$cursor = $id;
				update_option( self::CURSOR_OPTION, $cursor, false );
			}
		}

		return array(
			'converted'   => $converted,
			'attachments' => $done_atts,
			'queue_left'  => count( $queue ) + count( $paths ),
			'checked'     => $checked,
			'done'        => $done && $sweep_done,
		);
	}

	/** The directory the theme writes its responsive crops into. */
	private static function crops_dir() {
		if ( function_exists( 'fw_upw_uploads_dir' ) ) {
			$d = fw_upw_uploads_dir( 'image-crops' );
			if ( ! empty( $d['path'] ) ) {
				return $d['path'];
			}
		}
		$up = wp_get_upload_dir();
		return $up['basedir'] . '/unysonplus/image-crops';
	}

	/**
	 * Convert crops that have no AVIF twin yet, remembering the last name handled so
	 * the next run carries on rather than re-checking from the top.
	 *
	 * @param float $until microtime deadline
	 * @return array { converted:int, checked:int, done:bool }
	 */
	private static function sweep_crops( $until ) {
		$dir = self::crops_dir();
		if ( ! is_dir( $dir ) ) {
			return array( 'converted' => 0, 'checked' => 0, 'done' => true );
		}
		$after     = (string) get_option( self::SWEEP_OPTION, '' );
		$converted = 0;
		$checked   = 0;
		$last      = $after;
		$seen_any  = false;

		$names = scandir( $dir );
		if ( false === $names ) {
			return array( 'converted' => 0, 'checked' => 0, 'done' => true );
		}
		sort( $names );
		foreach ( $names as $name ) {
			if ( '.' === $name || '..' === $name || ! preg_match( self::SOURCE_RE, $name ) ) {
				continue;
			}
			if ( '' !== $after && strcmp( $name, $after ) <= 0 ) {
				continue; // handled on an earlier run
			}
			$seen_any = true;
			if ( microtime( true ) >= $until ) {
				break;
			}
			if ( self::make( $dir . '/' . $name ) ) {
				$converted++;
			}
			$checked++;
			$last = $name;
			update_option( self::SWEEP_OPTION, $last, false );
		}

		// Nothing left after the cursor: the sweep is complete for now. Reset it so a
		// later run picks up crops written since (new crops also enqueue themselves).
		$done = ! $seen_any;
		if ( $done && '' !== $after ) {
			update_option( self::SWEEP_OPTION, '', false );
		}
		return array( 'converted' => $converted, 'checked' => $checked, 'done' => $done );
	}

	/**
	 * Convert every file of one attachment, stopping if the budget runs out mid-way
	 * (the next run picks the rest up, because make() skips what already exists).
	 *
	 * @param int        $attachment_id
	 * @param float|null $until    microtime deadline
	 * @param bool|null  $complete Set to false when the deadline cut it short, else true.
	 * @return int files written
	 */
	public static function convert_attachment( $attachment_id, $until = null, &$complete = null ) {
		$made     = 0;
		$complete = true;
		$first    = true;
		foreach ( self::attachment_files( $attachment_id ) as $f ) {
			// Always look at one file, so a run that starts an attachment moves it on
			// even when the deadline is already close.
			if ( ! $first && null !== $until && microtime( true ) >= $until ) {
				$complete = false;
				break;
			}
			$first = false;
			if ( self::make( $f ) ) {
				$made++;
			}
		}
		return $made;
	}

	/** How much is still to do, for the settings screen. */
	public static function pending_count() {
		global $wpdb;
		$queue  = get_option( self::QUEUE_OPTION, array() );
		$queue  = is_array( $queue ) ? count( $queue ) : 0;
		$paths  = get_option( self::PATH_QUEUE_OPTION, array() );
		$queue += is_array( $paths ) ? count( $paths ) : 0;
		$cursor = (int) get_option( self::CURSOR_OPTION, 0 );
		$left   = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$wpdb->posts}
			 WHERE post_type = 'attachment' AND ID > %d
			   AND post_mime_type IN ('image/jpeg','image/png','image/webp')",
			$cursor
		) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $queue + $left;
	}

	/** Every file of an attachment: the original plus each generated size. */
	private static function attachment_files( $attachment_id ) {
		$file = get_attached_file( $attachment_id );
		if ( ! $file ) {
			return array();
		}
		$meta  = wp_get_attachment_metadata( $attachment_id );
		$files = array( $file );
		if ( ! empty( $meta['original_image'] ) ) {
			$files[] = dirname( $file ) . '/' . $meta['original_image'];
		}
		if ( ! empty( $meta['sizes'] ) && is_array( $meta['sizes'] ) ) {
			foreach ( $meta['sizes'] as $size ) {
				if ( ! empty( $size['file'] ) ) {
					$files[] = dirname( $file ) . '/' . $size['file'];
				}
			}
		}
		return array_unique( $files );
	}

	/** @internal Remove the AVIF copies (and markers) together with the attachment. */
	public static function on_delete_attachment( $attachment_id ) {
		foreach ( self::attachment_files( $attachment_id ) as $f ) {
			foreach ( array( self::twin_path( $f ), $f . '.noavif' ) as $x ) {
				if ( $x !== $f && is_file( $x ) ) {
					@unlink( $x );
				}
			}
		}
	}

	/* ----------------------------------------------------------------- serving */

	/**
	 * The AVIF URL for an uploads image URL when the copy already exists, else false.
	 * Never encodes.
	 *
	 * @param string $url
	 * @return string|false
	 */
	public static function existing_url( $url ) {
		if ( ! is_string( $url ) || ! preg_match( self::SOURCE_RE, strtok( $url, '?#' ) ) ) {
			return false;
		}
		if ( array_key_exists( $url, self::$url_cache ) ) {
			return self::$url_cache[ $url ];
		}
		if ( null === self::$upload_dir ) {
			self::$upload_dir = wp_get_upload_dir();
		}
		$base   = preg_replace( '#^https?:#i', '', self::$upload_dir['baseurl'] );
		$bare   = preg_replace( '#^https?:#i', '', strtok( $url, '?#' ) );
		$result = false;
		if ( 0 === strpos( $bare, $base . '/' ) ) {
			$path = self::$upload_dir['basedir'] . rawurldecode( substr( $bare, strlen( $base ) ) );
			$twin = self::twin_path( $path );
			if ( $twin !== $path && file_exists( $twin ) && filemtime( $twin ) >= @filemtime( $path ) ) {
				$result = preg_replace( self::SOURCE_RE, '.avif', strtok( $url, '?#' ) );
			}
		}
		return self::$url_cache[ $url ] = $result;
	}

	/**
	 * Wrap every eligible <img> on the finished page in a <picture> that offers AVIF
	 * first. Called from the extension's existing output buffer.
	 *
	 * A <picture> that is already in the markup keeps its sources; each one without
	 * a type gets an AVIF source in front of it (see picture_sources()).
	 *
	 * @param string $html
	 * @return string
	 */
	public static function filter_buffer( $html ) {
		if ( ! is_string( $html ) || false === stripos( $html, '<img' ) ) {
			return $html;
		}
		return preg_replace_callback(
			'#<picture\b[^>]*>.*?</picture>|<img\b[^>]*>#is',
			array( __CLASS__, 'wrap_img' ),
			$html
		);
	}

	/**
	 * Offer the AVIF copy for background images written in a style attribute (a
	 * section's background photo). An <img> can be wrapped in a <picture>; a CSS
	 * background cannot, so it gets a second declaration with image-set(): browsers
	 * that understand it choose by type, the rest keep the first declaration.
	 * A hero photo is usually the largest picture on a page, and it was the one
	 * image that never got its AVIF copy.
	 *
	 * @param string $html
	 * @return string
	 */
	public static function filter_backgrounds( $html ) {
		if ( ! is_string( $html ) || false === stripos( $html, 'background-image' ) ) {
			return $html;
		}
		return preg_replace_callback(
			'#(\sstyle\s*=\s*")([^"]*background-image\s*:[^"]*)(")#i',
			function ( $m ) {
				if ( false !== stripos( $m[2], 'image-set(' ) ) {
					return $m[0];
				}
				$out = '';
				foreach ( explode( ';', $m[2] ) as $decl ) {
					$out .= ( '' === $out ? '' : ';' ) . $decl;
					if ( ! preg_match( '#^\s*background-image\s*:(.*)$#is', $decl, $d ) ) {
						continue;
					}
					$swapped = 0;
					$value   = preg_replace_callback(
						'#url\(\s*([\'"]?)([^\'")\s]+)\1\s*\)#i',
						function ( $u ) use ( &$swapped ) {
							$src  = html_entity_decode( $u[2], ENT_QUOTES );
							$avif = self::existing_url( $src );
							if ( ! $avif ) {
								return $u[0];
							}
							$swapped++;
							$type = preg_match( '#\.png$#i', strtok( $src, '?#' ) ) ? 'image/png' : 'image/jpeg';
							return "image-set(url('" . esc_attr( $avif ) . "') type('image/avif'), url('" . esc_attr( $src ) . "') type('" . $type . "'))";
						},
						$d[1]
					);
					if ( $swapped ) {
						$out .= ';background-image:' . $value;
					}
				}
				return $m[1] . $out . $m[3];
			},
			$html
		);
	}

	/**
	 * Turn a srcset value into its AVIF twin.
	 *
	 * A width whose AVIF copy is missing (the encoder kept the original because the
	 * copy came out no smaller, or the copy is not made yet) is left out, and the
	 * rest are still offered. The largest candidate must have its copy, though: a
	 * browser chooses from the AVIF source alone, so without the largest one a wide
	 * screen would get a smaller picture stretched. Returns false then, and when no
	 * candidate has a copy.
	 *
	 * @param string $srcset
	 * @return string|false
	 */
	private static function avif_srcset( $srcset ) {
		$parts    = array();
		$top      = -1.0;
		$top_avif = false;
		foreach ( explode( ',', $srcset ) as $candidate ) {
			$candidate = trim( $candidate );
			if ( '' === $candidate ) {
				continue;
			}
			$bits = preg_split( '/\s+/', $candidate, 2 );
			$desc = isset( $bits[1] ) ? trim( $bits[1] ) : '';
			$rank = preg_match( '/^([0-9]*\.?[0-9]+)[wx]$/i', $desc, $d ) ? (float) $d[1] : 1.0;
			$avif = self::existing_url( html_entity_decode( $bits[0], ENT_QUOTES ) );
			if ( $rank > $top ) {
				$top      = $rank;
				$top_avif = false !== $avif;
			} elseif ( $rank === $top && false !== $avif ) {
				$top_avif = true;
			}
			if ( false !== $avif ) {
				$parts[] = trim( $avif . ' ' . $desc );
			}
		}
		return ( $parts && $top_avif ) ? implode( ', ', $parts ) : false;
	}

	/**
	 * A <picture> written by hand (a different picture for phones, say) keeps its
	 * sources and their order. Each source that names no type, and the <img> itself,
	 * gets an AVIF source placed just before it with the same media and sizes, so
	 * the author's choice of picture stands and only the file format changes.
	 *
	 * @param string $picture The whole <picture> block.
	 * @return string
	 */
	private static function picture_sources( $picture ) {
		if ( false !== stripos( $picture, 'image/avif' ) ) {
			return $picture;
		}
		return preg_replace_callback(
			'#<source\b[^>]*>|<img\b[^>]*>#i',
			function ( $t ) {
				$tag    = $t[0];
				$is_img = 0 === stripos( $tag, '<img' );
				if ( ! $is_img && preg_match( '/\stype\s*=/i', $tag ) ) {
					return $tag;
				}
				$srcset = '';
				if ( preg_match( '/\ssrcset\s*=\s*(["\'])(.*?)\1/is', $tag, $s ) ) {
					$srcset = $s[2];
				} elseif ( $is_img && preg_match( '/\ssrc\s*=\s*(["\'])(.*?)\1/is', $tag, $c ) ) {
					$srcset = $c[2];
				}
				$avif = '' === $srcset ? false : self::avif_srcset( $srcset );
				if ( false === $avif ) {
					return $tag;
				}
				$extra = '';
				foreach ( $is_img ? array( 'sizes' ) : array( 'media', 'sizes' ) as $attr ) {
					if ( preg_match( '/\s' . $attr . '\s*=\s*(["\'])(.*?)\1/is', $tag, $a ) ) {
						$extra .= ' ' . $attr . '="' . esc_attr( html_entity_decode( $a[2], ENT_QUOTES ) ) . '"';
					}
				}
				return '<source type="image/avif" srcset="' . esc_attr( $avif ) . '"' . $extra . '>' . $tag;
			},
			$picture
		);
	}

	/** @internal */
	public static function wrap_img( $m ) {
		$tag = $m[0];
		if ( 0 !== stripos( $tag, '<img' ) ) {
			return self::picture_sources( $tag );
		}

		// Prefer srcset, so the AVIF source offers the widths that have a copy.
		$avif_srcset = '';
		if ( preg_match( '/\ssrcset\s*=\s*(["\'])(.*?)\1/is', $tag, $s ) && '' !== trim( $s[2] ) ) {
			$avif_srcset = self::avif_srcset( $s[2] );
			if ( false === $avif_srcset ) {
				return $tag; // no copy of the largest width: keep the original set
			}
		}
		if ( '' === $avif_srcset ) {
			if ( ! preg_match( '/\ssrc\s*=\s*(["\'])(.*?)\1/is', $tag, $c ) ) {
				return $tag;
			}
			$avif = self::existing_url( $c[2] );
			if ( false === $avif ) {
				return $tag;
			}
			$avif_srcset = $avif;
		}

		$sizes = '';
		if ( preg_match( '/\ssizes\s*=\s*(["\'])(.*?)\1/is', $tag, $z ) ) {
			$sizes = ' sizes="' . esc_attr( $z[2] ) . '"';
		}

		return '<picture><source type="image/avif" srcset="' . esc_attr( $avif_srcset ) . '"' . $sizes . '>' . $tag . '</picture>';
	}
}
endif;
