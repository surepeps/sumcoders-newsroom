<?php
/**
 * Lays out an e-copy edition as newspaper pages on a Pdf: front page with masthead, lead story and
 * teasers that point to inside pages, then one or more pages per section with stories flowing down
 * justified columns.
 *
 * Input is prepared by Ecopy::collect(): plain story arrays, no WordPress lookups happen here except
 * picture loading through the $picture callback.
 *
 * @package EditorialOS\Newsroom
 */

namespace EditorialOS\Newsroom;

defined( 'ABSPATH' ) || exit;

final class Ecopy_Press {

	/** @var Pdf */
	public $pdf;
	private $o;
	private $m;      // page margin
	private $g;      // column gutter
	private $n;      // columns
	private $cw;     // column width
	private $top;    // first content line under the running head
	private $bottom; // last usable y above the footer
	private $col     = 0;
	private $y       = 0;
	private $col_top = 0;
	private $section = '';
	private $front   = false; // drawing the front page: never start a new page
	private $full    = false; // front page ran out of room
	private $picture;
	private $ink     = '#111111';
	private $muted   = '#5b5f66';
	private $rule    = '#c9ccd1';
	private $accent  = '#c8102e';
	private $bs;     // body size
	private $bl;     // body leading

	/** story id => first page (1-based) it appears on */
	public $placed = array();

	/**
	 * @param array    $o       layout options: paper [w,h], columns, name, tagline, date_label, site, edition_no, accent, gray, masthead_logo
	 * @param callable $picture fn( $attachment_id, $ratio ) => image key or ''
	 */
	public function __construct( Pdf $pdf, array $o, callable $picture ) {
		$this->pdf     = $pdf;
		$this->o       = $o;
		$this->picture = $picture;
		$small         = $pdf->w < 700;
		$this->m       = $small ? 30 : 40;
		$this->g       = $small ? 11 : 13;
		$this->n       = max( 2, min( 6, (int) $o['columns'] ) );
		$this->cw      = ( $pdf->w - 2 * $this->m - ( $this->n - 1 ) * $this->g ) / $this->n;
		$this->bs      = $small ? 8.6 : 9.4;
		$this->bl      = $small ? 11.2 : 12.2;
		$this->top     = $this->m + 26;
		$this->bottom  = $pdf->h - $this->m - 14;
		if ( ! empty( $o['accent'] ) && preg_match( '/^#[0-9a-f]{6}$/i', $o['accent'] ) ) {
			$this->accent = $o['accent'];
		}
		if ( ! empty( $o['gray'] ) ) {
			$this->accent = '#222222';
		}
	}

	/* ================================================================ Text helpers */

	private function w( $s, $font, $size ) {
		return $this->pdf->width( $s, $font, $size );
	}

	/** Break text into lines no wider than $width. Returns arrays of words per line. */
	private function wrap( $text, $font, $size, $width ) {
		$words = preg_split( '/\s+/u', trim( (string) $text ), -1, PREG_SPLIT_NO_EMPTY );
		$lines = array();
		$line  = array();
		$lw    = 0;
		$space = $this->w( ' ', $font, $size );
		foreach ( $words as $word ) {
			$ww = $this->w( $word, $font, $size );
			if ( $ww > $width ) { // a word longer than the column: cut it
				if ( $line ) {
					$lines[] = $line;
					$line    = array();
					$lw      = 0;
				}
				$piece = '';
				foreach ( preg_split( '//u', $word, -1, PREG_SPLIT_NO_EMPTY ) as $ch ) {
					if ( '' !== $piece && $this->w( $piece . $ch, $font, $size ) > $width ) {
						$lines[] = array( $piece );
						$piece   = '';
					}
					$piece .= $ch;
				}
				$line = array( $piece );
				$lw   = $this->w( $piece, $font, $size );
				continue;
			}
			if ( $line && $lw + $space + $ww > $width ) {
				$lines[] = $line;
				$line    = array();
				$lw      = 0;
			}
			$lw    += ( $line ? $space : 0 ) + $ww;
			$line[] = $word;
		}
		if ( $line ) {
			$lines[] = $line;
		}
		return $lines;
	}

