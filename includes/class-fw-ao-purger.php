<?php if ( ! defined( 'FW' ) ) {
	die( 'Forbidden' );
}

/**
 * Removes CSS rules that nothing on the page can match.
 *
 * A typical UnysonPlus page downloads ~90% CSS it never uses: the framework and
 * each shortcode ship every variant they can render (every gap step, alignment,
 * decoration and breakpoint) while one page uses one of them. A measured audit
 * over 33 pages found the combined bundle drops by roughly half with no
 * rendering change at all.
 *
 * ---------------------------------------------------------------------------
 * WHY THIS IS DELIBERATELY CONSERVATIVE
 * ---------------------------------------------------------------------------
 * The failure mode of removing a rule that IS needed is silent and delayed: a
 * hover state or an opened menu renders wrong, days later, on a page nobody
 * re-tested. Nothing errors. So every ambiguous case here resolves toward
 * KEEPING the rule - the cost of keeping a dead rule is bytes, the cost of
 * dropping a live one is a broken site.
 *
 * Concretely, this keeps:
 *
 *   - Any selector carrying no class and no id (`body`, `:root`, `a:hover`,
 *     `*`). It cannot be judged from a token scan, so it stays.
 *   - Any selector using an attribute (`[aria-expanded="true"]`), since the
 *     attribute is usually toggled by JS after the scan.
 *   - Everything matched by the safelist, which exists because a static scan
 *     cannot see classes JavaScript adds later. Measured: purging without one
 *     destroyed 111 of 120 hover rules, every `[aria-expanded]` rule and 78 of
 *     79 `.is-*`/`.has-*` state rules on a single page - while a screenshot of
 *     that page still looked perfect.
 *   - Every at-rule it does not fully understand, plus all `@font-face` and
 *     `@keyframes` blocks. Keyframes are NOT pruned even when no surviving rule
 *     names them, because an animation can be started from JavaScript or an
 *     inline style that no CSS scan can see.
 *
 * Matching is token-based (does this class/id exist anywhere in the document?),
 * not a full selector engine. That over-keeps - `.a .b` survives when both
 * exist but never nest - and over-keeping is the whole point. A browser-accurate
 * engine measured ~51-55% savings; this trades a few points of that for not
 * needing a selector-to-XPath layer that could silently disagree with the
 * browser on modern syntax (`:has()`, `:where()`).
 *
 * @since 1.2.0
 */
if ( ! class_exists( 'FW_AO_Purger' ) ) :
class FW_AO_Purger {

	/**
	 * Raise this whenever a change makes the purger keep or drop different rules
	 * for the same page. It is part of the name of every trimmed file, so files
	 * made by an older version stop being served after an update.
	 */
	const RULES_VERSION = 4;

	/**
	 * The default safelist: selectors kept even when nothing in the scanned DOM
	 * matches them.
	 *
	 * It lives here, next to the matcher, rather than in the extension, so the
	 * product and its tests cannot drift apart - they did, and the copy in the
	 * tests silently lost its word boundaries while still "passing".
	 *
	 * NOTE the delimiter. These patterns contain `~` (in the combinator class of
	 * the first one), so `~` cannot be the delimiter: `~[...~...]~` ends the
	 * pattern at the inner tilde and PCRE rejects it. That failure is SILENT
	 * here - selector_survives() suppresses preg errors and treats a broken
	 * pattern as "no match" - so an invalid entry does not warn, it just quietly
	 * stops protecting anything. Hence `#` throughout, and `#` escaped inside.
	 *
	 * @return string[]
	 */
	public static function default_safelist() {
		return array(
			// .is-open, .has-children and friends - the commonest JS state prefix.
			//
			// The lookaheads carve out WordPress's own `is-`/`has-` families,
			// which are STATIC content classes, not JS state: `.is-layout-flow`,
			// `.has-vivid-red-background`, `.has-large-font-size` and the rest.
			// Blanket-safelisting them kept 16.6 KB of global-styles CSS on a page
			// that contains none of those classes. They need no protection: a
			// class that is actually used appears in the markup and is kept by
			// ordinary token matching, which is exactly what should decide it.
			'#(^|[\s.\#\[>+~,])(is|has)-(?!layout-)(?![\w-]*(?:color|background|gradient|font-size|font-family|text-align|drop-cap)\b)#',
			// State words that appear as whole classes or as a suffix.
			'#\b(active|open|opened|closed|collapsed|expanded|current|selected|checked|visible|hidden|sticky|stuck|scrolled|loading|loaded|in-?view|animated|playing|paused|error|success|disabled|toggled|dragging)\b#',
			// Slider / lightbox libraries, which class their own DOM at runtime.
			'#\b(swiper|glide|splide|flickity|lightbox|glightbox|fancybox)#',
			// The Animation Engine and animate.css effect classes. These are applied
			// on scroll / in-view, so a scan of the page at rest never sees them.
			'#\b(animate__|upw-|fw-ae-|anim|motion|reveal|parallax|count(er|up)|typed|marquee)#',
			'#\b(menu-toggle|menu-open|nav-open|drawer|offcanvas|mobile-|burger)#',
			'#\b(accordion|tabs?[-_]|modal|tooltip|popover|dropdown|submenu|sub-menu)#',
			// Core classes that content or core JS applies without the scan seeing
			// them. Deliberately NOT a blanket `wp-`: that matched every
			// `.wp-block-*` rule and kept all 16.8 KB of WordPress block CSS on a
			// page built with the page builder that contains no blocks at all.
			// A `.wp-block-*` class that IS used appears in the markup and is kept
			// by ordinary matching, so it needs no special case.
			'#\b(admin-bar|screen-reader|skip-link|sr-only|wp-caption|wp-smiley|alignleft|alignright|aligncenter|alignwide|alignfull)#',
			// Interaction pseudo-classes and pseudo-elements are never judgeable
			// from a static DOM.
			'#:(hover|focus|focus-visible|focus-within|active|visited|target|checked|disabled|placeholder-shown)#',
			'#::(before|after|placeholder|selection|marker|backdrop|-webkit-|-moz-)#',
		);
	}

