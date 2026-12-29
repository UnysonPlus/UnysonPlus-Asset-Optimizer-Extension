<?php if ( ! defined( 'FW' ) ) {
	die( 'Forbidden' );
}

$ext = fw()->extensions->get( 'asset-optimizer' );

// Bust any stale object-cache reads (WP Engine / Memcached / Redis).
wp_cache_delete( 'fw_ext_asset_optimizer_known_css_handles', 'options' );
wp_cache_delete( 'fw_ext_asset_optimizer_known_js_handles', 'options' );

$known_css = $ext ? $ext->get_known_css_handles() : array();
$known_js  = $ext ? $ext->get_known_js_handles() : array();

// If we have nothing remembered yet, do a one-shot internal request to the
// home page so the frontend hooks run and populate both lists. The hook honors
// a query arg that disables page caches for that single request.
//
// Guarded to admin only: this options array is also loaded on the FRONTEND when
// the options model resolves defaults, and we must never fire an HTTP request
// there.
if ( is_admin() && $ext && ( empty( $known_css ) || empty( $known_js ) ) ) {
	$ext->discover_handles();
	$known_css = $ext->get_known_css_handles();
	$known_js  = $ext->get_known_js_handles();
}

// The maps are stored in frontend print order. For CSS we additionally float
// the theme stylesheets to the end (parent then child) so the list mirrors the
// combined file's cascade - the child theme last, with authority to override
// the framework/shortcode CSS. JS keeps pure dependency order.
if ( $ext && ! empty( $known_css ) ) {
	$ordered_css = $ext->prioritize_css_handles( array_keys( $known_css ), $known_css );
	$reordered   = array();
	foreach ( $ordered_css as $h ) {
		$reordered[ $h ] = $known_css[ $h ];
	}
	$known_css = $reordered;
}

/**
 * Which group a handle belongs to, as array( key, label ).
 *
 * A site can easily register 250+ stylesheets, and a flat list that long is
 * unusable - you cannot find a handle in it, and you cannot tell the framework's
 * own CSS from a third-party plugin's. Grouping is derived from the asset's PATH
 * (which is what actually identifies its owner), never from the handle name,
 * which plugins choose freely.
 *
 * The group ORDER below is deliberate: it mirrors the combined file's cascade,
 * the same order prioritize_css_handles() puts the handles in - WordPress core,
 * then the framework, then shortcodes, then extensions, then the themes, with
 * the child theme last. Sorting the list alphabetically would read more tidily
 * and would destroy that signal, so we group without re-sorting, and handles
 * keep their cascade order inside each group.
 *
 * @param string $handle
 * @param string $src
 * @return array array( group_key, group_label )
 */
if ( ! function_exists( 'fw_ao_asset_group' ) ) {
	function fw_ao_asset_group( $handle, $src ) {
		$path = (string) preg_replace( '#^https?://[^/]+#i', '', (string) $src );

		// Handles WordPress prints inline carry no src at all, so they are
		// matched by name - the one place where the name is the only signal.
		if ( $path === '' ) {
			if ( preg_match( '#^(wp|core)[-_]#i', $handle ) || 'global-styles' === $handle ) {
				return array( 'wp-core', __( 'WordPress core', 'fw' ) );
			}
			return array( 'other', __( 'Other / unknown', 'fw' ) );
		}

		if ( stripos( $path, '/wp-includes/' ) !== false || preg_match( '#^(wp|core)[-_]#i', $handle ) ) {
			return array( 'wp-core', __( 'WordPress core', 'fw' ) );
		}
		// The Animation Engine's effect partials live under /css/animate/, NOT
		// under a path containing "animation-engine". Their classes are applied
		// by JS after load, which makes them the riskiest set on the page, so
		// they get their own group rather than being scattered through the list.
		if ( stripos( $path, '/css/animate/' ) !== false || stripos( $path, '/animation-engine/' ) !== false ) {
			return array( 'animation', __( 'Animation effects', 'fw' ) );
		}
		if ( stripos( $path, '/extensions/shortcodes/shortcodes/' ) !== false ) {
			return array( 'shortcodes', __( 'UnysonPlus — Shortcodes', 'fw' ) );
		}
		if ( preg_match( '#/framework/extensions/([^/]+)/#i', $path, $m ) ) {
			$name = ucwords( str_replace( array( '-', '_' ), ' ', $m[1] ) );
			return array( 'ext-' . sanitize_key( $m[1] ), sprintf( __( 'Extension: %s', 'fw' ), $name ) );
		}
		if ( stripos( $path, '/framework/' ) !== false ) {
			return array( 'framework', __( 'UnysonPlus — Framework core', 'fw' ) );
		}
		if ( stripos( $path, '/uploads/unysonplus/' ) !== false ) {
			return array( 'generated', __( 'Generated CSS (presets, dynamic)', 'fw' ) );
		}

		$parent = trailingslashit( wp_make_link_relative( get_template_directory_uri() ) );
		$child  = trailingslashit( wp_make_link_relative( get_stylesheet_directory_uri() ) );
		if ( $child !== $parent && strpos( $path, $child ) === 0 ) {
			return array( 'child-theme', __( 'Child theme', 'fw' ) );
		}
		if ( strpos( $path, $parent ) === 0 ) {
			return array( 'parent-theme', __( 'Parent theme', 'fw' ) );
		}
		if ( stripos( $path, '/themes/' ) !== false ) {
			return array( 'theme-other', __( 'Other theme', 'fw' ) );
		}
		if ( preg_match( '#/plugins/([^/]+)/#i', $path, $m ) && 'unysonplus' !== $m[1] ) {
			return array( 'plugin-other', __( 'Other plugins', 'fw' ) );
		}
		return array( 'other', __( 'Other / unknown', 'fw' ) );
	}
}

// ---- CSS choices (all checked by default) ----
// Each choice carries its group on the input as data-ao-group / data-ao-group-label.
// The settings page's JS reads those to build the collapsible grouped UI; with JS
// off the list still renders exactly as before, just flat.
$css_choices  = array();
$css_defaults = array();
foreach ( $known_css as $handle => $src ) {
	$label = $handle;
	if ( ! empty( $src ) ) {
		$short  = preg_replace( '#^https?://[^/]+#i', '', $src );
		$label .= '  —  ' . $short;
	}
	list( $g_key, $g_label ) = fw_ao_asset_group( $handle, $src );

	$css_choices[ $handle ]  = array(
		'text' => $label,
		'attr' => array(
			'data-ao-group'       => $g_key,
			'data-ao-group-label' => $g_label,
		),
	);
	$css_defaults[ $handle ] = true;
}

// ---- JS choices (only first-party checked by default) ----
$js_defaults = $ext ? $ext->get_default_js_values() : array();
$js_choices  = array();
foreach ( $known_js as $handle => $src ) {
	$label = $handle;
	if ( ! empty( $src ) ) {
		$short  = preg_replace( '#^https?://[^/]+#i', '', $src );
		$label .= '  —  ' . $short;
	}
	list( $g_key, $g_label ) = fw_ao_asset_group( $handle, $src );
	$js_choices[ $handle ] = array(
		'text' => $label,
		'attr' => array(
			'data-ao-group'       => $g_key,
			'data-ao-group-label' => $g_label,
		),
	);
	if ( ! isset( $js_defaults[ $handle ] ) ) {
		$js_defaults[ $handle ] = false;
	}
}

