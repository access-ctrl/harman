<?php
/**
 * Access to a test for a student. This is the one place that grants or removes it, so a future test area
 * (or a payment flow) can call the same functions. Access is stored on the user and announced with hooks.
 *
 * @package FWH\SpeakingBooking
 */

namespace FWH\SpeakingBooking;

defined( 'ABSPATH' ) || exit;

class Test_Access {

	public const META  = 'fwh_sb_test_access';
	public const ROLE  = 'fwh_sb_student';
	/** Set on a student account created by an assignment; cleared when the student sets their own password. */
	public const NEEDS_PASSWORD = 'fwh_sb_needs_password';

	public static function init(): void {
		add_action( 'after_password_reset', array( self::class, 'password_set' ) );
		add_action( 'profile_update', static function ( $user_id, $old, $data ) {
			if ( isset( $data['user_pass'] ) && $data['user_pass'] !== ( $old->user_pass ?? '' ) ) {
				delete_user_meta( (int) $user_id, self::NEEDS_PASSWORD );
			}
		}, 10, 3 );
	}

	public static function password_set( $user ): void {
		if ( $user instanceof \WP_User ) {
			delete_user_meta( $user->ID, self::NEEDS_PASSWORD );
		}
	}

	/** @return string[] Test keys the user may open. */
	public static function keys( int $user_id ): array {
		$v = get_user_meta( $user_id, self::META, true );
		return is_array( $v ) ? array_values( array_unique( array_map( 'strval', $v ) ) ) : array();
	}

	public static function has( int $user_id, string $test_key ): bool {
		return in_array( $test_key, self::keys( $user_id ), true );
	}

	/** Give the student access to a test. Safe to call twice. */
	public static function grant( int $user_id, string $test_key, int $assignment_id = 0 ): void {
		$keys = self::keys( $user_id );
		if ( ! in_array( $test_key, $keys, true ) ) {
			$keys[] = $test_key;
			update_user_meta( $user_id, self::META, $keys );
		}
		do_action( 'fwh_sb_test_access_granted', $user_id, $test_key, $assignment_id );
	}

	public static function revoke( int $user_id, string $test_key, int $assignment_id = 0 ): void {
		$keys = array_values( array_diff( self::keys( $user_id ), array( $test_key ) ) );
		if ( $keys ) {
			update_user_meta( $user_id, self::META, $keys );
		} else {
			delete_user_meta( $user_id, self::META );
		}
		do_action( 'fwh_sb_test_access_revoked', $user_id, $test_key, $assignment_id );
	}
}