	/**
	 * Collect every tag, class and id present in a rendered HTML document.
	 *
	 * Uses a regex sweep rather than DOMDocument: the input is a whole page of
	 * real-world markup, DOMDocument is strict about it, and we only need the
	 * token sets - not a tree. Being over-inclusive here is safe (it can only
	 * cause a rule to be KEPT), so the sweep also picks up class names that
	 * appear inside inline scripts and data attributes, which is exactly where
	 * a JS-toggled class name usually lives.
	 *
	 * @param string $html
	 * @return array{tags:array,classes:array,ids:array}
	 */
	public static function collect_tokens( $html ) {
		$tags = $classes = $ids = array();

		if ( preg_match_all( '#<([a-zA-Z][a-zA-Z0-9-]*)#', $html, $m ) ) {
			foreach ( $m[1] as $t ) {
				$tags[ strtolower( $t ) ] = true;
			}
		}

		// class="..." / class='...'
		if ( preg_match_all( '#\sclass\s*=\s*(["\'])(.*?)\1#is', $html, $m ) ) {
			foreach ( $m[2] as $chunk ) {
				foreach ( preg_split( '#\s+#', $chunk ) as $c ) {
					if ( $c !== '' ) {
						$classes[ $c ] = true;
					}
				}
			}
		}

		if ( preg_match_all( '#\sid\s*=\s*(["\'])(.*?)\1#is', $html, $m ) ) {
			foreach ( $m[2] as $id ) {
				$id = trim( $id );
				if ( $id !== '' ) {
					$ids[ $id ] = true;
				}
			}
		}

		// Class names that only ever appear in JS (classList.add('is-open'),
		// a template string, a data-* attribute). Cheap to gather and it removes
		// a whole category of false drops.
		if ( preg_match_all( '#["\']([A-Za-z_][\w-]{2,})["\']#', $html, $m ) ) {
			foreach ( $m[1] as $c ) {
				// Not a generated id: a WordPress nonce (ten hex characters, new twice
				// a day), or the random id a builder item gets on every render when
				// none was saved with it (13 or 32 hex characters, in data-fw-item-id).
				// Neither is ever a class, and each gave the page a new purge-cache
				// key - so the whole bundle was purged again, for seconds, on every
				// request that was not served from a page cache.
				if ( strlen( $c ) >= 10 && preg_match( '#^(?=.*\d)[0-9a-f]{10,64}$#', $c ) ) {
					continue;
				}
				$classes[ $c ] = true;
			}
		}

		// Font families named in the page's own markup (a style attribute, a
		// <style> block), lower-cased. prune_font_faces() keeps an @font-face
		// that one of these names, even when no rule left in the sheet does.
		$fonts = array();
		if ( preg_match_all( '#font(?:-family)?\s*:\s*([^;}"<>]{1,200})#i', $html, $m ) ) {
			foreach ( $m[1] as $list ) {
				// The whole value, not split names: `font: 400 14px/1 "X"` names its
				// family at the end, and prune_font_faces() only looks for a name in it.
				$list = strtolower( trim( html_entity_decode( $list, ENT_QUOTES ) ) );
				if ( '' !== $list ) {
					$fonts[ $list ] = true;
				}
			}
		}

		// Animations the page's own markup starts (a style attribute, a <style> block), so
		// prune_keyframes() keeps their @keyframes even when no rule left in the sheet names them.
		$animations = array();
		if ( preg_match_all( '#animation(?:-name)?\s*:\s*([^;}"<>]{1,300})#i', $html, $m ) ) {
			foreach ( $m[1] as $list ) {
				$list = trim( html_entity_decode( $list, ENT_QUOTES ) );
				if ( '' !== $list ) {
					$animations[ $list ] = true;
				}
			}
		}

		// `data-icon` is how exported icon fonts attach themselves to any element
		// (`[data-icon]:before{font-family:..}`). It is written in the markup, not
		// set by scripts, so its absence from the whole page can be trusted.
		$attrs = array();
		if ( false !== stripos( $html, 'data-icon' ) ) {
			$attrs['data-icon'] = true;
		}

		return array( 'tags' => $tags, 'classes' => $classes, 'ids' => $ids, 'fonts' => $fonts, 'attrs' => $attrs, 'animations' => $animations );
	}

