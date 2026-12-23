<?php
/**
 * Plugin Name:       Control Yours Connector
 * Plugin URI:        https://github.com/Control-Yours/User-Login-Watcher-Plugin
 * Description:       Records each user's last login and last admin activity, adds a sortable "Last Login" column to the Users screen, and lists recent logins in a Dashboard widget. Visible to administrators only. Switches off the theme and plugin file editors, reports logins to the Control Yours Admin Dashboard, and sends a site inventory or the site's blog posts when the dashboard asks for them (Settings > CY Connector).
 * Version:           1.10.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Control Yours
 * Author URI:        https://controlyours.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       cy-user-login-watcher
 * Update URI:        https://github.com/Control-Yours/User-Login-Watcher-Plugin
 *
 * @package CY_User_Login_Watcher
 */

/*
 * Load footprint, by request type:
 *
 *  - Front-end visitors (the vast majority of traffic): this file only. It
 *    registers a handful of hooks and runs no queries, adds no scripts, styles
 *    or output. Nothing else is included.
 *  - Logged-in admin screens / admin-ajax / REST: this file records "last
 *    active" at most once every 15 minutes per user (see CY_ULW_Tracker).
 *  - Non-ajax wp-admin page loads: includes/class-cy-ulw-admin.php adds the
 *    Users column and Dashboard widget for administrators.
 *  - wp-admin and admin-ajax: includes/class-cy-ulw-file-editor.php keeps
 *    the theme and plugin file editors switched off (one capability filter).
 *  - wp-admin, cron and WP-CLI: includes/class-cy-ulw-updater.php checks
 *    GitHub for new versions (WordPress schedules this at most hourly).
 *  - Every request type: includes/class-cy-ulw-reporter.php registers hooks
 *    that send logins and activity to the Control Yours Admin Dashboard as
 *    they happen (non-blocking) and a daily snapshot from cron. It does
 *    nothing on a front-end page view.
 *  - The site inventory cron event and the settings screen only:
 *    includes/class-cy-ulw-inventory.php, included by cy_ulw_load_inventory()
 *    when an inventory has been asked for and its one-off cron event runs, or
 *    when an administrator opens Settings > CY Connector. Every other request
 *    pays for one hook registration.
 *  - The blog posts cron event and the settings screen only:
 *    includes/class-cy-ulw-posts.php, included the same way by
 *    cy_ulw_load_posts() when the dashboard has asked for the posts.
 */

defined( 'ABSPATH' ) || exit;

define( 'CY_ULW_VERSION', '1.10.0' );
define( 'CY_ULW_FILE', __FILE__ );
define( 'CY_ULW_BASENAME', plugin_basename( __FILE__ ) );
define( 'CY_ULW_DIR', __DIR__ );
define( 'CY_ULW_SLUG', 'cy-user-login-watcher' );

/** GitHub repository that hosts releases and the update manifest (owner/repo). */
define( 'CY_ULW_GITHUB_REPO', 'Control-Yours/User-Login-Watcher-Plugin' );

/** One-off WP-cron hook that builds and sends the site inventory; see CY_ULW_Inventory. */
define( 'CY_ULW_INVENTORY_HOOK', 'cy_ulw_inventory_run' );

/** One-off WP-cron hook that reads and sends the blog posts; see CY_ULW_Posts. */
define( 'CY_ULW_POSTS_HOOK', 'cy_ulw_posts_run' );

/** Option holding the settings from Settings > CY Connector (one small autoloaded array). */
define( 'CY_ULW_SETTINGS_OPTION', 'cy_ulw_settings' );

/**
 * Default settings.
 *
 * @return array
 */
function cy_ulw_default_settings() {
	return array(
		'tracked_roles'       => cy_ulw_known_roles(),
		'view_roles'          => array( 'administrator' ),
		'activity_minutes'    => 15, // Not on the settings page; change with the cy_ulw_activity_throttle filter.
		'disable_file_editor' => true, // Theme and plugin file editors off; see CY_ULW_File_Editor.
	);
}

