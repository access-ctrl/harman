<?php
/**
 * Email to a student who has been assigned a test by an administrator.
 *
 * @var string $name    Student name.
 * @var string $test    Test name.
 * @var string $when    Date, e.g. "Monday, 7 December 2026".
 * @var string $time    Time, e.g. "2:00 PM".
 * @var string $zone    Time zone shown to the student.
 * @var string $trainer Trainer name.
 * @var string $login   Website login URL.
 * @var string $reset   Set-your-password URL (may be empty).
 * @var string $contact Contact email.
 */

defined( 'ABSPATH' ) || exit;
?>
<!doctype html>
<html><body style="margin:0;padding:24px;background:#f5f5f5;font-family:Arial,Helvetica,sans-serif;color:#1a1a1a;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:560px;margin:0 auto;background:#fff;border-radius:8px;padding:24px;">
<tr><td>
<h1 style="font-size:20px;margin:0 0 16px;">Your test is scheduled</h1>
<p>Hi <?php echo esc_html( $name ); ?>,</p>
<p>You have been given access to <strong><?php echo esc_html( $test ); ?></strong>.</p>
<p><strong>Date:</strong> <?php echo esc_html( $when ); ?><br><strong>Time:</strong> <?php echo esc_html( $time ); ?> (<?php echo esc_html( $zone ); ?>)<?php if ( '' !== $trainer ) : ?><br><strong>Trainer:</strong> <?php echo esc_html( $trainer ); ?><?php endif; ?></p>
<?php if ( '' !== $reset ) : ?>
<p style="margin:24px 0;"><a href="<?php echo esc_url( $reset ); ?>" style="background:#1a1a1a;color:#fff;text-decoration:none;padding:12px 24px;border-radius:6px;display:inline-block;">Set your password</a></p>
<?php endif; ?>
<?php if ( '' !== $reset ) : ?>
<p style="font-size:14px;">Then log in here: <a href="<?php echo esc_url( $login ); ?>"><?php echo esc_html( $login ); ?></a></p>
<?php else : ?>
<p style="font-size:14px;">Log in with your existing password here: <a href="<?php echo esc_url( $login ); ?>"><?php echo esc_html( $login ); ?></a>. If you have forgotten it, use "Lost your password?" on that page.</p>
<?php endif; ?>
<?php if ( '' !== $contact ) : ?>
<p style="font-size:14px;">Questions? Contact <a href="mailto:<?php echo esc_attr( $contact ); ?>"><?php echo esc_html( $contact ); ?></a>.</p>
<?php endif; ?>
</td></tr></table>
</body></html>
