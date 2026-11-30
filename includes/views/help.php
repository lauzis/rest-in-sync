<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<div class="wrap">
	<h1><?php esc_html_e( 'Help', 'rest-in-sync' ); ?></h1>

	<h2><?php esc_html_e( 'How REST in Sync connects to your live site', 'rest-in-sync' ); ?></h2>
	<p>
		<?php esc_html_e( 'REST in Sync talks to your live WordPress site using the built-in WordPress REST API (wp-json). It does not require a companion plugin on the remote site — any modern WordPress install with the REST API enabled will work, though running REST in Sync on both sites makes post matching more resilient (see "Cron sync checks" below).', 'rest-in-sync' ); ?>
	</p>
	<p>
		<?php esc_html_e( 'When REST in Sync runs on both sites, check "This is the remote server" in Settings on the live/target site only. That disables its own sync cron and manual sync actions (it should never initiate checks or pushes against yet another site), while keeping the meta-fetching REST route it serves for the other site\'s benefit fully active.', 'rest-in-sync' ); ?>
	</p>

	<h2><?php esc_html_e( 'Setting up the connection', 'rest-in-sync' ); ?></h2>

	<h3><?php esc_html_e( 'On this site', 'rest-in-sync' ); ?></h3>
	<p>
		<?php esc_html_e( 'Open the Settings page and fill in:', 'rest-in-sync' ); ?>
	</p>
	<ul style="list-style: disc; margin-left: 2em;">
		<li><?php esc_html_e( 'Site URL — the full URL of the live site, including https://.', 'rest-in-sync' ); ?></li>
		<li><?php esc_html_e( 'Username — a user on the live site with permission to manage the content you want to sync.', 'rest-in-sync' ); ?></li>
		<li><?php esc_html_e( 'Application Password — generated for that user on the live site: 24 letters and digits, usually shown in groups of four. It is not the user\'s login password; if your browser offers to fill the field in, decline, since a login password is refused over REST.', 'rest-in-sync' ); ?></li>
	</ul>
	<p>
		<?php esc_html_e( 'Every request to the live site is sent over HTTPS and authenticated with HTTP Basic Auth using that username and Application Password.', 'rest-in-sync' ); ?>
	</p>

	<h3><?php esc_html_e( 'On the remote (live) site', 'rest-in-sync' ); ?></h3>
	<p>
		<?php esc_html_e( 'For the connection to work, the live site needs:', 'rest-in-sync' ); ?>
	</p>
	<ul style="list-style: disc; margin-left: 2em;">
		<li><?php esc_html_e( 'The WordPress REST API enabled and reachable — it is on by default, but some security plugins or server configurations block wp-json routes for unauthenticated or external requests.', 'rest-in-sync' ); ?></li>
		<li><?php esc_html_e( 'An Application Password for the user entered in Settings, created under Users → Profile → Application Passwords on the live site.', 'rest-in-sync' ); ?></li>
		<li><?php esc_html_e( 'That user must have sufficient capabilities to read and edit the post types being synced. An Editor is enough; avoid an Administrator, since an Application Password can do over REST whatever its user can do.', 'rest-in-sync' ); ?></li>
		<li><?php esc_html_e( 'Each post type selected in "Post Types to Sync" must also be registered with show_in_rest on the live site, using the same REST base (e.g. posts and pages are exposed by default; custom post types need show_in_rest => true).', 'rest-in-sync' ); ?></li>
	</ul>

	<h3><?php esc_html_e( 'Restricting the sync user', 'rest-in-sync' ); ?></h3>
	<p>
		<?php esc_html_e( 'On the live site, with "This is the remote server" checked, enter that user\'s username as the "Sync user" in Settings. Requests made with the sync user\'s Application Password are then limited to the routes the sync uses: reading posts, pages and their revisions, updating an existing post or page, and this plugin\'s version and meta routes. Creating or deleting content, users, settings, plugins, media, batch requests and XML-RPC are refused with HTTP 403, even if the user\'s role would allow them. The same user logging in to wp-admin with their own password is not affected.', 'rest-in-sync' ); ?>
	</p>

	<h3><?php esc_html_e( 'Testing the connection', 'rest-in-sync' ); ?></h3>
	<p>
		<?php esc_html_e( 'The "Test Connection" button on the Settings page sends a request to the live site\'s REST API and retrieves the 10 most recently updated items across the post types selected in "Post Types to Sync". A successful response confirms that the site URL is reachable and the credentials are valid. Any failure (unreachable site, invalid credentials, blocked REST API) is reported inline with the error returned by the site.', 'rest-in-sync' ); ?>
	</p>

	<h3><?php esc_html_e( 'Post types to sync', 'rest-in-sync' ); ?></h3>
	<p>
		<?php esc_html_e( 'The "Post Types to Sync" field on the Settings page lists every public post type registered on this site that supports the REST API — internal block-editor/FSE post types like Patterns, Templates, and Navigation Menus are excluded, since they aren\'t content anyone would sync as an article. Posts and Pages are checked by default; select or deselect post types to control which ones are checked and validated.', 'rest-in-sync' ); ?>
	</p>

	<h2><?php esc_html_e( 'Cron sync checks', 'rest-in-sync' ); ?></h2>
	<p>
		<?php esc_html_e( 'A WP-Cron job runs in the background and periodically compares each syncable post against its counterpart on the live site, so out-of-sync content is flagged automatically instead of only being noticed when you manually check. A post is matched to a remote post by trying its own ID directly first (reliable when this site shares history with the live one, e.g. a clone of its database), then falling back to slug, then a scan for a matching GUID or UUID. ID is tried before slug because slug alone can be ambiguous — for example, WPML can give different language translations of the same article the identical slug, so a slug-only match could resolve to the wrong translation. The first time a match is found, its UUID is written back onto the matched remote post so future checks can match by that shared UUID even if the local slug later changes. Posts flagged out of sync appear on the Sync page, where the "Details" link shows exactly which fields differ.', 'rest-in-sync' ); ?>
	</p>
	<p>
		<?php esc_html_e( 'Writing that UUID back to the remote post only works if the remote site is also running REST in Sync; against a plain WordPress install the write is harmlessly rejected and matching just falls back to slug/GUID. Either way, this job only detects and records sync status — it never changes post content on either site. Pushing content to the live site is always a manual action from the Sync Details page.', 'rest-in-sync' ); ?>
	</p>
	<p>
		<?php esc_html_e( 'If this site runs WPML, each post\'s language is detected automatically and sent along with every remote lookup, since WPML\'s own REST API otherwise limits search/list results to the site\'s default language and would make translated posts falsely appear unmatched.', 'rest-in-sync' ); ?>
	</p>
	<p>
		<?php esc_html_e( 'Before comparing content, both sites\' home URLs are treated as interchangeable, so internal links and embedded media URLs — which always differ between this site and the live site — don\'t by themselves cause a post to be flagged out of sync. Whitespace is also stripped entirely before comparing, and JSON\'s optional "\/" slash-escaping is normalized, so formatting differences in things like a Gutenberg block\'s JSON attributes (extra indentation, or one site escaping slashes and the other not) aren\'t treated as real content drift either. None of this affects the comparison\'s outcome shown elsewhere — the Sync Details page always shows each field\'s exact saved value.', 'rest-in-sync' ); ?>
	</p>
	<p>
		<?php esc_html_e( 'Most custom fields (ACF and others) aren\'t registered for REST access, so the standard WordPress REST API never exposes them and they can\'t be compared by default. If the live site is also running REST in Sync, its own "/rest-in-sync/v1/meta/{id}" route is used instead to fetch every meta key directly, so those fields are properly compared and can trigger an out-of-sync result like any other field. Without that route on the other end, those fields still appear on the Sync Details page for visibility, but can\'t affect the out-of-sync status.', 'rest-in-sync' ); ?>
	</p>
	<p>
		<?php esc_html_e( 'The cron job is configured on the Settings page:', 'rest-in-sync' ); ?>
	</p>
	<ul style="list-style: disc; margin-left: 2em;">
		<li><?php esc_html_e( 'Cron Batch Size — how many posts are checked per cron run (default 10). Keep this modest on sites with many posts, since each post checked means a request to the live site.', 'rest-in-sync' ); ?></li>
		<li><?php esc_html_e( 'Sync Check Interval — how often the cron runs, from every 5 minutes up to every 24 hours (default every 15 minutes).', 'rest-in-sync' ); ?></li>
		<li><?php esc_html_e( 'Resync Threshold (hours) — how long to wait before re-checking a post that has already been checked; posts that have never been checked are always processed first (default 24 hours).', 'rest-in-sync' ); ?></li>
	</ul>
	<p>
		<?php esc_html_e( 'WP-Cron only runs when your site receives a visit, so on low-traffic sites the checks may run later than scheduled. If you need reliable timing, disable WP-Cron\'s page-load trigger (define(\'DISABLE_WP_CRON\', true) in wp-config.php) and trigger it with a real system cron job instead, e.g.:', 'rest-in-sync' ); ?>
	</p>
	<p>
		<code>*/15 * * * * wget -q -O /dev/null "https://your-site.com/wp-cron.php?doing_wp_cron"</code>
	</p>

	<h2><?php esc_html_e( 'Logs', 'rest-in-sync' ); ?></h2>
	<p>
		<?php esc_html_e( 'When "Enable logging" is checked on the Settings page, connection tests, cron sync checks, and manual pushes to the live site are written to daily log files under wp-content/uploads/rest-in-sync-logs/. Errors are always written to PHP\'s error_log, and additionally to these files when logging is enabled.', 'rest-in-sync' ); ?>
	</p>
	<p>
		<?php esc_html_e( 'The Logs page lets you pick which day\'s log file to view, and shows each entry with its timestamp and any relevant context (e.g. the post ID and fields involved). Use "Clear all logs" to delete every log file; you\'ll be asked to confirm first since this cannot be undone.', 'rest-in-sync' ); ?>
	</p>
	<p>
		<?php esc_html_e( 'Logging is useful while setting up the connection or diagnosing an unexpected out-of-sync result, but consider disabling it again afterwards on a site with many posts, since a busy cron schedule will keep writing entries.', 'rest-in-sync' ); ?>
	</p>
</div>