/**
 * Roles the plugin recognises as people who work in a site, and therefore
 * tracks by default. Anything else (subscribers, customers, members, agents,
 * dealers, portal clients and whatever a plugin invents) stays untracked until
 * someone ticks it under Settings > CY Connector on that site.
 *
 * @return string[] Role slugs.
 */
function cy_ulw_known_roles() {
	return array(
		'administrator',
		'editor',
		'author',
		'contributor',
		'shop_manager', // WooCommerce staff.
		'client',       // Control Yours' own client login role.
	);
}

/**
 * Saved settings merged over the defaults.
 *
 * @return array
 */
function cy_ulw_settings() {
	$saved = get_option( CY_ULW_SETTINGS_OPTION );
	return array_merge( cy_ulw_default_settings(), is_array( $saved ) ? $saved : array() );
}

/**
 * One setting.
 *
 * @param string $key Setting key.
 * @return mixed
 */
function cy_ulw_setting( $key ) {
	$settings = cy_ulw_settings();
	return isset( $settings[ $key ] ) ? $settings[ $key ] : null;
}

/**
 * Records login and activity timestamps. This is the only code that runs on
 * front-end requests.
 */
final class CY_ULW_Tracker {

	/**
	 * User meta key: Unix timestamp (UTC) of the last successful login.
	 */
	const META_LAST_LOGIN = '_cy_ulw_last_login';

	/**
	 * User meta key: Unix timestamp (UTC) of the last admin/REST activity.
	 */
	const META_LAST_ACTIVE = '_cy_ulw_last_active';

	/**
	 * Option key: Unix timestamp of when the plugin was activated on this site.
	 */
	const OPTION_INSTALLED = 'cy_ulw_installed';