	/**
	 * Class names a script file may give to elements it creates after the page
	 * has loaded (`el.className = 'word'`, `classList.add('is-on')`, a markup
	 * string). They are in no HTML, so a rule for them - the element's own, or a
	 * site owner's Custom CSS - would be dropped. Reads every quoted run of up to
	 * eight names; over-inclusive on purpose, which can only keep a rule.
	 *
	 * @param string $js A script file's text.
	 * @return string[] Names, unique.
	 */
	public static function collect_script_classes( $js ) {
		$out = array();
		if ( ! is_string( $js ) || '' === $js ) {
			return $out;
		}
		if ( preg_match_all( '#["\'`]\.?([A-Za-z_][\w-]*(?:[ .][A-Za-z_][\w-]*){0,7})["\'`]#', $js, $m ) ) {
			foreach ( $m[1] as $run ) {
				foreach ( preg_split( '#[ .]#', $run ) as $c ) {
					if ( strlen( $c ) < 3 || ( strlen( $c ) >= 10 && preg_match( '#^(?=.*\d)[0-9a-f]{10,64}$#', $c ) ) ) {
						continue;
					}
					$out[ $c ] = true;
				}
			}
		}
		// Markup built in a string: class="a b" inside quotes of the other kind.
		if ( preg_match_all( '#class\s*=\s*\\\\?["\']([^"\'\\\\<>]{1,200})#', $js, $m ) ) {
			foreach ( $m[1] as $run ) {
				foreach ( preg_split( '#\s+#', trim( $run ) ) as $c ) {
					if ( preg_match( '#^[A-Za-z_][\w-]{2,}$#', $c ) ) {
						$out[ $c ] = true;
					}
				}
			}
		}
		return array_map( 'strval', array_keys( $out ) );
	}

	/**
	 * Collect tokens from only the FIRST part of the document, as a stand-in for
	 * "what the visitor sees before scrolling".
	 *
	 * Critical CSS needs the subset of rules the first screen depends on. Knowing
	 * that exactly means laying the page out, which needs a browser; we do not
	 * have one server-side. The usable approximation is **document order**: the
	 * markup near the top of <body> is, on essentially every real page, the markup
	 * near the top of the screen. So we take the first N elements and judge the
	 * stylesheet against those tokens alone.
	 *
	 * Approximation, with the failure modes named so they can be reasoned about:
	 *
	 *  - A page whose hero is late in the source (rendered into place by CSS grid
	 *    or `order`) gets a critical set that misses it, and that part of the first
	 *    screen paints unstyled for one frame.
	 *  - A page with a large navigation would spend the budget on the menu. So when
	 *    the document has a <main>, N counts from there and everything before it
	 *    (the header, always on the first screen) is included on top. Without that,
	 *    a header of 224 elements used up the whole 200, the content got no rules
	 *    at all, and the page was laid out again when the full sheet arrived: a
	 *    layout shift of 1.0 on a measured page.
	 *
	 * Both err toward "too little critical CSS", which costs a flash; the opposite
	 * error would cost the whole point of the feature. N is deliberately generous
	 * for that reason, and the caller can change it.
	 *
	 * The <html> tag is included regardless of N, because its classes (`no-js`,
	 * a theme's state classes) gate rules all over a stylesheet. The rest of
	 * <head> is NOT: collect_tokens() deliberately sweeps quoted strings, and the
	 * head is full of inline script, which would pull in half the sheet.
	 *
	 * @param string $html         The rendered document.
	 * @param int    $max_elements How many elements to consider, counted from <main> when there is one.
	 * @return array{tags:array,classes:array,ids:array}
	 */
	public static function collect_tokens_above_fold( $html, $max_elements = 200 ) {
		$max_elements = max( 1, (int) $max_elements );

		$body_at = stripos( $html, '<body' );
		if ( false === $body_at ) {
			return self::collect_tokens( $html ); // not a document shape we understand
		}

		$html_tag = '';
		if ( preg_match( '#<html\b[^>]*>#i', substr( $html, 0, $body_at ), $hm ) ) {
			$html_tag = $hm[0];
		}

		$body = substr( $html, $body_at );

		// Cut after the Nth opening tag. PREG_OFFSET_CAPTURE gives the byte offset
		// so the slice lands on a tag boundary rather than mid-attribute.
		$cut = 0;
		$from = 0;
		if ( preg_match( '#<main\b#i', $body, $mm, PREG_OFFSET_CAPTURE ) ) {
			$from = (int) $mm[0][1];
		}
		if ( preg_match_all( '#<([a-zA-Z][a-zA-Z0-9-]*)#', $body, $m, PREG_OFFSET_CAPTURE, $from ) ) {
			if ( count( $m[0] ) > $max_elements ) {
				$cut = (int) $m[0][ $max_elements ][1];
			}
		}
		$prefix = $cut > 0 ? substr( $body, 0, $cut ) : $body;

		return self::collect_tokens( $html_tag . $prefix );
	}

