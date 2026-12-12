<?php
/**
 * Homepage builder data: an ordered list of sections per template, and the story queries behind them.
 *
 * @package EditorialOS\Newsroom
 */

namespace EditorialOS\Newsroom;

defined( 'ABSPATH' ) || exit;

final class Homepage {

	const TEMPLATES = array(
		'global'  => array( 'Global Wire', 'A wire-service front page: dense lead package, latest wire, desks and markets.' ),
		'city'    => array( 'City Pulse', 'A city-first front page: what is happening now, briefs, neighbourhoods and city life.' ),
		'capital' => array( 'Capital Intelligence', 'A business-intelligence front page: market board, analysis, companies and reports.' ),
		'spotlight' => array( 'Spotlight', 'A visual magazine front page: full-bleed hero slider, mosaic, long reads, photography and video.' ),
	);

	/** Section types: type => [label, has a story source, default count, description] */
	const TYPES = array(
		'lead'       => array( 'Lead package', true, 5, 'One big lead story with supporting headlines.' ),
		'grid'       => array( 'Story grid', true, 4, 'Cards in a grid.' ),
		'list'       => array( 'Headline list', true, 6, 'Compact numbered or timed headlines.' ),
		'rail'       => array( 'Scrolling rail', true, 6, 'A horizontal strip of cards.' ),
		'split'      => array( 'Feature + list', true, 5, 'One large card beside a list.' ),
		'opinion'    => array( 'Opinion & analysis', true, 4, 'Columnist cards with author photos.' ),
		'briefs'     => array( '60-second briefs', true, 6, 'Short briefs in a timeline.' ),
		'live'       => array( 'Live now', false, 3, 'Live coverage that is still running. Hidden when none is.' ),
		'markets'    => array( 'Market board', false, 0, 'The market data you enter in Sumcoders Newsroom › Market data.' ),
		'city_now'   => array( 'City now', false, 0, 'Traffic and city notices from Market data (group “City”).' ),
		'most_read'  => array( 'Most read', false, 5, 'Most viewed stories of the last 7 days.' ),
		'locations'  => array( 'Neighbourhoods', false, 8, 'Location hubs with their latest story.' ),
		'my_city'    => array( 'Your city', false, 6, 'Latest stories from the city each reader picks (starts with the home city).' ),
		'hero_slider' => array( 'Hero slider', true, 5, 'A full-width carousel of top stories with large pictures.' ),
		'mosaic'     => array( 'Mosaic', true, 5, 'One large and four smaller picture stories in an asymmetric grid.' ),
		'tabs'       => array( 'Tabs: latest / most read / trending', false, 6, 'Three lists readers switch between.' ),
		'video'      => array( 'Video rail', true, 6, 'A dark band of video stories (format “Video”), falling back to the latest picture stories.' ),
		'columns'    => array( 'Desk columns', false, 3, 'The busiest desks side by side: lead story and headlines from each.' ),
		'timeline'   => array( 'Timeline', true, 8, 'The latest stories on a vertical timeline with times.' ),
		'topics'     => array( 'Trending topics', false, 12, 'Topics with the most stories in the last two weeks.' ),
		'authors'    => array( 'Our journalists', false, 6, 'Writers with their photo, role and latest story.' ),
		'premium'    => array( 'Premium call-to-action', false, 3, 'A subscription banner with premium story picks.' ),
		'longread'   => array( 'Long read', true, 1, 'One feature story: big picture, standfirst and reading time.' ),
		'photo'      => array( 'In pictures', true, 8, 'A scrolling strip of picture-led stories.' ),
		'newsletter' => array( 'Newsletter sign-up', false, 0, 'The newsletter form.' ),
		'ad'         => array( 'Ad slot', false, 0, 'One of the three homepage ad positions (Advertisements). Add several and drag them where you want ads.' ),
		'data_fx'      => array( 'Exchange rates', false, 0, 'Naira rates: official and parallel (Data widgets). Needs the Data widgets module.' ),
		'data_weather' => array( 'Weather', false, 0, 'Weather in your cities (Data widgets). Needs the Data widgets module.' ),
		'data_fuel'    => array( 'Fuel prices', false, 0, 'Pump prices by place (Data widgets). Needs the Data widgets module.' ),
		'data_scores'  => array( 'Football scores', false, 0, 'Today’s fixtures and results (Data widgets). Needs a football-data.org key.' ),
		'top_stories'  => array( 'Top stories', true, 9, 'A newspaper front: one big story, two supporting stories and a column of the latest headlines.' ),
		'just_in'      => array( 'Just in', false, 6, 'A strip of the very latest headlines with their times.' ),
		'trending_strip' => array( 'Trending now', false, 5, 'The five most read stories, numbered, in one row.' ),
		'developing'   => array( 'Developing stories', false, 4, 'Breaking stories and running live coverage on a red band. Hidden when there are none.' ),
		'cat_tabs'     => array( 'News by desk (tabs)', false, 4, 'Tabs for your biggest sections; each shows its latest stories.' ),
		'feature_band' => array( 'Investigations band', true, 4, 'A dark full-width band: one big investigation and three more. Falls back to exclusives, then the latest picture stories.' ),
		'explainers'   => array( 'Explainers', true, 4, 'Numbered explainer cards. Falls back to analysis, then the latest stories.' ),
		'features'     => array( 'Features & long reads', true, 3, 'Large picture cards with standfirst, byline and reading time.' ),
		'quick_reads'  => array( 'Quick reads', false, 6, 'Stories you can read in three minutes or less.' ),
		'more_news'    => array( 'More news', false, 4, 'Dense headline lists from your busiest sections, side by side.' ),
		'key_figures'  => array( 'By the numbers', false, 6, 'Big-number cards from Market data. Hidden when there is none.' ),
		'podcasts'     => array( 'Listen (podcasts & audio)', false, 4, 'Stories with an audio dispatch, playable on the page. Hidden when there are none.' ),
		'epaper'       => array( 'Today’s paper', false, 4, 'The latest e-paper edition and the ones before it. Needs the Video, podcasts & e-paper module.' ),
		'poll'         => array( 'Have your say (poll)', false, 0, 'The newest open poll or quiz. Needs the Polls module.' ),
		'fact_check'   => array( 'Fact-check', false, 4, 'The latest fact-checks with their verdicts. Needs the Fact-checks module.' ),
		'sponsored'    => array( 'Partner content', false, 3, 'Sponsored stories, clearly labelled. Hidden when there are none.' ),
		'app_promo'    => array( 'Never miss a story (app & alerts)', false, 0, 'Buttons to get alerts, install the app, follow on WhatsApp and join the newsletter.' ),
	);

