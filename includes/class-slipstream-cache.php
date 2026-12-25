<?php
/**
 * Page cache: stores finished pages as static HTML (plus a gzip copy) and clears exactly the
 * pages affected when content changes.
 *
 * Serving happens in wp-content/advanced-cache.php before WordPress loads. If that drop-in
 * can't be installed (another cache plugin, read-only wp-config.php), Slipstream serves from
 * the same files as soon as the plugin itself loads, which is still far faster than building
 * the page.
 *
 * @package Slipstream
 */

defined( 'ABSPATH' ) || exit;

class Slipstream_Cache {

	const MARKER = 'Slipstream advanced-cache drop-in';

	/** @var bool */
	private static $buffering = false;

	public static function init() {
		add_action( 'template_redirect', array( __CLASS__, 'start' ), -1000 );

		// Clear what changed.
		add_action( 'transition_post_status', array( __CLASS__, 'on_status' ), 10, 3 );
		// Before: the address and categories it has now. After: the new ones (the block editor sets
		// categories only after save_post, so save_post is too early).
		add_action( 'pre_post_update', array( __CLASS__, 'on_change' ) );
		add_action( 'wp_after_insert_post', array( __CLASS__, 'on_change' ) );
		add_action( 'before_delete_post', array( __CLASS__, 'purge_post' ) );
		// Content that shows on many pages: menus, templates, synced patterns, theme-builder blocks.
		add_action( 'save_post', array( __CLASS__, 'on_shared_content' ), 20, 2 );
		add_action( 'deleted_post', array( __CLASS__, 'on_shared_content' ), 20, 2 );
		foreach ( array( 'updated_option', 'added_option', 'deleted_option' ) as $hook ) {
			add_action( $hook, array( __CLASS__, 'on_option' ) );
		}
		add_action( 'edited_term', array( __CLASS__, 'on_term' ), 20, 3 );
		add_action( 'delete_term', array( __CLASS__, 'on_term' ), 20, 3 );
		add_action( 'comment_post', array( __CLASS__, 'on_comment' ), 20, 2 );
		add_action( 'wp_set_comment_status', array( __CLASS__, 'on_comment_status' ), 20 );
		add_action( 'edit_comment', array( __CLASS__, 'on_comment_status' ), 20 );
		add_action( 'deleted_comment', array( __CLASS__, 'on_comment_deleted' ), 20, 2 );
		foreach ( array( 'woocommerce_product_set_stock', 'woocommerce_variation_set_stock', 'woocommerce_product_set_stock_status', 'woocommerce_variation_set_stock_status', 'woocommerce_update_product', 'woocommerce_update_product_variation' ) as $hook ) {
			add_action( $hook, array( __CLASS__, 'on_product' ) );
		}
		foreach ( array( 'switch_theme', 'customize_save_after', 'wp_update_nav_menu', 'wp_delete_nav_menu', 'activated_plugin', 'deactivated_plugin', 'upgrader_process_complete', 'slipstream_settings_updated' ) as $hook ) {
			add_action( $hook, array( __CLASS__, 'purge_all_soon' ) );
		}
		add_action( 'shutdown', array( __CLASS__, 'maybe_purge_all' ), 0 );
		add_action( 'slipstream_cleanup', array( __CLASS__, 'cleanup_expired' ) );
	}

	/* ================================================================ paths */

	public static function dir() {
		return WP_CONTENT_DIR . '/cache/slipstream';
	}

	public static function config_file() {
		return WP_CONTENT_DIR . '/cache/slipstream-config.php';
	}

	/** Settings the drop-in needs, without touching the database. */
	public static function config() {
		$s = Slipstream_Settings::all();
		return array(
			'enabled'         => (bool) $s['cache'],
			'dir'             => self::dir(),
			'lifespan'        => (int) $s['lifespan_hours'] * HOUR_IN_SECONDS,
			'mobile'          => (bool) $s['mobile_cache'],
			'ignore_query'    => (array) $s['ignore_query'],
			'exclude_paths'   => (array) $s['exclude_paths'],
			'exclude_cookies' => (array) $s['exclude_cookies'],
			'exclude_agents'  => (array) $s['exclude_agents'],
			'lib'             => SLIPSTREAM_DIR . 'includes/class-slipstream-serve.php',
		);
	}

