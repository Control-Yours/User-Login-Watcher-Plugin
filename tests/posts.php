<?php
/**
 * Test of CY_ULW_Posts: what is sent of a blog post, what never is, and how a
 * run ends. For a throwaway WordPress only: it DELETES every post and upload
 * there and makes its own samples. It refuses to run unless that site's
 * wp-config.php has define( 'CY_ULW_TEST_SITE', true ).
 *
 *   CY_ULW_TEST_OUT=/tmp/chunks.json wp eval-file tests/posts.php
 *
 * No request leaves the machine: the dashboard's answers are made up here.
 * The chunks go to CY_ULW_TEST_OUT, so that the format's own checker
 * (parsePostsChunk in SiteForge-ClientEditor, packages/site-brief) can read
 * them. With a folder wordpress-seo, seo-by-rank-math or wp-seopress active
 * (an empty plugin will do) that plugin's fields are tested too.
 *
 * @package CY_User_Login_Watcher
 */

if ( ! defined( 'CY_ULW_TEST_SITE' ) || ! CY_ULW_TEST_SITE || ! defined( 'WP_CLI' ) ) {
	echo "Refused: this is not a test site.\n";
	exit( 1 );
}

final class CY_ULW_Posts_Test {

	public static $failed   = 0;
	public static $passed   = 0;
	public static $sent     = array(); // Bodies posted to the content path since the last reset.
	public static $other    = array(); // Any other request made.
	public static $answer   = 200;     // Status for a chunk, or a callable( chunk number ).
	public static $requests = array( 'posts' );
	public static $writes   = array(); // Queries that are not reads.
	public static $watch    = false;

	public static function check( $label, $ok, $detail = null ) {
		$ok ? self::$passed++ : self::$failed++;
		if ( ! $ok ) {
			echo '  FAIL ', $label, null === $detail ? '' : ': ' . wp_json_encode( $detail, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ), "\n";
		}
	}

	public static function http( $pre, $args, $url ) {
		$path   = (string) wp_parse_url( $url, PHP_URL_PATH );
		$answer = array(
			'headers'  => array(),
			'body'     => '',
			'response' => array( 'code' => 200, 'message' => '' ),
			'cookies'  => array(),
			'filename' => null,
		);
		if ( CY_ULW_Reporter::INTAKE_PATH === $path ) {
			$answer['body'] = wp_json_encode( array( 'status' => 'ok', 'requests' => self::$requests ) );
			return $answer;
		}
		if ( CY_ULW_Posts::PATH === $path ) {
			$body         = json_decode( $args['body'], true );
			self::$sent[] = array( 'raw' => $args['body'], 'json' => $body, 'key' => $args['headers']['X-CY-Site-Key'] );
			$code         = is_callable( self::$answer ) ? call_user_func( self::$answer, $body['chunk'] ) : self::$answer;
			if ( 0 === $code ) {
				return new WP_Error( 'http_request_failed', 'cURL error 28: timed out' );
			}
			$answer['response']['code'] = $code;
			return $answer;
		}
		self::$other[] = $url;
		return new WP_Error( 'blocked', 'No request may leave the test' );
	}

	public static function query( $sql ) {
		if ( self::$watch && ! preg_match( '/^\s*(SELECT|SHOW|DESCRIBE|SET)\b/i', $sql ) ) {
			self::$writes[] = $sql;
		}
		return $sql;
	}

	/** Ask, as the dashboard does, and let cron run until the set has ended. */
	public static function ask( $answer = 200 ) {
		self::$sent   = array();
		self::$answer = $answer;
		CY_ULW_Reporter::send_snapshot();
		return self::cron();
	}

	public static function cron() {
		$runs = 0;
		while ( wp_next_scheduled( CY_ULW_POSTS_HOOK ) && $runs < 1000 ) {
			wp_clear_scheduled_hook( CY_ULW_POSTS_HOOK ); // As wp-cron.php does before it runs a one-off event.
			do_action( CY_ULW_POSTS_HOOK );
			$runs++;
		}
		return $runs;
	}

	/** Every post sent, by slug. */
	public static function posts() {
		$posts = array();
		foreach ( self::$sent as $chunk ) {
			foreach ( $chunk['json']['data']['posts'] as $post ) {
				$posts[ $post['slug'] ] = $post;
			}
		}
		return $posts;
	}

	public static function notes() {
		$last = end( self::$sent );
		return isset( $last['json']['data']['notes'] ) ? $last['json']['data']['notes'] : array();
	}

	public static function add( $slug, $content, array $more = array() ) {
		$id = wp_insert_post(
			wp_slash(
				array_merge(
					array(
						'post_type'     => 'post',
						'post_status'   => 'publish',
						'post_title'    => ucfirst( str_replace( '-', ' ', $slug ) ),
						'post_name'     => $slug,
						'post_content'  => $content,
						'post_author'   => $GLOBALS['cyt_author'],
						'post_date'     => '2024-03-01 20:00:00',
						'post_date_gmt' => '2024-03-02 02:00:00',
					),
					$more
				)
			),
			true
		);
		if ( is_wp_error( $id ) ) {
			throw new Exception( $slug . ': ' . $id->get_error_message() );
		}
		return $id;
	}

	public static function image( $name, $alt = '', $parent = 0, $caption = '', $mime = 'image/jpeg' ) {
		$ext = array( 'image/jpeg' => 'jpg', 'audio/mpeg' => 'mp3', 'video/mp4' => 'mp4' );
		$id  = wp_insert_attachment(
			array(
				'post_title'     => $name,
				'post_mime_type' => $mime,
				'post_excerpt'   => $caption,
				'post_status'    => 'inherit',
			),
			'2024/03/' . $name . '.' . $ext[ $mime ],
			$parent
		);
		if ( 'image/jpeg' === $mime ) {
			$size = function ( $w, $h ) use ( $name ) {
				return array( 'file' => "$name-{$w}x{$h}.jpg", 'width' => $w, 'height' => $h, 'mime-type' => 'image/jpeg' );
			};
			wp_update_attachment_metadata( $id, array( 'file' => "2024/03/$name.jpg", 'width' => 2000, 'height' => 1000, 'sizes' => array( 'thumbnail' => $size( 150, 150 ), 'large' => $size( 1024, 512 ) ) ) );
			update_post_meta( $id, '_wp_attachment_image_alt', $alt );
		}
		return $id;
	}

