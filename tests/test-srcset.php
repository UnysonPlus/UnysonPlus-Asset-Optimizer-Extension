<?php
/**
 * Standalone checks for FW_AO_Srcset. No WordPress and no network needed:
 *
 *   php tests/test-srcset.php
 */
define( 'FW', true );
define( 'DAY_IN_SECONDS', 86400 );
define( 'ABSPATH', str_replace( '\\', '/', sys_get_temp_dir() ) . '/fw-ao-srcset-' . getmypid() . '/' );
function site_url( $p = '' ) { return 'https://example.test' . $p; }
function wp_parse_url( $u, $c = -1 ) { return parse_url( $u, $c ); }
function get_transient() { return false; }
function set_transient() { return true; }
function esc_attr( $s ) { return htmlspecialchars( $s, ENT_QUOTES ); }
function wp_get_upload_dir() { return array( 'baseurl' => 'https://example.test/up' ); }
function attachment_url_to_postid( $u ) { return 'https://example.test/up/lib.png' === $u ? 7 : 0; }
function wp_get_attachment_metadata() { return array( 'width' => 1600, 'height' => 900, 'sizes' => array( 'm' => array() ) ); }
function wp_calculate_image_srcset() { return 'https://example.test/up/lib-800x450.png 800w, https://example.test/up/lib.png 1600w'; }
require __DIR__ . '/../includes/class-fw-ao-srcset.php';

mkdir( ABSPATH . 'up', 0777, true );
// A PNG's first bytes are all getimagesize() reads: 4 wide, 5 high.
file_put_contents( ABSPATH . 'up/a.png', "\x89PNG\r\n\x1a\n" . pack( 'N', 13 ) . 'IHDR' . pack( 'NN', 4, 5 ) . "\x08\x02\0\0\0" . pack( 'N', 0 ) );

$pass = 0;
$fail = 0;
function check( $name, $got, $want ) {
	global $pass, $fail;
	if ( $got === $want ) { $pass++; echo "PASS  $name\n"; return; }
	$fail++;
	echo "FAIL  $name\n      got:  " . var_export( $got, true ) . "\n      want: " . var_export( $want, true ) . "\n";
}
function dims( $tag ) { return FW_AO_Srcset::filter_dimensions( $tag ); }

// --- the rule ----------------------------------------------------------------
$page = FW_AO_Srcset::add_ratio_rule( '<html><head class="x"><style>.a{}</style></head><body><header></header></body></html>' );
check( 'the rule comes first in the head, before any other CSS', 0 === strpos( $page, '<html><head class="x"><style id="fw-ao-image-ratio">@layer ' ), true );
check( 'and is printed once', substr_count( $page, '<style id="fw-ao-image-ratio"' ), 1 );
check( 'a <header> is not a <head>', FW_AO_Srcset::add_ratio_rule( '<html><body><header></header></body></html>' ), false );

// --- images without a height -------------------------------------------------
check( 'the proportions go on as a property, never as an inline aspect-ratio',
	dims( '<img src="/up/a.png" alt="">' ), '<img src="/up/a.png" alt="" style="--fw-ao-aspect-ratio:4/5">' );
check( 'an existing style is kept',
	dims( '<img src="/up/a.png" style="width:50%;">' ), '<img src="/up/a.png" style="width:50%;--fw-ao-aspect-ratio:4/5">' );
foreach ( array(
	'an image with a height'        => '<img src="/up/a.png" height="5">',
	'an image with a ratio already' => '<img src="/up/a.png" style="aspect-ratio:1/1">',
	'an image on another site'      => '<img src="https://other.test/up/a.png">',
	'a file that is not there'      => '<img src="/up/none.png">',
) as $name => $tag ) {
	check( $name . ' is left alone', dims( $tag ), $tag );
}

// --- lazy images given a srcset ----------------------------------------------
$lazy = FW_AO_Srcset::filter_buffer( '<img loading="lazy" src="https://example.test/up/lib.png">' );
check( 'a lazy image with sizes="auto" carries its proportions',
	false !== strpos( $lazy, 'sizes="auto' ) && false !== strpos( $lazy, 'style="--fw-ao-aspect-ratio:1600/900"' ), true );
check( 'the second pass does not add them again', dims( $lazy ), $lazy );
$sized = FW_AO_Srcset::filter_buffer( '<img loading="lazy" height="9" src="https://example.test/up/lib.png">' );
check( 'one with a height gets none', strpos( $sized, 'aspect-ratio' ), false );

unlink( ABSPATH . 'up/a.png' );
rmdir( ABSPATH . 'up' );
rmdir( ABSPATH );
echo "\n$pass passed, $fail failed\n";
exit( $fail ? 1 : 0 );
