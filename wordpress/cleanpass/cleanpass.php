<?php
/**
 * Plugin Name: CleanPass
 * Description: Sends every Gravity Forms entry, spam or not, to the LifeX review Worker, and reports later status changes (Not Spam, spam, trash, restore, delete). Sends the missed notifications when an entry is marked Not Spam.
 * Version:     2.8.0
 * Author:      LifeX Marketing
 * Requires at least: 5.8
 * Requires PHP: 7.4
 * Update URI:  https://github.com/lifexmarketing/cleanpass
 *
 * Install as a regular plugin from cleanpass.zip, so it lives at wp-content/plugins/cleanpass/cleanpass.php.
 * New versions are offered on the normal Plugins and Updates screens, and need a click. In any other folder
 * the plugin works, but updates aren't offered.
 *
 * Setup: Forms > CleanPass. Paste the site's key from the LifeX MCP panel (CleanPass > Sites).
 * The key is stored in this site's options, write-only: the page never shows it again. The site address
 * at the time of saving is recorded, and sending pauses if the address later changes, so a staging copy
 * made from the live database never reports as the live site.
 *
 * WP-CLI:
 *   wp cleanpass set-key       read a key from STDIN and save it, e.g. `wp cleanpass set-key < key.txt`
 *   wp cleanpass status        show config and test the connection (sends a heartbeat)
 *   wp cleanpass sweep         send entries from the last 14 days that the Worker has not acknowledged
 *   wp cleanpass send <id>     send one entry now
 *
 * Rescue page: wp-admin/admin.php?page=cleanpass-rescue&entry=<id> (linked from the LifeX dashboard and
 * from the box on each Gravity Forms entry). One click does both halves of a rescue: marks the entry Not Spam
 * and sends the form's notification emails. An entry that isn't in spam can be marked as spam there. Works even
 * before a key is saved.
 *
 * Every handler catches its own errors, so a CleanPass problem can never break a form submission.
 */

defined( 'ABSPATH' ) || exit;

define( 'CLEANPASS_VERSION', '2.8.0' );
define( 'CLEANPASS_ORIGIN_META', 'cleanpass_first_status' ); // 'spam' or 'active': what the filter decided at submission
define( 'CLEANPASS_DEFAULT_URL', 'https://cleanpass.lifex-marketing.workers.dev' );
define( 'CLEANPASS_SETTINGS_OPTION', 'cleanpass_settings' ); // key, site it was saved for, rescue and environment choices
define( 'CLEANPASS_SENT_META', 'cleanpass_sent' );                // unix time the Worker last acknowledged the entry
define( 'CLEANPASS_PENDING_META', 'cleanpass_pending' );  // a status change the Worker has not acknowledged yet
define( 'CLEANPASS_RESCUE_META', 'cleanpass_rescue_notified' );
define( 'CLEANPASS_STATE_OPTION', 'cleanpass_state' );    // revoked flag, last error, failed deletes
define( 'CLEANPASS_REPO', 'https://github.com/lifexmarketing/cleanpass' ); // must match the Update URI above
define( 'CLEANPASS_UPDATES_OPTION', 'cleanpass_updates' ); // network-wide: last update check, its error, latest release
define( 'CLEANPASS_SWEEP_DAYS', 14 );
define( 'CLEANPASS_SWEEP_MAX_SCAN', 3000 );
define( 'CLEANPASS_TIMEOUT', 5 );

/** Field types that never leave the site. */
function cleanpass_blocked_types() {
	return array( 'password', 'creditcard', 'stripe_creditcard', 'square_creditcard', 'paypal_creditcard', 'captcha', 'honeypot', 'html', 'section', 'page', 'hidden', 'fileupload', 'post_image', 'signature' );
}

/** Ad platforms' click IDs. Only whether there was one is sent, never the ID. */
function cleanpass_ad_params() {
	return array( 'gclid', 'gbraid', 'wbraid', 'msclkid' );
}

/* -------------------------------------------------------------------------- */
/* Config and state                                                           */
/* -------------------------------------------------------------------------- */

function cleanpass_settings() {
	$saved = get_option( CLEANPASS_SETTINGS_OPTION, array() );
	return array_merge(
		array(
			'key'      => '',    // 64 hex characters from the LifeX MCP panel
			'site'     => '',    // the address the key was saved on; sends pause if the site's address changes
			'saved_at' => 0,
			'resend'   => true,  // send the missed notification emails when an entry is marked Not Spam
			'any_env'  => false, // also send when WP_ENVIRONMENT_TYPE is not "production"
		),
		is_array( $saved ) ? $saved : array()
	);
}

function cleanpass_save_settings( array $changes ) {
	update_option( CLEANPASS_SETTINGS_OPTION, array_merge( cleanpass_settings(), $changes ), false );
}

/** The Worker's address. Fixed for every site; the filter exists for local testing only. */
function cleanpass_url() {
	return untrailingslashit( (string) apply_filters( 'cleanpass_url', CLEANPASS_DEFAULT_URL ) );
}

function cleanpass_key() {
	return (string) cleanpass_settings()['key'];
}

function cleanpass_configured() {
	return (bool) preg_match( '/^[0-9a-f]{64}$/', cleanpass_key() );
}

function cleanpass_normalize_host( $host ) {
	return preg_replace( '/^www\./', '', strtolower( trim( (string) $host ) ) );
}

/** This site's address right now, without www. */
function cleanpass_current_host() {
	return cleanpass_normalize_host( wp_parse_url( home_url(), PHP_URL_HOST ) );
}

/** The site name the Worker knows this site by: the address the key was saved on. */
function cleanpass_site() {
	$site = cleanpass_settings()['site'];
	return $site ? $site : cleanpass_current_host();
}

/** False on a copy of the site at another address (staging, a clone, a moved domain). */
function cleanpass_address_matches() {
	$site = cleanpass_settings()['site'];
	return '' === $site || $site === cleanpass_current_host();
}

function cleanpass_is_production() {
	if ( cleanpass_settings()['any_env'] ) {
		return true;
	}
	return ! function_exists( 'wp_get_environment_type' ) || 'production' === wp_get_environment_type();
}

/** True when this site should talk to the Worker right now. */
function cleanpass_enabled() {
	return cleanpass_configured()
		&& class_exists( 'GFAPI' )
		&& cleanpass_address_matches() // keeps staging copies from reporting as the live site
		&& cleanpass_is_production()
		&& ! cleanpass_is_revoked();
}

/** Why sending is off, in words for the settings page and WP-CLI; '' when it is on. */
function cleanpass_off_reason() {
	if ( ! cleanpass_configured() ) {
		return 'No key saved yet.';
	}
	if ( ! class_exists( 'GFAPI' ) ) {
		return 'Gravity Forms is not active.';
	}
	if ( ! cleanpass_address_matches() ) {
		return sprintf( 'This site\'s address is %s, but the key was saved on %s. Sending is paused, which is right for a staging copy. If the live site moved, add %s in the LifeX panel and save its new key here.', cleanpass_current_host(), cleanpass_settings()['site'], cleanpass_current_host() );
	}
	if ( ! cleanpass_is_production() ) {
		return sprintf( 'This is a "%s" environment, not production.', wp_get_environment_type() );
	}
	if ( cleanpass_is_revoked() ) {
		return 'The key was revoked in the LifeX panel. Save a new key to resume.';
	}
	return '';
}

/**
 * Validates and saves a key, recording this site's current address with it. Returns '' or an error.
 * A new key clears any revocation or refusal left from the old one.
 */
function cleanpass_apply_key( $key ) {
	$key = strtolower( preg_replace( '/\s+/', '', (string) $key ) );
	if ( ! preg_match( '/^[0-9a-f]{64}$/', $key ) ) {
		return 'That is not a CleanPass key. A key is 64 characters, 0-9 and a-f, copied from the LifeX panel.';
	}
	cleanpass_save_settings( array( 'key' => $key, 'site' => cleanpass_current_host(), 'saved_at' => time() ) );
	cleanpass_update_state( array( 'auth_error' => '', 'auth_error_at' => 0 ) );
	return '';
}

/** Fingerprint of the configured key, so a revocation only sticks until a new key is set. */
function cleanpass_key_fingerprint() {
	$key = cleanpass_key();
	return '' !== $key ? substr( hash( 'sha256', $key ), 0, 16 ) : '';
}

function cleanpass_state() {
	$state = get_option( CLEANPASS_STATE_OPTION, array() );
	return is_array( $state ) ? $state : array();
}

function cleanpass_update_state( array $changes ) {
	$state = array_merge( cleanpass_state(), $changes );
	update_option( CLEANPASS_STATE_OPTION, $state, false );
}

function cleanpass_is_revoked() {
	$state = cleanpass_state();
	return ! empty( $state['revoked_at'] ) && isset( $state['revoked_key'] ) && $state['revoked_key'] === cleanpass_key_fingerprint();
}

/* -------------------------------------------------------------------------- */
/* Hooks                                                                      */
/* -------------------------------------------------------------------------- */

/**
 * Work is queued during the request and sent on shutdown, after the visitor's response has been
 * flushed where PHP-FPM allows it, so a slow Worker never slows down a form submission.
 */
function cleanpass_queue( $type, $entry_id, $extra = array() ) {
	global $cleanpass_queue;
	if ( ! is_array( $cleanpass_queue ) ) {
		$cleanpass_queue = array();
		add_action( 'shutdown', 'cleanpass_flush_queue', 999 );
	}
	$entry_id = (int) $entry_id;
	if ( $entry_id <= 0 ) {
		return;
	}
	if ( 'ingest' === $type ) {
		// One ingest per entry per request; a later status event still runs after it.
		$cleanpass_queue[ 'ingest:' . $entry_id ] = array( 'ingest', $entry_id, $extra );
	} else {
		// Identical status reports in one request (e.g. the hook and the rescue page) are sent once.
		$cleanpass_queue[ $type . ':' . $entry_id . ':' . md5( wp_json_encode( $extra ) ) ] = array( $type, $entry_id, $extra );
	}
}

function cleanpass_flush_queue() {
	global $cleanpass_queue;
	if ( empty( $cleanpass_queue ) ) {
		return;
	}
	$jobs              = $cleanpass_queue;
	$cleanpass_queue = array();

	if ( function_exists( 'fastcgi_finish_request' ) && ! ( defined( 'WP_CLI' ) && WP_CLI ) && ! headers_sent() ) {
		// Nothing else is printed after this point; the visitor already has the page.
		@fastcgi_finish_request(); // phpcs:ignore WordPress.PHP.NoSilencedErrors
	}
	ignore_user_abort( true );

	foreach ( $jobs as $job ) {
		try {
			list( $type, $entry_id, $extra ) = $job;
			if ( 'ingest' === $type ) {
				cleanpass_send_entry( $entry_id );
			} elseif ( 'status' === $type ) {
				cleanpass_send_status( $entry_id, $extra['status'], $extra['previous'] );
			}
		} catch ( \Throwable $e ) {
			cleanpass_log( 'queued ' . $job[0] . ' for entry ' . $job[1] . ' threw: ' . $e->getMessage() );
		}
	}
}