	public static function user( $login, $display, $email ) {
		$old = get_user_by( 'login', $login );
		return $old ? $old->ID : wp_insert_user( array( 'user_login' => $login, 'user_pass' => wp_generate_password(), 'user_email' => $email, 'display_name' => $display, 'role' => 'author' ) );
	}
}

$t = 'CY_ULW_Posts_Test';
echo 'PHP ', PHP_VERSION, ', WordPress ', get_bloginfo( 'version' ), "\n";

/* ------------------------------------------------------------------- set up */

cy_ulw_load_posts();
add_filter( 'pre_http_request', array( $t, 'http' ), 1, 3 );
add_filter( 'query', array( $t, 'query' ) );
wp_set_current_user( 1 );
kses_remove_filters();

global $wpdb;
foreach ( $wpdb->get_col( "SELECT ID FROM {$wpdb->posts}" ) as $id ) {
	wp_delete_post( $id, true );
}
foreach ( get_terms( array( 'taxonomy' => array( 'category', 'post_tag' ), 'hide_empty' => false ) ) as $term ) {
	wp_delete_term( $term->term_id, $term->taxonomy );
}
foreach ( array( CY_ULW_Posts::OPTION, 'sticky_posts' ) as $option ) {
	delete_option( $option );
}
CY_ULW_Reporter::unschedule();
$wpdb->query( "ALTER TABLE {$wpdb->posts} AUTO_INCREMENT = 1" );

$cyt_author = CY_ULW_Posts_Test::user( 'dreyes77', 'Dana Reyes', 'dana.private@example.com' );
$GLOBALS['cyt_author'] = $cyt_author;
$as_login = CY_ULW_Posts_Test::user( 'secretlogin', 'SecretLogin', 'secret@example.com' );
$as_email = CY_ULW_Posts_Test::user( 'mailuser', 'someone@example.com', 'someone@example.com' );

// Other plugins doing what they do on real sites.
add_shortcode( 'contact-form-7', function () { return '<form>PLUGIN CODE RAN</form>'; } );
add_shortcode( 'share_buttons', function () { return 'PLUGIN CODE RAN'; } );
$meddle = function ( $html ) { return $html . 'PLUGIN CODE RAN'; };
foreach ( array( 'the_content', 'render_block', 'post_gallery', 'img_caption_shortcode', 'wp_audio_shortcode', 'wp_video_shortcode', 'do_shortcode_tag', 'wp_get_attachment_image', 'embed_oembed_html' ) as $hook ) {
	add_filter( $hook, $meddle );
}
add_filter( 'wp_get_attachment_image_attributes', function ( $attr ) {
	$attr['data-src'] = $attr['src'];
	$attr['src']      = 'data:image/gif;base64,R0lGODlhAQABAAAAACw=';
	return $attr;
} );
register_block_type( 'acme/hero', array( 'render_callback' => function () { return 'PLUGIN CODE RAN'; } ) );
register_block_type( 'acme/box', array( 'render_callback' => function ( $a, $content ) { return $content . 'PLUGIN CODE RAN'; } ) );

$add   = array( $t, 'add' );
$photo = CY_ULW_Posts_Test::image( 'sale', 'A garden & a "gate"' );
$one   = CY_ULW_Posts_Test::image( 'one', 'Step one', 0, 'First "step"' );
$two   = CY_ULW_Posts_Test::image( 'two', 'Step two' );

$news    = wp_insert_term( 'News & views', 'category', array( 'slug' => 'news' ) )['term_id'];
$offers  = wp_insert_term( 'Offers', 'category', array( 'slug' => 'offers' ) )['term_id'];
$zebras  = wp_insert_term( 'Zebras', 'category', array( 'slug' => 'zebras' ) )['term_id'];

/* ----------------------------------------------------------------- samples */

$full = $add( 'spring-sale', "Everything is on \"sale\".\n\nSecond paragraph\nwith a break.\n\n[share_buttons]\n\n[contact-form-7 id=\"12\" title=\"Sign up\"]\n\n<!--more-->\n\nAfter the fold.<!--nextpage-->Page two.", array(
	'post_title'    => 'Tom & Ann’s “garden” <em>sale</em>',
	'post_excerpt'  => 'Written by &amp; hand',
	'post_category' => array( $news, $offers, $zebras ),
	'tags_input'    => array( 'Seeds & bulbs', 'Spring' ),
) );
set_post_thumbnail( $full, $photo );
set_post_format( $full, 'quote' );
stick_post( $full );
update_post_meta( $full, 'a_custom_field', 'CUSTOM FIELD VALUE' );
wp_insert_comment( array( 'comment_post_ID' => $full, 'comment_content' => 'A COMMENT', 'comment_author' => 'Reader', 'comment_approved' => 1 ) );

$seo = array(
	'_yoast_wpseo_title' => '%%title%% %%sep%% %%sitename%%', '_yoast_wpseo_metadesc' => 'Yoast says', '_yoast_wpseo_focuskw' => 'garden', '_yoast_wpseo_primary_category' => (string) $zebras, '_yoast_wpseo_meta-robots-noindex' => '1',
	'rank_math_title' => '%title% %sep% %sitename%', 'rank_math_description' => 'Rank Math says', 'rank_math_focus_keyword' => 'garden', 'rank_math_primary_category' => (string) $zebras, 'rank_math_robots' => array( 'noindex', 'nofollow' ),
	'_seopress_titles_title' => '%%post_title%%', '_seopress_titles_desc' => 'SEOPress says', '_seopress_analysis_target_kw' => 'garden', '_seopress_robots_primary_cat' => (string) $zebras, '_seopress_robots_index' => 'yes',
);
foreach ( $seo as $key => $value ) {
	update_post_meta( $full, $key, $value );
}