	public static function write_config() {
		if ( is_multisite() ) {
			return;
		}
		wp_mkdir_p( dirname( self::config_file() ) );
		$php = "<?php\n// Written by Slipstream. Edit the settings in WordPress, not this file.\ndefined( 'ABSPATH' ) || exit;\nreturn " . var_export( self::config(), true ) . ";\n"; // phpcs:ignore
		$tmp = self::config_file() . '.' . wp_generate_password( 6, false ) . '.tmp';
		if ( false !== @file_put_contents( $tmp, $php ) ) { // phpcs:ignore
			@rename( $tmp, self::config_file() ); // phpcs:ignore -- atomic swap.
		}
		if ( function_exists( 'opcache_invalidate' ) ) {
			@opcache_invalidate( self::config_file(), true ); // phpcs:ignore
		}
	}

	/* ============================================================== drop-in */

	public static function dropin_file() {
		return WP_CONTENT_DIR . '/advanced-cache.php';
	}

	/** ours | missing | foreign */
	public static function dropin_state() {
		$f = self::dropin_file();
		if ( ! is_file( $f ) ) {
			return 'missing';
		}
		return false !== strpos( (string) @file_get_contents( $f, false, null, 0, 600 ), self::MARKER ) ? 'ours' : 'foreign'; // phpcs:ignore
	}

	/** True when cached pages are served before WordPress loads. */
	public static function dropin_active() {
		return 'ours' === self::dropin_state() && defined( 'WP_CACHE' ) && WP_CACHE;
	}

	/** Does the drop-in need (re)installing: removed, or written for another folder or older settings? */
	public static function needs_repair() {
		if ( is_multisite() ) {
			return false;
		}
		$saved = is_file( self::config_file() ) ? include self::config_file() : null;
		return 'missing' === self::dropin_state() || self::config() != $saved; // phpcs:ignore Universal.Operators.StrictComparisons -- key order doesn't matter.
	}

	public static function install() {
		Slipstream_Util::protect_dir( self::dir() );
		if ( is_multisite() ) {
			// One drop-in would apply one site's rules to the whole network. Each site is served from
			// its own settings when the plugin loads instead (see slipstream.php).
			if ( 'ours' === self::dropin_state() ) {
				@unlink( self::dropin_file() ); // phpcs:ignore
				self::set_wp_cache( false );
			}
			@unlink( self::config_file() ); // phpcs:ignore
			return;
		}
		self::write_config();
		if ( 'foreign' === self::dropin_state() ) {
			return; // Another cache plugin owns it; we fall back to serving at plugin load.
		}
		@copy( SLIPSTREAM_DIR . 'dropin/advanced-cache.php', self::dropin_file() ); // phpcs:ignore
		self::set_wp_cache( true );
	}

	public static function uninstall() {
		if ( 'ours' === self::dropin_state() ) {
			@unlink( self::dropin_file() ); // phpcs:ignore
		}
		self::set_wp_cache( false );
		@unlink( self::config_file() ); // phpcs:ignore
		self::purge_all();
	}

	public static function wp_config_file() {
		if ( is_file( ABSPATH . 'wp-config.php' ) ) {
			return ABSPATH . 'wp-config.php';
		}
		$up = dirname( ABSPATH ) . '/wp-config.php';
		return is_file( $up ) && ! is_file( dirname( ABSPATH ) . '/wp-settings.php' ) ? $up : '';
	}

