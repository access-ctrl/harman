<?php
/**
 * Creates the Google Calendar event with a Meet link after payment, retries on failure,
 * and sends the confirmation emails only once a Meet link exists.
 *
 * @package FWH\SpeakingBooking
 */

namespace FWH\SpeakingBooking;

defined( 'ABSPATH' ) || exit;

class Meet_Service {

	public const RETRY_HOOK = 'fwh_sb_meet_retry';

	/** Delays (seconds) before retry 1, 2 and 3 after the first attempt. */
	private const RETRY_DELAYS = array( 60, 300, 900 );

	public function init(): void {
		add_action( 'fwh_sb_booking_paid', array( self::class, 'attempt' ) );
		add_action( self::RETRY_HOOK, array( self::class, 'attempt' ) );
	}

	private static function bump_attempts( int $id ): int {
		global $wpdb;
		$t = Schema::table( 'bookings' );
		$wpdb->query( $wpdb->prepare( "UPDATE {$t} SET meet_attempts = meet_attempts + 1, updated_utc = %s WHERE id = %d", Time::now_utc(), $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT meet_attempts FROM {$t} WHERE id = %d", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	private static function save( int $id, array $data ): void {
		global $wpdb;
		$data['updated_utc'] = Time::now_utc();
		$wpdb->update( Schema::table( 'bookings' ), $data, array( 'id' => $id ) );
	}

	/**
	 * One attempt to give a paid booking a Meet link. Safe to call repeatedly.
	 */
	public static function attempt( int $id ): void {
		global $wpdb;
		$lock = 'fwh_sb_meet_' . $id;
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) ) {
			return; // Another process is already working on this booking.
		}
		try {
			$b = Bookings::get( $id );
			if ( ! $b || 'paid' !== $b->status || 'ok' === $b->meet_status ) {
				return;
			}
			$attempts = self::bump_attempts( $id );
			$result   = self::run( $b );
			if ( true === $result ) {
				return;
			}
			self::handle_failure( $b, $attempts, $result );
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
	}

	/** @return true|string True on success, otherwise a short reason for the log. */
	private static function run( object $b ) {
		$trainer = Repo::trainer( (int) $b->trainer_id );
		if ( ! $trainer ) {
			return 'trainer missing';
		}

		// Reuse the connection that already owns an event for this booking, else prefer the trainer's own.
		if ( ! empty( $b->google_event_id ) && in_array( $b->google_calendar_owner, array( 'trainer', 'fallback' ), true ) ) {
			$owner = $b->google_calendar_owner;
		} else {
			$owner = Google_Tokens::has( (int) $b->trainer_id ) ? 'trainer' : 'fallback';
		}
		$conn = 'trainer' === $owner ? (int) $b->trainer_id : 0;
		if ( ! Google_Tokens::has( $conn ) ) {
			return 'no Google connection (' . $owner . ')';
		}

		$event_id = (string) $b->google_event_id;
		$event    = null;
		if ( '' === $event_id ) {
			$res = Google_Client::insert_event( $conn, self::event_body( $b, $trainer, 'fallback' === $owner ) );
			if ( is_wp_error( $res ) || empty( $res['id'] ) ) {
				return 'event insert failed';
			}
			$event    = $res;
			$event_id = (string) $res['id'];
			self::save( (int) $b->id, array( 'google_event_id' => $event_id, 'google_calendar_owner' => $owner ) );
		} else {
			$event = Google_Client::get_event( $conn, $event_id );
			if ( is_wp_error( $event ) ) {
				return 'event fetch failed';
			}
		}

		// The Meet room may still be "pending": poll the event up to 5 times.
		$link  = Google_Client::meet_link( (array) $event );
		$tries = 0;
		while ( '' === $link && $tries < 5 ) {
			++$tries;
			$wait = (int) apply_filters( 'fwh_sb_meet_poll_seconds', 2 );
			if ( $wait > 0 ) {
				sleep( $wait );
			}
			$event = Google_Client::get_event( $conn, $event_id );
			if ( is_wp_error( $event ) ) {
				return 'event fetch failed';
			}
			$link = Google_Client::meet_link( (array) $event );
		}
		if ( '' === $link ) {
			return 'Meet link still pending';
		}
		if ( 'test' !== $b->kind ) {
			self::reconcile_instances( $b, $conn, $event_id );
		}
		self::finish( $b, $link, $owner, $trainer );
		return true;
	}

	/**
	 * One recurring event for the whole plan: first session as Toronto local time, Monday to Saturday until the
	 * last session. Dates skipped by a global block are removed afterwards in reconcile_instances().
	 */
	private static function event_body( object $b, object $trainer, bool $fallback ): array {
		$sessions = Bookings::sessions_of( (int) $b->id );
		$first    = $sessions ? $sessions[0] : (object) array( 'start_utc' => $b->start_utc, 'end_utc' => $b->start_utc );
		$last     = $sessions ? $sessions[ count( $sessions ) - 1 ] : $first;
		// By default the student is not a guest, so the trainer never sees the student's email: the student asks to join.
		$attendees = array();
		if ( Settings::get( 'trainer_sees_contact' ) ) {
			$attendees[] = array( 'email' => $b->student_email, 'displayName' => $b->student_name );
		}
		if ( $fallback && is_email( $trainer->google_email ?: $trainer->email ) ) {
			$attendees[] = array( 'email' => $trainer->google_email ?: $trainer->email );
		}
		$is_test = 'test' === $b->kind;
		$until = ( new \DateTimeImmutable( $last->start_utc, Time::utc() ) )->format( 'Ymd\THis\Z' );
		$body = array(
			'summary'        => ( $is_test ? 'French Speaking Test - ' : 'French Speaking Plan - ' ) . $b->student_name,
			'description'    => "Booking ref: {$b->ref}",
			'start'          => array( 'dateTime' => Time::utc_to_toronto( $first->start_utc, 'Y-m-d\TH:i:s' ), 'timeZone' => 'America/Toronto' ),
			'end'            => array( 'dateTime' => Time::utc_to_toronto( $first->end_utc, 'Y-m-d\TH:i:s' ), 'timeZone' => 'America/Toronto' ),
			'attendees'      => $attendees,
			'conferenceData' => array(
				'createRequest' => array(
					'requestId'             => $b->ref,
					'conferenceSolutionKey' => array( 'type' => 'hangoutsMeet' ),
				),
			),
		);
		// A single test is one plain event; a plan is one recurring event Monday to Saturday.
		if ( ! $is_test ) {
			$body['recurrence'] = array( 'RRULE:FREQ=WEEKLY;BYDAY=MO,TU,WE,TH,FR,SA;UNTIL=' . $until );
		}
		return $body;
	}

	/**
	 * Remove instances that fall on skipped dates (global blocks), then check the instance count equals the number
	 * of sessions. A mismatch is logged and the coordinator is emailed, but the student email is not blocked.
	 */
	private static function reconcile_instances( object $b, int $conn, string $event_id ): void {
		$want = array();
		foreach ( Bookings::sessions_of( (int) $b->id ) as $s ) {
			if ( 'cancelled' !== $s->status ) {
				$want[ $s->start_utc ] = true;
			}
		}
		$list = Google_Client::instances( $conn, $event_id );
		if ( is_wp_error( $list ) ) {
			Log::error( 'Could not list the calendar instances for ' . $b->ref );
			Notify::coordinator( 'Calendar check failed for ' . $b->ref, "The recurring event for plan {$b->ref} was created, but its instances could not be listed to check them. Please open the trainer's calendar and check the dates." );
			return;
		}
		$kept = 0;
		foreach ( $list as $i ) {
			if ( isset( $want[ $i['start_utc'] ] ) ) {
				++$kept;
				continue;
			}
			$res = Google_Client::delete_instance( $conn, $i['id'] );
			if ( is_wp_error( $res ) ) {
				Log::error( 'Could not delete a skipped calendar instance for ' . $b->ref );
				++$kept; // Still on the calendar, so it counts against the check below.
			}
		}
		if ( $kept !== count( $want ) ) {
			Log::error( sprintf( 'Calendar instance count %d does not match %d sessions for %s', $kept, count( $want ), $b->ref ) );
			Notify::coordinator(
				'Calendar dates do not match for ' . $b->ref,
				sprintf( "Plan %s has %d sessions but the recurring calendar event has %d instances. The student has still been emailed. Please check the trainer's calendar.", $b->ref, count( $want ), $kept )
			);
		}
	}

	private static function finish( object $b, string $link, string $owner, object $trainer ): void {
		global $wpdb;
		$t = Schema::table( 'bookings' );
		// Atomic flip to ok: only the process that wins it sends the emails, so each goes out once.
		$rows = (int) $wpdb->query( $wpdb->prepare( "UPDATE {$t} SET meet_link = %s, meet_status = 'ok', google_calendar_owner = %s, updated_utc = %s WHERE id = %d AND meet_status <> 'ok'", $link, $owner, Time::now_utc(), (int) $b->id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( 1 !== $rows ) {
			return;
		}
		if ( 'fallback' === $owner ) {
			Notify::coordinator(
				'Trainer must connect Google: ' . $trainer->name,
				"Booking {$b->ref} was created on the fallback Google account because {$trainer->name} has not connected their own Google account. Please ask them to connect it (My Schedule > Google connection) so they host their own meetings."
			);
		}
		Mailer::send_confirmations( (int) $b->id );
	}

	private static function handle_failure( object $b, int $attempts, string $reason ): void {
		Log::error( sprintf( 'Meet attempt %d for %s failed: %s', $attempts, $b->ref, $reason ) );
		if ( $attempts <= count( self::RETRY_DELAYS ) ) {
			wp_schedule_single_event( time() + self::RETRY_DELAYS[ $attempts - 1 ], self::RETRY_HOOK, array( (int) $b->id ) );
			return;
		}
		self::save( (int) $b->id, array( 'meet_status' => 'failed' ) );
		Notify::coordinator(
			'Meet link failed for ' . $b->ref,
			"No Meet link could be created for a paid booking after {$attempts} attempts. No email has been sent to the student.\n\nRef: {$b->ref}\nStudent: {$b->student_name} <{$b->student_email}> {$b->student_phone}\nTime (Toronto): " . Time::utc_to_toronto( $b->start_utc ) . "\n\nUse \"Retry Meet link\" in wp-admin once the Google connection is fixed."
		);
	}

	/** Manual retry from the admin: reset the counter and try again now. */
	public static function manual_retry( int $id ): void {
		global $wpdb;
		$b = Bookings::get( $id );
		if ( ! $b || 'paid' !== $b->status || 'ok' === $b->meet_status ) {
			return;
		}
		wp_clear_scheduled_hook( self::RETRY_HOOK, array( $id ) );
		$t = Schema::table( 'bookings' );
		$wpdb->query( $wpdb->prepare( "UPDATE {$t} SET meet_attempts = 0, meet_status = 'none', updated_utc = %s WHERE id = %d", Time::now_utc(), $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		self::attempt( $id );
	}
}
