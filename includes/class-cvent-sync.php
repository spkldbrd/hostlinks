<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * CVENT sync orchestration.
 *
 * Flow for each Hostlinks event:
 *   1. If cvent_event_id is stored → verify it still exists (GET /ea/events/{id}).
 *      On 404, clear the stored ID and fall through to bootstrap.
 *   2. If no ID → bootstrap_match() to find the best CVENT candidate.
 *      Auto-match (score >= 90, gap >= 20) or flag needs_review.
 *   3. If status is 'auto' or 'manual' → fetch attendees, filter cancelled/test,
 *      extract discount strings, count PAID/FREE, update DB.
 *
 * Attendee endpoint:
 *   GET /ea/attendees/filter?filter=eventId eq '{id}'&limit=200
 *
 * PAID/FREE rule:
 *   extract_discount_strings() → if any string contains /free/i → FREE, else PAID.
 */
class Hostlinks_CVENT_Sync {

	/**
	 * Registration statuses treated as valid (case-insensitive comparison).
	 * Records whose status is NOT in this list are excluded from counts.
	 * Adjust if CVENT returns different status strings in your account.
	 */
	private static $valid_statuses = array(
		'registered',
		'confirmed',
		'attending',
		'checked in',
		'checkedin',
		'active',
	);

	/**
	 * In-request attendee identity cache (UUID => first/last/email/company).
	 *
	 * @var array<string,array{first_name:string,last_name:string,email:string,company:string}>
	 */
	private static $attendee_identity_cache = array();

	/**
	 * Attendee UUIDs already GETed this request (even if still blank).
	 *
	 * @var array<string,true>
	 */
	private static $attendee_api_attempted = array();

	// -------------------------------------------------------------------------
	// Public: find new CVENT events not yet in Hostlinks
	// -------------------------------------------------------------------------

	/**
	 * Find CVENT events that are not yet in Hostlinks and not dismissed by admin.
	 *
	 * Fetches all active CVENT events (60-day lookback + future), then excludes:
	 *   - Events already linked via cvent_event_id in event_details_list.
	 *   - Events the admin has permanently ignored.
	 *
	 * Results are cached in a 1-hour transient. The option
	 * 'hostlinks_cvent_new_count' is kept in sync for badge/notice display.
	 *
	 * @param bool $force  If true, bypass the transient cache and re-fetch.
	 * @return array|WP_Error  Flat array of CVENT event objects, or WP_Error on failure.
	 */
	public static function find_new_events( $force = false ) {
		$transient_key = 'hostlinks_cvent_new_events';

		if ( ! $force ) {
			$cached = get_transient( $transient_key );
			if ( false !== $cached ) {
				return $cached;
			}
		}

		// 1 API call — same request used by the regular sync.
		$response = Hostlinks_CVENT_API::list_active_events( 60 );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		// list_active_events returns the full paged wrapper; data is in ['data'].
		$all_events = isset( $response['data'] ) ? $response['data'] : $response;
		if ( ! is_array( $all_events ) ) {
			$all_events = array();
		}

		global $wpdb;
		$table = $wpdb->prefix . 'event_details_list';

		// One query to get all already-linked CVENT UUIDs.
		$linked_raw = $wpdb->get_col(
			"SELECT DISTINCT cvent_event_id FROM `{$table}`
			 WHERE cvent_event_id IS NOT NULL AND cvent_event_id != ''"
		);
		$linked_set = array_flip( array_map( 'trim', $linked_raw ) );

		// Admin-dismissed UUIDs.
		$ignored     = (array) get_option( 'hostlinks_cvent_ignored_events', array() );
		$ignored_set = array_flip( $ignored );

		$new_events = array();
		foreach ( $all_events as $ev ) {
			$uuid = Hostlinks_CVENT_API::sanitize_uuid( $ev['id'] ?? '' );
			if ( ! $uuid ) {
				continue;
			}
			if ( isset( $linked_set[ $uuid ] ) || isset( $ignored_set[ $uuid ] ) ) {
				continue;
			}
			$new_events[] = $ev;
		}

		set_transient( $transient_key, $new_events, HOUR_IN_SECONDS );
		update_option( 'hostlinks_cvent_new_count', count( $new_events ) );
		update_option( 'hostlinks_cvent_last_new_fetch', current_time( 'mysql' ) );

		return $new_events;
	}

	// -------------------------------------------------------------------------
	// Public: sync one event
	// -------------------------------------------------------------------------

	/**
	 * Whether the stored CVENT link should be trusted (skip bootstrap).
	 * Session-mapped rows use status "session". Also recovers rows that still
	 * have a session code after a bad sync flipped them to needs_review.
	 *
	 * @param string     $status
	 * @param array|null $row
	 */
	private static function is_confirmed_link( $status, $row = null ) {
		if ( in_array( $status, array( 'auto', 'manual', 'session' ), true ) ) {
			return true;
		}
		if ( is_array( $row )
			&& trim( (string) ( $row['cvent_session_code'] ?? '' ) ) !== ''
			&& Hostlinks_CVENT_API::sanitize_uuid( $row['cvent_event_id'] ?? '' ) ) {
			return true;
		}
		return false;
	}