	/** Draw one line; justified unless it is the last line or would gape. */
	private function draw_line( $x, $y, array $words, $font, $size, $color, $width, $justify, $center = false ) {
		$space = $this->w( ' ', $font, $size );
		$sum   = 0;
		foreach ( $words as $wd ) {
			$sum += $this->w( $wd, $font, $size );
		}
		$gaps = count( $words ) - 1;
		$gap  = $space;
		if ( $justify && $gaps > 0 ) {
			$j = ( $width - $sum ) / $gaps;
			if ( $j <= $space * 3.2 ) {
				$gap = max( $space * 0.8, $j );
			}
		}
		if ( $center ) {
			$x += ( $width - ( $sum + $gaps * $gap ) ) / 2;
		}
		$this->pdf->words( $x, $y, $words, $font, $size, $color, $gap );
	}

	/** Lines fitted to a width, shrinking the size until it fits $max lines. */
	private function fit( $text, $font, $size, $min, $width, $max ) {
		for ( $s = $size; $s >= $min; $s -= 1 ) {
			$lines = $this->wrap( $text, $font, $s, $width );
			if ( count( $lines ) <= $max ) {
				return array( $lines, $s );
			}
		}
		return array( array_slice( $this->wrap( $text, $font, $min, $width ), 0, $max ), $min );
	}

	/* ================================================================ Page furniture */

	private function x() {
		return $this->m + $this->col * ( $this->cw + $this->g );
	}

	private function footer( $num ) {
		$p = $this->pdf;
		$y = $p->h - $this->m - 6;
		$p->line( $this->m, $y, $p->w - $this->m, $y, 0.5, $this->rule );
		$p->text( $this->m, $y + 11, $this->o['name'] . ' · ' . $this->o['site'], 'sans', 7, $this->muted );
		$label = sprintf( /* translators: %d: page number */ __( 'Page %d', 'sumcoders-newsroom' ), $num );
		$p->text( $p->w - $this->m - $this->w( $label, 'sansb', 7 ), $y + 11, $label, 'sansb', 7, $this->muted );
	}

	private function running_head( $label ) {
		$p = $this->pdf;
		$y = $this->m + 9;
		$p->text( $this->m, $y, mb_strtoupper( $label ), 'sansb', 8, $this->accent );
		$name = $this->o['name'];
		$p->text( ( $p->w - $this->w( $name, 'serifb', 10 ) ) / 2, $y + 0.5, $name, 'serifb', 10, $this->ink );
		$d = $this->o['date_label'];
		$p->text( $p->w - $this->m - $this->w( $d, 'sans', 7.5 ), $y, $d, 'sans', 7.5, $this->muted );
		$p->line( $this->m, $y + 6, $p->w - $this->m, $y + 6, 1.2, $this->ink );
	}

	private function new_page( $label ) {
		$this->pdf->add_page();
		$this->running_head( $label );
		$this->footer( $this->pdf->page_count() );
		$this->col     = 0;
		$this->col_top = $this->top;
		$this->y       = $this->top;
	}

	private function next_col() {
		if ( $this->col + 1 < $this->n ) {
			$this->col++;
			$this->y = $this->col_top;
			return;
		}
		if ( $this->front ) {
			$this->full = true;
			return;
		}
		/* translators: %s: section name */
		$this->new_page( sprintf( __( '%s (continued)', 'sumcoders-newsroom' ), $this->section ) );
	}

	/** Make room for $h points in the current column; moves on when it does not fit. */
	private function room( $h ) {
		if ( $this->full ) {
			return false;
		}
		if ( $this->y + $h > $this->bottom && $this->y > $this->col_top + 0.1 ) {
			$this->next_col();
		}
		return ! $this->full;
	}

	private function fresh_region() {
		return 0 === $this->col && abs( $this->y - $this->col_top ) < 0.1;
	}

	/* ================================================================ Column elements */

	private function col_lines( array $lines, $font, $size, $lead, $color, $justify, $indent = 0 ) {
		$last = count( $lines ) - 1;
		foreach ( $lines as $i => $words ) {
			if ( ! $this->room( $lead ) ) {
				return false;
			}
			$this->draw_line( $this->x() + $indent, $this->y + $size, $words, $font, $size, $color, $this->cw - $indent, $justify && $i < $last );
			$this->y += $lead;
		}
		return true;
	}

