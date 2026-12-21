<?php
/**
 * Plugin Name: LifeX GF Relay
 * Description: Sends every Gravity Forms entry, spam or not, to the LifeX review Worker, and reports later status changes (Not Spam, spam, trash, restore, delete). Sends the missed notifications when an entry is marked Not Spam.
 * Version:     2.0.0
 * Author:      LifeX Marketing
 * Requires PHP: 7.4
 *
 * Install as a regular plugin: wp-content/plugins/lifex-gf-spam-relay.php (or in its own folder).
 *
 * Required in wp-config.php:
 *   define( 'LIFEX_RELAY_URL', 'https://lifex-gf-relay.lifex-marketing.workers.dev' );
 *   define( 'LIFEX_RELAY_KEY', '<64-hex key from POST /v1/admin/sites/<site>/key>' );
 *
 * Optional:
 *   define( 'LIFEX_RELAY_SITE', 'example.com' );          // override the host that identifies this site
 *   define( 'LIFEX_RELAY_FORCE', true );                  // relay even when WP_ENVIRONMENT_TYPE is not "production"
 *   define( 'LIFEX_RELAY_RESEND_ON_RESCUE', false );      // don't send notifications when an entry is marked Not Spam
 *
 * WP-CLI:
 *   wp lifex-relay status        show config and test the connection (sends a heartbeat)
 *   wp lifex-relay sweep         send entries from the last 14 days that the Worker has not acknowledged
 *   wp lifex-relay send <id>     send one entry now
 *
 * Rescue page: wp-admin/admin.php?page=lifex-relay-rescue&entry=<id> (linked from the LifeX dashboard and
 * from the box on each Gravity Forms entry). One click does both halves of a rescue: marks the entry Not Spam
 * and sends the form's notification emails. Works even before the Worker constants are set.
 *
 * Every handler catches its own errors, so a relay problem can never break a form submission.
 */

defined( 'ABSPATH' ) || exit;

define( 'LIFEX_RELAY_VERSION', '2.0.0' );
define( 'LIFEX_RELAY_META', 'lifex_relayed' );                // unix time the Worker last acknowledged the entry
define( 'LIFEX_RELAY_PENDING_META', 'lifex_relay_pending' );  // a status change the Worker has not acknowledged yet
define( 'LIFEX_RELAY_RESCUE_META', 'lifex_rescue_notified' );
define( 'LIFEX_RELAY_STATE_OPTION', 'lifex_relay_state' );    // revoked flag, last error, failed deletes
define( 'LIFEX_RELAY_SWEEP_DAYS', 14 );
define( 'LIFEX_RELAY_SWEEP_MAX_SCAN', 3000 );
define( 'LIFEX_RELAY_TIMEOUT', 5 );

/** Field types that never leave the site. */
function lifex_relay_blocked_types() {
	return array( 'password', 'creditcard', 'stripe_creditcard', 'square_creditcard', 'paypal_creditcard', 'captcha', 'honeypot', 'html', 'section', 'page' );
}

/* -------------------------------------------------------------------------- */
/* Config and state                                                           */
/* -------------------------------------------------------------------------- */

function lifex_relay_configured() {
	return defined( 'LIFEX_RELAY_URL' ) && defined( 'LIFEX_RELAY_KEY' ) && LIFEX_RELAY_URL && LIFEX_RELAY_KEY;
}

function lifex_relay_is_production() {
	if ( defined( 'LIFEX_RELAY_FORCE' ) && LIFEX_RELAY_FORCE ) {
		return true;
	}
	return ! function_exists( 'wp_get_environment_type' ) || 'production' === wp_get_environment_type();
}

/** True when this site should talk to the Worker right now. */
function lifex_relay_enabled() {
	return lifex_relay_configured()
		&& class_exists( 'GFAPI' )
		&& lifex_relay_is_production() // keeps staging copies from reporting as the live site
		&& ! lifex_relay_is_revoked();
}

function lifex_relay_site() {
	$host = defined( 'LIFEX_RELAY_SITE' ) ? LIFEX_RELAY_SITE : wp_parse_url( home_url(), PHP_URL_HOST );
	$host = strtolower( trim( (string) $host ) );
	return preg_replace( '/^www\./', '', $host );
}

/** Fingerprint of the configured key, so a revocation only sticks until a new key is set. */
function lifex_relay_key_fingerprint() {
	return defined( 'LIFEX_RELAY_KEY' ) ? substr( hash( 'sha256', (string) LIFEX_RELAY_KEY ), 0, 16 ) : '';
}

function lifex_relay_state() {
	$state = get_option( LIFEX_RELAY_STATE_OPTION, array() );
	return is_array( $state ) ? $state : array();
}

function lifex_relay_update_state( array $changes ) {
	$state = array_merge( lifex_relay_state(), $changes );
	update_option( LIFEX_RELAY_STATE_OPTION, $state, false );
}

function lifex_relay_is_revoked() {
	$state = lifex_relay_state();
	return ! empty( $state['revoked_at'] ) && isset( $state['revoked_key'] ) && $state['revoked_key'] === lifex_relay_key_fingerprint();
}

/* -------------------------------------------------------------------------- */
/* Hooks                                                                      */
/* -------------------------------------------------------------------------- */