// Behind Cloudflare, Gravity Forms can record Cloudflare's address instead of the visitor's. This runs while the
// visitor submits, so the entry itself, and anything that checks its address, gets the real one.
add_filter( 'gform_ip_address', function ( $ip ) {
	try {
		return cleanpass_visitor_ip( $ip, $_SERVER );
	} catch ( \Throwable $e ) {
		cleanpass_log( 'gform_ip_address: ' . $e->getMessage() );
		return $ip;
	}
}, 99 );

/** Anyone can send a CF-Connecting-IP header, so it only counts when the connection really comes from Cloudflare. */
function cleanpass_visitor_ip( $ip, $server ) {
	$from = isset( $server['REMOTE_ADDR'] ) ? trim( (string) $server['REMOTE_ADDR'] ) : '';
	$real = isset( $server['HTTP_CF_CONNECTING_IP'] ) ? trim( (string) $server['HTTP_CF_CONNECTING_IP'] ) : '';
	// An address that isn't Cloudflare's is already right, or a site blanked it on purpose.
	if ( ! cleanpass_is_cloudflare( $ip ) || ! cleanpass_is_cloudflare( $from ) || ! filter_var( $real, FILTER_VALIDATE_IP ) ) {
		return $ip;
	}
	return $real;
}

/** Ranges from https://www.cloudflare.com/ips/ (also in the Worker's ip.js). */
function cleanpass_is_cloudflare( $ip ) {
	$ip = is_string( $ip ) && filter_var( $ip, FILTER_VALIDATE_IP ) ? inet_pton( $ip ) : false;
	if ( false === $ip ) {
		return false;
	}
	$ranges = array(
		'173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18', '108.162.192.0/18',
		'190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13',
		'104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
		'2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32', '2a06:98c0::/29', '2c0f:f248::/32',
	);
	foreach ( $ranges as $range ) {
		list( $base, $bits ) = explode( '/', $range );
		$base  = inet_pton( $base );
		$bytes = intdiv( (int) $bits, 8 );
		$mask  = ( 0xff << ( 8 - (int) $bits % 8 ) ) & 0xff;
		if ( strlen( $base ) === strlen( $ip ) && 0 === strncmp( $base, $ip, $bytes )
			&& ( ord( $base[ $bytes ] ) & $mask ) === ( ord( $ip[ $bytes ] ) & $mask ) ) {
			return true;
		}
	}
	return false;
}

// Every new submission, spam or not. Gravity Forms runs this hook for spam entries too.
add_action( 'gform_after_submission', function ( $entry, $form ) {
	try {
		// Remember what the filter decided, so a later Not Spam knows whether the emails already went out.
		$id = (int) rgar( $entry, 'id' );
		if ( $id > 0 && ! gform_get_meta( $id, CLEANPASS_ORIGIN_META ) ) {
			gform_update_meta( $id, CLEANPASS_ORIGIN_META, 'spam' === rgar( $entry, 'status' ) ? 'spam' : 'active', rgar( $entry, 'form_id' ) );
		}
	} catch ( \Throwable $e ) {
		cleanpass_log( 'recording the first status: ' . $e->getMessage() );
	}
	try {
		if ( cleanpass_enabled() ) {
			cleanpass_queue( 'ingest', rgar( $entry, 'id' ) );
		}
	} catch ( \Throwable $e ) {
		cleanpass_log( 'gform_after_submission: ' . $e->getMessage() );
	}
}, 99, 2 );

// Entries added or edited by code (imports, other plugins, the REST API).
add_action( 'gform_post_add_entry', function ( $entry, $form ) {
	try {
		if ( cleanpass_enabled() ) {
			cleanpass_queue( 'ingest', rgar( $entry, 'id' ) );
		}
	} catch ( \Throwable $e ) {
		cleanpass_log( 'gform_post_add_entry: ' . $e->getMessage() );
	}
}, 99, 2 );

add_action( 'gform_post_update_entry', function ( $entry, $original_entry ) {
	try {
		if ( cleanpass_enabled() ) {
			cleanpass_queue( 'ingest', rgar( $entry, 'id' ) );
		}
	} catch ( \Throwable $e ) {
		cleanpass_log( 'gform_post_update_entry: ' . $e->getMessage() );
	}
}, 99, 2 );

// Edited on the entry detail page.
add_action( 'gform_after_update_entry', function ( $form, $entry_id, $original_entry = null ) {
	try {
		if ( cleanpass_enabled() ) {
			cleanpass_queue( 'ingest', $entry_id );
		}
	} catch ( \Throwable $e ) {
		cleanpass_log( 'gform_after_update_entry: ' . $e->getMessage() );
	}
}, 99, 3 );

// Marked spam, Not Spam, trashed or restored, one at a time or in bulk.
add_action( 'gform_update_status', function ( $entry_id, $new_status, $previous_status ) {
	$entry_id = (int) $entry_id;
	try {
		// Rescued: Gravity Forms runs add-on feeds on Not Spam but does not send notifications. Send them now.
		// This runs even where the Worker is not configured (and on staging), since it only affects this site.
		if ( 'spam' === $previous_status && 'active' === $new_status ) {
			if ( 'held' === cleanpass_breakwater_state( $entry_id ) ) {
				cleanpass_defer_rescue( $entry_id ); // Breakwater is about to send them itself
			} else {
				cleanpass_send_rescue_notifications( $entry_id );
			}
		}
	} catch ( \Throwable $e ) {
		cleanpass_log( 'rescue notifications for entry ' . $entry_id . ': ' . $e->getMessage() );
	}

	try {
		if ( cleanpass_enabled() && $new_status !== $previous_status ) {
			cleanpass_queue( 'status', $entry_id, array( 'status' => (string) $new_status, 'previous' => (string) $previous_status ) );
		}
	} catch ( \Throwable $e ) {
		cleanpass_log( 'gform_update_status: ' . $e->getMessage() );
	}
}, 10, 3 );

// Deleted permanently. The entry is gone by shutdown, so its last status is read now.
add_action( 'gform_delete_entry', function ( $entry_id ) {
	try {
		if ( ! cleanpass_enabled() ) {
			return;
		}
		$entry    = GFAPI::get_entry( $entry_id );
		$previous = is_wp_error( $entry ) ? '' : (string) rgar( $entry, 'status' );
		cleanpass_queue( 'status', $entry_id, array( 'status' => 'deleted', 'previous' => $previous ) );
	} catch ( \Throwable $e ) {
		cleanpass_log( 'gform_delete_entry: ' . $e->getMessage() );
	}
}, 10, 1 );

/**
 * Runs the daily sweep now, in the background, and daily from this time on. Called once a key is accepted,
 * so a new site's past entries reach the dashboard in minutes.
 */
function cleanpass_start_sending() {
	wp_clear_scheduled_hook( 'cleanpass_daily' );
	wp_schedule_event( time(), 'daily', 'cleanpass_daily' );
	cleanpass_update_state( array( 'last_sweep' => array() ) );
	if ( function_exists( 'spawn_cron' ) ) {
		spawn_cron(); // without this it waits for the next visit to the site
	}
}

// Daily sweep + heartbeat, for sites whose key was saved some other way. The random offset spreads the fleet across the hour.
add_action( 'init', function () {
	if ( cleanpass_configured() && cleanpass_address_matches() && cleanpass_is_production() && ! wp_next_scheduled( 'cleanpass_daily' ) ) {
		wp_schedule_event( time() + wp_rand( 300, 3600 ), 'daily', 'cleanpass_daily' );
	}
} );

// After an update, bring the daily run forward, so the dashboard shows the new version within minutes. Only checked
// in wp-admin, where updates happen, to keep visitors' pages free of the extra lookup.
add_action( 'admin_init', function () {
	if ( ! cleanpass_enabled() || CLEANPASS_VERSION === ( cleanpass_state()['version'] ?? '' ) ) {
		return;
	}
	cleanpass_update_state( array( 'version' => CLEANPASS_VERSION ) );
	if ( wp_next_scheduled( 'cleanpass_daily' ) ) {
		wp_clear_scheduled_hook( 'cleanpass_daily' );
		wp_schedule_event( time(), 'daily', 'cleanpass_daily' );
	}
} );

add_action( 'cleanpass_daily', function () {
	try {
		if ( cleanpass_enabled() ) {
			cleanpass_sweep();
		}
	} catch ( \Throwable $e ) {
		cleanpass_log( 'daily sweep: ' . $e->getMessage() );
	}
} );

register_deactivation_hook( __FILE__, function () {
	wp_clear_scheduled_hook( 'cleanpass_daily' );
} );

// Tell admins when the Worker has shut this site off or keeps refusing it (every screen), and, on the
// Plugins screen, when CleanPass still needs its key or is paused because the address changed.
add_action( 'admin_notices', function () {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$settings_link = '<a href="' . esc_url( cleanpass_settings_url() ) . '">Forms &rarr; CleanPass</a>';
	$on_plugins    = isset( $GLOBALS['pagenow'] ) && 'plugins.php' === $GLOBALS['pagenow'];
	if ( ! cleanpass_configured() ) {
		if ( $on_plugins ) {
			printf( '<div class="notice notice-warning"><p><strong>CleanPass:</strong> paste this site\'s CleanPass key in %s to start sending form entries for review.</p></div>', $settings_link ); // phpcs:ignore WordPress.Security.EscapeOutput
		}
		return;
	}
	if ( ! cleanpass_address_matches() ) {
		if ( $on_plugins ) {
			printf( '<div class="notice notice-info"><p><strong>CleanPass:</strong> %s %s</p></div>', esc_html( cleanpass_off_reason() ), $settings_link ); // phpcs:ignore WordPress.Security.EscapeOutput
		}
		return;
	}
	$state = cleanpass_state();
	if ( cleanpass_is_revoked() ) {
		printf(
			'<div class="notice notice-error"><p><strong>CleanPass:</strong> %s</p></div>',
			esc_html( sprintf( 'This site\'s CleanPass key was revoked on %s, so form entries are no longer sent for review. Contact LifeX for a new key.', gmdate( 'Y-m-d', (int) $state['revoked_at'] ) ) )
		);
		return;
	}
	if ( ! empty( $state['auth_error'] ) && ! empty( $state['auth_error_at'] ) && time() - (int) $state['auth_error_at'] < 2 * DAY_IN_SECONDS ) {
		printf(
			'<div class="notice notice-warning"><p><strong>CleanPass:</strong> %s</p></div>',
			esc_html( sprintf( 'The review Worker is refusing this site (%s). Check the key in Forms > CleanPass.', $state['auth_error'] ) )
		);
	}
} );

/* -------------------------------------------------------------------------- */
/* Settings page: Forms > CleanPass                                         */
/* -------------------------------------------------------------------------- */

function cleanpass_settings_url() {
	return admin_url( 'admin.php?page=cleanpass' );
}

add_action( 'admin_menu', function () {
	$parent = class_exists( 'GFForms' ) ? 'gf_edit_forms' : 'options-general.php';
	add_submenu_page( $parent, 'CleanPass', 'CleanPass', 'manage_options', 'cleanpass', 'cleanpass_render_settings_page' );
}, 20 );

add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), function ( $links ) {
	array_unshift( $links, '<a href="' . esc_url( cleanpass_settings_url() ) . '">Settings</a>' );
	return $links;
} );

