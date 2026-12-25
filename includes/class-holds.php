<?php
/**
 * Seats that the current buyer holds in Seatmap Pro.
 *
 * @package SeatmapPro\Seating
 */

namespace SeatmapPro\Seating;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps one booking session per event in the WooCommerce session of the buyer. The browser never sees its ID.
 */
class Holds {

	const KEY = 'seatmap_pro_holds';

	/**
	 * Reads the holds.
	 *
	 * @return array<string,array{session:string,until:int,seats:int[]}>
	 */
	private static function all() {
		$holds = WC()->session ? WC()->session->get( self::KEY ) : null;
		return is_array( $holds ) ? $holds : array();
	}

	/**
	 * Saves or forgets the hold of an event.
	 *
	 * @param string     $event_id Event ID.
	 * @param array|null $hold     Hold, or null to forget it.
	 */
	private static function save( $event_id, $hold ) {
		$holds = self::all();
		if ( null === $hold ) {
			unset( $holds[ $event_id ] );
		} else {
			$holds[ $event_id ] = $hold;
		}
		WC()->session->set( self::KEY, $holds );
	}

	/**
	 * Holds seats together with the seats that are held already.
	 *
	 * @param string $event_id Event ID.
	 * @param int[]  $seat_ids All seats of the event that the buyer wants.
	 * @return array<int,int> Price group ID of each seat.
	 * @throws Api_Error If a seat is taken or the call fails.
	 */
	public static function hold( $event_id, array $seat_ids ) {
		$hold = self::all()[ $event_id ] ?? null;
		$data = null;
		if ( $hold ) {
			try {
				$data = Api::lock( $hold['session'], $seat_ids );
			} catch ( Api_Error $error ) {
				if ( ! $error->is_session_gone() ) {
					throw $error;
				}
			}
		}
		if ( null === $data ) {
			$hold = array( 'session' => Api::open_session( $event_id ) );
			$data = Api::lock( $hold['session'], $seat_ids );
		}
		$prices = self::prices( $data );
		self::save(
			$event_id,
			array(
				'session' => $hold['session'],
				'until'   => time() + (int) ( $data['expiresInSeconds'] ?? 0 ),
				'seats'   => array_keys( $prices ),
			)
		);
		return $prices;
	}

	/**
	 * Whether the seats stay held for at least one more minute, so no call is needed.
	 *
	 * @param string $event_id Event ID.
	 * @param int[]  $seat_ids Seat IDs.
	 * @return bool
	 */
	public static function covers( $event_id, array $seat_ids ) {
		$hold = self::all()[ $event_id ] ?? null;
		return $hold && $hold['until'] > time() + MINUTE_IN_SECONDS && ! array_diff( $seat_ids, $hold['seats'] );
	}

	/**
	 * Time when the first hold ends, or 0.
	 *
	 * @return int
	 */
	public static function until() {
		$times = array_filter( array_column( self::all(), 'until' ) );
		return $times ? min( $times ) : 0;
	}

	/**
	 * Returns seats to sale. A failure is harmless: the hold ends by itself.
	 *
	 * @param string $event_id Event ID.
	 * @param int[]  $seat_ids Seat IDs.
	 */
	public static function drop( $event_id, array $seat_ids ) {
		$hold     = self::all()[ $event_id ] ?? null;
		$seat_ids = $hold ? array_intersect( $seat_ids, $hold['seats'] ) : array();
		if ( ! $seat_ids ) {
			return;
		}
		try {
			Api::unlock( $hold['session'], $seat_ids );
			$hold['seats'] = array_values( array_diff( $hold['seats'], $seat_ids ) );
			self::save( $event_id, $hold );
		} catch ( Api_Error $error ) {
			self::save( $event_id, null );
			if ( ! $error->is_session_gone() ) {
				self::release( $hold['session'] );
			}
		}
	}

	/**
	 * Returns all held seats to sale.
	 */
	public static function drop_all() {
		foreach ( self::all() as $event_id => $hold ) {
			self::save( $event_id, null );
			self::release( $hold['session'] );
		}
	}

	/**
	 * Freezes exactly these seats for an order. The buyer's hold is used up.
	 *
	 * @param string $event_id Event ID.
	 * @param int[]  $seat_ids Seat IDs.
	 * @return array{session:string,prices:array<int,int>}
	 * @throws Api_Error If a seat is taken or the call fails.
	 */
	public static function take( $event_id, array $seat_ids ) {
		$hold = self::all()[ $event_id ] ?? null;
		if ( $hold && ! array_diff( $hold['seats'], $seat_ids ) ) {
			try {
				$prices = self::prices( Api::checkout( $hold['session'], $seat_ids ) );
				if ( count( $prices ) === count( $seat_ids ) ) {
					self::save( $event_id, null );
					return array(
						'session' => $hold['session'],
						'prices'  => $prices,
					);
				}
			} catch ( Api_Error $error ) {
				if ( ! $error->is_session_gone() ) {
					throw $error;
				}
			}
		}
		if ( $hold ) {
			self::save( $event_id, null );
			self::release( $hold['session'] );
		}
		$session = Api::open_session( $event_id );
		return array(
			'session' => $session,
			'prices'  => self::prices( Api::checkout( $session, $seat_ids ) ),
		);
	}

	/**
	 * Cancels a session that has sold nothing. A failure is harmless: the hold ends by itself.
	 *
	 * @param string $session_id Session ID.
	 */
	public static function release( $session_id ) {
		try {
			Api::release( $session_id );
		} catch ( Api_Error $error ) {
			log_error( $error->getMessage() );
		}
	}

	/**
	 * Reads the price group of each seat from an answer of the Booking API.
	 *
	 * @param array $data Session.
	 * @return array<int,int>
	 */
	private static function prices( array $data ) {
		$prices = array();
		foreach ( $data['cart']['seats'] ?? array() as $line ) {
			$prices[ (int) $line['id'] ] = (int) ( $line['priceId'] ?? 0 );
		}
		return $prices;
	}
}
