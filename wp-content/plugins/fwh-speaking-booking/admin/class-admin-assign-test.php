<?php
/**
 * "Assign Test" page (administrators only): give an in-house student a test on a date and time with a trainer.
 *
 * @package FWH\SpeakingBooking
 */

namespace FWH\SpeakingBooking;

defined( 'ABSPATH' ) || exit;

class Admin_Assign_Test {

	public const PAGE = 'fwh-sb-assign-test';

	public function init(): void {
		add_action( 'admin_post_fwh_sb_assign_test', array( $this, 'handle_save' ) );
		add_action( 'admin_post_fwh_sb_cancel_assignment', array( $this, 'handle_cancel' ) );
		add_action( 'wp_ajax_fwh_sb_assign_slots', array( $this, 'ajax_slots' ) );
	}

	/** Admin-only: the start times one trainer can take for a whole plan, for one date or the next 14 days. */
	public function ajax_slots(): void {
		if ( ! current_user_can( 'fwh_sb_manage' ) ) {
			wp_send_json_error( array( 'message' => 'forbidden' ), 403 );
		}
		check_ajax_referer( 'fwh_sb_assign_slots', 'nonce' );
		$tid  = isset( $_POST['trainer_id'] ) ? absint( $_POST['trainer_id'] ) : 0;
		$date = isset( $_POST['date'] ) && is_string( $_POST['date'] ) ? sanitize_text_field( wp_unslash( $_POST['date'] ) ) : '';
		$t    = Repo::trainer( $tid );
		if ( ! $t || ! $t->active ) {
			wp_send_json_error( array( 'message' => __( 'Choose an active trainer.', 'fwh-speaking-booking' ) ), 400 );
		}
		if ( '' !== $date && ! Time::valid_date( $date ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid date.', 'fwh-speaking-booking' ) ), 400 );
		}
		$from = '' !== $date ? $date : ( new \DateTimeImmutable( 'now', Time::toronto() ) )->format( 'Y-m-d' );
		$to   = '' !== $date ? $date : ( new \DateTimeImmutable( $from, Time::utc() ) )->modify( '+14 days' )->format( 'Y-m-d' );
		$days = array();
		foreach ( Plan::availability( $from, $to, array( 'trainer_id' => $tid ) ) as $d => $times ) {
			$days[] = array( 'date' => $d, 'label' => Time::pretty_date( $d ), 'times' => array_keys( $times ) );
		}
		if ( '' === $date ) {
			$days = array_slice( $days, 0, 5 ); // Only the next few dates; pick a date to see any other day.
		}
		wp_send_json_success( array( 'trainer' => $t->name, 'days' => $days, 'single' => '' !== $date ) );
	}

	private function guard( string $action ): void {
		if ( ! current_user_can( 'fwh_sb_manage' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'fwh-speaking-booking' ), 403 );
		}
		check_admin_referer( $action );
	}

