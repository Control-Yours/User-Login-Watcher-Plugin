<?php
/**
 * Dashboard reporting: tells the Control Yours Admin Dashboard about logins
 * and admin activity as they happen, and sends a full list of tracked users
 * once a day so the team can see who has been in each site without logging
 * in to it.
 *
 * Identity: each site generates its own random key the first time it needs
 * one and sends it with every request. The dashboard lists the site as
 * "pending" until someone approves it there, so nothing a stranger posts is
 * shown, and no shared secret has to live in this (public) repository.
 *
 * Loaded on every request type, because logins happen on wp-login.php,
 * activity on admin/ajax/REST requests and the snapshot runs from cron. On an
 * ordinary front-end page view it only registers hooks.
 *
 * Switches: define CY_ULW_DASHBOARD_REPORTING as false in wp-config.php to
 * send nothing from a site, CY_ULW_DASHBOARD_URL to point it at another
 * dashboard, or untick the box under Settings > CY Connector. Staging,
 * development and local copies (home URL on wpenginepowered.com,
 * wpengine.com, .local, .test, .localhost or localhost, or environment type
 * "local" or "development") send nothing unless CY_ULW_DASHBOARD_REPORTING
 * is defined as true; see looks_like_staging().
 *
 * @package CY_User_Login_Watcher
 */

defined( 'ABSPATH' ) || exit;

/**
 * Sends login data to the Admin Dashboard.
 */
final class CY_ULW_Reporter {

	/**
	 * Option (autoloaded array): site_key, last_sent, last_snapshot, last_code,
	 * last_error and disabled. See defaults().
	 */
	const OPTION = 'cy_ulw_reporter';

	/**
	 * WP-cron hook that sends the daily snapshot.
	 */
	const CRON_HOOK = 'cy_ulw_daily_report';

	/**
	 * One-off WP-cron hook that sends a snapshot now, to read what the
	 * dashboard asks for in its answer. A hook of its own, because WordPress
	 * drops a one-off event that falls close to the daily one.
	 */
	const CHECK_HOOK = 'cy_ulw_check_requests';

	/**
	 * Intake endpoint, unless CY_ULW_DASHBOARD_URL overrides it.
	 */
	const DEFAULT_URL = 'https://admin.controlyours.com/api/logins/intake';

	/**
	 * Path of the intake endpoint. base_url() strips it from endpoint() to
	 * find where the dashboard lives, so other paths can be posted to.
	 */
	const INTAKE_PATH = '/api/logins/intake';

	/**
	 * Largest snapshot response body that is read for dashboard requests.
	 * The real answer is a few dozen bytes; anything bigger is not ours.
	 */
	const MAX_RESPONSE_BYTES = 65536;

	/**
	 * Length of the generated site key (32 random bytes as base64url).
	 */
	const SITE_KEY_LENGTH = 43;

	/**
	 * Users fetched per query when building the snapshot.
	 */
	const SNAPSHOT_BATCH = 500;

	/**
	 * Home URL host endings that mark a WP Engine platform address. Staging
	 * and development environments live on these; production sites run on
	 * their own domain.
	 */
	const STAGING_HOST_SUFFIXES = array( '.wpenginepowered.com', '.wpengine.com' );

	/**
	 * Home URL host endings reserved for local development. Local (by WP
	 * Engine) serves its copies on <site>.local; .test and .localhost are
	 * reserved names (RFC 2606, RFC 6761) that no public site can use.
	 */
	const LOCAL_HOST_SUFFIXES = array( '.local', '.test', '.localhost' );

