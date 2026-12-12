<?php
/**
 * E-copy: generate the day's e-paper as a newspaper-style PDF from the site's own published
 * stories, by hand (Sumcoders Newsroom › E-paper › Generate an e-copy) or automatically each day.
 *
 * The result is an ordinary e-paper edition (editorialos_epaper), stored and served by Hubs like an uploaded
 * PDF, so the archive, the homepage "Today's paper" section and subscriber-only access all apply.
 * Editions made here carry _editorialos_ep_generated = 1; generating again for the same date replaces the
 * earlier generated copy (never an uploaded one).
 *
 * Text is set in TrueType fonts found on the server (DejaVu, Lato, Liberation, Noto…) and embedded
 * as subsets, so the PDF is searchable and shows Yoruba, Hausa, Igbo and Pidgin text correctly.
 * Extra font folders: filter editorialos_ecopy_font_dirs. Options: filter editorialos_ecopy_options.
 *
 * @package EditorialOS\Newsroom
 */

namespace EditorialOS\Newsroom;

defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- queries on the plugin's own tables (Install::table()) and aggregate counts that WP_Query cannot express.

final class Ecopy {

	const OPTION = 'editorialos_ecopy';
	const LAST   = 'editorialos_ecopy_last_auto';

	/** key => [label, width pt, height pt, default columns] */
	const PAPERS = array(
		'a4'       => array( 'A4 (210 × 297 mm)', 595.28, 841.89, 3 ),
		'letter'   => array( 'US Letter (8.5 × 11 in)', 612, 792, 3 ),
		'tabloid'  => array( 'Tabloid (11 × 17 in)', 792, 1224, 5 ),
		'berliner' => array( 'Berliner (315 × 470 mm)', 892.91, 1332.28, 5 ),
	);

	const WINDOWS = array(
		'day'  => 'Published on the edition date',
		'prev' => 'Published the day before (morning paper)',
		'two'  => 'Edition date and the day before',
		'week' => 'The 7 days up to the edition date',
	);

	const LENGTHS = array(
		0   => 'Full stories',
		150 => 'First 150 words',
		250 => 'First 250 words',
		400 => 'First 400 words',
		700 => 'First 700 words',
	);

	public static function init() {
		add_action( 'admin_post_editorialos_ecopy_generate', array( __CLASS__, 'handle_generate' ) );
		add_action( 'admin_post_editorialos_ecopy_auto', array( __CLASS__, 'handle_auto' ) );
		add_action( 'editorialos_hourly', array( __CLASS__, 'auto_run' ) );
	}

	/* ================================================================ Options */

	public static function defaults() {
		return array(
			'paper'        => 'a4',
			'columns'      => 0,
			'window'       => 'day',
			'mode'         => 'auto',
			'sections'     => array(),
			'others'       => 1,
			'per_section'  => 6,
			'max'          => 30,
			'words'        => 0,
			'images'       => 1,
			'gray'         => 0,
			'new_page'     => 1,
			'masthead'     => 'name',
			'lang'         => '',
			'premium'      => 0,
			'auto'         => 0,
			'auto_hour'    => 6,
			'auto_window'  => 'prev',
			'auto_status'  => 'publish',
		);
	}

	public static function options() {
		$o = get_option( self::OPTION, array() );
		$o = array_merge( self::defaults(), is_array( $o ) ? $o : array() );
		return (array) apply_filters( 'editorialos_ecopy_options', $o );
	}

	/** Clean options from a request (or any array). */
	public static function clean( array $in, array $base ) {
		$o = $base;
		if ( isset( $in['paper'] ) && isset( self::PAPERS[ $in['paper'] ] ) ) {
			$o['paper'] = $in['paper'];
		}
		if ( isset( $in['columns'] ) ) {
			$o['columns'] = max( 0, min( 6, (int) $in['columns'] ) );
		}
		foreach ( array( 'window', 'auto_window' ) as $k ) {
			if ( isset( $in[ $k ] ) && isset( self::WINDOWS[ $in[ $k ] ] ) ) {
				$o[ $k ] = $in[ $k ];
			}
		}
		if ( isset( $in['mode'] ) ) {
			$o['mode'] = 'pick' === $in['mode'] ? 'pick' : 'auto';
		}
		if ( isset( $in['sections'] ) ) {
			$o['sections'] = array_values( array_filter( array_map( 'absint', (array) $in['sections'] ) ) );
		}
		foreach ( array( 'per_section' => array( 1, 20 ), 'max' => array( 1, 80 ), 'auto_hour' => array( 0, 23 ) ) as $k => $r ) {
			if ( isset( $in[ $k ] ) ) {
				$o[ $k ] = max( $r[0], min( $r[1], (int) $in[ $k ] ) );
			}
		}
		if ( isset( $in['words'] ) ) {
			$o['words'] = isset( self::LENGTHS[ (int) $in['words'] ] ) ? (int) $in['words'] : 0;
		}
		foreach ( array( 'others', 'images', 'gray', 'new_page', 'premium', 'auto' ) as $k ) {
			if ( array_key_exists( $k, $in ) ) {
				$o[ $k ] = empty( $in[ $k ] ) ? 0 : 1;
			}
		}
		if ( isset( $in['masthead'] ) ) {
			$o['masthead'] = 'logo' === $in['masthead'] ? 'logo' : 'name';
		}
		if ( isset( $in['lang'] ) ) {
			$o['lang'] = isset( Editions::LANGS[ $in['lang'] ] ) ? $in['lang'] : '';
		}
		if ( isset( $in['auto_status'] ) ) {
			$o['auto_status'] = 'draft' === $in['auto_status'] ? 'draft' : 'publish';
		}
		return $o;
	}

