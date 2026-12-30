<?php
// Loads the plugin with stand-ins for WordPress and tests which address an entry gets.
// Not part of the released zip. Run: php wordpress/ip-test.php
define( 'ABSPATH', __DIR__ );
$hooks = array();
function add_action( $name, $fn, $priority = 10, $args = 1 ) { $GLOBALS['hooks'][ $name ][] = array( $fn, $priority ); }
function add_filter( $name, $fn, $priority = 10, $args = 1 ) { add_action( $name, $fn, $priority, $args ); }
function plugin_basename( $file ) { return 'cleanpass/cleanpass.php'; }
function register_activation_hook() {}
function register_deactivation_hook() {}
function register_uninstall_hook() {}
error_reporting( E_ALL );
set_error_handler( function ( $no, $msg ) { throw new ErrorException( $msg ); } );
require __DIR__ . '/cleanpass/cleanpass.php';

$failed = 0;
function check( $name, $ok ) { global $failed; echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $name . "\n"; $failed += $ok ? 0 : 1; }
/** What Gravity Forms would store, given its own idea of the address, the connection and the Cloudflare header. */
function stored( $ip, $from, $header = null ) {
	unset( $_SERVER['REMOTE_ADDR'], $_SERVER['HTTP_CF_CONNECTING_IP'] );
	if ( null !== $from ) { $_SERVER['REMOTE_ADDR'] = $from; }
	if ( null !== $header ) { $_SERVER['HTTP_CF_CONNECTING_IP'] = $header; }
	return $GLOBALS['hooks']['gform_ip_address'][0][0]( $ip );
}
$cf = '172.70.1.2';
check( 'runs once, after other plugins', 1 === count( $hooks['gform_ip_address'] ) && 99 === $hooks['gform_ip_address'][0][1] );
check( 'through Cloudflare: the visitor', '203.0.113.9' === stored( $cf, $cf, '203.0.113.9' ) );
check( 'through Cloudflare, IPv6 visitor', '2001:db8::9' === stored( $cf, $cf, '2001:db8::9' ) );
check( 'through Cloudflare over IPv6', '203.0.113.9' === stored( '2606:4700::1', '2606:4700::1', '203.0.113.9' ) );
check( 'faked header on a direct connection is ignored', '198.51.100.7' === stored( '198.51.100.7', '198.51.100.7', '203.0.113.9' ) );
check( 'faked header and address, direct connection: ignored', $cf === stored( $cf, '198.51.100.7', '203.0.113.9' ) );
check( 'server already restores the address: unchanged', '198.51.100.7' === stored( '198.51.100.7', $cf, '203.0.113.9' ) );
check( 'blanked on purpose: stays blank', '' === stored( '', $cf, '203.0.113.9' ) );
check( 'odd value from another plugin: left alone', '1' === stored( '1', $cf, '203.0.113.9' ) && true === stored( true, $cf, '203.0.113.9' ) && null === stored( null, $cf, '203.0.113.9' ) );
check( 'no header, or a broken one: unchanged', $cf === stored( $cf, $cf ) && $cf === stored( $cf, $cf, '<script>' ) && $cf === stored( $cf, $cf, '1.2.3.4, 5.6.7.8' ) );
check( 'no connection (WP-CLI): unchanged', '' === stored( '', null ) && $cf === stored( $cf, null ) );
foreach ( array( '104.16.0.0', '104.27.255.255', '172.64.0.0', '172.71.255.255', '162.159.255.255', '131.0.75.255', '2a06:98c7::1', '2400:cb00:1::' ) as $ip ) { check( "$ip is Cloudflare", cleanpass_is_cloudflare( $ip ) ); }
foreach ( array( '104.15.255.255', '104.28.0.0', '172.63.255.255', '172.72.0.0', '131.0.76.0', '2a06:98c8::1', '2606:4701::1', 'x', '' ) as $ip ) { check( "'$ip' is not", ! cleanpass_is_cloudflare( $ip ) ); }
echo $failed ? "\n$failed failed\n" : "\nAll checks passed\n";
exit( $failed ? 1 : 0 );