	/**
	 * Default minimum seconds between "last active" writes for one user.
	 */
	const DEFAULT_THROTTLE = 15 * MINUTE_IN_SECONDS;

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'wp_login', array( __CLASS__, 'record_login' ), 10, 2 );
		// One-Time Login (one_time_login plugin) signs users in without firing wp_login.
		add_action( 'one_time_login_logged_in', array( __CLASS__, 'record_one_time_login' ) );
		add_action( 'admin_init', array( __CLASS__, 'maybe_record_activity' ), 1 );
		add_action( 'rest_api_init', array( __CLASS__, 'maybe_record_activity' ), 1 );
	}

	/**
	 * Store the login timestamp when a user signs in.
	 *
	 * @param string  $user_login Username.
	 * @param WP_User $user       User object.
	 */
	public static function record_login( $user_login, $user ) {
		if ( ! ( $user instanceof WP_User ) || ! $user->ID ) {
			return;
		}

		if ( ! self::should_track_user( $user->ID ) ) {
			return;
		}

		$now = time();
		update_user_meta( $user->ID, self::META_LAST_LOGIN, $now );
		update_user_meta( $user->ID, self::META_LAST_ACTIVE, $now );

		/**
		 * Fires after a login has been recorded.
		 *
		 * @param int     $user_id   User ID.
		 * @param int     $timestamp Unix timestamp (UTC).
		 * @param WP_User $user      User object.
		 */
		do_action( 'cy_ulw_login_recorded', $user->ID, $now, $user );
	}

	/**
	 * Record a login made through a One-Time Login link, which bypasses wp_login.
	 *
	 * @param WP_User $user User object passed by the one_time_login_logged_in action.
	 */
	public static function record_one_time_login( $user ) {
		if ( $user instanceof WP_User ) {
			self::record_login( $user->user_login, $user );
		}
	}

	/**
	 * Refresh the "last active" timestamp for the current user, throttled.
	 *
	 * Runs on admin screens, admin-ajax and REST requests. Heartbeat pings are
	 * ignored so an idle tab left open does not count as activity, and cron is
	 * ignored because there is no real user behind it.
	 *
	 * Cost: the meta read is served from the user meta cache WordPress already
	 * primed for capability checks (no query). A write happens at most once per
	 * throttle window per user.
	 */
	public static function maybe_record_activity() {
		if ( wp_doing_cron() || ! is_user_logged_in() ) {
			return;
		}

		/**
		 * Filter whether "last active" tracking is enabled at all.
		 *
		 * @param bool $enabled Default true.
		 */
		if ( ! apply_filters( 'cy_ulw_track_activity', true ) ) {
			return;
		}

		// Ignore Heartbeat API pings from idle tabs.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only comparison of the ajax action name.
		if ( wp_doing_ajax() && isset( $_REQUEST['action'] ) && 'heartbeat' === sanitize_key( wp_unslash( $_REQUEST['action'] ) ) ) {
			return;
		}

		$user_id = get_current_user_id();
		if ( ! self::should_track_user( $user_id ) ) {
			return;
		}

		/**
		 * Filter the minimum number of seconds between "last active" writes.
		 *
		 * @param int $seconds Default 900 (15 minutes).
		 * @param int $user_id User ID.
		 */
		$throttle = (int) apply_filters( 'cy_ulw_activity_throttle', max( 1, (int) cy_ulw_setting( 'activity_minutes' ) ) * MINUTE_IN_SECONDS, $user_id );

		$now  = time();
		$last = (int) get_user_meta( $user_id, self::META_LAST_ACTIVE, true );

		if ( $last && ( $now - $last ) < $throttle ) {
			return;
		}

		update_user_meta( $user_id, self::META_LAST_ACTIVE, $now );

		/**
		 * Fires after a "last active" timestamp has been recorded.
		 *
		 * Throttled like the write itself: at most once per throttle window
		 * (15 minutes by default) per user.
		 *
		 * @param int $user_id   User ID.
		 * @param int $timestamp Unix timestamp (UTC).
		 */
		do_action( 'cy_ulw_activity_recorded', $user_id, $now );
	}

	/**
	 * Whether a given user should be tracked. Also used by the reporter to
	 * decide who belongs in the daily snapshot.
	 *
	 * @param int $user_id User ID.
	 * @return bool
	 */
	public static function should_track_user( $user_id ) {
		/**
		 * Filter whether a specific user should be tracked.
		 *
		 * @param bool $track   Default: true when the user holds at least one tracked role, false otherwise.
		 * @param int  $user_id User ID.
		 */
		return (bool) apply_filters( 'cy_ulw_track_user', self::is_tracked_role( $user_id ), (int) $user_id );
	}

	/**
	 * Roles whose users are tracked: the "Roles tracked" setting (the
	 * recognised roles from cy_ulw_known_roles() unless changed on the site),
	 * with administrators always included. Every other role on the site is
	 * untracked, so a plugin's customer, member or portal role never fills the
	 * list by accident.
	 *
	 * @return string[] Role slugs.
	 */
	public static function tracked_roles() {
		$roles = array_merge( array( 'administrator' ), (array) cy_ulw_setting( 'tracked_roles' ) );

		/**
		 * Filter the roles that are tracked. A user is tracked when they hold
		 * at least one of these.
		 *
		 * @param string[] $roles Default: the "Roles tracked" setting plus administrator.
		 */
		$roles = apply_filters( 'cy_ulw_tracked_roles', $roles );

		/**
		 * Filter roles that must never be tracked, kept for sites that used it
		 * before 1.3.0. Anything listed here is removed from the tracked set.
		 *
		 * @param string[] $roles Default: none.
		 */
		$excluded = apply_filters( 'cy_ulw_excluded_roles', array() );

		$roles = array_diff( array_map( 'strval', (array) $roles ), array_map( 'strval', (array) $excluded ) );
		return array_values( array_unique( array_filter( $roles ) ) );
	}

	/**
	 * Roles that are not tracked on this site: everything registered minus the tracked set.
	 * Used by the dashboard widget's "never logged in" count.
	 *
	 * @return string[] Role slugs.
	 */
	public static function excluded_roles() {
		return array_values( array_diff( array_keys( wp_roles()->roles ), self::tracked_roles() ) );
	}

	/**
	 * Whether a user holds at least one role that is tracked.
	 *
	 * Users with no role at all (for example, multisite users not added to this
	 * site) are not tracked.
	 *
	 * @param int $user_id User ID.
	 * @return bool
	 */
	public static function is_tracked_role( $user_id ) {
		$user = get_userdata( (int) $user_id );
		if ( ! $user || empty( $user->roles ) ) {
			return false;
		}
		return (bool) array_intersect( array_map( 'strval', (array) $user->roles ), self::tracked_roles() );
	}

	/**
	 * Record when tracking began so "no login recorded" can be qualified.
	 *
	 * @param bool $network_wide Whether the plugin is being network-activated.
	 */
	public static function activate( $network_wide = false ) {
		if ( $network_wide && is_multisite() ) {
			foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $site_id ) {
				switch_to_blog( $site_id );
				add_option( self::OPTION_INSTALLED, time(), '', false );
				restore_current_blog();
			}
			return;
		}
		add_option( self::OPTION_INSTALLED, time(), '', false );
	}
}