	/**
	 * Purge a stylesheet against a document's tokens.
	 *
	 * @param string $css       Stylesheet source.
	 * @param array  $tokens    From collect_tokens().
	 * @param array  $safelist  Regex patterns (full `#...#` form); a selector
	 *                          matching any of them is always kept.
	 * @return string
	 */
	public static function purge( $css, array $tokens, array $safelist = array() ) {
		if ( ! is_string( $css ) || $css === '' ) {
			return (string) $css;
		}
		$css = self::prune_keyframes( self::purge_block( $css, $tokens, $safelist ), $tokens, $safelist );
		return self::prune_font_faces( $css, $tokens );
	}

	/**
	 * Drop @font-face blocks that embed a font nothing uses any more.
	 *
	 * An icon pack's stylesheet is mostly `.icon-x:before{content:..}` rules,
	 * which the purge removes when the page has none of those icons - but its
	 * @font-face has no selector, so it stayed. That is harmless for a face that
	 * points at a file (the browser never fetches an unused font), and costly for
	 * one that EMBEDS its font as a data: address: on one measured site a single
	 * unused icon font was 148 KB of a purged sheet, downloaded by every visitor.
	 *
	 * A face is kept when its family name still appears anywhere in the rest of
	 * the sheet (a crude test on purpose: any mention keeps it), or in the page's
	 * own markup (collect_tokens() gathers those names).
	 *
	 * @param string $css
	 * @param array  $tokens
	 * @return string
	 */
	private static function prune_font_faces( $css, array $tokens ) {
		if ( false === stripos( $css, '@font-face' ) || ! isset( $tokens['fonts'] ) ) {
			return $css;
		}
		$pattern = '#@font-face\s*\{[^{}]*\}#i';
		$rest    = strtolower( (string) preg_replace( $pattern, '', $css ) );
		$fonts   = $tokens['fonts'];
		$out     = preg_replace_callback(
			$pattern,
			function ( $m ) use ( $rest, $fonts ) {
				// Only a face that embeds its font costs anything when unused.
				if ( false === stripos( $m[0], 'url(data:' ) || ! preg_match( '#font-family\s*:\s*([^;}]+)#i', $m[0], $fm ) ) {
					return $m[0];
				}
				$family = strtolower( trim( $fm[1], " \t\n\r'\"" ) );
				if ( '' === $family || false !== strpos( $rest, $family ) ) {
					return $m[0];
				}
				foreach ( $fonts as $value => $unused ) {
					if ( false !== strpos( (string) $value, $family ) ) {
						return $m[0];
					}
				}
				return '';
			},
			$css
		);
		return is_string( $out ) ? $out : $css;
	}

