<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }
global $wpdb;

$table11 = $wpdb->prefix . 'event_details_list';
$table12 = $wpdb->prefix . 'event_type';
$table13 = $wpdb->prefix . 'event_marketer';
$table14 = $wpdb->prefix . 'event_instructor';

$start_date = wp_date( 'Y-m-01' );

// ── Focus filter ──────────────────────────────────────────────────────────────
$focus_id = isset( $_GET['focus'] ) ? (int) $_GET['focus'] : 0;

// Load active marketers for the Focus dropdown.
$marketers = $wpdb->get_results(
	"SELECT event_marketer_id, event_marketer_name
	 FROM {$table13}
	 WHERE event_marketer_status = 1
	 ORDER BY event_marketer_name ASC"
);

// Resolve the focused marketer's display name (for the empty-state message).
$focus_name = '';
if ( $focus_id > 0 ) {
	foreach ( $marketers as $mk ) {
		if ( (int) $mk->event_marketer_id === $focus_id ) {
			$focus_name = $mk->event_marketer_name;
			break;
		}
	}
}

// ── Single JOIN query — replaces 3 per-row lookups (N+1 fix) ─────────────────
if ( $focus_id > 0 ) {
	$all_pending_bookings = $wpdb->get_results( $wpdb->prepare(
		"SELECT e.*,
		        t.event_type_name,
		        m.event_marketer_name,
		        i.event_instructor_name
		 FROM {$table11} e
		 LEFT JOIN {$table12} t ON e.eve_type        = t.event_type_id
		 LEFT JOIN {$table13} m ON e.eve_marketer    = m.event_marketer_id
		 LEFT JOIN {$table14} i ON e.eve_instructor  = i.event_instructor_id
		 WHERE e.eve_status = '1' AND e.eve_start >= %s AND e.eve_marketer = %d
		 ORDER BY e.eve_start ASC",
		$start_date, $focus_id
	), ARRAY_A );
} else {
	$all_pending_bookings = $wpdb->get_results( $wpdb->prepare(
		"SELECT e.*,
		        t.event_type_name,
		        m.event_marketer_name,
		        i.event_instructor_name
		 FROM {$table11} e
		 LEFT JOIN {$table12} t ON e.eve_type        = t.event_type_id
		 LEFT JOIN {$table13} m ON e.eve_marketer    = m.event_marketer_id
		 LEFT JOIN {$table14} i ON e.eve_instructor  = i.event_instructor_id
		 WHERE e.eve_status = '1' AND e.eve_start >= %s
		 ORDER BY e.eve_start ASC",
		$start_date
	), ARRAY_A );
}

// ── Pass 1: pre-calculate monthly totals ─────────────────────────────────────
$totals = array();

foreach ( $all_pending_bookings as $ev ) {
	$parts = explode( '-', $ev['eve_start'] );
	$yr    = $parts[0];
	$mo    = $parts[1];
	$type  = trim( $ev['event_type_name'] ?? '' );

	if ( ! isset( $totals[ $yr ][ $mo ] ) ) {
		$totals[ $yr ][ $mo ] = array( 'paid' => 0, 'cnt' => 0, 'wrpaid' => 0, 'wrcnt' => 0, 'mgpaid' => 0, 'mgcnt' => 0 );
	}

	if ( ! empty( $ev['eve_exclude_month_totals'] ) ) {
		continue;
	}

	$totals[ $yr ][ $mo ]['paid'] += (int) $ev['eve_paid'];
	$totals[ $yr ][ $mo ]['cnt']  += 1;

	if ( $type === 'Writing' ) {
		$totals[ $yr ][ $mo ]['wrpaid'] += (int) $ev['eve_paid'];
		$totals[ $yr ][ $mo ]['wrcnt']  += 1;
	} elseif ( $type === 'Management' ) {
		$totals[ $yr ][ $mo ]['mgpaid'] += (int) $ev['eve_paid'];
		$totals[ $yr ][ $mo ]['mgcnt']  += 1;
	}
}

