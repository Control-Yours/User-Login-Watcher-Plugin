<?php
/**
 * Blog posts: sends the site's published posts, text included, to the Control
 * Yours Admin Dashboard, so that they can be copied into SiteForge Studio
 * when the site moves there.
 *
 * Nothing is sent unless staff asked for it. There is one way to ask: the
 * dashboard answers the daily snapshot with {"requests": ["posts"]} (see
 * CY_ULW_Reporter::handle_requests()). "Check for requests now" under
 * Settings > CY Connector only sends that snapshot sooner. The dashboard
 * refuses posts it did not ask for, and it repeats the request in every
 * answer until a whole set has arrived.
 *
 * It works as the site inventory does (CY_ULW_Inventory, whose helpers it
 * uses): the request queues the one-off cy_ulw_posts_run cron event, the posts
 * are read and sent there and never in a login, admin or front-end request, a
 * run that takes too long pauses and continues in the next one, and everything
 * goes through CY_ULW_Reporter::post_json(), so the same switches apply.
 *
 * What is sent of a post: its address, title, dates, categories, tags,
 * excerpt, SEO fields, featured image, and its text as HTML. See post().
 * What is never sent:
 *
 *  - drafts, private and scheduled posts, comments and custom fields;
 *  - the text, excerpt, SEO fields and picture of a post behind a password.
 *    Its text does not even leave the database;
 *  - an author's login name, email address, user ID or author page address.
 *    Only the public name goes, and not when that is the login name or an
 *    email address itself. See author().
 *
 * Reading must not change the site or call out, and no other plugin's code
 * should have a say in the text (share buttons, related posts, lazy loading).
 * So the_content is not run. WordPress's plain text functions are called one
 * by one, blocks are read as they were saved, and WordPress's own shortcodes
 * and video addresses are turned into HTML here. See html().
 *
 * Loaded only when the cron event runs, when the dashboard asks for posts, and
 * on the settings screen; see cy_ulw_load_posts().
 *
 * @package CY_User_Login_Watcher
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reads and sends the blog posts.
 */
final class CY_ULW_Posts {

	/**
	 * Option (not autoloaded): the state of the last or current run. See defaults().
	 */
	const OPTION = 'cy_ulw_posts';

	/**
	 * Version of the format the posts travel in, shared with the dashboard and SiteForge Studio.
	 */
	const VERSION = 1;

	/**
	 * Path on the dashboard that receives the chunks.
	 */
	const PATH = '/api/sites/content';

	/**
	 * Posts read per query.
	 */
	const BATCH = 20;

	/**
	 * Largest request body, and the room in it kept for what is around the posts, in bytes.
	 */
	const MAX_CHUNK_BYTES = 900000;
	const ENVELOPE_BYTES  = 2000;

	/**
	 * Largest one post may be, in bytes of the JSON that is sent. A larger one
	 * goes without its text, as "too_large".
	 */
	const MAX_POST_BYTES = 500000;

	/**
	 * Longest stored text that is read whole, in bytes. Anything longer is too
	 * large to send whatever becomes of it, and twenty of them would fill
	 * PHP's memory. Its start is enough to see whether a page builder made it.
	 */
	const MAX_STORED_BYTES = 1000000;

	/**
	 * Most categories, and most tags, sent with one post.
	 */
	const MAX_TERMS = 100;

	/**
	 * Most notes about single posts, and most kinds of left-out blocks, that are reported.
	 */
	const MAX_NOTES = 30;

	/**
	 * Seconds one cron run may spend before it pauses and continues in the next.
	 */
	const TIME_BUDGET = 20;

	/**
	 * Most cron runs one set may take. A guard against a loop.
	 */
	const MAX_RUNS = 500;

	/**
	 * Seconds after which a run that shows no sign of life counts as dead, so
	 * a new request may replace it.
	 */
	const STALE_AFTER = 900;

	/**
	 * WordPress's own shortcodes, turned into HTML by shortcode(). "embed" goes first and on its own; see html().
	 */
	const SHORTCODES = array( 'caption', 'wp_caption', 'gallery', 'audio', 'video', 'playlist' );

	/**
	 * Where each SEO plugin keeps a post's main category (a term ID) and its
	 * "keep this out of search engines" setting. Read from the plugins' own
	 * code: Yoast SEO 29.1, Rank Math 1.0.274 and SEOPress 10.4.
	 */
	const SEO_META_KEYS = array(
		'yoast'     => array(
			'main_category' => '_yoast_wpseo_primary_category',
			'noindex'       => '_yoast_wpseo_meta-robots-noindex', // "1" = noindex, "2" = index, "0" or none = the site's default.
		),
		'rank-math' => array(
			'main_category' => 'rank_math_primary_category',
			'noindex'       => 'rank_math_robots', // A list holding "index" or "noindex".
		),
		'seopress'  => array(
			'main_category' => '_seopress_robots_primary_cat', // "none" when not chosen.
			'noindex'       => '_seopress_robots_index', // "yes" = noindex, whatever its name says.
		),
	);

	/**
	 * State of the run in progress. Loaded by run(), saved by save().
	 *
	 * @var array
	 */
	private static $state = array();

	/**
	 * True while run() is at work, so on_shutdown() can tell a run that was cut short.
	 *
	 * @var bool
	 */
	private static $running = false;

	/**
	 * Whether on_shutdown() has been registered in this request.
	 *
	 * @var bool
	 */
	private static $guarded = false;

	/**
	 * The post being read, 0 between posts: named when PHP ends the run there.
	 *
	 * @var int
	 */
	private static $reading = 0;

	/**
	 * Blocks of the post being read that hold no text of their own, by name; see blocks().
	 *
	 * @var array
	 */
	private static $unread = array();

	/* ---------------------------------------------------------------------
	 * State
	 * ------------------------------------------------------------------ */

	/**
	 * Default option values.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'status'          => '',      // '', queued, running, paused, complete, failed.
			'requested_at'    => 0,       // Unix: when the dashboard's request was read.
			'set_id'          => '',      // UUID shared by every chunk of one set.
			'chunk'           => 0,       // Chunks the dashboard has accepted so far.
			'after_id'        => 0,       // Posts up to this ID have been dealt with.
			'posts'           => 0,       // Posts sent so far.
			'other_languages' => 0,       // Posts left out because they are translations.
			'left_out'        => 0,       // Posts left out because they could not be read.
			'unnamed'         => 0,       // Posts sent without the author's name, which gave away a login or an email address.
			'blocks'          => array(), // Blocks left out: name => { posts, first post's ID }.
			'notes'           => array(), // What went wrong with single posts, in plain words. Sent with the last chunk.
			'runs'            => 0,       // Cron runs this set has used.
			'heartbeat'       => 0,       // Unix: last sign of life from a run.
			'finished_at'     => 0,       // Unix: when it completed or failed.
			'code'            => 0,       // HTTP status of the last chunk (0 = no response).
			'message'         => '',      // Why it failed, '' otherwise.
		);
	}

	/**
	 * Saved state merged over the defaults.
	 *
	 * @return array
	 */
	public static function state() {
		$saved = get_option( self::OPTION );
		return array_merge( self::defaults(), is_array( $saved ) ? $saved : array() );
	}

	/**
	 * Store the state. Not autoloaded: only the settings screen and cron read it.
	 */
	private static function save() {
		update_option( self::OPTION, self::$state, false );
	}

	/**
	 * Whether a set is really waiting or under way; the inventory's own rule
	 * (CY_ULW_Inventory::is_active()).
	 *
	 * @param array $state State array.
	 * @return bool
	 */
	private static function is_active( array $state ) {
		switch ( $state['status'] ) {
			case 'queued':
			case 'paused':
				return (bool) wp_next_scheduled( CY_ULW_POSTS_HOOK );
			case 'running':
				return (int) $state['heartbeat'] > time() - self::STALE_AFTER;
		}
		return false;
	}

