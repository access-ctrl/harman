<?php
/**
 * Monthly Speaking Plan: session dates and trainer eligibility.
 *
 * A plan starts on a Toronto date D at a Toronto local time T and runs on every Monday to Saturday
 * until D + plan_days - 1. A date is skipped when an admin global block (trainer_id NULL) covers that
 * session. A trainer is eligible only if EVERY session fits their hours, their own blocks and their
 * other booked or held sessions. Each session's Toronto local time is converted to UTC on its own date,
 * so daylight saving is handled.
 *
 * The context is loaded with a handful of queries and everything else is computed in memory.
 *
 * @package FWH\SpeakingBooking
 */

namespace FWH\SpeakingBooking;

defined( 'ABSPATH' ) || exit;

class Plan {

	/**
	 * Load everything needed to evaluate start dates $from..$to (Toronto Y-m-d, inclusive).
	 *
	 * Options: trainer_id (limit to one trainer, even if inactive), ignore_limits (skip booking window and
	 * minimum notice), exclude_booking (ignore that booking's own sessions).
	 */
	public static function context( string $from, string $to, array $opts = array() ): array {
		global $wpdb;
		$utc      = Time::utc();
		$days     = Settings::plan_days();
		$duration = max( 1, (int) Settings::get( 'duration' ) );
		$gap      = max( 0, (int) Settings::get( 'gap_minutes' ) );
		$now      = new \DateTimeImmutable( 'now', $utc );
		$today    = $now->setTimezone( Time::toronto() )->format( 'Y-m-d' );
		$window   = (int) Settings::get( 'booking_window_days' );

		$ctx = array(
			'duration'    => $duration,
			'gap'         => $gap,
			'days'        => $days,
			'from'        => $from,
			'to'          => $to,
			'limits'      => empty( $opts['ignore_limits'] ),
			'today'       => $today,
			'last'        => ( new \DateTimeImmutable( $today, $utc ) )->modify( "+{$window} days" )->format( 'Y-m-d' ),
			'earliest'    => $now->modify( '+' . (int) Settings::get( 'min_notice_hours' ) . ' hours' )->format( Time::FORMAT ),
			'ids'         => array(),
			'hours'       => array(),
			'global'      => array(),
			'blocks'      => array(),
			'sessions'    => array(),
			'memo'        => array(),
			'when'        => array(),
		);
		if ( ! Time::valid_date( $from ) || ! Time::valid_date( $to ) || $to < $from ) {
			return $ctx;
		}

		$tt = Schema::table( 'trainers' );
		if ( ! empty( $opts['trainer_id'] ) ) {
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$tt} WHERE id = %d", (int) $opts['trainer_id'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		} else {
			$ids = $wpdb->get_col( "SELECT id FROM {$tt} WHERE active = 1" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		$ids = array_map( 'intval', $ids );
		if ( ! $ids ) {
			return $ctx;
		}
		$ctx['ids'] = $ids;
		$in         = implode( ',', array_fill( 0, count( $ids ), '%d' ) );

		$th   = Schema::table( 'trainer_hours' );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT trainer_id, weekday, start_time, end_time FROM {$th} WHERE trainer_id IN ({$in}) ORDER BY start_time", $ids ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		foreach ( $rows as $r ) {
			$ctx['hours'][ (int) $r->trainer_id ][ (int) $r->weekday ][] = array( self::minutes( $r->start_time ), self::minutes( $r->end_time ) );
		}

		// Span of all session dates: first start date .. last start date + plan_days - 1.
		$last_session = ( new \DateTimeImmutable( $to, $utc ) )->modify( '+' . ( $days - 1 ) . ' days' )->format( 'Y-m-d' );
		$span_start   = Time::toronto_to_utc( $from, '00:00' );
		$span_end     = Time::toronto_to_utc( ( new \DateTimeImmutable( $last_session, $utc ) )->modify( '+1 day' )->format( 'Y-m-d' ), '00:00' );
		$pad_start    = ( new \DateTimeImmutable( $span_start, $utc ) )->modify( "-{$gap} minutes" )->format( Time::FORMAT );
		$pad_end      = ( new \DateTimeImmutable( $span_end, $utc ) )->modify( "+{$gap} minutes" )->format( Time::FORMAT );

		$bt     = Schema::table( 'blocks' );
		$blocks = $wpdb->get_results( $wpdb->prepare( "SELECT trainer_id, start_utc, end_utc FROM {$bt} WHERE start_utc < %s AND end_utc > %s AND (trainer_id IS NULL OR trainer_id IN ({$in}))", array_merge( array( $span_end, $span_start ), $ids ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		foreach ( $blocks as $b ) {
			if ( null === $b->trainer_id ) {
				$ctx['global'][] = array( $b->start_utc, $b->end_utc );
			} else {
				$ctx['blocks'][ (int) $b->trainer_id ][] = array( $b->start_utc, $b->end_utc );
			}
		}

		$st      = Schema::table( 'sessions' );
		$bk      = Schema::table( 'bookings' );
		$exclude = (int) ( $opts['exclude_booking'] ?? 0 );
		$args    = array_merge( array( $pad_end, $pad_start ), $ids, array( $now->format( Time::FORMAT ), $exclude ) );
		$rows    = $wpdb->get_results( $wpdb->prepare( "SELECT s.trainer_id, s.start_utc, s.end_utc FROM {$st} s JOIN {$bk} b ON b.id = s.booking_id WHERE s.start_utc < %s AND s.end_utc > %s AND s.trainer_id IN ({$in}) AND (s.status = 'booked' OR (s.status = 'held' AND b.status = 'held' AND b.hold_expires_utc > %s)) AND s.booking_id <> %d", $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		foreach ( $rows as $r ) {
			$ctx['sessions'][ (int) $r->trainer_id ][ substr( $r->start_utc, 0, 10 ) ][] = array( $r->start_utc, $r->end_utc );
		}
		return $ctx;
	}

	private static function minutes( string $time ): int {
		return (int) substr( $time, 0, 2 ) * 60 + (int) substr( $time, 3, 2 );
	}

	/** Session start and end (UTC) for a Toronto date and time, memoised. */
	private static function when( array &$ctx, string $date, string $time ): array {
		$k = $date . '|' . $time;
		if ( ! isset( $ctx['when'][ $k ] ) ) {
			$s = Time::toronto_to_utc( $date, $time );
			$e = $s ? ( new \DateTimeImmutable( $s, Time::utc() ) )->modify( '+' . $ctx['duration'] . ' minutes' )->format( Time::FORMAT ) : null;
			$ctx['when'][ $k ] = array( $s, $e );
		}
		return $ctx['when'][ $k ];
	}

	private static function global_blocked( array $ctx, string $s, string $e ): bool {
		foreach ( $ctx['global'] as $b ) {
			if ( $b[0] < $e && $b[1] > $s ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Session dates of a plan starting on $start at $time: [ [ 'seq' => n, 'date' => Y-m-d, 'start_utc' => ..., 'end_utc' => ... ], ... ].
	 * Sundays and dates covered by a global block are left out.
	 */
	public static function sessions( array &$ctx, string $start, string $time ): array {
		$out = array();
		$utc = Time::utc();
		for ( $i = 0; $i < $ctx['days']; $i++ ) {
			$date = ( new \DateTimeImmutable( $start, $utc ) )->modify( "+{$i} days" )->format( 'Y-m-d' );
			if ( 7 === (int) ( new \DateTimeImmutable( $date, $utc ) )->format( 'N' ) ) {
				continue;
			}
			list( $s, $e ) = self::when( $ctx, $date, $time );
			if ( ! $s || self::global_blocked( $ctx, $s, $e ) ) {
				continue;
			}
			$out[] = array( 'seq' => count( $out ) + 1, 'date' => $date, 'start_utc' => $s, 'end_utc' => $e );
		}
		return $out;
	}

	/** Why a trainer cannot take one session, or '' when the session fits. */
	private static function session_problem( array &$ctx, int $tid, array $se ): string {
		$k = $tid . '|' . $se['date'] . '|' . $se['start_utc'];
		if ( isset( $ctx['memo'][ $k ] ) ) {
			return $ctx['memo'][ $k ];
		}
		$problem = '';
		$weekday = (int) ( new \DateTimeImmutable( $se['date'], Time::utc() ) )->format( 'N' );
		$tmin    = self::minutes( Time::utc_to_toronto( $se['start_utc'], 'H:i' ) );
		$fits    = false;
		foreach ( $ctx['hours'][ $tid ][ $weekday ] ?? array() as $r ) {
			if ( $r[0] <= $tmin && $tmin + $ctx['duration'] <= $r[1] ) {
				$fits = true;
				break;
			}
		}
		if ( ! $fits ) {
			$problem = 'outside the trainer\'s working hours';
		}
		if ( '' === $problem ) {
			foreach ( $ctx['blocks'][ $tid ] ?? array() as $b ) {
				if ( $b[0] < $se['end_utc'] && $b[1] > $se['start_utc'] ) {
					$problem = 'inside one of the trainer\'s own blocks (day off)';
					break;
				}
			}
		}
		if ( '' === $problem ) {
			$gap   = $ctx['gap'];
			$s_gap = ( new \DateTimeImmutable( $se['start_utc'], Time::utc() ) )->modify( "-{$gap} minutes" )->format( Time::FORMAT );
			$e_gap = ( new \DateTimeImmutable( $se['end_utc'], Time::utc() ) )->modify( "+{$gap} minutes" )->format( Time::FORMAT );
			foreach ( array( substr( $s_gap, 0, 10 ), substr( $se['start_utc'], 0, 10 ), substr( $e_gap, 0, 10 ) ) as $day ) {
				foreach ( $ctx['sessions'][ $tid ][ $day ] ?? array() as $x ) {
					if ( $x[0] < $e_gap && $x[1] > $s_gap ) {
						$problem = 'overlapping another booked or held session';
						break 2;
					}
				}
			}
		}
		$ctx['memo'][ $k ] = $problem;
		return $problem;
	}

	/**
	 * Check one trainer for a plan.
	 *
	 * @return array{ok: bool, sessions: array, fail_date: string, reason: string}
	 */
	public static function check( array &$ctx, int $tid, string $start, string $time ): array {
		$sessions = self::sessions( $ctx, $start, $time );
		if ( ! $sessions ) {
			return array( 'ok' => false, 'sessions' => array(), 'fail_date' => $start, 'reason' => 'no session dates (every date is skipped)' );
		}
		foreach ( $sessions as $se ) {
			$problem = self::session_problem( $ctx, $tid, $se );
			if ( '' !== $problem ) {
				return array( 'ok' => false, 'sessions' => $sessions, 'fail_date' => $se['date'], 'reason' => $problem );
			}
		}
		return array( 'ok' => true, 'sessions' => $sessions, 'fail_date' => '', 'reason' => '' );
	}

	/**
	 * Problem for every session of a plan, for diagnostics: seq => reason ('' when the session fits).
	 *
	 * @return array<int, string>
	 */
	public static function problems( array &$ctx, int $tid, array $sessions ): array {
		$out = array();
		foreach ( $sessions as $se ) {
			$out[ $se['seq'] ] = self::session_problem( $ctx, $tid, $se );
		}
		return $out;
	}

	/** Is this a start date a student may pick (not a Sunday, inside the window, first session not skipped or too soon)? */
	private static function start_allowed( array &$ctx, string $date, string $time = '' ): bool {
		if ( 7 === (int) ( new \DateTimeImmutable( $date, Time::utc() ) )->format( 'N' ) ) {
			return false;
		}
		if ( $ctx['limits'] && ( $date < $ctx['today'] || $date > $ctx['last'] ) ) {
			return false;
		}
		if ( '' !== $time ) {
			list( $s, $e ) = self::when( $ctx, $date, $time );
			if ( ! $s || self::global_blocked( $ctx, $s, $e ) || ( $ctx['limits'] && $s < $ctx['earliest'] ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Candidate times (Toronto H:i) a trainer works on a start date, every duration + gap minutes inside each range.
	 *
	 * @return string[]
	 */
	private static function candidate_times( array $ctx, int $tid, string $date ): array {
		$weekday = (int) ( new \DateTimeImmutable( $date, Time::utc() ) )->format( 'N' );
		$step    = $ctx['duration'] + $ctx['gap'];
		$out     = array();
		foreach ( $ctx['hours'][ $tid ][ $weekday ] ?? array() as $r ) {
			for ( $m = $r[0]; $m + $ctx['duration'] <= $r[1]; $m += $step ) {
				$out[] = sprintf( '%02d:%02d', intdiv( $m, 60 ), $m % 60 );
			}
		}
		return $out;
	}

	/**
	 * Offered start dates and times for start dates $from..$to.
	 *
	 * @return array<string, array<string, int[]>> Toronto start date => [ 'HH:MM' => eligible trainer ids ].
	 */
	public static function availability( string $from, string $to, array $opts = array() ): array {
		$ctx = self::context( $from, $to, $opts );
		$out = array();
		if ( ! $ctx['ids'] ) {
			return $out;
		}
		$utc  = Time::utc();
		$date = $from;
		while ( $date <= $to ) {
			$cur  = $date;
			$date = ( new \DateTimeImmutable( $cur, $utc ) )->modify( '+1 day' )->format( 'Y-m-d' );
			if ( ! self::start_allowed( $ctx, $cur ) ) {
				continue;
			}
			foreach ( $ctx['ids'] as $tid ) {
				foreach ( self::candidate_times( $ctx, $tid, $cur ) as $time ) {
					if ( isset( $out[ $cur ][ $time ] ) && in_array( $tid, $out[ $cur ][ $time ], true ) ) {
						continue;
					}
					if ( ! self::start_allowed( $ctx, $cur, $time ) ) {
						continue;
					}
					if ( self::check( $ctx, $tid, $cur, $time )['ok'] ) {
						$out[ $cur ][ $time ][] = $tid;
					}
				}
			}
			if ( ! empty( $out[ $cur ] ) ) {
				ksort( $out[ $cur ] );
			}
		}
		return $out;
	}

	/**
	 * Trainers eligible right now for one start date and time, with fresh data (used under the booking lock).
	 *
	 * @return int[]
	 */
	public static function eligible_trainers( string $start, string $time, array $opts = array() ): array {
		if ( ! Time::valid_date( $start ) || ! Time::valid_time( $time ) ) {
			return array();
		}
		$ctx = self::context( $start, $start, $opts );
		if ( ! $ctx['ids'] || ! self::start_allowed( $ctx, $start, $time ) ) {
			return array();
		}
		$ok = array();
		foreach ( $ctx['ids'] as $tid ) {
			if ( in_array( $time, self::candidate_times( $ctx, $tid, $start ), true ) && self::check( $ctx, $tid, $start, $time )['ok'] ) {
				$ok[] = $tid;
			}
		}
		return $ok;
	}

	/** Session list (no trainer) for a start date and time, for the public summary. */
	public static function preview( string $start, string $time ): array {
		$ctx = self::context( $start, $start );
		if ( ! self::start_allowed( $ctx, $start, $time ) ) {
			return array();
		}
		return self::sessions( $ctx, $start, $time );
	}

	/**
	 * Candidate trainers for a booking, fewest live sessions inside the plan window first, then lowest id.
	 *
	 * @param int[] $ids
	 * @return int[]
	 */
	public static function order_trainers( array $ids, string $first_utc, string $last_utc ): array {
		global $wpdb;
		if ( count( $ids ) < 2 ) {
			return $ids;
		}
		$in   = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$st   = Schema::table( 'sessions' );
		$bk   = Schema::table( 'bookings' );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT s.trainer_id, COUNT(*) AS n FROM {$st} s JOIN {$bk} b ON b.id = s.booking_id WHERE s.trainer_id IN ({$in}) AND s.start_utc >= %s AND s.start_utc <= %s AND (s.status = 'booked' OR (s.status = 'held' AND b.status = 'held' AND b.hold_expires_utc > %s)) GROUP BY s.trainer_id", array_merge( $ids, array( $first_utc, $last_utc, Time::now_utc() ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$counts = array_fill_keys( $ids, 0 );
		foreach ( $rows as $r ) {
			$counts[ (int) $r->trainer_id ] = (int) $r->n;
		}
		usort( $ids, static fn( $a, $b ) => array( $counts[ $a ], $a ) <=> array( $counts[ $b ], $b ) );
		return $ids;
	}

	/**
	 * Are the stored sessions of a booking still free for its trainer (own blocks, other trainers' sessions ignored)?
	 * Used when a payment arrives after the hold lapsed.
	 */
	public static function booking_sessions_free( object $booking ): bool {
		global $wpdb;
		$st   = Schema::table( 'sessions' );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT start_utc, end_utc FROM {$st} WHERE booking_id = %d ORDER BY seq", (int) $booking->id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $rows ) {
			return false;
		}
		$from = Time::utc_to_toronto( $rows[0]->start_utc, 'Y-m-d' );
		$to   = Time::utc_to_toronto( $rows[ count( $rows ) - 1 ]->start_utc, 'Y-m-d' );
		$ctx  = self::context( $from, $from, array( 'trainer_id' => (int) $booking->trainer_id, 'ignore_limits' => true, 'exclude_booking' => (int) $booking->id ) );
		if ( ! $ctx['ids'] ) {
			return false;
		}
		// The loaded span covers a whole plan after $from, which is the same window as this booking.
		$now = Time::now_utc();
		foreach ( $rows as $r ) {
			if ( $r->start_utc <= $now ) {
				continue; // A session already in the past is not rechecked.
			}
			$se = array( 'date' => Time::utc_to_toronto( $r->start_utc, 'Y-m-d' ), 'start_utc' => $r->start_utc, 'end_utc' => $r->end_utc );
			if ( '' !== self::session_problem( $ctx, (int) $booking->trainer_id, $se ) ) {
				return false;
			}
		}
		return true;
	}
}
