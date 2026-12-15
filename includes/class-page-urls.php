<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Centralizes resolution of the three Hostlinks frontend page URLs.
 *
 * Priority (highest → lowest):
 *   1. Manual override stored in 'hostlinks_page_urls' option.
 *   2. Auto-detect: scan published pages for the shortcode tag (cached 24 h).
 *   3. Hard-coded default path (legacy fallback).
 *
 * Callers should always use the static getters; never hardcode home_url() paths
 * in shortcode files.
 */
class Hostlinks_Page_URLs {

	const OPTION_KEY = 'hostlinks_page_urls';

	// ── Public getters ─────────────────────────────────────────────────────────

	public static function get_upcoming() {
		return self::resolve( 'upcoming', 'eventlisto', '/' );
	}

	public static function get_past_events() {
		return self::resolve( 'past_events', 'oldeventlisto', '/old-event-list/' );
	}

	/**
	 * Returns the Reports page URL, or '' if not found and no default exists.
	 * An empty string means the Reports button should be hidden.
	 */
	public static function get_reports() {
		return self::resolve( 'reports', 'hostlinks_reports', '' );
	}

	/**
	 * Returns the Public Event List page URL, or '' if not found.
	 */
	public static function get_public_event_list() {
		return self::resolve( 'public_event_list', 'public_event_list', '' );
	}

	/**
	 * Returns the Roster front-end page URL, or '' if not found.
	 * Used to auto-populate eve_roster_url on new events.
	 */
	public static function get_roster() {
		return self::resolve( 'roster', 'hostlinks_roster', '' );
	}

	/**
	 * Returns the Event Request Form page URL, or '' if not found.
	 * Used to power the optional "+ Event" button on the upcoming events calendar.
	 */
	public static function get_event_request_form() {
		return self::resolve( 'event_request_form', 'hostlinks_event_request_form', '' );
	}

	/**
	 * Returns the Marketing Hub page URL (page containing [hmo_dashboard_selector]), or '' if not found.
	 * Used to power the optional "Marketing Ops" button on the upcoming events calendar.
	 */
	public static function get_mktops_hub(): string {
		return self::resolve( 'mktops_hub', 'hmo_dashboard_selector', '' );
	}

	/**
	 * Marketing Ops event-detail page ([hmo_event_detail]).
	 * Uses Marketing Ops → Page Links when that plugin is active, then the
	 * same shortcode scan as get_roster(). Empty when the page cannot be found.
	 */
	public static function get_event_detail(): string {
		if ( class_exists( 'HMO_Page_URLs', false ) ) {
			$url = HMO_Page_URLs::get_event_detail();
			if ( is_string( $url ) && $url !== '' ) {
				return $url;
			}
		}
		return self::resolve( 'event_detail', 'hmo_event_detail', '' );
	}

	/**
	 * Host URL for one event: {event detail page}?event_id={eve_id}.
	 * Empty when the detail page cannot be resolved or the id is missing.
	 */
	public static function host_url_for_event( int $eve_id ): string {
		if ( $eve_id < 1 ) {
			return '';
		}
		$base = self::get_event_detail();
		if ( $base === '' ) {
			return '';
		}
		return rtrim( $base, '/' ) . '/?event_id=' . $eve_id;
	}