	/* ================================================================ Fonts */

	/** Font file per role, from the first folder that has one. */
	public static function fonts() {
		$want = array(
			'serif'  => array( 'DejaVuSerif.ttf', 'LiberationSerif-Regular.ttf', 'NotoSerif-Regular.ttf', 'FreeSerif.ttf' ),
			'serifb' => array( 'DejaVuSerif-Bold.ttf', 'LiberationSerif-Bold.ttf', 'NotoSerif-Bold.ttf', 'FreeSerifBold.ttf' ),
			'sans'   => array( 'Lato-Regular.ttf', 'DejaVuSans.ttf', 'LiberationSans-Regular.ttf', 'NotoSans-Regular.ttf', 'FreeSans.ttf' ),
			'sansb'  => array( 'Lato-Black.ttf', 'Lato-Bold.ttf', 'DejaVuSans-Bold.ttf', 'LiberationSans-Bold.ttf', 'NotoSans-Bold.ttf', 'FreeSansBold.ttf' ),
			'sansi'  => array( 'Lato-Italic.ttf', 'DejaVuSans-Oblique.ttf', 'LiberationSans-Italic.ttf', 'NotoSans-Italic.ttf', 'FreeSansOblique.ttf' ),
		);
		$up   = wp_get_upload_dir();
		$dirs = array( $up['basedir'] . '/editorialos-fonts' );
		foreach ( array( 'dejavu', 'lato', 'liberation', 'liberation2', 'noto', 'freefont', 'crosextra' ) as $d ) {
			$dirs[] = '/usr/share/fonts/truetype/' . $d;
		}
		$dirs   = array_merge( $dirs, array( '/usr/share/fonts/TTF', '/usr/share/fonts/truetype', '/usr/share/fonts/dejavu', '/usr/share/fonts/liberation', '/usr/share/fonts/noto', '/usr/local/share/fonts' ) );
		$dirs   = (array) apply_filters( 'editorialos_ecopy_font_dirs', $dirs );
		$out    = array();
		foreach ( $want as $role => $files ) {
			foreach ( $files as $file ) {
				foreach ( $dirs as $dir ) {
					if ( @is_readable( $dir . '/' . $file ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors -- folders outside open_basedir
						$out[ $role ] = $dir . '/' . $file;
						break 2;
					}
				}
			}
		}
		return $out;
	}

	/* ================================================================ Stories */

	private static function window_range( $date, $window ) {
		$tz   = wp_timezone();
		$day  = new \DateTimeImmutable( $date . ' 00:00:00', $tz );
		$from = $day;
		$to   = $day->modify( '+1 day' );
		if ( 'prev' === $window ) {
			$from = $day->modify( '-1 day' );
			$to   = $day;
		} elseif ( 'two' === $window ) {
			$from = $day->modify( '-1 day' );
		} elseif ( 'week' === $window ) {
			$from = $day->modify( '-6 days' );
		}
		return array( $from, $to );
	}

	/** Candidate stories for the hand-picked list (newest first). */
	public static function recent( $days = 4, $limit = 80 ) {
		return get_posts(
			array(
				'post_type'      => 'post',
				'post_status'    => 'publish',
				'posts_per_page' => $limit,
				'no_found_rows'  => true,
				'date_query'     => array( array( 'after' => gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ), 'column' => 'post_date_gmt' ) ),
			)
		);
	}

	private static function lang_query( $lang ) {
		if ( '' === $lang ) {
			return array(
				'relation' => 'OR',
				array( 'key' => '_editorialos_lang', 'compare' => 'NOT EXISTS' ),
				array( 'key' => '_editorialos_lang', 'value' => '' ),
			);
		}
		return array( array( 'key' => '_editorialos_lang', 'value' => $lang ) );
	}

	/** Top-level section of a category, as [term_id, name]. */
	private static function top_cat( $cat_id ) {
		$anc = get_ancestors( $cat_id, 'category', 'taxonomy' );
		$top = $anc ? end( $anc ) : $cat_id;
		$t   = get_term( $top, 'category' );
		return $t && ! is_wp_error( $t ) ? array( (int) $t->term_id, $t->name ) : array( 0, '' );
	}