	/**
	 * Drop `@keyframes` blocks nothing left in the stylesheet can start.
	 *
	 * Keyframes used to be kept unconditionally, on the reasoning that an animation can
	 * be started from JavaScript or an inline style that a CSS scan cannot see. That is
	 * true, and it is why this is not a plain "is the name used in a rule" test - but
	 * kept unconditionally it is expensive: an icon font's full animation set is around
	 * 21 KB of keyframes on a page where nothing animates, which survived a purge that
	 * had just removed the rules naming them.
	 *
	 * A name is kept if ANY of these hold, so the JS case stays covered:
	 *   - some surviving declaration names it (`animation`, `animation-name`, and the
	 *     shorthand, which is why the whole retained sheet is searched rather than parsed);
	 *   - the name appears anywhere in the document's own tokens - a class, id or tag.
	 *     `fa-beat` as a keyframes name is kept the moment a `.fa-beat` element exists,
	 *     which is exactly how an element gets animated by script;
	 *   - the page's own markup names it in an `animation` or `animation-name` value
	 *     (a style attribute or a <style> block);
	 *   - the safelist matches it, the same escape hatch selectors have.
	 *
	 * What is left is a name that appears in neither the stylesheet nor the document.
	 * Starting one would require a script to invent the string, and a site doing that can
	 * safelist it.
	 *
	 * @param string $css      Already-purged stylesheet.
	 * @param array  $tokens   From collect_tokens().
	 * @param array  $safelist Regex patterns.
	 * @return string
	 */
	private static function prune_keyframes( $css, array $tokens, array $safelist ) {
		/**
		 * Filters whether unused `@keyframes` blocks are dropped during a purge.
		 *
		 * Off switch for a site that starts animations from a script by a name it builds
		 * at runtime, which no scan can anticipate. Safelisting the names is the finer tool.
		 *
		 * @param bool $enabled Default true.
		 */
		if ( ! apply_filters( 'fw:ext:asset-optimizer:prune_keyframes', true ) ) {
			return $css;
		}

		// Note the needle: `@-webkit-keyframes` does NOT contain `@keyframes`, so guarding
		// on that spelling silently skipped every prefixed block.
		if ( false === stripos( $css, 'keyframes' ) ) {
			return $css;
		}

		// Every @keyframes block, with its name and byte range.
		$blocks = array();
		$offset = 0;
		while ( preg_match( '#@(?:-[a-z]+-)?keyframes\s+([^\s{]+)\s*\{#i', $css, $m, PREG_OFFSET_CAPTURE, $offset ) ) {
			$start = $m[0][1];
			$open  = $start + strlen( $m[0][0] ) - 1;
			$close = self::match_brace( $css, $open );
			if ( $close === false ) {
				break;
			}
			$blocks[] = array(
				'name'  => trim( $m[1][0], "\"'" ),
				'start' => $start,
				'end'   => $close + 1,
			);
			$offset = $close + 1;
		}
		if ( ! $blocks ) {
			return $css;
		}

		// The stylesheet with every keyframes block blanked out, so a name is not counted
		// as "used" just because it labels its own block.
		$rest = $css;
		foreach ( $blocks as $b ) {
			$rest = substr_replace( $rest, str_repeat( ' ', $b['end'] - $b['start'] ), $b['start'], $b['end'] - $b['start'] );
		}

		$present = array();
		foreach ( array( 'classes', 'ids', 'tags' ) as $bucket ) {
			if ( ! empty( $tokens[ $bucket ] ) && is_array( $tokens[ $bucket ] ) ) {
				$present += $tokens[ $bucket ];
			}
		}

		// What the page's markup animates with, searched like the stylesheet is.
		if ( ! empty( $tokens['animations'] ) && is_array( $tokens['animations'] ) ) {
			$rest .= ' ' . implode( ' ', array_keys( $tokens['animations'] ) );
		}

		$drop = array();
		foreach ( $blocks as $b ) {
			$name = $b['name'];
			if ( $name === '' || isset( $present[ $name ] ) ) {
				continue;
			}
			if ( preg_match( '#(^|[^a-zA-Z0-9_-])' . preg_quote( $name, '#' ) . '([^a-zA-Z0-9_-]|$)#', $rest ) ) {
				continue; // a surviving declaration names it
			}
			$safe = false;
			foreach ( $safelist as $pattern ) {
				if ( @preg_match( $pattern, $name ) ) {
					$safe = true;
					break;
				}
			}
			if ( ! $safe ) {
				$drop[] = $b;
			}
		}
		if ( ! $drop ) {
			return $css;
		}

		// Remove from the end so earlier offsets stay valid.
		for ( $i = count( $drop ) - 1; $i >= 0; $i-- ) {
			$css = substr_replace( $css, '', $drop[ $i ]['start'], $drop[ $i ]['end'] - $drop[ $i ]['start'] );
		}
		return $css;
	}

	/**
	 * Walk one level of CSS, emitting only what survives. Recurses into the
	 * at-rules that contain ordinary rules (@media, @supports, @layer,
	 * @container); every other at-rule is copied out whole.
	 */
	private static function purge_block( $css, array $tokens, array $safelist ) {
		$out = '';
		$len = strlen( $css );
		$i   = 0;

		while ( $i < $len ) {
			// Skip whitespace between rules.
			if ( ctype_space( $css[ $i ] ) ) {
				$i++;
				continue;
			}

			// Comments are dropped (the combined file is minified anyway), except
			// a bang-comment, which by convention carries a licence.
			if ( '/' === $css[ $i ] && $i + 1 < $len && '*' === $css[ $i + 1 ] ) {
				$end = strpos( $css, '*/', $i + 2 );
				if ( false === $end ) {
					break;
				}
				if ( $i + 2 < $len && '!' === $css[ $i + 2 ] ) {
					$out .= substr( $css, $i, $end + 2 - $i );
				}
				$i = $end + 2;
				continue;
			}

			// Find this construct's prelude: everything up to `{` or `;`.
			$brace = self::find_top_level( $css, $i, '{' );
			$semi  = self::find_top_level( $css, $i, ';' );

			// A statement at-rule (@charset, @import) - no block. Always kept.
			if ( false !== $semi && ( false === $brace || $semi < $brace ) ) {
				$out .= trim( substr( $css, $i, $semi + 1 - $i ) );
				$i    = $semi + 1;
				continue;
			}
			if ( false === $brace ) {
				break; // trailing garbage
			}

			$prelude = trim( substr( $css, $i, $brace - $i ) );
			$body_end = self::match_brace( $css, $brace );
			if ( false === $body_end ) {
				break;
			}
			$body = substr( $css, $brace + 1, $body_end - $brace - 1 );
			$i    = $body_end + 1;

			if ( '' === $prelude ) {
				continue;
			}

			if ( '@' === $prelude[0] ) {
				$name = strtolower( preg_replace( '#^@([a-zA-Z-]+).*$#s', '$1', $prelude ) );

				// Conditional groups contain ordinary rules - recurse, and drop
				// the wrapper only if nothing inside survived.
				if ( in_array( $name, array( 'media', 'supports', 'layer', 'container', 'scope' ), true ) ) {
					$inner = self::purge_block( $body, $tokens, $safelist );
					if ( '' !== trim( $inner ) ) {
						$out .= $prelude . '{' . $inner . '}';
					}
					continue;
				}

				// @font-face, @keyframes, @page, @property, @counter-style,
				// @font-feature-values... kept verbatim. Keyframes in particular
				// are never pruned: an animation can be started from JS or an
				// inline style, neither of which this scan can see.
				$out .= $prelude . '{' . $body . '}';
				continue;
			}

			$kept = array();
			foreach ( self::split_selectors( $prelude ) as $sel ) {
				if ( self::selector_survives( $sel, $tokens, $safelist ) ) {
					$kept[] = $sel;
				}
			}
			if ( $kept ) {
				$out .= implode( ',', $kept ) . '{' . $body . '}';
			}
		}

		return $out;
	}

