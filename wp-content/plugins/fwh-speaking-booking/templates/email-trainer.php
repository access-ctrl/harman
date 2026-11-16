<?php
/**
 * Trainer notification email for a Monthly Speaking Plan (coordinator in CC).
 *
 * @var object $b            Booking row (the plan).
 * @var string $plan_name    Plan name.
 * @var string $start        Start date.
 * @var string $end          End date.
 * @var int    $count        Number of sessions.
 * @var array  $rows         [ [ seq, date, time ], ... ] in Toronto time.
 * @var bool   $show_contact Show the student's email and phone.
 */

defined( 'ABSPATH' ) || exit;
?>
<!doctype html>
<html><body style="margin:0;padding:24px;background:#f5f5f5;font-family:Arial,Helvetica,sans-serif;color:#1a1a1a;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:600px;margin:0 auto;background:#fff;border-radius:8px;padding:24px;">
<tr><td>
<h1 style="font-size:20px;margin:0 0 16px;">New speaking plan booked</h1>
<p>Student: <?php echo esc_html( $b->student_name ); ?>
<?php if ( ! empty( $show_contact ) ) : ?><br>Email: <?php echo esc_html( $b->student_email ); ?><br>Phone: <?php echo esc_html( $b->student_phone ); ?><?php endif; ?></p>
<p><strong>Plan:</strong> <?php echo esc_html( $plan_name ); ?><br><strong>Start:</strong> <?php echo esc_html( $start ); ?><br><strong>End:</strong> <?php echo esc_html( $end ); ?><br><strong>Sessions:</strong> <?php echo esc_html( (string) $count ); ?></p>
<p style="margin:24px 0;"><a href="<?php echo esc_url( $b->meet_link ); ?>" style="background:#1a1a1a;color:#fff;text-decoration:none;padding:12px 24px;border-radius:6px;display:inline-block;">Open the Meet link</a></p>
<p style="font-size:14px;margin:0 0 8px;">One recurring event with one Meet link was added to your calendar. Times are Toronto time.</p>
<table role="presentation" width="100%" cellpadding="6" cellspacing="0" style="border-collapse:collapse;font-size:14px;margin:8px 0 16px;">
<tr style="background:#f0e9f5;text-align:left;"><th>#</th><th>Date</th><th>Time</th></tr>
<?php foreach ( $rows as $r ) : ?>
<tr style="border-bottom:1px solid #eee;"><td><?php echo esc_html( (string) $r['seq'] ); ?></td><td><?php echo esc_html( $r['date'] ); ?></td><td><?php echo esc_html( $r['time'] ); ?></td></tr>
<?php endforeach; ?>
</table>
<p style="font-size:14px;">Please join from your own Google account so you are the host and can admit the student.</p>
<p style="font-size:14px;">Booking reference: <strong><?php echo esc_html( $b->ref ); ?></strong></p>
</td></tr></table>
</body></html>
