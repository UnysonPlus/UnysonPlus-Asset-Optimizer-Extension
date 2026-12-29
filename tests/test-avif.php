<?php
/**
 * Standalone checks for the AVIF markup of FW_AO_Avif (which widths are offered).
 * No WordPress, no encoder and no network needed:
 *
 *   php tests/test-avif.php
 */
define( 'FW', true );
$dir = str_replace( '\\', '/', sys_get_temp_dir() ) . '/fw-ao-avif-' . getmypid();
function esc_attr( $s ) { return htmlspecialchars( $s, ENT_QUOTES, 'UTF-8', false ); }
function wp_get_upload_dir() { global $dir; return array( 'baseurl' => 'https://example.test/up', 'basedir' => $dir ); }
require __DIR__ . '/../includes/class-fw-ao-avif.php';

mkdir( $dir, 0777, true );
// a: every width has a copy. b: the 640 copy is missing. c: the largest copy is missing.
// d: no copies. e: 1x / 2x, the 1x copy missing. f: 1x / 2x, the 2x copy missing.
$files = array(
	'a-320.jpg' => 1, 'a-640.jpg' => 1, 'a-1280.jpg' => 1,
	'b-320.jpg' => 1, 'b-640.jpg' => 0, 'b-1280.jpg' => 1,
	'c-320.jpg' => 1, 'c-640.jpg' => 1, 'c-1280.jpg' => 0,
	'd-320.jpg' => 0, 'd-640.jpg' => 0,
	'e.jpg' => 0, 'e@2x.jpg' => 1,
	'f.jpg' => 1, 'f@2x.jpg' => 0,
	'q 1.jpg' => 1,
);
foreach ( $files as $name => $twin ) {
	file_put_contents( "$dir/$name", 'x' );
	if ( $twin ) {
		file_put_contents( "$dir/" . preg_replace( '/\.jpg$/', '.avif', $name ), 'x' );
	}
}

$pass = 0;
$fail = 0;
function check( $name, $got, $want ) {
	global $pass, $fail;
	if ( $got === $want ) { $pass++; echo "PASS  $name\n"; return; }
	$fail++;
	echo "FAIL  $name\n      got:  " . var_export( $got, true ) . "\n      want: " . var_export( $want, true ) . "\n";
}
function u( $f ) { return 'https://example.test/up/' . $f; }
function img( $letter, $widths = array( 320, 640, 1280 ) ) {
	$set = array();
	foreach ( $widths as $w ) { $set[] = u( "$letter-$w.jpg" ) . " {$w}w"; }
	return '<img src="' . u( "$letter-" . end( $widths ) . '.jpg' ) . '" srcset="' . implode( ', ', $set ) . '" sizes="100vw" alt="">';
}
function out( $html ) { return FW_AO_Avif::filter_buffer( $html ); }
function source( $html ) { return preg_match( '#<source type="image/avif" srcset="([^"]*)"#', $html, $m ) ? $m[1] : false; }

$a = img( 'a' );
check( 'every width has a copy: all are offered',
	source( out( $a ) ), u( 'a-320.avif' ) . ' 320w, ' . u( 'a-640.avif' ) . ' 640w, ' . u( 'a-1280.avif' ) . ' 1280w' );
check( 'the original tag is kept inside the picture, with its sizes on the source',
	out( $a ), '<picture><source type="image/avif" srcset="' . source( out( $a ) ) . '" sizes="100vw">' . $a . '</picture>' );

check( 'a middle width without a copy is left out, the rest are offered',
	source( out( img( 'b' ) ) ), u( 'b-320.avif' ) . ' 320w, ' . u( 'b-1280.avif' ) . ' 1280w' );

$c = img( 'c' );
check( 'the largest width without a copy: no AVIF source at all', out( $c ), $c );
$d = img( 'd', array( 320, 640 ) );
check( 'no copies: the tag is unchanged', out( $d ), $d );

$c_rev = '<img src="' . u( 'c-320.jpg' ) . '" srcset="' . u( 'c-1280.jpg' ) . ' 1280w, ' . u( 'c-320.jpg' ) . ' 320w" alt="">';
check( 'the largest is found wherever it stands in the list', out( $c_rev ), $c_rev );

check( 'densities: the 1x copy is missing, the 2x is offered',
	source( out( '<img src="' . u( 'e.jpg' ) . '" srcset="' . u( 'e.jpg' ) . ' 1x, ' . u( 'e@2x.jpg' ) . ' 2x" alt="">' ) ), u( 'e@2x.avif' ) . ' 2x' );
$f = '<img src="' . u( 'f.jpg' ) . '" srcset="' . u( 'f.jpg' ) . ' 1x, ' . u( 'f@2x.jpg' ) . ' 2x" alt="">';
check( 'densities: the 2x copy is missing, nothing is offered', out( $f ), $f );

check( 'no srcset: the src copy is offered',
	source( out( '<img src="' . u( 'a-640.jpg' ) . '" alt="">' ) ), u( 'a-640.avif' ) );
$n = '<img src="' . u( 'b-640.jpg' ) . '" alt="">';
check( 'no srcset and no copy: unchanged', out( $n ), $n );

$pic = '<picture><source media="(max-width:600px)" srcset="' . u( 'b-320.jpg' ) . ' 320w, ' . u( 'b-640.jpg' ) . ' 640w, ' . u( 'b-1280.jpg' ) . ' 1280w"><img src="' . u( 'c-1280.jpg' ) . '" alt=""></picture>';
$got = out( $pic );
check( 'a hand-written picture: its source gets the widths that have a copy',
	strpos( $got, '<source type="image/avif" srcset="' . u( 'b-320.avif' ) . ' 320w, ' . u( 'b-1280.avif' ) . ' 1280w" media="(max-width:600px)"><source media' ) !== false, true );
check( 'and its img without a copy gets none', substr_count( $got, 'image/avif' ), 1 );

check( 'an encoded address is found on disk',
	source( out( '<img src="' . u( 'q%201.jpg' ) . '" srcset="' . u( 'q%201.jpg' ) . ' 800w" alt="">' ) ), u( 'q%201.avif' ) . ' 800w' );

array_map( 'unlink', glob( "$dir/*" ) );
rmdir( $dir );
echo "\n" . ( $fail ? "FAILED: $fail" : 'ALL PASS' ) . ", $pass passed\n";
exit( $fail ? 1 : 0 );