/**
 * Work is queued during the request and sent on shutdown, after the visitor's response has been
 * flushed where PHP-FPM allows it, so a slow Worker never slows down a form submission.
 */
function lifex_relay_queue( $type, $entry_id, $extra = array() ) {
	global $lifex_relay_queue;
	if ( ! is_array( $lifex_relay_queue ) ) {
		$lifex_relay_queue = array();
		add_action( 'shutdown', 'lifex_relay_flush_queue', 999 );
	}
	$entry_id = (int) $entry_id;
	if ( $entry_id <= 0 ) {
		return;
	}
	if ( 'ingest' === $type ) {
		// One ingest per entry per request; a later status event still runs after it.
		$lifex_relay_queue[ 'ingest:' . $entry_id ] = array( 'ingest', $entry_id, $extra );
	} else {
		// Identical status reports in one request (e.g. the hook and the rescue page) are sent once.
		$lifex_relay_queue[ $type . ':' . $entry_id . ':' . md5( wp_json_encode( $extra ) ) ] = array( $type, $entry_id, $extra );
	}
}

function lifex_relay_flush_queue() {
	global $lifex_relay_queue;
	if ( empty( $lifex_relay_queue ) ) {
		return;
	}
	$jobs              = $lifex_relay_queue;
	$lifex_relay_queue = array();

	if ( function_exists( 'fastcgi_finish_request' ) && ! ( defined( 'WP_CLI' ) && WP_CLI ) && ! headers_sent() ) {
		// Nothing else is printed after this point; the visitor already has the page.
		@fastcgi_finish_request(); // phpcs:ignore WordPress.PHP.NoSilencedErrors
	}
	ignore_user_abort( true );

	foreach ( $jobs as $job ) {
		try {
			list( $type, $entry_id, $extra ) = $job;
			if ( 'ingest' === $type ) {
				lifex_relay_send_entry( $entry_id );
			} elseif ( 'status' === $type ) {
				lifex_relay_send_status( $entry_id, $extra['status'], $extra['previous'] );
			}
		} catch ( \Throwable $e ) {
			lifex_relay_log( 'queued ' . $job[0] . ' for entry ' . $job[1] . ' threw: ' . $e->getMessage() );
		}
	}
}

// Every new submission, spam or not. Gravity Forms runs this hook for spam entries too.
add_action( 'gform_after_submission', function ( $entry, $form ) {
	try {
		if ( lifex_relay_enabled() ) {
			lifex_relay_queue( 'ingest', rgar( $entry, 'id' ) );
		}
	} catch ( \Throwable $e ) {
		lifex_relay_log( 'gform_after_submission: ' . $e->getMessage() );
	}
}, 99, 2 );

// Entries added or edited by code (imports, other plugins, the REST API).
add_action( 'gform_post_add_entry', function ( $entry, $form ) {
	try {
		if ( lifex_relay_enabled() ) {
			lifex_relay_queue( 'ingest', rgar( $entry, 'id' ) );
		}
	} catch ( \Throwable $e ) {
		lifex_relay_log( 'gform_post_add_entry: ' . $e->getMessage() );
	}
}, 99, 2 );

add_action( 'gform_post_update_entry', function ( $entry, $original_entry ) {
	try {
		if ( lifex_relay_enabled() ) {
			lifex_relay_queue( 'ingest', rgar( $entry, 'id' ) );
		}
	} catch ( \Throwable $e ) {
		lifex_relay_log( 'gform_post_update_entry: ' . $e->getMessage() );
	}
}, 99, 2 );

// Edited on the entry detail page.
add_action( 'gform_after_update_entry', function ( $form, $entry_id, $original_entry = null ) {
	try {
		if ( lifex_relay_enabled() ) {
			lifex_relay_queue( 'ingest', $entry_id );
		}
	} catch ( \Throwable $e ) {
		lifex_relay_log( 'gform_after_update_entry: ' . $e->getMessage() );
	}
}, 99, 3 );

// Marked spam, Not Spam, trashed or restored, one at a time or in bulk.
add_action( 'gform_update_status', function ( $entry_id, $new_status, $previous_status ) {
	$entry_id = (int) $entry_id;
	try {
		// Rescued: Gravity Forms runs add-on feeds on Not Spam but does not send notifications. Send them now.
		// This runs even where the Worker is not configured (and on staging), since it only affects this site.
		if ( 'spam' === $previous_status && 'active' === $new_status ) {
			lifex_relay_send_rescue_notifications( $entry_id );
		}
	} catch ( \Throwable $e ) {
		lifex_relay_log( 'rescue notifications for entry ' . $entry_id . ': ' . $e->getMessage() );
	}

	try {
		if ( lifex_relay_enabled() && $new_status !== $previous_status ) {
			lifex_relay_queue( 'status', $entry_id, array( 'status' => (string) $new_status, 'previous' => (string) $previous_status ) );
		}
	} catch ( \Throwable $e ) {
		lifex_relay_log( 'gform_update_status: ' . $e->getMessage() );
	}
}, 10, 3 );

