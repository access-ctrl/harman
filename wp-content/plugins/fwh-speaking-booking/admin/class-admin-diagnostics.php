<?php
/**
 * Admin-only diagnostics: generated slots for a trainer on key dates in several time zones.
 *
 * @package FWH\SpeakingBooking
 */

namespace FWH\SpeakingBooking;

defined( 'ABSPATH' ) || exit;

class Admin_Diagnostics {

	private const ZONES = array(
		'America/Toronto' => 'Toronto',
		'Asia/Kolkata'    => 'India',
		'Asia/Dubai'      => 'Dubai',
	);

	public function render(): void {
		if ( ! current_user_can( 'fwh_sb_manage' ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'fwh-speaking-booking' ) );
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only view.
		$selected = isset( $_GET['trainer'] ) ? absint( $_GET['trainer'] ) : 0;
		$start    = isset( $_GET['start'] ) ? sanitize_text_field( wp_unslash( $_GET['start'] ) ) : '';
		$time     = isset( $_GET['time'] ) ? sanitize_text_field( wp_unslash( $_GET['time'] ) ) : '10:00';
		// phpcs:enable
		$trainers = Repo::trainers();

		echo '<div class="wrap"><h1>' . esc_html__( 'Plan diagnostics', 'fwh-speaking-booking' ) . '</h1>';
		echo '<p class="description">' . esc_html__( 'Pick a trainer, a start date and a Toronto time. This lists every session date the plan would have, with Toronto and student-zone times, and the first date that makes the trainer ineligible. Booking window and minimum notice are ignored; hours, blocks and booked sessions still apply.', 'fwh-speaking-booking' ) . '</p>';
		echo '<form method="get"><input type="hidden" name="page" value="fwh-sb-diagnostics"><label for="fwh_sb_diag_t">' . esc_html__( 'Trainer', 'fwh-speaking-booking' ) . '</label> <select id="fwh_sb_diag_t" name="trainer">';
		foreach ( $trainers as $t ) {
			printf( '<option value="%d" %s>%s</option>', (int) $t->id, selected( $selected, (int) $t->id, false ), esc_html( $t->name ) );
		}
		echo '</select> <label for="fwh_sb_diag_d">' . esc_html__( 'Start date', 'fwh-speaking-booking' ) . '</label> <input type="date" id="fwh_sb_diag_d" name="start" value="' . esc_attr( $start ) . '"> <label for="fwh_sb_diag_h">' . esc_html__( 'Time (Toronto)', 'fwh-speaking-booking' ) . '</label> <input type="time" id="fwh_sb_diag_h" name="time" value="' . esc_attr( $time ) . '"> ';
		submit_button( __( 'Show plan', 'fwh-speaking-booking' ), 'secondary', '', false );
		echo '</form>';

		if ( $selected && Repo::trainer( $selected ) && Time::valid_date( $start ) && Time::valid_time( $time ) ) {
			$ctx   = Plan::context( $start, $start, array( 'trainer_id' => $selected, 'ignore_limits' => true ) );
			$check = Plan::check( $ctx, $selected, $start, $time );
			$sess  = $check['sessions'];
			echo '<h2>' . esc_html( sprintf( /* translators: 1: start date, 2: time, 3: number of sessions */ __( 'Plan from %1$s at %2$s: %3$d sessions', 'fwh-speaking-booking' ), Time::pretty_date( $start ), $time, count( $sess ) ) ) . '</h2>';
			if ( $check['ok'] ) {
				echo '<p><strong>' . esc_html__( 'This trainer is eligible for the whole plan.', 'fwh-speaking-booking' ) . '</strong></p>';
			} else {
				echo '<p><strong>' . esc_html( sprintf( /* translators: 1: date, 2: reason */ __( 'Not eligible. First date that fails: %1$s (%2$s).', 'fwh-speaking-booking' ), Time::pretty_date( $check['fail_date'] ), $check['reason'] ) ) . '</strong></p>';
			}
			if ( $sess ) {
				$problems = Plan::problems( $ctx, $selected, $sess );
				echo '<table class="widefat striped" style="max-width:900px"><thead><tr><th>#</th><th>Toronto</th>';
				foreach ( self::ZONES as $zone => $name ) {
					if ( 'America/Toronto' !== $zone ) {
						echo '<th>' . esc_html( $name ) . '</th>';
					}
				}
				echo '<th>' . esc_html__( 'Fits this trainer?', 'fwh-speaking-booking' ) . '</th></tr></thead><tbody>';
				foreach ( $sess as $se ) {
					$dt = new \DateTimeImmutable( $se['start_utc'], Time::utc() );
					echo '<tr><td>' . esc_html( (string) $se['seq'] ) . '</td><td>' . esc_html( $dt->setTimezone( Time::toronto() )->format( 'D j M Y H:i T' ) ) . '</td>';
					foreach ( self::ZONES as $zone => $name ) {
						if ( 'America/Toronto' !== $zone ) {
							echo '<td>' . esc_html( $dt->setTimezone( new \DateTimeZone( $zone ) )->format( 'D j M H:i T' ) ) . '</td>';
						}
					}
					$why = $problems[ $se['seq'] ] ?? '';
					echo '<td>' . ( '' === $why ? esc_html__( 'Yes', 'fwh-speaking-booking' ) : '<span style="color:#b32d2e">' . esc_html( $why ) . '</span>' ) . '</td></tr>';
				}
				echo '</tbody></table>';
			}
		}
		echo '</div>';
	}
}
