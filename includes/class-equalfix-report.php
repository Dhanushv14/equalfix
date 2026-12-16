<?php
/**
 * EqualFix — Free client report
 *
 * A plain-language PDF a site owner (or a builder working for a
 * client) can download from the free plugin and hand over as-is:
 * an overview of the latest completed check, a short gentle note
 * on what each kind of issue can mean for visitors, and the
 * detailed findings exactly as the check found them.
 *
 * Since 1.18.0 the report uses the designed layout the owner
 * approved (2026-11-30): a branded summary with stat cards, an
 * issues-by-type bar chart and a share-of-issues donut, the real
 * EqualFix logo in the header band, and clickable links to
 * equalfix.com in the band, in every page footer, and at the end
 * of the About box. The report is ONE document: the summary
 * pages, then the detailed findings grouped so each unique
 * issue is explained once, with a count of how many times it
 * was found and the pages it appears on (1.19.0, replacing the
 * 1.18.0 summary/full variant split). Each download counts
 * once against the free cap.
 *
 * Since 1.20.0 the full report also carries a "Fixed with
 * EqualFix" section when the settings layer's coverage model
 * (the same partition the dashboard's Fixed tab shows) marks
 * findings in the latest check as fixed: a finding counts as
 * fixed only when an EqualFix fix that is switched on covers
 * it (a free fix type, an owner-written or owner-approved
 * rule, or Pro coverage). The audit measures each page BEFORE
 * fixes are applied (the fixer stands down for the audit's
 * own requests), so a fixed finding still appears in the
 * check's results; the section lists it once, in emerald,
 * and the detailed findings then cover only what still
 * needs attention, so fixed + remaining always adds back up
 * to the check's stored findings. Nothing is claimed from a
 * run-to-run disappearance: the previous run's findings are
 * not retained, and an issue that vanished because a page
 * was edited by hand is not EqualFix's work and is never
 * counted here. The download block is adaptive (see the
 * settings layer): when the full report runs past four
 * pages, a summary variant (the summary pages alone) is
 * offered alongside it.
 *
 * Plain language is a hard rule here, not a style choice: the
 * report carries NO WCAG codes, NO severity labels, NO HTML
 * snippets and NO internal identifiers. One finding explanation
 * (the contrast check) names "WCAG" in its prose; in this report
 * only, that word is rendered as "the accessibility guidelines"
 * so the client document stays free of the jargon. The stored
 * finding itself is never changed.
 *
 * Free reports are capped at FREE_LIMIT downloads per site per
 * calendar month (site timezone), resetting on the 1st. An active
 * Pro licence makes reports unlimited and the counter is never
 * consulted or incremented on that branch. The counter lives in
 * the equalfix_report_downloads option and is wiped on uninstall
 * with the rest of the plugin's data, so a reinstall starts the
 * count again — the standing delete contract.
 *
 * @package EqualFix
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) && 'cli' !== PHP_SAPI ) {
	exit;
}

class EqualFix_Report {

	/**
	 * Free downloads allowed per site per month.
	 */
	const FREE_LIMIT = 5;

	/**
	 * Counter option name: { count: int, period: 'YYYY-MM' }.
	 */
	const DOWNLOADS_OPTION = 'equalfix_report_downloads';

	/* ------------------------------------------------------------------ */
	/* Download cap state.                                                */
	/* ------------------------------------------------------------------ */

	/**
	 * The current month key in the SITE's timezone (WordPress
	 * current_time() honours the timezone the site is set to).
	 *
	 * @return string 'YYYY-MM'.
	 */
	public static function current_period() {
		return current_time( 'Y-m' );
	}

	/**
	 * The effective download state for this month. When the
	 * stored period is not the current month, the count reads
	 * as zero for the new month; with $persist_rollover the
	 * rollover is written back (the download handler does this
	 * on each request, so a stale month never lingers once
	 * anyone asks for a report).
	 *
	 * @param bool $persist_rollover Write the month rollover back.
	 * @return array { count: int, period: string, remaining: int }
	 */
	public static function download_state( $persist_rollover = false ) {
		$period = self::current_period();
		$stored = get_option( self::DOWNLOADS_OPTION, null );
		$count  = 0;
		if ( is_array( $stored ) ) {
			if ( isset( $stored['period'] ) && (string) $stored['period'] === $period ) {
				$count = isset( $stored['count'] ) ? (int) $stored['count'] : 0;
			} elseif ( $persist_rollover ) {
				update_option( self::DOWNLOADS_OPTION, array( 'count' => 0, 'period' => $period ), false );
			}
		} elseif ( is_numeric( $stored ) ) {
			// A bare count with no period cannot be attributed
			// to a month; treat it as this month's, defensively.
			$count = (int) $stored;
		}
		if ( $count < 0 ) {
			$count = 0;
		}
		return array(
			'count'     => $count,
			'period'    => $period,
			'remaining' => max( 0, self::FREE_LIMIT - $count ),
		);
	}

	/**
	 * Record one served download against the current month.
	 * Called only after the PDF has actually been built and is
	 * about to stream — never for a refused or failed request.
	 */
	public static function record_download() {
		$period = self::current_period();
		$stored = get_option( self::DOWNLOADS_OPTION, null );
		$count  = 0;
		if ( is_array( $stored ) && isset( $stored['period'] ) && (string) $stored['period'] === $period ) {
			$count = isset( $stored['count'] ) ? (int) $stored['count'] : 0;
		}
		update_option( self::DOWNLOADS_OPTION, array( 'count' => $count + 1, 'period' => $period ), false );
	}

	/* ------------------------------------------------------------------ */
	/* Audit availability.                                                */
	/* ------------------------------------------------------------------ */

	/**
	 * Can a report be built right now? Mirrors how the Pro
	 * report reads the stored audit: only a COMPLETED audit
	 * that actually read pages counts. An in-progress or
	 * interrupted run is not presented as a finished check,
	 * and a run that read nothing is a failed run, not a
	 * clean one.
	 *
	 * @return array { available: bool, reason: string } Reason is
	 *               'none' (no audit stored), 'incomplete', or
	 *               'failed' when unavailable.
	 */
	public static function availability() {
		$audit = get_option( 'equalfix_audit_results', null );
		if ( ! is_array( $audit ) || ! isset( $audit['findings'] ) || ! is_array( $audit['findings'] ) ) {
			return array( 'available' => false, 'reason' => 'none', 'wall' => false );
		}
		// Only an explicit complete=false marks a run in
		// flight; a record with no 'complete' key predates the
		// marker and only ever stored finished runs.
		if ( isset( $audit['complete'] ) && empty( $audit['complete'] ) ) {
			return array( 'available' => false, 'reason' => 'incomplete', 'wall' => false );
		}
		if ( self::audit_failed( $audit ) ) {
			return array( 'available' => false, 'reason' => 'failed', 'wall' => false );
		}
		// A wall audit (the site showed the checker one
		// repeated holding page) stays downloadable, but as a
		// labelled "Scan limited" document (1.24.0, ET-045),
		// and the download handler exempts it from the free
		// monthly counter. The marker applies to any stored
		// record that carries it, old or new.
		return array( 'available' => true, 'reason' => '', 'wall' => ! empty( $audit['wall'] ) );
	}

	/**
	 * Is this stored audit a FAILED run — finished, but it
	 * scanned zero pages? Same test the Pro report applies:
	 * the stored marker when present, else derived from a
	 * present pages_scanned of 0 on a finished record.
	 *
	 * @param array $audit Stored audit result.
	 * @return bool
	 */
	private static function audit_failed( $audit ) {
		if ( ! empty( $audit['failed'] ) ) {
			return true;
		}
		$finished = ! isset( $audit['complete'] ) || ! empty( $audit['complete'] );
		return $finished && isset( $audit['pages_scanned'] ) && 0 === (int) $audit['pages_scanned'];
	}

	/**
	 * The stored audit, normalised to what the report needs.
	 * Call only when availability() says a report can be built.
	 *
	 * @return array|null { time, findings, total, pages_scanned, checks }
	 */
	private static function latest_audit() {
		$audit = get_option( 'equalfix_audit_results', null );
		if ( ! is_array( $audit ) || ! isset( $audit['findings'] ) || ! is_array( $audit['findings'] ) ) {
			return null;
		}
		return array(
			'time'          => isset( $audit['time'] ) ? (string) $audit['time'] : '',
			'findings'      => $audit['findings'],
			// The audit stores at most 300 findings; 'total'
			// is the true OCCURRENCE count of the run. Since
			// 1.24.0 it is a labelled secondary figure in
			// this report, never the headline: the headline
			// is the distinct problem count (see build_pdf).
			'total'         => isset( $audit['total'] ) ? (int) $audit['total'] : count( $audit['findings'] ),
			'pages_scanned' => isset( $audit['pages_scanned'] ) ? (int) $audit['pages_scanned'] : 0,
			'checks'        => isset( $audit['checks'] ) && is_array( $audit['checks'] ) ? $audit['checks'] : array(),
			// The repeated-page marker (ET-045): carried
			// through so the builder can label the document.
			'wall'          => isset( $audit['wall'] ) ? $audit['wall'] : null,
		);
	}

	/**
	 * Split the latest check's stored findings into the ones
	 * EqualFix is fixing and the ones that still need
	 * attention, using the settings layer's coverage model:
	 * the SAME partition the dashboard quotes (its public
	 * coverage_counts() seam), never a recount of this
	 * report's own. A finding is in the fixed set only when
	 * the model marks its fingerprint fixed, which requires
	 * an EqualFix fix that is switched on to cover it right
	 * now: a free fix type with the master switch on, an
	 * owner-written or owner-approved rule the free fixer
	 * applies at render, or Pro coverage. Dismissed findings
	 * are never fixed (the model's own rule). When the model
	 * is unavailable, the fixed set is empty and the report
	 * is exactly the 1.19.0 document.
	 *
	 * @param array $audit Normalised audit (latest_audit()).
	 * @return array { fixed: findings, remaining: findings }
	 */
	private static function fixed_partition( $audit ) {
		$out = array(
			'fixed'     => array(),
			'remaining' => $audit['findings'],
		);
		if ( empty( $audit['findings'] ) || ! class_exists( 'EqualFix_Settings' ) || ! method_exists( 'EqualFix_Settings', 'coverage_counts' ) || ! method_exists( 'EqualFix_Settings', 'finding_fingerprint' ) ) {
			return $out;
		}
		$raw = get_option( 'equalfix_audit_results', null );
		if ( ! is_array( $raw ) || ! isset( $raw['findings'] ) || ! is_array( $raw['findings'] ) ) {
			return $out;
		}
		$model = EqualFix_Settings::coverage_counts( $raw );
		if ( ! is_array( $model ) || empty( $model['fixed_fps'] ) || ! is_array( $model['fixed_fps'] ) ) {
			return $out;
		}
		$fixed     = array();
		$remaining = array();
		foreach ( $audit['findings'] as $f ) {
			if ( is_array( $f ) && isset( $model['fixed_fps'][ EqualFix_Settings::finding_fingerprint( $f ) ] ) ) {
				$fixed[] = $f;
			} else {
				$remaining[] = $f;
			}
		}
		if ( empty( $fixed ) ) {
			return $out;
		}
		return array(
			'fixed'     => $fixed,
			'remaining' => $remaining,
		);
	}

	/* ------------------------------------------------------------------ */
	/* Check-type mapping.                                                */
	/* ------------------------------------------------------------------ */

	/**
	 * Short, client-friendly names per check type, keyed by
	 * the audit catalogue slugs (the plan's approved labels).
	 *
	 * @return array slug => short name.
	 */
	private static function type_names() {
		return array(
			'images'            => __( 'Images', 'equalfix' ),
			'names'             => __( 'Buttons and links', 'equalfix' ),
			'labels'            => __( 'Form labels', 'equalfix' ),
			'lang'              => __( 'Language setting', 'equalfix' ),
			'title'             => __( 'Page titles', 'equalfix' ),
			'skip_link'         => __( 'Skip link', 'equalfix' ),
			'duplicate_ids'     => __( 'Duplicate IDs', 'equalfix' ),
			'headings'          => __( 'Headings', 'equalfix' ),
			'embeds'            => __( 'Videos and embeds', 'equalfix' ),
			'viewport'          => __( 'Mobile zoom', 'equalfix' ),
			'aria_refs'         => __( 'ARIA references', 'equalfix' ),
			'aria_hidden_focus' => __( 'Hidden but focusable', 'equalfix' ),
			'interactive'       => __( 'Interactive elements', 'equalfix' ),
			'tabindex'          => __( 'Tab order', 'equalfix' ),
			'autocomplete'      => __( 'Autocomplete', 'equalfix' ),
			'tables'            => __( 'Tables', 'equalfix' ),
			'media'             => __( 'Media alternatives', 'equalfix' ),
			'contrast'          => __( 'Colour contrast', 'equalfix' ),
		);
	}

	/**
	 * The gentle "what this can mean" note per check type
	 * (owner-approved draft wording, 2026-11-24): one short,
	 * mild, factual note about what some visitors may
	 * experience. No scare copy, no legal framing.
	 *
	 * @return array slug => note.
	 */
	private static function type_notes() {
		return array(
			'images'            => __( 'Some visitors cannot see images, so they rely on a short written description of each one. When that description is missing, the image tells them nothing.', 'equalfix' ),
			'names'             => __( 'Some visitors navigate by voice or by keyboard and hear only the name of a button or link. Names like \'click here\' do not tell them where it leads.', 'equalfix' ),
			'labels'            => __( 'Some visitors fill in forms using assistive technology that reads out what each field is for. Without a proper label, a field is just a blank box.', 'equalfix' ),
			'lang'              => __( 'Screen readers pronounce a page using its language setting. When it is missing or wrong, the content can be read out in the wrong accent or not understood.', 'equalfix' ),
			'title'             => __( 'The page title is the first thing screen readers announce and what shows in search results and browser tabs. Missing or repeated titles cause confusion.', 'equalfix' ),
			'skip_link'         => __( 'Keyboard users normally have to step through every menu item to reach the content. A skip link lets them jump straight to it.', 'equalfix' ),
			'duplicate_ids'     => __( 'Some page features rely on unique markers behind the scenes. Duplicates can make assistive technology point at the wrong element.', 'equalfix' ),
			'headings'          => __( 'Some visitors move through a page by its headings, the way sighted visitors skim. Headings that skip levels or are missing make the page harder to follow.', 'equalfix' ),
			'embeds'            => __( 'Embedded videos and frames need a title so visitors using assistive technology know what they are before deciding to play them.', 'equalfix' ),
			'viewport'          => __( 'Some visitors zoom in a lot to read. Settings that block zooming can make a page unusable for them.', 'equalfix' ),
			'aria_refs'         => __( 'Some labels point to descriptions elsewhere on the page. When the target is missing, the description is never read out.', 'equalfix' ),
			'aria_hidden_focus' => __( 'Elements hidden from view that can still be reached by keyboard trap keyboard users on something they cannot see.', 'equalfix' ),
			'interactive'       => __( 'Things that respond to a mouse click also need to work with a keyboard. When they do not, keyboard users cannot use them at all.', 'equalfix' ),
			'tabindex'          => __( 'An unusual tab order makes keyboard navigation jump around the page in a sequence that does not match what is on screen.', 'equalfix' ),
			'autocomplete'      => __( 'Browsers can fill in names, emails and addresses automatically when fields say what they are. Without that, every form takes longer, especially for visitors who type slowly.', 'equalfix' ),
			'tables'            => __( 'Screen readers read tables cell by cell and announce the header for each one. Without headers, a table is a stream of numbers with no meaning.', 'equalfix' ),
			'media'             => __( 'Videos and audio need text alternatives such as captions or transcripts, so visitors who cannot hear or play them still get the content.', 'equalfix' ),
			'contrast'          => __( 'Some visitors have low vision or colour blindness. Text that is too close in colour to its background can be hard or impossible for them to read.', 'equalfix' ),
		);
	}

	/**
	 * Which check produced a finding? Findings record their
	 * disposition (fix-a / fix-b / review / embed), not their
	 * check, so the check is recovered from the finding's
	 * title. The audit's titles are a closed set (every check
	 * writes a small number of fixed titles; three are built
	 * with a variable part and are matched by their fixed
	 * prefix or suffix). A title this map does not know lands
	 * in 'other' — a finding is grouped loosely, never dropped.
	 *
	 * @param string $title Finding title.
	 * @return string Catalogue slug, or 'other'.
	 */
	private static function check_slug_for_title( $title ) {
		static $exact = null;
		if ( null === $exact ) {
			$exact = array(
				'Alt text contains a file name or redundant phrase'              => 'images',
				'Duplicate alt text'                                             => 'images',
				'Alt text looks like placeholder text or keyword stuffing'       => 'images',
				'Alt text is very long'                                          => 'images',
				'Alt text repeats the image title'                               => 'images',
				'Alt text repeats the link text'                                 => 'images',
				'Alt text repeats the figure caption'                            => 'images',
				'Decorative image missing empty alt text'                        => 'images',
				'Image missing alt text'                                         => 'images',
				'Link text is generic'                                           => 'names',
				'Form field has no associated label'                             => 'labels',
				'Page title is missing or empty'                                 => 'title',
				'Language attribute looks invalid'                               => 'lang',
				'Page is missing a language attribute'                           => 'lang',
				'Skip link target does not exist'                                => 'skip_link',
				'No skip-to-content link'                                        => 'skip_link',
				'Heading is empty'                                               => 'headings',
				'Skipped heading level'                                          => 'headings',
				'Embedded frame missing a title'                                 => 'embeds',
				'Zoom is disabled on this page'                                  => 'viewport',
				'ARIA reference refers to an element that does not exist'        => 'aria_refs',
				'Interactive element is hidden from assistive technology but can still be focused' => 'aria_hidden_focus',
				'Clickable element is not a real button or link'                 => 'interactive',
				'Positive tabindex breaks the natural focus order'               => 'tabindex',
				'Form field is missing an autocomplete hint'                     => 'autocomplete',
				'Data table has no header cells'                                 => 'tables',
				'Table header cell is empty'                                     => 'tables',
				'Video has no caption track or transcript'                       => 'media',
				'Audio has no transcript'                                        => 'media',
				'Embedded video captions cannot be checked from the page code'   => 'media',
				'Low text contrast (from styles written in this page)'           => 'contrast',
			);
		}
		$title = (string) $title;
		if ( isset( $exact[ $title ] ) ) {
			return $exact[ $title ];
		}
		// Titles built with a variable part: accessible-name
		// findings are "<Kind> has no accessible name" and
		// "<Kind> name is only a symbol"; duplicate IDs carry
		// the id; third-party embeds carry the provider.
		foreach ( array( ' has no accessible name', ' name is only a symbol' ) as $suffix ) {
			if ( substr( $title, -strlen( $suffix ) ) === $suffix ) {
				return 'names';
			}
		}
		if ( 0 === strpos( $title, 'Duplicate id attribute:' ) ) {
			return 'duplicate_ids';
		}
		if ( 0 === strpos( $title, 'Third-party embed' ) ) {
			return 'embeds';
		}
		return 'other';
	}

	/**
	 * Group findings by check type, then by page, in
	 * catalogue order with any unmapped findings last.
	 *
	 * @param array $findings Stored findings.
	 * @return array slug => array( url => array of findings ).
	 */
	private static function group_findings( $findings ) {
		$by_type = array();
		foreach ( (array) $findings as $f ) {
			if ( ! is_array( $f ) ) {
				continue;
			}
			$slug = self::check_slug_for_title( isset( $f['title'] ) ? $f['title'] : '' );
			$url  = isset( $f['url'] ) ? (string) $f['url'] : '';
			$by_type[ $slug ][ $url ][] = $f;
		}
		$ordered = array();
		foreach ( EqualFix_Audit::check_catalogue() as $slug => $name ) {
			if ( isset( $by_type[ $slug ] ) ) {
				$ordered[ $slug ] = $by_type[ $slug ];
				unset( $by_type[ $slug ] );
			}
		}
		foreach ( $by_type as $slug => $pages ) {
			$ordered[ $slug ] = $pages;
		}
		return $ordered;
	}

	/**
	 * Issue counts per check type for the overview. The
	 * stored run-wide 'checks' summary is the authority when
	 * it exists (it counts every finding the run produced,
	 * including any beyond the stored set); otherwise the
	 * counts come from the grouped stored findings. Any
	 * unmapped ('other') findings are counted either way, so
	 * the overview never silently loses one.
	 *
	 * @param array $audit   Normalised audit (latest_audit()).
	 * @param array $grouped group_findings() output.
	 * @return array slug => count, catalogue order, 'other' last.
	 */
	private static function type_counts( $audit, $grouped ) {
		$counts = array();
		if ( ! empty( $audit['checks'] ) ) {
			foreach ( $audit['checks'] as $row ) {
				if ( is_array( $row ) && isset( $row['slug'] ) && isset( $row['findings'] ) && (int) $row['findings'] > 0 ) {
					$counts[ (string) $row['slug'] ] = (int) $row['findings'];
				}
			}
		}
		if ( empty( $counts ) ) {
			foreach ( $grouped as $slug => $pages ) {
				$n = 0;
				foreach ( $pages as $items ) {
					$n += count( $items );
				}
				if ( $n > 0 ) {
					$counts[ $slug ] = $n;
				}
			}
			return $counts;
		}
		if ( isset( $grouped['other'] ) && ! isset( $counts['other'] ) ) {
			$n = 0;
			foreach ( $grouped['other'] as $items ) {
				$n += count( $items );
			}
			if ( $n > 0 ) {
				$counts['other'] = $n;
			}
		}
		return $counts;
	}

	/**
	 * Plain-language guard for finding prose printed in this
	 * report: the one explanation that names the standard
	 * ("...that WCAG asks for...") is rendered with the plain
	 * words instead, so the client document carries no codes
	 * or jargon. Nothing else is rewritten.
	 *
	 * @param string $text Finding title or explanation.
	 * @return string
	 */
	private static function plain( $text ) {
		return str_replace( 'WCAG', __( 'the accessibility guidelines', 'equalfix' ), (string) $text );
	}

	/* ------------------------------------------------------------------ */
	/* The report itself.                                                 */
	/* ------------------------------------------------------------------ */

	/**
	 * Honest scope note (small print in the footer): what this
	 * report is and is not, in the approved claims register.
	 */
	public static function scope_note() {
		return __( 'This report comes from an automated check of the pages listed, run on the date shown. It is not a legal audit and does not guarantee compliance with any law or standard. Some issues can only be found by a person checking by hand.', 'equalfix' );
	}

	/**
	 * PDF font limitation, carried over from the Pro report:
	 * the builder prints with a built-in Latin font set, so
	 * text in other scripts is transliterated where possible
	 * and may be omitted. Stated inside the report itself.
	 */
	public static function font_note() {
		return __( 'This report is printed in a basic Latin font. Text written in other scripts, and some accented characters, may be simplified or omitted in the PDF.', 'equalfix' );
	}

	/* ------------------------------------------------------------------ */
	/* Designed layout (1.18.0).                                          */
	/* ------------------------------------------------------------------ */

	/**
	 * The brand palette, taken from the plugin's own admin
	 * CSS. Blue is the primary colour, amber (yellow) the
	 * secondary. Nothing outside this family is used.
	 *
	 * @return array name => hex.
	 */
	private static function palette() {
		return array(
			'navy'       => '#0f172a',
			'deep_navy'  => '#132a63',
			'blue'       => '#1d4ed8',
			'blue2'      => '#205fde',
			'amber'      => '#f59e0b',
			'amber_lt'   => '#fcd34d',
			'amber_dk'   => '#b45309',
			'emerald'    => '#059669',
			'coral'      => '#be123c',
			'slate'      => '#334155',
			'slate_soft' => '#64748b',
			'slate_pale' => '#94a3b8',
			'band_text'  => '#cbd5e1',
			'bg'         => '#f8fafc',
			'track'      => '#f1f5f9',
			'border'     => '#e2e8f0',
			'chip_bg'    => '#e8efff',
			'white'      => '#ffffff',
		);
	}

	/**
	 * Chart colour per check type. The eight types the
	 * approved design names have fixed colours; any other
	 * type takes the next colour from the same brand cycle,
	 * in catalogue order. 'other' is slate.
	 *
	 * @param array $slugs Slugs present, catalogue order.
	 * @return array slug => hex.
	 */
	private static function series_colors( $slugs ) {
		$fixed = array(
			'names'         => '#1d4ed8',
			'images'        => '#f59e0b',
			'labels'        => '#059669',
			'autocomplete'  => '#132a63',
			'headings'      => '#205fde',
			'embeds'        => '#be123c',
			'duplicate_ids' => '#64748b',
			'media'         => '#b45309',
		);
		$cycle = array( '#1d4ed8', '#f59e0b', '#059669', '#132a63', '#205fde', '#be123c', '#64748b', '#b45309' );
		$out   = array();
		$ci    = 0;
		foreach ( $slugs as $slug ) {
			if ( 'other' === $slug ) {
				$out[ $slug ] = '#64748b';
			} elseif ( isset( $fixed[ $slug ] ) ) {
				$out[ $slug ] = $fixed[ $slug ];
			} else {
				$out[ $slug ] = $cycle[ $ci % count( $cycle ) ];
				$ci++;
			}
		}
		return $out;
	}

	/**
	 * Counts re-ordered by size (largest first), ties in
	 * catalogue order: the order the charts and notes use.
	 *
	 * @param array $counts  slug => count.
	 * @param array $catalogue slug => label.
	 * @return array List of array( slug, count ).
	 */
	private static function ranked_counts( $counts, $catalogue ) {
		$order = array_flip( array_keys( $catalogue ) );
		$rows  = array();
		foreach ( $counts as $slug => $n ) {
			$rows[] = array(
				'slug'  => $slug,
				'count' => (int) $n,
				'ord'   => isset( $order[ $slug ] ) ? $order[ $slug ] : 99,
			);
		}
		usort(
			$rows,
			function ( $a, $b ) {
				if ( $a['count'] !== $b['count'] ) {
					return $b['count'] - $a['count'];
				}
				return $a['ord'] - $b['ord'];
			}
		);
		return $rows;
	}

	/**
	 * Build the report PDF: one document, the summary pages
	 * followed by the Fixed with EqualFix section (when the
	 * coverage model marks findings fixed) and the grouped
	 * detailed findings for what still needs attention. The
	 * 'summary' variant stops after the summary pages: it is
	 * offered only when the full report runs past four pages
	 * (the settings layer decides from full_page_count()).
	 *
	 * @param string $variant 'full' (default) or 'summary'.
	 * @return string PDF binary, or '' when no completed audit
	 *                exists to build from.
	 */
	public static function build( $variant = 'full' ) {
		$pdf = self::build_pdf( $variant );
		return null === $pdf ? '' : $pdf->render();
	}

	/**
	 * The full report's total page count, from the builder's
	 * own deterministic pagination (a real build, never an
	 * estimate from finding counts). The settings layer uses
	 * it to decide whether the download block shows one
	 * button or two. 0 when no report can be built.
	 *
	 * @return int
	 */
	public static function full_page_count() {
		$pdf = self::build_pdf( 'full' );
		return null === $pdf ? 0 : $pdf->page_count();
	}

	/**
	 * Build the report into a PDF writer (build() renders
	 * it; full_page_count() counts its pages).
	 *
	 * @param string $variant 'full' or 'summary'.
	 * @return EqualFix_PDF|null Null when no completed audit
	 *                           exists to build from.
	 */
	private static function build_pdf( $variant = 'full' ) {
		$audit = self::latest_audit();
		if ( null === $audit ) {
			return null;
		}
		$avail = self::availability();
		if ( empty( $avail['available'] ) ) {
			return null;
		}
		$findings     = $audit['findings'];
		$partition    = self::fixed_partition( $audit );
		$fixed        = $partition['fixed'];
		$remaining    = $partition['remaining'];
		$grouped      = self::group_findings( $findings );
		$catalogue    = EqualFix_Audit::check_catalogue();
		// The unified counting model (1.24.0, item 1): the
		// headline everywhere is the DISTINCT problem count.
		// The per-type figures come from the finish-time
		// type totals (type_stats), the single source both
		// tables below read; the stored 'total' is the
		// OCCURRENCE count and survives only as labelled
		// secondary figures (the progress line's stored/total
		// wording, and the one labelled line under the stat
		// cards). Up to 1.23.0 this builder headlined the
		// occurrence total while the Overview headlined
		// problems, so the same scan printed two different
		// "totals" (ET-049), and its two tables read two
		// different sources and contradicted each other
		// (ET-050).
		$raw    = get_option( 'equalfix_audit_results', null );
		$stats  = array();
		$tier   = array( 'problems' => 0, 'error' => 0, 'warning' => 0 );
		if ( is_array( $raw ) && class_exists( 'EqualFix_Settings' ) && method_exists( 'EqualFix_Settings', 'type_stats' ) ) {
			$stats = EqualFix_Settings::type_stats( $raw );
			$tier  = EqualFix_Settings::problem_tier_counts( $raw );
		}
		$total = (int) $audit['total']; // Occurrences.
		if ( ! empty( $stats ) ) {
			// Summary counts in PROBLEMS, catalogue order
			// with 'other' last (the shipped type_counts
			// ordering behaviour, kept).
			$by_problems = array();
			foreach ( $stats as $slug => $row ) {
				if ( is_array( $row ) && (int) $row['problems'] > 0 ) {
					$by_problems[ (string) $slug ] = (int) $row['problems'];
				}
			}
			$counts = array();
			foreach ( $catalogue as $slug => $name ) {
				if ( isset( $by_problems[ $slug ] ) ) {
					$counts[ $slug ] = $by_problems[ $slug ];
					unset( $by_problems[ $slug ] );
				}
			}
			foreach ( $by_problems as $slug => $n ) {
				$counts[ $slug ] = $n;
			}
			// Checks passed: catalogue checks that produced
			// nothing at all. Occurrences decide: a check
			// whose findings were all dismissed still ran
			// and found things, so it did not pass.
			$hit = 0;
			foreach ( $stats as $slug => $row ) {
				if ( isset( $catalogue[ $slug ] ) && is_array( $row ) && ( (int) $row['occurrences'] > 0 || (int) $row['problems'] > 0 ) ) {
					$hit++;
				}
			}
			$passed = count( $catalogue ) - $hit;
		} else {
			// The settings layer is unavailable (never in
			// the shipped plugin, where both classes load
			// together): fall back to the pre-1.24.0
			// counting so the document still builds.
			$counts         = self::type_counts( $audit, $grouped );
			$tier['problems'] = array_sum( $counts );
			$tier['error']    = $tier['problems'];
			$hit = 0;
			foreach ( $counts as $slug => $n ) {
				if ( isset( $catalogue[ $slug ] ) && $n > 0 ) {
					$hit++;
				}
			}
			$passed = count( $catalogue ) - $hit;
		}
		$problems_total = (int) $tier['problems'];
		$ranked         = self::ranked_counts( $counts, $catalogue );
		$colors         = self::series_colors( array_keys( $counts ) );
		$warning_slugs  = self::slug_warning_map( $findings, $stats );
		$wall           = ! empty( $audit['wall'] );
		// Checks that ran on at least one page (the wall
		// document's fourth card: a run count, never a pass
		// claim).
		$checks_run = 0;
		foreach ( (array) $audit['checks'] as $row ) {
			if ( is_array( $row ) && isset( $row['slug'] ) && isset( $catalogue[ $row['slug'] ] ) && isset( $row['pages'] ) && (int) $row['pages'] > 0 ) {
				$checks_run++;
			}
		}

		$check_ts = '' !== $audit['time'] ? strtotime( $audit['time'] ) : false;
		$date     = false !== $check_ts ? date_i18n( get_option( 'date_format' ), $check_ts ) : $audit['time'];
		$site     = trim( (string) get_bloginfo( 'name' ) );
		$home     = home_url( '/' );

		$pdf = new EqualFix_PDF();
		$pdf->add_page();

		self::layout_band( $pdf, $site, $date );
		self::layout_title( $pdf, $site, $home );
		if ( $wall ) {
			self::layout_wall_banner( $pdf );
		}
		self::layout_stats( $pdf, (int) $tier['error'], (int) $audit['pages_scanned'], count( $counts ), $passed, count( $catalogue ), $wall, (int) $tier['warning'], $total, $problems_total, $checks_run );
		if ( ! empty( $fixed ) ) {
			self::layout_progress( $pdf, count( $fixed ), count( $findings ), $total, count( $remaining ) );
		}

		if ( $problems_total > 0 && ! empty( $ranked ) ) {
			self::layout_charts( $pdf, $ranked, $problems_total, $catalogue, $colors );
			self::layout_notes( $pdf, $ranked, $colors );
			self::layout_table( $pdf, $ranked, $problems_total, $catalogue, $colors, $warning_slugs );
		} elseif ( $wall ) {
			// A wall document never prints the clean-result
			// line: the site was not really read, so "found
			// nothing" would be a false claim (ET-045).
			$p = self::palette();
			$pdf->draw_text( __( 'The check could not read the real pages of this site, so there are no findings to list. That is not the same as the site having no problems.', 'equalfix' ), EqualFix_PDF::MARGIN, $pdf->cursor() - 4, 10.5, 'F1', $p['slate'] );
			$pdf->set_cursor( $pdf->cursor() - 30 );
		} elseif ( $total > 0 ) {
			// Problems were found (occurrences exist) but
			// none stand in the headline: every one was
			// dismissed by the owner. Never print the
			// clean-result line over a non-empty check.
			$p = self::palette();
			$pdf->draw_text( __( 'Every problem this check found has been reviewed and dismissed.', 'equalfix' ), EqualFix_PDF::MARGIN, $pdf->cursor() - 4, 10.5, 'F1', $p['slate'] );
			$pdf->set_cursor( $pdf->cursor() - 30 );
		} else {
			$p = self::palette();
			$pdf->draw_text( __( 'The check found no issues in the areas it covers.', 'equalfix' ), EqualFix_PDF::MARGIN, $pdf->cursor() - 4, 10.5, 'F1', $p['slate'] );
			$pdf->set_cursor( $pdf->cursor() - 30 );
		}
		self::layout_about( $pdf );

		if ( 'summary' !== $variant ) {
			if ( ! empty( $fixed ) ) {
				self::layout_details( $pdf, self::group_findings( $fixed ), $audit, $catalogue, $colors, $stats, 'fixed', false );
			}
			if ( ! empty( $remaining ) ) {
				self::layout_details( $pdf, self::group_findings( $remaining ), $audit, $catalogue, $colors, $stats, 'open', empty( $fixed ) );
			}
		}

		self::stamp_footers( $pdf );
		return $pdf;
	}

	/**
	 * The page-1 progress line under the stat cards, drawn
	 * only when the coverage model marks findings fixed:
	 * how many of the check's issues EqualFix is fixing and
	 * how many still need attention. The two counts are the
	 * fixed partition of the stored findings, so they always
	 * add back up to the stored findings the report lists;
	 * when the check found more issues than are stored (the
	 * 300-finding storage cap), the line speaks of the
	 * issues listed in the report instead.
	 *
	 * @param EqualFix_PDF $pdf        Writer.
	 * @param int          $fixed_n    Findings EqualFix is fixing.
	 * @param int          $stored_n   Stored findings in total.
	 * @param int          $total      True issue total of the check.
	 * @param int          $remaining_n Findings still needing attention.
	 */
	private static function layout_progress( $pdf, $fixed_n, $stored_n, $total, $remaining_n ) {
		$p    = self::palette();
		$left = EqualFix_PDF::MARGIN;
		$y    = $pdf->cursor();
		if ( $total === $stored_n ) {
			$text = sprintf(
				/* translators: %1$d: issues EqualFix is fixing, %2$d: issues found in the check, %3$d: issues still to fix */
				__( 'EqualFix is fixing %1$d of the %2$d issues found in this check. %3$d still to fix.', 'equalfix' ),
				$fixed_n,
				$stored_n,
				$remaining_n
			);
		} else {
			$text = sprintf(
				/* translators: %1$d: issues EqualFix is fixing, %2$d: issues listed in the report, %3$d: issues still to fix */
				__( 'EqualFix is fixing %1$d of the %2$d issues listed in this report. %3$d of them still to fix.', 'equalfix' ),
				$fixed_n,
				$stored_n,
				$remaining_n
			);
		}
		$pdf->draw_circle( $left + 3, $y + 2.5, 3, $p['emerald'] );
		$size = $pdf->fit_size( $text, 9.5, EqualFix_PDF::PAGE_W - 2 * EqualFix_PDF::MARGIN - 12 );
		$pdf->draw_text( $text, $left + 11, $y, $size, 'F2', $p['slate'] );
		$pdf->set_cursor( $y - 16 );
	}

	/**
	 * Page 1 header band: navy block with the real EqualFix
	 * logo, the wordmark, and the site / date block. The
	 * logo and wordmark area links to equalfix.com.
	 *
	 * @param EqualFix_PDF $pdf  Writer.
	 * @param string       $site Site name.
	 * @param string       $date Check date, formatted.
	 */
	private static function layout_band( $pdf, $site, $date ) {
		$p    = self::palette();
		$left = EqualFix_PDF::MARGIN;
		$top  = $pdf->cursor();
		$h    = 66;
		$bot  = $top - $h;
		$pdf->draw_rect( $left, $bot, EqualFix_PDF::PAGE_W - 2 * EqualFix_PDF::MARGIN, $h, $p['navy'], null, 10 );

		// The real logo, pre-composited onto the band navy
		// (assets/e-logo-band.jpg) so it embeds as a plain
		// JPEG with no alpha handling. The resized RGBA
		// original ships alongside it as assets/e-logo.png.
		$logo = dirname( __DIR__ ) . '/assets/e-logo-band.jpg';
		if ( is_readable( $logo ) ) {
			$size = @getimagesize( $logo ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( is_array( $size ) && $size[0] > 0 && $size[1] > 0 ) {
				$bytes = file_get_contents( $logo ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
				if ( false !== $bytes && '' !== $bytes ) {
					$idx    = $pdf->add_image_jpeg( $bytes, $size[0], $size[1] );
					$logo_h = 40;
					$logo_w = $logo_h * $size[0] / $size[1];
					$pdf->draw_image( $idx, $left + 14, $bot + ( $h - $logo_h ) / 2, $logo_w, $logo_h );
				}
			}
		}
		$wx = $left + 62;
		$pdf->draw_text( 'EqualFix', $wx, $bot + 40, 17, 'F2', $p['white'] );
		$pdf->draw_text( __( 'ACCESSIBILITY AUDIT', 'equalfix' ), $wx, $bot + 24, 7.5, 'F2', $p['amber_lt'] );

		$rx = EqualFix_PDF::PAGE_W - EqualFix_PDF::MARGIN - 14;
		$pdf->draw_text( __( 'Client report', 'equalfix' ), $rx, $bot + 46, 10.5, 'F2', $p['white'], 'right' );
		if ( '' !== $site ) {
			$ss = $pdf->fit_size( $site, 8.5, 190 );
			$pdf->draw_text( $site, $rx, $bot + 32, $ss, 'F1', $p['band_text'], 'right' );
		}
		$pdf->draw_text( sprintf( /* translators: %s: date of the check */ __( 'Date of check: %s', 'equalfix' ), $date ), $rx, $bot + 19, 8.5, 'F1', $p['band_text'], 'right' );

		// The logo and wordmark area is a link to the website.
		$pdf->add_link( $left, $bot, $left + 280, $top, 'https://equalfix.com/' );
		$pdf->set_cursor( $bot - 20 );
	}

	/**
	 * Title and prepared-for line under the band.
	 *
	 * @param EqualFix_PDF $pdf  Writer.
	 * @param string       $site Site name.
	 * @param string       $home Home URL.
	 */
	private static function layout_title( $pdf, $site, $home ) {
		$p    = self::palette();
		$left = EqualFix_PDF::MARGIN;
		$y    = $pdf->cursor();
		$pdf->draw_text( __( 'Your website accessibility audit', 'equalfix' ), $left, $y, 21, 'F2', $p['navy'] );
		$y -= 20;
		$parts = array(
			array( __( 'Prepared for ', 'equalfix' ), 'F1', $p['slate_soft'] ),
			array( '' !== $site ? $site : $home, 'F2', $p['slate'] ),
			array( __( '    Web address: ', 'equalfix' ), 'F1', $p['slate_soft'] ),
			array( $home, 'F2', $p['slate'] ),
			array( __( '    Generated by the EqualFix plugin', 'equalfix' ), 'F1', $p['slate_soft'] ),
		);
		$avail = EqualFix_PDF::PAGE_W - 2 * EqualFix_PDF::MARGIN;
		// The parts are tiled edge to edge, so each part is
		// given the width it will actually occupy in a
		// reader: the writer measures with the shared
		// Helvetica metrics, but readers substitute the
		// built-in bold font with faces that run wider than
		// those metrics (a long bold web address measured
		// about 9% wider in a real render, enough to run
		// into the "Generated by" text). Bold parts are
		// therefore tiled and fitted with a tenth of
		// headroom, and the line is fitted against the
		// widened total.
		$advance = function ( $part, $size ) use ( $pdf ) {
			$w = $pdf->text_width( $part[0], $size );
			return 'F2' === $part[1] ? $w * 1.1 : $w;
		};
		$line_w  = function ( $parts, $size ) use ( $advance ) {
			$t = 0;
			foreach ( $parts as $part ) {
				$t += $advance( $part, $size );
			}
			return $t;
		};
		$size = 9.5;
		while ( $size > 6 && $line_w( $parts, $size ) > $avail ) {
			$size -= 0.5;
		}
		if ( $line_w( $parts, $size ) > $avail ) {
			// Even the smallest size cannot fit the line:
			// the web address, then the site name, gets
			// only the room that is actually left, cut
			// short with "...", so the closing part always
			// sits clear.
			$shorten = function ( $text, $budget, $size ) use ( $pdf ) {
				if ( $budget <= 0 ) {
					return '...';
				}
				$dots = $pdf->text_width( '...', $size ) * 1.1;
				$keep = strlen( $text );
				while ( $keep > 0 && $pdf->text_width( substr( $text, 0, $keep ), $size ) * 1.1 + $dots > $budget ) {
					$keep--;
				}
				return substr( $text, 0, $keep ) . '...';
			};
			foreach ( array( 3, 1 ) as $idx ) {
				if ( $line_w( $parts, $size ) <= $avail ) {
					break;
				}
				$others         = $line_w( $parts, $size ) - $advance( $parts[ $idx ], $size );
				$parts[ $idx ][0] = $shorten( $parts[ $idx ][0], $avail - $others, $size );
			}
		}
		$x = $left;
		foreach ( $parts as $part ) {
			$pdf->draw_text( $part[0], $x, $y, $size, $part[1], $part[2] );
			$x += $advance( $part, $size );
		}
		$pdf->set_cursor( $y - 24 );
	}

	/**
	 * Which check types are warning tier (1.24.0): a type
	 * counts as warning tier for labelling when every
	 * finding of that type is a warning-group finding. For
	 * a type with no stored findings (its findings fell
	 * outside the stored set), the fallback is the static
	 * truth below: the types whose ONLY job groups are
	 * warning groups (contrast; aria-hidden-focus; the
	 * media groups). Mixed types (images, names) are never
	 * labelled warning wholesale.
	 *
	 * @param array $findings Stored findings.
	 * @param array $stats    type_stats table (for the fallback's slug set).
	 * @return array slug => bool
	 */
	private static function slug_warning_map( $findings, $stats ) {
		$map = array();
		if ( ! class_exists( 'EqualFix_Settings' ) || ! method_exists( 'EqualFix_Settings', 'finding_group' ) ) {
			return $map;
		}
		$seen = array(); // slug => array( warning seen, error seen ).
		foreach ( (array) $findings as $f ) {
			if ( ! is_array( $f ) ) {
				continue;
			}
			$slug = self::check_slug_for_title( isset( $f['title'] ) ? $f['title'] : '' );
			if ( ! isset( $seen[ $slug ] ) ) {
				$seen[ $slug ] = array( false, false );
			}
			if ( EqualFix_Settings::is_warning_group( EqualFix_Settings::finding_group( $f ) ) ) {
				$seen[ $slug ][0] = true;
			} else {
				$seen[ $slug ][1] = true;
			}
		}
		foreach ( $seen as $slug => $flags ) {
			$map[ $slug ] = $flags[0] && ! $flags[1];
		}
		$pure_warning = array( 'contrast' => true, 'aria_hidden_focus' => true, 'media' => true );
		foreach ( (array) $stats as $slug => $row ) {
			if ( ! isset( $map[ $slug ] ) && isset( $pure_warning[ $slug ] ) ) {
				$map[ $slug ] = true;
			}
		}
		return $map;
	}

	/**
	 * The "Scan limited" banner (1.24.0, ET-045): page 1 of
	 * a wall audit's report, naming plainly that the site
	 * showed the checker the same page repeatedly, so the
	 * real pages were never read. A wall document carries
	 * this label instead of any clean-result claim.
	 *
	 * @param EqualFix_PDF $pdf Writer.
	 */
	private static function layout_wall_banner( $pdf ) {
		$p    = self::palette();
		$left = EqualFix_PDF::MARGIN;
		$w    = EqualFix_PDF::PAGE_W - 2 * EqualFix_PDF::MARGIN;
		$text = __( 'This site showed the checker the same page again and again, so the check could not see the real pages. The findings in this report come from the repeated page the site showed the checker.', 'equalfix' );
		$lines = $pdf->wrap_text( $text, 9, $w - 24 );
		$h     = 34 + count( $lines ) * 12;
		$pdf->need( $h + 12 );
		$top = $pdf->cursor();
		$bot = $top - $h;
		$pdf->draw_rect( $left, $bot, $w, $h, $p['bg'], $p['border'], 8 );
		$pdf->draw_text( __( 'SCAN LIMITED', 'equalfix' ), $left + 12, $top - 18, 9, 'F2', $p['navy'] );
		$y = $top - 33;
		foreach ( $lines as $line ) {
			$pdf->draw_text( $line, $left + 12, $y, 9, 'F1', $p['slate'] );
			$y -= 12;
		}
		$pdf->set_cursor( $bot - 14 );
	}

	/**
	 * The four stat cards (1.24.0: the first card is the
	 * ERROR-TIER problem count, the headline unit; warning
	 * problems and the occurrence total appear as labelled
	 * lines under the cards, never as competing headlines).
	 * In a wall ("Scan limited") document the fourth card
	 * shows how many checks RAN: no checks-passed figure
	 * appears anywhere in that document (ET-045).
	 *
	 * @param EqualFix_PDF $pdf        Writer.
	 * @param int          $problems   Error-tier problems (headline).
	 * @param int          $pages      Pages checked.
	 * @param int          $types      Types with problems.
	 * @param int          $passed     Catalogue checks with no findings.
	 * @param int          $checks     Catalogue check count.
	 * @param bool         $wall       Wall audit: scan-limited document.
	 * @param int          $warnings   Warning-tier problems.
	 * @param int          $occurrences True occurrence total of the run.
	 * @param int          $problems_total Problems in both tiers.
	 * @param int          $checks_run Catalogue checks that ran on a page.
	 */
	private static function layout_stats( $pdf, $problems, $pages, $types, $passed, $checks, $wall = false, $warnings = 0, $occurrences = 0, $problems_total = 0, $checks_run = 0 ) {
		$p     = self::palette();
		$left  = EqualFix_PDF::MARGIN;
		$top   = $pdf->cursor();
		$h     = 64;
		$bot   = $top - $h;
		$w     = 120;
		$gap   = 8;
		if ( $wall ) {
			$fourth = array( (string) $checks_run, __( 'Checks run', 'equalfix' ), false, $p['navy'] );
		} else {
			$fourth = array( sprintf( /* translators: %1$d: checks passed, %2$d: checks in total */ __( '%1$d of %2$d', 'equalfix' ), $passed, $checks ), __( 'Checks passed', 'equalfix' ), false, $p['emerald'] );
		}
		$cards = array(
			array( (string) $problems, __( 'Problems to fix', 'equalfix' ), true, $p['amber_lt'] ),
			array( (string) $pages, __( 'Pages checked', 'equalfix' ), false, $p['navy'] ),
			array( (string) $types, __( 'Types of problem', 'equalfix' ), false, $p['navy'] ),
			$fourth,
		);
		foreach ( $cards as $i => $card ) {
			$x = $left + $i * ( $w + $gap );
			if ( $card[2] ) {
				$pdf->draw_rect( $x, $bot, $w, $h, $p['navy'], null, 8 );
			} else {
				$pdf->draw_rect( $x, $bot, $w, $h, $p['bg'], $p['border'], 8 );
			}
			$ns = $pdf->fit_size( $card[0], 23, $w - 16 );
			$pdf->draw_text( $card[0], $x + 10, $bot + 38, $ns, 'F2', $card[3] );
			$lines = $pdf->wrap_text( strtoupper( $card[1] ), 6.8, $w - 18 );
			$ly    = $bot + 22;
			foreach ( array_slice( $lines, 0, 2 ) as $line ) {
				$pdf->draw_text( $line, $x + 10, $ly, 6.8, 'F2', $card[2] ? $p['band_text'] : $p['slate_soft'] );
				$ly -= 9;
			}
		}
		$cursor = $bot - 18;
		if ( $warnings > 0 ) {
			$pdf->draw_text( sprintf( /* translators: %d: warning-tier problems */ _n( '%d warning to review', '%d warnings to review', $warnings, 'equalfix' ), $warnings ), $left, $cursor + 4, 9, 'F1', $p['slate'] );
			$cursor -= 13;
		}
		if ( ! $wall && $problems_total > 0 && $occurrences > $problems_total ) {
			// The ONE labelled occurrence figure in the
			// summary area: the word attached to it is
			// "times", never "issues" or "problems".
			$pdf->draw_text( sprintf( /* translators: %d: times the problems were found in total */ __( 'These problems were found %d times in total across the pages checked.', 'equalfix' ), $occurrences ), $left, $cursor + 4, 9, 'F1', $p['slate_soft'] );
			$cursor -= 13;
		}
		$pdf->set_cursor( $cursor );
	}

	/**
	 * The charts row: "Issues by type" bars and the "Share
	 * of issues" donut, in matching cards.
	 *
	 * @param EqualFix_PDF $pdf       Writer.
	 * @param array        $ranked    Ranked counts.
	 * @param int          $total     True issue total.
	 * @param array        $catalogue slug => label.
	 * @param array        $colors    slug => hex.
	 */
	private static function layout_charts( $pdf, $ranked, $total, $catalogue, $colors ) {
		$p     = self::palette();
		$left  = EqualFix_PDF::MARGIN;
		$max   = $ranked[0]['count'];
		// Bar rows first: label wraps to at most two lines.
		$rows  = array();
		$rows_h = 0;
		foreach ( $ranked as $row ) {
			$label  = isset( $catalogue[ $row['slug'] ] ) ? $catalogue[ $row['slug'] ] : __( 'Other issues', 'equalfix' );
			$lines  = array_slice( $pdf->wrap_text( $label, 7.8, 120 ), 0, 2 );
			$row_h  = max( 16, count( $lines ) * 9.5 + 5 );
			$rows[] = array( $row, $lines, $row_h );
			$rows_h += $row_h;
		}
		// Legend entries, composed now because their height
		// is one of the claims on the card height: the four
		// largest types, then the rest as one.
		$legend = array_slice( $ranked, 0, 4 );
		$rest   = 0;
		foreach ( array_slice( $ranked, 4 ) as $row ) {
			$rest += $row['count'];
		}
		$names = self::type_names();
		// The approved design's legend uses the shortest
		// names ("Names", not "Buttons and links").
		$names['names'] = __( 'Names', 'equalfix' );
		$legend_rows = array();
		foreach ( $legend as $row ) {
			$label         = isset( $names[ $row['slug'] ] ) ? $names[ $row['slug'] ] : __( 'Other issues', 'equalfix' );
			$legend_rows[] = array( $colors[ $row['slug'] ], $label, $row['count'] );
		}
		if ( $rest > 0 ) {
			$legend_rows[] = array( $p['slate_pale'], __( 'All other types', 'equalfix' ), $rest );
		}
		$legend_h = 0;
		foreach ( $legend_rows as $i => $lr ) {
			$text              = sprintf( /* translators: %1$s: type name, %2$d: share percent */ __( '%1$s, %2$d%%', 'equalfix' ), $lr[1], (int) round( 100 * $lr[2] / $total ) );
			$lines             = array_slice( $pdf->wrap_text( $text, 7.8, 76 ), 0, 2 );
			$legend_rows[ $i ] = array( $lr[0], $lines );
			$legend_h         += count( $lines ) * 9.5 + 4.5;
		}
		// The cards' height is set by whichever side needs
		// more room: the bar rows, the legend (which starts
		// 46 below the card top), or the donut, whose fixed
		// diameter needs its full height below the heading
		// plus padding top and bottom (31 + 76 + 9 = 116).
		// With few types the bar side is short, and the
		// donut used to be centred on the whole card, so it
		// covered the heading and spilled past the bottom.
		$card_h = max( 16 + 15 + $rows_h + 10, 46 + $legend_h + 8, 116 );
		if ( $pdf->cursor() - $card_h < EqualFix_PDF::MARGIN + 30 ) {
			$pdf->add_page();
		}
		$top = $pdf->cursor();
		$bot = $top - $card_h;
		// Bars card.
		$pdf->draw_rect( $left, $bot, 296, $card_h, $p['white'], $p['border'], 8 );
		$pdf->draw_text( __( 'PROBLEMS BY TYPE', 'equalfix' ), $left + 14, $top - 20, 8.5, 'F2', $p['navy'] );
		$ry = $top - 34;
		foreach ( $rows as $r ) {
			list( $row, $lines, $row_h ) = $r;
			$ly = $ry - 8;
			foreach ( $lines as $line ) {
				$pdf->draw_text( $line, $left + 132, $ly, 7.8, 'F1', $p['slate'], 'right' );
				$ly -= 9.5;
			}
			$track_y = $ry - 12.5;
			$pdf->draw_rect( $left + 138, $track_y, 112, 9, $p['track'], null, 4.5 );
			$fw = max( 4, 112 * $row['count'] / $max );
			$pdf->draw_rect( $left + 138, $track_y, $fw, 9, $colors[ $row['slug'] ], null, 4.5 );
			$pdf->draw_text( (string) $row['count'], $left + 256, $ry - 5.5, 9.5, 'F2', $p['navy'] );
			$ry -= $row_h;
		}
		// Donut card.
		$dx = $left + 304;
		$pdf->draw_rect( $dx, $bot, 200, $card_h, $p['white'], $p['border'], 8 );
		$pdf->draw_text( __( 'SHARE OF PROBLEMS', 'equalfix' ), $dx + 14, $top - 20, 8.5, 'F2', $p['navy'] );
		$cx = $dx + 56;
		// Centred in the space below the heading (the
		// heading zone is 31, the bottom padding 6), so the
		// donut never reaches the heading or the card edge.
		$cy = $bot + ( $card_h - 25 ) / 2;
		$a  = 90.0;
		foreach ( $ranked as $row ) {
			$sweep = 360.0 * $row['count'] / $total;
			if ( $sweep > 0.05 ) {
				$pdf->draw_sector( $cx, $cy, 38, 23, $a, $a - $sweep, $colors[ $row['slug'] ] );
			}
			$a -= $sweep;
		}
		$pdf->draw_text( (string) $total, $cx, $cy + 1, 15, 'F2', $p['navy'], 'center' );
		$pdf->draw_text( __( 'problems', 'equalfix' ), $cx, $cy - 11, 7.5, 'F1', $p['slate_soft'], 'center' );
		$ly = $top - 46;
		foreach ( $legend_rows as $lr ) {
			$ly = self::legend_lines( $pdf, $dx + 106, $ly, $lr[0], $lr[1] );
		}
		$pdf->set_cursor( $bot - 18 );
	}

	/**
	 * One donut legend row, drawn from the lines the
	 * layout measured when it sized the card; returns
	 * the next row's top.
	 *
	 * @param EqualFix_PDF $pdf   Writer.
	 * @param float        $x     Left edge.
	 * @param float        $top   Row top.
	 * @param string       $color Dot colour.
	 * @param array        $lines Wrapped label lines.
	 * @return float
	 */
	private static function legend_lines( $pdf, $x, $top, $color, $lines ) {
		$p = self::palette();
		$pdf->draw_rect( $x, $top - 7, 6, 6, $color, null, 1.5 );
		$ly = $top - 6;
		foreach ( $lines as $line ) {
			$pdf->draw_text( $line, $x + 10, $ly, 7.8, 'F1', $p['slate'] );
			$ly -= 9.5;
		}
		return $top - ( count( $lines ) * 9.5 + 4.5 );
	}

	/**
	 * The gentle-note cards, two per row, flowing across
	 * pages. When the section continues on a new page the
	 * heading says so, as in the approved design.
	 *
	 * @param EqualFix_PDF $pdf    Writer.
	 * @param array        $ranked Ranked counts.
	 * @param array        $colors slug => hex.
	 */
	private static function layout_notes( $pdf, $ranked, $colors ) {
		$p     = self::palette();
		$names = self::type_names();
		$notes = self::type_notes();
		$items = array();
		foreach ( $ranked as $row ) {
			if ( isset( $notes[ $row['slug'] ] ) && isset( $names[ $row['slug'] ] ) ) {
				$items[] = $row['slug'];
			}
		}
		if ( empty( $items ) ) {
			return;
		}
		$left = EqualFix_PDF::MARGIN;
		$pdf->draw_text( __( 'What these issues can mean', 'equalfix' ), $left, $pdf->cursor(), 12.5, 'F2', $p['navy'] );
		$pdf->draw_text( __( 'A short, plain note on each type of issue found in this check.', 'equalfix' ), $left, $pdf->cursor() - 14, 8.5, 'F1', $p['slate_soft'] );
		$pdf->set_cursor( $pdf->cursor() - 28 );

		$continued = false;
		$i         = 0;
		while ( $i < count( $items ) ) {
			$pair = array_slice( $items, $i, 2 );
			// Measure both cards in the row.
			$cards = array();
			$row_h = 0;
			foreach ( $pair as $slug ) {
				$lines   = $pdf->wrap_text( $notes[ $slug ], 8.6, 216 );
				$h       = 12 + 13 + count( $lines ) * 11.5 + 9;
				$cards[] = array( $slug, $lines, $h );
				$row_h   = max( $row_h, $h );
			}
			if ( $pdf->need( $row_h + 10 ) ) {
				if ( ! $continued ) {
					$pdf->draw_text( __( 'What these issues can mean, continued', 'equalfix' ), $left, $pdf->cursor(), 12.5, 'F2', $p['navy'] );
					$pdf->set_cursor( $pdf->cursor() - 26 );
					$continued = true;
					continue; // Re-measure the row on the new page.
				}
			}
			$top = $pdf->cursor();
			$bot = $top - $row_h;
			foreach ( $cards as $j => $card ) {
				list( $slug, $lines ) = $card;
				$x = $left + $j * ( 246 + 12 );
				$pdf->draw_rect( $x, $bot, 246, $row_h, $p['bg'], $p['border'], 6 );
				$pdf->draw_rect( $x + 0.5, $bot + 3, 4, $row_h - 6, $colors[ $slug ], null, 2 );
				$pdf->draw_text( $names[ $slug ], $x + 14, $top - 17, 9.5, 'F2', $p['navy'] );
				$ly = $top - 31;
				foreach ( $lines as $line ) {
					$pdf->draw_text( $line, $x + 14, $ly, 8.6, 'F1', $p['slate_soft'] );
					$ly -= 11.5;
				}
			}
			$pdf->set_cursor( $bot - 10 );
			$i += 2;
		}
		$pdf->set_cursor( $pdf->cursor() - 6 );
	}

	/**
	 * "The full picture" summary table.
	 *
	 * @param EqualFix_PDF $pdf       Writer.
	 * @param array        $ranked    Ranked counts.
	 * @param int          $total     True issue total.
	 * @param array        $catalogue slug => label.
	 * @param array        $colors    slug => hex.
	 */
	private static function layout_table( $pdf, $ranked, $total, $catalogue, $colors, $warning_slugs = array() ) {
		$p    = self::palette();
		$left = EqualFix_PDF::MARGIN;
		$max  = $ranked[0]['count'];
		$pdf->need( 60 );
		$pdf->draw_text( __( 'The full picture', 'equalfix' ), $left, $pdf->cursor(), 12.5, 'F2', $p['navy'] );
		$pdf->set_cursor( $pdf->cursor() - 16 );
		$header = function () use ( $pdf, $p, $left ) {
			$y = $pdf->cursor();
			$pdf->draw_text( __( 'TYPE OF PROBLEM', 'equalfix' ), $left + 4, $y - 8, 7.3, 'F2', $p['slate_soft'] );
			$pdf->draw_text( __( 'PROBLEMS', 'equalfix' ), $left + 276, $y - 8, 7.3, 'F2', $p['slate_soft'] );
			$pdf->draw_text( __( 'SHARE', 'equalfix' ), $left + 326, $y - 8, 7.3, 'F2', $p['slate_soft'] );
			$pdf->draw_rect( $left, $y - 13, EqualFix_PDF::PAGE_W - 2 * EqualFix_PDF::MARGIN, 1.3, $p['navy'] );
			$pdf->set_cursor( $y - 20 );
		};
		$header();
		foreach ( $ranked as $row ) {
			if ( $pdf->need( 17 ) ) {
				$header();
			}
			$top   = $pdf->cursor();
			$label = isset( $catalogue[ $row['slug'] ] ) ? $catalogue[ $row['slug'] ] : __( 'Other issues', 'equalfix' );
			if ( ! empty( $warning_slugs[ $row['slug'] ] ) ) {
				// Warning-tier rows carry the word, so the
				// table never presents a judgement call in
				// the same register as a definite problem.
				$label .= ' ' . __( '(warning)', 'equalfix' );
			}
			$ls    = $pdf->fit_size( $label, 9.3, 262 );
			$pdf->draw_text( $label, $left + 4, $top - 12, $ls, 'F1', $p['slate'] );
			$pdf->draw_text( (string) $row['count'], $left + 276, $top - 12, 9.3, 'F2', $p['navy'] );
			$pdf->draw_text( (int) round( 100 * $row['count'] / $total ) . '%', $left + 326, $top - 12, 9.3, 'F1', $p['slate'] );
			$pdf->draw_rect( $left + 376, $top - 14.5, 110, 6.5, $p['track'], null, 3 );
			$pdf->draw_rect( $left + 376, $top - 14.5, max( 3.5, 110 * $row['count'] / $max ), 6.5, $colors[ $row['slug'] ], null, 3 );
			$pdf->draw_rect( $left, $top - 17, EqualFix_PDF::PAGE_W - 2 * EqualFix_PDF::MARGIN, 0.6, $p['border'] );
			$pdf->set_cursor( $top - 17 );
		}
		$pdf->set_cursor( $pdf->cursor() - 16 );
	}

	/**
	 * The navy "About this report" box: what EqualFix does,
	 * the honest scope note, the font note, and a closing
	 * line linking to the website.
	 *
	 * @param EqualFix_PDF $pdf Writer.
	 */
	private static function layout_about( $pdf ) {
		$p     = self::palette();
		$left  = EqualFix_PDF::MARGIN;
		$w     = EqualFix_PDF::PAGE_W - 2 * EqualFix_PDF::MARGIN;
		$paras = array(
			__( 'EqualFix finds accessibility issues on WordPress sites and fixes many of them automatically in the pages as they load, with the rest listed for a person to review.', 'equalfix' ),
			self::scope_note(),
			self::font_note(),
		);
		$wrapped = array();
		$lines_n = 0;
		foreach ( $paras as $para ) {
			$lines     = $pdf->wrap_text( $para, 8.8, $w - 32 );
			$wrapped[] = $lines;
			$lines_n  += count( $lines );
		}
		$box_h = 18 + 15 + $lines_n * 12.5 + ( count( $paras ) - 1 ) * 5 + 20 + 14;
		$pdf->need( $box_h );
		$top = $pdf->cursor();
		$bot = $top - $box_h;
		$pdf->draw_rect( $left, $bot, $w, $box_h, $p['navy'], null, 9 );
		$pdf->draw_text( __( 'ABOUT THIS REPORT', 'equalfix' ), $left + 16, $top - 21, 8.5, 'F2', $p['amber_lt'] );
		$y = $top - 38;
		foreach ( $wrapped as $lines ) {
			foreach ( $lines as $line ) {
				$pdf->draw_text( $line, $left + 16, $y, 8.8, 'F1', $p['band_text'] );
				$y -= 12.5;
			}
			$y -= 5;
		}
		$y += 1;
		$pre  = __( 'Learn more at ', 'equalfix' );
		$url  = 'equalfix.com';
		$x    = $left + 16;
		$x   += $pdf->draw_text( $pre, $x, $y, 8.8, 'F1', $p['band_text'] );
		$uw   = $pdf->draw_text( $url, $x, $y, 8.8, 'F2', $p['amber_lt'] );
		$pdf->add_link( $x - 1, $y - 2.5, $x + $uw + 1, $y + 9.5, 'https://equalfix.com/' );
		$pdf->set_cursor( $bot - 18 );
	}

	/**
	 * The detailed findings pages: grouped by type, and
	 * within a type each unique issue (same title, same
	 * explanation) is stated ONCE — title, a count pill, the
	 * explanation, and a line of page tags with the count on
	 * each page. The 1.18.0 layout listed one row per stored
	 * finding, so an issue found many times repeated verbatim
	 * (the owner counted one alt-text block 71 times in his
	 * own report); the grouped layout was approved
	 * 2026-11-30. Content rules unchanged from 1.17.0: plain
	 * titles and explanations and human page labels, never
	 * codes, severity values or snippets. Aggregation is
	 * exact: every stored finding is counted in exactly one
	 * entry, entry counts sum to the group total, and group
	 * totals sum to the stored findings count.
	 *
	 * The same grouped layout serves the Fixed with
	 * EqualFix section (1.20.0, $mode 'fixed'): the findings
	 * the coverage model marks fixed, in emerald accents,
	 * with its own heading and intro. In that mode the
	 * storage-cap note does not apply (it belongs to the
	 * detailed findings, which list what the check stored).
	 *
	 * @param EqualFix_PDF $pdf       Writer.
	 * @param array        $grouped   group_findings() output.
	 * @param array        $audit     Normalised audit.
	 * @param array        $catalogue slug => label.
	 * @param array        $colors    slug => hex.
	 * @param array        $stats     type_stats table (1.24.0).
	 * @param string       $mode      'open' (default) or 'fixed'.
	 * @param bool         $full_counts Open mode with nothing fixed:
	 *                                  group headers quote the type
	 *                                  totals (the same numbers as
	 *                                  the summary table), so the
	 *                                  two can never disagree.
	 */
	private static function layout_details( $pdf, $grouped, $audit, $catalogue, $colors, $stats = array(), $mode = 'open', $full_counts = false ) {
		$p      = self::palette();
		$left   = EqualFix_PDF::MARGIN;
		$w      = EqualFix_PDF::PAGE_W - 2 * EqualFix_PDF::MARGIN;
		$is_fix = 'fixed' === $mode;
		$pdf->add_page();
		if ( $is_fix ) {
			$pdf->draw_text( __( 'Fixed with EqualFix', 'equalfix' ), $left, $pdf->cursor(), 15, 'F2', $p['emerald'] );
			$intro = __( 'These issues were found in the latest check, and EqualFix now fixes them in the pages as they load, so your visitors already get the fixed version. Each issue is explained once, with the pages it appears on.', 'equalfix' );
			$iy    = $pdf->cursor() - 16;
			foreach ( $pdf->wrap_text( $intro, 8.8, $w ) as $line ) {
				$pdf->draw_text( $line, $left, $iy, 8.8, 'F1', $p['slate_soft'] );
				$iy -= 12;
			}
			$pdf->set_cursor( $iy - 10 );
		} else {
			$pdf->draw_text( __( 'Detailed findings', 'equalfix' ), $left, $pdf->cursor(), 15, 'F2', $p['navy'] );
			$pdf->draw_text( __( 'Each issue is explained once. The count shows how many times it was found, and the tags show which pages it appears on.', 'equalfix' ), $left, $pdf->cursor() - 16, 8.8, 'F1', $p['slate_soft'] );
			$pdf->set_cursor( $pdf->cursor() - 34 );
		}
		if ( ! $is_fix && $audit['total'] > count( $audit['findings'] ) ) {
			$note = sprintf(
				/* translators: %1$d: findings itemised in this section, %2$d: occurrences the check found in total */
				__( 'This section lists the first %1$d issues in detail; the type totals above count all %2$d occurrences.', 'equalfix' ),
				count( $audit['findings'] ),
				(int) $audit['total']
			);
			foreach ( $pdf->wrap_text( $note, 9, $w ) as $line ) {
				$pdf->draw_text( $line, $left, $pdf->cursor(), 9, 'F1', $p['slate'] );
				$pdf->set_cursor( $pdf->cursor() - 12.5 );
			}
			$pdf->set_cursor( $pdf->cursor() - 6 );
		}

		$warning_slugs = self::slug_warning_map( $audit['findings'], $stats );
		$draw_group_header = function ( $slug, $n, $occ = null ) use ( $pdf, $p, $left, $w, $catalogue, $colors, $is_fix, $full_counts, $warning_slugs ) {
			$top = $pdf->cursor();
			$pdf->draw_rect( $left, $top - 25, $w, 25, $p['bg'], $p['border'], 5 );
			$pdf->draw_circle( $left + 13, $top - 12.5, 3.5, $is_fix ? $p['emerald'] : $colors[ $slug ] );
			$label = isset( $catalogue[ $slug ] ) ? $catalogue[ $slug ] : __( 'Other issues', 'equalfix' );
			if ( ! $is_fix && ! empty( $warning_slugs[ $slug ] ) ) {
				$label .= ' ' . __( '(warning)', 'equalfix' );
			}
			$ls    = $pdf->fit_size( $label, 10.5, 380 );
			$pdf->draw_text( $label, $left + 24, $top - 16.5, $ls, 'F2', $p['navy'] );
			// The chip counts PROBLEMS in full-counts mode
			// (the same figure as the summary table's row
			// for this type) and section findings otherwise;
			// in full-counts mode a differing occurrence
			// figure stands labelled at the right, before
			// the chip, so both numbers are present and
			// neither impersonates the other (ET-050).
			$chip_text = $full_counts
				? sprintf( /* translators: %d: number of problems */ _n( '%d problem', '%d problems', $n, 'equalfix' ), $n )
				: sprintf( /* translators: %d: number of issues */ _n( '%d issue', '%d issues', $n, 'equalfix' ), $n );
			$chip_w    = $pdf->text_width( $chip_text, 8 ) + 16;
			$pdf->draw_rect( $left + $w - $chip_w - 6, $top - 20.5, $chip_w, 15, $is_fix ? $p['emerald'] : $p['navy'], null, 7 );
			$pdf->draw_text( $chip_text, $left + $w - $chip_w - 6 + $chip_w / 2, $top - 15.8, 8, 'F2', $is_fix ? $p['white'] : $p['amber_lt'], 'center' );
			if ( null !== $occ && (int) $occ !== (int) $n ) {
				$occ_text = sprintf( /* translators: %d: times found */ __( 'found %d times', 'equalfix' ), (int) $occ );
				$pdf->draw_text( $occ_text, $left + $w - $chip_w - 14, $top - 15.8, 8, 'F1', $p['slate_soft'], 'right' );
			}
			$pdf->set_cursor( $top - 31 );
		};

		foreach ( $grouped as $slug => $pages ) {
			// Aggregate the group's findings by (title,
			// explanation), keeping first-appearance order,
			// and count each entry's hits per page.
			$entries = array();
			$index   = array();
			$n       = 0;
			$section_findings = array();
			foreach ( $pages as $url => $items ) {
				foreach ( $items as $f ) {
					$n++;
					$section_findings[] = $f;
					$title = self::plain( isset( $f['title'] ) ? $f['title'] : '' );
					$expl  = ! empty( $f['explanation'] ) ? self::plain( $f['explanation'] ) : '';
					$key   = $title . "\n" . $expl;
					if ( ! isset( $index[ $key ] ) ) {
						$index[ $key ] = count( $entries );
						$entries[]     = array(
							'title' => $title,
							'expl'  => $expl,
							'count' => 0,
							'pages' => array(),
							'ord'   => count( $entries ),
						);
					}
					$e = $index[ $key ];
					$entries[ $e ]['count']++;
					// A finding carrying a 'pages' array (the
					// site-level skip-link finding, 1.24.0)
					// stands for every page in it: each one
					// gets a tag, counted once for this entry;
					// the entry's own count stays 1 for the
					// record, exactly as the coverage model
					// counts it.
					$entry_urls = array( $url );
					if ( ! empty( $f['pages'] ) && is_array( $f['pages'] ) ) {
						$entry_urls = $f['pages'];
					}
					foreach ( $entry_urls as $entry_url ) {
						$page_label = class_exists( 'EqualFix_Settings' ) ? EqualFix_Settings::page_title_label( (string) $entry_url ) : (string) $entry_url;
						if ( ! isset( $entries[ $e ]['pages'][ $page_label ] ) ) {
							$entries[ $e ]['pages'][ $page_label ] = 0;
						}
						$entries[ $e ]['pages'][ $page_label ]++;
					}
				}
			}
			if ( empty( $entries ) ) {
				continue;
			}
			// Header figures (1.24.0): in full-counts mode
			// the header quotes the type totals, the same
			// numbers as the summary table; otherwise it
			// counts this section's own findings as
			// problems, with the same identity the coverage
			// model uses.
			if ( $full_counts && isset( $stats[ $slug ] ) && is_array( $stats[ $slug ] ) ) {
				$header_n   = (int) $stats[ $slug ]['problems'];
				$header_occ = (int) $stats[ $slug ]['occurrences'];
			} else {
				$header_n   = ( class_exists( 'EqualFix_Settings' ) && method_exists( 'EqualFix_Settings', 'count_problems' ) ) ? EqualFix_Settings::count_problems( $section_findings ) : $n;
				$header_occ = null;
			}
			// Entries: count descending, ties by first
			// appearance.
			usort(
				$entries,
				function ( $a, $b ) {
					if ( $a['count'] !== $b['count'] ) {
						return $b['count'] - $a['count'];
					}
					return $a['ord'] - $b['ord'];
				}
			);
			// Measure every entry: title lines (leaving room
			// for the count pill on the first line), the
			// explanation once, and the wrapped page-tag
			// lines. Height model matched to the draw step
			// below: title baselines step 12.5 from top-11,
			// the first explanation baseline sits 12 below
			// the last title baseline, explanation lines
			// step 11.3, the "On these pages:" label sits
			// 13.5 below the last content baseline (or the
			// title when there is no explanation), tag rows
			// step 15.5, and the block ends 8 below the
			// last tag row's baseline.
			$measured = array();
			foreach ( $entries as $e ) {
				$pill_text  = sprintf( /* translators: %d: times found */ _n( 'Found %d time', 'Found %d times', $e['count'], 'equalfix' ), $e['count'] );
				$pill_w     = $pdf->text_width( $pill_text, 8.4 ) + 13;
				$title_lines = $pdf->wrap_text( $e['title'], 10.2, $w - $pill_w - 18 );
				$expl_lines  = '' !== $e['expl'] ? $pdf->wrap_text( $e['expl'], 8.8, $w - 8 ) : array();
				$tags        = array();
				foreach ( $e['pages'] as $label => $c ) {
					$tag_text = $label . ' ×' . $c;
					$tag_w    = min( 250, $pdf->text_width( $tag_text, 8 ) + 12 );
					$tags[]   = array( $tag_text, $tag_w, $pdf->fit_size( $tag_text, 8, $tag_w - 8 ) );
				}
				$tag_rows = 0;
				$tx       = 0;
				foreach ( $tags as $tag ) {
					if ( $tx > 0 && $tx + $tag[1] > $w - 8 ) {
						$tag_rows++;
						$tx = 0;
					}
					$tx += $tag[1] + 5;
				}
				if ( ! empty( $tags ) ) {
					$tag_rows++;
				}
				$h          = count( $title_lines ) * 12.5 + ( empty( $expl_lines ) ? 0 : count( $expl_lines ) * 11.3 + 1.5 ) + 13.5 + $tag_rows * 15.5 + 8;
				$measured[] = array( $e, $pill_text, $pill_w, $title_lines, $expl_lines, $tags, $h );
			}
			// Keep the group header with its first entry.
			$pdf->need( 31 + $measured[0][6] );
			$draw_group_header( $slug, $header_n, $header_occ );
			foreach ( $measured as $mi => $m ) {
				list( $e, $pill_text, $pill_w, $title_lines, $expl_lines, $tags, $h ) = $m;
				if ( $mi > 0 && $pdf->need( $h ) ) {
					$draw_group_header( $slug, $header_n, $header_occ );
				}
				$top = $pdf->cursor();
				$ty  = $top - 11;
				foreach ( $title_lines as $line ) {
					$pdf->draw_text( $line, $left + 4, $ty, 10.2, 'F2', $p['slate'] );
					$ty -= 12.5;
				}
				// Count pill, top right: light amber fill,
				// dark navy text, as in the approved sample;
				// a light emerald fill in the Fixed section.
				$pdf->draw_rect( $left + $w - $pill_w - 2, $top - 15.5, $pill_w, 13.5, $is_fix ? '#d1fae5' : '#fef3c7', null, 4 );
				$pdf->draw_text( $pill_text, $left + $w - $pill_w - 2 + $pill_w / 2, $top - 11.3, 8.4, 'F2', $p['navy'], 'center' );
				$last = $top - count( $title_lines ) * 12.5 + 1.5;
				if ( ! empty( $expl_lines ) ) {
					$ey = $top - count( $title_lines ) * 12.5 - 10.5;
					foreach ( $expl_lines as $line ) {
						$pdf->draw_text( $line, $left + 4, $ey, 8.8, 'F1', $p['slate_soft'] );
						$ey -= 11.3;
					}
					$last = $ey + 11.3;
				}
				$py = $last - 13.5;
				$pdf->draw_text( __( 'On these pages:', 'equalfix' ), $left + 4, $py, 8, 'F2', $p['slate_pale'] );
				$tx = $left + 4 + $pdf->text_width( __( 'On these pages:', 'equalfix' ), 8 ) + 7;
				foreach ( $tags as $tag ) {
					if ( $tx > $left + 4 && $tx + $tag[1] > $left + $w - 4 ) {
						$py -= 15.5;
						$tx  = $left + 4;
					}
					$pdf->draw_rect( $tx, $py - 3.2, $tag[1], 13, $p['chip_bg'], null, 4 );
					$pdf->draw_text( $tag[0], $tx + $tag[1] / 2, $py, $tag[2], 'F2', $p['blue'], 'center' );
					$tx += $tag[1] + 5;
				}
				$pdf->draw_rect( $left, $top - $h + 2.5, $w, 0.6, $p['border'] );
				$pdf->set_cursor( $top - $h );
			}
			$pdf->set_cursor( $pdf->cursor() - 8 );
		}
	}

	/**
	 * The footer stamped on every page once the page count
	 * is known: the brand line with a linked equalfix.com,
	 * and "Page X of Y".
	 *
	 * @param EqualFix_PDF $pdf Writer.
	 */
	private static function stamp_footers( $pdf ) {
		$p    = self::palette();
		$left = EqualFix_PDF::MARGIN;
		$pdf->stamp_every_page(
			function ( $pdf, $i, $total ) use ( $p, $left ) {
				$right = EqualFix_PDF::PAGE_W - EqualFix_PDF::MARGIN;
				$pdf->draw_rect( $left, 50, $right - $left, 0.7, $p['border'] );
				$y = 39;
				$x = $left;
				$x += $pdf->draw_text( 'EqualFix', $x, $y, 7.8, 'F2', $p['slate'] );
				$pdf->draw_circle( $x + 4, $y + 2.2, 1.1, $p['slate_pale'] );
				$x += 8;
				$x += $pdf->draw_text( __( 'Accessibility audit report', 'equalfix' ), $x, $y, 7.8, 'F1', $p['slate_soft'] );
				$pdf->draw_circle( $x + 4, $y + 2.2, 1.1, $p['slate_pale'] );
				$x   += 8;
				$uw   = $pdf->draw_text( 'equalfix.com', $x, $y, 7.8, 'F1', $p['blue'] );
				$pdf->add_link( $x - 1, $y - 2.5, $x + $uw + 1, $y + 9, 'https://equalfix.com/' );
				$pdf->draw_text(
					sprintf( /* translators: %1$d: this page, %2$d: pages in total */ __( 'Page %1$d of %2$d', 'equalfix' ), $i + 1, $total ),
					$right,
					$y,
					7.8,
					'F1',
					$p['slate_soft'],
					'right'
				);
			}
		);
	}
}
