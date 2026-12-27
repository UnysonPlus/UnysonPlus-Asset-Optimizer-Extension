<?php
/**
 * Standalone checks for FW_AO_First_Paint. No WordPress needed:
 *
 *   php tests/test-first-paint.php
 */
define( 'FW', true );
function apply_filters( $tag, $value ) { return $value; }
require __DIR__ . '/../includes/class-fw-ao-first-paint.php';

$pass = 0;
$fail = 0;
function check( $name, $got, $want ) {
	global $pass, $fail;
	if ( $got === $want ) { $pass++; echo "PASS  $name\n"; return; }
	$fail++;
	echo "FAIL  $name\n      got:  " . var_export( $got, true ) . "\n      want: " . var_export( $want, true ) . "\n";
}
function page( $before_h1, $h1 = '<h1 class="t">Hello</h1>', $head = '' ) {
	return '<!doctype html><html><head><link rel="stylesheet" href="a.css">' . $head . '</head><body class="home"><header>Logo</header>' . $before_h1 . $h1 . '<p>Text</p></body></html>';
}
$link = '<link rel="expect" href="#fw-ao-first" blocking="render"></head>';

$out = FW_AO_First_Paint::filter( page( '<script>go()</script>' ) );
check( 'an inline script before the headline adds the line', false !== strpos( $out, $link ), true );
check( 'and gives the headline an id, keeping its class', false !== strpos( $out, '<h1 id="fw-ao-first" class="t">Hello</h1>' ), true );
check( 'running it twice changes nothing more', FW_AO_First_Paint::filter( $out ), $out );

$plain = page( '<div>No script</div>' );
check( 'no script before the headline: untouched', FW_AO_First_Paint::filter( $plain ), $plain );

$after = page( '', '<h1>Hello</h1><script>go()</script>' );
check( 'a script after the headline: untouched', FW_AO_First_Paint::filter( $after ), $after );

$out = FW_AO_First_Paint::filter( page( '<script src="x.js"></script>', '<h1 id="top" class="t">Hello</h1>' ) );
check( 'a headline with its own id keeps it', false !== strpos( $out, '<link rel="expect" href="#top" blocking="render">' ) && false !== strpos( $out, '<h1 id="top" class="t">' ), true );

foreach ( array(
	'a JSON block'            => '<script type="application/ld+json">{}</script>',
	'a module script'         => '<script type="module">go()</script>',
	'a deferred file'         => '<script src="x.js" defer></script>',
	'an async file'           => '<script async src="x.js"></script>',
	'a script in a comment'   => '<!-- <script>go()</script> -->',
	'a script in <noscript>'  => '<noscript><script>go()</script></noscript>',
	'a script in a template'  => '<template><script>go()</script></template>',
) as $name => $markup ) {
	$p = page( $markup );
	check( $name . ' does not count', FW_AO_First_Paint::filter( $p ), $p );
}
check( 'a plain text/javascript script counts', false !== strpos( FW_AO_First_Paint::filter( page( '<script type="text/javascript">go()</script>' ) ), 'rel="expect"' ), true );
check( 'an inline script with defer still counts (defer does nothing inline)', false !== strpos( FW_AO_First_Paint::filter( page( '<script defer>go()</script>' ) ), 'rel="expect"' ), true );

$far = page( '<script>go()</script>' . str_repeat( '<p>filler text here</p>', 4000 ) );
check( 'a headline far down the page: untouched', FW_AO_First_Paint::filter( $far ), $far );

$has = page( '<script>go()</script>', '<h1>Hello</h1>', '<link rel="expect" href="#x" blocking="render">' );
check( 'a page that already has such a line: untouched', FW_AO_First_Paint::filter( $has ), $has );

$odd = page( '<script>go()</script>', '<h1 id="a b">Hello</h1>' );
check( 'an id that would need escaping: untouched', FW_AO_First_Paint::filter( $odd ), $odd );

$taken = page( '<script>go()</script><div id="fw-ao-first"></div>' );
check( 'our id already used elsewhere: untouched', FW_AO_First_Paint::filter( $taken ), $taken );

$none = '<!doctype html><html><head></head><body><script>go()</script><p>No headline</p></body></html>';
check( 'no headline: untouched', FW_AO_First_Paint::filter( $none ), $none );

$headscript = '<!doctype html><html><head><script>go()</script></head><body><h1>Hello</h1></body></html>';
check( 'a script in the head only: untouched', FW_AO_First_Paint::filter( $headscript ), $headscript );

echo "\n$pass passed, $fail failed\n";
exit( $fail ? 1 : 0 );
