<?php
/**
 * A TrueType font for the e-copy PDF writer: reads metrics and the character map, measures text,
 * encodes it as glyph IDs (Identity-H) and writes a subset font with only the glyphs used.
 *
 * Glyph IDs are kept as they are in the subset (unused glyphs become empty), so no cmap rewriting
 * is needed; the tables kept are the ones a CIDFontType2 needs.
 *
 * @package EditorialOS\Newsroom
 */

namespace EditorialOS\Newsroom;

defined( 'ABSPATH' ) || exit;

final class Pdf_Font {

	public $name   = 'Font';
	public $upm    = 1000;
	public $asc    = 800;
	public $desc   = -200;
	public $cap    = 700;
	public $bbox   = array( 0, -200, 1000, 900 );
	public $italic = 0;

	/** @var string raw font file */
	private $data = '';
	/** tag => [offset, length] */
	private $tables = array();
	/** glyph advance widths (font units) */
	private $adv = array();
	/** code point => glyph id */
	private $cmap = array();
	/** glyph id => code point (glyphs used so far) */
	public $used = array( 0 => 0 );
	/** word => width at 1000 units per em */
	private $wcache = array();
	private $num = 0;

	public static function load( $path ) {
		if ( ! is_string( $path ) || '' === $path || ! @is_readable( $path ) || filesize( $path ) > 30 * MB_IN_BYTES ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors -- open_basedir may hide some paths
			return null;
		}
		$f       = new self();
		$f->data = (string) file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		try {
			if ( ! $f->parse() ) {
				return null;
			}
		} catch ( \Throwable $e ) {
			return null;
		}
		$f->name = preg_replace( '/[^A-Za-z0-9-]/', '', pathinfo( $path, PATHINFO_FILENAME ) );
		return $f;
	}

	private function u16( $o ) {
		return unpack( 'n', $this->data, $o )[1];
	}

	private function s16( $o ) {
		$v = $this->u16( $o );
		return $v >= 0x8000 ? $v - 0x10000 : $v;
	}

	private function u32( $o ) {
		return unpack( 'N', $this->data, $o )[1];
	}

	private function parse() {
		if ( strlen( $this->data ) < 12 ) {
			return false;
		}
		$ver = $this->u32( 0 );
		if ( 0x00010000 !== $ver && 0x74727565 !== $ver ) { // TrueType outlines only (not CFF / collections)
			return false;
		}
		$n = $this->u16( 4 );
		for ( $i = 0; $i < $n; $i++ ) {
			$r                    = 12 + 16 * $i;
			$this->tables[ substr( $this->data, $r, 4 ) ] = array( $this->u32( $r + 8 ), $this->u32( $r + 12 ) );
		}
		foreach ( array( 'head', 'hhea', 'hmtx', 'maxp', 'cmap', 'loca', 'glyf' ) as $t ) {
			if ( ! isset( $this->tables[ $t ] ) ) {
				return false;
			}
		}
		$h          = $this->tables['head'][0];
		$this->upm  = max( 16, $this->u16( $h + 18 ) );
		$this->bbox = array( $this->s16( $h + 36 ), $this->s16( $h + 38 ), $this->s16( $h + 40 ), $this->s16( $h + 42 ) );
		$hh         = $this->tables['hhea'][0];
		$this->asc  = $this->s16( $hh + 4 );
		$this->desc = $this->s16( $hh + 6 );
		$nhm        = $this->u16( $hh + 34 );
		$this->num  = $this->u16( $this->tables['maxp'][0] + 4 );
		$this->cap  = (int) round( $this->asc * 0.72 );
		if ( isset( $this->tables['OS/2'] ) && $this->tables['OS/2'][1] >= 90 && $this->u16( $this->tables['OS/2'][0] ) >= 2 ) {
			$this->cap = $this->s16( $this->tables['OS/2'][0] + 88 );
		}
		if ( isset( $this->tables['post'] ) ) {
			$this->italic = $this->s16( $this->tables['post'][0] + 4 );
		}
		$m    = $this->tables['hmtx'][0];
		$last = 0;
		for ( $g = 0; $g < $this->num; $g++ ) {
			if ( $g < $nhm ) {
				$last = $this->u16( $m + 4 * $g );
			}
			$this->adv[ $g ] = $last;
		}
		return $this->parse_cmap();
	}

