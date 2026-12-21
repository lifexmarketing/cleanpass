<?php
/**
 * Plugin Name: LifeX GF Spam Relay
 * Description: Sends Gravity Forms spam entries to the LifeX spam review Worker so they can be reviewed across all client sites in one place. Rescues ("Not Spam") are reported back automatically.
 * Version:     1.1.0
 * Author:      LifeX Marketing
 *
 * Install as a must-use plugin: wp-content/mu-plugins/lifex-gf-spam-relay.php
 *
 * Required in wp-config.php:
 *   define( 'LIFEX_SPAM_RELAY_URL', 'https://lifex-gf-spam-relay.<account>.workers.dev' );
 *   define( 'LIFEX_SPAM_RELAY_SECRET', '<per-site secret from scripts/site-secret.mjs>' );
 *
 * Optional:
 *   define( 'LIFEX_SPAM_RELAY_SITE', 'example.com' ); // override the host used to identify this site
 *   define( 'LIFEX_SPAM_RELAY_FORCE', true );         // relay even when WP_ENVIRONMENT_TYPE is not "production"
 *
 * WP-CLI:
 *   wp lifex-spam-relay status   show config and test the connection (sends a heartbeat)
 *   wp lifex-spam-relay sweep    send any spam entries from the last 14 days that have not been relayed yet
 */

defined( 'ABSPATH' ) || exit;

define( 'LIFEX_SPAM_RELAY_VERSION', '1.1.0' );
define( 'LIFEX_SPAM_RELAY_META', 'lifex_spam_relayed' );
define( 'LIFEX_SPAM_RELAY_SWEEP_DAYS', 14 );

/** Field types that never leave the site. */
function lifex_spam_relay_blocked_types() {
	return array( 'password', 'creditcard', 'stripe_creditcard', 'square_creditcard', 'captcha', 'honeypot', 'html', 'section', 'page' );
}

/* -------------------------------------------------------------------------- */
/* Config                                                                     */
/* -------------------------------------------------------------------------- */

function lifex_spam_relay_enabled() {
	if ( ! defined( 'LIFEX_SPAM_RELAY_URL' ) || ! defined( 'LIFEX_SPAM_RELAY_SECRET' ) ) {
		return false;
	}
	if ( ! class_exists( 'GFAPI' ) ) {
		return false;
	}
	if ( function_exists( 'wp_get_environment_type' ) && 'production' !== wp_get_environment_type()
		&& ! ( defined( 'LIFEX_SPAM_RELAY_FORCE' ) && LIFEX_SPAM_RELAY_FORCE ) ) {
		return false; // keeps staging copies from reporting as the live site
	}
	return true;
}

function lifex_spam_relay_site() {
	$host = defined( 'LIFEX_SPAM_RELAY_SITE' ) ? LIFEX_SPAM_RELAY_SITE : wp_parse_url( home_url(), PHP_URL_HOST );
	$host = strtolower( trim( (string) $host ) );
	return preg_replace( '/^www\./', '', $host );
}

/* -------------------------------------------------------------------------- */
/* Hooks                                                                      */
/* -------------------------------------------------------------------------- */

// New submissions that an anti-spam integration flagged. Both hooks are registered because the point at
// which the spam status lands differs across GF versions; a static guard stops double sends.
$lifex_spam_relay_on_new = function ( $entry, $form ) {
	if ( lifex_spam_relay_enabled() && 'spam' === rgar( $entry, 'status' ) ) {
		lifex_spam_relay_send_entry( (int) $entry['id'] );
	}
};
add_action( 'gform_entry_created', $lifex_spam_relay_on_new, 99, 2 );
add_action( 'gform_after_submission', $lifex_spam_relay_on_new, 99, 2 );