	private function col_headline( $text, $size ) {
		$lines = $this->wrap( $text, 'serifb', $size, $this->cw );
		$lead  = $size * 1.12;
		// Keep the headline with at least three lines of text.
		$this->room( count( $lines ) * $lead + 3 * $this->bl + 4 );
		$this->col_lines( $lines, 'serifb', $size, $lead, $this->ink, false );
		$this->y += 3;
	}

	private function col_small( $text, $font = 'sans', $size = 7, $color = null ) {
		$this->col_lines( $this->wrap( $text, $font, $size, $this->cw ), $font, $size, $size * 1.3, $color ? $color : $this->muted, false );
	}

	private function col_picture( $att, $caption ) {
		$ratio = 0.62;
		$key   = $att ? call_user_func( $this->picture, $att, $ratio ) : '';
		if ( ! $key ) {
			return;
		}
		$h = $this->cw * $ratio;
		if ( ! $this->room( $h + 14 ) ) {
			return;
		}
		$this->pdf->image( $key, $this->x(), $this->y, $this->cw, $h );
		$this->y += $h + 3;
		if ( $caption ) {
			$this->col_small( $caption, 'sans', 6.6 );
		}
		$this->y += 3;
	}

	private function col_body( array $blocks ) {
		foreach ( $blocks as $i => $b ) {
			if ( $this->full ) {
				return;
			}
			switch ( $b[0] ) {
				case 'h':
					$this->y += 2;
					$lines    = $this->wrap( $b[1], 'serifb', $this->bs + 0.6, $this->cw );
					$this->room( count( $lines ) * $this->bl + 2 * $this->bl );
					$this->col_lines( $lines, 'serifb', $this->bs + 0.6, $this->bl, $this->ink, false );
					break;
				case 'q':
					$this->col_lines( $this->wrap( $b[1], 'sansi', $this->bs + 0.4, $this->cw - 8 ), 'sansi', $this->bs + 0.4, $this->bl + 0.6, $this->ink, false, 8 );
					$this->y += 2;
					break;
				case 'li':
					$this->col_lines( $this->wrap( '• ' . $b[1], 'serif', $this->bs, $this->cw - 6 ), 'serif', $this->bs, $this->bl, $this->ink, true, 6 );
					break;
				default:
					$lines = $this->wrap( $b[1], 'serif', $this->bs, $this->cw );
					// Indent paragraphs after the first, newspaper style.
					if ( $i > 0 && $lines ) {
						$lines = $this->wrap( "\u{2003}" . $b[1], 'serif', $this->bs, $this->cw );
					}
					$this->col_lines( $lines, 'serif', $this->bs, $this->bl, $this->ink, true );
					$this->y += 1.5;
			}
		}
	}

	private function story_end( array $s ) {
		if ( $this->full ) {
			return;
		}
		$label = $s['cut'] ? __( 'Continue reading:', 'sumcoders-newsroom' ) : __( 'Online:', 'sumcoders-newsroom' );
		$text  = $label . ' ' . $s['short'];
		$this->room( 10 );
		if ( $this->full ) {
			return;
		}
		$this->pdf->text( $this->x(), $this->y + 7, $text, 'sansb', 6.6, $this->accent );
		$this->pdf->link( $this->x(), $this->y, min( $this->cw, $this->w( $text, 'sansb', 6.6 ) ), 9, $s['url'] );
		$this->y += 11;
		$this->pdf->line( $this->x(), $this->y, $this->x() + $this->cw, $this->y, 0.5, $this->rule );
		$this->y += 8;
	}

	private function kicker( $x, $y, $text ) {
		$this->pdf->text( $x, $y, mb_strtoupper( $text ), 'sansb', 7.4, $this->accent );
	}

	/* ================================================================ Spanning (full width) parts */