	/**
	 * Add (or remove) "define( 'WP_CACHE', true );" in wp-config.php. Only our own marked line
	 * is ever removed, and the file is replaced atomically.
	 */
	public static function set_wp_cache( $on ) {
		$file = (string) realpath( self::wp_config_file() ); // Follow a symlink instead of replacing it.
		if ( ! $file || ! is_writable( $file ) ) {
			return false;
		}
		$src = (string) file_get_contents( $file );
		if ( '' === $src || preg_match( '/^\s*declare\s*\(/mi', $src ) ) {
			return false; // declare() must stay the first statement.
		}
		$ours = "define( 'WP_CACHE', true ); // Added by Slipstream";
		if ( $on ) {
			if ( preg_match( "/^\s*define\s*\(\s*['\"]WP_CACHE['\"]/mi", $src ) ) {
				return defined( 'WP_CACHE' ) && WP_CACHE; // Someone else set it; leave their line alone.
			}
			$new = preg_replace( '/^<\?php\s*/', "<?php\n" . $ours . "\n", $src, 1, $n );
			if ( ! $n ) {
				return false;
			}
		} else {
			$new = str_replace( $ours . "\n", '', $src );
			if ( $new === $src ) {
				return true;
			}
		}
		// The copy holds the database password: a .php name so it can't be read over the web, private
		// from the first byte, then the same permissions the original had.
		$tmp = dirname( $file ) . '/.wp-config-' . strtolower( wp_generate_password( 16, false ) ) . '.php';
		if ( ! @touch( $tmp ) || ! @chmod( $tmp, 0600 ) || @file_put_contents( $tmp, $new ) !== strlen( $new ) || ! @chmod( $tmp, fileperms( $file ) & 0777 ) || ! @rename( $tmp, $file ) ) { // phpcs:ignore
			@unlink( $tmp ); // phpcs:ignore
			return false;
		}
		if ( function_exists( 'opcache_invalidate' ) ) {
			@opcache_invalidate( $file, true ); // phpcs:ignore
		}
		return true;
	}

	/* =============================================================== store */