	/**
	 * Sync a single Hostlinks event against CVENT.
	 *
	 * @param int  $eve_id   Row ID in event_details_list.
	 * @param bool $dry_run  If true, run full logic but write nothing to the DB.
	 * @return array {
	 *   eve_id            : int,
	 *   dry_run           : bool,
	 *   action            : 'synced'|'matched'|'needs_review'|'no_candidates'|'skipped'|'error',
	 *   message           : string,
	 *   paid              : int|null,
	 *   free              : int|null,
	 *   cvent_title       : string|null,
	 *   cvent_id          : string|null,
	 *   score             : int|null,
	 *   // dry-run extras:
	 *   candidates        : array|null   scored match candidates
	 *   attendees_preview : array|null   first 10 valid attendees with discount info
	 *   filtered_out      : int|null     attendees removed by status filter
	 * }
	 */
	/**
	 * Sync one event, or the whole session-mapped family sharing its CVENT UUID.
	 *
	 * When the row (or any sibling) has a session code on the same umbrella
	 * CVENT event, Sync updates every session-mapped sibling in one click.
	 * Order-items / session-list API calls are request-cached so the family
	 * sync is much cheaper than Sync All.
	 *
	 * @param int  $eve_id
	 * @param bool $dry_run
	 * @return array Sync report shape: results, dry_run, synced, matched, …
	 */
	public static function sync_one_or_family( $eve_id, $dry_run = false ) {
		global $wpdb;
		$table = $wpdb->prefix . 'event_details_list';

		$row = $wpdb->get_row(
			$wpdb->prepare( "SELECT eve_id, cvent_event_id, cvent_session_code FROM `{$table}` WHERE eve_id = %d AND eve_status = 1", $eve_id ),
			ARRAY_A
		);
		if ( ! $row ) {
			$r = self::result( $eve_id, 'error', 'Event not found or inactive.', dry_run: $dry_run );
			return array(
				'results'       => array( $r ),
				'dry_run'       => $dry_run,
				'synced'        => 0,
				'matched'       => 0,
				'needs_review'  => 0,
				'no_candidates' => 0,
				'errors'        => 1,
				'family'        => false,
			);
		}

		$cvent_id = Hostlinks_CVENT_API::sanitize_uuid( $row['cvent_event_id'] ?? '' );
		$ids      = array( (int) $eve_id );

		if ( $cvent_id ) {
			$siblings = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT eve_id FROM `{$table}`
					 WHERE eve_status = 1
					   AND cvent_event_id = %s
					   AND cvent_session_code IS NOT NULL
					   AND TRIM(cvent_session_code) != ''
					 ORDER BY eve_start ASC",
					$cvent_id
				)
			);
			if ( count( $siblings ) > 1
				|| ( count( $siblings ) === 1 && trim( (string) ( $row['cvent_session_code'] ?? '' ) ) !== '' ) ) {
				$ids = array_map( 'intval', $siblings );
				if ( ! in_array( (int) $eve_id, $ids, true ) ) {
					$ids[] = (int) $eve_id;
				}
			}
		}

		$results = array();
		$counts  = array( 'synced' => 0, 'matched' => 0, 'needs_review' => 0, 'no_candidates' => 0, 'errors' => 0 );
		foreach ( $ids as $id ) {
			$r         = self::sync_one( $id, $dry_run );
			$results[] = $r;
			$action    = $r['action'] ?? 'error';
			if ( isset( $counts[ $action ] ) ) {
				$counts[ $action ]++;
			} else {
				$counts['errors']++;
			}
		}

		return array_merge(
			array(
				'results' => $results,
				'dry_run' => $dry_run,
				'family'  => count( $ids ) > 1,
				'family_ids' => $ids,
			),
			$counts
		);
	}

	/**
	 * Suggest Hostlinks event IDs for CVENT sessions (date + name / code).
	 *
	 * Does not write anything — Session Map shows these for confirmation.
	 *
	 * @param array $sessions  CVENT session records (code, title, start).
	 * @param array $hl_events Hostlinks rows (eve_id, eve_start, eve_location).
	 * @return array{
	 *   map: array<string,int>,
	 *   reasons: array<string,string>
	 * }  Keys are session codes (original casing from first occurrence).
	 */
	public static function suggest_session_hostlinks_map( array $sessions, array $hl_events ) {
		$map     = array();
		$reasons = array();
		$used    = array(); // eve_id already claimed

		// Index HL events by start date.
		$by_date = array();
		foreach ( $hl_events as $hl ) {
			$eid   = (int) ( $hl['eve_id'] ?? 0 );
			$start = (string) ( $hl['eve_start'] ?? '' );
			if ( $eid < 1 || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $start ) ) {
				continue;
			}
			$by_date[ $start ][] = $hl;
		}

		foreach ( $sessions as $sess ) {
			$code = trim( (string) ( $sess['code'] ?? '' ) );
			if ( $code === '' ) {
				continue;
			}
			$code_key = strtolower( $code );
			if ( isset( $map[ $code ] ) ) {
				continue;
			}

			$session_day = '';
			if ( ! empty( $sess['start'] ) ) {
				$ts = strtotime( (string) $sess['start'] );
				if ( $ts ) {
					$session_day = gmdate( 'Y-m-d', $ts );
					// Prefer site timezone for calendar day when start has offset.
					try {
						$dt = new DateTime( (string) $sess['start'] );
						$dt->setTimezone( wp_timezone() );
						$session_day = $dt->format( 'Y-m-d' );
					} catch ( Exception $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement
					}
				}
			}

			$candidates = $session_day !== '' ? ( $by_date[ $session_day ] ?? array() ) : array();
			$best_id    = 0;
			$best_score = 0;
			$best_why   = '';

			$pool = ! empty( $candidates ) ? $candidates : $hl_events;
			foreach ( $pool as $hl ) {
				$eid = (int) ( $hl['eve_id'] ?? 0 );
				if ( $eid < 1 || isset( $used[ $eid ] ) ) {
					continue;
				}
				$loc   = (string) ( $hl['eve_location'] ?? '' );
				$score = 0;
				$why   = array();

				$same_day = ( $session_day !== '' && ( $hl['eve_start'] ?? '' ) === $session_day );
				if ( $same_day ) {
					$score += 50;
					$why[]  = 'same date';
				}

				if ( self::location_contains_session_code( $loc, $code ) ) {
					$score += 40;
					$why[]  = 'name contains session code';
				} elseif ( self::webinar_numbers_match( $loc, $code ) ) {
					$score += 35;
					$why[]  = 'webinar number match';
				} elseif ( self::partial_title_overlap( $loc, (string) ( $sess['title'] ?? '' ) ) ) {
					$score += 15;
					$why[]  = 'partial title overlap';
				}

				// Need date + a name signal (code / webinar # / partial title).
				// Date alone is too ambiguous when several HL events share a day.
				if ( $score < 65 ) {
					continue;
				}
				if ( $score > $best_score ) {
					$best_score = $score;
					$best_id    = $eid;
					$best_why   = implode( ' + ', $why );
				}
			}

			if ( $best_id > 0 ) {
				$map[ $code ]       = $best_id;
				$reasons[ $code ]   = $best_why;
				$used[ $best_id ]   = true;
			}
		}

		return array(
			'map'     => $map,
			'reasons' => $reasons,
		);
	}

	/**
	 * @param string $location
	 * @param string $code
	 */
	private static function location_contains_session_code( $location, $code ) {
		$loc  = strtolower( trim( (string) $location ) );
		$code = strtolower( trim( (string) $code ) );
		if ( $loc === '' || $code === '' ) {
			return false;
		}
		return false !== strpos( $loc, $code );
	}

	/**
	 * Match "Webinar 1" ↔ "Deep Dive Webinar 1" via trailing number after webinar.
	 */
	private static function webinar_numbers_match( $location, $code ) {
		$loc_n  = null;
		$code_n = null;
		if ( preg_match( '/webinar\s*#?\s*(\d+)/i', (string) $location, $m ) ) {
			$loc_n = (int) $m[1];
		}
		if ( preg_match( '/webinar\s*#?\s*(\d+)/i', (string) $code, $m ) ) {
			$code_n = (int) $m[1];
		}
		return ( null !== $loc_n && null !== $code_n && $loc_n === $code_n );
	}

	/**
	 * Weak signal: shared significant word (≥4 chars) between session title and location.
	 */
	private static function partial_title_overlap( $location, $title ) {
		$loc   = strtolower( (string) $location );
		$title = strtolower( (string) $title );
		if ( $loc === '' || $title === '' ) {
			return false;
		}
		$words = preg_split( '/[^a-z0-9]+/', $title, -1, PREG_SPLIT_NO_EMPTY );
		foreach ( (array) $words as $w ) {
			if ( strlen( $w ) < 4 ) {
				continue;
			}
			if ( in_array( $w, array( 'with', 'from', 'that', 'this', 'tool', 'not', 'the', 'and' ), true ) ) {
				continue;
			}
			if ( false !== strpos( $loc, $w ) ) {
				return true;
			}
		}
		return false;
	}

	public static function sync_one( $eve_id, $dry_run = false ) {
		global $wpdb;
		$table = $wpdb->prefix . 'event_details_list';

		$row = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM `{$table}` WHERE eve_id = %d AND eve_status = 1", $eve_id ),
			ARRAY_A
		);

		if ( ! $row ) {
			return self::result( $eve_id, 'error', 'Event not found or inactive.', dry_run: $dry_run );
		}

		// Enrich row with type name for scorer (eve_zoom is already present from SELECT *).
		$type_name = $wpdb->get_var( $wpdb->prepare(
			"SELECT event_type_name FROM `{$wpdb->prefix}event_type` WHERE event_type_id = %d",
			(int) $row['eve_type']
		) );
		$row['eve_type_name'] = strtolower( trim( $type_name ?? '' ) );

		// Skip PRIVATE workshops unless staff opted in (Edit Event → Allow CVENT sync).
		$allow_private = ! empty( $row['cvent_allow_private'] );
		$marketer_name = $wpdb->get_var( $wpdb->prepare(
			"SELECT event_marketer_name FROM `{$wpdb->prefix}event_marketer` WHERE event_marketer_id = %d",
			(int) ( $row['eve_marketer'] ?? 0 )
		) );
		if ( ! $allow_private && strtoupper( trim( $marketer_name ?? '' ) ) === 'PRIVATE' ) {
			return self::result( $eve_id, 'no_candidates', 'Skipped — Private event (not in CVENT). Enable “Allow CVENT sync” on Edit Event to override.', dry_run: $dry_run );
		}

		// Skip events whose location contains "| private" (with or without space,
		// any case). These are private/internal events stored with a pipe modifier
		// in HL (e.g. "GM MT Zoom | Private") and are not listed in CVENT.
		if ( ! $allow_private && preg_match( '/\|\s*private\b/i', $row['eve_location'] ?? '' ) ) {
			return self::result( $eve_id, 'no_candidates', 'Skipped — Private event (location contains "| Private"). Enable “Allow CVENT sync” on Edit Event to override.', dry_run: $dry_run );
		}

		// Always capture current HL counts for comparison display in every result.
		$hl_paid = (int) ( $row['eve_paid'] ?? 0 );
		$hl_free = (int) ( $row['eve_free'] ?? 0 );

		$stored_id = Hostlinks_CVENT_API::sanitize_uuid( $row['cvent_event_id'] ?? '' );
		$status    = $row['cvent_match_status'] ?? 'unlinked';

		// Registration URL from CVENT — populated once the event object is in hand.
		$cvent_reg_url = '';

		// ── Step 1: verify stored CVENT ID ───────────────────────────────────
		if ( $stored_id && self::is_confirmed_link( $status, $row ) ) {
			$check = Hostlinks_CVENT_API::get_event( $stored_id );
			if ( is_wp_error( $check ) && strpos( $check->get_error_message(), 'HTTP 404' ) !== false ) {
				// Stored event gone — clear mapping and re-bootstrap.
				if ( ! $dry_run ) {
					self::clear_cvent_mapping( $eve_id );
				}
				$stored_id = '';
				$status    = 'unlinked';
			} elseif ( is_wp_error( $check ) ) {
				return self::result( $eve_id, 'error', $check->get_error_message(), hl_paid: $hl_paid, hl_free: $hl_free, dry_run: $dry_run );
			} else {
			// Extract registration URL while we have the event object.
			// Fallback: if none of the top-level fields are populated, query /weblinks.
			$cvent_reg_url = self::resolve_reg_url(
				$stored_id,
				$check['registrationUrl'] ?? $check['publicRegistrationUrl'] ?? $check['websiteLink'] ?? ''
			);
			self::apply_cvent_host_name( $eve_id, $row, $check, $dry_run );

			$is_session = ( trim( (string) ( $row['cvent_session_code'] ?? '' ) ) !== '' )
				|| ( 'session' === $status );
			$new_hash   = Hostlinks_CVENT_Matcher::staleness_hash( $check );

			// Restore session status + correct title if a prior sync flipped the row
			// to needs_review / wrong bootstrap title.
			if ( $is_session && ! $dry_run ) {
				$fix = array(
					'cvent_match_status' => 'session',
					'cvent_event_title'  => (string) ( $check['title'] ?? $row['cvent_event_title'] ?? '' ),
					'cvent_staleness_hash' => $new_hash,
					'cvent_match_score'  => null,
				);
				$wpdb->update( $table, $fix, array( 'eve_id' => $eve_id ), array( '%s', '%s', '%s', null ), array( '%d' ) );
				$status = 'session';
				$row['cvent_match_status'] = 'session';
			} elseif ( $new_hash !== ( $row['cvent_staleness_hash'] ?? '' ) ) {
				// Whole-event links: flag for review when CVENT data drifts.
				if ( ! $dry_run ) {
					$wpdb->update(
						$table,
						array( 'cvent_match_status' => 'needs_review', 'cvent_staleness_hash' => $new_hash ),
						array( 'eve_id' => $eve_id ),
						array( '%s', '%s' ),
						array( '%d' )
					);
				}
				$status = 'needs_review';
			}
			}
		}

		// ── Step 2: bootstrap if no confirmed ID ─────────────────────────────
		if ( ! $stored_id || ! self::is_confirmed_link( $status, $row ) ) {
			$match = Hostlinks_CVENT_Matcher::bootstrap_match( $row );

			if ( 'error' === $match['status'] ) {
				return self::result( $eve_id, 'error', $match['error'], hl_paid: $hl_paid, hl_free: $hl_free, dry_run: $dry_run );
			}

			if ( 'no_candidates' === $match['status'] ) {
				return self::result( $eve_id, 'no_candidates', 'No CVENT events found in date window.', hl_paid: $hl_paid, hl_free: $hl_free, dry_run: $dry_run );
			}

	$best  = $match['best'];
	$score = $match['best_score'];
	$hash  = Hostlinks_CVENT_Matcher::staleness_hash( $best );
	// Grab registration URL from the matched event object.
	// Fallback: if none of the top-level fields are populated, query /weblinks.
	$cvent_reg_url = self::resolve_reg_url(
		Hostlinks_CVENT_API::sanitize_uuid( $best['id'] ),
		$best['registrationUrl'] ?? $best['publicRegistrationUrl'] ?? $best['websiteLink'] ?? ''
	);

		if ( ! $dry_run ) {
			$bootstrap_data = array(
				'cvent_event_id'        => $best['id'],
					'cvent_event_title'     => $best['title'] ?? '',
					'cvent_event_start_utc' => isset( $best['start'] ) ? gmdate( 'Y-m-d H:i:s', strtotime( $best['start'] ) ) : null,
					'cvent_match_score'     => $score,
					'cvent_match_status'    => $match['status'],
					'cvent_staleness_hash'  => $hash,
				);
			$bootstrap_fmt  = array( '%s', '%s', '%s', '%d', '%s', '%s' );
			// Also write Reg URL on first match if the field is currently blank.
			if ( $cvent_reg_url && empty( $row['eve_trainer_url'] ) ) {
				$bootstrap_data['eve_trainer_url'] = esc_url_raw( $cvent_reg_url );
				$bootstrap_fmt[]                   = '%s';
			}
			// Auto-fill Roster URL on first match if the field is currently blank.
			if ( empty( $row['eve_roster_url'] ) ) {
				$roster_base = Hostlinks_Page_URLs::get_roster();
				if ( $roster_base ) {
					$bootstrap_data['eve_roster_url'] = rtrim( $roster_base, '/' ) . '/?eve_id=' . $eve_id;
					$bootstrap_fmt[]                  = '%s';
				}
			}
			if ( empty( $row['eve_host_url'] ) ) {
				$auto_host = Hostlinks_Page_URLs::host_url_for_event( (int) $eve_id );
				if ( $auto_host !== '' ) {
					$bootstrap_data['eve_host_url'] = $auto_host;
					$bootstrap_fmt[]                = '%s';
				}
			}
			$host_fields = self::host_name_update_fields( $row, $best );
			foreach ( $host_fields as $col => $val ) {
				$bootstrap_data[ $col ] = $val;
				$bootstrap_fmt[]        = '%s';
			}
			$wpdb->update(
				$table,
				$bootstrap_data,
				array( 'eve_id' => $eve_id ),
				$bootstrap_fmt,
				array( '%d' )
			);
			}

			if ( 'needs_review' === $match['status'] ) {
				$r = self::result(
					$eve_id,
					'needs_review',
					sprintf( 'Best candidate "%s" scored %d — needs manual review.', $best['title'] ?? '(no title)', $score ),
					null, null, $best['title'] ?? '', $best['id'], $score,
					dry_run: $dry_run,
					hl_paid: $hl_paid,
					hl_free: $hl_free
				);
				$r['candidates'] = $match['candidates'];
				return $r;
			}

		$stored_id = Hostlinks_CVENT_API::sanitize_uuid( $best['id'] );
		$status    = 'auto';

			// In dry-run, also preview the attendee counts for the auto-matched event.
			if ( $dry_run ) {
				$count_preview = self::do_count_sync( $eve_id, $stored_id, $row, true, $cvent_reg_url );
				// Surface attendee-fetch errors rather than silently showing "no CVENT count".
				$count_error = ( ( $count_preview['action'] ?? '' ) === 'error' ) ? $count_preview['message'] : null;
				$r = self::result( $eve_id, 'matched',
					sprintf( 'DRY RUN — would auto-match to "%s" (score %d).', $best['title'] ?? '', $score ),
					$count_preview['paid'] ?? null, $count_preview['free'] ?? null,
					$best['title'] ?? '', $stored_id, $score, dry_run: true
				);
				$r['candidates']        = $match['candidates'];
				$r['attendees_preview'] = $count_preview['attendees_preview'] ?? null;
				$r['filtered_out']      = $count_preview['filtered_out'] ?? null;
				$r['total_fetched']     = $count_preview['total_fetched'] ?? null;
				$r['count_fetch_error'] = $count_error;
				$r['hl_paid']           = (int) ( $row['eve_paid'] ?? 0 );
				$r['hl_free']           = (int) ( $row['eve_free'] ?? 0 );
				return $r;
			}

		// Match confirmed — proceed immediately to fetch counts rather than
		// asking the user to click Sync a second time.
		return self::do_count_sync( $eve_id, $stored_id, $row, $dry_run, $cvent_reg_url );
	}

		// ── Step 3: fetch attendees and count PAID/FREE ───────────────────────
		return self::do_count_sync( $eve_id, $stored_id, $row, $dry_run, $cvent_reg_url );
	}

	// -------------------------------------------------------------------------
	// Public: sync all active events
	// -------------------------------------------------------------------------

	/**
	 * Sync all active Hostlinks events.
	 *
	 * @param bool $dry_run  If true, run full logic but write nothing to the DB.
	 * @return array {
	 *   results      : array of sync_one() result arrays,
	 *   dry_run      : bool,
	 *   synced       : int,
	 *   matched      : int,
	 *   needs_review : int,
	 *   no_candidates: int,
	 *   errors       : int,
	 * }
	 */
	/**
	 * @param bool $dry_run  If true, no DB writes are performed.
	 * @param int  $limit    When > 0, restrict to the next $limit upcoming events
	 *                       (eve_start >= today, ordered earliest first). Intended
	 *                       for dry-run test runs to minimise API call usage.
	 */
	public static function sync_all( $dry_run = false, $limit = 0 ) {
		global $wpdb;
		$table = $wpdb->prefix . 'event_details_list';

		$mktr = $wpdb->prefix . 'event_marketer';

		// Private workshops are excluded unless cvent_allow_private = 1.
		$private_ok = "( edl.cvent_allow_private = 1
			OR (
				(m.event_marketer_name IS NULL OR UPPER(m.event_marketer_name) != 'PRIVATE')
				AND UPPER(edl.eve_location) NOT LIKE '%|PRIVATE%'
				AND UPPER(edl.eve_location) NOT LIKE '%| PRIVATE%'
			) )";

		if ( $limit > 0 ) {
			// Limit mode: only upcoming events (starting today or later), nearest first.
			$today = gmdate( 'Y-m-d' );
			$rows  = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT edl.eve_id FROM `{$table}` edl
					 LEFT JOIN `{$mktr}` m ON m.event_marketer_id = edl.eve_marketer
					 WHERE edl.eve_status = 1
					   AND edl.eve_start >= %s
					   AND {$private_ok}
					 ORDER BY edl.eve_start ASC
					 LIMIT %d",
					$today,
					$limit
				),
				ARRAY_A
			);
		} else {
			// Normal mode: all events ending within the last 60 days or in the future.
			$cutoff = gmdate( 'Y-m-d', strtotime( '-60 days' ) );
			$rows   = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT edl.eve_id FROM `{$table}` edl
					 LEFT JOIN `{$mktr}` m ON m.event_marketer_id = edl.eve_marketer
					 WHERE edl.eve_status = 1
					   AND edl.eve_end >= %s
					   AND {$private_ok}",
					$cutoff
				),
				ARRAY_A
			);
		}

		$results = array();
		$counts  = array( 'synced' => 0, 'matched' => 0, 'needs_review' => 0, 'no_candidates' => 0, 'errors' => 0 );

		foreach ( $rows as $r ) {
			$res       = self::sync_one( (int) $r['eve_id'], $dry_run );
			$results[] = $res;
			$action    = $res['action'] ?? 'error';
			if ( isset( $counts[ $action ] ) ) {
				$counts[ $action ]++;
			} else {
				$counts['errors']++;
			}
		}

		if ( ! $dry_run && ! empty( $rows ) ) {
			do_action( 'hostlinks_event_updated' );
		}

		return array_merge( array( 'results' => $results, 'dry_run' => $dry_run ), $counts );
	}

	/**
	 * Incremental sync: discover attendees changed in a UTC window, then
	 * full-sync only the linked Hostlinks events those attendees belong to.
	 *
	 * @param string $after_utc  ISO-8601 UTC (inclusive).
	 * @param string $before_utc ISO-8601 UTC (inclusive).
	 * @param bool   $dry_run
	 * @return array{
	 *   results:array,
	 *   dry_run:bool,
	 *   synced:int,
	 *   matched:int,
	 *   needs_review:int,
	 *   no_candidates:int,
	 *   errors:int,
	 *   discovered_events:int,
	 *   linked_events:int,
	 *   skipped_unlinked:int,
	 *   attendee_rows:int,
	 *   mode:string,
	 *   after:string,
	 *   before:string
	 * }
	 */
	public static function sync_incremental( string $after_utc, string $before_utc, $dry_run = false ) {
		$attendees = Hostlinks_CVENT_API::list_attendees_between( $after_utc, $before_utc );
		if ( is_wp_error( $attendees ) ) {
			return array(
				'results'            => array(),
				'dry_run'            => (bool) $dry_run,
				'synced'             => 0,
				'matched'            => 0,
				'needs_review'       => 0,
				'no_candidates'      => 0,
				'errors'             => 1,
				'discovered_events'  => 0,
				'linked_events'      => 0,
				'skipped_unlinked'   => 0,
				'attendee_rows'      => 0,
				'mode'               => 'incremental',
				'after'              => $after_utc,
				'before'             => $before_utc,
				'error_message'      => $attendees->get_error_message(),
			);
		}

		$event_ids = array();
		foreach ( (array) $attendees as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$eid = Hostlinks_CVENT_API::extract_event_id_from_record( $row );
			if ( $eid !== '' ) {
				$event_ids[ $eid ] = true;
			}
		}
		$discovered = array_keys( $event_ids );

		$linked_map = Hostlinks_CVENT_API::linked_cvent_event_map();
		$eve_ids    = array();
		$unlinked   = 0;
		foreach ( $discovered as $eid ) {
			if ( isset( $linked_map[ $eid ] ) ) {
				$eve_ids[ (int) $linked_map[ $eid ]['eve_id'] ] = true;
			} else {
				$unlinked++;
			}
		}
		$eve_ids = array_keys( $eve_ids );

		$results = array();
		$counts  = array( 'synced' => 0, 'matched' => 0, 'needs_review' => 0, 'no_candidates' => 0, 'errors' => 0 );
		$done    = array(); // eve_ids already covered by a family sync

		foreach ( $eve_ids as $eve_id ) {
			if ( isset( $done[ (int) $eve_id ] ) ) {
				continue;
			}
			$family = self::sync_one_or_family( (int) $eve_id, $dry_run );
			foreach ( (array) ( $family['results'] ?? array() ) as $res ) {
				$results[] = $res;
				if ( isset( $res['eve_id'] ) ) {
					$done[ (int) $res['eve_id'] ] = true;
				}
			}
			foreach ( array( 'synced', 'matched', 'needs_review', 'no_candidates', 'errors' ) as $k ) {
				$counts[ $k ] += (int) ( $family[ $k ] ?? 0 );
			}
		}

		if ( ! $dry_run && ! empty( $eve_ids ) ) {
			do_action( 'hostlinks_event_updated' );
		}

		return array_merge(
			array(
				'results'           => $results,
				'dry_run'           => (bool) $dry_run,
				'discovered_events' => count( $discovered ),
				'linked_events'     => count( $eve_ids ),
				'skipped_unlinked'  => $unlinked,
				'attendee_rows'     => count( $attendees ),
				'mode'              => 'incremental',
				'after'             => $after_utc,
				'before'            => $before_utc,
			),
			$counts
		);
	}

	// -------------------------------------------------------------------------
	// Public: save a manual link
	// -------------------------------------------------------------------------

	/**
	 * Save a manually chosen CVENT event ID for a Hostlinks event.
	 *
	 * @param int    $eve_id     Hostlinks event ID.
	 * @param string $cvent_id   CVENT event UUID.
	 * @return true|WP_Error
	 */
	public static function save_manual_link( $eve_id, $cvent_id ) {
		global $wpdb;

		$cvent_event = Hostlinks_CVENT_API::get_event( $cvent_id );
		if ( is_wp_error( $cvent_event ) ) {
			return $cvent_event;
		}

		$hash  = Hostlinks_CVENT_Matcher::staleness_hash( $cvent_event );
		$table = $wpdb->prefix . 'event_details_list';

		$row = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM `{$table}` WHERE eve_id = %d", $eve_id ),
			ARRAY_A
		);

		$link_data   = array(
			'cvent_event_id'        => $cvent_id,
			'cvent_event_title'     => $cvent_event['title'] ?? '',
			'cvent_event_start_utc' => isset( $cvent_event['start'] ) ? gmdate( 'Y-m-d H:i:s', strtotime( $cvent_event['start'] ) ) : null,
			'cvent_match_score'     => null,
			'cvent_match_status'    => 'manual',
			'cvent_staleness_hash'  => $hash,
		);
		$link_fmt = array( '%s', '%s', '%s', null, '%s', '%s' );

		// Auto-fill Roster URL if the field is currently blank.
		if ( empty( $row['eve_roster_url'] ?? '' ) ) {
			$roster_base = Hostlinks_Page_URLs::get_roster();
			if ( $roster_base ) {
				$link_data['eve_roster_url'] = rtrim( $roster_base, '/' ) . '/?eve_id=' . $eve_id;
				$link_fmt[]                  = '%s';
			}
		}
		if ( empty( $row['eve_host_url'] ?? '' ) ) {
			$auto_host = Hostlinks_Page_URLs::host_url_for_event( (int) $eve_id );
			if ( $auto_host !== '' ) {
				$link_data['eve_host_url'] = $auto_host;
				$link_fmt[]                = '%s';
			}
		}

		$host_fields = self::host_name_update_fields( $row ? $row : array(), $cvent_event );
		foreach ( $host_fields as $col => $val ) {
			$link_data[ $col ] = $val;
			$link_fmt[]        = '%s';
		}

		$wpdb->update(
			$table,
			$link_data,
			array( 'eve_id' => $eve_id ),
			$link_fmt,
			array( '%d' )
		);

		do_action( 'hostlinks_event_updated', $eve_id );

		return true;
	}

	// -------------------------------------------------------------------------
	// Public: unlink
	// -------------------------------------------------------------------------

	/**
	 * Clear the CVENT mapping for a Hostlinks event.
	 *
	 * @param int $eve_id
	 */
	public static function clear_cvent_mapping( $eve_id ) {
		global $wpdb;
		$table = $wpdb->prefix . 'event_details_list';
		$wpdb->update(
			$table,
			array(
				'cvent_event_id'        => null,
				'cvent_session_code'    => '',
				'cvent_session_id'      => '',
				'cvent_event_title'     => null,
				'cvent_event_start_utc' => null,
				'cvent_match_score'     => null,
				'cvent_match_status'    => 'unlinked',
				'cvent_last_synced'     => null,
				'cvent_staleness_hash'  => null,
			),
			array( 'eve_id' => $eve_id ),
			array( null, '%s', '%s', null, null, null, '%s', null, null ),
			array( '%d' )
		);
	}

	/**
	 * Link several Hostlinks events to one CVENT umbrella event, each with a session code.
	 *
	 * @param string               $cvent_id CVENT event UUID.
	 * @param array<int,string>    $map      eve_id => session_code (empty string clears session filter but keeps link if already linked — pass null to skip).
	 * @return true|WP_Error
	 */
	public static function save_session_map( $cvent_id, array $map ) {
		global $wpdb;

		$cvent_id = Hostlinks_CVENT_API::sanitize_uuid( $cvent_id );
		if ( ! $cvent_id ) {
			return new WP_Error( 'bad_cvent', 'Invalid CVENT event ID.' );
		}

		$cvent_event = Hostlinks_CVENT_API::get_event( $cvent_id );
		if ( is_wp_error( $cvent_event ) ) {
			return $cvent_event;
		}

		$sessions = Hostlinks_CVENT_API::get_sessions_for_event( $cvent_id );
		if ( is_wp_error( $sessions ) ) {
			return $sessions;
		}

		$hash  = Hostlinks_CVENT_Matcher::staleness_hash( $cvent_event );
		$table = $wpdb->prefix . 'event_details_list';
		$title = (string) ( $cvent_event['title'] ?? '' );
		$start = isset( $cvent_event['start'] ) ? gmdate( 'Y-m-d H:i:s', strtotime( $cvent_event['start'] ) ) : null;

		foreach ( $map as $eve_id => $session_code ) {
			$eve_id       = (int) $eve_id;
			$session_code = trim( (string) $session_code );
			if ( $eve_id < 1 ) {
				continue;
			}

			$session_id = '';
			if ( $session_code !== '' ) {
				$match = Hostlinks_CVENT_API::find_session_by_code( $sessions, $session_code );
				if ( ! $match ) {
					return new WP_Error(
						'bad_session',
						sprintf( 'Session code "%s" was not found on this CVENT event.', $session_code )
					);
				}
				$session_id = Hostlinks_CVENT_API::sanitize_uuid( $match['id'] ?? '' ) ?: (string) ( $match['id'] ?? '' );
			}

			$row = $wpdb->get_row(
				$wpdb->prepare( "SELECT * FROM `{$table}` WHERE eve_id = %d", $eve_id ),
				ARRAY_A
			);
			if ( ! $row ) {
				continue;
			}

			$data = array(
				'cvent_event_id'        => $cvent_id,
				'cvent_session_code'    => $session_code,
				'cvent_session_id'      => $session_id,
				'cvent_event_title'     => $title,
				'cvent_event_start_utc' => $start,
				'cvent_match_score'     => null,
				'cvent_match_status'    => $session_code !== '' ? 'session' : 'manual',
				'cvent_staleness_hash'  => $hash,
			);
			$fmt = array( '%s', '%s', '%s', '%s', '%s', null, '%s', '%s' );

			if ( empty( $row['eve_roster_url'] ) ) {
				$roster_base = Hostlinks_Page_URLs::get_roster();
				if ( $roster_base ) {
					$data['eve_roster_url'] = rtrim( $roster_base, '/' ) . '/?eve_id=' . $eve_id;
					$fmt[]                  = '%s';
				}
			}
			if ( empty( $row['eve_host_url'] ) ) {
				$auto_host = Hostlinks_Page_URLs::host_url_for_event( (int) $eve_id );
				if ( $auto_host !== '' ) {
					$data['eve_host_url'] = $auto_host;
					$fmt[]                = '%s';
				}
			}

			$host_fields = self::host_name_update_fields( $row, $cvent_event );
			foreach ( $host_fields as $col => $val ) {
				$data[ $col ] = $val;
				$fmt[]        = '%s';
			}

			$wpdb->update( $table, $data, array( 'eve_id' => $eve_id ), $fmt, array( '%d' ) );
		}

		do_action( 'hostlinks_event_updated' );
		return true;
	}

	// -------------------------------------------------------------------------
	// Attendee fetching and counting
	// -------------------------------------------------------------------------

	/**
	 * Fetch all attendees for a CVENT event, then count PAID/FREE.
	 *
	 * When the Hostlinks row has cvent_session_code / cvent_session_id, only
	 * attendees enrolled in that session are counted (multi-event split).
	 *
	 * @param int    $eve_id
	 * @param string $cvent_id
	 * @param array  $row
	 * @param bool   $dry_run  If true, skip DB write and include attendee preview in return value.
	 * @return array
	 */
	private static function do_count_sync( $eve_id, $cvent_id, $row, $dry_run = false, $cvent_reg_url = '' ) {
		global $wpdb;
		$table = $wpdb->prefix . 'event_details_list';

		// ── Optional session filter (1 CVENT event → N Hostlinks rows) ────────
		$session_attendee_set = null; // null = whole-event count
		$session_note         = '';
		$session_id           = Hostlinks_CVENT_API::sanitize_uuid( $row['cvent_session_id'] ?? '' );
		$session_code         = trim( (string) ( $row['cvent_session_code'] ?? '' ) );

		if ( $session_code !== '' || $session_id ) {
			if ( ! $session_id && $session_code !== '' ) {
				$sessions = Hostlinks_CVENT_API::get_sessions_for_event( $cvent_id );
				if ( is_wp_error( $sessions ) ) {
					return self::result(
						$eve_id,
						'error',
						'Session list failed: ' . $sessions->get_error_message(),
						hl_paid: (int) ( $row['eve_paid'] ?? 0 ),
						hl_free: (int) ( $row['eve_free'] ?? 0 ),
						dry_run: $dry_run
					);
				}
				$match = Hostlinks_CVENT_API::find_session_by_code( $sessions, $session_code );
				if ( ! $match ) {
					return self::result(
						$eve_id,
						'error',
						sprintf( 'Session code "%s" not found on this CVENT event.', $session_code ),
						hl_paid: (int) ( $row['eve_paid'] ?? 0 ),
						hl_free: (int) ( $row['eve_free'] ?? 0 ),
						dry_run: $dry_run
					);
				}
				$session_id = Hostlinks_CVENT_API::sanitize_uuid( $match['id'] ?? '' ) ?: (string) ( $match['id'] ?? '' );
				if ( ! $dry_run && $session_id && $session_id !== ( $row['cvent_session_id'] ?? '' ) ) {
					$wpdb->update(
						$table,
						array( 'cvent_session_id' => $session_id ),
						array( 'eve_id' => $eve_id ),
						array( '%s' ),
						array( '%d' )
					);
				}
			}

			$enrollments = Hostlinks_CVENT_API::get_session_enrollments( $session_id );
			if ( is_wp_error( $enrollments ) ) {
				return self::result(
					$eve_id,
					'error',
					'Session enrollment fetch failed: ' . $enrollments->get_error_message()
						. ' (Ensure the CVENT app has event/session-enrollment:read.)',
					hl_paid: (int) ( $row['eve_paid'] ?? 0 ),
					hl_free: (int) ( $row['eve_free'] ?? 0 ),
					dry_run: $dry_run
				);
			}
			$session_attendee_set = Hostlinks_CVENT_API::enrollment_attendee_set( $enrollments );
			$session_note         = sprintf(
				'; session "%s" (%d enrolled)',
				$session_code !== '' ? $session_code : $session_id,
				count( $session_attendee_set )
			);
		}

		// ── Step A: order items via event-scoped path ─────────────────────────
		// GET /ea/events/{UUID}/orders/items — primary source for count + discounts.
		// Flat /orders/items?filter=... returns 404. /attendees?filter=eventId=...
		// returns 400 "Unsupported filter field eventId".
		$order_items = Hostlinks_CVENT_API::get_order_items( $cvent_id );
		$orders_ok   = ! is_wp_error( $order_items );

		if ( $orders_ok ) {
		// ── Count from order items ────────────────────────────────────────
		// The API response has no 'status' field. Cancellation is indicated
		// by the boolean 'active' field: active=false means cancelled/voided.
		//
		// Any-free-wins dedup: an attendee is FREE if ANY of their active
		// order items carries a discount containing "free". This handles:
		//   - Multi-line-item attendees (base ticket + add-on).
		//   - Retroactive PAID→FREE changes where staff later adds a free
		//     discount code; the next sync re-fetches all items and upgrades.
		$seen            = array(); // attendeeId → 'free'|'paid'
		$order_meta      = array(); // attendeeId → order_date + name/email/company
		$preview         = array();
		$preview_added   = array(); // attendeeIds already in preview
		$cancelled_count = 0; // items explicitly marked active=false
		$skipped_session = 0;

		foreach ( $order_items as $item ) {
			// Skip inactive (cancelled/voided) order items.
			if ( ! ( $item['active'] ?? true ) ) {
				$cancelled_count++;
				continue;
			}

			$att_id = $item['attendeeId']
				?? ( $item['attendee']['id'] ?? ( $item['contactId'] ?? null ) );
			if ( ! $att_id ) {
				continue;
			}
			$att_key = Hostlinks_CVENT_API::sanitize_uuid( $att_id ) ?: (string) $att_id;

			// Session-split: only count attendees enrolled in this Hostlinks session.
			if ( is_array( $session_attendee_set ) && empty( $session_attendee_set[ $att_key ] ) ) {
				$skipped_session++;
				continue;
			}

			// Earliest order date + best-effort registrant identity for Daily Totals drill-down.
			if ( ! isset( $order_meta[ $att_key ] ) ) {
				$order_meta[ $att_key ] = array_merge(
					array( 'order_date' => '' ),
					self::extract_attendee_identity( $item )
				);
			} else {
				$ident = self::extract_attendee_identity( $item );
				foreach ( array( 'first_name', 'last_name', 'email', 'company' ) as $ik ) {
					if ( $order_meta[ $att_key ][ $ik ] === '' && $ident[ $ik ] !== '' ) {
						$order_meta[ $att_key ][ $ik ] = $ident[ $ik ];
					}
				}
			}
			$item_order_date = self::normalize_order_date_from_item( $item );
			if ( $item_order_date !== ''
				&& ( $order_meta[ $att_key ]['order_date'] === ''
					|| $item_order_date < $order_meta[ $att_key ]['order_date'] ) ) {
				$order_meta[ $att_key ]['order_date'] = $item_order_date;
			}

			// Once an attendee is FREE, no subsequent item can downgrade them —
			// but we still collect order dates above before this continue.
			if ( isset( $seen[ $att_key ] ) && $seen[ $att_key ] === 'free' ) {
				continue;
			}

			// Collect discount strings from every possible field location.
			$discount_strings = array();
			foreach ( array( 'discountCode', 'DiscountCode', 'discount_code', 'discountName', 'DiscountName' ) as $f ) {
				if ( ! empty( $item[ $f ] ) ) {
					$discount_strings[] = (string) $item[ $f ];
				}
			}
			if ( ! empty( $item['discounts'] ) && is_array( $item['discounts'] ) ) {
				foreach ( $item['discounts'] as $d ) {
					foreach ( array( 'code', 'name', 'discountCode' ) as $f ) {
						if ( ! empty( $d[ $f ] ) ) {
							$discount_strings[] = (string) $d[ $f ];
						}
					}
				}
			}
			$discount_strings = array_unique( $discount_strings );

			$is_free = false;
			foreach ( $discount_strings as $ds ) {
				if ( preg_match( '/free/i', $ds ) ) {
					$is_free = true;
					break;
				}
			}

			// First encounter: set classification. Subsequent encounters: upgrade paid→free only.
			if ( ! isset( $seen[ $att_key ] ) ) {
				$seen[ $att_key ] = $is_free ? 'free' : 'paid';
			} elseif ( $is_free ) {
				$seen[ $att_key ] = 'free'; // upgrade
			}

			// Dry-run preview: one entry per attendee (first encounter only).
			if ( $dry_run && count( $preview ) < 10 && ! isset( $preview_added[ $att_key ] ) ) {
				$preview_added[ $att_key ] = true;
				$preview[] = array(
					'id'               => $att_key,
					'active'           => $item['active'] ?? true,
					'discount_strings' => $discount_strings,
					'counted_as'       => $is_free ? 'FREE' : 'PAID',
					'source'           => 'order_items',
					'session'          => $session_code !== '' ? $session_code : null,
					'order_date'       => $order_meta[ $att_key ]['order_date'] ?? null,
				);
			}
		}

		// Enrolled but with no active order item yet — still count as PAID (no discount data).
		if ( is_array( $session_attendee_set ) ) {
			foreach ( $session_attendee_set as $att_key => $_true ) {
				if ( ! isset( $seen[ $att_key ] ) ) {
					$seen[ $att_key ] = 'paid';
					if ( $dry_run && count( $preview ) < 10 && ! isset( $preview_added[ $att_key ] ) ) {
						$preview_added[ $att_key ] = true;
						$preview[] = array(
							'id'               => $att_key,
							'active'           => true,
							'discount_strings' => array(),
							'counted_as'       => 'PAID',
							'source'           => 'session_enrollment_only',
							'session'          => $session_code !== '' ? $session_code : null,
						);
					}
				}
			}
		}

		$free         = count( array_filter( $seen, function( $v ) { return $v === 'free'; } ) );
		$paid         = count( $seen ) - $free;
		$total        = count( $seen );
		// $filtered_out reflects only genuinely cancelled items (active=false).
		// Duplicate order lines for the same attendee (e.g. ticket + add-on)
		// are silently deduplicated via $seen and are NOT counted as filtered.
		$filtered_out = $cancelled_count;
		$source_note  = $session_note;
		if ( $skipped_session > 0 ) {
			$source_note .= sprintf( '; %d order lines outside this session', $skipped_session );
		}

		} else {
			// ── No fallback available ─────────────────────────────────────────
			// events/{UUID}/attendees returns 404 (not a valid CVENT path).
			// Flat /attendees?filter=eventId returns 400 "Unsupported filter field".
			// Surface the original order-items error so the user can act on it.
			return self::result( $eve_id, 'error',
				'Order items fetch failed: ' . $order_items->get_error_message(),
				hl_paid: (int) ( $row['eve_paid'] ?? 0 ),
				hl_free: (int) ( $row['eve_free'] ?? 0 ),
				dry_run: $dry_run
			);
		}

	if ( ! $dry_run ) {
		$update_data   = array(
			'cvent_prev_paid'   => (int) ( $row['eve_paid'] ?? 0 ),
			'cvent_prev_free'   => (int) ( $row['eve_free'] ?? 0 ),
			'eve_paid'          => $paid,
			'eve_free'          => $free,
			'cvent_last_synced' => current_time( 'mysql' ),
		);
		$update_format = array( '%d', '%d', '%d', '%d', '%s' );
		// Auto-fill Reg URL from CVENT if the field is currently blank.
		if ( $cvent_reg_url && empty( $row['eve_trainer_url'] ) ) {
			$update_data['eve_trainer_url'] = esc_url_raw( $cvent_reg_url );
			$update_format[]               = '%s';
		}
		// Auto-fill Roster URL if the field is currently blank.
		if ( empty( $row['eve_roster_url'] ) ) {
			$roster_base = Hostlinks_Page_URLs::get_roster();
			if ( $roster_base ) {
				$update_data['eve_roster_url'] = rtrim( $roster_base, '/' ) . '/?eve_id=' . $eve_id;
				$update_format[]              = '%s';
			}
		}
		if ( empty( $row['eve_host_url'] ) ) {
			$auto_host = Hostlinks_Page_URLs::host_url_for_event( (int) $eve_id );
			if ( $auto_host !== '' ) {
				$update_data['eve_host_url'] = $auto_host;
				$update_format[]             = '%s';
			}
		}
		$wpdb->update(
			$table,
			$update_data,
			array( 'eve_id' => $eve_id ),
			$update_format,
			array( '%d' )
		);

		// Append a snapshot to the sync log so we can compute average daily
		// registrations over time. One row per sync per event.
		$wpdb->insert(
			$wpdb->prefix . 'hostlinks_cvent_sync_log',
			array(
				'eve_id'    => $eve_id,
				'synced_at' => current_time( 'mysql' ),
				'paid'      => $paid,
				'free'      => $free,
			),
			array( '%d', '%s', '%d', '%d' )
		);

		// Persist per-attendee order dates + identity for Daily Totals drill-down.
		$order_reg_rows = array();
		$local_idents   = Hostlinks_DB::get_cvent_order_regs_for_event( (int) $eve_id );
		$blank_ids      = array();
		foreach ( $seen as $att_key => $_kind ) {
			$from_expand = array(
				'first_name' => $order_meta[ $att_key ]['first_name'] ?? '',
				'last_name'  => $order_meta[ $att_key ]['last_name'] ?? '',
				'email'      => $order_meta[ $att_key ]['email'] ?? '',
				'company'    => $order_meta[ $att_key ]['company'] ?? '',
			);
			$seed = self::overlay_attendee_identity(
				self::overlay_attendee_identity( $from_expand, self::$attendee_identity_cache[ $att_key ] ?? array() ),
				$local_idents[ $att_key ] ?? array()
			);
			if ( ! self::attendee_identity_present( $seed ) ) {
				$blank_ids[] = $att_key;
			}
		}
		$global_idents = Hostlinks_DB::get_cvent_order_reg_identities( $blank_ids );

		foreach ( $seen as $att_key => $kind ) {
			$meta = $order_meta[ $att_key ] ?? null;
			if ( empty( $meta['order_date'] ) ) {
				continue;
			}
			$ident = array(
				'first_name' => $meta['first_name'] ?? '',
				'last_name'  => $meta['last_name'] ?? '',
				'email'      => $meta['email'] ?? '',
				'company'    => $meta['company'] ?? '',
			);
			$ident = self::overlay_attendee_identity( $ident, self::$attendee_identity_cache[ $att_key ] ?? array() );
			$ident = self::overlay_attendee_identity( $ident, $local_idents[ $att_key ] ?? array() );
			$ident = self::overlay_attendee_identity( $ident, $global_idents[ $att_key ] ?? array() );

			// GET /attendees/{id} only for people we have never stored on this event.
			// expand=attendee is usually an id stub; re-fetching everyone each full sync
			// was ~1000 extra calls/day.
			if ( ! self::attendee_identity_present( $ident ) && ! isset( $local_idents[ $att_key ] ) ) {
				$ident = self::fill_missing_attendee_identity( $att_key, $ident );
			}

			self::$attendee_identity_cache[ $att_key ] = self::overlay_attendee_identity(
				self::$attendee_identity_cache[ $att_key ] ?? self::empty_attendee_identity(),
				$ident
			);

			$order_reg_rows[ $att_key ] = array(
				'order_date' => $meta['order_date'],
				'is_paid'    => ( $kind === 'paid' ) ? 1 : 0,
				'first_name' => $ident['first_name'],
				'last_name'  => $ident['last_name'],
				'email'      => $ident['email'],
				'company'    => $ident['company'],
			);
		}
		Hostlinks_DB::replace_cvent_order_regs( (int) $eve_id, $order_reg_rows );
	}

		$msg = $dry_run
			? sprintf( 'DRY RUN — would write: %d paid, %d free (%d unique attendees, %d items skipped%s).', $paid, $free, $total, $filtered_out, $source_note )
			: sprintf( 'Synced: %d paid, %d free (%d total%s).', $paid, $free, $total, $source_note );

		$r = self::result(
			$eve_id,
			'synced',
			$msg,
			$paid,
			$free,
			$row['cvent_event_title'] ?? '',
			$cvent_id,
			$row['cvent_match_score'] ?? null,
			dry_run: $dry_run,
			hl_paid: (int) ( $row['eve_paid'] ?? 0 ),
			hl_free: (int) ( $row['eve_free'] ?? 0 )
		);

		if ( $dry_run ) {
			$r['attendees_preview'] = $preview;
			$r['filtered_out']      = $filtered_out;
			$r['total_fetched']     = $orders_ok ? count( $order_items ) : 0;
			$r['orders_ok']         = $orders_ok;
		}

		return $r;
	}

	/**
	 * Best-effort name/email/company from an order item's expanded attendee (or contact).
	 *
	 * @return array{first_name:string,last_name:string,email:string,company:string}
	 */
	private static function extract_attendee_identity( array $item ): array {
		$att = ( ! empty( $item['attendee'] ) && is_array( $item['attendee'] ) ) ? $item['attendee'] : array();
		return self::identity_from_attendee_record( $att );
	}

	/**
	 * @param array $att CVENT attendee record (may include nested contact).
	 * @return array{first_name:string,last_name:string,email:string,company:string}
	 */
	public static function identity_from_attendee_record( array $att ): array {
		$contact = ( ! empty( $att['contact'] ) && is_array( $att['contact'] ) ) ? $att['contact'] : array();

		return array(
			'first_name' => trim( (string) ( $att['firstName'] ?? $contact['firstName'] ?? '' ) ),
			'last_name'  => trim( (string) ( $att['lastName'] ?? $contact['lastName'] ?? '' ) ),
			'email'      => trim( (string) ( $att['email'] ?? $contact['email'] ?? '' ) ),
			'company'    => trim( (string) ( $att['company'] ?? $att['companyName'] ?? $contact['company'] ?? $contact['companyName'] ?? '' ) ),
		);
	}

	/**
	 * @return array{first_name:string,last_name:string,email:string,company:string}
	 */
	private static function empty_attendee_identity(): array {
		return array(
			'first_name' => '',
			'last_name'  => '',
			'email'      => '',
			'company'    => '',
		);
	}

	private static function attendee_identity_present( array $ident ): bool {
		return ( $ident['first_name'] ?? '' ) !== ''
			|| ( $ident['last_name'] ?? '' ) !== ''
			|| ( $ident['email'] ?? '' ) !== '';
	}

	/**
	 * @param array{first_name?:string,last_name?:string,email?:string,company?:string} $base
	 * @param array{first_name?:string,last_name?:string,email?:string,company?:string} $overlay
	 * @return array{first_name:string,last_name:string,email:string,company:string}
	 */
	private static function overlay_attendee_identity( array $base, array $overlay ): array {
		$out = array_merge( self::empty_attendee_identity(), $base );
		foreach ( array( 'first_name', 'last_name', 'email', 'company' ) as $k ) {
			if ( $out[ $k ] === '' && ( $overlay[ $k ] ?? '' ) !== '' ) {
				$out[ $k ] = trim( (string) $overlay[ $k ] );
			}
		}
		return $out;
	}

	/**
	 * If identity fields are empty, GET /attendees/{id} (same fallback roster uses).
	 * Uses an in-request cache so the same UUID is fetched at most once per PHP run.
	 *
	 * @param array{first_name:string,last_name:string,email:string,company:string} $ident
	 * @return array{first_name:string,last_name:string,email:string,company:string}
	 */
	public static function fill_missing_attendee_identity( string $attendee_id, array $ident ): array {
		$ident       = self::overlay_attendee_identity( self::empty_attendee_identity(), $ident );
		$attendee_id = Hostlinks_CVENT_API::sanitize_uuid( $attendee_id ) ?: $attendee_id;
		if ( $attendee_id === '' ) {
			return $ident;
		}

		$ident = self::overlay_attendee_identity( $ident, self::$attendee_identity_cache[ $attendee_id ] ?? array() );
		if ( self::attendee_identity_present( $ident ) ) {
			self::$attendee_identity_cache[ $attendee_id ] = $ident;
			return $ident;
		}

		if ( isset( self::$attendee_api_attempted[ $attendee_id ] ) ) {
			return $ident;
		}
		self::$attendee_api_attempted[ $attendee_id ] = true;

		$fetched = Hostlinks_CVENT_API::get_attendee( $attendee_id );
		if ( is_wp_error( $fetched ) || ! is_array( $fetched ) ) {
			self::$attendee_identity_cache[ $attendee_id ] = $ident;
			return $ident;
		}
		$ident = self::overlay_attendee_identity( $ident, self::identity_from_attendee_record( $fetched ) );
		self::$attendee_identity_cache[ $attendee_id ] = $ident;
		return $ident;
	}

	/**
	 * Extract order/registration date from a CVENT order item as Y-m-d in site TZ.
	 * Prefers item "created" (same as roster); falls back to common aliases and attendee registeredAt.
	 */
	private static function normalize_order_date_from_item( array $item ): string {
		$raw = '';
		foreach ( array( 'created', 'createdDate', 'registrationDate', 'orderDate', 'dateCreated', 'registeredDate' ) as $f ) {
			$v = trim( (string) ( $item[ $f ] ?? '' ) );
			if ( $v !== '' ) {
				$raw = $v;
				break;
			}
		}
		if ( $raw === '' && ! empty( $item['attendee'] ) && is_array( $item['attendee'] ) ) {
			foreach ( array( 'registeredAt', 'created', 'registrationDate', 'createdDate' ) as $f ) {
				$v = trim( (string) ( $item['attendee'][ $f ] ?? '' ) );
				if ( $v !== '' ) {
					$raw = $v;
					break;
				}
			}
		}
		if ( $raw === '' ) {
			return '';
		}

		try {
			$dt = new DateTimeImmutable( $raw );
			$dt = $dt->setTimezone( wp_timezone() );
			return $dt->format( 'Y-m-d' );
		} catch ( Exception $e ) {
			if ( preg_match( '/^(\d{4}-\d{2}-\d{2})/', $raw, $m ) ) {
				return $m[1];
			}
			return '';
		}
	}

	/**
	 * Thin wrapper — consolidates to the API class which handles pagination,
	 * UUID sanitisation, and endpoint selection.
	 */
	public static function fetch_attendees_for_event( $cvent_event_id ) {
		return Hostlinks_CVENT_API::get_attendees( $cvent_event_id );
	}

	/**
	 * Remove attendees whose registration status indicates they shouldn't be counted.
	 * Excludes: Cancelled, Declined, Deleted, Test, Waitlisted.
	 * Includes: Registered, Confirmed, Attending, Checked In, Active.
	 *
	 * @param array $attendees
	 * @return array Filtered attendees.
	 */
	public static function filter_valid_attendees( $attendees ) {
		return array_values( array_filter( $attendees, function( $att ) {
			// If no status field present, include by default (conservative).
			if ( ! isset( $att['status'] ) ) {
				return true;
			}
			$s = strtolower( trim( $att['status'] ) );
			// Explicit exclusions.
			$excluded = array( 'cancelled', 'canceled', 'declined', 'deleted', 'test', 'waitlisted', 'waitlist' );
			if ( in_array( $s, $excluded, true ) ) {
				return false;
			}
			// If we have an allowlist match, include it.
			foreach ( self::$valid_statuses as $valid ) {
				if ( false !== strpos( $s, $valid ) ) {
					return true;
				}
			}
			// Unknown status: include (conservative — log-visible in sync output).
			return true;
		} ) );
	}

	/**
	 * Extract all discount-related strings from an attendee record.
	 * Checks multiple possible field locations to be tolerant of API shape variation.
	 *
	 * Priority order:
	 *   1. discounts[] → each item's 'name' field
	 *   2. discount.name  (single-object form)
	 *   3. pricing.discountCode / pricing.discountName
	 *   4. orderItems[].discounts[].name
	 *
	 * @param array $attendee
	 * @return string[] Flat array of discount name/code strings.
	 */
	public static function extract_discount_strings( $attendee ) {
		$strings = array();

		// 1. discounts[] array.
		if ( ! empty( $attendee['discounts'] ) && is_array( $attendee['discounts'] ) ) {
			foreach ( $attendee['discounts'] as $d ) {
				if ( ! empty( $d['name'] ) )        $strings[] = $d['name'];
				if ( ! empty( $d['code'] ) )        $strings[] = $d['code'];
				if ( ! empty( $d['discountCode'] ) ) $strings[] = $d['discountCode'];
			}
		}

		// 2. Single discount object.
		if ( ! empty( $attendee['discount'] ) && is_array( $attendee['discount'] ) ) {
			if ( ! empty( $attendee['discount']['name'] ) ) $strings[] = $attendee['discount']['name'];
			if ( ! empty( $attendee['discount']['code'] ) ) $strings[] = $attendee['discount']['code'];
		}

		// 3. pricing.discountCode / pricing.discountName.
		if ( ! empty( $attendee['pricing'] ) && is_array( $attendee['pricing'] ) ) {
			if ( ! empty( $attendee['pricing']['discountCode'] ) ) $strings[] = $attendee['pricing']['discountCode'];
			if ( ! empty( $attendee['pricing']['discountName'] ) ) $strings[] = $attendee['pricing']['discountName'];
		}

		// 4. orderItems[].discounts[].name.
		if ( ! empty( $attendee['orderItems'] ) && is_array( $attendee['orderItems'] ) ) {
			foreach ( $attendee['orderItems'] as $item ) {
				if ( ! empty( $item['discounts'] ) && is_array( $item['discounts'] ) ) {
					foreach ( $item['discounts'] as $d ) {
						if ( ! empty( $d['name'] ) ) $strings[] = $d['name'];
					}
				}
			}
		}

		return array_unique( array_filter( $strings ) );
	}

	// -------------------------------------------------------------------------
	// Internal helpers
	// -------------------------------------------------------------------------

	/**
	 * Pull CVENT venues.name (object or first list item). Empty if missing or "Custom Location".
	 *
	 * @param array $cvent_event
	 * @return string
	 */
	private static function cvent_venue_raw_name( $cvent_event ) {
		$name = Hostlinks_CVENT_Matcher::event_venue_fields( $cvent_event )['name'];
		if ( '' === $name || 0 === strcasecmp( $name, 'Custom Location' ) ) {
			return '';
		}
		return $name;
	}

	/**
	 * Strip leading CVENT venue prefixes (longest first, case-insensitive).
	 * "at" only matches as a whole word so "Atlanta" is left alone.
	 *
	 * @param string $name
	 * @return string
	 */
	private static function strip_cvent_venue_prefixes( $name ) {
		$name = trim( (string) $name );
		if ( '' === $name ) {
			return '';
		}
		$patterns = array(
			'/^hosted\s+by\s+/i',
			'/^hosted\s+at\s+/i',
			'/^at\s+the\s+/i',
			'/^at:\s*/i',
			'/^at\s+/i',
		);
		$changed = true;
		$guard   = 0;
		while ( $changed && $guard++ < 5 ) {
			$changed = false;
			foreach ( $patterns as $pattern ) {
				$stripped = preg_replace( $pattern, '', $name, 1, $count );
				if ( $count > 0 ) {
					$name    = trim( $stripped );
					$changed = true;
					break;
				}
			}
		}
		return $name;
	}

	/**
	 * Fields to write when Host Name should follow the CVENT venue.
	 * Empty array = leave host_name alone (no usable name, or staff typed something else).
	 *
	 * @param array $row          Current event_details_list row.
	 * @param array $cvent_event  CVENT event object (may include venues).
	 * @return array<string,string>
	 */
	private static function host_name_update_fields( $row, $cvent_event ) {
		$raw   = self::cvent_venue_raw_name( $cvent_event );
		$clean = self::strip_cvent_venue_prefixes( $raw );
		if ( '' === $clean ) {
			return array();
		}

		$current = trim( (string) ( $row['host_name'] ?? '' ) );
		$last    = trim( (string) ( $row['cvent_host_name'] ?? '' ) );

		$looks_cvent = (
			0 === strcasecmp( $current, $raw )
			|| ( '' !== $current && 0 === strcasecmp( self::strip_cvent_venue_prefixes( $current ), $clean ) )
		);

		$overwrite = ( '' === $current || $current === $last || $looks_cvent );
		if ( ! $overwrite ) {
			return array();
		}
		if ( $current === $clean && $last === $clean ) {
			return array();
		}

		return array(
			'host_name'       => $clean,
			'cvent_host_name' => $clean,
		);
	}

	/**
	 * Write Host Name from CVENT venues.name when overwrite rules allow.
	 *
	 * @param int   $eve_id
	 * @param array $row
	 * @param array $cvent_event
	 * @param bool  $dry_run
	 */
	private static function apply_cvent_host_name( $eve_id, $row, $cvent_event, $dry_run ) {
		if ( $dry_run ) {
			return;
		}
		$fields = self::host_name_update_fields( $row, $cvent_event );
		if ( empty( $fields ) ) {
			return;
		}
		global $wpdb;
		$wpdb->update(
			$wpdb->prefix . 'event_details_list',
			$fields,
			array( 'eve_id' => $eve_id ),
			array( '%s', '%s' ),
			array( '%d' )
		);
	}

	/**
	 * If $url is blank, construct the standard CVENT registration URL from the event UUID.
	 * Format: https://web.cvent.com/event/{UUID}/register
	 *
	 * @param string $cvent_id  Sanitized CVENT event UUID.
	 * @param string $url       URL already extracted from the event object (may be blank).
	 * @return string
	 */
	private static function resolve_reg_url( $cvent_id, $url ) {
		if ( $url ) {
			return $url;
		}
		// Construct the standard CVENT registration URL from the event UUID.
		// Format: https://web.cvent.com/event/{UUID}/register
		// This avoids an extra API call to /weblinks.
		if ( $cvent_id ) {
			return 'https://web.cvent.com/event/' . $cvent_id . '/register';
		}
		return '';
	}

	private static function result( $eve_id, $action, $message, $paid = null, $free = null, $cvent_title = null, $cvent_id = null, $score = null, bool $dry_run = false, $hl_paid = null, $hl_free = null ) {
		return array(
			'eve_id'            => $eve_id,
			'dry_run'           => $dry_run,
			'action'            => $action,
			'message'           => $message,
			'paid'              => $paid,
			'free'              => $free,
			'hl_paid'           => $hl_paid,  // current HL stored paid count (for comparison)
			'hl_free'           => $hl_free,  // current HL stored free count (for comparison)
			'cvent_title'       => $cvent_title,
			'cvent_id'          => $cvent_id,
			'score'             => $score,
			'candidates'        => null,
			'attendees_preview' => null,
			'filtered_out'      => null,
			'total_fetched'     => null,
		);
	}
}