	private function parse_cmap() {
		$c    = $this->tables['cmap'][0];
		$n    = $this->u16( $c + 2 );
		$best = null;
		$rank = -1;
		for ( $i = 0; $i < $n; $i++ ) {
			$pid = $this->u16( $c + 4 + 8 * $i );
			$eid = $this->u16( $c + 6 + 8 * $i );
			$off = $c + $this->u32( $c + 8 + 8 * $i );
			$fmt = $this->u16( $off );
			$r   = ( 12 === $fmt && ( 3 === $pid || 0 === $pid ) ) ? 3 : ( ( 4 === $fmt && 3 === $pid && 1 === $eid ) ? 2 : ( ( 4 === $fmt && 0 === $pid ) ? 1 : -1 ) );
			if ( $r > $rank ) {
				$rank = $r;
				$best = array( $fmt, $off );
			}
		}
		if ( ! $best ) {
			return false;
		}
		list( $fmt, $o ) = $best;
		if ( 12 === $fmt ) {
			$groups = $this->u32( $o + 12 );
			for ( $i = 0; $i < $groups; $i++ ) {
				$p     = $o + 16 + 12 * $i;
				$start = $this->u32( $p );
				$end   = min( $this->u32( $p + 4 ), $start + 0xFFFF );
				$gid   = $this->u32( $p + 8 );
				for ( $cp = $start; $cp <= $end; $cp++ ) {
					$this->cmap[ $cp ] = $gid + ( $cp - $start );
				}
			}
			return true;
		}
		$seg2 = $this->u16( $o + 6 );
		$ends = $o + 14;
		$sta  = $ends + $seg2 + 2;
		$del  = $sta + $seg2;
		$ros  = $del + $seg2;
		for ( $s = 0; $s < $seg2 / 2; $s++ ) {
			$end   = $this->u16( $ends + 2 * $s );
			$start = $this->u16( $sta + 2 * $s );
			$delta = $this->u16( $del + 2 * $s );
			$ro    = $this->u16( $ros + 2 * $s );
			for ( $cp = $start; $cp <= $end && 0xFFFF !== $cp; $cp++ ) {
				if ( 0 === $ro ) {
					$g = ( $cp + $delta ) & 0xFFFF;
				} else {
					$a = $ros + 2 * $s + $ro + 2 * ( $cp - $start );
					$g = $a + 1 < strlen( $this->data ) ? $this->u16( $a ) : 0;
					$g = $g ? ( $g + $delta ) & 0xFFFF : 0;
				}
				if ( $g ) {
					$this->cmap[ $cp ] = $g;
				}
			}
		}
		return true;
	}

	/** Does the font have a glyph for this character? */
	public function has( $cp ) {
		return isset( $this->cmap[ $cp ] );
	}

	private static function cps( $s ) {
		$out = array();
		foreach ( preg_split( '//u', (string) $s, -1, PREG_SPLIT_NO_EMPTY ) as $ch ) {
			$b = array_values( unpack( 'C*', $ch ) );
			$n = count( $b );
			$c = 1 === $n ? $b[0] : $b[0] & ( 0x7F >> $n );
			for ( $i = 1; $i < $n; $i++ ) {
				$c = ( $c << 6 ) | ( $b[ $i ] & 0x3F );
			}
			$out[] = $c;
		}
		return $out;
	}

	private function gid( $cp ) {
		if ( isset( $this->cmap[ $cp ] ) ) {
			return $this->cmap[ $cp ];
		}
		// A few typographic fallbacks before the empty box.
		$alt = array( 0x2011 => 0x2D, 0x2012 => 0x2013, 0x2015 => 0x2014, 0x00A0 => 0x20, 0x202F => 0x20, 0x2009 => 0x20 );
		return isset( $alt[ $cp ], $this->cmap[ $alt[ $cp ] ] ) ? $this->cmap[ $alt[ $cp ] ] : 0;
	}

	/** Width of a string in thousandths of the font size. */
	public function width( $s ) {
		if ( isset( $this->wcache[ $s ] ) ) {
			return $this->wcache[ $s ];
		}
		$w = 0;
		foreach ( self::cps( $s ) as $cp ) {
			$w += $this->adv[ $this->gid( $cp ) ] ?? 0;
		}
		$w = $w * 1000 / $this->upm;
		if ( count( $this->wcache ) < 20000 ) {
			$this->wcache[ $s ] = $w;
		}
		return $w;
	}

	/** Hex glyph string for a PDF text operator; records the glyphs for the subset. */
	public function encode( $s ) {
		$out = '';
		foreach ( self::cps( $s ) as $cp ) {
			$g = $this->gid( $cp );
			if ( ! isset( $this->used[ $g ] ) || ! $this->used[ $g ] ) {
				$this->used[ $g ] = $g ? $cp : 0;
			}
			$out .= sprintf( '%04X', $g );
		}
		return $out;
	}

	/** PDF /W array for the used glyphs. */
	public function widths_array() {
		$gids = array_keys( $this->used );
		sort( $gids );
		$out = '';
		foreach ( $gids as $g ) {
			$out .= $g . ' [' . round( ( $this->adv[ $g ] ?? 0 ) * 1000 / $this->upm ) . '] ';
		}
		return '[' . trim( $out ) . ']';
	}