// ---- Scripts seen on the front end, for "Delay scripts" ----
$delay_choices = array();
$delay_values  = array();
if ( class_exists( 'FW_AO_Delay' ) ) {
	$delay_groups = array(
		'other'  => __( 'From other sites', 'fw' ),
		'inline' => __( 'Inline snippets that load from another site', 'fw' ),
		'site'   => __( 'From this site', 'fw' ),
	);
	$delay_seen = FW_AO_Delay::seen();
	foreach ( array_keys( $delay_groups ) as $delay_kind ) {
		foreach ( $delay_seen as $delay_key => $delay_info ) {
			if ( ! is_array( $delay_info ) || ( isset( $delay_info['kind'] ) ? $delay_info['kind'] : '' ) !== $delay_kind ) {
				continue;
			}
			$delay_label = isset( $delay_info['label'] ) ? (string) $delay_info['label'] : (string) $delay_key;
			if ( 'inline' === $delay_kind ) {
				/* translators: %s: a host name */
				$delay_label = sprintf( __( 'Inline snippet that loads from %s', 'fw' ), $delay_label );
			}
			$delay_id                   = FW_AO_Delay::id( $delay_key );
			$delay_choices[ $delay_id ] = array(
				'text' => $delay_label,
				'attr' => array(
					'data-ao-group'       => 'delay-' . $delay_kind,
					'data-ao-group-label' => $delay_groups[ $delay_kind ],
				),
			);
			$delay_values[ $delay_id ]  = false;
		}
	}
}
$delay_intro = '<p>'
	. esc_html__( 'Some scripts are not needed to show or use the page: visitor counters, chat widgets, advertising and social embeds. Loaded with the page, they compete with it for the processor, and a slow one keeps the page unresponsive after it looks finished. A delayed script is left out of the first load and started on the visitor\'s first scroll, tap or key press, or after the number of seconds below, whichever comes first.', 'fw' )
	. '</p><p>'
	. esc_html__( 'The list fills in as pages of the site are viewed, and includes scripts pasted into Theme Settings and scripts added by plugins. Delay only what the page works without. Never delay a cookie-consent banner, a form\'s spam check, or anything visible on the first screen.', 'fw' )
	. '</p>';
if ( empty( $delay_choices ) ) {
	$delay_intro .= '<p><em>' . esc_html__( 'No scripts have been seen yet. Turn Delay scripts on, save, open a few pages of the site, then come back to choose.', 'fw' ) . '</em></p>';
}

// ---- Intro copy ----
if ( empty( $css_choices ) ) {
	$css_intro = '<p>'
		. esc_html__( 'No stylesheets could be detected from a homepage fetch. This usually means the homepage is being served from a full-page cache (e.g. WP Engine). Use the Re-scan the frontend button above to crawl the site again, then refresh this page.', 'fw' )
		. '</p>';
} else {
	$css_intro = '<p>'
		. esc_html__( 'Every stylesheet detected on the frontend is listed below and checked by default. Uncheck any stylesheet you do NOT want merged into the combined file — those will keep loading on their own.', 'fw' )
		. '</p>'
		. '<p style="opacity:.75;">'
		. esc_html__( 'Tip: after activating a new plugin or theme, use the Re-scan the frontend button above. It also drops any stylesheet the site has stopped loading.', 'fw' )
		. '</p>';
}

if ( empty( $js_choices ) ) {
	$js_intro = '<p>'
		. esc_html__( 'No combinable scripts have been detected yet. Use the Re-scan the frontend button above to crawl the site again, then refresh this page.', 'fw' )
		. '</p>';
} else {
	$js_intro = '<p>'
		. esc_html__( 'Scripts detected on the frontend are listed below. For safety, only first-party scripts (the UnysonPlus plugin and your active theme) are checked by default — tick a third-party script to combine it too.', 'fw' )
		. '</p>'
		. '<p style="opacity:.75;">'
		. esc_html__( 'Only local footer scripts with no async/defer strategy and no inline/localized data are ever merged; WordPress core, external/CDN and anything carrying per-request data is always left alone, even if checked.', 'fw' )
		. '</p>';
}

// On a server that does not read .htaccess (nginx), say so up front and give the
// equivalent config, rather than offering a switch that would silently do nothing.
$fw_ao_static_cache_desc = '';
if ( class_exists( 'FW_Extension_Asset_Optimizer' ) && ! FW_Extension_Asset_Optimizer::server_reads_htaccess() ) {
	$fw_ao_static_cache_desc = '<strong>' . esc_html__( 'This server does not use .htaccess, so this switch cannot apply the rule itself.', 'fw' ) . '</strong> '
		. esc_html__( 'Add the equivalent to your server config instead:', 'fw' )
		. '<pre style="white-space:pre-wrap;margin:6px 0">' . esc_html( FW_Extension_Asset_Optimizer::static_cache_nginx_snippet() ) . '</pre>';
}

// AVIF encoding needs PHP 8.1+ with GD built against libavif, or ImageMagick with AVIF
// support, and plenty of hosting has neither. Say so on the screen rather than letting
// the switch look like it works and quietly do nothing.
$fw_ao_avif_desc = '';
if ( class_exists( 'FW_AO_Avif' ) && ! FW_AO_Avif::supported() ) {
	$fw_ao_avif_desc = '<strong>' . esc_html( FW_AO_Avif::unsupported_reason() ) . '</strong><br><br>';
}

// The page-cache box opens with the whole set-up, in order, with a link for each
// step: the settings below only make sense once the reader knows there is a part to
// do on the CDN's side as well.
$fw_ao_edge_link = function ( $url, $text ) {
	return '<a href="' . esc_url( $url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $text ) . '</a>';
};
$fw_ao_edge_intro = '<p>' . esc_html__( 'WordPress builds every page again for every visitor, which is the one-to-three-second wait before a page starts to appear. With this on, Cloudflare keeps a copy of each page and answers from a server near the visitor instead.', 'fw' ) . '</p>'
	. '<p><strong>' . esc_html__( 'This works with Cloudflare only (the free plan is enough), and your domain must already run through it.', 'fw' ) . '</strong> '
	. esc_html__( 'Other CDNs need a developer to connect them with a filter; see the guide.', 'fw' ) . '</p>'
	. '<ol style="margin:.6em 0 .6em 1.4em">'
	. '<li>' . sprintf( /* translators: %s: link */ esc_html__( 'Create an API token (%s): Create token, then "Start from scratch" and "Start with a Zone policy". Choose Specific zone and this domain, open "Cache & Performance" and tick Cache Purge: Purge. Nothing else. Create it and paste it below.', 'fw' ), $fw_ao_edge_link( 'https://dash.cloudflare.com/profile/api-tokens', __( 'Cloudflare › My Profile › API Tokens', 'fw' ) ) ) . '</li>'
	. '<li>' . sprintf( /* translators: %s: link */ esc_html__( 'Copy the Zone ID (%s) and paste it below.', 'fw' ), $fw_ao_edge_link( 'https://dash.cloudflare.com/?to=/:account/:zone', __( 'your domain › Overview', 'fw' ) ) ) . '</li>'
	. '<li>' . esc_html__( 'Switch the page cache on, save, then edit and save any page. The status line under this form should say "last cleared".', 'fw' ) . '</li>'
	. '<li>' . sprintf( /* translators: 1: link to cache rules, 2: link to the guide */ esc_html__( 'Last, add one Cache Rule in Cloudflare (%1$s) that allows pages to be cached. The exact rule to paste is in %2$s.', 'fw' ), $fw_ao_edge_link( 'https://dash.cloudflare.com/?to=/:account/:zone/caching/cache-rules', __( 'your domain › Caching › Cache Rules', 'fw' ) ), $fw_ao_edge_link( 'https://docs.unysonplus.com/extensions/asset-optimizer/cdn-page-cache', __( 'the step-by-step guide', 'fw' ) ) ) . '</li>'
	. '</ol>';

