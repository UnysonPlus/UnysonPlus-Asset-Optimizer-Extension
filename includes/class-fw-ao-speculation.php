<?php if ( ! defined( 'FW' ) ) {
	die( 'Forbidden' );
}

if ( ! class_exists( 'FW_AO_Speculation' ) ) :

	/**
	 * Instant navigation: the browser's Speculation Rules API.
	 *
	 * Clicking a link on a WordPress site costs a full navigation - a request, a PHP
	 * render (unless a page cache answers it), then the browser tearing down the
	 * document and parsing every stylesheet and script again. Single-page apps feel
	 * instant mostly because they never pay that, and because their routers fetch the
	 * next page before the click. Speculative loading is how a normal, server-rendered
	 * site gets the second half of that: the browser fetches - or, in 'prerender' mode,
	 * fully renders - a likely next page in the background, so the click lands on
	 * something already in memory.
	 *
	 * WordPress ships this in core (6.8+) and does the hard parts: it builds the rules,
	 * disables itself for logged-in users and for sites without pretty permalinks,
	 * excludes wp-admin and every URL carrying a query string, and honours rel=nofollow
	 * plus the .no-prefetch / .no-prerender opt-out classes. So this class deliberately
	 * does NOT reimplement any of that. It adds the two things core leaves to plugins:
	 *
	 * 1. The choice of mode and eagerness, as a setting rather than a code snippet.
	 * 2. Exclusions for pages where speculating is actively harmful. Core excludes
	 *    query-string URLs, which covers action links like ?add-to-cart=. It does not
	 *    cover a pretty permalink such as /cart/ or /my-account/orders/, and WooCommerce
	 *    does not exclude them either. Fetching those starts a session and can skew
	 *    analytics; prerendering them also runs their JavaScript.
	 *
	 * 3. An "In view" queue (eagerness 'viewport'): the links on screen are fetched
	 *    without waiting for a hover. See print_in_view_script().
	 * 4. A page transition between ordinary pages. See print_transition_css().
	 *
	 * Browser support is Chromium-only today. Everywhere else the rules are ignored and
	 * navigation is unchanged, so this is safe to leave on.
	 */
	class FW_AO_Speculation {

		/** Mode/eagerness for this request, as resolved from the settings. */
		private static $config = array();

		/** Extra path patterns from the settings textarea. */
		private static $custom_excludes = array();

		/** Whether to add the built-in commerce/account exclusions. */
		private static $skip_sensitive = true;

		/** Whether the "In view" queue is on (eagerness 'viewport'). */
		private static $in_view = false;

		/**
		 * @param string $mode      'auto' | 'prefetch' | 'prerender' | 'off'
		 * @param string $eagerness 'auto' | 'conservative' | 'moderate' | 'eager' | 'viewport'
		 * @param string $excludes  One path pattern per line.
		 * @param bool   $skip_sensitive
		 * @param bool   $transitions Animate between pages (cross-document view transitions).
		 */
		public static function init( $mode, $eagerness, $excludes = '', $skip_sensitive = true, $transitions = false ) {
			// The page transition is plain CSS and needs none of the API below.
			if ( $transitions ) {
				add_action( 'wp_head', array( __CLASS__, 'print_transition_css' ), 3 );
			}

			// Nothing to do on a WordPress without the API.
			if ( ! function_exists( 'wp_get_speculation_rules_configuration' ) ) {
				return;
			}

			// "In view" is ours, not a value the browser knows: links are fetched as
			// they come into view by print_in_view_script(), and the rule WordPress
			// prints handles the link being pointed at, at 'moderate'.
			if ( 'viewport' === $eagerness ) {
				self::$in_view = ( 'off' !== $mode );
				$eagerness     = 'moderate';
				if ( self::$in_view ) {
					add_action( 'wp_footer', array( __CLASS__, 'print_in_view_script' ), 30 );
				}
			}

			self::$config = array(
				'mode'      => (string) $mode,
				'eagerness' => (string) $eagerness,
			);
			self::$custom_excludes = self::parse_excludes( $excludes );
			self::$skip_sensitive  = (bool) $skip_sensitive;

			// 'auto' for both means core's own behaviour is already what is wanted, so
			// we stay out of the configuration filter entirely.
			if ( 'auto' !== self::$config['mode'] || 'auto' !== self::$config['eagerness'] ) {
				add_filter( 'wp_speculation_rules_configuration', array( __CLASS__, 'filter_configuration' ) );
			}
			add_filter( 'wp_speculation_rules_href_exclude_paths', array( __CLASS__, 'filter_exclude_paths' ), 10, 2 );
		}

		/**
		 * One pattern per line, '#' comments allowed, each normalised to a leading
		 * slash. Core prefixes these with the site's subdirectory itself.
		 */
		private static function parse_excludes( $raw ) {
			$out = array();
			foreach ( preg_split( '/[\r\n]+/', (string) $raw ) as $line ) {
				$line = trim( $line );
				if ( '' === $line || '#' === $line[0] ) {
					continue;
				}
				// A full URL is accepted and reduced to a site-root-relative path, since
				// that is what people copy out of a browser. Core would strip a
				// duplicated subdirectory itself, but normalising here keeps every
				// entry in this list in the same shape.
				if ( preg_match( '#^https?://#i', $line ) ) {
					$path = self::relative_path( $line );
					$line = '' === $path ? '/' : $path;
				}
				if ( '/' !== $line[0] ) {
					$line = '/' . $line;
				}
				$out[] = $line;
			}
			return array_values( array_unique( $out ) );
		}

		/** @internal Force the configured mode/eagerness; 'auto' defers to core. */
		public static function filter_configuration( $config ) {
			// Core passes null when it has already decided speculative loading is off
			// for this request (a logged-in user, or no pretty permalinks). Turning it
			// back on here would break those assumptions, so null stays null.
			if ( null === $config ) {
				return null;
			}
			if ( 'off' === self::$config['mode'] ) {
				return null;
			}
			if ( ! is_array( $config ) ) {
				$config = array();
			}
			if ( 'auto' !== self::$config['mode'] ) {
				$config['mode'] = self::$config['mode'];
			}
			if ( 'auto' !== self::$config['eagerness'] ) {
				$config['eagerness'] = self::$config['eagerness'];
			}
			return $config;
		}

		/** @internal Add our exclusions to core's base list. */
		public static function filter_exclude_paths( $paths, $mode = 'prefetch' ) {
			$paths = is_array( $paths ) ? $paths : array();
			if ( self::$skip_sensitive ) {
				$paths = array_merge( $paths, self::sensitive_paths() );
			}
			return array_merge( $paths, self::$custom_excludes );
		}

		/**
		 * Paths that should never be speculatively loaded.
		 *
		 * Resolved from the actual pages where a plugin provides them, rather than
		 * guessed from slugs, so a renamed or translated checkout page is still
		 * covered. The hard-coded fallbacks only apply when no plugin answers.
		 *
		 * @return string[]
		 */
		private static function sensitive_paths() {
			$paths = array();

			// WooCommerce: cart, checkout and account, each with its endpoints
			// (/my-account/orders/, /checkout/order-received/<id>/ ...).
			if ( function_exists( 'wc_get_page_id' ) ) {
				foreach ( array( 'cart', 'checkout', 'myaccount' ) as $page ) {
					$id = (int) wc_get_page_id( $page );
					if ( $id > 0 ) {
						$path = self::relative_path( get_permalink( $id ) );
						if ( '' !== $path ) {
							$paths[] = $path;
							$paths[] = rtrim( $path, '/' ) . '/*';
						}
					}
				}
			}

			// Easy Digital Downloads.
			if ( function_exists( 'edd_get_checkout_uri' ) ) {
				$path = self::relative_path( edd_get_checkout_uri() );
				if ( '' !== $path ) {
					$paths[] = $path;
					$paths[] = rtrim( $path, '/' ) . '/*';
				}
			}

			// Nothing answered: cover the conventional slugs. Harmless on a site that
			// has no such page, since a pattern matching nothing excludes nothing.
			if ( ! $paths ) {
				foreach ( array( 'cart', 'checkout', 'my-account', 'account' ) as $slug ) {
					$paths[] = '/' . $slug . '/';
					$paths[] = '/' . $slug . '/*';
				}
			}

			/**
			 * Filters the paths this extension excludes from speculative loading.
			 *
			 * For ADDING paths, prefer core's own 'wp_speculation_rules_href_exclude_paths'.
			 * This filter exists so a site can REMOVE one of the built-in commerce
			 * exclusions, which that one cannot do.
			 *
			 * @param string[] $paths Path patterns, each starting with a slash.
			 */
			return (array) apply_filters( 'fw:ext:asset-optimizer:speculation_sensitive_paths', $paths );
		}

		/**
		 * @internal The page transition: the browser cross-fades from the old page to
		 * the new one instead of showing a blank frame. One CSS rule, no script, and
		 * only for visitors who have not asked for reduced motion.
		 */
		public static function print_transition_css() {
			if ( is_admin() ) {
				return;
			}
			/**
			 * Filters the length of the page transition, in milliseconds.
			 *
			 * @param int $ms
			 */
			$ms = max( 0, min( 2000, (int) apply_filters( 'fw:ext:asset-optimizer:page_transition_ms', 180 ) ) );
			echo '<style id="fw-ao-page-transition">@media (prefers-reduced-motion:no-preference){@view-transition{navigation:auto}'
				. '::view-transition-old(root),::view-transition-new(root){animation-duration:' . $ms . 'ms}}</style>' . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static CSS + an integer
		}

		/**
		 * @internal The "In view" queue.
		 *
		 * The browser's own eagerness values no longer cover this: 'eager' waits for a
		 * hover on a desktop and keeps two pages, and only an 'immediate' LIST rule
		 * keeps up to fifty - which core does not allow for its document rule. So this
		 * script watches the links itself and hands their addresses to the browser as
		 * list rules, in the order a visitor is likely to need them: the navigation
		 * first, then what is on screen, then what is within one screen below.
		 *
		 * HTML only (prefetch), never a render: fifty hidden pages running their
		 * scripts would cost far more than they save. The link being pointed at is
		 * still handled by the rule WordPress prints, in the chosen mode.
		 */
		public static function print_in_view_script() {
			if ( ! self::$in_view || is_admin() ) {
				return;
			}
			// Core's verdict for this request: null for a logged-in user, for a site
			// without pretty permalinks, or when the mode is off.
			if ( null === wp_get_speculation_rules_configuration() ) {
				return;
			}

			$home     = rtrim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
			$excludes = array();
			foreach ( (array) apply_filters( 'wp_speculation_rules_href_exclude_paths', array(), 'prefetch' ) as $path ) {
				if ( is_string( $path ) && '' !== $path ) {
					$excludes[] = $home . '/' . ltrim( $path, '/' );
				}
			}

			/**
			 * Filters how many pages the "In view" queue may fetch on one page view.
			 * The browser keeps at most 50.
			 *
			 * @param int $limit
			 */
			$limit = max( 1, min( 50, (int) apply_filters( 'fw:ext:asset-optimizer:in_view_prefetch_limit', 50 ) ) );

			$cfg = wp_json_encode(
				array(
					'limit'   => $limit,
					'exclude' => array_values( array_unique( $excludes ) ),
					'content' => (string) wp_parse_url( content_url( '/' ), PHP_URL_PATH ),
				)
			);

			$js = <<<'JS'
(function(c){
var d=document,w=window,n=navigator.connection;
if(!w.IntersectionObserver||!w.HTMLScriptElement||!HTMLScriptElement.supports||!HTMLScriptElement.supports('speculationrules'))return;
if(n&&(n.saveData||/2g/.test(n.effectiveType||'')))return;
var ex=c.exclude.map(function(p){return new RegExp('^'+p.replace(/[.+?^${}()|[\]\\]/g,'\\$&').replace(/\*/g,'.*')+'$')});
var here=location.pathname,seen={},queue=[],sent=0,timer=0;
function ok(a){
if(a.origin!==location.origin||a.search||a.hasAttribute('download'))return'';
if(/(^|\s)nofollow(\s|$)/.test(a.rel||'')||a.closest('.no-prefetch'))return'';
var p=a.pathname;
if(p===here||seen[p])return'';
if(/\/wp-admin(\/|$)|\/wp-[^\/]*\.php$|\.[a-z0-9]{2,5}$/i.test(p)&&!/\.html?$/i.test(p))return'';
if(c.content&&p.indexOf(c.content)===0)return'';
for(var i=0;i<ex.length;i++)if(ex[i].test(p))return'';
return p}
function rank(a){
if(a.closest('nav,header,[role="navigation"]'))return 0;
var r=a.getBoundingClientRect();
return r.top<w.innerHeight&&r.bottom>0?1:2}
function flush(){
timer=0;
queue.sort(function(x,y){return x.r-y.r});
var urls=[];
while(queue.length&&sent<c.limit){urls.push(queue.shift().u);sent++}
if(!urls.length)return;
var s=d.createElement('script');
s.type='speculationrules';
s.textContent=JSON.stringify({prefetch:[{source:'list',urls:urls}]});
d.head.appendChild(s);
if(sent>=c.limit)io.disconnect()}
function plan(){
if(timer)return;
timer=1;
(w.requestIdleCallback||function(f){setTimeout(f,200)})(flush,{timeout:1500})}
var io=new IntersectionObserver(function(es){
es.forEach(function(e){
if(!e.isIntersecting)return;
var a=e.target;io.unobserve(a);
var p=ok(a);if(!p)return;
seen[p]=1;queue.push({u:a.origin+p,r:rank(a)})});
if(queue.length)plan()},{rootMargin:'0px 0px 100% 0px'});
function watch(root){
var l=(root||d).querySelectorAll('a[href]');
for(var i=0;i<l.length;i++)io.observe(l[i])}
function start(){
watch();
if(w.MutationObserver)new MutationObserver(function(ms){
if(sent>=c.limit)return;
ms.forEach(function(m){for(var i=0;i<m.addedNodes.length;i++){var x=m.addedNodes[i];if(x.nodeType===1){if(x.matches&&x.matches('a[href]'))io.observe(x);else if(x.querySelectorAll)watch(x)}}})}).observe(d.body,{childList:true,subtree:true})}
if(d.readyState==='complete')start();else w.addEventListener('load',start);
})
JS;
			echo '<script id="fw-ao-in-view">' . $js . '(' . $cfg . ');</script>' . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static script + wp_json_encode
		}

		/** An absolute URL reduced to a site-root-relative path, or '' if off-site. */
		private static function relative_path( $url ) {
			if ( ! is_string( $url ) || '' === $url ) {
				return '';
			}
			$path = (string) wp_parse_url( $url, PHP_URL_PATH );
			if ( '' === $path ) {
				return '';
			}
			// Core's WP_URL_Pattern_Prefixer prefixes the site's subdirectory, so a
			// path that already carries it would end up doubled.
			$home = rtrim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
			if ( '' !== $home && 0 === strpos( $path, $home . '/' ) ) {
				$path = substr( $path, strlen( $home ) );
			}
			return '' === $path ? '' : $path;
		}
	}

endif;