	/**
	 * Whether one selector should be kept.
	 *
	 * Returns true unless EVERY class and id it names is absent from the
	 * document - i.e. a selector is only dropped when there is positive evidence
	 * that nothing can match it.
	 */
	private static function selector_survives( $sel, array $tokens, array $safelist ) {
		$sel = trim( $sel );
		if ( '' === $sel ) {
			return false;
		}

		// The safelist works at two levels.
		//
		// An entry the site owner added keeps any selector it matches, whole: that
		// is what the setting promises.
		//
		// The built-in entries are judged per CLASS instead: a class they match is
		// assumed to be on the page (JS adds it later), and every other class in
		// the selector still has to be there. Matching them against the whole
		// selector kept far too much - `.shop-notice.is-loading`, `.editor-x:hover`
		// and `.checkout-row::before` all "matched" a state word or a pseudo-class,
		// so entire stylesheets for parts that are not on the page survived. On one
		// measured site the purged bundle was 755 KB, of which 450 KB was kept by
		// these entries alone.
		$assume = array();
		$builtin = array_flip( self::default_safelist() );
		foreach ( $safelist as $pattern ) {
			if ( isset( $builtin[ $pattern ] ) ) {
				$assume[] = $pattern;
				continue;
			}
			if ( @preg_match( $pattern, $sel ) ) {
				return true;
			}
		}

		// An attribute test usually keys off state that JS toggles after the page
		// is scanned ([aria-expanded="true"], [data-state=open]), so it cannot be
		// judged - but the classes beside it can. Take the test out and judge the
		// rest; a selector that was nothing but an attribute test is then kept as
		// "not judgeable". (It used to be kept outright, classes unseen.)
		// One attribute test CAN be judged: a test on the class itself, which is how
		// icon packs attach their font (`[class^="icon-"]`, `[class*=" icon-"]`).
		// When no class on the page fits it, nothing can match the selector.
		if ( false !== strpos( $sel, '[class' )
			&& preg_match_all( '#\[class([\^*|$~]?)=\s*(["\']?)([^"\'\]]+)\2\s*\]#', $sel, $am, PREG_SET_ORDER ) ) {
			foreach ( $am as $a ) {
				if ( ! self::class_test_can_match( $a[1], trim( $a[3] ), $tokens ) ) {
					return false;
				}
			}
		}
		if ( isset( $tokens['attrs'] ) && empty( $tokens['attrs']['data-icon'] ) && false !== strpos( $sel, '[data-icon' ) ) {
			return false;
		}
		if ( false !== strpos( $sel, '[' ) ) {
			$sel = preg_replace( '#\[(?:[^\]"\']|"[^"]*"|\'[^\']*\')*\]#', '', $sel );
		}

		// :is() and :where() must be looked INSIDE, not stripped.
		//
		// WordPress 6.x emits its entire global-styles sheet as
		// `:root :where(.wp-block-x){…}`. Stripping the argument leaves a bare
		// `:root`, which carries no class and is therefore "not judgeable" and
		// always kept - so every one of those rules survived and the pass saved
		// 1% of a 23 KB sheet. The argument is the whole selector there.
		//
		// A comma inside :is()/:where() is an OR, so the rule can match if ANY
		// alternative can. If none can, nothing can match the rule at all.
		// :not() is stripped FIRST, with its nested parentheses, and what it
		// contained is never treated as a requirement.
		//
		// `.entry-content a:not(.btn):not(:is(.posts *))` means "a link that is
		// NOT inside .posts". Reading the `:is()` out of it and demanding `.posts`
		// exist inverts the meaning exactly: the rule was dropped on every page
		// WITHOUT `.posts`, which is precisely where it applies. That turned every
		// link on a gallery page the wrong colour, and no unit test caught it -
		// only running the purge against a real page did.
		//
		// :has() comes out whole too. It is a relative match that is not modelled
		// (see below), and an :is() inside it is not a requirement of the rule:
		// `body:has(.a, .b:is(.c, .d)) .x` applies on a page with only `.a`.
		$requires = self::strip_pseudo( $sel, array( 'not', 'has' ) );

		if ( preg_match_all( '#(?<!\\\\):(?:is|where|matches|any)\(([^()]*)\)#i', $requires, $groups ) ) {
			foreach ( $groups[1] as $inner ) {
				// Nothing left inside: it held only a :not() or :has(), as in the
				// `body:where(:not(.wp-admin))` guard. That asks for nothing, so it
				// cannot be the reason to drop the rule.
				if ( '' === trim( $inner ) ) {
					continue;
				}
				$any = false;
				foreach ( self::split_selectors( $inner ) as $alt ) {
					if ( self::tokens_present( $alt, $tokens, $assume ) ) {
						$any = true;
						break;
					}
				}
				if ( ! $any ) {
					return false;
				}
			}
		}

		// Remaining pseudo-element/class arguments (:has(), :not(), :nth-child())
		// are NOT treated this way: `:not(.x)` does not require `.x` to exist, and
		// `:has(.y)` is a relative match we do not model. Strip them and judge what
		// is left; if that leaves nothing identifiable, the selector is kept.
		// The lookbehind matters: an ESCAPED colon is part of a class name, not a
		// pseudo-class. Without it `.md\:flex` is read as class `.md` plus a
		// pseudo `:flex`, and the rule is dropped even though the class exists.
		// Functional ones are removed with their NESTED parentheses: a `[^()]*`
		// pattern stops at the inner `(` of `:has(.a, .b:is(.c))` and what was
		// left behind was then read as classes the page must have.
		$probe = self::strip_pseudo( $sel, array() );
		$probe = preg_replace( '#(?<!\\\\):{1,2}[a-zA-Z-]+#', '', $probe );

		return self::tokens_present( $probe, $tokens, $assume );
	}