$options = array(
	/** Filters options inserted before the asset-optimizer settings tabs so extensions can prepend their own settings fields. */
	apply_filters( 'fw:ext:asset-optimizer:settings-options:before', array() ),

	'tab_general' => array(
		'type'    => 'tab',
		'title'   => __( 'General', 'fw' ),
		'options' => array(
			'general_box' => array(
				'title'   => __( 'Combining', 'fw' ),
				'type'    => 'box',
				'options' => array(
					'group_general_box' => array(
						'type'    => 'group',
						'options' => array(
							'general_intro' => array(
								'type'  => 'html',
								'label' => false,
								'desc'  => false,
								'html'  => '<p>' . esc_html__( 'The master switches, and where the optimizer is allowed to run. Each kind of work has its own tab: CSS, JavaScript, Images, Caching and Navigation.', 'fw' ) . '</p>',
							),
							'combine_css' => array(
								'type'  => 'switch',
								'label' => __( 'Combine CSS', 'fw' ),
								'desc'  => __( 'Master switch for CSS combining. Turn off to serve stylesheets separately without touching your per-file selections on the CSS tab.', 'fw' ),
								'value' => true,
							),
							'combine_js' => array(
								'type'  => 'switch',
								'label' => __( 'Combine JavaScript', 'fw' ),
								'desc'  => __( 'Master switch for JavaScript combining. Turn off to serve scripts separately without touching your per-file selections on the JavaScript tab.', 'fw' ),
								'value' => true,
							),
						),
					),
				),
			),
			'scope_box' => array(
				'title'   => __( 'Where it runs', 'fw' ),
				'type'    => 'box',
				'options' => array(
					'group_scope_box' => array(
						'type'    => 'group',
						'options' => array(
							'logged_out_only' => array(
								'type'  => 'switch',
								'label' => __( 'Only for logged-out visitors', 'fw' ),
								'desc'  => __( 'Serve the combined files only to visitors. Logged-in users (you) get the un-combined assets — handy while editing, and it sidesteps admin-bar edge cases.', 'fw' ),
								'value' => false,
							),
							'exclude_urls' => array(
								'type'  => 'textarea',
								'label' => __( 'Exclude URLs', 'fw' ),
								'desc'  => __( 'One path per line — the combiner is skipped on matching pages (assets load un-combined there). Match is against the request path; use * as a wildcard. Examples: /cart/  /checkout*  *?no-combine=1', 'fw' ),
								'value' => '',
							),
						),
					),
				),
			),
		),
	),

	'tab_css' => array(
		'type'    => 'tab',
		'title'   => __( 'CSS', 'fw' ),
		'options' => array(
			'css_delivery_box' => array(
				'title'   => __( 'Delivery', 'fw' ),
				'type'    => 'box',
				'options' => array(
					'group_css_delivery_box' => array(
						'type'    => 'group',
						'options' => array(
							'css_scope' => array(
								'type'    => 'select',
								'label'   => __( 'CSS combining scope', 'fw' ),
								'desc'    => __( 'Site-wide (default): one shared stylesheet built from every stylesheet discovered across the site, reused on every page. A visitor who looks at more than one page downloads it once and the browser serves the rest from cache, so only the first page pays for it. Per-page: each page combines ONLY the stylesheets it actually uses into its own file — smaller on any single page, in exact document order, and it scores better on the “unused CSS” audits because a one-page test never sees the saving a shared bundle is for. Prefer per-page when most visitors land on one page and leave. JavaScript is always combined per-page.', 'fw' ),
								'no-validate' => true,
								'choices' => array(
									// The default comes first, as in every other select on this screen.
									'site'     => __( 'Site-wide (one shared bundle — default)', 'fw' ),
									'per_page' => __( 'Per-page (each page combines its own CSS)', 'fw' ),
								),
								'value'   => 'site',
							),
							'css_delivery' => array(
								'type'    => 'select',
								'label'   => __( 'CSS delivery', 'fw' ),
								'desc'    => __( 'Linked file (default): the combined CSS loads as a separate cached file, which the browser must download before it can paint. Inline: the combined CSS is printed in a style tag in the page head instead, so the first paint no longer waits on a second request (fixes the “render-blocking requests” insight). Best for small sites where most visitors land on one page. A bundle larger than 50 KB compressed always stays a linked file.', 'fw' ),
								'no-validate' => true,
								'choices' => array(
									'file'   => __( 'Linked file (default)', 'fw' ),
									'inline' => __( 'Inline in the page head — no render-blocking request', 'fw' ),
								),
								'value'   => 'file',
							),
							'critical_css' => array(
								'type'  => 'switch',
								'label' => __( 'Inline the first screen\'s CSS', 'fw' ),
								'desc'  => __( 'A linked stylesheet holds up the first paint: the browser will not draw anything until it has the whole file. Switching <em>CSS delivery</em> to <em>Inline</em> removes that wait, but only by putting the entire stylesheet inside every page, which costs more than it saves on a site people browse — and on a large stylesheet it is refused outright. This takes the middle path. The rules the first screen actually needs are put straight into the page, and the rest of the stylesheet is fetched afterwards without holding anything up, so it still gets cached and reused across pages. On a measured site the stylesheet was 338&nbsp;KB (91&nbsp;KB compressed) — far too big to inline whole, while the part the first screen needed was a small fraction of it. <strong>Off by default, and check it before relying on it:</strong> which rules the first screen needs is worked out from the order of the page\'s own markup, not by drawing the page, so a layout whose main content sits late in the source can flash unstyled for an instant before the rest arrives. Load a few pages and watch the top of the screen as they appear. Requires <em>CSS delivery: Linked file</em>, and works best with <em>Remove unused CSS</em> on.', 'fw' ),
								'value' => false,
							),
							'inline_small_css' => array(
								'type'  => 'switch',
								'label' => __( 'Inline small leftover stylesheets', 'fw' ),
								'desc'  => __( 'Combining cannot reach every stylesheet. Some elements load their styling only on the pages that use it — which is the right thing to do, and it leaves those files outside the bundle. Each one is then its own request that the browser waits for before drawing, and at a kilobyte apiece the waiting, not the downloading, is the whole cost. On a measured page four such files of about a kilobyte each were holding up the first paint by an estimated 380&nbsp;ms between them. This puts their contents straight into the page where the link was, so they cost nothing to fetch. Only small files are moved, with a limit on the total per page, and anything scoped to a particular medium such as print is left alone. Independent of <em>CSS delivery</em> — it tidies up whatever is left over after the rest has been bundled.', 'fw' ),
								'value' => true,
							),
							'hoist_late_styles' => array(
								'type'  => 'switch',
								'label' => __( 'Move late CSS into the head', 'fw' ),
								'desc'  => __( 'Some elements write their own CSS while the page is being built, and it ends up at the bottom of the page &mdash; after the browser has already drawn them. Rules that decide how wide an element is, or whether it is centred, then arrive too late, and the element visibly jumps into place. On a measured page the hero was drawn against the left edge and then jumped 360 pixels across when its CSS finally loaded; that single jump accounted for the entire layout-shift score on that page. Switching this on collects those blocks and puts them in the page head, where they belong, so everything is drawn in its final position the first time. The page looks exactly the same once loaded &mdash; it just stops moving while it gets there.', 'fw' ),
								'value' => false,
							),
							'local_fonts' => array(
								'type'  => 'switch',
								'label' => __( 'Host web fonts on this site', 'fw' ),
								'desc'  => __( 'Keep a copy of the fonts your pages take from a font service (Google Fonts or Bunny Fonts) on your own site, and serve that copy. A font from a service costs a visitor a stylesheet on the service\'s server, then a connection to a second server, and only then the font files; from your own site the list of fonts is part of the page, the files come over the connection that is already open, and the one or two fonts the first screen needs are requested before anything else. Visitors\' browsers also stop contacting the font service at all. <strong>How it works:</strong> the first view of a page after switching this on still uses the service, and the copy is made in the background; views after that use it. The copy is renewed every 90 days, and <em>Clear cache</em> on this screen removes it so it is made again. <strong>Worth knowing:</strong> fonts linked as a stylesheet are covered, and so is a font service named with <code>@import</code> in a style block of the page or in a stylesheet this optimizer combines or trims. An <code>@import</code> inside a stylesheet it does not process, or a font loaded by a script, is left as it is. If your site is in a language that is not written in Latin letters, check the first screen: the fonts requested early are chosen from the site language.', 'fw' ),
								'value' => false,
							),
							'async_font_css' => array(
								'type'  => 'switch',
								'label' => __( 'Load web-font stylesheets without blocking', 'fw' ),
								'desc'  => __( 'A stylesheet linked from a font service is a render-blocking request to another server: the browser waits for it before drawing anything, and all it contains is the list of font files. With this on, that stylesheet is fetched in the background and applied when it arrives, so the page is drawn straight away in the fallback font and switches to the real one a moment later. On a measured phone test the font stylesheet alone held the first paint back by 750 ms. <strong>Worth knowing:</strong> the text is briefly shown in the fallback font on a first visit, which can nudge a line break; if that swap bothers you more than the wait did, leave this off. Stylesheets that are already loaded this way are left alone, and readers without JavaScript still get the fonts.', 'fw' ),
								'value' => false,
							),
							'font_display_swap' => array(
								'type'  => 'switch',
								'label' => __( 'Show text while fonts load', 'fw' ),
								'desc'  => __( 'Add <code>font-display: swap</code> to every font in the combined stylesheet that does not choose a display mode itself. Without it a browser hides text set in a font that is still downloading, for up to three seconds on a slow connection; with it the text is drawn at once in the fallback font. This is the fix for the "Font display" finding in speed tests, which is most often caused by an icon font. <strong>Worth knowing:</strong> icons from an icon font can show as empty boxes for a moment on a first visit, until the font arrives. Fonts that already set a display mode are not changed. The combined file is rebuilt on the next page view after saving.', 'fw' ),
								'value' => false,
							),
							'lazy_render' => array(
								'type'  => 'switch',
								'label' => __( 'Render off-screen sections later', 'fw' ),
								'desc'  => __( 'Let the browser skip the layout and painting of page-builder sections below the first screen until the visitor scrolls near them. On a long page this is a large share of the work a phone does before it can respond. The first two sections are always drawn. A section that overlaps its neighbour, pins while scrolling or has a sticky part can opt out with the CSS class <code>no-lazy-render</code>. After switching it on, scroll a few long pages and check nothing is cut off at a section\'s edge.', 'fw' ),
								'value' => false,
							),
							'drop_emoji' => array(
								'type'  => 'switch',
								'label' => __( 'Drop the emoji script', 'fw' ),
								'desc'  => __( 'WordPress adds a small script and stylesheet to every page that redraw emoji as images, for browsers too old to show them. Every current browser and phone draws emoji by itself, so the script is one more thing each visitor loads for nothing. Switching this on removes it from the public site, the feeds and outgoing email. Emoji in your content still show, drawn by the visitor\'s own device.', 'fw' ),
								'value' => false,
							),
							'drop_admin_assets' => array(
								'type'  => 'switch',
								'label' => __( 'Drop admin-only stylesheets', 'fw' ),
								'desc'  => __( 'WordPress loads the icon font it uses for its own dashboard — <code>dashicons</code>, about 36&nbsp;KB — on the public site as well, where not one of its icons is ever drawn. It is a render-blocking request that every visitor waits for and none of them benefits from. The same goes for the editor and page-builder panel styles, which only exist inside wp-admin. Switching this on stops them being requested on the front end. It is left alone while the admin toolbar is on screen, because the toolbar genuinely uses those icons, so what you see while logged in is unchanged — log out, or use a private window, to see the difference. Independent of <em>Combine CSS</em>: those files were already kept out of the combined stylesheet, but keeping them out of the bundle still left the browser fetching them separately, which is the request this removes.', 'fw' ),
								'value' => false,
							),
						),
					),
				),
			),
			'css_unused_box' => array(
				'title'   => __( 'Unused CSS', 'fw' ),
				'type'    => 'box',
				'options' => array(
					'group_css_unused_box' => array(
						'type'    => 'group',
						'options' => array(
							'purge_css' => array(
								'type'  => 'switch',
								'label' => __( 'Remove unused CSS', 'fw' ),
								'desc'  => __( 'Strip rules nothing on the page can use. A typical page uses under 15% of the CSS it downloads; on measured sites this halves the combined file. Each page gets its own purged copy, generated on its first view and cached afterwards. <strong>Off by default, and worth testing before you rely on it:</strong> a rule removed in error shows up as a wrong hover state or a broken menu rather than an error, so after switching it on, click through a few pages — open the menu, expand an accordion, hover the buttons. Anything that looks wrong can be protected with the safelist below. Requires <em>Combine CSS</em> on. Pairs well with <em>CSS delivery: Inline</em>: once the stylesheet has been trimmed it is usually small enough to put straight into the page, which removes the render-blocking request altogether.', 'fw' ),
								'value' => false,
							),
							'purge_safelist' => array(
								'type'  => 'textarea',
								'label' => __( 'Never remove (safelist)', 'fw' ),
								'desc'  => __( 'One entry per line: any selector containing the text is kept. Wrap in slashes for a regular expression, e.g. <code>/^\\.promo-/</code>. Common state classes (<code>is-</code>, <code>has-</code>, <code>active</code>, <code>open</code>…), all hover/focus rules, animation and slider classes, and the Animation Engine are already protected — add entries here only for class names your own code adds with JavaScript.', 'fw' ),
								'value' => '',
							),
						),
					),
				),
			),
			'css_box' => array(
				'title'   => __( 'CSS Files', 'fw' ),
				'type'    => 'box',
				'options' => array(
					'group_css_box' => array(
						'type'    => 'group',
						'options' => array(
							'css_intro' => array(
								'type'  => 'html',
								'label' => false,
								'desc'  => false,
								'html'  => $css_intro,
							),
							'css_handles' => array(
								'type'    => 'checkboxes',
								'label'   => __( 'Stylesheets to combine', 'fw' ),
								'desc'    => __( 'Checked = merged into one file. Unchecked = left as a separate request.', 'fw' ),
								'choices' => $css_choices,
								'value'   => $css_defaults,
							),
						),
					),
				),
			),
		),
	),

	'tab_js' => array(
		'type'    => 'tab',
		'title'   => __( 'JavaScript', 'fw' ),
		'options' => array(
			'js_options_box' => array(
				'title'   => __( 'Combined script', 'fw' ),
				'type'    => 'box',
				'options' => array(
					'group_js_options_box' => array(
						'type'    => 'group',
						'options' => array(
							'js_defer' => array(
								'type'  => 'switch',
								'label' => __( 'Defer combined script', 'fw' ),
								'desc'  => __( 'Add the `defer` attribute to the combined bundle so it loads without blocking page render. Safe because the bundle is self-contained and dependency-ordered. Leave off if you notice timing issues with scripts left out of the bundle.', 'fw' ),
								'value' => true,
							),
							'js_minify' => array(
								'type'  => 'switch',
								'label' => __( 'Minify combined script', 'fw' ),
								'desc'  => __( 'Strip comments and redundant whitespace from the combined bundle. Conservative (string/template/regex-aware, preserves line breaks for safety). On by default; turn off only if you hit an issue with an already-minified third-party script you have combined.', 'fw' ),
								'value' => true,
							),
							'js_source_map' => array(
								'type'  => 'switch',
								'label' => __( 'Record which script each line came from', 'fw' ),
								'desc'  => __( 'Combining JavaScript into one file makes performance reports hard to act on: a browser that blames a slow function reports a line number in the <em>combined</em> file, which belongs to no script anyone wrote, so there is no way to tell whose code it is. Switching this on writes a small companion file next to the bundle listing which script occupies which lines, so a reported line can be traced back to the file it came from. <strong>For diagnosis, not for everyday use:</strong> it changes how the bundle is assembled (each script is shrunk on its own rather than all together), so leave it off unless you are chasing something. The companion file is public, and names script paths relative to your WordPress folder.', 'fw' ),
								'value' => false,
							),
						),
					),
				),
			),
			'js_box' => array(
				'title'   => __( 'JavaScript Files', 'fw' ),
				'type'    => 'box',
				'options' => array(
					'group_js_box' => array(
						'type'    => 'group',
						'options' => array(
							'js_intro' => array(
								'type'  => 'html',
								'label' => false,
								'desc'  => false,
								'html'  => $js_intro,
							),
							'js_handles' => array(
								'type'    => 'checkboxes',
								'label'   => __( 'Scripts to combine', 'fw' ),
								'desc'    => __( 'Checked = merged into one footer file. Unchecked = left as a separate request. Unsafe scripts are skipped automatically.', 'fw' ),
								'choices' => $js_choices,
								'value'   => $js_defaults,
							),
						),
					),
				),
			),
			'js_delay_box' => array(
				'title'   => __( 'Delay scripts', 'fw' ),
				'type'    => 'box',
				'options' => array(
					'group_js_delay_box' => array(
						'type'    => 'group',
						'options' => array(
							'delay_js_intro' => array(
								'type'  => 'html',
								'label' => false,
								'desc'  => false,
								'html'  => $delay_intro,
							),
							'delay_js' => array(
								'type'  => 'switch',
								'label' => __( 'Delay scripts', 'fw' ),
								'desc'  => __( 'Hold the scripts chosen below back until the visitor interacts with the page or the time below has passed. Nothing is delayed until you choose it.', 'fw' ),
								'value' => false,
							),
							'delay_js_seconds' => array(
								'type'    => 'select',
								'label'   => __( 'Start them after', 'fw' ),
								'desc'    => __( 'How long after the page has finished loading the delayed scripts start if the visitor has done nothing. A scroll, tap or key press starts them at once. A visitor who leaves before they start is not seen by them, so a visitor counter reads slightly lower with a longer wait.', 'fw' ),
								'choices' => array(
									'2'  => __( '2 seconds', 'fw' ),
									'3'  => __( '3 seconds', 'fw' ),
									'4'  => __( '4 seconds', 'fw' ),
									'5'  => __( '5 seconds', 'fw' ),
									'8'  => __( '8 seconds', 'fw' ),
									'10' => __( '10 seconds', 'fw' ),
									'0'  => __( 'Only when the visitor interacts', 'fw' ),
								),
								'value'   => '4',
							),
							'delay_js_scripts' => array(
								'type'    => 'checkboxes',
								'label'   => __( 'Scripts to delay', 'fw' ),
								'desc'    => __( 'Checked = held back. Unchecked = loaded with the page as usual.', 'fw' ),
								'choices' => $delay_choices,
								'value'   => $delay_values,
							),
							'delay_js_extra' => array(
								'type'  => 'textarea',
								'label' => __( 'Also delay', 'fw' ),
								'desc'  => __( 'For a script that is not in the list. One per line: part of the script\'s address, or a word that appears in an inline script\'s code. Any script that contains it is delayed.', 'fw' ),
								'value' => '',
							),
						),
					),
				),
			),
		),
	),

	'tab_images' => array(
		'type'    => 'tab',
		'title'   => __( 'Images', 'fw' ),
		'options' => array(
			'images_formats_box' => array(
				'title'   => __( 'Modern formats', 'fw' ),
				'type'    => 'box',
				'options' => array(
					'group_images_formats_box' => array(
						'type'    => 'group',
						'options' => array(
							'webp_images' => array(
								'type'  => 'switch',
								'label' => __( 'Serve WebP images', 'fw' ),
								'desc'  => __( 'Make a WebP copy of every uploaded JPG / PNG (and each of its sizes and crops) and show visitors the WebP instead: usually 25–80% smaller for the same look. The originals are kept untouched, so turning this off simply goes back to them. Existing images are converted gradually as pages are viewed.', 'fw' ),
								'value' => true,
							),
							'webp_quality' => array(
								'type'       => 'slider',
								'label'      => __( 'WebP quality', 'fw' ),
								'desc'       => __( 'How hard to compress the WebP copies made for <em>Serve WebP images</em>. This is a separate control from <em>Image quality</em> above, because WebP and JPEG are not comparable at the same number — WebP holds up better, so it can be set lower for the same apparent result. <strong>80 is the default and is a safe place to stay</strong>; around 70 is noticeably smaller and still hard to fault on a photograph; below about 65 the difference starts to show on skies and smooth gradients, so look at an image you care about before keeping it. Changing this re-makes the copies the next time each image is shown, so the saving appears gradually rather than all at once. Only applies where the WebP copy actually comes out smaller than the original — if it does not, the original is kept.', 'fw' ),
								'value'      => 80,
								'properties' => array(
									'min'  => 40,
									'max'  => 100,
									'step' => 1,
								),
							),
							'avif_images' => array(
								'type'  => 'switch',
								'label' => __( 'Serve AVIF images', 'fw' ),
								'desc'  => $fw_ao_avif_desc . __( 'Also make an AVIF copy of every image and offer it to browsers that can show it: on a measured photograph, JPEG at quality 82 was 100.8&nbsp;KB, WebP at 80 was 61.0&nbsp;KB and <strong>AVIF at 60 was 43.9&nbsp;KB</strong> &mdash; 28% under the WebP, so it is worth having even with <em>Serve WebP images</em> already on. The two work together: where an AVIF copy exists the browser takes it, where it does not the WebP is used, and where neither exists the original is. <strong>Conversion runs in the background, not as pages are viewed</strong>, and that difference is deliberate: AVIF took 1,787&nbsp;ms to encode against WebP\'s 65&nbsp;ms, about 27 times longer, so doing it during a page view the way WebP does would add roughly seven seconds to a visitor\'s load. Instead new uploads are queued, a job every five minutes converts for about twenty seconds, and the front end only ever serves a copy that already exists &mdash; so a site catches up over hours and nobody waits for it. Images are served through a <code>&lt;picture&gt;</code> element rather than by swapping the URL, because AVIF support is not universal the way WebP\'s is (Safari only added it in 16.4); the browser chooses, and the HTML stays the same for everyone so the page is still safe to cache. To convert a large library now instead of waiting, run <code>wp fw-ao avif</code>. Your originals are never touched.', 'fw' ),
								'value' => false,
							),
							'avif_quality' => array(
								'type'       => 'slider',
								'label'      => __( 'AVIF quality', 'fw' ),
								'desc'       => __( 'How hard to compress the AVIF copies. <strong>AVIF numbers are not JPEG or WebP numbers</strong> &mdash; 60 here looks roughly like WebP at 80, which is why the default sits lower rather than matching it. 60 is the default and a safe place to stay. Changing this marks the copies already on disk out of date; the background job re-makes them over its next few runs, so the change appears gradually. Only applies where the AVIF copy actually comes out smaller than the file it would replace &mdash; with <em>Serve WebP images</em> on, that means it has to beat the WebP, not the original.', 'fw' ),
								'value'      => 60,
								'properties' => array(
									'min'  => 30,
									'max'  => 90,
									'step' => 1,
								),
							),
						),
					),
				),
			),
			'images_sizes_box' => array(
				'title'   => __( 'Sizes and quality', 'fw' ),
				'type'    => 'box',
				'options' => array(
					'group_images_sizes_box' => array(
						'type'    => 'group',
						'options' => array(
							'image_quality' => array(
								'type'       => 'slider',
								'label'      => __( 'Image quality', 'fw' ),
								'desc'       => __( 'How hard to compress the cropped images the theme generates. Lower means smaller files. <strong>82 matches the WordPress default</strong> and is a safe place to stay; 80 is a little smaller again and hard to tell apart; below about 75 the difference starts to show on photographs, so check one you care about before keeping it. Changing this re-makes each crop the next time it is shown, so the saving appears gradually rather than all at once. PNG images are unaffected — PNG is lossless, so there is no quality to trade.', 'fw' ),
								'value'      => 82,
								'properties' => array(
									'min'  => 40,
									'max'  => 100,
									'step' => 1,
								),
							),
							'generate_image_sizes' => array(
								'type'  => 'switch',
								'label' => __( 'Generate missing image sizes', 'fw' ),
								'desc'  => __( 'Make the in-between sizes for images that do not have them, so the browser can pick a file that suits the space it is filling rather than always taking the full-size original. Images imported by the Site Converter are the usual case: it generates only two sizes on purpose, because resizing is the slowest part of a conversion. On a measured page the result was a 1024-pixel-wide slot downloading the 1440-wide original at 91.9 KB; with the missing sizes in place the browser took the 1024-wide file at 67.7 KB instead &mdash; <strong>26% less for exactly the same picture</strong>. The work is done a little at a time as pages are viewed (one image per view), so nothing stalls, and a busy page catches up over its next few visits. An image that cannot be processed is marked and not retried.', 'fw' ),
								'value' => true,
							),
							'responsive_content_images' => array(
								'type'  => 'switch',
								'label' => __( 'Responsive sizes for hand-written images', 'fw' ),
								'desc'  => __( 'WordPress only offers the browser a choice of sizes for images it placed itself. An image typed as plain HTML (in a Code Block, a template or pasted markup) is always downloaded at full size, however small the space it fills. With this on, each such image that comes from the Media Library gets the sizes WordPress already made, and the browser takes the one that fits: on a measured page a 1600-pixel screenshot shown 570 pixels wide went from 68&nbsp;KB to 14&nbsp;KB. Only lazy-loaded images are changed (<code>loading="lazy"</code>), so the main image at the top of the page is left alone, and only when the address is the full-size original. Browsers that cannot pick by layout width keep getting the full-size file, as before.', 'fw' ),
								'value' => true,
							),
							'image_dimensions' => array(
								'type'  => 'switch',
								'label' => __( 'Reserve space for images without a size', 'fw' ),
								'desc'  => __( 'An image written without its width and height takes up no room until its file arrives, and then pushes everything below it down the page. That jump is what PageSpeed reports as "Image elements do not have explicit width and height". With this on, each such image whose file is on this site is given its real proportions, so the browser keeps the right space free from the start. The proportions are added as a CSS <code>aspect-ratio</code>, not as a height, so a picture can never be stretched by it, and only as a default: where your design crops a picture to a shape of its own, the design wins. Images that already have a height, and images hosted on another site, are left as they are.', 'fw' ),
								'value' => true,
							),
						),
					),
				),
			),
			'images_loading_box' => array(
				'title'   => __( 'Loading', 'fw' ),
				'type'    => 'box',
				'options' => array(
					'group_images_loading_box' => array(
						'type'    => 'group',
						'options' => array(
							'preload_lcp_image' => array(
								'type'  => 'switch',
								'label' => __( 'Preload the hero image', 'fw' ),
								'desc'  => __( 'Tell the browser about the page\'s main image straight away, instead of leaving it to find it after the stylesheet has downloaded and the layout is built. This does not make anything smaller — it changes the <em>order</em> things are fetched, which is usually where a slow "largest contentful paint" actually comes from. The hero is taken to be the first reasonably-sized image after your header, skipping logos and icons. Lazy images are deliberately <em>included</em> in that search, because the page builder marks every image lazy &mdash; including the one in your hero, which is exactly the element the score is measured on. Its <code>loading="lazy"</code> is removed. If no suitable image is found, nothing is added.', 'fw' ),
								'value' => true,
							),
							'warm_images' => array(
								'type'  => 'switch',
								'label' => __( 'Load below-the-fold images early', 'fw' ),
								'desc'  => __( 'Fetch the remaining images on the page once it has finished loading, instead of waiting for the reader to scroll to each one. A lazy image is not requested until the reader comes near it, so on a long page the picture drops into an empty slot a beat after the text — which reads as a slow site even when the file is tiny. On a measured page the first content image was not even <em>requested</em> until 13.9 seconds in, yet took 175&nbsp;ms to arrive: the wait was never the download, it was that nothing had asked for it yet. This fills that gap — after the page loads, during an idle moment, the remaining images are fetched one at a time so they are already in cache by the time anyone scrolls. It is deliberately cautious: Save-Data and 2G visitors are skipped entirely, only one image is in flight at a time so it never competes with anything you are waiting for, and it stops after 24 images. <strong>Worth knowing before you switch it on:</strong> this spends bandwidth on images a visitor may never scroll to, and it will usually make your PageSpeed score slightly <em>worse</em>, not better. The warmer starts after the page’s load event whether or not anyone scrolls, so an audit does download those images inside its measurement window even though Lighthouse never scrolls — on a measured site it turned a 0.7&nbsp;MB phone page load into about 2&nbsp;MB. Turn it on for readers on a long, image-heavy page, not for the number, and leave it off on a page whose images are large.', 'fw' ),
								'value' => false,
							),
						),
					),
				),
			),
		),
	),

	'tab_caching' => array(
		'type'    => 'tab',
		'title'   => __( 'Caching', 'fw' ),
		'options' => array(
			'cache_browser_box' => array(
				'title'   => __( 'Browser cache', 'fw' ),
				'type'    => 'box',
				'options' => array(
					'group_cache_browser_box' => array(
						'type'    => 'group',
						'options' => array(
							'static_cache_headers' => array(
								'type'  => 'switch',
								'label' => __( 'Browser cache for static files', 'fw' ),
								'desc'  => $fw_ao_static_cache_desc . __( 'Ask browsers to keep images, fonts, scripts and stylesheets for a year instead of re-checking them on every visit. This only affects <strong>repeat</strong> visits — a first-time visitor downloads everything either way — so treat it as a small, free win rather than a fix for a slow page. The generated files this extension makes are already cached this way; switching this on extends the same policy to your uploads, plugins and themes and to the scripts WordPress itself ships by adding a block to <code>wp-content/.htaccess</code> and <code>wp-includes/.htaccess</code> (anything already in those files is left alone, and turning this off removes only the block it added). Plugin and theme files carry a version in their URL that changes when they update, and WordPress never reuses an upload filename, so a normal update cannot leave anyone looking at a stale file. The one case to know about: if you replace a file in place — over FTP, or with a "replace media" plugin — people who already have it keep the old one until a hard refresh. Needs Apache or LiteSpeed; on nginx the rule belongs in your server config instead.', 'fw' ),
								'value' => false,
							),
						),
					),
				),
			),
			'cache_cdn_box' => array(
				'title'   => __( 'Cloudflare page cache', 'fw' ),
				'type'    => 'box',
				'options' => array(
					'group_cache_cdn_box' => array(
						'type'    => 'group',
						'options' => array(
							'edge_cache_intro' => array(
								'type'  => 'html',
								'label' => false,
								'desc'  => false,
								'html'  => $fw_ao_edge_intro,
							),
							'edge_cache' => array(
								'type'  => 'switch',
								'label' => __( 'Cloudflare page cache', 'fw' ),
								'desc'  => __( 'Mark pages as cacheable for Cloudflare, and clear its copies automatically whenever you save a page, a menu, Theme Settings or anything else visitors can see. Pages are marked only when they are the same for everyone: never for logged-in users, for anyone with a cart, a comment or a password-protected page open, for search results, or for addresses with a query string. Do the steps above in order; switching this on before the Cloudflare rule exists changes nothing.', 'fw' ),
								'value' => false,
							),
							'edge_cache_ttl' => array(
								'type'    => 'select',
								'label'   => __( 'Keep pages for', 'fw' ),
								'desc'    => __( 'How long the CDN may answer with its copy before asking WordPress again. Saving content clears the copy early, so this only matters for things that change by themselves (a "latest posts" list filled by a scheduled post is covered; a countdown rendered on the server is not). Eight hours is the limit: forms carry a security code that expires after that.', 'fw' ),
								'no-validate' => true,
								'choices' => array(
									'14400' => __( '4 hours (default)', 'fw' ),
									'1800'  => __( '30 minutes', 'fw' ),
									'3600'  => __( '1 hour', 'fw' ),
									'28800' => __( '8 hours', 'fw' ),
								),
								'value'   => '14400',
							),
							'edge_cache_token' => array(
								'type'  => 'password',
								'label' => __( 'Cloudflare API token', 'fw' ),
								'desc'  => sprintf(
									/* translators: %s: link to the API tokens page */
									__( 'Create it at %s: Create token, <strong>Start from scratch</strong>, <strong>Start with a Zone policy</strong>, Specific zone = this domain, then under Cache &amp; Performance tick <strong>Cache Purge: Purge</strong>. None of the ready-made templates in that list is needed. It can then do one thing only, clear this site\'s cache. Not the Global API Key, and not your Cloudflare password. Can also be set in wp-config.php as FW_AO_CDN_TOKEN, which keeps it out of the database.', 'fw' ),
									'<a href="https://dash.cloudflare.com/profile/api-tokens" target="_blank" rel="noopener noreferrer">dash.cloudflare.com/profile/api-tokens</a>'
								),
								'attr'  => array( 'autocomplete' => 'new-password', 'data-lpignore' => 'true', 'data-1p-ignore' => 'true' ),
								'value' => '',
							),
							'edge_cache_zone' => array(
								'type'  => 'text',
								'label' => __( 'Cloudflare zone ID', 'fw' ),
								'desc'  => sprintf(
									/* translators: %s: link to the domain overview */
									__( '32 letters and digits. Open %s, pick the domain, and copy <strong>Zone ID</strong> from the API section at the bottom right of its Overview page. It is not a user name; if your browser fills one in here, clear it. Can also be set in wp-config.php as FW_AO_CDN_ZONE.', 'fw' ),
									'<a href="https://dash.cloudflare.com/?to=/:account/:zone" target="_blank" rel="noopener noreferrer">' . esc_html__( 'your domain in Cloudflare', 'fw' ) . '</a>'
								),
								'attr'  => array( 'autocomplete' => 'off', 'data-lpignore' => 'true', 'data-1p-ignore' => 'true', 'spellcheck' => 'false' ),
								'value' => '',
							),
							'edge_cache_warm' => array(
								'type'  => 'switch',
								'label' => __( 'Warm pages after a clear', 'fw' ),
								'desc'  => __( 'After each cache clear, fetch your main pages again in the background, so the first visitor does not wait for WordPress to rebuild them. It fetches the home page and every page linked from your menus (30 at most), about half a minute after the clear, a few at a time. Several saves in a row cause one warm-up, not one each. The combined files and each page\'s own stylesheet are rebuilt for everyone; Cloudflare\'s stored copy is refilled at its location nearest your server, and at all of them when Tiered Cache is on in Cloudflare. It needs WordPress\'s scheduler (WP-Cron), which starts on the next visit to the site, and a server that is allowed to request its own address. The status line under this form shows how the last run went.', 'fw' ),
								'value' => false,
							),
							'edge_cache_warm_urls' => array(
								'type'  => 'textarea',
								'label' => __( 'Also warm', 'fw' ),
								'desc'  => __( 'Extra pages to fetch, one per line, for important pages that are not in a menu (a landing page, a popular post). A path such as <code>/pricing/</code> or a full address on this site. Addresses on another site, and addresses with a query string, are skipped.', 'fw' ),
								'attr'  => array( 'rows' => 4, 'spellcheck' => 'false', 'placeholder' => "/pricing/\n/landing-page/" ),
								'value' => '',
							),
						),
					),
				),
			),
		),
	),

	'tab_navigation' => array(
		'type'    => 'tab',
		'title'   => __( 'Navigation', 'fw' ),
		'options' => array(
			'navigation_box' => array(
				'title'   => __( 'Instant navigation', 'fw' ),
				'type'    => 'box',
				'options' => array(
					'group_navigation_box' => array(
						'type'    => 'group',
						'options' => array(
							'speculative_mode' => array(
								'type'    => 'select',
								'label'   => __( 'Instant navigation', 'fw' ),
								'desc'    => __( 'Load the next page <em>before</em> it is clicked. Hover or begin a click on an internal link and the browser quietly fetches that page in the background, so the click lands on something already in memory — the trick that makes a React site feel instant, applied to a normal WordPress site. <strong>Prefetch</strong> fetches the HTML only; nothing on the page runs, so it is safe on any site and is the right first choice. <strong>Prerender</strong> goes further and renders the page completely in a hidden tab, which can make a click feel like it took no time at all — but the page really does run, so its scripts execute, its scroll animations may start and finish unseen, and analytics can count a visit nobody made. Test prerender before relying on it, especially with scroll-triggered motion. <strong>Auto</strong> leaves the decision to WordPress, which currently prefetches conservatively. Only Chromium browsers act on this today; Safari and Firefox simply navigate as they always did, so there is no downside to leaving it on. WordPress switches the whole feature off for logged-in users and for sites without pretty permalinks, so you will not see it while editing — check it in a logged-out window.', 'fw' ),
								'no-validate' => true,
								'choices' => array(
									// Auto first, then from the least to the most the browser does, the same
									// order as "How early to start" below.
									'auto'      => __( 'Auto — leave it to WordPress', 'fw' ),
									'off'       => __( 'Off — never speculate', 'fw' ),
									'prefetch'  => __( 'Prefetch — fetch the next page early (default, safe)', 'fw' ),
									'prerender' => __( 'Prerender — render it fully in advance (fastest; test first)', 'fw' ),
								),
								'value'   => 'prefetch',
							),
							'speculative_eagerness' => array(
								'type'    => 'select',
								'label'   => __( 'How early to start', 'fw' ),
								'desc'    => __( 'How keen the browser should be. <strong>Conservative</strong> waits until the mouse goes down on a link — the click is already happening, so almost nothing is wasted, and it still removes most of the wait. <strong>Moderate</strong> starts after the pointer rests on a link for about 200ms, which usually means the page is ready by the time the click registers. <strong>Eager</strong> starts as soon as a link looks likely, which is the fastest and also the most wasteful: every page fetched and not visited is bandwidth your host paid for, and with <em>Prerender</em> it is a full page render too. Start conservative, move to moderate if you want more, and keep eager for small sites with few outgoing links. <strong>In view</strong> does not wait for the pointer at all: once the page has loaded it fetches the menu links first, then every link on screen, then the links within one screen below, and more as the visitor scrolls, up to the 50 pages a browser keeps. It always fetches the HTML only; the link being pointed at is then handled as <em>Moderate</em> in the mode chosen above, so choose <em>Prerender</em> there to have that one page fully rendered. Use it only with a page cache or CDN in front of the site: without one, every fetched page is a full page built by your server. It is skipped for visitors on data saver or a very slow connection. The browser caps how many speculations it runs at once regardless of what you ask for.', 'fw' ),
								'no-validate' => true,
								'choices' => array(
									'auto'         => __( 'Auto — leave it to WordPress', 'fw' ),
									'conservative' => __( 'Conservative — on mouse-down', 'fw' ),
									'moderate'     => __( 'Moderate — after a short hover (default)', 'fw' ),
									'eager'        => __( 'Eager — as soon as a link looks likely', 'fw' ),
									'viewport'     => __( 'In view — every link on screen, before any hover (fastest)', 'fw' ),
								),
								'value'   => 'moderate',
							),
							'page_transitions' => array(
								'type'  => 'switch',
								'label' => __( 'Page transition', 'fw' ),
								'desc'  => __( 'Fade from one page to the next instead of showing a blank frame. Together with a page that is already loaded, this is what makes a click feel like it stayed on the same page: the header and anything else that is identical on both pages appears not to move at all. It is one CSS rule and no script, it works in current versions of Chrome, Edge, Safari and Firefox, and it is skipped for visitors who have asked their device for reduced motion. The browser drops the fade when the next page takes more than four seconds, so it pairs with the setting above. Leave it off if the Animation Engine page transitions module already animates your page changes.', 'fw' ),
								'value' => false,
							),
							'speculative_skip_sensitive' => array(
								'type'  => 'switch',
								'label' => __( 'Never speculate cart, checkout or account pages', 'fw' ),
								'desc'  => __( 'Keep shop and account pages out of it. WordPress already skips every link carrying a query string, which covers add-to-cart and logout links, but a cart or checkout page reached by a normal permalink is not covered and WooCommerce does not exclude it either. Fetching one starts a shopping session for a visitor who never went there; prerendering one also runs its scripts, which can fire a begin-checkout event or a stray page view. The pages are found from WooCommerce and Easy Digital Downloads directly rather than guessed from their slugs, so a renamed or translated checkout is still covered. Leave this on unless you have a specific reason not to — those pages are the ones nobody wants cached anyway.', 'fw' ),
								'value' => true,
							),
							'speculative_exclude' => array(
								'type'  => 'textarea',
								'label' => __( 'Never speculate these paths', 'fw' ),
								'desc'  => __( 'One path per line, each starting with a slash; <code>*</code> is a wildcard, and a pasted full URL is reduced to its path. Examples: <code>/cart/</code>, <code>/members/*</code>, <code>/downloads/*</code>. Use this for anything that <em>does</em> something when it is merely loaded — a download link, a one-click unsubscribe, a link that marks something read. WordPress already excludes wp-admin, <code>wp-*.php</code>, your uploads and theme folders, and every URL with a query string, so those need no entry. A single link can also opt out on its own by carrying <code>rel="nofollow"</code> or a <code>no-prefetch</code> / <code>no-prerender</code> class.', 'fw' ),
								'value' => '',
							),
						),
					),
				),
			),
		),
	),

	/** Filters options appended after the asset-optimizer settings tabs so extensions can add their own settings fields. */
	apply_filters( 'fw:ext:asset-optimizer:settings-options:after', array() ),
);