$indexed = $add( 'asks-to-be-listed', 'Text.' );
update_post_meta( $indexed, '_yoast_wpseo_meta-robots-noindex', '2' );
update_post_meta( $indexed, 'rank_math_robots', array( 'index' ) );
update_post_meta( $indexed, '_seopress_robots_primary_cat', 'none' );

$only_photo = $add( 'only-a-photo', "&nbsp;\n<!-- a comment with <img src='x'> -->\n<style>p{}</style>" );
set_post_thumbnail( $only_photo, $photo );
$add( 'one-picture', '<img src="https://example.com/a.jpg" alt="" />' );
$add( 'one-frame', '<iframe src="https://www.google.com/maps/embed?pb=1"></iframe>' );

$add( 'one-script', '<div id="f"></div><script src="https://forms.example.com/embed.js"></script>' );
$add( 'only-a-script-of-its-own', '<script>var tracked = 1;</script>' );

$secret = $add( 'members-letter', 'THE HIDDEN TEXT', array( 'post_password' => 'pw', 'post_excerpt' => 'THE HIDDEN EXCERPT' ) );
set_post_thumbnail( $secret, $photo );
update_post_meta( $secret, '_yoast_wpseo_metadesc', 'THE HIDDEN SUMMARY' );
update_post_meta( $secret, 'rank_math_description', 'THE HIDDEN SUMMARY' );
update_post_meta( $secret, '_seopress_titles_desc', 'THE HIDDEN SUMMARY' );
$spaces = $add( 'password-of-spaces', 'THE HIDDEN TEXT' );
$wpdb->update( $wpdb->posts, array( 'post_password' => '  ' ), array( 'ID' => $spaces ) );

foreach ( array( 'draft', 'private', 'pending', 'future' ) as $status ) {
	$add( 'unseen-' . $status, 'UNPUBLISHED TEXT', array( 'post_status' => $status ) + ( 'future' === $status ? array( 'post_date' => '2099-01-01 00:00:00', 'post_date_gmt' => '2099-01-01 00:00:00' ) : array() ) );
}
$add( 'a-page', 'PAGE TEXT', array( 'post_type' => 'page' ) );

$add( 'signed-with-login', 'Text.', array( 'post_author' => $as_login ) );
$add( 'signed-with-email', 'Text.', array( 'post_author' => $as_email ) );
$add( 'no-author', 'Text.', array( 'post_author' => 99999 ) );

$elementor = $add( 'made-with-elementor', 'Left-over text' );
update_post_meta( $elementor, '_elementor_edit_mode', 'builder' );
update_post_meta( $elementor, '_elementor_data', '[{"id":"1"}]' );
$add( 'made-with-wpbakery', '[vc_row][vc_column][vc_column_text]Hi[/vc_column_text][/vc_column][/vc_row]' );

$add( 'long-wpbakery', '[vc_row][vc_column_text]' . str_repeat( 'Long. ', 200000 ) . '[/vc_column_text][/vc_row]' );

$add( 'videos', "Look:\n\nhttps://www.youtube.com/watch?v=ab--cdefghi&amp;t=1m5s\n\nhttps://youtu.be/ZZZZZZZZZZZ?si=x\n\n[embed width=\"200\"]https://vimeo.com/123456789/abcdef0123[/embed]\n\n[video src=\"https://www.youtube.com/watch?feature=share&amp;v=YYYYYYYYYYY&amp;t=90\"]\n\n[video mp4=\"https://example.com/v.mp4\"]\n\nhttps://example.com/talk.mp3\n\nhttps://twitter.com/example/status/1\n\nhttps://example.com/just-an-address\n\nIn a line https://youtu.be/XXXXXXXXXXX of text.\n\n[embed]https://example.com/unknown[/embed]" );
$add( 'gallery', "[gallery columns=\"2\" ids=\"$two,$one\" orderby=\"rand\"]\n\nWrite [[gallery]] for one." );
$with_uploads = $add( 'gallery-of-uploads', '[gallery][audio][playlist]' );
$up           = CY_ULW_Posts_Test::image( 'uploaded', '', $with_uploads );
CY_ULW_Posts_Test::image( 'song', '', $with_uploads, '', 'audio/mpeg' );
$add( 'gallery-of-a-hidden-post', "Text. [gallery id=\"$secret\"]" );
CY_ULW_Posts_Test::image( 'hidden', '', $secret );
$add( 'caption', "[caption id=\"attachment_1\" align=\"alignleft\" width=\"300\"]<a href=\"https://example.com/big.jpg\"><img src=\"https://example.com/a.jpg\" alt=\"\" /></a> Rows a \"hand\" apart[/caption]\n\nText." );