	/**
	 * wp_get_environment_type() values that mark a copy. Local sets "local"
	 * in wp-config.php. WP Engine sets nothing, so its staging and development
	 * installs report "production" and are recognised by host instead.
	 * "staging" is left out on purpose: it adds nothing on WP Engine, and a
	 * live site that still carries the setting from another host or a
	 * developer's wp-config.php would stop reporting without anyone noticing.
	 */
	const COPY_ENVIRONMENT_TYPES = array( 'local', 'development' );

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'cy_ulw_login_recorded', array( __CLASS__, 'on_login' ), 10, 3 );
		add_action( 'cy_ulw_activity_recorded', array( __CLASS__, 'on_activity' ), 10, 2 );
		add_action( self::CRON_HOOK, array( __CLASS__, 'send_snapshot' ) );
		add_action( self::CHECK_HOOK, array( __CLASS__, 'send_snapshot' ) );

		// Sites that updated in place never ran the activation routine, so make
		// sure the daily event exists. One read of the (autoloaded) cron option.
		add_action( 'admin_init', array( __CLASS__, 'maybe_schedule' ) );
		if ( wp_doing_cron() ) {
			add_action( 'init', array( __CLASS__, 'maybe_schedule' ) );
		}

		// Ticking or unticking the settings box takes effect at once rather
		// than on the next admin page load.
		add_action( 'add_option_' . self::OPTION, array( __CLASS__, 'maybe_schedule' ) );
		add_action( 'update_option_' . self::OPTION, array( __CLASS__, 'maybe_schedule' ) );
	}

	/* ---------------------------------------------------------------------
	 * Configuration
	 * ------------------------------------------------------------------ */

	/**
	 * Default option values.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'site_key'      => '',    // Generated once; identifies this site on the dashboard.
			'last_sent'     => 0,     // Unix: last request of any type.
			'last_snapshot' => 0,     // Unix: last snapshot the dashboard accepted (200 or 202).
			'last_code'     => 0,     // HTTP status of the last blocking request (0 = no response).
			'last_error'    => '',    // Short description of the last failure, '' when the last snapshot succeeded.
			'disabled'      => false, // True when the settings checkbox is unticked.
		);
	}

	/**
	 * Saved values merged over the defaults. Generates the site key on first use.
	 *
	 * @return array
	 */
	public static function config() {
		$saved  = get_option( self::OPTION );
		$config = array_merge( self::defaults(), is_array( $saved ) ? $saved : array() );

		if ( '' === (string) $config['site_key'] ) {
			$config['site_key'] = self::generate_key();
			self::save( $config );
		}

		return $config;
	}

	/**
	 * Store the option.
	 *
	 * @param array $config Full option array.
	 */
	private static function save( array $config ) {
		update_option( self::OPTION, $config, true );
	}

	/**
	 * A new random site key: 43 URL-safe characters.
	 *
	 * @return string
	 */
	private static function generate_key() {
		try {
			$key = rtrim( strtr( base64_encode( random_bytes( 32 ) ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Encoding random bytes, not hiding anything.
		} catch ( Exception $e ) {
			$key = '';
		}

		if ( self::SITE_KEY_LENGTH !== strlen( $key ) && function_exists( 'wp_generate_password' ) ) {
			$key = wp_generate_password( self::SITE_KEY_LENGTH, false );
		}

		return (string) $key;
	}

	/**
	 * Where reports are sent.
	 *
	 * Define CY_ULW_DASHBOARD_URL in wp-config.php to point a site at a
	 * different dashboard (e.g. a local build of it).
	 *
	 * @return string
	 */
	public static function endpoint() {
		if ( defined( 'CY_ULW_DASHBOARD_URL' ) && CY_ULW_DASHBOARD_URL ) {
			return (string) CY_ULW_DASHBOARD_URL;
		}
		return self::DEFAULT_URL;
	}

	/**
	 * The dashboard's address without the intake path, for posting to its
	 * other endpoints: endpoint() minus the trailing /api/logins/intake, so
	 * CY_ULW_DASHBOARD_URL moves every request at once. When an override does
	 * not end in that path there is no telling where the rest of that
	 * dashboard lives, so nothing is guessed.
	 *
	 * @return string Without a trailing slash; '' when it cannot be worked out.
	 */
	public static function base_url() {
		$parts = wp_parse_url( self::endpoint() );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return '';
		}

		$path = isset( $parts['path'] ) ? rtrim( (string) $parts['path'], '/' ) : '';
		if ( ! self::ends_with( $path, self::INTAKE_PATH ) ) {
			return '';
		}

		return $parts['scheme'] . '://' . $parts['host'] . ( isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '' ) . substr( $path, 0, -strlen( self::INTAKE_PATH ) );
	}

	/**
	 * Whether reporting is switched off for this site by the wp-config.php constant.
	 *
	 * @return bool
	 */
	public static function disabled_by_constant() {
		return defined( 'CY_ULW_DASHBOARD_REPORTING' ) && ! CY_ULW_DASHBOARD_REPORTING;
	}

	/**
	 * Whether reporting is forced on by the wp-config.php constant. This is how
	 * a staging, development or local copy that someone does want watched opts
	 * back in.
	 *
	 * @return bool
	 */
	public static function forced_by_constant() {
		return defined( 'CY_ULW_DASHBOARD_REPORTING' ) && (bool) CY_ULW_DASHBOARD_REPORTING;
	}

	/**
	 * Whether this looks like a staging, development or local copy of a site.
	 *
	 * Control Yours pushes production to WP Engine staging and development
	 * environments and pulls it into Local all the time. Each copy carries the
	 * plugin and its settings, site key included, so left alone it would
	 * announce itself to the dashboard as a new pending site under a host like
	 * example1stg.wpenginepowered.com or example.local, and the pending list
	 * would fill with copies whose names keep changing. A copy is recognised
	 * by any of:
	 *
	 *  - its home URL host (without "www.") ending in .wpenginepowered.com or
	 *    .wpengine.com; production sites run on their own domain;
	 *  - its home URL host ending in .local, .test or .localhost, or being
	 *    localhost or a loopback address;
	 *  - wp_get_environment_type() returning "local" or "development".
	 *
	 * The install name is deliberately not used: live installs such as
	 * "dcwincdev" happen to end in "dev".
	 *
	 * Cheap: reads the home option WordPress has already loaded, no queries.
	 *
	 * @return bool
	 */
	public static function looks_like_staging() {
		$staging = false;

		$host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		if ( 0 === strpos( $host, 'www.' ) ) {
			$host = substr( $host, 4 );
		}
		foreach ( self::STAGING_HOST_SUFFIXES as $suffix ) {
			if ( self::ends_with( $host, $suffix ) ) {
				$staging = true;
				break;
			}
		}

		if ( ! $staging && self::is_local_host( $host ) ) {
			$staging = true;
		}

		if ( ! $staging && in_array( wp_get_environment_type(), self::COPY_ENVIRONMENT_TYPES, true ) ) {
			$staging = true;
		}

		/**
		 * Filter whether this site counts as a staging, development or local
		 * copy. A copy sends nothing to the Admin Dashboard unless the
		 * CY_ULW_DASHBOARD_REPORTING constant is defined as true.
		 *
		 * @param bool $staging Default: true when the home URL host ends in
		 *                      .wpenginepowered.com, .wpengine.com, .local,
		 *                      .test or .localhost, is localhost or a loopback
		 *                      address, or the environment type is "local" or
		 *                      "development".
		 */
		return (bool) apply_filters( 'cy_ulw_is_staging_site', $staging );
	}

	/**
	 * Whether a home URL host can only be reached from the machine it runs on:
	 * localhost, a loopback address (127.x.x.x, ::1) or a name under .local,
	 * .test or .localhost.
	 *
	 * @param string $host Lower-case host, as parsed from home_url().
	 * @return bool
	 */
	private static function is_local_host( $host ) {
		$host = trim( $host, '[]' ); // wp_parse_url() keeps the brackets around IPv6 addresses.

		if ( 'localhost' === $host || '::1' === $host ) {
			return true;
		}
		if ( 0 === strpos( $host, '127.' ) && false !== filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
			return true;
		}
		foreach ( self::LOCAL_HOST_SUFFIXES as $suffix ) {
			if ( self::ends_with( $host, $suffix ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a string ends with the given suffix. str_ends_with() needs PHP 8.
	 *
	 * @param string $haystack String to test.
	 * @param string $suffix   Ending to look for.
	 * @return bool
	 */
	private static function ends_with( $haystack, $suffix ) {
		$length = strlen( $suffix );
		return $length > 0 && substr( $haystack, -$length ) === $suffix;
	}

	/**
	 * Whether this site reports to the dashboard at all.
	 *
	 * Reads the option directly rather than through config() so that checking
	 * never writes anything.
	 *
	 * @return bool
	 */
	public static function is_enabled() {
		if ( self::disabled_by_constant() ) {
			return false;
		}

		// Staging, development and local copies stay quiet unless the constant
		// says otherwise, so pushing production to staging or pulling it into
		// Local never adds a pending site to the dashboard. Checked before the
		// option and filter: nothing saved on the copied site can switch it
		// back on.
		if ( ! self::forced_by_constant() && self::looks_like_staging() ) {
			return false;
		}

		$saved   = get_option( self::OPTION );
		$enabled = ! ( is_array( $saved ) && ! empty( $saved['disabled'] ) );

		/**
		 * Filter whether this site sends login data to the Admin Dashboard.
		 *
		 * @param bool $enabled Default: true unless the box under Settings > CY Connector
		 *                      is unticked. The CY_ULW_DASHBOARD_REPORTING constant and the
		 *                      staging check (see looks_like_staging()) win over this filter.
		 */
		return (bool) apply_filters( 'cy_ulw_reporting_enabled', $enabled );
	}

	/* ---------------------------------------------------------------------
	 * Events
	 * ------------------------------------------------------------------ */

	/**
	 * Send a "login" event. Runs on the cy_ulw_login_recorded action.
	 *
	 * @param int     $user_id   User ID.
	 * @param int     $timestamp Unix timestamp (UTC).
	 * @param WP_User $user      User object.
	 */
	public static function on_login( $user_id, $timestamp, $user = null ) {
		if ( ! ( $user instanceof WP_User ) ) {
			$user = get_userdata( (int) $user_id );
		}
		if ( $user instanceof WP_User ) {
			self::send_event( 'login', $user );
		}
	}

	/**
	 * Send an "activity" event. Runs on the cy_ulw_activity_recorded action,
	 * which the tracker throttles to once per 15 minutes per user.
	 *
	 * @param int $user_id   User ID.
	 * @param int $timestamp Unix timestamp (UTC).
	 */
	public static function on_activity( $user_id, $timestamp ) {
		$user = get_userdata( (int) $user_id );
		if ( $user instanceof WP_User ) {
			self::send_event( 'activity', $user );
		}
	}

	/**
	 * Fire-and-forget request for one user. Nothing here may slow down or
	 * break the login: the request is non-blocking and every failure is swallowed.
	 *
	 * @param string  $type 'login' or 'activity'.
	 * @param WP_User $user User object.
	 */
	private static function send_event( $type, WP_User $user ) {
		if ( ! self::is_enabled() ) {
			return;
		}

		try {
			$config   = self::config();
			$response = self::post( $type, array( self::user_entry( $user ) ), $config['site_key'], false );

			if ( is_wp_error( $response ) ) {
				// Non-blocking requests only error before anything is sent (bad URL, no transport).
				$config['last_error'] = self::short_error( $response->get_error_message() );
			} else {
				$config['last_sent'] = time();
			}
			self::save( $config );
		} catch ( Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
			// Reporting is best effort; the login itself has already been recorded.
		}
	}

	/* ---------------------------------------------------------------------
	 * Daily snapshot
	 * ------------------------------------------------------------------ */

	/**
	 * Send every tracked user, including those who have never logged in, so the
	 * dashboard can show "never logged in" and drop users that no longer exist.
	 * Runs from the cy_ulw_daily_report cron event (blocking, 10 s timeout).
	 *
	 * @return bool True when the dashboard accepted (200) or parked (202) the snapshot.
	 */
	public static function send_snapshot() {
		if ( ! self::is_enabled() ) {
			return false;
		}

		$ok = false;

		try {
			$config   = self::config();
			$response = self::post( 'snapshot', self::snapshot_users(), $config['site_key'], true, array( 'plugins' => self::snapshot_plugins() ) );

			$config['last_sent'] = time();

			if ( is_wp_error( $response ) ) {
				$config['last_code']  = 0;
				$config['last_error'] = self::short_error( $response->get_error_message() );
			} else {
				$code                = (int) wp_remote_retrieve_response_code( $response );
				$config['last_code'] = $code;

				if ( 200 === $code || 202 === $code ) {
					$config['last_snapshot'] = time();
					$config['last_error']    = '';
					$ok                      = true;
				} else {
					$config['last_error'] = self::describe_code( $code );
				}
			}

			self::save( $config );

			if ( $ok ) {
				self::handle_requests( $response );
			}
		} catch ( Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
			// Never let a reporting failure surface in cron output.
		}

		return $ok;
	}

	/**
	 * Act on what the dashboard asked for in its answer to an accepted
	 * snapshot. The body may carry {"requests": ["inventory", "posts"]}:
	 * "inventory" queues a site inventory (see CY_ULW_Inventory), "posts" the
	 * site's blog posts (see CY_ULW_Posts, since 1.10.0). An empty body,
	 * anything that is not a JSON object, a missing or non-list "requests" and
	 * values this version does not know all change nothing.
	 *
	 * @param array $response wp_remote_post() result of an accepted snapshot.
	 */
	private static function handle_requests( $response ) {
		$body = wp_remote_retrieve_body( $response );
		if ( ! is_string( $body ) || '' === $body || strlen( $body ) > self::MAX_RESPONSE_BYTES ) {
			return;
		}

		$data = json_decode( $body, true );
		if ( ! is_array( $data ) || ! isset( $data['requests'] ) || ! is_array( $data['requests'] ) ) {
			return;
		}

		if ( in_array( 'inventory', $data['requests'], true ) ) {
			cy_ulw_load_inventory();
			CY_ULW_Inventory::request( 'dashboard' );
		}
		if ( in_array( 'posts', $data['requests'], true ) ) {
			cy_ulw_load_posts();
			CY_ULW_Posts::request();
		}
	}

	/**
	 * Every tracked user on this site, in batches so large sites stay within memory.
	 *
	 * Uses the tracker's own rule (not all of the user's roles excluded, plus the
	 * cy_ulw_track_user filter) rather than role__not_in, which would also drop
	 * users who hold an excluded role alongside a tracked one.
	 *
	 * @return array[] One entry per user, see user_entry().
	 */
	private static function snapshot_users() {
		$users = array();
		$paged = 1;

		do {
			$batch = get_users(
				array(
					'number'      => self::SNAPSHOT_BATCH,
					'paged'       => $paged,
					'orderby'     => 'ID',
					'order'       => 'ASC',
					'fields'      => 'all',
					'count_total' => false,
				)
			);

			foreach ( $batch as $user ) {
				if ( CY_ULW_Tracker::should_track_user( $user->ID ) ) {
					$users[] = self::user_entry( $user );
				}
			}

			$paged++;
		} while ( count( $batch ) === self::SNAPSHOT_BATCH );

		return $users;
	}

	/**
	 * Every installed plugin with its folder slug and version, for the daily
	 * snapshot. The dashboard compares the versions with WP Engine's
	 * vulnerability notices and closes the ones this site has already patched.
	 * Uses the inventory's own plugin list, so both report the same slugs. A
	 * failure here leaves the list out (null) rather than losing the snapshot.
	 *
	 * @return array[]|null One { slug, version, active } entry per plugin, or null.
	 */
	private static function snapshot_plugins() {
		try {
			cy_ulw_load_inventory();
			$list = CY_ULW_Inventory::plugins();
			$out  = array();
			foreach ( $list['plugins'] as $plugin ) {
				$out[] = array(
					'slug'    => $plugin['slug'],
					'version' => $plugin['version'],
					'active'  => $plugin['active'],
				);
			}
			return $out;
		} catch ( Throwable $e ) {
			return null;
		}
	}

	/* ---------------------------------------------------------------------
	 * Cron scheduling
	 * ------------------------------------------------------------------ */

	/**
	 * Keep the daily event in step with the enabled state: schedule it when
	 * missing, remove it when reporting is switched off. Runs on admin_init and
	 * at the start of every cron run.
	 */
	public static function maybe_schedule() {
		$next = wp_next_scheduled( self::CRON_HOOK );

		if ( ! self::is_enabled() ) {
			if ( $next ) {
				wp_clear_scheduled_hook( self::CRON_HOOK );
			}
			return;
		}

		if ( ! $next ) {
			self::config(); // Make sure the site key exists before the first snapshot.
			self::schedule();
		}
	}

	/**
	 * Schedule the daily snapshot, starting at a random point in the next hour
	 * so the client sites do not all report at the same minute.
	 */
	public static function schedule() {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + wp_rand( 5, 60 ) * MINUTE_IN_SECONDS, 'daily', self::CRON_HOOK );
		}
	}

	/**
	 * Send a snapshot in the next cron run instead of at its daily time, to
	 * see whether the dashboard asks for anything. Never sends in this request.
	 *
	 * @return bool Whether one is now waiting; false when reporting is off.
	 */
	public static function check_requests() {
		if ( ! self::is_enabled() ) {
			return false;
		}
		if ( ! wp_next_scheduled( self::CHECK_HOOK ) ) {
			wp_schedule_single_event( time(), self::CHECK_HOOK );
		}
		return true;
	}

	/**
	 * Remove the daily snapshot event, and a snapshot, site inventory or blog
	 * posts run that is waiting.
	 */
	public static function unschedule() {
		wp_clear_scheduled_hook( self::CRON_HOOK );
		wp_clear_scheduled_hook( self::CHECK_HOOK );
		wp_clear_scheduled_hook( CY_ULW_INVENTORY_HOOK );
		wp_clear_scheduled_hook( CY_ULW_POSTS_HOOK );
	}

	/**
	 * Activation: create the site key and schedule the daily snapshot.
	 *
	 * @param bool $network_wide Whether the plugin is being network-activated.
	 */
	public static function activate( $network_wide = false ) {
		self::on_each_site( $network_wide, array( __CLASS__, 'install' ) );
	}

	/**
	 * Deactivation: remove the cron event. The option (and the site key) stays
	 * so reactivating does not create a second pending entry on the dashboard.
	 *
	 * @param bool $network_wide Whether the plugin is being network-deactivated.
	 */
	public static function deactivate( $network_wide = false ) {
		self::on_each_site( $network_wide, array( __CLASS__, 'unschedule' ) );
	}

	/**
	 * Per-site activation work.
	 */
	public static function install() {
		self::config();
		if ( self::is_enabled() ) {
			self::schedule();
		}
	}

	/**
	 * Run a callback once, or once per site when network-activating.
	 *
	 * @param bool     $network_wide Whether the action applies to the whole network.
	 * @param callable $callback     What to run.
	 */
	private static function on_each_site( $network_wide, $callback ) {
		if ( $network_wide && is_multisite() ) {
			foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $site_id ) {
				switch_to_blog( $site_id );
				call_user_func( $callback );
				restore_current_blog();
			}
			return;
		}
		call_user_func( $callback );
	}

	/* ---------------------------------------------------------------------
	 * Transport
	 * ------------------------------------------------------------------ */

	/**
	 * POST one report to the dashboard.
	 *
	 * @param string  $type     'login', 'activity' or 'snapshot'.
	 * @param array[] $users    User entries from user_entry().
	 * @param string  $site_key This site's key, sent as the X-CY-Site-Key header.
	 * @param bool    $blocking Wait for the response (snapshot) or fire and forget (events).
	 * @param array   $extra    More top-level keys for the body (the snapshot's "plugins"); null values are left out.
	 * @return array|WP_Error wp_remote_post() result. For non-blocking requests the
	 *                        response code is always empty.
	 */
	private static function post( $type, array $users, $site_key, $blocking, array $extra = array() ) {
		$payload = array(
			'type'    => $type,
			'sent_at' => time(),
			'site'    => self::site_info(),
			'users'   => array_values( $users ),
		);
		$base = $payload;
		// Extra top-level keys (the snapshot's plugin list); a null value, or a
		// key the report already has, is left out.
		foreach ( $extra as $key => $value ) {
			if ( null !== $value && ! array_key_exists( $key, $payload ) ) {
				$payload[ $key ] = $value;
			}
		}
		$body = wp_json_encode( $payload );
		// An extra that can't be encoded must not cost the report itself.
		if ( false === $body && $payload !== $base ) {
			$body = wp_json_encode( $base );
		}

		if ( false === $body ) {
			return new WP_Error( 'cy_ulw_json', 'Could not encode the report as JSON.' );
		}

		return self::request( self::endpoint(), $body, $site_key, $blocking, $blocking ? 10 : 3 );
	}

	/**
	 * POST a ready-made JSON body to another path on the dashboard, with this
	 * site's key, and wait for the answer. For anything that is not a user
	 * report (the site inventory, the blog posts). Obeys the same switches as every other
	 * request: when reporting is off, or this is a staging or local copy,
	 * nothing is sent. Never touches the reporter's own status.
	 *
	 * @param string $path    Path on the dashboard, e.g. '/api/sites/inventory'.
	 * @param string $json    Request body, already JSON-encoded.
	 * @param int    $timeout Seconds to wait for the response.
	 * @return array|WP_Error wp_remote_post() result, or an error when nothing was sent.
	 */
	public static function post_json( $path, $json, $timeout = 15 ) {
		if ( ! self::is_enabled() ) {
			return new WP_Error( 'cy_ulw_disabled', 'Dashboard reporting is switched off for this site.' );
		}

		$base = self::base_url();
		if ( '' === $base ) {
			return new WP_Error( 'cy_ulw_url', 'The dashboard address (CY_ULW_DASHBOARD_URL) does not end in ' . self::INTAKE_PATH . ', so the address for this request cannot be worked out.' );
		}

		$config = self::config();

		return self::request( $base . '/' . ltrim( (string) $path, '/' ), (string) $json, $config['site_key'], true, max( 1, (int) $timeout ) );
	}

	/**
	 * The one place a request to the dashboard is made.
	 *
	 * @param string $url      Full URL.
	 * @param string $body     JSON body.
	 * @param string $site_key This site's key, sent as the X-CY-Site-Key header.
	 * @param bool   $blocking Wait for the response or fire and forget.
	 * @param int    $timeout  Seconds.
	 * @return array|WP_Error wp_remote_post() result.
	 */
	private static function request( $url, $body, $site_key, $blocking, $timeout ) {
		return wp_remote_post(
			$url,
			array(
				'blocking'    => (bool) $blocking,
				'timeout'     => (int) $timeout,
				// A redirect is never a valid intake answer. Following one would turn
				// a Cloudflare Access login page (302) into a misleading "200 OK".
				'redirection' => 0,
				'headers'     => array(
					'Content-Type'  => 'application/json',
					'X-CY-Site-Key' => (string) $site_key,
				),
				'body'        => $body,
				'user-agent'  => 'CY-User-Login-Watcher/' . CY_ULW_VERSION . '; ' . home_url(),
			)
		);
	}

	/**
	 * The "site" block of every report.
	 *
	 * @return array
	 */
	private static function site_info() {
		return array(
			'home_url'       => home_url(),
			'name'           => wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ),
			'install'        => defined( 'PWP_NAME' ) ? (string) PWP_NAME : null, // WP Engine install name.
			'plugin_version' => CY_ULW_VERSION,
			'wp_version'     => (string) get_bloginfo( 'version' ),
			'php_version'    => PHP_VERSION,
		);
	}

	/**
	 * One user as the dashboard expects it. Timestamps are null when nothing
	 * has been recorded yet.
	 *
	 * @param WP_User $user User object.
	 * @return array
	 */
	private static function user_entry( WP_User $user ) {
		$login  = (int) get_user_meta( $user->ID, CY_ULW_Tracker::META_LAST_LOGIN, true );
		$active = (int) get_user_meta( $user->ID, CY_ULW_Tracker::META_LAST_ACTIVE, true );

		return array(
			'id'           => (int) $user->ID,
			'login'        => (string) $user->user_login,
			'display_name' => (string) $user->display_name,
			'email'        => (string) $user->user_email,
			'roles'        => array_values( array_map( 'strval', (array) $user->roles ) ),
			'last_login'   => $login > 0 ? $login : null,
			'last_active'  => $active > 0 ? $active : null,
		);
	}

	/**
	 * Short, body-free description of a failed response, for the settings screen.
	 *
	 * @param int $code HTTP status code.
	 * @return string
	 */
	private static function describe_code( $code ) {
		switch ( (int) $code ) {
			case 0:
				return 'No response from the dashboard';
			case 400:
				return 'HTTP 400: the dashboard rejected the report as invalid';
			case 401:
				return 'HTTP 401: site key missing';
			case 409:
				return 'HTTP 409: site key does not match the one approved on the dashboard';
			case 302:
			case 403:
				return 'HTTP ' . (int) $code . ': blocked in front of the dashboard (Cloudflare Access needs a bypass for the intake path)';
		}
		return 'HTTP ' . (int) $code;
	}

	/**
	 * Trim an error message to something that fits in the option and on screen.
	 *
	 * @param string $message Raw message.
	 * @return string
	 */
	private static function short_error( $message ) {
		$message = trim( wp_strip_all_tags( (string) $message ) );
		if ( strlen( $message ) > 160 ) {
			$message = substr( $message, 0, 157 ) . '...';
		}
		return '' === $message ? 'Request failed' : $message;
	}
}
