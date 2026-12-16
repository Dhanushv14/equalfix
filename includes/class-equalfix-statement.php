<?php
/**
 * EqualFix — Accessibility statement generator (next batch).
 *
 * Builds an honest accessibility statement for the site from the
 * LATEST STORED AUDIT — real numbers from a real scan of this
 * site, never boilerplate claims — and saves it as a DRAFT page
 * the owner reviews, edits, and publishes themselves. The plugin
 * never publishes it, never touches it again unless the owner (or
 * Pro's auto-refresh) regenerates it, and the wording never
 * claims compliance, conformance, certification, or legal
 * protection: it describes what was checked, what was found,
 * what is being done, and how to report a barrier.
 *
 * The draft page's content is the [equalfix_statement] shortcode;
 * the generated statement HTML is stored in an option and the
 * shortcode renders that snapshot, so what the owner reviewed in
 * the draft is exactly what publishing would show, and a refresh
 * is a deliberate snapshot replacement — never a silent rewrite
 * of a live page the owner may have edited since.
 *
 * @package EqualFix
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class EqualFix_Statement {

	/** Option holding the statement record + HTML snapshot. */
	const OPTION = 'equalfix_statement';

	/**
	 * The stored statement record.
	 *
	 * @return array { page_id, source_total, source_time, generated_at, html, content_hash }
	 */
	public static function record() {
		$rec = get_option( self::OPTION, null );
		return is_array( $rec ) ? $rec : array();
	}

	/**
	 * Status for the Overview card.
	 *
	 * @return array { has_audit, exists, page_id, edit_url, preview_url,
	 *                 source_total, current_total, out_of_date, generated_at }
	 */
	public static function status() {
		$audit = get_option( EqualFix_Settings::AUDIT_OPTION, null );
		$rec   = self::record();
		$out   = array(
			'has_audit'     => is_array( $audit ) && isset( $audit['total'] ),
			'exists'        => false,
			'page_id'       => 0,
			'edit_url'      => '',
			'preview_url'   => '',
			'source_total'  => null,
			'current_total' => is_array( $audit ) && isset( $audit['total'] ) ? (int) $audit['total'] : null,
			'out_of_date'   => false,
			'generated_at'  => '',
		);
		if ( ! empty( $rec['page_id'] ) ) {
			$post = get_post( (int) $rec['page_id'] );
			if ( $post && 'page' === $post->post_type ) {
				$out['exists']       = true;
				$out['page_id']      = (int) $rec['page_id'];
				$out['edit_url']     = (string) get_edit_post_link( (int) $rec['page_id'], 'raw' );
				$out['preview_url']  = (string) get_preview_post_link( $post );
				$out['source_total'] = isset( $rec['source_total'] ) ? (int) $rec['source_total'] : null;
				$out['generated_at'] = isset( $rec['generated_at'] ) ? (string) $rec['generated_at'] : '';
				$out['out_of_date']  = null !== $out['current_total'] && null !== $out['source_total'] && $out['current_total'] !== $out['source_total'];
			}
		}
		return $out;
	}

	/**
	 * Generate the statement draft from the latest stored audit.
	 * Refuses without one — a statement built on no data would be
	 * exactly the boilerplate this feature exists to avoid.
	 *
	 * @return array { ok, message }
	 */
	public static function generate() {
		$audit = get_option( EqualFix_Settings::AUDIT_OPTION, null );
		if ( ! is_array( $audit ) || ! isset( $audit['total'] ) ) {
			return array( 'ok' => false, 'message' => __( 'Run an audit first — the statement is written from a real audit of your site, and there isn’t one yet.', 'equalfix' ) );
		}
		if ( isset( $audit['complete'] ) && ! $audit['complete'] ) {
			// A stepped audit stores in-progress snapshots in
			// the same option (complete=false): their numbers
			// cover only the pages scanned so far and must
			// never be published as a finished audit's
			// (loop round 1, H-04). Only the EXPLICIT false
			// refuses: an audit with no 'complete' key
			// predates the marker, and older versions only
			// ever stored finished audits.
			return array( 'ok' => false, 'message' => __( 'Your audit is still running — the statement is written from a finished audit, so wait for the run to complete and then generate it.', 'equalfix' ) );
		}
		if ( self::audit_failed( $audit ) ) {
			// A finished audit that scanned ZERO pages is a
			// failed run (loop round 3, R3-03): publishing a
			// statement from it would claim an audit that
			// never read the site. Refuse, like the
			// in-progress case above.
			return array( 'ok' => false, 'message' => __( 'Your latest audit could not read any of your pages, so nothing was scanned — there is no audit to write the statement from. Fix what stopped the audit (the Overview shows the error), run it again, and then generate the statement.', 'equalfix' ) );
		}
		if ( ! empty( $audit['wall'] ) ) {
			// A wall audit (1.24.0, ET-045): the site showed
			// the checker one repeated holding page, so the
			// run never read the real site. Unlike the client
			// report (which becomes a labelled "Scan limited"
			// document), the statement keeps a hard refusal:
			// a published statement must never rest on a scan
			// that did not happen.
			return array( 'ok' => false, 'message' => __( 'Your latest audit only saw the same page repeated, because the site was showing a holding page (such as a coming soon page), so there is no full audit to write the statement from. Run the audit again when the site shows its real pages, and then generate the statement.', 'equalfix' ) );
		}
		$status = self::status();
		if ( $status['exists'] ) {
			return array( 'ok' => false, 'message' => __( 'Your statement draft already exists — use Refresh to rebuild it from the latest audit, or edit the draft directly.', 'equalfix' ) );
		}
		$html = self::build_html( $audit );
		$content = '<!-- wp:shortcode -->[equalfix_statement]<!-- /wp:shortcode -->';
		$page_id = wp_insert_post(
			array(
				'post_type'    => 'page',
				'post_status'  => 'draft',
				'post_title'   => __( 'Accessibility Statement', 'equalfix' ),
				'post_content' => $content,
			),
			true
		);
		if ( is_wp_error( $page_id ) || ! $page_id ) {
			return array( 'ok' => false, 'message' => __( 'The statement draft page could not be created. Check that your user can create pages, then try again.', 'equalfix' ) );
		}
		update_option(
			self::OPTION,
			array(
				'page_id'      => (int) $page_id,
				'source_total' => (int) $audit['total'],
				'source_time'  => isset( $audit['time'] ) ? (string) $audit['time'] : '',
				'generated_at' => current_time( 'mysql' ),
				'html'         => $html,
				// Exact restore (ET-032): hash of the generated
				// page content, so uninstall can tell the draft
				// we made from a page the owner has since made
				// their own. Only the untouched generated page
				// is deleted with the record; an edited one stays.
				'content_hash' => md5( $content ),
			),
			false
		);
		return array( 'ok' => true, 'message' => __( 'Statement draft created — it’s a draft page only, nothing is published. Review it, edit the contact details if needed, and publish it yourself when you’re happy.', 'equalfix' ) );
	}

	/**
	 * Rebuild the statement snapshot from the latest audit
	 * (owner-clicked refresh, or Pro's auto-refresh after a
	 * re-audit). The page stays a draft; only the snapshot the
	 * shortcode renders is replaced.
	 *
	 * @return array { ok, message }
	 */
	public static function refresh() {
		$status = self::status();
		if ( ! $status['exists'] ) {
			return self::generate();
		}
		$audit = get_option( EqualFix_Settings::AUDIT_OPTION, null );
		if ( ! is_array( $audit ) || ! isset( $audit['total'] ) ) {
			return array( 'ok' => false, 'message' => __( 'There is no audit to refresh the statement from yet.', 'equalfix' ) );
		}
		if ( isset( $audit['complete'] ) && ! $audit['complete'] ) {
			// In-progress snapshot — see generate() (H-04). The
			// existing statement stays as it is rather than
			// being rebuilt from partial numbers.
			return array( 'ok' => false, 'message' => __( 'Your audit is still running — the statement refreshes from a finished audit, so wait for the run to complete and then refresh.', 'equalfix' ) );
		}
		if ( self::audit_failed( $audit ) ) {
			// Failed run — see generate() (R3-03). The
			// existing statement stays as it is rather than
			// being rebuilt from a run that read nothing.
			return array( 'ok' => false, 'message' => __( 'Your latest audit could not read any of your pages, so nothing was scanned — the statement keeps its previous text. Fix what stopped the audit (the Overview shows the error), run it again, and then refresh.', 'equalfix' ) );
		}
		if ( ! empty( $audit['wall'] ) ) {
			// Wall audit — see generate() (ET-045). The
			// existing statement stays as it is rather than
			// being rebuilt from a scan of a holding page.
			return array( 'ok' => false, 'message' => __( 'Your latest audit only saw the same page repeated, because the site was showing a holding page (such as a coming soon page), so there is no full audit to refresh the statement from — the statement keeps its previous text. Run the audit again when the site shows its real pages, and then refresh.', 'equalfix' ) );
		}
		$rec                 = self::record();
		$rec['source_total'] = (int) $audit['total'];
		$rec['source_time']  = isset( $audit['time'] ) ? (string) $audit['time'] : '';
		$rec['generated_at'] = current_time( 'mysql' );
		$rec['html']         = self::build_html( $audit );
		update_option( self::OPTION, $rec, false );
		return array( 'ok' => true, 'message' => __( 'Statement refreshed from your latest audit. The draft page still shows your edits to its title and layout — only the statement text was rebuilt.', 'equalfix' ) );
	}

	/**
	 * The [equalfix_statement] shortcode: renders the stored
	 * snapshot, or nothing when no statement exists.
	 *
	 * @return string
	 */
	public static function render_shortcode() {
		$rec = self::record();
		if ( empty( $rec['html'] ) ) {
			return '';
		}
		return '<div class="equalfix-statement">' . $rec['html'] . '</div>';
	}

	/**
	 * Is this stored audit a FAILED run — finished, but it
	 * scanned zero pages (loop round 3, R3-03)? The marker
	 * finish_audit() stores decides when present; for records
	 * stored before the marker existed the state is derived:
	 * finished (not the in-flight snapshot, which
	 * legitimately shows zero pages SO FAR) and a PRESENT
	 * pages_scanned of 0. Records old enough to lack
	 * pages_scanned are not branded failed on absence alone.
	 * The remediation report derives the identical state the
	 * identical way, so the two documents can never disagree
	 * about whether a run read anything.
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
	 * Plain-language group counts for an audit's findings.
	 *
	 * @param array $audit Stored audit result.
	 * @return array List of { label, count } with count > 0, biggest first.
	 */
	private static function plain_groups( $audit ) {
		$groups = array(
			'alt'      => array( __( 'images with no description', 'equalfix' ), 0 ),
			'label'    => array( __( 'form fields with no label', 'equalfix' ), 0 ),
			'name'     => array( __( 'buttons or links with no name', 'equalfix' ), 0 ),
			'headings' => array( __( 'heading-order problems', 'equalfix' ), 0 ),
			'other'    => array( __( 'other issues', 'equalfix' ), 0 ),
		);
		if ( class_exists( 'EqualFix_Settings' ) && method_exists( 'EqualFix_Settings', 'type_stats' ) ) {
			// Problem counts from the type totals (1.24.0):
			// the same table the report reads, so the
			// statement's group counts are in the headline
			// unit and sum to its headline figure. (The
			// buckets are the statement's plain-language
			// ones: image problems read as "images with no
			// description" here, as they did when the
			// counts came from title matching.)
			$stats           = EqualFix_Settings::type_stats( $audit );
			$groups['alt'][1]      = isset( $stats['images'] ) ? (int) $stats['images']['problems'] : 0;
			$groups['label'][1]    = isset( $stats['labels'] ) ? (int) $stats['labels']['problems'] : 0;
			$groups['name'][1]     = isset( $stats['names'] ) ? (int) $stats['names']['problems'] : 0;
			$groups['headings'][1] = isset( $stats['headings'] ) ? (int) $stats['headings']['problems'] : 0;
			$other = 0;
			foreach ( $stats as $slug => $row ) {
				if ( is_array( $row ) && ! in_array( $slug, array( 'images', 'labels', 'names', 'headings' ), true ) ) {
					$other += (int) $row['problems'];
				}
			}
			$groups['other'][1] = $other;
			$out = array();
			foreach ( $groups as $g ) {
				if ( $g[1] > 0 ) {
					$out[] = array( 'label' => $g[0], 'count' => $g[1] );
				}
			}
			usort(
				$out,
				function ( $a, $b ) {
					return $b['count'] <=> $a['count'];
				}
			);
			return $out;
		}
		foreach ( (array) $audit['findings'] as $finding ) {
			$title = isset( $finding['title'] ) ? (string) $finding['title'] : '';
			if ( false !== stripos( $title, 'alt text' ) ) {
				$groups['alt'][1]++;
			} elseif ( false !== stripos( $title, 'label' ) ) {
				$groups['label'][1]++;
			} elseif ( false !== stripos( $title, 'accessible name' ) ) {
				$groups['name'][1]++;
			} elseif ( false !== stripos( $title, 'heading' ) ) {
				$groups['headings'][1]++;
			} else {
				$groups['other'][1]++;
			}
		}
		$out = array();
		foreach ( $groups as $g ) {
			if ( $g[1] > 0 ) {
				$out[] = array( 'label' => $g[0], 'count' => $g[1] );
			}
		}
		usort(
			$out,
			function ( $a, $b ) {
				return $b['count'] <=> $a['count'];
			}
		);
		return $out;
	}

	/**
	 * How many of the audit's findings are being fixed right now
	 * by the free fix set (title-derived fix types that are
	 * switched on, master included — the partition rule the
	 * dashboard uses, restated here from the stored settings).
	 *
	 * @param array $audit Stored audit result.
	 * @return int
	 */
	private static function fixed_now_count( $audit ) {
		// One source of truth (Stage 6 adversarial pass, F6):
		// the statement used to recount only free fix-a findings
		// by title matching, so the published statement disagreed
		// with the dashboard's own fixed count on any site with
		// Pro fixes or approved rules in effect. The coverage
		// model is the count every other surface uses.
		if ( class_exists( 'EqualFix_Settings' ) && method_exists( 'EqualFix_Settings', 'coverage_counts' ) ) {
			$counts = EqualFix_Settings::coverage_counts( $audit );
			// Problem units (1.24.0): the statement's other
			// figures are distinct problems, so the fixed
			// figure is the model's distinct fixed count,
			// not its occurrence-level 'fixed'.
			if ( isset( $counts['d_fixed'] ) ) {
				return (int) $counts['d_fixed'];
			}
			return isset( $counts['fixed'] ) ? (int) $counts['fixed'] : 0;
		}
		return 0;
	}

	/**
	 * Legacy title-matching counter, retained only as a fallback
	 * for a free-only install where the model is unavailable.
	 *
	 * @param array $audit Audit result.
	 * @return int
	 */
	private static function fixed_now_count_legacy( $audit ) {
		$settings = EqualFix_Settings::get();
		if ( empty( $settings['enabled'] ) ) {
			return 0;
		}
		$map = array(
			'language attribute' => 'fix_lang',
			'alt text'           => 'fix_alt',
			'accessible name'    => 'fix_aria_label',
			'label'              => 'fix_label_assoc',
			'skip'               => 'fix_skip_link',
		);
		$n = 0;
		foreach ( (array) $audit['findings'] as $finding ) {
			if ( ! isset( $finding['category'] ) || EqualFix_Audit::CAT_FIX_A !== $finding['category'] ) {
				continue;
			}
			foreach ( $map as $needle => $key ) {
				if ( false !== strpos( (string) $finding['title'], $needle ) ) {
					if ( ! empty( $settings[ $key ] ) ) {
						$n++;
					}
					break;
				}
			}
		}
		return $n;
	}

	/**
	 * Build the statement HTML from a stored audit. Every number
	 * comes from that audit; every sentence is effort language,
	 * never a compliance claim.
	 *
	 * @param array $audit Stored audit result.
	 * @return string HTML (already escaped where dynamic).
	 */
	public static function build_html( $audit ) {
		$site_name  = get_bloginfo( 'name' );
		$host       = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$email      = (string) get_option( 'admin_email', '' );
		$audit_date = isset( $audit['time'] ) ? date_i18n( get_option( 'date_format' ), strtotime( $audit['time'] ) ) : '';
		$today      = date_i18n( get_option( 'date_format' ), current_time( 'timestamp' ) );
		$total      = (int) $audit['total'];
		$pages      = isset( $audit['pages_scanned'] ) ? (int) $audit['pages_scanned'] : 0;
		$groups     = self::plain_groups( $audit );
		$fixed_now  = self::fixed_now_count( $audit );
		// Problem units (1.24.0): the statement's figures
		// are distinct problems with the tier split, the
		// same numbers the Overview and the report print.
		// $total (the occurrence count) is no longer quoted
		// as "issues" here; it only decides, with the
		// problem count, which wording branch applies.
		if ( class_exists( 'EqualFix_Settings' ) && method_exists( 'EqualFix_Settings', 'problem_tier_counts' ) ) {
			$tier     = EqualFix_Settings::problem_tier_counts( $audit );
			$problems = (int) $tier['problems'];
			$warnings = (int) $tier['warning'];
		} else {
			$problems = $total;
			$warnings = 0;
		}
		$remaining  = max( 0, $problems - $fixed_now );

		$out   = array();
		$out[] = '<h2>' . esc_html( sprintf( __( 'Accessibility statement for %s', 'equalfix' ), $site_name ) ) . '</h2>';
		$out[] = '<p>' . esc_html( sprintf( __( '%1$s wants everyone to be able to use %2$s. We check the site for accessibility problems, fix what we find, and keep checking as the site changes.', 'equalfix' ), $site_name, $host ) ) . '</p>';

		$out[] = '<h3>' . esc_html__( 'What we checked', 'equalfix' ) . '</h3>';
		if ( self::audit_failed( $audit ) ) {
			// Defence in depth (loop round 3, R3-03):
			// generate() and refresh() refuse this state, but
			// a caller holding such a record directly must
			// still never produce the "found no issues"
			// wording for a run that read nothing.
			$out[] = '<p>' . esc_html( sprintf( __( 'On %1$s we ran an automated accessibility audit, but it could not read any of the site’s public pages, so nothing was scanned and no conclusion can be drawn from it. We are fixing what stopped the audit and will run it again.', 'equalfix' ), $audit_date ) ) . '</p>';
		} elseif ( ! empty( $audit['wall'] ) ) {
			// Defence in depth (1.24.0, ET-045): the same
			// mirror for a wall record — generate() and
			// refresh() refuse it, and a direct caller must
			// still never turn a holding-page scan into a
			// found/no-issues claim.
			$out[] = '<p>' . esc_html( sprintf( __( 'On %1$s we ran an automated accessibility audit, but the site showed the checker the same page again and again, so the audit could not read the site’s real pages and no conclusion can be drawn from it. We will run the audit again when the site shows its real pages.', 'equalfix' ), $audit_date ) ) . '</p>';
		} elseif ( $problems > 0 ) {
			if ( $warnings > 0 ) {
				$warning_phrase = sprintf( _n( '%d warning to review', '%d warnings to review', $warnings, 'equalfix' ), $warnings );
				$out[] = '<p>' . esc_html( sprintf( __( 'On %1$s we ran an automated accessibility audit of %2$d public pages. It found %3$d problems: %4$d to fix and %5$s:', 'equalfix' ), $audit_date, $pages, $problems, $problems - $warnings, $warning_phrase ) ) . '</p>';
			} else {
				$out[] = '<p>' . esc_html( sprintf( __( 'On %1$s we ran an automated accessibility audit of %2$d public pages. It found %3$d problems:', 'equalfix' ), $audit_date, $pages, $problems ) ) . '</p>';
			}
			$items = '';
			foreach ( $groups as $g ) {
				$items .= '<li>' . esc_html( sprintf( _n( '%1$d × %2$s', '%1$d × %2$s', $g['count'], 'equalfix' ), $g['count'], $g['label'] ) ) . '</li>';
			}
			$out[] = '<ul>' . $items . '</ul>';
		} elseif ( $total > 0 ) {
			// The check found problems and every one was
			// dismissed on review: never the "found no
			// issues" wording over a non-empty check.
			$out[] = '<p>' . esc_html( sprintf( __( 'On %1$s we ran an automated accessibility audit of %2$d public pages. Every problem it found has been reviewed.', 'equalfix' ), $audit_date, $pages ) ) . '</p>';
		} else {
			$out[] = '<p>' . esc_html( sprintf( __( 'On %1$s we ran an automated accessibility audit of %2$d public pages, and it found no issues in the areas it covers.', 'equalfix' ), $audit_date, $pages ) ) . '</p>';
		}
		$out[] = '<p>' . esc_html__( 'Automated checks cover a portion of what accessibility involves — they cannot catch everything — so we also review pages by hand when content changes.', 'equalfix' ) . '</p>';

		$out[] = '<h3>' . esc_html__( 'What we are doing about it', 'equalfix' ) . '</h3>';
		if ( $fixed_now > 0 ) {
			$out[] = '<p>' . esc_html( sprintf( _n( '%d of those problems is already being fixed automatically, every time a page loads.', '%d of those problems are already being fixed automatically, every time a page loads.', $fixed_now, 'equalfix' ), $fixed_now ) ) . '</p>';
		}
		if ( $remaining > 0 && $problems > 0 ) {
			$top = array_slice( $groups, 0, 2 );
			$names = array();
			foreach ( $top as $g ) {
				$names[] = $g['label'];
			}
			$out[] = '<p>' . esc_html( sprintf( __( 'The rest need manual work rather than an automatic fix — at the moment that is mostly %s. We are working through these, starting with the pages people use most.', 'equalfix' ), implode( __( ' and ', 'equalfix' ), $names ) ) ) . '</p>';
		}
		$out[] = '<p>' . esc_html__( 'Accessibility is an ongoing process, not a one-time project: new content can introduce new problems, so re-checking is part of how this site is maintained.', 'equalfix' ) . '</p>';

		$out[] = '<h3>' . esc_html__( 'If something doesn’t work for you', 'equalfix' ) . '</h3>';
		if ( '' !== $email ) {
			$out[] = '<p>' . esc_html( sprintf( __( 'If you have trouble using any part of this site, contact us at %s and we will help you get the same information or service another way, and fix the barrier where we can.', 'equalfix' ), $email ) ) . '</p>';
		} else {
			$out[] = '<p>' . esc_html__( 'If you have trouble using any part of this site, please contact us through the site and we will help you get the same information or service another way, and fix the barrier where we can.', 'equalfix' ) . '</p>';
		}

		$out[] = '<p><em>' . esc_html( sprintf( __( 'This statement was prepared on %1$s from the audit of %2$s, and is reviewed whenever the site is re-audited.', 'equalfix' ), $today, $audit_date ) ) . '</em></p>';
		return implode( "\n", $out );
	}
}
