<?php
/**
 * Standalone checks for FW_AO_Fonts. No WordPress and no network needed:
 *
 *   php tests/test-fonts.php
 */
define( 'FW', true );
function apply_filters( $tag, $value ) { return $value; }
function esc_url( $u ) { return $u; }
function get_locale() { return 'en_US'; }
function get_transient( $k ) { return false !== strpos( $k, '_lock_' ); } // so the queued download stops at once: no network here
function wp_next_scheduled() { return true; }
require __DIR__ . '/../includes/class-fw-ao-fonts.php';

$pass = 0;
$fail = 0;
function check( $name, $got, $want ) {
	global $pass, $fail;
	if ( $got === $want ) { $pass++; echo "PASS  $name\n"; return; }
	$fail++;
	echo "FAIL  $name\n      got:  " . var_export( $got, true ) . "\n      want: " . var_export( $want, true ) . "\n";
}

$css = "/* latin-ext */\n@font-face {\n  font-family: 'Figtree';\n  font-style: normal;\n  font-weight: 300 900;\n  font-display: swap;\n  src: url(https://fonts.gstatic.com/s/figtree/v9/ext.woff2) format('woff2');\n  unicode-range: U+0100-02BA;\n}\n"
	. "/* latin */\n@font-face {\n  font-family: 'Figtree';\n  font-style: normal;\n  font-weight: 300 900;\n  font-display: swap;\n  src: url(https://fonts.gstatic.com/s/figtree/v9/lat.woff2) format('woff2');\n  unicode-range: U+0000-00FF;\n}\n"
	. "/* latin */\n@font-face {\n  font-family: 'Figtree';\n  font-style: italic;\n  font-weight: 300 900;\n  src: url(https://fonts.gstatic.com/s/figtree/v9/ital.woff2) format('woff2');\n}\n"
	. "/* latin */\n@font-face {\n  font-family: 'Lora';\n  font-style: normal;\n  font-weight: 700;\n  src: url(https://fonts.gstatic.com/s/lora/v1/b.woff2) format('woff2');\n}\n"
	. "/* latin */\n@font-face {\n  font-family: 'Lora';\n  font-style: normal;\n  font-weight: 400;\n  src: url(https://fonts.gstatic.com/s/lora/v1/r.woff2) format('woff2');\n}\n";

// --- addresses ---------------------------------------------------------------
check( 'an address from the page is decoded and given a scheme',
	FW_AO_Fonts::normalise_url( '//fonts.googleapis.com/css2?family=A&#038;family=B&amp;display=swap' ),
	'https://fonts.googleapis.com/css2?family=A&family=B&display=swap' );
check( 'another host is not a font service', FW_AO_Fonts::normalise_url( 'https://example.com/css2?family=A' ), '' );
check( 'a host that only starts like one is refused', FW_AO_Fonts::normalise_url( 'https://fonts.googleapis.com.evil.test/css' ), '' );
check( 'a font file gets a local name', (bool) preg_match( '#^[0-9a-f]{8}-lat\.woff2$#', FW_AO_Fonts::local_name( 'https://fonts.gstatic.com/s/figtree/v9/lat.woff2' ) ), true );
check( 'a file that is not a font gets none', FW_AO_Fonts::local_name( 'https://fonts.gstatic.com/s/x/evil.php' ), '' );
check( 'nor does a path that tries to climb', FW_AO_Fonts::local_name( 'https://fonts.gstatic.com/s/../../x.php%00.woff2/' ) === '' || false === strpos( FW_AO_Fonts::local_name( 'https://fonts.gstatic.com/s/../../x.php%00.woff2/' ), '/' ), true );

// --- reading the list --------------------------------------------------------
$faces = FW_AO_Fonts::parse_css( $css );
check( 'every rule is read', count( $faces ), 5 );
check( 'with its script', $faces[0]['subset'] . ',' . $faces[1]['subset'], 'latin-ext,latin' );
check( 'its family, style and weight', $faces[2]['family'] . '|' . $faces[2]['style'] . '|' . $faces[1]['weight'], 'Figtree|italic|300 900' );