	/** ToUnicode CMap stream text. */
	public function to_unicode() {
		$pairs = array();
		foreach ( $this->used as $g => $cp ) {
			if ( ! $g || ! $cp ) {
				continue;
			}
			if ( $cp > 0xFFFF ) {
				$v  = $cp - 0x10000;
				$u  = sprintf( '%04X%04X', 0xD800 | ( $v >> 10 ), 0xDC00 | ( $v & 0x3FF ) );
			} else {
				$u = sprintf( '%04X', $cp );
			}
			$pairs[] = sprintf( '<%04X> <%s>', $g, $u );
		}
		$o = "/CIDInit /ProcSet findresource begin\n12 dict begin\nbegincmap\n/CIDSystemInfo << /Registry (Adobe) /Ordering (UCS) /Supplement 0 >> def\n/CMapName /Adobe-Identity-UCS def\n/CMapType 2 def\n1 begincodespacerange\n<0000> <FFFF>\nendcodespacerange\n";
		foreach ( array_chunk( $pairs, 100 ) as $chunk ) {
			$o .= count( $chunk ) . " beginbfchar\n" . implode( "\n", $chunk ) . "\nendbfchar\n";
		}
		return $o . "endcmap\nCMapName currentdict /CMap defineresource pop\nend\nend\n";
	}

	private static function checksum( $bin ) {
		$bin .= str_repeat( "\0", ( 4 - strlen( $bin ) % 4 ) % 4 );
		$sum  = 0;
		foreach ( unpack( 'N*', $bin ) as $v ) {
			$sum = ( $sum + $v ) & 0xFFFFFFFF;
		}
		return $sum;
	}

	private function table( $tag ) {
		return isset( $this->tables[ $tag ] ) ? substr( $this->data, $this->tables[ $tag ][0], $this->tables[ $tag ][1] ) : null;
	}

	/** A TrueType file holding only the glyphs used (plus the parts of composite glyphs). */
	public function subset() {
		$head  = $this->table( 'head' );
		$long  = 0 !== $this->s16( $this->tables['head'][0] + 50 );
		$lo    = $this->tables['loca'][0];
		$loca  = array();
		for ( $g = 0; $g <= $this->num; $g++ ) {
			$loca[ $g ] = $long ? $this->u32( $lo + 4 * $g ) : 2 * $this->u16( $lo + 2 * $g );
		}
		$gl   = $this->tables['glyf'][0];
		$keep = array();
		$todo = array_keys( $this->used );
		while ( $todo ) {
			$g = (int) array_pop( $todo );
			if ( isset( $keep[ $g ] ) || $g < 0 || $g >= $this->num ) {
				continue;
			}
			$keep[ $g ] = true;
			$start      = $gl + $loca[ $g ];
			if ( $loca[ $g + 1 ] > $loca[ $g ] && $this->s16( $start ) < 0 ) { // composite: keep its components
				$p = $start + 10;
				do {
					$flags  = $this->u16( $p );
					$todo[] = $this->u16( $p + 2 );
					$p     += 4 + ( ( $flags & 1 ) ? 4 : 2 );
					if ( $flags & 8 ) {
						$p += 2;
					} elseif ( $flags & 0x40 ) {
						$p += 4;
					} elseif ( $flags & 0x80 ) {
						$p += 8;
					}
				} while ( $flags & 0x20 );
			}
		}
		$glyf = '';
		$nloc = '';
		for ( $g = 0; $g < $this->num; $g++ ) {
			$nloc .= pack( 'N', strlen( $glyf ) );
			if ( isset( $keep[ $g ] ) && $loca[ $g + 1 ] > $loca[ $g ] ) {
				$glyf .= substr( $this->data, $gl + $loca[ $g ], $loca[ $g + 1 ] - $loca[ $g ] );
				$glyf .= str_repeat( "\0", ( 4 - strlen( $glyf ) % 4 ) % 4 );
			}
		}
		$nloc .= pack( 'N', strlen( $glyf ) );
		$head  = substr_replace( $head, pack( 'N', 0 ), 8, 4 );     // checkSumAdjustment, set below
		$head  = substr_replace( $head, pack( 'n', 1 ), 50, 2 );    // long loca offsets
		$out   = array(
			'head' => $head,
			'hhea' => $this->table( 'hhea' ),
			'hmtx' => $this->table( 'hmtx' ),
			'maxp' => $this->table( 'maxp' ),
			'loca' => $nloc,
			'glyf' => $glyf,
		);
		foreach ( array( 'cvt ', 'fpgm', 'prep' ) as $t ) {
			$d = $this->table( $t );
			if ( null !== $d ) {
				$out[ $t ] = $d;
			}
		}
		ksort( $out, SORT_STRING );
		$n     = count( $out );
		$pow   = 1 << (int) floor( log( $n, 2 ) );
		$dir   = pack( 'Nnnnn', 0x00010000, $n, $pow * 16, (int) log( $pow, 2 ), $n * 16 - $pow * 16 );
		$off   = 12 + 16 * $n;
		$body  = '';
		$headp = 0;
		foreach ( $out as $tag => $d ) {
			if ( 'head' === $tag ) {
				$headp = $off + strlen( $body );
			}
			$dir  .= $tag . pack( 'NNN', self::checksum( $d ), $off + strlen( $body ), strlen( $d ) );
			$body .= $d . str_repeat( "\0", ( 4 - strlen( $d ) % 4 ) % 4 );
		}
		$font = $dir . $body;
		$adj  = ( 0xB1B0AFBA - self::checksum( $font ) ) & 0xFFFFFFFF;
		return substr_replace( $font, pack( 'N', $adj ), $headp + 8, 4 );
	}
}
