<?php
/**
 * "Assign Test" page (administrators only): give an in-house student a test on a date and time with a trainer.
 *
 * @package FWH\SpeakingBooking
 */

namespace FWH\SpeakingBooking;

defined( 'ABSPATH' ) || exit;

class Admin_Assign_Test {

	public const PAGE = 'fwh-sb-assign-test';

	public function init(): void {
		add_action( 'admin_post_fwh_sb_assign_test', array( $this, 'handle_save' ) );
		add_action( 'admin_post_fwh_sb_cancel_assignment', array( $this, 'handle_cancel' ) );
	}

	private function guard( string $action ): void {
		if ( ! current_user_can( 'fwh_sb_manage' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'fwh-speaking-booking' ), 403 );
		}
		check_admin_referer( $action );
	}

	public function handle_save(): void {
		$this->guard( 'fwh_sb_assign_test' );
		$g = static fn( string $k ): string => isset( $_POST[ $k ] ) && is_string( $_POST[ $k ] ) ? trim( sanitize_text_field( wp_unslash( $_POST[ $k ] ) ) ) : '';
		$email = sanitize_email( $g( 'student_email' ) );
		$name  = $g( 'student_name' );
		$date  = $g( 'date' );
		$time  = $g( 'time' );
		$tid   = isset( $_POST['trainer_id'] ) ? absint( $_POST['trainer_id'] ) : 0;

		$error = '';
		if ( ! is_email( $email ) || strlen( $email ) > 190 ) {
			$error = __( 'Please enter a valid student email.', 'fwh-speaking-booking' );
		} elseif ( '' === $name || mb_strlen( $name ) > 190 ) {
			$error = __( 'Please enter the student\'s name.', 'fwh-speaking-booking' );
		} elseif ( ! Time::valid_date( $date ) || ! Time::valid_time( $time ) ) {
			$error = __( 'Please enter a valid date and time.', 'fwh-speaking-booking' );
		}
		if ( '' !== $error ) {
			Notice::add( 'error', $error );
			Notice::redirect( self::PAGE );
		}
		$res = Assignments::create( array( 'email' => $email, 'name' => $name, 'date' => $date, 'time' => $time, 'trainer_id' => $tid ) );
		if ( is_wp_error( $res ) ) {
			Notice::add( 'error', $res->get_error_message() );
			Notice::redirect( self::PAGE );
		}
		Notice::add( 'success', sprintf( /* translators: %s: booking reference */ __( 'Test plan assigned (%s). The Google Meet link is being created; the student and trainer are emailed once it is ready. Check the Bookings page for its status.', 'fwh-speaking-booking' ), $res['ref'] ) );
		Notice::redirect( self::PAGE );
	}

	public function handle_cancel(): void {
		$this->guard( 'fwh_sb_cancel_assignment' );
		$id = isset( $_POST['assignment_id'] ) ? absint( $_POST['assignment_id'] ) : 0;
		Notice::add( $id && Assignments::cancel( $id ) ? 'success' : 'error', $id ? __( 'Assignment cancelled.', 'fwh-speaking-booking' ) : __( 'That assignment cannot be cancelled.', 'fwh-speaking-booking' ) );
		Notice::redirect( self::PAGE );
	}

	public function render(): void {
		if ( ! current_user_can( 'fwh_sb_manage' ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'fwh-speaking-booking' ), 403 );
		}
		echo '<div class="wrap fwh-sb-admin"><h1>' . esc_html__( 'Assign Test', 'fwh-speaking-booking' ) . '</h1>';
		Notice::render();
		echo '<p class="description">' . esc_html__( 'For in-house students who do not pay online. It books the same sessions as the Monthly Speaking Plan: the same time Monday to Saturday from the start date, one trainer, one Meet link. Time is Toronto time (Eastern Time). The student gets an email with the Google Meet link. No account or password is needed.', 'fwh-speaking-booking' ) . '</p>';

		$trainers = array_filter( Repo::trainers(), static fn( $t ) => (int) $t->active );
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><table class="form-table" role="presentation">';
		wp_nonce_field( 'fwh_sb_assign_test' );
		echo '<input type="hidden" name="action" value="fwh_sb_assign_test">';
		echo '<tr><th scope="row"><label for="fwh_sb_a_email">' . esc_html__( 'Student email', 'fwh-speaking-booking' ) . '</label></th><td><input type="email" id="fwh_sb_a_email" name="student_email" class="regular-text" required maxlength="190" autocomplete="off"></td></tr>';
		echo '<tr><th scope="row"><label for="fwh_sb_a_name">' . esc_html__( 'Student name', 'fwh-speaking-booking' ) . '</label></th><td><input type="text" id="fwh_sb_a_name" name="student_name" class="regular-text" required maxlength="190" autocomplete="off"></td></tr>';
		echo '<tr><th scope="row"><label for="fwh_sb_a_date">' . esc_html__( 'Start date', 'fwh-speaking-booking' ) . '</label></th><td><input type="date" id="fwh_sb_a_date" name="date" required></td></tr>';
		echo '<tr><th scope="row"><label for="fwh_sb_a_time">' . esc_html__( 'Time', 'fwh-speaking-booking' ) . '</label></th><td><input type="time" id="fwh_sb_a_time" name="time" required> <span class="description">' . esc_html__( 'Toronto time', 'fwh-speaking-booking' ) . '</span></td></tr>';
		echo '<tr><th scope="row"><label for="fwh_sb_a_trainer">' . esc_html__( 'Trainer', 'fwh-speaking-booking' ) . '</label></th><td><select id="fwh_sb_a_trainer" name="trainer_id" required><option value="">' . esc_html__( 'Choose a trainer', 'fwh-speaking-booking' ) . '</option>';
		foreach ( $trainers as $t ) {
			printf( '<option value="%d">%s</option>', (int) $t->id, esc_html( $t->name . ( $t->user_id ? '' : ' (no login yet)' ) ) );
		}
		echo '</select></td></tr></table>';
		submit_button( __( 'Save', 'fwh-speaking-booking' ) );
		echo '</form>';

		echo '<h2>' . esc_html__( 'Assignments', 'fwh-speaking-booking' ) . '</h2><table class="widefat striped"><thead><tr><th>' . esc_html__( 'Student', 'fwh-speaking-booking' ) . '</th><th>' . esc_html__( 'Meet link', 'fwh-speaking-booking' ) . '</th><th>' . esc_html__( 'Dates (Toronto time)', 'fwh-speaking-booking' ) . '</th><th>' . esc_html__( 'Trainer', 'fwh-speaking-booking' ) . '</th><th>' . esc_html__( 'Status', 'fwh-speaking-booking' ) . '</th><th></th></tr></thead><tbody>';
		$rows = Assignments::all();
		if ( ! $rows ) {
			echo '<tr><td colspan="6">' . esc_html__( 'No assignments yet.', 'fwh-speaking-booking' ) . '</td></tr>';
		}
		foreach ( $rows as $a ) {
			echo '<tr><td>' . esc_html( (string) $a->student_name ) . '<br><small>' . esc_html( (string) $a->student_email ) . '</small></td><td>' . ( $a->meet_link ? '<a target="_blank" rel="noopener noreferrer" href="' . esc_url( $a->meet_link ) . '">' . esc_html__( 'Open', 'fwh-speaking-booking' ) . '</a>' : esc_html( 'ok' === $a->meet_status || 'cancelled' === $a->status ? '-' : ( 'failed' === $a->meet_status ? __( 'Failed: use Retry on the Bookings page', 'fwh-speaking-booking' ) : __( 'Creating...', 'fwh-speaking-booking' ) ) ) ) . '</td><td>' . esc_html( Time::pretty_date( (string) $a->plan_start_date ) . ' to ' . Time::pretty_date( (string) $a->plan_end_date ) . ', ' . substr( (string) $a->slot_time, 0, 5 ) . ' (' . (int) $a->sessions_count . ' sessions)' ) . '</td><td>' . esc_html( (string) $a->trainer_name ) . '</td><td>' . esc_html( ucfirst( 'paid' === $a->status ? 'assigned' : $a->status ) ) . '</td><td>';
			if ( 'paid' === $a->status ) {
				echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" onsubmit="return confirm(\'' . esc_js( __( 'Cancel this whole test? Every remaining session is cancelled and the calendar event is deleted. No email is sent.', 'fwh-speaking-booking' ) ) . '\')">';
				wp_nonce_field( 'fwh_sb_cancel_assignment' );
				echo '<input type="hidden" name="action" value="fwh_sb_cancel_assignment"><input type="hidden" name="assignment_id" value="' . esc_attr( (string) $a->id ) . '"><button class="button-link button-link-delete">' . esc_html__( 'Cancel', 'fwh-speaking-booking' ) . '</button></form>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table></div>';
	}
}