/** Saves the settings form. do=save (key and choices), do=test (heartbeat), do=remove (forget the key). */
add_action( 'admin_post_cleanpass_settings', function () {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'You are not allowed to change the CleanPass settings.', 403 );
	}
	check_admin_referer( 'cleanpass_settings' );
	$do  = isset( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : 'save';
	$msg = 'saved';

	if ( 'remove' === $do ) {
		cleanpass_save_settings( array( 'key' => '', 'site' => '', 'saved_at' => 0 ) );
		wp_clear_scheduled_hook( 'cleanpass_daily' );
		$msg = 'removed';
	} elseif ( 'test' === $do ) {
		$msg = cleanpass_enabled() ? ( cleanpass_heartbeat() ? 'test_ok' : 'test_failed' ) : 'off';
		if ( 'test_ok' === $msg && empty( cleanpass_state()['last_sweep'] ) ) {
			cleanpass_start_sending(); // the key was refused when it was saved, or the first send never finished
		}
	} else {
		cleanpass_save_settings( array(
			'resend'  => ! empty( $_POST['resend'] ),
			'any_env' => ! empty( $_POST['any_env'] ),
		) );
		$key = isset( $_POST['key'] ) ? trim( (string) wp_unslash( $_POST['key'] ) ) : '';
		if ( '' !== $key ) {
			if ( cleanpass_apply_key( $key ) ) {
				$msg = 'bad_key';
			} else {
				// Test the new key right away, so a wrong paste shows up now and not days later.
				$msg = cleanpass_enabled() ? ( cleanpass_heartbeat() ? 'key_ok' : 'key_failed' ) : 'key_saved_off';
				if ( 'key_ok' === $msg ) {
					cleanpass_start_sending();
				}
			}
		}
	}
	wp_safe_redirect( add_query_arg( array( 'msg' => $msg ), cleanpass_settings_url() ) );
	exit;
} );

/** Whether the entries from before the key was saved have been sent, for the settings page. $when formats a time. */
function cleanpass_past_entries_text( $when ) {
	$sweep = cleanpass_state()['last_sweep'] ?? array();
	if ( ! empty( $sweep['at'] ) ) {
		$failed = (int) ( $sweep['failed'] ?? 0 );
		return $failed
			? sprintf( '%d could not be sent on %s. The site tries again every day.', $failed, $when( $sweep['at'] ) )
			: sprintf( 'Up to date as of %s. The last %d days are checked every day.', $when( $sweep['at'] ), CLEANPASS_SWEEP_DAYS );
	}
	$next = (int) wp_next_scheduled( 'cleanpass_daily' );
	if ( $next > time() + 60 ) {
		return 'The next send is due ' . $when( $next ) . '.';
	}
	return sprintf( 'Being sent: everything from the last %d days. Reload this page in a few minutes. If this message stays, WordPress\'s scheduled tasks may not be running on this site.', CLEANPASS_SWEEP_DAYS );
}

function cleanpass_render_settings_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$settings = cleanpass_settings();
	$state    = cleanpass_state();
	$off      = cleanpass_off_reason();
	$when     = function ( $t ) {
		return $t ? esc_html( get_date_from_gmt( gmdate( 'Y-m-d H:i:s', (int) $t ), 'M j, Y g:i a' ) ) : '&mdash;';
	};
	$refusal  = ! empty( $state['auth_error'] ) ? $state['auth_error'] : '';
	$messages = array(
		'saved'         => array( 'success', 'Settings saved.' ),
		'key_ok'        => array( 'success', 'Key saved and accepted. Entries from the last ' . CLEANPASS_SWEEP_DAYS . ' days are being sent now and should reach the dashboard in a few minutes. New entries are sent as they come in.' ),
		'key_failed'    => array( 'error', 'Key saved, but the LifeX Worker refused it' . ( $refusal ? ' (' . $refusal . ')' : '' ) . '. Check that the key was created for ' . cleanpass_site() . ' and copied in full.' ),
		'key_saved_off' => array( 'warning', 'Key saved. Sending is off for now: ' . $off ),
		'bad_key'       => array( 'error', 'Not saved: a CleanPass key is 64 characters, 0-9 and a-f, copied from the LifeX panel.' ),
		'test_ok'       => array( 'success', 'Connection works: the LifeX Worker accepted a heartbeat from this site.' ),
		'test_failed'   => array( 'error', 'The LifeX Worker did not accept the heartbeat' . ( $refusal ? ' (' . $refusal . ')' : '' ) . '. Details are in the PHP error log.' ),
		'off'           => array( 'warning', 'Nothing sent: ' . $off ),
		'update_new'     => array( 'success', 'Checked: a new version is available.' ),
		'update_current' => array( 'success', 'Checked: this is the latest version.' ),
		'update_failed'  => array( 'error', 'The update check failed. Nothing on this site changed.' ),
		'removed'       => array( 'success', 'Key removed. This site no longer sends form entries for review.' ),
	);
	$msg = isset( $_GET['msg'] ) ? sanitize_key( wp_unslash( $_GET['msg'] ) ) : '';

	echo '<div class="wrap"><h1>CleanPass</h1>';
	if ( isset( $messages[ $msg ] ) ) {
		printf( '<div class="notice notice-%s"><p>%s</p></div>', esc_attr( $messages[ $msg ][0] ), esc_html( $messages[ $msg ][1] ) );
	}
	echo '<p>Sends every Gravity Forms entry on this site, spam included, to LifeX for review, so real leads caught as spam can be rescued.</p>';

	echo '<h2>Status</h2><table class="widefat striped" style="max-width:760px"><tbody>';
	$rows = array(
		'CleanPass'        => $off ? '<strong>Off.</strong> ' . esc_html( $off ) : '<strong style="color:#008a20">Sending.</strong>',
		'Reports as'       => esc_html( cleanpass_site() ),
		'Key'              => cleanpass_configured() ? 'Saved ' . $when( $settings['saved_at'] ) . ' (hidden; paste a new one below to replace it)' : 'Not saved',
		'Last accepted'    => $when( $state['last_ok_at'] ?? 0 ),
		'Spam filters seen'=> esc_html( implode( ', ', cleanpass_detect_tools() ) ?: 'none' ),
	);
	if ( ! $off ) {
		$rows['Past entries'] = cleanpass_past_entries_text( $when );
	}
	if ( $refusal ) {
		$rows['Last refusal'] = esc_html( $refusal ) . ' at ' . $when( $state['auth_error_at'] ?? 0 );
	}
	if ( ! empty( $state['failed_deletes'] ) ) {
		$rows['Unsent deletions'] = (int) count( $state['failed_deletes'] ) . ' (retried by the daily sweep)';
	}
	foreach ( $rows as $label => $value ) {
		printf( '<tr><th scope="row" style="width:160px">%s</th><td>%s</td></tr>', esc_html( $label ), $value ); // phpcs:ignore WordPress.Security.EscapeOutput -- values escaped above
	}
	echo '</tbody></table>';
	cleanpass_render_updates( $when );

	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
	wp_nonce_field( 'cleanpass_settings' );
	echo '<input type="hidden" name="action" value="cleanpass_settings">';
	echo '<h2>Settings</h2><table class="form-table" role="presentation"><tbody>';
	printf(
		'<tr><th scope="row"><label for="cleanpass-key">CleanPass key</label></th><td><input type="password" id="cleanpass-key" name="key" value="" class="regular-text code" autocomplete="off" spellcheck="false" placeholder="%s"><p class="description">From the LifeX MCP panel: CleanPass &rarr; Sites &rarr; add %s. Saving it records this site\'s address with the key.</p></td></tr>',
		esc_attr( cleanpass_configured() ? 'Saved. Paste a new key to replace it.' : 'Paste the 64-character key' ),
		esc_html( cleanpass_current_host() )
	);
	printf(
		'<tr><th scope="row">Rescue emails</th><td><label><input type="checkbox" name="resend" value="1"%s> Send the form\'s notification emails when an entry the filter caught is marked Not Spam</label><p class="description">The client gets the lead email that spam filtering held back. Sent once per entry, and never when the emails already went out at submission. You can resend them from any entry at any time. Breakwater sends them itself for entries it caught, whatever you choose here.</p></td></tr>',
		$settings['resend'] ? ' checked' : ''
	);
	printf(
		'<tr><th scope="row">Environments</th><td><label><input type="checkbox" name="any_env" value="1"%s> Also send from non-production environments</label><p class="description">Off by default, so a site marked staging or development never mixes test entries into the review.</p></td></tr>',
		$settings['any_env'] ? ' checked' : ''
	);
	echo '</tbody></table><p class="submit">';
	echo '<button type="submit" name="do" value="save" class="button button-primary">Save settings</button> ';
	if ( cleanpass_configured() ) {
		echo '<button type="submit" name="do" value="test" class="button">Test connection</button> ';
		echo '<button type="submit" name="do" value="remove" class="button button-link-delete" onclick="return confirm(\'Remove the CleanPass key? Form entries stop being sent for review.\')">Remove key</button>';
	}
	echo '</p></form></div>';
}

register_uninstall_hook( __FILE__, 'cleanpass_uninstall' );

/** Deleting the plugin forgets the key and CleanPass's state. Entry meta stays, harmlessly. */
function cleanpass_uninstall() {
	delete_option( CLEANPASS_SETTINGS_OPTION );
	delete_option( CLEANPASS_STATE_OPTION );
	delete_site_option( CLEANPASS_UPDATES_OPTION );
	wp_clear_scheduled_hook( 'cleanpass_daily' );
}

/* -------------------------------------------------------------------------- */
/* Updates: new versions come from this plugin's GitHub releases              */
/* -------------------------------------------------------------------------- */

/** Updates replace the cleanpass folder, so they are only offered to a copy that lives there. */
function cleanpass_updatable() {
	return 'cleanpass/cleanpass.php' === plugin_basename( __FILE__ );
}

/** What the last check found: checked_at, error, and the latest valid release (empty until there is one). */
function cleanpass_release_state() {
	$saved = get_site_option( CLEANPASS_UPDATES_OPTION, array() );
	return array_merge( array( 'checked_at' => 0, 'error' => '', 'release' => array() ), is_array( $saved ) ? $saved : array() );
}

/**
 * Reads update.json from the latest release and checks every value. Returns the release, or an error text.
 * It reads the file and not the GitHub API, whose hourly limit is shared by every site on a server.
 */
function cleanpass_read_release() {
	$response = wp_safe_remote_get( CLEANPASS_REPO . '/releases/latest/download/update.json', array(
		'timeout'             => CLEANPASS_TIMEOUT,
		'limit_response_size' => 65536,
		'user-agent'          => 'CleanPass/' . CLEANPASS_VERSION, // WordPress's own would include the site's address
	) );
	if ( is_wp_error( $response ) ) {
		return 'GitHub could not be reached: ' . $response->get_error_message();
	}
	$code = (int) wp_remote_retrieve_response_code( $response );
	if ( 200 !== $code ) {
		return 404 === $code ? 'No release was found on GitHub.' : 'GitHub answered with HTTP ' . $code . '.';
	}
	$data    = json_decode( wp_remote_retrieve_body( $response ), true );
	$text    = function ( $key ) use ( $data ) {
		return is_array( $data ) && isset( $data[ $key ] ) && is_string( $data[ $key ] ) ? $data[ $key ] : '';
	};
	$version = $text( 'version' );
	if ( ! preg_match( '/^\d{1,4}\.\d{1,4}\.\d{1,4}\z/', $version ) ) {
		return 'The release file has no valid version.';
	}
	// Only this repo's own zip for that very version is ever installed.
	$url = CLEANPASS_REPO . '/releases/download/v' . $version . '/cleanpass.zip';
	if ( $text( 'download_url' ) !== $url ) {
		return 'The release file has an unexpected download link.';
	}
	foreach ( array( 'requires', 'requires_php' ) as $key ) {
		if ( ! preg_match( '/^\d{1,3}\.\d{1,3}(\.\d{1,3})?\z/', $text( $key ) ) ) {
			return 'The release file has no valid requirements.';
		}
	}
	return array(
		'version'      => $version,
		'url'          => $url,
		'requires'     => $text( 'requires' ),
		'requires_php' => $text( 'requires_php' ),
		'published'    => preg_match( '/^\d{4}-\d{2}-\d{2}\z/', $text( 'published' ) ) ? $text( 'published' ) : '',
		'notes'        => substr( wp_strip_all_tags( $text( 'notes' ) ), 0, 20000 ),
	);
}