$pattern  = $add( 'pattern', "<!-- wp:paragraph --><p>From the pattern.</p><!-- /wp:paragraph -->\n<!-- wp:embed {\"url\":\"https://youtu.be/PPPPPPPPPPP\"} --><figure class=\"wp-block-embed\"><div class=\"wp-block-embed__wrapper\">\nhttps://youtu.be/PPPPPPPPPPP\n</div></figure><!-- /wp:embed -->", array( 'post_type' => 'wp_block' ) );
$draft_pt = $add( 'draft-pattern', '<!-- wp:paragraph --><p>UNPUBLISHED TEXT</p><!-- /wp:paragraph -->', array( 'post_type' => 'wp_block', 'post_status' => 'draft' ) );
$loop     = $add( 'loop-pattern', 'x', array( 'post_type' => 'wp_block' ) );
wp_update_post( wp_slash( array( 'ID' => $loop, 'post_content' => "<!-- wp:block {\"ref\":$loop} /-->" ) ) );
$blocks = $add( 'blocks', "<!-- wp:paragraph -->\n<p>First\nline \"quoted\".</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:group --><div class=\"wp-block-group\"><!-- wp:image {\"id\":$photo} --><figure class=\"wp-block-image\"><img src=\"https://example.com/b.jpg\" alt=\"\"/></figure><!-- /wp:image --></div><!-- /wp:group -->\n\n<!-- wp:acme/box --><div>Saved by another plugin.</div><!-- /wp:acme/box -->\n<!-- wp:acme/hero {\"secret\":\"BLOCK SETTING\"} /-->\n<!-- wp:latest-posts /-->\n<!-- wp:block {\"ref\":$pattern} /--><!-- wp:block {\"ref\":$draft_pt} /--><!-- wp:block {\"ref\":$loop} /-->\n<!-- wp:paragraph {\"metadata\":{\"blockVisibility\":false}} --><p>HIDDEN BLOCK</p><!-- /wp:paragraph -->\n<!-- wp:paragraph {\"metadata\":{\"bindings\":{\"content\":{\"source\":\"core/post-meta\",\"args\":{\"key\":\"a_custom_field\"}}}}} --><p>Placeholder</p><!-- /wp:paragraph -->\n<!-- wp:footnotes /-->" );
update_post_meta( $blocks, 'footnotes', wp_slash( '[{"id":"n1","content":"A <em>footnote</em>."}]' ) );
$wpdb->insert( $wpdb->postmeta, array( 'post_id' => $blocks, 'meta_key' => 'Footnotes', 'meta_value' => 'CUSTOM FIELD VALUE' ) );
$add( 'only-plugin-blocks', '<!-- wp:acme/hero /-->' );
$add( 'pattern-with-own-words', "<!-- wp:paragraph --><p>Text.</p><!-- /wp:paragraph --><!-- wp:block {\"ref\":$pattern,\"content\":{\"Heading\":{\"content\":\"Mine\"}}} /-->" );

$add( 'no-title', 'A post nobody named.', array( 'post_title' => '' ) );
$no_slug = $add( 'no-slug', 'Text.' );
$wpdb->update( $wpdb->posts, array( 'post_name' => '' ), array( 'ID' => $no_slug ) );
$no_gmt = $add( 'no-gmt-date', 'Text.' );
$wpdb->query( "SET SESSION sql_mode = ''" );
$wpdb->update( $wpdb->posts, array( 'post_date_gmt' => '0000-00-00 00:00:00' ), array( 'ID' => $no_gmt ) );
$no_local = $add( 'no-local-date', 'Text.' );
$wpdb->update( $wpdb->posts, array( 'post_date' => '0000-00-00 00:00:00' ), array( 'ID' => $no_local ) );
$no_date = $add( 'no-date', 'Text.' );
$wpdb->update( $wpdb->posts, array( 'post_date' => '0000-00-00 00:00:00', 'post_date_gmt' => '0000-00-00 00:00:00' ), array( 'ID' => $no_date ) );
$add( '%d0%b2%d0%b5%d1%81%d0%bd%d0%b0', 'Первый день в саду ☕ 🌱', array( 'post_title' => 'Весна ☕' ) );
$add( 'many-tags', 'Text.', array( 'tags_input' => array_map( function ( $i ) { return "tag $i"; }, range( 1, 103 ) ) ) );

// One byte under, over, and far over the limit, measured as sent.
$fits  = $add( 'just-fits', '<p>x</p>' );
$over  = $add( 'just-over', '<p>x</p>' );
$add( 'cyrillic', '<p>' . str_repeat( 'ж', 100000 ) . '</p>' );
$add( 'enormous', '<p>' . str_repeat( 'Long. ', 200000 ) . '</p>' );
$add( 'long', '<p>' . str_repeat( 'x', 450000 ) . '</p>' );
$add( 'long-too', '<p>' . str_repeat( 'x', 450000 ) . '</p>' );
wp_set_current_user( 0 );

/* --------------------------------------------- one whole run, start to end */

$snapshot = function () use ( $wpdb ) {
	$sums = array();
	foreach ( $wpdb->get_col( 'SHOW TABLES' ) as $table ) {
		$sums[ $table ] = $wpdb->options === $table
			? $wpdb->get_var( "SELECT MD5( GROUP_CONCAT( MD5( CONCAT_WS( '|', option_name, option_value, autoload ) ) ORDER BY option_id ) ) FROM {$wpdb->options} WHERE option_name NOT IN ( 'cy_ulw_posts', 'cron', 'cy_ulw_reporter' )" )
			: $wpdb->get_row( "CHECKSUM TABLE `$table`", ARRAY_N )[1];
	}
	return $sums;
};
$wpdb->query( 'SET SESSION group_concat_max_len = 10000000' );

// Bring the two boundary posts to exactly 500,000 and 500,001 bytes.
CY_ULW_Posts_Test::ask();
$posts = CY_ULW_Posts_Test::posts();
foreach ( array( 'just-fits' => 500000, 'just-over' => 500001 ) as $slug => $bytes ) {
	$short = $bytes - strlen( wp_json_encode( $posts[ $slug ] ) );
	$wpdb->update( $wpdb->posts, array( 'post_content' => '<p>x' . str_repeat( 'x', $short ) . '</p>' ), array( 'post_name' => $slug ) );
}
delete_option( CY_ULW_Posts::OPTION );
wp_cache_flush();