// Deleted permanently. The entry is gone by shutdown, so its last status is read now.
add_action( 'gform_delete_entry', function ( $entry_id ) {
	try {
		if ( ! lifex_relay_enabled() ) {
			return;
		}
		$entry    = GFAPI::get_entry( $entry_id );
		$previous = is_wp_error( $entry ) ? '' : (string) rgar( $entry, 'status' );
		lifex_relay_queue( 'status', $entry_id, array( 'status' => 'deleted', 'previous' => $previous ) );
	} catch ( \Throwable $e ) {
		lifex_relay_log( 'gform_delete_entry: ' . $e->getMessage() );
	}
}, 10, 1 );

// Daily sweep + heartbeat. The random offset spreads the fleet across the hour.
add_action( 'init', function () {
	if ( lifex_relay_configured() && lifex_relay_is_production() && ! wp_next_scheduled( 'lifex_relay_daily' ) ) {
		wp_schedule_event( time() + wp_rand( 300, 3600 ), 'daily', 'lifex_relay_daily' );
	}
} );

add_action( 'lifex_relay_daily', function () {
	try {
		if ( lifex_relay_enabled() ) {
			lifex_relay_sweep();
		}
	} catch ( \Throwable $e ) {
		lifex_relay_log( 'daily sweep: ' . $e->getMessage() );
	}
} );

register_deactivation_hook( __FILE__, function () {
	wp_clear_scheduled_hook( 'lifex_relay_daily' );
} );

// Tell admins when the Worker has shut this site off, or keeps refusing it.
add_action( 'admin_notices', function () {
	if ( ! current_user_can( 'manage_options' ) || ! lifex_relay_configured() ) {
		return;
	}
	$state = lifex_relay_state();
	if ( lifex_relay_is_revoked() ) {
		printf(
			'<div class="notice notice-error"><p><strong>LifeX GF Relay:</strong> %s</p></div>',
			esc_html( sprintf( 'This site\'s relay key was revoked on %s, so form entries are no longer sent for review. Contact LifeX for a new key.', gmdate( 'Y-m-d', (int) $state['revoked_at'] ) ) )
		);
		return;
	}
	if ( ! empty( $state['auth_error'] ) && ! empty( $state['auth_error_at'] ) && time() - (int) $state['auth_error_at'] < 2 * DAY_IN_SECONDS ) {
		printf(
			'<div class="notice notice-warning"><p><strong>LifeX GF Relay:</strong> %s</p></div>',
			esc_html( sprintf( 'The review Worker is refusing this site (%s). Check LIFEX_RELAY_KEY and LIFEX_RELAY_SITE in wp-config.php.', $state['auth_error'] ) )
		);
	}
} );

/* -------------------------------------------------------------------------- */
/* Rescue notifications                                                       */
/* -------------------------------------------------------------------------- */

/**
 * Sends the form's "form_submission" notifications for an entry that was just marked Not Spam,
 * so the client gets the lead email they missed. Runs once per entry and leaves an entry note.
 * Works on every site with the plugin installed, even before the Worker constants are set.
 */
function lifex_relay_send_rescue_notifications( $entry_id ) {
	if ( defined( 'LIFEX_RELAY_RESEND_ON_RESCUE' ) && ! LIFEX_RELAY_RESEND_ON_RESCUE ) {
		return false;
	}
	if ( ! class_exists( 'GFAPI' ) || gform_get_meta( $entry_id, LIFEX_RELAY_RESCUE_META ) ) {
		return false;
	}
	$entry = GFAPI::get_entry( $entry_id );
	if ( is_wp_error( $entry ) || 'active' !== rgar( $entry, 'status' ) ) {
		return false;
	}
	$form = GFAPI::get_form( $entry['form_id'] );
	if ( ! $form ) {
		return false;
	}

	// Mark first so a double click or a bulk action re-firing the hook can never send twice.
	gform_update_meta( $entry_id, LIFEX_RELAY_RESCUE_META, time(), $entry['form_id'] );

	$sent = GFAPI::send_notifications( $form, $entry, 'form_submission' );
	$ids  = is_array( $sent ) ? implode( ', ', $sent ) : '';
	$user = wp_get_current_user();
	$who  = ( $user && $user->exists() ) ? $user->display_name : 'LifeX GF Relay';
	$note = $ids
		? sprintf( 'Marked Not Spam by %s. LifeX GF Relay sent the submission notifications (IDs: %s).', $who, $ids )
		: sprintf( 'Marked Not Spam by %s. LifeX GF Relay found no submission notifications to send.', $who );

	if ( method_exists( 'GFAPI', 'add_note' ) ) {
		GFAPI::add_note( $entry_id, 0, 'LifeX GF Relay', $note );
	} elseif ( method_exists( 'GFFormsModel', 'add_note' ) ) {
		GFFormsModel::add_note( $entry_id, 0, 'LifeX GF Relay', $note );
	}
	return (bool) $ids;
}

/** When the relay sent this entry's notifications after a rescue, as ISO 8601 UTC, or null. */
function lifex_relay_notified_iso( $entry_id ) {
	$t = (int) gform_get_meta( (int) $entry_id, LIFEX_RELAY_RESCUE_META );
	return $t ? gmdate( 'Y-m-d\TH:i:s\Z', $t ) : null;
}

/* -------------------------------------------------------------------------- */
/* Rescue page: both halves of a rescue in one click                          */
/* -------------------------------------------------------------------------- */