// --- rewriting ---------------------------------------------------------------
list( $local, $files ) = FW_AO_Fonts::localise_css( $css, 'https://fonts.googleapis.com/css2?family=Figtree', 'https://site.test/f', array( 'fonts.gstatic.com' ) );
check( 'every font file is listed for download', count( $files ), 5 );
check( 'no address of the service is left', false === strpos( $local, 'gstatic' ), true );
check( 'the local address is used', substr_count( $local, 'url(https://site.test/f/' ), 5 );
check( 'unicode-range is kept', false !== strpos( $local, 'unicode-range: U+0000-00FF' ), true );

list( $l2, $f2 ) = FW_AO_Fonts::localise_css(
	"@font-face{font-family:'A';src:url(/a/a.woff2) format('woff2'),url(/a/a.woff) format('woff')}@font-face{font-family:'B';src:url(https://elsewhere.test/b.woff2)}",
	'https://fonts.bunny.net/css?family=a', 'https://site.test/f', array( 'fonts.bunny.net' ) );
check( 'the older format is dropped where woff2 is offered, and a relative address is resolved', array_keys( $f2 ), array( 'https://fonts.bunny.net/a/a.woff2' ) );
check( 'a file on a host that is not the service stays where it is', false !== strpos( $l2, 'url(https://elsewhere.test/b.woff2)' ), true );

// --- what to preload ---------------------------------------------------------
$pre = FW_AO_Fonts::pick_preloads( $local, 'latin', 2 );
check( 'one upright file per family, for the page\'s script', count( $pre ), 2 );
check( 'the variable font\'s latin file first', (bool) preg_match( '#-lat\.woff2$#', $pre[0] ), true );
check( 'and the regular weight of a family with separate weights', (bool) preg_match( '#-r\.woff2$#', $pre[1] ), true );
check( 'none when the limit is 0', FW_AO_Fonts::pick_preloads( $local, 'latin', 0 ), array() );
check( 'a site in Russian preloads Cyrillic', FW_AO_Fonts::subset_for_locale( 'ru_RU' ), 'cyrillic' );
check( 'a site in English preloads Latin', FW_AO_Fonts::subset_for_locale( 'en_GB' ), 'latin' );

// --- the page ----------------------------------------------------------------
$dir = sys_get_temp_dir() . '/fw-ao-fonts-test-' . getmypid();
@mkdir( $dir );
$href = 'https://fonts.googleapis.com/css2?family=Figtree:wght@300..900&#038;family=Lora:wght@400;700&#038;display=swap';
$page = '<html><head><meta charset="utf-8"><link rel="preconnect" href="https://fonts.googleapis.com" /><link href="https://fonts.gstatic.com" crossorigin rel="preconnect" />'
	. '<link rel="stylesheet" href="/main.css"><link href="' . $href . '" rel="stylesheet" media="print" onload="this.media=\'all\'"><noscript><link href="' . $href . '" rel="stylesheet"></noscript>'
	. '</head><body><p>Hello</p></body></html>';

check( 'with no copy yet the page is left as it is', FW_AO_Fonts::filter( $page, $dir, 'https://site.test/f' ), $page );

file_put_contents( $dir . '/' . FW_AO_Fonts::key( FW_AO_Fonts::normalise_url( $href ) ) . '.css', $local );
$out = FW_AO_Fonts::filter( $page, $dir, 'https://site.test/f' );
check( 'with a copy, nothing on the page names the service', (bool) preg_match( '#googleapis|gstatic#', $out ), false );
check( 'the font list is in the page', substr_count( $out, '<style id="fw-ao-fonts-' ), 1 );
check( 'two fonts are preloaded', substr_count( $out, 'rel="preload" as="font" type="font/woff2"' ), 2 );
check( 'before the first stylesheet', strpos( $out, 'rel="preload" as="font"' ) < strpos( $out, '/main.css' ), true );
check( 'the empty no-script block is gone', false === strpos( $out, '<noscript' ), true );
check( 'the rest of the page is untouched', false !== strpos( $out, '<link rel="stylesheet" href="/main.css">' ) && false !== strpos( $out, '<body><p>Hello</p></body>' ), true );