/** Checks GitHub, at most once per request, and records the outcome. Returns the release, or null on any problem. */
function cleanpass_check_release() {
	static $result = false;
	if ( false === $result ) {
		$found  = cleanpass_read_release();
		$result = is_array( $found ) ? $found : null;
		$known  = cleanpass_release_state()['release'];
		update_site_option( CLEANPASS_UPDATES_OPTION, array(
			'checked_at' => time(),
			'error'      => $result ? '' : $found,
			'release'    => $result ? $result : $known,
		) );
	}
	return $result;
}

// WordPress asks this about twice a day, for every plugin whose Update URI is on github.com.
add_filter( 'update_plugins_github.com', function ( $update, $plugin_data, $plugin_file ) {
	if ( plugin_basename( __FILE__ ) !== $plugin_file || ! cleanpass_updatable() ) {
		return $update;
	}
	try {
		$release = cleanpass_check_release();
	} catch ( Throwable $e ) {
		cleanpass_log( 'update check: ' . $e->getMessage() );
		return $update;
	}
	return ! $release ? $update : array(
		'slug'         => 'cleanpass',
		'version'      => $release['version'],
		'url'          => CLEANPASS_REPO,
		'package'      => $release['url'],
		'requires'     => $release['requires'],
		'requires_php' => $release['requires_php'],
	);
}, 10, 3 );

// The "View details" window.
add_filter( 'plugins_api', function ( $result, $action, $args ) {
	if ( 'plugin_information' !== $action || 'cleanpass' !== ( $args->slug ?? '' ) ) {
		return $result;
	}
	$release = cleanpass_release_state()['release'];
	if ( ! $release ) {
		return new WP_Error( 'cleanpass_no_release', 'No release details yet. Use Check now on Forms > CleanPass.' );
	}
	return (object) array(
		'name'          => 'CleanPass',
		'slug'          => 'cleanpass',
		'version'       => $release['version'],
		'author'        => 'LifeX Marketing',
		'homepage'      => CLEANPASS_REPO,
		'requires'      => $release['requires'],
		'requires_php'  => $release['requires_php'],
		'last_updated'  => $release['published'],
		'download_link' => $release['url'],
		'sections'      => array( 'changelog' => '<h4>' . esc_html( $release['version'] ) . '</h4>' . wpautop( esc_html( $release['notes'] ? $release['notes'] : 'No notes for this release.' ) ) ),
	);
}, 10, 3 );

// Every update needs a click, even where WordPress updates all other plugins by itself.
add_filter( 'auto_update_plugin', function ( $update, $item ) {
	return plugin_basename( __FILE__ ) === ( $item->plugin ?? '' ) ? false : $update;
}, PHP_INT_MAX, 2 );
add_filter( 'plugin_auto_update_setting_html', function ( $html, $plugin_file ) {
	return plugin_basename( __FILE__ ) === $plugin_file ? 'Updates need a click' : $html;
}, PHP_INT_MAX, 2 );

/** The Check now button. */
add_action( 'admin_post_cleanpass_check_update', function () {
	if ( ! current_user_can( 'update_plugins' ) ) {
		wp_die( 'You are not allowed to update plugins on this site.', 403 );
	}
	check_admin_referer( 'cleanpass_check_update' );
	$release = cleanpass_check_release();
	// Make WordPress look again too, so the Plugins screen agrees. Other plugins' notices stay in place meanwhile.
	$known = get_site_transient( 'update_plugins' );
	if ( is_object( $known ) ) {
		$known->last_checked = 0;
		set_site_transient( 'update_plugins', $known );
	}
	wp_update_plugins();
	$msg = ! $release ? 'update_failed' : ( version_compare( $release['version'], CLEANPASS_VERSION, '>' ) ? 'update_new' : 'update_current' );
	wp_safe_redirect( add_query_arg( array( 'msg' => $msg ), cleanpass_settings_url() ) );
	exit;
} );

/** The Updates section of the settings page. $when formats a time. */
function cleanpass_render_updates( $when ) {
	$state  = cleanpass_release_state();
	$latest = $state['release']['version'] ?? '';
	$newer  = $latest && version_compare( $latest, CLEANPASS_VERSION, '>' );
	$can    = current_user_can( 'update_plugins' );
	$rows   = array( 'Installed' => esc_html( CLEANPASS_VERSION ) );
	if ( cleanpass_updatable() ) {
		$rows['Latest']     = ! $latest ? 'Not known yet' : esc_html( $latest ) . ( $newer ? ( $can ? ' <a href="' . esc_url( self_admin_url( 'plugins.php' ) ) . '">Update on the Plugins screen</a>' : ' (ask someone who can update plugins)' ) : ' (up to date)' );
		$rows['Last check'] = $when( $state['checked_at'] );
		if ( $state['error'] ) {
			$rows['Problem'] = esc_html( $state['error'] ) . ' WordPress tries again by itself.';
		}
	} else {
		// Deleting this copy on the Plugins screen would run the uninstaller, which forgets the key.
		$rows['Updates'] = 'Not offered, because this copy is at <code>' . esc_html( plugin_basename( __FILE__ ) ) . '</code> and updates need <code>cleanpass/cleanpass.php</code>. To move it: deactivate CleanPass, upload <a href="' . esc_url( CLEANPASS_REPO . '/releases/latest/download/cleanpass.zip' ) . '">cleanpass.zip</a> under Plugins &rarr; Add New, and activate that copy. Then remove the old file or folder with FTP or the host\'s file manager. Don\'t use Delete on the Plugins screen: it also erases the saved key.';
	}
	echo '<h2>Updates</h2><table class="widefat striped" style="max-width:760px"><tbody>';
	foreach ( $rows as $label => $value ) {
		printf( '<tr><th scope="row" style="width:160px">%s</th><td>%s</td></tr>', esc_html( $label ), $value ); // phpcs:ignore WordPress.Security.EscapeOutput -- values escaped above
	}
	echo '</tbody></table>';
	if ( $can && cleanpass_updatable() ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><p>';
		wp_nonce_field( 'cleanpass_check_update' );
		echo '<input type="hidden" name="action" value="cleanpass_check_update"><button type="submit" class="button">Check now</button></p></form>';
	}
}

/* -------------------------------------------------------------------------- */
/* Rescue notifications                                                       */
/* -------------------------------------------------------------------------- */

/**
 * Whether Gravity Forms already sent this entry's notifications when it was submitted: true, false, or
 * null when unknown (submitted before CleanPass 2.2, with no email notes on the entry).
 */
function cleanpass_emailed_at_submission( $entry_id ) {
	$first = gform_get_meta( (int) $entry_id, CLEANPASS_ORIGIN_META );
	if ( $first ) {
		return 'spam' !== $first;
	}
	// Gravity Forms leaves a "notification" note for each email it hands to the mail server.
	if ( method_exists( 'GFFormsModel', 'get_lead_notes' ) ) {
		foreach ( (array) GFFormsModel::get_lead_notes( (int) $entry_id ) as $note ) {
			if ( isset( $note->note_type ) && 'notification' === $note->note_type && ( ! isset( $note->sub_type ) || 'error' !== $note->sub_type ) ) {
				return true;
			}
		}
	}
	return null;
}

/**
 * What the spam filter decided at submission: 'spam', 'active', or null when there is no evidence.
 * For entries from before CleanPass 2.2, a notification note from around submission time means the filter
 * let the entry through. Later notes don't count: a rescue or a resend leaves the same kind.
 */
function cleanpass_first_status( $entry ) {
	$id    = (int) $entry['id'];
	$first = gform_get_meta( $id, CLEANPASS_ORIGIN_META );
	if ( in_array( $first, array( 'spam', 'active' ), true ) ) {
		return $first;
	}
	$submitted = strtotime( rgar( $entry, 'date_created' ) . ' UTC' );
	$rescued   = (int) gform_get_meta( $id, CLEANPASS_RESCUE_META );
	if ( $submitted && method_exists( 'GFFormsModel', 'get_lead_notes' ) ) {
		foreach ( (array) GFFormsModel::get_lead_notes( $id ) as $note ) {
			$at = isset( $note->date_created ) ? strtotime( $note->date_created . ' UTC' ) : 0;
			if ( $at && isset( $note->note_type ) && 'notification' === $note->note_type && $at - $submitted <= 600 && ( ! $rescued || $at < $rescued ) ) {
				return 'active';
			}
		}
	}
	return null;
}

/**
 * Breakwater sends an entry's notifications itself when one it caught leaves Spam, so CleanPass must not
 * send them as well. 'held': Breakwater caught it and has not finished sending. 'sent': it has.
 * '': Breakwater isn't here or didn't catch this entry, so the emails are CleanPass's to send.
 */
function cleanpass_breakwater_state( $entry_id ) {
	if ( ! is_callable( array( 'Breakwater\\Log', 'get' ) ) || ! is_callable( array( 'Breakwater\\Release', 'running' ) ) ) {
		return '';
	}
	try {
		$log_id = (int) gform_get_meta( (int) $entry_id, 'breakwater_log_id' );
		$row    = $log_id ? \Breakwater\Log::get( $log_id ) : null;
		if ( ! $row || ( 'blocked' !== ( $row->action ?? '' ) && 'spam' !== ( $row->other_verdict ?? '' ) ) ) {
			return '';
		}
		// The delivery time is set before the emails go out and cleared if that fails, so it only counts afterwards.
		return empty( $row->delivered_at ) || \Breakwater\Release::running() ? 'held' : 'sent';
	} catch ( \Throwable $e ) {
		cleanpass_log( 'reading Breakwater\'s record for entry ' . $entry_id . ': ' . $e->getMessage() );
		return '';
	}
}

/** Leaves a rescue's emails to Breakwater. cleanpass_finish_rescues() checks afterwards that they went out. */
function cleanpass_defer_rescue( $entry_id ) {
	global $cleanpass_deferred;
	if ( ! is_array( $cleanpass_deferred ) ) {
		$cleanpass_deferred = array();
		// Gravity Forms' Not Spam: Breakwater sends on this same hook, at priority 10.
		add_action( 'gform_post_update_entry_property', 'cleanpass_finish_rescues', 99, 0 );
		// Breakwater's own Not Spam: it sends after the status change. Runs before the report to the Worker.
		add_action( 'shutdown', 'cleanpass_finish_rescues', 1, 0 );
	}
	$cleanpass_deferred[ (int) $entry_id ] = true;
}

