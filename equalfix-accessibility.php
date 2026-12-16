<?php
/**
 * Plugin Name:       EqualFix – AI Accessibility Auto-Fixer
 * Plugin URI:        https://equalfix.com
 * Description:       Helps improve your site's accessibility by detecting specific issues and applying safe, reversible fixes to the rendered HTML. Includes a full site audit, the free fix set, and per-fix-type preview and toggle controls.
 * Version:           1.25.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            EqualFix
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       equalfix
 * Domain Path:       /languages
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 2 of the License, or
 * (at your option) any later version.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'EQUALFIX_VERSION', '1.25.0' );
define( 'EQUALFIX_FILE', __FILE__ );
define( 'EQUALFIX_DIR', plugin_dir_path( __FILE__ ) );

// Bundled HTML5 parser (Masterminds/html5-php, namespace-prefixed via
// Strauss as EqualFix\Vendor\Masterminds — see vendor/). Loaded once,
// guarded: if another copy is somehow already registered, ours stands
// down instead of colliding.
if ( ! class_exists( 'EqualFix\\Vendor\\Masterminds\\HTML5', false ) && file_exists( EQUALFIX_DIR . 'vendor/masterminds-prefixed/autoload.php' ) ) {
	require_once EQUALFIX_DIR . 'vendor/masterminds-prefixed/autoload.php';
}
require_once EQUALFIX_DIR . 'includes/class-equalfix-parser.php';
require_once EQUALFIX_DIR . 'includes/class-equalfix-guard.php';
require_once EQUALFIX_DIR . 'includes/class-equalfix-fixer.php';
require_once EQUALFIX_DIR . 'includes/class-equalfix-audit.php';
require_once EQUALFIX_DIR . 'includes/class-equalfix-crawler.php';
require_once EQUALFIX_DIR . 'includes/class-equalfix-cache.php';
require_once EQUALFIX_DIR . 'includes/class-equalfix-settings.php';
require_once EQUALFIX_DIR . 'includes/class-equalfix-pro-installer.php';
require_once EQUALFIX_DIR . 'includes/class-equalfix-statement.php';
require_once EQUALFIX_DIR . 'includes/class-equalfix-pdf.php';
require_once EQUALFIX_DIR . 'includes/class-equalfix-report.php';

/**
 * Main plugin class.
 */
class EqualFix_Accessibility {

	/**
	 * Single instance.
	 *
	 * @var EqualFix_Accessibility|null
	 */
	private static $instance = null;

	/**
	 * Get the instance.
	 *
	 * @return EqualFix_Accessibility
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor. Private — use instance().
	 */
	private function __construct() {
		$settings = new EqualFix_Settings();
		$settings->hooks();

		add_action( 'template_redirect', array( $this, 'maybe_start_buffer' ), 0 );
		add_action( 'init', array( $this, 'load_textdomain' ) );
		add_action( 'init', array( $this, 'maybe_upgrade' ) );

		// The accessibility statement's draft page renders its
		// generated snapshot through this shortcode (next batch).
		add_shortcode( 'equalfix_statement', array( 'EqualFix_Statement', 'render_shortcode' ) );

		// 1.0 fix-delivery tiers 1–2 (WP3): fixes that a native hook
		// or a content filter can deliver never wait for the page
		// buffer. The buffer (tier 3) remains only for what hooks
		// cannot reach, and splices instead of re-serializing.
		add_filter( 'language_attributes', array( $this, 'filter_language_attributes' ) );
		add_filter( 'get_search_form', array( $this, 'filter_search_form' ) );
		add_filter( 'the_content', array( $this, 'filter_content' ), 20 );
		// Waves 3+4 page titles: an owner-approved title fills
		// in ONLY when the page's served title is empty,
		// through the document_title_parts filter — the one
		// point where the real title parts are visible, so a
		// real title (the owner's or an SEO plugin's) can be
		// told apart from no title at all. (pre_get_document_
		// title was tried first and REJECTED by the wp56
		// journey over real HTTP: core passes '' into it by
		// design and builds the title from parts afterwards,
		// so filling there stomps every real title.)
		add_filter( 'document_title_parts', array( $this, 'filter_document_title_parts' ), 100 );

		// The output cache keys fixed HTML by URL + settings only, so a
		// content edit changes nothing about the key: without these
		// hooks, visitors would be served pre-edit fixed HTML until
		// the entry expires. Clear the plugin's OWN cache whenever
		// content that can appear on a page changes.
		add_action( 'save_post', array( $this, 'on_save_post' ), 10, 2 );
		foreach ( array( 'deleted_post', 'transition_post_status', 'wp_update_nav_menu', 'edited_term', 'delete_term' ) as $content_hook ) {
			add_action( $content_hook, array( $this, 'invalidate_output_cache' ) );
		}
		// Everything else that changes what a page renders: widgets,
		// theme switches, the Customizer, and comments.
		foreach ( array( 'switch_theme', 'customize_save_after', 'comment_post', 'edit_comment', 'deleted_comment', 'transition_comment_status' ) as $render_hook ) {
			add_action( $render_hook, array( $this, 'invalidate_output_cache' ) );
		}
		add_filter(
			'widget_update_callback',
			function ( $instance ) {
				$this->invalidate_output_cache();
				return $instance;
			}
		);
	}