// ── Alert settings (loaded once before render) ────────────────────────────
$hl_a1_on      = (int) get_option( 'hostlinks_alert_1_enabled', 1 );
$hl_a1_days    = (int) get_option( 'hostlinks_alert_1_days',    30 );
$hl_a1_regs    = (int) get_option( 'hostlinks_alert_1_regs',    15 );
$hl_a1_color   =       get_option( 'hostlinks_alert_1_color',   '#f59e0b' );
$hl_a1_message =       get_option( 'hostlinks_alert_1_message', '' );

$hl_a2_on      = (int) get_option( 'hostlinks_alert_2_enabled', 1 );
$hl_a2_days    = (int) get_option( 'hostlinks_alert_2_days',    20 );
$hl_a2_regs    = (int) get_option( 'hostlinks_alert_2_regs',    20 );
$hl_a2_color   =       get_option( 'hostlinks_alert_2_color',   '#dc2626' );
$hl_a2_message =       get_option( 'hostlinks_alert_2_message', '' );

$hl_badge_on = (int) get_option( 'hostlinks_alert_badge_enabled', 1 );

// Sanitize colors — fall back to defaults if stored value is invalid.
if ( ! preg_match( '/^#[0-9a-f]{6}$/i', $hl_a1_color ) ) { $hl_a1_color = '#f59e0b'; }
if ( ! preg_match( '/^#[0-9a-f]{6}$/i', $hl_a2_color ) ) { $hl_a2_color = '#dc2626'; }

// ── Pass 2: render ─────────────────────────────────────────────────────────
$today         = new DateTime();
$current_month = null;
$show_updated  = Hostlinks_Toolbar::should_show_last_updated();
$last_updated  = $show_updated ? Hostlinks_Toolbar::last_updated_display() : '';

$past_events_url      = Hostlinks_Page_URLs::get_past_events();
$upcoming_url         = Hostlinks_Page_URLs::get_upcoming();
$reports_page_url     = Hostlinks_Page_URLs::get_reports();
$add_event_btn_mode   = get_option( 'hostlinks_add_event_btn', 'disabled' );
$event_request_url    = ( $add_event_btn_mode !== 'disabled' ) ? Hostlinks_Page_URLs::get_event_request_form() : '';

// Determine if the current user should see the "+ Event" button.
$show_add_event_btn = false;
if ( $event_request_url ) {
	if ( $add_event_btn_mode === 'admin' && current_user_can( 'manage_options' ) ) {
		$show_add_event_btn = true;
	} elseif ( $add_event_btn_mode === 'custom' ) {
		$custom_btn_users = get_option( 'hostlinks_add_event_btn_users', array() );
		if ( current_user_can( 'manage_options' ) || in_array( get_current_user_id(), array_map( 'intval', (array) $custom_btn_users ), true ) ) {
			$show_add_event_btn = true;
		}
	} elseif ( $add_event_btn_mode === 'all' && Hostlinks_Access::can_view_shortcode( 'eventlisto' ) ) {
		$show_add_event_btn = true;
	}
}

// Determine if the current user should see the "Marketing Ops" button.
$mktops_btn_mode = get_option( 'hostlinks_mktops_btn', 'disabled' );
$mktops_url      = ( $mktops_btn_mode !== 'disabled' ) ? Hostlinks_Page_URLs::get_mktops_hub() : '';
$show_mktops_btn = false;
if ( $mktops_url ) {
	if ( $mktops_btn_mode === 'admin' && current_user_can( 'manage_options' ) ) {
		$show_mktops_btn = true;
	} elseif ( $mktops_btn_mode === 'admin_plus_mgr' ) {
		if ( current_user_can( 'manage_options' ) ) {
			$show_mktops_btn = true;
		} elseif ( class_exists( 'HMO_Access_Service' ) && HMO_Access_Service::current_user_is_marketing_admin() ) {
			$show_mktops_btn = true;
		}
	} elseif ( $mktops_btn_mode === 'all' && Hostlinks_Access::can_view_shortcode( 'eventlisto' ) ) {
		$show_mktops_btn = true;
	}
}

