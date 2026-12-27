<?php if ( ! defined( 'FW' ) ) {
	die( 'Forbidden' );
}

// Standalone, dependency-free CSS/JS minifiers (extracted for testability).
require_once __DIR__ . '/includes/class-fw-ao-minifier.php';
require_once __DIR__ . '/includes/class-fw-ao-webp.php';
require_once __DIR__ . '/includes/class-fw-ao-avif.php';
require_once __DIR__ . '/includes/class-fw-ao-avif-cli.php';
require_once __DIR__ . '/includes/class-fw-ao-subsizes.php';
require_once __DIR__ . '/includes/class-fw-ao-srcset.php';
require_once __DIR__ . '/includes/class-fw-ao-delay.php';
require_once __DIR__ . '/includes/class-fw-ao-purger.php';
require_once __DIR__ . '/includes/class-fw-ao-speculation.php';
require_once __DIR__ . '/includes/class-fw-ao-edge-cache.php';
require_once __DIR__ . '/includes/class-fw-ao-warm.php';
require_once __DIR__ . '/includes/class-fw-ao-fonts.php';
require_once __DIR__ . '/includes/class-fw-ao-first-paint.php';

class FW_Extension_Asset_Optimizer extends FW_Extension {

	const KNOWN_CSS_HANDLES_OPTION = 'fw_ext_asset_optimizer_known_css_handles';
	const KNOWN_JS_HANDLES_OPTION  = 'fw_ext_asset_optimizer_known_js_handles';
	const CSS_EXCLUDED_OPTION      = 'fw_ext_asset_optimizer_css_excluded';
	const COMBINED_CSS_HANDLE      = 'unysonplus-asset-optimizer-css';
	const COMBINED_JS_HANDLE       = 'unysonplus-asset-optimizer-js';
	const CACHE_SUBDIR             = 'unysonplus/asset-optimizer';
	const DISCOVERY_QUERY_ARG      = 'fw_asset_optimizer_discover';
	const NOPURGE_QUERY_ARG        = 'fw_ao_nopurge';
	const HTACCESS_MARKER          = 'UnysonPlus Asset Optimizer';
	const PAGE_HANDLES_PREFIX      = 'fw_ao_pg_';
	const PAGE_HANDLES_MAX         = 120;
	const DISCOVERY_TOKEN_PREFIX   = 'fw_ao_discover_';
	const SIGMAP_CSS_OPTION        = 'fw_ext_asset_optimizer_css_sigmap';
	const SIGMAP_JS_OPTION         = 'fw_ext_asset_optimizer_js_sigmap';
	const SIGMAP_MAX               = 400;
	// Hard ceiling on the combined-file cache directory, in megabytes.
	const CACHE_MAX_MB             = 256;
	const SEEN_CSS_OPTION          = 'fw_ext_asset_optimizer_css_handles_seen';
	const SEEN_JS_OPTION           = 'fw_ext_asset_optimizer_js_handles_seen';
	// Days a discovered handle may go unseen before it is dropped from the map.
	const HANDLE_STALE_DAYS        = 14;
	const MIGRATION_OPTION         = 'fw_ext_asset_optimizer_migrated_v1';
	const AUTOLOAD_FIX_OPTION      = 'fw_ext_asset_optimizer_autoload_v2';
	const ACTION_CLEAR_CACHE       = 'fw_asset_optimizer_clear_cache';
	const ACTION_RESCAN            = 'fw_asset_optimizer_rescan';
	const ACTION_CLEAR_EDGE        = 'fw_asset_optimizer_clear_edge';
	const NONCE_ACTION             = 'fw_asset_optimizer_maintenance';

	// Dedicated settings page under the Unyson+ menu.
	const PARENT_SLUG    = 'fw-extensions';
	const PAGE_SLUG      = 'fw-asset-optimizer';
	const CAPABILITY     = 'manage_options';
	const SETTINGS_NONCE = 'fw_ext_asset_optimizer_save';

	/** @var string|null Hook suffix returned by add_submenu_page() for the settings page. */
	private $settings_hook_suffix = null;

	/**
	 * Handles that have been combined into the combined CSS file on this request.
	 * The style_loader_tag filter uses this to suppress any <link> the rest
	 * of WordPress tries to print for them (including late re-enqueues from
	 * shortcode rendering).
	 *
	 * @var array<string, true>
	 */
	private $absorbed_css_handles = array();

	/**
	 * Script handles folded into the combined JS file on this request. The
	 * script_loader_tag filter uses this to blank each original <script src>
	 * tag so its code isn't loaded twice.
	 *
	 * @var array<string, true>
	 */
	private $absorbed_js_handles = array();

	/**
	 * Whether to add `defer` to the combined JS bundle's <script> tag this
	 * request (set from the opt-in setting when the bundle is enqueued).
	 *
	 * @var bool
	 */
	private $defer_combined_js = false;

	/**
	 * @internal
	 */
	public function _init() {
		$this->maybe_migrate();
		$this->maybe_fix_autoload();

		// Maintenance hooks (admin / cron context). Auto-purge the cache when the
		// active asset set can change, plus the settings-page action buttons.
		add_action( 'switch_theme', array( $this, 'purge_all' ) );
		add_action( 'activated_plugin', array( $this, 'purge_all' ) );
		add_action( 'deactivated_plugin', array( $this, 'purge_all' ) );
		add_action( 'upgrader_process_complete', array( $this, 'purge_all' ) );
		add_action( 'admin_post_' . self::ACTION_CLEAR_CACHE, array( $this, 'handle_clear_cache' ) );
		// The safety net for a font copy the page view itself could not make (see FW_AO_Fonts::want()).
		add_action( FW_AO_Fonts::CRON_HOOK, array( $this, '_fetch_local_fonts' ) );
		add_action( 'admin_post_' . self::ACTION_RESCAN, array( $this, 'handle_rescan' ) );
		add_action( 'admin_post_' . self::ACTION_CLEAR_EDGE, array( $this, 'handle_clear_edge' ) );

		if ( is_admin() ) {
			// Dedicated settings page under the Unyson+ menu. Registered before the
			// early return below, which only skips the frontend combining hooks.
			add_action( 'admin_menu', array( $this, '_action_admin_menu' ), 30 );
			add_filter( 'fw_unysonplus_admin_submenu_order', array( $this, '_filter_submenu_order' ) );

			// ONE settings URL, not two. The Extensions manager hands every
			// extension that ships settings-options.php a generic settings screen
			// at fw-extensions&sub-page=extension&extension=<name>. We also
			// register our own page, which renders the SAME options plus the tab
			// strip, cache stats and the Clear cache / Re-scan actions - so the
			// generic one was a second, poorer door to the same room, and any
			// settings-page work had to be done twice to keep them in step.
			// Redirecting (rather than suppressing) keeps old bookmarks and the
			// manager's own "Settings" link working, and lands them on the page
			// that actually has the controls.
			add_action( 'admin_init', array( $this, '_redirect_manager_settings_page' ) );

			// When the Extensions-manager settings form saves our options, recompute
			// the persisted CSS-exclusion list (the dedicated settings page does the
			// same in _maybe_save_settings). Both entry points write to the same store,
			// so both must keep the derived exclusion list in sync.
			add_action( 'fw_extension_settings_form_saved:' . $this->get_name(), array( $this, '_after_manager_settings_saved' ) );

			// Report safelist entries PCRE cannot compile. Without this the only
			// symptom of a typo is CSS quietly going missing on the front end.
			add_action( 'admin_notices', array( $this, '_safelist_error_notice' ) );
		}

		// Fill in intermediate image sizes an import never generated (opt-in), so a
		// srcset has something between the smallest size and the full original.
		if ( ! empty( $this->general_setting( 'generate_image_sizes', false ) ) ) {
			FW_AO_Subsizes::init();
			add_action( 'attachment_updated', array( 'FW_AO_Subsizes', 'on_attachment_updated' ) );
		}
		// Serve WebP images (opt-in). Registered in every context: copies are made on
		// upload (admin / REST) and swapped in on the front end.
		if ( ! empty( $this->general_setting( 'webp_images', false ) ) ) {
			FW_AO_Webp::init();
		}
		// Serve AVIF images (opt-in). Unlike WebP this NEVER encodes during a request -
		// AVIF is ~27x slower to encode, so conversion runs on cron instead and the front
		// end only serves copies that already exist. See FW_AO_Avif's header.
		if ( ! empty( $this->general_setting( 'avif_images', false ) ) ) {
			FW_AO_Avif::init();
		} else {
			// Switched off: stop the background job rather than leaving it scheduled.
			if ( is_admin() && wp_next_scheduled( FW_AO_Avif::CRON_HOOK ) ) {
				FW_AO_Avif::deactivate();
			}
		}

		// Whole-page caching at the CDN, with the automatic clear on content changes
		// (opt-in). Registered in every context: the page marking runs on the front
		// end, the change hooks fire in the admin, in REST and in cron.
		if ( ! empty( $this->general_setting( 'edge_cache', false ) ) ) {
			FW_AO_Edge_Cache::init(
				(int) $this->general_setting( 'edge_cache_ttl', 14400 ),
				(string) $this->general_setting( 'edge_cache_zone', '' ),
				(string) $this->general_setting( 'edge_cache_token', '' ),
				array( $this, '_edge_cache_request_excluded' )
			);
		} elseif ( is_admin() ) {
			FW_AO_Edge_Cache::deactivate();
		}

		// Fetch the main pages again after each cache clear (opt-in), so the first
		// visitor does not wait for WordPress to rebuild them. Only with the page
		// cache on: a successful clear is what starts it.
		if ( ! empty( $this->general_setting( 'edge_cache', false ) ) && ! empty( $this->general_setting( 'edge_cache_warm', false ) ) ) {
			FW_AO_Warm::init( (string) $this->general_setting( 'edge_cache_warm_urls', '' ) );
		} elseif ( is_admin() ) {
			FW_AO_Warm::deactivate();
		}

		// Instant navigation (opt-in via the mode setting; 'auto' leaves core alone).
		// Registered in every context because the filters it adds are only consulted
		// while a front-end page is being rendered, and core itself decides when that
		// applies - it disables speculative loading for logged-in users outright.
		FW_AO_Speculation::init(
			(string) $this->general_setting( 'speculative_mode', 'auto' ),
			(string) $this->general_setting( 'speculative_eagerness', 'auto' ),
			(string) $this->general_setting( 'speculative_exclude', '' ),
			(bool) $this->general_setting( 'speculative_skip_sensitive', true ),
			(bool) $this->general_setting( 'page_transitions', false )
		);

		// Encoder quality for the theme's generated image crops. The crop pipeline
		// lives in core (framework/includes/image-crops.php) and defaults to 82 on
		// its own; this only surfaces the knob in the settings UI. Registered in
		// every context, because crops are generated on demand from wherever the
		// image is first rendered.
		add_filter( 'fw_image_crop_quality', array( $this, '_filter_image_crop_quality' ) );

		// Keep the WebP encoder at the SAME quality as the source it is copying.
		//
		// These two were independent, and that made them fight: WebP was always
		// written at 80 while a crop could be written at anything. Set Image
		// quality to 55 and the q80 WebP came out LARGER than the q55 JPEG, so it
		// was discarded and a `.nowebp` marker written - turning WebP delivery off
		// for that image entirely, and permanently, which is the opposite of what
		// asking for smaller images should do. At equal quality a WebP is
		// reliably smaller than the JPEG, so tying them keeps the copy winning.
		add_filter( 'fw:ext:asset-optimizer:webp_quality', array( $this, '_filter_image_crop_quality' ) );

		if ( is_admin() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return;
		}

		// Priority 99999 (PHP_INT_MAX-ish, well after the usual 9999 orderers):
		// the active theme can re-order stylesheets via dependencies at
		// wp_enqueue_scripts:9999 (UnysonPlus' parent theme does exactly this to
		// build its parent-style -> presets -> hf-custom -> child cascade). We
		// MUST run after that so our dependency-resolved capture reflects the
		// theme's intended order; otherwise the combined file bakes in the wrong
		// cascade and breaks layouts (e.g. the header).
		// Drop admin-only stylesheets (opt-in). At 99998, i.e. BEFORE the combiner
		// below: the capture at 99999 must see the list as it will actually be
		// printed, or the dequeued handles would still be baked into the bundle.
		add_action( 'wp_enqueue_scripts', array( $this, 'dequeue_admin_assets' ), 99998 );
		add_action( 'wp', array( $this, 'drop_emoji' ), 1 );

		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_combined_css' ), 99999 );

		// Combine eligible footer scripts. Same late priority so registrations,
		// dependencies and any theme ordering are all in place; works off the
		// live, dependency-resolved script list because JS execution order is
		// significant.
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_combined_js' ), 99999 );

		// Unused-CSS purging (opt-in). This has to run on the FINISHED page, not
		// at enqueue time: the combined file is built at wp_enqueue_scripts:99999,
		// long before the body renders, so at that point there is no DOM to scan.
		// So we buffer the whole response, scan the rendered HTML for the classes
		// and ids it actually contains, write a purged copy of the bundle keyed by
		// that fingerprint, and rewrite the <link> href in the buffered HTML to
		// point at it. First view of a given page shape generates the file; every
		// later view is a cache hit and does no CSS work at all.
		// One buffer, several passes. Purging and the LCP preload both need the
		// finished HTML, so they share a single ob_start rather than nesting two.
		if ( $this->purge_enabled() || $this->preload_lcp_enabled() || $this->hoist_styles_enabled()
			|| $this->critical_css_enabled() || $this->inline_small_css_enabled()
			|| $this->first_paint_enabled()
			|| $this->avif_enabled() || $this->async_font_css_enabled() || $this->local_fonts_enabled() || $this->responsive_images_enabled() || $this->image_dimensions_enabled() || $this->delay_js_enabled() ) {
			add_action( 'template_redirect', array( $this, 'start_purge_buffer' ), 1 );
		}

		// A stylesheet seen for the first time is moved to where it will sit from
		// the next view on (see mark_new_css_tag()). Registered after the buffer
		// above, so it starts inside it and its pass runs first.
		add_action( 'template_redirect', array( $this, 'start_new_css_buffer' ), 1 );

		// Leave sections below the first screen unrendered until the visitor nears them (opt-in).
		if ( $this->lazy_render_enabled() ) {
			add_action( 'wp_head', array( $this, 'print_lazy_render_css' ), 99 );
		}

		// Warm the below-the-fold images once the page is done loading (opt-in).
		if ( $this->warm_images_enabled() ) {
			add_action( 'wp_footer', array( $this, 'print_image_warmer' ), 99 );
		}

		// Final safety net: at shutdown, remember every handle that was enqueued
		// or printed during this request - including handles enqueued late by
		// shortcodes during content rendering.
		add_action( 'shutdown', array( $this, 'remember_all_seen_css_handles' ), 0 );
		add_action( 'shutdown', array( $this, 'remember_all_seen_js_handles' ), 0 );

		// Suppress any <link> tag for a handle we've absorbed into the combined
		// file - regardless of whether it was enqueued before or after our hook,
		// printed in head or footer, or re-enqueued during shortcode rendering.
		add_filter( 'style_loader_tag', array( $this, 'suppress_absorbed_css_tag' ), 0, 2 );

		// Blank the <script src> tag for any handle folded into the combined JS.
		add_filter( 'script_loader_tag', array( $this, 'suppress_absorbed_js_tag' ), 0, 2 );

		// Force a fresh render for the internal discovery crawl - but ONLY for a
		// request carrying a valid one-time token (set by discover_handles()).
		// Without this gate any anonymous visitor could append the query arg to
		// bypass full-page caching on every request (a cheap cache-buster / DoS
		// amplifier). The loopback crawl has no login session, so the token - not
		// a capability check - is what authorises it.
		if ( isset( $_GET[ self::DISCOVERY_QUERY_ARG ] ) ) {
			$token = sanitize_text_field( wp_unslash( $_GET[ self::DISCOVERY_QUERY_ARG ] ) );
			if ( $token !== '' && get_transient( self::DISCOVERY_TOKEN_PREFIX . $token ) ) {
				delete_transient( self::DISCOVERY_TOKEN_PREFIX . $token ); // single use
				if ( ! defined( 'DONOTCACHEPAGE' ) ) {
					define( 'DONOTCACHEPAGE', true );
				}
				nocache_headers();
			}
		}
	}

	/* ---------------------------------------------------------------------
	 * Dedicated settings page (Unyson+ → Asset Optimizer)
	 *
	 * The extension already exposes its settings through the Extensions-manager
	 * settings form (the "Settings" link on its card). This adds a first-class
	 * menu item that renders the SAME settings-options.php options and saves to
	 * the SAME store, so both entry points stay in sync.
	 * ------------------------------------------------------------------- */

	public static function get_page_url() {
		return admin_url( 'admin.php?page=' . self::PAGE_SLUG );
	}

	/**
	 * @internal
	 * Slot this page right after "Component Presets" in the shared Unyson+
	 * submenu order (the Post Types extension owns the actual sort).
	 *
	 * @param string[] $order
	 * @return string[]
	 */
	public function _filter_submenu_order( $order ) {
		if ( ! is_array( $order ) || in_array( self::PAGE_SLUG, $order, true ) ) {
			return $order;
		}
		$pos = array_search( 'fw-component-presets', $order, true );
		if ( false === $pos ) {
			$order[] = self::PAGE_SLUG; // unknown anchor: append at the end
		} else {
			array_splice( $order, $pos + 1, 0, self::PAGE_SLUG );
		}
		return $order;
	}

	/**
	 * @internal
	 */
	/**
	 * @internal
	 * Send the Extensions-manager's generic settings screen for THIS extension to
	 * our own settings page, so there is exactly one Asset Optimizer settings URL.
	 *
	 * Only the settings view is redirected: the manager's other sub-pages for this
	 * extension (docs, activate/deactivate, install) are left alone, and so is
	 * every other extension's settings screen.
	 */
	public function _redirect_manager_settings_page() {
		if ( ! is_admin() || wp_doing_ajax() ) {
			return;
		}
		if ( ! isset( $_GET['page'], $_GET['sub-page'], $_GET['extension'] ) ) {
			return;
		}
		if ( 'fw-extensions' !== $_GET['page'] || 'extension' !== $_GET['sub-page'] ) {
			return;
		}
		if ( $this->get_name() !== $_GET['extension'] ) {
			return;
		}
		// The manager's per-extension view has a `docs` tab alongside `settings`;
		// only the settings one duplicates our page.
		$tab = isset( $_GET['tab'] ) ? $_GET['tab'] : 'settings';
		if ( 'settings' !== $tab ) {
			return;
		}
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return; // let the manager render its own permission error
		}