	public function handle_save(): void {
		$this->guard( 'fwh_sb_assign_test' );
		$g = static fn( string $k ): string => isset( $_POST[ $k ] ) && is_string( $_POST[ $k ] ) ? trim( sanitize_text_field( wp_unslash( $_POST[ $k ] ) ) ) : '';
		$email = sanitize_email( $g( 'student_email' ) );
		$name  = $g( 'student_name' );
		$date  = $g( 'date' );
		$time  = $g( 'time' );
		$tid   = isset( $_POST['trainer_id'] ) ? absint( $_POST['trainer_id'] ) : 0;

		$error = '';
		if ( ! is_email( $email ) || strlen( $email ) > 190 ) {
			$error = __( 'Please enter a valid student email.', 'fwh-speaking-booking' );
		} elseif ( '' === $name || mb_strlen( $name ) > 190 ) {
			$error = __( 'Please enter the student\'s name.', 'fwh-speaking-booking' );
		} elseif ( ! Time::valid_date( $date ) || ! Time::valid_time( $time ) ) {
			$error = __( 'Please enter a valid date and time.', 'fwh-speaking-booking' );
		}
		if ( '' !== $error ) {
			Notice::add( 'error', $error );
			Notice::redirect( self::PAGE );
		}
		$res = Assignments::create( array( 'email' => $email, 'name' => $name, 'date' => $date, 'time' => $time, 'trainer_id' => $tid ) );
		if ( is_wp_error( $res ) ) {
			Notice::add( 'error', $res->get_error_message() );
			Notice::redirect( self::PAGE );
		}
		if ( ! Google_Tokens::has( $tid ) && ! Google_Tokens::has( 0 ) ) {
			Notice::add( 'error', sprintf( /* translators: %s: booking reference */ __( 'Test saved (%s), but Google is not connected, so no Meet link can be created and nobody has been emailed. Connect Google (Speaking Booking > Settings), then click "Retry Meet link" on the Bookings page.', 'fwh-speaking-booking' ), $res['ref'] ) );
			Notice::redirect( self::PAGE );
		}
		Notice::add( 'success', sprintf( /* translators: %s: booking reference */ __( 'Test plan assigned (%s). The Google Meet link is being created; the student and trainer are emailed once it is ready. Check the Bookings page for its status.', 'fwh-speaking-booking' ), $res['ref'] ) );
		Notice::redirect( self::PAGE );
	}

	public function handle_cancel(): void {
		$this->guard( 'fwh_sb_cancel_assignment' );
		$id = isset( $_POST['assignment_id'] ) ? absint( $_POST['assignment_id'] ) : 0;
		Notice::add( $id && Assignments::cancel( $id ) ? 'success' : 'error', $id ? __( 'Assignment cancelled.', 'fwh-speaking-booking' ) : __( 'That assignment cannot be cancelled.', 'fwh-speaking-booking' ) );
		Notice::redirect( self::PAGE );
	}

	public function render(): void {
		if ( ! current_user_can( 'fwh_sb_manage' ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'fwh-speaking-booking' ), 403 );
		}
		echo '<div class="wrap fwh-sb-admin"><h1>' . esc_html__( 'Assign Test', 'fwh-speaking-booking' ) . '</h1>';
		Notice::render();
		echo '<p class="description">' . esc_html__( 'For in-house students who do not pay online. It books the same sessions as the Monthly Speaking Plan: the same time Monday to Saturday from the start date, one trainer, one Meet link. Time is Toronto time (Eastern Time). The student gets an email with the Google Meet link. No account or password is needed.', 'fwh-speaking-booking' ) . '</p>';