CY_ULW_Posts_Test::$requests = array( 'posts', 'something-new', 7 );
CY_ULW_Posts_Test::$sent     = array();
CY_ULW_Posts_Test::$other    = array();
CY_ULW_Reporter::send_snapshot();
$t::check( 'the request queues a set', 'queued' === CY_ULW_Posts::state()['status'] && wp_next_scheduled( CY_ULW_POSTS_HOOK ) );
$t::check( 'nothing is sent in the same request', ! $t::$sent );
$before     = $snapshot();
$t::$watch  = true;
$tags       = $GLOBALS['shortcode_tags'];
$t::cron();
$t::$watch  = false;
$t::check( 'no table changes but for the plugin\'s own option and cron', $before === $snapshot(), array_keys( array_diff_assoc( $before, $snapshot() ) ) );
$strange = array_values( array_filter( $t::$writes, function ( $sql ) { return ! preg_match( "/option_name` = '(cy_ulw_posts|cron)'|VALUES \\('(cy_ulw_posts|cron)'/", $sql ); } ) );
$t::check( 'every write is to those two', $t::$writes && ! $strange, array_map( function ( $s ) { return substr( $s, 0, 200 ); }, $strange ) );
$t::check( 'no other site is called', ! $t::$other, $t::$other );
$t::check( 'the shortcode list is as it was', $tags === $GLOBALS['shortcode_tags'] );

$posts = $t::posts();
$raw   = implode( "\n", wp_list_pluck( $t::$sent, 'raw' ) );
$state = CY_ULW_Posts::state();
if ( getenv( 'CY_ULW_TEST_OUT' ) ) {
	file_put_contents( getenv( 'CY_ULW_TEST_OUT' ), '[' . implode( ',', wp_list_pluck( $t::$sent, 'raw' ) ) . ']' );
}

/* ------------------------------------------------------------ the envelope */

$numbers = array_map( function ( $c ) { return $c['json']['chunk']; }, $t::$sent );
$last    = end( $t::$sent )['json'];
$t::check( 'the run is complete', 'complete' === $state['status'], $state );
$t::check( 'chunks count from 1', range( 1, count( $numbers ) ) === $numbers, $numbers );
$t::check( 'one set ID', 1 === count( array_unique( array_map( function ( $c ) { return $c['json']['set_id']; }, $t::$sent ) ) ) );
$t::check( 'only the last is complete', array( count( $numbers ) - 1 ) === array_keys( array_filter( array_map( function ( $c ) { return $c['json']['complete']; }, $t::$sent ) ) ) );
$t::check( 'the totals are right', array( 'chunks' => count( $numbers ), 'posts' => count( $posts ) ) === $last['totals'], $last['totals'] );
$t::check( 'no chunk over 900,000 bytes', 900000 >= max( array_map( function ( $c ) { return strlen( $c['raw'] ); }, $t::$sent ) ) );
$t::check( 'the two long posts are in different chunks', max( array_map( function ( $c ) { return strlen( $c['raw'] ); }, $t::$sent ) ) > 450000 && count( $numbers ) > 4 );
$t::check( 'with the site\'s key', CY_ULW_Reporter::config()['site_key'] === $t::$sent[0]['key'] );

/* --------------------------------------------------------- what never goes */

foreach ( array( 'PLUGIN CODE RAN', 'HIDDEN', 'UNPUBLISHED', 'PAGE TEXT', 'CUSTOM FIELD VALUE', 'A COMMENT', 'BLOCK SETTING', 'data:image', 'dreyes77', 'secretlogin', 'SecretLogin', 'mailuser', 'someone@', 'dana.private', 'secret@', '<!-- wp:' ) as $never ) {
	$t::check( "never sent: $never", false === strpos( $raw, $never ), substr( $raw, max( 0, (int) strpos( $raw, $never ) - 80 ), 200 ) );
}
$t::check( 'only published posts', ! array_filter( array_keys( $posts ), function ( $s ) { return 0 === strpos( $s, 'unseen' ) || 'a-page' === $s; } ) );

/* ----------------------------------------------------------- field by field */

$p = $posts['spring-sale'];
$t::check( 'title is plain text', 'Tom & Ann’s “garden” sale' === $p['title'], $p['title'] );
$t::check( 'excerpt is plain text', 'Written by & hand' === $p['excerpt'], $p['excerpt'] );
$t::check( 'dates', '2024-03-01T20:00:00' === $p['date'] && '2024-03-02T02:00:00Z' === $p['date_gmt'] );
$t::check( 'address', home_url( '/spring-sale/' ) === $p['url'], $p['url'] );
$t::check( 'author by public name', 'Dana Reyes' === $p['author'] );
$t::check( 'tags', array( 'Seeds & bulbs', 'Spring' ) === wp_list_pluck( $p['tags'], 'name' ), $p['tags'] );
$t::check( 'featured image', 'A garden & a "gate"' === $p['featured_image']['alt'] && false !== strpos( $p['featured_image']['url'], '/2024/03/sale.jpg' ), $p['featured_image'] );
$t::check( 'format and sticky', 'quote' === $p['format'] && true === $p['sticky'] && 'standard' === $posts['videos']['format'] && false === $posts['videos']['sticky'] );
$t::check( 'no language on a site with one', null === $p['language'] );
$html = $p['content']['html'];
$t::check( 'WordPress\'s own formatting', false !== strpos( $html, '<p>Everything is on &#8220;sale&#8221;.</p>' ) && false !== strpos( $html, "Second paragraph<br />\nwith a break." ), $html );
$t::check( 'other plugins\' shortcodes stay as text, quotes and all', false !== strpos( $html, '[contact-form-7 id="12" title="Sign up"]' ) && array( 'share_buttons', 'contact-form-7' ) === $p['content']['shortcodes_left'], $p['content'] );
$t::check( 'all pages of the post, no page breaks', false !== strpos( $html, "<p>After the fold.</p>\n<p>Page two.</p>" ) && false === strpos( $html, '<!--' ), $html );

