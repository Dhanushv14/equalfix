<?php
/**
 * EqualFix Accessibility — Page Discovery
 *
 * Discovers pages for the local audit from the sitemap, falling back to the
 * homepage, navigation menus, and recent content. Fetches rendered HTML with
 * wp_remote_get. Nothing here modifies the site.
 *
 * @package EqualFix_Accessibility
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class EqualFix_Crawler {

	/**
	 * Maximum pages per audit run.
	 */
	const MAX_PAGES = 25;

	/**
	 * How far below a root sitemap document discovery will
	 * descend into nested sitemap files (an index listing an
	 * index listing an index listing pages is depth 3).
	 */
	const MAX_SITEMAP_DEPTH = 3;

	/**
	 * Resumable discovery (1.22.0): the walk stops once this
	 * many page URLs have survived the discovery filters —
	 * twice the page cap, as margin; the audited set is fully
	 * determined by the first MAX_PAGES survivors in walk
	 * order, so stopping here yields the identical set an
	 * unbounded walk would.
	 */
	const MAX_DISCOVERY_SURVIVORS = 50;

	/**
	 * Resumable discovery (1.22.0): backstop on the total
	 * number of sitemap document fetches in one discovery,
	 * retries included. The step budget is the normal bound;
	 * this only caps a tree of pure index documents.
	 */
	const MAX_DISCOVERY_DOCS = 20;

	/**
	 * Why the most recent fetch() failed ('' when it succeeded).
	 *
	 * @var string
	 */
	private $last_error = '';

	/**
	 * How the most recent fetch() obtained its page: 'http' for a
	 * normal HTTP fetch, 'render' for an internal render, '' when
	 * the fetch failed.
	 *
	 * @var string
	 */
	private $last_mode = '';

	/**
	 * Why the most recent fetch() failed, as a machine-readable
	 * kind: 'deferred' when the page could not be fetched over
	 * HTTP and its internal render was postponed because this
	 * request already rendered a page (the caller can retry it in
	 * a later request — it is NOT a failure), 'failed' when both
	 * routes were tried and neither produced the page, '' when the
	 * fetch succeeded.
	 *
	 * @var string
	 */
	private $last_failure = '';

	/**
	 * The guard's reason slug for the most recent fetch()
	 * failure when that failure was a guard rejection (one
	 * of the guard's own reasons: 'too_small', 'no_body',
	 * 'admin_document', 'login_wall', 'error_document',
	 * 'marker_missing'). Empty for every other outcome.
	 * Kept alongside the verdict's message so the audit can
	 * store a short machine-readable trace of why a page
	 * failed (ET-040) instead of discarding it.
	 *
	 * @var string
	 */
	private $last_guard_reason = '';

	/**
	 * Whether this request has already rendered a page internally.
	 * Theme template parts (header, footer) load with
	 * require_once, so one PHP process can faithfully render
	 * exactly one page; a second render would silently lose them.
	 * The guard makes that limit explicit instead of subtle.
	 *
	 * @var bool
	 */
	private static $render_used = false;

	/**
	 * Whether a render is executing right now. If page code ends
	 * the request mid-render (an exit no try/catch can intercept),
	 * a shutdown handler can use this to tell a render death from
	 * a normal request end and finish the bookkeeping.
	 *
	 * @var bool
	 */
	private static $render_in_progress = false;

	/**
	 * Whether an internal render is executing at this moment.
	 *
	 * @return bool
	 */
	public static function render_in_progress() {
		return self::$render_in_progress;
	}

	/**
	 * The failure recorded by the most recent fetch() call: a
	 * transport error message or an HTTP status line. Empty when
	 * the last fetch succeeded. The audit stores the first failure
	 * of a run so the results screen can say exactly what went
	 * wrong instead of guessing.
	 *
	 * @return string
	 */
	public function last_error() {
		return $this->last_error;
	}

	/**
	 * Discover page URLs to audit.
	 *
	 * @return array List of URLs.
	 */
	public function discover_urls() {
		$urls = $this->from_sitemap();
		if ( empty( $urls ) ) {
			$urls = $this->from_menus_and_content();
		}
		return $this->finalize_url_list( $urls );
	}

	/**
	 * The closing passes every discovery route's list goes
	 * through: trailing-slash dedupe, the homepage forced
	 * first, and the slice to the page cap. Extracted from
	 * discover_urls() unchanged, so the resumable walk's
	 * output passes through exactly the same shaping.
	 *
	 * @param array $urls Discovered URLs.
	 * @return array Final audit queue.
	 */
	private function finalize_url_list( $urls ) {
		// One page can be discovered under two spellings (with
		// and without the trailing slash — sitemaps do both).
		// The monitor diff already treats those as the same
		// page; discovery does too, or the audit reads the home
		// page twice and spends two of its slots on one page
		// (round 3 S3-6).
		$seen   = array();
		$unique = array();
		foreach ( $urls as $u ) {
			$k = untrailingslashit( $u );
			if ( isset( $seen[ $k ] ) ) {
				continue;
			}
			$seen[ $k ] = true;
			$unique[]   = $u;
		}
		$urls = $unique;
		// The homepage is the page that matters most: never let
		// archive ordering push it out of the audit set — and if
		// discovery did not surface it at all (a sitemap that omits
		// it), add it explicitly (WP7 Lovable-review find).
		$home  = home_url( '/' );
		$found = false;
		foreach ( $urls as $i => $u ) {
			if ( $u === $home || untrailingslashit( $u ) === untrailingslashit( $home ) ) {
				unset( $urls[ $i ] );
				array_unshift( $urls, $u );
				$found = true;
				break;
			}
		}
		if ( ! $found ) {
			array_unshift( $urls, $home );
		}
		return array_slice( $urls, 0, self::MAX_PAGES );
	}

	/**
	 * Resumable discovery (1.22.0): the initial walk state.
	 * The record is plain data — it rides the audit's stored
	 * step state between requests, so a discovery cut by a
	 * hosting limit resumes where it stopped instead of
	 * restarting. Fields:
	 * - root: which root document is current (0 =
	 *   wp-sitemap.xml, 1 = sitemap.xml).
	 * - stack: pending sitemap documents, last entry next;
	 *   each entry is { url, depth, attempts, deferred }.
	 * - visited: sitemap documents already queued or read.
	 * - survivors: page URLs that passed the discovery
	 *   filters, in walk order.
	 * - seen: trailing-slash dedupe keys of the survivors.
	 * - raw: page locs seen under the current root, before
	 *   filtering (the root-end test from_sitemap() uses).
	 * - docs: document fetches so far, retries included.
	 * - missed: documents that could not be read (failed
	 *   twice, or failed once and never retried because the
	 *   walk ended first).
	 * - any_failure: whether any document fetch has failed.
	 *
	 * @return array
	 */
	public function discovery_start() {
		$root = home_url( '/wp-sitemap.xml' );
		return array(
			'root'        => 0,
			'stack'       => array(
				array(
					'url'      => $root,
					'depth'    => 0,
					'attempts' => 0,
					'deferred' => false,
				),
			),
			'visited'     => array( $root => true ),
			'survivors'   => array(),
			'seen'        => array(),
			'raw'         => 0,
			'docs'        => 0,
			'missed'      => array(),
			'any_failure' => false,
		);
	}

	/**
	 * Advance the resumable sitemap walk within one step's
	 * time budget. The budget bounds the decision to START
	 * another document fetch; the first fetch of a step
	 * always runs, so every step makes progress. The walk
	 * stops early once MAX_DISCOVERY_SURVIVORS URLs have
	 * survived the filters, and a backstop caps the total
	 * fetches at MAX_DISCOVERY_DOCS.
	 *
	 * A document whose fetch fails is not dropped: it is
	 * re-queued once, deferred, and retried in a LATER step
	 * (the documents that cross the 15 second timeout are
	 * cold generations; a later request reads them under a
	 * warmer cache). A second failure records the document
	 * in 'missed' and the walk moves on — the source never
	 * swaps mid-walk.
	 *
	 * @param array         $disc       Walk state, by ref.
	 * @param float         $deadline   Microtime after which no new fetch starts.
	 * @param callable|null $on_progress Called after each fetch; returning
	 *                                  false aborts the step (the caller
	 *                                  detected a supersede).
	 * @return string 'done' (walk complete), 'more' (budget spent or only
	 *                deferred retries remain — continue in a later step),
	 *                or 'aborted'.
	 */
	public function discovery_step( &$disc, $deadline, $on_progress = null ) {
		// A later step retries what an earlier step deferred:
		// the deferral lasts only for the step that saw the
		// failure.
		foreach ( $disc['stack'] as $i => $entry ) {
			$disc['stack'][ $i ]['deferred'] = false;
		}
		$fetched = 0;
		while ( true ) {
			if ( count( $disc['survivors'] ) >= self::MAX_DISCOVERY_SURVIVORS ) {
				$this->discovery_note_unread( $disc );
				return 'done';
			}
			// The topmost fetchable (not deferred) entry.
			$idx = null;
			for ( $i = count( $disc['stack'] ) - 1; $i >= 0; $i-- ) {
				if ( empty( $disc['stack'][ $i ]['deferred'] ) ) {
					$idx = $i;
					break;
				}
			}
			if ( null === $idx ) {
				if ( ! empty( $disc['stack'] ) ) {
					// Only deferred retries remain: hand over
					// to the next step, which begins with the
					// retry fetch.
					return 'more';
				}
				// This root's walk is over. A root that
				// produced any raw page locs ends discovery
				// (from_sitemap() semantics); so does the
				// second root, whatever it produced.
				if ( $disc['raw'] > 0 || 1 === (int) $disc['root'] ) {
					return 'done';
				}
				// The first root yielded nothing at all:
				// reset the walk state and start the second
				// root. The failure trail (missed,
				// any_failure) and the fetch counter carry
				// over — they describe the whole discovery.
				$root2             = home_url( '/sitemap.xml' );
				$disc['root']      = 1;
				$disc['stack']     = array(
					array(
						'url'      => $root2,
						'depth'    => 0,
						'attempts' => 0,
						'deferred' => false,
					),
				);
				$disc['visited']   = array( $root2 => true );
				$disc['survivors'] = array();
				$disc['seen']      = array();
				$disc['raw']       = 0;
				continue;
			}
			if ( $disc['docs'] >= self::MAX_DISCOVERY_DOCS ) {
				$this->discovery_note_unread( $disc );
				return 'done';
			}
			if ( $fetched > 0 && microtime( true ) >= $deadline ) {
				return 'more';
			}
			$entry = $disc['stack'][ $idx ];
			array_splice( $disc['stack'], $idx, 1 );
			$disc['docs']++;
			$fetched++;
			$body = $this->fetch_sitemap_body( $entry['url'] );
			if ( false === $body ) {
				$disc['any_failure'] = true;
				if ( $entry['attempts'] >= 1 ) {
					$disc['missed'][] = $entry['url'];
				} else {
					$entry['attempts'] = 1;
					$entry['deferred'] = true;
					$disc['stack'][]   = $entry;
				}
			} else {
				$this->discovery_consume( $disc, $body, (int) $entry['depth'] );
			}
			if ( null !== $on_progress && false === call_user_func( $on_progress ) ) {
				return 'aborted';
			}
		}
	}

	/**
	 * Record stack entries that were attempted once and
	 * never retried as missed. Called when the walk ends
	 * early (survivor stop or document guard): a document
	 * inside the walked prefix that the walk committed to
	 * reading and never read is incompleteness, exactly as
	 * a twice-failed document is. Documents never fetched
	 * because the walk stopped are NOT missed.
	 *
	 * @param array $disc Walk state, by ref.
	 */
	private function discovery_note_unread( &$disc ) {
		foreach ( $disc['stack'] as $entry ) {
			if ( $entry['attempts'] >= 1 ) {
				$disc['missed'][] = $entry['url'];
			}
		}
	}

	/**
	 * Fold one fetched sitemap document into the walk
	 * state: its page locs pass the discovery filters
	 * incrementally, in document order, and its eligible
	 * child documents are pushed in reverse document order,
	 * so children are visited depth-first in the order the
	 * old recursive collector visited them. One named
	 * difference from the recursion: a document's own page
	 * locs are all collected before descending into its
	 * child sitemaps, where the recursion interleaved them.
	 * Mixed documents are rare; index documents list only
	 * children and content documents only pages in both the
	 * core and SEO-plugin shapes.
	 *
	 * @param array  $disc  Walk state, by ref.
	 * @param string $body  Document body.
	 * @param int    $depth Depth of this document.
	 */
	private function discovery_consume( &$disc, $body, $depth ) {
		if ( ! preg_match_all( '#<loc>\s*(.*?)\s*</loc>#i', $body, $m ) ) {
			return;
		}
		$children = array();
		foreach ( $m[1] as $loc ) {
			// <loc> values are XML text: entities in them are
			// markup, not URL characters — decode, as the
			// recursive collector does.
			$loc = html_entity_decode( trim( $loc ), ENT_QUOTES, 'UTF-8' );
			if ( '' === $loc ) {
				continue;
			}
			if ( $this->is_sitemap_file( $loc ) ) {
				if ( $depth < self::MAX_SITEMAP_DEPTH && ! isset( $disc['visited'][ $loc ] ) && $this->sitemap_descent_allowed( $loc ) ) {
					$disc['visited'][ $loc ] = true;
					$children[]               = array(
						'url'      => $loc,
						'depth'    => $depth + 1,
						'attempts' => 0,
						'deferred' => false,
					);
				}
				continue;
			}
			$disc['raw']++;
			$clean = $this->survivor_url( $loc );
			if ( null !== $clean ) {
				$key = untrailingslashit( $clean );
				if ( ! isset( $disc['seen'][ $key ] ) ) {
					$disc['seen'][ $key ] = true;
					$disc['survivors'][]  = $clean;
					if ( count( $disc['survivors'] ) >= self::MAX_DISCOVERY_SURVIVORS ) {
						// The walk stops adding and stops
						// descending the moment the survivors
						// reach the stop.
						return;
					}
				}
			}
		}
		for ( $i = count( $children ) - 1; $i >= 0; $i-- ) {
			$disc['stack'][] = $children[ $i ];
		}
	}

	/**
	 * The per-URL discovery filter, exactly as
	 * same_host_only() applies it to one URL: clean the URL,
	 * and keep it when its host is unparseable or matches
	 * the home host. Returns the cleaned URL, or null when
	 * the URL does not survive.
	 *
	 * @param string $loc Page URL from a sitemap.
	 * @return string|null
	 */
	private function survivor_url( $loc ) {
		$url = esc_url_raw( trim( $loc ) );
		if ( '' === $url ) {
			return null;
		}
		$host     = wp_parse_url( home_url(), PHP_URL_HOST );
		$url_host = wp_parse_url( $url, PHP_URL_HOST );
		if ( $url_host && strtolower( $url_host ) !== strtolower( $host ) ) {
			return null;
		}
		return $url;
	}

	/**
	 * Finish a completed walk: the audit queue plus the
	 * completeness summary the run state carries to
	 * finish_audit(). With no survivors the menu-and-content
	 * fallback supplies the queue — the only point at which
	 * the source ever swaps, and it is recorded in the
	 * summary. The queue goes through the same closing
	 * passes as discover_urls().
	 *
	 * @param array $disc Walk state.
	 * @return array { 0: queue, 1: { missed, missed_urls, fallback, complete } }
	 */
	public function discovery_finish( $disc ) {
		$fallback = false;
		if ( ! empty( $disc['survivors'] ) ) {
			$urls = $disc['survivors'];
		} else {
			$urls     = $this->from_menus_and_content();
			$fallback = true;
		}
		$missed  = array_values( array_unique( isset( $disc['missed'] ) ? $disc['missed'] : array() ) );
		$summary = array(
			'missed'      => count( $missed ),
			'missed_urls' => array_slice( $missed, 0, 10 ),
			'fallback'    => $fallback,
			// Complete when every document the walk attempted
			// was eventually read. A fallback with no fetch
			// failures is complete: the list was read, it was
			// just empty.
			'complete'    => 0 === count( $missed ) && ! ( $fallback && ! empty( $disc['any_failure'] ) ),
		);
		return array( $this->finalize_url_list( $urls ), $summary );
	}

	/**
	 * Read URLs from the sitemap.
	 *
	 * Classification is STRUCTURAL (round 4, LC-4): a loc is
	 * classified by the extension of its URL PATH, read
	 * without query or fragment. A path ending in .xml or
	 * .xml.gz names a sitemap FILE — a discovery node to
	 * descend into, never an audit page. The three spelling
	 * tests this replaces each failed one shape: a sub-sitemap
	 * loc carrying a query string (?ver=2) was added as a page
	 * (R4-02), a gzipped sitemap (.xml.gz, part of the
	 * sitemaps.org protocol) was added as a page (R4-03), and
	 * a second-level index was never descended (R4-04) — each
	 * with the R3-04 downstream shape: the "page" failed, the
	 * run stayed partial, and in the monitor the snapshot the
	 * diff works from never advanced. Descent is recursive up
	 * to MAX_SITEMAP_DEPTH levels below the root document,
	 * with a visited set so an index that lists itself — or a
	 * cycle of indexes — terminates instead of looping.
	 * Descent ELIGIBILITY is the filename's kind segment, not
	 * a substring on the path (round 5, S5-1 — see
	 * sitemap_descent_allowed()), and the model's one
	 * accepted misclassification runs the other way: a page
	 * whose path ends in .xml can never be an audit page
	 * (round 5, S5-2 — see is_sitemap_file()).
	 *
	 * @return array
	 */
	private function from_sitemap() {
		foreach ( array( 'wp-sitemap.xml', 'sitemap.xml' ) as $file ) {
			$root    = home_url( '/' . $file );
			$visited = array( $root => true );
			$urls    = array();
			$this->collect_sitemap_urls( $root, 0, $visited, $urls );
			if ( ! empty( $urls ) ) {
				return $this->same_host_only( $urls );
			}
		}
		return array();
	}

	/**
	 * Fetch one sitemap document and fold its entries into
	 * the page list, descending into sitemap-file entries.
	 *
	 * @param string $url     Sitemap document URL.
	 * @param int    $depth   Descent depth of this document (the root is 0).
	 * @param array  $visited Set of sitemap URLs already fetched, by ref.
	 * @param array  $urls    Page URLs collected so far, by ref.
	 */
	private function collect_sitemap_urls( $url, $depth, &$visited, &$urls ) {
		$body = $this->fetch_sitemap_body( $url );
		if ( false === $body ) {
			return;
		}
		if ( ! preg_match_all( '#<loc>\s*(.*?)\s*</loc>#i', $body, $m ) ) {
			return;
		}
		foreach ( $m[1] as $loc ) {
			// <loc> values are XML text: entities in them are
			// markup, not URL characters — decode, or a
			// multi-parameter URL is fetched with a parameter
			// literally named "amp;...".
			$loc = html_entity_decode( trim( $loc ), ENT_QUOTES, 'UTF-8' );
			if ( '' === $loc ) {
				continue;
			}
			if ( $this->is_sitemap_file( $loc ) ) {
				// A sitemap file is descended into when it
				// passes the descent tests (a content sitemap
				// on this site's own host, checked BEFORE
				// fetching), and skipped entirely otherwise.
				// The taxonomy/users/author sub-sitemaps of a
				// stock index are discovery nodes, not audit
				// pages (round 3, R3-04).
				if ( $depth < self::MAX_SITEMAP_DEPTH && ! isset( $visited[ $loc ] ) && $this->sitemap_descent_allowed( $loc ) ) {
					$visited[ $loc ] = true;
					$this->collect_sitemap_urls( $loc, $depth + 1, $visited, $urls );
				}
				continue;
			}
			$urls[] = $loc;
		}
	}

	/**
	 * Whether a sitemap <loc> names a sitemap file (a
	 * discovery node) rather than a page: its URL PATH —
	 * query and fragment excluded — ends in .xml or .xml.gz.
	 *
	 * Documented bounded-model limit (round 5, S5-2,
	 * adjudicated — recorded, not fixed): a PAGE whose URL
	 * path ends in .xml or .xml.gz is classified as a
	 * sitemap file and can never enter the audit set — it is
	 * fetched as a discovery document, yields no <loc>
	 * entries, and is silently absent. The model keeps this
	 * direction of error deliberately: the inverse (a
	 * sitemap treated as a page) was the run-poisoning shape
	 * of R4-02/03 — a partial run, a dead snapshot — while
	 * real pages ending in .xml are rare and are usually
	 * feeds or XML documents rather than audit targets.
	 *
	 * @param string $loc Sitemap entry.
	 * @return bool
	 */
	private function is_sitemap_file( $loc ) {
		$path = (string) wp_parse_url( $loc, PHP_URL_PATH );
		return 1 === preg_match( '#\.xml(?:\.gz)?$#i', $path );
	}

	/**
	 * Whether a sitemap file may be descended into: same host
	 * as this site, and not a non-content listing sitemap.
	 * Eligibility is decided by the sitemap FILENAME alone
	 * (round 5, S5-1): the previous test substring-matched
	 * the whole path, so a CONTENT sitemap whose path merely
	 * contained "taxonom", "users" or "author" — a custom
	 * post type named "authors", a posts sitemap filed under
	 * an /authors/ directory — was never descended, and its
	 * pages silently vanished from discovery. Directory names
	 * never trigger exclusion now; the filename's kind
	 * segment decides. The decision is read before fetching,
	 * so it can neither be dodged nor faked by a query string.
	 *
	 * @param string $loc Sitemap file URL.
	 * @return bool
	 */
	private function sitemap_descent_allowed( $loc ) {
		if ( ! $this->same_host( $loc ) ) {
			return false;
		}
		$path = (string) wp_parse_url( $loc, PHP_URL_PATH );
		$file = basename( $path );
		// Core generator shape: wp-sitemap-<kind>-…. The KIND
		// segment decides: taxonomies, users and authors are
		// listing sitemaps (names, not pages), while
		// posts-<anything> is CONTENT, whatever the post type
		// is called — wp-sitemap-posts-authors-1.xml is a post
		// type named "authors", not an author listing.
		if ( 1 === preg_match( '#^wp-sitemap-([a-z0-9]+)-#i', $file, $m ) ) {
			return ! in_array( strtolower( $m[1] ), array( 'taxonomies', 'users', 'authors' ), true );
		}
		// Non-core shapes (SEO plugins, hand-rolled
		// generators): only the known non-content stems are
		// excluded. Any other shape is treated as content and
		// descended — an ambiguous filename must not silently
		// cost the audit its pages.
		if ( 1 === preg_match( '#^(?:author|category|post_tag)-sitemap#i', $file ) ) {
			return false;
		}
		return true;
	}

	/**
	 * Fetch a sitemap document's body, decompressing a
	 * gzipped payload (a server may hand back the raw gzip
	 * bytes for a .xml.gz file; HTTP-level content-encoding
	 * is already undone by the transport). Returns false when
	 * the document cannot be read — including gzip bytes that
	 * cannot be decompressed with the tooling available:
	 * a discovery error, never a page and never a fatal.
	 *
	 * @param string $url Sitemap URL.
	 * @return string|false
	 */
	private function fetch_sitemap_body( $url ) {
		$response = wp_remote_get( $url, array( 'timeout' => 15 ) );
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return false;
		}
		$body = wp_remote_retrieve_body( $response );
		if ( ! is_string( $body ) || '' === $body ) {
			return false;
		}
		if ( "\x1f\x8b" === substr( $body, 0, 2 ) ) {
			if ( ! function_exists( 'gzdecode' ) ) {
				return false;
			}
			// Corrupt gzip data must fail quietly: the @ is the
			// point — an undecodable sitemap is skipped, not
			// surfaced as a PHP warning on an admin screen.
			$decoded = @gzdecode( $body );
			return is_string( $decoded ) && '' !== $decoded ? $decoded : false;
		}
		return $body;
	}

	/**
	 * Fallback: homepage, menu items, recent posts/pages.
	 *
	 * @return array
	 */
	private function from_menus_and_content() {
		$urls = array( home_url( '/' ) );
		$menus = wp_get_nav_menus();
		foreach ( $menus as $menu ) {
			$items = wp_get_nav_menu_items( $menu->term_id );
			if ( ! is_array( $items ) ) {
				continue;
			}
			foreach ( $items as $item ) {
				if ( ! empty( $item->url ) ) {
					$urls[] = $item->url;
				}
			}
		}
		$posts = get_posts(
			array(
				'post_type'      => array( 'post', 'page', 'product' ),
				'post_status'    => 'publish',
				'posts_per_page' => 10,
				'fields'         => 'ids',
			)
		);
		foreach ( $posts as $post_id ) {
			$urls[] = get_permalink( $post_id );
		}
		return $this->same_host_only( $urls );
	}

	/**
	 * Keep only URLs on this site's host.
	 *
	 * @param array $urls URLs.
	 * @return array
	 */
	/**
	 * Whether a URL belongs to this site's host.
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	private function same_host( $url ) {
		$want = strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) );
		$got  = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		return '' !== $want && $want === $got;
	}

	private function same_host_only( $urls ) {
		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		$out  = array();
		foreach ( $urls as $url ) {
			$url = esc_url_raw( trim( $url ) );
			if ( '' === $url ) {
				continue;
			}
			$url_host = wp_parse_url( $url, PHP_URL_HOST );
			if ( ! $url_host || strtolower( $url_host ) === strtolower( $host ) ) {
				$out[] = $url;
			}
		}
		return $out;
	}

	/**
	 * How the most recent fetch() obtained its page: 'http',
	 * 'render', or '' when it failed.
	 *
	 * @return string
	 */
	public function last_fetch_mode() {
		return $this->last_mode;
	}

	/**
	 * The machine-readable failure kind of the most recent
	 * fetch(): 'deferred', 'failed', or '' on success. See the
	 * $last_failure property for the exact meanings.
	 *
	 * @return string
	 */
	public function last_failure_kind() {
		return $this->last_failure;
	}

	/**
	 * The guard's reason slug for the most recent fetch()
	 * failure when the guard rejected the captured document
	 * (ET-040), mirroring last_failure_kind() / last_error().
	 * Empty when the last fetch did not end in a rejection.
	 *
	 * @return string
	 */
	public function last_guard_reason() {
		return $this->last_guard_reason;
	}

	/**
	 * Fetch a page's rendered HTML.
	 *
	 * The HTTP fetch is always tried first. When it fails — the
	 * signature of a host that blocks loopback requests, such as
	 * WordPress Playground or some budget hosts — the page is
	 * rendered inside WordPress instead (see render_internally),
	 * so the audit still measures the real page rather than
	 * reporting a failed scan.
	 *
	 * @param string $url URL.
	 * @return string|false HTML on success, false on failure.
	 */
	public function fetch( $url ) {
		$this->last_mode        = '';
		$this->last_failure     = '';
		$this->last_guard_reason = '';
		$guard_error            = '';
		$guard_reason           = '';
		$html                   = $this->fetch_http( $url );
		if ( false !== $html ) {
			// 1.0 guard layer: a 200 response is not proof the
			// document is the requested page (soft-404s, login
			// walls, wrong-document rewrites). Verify before the
			// audit may analyse it; on rejection, try the render
			// fallback before failing the page.
			$verdict = EqualFix_Guard::verify( $html, $url, 'http' );
			if ( $verdict['ok'] ) {
				$this->last_mode = 'http';
				return $html;
			}
			$guard_error  = $verdict['message'];
			$guard_reason = $verdict['reason'];
			$html         = false;
		}
		$http_error = $this->last_error;
		$html       = $this->render_internally( $url );
		if ( false !== $html ) {
			$verdict = EqualFix_Guard::verify( $html, $url, 'render' );
			if ( $verdict['ok'] ) {
				$this->last_mode    = 'render';
				$this->last_failure = '';
				$this->last_error   = '';
				return $html;
			}
			// The render produced a document, but not verifiably
			// this page — the page fails honestly, with the reason.
			$this->last_failure      = 'guard';
			$this->last_error        = $verdict['message'];
			$this->last_guard_reason = $verdict['reason'];
			return false;
		}
		// Both paths failed. A 'deferred' render outranks every
		// other failure (the runner continues it in a later
		// request); a guard rejection outranks the transport
		// message (it says what was actually wrong); otherwise the
		// HTTP failure stays the diagnosable one.
		if ( 'deferred' === $this->last_failure ) {
			$this->last_error = $http_error;
			return false;
		}
		if ( '' !== $guard_error ) {
			$this->last_failure      = 'guard';
			$this->last_error        = $guard_error;
			$this->last_guard_reason = $guard_reason;
			return false;
		}
		$this->last_error = $http_error;
		if ( '' === $this->last_failure ) {
			$this->last_failure = 'failed';
		}
		return false;
	}

	/**
	 * Fetch a page over HTTP.
	 *
	 * @param string $url URL.
	 * @return string|false HTML on success, false on failure.
	 */
	private function fetch_http( $url ) {
		$this->last_error = '';
		$response         = wp_remote_get(
			$url,
			array(
				'timeout'     => 20,
				'redirection' => 3,
				'headers'     => array(
					'User-Agent' => 'EqualFix-Accessibility-Audit/1.0 (+local site audit)',
				),
			)
		);
		if ( is_wp_error( $response ) ) {
			$this->last_error = $response->get_error_message();
			return false;
		}
		if ( 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			$this->last_error = 'HTTP ' . (int) wp_remote_retrieve_response_code( $response );
			return false;
		}
		$content_type = wp_remote_retrieve_header( $response, 'content-type' );
		if ( $content_type && false === stripos( $content_type, 'text/html' ) ) {
			$this->last_error = 'Unexpected content type: ' . $content_type;
			return false;
		}
		return wp_remote_retrieve_body( $response );
	}

	/**
	 * Render a page inside WordPress, without any HTTP request.
	 *
	 * The page's query is run in-process and the theme template
	 * is included under an output buffer, producing the same
	 * HTML a logged-out visitor would receive (the current user
	 * is swapped to logged-out for the render, and the fixers
	 * stand down in admin/cron contexts and for the audit
	 * user-agent, so the audit measures the page's original
	 * HTML — the same contract as the HTTP fetch).
	 *
	 * Limits, by design:
	 * - One render per request (see $render_used). A second
	 *   call reports 'deferred' so the caller can continue in a
	 *   later request instead of accepting a degraded render.
	 * - External page caches and CDNs are not reflected: the
	 *   HTML comes straight from WordPress.
	 * - A page that would 404 (or a feed/robots response) is a
	 *   failure here, matching the HTTP status the crawl would
	 *   have received.
	 * - 'template_redirect' handlers do not run for the render
	 *   (the hook is emptied and restored around it). Several
	 *   plugins answer that hook with a redirect followed by
	 *   exit — WooCommerce sending an empty-cart visitor away
	 *   from checkout is the common case — which would end this
	 *   request mid-render. The trade: a page that redirects
	 *   its visitors elsewhere is audited as its own template
	 *   rather than as the redirect destination.
	 *
	 * All global state the render touches is restored before
	 * returning, on every path.
	 *
	 * @param string $url Same-host page URL.
	 * @return string|false Rendered HTML, or false.
	 */
	private function render_internally( $url ) {
		if ( self::$render_used ) {
			$this->last_failure = 'deferred';
			return false;
		}
		if ( ! $this->same_host( $url ) ) {
			$this->last_failure = 'failed';
			return false;
		}
		$parts = wp_parse_url( $url );
		if ( false === $parts ) {
			$this->last_failure = 'failed';
			return false;
		}
		if ( ! isset( $parts['path'] ) || '' === $parts['path'] ) {
			// Bare-domain URLs name the homepage (WP0 line-review
			// find: 0.5.0 bailed here instead of rendering '/').
			$parts['path'] = '/';
		}
		$get = array();
		if ( ! empty( $parts['query'] ) ) {
			parse_str( $parts['query'], $get );
		}
		$request_uri = $parts['path'] . ( ! empty( $parts['query'] ) ? '?' . $parts['query'] : '' );

		self::$render_used  = true;
		$this->last_failure = 'failed';

		// Snapshot everything the render is about to move. The
		// globals are declared so the theme template, included
		// below from this scope, sees the same variables it
		// would see in a normal front-end request.
		global $wp, $wp_query, $wp_the_query, $post, $posts, $wp_rewrite, $wpdb, $wp_styles, $wp_scripts, $id, $comment, $user_ID, $authordata, $wp_filter;
		$saved = array(
			'wp'           => clone $wp,
			'wp_query'     => $wp_query,
			'wp_the_query' => $wp_the_query,
			'post'         => $post,
			'posts'        => $posts,
			'wp_styles'    => isset( $wp_styles ) && is_object( $wp_styles ) ? clone $wp_styles : $wp_styles,
			'wp_scripts'   => isset( $wp_scripts ) && is_object( $wp_scripts ) ? clone $wp_scripts : $wp_scripts,
			'get'          => $_GET,
			'request'      => $_REQUEST,
			'post_data'    => $_POST,
			'cookie'       => $_COOKIE,
			'php_self'     => isset( $_SERVER['PHP_SELF'] ) ? $_SERVER['PHP_SELF'] : null,
			'method'       => isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : null,
			'uri'          => isset( $_SERVER['REQUEST_URI'] ) ? $_SERVER['REQUEST_URI'] : null,
			'ua'           => isset( $_SERVER['HTTP_USER_AGENT'] ) ? $_SERVER['HTTP_USER_AGENT'] : null,
			'user'         => get_current_user_id(),
			'admin_bar'    => isset( $GLOBALS['show_admin_bar'] ) ? $GLOBALS['show_admin_bar'] : null,
			// ET-040: the admin bar OBJECT, snapshotted with
			// everything else the render moves (see the
			// set-aside in the render setup below).
			'wp_admin_bar' => isset( $GLOBALS['wp_admin_bar'] ) ? $GLOBALS['wp_admin_bar'] : null,
			'redirect_hook' => isset( $wp_filter['template_redirect'] ) ? clone $wp_filter['template_redirect'] : null,
		);

		$html = false;
		try {
			// A logged-out view: the HTTP crawl sends no cookies,
			// so this is the same page a visitor (and the crawl)
			// gets — no admin bar, no member-only chrome.
			wp_set_current_user( 0 );
			$GLOBALS['show_admin_bar'] = false;
			// ET-040: set the admin bar OBJECT aside for the
			// render. Core's is_admin_bar_showing() returns
			// true unconditionally inside an admin request —
			// before the show_admin_bar flag above is ever
			// consulted — so in the audit's own admin request
			// the bar renderer can still print its (near-empty)
			// shell into the captured page whenever the object
			// exists at render time, and the capture guard
			// then rejects the site's own page as an admin
			// document. Whether the object exists is hook
			// timing (it is created on admin_init), which made
			// the failure intermittent. With no object in
			// existence, wp_admin_bar_render() returns early
			// in any context; restore_render_state() puts the
			// object back on every exit path.
			$GLOBALS['wp_admin_bar'] = null;
			// The audit's own bypass signal, mirroring the HTTP
			// fetch's user-agent, so fix engines stand down.
			$_SERVER['HTTP_USER_AGENT'] = 'EqualFix-Accessibility-Audit/1.0 (+local site audit; internal render)';
			$_GET                       = $get;
			$_REQUEST                   = $get;
			// De-authentication, completed (Lovable Mod 3): a
			// front-end GET render must not see the ambient
			// request's POST body or method — in an admin-launched
			// audit that POST data is the admin's, and templates or
			// plugins branching on it render a different page.
			$_POST                      = array();
			// De-authentication completed (WP7 Lovable-review
			// find): the ambient request's cookies are the admin's
			// (wordpress_logged_in_*, WooCommerce session/cart) —
			// templates and plugins branching on $_COOKIE must see
			// the logged-out visitor's empty cookie set, matching
			// the cookie-less HTTP fetch.
			$_COOKIE                    = array();
			$_SERVER['REQUEST_METHOD']  = 'GET';
			$_SERVER['REQUEST_URI']     = $request_uri;
			// Present as the front-end entry point, not as the
			// admin request that launched the audit: WP core's
			// parse_request() deliberately DISCARDS matched
			// permalink query vars whenever PHP_SELF contains
			// 'wp-admin/' (proven in Playground, where the
			// simulation resolved the right rule but an empty
			// query — the 1.0.0 render failure). A front-end
			// PHP_SELF is also the truthful value for a render
			// that impersonates a visitor request.
			$home_path                  = wp_parse_url( home_url( '/' ), PHP_URL_PATH );
			$_SERVER['PHP_SELF']        = ( is_string( $home_path ) ? rtrim( $home_path, '/' ) : '' ) . '/index.php';
			// No 'template_redirect' handlers run for the render:
			// canonical redirects would end this request (the
			// crawl follows them over HTTP instead, and discovery
			// URLs are already canonical), and plugin handlers
			// that answer with redirect-and-exit would kill it
			// outright. The hook is emptied here and restored by
			// restore_render_state().
			$wp_filter['template_redirect'] = new WP_Hook();

			// The template loader renders nothing unless the
			// front-end entry point defined WP_USE_THEMES — admin
			// and cron requests never define it, so define it for
			// the render (it only gates template loading).
			if ( ! defined( 'WP_USE_THEMES' ) ) {
				define( 'WP_USE_THEMES', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound
			}

			// Start from clean front-end asset queues. The
			// ambient admin request has already filled
			// $wp_styles/$wp_scripts with wp-admin assets; if
			// the template prints those queues as-is, the
			// capture carries /wp-admin/js/ URLs and the Guard
			// rightly rejects the document as an admin page —
			// the second half of the 1.0.0 Playground failure
			// (instrumented: correct page, correct content,
			// guard verdict admin_document until the queues
			// were replaced; visitor requests start with fresh
			// queues, and theme/plugin front-end enqueues fire
			// again inside the template's wp_head()).
			if ( class_exists( 'WP_Styles' ) ) {
				$wp_styles = new WP_Styles();
			}
			if ( class_exists( 'WP_Scripts' ) ) {
				$wp_scripts = new WP_Scripts();
			}

			// Resolve the target query. Two routes, in order:
			//
			// 1. QUERY-FIRST for singular targets (the audit's
			//    overwhelming majority: posts, pages, products
			//    from the sitemap/menus). We already know exactly
			//    which object the URL names, so build its query
			//    directly instead of simulating a request. This
			//    is immune to the whole request-simulation
			//    failure class — rewrite matching, scoped URL
			//    prefixes, and WP core's admin-context discard
			//    of matched permalink vars (parse_request()
			//    unsets them when PHP_SELF contains 'wp-admin/',
			//    which emptied the query on every Playground
			//    render in 1.0.0 — instrumented proof: matched
			//    rule, query_vars=[], no queried object).
			// 2. REQUEST SIMULATION for everything else
			//    (archives, search, the blog index), now with a
			//    front-end PHP_SELF so route 2's vars survive.
			//
			// WP2 guard — verified query identity: whichever
			// route ran, when the URL names a specific post the
			// resolved query must be THAT post, or the render
			// fails here; the capture guard in fetch() is the
			// second line of defence.
			$identity_ok = true;
			$want_id     = class_exists( 'EqualFix_Guard' ) ? EqualFix_Guard::singular_id( $url ) : ( function_exists( 'url_to_postid' ) ? (int) url_to_postid( $url ) : 0 );
			$target_post = ( $want_id > 0 && function_exists( 'get_post' ) ) ? get_post( $want_id ) : null;
			if ( $target_post ) {
				if ( 'page' === $target_post->post_type ) {
					$qv = array( 'page_id' => $want_id );
				} elseif ( 'attachment' === $target_post->post_type ) {
					$qv = array( 'attachment_id' => $want_id );
				} elseif ( 'post' === $target_post->post_type ) {
					$qv = array( 'p' => $want_id );
				} else {
					$qv = array( 'p' => $want_id, 'post_type' => $target_post->post_type );
				}
				$wp_query       = new WP_Query( $qv );
				$wp_the_query   = $wp_query;
				$wp->query_vars = $qv;
				$wp->request    = '';
				$wp->register_globals();
				$qo          = $wp_query->get_queried_object();
				$identity_ok = $qo && isset( $qo->ID ) && (int) $qo->ID === $want_id && ! $wp_query->is_404();
				if ( ! $identity_ok ) {
					$this->last_failure = 'guard';
				}
			} else {
				// The front-end pipeline, minus the parts that
				// only make sense for a real request (WP::main()
				// would re-authenticate the current user and
				// send headers).
				$wp->parse_request();
				$wp->query_posts();
				$wp->handle_404();
				$wp->register_globals();
				if ( $want_id > 0 ) {
					$qo          = $wp_query->get_queried_object();
					$identity_ok = $qo && isset( $qo->ID ) && (int) $qo->ID === $want_id;
					if ( ! $identity_ok ) {
						$this->last_failure = 'guard';
					}
				}
			}

			if ( $identity_ok && ! $wp_query->is_404() && ! $wp_query->is_feed() && ! $wp_query->is_robots() && ! $wp_query->is_trackback() && ! $wp_query->is_favicon() ) {
				$level     = ob_get_level();
				$render_ok = true;
				ob_start();
				// From here until the buffers are drained, an
				// exit anywhere in page code is a render death:
				// the flag lets a shutdown handler finish the
				// bookkeeping this return path never will.
				self::$render_in_progress = true;
				try {
					include ABSPATH . WPINC . '/template-loader.php'; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
				} catch ( Throwable $e ) {
					$render_ok = false;
				}
				// Drain every buffer opened since ours began —
				// a template or plugin may have left its own
				// open; content order is outermost-first.
				$chunks = array();
				while ( ob_get_level() > $level ) {
					$chunks[] = (string) ob_get_clean();
				}
				self::$render_in_progress = false;
				$html = $render_ok ? implode( '', array_reverse( $chunks ) ) : false;
				if ( ! is_string( $html ) || false === stripos( $html, '<html' ) ) {
					$html = false;
				}
			}
		} catch ( Throwable $e ) {
			$html = false;
		}

		$this->restore_render_state( $saved );
		if ( false !== $html ) {
			$this->last_failure = '';
		}
		return $html;
	}

	/**
	 * Undo everything render_internally() moved: the main query
	 * and its globals, the style/script queues, the request
	 * superglobals, the current user, and the redirect hooks.
	 *
	 * @param array $saved Snapshot taken before the render.
	 */
	private function restore_render_state( $saved ) {
		global $wp, $wp_query, $wp_the_query, $post, $posts, $wp_styles, $wp_scripts, $wp_filter;
		self::$render_in_progress = false;
		$wp           = $saved['wp'];
		$wp_query     = $saved['wp_query'];
		$wp_the_query = $saved['wp_the_query'];
		$post         = $saved['post'];
		$posts        = $saved['posts'];
		$wp_styles    = $saved['wp_styles'];
		$wp_scripts   = $saved['wp_scripts'];
		$_GET         = $saved['get'];
		$_REQUEST     = $saved['request'];
		$_POST        = isset( $saved['post_data'] ) ? $saved['post_data'] : $_POST;
		$_COOKIE      = isset( $saved['cookie'] ) ? $saved['cookie'] : $_COOKIE;
		if ( array_key_exists( 'php_self', $saved ) ) {
			if ( null === $saved['php_self'] ) {
				unset( $_SERVER['PHP_SELF'] );
			} else {
				$_SERVER['PHP_SELF'] = $saved['php_self'];
			}
		}
		if ( isset( $saved['method'] ) ) {
			if ( null === $saved['method'] ) {
				unset( $_SERVER['REQUEST_METHOD'] );
			} else {
				$_SERVER['REQUEST_METHOD'] = $saved['method'];
			}
		}
		if ( null === $saved['uri'] ) {
			unset( $_SERVER['REQUEST_URI'] );
		} else {
			$_SERVER['REQUEST_URI'] = $saved['uri'];
		}
		if ( null === $saved['ua'] ) {
			unset( $_SERVER['HTTP_USER_AGENT'] );
		} else {
			$_SERVER['HTTP_USER_AGENT'] = $saved['ua'];
		}
		wp_set_current_user( $saved['user'] );
		if ( null === $saved['admin_bar'] ) {
			unset( $GLOBALS['show_admin_bar'] );
		} else {
			$GLOBALS['show_admin_bar'] = $saved['admin_bar'];
		}
		if ( ! isset( $saved['wp_admin_bar'] ) || null === $saved['wp_admin_bar'] ) {
			unset( $GLOBALS['wp_admin_bar'] );
		} else {
			$GLOBALS['wp_admin_bar'] = $saved['wp_admin_bar'];
		}
		if ( null === $saved['redirect_hook'] ) {
			unset( $wp_filter['template_redirect'] );
		} else {
			$wp_filter['template_redirect'] = $saved['redirect_hook'];
		}
	}
}
