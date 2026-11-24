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
			return array( 'available' => false, 'reason' => 'none' );
		}
		// Only an explicit complete=false marks a run in
		// flight; a record with no 'complete' key predates the
		// marker and only ever stored finished runs.
		if ( isset( $audit['complete'] ) && empty( $audit['complete'] ) ) {
			return array( 'available' => false, 'reason' => 'incomplete' );
		}
		if ( self::audit_failed( $audit ) ) {
			return array( 'available' => false, 'reason' => 'failed' );
		}
		return array( 'available' => true, 'reason' => '' );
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
			// is the true count and the one the overview must
			// headline.
			'total'         => isset( $audit['total'] ) ? (int) $audit['total'] : count( $audit['findings'] ),
			'pages_scanned' => isset( $audit['pages_scanned'] ) ? (int) $audit['pages_scanned'] : 0,
			'checks'        => isset( $audit['checks'] ) && is_array( $audit['checks'] ) ? $audit['checks'] : array(),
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

	/**
	 * Build the report PDF.
	 *
	 * @return string PDF binary, or '' when no completed audit
	 *                exists to build from.
	 */
	public static function build() {
		$audit = self::latest_audit();
		if ( null === $audit ) {
			return '';
		}
		$avail = self::availability();
		if ( empty( $avail['available'] ) ) {
			return '';
		}
		$findings = $audit['findings'];
		$grouped  = self::group_findings( $findings );
		$counts   = self::type_counts( $audit, $grouped );
		$catalogue = EqualFix_Audit::check_catalogue();
		$names     = self::type_names();
		$notes     = self::type_notes();

		$pdf = new EqualFix_PDF();

		// Header: branding, site, check date, document title.
		$pdf->heading( 'EqualFix', 1 );
		$pdf->heading( __( 'Accessibility check', 'equalfix' ), 2 );
		$site_name = (string) get_bloginfo( 'name' );
		if ( '' !== trim( $site_name ) ) {
			$pdf->kv( __( 'Site', 'equalfix' ), $site_name );
		}
		$pdf->kv( __( 'Web address', 'equalfix' ), home_url( '/' ) );
		$check_ts = '' !== $audit['time'] ? strtotime( $audit['time'] ) : false;
		$pdf->kv( __( 'Date of check', 'equalfix' ), false !== $check_ts ? date_i18n( get_option( 'date_format' ), $check_ts ) : $audit['time'] );
		$pdf->hr();

		// Overview: pages checked, true total, counts by type.
		$pdf->heading( __( 'Overview', 'equalfix' ), 2 );
		$pdf->kv( __( 'Pages checked', 'equalfix' ), (string) $audit['pages_scanned'] );
		$pdf->kv( __( 'Issues found', 'equalfix' ), (string) $audit['total'] );
		if ( empty( $findings ) ) {
			$pdf->para( __( 'The check found no issues in the areas it covers.', 'equalfix' ) );
		} else {
			$pdf->para( __( 'Issues by type:', 'equalfix' ) );
			foreach ( $counts as $slug => $n ) {
				$label = isset( $catalogue[ $slug ] ) ? $catalogue[ $slug ] : __( 'Other issues', 'equalfix' );
				$pdf->bullet( $label . ': ' . $n );
			}
		}
		$pdf->spacer( 4 );

		// What each type can mean: one gentle note per type
		// that has findings.
		if ( ! empty( $findings ) ) {
			$pdf->heading( __( 'What these issues can mean', 'equalfix' ), 2 );
			foreach ( $counts as $slug => $n ) {
				if ( isset( $notes[ $slug ] ) && isset( $names[ $slug ] ) ) {
					$pdf->kv( $names[ $slug ], $notes[ $slug ] );
				}
			}
			$pdf->spacer( 4 );

			// Detailed findings, grouped by type then page.
			$pdf->heading( __( 'Detailed findings', 'equalfix' ), 2 );
			if ( $audit['total'] > count( $findings ) ) {
				$pdf->para(
					sprintf(
						/* translators: %d: number of findings itemised in the report */
						__( 'This section shows the first %d issues in detail. The overview above gives the full count from the check.', 'equalfix' ),
						count( $findings )
					)
				);
			}
			foreach ( $grouped as $slug => $pages ) {
				$label = isset( $catalogue[ $slug ] ) ? $catalogue[ $slug ] : __( 'Other issues', 'equalfix' );
				$pdf->heading( $label, 2 );
				foreach ( $pages as $url => $items ) {
					$page_label = class_exists( 'EqualFix_Settings' ) ? EqualFix_Settings::page_title_label( $url ) : $url;
					$pdf->para( sprintf( /* translators: %s: page name or address */ __( 'Page: %s', 'equalfix' ), $page_label ) );
					foreach ( $items as $f ) {
						$pdf->bullet( self::plain( isset( $f['title'] ) ? $f['title'] : '' ) );
						if ( ! empty( $f['explanation'] ) ) {
							$pdf->para( self::plain( $f['explanation'] ) );
						}
					}
				}
				$pdf->spacer( 4 );
			}
		}

		// Footer: what EqualFix does, then the scope note and
		// the font note in small print.
		$pdf->hr();
		$pdf->para( __( 'EqualFix finds accessibility issues on WordPress sites and fixes many of them automatically in the pages as they load, with the rest listed for a person to review.', 'equalfix' ) );
		$pdf->para( self::scope_note(), 8 );
		$pdf->para( self::font_note(), 8 );

		return $pdf->render();
	}
}
