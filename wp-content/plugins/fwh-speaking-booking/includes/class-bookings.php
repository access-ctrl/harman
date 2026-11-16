<?php
/**
 * Booking lifecycle for a Monthly Speaking Plan: place a hold on every session, create Stripe Checkout,
 * confirm payment (all sessions become booked), expire or cancel.
 *
 * A booking becomes paid only via mark_paid(), which is reached only from the
 * signature-verified webhook or a server-side Stripe API check.
 *
 * @package FWH\SpeakingBooking
 */

namespace FWH\SpeakingBooking;

defined( 'ABSPATH' ) || exit;

class Bookings {

	public const MAX_LIVE_HOLDS  = 3;
	// Stripe requires expires_at to be at least 30 minutes after creation, so we ask for 31
	// to survive request latency. It is still shorter than the 35 minute hold.
	public const CHECKOUT_SECONDS = 1860;

	private static function t(): string {
		return Schema::table( 'bookings' );
	}

	private static function st(): string {
		return Schema::table( 'sessions' );
	}

	public static function get( int $id ): ?object {
		global $wpdb;
		$t = self::t();
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE id = %d", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	public static function get_by_ref( string $ref ): ?object {
		global $wpdb;
		$t = self::t();
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE ref = %s", $ref ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	private static function update( int $id, array $data ): void {
		global $wpdb;
		$data['updated_utc'] = Time::now_utc();
		$wpdb->update( self::t(), $data, array( 'id' => $id ) );
	}

	/** HMAC token that authorises the Stripe "cancel" return for one booking. */
	public static function cancel_token( string $ref ): string {
		return substr( hash_hmac( 'sha256', 'cancel|' . $ref, wp_salt( 'auth' ) ), 0, 24 );
	}