	/**
	 * Sections with their stories for the edition.
	 *
	 * @return array [ 'sections' => [ ['label','stories'=>[story…]] … ], 'all' => [story…] ]
	 */
	public static function collect( array $o, $date, array $picked = array() ) {
		$args = array(
			'post_type'           => 'post',
			'post_status'         => 'publish',
			'posts_per_page'      => min( 300, $o['max'] * 4 ),
			'no_found_rows'       => true,
			'ignore_sticky_posts' => true,
			'orderby'             => 'date',
			'order'               => 'DESC',
		);
		if ( 'pick' === $o['mode'] ) {
			if ( ! $picked ) {
				return array( 'sections' => array(), 'all' => array() );
			}
			$args['post__in']       = $picked;
			$args['orderby']        = 'post__in';
			$args['posts_per_page'] = count( $picked );
		} else {
			list( $from, $to )  = self::window_range( $date, $o['window'] );
			$args['date_query'] = array(
				array(
					'after'     => $from->format( 'Y-m-d H:i:s' ),
					'before'    => $to->format( 'Y-m-d H:i:s' ),
					'inclusive' => false,
					'column'    => 'post_date',
				),
			);
			if ( Plugin::on( 'editions' ) ) {
				$args['meta_query'] = self::lang_query( $o['lang'] ); // phpcs:ignore WordPress.DB.SlowDBQuery
			}
		}
		$posts = get_posts( $args );
		$want  = array_values( array_filter( (array) $o['sections'] ) );
		$names = array();
		foreach ( $want as $cid ) {
			$t = get_term( $cid, 'category' );
			if ( $t && ! is_wp_error( $t ) ) {
				$names[ $cid ] = $t->name;
			}
		}
		$want    = array_keys( $names );
		$buckets = array();
		$other   = __( 'More news', 'sumcoders-newsroom' );
		foreach ( $posts as $p ) {
			$cats  = wp_get_post_categories( $p->ID );
			$label = '';
			if ( $want ) {
				foreach ( $want as $cid ) { // the first chosen section the story is in (directly or below it)
					foreach ( $cats as $c ) {
						if ( (int) $c === $cid || in_array( $cid, get_ancestors( $c, 'category', 'taxonomy' ), true ) ) {
							$label = $names[ $cid ];
							break 2;
						}
					}
				}
				if ( '' === $label ) {
					if ( empty( $o['others'] ) && 'pick' !== $o['mode'] ) {
						continue;
					}
					$label = $other;
				}
			} else {
				$primary = (int) get_post_meta( $p->ID, '_yoast_wpseo_primary_category', true );
				$cat     = $primary && in_array( $primary, $cats, true ) ? $primary : (int) ( $cats[0] ?? 0 );
				$label   = $cat ? self::top_cat( $cat )[1] : '';
				$label   = ( '' === $label || 'uncategorized' === sanitize_title( $label ) ) ? $other : $label;
			}
			$buckets[ $label ][] = $p;
		}
		// Section order: as chosen; otherwise biggest first, "More news" last.
		if ( $want ) {
			$order = array_merge( array_values( $names ), array( $other ) );
		} else {
			uksort( $buckets, static fn( $a, $b ) => ( $a === $other ) <=> ( $b === $other ) ?: count( $buckets[ $b ] ) <=> count( $buckets[ $a ] ) );
			$order = array_keys( $buckets );
		}
		$sections = array();
		$all      = array();
		$total    = 0;
		foreach ( $order as $label ) {
			if ( empty( $buckets[ $label ] ) ) {
				continue;
			}
			$list = 'pick' === $o['mode'] ? $buckets[ $label ] : array_slice( $buckets[ $label ], 0, $o['per_section'] );
			$sec  = array( 'label' => $label, 'stories' => array() );
			foreach ( $list as $p ) {
				if ( $total >= $o['max'] && 'pick' !== $o['mode'] ) {
					break 2;
				}
				$s = self::story( $p, $o, $label );
				if ( ! $s['blocks'] ) {
					continue;
				}
				$sec['stories'][] = $s;
				$all[]            = $s;
				$total++;
			}
			if ( $sec['stories'] ) {
				$sections[] = $sec;
			}
		}
		return array( 'sections' => $sections, 'all' => $all );
	}