	/** Why this page must not be stored, or '' when it may be. */
	public static function skip_reason() {
		if ( true !== ( $r = Slipstream_Serve::cacheable_request( self::config() ) ) ) { // phpcs:ignore
			return $r;
		}
		if ( is_user_logged_in() ) {
			return 'logged-in';
		}
		// Ignored parameters may read the cache but never fill it: themes print the current address in
		// links, so a crafted ?ref=… would otherwise end up on everyone's page.
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? (string) $_SERVER['REQUEST_URI'] : '/'; // phpcs:ignore
		if ( false !== strpos( $uri, '?' ) ) {
			return 'query';
		}
		// The visitor-supplied proxy header says HTTPS but WordPress built the page for HTTP (or the reverse).
		if ( Slipstream_Serve::https() !== is_ssl() ) {
			return 'scheme';
		}
		// Only this site's own address, in its normal lower-case form, gets a copy on disk.
		$home = wp_parse_url( home_url( '/' ) );
		$host = strtolower( (string) $home['host'] ) . ( ! empty( $home['port'] ) ? '_' . (int) $home['port'] : '' );
		if ( Slipstream_Serve::host() !== $host ) {
			return 'host';
		}
		$path = (string) Slipstream_Serve::path_part();
		$base = isset( $home['path'] ) ? $home['path'] : '/';
		if ( preg_match( '/[A-Z]/', 0 === strpos( $path, $base ) ? substr( $path, strlen( $base ) ) : $path ) ) {
			return 'case';
		}
		// A visitor with a PHP session or a "recently viewed" list may be looking at something personal.
		foreach ( array_keys( $_COOKIE ) as $name ) {
			if ( session_name() === (string) $name || 'PHPSESSID' === (string) $name || 0 === strpos( (string) $name, 'woocommerce_recently_viewed' ) ) {
				return 'session';
			}
		}
		// Plain permalinks: content lives behind ?p=… (never cached), and any made-up path shows
		// the home page with status 200. Only the real front page is stored, so bots requesting
		// random URLs can't fill the disk.
		if ( '' === (string) get_option( 'permalink_structure' ) && untrailingslashit( (string) Slipstream_Serve::path_part() ) !== untrailingslashit( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ) ) ) {
			return 'plain-permalinks';
		}
		if ( is_404() ) {
			return '404';
		}
		if ( ( defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE ) || is_preview() || is_search() || is_feed() || is_trackback() || is_robots() || is_embed() || is_customize_preview() ) {
			return 'page-type';
		}
		if ( is_singular() && post_password_required() ) {
			return 'password';
		}
		if ( function_exists( 'is_cart' ) && ( is_cart() || is_checkout() || is_account_page() ) ) {
			return 'shop';
		}
		return '';
	}

	public static function start() {
		if ( self::$buffering || is_admin() ) {
			return;
		}
		$optimize = Slipstream_Optimize::wants();
		$store    = '' === self::skip_reason();
		if ( ! $optimize && ! $store ) {
			return;
		}
		self::$buffering = true;
		ob_start(
			function ( $html ) use ( $optimize, $store ) {
				return Slipstream_Cache::finish( (string) $html, $optimize, $store );
			}
		);
	}

	/** Output-buffer end: optimize the HTML, then store it if this response may be cached. */
	public static function finish( $html, $optimize, $store ) {
		if ( ! self::is_html_page( $html ) ) {
			return $html;
		}
		if ( $optimize ) {
			$html = Slipstream_Optimize::process( $html );
		}
		if ( $store && 200 === http_response_code() && ! self::is_personal() && ! ( defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE ) ) {
			self::write( $html );
		}
		return $html;
	}

	private static function is_html_page( $html ) {
		if ( strlen( $html ) < 255 || false === stripos( $html, '</html>' ) || false === stripos( $html, '<html' ) ) { // Whole pages only, never the end of one.
			return false;
		}
		foreach ( headers_list() as $h ) {
			if ( 0 === stripos( $h, 'content-type:' ) && false === stripos( $h, 'text/html' ) ) {
				return false;
			}
		}
		return true;
	}

	/** A page that sets a cookie, uses a session or asks not to be stored is personal: never store it. */
	private static function is_personal() {
		if ( function_exists( 'session_status' ) && PHP_SESSION_ACTIVE === session_status() ) {
			return true;
		}
		foreach ( headers_list() as $h ) {
			if ( 0 === stripos( $h, 'set-cookie:' ) || preg_match( '/^cache-control:.*\b(no-store|private)\b/i', $h ) ) {
				return true;
			}
		}
		return false;
	}

	private static function write( $html ) {
		$file = Slipstream_Serve::file( self::config() );
		if ( '' === $file ) {
			return;
		}
		$dir = dirname( $file );
		if ( ! wp_mkdir_p( $dir ) ) {
			return;
		}
		$html .= "\n<!-- Cached by Slipstream on " . gmdate( 'Y-m-d H:i:s' ) . ' UTC -->';
		$tmp   = $file . '.' . wp_generate_password( 8, false ) . '.tmp';
		$keep  = array_values( array_filter( headers_list(), array( 'Slipstream_Serve', 'keep_header' ) ) );
		if ( $keep ) {
			@file_put_contents( $file . '.headers.json', wp_json_encode( $keep ), LOCK_EX ); // phpcs:ignore
		} elseif ( is_file( $file . '.headers.json' ) ) {
			@unlink( $file . '.headers.json' ); // phpcs:ignore
		}
		if ( false === @file_put_contents( $tmp, $html ) ) { // phpcs:ignore
			return;
		}
		@rename( $tmp, $file . '.html' ); // phpcs:ignore -- atomic: visitors never see half a file.
		if ( function_exists( 'gzencode' ) ) {
			$gz = gzencode( $html, 6 );
			if ( false !== $gz && false !== @file_put_contents( $tmp, $gz ) ) { // phpcs:ignore
				@rename( $tmp, $file . '.html.gz' ); // phpcs:ignore
			}
		}
		@unlink( $tmp ); // phpcs:ignore
		delete_transient( 'slipstream_stats' );
	}

	/* =============================================================== purge */

	/** Cache folder for a URL on this site ('' for other sites). */
	public static function url_dir( $url ) {
		$p    = wp_parse_url( $url );
		$home = wp_parse_url( home_url() );
		if ( empty( $p['host'] ) || strtolower( $p['host'] ) !== strtolower( $home['host'] ) ) {
			return '';
		}
		$host = strtolower( $p['host'] ) . ( ! empty( $p['port'] ) ? '_' . (int) $p['port'] : '' );
		$path = trim( rawurldecode( isset( $p['path'] ) ? $p['path'] : '/' ), '/' );
		if ( false !== strpos( $path, '..' ) ) {
			return '';
		}
		$path = Slipstream_Serve::safe_path( $path );
		return self::dir() . '/' . $host . ( '' === $path ? '' : '/' . $path );
	}

	/** Remove the cached copies of one URL; with $paged also its /page/N/ pages. */
	public static function purge_url( $url, $paged = false ) {
		$dir = self::url_dir( $url );
		if ( '' === $dir || ! is_dir( $dir ) ) {
			return;
		}
		foreach ( (array) glob( $dir . '/index*' ) as $f ) {
			@unlink( $f ); // phpcs:ignore
		}
		if ( $paged ) {
			Slipstream_Util::rrmdir( $dir . '/page' );
		}
		// The page's own later pages: /post/2/ and /post/comment-page-2/.
		foreach ( (array) glob( $dir . '/*', GLOB_ONLYDIR ) as $sub ) {
			if ( preg_match( '#/(\d{1,4}|comment-page-\d+)$#', $sub, $n ) && ( strlen( $n[1] ) < 4 || ! ctype_digit( $n[1] ) ) ) {
				Slipstream_Util::rrmdir( $sub );
			}
		}
		delete_transient( 'slipstream_stats' );
		do_action( 'slipstream_purged_url', $url );
	}

	public static function purge_all() {
		Slipstream_Util::rrmdir( self::dir(), true );
		Slipstream_Util::protect_dir( self::dir() );
		delete_transient( 'slipstream_stats' );
		do_action( 'slipstream_purged_all' );
	}

	/** Many hooks fire together (a theme switch, a bulk update): clear once, at the end. */
	public static function purge_all_soon() {
		$GLOBALS['slipstream_purge_all'] = true;
	}

	public static function maybe_purge_all() {
		if ( ! empty( $GLOBALS['slipstream_purge_all'] ) ) {
			unset( $GLOBALS['slipstream_purge_all'] );
			self::purge_all();
			if ( Slipstream_Settings::get( 'preload' ) ) {
				Slipstream_Preload::queue();
			}
		}
	}

	/** Everything a post appears on: itself, home, blog page, its archives and feeds. */
	public static function purge_post( $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post || wp_is_post_revision( $post ) || 'nav_menu_item' === $post->post_type ) {
			return;
		}
		$pto = get_post_type_object( $post->post_type );
		if ( ! $pto || ! $pto->public ) {
			return;
		}
		$urls = array( get_permalink( $post ) );
		// While publishing/unpublishing the permalink can be the "?p=" form; also clear the pretty one.
		if ( ! empty( $post->post_name ) ) {
			$clone              = clone $post;
			$clone->post_status = 'publish';
			$clone->post_name   = preg_replace( '/__trashed$/', '', $clone->post_name ); // Renamed just before it is trashed.
			$urls[]             = get_permalink( $clone );
		}
		$paged = array( home_url( '/' ) );
		if ( get_option( 'page_for_posts' ) ) {
			$paged[] = get_permalink( get_option( 'page_for_posts' ) );
		}
		if ( $pto->has_archive ) {
			$paged[] = get_post_type_archive_link( $post->post_type );
		}
		$paged[] = get_author_posts_url( $post->post_author );
		foreach ( get_object_taxonomies( $post->post_type ) as $tax ) {
			$t = get_taxonomy( $tax );
			if ( ! $t || ! $t->public ) {
				continue;
			}
			$ids = wp_get_post_terms( $post->ID, $tax, array( 'fields' => 'ids' ) );
			$ids = is_wp_error( $ids ) ? array() : $ids;
			foreach ( $ids as $term_id ) { // Parent categories list their children's posts too.
				$ids = array_merge( $ids, get_ancestors( (int) $term_id, $tax, 'taxonomy' ) );
			}
			foreach ( array_unique( $ids ) as $term_id ) {
				$link = get_term_link( (int) $term_id, $tax );
				if ( ! is_wp_error( $link ) ) {
					$paged[] = $link;
				}
			}
		}
		$paged[] = get_day_link( (int) get_the_date( 'Y', $post ), (int) get_the_date( 'm', $post ), (int) get_the_date( 'd', $post ) );
		$paged[] = get_month_link( (int) get_the_date( 'Y', $post ), (int) get_the_date( 'm', $post ) );
		$paged[] = get_year_link( (int) get_the_date( 'Y', $post ) );
		foreach ( array_unique( array_filter( $urls ) ) as $u ) {
			self::purge_url( $u );
		}
		foreach ( array_unique( array_filter( $paged ) ) as $u ) {
			self::purge_url( $u, true );
		}
		if ( Slipstream_Settings::get( 'preload' ) ) {
			Slipstream_Preload::queue( array_merge( array( home_url( '/' ) ), $urls ) );
		}
	}

	public static function on_status( $new, $old, $post ) {
		if ( 'publish' === $new || 'publish' === $old ) {
			self::purge_post( $post->ID );
		}
	}

	public static function on_change( $post_id ) {
		if ( 'publish' === get_post_status( $post_id ) && ! ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) ) {
			self::purge_post( $post_id );
		}
	}

	public static function on_shared_content( $post_id, $post = null ) {
		$types = array( 'nav_menu_item', 'wp_block', 'wp_navigation', 'wp_template', 'wp_template_part', 'wp_global_styles', 'custom_css', 'blocks', 'elementor_library', 'et_pb_layout', 'et_template', 'bricks_template', 'fl-builder-template', 'ct_template' );
		if ( $post && in_array( $post->post_type, $types, true ) && 'auto-draft' !== $post->post_status ) {
			self::purge_all_soon();
		}
	}

	/** Settings that change what visitors see on more than one page. */
	public static function on_option( $name ) {
		$name = (string) $name;
		if ( 0 === strpos( $name, 'widget_' ) || 0 === strpos( $name, 'theme_mods_' ) || in_array( $name, array( 'sidebars_widgets', 'permalink_structure', 'category_base', 'tag_base', 'home', 'siteurl', 'blogname', 'blogdescription', 'blog_public', 'show_on_front', 'page_on_front', 'page_for_posts', 'posts_per_page', 'sticky_posts', 'date_format', 'time_format', 'timezone_string', 'gmt_offset', 'WPLANG', 'site_icon', 'site_logo', 'woocommerce_coming_soon', 'compass_settings', 'compass_redirect_map' ), true ) ) {
			self::purge_all_soon();
		}
	}

	public static function on_term( $term_id, $tt_id, $taxonomy ) {
		if ( is_taxonomy_viewable( $taxonomy ) ) {
			self::purge_all_soon(); // Its name appears on every post, menu and archive that uses it.
		}
	}

	public static function on_comment( $comment_id, $approved ) {
		if ( 1 === (int) $approved ) {
			self::on_comment_status( $comment_id );
		}
	}

	public static function on_comment_status( $comment_id ) {
		$c = get_comment( $comment_id );
		if ( $c && $c->comment_post_ID ) {
			self::purge_url( get_permalink( $c->comment_post_ID ) );
		}
	}

	public static function on_comment_deleted( $comment_id, $comment = null ) {
		if ( $comment && '1' === (string) $comment->comment_approved && $comment->comment_post_ID ) {
			self::purge_url( get_permalink( $comment->comment_post_ID ) );
		}
	}

	public static function on_product( $product ) {
		$id = is_object( $product ) && method_exists( $product, 'get_id' ) ? $product->get_id() : (int) $product;
		if ( is_object( $product ) && method_exists( $product, 'get_parent_id' ) && $product->get_parent_id() ) {
			$id = $product->get_parent_id();
		} elseif ( 'product_variation' === get_post_type( $id ) ) {
			$id = (int) wp_get_post_parent_id( $id );
		}
		self::purge_post( $id );
	}

	/** Hourly: drop pages older than the lifespan (they would be rebuilt anyway). */
	public static function cleanup_expired() {
		$life = (int) Slipstream_Settings::get( 'lifespan_hours' ) * HOUR_IN_SECONDS;
		if ( ! $life || ! is_dir( self::dir() ) ) {
			return;
		}
		$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( self::dir(), FilesystemIterator::SKIP_DOTS ) );
		foreach ( $it as $f ) {
			if ( $f->isFile() && 0 === strpos( $f->getFilename(), 'index' ) && $f->getMTime() < time() - $life ) {
				@unlink( $f->getPathname() ); // phpcs:ignore
			}
		}
		delete_transient( 'slipstream_stats' );
	}

	/** [pages, bytes] — cached for a minute. */
	public static function stats() {
		$s = get_transient( 'slipstream_stats' );
		if ( is_array( $s ) ) {
			return $s;
		}
		$pages = 0;
		$bytes = 0;
		if ( is_dir( self::dir() ) ) {
			$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( self::dir(), FilesystemIterator::SKIP_DOTS ) );
			foreach ( $it as $f ) {
				if ( ! $f->isFile() ) {
					continue;
				}
				if ( '.html' === substr( $f->getFilename(), -5 ) ) {
					$pages++;
				}
				$bytes += $f->getSize();
			}
		}
		$s = array( $pages, $bytes );
		set_transient( 'slipstream_stats', $s, MINUTE_IN_SECONDS );
		return $s;
	}
}
