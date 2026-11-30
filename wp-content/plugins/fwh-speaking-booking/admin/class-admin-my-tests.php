<?php
/**
 * Trainer's read-only list of the tests assigned to their own students.
 *
 * @package FWH\SpeakingBooking
 */

namespace FWH\SpeakingBooking;

defined( 'ABSPATH' ) || exit;

class Admin_My_Tests {

	public const PAGE = 'fwh-sb-my-tests';

	public function render(): void {
		if ( ! current_user_can( 'fwh_sb_trainer' ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'fwh-speaking-booking' ), 403 );
		}
		echo '<div class="wrap fwh-sb-admin"><h1>' . esc_html__( 'Assigned Tests', 'fwh-speaking-booking' ) . '</h1>';
		$trainer = Trainer_Access::current_trainer(); // Resolved from the logged-in user, never from the request.
		if ( ! $trainer ) {
			echo '<p>' . esc_html__( 'Your account is not linked to a trainer profile yet. Please contact the coordinator.', 'fwh-speaking-booking' ) . '</p></div>';
			return;
		}
		echo '<p class="description">' . esc_html__( 'Tests assigned to your students, soonest first. Times are Toronto time. This list is read only.', 'fwh-speaking-booking' ) . '</p>';
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Date', 'fwh-speaking-booking' ) . '</th><th>' . esc_html__( 'Time', 'fwh-speaking-booking' ) . '</th><th>' . esc_html__( 'Student', 'fwh-speaking-booking' ) . '</th><th>' . esc_html__( 'Test', 'fwh-speaking-booking' ) . '</th></tr></thead><tbody>';
		$rows = Assignments::for_trainer( (int) $trainer->id );
		if ( ! $rows ) {
			echo '<tr><td colspan="4">' . esc_html__( 'No tests assigned to you.', 'fwh-speaking-booking' ) . '</td></tr>';
		}
		foreach ( $rows as $a ) {
			echo '<tr><td>' . esc_html( Time::utc_to_toronto( $a->start_utc, 'D j M Y' ) ) . '</td><td>' . esc_html( Time::utc_to_toronto( $a->start_utc, 'H:i' ) ) . '</td><td>' . esc_html( (string) $a->student_name ) . '</td><td>' . esc_html( $a->test_name ) . '</td></tr>';
		}
		echo '</tbody></table></div>';
	}
}
