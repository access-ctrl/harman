<?php
/**
 * Student confirmation email for a Monthly Speaking Plan.
 *
 * @var object $b              Booking row (the plan).
 * @var string $plan_name      Plan name.
 * @var string $start          Start date, e.g. "23 Nov 2026".
 * @var string $end            End date.
 * @var int    $count          Number of sessions.
 * @var array  $rows           [ [ seq, date, time ], ... ] in the student's time zone.
 * @var string $zone           Student time zone name.
 * @var int    $duration       Minutes per session.
 * @var string $duration_label Session length text, e.g. "15-20 minutes".
 * @var string $contact        Contact email.
 * @var string $whatsapp       WhatsApp number with country code (may be empty).
 */

defined( 'ABSPATH' ) || exit;
?>
<!doctype html>
<html><body style="margin:0;padding:24px;background:#f5f5f5;font-family:Arial,Helvetica,sans-serif;color:#1a1a1a;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:600px;margin:0 auto;background:#fff;border-radius:8px;padding:24px;">
<tr><td>
<h1 style="font-size:20px;margin:0 0 16px;">Your plan is confirmed</h1>
<p>Hi <?php echo esc_html( $b->student_name ); ?>,</p>
<p>Your <strong><?php echo esc_html( $plan_name ); ?></strong> is booked: <?php echo esc_html( (string) $count ); ?> one-to-one sessions of <?php echo esc_html( (string) ( $duration_label ?? $duration . ' minutes' ) ); ?>, Monday to Saturday.</p>
<p><strong>Start:</strong> <?php echo esc_html( $start ); ?><br><strong>End:</strong> <?php echo esc_html( $end ); ?><br><strong>Sessions:</strong> <?php echo esc_html( (string) $count ); ?></p>
<p style="margin:24px 0;"><a href="<?php echo esc_url( $b->meet_link ); ?>" style="background:#1a1a1a;color:#fff;text-decoration:none;padding:12px 24px;border-radius:6px;display:inline-block;">Join the session</a></p>
<p style="font-size:14px;margin:0 0 8px;">The same link is used for every session. Times are shown in your time zone: <strong><?php echo esc_html( $zone ); ?></strong>.</p>
<table role="presentation" width="100%" cellpadding="6" cellspacing="0" style="border-collapse:collapse;font-size:14px;margin:8px 0 16px;">
<tr style="background:#f0e9f5;text-align:left;"><th>#</th><th>Date</th><th>Time</th></tr>
<?php foreach ( $rows as $r ) : ?>
<tr style="border-bottom:1px solid #eee;"><td><?php echo esc_html( (string) $r['seq'] ); ?></td><td><?php echo esc_html( $r['date'] ); ?></td><td><?php echo esc_html( $r['time'] ); ?></td></tr>
<?php endforeach; ?>
</table>
<p style="font-size:14px;">When you open the link, click <em>Ask to join</em> and your trainer will let you in.</p>
<p style="font-size:14px;">Booking reference: <strong><?php echo esc_html( $b->ref ); ?></strong></p>
<?php $whatsapp = (string) ( $whatsapp ?? '' ); $wa_digits = preg_replace( '/\D/', '', $whatsapp ); ?>
<?php if ( '' !== $contact || '' !== $wa_digits ) : ?>
<p style="font-size:14px;">Questions? Contact
<?php if ( '' !== $contact ) : ?><a href="mailto:<?php echo esc_attr( $contact ); ?>"><?php echo esc_html( $contact ); ?></a><?php endif; ?>
<?php if ( '' !== $contact && '' !== $wa_digits ) : ?> or <?php endif; ?>
<?php if ( '' !== $wa_digits ) : ?>WhatsApp <a href="https://wa.me/<?php echo esc_attr( $wa_digits ); ?>"><?php echo esc_html( $whatsapp ); ?></a><?php endif; ?>.</p>
<?php endif; ?>
</td></tr></table>
</body></html>
