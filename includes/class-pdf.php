<?php
/**
 * A small PDF writer for the e-copy: pages, embedded TrueType text (searchable, any language the
 * font covers), justified lines, rules and boxes, JPEG pictures and web links.
 *
 * Coordinates are in points from the TOP-LEFT corner of the page; text is placed by its baseline.
 *
 * @package EditorialOS\Newsroom
 */

namespace EditorialOS\Newsroom;

defined( 'ABSPATH' ) || exit;

final class Pdf {

	public $w;
	public $h;
	private $pages  = array();
	private $cur    = -1;
	/** key => Pdf_Font */
	private $fonts  = array();
	/** key => [data, w, h, colorspace] */
	private $images = array();

	public function __construct( $w, $h ) {
		$this->w = (float) $w;
		$this->h = (float) $h;
	}

	/* -------------------------------------------------------------- Pages */

	public function add_page() {
		$this->pages[] = array( 'c' => '', 'links' => array(), 'fonts' => array(), 'imgs' => array() );
		$this->cur     = count( $this->pages ) - 1;
		return $this->cur;
	}

	/** Make an existing page (0-based) the current one. */
	public function page( $i ) {
		$this->cur = max( 0, min( (int) $i, count( $this->pages ) - 1 ) );
	}

	public function page_count() {
		return count( $this->pages );
	}

	private function out( $s ) {
		$this->pages[ $this->cur ]['c'] .= $s . "\n";
	}

	private static function n( $v ) {
		$s = sprintf( '%.2F', $v );
		return rtrim( rtrim( $s, '0' ), '.' );
	}

	private static function rgb( $hex, $op ) {
		$hex = ltrim( (string) $hex, '#' );
		if ( 3 === strlen( $hex ) ) {
			$hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
		}
		if ( ! preg_match( '/^[0-9a-f]{6}$/i', $hex ) ) {
			$hex = '000000';
		}
		return self::n( hexdec( substr( $hex, 0, 2 ) ) / 255 ) . ' ' . self::n( hexdec( substr( $hex, 2, 2 ) ) / 255 ) . ' ' . self::n( hexdec( substr( $hex, 4, 2 ) ) / 255 ) . ' ' . $op;
	}

	/* -------------------------------------------------------------- Text */

	public function add_font( $key, $path ) {
		$f = Pdf_Font::load( $path );
		if ( $f ) {
			$this->fonts[ $key ] = $f;
		}
		return (bool) $f;
	}

	/** Use the same loaded font under another key (fallback for a missing face). */
	public function alias_font( $key, $existing ) {
		if ( isset( $this->fonts[ $existing ] ) ) {
			$this->fonts[ $key ] = $this->fonts[ $existing ];
		}
	}

	public function has_font( $key ) {
		return isset( $this->fonts[ $key ] );
	}

	public function font( $key ) {
		return $this->fonts[ $key ];
	}

	/** Width of text in points. */
	public function width( $s, $font, $size ) {
		return $this->fonts[ $font ]->width( (string) $s ) * $size / 1000;
	}

	private function font_ref( $font ) {
		$id = 'F' . ( array_search( $font, array_keys( $this->fonts ), true ) + 1 );
		$this->pages[ $this->cur ]['fonts'][ $id ] = $font;
		return $id;
	}

	public function text( $x, $y, $s, $font, $size, $color = '#000000' ) {
		$s = (string) $s;
		if ( '' === $s ) {
			return;
		}
		$id = $this->font_ref( $font );
		$this->out( 'BT /' . $id . ' ' . self::n( $size ) . ' Tf ' . self::rgb( $color, 'rg' ) . ' ' . self::n( $x ) . ' ' . self::n( $this->h - $y ) . ' Td <' . $this->fonts[ $font ]->encode( $s ) . '> Tj ET' );
	}

	/** Words placed with an exact gap between them (for justified lines). */
	public function words( $x, $y, array $words, $font, $size, $color, $gap ) {
		if ( ! $words ) {
			return;
		}
		$f     = $this->fonts[ $font ];
		$space = $f->width( ' ' ) * $size / 1000;
		$adj   = -( $gap - $space ) * 1000 / $size;
		$sp    = $f->encode( ' ' );
		$parts = array();
		foreach ( $words as $i => $w ) {
			if ( $i ) {
				$parts[] = '<' . $sp . '>' . ( abs( $adj ) > 0.5 ? ' ' . self::n( $adj ) : '' );
			}
			$parts[] = '<' . $f->encode( (string) $w ) . '>';
		}
		$id = $this->font_ref( $font );
		$this->out( 'BT /' . $id . ' ' . self::n( $size ) . ' Tf ' . self::rgb( $color, 'rg' ) . ' ' . self::n( $x ) . ' ' . self::n( $this->h - $y ) . ' Td [' . implode( ' ', $parts ) . '] TJ ET' );
	}