$plugin = CY_ULW_Inventory::seo_plugin();
echo '  SEO plugin: ', $plugin ? $plugin : 'none', "\n";
$names = wp_list_pluck( $p['categories'], 'name' );
if ( $plugin ) {
	$said = array( 'yoast' => 'Yoast says', 'rank-math' => 'Rank Math says', 'seopress' => 'SEOPress says' );
	$t::check( 'main category first', array( 'Zebras', 'News & views', 'Offers' ) === $names, $names );
	$t::check( 'SEO fields as stored', $said[ $plugin ] === $p['seo']['description'] && false !== strpos( $p['seo']['title'], '%' ), $p['seo'] );
	$t::check( 'noindex', true === $p['noindex'] && false === $posts['asks-to-be-listed']['noindex'] );
} else {
	$t::check( 'categories by name', array( 'News & views', 'Offers', 'Zebras' ) === $names, $names );
	$t::check( 'no SEO plugin, no SEO fields', null === $p['seo'] && false === $p['noindex'] );
}

$is = function ( $slug, $state, $builder = null ) use ( $posts, $t ) {
	$got = isset( $posts[ $slug ] ) ? $posts[ $slug ]['content'] : array( 'state' => 'not sent' );
	if ( isset( $got['html'] ) ) {
		$got['html'] = substr( $got['html'], 0, 300 );
	}
	$t::check( "$slug is $state", $state === $got['state'] && ( isset( $got['builder'] ) ? $got['builder'] : null ) === $builder, $got );
};
$is( 'only-a-photo', 'empty' );
$t::check( 'the photo goes along', null !== $posts['only-a-photo']['featured_image'] );
$is( 'one-picture', 'html' );
$is( 'one-frame', 'html' );
$is( 'one-script', 'html' );
$is( 'only-a-script-of-its-own', 'empty' );
$is( 'long-wpbakery', 'builder', 'wpbakery' );
foreach ( array( 'members-letter', 'password-of-spaces' ) as $slug ) {
	$is( $slug, 'protected' );
	$t::check( "$slug carries nothing but its name", '' === $posts[ $slug ]['excerpt'] && null === $posts[ $slug ]['seo'] && null === $posts[ $slug ]['featured_image'] );
}
$is( 'made-with-elementor', 'builder', 'elementor' );
$is( 'made-with-wpbakery', 'builder', 'wpbakery' );
$is( 'only-plugin-blocks', 'builder', 'blocks' );
$is( 'pattern-with-own-words', 'builder', 'blocks' );
$is( 'just-fits', 'html' );
$is( 'just-over', 'too_large' );
$is( 'cyrillic', 'too_large' );
$is( 'enormous', 'too_large' );
$t::check( 'the one that just fits is 500,000 bytes', 500000 === strlen( wp_json_encode( $posts['just-fits'] ) ), strlen( wp_json_encode( $posts['just-fits'] ) ) );

$t::check( 'authors left off', null === $posts['signed-with-login']['author'] && null === $posts['signed-with-email']['author'] && null === $posts['no-author']['author'] );
$t::check( 'no title', '' === $posts['no-title']['title'] );
$t::check( 'no slug: the ID', isset( $posts[ (string) $no_slug ] ) && home_url( '/?p=' . $no_slug ) === $posts[ (string) $no_slug ]['url'], array_keys( $posts ) );
$t::check( 'no UTC date', null === $posts['no-gmt-date']['date_gmt'] );
$t::check( 'no local date: worked out', '2024-03-02T02:00:00' === $posts['no-local-date']['date'], $posts['no-local-date']['date'] );
$t::check( 'no date at all: left out', ! isset( $posts['no-date'] ) );
$t::check( 'not in our alphabet', 'Весна ☕' === $posts['%d0%b2%d0%b5%d1%81%d0%bd%d0%b0']['title'] );
$t::check( '100 tags at most', 100 === count( $posts['many-tags']['tags'] ) );

/* ----------------------------------------------- videos, pictures, blocks */

$has = function ( $slug, $label, $needle, $not = false ) use ( $posts, $t ) {
	$html = isset( $posts[ $slug ]['content']['html'] ) ? $posts[ $slug ]['content']['html'] : '';
	$t::check( "$slug: $label", $not === ( false === strpos( $html, $needle ) ), $html );
};
$has( 'videos', 'YouTube address with a start time', 'src="https://www.youtube.com/embed/ab--cdefghi?start=65"' );
$has( 'videos', 'youtu.be', 'src="https://www.youtube.com/embed/ZZZZZZZZZZZ"' );
$has( 'videos', 'unlisted Vimeo in [embed]', 'src="https://player.vimeo.com/video/123456789?h=abcdef0123"' );
$has( 'videos', 'YouTube in [video]', 'src="https://www.youtube.com/embed/YYYYYYYYYYY?start=90"' );
$has( 'videos', '[video] file', '<video controls="controls" preload="none" src="https://example.com/v.mp4"></video>' );
$has( 'videos', 'sound file', '<audio controls="controls" preload="none" src="https://example.com/talk.mp3"></audio>' );
$has( 'videos', 'a tweet becomes a link', '<a href="https://twitter.com/example/status/1">' );
$has( 'videos', 'an address WordPress would not embed stays text', '<p>https://example.com/just-an-address</p>' );
$has( 'videos', 'an address in a sentence stays text', 'In a line https://youtu.be/XXXXXXXXXXX of text.' );
$has( 'videos', '[embed] of an unknown site is a link', '<a href="https://example.com/unknown">' );
$html = $posts['gallery']['content']['html'];
$t::check( 'gallery: large pictures in order, alt, caption, no links', strpos( $html, 'two-1024x512.jpg" alt="Step two" width="1024" height="512"' ) < strpos( $html, 'one-1024x512.jpg" alt="Step one"' ) && false !== strpos( $html, 'two-1024x512.jpg' ) && false !== strpos( $html, '<figcaption>First &#8220;step&#8221;</figcaption>' ) && false === strpos( $html, '<a ' ), $html );
$has( 'gallery', '[[gallery]] is text', 'Write [gallery] for one.' );
$t::check( 'gallery: nothing left to name', array() === $posts['gallery']['content']['shortcodes_left'] );
$has( 'gallery-of-uploads', 'its own uploads', 'uploaded-1024x512.jpg' );
$t::check( 'the sound file plays twice, from [audio] and [playlist]', 2 === substr_count( $posts['gallery-of-uploads']['content']['html'], '/2024/03/song.mp3"></audio>' ), $posts['gallery-of-uploads']['content'] );
$has( 'gallery-of-a-hidden-post', 'nothing from a protected post', '<img', true );
$has( 'caption', 'figure with its caption', '<figure class="wp-caption alignleft"><a href="https://example.com/big.jpg"><img src="https://example.com/a.jpg" alt="" /></a><figcaption class="wp-caption-text">Rows a &#8220;hand&#8221; apart</figcaption></figure>' );
$has( 'blocks', 'no extra breaks', "<p>First\nline &#8220;quoted&#8221;.</p>" );
$has( 'blocks', 'nested image', '<div class="wp-block-group"><figure class="wp-block-image"><img src="https://example.com/b.jpg" alt=""/></figure></div>' );
$has( 'blocks', 'another plugin\'s saved text', '<div>Saved by another plugin.</div>' );
$has( 'blocks', 'synced pattern', '<p>From the pattern.</p>' );
$has( 'blocks', 'video in a synced pattern', 'https://www.youtube.com/embed/PPPPPPPPPPP' );
$has( 'blocks', 'footnotes', '<li id="n1">A <em>footnote</em>.</li>' );
$has( 'blocks', 'bound text stays as saved', '<p>Placeholder</p>' );