function cleanpass_finish_rescues() {
	global $cleanpass_deferred;
	if ( empty( $cleanpass_deferred ) || \Breakwater\Release::running() ) {
		return;
	}
	$entry_ids          = array_keys( $cleanpass_deferred );
	$cleanpass_deferred = array();
	foreach ( $entry_ids as $entry_id ) {
		try {
			cleanpass_send_rescue_notifications( $entry_id );
		} catch ( \Throwable $e ) {
			cleanpass_log( 'rescue notifications for entry ' . $entry_id . ': ' . $e->getMessage() );
		}
	}
}

/** Records that Breakwater sent a rescued entry's notifications, so the dashboard and the rescue page show it. */
function cleanpass_record_breakwater_send( $entry_id ) {
	$entry = GFAPI::get_entry( $entry_id );
	$form  = is_wp_error( $entry ) ? null : GFAPI::get_form( $entry['form_id'] );
	if ( ! $form || ! cleanpass_submission_notifications( $form, $entry ) ) {
		return;
	}
	gform_update_meta( $entry_id, CLEANPASS_RESCUE_META, time(), $entry['form_id'] );
	if ( method_exists( 'GFAPI', 'add_note' ) ) {
		GFAPI::add_note( $entry_id, 0, 'CleanPass', 'Marked Not Spam. Breakwater sent the submission notifications, so CleanPass did not send them again.' );
	}
}

/**
 * Sends the form's "form_submission" notifications for an entry that was just marked Not Spam,
 * so the client gets the lead email they missed. Runs once per entry, and not at all when the emails
 * already went out at submission. Works on every site with the plugin installed, even before a key is saved.
 */
function cleanpass_send_rescue_notifications( $entry_id ) {
	if ( ! class_exists( 'GFAPI' ) || gform_get_meta( $entry_id, CLEANPASS_RESCUE_META ) ) {
		return false;
	}
	if ( 'sent' === cleanpass_breakwater_state( $entry_id ) ) {
		cleanpass_record_breakwater_send( $entry_id );
		return false;
	}
	if ( ! cleanpass_resend_enabled() ) {
		return false;
	}
	if ( true === cleanpass_emailed_at_submission( $entry_id ) ) {
		return false;
	}
	$entry = GFAPI::get_entry( $entry_id );
	if ( is_wp_error( $entry ) || 'active' !== rgar( $entry, 'status' ) ) {
		return false;
	}
	return cleanpass_send_notifications( $entry, 'Marked Not Spam by %s.' );
}

/** Sends the submission notifications now and leaves an entry note. $why is the note's opening, with %s for the person. */
function cleanpass_send_notifications( $entry, $why ) {
	$entry_id = (int) $entry['id'];
	$form     = GFAPI::get_form( $entry['form_id'] );
	if ( ! $form ) {
		return false;
	}

	// Mark first so a double click or a bulk action re-firing the hook can never send twice.
	$previous = gform_get_meta( $entry_id, CLEANPASS_RESCUE_META );
	gform_update_meta( $entry_id, CLEANPASS_RESCUE_META, time(), $entry['form_id'] );

	$entry['status'] = 'active'; // for this call only, so nothing skips the email because the entry sits in spam
	$sent = GFAPI::send_notifications( $form, $entry, 'form_submission' );
	$ids  = is_array( $sent ) ? implode( ', ', $sent ) : '';
	if ( ! $ids && $previous ) {
		gform_update_meta( $entry_id, CLEANPASS_RESCUE_META, $previous, $entry['form_id'] );
	} elseif ( ! $ids ) {
		gform_delete_meta( $entry_id, CLEANPASS_RESCUE_META ); // nothing went out, so don't claim it did
	}
	$user = wp_get_current_user();
	$who  = ( $user && $user->exists() ) ? $user->display_name : 'CleanPass';
	$note = sprintf( $why, $who ) . ( $ids
		? sprintf( ' CleanPass sent the submission notifications (IDs: %s).', $ids )
		: ' CleanPass found no submission notifications to send.' );

	if ( method_exists( 'GFAPI', 'add_note' ) ) {
		GFAPI::add_note( $entry_id, 0, 'CleanPass', $note );
	} elseif ( method_exists( 'GFFormsModel', 'add_note' ) ) {
		GFFormsModel::add_note( $entry_id, 0, 'CleanPass', $note );
	}
	return (bool) $ids;
}

/** When CleanPass last sent this entry's notifications (rescue or resend), as ISO 8601 UTC, or null. */
function cleanpass_notified_iso( $entry_id ) {
	$t = (int) gform_get_meta( (int) $entry_id, CLEANPASS_RESCUE_META );
	return $t ? gmdate( 'Y-m-d\TH:i:s\Z', $t ) : null;
}

/* -------------------------------------------------------------------------- */
/* Rescue page: both halves of a rescue in one click                          */
/* -------------------------------------------------------------------------- */

function cleanpass_can_rescue() {
	if ( class_exists( 'GFCommon' ) && method_exists( 'GFCommon', 'current_user_can_any' ) ) {
		return (bool) GFCommon::current_user_can_any( array( 'gravityforms_edit_entries' ) );
	}
	return current_user_can( 'manage_options' );
}

function cleanpass_rescue_url( $entry_id ) {
	return admin_url( 'admin.php?page=cleanpass-rescue&entry=' . (int) $entry_id );
}

function cleanpass_resend_enabled() {
	return (bool) cleanpass_settings()['resend'];
}

/** The form's active "form submission" notifications, with who each one goes to, for display. */
function cleanpass_submission_notifications( $form, $entry ) {
	$out = array();
	foreach ( (array) rgar( $form, 'notifications' ) as $n ) {
		if ( 'form_submission' !== rgar( $n, 'event' ) || ( isset( $n['isActive'] ) && ! $n['isActive'] ) ) {
			continue;
		}
		$to_type = rgar( $n, 'toType' );
		if ( 'routing' === $to_type ) {
			$to = 'set by routing rules';
		} elseif ( 'field' === $to_type ) {
			$to = (string) rgar( $entry, (string) ( rgar( $n, 'toField' ) ? rgar( $n, 'toField' ) : rgar( $n, 'to' ) ) );
		} else {
			$to = (string) rgar( $n, 'to' );
			if ( class_exists( 'GFCommon' ) && false !== strpos( $to, '{' ) ) {
				$to = GFCommon::replace_variables( $to, $form, $entry, false, false, false, 'text' );
			}
		}
		$out[] = array( 'name' => (string) rgar( $n, 'name' ), 'to' => $to, 'conditional' => ! empty( $n['conditionalLogic'] ) );
	}
	return $out;
}

/**
 * Where each half of the rescue stands.
 * marked:   done | todo (spam) | trash
 * notified: done (CleanPass or Breakwater sent them) | original (Gravity Forms sent them at submission) | todo |
 *           none (form has no submission notifications) | off (rescue emails turned off) |
 *           unknown (active entry from before CleanPass 2.2 with no record either way)
 */
function cleanpass_rescue_state( $entry, $form ) {
	$status = rgar( $entry, 'status' );
	$marked = 'active' === $status ? 'done' : ( 'trash' === $status ? 'trash' : 'todo' );
	if ( ! cleanpass_submission_notifications( $form, $entry ) ) {
		$notified = 'none';
	} elseif ( cleanpass_notified_iso( $entry['id'] ) ) {
		$notified = 'done';
	} elseif ( true === cleanpass_emailed_at_submission( $entry['id'] ) ) {
		$notified = 'original';
	} elseif ( ! cleanpass_resend_enabled() && ! ( 'todo' === $marked && 'held' === cleanpass_breakwater_state( $entry['id'] ) ) ) {
		$notified = 'off';
	} elseif ( 'done' === $marked && null === cleanpass_emailed_at_submission( $entry['id'] ) ) {
		$notified = 'unknown';
	} else {
		$notified = 'todo';
	}
	return array( 'marked' => $marked, 'notified' => $notified );
}

add_action( 'admin_menu', function () {
	// Not in the menu; reached by link. Access is checked when the page renders.
	add_submenu_page( '', 'Rescue form entry', 'Rescue form entry', 'read', 'cleanpass-rescue', 'cleanpass_render_rescue_page' );
} );

add_action( 'admin_post_cleanpass_rescue', function () {
	$entry_id = isset( $_POST['entry'] ) ? absint( $_POST['entry'] ) : 0;
	check_admin_referer( 'cleanpass_rescue_' . $entry_id );
	if ( ! cleanpass_can_rescue() || ! class_exists( 'GFAPI' ) ) {
		wp_die( 'You are not allowed to rescue form entries.', 403 );
	}
	$entry = GFAPI::get_entry( $entry_id );
	if ( is_wp_error( $entry ) ) {
		wp_die( 'That form entry no longer exists.', 404 );
	}

	$before = (string) rgar( $entry, 'status' );
	$error  = '';
	try {
		// Step 1: Not Spam. This fires gform_update_status, whose handler sends the notifications for a
		// spam -> active change and reports the change to the Worker.
		if ( 'active' !== $before ) {
			GFAPI::update_entry_property( $entry_id, 'status', 'active' );
		}
		// Step 2: notifications, for the case the hook doesn't cover (restored from trash). Never sends
		// twice: the function checks its own marker and whether they went out at submission.
		if ( 'trash' === $before ) {
			cleanpass_send_rescue_notifications( $entry_id );
		}
		if ( cleanpass_enabled() ) {
			cleanpass_queue( 'status', $entry_id, array( 'status' => 'active', 'previous' => $before ) );
		}
	} catch ( \Throwable $e ) {
		$error = $e->getMessage();
		cleanpass_log( 'rescue page, entry ' . $entry_id . ': ' . $error );
	}

	wp_safe_redirect( add_query_arg(
		array( 'page' => 'cleanpass-rescue', 'entry' => $entry_id, 'done' => $error ? 'error' : '1' ),
		admin_url( 'admin.php' )
	) );
	exit;
} );

// Mark an active entry as spam: the other half of a review, for junk the filter let through. The status hook
// reports it to the Worker, and lets spam filters that learn from corrections see it.
add_action( 'admin_post_cleanpass_spam', function () {
	$entry_id = isset( $_POST['entry'] ) ? absint( $_POST['entry'] ) : 0;
	check_admin_referer( 'cleanpass_spam_' . $entry_id );
	if ( ! cleanpass_can_rescue() || ! class_exists( 'GFAPI' ) ) {
		wp_die( 'You are not allowed to mark form entries as spam.', 403 );
	}
	$entry = GFAPI::get_entry( $entry_id );
	if ( is_wp_error( $entry ) ) {
		wp_die( 'That form entry no longer exists.', 404 );
	}
	$done = 'spammed';
	try {
		if ( 'active' === rgar( $entry, 'status' ) ) {
			$result = GFAPI::update_entry_property( $entry_id, 'status', 'spam' );
			if ( ! $result || is_wp_error( $result ) ) {
				$done = 'error';
			}
		}
	} catch ( \Throwable $e ) {
		$done = 'error';
		cleanpass_log( 'mark as spam, entry ' . $entry_id . ': ' . $e->getMessage() );
	}
	wp_safe_redirect( add_query_arg( array( 'page' => 'cleanpass-rescue', 'entry' => $entry_id, 'done' => $done ), admin_url( 'admin.php' ) ) );
	exit;
} );

