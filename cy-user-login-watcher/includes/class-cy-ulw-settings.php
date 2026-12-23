<?php
/**
 * Settings screen: Settings > CY Connector. Loaded only on non-ajax wp-admin
 * requests. Reading settings elsewhere goes through cy_ulw_setting() in the
 * main plugin file.
 *
 * @package CY_User_Login_Watcher
 */

defined( 'ABSPATH' ) || exit;

/**
 * Settings page.
 */
final class CY_ULW_Settings {

	/**
	 * Settings API group / page slug.
	 */
	const PAGE = 'cy-user-login-watcher';

	/**
	 * Nonce action and submit button name of the "Send site inventory now" form.
	 */
	const INVENTORY_ACTION = 'cy_ulw_send_inventory';

	/**
	 * The same for the "Check for requests now" form.
	 */
	const CHECK_ACTION = 'cy_ulw_check_requests';

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'add_page' ) );
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
		add_filter( 'plugin_action_links_' . CY_ULW_BASENAME, array( __CLASS__, 'action_links' ) );
	}

	/**
	 * Add Settings > CY Connector.
	 */
	public static function add_page() {
		$hook = add_options_page(
			__( 'Control Yours Connector', 'cy-user-login-watcher' ),
			__( 'CY Connector', 'cy-user-login-watcher' ),
			'manage_options',
			self::PAGE,
			array( __CLASS__, 'render_page' )
		);

		if ( $hook ) {
			add_action( 'load-' . $hook, array( __CLASS__, 'handle_inventory_request' ) );
			add_action( 'load-' . $hook, array( __CLASS__, 'handle_check_request' ) );
		}
	}

	/**
	 * The "Send site inventory now" button. Runs when the settings screen
	 * loads, before any output. Administrators only, with a nonce. It only
	 * queues the one-off cron event; the inventory itself is built and sent
	 * in cron, never in this request.
	 */
	public static function handle_inventory_request() {
		if ( ! isset( $_POST[ self::INVENTORY_ACTION ] ) ) {
			return;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to send the site inventory.', 'cy-user-login-watcher' ), 403 );
		}
		check_admin_referer( self::INVENTORY_ACTION );

		cy_ulw_load_inventory();
		CY_ULW_Inventory::request( 'button' );

		// Redirect so a reload does not post the form again.
		wp_safe_redirect( admin_url( 'options-general.php?page=' . self::PAGE . '#cy-ulw-inventory' ) );
		exit;
	}

	/**
	 * The "Check for requests now" button. Administrators only, with a nonce.
	 * It only queues the daily report in cron; what the dashboard asks for in
	 * its answer is then sent from cron too.
	 */
	public static function handle_check_request() {
		if ( ! isset( $_POST[ self::CHECK_ACTION ] ) ) {
			return;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to check for requests.', 'cy-user-login-watcher' ), 403 );
		}
		check_admin_referer( self::CHECK_ACTION );

		CY_ULW_Reporter::check_requests();

		wp_safe_redirect( admin_url( 'options-general.php?page=' . self::PAGE . '#cy-ulw-posts' ) );
		exit;
	}

	/**
	 * Settings link on the Plugins row.
	 *
	 * @param string[] $links Existing links.
	 * @return string[]
	 */
	public static function action_links( $links ) {
		array_unshift(
			$links,
			'<a href="' . esc_url( admin_url( 'options-general.php?page=' . self::PAGE ) ) . '">' . esc_html__( 'Settings', 'cy-user-login-watcher' ) . '</a>'
		);
		return $links;
	}

	/**
	 * Register the options and their sanitizers.
	 */
	public static function register() {
		register_setting(
			self::PAGE,
			CY_ULW_SETTINGS_OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize' ),
				'default'           => cy_ulw_default_settings(),
			)
		);
		register_setting(
			self::PAGE,
			CY_ULW_Reporter::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize_reporter' ),
			)
		);
	}

	/**
	 * Validate submitted settings. Unknown roles are dropped. The activity interval is not
	 * exposed on the page; it keeps its default unless the cy_ulw_activity_throttle filter changes it.
	 *
	 * The file editor checkbox posts a hidden 0 before it, so an unticked box arrives as "0".
	 * When the field is missing altogether (the box is shown disabled because wp-config.php
	 * already switches the editors off, or the option is written from code) the saved value stays.
	 *
	 * @param mixed $input Raw input.
	 * @return array
	 */
	public static function sanitize( $input ) {
		$input = is_array( $input ) ? $input : array();
		$known = array_keys( wp_roles()->roles );

		$tracked = isset( $input['tracked_roles'] ) ? array_map( 'sanitize_key', (array) $input['tracked_roles'] ) : array();
		$view    = isset( $input['view_roles'] ) ? array_map( 'sanitize_key', (array) $input['view_roles'] ) : array();

		// Administrators are always tracked; the checkbox is disabled on the page so it never posts.
		$tracked = array_merge( array( 'administrator' ), $tracked );

		return array(
			'tracked_roles'       => array_values( array_unique( array_intersect( $tracked, $known ) ) ),
			'view_roles'          => array_values( array_intersect( $view, $known ) ),
			'disable_file_editor' => isset( $input['disable_file_editor'] ) ? ! empty( $input['disable_file_editor'] ) : (bool) cy_ulw_setting( 'disable_file_editor' ),
		);
	}

	/**
	 * Store the "Send login data" checkbox as the reporter's disabled flag.
	 *
	 * The form only posts an "enabled" field (a hidden 0 followed by the
	 * checkbox). Everything else in the option (site key, timestamps, last
	 * error) is written by CY_ULW_Reporter through update_option(), which
	 * runs through this same sanitizer on admin requests, so an array without
	 * an "enabled" key is passed straight through.
	 *
	 * @param mixed $input Raw input.
	 * @return array
	 */
	public static function sanitize_reporter( $input ) {
		$current = get_option( CY_ULW_Reporter::OPTION );
		$current = is_array( $current ) ? $current : array();

		if ( is_array( $input ) && isset( $input['enabled'] ) ) {
			$current['disabled'] = empty( $input['enabled'] );
			return $current;
		}

		return is_array( $input ) ? $input : $current;
	}

	/**
	 * Output the page.
	 */
	public static function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$settings    = cy_ulw_settings();
		$roles       = wp_roles()->get_names();
		$tracked     = (array) $settings['tracked_roles'];
		$known_roles = cy_ulw_known_roles();
		$reporter    = CY_ULW_Reporter::config();
		$locked   = CY_ULW_Reporter::disabled_by_constant();
		$staging  = ! $locked && ! CY_ULW_Reporter::forced_by_constant() && CY_ULW_Reporter::looks_like_staging();
		$frozen   = $locked || $staging; // Checkbox shown disabled and left out of the form.
		$host     = wp_parse_url( CY_ULW_Reporter::endpoint(), PHP_URL_HOST );

		$editor_saved    = ! empty( $settings['disable_file_editor'] );
		$editor_constant = CY_ULW_File_Editor::disabled_by_constant(); // Checkbox shown ticked and disabled.
		$editor_filtered = ! $editor_constant && CY_ULW_File_Editor::is_disabled() !== $editor_saved;
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Control Yours Connector', 'cy-user-login-watcher' ); ?></h1>
			<form method="post" action="options.php">
				<?php settings_fields( self::PAGE ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Roles tracked', 'cy-user-login-watcher' ); ?></th>
						<td>
							<fieldset>
								<legend class="screen-reader-text"><?php esc_html_e( 'Roles tracked', 'cy-user-login-watcher' ); ?></legend>
								<?php foreach ( $roles as $slug => $name ) : ?>
									<label style="display:block;margin-bottom:4px">
										<input type="checkbox" name="<?php echo esc_attr( CY_ULW_SETTINGS_OPTION ); ?>[tracked_roles][]" value="<?php echo esc_attr( $slug ); ?>" <?php checked( 'administrator' === $slug || in_array( $slug, $tracked, true ) ); ?> <?php disabled( 'administrator' === $slug ); ?>>
										<?php echo esc_html( translate_user_role( $name ) ); ?>
										<?php if ( ! in_array( $slug, $known_roles, true ) ) : ?>
											<span class="description"><?php esc_html_e( '(added by a plugin or theme, off by default)', 'cy-user-login-watcher' ); ?></span>
										<?php endif; ?>
									</label>
								<?php endforeach; ?>
								<p class="description"><?php esc_html_e( 'Logins and activity are recorded for users who hold at least one ticked role; they are the users the Admin Dashboard sees. Administrators, editors, authors, contributors, WooCommerce shop managers and the Client role are on by default. Subscribers, customers and any role a plugin added (members, agents, dealers, portal clients) are off until ticked here, so a store or membership site stays light. Everyone else shows "Not tracked" on the Users screen.', 'cy-user-login-watcher' ); ?></p>
							</fieldset>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Who can see login data', 'cy-user-login-watcher' ); ?></th>
						<td>
							<fieldset>
								<legend class="screen-reader-text"><?php esc_html_e( 'Who can see login data', 'cy-user-login-watcher' ); ?></legend>
								<?php foreach ( $roles as $slug => $name ) : ?>
									<label style="display:block;margin-bottom:4px">
										<input type="checkbox" name="<?php echo esc_attr( CY_ULW_SETTINGS_OPTION ); ?>[view_roles][]" value="<?php echo esc_attr( $slug ); ?>" <?php checked( 'administrator' === $slug || in_array( $slug, $settings['view_roles'], true ) ); ?> <?php disabled( 'administrator' === $slug ); ?>>
										<?php echo esc_html( translate_user_role( $name ) ); ?>
									</label>
								<?php endforeach; ?>
								<p class="description"><?php esc_html_e( 'The Last Login column and the Recent Logins widget are shown to these roles. Administrators always see them.', 'cy-user-login-watcher' ); ?></p>
							</fieldset>
						</td>
					</tr>
				</table>

				<h2><?php esc_html_e( 'Security', 'cy-user-login-watcher' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'File editor', 'cy-user-login-watcher' ); ?></th>
						<td>
							<fieldset>
								<legend class="screen-reader-text"><?php esc_html_e( 'File editor', 'cy-user-login-watcher' ); ?></legend>
								<?php if ( ! $editor_constant ) : ?>
									<input type="hidden" name="<?php echo esc_attr( CY_ULW_SETTINGS_OPTION ); ?>[disable_file_editor]" value="0">
								<?php endif; ?>
								<label>
									<input type="checkbox" name="<?php echo esc_attr( CY_ULW_SETTINGS_OPTION ); ?>[disable_file_editor]" value="1" <?php checked( $editor_constant || $editor_saved ); ?> <?php disabled( $editor_constant ); ?>>
									<?php esc_html_e( 'Switch off the theme and plugin file editors', 'cy-user-login-watcher' ); ?>
								</label>
								<?php if ( $editor_constant ) : ?>
									<p class="description"><?php esc_html_e( 'Already switched off by DISALLOW_FILE_EDIT in wp-config.php.', 'cy-user-login-watcher' ); ?></p>
								<?php else : ?>
									<p class="description"><?php esc_html_e( 'Removes Appearance > Theme File Editor and Plugins > Plugin File Editor for everyone, administrators included, so a stolen admin login cannot be used to change the site\'s PHP code from the browser. Theme and plugin files can still be changed over SFTP or by installing an update. Untick only while someone needs the editor.', 'cy-user-login-watcher' ); ?></p>
								<?php endif; ?>
								<?php if ( $editor_filtered ) : ?>
									<p class="description"><?php esc_html_e( 'The cy_ulw_disable_file_editor filter overrides this box on this site.', 'cy-user-login-watcher' ); ?></p>
								<?php endif; ?>
								<?php if ( is_multisite() ) : ?>
									<p class="description"><?php esc_html_e( 'On a multisite network the editors are in Network Admin, which follows the main site\'s setting.', 'cy-user-login-watcher' ); ?></p>
								<?php endif; ?>
							</fieldset>
						</td>
					</tr>
				</table>

				<h2><?php esc_html_e( 'Dashboard reporting', 'cy-user-login-watcher' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Admin Dashboard', 'cy-user-login-watcher' ); ?></th>
						<td>
							<fieldset>
								<legend class="screen-reader-text"><?php esc_html_e( 'Admin Dashboard', 'cy-user-login-watcher' ); ?></legend>
								<?php if ( ! $frozen ) : ?>
									<input type="hidden" name="<?php echo esc_attr( CY_ULW_Reporter::OPTION ); ?>[enabled]" value="0">
								<?php endif; ?>
								<label>
									<input type="checkbox" name="<?php echo esc_attr( CY_ULW_Reporter::OPTION ); ?>[enabled]" value="1" <?php checked( ! $frozen && empty( $reporter['disabled'] ) ); ?> <?php disabled( $frozen ); ?>>
									<?php esc_html_e( 'Send login data to the Control Yours Admin Dashboard', 'cy-user-login-watcher' ); ?>
								</label>
								<?php if ( $locked ) : ?>
									<p class="description"><?php esc_html_e( 'Switched off by the CY_ULW_DASHBOARD_REPORTING constant in wp-config.php.', 'cy-user-login-watcher' ); ?></p>
								<?php elseif ( $staging ) : ?>
									<p class="description"><?php esc_html_e( 'Switched off on this staging, development or local copy. Define CY_ULW_DASHBOARD_REPORTING as true in wp-config.php to report from here anyway.', 'cy-user-login-watcher' ); ?></p>
								<?php else : ?>
									<p class="description"><?php esc_html_e( 'Logins and admin activity are sent as they happen, and the full list of tracked users once a day, so the team can see who has been in the site without logging in here. The site inventory and the blog posts below are sent only when asked for.', 'cy-user-login-watcher' ); ?></p>
								<?php endif; ?>
							</fieldset>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Status', 'cy-user-login-watcher' ); ?></th>
						<td>
							<p>
								<?php esc_html_e( 'Dashboard:', 'cy-user-login-watcher' ); ?>
								<code><?php echo esc_html( $host ? $host : CY_ULW_Reporter::endpoint() ); ?></code>
							</p>
							<p>
								<?php esc_html_e( 'Site key:', 'cy-user-login-watcher' ); ?>
								<code><?php echo esc_html( substr( (string) $reporter['site_key'], 0, 8 ) ); ?>&hellip;</code>
								<span class="description"><?php esc_html_e( 'The Pending list on the dashboard shows this same prefix; approve the site there to start seeing its logins.', 'cy-user-login-watcher' ); ?></span>
							</p>
							<p>
								<?php esc_html_e( 'Last sent:', 'cy-user-login-watcher' ); ?>
								<?php echo esc_html( self::format_time( (int) $reporter['last_sent'] ) ); ?>
							</p>
							<p>
								<?php esc_html_e( 'Last snapshot:', 'cy-user-login-watcher' ); ?>
								<?php echo esc_html( self::format_time( (int) $reporter['last_snapshot'] ) ); ?>
								<?php if ( 202 === (int) $reporter['last_code'] ) : ?>
									<span class="description"><?php esc_html_e( '(received, waiting for approval on the dashboard)', 'cy-user-login-watcher' ); ?></span>
								<?php endif; ?>
							</p>
							<p>
								<?php esc_html_e( 'Last error:', 'cy-user-login-watcher' ); ?>
								<?php echo esc_html( '' !== (string) $reporter['last_error'] ? $reporter['last_error'] : __( 'None', 'cy-user-login-watcher' ) ); ?>
							</p>
						</td>
					</tr>
				</table>
				<?php submit_button(); ?>
			</form>

			<?php
			cy_ulw_load_posts(); // Brings the inventory class with it.
			$inventory_on = CY_ULW_Reporter::is_enabled();
			$checking     = (bool) wp_next_scheduled( CY_ULW_Reporter::CHECK_HOOK );
			?>
			<h2 id="cy-ulw-inventory"><?php esc_html_e( 'Site inventory', 'cy-user-login-watcher' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Inventory', 'cy-user-login-watcher' ); ?></th>
					<td>
						<form method="post" action="<?php echo esc_url( admin_url( 'options-general.php?page=' . self::PAGE ) ); ?>">
							<?php wp_nonce_field( self::INVENTORY_ACTION ); ?>
							<?php submit_button( __( 'Send site inventory now', 'cy-user-login-watcher' ), 'secondary', self::INVENTORY_ACTION, false, $inventory_on ? array() : array( 'disabled' => 'disabled' ) ); ?>
						</form>
						<?php if ( $inventory_on ) : ?>
							<p class="description"><?php esc_html_e( 'Sends a one-time list of this site\'s structure to the Admin Dashboard, to plan its move to SiteForge: theme, plugins, published pages and the builder each was made with, menus, content types, a media total, and the theme\'s widget areas with the words of their widgets (as shown on the site). No users, form entries, orders, customers, other settings or page content. It runs in the background within a few minutes; reload this screen to see the result. Nothing is sent unless this button is pressed or the dashboard asks for an inventory.', 'cy-user-login-watcher' ); ?></p>
						<?php else : ?>
							<p class="description"><?php esc_html_e( 'Not available while dashboard reporting is switched off for this site (see above).', 'cy-user-login-watcher' ); ?></p>
						<?php endif; ?>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Last result', 'cy-user-login-watcher' ); ?></th>
					<td>
						<p><?php echo esc_html( CY_ULW_Inventory::status_text() ); ?></p>
					</td>
				</tr>
			</table>

			<h2 id="cy-ulw-posts"><?php esc_html_e( 'Blog posts', 'cy-user-login-watcher' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Dashboard requests', 'cy-user-login-watcher' ); ?></th>
					<td>
						<form method="post" action="<?php echo esc_url( admin_url( 'options-general.php?page=' . self::PAGE ) ); ?>">
							<?php wp_nonce_field( self::CHECK_ACTION ); ?>
							<?php submit_button( __( 'Check for requests now', 'cy-user-login-watcher' ), 'secondary', self::CHECK_ACTION, false, $inventory_on ? array() : array( 'disabled' => 'disabled' ) ); ?>
						</form>
						<?php if ( ! $inventory_on ) : ?>
							<p class="description"><?php esc_html_e( 'Not available while dashboard reporting is switched off for this site (see above).', 'cy-user-login-watcher' ); ?></p>
						<?php else : ?>
							<?php if ( $checking ) : ?>
								<p><?php esc_html_e( 'A check is waiting for the next background run, usually within a few minutes. Reload this screen to see the result.', 'cy-user-login-watcher' ); ?></p>
							<?php elseif ( '' !== (string) $reporter['last_error'] ) : ?>
								<?php /* translators: %s: error message. */ ?>
								<p><?php echo esc_html( sprintf( __( 'The last report did not get through, so no request could be read: %s', 'cy-user-login-watcher' ), $reporter['last_error'] ) ); ?></p>
							<?php endif; ?>
							<p class="description"><?php esc_html_e( 'Sends the daily report now and does what the Admin Dashboard asks for in its answer, instead of waiting up to a day. If the team has asked there for this site\'s blog posts, for its move to SiteForge, all published posts are sent: text, picture addresses, categories, tags and author names. If nobody has asked, no posts are sent. Never sent: drafts and private posts, the text of password-protected posts, comments, and authors\' login names or email addresses.', 'cy-user-login-watcher' ); ?></p>
						<?php endif; ?>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Last result', 'cy-user-login-watcher' ); ?></th>
					<td>
						<p><?php echo esc_html( CY_ULW_Posts::status_text() ); ?></p>
					</td>
				</tr>
			</table>
		</div>
		<?php
	}

	/**
	 * "3 hours ago (19 October 2026 14:05)" or "Never".
	 *
	 * @param int $timestamp Unix timestamp, 0 for never.
	 * @return string
	 */
	private static function format_time( $timestamp ) {
		if ( $timestamp <= 0 ) {
			return __( 'Never', 'cy-user-login-watcher' );
		}

		$now = time();
		if ( $timestamp > $now ) {
			$timestamp = $now;
		}

		return sprintf(
			/* translators: 1: human-readable time difference, e.g. "3 hours", 2: exact date and time. */
			__( '%1$s ago (%2$s)', 'cy-user-login-watcher' ),
			human_time_diff( $timestamp, $now ),
			wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $timestamp )
		);
	}
}