	/**
	 * Future events (start date today or later, not deleted) and whether each
	 * Host URL already matches the Marketing Ops event page.
	 *
	 * @return array{ok:bool,message:string,base:string,total:int,needs_update:int,unchanged:int,updated:int}
	 */
	public static function future_host_url_status(): array {
		global $wpdb;

		$empty = array(
			'ok'           => false,
			'message'      => '',
			'base'         => '',
			'total'        => 0,
			'needs_update' => 0,
			'unchanged'    => 0,
			'updated'      => 0,
		);

		$base = self::get_event_detail();
		if ( $base === '' ) {
			$empty['message'] = 'The Marketing Ops event page was not found, so Host URLs cannot be generated.';
			return $empty;
		}

		$base  = rtrim( $base, '/' );
		$today = wp_date( 'Y-m-d' );
		$table = $wpdb->prefix . 'event_details_list';
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT eve_id, eve_host_url FROM `{$table}` WHERE eve_start >= %s AND eve_status <> 2",
				$today
			),
			ARRAY_A
		);

		$needs    = 0;
		$same     = 0;
		$pending  = array();
		foreach ( (array) $rows as $row ) {
			$url = $base . '/?event_id=' . (int) $row['eve_id'];
			if ( (string) ( $row['eve_host_url'] ?? '' ) === $url ) {
				$same++;
				continue;
			}
			$needs++;
			$pending[] = array(
				'id'  => (int) $row['eve_id'],
				'url' => $url,
			);
		}

		return array(
			'ok'           => true,
			'message'      => '',
			'base'         => $base,
			'total'        => count( (array) $rows ),
			'needs_update' => $needs,
			'unchanged'    => $same,
			'updated'      => 0,
			'pending'      => $pending,
		);
	}

	/**
	 * Overwrite Host URL on future events with the Marketing Ops event page URL.
	 * Does not change Web / Sign-in URL. Past and deleted events are left as they are.
	 *
	 * @return array{ok:bool,message:string,base:string,total:int,needs_update:int,unchanged:int,updated:int}
	 */
	public static function replace_future_host_urls(): array {
		$status = self::future_host_url_status();
		if ( ! $status['ok'] ) {
			return $status;
		}

		global $wpdb;
		$table   = $wpdb->prefix . 'event_details_list';
		$updated = 0;
		foreach ( $status['pending'] as $row ) {
			$ok = $wpdb->update(
				$table,
				array( 'eve_host_url' => $row['url'] ),
				array( 'eve_id' => $row['id'] ),
				array( '%s' ),
				array( '%d' )
			);
			if ( false !== $ok ) {
				$updated++;
			}
		}

		$status['updated']      = $updated;
		$status['needs_update'] = 0;
		unset( $status['pending'] );

		if ( $updated > 0 && class_exists( 'HMO_REST', false ) && is_callable( array( 'HMO_REST', 'flush_public_events_cache' ) ) ) {
			HMO_REST::flush_public_events_cache();
		}

		return $status;
	}

	/**
	 * Certificate Generator page URL (page containing [hostlinks_certificate_generator]), or ''.
	 */
	public static function get_certificate_hub(): string {
		return self::resolve( 'certificate_hub', 'hostlinks_certificate_generator', '' );
	}

	// ── Settings helpers ───────────────────────────────────────────────────────

	public static function get_overrides() {
		return wp_parse_args( get_option( self::OPTION_KEY, array() ), array(
			'upcoming'            => '',
			'past_events'         => '',
			'reports'             => '',
			'public_event_list'   => '',
			'roster'              => '',
			'event_request_form'  => '',
			'mktops_hub'          => '',
			'certificate_hub'   => '',
		) );
	}

	public static function save_overrides( $upcoming, $past_events, $reports, $public_event_list = '', $roster = '', $event_request_form = '', $mktops_hub = '', $certificate_hub = '' ) {
		update_option( self::OPTION_KEY, array(
			'upcoming'           => esc_url_raw( trim( $upcoming ) ),
			'past_events'        => esc_url_raw( trim( $past_events ) ),
			'reports'            => esc_url_raw( trim( $reports ) ),
			'public_event_list'  => esc_url_raw( trim( $public_event_list ) ),
			'roster'             => esc_url_raw( trim( $roster ) ),
			'event_request_form' => esc_url_raw( trim( $event_request_form ) ),
			'mktops_hub'         => esc_url_raw( trim( $mktops_hub ) ),
			'certificate_hub'    => esc_url_raw( trim( $certificate_hub ) ),
		) );
		self::clear_cache();
	}

	// ── Cache management ───────────────────────────────────────────────────────

	public static function clear_cache() {
		delete_transient( 'hostlinks_page_url_upcoming' );
		delete_transient( 'hostlinks_page_url_past_events' );
		delete_transient( 'hostlinks_page_url_reports' );
		delete_transient( 'hostlinks_page_url_public_event_list' );
		delete_transient( 'hostlinks_page_url_roster' );
		delete_transient( 'hostlinks_page_url_event_request_form' );
		delete_transient( 'hostlinks_page_url_mktops_hub' );
		delete_transient( 'hostlinks_page_url_certificate_hub' );
		// Remove the legacy transient used by Reports in earlier versions.
		delete_transient( 'hostlinks_reports_page_url' );
	}

	// ── Core resolver ──────────────────────────────────────────────────────────

	/**
	 * Resolve a page URL using the three-tier priority.
	 *
	 * @param string $key           One of 'upcoming', 'past_events', 'reports'.
	 * @param string $shortcode     Shortcode tag to search for in page content.
	 * @param string $default_path  home_url() relative path used as last resort.
	 *                              Pass '' to return '' (hide the button) when
	 *                              neither override nor auto-detect finds a page.
	 * @return string               Absolute URL, or '' if nothing found.
	 */
	private static function resolve( $key, $shortcode, $default_path ) {
		// 1. Manual override wins.
		$overrides = self::get_overrides();
		if ( ! empty( $overrides[ $key ] ) ) {
			return $overrides[ $key ];
		}

		// 2. Auto-detect from WordPress page content (transient-cached).
		$transient_key = 'hostlinks_page_url_' . $key;
		$cached        = get_transient( $transient_key );

		if ( $cached === false ) {
			// Not cached yet — run the DB scan.
			global $wpdb;
			$rid = $wpdb->get_var( $wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts}
				 WHERE post_status = 'publish'
				   AND post_type   = 'page'
				   AND post_content LIKE %s
				 LIMIT 1",
				'%' . $wpdb->esc_like( '[' . $shortcode . ']' ) . '%'
			) );
			$cached = $rid ? (string) get_permalink( (int) $rid ) : '';
			// Cache the result for 24 hours.  Empty string is a valid cached
			// value (means "no page found"); false would trigger a re-scan.
			set_transient( $transient_key, $cached, DAY_IN_SECONDS );
		}

		if ( $cached ) {
			return $cached;
		}

		// 3. Hard-coded default fallback.
		return $default_path ? home_url( $default_path ) : '';
	}

	// ── Detection status (used by the settings UI) ─────────────────────────────

	/**
	 * Return an array with the resolved URL and its source for each key.
	 * Used to populate the settings page status table.
	 *
	 * @return array  [ key => [ 'url' => string, 'source' => 'override'|'auto'|'default'|'none' ] ]
	 */
	public static function detection_status() {
		$overrides = self::get_overrides();
		$map       = array(
			'upcoming'           => array( 'shortcode' => 'eventlisto',                    'default_path' => '/' ),
			'past_events'        => array( 'shortcode' => 'oldeventlisto',                 'default_path' => '/old-event-list/' ),
			'reports'            => array( 'shortcode' => 'hostlinks_reports',             'default_path' => '' ),
			'public_event_list'  => array( 'shortcode' => 'public_event_list',             'default_path' => '' ),
			'roster'             => array( 'shortcode' => 'hostlinks_roster', 'default_path' => '' ),
			'event_request_form' => array( 'shortcode' => 'hostlinks_event_request_form',  'default_path' => '' ),
			'mktops_hub'         => array( 'shortcode' => 'hmo_dashboard_selector',        'default_path' => '' ),
			'certificate_hub'    => array( 'shortcode' => 'hostlinks_certificate_generator', 'default_path' => '' ),
		);

		$status = array();
		foreach ( $map as $key => $cfg ) {
			if ( ! empty( $overrides[ $key ] ) ) {
				$status[ $key ] = array( 'url' => $overrides[ $key ], 'source' => 'override' );
				continue;
			}

			$transient_key = 'hostlinks_page_url_' . $key;
			$cached        = get_transient( $transient_key );

			if ( $cached === false ) {
				// Force a scan now so the UI shows live data.
				global $wpdb;
				$rid    = $wpdb->get_var( $wpdb->prepare(
					"SELECT ID FROM {$wpdb->posts}
					 WHERE post_status = 'publish'
					   AND post_type   = 'page'
					   AND post_content LIKE %s
					 LIMIT 1",
					'%' . $wpdb->esc_like( '[' . $cfg['shortcode'] . ']' ) . '%'
				) );
				$cached = $rid ? (string) get_permalink( (int) $rid ) : '';
				set_transient( $transient_key, $cached, DAY_IN_SECONDS );
			}

			if ( $cached ) {
				$status[ $key ] = array( 'url' => $cached, 'source' => 'auto' );
			} elseif ( $cfg['default_path'] ) {
				$status[ $key ] = array( 'url' => home_url( $cfg['default_path'] ), 'source' => 'default' );
			} else {
				$status[ $key ] = array( 'url' => '', 'source' => 'none' );
			}
		}

		return $status;
	}
}