// Resend the notification emails for any entry, whatever its status and however often. Changes nothing else.
add_action( 'admin_post_cleanpass_resend', function () {
	$entry_id = isset( $_POST['entry'] ) ? absint( $_POST['entry'] ) : 0;
	check_admin_referer( 'cleanpass_resend_' . $entry_id );
	if ( ! cleanpass_can_rescue() || ! class_exists( 'GFAPI' ) ) {
		wp_die( 'You are not allowed to resend form notifications.', 403 );
	}
	$entry = GFAPI::get_entry( $entry_id );
	if ( is_wp_error( $entry ) ) {
		wp_die( 'That form entry no longer exists.', 404 );
	}
	$done = 'resent';
	try {
		if ( time() - (int) gform_get_meta( $entry_id, CLEANPASS_RESCUE_META ) < 10 ) {
			$done = 'justsent'; // a double click
		} elseif ( ! cleanpass_send_notifications( $entry, 'Notifications resent by %s.' ) ) {
			$done = 'nothing';
		} elseif ( cleanpass_enabled() ) {
			// Same status before and after: this only tells the dashboard when the emails went out.
			$status = (string) rgar( $entry, 'status' );
			cleanpass_queue( 'status', $entry_id, array( 'status' => $status, 'previous' => $status ) );
		}
	} catch ( \Throwable $e ) {
		$done = 'error';
		cleanpass_log( 'resend, entry ' . $entry_id . ': ' . $e->getMessage() );
	}
	wp_safe_redirect( add_query_arg( array( 'page' => 'cleanpass-rescue', 'entry' => $entry_id, 'done' => $done ), admin_url( 'admin.php' ) ) );
	exit;
} );

function cleanpass_step_html( $state, $done_text, $todo_text, $extra = '' ) {
	$icons = array( 'done' => '&#10004;', 'todo' => '&#9675;', 'warn' => '!', 'na' => '&#8211;' );
	$color = array( 'done' => '#00a32a', 'todo' => '#787c82', 'warn' => '#dba617', 'na' => '#787c82' );
	return sprintf(
		'<li style="margin:0 0 10px;display:flex;gap:10px;align-items:flex-start"><span style="font-weight:700;color:%s;width:16px;text-align:center">%s</span><span>%s%s</span></li>',
		esc_attr( $color[ $state ] ), $icons[ $state ], 'done' === $state ? $done_text : $todo_text, $extra
	);
}

/** The two steps as a list. Used by the rescue page and the entry box. */
function cleanpass_steps_html( $entry, $form ) {
	$st    = cleanpass_rescue_state( $entry, $form );
	$when  = cleanpass_notified_iso( $entry['id'] );
	$html  = '<ol style="list-style:none;margin:0;padding:0">';
	$html .= cleanpass_step_html(
		'done' === $st['marked'] ? 'done' : 'todo',
		'<strong>Marked Not Spam</strong> on this site',
		'trash' === $st['marked'] ? '<strong>Restore from Trash</strong> and mark Not Spam' : '<strong>Mark Not Spam</strong> on this site (it is in Spam now)'
	);
	$notif = array(
		'done'    => array( 'done', '<strong>Notification emails sent</strong>' . ( $when ? ' ' . esc_html( get_date_from_gmt( str_replace( array( 'T', 'Z' ), array( ' ', '' ), $when ), 'M j, Y g:i a' ) ) : '' ) ),
		'original' => array( 'done', '<strong>Notification emails</strong> already went out when the form was submitted' ),
		'todo'    => array( 'todo', '<strong>Send the notification emails</strong> the client missed' ),
		'none'    => array( 'na', 'No notification emails to send: this form has no submission notifications' ),
		'off'     => array( 'na', 'Notification emails are turned off for rescues on this site (Forms &rarr; CleanPass)' ),
		'unknown' => array( 'warn', '<strong>Notification emails:</strong> not sent by CleanPass. If this entry was never spam, Gravity Forms already sent them when it was submitted.' ),
	);
	list( $icon, $text ) = $notif[ $st['notified'] ];
	$html .= cleanpass_step_html( $icon, $text, $text );
	return $html . '</ol>';
}