$two = str_replace( '</head>', '<link rel="stylesheet" href="https://fonts.bunny.net/css?family=other"></head>', $page );
$out = FW_AO_Fonts::filter( $two, $dir, 'https://site.test/f' );
check( 'while one list has no copy yet, the hints to the services stay', substr_count( $out, 'rel="preconnect"' ) + substr_count( $out, "rel=preconnect" ), 2 );
check( 'and that list keeps its link', false !== strpos( $out, 'https://fonts.bunny.net/css?family=other' ), true );

file_put_contents( $dir . '/' . FW_AO_Fonts::key( FW_AO_Fonts::normalise_url( $href ) ) . '.css', $local . str_repeat( ' ', FW_AO_Fonts::INLINE_MAX ) );
$out = FW_AO_Fonts::filter( $page, $dir, 'https://site.test/f' );
check( 'a long font list is linked as a local file', (bool) preg_match( '#<link rel="stylesheet" href="https://site\.test/f/[0-9a-f]{16}\.css"#', $out ), true );

FW_AO_Fonts::clear( $dir );
check( 'clearing removes the copies', count( glob( $dir . '/*' ) ), 0 );
@rmdir( $dir );

// --- only the site's alphabets -----------------------------------------------
$piece = function ( $n, $range ) { return "@font-face {\n  font-family: 'Big Face';\n  font-style: normal;\n  font-weight: 400;\n  src: url(https://fonts.gstatic.com/s/big/v1/p.$n.woff2) format('woff2');\n  unicode-range: $range;\n}\n"; };
$named = function ( $name, $file, $range ) { return "/* $name */\n@font-face {\n  font-family: 'Big Face';\n  font-style: normal;\n  font-weight: 400;\n  src: url(https://fonts.gstatic.com/s/big/v1/$file.woff2) format('woff2');\n  unicode-range: $range;\n}\n"; };
$big = $piece( 0, 'U+25ee8, U+2f9f4' ) . $piece( 1, 'U+0041, U+4e00-4eff' ) . $named( 'cyrillic', 'cyr', 'U+0400-045F' ) . $named( 'latin-ext', 'ext', 'U+0100-02BA' ) . $named( 'latin', 'lat', 'U+0000-00FF' );
check( 'the site keeps Latin by default', FW_AO_Fonts::keep_subsets(), array( 'latin', 'latin-ext' ) );
$t = FW_AO_Fonts::trim_css( $big, array( 'latin', 'latin-ext' ) );
check( 'other alphabets and numbered pieces are left out', substr_count( $t, '@font-face' ) . '|' . (int) ( false !== strpos( $t, 'lat.woff2' ) ) . (int) ( false !== strpos( $t, 'ext.woff2' ) ) . (int) ( false !== strpos( $t, 'cyr.woff2' ) ) . (int) ( false !== strpos( $t, 'p.1.woff2' ) ), '2|1100' );
check( 'a kept alphabet stays', substr_count( FW_AO_Fonts::trim_css( $big, array( 'latin', 'latin-ext', 'cyrillic' ) ), '@font-face' ), 3 );
check( 'asking for everything changes nothing', FW_AO_Fonts::trim_css( $big, array( '*' ) ), $big );
check( 'a font with one unnamed file is kept', substr_count( FW_AO_Fonts::trim_css( "@font-face { font-family: 'One'; src: url(https://fonts.gstatic.com/s/one/v1/a.woff2) format('woff2'); }", array( 'latin' ) ), '@font-face' ), 1 );
check( 'a font for another script only is kept whole', substr_count( FW_AO_Fonts::trim_css( $named( 'arabic', 'ar', 'U+0600-06FF' ), array( 'latin', 'latin-ext' ) ), '@font-face' ), 1 );
check( 'an unnamed family is judged by its range', substr_count( FW_AO_Fonts::trim_css( str_replace( 'Big Face', 'Plain', $piece( 0, 'U+0000-00FF' ) . $piece( 1, 'U+0400-045F' ) ), array( 'latin' ) ), '@font-face' ), 1 );
check( 'a range is read with spans and wildcards', array( FW_AO_Fonts::range_has( 'U+0000-00FF, U+0131', 0x41 ), FW_AO_Fonts::range_has( 'U+4??', 0x430 ), FW_AO_Fonts::range_has( 'U+25ee8, U+2f9f4', 0x41 ) ), array( true, true, false ) );
list( $big_local ) = FW_AO_Fonts::localise_css( $big, 'https://fonts.googleapis.com/css2?family=Big', 'https://site.test/f', array( 'fonts.gstatic.com' ) );
$pre = FW_AO_Fonts::pick_preloads( $big_local, 'latin', 2 );
check( 'the Latin file is preloaded, not a numbered piece', count( $pre ) . '|' . (int) (bool) preg_match( '#-lat\.woff2$#', (string) ( $pre[0] ?? '' ) ), '1|1' );
check( 'a stored list says how it was made', FW_AO_Fonts::marker(), '/*fw-ao-fonts ' . FW_AO_Fonts::FORMAT . ' latin,latin-ext*/' );
check( 'and is still read with that line in front', count( FW_AO_Fonts::parse_css( FW_AO_Fonts::marker() . $big_local ) ) . '|' . FW_AO_Fonts::parse_css( FW_AO_Fonts::marker() . FW_AO_Fonts::trim_css( $big, array( 'latin' ) ) )[0]['subset'], '5|latin' );

