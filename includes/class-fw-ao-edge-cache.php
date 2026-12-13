<?php if ( ! defined( 'FW' ) ) {
	die( 'Forbidden' );
}

if ( ! class_exists( 'FW_AO_Edge_Cache' ) ) :

	/**
	 * Whole-page caching at the CDN, kept honest by an automatic cache clear.
	 *
	 * Everything else in this extension shortens what the browser has to do with a
	 * page. None of it shortens the wait for the page itself: WordPress still builds
	 * the HTML on every view, and on shared hosting that is routinely one to three
	 * seconds before the first byte. A CDN in front of the site can answer that
	 * request from a data centre near the visitor in a few tens of milliseconds - but
	 * only if it is allowed to keep the HTML, and only if somebody tells it when the
	 * HTML has changed. Those are the two jobs of this class:
	 *
	 * 1. MARK. On a page that is the same for every logged-out visitor, send a
	 *    Cache-Control header the CDN may act on (s-maxage). On every other
	 *    front-end response, send one that forbids it. Browsers are always told to
	 *    re-check (max-age=0), so a visitor never holds a stale page of their own;
	 *    only the shared copy lives for the chosen time.
	 *
	 * 2. CLEAR. When content changes - a page saved, a menu edited, Theme Settings
	 *    saved, a plugin updated - ask the CDN to drop its copies, once, at the end of
	 *    the request that made the change. Without this step a page cache is a trap:
	 *    the owner fixes a typo and keeps seeing the old page for hours.
	 *
	 * What it deliberately does NOT do:
	 *
	 * - It does not store pages on this server. The CDN is the cache.
	 * - It does not cache for logged-in users, for anyone holding a cart, session,
	 *   comment or password-protected-post cookie, for query-string URLs, for POSTs,
	 *   for 404 / search / preview / feed responses, or for a response that sets a
	 *   cookie. Each of those is a page that may differ per visitor.
	 * - It keeps the shared copy for 8 hours at most. A page carries security tokens
	 *   for logged-out visitors (form nonces) that WordPress honours for 12 to 24
	 *   hours; a copy older than that would serve forms that fail on submit.
	 *
	 * The CDN must also be told that HTML is eligible for caching and to skip the
	 * cache when a login / cart cookie is present; that is one rule on its side and
	 * is described in the documentation. Until that rule exists the headers sent
	 * here are harmless: the CDN ignores them.
	 *
	 * The clear request speaks the purge API of the CDN this was built against
	 * (zone id + bearer token). Another service can be plugged in with the
	 * `fw_ao_edge_cache_purge_request` filter, or the whole call replaced with
	 * `fw_ao_edge_cache_pre_purge`.
	 */
	class FW_AO_Edge_Cache {

		const STATUS_OPTION = 'fw_ao_edge_cache_status';
		const LOCK          = 'fw_ao_edge_cache_lock';
		const CRON_HOOK     = 'fw_ao_edge_cache_deferred_purge';
		const MAX_TTL       = 28800; // 8 hours - see the nonce note in the header

		/** @var array{ttl:int,zone:string,token:string} */
		private static $config = array( 'ttl' => 0, 'zone' => '', 'token' => '' );

		/** Set once something in this request changed what visitors see. */
		private static $flagged = '';

		/** Whether this response was marked cacheable (so skip() knows to undo it). */
		private static $marked = false;

		/** @var callable|null Returns true when the request matches the Exclude URLs list. */
		private static $excluded_cb = null;

		/**
		 * @param int           $ttl         Seconds the CDN may keep a page.
		 * @param string        $zone        The CDN's id for this site (zone id).
		 * @param string        $token       API token allowed to clear that zone's cache.
		 * @param callable|null $excluded_cb Whether this request is on the Exclude URLs list.
		 */
		public static function init( $ttl, $zone, $token, $excluded_cb = null ) {
			// wp-config.php constants win, so a token need not live in the database.
			if ( defined( 'FW_AO_CDN_ZONE' ) && FW_AO_CDN_ZONE ) {
				$zone = FW_AO_CDN_ZONE;
			}
			if ( defined( 'FW_AO_CDN_TOKEN' ) && FW_AO_CDN_TOKEN ) {
				$token = FW_AO_CDN_TOKEN;
			}

			self::$config = array(
				'ttl'   => max( 60, min( self::MAX_TTL, (int) $ttl ) ),
				'zone'  => preg_replace( '/[^a-zA-Z0-9]/', '', (string) $zone ),
				'token' => trim( (string) $token ),
			);
			self::$excluded_cb = is_callable( $excluded_cb ) ? $excluded_cb : null;

			// 1. Mark. Priority 0 on template_redirect: the main query is parsed (so
			// is_404() and friends answer), nothing has been printed yet.
			add_action( 'template_redirect', array( __CLASS__, '_mark' ), 0 );

			// 2. Clear. Every hook below only raises a flag; the one request to the
			// CDN goes out at shutdown, however many things the request changed.
			add_action( 'transition_post_status', array( __CLASS__, '_post_status' ), 10, 3 );
			add_action( 'before_delete_post', array( __CLASS__, '_post_deleted' ), 10, 1 );
			foreach ( array( 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ) as $hook ) {
				add_action( $hook, array( __CLASS__, '_post_meta' ), 10, 3 );
			}
			foreach ( array( 'created_term', 'edited_term', 'delete_term' ) as $hook ) {
				add_action( $hook, array( __CLASS__, '_term' ), 10, 3 );
			}
			add_action( 'wp_update_nav_menu', array( __CLASS__, '_flag_menu' ) );
			add_action( 'wp_delete_nav_menu', array( __CLASS__, '_flag_menu' ) );
			add_action( 'updated_option', array( __CLASS__, '_option' ), 10, 1 );
			add_action( 'added_option', array( __CLASS__, '_option' ), 10, 1 );
			add_action( 'switch_theme', array( __CLASS__, '_flag_code' ) );
			add_action( 'customize_save_after', array( __CLASS__, '_flag_code' ) );
			add_action( 'upgrader_process_complete', array( __CLASS__, '_flag_code' ) );
			add_action( 'activated_plugin', array( __CLASS__, '_flag_code' ) );
			add_action( 'deactivated_plugin', array( __CLASS__, '_flag_code' ) );
			add_action( 'fw_extensions_after_activation', array( __CLASS__, '_flag_code' ) );
			add_action( 'fw_extensions_after_deactivation', array( __CLASS__, '_flag_code' ) );
			add_action( 'transition_comment_status', array( __CLASS__, '_comment_status' ), 10, 3 );
			add_action( 'wp_insert_comment', array( __CLASS__, '_comment_new' ), 10, 2 );
			add_action( 'woocommerce_product_set_stock', array( __CLASS__, '_flag_stock' ) );
			add_action( 'woocommerce_variation_set_stock', array( __CLASS__, '_flag_stock' ) );

			// For other code: do_action( 'fw_ao_edge_cache_purge', 'why' ).
			add_action( 'fw_ao_edge_cache_purge', array( __CLASS__, 'flag' ), 10, 1 );

			add_action( 'shutdown', array( __CLASS__, '_shutdown' ), 5 );
			add_action( self::CRON_HOOK, array( __CLASS__, '_deferred' ) );
		}

		/** Called when the feature is switched off: drop a pending deferred clear. */
		public static function deactivate() {
			if ( wp_next_scheduled( self::CRON_HOOK ) ) {
				wp_clear_scheduled_hook( self::CRON_HOOK );
			}
		}

		/** Can a clear request be sent at all? */
		public static function can_purge() {
			// A zone id is 32 letters and digits. Anything else is a mistyped or
			// browser-autofilled value (a user name), and sending the token along
			// with it would be pointless.
			return 32 === strlen( self::$config['zone'] ) && '' !== self::$config['token'];
		}

		// ------------------------------------------------------------------
		// 1. Mark
		// ------------------------------------------------------------------

		/**
		 * Is THIS response the same for every logged-out visitor?
		 *
		 * @return bool
		 */
		public static function request_is_cacheable() {
			if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
				return false;
			}
			if ( ( defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE ) || ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) ) {
				return false;
			}
			$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( (string) $_SERVER['REQUEST_METHOD'] ) : 'GET';
			if ( 'GET' !== $method && 'HEAD' !== $method ) {
				return false;
			}
			if ( ! empty( $_GET ) || ! empty( $_SERVER['QUERY_STRING'] ) ) {
				return false; // a query string means a variant: search, preview, tracking, add-to-cart…
			}
			if ( is_user_logged_in() ) {
				return false;
			}
			if ( self::has_personal_cookie() ) {
				return false;
			}
			if ( is_404() || is_search() || is_preview() || is_feed() || is_trackback() || is_robots() || is_customize_preview() ) {
				return false;
			}
			if ( function_exists( 'post_password_required' ) && is_singular() && post_password_required() ) {
				return false;
			}
			// Shop pages that are personal by nature.
			if ( ( function_exists( 'is_cart' ) && is_cart() )
				|| ( function_exists( 'is_checkout' ) && is_checkout() )
				|| ( function_exists( 'is_account_page' ) && is_account_page() ) ) {
				return false;
			}
			if ( self::$excluded_cb && call_user_func( self::$excluded_cb ) ) {
				return false;
			}
			// A response that hands out a cookie is personal, whoever set it.
			foreach ( headers_list() as $header ) {
				if ( 0 === stripos( $header, 'Set-Cookie:' ) ) {
					return false;
				}
			}

			/**
			 * Last word on whether this page may be kept by the CDN.
			 *
			 * @param bool $cacheable
			 */
			return (bool) apply_filters( 'fw_ao_edge_cache_cacheable', true );
		}

		/** A cookie that means "this visitor may see a page of their own". */
		private static function has_personal_cookie() {
			if ( empty( $_COOKIE ) ) {
				return false;
			}
			$prefixes = array(
				'wordpress_logged_in',
				'wordpress_sec',
				'wp-postpass',
				'comment_author',
				'woocommerce_items_in_cart',
				'woocommerce_cart_hash',
				'wp_woocommerce_session',
			);
			/** @param string[] $prefixes Cookie-name prefixes that switch page caching off for a visitor. */
			$prefixes = (array) apply_filters( 'fw_ao_edge_cache_personal_cookies', $prefixes );
			foreach ( array_keys( $_COOKIE ) as $name ) {
				foreach ( $prefixes as $prefix ) {
					if ( 0 === strpos( (string) $name, (string) $prefix ) ) {
						return true;
					}
				}
			}
			return false;
		}

		/** @internal template_redirect:0 */
		public static function _mark() {
			if ( headers_sent() || is_admin() ) {
				return;
			}
			if ( self::request_is_cacheable() ) {
				self::$marked = true;
				$ttl          = self::$config['ttl'];
				// Browsers re-check every time; only the shared (CDN) copy lives for $ttl.
				header( 'Cache-Control: public, max-age=0, s-maxage=' . $ttl );
				header( 'CDN-Cache-Control: max-age=' . $ttl );
				header_remove( 'Pragma' );
				header_remove( 'Expires' );
			} else {
				self::send_private();
			}
		}

		/**
		 * Take back a "cacheable" mark later in the request - for a view that turned
		 * out not to be the page's settled form (e.g. the first, still-learning render
		 * of a page, which the next view will improve on). Works until output starts,
		 * which with the optimizer's output buffer is the very end of the page.
		 */
		public static function skip() {
			if ( ! self::$marked || headers_sent() ) {
				return;
			}
			self::$marked = false;
			self::send_private();
		}

		private static function send_private() {
			header( 'Cache-Control: private, no-cache, max-age=0' );
			header_remove( 'CDN-Cache-Control' );
		}

		// ------------------------------------------------------------------
		// 2. Clear
		// ------------------------------------------------------------------

		/**
		 * Ask for a cache clear at the end of this request.
		 *
		 * @param string $why Short reason, kept in the status line.
		 */
		public static function flag( $why = '' ) {
			if ( '' === self::$flagged ) {
				self::$flagged = is_string( $why ) && '' !== $why ? $why : 'change';
			}
		}

		/** Post types whose changes never show on the front end. */
		private static function post_type_matters( $type ) {
			if ( in_array( $type, array( 'revision', 'customize_changeset', 'oembed_cache', 'user_request', 'scheduled-action', 'shop_order', 'shop_order_refund', 'shop_coupon' ), true ) ) {
				return false;
			}
			$obj = get_post_type_object( $type );
			if ( ! $obj ) {
				return false;
			}
			// Viewable types, plus the ones that are not pages themselves but are drawn
			// on every page: menus, reusable blocks, templates, header / footer parts.
			$matters = is_post_type_viewable( $obj )
				|| in_array( $type, array( 'nav_menu_item', 'wp_block', 'wp_template', 'wp_template_part', 'wp_global_styles', 'wp_navigation', 'custom_css', 'up_header', 'up_footer', 'up_body' ), true );

			/**
			 * @param bool   $matters
			 * @param string $type
			 */
			return (bool) apply_filters( 'fw_ao_edge_cache_post_type_matters', $matters, $type );
		}

		/** @internal */
		public static function _post_status( $new, $old, $post ) {
			if ( 'publish' !== $new && 'publish' !== $old ) {
				return; // a draft being drafted changes nothing a visitor can see
			}
			if ( $post && self::post_type_matters( $post->post_type ) ) {
				self::flag( 'content: ' . $post->post_type . ' #' . $post->ID );
			}
		}

		/** @internal */
		public static function _post_deleted( $post_id ) {
			$post = get_post( $post_id );
			if ( $post && 'publish' === $post->post_status && self::post_type_matters( $post->post_type ) ) {
				self::flag( 'deleted: ' . $post->post_type . ' #' . $post->ID );
			}
		}

		/**
		 * Post meta. Page-builder content, custom fields and SEO values live here and
		 * can be saved without the post itself being touched.
		 *
		 * Guarded twice so a view counter cannot clear the cache on every visit:
		 * underscore-prefixed (internal) keys are ignored unless they are known
		 * content keys, and the change must come from someone allowed to edit the post.
		 *
		 * @internal
		 */
		public static function _post_meta( $meta_id, $post_id, $meta_key ) {
			if ( '' !== self::$flagged ) {
				return;
			}
			$key = (string) $meta_key;
			if ( '' === $key || '_edit_lock' === $key || '_edit_last' === $key ) {
				return;
			}
			if ( '_' === $key[0] && ! in_array( $key, array( '_thumbnail_id', '_wp_page_template', '_wp_attachment_image_alt', '_price', '_sale_price', '_regular_price', '_stock_status' ), true ) ) {
				return;
			}
			$post = get_post( $post_id );
			if ( ! $post || 'publish' !== $post->post_status || ! self::post_type_matters( $post->post_type ) ) {
				return;
			}
			if ( ! current_user_can( 'edit_post', $post->ID ) ) {
				return;
			}
			self::flag( 'content: ' . $post->post_type . ' #' . $post->ID );
		}

		/** @internal */
		public static function _term( $term_id, $tt_id = 0, $taxonomy = '' ) {
			$tax = $taxonomy ? get_taxonomy( $taxonomy ) : null;
			if ( $tax && ( ! empty( $tax->public ) || 'nav_menu' === $taxonomy ) ) {
				self::flag( 'term: ' . $taxonomy );
			}
		}

		/** @internal */
		public static function _flag_menu() {
			self::flag( 'menu' );
		}

		/** @internal */
		public static function _flag_code() {
			self::flag( 'theme / plugin change' );
		}

		/** @internal */
		public static function _flag_stock() {
			self::flag( 'stock' );
		}

		/**
		 * Options that change what every page looks like. Matched by name so the
		 * constant churn of transients and cron rows costs one string test each.
		 *
		 * @internal
		 */
		public static function _option( $option ) {
			if ( '' !== self::$flagged || ! is_string( $option ) || '' === $option ) {
				return;
			}
			if ( '_' === $option[0] || self::STATUS_OPTION === $option ) {
				return; // transients, site transients, internal rows
			}
			static $exact = array(
				'blogname', 'blogdescription', 'site_icon', 'permalink_structure', 'show_on_front',
				'page_on_front', 'page_for_posts', 'posts_per_page', 'sidebars_widgets', 'date_format',
				'time_format', 'WPLANG', 'stylesheet', 'template', 'category_base', 'tag_base',
			);
			$hit = in_array( $option, $exact, true )
				|| 0 === strpos( $option, 'theme_mods_' )
				|| 0 === strpos( $option, 'widget_' )
				|| 0 === strpos( $option, 'fw_theme_settings_options:' )
				|| 0 === strpos( $option, 'fw_ext_settings_options:' );

			/**
			 * @param bool   $hit    Whether a change to this option clears the page cache.
			 * @param string $option
			 */
			if ( apply_filters( 'fw_ao_edge_cache_option_matters', $hit, $option ) ) {
				self::flag( 'settings: ' . $option );
			}
		}

		/** @internal */
		public static function _comment_status( $new, $old, $comment ) {
			if ( 'approved' === $new || 'approved' === $old ) {
				self::flag( 'comment' );
			}
		}

		/** @internal */
		public static function _comment_new( $id, $comment ) {
			if ( $comment && isset( $comment->comment_approved ) && '1' === (string) $comment->comment_approved ) {
				self::flag( 'comment' );
			}
		}

		/** @internal shutdown:5 */
		public static function _shutdown() {
			if ( '' === self::$flagged || ! self::can_purge() ) {
				return;
			}
			$why           = self::$flagged;
			self::$flagged = '';

			// Several saves in a row (a bulk edit, an import) would each send a clear.
			// One is enough: while the lock holds, queue a single follow-up instead,
			// so the last change in the burst is still covered.
			if ( get_transient( self::LOCK ) ) {
				if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
					wp_schedule_single_event( time() + 20, self::CRON_HOOK );
				}
				return;
			}
			set_transient( self::LOCK, 1, 10 );

			// Let the person who saved get their response first where the server allows it.
			if ( function_exists( 'fastcgi_finish_request' ) && ! wp_doing_cron() ) {
				@fastcgi_finish_request();
			}
			self::purge( $why );
		}

		/** @internal cron */
		public static function _deferred() {
			if ( self::can_purge() ) {
				self::purge( 'queued changes' );
			}
		}

		/**
		 * Send the clear request now and record how it went.
		 *
		 * Tries this site's own pages first (so other sites sharing the CDN account
		 * keep their copies) and falls back to clearing everything when the CDN
		 * plan does not offer the narrower call.
		 *
		 * @param string $why
		 * @return array{ok:bool,message:string,scope:string,time:int,why:string}
		 */
		public static function purge( $why = 'manual' ) {
			$status = array( 'ok' => false, 'message' => '', 'scope' => '', 'time' => time(), 'why' => (string) $why );

			if ( ! self::can_purge() ) {
				$status['message'] = 'not configured';
				return $status;
			}

			/**
			 * Replace the whole call (another CDN, a host's own purge function).
			 * Return an array( 'ok' => bool, 'message' => string ) to short-circuit.
			 *
			 * @param null|array $result
			 * @param string     $why
			 */
			$pre = apply_filters( 'fw_ao_edge_cache_pre_purge', null, $why );
			if ( is_array( $pre ) ) {
				$status = array_merge( $status, $pre, array( 'time' => time(), 'why' => (string) $why ) );
				update_option( self::STATUS_OPTION, $status, false );
				if ( ! empty( $status['ok'] ) ) {
					do_action( 'fw_ao_edge_cache_purged', $status );
				}
				return $status;
			}

			$host   = (string) wp_parse_url( home_url(), PHP_URL_HOST );
			$bodies = array();
			if ( '' !== $host ) {
				$bodies['site'] = array( 'hosts' => array( $host ) );
			}
			$bodies['everything'] = array( 'purge_everything' => true );

			foreach ( $bodies as $scope => $body ) {
				$request = array(
					'url'  => 'https://api.cloudflare.com/client/v4/zones/' . rawurlencode( self::$config['zone'] ) . '/purge_cache',
					'args' => array(
						'method'  => 'POST',
						'timeout' => 8,
						'headers' => array(
							'Authorization' => 'Bearer ' . self::$config['token'],
							'Content-Type'  => 'application/json',
						),
						'body'    => wp_json_encode( $body ),
					),
				);
				/**
				 * The outgoing clear request. Point it at another service's purge API here.
				 *
				 * @param array  $request array( 'url' => string, 'args' => wp_remote_request args )
				 * @param string $scope   'site' | 'everything'
				 * @param array  $config  ttl / zone / token
				 */
				$request = apply_filters( 'fw_ao_edge_cache_purge_request', $request, $scope, self::$config );
				if ( empty( $request['url'] ) ) {
					continue;
				}

				$response = wp_remote_request( $request['url'], (array) $request['args'] );
				if ( is_wp_error( $response ) ) {
					$status['message'] = $response->get_error_message();
					break; // a network failure will not go better with a wider request
				}
				$code = (int) wp_remote_retrieve_response_code( $response );
				$json = json_decode( (string) wp_remote_retrieve_body( $response ), true );
				if ( $code >= 200 && $code < 300 && ( ! is_array( $json ) || ! isset( $json['success'] ) || $json['success'] ) ) {
					$status['ok']      = true;
					$status['scope']   = $scope;
					$status['message'] = 'cleared';
					break;
				}
				$error             = is_array( $json ) && ! empty( $json['errors'][0]['message'] ) ? (string) $json['errors'][0]['message'] : '';
				$status['message'] = 'HTTP ' . $code . ( '' !== $error ? ': ' . $error : '' );
				if ( 401 === $code || 403 === $code ) {
					// 403 can also mean "this call is not on your plan", so the wider
					// request is still worth one try; a bad token fails that too.
					if ( 401 === $code ) {
						break;
					}
				}
			}

			update_option( self::STATUS_OPTION, $status, false );
			if ( $status['ok'] ) {
				/**
				 * The CDN has dropped its copies of this site's pages.
				 *
				 * @param array $status ok / message / scope / time / why
				 */
				do_action( 'fw_ao_edge_cache_purged', $status );
			}
			return $status;
		}

		/**
		 * The last clear, for the settings screen.
		 *
		 * @return array|null
		 */
		public static function last_status() {
			$status = get_option( self::STATUS_OPTION );
			return is_array( $status ) && ! empty( $status['time'] ) ? $status : null;
		}
	}

endif;