function cleanpass_render_rescue_page() {
	if ( ! cleanpass_can_rescue() ) {
		wp_die( 'You are not allowed to rescue form entries.', 403 );
	}
	$entry_id = isset( $_GET['entry'] ) ? absint( $_GET['entry'] ) : 0;
	$entry    = class_exists( 'GFAPI' ) ? GFAPI::get_entry( $entry_id ) : new WP_Error( 'no_gf', 'Gravity Forms is not active.' );
	echo '<div class="wrap"><h1>CleanPass: form entry</h1>';
	if ( is_wp_error( $entry ) ) {
		echo '<div class="notice notice-error"><p>' . esc_html( 'Entry ' . $entry_id . ' was not found on this site. It may have been deleted.' ) . '</p></div></div>';
		return;
	}
	$form  = GFAPI::get_form( $entry['form_id'] );
	$st    = cleanpass_rescue_state( $entry, $form );
	$done  = isset( $_GET['done'] ) ? sanitize_key( $_GET['done'] ) : '';
	$gfurl = admin_url( sprintf( 'admin.php?page=gf_entries&view=entry&id=%d&lid=%d', $entry['form_id'], $entry['id'] ) );

	$notices = array(
		'error'    => array( 'error', 'Something went wrong. The steps below show what finished; the PHP error log has details.' ),
		'1'        => array( 'success', 'Rescue finished. Both steps are shown below.' ),
		'spammed'  => array( 'success', 'Marked as spam. If that was a mistake, the rescue button below puts it back.' ),
		'resent'   => array( 'success', 'Notification emails sent.' ),
		'justsent' => array( 'warning', 'These emails were sent a few seconds ago, so they were not sent again.' ),
		'nothing'  => array( 'warning', 'No emails were sent: none of the form\'s notifications applied to this entry.' ),
	);
	if ( isset( $notices[ $done ] ) ) {
		printf( '<div class="notice notice-%s"><p>%s</p></div>', esc_attr( $notices[ $done ][0] ), esc_html( $notices[ $done ][1] ) );
	}

	if ( 'done' !== $st['marked'] ) {
		echo '<p style="max-width:720px">A rescue has two steps: marking the entry <strong>Not Spam</strong> here, and making sure the client got the form\'s <strong>notification emails</strong>. The rescue button does whatever is left.</p>';
	}

	// Entry summary
	$fields = cleanpass_build_payload( $entry, $form )['fields'];
	echo '<div style="background:#fff;border:1px solid #c3c4c7;padding:16px 20px;max-width:720px;margin:16px 0">';
	printf( '<p style="margin-top:0"><strong>%s</strong> &middot; entry #%d &middot; %s</p>', esc_html( rgar( $form, 'title' ) ), (int) $entry['id'], esc_html( get_date_from_gmt( $entry['date_created'], 'M j, Y g:i a' ) ) );
	echo '<table class="widefat striped" style="border:0"><tbody>';
	foreach ( array_slice( $fields, 0, 8 ) as $f ) {
		printf( '<tr><th style="width:160px">%s</th><td>%s</td></tr>', esc_html( $f['label'] ), nl2br( esc_html( wp_html_excerpt( $f['value'], 600, '…' ) ) ) );
	}
	echo '</tbody></table>';
	printf( '<p style="margin-bottom:0"><a href="%s">Open the full entry in Gravity Forms</a></p></div>', esc_url( $gfurl ) );

	// The two steps
	echo '<div style="background:#fff;border:1px solid #c3c4c7;padding:16px 20px;max-width:720px">';
	echo cleanpass_steps_html( $entry, $form ); // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts

	if ( 'done' !== $st['marked'] ) {
		if ( 'todo' === $st['notified'] ) {
			$label = 'Rescue: mark Not Spam and send notifications';
		} else {
			$label = 'trash' === $st['marked'] ? 'Restore and mark Not Spam' : 'Mark Not Spam';
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin-top:16px">';
		echo '<input type="hidden" name="action" value="cleanpass_rescue"><input type="hidden" name="entry" value="' . (int) $entry['id'] . '">';
		wp_nonce_field( 'cleanpass_rescue_' . $entry['id'] );
		submit_button( $label, 'primary', 'submit', false );
		echo '</form>';
	}
	echo '</div>';

	// Mark as spam, for junk the filter let through
	if ( 'active' === rgar( $entry, 'status' ) ) {
		echo '<div id="cleanpass-spam" style="background:#fff;border:1px solid #c3c4c7;padding:16px 20px;max-width:720px;margin-top:16px">';
		echo '<p style="margin-top:0"><strong>Not a real enquiry?</strong></p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="cleanpass_spam"><input type="hidden" name="entry" value="' . (int) $entry['id'] . '">';
		wp_nonce_field( 'cleanpass_spam_' . $entry['id'] );
		submit_button( 'Mark as spam', 'secondary', 'submit', false );
		echo '</form><p class="description" style="margin-bottom:0">Moves it to Spam in Gravity Forms. Notification emails that already went out can\'t be taken back.</p></div>';
	}

	// Send or resend the emails, any time
	$notifications = cleanpass_submission_notifications( $form, $entry );
	if ( $notifications ) {
		$again = in_array( $st['notified'], array( 'done', 'original' ), true );
		$label = $again ? 'Resend notification emails' : 'Send notification emails';
		echo '<div id="cleanpass-emails" style="background:#fff;border:1px solid #c3c4c7;padding:16px 20px;max-width:720px;margin-top:16px">';
		echo '<p style="margin-top:0"><strong>Notification emails</strong></p><ul style="margin:0 0 12px 18px;list-style:disc">';
		foreach ( $notifications as $n ) {
			printf( '<li>%s &rarr; %s%s</li>', esc_html( $n['name'] ), esc_html( $n['to'] ), $n['conditional'] ? ' <em>(only if its conditions match)</em>' : '' );
		}
		echo '</ul>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" onsubmit="return confirm(\'Send these emails now? Everyone listed gets them' . ( $again ? ' again' : '' ) . '.\')">';
		echo '<input type="hidden" name="action" value="cleanpass_resend"><input type="hidden" name="entry" value="' . (int) $entry['id'] . '">';
		wp_nonce_field( 'cleanpass_resend_' . $entry['id'] );
		submit_button( $label, 'secondary', 'submit', false );
		echo '</form><p class="description" style="margin-bottom:0">Sends the emails only. The entry\'s status stays as it is.</p></div>';
	}
	echo '</div>';
}

// The same two steps in a box on the Gravity Forms entry screen.
add_filter( 'gform_entry_detail_meta_boxes', function ( $boxes, $entry, $form ) {
	if ( ! cleanpass_can_rescue() ) {
		return $boxes;
	}
	$boxes['cleanpass_rescue'] = array(
		'title'    => 'CleanPass',
		'context'  => 'side',
		'callback' => function ( $args ) {
			try {
				$entry = $args['entry'];
				$form  = $args['form'];
				$st    = cleanpass_rescue_state( $entry, $form );
				echo cleanpass_steps_html( $entry, $form ); // phpcs:ignore WordPress.Security.EscapeOutput
				if ( 'done' !== $st['marked'] ) {
					printf( '<p><a class="button button-primary" href="%s">Rescue this entry</a></p>', esc_url( cleanpass_rescue_url( $entry['id'] ) ) );
				}
				if ( 'done' === $st['marked'] ) {
					printf( '<p><a class="button" href="%s">Mark as spam</a></p>', esc_url( cleanpass_rescue_url( $entry['id'] ) . '#cleanpass-spam' ) );
				}
				if ( 'none' !== $st['notified'] ) {
					printf(
						'<p><a class="button" href="%s">%s</a></p>',
						esc_url( cleanpass_rescue_url( $entry['id'] ) . '#cleanpass-emails' ),
						in_array( $st['notified'], array( 'done', 'original' ), true ) ? 'Resend notification emails' : 'Send notification emails'
					);
				}
			} catch ( \Throwable $e ) {
				cleanpass_log( 'entry box: ' . $e->getMessage() );
			}
		},
	);
	return $boxes;
}, 10, 3 );

/* -------------------------------------------------------------------------- */
/* Sending to the Worker                                                      */
/* -------------------------------------------------------------------------- */

/**
 * Sends one entry, whatever its status. Returns true when the Worker accepted it.
 * Safe to call more than once: the Worker upserts on (site, entry_id) and never touches a stored verdict.
 */
function cleanpass_send_entry( $entry_id ) {
	$entry_id = (int) $entry_id;
	$entry    = GFAPI::get_entry( $entry_id );
	if ( is_wp_error( $entry ) ) {
		return false;
	}
	$form = GFAPI::get_form( $entry['form_id'] );
	if ( ! $form ) {
		return false;
	}

	$r = cleanpass_post( '/v1/ingest', array(
		'site'  => cleanpass_site(),
		'entry' => cleanpass_build_payload( $entry, $form ),
	) );

	if ( $r['ok'] ) {
		gform_update_meta( $entry_id, CLEANPASS_SENT_META, time(), $entry['form_id'] );
	} else {
		gform_delete_meta( $entry_id, CLEANPASS_SENT_META ); // the sweep picks it up
	}
	return $r['ok'];
}

/**
 * Reports a status change. If the Worker has never seen the entry, sends the whole entry instead,
 * then reports the change so a rescue is still recorded. Failures are kept for the daily sweep.
 */
function cleanpass_send_status( $entry_id, $status, $previous ) {
	$entry_id = (int) $entry_id;
	$body     = array(
		'site'            => cleanpass_site(),
		'entry_id'        => $entry_id,
		'status'          => $status,
		'previous_status' => $previous,
	);
	if ( 'deleted' !== $status && cleanpass_notified_iso( $entry_id ) ) {
		$body['notified_at'] = cleanpass_notified_iso( $entry_id );
	}
	$r = cleanpass_post( '/v1/status', $body );

	if ( ! $r['ok'] && 404 === $r['code'] && 'deleted' !== $status ) {
		$r = cleanpass_send_entry( $entry_id )
			? cleanpass_post( '/v1/status', $body )
			: $r;
	}

	if ( 'deleted' === $status ) {
		// The entry and its meta are gone, so a failed delete is remembered in the option instead.
		if ( ! $r['ok'] && 404 !== $r['code'] && 403 !== $r['code'] ) {
			$state           = cleanpass_state();
			$deletes         = isset( $state['failed_deletes'] ) ? (array) $state['failed_deletes'] : array();
			$deletes[ $entry_id ] = $previous;
			cleanpass_update_state( array( 'failed_deletes' => array_slice( $deletes, -500, null, true ) ) );
		}
		return $r['ok'];
	}

	$entry   = GFAPI::get_entry( $entry_id );
	$form_id = is_wp_error( $entry ) ? 0 : (int) $entry['form_id'];
	if ( $r['ok'] ) {
		gform_delete_meta( $entry_id, CLEANPASS_PENDING_META );
	} elseif ( $form_id ) {
		// Keep the earliest "previous" so spam -> trash -> active still counts as a rescue.
		$pending = gform_get_meta( $entry_id, CLEANPASS_PENDING_META );
		$first   = ( is_array( $pending ) && isset( $pending['previous'] ) ) ? $pending['previous'] : $previous;
		gform_update_meta( $entry_id, CLEANPASS_PENDING_META, array( 'status' => $status, 'previous' => $first ), $form_id );
	}
	return $r['ok'];
}

function cleanpass_build_payload( $entry, $form ) {
	$fields  = array();
	$blocked = cleanpass_blocked_types();
	$url     = (string) rgar( $entry, 'source_url' );
	$from_ad = (bool) preg_match( '/[?&](' . implode( '|', cleanpass_ad_params() ) . ')=[^&#]/i', $url );

	foreach ( $form['fields'] as $field ) {
		$label = $field->adminLabel ? $field->adminLabel : $field->label;
		$is_ad = false;
		foreach ( array( $label, $field->label, isset( $field->inputName ) ? $field->inputName : '' ) as $name ) {
			$is_ad = $is_ad || in_array( strtolower( trim( (string) $name ) ), cleanpass_ad_params(), true );
		}
		if ( $is_ad ) {
			$from_ad = $from_ad || '' !== trim( (string) rgar( $entry, (string) $field->id ) );
			continue;
		}
		// Fields visitors never see hold tracking and office notes, not anything they wrote.
		$unseen = isset( $field->visibility ) && in_array( $field->visibility, array( 'hidden', 'administrative' ), true );
		if ( $unseen || in_array( $field->type, $blocked, true ) || ! empty( $field->displayOnly ) ) {
			continue;
		}
		$value = cleanpass_field_value( $field, $entry );
		if ( '' === $value ) {
			continue;
		}
		$item = array(
			'label' => wp_strip_all_tags( (string) $label ),
			'type'  => (string) $field->type,
			'value' => $value,
		);
		if ( 'address' === $field->type ) {
			// The parts by name, so the review can use the town without the street.
			$item['place'] = array(
				'street'  => '' !== trim( (string) rgar( $entry, $field->id . '.1' ) ),
				'town'    => trim( (string) rgar( $entry, $field->id . '.3' ) ),
				'state'   => trim( (string) rgar( $entry, $field->id . '.4' ) ),
				'country' => trim( (string) rgar( $entry, $field->id . '.6' ) ),
			);
		}
		$fields[] = $item;
	}

	$notes = array();
	if ( method_exists( 'GFFormsModel', 'get_lead_notes' ) ) {
		foreach ( (array) GFFormsModel::get_lead_notes( $entry['id'] ) as $note ) {
			if ( isset( $note->note_type ) && 'notification' === $note->note_type ) {
				continue; // only lists who was emailed
			}
			$notes[] = array(
				'by'   => isset( $note->user_name ) ? $note->user_name : '',
				'type' => isset( $note->note_type ) ? $note->note_type : '',
				'date' => isset( $note->date_created ) ? $note->date_created : '',
				'text' => isset( $note->value ) ? wp_strip_all_tags( $note->value ) : '',
			);
		}
	}

	$created = (string) rgar( $entry, 'date_created' ); // GF stores GMT as "Y-m-d H:i:s"
	return array(
		'entry_id'     => (int) $entry['id'],
		'form_id'      => (int) $entry['form_id'],
		'form_title'   => rgar( $form, 'title' ),
		'status'       => rgar( $entry, 'status' ) ? rgar( $entry, 'status' ) : 'active',
		'initial_status' => cleanpass_first_status( $entry ), // null: the Worker goes by the current status
		'submitted_at' => $created ? str_replace( ' ', 'T', $created ) . 'Z' : '',
		'source_url'   => (string) preg_replace( '/[?#].*$/s', '', $url ), // the rest is mostly tracking
		'from_ad'      => $from_ad,
		'ip'           => rgar( $entry, 'ip' ),
		'admin_url'    => admin_url( sprintf( 'admin.php?page=gf_entries&view=entry&id=%d&lid=%d', $entry['form_id'], $entry['id'] ) ),
		'spam_tools'   => cleanpass_detect_tools(),
		'fields'       => $fields,
		'notes'        => $notes,
		'notified_at'  => cleanpass_notified_iso( $entry['id'] ),
	);
}

function cleanpass_field_value( $field, $entry ) {
	$inputs = $field->get_entry_inputs();

	if ( is_array( $inputs ) && ! empty( $inputs ) ) {
		$parts = array();
		foreach ( $inputs as $input ) {
			$v = trim( (string) rgar( $entry, (string) $input['id'] ) );
			if ( '' !== $v ) {
				$parts[] = $v;
			}
		}
		$glue = 'name' === $field->type ? ' ' : ', ';
		return implode( $glue, $parts );
	}

	try {
		$value = $field->get_value_export( $entry, (string) $field->id, true );
	} catch ( \Throwable $e ) {
		$value = rgar( $entry, (string) $field->id );
	}
	if ( is_array( $value ) ) {
		$value = wp_json_encode( $value );
	}
	return trim( wp_strip_all_tags( (string) $value ) );
}

/**
 * Re-sends what the Worker has not acknowledged from the last CLEANPASS_SWEEP_DAYS days: entries never
 * accepted, status changes never accepted, and failed deletes. Then sends a heartbeat.
 * Returns array( 'sent' => int, 'failed' => int ).
 */
function cleanpass_sweep() {
	$sent    = 0;
	$failed  = 0;
	$search  = array( 'start_date' => gmdate( 'Y-m-d', time() - CLEANPASS_SWEEP_DAYS * DAY_IN_SECONDS ) );
	$sorting = array( 'key' => 'id', 'direction' => 'ASC', 'is_numeric' => true );

	foreach ( array( 'active', 'spam', 'trash' ) as $status ) {
		$search['status'] = $status;
		for ( $offset = 0; $offset < CLEANPASS_SWEEP_MAX_SCAN; $offset += 100 ) {
			$entries = GFAPI::get_entries( 0, $search, $sorting, array( 'offset' => $offset, 'page_size' => 100 ) );
			if ( is_wp_error( $entries ) || empty( $entries ) ) {
				break;
			}
			foreach ( $entries as $entry ) {
				if ( cleanpass_is_revoked() ) {
					break 3;
				}
				$id      = (int) $entry['id'];
				$pending = gform_get_meta( $id, CLEANPASS_PENDING_META );
				$tried   = false;
				$ok      = true;
				if ( ! gform_get_meta( $id, CLEANPASS_SENT_META ) ) {
					$tried = true;
					$ok    = cleanpass_send_entry( $id );
				}
				if ( $ok && is_array( $pending ) && isset( $pending['previous'] ) ) {
					// Send the live status with the first unreported previous one, so a missed rescue is still recorded.
					$tried = true;
					$ok    = cleanpass_send_status( $id, (string) $entry['status'], (string) $pending['previous'] );
				}
				if ( $tried ) {
					$ok ? $sent++ : $failed++;
				}
			}
			if ( count( $entries ) < 100 ) {
				break;
			}
		}
	}

	$state   = cleanpass_state();
	$deletes = isset( $state['failed_deletes'] ) ? (array) $state['failed_deletes'] : array();
	if ( $deletes && ! cleanpass_is_revoked() ) {
		$still = array();
		foreach ( $deletes as $id => $previous ) {
			$r = cleanpass_post( '/v1/status', array(
				'site'            => cleanpass_site(),
				'entry_id'        => (int) $id,
				'status'          => 'deleted',
				'previous_status' => (string) $previous,
			) );
			if ( $r['ok'] || 404 === $r['code'] ) {
				$sent++;
			} else {
				$still[ $id ] = $previous;
				$failed++;
			}
		}
		cleanpass_update_state( array( 'failed_deletes' => $still ) );
	}

	if ( ! cleanpass_is_revoked() ) {
		cleanpass_heartbeat( $failed );
		cleanpass_update_state( array( 'last_sweep' => array( 'at' => time(), 'sent' => $sent, 'failed' => $failed ) ) );
	}
	return array( 'sent' => $sent, 'failed' => $failed );
}

// The login page, if a security plugin moved it; '' if it's in the usual place. On those sites a signed-out person who
// follows a wp-admin link gets a 404, so the dashboard sends them by way of this page.
function cleanpass_login_url() {
	try {
		$url = (string) wp_login_url();
	} catch ( \Throwable $e ) {
		return '';
	}
	$parts = (array) wp_parse_url( $url );
	if ( ! preg_match( '#^https?://#i', $url ) || ( $parts['host'] ?? '' ) !== wp_parse_url( admin_url(), PHP_URL_HOST ) ) {
		return '';
	}
	return 'wp-login.php' === basename( $parts['path'] ?? '' ) && empty( $parts['query'] ) ? '' : $url;
}

// People who are already signed in go straight to the entry. Plugins that move the login page would drop them on the
// WordPress home screen. Runs before those plugins act (wp_loaded), and only ever leads to an entry's own pages.
add_action( 'init', function () {
	if ( ! isset( $_GET['cleanpass_go'], $_GET['redirect_to'] ) || ! is_string( $_GET['redirect_to'] ) || ! is_user_logged_in() ) {
		return;
	}
	$to   = wp_unslash( $_GET['redirect_to'] );
	$bare = function ( $url ) {
		return preg_replace( '#^https?:#i', '', $url );
	};
	foreach ( array( 'cleanpass-rescue', 'gf_entries' ) as $page ) {
		if ( 0 === strpos( $bare( $to ), $bare( admin_url( "admin.php?page=$page&" ) ) ) ) {
			wp_safe_redirect( $to );
			exit;
		}
	}
}, 1 );

function cleanpass_heartbeat( $unsent = 0 ) {
	$since = gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS );
	$all   = GFAPI::count_entries( 0, array( 'start_date' => $since ) );
	$spam  = GFAPI::count_entries( 0, array( 'status' => 'spam', 'start_date' => $since ) );

	$r = cleanpass_post( '/v1/heartbeat', array(
		'site'             => cleanpass_site(),
		'plugin_version'   => CLEANPASS_VERSION,
		'gf_version'       => class_exists( 'GFForms' ) ? GFForms::$version : '',
		'spam_tools'       => cleanpass_detect_tools(),
		'entries_last_24h' => is_wp_error( $all ) ? null : (int) $all,
		'spam_last_24h'    => is_wp_error( $spam ) ? null : (int) $spam,
		'unsent'        => (int) $unsent,
		'login_url'     => cleanpass_login_url(),
	) );
	return $r['ok'];
}

