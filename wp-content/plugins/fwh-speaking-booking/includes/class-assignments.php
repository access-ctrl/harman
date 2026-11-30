<?php
/**
 * Tests assigned to in-house students by an administrator (no payment, no student account).
 *
 * An assigned test is one booking (kind "test", already paid, one session a day Mon-Sat for the plan length) so it reuses everything a booking has:
 * the trainer's calendar event with a Google Meet link, the emails, the Bookings list, the trainer's My Sessions,
 * cancel and "Retry Meet link".
 *
 * @package FWH\SpeakingBooking
 */

namespace FWH\SpeakingBooking;

defined( 'ABSPATH' ) || exit;

class Assignments {

	/**
	 * Assign a test: a full plan of sessions (no payment), then the normal Meet and email flow runs.
	 *
	 * @param array $d email, name, start date (Toronto Y-m-d), time (Toronto H:i), trainer_id.
	 * @return array|\WP_Error [ 'id' => int, 'ref' => string ]
	 */
	public static function create( array $d ) {
		global $wpdb;
		$trainer = Repo::trainer( (int) $d['trainer_id'] );
		if ( ! $trainer || ! $trainer->active ) {
			return new \WP_Error( 'fwh_sb_trainer', __( 'Please choose an active trainer.', 'fwh-speaking-booking' ) );
		}
		if ( ! Time::valid_date( $d['date'] ) || ! Time::valid_time( $d['time'] ) ) {
			return new \WP_Error( 'fwh_sb_when', __( 'Please enter a valid date and time.', 'fwh-speaking-booking' ) );
		}
		$tid  = (int) $trainer->id;
		$lock = 'fwh_sb_trainer_' . $tid;
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock ) ) ) {
			return new \WP_Error( 'fwh_sb_busy', __( 'The trainer is being booked right now. Please try again.', 'fwh-speaking-booking' ) );
		}
		$id = 0;
		try {
			$bk  = Schema::table( 'bookings' );
			$st  = Schema::table( 'sessions' );
			$now = Time::now_utc();
			// Same rules as a paid plan: every session date must fit this trainer's hours and be free.
			if ( ! in_array( $tid, Plan::eligible_trainers( $d['date'], $d['time'], array( 'trainer_id' => $tid ) ), true ) ) {
				$ctx   = Plan::context( $d['date'], $d['date'], array( 'trainer_id' => $tid ) );
				$check = Plan::check( $ctx, $tid, $d['date'], $d['time'] );
				$avail = Plan::availability( $d['date'], $d['date'], array( 'trainer_id' => $tid ) );
				$times = isset( $avail[ $d['date'] ] ) ? array_keys( $avail[ $d['date'] ] ) : array();
				if ( $times && ! in_array( $d['time'], $times, true ) ) {
					return new \WP_Error( 'fwh_sb_slot', sprintf( /* translators: %s: list of times */ __( 'That start time is not one of this trainer\'s slot times. Times available that day (Toronto): %s.', 'fwh-speaking-booking' ), implode( ', ', array_slice( $times, 0, 12 ) ) ) );
				}
				$why   = ! $check['ok'] && '' !== $check['fail_date']
					? sprintf( /* translators: 1: date, 2: reason */ __( 'That trainer cannot take the whole plan at that time: %1$s: %2$s.', 'fwh-speaking-booking' ), Time::pretty_date( $check['fail_date'] ), $check['reason'] )
					: __( 'That trainer cannot take the whole plan at that time. Check the trainer hours and the start date.', 'fwh-speaking-booking' );
				return new \WP_Error( 'fwh_sb_busy_trainer', $why );
			}
			$sessions = Plan::preview( $d['date'], $d['time'] );
			if ( ! $sessions ) {
				return new \WP_Error( 'fwh_sb_when', __( 'Please choose a valid start date and time.', 'fwh-speaking-booking' ) );
			}
			$first = $sessions[0];
			$last  = $sessions[ count( $sessions ) - 1 ];
			$dup   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$bk} WHERE kind = 'test' AND status = 'paid' AND student_email = %s AND plan_start_date = %s AND slot_time = %s", $d['email'], $first['date'], $d['time'] . ':00' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( $dup ) {
				return new \WP_Error( 'fwh_sb_dup', __( 'This student already has a test starting on that date at that time.', 'fwh-speaking-booking' ) );
			}
			$plan_end = ( new \DateTimeImmutable( $first['date'], Time::utc() ) )->modify( '+' . ( Settings::plan_days() - 1 ) . ' days' )->format( 'Y-m-d' );
			$wpdb->query( 'START TRANSACTION' );
			$ok = $wpdb->insert(
				$bk,
				array(
					'ref'             => 'TMP' . wp_generate_password( 14, false ),
					'trainer_id'      => $tid,
					'start_utc'       => $first['start_utc'],
					'end_utc'         => $last['end_utc'],
					'status'          => 'paid',
					'student_name'    => $d['name'],
					'student_email'   => $d['email'],
					'student_tz'      => 'America/Toronto',
					'amount'          => 0,
					'currency'        => '',
					'plan_start_date' => $first['date'],
					'plan_end_date'   => $plan_end,
					'slot_time'       => $d['time'] . ':00',
					'sessions_count'  => count( $sessions ),
					'kind'            => 'test',
					'created_utc'     => $now,
					'updated_utc'     => $now,
				)
			);
			$id = $ok ? (int) $wpdb->insert_id : 0;
			foreach ( $sessions as $se ) {
				if ( ! $id ) {
					break;
				}
				if ( ! $wpdb->insert( $st, array( 'booking_id' => $id, 'trainer_id' => $tid, 'start_utc' => $se['start_utc'], 'end_utc' => $se['end_utc'], 'status' => 'booked', 'seq' => $se['seq'] ) ) ) {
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
