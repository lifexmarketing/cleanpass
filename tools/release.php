<?php
/**
 * Builds a plugin release from the current commit: cleanpass.zip, update.json and notes.md.
 *
 *   php tools/release.php v2.7.0 out
 *
 * Stops if the tag, the plugin header, CLEANPASS_VERSION and CHANGELOG.md don't agree, or the PHP has a syntax error.
 * Reads the committed files only, so the zip can't pick up anything else from the working folder.
 */
chdir( dirname( __DIR__ ) );
const PLUGIN = 'wordpress/cleanpass/cleanpass.php';

function stop( $why ) {
	fwrite( STDERR, "Release stopped: $why\n" );
	exit( 1 );
}
function run( ...$command ) {
	$process = proc_open( $command, array( 1 => array( 'pipe', 'w' ) ), $pipes );
	$out     = stream_get_contents( $pipes[1] );
	fclose( $pipes[1] );
	return 0 === proc_close( $process ) ? $out : stop( implode( ' ', $command ) . ' failed. ' . $out );
}
function find( $pattern, $text, $what ) {
	return preg_match( $pattern, $text, $m ) ? trim( $m[1] ) : stop( "no $what found." );
}

list( , $tag, $out ) = $argv + array( '', '', '' );
if ( ! preg_match( '/^v(\d+\.\d+\.\d+)\z/', $tag, $m ) || '' === $out ) {
	stop( 'usage: php tools/release.php v1.2.3 <output folder>' );
}
$version = $m[1];
$code    = run( 'git', 'show', 'HEAD:' . PLUGIN );
$found   = array(
	'the plugin header' => find( '/^ \* Version:\s*(\S+)/m', $code, 'Version header' ),
	'CLEANPASS_VERSION' => find( "/define\( 'CLEANPASS_VERSION', '([^']+)' \)/", $code, 'CLEANPASS_VERSION' ),
);
foreach ( $found as $where => $says ) {
	if ( $says !== $version ) {
		stop( "the tag says $version but $where says $says." );
	}
}
$changes = str_replace( "\r", '', run( 'git', 'show', 'HEAD:CHANGELOG.md' ) );
$notes   = find( '/^## ' . preg_quote( $version, '/' ) . '\n(.*?)(?=^## |\z)/ms', $changes, "section for $version in CHANGELOG.md" );
if ( '' === $notes ) {
	stop( "the CHANGELOG.md section for $version is empty." );
}

is_dir( $out ) || mkdir( $out, 0777, true );
file_put_contents( "$out/check.php", $code );
run( PHP_BINARY, '-l', "$out/check.php" );
unlink( "$out/check.php" );

$repo = find( '/^ \* Update URI:\s*(\S+)/m', $code, 'Update URI header' );
run( 'git', 'archive', '--format=zip', '--prefix=cleanpass/', "--output=$out/cleanpass.zip", 'HEAD:' . dirname( PLUGIN ) );
file_put_contents( "$out/notes.md", $notes . "\n" );
file_put_contents( "$out/update.json", json_encode( array(
	'version'      => $version,
	'requires'     => find( '/^ \* Requires at least:\s*(\S+)/m', $code, 'Requires at least header' ),
	'requires_php' => find( '/^ \* Requires PHP:\s*(\S+)/m', $code, 'Requires PHP header' ),
	'download_url' => "$repo/releases/download/$tag/cleanpass.zip",
	'published'    => gmdate( 'Y-m-d' ),
	'notes'        => $notes,
), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR ) . "\n" );
echo "Built $tag in $out\n";
