<?php
/**
 * Coordinator / administrator Bookings page: tabs, filters, cancel.
 *
 * @package FWH\SpeakingBooking
 */

namespace FWH\SpeakingBooking;

defined( 'ABSPATH' ) || exit;

class Admin_Bookings {

	public const PAGE     = 'fwh-sb-bookings';
	private const PER_PAGE = 50;

	public function init(): void {
		add_action( 'admin_post_fwh_sb_cancel_booking', array( $this, 'handle_cancel' ) );
		add_action( 'admin_post_fwh_sb_resend_emails', array( $this, 'handle_resend' ) );
		add_action( 'admin_post_fwh_sb_cancel_session', array( $this, 'handle_cancel_session' ) );
	}

	public function handle_cancel_session(): void {
		if ( ! $this->allowed() ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'fwh-speaking-booking' ), 403 );
		}
		check_admin_referer( 'fwh_sb_cancel_session' );
		$id  = isset( $_POST['session_id'] ) ? absint( $_POST['session_id'] ) : 0;
		$res = $id ? Bookings::cancel_session( $id ) : 'not_cancellable';
		if ( 'cancelled' === $res ) {
			Notice::add( 'success', __( 'Session cancelled and removed from the calendar. No email was sent.', 'fwh-speaking-booking' ) );
		} elseif ( 'cancelled_event_failed' === $res ) {
			Notice::add( 'error', __( 'Session cancelled, but it could not be removed from the Google Calendar. Please delete that date from the trainer\'s calendar by hand.', 'fwh-speaking-booking' ) );
		} else {
			Notice::add( 'error', __( 'That session cannot be cancelled.', 'fwh-speaking-booking' ) );
		}
		$back = wp_get_referer();
		wp_safe_redirect( $back ? $back : add_query_arg( 'page', self::PAGE, admin_url( 'admin.php' ) ) );
		exit;
	}

	public function handle_resend(): void {
		if ( ! $this->allowed() ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'fwh-speaking-booking' ), 403 );
		}
		check_admin_referer( 'fwh_sb_resend_emails' );
		$id = isset( $_POST['booking_id'] ) ? absint( $_POST['booking_id'] ) : 0;
		$b  = $id ? Bookings::get( $id ) : null;
		if ( $b && 'paid' === $b->status && 'ok' === $b->meet_status && Mailer::send_confirmations( $id ) ) {
			Notice::add( 'success', __( 'Confirmation emails sent.', 'fwh-speaking-booking' ) );
		} else {
			Notice::add( 'error', __( 'The emails could not be sent. Check the site mail (SMTP) setup.', 'fwh-speaking-booking' ) );
		}
		$back = wp_get_referer();
		wp_safe_redirect( $back ? $back : add_query_arg( 'page', self::PAGE, admin_url( 'admin.php' ) ) );
		exit;
	}

	private function allowed(): bool {
		return current_user_can( 'fwh_sb_view_bookings' ) || current_user_can( 'fwh_sb_manage' );
	}

	public function handle_cancel(): void {
		if ( ! $this->allowed() ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'fwh-speaking-booking' ), 403 );
		}
		check_admin_referer( 'fwh_sb_cancel_booking' );
		$id  = isset( $_POST['booking_id'] ) ? absint( $_POST['booking_id'] ) : 0;
		$res = $id ? Bookings::cancel( $id ) : 'not_cancellable';
		if ( 'cancelled' === $res ) {
			Notice::add( 'success', __( 'Booking cancelled and the time slot is free again.', 'fwh-speaking-booking' ) );
		} elseif ( 'cancelled_event_failed' === $res ) {
			Notice::add( 'error', __( 'Booking cancelled and the slot is free, but the Google Calendar event could not be deleted. Please remove it from the trainer\'s calendar by hand.', 'fwh-speaking-booking' ) );
		} else {
			Notice::add( 'error', __( 'That booking cannot be cancelled.', 'fwh-speaking-booking' ) );
		}
		$back = wp_get_referer();
		wp_safe_redirect( $back ? $back : add_query_arg( 'page', self::PAGE, admin_url( 'admin.php' ) ) );
		exit;
	}

	public function render(): void {
		if ( ! $this->allowed() ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'fwh-speaking-booking' ) );
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only filters.
		$tab     = isset( $_GET['tab'] ) ? sanitize_key( $_GET['tab'] ) : 'upcoming';
		$trainer = isset( $_GET['trainer'] ) ? absint( $_GET['trainer'] ) : 0;
		$from    = isset( $_GET['from'] ) ? sanitize_text_field( wp_unslash( $_GET['from'] ) ) : '';
		$to      = isset( $_GET['to'] ) ? sanitize_text_field( wp_unslash( $_GET['to'] ) ) : '';
		$paged   = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
		// phpcs:enable
		$tabs = array(
			'upcoming'  => __( 'Active', 'fwh-speaking-booking' ),
			'past'      => __( 'Completed', 'fwh-speaking-booking' ),
			'held'      => __( 'Held / Expired', 'fwh-speaking-booking' ),
			'cancelled' => __( 'Cancelled', 'fwh-speaking-booking' ),
		);
		$tab  = isset( $tabs[ $tab ] ) ? $tab : 'upcoming';
		$from = Time::valid_date( $from ) ? $from : '';
		$to   = Time::valid_date( $to ) ? $to : '';

		$q = array(
			'trainer_id' => $trainer,
			'limit'      => self::PER_PAGE,
			'offset'     => ( $paged - 1 ) * self::PER_PAGE,
			'order'      => 'asc',
		);
		if ( 'upcoming' === $tab ) {
			$q['statuses'] = array( 'paid' );
			$q['when']     = 'upcoming';
		} elseif ( 'past' === $tab ) {
			$q['statuses'] = array( 'paid' );
			$q['when']     = 'past';
			$q['order']    = 'desc';
		} elseif ( 'held' === $tab ) {
			$q['statuses'] = array( 'held', 'expired' );
			$q['order']    = 'desc';
		} else {
			$q['statuses'] = array( 'cancelled' );
			$q['order']    = 'desc';
		}
		if ( $from ) {
			$q['from_utc'] = Time::toronto_to_utc( $from, '00:00' );
		}
		if ( $to ) {
			$q['to_utc'] = Time::toronto_to_utc( ( new \DateTimeImmutable( $to, Time::utc() ) )->modify( '+1 day' )->format( 'Y-m-d' ), '00:00' );
		}
		$res = Booking_Query::search( $q );

		echo '<div class="wrap fwh-sb-admin"><h1>' . esc_html__( 'Bookings', 'fwh-speaking-booking' ) . '</h1>';
		Notice::render();
		Mailer::failure_notice();

		$filters = array_filter( array( 'trainer' => $trainer, 'from' => $from, 'to' => $to ) );
		echo '<h2 class="nav-tab-wrapper">';
		foreach ( $tabs as $k => $label ) {
			printf( '<a class="nav-tab %s" href="%s">%s</a>', $k === $tab ? 'nav-tab-active' : '', esc_url( add_query_arg( array_merge( array( 'page' => self::PAGE, 'tab' => $k ), $filters ), admin_url( 'admin.php' ) ) ), esc_html( $label ) );
		}
		echo '</h2>';

		echo '<form method="get" class="fwh-sb-filters"><input type="hidden" name="page" value="' . esc_attr( self::PAGE ) . '"><input type="hidden" name="tab" value="' . esc_attr( $tab ) . '">';
		echo '<label>' . esc_html__( 'Trainer', 'fwh-speaking-booking' ) . ' <select name="trainer"><option value="0">' . esc_html__( 'All', 'fwh-speaking-booking' ) . '</option>';
		foreach ( Repo::trainers() as $t ) {
			printf( '<option value="%d" %s>%s</option>', (int) $t->id, selected( $trainer, (int) $t->id, false ), esc_html( $t->name ) );
		}
		echo '</select></label> <label>' . esc_html__( 'From', 'fwh-speaking-booking' ) . ' <input type="date" name="from" value="' . esc_attr( $from ) . '"></label> <label>' . esc_html__( 'To', 'fwh-speaking-booking' ) . ' <input type="date" name="to" value="' . esc_attr( $to ) . '"></label> ';
		submit_button( __( 'Filter', 'fwh-speaking-booking' ), 'secondary', '', false );
		echo '</form>';

		// Every session of the plans on this page, in one query.
		$sessions = array();
		if ( $res['rows'] ) {
			global $wpdb;
			$ids  = array_map( static fn( $r ) => (int) $r->id, $res['rows'] );
			$in   = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . Schema::table( 'sessions' ) . " WHERE booking_id IN ({$in}) ORDER BY booking_id, seq", $ids ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			foreach ( $rows as $r ) {
				$sessions[ (int) $r->booking_id ][] = $r;
			}
		}

		echo '<table class="widefat striped fwh-sb-bookings"><thead><tr>';
		foreach ( array( 'Ref', 'Student', 'Email', 'Phone', 'Trainer', 'Plan', 'Sessions', 'Status', 'Meet link', 'Meet status', '' ) as $h ) {
			echo '<th>' . esc_html( $h ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		if ( ! $res['rows'] ) {
			echo '<tr><td colspan="11">' . esc_html__( 'No plans found.', 'fwh-speaking-booking' ) . '</td></tr>';
		}
		$now = Time::now_utc();
		foreach ( $res['rows'] as $b ) {
			$list   = $sessions[ (int) $b->id ] ?? array();
			$booked = count( array_filter( $list, static fn( $x ) => 'booked' === $x->status ) );
			echo '<tr><td>' . esc_html( $b->ref ) . '</td><td>' . esc_html( $b->student_name ) . '</td><td>' . esc_html( $b->student_email ) . '</td><td>' . esc_html( $b->student_phone ) . '</td><td>' . esc_html( (string) $b->trainer_name ) . '</td>';
			$is_test = 'test' === $b->kind;
			echo '<td>' . ( $is_test ? '<strong>' . esc_html__( 'Assigned test', 'fwh-speaking-booking' ) . '</strong><br>' . esc_html( Time::pretty_date( (string) $b->plan_start_date ) ) : esc_html( Time::pretty_date( (string) $b->plan_start_date ) . ' to ' . Time::pretty_date( (string) $b->plan_end_date ) ) ) . '<br><small>' . esc_html( substr( (string) $b->slot_time, 0, 5 ) ) . ' Toronto</small></td>';
			echo '<td>' . esc_html( sprintf( '%d of %d', $booked, (int) $b->sessions_count ) ) . '</td><td>' . esc_html( ucfirst( $b->status ) ) . '</td><td>';
			echo $b->meet_link ? '<a target="_blank" rel="noopener noreferrer" href="' . esc_url( $b->meet_link ) . '">' . esc_html__( 'Open', 'fwh-speaking-booking' ) . '</a>' : '&mdash;'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
			echo '</td><td>' . esc_html( $b->meet_status );
			if ( 'paid' === $b->status && 'ok' !== $b->meet_status ) {
				echo ' ' . $this->action_form( 'fwh_sb_retry_meet', 'fwh_sb_retry_meet', (int) $b->id, __( 'Retry Meet link', 'fwh-speaking-booking' ), '' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in action_form().
			}
			if ( 'paid' === $b->status && 'ok' === $b->meet_status ) {
				echo ' ' . $this->action_form( 'fwh_sb_resend_emails', 'fwh_sb_resend_emails', (int) $b->id, __( 'Resend emails', 'fwh-speaking-booking' ), __( 'Send the confirmation emails to the student and trainer again?', 'fwh-speaking-booking' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in action_form().
			}
			echo '</td><td>';
			if ( in_array( $b->status, array( 'paid', 'held' ), true ) ) {
				echo $this->action_form( 'fwh_sb_cancel_booking', 'fwh_sb_cancel_booking', (int) $b->id, $is_test ? __( 'Cancel test', 'fwh-speaking-booking' ) : __( 'Cancel plan', 'fwh-speaking-booking' ), $is_test ? __( 'Cancel this test? The calendar event is deleted. No email is sent.', 'fwh-speaking-booking' ) : __( 'Cancel the whole plan? Every remaining session is cancelled and the calendar event is deleted. No email is sent.', 'fwh-speaking-booking' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in action_form().
			}
			echo '</td></tr>';
			if ( $list && ! $is_test ) {
				echo '<tr class="fwh-sb-sessions-row"><td colspan="11"><details><summary>' . esc_html( sprintf( /* translators: 1: ref, 2: number of sessions */ __( 'Sessions of %1$s (%2$d)', 'fwh-speaking-booking' ), $b->ref, count( $list ) ) ) . '</summary>';
				echo '<table class="widefat striped" style="max-width:640px;margin:8px 0"><thead><tr><th>#</th><th>Date (Toronto)</th><th>Time</th><th>Status</th><th></th></tr></thead><tbody>';
				foreach ( $list as $x ) {
					echo '<tr><td>' . esc_html( (string) $x->seq ) . '</td><td>' . esc_html( Time::utc_to_toronto( $x->start_utc, 'D j M Y' ) ) . '</td><td>' . esc_html( Time::utc_to_toronto( $x->start_utc, 'H:i' ) ) . '</td><td>' . esc_html( ucfirst( $x->status ) ) . '</td><td>';
					if ( in_array( $x->status, array( 'booked', 'held' ), true ) && $x->start_utc > $now && in_array( $b->status, array( 'paid', 'held' ), true ) ) {
						echo $this->session_form( (int) $x->id, (int) $x->seq ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in session_form().
					}
					echo '</td></tr>';
				}
				echo '</tbody></table></details></td></tr>';
			}
		}
		echo '</tbody></table>';

		$pages = (int) ceil( $res['total'] / self::PER_PAGE );
		if ( $pages > 1 ) {
			echo '<div class="tablenav"><div class="tablenav-pages">' . wp_kses_post(
				paginate_links(
					array(
						'base'    => add_query_arg( 'paged', '%#%' ),
						'format'  => '',
						'current' => $paged,
						'total'   => $pages,
					)
				)
			) . '</div></div>';
		}
		echo '</div>';
	}

	private function session_form( int $session_id, int $seq ): string {
		$confirm = sprintf( /* translators: %d: session number */ __( 'Cancel session %d only? It is removed from the calendar. No email is sent.', 'fwh-speaking-booking' ), $seq );
		$html    = '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline" onsubmit="return confirm(\'' . esc_js( $confirm ) . '\')">';
		$html   .= wp_nonce_field( 'fwh_sb_cancel_session', '_wpnonce', true, false );
		$html   .= '<input type="hidden" name="action" value="fwh_sb_cancel_session"><input type="hidden" name="session_id" value="' . esc_attr( (string) $session_id ) . '">';
		$html   .= '<button class="button-link button-link-delete">' . esc_html__( 'Cancel this session', 'fwh-speaking-booking' ) . '</button></form>';
		return $html;
	}

	private function action_form( string $action, string $nonce, int $id, string $label, string $confirm ): string {
		$onsubmit = '' === $confirm ? '' : ' onsubmit="return confirm(\'' . esc_js( $confirm ) . '\')"';
		$html     = '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline"' . $onsubmit . '>';
		$html    .= wp_nonce_field( $nonce, '_wpnonce', true, false );
		$html    .= '<input type="hidden" name="action" value="' . esc_attr( $action ) . '"><input type="hidden" name="booking_id" value="' . esc_attr( (string) $id ) . '">';
		$html    .= '<button class="button-link' . ( 'fwh_sb_cancel_booking' === $action ? ' button-link-delete' : '' ) . '">' . esc_html( $label ) . '</button></form>';
		return $html;
	}
}
