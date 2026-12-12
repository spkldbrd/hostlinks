<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
if ( ! current_user_can( 'manage_options' ) ) {
	wp_die( 'Unauthorized' );
}

$valid_tabs = array(
	'general'           => 'General',
	'event-settings'    => 'Build Request Form',
	'user-access'       => 'User Access',
	'cvent'             => 'CVENT',
	'import-export'     => 'Import / Export',
	'short-links'       => 'Short Links',
	'type-settings'     => 'Type Settings',
	'marketers'         => 'Marketers',
	'instructors'       => 'Instructors',
	'public-event-list' => 'Public Event List',
	'roster'            => 'Roster',
	'alerts'            => 'Alerts',
	'marketing-ops'     => 'Marketing Ops',
	'certificates'        => 'Certificates',
	'automation-api'      => 'Automation API',
);

$current_tab = sanitize_key( $_GET['tab'] ?? 'general' );
if ( 'hotels' === $current_tab ) {
	wp_safe_redirect( admin_url( 'admin.php?page=hostlinks-settings&tab=import-export&hl_ie=hotels' ) );
	exit;
}
if ( ! array_key_exists( $current_tab, $valid_tabs ) ) {
	$current_tab = 'general';
}

$base_url = admin_url( 'admin.php?page=hostlinks-settings' );
?>
<div class="wrap hl-events-wrap hl-admin-page hl-settings-page">
<div class="hl-events-card">
	<div class="hl-events-head">
		<div>
			<h1 class="hl-events-title">Settings</h1>
			<p class="hl-events-sub">Hostlinks configuration</p>
		</div>
	</div>

<nav class="nav-tab-wrapper">
	<?php foreach ( $valid_tabs as $slug => $label ) :
		$url    = add_query_arg( 'tab', $slug, $base_url );
		$active = ( $slug === $current_tab ) ? ' nav-tab-active' : '';
	?>
	<a href="<?php echo esc_url( $url ); ?>"
		class="nav-tab<?php echo $active; ?>"><?php echo esc_html( $label ); ?></a>
	<?php endforeach; ?>
</nav>

<div class="hl-settings-tab-content">

<?php
$hl_embedded = true;

switch ( $current_tab ) {
	case 'general':
		include HOSTLINKS_PLUGIN_DIR . 'admin/settings-general.php';
		break;
	case 'event-settings':
		include HOSTLINKS_PLUGIN_DIR . 'admin/event-request-settings.php';
		break;
	case 'user-access':
		include HOSTLINKS_PLUGIN_DIR . 'admin/user-access.php';
		break;
	case 'cvent':
		include HOSTLINKS_PLUGIN_DIR . 'admin/cvent-settings.php';
		break;
	case 'import-export':
		include HOSTLINKS_PLUGIN_DIR . 'admin/import-export.php';
		break;
	case 'short-links':
		include HOSTLINKS_PLUGIN_DIR . 'admin/short-url-batch.php';
		break;
	case 'type-settings':
		include HOSTLINKS_PLUGIN_DIR . 'admin/type-menu.php';
		break;
	case 'marketers':
		include HOSTLINKS_PLUGIN_DIR . 'admin/marketer-menu.php';
		break;
	case 'instructors':
		include HOSTLINKS_PLUGIN_DIR . 'admin/instructor-menu.php';
		break;
	case 'public-event-list':
		include HOSTLINKS_PLUGIN_DIR . 'admin/public-event-list-settings.php';
		break;
	case 'roster':
		include HOSTLINKS_PLUGIN_DIR . 'admin/settings-roster.php';
		break;
	case 'alerts':
		include HOSTLINKS_PLUGIN_DIR . 'admin/settings-alerts.php';
		break;
	case 'marketing-ops':
		include HOSTLINKS_PLUGIN_DIR . 'admin/settings-marketing-ops.php';
		break;
	case 'certificates':
		include HOSTLINKS_PLUGIN_DIR . 'admin/settings-certificates.php';
		break;
	case 'automation-api':
		include HOSTLINKS_PLUGIN_DIR . 'admin/settings-api.php';
		break;
}
?>

</div><!-- .hl-settings-tab-content -->
</div><!-- .hl-events-card -->
</div><!-- .wrap -->
