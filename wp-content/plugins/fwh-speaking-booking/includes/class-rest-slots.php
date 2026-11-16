<?php
/**
 * Public, rate-limited slots route.
 *
 * @package FWH\SpeakingBooking
 */

namespace FWH\SpeakingBooking;

defined( 'ABSPATH' ) || exit;

class Rest_Slots {

	private const MAX_DAYS     = 31;
	private const RATE_LIMIT   = 120; // Requests per window.
	private const RATE_WINDOW  = 60;  // Seconds.

	public function init(): void {
		add_action( 'rest_api_init', array( $this, 'register' ) );
	}

	public function register(): void {
		$date = array(
			'validate_callback' => static fn( $v ) => is_string( $v ) && Time::valid_date( $v ),
		);
		register_rest_route(
			'fwh-sb/v1',
			'/plan-availability',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'handle' ),
				'permission_callback' => '__return_true', // Public by design: only start dates and times are returned, never trainers.
				'args'                => array(
					'from'  => $date,
					'to'    => $date,
					'start' => $date,
					'time'  => array( 'validate_callback' => static fn( $v ) => is_string( $v ) && Time::valid_time( $v ) ),
				),
			)
		);
	}

	private function no_store( \WP_REST_Response $r ): \WP_REST_Response {
		$r->header( 'Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0' );
		return $r;
	}

	public function handle( \WP_REST_Request $request ) {
		nocache_headers();

		if ( ! Rate_Limit::allow( 'slots', self::RATE_LIMIT, self::RATE_WINDOW ) ) {
			return new \WP_Error( 'fwh_sb_rate_limited', __( 'Too many requests. Please wait a moment.', 'fwh-speaking-booking' ), array( 'status' => 429 ) );
		}

		// Summary of one plan: the session dates for a start date and time.
		if ( $request['start'] && $request['time'] ) {
			$sessions = Plan::preview( (string) $request['start'], (string) $request['time'] );
			if ( ! $sessions ) {
				return new \WP_Error( 'fwh_sb_unavailable', __( 'That start date is not available.', 'fwh-speaking-booking' ), array( 'status' => 404 ) );
			}
			return $this->no_store(
				new \WP_REST_Response(
					array(
						'timezone' => 'America/Toronto',
						'start'    => $sessions[0]['date'],
						'end'      => ( new \DateTimeImmutable( $sessions[0]['date'], Time::utc() ) )->modify( '+' . ( Settings::plan_days() - 1 ) . ' days' )->format( 'Y-m-d' ),
						'count'    => count( $sessions ),
						'sessions' => array_map( static fn( $s ) => Time::iso( $s['start_utc'] ), $sessions ),
					)
				)
			);
		}

		$from = (string) $request['from'];
		$to   = (string) $request['to'];
		if ( '' === $from || '' === $to || $to < $from ) {
			return new \WP_Error( 'fwh_sb_bad_range', __( 'Invalid date range.', 'fwh-speaking-booking' ), array( 'status' => 400 ) );
		}
		$span = ( new \DateTimeImmutable( $from, Time::utc() ) )->diff( new \DateTimeImmutable( $to, Time::utc() ) )->days;
		if ( $span >= self::MAX_DAYS ) {
			return new \WP_Error( 'fwh_sb_range_too_large', __( 'Please request at most 31 days at a time.', 'fwh-speaking-booking' ), array( 'status' => 400 ) );
		}

		$days = array();
		foreach ( Plan::availability( $from, $to ) as $date => $times ) {
			foreach ( array_keys( $times ) as $t ) {
				$days[ $date ][] = array( 't' => $t, 'utc' => Time::iso( (string) Time::toronto_to_utc( $date, $t ) ) );
			}
		}
		return $this->no_store(
			new \WP_REST_Response(
				array(
					'timezone'  => 'America/Toronto',
					'plan_days' => Settings::plan_days(),
					'days'      => (object) $days,
				)
			)
		);
	}
}
