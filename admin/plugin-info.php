<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** @var Hostlinks_Updater $updater */
$updater         = Hostlinks_Updater::instance();
$current_version = HOSTLINKS_VERSION;

// Always fetch a fresh release on every page load (admin-only, infrequent).
$release          = $updater->fetch_fresh_release();
$latest_version   = $release ? ltrim( $release->tag_name, 'vV' ) : null;
$update_available = $latest_version && version_compare( $latest_version, $current_version, '>' );

$update_url = admin_url( 'update-core.php' );
$github_url = 'https://github.com/' . HOSTLINKS_GITHUB_USER . '/' . HOSTLINKS_GITHUB_REPO;

// Marketing Ops companion plugin status
$mktops_installed = Hostlinks_MktOps_Installer::is_installed();
$mktops_active    = $mktops_installed && Hostlinks_MktOps_Installer::is_active();
$mktops_version   = $mktops_installed ? Hostlinks_MktOps_Installer::installed_version() : null;

// Certificate Generator companion plugin status
$cert_installed = Hostlinks_Cert_Installer::is_installed();
$cert_active    = $cert_installed && Hostlinks_Cert_Installer::is_active();
$cert_version   = $cert_installed ? Hostlinks_Cert_Installer::installed_version() : null;

// Zoom companion plugin status
$zoom_installed      = Hostlinks_Zoom_Installer::is_installed();
$zoom_active         = $zoom_installed && Hostlinks_Zoom_Installer::is_active();
$zoom_version        = $zoom_installed ? Hostlinks_Zoom_Installer::installed_version() : null;
$zoom_latest         = Hostlinks_Zoom_Installer::latest_remote_version();
$zoom_update_available = $zoom_latest && $zoom_version && version_compare( $zoom_latest, $zoom_version, '>' );

// Surveys companion plugin status
$surveys_installed      = Hostlinks_Surveys_Installer::is_installed();
$surveys_active         = $surveys_installed && Hostlinks_Surveys_Installer::is_active();
$surveys_version        = $surveys_installed ? Hostlinks_Surveys_Installer::installed_version() : null;
$surveys_latest         = Hostlinks_Surveys_Installer::latest_remote_version();
$surveys_update_available = $surveys_latest && $surveys_version && version_compare( $surveys_latest, $surveys_version, '>' );

// Install result notices (from redirect after admin-post handlers)
$hl_mktops_result  = isset( $_GET['hl_mktops'] ) ? sanitize_key( $_GET['hl_mktops'] ) : '';
$hl_cert_result    = isset( $_GET['hl_cert'] )   ? sanitize_key( $_GET['hl_cert'] )   : '';
$hl_zoom_result    = isset( $_GET['hl_zoom'] )   ? sanitize_key( $_GET['hl_zoom'] )   : '';
$hl_surveys_result = isset( $_GET['hl_surveys'] ) ? sanitize_key( $_GET['hl_surveys'] ) : '';
$install_notices  = array(
	'installed'        => array( 'success', '' ), // message filled per-plugin below
	'already_installed'=> array( 'info',    '' ),
	'github_fail'      => array( 'error',   'Could not reach GitHub to fetch the latest release. Check your server\'s outbound connectivity.' ),
	'install_fail'     => array( 'error',   'Installation failed. WordPress could not extract or save the plugin files. Check file permissions.' ),
);
$mktops_notices = array(
	'installed'         => array( 'success', 'Marketing Ops installed successfully. You can now activate it on the Plugins page.' ),
	'already_installed' => array( 'info',    'Marketing Ops is already installed.' ),
	'github_fail'       => array( 'error',   'Could not reach GitHub to fetch the latest release. Check your server\'s outbound connectivity.' ),
	'install_fail'      => array( 'error',   'Installation failed. WordPress could not extract or save the plugin files. Check file permissions.' ),
);
$cert_notices = array(
	'installed'         => array( 'success', 'Certificate Generator installed successfully. You can now activate it on the Plugins page.' ),
	'already_installed' => array( 'info',    'Certificate Generator is already installed.' ),
	'github_fail'       => array( 'error',   'Could not reach GitHub to fetch the latest release. Check your server\'s outbound connectivity.' ),
	'install_fail'      => array( 'error',   'Installation failed. WordPress could not extract or save the plugin files. Check file permissions.' ),
);
$zoom_notices = array(
	'installed'         => array( 'success', 'Hostlinks Zoom installed successfully. You can now activate it on the Plugins page.' ),
	'already_installed' => array( 'info',    'Hostlinks Zoom is already installed.' ),
	'github_fail'       => array( 'error',   'Could not reach GitHub to fetch the latest release. Check your server\'s outbound connectivity.' ),
	'install_fail'      => array( 'error',   'Installation failed. WordPress could not extract or save the plugin files. Check file permissions.' ),
);
$surveys_notices = array(
	'installed'         => array( 'success', 'Hostlinks Surveys installed successfully. You can now activate it on the Plugins page.' ),
	'already_installed' => array( 'info',    'Hostlinks Surveys is already installed.' ),
	'github_fail'       => array( 'error',   'Could not reach GitHub to fetch the latest release. Check your server\'s outbound connectivity.' ),
	'install_fail'      => array( 'error',   'Installation failed. WordPress could not extract or save the plugin files. Check file permissions.' ),
);