		$trainers = array_filter( Repo::trainers(), static fn( $t ) => (int) $t->active );
		$unconnected = array_filter( $trainers, static fn( $t ) => ! Google_Tokens::has( (int) $t->id ) );
		if ( $unconnected && ! Google_Tokens::has( 0 ) ) {
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'Google is not connected for some trainers and there is no fallback connection. A test assigned to those trainers cannot get a Meet link (it will show "Failed" after about 20 minutes of retries). Connect Google first.', 'fwh-speaking-booking' ) . '</p></div>';
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><table class="form-table" role="presentation">';
		wp_nonce_field( 'fwh_sb_assign_test' );
		echo '<input type="hidden" name="action" value="fwh_sb_assign_test">';
		echo '<tr><th scope="row"><label for="fwh_sb_a_email">' . esc_html__( 'Student email', 'fwh-speaking-booking' ) . '</label></th><td><input type="email" id="fwh_sb_a_email" name="student_email" class="regular-text" required maxlength="190" autocomplete="off"></td></tr>';
		echo '<tr><th scope="row"><label for="fwh_sb_a_name">' . esc_html__( 'Student name', 'fwh-speaking-booking' ) . '</label></th><td><input type="text" id="fwh_sb_a_name" name="student_name" class="regular-text" required maxlength="190" autocomplete="off"></td></tr>';
		echo '<tr><th scope="row"><label for="fwh_sb_a_date">' . esc_html__( 'Start date', 'fwh-speaking-booking' ) . '</label></th><td><input type="date" id="fwh_sb_a_date" name="date" required></td></tr>';
		echo '<tr><th scope="row"><label for="fwh_sb_a_time">' . esc_html__( 'Time', 'fwh-speaking-booking' ) . '</label></th><td><input type="time" id="fwh_sb_a_time" name="time" required> <span class="description">' . esc_html__( 'Toronto time', 'fwh-speaking-booking' ) . '</span></td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Trainer', 'fwh-speaking-booking' ) . '</th><td>';
		echo '<input type="hidden" name="trainer_id" id="fwh_sb_a_trainer" value="">';
		echo '<div class="fwh-sb-tabs" role="tablist" aria-label="' . esc_attr__( 'Trainer', 'fwh-speaking-booking' ) . '">';
		foreach ( $trainers as $t ) {
			printf( '<button type="button" role="tab" aria-selected="false" class="fwh-sb-tab" data-id="%d">%s</button>', (int) $t->id, esc_html( $t->name . ( $t->user_id ? '' : ' (no login yet)' ) ) );
		}
		echo '</div><div id="fwh_sb_slots" class="fwh-sb-slotbox" aria-live="polite"><span class="description">' . esc_html__( 'Choose a trainer to see their available start times.', 'fwh-speaking-booking' ) . '</span></div>';
		echo '</td></tr></table>';
		$this->script();
		submit_button( __( 'Save', 'fwh-speaking-booking' ) );
		echo '</form>';

		echo '<h2>' . esc_html__( 'Assignments', 'fwh-speaking-booking' ) . '</h2><table class="widefat striped"><thead><tr><th>' . esc_html__( 'Student', 'fwh-speaking-booking' ) . '</th><th>' . esc_html__( 'Meet link', 'fwh-speaking-booking' ) . '</th><th>' . esc_html__( 'Dates (Toronto time)', 'fwh-speaking-booking' ) . '</th><th>' . esc_html__( 'Trainer', 'fwh-speaking-booking' ) . '</th><th>' . esc_html__( 'Status', 'fwh-speaking-booking' ) . '</th><th></th></tr></thead><tbody>';
		$rows = Assignments::all();
		if ( ! $rows ) {
			echo '<tr><td colspan="6">' . esc_html__( 'No assignments yet.', 'fwh-speaking-booking' ) . '</td></tr>';
		}
		foreach ( $rows as $a ) {
			echo '<tr><td>' . esc_html( (string) $a->student_name ) . '<br><small>' . esc_html( (string) $a->student_email ) . '</small></td><td>' . ( $a->meet_link ? '<a target="_blank" rel="noopener noreferrer" href="' . esc_url( $a->meet_link ) . '">' . esc_html__( 'Open', 'fwh-speaking-booking' ) . '</a>' : esc_html( 'ok' === $a->meet_status || 'cancelled' === $a->status ? '-' : ( 'failed' === $a->meet_status ? __( 'Failed: use Retry on the Bookings page', 'fwh-speaking-booking' ) : ( (int) $a->meet_attempts > 0 ? __( 'Retrying (Google problem)...', 'fwh-speaking-booking' ) : __( 'Creating...', 'fwh-speaking-booking' ) ) ) ) ) . '</td><td>' . esc_html( Time::pretty_date( (string) $a->plan_start_date ) . ' to ' . Time::pretty_date( (string) $a->plan_end_date ) . ', ' . substr( (string) $a->slot_time, 0, 5 ) . ' (' . (int) $a->sessions_count . ' sessions)' ) . '</td><td>' . esc_html( (string) $a->trainer_name ) . '</td><td>' . esc_html( ucfirst( 'paid' === $a->status ? 'assigned' : $a->status ) ) . '</td><td>';
			if ( 'paid' === $a->status ) {
				echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" onsubmit="return confirm(\'' . esc_js( __( 'Cancel this whole test? Every remaining session is cancelled and the calendar event is deleted. No email is sent.', 'fwh-speaking-booking' ) ) . '\')">';
				wp_nonce_field( 'fwh_sb_cancel_assignment' );
				echo '<input type="hidden" name="action" value="fwh_sb_cancel_assignment"><input type="hidden" name="assignment_id" value="' . esc_attr( (string) $a->id ) . '"><button class="button-link button-link-delete">' . esc_html__( 'Cancel', 'fwh-speaking-booking' ) . '</button></form>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table></div>';
	}

	private function script(): void {
		$cfg = array( 'ajax' => admin_url( 'admin-ajax.php' ), 'nonce' => wp_create_nonce( 'fwh_sb_assign_slots' ), 'none' => __( 'No available start times for this trainer.', 'fwh-speaking-booking' ), 'pick' => __( 'Choose a trainer to see their available start times.', 'fwh-speaking-booking' ), 'next' => __( 'Next available start dates (click a time to use it, or pick a start date above to see another day):', 'fwh-speaking-booking' ), 'day' => __( 'Start times on the chosen date (click one to use it):', 'fwh-speaking-booking' ), 'need' => __( 'Please choose a trainer.', 'fwh-speaking-booking' ), 'fail' => __( 'Could not load the times. Please try again.', 'fwh-speaking-booking' ) );
		?>
<style>
.fwh-sb-tabs{display:flex;flex-wrap:wrap;gap:6px;margin:0 0 10px}
.fwh-sb-tab{border:1px solid #c3c4c7;background:#f6f7f7;border-radius:4px;padding:6px 14px;cursor:pointer;font-size:14px}
.fwh-sb-tab[aria-selected=true]{background:#2271b1;border-color:#2271b1;color:#fff}
.fwh-sb-slotbox{max-width:760px}
.fwh-sb-slotbox .day{margin:8px 0 2px;font-weight:600}
.fwh-sb-chip{display:inline-block;margin:3px 6px 3px 0;padding:3px 10px;border:1px solid #2271b1;border-radius:14px;background:#fff;color:#2271b1;cursor:pointer;font-size:13px}
.fwh-sb-chip.on,.fwh-sb-chip:hover{background:#2271b1;color:#fff}
</style>
<script>
(function(){
var C=<?php echo wp_json_encode( $cfg ); ?>,tid=document.getElementById('fwh_sb_a_trainer'),box=document.getElementById('fwh_sb_slots'),
dt=document.getElementById('fwh_sb_a_date'),tm=document.getElementById('fwh_sb_a_time'),tabs=document.querySelectorAll('.fwh-sb-tab');
function say(t){box.textContent='';var s=document.createElement('span');s.className='description';s.textContent=t;box.appendChild(s);}
function load(){
 if(!tid.value){say(C.pick);return;}
 say('...');
 var b=new URLSearchParams({action:'fwh_sb_assign_slots',nonce:C.nonce,trainer_id:tid.value,date:dt.value||''});
 fetch(C.ajax,{method:'POST',credentials:'same-origin',body:b}).then(function(r){return r.json();}).then(function(j){
  if(!j||!j.success){say(C.fail);return;}
  var d=j.data.days;if(!d.length){say(C.none);return;}
  box.textContent='';var h=document.createElement('p');h.className='description';h.textContent=j.data.single?C.day:C.next;box.appendChild(h);
  d.forEach(function(x){var w=document.createElement('div');var l=document.createElement('div');l.className='day';l.textContent=x.label;w.appendChild(l);
   x.times.forEach(function(t){var c=document.createElement('button');c.type='button';c.className='fwh-sb-chip';c.textContent=t;
    c.addEventListener('click',function(){dt.value=x.date;tm.value=t;box.querySelectorAll('.fwh-sb-chip.on').forEach(function(o){o.classList.remove('on');});c.classList.add('on');});w.appendChild(c);});
   box.appendChild(w);});
 }).catch(function(){say(C.fail);});
}
tabs.forEach(function(b){b.addEventListener('click',function(){tabs.forEach(function(o){o.setAttribute('aria-selected','false');});b.setAttribute('aria-selected','true');tid.value=b.getAttribute('data-id');load();});});
dt.addEventListener('change',load);
tid.form.addEventListener('submit',function(e){if(!tid.value){e.preventDefault();alert(C.need);}});
})();
</script>
<?php
	}
}