register_activation_hook( __FILE__, array( 'CY_ULW_Tracker', 'activate' ) );

CY_ULW_Tracker::init();

// Dashboard reporting. Always loaded: logins happen on wp-login.php, activity
// on admin/ajax/REST requests and the daily snapshot on cron. Front-end page
// views only pay for the hook registrations.
require_once CY_ULW_DIR . '/includes/class-cy-ulw-reporter.php';
CY_ULW_Reporter::init();

register_activation_hook( __FILE__, array( 'CY_ULW_Reporter', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'CY_ULW_Reporter', 'deactivate' ) );

/**
 * Include the site inventory class. Called when its cron event runs, when the
 * dashboard asks for an inventory (from the daily snapshot, in cron) and on the
 * settings screen; nothing else needs the file.
 */
function cy_ulw_load_inventory() {
	require_once CY_ULW_DIR . '/includes/class-cy-ulw-inventory.php';
}

/**
 * Run the site inventory. Hooked to the one-off cy_ulw_inventory_run cron
 * event, which exists only after an inventory was asked for.
 */
function cy_ulw_run_inventory() {
	cy_ulw_load_inventory();
	CY_ULW_Inventory::run();
}
add_action( CY_ULW_INVENTORY_HOOK, 'cy_ulw_run_inventory' );

/**
 * Include the blog posts class, and the inventory class whose helpers it uses.
 * Called when its cron event runs, when the dashboard asks for the posts (from
 * the daily snapshot, in cron) and on the settings screen.
 */
function cy_ulw_load_posts() {
	cy_ulw_load_inventory();
	require_once CY_ULW_DIR . '/includes/class-cy-ulw-posts.php';
}

/**
 * Send the blog posts. Hooked to the one-off cy_ulw_posts_run cron event,
 * which exists only after the dashboard asked for them.
 */
function cy_ulw_run_posts() {
	cy_ulw_load_posts();
	CY_ULW_Posts::run();
}
add_action( CY_ULW_POSTS_HOOK, 'cy_ulw_run_posts' );

// File editor switch: the editors are wp-admin screens and save through admin-ajax.
if ( is_admin() ) {
	require_once CY_ULW_DIR . '/includes/class-cy-ulw-file-editor.php';
	CY_ULW_File_Editor::init();
}

// Admin UI: Users column + Dashboard widget. Not needed for ajax or the front end.
if ( is_admin() && ! wp_doing_ajax() ) {
	require_once CY_ULW_DIR . '/includes/class-cy-ulw-admin.php';
	CY_ULW_Admin::init();
	require_once CY_ULW_DIR . '/includes/class-cy-ulw-settings.php';
	CY_ULW_Settings::init();
}

// Updater: needed wherever WordPress checks for or installs plugin updates —
// admin page loads, cron (scheduled checks + auto-updates), WP-CLI, and the one
// admin-ajax action the Plugins screen uses for "Update now". Front-end ajax
// (form submissions etc.) never loads it.
if (
	wp_doing_cron()
	|| ( defined( 'WP_CLI' ) && WP_CLI )
	|| ( is_admin() && ! wp_doing_ajax() )
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only used to decide whether to load the updater; core verifies the nonce for the action itself.
	|| ( wp_doing_ajax() && isset( $_REQUEST['action'] ) && 'update-plugin' === $_REQUEST['action'] )
) {
	require_once CY_ULW_DIR . '/includes/class-cy-ulw-updater.php';
	CY_ULW_Updater::init();
}