	/**
	 * save_post handler: skip revisions and autosaves, clear otherwise.
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $post    Post object.
	 */
	public function on_save_post( $post_id, $post ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
		if ( wp_is_post_revision( $post_id ) || ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) ) {
			return;
		}
		$this->invalidate_output_cache();
	}

	/**
	 * Clear the plugin's own output cache (never third-party caches).
	 */
	public function invalidate_output_cache() {
		$cache = new EqualFix_Cache();
		$cache->clear_own_cache();
	}

	/**
	 * Load translations.
	 */
	public function load_textdomain() {
		load_plugin_textdomain( 'equalfix', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );
	}

	/**
	 * Whether fix delivery is on for this request context. Shared
	 * by the tier filters: master switch on, front-end only, and
	 * never for the audit's own requests (the audit measures the
	 * site's original HTML).
	 *
	 * @return bool
	 */
	private function fixes_active() {
		$settings = EqualFix_Settings::get();
		if ( empty( $settings['enabled'] ) ) {
			return false;
		}
		// Never inside a page builder (1.25.0, builder
		// guard): one helper, consulted here so EVERY fix
		// path inherits it — the tier filters above and
		// filter_content() included. Before this build the
		// buffered path's gate (should_buffer()) carried a
		// partial builder test while this gate carried
		// none, so a builder render flowing through
		// the_content was fixed in exactly the contexts the
		// buffer path refused to touch (reproduced on the
		// scale rig against the shipped code: for the
		// elementor-preview, et_fb, fl_builder and
		// vc_action parameters should_buffer() refused
		// while filter_content() still mutated).
		if ( $this->is_builder_context() ) {
			return false;
		}
		if ( isset( $_SERVER['HTTP_USER_AGENT'] ) && false !== strpos( $_SERVER['HTTP_USER_AGENT'], 'EqualFix-Accessibility-Audit' ) ) {
			return false;
		}
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() ) {
			return false;
		}
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return false;
		}
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return false;
		}
		return true;
	}

	/**
	 * Whether this request is a page-builder editing or
	 * preview context (1.25.0, builder guard). The signals
	 * are the builders' own: the request parameters their
	 * front-end editors and preview iframes carry
	 * (Elementor, Beaver Builder, WPBakery, Divi's Visual
	 * Builder, Oxygen, Bricks), Elementor's editor/preview
	 * mode objects, and Beaver Builder's own active test.
	 * Deliberately NOT gated on a capability: fixes are
	 * per-response, so a visitor who appends a builder
	 * parameter only ever receives unmodified output for
	 * their own response — there is nothing to protect by
	 * asking who they are. Divi's ET_BUILDER constant is
	 * deliberately not a signal: the Divi Builder plugin
	 * defines it on every request it is active, builder or
	 * not, so testing it would stand fixes down across
	 * whole Divi sites; the Visual Builder's own requests
	 * carry et_fb, which is tested.
	 *
	 * @return bool
	 */
	private function is_builder_context() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only builder detection; nothing is processed from these parameters.
		foreach ( array( 'elementor-preview', 'fl_builder', 'vc_action', 'vc_editable', 'et_fb', 'ct_builder', 'bricks' ) as $param ) {
			if ( isset( $_GET[ $param ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- see above.
				return true;
			}
		}
		if ( class_exists( '\Elementor\Plugin' ) && isset( \Elementor\Plugin::$instance ) && is_object( \Elementor\Plugin::$instance ) ) {
			$elementor = \Elementor\Plugin::$instance;
			if ( isset( $elementor->editor ) && is_object( $elementor->editor ) && method_exists( $elementor->editor, 'is_edit_mode' ) && $elementor->editor->is_edit_mode() ) {
				return true;
			}
			if ( isset( $elementor->preview ) && is_object( $elementor->preview ) && method_exists( $elementor->preview, 'is_preview_mode' ) && $elementor->preview->is_preview_mode() ) {
				return true;
			}
		}
		if ( class_exists( 'FLBuilderModel' ) && FLBuilderModel::is_builder_active() ) {
			return true;
		}
		return false;
	}

	/**
	 * Tier 1: guarantee a lang attribute when the theme asks
	 * WordPress for the <html> attributes. (A theme that hardcodes
	 * its <html> tag is covered by the tier-3 splice instead.)
	 *
	 * @param string $output Attributes string.
	 * @return string
	 */
	public function filter_language_attributes( $output ) {
		$settings = EqualFix_Settings::get();
		if ( ! $this->fixes_active() || empty( $settings['fix_lang'] ) ) {
			return $output;
		}
		if ( 1 === preg_match( '/(^|\s)lang=("[^"]*"|\'[^\']*\')/i', (string) $output, $m ) ) {
			// A lang attribute is present. A well-formed value
			// (the audit's BCP47 shape test) is never touched;
			// a malformed or empty one is replaced with the
			// site language (Fix-First Wave 2, 2026-11-07 —
			// the invalid-language finding rides this path).
			$value = trim( trim( $m[2], "\"'" ) );
			if ( '' !== $value && 1 === preg_match( '/^[a-zA-Z]{2,3}(-[a-zA-Z0-9]{2,8})*$/', $value ) ) {
				return $output;
			}
			return preg_replace( '/(^|\s)lang=("[^"]*"|\'[^\']*\')/i', '$1lang="' . esc_attr( get_bloginfo( 'language' ) ) . '"', (string) $output, 1 );
		}
		if ( false !== stripos( (string) $output, 'lang=' ) ) {
			return $output;
		}
		return $output . ' lang="' . esc_attr( get_bloginfo( 'language' ) ) . '"';
	}

	/**
	 * Waves 3+4 page titles, parts filter: when the assembled
	 * parts amount to no title at all (some themes/SEO setups
	 * build the title from parts and can leave every part
	 * empty), the approved title becomes the title part. Any
	 * non-empty part — site name, a real page title — means
	 * the page HAS a title and nothing is touched.
	 *
	 * @param array $parts Title parts.
	 * @return array
	 */
	public function filter_document_title_parts( $parts ) {
		if ( ! is_array( $parts ) || ! $this->fixes_active() ) {
			return $parts;
		}
		if ( '' !== trim( implode( ' ', array_map( 'strval', $parts ) ) ) ) {
			return $parts;
		}
		$ruled = EqualFix_Settings::pagetitle_title_for_current_page();
		if ( '' !== $ruled ) {
			$parts['title'] = $ruled;
		}
		return $parts;
	}

	/**
	 * Tier 1: give the core search form's input an associated
	 * screen-reader label when the form has none. A string-level
	 * insertion into the form fragment, gated by strict canaries:
	 * exactly one search input with an id, and no existing label.
	 *
	 * @param string $form Search form HTML.
	 * @return string
	 */
	public function filter_search_form( $form ) {
		$settings = EqualFix_Settings::get();
		if ( ! $this->fixes_active() || empty( $settings['fix_label_assoc'] ) ) {
			return $form;
		}
		if ( false !== stripos( $form, '<label' ) ) {
			return $form;
		}
		if ( ! preg_match( '/<input\b[^>]*\bname="s"[^>]*>/i', $form, $m ) ) {
			return $form;
		}
		if ( ! preg_match( '/\bid="([^"]+)"/', $m[0], $id ) ) {
			return $form;
		}
		$label = '<label class="screen-reader-text" for="' . esc_attr( $id[1] ) . '">' . esc_html__( 'Search', 'equalfix' ) . '</label>';
		$pos   = strpos( $form, $m[0] );
		if ( false === $pos ) {
			return $form;
		}
		return substr_replace( $form, $label, $pos, 0 );
	}

	/**
	 * Tier 2: fix images, icon links and form fields inside post
	 * content. The mutated surface is the content fragment only;
	 * page-level fixes (lang, skip link) are disabled on the
	 * content fixer instance by construction.
	 *
	 * @param string $content Post content.
	 * @return string
	 */
	public function filter_content( $content ) {
		if ( ! is_string( $content ) || '' === $content ) {
			return $content;
		}
		if ( ! $this->fixes_active() || is_feed() ) {
			return $content;
		}
		$settings = EqualFix_Settings::get();
		$manual   = EqualFix_Settings::manual_rules_for_fixer();
		// Cheap bail: nothing fixable present. Attribute rules
		// (Fix-First) can target ANY element — a low-contrast
		// paragraph, an empty heading — so while any exist the
		// tag sniff does not get to skip the fragment.
		if ( empty( $manual['manual_attr_rules'] ) && empty( $manual['manual_insert_rules'] ) && ! preg_match( '/<(img|a|input|select|textarea|button|video|audio)\b/i', $content ) ) {
			return $content;
		}
		if ( empty( $settings['fix_alt'] ) && empty( $settings['fix_aria_label'] ) && empty( $settings['fix_label_assoc'] )
			&& empty( $manual['manual_alt_rules'] ) && empty( $manual['manual_name_rules'] ) && empty( $manual['manual_label_rules'] ) && empty( $manual['manual_title_rules'] ) && empty( $manual['manual_attr_rules'] ) && empty( $manual['manual_insert_rules'] ) ) {
			return $content;
		}
		$fixer = new EqualFix_Fixer(
			array_merge(
				array(
					'fix_lang'           => false,
					'fix_alt'            => (bool) $settings['fix_alt'],
					'fix_aria_label'     => (bool) $settings['fix_aria_label'],
					'fix_label_assoc'    => (bool) $settings['fix_label_assoc'],
					'fix_skip_link'      => false,
					'excluded_selectors' => preg_split( '/\r\n|\r|\n/', $settings['excluded_selectors'] ),
					'locale'             => get_bloginfo( 'language' ),
					'skip_link_text'     => __( 'Skip to content', 'equalfix' ),
					// Content fragments render on the current page;
					// page-scoped owner-written rules match it.
					'page_url'           => get_permalink() ? get_permalink() : home_url( '/' ),
				),
				EqualFix_Settings::manual_rules_for_fixer()
			)
		);
		return $fixer->fix_fragment_dom( $content );
	}

	/**
	 * Stamp the data version. 1.0 needs no option migrations —
	 * settings merge over defaults by design and stored audit
	 * results kept their shape — but the stamp gives future
	 * upgrades a reliable foothold (WP6).
	 */
	public function maybe_upgrade() {
		// One-time 1.7.1 default: automatic updates on for this
		// plugin (self-guarded by its own flag; runs here so sites
		// updating to 1.7.1 get it without needing a reactivation).
		EqualFix_Settings::maybe_default_auto_updates();
		if ( get_option( 'equalfix_db_version' ) !== EQUALFIX_VERSION ) {
			update_option( 'equalfix_db_version', EQUALFIX_VERSION );
			// IA batch: record when THIS version first ran, so the
			// Overview can tell whether the stored audit predates
			// the current build ("run a fresh scan" provenance).
			update_option( 'equalfix_version_seen_at', array( 'version' => EQUALFIX_VERSION, 'time' => time() ) );
		}
	}

	/**
	 * Decide whether to buffer this response, and start buffering.
	 */
	public function maybe_start_buffer() {
		if ( ! $this->should_buffer() ) {
			return;
		}
		ob_start( array( $this, 'filter_output' ) );
	}

	/**
	 * Whether the current request should be buffered and fixed.
	 *
	 * @return bool
	 */
	private function should_buffer() {
				// Never buffer the plugin's own audit crawler: the audit must
		// measure the site's original HTML, not the fixer's output.
		// Without this, an audit run while fixes are enabled (the
		// default) reports almost no fixable findings, because the
		// crawl sees pages the fixer has already repaired.
		if ( isset( $_SERVER['HTTP_USER_AGENT'] ) && false !== strpos( $_SERVER['HTTP_USER_AGENT'], 'EqualFix-Accessibility-Audit' ) ) {
			return false;
		}
		// Never in admin, AJAX, REST, cron, CLI, feeds, or embeds.
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() ) {
			return false;
		}
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return false;
		}
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return false;
		}
		if ( is_feed() || is_robots() || is_trackback() ) {
			return false;
		}
		// Never buffer non-idempotent requests: a frontend POST (newsletter
		// signup, contact form handler, search-via-POST) that renders HTML
		// would otherwise get its response cached under the page URL and
		// served to the next visitor's GET.
		if ( isset( $_SERVER['REQUEST_METHOD'] ) && ! in_array( $_SERVER['REQUEST_METHOD'], array( 'GET', 'HEAD' ), true ) ) {
			return false;
		}
		// Never break page-builder editing sessions (1.25.0,
		// builder guard): the same helper fixes_active()
		// consults, so this gate and the the_content path
		// refuse in exactly the same contexts. The builder
		// parameter check used to sit behind an edit_posts
		// capability gate; the helper drops it, because its
		// signals are the builders' own and fixes are
		// per-response (see is_builder_context()).
		if ( $this->is_builder_context() ) {
			return false;
		}
		// Never break customizer / post preview sessions for editors.
		if ( current_user_can( 'edit_posts' ) ) {
			if ( is_preview() || is_customize_preview() ) {
				return false;
			}
		}
		// Respect page exclusions.
		$settings = EqualFix_Settings::get();
		if ( $this->is_url_excluded( $settings ) ) {
			return false;
		}
		if ( $this->is_template_excluded( $settings ) ) {
			return false;
		}
		return true;
	}

	/**
	 * Check URL-path exclusions.
	 *
	 * @param array $settings Settings.
	 * @return bool
	 */
	private function is_url_excluded( $settings ) {
		if ( '' === trim( $settings['excluded_urls'] ) ) {
			return false;
		}
		$uri  = $this->current_path();
		$path = (string) wp_parse_url( $uri, PHP_URL_PATH );
		$path = '/' . ltrim( '' === $path ? '/' : $path, '/' );
		foreach ( preg_split( '/\r\n|\r|\n/', $settings['excluded_urls'] ) as $pattern ) {
			$pattern = trim( $pattern );
			if ( '' === $pattern ) {
				continue;
			}
			// A pattern containing a query string (plain-permalink
			// sites: /?page_id=5) prefix-matches the full URI at a
			// parameter boundary.
			if ( false !== strpos( $pattern, '?' ) ) {
				if ( 0 === stripos( $uri, $pattern ) ) {
					$rest = substr( $uri, strlen( $pattern ) );
					if ( '' === $rest || '&' === $rest[0] ) {
						return true;
					}
				}
				continue;
			}
			// Path patterns match the START of the path: /checkout
			// covers /checkout/ and /checkout/pay/ but NOT
			// /checkout-info/ (the old substring test did).
			$core = rtrim( '/' . ltrim( $pattern, '/' ), '/' );
			if ( '' === $core ) {
				if ( '/' === $path ) {
					return true;
				}
				continue;
			}
			if ( $path === $core || 0 === strpos( $path, $core . '/' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Current request path and query (for exclusions), e.g. '/?page_id=5'.
	 *
	 * @return string
	 */
	private function current_path() {
		$request_uri = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '/';
		return $request_uri ? $request_uri : '/';
	}

	/**
	 * Current request URL (for the output cache key).
	 *
	 * @return string
	 */
	private function current_url() {
		$request_uri = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '/';
		// REQUEST_URI already contains the full path — on a
		// subdirectory install it includes the subdirectory, so
		// home_url() (which prepends the home path) would double it
		// and split the cache keyspace. Build from the home host
		// plus the request path as-is. Used only as a cache key.
		$home = wp_parse_url( home_url(), PHP_URL_HOST );
		$port = wp_parse_url( home_url(), PHP_URL_PORT );
		$host = $home ? $home . ( $port ? ':' . $port : '' ) : ( isset( $_SERVER['HTTP_HOST'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) ) : 'localhost' );
		return ( is_ssl() ? 'https://' : 'http://' ) . $host . $request_uri;
	}

	/**
	 * Check template exclusions.
	 *
	 * @param array $settings Settings.
	 * @return bool
	 */
	private function is_template_excluded( $settings ) {
		if ( '' === trim( $settings['excluded_templates'] ) ) {
			return false;
		}
		$template = get_page_template_slug();
		if ( ! $template ) {
			return false;
		}
		$excluded = array_map( 'trim', explode( ',', $settings['excluded_templates'] ) );
		return in_array( basename( $template ), $excluded, true );
	}

	/**
	 * Output-buffer callback: apply fixes to the full HTML response.
	 *
	 * @param string $buffer Buffered output.
	 * @return string Fixed (or original) HTML.
	 */
	public function filter_output( $buffer ) {
		if ( ! is_string( $buffer ) ) {
			return $buffer;
		}
		$settings = EqualFix_Settings::get();
		if ( ! $settings['enabled'] ) {
			return $buffer;
		}

		// Own output cache: visitors only, never carts/checkouts/accounts.
		$use_cache = $settings['output_cache'] && ! is_user_logged_in() && ! defined( 'DONOTCACHEPAGE' );
		if ( $use_cache && function_exists( 'is_cart' ) && ( is_cart() || is_checkout() || is_account_page() ) ) {
			$use_cache = false;
		}
		// WooCommerce session visitors: a page rendered for a guest
		// with a live cart session can carry session-specific markup
		// (mini-cart contents). Serving that render to the next
		// guest from the shared output cache would leak it across
		// visitors, so any WooCommerce session/cart cookie stands
		// the cache down entirely (read and write) for the request.
		if ( $use_cache && ! empty( $_COOKIE ) ) {
			foreach ( array_keys( $_COOKIE ) as $cookie ) {
				if ( 0 === strpos( $cookie, 'wp_woocommerce_session_' ) || 'woocommerce_cart_hash' === $cookie || 'woocommerce_items_in_cart' === $cookie ) {
					$use_cache = false;
					break;
				}
			}
		}
		$cache_key = '';
		if ( $use_cache ) {
			$hash      = md5( wp_json_encode( $settings ) );
			$cache_key = EqualFix_Cache::cache_key( $this->current_url(), $hash );
			$cached    = get_transient( $cache_key );
			if ( false !== $cached ) {
				return $cached;
			}
		}

		$fixer = new EqualFix_Fixer(
			array_merge(
				array(
					'fix_lang'           => (bool) $settings['fix_lang'],
					'fix_alt'            => (bool) $settings['fix_alt'],
					'fix_aria_label'     => (bool) $settings['fix_aria_label'],
					'fix_label_assoc'    => (bool) $settings['fix_label_assoc'],
					'fix_skip_link'      => (bool) $settings['fix_skip_link'],
					'excluded_selectors' => preg_split( '/\r\n|\r|\n/', $settings['excluded_selectors'] ),
					'locale'             => get_bloginfo( 'language' ),
					'skip_link_text'     => __( 'Skip to content', 'equalfix' ),
					'page_url'           => $this->current_url(),
				),
				EqualFix_Settings::manual_rules_for_fixer()
			)
		);
		$fixed = $fixer->fix( $buffer );

		if ( $use_cache && ! $fixer->did_bail() && '' !== $cache_key ) {
			set_transient( $cache_key, $fixed, HOUR_IN_SECONDS );
			EqualFix_Cache::register_key( $cache_key );
		}

		return $fixed;
	}
}

EqualFix_Accessibility::instance();

register_activation_hook( __FILE__, array( 'EqualFix_Settings', 'activate' ) );