function lifex_relay_can_rescue() {
	if ( class_exists( 'GFCommon' ) && method_exists( 'GFCommon', 'current_user_can_any' ) ) {
		return (bool) GFCommon::current_user_can_any( array( 'gravityforms_edit_entries' ) );
	}
	return current_user_can( 'manage_options' );
}

function lifex_relay_rescue_url( $entry_id ) {
	return admin_url( 'admin.php?page=lifex-relay-rescue&entry=' . (int) $entry_id );
}

function lifex_relay_resend_enabled() {
	return ! ( defined( 'LIFEX_RELAY_RESEND_ON_RESCUE' ) && ! LIFEX_RELAY_RESEND_ON_RESCUE );
}

/** The form's active "form submission" notifications, with who each one goes to, for display. */
function lifex_relay_submission_notifications( $form, $entry ) {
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
 * notified: done | todo | none (form has no submission notifications) | off (resend turned off) | unknown
 *           (active entry the relay never sent for: either it was never spam and GF sent them at submission,
 *           or it was rescued before this plugin was installed)
 */
function lifex_relay_rescue_state( $entry, $form ) {
	$status = rgar( $entry, 'status' );
	$marked = 'active' === $status ? 'done' : ( 'trash' === $status ? 'trash' : 'todo' );
	if ( ! lifex_relay_submission_notifications( $form, $entry ) ) {
		$notified = 'none';
	} elseif ( lifex_relay_notified_iso( $entry['id'] ) ) {
		$notified = 'done';
	} elseif ( ! lifex_relay_resend_enabled() ) {
		$notified = 'off';
	} else {
		$notified = 'done' === $marked ? 'unknown' : 'todo';
	}
	return array( 'marked' => $marked, 'notified' => $notified );
}

add_action( 'admin_menu', function () {
	// Not in the menu; reached by link. Access is checked when the page renders.
	add_submenu_page( '', 'Rescue form entry', 'Rescue form entry', 'read', 'lifex-relay-rescue', 'lifex_relay_render_rescue_page' );
} );

add_action( 'admin_post_lifex_relay_rescue', function () {
	$entry_id = isset( $_POST['entry'] ) ? absint( $_POST['entry'] ) : 0;
	check_admin_referer( 'lifex_relay_rescue_' . $entry_id );
	if ( ! lifex_relay_can_rescue() || ! class_exists( 'GFAPI' ) ) {
		wp_die( 'You are not allowed to rescue form entries.', 403 );
	}
	$entry = GFAPI::get_entry( $entry_id );
	if ( is_wp_error( $entry ) ) {
		wp_die( 'That form entry no longer exists.', 404 );
	}

	$before = (string) rgar( $entry, 'status' );
	$force  = ! empty( $_POST['send_anyway'] );
	$error  = '';
	try {
		// Step 1: Not Spam. This fires gform_update_status, whose handler sends the notifications for a
		// spam -> active change and reports the change to the Worker.
		if ( 'active' !== $before ) {
			GFAPI::update_entry_property( $entry_id, 'status', 'active' );
		}
		// Step 2: notifications, for the cases the hook doesn't cover (restored from trash, or an active
		// entry someone confirmed never got them). Never sends twice: the function checks its own marker.
		if ( 'spam' !== $before && ( 'trash' === $before || $force ) ) {
			lifex_relay_send_rescue_notifications( $entry_id );
		}
		if ( lifex_relay_enabled() ) {
			lifex_relay_queue( 'status', $entry_id, array( 'status' => 'active', 'previous' => $before ) );
		}
	} catch ( \Throwable $e ) {
		$error = $e->getMessage();
		lifex_relay_log( 'rescue page, entry ' . $entry_id . ': ' . $error );
	}

	wp_safe_redirect( add_query_arg(
		array( 'page' => 'lifex-relay-rescue', 'entry' => $entry_id, 'done' => $error ? 'error' : '1' ),
		admin_url( 'admin.php' )
	) );
	exit;
} );

function lifex_relay_step_html( $state, $done_text, $todo_text, $extra = '' ) {
	$icons = array( 'done' => '&#10004;', 'todo' => '&#9675;', 'warn' => '!', 'na' => '&#8211;' );
	$color = array( 'done' => '#00a32a', 'todo' => '#787c82', 'warn' => '#dba617', 'na' => '#787c82' );
	return sprintf(
		'<li style="margin:0 0 10px;display:flex;gap:10px;align-items:flex-start"><span style="font-weight:700;color:%s;width:16px;text-align:center">%s</span><span>%s%s</span></li>',
		esc_attr( $color[ $state ] ), $icons[ $state ], 'done' === $state ? $done_text : $todo_text, $extra
	);
}

/** The two steps as a list. Used by the rescue page and the entry box. */
function lifex_relay_steps_html( $entry, $form ) {
	$st    = lifex_relay_rescue_state( $entry, $form );
	$when  = lifex_relay_notified_iso( $entry['id'] );
	$html  = '<ol style="list-style:none;margin:0;padding:0">';
	$html .= lifex_relay_step_html(
		'done' === $st['marked'] ? 'done' : 'todo',
		'<strong>Marked Not Spam</strong> on this site',
		'trash' === $st['marked'] ? '<strong>Restore from Trash</strong> and mark Not Spam' : '<strong>Mark Not Spam</strong> on this site (it is in Spam now)'
	);
	$notif = array(
		'done'    => array( 'done', '<strong>Notification emails sent</strong>' . ( $when ? ' ' . esc_html( get_date_from_gmt( str_replace( array( 'T', 'Z' ), array( ' ', '' ), $when ), 'M j, Y g:i a' ) ) : '' ) ),
		'todo'    => array( 'todo', '<strong>Send the notification emails</strong> the client missed' ),
		'none'    => array( 'na', 'No notification emails to send: this form has no submission notifications' ),
		'off'     => array( 'na', 'Notification emails are turned off for rescues on this site (LIFEX_RELAY_RESEND_ON_RESCUE)' ),
		'unknown' => array( 'warn', '<strong>Notification emails:</strong> not sent by the relay. If this entry was never spam, Gravity Forms already sent them when it was submitted.' ),
	);
	list( $icon, $text ) = $notif[ $st['notified'] ];
	$html .= lifex_relay_step_html( $icon, $text, $text );
	return $html . '</ol>';
}

function lifex_relay_render_rescue_page() {
	if ( ! lifex_relay_can_rescue() ) {
		wp_die( 'You are not allowed to rescue form entries.', 403 );
	}
	$entry_id = isset( $_GET['entry'] ) ? absint( $_GET['entry'] ) : 0;
	$entry    = class_exists( 'GFAPI' ) ? GFAPI::get_entry( $entry_id ) : new WP_Error( 'no_gf', 'Gravity Forms is not active.' );
	echo '<div class="wrap"><h1>Rescue form entry</h1>';
	if ( is_wp_error( $entry ) ) {
		echo '<div class="notice notice-error"><p>' . esc_html( 'Entry ' . $entry_id . ' was not found on this site. It may have been deleted.' ) . '</p></div></div>';
		return;
	}
	$form  = GFAPI::get_form( $entry['form_id'] );
	$st    = lifex_relay_rescue_state( $entry, $form );
	$done  = isset( $_GET['done'] ) ? sanitize_key( $_GET['done'] ) : '';
	$gfurl = admin_url( sprintf( 'admin.php?page=gf_entries&view=entry&id=%d&lid=%d', $entry['form_id'], $entry['id'] ) );

	if ( 'error' === $done ) {
		echo '<div class="notice notice-error"><p>Something went wrong during the rescue. The steps below show what finished; the PHP error log has details.</p></div>';
	} elseif ( '1' === $done ) {
		echo '<div class="notice notice-success"><p>Rescue finished. Both steps are shown below.</p></div>';
	}

	echo '<p style="max-width:720px">A rescue has two steps: marking the entry <strong>Not Spam</strong> here, and sending the form\'s <strong>notification emails</strong> so the client gets the lead they missed. The button does both.</p>';

	// Entry summary
	$fields = lifex_relay_build_payload( $entry, $form )['fields'];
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
	echo lifex_relay_steps_html( $entry, $form ); // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts

	$notifications = lifex_relay_submission_notifications( $form, $entry );
	if ( $notifications && in_array( $st['notified'], array( 'todo', 'unknown' ), true ) ) {
		echo '<p style="margin:12px 0 4px"><strong>Emails that will be sent:</strong></p><ul style="margin:0 0 0 18px;list-style:disc">';
		foreach ( $notifications as $n ) {
			printf( '<li>%s &rarr; %s%s</li>', esc_html( $n['name'] ), esc_html( $n['to'] ), $n['conditional'] ? ' <em>(only if its conditions match)</em>' : '' );
		}
		echo '</ul>';
	}

	$needs_mark   = 'done' !== $st['marked'];
	$needs_notify = in_array( $st['notified'], array( 'todo', 'unknown' ), true );
	if ( $needs_mark || $needs_notify ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin-top:16px">';
		echo '<input type="hidden" name="action" value="lifex_relay_rescue"><input type="hidden" name="entry" value="' . (int) $entry['id'] . '">';
		wp_nonce_field( 'lifex_relay_rescue_' . $entry['id'] );
		if ( 'unknown' === $st['notified'] ) {
			echo '<p><label><input type="checkbox" name="send_anyway" value="1" required> I checked: the client never got this entry\'s notification emails. Send them now.</label></p>';
			$label = 'Send notification emails';
		} elseif ( $needs_mark && 'todo' === $st['notified'] ) {
			$label = 'Rescue: mark Not Spam and send notifications';
		} else {
			$label = 'trash' === $st['marked'] ? 'Restore and mark Not Spam' : 'Mark Not Spam';
		}
		submit_button( $label, 'primary', 'submit', false );
		echo '</form>';
	} else {
		echo '<p style="margin-bottom:0"><strong>Nothing left to do.</strong></p>';
	}
	echo '</div></div>';
}

// The same two steps in a box on the Gravity Forms entry screen.
add_filter( 'gform_entry_detail_meta_boxes', function ( $boxes, $entry, $form ) {
	if ( ! lifex_relay_can_rescue() ) {
		return $boxes;
	}
	$boxes['lifex_relay_rescue'] = array(
		'title'    => 'LifeX rescue',
		'context'  => 'side',
		'callback' => function ( $args ) {
			try {
				$entry = $args['entry'];
				$form  = $args['form'];
				$st    = lifex_relay_rescue_state( $entry, $form );
				echo lifex_relay_steps_html( $entry, $form ); // phpcs:ignore WordPress.Security.EscapeOutput
				if ( 'done' !== $st['marked'] || 'todo' === $st['notified'] ) {
					printf( '<p><a class="button button-primary" href="%s">Rescue this entry</a></p>', esc_url( lifex_relay_rescue_url( $entry['id'] ) ) );
				}
			} catch ( \Throwable $e ) {
				lifex_relay_log( 'entry box: ' . $e->getMessage() );
			}
		},
	);
	return $boxes;
}, 10, 3 );

/* -------------------------------------------------------------------------- */
/* Relay                                                                      */
/* -------------------------------------------------------------------------- */

/**
 * Sends one entry, whatever its status. Returns true when the Worker accepted it.
 * Safe to call more than once: the Worker upserts on (site, entry_id) and never touches a stored verdict.
 */
function lifex_relay_send_entry( $entry_id ) {
	$entry_id = (int) $entry_id;
	$entry    = GFAPI::get_entry( $entry_id );
	if ( is_wp_error( $entry ) ) {
		return false;
	}
	$form = GFAPI::get_form( $entry['form_id'] );
	if ( ! $form ) {
		return false;
	}

	$r = lifex_relay_post( '/v1/ingest', array(
		'site'  => lifex_relay_site(),
		'entry' => lifex_relay_build_payload( $entry, $form ),
	) );

	if ( $r['ok'] ) {
		gform_update_meta( $entry_id, LIFEX_RELAY_META, time(), $entry['form_id'] );
	} else {
		gform_delete_meta( $entry_id, LIFEX_RELAY_META ); // the sweep picks it up
	}
	return $r['ok'];
}

/**
 * Reports a status change. If the Worker has never seen the entry, sends the whole entry instead,
 * then reports the change so a rescue is still recorded. Failures are kept for the daily sweep.
 */
function lifex_relay_send_status( $entry_id, $status, $previous ) {
	$entry_id = (int) $entry_id;
	$body     = array(
		'site'            => lifex_relay_site(),
		'entry_id'        => $entry_id,
		'status'          => $status,
		'previous_status' => $previous,
	);
	if ( 'deleted' !== $status && lifex_relay_notified_iso( $entry_id ) ) {
		$body['notified_at'] = lifex_relay_notified_iso( $entry_id );
	}
	$r = lifex_relay_post( '/v1/status', $body );

	if ( ! $r['ok'] && 404 === $r['code'] && 'deleted' !== $status ) {
		$r = lifex_relay_send_entry( $entry_id )
			? lifex_relay_post( '/v1/status', $body )
			: $r;
	}

	if ( 'deleted' === $status ) {
		// The entry and its meta are gone, so a failed delete is remembered in the option instead.
		if ( ! $r['ok'] && 404 !== $r['code'] && 403 !== $r['code'] ) {
			$state           = lifex_relay_state();
			$deletes         = isset( $state['failed_deletes'] ) ? (array) $state['failed_deletes'] : array();
			$deletes[ $entry_id ] = $previous;
			lifex_relay_update_state( array( 'failed_deletes' => array_slice( $deletes, -500, null, true ) ) );
		}
		return $r['ok'];
	}

	$entry   = GFAPI::get_entry( $entry_id );
	$form_id = is_wp_error( $entry ) ? 0 : (int) $entry['form_id'];
	if ( $r['ok'] ) {
		gform_delete_meta( $entry_id, LIFEX_RELAY_PENDING_META );
	} elseif ( $form_id ) {
		// Keep the earliest "previous" so spam -> trash -> active still counts as a rescue.
		$pending = gform_get_meta( $entry_id, LIFEX_RELAY_PENDING_META );
		$first   = ( is_array( $pending ) && isset( $pending['previous'] ) ) ? $pending['previous'] : $previous;
		gform_update_meta( $entry_id, LIFEX_RELAY_PENDING_META, array( 'status' => $status, 'previous' => $first ), $form_id );
	}
	return $r['ok'];
}

function lifex_relay_build_payload( $entry, $form ) {
	$fields  = array();
	$blocked = lifex_relay_blocked_types();

	foreach ( $form['fields'] as $field ) {
		if ( in_array( $field->type, $blocked, true ) || ! empty( $field->displayOnly ) ) {
			continue;
		}
		$label = $field->adminLabel ? $field->adminLabel : $field->label;
		$value = lifex_relay_field_value( $field, $entry );
		if ( '' === $value ) {
			continue;
		}
		$fields[] = array(
			'label' => wp_strip_all_tags( (string) $label ),
			'type'  => (string) $field->type,
			'value' => $value,
		);
	}

	$notes = array();
	if ( method_exists( 'GFFormsModel', 'get_lead_notes' ) ) {
		foreach ( (array) GFFormsModel::get_lead_notes( $entry['id'] ) as $note ) {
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
		'submitted_at' => $created ? str_replace( ' ', 'T', $created ) . 'Z' : '',
		'source_url'   => rgar( $entry, 'source_url' ),
		'ip'           => rgar( $entry, 'ip' ),
		'user_agent'   => rgar( $entry, 'user_agent' ),
		'admin_url'    => admin_url( sprintf( 'admin.php?page=gf_entries&view=entry&id=%d&lid=%d', $entry['form_id'], $entry['id'] ) ),
		'spam_tools'   => lifex_relay_detect_tools(),
		'fields'       => $fields,
		'notes'        => $notes,
		'notified_at'  => lifex_relay_notified_iso( $entry['id'] ),
	);
}

function lifex_relay_field_value( $field, $entry ) {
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
 * Re-sends what the Worker has not acknowledged from the last LIFEX_RELAY_SWEEP_DAYS days: entries never
 * accepted, status changes never accepted, and failed deletes. Then sends a heartbeat.
 * Returns array( 'sent' => int, 'failed' => int ).
 */
function lifex_relay_sweep() {
	$sent    = 0;
	$failed  = 0;
	$search  = array( 'start_date' => gmdate( 'Y-m-d', time() - LIFEX_RELAY_SWEEP_DAYS * DAY_IN_SECONDS ) );
	$sorting = array( 'key' => 'id', 'direction' => 'ASC', 'is_numeric' => true );

	foreach ( array( 'active', 'spam', 'trash' ) as $status ) {
		$search['status'] = $status;
		for ( $offset = 0; $offset < LIFEX_RELAY_SWEEP_MAX_SCAN; $offset += 100 ) {
			$entries = GFAPI::get_entries( 0, $search, $sorting, array( 'offset' => $offset, 'page_size' => 100 ) );
			if ( is_wp_error( $entries ) || empty( $entries ) ) {
				break;
			}
			foreach ( $entries as $entry ) {
				if ( lifex_relay_is_revoked() ) {
					break 3;
				}
				$id      = (int) $entry['id'];
				$pending = gform_get_meta( $id, LIFEX_RELAY_PENDING_META );
				$tried   = false;
				$ok      = true;
				if ( ! gform_get_meta( $id, LIFEX_RELAY_META ) ) {
					$tried = true;
					$ok    = lifex_relay_send_entry( $id );
				}
				if ( $ok && is_array( $pending ) && isset( $pending['previous'] ) ) {
					// Send the live status with the first unreported previous one, so a missed rescue is still recorded.
					$tried = true;
					$ok    = lifex_relay_send_status( $id, (string) $entry['status'], (string) $pending['previous'] );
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

	$state   = lifex_relay_state();
	$deletes = isset( $state['failed_deletes'] ) ? (array) $state['failed_deletes'] : array();
	if ( $deletes && ! lifex_relay_is_revoked() ) {
		$still = array();
		foreach ( $deletes as $id => $previous ) {
			$r = lifex_relay_post( '/v1/status', array(
				'site'            => lifex_relay_site(),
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
		lifex_relay_update_state( array( 'failed_deletes' => $still ) );
	}

	if ( ! lifex_relay_is_revoked() ) {
		lifex_relay_heartbeat( $failed );
	}
	return array( 'sent' => $sent, 'failed' => $failed );
}

function lifex_relay_heartbeat( $unrelayed = 0 ) {
	$since = gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS );
	$all   = GFAPI::count_entries( 0, array( 'start_date' => $since ) );
	$spam  = GFAPI::count_entries( 0, array( 'status' => 'spam', 'start_date' => $since ) );

	$r = lifex_relay_post( '/v1/heartbeat', array(
		'site'             => lifex_relay_site(),
		'plugin_version'   => LIFEX_RELAY_VERSION,
		'gf_version'       => class_exists( 'GFForms' ) ? GFForms::$version : '',
		'spam_tools'       => lifex_relay_detect_tools(),
		'entries_last_24h' => is_wp_error( $all ) ? null : (int) $all,
		'spam_last_24h'    => is_wp_error( $spam ) ? null : (int) $spam,
		'unrelayed'        => (int) $unrelayed,
	) );
	return $r['ok'];
}

/** Which anti-spam plugins are active, so the review can compare filters across sites. */
function lifex_relay_detect_tools() {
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
function lifex_relay_post( $path, $data ) {
	if ( ! lifex_relay_configured() ) {
		return array( 'ok' => false, 'code' => 0, 'error' => 'not_configured' );
	}
	if ( lifex_relay_is_revoked() ) {
		return array( 'ok' => false, 'code' => 403, 'error' => 'site_revoked' );
	}

	$body = wp_json_encode( $data );
	$ts   = (string) time();
	$sig  = hash_hmac( 'sha256', $ts . '.' . $body, (string) LIFEX_RELAY_KEY );

	$response = wp_remote_post( untrailingslashit( LIFEX_RELAY_URL ) . $path, array(
		'timeout'     => LIFEX_RELAY_TIMEOUT,
		'redirection' => 0,
		'data_format' => 'body',
		'body'        => $body,
		'headers'     => array(
			'Content-Type'      => 'application/json',
			'X-Relay-Site'      => lifex_relay_site(),
			'X-Relay-Timestamp' => $ts,
			'X-Relay-Signature' => $sig,
		),
	) );

	if ( is_wp_error( $response ) ) {
		lifex_relay_log( sprintf( '%s failed: %s', $path, $response->get_error_message() ) );
		return array( 'ok' => false, 'code' => 0, 'error' => 'transport' );
	}

	$code    = (int) wp_remote_retrieve_response_code( $response );
	$decoded = json_decode( (string) wp_remote_retrieve_body( $response ), true );
	$error   = is_array( $decoded ) && isset( $decoded['error'] ) ? (string) $decoded['error'] : '';

	if ( $code >= 200 && $code < 300 ) {
		$state = lifex_relay_state();
		if ( ! empty( $state['auth_error'] ) ) {
			lifex_relay_update_state( array( 'auth_error' => '', 'auth_error_at' => 0 ) );
		}
		return array( 'ok' => true, 'code' => $code, 'error' => '' );
	}

	if ( 403 === $code && 'site_revoked' === $error ) {
		lifex_relay_update_state( array( 'revoked_at' => time(), 'revoked_key' => lifex_relay_key_fingerprint() ) );
		lifex_relay_log( 'the Worker revoked this site; relaying stopped until a new LIFEX_RELAY_KEY is set.' );
	} elseif ( 401 === $code && in_array( $error, array( 'bad_signature', 'unknown_site', 'timestamp_out_of_range' ), true ) ) {
		lifex_relay_update_state( array( 'auth_error' => $error, 'auth_error_at' => time() ) );
	}

	// 404 unknown_entry on /v1/status is expected; the caller sends the whole entry.
	if ( ! ( 404 === $code && 'unknown_entry' === $error ) ) {
		lifex_relay_log( sprintf( '%s failed (HTTP %d): %s', $path, $code, $error ? $error : 'no error code' ) );
	}
	return array( 'ok' => false, 'code' => $code, 'error' => $error );
}

function lifex_relay_log( $message ) {
	$msg = 'LifeX GF Relay: ' . $message;
	if ( class_exists( 'GFCommon' ) && method_exists( 'GFCommon', 'log_error' ) ) {
		GFCommon::log_error( $msg );
	}
	error_log( $msg ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
}

/* -------------------------------------------------------------------------- */
/* WP-CLI                                                                     */
/* -------------------------------------------------------------------------- */

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	WP_CLI::add_command( 'lifex-relay', new class() {
		/**
		 * Show config and send a heartbeat to test the connection.
		 */
		public function status() {
			$state = lifex_relay_state();
			WP_CLI::log( 'Site:        ' . lifex_relay_site() );
			WP_CLI::log( 'Worker URL:  ' . ( defined( 'LIFEX_RELAY_URL' ) ? LIFEX_RELAY_URL : '(not set)' ) );
			WP_CLI::log( 'Key set:     ' . ( defined( 'LIFEX_RELAY_KEY' ) && LIFEX_RELAY_KEY ? 'yes' : 'no' ) );
			WP_CLI::log( 'Environment: ' . ( function_exists( 'wp_get_environment_type' ) ? wp_get_environment_type() : 'unknown' ) . ( lifex_relay_is_production() ? '' : ' (relay off; set LIFEX_RELAY_FORCE to override)' ) );
			WP_CLI::log( 'Spam tools:  ' . implode( ', ', lifex_relay_detect_tools() ) );
			WP_CLI::log( 'Revoked:     ' . ( lifex_relay_is_revoked() ? 'yes, on ' . gmdate( 'Y-m-d H:i', (int) $state['revoked_at'] ) . ' UTC' : 'no' ) );
			if ( ! empty( $state['auth_error'] ) ) {
				WP_CLI::log( 'Last refusal: ' . $state['auth_error'] . ' at ' . gmdate( 'Y-m-d H:i', (int) $state['auth_error_at'] ) . ' UTC' );
			}
			if ( ! empty( $state['failed_deletes'] ) ) {
				WP_CLI::log( 'Unsent deletes: ' . count( $state['failed_deletes'] ) );
			}
			if ( ! lifex_relay_enabled() ) {
				WP_CLI::error( 'Relay is off (missing constants, Gravity Forms inactive, non-production environment, or revoked).' );
			}
			lifex_relay_heartbeat() ? WP_CLI::success( 'Heartbeat accepted.' ) : WP_CLI::error( 'Heartbeat failed; see the PHP error log.' );
		}

		/**
		 * Send everything from the last 14 days that the Worker has not acknowledged, then a heartbeat.
		 */
		public function sweep() {
			if ( ! lifex_relay_enabled() ) {
				WP_CLI::error( 'Relay is off.' );
			}
			$r = lifex_relay_sweep();
			WP_CLI::success( sprintf( 'Sent %d, failed %d.', $r['sent'], $r['failed'] ) );
		}

		/**
		 * Send one entry now.
		 *
		 * <entry_id>
		 * : The Gravity Forms entry ID.
		 */
		public function send( $args ) {
			if ( ! lifex_relay_enabled() ) {
				WP_CLI::error( 'Relay is off.' );
			}
			lifex_relay_send_entry( (int) $args[0] ) ? WP_CLI::success( 'Sent.' ) : WP_CLI::error( 'Failed; see the PHP error log.' );
		}
	} );
}