	/**
	 * Queue the posts. Does nothing when reporting is off or this is a staging
	 * or local copy, and nothing new when a set is already waiting or being
	 * sent: the dashboard repeats its request until a whole set has arrived.
	 *
	 * @return bool Whether a set is now queued or being sent.
	 */
	public static function request() {
		if ( ! CY_ULW_Reporter::is_enabled() ) {
			return false;
		}

		if ( ! self::is_active( self::state() ) ) {
			self::$state = array_merge(
				self::defaults(),
				array(
					'status'       => 'queued',
					'requested_at' => time(),
				)
			);
			self::save();
			self::schedule();
		}

		return true;
	}

	/**
	 * Schedule the one-off cron event unless it is already waiting.
	 */
	private static function schedule() {
		if ( ! wp_next_scheduled( CY_ULW_POSTS_HOOK ) ) {
			wp_schedule_single_event( time(), CY_ULW_POSTS_HOOK );
		}
	}

	/* ---------------------------------------------------------------------
	 * The run
	 * ------------------------------------------------------------------ */

	/**
	 * Read and send the posts, or continue a set that paused. Runs on the
	 * cy_ulw_posts_run cron event. Does nothing unless a set is queued or
	 * paused, so a stray event sends nothing.
	 */
	public static function run() {
		self::$state = self::state();

		if ( ! in_array( self::$state['status'], array( 'queued', 'paused' ), true ) ) {
			return;
		}

		if ( ! CY_ULW_Reporter::is_enabled() ) {
			self::finish( 'failed', 'Dashboard reporting is switched off for this site, so nothing was sent.' );
			return;
		}

		if ( 'queued' === self::$state['status'] ) {
			self::$state['set_id'] = wp_generate_uuid4();
		}

		self::$state['status']    = 'running';
		self::$state['heartbeat'] = time();
		self::$state['runs']      = (int) self::$state['runs'] + 1;
		self::save();

		if ( self::$state['runs'] > self::MAX_RUNS ) {
			self::finish( 'failed', 'Gave up after ' . self::MAX_RUNS . ' background runs without finishing.' );
			return;
		}

		$started = microtime( true );

		/**
		 * Filter how many seconds one cron run may spend on the blog posts
		 * before it pauses and continues in the next run.
		 *
		 * @param int $seconds Default 20.
		 */
		$budget = (int) apply_filters( 'cy_ulw_posts_time_budget', self::TIME_BUDGET );

		// try/catch cannot see a memory or time limit; a shutdown function can.
		self::$running = true;
		if ( ! self::$guarded ) {
			self::$guarded = true;
			register_shutdown_function( array( __CLASS__, 'on_shutdown' ) );
		}

		try {
			while ( true ) {
				if ( self::step() ) {
					self::finish( 'complete', '' );
					break;
				}

				self::$state['heartbeat'] = time();
				self::save();

				if ( CY_ULW_Inventory::is_spent( $started, $budget ) ) {
					self::$state['status'] = 'paused';
					self::save();
					self::schedule();
					break;
				}
			}
		} catch ( RuntimeException $e ) {
			// A chunk the dashboard did not take, or one that cannot be sent.
			$message = $e->getMessage();
			if ( (int) self::$state['chunk'] > 0 ) {
				$message .= ' Stopped after part ' . (int) self::$state['chunk'] . '; the dashboard asks again for the whole set.';
			}
			self::finish( 'failed', $message );
		} catch ( Throwable $e ) {
			self::finish( 'failed', 'Stopped by an error in the plugin: ' . CY_ULW_Inventory::short( $e->getMessage() ) );
		} finally {
			self::$running = false;
		}
	}

	/**
	 * Record a run that PHP ended from outside (memory limit, time limit, a
	 * fatal error in other code), and the post it was reading.
	 */
	public static function on_shutdown() {
		if ( ! self::$running ) {
			return;
		}
		self::$running = false;

		try {
			$error   = error_get_last();
			$message = 'The background run was stopped by PHP before it finished';
			if ( self::$reading ) {
				$message .= ', at post ' . self::$reading;
			}
			if ( is_array( $error ) && ! empty( $error['message'] ) ) {
				$message .= ': ' . CY_ULW_Inventory::short( $error['message'] );
			}
			self::finish( 'failed', $message . '.' );
		} catch ( Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
			// Nothing more can be done this late.
		}
	}

	/**
	 * Record how the set ended.
	 *
	 * @param string $status  'complete' or 'failed'.
	 * @param string $message Why it failed, '' when it did not.
	 */
	private static function finish( $status, $message ) {
		self::$state['status']      = $status;
		self::$state['message']     = CY_ULW_Inventory::short( $message, 300 );
		self::$state['finished_at'] = time();
		self::$state['heartbeat']   = time();
		self::save();
	}

	/**
	 * Read and send the next few posts, or the closing chunk when there are none left.
	 *
	 * @return bool True when the closing chunk has been accepted.
	 * @throws RuntimeException When a chunk cannot be sent or is not accepted.
	 */
	private static function step() {
		global $wpdb;

		// Lowest ID first, so a post published meanwhile still gets its turn.
		$ids = array();
		foreach ( CY_ULW_Inventory::rows(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE post_type = 'post' AND post_status = 'publish' AND ID > %d ORDER BY ID ASC LIMIT %d",
				(int) self::$state['after_id'],
				self::BATCH
			)
		) as $row ) {
			$ids[] = (int) $row->ID;
		}

		if ( ! $ids ) {
			self::send( array(), true );
			return true;
		}

		$group = array();
		$size  = 0;
		foreach ( self::posts( $ids ) as $post ) {
			$length = strlen( (string) wp_json_encode( $post ) ) + 1;
			if ( $group && $size + $length > self::MAX_CHUNK_BYTES - self::ENVELOPE_BYTES ) {
				self::send( $group );
				$group = array();
				$size  = 0;
			}
			$group[] = $post;
			$size   += $length;
		}
		if ( $group ) {
			self::send( $group );
		}

