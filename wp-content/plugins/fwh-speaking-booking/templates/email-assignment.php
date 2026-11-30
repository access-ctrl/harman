<?php
/**
 * Student email for an assigned test: date, time (Toronto), trainer and the Google Meet link.
 *
 * @var object $b       Booking row (kind "test").
 * @var string $trainer Trainer name.
 * @var string $start   First date.
 * @var string $end     Last date.
 * @var int    $count   Number of sessions.
 * @var array  $rows    [ [ seq, date, time ], ... ] in Toronto time.
 * @var string $contact Contact email (may be empty).
 */

defined( 'ABSPATH' ) || exit;
?>
<!doctype html>
<html><body style="margin:0;padding:24px;background:#f5f5f5;font-family:Arial,Helvetica,sans-serif;color:#1a1a1a;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:600px;margin:0 auto;background:#fff;border-radius:8px;padding:24px;">
<tr><td>
<h1 style="font-size:20px;margin:0 0 16px;">Your speaking test is scheduled</h1>
<p>Hi <?php echo esc_html( $b->student_name ); ?>,</p>
<p>Your speaking test is booked: <strong><?php echo esc_html( (string) $count ); ?> sessions</strong>, Monday to Saturday, with the same trainer and the same Meet link every time.</p>
<p><strong>Start:</strong> <?php echo esc_html( $start ); ?><br><strong>End:</strong> <?php echo esc_html( $end ); ?><br><strong>Trainer:</strong> <?php echo esc_html( $trainer ); ?></p>
<p style="margin:24px 0;"><a href="<?php echo esc_url( $b->meet_link ); ?>" style="background:#1a1a1a;color:#fff;text-decoration:none;padding:12px 24px;border-radius:6px;display:inline-block;">Join the test</a></p>
<table role="presentation" width="100%" cellpadding="6" cellspacing="0" style="border-collapse:collapse;font-size:14px;margin:8px 0 16px;">
<tr style="background:#f0e9f5;text-align:left;"><th>#</th><th>Date</th><th>Time (Eastern Time, Toronto)</th></tr>
<?php foreach ( $rows as $r ) : ?>
<tr style="border-bottom:1px solid #eee;"><td><?php echo esc_html( (string) $r['seq'] ); ?></td><td><?php echo esc_html( $r['date'] ); ?></td><td><?php echo esc_html( $r['time'] ); ?></td></tr>
<?php endforeach; ?>
</table>
<p style="font-size:14px;">When you open the link, click <em>Ask to join</em> and your trainer will let you in.</p>
<p style="font-size:14px;">Reference: <strong><?php echo esc_html( $b->ref ); ?></strong></p>
<?php if ( '' !== (string) $contact ) : ?>
<p style="font-size:14px;">Questions? Contact <a href="mailto:<?php echo esc_attr( $contact ); ?>"><?php echo esc_html( $contact ); ?></a>.</p>
<?php endif; ?>
</td></tr></table>
</body></html>
