<?php
/**
 * EqualFix — Minimal pure-PHP PDF writer
 *
 * Generates a simple, valid PDF with no binary dependencies: built-in
 * Helvetica / Helvetica-Bold (no font embedding needed), word-wrapped text,
 * headings, bullets, horizontal rules, and automatic page breaks.
 *
 * This is a report generator, not a general PDF library. Keep it small and
 * obviously correct: objects, xref table with byte offsets, trailer.
 *
 * @package EqualFix
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) && 'cli' !== PHP_SAPI ) {
	exit;
}

class EqualFix_PDF {

	const PAGE_W = 612; // Letter.
	const PAGE_H = 792;
	const MARGIN = 54;

	/**
	 * Pages: each an array of drawn ops.
	 *
	 * @var array
	 */
	private $pages = array();

	/**
	 * Current page index.
	 *
	 * @var int
	 */
	private $page = -1;

	/**
	 * Current Y cursor.
	 *
	 * @var float
	 */
	private $y = 0;

	/**
	 * Start a new page.
	 */
	public function add_page() {
		$this->pages[] = array();
		$this->page    = count( $this->pages ) - 1;
		$this->y       = self::PAGE_H - self::MARGIN;
	}

	/**
	 * Ensure there is a current page with room for $need points.
	 *
	 * @param float $need Vertical space needed.
	 */
	private function ensure( $need ) {
		if ( $this->page < 0 || $this->y - $need < self::MARGIN ) {
			$this->add_page();
		}
	}

	/**
	 * Approximate width of a string in points (Helvetica metrics estimate).
	 *
	 * @param string $text Text.
	 * @param float  $size Font size.
	 * @return float
	 */
	private function width( $text, $size ) {
		return strlen( $text ) * $size * 0.52;
	}

	/**
	 * Word-wrap text to the printable width.
	 *
	 * @param string $text Text.
	 * @param float  $size Font size.
	 * @return array Lines.
	 */
	private function wrap( $text, $size, $first_max = null ) {
		$max   = self::PAGE_W - 2 * self::MARGIN;
		$lines = array();
		// Width available to the line currently being built: the first
		// line may be narrower (kv() indents its value past the key);
		// every later line gets the full measure.
		$cur = ( null === $first_max ) ? $max : $first_max;
		foreach ( explode( "\n", $text ) as $para ) {
			$words = preg_split( '/\s+/', trim( $para ) );
			$line  = '';
			foreach ( $words as $word ) {
				// A single word longer than the line (typically a URL)
				// is hard-split so it cannot overflow the right margin.
				if ( $this->width( $word, $size ) > $cur && $this->text_len( $word ) > 1 ) {
					if ( '' !== $line ) {
						$lines[] = $line;
						$line    = '';
						$cur     = $max;
					}
					while ( $this->width( $word, $size ) > $cur && $this->text_len( $word ) > 1 ) {
						$cut = 1;
						while ( $cut < $this->text_len( $word ) && $this->width( $this->text_sub( $word, 0, $cut + 1 ), $size ) <= $cur ) {
							$cut++;
						}
						$lines[] = $this->text_sub( $word, 0, $cut );
						$word    = $this->text_sub( $word, $cut );
						$cur     = $max;
					}
				}
				$try = '' === $line ? $word : $line . ' ' . $word;
				if ( $this->width( $try, $size ) > $cur && '' !== $line ) {
					$lines[] = $line;
					$line    = $word;
					$cur     = $max;
				} else {
					$line = $try;
				}
			}
			$lines[] = $line;
			$cur     = $max;
		}
		return $lines;
	}

	/**
	 * Character length, mbstring when available. Not every host has
	 * the extension; the byte-length fallback only affects how
	 * multibyte words split, never correctness of the layout math
	 * (which is width-based).
	 *
	 * @param string $text Text.
	 * @return int
	 */
	private function text_len( $text ) {
		return function_exists( 'mb_strlen' ) ? mb_strlen( $text ) : strlen( $text );
	}

	/**
	 * Character substring, mbstring when available.
	 *
	 * @param string   $text  Text.
	 * @param int      $start Start offset.
	 * @param int|null $len   Length.
	 * @return string
	 */
	private function text_sub( $text, $start, $len = null ) {
		if ( function_exists( 'mb_substr' ) ) {
			return mb_substr( $text, $start, $len );
		}
		return null === $len ? substr( $text, $start ) : substr( $text, $start, $len );
	}

	/**
	 * Add one text line op.
	 *
	 * @param string $text Text.
	 * @param float  $x    X position.
	 * @param float  $y    Y position.
	 * @param float  $size Font size.
	 * @param string $font Font key (F1 regular, F2 bold).
	 */
	private function text_op( $text, $x, $y, $size, $font ) {
		$this->pages[ $this->page ][] = array( 't', $text, $x, $y, $size, $font );
	}

	/**
	 * Sanitize text for PDF (ASCII, escaped).
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private function clean( $text ) {
		$text = (string) $text;
		if ( function_exists( 'iconv' ) ) {
			$conv = @iconv( 'UTF-8', 'ASCII//TRANSLIT//IGNORE', $text ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( false !== $conv ) {
				$text = $conv;
			}
		}
		$text = preg_replace( '/[^\x20-\x7E]/', '', $text );
		$text = str_replace( array( '\\', '(', ')' ), array( '\\\\', '\\(', '\\)' ), $text );
		return $text;
	}

	/**
	 * Add a heading.
	 *
	 * @param string $text Text.
	 * @param int    $level 1 or 2.
	 */
	public function heading( $text, $level = 1 ) {
		$size = 1 === $level ? 18 : 13;
		$this->ensure( $size + 14 );
		foreach ( $this->wrap( $text, $size ) as $line ) {
			$this->ensure( $size + 4 );
			$this->text_op( $this->clean( $line ), self::MARGIN, $this->y, $size, 'F2' );
			$this->y -= $size + 4;
		}
		$this->y -= 6;
	}

	/**
	 * Add a paragraph.
	 *
	 * @param string $text Text.
	 * @param float  $size Font size.
	 */
	public function para( $text, $size = 10 ) {
		foreach ( $this->wrap( $text, $size ) as $line ) {
			$this->ensure( $size + 3 );
			$this->text_op( $this->clean( $line ), self::MARGIN, $this->y, $size, 'F1' );
			$this->y -= $size + 3;
		}
		$this->y -= 4;
	}

	/**
	 * Add a bullet line.
	 *
	 * @param string $text Text.
	 * @param float  $size Font size.
	 */
	public function bullet( $text, $size = 10 ) {
		foreach ( $this->wrap( $text, $size ) as $i => $line ) {
			$this->ensure( $size + 3 );
			$x = self::MARGIN + ( 0 === $i ? 0 : 12 );
			$this->text_op( $this->clean( ( 0 === $i ? '- ' : '' ) . $line ), $x, $this->y, $size, 'F1' );
			$this->y -= $size + 3;
		}
		$this->y -= 2;
	}

	/**
	 * Add a key/value line.
	 *
	 * @param string $key   Key.
	 * @param string $value Value.
	 */
	public function kv( $key, $value ) {
		$size = 10;
		$this->ensure( $size + 3 );
		$this->text_op( $this->clean( $key . ': ' ), self::MARGIN, $this->y, $size, 'F2' );
		$kw = $this->width( $key . ': ', $size );
		// The value's first line starts after the key, so it wraps at
		// the reduced width; continuation lines use the full measure.
		foreach ( $this->wrap( $value, $size, self::PAGE_W - 2 * self::MARGIN - $kw ) as $i => $line ) {
			if ( $i > 0 ) {
				$this->ensure( $size + 3 );
			}
			$this->text_op( $this->clean( $line ), self::MARGIN + ( 0 === $i ? $kw : 0 ), $this->y, $size, 'F1' );
			$this->y -= $size + 3;
		}
		$this->y -= 2;
	}

	/**
	 * Add a horizontal rule.
	 */
	public function hr() {
		$this->ensure( 12 );
		$this->pages[ $this->page ][] = array( 'hr', $this->y - 2 );
		$this->y -= 12;
	}

	/**
	 * Add vertical space.
	 *
	 * @param float $points Points.
	 */
	public function spacer( $points = 8 ) {
		$this->y -= $points;
		if ( $this->y < self::MARGIN ) {
			$this->add_page();
		}
	}

	/**
	 * Render the PDF.
	 *
	 * @return string PDF binary.
	 */
	public function render() {
		if ( $this->page < 0 ) {
			$this->add_page();
		}
		$objects = array();
		// 1: catalog, 2: pages, then per page: page obj + content obj, then fonts.
		$page_ids = array();
		$id       = 3;
		foreach ( $this->pages as $p ) {
			$page_ids[] = $id;
			$id        += 2;
		}
		$font_regular = $id;
		$font_bold    = $id + 1;

		$objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
		$kids       = array();
		foreach ( $page_ids as $pid ) {
			$kids[] = $pid . ' 0 R';
		}
		$objects[2] = '<< /Type /Pages /Kids [' . implode( ' ', $kids ) . '] /Count ' . count( $page_ids ) . ' >>';

		foreach ( $this->pages as $i => $ops ) {
			$pid     = $page_ids[ $i ];
			$cid     = $pid + 1;
			$stream  = $this->content_stream( $ops );
			$objects[ $pid ] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 ' . self::PAGE_W . ' ' . self::PAGE_H . '] /Resources << /Font << /F1 ' . $font_regular . ' 0 R /F2 ' . $font_bold . ' 0 R >> >> /Contents ' . $cid . ' 0 R >>';
			$objects[ $cid ] = '<< /Length ' . strlen( $stream ) . ' >>' . "\nstream\n" . $stream . "\nendstream";
		}
		$objects[ $font_regular ] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>';
		$objects[ $font_bold ]    = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold >>';

		$pdf     = "%PDF-1.4\n";
		$offsets = array();
		$max     = max( array_keys( $objects ) );
		for ( $i = 1; $i <= $max; $i++ ) {
			if ( ! isset( $objects[ $i ] ) ) {
				continue;
			}
			$offsets[ $i ] = strlen( $pdf );
			$pdf          .= $i . " 0 obj\n" . $objects[ $i ] . "\nendobj\n";
		}
		$xref_pos = strlen( $pdf );
		$pdf     .= 'xref' . "\n" . '0 ' . ( $max + 1 ) . "\n";
		$pdf     .= "0000000000 65535 f \n";
		for ( $i = 1; $i <= $max; $i++ ) {
			if ( ! isset( $offsets[ $i ] ) ) {
				$pdf .= "0000000000 00000 f \n";
			} else {
				$pdf .= sprintf( "%010d 00000 n \n", $offsets[ $i ] );
			}
		}
		$pdf .= 'trailer' . "\n" . '<< /Size ' . ( $max + 1 ) . ' /Root 1 0 R >>' . "\n";
		$pdf .= 'startxref' . "\n" . $xref_pos . "\n" . '%%EOF';
		return $pdf;
	}

	/**
	 * Build a content stream from ops.
	 *
	 * @param array $ops Ops.
	 * @return string
	 */
	private function content_stream( $ops ) {
		$out = '';
		foreach ( $ops as $op ) {
			if ( 'hr' === $op[0] ) {
				$y    = round( $op[1], 2 );
				$out .= '0.6 w 0.7 0.7 0.7 RG ' . self::MARGIN . ' ' . $y . ' m ' . ( self::PAGE_W - self::MARGIN ) . ' ' . $y . " l S\n";
				continue;
			}
			list( , $text, $x, $y, $size, $font ) = $op;
			$out .= "BT /" . $font . " " . $size . " Tf " . round( $x, 2 ) . " " . round( $y, 2 ) . " Td (" . $text . ") Tj ET\n";
		}
		return $out;
	}
}