// --- fonts embedded in a stylesheet -------------------------------------------
$edir = sys_get_temp_dir() . '/fw-ao-emb-' . getmypid();
$font = 'wOF2' . str_repeat( "\x01\x02\x03\xfe", 2000 );
$old  = 'wOFF' . str_repeat( "\x05\x06", 4000 );
$tiny = 'wOF2' . str_repeat( 'a', 100 );
$emb  = '.a{color:red}@font-face{font-family:\'Wide Face\';font-weight:600 900;font-stretch:70% 120%;font-display:swap;src:url(data:font/woff2;base64,' . base64_encode( $font ) . ') format("woff2")}'
	. '@font-face{font-family:"Slant";font-style:italic;src:url("data:font/woff2;charset=utf-8;base64,' . base64_encode( $font . 'i' ) . '") format("woff2")}'
	. '@font-face{font-family:Unused;src:url(data:application/font-woff;base64,' . base64_encode( $old ) . ') format("woff")}'
	. '@font-face{font-family:Tiny;src:url(data:font/woff2;base64,' . base64_encode( $tiny ) . ')}'
	. '@font-face{font-family:Odd;src:url(data:font/ttf;base64,' . base64_encode( str_repeat( 'x', 9000 ) ) . ')}'
	. '.b{background:url(data:image/png;base64,' . base64_encode( str_repeat( 'p', 9000 ) ) . ')}h1{font-family:"Wide Face",sans-serif}em{font-family:Slant}';
