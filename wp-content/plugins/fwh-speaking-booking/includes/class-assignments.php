<?php
/**
 * Tests assigned to in-house students by an administrator (no payment, no student account).
 *
 * An assigned test is one booking (kind "test", already paid, one session) so it reuses everything a booking has:
 * the trainer's calendar event with a Google Meet link, the emails, the Bookings list, the trainer's My Sessions,
 * cancel and "Retry Meet link".
 *
 * @package FWH\SpeakingBooking
 */

namespace FWH\SpeakingBooking;

defined( 'ABSPATH' ) || exit;

class Assignments {

	/**
	 * Assign a test: one booking with one session, then the normal Meet and email flow runs.
	 *
	 * @param array $d email, name, date (Toronto Y-m-d), time (Toronto H:i), trainer_id.
	 * @return array|\WP_Error [ 'id' => int, 'ref' => string ]
	 */
	public static function create( array $d ) {
		global $wpdb;
		$trainer = Repo::trainer( (int) $d['trainer_id'] );
		if ( ! $trainer || ! $trainer->active ) {
			return new \WP_Error( 'fwh_sb_trainer', __( 'Please choose an active trainer.', 'fwh-speaking-booking' ) );
		}
		$start = Time::toronto_to_utc( $d['date'], $d['time'] );
		if ( ! $start ) {
			return new \WP_Error( 'fwh_sb_when', __( 'Please enter a valid date and time.', 'fwh-speaking-booking' ) );
		}
		$end = ( new \DateTimeImmutable( $start, Time::utc() ) )->modify( '+' . max( 5, (int) Settings::get( 'duration' ) ) . ' minutes' )->format( Time::FORMAT );
		$now = Time::now_utc();
		if ( $start <= $now ) {
			return new \WP_Error( 'fwh_sb_past', __( 'Please choose a date and time in the future.', 'fwh-speaking-booking' ) );
		}

		$tid  = (int) $trainer->id;
		$lock = 'fwh_sb_trainer_' . $tid;
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock ) ) ) {
			return new \WP_Error( 'fwh_sb_busy', __( 'The trainer is being booked right now. Please try again.', 'fwh-speaking-booking' ) );
		}
		$id = 0;
		try {
			$st = Schema::table( 'sessions' );
			$bk = Schema::table( 'bookings' );
			// The trainer must be free (booked or held sessions both count).
			$busy = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$st} WHERE trainer_id = %d AND status IN ('held','booked') AND start_utc < %s AND end_utc > %s", $tid, $end, $start ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( $busy ) {
				return new \WP_Error( 'fwh_sb_busy_trainer', __( 'That trainer already has a session at that time.', 'fwh-speaking-booking' ) );
			}
			// The same student cannot have two tests at the same time.
			$dup = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$bk} WHERE kind = 'test' AND status = 'paid' AND student_email = %s AND start_utc = %s", $d['email'], $start ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( $dup ) {
				return new \WP_Error( 'fwh_sb_dup', __( 'This student already has a test at that date and time.', 'fwh-speaking-booking' ) );
			}
			$date = $d['date'];
			$wpdb->query( 'START TRANSACTION' );
			$ok = $wpdb->insert(
				$bk,
				array(
					'ref'             => 'TMP' . wp_generate_password( 14, false ),
					'trainer_id'      => $tid,
					'start_utc'       => $start,
					'end_utc'         => $end,
					'status'          => 'paid',
					'student_name'    => $d['name'],
					'student_email'   => $d['email'],
					'student_tz'      => 'America/Toronto',
					'amount'          => 0,
					'currency'        => '',
					'plan_start_date' => $date,
					'plan_end_date'   => $date,
					'slot_time'       => $d['time'] . ':00',
					'sessions_count'  => 1,
					'kind'            => 'test',
					'created_utc'     => $now,
					'updated_utc'     => $now,
				)
			);
			$id = $ok ? (int) $wpdb->insert_id : 0;
			if ( $id ) {
				$ok = $wpdb->insert( $st, array( 'booking_id' => $id, 'trainer_id' => $tid, 'start_utc' => $start, 'end_utc' => $end, 'status' => 'booked', 'seq' => 1 ) );
				if ( ! $ok ) {
					$id = 0;
				}
			}
			if ( $id ) {
				$wpdb->query( 'COMMIT' );
			} else {
				$wpdb->query( 'ROLLBACK' );
				Log::error( 'Assign test: could not save: ' . $wpdb->last_error );
				return new \WP_Error( 'fwh_sb_save', __( 'Could not save the test.', 'fwh-speaking-booking' ) );
			}
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}

		$ref = sprintf( 'FWH-%06d', $id );
		$wpdb->update( Schema::table( 'bookings' ), array( 'ref' => $ref ), array( 'id' => $id ) );
		// Same as a paid booking: create the Meet link, then email the student and trainer once.
		do_action( 'fwh_sb_booking_paid', $id );
		return array( 'id' => $id, 'ref' => $ref );
	}

	/** Cancel an assigned test (deletes its calendar event). */
	public static function cancel( int $id ): bool {
		$b = Bookings::get( $id );
		if ( ! $b || 'test' !== $b->kind ) {
			return false;
		}
		return in_array( Bookings::cancel( $id ), array( 'cancelled', 'cancelled_event_failed' ), true );
	}

	/** @return object[] Assigned tests, newest date first, with the trainer name. */
	public static function all(): array {
		global $wpdb;
		$bk = Schema::table( 'bookings' );
		$tr = Schema::table( 'trainers' );
		return $wpdb->get_results( "SELECT b.*, t.name AS trainer_name FROM {$bk} b LEFT JOIN {$tr} t ON t.id = b.trainer_id WHERE b.kind = 'test' ORDER BY b.start_utc DESC LIMIT 200" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}
}