	/**
	 * Whether every class and id named in a selector fragment exists in the
	 * document. A fragment naming neither is "present" - it cannot be judged
	 * from tokens, and the conservative answer is yes.
	 *
	 * @param string $sel
	 * @param array  $tokens
	 * @return bool
	 */
	private static function tokens_present( $sel, array $tokens, array $assume = array() ) {
		// `~` delimiter for the id pattern: `#` is both the usual delimiter and
		// the character we need to match, and `##...#` is an empty pattern.
		$has_class = preg_match_all( '~\.((?:[\\\\].|[\w-])+)~', $sel, $cm );
		$has_id    = preg_match_all( '~#((?:[\\\\].|[\w-])+)~', $sel, $im );

		if ( ! $has_class && ! $has_id ) {
			return true; // element/universal/pseudo-only - not judgeable, keep
		}

		if ( $has_class ) {
			foreach ( $cm[1] as $class ) {
				$class = self::unescape( $class );
				if ( ! isset( $tokens['classes'][ $class ] ) && ! self::assumed( '.' . $class, $assume ) ) {
					return false;
				}
			}
		}
		if ( $has_id ) {
			foreach ( $im[1] as $id ) {
				$id = self::unescape( $id );
				if ( ! isset( $tokens['ids'][ $id ] ) && ! self::assumed( '#' . $id, $assume ) ) {
					return false;
				}
			}
		}

		return true;
	}

	/**
	 * Can `[class<op>=value]` match any class on the page? Lenient: `^=` and `|=`
	 * accept the value at the start of ANY class, not only the first one.
	 *
	 * @param string $op     '', '^', '*', '|', '$' or '~'.
	 * @param string $value
	 * @param array  $tokens
	 * @return bool
	 */
	private static function class_test_can_match( $op, $value, array $tokens ) {
		static $memo = array();
		if ( '' === $value ) {
			return true;
		}
		$key = $op . '=' . $value;
		if ( isset( $memo[ $key ] ) && $memo[ $key ][0] === count( $tokens['classes'] ) ) {
			return $memo[ $key ][1];
		}
		$hit = false;
		if ( '' === $op || '~' === $op ) {
			$hit = isset( $tokens['classes'][ $value ] );
		} else {
			foreach ( $tokens['classes'] as $class => $unused ) {
				$class = (string) $class;
				$at    = strpos( $class, $value );
				if ( false === $at ) {
					continue;
				}
				if ( '*' === $op
					|| ( ( '^' === $op || '|' === $op ) && 0 === $at )
					|| ( '$' === $op && substr( $class, -strlen( $value ) ) === $value ) ) {
					$hit = true;
					break;
				}
			}
		}
		$memo[ $key ] = array( count( $tokens['classes'] ), $hit );
		return $hit;
	}

	/**
	 * Is this class or id one the built-in safelist says JS may add later?
	 *
	 * @param string   $name   With its `.` or `#`.
	 * @param string[] $assume Built-in safelist patterns.
	 * @return bool
	 */
	private static function assumed( $name, array $assume ) {
		static $memo = array();
		if ( ! $assume ) {
			return false;
		}
		if ( isset( $memo[ $name ] ) ) {
			return $memo[ $name ];
		}
		$hit = false;
		foreach ( $assume as $pattern ) {
			if ( @preg_match( $pattern, $name ) ) {
				$hit = true;
				break;
			}
		}
		return $memo[ $name ] = $hit;
	}

