<?php
/**
 * Tests assigned to in-house students by an administrator (no payment).
 *
 * @package FWH\SpeakingBooking
 */

namespace FWH\SpeakingBooking;

defined( 'ABSPATH' ) || exit;

class Assignments {

	private static function t(): string {
		return Schema::table( 'assignments' );
	}

	/** @return array<string,string> key => name. One per line in Settings; when empty, the plugin's own plan (its name from Settings). */
	public static function tests(): array {
		$out = array();
		foreach ( preg_split( '/\r\n|\r|\n/', (string) Settings::get( 'assign_tests' ) ) ?: array() as $line ) {
			$name = trim( $line );
			if ( '' !== $name ) {
				$out[ sanitize_title( $name ) ] = $name;
			}
		}
		if ( ! $out ) {
			$plan = trim( (string) Settings::get( 'plan_name' ) );
			$out  = array( sanitize_title( '' !== $plan ? $plan : 'speaking-plan' ) => '' !== $plan ? $plan : 'Speaking Plan' );
		}
		return apply_filters( 'fwh_sb_assignable_tests', $out );
	}

	/**
	 * Assign a test: find or create the student, give access, save the row, email the student.
	 *
	 * @param array $d email, name, test_key, date (Toronto Y-m-d), time (Toronto H:i), trainer_id.
	 * @return array|\WP_Error [ 'id' => int, 'user_id' => int, 'created_user' => bool, 'emailed' => bool ]
	 */
	public static function create( array $d ) {
		global $wpdb;
		$tests = self::tests();
		if ( ! isset( $tests[ $d['test_key'] ] ) ) {
			return new \WP_Error( 'fwh_sb_test', __( 'Please choose a test from the list.', 'fwh-speaking-booking' ) );
		}
		$trainer = Repo::trainer( (int) $d['trainer_id'] );
		if ( ! $trainer || ! $trainer->active ) {
			return new \WP_Error( 'fwh_sb_trainer', __( 'Please choose an active trainer.', 'fwh-speaking-booking' ) );
		}
		$start = Time::toronto_to_utc( $d['date'], $d['time'] );
		if ( ! $start ) {
			return new \WP_Error( 'fwh_sb_when', __( 'Please enter a valid date and time.', 'fwh-speaking-booking' ) );
		}

		$existing = get_user_by( 'email', $d['email'] );
		$lock     = 'fwh_sb_assign_' . md5( strtolower( $d['email'] ) );
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock ) ) ) {
			return new \WP_Error( 'fwh_sb_busy', __( 'Another assignment for this email is being saved. Please try again.', 'fwh-speaking-booking' ) );
		}
		$created_user = false;
		$user_id      = $existing ? (int) $existing->ID : 0;
		try {
			// Block the same student, test, date and time.
			if ( $user_id ) {
				$dup = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . self::t() . " WHERE user_id = %d AND test_key = %s AND start_utc = %s AND status = 'assigned'", $user_id, $d['test_key'], $start ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				if ( $dup ) {
					return new \WP_Error( 'fwh_sb_dup', __( 'This student already has this test at that date and time.', 'fwh-speaking-booking' ) );
				}
			}
			if ( ! $user_id ) {
				$user_id = wp_insert_user(
					array(
						'user_login'   => $d['email'],
						'user_email'   => $d['email'],
						'display_name' => $d['name'],
						'first_name'   => $d['name'],
						'user_pass'    => wp_generate_password( 24, true, true ),
						'role'         => Test_Access::ROLE,
					)
				);
				if ( is_wp_error( $user_id ) ) {
					Log::error( 'Assign test: could not create the student account: ' . $user_id->get_error_message() );
					return new \WP_Error( 'fwh_sb_user', __( 'Could not create the student account.', 'fwh-speaking-booking' ) );
				}
				$user_id      = (int) $user_id;
				$created_user = true;
				update_user_meta( $user_id, Test_Access::NEEDS_PASSWORD, 1 );
			}
			$ok = $wpdb->insert(
				self::t(),
				array(
					'user_id'     => $user_id,
					'test_key'    => $d['test_key'],
					'test_name'   => $tests[ $d['test_key'] ],
					'trainer_id'  => (int) $trainer->id,
					'start_utc'   => $start,
					'status'      => 'assigned',
					'created_by'  => get_current_user_id(),
					'created_utc' => Time::now_utc(),
				)
			);
			if ( ! $ok ) {
				Log::error( 'Assign test: could not save the assignment: ' . $wpdb->last_error );
				if ( $created_user ) {
					require_once ABSPATH . 'wp-admin/includes/user.php';
					wp_delete_user( $user_id ); // Do not leave a half-done account behind.
				}
				return new \WP_Error( 'fwh_sb_save', __( 'Could not save the assignment.', 'fwh-speaking-booking' ) );
			}
			$id = (int) $wpdb->insert_id;
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}

		Test_Access::grant( $user_id, $d['test_key'], $id );
		$emailed = self::email( $id );
		return array( 'id' => $id, 'user_id' => $user_id, 'created_user' => $created_user, 'emailed' => $emailed );
	}

	public static function get( int $id ): ?object {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::t() . ' WHERE id = %d', $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/** Cancel an assignment. Access is removed when the student has no other active assignment for that test. */
	public static function cancel( int $id ): bool {
		global $wpdb;
		$a = self::get( $id );
		if ( ! $a || 'assigned' !== $a->status ) {
			return false;
		}
		$wpdb->update( self::t(), array( 'status' => 'cancelled' ), array( 'id' => $id ) );
		$left = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . self::t() . " WHERE user_id = %d AND test_key = %s AND status = 'assigned'", (int) $a->user_id, $a->test_key ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( 0 === $left ) {
			Test_Access::revoke( (int) $a->user_id, $a->test_key, $id );
		}
		return true;
	}

	/** All assignments, newest test date first, with student and trainer names. */
	public static function all( int $limit = 200 ): array {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT a.*, u.display_name AS student_name, u.user_email AS student_email, t.name AS trainer_name FROM ' . self::t() . ' a LEFT JOIN ' . $wpdb->users . ' u ON u.ID = a.user_id LEFT JOIN ' . Schema::table( 'trainers' ) . ' t ON t.id = a.trainer_id ORDER BY a.start_utc DESC LIMIT %d', $limit ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/** One trainer's own upcoming assignments, soonest first. The student's email is not selected. */
	public static function for_trainer( int $trainer_id, int $limit = 200 ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT a.id, a.test_name, a.start_utc, a.status, u.display_name AS student_name FROM ' . self::t() . ' a LEFT JOIN ' . $wpdb->users . " u ON u.ID = a.user_id WHERE a.trainer_id = %d AND a.status = 'assigned' ORDER BY a.start_utc >= %s DESC, ABS(TIMESTAMPDIFF(SECOND, %s, a.start_utc)) ASC LIMIT %d", $trainer_id, Time::now_utc(), Time::now_utc(), $limit ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		foreach ( $rows as $r ) {
			// An account with no display name shows its email as the name; a trainer must never see that.
			if ( false !== strpos( (string) $r->student_name, '@' ) ) {
				$r->student_name = __( 'Student', 'fwh-speaking-booking' );
			}
		}
		return $rows;
	}

	/** Email the student: test, date, time, zone, trainer, login link and password link. */
	public static function email( int $id ): bool {
		$a = self::get( $id );
		$u = $a ? get_userdata( (int) $a->user_id ) : null;
		if ( ! $a || ! $u ) {
			return false;
		}
		$trainer = Repo::trainer( (int) $a->trainer_id );
		// Only a student who has not set a password yet gets a link. WordPress keeps one reset key per account, so
		// issuing a new one for everyone would break the link in an earlier email (and nag students who already have a password).
		$reset = '';
		if ( get_user_meta( $u->ID, Test_Access::NEEDS_PASSWORD, true ) ) {
			$key   = get_password_reset_key( $u );
			$reset = is_wp_error( $key ) ? '' : network_site_url( 'wp-login.php?action=rp&key=' . rawurlencode( $key ) . '&login=' . rawurlencode( $u->user_login ), 'login' );
		}
		$at      = ( new \DateTimeImmutable( $a->start_utc, Time::utc() ) )->setTimezone( Time::toronto() );
		$html    = Mailer::render_public(
			'email-assignment',
			array(
				'name'    => $u->display_name,
				'test'    => $a->test_name,
				'when'    => $at->format( 'l, j F Y' ),
				'time'    => $at->format( 'g:i A' ),
				'zone'    => 'Eastern Time (Toronto), ' . $at->format( 'T' ),
				'trainer' => $trainer ? $trainer->name : '',
				'login'   => wp_login_url(),
				'reset'   => $reset,
				'contact' => (string) Settings::get( 'contact_email' ),
			)
		);
		$sent = wp_mail( $u->user_email, 'Your ' . $a->test_name . ' is scheduled', $html, array( 'Content-Type: text/html; charset=UTF-8' ) );
		if ( ! $sent ) {
			Log::error( 'Assignment email failed for assignment ' . $id . ' (check the site mail / SMTP setup)' );
		}
		return (bool) $sent;
	}
}