if ( isset( $_POST['hostlinks_save_gwu_flag'] ) && current_user_can( 'manage_options' ) ) {
	check_admin_referer( 'hostlinks_gwu_installed' );
	update_option( 'hostlinks_gwu_event_pages_on_main', empty( $_POST['gwu_on_main'] ) ? '0' : '1', false );
}
$gwu_on_main = get_option( 'hostlinks_gwu_event_pages_on_main' ) === '1';
?>
<div class="wrap hl-events-wrap hl-admin-page">
<div class="hl-events-card">
	<div class="hl-events-head">
		<div>
			<h1 class="hl-events-title">Plugin Info</h1>
			<p class="hl-events-sub">Hostlinks <?php echo esc_html( $current_version ); ?><?php echo $update_available ? ' — update available' : ' — up to date'; ?></p>
		</div>
	</div>

	<table class="widefat striped" style="max-width:680px;margin-top:20px;">
		<tbody>
			<tr>
				<th style="width:200px;">Plugin Name</th>
				<td>Hostlinks</td>
			</tr>
			<tr>
				<th>Author</th>
				<td>Digital Solution</td>
			</tr>
			<tr>
				<th>Installed Version</th>
				<td><strong><?php echo esc_html( $current_version ); ?></strong></td>
			</tr>
			<tr>
				<th>Latest Version</th>
				<td>
					<?php if ( $latest_version ) : ?>
						<strong><?php echo esc_html( $latest_version ); ?></strong>
						<?php if ( $update_available ) : ?>
							&nbsp;<span style="color:#d63638;font-weight:600;">&#9650; Update available</span>
						<?php else : ?>
							&nbsp;<span style="color:#00a32a;font-weight:600;">&#10003; Up to date</span>
						<?php endif; ?>
					<?php else : ?>
						<span style="color:#999;">Unable to reach GitHub — check server connectivity.</span>
					<?php endif; ?>
				</td>
			</tr>
			<tr>
				<th>GitHub Repository</th>
				<td><a href="<?php echo esc_url( $github_url ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $github_url ); ?></a></td>
			</tr>
			<?php if ( $release ) : ?>
			<tr>
				<th>Release Notes</th>
				<td>
					<?php
					$notes = trim( $release->body ?? '' );
					echo $notes ? nl2br( esc_html( $notes ) ) : '<em style="color:#999;">No release notes provided.</em>';
					?>
				</td>
			</tr>
			<?php endif; ?>
		</tbody>
	</table>

	<?php if ( $update_available ) : ?>
	<p style="margin-top:20px;">
		<a href="<?php echo esc_url( $update_url ); ?>" class="button button-primary" style="color:#fff;background:#d63638;border-color:#c32d2e;">
			Go to Updates &rarr;
		</a>
	</p>
	<?php endif; ?>

	<p style="color:#999;font-size:12px;margin-top:12px;">
		The latest GitHub release for Hostlinks (and companions below) is checked when this page loads.
	</p>

	<?php /* ── Companion Plugin: Marketing Ops ─────────────────────────── */ ?>
	<h2 style="margin-top:2.5rem;">Companion Plugin — Marketing Ops</h2>

	<?php if ( $hl_mktops_result && isset( $mktops_notices[ $hl_mktops_result ] ) ) :
		[ $notice_type, $notice_msg ] = $mktops_notices[ $hl_mktops_result ];
		$notice_colors = array(
			'success' => 'border:#00a32a;background:#f0f9f0;color:#0a4e22',
			'info'    => 'border:#72aee6;background:#f0f5fb;color:#1d3557',
			'error'   => 'border:#d63638;background:#fdf0f0;color:#6e2020',
		);
		$notice_style = $notice_colors[ $notice_type ] ?? '';
	?>
	<div style="<?php echo esc_attr( $notice_style ); ?>;border-left:4px solid;padding:10px 16px;margin-bottom:16px;border-radius:2px;">
		<?php echo esc_html( $notice_msg ); ?>
	</div>
	<?php endif; ?>

	<table class="widefat striped" style="max-width:680px;">
		<tbody>
			<tr>
				<th style="width:200px;">Plugin Name</th>
				<td>Hostlinks Marketing Ops</td>
			</tr>
			<tr>
				<th>Status</th>
				<td>
					<?php if ( $mktops_active ) : ?>
						<span style="color:#00a32a;font-weight:600;">&#10003; Active</span>
						<?php if ( $mktops_version ) : ?>
							&nbsp;<span style="color:#666;">(v<?php echo esc_html( $mktops_version ); ?>)</span>
						<?php endif; ?>
					<?php elseif ( $mktops_installed ) : ?>
						<span style="color:#996800;font-weight:600;">&#9888; Installed — not activated</span>
						&nbsp;&nbsp;
						<a href="<?php echo esc_url( Hostlinks_MktOps_Installer::activate_url() ); ?>"
						   class="button button-small button-primary">Activate</a>
					<?php else : ?>
						<span style="color:#999;font-weight:600;">&#10007; Not installed</span>
					<?php endif; ?>
				</td>
			</tr>
			<tr>
				<th>GitHub Repository</th>
				<td>
					<?php
					$mktops_url = 'https://github.com/' . Hostlinks_MktOps_Installer::GITHUB_USER . '/' . Hostlinks_MktOps_Installer::GITHUB_REPO;
					?>
					<a href="<?php echo esc_url( $mktops_url ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $mktops_url ); ?></a>
				</td>
			</tr>
			<tr>
				<th>Description</th>
				<td>Adds a marketing analytics hub, manager-level access roles, and the &#x1F4CB; Marketing Ops button to the Hostlinks calendar.</td>
			</tr>
		</tbody>
	</table>

	<?php if ( ! $mktops_installed ) : ?>
	<p style="margin-top:14px;">
		<a href="<?php echo esc_url( Hostlinks_MktOps_Installer::install_url() ); ?>"
		   class="button button-primary"
		   onclick="return confirm('This will download and install the Marketing Ops plugin from GitHub. Continue?');">
			&#11015; Install Marketing Ops Now
		</a>
		&nbsp;
		<span style="color:#999;font-size:12px;">Downloads the latest release directly from GitHub.</span>
	</p>
	<?php endif; ?>

	<?php /* ── Companion Plugin: Certificate Generator ──────────────── */ ?>
	<h2 style="margin-top:2.5rem;">Companion Plugin — Certificate Generator</h2>

	<?php if ( $hl_cert_result && isset( $cert_notices[ $hl_cert_result ] ) ) :
		[ $notice_type, $notice_msg ] = $cert_notices[ $hl_cert_result ];
		$notice_colors = array(
			'success' => 'border:#00a32a;background:#f0f9f0;color:#0a4e22',
			'info'    => 'border:#72aee6;background:#f0f5fb;color:#1d3557',
			'error'   => 'border:#d63638;background:#fdf0f0;color:#6e2020',
		);
		$notice_style = $notice_colors[ $notice_type ] ?? '';
	?>
	<div style="<?php echo esc_attr( $notice_style ); ?>;border-left:4px solid;padding:10px 16px;margin-bottom:16px;border-radius:2px;">
		<?php echo esc_html( $notice_msg ); ?>
	</div>
	<?php endif; ?>

	<table class="widefat striped" style="max-width:680px;">
		<tbody>
			<tr>
				<th style="width:200px;">Plugin Name</th>
				<td>Hostlinks Certificate Generator</td>
			</tr>
			<tr>
				<th>Status</th>
				<td>
					<?php if ( $cert_active ) : ?>
						<span style="color:#00a32a;font-weight:600;">&#10003; Active</span>
						<?php if ( $cert_version ) : ?>
							&nbsp;<span style="color:#666;">(v<?php echo esc_html( $cert_version ); ?>)</span>
						<?php endif; ?>
					<?php elseif ( $cert_installed ) : ?>
						<span style="color:#996800;font-weight:600;">&#9888; Installed — not activated</span>
						&nbsp;&nbsp;
						<a href="<?php echo esc_url( Hostlinks_Cert_Installer::activate_url() ); ?>"
						   class="button button-small button-primary">Activate</a>
					<?php else : ?>
						<span style="color:#999;font-weight:600;">&#10007; Not installed</span>
					<?php endif; ?>
				</td>
			</tr>
			<tr>
				<th>GitHub Repository</th>
				<td>
					<?php
					$cert_repo_url = 'https://github.com/' . Hostlinks_Cert_Installer::GITHUB_USER . '/' . Hostlinks_Cert_Installer::GITHUB_REPO;
					?>
					<a href="<?php echo esc_url( $cert_repo_url ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $cert_repo_url ); ?></a>
				</td>
			</tr>
			<tr>
				<th>Description</th>
				<td>Generates and emails completion certificates for attendees. Adds the &#x1F393; Certificates button to the Hostlinks calendar toolbar.</td>
			</tr>
		</tbody>
	</table>

	<?php if ( ! $cert_installed ) : ?>
	<p style="margin-top:14px;">
		<a href="<?php echo esc_url( Hostlinks_Cert_Installer::install_url() ); ?>"
		   class="button button-primary"
		   onclick="return confirm('This will download and install the Certificate Generator plugin from GitHub. Continue?');">
			&#11015; Install Certificate Generator Now
		</a>
		&nbsp;
		<span style="color:#999;font-size:12px;">Downloads the latest release directly from GitHub.</span>
	</p>
	<?php endif; ?>

	<?php /* ── Companion Plugin: Zoom ─────────────────────────────────── */ ?>
	<h2 style="margin-top:2.5rem;">Companion Plugin — Zoom</h2>

	<?php if ( $hl_zoom_result && isset( $zoom_notices[ $hl_zoom_result ] ) ) :
		[ $notice_type, $notice_msg ] = $zoom_notices[ $hl_zoom_result ];
		$notice_colors = array(
			'success' => 'border:#00a32a;background:#f0f9f0;color:#0a4e22',
			'info'    => 'border:#72aee6;background:#f0f5fb;color:#1d3557',
			'error'   => 'border:#d63638;background:#fdf0f0;color:#6e2020',
		);
		$notice_style = $notice_colors[ $notice_type ] ?? '';
	?>
	<div style="<?php echo esc_attr( $notice_style ); ?>;border-left:4px solid;padding:10px 16px;margin-bottom:16px;border-radius:2px;">
		<?php echo esc_html( $notice_msg ); ?>
	</div>
	<?php endif; ?>

	<table class="widefat striped" style="max-width:680px;">
		<tbody>
			<tr>
				<th style="width:200px;">Plugin Name</th>
				<td>Hostlinks Zoom</td>
			</tr>
			<tr>
				<th>Status</th>
				<td>
					<?php if ( $zoom_active ) : ?>
						<span style="color:#00a32a;font-weight:600;">&#10003; Active</span>
						<?php if ( $zoom_version ) : ?>
							&nbsp;<span style="color:#666;">(v<?php echo esc_html( $zoom_version ); ?>)</span>
						<?php endif; ?>
					<?php elseif ( $zoom_installed ) : ?>
						<span style="color:#996800;font-weight:600;">&#9888; Installed — not activated</span>
						&nbsp;&nbsp;
						<a href="<?php echo esc_url( Hostlinks_Zoom_Installer::activate_url() ); ?>"
						   class="button button-small button-primary">Activate</a>
					<?php else : ?>
						<span style="color:#999;font-weight:600;">&#10007; Not installed</span>
					<?php endif; ?>
				</td>
			</tr>
			<tr>
				<th>Installed Version</th>
				<td>
					<?php if ( $zoom_version ) : ?>
						<strong><?php echo esc_html( $zoom_version ); ?></strong>
					<?php else : ?>
						<span style="color:#999;">—</span>
					<?php endif; ?>
				</td>
			</tr>
			<tr>
				<th>Latest Version</th>
				<td>
					<?php if ( $zoom_latest ) : ?>
						<strong><?php echo esc_html( $zoom_latest ); ?></strong>
						<?php if ( $zoom_update_available ) : ?>
							&nbsp;<span style="color:#d63638;font-weight:600;">&#9650; Update available</span>
						<?php elseif ( $zoom_installed ) : ?>
							&nbsp;<span style="color:#00a32a;font-weight:600;">&#10003; Up to date</span>
						<?php endif; ?>
					<?php else : ?>
						<span style="color:#999;">Unable to reach GitHub — check server connectivity.</span>
					<?php endif; ?>
				</td>
			</tr>
			<tr>
				<th>GitHub Repository</th>
				<td>
					<?php
					$zoom_repo_url = 'https://github.com/' . Hostlinks_Zoom_Installer::GITHUB_USER . '/' . Hostlinks_Zoom_Installer::GITHUB_REPO;
					?>
					<a href="<?php echo esc_url( $zoom_repo_url ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $zoom_repo_url ); ?></a>
				</td>
			</tr>
			<tr>
				<th>Description</th>
				<td>Matches past Zoom classes to cloud recordings and emails replay links to active registrants.</td>
			</tr>
		</tbody>
	</table>

	<?php if ( ! $zoom_installed ) : ?>
	<p style="margin-top:14px;">
		<a href="<?php echo esc_url( Hostlinks_Zoom_Installer::install_url() ); ?>"
		   class="button button-primary"
		   onclick="return confirm('This will download and install the Hostlinks Zoom plugin from GitHub. Continue?');">
			&#11015; Install Hostlinks Zoom Now
		</a>
		&nbsp;
		<span style="color:#999;font-size:12px;">Downloads the latest release directly from GitHub.</span>
	</p>
	<?php elseif ( $zoom_update_available ) : ?>
	<p style="margin-top:14px;">
		<a href="<?php echo esc_url( admin_url( 'update-core.php' ) ); ?>" class="button button-primary" style="color:#fff;background:#d63638;border-color:#c32d2e;">
			Go to Updates &rarr;
		</a>
		&nbsp;
		<span style="color:#999;font-size:12px;">Hostlinks Zoom has its own GitHub updater once activated.</span>
	</p>
	<?php endif; ?>

	<?php /* ── Companion Plugin: Surveys ──────────────────────────────── */ ?>
	<h2 style="margin-top:2.5rem;">Companion Plugin — Surveys</h2>

	<?php if ( $hl_surveys_result && isset( $surveys_notices[ $hl_surveys_result ] ) ) :
		[ $notice_type, $notice_msg ] = $surveys_notices[ $hl_surveys_result ];
		$notice_colors = array(
			'success' => 'border:#00a32a;background:#f0f9f0;color:#0a4e22',
			'info'    => 'border:#72aee6;background:#f0f5fb;color:#1d3557',
			'error'   => 'border:#d63638;background:#fdf0f0;color:#6e2020',
		);
		$notice_style = $notice_colors[ $notice_type ] ?? '';
	?>
	<div style="<?php echo esc_attr( $notice_style ); ?>;border-left:4px solid;padding:10px 16px;margin-bottom:16px;border-radius:2px;">
		<?php echo esc_html( $notice_msg ); ?>
	</div>
	<?php endif; ?>

	<table class="widefat striped" style="max-width:680px;">
		<tbody>
			<tr>
				<th style="width:200px;">Plugin Name</th>
				<td>Hostlinks Surveys</td>
			</tr>
			<tr>
				<th>Status</th>
				<td>
					<?php if ( $surveys_active ) : ?>
						<span style="color:#00a32a;font-weight:600;">&#10003; Active</span>
						<?php if ( $surveys_version ) : ?>
							&nbsp;<span style="color:#666;">(v<?php echo esc_html( $surveys_version ); ?>)</span>
						<?php endif; ?>
					<?php elseif ( $surveys_installed ) : ?>
						<span style="color:#996800;font-weight:600;">&#9888; Installed — not activated</span>
						&nbsp;&nbsp;
						<a href="<?php echo esc_url( Hostlinks_Surveys_Installer::activate_url() ); ?>"
						   class="button button-small button-primary">Activate</a>
					<?php else : ?>
						<span style="color:#999;font-weight:600;">&#10007; Not installed</span>
					<?php endif; ?>
				</td>
			</tr>
			<tr>
				<th>Installed Version</th>
				<td>
					<?php if ( $surveys_version ) : ?>
						<strong><?php echo esc_html( $surveys_version ); ?></strong>
					<?php else : ?>
						<span style="color:#999;">—</span>
					<?php endif; ?>
				</td>
			</tr>
			<tr>
				<th>Latest Version</th>
				<td>
					<?php if ( $surveys_latest ) : ?>
						<strong><?php echo esc_html( $surveys_latest ); ?></strong>
						<?php if ( $surveys_update_available ) : ?>
							&nbsp;<span style="color:#d63638;font-weight:600;">&#9650; Update available</span>
						<?php elseif ( $surveys_installed ) : ?>
							&nbsp;<span style="color:#00a32a;font-weight:600;">&#10003; Up to date</span>
						<?php endif; ?>
					<?php else : ?>
						<span style="color:#999;">Unable to reach GitHub — check server connectivity.</span>
					<?php endif; ?>
				</td>
			</tr>
			<tr>
				<th>GitHub Repository</th>
				<td>
					<?php $surveys_repo_url = 'https://github.com/' . Hostlinks_Surveys_Installer::GITHUB_USER . '/' . Hostlinks_Surveys_Installer::GITHUB_REPO; ?>
					<a href="<?php echo esc_url( $surveys_repo_url ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $surveys_repo_url ); ?></a>
				</td>
			</tr>
			<tr>
				<th>Description</th>
				<td>Creates a Feedback survey page for a past class and emails the link to active registrants.</td>
			</tr>
		</tbody>
	</table>

	<?php if ( ! $surveys_installed ) : ?>
	<p style="margin-top:14px;">
		<a href="<?php echo esc_url( Hostlinks_Surveys_Installer::install_url() ); ?>"
		   class="button button-primary"
		   onclick="return confirm('This will download and install the Hostlinks Surveys plugin from GitHub. Continue?');">
			&#11015; Install Hostlinks Surveys Now
		</a>
		&nbsp;
		<span style="color:#999;font-size:12px;">Downloads the latest release directly from GitHub.</span>
	</p>
	<?php elseif ( $surveys_update_available ) : ?>
	<p style="margin-top:14px;">
		<a href="<?php echo esc_url( admin_url( 'update-core.php' ) ); ?>" class="button button-primary" style="color:#fff;background:#d63638;border-color:#c32d2e;">
			Go to Updates &rarr;
		</a>
		&nbsp;
		<span style="color:#999;font-size:12px;">Hostlinks Surveys has its own GitHub updater once activated.</span>
	</p>
	<?php endif; ?>

	<?php /* ── Related Plugin: GWU Event Pages ───────────────────────── */ ?>
	<h2>Related Plugin — GWU Event Pages</h2>
	<table class="widefat striped">
		<tbody>
			<tr>
				<th style="width:200px;">Plugin Name</th>
				<td>GWU Event Pages</td>
			</tr>
			<tr>
				<th>Description</th>
				<td>Standalone event pages plugin for the main grantwritingusa.com site.</td>
			</tr>
			<tr>
				<th>GitHub Repository</th>
				<td><a href="https://github.com/spkldbrd/gwu-event-pages" target="_blank" rel="noopener">https://github.com/spkldbrd/gwu-event-pages</a></td>
			</tr>
			<tr>
				<th>Main site</th>
				<td>
					<form method="post" class="hl-gwu-installed">
						<?php wp_nonce_field( 'hostlinks_gwu_installed' ); ?>
						<input type="hidden" name="hostlinks_save_gwu_flag" value="1">
						<label>
							<input type="checkbox" name="gwu_on_main" value="1" <?php checked( $gwu_on_main ); ?> onchange="this.form.submit();">
							Already installed on the main site
						</label>
					</form>
					<?php if ( $gwu_on_main ) : ?>
						<p class="hl-gwu-installed-note">Download prompt is off. Uncheck if you still need the latest zip.</p>
					<?php else : ?>
						<p class="hl-gwu-download">
							<a href="https://github.com/spkldbrd/gwu-event-pages/releases/latest" target="_blank" rel="noopener" class="button button-secondary">
								&#11015; Download Latest Release
							</a>
							<span>Opens GitHub — download the zip and install it on grantwritingusa.com.</span>
						</p>
					<?php endif; ?>
				</td>
			</tr>
		</tbody>
	</table>

	<?php /* ── Shortcode Reference ─────────────────────────────────────── */ ?>
	<h2 style="margin-top:2rem;">Shortcode Reference</h2>
	<p style="color:#555;margin-bottom:1rem;">Add these shortcodes to any WordPress page. All shortcodes respect the access settings configured under <strong>Hostlinks → Settings → User Access</strong>.</p>

	<table class="widefat striped" style="max-width:900px;">
		<thead>
			<tr>
				<th style="width:220px;">Shortcode</th>
				<th style="width:200px;">Page / Purpose</th>
				<th>Description</th>
			</tr>
		</thead>
		<tbody>
			<tr>
				<td><code>[eventlisto]</code></td>
				<td><strong>Upcoming Events</strong></td>
				<td>
					Displays the main calendar card grid of all upcoming events (current month forward).
					Includes a marketer <strong>Focus</strong> dropdown to filter to a single marketer's events,
					a <em>Past Events</em> nav link, a <em>Reports</em> nav link (auto-detected once that page is published),
					and the last-synced date below the Upcoming Events button.
					<br><small style="color:#888;">URL parameter: <code>?focus=MARKETER_ID</code></small>
				</td>
			</tr>
			<tr>
				<td><code>[oldeventlisto]</code></td>
				<td><strong>Past Events</strong></td>
				<td>
					Displays past events in the same card grid layout, filtered by year.
					Includes a year dropdown (2022 → next year), a marketer <strong>Focus</strong> dropdown,
					and nav links back to Upcoming Events and Reports.
					<br><small style="color:#888;">URL parameters: <code>?syear=2025</code> &nbsp;|&nbsp; <code>?focus=MARKETER_ID</code></small>
				</td>
			</tr>
			<tr>
				<td><code>[hostlinks_reports]</code></td>
				<td><strong>Reports / Marketer Performance</strong></td>
				<td>
					Month-over-month marketer performance dashboard powered by Chart.js.
					Shows 4 summary stat cards (total registrations, paid, event count, avg per event),
					a multi-line trend chart with toggles for <em>Registrations / Paid Only / Events / Top 5</em>,
					and a sortable marketer summary table.
					Date range selector: 6 Months, 1 Year (default), 2 Years.
					Once published, a <em>Reports</em> button automatically appears in the Upcoming and Past Events nav bars.
					<br><small style="color:#888;">URL parameter: <code>?months=6|12|24</code></small>
				</td>
			</tr>
			<tr>
				<td><code>[public_event_list]</code></td>
				<td><strong>Public Event List</strong></td>
				<td>
					A simplified, publicly accessible listing of upcoming events — no login or access control required.
					Suitable for embedding on a public-facing page where you want to show event dates and locations
					without exposing the full calendar.
				</td>
			</tr>
			<tr>
				<td><code>[hostlinks_roster]</code></td>
				<td><strong>Event Roster</strong></td>
				<td>
					Displays a print-ready attendee roster for a specific event linked to a CVENT ID.
					Loads via AJAX with a loading spinner. Admins see a <em>Refresh Roster</em> button to bypass the cache.
					A <em>Print</em> button triggers landscape layout with the company logo (set under <strong>Settings → Roster</strong>).
					Optional Email and Phone columns can be toggled on for admins.
					<br><small style="color:#888;">URL parameter: <code>?eve_id=EVENT_ID</code> — auto-populated on new events when the Roster URL field is left blank.</small>
				</td>
			</tr>
			<tr>
				<td><code>[hostlinks_event_request_form]</code></td>
				<td><strong>Event Request Form</strong></td>
				<td>
					Renders the front-end event intake form. Visitors can submit structured event requests
					including dates, venue details, hotel recommendations, and host contacts.
					Submissions are stored in a separate <em>Event Requests</em> table and reviewed under
					<strong>Hostlinks → Event Requests</strong> — they are not published immediately.
					<br><small style="color:#888;">Configure notification email and success message under <strong>Settings → Build Request Form</strong>.</small>
				</td>
			</tr>
			<tr>
				<td><code>[hostlinks_certificate_generator]</code></td>
				<td><strong>Certificate Generator</strong></td>
				<td>
					Renders the certificate generation hub — requires the <strong>Hostlinks Certificate Generator</strong> companion plugin.
					Once a page containing this shortcode is published, a &#x1F393; Certificates button automatically appears
					in the Upcoming Events and Reports nav bars (visibility controlled under <strong>Settings &rarr; Certificates</strong>).
					<br><small style="color:#888;">Configure the toolbar button visibility under <strong>Hostlinks &rarr; Settings &rarr; Certificates</strong>.</small>
				</td>
			</tr>
		</tbody>
	</table>

	<h3 style="margin-top:1.5rem;">Tips</h3>
	<ul style="list-style:disc;padding-left:1.5rem;color:#444;line-height:1.8;">
		<li>Each shortcode page should be protected — access mode is configured per-shortcode under <strong>Hostlinks → Settings → User Access</strong>.</li>
		<li>The <strong>Focus dropdown</strong> only lists <em>active</em> marketers. Mark a marketer Inactive under <em>Hostlinks → Marketers</em> to remove them from the dropdown while keeping their historical events intact.</li>
		<li>The <strong>Updated</strong> stamp on Upcoming / Past Events is controlled under CVENT Settings → Frontend Updated stamp (Off, First full sync of day, or All syncs). Default: first full sync of the day.</li>
		<li>Page URL overrides for the nav buttons (Upcoming Events, Past Events, Reports) are configured under <strong>Hostlinks → Settings → General</strong>.</li>
	</ul>

</div><!-- .hl-events-card -->
</div><!-- .wrap -->