	private function span_story_top( array $s, $size, $min, $max_lines, $with_picture, $pic_ratio ) {
		$p     = $this->pdf;
		$x     = $this->m;
		$width = $p->w - 2 * $this->m;
		if ( $s['kicker'] ) {
			$this->kicker( $x, $this->y + 7, $s['kicker'] );
			$this->y += 11;
		}
		list( $lines, $sz ) = $this->fit( $s['title'], 'serifb', $size, $min, $width, $max_lines );
		foreach ( $lines as $words ) {
			$this->draw_line( $x, $this->y + $sz * 0.95, $words, 'serifb', $sz, $this->ink, $width, false );
			$this->y += $sz * 1.1;
		}
		$this->y += 4;
		if ( $s['dek'] ) {
			foreach ( array_slice( $this->wrap( $s['dek'], 'sans', 11, $width ), 0, 3 ) as $words ) {
				$this->draw_line( $x, $this->y + 11, $words, 'sans', 11, '#33363b', $width, false );
				$this->y += 14;
			}
			$this->y += 3;
		}
		if ( $s['byline'] ) {
			$p->text( $x, $this->y + 7, $s['byline'], 'sansb', 7, $this->muted );
			$this->y += 12;
		}
		if ( $with_picture && $s['image'] ) {
			$key = call_user_func( $this->picture, $s['image'], $pic_ratio );
			if ( $key ) {
				$h = $width * $pic_ratio;
				$p->image( $key, $x, $this->y, $width, $h );
				$this->y += $h + 3;
				if ( $s['caption'] ) {
					$p->text( $x, $this->y + 6, $this->clip( $s['caption'], 'sans', 6.8, $width ), 'sans', 6.8, $this->muted );
					$this->y += 10;
				}
			}
		}
		$this->y      += 6;
		$this->col_top = $this->y;
	}

	private function clip( $text, $font, $size, $width ) {
		if ( $this->w( $text, $font, $size ) <= $width ) {
			return $text;
		}
		while ( mb_strlen( $text ) > 4 && $this->w( $text . '…', $font, $size ) > $width ) {
			$text = mb_substr( $text, 0, -1 );
		}
		return rtrim( $text ) . '…';
	}

	private function section_banner( $label ) {
		$p = $this->pdf;
		$p->rect( $this->m, $this->y, $p->w - 2 * $this->m, 20, $this->accent );
		$p->text( $this->m + 8, $this->y + 14, mb_strtoupper( $label ), 'sansb', 11, '#ffffff' );
		$this->y += 28;
	}

	private function col_section_bar( $label ) {
		$this->room( 18 + 6 * $this->bl );
		if ( $this->full ) {
			return;
		}
		$this->pdf->rect( $this->x(), $this->y, $this->cw, 15, $this->accent );
		$this->pdf->text( $this->x() + 5, $this->y + 10.8, mb_strtoupper( $label ), 'sansb', 8.4, '#ffffff' );
		$this->y += 21;
	}

	/* ================================================================ Inside pages */

	/** One story in the column flow. */
	private function story( array $s ) {
		$hs = $this->pdf->w < 700 ? 13.5 : 15;
		// Kicker, headline and the first lines of text stay together.
		$this->room( ( $s['kicker'] ? 10 : 0 ) + count( $this->wrap( $s['title'], 'serifb', $hs, $this->cw ) ) * $hs * 1.12 + 3 * $this->bl + 4 );
		$this->placed[ $s['id'] ] = $this->pdf->page_count();
		if ( $s['kicker'] ) {
			$this->kicker( $this->x(), $this->y + 7, $s['kicker'] );
			$this->y += 10;
		}
		$this->col_headline( $s['title'], $hs );
		if ( $s['byline'] ) {
			$this->col_small( $s['byline'], 'sansb', 6.8 );
			$this->y += 2;
		}
		if ( $s['image'] ) {
			$this->col_picture( $s['image'], $s['caption'] );
		}
		$this->col_body( $s['blocks'] );
		$this->story_end( $s );
	}