		wp_safe_redirect( self::get_page_url(), 302 );
		exit;
	}

	public function _action_admin_menu() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}

		$this->settings_hook_suffix = add_submenu_page(
			self::PARENT_SLUG,
			__( 'Asset Optimizer Settings', 'fw' ), // page title (browser <title>)
			__( 'Asset Optimizer', 'fw' ),          // menu label
			self::CAPABILITY,
			self::PAGE_SLUG,
			array( $this, 'render_settings_page' )
		);

		if ( $this->settings_hook_suffix ) {
			// Save before any output so we can PRG-redirect.
			add_action( 'load-' . $this->settings_hook_suffix, array( $this, '_maybe_save_settings' ) );
			add_action( 'admin_enqueue_scripts', array( $this, '_enqueue_settings_static' ) );
		}
	}

	/**
	 * @internal
	 * Enqueue the Unyson option-editor assets (every option type's JS/CSS, plus the
	 * postbox toggle handling). The page itself uses native WordPress nav-tabs, so
	 * no extra tab stylesheet is needed.
	 *
	 * @param string $hook Current admin page hook suffix.
	 */
	public function _enqueue_settings_static( $hook ) {
		if ( $hook !== $this->settings_hook_suffix ) {
			return;
		}

		fw()->backend->enqueue_options_static( $this->get_settings_options() );
	}

	/**
	 * @internal
	 * Save handler — runs on the page's `load-` hook, before any output.
	 * Mirrors the Extensions-manager settings-form save (merge over existing
	 * values, then write the whole store back).
	 */
	public function _maybe_save_settings() {
		if ( 'POST' !== ( isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : '' ) ) {
			return;
		}
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}
		check_admin_referer( self::SETTINGS_NONCE );

		$before = (array) fw_get_db_ext_settings_option( $this->get_name() );
		$values = array_merge(
			$before,
			fw_get_options_values_from_input( $this->get_settings_options() )
		);

		fw_set_db_ext_settings_option( $this->get_name(), null, $values );

		// Persist which CSS handles are excluded (see recompute_css_exclusions).
		$this->recompute_css_exclusions( $values );

		// Apply (or withdraw) the static-asset cache policy to wp-content/.htaccess.
		$this->sync_static_cache_htaccess( ! empty( $values['static_cache_headers'] ) );

		wp_safe_redirect( add_query_arg( 'fw-saved', '1', self::get_page_url() ) );
		exit;
	}

	/**
	 * @internal
	 * Recompute the CSS-exclusion list after the Extensions-manager settings
	 * form saves our options (the dedicated page handles its own save above).
	 *
	 * @param array $options_before_save Unused; passed by the Unyson hook.
	 */
	public function _after_manager_settings_saved( $options_before_save = array() ) {
		$this->recompute_css_exclusions();
		$this->sync_static_cache_htaccess();
	}

	/**
	 * @internal
	 * Render the standalone settings page.
	 *
	 * Uses NATIVE WordPress nav-tabs + one metabox-holder `box` postbox per tab —
	 * identical to the Convert / Post Types / Custom Fields pages — rather than the
	 * option framework's own jQuery-UI tab chrome (which rendered an out-of-place
	 * double border). settings-options.php nests each tab's fields in a box → group,
	 * so we just split off the top-level `tab` entries and render each tab's inner
	 * options (the box) inside its own panel.
	 */
	public function render_settings_page() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}

		$schema = $this->get_settings_options();
		$values = (array) fw_get_db_ext_settings_option( $this->get_name() );

		// Show each CSS checkbox as checked unless the handle is on the persisted
		// exclusion list, so the panel mirrors what actually combines (the saved
		// `css_handles` map alone can't represent a handle discovered since the
		// last save). Null = legacy/never-saved: leave the saved map as-is.
		$css_display = $this->get_css_display_values( array_keys( $this->get_known_css_handles() ) );
		if ( null !== $css_display ) {
			$values['css_handles'] = $css_display;
		}

		// Collect the top-level `tab` entries (skip the apply_filters before/after
		// placeholder arrays).
		$tabs = array();
		foreach ( (array) $schema as $key => $entry ) {
			if ( is_array( $entry ) && isset( $entry['type'] ) && 'tab' === $entry['type'] ) {
				$tabs[ $key ] = $entry;
			}
		}
		?>
		<div class="wrap fw-ext-asset-optimizer">
			<h1 class="wp-heading-inline"><?php esc_html_e( 'Asset Optimizer Settings', 'fw' ); ?></h1>
			<p class="description">
				<?php esc_html_e( 'Combine enqueued frontend CSS and JavaScript into single minified, cached files to cut HTTP requests and payload size. Every detected asset is listed on its tab — tick the ones to merge.', 'fw' ); ?>
			</p>

			<?php if ( isset( $_GET['fw-saved'] ) ) : ?>
				<div class="notice notice-success is-dismissible">
					<p><?php esc_html_e( 'Settings saved.', 'fw' ); ?></p>
				</div>
			<?php endif; ?>

			<?php if ( isset( $_GET['fw-ao-notice'] ) && 'cleared' === $_GET['fw-ao-notice'] ) : ?>
				<div class="notice notice-success is-dismissible">
					<p><?php echo esc_html( ( ! empty( $this->general_setting( 'edge_cache', false ) ) && FW_AO_Edge_Cache::can_purge() ) ? __( 'Combined file cache cleared, and Cloudflare told to clear its copies.', 'fw' ) : __( 'Combined file cache cleared.', 'fw' ) ); ?></p>
				</div>
			<?php elseif ( isset( $_GET['fw-ao-notice'] ) && 'edge-cleared' === $_GET['fw-ao-notice'] ) : ?>
				<div class="notice notice-success is-dismissible">
					<p><?php esc_html_e( 'Cloudflare cache cleared. The next visit to each page fetches a fresh copy.', 'fw' ); ?></p>
				</div>
			<?php elseif ( isset( $_GET['fw-ao-notice'] ) && 'edge-failed' === $_GET['fw-ao-notice'] ) : ?>
				<div class="notice notice-error is-dismissible">
					<p><?php esc_html_e( 'Cloudflare did not clear the cache. The reason is in the status line at the bottom of this screen.', 'fw' ); ?></p>
				</div>
			<?php elseif ( isset( $_GET['fw-ao-notice'] ) && 'rescanned' === $_GET['fw-ao-notice'] ) : ?>
				<div class="notice notice-success is-dismissible">
					<p><?php esc_html_e( 'Frontend re-scanned — the asset lists below are now up to date.', 'fw' ); ?></p>
				</div>
			<?php endif; ?>

			<h2 class="nav-tab-wrapper fw-ao-tabs" style="margin:.4em 0 1.4em">
				<?php $first = true; foreach ( $tabs as $tab_id => $tab ) : ?>
					<a href="#<?php echo esc_attr( $tab_id ); ?>"
					   class="nav-tab<?php echo $first ? ' nav-tab-active' : ''; ?>"
					   data-tab="<?php echo esc_attr( $tab_id ); ?>"><?php echo esc_html( isset( $tab['title'] ) ? $tab['title'] : $tab_id ); ?></a>
				<?php $first = false; endforeach; ?>
			</h2>

			<form method="post" action="">
				<?php wp_nonce_field( self::SETTINGS_NONCE ); ?>
				<?php $first = true; foreach ( $tabs as $tab_id => $tab ) :
					$inner = ( isset( $tab['options'] ) && is_array( $tab['options'] ) ) ? $tab['options'] : array();
					?>
					<div class="fw-ao-panel<?php echo $first ? ' is-active' : ''; ?>" id="panel-<?php echo esc_attr( $tab_id ); ?>">
						<?php echo fw()->backend->render_options( $inner, $values ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
					</div>
				<?php $first = false; endforeach; ?>
				<p class="submit">
					<button type="submit" class="button button-primary"><?php esc_html_e( 'Save Changes', 'fw' ); ?></button>
				</p>
			</form>

			<?php
			$stats   = $this->get_cache_stats();
			$kb      = $stats['bytes'] > 0 ? size_format( $stats['bytes'], 1 ) : '0 KB';
			// With the Cloudflare page cache connected, "Clear cache" also clears Cloudflare,
			// so the button and its help text say so.
			$edge_on = ! empty( $this->general_setting( 'edge_cache', false ) ) && FW_AO_Edge_Cache::can_purge();
			?>
			<div class="fw-ao-maintenance" style="margin-top:1.5em;padding-top:1em;border-top:1px solid #dcdcde">
				<?php
				if ( ! empty( $this->general_setting( 'edge_cache', false ) ) ) :
					$edge = FW_AO_Edge_Cache::last_status();
					?>
					<p style="margin:0 0 .6em">
						<strong><?php esc_html_e( 'Cloudflare page cache', 'fw' ); ?>:</strong>
						<?php
						if ( ! FW_AO_Edge_Cache::can_purge() ) {
							esc_html_e( 'pages are marked cacheable, but the automatic clear is off until a valid zone ID (32 letters and digits) and an API token are saved on the Caching tab.', 'fw' );
						} elseif ( ! $edge ) {
							esc_html_e( 'ready. Nothing has needed clearing yet.', 'fw' );
						} elseif ( ! empty( $edge['ok'] ) ) {
							printf(
								/* translators: 1: time ago, 2: what was cleared, 3: what triggered it */
								esc_html__( 'last cleared %1$s ago (%2$s), after: %3$s.', 'fw' ),
								esc_html( human_time_diff( (int) $edge['time'] ) ),
								'site' === $edge['scope'] ? esc_html__( 'this site', 'fw' ) : esc_html__( 'the whole zone', 'fw' ),
								esc_html( (string) $edge['why'] )
							);
						} else {
							printf(
								/* translators: 1: time ago, 2: error text */
								'<span style="color:#b32d2e">' . esc_html__( 'the last clear, %1$s ago, FAILED: %2$s. Visitors may see old pages until it works; check the zone ID and the token.', 'fw' ) . '</span>',
								esc_html( human_time_diff( (int) $edge['time'] ) ),
								esc_html( (string) $edge['message'] )
							);
						}
						?>
					</p>
					<?php
					if ( ! empty( $this->general_setting( 'edge_cache_warm', false ) ) ) :
						$warm   = FW_AO_Warm::last_status();
						$queued = FW_AO_Warm::queued();
						?>
						<p style="margin:0 0 .6em">
							<strong><?php esc_html_e( 'Page warm-up', 'fw' ); ?>:</strong>
							<?php
							if ( $queued > 0 ) {
								printf(
									/* translators: %s: number of pages */
									esc_html( _n( '%s page is waiting to be fetched; it starts within a minute of the next visit.', '%s pages are waiting to be fetched; it starts within a minute of the next visit.', $queued, 'fw' ) ),
									esc_html( number_format_i18n( $queued ) )
								);
							} elseif ( ! $warm ) {
								esc_html_e( 'ready. It runs after the next cache clear.', 'fw' );
							} elseif ( empty( $warm['failed'] ) ) {
								printf(
									/* translators: 1: pages fetched, 2: pages in the list, 3: time ago */
									esc_html__( '%1$s of %2$s pages fetched %3$s ago.', 'fw' ),
									esc_html( number_format_i18n( (int) $warm['ok'] ) ),
									esc_html( number_format_i18n( (int) $warm['total'] ) ),
									esc_html( human_time_diff( (int) $warm['time'] ) )
								);
							} else {
								printf(
									/* translators: 1: pages fetched, 2: pages in the list, 3: time ago, 4: pages that failed, 5: error text */
									'<span style="color:#b32d2e">' . esc_html__( '%1$s of %2$s pages fetched %3$s ago; %4$s could not be fetched (last error: %5$s).', 'fw' ) . '</span>',
									esc_html( number_format_i18n( (int) $warm['ok'] ) ),
									esc_html( number_format_i18n( (int) $warm['total'] ) ),
									esc_html( human_time_diff( (int) $warm['time'] ) ),
									esc_html( number_format_i18n( (int) $warm['failed'] ) ),
									esc_html( (string) $warm['error'] )
								);
							}
							?>
						</p>
					<?php endif; ?>
				<?php endif; ?>
				<p style="margin:0 0 .6em">
					<strong><?php esc_html_e( 'Cache', 'fw' ); ?>:</strong>
					<?php
					printf(
						/* translators: 1: number of cached files, 2: total size */
						esc_html__( '%1$s combined file(s) · %2$s', 'fw' ),
						esc_html( number_format_i18n( $stats['count'] ) ),
						esc_html( $kb )
					);
					?>
				</p>
				<p style="margin:0">
					<a class="button" href="<?php echo esc_url( self::get_clear_cache_url() ); ?>"><?php echo esc_html( $edge_on ? __( 'Clear all caches', 'fw' ) : __( 'Clear cache', 'fw' ) ); ?></a>
					<a class="button" href="<?php echo esc_url( self::get_rescan_url() ); ?>"><?php esc_html_e( 'Re-scan frontend', 'fw' ); ?></a>
					<?php if ( $edge_on ) : ?>
						<a class="button" href="<?php echo esc_url( self::get_clear_edge_url() ); ?>" title="<?php esc_attr_e( 'Clear the copies of this site\'s pages that Cloudflare keeps, now. Use it after changing files by FTP or anything else WordPress cannot see.', 'fw' ); ?>"><?php esc_html_e( 'Clear Cloudflare cache', 'fw' ); ?></a>
					<?php endif; ?>
				</p>
				<p class="description" style="margin:.5em 0 0">
					<?php
					if ( $edge_on ) {
						esc_html_e( 'Clear all caches deletes the generated combined files (they rebuild on the next visit) and clears Cloudflare too. Clear Cloudflare cache clears only the page copies Cloudflare keeps and leaves the combined files alone — use it after changing files by FTP or importing a database.', 'fw' );
					} else {
						esc_html_e( 'Clear cache deletes the generated combined files (they rebuild on the next visit).', 'fw' );
					}
					echo ' ';
					?>
					<?php esc_html_e( 'Re-scan forgets the detected asset lists and fetches the homepage to rebuild them — useful after activating or removing a plugin or theme.', 'fw' ); ?>
				</p>
			</div>
		</div>

		<style>
		/* Harden our tab strip against themes/plugins that globally restyle the shared
		   `.nav-tab-wrapper` class in wp-admin (e.g. a Blockskit theme's theme-info.css
		   centres it on a tinted flex bar). Scoped high enough to outrank a `.wrap h2.nav-tab-wrapper`
		   rule, so our tabs stay left-aligned with the native underline regardless of the active theme. */
		.fw-ext-asset-optimizer .fw-ao-tabs.nav-tab-wrapper{justify-content:flex-start;background:none;border-bottom:1px solid #c3c4c7}
		.fw-ext-asset-optimizer .nav-tab{border-radius:.25rem .25rem 0 0}
		.fw-ext-asset-optimizer .fw-ao-panel{display:none}
		.fw-ext-asset-optimizer .fw-ao-panel.is-active{display:block}
		.fw-ext-asset-optimizer .fw-ao-url{color:#a7aaad;transition:color .12s ease}
		.fw-ext-asset-optimizer label:hover .fw-ao-url{color:#50575e}

		/* Grouped handle list. The toolbar sticks because with 250 handles the
		   check-all / filter controls would otherwise scroll out of reach exactly
		   when you need them. */
		.fw-ext-asset-optimizer .fw-ao-groupbar{position:sticky;top:32px;z-index:5;display:flex;flex-wrap:wrap;gap:8px;align-items:center;
			padding:8px 10px;margin:0 0 10px;background:#fff;border:1px solid #dcdcde;border-radius:4px}
		.fw-ext-asset-optimizer .fw-ao-filter{min-width:240px;flex:1 1 240px}
		.fw-ext-asset-optimizer .fw-ao-onlyunchecked{display:inline-flex;align-items:center;gap:4px;white-space:nowrap;color:#50575e}
		.fw-ext-asset-optimizer .fw-ao-total{margin-left:auto;color:#646970;font-variant-numeric:tabular-nums;white-space:nowrap}

		.fw-ext-asset-optimizer .fw-ao-group{margin:0 0 6px;border:1px solid #dcdcde;border-radius:4px;background:#fff}
		.fw-ext-asset-optimizer .fw-ao-group>summary{display:flex;align-items:center;gap:8px;padding:8px 10px;cursor:pointer;
			font-weight:600;color:#1d2327;list-style:none;user-select:none}
		.fw-ext-asset-optimizer .fw-ao-group>summary::-webkit-details-marker{display:none}
		/* Own caret, so it can sit after the checkbox rather than before it. */
		.fw-ext-asset-optimizer .fw-ao-group>summary::after{content:"";margin-left:4px;width:0;height:0;
			border-left:4px solid transparent;border-right:4px solid transparent;border-top:5px solid #787c82;transition:transform .12s ease}
		.fw-ext-asset-optimizer .fw-ao-group[open]>summary::after{transform:rotate(180deg)}
		.fw-ext-asset-optimizer .fw-ao-group>summary:hover{background:#f6f7f7}
		.fw-ext-asset-optimizer .fw-ao-gname{flex:0 1 auto}
		.fw-ext-asset-optimizer .fw-ao-gcount{margin-left:auto;font-weight:400;color:#646970;font-variant-numeric:tabular-nums}
		/* A fully excluded group is de-emphasised, so a glance down the collapsed
		   list shows what is NOT being combined without opening anything. */
		.fw-ext-asset-optimizer .fw-ao-group--none>summary .fw-ao-gname{color:#8c8f94;font-weight:400}
		.fw-ext-asset-optimizer .fw-ao-gbody{padding:4px 10px 10px 32px;border-top:1px solid #f0f0f1}
		.fw-ext-asset-optimizer .fw-ao-gbody>div{padding:1px 0}
		</style>
		<script>
		( function () {
			var wrap = document.querySelector( '.fw-ext-asset-optimizer' );
			if ( ! wrap ) { return; }
			function activate( tab ) {
				wrap.querySelectorAll( '.fw-ao-tabs .nav-tab' ).forEach( function ( a ) {
					a.classList.toggle( 'nav-tab-active', a.getAttribute( 'data-tab' ) === tab );
				} );
				wrap.querySelectorAll( '.fw-ao-panel' ).forEach( function ( p ) {
					p.classList.toggle( 'is-active', p.id === 'panel-' + tab );
				} );
			}
			wrap.querySelectorAll( '.fw-ao-tabs .nav-tab' ).forEach( function ( a ) {
				a.addEventListener( 'click', function ( e ) {
					e.preventDefault();
					activate( a.getAttribute( 'data-tab' ) );
				} );
			} );

			// The options framework collapses every box but the first of each tab.
			// Here a box is a heading for a handful of settings, not a drawer, and a
			// collapsed one hides its settings from anyone scanning the tab - so
			// open them all once the framework has finished setting them up.
			function openBoxes() {
				wrap.querySelectorAll( '.fw-ao-panel .postbox.closed' ).forEach( function ( box ) {
					box.classList.remove( 'closed' );
				} );
			}
			if ( window.jQuery && window.fwEvents ) {
				window.fwEvents.on( 'fw:options:init', function () { setTimeout( openBoxes, 0 ); } );
			}
			window.addEventListener( 'load', function () { setTimeout( openBoxes, 0 ); } );

			// Gray out the " — /path/to/file.css" portion of each handle label
			// (it's a plain text node, so wrap it in a span we can style). Hover
			// over the row brings it back to normal for readability.
			wrap.querySelectorAll( '.fw-ao-panel label' ).forEach( function ( label ) {
				Array.prototype.forEach.call( Array.prototype.slice.call( label.childNodes ), function ( node ) {
					if ( node.nodeType !== 3 ) { return; }
					var idx = node.nodeValue.indexOf( '—' ); // em dash
					if ( idx === -1 ) { return; }
					var span = document.createElement( 'span' );
					span.className = 'fw-ao-url';
					span.textContent = node.nodeValue.slice( idx );
					label.replaceChild( span, node );
					label.insertBefore( document.createTextNode( node.nodeValue.slice( 0, idx ) ), span );
				} );
			} );

			/* ----------------------------------------------------------------
			 * Group the handle checkboxes.
			 *
			 * A real site registers 250+ stylesheets. As one flat list that is
			 * unusable: you cannot find a handle, you cannot tell framework CSS
			 * from a third-party plugin's, and there is no way to act on a whole
			 * category at once. So the rows are folded into collapsible groups
			 * (the group comes from data-ao-group, set server-side from each
			 * asset's PATH) with a tri-state parent checkbox, per-group counts,
			 * a filter box and check-all / uncheck-all.
			 *
			 * Rows are MOVED, never re-sorted: the server emits them in the
			 * combined file's cascade order, and that order is information.
			 * Groups appear in the order their first handle appears, so the
			 * page still reads top-to-bottom as the cascade does.
			 *
			 * This is progressive enhancement over the stock `checkboxes`
			 * option type - the inputs, their names and the stored value are
			 * untouched, so with JS off the list simply renders flat as before.
			 * -------------------------------------------------------------- */
			wrap.querySelectorAll( '.fw-option-type-checkboxes' ).forEach( function ( box ) {
				var rows = Array.prototype.slice.call(
					box.querySelectorAll( 'input[type=checkbox][data-ao-group]' )
				).map( function ( input ) {
					return { input: input, row: input.closest( 'div' ) };
				} ).filter( function ( r ) { return r.row && r.row.parentNode === box; } );

				if ( rows.length < 8 ) { return; } // short list reads fine as-is

				// --- toolbar -------------------------------------------------
				var bar = document.createElement( 'div' );
				bar.className = 'fw-ao-groupbar';
				bar.innerHTML =
					'<input type="search" class="fw-ao-filter" placeholder="<?php echo esc_js( __( 'Filter handles or paths…', 'fw' ) ); ?>">' +
					'<button type="button" class="button fw-ao-all"><?php echo esc_js( __( 'Check all', 'fw' ) ); ?></button>' +
					'<button type="button" class="button fw-ao-none"><?php echo esc_js( __( 'Uncheck all', 'fw' ) ); ?></button>' +
					'<label class="fw-ao-onlyunchecked"><input type="checkbox"> <?php echo esc_js( __( 'Only unchecked', 'fw' ) ); ?></label>' +
					'<span class="fw-ao-total"></span>';
				box.parentNode.insertBefore( bar, box );

				// --- partition into groups, first-seen order ------------------
				var order = [], groups = {};
				rows.forEach( function ( r ) {
					var key = r.input.getAttribute( 'data-ao-group' ) || 'other';
					if ( ! groups[ key ] ) {
						groups[ key ] = {
							label: r.input.getAttribute( 'data-ao-group-label' ) || key,
							rows: []
						};
						order.push( key );
					}
					groups[ key ].rows.push( r );
				} );

				order.forEach( function ( key ) {
					var g   = groups[ key ];
					var det = document.createElement( 'details' );
					det.className = 'fw-ao-group';
					var sum = document.createElement( 'summary' );
					sum.innerHTML =
						'<input type="checkbox" class="fw-ao-gcheck">' +
						'<span class="fw-ao-gname"></span>' +
						'<span class="fw-ao-gcount"></span>';
					sum.querySelector( '.fw-ao-gname' ).textContent = g.label;
					det.appendChild( sum );
					var body = document.createElement( 'div' );
					body.className = 'fw-ao-gbody';
					g.rows.forEach( function ( r ) { body.appendChild( r.row ); } );
					det.appendChild( body );
					box.appendChild( det );
					g.details = det;
					g.parent  = sum.querySelector( '.fw-ao-gcheck' );
					g.count   = sum.querySelector( '.fw-ao-gcount' );

					// Clicking the parent box must not also open/close the group.
					g.parent.addEventListener( 'click', function ( e ) { e.stopPropagation(); } );
					g.parent.addEventListener( 'change', function () {
						g.rows.forEach( function ( r ) {
							if ( r.row.style.display === 'none' ) { return; } // respect the filter
							r.input.checked = g.parent.checked;
						} );
						sync();
					} );
				} );

				function sync() {
					var total = 0, on = 0;
					order.forEach( function ( key ) {
						var g = groups[ key ], gOn = 0, gTotal = 0;
						g.rows.forEach( function ( r ) {
							gTotal++;
							if ( r.input.checked ) { gOn++; }
						} );
						total += gTotal; on += gOn;
						g.parent.checked       = gOn === gTotal && gTotal > 0;
						g.parent.indeterminate = gOn > 0 && gOn < gTotal;
						g.count.textContent    = gOn + ' / ' + gTotal;
						g.details.classList.toggle( 'fw-ao-group--none', gOn === 0 );
					} );
					bar.querySelector( '.fw-ao-total' ).textContent =
						on + ' / ' + total + ' ' + ( box.querySelector( '[data-ao-group^="delay-"]' ) ? '<?php echo esc_js( __( 'delayed', 'fw' ) ); ?>' : '<?php echo esc_js( __( 'combined', 'fw' ) ); ?>' );
				}

				rows.forEach( function ( r ) {
					r.input.addEventListener( 'change', sync );
				} );

				bar.querySelector( '.fw-ao-all' ).addEventListener( 'click', function () {
					rows.forEach( function ( r ) {
						if ( r.row.style.display !== 'none' ) { r.input.checked = true; }
					} );
					sync();
				} );
				bar.querySelector( '.fw-ao-none' ).addEventListener( 'click', function () {
					rows.forEach( function ( r ) {
						if ( r.row.style.display !== 'none' ) { r.input.checked = false; }
					} );
					sync();
				} );

				var onlyUnchecked = bar.querySelector( '.fw-ao-onlyunchecked input' );
				function applyFilter() {
					var q    = bar.querySelector( '.fw-ao-filter' ).value.trim().toLowerCase();
					var only = onlyUnchecked.checked;
					order.forEach( function ( key ) {
						var g = groups[ key ], shown = 0;
						g.rows.forEach( function ( r ) {
							var hay = r.row.textContent.toLowerCase();
							var ok  = ( ! q || hay.indexOf( q ) !== -1 ) && ( ! only || ! r.input.checked );
							r.row.style.display = ok ? '' : 'none';
							if ( ok ) { shown++; }
						} );
						g.details.style.display = shown ? '' : 'none';
						// A search is only useful if it reveals what it found.
						if ( ( q || only ) && shown ) { g.details.open = true; }
						else if ( ! q && ! only ) { g.details.open = false; }
					} );
				}
				bar.querySelector( '.fw-ao-filter' ).addEventListener( 'input', applyFilter );
				onlyUnchecked.addEventListener( 'change', applyFilter );

				sync();
			} );
		} )();
		</script>
		<?php
	}

	/* ---------------------------------------------------------------------
	 * Cache maintenance (purge + the settings-page action buttons)
	 * ------------------------------------------------------------------- */

	/**
	 * { path, url } of the combined-file cache directory - the ONE source of
	 * truth for the cache location. Routes through the shared uploads helper
	 * (fw_upw_uploads_dir), which enforces the uploads/unysonplus/<subdir>
	 * convention project-wide; CACHE_SUBDIR is only the fallback literal for
	 * when the helper isn't loaded. Returns empty strings if uploads is
	 * unavailable. No trailing slash.
	 *
	 * @return array{path:string,url:string}
	 */
	private function combined_paths() {
		if ( function_exists( 'fw_upw_uploads_dir' ) ) {
			return fw_upw_uploads_dir( 'asset-optimizer' );
		}
		$uploads = wp_upload_dir();
		if ( ! empty( $uploads['error'] ) ) {
			return array( 'path' => '', 'url' => '' );
		}
		return array(
			'path' => wp_normalize_path( trailingslashit( $uploads['basedir'] ) . self::CACHE_SUBDIR ),
			'url'  => trailingslashit( $uploads['baseurl'] ) . self::CACHE_SUBDIR,
		);
	}

	/** Absolute path to the cache directory, or '' if uploads is unavailable. */
	private function cache_dir() {
		return $this->combined_paths()['path'];
	}

	/** Public URL of the cache directory, or '' if uploads is unavailable. */
	private function cache_url() {
		return $this->combined_paths()['url'];
	}

	/**
	 * Every combined or trimmed CSS/JS file in a folder. One glob() per pattern: the GLOB_BRACE flag that
	 * would do it in one call does not exist in PHP on some systems (musl, e.g. Alpine), where naming it is
	 * a fatal error.
	 *
	 * @param string $dir
	 * @return string[]
	 */
	private static function bundle_files( $dir ) {
		$out = array();
		foreach ( array( 'combined-*.css', 'combined-*.js', 'purged-*.css', 'purged-*.js' ) as $pattern ) {
			$found = glob( $dir . '/' . $pattern );
			if ( $found ) {
				$out = array_merge( $out, $found );
			}
		}
		return $out;
	}

	/** Deletes every combined CSS/JS file in the cache directory. */
	private function purge_cache_files() {
		$dir = $this->cache_dir();
		if ( $dir === '' ) {
			return;
		}
		$files = self::bundle_files( $dir );
		if ( $files ) {
			foreach ( $files as $f ) {
				@unlink( $f );
			}
		}
	}

	/**
	 * Public purge hook target. Fired when the active asset set can change
	 * (theme switch, plugin (de)activation, any upgrade). Clears the cached
	 * bundles so the next request rebuilds them against the new asset set. The
	 * discovered lists are left in place to avoid an "uncombined" window; they
	 * self-heal instead via src_is_dead() (the file went away) and the
	 * HANDLE_STALE_DAYS stamp (nothing enqueues it any more - see
	 * touch_seen_handles()), so a handle this event orphans is dropped without
	 * costing every page an uncombined render right now.
	 *
	 * @internal
	 */
	public function purge_all() {
		$this->purge_cache_files();
		$this->forget_page_css_handles();
		// Pages kept by the CDN point at the bundles that were just deleted.
		FW_AO_Edge_Cache::flag( 'optimizer cache cleared' );
	}

	/**
	 * Whether this request is one the optimizer leaves alone (an editor view, or
	 * a path on the Exclude URLs list) - such a page is not kept by the CDN either.
	 *
	 * @internal
	 */
	public function _edge_cache_request_excluded() {
		return $this->request_is_editor() || $this->request_is_excluded();
	}

	/**
	 * Drop every page's remembered handle list.
	 *
	 * Called wherever the asset picture changes under us - a theme switch, a
	 * plugin activated or deactivated, an update, a manual cache clear. The
	 * memory is only an optimisation, so losing it costs one un-combined view
	 * per page and nothing else; keeping a stale one could fold a handle into a
	 * bundle that the page no longer prints.
	 */
	private function forget_page_css_handles() {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
			return;
		}
		// Transients, so two rows per entry (value + timeout). No autoload
		// concern; these are never loaded in bulk.
		$like = $wpdb->esc_like( '_transient_' . self::PAGE_HANDLES_PREFIX ) . '%';
		$like2 = $wpdb->esc_like( '_transient_timeout_' . self::PAGE_HANDLES_PREFIX ) . '%';
		$wpdb->query( $wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
			$like,
			$like2
		) );
		wp_cache_flush();
	}

	/* ---------------------------------------------------------------------
	 * Unused-CSS purging
	 * ------------------------------------------------------------------- */

	/**
	 * Whether purging should run on this request.
	 *
	 * Deliberately narrow. Purging is only sound when we control the whole
	 * stylesheet AND can rewrite the tag that points at it, which means CSS
	 * combining must be on and delivery must be a linked file - with `inline`
	 * delivery the bundle is already printed into the head before we see the
	 * buffer. Admin, AJAX, REST, feeds and the discovery crawl are all excluded:
	 * the crawl in particular must see the UNPURGED page, or it would learn a
	 * handle list derived from an already-purged bundle.
	 */
	public function purge_enabled() {
		if ( empty( $this->general_setting( 'purge_css', false ) ) ) {
			return false;
		}
		if ( ! $this->should_combine( 'css' ) ) {
			return false;
		}
		if ( is_admin() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return false;
		}
		if ( isset( $_GET[ self::DISCOVERY_QUERY_ARG ] ) ) {
			return false;
		}
		// Escape hatch: ?fw_ao_nopurge=1 serves the full bundle for one request.
		// Needed to compare a purged page against an unpurged one (which is how
		// you prove a rendering bug IS the purge rather than something else), and
		// the first thing to try when a page looks wrong. It can only ever serve
		// MORE css, never less, so it is safe to leave ungated.
		if ( isset( $_GET[ self::NOPURGE_QUERY_ARG ] ) ) {
			return false;
		}
		return true;
	}

	/**
	 * The safelist: selectors that survive purging even when nothing in the
	 * scanned DOM matches them.
	 *
	 * This exists because a static scan sees ONE moment of the page, and a great
	 * deal of CSS is for moments it never sees - a menu opened, a row hovered, a
	 * slider initialised, an element scrolled into view. Measured on a real page:
	 * purging with no safelist destroyed 111 of 120 hover rules, every
	 * [aria-expanded] rule and 78 of 79 state rules named .is-... or .has-..., and a
	 * screenshot of the result still looked perfect. The list below is the
	 * validated default; users can add to it, and the filter lets a theme or
	 * extension register its own conventions.
	 *
	 * @return string[] Full preg patterns.
	 */
	public function get_purge_safelist() {
		$patterns = FW_AO_Purger::default_safelist();

		// User additions: one pattern per line, plain substrings or /regex/.
		$raw = (string) $this->general_setting( 'purge_safelist', '' );
		foreach ( preg_split( '#[\r\n]+#', $raw ) as $line ) {
			$line = trim( $line );
			if ( '' === $line ) {
				continue;
			}
			if ( strlen( $line ) > 2 && '/' === $line[0] && '/' === substr( $line, -1 ) ) {
				$patterns[] = '~' . str_replace( '~', '\~', substr( $line, 1, -1 ) ) . '~';
			} else {
				$patterns[] = '~' . preg_quote( $line, '~' ) . '~';
			}
		}

		/**
		 * Class names (or prefixes) whose rules must never be purged - the
		 * ergonomic form of the safelist, for code that KNOWS what it generates.
		 *
		 * An element that builds its own markup in JavaScript is invisible to the
		 * purge: collect_tokens() scans the rendered HTML, so a class that only
		 * ever appears in an external .js file is never seen, every rule naming it
		 * looks unused, and it is removed. The failure is silent and looks like a
		 * styling bug - the rule is simply absent from the served file.
		 *
		 * Registering a class here is the fix, and it needs no regex: each entry
		 * is escaped and anchored on a word boundary, so `sc-toc` protects
		 * `sc-toc`, `sc-toc__num` and `.sc-toc__link` alike. Register from the
		 * element's own static.php and the protection is scoped to pages that
		 * actually contain it, which keeps the purge effective everywhere else.
		 *
		 * Use fw:ext:asset-optimizer:purge_safelist instead when a full pattern is
		 * genuinely needed.
		 *
		 * @param string[] $classes Plain class names or prefixes, no delimiters.
		 */
		$classes = apply_filters( 'fw:ext:asset-optimizer:protected_classes', array() );
		if ( is_array( $classes ) ) {
			foreach ( $classes as $class ) {
				$class = trim( (string) $class );
				if ( '' === $class ) {
					continue;
				}
				$patterns[] = '~\b' . preg_quote( $class, '~' ) . '~';
			}
		}

		/**
		 * Filter the purge safelist.
		 *
		 * @param string[] $patterns Full preg patterns.
		 */
		$patterns = apply_filters( 'fw:ext:asset-optimizer:purge_safelist', $patterns );

		return $this->validate_safelist( $patterns );
	}

	/**
	 * Drop patterns PCRE cannot compile, and remember them so the failure is visible.
	 *
	 * selector_survives() matches with `@preg_match()`, which treats a malformed
	 * pattern as "no match". That is the right behaviour there - one bad entry must
	 * not warn on every selector of every page - but it means a typo in the safelist
	 * silently protects NOTHING, and the only symptom is CSS disappearing. That cost
	 * real debugging time on a live site, so the compile is now done once, here,
	 * where the result can be reported.
	 *
	 * Validating a pattern means compiling it; there is no cheaper test. So the
	 * results are memoized per request, and the whole list is keyed by its own hash
	 * (the user can change the setting, and a filter can vary by page).
	 *
	 * @param string[] $patterns
	 * @return string[] Only the patterns that compile.
	 */
	private function validate_safelist( array $patterns ) {
		$key = md5( implode( "\n", $patterns ) );
		if ( isset( $this->safelist_valid_cache[ $key ] ) ) {
			return $this->safelist_valid_cache[ $key ];
		}

		$valid = array();
		foreach ( $patterns as $pattern ) {
			$pattern = (string) $pattern;
			if ( '' === $pattern ) {
				continue;
			}
			// A pattern that compiles returns 0 or 1; a broken one returns false.
			if ( false === @preg_match( $pattern, '' ) ) {
				self::$safelist_errors[ $pattern ] = true;
				continue;
			}
			$valid[] = $pattern;
		}

		if ( ! empty( self::$safelist_errors ) && defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			foreach ( array_keys( self::$safelist_errors ) as $bad ) {
				error_log( 'UnysonPlus Asset Optimizer: ignoring an unusable CSS safelist pattern: ' . $bad );
			}
		}

		$this->safelist_valid_cache = array( $key => $valid ); // one entry is enough
		return $valid;
	}

	/**
	 * The WebP quality from the settings, or 0 when unset.
	 *
	 * Public because FW_AO_Webp reads it; it is a General-tab value like any other,
	 * but the encoder lives in its own class.
	 *
	 * @return int
	 */
	public function webp_quality_setting() {
		return (int) $this->general_setting( 'webp_quality', 0 );
	}

	/**
	 * Safelist patterns that could not be compiled on this request.
	 *
	 * @return string[]
	 */
	public static function get_safelist_errors() {
		return array_keys( self::$safelist_errors );
	}

	/**
	 * Warn in wp-admin about safelist entries that cannot be used.
	 *
	 * Shown on every admin screen rather than only on the Asset Optimizer's own
	 * settings page: the symptom of a broken pattern is missing CSS on the FRONT
	 * end, so somebody chasing that will not necessarily think to open the page
	 * where the pattern was typed.
	 *
	 * @internal
	 */
	public function _safelist_error_notice() {
		if ( ! current_user_can( 'manage_options' ) || ! $this->purge_enabled() ) {
			return;
		}

		// Populate the error list: nothing has run the purge on an admin request.
		$this->get_purge_safelist();

		$errors = self::get_safelist_errors();
		if ( empty( $errors ) ) {
			return;
		}

		echo '<div class="notice notice-warning"><p><strong>'
			. esc_html__( 'Asset Optimizer: unused-CSS safelist', 'fw' ) . '</strong><br>'
			. esc_html(
				_n(
					'This entry is not a valid pattern, so it is protecting nothing and CSS it was meant to keep may be removed:',
					'These entries are not valid patterns, so they are protecting nothing and CSS they were meant to keep may be removed:',
					count( $errors ),
					'fw'
				)
			)
			. '</p><ul style="margin-left:2em;list-style:disc">';
		foreach ( $errors as $bad ) {
			echo '<li><code>' . esc_html( $bad ) . '</code></li>';
		}
		echo '</ul><p>'
			. esc_html__( 'Check the "Never remove (safelist)" field in the Asset Optimizer settings. A plain class name needs no slashes; only wrap an entry in slashes when it really is a regular expression.', 'fw' )
			. '</p></div>';
	}

	/**
	 * Start buffering the page so the rendered HTML can be scanned.
	 *
	 * @internal
	 */
	public function start_purge_buffer() {
		ob_start( array( $this, 'filter_buffer' ) );
	}

	/**
	 * Run every output-buffer pass that needs the finished page.
	 *
	 * @internal
	 * @param string $html
	 * @return string
	 */
	public function filter_buffer( $html ) {
		if ( ! is_string( $html ) || strlen( $html ) < 200 || false === stripos( $html, '</html>' ) ) {
			return $html; // not a full document (a REST / partial response)
		}
		if ( $this->hoist_styles_enabled() ) {
			$html = $this->hoist_late_styles( $html );
		}
		if ( $this->purge_enabled() ) {
			$html = $this->purge_buffer( $html );
		}
		if ( $this->critical_css_enabled() ) {
			$html = $this->critical_css_buffer( $html );
		}
		if ( $this->inline_small_css_enabled() ) {
			$html = $this->inline_small_css( $html );
		}
		if ( $this->preload_lcp_enabled() ) {
			$html = $this->preload_lcp_image( $html );
		}
		// A script before the headline lets the header paint alone: hold the first paint for the headline.
		if ( $this->first_paint_enabled() ) {
			$html = FW_AO_First_Paint::filter( $html );
		}
		// Before the pass below: a font list that is now local has no link left to make non-blocking.
		if ( $this->local_fonts_enabled() ) {
			$html = FW_AO_Fonts::filter( $html, $this->local_fonts_dir(), $this->cache_url() . '/fonts' );
		}
		// The fonts the combined stylesheet used to embed are files now: ask for the ones in use early.
		if ( apply_filters( 'fw_ao_unembed_fonts', true ) && ! is_admin() && ! $this->request_is_editor() && ! $this->request_is_excluded() ) {
			$html = FW_AO_Fonts::preload_embedded( $html, $this->cache_dir(), $this->cache_url() );
		}
		if ( $this->async_font_css_enabled() ) {
			$html = $this->async_font_css( $html );
		}
		// Give hand-written images the sizes WordPress already made. Before the AVIF pass,
		// which copies the srcset into its own <source>.
		// Both note an image's proportions for one shared rule; without a <head> to put it in, neither runs.
		if ( $this->responsive_images_enabled() || $this->image_dimensions_enabled() ) {
			$ruled = FW_AO_Srcset::add_ratio_rule( $html );
			if ( false !== $ruled ) {
				$html = $ruled;
				if ( $this->responsive_images_enabled() ) {
					$html = FW_AO_Srcset::filter_buffer( $html );
				}
				if ( $this->image_dimensions_enabled() ) {
					$html = FW_AO_Srcset::filter_dimensions( $html );
				}
			}
		}
		// Last: wrap images in <picture> so an existing AVIF copy is offered first.
		// Runs after the others so it sees the final set of <img> tags.
		if ( $this->avif_enabled() ) {
			$html = FW_AO_Avif::filter_buffer( $html );
			$html = FW_AO_Avif::filter_backgrounds( $html );
		}
		// Note which scripts the page carries (for the "Delay scripts" list), then hold
		// back the ones chosen there. Last, so it sees every script the page ends up with.
		if ( ! is_admin() && ! $this->request_is_editor() ) {
			FW_AO_Delay::remember( $html );
		}
		if ( $this->delay_js_enabled() ) {
			$html = FW_AO_Delay::filter( $html, $this->delay_js_chosen(), $this->delay_js_extra(), (int) $this->general_setting( 'delay_js_seconds', 4 ) );
		}
		return $html;
	}

	/** Is "Delay scripts" on, and is this a request it should touch? */
	private function delay_js_enabled() {
		if ( empty( $this->general_setting( 'delay_js', false ) ) ) {
			return false;
		}
		if ( is_admin() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return false;
		}
		return ! $this->request_is_editor() && ! $this->request_is_excluded();
	}

	/** @return string[] Ids of the scripts ticked under "Scripts to delay". */
	private function delay_js_chosen() {
		$value = $this->general_setting( 'delay_js_scripts', array() );
		$out   = array();
		if ( is_array( $value ) ) {
			foreach ( $value as $id => $on ) {
				if ( ! empty( $on ) && 'false' !== $on ) {
					$out[] = (string) $id;
				}
			}
		}
		return $out;
	}

	/** @return string[] The "Also delay" lines. */
	private function delay_js_extra() {
		$lines = preg_split( '/[\r\n]+/', (string) $this->general_setting( 'delay_js_extra', '' ) );
		return array_values( array_filter( array_map( 'trim', (array) $lines ), 'strlen' ) );
	}

	/** Should hand-written images get a srcset on this request? */
	private function responsive_images_enabled() {
		if ( empty( $this->general_setting( 'responsive_content_images', true ) ) ) {
			return false;
		}
		if ( is_admin() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return false;
		}
		return ! $this->request_is_editor() && ! $this->request_is_excluded();
	}

	/** Should images without a height get their proportions on this request? */
	private function image_dimensions_enabled() {
		if ( empty( $this->general_setting( 'image_dimensions', true ) ) ) {
			return false;
		}
		if ( is_admin() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return false;
		}
		return ! $this->request_is_editor() && ! $this->request_is_excluded();
	}

	/** Is AVIF serving switched on, and is this a request it should touch? */
	private function avif_enabled() {
		if ( empty( $this->general_setting( 'avif_images', false ) ) || ! FW_AO_Avif::supported() ) {
			return false;
		}
		if ( is_admin() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return false;
		}
		return ! $this->request_is_editor() && ! $this->request_is_excluded();
	}

	/**
	 * The AVIF encoder quality from the settings.
	 *
	 * Public because FW_AO_Avif reads it, exactly as webp_quality_setting() is.
	 *
	 * @return int
	 */
	public function avif_quality_setting() {
		return (int) $this->general_setting( 'avif_quality', 0 );
	}

	/** Is leftover-stylesheet inlining switched on, and is this a request it should touch? */
	private function inline_small_css_enabled() {
		if ( empty( $this->general_setting( 'inline_small_css', false ) ) ) {
			return false;
		}
		if ( is_admin() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return false;
		}
		return ! $this->request_is_editor() && ! $this->request_is_excluded();
	}

	/**
	 * Inline the small stylesheets that are still their own request.
	 *
	 * Combining cannot reach every stylesheet, and some of them it is deliberately
	 * forbidden to touch. The Animation Engine is the worked example: it registers
	 * `css_exclude_handles` to keep its on-demand per-style partials OUT of the
	 * site-wide bundle - correctly, because that bundle is built from every handle
	 * ever discovered, so folding them in would ship every effect's CSS on every
	 * page, which is the exact bloat its on-demand loader exists to prevent. It
	 * then folds the partials a page actually used into its own per-page file.
	 *
	 * The result is right in principle and still costs a round trip per leftover.
	 * Measured on a real page: four such stylesheets of 1.0, 1.0, 0.8 and 1.1 KiB
	 * blocking the first paint for an estimated 380 ms. **At that size the bytes are
	 * not the cost, the round trips are** - which is precisely the case where
	 * inlining wins, and the opposite of the full-bundle case the size cap on
	 * `css_delivery: inline` exists to refuse.
	 *
	 * Inlining them per page also does not undo what the exclusion protects: each
	 * page inlines only the files that page actually linked, so nothing becomes
	 * site-wide.
	 *
	 * Runs last among the buffer passes, on the finished HTML, so it is indifferent
	 * to which hook enqueued a stylesheet or how late - the thing that made these
	 * four unreachable by the combiner in the first place.
	 *
	 * What it refuses to touch:
	 *
	 *  - anything bigger than the per-file cap, or past the per-page budget;
	 *  - a media-scoped sheet (`print`, a query) - it is not blocking paint, and the
	 *    media condition would be lost inline;
	 *  - **a `<link>` inside `<noscript>`**, which would otherwise take the fallback
	 *    copy that critical-CSS delivery puts there;
	 *  - a stylesheet whose file cannot be resolved locally or read.
	 *
	 * Relative `url()` paths are rewritten against the stylesheet's own URL, since
	 * the CSS no longer sits at that path.
	 *
	 * @param string $html
	 * @return string
	 */
	private function inline_small_css( $html ) {
		try {
			/** Largest single stylesheet to inline, in bytes. */
			$max = (int) apply_filters( 'fw_ao_inline_small_css_max_bytes', 4096 );
			/** Total bytes this pass may move into one page. */
			$budget = (int) apply_filters( 'fw_ao_inline_small_css_budget', 20480 );
			if ( $max < 1 || $budget < 1 ) {
				return $html;
			}

			if ( ! preg_match_all( '#<link\b[^>]*>#i', $html, $links, PREG_OFFSET_CAPTURE ) ) {
				return $html;
			}

			// Ranges we must not touch: a <link> inside <noscript> is the no-JS
			// fallback, and inlining it would apply it to everyone.
			$skip_ranges = array();
			if ( preg_match_all( '#<noscript\b.*?</noscript>#is', $html, $ns, PREG_OFFSET_CAPTURE ) ) {
				foreach ( $ns[0] as $n ) {
					$skip_ranges[] = array( $n[1], $n[1] + strlen( $n[0] ) );
				}
			}

			$edits = array();
			foreach ( $links[0] as $hit ) {
				$tag    = $hit[0];
				$offset = (int) $hit[1];

				if ( ! preg_match( '#\brel=([\'"])\s*stylesheet\s*\1#i', $tag ) ) {
					continue;
				}
				if ( ! preg_match( '#\bhref=([\'"])([^\'"]+)\1#i', $tag, $hm ) ) {
					continue;
				}
				// Only an unconditional sheet: media absent, or all/screen.
				if ( preg_match( '#\bmedia=([\'"])([^\'"]*)\1#i', $tag, $mm ) ) {
					$media = strtolower( trim( $mm[2] ) );
					if ( '' !== $media && 'all' !== $media && 'screen' !== $media ) {
						continue;
					}
				}
				$inside = false;
				foreach ( $skip_ranges as $r ) {
					if ( $offset >= $r[0] && $offset < $r[1] ) {
						$inside = true;
						break;
					}
				}
				if ( $inside ) {
					continue;
				}

				$url  = $hm[2];
				$path = $this->url_to_path( $url );
				if ( ! $path || ! is_readable( $path ) ) {
					continue;
				}
				$size = (int) @filesize( $path );
				if ( $size < 1 || $size > $max || $size > $budget ) {
					continue;
				}
				$css = @file_get_contents( $path );
				if ( false === $css || '' === trim( $css ) ) {
					continue;
				}

				$css = $this->rewrite_urls( $css, $url );
				$css = preg_replace( '#^\s*@charset\s+[^;]+;\s*#i', '', $css );
				$css = str_ireplace( '</style', '<\/style', $css );

				$edits[]  = array( $offset, strlen( $tag ), '<style>' . $css . '</style>' );
				$budget  -= $size;
				if ( $budget < 1 ) {
					break;
				}
			}

			if ( empty( $edits ) ) {
				return $html;
			}

			// Apply from the end so each offset is still valid when it is used.
			for ( $i = count( $edits ) - 1; $i >= 0; $i-- ) {
				$html = substr_replace( $html, $edits[ $i ][2], $edits[ $i ][0], $edits[ $i ][1] );
			}

			return $html;
		} catch ( Exception $e ) {
			return $html;
		} catch ( Error $e ) {
			return $html;
		}
	}

	/**
	 * A stylesheet's identity for cache keys. A combined file is named after a
	 * hash of its content, so its name alone says it; anything else needs its
	 * modified time too.
	 *
	 * @param string $path
	 * @return string
	 */
	private function file_key( $path ) {
		$name = basename( $path );
		return 0 === strpos( $name, 'combined-' ) ? $name : $name . '@' . filemtime( $path );
	}

	/**
	 * A fingerprint of a page's tokens for cache keys: order-independent, so the
	 * same set of classes and ids always gives the same key.
	 *
	 * @param array $tokens From FW_AO_Purger::collect_tokens().
	 * @return string
	 */
	private function tokens_key( array $tokens ) {
		$parts = array();
		foreach ( array( 'classes', 'ids', 'fonts', 'attrs', 'animations' ) as $bucket ) {
			if ( ! isset( $tokens[ $bucket ] ) ) {
				continue;
			}
			$names = array_map( 'strval', array_keys( $tokens[ $bucket ] ) );
			sort( $names, SORT_STRING );
			$parts[] = implode( ',', $names );
		}
		return md5( implode( '|', $parts ) );
	}

	/** Is critical-CSS inlining switched on, and is this a request it should touch? */
	private function critical_css_enabled() {
		if ( empty( $this->general_setting( 'critical_css', false ) ) ) {
			return false;
		}
		if ( is_admin() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return false;
		}
		// No check of the delivery setting here. When Inline delivery really did
		// put the sheet in the page there is no bundle <link> left, and
		// critical_css_buffer() returns the page untouched. But a bundle over the
		// inline cap STAYS a linked, render-blocking file even with delivery set
		// to Inline - exactly the case this exists for - and refusing to run on
		// the setting alone left such a site with both options on and neither
		// doing anything.
		return ! $this->request_is_editor() && ! $this->request_is_excluded();
	}

	/**
	 * Inline the first screen's CSS and load the rest without blocking paint.
	 *
	 * The problem this solves, and why neither existing option solves it: a linked
	 * stylesheet blocks the first paint, and switching delivery to Inline removes
	 * that block only by moving the whole sheet into every HTML response. On a
	 * measured site the purged bundle was 338 KiB raw / 91 KiB gzipped against a
	 * 50 KiB cap - nearly double, so inlining was refused, correctly: inlining it
	 * would have added 91 KiB to every navigation to save one blocking request on
	 * the first. Per-page purging makes that worse, not better, because each
	 * template's sheet is different and so nothing is reused between pages.
	 *
	 * Critical CSS splits the difference along the only axis that matters: the
	 * first screen needs a small fraction of the rules, and the rest can arrive
	 * afterwards. So the subset the first screen depends on goes inline (small,
	 * no request, no block) and the full sheet follows non-blocking and stays
	 * cacheable and shared.
	 *
	 * How the subset is chosen: the same purger, run against the tokens of only
	 * the first N elements of <body> (see collect_tokens_above_fold()), with an
	 * EMPTY safelist. Empty is deliberate - the safelist exists to protect rules
	 * for moments a static scan cannot see (hover, open, in-view), and those are
	 * by definition not the first paint. They are in the full sheet, which lands
	 * a moment later. Protecting them here would defeat the size reduction that
	 * is the entire point.
	 *
	 * Delivery of the remainder uses `media="print"` plus an onload swap rather
	 * than `rel=preload`: preload needs a polyfill to apply the sheet and can
	 * double-fetch, while the media swap is understood by every browser that
	 * matters and degrades to a plain stylesheet with the <noscript> copy.
	 *
	 * Bails - leaving the page exactly as it was - when there is no combined
	 * <link> to work with, when the critical subset comes out implausibly small
	 * (the scan failed) or so large it saves nothing.
	 *
	 * @param string $html
	 * @return string
	 */
	private function critical_css_buffer( $html ) {
		try {
			// The purge pass runs first, so this href may already be the purged
			// copy - which is what we want to split.
			$pattern = '#<link\b[^>]*\bhref=([\'"])([^\'"]*?/' . preg_quote( self::CACHE_SUBDIR, '#' )
				. '/(?:purged|combined)-[a-f0-9]+\.css)\1[^>]*>#i';
			if ( ! preg_match( $pattern, $html, $m ) ) {
				return $html;
			}
			$link_tag = $m[0];
			$url      = $m[2];

			$path = $this->url_to_path( $url );
			if ( ! $path || ! is_readable( $path ) ) {
				return $html;
			}

			/**
			 * How many elements, counted from <main>, are "the first screen".
			 *
			 * @param int $count
			 */
			$elements = (int) apply_filters( 'fw_ao_critical_css_elements', 200 );

			$tokens = FW_AO_Purger::collect_tokens_above_fold( $html, $elements );
			if ( empty( $tokens['classes'] ) && empty( $tokens['ids'] ) ) {
				return $html; // nothing learned - refuse to split blind
			}

			$key  = substr( md5(
				$this->file_key( $path ) . '|' . $elements . '|v2|' .
				$this->tokens_key( $tokens )
			), 0, 12 );
			$dir  = $this->cache_dir();
			$dest = trailingslashit( $dir ) . 'critical-' . $key . '.css';

			$critical = '';
			if ( file_exists( $dest ) ) {
				$critical = (string) @file_get_contents( $dest );
			} else {
				$css = @file_get_contents( $path );
				if ( false === $css || '' === $css ) {
					return $html;
				}
				// Empty safelist: see the docblock. First paint only.
				$critical = FW_AO_Purger::purge( $css, $tokens, array() );

				// A font embedded in the stylesheet as data (url(data:...)) is kept
				// whole by the purge, as every @font-face is - and one such rule
				// was 148 KB of a 276 KB critical block on a measured page, more
				// than everything the first screen actually uses. The first paint
				// does not need it: the full stylesheet follows and declares the
				// same font, and until then the text is drawn in the fallback, as
				// it is for any font still on its way. Ordinary @font-face rules
				// (an address, a few hundred bytes) stay, so their files can start
				// downloading at once.
				$slim = preg_replace( '#@font-face\s*\{[^{}]*url\(\s*[\'"]?data:[^{}]*\}#i', '', $critical );
				if ( is_string( $slim ) ) {
					$critical = $slim;
				}

				$len = strlen( $critical );
				// Under 1% of the sheet means the scan learned nothing useful;
				// over 60% means there is no blocking request worth saving.
				if ( $len < ( strlen( $css ) * 0.01 ) || $len > ( strlen( $css ) * 0.6 ) ) {
					return $html;
				}
				if ( ! wp_mkdir_p( $dir ) ) {
					return $html;
				}
				$this->ensure_cache_headers( $dir );
				file_put_contents( $dest, $critical, LOCK_EX );
			}

			if ( '' === trim( $critical ) ) {
				return $html;
			}

			// @charset is only valid in a linked sheet; a literal </style would end
			// the block early. Same treatment as inline_purged_css().
			$body = preg_replace( '#^\s*@charset\s+[^;]+;\s*#i', '', $critical );
			$body = str_ireplace( '</style', '<\/style', $body );

			// The remainder: same URL, fetched without blocking paint, then applied.
			$async = preg_replace(
				'#\bmedia=([\'"])[^\'"]*\1#i',
				'media="print"',
				$link_tag
			);
			if ( false === stripos( $async, 'media=' ) ) {
				$async = preg_replace( '#\s*/?>$#', ' media="print">', $async, 1 );
			}
			$async = preg_replace( '#\s*/?>$#', " onload=\"this.media='all';this.onload=null\">", $async, 1 );

			$replacement = '<style id="' . esc_attr( self::COMBINED_CSS_HANDLE ) . '-critical-css">' . $body . '</style>'
				. $async
				. '<noscript>' . $link_tag . '</noscript>';

			return str_replace( $link_tag, $replacement, $html );
		} catch ( Exception $e ) {
			return $html;
		} catch ( Error $e ) {
			return $html;
		}
	}

	/** Is the non-blocking web-font option on, and is this a request it should touch? */
	private function lazy_render_enabled() {
		if ( empty( $this->general_setting( 'lazy_render', false ) ) ) {
			return false;
		}
		if ( is_admin() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return false;
		}
		return ! $this->request_is_editor() && ! $this->request_is_excluded();
	}

	/**
	 * Render sections below the first screen only when the visitor nears them.
	 *
	 * A long page is laid out and painted in full before the visitor has seen
	 * any of it. On a measured home page of fourteen sections that first layout
	 * took about half of all the time the browser spent on layout while loading,
	 * for content nobody could see yet. `content-visibility: auto` tells the
	 * browser it may skip a section's layout and paint until it comes near the
	 * screen; `contain-intrinsic-size: auto <n>` keeps a place for it (an
	 * estimate first, then the real height once it has been drawn, so the page
	 * does not jump when scrolling back up).
	 *
	 * The first two sections are always rendered: they are the first screen, and
	 * the largest picture (LCP) is in one of them. A section drawn this way also
	 * clips anything that pokes out of its box, and is its own layout context, so
	 * one that overlaps a neighbour, pins while scrolling or holds a sticky part
	 * should opt out with the class `no-lazy-render`.
	 *
	 * @internal
	 */
	public function print_lazy_render_css() {
		if ( is_customize_preview() || is_preview() ) {
			return;
		}
		/**
		 * The elements left unrendered until the visitor nears them.
		 *
		 * @param string $selector CSS selector list. Default: page-builder sections from the third on.
		 */
		$selector = (string) apply_filters(
			'fw_ao_lazy_render_selector',
			// Sections only, not the footer: accessibility checkers cannot read the background of an
			// element whose rendering is skipped, assume white, and report the footer's light text on
			// its dark band as a contrast failure. The footer is small, so little is lost.
			'.fw-page-builder-content > section:nth-of-type(n+3):not(.no-lazy-render)'
		);
		/**
		 * The height held for a section that has not been drawn yet, in px.
		 *
		 * @param int $px Default 800.
		 */
		$size = max( 1, (int) apply_filters( 'fw_ao_lazy_render_size', 800 ) );
		$selector = trim( preg_replace( '#[{}<]#', '', $selector ) );
		if ( '' === $selector ) {
			return;
		}
		echo '<style id="fw-ao-lazy-render">' . $selector . '{content-visibility:auto;contain-intrinsic-size:auto ' . $size . 'px}@media print{' . $selector . '{content-visibility:visible}}</style>' . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/** Is "Host web fonts on this site" on, and is this a request it should touch? */
	private function local_fonts_enabled() {
		if ( empty( $this->general_setting( 'local_fonts', false ) ) ) {
			return false;
		}
		if ( is_admin() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return false;
		}
		return ! $this->request_is_editor() && ! $this->request_is_excluded();
	}

	/** Where the local fonts are kept, or '' when uploads is unavailable. */
	private function local_fonts_dir() {
		$dir = $this->cache_dir();
		return '' === $dir ? '' : $dir . '/fonts';
	}

	/**
	 * Scheduled copy of one font list (the page view that asked for it could not make it).
	 *
	 * @internal
	 * @param string $remote
	 */
	public function _fetch_local_fonts( $remote ) {
		$dir = $this->local_fonts_dir();
		if ( '' === $dir || empty( $this->general_setting( 'local_fonts', false ) ) ) {
			return;
		}
		$url = FW_AO_Fonts::normalise_url( $remote );
		if ( '' !== $url && ! is_file( $dir . '/' . FW_AO_Fonts::key( $url ) . '.css' ) ) {
			FW_AO_Fonts::fetch( $url, $dir, $this->cache_url() . '/fonts' );
		}
	}

	private function async_font_css_enabled() {
		if ( empty( $this->general_setting( 'async_font_css', false ) ) ) {
			return false;
		}
		if ( is_admin() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return false;
		}
		return ! $this->request_is_editor() && ! $this->request_is_excluded();
	}

	/**
	 * Load hosted web-font stylesheets without blocking the first paint.
	 *
	 * A <link rel="stylesheet"> to a font service in the head is a render-blocking
	 * request to ANOTHER host: a DNS lookup, a connection and a round trip before
	 * the browser may draw anything, for a file whose only content is @font-face
	 * rules. Text does not need it to be drawn - with display=swap it is drawn in
	 * the fallback font and re-drawn when the real one arrives - so the request can
	 * simply stop being blocking: media="print" keeps the browser from waiting on
	 * it, and onload switches it to "all" once it is there. A <noscript> copy keeps
	 * the fonts for readers without JavaScript.
	 *
	 * Only stylesheets served by a font host are touched (the list is filterable);
	 * a link that is already non-blocking, or that sits inside <noscript>, is left
	 * alone. display=swap is added to the URL where the service takes that
	 * parameter and the link did not ask for a display mode itself.
	 *
	 * @param string $html
	 * @return string
	 */
	private function async_font_css( $html ) {
		/** @param string[] $hosts Host names whose stylesheets only declare fonts. */
		$hosts = (array) apply_filters( 'fw_ao_font_css_hosts', array( 'fonts.googleapis.com', 'fonts.bunny.net', 'use.typekit.net', 'fonts.cdnfonts.com' ) );
		if ( empty( $hosts ) ) {
			return $html;
		}
		$alt = implode( '|', array_map( function ( $h ) { return preg_quote( $h, '#' ); }, $hosts ) );
		if ( ! preg_match( '#(?:' . $alt . ')#i', $html ) ) {
			return $html;
		}

		// Leave <noscript> blocks out of the search, then put them back.
		$held = array();
		$work = preg_replace_callback( '#<noscript\b[^>]*>.*?</noscript>#is', function ( $m ) use ( &$held ) {
			$held[] = $m[0];
			return '<!--fw-ao-ns-' . ( count( $held ) - 1 ) . '-->';
		}, $html );
		if ( null === $work ) {
			return $html;
		}

		$work = preg_replace_callback(
			'#<link\b[^>]*\bhref=([\'"])((?:https?:)?//(?:' . $alt . ')/[^\'"]*)\1[^>]*>#i',
			function ( $m ) {
				$tag = $m[0];
				if ( ! preg_match( '#\brel=([\'"])stylesheet\1#i', $tag ) ) {
					return $tag; // a preconnect / preload to the same host
				}
				if ( preg_match( '#\bonload=#i', $tag ) || preg_match( '#\bmedia=([\'"])print\1#i', $tag ) ) {
					return $tag; // already non-blocking (or a print sheet)
				}
				$url = $m[2];
				$new = $url;
				if ( false !== stripos( $url, 'fonts.googleapis.com' ) || false !== stripos( $url, 'fonts.bunny.net' ) ) {
					if ( ! preg_match( '#[?&](?:amp;|\#0?38;)?display=#i', $url ) ) {
						$new = $url . ( false === strpos( $url, '?' ) ? '?' : '&#038;' ) . 'display=swap';
					}
				}
				$clean = preg_replace( '#\s+media=([\'"])[^\'"]*\1#i', '', $tag );
				if ( $new !== $url ) {
					$clean = str_replace( $url, $new, $clean );
				}
				$noscript = '<noscript>' . $clean . '</noscript>';
				$async    = preg_replace( '#\s*/?>$#', ' media="print" onload="this.media=\'all\'">', $clean );
				return $async . $noscript;
			},
			$work
		);
		if ( null === $work ) {
			return $html;
		}

		foreach ( $held as $i => $block ) {
			$work = str_replace( '<!--fw-ao-ns-' . $i . '-->', $block, $work );
		}
		return $work;
	}

	/**
	 * Give every @font-face rule that does not choose a font-display the value
	 * "swap", so text (and icons) set in a font that is still downloading are drawn
	 * at once in the fallback and re-drawn when it arrives, instead of staying
	 * invisible for up to three seconds. A rule that already names a display mode
	 * keeps it: an author who wrote "block" or "optional" meant it.
	 *
	 * @param string $css
	 * @return string
	 */
	public static function add_font_display( $css ) {
		if ( false === stripos( $css, '@font-face' ) ) {
			return $css;
		}
		$out = preg_replace_callback( '#@font-face\s*\{([^{}]*)\}#i', function ( $m ) {
			if ( false !== stripos( $m[1], 'font-display' ) ) {
				return $m[0];
			}
			return '@font-face{font-display:swap;' . ltrim( $m[1] ) . '}';
		}, $css );
		return null === $out ? $css : $out;
	}

	/** Is the late-<style> hoist switched on, and is this a request it should touch? */
	private function hoist_styles_enabled() {
		if ( empty( $this->general_setting( 'hoist_late_styles', false ) ) ) {
			return false;
		}
		if ( is_admin() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return false;
		}
		return ! $this->request_is_editor();
	}

	/**
	 * Move <style> blocks that were printed in the BODY up into the end of <head>.
	 *
	 * Why: an element's CSS that arrives after the browser has already painted it
	 * makes the page jump. The page builder collects each flexbox instance's rules
	 * while the content renders and prints them as one consolidated block on
	 * wp_footer - good for the number of requests, but those rules include
	 * max-width and margin:auto, i.e. they decide where the element SITS.
	 *
	 * Measured on a real page: the hero painted left-aligned at x=24, the footer
	 * <style> landed, and it jumped to its centred position at x=384 - a 360px
	 * horizontal move, worth 0.1485 CLS on its own. Hoisting the blocks into the
	 * head took that to 0 with the final layout byte-for-byte identical (the hero
	 * ends at x=384 either way): the page does not look different, it just stops
	 * moving. Lighthouse blames "Web font" for this shift; blocking every font
	 * outright left it at 0.1451, so the font is not the cause.
	 *
	 * Cascade safety: the blocks keep their order relative to one another and are
	 * inserted at the very END of <head>, after every stylesheet already there, so
	 * each rule keeps the same priority it had. Nothing else in a normal document
	 * sits between them and the body.
	 *
	 * @param string $html
	 * @return string
	 */
	public function hoist_late_styles( $html ) {
		try {
			$head_end = stripos( $html, '</head>' );
			if ( false === $head_end ) {
				return $html;
			}
			$head = substr( $html, 0, $head_end );
			$body = substr( $html, $head_end );

			// Only id'd blocks: those are the ones WordPress, this plugin and the
			// theme emit. An anonymous <style> is more likely to be hand-written
			// into the content, where its position may be deliberate.
			if ( ! preg_match_all( '#<style\b[^>]*\bid=(["\'])([^"\']+)\1[^>]*>.*?</style>#is', $body, $m, PREG_SET_ORDER ) ) {
				return $html;
			}

			/**
			 * Ids that must stay where they were printed.
			 *
			 * @param string[] $skip
			 */
			$skip = (array) apply_filters( 'fw_ao_hoist_styles_skip', array() );

			$moved = '';
			foreach ( $m as $hit ) {
				$block = $hit[0];
				$id    = $hit[2];
				if ( in_array( $id, $skip, true ) ) {
					continue;
				}
				// A <style> inside <noscript> is conditional markup, not page CSS.
				$pos = strpos( $body, $block );
				if ( false !== $pos && false !== stripos( substr( $body, max( 0, $pos - 120 ), 120 ), '<noscript' ) ) {
					continue;
				}
				$moved .= $block;
				$body   = str_replace( $block, '', $body );
			}
			if ( '' === $moved ) {
				return $html;
			}
			return $head . $moved . $body;
		} catch ( Exception $e ) {
			return $html; // never break a page over a cosmetic move
		}
	}

	/**
	 * Purge the combined stylesheet against the finished page, then point the
	 * page's <link> at the purged copy.
	 *
	 * Every failure path returns the HTML UNCHANGED. A purge that cannot be
	 * completed must degrade to the full bundle, never to a broken page.
	 *
	 * @internal
	 * @param string $html
	 * @return string
	 */
	public function purge_buffer( $html ) {
		try {
			if ( ! is_string( $html ) || strlen( $html ) < 200 || false === stripos( $html, '</html>' ) ) {
				return $html; // not a full document (a REST/partial response)
			}

			// A page whose markup is built in the browser cannot be judged from the
			// HTML: the shop's cart, checkout and account screens draw themselves
			// from scripts, so their classes are not in the page yet and their rules
			// would be removed. Serve those the full bundle.
			if ( ( function_exists( 'is_cart' ) && is_cart() )
				|| ( function_exists( 'is_checkout' ) && is_checkout() )
				|| ( function_exists( 'is_account_page' ) && is_account_page() )
				|| apply_filters( 'fw_ao_skip_purge', false ) ) {
				return $html;
			}

			// Find the combined stylesheet this page actually printed.
			if ( ! preg_match( '#<link[^>]+href=([\'"])([^\'"]*?/' . preg_quote( self::CACHE_SUBDIR, '#' ) . '/combined-[a-f0-9]+\.css)\1#i', $html, $m ) ) {
				// No <link> because the bundle was ALREADY inlined at enqueue time
				// (css_delivery: inline, and the FULL bundle happened to fit under
				// the cap). There is no file to rewrite, but the CSS is right here
				// in the page - purge it where it sits. Without this branch, turning
				// on both settings silently produced no purge at all: the combined
				// stylesheet was inlined whole, 262,903 bytes of it.
				return $this->purge_inline_bundle( $html );
			}
			$url  = $m[2];
			$path = $this->url_to_path( $url );
			if ( ! $path || ! is_readable( $path ) ) {
				return $html;
			}

			$tokens = FW_AO_Purger::collect_tokens( $html );
			if ( empty( $tokens['classes'] ) && empty( $tokens['ids'] ) ) {
				return $html; // nothing learned - refuse to purge blind
			}
			$tokens = $this->add_script_classes( $tokens, $html );

			// Cache key: the bundle + what the page contains + the safelist. Any
			// of the three changing must produce a different file.
			//
			// NOT the bundle's mtime: the file is named after a hash of its content,
			// and its mtime is refreshed on every page view (so the GC can see it is
			// in use). Keying on that made every view a cache miss: the whole bundle
			// was purged again, for seconds, on every request.
			$safelist = $this->get_purge_safelist();
			$key      = substr( md5(
				FW_AO_Purger::RULES_VERSION . '|' .
				$this->file_key( $path ) . '|' .
				$this->tokens_key( $tokens ) . '|' .
				md5( implode( '|', $safelist ) )
			), 0, 12 );

			$dir       = $this->cache_dir();
			$file      = 'purged-' . $key . '.css';
			$dest      = trailingslashit( $dir ) . $file;
			$dest_url  = trailingslashit( $this->cache_url() ) . $file;

			if ( ! file_exists( $dest ) ) {
				$css = file_get_contents( $path );
				if ( false === $css || '' === $css ) {
					return $html;
				}
				$purged = FW_AO_Purger::purge( $css, $tokens, $safelist );

				// A purge that removed almost everything means the scan failed to
				// understand the page, not that the page needs no CSS. Bail rather
				// than serve a stylesheet that would render the site unstyled.
				if ( '' === trim( $purged ) || strlen( $purged ) < ( strlen( $css ) * 0.02 ) ) {
					return $html;
				}
				if ( ! wp_mkdir_p( $dir ) ) {
					return $html;
				}
				$this->ensure_cache_headers( $dir );
				if ( false === file_put_contents( $dest, $purged, LOCK_EX ) ) {
					return $html;
				}
				$purged_css = $purged;
			} elseif ( filemtime( $dest ) < time() - DAY_IN_SECONDS ) {
				@touch( $dest ); // in use: keep the age-based GC from evicting it
			}

			// On a cache hit the purged text was never loaded. Inline delivery
			// needs it, so read it back; the file pass does not, and skipping the
			// read there keeps the common path free of disk I/O.
			if ( ! isset( $purged_css ) ) {
				$purged_css = ( 'inline' === $this->general_setting( 'css_delivery', 'file' ) )
					? (string) @file_get_contents( $dest )
					: '';
			}

			// Inline delivery: swap the whole <link> for a <style> carrying the
			// purged CSS, removing the render-blocking request rather than just
			// shrinking it.
			//
			// This only became possible because of the purge. The cap is measured
			// on the PURGED css, which is the only size that matters and the only
			// one we could not know at enqueue time: combined_css_inline_body()
			// weighs the FULL bundle, so a site whose bundle exceeds the cap but
			// whose purged output sits far under it would never have inlined. On a
			// measured site that was 65.7 KiB before purging and 19.2 KiB after -
			// one side of the cap to the other.
			if ( 'inline' === $this->general_setting( 'css_delivery', 'file' ) ) {
				$inlined = $this->inline_purged_css( $html, $url, $purged_css );
				if ( '' !== $inlined ) {
					return $this->purge_inline_styles( $inlined, $tokens, $safelist );
				}
				// Over the cap, or the tag could not be matched: fall through and
				// serve the purged FILE, which is still better than the full one.
			}

			$html = str_replace( $url, $dest_url, $html );

			// WordPress's inline block/theme.json CSS never reaches the combiner
			// (it is a <style> block, not a handle with a src), so purge it here.
			return $this->purge_inline_styles( $html, $tokens, $safelist );
		} catch ( Exception $e ) {
			return $html;
		} catch ( Error $e ) {
			return $html;   // PHP 7+ internal errors must not take the page down
		}
	}

	/**
	 * Purge the combined bundle where it was printed inline, plus WordPress's own
	 * inline blocks. Used when there is no <link> to rewrite.
	 *
	 * @param string $html
	 * @return string
	 */
	/**
	 * Add the class names the page's own script files can create to the page's
	 * tokens, so rules for elements a script builds after load are kept.
	 *
	 * Only local files the page loads with a src (inline scripts are already
	 * read with the HTML). Each file is read once and remembered for a week
	 * under its path, time and size.
	 *
	 * @param array  $tokens From FW_AO_Purger::collect_tokens().
	 * @param string $html
	 * @return array
	 */
	private function add_script_classes( array $tokens, $html ) {
		if ( ! preg_match_all( '#<script\b[^>]*\ssrc=([\'"])([^\'"]+)\1#i', $html, $m ) ) {
			return $tokens;
		}
		foreach ( array_unique( $m[2] ) as $src ) {
			$path = $this->url_to_path( html_entity_decode( strtok( $src, '?#' ), ENT_QUOTES ) );
			if ( ! $path || ! is_readable( $path ) ) {
				continue; // another site's script: not ours to read
			}
			$size = (int) @filesize( $path );
			if ( $size <= 0 || $size > 3 * MB_IN_BYTES ) {
				continue;
			}
			$tkey  = 'fw_ao_js_' . md5( $path . '|' . @filemtime( $path ) . '|' . $size . '|' . FW_AO_Purger::RULES_VERSION );
			$names = get_transient( $tkey );
			if ( ! is_array( $names ) ) {
				$names = FW_AO_Purger::collect_script_classes( (string) @file_get_contents( $path ) );
				set_transient( $tkey, $names, WEEK_IN_SECONDS );
			}
			foreach ( $names as $c ) {
				$tokens['classes'][ $c ] = true;
			}
		}
		return $tokens;
	}

	private function purge_inline_bundle( $html ) {
		$id = self::COMBINED_CSS_HANDLE . '-inline-css';
		if ( ! preg_match( '#(<style[^>]*\bid=([\'"])' . preg_quote( $id, '#' ) . '\2[^>]*>)(.*?)(</style>)#is', $html, $m ) ) {
			return $html;
		}

		$tokens = $this->add_script_classes( FW_AO_Purger::collect_tokens( $html ), $html );
		if ( empty( $tokens['classes'] ) && empty( $tokens['ids'] ) ) {
			return $html;
		}
		$safelist = $this->get_purge_safelist();
		$purged   = FW_AO_Purger::purge( $m[3], $tokens, $safelist );

		// Same guard as the file pass: a near-total wipe means the scan failed,
		// not that the page needs no CSS.
		if ( '' === trim( $purged ) || strlen( $purged ) < ( strlen( $m[3] ) * 0.02 ) ) {
			return $html;
		}

		$html = str_replace( $m[0], $m[1] . $purged . $m[4], $html );
		return $this->purge_inline_styles( $html, $tokens, $safelist );
	}

	/**
	 * Replace the combined stylesheet's <link> with an inline <style> carrying
	 * the purged CSS, so the page has no render-blocking stylesheet request.
	 *
	 * Returns '' (and changes nothing) when it should not or cannot be done, so
	 * the caller falls back to serving the purged FILE.
	 *
	 * @param string $html
	 * @param string $url    The combined stylesheet URL as it appears in the tag.
	 * @param string $purged The purged CSS.
	 * @return string Modified HTML, or '' to decline.
	 */
	private function inline_purged_css( $html, $url, $purged ) {
		if ( ! is_string( $purged ) || '' === trim( $purged ) ) {
			return '';
		}

		// Weigh what actually travels. Inlining moves these bytes into every HTML
		// response instead of a file the browser can cache, so past a certain size
		// it costs more than the request it saves - and unlike the enqueue-time
		// check, this measures the PURGED css.
		$gz  = function_exists( 'gzencode' ) ? strlen( gzencode( $purged, 6 ) ) : (int) ( strlen( $purged ) / 5 );
		$max = (int) apply_filters( 'fw:ext:asset-optimizer:css_inline_max_bytes', 51200 );
		if ( $gz > $max ) {
			return '';
		}

		// Match the whole <link> element carrying this href, whatever order its
		// attributes are in.
		$pattern = '#<link\b[^>]*\bhref=([\'"])' . preg_quote( $url, '#' ) . '\1[^>]*>#i';
		if ( ! preg_match( $pattern, $html ) ) {
			return '';
		}

		// @charset is only valid in a linked stylesheet, and a literal </style in
		// a string or comment would end the block early.
		$body = preg_replace( '#^\s*@charset\s+[^;]+;\s*#i', '', $purged );
		$body = str_ireplace( '</style', '<\/style', $body );

		$style = '<style id="' . esc_attr( self::COMBINED_CSS_HANDLE ) . '-inline-css">' . $body . '</style>';

		// A callback, not a replacement string: in a replacement, PHP reads `\0`–`\99` and `$n`
		// as back-references, and CSS is full of them (`content: "\00B7"` came out as the
		// matched <link> tag).
		return preg_replace_callback( $pattern, function () use ( $style ) { return $style; }, $html, 1 );
	}

	/**
	 * @internal
	 * Apply the Image quality setting to the core crop pipeline.
	 *
	 * @param int $quality Core's default (82).
	 * @return int
	 */
	public function _filter_image_crop_quality( $quality ) {
		$set = (int) $this->general_setting( 'image_quality', 0 );
		return ( $set >= 1 && $set <= 100 ) ? $set : $quality;
	}

	/**
	 * Drop an .htaccess into the cache directory so the generated files are
	 * cached for a year instead of revalidated on every visit.
	 *
	 * Measured before this existed: the combined CSS and JS came back with NO
	 * cache header at all, so a returning visitor re-requested both every time.
	 * Caching them forever is safe by construction, not by optimism - every
	 * filename contains a hash of its contents, so a rebuild is a different URL
	 * and a stale file can never be served.
	 *
	 * Apache only. On nginx/LiteSpeed the file is inert and the rules belong in
	 * the server config; the same one-year policy applies there.
	 */
	private function ensure_cache_headers( $dir ) {
		if ( '' === $dir || ! is_dir( $dir ) ) {
			return;
		}
		$file = trailingslashit( $dir ) . '.htaccess';
		if ( file_exists( $file ) ) {
			return;
		}
		$rules = "# Generated by the UnysonPlus Asset Optimizer - safe to delete, it is recreated.\n"
			. "# Every filename here contains a hash of the file's contents, so a rebuild\n"
			. "# produces a new URL and these can be cached indefinitely.\n"
			. "<IfModule mod_headers.c>\n"
			. "\t<FilesMatch \"\\.(css|js)$\">\n"
			. "\t\tHeader set Cache-Control \"public, max-age=31536000, immutable\"\n"
			. "\t</FilesMatch>\n"
			. "</IfModule>\n"
			. "<IfModule mod_expires.c>\n"
			. "\tExpiresActive On\n"
			. "\tExpiresByType text/css \"access plus 1 year\"\n"
			. "\tExpiresByType application/javascript \"access plus 1 year\"\n"
			. "</IfModule>\n";
		@file_put_contents( $file, $rules );
	}

	/**
	 * Is the static-asset cache policy switched on?
	 *
	 * @return bool
	 */
	private function static_cache_enabled() {
		return (bool) $this->get_general_setting( 'static_cache_headers' );
	}

	/**
	 * Does this server read .htaccess at all?
	 *
	 * Apache and LiteSpeed do; nginx ignores the file completely, so writing one
	 * there would look like it worked while changing nothing. The settings screen
	 * uses this to show the nginx config block instead of pretending.
	 *
	 * @return bool
	 */
	public static function server_reads_htaccess() {
		$sw = isset( $_SERVER['SERVER_SOFTWARE'] ) ? strtolower( (string) $_SERVER['SERVER_SOFTWARE'] ) : '';
		if ( '' === $sw ) {
			return true; // unknown - the rules are inert if unsupported, so write them.
		}
		return ( false !== strpos( $sw, 'apache' ) || false !== strpos( $sw, 'litespeed' ) );
	}

	/**
	 * Write (or remove) the wp-content/.htaccess block that gives static assets a
	 * long browser-cache lifetime.
	 *
	 * Why this is separate from ensure_cache_headers(): that one covers only this
	 * extension's OWN cache directory, where every filename contains a hash of the
	 * file's contents and `immutable` is therefore free of risk. This block covers
	 * everything else under wp-content - uploads, plugin and theme static files -
	 * which are not content-addressed, so the policy is deliberately one notch
	 * weaker: a year, but NOT `immutable`. `immutable` tells the browser not to
	 * revalidate even on an explicit reload, which would make a replaced image
	 * genuinely unfixable for a year; without it, a hard refresh still picks up a
	 * replacement.
	 *
	 * Measured on a live site before this existed: the extension's own files came
	 * back `max-age=31536000, immutable`, while uploads and theme fonts got the
	 * host default of 604800 (7 days) and plugin static JS came back with no
	 * Cache-Control header at all.
	 *
	 * Safety: the block is written through insert_with_markers(), so anything else
	 * already in wp-content/.htaccess (a security plugin's rules, a hotlink guard)
	 * is preserved, and switching the option off removes only our block. Every
	 * directive is wrapped in IfModule, so a server without mod_headers/mod_expires
	 * ignores it rather than returning a 500.
	 *
	 * @param bool|null $enabled Null = read the saved setting.
	 * @return bool True when the file now matches the requested state.
	 */
	public function sync_static_cache_htaccess( $enabled = null ) {
		if ( null === $enabled ) {
			$enabled = $this->static_cache_enabled();
		}
		if ( ! function_exists( 'insert_with_markers' ) ) {
			$misc = ABSPATH . 'wp-admin/includes/misc.php';
			if ( ! file_exists( $misc ) ) {
				return false;
			}
			require_once $misc;
		}
		// wp-content first (its result is the one reported), then wp-includes: core's
		// own scripts (jQuery, the emoji loader) carry a ?ver= too, and without a rule
		// they get whatever the host or the CDN defaults to - four hours, measured.
		$ok = $this->sync_static_cache_file( trailingslashit( WP_CONTENT_DIR ) . '.htaccess', $enabled );
		$this->sync_static_cache_file( trailingslashit( ABSPATH . WPINC ) . '.htaccess', $enabled );
		return $ok;
	}

	/**
	 * Write our block into one .htaccess, or take it out.
	 *
	 * @param string $file
	 * @param bool   $enabled
	 * @return bool
	 */
	private function sync_static_cache_file( $file, $enabled ) {
		if ( ! $enabled ) {
			// Nothing of ours to remove, and no reason to create the file.
			if ( ! file_exists( $file ) ) {
				return true;
			}
			return $this->remove_static_cache_rules( $file );
		}
		if ( ! is_writable( file_exists( $file ) ? $file : dirname( $file ) ) ) {
			return false;
		}
		return (bool) insert_with_markers( $file, self::HTACCESS_MARKER, $this->static_cache_rules() );
	}

	/**
	 * Strip our marker block out of an .htaccess, markers and all.
	 *
	 * insert_with_markers() with an empty list is the obvious way to do this, but
	 * it leaves the BEGIN/END pair behind with nothing between them - a block of
	 * dead comments sitting in the user's file for good after they switch the
	 * option off. This removes the whole thing, and deletes the file if ours was
	 * the only thing in it, so turning the setting off leaves no trace.
	 *
	 * @param string $file
	 * @return bool
	 */
	private function remove_static_cache_rules( $file ) {
		$lines = @file( $file, FILE_IGNORE_NEW_LINES );
		if ( false === $lines ) {
			return false;
		}
		$out    = array();
		$inside = false;
		foreach ( $lines as $line ) {
			$t = trim( $line );
			if ( ! $inside && 0 === strpos( $t, '# BEGIN ' . self::HTACCESS_MARKER ) ) {
				$inside = true;
				continue;
			}
			if ( $inside ) {
				if ( 0 === strpos( $t, '# END ' . self::HTACCESS_MARKER ) ) {
					$inside = false;
				}
				continue;
			}
			$out[] = $line;
		}
		if ( '' === trim( implode( '', $out ) ) ) {
			return @unlink( $file );
		}
		return false !== @file_put_contents( $file, rtrim( implode( "
", $out ) ) . "
" );
	}

	/**
	 * The .htaccess lines for the static-asset cache policy.
	 *
	 * @return string[]
	 */
	private function static_cache_rules() {
		/**
		 * File extensions given a long cache lifetime.
		 *
		 * @param string[] $exts
		 */
		$exts = (array) apply_filters(
			'fw_ao_static_cache_extensions',
			array( 'css', 'js', 'mjs', 'woff2', 'woff', 'ttf', 'otf', 'eot',
				'svg', 'png', 'jpe?g', 'gif', 'webp', 'avif', 'ico', 'mp4', 'webm' )
		);
		$match = implode( '|', array_map( 'strval', $exts ) );

		/**
		 * Cache lifetime in seconds for the rule above (default one year).
		 *
		 * @param int $seconds
		 */
		$ttl = (int) apply_filters( 'fw_ao_static_cache_max_age', YEAR_IN_SECONDS );
		$ttl = max( MINUTE_IN_SECONDS, $ttl );

		return array(
			'# Long browser-cache lifetime for static files in this folder.',
			'# Plugin, theme and WordPress assets carry a ?ver= that changes when they are updated,',
			"# and WordPress never overwrites an existing upload's filename, so a visitor",
			'# cannot be served a stale file by a normal update. Note this is NOT marked',
			'# immutable: replacing a file in place still takes effect on a hard refresh.',
			'<IfModule mod_headers.c>',
			"	<FilesMatch \"\.(" . $match . ')$">',
			"		Header set Cache-Control \"public, max-age=" . $ttl . '"',
			"	</FilesMatch>",
			'</IfModule>',
		);
	}

	/**
	 * The equivalent nginx config, shown on the settings screen when the server
	 * does not read .htaccess.
	 *
	 * @return string
	 */
	public static function static_cache_nginx_snippet() {
		return "location ~* ^/wp-content/.*\.(css|js|woff2?|ttf|otf|eot|svg|png|jpe?g|gif|webp|avif|ico|mp4|webm)$ {
"
			. "    add_header Cache-Control \"public, max-age=31536000\";
}";
	}

	/**
	 * WordPress prints these stylesheets INLINE, which puts them out of reach of
	 * both the combiner and the purger - they are not handles with a src, they
	 * are <style> blocks in the head. On a page built with the page builder
	 * rather than blocks, `global-styles-inline-css` alone measured 23,883 bytes
	 * with 75% of it unmatched.
	 *
	 * Only WordPress's own block/theme.json output is touched. The plugin's and
	 * theme's own inline styles (preset CSS, header/footer custom CSS) are left
	 * alone: they are generated FROM the site's settings, so they are already
	 * exactly what the site asked for - measured 0% unused.
	 *
	 * @return string[]
	 */
	private function purgeable_inline_style_ids() {
		return apply_filters( 'fw:ext:asset-optimizer:purgeable_inline_style_ids', array(
			'global-styles-inline-css',
			'wp-block-library-inline-css',
			'classic-theme-styles-inline-css',
		) );
	}

	/**
	 * Purge the WordPress core inline <style> blocks in place.
	 *
	 * @param string $html
	 * @param array  $tokens
	 * @param array  $safelist
	 * @return string
	 */
	private function purge_inline_styles( $html, array $tokens, array $safelist ) {
		foreach ( $this->purgeable_inline_style_ids() as $id ) {
			$html = preg_replace_callback(
				'#(<style[^>]*\bid=([\'"])' . preg_quote( $id, '#' ) . '\2[^>]*>)(.*?)(</style>)#is',
				function ( $m ) use ( $tokens, $safelist ) {
					$purged = FW_AO_Purger::purge( $m[3], $tokens, $safelist );
					// Same guard as the file pass: a near-total wipe means the
					// scan failed, not that the page needs no CSS.
					if ( '' === trim( $purged ) || strlen( $purged ) < ( strlen( $m[3] ) * 0.02 ) ) {
						return $m[0];
					}
					return $m[1] . $purged . $m[4];
				},
				$html
			);
		}
		return $html;
	}

	/* ---------------------------------------------------------------------
	 * LCP image preload
	 * ------------------------------------------------------------------- */

	/**
	 * Hold the first paint until the first headline is read, on pages where a script comes before it.
	 * On wherever the optimizer works on a page; `fw_ao_first_paint` turns it off.
	 *
	 * @return bool
	 */
	public function first_paint_enabled() {
		if ( is_admin() || $this->request_is_editor() || $this->request_is_excluded() ) {
			return false;
		}
		return (bool) apply_filters( 'fw_ao_first_paint', true );
	}

	/** Whether to emit a preload for the page's likely LCP image. */
	public function preload_lcp_enabled() {
		if ( empty( $this->general_setting( 'preload_lcp_image', false ) ) ) {
			return false;
		}
		if ( is_admin() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return false;
		}
		return true;
	}

	/**
	 * Tell the browser about the hero image before it has parsed the CSS.
	 *
	 * This is not a bytes optimisation - it is a discovery-order one, and on the
	 * measured site it is the largest user-visible win available: LCP was 3.9s
	 * live, on an image the browser cannot find until it has downloaded the
	 * stylesheet, built the layout and reached that element.
	 *
	 * The hero is taken to be the first <img> that is NOT lazy-loaded, which is
	 * what WordPress's own above-the-fold heuristic produces (core omits
	 * loading="lazy" from the first in-content image for the same reason). If a
	 * page has none, nothing is emitted - a wrong guess would cost a wasted
	 * download, so the rule stays narrow.
	 *
	 * @internal
	 * @param string $html
	 * @return string
	 */
	public function preload_lcp_image( $html ) {
		try {
			// fw_image_tag() prints exact per-device preloads next to a hero <picture>
			// (one link per breakpoint, each with its own media query) and marks them
			// data-fw-hoist. In <body> they would be found no earlier than the image
			// itself, so move them into <head>; they then also stand in for the guess
			// below, which cannot see a <picture>'s per-device sources.
			if ( false !== strpos( $html, 'data-fw-hoist' ) && preg_match_all( '#<link\b[^>]*\bdata-fw-hoist\b[^>]*>#i', $html, $hoist ) ) {
				$head_end = stripos( $html, '</head>' );
				if ( false !== $head_end ) {
					$moved = '';
					foreach ( array_unique( $hoist[0] ) as $tag ) {
						$html   = str_replace( $tag, '', $html );
						$moved .= str_replace( ' data-fw-hoist', '', $tag ) . "\n";
					}
					$head_end = stripos( $html, '</head>' );
					$html     = substr( $html, 0, $head_end ) . $moved . substr( $html, $head_end );
				}
			}
			$body = stripos( $html, '<body' );
			if ( false === $body ) {
				return $html;
			}
			// Something in the <head> already preloads an image: don't compete.
			// Only the head counts. An element further down may print a preload
			// for its own picture (a scene's opening frame), and that says nothing
			// about the hero: counting it left a first section's background photo,
			// the largest thing on a phone's first screen, without its preload.
			if ( false !== stripos( substr( $html, 0, $body ), 'rel="preload" as="image"' ) ) {
				return $html;
			}

			// Start AFTER the site header. "First non-lazy image" sounds like the
			// hero and is not: on the measured page it selected the 40px logo
			// while the actual LCP element was a large illustration further down
			// the first screen. Preloading the logo spends the browser's early
			// bandwidth on something it was going to fetch anyway and leaves the
			// real LCP exactly as late as before.
			$start = $body;
			$hdr   = stripos( $html, '</header>', $body );
			if ( false !== $hdr ) {
				$start = $hdr;
			}

			// A first section with a background photo: that photo is the hero, not
			// the first <img> further down. (On a page whose hero was an animation
			// over a photo, the guess below preloaded a screenshot from the third
			// section at high priority, and the photo itself waited for the CSS.)
			if ( preg_match( '#<section\b[^>]*>#i', $html, $sec, 0, $start )
				&& preg_match( '#\sstyle\s*=\s*"([^"]*)"#i', $sec[0], $st )
				&& preg_match( '#background-image\s*:[^;]*?url\(\s*[\'"]?([^\'")\s]+\.(?:jpe?g|png|webp|avif))[\'"]?\s*\)#i', html_entity_decode( $st[1], ENT_QUOTES ), $bg ) ) {
				$src  = $bg[1];
				$avif = $this->avif_enabled() ? FW_AO_Avif::existing_url( $src ) : false;
				$link = $avif
					? '<link rel="preload" as="image" href="' . esc_url( $avif ) . '" type="image/avif" fetchpriority="high">'
					: '<link rel="preload" as="image" href="' . esc_url( $src ) . '" fetchpriority="high">';
				$head_end = stripos( $html, '</head>' );
				return false === $head_end ? $html : substr( $html, 0, $head_end ) . $link . "\n" . substr( $html, $head_end );
			}

			if ( ! preg_match_all( '#<img\b[^>]*>#i', substr( $html, $start ), $imgs ) ) {
				return $html;
			}

			// Only the first few content images are candidates. Beyond that we are
			// guessing at something below the fold, and eagerly loading it would
			// cost bandwidth to no benefit.
			$candidates = array_slice( $imgs[0], 0, 3 );

			$hero = '';
			foreach ( $candidates as $tag ) {
				// NOTE: a lazy image is NOT skipped here, which looks wrong and is
				// the whole point. On the measured page the LCP element itself
				// carried loading="lazy" - the page builder marks every image lazy,
				// including the one in the hero - so the browser was deliberately
				// deferring the exact element that defines the LCP. Skipping lazy
				// images found nothing to preload and left that bug in place. The
				// hero's lazy attribute is removed below.
				//
				// Chrome ignores an LCP candidate smaller than a few thousand
				// square pixels, so anything declaring itself tiny is not it.
				if ( preg_match( '#\bwidth\s*=\s*([\'"])(\d+)\1#i', $tag, $w ) && (int) $w[2] < 150 ) {
					continue;
				}
				if ( preg_match( '#\bheight\s*=\s*([\'"])(\d+)\1#i', $tag, $h ) && (int) $h[2] < 150 ) {
					continue;
				}
				// Logos, icons and tracking pixels are never the LCP.
				if ( preg_match( '#\b(class|id)\s*=\s*([\'"])[^\'"]*\b(logo|icon|avatar|badge|pixel|spinner)\b#i', $tag ) ) {
					continue;
				}
				if ( ! preg_match( '#\bsrc\s*=\s*([\'"])(.*?)\1#i', $tag ) ) {
					continue;
				}
				$hero = $tag;
				break;
			}
			if ( '' === $hero ) {
				return $html;
			}

			preg_match( '#\bsrc\s*=\s*([\'"])(.*?)\1#i', $hero, $m );
			$src = $m[2];
			if ( '' === $src || 0 === stripos( $src, 'data:' ) ) {
				return $html;
			}
			$srcset = preg_match( '#\bsrcset\s*=\s*([\'"])(.*?)\1#i', $hero, $m2 ) ? $m2[2] : '';
			$sizes  = preg_match( '#\bsizes\s*=\s*([\'"])(.*?)\1#i', $hero, $m3 ) ? $m3[2] : '';

			$link = '<link rel="preload" as="image" href="' . esc_url( $src ) . '"'
				. ( $srcset ? ' imagesrcset="' . esc_attr( $srcset ) . '"' : '' )
				. ( $sizes ? ' imagesizes="' . esc_attr( $sizes ) . '"' : '' )
				. ' fetchpriority="high">';

			// Rewrite the hero tag itself:
			//   - drop loading="lazy" (preloading an image the browser has been
			//     told to defer is self-defeating - the two directives fight and
			//     the browser warns about it in the console),
			//   - add fetchpriority="high" so it stays ahead of the other images
			//     once discovered.
			// The preload sets priority for the FETCH; these keep it for the
			// ELEMENT. Neither half is much use without the other.
			$new_hero = preg_replace( '#\s*\bloading\s*=\s*([\'"])lazy\1#i', '', $hero );
			if ( ! preg_match( '#\bfetchpriority\s*=#i', $new_hero ) ) {
				$new_hero = preg_replace( '#<img\b#i', '<img fetchpriority="high"', $new_hero, 1 );
			}
			if ( $new_hero !== $hero ) {
				$pos = strpos( $html, $hero, $start );
				if ( false !== $pos ) {
					$html = substr_replace( $html, $new_hero, $pos, strlen( $hero ) );
				}
			}

			$head = stripos( $html, '</head>' );
			if ( false === $head ) {
				return $html;
			}
			return substr_replace( $html, $link . "\n", $head, 0 );
		} catch ( Exception $e ) {
			return $html;
		} catch ( Error $e ) {
			return $html;
		}
	}

	/**
	 * Cache stats for the settings page: number of combined files and their
	 * total size in bytes.
	 *
	 * @return array{count:int, bytes:int}
	 */
	public function get_cache_stats() {
		$dir = $this->cache_dir();
		if ( $dir === '' ) {
			return array( 'count' => 0, 'bytes' => 0 );
		}
		$files = self::bundle_files( $dir );
		$count = 0;
		$bytes = 0;
		if ( $files ) {
			foreach ( $files as $f ) {
				$count++;
				$bytes += (int) @filesize( $f );
			}
		}
		return array( 'count' => $count, 'bytes' => $bytes );
	}

	/** URL (with nonce) for the Clear-cache action button. */
	public static function get_clear_cache_url() {
		return wp_nonce_url(
			admin_url( 'admin-post.php?action=' . self::ACTION_CLEAR_CACHE ),
			self::NONCE_ACTION
		);
	}

	/** URL (with nonce) for the Clear Cloudflare cache button. */
	public static function get_clear_edge_url() {
		return wp_nonce_url(
			admin_url( 'admin-post.php?action=' . self::ACTION_CLEAR_EDGE ),
			self::NONCE_ACTION
		);
	}

	/** URL (with nonce) for the Rescan action button. */
	public static function get_rescan_url() {
		return wp_nonce_url(
			admin_url( 'admin-post.php?action=' . self::ACTION_RESCAN ),
			self::NONCE_ACTION
		);
	}

	/**
	 * @internal
	 * admin-post handler: clear the cached combined files.
	 */
	public function handle_clear_cache() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'fw' ) );
		}
		check_admin_referer( self::NONCE_ACTION );

		$this->purge_cache_files();
		// Only the button does this: the automatic clears keep the fonts, which do not change with the site's code.
		FW_AO_Fonts::clear( $this->local_fonts_dir() );
		FW_AO_Edge_Cache::flag( 'optimizer cache cleared' );

		wp_safe_redirect( add_query_arg( 'fw-ao-notice', 'cleared', self::get_page_url() ) );
		exit;
	}

	/**
	 * @internal
	 * admin-post handler: clear the CDN's copies of this site's pages, now.
	 *
	 * The automatic clear follows what WordPress can see change. Files uploaded
	 * by FTP, a database import or a change made on the CDN's side are invisible
	 * to it, and this is the way to clear after those. It runs at once (not at
	 * the end of the request, and not held back by the ten-second lock) so the
	 * person gets the real answer on the next screen.
	 */
	public function handle_clear_edge() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'fw' ) );
		}
		check_admin_referer( self::NONCE_ACTION );

		$result = FW_AO_Edge_Cache::can_purge() ? FW_AO_Edge_Cache::purge( 'cleared by hand' ) : array( 'ok' => false );

		wp_safe_redirect( add_query_arg( 'fw-ao-notice', ! empty( $result['ok'] ) ? 'edge-cleared' : 'edge-failed', self::get_page_url() ) );
		exit;
	}

	/**
	 * @internal
	 * admin-post handler: forget the discovered lists and re-scan the frontend.
	 */
	public function handle_rescan() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'fw' ) );
		}
		check_admin_referer( self::NONCE_ACTION );

		// Forget the discovered handle maps, then re-populate from a fresh fetch.
		delete_option( self::KNOWN_CSS_HANDLES_OPTION );
		delete_option( self::KNOWN_JS_HANDLES_OPTION );
		wp_cache_delete( self::KNOWN_CSS_HANDLES_OPTION, 'options' );
		wp_cache_delete( self::KNOWN_JS_HANDLES_OPTION, 'options' );
		delete_option( self::SIGMAP_CSS_OPTION );
		delete_option( self::SIGMAP_JS_OPTION );
		wp_cache_delete( self::SIGMAP_CSS_OPTION, 'options' );
		wp_cache_delete( self::SIGMAP_JS_OPTION, 'options' );
		delete_option( self::SEEN_CSS_OPTION );
		delete_option( self::SEEN_JS_OPTION );
		wp_cache_delete( self::SEEN_CSS_OPTION, 'options' );
		wp_cache_delete( self::SEEN_JS_OPTION, 'options' );

		// A changed list usually means a changed bundle - drop stale files too,
		// and forget what each page remembered about its own handles.
		$this->purge_cache_files();
		$this->forget_page_css_handles();
		FW_AO_Edge_Cache::flag( 'optimizer re-scan' );

		$this->discover_handles();

		wp_safe_redirect( add_query_arg( 'fw-ao-notice', 'rescanned', self::get_page_url() ) );
		exit;
	}

	/**
	 * One-shot migration from the previous "CSS Combiner" extension.
	 *
	 * The old extension stored data under different keys; we copy it over
	 * the first time the new extension boots so saved selections survive
	 * the rename. Reads the underlying WP options directly because the old
	 * extension no longer exists, so fw_get_db_ext_settings_option() would
	 * trigger an "Invalid extension" warning.
	 */
	private function maybe_migrate() {
		if ( get_option( self::MIGRATION_OPTION ) ) {
			return;
		}

		// 1. Migrate the discovered-handles map.
		$old_known = get_option( 'fw_ext_css_combiner_known_handles', null );
		if ( is_array( $old_known ) && ! empty( $old_known ) ) {
			update_option( self::KNOWN_CSS_HANDLES_OPTION, $old_known, false );
		}
		delete_option( 'fw_ext_css_combiner_known_handles' );

		// 2. Migrate the user's saved checkbox state. The Unyson settings store
		// for an extension is one WP option named "fw_ext_settings_options:{slug}"
		// holding an array of option_id => value.
		$old_settings = get_option( 'fw_ext_settings_options:css-combiner', null );
		if ( is_array( $old_settings ) && isset( $old_settings['handles'] ) ) {
			$new_settings = get_option( 'fw_ext_settings_options:asset-optimizer', array() );
			if ( ! is_array( $new_settings ) ) {
				$new_settings = array();
			}
			// Old option id was 'handles'; new is 'css_handles' (future-proof
			// for a parallel 'js_handles' list). Don't overwrite if user has
			// already saved under the new slug somehow.
			if ( ! isset( $new_settings['css_handles'] ) ) {
				$new_settings['css_handles'] = $old_settings['handles'];
				update_option( 'fw_ext_settings_options:asset-optimizer', $new_settings, false );
			}
		}
		delete_option( 'fw_ext_settings_options:css-combiner' );

		// 3. Best-effort: wipe the old cache directory so disk doesn't grow.
		$uploads = wp_upload_dir();
		if ( empty( $uploads['error'] ) ) {
			$old_dir = trailingslashit( $uploads['basedir'] ) . 'unysonplus-css-combiner';
			if ( is_dir( $old_dir ) ) {
				$old_files = glob( $old_dir . '/combined-*.css' );
				if ( $old_files ) {
					foreach ( $old_files as $f ) {
						@unlink( $f );
					}
				}
				@rmdir( $old_dir );
			}
		}

		update_option( self::MIGRATION_OPTION, 1, true );
	}

	/**
	 * One-time: drop the discovered-handle maps from autoload on installs that
	 * saved them before this version (they were stored with autoload=yes).
	 * update_option alone can't fix a STABLE map - WP skips the autoload change
	 * when the value is unchanged - so delete + re-add is needed to force
	 * autoload=no. New writes already pass false. These maps are only read on
	 * the frontend combine pass + settings page, so autoloading them taxed every
	 * admin / cron / REST / AJAX request for nothing.
	 *
	 * The guard flag is itself autoloaded (a 1-byte scalar), so this check is a
	 * free in-memory read on every subsequent request - no extra query.
	 */
	private function maybe_fix_autoload() {
		if ( get_option( self::AUTOLOAD_FIX_OPTION ) ) {
			return;
		}
		foreach ( array( self::KNOWN_CSS_HANDLES_OPTION, self::KNOWN_JS_HANDLES_OPTION ) as $opt ) {
			$val = get_option( $opt, null );
			if ( null !== $val ) {
				delete_option( $opt );
				add_option( $opt, $val, '', false ); // autoload = no
			}
		}
		update_option( self::AUTOLOAD_FIX_OPTION, 1, true ); // tiny flag: autoload OK
	}

	/**
	 * Returns the map of every CSS handle ever seen on the frontend:
	 *   array( handle => src )
	 *
	 * Backend/admin-only stylesheets are stripped on the way out, so even a
	 * list captured by an older build (which could pick up admin-bar styles or
	 * builder option-type CSS) is self-healing - the settings page and the
	 * combiner both go through here.
	 */
	public function get_known_css_handles() {
		// Memoized: filtering calls src_is_dead()->url_to_path() (a disk stat) for
		// every stored handle, and this getter is hit from several call sites in
		// one request (the combine pass, the settings page, exclusion recompute).
		// The underlying option only changes at shutdown (remember_css_handles,
		// which invalidates this cache), so one filter pass per request suffices.
		if ( null !== $this->known_css_cache ) {
			return $this->known_css_cache;
		}
		$known = get_option( self::KNOWN_CSS_HANDLES_OPTION, array() );
		if ( ! is_array( $known ) ) {
			return $this->known_css_cache = array();
		}
		foreach ( $known as $handle => $src ) {
			if ( $this->is_backend_css_handle( $handle, $src ) || $this->src_is_dead( $src ) ) {
				unset( $known[ $handle ] );
			}
		}
		$known = $this->prune_stale_handles( $known, self::SEEN_CSS_OPTION );
		return $this->known_css_cache = $known;
	}
	/** @var array|null Per-request cache for get_known_css_handles(). */
	private $known_css_cache = null;
	/** @var array|null Per-request cache for get_known_js_handles(). */
	private $known_js_cache = null;

	/**
	 * Whether a remembered src is "dead" - a SAME-HOST (or root-relative) asset
	 * whose file no longer exists on disk, e.g. left behind by a plugin/theme
	 * that was since deactivated or deleted. Used to prune the discovered lists.
	 *
	 * Conservative on purpose: a src on a DIFFERENT host (CDN / asset offload)
	 * is never judged dead - we can't stat it, so we keep it.
	 *
	 * @param string $src
	 * @return bool
	 */
	/**
	 * Records that these handles were seen on this request, and seeds a stamp
	 * for any mapped handle that has none yet.
	 *
	 * The discovered map only ever grew: once a handle was recorded it stayed
	 * forever, because the only pruning signals were "admin-only" and
	 * src_is_dead() (the FILE is gone). A stylesheet the site stops enqueueing -
	 * a theme that calls wp_dequeue_style() on its parent, a plugin that drops
	 * an asset - keeps its file on disk, so neither signal fires and the bundle
	 * goes on shipping CSS no page asks for. That is not cosmetic: the resurrected
	 * stylesheet re-enters the cascade and can override the live theme.
	 *
	 * A date stamp per handle gives the missing signal. Any page view that
	 * enqueues a handle refreshes it, so only a handle nothing enqueues any more
	 * ages out. Stamps are day-resolution and written only when they change, so
	 * a busy site writes this option once a day, not once a request.
	 *
	 * @param string   $option  Seen-map option name.
	 * @param string[] $handles Handles seen on this request.
	 * @param array    $known   The handle => src map just persisted.
	 */
	private function touch_seen_handles( $option, $handles, $known ) {
		$seen = get_option( $option, array() );
		if ( ! is_array( $seen ) ) {
			$seen = array();
		}

		$today   = (int) floor( time() / DAY_IN_SECONDS );
		$changed = false;

		foreach ( $handles as $handle ) {
			if ( ! array_key_exists( $handle, $known ) ) {
				continue; // not something we kept (backend, src-less, the bundle itself)
			}
			if ( ! isset( $seen[ $handle ] ) || (int) $seen[ $handle ] !== $today ) {
				$seen[ $handle ] = $today;
				$changed         = true;
			}
		}

		// Seed anything already in the map but never stamped - an install
		// upgrading into this code. Ageing starts now rather than retroactively,
		// so an upgrade never prunes a handle it has not had a chance to see.
		foreach ( $known as $handle => $src ) {
			if ( ! isset( $seen[ $handle ] ) ) {
				$seen[ $handle ] = $today;
				$changed         = true;
			}
		}

		// Drop stamps for handles no longer mapped, so this option cannot grow
		// without bound as handles come and go.
		foreach ( $seen as $handle => $day ) {
			if ( ! array_key_exists( $handle, $known ) ) {
				unset( $seen[ $handle ] );
				$changed = true;
			}
		}

		if ( $changed ) {
			update_option( $option, $seen, false ); // frontend-only data, never autoload
			wp_cache_delete( $option, 'options' );
		}
	}

	/**
	 * Drops handles that have gone unseen for HANDLE_STALE_DAYS.
	 *
	 * Pruning is deliberately safe to get wrong in the generous direction: a
	 * handle removed here is simply absent from the bundle, and
	 * suppress_absorbed_css_tag() only blanks the <link> of a handle that WAS
	 * absorbed - so a page that still enqueues it prints its own tag as usual
	 * and the next shutdown sweep puts it straight back. The cost of an
	 * over-eager prune is one uncombined request; the cost of never pruning is
	 * the stale-override bug above.
	 *
	 * @param array  $known  handle => src.
	 * @param string $option Seen-map option name.
	 * @return array
	 */
	private function prune_stale_handles( $known, $option ) {
		if ( empty( $known ) ) {
			return $known;
		}
		$seen = get_option( $option, array() );
		if ( ! is_array( $seen ) || empty( $seen ) ) {
			return $known; // nothing stamped yet - nothing has aged
		}

		$cutoff = (int) floor( time() / DAY_IN_SECONDS ) - (int) self::HANDLE_STALE_DAYS;

		foreach ( $known as $handle => $src ) {
			// An unstamped handle is new, not stale; touch_seen_handles() seeds
			// it at the next shutdown.
			if ( isset( $seen[ $handle ] ) && (int) $seen[ $handle ] < $cutoff ) {
				unset( $known[ $handle ] );
			}
		}

		return $known;
	}

	private function src_is_dead( $src ) {
		if ( ! is_string( $src ) || $src === '' ) {
			return false; // inline-only / src-less handle - keep
		}

		// Only judge same-site assets; a foreign host (CDN / offload) we can't
		// stat, so never call it dead. A local asset is dead only when the
		// (sub-directory-aware) resolver can't find it on disk.
		if ( ! $this->is_local_src( $src ) ) {
			return false;
		}

		return $this->url_to_path( $src ) === false;
	}

	/**
	 * Stop WordPress adding its emoji detection script and stylesheet (opt-in).
	 * Current browsers draw emoji themselves; the script only swaps them for
	 * images on browsers that cannot.
	 *
	 * @internal
	 */
	public function drop_emoji() {
		if ( is_admin() || empty( $this->general_setting( 'drop_emoji', false ) ) ) {
			return;
		}
		remove_action( 'wp_head', 'print_emoji_detection_script', 7 );
		remove_action( 'wp_print_styles', 'print_emoji_styles' );
		remove_action( 'wp_enqueue_scripts', 'wp_enqueue_emoji_styles' );
		remove_filter( 'the_content_feed', 'wp_staticize_emoji' );
		remove_filter( 'comment_text_rss', 'wp_staticize_emoji' );
		remove_filter( 'wp_mail', 'wp_staticize_emoji_for_email' );
		add_filter( 'emoji_svg_url', '__return_false' );
		add_filter(
			'wp_resource_hints',
			function ( $urls, $relation ) {
				if ( 'dns-prefetch' !== $relation ) {
					return $urls;
				}
				return array_values(
					array_filter(
						(array) $urls,
						function ( $u ) {
							$u = is_array( $u ) && isset( $u['href'] ) ? $u['href'] : $u;
							return ! is_string( $u ) || false === strpos( $u, 's.w.org/images/core/emoji' );
						}
					)
				);
			},
			10,
			2
		);
	}

	/**
	 * Stop admin-only stylesheets being requested on the front end (opt-in).
	 *
	 * is_backend_css_handle() already identifies these, but it is only consulted
	 * when BUILDING the combined file: excluding a handle from the bundle leaves
	 * its original <link> in place, so the browser still fetches it as a separate
	 * render-blocking request. On a measured page that was dashicons at 35.6 KB,
	 * 100% unused, downloaded by every logged-out visitor for an icon font that
	 * belongs to wp-admin. Excluding it from the bundle never addressed that; only
	 * dequeuing does.
	 *
	 * Three deliberate limits:
	 *
	 *  - It stands down while the admin TOOLBAR is showing. The toolbar draws its
	 *    own glyphs from dashicons, so dequeuing it there would visibly break the
	 *    bar for logged-in users - and they are not the visitors whose page weight
	 *    this is about.
	 *  - It stands down for the front-end editor, which renders option-type CSS
	 *    outside wp-admin and needs it (the same reason the rest of the optimizer
	 *    does, see request_is_editor()).
	 *  - It honours the URL-exclusion list, so a page can opt out.
	 *
	 * Opt-in because "admin-only" is a judgement about intent: a theme is free to
	 * use a dashicon on the public site, and if it does, this would take the glyphs
	 * away. The setting is the user's confirmation that it does not.
	 *
	 * @internal
	 */
	public function dequeue_admin_assets() {
		if ( empty( $this->general_setting( 'drop_admin_assets', false ) ) ) {
			return;
		}
		if ( $this->request_is_editor() || $this->request_is_excluded() ) {
			return;
		}
		// The toolbar needs its icons; is_admin_bar_showing() is reliable by this
		// point (wp_enqueue_scripts runs after the bar has been decided).
		if ( function_exists( 'is_admin_bar_showing' ) && is_admin_bar_showing() ) {
			return;
		}

		$styles = wp_styles();
		if ( ! $styles || empty( $styles->queue ) ) {
			return;
		}

		// Resolve the queue to its full dependency closure first: dashicons usually
		// arrives as a DEPENDENCY of another handle rather than queued directly, so
		// walking $styles->queue alone would miss it.
		$styles->all_deps( $styles->queue );

		foreach ( $styles->to_do as $handle ) {
			$src = isset( $styles->registered[ $handle ] ) ? $styles->registered[ $handle ]->src : '';
			if ( $this->is_backend_css_handle( $handle, (string) $src ) ) {
				wp_dequeue_style( $handle );
				wp_deregister_style( $handle );
			}
		}

		// all_deps() populated to_do as a side effect; clear it so the normal
		// print pass recomputes against the queue we just changed.
		$styles->to_do = array();
	}

	/**
	 * Whether a stylesheet is a backend/admin-only asset that must never enter
	 * the frontend combined file.
	 *
	 * The extension only hooks on the frontend, but a logged-in admin browsing
	 * the site still drags the admin bar (and its dashicons/pointer styles)
	 * onto the page, and the page-builder can enqueue option-type CSS while
	 * rendering. Those are only ever needed inside wp-admin / the builder
	 * modals, so we exclude them by handle and by source path.
	 *
	 * @param string $handle
	 * @param string $src
	 * @return bool
	 */
	private function is_backend_css_handle( $handle, $src ) {
		static $admin_handles = array( 'admin-bar', 'dashicons', 'wp-pointer' );
		if ( in_array( $handle, $admin_handles, true ) ) {
			return true;
		}

		if ( ! is_string( $src ) || $src === '' ) {
			return false;
		}

		// Backend asset paths: WordPress core admin, and Unyson / extension
		// option-type styles which only load inside the builder/options UI.
		// Also the dashicons FILE regardless of which handle registered it (e.g.
		// `fw-option-type-wp-editor-dashicons` points at wp-includes/css/
		// dashicons.min.css) - it's the wp-admin/editor icon font; visitors never
		// need its ~46KB of icon rules in the bundle.
		static $needles = array(
			'/wp-admin/',
			'/includes/option-types/',
			'/wp-includes/css/dashicons',
		);
		foreach ( $needles as $needle ) {
			if ( stripos( $src, $needle ) !== false ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Fires one internal HTTP request to the home URL so the frontend hooks
	 * run and populate BOTH the known-CSS and known-JS handle maps. The single
	 * request triggers both shutdown sweeps, so callers don't need two hits.
	 */
	public function discover_handles() {
		// One-time token authorising the cache-bust on the crawled request (see
		// _init). Short TTL - the crawl completes in seconds - and single-use.
		$token = wp_generate_password( 24, false );
		set_transient( self::DISCOVERY_TOKEN_PREFIX . $token, 1, MINUTE_IN_SECONDS );

		$url  = add_query_arg( self::DISCOVERY_QUERY_ARG, $token, home_url( '/' ) );
		$args = array(
			'timeout' => 15,
			'headers' => array(
				'Cache-Control' => 'no-cache, no-store, max-age=0',
				'Pragma'        => 'no-cache',
			),
			'cookies' => array(),
		);

		// Verify TLS by default; only a certificate failure on this self-loopback
		// (e.g. a self-signed local cert) falls back to unverified - never a
		// blanket disable. Discovery is best-effort anyway (the shutdown sweeps
		// also populate the maps organically), so a hard failure is non-fatal.
		$res = wp_remote_get( $url, $args );
		if ( is_wp_error( $res ) && false !== stripos( $res->get_error_message(), 'ssl' ) ) {
			$args['sslverify'] = false;
			wp_remote_get( $url, $args );
		}

		wp_cache_delete( self::KNOWN_CSS_HANDLES_OPTION, 'options' );
		wp_cache_delete( self::KNOWN_JS_HANDLES_OPTION, 'options' );
	}

	/* ---------------------------------------------------------------------
	 * General settings (master toggles, logged-out-only, URL exclusions)
	 * ------------------------------------------------------------------- */

	/**
	 * The extension's settings store, memoized for the request. general_setting()
	 * is hit ~8-12x per request (should_combine alone reads it 3x, plus css_scope
	 * and both combine passes); the store never changes mid-request on the front
	 * end (admin saves redirect via PRG), so reading it once is safe and saves the
	 * repeated fetch + array validation.
	 *
	 * @var array|null
	 */
	/** Memoized result of request_is_editor(). */
	private $request_is_editor_cache = null;

	/** Whether to warm below-the-fold images after load. */
	public function warm_images_enabled() {
		return ! empty( $this->general_setting( 'warm_images', false ) );
	}

	/**
	 * Fetch the below-the-fold images into cache once the page has finished loading.
	 *
	 * A lazy image is not requested until the reader scrolls near it, so on a long page the
	 * picture arrives into an empty slot a beat after the text - which reads as a slow site
	 * even when the file is small and the server is quick. Measured on a real page: the first
	 * content image was not even REQUESTED until 13.9 s, yet took 175 ms to arrive. The wait
	 * was never the download; it was that nothing had asked for it yet.
	 *
	 * So: after `load`, when the connection is idle, quietly fetch what is left. By the time
	 * the reader scrolls there, it is a cache hit and the image is simply already there.
	 *
	 * Why this does NOT simply flip the images to `loading="eager"`, which would be the
	 * obvious implementation: a `sizes="auto"` image - WordPress emits these, and `auto` is
	 * only valid together with `loading="lazy"` - would have its `sizes` become invalid the
	 * moment it stopped being lazy, and the browser would fall back to `100vw`, fetching the
	 * LARGEST candidate for a small slot. Strictly worse than doing nothing. Warming through a
	 * separate request leaves every attribute alone and lets the browser pick for itself
	 * later, from cache.
	 *
	 * Deliberately conservative, because this spends a visitor's bandwidth on something they
	 * have not asked for yet: it waits for `load`, then for an idle moment; it skips Save-Data
	 * and 2G outright; it fetches ONE image at a time so it never competes with something the
	 * reader is actually waiting for; and it stops after a cap. Images the browser has already
	 * loaded are skipped.
	 *
	 * Note this is for READERS, not for scores: Lighthouse never scrolls, so these images do
	 * not load during an audit either way and the number will not move.
	 *
	 * @internal
	 */
	public function print_image_warmer() {
		/**
		 * How many below-the-fold images to warm, at most.
		 *
		 * @param int $max Default 24.
		 */
		$max = (int) apply_filters( 'fw:ext:asset-optimizer:warm_images_max', 24 );
		if ( $max < 1 ) {
			return;
		}

		$js = <<<'JS'
(function(){
var MAX=__MAX__;
function cands(img){
 var ss=img.getAttribute('srcset'),out=[];
 if(ss){ss.split(',').forEach(function(p){
  var m=p.trim().match(/^(\S+)(?:\s+([\d.]+)([wx]))?$/);
  if(m){out.push({u:m[1],w:m[3]==='w'?parseFloat(m[2]):0});}
 });}
 return out;
}
function pick(img){
 var c=cands(img),need=img.getBoundingClientRect().width*(window.devicePixelRatio||1);
 if(!c.length){return img.getAttribute('src')||'';}
 var byW=c.filter(function(o){return o.w>0;});
 if(byW.length&&need>0){
  byW.sort(function(a,b){return a.w-b.w;});
  for(var i=0;i<byW.length;i++){if(byW[i].w>=need){return byW[i].u;}}
  return byW[byW.length-1].u;
 }
 return c[0].u;
}
function run(){
 var c=navigator.connection;
 if(c&&(c.saveData||/(^|-)2g$/.test(c.effectiveType||''))){return;}
 var list=[].slice.call(document.querySelectorAll('img[loading="lazy"]')).filter(function(i){return !i.complete;}).slice(0,MAX);
 var n=0;
 function step(){
  if(n>=list.length){return;}
  var u=pick(list[n++]);
  if(!u){return step();}
  var w=new Image();
  try{w.fetchPriority='low';}catch(e){}
  w.onload=w.onerror=step;
  w.src=u;
 }
 for(var k=0;k<LANES&&k<list.length;k++){step();}
}
var started=0;
function start(){if(started){return;}started=1;(window.requestIdleCallback||function(f){setTimeout(f,0);})(run,{timeout:1000});}
var t=setTimeout(start,DELAY);
addEventListener('load',function(){clearTimeout(t);start();});
})();
JS;
		/**
		 * How long to wait before warming when the page's `load` event is slow to arrive.
		 *
		 * @param int $ms Milliseconds. Default 2500.
		 */
		$delay = (int) apply_filters( 'fw:ext:asset-optimizer:warm_images_delay', 1200 );

		/**
		 * How many images to warm at once.
		 *
		 * Strictly serial was the original design, from before each request was marked
		 * `fetchPriority = 'low'`. Low priority is the stronger guarantee - the browser
		 * schedules these behind anything the reader is waiting for regardless of how many
		 * are in flight - so serialising on top of it only made warming finish later than
		 * the reader scrolls, which is the one way this feature can fail.
		 *
		 * @param int $lanes Default 4.
		 */
		$lanes = (int) apply_filters( 'fw:ext:asset-optimizer:warm_images_concurrency', 4 );
		$js    = str_replace(
			array( '__MAX__', 'DELAY', 'LANES' ),
			array( (string) $max, (string) max( 0, $delay ), (string) max( 1, $lanes ) ),
			$js
		);
		echo '<script id="fw-ao-warm-images">' . $js . '</script>' . "
"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- generated script, no user input.
	}

	/**
	 * Safelist patterns PCRE refused to compile, as a set keyed by the pattern.
	 *
	 * Static because the admin notice that reports them runs on a later hook than
	 * the purge, and a bad pattern is a property of the SETTINGS, not of one
	 * instance.
	 *
	 * @var array<string,bool>
	 */
	private static $safelist_errors = array();

	/** Memoized output of validate_safelist(), keyed by the input list's hash. */
	private $safelist_valid_cache = array();

	private $settings_store_cache = null;

	/** Memoized settings store (frontend-safe; see $settings_store_cache). */
	private function settings_store() {
		if ( null === $this->settings_store_cache ) {
			$store                      = get_option( 'fw_ext_settings_options:' . $this->get_name(), array() );
			$this->settings_store_cache = is_array( $store ) ? $store : array();
		}
		return $this->settings_store_cache;
	}

	/** Reads a General-tab setting straight from the store (frontend-safe). */
	private function general_setting( $key, $default ) {
		$store = $this->settings_store();
		return array_key_exists( $key, $store ) ? $store[ $key ] : $default;
	}

	/**
	 * Whether the combiner should run for the given type ('css'|'js') on THIS
	 * request - honoring the master switch, the logged-out-only option, and the
	 * URL-exclusion list. All default to "combine".
	 */
	private function should_combine( $type ) {
		if ( empty( $this->general_setting( 'js' === $type ? 'combine_js' : 'combine_css', true ) ) ) {
			return false;
		}
		if ( $this->request_is_editor() ) {
			return false;
		}
		if ( ! empty( $this->general_setting( 'logged_out_only', false ) ) && is_user_logged_in() ) {
			return false;
		}
		if ( $this->request_is_excluded() ) {
			return false;
		}
		return true;
	}

	/**
	 * Is a front-end EDITOR rendering this page, rather than a visitor reading it?
	 *
	 * The Live Editor draws its whole interface - panels, toolbars, the element
	 * list - with JavaScript, after the document has loaded. None of those class
	 * names exist in the HTML the purger scans, so every rule that styles the
	 * editor looks unused and is removed, and the editor renders as an unstyled
	 * stack of links. The safelist cannot help: the markup does not exist yet at
	 * scan time, and listing an entire extension's CSS by hand would be a list
	 * nobody maintains.
	 *
	 * So the whole optimizer stands down for these requests - combining as well
	 * as purging. Combining is not what broke the editor, but turning it off here
	 * too means the editor sees exactly the stylesheets it enqueued, in the order
	 * it enqueued them, which is the state it was built against. Nothing is lost:
	 * this is a logged-in authoring screen, not a page being served to visitors,
	 * so there is no performance to win.
	 *
	 * Detection is by query var rather than by asking the Live Editor, because
	 * its own check is private and the optimizer must decide before the editor
	 * has necessarily loaded.
	 *
	 * @return bool
	 */
	private function request_is_editor() {
		if ( null !== $this->request_is_editor_cache ) {
			return $this->request_is_editor_cache;
		}
		/**
		 * Query vars that mark a front-end editing context. Any extension that
		 * renders an editor through the theme should add its own here.
		 *
		 * @param string[] $vars
		 */
		$vars = (array) apply_filters(
			'fw_ao_editor_query_vars',
			array( 'fw-live-editor', 'fw-live-editor-frame' )
		);
		$is = false;
		foreach ( $vars as $var ) {
			if ( '' !== (string) $var && isset( $_GET[ (string) $var ] ) ) {
				$is = true;
				break;
			}
		}
		/**
		 * Skip ALL asset optimization (combining and purging) for this request.
		 *
		 * @param bool $skip
		 */
		return $this->request_is_editor_cache = (bool) apply_filters( 'fw_ao_skip_request', $is );
	}

	/** Whether the current request path matches any Exclude-URL pattern (* = wildcard). */
	private function request_is_excluded() {
		$raw = (string) $this->general_setting( 'exclude_urls', '' );
		if ( trim( $raw ) === '' ) {
			return false;
		}
		$path = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : '';
		if ( $path === '' ) {
			return false;
		}
		foreach ( preg_split( '/[\r\n]+/', $raw ) as $pattern ) {
			$pattern = trim( $pattern );
			if ( $pattern === '' ) {
				continue;
			}
			if ( strpos( $pattern, '*' ) !== false ) {
				$regex = '#' . str_replace( '\*', '.*', preg_quote( $pattern, '#' ) ) . '#i';
				if ( preg_match( $regex, $path ) ) {
					return true;
				}
			} elseif ( stripos( $path, $pattern ) !== false ) {
				return true;
			}
		}
		return false;
	}

	/* ---------------------------------------------------------------------
	 * Public combine API for cooperating extensions
	 *
	 * The Animation Engine enqueues its per-style CSS/JS partials LATE
	 * (wp_footer:5) and ON-DEMAND (only the styles a page uses). Neither fits
	 * our generic passes: the JS pass runs at wp_enqueue_scripts:99999 (before
	 * the engine enqueues), and folding the on-demand CSS into the SITE-WIDE
	 * bundle would break the engine's "ship only used styles" contract. So the
	 * engine folds ITS OWN per-page partials via these helpers, honoring our
	 * master switches / logged-out-only / URL-exclusion, while our site-wide
	 * combiner leaves the engine's handles alone (it registers a
	 * `css_exclude_handles` filter for them).
	 * ------------------------------------------------------------------- */

	/**
	 * Whether combining is enabled for 'css'|'js' on THIS request (master
	 * switch + logged-out-only + URL exclusions). Public entry point for
	 * cooperating extensions.
	 */
	public function is_combine_enabled( $type ) {
		return $this->should_combine( 'js' === $type ? 'js' : 'css' );
	}

	/**
	 * Concatenate an ordered list of LOCAL files into one cached combined file
	 * (CSS or JS) and return its public URL, or false if there's nothing to do.
	 * The cache key is the ordered file set + mtimes, so different pages with
	 * different style-sets get correctly distinct combined files (per-page).
	 *
	 * @param array  $files Ordered list of ['abs'=>absolute path, 'src'=>public URL, 'handle'=>id].
	 * @param string $type  'css' | 'js'
	 * @return string|false
	 */
	public function combine_files( array $files, $type ) {
		$items = array();
		foreach ( $files as $f ) {
			$abs = isset( $f['abs'] ) ? $f['abs'] : '';
			if ( ! $abs || ! is_readable( $abs ) ) {
				continue;
			}
			$handle = isset( $f['handle'] ) && $f['handle'] !== '' ? $f['handle'] : basename( $abs );
			if ( 'js' === $type ) {
				$items[] = array( 'handle' => $handle, 'path' => $abs );
			} else {
				$items[] = array(
					'handle' => $handle,
					'src'    => isset( $f['src'] ) ? $f['src'] : '',
					'path'   => $abs,
					'media'  => 'all',
				);
			}
		}
		if ( count( $items ) < 2 ) {
			return false;
		}
		if ( 'js' === $type ) {
			return $this->build_combined_js_file( $items, ! empty( $this->general_setting( 'js_minify', true ) ) );
		}
		return $this->build_combined_css_file( $items );
	}

	/**
	 * The combinable CSS handles enqueued on THIS request (per-page scope), as a
	 * handle => src map - the live-queue analogue of get_known_css_handles().
	 *
	 * Runs at wp_enqueue_scripts:99999 (after the theme's stylesheet orderer, so
	 * the dependency graph / eventual cascade order is resolved). Applies the same
	 * filtering as the site-wide map (backend/admin, dead files) plus a media
	 * guard (print/query-scoped sheets stay separate). The Animation Engine's
	 * footer partials aren't enqueued yet, so they're naturally excluded - the
	 * engine folds those itself.
	 */
	private function get_page_css_handles() {
		global $wp_styles;
		if ( ! ( $wp_styles instanceof WP_Styles ) ) {
			return array();
		}
		$wp_styles->all_deps( $wp_styles->queue );

		$handles = array();
		foreach ( (array) $wp_styles->to_do as $handle ) {
			if ( $handle === self::COMBINED_CSS_HANDLE ) {
				continue;
			}
			$reg = isset( $wp_styles->registered[ $handle ] ) ? $wp_styles->registered[ $handle ] : null;
			if ( ! $reg ) {
				continue;
			}
			// Only 'all' / empty media - a print- or query-scoped sheet must stay separate.
			$media = isset( $reg->args ) ? $reg->args : 'all';
			if ( $media && 'all' !== $media ) {
				continue;
			}
			$src = ! empty( $reg->src ) ? preg_replace( '#\?.*$#', '', (string) $reg->src ) : '';
			if ( $src === '' ) {
				continue;
			}
			if ( $this->is_backend_css_handle( $handle, $src ) || $this->src_is_dead( $src ) ) {
				continue;
			}
			$handles[ $handle ] = $src;
		}
		return $handles;
	}

	/**
	 * Builds and enqueues the combined stylesheet.
	 *
	 * The handle SOURCE depends on the CSS scope. Site-wide (default): the
	 * persisted map of every stylesheet ever discovered, cached and reused across
	 * pages. Per-page: only the stylesheets THIS page enqueued, so its combined
	 * file contains only its own CSS in exact document order. Everything
	 * downstream (ordering, cascade priority, url-rewrite, minify, suppression)
	 * is identical either way.
	 *
	 * @internal
	 */
	public function enqueue_combined_css() {
		if ( ! $this->should_combine( 'css' ) ) {
			return;
		}
		$per_page = ( 'site' !== $this->general_setting( 'css_scope', 'site' ) );
		$known    = $per_page ? $this->get_page_css_handles() : $this->get_known_css_handles();

		// Per-page scope only sees the live queue, so fold in the handles THIS
		// page used last time that are not in it yet - the ones enqueued after
		// this pass runs. They are appended, not merged in place: they printed
		// after everything here, so that is where they belong in the cascade.
		// Their own <link> tags are suppressed by suppress_absorbed_css_tag()
		// when they are enqueued later in the request, which already handles a
		// handle printed after this hook.
		if ( $per_page ) {
			foreach ( $this->late_page_css_handles( $known ) as $handle => $src ) {
				$known[ $handle ] = $src;
			}
		} else {
			// Site-wide scope builds from the remembered map, so a stylesheet that is
			// queued right now but not in the map was left out for one view and kept
			// its own tag at its early position, ahead of the whole bundle. That is
			// every regenerated file whose name changes with its content: saving
			// Theme Settings writes a new presets file, the map's entry points at
			// the deleted one and is dropped as dead, and for one view the presets
			// printed BEFORE the framework and shortcode CSS they are meant to
			// override. It is already queued, so combine it on this view too.
			foreach ( $this->get_page_css_handles() as $handle => $src ) {
				if ( ! isset( $known[ $handle ] ) ) {
					$known[ $handle ] = $src;
				}
			}
		}
		if ( empty( $known ) ) {
			return;
		}

		// A handle's address on THIS request wins over the remembered one. The
		// site-wide map keeps one address per handle, but a handle such as the
		// per-page stylesheet points at a different file on every page, so the map
		// holds whichever page was rendered last: the bundle was then built with
		// another page's file, this page's own tag was suppressed as "absorbed",
		// and the page lost its own rules until its next view.
		$live_styles = wp_styles();
		foreach ( $known as $handle => $src ) {
			if ( empty( $live_styles->registered[ $handle ]->src ) ) {
				continue;
			}
			$live_src = (string) preg_replace( '#\?.*$#', '', (string) $live_styles->registered[ $handle ]->src );
			if ( '' !== $live_src && $live_src !== $src ) {
				$known[ $handle ] = $live_src;
			}
		}

		$excluded = $this->get_excluded_css_handles( $known );

		// Combine in the live, dependency-resolved frontend order so the bundle's
		// cascade matches what WordPress would have printed. CSS is order
		// sensitive (later rules win), and the discovery map alone isn't reliably
		// in print order.
		$ordered = $this->ordered_css_handles( array_keys( $known ) );

		// Give theme stylesheets cascade authority: keep everything else in
		// frontend order, then the parent theme, then the child theme LAST so it
		// can override all the combined framework/shortcode CSS.
		$ordered = $this->prioritize_css_handles( $ordered, $known );

		$items        = array();
		$seen_paths   = array(); // resolved path => first handle
		$dupe_handles = array(); // handles whose FILE is already in the bundle under another handle

		foreach ( $ordered as $handle ) {
			if ( $handle === self::COMBINED_CSS_HANDLE ) {
				continue;
			}
			if ( in_array( $handle, $excluded, true ) ) {
				continue;
			}
			$src = isset( $known[ $handle ] ) ? $known[ $handle ] : '';
			if ( empty( $src ) ) {
				continue;
			}

			$path = $this->url_to_path( $src );
			if ( ! $path || ! is_readable( $path ) ) {
				continue;
			}

			// De-dupe by FILE: two handles can point at the same stylesheet (e.g.
			// `font-awesome` and the icon-pack handle both registering
			// font-awesome.min.css). Concatenate it once; the duplicate handle's
			// tag still gets suppressed below since its content is in the bundle.
			$path_key = strtolower( wp_normalize_path( $path ) );
			if ( isset( $seen_paths[ $path_key ] ) ) {
				$dupe_handles[] = $handle;
				continue;
			}
			$seen_paths[ $path_key ] = $handle;

			$items[ $handle ] = array(
				'handle' => $handle,
				'src'    => $src,
				'path'   => $path,
				'media'  => 'all',
			);
		}

		if ( count( $items ) < 2 ) {
			return;
		}

		$combined_url = $this->build_combined_css_file( array_values( $items ) );
		if ( ! $combined_url ) {
			return;
		}

		foreach ( $items as $handle => $_ ) {
			$this->absorbed_css_handles[ $handle ] = true;
		}
		foreach ( $dupe_handles as $handle ) {
			$this->absorbed_css_handles[ $handle ] = true;
		}

		// From here on, a stylesheet that was not a candidate for this bundle is
		// one the optimizer is seeing for the first time (see mark_new_css_tag()).
		$this->css_candidates = $known;

		// Inline delivery: print the bundle in a <style> in <head> instead of a <link>,
		// so first paint doesn't wait on a second round trip. Same handle and cascade
		// position either way; the cached file stays the source of truth. url()s are
		// already absolute (rewrite_urls), so the CSS works unchanged inline.
		$inline_css = $this->combined_css_inline_body( $combined_url );
		if ( $inline_css !== '' ) {
			wp_register_style( self::COMBINED_CSS_HANDLE, false, array(), null );
			wp_enqueue_style( self::COMBINED_CSS_HANDLE );
			wp_add_inline_style( self::COMBINED_CSS_HANDLE, $inline_css );
			return;
		}

		wp_register_style( self::COMBINED_CSS_HANDLE, $combined_url, array(), null );
		wp_enqueue_style( self::COMBINED_CSS_HANDLE );
	}

	/**
	 * The combined CSS to print inline, or '' to keep the linked file: when
	 * the CSS delivery setting is "inline", the file is readable, and its
	 * COMPRESSED size (what actually travels) is within the cap - filter
	 * fw:ext:asset-optimizer:css_inline_max_bytes, default 50 KB gzipped.
	 * Inlining a big bundle into every HTML response costs more than the
	 * request it saves. The measured size is cached per bundle file.
	 *
	 * @param string $combined_url Public URL of the combined file.
	 * @return string
	 */
	private function combined_css_inline_body( $combined_url ) {
		if ( 'inline' !== $this->general_setting( 'css_delivery', 'file' ) ) {
			return '';
		}
		$path = $this->url_to_path( $combined_url );
		if ( ! $path || ! is_readable( $path ) ) {
			return '';
		}
		$css = (string) file_get_contents( $path );
		if ( $css === '' ) {
			return '';
		}

		$size_key = 'fw_ao_gz_' . md5( basename( $path ) );
		$gz_size  = get_transient( $size_key );
		if ( false === $gz_size ) {
			$gz_size = function_exists( 'gzencode' ) ? strlen( gzencode( $css, 6 ) ) : (int) ( strlen( $css ) / 5 );
			set_transient( $size_key, $gz_size, WEEK_IN_SECONDS );
		}
		$max = (int) apply_filters( 'fw:ext:asset-optimizer:css_inline_max_bytes', 51200 );
		if ( (int) $gz_size > $max ) {
			return '';
		}

		// @charset is only valid in a linked stylesheet; a closing style tag in a
		// string or comment must not end the inline block early.
		$css = preg_replace( '#^\s*@charset\s+[^;]+;\s*#i', '', $css );
		return str_ireplace( '</style', '<\/style', $css );
	}

	/**
	 * Orders the given CSS handles by the live, dependency-resolved frontend
	 * order ($wp_styles->to_do). Handles not yet enqueued at this hook (e.g.
	 * enqueued later while rendering content) keep their discovered order and
	 * are appended afterwards.
	 *
	 * @param string[] $candidates Handle names to order.
	 * @return string[]
	 */
	private function ordered_css_handles( $candidates ) {
		global $wp_styles;

		$set     = array_flip( $candidates );
		$ordered = array();

		// 1. The SITE-WIDE recorded print order first.
		//
		// This has to be page-independent or the bundle is not reproducible.
		// Using this request's print list looks right and is not: the same
		// handle arrives at a different position depending on whether THIS page
		// printed it (early, in to_do) or merely remembered it (late, appended).
		// Every page then concatenated the same stylesheets in a different
		// order - same rules, same length, different bytes - so each URL minted
		// its own copy of an identical bundle.
		//
		// The discovered-handle map is recorded from $wp_styles->done, which IS
		// real frontend print order (see remember_all_seen_css_handles), and it
		// is the same list on every page. So it gives a genuine cascade order
		// that is also stable, which is exactly what the cache needs.
		//
		// The RAW map, not the filtered getter: a handle whose remembered file is
		// gone (a regenerated file with a new name) is dropped by the getter, but
		// its place in the order is still the right one for the file that replaced
		// it, and it is where the handle will be again from the next view.
		$recorded = get_option( self::KNOWN_CSS_HANDLES_OPTION, array() );
		foreach ( array_keys( is_array( $recorded ) ? $recorded : array() ) as $handle ) {
			if ( isset( $set[ $handle ] ) && ! isset( $ordered[ $handle ] ) ) {
				$ordered[ $handle ] = true;
			}
		}

		// 2. Anything the map has not recorded yet - a handle first seen on this
		//    request - in this request's resolved print order.
		if ( $wp_styles instanceof WP_Styles ) {
			$wp_styles->all_deps( $wp_styles->queue );
			foreach ( (array) $wp_styles->to_do as $handle ) {
				if ( isset( $set[ $handle ] ) && ! isset( $ordered[ $handle ] ) ) {
					$ordered[ $handle ] = true;
				}
			}
		}

		// 3. Whatever is still unplaced, sorted, so the tail is deterministic too.
		$leftovers = array();
		foreach ( $candidates as $handle ) {
			if ( ! isset( $ordered[ $handle ] ) ) {
				$leftovers[] = $handle;
			}
		}
		sort( $leftovers, SORT_STRING );
		foreach ( $leftovers as $handle ) {
			$ordered[ $handle ] = true;
		}

		return array_keys( $ordered );
	}

	/**
	 * Whether a handle is a UnysonPlus design-preset stylesheet (the design
	 * tokens / Component Presets the plugin writes out). These sit just below
	 * the child theme in cascade authority. Filterable so the plugin/theme can
	 * register additional preset-level handles.
	 */
	private function is_preset_css_handle( $handle ) {
		static $handles = null;
		if ( null === $handles ) {
			/** Filters the handles treated as UnysonPlus design-preset stylesheets in the cascade (default the presets handle). */
			$handles = (array) apply_filters(
				'fw:ext:asset-optimizer:preset_css_handles',
				array( 'unysonplus-presets' )
			);
			$handles = array_flip( $handles );
		}
		return isset( $handles[ $handle ] );
	}

	/**
	 * Whether a stylesheet is a UnysonPlus *generated* stylesheet written to the
	 * uploads directory - the design presets (`presets-*.css`), the theme design
	 * tokens / header-footer custom CSS (`unysonplus-generated.css`), and any
	 * other CSS the plugin renders into `wp-content/uploads/`. These carry the
	 * user's live customizations and must sit just BELOW the child theme but
	 * ABOVE the parent theme + framework, exactly as they print uncombined
	 * (parent -> presets -> generated -> child). Detected by location so we catch
	 * every generated file regardless of its enqueue handle.
	 *
	 * @param string $src
	 * @return bool
	 */
	private function is_generated_css_src( $src ) {
		if ( ! is_string( $src ) || $src === '' ) {
			return false;
		}
		$uploads = wp_upload_dir();
		if ( empty( $uploads['baseurl'] ) ) {
			return false;
		}
		$base = $this->url_path_only( $uploads['baseurl'] ); // e.g. /wp-content/uploads/
		return $base !== '' && stripos( $src, $base ) !== false;
	}

	/**
	 * Cascade-authority bucket for a CSS handle (higher = wins):
	 *   1 = everything else, INCLUDING the parent theme (natural frontend order),
	 *   2 = the UnysonPlus design presets + generated customization CSS
	 *       (the `unysonplus-presets` handle and anything rendered to uploads),
	 *   3 = the active CHILD theme (top authority).
	 *
	 * The PARENT theme is intentionally NOT hoisted. Its assets sit at very
	 * different natural positions - e.g. header-footer-builder.css prints FIRST
	 * (a base everything is meant to override) while style.css prints LATE,
	 * already after the shortcodes. Lumping the whole theme into one high bucket
	 * drags that early base above the framework/shortcodes and inverts the
	 * cascade, which breaks layouts. Leaving the parent theme in bucket 1 keeps
	 * each of its files in real order; the presets, generated CSS and child theme
	 * are naturally last anyway, so floating them to the end just reproduces the
	 * working uncombined cascade.
	 */
	private function css_theme_bucket( $handle, $src ) {
		// The active CHILD theme gets top authority - but only when a child theme
		// is actually in use. Otherwise the lone theme's assets (which include
		// early bases like header-footer-builder.css) must keep their natural
		// order, not all jump to the end.
		if ( is_child_theme() && is_string( $src ) && $src !== '' ) {
			$child = $this->url_path_only( get_stylesheet_directory_uri() );
			if ( $child !== '' && stripos( $src, $child ) !== false ) {
				return 3;
			}
		}
		// UnysonPlus presets + generated customization CSS sit just below the child theme.
		if ( $this->is_preset_css_handle( $handle ) || $this->is_generated_css_src( $src ) ) {
			return 2;
		}
		// Everything else - including the parent theme - keeps natural order.
		return 1;
	}

	/**
	 * Reorders CSS handles for cascade correctness: everything else keeps its
	 * (frontend) order, then the PARENT theme, then the UnysonPlus presets, then
	 * the CHILD theme last - so a theme always wins over the framework/shortcode
	 * CSS it is meant to style, the presets sit just under the child theme, and
	 * the child theme overrides everything. A deliberate improvement over the
	 * raw frontend order, where shortcode CSS enqueued late (in the footer)
	 * would otherwise outrank the theme.
	 *
	 * @param string[] $handles Handles in frontend order.
	 * @param array    $src_map handle => src.
	 * @return string[]
	 */
	public function prioritize_css_handles( $handles, $src_map ) {
		$buckets = array( 1 => array(), 2 => array(), 3 => array() );
		foreach ( $handles as $handle ) {
			$src = isset( $src_map[ $handle ] ) ? $src_map[ $handle ] : '';
			$buckets[ $this->css_theme_bucket( $handle, $src ) ][] = $handle;
		}
		return array_merge( $buckets[1], $buckets[2], $buckets[3] );
	}

	/**
	 * Hook target for style_loader_tag.
	 *
	 * @internal
	 */
	public function suppress_absorbed_css_tag( $tag, $handle ) {
		if ( isset( $this->absorbed_css_handles[ $handle ] ) ) {
			return '';
		}
		return $this->mark_new_css_tag( $tag, $handle );
	}

	/** Attribute that marks the tag of a stylesheet first seen on this view. */
	const NEW_CSS_ATTR = 'data-fw-ao-new';

	/** @var array|null handle => src considered for this request's bundle; null = no bundle built. */
	private $css_candidates = null;

	/** @var bool Whether the buffer that relocates first-seen stylesheet tags is running. */
	private $new_css_buffer_on = false;

	/** @var bool Whether any tag was marked on this request. */
	private $new_css_marked = false;

	/**
	 * Start the buffer that relocates first-seen stylesheet tags, on a request
	 * whose stylesheets are being combined.
	 *
	 * @internal
	 */
	public function start_new_css_buffer() {
		if ( $this->new_css_buffer_on || ! $this->should_combine( 'css' ) ) {
			return;
		}
		$this->new_css_buffer_on = true;
		ob_start( array( $this, 'relocate_new_css_tags' ) );
	}

	/**
	 * Mark the tag of a stylesheet the optimizer is seeing for the first time.
	 *
	 * Why: a stylesheet that is not in the bundle yet - a new element's CSS on its
	 * first ever view, or (per-page scope) one enqueued while the content renders
	 * on a page's first view - prints as its own tag AFTER the bundle, so it is
	 * also after the presets, the generated customization CSS and the child theme
	 * that sit at the bundle's end. From the next view it is INSIDE the bundle,
	 * before all three. A custom rule with the same specificity as the element's
	 * own rule therefore lost on the first view and won on every later one, and
	 * the layout changed between the two. A page cache or a static export taken
	 * on that first view kept the wrong one.
	 *
	 * Only a stylesheet that will join the bundle is marked: one that was a
	 * candidate this time and stayed out (excluded, unreadable, another host) keeps
	 * its place, since that IS its steady position. So is one that belongs at the
	 * bundle's end anyway (presets, generated CSS, the child theme).
	 *
	 * @param string $tag
	 * @param string $handle
	 * @return string
	 */
	private function mark_new_css_tag( $tag, $handle ) {
		if ( null === $this->css_candidates || ! $this->new_css_buffer_on || ! is_string( $tag ) || '' === $tag ) {
			return $tag;
		}
		if ( $handle === self::COMBINED_CSS_HANDLE || isset( $this->css_candidates[ $handle ] ) ) {
			return $tag;
		}
		$styles = wp_styles();
		$reg    = isset( $styles->registered[ $handle ] ) ? $styles->registered[ $handle ] : null;
		if ( ! $reg || empty( $reg->src ) ) {
			return $tag;
		}
		$media = isset( $reg->args ) ? $reg->args : 'all';
		if ( $media && 'all' !== $media ) {
			return $tag;
		}
		$src = (string) preg_replace( '#\?.*$#', '', (string) $reg->src );
		if ( '' === $src || $this->is_backend_css_handle( $handle, $src ) || $this->src_is_dead( $src ) ) {
			return $tag;
		}
		$path = $this->url_to_path( $src );
		if ( ! $path || ! is_readable( $path ) ) {
			return $tag;
		}
		if ( 1 !== $this->css_theme_bucket( $handle, $src ) ) {
			return $tag;
		}
		if ( in_array( $handle, $this->get_excluded_css_handles( array( $handle => $src ) ), true ) ) {
			return $tag;
		}

		$marked = preg_replace( '#<link\b#i', '<link ' . self::NEW_CSS_ATTR, $tag, 1, $count );
		if ( ! is_string( $marked ) || 1 !== $count ) {
			return $tag;
		}
		$this->new_css_marked = true;
		return $marked;
	}

	/**
	 * Output-buffer pass: put every marked stylesheet tag that was printed after
	 * the bundle just BEFORE it, where its rules will sit from the next view on
	 * (below the presets, the generated CSS and the child theme). A marked tag
	 * already printed before the bundle stays where it is.
	 *
	 * Every failure path returns the HTML with the marks removed and nothing moved.
	 *
	 * @internal
	 * @param string $html
	 * @return string
	 */
	public function relocate_new_css_tags( $html ) {
		if ( ! $this->new_css_marked || ! is_string( $html ) || false === strpos( $html, self::NEW_CSS_ATTR ) ) {
			return $html;
		}
		$attr  = preg_quote( self::NEW_CSS_ATTR, '#' );
		$clean = function ( $s ) use ( $attr ) {
			$out = preg_replace( '#(<link)\s+' . $attr . '\b#i', '$1', $s );
			return is_string( $out ) ? $out : $s;
		};
		try {
			$id = preg_quote( self::COMBINED_CSS_HANDLE, '#' );
			if ( ! preg_match( '#<(?:link|style)\b[^>]*\bid=(["\'])' . $id . '-(?:inline-)?css\1[^>]*>#i', $html, $m, PREG_OFFSET_CAPTURE ) ) {
				return $clean( $html );
			}
			$at     = $m[0][1];
			$before = substr( $html, 0, $at );
			$after  = substr( $html, $at );

			$moved = '';
			$after = preg_replace_callback(
				'#<link\s+' . $attr . '\b[^>]*>\s*#i',
				function ( $hit ) use ( &$moved ) {
					$moved .= rtrim( $hit[0] ) . "\n";
					return '';
				},
				$after
			);
			if ( ! is_string( $after ) ) {
				return $clean( $html );
			}
			return $clean( $before . $moved . $after );
		} catch ( Exception $e ) {
			return $clean( $html );
		}
	}

	/**
	 * Hook target: at shutdown, sweep $wp_styles for every handle that was
	 * enqueued or printed during this request and remember them all. This catches
	 * handles that bypassed any earlier capture - including page-builder
	 * shortcodes that enqueue their CSS during render.
	 *
	 * Reads `done` + `queue` only, never `registered`: a handle a theme or plugin
	 * registered and then deliberately dequeued must NOT be recorded as wanted.
	 *
	 * @internal
	 */
	public function remember_all_seen_css_handles() {
		global $wp_styles;

		if ( ! ( $wp_styles instanceof WP_Styles ) ) {
			return;
		}

		// A front-end editor loads its own interface on top of the page: the
		// options panels, every element's stylesheet, the icon fonts. Recording
		// that view put all of it in the site-wide list, and so in the combined
		// file every visitor downloads - one editing session took a real list
		// from 59 stylesheets to 227 and the public file from 587 KB to 1.38 MB.
		// The optimizer already stands down for these views; it must not learn
		// from them either.
		if ( $this->request_is_editor() || $this->request_is_login() ) {
			return;
		}
		$this->forget_editor_handles();

		// `done` is the actual print order (the true cascade order); list it
		// first so the stored map - and therefore the settings list - reflects
		// frontend order. Append any still-queued stragglers after.
		$handles = array_unique( array_merge(
			array_values( (array) $wp_styles->done ),
			array_values( (array) $wp_styles->queue )
		) );

		$handles = array_values( array_filter( $handles, function ( $h ) {
			return $h !== self::COMBINED_CSS_HANDLE;
		} ) );

		if ( empty( $handles ) ) {
			return;
		}

		$this->remember_css_handles( $wp_styles, $handles );
		$this->remember_page_css_handles( $wp_styles, $handles );
	}

	/**
	 * Is this the login screen? It prints its own stylesheets (the form's
	 * buttons, the admin colour schemes, a login skin) through the same style
	 * queue, and the sweep recorded them as if visitors' pages used them. Entries
	 * already recorded are not seen again after this and drop out on their own
	 * after HANDLE_STALE_DAYS.
	 *
	 * @return bool
	 */
	private function request_is_login() {
		return did_action( 'login_init' ) > 0
			|| ( isset( $GLOBALS['pagenow'] ) && 'wp-login.php' === $GLOBALS['pagenow'] );
	}

	/** Option: set once the lists recorded from editor views have been dropped. */
	const EDITOR_LEAK_FIXED_OPTION = 'fw_ext_asset_optimizer_editor_leak_fixed';

	/**
	 * One-time repair for a site whose lists were filled by a front-end editor
	 * view before the sweeps stopped recording those. The editor's own stylesheet
	 * in the CSS list is the sign; the lists are then forgotten and learned again
	 * from visitor views, starting with this one. The same thing "Re-scan" does,
	 * without the person having to know it is needed.
	 *
	 * Runs on an ordinary front-end view only, from the CSS sweep.
	 */
	private function forget_editor_handles() {
		if ( get_option( self::EDITOR_LEAK_FIXED_OPTION ) ) {
			return;
		}
		update_option( self::EDITOR_LEAK_FIXED_OPTION, 1, true );

		$known = get_option( self::KNOWN_CSS_HANDLES_OPTION, array() );
		if ( ! is_array( $known ) || ( ! isset( $known['fw-live-editor'] ) && ! isset( $known['fw-live-editor-frame'] ) ) ) {
			return;
		}
		foreach ( array( self::KNOWN_CSS_HANDLES_OPTION, self::KNOWN_JS_HANDLES_OPTION, self::SEEN_CSS_OPTION, self::SEEN_JS_OPTION ) as $option ) {
			delete_option( $option );
			wp_cache_delete( $option, 'options' );
		}
		$this->known_css_cache = null;
		$this->known_js_cache  = null;
		$this->forget_page_css_handles();
		FW_AO_Edge_Cache::flag( 'optimizer lists rebuilt' );
	}

	/**
	 * The transient key for THIS page's remembered handle list, or '' when the
	 * request is not one whose handle list is worth keeping.
	 *
	 * Keyed by PATH only - the query string is deliberately dropped, so
	 * ?utm_source=… and a pagination arg do not each mint their own row.
	 *
	 * @return string
	 */
	private function page_handles_key() {
		if ( is_admin() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return '';
		}
		if ( ! empty( $_POST ) || ( isset( $_SERVER['REQUEST_METHOD'] ) && 'GET' !== strtoupper( $_SERVER['REQUEST_METHOD'] ) ) ) {
			return '';
		}
		if ( function_exists( 'is_404' ) && did_action( 'template_redirect' ) && is_404() ) {
			return ''; // every bad URL is a different path; do not mint a row per typo
		}
		$path = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : '/';
		$path = strtok( $path, '?' );
		if ( ! is_string( $path ) || '' === $path ) {
			$path = '/';
		}
		return self::PAGE_HANDLES_PREFIX . substr( md5( $path ), 0, 16 );
	}

	/**
	 * Remember which stylesheets THIS page used, so the next view of it can fold
	 * in the ones that were enqueued too late to be combined.
	 *
	 * Why this exists: with per-page scope the bundle is built from the LIVE
	 * queue at wp_enqueue_scripts:99999. Anything enqueued after that - a
	 * shortcode's stylesheet registered while the content renders, a plugin that
	 * enqueues during the_content - is never in it, and per-page scope has no
	 * memory, so it is missed again on every single request, forever. Measured on
	 * a converted site: 7 shortcode stylesheets, ~35 KB, render-blocking, on
	 * every page view.
	 *
	 * Site-wide scope does not have the problem (it builds from the persisted
	 * map), but paying for it by switching scope is a bad trade - measured on the
	 * same site, site-wide + purge is 112.0 KiB gzipped against per-page's 27.8,
	 * because the bundle then carries CSS for every page on the site and the
	 * safelist protects much of it from the purge. So: keep per-page's small
	 * bundle, and give it the memory it was missing.
	 *
	 * Only `all`-media handles are recorded: a print- or query-scoped sheet must
	 * stay its own tag, and the remembered list carries no media information.
	 *
	 * @param WP_Styles $styles
	 * @param string[]  $handles
	 */
	private function remember_page_css_handles( $styles, $handles ) {
		$key = $this->page_handles_key();
		if ( '' === $key ) {
			return;
		}

		$keep = array();
		foreach ( $handles as $handle ) {
			$reg = isset( $styles->registered[ $handle ] ) ? $styles->registered[ $handle ] : null;
			if ( ! $reg || empty( $reg->src ) ) {
				continue;
			}
			$media = isset( $reg->args ) ? $reg->args : 'all';
			if ( $media && 'all' !== $media ) {
				continue;
			}
			// handle => src, not the handle alone: a handle such as the per-page
			// stylesheet points at a DIFFERENT file on every page, so the address has
			// to be this page's own and not whatever the site-wide map saw last.
			$keep[ $handle ] = (string) preg_replace( '#\?.*$#', '', (string) $reg->src );
			if ( count( $keep ) >= self::PAGE_HANDLES_MAX ) {
				break;
			}
		}
		if ( empty( $keep ) ) {
			return;
		}

		// Only write when the set actually changed - a page whose handles are
		// stable should not re-write a transient on every single view.
		$prev = get_transient( $key );
		if ( is_array( $prev ) && $prev === $keep ) {
			return;
		}
		set_transient( $key, $keep, WEEK_IN_SECONDS );
		// This view was built before the page's stylesheet list was known, so the
		// next one will be better. Do not let the CDN keep the learning copy.
		FW_AO_Edge_Cache::skip();
	}

	/**
	 * The handles this page used last time that are NOT in the live queue now -
	 * i.e. the ones enqueued too late for the combine pass to see.
	 *
	 * Sources come from the site-wide map, which is already filtered for dead
	 * files and backend-only assets, so a handle that has since been removed or
	 * turns out to be admin-only cannot come back through this door.
	 *
	 * @param array $live handle => src for this request.
	 * @return array handle => src
	 */
	private function late_page_css_handles( array $live ) {
		$key = $this->page_handles_key();
		if ( '' === $key ) {
			return array();
		}
		$remembered = get_transient( $key );
		if ( ! is_array( $remembered ) || empty( $remembered ) ) {
			return array();
		}

		$global = $this->get_known_css_handles();
		$out    = array();
		foreach ( $remembered as $k => $v ) {
			// Since 1.1.98 the list is handle => src (this page's own address). A list
			// saved by an older version holds handles only and is skipped: its sources
			// could only come from the site-wide map, which holds the address the LAST
			// rendered page gave a handle, so a page was built with another page's
			// per-page stylesheet and lost its own rules until its next view.
			if ( is_int( $k ) ) {
				continue;
			}
			$handle = (string) $k;
			$src    = (string) $v;
			if ( '' === $src || isset( $live[ $handle ] ) || ! isset( $global[ $handle ] ) ) {
				continue;
			}
			if ( $handle === self::COMBINED_CSS_HANDLE ) {
				continue;
			}
			$out[ $handle ] = $src;
		}
		return $out;
	}

	/**
	 * Persists the handle => src map so the settings page can list them.
	 */
	private function remember_css_handles( $wp_styles, $handles ) {
		// Read the raw option (not the filtered getter) so we can physically
		// purge any backend handles a previous build persisted, rather than
		// just hiding them.
		$known = get_option( self::KNOWN_CSS_HANDLES_OPTION, array() );
		if ( ! is_array( $known ) ) {
			$known = array();
		}
		$changed = false;

		foreach ( $known as $handle => $src ) {
			if ( $this->is_backend_css_handle( $handle, $src ) ) {
				unset( $known[ $handle ] );
				$changed = true;
			}
		}

		foreach ( $handles as $handle ) {
			if ( $handle === self::COMBINED_CSS_HANDLE ) {
				continue;
			}
			$reg = isset( $wp_styles->registered[ $handle ] ) ? $wp_styles->registered[ $handle ] : null;
			$src = $reg && ! empty( $reg->src ) ? (string) $reg->src : '';

			if ( $src !== '' ) {
				$src = preg_replace( '#\?.*$#', '', $src );
			}

			// Never remember backend/admin-only stylesheets.
			if ( $this->is_backend_css_handle( $handle, $src ) ) {
				continue;
			}

			if ( ! array_key_exists( $handle, $known ) || $known[ $handle ] !== $src ) {
				$known[ $handle ] = $src;
				$changed          = true;
			}
		}

		if ( $changed ) {
			// autoload = false: this map is only read on the frontend combine
			// pass + the settings page, so it must NOT load on every request.
			update_option( self::KNOWN_CSS_HANDLES_OPTION, $known, false );
			wp_cache_delete( self::KNOWN_CSS_HANDLES_OPTION, 'options' );
			$this->known_css_cache = null; // invalidate the per-request memo
		}

		$this->touch_seen_handles( self::SEEN_CSS_OPTION, $handles, $known );
	}

	/**
	 * Returns the CSS handles the user has excluded from combining.
	 *
	 * A CSS handle combines BY DEFAULT - it is excluded only when the user
	 * explicitly unchecked it. That intent CANNOT be read back from the saved
	 * `css_handles` map alone: the `checkboxes` option type persists only CHECKED
	 * handles (it never stores an unchecked one as `false`), so an unchecked box
	 * and a handle discovered after the last save are both simply "absent" and
	 * indistinguishable. (An earlier attempt to read the saved map directly was
	 * therefore inert - nothing was ever excluded, so unchecking a stylesheet did
	 * nothing - which is the bug this replaces.)
	 *
	 * Instead we persist the exclusion set explicitly: at save time
	 * recompute_css_exclusions() diffs the handles known THEN against the checked
	 * map and stores the difference. Here we just read that list (intersected with
	 * the currently-known handles, so stale entries are ignored). A handle
	 * discovered after the last save is absent from the list and therefore still
	 * combines by default, exactly as intended.
	 *
	 * @param array $known  The known CSS handle => src map.
	 * @return string[]
	 */
	private function get_excluded_css_handles( $known ) {
		$excluded = array();

		$stored = get_option( self::CSS_EXCLUDED_OPTION, null );
		if ( is_array( $stored ) && $stored ) {
			$stored = array_flip( $stored );
			foreach ( $known as $handle => $src ) {
				if ( isset( $stored[ $handle ] ) ) {
					$excluded[] = $handle;
				}
			}
		}

		/**
		 * Filters the list of CSS handles force-excluded from combining, a developer escape hatch given the known handle map.
		 *
		 * Force-exclude CSS handles from combining (developer escape hatch).
		 *
		 * @param string[] $handles Extra handles to leave as separate requests.
		 * @param array    $known   The known handle => src map.
		 */
		$forced = apply_filters( 'fw:ext:asset-optimizer:css_exclude_handles', array(), $known );
		if ( is_array( $forced ) && $forced ) {
			$excluded = array_merge( $excluded, $forced );
		}

		return array_values( array_unique( $excluded ) );
	}

	/**
	 * Recomputes and persists the explicit CSS-exclusion list from a just-saved
	 * settings value set.
	 *
	 * The `checkboxes` option type stores only checked handles, so we capture the
	 * user's intent at save time - while we still know the full set of handles the
	 * form presented (= the currently-known handles): any known handle NOT in the
	 * checked map was unchecked, so it is excluded. Storing the difference (rather
	 * than re-deriving it later from the lossy saved map) is what lets an unchecked
	 * stylesheet actually drop out of the bundle while a handle discovered after
	 * the save still combines by default.
	 *
	 * @param array|null $values The saved settings values; read from the store
	 *                           when null (e.g. the Extensions-manager save path).
	 */
	private function recompute_css_exclusions( $values = null ) {
		if ( ! is_array( $values ) ) {
			$values = (array) fw_get_db_ext_settings_option( $this->get_name() );
		}

		$checked = ( isset( $values['css_handles'] ) && is_array( $values['css_handles'] ) )
			? $values['css_handles']
			: array();

		$excluded = array();
		foreach ( array_keys( $this->get_known_css_handles() ) as $handle ) {
			if ( empty( $checked[ $handle ] ) ) {
				$excluded[] = $handle;
			}
		}

		update_option( self::CSS_EXCLUDED_OPTION, array_values( $excluded ), false );
		wp_cache_delete( self::CSS_EXCLUDED_OPTION, 'options' );
	}

	/**
	 * Checkbox display state for the CSS handles on the settings page: each known
	 * handle is checked unless it appears in the persisted exclusion list, so the
	 * UI always mirrors what actually combines - including handles discovered
	 * after the last save (absent from the exclusion list -> shown checked).
	 *
	 * Returns null before the exclusion list has ever been written (legacy /
	 * never-saved installs), so the caller leaves the saved map (or the
	 * all-checked default) to drive the display untouched.
	 *
	 * @param string[] $known_handles Currently-known CSS handle names.
	 * @return array<string,bool>|null
	 */
	public function get_css_display_values( $known_handles ) {
		$stored = get_option( self::CSS_EXCLUDED_OPTION, null );
		if ( ! is_array( $stored ) ) {
			return null;
		}
		$excluded = array_flip( $stored );
		$value    = array();
		foreach ( $known_handles as $handle ) {
			$value[ $handle ] = ! isset( $excluded[ $handle ] );
		}
		return $value;
	}

	/* ---------------------------------------------------------------------
	 * JavaScript combining
	 *
	 * Conservative by design. Unlike CSS, JS order and timing are significant,
	 * so the combiner only folds scripts it can prove are safe:
	 *   - LOCAL, FOOTER scripts only (head + external are left alone);
	 *   - no async / defer strategy;
	 *   - NO inline or localized data (wp_localize_script / wp_add_inline_script
	 *     / translations) - that data is frequently per-request/per-user, so it
	 *     must never be baked into a cached file;
	 *   - never a dependency of a script we're NOT absorbing (its code would
	 *     move into the bundle and could run after the dependent);
	 *   - WordPress core (/wp-includes/, /wp-admin/) is excluded.
	 * By default only FIRST-PARTY scripts (the UnysonPlus plugin + the active
	 * parent/child theme) are pre-selected; third-party scripts are listed but
	 * unchecked until the user opts them in.
	 * ------------------------------------------------------------------- */

	/**
	 * Returns the map of JS handles ever seen on the frontend: handle => src.
	 * Backend/core handles are stripped on the way out (self-healing list).
	 */
	public function get_known_js_handles() {
		// Memoized like get_known_css_handles() (invalidated by remember_js_handles).
		if ( null !== $this->known_js_cache ) {
			return $this->known_js_cache;
		}
		$known = get_option( self::KNOWN_JS_HANDLES_OPTION, array() );
		if ( ! is_array( $known ) ) {
			return $this->known_js_cache = array();
		}
		foreach ( $known as $handle => $src ) {
			if ( $this->is_backend_js_handle( $handle, $src ) || $this->src_is_dead( $src ) ) {
				unset( $known[ $handle ] );
			}
		}
		$known = $this->prune_stale_handles( $known, self::SEEN_JS_OPTION );
		return $this->known_js_cache = $known;
	}

	/**
	 * Default checkbox state for the known JS handles: first-party scripts
	 * (UnysonPlus plugin + active themes) pre-checked, everything else off.
	 * Used by the settings page as the option's default `value`.
	 *
	 * @return array<string, bool>
	 */
	public function get_default_js_values() {
		$defaults = array();
		foreach ( $this->get_known_js_handles() as $handle => $src ) {
			$defaults[ $handle ] = $this->is_first_party_src( $src );
		}
		return $defaults;
	}

	/**
	 * Whether a script is a backend/core asset that must never be listed or
	 * combined into the frontend bundle.
	 */
	private function is_backend_js_handle( $handle, $src ) {
		static $admin_handles = array( 'admin-bar', 'heartbeat' );
		if ( in_array( $handle, $admin_handles, true ) ) {
			return true;
		}
		if ( ! is_string( $src ) || $src === '' ) {
			return false;
		}
		static $needles = array(
			'/wp-admin/',
			'/wp-includes/',          // WordPress core (jQuery core, wp-* scripts)
			'/includes/option-types/',
		);
		foreach ( $needles as $needle ) {
			if ( stripos( $src, $needle ) !== false ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * URL fragments that identify a FIRST-PARTY script (the UnysonPlus plugin
	 * and the active parent + child themes). Used for the default-checked set.
	 *
	 * @return string[]
	 */
	private function first_party_url_fragments() {
		$frags = array( '/plugins/unysonplus/' );

		if ( function_exists( 'get_template_directory_uri' ) ) {
			$frags[] = $this->url_path_only( get_template_directory_uri() );   // parent theme
			$frags[] = $this->url_path_only( get_stylesheet_directory_uri() ); // child theme
		}

		return array_values( array_filter( array_unique( $frags ) ) );
	}

	/** Returns the path portion of a URL with a trailing slash, e.g. /wp-content/themes/foo/. */
	private function url_path_only( $url ) {
		$path = (string) parse_url( (string) $url, PHP_URL_PATH );
		return $path === '' ? '' : trailingslashit( $path );
	}

	/** Whether a src belongs to first-party code (plugin / active themes). */
	private function is_first_party_src( $src ) {
		if ( ! is_string( $src ) || $src === '' ) {
			return false;
		}
		foreach ( $this->first_party_url_fragments() as $frag ) {
			if ( stripos( $src, $frag ) !== false ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether the user has the given JS handle selected for combining.
	 *
	 * The `checkboxes` option type only persists CHECKED handles, so once the
	 * user has saved the JS tab, an absent handle means "unchecked" - not
	 * "untouched". We therefore key off whether js_handles was ever saved:
	 *   - never saved  -> default ON for first-party scripts only;
	 *   - saved        -> the saved map is authoritative (present = checked,
	 *                     absent = unchecked), with NO first-party fallback.
	 *
	 * @param string $handle
	 * @param string $src
	 * @param array  $saved      Saved js_handles map (handle => true).
	 * @param bool   $has_saved  Whether js_handles exists in the settings store.
	 */
	private function js_handle_is_selected( $handle, $src, $saved, $has_saved ) {
		if ( $has_saved ) {
			return ! empty( $saved[ $handle ] );
		}
		return $this->is_first_party_src( $src );
	}

	/**
	 * Builds and enqueues the combined footer script.
	 *
	 * @internal
	 */
	public function enqueue_combined_js() {
		global $wp_scripts;

		if ( ! ( $wp_scripts instanceof WP_Scripts ) ) {
			return;
		}
		if ( ! $this->should_combine( 'js' ) ) {
			return;
		}

		// Registered HERE, before any early return below can skip it, and fired just
		// before the footer prints rather than now: scripts enqueued late - by a
		// shortcode during content rendering - do not exist yet at this point in the
		// request, and those are exactly the leftovers worth deferring. Measured: the
		// two shortcode scripts on a test page were invisible to the pass when it ran
		// from here and stayed render-blocking.
		if ( ! empty( $this->settings_store()['js_defer'] ) ) {
			add_action( 'wp_print_footer_scripts', array( $this, '_defer_leftover_js' ), 0 );
		}

		// Resolve the dependency order of everything enqueued so far.
		$wp_scripts->all_deps( $wp_scripts->queue );
		$ordered = (array) $wp_scripts->to_do;
		if ( empty( $ordered ) ) {
			return;
		}

		// Read the saved selection straight from the settings store (not via
		// fw_get_db_ext_settings_option) so resolving it on the frontend can
		// never load settings-options.php / trigger a discovery request.
		$store     = $this->settings_store();
		$has_saved = isset( $store['js_handles'] ) && is_array( $store['js_handles'] );
		$saved     = $has_saved ? $store['js_handles'] : array();
		// js_minify defaults ON: unset -> minify; an explicit saved false wins.
		$minify    = array_key_exists( 'js_minify', $store ) ? ! empty( $store['js_minify'] ) : true;
		$defer     = ! empty( $store['js_defer'] );

		/**
		 * Filters the list of JS handles that must never be folded into the combined bundle.
		 *
		 * Force-exclude JS handles from combining (developer escape hatch).
		 *
		 * @param string[] $handles Handles to never fold into the bundle.
		 */
		$forced_excluded = (array) apply_filters( 'fw:ext:asset-optimizer:js_exclude_handles', array() );
		$forced_excluded = $forced_excluded ? array_flip( $forced_excluded ) : array();

		// Pass 1: candidate set (everything that individually qualifies).
		$absorb = array();
		foreach ( $ordered as $handle ) {
			if ( isset( $forced_excluded[ $handle ] ) ) {
				continue;
			}
			if ( $this->can_absorb_js( $handle, $wp_scripts, $saved, $has_saved ) ) {
				$absorb[ $handle ] = true;
			}
		}
		if ( count( $absorb ) < 2 ) {
			return;
		}

		// Pass 2: never absorb a handle that a NON-absorbed enqueued script
		// depends on - moving its code into the bundle could reorder it after
		// the dependent.
		$needed_by_others = array();
		foreach ( $ordered as $handle ) {
			if ( isset( $absorb[ $handle ] ) ) {
				continue;
			}
			$reg = isset( $wp_scripts->registered[ $handle ] ) ? $wp_scripts->registered[ $handle ] : null;
			if ( $reg && ! empty( $reg->deps ) ) {
				foreach ( $reg->deps as $d ) {
					$needed_by_others[ $d ] = true;
				}
			}
		}
		foreach ( array_keys( $absorb ) as $h ) {
			if ( isset( $needed_by_others[ $h ] ) ) {
				unset( $absorb[ $h ] );
			}
		}
		if ( count( $absorb ) < 2 ) {
			return;
		}

		// Pass 3: resolve to on-disk paths (in dependency order) and collect the
		// external deps the bundle still needs (e.g. jQuery core).
		$items      = array();
		$deps       = array();
		$seen_paths = array();
		foreach ( $ordered as $handle ) {
			if ( ! isset( $absorb[ $handle ] ) ) {
				continue;
			}
			$reg  = $wp_scripts->registered[ $handle ];
			$src  = preg_replace( '#\?.*$#', '', (string) $reg->src );
			$path = $this->url_to_path( $src );
			if ( ! $path || ! is_readable( $path ) ) {
				unset( $absorb[ $handle ] );
				continue;
			}
			// De-dupe by FILE: if two handles register the same script, include it
			// once; the duplicate stays in $absorb so its tag is still suppressed.
			$path_key = strtolower( wp_normalize_path( $path ) );
			if ( isset( $seen_paths[ $path_key ] ) ) {
				continue;
			}
			$seen_paths[ $path_key ] = true;

			$items[] = array( 'handle' => $handle, 'path' => $path );
			foreach ( (array) $reg->deps as $d ) {
				if ( ! isset( $absorb[ $d ] ) ) {
					$deps[ $d ] = true;
				}
			}
		}
		if ( count( $items ) < 2 ) {
			return;
		}

		$combined_url = $this->build_combined_js_file( $items, $minify );
		if ( ! $combined_url ) {
			return;
		}

		foreach ( $items as $it ) {
			$this->absorbed_js_handles[ $it['handle'] ] = true;
		}

		wp_register_script( self::COMBINED_JS_HANDLE, $combined_url, array_keys( $deps ), null, true );
		wp_enqueue_script( self::COMBINED_JS_HANDLE );

		// The bundle is self-contained and dependency-ordered, so deferring it is
		// safe. Opt-in; applied to its <script> tag via suppress_absorbed_js_tag().
		$this->defer_combined_js = $defer;

	}

	/**
	 * Ask WordPress to defer the footer scripts the combiner could not absorb.
	 *
	 * "Defer" used to mean only the bundle's own tag, which left the opposite
	 * impression to the one the setting gives: the scripts MOST worth deferring are
	 * exactly the ones the combiner refuses, because it refuses anything carrying
	 * inline or localized data - and a page can easily end up with a deferred bundle
	 * sitting among a dozen render-blocking leftovers. Measured on a real site: of
	 * sixteen scripts in the body, four were deferred and twelve were not, and the
	 * un-deferred ones accounted for the whole of the page's long-task time.
	 *
	 * The marking is done with `wp_script_add_data( $handle, 'strategy', 'defer' )`
	 * rather than by injecting the attribute into the tag, and that choice is the
	 * entire safety argument. WordPress then decides for itself, per handle, whether
	 * deferring is actually valid - it downgrades a script back to blocking unless
	 * every script that depends on it is also delayed, and it moves `after` inline
	 * scripts into a matching deferred block instead of letting them run early
	 * against a script that has not loaded. Writing ` defer` into the tag ourselves
	 * would bypass all of that and break the first dependency chain it met.
	 *
	 * Scope is deliberately narrow: front-end footer scripts with a resolvable local
	 * path. Core and admin handles are skipped, and so is anything remote, where a
	 * third-party script may still rely on document.write.
	 *
	 * @internal Hooked to wp_print_footer_scripts:0.
	 */
	public function _defer_leftover_js() {
		global $wp_scripts;

		if ( ! ( $wp_scripts instanceof WP_Scripts ) ) {
			return;
		}

		// Resolve the full dependency order as it now stands, so handles a shortcode
		// enqueued during content rendering are included.
		$wp_scripts->all_deps( $wp_scripts->queue );
		$ordered = (array) $wp_scripts->to_do;
		/**
		 * Filters the handles that must never be marked `defer`.
		 *
		 * @param string[] $handles Handles to leave render-blocking.
		 */
		$keep_blocking = (array) apply_filters( 'fw:ext:asset-optimizer:js_no_defer_handles', array() );
		$keep_blocking = $keep_blocking ? array_flip( $keep_blocking ) : array();

		foreach ( (array) $ordered as $handle ) {
			if ( isset( $this->absorbed_js_handles[ $handle ] ) || isset( $keep_blocking[ $handle ] ) ) {
				continue;
			}
			if ( $handle === self::COMBINED_JS_HANDLE ) {
				continue; // already handled by $defer_combined_js
			}

			$reg = isset( $wp_scripts->registered[ $handle ] ) ? $wp_scripts->registered[ $handle ] : null;
			if ( ! $reg || ! $reg->src ) {
				continue; // alias/meta handle
			}
			if ( $this->is_backend_js_handle( $handle, $reg->src ) || ! $this->url_to_path( $reg->src ) ) {
				continue; // core/admin, or remote
			}
			if ( (int) $wp_scripts->get_data( $handle, 'group' ) !== 1 ) {
				continue; // head scripts stay where the page put them
			}

			$strategy = isset( $reg->extra['strategy'] ) ? $reg->extra['strategy'] : '';
			if ( '' !== $strategy ) {
				continue; // the script already asked for async/defer itself
			}

			wp_script_add_data( $handle, 'strategy', 'defer' );
		}
	}

	/**
	 * Whether a single script handle is safe to fold into the combined bundle.
	 */
	private function can_absorb_js( $handle, $wp_scripts, $saved, $has_saved ) {
		if ( $handle === self::COMBINED_JS_HANDLE ) {
			return false;
		}

		$reg = isset( $wp_scripts->registered[ $handle ] ) ? $wp_scripts->registered[ $handle ] : null;
		if ( ! $reg ) {
			return false;
		}

		$src = is_string( $reg->src ) ? preg_replace( '#\?.*$#', '', $reg->src ) : '';
		if ( $src === '' ) {
			return false; // alias/meta handle (e.g. 'jquery') - nothing to combine
		}

		// Core / backend, and external (non-local) scripts are out.
		if ( $this->is_backend_js_handle( $handle, $src ) ) {
			return false;
		}
		if ( ! $this->url_to_path( $src ) ) {
			return false; // remote/CDN or unresolvable
		}

		// Footer scripts only (group === 1).
		if ( (int) $wp_scripts->get_data( $handle, 'group' ) !== 1 ) {
			return false;
		}

		// No async/defer strategy.
		$strategy = isset( $reg->extra['strategy'] ) ? $reg->extra['strategy'] : '';
		if ( $strategy === 'async' || $strategy === 'defer' ) {
			return false;
		}

		// No inline or localized data (often per-request/per-user; unsafe to cache).
		if ( $wp_scripts->get_data( $handle, 'data' )
			|| $wp_scripts->get_data( $handle, 'before' )
			|| $wp_scripts->get_data( $handle, 'after' ) ) {
			return false;
		}

		// Finally, honor the user's selection (first-party checked by default).
		return $this->js_handle_is_selected( $handle, $src, $saved, $has_saved );
	}

	/**
	 * Hook target for script_loader_tag - blank an absorbed handle's <script>,
	 * and (when enabled) add `defer` to the combined bundle's own tag.
	 *
	 * @internal
	 */
	public function suppress_absorbed_js_tag( $tag, $handle ) {
		if ( isset( $this->absorbed_js_handles[ $handle ] ) ) {
			return '';
		}
		if ( $handle === self::COMBINED_JS_HANDLE && $this->defer_combined_js && strpos( $tag, ' defer' ) === false ) {
			$tag = preg_replace( '#<script(?=[\s>])#', '<script defer', $tag, 1 );
		}
		return $tag;
	}

	/**
	 * Shutdown sweep: remember every JS handle seen this request for the list.
	 *
	 * @internal
	 */
	public function remember_all_seen_js_handles() {
		global $wp_scripts;

		if ( ! ( $wp_scripts instanceof WP_Scripts ) ) {
			return;
		}

		// Never learn from a front-end editor view or the login screen (see the CSS sweep).
		if ( $this->request_is_editor() || $this->request_is_login() ) {
			return;
		}

		// `done` is the actual print order; list it first so the stored map -
		// and the settings list - reflects frontend order. Stragglers after.
		$handles = array_unique( array_merge(
			array_values( (array) $wp_scripts->done ),
			array_values( (array) $wp_scripts->queue )
		) );

		$handles = array_values( array_filter( $handles, function ( $h ) {
			return $h !== self::COMBINED_JS_HANDLE;
		} ) );

		if ( empty( $handles ) ) {
			return;
		}

		$this->remember_js_handles( $wp_scripts, $handles );
	}

	/**
	 * Persists the JS handle => src map so the settings page can list them.
	 */
	private function remember_js_handles( $wp_scripts, $handles ) {
		$known = get_option( self::KNOWN_JS_HANDLES_OPTION, array() );
		if ( ! is_array( $known ) ) {
			$known = array();
		}
		$changed = false;

		// Purge any backend/core handles an older build may have stored.
		foreach ( $known as $handle => $src ) {
			if ( $this->is_backend_js_handle( $handle, $src ) ) {
				unset( $known[ $handle ] );
				$changed = true;
			}
		}

		foreach ( $handles as $handle ) {
			if ( $handle === self::COMBINED_JS_HANDLE ) {
				continue;
			}
			$reg = isset( $wp_scripts->registered[ $handle ] ) ? $wp_scripts->registered[ $handle ] : null;
			$src = $reg && ! empty( $reg->src ) ? (string) $reg->src : '';

			if ( $src !== '' ) {
				$src = preg_replace( '#\?.*$#', '', $src );
			}

			// Skip alias handles (no src) and backend/core scripts.
			if ( $src === '' || $this->is_backend_js_handle( $handle, $src ) ) {
				continue;
			}

			if ( ! array_key_exists( $handle, $known ) || $known[ $handle ] !== $src ) {
				$known[ $handle ] = $src;
				$changed          = true;
			}
		}

		if ( $changed ) {
			// autoload = false (see remember_css_handles): frontend-only data.
			update_option( self::KNOWN_JS_HANDLES_OPTION, $known, false );
			wp_cache_delete( self::KNOWN_JS_HANDLES_OPTION, 'options' );
			$this->known_js_cache = null; // invalidate the per-request memo
		}

		$this->touch_seen_handles( self::SEEN_JS_OPTION, $handles, $known );
	}

	/**
	 * Builds (or reuses) the combined JS file. Returns its public URL.
	 *
	 * Only static file bodies are concatenated (no inline/localized data ever
	 * reaches here), so the result is safe to cache by content fingerprint.
	 * Segments are joined with ";\n" so automatic-semicolon-insertion quirks at
	 * a file boundary can't fuse two statements.
	 */
	private function build_combined_js_file( $items, $minify = false ) {
		$paths    = $this->combined_paths();
		$dir      = $paths['path'];
		$url_base = $paths['url'];
		if ( $dir === '' ) {
			return false;
		}

		if ( ! wp_mkdir_p( $dir ) ) {
			return false;
		}
		$this->ensure_cache_headers( $dir );

		$map = ! empty( $this->general_setting( 'js_source_map', false ) );

		// The format token participates in the hash, so toggling minification
		// invalidates previously cached bundles and forces a regeneration. The map
		// flag joins it, because it changes where the line breaks fall (see below).
		$signature = array( $minify ? 'fmt:js2-min' : 'fmt:js2', $map ? 'map:1' : 'map:0' );
		foreach ( $items as $item ) {
			$signature[] = $item['handle'] . '|' . $item['path'] . '|' . filemtime( $item['path'] );
		}
		$hash = substr( md5( implode( "\n", $signature ) ), 0, 12 );

		$filename = 'combined-' . $hash . '.js';
		$filepath = $dir . '/' . $filename;
		$fileurl  = $url_base . '/' . $filename;

		if ( file_exists( $filepath ) && filesize( $filepath ) > 0 ) {
			// Touch on a cache HIT so the age-based GC cannot evict a bundle that
			// is still being served. Without this every live bundle was deleted
			// and rebuilt once its mtime passed the TTL, however busy the site.
			@touch( $filepath );
			return $fileurl;
		}

		$output  = '';
		$offsets = array();
		foreach ( $items as $item ) {
			$js = @file_get_contents( $item['path'] );
			if ( $js === false ) {
				continue;
			}
			$js = str_replace( "\xEF\xBB\xBF", '', $js );

			// Drop the trailing source-map reference - its relative path would
			// 404 from the combined file's location and spam devtools. Covers
			// both the line (//# / //@) and block (/*# ... */) forms.
			$js = preg_replace( '~^[ \t]*//[#@]\s*sourceMappingURL=.*$~mi', '', $js );
			$js = preg_replace( '~/\*[#@]\s*sourceMappingURL=.*?\*/~i', '', $js );

			if ( $map ) {
				// Minify each source SEPARATELY so the line count is known before
				// the next one is appended. Minifying the concatenation instead -
				// what the normal path does - makes the final line numbers
				// unknowable until afterwards, and strips the handle markers in the
				// process, which is why a stack frame into the bundle could not be
				// traced back to a file at all.
				//
				// FW_AO_Minifier::js() removes comments and insignificant
				// whitespace; it does not rename or reorder anything, so doing it
				// per file is equivalent in effect. The marker is added AFTER
				// minifying, so it survives into the shipped bundle.
				$piece = $minify ? FW_AO_Minifier::js( $js ) : $js;
				$piece = "/* ==== " . $item['handle'] . " ==== */\n" . rtrim( $piece ) . "\n;\n";

				$start = substr_count( $output, "\n" ) + 1;
				$output .= $piece;
				$end     = substr_count( $output, "\n" );

				$offsets[] = array(
					'handle' => $item['handle'],
					'source' => $this->path_to_relative( $item['path'] ),
					// 1-based and inclusive, counting the marker line, so a devtools
					// line number can be compared directly.
					'first_line' => $start,
					'last_line'  => $end,
				);
				continue;
			}

			$output .= "/* ==== " . $item['handle'] . " ==== */\n" . rtrim( $js ) . "\n;\n";
		}

		if ( $output === '' ) {
			return false;
		}

		if ( $minify && ! $map ) {
			$output = FW_AO_Minifier::js( $output );
		}

		if ( file_put_contents( $filepath, $output, LOCK_EX ) === false ) {
			return false;
		}

		if ( $map && ! empty( $offsets ) ) {
			// Sidecar rather than a real source map: the combiner concatenates
			// whole files, so a line range per source is all there is to say, and
			// it needs no tooling to read. A .map would promise column-level
			// mappings into each original that we do not have (and most sources
			// here are already minified, with their own maps).
			@file_put_contents(
				$filepath . '.offsets.json',
				wp_json_encode(
					array(
						'bundle'    => $filename,
						'minified'  => (bool) $minify,
						'generated' => gmdate( 'c' ),
						'note'      => 'first_line/last_line are 1-based inclusive line numbers in ' . $filename,
						'sources'   => $offsets,
					),
					defined( 'JSON_PRETTY_PRINT' ) ? JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES : 0
				),
				LOCK_EX
			);
		}

		$this->maybe_gc( $dir, $filename );

		return $fileurl;
	}

	/**
	 * An absolute path shortened to something readable in the offsets file -
	 * relative to the WordPress root where possible, so the map does not leak the
	 * server's directory layout.
	 *
	 * @param string $abs
	 * @return string
	 */
	private function path_to_relative( $abs ) {
		$abs  = wp_normalize_path( (string) $abs );
		$root = wp_normalize_path( ABSPATH );
		if ( '' !== $root && 0 === strpos( $abs, $root ) ) {
			return substr( $abs, strlen( $root ) );
		}
		return basename( $abs );
	}


	/**
	 * Maps a stylesheet URL back to an on-disk path. Returns false for
	 * remote URLs or URLs we can't resolve.
	 */
	private function url_to_path( $url ) {
		if ( ! is_string( $url ) || $url === '' ) {
			return false;
		}

		if ( strpos( $url, '//' ) === 0 ) {
			$url = ( is_ssl() ? 'https:' : 'http:' ) . $url;
		}
		$url = preg_replace( '#[?\#].*$#', '', $url );

		// Map each public URL root to its on-disk directory and resolve against
		// the matching one. This is correct on sub-directory and moved-wp-content
		// installs, unlike naively gluing the URL path onto ABSPATH (which
		// double-counts the sub-directory, e.g. /demos + /demos/wp-content/...).
		$strip_scheme = static function ( $u ) {
			return preg_replace( '#^https?:#i', '', (string) $u );
		};
		$url_n = $strip_scheme( $url );

		$maps = array();
		if ( defined( 'WP_PLUGIN_URL' ) && defined( 'WP_PLUGIN_DIR' ) ) {
			$maps[] = array( WP_PLUGIN_URL, WP_PLUGIN_DIR );
		}
		if ( defined( 'WPMU_PLUGIN_URL' ) && defined( 'WPMU_PLUGIN_DIR' ) ) {
			$maps[] = array( WPMU_PLUGIN_URL, WPMU_PLUGIN_DIR );
		}
		$maps[] = array( content_url(), WP_CONTENT_DIR );
		$maps[] = array( includes_url(), trailingslashit( ABSPATH ) . WPINC );
		$maps[] = array( site_url(), untrailingslashit( ABSPATH ) );

		foreach ( $maps as $map ) {
			$base_n = rtrim( $strip_scheme( $map[0] ), '/' );
			if ( $base_n === '' ) {
				continue;
			}
			if ( strpos( $url_n, $base_n ) === 0 ) {
				$rel = substr( $url_n, strlen( $base_n ) );
				if ( $rel === '' ) {
					continue;
				}
				$candidate = rtrim( $map[1], '/\\' ) . str_replace( '/', DIRECTORY_SEPARATOR, $rel );
				if ( file_exists( $candidate ) ) {
					return $candidate;
				}
			}
		}

		return false;
	}

	/** Whether a src points at this site (same host, or host-less/relative). */
	private function is_local_src( $src ) {
		if ( strpos( $src, '//' ) === 0 ) {
			$src = ( is_ssl() ? 'https:' : 'http:' ) . $src;
		}
		$host = parse_url( $src, PHP_URL_HOST );
		if ( ! $host ) {
			return true; // relative / root-relative
		}
		$site_host = parse_url( site_url(), PHP_URL_HOST );
		return $site_host && strcasecmp( $host, $site_host ) === 0;
	}

	/**
	 * Builds (or reuses) the combined CSS file. Returns its public URL.
	 */
	private function build_combined_css_file( $items ) {
		$paths    = $this->combined_paths();
		$dir      = $paths['path'];
		$url_base = $paths['url'];
		if ( $dir === '' ) {
			return false;
		}

		if ( ! wp_mkdir_p( $dir ) ) {
			return false;
		}
		$this->ensure_cache_headers( $dir );

		// 'fmt' token participates in the hash so changing the output format
		// (e.g. enabling minification) invalidates previously cached files and
		// forces a one-time regeneration.
		// min3: url() rebasing became root-relative for this site's own files (see
		// resolve_relative_url()), so files written with an http:// base are rebuilt.
		// min5: a url(#id) inside a quoted data: URI is no longer rebased.
		$signature = array( 'fmt:min5' );
		foreach ( $items as $item ) {
			$signature[] = $item['handle'] . '|' . $item['path'] . '|' . filemtime( $item['path'] );
		}
		$sig = substr( md5( implode( "\n", $signature ) ), 0, 12 );

		// Fast path: this exact input list produced a file before. Touch it so
		// the age-based GC cannot evict a bundle that is still being served - a
		// cache HIT used to leave mtime alone, so every live bundle was deleted
		// and rebuilt once a week.
		$mapped = $this->sigmap_get( self::SIGMAP_CSS_OPTION, $sig );
		if ( $mapped !== '' ) {
			$mapped_path = $dir . '/' . $mapped;
			if ( file_exists( $mapped_path ) && filesize( $mapped_path ) > 0 ) {
				@touch( $mapped_path );
				return $url_base . '/' . $mapped;
			}
		}

		$imports = array();
		$body    = '';

		foreach ( $items as $item ) {
			$css = @file_get_contents( $item['path'] );
			if ( $css === false ) {
				continue;
			}

			$css = str_replace( "\xEF\xBB\xBF", '', $css );

			// Strip comments PER FILE with a string-aware scanner BEFORE merging.
			// This is critical for robustness: a malformed comment in one source
			// stylesheet (a stray `*/`, or an unclosed `/*` - e.g. a third-party
			// plugin's CSS) must never corrupt the combined bundle. Stripping per
			// file contains any imbalance to that file (an unclosed `/*` drops only
			// the rest of THAT file, never the following stylesheets), so one bad
			// stylesheet can't abort parsing for the entire merged file.
			$css = FW_AO_Minifier::strip_css_comments( $css );

			// Contain a source that ends with an OPEN string or brace (e.g. a
			// corrupt `url("data:…` value with no closing quote). Without this the
			// dangling quote makes the final css() string scanner swallow across
			// the file boundary and drop every following block (a real bug: a dark
			// site's `:root{--site-bg-color:…}` vanished this way). Balanced files
			// are returned byte-for-byte unchanged, so valid combines are identical.
			$css = FW_AO_Minifier::close_unbalanced( $css );

			$css = preg_replace( '#@charset\s+[^;]+;\s*#i', '', $css );

			$css = $this->rewrite_urls( $css, $item['src'] );

			// An @import address may itself contain semicolons (a web-font address
			// lists its weights as `wght@300;400;500`), so a quoted string or a
			// url(...) is matched whole. Stopping at the first `;` cut the address
			// in half and left an open string that voided the whole combined file.
			$css = preg_replace_callback(
				'#@import\s+(?:"(?:[^"\\\\]|\\\\.)*"|\'(?:[^\'\\\\]|\\\\.)*\'|url\(\s*(?:"[^"]*"|\'[^\']*\'|[^)]*)\)|[^;"\'])+;#i',
				function ( $m ) use ( &$imports ) {
					$imports[] = $m[0];
					return '';
				},
				$css
			);

			$body .= "\n/* ==== " . $item['handle'] . " ==== */\n" . $css . "\n";
		}

		$output = "@charset \"UTF-8\";\n";
		if ( ! empty( $imports ) ) {
			$output .= implode( "\n", array_unique( $imports ) ) . "\n";
		}
		$output .= $body;

		$output = FW_AO_Minifier::css( $output );

		// Name the file after its CONTENT, not after the input list that made
		// it, so pages whose bundles come out identical share ONE file. Keying
		// on the inputs meant a different handle ORDER - the same stylesheets
		// concatenated differently - produced a new name for byte-equivalent
		// CSS, and a real site ended up holding 1,073 copies of the same
		// 1.5 MB bundle, one per URL.
		if ( ! empty( $this->general_setting( 'font_display_swap', false ) ) ) {
			$output = self::add_font_display( $output );
		}

		// A font embedded in a stylesheet holds up the first paint of every page: give it a file of its own.
		/** @param bool $move Whether embedded fonts are moved out of the combined stylesheet. */
		if ( apply_filters( 'fw_ao_unembed_fonts', true ) ) {
			$output = FW_AO_Fonts::unembed( $output, $this->local_fonts_dir(), $this->cache_url() . '/fonts' );
		}

		$hash     = substr( md5( $output ), 0, 12 );
		$filename = 'combined-' . $hash . '.css';
		$filepath = $dir . '/' . $filename;
		$fileurl  = $url_base . '/' . $filename;

		if ( file_exists( $filepath ) && filesize( $filepath ) > 0 ) {
			@touch( $filepath ); // another page already built it - just claim it
		} elseif ( file_put_contents( $filepath, $output, LOCK_EX ) === false ) {
			return false;
		}

		$this->sigmap_put( self::SIGMAP_CSS_OPTION, $sig, $filename );
		$this->maybe_gc( $dir, $filename );

		return $fileurl;
	}


	/**
	 * Rewrites relative url(...) references to be absolute against the
	 * source stylesheet's URL so they still resolve after relocation.
	 */
	private function rewrite_urls( $css, $source_url ) {
		$source_dir_url = preg_replace( '#/[^/]*$#', '/', $source_url );

		// Each url() is matched whole, quoted ones up to their closing quote, so the url(#id)
		// inside a data: SVG (a filter, a mask) is consumed with it and never rebased.
		return preg_replace_callback(
			'#url\(\s*(?:"([^"]*)"|\'([^\']*)\'|(data:[^)]*|[^\'"()\s]+))\s*\)#i',
			function ( $m ) use ( $source_dir_url ) {
				if ( isset( $m[1] ) && '' !== $m[1] ) {
					$quote = '"';
					$url   = trim( $m[1] );
				} elseif ( isset( $m[2] ) && '' !== $m[2] ) {
					$quote = "'";
					$url   = trim( $m[2] );
				} else {
					$quote = '';
					$url   = trim( isset( $m[3] ) ? $m[3] : '' );
				}

				if ( $url === '' ) {
					return $m[0];
				}
				// data:, absolute and root URLs, and references to an id (#n, or %23n encoded).
				if ( preg_match( '#^(data:|https?:|//|/|\#|%23)#i', $url ) ) {
					return $m[0];
				}

				$abs = $this->resolve_relative_url( $source_dir_url, $url );
				return 'url(' . $quote . $abs . $quote . ')';
			},
			$css
		);
	}

	private function resolve_relative_url( $base, $rel ) {
		$tail     = '';
		$tail_pos = strcspn( $rel, '?#' );
		if ( $tail_pos < strlen( $rel ) ) {
			$tail = substr( $rel, $tail_pos );
			$rel  = substr( $rel, 0, $tail_pos );
		}

		$parts  = parse_url( $base );
		$scheme = isset( $parts['scheme'] ) ? $parts['scheme'] . '://' : '//';
		$host   = isset( $parts['host'] ) ? $parts['host'] : '';
		$port   = isset( $parts['port'] ) ? ':' . $parts['port'] : '';
		$path   = isset( $parts['path'] ) ? $parts['path'] : '/';

		// A file on this site's own host resolves ROOT-RELATIVE (/wp-content/...),
		// never with a scheme. The stylesheet URL WordPress hands us takes its scheme
		// from is_ssl() at generation time, and behind a proxy or during the loopback
		// discovery crawl that is http even on an https site. The result was baked
		// into the cached combined + critical CSS, so every @font-face pointed at
		// http://, the browser blocked it as mixed content, and the site's fonts
		// failed to load on every page (seen live on a WP Engine site).
		$site_host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		if ( '' === $host || ( '' !== $site_host && 0 === strcasecmp( $host, $site_host ) ) ) {
			$scheme = '';
			$host   = '';
			$port   = '';
		}

		$segments = explode( '/', $path . $rel );
		$resolved = array();
		foreach ( $segments as $seg ) {
			if ( $seg === '..' ) {
				array_pop( $resolved );
			} elseif ( $seg !== '.' && $seg !== '' ) {
				$resolved[] = $seg;
			}
		}

		return $scheme . $host . $port . '/' . implode( '/', $resolved ) . $tail;
	}

	/**
	 * Throttled entry point for the age-based GC. cleanup_old_files() globs the
	 * ENTIRE cache directory (O(files)) and stats every file, so running it on
	 * every single cache write is wasteful once a per-page cache holds thousands
	 * of files. Run it only occasionally (~1 in 50 writes). The file just written
	 * is always preserved (cleanup_old_files skips $keep), and the 7-day TTL means
	 * skipping most sweeps merely delays reclaiming already-stale files - never
	 * the current one - so the cache stays bounded without a per-write scan.
	 */
	/**
	 * Signature -> cache-filename map.
	 *
	 * The cache file is named after a hash of its CONTENT, not of the input
	 * list that produced it, so two pages whose bundles come out byte-identical
	 * share one file instead of minting a copy each. Content-addressing alone
	 * would mean rebuilding (reading + minifying every source) on each request
	 * just to learn the name, so this map remembers the cheap input signature
	 * that last produced each file and short-circuits straight to it.
	 *
	 * Bounded at SIGMAP_MAX entries; oldest-inserted drop out first.
	 */
	private function sigmap_get( $option, $sig ) {
		$map = get_option( $option, array() );
		return ( is_array( $map ) && isset( $map[ $sig ] ) ) ? (string) $map[ $sig ] : '';
	}

	private function sigmap_put( $option, $sig, $filename ) {
		$map = get_option( $option, array() );
		if ( ! is_array( $map ) ) {
			$map = array();
		}
		if ( isset( $map[ $sig ] ) && $map[ $sig ] === $filename ) {
			return;
		}
		unset( $map[ $sig ] );          // re-insert at the end (newest last)
		$map[ $sig ] = $filename;
		$overflow = count( $map ) - (int) self::SIGMAP_MAX;
		if ( $overflow > 0 ) {
			$map = array_slice( $map, $overflow, null, true );
		}
		update_option( $option, $map, false ); // frontend-only data, never autoload
		wp_cache_delete( $option, 'options' );
	}

	/**
	 * Last-resort ceiling on the cache directory.
	 *
	 * The age-based GC bounds how LONG a file lives, not how much the directory
	 * holds. A site with many distinct bundles can still pile up gigabytes
	 * inside the TTL and threaten its hosting quota (one did: 2.9 GB across two
	 * installs). Evict oldest-first until the directory is back under the cap.
	 * Everything here is regenerable, so evicting too much costs one rebuild.
	 */
	private function enforce_cache_cap( $dir, $keep ) {
		$files = self::bundle_files( $dir );
		if ( ! $files ) {
			return;
		}
		$cap   = (int) self::CACHE_MAX_MB * MB_IN_BYTES;
		$rows  = array();
		$total = 0;
		foreach ( $files as $f ) {
			$size   = (int) @filesize( $f );
			$total += $size;
			$rows[] = array( 'path' => $f, 'size' => $size, 'time' => (int) @filemtime( $f ) );
		}
		if ( $total <= $cap ) {
			return;
		}
		usort( $rows, function ( $a, $b ) {
			return $a['time'] <=> $b['time']; // oldest first
		} );
		foreach ( $rows as $row ) {
			if ( $total <= $cap ) {
				break;
			}
			if ( basename( $row['path'] ) === $keep ) {
				continue; // never evict the file this request just produced
			}
			if ( @unlink( $row['path'] ) ) {
				$total -= $row['size'];
			}
		}
	}

	private function maybe_gc( $dir, $keep ) {
		$roll = function_exists( 'wp_rand' ) ? wp_rand( 1, 50 ) : mt_rand( 1, 50 );
		if ( 1 === $roll ) {
			$this->cleanup_old_files( $dir, $keep );
			$this->enforce_cache_cap( $dir, $keep );
		}
	}

	private function cleanup_old_files( $dir, $keep ) {
		$files = self::bundle_files( $dir );
		if ( ! $files ) {
			return;
		}
		$cutoff = time() - 7 * DAY_IN_SECONDS;
		foreach ( $files as $f ) {
			if ( basename( $f ) === $keep ) {
				continue;
			}
			if ( filemtime( $f ) < $cutoff ) {
				@unlink( $f );
			}
		}
	}
}