		self::$state['after_id'] = max( $ids );
		return false;
	}

	/**
	 * Send one chunk and count it.
	 *
	 * @param array[] $posts Posts, see post().
	 * @param bool    $last  Whether this is the closing chunk, which carries the totals and the notes.
	 * @throws RuntimeException When the chunk cannot be sent or is not accepted.
	 */
	private static function send( array $posts, $last = false ) {
		$number = (int) self::$state['chunk'] + 1;

		$chunk = array(
			'type'     => 'content',
			'version'  => self::VERSION,
			'kind'     => 'posts',
			'set_id'   => (string) self::$state['set_id'],
			'chunk'    => $number,
			'complete' => (bool) $last,
			'sent_at'  => time(),
			'site'     => array(
				'home_url'       => home_url(),
				'plugin_version' => CY_ULW_VERSION,
			),
			'data'     => array( 'posts' => $posts ),
		);
		if ( $last ) {
			$chunk['data']['notes'] = self::notes();
			$chunk['totals']        = array(
				'chunks' => $number,
				'posts'  => (int) self::$state['posts'],
			);
		}

		$json = wp_json_encode( $chunk );
		if ( false === $json || strlen( $json ) > self::MAX_CHUNK_BYTES ) {
			throw new RuntimeException( 'Part ' . $number . ' could not be put together for sending.' );
		}

		$response = CY_ULW_Reporter::post_json( self::PATH, $json );

		if ( is_wp_error( $response ) ) {
			self::$state['code'] = 0;
			if ( in_array( $response->get_error_code(), array( 'cy_ulw_disabled', 'cy_ulw_url' ), true ) ) {
				// Nothing was sent; the reporter's message says why.
				throw new RuntimeException( $response->get_error_message() );
			}
			throw new RuntimeException( 'No answer from the dashboard: ' . rtrim( CY_ULW_Inventory::short( $response->get_error_message() ), '.' ) . '.' );
		}

		$code                = (int) wp_remote_retrieve_response_code( $response );
		self::$state['code'] = $code;

		if ( $code < 200 || $code > 299 ) {
			throw new RuntimeException( self::describe_code( $code ) );
		}

		self::$state['chunk'] = $number;
		self::$state['posts'] = (int) self::$state['posts'] + count( $posts );
	}

	/**
	 * Plain description of a refused chunk, for the settings screen.
	 *
	 * @param int $code HTTP status code.
	 * @return string
	 */
	private static function describe_code( $code ) {
		switch ( (int) $code ) {
			case 0:
				return 'No answer from the dashboard.';
			case 404:
			case 405:
				return 'The dashboard does not take blog posts yet (HTTP ' . (int) $code . '), so nothing was stored. Login reporting is not affected.';
			case 400:
				return 'HTTP 400: the dashboard could not read this part.';
			case 401:
				return 'HTTP 401: site key missing.';
			case 409:
				return 'HTTP 409: site key does not match the one approved on the dashboard.';
			case 412:
				return 'HTTP 412: the dashboard is not waiting for this site\'s posts, so nothing was stored. Nobody has asked for them there, the request has lapsed or was cancelled, or the site is not approved.';
			case 413:
				return 'HTTP 413: the dashboard found the part too large.';
			case 422:
				return 'HTTP 422: the dashboard did not expect this part next.';
			case 302:
			case 403:
				return 'HTTP ' . (int) $code . ': blocked in front of the dashboard (Cloudflare Access needs a bypass for ' . self::PATH . ').';
		}
		return 'The dashboard answered HTTP ' . (int) $code . '.';
	}

	/**
	 * What a person should know about the set, in plain words: posts and
	 * blocks that were left out, names that were left off.
	 *
	 * @return string[]
	 */
	private static function notes() {
		$notes = array();

		$other = (int) self::$state['other_languages'];
		if ( $other > 0 ) {
			$notes[] = ( 1 === $other ? '1 post in another language was' : $other . ' posts in other languages were' ) . ' left out: only the default language is sent.';
		}

		// Counted, because only the first few are named below.
		$left_out = (int) self::$state['left_out'];
		if ( $left_out > 0 ) {
			$notes[] = ( 1 === $left_out ? '1 post' : $left_out . ' posts' ) . ' could not be read and ' . ( 1 === $left_out ? 'was' : 'were' ) . ' left out.';
		}

		$unnamed = (int) self::$state['unnamed'];
		if ( $unnamed > 0 ) {
			$notes[] = ( 1 === $unnamed ? '1 post was' : $unnamed . ' posts were' ) . ' sent without the author\'s name, because the public name is the login name or an email address.';
		}

		foreach ( (array) self::$state['blocks'] as $name => $found ) {
			$notes[] = 'The block "' . $name . '" was left out of ' . ( 1 === (int) $found[0] ? 'post ' . (int) $found[1] : (int) $found[0] . ' posts, the first of them post ' . (int) $found[1] ) . ': it holds no text of its own and is only filled in when the page is shown.';
		}

		return array_merge( $notes, array_map( 'strval', array_values( (array) self::$state['notes'] ) ) );
	}

	/**
	 * Remember something about one post for the notes.
	 *
	 * @param object $row     The post's database row.
	 * @param string $message What happened, as the rest of a sentence.
	 */
	private static function note( $row, $message ) {
		$notes = (array) self::$state['notes'];
		$title = CY_ULW_Inventory::short( CY_ULW_Inventory::plain( $row->post_title ), 60 );
		if ( count( $notes ) < self::MAX_NOTES ) {
			$notes[]              = 'Post ' . (int) $row->ID . ( '' !== $title ? ' ("' . $title . '")' : '' ) . ' ' . CY_ULW_Inventory::short( $message, 200 );
			self::$state['notes'] = $notes;
		}
	}

	/* ---------------------------------------------------------------------
	 * Settings screen
	 * ------------------------------------------------------------------ */

	/**
	 * One or two sentences on the last or current run.
	 *
	 * @return string
	 */
	public static function status_text() {
		$state = self::state();
		$now   = time();

		switch ( $state['status'] ) {
			case 'queued':
			case 'running':
			case 'paused':
				if ( ! self::is_active( $state ) ) {
					return sprintf(
						/* translators: %s: time difference, e.g. "3 hours". */
						__( 'The last time, sending stopped without finishing %s ago. Nothing else is affected; the dashboard asks again with the next daily report.', 'cy-user-login-watcher' ),
						human_time_diff( min( $now, max( (int) $state['heartbeat'], (int) $state['requested_at'] ) ), $now )
					);
				}
				if ( 'queued' === $state['status'] ) {
					return sprintf(
						/* translators: %s: time difference, e.g. "3 mins". */
						__( 'The dashboard asked for the posts %s ago. Waiting for the next background run, usually within a few minutes.', 'cy-user-login-watcher' ),
						human_time_diff( min( $now, (int) $state['requested_at'] ), $now )
					);
				}
				return sprintf(
					/* translators: 1: number of posts, 2: number of parts. */
					__( 'Being sent now: %1$d posts in %2$d parts so far.', 'cy-user-login-watcher' ),
					(int) $state['posts'],
					(int) $state['chunk']
				);

			case 'complete':
				return sprintf(
					/* translators: 1: time difference, 2: date and time, 3: number of posts, 4: number of parts. */
					__( 'Sent %1$s ago (%2$s): %3$d posts in %4$d parts, all accepted by the dashboard.', 'cy-user-login-watcher' ),
					human_time_diff( min( $now, (int) $state['finished_at'] ), $now ),
					wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $state['finished_at'] ),
					(int) $state['posts'],
					(int) $state['chunk']
				);

			case 'failed':
				return sprintf(
					/* translators: 1: time difference, 2: date and time, 3: reason. */
					__( 'Not sent, %1$s ago (%2$s). %3$s', 'cy-user-login-watcher' ),
					human_time_diff( min( $now, (int) $state['finished_at'] ), $now ),
					wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $state['finished_at'] ),
					(string) $state['message']
				);
		}

		return __( 'No request for this site\'s posts has arrived yet, so none have been sent.', 'cy-user-login-watcher' );
	}

	/* ---------------------------------------------------------------------
	 * One post
	 * ------------------------------------------------------------------ */

	/**
	 * The posts with these IDs, ready to send. On a WPML site a post in
	 * another language than the default is left out and counted. A post that
	 * cannot be read costs that post only.
	 *
	 * @param int[] $ids IDs of published posts.
	 * @return array[]
	 */
	private static function posts( array $ids ) {
		global $wpdb;

		$languages = CY_ULW_Inventory::site_languages();
		$default   = $languages ? (string) $languages['default'] : null;
		$known     = self::checked( function () use ( $ids ) {
			return CY_ULW_Inventory::translations_of( 'post_post', $ids );
		} );
		$wanted    = array();
		foreach ( $ids as $id ) {
			if ( isset( $known[ $id ] ) && $known[ $id ]['language'] !== $default ) {
				self::$state['other_languages'] = (int) self::$state['other_languages'] + 1;
			} else {
				$wanted[] = (int) $id;
			}
		}
		if ( ! $wanted ) {
			return array();
		}

		// The text and excerpt of a post behind a password stay in the
		// database. LENGTH(), because MySQL takes a password of spaces for an
		// empty one and WordPress does not.
		$rows = CY_ULW_Inventory::rows(
			"SELECT ID, post_title, post_name, post_parent, post_type, post_status, post_date, post_date_gmt, post_author,
				LENGTH( post_password ) > 0 AS is_protected,
				LENGTH( post_content ) > " . self::MAX_STORED_BYTES . ' AS is_long,
				IF( LENGTH( post_password ) = 0, IF( LENGTH( post_content ) > ' . self::MAX_STORED_BYTES . ", LEFT( post_content, 5000 ), post_content ), '' ) AS post_content,
				IF( LENGTH( post_password ) = 0, post_excerpt, '' ) AS post_excerpt
			FROM {$wpdb->posts} WHERE ID IN (" . implode( ',', $wanted ) . ') ORDER BY ID ASC'
		);

		return array_values(
			array_filter(
				CY_ULW_Inventory::each_in_language(
					$rows,
					array_fill( 0, count( $rows ), $default ),
					self::reader( $wanted, $known )
				)
			)
		);
	}

	/**
	 * What a reading function returns, or an exception when the database
	 * reported an error meanwhile. WordPress answers a failed query with an
	 * empty list, and a post must not go out without its categories, or as
	 * plain text when a page builder made it, because of one.
	 *
	 * @param callable $read Function that reads.
	 * @return mixed
	 * @throws Exception When a query failed.
	 */
	private static function checked( $read ) {
		global $EZSQL_ERROR; // Where wpdb lists its errors, shown or not.

		$before = is_array( $EZSQL_ERROR ) ? count( $EZSQL_ERROR ) : 0;
		$result = call_user_func( $read );
		if ( is_array( $EZSQL_ERROR ) && count( $EZSQL_ERROR ) > $before ) {
			$last = end( $EZSQL_ERROR );
			throw new Exception( 'the database answered "' . CY_ULW_Inventory::short( $last['error_str'], 120 ) . '"' );
		}
		return $result;
	}

	/**
	 * A function that turns a database row into a post, holding what one query
	 * can fetch for the whole batch. It is made first and called later, so the
	 * terms are looked up on the first call, when WPML answers in the right language.
	 *
	 * @param int[]   $ids   Post IDs.
	 * @param array[] $known Languages by post ID, from CY_ULW_Inventory::translations_of().
	 * @return callable Takes a row; returns the post, or null when it could not be read.
	 */
	private static function reader( array $ids, array $known ) {
		$batch = self::checked( function () use ( $ids, $known ) {
			return array(
				'builders' => CY_ULW_Inventory::builder_meta( $ids ),
				'seo'      => CY_ULW_Inventory::seo_for( $ids ),
				'meta'     => self::meta( $ids ),
				'sticky'   => array_map( 'intval', (array) get_option( 'sticky_posts' ) ),
				'known'    => $known,
			);
		} );

		return function ( $row ) use ( $ids, &$batch ) {
			if ( ! isset( $batch['terms'] ) ) {
				$batch['terms'] = self::checked( function () use ( $ids ) {
					return self::terms( $ids );
				} );
			}

			self::$reading = (int) $row->ID;
			self::$unread  = array();
			$post          = null;
			try {
				$post = self::post( $row, $batch );
			} catch ( Throwable $e ) {
				self::$state['left_out'] = (int) self::$state['left_out'] + 1;
				self::note( $row, 'was left out: ' . $e->getMessage() );
			}
			self::$reading = 0;
			return $post;
		};
	}

	/**
	 * One post in the shape that is sent. Every field is always there, because
	 * a post's size is measured with every field written out.
	 *
	 * @param object $row   Database row, see posts().
	 * @param array  $batch What was fetched for the whole batch, see reader().
	 * @return array
	 * @throws Exception When the post cannot be sent at all.
	 */
	private static function post( $row, array $batch ) {
		$id      = (int) $row->ID;
		$meta    = isset( $batch['meta'][ $id ] ) ? $batch['meta'][ $id ] : array();
		$terms   = isset( $batch['terms'][ $id ] ) ? $batch['terms'][ $id ] : array();
		$private = (bool) (int) $row->is_protected; // Nothing but what it takes to name the post goes out.

		// An imported post can lack its local date, or both dates.
		$date = (string) $row->post_date;
		$gmt  = CY_ULW_Inventory::gmt( $row->post_date_gmt );
		if ( null === CY_ULW_Inventory::gmt( $date ) ) {
			if ( null === $gmt ) {
				throw new Exception( 'it has no date.' );
			}
			$date = get_date_from_gmt( $row->post_date_gmt );
		}

		// Without a slug, an address made from slugs comes out as the home page's.
		$slug = trim( $row->post_name );
		$url  = '' === $slug && false !== strpos( (string) get_option( 'permalink_structure' ), '%postname%' ) ? null : self::address( get_permalink( CY_ULW_Inventory::bare_post( $row ) ) );
		$post = array(
			'id'             => $id,
			'url'            => null !== $url ? $url : home_url( '/?p=' . $id ),
			'slug'           => '' !== $slug ? $slug : (string) $id,
			'title'          => CY_ULW_Inventory::plain( $row->post_title ),
			'date'           => str_replace( ' ', 'T', $date ),
			'date_gmt'       => $gmt,
			'author'         => self::author( (int) $row->post_author ),
			'categories'     => self::term_list( $row, $terms, 'category', isset( $meta['main_category'] ) ? (int) $meta['main_category'] : 0 ),
			'tags'           => self::term_list( $row, $terms, 'post_tag' ),
			'excerpt'        => CY_ULW_Inventory::plain( $row->post_excerpt ),
			'seo'            => ! $private && isset( $batch['seo'][ $id ] ) ? $batch['seo'][ $id ] : null,
			'noindex'        => isset( $meta['noindex'] ) && self::is_noindex( $meta['noindex'] ),
			'featured_image' => ! $private && isset( $meta['image'] ) ? self::featured_image( (int) $meta['image'] ) : null,
			'format'         => isset( $terms['post_format'][0] ) ? str_replace( 'post-format-', '', $terms['post_format'][0]->slug ) : 'standard',
			'sticky'         => in_array( $id, $batch['sticky'], true ),
			'language'       => isset( $batch['known'][ $id ] ) ? $batch['known'][ $id ]['language'] : null,
			'content'        => self::content(
				$row,
				isset( $batch['builders'][ $id ] ) ? $batch['builders'][ $id ] : array(),
				isset( $meta['footnotes'] ) ? $meta['footnotes'] : ''
			),
		);

		if ( self::sent_bytes( $post ) > self::MAX_POST_BYTES ) {
			$post['content'] = array( 'state' => 'too_large' );
			if ( self::sent_bytes( $post ) > self::MAX_POST_BYTES ) {
				throw new Exception( 'it is too large to send even without its text.' );
			}
		}

		return $post;
	}

	/**
	 * How many bytes a post takes as it is sent. Not the length of its text:
	 * PHP writes "é" as six bytes.
	 *
	 * @param array $post Post.
	 * @return int
	 * @throws Exception When it cannot be written as JSON.
	 */
	private static function sent_bytes( array $post ) {
		$json = wp_json_encode( $post );
		if ( false === $json ) {
			throw new Exception( 'it holds characters that cannot be sent.' );
		}
		return strlen( $json );
	}

	/**
	 * The few custom fields that are read, for a batch of posts: the featured
	 * image, the footnotes the block editor keeps outside the text, and the
	 * SEO plugin's main category and noindex setting. Read by name, because a
	 * page builder can keep megabytes in a post's other fields.
	 *
	 * @param int[] $ids Post IDs, integers.
	 * @return array[] { image, footnotes, main_category, noindex } as stored, by post ID; what a post does not have is left out.
	 */
	private static function meta( array $ids ) {
		global $wpdb;

		$plugin = CY_ULW_Inventory::seo_plugin();
		$fields = array_flip(
			array_merge(
				array(
					'image'     => '_thumbnail_id',
					'footnotes' => 'footnotes',
				),
				null !== $plugin ? self::SEO_META_KEYS[ $plugin ] : array()
			)
		); // Meta key => field.

		$meta = array();
		foreach ( CY_ULW_Inventory::rows(
			"SELECT post_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id IN (" . implode( ',', $ids ) . ") AND meta_key IN ('" . implode( "', '", array_keys( $fields ) ) . "') ORDER BY meta_id ASC"
		) as $row ) {
			if ( ! isset( $fields[ (string) $row->meta_key ] ) ) {
				continue; // MySQL takes "Footnotes" for "footnotes"; WordPress does not.
			}
			$field = $fields[ (string) $row->meta_key ];
			if ( ! isset( $meta[ (int) $row->post_id ][ $field ] ) ) { // The oldest row counts, as for get_post_meta().
				$meta[ (int) $row->post_id ][ $field ] = (string) $row->meta_value;
			}
		}
		return $meta;
	}

	/**
	 * Whether an SEO plugin's stored setting asks search engines not to list
	 * the post. A site-wide setting for all posts is not the post's own, and
	 * is not looked at.
	 *
	 * @param string $value Value as stored; see SEO_META_KEYS.
	 * @return bool
	 */
	private static function is_noindex( $value ) {
		$value = maybe_unserialize( $value );
		return is_array( $value ) ? in_array( 'noindex', $value, true ) : in_array( $value, array( '1', 'yes' ), true );
	}

	/**
	 * The categories, tags and post format of a batch of posts, in one query.
	 *
	 * @param int[] $ids Post IDs.
	 * @return array[] Lists of WP_Term by post ID and taxonomy.
	 * @throws Exception When WordPress cannot answer.
	 */
	private static function terms( array $ids ) {
		$found = wp_get_object_terms(
			$ids,
			array_values( array_filter( array( 'category', 'post_tag', 'post_format' ), 'taxonomy_exists' ) ),
			array(
				'fields'                 => 'all_with_object_id',
				'orderby'                => 'name',
				'update_term_meta_cache' => false,
			)
		);
		if ( is_wp_error( $found ) ) {
			throw new Exception( $found->get_error_message() );
		}

		$terms = array();
		foreach ( $found as $term ) {
			$terms[ (int) $term->object_id ][ (string) $term->taxonomy ][] = $term;
		}
		return $terms;
	}

	/**
	 * A post's categories or tags, by name, the main one first.
	 *
	 * @param object  $row      The post's database row.
	 * @param array[] $terms    The post's terms by taxonomy.
	 * @param string  $taxonomy 'category' or 'post_tag'.
	 * @param int     $main     ID of the main category, 0 when none was chosen.
	 * @return array[] { name, slug, url } each.
	 */
	private static function term_list( $row, array $terms, $taxonomy, $main = 0 ) {
		$list = array();
		foreach ( isset( $terms[ $taxonomy ] ) ? $terms[ $taxonomy ] : array() as $term ) {
			$slug = trim( (string) $term->slug );
			if ( '' === $slug ) {
				continue; // The format has no term without one.
			}
			$name = CY_ULW_Inventory::plain( $term->name );
			$link = get_term_link( $term );
			$item = array(
				'name' => '' !== $name ? $name : $slug,
				'slug' => $slug,
				'url'  => is_wp_error( $link ) ? null : self::address( $link ),
			);
			if ( (int) $term->term_id === $main ) {
				array_unshift( $list, $item );
			} else {
				$list[] = $item;
			}
		}

		if ( count( $list ) > self::MAX_TERMS ) {
			self::note( $row, 'has ' . count( $list ) . ( 'category' === $taxonomy ? ' categories' : ' tags' ) . '; only the first ' . self::MAX_TERMS . ' were sent.' );
			$list = array_slice( $list, 0, self::MAX_TERMS );
		}
		return $list;
	}

	/**
	 * The author's public name. Not when it is the login name or holds an
	 * email address: half of what it takes to sign in is not for sending.
	 *
	 * @param int $user_id User ID.
	 * @return string|null
	 */
	private static function author( $user_id ) {
		$user = $user_id > 0 ? get_userdata( $user_id ) : false;
		$name = $user ? CY_ULW_Inventory::plain( $user->display_name ) : '';
		if ( '' === $name ) {
			return null;
		}
		if ( 0 === strcasecmp( $name, trim( $user->user_login ) ) || preg_match( '/[^\s@]+@[^\s@]+\.[^\s@]+/', $name ) ) {
			self::$state['unnamed'] = (int) self::$state['unnamed'] + 1;
			return null;
		}
		return $name;
	}

	/**
	 * The featured image at its full size.
	 *
	 * @param int $id Attachment ID.
	 * @return array|null { url, alt }
	 */
	private static function featured_image( $id ) {
		$url = $id > 0 && wp_attachment_is_image( $id ) ? self::address( wp_get_attachment_url( $id ) ) : null;
		return null === $url ? null : array(
			'url' => $url,
			'alt' => self::alt( $id ),
		);
	}

	/**
	 * An image's alternative text.
	 *
	 * @param int $id Attachment ID.
	 * @return string
	 */
	private static function alt( $id ) {
		return CY_ULW_Inventory::plain( get_post_meta( $id, '_wp_attachment_image_alt', true ) );
	}

	/**
	 * A full http(s) address, or null for anything the reader would refuse. A
	 * CDN plugin can leave the "https:" off, and a wrong address in one field
	 * would cost the whole post.
	 *
	 * @param string|false $url Address.
	 * @return string|null
	 */
	private static function address( $url ) {
		$url  = trim( (string) $url );
		$home = wp_parse_url( home_url() );
		if ( 0 === strpos( $url, '//' ) ) {
			$url = $home['scheme'] . ':' . $url;
		} elseif ( 0 === strpos( $url, '/' ) ) {
			$url = $home['scheme'] . '://' . $home['host'] . ( isset( $home['port'] ) ? ':' . $home['port'] : '' ) . $url;
		}
		return preg_match( '#^https?://[^/]#i', $url ) && ! preg_match( '/[\x00-\x1f\x7f\\\\]/', $url ) ? $url : null;
	}

	/* ---------------------------------------------------------------------
	 * The text
	 * ------------------------------------------------------------------ */

	/**
	 * What the post says, or why there is nothing to send.
	 *
	 * @param object   $row       Database row.
	 * @param string[] $builder   The post's builder meta, see CY_ULW_Inventory::builder_meta().
	 * @param string   $footnotes The block editor's footnotes as stored, '' for none.
	 * @return array { state, … }
	 */
	private static function content( $row, array $builder, $footnotes ) {
		if ( (int) $row->is_protected ) {
			return array( 'state' => 'protected' );
		}

		$text   = (string) $row->post_content;
		$markup = array();
		foreach ( CY_ULW_Inventory::BUILDER_MARKUP as $name => $sign ) {
			$markup[ $name ] = false !== stripos( $text, $sign );
		}
		$name = CY_ULW_Inventory::builder( $builder, $markup );
		if ( ! in_array( $name, array( 'blocks', 'classic' ), true ) ) {
			return array(
				'state'   => 'builder',
				'builder' => $name,
			);
		}

		if ( (int) $row->is_long ) {
			return array( 'state' => 'too_large' );
		}

		$html = self::html( $text, (int) $row->ID, $footnotes );

		// Nothing but blocks that are filled in when the page is shown, or a
		// pattern with words of its own for this post: only the public page has it.
		$blank = self::is_blank( $html );
		if ( ( $blank && self::$unread ) || isset( self::$unread['core/block'] ) ) {
			return array(
				'state'   => 'builder',
				'builder' => 'blocks',
			);
		}

		foreach ( array_keys( self::$unread ) as $block ) {
			$found = isset( self::$state['blocks'][ $block ] ) ? self::$state['blocks'][ $block ] : array( 0, (int) $row->ID );
			if ( $found[0] > 0 || count( self::$state['blocks'] ) < self::MAX_NOTES ) {
				self::$state['blocks'][ $block ] = array( $found[0] + 1, $found[1] );
			}
		}

		if ( $blank ) {
			return array( 'state' => 'empty' );
		}

		return array(
			'state'           => 'html',
			'html'            => $html,
			'shortcodes_left' => self::shortcodes_left( $html ),
		);
	}

	/**
	 * Whether HTML shows nothing: no text, picture, frame, video or sound. A
	 * form, or a script fetched from somewhere, is something too: it may draw
	 * a form or a feed on the page, and the reader can say it was there.
	 *
	 * @param string $html HTML.
	 * @return bool
	 */
	private static function is_blank( $html ) {
		$shown = preg_replace( array( '/<!--.*?-->/s', '@<style\b[^>]*>.*?</style>@si', '@<script\b(?![^>]*\ssrc\s*=)[^>]*>.*?</script>@si' ), '', $html );
		if ( null === $shown || preg_match( '/<(?:img|picture|svg|iframe|frame|video|audio|object|embed|canvas|form|script)\b/i', $shown ) ) {
			return false;
		}
		$text = html_entity_decode( wp_strip_all_tags( $shown ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		return '' === trim( str_replace( array( "\xc2\xa0", "\xe2\x80\x8b", "\xef\xbb\xbf" ), '', $text ) ); // No-break space, zero-width space, byte order mark.
	}

	/**
	 * A post's stored text as finished HTML.
	 *
	 * The steps and their order are the_content's, without the hooks: any
	 * plugin can add to those, two of them (video addresses, some blocks) call
	 * out to other sites and save the answer in the database, and the
	 * shortcodes and captions number themselves, so the same post would come
	 * out different every time it is sent.
	 *
	 * @param string $text      Text as stored.
	 * @param int    $post_id   Post ID.
	 * @param string $footnotes The block editor's footnotes as stored.
	 * @return string
	 */
	private static function html( $text, $post_id, $footnotes ) {
		$has_blocks = has_blocks( $text );

		// "Read more" and page breaks: a copied post is one page, and what was on two stays two paragraphs.
		$html = self::embeds( self::keep_null( $text, preg_replace( array( '/<!--(?:more.*?|noteaser)-->/', '/<!--nextpage-->/' ), array( '', "\n\n" ), $text ) ), $post_id );

		if ( $has_blocks ) {
			$html = self::blocks( parse_blocks( $html ), $post_id, $footnotes );
			if ( function_exists( 'wp_strip_inline_note_markers' ) ) {
				$html = wp_strip_inline_note_markers( $html ); // Editors' notes on a passage, WordPress 7.1.
			}
		}

		// Curly quotes and paragraphs, unless the site has switched them off.
		// A site that did writes its own paragraphs; text without any needs them made.
		if ( false !== has_filter( 'the_content', 'wptexturize' ) ) {
			$html = self::keep( $html, wptexturize( $html ) );
		}
		if ( ! $has_blocks ) {
			if ( false !== has_filter( 'the_content', 'wpautop' ) || false === stripos( $html, '<p' ) ) {
				$html = self::keep( $html, wpautop( $html ) );
			}
			$html = self::keep( $html, shortcode_unautop( $html ) );
		}

		return wp_replace_insecure_home_url( self::shortcodes( $html, self::SHORTCODES, $post_id ) );
	}

	/**
	 * The result of a formatting step, unless the step lost the text: PHP's
	 * pattern functions give up on some very long texts and return nothing.
	 *
	 * @param string      $before Text given to the step.
	 * @param string|null $after  What came back.
	 * @return string
	 */
	private static function keep( $before, $after ) {
		return is_string( $after ) && '' !== trim( $after ) ? $after : $before;
	}

	/**
	 * Blocks as they were saved, joined into HTML. No block's code is run:
	 * other plugins' could do anything, and WordPress's own list the newest
	 * posts, show comments or fetch a feed, none of which is this post's text.
	 *
	 * Two of WordPress's blocks hold a post's own words somewhere else, and
	 * are read here: a synced pattern and the footnotes. Any other block that
	 * saved nothing and is filled in when the page is shown is remembered in
	 * self::$unread.
	 *
	 * @param array[] $blocks    From parse_blocks().
	 * @param int     $post_id   Post ID.
	 * @param string  $footnotes The post's footnotes as stored.
	 * @param array   $inside    IDs of the synced patterns being read, as keys.
	 * @return string
	 */
	private static function blocks( array $blocks, $post_id, $footnotes, array $inside = array() ) {
		$html = '';

		foreach ( $blocks as $block ) {
			$name = (string) $block['blockName'];

			// Hidden by the editor (WordPress 6.9): visitors never see it.
			if ( isset( $block['attrs']['metadata']['blockVisibility'] ) && false === $block['attrs']['metadata']['blockVisibility'] ) {
				continue;
			}

			if ( 'core/block' === $name ) {
				$html .= self::synced_pattern( $block['attrs'], $post_id, $footnotes, $inside );
				continue;
			}
			if ( 'core/footnotes' === $name ) {
				$html .= self::footnotes( $footnotes );
				continue;
			}

			$saved = '';
			$inner = 0;
			foreach ( $block['innerContent'] as $part ) {
				$saved .= is_string( $part ) ? $part : self::blocks( array( $block['innerBlocks'][ $inner++ ] ), $post_id, $footnotes, $inside );
			}

			if ( '' !== $name && '' === trim( $saved ) ) {
				$type = WP_Block_Type_Registry::get_instance()->get_registered( $name );
				if ( $type && $type->is_dynamic() ) {
					self::$unread[ $name ] = true;
				}
			}
			$html .= $saved;
		}

		return $html;
	}

	/**
	 * The words of a synced pattern (once called a reusable block), which are
	 * kept in a post of their own.
	 *
	 * @param array  $attrs     The block's settings.
	 * @param int    $post_id   ID of the post that uses the pattern.
	 * @param string $footnotes That post's footnotes as stored.
	 * @param array  $inside    IDs of the patterns this one is inside of, as keys.
	 * @return string
	 */
	private static function synced_pattern( array $attrs, $post_id, $footnotes, array $inside ) {
		// Some of the pattern's words were replaced in this post. The saved
		// text does not say where they go, so the public page must be read.
		if ( ! empty( $attrs['content'] ) || ! empty( $attrs['overrides'] ) ) {
			self::$unread['core/block'] = true;
			return '';
		}

		$id      = isset( $attrs['ref'] ) ? (int) $attrs['ref'] : 0;
		$pattern = $id > 0 && ! isset( $inside[ $id ] ) ? get_post( $id ) : null;
		if ( ! $pattern || 'wp_block' !== $pattern->post_type || 'publish' !== $pattern->post_status || '' !== $pattern->post_password ) {
			return '';
		}

		$inside[ $id ] = true;
		return self::blocks( parse_blocks( self::embeds( $pattern->post_content, $post_id ) ), $post_id, $footnotes, $inside );
	}

	/**
	 * The footnotes block. The numbers in the text link to these IDs.
	 *
	 * @param string $stored JSON list of { id, content }.
	 * @return string
	 */
	private static function footnotes( $stored ) {
		$items = '';
		foreach ( (array) json_decode( $stored, true ) as $note ) {
			if ( is_array( $note ) && isset( $note['id'], $note['content'] ) ) {
				$items .= '<li id="' . esc_attr( $note['id'] ) . '">' . wp_kses_post( $note['content'] ) . '</li>';
			}
		}
		return '' !== $items ? '<ol class="wp-block-footnotes">' . $items . '</ol>' : '';
	}

	/* ---------------------------------------------------------------------
	 * WordPress's own shortcodes and embeds
	 * ------------------------------------------------------------------ */

	/**
	 * Replace the named shortcodes with HTML. Every other shortcode stays in
	 * the text as it is.
	 *
	 * @param string   $text    Text.
	 * @param string[] $names   Shortcodes to replace.
	 * @param int      $post_id Post ID.
	 * @return string
	 */
	private static function shortcodes( $text, array $names, $post_id ) {
		$made = preg_replace_callback(
			'/' . get_shortcode_regex( $names ) . '/',
			function ( $found ) use ( $post_id ) {
				if ( '[' === $found[1] && ']' === $found[6] ) {
					return substr( $found[0], 1, -1 ); // [[gallery]] is how a post writes about a shortcode.
				}
				return $found[1] . self::shortcode( $found[2], (array) shortcode_parse_atts( $found[3] ), $found[5], $post_id ) . $found[6];
			},
			$text
		);
		return self::keep_null( $text, $made );
	}

	/**
	 * The result of a pattern replacement, or the text as it was when PHP gave up on it.
	 *
	 * @param string      $before Text given.
	 * @param string|null $after  What came back; may be ''.
	 * @return string
	 */
	private static function keep_null( $before, $after ) {
		return is_string( $after ) ? $after : $before;
	}

	/**
	 * Names of the shortcodes of other plugins that are still in the text.
	 *
	 * @param string $html HTML.
	 * @return string[]
	 */
	private static function shortcodes_left( $html ) {
		global $shortcode_tags;
		preg_match_all( '@\[([^<>&/\[\]\x00-\x20=]++)@', $html, $found );
		$known = array_map( 'strval', array_keys( (array) $shortcode_tags ) );
		return array_values( array_diff( array_intersect( array_unique( $found[1] ), $known ), self::SHORTCODES, array( 'embed' ) ) );
	}

	/**
	 * One of WordPress's own shortcodes as HTML.
	 *
	 * @param string $name    Shortcode.
	 * @param array  $atts    Its settings.
	 * @param string $inner   What it encloses.
	 * @param int    $post_id Post ID.
	 * @return string
	 */
	private static function shortcode( $name, array $atts, $inner, $post_id ) {
		switch ( $name ) {
			case 'embed':
				$url = '' !== trim( $inner ) ? $inner : ( isset( $atts['src'] ) ? $atts['src'] : '' );
				return self::embed( $url, true );
			case 'gallery':
				return self::gallery( $atts, $post_id );
			case 'playlist':
				return self::playlist( $atts, $post_id );
			case 'audio':
			case 'video':
				return self::player( $name, $atts, $post_id );
		}
		return self::caption( $atts, $inner, $post_id );
	}

	/**
	 * A picture with a caption.
	 *
	 * @param array  $atts    { align, width, caption }.
	 * @param string $inner   The picture, and usually the caption after it.
	 * @param int    $post_id Post ID.
	 * @return string
	 */
	private static function caption( array $atts, $inner, $post_id ) {
		$caption = '';
		if ( isset( $atts['caption'] ) ) {
			$caption = trim( wp_kses_post( $atts['caption'] ) );
		} elseif ( preg_match( '#((?:<a [^>]+>\s*)?<img [^>]+>(?:\s*</a>)?)(.*)#is', $inner, $parts ) ) {
			$inner   = $parts[1];
			$caption = trim( $parts[2] );
		}

		$inner = self::shortcodes( $inner, self::SHORTCODES, $post_id );
		if ( '' === $caption || empty( $atts['width'] ) || (int) $atts['width'] < 1 ) {
			return $inner; // WordPress shows no caption without a width either.
		}
		$align = isset( $atts['align'] ) ? sanitize_html_class( $atts['align'] ) : '';
		return '<figure class="wp-caption ' . ( '' !== $align ? $align : 'alignnone' ) . '">' . $inner . '<figcaption class="wp-caption-text">' . $caption . '</figcaption></figure>';
	}

	/**
	 * A gallery: its pictures at the "large" size, not as thumbnails, and
	 * without the links to the old site's page for each picture.
	 *
	 * @param array $atts    The shortcode's settings.
	 * @param int   $post_id Post ID.
	 * @return string
	 */
	private static function gallery( array $atts, $post_id ) {
		$items = '';
		foreach ( self::attachments( $atts, 'image', $post_id ) as $image ) {
			$large = wp_get_attachment_image_src( $image->ID, 'large' );
			$url   = $large ? self::address( $large[0] ) : null;
			$size  = null !== $url && $large[1] && $large[2] ? ' width="' . (int) $large[1] . '" height="' . (int) $large[2] . '"' : '';
			$url   = null !== $url ? $url : self::address( wp_get_attachment_url( $image->ID ) );
			if ( null === $url ) {
				continue;
			}
			$items .= '<figure class="gallery-item"><img src="' . esc_url( $url ) . '" alt="' . esc_attr( self::alt( $image->ID ) ) . '"' . $size . ' />' . self::figcaption( $image->post_excerpt ) . '</figure>';
		}

		$columns = isset( $atts['columns'] ) ? max( 1, (int) $atts['columns'] ) : 3;
		return '' !== $items ? '<div class="gallery gallery-columns-' . $columns . '">' . $items . '</div>' : '';
	}

	/**
	 * A playlist: one player after another, each with its title.
	 *
	 * @param array $atts    The shortcode's settings.
	 * @param int   $post_id Post ID.
	 * @return string
	 */
	private static function playlist( array $atts, $post_id ) {
		$kind = isset( $atts['type'] ) && 'audio' !== $atts['type'] ? 'video' : 'audio';
		$html = '';
		foreach ( self::attachments( $atts, $kind, $post_id ) as $file ) {
			$html .= '<figure>' . self::player( $kind, array( 'src' => (string) wp_get_attachment_url( $file->ID ) ), $post_id ) . self::figcaption( $file->post_title ) . '</figure>';
		}
		return $html;
	}

	/**
	 * A caption under a gallery picture or a player.
	 *
	 * @param string $text Text as stored.
	 * @return string '' for no text.
	 */
	private static function figcaption( $text ) {
		$text = trim( (string) $text );
		return '' !== $text ? '<figcaption>' . wptexturize( wp_kses_post( $text ) ) . '</figcaption>' : '';
	}

	/**
	 * A sound or video player. The address goes on the tag itself, where
	 * SiteForge looks for it, and a YouTube or Vimeo video becomes a frame.
	 *
	 * @param string $kind    'audio' or 'video'.
	 * @param array  $atts    { src, or one address per file type: mp4, mp3, … }.
	 * @param int    $post_id Post ID; the first such file uploaded to the post plays when none is named.
	 * @return string
	 */
	private static function player( $kind, array $atts, $post_id ) {
		$types = 'audio' === $kind ? wp_get_audio_extensions() : wp_get_video_extensions();
		$url   = '';
		foreach ( array_merge( array( 'src' ), $types ) as $key ) {
			if ( ! empty( $atts[ $key ] ) ) {
				$url = (string) $atts[ $key ];
				break;
			}
		}
		if ( '' === $url ) {
			$files = self::attachments( array(), $kind, $post_id );
			$url   = $files ? (string) wp_get_attachment_url( $files[0]->ID ) : '';
		}
		$url = self::address( self::decode( $url ) );
		if ( null === $url ) {
			return '';
		}

		$frame = self::frame( $url );
		if ( '' !== $frame ) {
			return $frame;
		}
		if ( ! self::is_media_file( $url, $types ) ) {
			return self::link( $url );
		}
		return '<' . $kind . ' controls="controls" preload="none" src="' . esc_url( $url ) . '"></' . $kind . '>';
	}

	/**
	 * Whether an address is that of a file with one of these endings.
	 *
	 * @param string   $url   Address.
	 * @param string[] $types File endings.
	 * @return bool
	 */
	private static function is_media_file( $url, array $types ) {
		return in_array( strtolower( pathinfo( (string) wp_parse_url( $url, PHP_URL_PATH ), PATHINFO_EXTENSION ) ), $types, true );
	}

	/**
	 * The uploads a gallery, playlist or player shows: the ones it names, or
	 * all of a kind that were uploaded to a post.
	 *
	 * @param array  $atts    { ids or include, exclude, id, order, orderby }.
	 * @param string $type    image, audio or video.
	 * @param int    $post_id The post being read.
	 * @return WP_Post[]
	 */
	private static function attachments( array $atts, $type, $post_id ) {
		$named  = ! empty( $atts['ids'] ) ? $atts['ids'] : ( ! empty( $atts['include'] ) ? $atts['include'] : '' );
		$parent = isset( $atts['id'] ) ? (int) $atts['id'] : $post_id;

		// Another post's pictures, only if visitors can see that post.
		if ( ! $named && $parent !== $post_id ) {
			$other = get_post( $parent );
			if ( ! $other || ! is_post_publicly_viewable( $other ) || '' !== $other->post_password ) {
				return array();
			}
		}

		// "rand" would make the post different on every send.
		$by = isset( $atts['orderby'] ) && false === stripos( $atts['orderby'], 'rand' ) ? $atts['orderby'] : ( ! empty( $atts['ids'] ) ? 'post__in' : 'menu_order ID' );

		$query = array(
			'post_type'      => 'attachment',
			'post_status'    => 'inherit',
			'post_mime_type' => $type,
			'numberposts'    => -1,
			'orderby'        => $by,
			'order'          => isset( $atts['order'] ) && 'DESC' === strtoupper( $atts['order'] ) ? 'DESC' : 'ASC',
		);
		if ( $named ) {
			$query['include'] = $named;
		} else {
			$query['post_parent'] = $parent;
			$query['exclude']     = ! empty( $atts['exclude'] ) ? $atts['exclude'] : array();
		}

		return self::checked( function () use ( $query ) {
			return get_posts( $query );
		} );
	}

	/**
	 * Turn [embed] and every address alone on its line into what it shows, as
	 * WP_Embed does, but without asking the other site and without saving
	 * anything: see embed().
	 *
	 * @param string $text    Text.
	 * @param int    $post_id Post ID.
	 * @return string
	 */
	private static function embeds( $text, $post_id ) {
		$text = self::shortcodes( $text, array( 'embed' ), $post_id );
		if ( ! preg_match( '#(^|\s|>)https?://#i', $text ) ) {
			return $text;
		}

		$replace = function ( $found ) {
			return $found[1] . self::embed( $found[2], false ) . $found[3];
		};

		// The two patterns are WP_Embed::autoembed()'s: an address alone on a
		// line (not one inside a tag, hence the placeholder), or alone in a paragraph.
		$made = wp_replace_in_html_tags( $text, array( "\n" => '<!-- wp-line-break -->' ) );
		$made = preg_replace_callback( '|^(\s*)(https?://[^\s<>"]+)(\s*)$|im', $replace, $made );
		$made = preg_replace_callback( '|(<p(?: [^>]*)?>\s*)(https?://[^\s<>"]+)(\s*<\/p>)|i', $replace, (string) $made );
		return str_replace( '<!-- wp-line-break -->', "\n", self::keep( $text, $made ) );
	}

	/**
	 * What stands in for an embedded address: YouTube and Vimeo as their own
	 * frame, a sound or video file as a player, and anything else WordPress
	 * would have fetched (a tweet, a map, a slide show) as a link. An address
	 * WordPress would not have embedded stays the text it was.
	 *
	 * @param string $url    Address, possibly with "&" written as "&amp;".
	 * @param bool   $always Whether it stood in [embed], where WordPress always makes at least a link.
	 * @return string
	 */
	private static function embed( $url, $always ) {
		$address = self::address( self::decode( $url ) );
		if ( null === $address ) {
			return $url;
		}

		$frame = self::frame( $address );
		if ( '' !== $frame ) {
			return $frame;
		}
		foreach ( array( 'audio', 'video' ) as $kind ) {
			if ( self::is_media_file( $address, 'audio' === $kind ? wp_get_audio_extensions() : wp_get_video_extensions() ) ) {
				return self::player( $kind, array( 'src' => $address ), 0 );
			}
		}

		// "discover" off: look the address up in WordPress's list, don't call the site.
		return $always || _wp_oembed_get_object()->get_provider( $address, array( 'discover' => false ) ) ? self::link( $address ) : $url;
	}

	/**
	 * An address as it is, from the way a post writes it.
	 *
	 * @param string $url Address, possibly with "&" written as "&amp;".
	 * @return string
	 */
	private static function decode( $url ) {
		return str_replace( array( '&amp;', '&#038;' ), '&', $url );
	}

	/**
	 * An address as a link to itself.
	 *
	 * @param string $url Address.
	 * @return string
	 */
	private static function link( $url ) {
		return '<a href="' . esc_url( $url ) . '">' . esc_html( $url ) . '</a>';
	}

	/**
	 * The player frame of a YouTube or Vimeo address, worked out from the
	 * address alone.
	 *
	 * @param string $url Address of a video's page or frame.
	 * @return string '' when it is neither, or no single video or playlist.
	 */
	private static function frame( $url ) {
		$src  = '';
		$site = 'YouTube';
		wp_parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );

		if ( preg_match( '#^https?://(?:(?:www|m|music)\.)?(?:youtube(?:-nocookie)?\.com/(?:watch/?\?(?:[^\#]*&)?v=|(?:embed|v|shorts|live)/)|youtu\.be/)([\w-]{6,})#i', $url, $found ) && 'videoseries' !== $found[1] ) {
			$src   = 'https://www.youtube.com/embed/' . $found[1];
			$start = self::seconds( isset( $query['start'] ) ? $query['start'] : ( isset( $query['t'] ) ? $query['t'] : '' ) );
			if ( $start > 0 ) {
				$src .= '?start=' . $start;
			}
		} elseif ( preg_match( '#^https?://(?:(?:www|m|music)\.)?youtube(?:-nocookie)?\.com/(?:playlist|embed/videoseries)#i', $url ) && isset( $query['list'] ) && is_string( $query['list'] ) && preg_match( '/^[\w-]+$/', $query['list'] ) ) {
			$src = 'https://www.youtube.com/embed/videoseries?list=' . $query['list'];
		} elseif ( preg_match( '#^https?://(?:www\.|player\.)?vimeo\.com/(?:video/|channels/[^/]+/|groups/[^/]+/videos/|(?:album|showcase)/\d+/video/)?(\d+)(?:/([0-9a-f]+))?(?:[/?\#]|$)#i', $url, $found ) ) {
			$site = 'Vimeo';
			$src  = 'https://player.vimeo.com/video/' . $found[1];
			// An unlisted video needs the second half of its address too.
			$key = ! empty( $found[2] ) ? $found[2] : ( isset( $query['h'] ) && is_string( $query['h'] ) && ctype_xdigit( $query['h'] ) ? $query['h'] : '' );
			if ( '' !== $key ) {
				$src .= '?h=' . $key;
			}
		}

		return '' !== $src ? '<iframe title="' . $site . ' video" width="640" height="360" src="' . esc_url( $src ) . '" allowfullscreen></iframe>' : '';
	}

	/**
	 * A start time as YouTube writes it: "90", "90s" or "1h2m3s".
	 *
	 * @param mixed $time Time.
	 * @return int Seconds; 0 for anything else.
	 */
	private static function seconds( $time ) {
		if ( ! is_string( $time ) || ! preg_match( '/^(?:(\d+)h)?(?:(\d+)m)?(?:(\d+)s?)?$/', $time, $parts ) ) {
			return 0;
		}
		$parts += array( 0, 0, 0, 0 );
		return (int) $parts[1] * HOUR_IN_SECONDS + (int) $parts[2] * MINUTE_IN_SECONDS + (int) $parts[3];
	}
}