	/**
	 * Place a held plan (booking row plus one session row per date) and create the Stripe Checkout Session.
	 *
	 * @param array $d start_date (Toronto Y-m-d), slot_time (Toronto H:i), name, email, phone, tz, page_url.
	 * @return array|\WP_Error [ 'checkout_url' => string, 'ref' => string ]
	 */
	public static function place( array $d ) {
		global $wpdb;

		$amount = Settings::price_minor();
		if ( $amount <= 0 || ! Stripe_Client::configured() ) {
			Log::error( 'Booking attempted but the plan price is zero or the Stripe secret key is missing or not a valid ' . Stripe_Client::mode() . '-mode key.' );
			return new \WP_Error( 'fwh_sb_unavailable', __( 'Booking is temporarily unavailable. Please try again later.', 'fwh-speaking-booking' ), array( 'status' => 424 ) );
		}

		// Stop one person from tying up many plans with unpaid holds.
		$t_b  = self::t();
		$live = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t_b} WHERE student_email = %s AND status = 'held' AND hold_expires_utc > %s", $d['email'], Time::now_utc() ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( $live >= self::MAX_LIVE_HOLDS ) {
			return new \WP_Error( 'fwh_sb_too_many', __( 'You already have bookings waiting for payment. Please complete or cancel them first, or try again in a few minutes.', 'fwh-speaking-booking' ), array( 'status' => 429 ) );
		}

		$taken = new \WP_Error( 'fwh_sb_taken', __( 'That time was just taken, please pick another', 'fwh-speaking-booking' ), array( 'status' => 409 ) );
		$free  = Plan::eligible_trainers( $d['start_date'], $d['slot_time'] );
		if ( ! $free ) {
			return $taken;
		}
		$sessions = Plan::preview( $d['start_date'], $d['slot_time'] );
		if ( ! $sessions ) {
			return $taken;
		}
		$count    = count( $sessions );
		$first    = $sessions[0];
		$last     = $sessions[ $count - 1 ];
		$plan_end = ( new \DateTimeImmutable( $first['date'], Time::utc() ) )->modify( '+' . ( Settings::plan_days() - 1 ) . ' days' )->format( 'Y-m-d' );
		$now      = Time::now_utc();
		$expires  = ( new \DateTimeImmutable( $now, Time::utc() ) )->modify( '+' . Settings::hold_minutes() . ' minutes' )->format( Time::FORMAT );
		$currency = strtolower( (string) Settings::get( 'currency' ) );

		$booking_id = 0;
		foreach ( Plan::order_trainers( $free, $first['start_utc'], $last['start_utc'] ) as $tid ) {
			$lock = 'fwh_sb_trainer_' . $tid;
			if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock ) ) ) {
				continue;
			}
			try {
				// Re-check every session date for this trainer now that we hold the lock.
				if ( in_array( $tid, Plan::eligible_trainers( $d['start_date'], $d['slot_time'], array( 'trainer_id' => $tid ) ), true ) ) {
					$wpdb->query( 'START TRANSACTION' );
					$ok = $wpdb->insert(
						self::t(),
						array(
							'ref'              => 'TMP' . wp_generate_password( 14, false ),
							'trainer_id'       => $tid,
							'start_utc'        => $first['start_utc'],
							'end_utc'          => $last['end_utc'],
							'status'           => 'held',
							'hold_expires_utc' => $expires,
							'student_name'     => $d['name'],
							'student_email'    => $d['email'],
							'student_phone'    => $d['phone'],
							'student_tz'       => $d['tz'],
							'amount'           => $amount,
							'currency'         => $currency,
							'plan_start_date'  => $first['date'],
							'plan_end_date'    => $plan_end,
							'slot_time'        => $d['slot_time'] . ':00',
							'sessions_count'   => $count,
							'created_utc'      => $now,
							'updated_utc'      => $now,
						)
					);
					$id = $ok ? (int) $wpdb->insert_id : 0;
					foreach ( $sessions as $se ) {
						if ( ! $id ) {
							break;
						}
						$ok = $wpdb->insert(
							self::st(),
							array(
								'booking_id' => $id,
								'trainer_id' => $tid,
								'start_utc'  => $se['start_utc'],
								'end_utc'    => $se['end_utc'],
								'status'     => 'held',
								'seq'        => $se['seq'],
							)
						);
						if ( ! $ok ) {
							$id = 0;
						}
					}
					if ( $id ) {
						$wpdb->query( 'COMMIT' );
						$booking_id = $id;
					} else {
						$wpdb->query( 'ROLLBACK' );
						Log::error( 'Could not store the plan sessions: ' . $wpdb->last_error );
					}
				}
			} finally {
				$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
			}
			if ( $booking_id ) {
				break;
			}
		}
		if ( ! $booking_id ) {
			return $taken;
		}

		$ref = sprintf( 'FWH-%06d', $booking_id );
		self::update( $booking_id, array( 'ref' => $ref ) );

		$sep     = false === strpos( $d['page_url'], '?' ) ? '?' : '&';
		$success = $d['page_url'] . $sep . 'fwh_sb_return=success&ref=' . rawurlencode( $ref ) . '&session_id={CHECKOUT_SESSION_ID}';
		$cancel  = $d['page_url'] . $sep . 'fwh_sb_return=cancel&ref=' . rawurlencode( $ref ) . '&tok=' . self::cancel_token( $ref );
		$product = sprintf( '%s, %s to %s (%d sessions)', (string) Settings::get( 'plan_name' ), Time::pretty_date( $first['date'] ), Time::pretty_date( $plan_end ), $count );

		$session = Stripe_Client::create_session(
			array(
				'mode'                 => 'payment',
				'payment_method_types' => array( 'card' ),
				'line_items'           => array(
					array(
						'quantity'   => 1,
						'price_data' => array(
							'currency'     => $currency,
							'unit_amount'  => $amount,
							'product_data' => array( 'name' => $product ),
						),
					),
				),
				'customer_email'       => $d['email'],
				'client_reference_id'  => $ref,
				'metadata'             => array( 'booking_id' => (string) $booking_id, 'ref' => $ref ),
				'expires_at'           => time() + self::CHECKOUT_SECONDS,
				'success_url'          => $success,
				'cancel_url'           => $cancel,
			),
			$ref
		);
		if ( is_wp_error( $session ) || empty( $session['id'] ) || empty( $session['url'] ) ) {
			self::expire_held( $booking_id ); // Free every session at once.
			return new \WP_Error( 'fwh_sb_payment', __( 'We could not start the payment. Please try again.', 'fwh-speaking-booking' ), array( 'status' => 424 ) );
		}
		self::update( $booking_id, array( 'stripe_session_id' => (string) $session['id'] ) );

		return array(
			'checkout_url' => (string) $session['url'],
			'ref'          => $ref,
		);
	}

	/** Release an unpaid plan: the booking and all its held sessions expire together. */
	public static function expire_held( int $id ): bool {
		global $wpdb;
		$wpdb->query( 'START TRANSACTION' );
		$rows = (int) $wpdb->query( $wpdb->prepare( 'UPDATE ' . self::t() . " SET status = 'expired', updated_utc = %s WHERE id = %d AND status = 'held'", Time::now_utc(), $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( 1 === $rows ) {
			$wpdb->query( $wpdb->prepare( 'UPDATE ' . self::st() . " SET status = 'expired' WHERE booking_id = %d AND status = 'held'", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		$wpdb->query( 'COMMIT' );
		return 1 === $rows;
	}

	/**
	 * Mark a plan paid and every one of its sessions booked, in one transaction. Idempotent: fires
	 * fwh_sb_booking_paid at most once.
	 *
	 * @return string paid | already | paid_late | conflict | missing
	 */
	public static function mark_paid( int $id, string $payment_intent ): string {
		global $wpdb;
		$b = self::get( $id );
		if ( ! $b ) {
			return 'missing';
		}
		if ( 'paid' === $b->status ) {
			return 'already';
		}
		$t   = self::t();
		$st  = self::st();
		$now = Time::now_utc();

		// Normal path: still held and the hold has not lapsed (so nobody else could have taken a session).
		$wpdb->query( 'START TRANSACTION' );
		$rows = (int) $wpdb->query( $wpdb->prepare( "UPDATE {$t} SET status = 'paid', stripe_payment_intent = %s, updated_utc = %s WHERE id = %d AND status = 'held' AND hold_expires_utc > %s", $payment_intent, $now, $id, $now ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( 1 === $rows ) {
			$wpdb->query( $wpdb->prepare( "UPDATE {$st} SET status = 'booked' WHERE booking_id = %d AND status = 'held'", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		$wpdb->query( 'COMMIT' );
		if ( 1 === $rows ) {
			do_action( 'fwh_sb_booking_paid', $id );
			return 'paid';
		}

		$b = self::get( $id );
		if ( 'paid' === $b->status ) {
			return 'already';
		}

		// Late path: hold lapsed or plan expired/cancelled. Confirm only if every session is still free for the trainer.
		$lock = 'fwh_sb_trainer_' . (int) $b->trainer_id;
		$wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock ) );
		$rows = 0;
		$free = false;
		try {
			$free = $b->start_utc > $now && Plan::booking_sessions_free( $b );
			if ( $free ) {
				$wpdb->query( 'START TRANSACTION' );
				$rows = (int) $wpdb->query( $wpdb->prepare( "UPDATE {$t} SET status = 'paid', stripe_payment_intent = %s, updated_utc = %s WHERE id = %d AND status IN ('held','expired','cancelled')", $payment_intent, $now, $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				if ( 1 === $rows ) {
					$wpdb->query( $wpdb->prepare( "UPDATE {$st} SET status = 'booked' WHERE booking_id = %d AND status IN ('held','expired','cancelled')", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				}
				$wpdb->query( 'COMMIT' );
			}
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
		if ( $free && 1 === $rows ) {
			do_action( 'fwh_sb_booking_paid', $id );
			return 'paid_late';
		}

		self::update( $id, array( 'stripe_payment_intent' => $payment_intent ) );
		Log::error( 'Paid plan ' . $b->ref . ' could not be confirmed: its sessions are no longer all free.' );
		Notify::coordinator(
			'Refund needed for ' . $b->ref,
			"A payment arrived for plan {$b->ref} but its sessions are no longer all available.\n\nStudent: {$b->student_name} <{$b->student_email}>\nPayment intent: {$payment_intent}\n\nPlease refund this payment in the Stripe dashboard."
		);
		return 'conflict';
	}

	/** Does a Stripe Checkout Session match the booking's amount, currency and reference? */
	public static function session_matches( object $b, array $session ): bool {
		return isset( $session['client_reference_id'], $session['amount_total'], $session['currency'] )
			&& $session['client_reference_id'] === $b->ref
			&& (int) $session['amount_total'] === (int) $b->amount
			&& strtolower( (string) $session['currency'] ) === strtolower( $b->currency );
	}

	/**
	 * Confirm a Stripe-reported paid session against the booking and mark it paid.
	 */
	public static function apply_paid_session( array $session ): string {
		$ref = isset( $session['client_reference_id'] ) ? (string) $session['client_reference_id'] : '';
		$b   = '' !== $ref ? self::get_by_ref( $ref ) : null;
		if ( ! $b ) {
			Log::error( 'Paid session for unknown booking reference.' );
			return 'missing';
		}
		if ( empty( $b->stripe_session_id ) || ( $session['id'] ?? '' ) !== $b->stripe_session_id || ! self::session_matches( $b, $session ) ) {
			Log::error( 'Paid session does not match booking ' . $b->ref . ' (session, amount or currency).' );
			Notify::coordinator( 'Payment mismatch for ' . $b->ref, "A paid Checkout Session did not match booking {$b->ref} (session, amount or currency). Please check Stripe." );
			return 'mismatch';
		}
		$pi = isset( $session['payment_intent'] ) && is_string( $session['payment_intent'] ) ? $session['payment_intent'] : '';
		return self::mark_paid( (int) $b->id, $pi );
	}

	/**
	 * Ask Stripe for the session's real state and act on it.
	 *
	 * @return string paid | expired | pending | error
	 */
	public static function sync_with_stripe( object $b ): string {
		if ( 'paid' === $b->status ) {
			return 'paid';
		}
		if ( empty( $b->stripe_session_id ) ) {
			self::expire_held( (int) $b->id );
			return 'expired';
		}
		$session = Stripe_Client::retrieve_session( $b->stripe_session_id );
		if ( is_wp_error( $session ) ) {
			return 'error';
		}
		if ( 'paid' === ( $session['payment_status'] ?? '' ) ) {
			$res = self::apply_paid_session( $session );
			return in_array( $res, array( 'paid', 'already', 'paid_late' ), true ) ? 'paid' : 'error';
		}
		$lapsed = $b->hold_expires_utc && $b->hold_expires_utc <= Time::now_utc();
		if ( 'open' === ( $session['status'] ?? '' ) ) {
			if ( ! $lapsed ) {
				return 'pending';
			}
			Stripe_Client::expire_session( $b->stripe_session_id ); // Stop a late payment before releasing the slot.
		}
		self::expire_held( (int) $b->id );
		return 'expired';
	}

	/** Customer clicked "back" on the Stripe page: release the slot at once if it is unpaid. */
	public static function cancel_from_return( string $ref, string $token ): void {
		if ( ! hash_equals( self::cancel_token( $ref ), $token ) ) {
			return;
		}
		$b = self::get_by_ref( $ref );
		if ( ! $b || 'held' !== $b->status ) {
			return;
		}
		if ( ! empty( $b->stripe_session_id ) ) {
			$res = Stripe_Client::expire_session( $b->stripe_session_id );
			if ( is_wp_error( $res ) ) {
				// Could not expire (maybe already paid): trust Stripe's real state instead.
				self::sync_with_stripe( $b );
				return;
			}
		}
		self::expire_held( (int) $b->id );
	}

	/**
	 * Coordinator cancel of the whole plan: status cancelled, remaining sessions cancelled, the Google event
	 * deleted. Sends no emails.
	 *
	 * @return string cancelled | cancelled_event_failed | not_cancellable
	 */
	public static function cancel( int $id ): string {
		global $wpdb;
		$b = self::get( $id );
		if ( ! $b || ! in_array( $b->status, array( 'paid', 'held' ), true ) ) {
			return 'not_cancellable';
		}
		$t   = self::t();
		$now = Time::now_utc();
		$wpdb->query( 'START TRANSACTION' );
		$rows = (int) $wpdb->query( $wpdb->prepare( "UPDATE {$t} SET status = 'cancelled', updated_utc = %s WHERE id = %d AND status IN ('paid','held')", $now, $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( 1 === $rows ) {
			$wpdb->query( $wpdb->prepare( 'UPDATE ' . self::st() . " SET status = 'cancelled' WHERE booking_id = %d AND status IN ('held','booked') AND start_utc > %s", $id, $now ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		$wpdb->query( 'COMMIT' );
		if ( 1 !== $rows ) {
			return 'not_cancellable';
		}
		wp_clear_scheduled_hook( Meet_Service::RETRY_HOOK, array( $id ) );

		// A still-open Checkout Session must not be payable after cancellation.
		if ( 'held' === $b->status && ! empty( $b->stripe_session_id ) ) {
			Stripe_Client::expire_session( $b->stripe_session_id );
		}

		if ( ! empty( $b->google_event_id ) ) {
			// Delete the recurring event with the connection that created it.
			$conn = 'fallback' === $b->google_calendar_owner ? 0 : (int) $b->trainer_id;
			$res  = Google_Client::delete_event( $conn, $b->google_event_id );
			if ( is_wp_error( $res ) ) {
				$data = $res->get_error_data();
				$http = is_array( $data ) ? (int) ( $data['http'] ?? 0 ) : 0;
				if ( ! in_array( $http, array( 404, 410 ), true ) ) { // Already gone counts as deleted.
					Log::error( 'Could not delete calendar event for ' . $b->ref );
					return 'cancelled_event_failed';
				}
			}
		}
		return 'cancelled';
	}

	/**
	 * Coordinator cancel of ONE session of a paid plan. Its Google instance is deleted. Sends no emails.
	 *
	 * @return string cancelled | cancelled_event_failed | not_cancellable
	 */
	public static function cancel_session( int $session_id ): string {
		global $wpdb;
		$st = self::st();
		$s  = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$st} WHERE id = %d", $session_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $s || ! in_array( $s->status, array( 'held', 'booked' ), true ) ) {
			return 'not_cancellable';
		}
		$b = self::get( (int) $s->booking_id );
		if ( ! $b || ! in_array( $b->status, array( 'paid', 'held' ), true ) ) {
			return 'not_cancellable';
		}
		$rows = (int) $wpdb->query( $wpdb->prepare( "UPDATE {$st} SET status = 'cancelled' WHERE id = %d AND status IN ('held','booked')", $session_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( 1 !== $rows ) {
			return 'not_cancellable';
		}
		if ( ! empty( $b->google_event_id ) ) {
			$conn = 'fallback' === $b->google_calendar_owner ? 0 : (int) $b->trainer_id;
			if ( ! Google_Client::delete_instance_at( $conn, $b->google_event_id, $s->start_utc ) ) {
				Log::error( 'Could not delete the calendar instance of session ' . $s->seq . ' for ' . $b->ref );
				return 'cancelled_event_failed';
			}
		}
		return 'cancelled';
	}

	/** Cron: settle held plans whose hold lapsed. */
	public static function sweep_holds(): void {
		global $wpdb;
		$t    = self::t();
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE status = 'held' AND hold_expires_utc <= %s ORDER BY id LIMIT 50", Time::now_utc() ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		foreach ( $rows as $b ) {
			$result = self::sync_with_stripe( $b );
			if ( 'error' === $result && $b->hold_expires_utc < gmdate( Time::FORMAT, time() - DAY_IN_SECONDS ) ) {
				self::expire_held( (int) $b->id ); // Stripe unreachable for a day: do not hold the sessions forever.
			}
		}
	}

	/** Sessions of a plan, in order. */
	public static function sessions_of( int $booking_id ): array {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::st() . ' WHERE booking_id = %d ORDER BY seq', $booking_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}
}
