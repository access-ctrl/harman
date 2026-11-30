<?php
/**
 * Confirmation emails: exactly one to the student, one to the trainer (coordinator in CC).
 *
 * @package FWH\SpeakingBooking
 */

namespace FWH\SpeakingBooking;

defined( 'ABSPATH' ) || exit;

class Mailer {

	/** Render a template for other classes (same folder, same escaping rules). */
	public static function render_public( string $template, array $vars ): string {
		return self::render( $template, $vars );
	}

	private static function render( string $template, array $vars ): string {
		$file = FWH_SB_DIR . 'templates/' . $template . '.php';
		if ( ! is_readable( $file ) ) {
			return '';
		}
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- template variables, controlled by this class.
		extract( $vars, EXTR_SKIP );
		ob_start();
		include $file;
		return (string) ob_get_clean();
	}

	/** Option holding the time of the last failed confirmation email; cleared by a success. */
	public const FAIL_OPTION = 'fwh_sb_mail_failed';

	public static function send_confirmations( int $booking_id ): bool {
		$b = Bookings::get( $booking_id );
		if ( ! $b || empty( $b->meet_link ) || 'ok' !== $b->meet_status ) {
			return false; // Never email without a Meet link.
		}
		if ( 'test' === $b->kind ) {
			return self::send_test_emails( $b );
		}
		$ok = true;
		$trainer     = Repo::trainer( (int) $b->trainer_id );
		$coordinator = (string) Settings::get( 'coordinator_email' );
		$contact     = (string) Settings::get( 'contact_email' );
		$headers     = array( 'Content-Type: text/html; charset=UTF-8' );

		// Student: time in their own zone.
		try {
			$zone = new \DateTimeZone( $b->student_tz );
		} catch ( \Exception $e ) {
			$zone = Time::toronto();
		}
		$sessions = Bookings::sessions_of( (int) $b->id );
		$rows_stu = array();
		$rows_tr  = array();
		foreach ( $sessions as $se ) {
			if ( 'cancelled' === $se->status ) {
				continue;
			}
			$at         = new \DateTimeImmutable( $se->start_utc, Time::utc() );
			$loc        = $at->setTimezone( $zone );
			$tor        = $at->setTimezone( Time::toronto() );
			$rows_stu[] = array( 'seq' => (int) $se->seq, 'date' => $loc->format( 'D, j M Y' ), 'time' => $loc->format( 'g:i A' ) . ' ' . $loc->format( 'T' ) );
			$rows_tr[]  = array( 'seq' => (int) $se->seq, 'date' => $tor->format( 'D, j M Y' ), 'time' => $tor->format( 'g:i A' ) . ' ' . $tor->format( 'T' ) );
		}
		$plan = array(
			'b'         => $b,
			'plan_name' => (string) Settings::get( 'plan_name' ),
			'start'     => Time::pretty_date( (string) $b->plan_start_date ),
			'end'       => Time::pretty_date( (string) $b->plan_end_date ),
			'count'     => count( $rows_stu ),
		);
		$html = self::render(
			'email-student',
			$plan + array(
				'rows'     => $rows_stu,
				'zone'     => $zone->getName(),
				'duration' => (int) Settings::get( 'duration' ),
				'duration_label' => Shortcode::duration_label(),
				'contact'  => $contact,
				'whatsapp' => (string) Settings::get( 'contact_whatsapp' ),
			)
		);
		if ( ! wp_mail( $b->student_email, 'Your ' . $plan['plan_name'] . ' is confirmed (' . $b->ref . ')', $html, $headers ) ) {
			$ok = false;
			Log::error( 'Student email failed for ' . $b->ref . ' (check the site mail / SMTP setup)' );
		}

		// Trainer, coordinator in CC.
		if ( $trainer && is_email( $trainer->email ) ) {
			$th = $headers;
			if ( is_email( $coordinator ) ) {
				$th[] = 'Cc: ' . $coordinator;
			}
			$html = self::render(
				'email-trainer',
				$plan + array(
					'rows'         => $rows_tr,
					'show_contact' => (bool) Settings::get( 'trainer_sees_contact' ),
				)
			);
			if ( ! wp_mail( $trainer->email, 'New speaking plan: ' . $b->student_name . ' (' . $b->ref . ')', $html, $th ) ) {
				$ok = false;
				Log::error( 'Trainer email failed for ' . $b->ref . ' (check the site mail / SMTP setup)' );
			}
		}
		if ( $ok ) {
			delete_option( self::FAIL_OPTION );
		} else {
			update_option( self::FAIL_OPTION, Time::now_utc(), false );
		}
		return $ok;
	}

	/** Emails for an assigned test: the student gets the Meet link, the trainer gets a notice (coordinator in CC). */
	private static function send_test_emails( object $b ): bool {
		$trainer = Repo::trainer( (int) $b->trainer_id );
		$headers = array( 'Content-Type: text/html; charset=UTF-8' );
		$rows = array();
		foreach ( Bookings::sessions_of( (int) $b->id ) as $se ) {
			if ( 'cancelled' !== $se->status ) {
				$rows[] = array( 'seq' => (int) $se->seq, 'date' => Time::utc_to_toronto( $se->start_utc, 'D, j M Y' ), 'time' => Time::utc_to_toronto( $se->start_utc, 'g:i A T' ) );
			}
		}
		$vars = array(
			'b'       => $b,
			'trainer' => $trainer ? $trainer->name : '',
			'start'   => Time::pretty_date( (string) $b->plan_start_date ),
			'end'     => Time::pretty_date( (string) $b->plan_end_date ),
			'count'   => count( $rows ),
			'rows'    => $rows,
			'contact' => (string) Settings::get( 'contact_email' ),
		);
		$ok = true;
		if ( ! wp_mail( $b->student_email, 'Your speaking test is scheduled (' . $b->ref . ')', self::render( 'email-assignment', $vars ), $headers ) ) {
			$ok = false;
			Log::error( 'Student email failed for ' . $b->ref . ' (check the site mail / SMTP setup)' );
		}
		if ( $trainer && is_email( $trainer->email ) ) {
			$coordinator = (string) Settings::get( 'coordinator_email' );
			$th          = $headers;
			if ( is_email( $coordinator ) ) {
				$th[] = 'Cc: ' . $coordinator;
			}
			$vars['show_contact'] = (bool) Settings::get( 'trainer_sees_contact' );
			if ( ! wp_mail( $trainer->email, 'Speaking test assigned: ' . $b->student_name . ' (' . $b->ref . ')', self::render( 'email-assignment-trainer', $vars ), $th ) ) {
				$ok = false;
				Log::error( 'Trainer email failed for ' . $b->ref . ' (check the site mail / SMTP setup)' );
			}
		}
		if ( $ok ) {
			delete_option( self::FAIL_OPTION );
		} else {
			update_option( self::FAIL_OPTION, Time::now_utc(), false );
		}
		return $ok;
	}

	/** Admin warning shown when the last confirmation email could not be sent. */
	public static function failure_notice(): void {
		if ( ! get_option( self::FAIL_OPTION ) ) {
			return;
		}
		echo '<div class="notice notice-error"><p>' . esc_html__( 'Confirmation emails could not be sent. This site has no working mail setup: install and configure an SMTP plugin (for example WP Mail SMTP), then use "Resend emails" on the booking.', 'fwh-speaking-booking' ) . '</p></div>';
	}
}