	/** Inside pages for every section; returns [section label => first page]. */
	public function sections( array $sections, $new_page ) {
		$index = array();
		foreach ( $sections as $sec ) {
			if ( ! $sec['stories'] ) {
				continue;
			}
			$this->section = $sec['label'];
			$start_fresh   = $new_page || $this->pdf->page_count() < 2;
			if ( $start_fresh ) {
				$this->new_page( $sec['label'] );
			}
			$index[ $sec['label'] ] = $this->pdf->page_count();
			$first                  = true;
			foreach ( $sec['stories'] as $s ) {
				if ( $first && $start_fresh && $this->fresh_region() ) {
					$this->section_banner( $sec['label'] );
					$this->placed[ $s['id'] ] = $this->pdf->page_count();
					$s2                       = $s;
					$s2['kicker']             = '';
					$this->span_story_top( $s2, $this->pdf->w < 700 ? 24 : 32, 16, 3, ! empty( $s['image'] ), 0.42 );
					$this->col_body( $s['blocks'] );
					$this->story_end( $s );
				} else {
					if ( $first ) {
						$this->col_section_bar( $sec['label'] );
						$index[ $sec['label'] ] = $this->pdf->page_count();
					}
					$this->story( $s );
				}
				$first = false;
			}
		}
		return $index;
	}

	/* ================================================================ Front page */

	public function front( array $lead, array $teasers, array $index ) {
		$p = $this->pdf;
		$p->page( 0 );
		$this->front   = true;
		$this->full    = false;
		$this->section = '';
		$this->col     = 0;
		$x             = $this->m;
		$width         = $p->w - 2 * $this->m;

		// Masthead.
		$y = $this->m;
		$p->text( $x, $y + 7, $this->o['site'], 'sans', 7.5, $this->muted );
		$no = $this->o['edition_no'] ? sprintf( /* translators: %s: edition number */ __( 'No. %s', 'sumcoders-newsroom' ), number_format_i18n( $this->o['edition_no'] ) ) : '';
		if ( $no ) {
			$p->text( $p->w - $this->m - $this->w( $no, 'sansb', 7.5 ), $y + 7, $no, 'sansb', 7.5, $this->muted );
		}
		$y += 12;
		if ( ! empty( $this->o['masthead_logo'] ) ) {
			list( $key, $ratio ) = $this->o['masthead_logo'];
			$lh                  = min( $p->w < 700 ? 56 : 80, $width / max( 0.2, 1 / $ratio ) );
			$lw                  = $lh / $ratio;
			$p->image( $key, ( $p->w - $lw ) / 2, $y + 4, $lw, $lh );
			$y += $lh + 10;
		} else {
			$name = $this->o['name'];
			$size = min( $p->w < 700 ? 54 : 84, $width / max( 1, $this->w( $name, 'serifb', 1 ) ) * 0.92 );
			$p->text( ( $p->w - $this->w( $name, 'serifb', $size ) ) / 2, $y + $size * 0.82, $name, 'serifb', $size, $this->ink );
			$y += $size * 0.98;
		}
		if ( $this->o['tagline'] ) {
			$t = $this->clip( $this->o['tagline'], 'sansi', 9, $width );
			$p->text( ( $p->w - $this->w( $t, 'sansi', 9 ) ) / 2, $y + 8, $t, 'sansi', 9, $this->muted );
			$y += 14;
		}
		$p->line( $x, $y + 2, $x + $width, $y + 2, 2, $this->ink );
		$p->line( $x, $y + 5, $x + $width, $y + 5, 0.6, $this->ink );
		$d = mb_strtoupper( $this->o['date_label'] );
		$p->text( $x, $y + 16, $d, 'sansb', 8, $this->ink );
		$right = $this->o['strap'];
		if ( $right ) {
			$p->text( $x + $width - $this->w( $right, 'sans', 8 ), $y + 16, $right, 'sans', 8, $this->muted );
		}
		$p->line( $x, $y + 22, $x + $width, $y + 22, 0.6, $this->ink );
		$this->y = $y + 32;

		// Room kept at the bottom for the "Inside" index.
		$keep         = $index ? 34 : 0;
		$this->bottom = $p->h - $this->m - 14 - $keep;

		$pointer = function ( $id ) {
			$pg = $this->placed[ $id ] ?? 0;
			/* translators: %d: page number */
			return $pg ? sprintf( __( 'Full story, page %d', 'sumcoders-newsroom' ), $pg ) : '';
		};

		if ( $lead ) {
			$this->span_story_top( $lead, $p->w < 700 ? 30 : 44, 18, 3, ! empty( $lead['image'] ), $p->w < 700 ? 0.5 : 0.46 );
			$this->col_body( $this->teaser_blocks( $lead['blocks'], $p->w < 700 ? 110 : 170 ) );
			$this->pointer_line( $pointer( $lead['id'] ), $lead );
		}
		foreach ( $teasers as $s ) {
			if ( $this->full ) {
				break;
			}
			// Start a teaser only where its headline and a few lines fit, else in the next column.
			$need = ( $s['kicker'] ? 10 : 0 ) + count( $this->wrap( $s['title'], 'serifb', $p->w < 700 ? 13 : 15, $this->cw ) ) * 16 + 4 * $this->bl;
			if ( $this->y + $need > $this->bottom ) {
				$this->next_col();
				if ( $this->full ) {
					break;
				}
			}
			if ( $s['kicker'] ) {
				$this->kicker( $this->x(), $this->y + 7, $s['kicker'] );
				$this->y += 10;
			}
			$this->col_headline( $s['title'], $p->w < 700 ? 13 : 15 );
			if ( $s['image'] && $this->bottom - $this->y > $this->cw * 0.62 + 60 ) {
				$this->col_picture( $s['image'], '' );
			}
			$this->col_body( $this->teaser_blocks( $s['blocks'], 55 ) );
			$this->pointer_line( $pointer( $s['id'] ), $s );
		}

		// Inside today.
		$this->bottom = $p->h - $this->m - 14;
		if ( $index ) {
			$by = $p->h - $this->m - 14 - $keep + 6;
			$p->rect( $x, $by, $width, $keep - 8, '#f1f2f4' );
			$p->text( $x + 8, $by + 16, mb_strtoupper( __( 'Inside', 'sumcoders-newsroom' ) ), 'sansb', 8.5, $this->accent );
			$cx = $x + 8 + $this->w( mb_strtoupper( __( 'Inside', 'sumcoders-newsroom' ) ), 'sansb', 8.5 ) + 12;
			foreach ( $index as $label => $pg ) {
				$item = $label . ' ' . $pg;
				$iw   = $this->w( $label . '  ', 'sans', 8.5 ) + $this->w( (string) $pg, 'sansb', 8.5 );
				if ( $cx + $iw > $x + $width - 8 ) {
					break;
				}
				$p->text( $cx, $by + 16, $label, 'sans', 8.5, $this->ink );
				$p->text( $cx + $this->w( $label . '  ', 'sans', 8.5 ), $by + 16, (string) $pg, 'sansb', 8.5, $this->ink );
				$cx += $iw + 14;
				unset( $item );
			}
		}
		$this->footer( 1 );
		$this->front = false;
	}

