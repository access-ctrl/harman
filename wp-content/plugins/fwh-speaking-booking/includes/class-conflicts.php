<?php
/**
 * Detects changes that would strand an existing paid booking.
 *
 * @package FWH\SpeakingBooking
 */

namespace FWH\SpeakingBooking;

defined( 'ABSPATH' ) || exit;

class Conflicts {

	/**
	 * Upcoming booked sessions of the trainer, each with its plan reference and student name.
	 *
	 * @return object[]
	 */
	private static function upcoming( int $trainer_id ): array {
		global $wpdb;
		$st = Schema::table( 'sessions' );
		$bk = Schema::table( 'bookings' );
		return $wpdb->get_results( $wpdb->prepare( "SELECT s.seq, s.start_utc, s.end_utc, b.ref, b.student_name, b.sessions_count FROM {$st} s JOIN {$bk} b ON b.id = s.booking_id WHERE s.trainer_id = %d AND s.status = 'booked' AND b.status = 'paid' AND s.end_utc > %s ORDER BY s.start_utc", $trainer_id, Time::now_utc() ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Booked sessions that would fall outside the proposed weekly hours.
	 *
	 * @param array $rows [ [weekday, 'HH:MM', 'HH:MM'], ... ]
	 * @return object[]
	 */
	public static function hours( int $trainer_id, array $rows ): array {
		$bad = array();
		foreach ( self::upcoming( $trainer_id ) as $b ) {
			$s   = ( new \DateTimeImmutable( $b->start_utc, Time::utc() ) )->setTimezone( Time::toronto() );
			$e   = ( new \DateTimeImmutable( $b->end_utc, Time::utc() ) )->setTimezone( Time::toronto() );
			$day = (int) $s->format( 'N' );
			$ok  = false;
			if ( $s->format( 'Y-m-d' ) === $e->format( 'Y-m-d' ) ) {
				foreach ( $rows as $r ) {
					if ( $r[0] === $day && $r[1] <= $s->format( 'H:i' ) && $e->format( 'H:i' ) <= $r[2] ) {
						$ok = true;
						break;
					}
				}
			}
			if ( ! $ok ) {
				$bad[] = $b;
			}
		}
		return $bad;
	}

	/** Booked sessions that overlap the proposed block. */
	public static function block( int $trainer_id, string $start_utc, string $end_utc ): array {
		return array_values( array_filter( self::upcoming( $trainer_id ), static fn( $b ) => $b->start_utc < $end_utc && $b->end_utc > $start_utc ) );
	}

	/** Human message naming the plan and the date of each conflicting session. */
	public static function message( array $sessions, string $what ): string {
		$names = array();
		foreach ( array_slice( $sessions, 0, 3 ) as $b ) {
			$names[] = sprintf( 'plan %s (%s), session %d of %d on %s', $b->ref, $b->student_name, (int) $b->seq, (int) $b->sessions_count, Time::utc_to_toronto( $b->start_utc, 'D j M Y, H:i' ) );
		}
		$more = count( $sessions ) > 3 ? sprintf( /* translators: %d: number */ __( ' and %d more sessions', 'fwh-speaking-booking' ), count( $sessions ) - 3 ) : '';
		return sprintf(
			/* translators: 1: what is being changed, 2: session list */
			__( 'Not saved: %1$s would conflict with a booked session: %2$s%3$s. Ask the coordinator to cancel that session first.', 'fwh-speaking-booking' ),
			$what,
			implode( '; ', $names ),
			$more
		);
	}
}