/** Which anti-spam plugins are active, so the review can compare filters across sites. */
function cleanpass_detect_tools() {
	static $found = null;
	if ( null !== $found ) {
		return $found;
	}
	$known = array(
		'akismet/'                     => 'akismet',
		'gravityformsakismet/'         => 'gf-akismet-addon',
		'cleantalk-spam-protect/'      => 'cleantalk',
		'breakwater/'                  => 'breakwater',
		'antispam-bee/'                => 'antispam-bee',
		'honeypot/'                    => 'wp-armour',
		'gravity-forms-zero-spam/'     => 'gf-zero-spam',
		'gravityformsrecaptcha/'       => 'gf-recaptcha',
		'gravityformsturnstile/'       => 'gf-turnstile',
		'simple-cloudflare-turnstile/' => 'turnstile',
	);
	$active = (array) get_option( 'active_plugins', array() );
	if ( is_multisite() ) {
		$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
	}
	$found = array();
	foreach ( $active as $plugin ) {
		foreach ( $known as $prefix => $name ) {
			if ( 0 === strpos( $plugin, $prefix ) ) {
				$found[] = $name;
			}
		}
	}
	$found = array_values( array_unique( $found ) );
	return $found;
}

/**
 * Signed POST to the Worker. Returns array( 'ok' => bool, 'code' => int, 'error' => string ).
 * A 403 site_revoked stops all further sends until a different key is configured.
 */
function cleanpass_post( $path, $data ) {
	if ( ! cleanpass_configured() ) {
		return array( 'ok' => false, 'code' => 0, 'error' => 'not_configured' );
	}
	if ( cleanpass_is_revoked() ) {
		return array( 'ok' => false, 'code' => 403, 'error' => 'site_revoked' );
	}
	if ( ! cleanpass_address_matches() ) {
		return array( 'ok' => false, 'code' => 0, 'error' => 'address_changed' );
	}

	$body = wp_json_encode( $data );
	$ts   = (string) time();
	$sig  = hash_hmac( 'sha256', $ts . '.' . $body, cleanpass_key() );

	$response = wp_remote_post( cleanpass_url() . $path, array(
		'timeout'     => CLEANPASS_TIMEOUT,
		'redirection' => 0,
		'data_format' => 'body',
		'body'        => $body,
		'headers'     => array(
			'Content-Type'      => 'application/json',
			'X-CleanPass-Site'      => cleanpass_site(),
			'X-CleanPass-Timestamp' => $ts,
			'X-CleanPass-Signature' => $sig,
		),
	) );

	if ( is_wp_error( $response ) ) {
		cleanpass_log( sprintf( '%s failed: %s', $path, $response->get_error_message() ) );
		return array( 'ok' => false, 'code' => 0, 'error' => 'transport' );
	}

	$code    = (int) wp_remote_retrieve_response_code( $response );
	$decoded = json_decode( (string) wp_remote_retrieve_body( $response ), true );
	$error   = is_array( $decoded ) && isset( $decoded['error'] ) ? (string) $decoded['error'] : '';

	if ( $code >= 200 && $code < 300 ) {
		$state = cleanpass_state();
		if ( ! empty( $state['auth_error'] ) || time() - (int) ( $state['last_ok_at'] ?? 0 ) > 300 ) {
			cleanpass_update_state( array( 'auth_error' => '', 'auth_error_at' => 0, 'last_ok_at' => time() ) );
		}
		return array( 'ok' => true, 'code' => $code, 'error' => '' );
	}

	if ( 403 === $code && 'site_revoked' === $error ) {
		cleanpass_update_state( array( 'revoked_at' => time(), 'revoked_key' => cleanpass_key_fingerprint() ) );
		cleanpass_log( 'the Worker revoked this site; sending stopped until a new key is saved in Forms > CleanPass.' );
	} elseif ( 401 === $code && in_array( $error, array( 'bad_signature', 'unknown_site', 'timestamp_out_of_range' ), true ) ) {
		cleanpass_update_state( array( 'auth_error' => $error, 'auth_error_at' => time() ) );
	}

	// 404 unknown_entry on /v1/status is expected; the caller sends the whole entry.
	if ( ! ( 404 === $code && 'unknown_entry' === $error ) ) {
		cleanpass_log( sprintf( '%s failed (HTTP %d): %s', $path, $code, $error ? $error : 'no error code' ) );
	}
	return array( 'ok' => false, 'code' => $code, 'error' => $error );
}

function cleanpass_log( $message ) {
	$msg = 'CleanPass: ' . $message;
	if ( class_exists( 'GFCommon' ) && method_exists( 'GFCommon', 'log_error' ) ) {
		GFCommon::log_error( $msg );
	}
	error_log( $msg ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
}

/* -------------------------------------------------------------------------- */
/* WP-CLI                                                                     */
/* -------------------------------------------------------------------------- */

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	WP_CLI::add_command( 'cleanpass', new class() {
		/**
		 * Show config and send a heartbeat to test the connection.
		 */
		public function status() {
			$state    = cleanpass_state();
			$settings = cleanpass_settings();
			WP_CLI::log( 'Site:        ' . cleanpass_site() );
			WP_CLI::log( 'Worker URL:  ' . cleanpass_url() );
			WP_CLI::log( 'Key saved:   ' . ( cleanpass_configured() ? 'yes, on ' . gmdate( 'Y-m-d H:i', (int) $settings['saved_at'] ) . ' UTC' : 'no' ) );
			WP_CLI::log( 'Environment: ' . ( function_exists( 'wp_get_environment_type' ) ? wp_get_environment_type() : 'unknown' ) . ( $settings['any_env'] ? ' (sending from any environment is on)' : '' ) );
			WP_CLI::log( 'Spam tools:  ' . implode( ', ', cleanpass_detect_tools() ) );
			WP_CLI::log( 'Revoked:     ' . ( cleanpass_is_revoked() ? 'yes, on ' . gmdate( 'Y-m-d H:i', (int) $state['revoked_at'] ) . ' UTC' : 'no' ) );
			if ( ! empty( $state['auth_error'] ) ) {
				WP_CLI::log( 'Last refusal: ' . $state['auth_error'] . ' at ' . gmdate( 'Y-m-d H:i', (int) $state['auth_error_at'] ) . ' UTC' );
			}
			if ( ! empty( $state['failed_deletes'] ) ) {
				WP_CLI::log( 'Unsent deletes: ' . count( $state['failed_deletes'] ) );
			}
			if ( ! cleanpass_enabled() ) {
				WP_CLI::error( 'CleanPass is off. ' . cleanpass_off_reason() );
			}
			cleanpass_heartbeat() ? WP_CLI::success( 'Heartbeat accepted.' ) : WP_CLI::error( 'Heartbeat failed; see the PHP error log.' );
		}

		/**
		 * Save the CleanPass key, read from STDIN so it stays out of shell history, then test it.
		 *
		 * ## EXAMPLES
		 *
		 *     wp cleanpass set-key < key.txt
		 *
		 * @subcommand set-key
		 */
		public function set_key() {
			$error = cleanpass_apply_key( (string) stream_get_contents( STDIN ) );
			if ( $error ) {
				WP_CLI::error( $error );
			}
			WP_CLI::log( 'Key saved for ' . cleanpass_site() . '.' );
			$this->status(); // stops here if the key is refused
			$this->sweep();
		}

		/**
		 * Send everything from the last 14 days that the Worker has not acknowledged, then a heartbeat.
		 */
		public function sweep() {
			if ( ! cleanpass_enabled() ) {
				WP_CLI::error( 'CleanPass is off.' );
			}
			$r = cleanpass_sweep();
			WP_CLI::success( sprintf( 'Sent %d, failed %d.', $r['sent'], $r['failed'] ) );
		}

		/**
		 * Send one entry now.
		 *
		 * <entry_id>
		 * : The Gravity Forms entry ID.
		 */
		public function send( $args ) {
			if ( ! cleanpass_enabled() ) {
				WP_CLI::error( 'CleanPass is off.' );
			}
			cleanpass_send_entry( (int) $args[0] ) ? WP_CLI::success( 'Sent.' ) : WP_CLI::error( 'Failed; see the PHP error log.' );
		}
	} );
}