	/* -------------------------------------------------------------- Shapes */

	public function rect( $x, $y, $w, $h, $fill = null, $stroke = null, $lw = 0.5 ) {
		$op = $fill && $stroke ? 'B' : ( $fill ? 'f' : 'S' );
		if ( ! $fill && ! $stroke ) {
			return;
		}
		$this->out( 'q ' . ( $fill ? self::rgb( $fill, 'rg' ) . ' ' : '' ) . ( $stroke ? self::rgb( $stroke, 'RG' ) . ' ' . self::n( $lw ) . ' w ' : '' ) . self::n( $x ) . ' ' . self::n( $this->h - $y - $h ) . ' ' . self::n( $w ) . ' ' . self::n( $h ) . ' re ' . $op . ' Q' );
	}

	public function line( $x1, $y1, $x2, $y2, $lw = 0.5, $color = '#000000' ) {
		$this->out( 'q ' . self::rgb( $color, 'RG' ) . ' ' . self::n( $lw ) . ' w ' . self::n( $x1 ) . ' ' . self::n( $this->h - $y1 ) . ' m ' . self::n( $x2 ) . ' ' . self::n( $this->h - $y2 ) . ' l S Q' );
	}

	/* -------------------------------------------------------------- Pictures and links */

	/** Register JPEG bytes; returns an image key. */
	public function add_jpeg( $bytes ) {
		$info = @getimagesizefromstring( $bytes ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( ! $info || IMAGETYPE_JPEG !== $info[2] ) {
			return '';
		}
		$ch                   = (int) ( $info['channels'] ?? 3 );
		$key                  = 'I' . ( count( $this->images ) + 1 );
		$this->images[ $key ] = array( $bytes, (int) $info[0], (int) $info[1], 1 === $ch ? 'DeviceGray' : ( 4 === $ch ? 'DeviceCMYK' : 'DeviceRGB' ) );
		return $key;
	}

	public function image( $key, $x, $y, $w, $h ) {
		if ( ! isset( $this->images[ $key ] ) ) {
			return;
		}
		$this->pages[ $this->cur ]['imgs'][ $key ] = true;
		$this->out( 'q ' . self::n( $w ) . ' 0 0 ' . self::n( $h ) . ' ' . self::n( $x ) . ' ' . self::n( $this->h - $y - $h ) . ' cm /' . $key . ' Do Q' );
	}

	public function link( $x, $y, $w, $h, $url ) {
		$this->pages[ $this->cur ]['links'][] = array( $x, $this->h - $y - $h, $x + $w, $this->h - $y, (string) $url );
	}

	/* -------------------------------------------------------------- Output */

	private static function pdf_string( $s ) {
		$s = (string) $s;
		if ( preg_match( '/[^\x20-\x7e]/', $s ) ) {
			return '<FEFF' . strtoupper( bin2hex( mb_convert_encoding( $s, 'UTF-16BE', 'UTF-8' ) ) ) . '>';
		}
		return '(' . strtr( $s, array( '\\' => '\\\\', '(' => '\\(', ')' => '\\)' ) ) . ')';
	}

	public function output( $title = '', $author = '' ) {
		$objs = array();
		$add  = static function ( $body ) use ( &$objs ) {
			$objs[] = $body;
			return count( $objs );
		};
		$stream = static function ( $dict, $data, $compress = true ) {
			if ( $compress ) {
				$data = gzcompress( $data, 6 );
				$dict = '/Filter /FlateDecode ' . $dict;
			}
			return '<< ' . $dict . ' /Length ' . strlen( $data ) . " >>\nstream\n" . $data . "\nendstream";
		};

		$catalog = $add( '' ); // filled in last
		$pages   = $add( '' );

		// Fonts.
		$fontref = array();
		$done    = array();
		$i       = 0;
		foreach ( $this->fonts as $key => $f ) {
			$i++;
			$hash = spl_object_id( $f );
			if ( isset( $done[ $hash ] ) ) {
				$fontref[ 'F' . $i ] = $done[ $hash ];
				continue;
			}
			$tag   = '';
			for ( $k = 0; $k < 6; $k++ ) {
				$tag .= chr( 65 + wp_rand( 0, 25 ) );
			}
			$base  = $tag . '+' . $f->name;
			$sub   = $f->subset();
			$file  = $add( $stream( '/Length1 ' . strlen( $sub ), $sub ) );
			$s     = 1000 / $f->upm;
			$desc  = $add( '<< /Type /FontDescriptor /FontName /' . $base . ' /Flags ' . ( 32 + ( $f->italic ? 64 : 0 ) ) . ' /FontBBox [' . implode( ' ', array_map( static fn( $v ) => (int) round( $v * $s ), $f->bbox ) ) . '] /ItalicAngle ' . (int) $f->italic . ' /Ascent ' . (int) round( $f->asc * $s ) . ' /Descent ' . (int) round( $f->desc * $s ) . ' /CapHeight ' . (int) round( $f->cap * $s ) . ' /StemV 80 /FontFile2 ' . $file . ' 0 R >>' );
			$cid   = $add( '<< /Type /Font /Subtype /CIDFontType2 /BaseFont /' . $base . ' /CIDSystemInfo << /Registry (Adobe) /Ordering (Identity) /Supplement 0 >> /FontDescriptor ' . $desc . ' 0 R /DW 500 /W ' . $f->widths_array() . ' /CIDToGIDMap /Identity >>' );
			$uni   = $add( $stream( '', $f->to_unicode() ) );
			$type0 = $add( '<< /Type /Font /Subtype /Type0 /BaseFont /' . $base . ' /Encoding /Identity-H /DescendantFonts [' . $cid . ' 0 R] /ToUnicode ' . $uni . ' 0 R >>' );
			$done[ $hash ]       = $type0;
			$fontref[ 'F' . $i ] = $type0;
		}

		// Pictures.
		$imgref = array();
		foreach ( $this->images as $key => $im ) {
			$imgref[ $key ] = $add( $stream( '/Type /XObject /Subtype /Image /Width ' . $im[1] . ' /Height ' . $im[2] . ' /ColorSpace /' . $im[3] . ' /BitsPerComponent 8 /Filter /DCTDecode' . ( 'DeviceCMYK' === $im[3] ? ' /Decode [1 0 1 0 1 0 1 0]' : '' ), $im[0], false ) );
		}

		// Pages.
		$kids = array();
		foreach ( $this->pages as $p ) {
			$res = '';
			if ( $p['fonts'] ) {
				$res .= '/Font <<';
				foreach ( array_keys( $p['fonts'] ) as $id ) {
					$res .= ' /' . $id . ' ' . $fontref[ $id ] . ' 0 R';
				}
				$res .= ' >> ';
			}
			if ( $p['imgs'] ) {
				$res .= '/XObject <<';
				foreach ( array_keys( $p['imgs'] ) as $key ) {
					$res .= ' /' . $key . ' ' . $imgref[ $key ] . ' 0 R';
				}
				$res .= ' >> ';
			}
			$annots = array();
			foreach ( $p['links'] as $l ) {
				$annots[] = $add( '<< /Type /Annot /Subtype /Link /Rect [' . self::n( $l[0] ) . ' ' . self::n( $l[1] ) . ' ' . self::n( $l[2] ) . ' ' . self::n( $l[3] ) . '] /Border [0 0 0] /A << /S /URI /URI ' . self::pdf_string( $l[4] ) . ' >> >>' );
			}
			$content = $add( $stream( '', $p['c'] ) );
			$kids[]  = $add( '<< /Type /Page /Parent ' . $pages . ' 0 R /MediaBox [0 0 ' . self::n( $this->w ) . ' ' . self::n( $this->h ) . '] /Resources << ' . $res . '/ProcSet [/PDF /Text /ImageC /ImageB] >> /Contents ' . $content . ' 0 R' . ( $annots ? ' /Annots [' . implode( ' 0 R ', $annots ) . ' 0 R]' : '' ) . ' >>' );
		}
		$objs[ $pages - 1 ]   = '<< /Type /Pages /Kids [' . implode( ' 0 R ', $kids ) . ' 0 R] /Count ' . count( $kids ) . ' >>';
		$objs[ $catalog - 1 ] = '<< /Type /Catalog /Pages ' . $pages . ' 0 R /PageLayout /SinglePage /ViewerPreferences << /DisplayDocTitle true >> >>';
		$info                 = $add( '<< /Title ' . self::pdf_string( $title ) . ' /Author ' . self::pdf_string( $author ) . ' /Creator (Sumcoders Newsroom e-copy) /Producer (Sumcoders Newsroom) /CreationDate (D:' . gmdate( 'YmdHis' ) . "Z) >>" );

		$pdf  = "%PDF-1.6\n%\xE2\xE3\xCF\xD3\n";
		$offs = array();
		foreach ( $objs as $k => $body ) {
			$offs[] = strlen( $pdf );
			$pdf   .= ( $k + 1 ) . " 0 obj\n" . $body . "\nendobj\n";
		}
		$xref = strlen( $pdf );
		$pdf .= 'xref' . "\n0 " . ( count( $objs ) + 1 ) . "\n0000000000 65535 f \n";
		foreach ( $offs as $o ) {
			$pdf .= sprintf( "%010d 00000 n \n", $o );
		}
		$pdf .= 'trailer' . "\n<< /Size " . ( count( $objs ) + 1 ) . ' /Root ' . $catalog . ' 0 R /Info ' . $info . " 0 R >>\nstartxref\n" . $xref . "\n%%EOF\n";
		return $pdf;
	}
}