	private function pointer_line( $label, array $s ) {
		if ( $this->full ) {
			return;
		}
		$label = $label ? '► ' . $label : '► ' . $s['short'];
		$this->room( 12 );
		if ( $this->full ) {
			return;
		}
		$this->pdf->text( $this->x(), $this->y + 8, $label, 'sansb', 7.6, $this->accent );
		$this->y += 13;
		$this->pdf->line( $this->x(), $this->y, $this->x() + $this->cw, $this->y, 0.5, $this->rule );
		$this->y += 9;
	}

	/** The first $words words of a story, as paragraph blocks ending with an ellipsis. */
	private function teaser_blocks( array $blocks, $words ) {
		$out  = array();
		$left = $words;
		foreach ( $blocks as $b ) {
			if ( 'p' !== $b[0] && 'li' !== $b[0] ) {
				continue;
			}
			$w = preg_split( '/\s+/u', trim( $b[1] ), -1, PREG_SPLIT_NO_EMPTY );
			if ( count( $w ) >= $left ) {
				$out[] = array( 'p', implode( ' ', array_slice( $w, 0, $left ) ) . '…' );
				return $out;
			}
			$out[] = array( 'p', implode( ' ', $w ) );
			$left -= count( $w );
		}
		return $out;
	}

	/** Reserve page 1 for the front page (drawn last, once page numbers are known). */
	public function reserve_front() {
		$this->pdf->add_page();
	}
}