	/**
	 * Remove `:name(...)` functional pseudo-classes, arguments included, handling
	 * NESTED parentheses - `:not(:is(.a *))` has to come out whole. A plain
	 * `[^()]*` regex stops at the inner `(` and leaves a mangled tail behind.
	 *
	 * @param string   $sel
	 * @param string[] $names Pseudo-class names to remove, e.g. array( 'not' ). Empty: all of them.
	 * @return string
	 */
	private static function strip_pseudo( $sel, array $names ) {
		// No names: every functional pseudo-class and pseudo-element.
		$alt = $names ? implode( '|', array_map( 'preg_quote', $names ) ) : '[a-zA-Z-]+';
		$out = '';
		$len = strlen( $sel );
		$i   = 0;
		while ( $i < $len ) {
			if ( ':' === $sel[ $i ] && ( 0 === $i || '\\' !== $sel[ $i - 1 ] )
				&& preg_match( '#^:(' . $alt . ')\(#i', substr( $sel, $i ), $m ) ) {
				$j     = $i + strlen( $m[0] ) - 1; // at the '('
				$depth = 0;
				for ( ; $j < $len; $j++ ) {
					if ( '(' === $sel[ $j ] ) {
						$depth++;
					} elseif ( ')' === $sel[ $j ] ) {
						$depth--;
						if ( 0 === $depth ) {
							break;
						}
					}
				}
				$i = $j + 1; // skip the whole pseudo, arguments and all
				continue;
			}
			$out .= $sel[ $i ];
			$i++;
		}
		return $out;
	}

	/** `.md\:flex` in CSS is the class `md:flex` in HTML. */
	private static function unescape( $ident ) {
		return preg_replace( '#\\\\(.)#', '$1', $ident );
	}

	/**
	 * Split a selector group on its TOP-LEVEL commas only - a comma inside
	 * :is(), :not() or an attribute value does not start a new selector.
	 */
	private static function split_selectors( $group ) {
		$out   = array();
		$buf   = '';
		$depth = 0;
		$quote = '';
		$len   = strlen( $group );

		for ( $i = 0; $i < $len; $i++ ) {
			$ch = $group[ $i ];
			if ( '' !== $quote ) {
				$buf .= $ch;
				if ( $ch === $quote && ( $i === 0 || '\\' !== $group[ $i - 1 ] ) ) {
					$quote = '';
				}
				continue;
			}
			if ( '"' === $ch || "'" === $ch ) {
				$quote = $ch;
				$buf  .= $ch;
				continue;
			}
			if ( '(' === $ch || '[' === $ch ) {
				$depth++;
			} elseif ( ')' === $ch || ']' === $ch ) {
				$depth--;
			}
			if ( ',' === $ch && $depth <= 0 ) {
				$out[] = trim( $buf );
				$buf   = '';
				continue;
			}
			$buf .= $ch;
		}
		if ( '' !== trim( $buf ) ) {
			$out[] = trim( $buf );
		}
		return $out;
	}

	/** Offset of the next $needle that is not inside a string, comment or (). */
	private static function find_top_level( $css, $from, $needle ) {
		$len   = strlen( $css );
		$depth = 0;
		$quote = '';
		for ( $i = $from; $i < $len; $i++ ) {
			// Jump to the next character that matters: walking a 1.8 MB bundle a
			// byte at a time took seconds.
			$i += strcspn( $css, '' === $quote ? "\"'/()" . $needle : $quote, $i );
			if ( $i >= $len ) {
				break;
			}
			$ch = $css[ $i ];
			if ( '' !== $quote ) {
				if ( $ch === $quote && '\\' !== $css[ $i - 1 ] ) {
					$quote = '';
				}
				continue;
			}
			if ( '"' === $ch || "'" === $ch ) {
				$quote = $ch;
				continue;
			}
			if ( '/' === $ch && $i + 1 < $len && '*' === $css[ $i + 1 ] ) {
				$end = strpos( $css, '*/', $i + 2 );
				if ( false === $end ) {
					return false;
				}
				$i = $end + 1;
				continue;
			}
			if ( '(' === $ch ) {
				$depth++;
			} elseif ( ')' === $ch ) {
				$depth--;
			} elseif ( $ch === $needle && $depth <= 0 ) {
				return $i;
			}
		}
		return false;
	}

	/** Offset of the `}` closing the `{` at $open, honouring strings/comments. */
	private static function match_brace( $css, $open ) {
		$len   = strlen( $css );
		$depth = 0;
		$quote = '';
		for ( $i = $open; $i < $len; $i++ ) {
			// Jump to the next character that matters: walking a 1.8 MB bundle a
			// byte at a time took seconds.
			$i += strcspn( $css, '' === $quote ? "\"'/{}" : $quote, $i );
			if ( $i >= $len ) {
				break;
			}
			$ch = $css[ $i ];
			if ( '' !== $quote ) {
				if ( $ch === $quote && '\\' !== $css[ $i - 1 ] ) {
					$quote = '';
				}
				continue;
			}
			if ( '"' === $ch || "'" === $ch ) {
				$quote = $ch;
				continue;
			}
			if ( '/' === $ch && $i + 1 < $len && '*' === $css[ $i + 1 ] ) {
				$end = strpos( $css, '*/', $i + 2 );
				if ( false === $end ) {
					return false;
				}
				$i = $end + 1;
				continue;
			}
			if ( '{' === $ch ) {
				$depth++;
			} elseif ( '}' === $ch ) {
				$depth--;
				if ( 0 === $depth ) {
					return $i;
				}
			}
		}
		return false;
	}
}
endif;