$un   = FW_AO_Fonts::unembed( $emb, $edir, 'https://site.test/c/fonts' );
$name = 'emb-' . substr( md5( $font ), 0, 16 ) . '.woff2';
check( 'an embedded font becomes a file with the same bytes', (string) @file_get_contents( $edir . '/' . $name ), $font );
check( 'its rule points at the file and keeps every other descriptor', false !== strpos( $un, "@font-face{font-family:'Wide Face';font-weight:600 900;font-stretch:70% 120%;font-display:swap;src:url(https://site.test/c/fonts/$name) format(\"woff2\")}" ), true );
check( 'a quoted address with a charset is read too', substr_count( $un, '/emb-' ), 3 );
check( 'an older web font keeps its own ending', is_file( $edir . '/emb-' . substr( md5( $old ), 0, 16 ) . '.woff' ), true );
check( 'a small font, another format and a picture stay embedded', substr_count( $un, 'base64,' ), 3 );
check( 'the rest of the stylesheet is untouched', array( 0 === strpos( $un, '.a{color:red}@font-face' ), substr( $un, -64 ) === substr( $emb, -64 ) ), array( true, true ) );
check( 'a second run changes nothing and writes nothing new', array( FW_AO_Fonts::unembed( $un, $edir, 'https://site.test/c/fonts' ), count( glob( $edir . '/*' ) ) ), array( $un, 3 ) );
check( 'without a folder the stylesheet is returned as it was', FW_AO_Fonts::unembed( $emb, '', '' ), $emb );
check( 'only upright faces the page names are preloaded', FW_AO_Fonts::embedded_preloads( $un, 2 ), array( "https://site.test/c/fonts/$name" ) );
check( 'none when the limit is used up', FW_AO_Fonts::embedded_preloads( $un, 0 ), array() );
file_put_contents( $edir . '/purged-abc123.css', $un );
@mkdir( $edir . '/fonts' );
copy( $edir . '/' . $name, $edir . '/fonts/' . $name );
$page = '<html><head><meta charset="utf-8"><link rel="stylesheet" href="https://site.test/c/purged-abc123.css?ver=1" media="all"></head><body><h1>Hi</h1></body></html>';
$got  = FW_AO_Fonts::preload_embedded( $page, $edir, 'https://site.test/c' );
check( 'the page preloads it before its stylesheet', (bool) preg_match( '#<head><meta charset="utf-8"><link rel="preload" as="font" type="font/woff2" href="https://site\.test/c/fonts/' . preg_quote( $name, '#' ) . '" crossorigin>\s*<link rel="stylesheet"#', $got ), true );
check( 'and only once', FW_AO_Fonts::preload_embedded( $got, $edir, 'https://site.test/c' ), $got );
$full = str_replace( '<meta charset="utf-8">', '<meta charset="utf-8"><link rel="preload" as="font" href="/a.woff2" crossorigin><link rel="preload" as="font" href="/b.woff2" crossorigin>', $page );
check( 'not when the page already preloads its two fonts', FW_AO_Fonts::preload_embedded( $full, $edir, 'https://site.test/c' ), $full );
foreach ( array_merge( glob( $edir . '/fonts/*' ), glob( $edir . '/*.*' ) ) as $f ) { @unlink( $f ); }
@rmdir( $edir . '/fonts' );
@rmdir( $edir );

// --- a font service named by an @import ----------------------------------------
$idir  = sys_get_temp_dir() . '/fw-ao-imp-' . getmypid();
$fdir  = $idir . '/fonts';
@mkdir( $fdir, 0777, true );
$mono  = 'https://fonts.googleapis.com/css2?family=Mono:wght@400;500&display=swap';
$serif = 'https://fonts.googleapis.com/css2?family=Serif&display=swap';
$list  = FW_AO_Fonts::marker() . "@font-face{font-family:'Mono';font-weight:400;src:url(https://site.test/c/fonts/m.woff2) format('woff2')}";
check( 'imports are read in every plain form, and only a font service\'s',
	array_map( function ( $i ) { return $i[1]; }, FW_AO_Fonts::find_imports( '@import url("' . $mono . '");@import \'' . $serif . '\';@import url(//fonts.bunny.net/css?family=a);@import url("https://example.com/a.css");@import"' . $mono . '";' ) ),
	array( $mono, $serif, 'https://fonts.bunny.net/css?family=a', $mono ) );
check( 'an import with a condition is left out', FW_AO_Fonts::find_imports( '@import url("' . $mono . '") screen;@import url("' . $serif . '") layer(x);' ), array() );
check( 'the statement is returned whole, semicolons in the address included', FW_AO_Fonts::find_imports( 'a{b:c}@import url("' . $mono . '");d{e:f}' )[0][0], '@import url("' . $mono . '");' );

