<?php if ( ! defined( 'FW' ) ) {
	die( 'Forbidden' );
}

if ( ! class_exists( 'FW_AO_Warm' ) ) :

	/**
	 * Fetch the site's main pages again after the page cache has been cleared.
	 *
	 * A cache clear leaves every page cold at once. The first visitor to each one
	 * then waits for WordPress to build it, and on a page this extension has not
	 * seen since the clear that first view is also the "learning" one: it is built
	 * before the page's stylesheet list is known, and is deliberately not kept by
	 * the CDN. So the unlucky visitor pays twice, and the second visitor pays once.
	 *
	 * This class takes both of those views off real people. Shortly after a
	 * successful clear it requests a short list of pages (the home page, every page
	 * linked from a menu, and any extra addresses from the settings) from the
	 * site's own public address, as an anonymous visitor would. A page that
	 * answers with its learning copy is requested once more, so what is left
	 * behind is the settled, cacheable page with its combined files already built.
	 *
	 * What it does NOT promise: a CDN keeps a separate copy at each of its
	 * locations, and this request arrives at the one nearest the web server. The
	 * work WordPress does (rebuilding the combined files, the per-page stylesheet,
	 * the code cache) is done for everyone; the stored copy is filled where the
	 * request landed, and everywhere when the CDN shares copies between its
	 * locations (tiered caching).
	 *
	 * Runs in WP-Cron, in small time-boxed batches, and never during the request
	 * that made the change.
	 */
	class FW_AO_Warm {

		const CRON_HOOK     = 'fw_ao_warm_pages';
		const QUEUE_OPTION  = 'fw_ao_warm_queue';
		const STATUS_OPTION = 'fw_ao_warm_status';

		/** Seconds to wait after a clear, so a burst of saves warms once and the CDN has let go of its copies. */
		const DELAY = 30;

		/** Most addresses warmed after one clear. */
		const MAX_URLS = 30;

		/** Seconds one cron run may spend fetching before it hands the rest to the next run. */
		const BUDGET = 20;

		/** @var string Extra addresses from the settings, one per line. */
		private static $extra = '';

		/**
		 * @param string $extra Extra paths or addresses to warm, one per line.
		 */
		public static function init( $extra = '' ) {
			self::$extra = (string) $extra;

			add_action( 'fw_ao_edge_cache_purged', array( __CLASS__, 'schedule' ), 10, 1 );
			add_action( self::CRON_HOOK, array( __CLASS__, 'run' ) );
		}

		/** Called when the feature is switched off: drop the pending run and its queue. */
		public static function deactivate() {
			if ( wp_next_scheduled( self::CRON_HOOK ) ) {
				wp_clear_scheduled_hook( self::CRON_HOOK );
			}
			if ( false !== get_option( self::QUEUE_OPTION, false ) ) {
				delete_option( self::QUEUE_OPTION );
			}
		}

		/**
		 * Queue a warm-up. Hooked to a successful cache clear; a second clear before
		 * the run starts simply pushes the run back and starts the list again.
		 *
		 * @param array|null $status The clear's result (unused, kept for the hook).
		 */
		public static function schedule( $status = null ) {
			$urls = self::urls();
			if ( empty( $urls ) ) {
				return;
			}
			update_option(
				self::QUEUE_OPTION,
				array(
					'urls'   => $urls,
					'total'  => count( $urls ),
					'ok'     => 0,
					'failed' => 0,
					'error'  => '',
				),
				false
			);
			wp_clear_scheduled_hook( self::CRON_HOOK );
			wp_schedule_single_event( time() + self::DELAY, self::CRON_HOOK );
		}

		/**
		 * The addresses to warm: the home page, every menu link that points at this
		 * site, then the extra lines from the settings.
		 *
		 * @return string[]
		 */
		public static function urls() {
			$home = home_url( '/' );
			$host = strtolower( (string) wp_parse_url( $home, PHP_URL_HOST ) );
			$list = array( $home );

			foreach ( (array) get_nav_menu_locations() as $menu_id ) {
				if ( ! $menu_id ) {
					continue;
				}
				$items = wp_get_nav_menu_items( $menu_id );
				foreach ( (array) $items as $item ) {
					if ( ! empty( $item->url ) ) {
						$list[] = (string) $item->url;
					}
				}
			}

			foreach ( preg_split( '/[\r\n]+/', self::$extra ) as $line ) {
				$line = trim( (string) $line );
				if ( '' === $line ) {
					continue;
				}
				// A path ("/pricing/") is the usual form; a full address is accepted too.
				$list[] = preg_match( '#^https?://#i', $line ) ? $line : home_url( '/' . ltrim( $line, '/' ) );
			}

			/**
			 * The addresses fetched after the page cache is cleared, before they are
			 * checked (same site, no query string) and cut to the limit.
			 *
			 * @param string[] $list
			 */
			$list = (array) apply_filters( 'fw_ao_warm_urls', $list );

			$clean = array();
			foreach ( $list as $url ) {
				$url   = (string) $url;
				$parts = wp_parse_url( $url );
				if ( empty( $parts['host'] ) || strtolower( $parts['host'] ) !== $host ) {
					continue; // another site, or a "#" / "tel:" / "mailto:" menu item
				}
				if ( ! empty( $parts['query'] ) ) {
					continue; // an address with a query string is never kept by the CDN
				}
				$url = strtok( $url, '#' );
				if ( is_string( $url ) && '' !== $url ) {
					$clean[ untrailingslashit( strtolower( $url ) ) ] = $url;
				}
			}

			/** @param int $max Most addresses warmed after one clear. */
			$max = max( 1, (int) apply_filters( 'fw_ao_warm_max', self::MAX_URLS ) );

			return array_slice( array_values( $clean ), 0, $max );
		}

		/** @internal cron */
		public static function run() {
			$queue = get_option( self::QUEUE_OPTION );
			if ( ! is_array( $queue ) || empty( $queue['urls'] ) || ! is_array( $queue['urls'] ) ) {
				delete_option( self::QUEUE_OPTION );
				return;
			}

			$started = time();
			while ( ! empty( $queue['urls'] ) && ( time() - $started ) < self::BUDGET ) {
				$url    = (string) array_shift( $queue['urls'] );
				$result = self::fetch( $url );
				// The first view after a clear can be the learning copy, which the
				// CDN is told not to keep. One more request leaves the settled page.
				if ( $result['ok'] && ! $result['cacheable'] ) {
					$result = self::fetch( $url );
				}
				if ( $result['ok'] ) {
					$queue['ok']++;
				} else {
					$queue['failed']++;
					$queue['error'] = $result['message'];
				}
				// Saved after every page, so a run cut short by the server loses nothing.
				update_option( self::QUEUE_OPTION, $queue, false );
			}

			$left = count( $queue['urls'] );
			update_option(
				self::STATUS_OPTION,
				array(
					'time'   => time(),
					'total'  => (int) $queue['total'],
					'ok'     => (int) $queue['ok'],
					'failed' => (int) $queue['failed'],
					'left'   => $left,
					'error'  => (string) $queue['error'],
				),
				false
			);

			if ( $left > 0 ) {
				wp_schedule_single_event( time() + 1, self::CRON_HOOK );
			} else {
				delete_option( self::QUEUE_OPTION );
			}
		}

		/**
		 * Request one page the way an anonymous visitor would.
		 *
		 * @param string $url
		 * @return array{ok:bool,cacheable:bool,message:string}
		 */
		private static function fetch( $url ) {
			$args = array(
				'timeout'     => 15,
				'redirection' => 2,
				'cookies'     => array(),
				'user-agent'  => 'Mozilla/5.0 (compatible; UnysonPlus-Cache-Warmer)',
				'headers'     => array( 'Accept' => 'text/html,application/xhtml+xml' ),
			);
			/**
			 * The warm-up request (wp_remote_get arguments).
			 *
			 * @param array  $args
			 * @param string $url
			 */
			$args     = (array) apply_filters( 'fw_ao_warm_request_args', $args, $url );
			$response = wp_remote_get( $url, $args );

			if ( is_wp_error( $response ) ) {
				return array( 'ok' => false, 'cacheable' => false, 'message' => $response->get_error_message() );
			}
			$code = (int) wp_remote_retrieve_response_code( $response );
			if ( $code < 200 || $code >= 300 ) {
				return array( 'ok' => false, 'cacheable' => false, 'message' => 'HTTP ' . $code . ' ' . $url );
			}
			$cache_control = wp_remote_retrieve_header( $response, 'cache-control' );
			if ( is_array( $cache_control ) ) {
				$cache_control = implode( ', ', $cache_control );
			}

			return array(
				'ok'        => true,
				'cacheable' => false !== stripos( (string) $cache_control, 's-maxage' ),
				'message'   => '',
			);
		}

		/**
		 * The last warm-up, for the settings screen.
		 *
		 * @return array|null
		 */
		public static function last_status() {
			$status = get_option( self::STATUS_OPTION );
			return is_array( $status ) && ! empty( $status['time'] ) ? $status : null;
		}

		/** How many pages a queued warm-up that has not started yet will fetch (0 when none is queued). */
		public static function queued() {
			$queue = get_option( self::QUEUE_OPTION );
			return ( is_array( $queue ) && ! empty( $queue['urls'] ) && wp_next_scheduled( self::CRON_HOOK ) ) ? count( $queue['urls'] ) : 0;
		}
	}

endif;
