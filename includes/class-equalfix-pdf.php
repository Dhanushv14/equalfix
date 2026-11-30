<?php
/**
 * EqualFix — Minimal pure-PHP PDF writer
 *
 * Generates a valid PDF with no binary dependencies: built-in
 * Helvetica / Helvetica-Bold (no font embedding needed), word-wrapped
 * text, headings, bullets, horizontal rules, and automatic page breaks.
 *
 * On top of the original text-only writer, this version adds the
 * drawing primitives the designed client report needs: filled and
 * stroked rectangles (optionally rounded), circles, donut sectors,
 * JPEG image embedding, and clickable link annotations, all still
 * plain PDF operators assembled by hand. Text is measured with the
 * real Helvetica AFM widths (Helvetica and Helvetica-Bold share the
 * same advance widths), so right-aligned, centred and fitted text
 * lands where the layout says it should.
 *
 * This is a report generator, not a general PDF library. Keep it
 * small and obviously correct: objects, xref table with byte
 * offsets, trailer.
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
	 * Link annotations per page: page index => list of
	 * array( x1, y1, x2, y2, url ).
	 *
	 * @var array
	 */
	private $links = array();

	/**
	 * Embedded JPEG images: list of
	 * array( bytes, px_w, px_h ).
	 *
	 * @var array
	 */
	private $images = array();

	/**
	 * Current page index.
	 *
	 * @var int
	 */
	private $page = -1;

	/**
	 * Current Y cursor (PDF coordinates: the baseline the
	 * flow layout is working down from).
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
	 * Number of pages built so far.
	 *
	 * @return int
	 */
	public function page_count() {
		return count( $this->pages );
	}

	/**
	 * Current Y cursor.
	 *
	 * @return float
	 */
	public function cursor() {
		return $this->y;
	}

	/**
	 * Move the Y cursor.
	 *
	 * @param float $y New cursor.
	 */
	public function set_cursor( $y ) {
		$this->y = $y;
	}

	/**
	 * Ensure there is a current page with room for $need points
	 * below the cursor; start a new page when there is not.
	 *
	 * @param float $need Vertical space needed.
	 * @return bool True when a new page was started.
	 */
	public function need( $need ) {
		if ( $this->page < 0 || $this->y - $need < self::MARGIN ) {
			$this->add_page();
			return true;
		}
		return false;
	}

	/**
	 * Ensure there is a current page with room for $need points.
	 *
	 * @param float $need Vertical space needed.
	 */
	private function ensure( $need ) {
		$this->need( $need );
	}

	/* ------------------------------------------------------------------ */
	/* Text measurement (Helvetica AFM widths).                           */
	/* ------------------------------------------------------------------ */

	/**
	 * Helvetica advance widths, units per 1000 em, for byte
	 * values 32..126. Helvetica-Bold shares these widths.
	 *
	 * @return array int => int
	 */
	private static function afm() {
		static $table = null;
		if ( null === $table ) {
			$table = array(
				32 => 278, 33 => 278, 34 => 355, 35 => 556, 36 => 556, 37 => 889,
				38 => 667, 39 => 191, 40 => 333, 41 => 333, 42 => 278, 43 => 584,
				44 => 278, 45 => 333, 46 => 278, 47 => 278, 48 => 556, 49 => 556,
				50 => 556, 51 => 556, 52 => 556, 53 => 556, 54 => 556, 55 => 556,
				56 => 556, 57 => 556, 58 => 278, 59 => 278, 60 => 584, 61 => 584,
				62 => 584, 63 => 556, 64 => 1015, 65 => 667, 66 => 667, 67 => 722,
				68 => 722, 69 => 667, 70 => 611, 71 => 778, 72 => 722, 73 => 278,
				74 => 500, 75 => 667, 76 => 556, 77 => 833, 78 => 722, 79 => 778,
				80 => 667, 81 => 778, 82 => 722, 83 => 667, 84 => 611, 85 => 722,
				86 => 667, 87 => 944, 88 => 667, 89 => 667, 90 => 611, 91 => 278,
				92 => 278, 93 => 278, 94 => 469, 95 => 556, 96 => 222, 97 => 556,
				98 => 556, 99 => 500, 100 => 556, 101 => 556, 102 => 278, 103 => 556,
				104 => 556, 105 => 222, 106 => 222, 107 => 500, 108 => 222, 109 => 833,
				110 => 556, 111 => 556, 112 => 556, 113 => 556, 114 => 333, 115 => 500,
				116 => 278, 117 => 556, 118 => 500, 119 => 722, 120 => 500, 121 => 500,
				122 => 500, 123 => 334, 124 => 260, 125 => 334, 126 => 584,
			);
		}
		return $table;
	}

	/**
	 * Width of a string in points at a font size, using the
	 * real Helvetica metrics. The string is measured after
	 * the same ASCII cleaning the renderer applies, so the
	 * measurement matches what is actually drawn.
	 *
	 * @param string $text Text.
	 * @param float  $size Font size.
	 * @return float
	 */
	public function text_width( $text, $size ) {
		$text  = $this->clean_measure( $text );
		$table = self::afm();
		$units = 0;
		$len   = strlen( $text );
		for ( $i = 0; $i < $len; $i++ ) {
			$c       = ord( $text[ $i ] );
			$units  += isset( $table[ $c ] ) ? $table[ $c ] : 556;
		}
		return $units * $size / 1000;
	}

	/**
	 * The largest font size, at or below $size, at which the
	 * text fits $maxw points. Never below 6.
	 *
	 * @param string $text Text.
	 * @param float  $size Starting font size.
	 * @param float  $maxw Maximum width.
	 * @return float
	 */
	public function fit_size( $text, $size, $maxw ) {
		while ( $size > 6 && $this->text_width( $text, $size ) > $maxw ) {
			$size -= 0.5;
		}
		return $size;
	}

	/**
	 * Word-wrap text to an explicit width, measured with the
	 * real metrics. Long words (URLs) are hard-split.
	 *
	 * @param string $text Text.
	 * @param float  $size Font size.
	 * @param float  $maxw Line width in points.
	 * @return array Lines.
	 */
	public function wrap_text( $text, $size, $maxw ) {
		$lines = array();
		foreach ( explode( "\n", (string) $text ) as $para ) {
			$words = preg_split( '/\s+/', trim( $para ) );
			$line  = '';
			foreach ( $words as $word ) {
				if ( '' === $word ) {
					continue;
				}
				if ( $this->text_width( $word, $size ) > $maxw ) {
					if ( '' !== $line ) {
						$lines[] = $line;
						$line    = '';
					}
					while ( $this->text_width( $word, $size ) > $maxw && strlen( $word ) > 1 ) {
						$cut = 1;
						while ( $cut < strlen( $word ) && $this->text_width( substr( $word, 0, $cut + 1 ), $size ) <= $maxw ) {
							$cut++;
						}
						$lines[] = substr( $word, 0, $cut );
						$word    = substr( $word, $cut );
					}
				}
				$try = '' === $line ? $word : $line . ' ' . $word;
				if ( $this->text_width( $try, $size ) > $maxw && '' !== $line ) {
					$lines[] = $line;
					$line    = $word;
				} else {
					$line = $try;
				}
			}
			$lines[] = $line;
		}
		return $lines;
	}

	/**
	 * Clean text for measuring: the renderer's clean()
	 * escapes PDF syntax characters, which would corrupt a
	 * measurement; measuring needs the transliteration only.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private function clean_measure( $text ) {
		$text = (string) $text;
		if ( function_exists( 'iconv' ) ) {
			$conv = @iconv( 'UTF-8', 'ASCII//TRANSLIT//IGNORE', $text ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( false !== $conv ) {
				$text = $conv;
			}
		}
		return preg_replace( '/[^\x20-\x7E]/', '', $text );
	}

	/* ------------------------------------------------------------------ */
	/* Colours.                                                           */
	/* ------------------------------------------------------------------ */

	/**
	 * A hex colour ("#1d4ed8" or "1d4ed8") as an "r g b"
	 * operator string with 0..1 components.
	 *
	 * @param string $hex Hex colour.
	 * @return string
	 */
	public static function rgb( $hex ) {
		$hex = ltrim( (string) $hex, '#' );
		if ( 3 === strlen( $hex ) ) {
			$hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
		}
		$r = hexdec( substr( $hex, 0, 2 ) ) / 255;
		$g = hexdec( substr( $hex, 2, 2 ) ) / 255;
		$b = hexdec( substr( $hex, 4, 2 ) ) / 255;
		return round( $r, 4 ) . ' ' . round( $g, 4 ) . ' ' . round( $b, 4 );
	}

	/* ------------------------------------------------------------------ */
	/* Drawing primitives (absolute positions, PDF coordinates).          */
	/* ------------------------------------------------------------------ */

	/**
	 * Draw one line of text at an absolute position.
	 *
	 * @param string      $text  Text.
	 * @param float       $x     Left position (adjusted by $align).
	 * @param float       $y     Baseline.
	 * @param float       $size  Font size.
	 * @param string      $font  F1 regular, F2 bold.
	 * @param string|null $color Hex colour, or null for black.
	 * @param string      $align left, center or right.
	 * @return float The drawn width in points.
	 */
	public function draw_text( $text, $x, $y, $size, $font = 'F1', $color = null, $align = 'left' ) {
		if ( $this->page < 0 ) {
			$this->add_page();
		}
		$w = $this->text_width( $text, $size );
		if ( 'right' === $align ) {
			$x -= $w;
		} elseif ( 'center' === $align ) {
			$x -= $w / 2;
		}
		$this->pages[ $this->page ][] = array( 't', $this->clean( $text ), $x, $y, $size, $font, $color );
		return $w;
	}

	/**
	 * Draw a filled and/or stroked rectangle. $y is the
	 * BOTTOM edge. Corners can be rounded with $radius.
	 *
	 * @param float       $x      Left edge.
	 * @param float       $y      Bottom edge.
	 * @param float       $w      Width.
	 * @param float       $h      Height.
	 * @param string|null $fill   Fill hex colour, or null.
	 * @param string|null $stroke Stroke hex colour, or null.
	 * @param float       $radius Corner radius.
	 */
	public function draw_rect( $x, $y, $w, $h, $fill = null, $stroke = null, $radius = 0 ) {
		if ( $this->page < 0 ) {
			$this->add_page();
		}
		$this->pages[ $this->page ][] = array( 'rect', $x, $y, $w, $h, $fill, $stroke, $radius );
	}

	/**
	 * Draw a filled circle.
	 *
	 * @param float  $cx   Centre X.
	 * @param float  $cy   Centre Y.
	 * @param float  $r    Radius.
	 * @param string $fill Fill hex colour.
	 */
	public function draw_circle( $cx, $cy, $r, $fill ) {
		if ( $this->page < 0 ) {
			$this->add_page();
		}
		$this->pages[ $this->page ][] = array( 'circ', $cx, $cy, $r, $fill );
	}

	/**
	 * Draw one filled donut (annular) sector. Angles are in
	 * degrees, 0 at east, increasing counter-clockwise (PDF
	 * coordinates). Pass $a1 > $a2 to sweep clockwise.
	 *
	 * @param float  $cx   Centre X.
	 * @param float  $cy   Centre Y.
	 * @param float  $r_out Outer radius.
	 * @param float  $r_in  Inner radius.
	 * @param float  $a1   Start angle.
	 * @param float  $a2   End angle.
	 * @param string $fill Fill hex colour.
	 */
	public function draw_sector( $cx, $cy, $r_out, $r_in, $a1, $a2, $fill ) {
		if ( $this->page < 0 ) {
			$this->add_page();
		}
		$this->pages[ $this->page ][] = array( 'sector', $cx, $cy, $r_out, $r_in, $a1, $a2, $fill );
	}

	/**
	 * Register a JPEG image for embedding.
	 *
	 * @param string $bytes JPEG bytes.
	 * @param int    $px_w  Pixel width.
	 * @param int    $px_h  Pixel height.
	 * @return int Image index (0-based).
	 */
	public function add_image_jpeg( $bytes, $px_w, $px_h ) {
		$this->images[] = array( $bytes, (int) $px_w, (int) $px_h );
		return count( $this->images ) - 1;
	}

	/**
	 * Draw a registered image. $y is the BOTTOM edge.
	 *
	 * @param int   $index Image index from add_image_jpeg().
	 * @param float $x     Left edge.
	 * @param float $y     Bottom edge.
	 * @param float $w     Drawn width.
	 * @param float $h     Drawn height.
	 */
	public function draw_image( $index, $x, $y, $w, $h ) {
		if ( $this->page < 0 ) {
			$this->add_page();
		}
		$this->pages[ $this->page ][] = array( 'img', (int) $index, $x, $y, $w, $h );
	}

	/**
	 * Add a clickable link annotation to the current page.
	 *
	 * @param float  $x1 Left.
	 * @param float  $y1 Bottom.
	 * @param float  $x2 Right.
	 * @param float  $y2 Top.
	 * @param string $url Target URL.
	 */
	public function add_link( $x1, $y1, $x2, $y2, $url ) {
		if ( $this->page < 0 ) {
			$this->add_page();
		}
		$this->links[ $this->page ][] = array( $x1, $y1, $x2, $y2, (string) $url );
	}

	/**
	 * Run a callback once per page with that page current,
	 * so a caller can stamp the same furniture (a footer)
	 * on every page after the body is built, when the total
	 * page count is known. The flow cursor is not disturbed.
	 *
	 * @param callable $fn function( EqualFix_PDF $pdf, int $index, int $total ).
	 */
	public function stamp_every_page( $fn ) {
		$total  = count( $this->pages );
		$keep   = $this->page;
		$keep_y = $this->y;
		for ( $i = 0; $i < $total; $i++ ) {
			$this->page = $i;
			call_user_func( $fn, $this, $i, $total );
		}
		$this->page = $keep;
		$this->y    = $keep_y;
	}

	/* ------------------------------------------------------------------ */
	/* Legacy flow API (kept: the original text layout helpers).            */
	/* ------------------------------------------------------------------ */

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
		$this->pages[ $this->page ][] = array( 't', $text, $x, $y, $size, $font, null );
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

	/* ------------------------------------------------------------------ */
	/* Rendering.                                                         */
	/* ------------------------------------------------------------------ */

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
		// Object plan: 1 catalog, 2 pages; per page a page object
		// and a content object; then image objects; then one
		// object per link annotation; then the two fonts.
		$page_ids = array();
		$id       = 3;
		foreach ( $this->pages as $p ) {
			$page_ids[] = $id;
			$id        += 2;
		}
		$image_ids = array();
		foreach ( $this->images as $i => $img ) {
			$image_ids[ $i ] = $id;
			$id++;
		}
		$annot_ids = array(); // page index => array of object ids.
		foreach ( $this->links as $pi => $page_links ) {
			foreach ( $page_links as $li => $link ) {
				$annot_ids[ $pi ][ $li ] = $id;
				$id++;
			}
		}
		$font_regular = $id;
		$font_bold    = $id + 1;

		$objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
		$kids       = array();
		foreach ( $page_ids as $pid ) {
			$kids[] = $pid . ' 0 R';
		}
		$objects[2] = '<< /Type /Pages /Kids [' . implode( ' ', $kids ) . '] /Count ' . count( $page_ids ) . ' >>';

		$xobjects = '';
		if ( ! empty( $image_ids ) ) {
			$parts = array();
			foreach ( $image_ids as $i => $iid ) {
				$parts[] = '/Im' . $i . ' ' . $iid . ' 0 R';
			}
			$xobjects = ' /XObject << ' . implode( ' ', $parts ) . ' >>';
		}

		foreach ( $this->pages as $i => $ops ) {
			$pid     = $page_ids[ $i ];
			$cid     = $pid + 1;
			$stream  = $this->content_stream( $ops );
			$annots  = '';
			if ( isset( $annot_ids[ $i ] ) ) {
				$refs = array();
				foreach ( $annot_ids[ $i ] as $aid ) {
					$refs[] = $aid . ' 0 R';
				}
				$annots = ' /Annots [' . implode( ' ', $refs ) . ']';
			}
			$objects[ $pid ] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 ' . self::PAGE_W . ' ' . self::PAGE_H . '] /Resources << /Font << /F1 ' . $font_regular . ' 0 R /F2 ' . $font_bold . ' 0 R >>' . $xobjects . ' >> /Contents ' . $cid . ' 0 R' . $annots . ' >>';
			$objects[ $cid ] = '<< /Length ' . strlen( $stream ) . ' >>' . "\nstream\n" . $stream . "\nendstream";
		}
		foreach ( $this->images as $i => $img ) {
			$iid              = $image_ids[ $i ];
			$objects[ $iid ]  = '<< /Type /XObject /Subtype /Image /Width ' . $img[1] . ' /Height ' . $img[2] . ' /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length ' . strlen( $img[0] ) . ' >>' . "\nstream\n" . $img[0] . "\nendstream";
		}
		foreach ( $this->links as $pi => $page_links ) {
			foreach ( $page_links as $li => $link ) {
				$aid             = $annot_ids[ $pi ][ $li ];
				$rect            = round( $link[0], 2 ) . ' ' . round( $link[1], 2 ) . ' ' . round( $link[2], 2 ) . ' ' . round( $link[3], 2 );
				$uri             = str_replace( array( '\\', '(', ')' ), array( '\\\\', '\\(', '\\)' ), $link[4] );
				$objects[ $aid ] = '<< /Type /Annot /Subtype /Link /Rect [' . $rect . '] /Border [0 0 0] /A << /S /URI /URI (' . $uri . ') >> >>';
			}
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
			switch ( $op[0] ) {
				case 'hr':
					$y    = round( $op[1], 2 );
					$out .= '0.6 w 0.7 0.7 0.7 RG ' . self::MARGIN . ' ' . $y . ' m ' . ( self::PAGE_W - self::MARGIN ) . ' ' . $y . " l S\n";
					break;
				case 't':
					list( , $text, $x, $y, $size, $font, $color ) = $op;
					if ( null !== $color ) {
						$out .= self::rgb( $color ) . " rg\n";
					}
					$out .= 'BT /' . $font . ' ' . $size . ' Tf ' . round( $x, 2 ) . ' ' . round( $y, 2 ) . ' Td (' . $text . ") Tj ET\n";
					if ( null !== $color ) {
						$out .= "0 0 0 rg\n";
					}
					break;
				case 'rect':
					list( , $x, $y, $w, $h, $fill, $stroke, $radius ) = $op;
					$out .= $this->rect_path( $x, $y, $w, $h, $radius );
					$out .= $this->paint( $fill, $stroke );
					break;
				case 'circ':
					list( , $cx, $cy, $r, $fill ) = $op;
					$out .= $this->arc_path( $cx, $cy, $r, 0, 360 );
					$out .= self::rgb( $fill ) . " rg f\n";
					break;
				case 'sector':
					list( , $cx, $cy, $r_out, $r_in, $a1, $a2, $fill ) = $op;
					$out .= $this->sector_path( $cx, $cy, $r_out, $r_in, $a1, $a2 );
					$out .= self::rgb( $fill ) . " rg f\n";
					break;
				case 'img':
					list( , $index, $x, $y, $w, $h ) = $op;
					$out .= 'q ' . round( $w, 2 ) . ' 0 0 ' . round( $h, 2 ) . ' ' . round( $x, 2 ) . ' ' . round( $y, 2 ) . ' cm /Im' . $index . " Do Q\n";
					break;
			}
		}
		return $out;
	}

	/**
	 * Paint operators for a path: fill, stroke, or both.
	 *
	 * @param string|null $fill   Fill hex colour.
	 * @param string|null $stroke Stroke hex colour.
	 * @return string
	 */
	private function paint( $fill, $stroke ) {
		$out = '';
		if ( null !== $fill ) {
			$out .= self::rgb( $fill ) . " rg\n";
		}
		if ( null !== $stroke ) {
			$out .= self::rgb( $stroke ) . " RG 0.8 w\n";
		}
		if ( null !== $fill && null !== $stroke ) {
			$out .= "B\n";
		} elseif ( null !== $fill ) {
			$out .= "f\n";
		} elseif ( null !== $stroke ) {
			$out .= "S\n";
		} else {
			$out .= "n\n";
		}
		return $out;
	}

	/**
	 * Path for a rectangle, rounded when $radius > 0.
	 *
	 * @param float $x Left.
	 * @param float $y Bottom.
	 * @param float $w Width.
	 * @param float $h Height.
	 * @param float $radius Corner radius.
	 * @return string
	 */
	private function rect_path( $x, $y, $w, $h, $radius ) {
		$x2 = $x + $w;
		$y2 = $y + $h;
		if ( $radius <= 0 ) {
			return round( $x, 2 ) . ' ' . round( $y, 2 ) . ' ' . round( $w, 2 ) . ' ' . round( $h, 2 ) . " re\n";
		}
		$r = min( $radius, $w / 2, $h / 2 );
		$k = 0.5523 * $r;
		$p = '';
		$p .= round( $x + $r, 2 ) . ' ' . round( $y, 2 ) . " m\n";
		$p .= round( $x2 - $r, 2 ) . ' ' . round( $y, 2 ) . ' l ' . round( $x2 - $r + $k, 2 ) . ' ' . round( $y, 2 ) . ' ' . round( $x2, 2 ) . ' ' . round( $y + $r - $k, 2 ) . ' ' . round( $x2, 2 ) . ' ' . round( $y + $r, 2 ) . " c\n";
		$p .= round( $x2, 2 ) . ' ' . round( $y2 - $r, 2 ) . ' l ' . round( $x2, 2 ) . ' ' . round( $y2 - $r + $k, 2 ) . ' ' . round( $x2 - $r + $k, 2 ) . ' ' . round( $y2, 2 ) . ' ' . round( $x2 - $r, 2 ) . ' ' . round( $y2, 2 ) . " c\n";
		$p .= round( $x + $r, 2 ) . ' ' . round( $y2, 2 ) . ' l ' . round( $x + $r - $k, 2 ) . ' ' . round( $y2, 2 ) . ' ' . round( $x, 2 ) . ' ' . round( $y2 - $r + $k, 2 ) . ' ' . round( $x, 2 ) . ' ' . round( $y2 - $r, 2 ) . " c\n";
		$p .= round( $x, 2 ) . ' ' . round( $y + $r, 2 ) . ' l ' . round( $x, 2 ) . ' ' . round( $y + $r - $k, 2 ) . ' ' . round( $x + $r - $k, 2 ) . ' ' . round( $y, 2 ) . ' ' . round( $x + $r, 2 ) . ' ' . round( $y, 2 ) . " c\n";
		$p .= "h\n";
		return $p;
	}

	/**
	 * Path approximating a circular arc with cubic beziers.
	 * Angles in degrees, 0 at east, counter-clockwise.
	 *
	 * @param float $cx   Centre X.
	 * @param float $cy   Centre Y.
	 * @param float $r    Radius.
	 * @param float $a1   Start angle.
	 * @param float $a2   End angle.
	 * @param bool  $move Emit the initial move operator. False
	 *                    when the arc continues an existing
	 *                    path (the inner arc of a sector): a
	 *                    move there would split the path and
	 *                    the fill would close each piece with
	 *                    a chord instead of following the ring.
	 * @return string
	 */
	private function arc_path( $cx, $cy, $r, $a1, $a2, $move = true ) {
		$sweep = $a2 - $a1;
		if ( 0 == $sweep ) {
			return '';
		}
		$steps = max( 1, (int) ceil( abs( $sweep ) / 90 ) );
		$step  = $sweep / $steps;
		$p     = '';
		for ( $i = 0; $i < $steps; $i++ ) {
			$t1 = deg2rad( $a1 + $i * $step );
			$t2 = deg2rad( $a1 + ( $i + 1 ) * $step );
			$x1 = $cx + $r * cos( $t1 );
			$y1 = $cy + $r * sin( $t1 );
			$x4 = $cx + $r * cos( $t2 );
			$y4 = $cy + $r * sin( $t2 );
			$k  = ( 4 / 3 ) * tan( ( $t2 - $t1 ) / 4 ) * $r;
			$x2 = $x1 - $k * sin( $t1 );
			$y2 = $y1 + $k * cos( $t1 );
			$x3 = $x4 + $k * sin( $t2 );
			$y3 = $y4 - $k * cos( $t2 );
			if ( 0 === $i && $move ) {
				$p .= round( $x1, 2 ) . ' ' . round( $y1, 2 ) . " m\n";
			}
			$p .= round( $x2, 2 ) . ' ' . round( $y2, 2 ) . ' ' . round( $x3, 2 ) . ' ' . round( $y3, 2 ) . ' ' . round( $x4, 2 ) . ' ' . round( $y4, 2 ) . " c\n";
		}
		return $p;
	}

	/**
	 * Path for a donut sector: outer arc, line in, inner arc
	 * back, close.
	 *
	 * @param float $cx Centre X.
	 * @param float $cy Centre Y.
	 * @param float $r_out Outer radius.
	 * @param float $r_in  Inner radius.
	 * @param float $a1 Start angle.
	 * @param float $a2 End angle.
	 * @return string
	 */
	private function sector_path( $cx, $cy, $r_out, $r_in, $a1, $a2 ) {
		$p  = $this->arc_path( $cx, $cy, $r_out, $a1, $a2 );
		$t2 = deg2rad( $a2 );
		$p .= round( $cx + $r_in * cos( $t2 ), 2 ) . ' ' . round( $cy + $r_in * sin( $t2 ), 2 ) . " l\n";
		$p .= $this->arc_path( $cx, $cy, $r_in, $a2, $a1, false );
		$p .= "h\n";
		return $p;
	}
}