	private static function plain( $html ) {
		$t = html_entity_decode( wp_strip_all_tags( (string) $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		return trim( preg_replace( '/\s+/u', ' ', $t ) );
	}

	/** Paragraph blocks from post HTML: ['p'|'h'|'q'|'li', text]. */
	private static function blocks( $html ) {
		$html = strip_shortcodes( (string) $html );
		$html = preg_replace( '#<!--.*?-->#s', '', $html );
		$html = preg_replace( '#<(script|style|figure|iframe|noscript|object|embed|video|audio|table|form|svg)\b.*?</\1>#is', ' ', $html );
		$html = preg_replace( '#<img\b[^>]*>#i', ' ', $html );
		if ( false === stripos( $html, '<p' ) ) {
			$html = wpautop( $html );
		}
		$out = array();
		if ( preg_match_all( '#<(p|h[1-6]|blockquote|li)\b[^>]*>(.*?)</\1>#is', $html, $m, PREG_SET_ORDER ) ) {
			foreach ( $m as $x ) {
				$tag  = strtolower( $x[1] );
				$text = self::plain( $x[2] );
				if ( '' === $text ) {
					continue;
				}
				if ( 'blockquote' === $tag ) {
					$out[] = array( 'q', $text );
				} elseif ( 'li' === $tag ) {
					$out[] = array( 'li', $text );
				} elseif ( 'p' !== $tag ) {
					$out[] = array( 'h', $text );
				} else {
					$out[] = array( 'p', $text );
				}
			}
		}
		// Paragraphs nested in a blockquote were matched twice: drop the inner copies.
		$seen  = array();
		$clean = array();
		foreach ( $out as $b ) {
			if ( 'q' === $b[0] ) {
				$seen[ $b[1] ] = true;
			} elseif ( isset( $seen[ $b[1] ] ) ) {
				continue;
			}
			$clean[] = $b;
		}
		return $clean;
	}

	private static function story( \WP_Post $p, array $o, $section ) {
		$blocks = self::blocks( $p->post_content );
		$cut    = false;
		if ( $o['words'] > 0 ) {
			$left = $o['words'];
			$keep = array();
			foreach ( $blocks as $b ) {
				$w = preg_split( '/\s+/u', $b[1], -1, PREG_SPLIT_NO_EMPTY );
				if ( count( $w ) > $left ) {
					if ( $left > 12 ) {
						$keep[] = array( $b[0], implode( ' ', array_slice( $w, 0, $left ) ) . '…' );
					}
					$cut = true;
					break;
				}
				$keep[] = $b;
				$left  -= count( $w );
			}
			$blocks = $keep;
		}
		$authors = array( get_the_author_meta( 'display_name', $p->post_author ) );
		$co      = get_post_meta( $p->ID, '_editorialos_coauthor' );
		foreach ( (array) $co as $uid ) {
			$n = get_the_author_meta( 'display_name', (int) $uid );
			if ( $n ) {
				$authors[] = $n;
			}
		}
		$authors = array_values( array_unique( array_filter( $authors ) ) );
		$thumb   = ! empty( $o['images'] ) ? (int) get_post_thumbnail_id( $p ) : 0;
		$caption = $thumb ? self::plain( wp_get_attachment_caption( $thumb ) ) : '';
		$credit  = $thumb ? self::plain( (string) get_post_meta( $thumb, '_editorialos_credit', true ) ) : '';
		$dek     = has_excerpt( $p ) ? self::plain( $p->post_excerpt ) : '';
		$cats    = get_the_category( $p->ID );
		$kicker  = '';
		foreach ( $cats as $c ) {
			if ( $c->name !== $section && 'uncategorized' !== $c->slug ) {
				$kicker = $c->name;
				break;
			}
		}
		$url = get_permalink( $p );
		return array(
			'id'      => $p->ID,
			'title'   => self::plain( get_the_title( $p ) ),
			'dek'     => $dek,
			'kicker'  => $kicker,
			/* translators: %s: author names */
			'byline'  => $authors ? sprintf( __( 'By %s', 'sumcoders-newsroom' ), implode( ', ', $authors ) ) : '',
			'image'   => $thumb,
			'caption' => trim( $caption . ( $credit ? ' (' . $credit . ')' : '' ) ),
			'blocks'  => $blocks,
			'cut'     => $cut,
			'url'     => $url,
			'short'   => preg_replace( '#^https?://(www\.)?#', '', home_url( '/?p=' . $p->ID ) ), // printed; the link opens the full URL
			'sticky'  => is_sticky( $p->ID ),
		);
	}

	/* ================================================================ Pictures */

	/** JPEG bytes for an attachment, centre-cropped to $ratio (height / width), or ''. */
	private static function jpeg( $att, $ratio, $gray, $max_w = 1400 ) {
		$file = get_attached_file( $att );
		if ( ! $file ) {
			return '';
		}
		$meta = wp_get_attachment_metadata( $att );
		foreach ( array( 'large', '1536x1536', 'medium_large' ) as $size ) {
			if ( ! empty( $meta['sizes'][ $size ]['file'] ) && is_readable( dirname( $file ) . '/' . $meta['sizes'][ $size ]['file'] ) ) {
				$file = dirname( $file ) . '/' . $meta['sizes'][ $size ]['file'];
				break;
			}
		}
		$info = @getimagesize( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( ! $info || $info[0] * $info[1] > 24000000 || ! is_readable( $file ) ) {
			return '';
		}
		$src = @imagecreatefromstring( (string) file_get_contents( $file ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
		if ( ! $src ) {
			return '';
		}
		$sw = imagesx( $src );
		$sh = imagesy( $src );
		if ( $ratio > 0 ) {
			if ( $sh / $sw > $ratio ) {
				$ch = (int) round( $sw * $ratio );
				$cx = 0;
				$cy = (int) round( ( $sh - $ch ) * 0.35 ); // a little above centre: faces
				$cw = $sw;
			} else {
				$cw = (int) round( $sh / $ratio );
				$cx = (int) round( ( $sw - $cw ) / 2 );
				$cy = 0;
				$ch = $sh;
			}
		} else {
			list( $cx, $cy, $cw, $ch ) = array( 0, 0, $sw, $sh );
		}
		$dw  = min( $max_w, $cw );
		$dh  = max( 1, (int) round( $dw * $ch / $cw ) );
		$dst = imagecreatetruecolor( $dw, $dh );
		imagefill( $dst, 0, 0, imagecolorallocate( $dst, 255, 255, 255 ) );
		imagecopyresampled( $dst, $src, 0, 0, $cx, $cy, $dw, $dh, $cw, $ch );
		imagedestroy( $src );
		if ( $gray ) {
			imagefilter( $dst, IMG_FILTER_GRAYSCALE );
		}
		ob_start();
		imagejpeg( $dst, null, 74 );
		imagedestroy( $dst );
		return (string) ob_get_clean();
	}

	/* ================================================================ Build */

	/**
	 * Build the e-copy.
	 *
	 * @return array|\WP_Error ['pdf','cover','pages','stories','title','lead']
	 */
	public static function build( array $o, $date, array $picked = array(), $title = '' ) {
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 300 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, Squiz.PHP.DiscouragedFunctions.Discouraged -- building a large e-copy PDF can exceed the default limit; disabled hosts are tolerated
		}
		wp_raise_memory_limit( 'admin' );
		$fonts = self::fonts();
		if ( empty( $fonts['serif'] ) || empty( $fonts['serifb'] ) ) {
			return new \WP_Error( 'fonts', 'No TrueType fonts were found on this server for the e-copy. Upload DejaVuSerif.ttf and DejaVuSerif-Bold.ttf (or another serif family) to wp-content/uploads/editorialos-fonts/.' );
		}
		$data = self::collect( $o, $date, $picked );
		if ( ! $data['all'] ) {
			return new \WP_Error( 'empty', 'pick' === $o['mode'] ? 'Tick at least one story for the e-copy.' : 'No published stories match those settings for ' . wp_date( 'j F Y', strtotime( $date . ' 12:00' ) ) . '. Try a wider date range or other sections.' );
		}
		$paper = self::PAPERS[ $o['paper'] ] ?? self::PAPERS['a4'];
		$pdf   = new Pdf( $paper[1], $paper[2] );
		foreach ( array( 'serif', 'serifb', 'sans', 'sansb', 'sansi' ) as $role ) {
			if ( ! empty( $fonts[ $role ] ) ) {
				$pdf->add_font( $role, $fonts[ $role ] );
			}
		}
		if ( ! $pdf->has_font( 'serif' ) || ! $pdf->has_font( 'serifb' ) ) {
			return new \WP_Error( 'fonts', 'The server’s fonts could not be read for the e-copy.' );
		}
		foreach ( array( 'sans' => 'serif', 'sansb' => 'serifb', 'sansi' => 'sans' ) as $role => $fallback ) {
			if ( ! $pdf->has_font( $role ) ) {
				$pdf->alias_font( $role, $fallback );
			}
		}
		$gray  = ! empty( $o['gray'] );
		$cache = array();
		$pic   = static function ( $att, $ratio ) use ( $pdf, $gray, &$cache ) {
			$k = $att . ':' . $ratio;
			if ( ! isset( $cache[ $k ] ) ) {
				$bytes       = self::jpeg( (int) $att, (float) $ratio, $gray );
				$cache[ $k ] = $bytes ? $pdf->add_jpeg( $bytes ) : '';
			}
			return $cache[ $k ];
		};

		$name    = (string) Settings::get( 'brand_name', '' );
		$name    = '' !== $name ? $name : html_entity_decode( get_bloginfo( 'name' ), ENT_QUOTES, 'UTF-8' );
		$tagline = html_entity_decode( get_bloginfo( 'description' ), ENT_QUOTES, 'UTF-8' );
		$logo    = null;
		if ( 'logo' === $o['masthead'] ) {
			$lid = (int) Settings::get( 'brand_logo', 0 );
			if ( $lid ) {
				$bytes = self::jpeg( $lid, 0, $gray, 1600 );
				$info  = $bytes ? getimagesizefromstring( $bytes ) : false;
				$key   = $bytes ? $pdf->add_jpeg( $bytes ) : '';
				if ( $key && $info ) {
					$logo = array( $key, $info[1] / max( 1, $info[0] ) );
				}
			}
		}
		$count = count( $data['all'] );
		$press = new Ecopy_Press(
			$pdf,
			array(
				'columns'       => $o['columns'] ? $o['columns'] : $paper[3],
				'name'          => $name,
				'tagline'       => $tagline,
				'site'          => preg_replace( '#^https?://(www\.)?#', '', untrailingslashit( home_url() ) ),
				'date_label'    => wp_date( 'l, j F Y', strtotime( $date . ' 12:00' ) ),
				/* translators: %d: number of stories */
				'strap'         => sprintf( _n( '%d story inside', '%d stories inside', $count, 'sumcoders-newsroom' ), $count ),
				'edition_no'    => self::edition_number( $date ),
				'accent'        => (string) Settings::get( 'accent', '#c8102e' ),
				'gray'          => $gray,
				'masthead_logo' => $logo,
			),
			$pic
		);

		// Front page: the lead (sticky first, then the newest with a picture) and teasers from other sections.
		$all  = $data['all'];
		$lead = null;
		foreach ( array( 'sticky', 'image', 'any' ) as $pass ) {
			foreach ( $all as $s ) {
				if ( ( 'sticky' === $pass && $s['sticky'] ) || ( 'image' === $pass && $s['image'] ) || 'any' === $pass ) {
					$lead = $s;
					break 2;
				}
			}
		}
		$teasers = array();
		$seen    = array( $lead['id'] => true );
		foreach ( $data['sections'] as $sec ) { // one per section first, then the rest
			foreach ( $sec['stories'] as $s ) {
				if ( ! isset( $seen[ $s['id'] ] ) ) {
					$teasers[]          = $s;
					$seen[ $s['id'] ] = true;
					break;
				}
			}
		}
		foreach ( $all as $s ) {
			if ( ! isset( $seen[ $s['id'] ] ) ) {
				$teasers[]          = $s;
				$seen[ $s['id'] ] = true;
			}
		}
		$teasers = array_slice( $teasers, 0, 10 );

		$press->reserve_front();
		$index = $press->sections( $data['sections'], ! empty( $o['new_page'] ) );
		$press->front( $lead, $teasers, $index );

		$title = '' !== $title ? $title : sprintf( /* translators: %s: edition date */ __( 'Edition of %s', 'sumcoders-newsroom' ), wp_date( 'l j F Y', strtotime( $date . ' 12:00' ) ) );
		$bytes = $pdf->output( $name . ' — ' . $title, $name );
		return array(
			'pdf'     => $bytes,
			'cover'   => self::cover( $fonts, $name, wp_date( 'l, j F Y', strtotime( $date . ' 12:00' ) ), $lead, $paper, $gray, (string) Settings::get( 'accent', '#c8102e' ) ),
			'pages'   => $pdf->page_count(),
			'stories' => $count,
			'title'   => $title,
			'lead'    => $lead,
		);
	}

	private static function edition_number( $date ) {
		global $wpdb;
		$n = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT pm.meta_value) FROM {$wpdb->postmeta} pm JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key = '_editorialos_ep_date' AND p.post_type = %s AND p.post_status IN ('publish','draft','future') AND pm.meta_value < %s", Hubs::CPT, $date ) );
		return $n + 1;
	}

	/** A front-page style cover picture (JPEG bytes) for the archive and homepage. */
	private static function cover( array $fonts, $name, $date_label, $lead, array $paper, $gray, $accent ) {
		if ( ! function_exists( 'imagettftext' ) || empty( $fonts['serifb'] ) ) {
			return '';
		}
		$w   = 800;
		$h   = (int) round( $w * $paper[2] / $paper[1] );
		$im  = imagecreatetruecolor( $w, $h );
		$wh  = imagecolorallocate( $im, 255, 255, 255 );
		$ink = imagecolorallocate( $im, 17, 17, 17 );
		$mut = imagecolorallocate( $im, 91, 95, 102 );
		$acc = $gray ? $ink : imagecolorallocate( $im, hexdec( substr( $accent, 1, 2 ) ), hexdec( substr( $accent, 3, 2 ) ), hexdec( substr( $accent, 5, 2 ) ) );
		imagefill( $im, 0, 0, $wh );
		$m    = 44;
		$sans = $fonts['sansb'] ?? $fonts['serifb'];
		$fit  = static function ( $text, $font, $size, $maxw ) {
			$b = imagettfbbox( $size, 0, $font, $text );
			return $b ? $size * min( 1, 0.94 * $maxw / max( 1, $b[2] - $b[0] ) ) : $size;
		};
		$sz = $fit( $name, $fonts['serifb'], 96, $w - 2 * $m );
		$b  = imagettfbbox( $sz, 0, $fonts['serifb'], $name );
		imagettftext( $im, $sz, 0, (int) ( ( $w - ( $b[2] - $b[0] ) ) / 2 ), (int) ( $m + $sz ), $ink, $fonts['serifb'], $name );
		$y = (int) ( $m + $sz * 1.35 );
		imagefilledrectangle( $im, $m, $y, $w - $m, $y + 4, $ink );
		imagettftext( $im, 15, 0, $m, $y + 32, $ink, $sans, mb_strtoupper( $date_label ) );
		imagefilledrectangle( $im, $m, $y + 44, $w - $m, $y + 45, $ink );
		$y += 70;
		if ( $lead ) {
			$words = preg_split( '/\s+/u', $lead['title'] );
			$line  = '';
			$lines = array();
			foreach ( $words as $wd ) {
				$try = trim( $line . ' ' . $wd );
				$bb  = imagettfbbox( 40, 0, $fonts['serifb'], $try );
				if ( $line && $bb[2] - $bb[0] > $w - 2 * $m ) {
					$lines[] = $line;
					$line    = $wd;
				} else {
					$line = $try;
				}
			}
			$lines[] = $line;
			if ( count( $lines ) > 3 ) {
				$lines    = array_slice( $lines, 0, 3 );
				$lines[2] = preg_replace( '/\s+\S+$/u', '', $lines[2] ) . '…';
			}
			foreach ( $lines as $l ) {
				$y += 50;
				imagettftext( $im, 40, 0, $m, $y, $ink, $fonts['serifb'], $l );
			}
			$y += 28;
			if ( $lead['image'] ) {
				$bytes = self::jpeg( $lead['image'], 0.6, $gray, $w - 2 * $m );
				$pic   = $bytes ? @imagecreatefromstring( $bytes ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors
				if ( $pic ) {
					$pw = imagesx( $pic );
					$ph = imagesy( $pic );
					$dh = (int) round( ( $w - 2 * $m ) * $ph / $pw );
					imagecopyresampled( $im, $pic, $m, $y, 0, 0, $w - 2 * $m, $dh, $pw, $ph );
					imagedestroy( $pic );
					$y += $dh + 26;
				}
			}
		}
		// Grey text lines suggest the columns below.
		$cols = 3;
		$cw   = ( $w - 2 * $m - 2 * 22 ) / $cols;
		$grey = imagecolorallocate( $im, 214, 217, 222 );
		for ( $c = 0; $c < $cols; $c++ ) {
			$x = (int) ( $m + $c * ( $cw + 22 ) );
			imagefilledrectangle( $im, $x, $y, (int) ( $x + $cw * 0.6 ), $y + 12, $acc );
			for ( $ly = $y + 30; $ly < $h - $m - 20; $ly += 17 ) {
				imagefilledrectangle( $im, $x, $ly, (int) ( $x + $cw * ( 0 === ( $ly / 17 ) % 7 ? 0.7 : 1 ) ), $ly + 7, $grey );
			}
		}
		imagefilledrectangle( $im, $m, $h - $m, $w - $m, $h - $m + 1, $mut );
		ob_start();
		imagejpeg( $im, null, 82 );
		imagedestroy( $im );
		return (string) ob_get_clean();
	}

	/* ================================================================ Admin actions */

	private static function request_options() {
		$in = isset( $_POST['ec'] ) && is_array( $_POST['ec'] ) ? wp_unslash( $_POST['ec'] ) : array(); // phpcs:ignore WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput -- nonce checked by the caller; cleaned field by field in clean()
		// Unticked boxes are absent from the form.
		foreach ( array( 'others', 'images', 'gray', 'new_page' ) as $k ) {
			$in[ $k ] = empty( $in[ $k ] ) ? 0 : 1;
		}
		if ( ! isset( $in['sections'] ) ) {
			$in['sections'] = array();
		}
		return self::clean( array_map( static fn( $v ) => is_array( $v ) ? array_map( 'sanitize_text_field', $v ) : sanitize_text_field( (string) $v ), $in ), self::options() );
	}

	public static function handle_generate() {
		check_admin_referer( 'editorialos_ecopy_generate' );
		if ( ! current_user_can( 'upload_files' ) || ! current_user_can( 'publish_posts' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'sumcoders-newsroom' ), 403 );
		}
		$back    = admin_url( 'admin.php?page=editorialos-epaper' );
		$o       = self::request_options();
		$date    = isset( $_POST['date'] ) ? sanitize_text_field( wp_unslash( $_POST['date'] ) ) : '';
		$date    = preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) && strtotime( $date ) ? $date : wp_date( 'Y-m-d' );
		$picked  = isset( $_POST['picked'] ) ? array_values( array_filter( array_map( 'absint', (array) $_POST['picked'] ) ) ) : array();
		$title   = isset( $_POST['title'] ) ? sanitize_text_field( wp_unslash( $_POST['title'] ) ) : '';
		$preview = ! empty( $_POST['preview'] );
		if ( ! empty( $_POST['remember'] ) ) {
			$keep = get_option( self::OPTION, array() );
			$keep = is_array( $keep ) ? $keep : array();
			foreach ( array( 'auto', 'auto_hour', 'auto_window', 'auto_status' ) as $k ) { // daily settings have their own form
				unset( $o[ $k ] );
			}
			update_option( self::OPTION, array_merge( $keep, array_intersect_key( $o, self::defaults() ) ), false );
		}
		$r = self::build( $o, $date, $picked, $title );
		if ( is_wp_error( $r ) ) {
			if ( $preview ) {
				wp_die( esc_html( $r->get_error_message() ), esc_html__( 'E-copy', 'sumcoders-newsroom' ), array( 'back_link' => true ) );
			}
			Admin\Admin::toast( 'error', $r->get_error_message() );
			wp_safe_redirect( $back );
			exit;
		}
		if ( $preview ) {
			while ( ob_get_level() ) {
				ob_end_clean();
			}
			nocache_headers();
			header( 'Content-Type: application/pdf' );
			header( 'Content-Length: ' . strlen( $r['pdf'] ) );
			header( 'Content-Disposition: inline; filename="e-copy-preview-' . $date . '.pdf"' );
			header( 'X-Content-Type-Options: nosniff' );
			echo $r['pdf']; // phpcs:ignore WordPress.Security.EscapeOutput -- PDF bytes
			exit;
		}
		$id = Hubs::store_generated(
			$r['pdf'],
			$date,
			$r['title'],
			array(
				'status'  => ! empty( $_POST['draft'] ) ? 'draft' : 'publish',
				'premium' => ! empty( $_POST['premium'] ),
				'cover'   => $r['cover'],
				'pages'   => $r['pages'],
				'stories' => $r['stories'],
				'replace' => ! empty( $_POST['replace'] ),
			)
		);
		if ( is_wp_error( $id ) ) {
			Admin\Admin::toast( 'error', $id->get_error_message() );
		} else {
			Audit::log( 'epaper_generated', 'epaper ' . $id, $r['title'] . ' (' . $r['pages'] . ' pages, ' . $r['stories'] . ' stories)' );
			Admin\Admin::toast( 'success', sprintf( 'E-copy generated: %d pages, %d stories.', $r['pages'], $r['stories'] ) );
		}
		wp_safe_redirect( $back );
		exit;
	}

	public static function handle_auto() {
		check_admin_referer( 'editorialos_ecopy_auto' );
		if ( ! current_user_can( 'upload_files' ) || ! current_user_can( 'publish_posts' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'sumcoders-newsroom' ), 403 );
		}
		$in = array(
			'auto'        => ! empty( $_POST['auto'] ) ? 1 : 0,
			'auto_hour'   => isset( $_POST['auto_hour'] ) ? (int) $_POST['auto_hour'] : 6,
			'auto_window' => isset( $_POST['auto_window'] ) ? sanitize_key( wp_unslash( $_POST['auto_window'] ) ) : 'prev',
			'auto_status' => isset( $_POST['auto_status'] ) ? sanitize_key( wp_unslash( $_POST['auto_status'] ) ) : 'publish',
			'premium'     => ! empty( $_POST['premium'] ) ? 1 : 0,
		);
		$o  = self::clean( $in, self::options() );
		$keep = get_option( self::OPTION, array() );
		$keep = is_array( $keep ) ? $keep : array();
		update_option( self::OPTION, array_merge( $keep, array_intersect_key( $o, array_flip( array( 'auto', 'auto_hour', 'auto_window', 'auto_status', 'premium' ) ) ) ), false );
		Audit::log( 'epaper_auto_saved', $o['auto'] ? 'on at ' . $o['auto_hour'] . ':00' : 'off' );
		Admin\Admin::toast( 'success', $o['auto'] ? sprintf( 'A new e-copy will be generated every day after %02d:00.', $o['auto_hour'] ) : 'Daily e-copy is off.' );
		wp_safe_redirect( admin_url( 'admin.php?page=editorialos-epaper' ) );
		exit;
	}

	/** Hourly: generate today's e-copy once the chosen hour has passed. */
	public static function auto_run() {
		$o = self::options();
		if ( empty( $o['auto'] ) ) {
			return;
		}
		$today = wp_date( 'Y-m-d' );
		if ( (int) wp_date( 'G' ) < (int) $o['auto_hour'] || get_option( self::LAST ) === $today ) {
			return;
		}
		update_option( self::LAST, $today, false ); // first, so a failing run is not retried every hour
		// Never replace an e-copy someone generated or uploaded by hand for today.
		foreach ( Hubs::editions( 5 ) as $e ) {
			if ( get_post_meta( $e->ID, '_editorialos_ep_date', true ) === $today && ! get_post_meta( $e->ID, '_editorialos_ep_auto', true ) ) {
				return;
			}
		}
		$o['mode']   = 'auto';
		$o['window'] = $o['auto_window'];
		$r           = self::build( $o, $today );
		if ( is_wp_error( $r ) ) {
			Audit::log( 'epaper_auto_skipped', $today, $r->get_error_message() );
			return;
		}
		$id = Hubs::store_generated(
			$r['pdf'],
			$today,
			$r['title'],
			array(
				'status'  => $o['auto_status'],
				'premium' => ! empty( $o['premium'] ),
				'cover'   => $r['cover'],
				'pages'   => $r['pages'],
				'stories' => $r['stories'],
				'replace' => true,
				'auto'    => true,
			)
		);
		if ( ! is_wp_error( $id ) ) {
			Audit::log( 'epaper_generated', 'epaper ' . $id, $r['title'] . ' (daily, ' . $r['pages'] . ' pages)' );
		}
	}
}
