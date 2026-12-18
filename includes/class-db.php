<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Hostlinks_DB {

	/**
	 * Run dbDelta only when the stored schema version is behind HOSTLINKS_DB_VERSION.
	 * Called on 'plugins_loaded' so it fires after every plugin update, not just activation.
	 */
	/**
	 * Ensure the event_type_abbr column exists on wp_event_type.
	 * Idempotent: checks first, only ALTERs if missing. Safe to call on every load.
	 *
	 * This exists as a standalone helper because maybe_upgrade() used to
	 * bump hostlinks_db_version regardless of whether individual ALTERs
	 * succeeded, leaving sites with the option advanced but the column
	 * missing. Calling this outside the version gate prevents that class of
	 * stuck state for this specific column.
	 */
	public static function ensure_event_type_abbr_column() {
		global $wpdb;
		$tbl     = $wpdb->prefix . 'event_type';
		$has_col = ! empty( $wpdb->get_col( $wpdb->prepare( "SHOW COLUMNS FROM `{$tbl}` LIKE %s", 'event_type_abbr' ) ) );
		if ( ! $has_col ) {
			$wpdb->query( "ALTER TABLE `{$tbl}` ADD `event_type_abbr` varchar(20) NOT NULL DEFAULT ''" );
		}
	}

	/**
	 * Ensure eve_exclude_month_totals exists. Runs even when the stored DB
	 * version is already current, so existing sites pick the column up.
	 */
	public static function ensure_exclude_month_totals_column() {
		global $wpdb;
		$tbl     = $wpdb->prefix . 'event_details_list';
		$has_col = ! empty( $wpdb->get_col( $wpdb->prepare( "SHOW COLUMNS FROM `{$tbl}` LIKE %s", 'eve_exclude_month_totals' ) ) );
		if ( ! $has_col ) {
			$wpdb->query( "ALTER TABLE `{$tbl}` ADD `eve_exclude_month_totals` tinyint(1) NOT NULL DEFAULT 0" );
		}
	}

	public static function maybe_upgrade() {
		// Always self-heal the event_type_abbr column — cheap SHOW COLUMNS
		// check, runs even when the stored DB version is already at target.
		self::ensure_event_type_abbr_column();
		self::ensure_exclude_month_totals_column();

		$installed = get_option( 'hostlinks_db_version', '0' );
		if ( ! version_compare( $installed, HOSTLINKS_DB_VERSION, '<' ) ) {
			return;
		}

		global $wpdb;

		// Suppress error output so a failed query never prints to the browser
		// before headers are sent (which cascades into cookie/redirect failures).
		$prev_suppress = $wpdb->suppress_errors( true );

		// v1.1 — rename misspelled column BEFORE dbDelta runs.
		// Running dbDelta first caused it to ADD eve_trainer_url as a new column
		// while eve_trainner_url still existed, then the CHANGE failed with
		// "Duplicate column name". Three states are handled:
		//   old only  → CHANGE (normal rename)
		//   both      → DROP old (recovery: dbDelta already added the new column)
		//   new only  → nothing to do (already migrated)
		if ( version_compare( $installed, '1.1', '<' ) ) {
			$table   = $wpdb->prefix . 'event_details_list';
			$has_old = ! empty( $wpdb->get_col( $wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", 'eve_trainner_url' ) ) );
			$has_new = ! empty( $wpdb->get_col( $wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", 'eve_trainer_url' ) ) );

			if ( $has_old && ! $has_new ) {
				$wpdb->query( "ALTER TABLE `{$table}` CHANGE `eve_trainner_url` `eve_trainer_url` text NOT NULL DEFAULT ''" );
			} elseif ( $has_old && $has_new ) {
				// Both columns exist: the broken state. Drop the misspelled one.
				$wpdb->query( "ALTER TABLE `{$table}` DROP COLUMN `eve_trainner_url`" );
			}
		}

		// v1.5 — rename eve_sign_in_url → eve_web_url.
		// Same three-state guard used for the v1.1 trainer URL rename.
		if ( version_compare( $installed, '1.5', '<' ) ) {
			$table   = $wpdb->prefix . 'event_details_list';
			$has_old = ! empty( $wpdb->get_col( $wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", 'eve_sign_in_url' ) ) );
			$has_new = ! empty( $wpdb->get_col( $wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", 'eve_web_url' ) ) );

			if ( $has_old && ! $has_new ) {
				$wpdb->query( "ALTER TABLE `{$table}` CHANGE `eve_sign_in_url` `eve_web_url` text NOT NULL DEFAULT ''" );
			} elseif ( $has_old && $has_new ) {
				$wpdb->query( "ALTER TABLE `{$table}` DROP COLUMN `eve_sign_in_url`" );
			}
		}

		// v1.6 — add eve_public_hide and eve_zoom_time columns.
		if ( version_compare( $installed, '1.6', '<' ) ) {
			$table = $wpdb->prefix . 'event_details_list';
			if ( empty( $wpdb->get_col( $wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", 'eve_public_hide' ) ) ) ) {
				$wpdb->query( "ALTER TABLE `{$table}` ADD `eve_public_hide` tinyint(1) NOT NULL DEFAULT 0" );
			}
			if ( empty( $wpdb->get_col( $wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", 'eve_zoom_time' ) ) ) ) {
				$wpdb->query( "ALTER TABLE `{$table}` ADD `eve_zoom_time` varchar(50) NOT NULL DEFAULT ''" );
			}
		}

	// v2.2 — add eve_email_url column to event_details_list.
	if ( version_compare( $installed, '2.2', '<' ) ) {
		$tbl      = $wpdb->prefix . 'event_details_list';
		$existing = $wpdb->get_col( "SHOW COLUMNS FROM `{$tbl}`", 0 );
		if ( ! in_array( 'eve_email_url', $existing, true ) ) {
			$wpdb->query( "ALTER TABLE `{$tbl}` ADD `eve_email_url` text NOT NULL DEFAULT ''" );
		}
	}

	// v2.4 — add event_type_abbr column to event_type for a compact label on the event list.
	if ( version_compare( $installed, '2.4', '<' ) ) {
		$tbl      = $wpdb->prefix . 'event_type';
		$existing = $wpdb->get_col( "SHOW COLUMNS FROM `{$tbl}`", 0 );
		if ( ! in_array( 'event_type_abbr', $existing, true ) ) {
			$wpdb->query( "ALTER TABLE `{$tbl}` ADD `event_type_abbr` varchar(20) NOT NULL DEFAULT ''" );
		}
	}

	// v2.5 — create hostlinks_cvent_sync_log for per-sync registration snapshots.
	// dbDelta handles CREATE TABLE idempotently, so no SHOW TABLES guard needed.
	if ( version_compare( $installed, '2.5', '<' ) ) {
		self::create_tables();
	}

	// v2.6 — last CVENT-managed host_name so staff edits are not overwritten on sync.
	if ( version_compare( $installed, '2.6', '<' ) ) {
		$tbl      = $wpdb->prefix . 'event_details_list';
		$existing = $wpdb->get_col( "SHOW COLUMNS FROM `{$tbl}`", 0 );
		if ( ! in_array( 'cvent_host_name', $existing, true ) ) {
			$wpdb->query( "ALTER TABLE `{$tbl}` ADD `cvent_host_name` varchar(255) NOT NULL DEFAULT '' AFTER `host_name`" );
		}
	}

	// v2.7 — session-code filter so one CVENT event can feed multiple Hostlinks rows.
	if ( version_compare( $installed, '2.7', '<' ) ) {
		$tbl      = $wpdb->prefix . 'event_details_list';
		$existing = $wpdb->get_col( "SHOW COLUMNS FROM `{$tbl}`", 0 );
		if ( ! in_array( 'cvent_session_code', $existing, true ) ) {
			$wpdb->query( "ALTER TABLE `{$tbl}` ADD `cvent_session_code` varchar(100) NOT NULL DEFAULT '' AFTER `cvent_event_id`" );
		}
		if ( ! in_array( 'cvent_session_id', $existing, true ) ) {
			$wpdb->query( "ALTER TABLE `{$tbl}` ADD `cvent_session_id` varchar(100) NOT NULL DEFAULT '' AFTER `cvent_session_code`" );
		}
	}

	// v2.8 — allow rare PRIVATE workshops to opt into CVENT registration sync.
	if ( version_compare( $installed, '2.8', '<' ) ) {
		$tbl      = $wpdb->prefix . 'event_details_list';
		$existing = $wpdb->get_col( "SHOW COLUMNS FROM `{$tbl}`", 0 );
		if ( ! in_array( 'cvent_allow_private', $existing, true ) ) {
			$wpdb->query( "ALTER TABLE `{$tbl}` ADD `cvent_allow_private` tinyint(1) NOT NULL DEFAULT 0 AFTER `cvent_match_status`" );
		}
	}

	// v2.9 — per-attendee CVENT order dates for daily signup reporting.
	if ( version_compare( $installed, '2.9', '<' ) ) {
		self::create_tables();
	}

	// v2.11 — per-event ignored empty links (Events list Links mark).
	if ( version_compare( $installed, '2.11', '<' ) ) {
		$tbl      = $wpdb->prefix . 'event_details_list';
		$existing = $wpdb->get_col( "SHOW COLUMNS FROM `{$tbl}`", 0 );
		if ( is_array( $existing ) && ! in_array( 'eve_links_ignore', $existing, true ) ) {
			$wpdb->query( "ALTER TABLE `{$tbl}` ADD `eve_links_ignore` varchar(255) NOT NULL DEFAULT '' AFTER `eve_email_url`" );
		}
	}

	// v2.10 — registrant name/email/company on order_regs for Daily Totals drill-down.
	if ( version_compare( $installed, '2.10', '<' ) ) {
		$tbl      = $wpdb->prefix . 'hostlinks_cvent_order_regs';
		$existing = $wpdb->get_col( "SHOW COLUMNS FROM `{$tbl}`", 0 );
		if ( is_array( $existing ) ) {
			$cols = array(
				'first_name' => "varchar(100) NOT NULL DEFAULT ''",
				'last_name'  => "varchar(100) NOT NULL DEFAULT ''",
				'email'      => "varchar(255) NOT NULL DEFAULT ''",
				'company'    => "varchar(255) NOT NULL DEFAULT ''",
			);
			foreach ( $cols as $col => $definition ) {
				if ( ! in_array( $col, $existing, true ) ) {
					$wpdb->query( "ALTER TABLE `{$tbl}` ADD `{$col}` {$definition}" );
				}
			}
		} else {
			self::create_tables();
		}
	}

	// v2.1 — add venue, additional details, host contacts, and hotels columns to event_details_list.
	if ( version_compare( $installed, '2.1', '<' ) ) {
		$tbl      = $wpdb->prefix . 'event_details_list';
		$existing = $wpdb->get_col( "SHOW COLUMNS FROM `{$tbl}`", 0 );
		$v21_cols = array(
			'host_name'            => "varchar(255) NOT NULL DEFAULT ''",
			'displayed_as'         => "varchar(500) NOT NULL DEFAULT ''",
			'location_name'        => "varchar(255) NOT NULL DEFAULT ''",
			'street_address_1'     => "varchar(255) NOT NULL DEFAULT ''",
			'street_address_2'     => "varchar(255) NOT NULL DEFAULT ''",
			'street_address_3'     => "varchar(255) NOT NULL DEFAULT ''",
			'city'                 => "varchar(100) NOT NULL DEFAULT ''",
			'state'                => "varchar(100) NOT NULL DEFAULT ''",
			'zip_code'             => "varchar(20)  NOT NULL DEFAULT ''",
			'special_instructions' => "text NOT NULL DEFAULT ''",
			'parking_file_url'     => "varchar(1000) NOT NULL DEFAULT ''",
			'custom_email_intro'   => "text NOT NULL DEFAULT ''",
			'host_contacts'        => "text NOT NULL DEFAULT ''",
			'hotels'               => "text NOT NULL DEFAULT ''",
			'max_attendees'        => 'int(11) DEFAULT NULL',
		);
		foreach ( $v21_cols as $col => $definition ) {
			if ( ! in_array( $col, $existing, true ) ) {
				$wpdb->query( "ALTER TABLE `{$tbl}` ADD `{$col}` {$definition}" );
			}
		}
	}

	// v1.9 — add shipping detail columns to both event_details_list and hostlinks_event_requests.
	// v2.0 — add contact detail columns to event_marketer.
	if ( version_compare( $installed, '2.0', '<' ) ) {
			$tbl        = $wpdb->prefix . 'event_marketer';
			$existing   = $wpdb->get_col( "SHOW COLUMNS FROM `{$tbl}`", 0 );
			$mkt_cols   = array(
				'marketer_full_name' => "varchar(255) NOT NULL DEFAULT ''",
				'marketer_company'   => "varchar(255) NOT NULL DEFAULT ''",
				'marketer_phone'     => "varchar(50)  NOT NULL DEFAULT ''",
				'marketer_email'     => "varchar(255) NOT NULL DEFAULT ''",
			);
			foreach ( $mkt_cols as $col => $definition ) {
				if ( ! in_array( $col, $existing, true ) ) {
					$wpdb->query( "ALTER TABLE `{$tbl}` ADD `{$col}` {$definition}" );
				}
			}
		}

		if ( version_compare( $installed, '1.9', '<' ) ) {
			$ship_cols = array(
				'ship_name'      => "varchar(255) NOT NULL DEFAULT ''",
				'ship_email'     => "varchar(255) NOT NULL DEFAULT ''",
				'ship_phone'     => "varchar(50)  NOT NULL DEFAULT ''",
				'ship_address_1' => "varchar(255) NOT NULL DEFAULT ''",
				'ship_address_2' => "varchar(255) NOT NULL DEFAULT ''",
				'ship_address_3' => "varchar(255) NOT NULL DEFAULT ''",
				'ship_city'      => "varchar(100) NOT NULL DEFAULT ''",
				'ship_state'     => "varchar(100) NOT NULL DEFAULT ''",
				'ship_zip'       => "varchar(20)  NOT NULL DEFAULT ''",
				'ship_workbooks' => 'int(11) DEFAULT NULL',
				'ship_notes'     => "text NOT NULL DEFAULT ''",
			);
			foreach ( array(
				$wpdb->prefix . 'event_details_list',
				$wpdb->prefix . 'hostlinks_event_requests',
			) as $tbl ) {
				$existing = $wpdb->get_col( "SHOW COLUMNS FROM `{$tbl}`", 0 );
				foreach ( $ship_cols as $col => $definition ) {
					if ( ! in_array( $col, $existing, true ) ) {
						$wpdb->query( "ALTER TABLE `{$tbl}` ADD `{$col}` {$definition}" );
					}
				}
			}
		}

		// v1.8 — add eve_created_at to event_details_list to track when each event was added.
		if ( version_compare( $installed, '1.8', '<' ) ) {
			$table = $wpdb->prefix . 'event_details_list';
			if ( empty( $wpdb->get_col( $wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", 'eve_created_at' ) ) ) ) {
				$wpdb->query( "ALTER TABLE `{$table}` ADD `eve_created_at` datetime DEFAULT NULL AFTER `eve_status`" );
			}
		}

		// v1.7 — add new event request columns for form redesign.
		if ( version_compare( $installed, '1.7', '<' ) ) {
			$table = $wpdb->prefix . 'hostlinks_event_requests';
			$cols  = $wpdb->get_col( "SHOW COLUMNS FROM `{$table}`", 0 );
			if ( ! in_array( 'submission_group',     $cols, true ) ) {
				$wpdb->query( "ALTER TABLE `{$table}` ADD `submission_group` varchar(36) NOT NULL DEFAULT '' AFTER `id`" );
			}
			if ( ! in_array( 'displayed_as',         $cols, true ) ) {
				$wpdb->query( "ALTER TABLE `{$table}` ADD `displayed_as` varchar(500) NOT NULL DEFAULT '' AFTER `host_name`" );
			}
			if ( ! in_array( 'street_address_3',     $cols, true ) ) {
				$wpdb->query( "ALTER TABLE `{$table}` ADD `street_address_3` varchar(255) NOT NULL DEFAULT '' AFTER `street_address_2`" );
			}
			if ( ! in_array( 'special_instructions', $cols, true ) ) {
				$wpdb->query( "ALTER TABLE `{$table}` ADD `special_instructions` text NOT NULL DEFAULT '' AFTER `zip_code`" );
			}
			if ( ! in_array( 'parking_file_url',     $cols, true ) ) {
				$wpdb->query( "ALTER TABLE `{$table}` ADD `parking_file_url` varchar(1000) NOT NULL DEFAULT '' AFTER `special_instructions`" );
			}
			if ( ! in_array( 'custom_email_intro',   $cols, true ) ) {
				$wpdb->query( "ALTER TABLE `{$table}` ADD `custom_email_intro` text NOT NULL DEFAULT '' AFTER `parking_file_url`" );
			}
		}

		// Now run dbDelta — sees the correct schema and makes no conflicting changes.
		self::create_tables();

		$wpdb->suppress_errors( $prev_suppress );

		update_option( 'hostlinks_db_version', HOSTLINKS_DB_VERSION );
	}

	public static function create_tables() {
		global $wpdb;
		$charset_collate = $wpdb->get_charset_collate();
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$sql = "CREATE TABLE {$wpdb->prefix}event_details_list (
			eve_id bigint(20) NOT NULL AUTO_INCREMENT,
			eve_location varchar(255) NOT NULL DEFAULT '',
			eve_paid int(11) NOT NULL DEFAULT 0,
			eve_free int(11) NOT NULL DEFAULT 0,
			eve_start date DEFAULT NULL,
			eve_end date DEFAULT NULL,
			eve_type int(11) NOT NULL DEFAULT 0,
			eve_zoom varchar(10) NOT NULL DEFAULT '',
			eve_marketer int(11) NOT NULL DEFAULT 0,
			eve_host_url text NOT NULL,
			eve_roster_url text NOT NULL,
			eve_trainer_url text NOT NULL,
			eve_web_url text NOT NULL,
			eve_zoom_time varchar(50) NOT NULL DEFAULT '',
			eve_public_hide tinyint(1) NOT NULL DEFAULT 0,
			eve_exclude_month_totals tinyint(1) NOT NULL DEFAULT 0,
			eve_instructor int(11) NOT NULL DEFAULT 0,
			eve_tot_date varchar(100) NOT NULL DEFAULT '',
			eve_status tinyint(1) NOT NULL DEFAULT 1,
			eve_created_at datetime DEFAULT NULL,
			cvent_event_id varchar(100) DEFAULT NULL,
			cvent_session_code varchar(100) NOT NULL DEFAULT '',
			cvent_session_id varchar(100) NOT NULL DEFAULT '',
			cvent_event_title varchar(500) DEFAULT NULL,
			cvent_event_start_utc datetime DEFAULT NULL,
			cvent_match_score tinyint unsigned DEFAULT NULL,
			cvent_match_status varchar(20) DEFAULT 'unlinked',
			cvent_allow_private tinyint(1) NOT NULL DEFAULT 0,
			cvent_last_synced datetime DEFAULT NULL,
			cvent_staleness_hash varchar(64) DEFAULT NULL,
			cvent_prev_paid int(11) DEFAULT NULL,
			cvent_prev_free int(11) DEFAULT NULL,
			ship_name      varchar(255) NOT NULL DEFAULT '',
			ship_email     varchar(255) NOT NULL DEFAULT '',
			ship_phone     varchar(50)  NOT NULL DEFAULT '',
			ship_address_1 varchar(255) NOT NULL DEFAULT '',
			ship_address_2 varchar(255) NOT NULL DEFAULT '',
			ship_address_3 varchar(255) NOT NULL DEFAULT '',
			ship_city      varchar(100) NOT NULL DEFAULT '',
			ship_state     varchar(100) NOT NULL DEFAULT '',
			ship_zip       varchar(20)  NOT NULL DEFAULT '',
			ship_workbooks int(11) DEFAULT NULL,
			ship_notes     text NOT NULL DEFAULT '',
			eve_email_url  text NOT NULL DEFAULT '',
			eve_links_ignore varchar(255) NOT NULL DEFAULT '',
			host_name            varchar(255) NOT NULL DEFAULT '',
			cvent_host_name      varchar(255) NOT NULL DEFAULT '',
			displayed_as         varchar(500) NOT NULL DEFAULT '',
			location_name        varchar(255) NOT NULL DEFAULT '',
			street_address_1     varchar(255) NOT NULL DEFAULT '',
			street_address_2     varchar(255) NOT NULL DEFAULT '',
			street_address_3     varchar(255) NOT NULL DEFAULT '',
			city                 varchar(100) NOT NULL DEFAULT '',
			state                varchar(100) NOT NULL DEFAULT '',
			zip_code             varchar(20)  NOT NULL DEFAULT '',
			special_instructions text NOT NULL DEFAULT '',
			parking_file_url     varchar(1000) NOT NULL DEFAULT '',
			custom_email_intro   text NOT NULL DEFAULT '',
			host_contacts        text NOT NULL DEFAULT '',
			hotels               text NOT NULL DEFAULT '',
			max_attendees        int(11) DEFAULT NULL,
			PRIMARY KEY  (eve_id)
		) $charset_collate;";
		dbDelta( $sql );

		$sql = "CREATE TABLE {$wpdb->prefix}event_type (
			event_type_id bigint(20) NOT NULL AUTO_INCREMENT,
			event_type_name varchar(255) NOT NULL DEFAULT '',
			event_type_abbr varchar(20) NOT NULL DEFAULT '',
			event_type_color varchar(50) NOT NULL DEFAULT '',
			event_type_status tinyint(1) NOT NULL DEFAULT 1,
			PRIMARY KEY  (event_type_id)
		) $charset_collate;";
		dbDelta( $sql );

		$sql = "CREATE TABLE {$wpdb->prefix}event_marketer (
			event_marketer_id bigint(20) NOT NULL AUTO_INCREMENT,
			event_marketer_name varchar(255) NOT NULL DEFAULT '',
			event_marketer_status tinyint(1) NOT NULL DEFAULT 1,
			marketer_full_name varchar(255) NOT NULL DEFAULT '',
			marketer_company varchar(255) NOT NULL DEFAULT '',
			marketer_phone varchar(50) NOT NULL DEFAULT '',
			marketer_email varchar(255) NOT NULL DEFAULT '',
			PRIMARY KEY  (event_marketer_id)
		) $charset_collate;";
		dbDelta( $sql );

		$sql = "CREATE TABLE {$wpdb->prefix}event_instructor (
			event_instructor_id bigint(20) NOT NULL AUTO_INCREMENT,
			event_instructor_name varchar(255) NOT NULL DEFAULT '',
			event_instructor_status tinyint(1) NOT NULL DEFAULT 1,
			PRIMARY KEY  (event_instructor_id)
		) $charset_collate;";
		dbDelta( $sql );

		// CVENT sync log — one row per sync per event for registration rate tracking.
		$sql = "CREATE TABLE {$wpdb->prefix}hostlinks_cvent_sync_log (
			id bigint(20) NOT NULL AUTO_INCREMENT,
			eve_id bigint(20) NOT NULL,
			synced_at datetime NOT NULL,
			paid int(11) NOT NULL DEFAULT 0,
			free int(11) NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			KEY eve_id (eve_id),
			KEY synced_at (synced_at)
		) $charset_collate;";
		dbDelta( $sql );

		// Per-attendee order dates from CVENT sync (for Daily Totals by signup day).
		$sql = "CREATE TABLE {$wpdb->prefix}hostlinks_cvent_order_regs (
			id bigint(20) NOT NULL AUTO_INCREMENT,
			eve_id bigint(20) NOT NULL,
			attendee_id varchar(100) NOT NULL DEFAULT '',
			order_date date NOT NULL,
			is_paid tinyint(1) NOT NULL DEFAULT 1,
			first_name varchar(100) NOT NULL DEFAULT '',
			last_name varchar(100) NOT NULL DEFAULT '',
			email varchar(255) NOT NULL DEFAULT '',
			company varchar(255) NOT NULL DEFAULT '',
			synced_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY eve_attendee (eve_id,attendee_id),
			KEY order_date (order_date),
			KEY eve_id (eve_id)
		) $charset_collate;";
		dbDelta( $sql );

		// Event request intake table — stores pending requests separately from live events.
		$sql = "CREATE TABLE {$wpdb->prefix}hostlinks_event_requests (
			id bigint(20) NOT NULL AUTO_INCREMENT,
			submission_group varchar(36) NOT NULL DEFAULT '',
			request_status varchar(20) NOT NULL DEFAULT 'new',
			submitted_at datetime DEFAULT NULL,
			updated_at datetime DEFAULT NULL,
			event_title varchar(500) NOT NULL DEFAULT '',
			hostlinks_title varchar(500) NOT NULL DEFAULT '',
			description text NOT NULL DEFAULT '',
			custom_email_intro text NOT NULL DEFAULT '',
			category varchar(255) NOT NULL DEFAULT '',
			format varchar(50) NOT NULL DEFAULT '',
			timezone varchar(100) NOT NULL DEFAULT '',
			marketer varchar(255) NOT NULL DEFAULT '',
			trainer varchar(255) NOT NULL DEFAULT '',
			start_date date DEFAULT NULL,
			end_date date DEFAULT NULL,
			start_time varchar(20) NOT NULL DEFAULT '',
			end_time varchar(20) NOT NULL DEFAULT '',
			host_name varchar(255) NOT NULL DEFAULT '',
			displayed_as varchar(500) NOT NULL DEFAULT '',
			location_name varchar(255) NOT NULL DEFAULT '',
			street_address_1 varchar(255) NOT NULL DEFAULT '',
			street_address_2 varchar(255) NOT NULL DEFAULT '',
			street_address_3 varchar(255) NOT NULL DEFAULT '',
			city varchar(100) NOT NULL DEFAULT '',
			state varchar(100) NOT NULL DEFAULT '',
			zip_code varchar(20) NOT NULL DEFAULT '',
			special_instructions text NOT NULL DEFAULT '',
			parking_file_url varchar(1000) NOT NULL DEFAULT '',
			price decimal(10,2) DEFAULT NULL,
			max_attendees int(11) DEFAULT NULL,
			special_message text NOT NULL DEFAULT '',
			cc_emails text NOT NULL DEFAULT '',
			hotels text NOT NULL DEFAULT '',
			host_contacts text NOT NULL DEFAULT '',
			ship_name      varchar(255) NOT NULL DEFAULT '',
			ship_email     varchar(255) NOT NULL DEFAULT '',
			ship_phone     varchar(50)  NOT NULL DEFAULT '',
			ship_address_1 varchar(255) NOT NULL DEFAULT '',
			ship_address_2 varchar(255) NOT NULL DEFAULT '',
			ship_address_3 varchar(255) NOT NULL DEFAULT '',
			ship_city      varchar(100) NOT NULL DEFAULT '',
			ship_state     varchar(100) NOT NULL DEFAULT '',
			ship_zip       varchar(20)  NOT NULL DEFAULT '',
			ship_workbooks int(11) DEFAULT NULL,
			ship_notes     text NOT NULL DEFAULT '',
			PRIMARY KEY  (id)
		) $charset_collate;";
		dbDelta( $sql );
	}

	/**
	 * Return registration pace data for multiple events.
	 *
	 * Each entry contains:
	 *   avg          float  — registrations per day (first-to-latest sync window)
	 *   latest_total int    — most recent known paid+free count
	 *
	 * Returns null for events with fewer than 2 sync snapshots or less than
	 * 1 full day of history.
	 *
	 * @param int[] $eve_ids
	 * @return array<int, array{avg:float,latest_total:int}|null>
	 */
	public static function get_avg_daily_regs_bulk( array $eve_ids ): array {
		if ( empty( $eve_ids ) ) {
			return array();
		}
		global $wpdb;
		$tbl          = $wpdb->prefix . 'hostlinks_cvent_sync_log';
		$placeholders = implode( ',', array_fill( 0, count( $eve_ids ), '%d' ) );

		$rows = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			$wpdb->prepare(
				"SELECT eve_id, synced_at, paid + free AS total
				 FROM `{$tbl}`
				 WHERE eve_id IN ($placeholders)
				 ORDER BY eve_id ASC, synced_at ASC",
				...$eve_ids
			),
			ARRAY_A
		);

		$by_event = array();
		foreach ( $rows as $row ) {
			$eid = (int) $row['eve_id'];
			if ( ! isset( $by_event[ $eid ] ) ) {
				$by_event[ $eid ] = array( 'first' => $row, 'last' => $row );
			} else {
				$by_event[ $eid ]['last'] = $row;
			}
		}

		$tz     = wp_timezone();
		$result = array();
		foreach ( $by_event as $eid => $data ) {
			$first = $data['first'];
			$last  = $data['last'];

			if ( $first['synced_at'] === $last['synced_at'] ) {
				$result[ $eid ] = null;
				continue;
			}

			$dt1  = new DateTime( $first['synced_at'], $tz );
			$dt2  = new DateTime( $last['synced_at'], $tz );
			$days = (int) $dt1->diff( $dt2 )->days;

			if ( $days < 1 ) {
				$result[ $eid ] = null;
				continue;
			}

			$regs_added     = max( 0, (int) $last['total'] - (int) $first['total'] );
			$result[ $eid ] = array(
				'avg'          => round( $regs_added / $days, 2 ),
				'latest_total' => (int) $last['total'],
			);
		}

		return $result;
	}

	/**
	 * Replace stored CVENT order-date rows for one Hostlinks event.
	 *
	 * Each entry: attendee_id => [
	 *   order_date, is_paid, first_name?, last_name?, email?, company?
	 * ]
	 * Callers pass the full current set; cancelled attendees disappear on delete.
	 *
	 * @param int   $eve_id
	 * @param array $rows
	 */
	/**
	 * Stored order-reg identities for one Hostlinks event, keyed by attendee UUID.
	 *
	 * @return array<string,array{first_name:string,last_name:string,email:string,company:string}>
	 */
	public static function get_cvent_order_regs_for_event( int $eve_id ): array {
		global $wpdb;
		if ( $eve_id < 1 ) {
			return array();
		}

		$tbl  = $wpdb->prefix . 'hostlinks_cvent_order_regs';
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT attendee_id, first_name, last_name, email, company
				 FROM `{$tbl}`
				 WHERE eve_id = %d",
				$eve_id
			),
			ARRAY_A
		);

		$out = array();
		foreach ( (array) $rows as $row ) {
			$aid = (string) ( $row['attendee_id'] ?? '' );
			if ( $aid === '' ) {
				continue;
			}
			$out[ $aid ] = array(
				'first_name' => trim( (string) ( $row['first_name'] ?? '' ) ),
				'last_name'  => trim( (string) ( $row['last_name'] ?? '' ) ),
				'email'      => trim( (string) ( $row['email'] ?? '' ) ),
				'company'    => trim( (string) ( $row['company'] ?? '' ) ),
			);
		}
		return $out;
	}

	/**
	 * Best stored identity per attendee UUID (across events). Empty fields are skipped.
	 *
	 * @param array<int,string> $attendee_ids
	 * @return array<string,array{first_name:string,last_name:string,email:string,company:string}>
	 */
	public static function get_cvent_order_reg_identities( array $attendee_ids ): array {
		global $wpdb;
		$ids = array();
		foreach ( $attendee_ids as $id ) {
			$id = sanitize_text_field( (string) $id );
			if ( $id !== '' ) {
				$ids[ $id ] = $id;
			}
		}
		$ids = array_values( $ids );
		if ( empty( $ids ) ) {
			return array();
		}

		$tbl = $wpdb->prefix . 'hostlinks_cvent_order_regs';
		$out = array();
		foreach ( array_chunk( $ids, 200 ) as $chunk ) {
			$placeholders = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
			$sql          = "SELECT attendee_id, first_name, last_name, email, company
				 FROM `{$tbl}`
				 WHERE attendee_id IN ({$placeholders})
				 ORDER BY id DESC";
			$rows = $wpdb->get_results( $wpdb->prepare( $sql, ...$chunk ), ARRAY_A );

			foreach ( (array) $rows as $row ) {
				$aid   = (string) ( $row['attendee_id'] ?? '' );
				$ident = array(
					'first_name' => trim( (string) ( $row['first_name'] ?? '' ) ),
					'last_name'  => trim( (string) ( $row['last_name'] ?? '' ) ),
					'email'      => trim( (string) ( $row['email'] ?? '' ) ),
					'company'    => trim( (string) ( $row['company'] ?? '' ) ),
				);
				if ( $aid === '' || ( $ident['first_name'] === '' && $ident['last_name'] === '' && $ident['email'] === '' && $ident['company'] === '' ) ) {
					continue;
				}
				if ( ! isset( $out[ $aid ] ) ) {
					$out[ $aid ] = $ident;
					continue;
				}
				foreach ( array( 'first_name', 'last_name', 'email', 'company' ) as $k ) {
					if ( $out[ $aid ][ $k ] === '' && $ident[ $k ] !== '' ) {
						$out[ $aid ][ $k ] = $ident[ $k ];
					}
				}
			}
		}
		return $out;
	}

	public static function replace_cvent_order_regs( int $eve_id, array $rows ): void {
		global $wpdb;
		$tbl = $wpdb->prefix . 'hostlinks_cvent_order_regs';
		$wpdb->delete( $tbl, array( 'eve_id' => $eve_id ), array( '%d' ) );

		if ( empty( $rows ) ) {
			return;
		}

		$now = current_time( 'mysql' );
		foreach ( $rows as $attendee_id => $info ) {
			$attendee_id = sanitize_text_field( (string) $attendee_id );
			$order_date  = (string) ( $info['order_date'] ?? '' );
			if ( $attendee_id === '' || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $order_date ) ) {
				continue;
			}
			$wpdb->insert(
				$tbl,
				array(
					'eve_id'      => $eve_id,
					'attendee_id' => $attendee_id,
					'order_date'  => $order_date,
					'is_paid'     => ! empty( $info['is_paid'] ) ? 1 : 0,
					'first_name'  => sanitize_text_field( (string) ( $info['first_name'] ?? '' ) ),
					'last_name'   => sanitize_text_field( (string) ( $info['last_name'] ?? '' ) ),
					'email'       => sanitize_email( (string) ( $info['email'] ?? '' ) ),
					'company'     => sanitize_text_field( (string) ( $info['company'] ?? '' ) ),
					'synced_at'   => $now,
				),
				array( '%d', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s' )
			);
		}
	}

	/**
	 * Registrant rows for one order date (company-wide), for Daily Totals drill-down.
	 *
	 * When $enrich_blank is true, blank name/email rows are filled via CVENT
	 * GET /attendees/{id} and persisted (fixes rows synced before identity storage).
	 *
	 * @return array<int,array{name:string,email:string,company:string,event:string,paid:string,eve_id:int,cvent_event_id:string}>
	 */
	public static function get_order_regs_for_date( string $order_date, bool $enrich_blank = false ): array {
		global $wpdb;
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $order_date ) ) {
			return array();
		}

		$tbl = $wpdb->prefix . 'hostlinks_cvent_order_regs';
		$edl = $wpdb->prefix . 'event_details_list';

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT r.id, r.attendee_id, r.first_name, r.last_name, r.email, r.company, r.is_paid, r.eve_id,
				        e.eve_location, e.cvent_event_title, e.eve_start, e.cvent_event_id
				 FROM `{$tbl}` r
				 INNER JOIN `{$edl}` e ON e.eve_id = r.eve_id AND e.eve_status = '1'
				 WHERE r.order_date = %s
				 ORDER BY e.eve_location ASC, r.last_name ASC, r.first_name ASC",
				$order_date
			),
			ARRAY_A
		);

		$out = array();
		foreach ( (array) $rows as $row ) {
			$first = trim( (string) ( $row['first_name'] ?? '' ) );
			$last  = trim( (string) ( $row['last_name'] ?? '' ) );
			$email = trim( (string) ( $row['email'] ?? '' ) );
			$co    = trim( (string) ( $row['company'] ?? '' ) );

			if ( $enrich_blank && $first === '' && $last === '' && $email === ''
				&& ! empty( $row['attendee_id'] )
				&& class_exists( 'Hostlinks_CVENT_Sync', false ) ) {
				$ident = Hostlinks_CVENT_Sync::fill_missing_attendee_identity(
					(string) $row['attendee_id'],
					array(
						'first_name' => $first,
						'last_name'  => $last,
						'email'      => $email,
						'company'    => $co,
					)
				);
				if ( $ident['first_name'] !== '' || $ident['last_name'] !== '' || $ident['email'] !== '' || $ident['company'] !== '' ) {
					$first = $ident['first_name'];
					$last  = $ident['last_name'];
					$email = $ident['email'];
					$co    = $ident['company'];
					$wpdb->update(
						$tbl,
						array(
							'first_name' => $first,
							'last_name'  => $last,
							'email'      => $email,
							'company'    => $co,
						),
						array( 'id' => (int) $row['id'] ),
						array( '%s', '%s', '%s', '%s' ),
						array( '%d' )
					);
				}
			}

			$name = trim( $last . ( $last && $first ? ', ' : '' ) . $first );
			if ( $name === '' ) {
				$name = '—';
			}
			$event = trim( (string) ( $row['eve_location'] ?? '' ) );
			if ( $event === '' ) {
				$event = trim( (string) ( $row['cvent_event_title'] ?? '' ) );
			}
			if ( $event === '' ) {
				$event = 'Event #' . (int) $row['eve_id'];
			}
			$cvent_id = '';
			if ( class_exists( 'Hostlinks_CVENT_API', false ) ) {
				$cvent_id = Hostlinks_CVENT_API::sanitize_uuid( (string) ( $row['cvent_event_id'] ?? '' ) ) ?: '';
			} else {
				$cvent_id = preg_match( '/^[0-9a-f-]{36}$/i', (string) ( $row['cvent_event_id'] ?? '' ) )
					? (string) $row['cvent_event_id']
					: '';
			}

			$out[] = array(
				'name'           => $name,
				'email'          => $email,
				'company'        => $co,
				'event'          => $event,
				'paid'           => ! empty( $row['is_paid'] ) ? 'Paid' : 'Free',
				'eve_id'         => (int) $row['eve_id'],
				'cvent_event_id' => $cvent_id,
			);
		}

		return $out;
	}

	/**
	 * Company-wide daily signup totals from stored CVENT order dates.
	 *
	 * @return array{total:array<string,int>,paid:array<string,int>,events:array<string,int>}
	 *         Keys are Y-m-d dates present in the range (missing days omitted).
	 */
	public static function get_company_daily_order_totals( string $date_from, string $date_to ): array {
		global $wpdb;
		$tbl  = $wpdb->prefix . 'hostlinks_cvent_order_regs';
		$edl  = $wpdb->prefix . 'event_details_list';
		$out  = array(
			'total'  => array(),
			'paid'   => array(),
			'events' => array(),
		);

		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date_from )
			|| ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date_to ) ) {
			return $out;
		}

		// Only count regs on active Hostlinks events.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT r.order_date AS d,
				        COUNT(*) AS total_regs,
				        SUM(r.is_paid) AS paid_regs,
				        COUNT(DISTINCT r.eve_id) AS event_count
				 FROM `{$tbl}` r
				 INNER JOIN `{$edl}` e ON e.eve_id = r.eve_id AND e.eve_status = '1'
				 WHERE r.order_date >= %s AND r.order_date <= %s
				 GROUP BY r.order_date
				 ORDER BY r.order_date ASC",
				$date_from,
				$date_to
			),
			ARRAY_A
		);

		foreach ( (array) $rows as $row ) {
			$d                   = $row['d'];
			$out['total'][ $d ]  = (int) $row['total_regs'];
			$out['paid'][ $d ]   = (int) $row['paid_regs'];
			$out['events'][ $d ] = (int) $row['event_count'];
		}

		return $out;
	}

	/**
	 * Whether any order-date rows exist (for empty-state messaging on Reports).
	 */
	public static function has_cvent_order_regs(): bool {
		global $wpdb;
		$tbl = $wpdb->prefix . 'hostlinks_cvent_order_regs';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return null !== $wpdb->get_var( "SELECT id FROM `{$tbl}` LIMIT 1" );
	}

	/**
	 * Per-day, per-marketer signup totals from stored CVENT order dates.
	 *
	 * Same shape as the Reports eve_start query:
	 *   period (Y-m-d), marketer, total_regs, paid_regs, event_count
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function get_marketer_daily_order_rows( string $date_from, string $date_to ): array {
		global $wpdb;
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date_from )
			|| ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date_to ) ) {
			return array();
		}

		$tbl = $wpdb->prefix . 'hostlinks_cvent_order_regs';
		$edl = $wpdb->prefix . 'event_details_list';
		$mkt = $wpdb->prefix . 'event_marketer';

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT r.order_date AS period,
				        m.event_marketer_name AS marketer,
				        COUNT(*) AS total_regs,
				        SUM(r.is_paid) AS paid_regs,
				        COUNT(DISTINCT r.eve_id) AS event_count
				 FROM `{$tbl}` r
				 INNER JOIN `{$edl}` e ON e.eve_id = r.eve_id AND e.eve_status = '1'
				 INNER JOIN `{$mkt}` m ON e.eve_marketer = m.event_marketer_id
				 WHERE r.order_date >= %s AND r.order_date <= %s
				 GROUP BY r.order_date, m.event_marketer_id
				 ORDER BY r.order_date ASC, m.event_marketer_name ASC",
				$date_from,
				$date_to
			),
			ARRAY_A
		);

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Distinct events (and regs) per marketer for an order-date range — for Marketer Summary.
	 *
	 * @return array<string,array{total:int,paid:int,events:int}>
	 */
	public static function get_marketer_order_summary( string $date_from, string $date_to ): array {
		global $wpdb;
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date_from )
			|| ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date_to ) ) {
			return array();
		}

		$tbl = $wpdb->prefix . 'hostlinks_cvent_order_regs';
		$edl = $wpdb->prefix . 'event_details_list';
		$mkt = $wpdb->prefix . 'event_marketer';

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT m.event_marketer_name AS marketer,
				        COUNT(*) AS total_regs,
				        SUM(r.is_paid) AS paid_regs,
				        COUNT(DISTINCT r.eve_id) AS event_count
				 FROM `{$tbl}` r
				 INNER JOIN `{$edl}` e ON e.eve_id = r.eve_id AND e.eve_status = '1'
				 INNER JOIN `{$mkt}` m ON e.eve_marketer = m.event_marketer_id
				 WHERE r.order_date >= %s AND r.order_date <= %s
				 GROUP BY m.event_marketer_id
				 ORDER BY total_regs DESC",
				$date_from,
				$date_to
			),
			ARRAY_A
		);

		$out = array();
		foreach ( (array) $rows as $row ) {
			$out[ $row['marketer'] ] = array(
				'total'  => (int) $row['total_regs'],
				'paid'   => (int) $row['paid_regs'],
				'events' => (int) $row['event_count'],
			);
		}
		return $out;
	}

	/**
	 * Distinct active events that received at least one order in the date range.
	 */
	public static function count_events_with_orders( string $date_from, string $date_to ): int {
		global $wpdb;
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date_from )
			|| ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date_to ) ) {
			return 0;
		}

		$tbl = $wpdb->prefix . 'hostlinks_cvent_order_regs';
		$edl = $wpdb->prefix . 'event_details_list';

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(DISTINCT r.eve_id)
				 FROM `{$tbl}` r
				 INNER JOIN `{$edl}` e ON e.eve_id = r.eve_id AND e.eve_status = '1'
				 WHERE r.order_date >= %s AND r.order_date <= %s",
				$date_from,
				$date_to
			)
		);
	}
}