// Certificate Generator toolbar button
$cert_btn_mode = get_option( 'hostlinks_cert_btn', 'disabled' );
$cert_url      = ( $cert_btn_mode !== 'disabled' ) ? Hostlinks_Page_URLs::get_certificate_hub() : '';
$show_cert_btn = false;
if ( $cert_url ) {
	if ( $cert_btn_mode === 'admin' && current_user_can( 'manage_options' ) ) {
		$show_cert_btn = true;
	} elseif ( $cert_btn_mode === 'custom' ) {
		$cert_btn_users = get_option( 'hostlinks_cert_btn_users', array() );
		if ( current_user_can( 'manage_options' ) || in_array( get_current_user_id(), array_map( 'intval', (array) $cert_btn_users ), true ) ) {
			$show_cert_btn = true;
		}
	} elseif ( $cert_btn_mode === 'all' && Hostlinks_Access::can_view_shortcode( 'eventlisto' ) ) {
		$show_cert_btn = true;
	}
}
?>
<?php if ( $hl_a1_on || $hl_a2_on ) : ?>
<style>
<?php if ( $hl_a1_on ) : ?>
.hostlinks-card--alert-1 {
	border-color: <?php echo esc_attr( $hl_a1_color ); ?> !important;
	box-shadow: 0 0 0 3px <?php echo esc_attr( $hl_a1_color ); ?>59 !important;
}
.wp-dark-mode-active .hostlinks-card--alert-1 {
	box-shadow: 0 0 0 4px <?php echo esc_attr( $hl_a1_color ); ?>99 !important;
}
<?php if ( $hl_badge_on ) : ?>
.hostlinks-card--alert-1 .hl-alert-badge { color: <?php echo esc_attr( $hl_a1_color ); ?>; }
<?php endif; ?>
<?php endif; ?>
<?php if ( $hl_a2_on ) : ?>
.hostlinks-card--alert-2 {
	border-color: <?php echo esc_attr( $hl_a2_color ); ?> !important;
	box-shadow: 0 0 0 3px <?php echo esc_attr( $hl_a2_color ); ?>59 !important;
}
.wp-dark-mode-active .hostlinks-card--alert-2 {
	border-color: <?php echo esc_attr( $hl_a2_color ); ?> !important;
	box-shadow: 0 0 0 6px #ff3333cc !important;
	background: hsl(0 84% 12%) !important;
}
<?php if ( $hl_badge_on ) : ?>
.hostlinks-card--alert-2 .hl-alert-badge { color: <?php echo esc_attr( $hl_a2_color ); ?>; }
<?php endif; ?>
<?php endif; ?>
</style>
<?php endif; ?>
<div class="hostlinks-page">
<div class="hostlinks-container">

	<div class="hostlinks-actions">
		<a href="<?php echo esc_url( $upcoming_url ); ?>" class="hostlinks-btn hostlinks-btn--active">Upcoming Events</a>
		<a href="<?php echo esc_url( $past_events_url ); ?>" class="hostlinks-btn">Past Events</a>

		<select id="hl-focus-marketer" class="hostlinks-year-filter" aria-label="Focus by marketer">
			<option value="0" <?php selected( $focus_id, 0 ); ?>>All Marketers</option>
			<?php foreach ( $marketers as $mk ) : ?>
			<option value="<?php echo (int) $mk->event_marketer_id; ?>" <?php selected( $focus_id, (int) $mk->event_marketer_id ); ?>>
				<?php echo esc_html( $mk->event_marketer_name ); ?>
			</option>
			<?php endforeach; ?>
		</select>
		<script>
		document.getElementById('hl-focus-marketer').addEventListener('change', function() {
			var fk  = this.value;
			var url = '<?php echo esc_js( $upcoming_url ); ?>';
			if ( fk && fk !== '0' ) { url += '?focus=' + fk; }
			window.location.href = url;
		});
		</script>

		<?php if ( $reports_page_url || $show_mktops_btn || $show_cert_btn || $show_add_event_btn ) : ?>
		<span style="margin-left:auto;"></span>
		<?php endif; ?>
		<?php if ( $reports_page_url ) : ?>
		<a href="<?php echo esc_url( $reports_page_url ); ?>" class="hostlinks-btn">&#x1F4CA; Reports</a>
		<?php endif; ?>
		<?php if ( $show_cert_btn ) : ?>
		<a href="<?php echo esc_url( $cert_url ); ?>" class="hostlinks-btn hostlinks-btn--cert">&#x1F393; Certificates</a>
		<?php endif; ?>
		<?php if ( $show_mktops_btn ) : ?>
		<a href="<?php echo esc_url( $mktops_url ); ?>" class="hostlinks-btn hostlinks-btn--mktops">&#x1F4CB; Marketing Ops</a>
		<?php endif; ?>
		<?php if ( $show_add_event_btn ) : ?>
		<a href="<?php echo esc_url( $event_request_url ); ?>" class="hostlinks-btn hostlinks-btn--add-event">&#x2B; Event</a>
		<?php endif; ?>
		<?php if ( $show_updated ) : ?>
		<span class="hostlinks-updated">Updated: <?php echo esc_html( $last_updated ); ?></span>
		<?php endif; ?>
	</div>