$notes = implode( "\n", $t::notes() );
foreach ( array( '1 post could not be read and was left out.', '2 posts were sent without the author\'s name', 'The block "acme/hero" was left out of post ' . $blocks, 'The block "core/latest-posts" was left out of post ' . $blocks, 'Post ' . $no_date . ' ("No date") was left out: it has no date.', 'has 103 tags; only the first 100 were sent.' ) as $note ) {
	$t::check( "noted: $note", false !== strpos( $notes, $note ), $t::notes() );
}
$t::check( 'the screen says so', false !== strpos( CY_ULW_Posts::status_text(), count( $posts ) . ' posts in ' . count( $numbers ) . ' parts, all accepted' ), CY_ULW_Posts::status_text() );

/* ---------------------------------------------------------- runs and pauses */

$first = $posts;
$t::ask();
$t::check( 'a second send is the same, post for post', $first === $t::posts(), array_keys( array_filter( $first, function ( $post, $slug ) use ( $t ) { return $post !== $t::posts()[ $slug ]; }, ARRAY_FILTER_USE_BOTH ) ) );

add_filter( 'cy_ulw_posts_time_budget', '__return_zero' );
$runs = $t::ask();
$t::check( 'paused after every step, it still sends the same', $runs > 2 && $first === $t::posts() && 'complete' === CY_ULW_Posts::state()['status'], $runs );

// Asked again half-way.
$t::$sent = array();
CY_ULW_Reporter::send_snapshot();
wp_clear_scheduled_hook( CY_ULW_POSTS_HOOK );
do_action( CY_ULW_POSTS_HOOK );
$half = CY_ULW_Posts::state();
CY_ULW_Reporter::send_snapshot();
$t::check( 'asked again while paused: nothing starts over', 'paused' === $half['status'] && $half === CY_ULW_Posts::state(), array( $half['status'], CY_ULW_Posts::state()['set_id'] ) );
update_option( CY_ULW_Posts::OPTION, array_merge( $half, array( 'status' => 'running', 'heartbeat' => time() ) ), false );
CY_ULW_Reporter::send_snapshot();
$t::check( 'asked again while running: nothing starts over', $half['set_id'] === CY_ULW_Posts::state()['set_id'] && 'running' === CY_ULW_Posts::state()['status'] );
$count = count( $t::$sent );
do_action( CY_ULW_POSTS_HOOK );
$t::check( 'a stray event while running sends nothing', count( $t::$sent ) === $count );
wp_clear_scheduled_hook( CY_ULW_POSTS_HOOK );
update_option( CY_ULW_Posts::OPTION, array_merge( $half, array( 'status' => 'running', 'heartbeat' => time() - 1000 ) ), false );
$t::check( 'a dead run is called that', false !== strpos( CY_ULW_Posts::status_text(), 'stopped without finishing' ), CY_ULW_Posts::status_text() );
CY_ULW_Reporter::send_snapshot();
$t::check( 'asked again after a dead run: it starts over', 'queued' === CY_ULW_Posts::state()['status'] );
$t::cron();
$t::check( 'and completes with a new set', 'complete' === CY_ULW_Posts::state()['status'] && $half['set_id'] !== CY_ULW_Posts::state()['set_id'] );
remove_filter( 'cy_ulw_posts_time_budget', '__return_zero' );

/* ------------------------------------------------------------- refusals */

$says = array( 0 => 'No answer from the dashboard', 302 => 'Cloudflare', 400 => 'could not read', 401 => 'site key missing', 403 => 'Cloudflare', 404 => 'does not take blog posts yet', 409 => 'does not match', 412 => 'Nobody has asked', 413 => 'too large', 422 => 'did not expect', 500 => 'HTTP 500' );
foreach ( $says as $code => $words ) {
	$t::ask( $code );
	$state = CY_ULW_Posts::state();
	$t::check( "HTTP $code stops the run and is explained", 'failed' === $state['status'] && $code === $state['code'] && 1 === count( $t::$sent ) && false !== strpos( CY_ULW_Posts::status_text(), $words ) && ! wp_next_scheduled( CY_ULW_POSTS_HOOK ), $state );
}
$t::ask( function ( $chunk ) { return 2 === $chunk ? 500 : 200; } );
$t::check( 'a refused second part ends it there', 'failed' === CY_ULW_Posts::state()['status'] && 2 === count( $t::$sent ) && false !== strpos( CY_ULW_Posts::status_text(), 'Stopped after part 1' ), CY_ULW_Posts::status_text() );
$t::ask( 202 );
$t::check( 'any 2xx is a yes', 'complete' === CY_ULW_Posts::state()['status'] );

