<?php
/**
 * Trainer email for an assigned test (coordinator in CC).
 *
 * @var object $b            Booking row (kind "test").
 * @var string $date         Date, Toronto.
 * @var string $time         Time with zone name.
 * @var bool   $show_contact Show the student's email.
 */

defined( 'ABSPATH' ) || exit;
?>
<!doctype html>
<html><body style="margin:0;padding:24px;background:#f5f5f5;font-family:Arial,Helvetica,sans-serif;color:#1a1a1a;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:600px;margin:0 auto;background:#fff;border-radius:8px;padding:24px;">
<tr><td>
<h1 style="font-size:20px;margin:0 0 16px;">A speaking test was assigned to you</h1>
<p>Student: <?php echo esc_html( $b->student_name ); ?><?php if ( ! empty( $show_contact ) ) : ?><br>Email: <?php echo esc_html( $b->student_email ); ?><?php endif; ?></p>
<p><strong>Date:</strong> <?php echo esc_html( $date ); ?><br><strong>Time:</strong> <?php echo esc_html( $time ); ?></p>
<p style="margin:24px 0;"><a href="<?php echo esc_url( $b->meet_link ); ?>" style="background:#1a1a1a;color:#fff;text-decoration:none;padding:12px 24px;border-radius:6px;display:inline-block;">Open the Meet link</a></p>
<p style="font-size:14px;">An event was added to your calendar. Please join from your own Google account so you are the host and can admit the student.</p>
<p style="font-size:14px;">Reference: <strong><?php echo esc_html( $b->ref ); ?></strong></p>
</td></tr></table>
</body></html>