<?php
$empty_msg = $focus_name
	? 'No upcoming events found for ' . esc_html( $focus_name ) . '.'
	: 'No upcoming events found.';
?>

<?php if ( empty( $all_pending_bookings ) ) : ?>
	<div class="hostlinks-empty"><?php echo $empty_msg; ?></div>
<?php else : ?>

<?php foreach ( $all_pending_bookings as $alldriver ) :

	$dt_start = new DateTime( $alldriver['eve_start'] );
	$dt_end   = new DateTime( $alldriver['eve_end'] );

	$type_name       = trim( $alldriver['event_type_name']       ?? '' );
	$marketer_name   = $alldriver['event_marketer_name']         ?? '';
	$instructor_name = $alldriver['event_instructor_name']       ?? '';

	$dater     = explode( '-', $alldriver['eve_start'] );
	$yr        = $dater[0];
	$mo        = $dater[1];
	$month_key = $yr . $mo;

	// ── Open new month group when month changes ──────────────────────────
	if ( $current_month !== $month_key ) {

		if ( $current_month !== null ) {
			echo '</div></div>'; // .hostlinks-grid + .hostlinks-month-group
		}

		$t     = $totals[ $yr ][ $mo ];
		$avg   = $t['cnt']   > 0 ? round( $t['paid']   / $t['cnt'] )   : 0;
		$avgwr = $t['wrcnt'] > 0 ? round( $t['wrpaid'] / $t['wrcnt'] ) : 0;
		$avgmg = $t['mgcnt'] > 0 ? round( $t['mgpaid'] / $t['mgcnt'] ) : 0;
		?>
	<div class="hostlinks-month-group">
		<div class="hostlinks-month-header">
			<h2><?php echo esc_html( $dt_start->format( 'F Y' ) ); ?></h2>
			<div class="hostlinks-month-stats">
				<span><?php echo esc_html( "{$t['paid']} / {$t['cnt']} / {$avg}" ); ?></span>
				<span>W&nbsp;<?php echo esc_html( "{$t['wrpaid']} / {$t['wrcnt']} / {$avgwr}" ); ?></span>
				<span>M&nbsp;<?php echo esc_html( "{$t['mgpaid']} / {$t['mgcnt']} / {$avgmg}" ); ?></span>
			</div>
		</div>
		<div class="hostlinks-grid">
		<?php
		$current_month = $month_key;
	}

	// ── Date range string ─────────────────────────────────────────────────
	$fsarray = explode( '-', $alldriver['eve_start'] );
	$lsarray = explode( '-', $alldriver['eve_end'] );
	if ( $fsarray[0] === $lsarray[0] ) {
		if ( $fsarray[1] === $lsarray[1] ) {
			$date_range = $dt_start->format( 'F' ) . '&nbsp;' . $fsarray[2] . '–' . $lsarray[2] . ",&nbsp;" . $fsarray[0];
		} else {
			$date_range = $dt_start->format( 'M' ) . '&nbsp;' . $fsarray[2] . '–' . $dt_end->format( 'M' ) . '&nbsp;' . $lsarray[2] . ",&nbsp;" . $fsarray[0];
		}
	} else {
		$date_range = $dt_start->format( 'M' ) . '&nbsp;' . $fsarray[2] . ",&nbsp;" . $fsarray[0] . '–' . $dt_end->format( 'M' ) . '&nbsp;' . $lsarray[2] . ",&nbsp;" . $lsarray[0];
	}

	// ── Days-to-event label ───────────────────────────────────────────────
	if ( $today > $dt_start ) {
		$days_label = ( $today > $dt_end ) ? 'The Event is History' : 'Event Started';
	} else {
		$days_label = ( $today->diff( $dt_start )->days + 1 ) . ' days to event';
	}

	// ── CSS modifier classes ──────────────────────────────────────────────
	$is_zoom       = ! empty( $alldriver['eve_zoom'] ) && strtolower( trim( $alldriver['eve_zoom'] ) ) === 'yes';
	$is_management = in_array( strtolower( $type_name ), array( 'management', 'subaward' ), true );

	$title_class      = 'hostlinks-card-title' . ( $is_zoom ? ' hostlinks-card-title--virtual' : '' );
	$instructor_class = 'hostlinks-card-instructor' . ( $is_management ? ' hostlinks-card-instructor--management' : '' );

	// ── Registration alert class ──────────────────────────────────────────
	$alert_class = '';
	$alert_tip   = '';
	if ( $today < $dt_start && stripos( $marketer_name, 'PRIVATE' ) === false ) {
		$days_away = $today->diff( $dt_start )->days + 1;
		$paid      = (int) $alldriver['eve_paid'];
		// Alert 2 takes priority when both thresholds are met.
		if ( $hl_a2_on && $days_away <= $hl_a2_days && $paid < $hl_a2_regs ) {
			$alert_class = 'hostlinks-card--alert-2';
			$alert_tip   = "Red Alert:\n" . $paid . ' paid with ' . $days_away . ' days to event.';
			if ( $hl_a2_message ) {
				$alert_tip .= "\n" . $hl_a2_message;
			}
		} elseif ( $hl_a1_on && $days_away <= $hl_a1_days && $paid < $hl_a1_regs ) {
			$alert_class = 'hostlinks-card--alert-1';
			$alert_tip   = "Warning:\n" . $paid . ' paid with ' . $days_away . ' days to event.';
			if ( $hl_a1_message ) {
				$alert_tip .= "\n" . $hl_a1_message;
			}
		}
	}
	?>
		<div class="hostlinks-card<?php echo $alert_class ? ' ' . esc_attr( $alert_class ) : ''; ?>">
			<div class="hostlinks-card-inner">
				<div class="hostlinks-card-top">
					<span class="hostlinks-reg-count"><?php echo (int) $alldriver['eve_paid']; ?>+<?php echo (int) $alldriver['eve_free']; ?></span>
					<span class="hostlinks-marketer"><?php echo esc_html( $marketer_name ); ?></span>
				</div>
				<a href="<?php echo esc_url( $alldriver['eve_host_url'] ); ?>" class="<?php echo esc_attr( $title_class ); ?>" target="_blank"><?php echo esc_html( $alldriver['eve_location'] ); ?></a>
				<?php if ( ! empty( $alldriver['eve_roster_url'] ) ) : ?>
			<a href="<?php echo esc_url( $alldriver['eve_roster_url'] ); ?>" class="hostlinks-roster-link" target="_blank">Roster</a>
			<?php endif; ?>
			<?php // TR and SI links intentionally omitted on Upcoming Events — only shown on Past Events. ?>
				<div class="hostlinks-card-date"><?php echo $date_range; ?></div>
				<div class="<?php echo esc_attr( $instructor_class ); ?>">Instructor: <?php echo esc_html( $instructor_name ); ?></div>
				<div class="hostlinks-card-countdown"><?php echo esc_html( $days_label ); ?><?php if ( $hl_badge_on && $alert_tip ) : ?><span class="hl-alert-badge" data-tip="<?php echo esc_attr( $alert_tip ); ?>" aria-label="<?php echo esc_attr( $alert_tip ); ?>">&#x26A0;&#xFE0E;</span><?php endif; ?></div>
				<?php if ( ! empty( $alldriver['eve_exclude_month_totals'] ) ) : ?>
					<div class="hostlinks-card-excluded">Excluded from monthly totals</div>
				<?php endif; ?>
			</div>
		</div>

<?php endforeach; ?>

<?php if ( $current_month !== null ) : ?>
		</div><!-- .hostlinks-grid -->
	</div><!-- .hostlinks-month-group -->
<?php endif; ?>

<?php endif; ?>

</div><!-- .hostlinks-container -->
</div><!-- .hostlinks-page -->