// Manual or bulk status changes from the Entries screens.
add_action( 'gform_update_status', function ( $entry_id, $new_status, $previous_status ) {
	$entry_id = (int) $entry_id;

	// Rescued: Gravity Forms runs add-on feeds on "Not Spam" but does not send notifications. Send them now.
	// This runs even where the Worker is not configured (and on staging), since it only affects that site.
	if ( 'spam' === $previous_status && 'active' === $new_status ) {
		lifex_spam_relay_send_rescue_notifications( $entry_id );
	}

	if ( ! lifex_spam_relay_enabled() ) {
		return;
	}

	if ( 'spam' === $new_status ) {
		lifex_spam_relay_send_entry( $entry_id );
		return;
	}

	// Leaving spam: tell the Worker so the record shows as rescued (active) or trashed.
	if ( 'spam' === $previous_status && gform_get_meta( $entry_id, LIFEX_SPAM_RELAY_META ) ) {
		lifex_spam_relay_post( '/v1/status', array(
			'site'      => lifex_spam_relay_site(),
			'entry_id'  => $entry_id,
			'gf_status' => in_array( $new_status, array( 'active', 'trash' ), true ) ? $new_status : 'active',
		) );
	}
}, 10, 3 );

// Daily sweep + heartbeat. The random offset spreads 50+ sites across the hour.
add_action( 'init', function () {
	if ( lifex_spam_relay_enabled() && ! wp_next_scheduled( 'lifex_spam_relay_daily' ) ) {
		wp_schedule_event( time() + wp_rand( 300, 3600 ), 'daily', 'lifex_spam_relay_daily' );
	}
} );

add_action( 'lifex_spam_relay_daily', function () {
	if ( lifex_spam_relay_enabled() ) {
		lifex_spam_relay_sweep();
	}
} );

/* -------------------------------------------------------------------------- */
/* Rescue notifications                                                       */
/* -------------------------------------------------------------------------- */

/**
 * Sends the form's "form_submission" notifications for an entry that was just marked Not Spam,
 * so the client gets the lead email they missed. Runs once per entry and leaves an entry note.
 * Works on every site with the plugin installed, even before the Worker constants are set.
 * Disable with define( 'LIFEX_SPAM_RELAY_RESEND_ON_RESCUE', false ).
 */
