<?php
/**
 * Market data: rows editors enter (FX, indices, commodities, city traffic). No external feed is called.
 *
 * @package EditorialOS\Newsroom
 */

namespace EditorialOS\Newsroom;

defined( 'ABSPATH' ) || exit;

final class Market {

	const OPTION = 'editorialos_market';

	const GROUPS = array(
		'fx'          => 'Currencies',
		'equities'    => 'Equities',
		'commodities' => 'Commodities',
		'rates'       => 'Rates & yields',
		'crypto'      => 'Crypto',
		'city'        => 'City (traffic, power, notices)',
	);

	/** @return array{items: array, updated: int} */
	public static function data() {
		$d = get_option( self::OPTION, null );
		if ( ! is_array( $d ) ) {
			$d = array( 'items' => array(), 'updated' => 0 );
		}
		$d['items'] = array_values( array_filter( array_map( array( __CLASS__, 'clean' ), (array) ( $d['items'] ?? array() ) ) ) );
		return $d;
	}

	public static function items( $groups = null ) {
		$items = self::data()['items'];
		if ( null === $groups ) {
			return $items;
		}
		$groups = (array) $groups;
		return array_values( array_filter( $items, static fn( $i ) => in_array( $i['group'], $groups, true ) ) );
	}

	public static function save( array $items ) {
		$clean = array_values( array_filter( array_map( array( __CLASS__, 'clean' ), array_slice( $items, 0, 60 ) ) ) );
		update_option( self::OPTION, array( 'items' => $clean, 'updated' => time() ), true );
		do_action( 'editorialos_market_saved' ); // Markets records the day's values for its charts
		return self::data();
	}

	public static function clean( $i ) {
		if ( ! is_array( $i ) ) {
			return null;
		}
		$label = mb_substr( sanitize_text_field( (string) ( $i['label'] ?? '' ) ), 0, 40 );
		if ( '' === $label ) {
			return null;
		}
		$group = sanitize_key( $i['group'] ?? 'fx' );
		$dir   = sanitize_key( $i['dir'] ?? '' );
		return array(
			'label'  => $label,
			'value'  => mb_substr( sanitize_text_field( (string) ( $i['value'] ?? '' ) ), 0, 24 ),
			'change' => mb_substr( sanitize_text_field( (string) ( $i['change'] ?? '' ) ), 0, 16 ),
			'dir'    => in_array( $dir, array( 'up', 'down', 'flat' ), true ) ? $dir : self::guess_dir( (string) ( $i['change'] ?? '' ) ),
			'note'   => mb_substr( sanitize_text_field( (string) ( $i['note'] ?? '' ) ), 0, 60 ),
			'group'  => isset( self::GROUPS[ $group ] ) ? $group : 'fx',
			'ticker' => ! isset( $i['ticker'] ) || ( (bool) $i['ticker'] && 'false' !== $i['ticker'] ),
		);
	}

	private static function guess_dir( $change ) {
		$change = trim( $change );
		if ( '' === $change || preg_match( '/^[+]?0+(\.0+)?%?$/', $change ) ) {
			return 'flat';
		}
		return str_starts_with( $change, '-' ) || str_starts_with( $change, '−' ) ? 'down' : 'up';
	}
}
