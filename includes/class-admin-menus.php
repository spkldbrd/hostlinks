<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Hostlinks_Admin_Menus {

	public function __construct() {
		add_action( 'admin_menu',    array( $this, 'register_menus' ) );
		add_action( 'admin_menu',    array( $this, 'reorder_menus' ), 9999 );
		add_action( 'admin_notices', array( $this, 'new_events_notice' ) );
		add_action( 'admin_bar_menu', array( $this, 'admin_bar_cvent_review' ), 80 );
		add_action( 'admin_head',     array( $this, 'admin_bar_cvent_review_css' ) );
		// Run Add/Convert POST before admin HTML so wp_safe_redirect works
		// (page callbacks run after menus — redirect then yields a blank content area).
		add_action( 'load-toplevel_page_booking-menu', array( $this, 'process_event_add_form' ) );
		add_action( 'wp_ajax_hostlinks_save_event_links', array( $this, 'ajax_save_event_links' ) );
	}

	/**
	 * Save HOST / Roster / REG / Web / Email URLs and Zoom time from the Events list modal.
	 */
	public function ajax_save_event_links() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'Unauthorized' ), 403 );
		}
		check_ajax_referer( 'hostlinks_event_links', 'nonce' );

		$eve_id = (int) ( $_POST['eve_id'] ?? 0 );
		if ( $eve_id <= 0 ) {
			wp_send_json_error( array( 'message' => 'Missing event.' ), 400 );
		}

		global $wpdb;
		$table = $wpdb->prefix . 'event_details_list';
		$exists = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT eve_id FROM {$table} WHERE eve_id = %d AND eve_status = '1'",
				$eve_id
			)
		);
		if ( ! $exists ) {
			wp_send_json_error( array( 'message' => 'Event not found.' ), 404 );
		}

		$host    = esc_url_raw( trim( (string) ( $_POST['eve_host_url'] ?? '' ) ) );
		$roster  = esc_url_raw( trim( (string) ( $_POST['eve_roster_url'] ?? '' ) ) );
		$reg     = esc_url_raw( trim( (string) ( $_POST['eve_trainer_url'] ?? '' ) ) );
		$web     = esc_url_raw( trim( (string) ( $_POST['eve_web_url'] ?? '' ) ) );
		$email   = esc_url_raw( trim( (string) ( $_POST['eve_email_url'] ?? '' ) ) );
		$zoom_tm = sanitize_text_field( (string) ( $_POST['eve_zoom_time'] ?? '' ) );

		$ignore_in = isset( $_POST['ignore'] ) && is_array( $_POST['ignore'] ) ? wp_unslash( $_POST['ignore'] ) : array();
		$ignore    = array();
		foreach ( array( 'host', 'roster', 'reg', 'web', 'email' ) as $ikey ) {
			if ( ! empty( $ignore_in[ $ikey ] ) ) {
				$ignore[ $ikey ] = 1;
			}
		}
		$ignore_json = $ignore ? wp_json_encode( $ignore ) : '';

		if ( class_exists( 'Hostlinks_Page_URLs' ) ) {
			if ( ! $roster ) {
				$roster_base = Hostlinks_Page_URLs::get_roster();
				if ( $roster_base ) {
					$roster = rtrim( $roster_base, '/' ) . '/?eve_id=' . $eve_id;
				}
			}
			if ( ! $host ) {
				$auto_host = Hostlinks_Page_URLs::host_url_for_event( $eve_id );
				if ( $auto_host !== '' ) {
					$host = $auto_host;
				}
			}
		}

		$wpdb->update(
			$table,
			array(
				'eve_host_url'      => $host,
				'eve_roster_url'    => $roster,
				'eve_trainer_url'   => $reg,
				'eve_web_url'       => $web,
				'eve_email_url'     => $email,
				'eve_zoom_time'     => $zoom_tm,
				'eve_links_ignore'  => $ignore_json,
			),
			array( 'eve_id' => $eve_id ),
			array( '%s', '%s', '%s', '%s', '%s', '%s', '%s' ),
			array( '%d' )
		);

		update_option( 'last_data_updation', wp_date( 'Y-m-d H:i:s' ) );
		do_action( 'hostlinks_event_updated' );
		if ( class_exists( 'HMO_REST', false ) && is_callable( array( 'HMO_REST', 'flush_public_events_cache' ) ) ) {
			HMO_REST::flush_public_events_cache();
		}

		wp_send_json_success(
			array(
				'eve_host_url'     => $host,
				'eve_roster_url'   => $roster,
				'eve_trainer_url'  => $reg,
				'eve_web_url'      => $web,
				'eve_email_url'    => $email,
				'eve_zoom_time'    => $zoom_tm,
				'eve_links_ignore' => $ignore_json,
			)
		);
	}

	/**
	 * Active events (same window as CVENT Sync list) with cvent_match_status = needs_review.
	 */
	public static function count_cvent_needs_review(): int {
		global $wpdb;
		$tbl    = $wpdb->prefix . 'event_details_list';
		$mktr   = $wpdb->prefix . 'event_marketer';
		$cutoff = gmdate( 'Y-m-d', strtotime( '-60 days' ) );

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*)
				 FROM `{$tbl}` edl
				 LEFT JOIN `{$mktr}` m ON m.event_marketer_id = edl.eve_marketer
				 WHERE edl.eve_status = 1
				   AND edl.eve_end >= %s
				   AND edl.cvent_match_status = %s
				   AND (
				     edl.cvent_allow_private = 1
				     OR (
				       (m.event_marketer_name IS NULL OR UPPER(m.event_marketer_name) != 'PRIVATE')
				       AND UPPER(edl.eve_location) NOT LIKE '%%|PRIVATE%%'
				       AND UPPER(edl.eve_location) NOT LIKE '%%| PRIVATE%%'
				     )
				   )",
				$cutoff,
				'needs_review'
			)
		);
	}

	/**
	 * Handle "Add New Event" / "Save to Hostlinks" (queue convert) before any admin output.
	 */
	public function process_event_add_form() {
		if ( empty( $_POST['hl_add_event_submit'] ) ) {
			return;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( ! isset( $_GET['add_event'] ) && ! isset( $_GET['add_cvent'] ) && ! isset( $_GET['add_request'] ) && ! isset( $_GET['copy_event'] ) ) {
			return;
		}
		if ( ! defined( 'HOSTLINKS_EVENT_FORM_PROCESS_ONLY' ) ) {
			define( 'HOSTLINKS_EVENT_FORM_PROCESS_ONLY', true );
		}
		require HOSTLINKS_PLUGIN_DIR . 'admin/edit-event.php';
	}

	public function register_menus() {
		// ── HOSTLINKS (top-level parent) ──────────────────────────────────────
		add_menu_page(
			'Hostlinks',
			'Hostlinks',
			'manage_options',
			'booking-menu',
			array( $this, 'page_events' ),
			HOSTLINKS_PLUGIN_URL . 'assets/images/booking.png'
		);

		// The first submenu entry replaces the auto-generated duplicate of the parent
		add_submenu_page( 'booking-menu', 'Events',          'Events',          'manage_options', 'booking-menu',              array( $this, 'page_events' ) );
		add_submenu_page( 'booking-menu', 'Add New Event',   'Add New Event',   'manage_options', 'admin.php?page=booking-menu&add_event=1' );

		$review_count = self::count_cvent_needs_review();
		$sync_label   = 'CVENT Sync';
		if ( $review_count > 0 ) {
			$sync_label .= ' <span class="awaiting-mod update-plugins" style="margin-left:4px;">'
				. esc_html( (string) $review_count ) . '</span>';
		}
		add_submenu_page( 'booking-menu', 'CVENT Sync', $sync_label, 'manage_options', 'cvent-sync', array( $this, 'page_cvent_sync' ) );

		// New CVENT Events — show a badge count when new events are waiting.
		$new_count  = (int) get_option( 'hostlinks_cvent_new_count', 0 );
		$new_label  = 'New CVENT Events';
		if ( $new_count > 0 ) {
			$new_label .= ' <span class="awaiting-mod update-plugins" style="margin-left:4px;">'
				. esc_html( $new_count ) . '</span>';
		}
		add_submenu_page( 'booking-menu', 'New CVENT Events', $new_label,      'manage_options', 'cvent-new-events',          array( $this, 'page_cvent_new_events' ) );

		// New Event Queue — sits right after New CVENT Events. Slug preserved
		// as hostlinks-event-requests for URL backward compatibility.
		global $wpdb;
		$req_count = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$wpdb->prefix}hostlinks_event_requests WHERE request_status = %s",
			'new'
		) );
		$req_label = 'New Event Queue';
		if ( $req_count > 0 ) {
			$req_label .= ' <span class="awaiting-mod update-plugins" style="margin-left:4px;">'
				. esc_html( $req_count ) . '</span>';
		}
		add_submenu_page( 'booking-menu', 'New Event Queue', $req_label, 'manage_options', 'hostlinks-event-requests', array( $this, 'page_event_requests' ) );

		// Settings just above Plugin Info
		add_submenu_page( 'booking-menu', 'Settings',        'Settings',        'manage_options', 'hostlinks-settings',        array( $this, 'page_settings' ) );
		add_submenu_page( 'booking-menu', 'Plugin Info',     'Plugin Info',     'manage_options', 'hostlinks-plugin-info',     array( $this, 'page_plugin_info' ) );

		// Hidden pages — registered with null parent so they are NEVER shown in the menu
		// but remain accessible via direct URL (e.g. when included from the Settings tabs).
		add_submenu_page( null, 'Type Settings',          'Type Settings',          'manage_options', 'types-menu',                       array( $this, 'page_types' ) );
		add_submenu_page( null, 'Marketers',              'Marketers',              'manage_options', 'marketer-menu',                    array( $this, 'page_marketer' ) );
		add_submenu_page( null, 'Instructors',            'Instructors',            'manage_options', 'istructor-menu',                   array( $this, 'page_instructor' ) );
		add_submenu_page( null, 'Import / Export',        'Import / Export',        'manage_options', 'hostlinks-import-export',          array( $this, 'page_import_export' ) );
		add_submenu_page( null, 'CVENT Settings',         'CVENT Settings',         'manage_options', 'cvent-settings',                   array( $this, 'page_cvent_settings' ) );
		add_submenu_page( null, 'Event Request Settings', 'Event Request Settings', 'manage_options', 'hostlinks-event-request-settings', array( $this, 'page_event_request_settings' ) );
		add_submenu_page( null, 'User Access',            'User Access',            'manage_options', 'hostlinks-user-access',            array( $this, 'page_user_access' ) );
		add_submenu_page( null, 'Event Roster',           'Event Roster',           'manage_options', 'hostlinks-roster',                 array( $this, 'page_roster' ) );
	}

	public function page_events() {
		include HOSTLINKS_PLUGIN_DIR . 'admin/booking.php';
	}

	public function page_types() {
		include HOSTLINKS_PLUGIN_DIR . 'admin/type-menu.php';
	}

	public function page_marketer() {
		include HOSTLINKS_PLUGIN_DIR . 'admin/marketer-menu.php';
	}

	public function page_instructor() {
		include HOSTLINKS_PLUGIN_DIR . 'admin/instructor-menu.php';
	}

	public function page_import_export() {
		include HOSTLINKS_PLUGIN_DIR . 'admin/import-export.php';
	}

	public function page_cvent_sync() {
		include HOSTLINKS_PLUGIN_DIR . 'admin/cvent-sync.php';
	}

	public function page_cvent_settings() {
		include HOSTLINKS_PLUGIN_DIR . 'admin/cvent-settings.php';
	}

	public function page_event_requests() {
		include HOSTLINKS_PLUGIN_DIR . 'admin/event-requests.php';
	}

	public function page_event_request_settings() {
		include HOSTLINKS_PLUGIN_DIR . 'admin/event-request-settings.php';
	}

	public function page_user_access() {
		include HOSTLINKS_PLUGIN_DIR . 'admin/user-access.php';
	}

	public function page_settings() {
		include HOSTLINKS_PLUGIN_DIR . 'admin/settings.php';
	}

	public function page_plugin_info() {
		include HOSTLINKS_PLUGIN_DIR . 'admin/plugin-info.php';
	}

	public function page_cvent_new_events() {
		include HOSTLINKS_PLUGIN_DIR . 'admin/cvent-new-events.php';
	}

	public function page_roster() {
		include HOSTLINKS_PLUGIN_DIR . 'admin/roster.php';
	}

	/**
	 * Force Settings and Plugin Info to always be the last two items in the
	 * Hostlinks submenu, regardless of registration order quirks.
	 * Runs at priority 9999 so it fires after all other plugins and our own
	 * register_menus() have finished.
	 */
	public function reorder_menus() {
		global $submenu;
		if ( empty( $submenu['booking-menu'] ) ) {
			return;
		}

		$pinned_slugs = array( 'hostlinks-settings', 'hostlinks-plugin-info' );
		$pinned       = array();

		foreach ( $submenu['booking-menu'] as $key => $item ) {
			if ( in_array( $item[2], $pinned_slugs, true ) ) {
				$pinned[ $item[2] ] = $item;
				unset( $submenu['booking-menu'][ $key ] );
			}
		}

		// Re-index remaining items
		$submenu['booking-menu'] = array_values( $submenu['booking-menu'] );

		// Append in desired order: Settings → Plugin Info
		foreach ( $pinned_slugs as $slug ) {
			if ( isset( $pinned[ $slug ] ) ) {
				$submenu['booking-menu'][] = $pinned[ $slug ];
			}
		}
	}

	/**
	 * Top admin bar alert when CVENT matches need manual review.
	 *
	 * @param WP_Admin_Bar $wp_admin_bar
	 */
	public function admin_bar_cvent_review( $wp_admin_bar ) {
		if ( ! current_user_can( 'manage_options' ) || ! is_admin_bar_showing() ) {
			return;
		}
		$count = self::count_cvent_needs_review();
		if ( $count <= 0 ) {
			return;
		}

		$wp_admin_bar->add_node(
			array(
				'id'    => 'hostlinks-cvent-sync-review',
				'title' => sprintf(
					'CVENT Sync Review <span class="hostlinks-ab-count">%s</span>',
					esc_html( (string) $count )
				),
				'href'  => admin_url( 'admin.php?page=cvent-sync&review=1' ),
				'meta'  => array(
					'title' => sprintf(
						/* translators: %d: number of events */
						_n(
							'%d CVENT match needs manual review',
							'%d CVENT matches need manual review',
							$count,
							'hostlinks'
						),
						$count
					),
				),
			)
		);
	}

	/**
	 * Circle badge styling for the admin-bar CVENT Sync Review item.
	 */
	public function admin_bar_cvent_review_css() {
		if ( ! is_admin_bar_showing() || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		?>
		<style id="hostlinks-ab-cvent-review">
		#wpadminbar #wp-admin-bar-hostlinks-cvent-sync-review > .ab-item {
			background: #d63638 !important;
			color: #fff !important;
		}
		#wpadminbar #wp-admin-bar-hostlinks-cvent-sync-review:hover > .ab-item {
			background: #b32d2e !important;
			color: #fff !important;
		}
		#wpadminbar #wp-admin-bar-hostlinks-cvent-sync-review .hostlinks-ab-count {
			display: inline-block;
			min-width: 1.1em;
			padding: 0 6px;
			margin-left: 6px;
			border-radius: 10px;
			background: #fff;
			color: #d63638;
			font-size: 11px;
			font-weight: 700;
			line-height: 1.6;
			vertical-align: 1px;
		}
		</style>
		<?php
	}

	/**
	 * Show an admin notice on all admin pages when new CVENT events are detected.
	 * The notice links to the New CVENT Events review page.
	 */
	public function new_events_notice() {
		$count = (int) get_option( 'hostlinks_cvent_new_count', 0 );
		if ( $count <= 0 ) {
			return;
		}
		// Only show on Hostlinks admin pages (and the dashboard) to avoid noise.
		$screen = get_current_screen();
		if ( ! $screen ) {
			return;
		}
		// Suppress on the New CVENT Events page itself (already has results there).
		if ( false !== strpos( $screen->id, 'cvent-new-events' ) ) {
			return;
		}
		$url = admin_url( 'admin.php?page=cvent-new-events' );
		printf(
			'<div class="notice notice-warning"><p><strong>Hostlinks:</strong> %s <a href="%s">Review →</a></p></div>',
			sprintf(
				esc_html(
					_n(
						'%d new CVENT event detected that is not in Hostlinks.',
						'%d new CVENT events detected that are not in Hostlinks.',
						$count,
						'hostlinks'
					)
				),
				$count
			),
			esc_url( $url )
		);
	}
}

new Hostlinks_Admin_Menus();