foreach ( array( array(), array( 'inventory-later' ), 'posts', null ) as $nothing ) {
	delete_option( CY_ULW_Posts::OPTION );
	$t::$requests = $nothing;
	$t::ask();
	$t::check( 'not asked, nothing sent: ' . wp_json_encode( $nothing ), ! $t::$sent && false === get_option( CY_ULW_Posts::OPTION ) );
}
do_action( CY_ULW_POSTS_HOOK );
$t::check( 'a stray event sends nothing', ! $t::$sent );
$t::$requests = array( 'posts' );

CY_ULW_Reporter::send_snapshot();
add_filter( 'cy_ulw_reporting_enabled', '__return_false' );
$t::cron();
$t::check( 'switched off meanwhile: nothing sent', ! $t::$sent && false !== strpos( CY_ULW_Posts::status_text(), 'switched off' ) );
$t::check( 'switched off: no request, no check', false === CY_ULW_Posts::request() && false === CY_ULW_Reporter::check_requests() && ! wp_next_scheduled( CY_ULW_Reporter::CHECK_HOOK ) );
remove_filter( 'cy_ulw_reporting_enabled', '__return_false' );

// More posts that cannot be read than are named: the count says so. (As many as were sent before: the one
// without a date is left out too now, and the one without a slug never gets as far as this filter.)
delete_option( CY_ULW_Posts::OPTION );
$throw = function () { throw new Exception( 'a plugin gave up' ); };
add_filter( 'post_link', $throw );
$t::ask();
remove_filter( 'post_link', $throw );
$t::check( 'posts left out are all counted, the first 30 named', 'complete' === CY_ULW_Posts::state()['status'] && in_array( count( $first ) . ' posts could not be read and were left out.', $t::notes(), true ) && 30 === count( preg_grep( '/^Post \d+ .*was left out: /', $t::notes() ) ), array( count( $first ), $t::notes() ) );

// A failed query must not pass for "this post has none".
foreach ( array( 'builder' => '_elementor_edit_mode', 'terms' => 'term_relationships' ) as $what => $sign ) {
	delete_option( CY_ULW_Posts::OPTION );
	wp_cache_flush();
	$break = function ( $sql ) use ( $sign ) { return false !== strpos( $sql, $sign ) && 0 === strpos( ltrim( $sql ), 'SELECT' ) ? 'SELECT nonsense FROM nowhere' : $sql; };
	add_filter( 'query', $break );
	$wpdb->suppress_errors( true );
	$t::ask();
	$wpdb->suppress_errors( false );
	remove_filter( 'query', $break );
	$t::check( "a failed query for $what ends the run", 'failed' === CY_ULW_Posts::state()['status'] && ! $t::$sent && false !== strpos( CY_ULW_Posts::status_text(), 'database answered' ), CY_ULW_Posts::state() );
}
wp_cache_flush();

// The database going wrong must not look like the end of the blog.
delete_option( CY_ULW_Posts::OPTION );
$break = function ( $sql ) { return false !== strpos( $sql, "post_type = 'post' AND post_status = 'publish' AND ID >" ) && count( CY_ULW_Posts_Test::$sent ) > 0 ? 'SELECT nonsense FROM nowhere' : $sql; };
add_filter( 'query', $break );
$wpdb->suppress_errors( true );
$t::ask();
$wpdb->suppress_errors( false );
remove_filter( 'query', $break );
$t::check( 'a database error is not the end of the blog', 'failed' === CY_ULW_Posts::state()['status'] && ! end( $t::$sent )['json']['complete'], CY_ULW_Posts::state() );

/* --------------------------------------------------- check now, and clean-up */

$t::$sent = array();
CY_ULW_Reporter::check_requests();
CY_ULW_Reporter::check_requests();
$t::check( 'the button queues one check and sends nothing itself', wp_next_scheduled( CY_ULW_Reporter::CHECK_HOOK ) && ! $t::$sent );
wp_clear_scheduled_hook( CY_ULW_Reporter::CHECK_HOOK );
delete_option( CY_ULW_Posts::OPTION );
do_action( CY_ULW_Reporter::CHECK_HOOK );
$t::check( 'the check reads the request', 'queued' === CY_ULW_Posts::state()['status'] );

CY_ULW_Reporter::check_requests();
CY_ULW_Reporter::unschedule();
$t::check( 'deactivation clears every event', ! array_filter( array( CY_ULW_Reporter::CRON_HOOK, CY_ULW_Reporter::CHECK_HOOK, CY_ULW_INVENTORY_HOOK, CY_ULW_POSTS_HOOK ), 'wp_next_scheduled' ) );
$t::check( 'a queued set without its event is called dead', false !== strpos( CY_ULW_Posts::status_text(), 'stopped without finishing' ) );

foreach ( $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'post'" ) as $id ) {
	wp_delete_post( $id, true );
}
$t::ask();
$t::check( 'no posts at all: one closing part', 1 === count( $t::$sent ) && array( 'chunks' => 1, 'posts' => 0 ) === $t::$sent[0]['json']['totals'] && array() === $t::$sent[0]['json']['data']['posts'], $t::$sent );

echo $t::$failed ? "FAILED: {$t::$failed} of " . ( $t::$failed + $t::$passed ) . " checks\n" : "All {$t::$passed} checks passed\n";
exit( $t::$failed ? 1 : 0 );