function lifex_spam_relay_send_rescue_notifications( $entry_id ) {
	if ( defined( 'LIFEX_SPAM_RELAY_RESEND_ON_RESCUE' ) && ! LIFEX_SPAM_RELAY_RESEND_ON_RESCUE ) {
		return false;
	}
	if ( ! class_exists( 'GFAPI' ) || gform_get_meta( $entry_id, 'lifex_rescue_notified' ) ) {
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
	gform_update_meta( $entry_id, 'lifex_rescue_notified', time(), $entry['form_id'] );

	$sent = GFAPI::send_notifications( $form, $entry, 'form_submission' );
	$ids  = is_array( $sent ) ? implode( ', ', $sent ) : '';
	$user = wp_get_current_user();
	$who  = ( $user && $user->exists() ) ? $user->display_name : 'LifeX Spam Relay';
	$note = $ids
		? sprintf( 'Marked Not Spam by %s. LifeX Spam Relay sent the submission notifications (IDs: %s).', $who, $ids )
		: sprintf( 'Marked Not Spam by %s. LifeX Spam Relay found no submission notifications to send.', $who );

	if ( method_exists( 'GFAPI', 'add_note' ) ) {
		GFAPI::add_note( $entry_id, 0, 'LifeX Spam Relay', $note );
	} elseif ( method_exists( 'GFFormsModel', 'add_note' ) ) {
		GFFormsModel::add_note( $entry_id, 0, 'LifeX Spam Relay', $note );
	}
	return (bool) $ids;
}

/* -------------------------------------------------------------------------- */
/* Relay                                                                      */
/* -------------------------------------------------------------------------- */

/**
 * Sends one spam entry. Returns true when the Worker accepted it.
 * Safe to call more than once: the Worker upserts on (site, entry_id).
 */
function lifex_spam_relay_send_entry( $entry_id ) {
	static $sent_this_request = array();
	if ( isset( $sent_this_request[ $entry_id ] ) ) {
		return $sent_this_request[ $entry_id ];
	}

	$entry = GFAPI::get_entry( $entry_id );
	if ( is_wp_error( $entry ) || 'spam' !== rgar( $entry, 'status' ) ) {
		return false;
	}
	$form = GFAPI::get_form( $entry['form_id'] );
	if ( ! $form ) {
		return false;
	}

	$ok = lifex_spam_relay_post( '/v1/ingest', array(
		'site'  => lifex_spam_relay_site(),
		'entry' => lifex_spam_relay_build_payload( $entry, $form ),
	) );

	if ( $ok ) {
		gform_update_meta( $entry_id, LIFEX_SPAM_RELAY_META, time(), $entry['form_id'] );
	}
	$sent_this_request[ $entry_id ] = $ok;
	return $ok;
}

function lifex_spam_relay_build_payload( $entry, $form ) {
	$fields  = array();
	$blocked = lifex_spam_relay_blocked_types();

	foreach ( $form['fields'] as $field ) {
		if ( in_array( $field->type, $blocked, true ) || ! empty( $field->displayOnly ) ) {
			continue;
		}
		$label = $field->adminLabel ? $field->adminLabel : $field->label;
		$value = lifex_spam_relay_field_value( $field, $entry );
		if ( '' === $value ) {
			continue;
		}
		$fields[] = array( 'label' => wp_strip_all_tags( (string) $label ), 'value' => $value );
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

	return array(
		'entry_id'     => (int) $entry['id'],
		'form_id'      => (int) $entry['form_id'],
		'form_title'   => rgar( $form, 'title' ),
		'submitted_at' => str_replace( ' ', 'T', rgar( $entry, 'date_created' ) ) . 'Z', // GF stores GMT
		'source_url'   => rgar( $entry, 'source_url' ),
		'ip'           => rgar( $entry, 'ip' ),
		'user_agent'   => rgar( $entry, 'user_agent' ),
		'admin_url'    => admin_url( sprintf( 'admin.php?page=gf_entries&view=entry&id=%d&lid=%d', $entry['form_id'], $entry['id'] ) ),
		'fields'       => $fields,
		'notes'        => $notes,
	);
}

function lifex_spam_relay_field_value( $field, $entry ) {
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
 * Re-sends unrelayed spam entries from the last LIFEX_SPAM_RELAY_SWEEP_DAYS days, then sends a heartbeat.
 * Returns array( 'sent' => int, 'failed' => int ).
 */
function lifex_spam_relay_sweep() {
	$sent   = 0;
	$failed = 0;
	$search = array(
		'status'     => 'spam',
		'start_date' => gmdate( 'Y-m-d', time() - LIFEX_SPAM_RELAY_SWEEP_DAYS * DAY_IN_SECONDS ),
	);
	$sorting = array( 'key' => 'id', 'direction' => 'DESC' );

	for ( $page = 0; $page < 10; $page++ ) { // up to 1,000 entries per run
		$entries = GFAPI::get_entries( 0, $search, $sorting, array( 'offset' => $page * 100, 'page_size' => 100 ) );
		if ( is_wp_error( $entries ) || empty( $entries ) ) {
			break;
		}
		foreach ( $entries as $entry ) {
			if ( gform_get_meta( $entry['id'], LIFEX_SPAM_RELAY_META ) ) {
				continue;
			}
			if ( lifex_spam_relay_send_entry( (int) $entry['id'] ) ) {
				$sent++;
			} else {
				$failed++;
			}
		}
		if ( count( $entries ) < 100 ) {
			break;
		}
	}

	lifex_spam_relay_heartbeat( $failed );
	return array( 'sent' => $sent, 'failed' => $failed );
}

function lifex_spam_relay_heartbeat( $unrelayed = 0 ) {
	$last_24h = GFAPI::count_entries( 0, array(
		'status'     => 'spam',
		'start_date' => gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ),
	) );

	return lifex_spam_relay_post( '/v1/heartbeat', array(
		'site'           => lifex_spam_relay_site(),
		'plugin_version' => LIFEX_SPAM_RELAY_VERSION,
		'gf_version'     => class_exists( 'GFForms' ) ? GFForms::$version : '',
		'spam_tools'     => lifex_spam_relay_detect_tools(),
		'spam_last_24h'  => is_wp_error( $last_24h ) ? null : (int) $last_24h,
		'unrelayed'      => (int) $unrelayed,
	) );
}

/** Which anti-spam plugins are active, so the review can compare CleanTalk and Akismet sites. */
function lifex_spam_relay_detect_tools() {
	$known = array(
		'akismet/'                    => 'akismet',
		'gravityformsakismet/'        => 'gf-akismet-addon',
		'cleantalk-spam-protect/'     => 'cleantalk',
		'gravity-forms-zero-spam/'    => 'gf-zero-spam',
		'gravityformsrecaptcha/'      => 'gf-recaptcha',
		'gravityformsturnstile/'      => 'gf-turnstile',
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
	return array_values( array_unique( $found ) );
}

/** Signed POST to the Worker. Returns true on a 2xx response. */
function lifex_spam_relay_post( $path, $data ) {
	$body = wp_json_encode( $data );
	$ts   = (string) time();
	$sig  = hash_hmac( 'sha256', $ts . '.' . $body, LIFEX_SPAM_RELAY_SECRET );

	$response = wp_remote_post( untrailingslashit( LIFEX_SPAM_RELAY_URL ) . $path, array(
		'timeout'     => 5,
		'redirection' => 0,
		'data_format' => 'body',
		'body'        => $body,
		'headers'     => array(
			'Content-Type'      => 'application/json',
			'X-Relay-Site'      => lifex_spam_relay_site(),
			'X-Relay-Timestamp' => $ts,
			'X-Relay-Signature' => $sig,
		),
	) );

	$code = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
	if ( $code < 200 || $code >= 300 ) {
		$detail = is_wp_error( $response ) ? $response->get_error_message() : wp_remote_retrieve_body( $response );
		$msg    = sprintf( 'LifeX spam relay: %s failed (HTTP %d): %s', $path, $code, substr( (string) $detail, 0, 300 ) );
		if ( class_exists( 'GFCommon' ) ) {
			GFCommon::log_error( $msg );
		}
		error_log( $msg );
		return false;
	}
	return true;
}

/* -------------------------------------------------------------------------- */
/* WP-CLI                                                                     */
/* -------------------------------------------------------------------------- */

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	WP_CLI::add_command( 'lifex-spam-relay', new class() {
		/**
		 * Show config and send a heartbeat to test the connection.
		 */
		public function status() {
			WP_CLI::log( 'Site:        ' . lifex_spam_relay_site() );
			WP_CLI::log( 'Worker URL:  ' . ( defined( 'LIFEX_SPAM_RELAY_URL' ) ? LIFEX_SPAM_RELAY_URL : '(not set)' ) );
			WP_CLI::log( 'Secret set:  ' . ( defined( 'LIFEX_SPAM_RELAY_SECRET' ) ? 'yes' : 'no' ) );
			WP_CLI::log( 'Environment: ' . ( function_exists( 'wp_get_environment_type' ) ? wp_get_environment_type() : 'unknown' ) );
			WP_CLI::log( 'Spam tools:  ' . implode( ', ', lifex_spam_relay_detect_tools() ) );
			if ( ! lifex_spam_relay_enabled() ) {
				WP_CLI::error( 'Relay is disabled (missing constants, Gravity Forms inactive, or non-production environment).' );
			}
			lifex_spam_relay_heartbeat() ? WP_CLI::success( 'Heartbeat accepted.' ) : WP_CLI::error( 'Heartbeat failed; see the PHP error log.' );
		}

		/**
		 * Send unrelayed spam entries from the last 14 days.
		 */
		public function sweep() {
			if ( ! lifex_spam_relay_enabled() ) {
				WP_CLI::error( 'Relay is disabled.' );
			}
			$r = lifex_spam_relay_sweep();
			WP_CLI::success( sprintf( 'Sent %d, failed %d.', $r['sent'], $r['failed'] ) );
		}
	} );
}
