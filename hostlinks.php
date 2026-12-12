<?php
/**
 * Plugin Name: Hostlinks
 * Plugin URI:  https://digitalsolution.com
 * Description: Event management tool for tracking hosted events, marketers, instructors, and types.
 * Version:     2.11.69
 * Author:      Digital Solution
 * Author URI:  https://digitalsolution.com
 * License:     GPL2
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'HOSTLINKS_VERSION',    '2.11.69' );
define( 'HOSTLINKS_DB_VERSION', '2.11' );
define( 'HOSTLINKS_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'HOSTLINKS_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

define( 'HOSTLINKS_GITHUB_USER', 'spkldbrd' );
define( 'HOSTLINKS_GITHUB_REPO', 'hostlinks' );

require_once HOSTLINKS_PLUGIN_DIR . 'includes/class-db.php';
require_once HOSTLINKS_PLUGIN_DIR . 'includes/class-page-urls.php';
require_once HOSTLINKS_PLUGIN_DIR . 'includes/class-access.php';
require_once HOSTLINKS_PLUGIN_DIR . 'includes/class-hostlinks-toolbar.php';
require_once HOSTLINKS_PLUGIN_DIR . 'includes/class-activation.php';
require_once HOSTLINKS_PLUGIN_DIR . 'includes/class-assets.php';
require_once HOSTLINKS_PLUGIN_DIR . 'includes/class-admin-menus.php';
require_once HOSTLINKS_PLUGIN_DIR . 'includes/class-event-request.php';
require_once HOSTLINKS_PLUGIN_DIR . 'includes/class-event-request-storage.php';
require_once HOSTLINKS_PLUGIN_DIR . 'includes/class-event-request-shortcode.php';
require_once HOSTLINKS_PLUGIN_DIR . 'includes/class-shortcodes.php';
require_once HOSTLINKS_PLUGIN_DIR . 'includes/class-import-export.php';
require_once HOSTLINKS_PLUGIN_DIR . 'includes/class-short-url-batch.php';
require_once HOSTLINKS_PLUGIN_DIR . 'includes/class-hotel-batch.php';
Hostlinks_Hotel_Batch::init();
require_once HOSTLINKS_PLUGIN_DIR . 'includes/class-venue-batch.php';
Hostlinks_Venue_Batch::init();
require_once HOSTLINKS_PLUGIN_DIR . 'includes/class-updater.php';
require_once HOSTLINKS_PLUGIN_DIR . 'includes/class-cvent-api.php';
require_once HOSTLINKS_PLUGIN_DIR . 'includes/class-cvent-matcher.php';
require_once HOSTLINKS_PLUGIN_DIR . 'includes/class-cvent-sync.php';
require_once HOSTLINKS_PLUGIN_DIR . 'includes/class-cvent-scheduler.php';
require_once HOSTLINKS_PLUGIN_DIR . 'includes/class-cvent-sync-log.php';
require_once HOSTLINKS_PLUGIN_DIR . 'includes/class-mktops-installer.php';
require_once HOSTLINKS_PLUGIN_DIR . 'includes/class-cert-installer.php';
require_once HOSTLINKS_PLUGIN_DIR . 'includes/class-zoom-installer.php';
require_once HOSTLINKS_PLUGIN_DIR . 'includes/class-surveys-installer.php';
require_once HOSTLINKS_PLUGIN_DIR . 'includes/class-instructor-api.php';
require_once HOSTLINKS_PLUGIN_DIR . 'includes/class-emailcraft-push.php';
require_once HOSTLINKS_PLUGIN_DIR . 'includes/class-roster.php';

// Activation: create DB tables + detect theme conflict in one hook
register_activation_hook( __FILE__, array( 'Hostlinks_Activation', 'on_activate' ) );
register_deactivation_hook( __FILE__, array( 'Hostlinks_EmailCraft_Push', 'deactivate' ) );

new Hostlinks_Activation();

Hostlinks_Updater::init( __FILE__, HOSTLINKS_GITHUB_USER, HOSTLINKS_GITHUB_REPO );

// Run schema upgrades on every load — safe because dbDelta only alters when needed
add_action( 'plugins_loaded', array( 'Hostlinks_DB', 'maybe_upgrade' ) );

// Front-end access control (registers AJAX search hook)
Hostlinks_Access::init();

// Event request intake shortcode + submission handler
new Hostlinks_Event_Request_Shortcode();

// CVENT daily sync scheduler
Hostlinks_CVENT_Scheduler::init();

// Marketing Ops one-click installer (admin-post action)
Hostlinks_MktOps_Installer::init();

// Certificate Generator one-click installer (admin-post action)
Hostlinks_Cert_Installer::init();

// Zoom companion one-click installer (admin-post action)
Hostlinks_Zoom_Installer::init();

// Surveys companion one-click installer (admin-post action)
Hostlinks_Surveys_Installer::init();

// Automation REST API (instructor assignment + read endpoints)
Hostlinks_Instructor_API::init();

// Push upcoming-events snapshot to EmailCraft (server-side ingest)
Hostlinks_EmailCraft_Push::init();

// Marketing Ops integration: one-time detection notice + dismiss handler.
add_action( 'admin_init',    'hostlinks_handle_mktops_dismiss' );
add_action( 'admin_notices', 'hostlinks_mktops_detection_notice' );

function hostlinks_handle_mktops_dismiss() {
	if ( empty( $_GET['hl_mktops_action'] ) ) {
		return;
	}
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	check_admin_referer( 'hostlinks_mktops_notice' );

	$action = sanitize_key( $_GET['hl_mktops_action'] );
	update_option( 'hostlinks_mktops_prompt_dismissed', '1' );

	$redirect = remove_query_arg( array( 'hl_mktops_action', '_wpnonce' ) );
	if ( $action === 'yes' ) {
		$redirect = admin_url( 'admin.php?page=hostlinks-settings&tab=marketing-ops' );
	}
	wp_safe_redirect( $redirect );
	exit;
}

function hostlinks_mktops_detection_notice() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	if ( get_option( 'hostlinks_mktops_prompt_dismissed' ) === '1' ) {
		return;
	}
	if ( ! Hostlinks_Page_URLs::get_mktops_hub() ) {
		return;
	}
	$yes_url     = wp_nonce_url( add_query_arg( 'hl_mktops_action', 'yes' ),     'hostlinks_mktops_notice' );
	$dismiss_url = wp_nonce_url( add_query_arg( 'hl_mktops_action', 'dismiss' ), 'hostlinks_mktops_notice' );
	?>
	<div class="notice notice-info" style="display:flex;align-items:center;gap:16px;padding:12px 16px;flex-wrap:wrap;">
		<p style="margin:0;flex:1 1 auto;"><strong>Hostlinks:</strong> A <strong>Marketing Hub</strong> page was detected on your site. Would you like to enable the <strong>&#x1F4CB; Marketing Ops</strong> button on the Hostlinks calendar?</p>
		<a href="<?php echo esc_url( $yes_url ); ?>" class="button button-primary" style="white-space:nowrap;">Yes, enable it</a>
		<a href="<?php echo esc_url( $dismiss_url ); ?>" class="button button-secondary" style="white-space:nowrap;">Not Now</a>
	</div>
	<?php
}

// Roster finalize cron: re-fetch and permanently cache attendees 5 days after event end.
add_action( 'hostlinks_roster_finalize', function( $cvent_id, $eve_id ) {
	$cache_key = Hostlinks_Roster::CACHE_PREFIX . md5( $cvent_id );
	delete_transient( $cache_key );
	$items = Hostlinks_CVENT_API::get_roster_order_items( $cvent_id );
	if ( ! is_wp_error( $items ) ) {
		set_transient( $cache_key, $items, 0 ); // 0 = permanent
	}
}, 10, 2 );