	/** Story sources: kind => label. Values are term IDs for taxonomies, keys otherwise. */
	const SOURCES = array(
		'latest'        => 'Latest stories',
		'category'      => 'Category',
		'editorialos_topic'      => 'Topic',
		'editorialos_location'   => 'Location',
		'editorialos_industry'   => 'Industry',
		'editorialos_series'     => 'Series',
		'post_tag'      => 'Tag',
		'format'        => 'Story format',
		'flag'          => 'Flag',
		'post_type'     => 'Post type',
		'manual'        => 'Hand-picked stories',
	);

	const FLAGS = array(
		'lead'         => 'Lead stories',
		'editors_pick' => 'Editor’s picks',
		'trending'     => 'Trending',
		'exclusive'    => 'Exclusives',
		'breaking'     => 'Breaking',
		'premium'      => 'Premium',
		'evergreen'    => 'Evergreen',
	);

	/** @var int[] posts already shown on this page, so sections do not repeat each other */
	private static $shown = array();

	public static function init() {}

	public static function template() {
		$t = (string) Settings::get( 'home_template', 'global' );
		// Preview another template without switching: ?editorialos_template=city, editors only.
		if ( isset( $_GET['editorialos_template'] ) && current_user_can( 'editorialos_manage' ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			$p = sanitize_key( wp_unslash( $_GET['editorialos_template'] ) ); // phpcs:ignore WordPress.Security.NonceVerification
			if ( isset( self::TEMPLATES[ $p ] ) ) {
				return $p;
			}
		}
		return isset( self::TEMPLATES[ $t ] ) ? $t : 'global';
	}

	public static function option( $template ) {
		return 'editorialos_home_' . $template;
	}

	public static function sections( $template = null ) {
		$template = $template ? $template : self::template();
		$saved    = get_option( self::option( $template ), null );
		$list     = is_array( $saved ) ? $saved : self::defaults( $template );
		return array_values( array_filter( array_map( array( __CLASS__, 'clean_section' ), $list ) ) );
	}

	public static function save( $template, array $sections ) {
		if ( ! isset( self::TEMPLATES[ $template ] ) ) {
			return false;
		}
		$clean = array_values( array_filter( array_map( array( __CLASS__, 'clean_section' ), array_slice( $sections, 0, 40 ) ) ) );
		update_option( self::option( $template ), $clean, false );
		return $clean;
	}

	public static function reset( $template ) {
		delete_option( self::option( $template ) );
	}

	public static function clean_section( $s ) {
		if ( ! is_array( $s ) ) {
			return null;
		}
		$type = sanitize_key( $s['type'] ?? '' );
		if ( ! isset( self::TYPES[ $type ] ) ) {
			return null;
		}
		$kind = sanitize_key( $s['source'] ?? 'latest' );
		$kind = isset( self::SOURCES[ $kind ] ) ? $kind : 'latest';
		$value = sanitize_text_field( (string) ( $s['value'] ?? '' ) );
		if ( 'manual' === $kind ) {
			$ids   = array_slice( array_unique( array_filter( array_map( 'absint', explode( ',', $value ) ) ) ), 0, 24 );
			$value = implode( ',', $ids );
		} elseif ( 'category' === $kind || 'post_tag' === $kind || str_starts_with( $kind, 'fn_' ) ) {
			$value = (string) absint( $value );
		} elseif ( 'format' === $kind ) {
			$value = isset( Content::FORMATS[ $value ] ) ? $value : 'news';
		} elseif ( 'flag' === $kind ) {
			$value = isset( self::FLAGS[ $value ] ) ? $value : 'editors_pick';
		} elseif ( 'post_type' === $kind ) {
			$value = in_array( $value, Content::story_types(), true ) ? $value : 'post';
		} else {
			$value = '';
		}
		if ( 'ad' === $type ) {
			$kind  = 'latest';
			$value = in_array( (string) ( $s['value'] ?? '' ), Ads::HOME_SLOTS, true ) ? (string) $s['value'] : 'home_mid';
		}
		return array(
			'id'      => preg_match( '/^[a-z0-9]{4,16}$/', (string) ( $s['id'] ?? '' ) ) ? $s['id'] : substr( md5( wp_generate_uuid4() ), 0, 8 ),
			'type'    => $type,
			'title'   => mb_substr( sanitize_text_field( (string) ( $s['title'] ?? '' ) ), 0, 80 ),
			'source'  => $kind,
			'value'   => $value,
			'count'   => min( 24, max( 0, (int) ( $s['count'] ?? self::TYPES[ $type ][2] ) ) ),
			'enabled' => ! isset( $s['enabled'] ) || ( (bool) $s['enabled'] && 'false' !== $s['enabled'] ),
			'more'    => ! empty( $s['more'] ) && 'false' !== $s['more'],
			'columns' => in_array( (int) ( $s['columns'] ?? 0 ), array( 2, 3, 4 ), true ) ? (int) $s['columns'] : 0,
		);
	}

	/** Default layouts. Category sources are matched by slug at render time when the term exists. */
	public static function defaults( $template ) {
		$cat = static function ( $slug ) {
			$t = get_term_by( 'slug', $slug, 'category' );
			return $t ? (string) $t->term_id : '';
		};
		$s = static function ( $type, $title, $source = 'latest', $value = '', $count = null, $more = false ) use ( $cat ) {
			if ( 'category' === $source ) {
				$value = $cat( $value );
				if ( '' === $value ) {
					$source = 'latest';
				}
			}
			return array( 'type' => $type, 'title' => $title, 'source' => $source, 'value' => $value, 'count' => $count ?? self::TYPES[ $type ][2], 'more' => $more );
		};
		switch ( $template ) {
			case 'city':
				return array(
					$s( 'city_now', 'The city right now' ),
					$s( 'hero_slider', '', 'category', 'pulse', 4 ),
					$s( 'just_in', 'Just in' ),
					$s( 'my_city', 'Your city', 'latest', '', 6 ),
					$s( 'live', 'Live now' ),
					$s( 'developing', 'Happening now' ),
					$s( 'briefs', '60-second briefs', 'post_type', 'editorialos_brief', 6 ),
					$s( 'data_weather', 'Weather' ),
					$s( 'timeline', 'Across the city today', 'latest', '', 8 ),
					$s( 'locations', 'Around the city' ),
					$s( 'quick_reads', 'Quick reads' ),
					$s( 'ad', '' ),
					$s( 'photo', 'The city in pictures', 'latest', '', 8 ),
					$s( 'cat_tabs', 'City desks' ),
					$s( 'grid', 'News', 'category', 'news', 4, true ),
					$s( 'fact_check', 'Fact-check' ),
					$s( 'rail', 'Lifestyle', 'category', 'lifestyle', 6, true ),
					$s( 'poll', 'Your say' ),
					$s( 'topics', 'Trending in the city' ),
					$s( 'tabs', 'What people are reading' ),
					$s( 'more_news', 'More from the city' ),
					$s( 'sponsored', 'Partner content' ),
					$s( 'app_promo', 'Never miss a story' ),
					$s( 'newsletter', '' ),
				);
			case 'capital':
				return array(
					$s( 'markets', 'Markets' ),
					$s( 'key_figures', 'By the numbers' ),
					$s( 'data_fx', 'Naira watch' ),
					$s( 'lead', '', 'category', 'business', 5 ),
					$s( 'just_in', 'Market wire' ),
					$s( 'columns', 'The desks' ),
					$s( 'explainers', 'Explainers', 'format', 'explainer', 4 ),
					$s( 'longread', 'The big read', 'format', 'analysis', 1 ),
					$s( 'grid', 'Market reports', 'post_type', 'editorialos_mreport', 4, true ),
					$s( 'feature_band', 'Investigations', 'format', 'investigation', 4 ),
					$s( 'tabs', 'The wire' ),
					$s( 'ad', '' ),
					$s( 'opinion', 'Analysis & opinion', 'category', 'opinion', 4, true ),
					$s( 'premium', 'Capital Premium' ),
					$s( 'split', 'Politics & policy', 'category', 'politics', 5, true ),
					$s( 'cat_tabs', 'Sectors' ),
					$s( 'fact_check', 'Fact-check' ),
					$s( 'podcasts', 'Listen' ),
					$s( 'authors', 'Our analysts' ),
					$s( 'more_news', 'More news' ),
					$s( 'epaper', 'Today’s paper' ),
					$s( 'sponsored', 'Partner insights' ),
					$s( 'newsletter', '' ),
				);
			case 'spotlight':
				return array(
					$s( 'hero_slider', '', 'latest', '', 5 ),
					$s( 'trending_strip', 'Trending now' ),
					$s( 'mosaic', 'Spotlight', 'flag', 'editors_pick', 5 ),
					$s( 'features', 'Features & long reads', 'flag', 'evergreen', 3 ),
					$s( 'longread', 'The long read', 'latest', '', 1 ),
					$s( 'photo', 'In pictures', 'latest', '', 8 ),
					$s( 'video', 'Watch', 'format', 'video', 6 ),
					$s( 'feature_band', 'Investigations', 'format', 'investigation', 4 ),
					$s( 'rail', 'Culture', 'category', 'entertainment', 6, true ),
					$s( 'quick_reads', 'Quick reads' ),
					$s( 'ad', '' ),
					$s( 'opinion', 'Voices', 'category', 'opinion', 4, true ),
					$s( 'podcasts', 'Listen' ),
					$s( 'poll', 'Have your say' ),
					$s( 'topics', 'Trending' ),
					$s( 'authors', 'Our writers' ),
					$s( 'app_promo', 'Never miss a story' ),
					$s( 'newsletter', '' ),
				);
			default:
				return array(
					$s( 'just_in', 'Just in' ),
					$s( 'top_stories', '', 'latest', '', 9 ),
					$s( 'live', 'Live now' ),
					$s( 'developing', 'Developing stories' ),
					$s( 'trending_strip', 'Trending now' ),
					$s( 'markets', 'Markets' ),
					$s( 'cat_tabs', 'News by desk' ),
					$s( 'timeline', 'The wire', 'latest', '', 8 ),
					$s( 'mosaic', 'Editor’s picks', 'flag', 'editors_pick', 5 ),
					$s( 'feature_band', 'Investigations', 'format', 'investigation', 4 ),
					$s( 'columns', 'Desks' ),
					$s( 'ad', '' ),
					$s( 'explainers', 'Explainers', 'format', 'explainer', 4 ),
					$s( 'tabs', 'Most read & trending' ),
					$s( 'video', 'Video', 'format', 'video', 6 ),
					$s( 'fact_check', 'Fact-check' ),
					$s( 'opinion', 'Opinion', 'category', 'opinion', 4, true ),
					$s( 'key_figures', 'By the numbers' ),
					$s( 'data_fx', 'Naira today' ),
					$s( 'topics', 'Trending topics' ),
					$s( 'features', 'Features & long reads', 'flag', 'evergreen', 3 ),
					$s( 'grid', 'Sports', 'category', 'sports', 4, true ),
					$s( 'more_news', 'More news' ),
					$s( 'podcasts', 'Listen' ),
					$s( 'poll', 'Have your say' ),
					$s( 'premium', 'Go premium' ),
					$s( 'sponsored', 'Partner content' ),
					$s( 'epaper', 'Today’s paper' ),
					$s( 'app_promo', 'Never miss a story' ),
					$s( 'newsletter', '' ),
				);
		}
	}

	/** Section types added in 1.6, merged once into layouts saved before them. */
	const NEW_TYPES_16 = array( 'top_stories', 'just_in', 'trending_strip', 'developing', 'cat_tabs', 'feature_band', 'explainers', 'features', 'quick_reads', 'more_news', 'key_figures', 'podcasts', 'epaper', 'poll', 'fact_check', 'sponsored', 'app_promo', 'data_fx', 'data_weather' );

	/**
	 * Add the 1.6 sections to every saved layout, each after the section it follows in the template's default
	 * (or before the newsletter). Existing sections, their order and settings are kept; types already present are skipped.
	 */
	public static function merge_new_sections() {
		foreach ( array_keys( self::TEMPLATES ) as $tpl ) {
			$saved = get_option( self::option( $tpl ), null );
			if ( ! is_array( $saved ) ) {
				continue; // not customised: the new defaults apply already
			}
			$list  = array_values( $saved );
			$types = array_map( static fn( $x ) => is_array( $x ) ? (string) ( $x['type'] ?? '' ) : '', $list );
			$prev  = '';
			foreach ( self::defaults( $tpl ) as $def ) {
				if ( in_array( $def['type'], self::NEW_TYPES_16, true ) && ! in_array( $def['type'], $types, true ) ) {
					$at = false;
					if ( '' !== $prev ) {
						$i  = array_search( $prev, $types, true );
						$at = false === $i ? false : $i + 1;
					}
					if ( false === $at ) {
						$nl = array_search( 'newsletter', $types, true );
						$at = false === $nl ? count( $list ) : $nl;
					}
					array_splice( $list, $at, 0, array( $def ) );
					array_splice( $types, $at, 0, array( $def['type'] ) );
				}
				$prev = $def['type'];
			}
			self::save( $tpl, $list );
		}
		if ( class_exists( __NAMESPACE__ . '\\Cache' ) ) {
			Cache::bump();
		}
	}

	/**
	 * Like posts(), but when every matching story is already on the page, show them again rather than an empty
	 * section (small sites); later sections then skip them as usual.
	 */
	public static function posts_any( array $section, $count = null ) {
		$posts = self::posts( $section, $count );
		if ( $posts ) {
			return $posts;
		}
		$keep        = self::$shown;
		self::$shown = array();
		$posts       = self::posts( $section, $count );
		self::$shown = array_values( array_unique( array_merge( $keep, wp_list_pluck( $posts, 'ID' ) ) ) );
		return $posts;
	}

	/**
	 * posts_any() for a section, then topped up from each fallback source ([source, value] pairs) in turn until
	 * the section has $count stories or the fallbacks run out.
	 */
	public static function posts_chain( array $section, array $fallbacks, $count = null ) {
		$count = null === $count ? (int) $section['count'] : (int) $count;
		$posts = self::posts_any( $section, $count );
		$have  = wp_list_pluck( $posts, 'ID' );
		foreach ( $fallbacks as $fb ) {
			if ( count( $posts ) >= $count ) {
				break;
			}
			foreach ( self::posts_any( array_merge( $section, array( 'source' => $fb[0], 'value' => $fb[1] ) ), $count ) as $p ) {
				if ( count( $posts ) < $count && ! in_array( $p->ID, $have, true ) ) {
					$posts[] = $p;
					$have[]  = $p->ID;
				}
			}
		}
		return $posts;
	}

	/** Mark posts as shown (themes call this for anything they render outside sections, e.g. the ticker). */
	public static function mark_shown( array $ids ) {
		self::$shown = array_values( array_unique( array_merge( self::$shown, array_map( 'intval', $ids ) ) ) );
	}

	/**
	 * Stories for a section.
	 *
	 * @return \WP_Post[]
	 */
	public static function posts( array $section, $count = null ) {
		$count = null === $count ? (int) $section['count'] : (int) $count;
		if ( $count <= 0 ) {
			return array();
		}
		$args = array(
			'post_type'           => array( 'post' ),
			'post_status'         => 'publish',
			'posts_per_page'      => $count,
			'ignore_sticky_posts' => true,
			'no_found_rows'       => true,
			'post__not_in'        => self::$shown, // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in -- short list of stories already shown on this page
		);
		$v = $section['value'];
		switch ( $section['source'] ) {
			case 'category':
				$args['cat'] = (int) $v;
				break;
			case 'editorialos_topic':
			case 'editorialos_location':
			case 'editorialos_industry':
			case 'editorialos_series':
				$args['post_type'] = Content::story_types();
				$args['tax_query'] = array( array( 'taxonomy' => $section['source'], 'terms' => array( (int) $v ) ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
				break;
			case 'format':
				$args['post_type']  = Content::story_types();
				$args['meta_query'] = array( array( 'key' => '_editorialos_format', 'value' => $v ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
				break;
			case 'flag':
				$args['post_type']  = Content::story_types();
				$args['meta_query'] = Content::flag_query( $v ); // phpcs:ignore WordPress.DB.SlowDBQuery
				break;
			case 'post_type':
				$args['post_type'] = array( $v );
				break;
			case 'post_tag':
				$args['post_type'] = Content::story_types();
				$args['tag_id']    = (int) $v;
				break;
			case 'manual':
				$ids = array_filter( array_map( 'absint', explode( ',', (string) $v ) ) );
				if ( ! $ids ) {
					return array();
				}
				$args['post_type']      = Content::story_types();
				$args['post__in']       = $ids;
				$args['orderby']        = 'post__in';
				$args['post__not_in']   = array(); // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in -- short list of stories already shown on this page
				$args['posts_per_page'] = min( $count, count( $ids ) );
				break;
		}
		if ( 'lead' === $section['type'] && 'latest' === $section['source'] ) {
			// lead stories first, then the rest by date
			$lead = get_posts( array_merge( $args, array( 'posts_per_page' => 1, 'meta_query' => Content::flag_query( 'lead' ) ) ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
			if ( $lead ) {
				$args['post__not_in'][] = $lead[0]->ID;
				$args['posts_per_page'] = $count - 1;
				$posts = array_merge( $lead, get_posts( $args ) );
				self::mark_shown( wp_list_pluck( $posts, 'ID' ) );
				return $posts;
			}
		}
		$posts = get_posts( $args );
		if ( 'briefs' !== $section['type'] && 'list' !== $section['type'] ) {
			self::mark_shown( wp_list_pluck( $posts, 'ID' ) );
		}
		return $posts;
	}

	/** "More" link for a section's source. */
	public static function more_url( array $section ) {
		$v = $section['value'];
		switch ( $section['source'] ) {
			case 'category':
			case 'editorialos_topic':
			case 'editorialos_location':
			case 'editorialos_industry':
			case 'editorialos_series':
			case 'post_tag':
				$term = get_term( (int) $v, $section['source'] );
				$link = $term && ! is_wp_error( $term ) ? get_term_link( $term ) : '';
				return is_wp_error( $link ) ? '' : $link;
			case 'post_type':
				return (string) get_post_type_archive_link( $v );
			case 'latest':
				$page = (int) get_option( 'page_for_posts' );
				return $page ? get_permalink( $page ) : '';
		}
		return '';
	}

	/** Most read in the last N days (metrics), falling back to most commented then latest. */
	public static function most_read( $count = 5, $days = 7 ) {
		$ids = Plugin::on( 'analytics' ) ? Metrics::top( $count, $days ) : array();
		if ( count( $ids ) < $count ) {
			$more = get_posts(
				array(
					'post_type'      => Content::story_types(),
					'posts_per_page' => $count - count( $ids ),
					'post__not_in'   => $ids, // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in -- short list of stories already shown on this page
					'orderby'        => array( 'comment_count' => 'DESC', 'date' => 'DESC' ),
					'date_query'     => array( array( 'after' => '30 days ago' ) ),
					'fields'         => 'ids',
					'no_found_rows'  => true,
				)
			);
			$ids = array_merge( $ids, $more );
		}
		return $ids ? get_posts( array( 'post_type' => Content::story_types(), 'post__in' => $ids, 'orderby' => 'post__in', 'posts_per_page' => count( $ids ), 'no_found_rows' => true ) ) : array();
	}
}