$sheet = '@charset "UTF-8";@import url("' . $mono . '");.a{color:red}';
file_put_contents( $idir . '/purged-abc123.css', $sheet );
file_put_contents( $idir . '/combined-def456.css', '.b{color:blue}' );
$ipage = '<html><head><link rel="stylesheet" href="https://site.test/c/purged-abc123.css?ver=2" media="all"><link rel="stylesheet" href="https://site.test/c/combined-def456.css" media="all"></head><body><h1>Hi</h1></body></html>';
check( 'with no copy yet the stylesheet link is left as it is', FW_AO_Fonts::filter( $ipage, $fdir, 'https://site.test/c/fonts' ), $ipage );
check( 'and no copy of the stylesheet is written', is_file( $idir . '/purged-abc123-lf.css' ), false );
file_put_contents( $fdir . '/' . FW_AO_Fonts::key( $mono ) . '.css', $list );
$iout = FW_AO_Fonts::filter( $ipage, $fdir, 'https://site.test/c/fonts' );
check( 'with a copy the page links the stylesheet without its import, the font list before it',
	(bool) preg_match( '#<style id="fw-ao-fonts-' . FW_AO_Fonts::key( $mono ) . '">[^<]*@font-face[^<]*</style><link rel="stylesheet" href="https://site\.test/c/purged-abc123-lf\.css\?ver=2" media="all">#', $iout ), true );
check( 'the copy is the stylesheet minus the import', (string) @file_get_contents( $idir . '/purged-abc123-lf.css' ), '@charset "UTF-8";.a{color:red}' );
check( 'a stylesheet with no import keeps its link', substr_count( $iout, 'combined-def456.css"' ), 1 );
check( 'the original stylesheet is not changed', file_get_contents( $idir . '/purged-abc123.css' ), $sheet );
check( 'a second run over the result changes nothing', FW_AO_Fonts::filter( $iout, $fdir, 'https://site.test/c/fonts' ), $iout );

file_put_contents( $idir . '/combined-aaa111.css', '@import url("' . $mono . '");@import url("' . $serif . '");.c{d:e}' );
$two = '<html><head><link rel="stylesheet" href="https://site.test/c/combined-aaa111.css"></head><body></body></html>';
check( 'a stylesheet is swapped only when every list it imports is here', FW_AO_Fonts::filter( $two, $fdir, 'https://site.test/c/fonts' ), $two );

$pre = '<html><head><link rel="preload" as="style" href="https://site.test/c/purged-abc123.css" onload="this.rel=\'stylesheet\'"><noscript><link rel="stylesheet" href="https://site.test/c/purged-abc123.css"></noscript></head><body></body></html>';
$pout = FW_AO_Fonts::filter( $pre, $fdir, 'https://site.test/c/fonts' );
check( 'a stylesheet loaded late is swapped too, with its no-script copy', array( substr_count( $pout, 'purged-abc123-lf.css' ), substr_count( $pout, 'purged-abc123.css' ), substr_count( $pout, 'fw-ao-fonts-' ) ), array( 2, 0, 1 ) );

$spage = '<html><head><style id="x">@import url("' . $mono . '");@import url("' . $serif . '");body{margin:0}</style></head><body></body></html>';
$sout  = FW_AO_Fonts::filter( $spage, $fdir, 'https://site.test/c/fonts' );
check( 'in a style block the list that is here replaces its import, the other import stays',
	array( false !== strpos( $sout, '</style><style id="x">@import url("' . $serif . '");body{margin:0}</style>' ), substr_count( $sout, 'family=Mono' ), substr_count( $sout, "font-family:'Mono'" ) ), array( true, 0, 1 ) );
$both = str_replace( '</head>', '<link rel="stylesheet" href="https://site.test/c/purged-abc123.css"></head>', '<html><head><style>@import "' . $mono . '";p{x:y}</style></head><body></body></html>' );
check( 'the same list named twice is put in the page once', substr_count( FW_AO_Fonts::filter( $both, $fdir, 'https://site.test/c/fonts' ), "font-family:'Mono'" ), 1 );
$other = '<html><head><link rel="stylesheet" href="https://site.test/themes/x/purged-abc123.css"></head><body></body></html>';
check( 'a file outside the optimizer\'s folder is not touched', FW_AO_Fonts::filter( $other, $fdir, 'https://site.test/c/fonts' ), $other );
foreach ( array_merge( glob( $fdir . '/*' ), glob( $idir . '/*.*' ) ) as $f ) { @unlink( $f ); }
@rmdir( $fdir );
@rmdir( $idir );

echo "\n$pass passed, $fail failed\n";
exit( $fail ? 1 : 0 );
