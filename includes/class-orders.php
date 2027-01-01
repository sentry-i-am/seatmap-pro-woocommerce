<?php
/**
 * Repeats the life of an order in Seatmap Pro.
 *
 * @package SeatmapPro\Seating
 */

namespace SeatmapPro\Seating;

defined( 'ABSPATH' ) || exit;

/**
 * Sells the seats when an order is placed and returns them when it is cancelled or refunded.
 *
 * The seats are sold before the payment: Seatmap Pro keeps a frozen session for ten minutes, and a payment can take
 * longer. An order that stays unpaid is cancelled later.
 */
class Orders {

	const SESSIONS = '_seatmap_pro_sessions';
	const EVENT    = '_seatmap_pro_event_id';
	const SEAT     = '_seatmap_pro_seat_id';
	const GROUP    = '_seatmap_pro_price_id';
	const RELEASED = '_seatmap_pro_released';

	const UNPAID_ACTION  = 'seatmap_pro_cancel_unpaid';
	const RELEASE_ACTION = 'seatmap_pro_release';
	const LAST_ORDER     = 'seatmap_pro_order';
	const UNPAID         = array( 'pending', 'failed', 'checkout-draft' );
	const MAX_ATTEMPTS   = 6;
	const GUIDE          = 'https://seatmap.pro/knowledge-base/ticketing-plugins/woocommerce/#troubleshooting';

	/**
	 * Adds the hooks.
	 */
	public static function register() {
		add_action( 'woocommerce_checkout_create_order_line_item', array( __CLASS__, 'save_seat' ), 10, 3 );
		add_action( 'woocommerce_checkout_order_created', array( __CLASS__, 'place_from_form' ) );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'place_from_block' ) );
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'follow_status' ), 10, 4 );
		add_action( 'woocommerce_order_refunded', array( __CLASS__, 'refund' ), 10, 2 );
		add_action( 'woocommerce_before_trash_order', array( __CLASS__, 'forget' ), 10, 2 );
		add_action( 'woocommerce_before_delete_order', array( __CLASS__, 'forget' ), 10, 2 );
		add_action( self::UNPAID_ACTION, array( __CLASS__, 'cancel_unpaid' ) );
		add_action( self::RELEASE_ACTION, array( __CLASS__, 'retry_release' ), 10, 5 );
	}

	/**
	 * Titles of the seat fields that buyers see.
	 *
	 * @return array<string,string>
	 */
	public static function columns() {
		return array(
			'section' => __( 'Section', 'seatmap-pro-seating' ),
			'row'     => __( 'Row', 'seatmap-pro-seating' ),
			'seat'    => __( 'Seat', 'seatmap-pro-seating' ),
		);
	}

	/**
	 * Copies the seat from the cart to the order.
	 *
	 * @param \WC_Order_Item_Product $item Order line.
	 * @param string                 $key  Cart line key.
	 * @param array                  $line Cart line.
	 */
	public static function save_seat( $item, $key, $line ) {
		if ( ! isset( $line[ Cart::ITEM ] ) ) {
			return;
		}
		$seat = $line[ Cart::ITEM ];
		foreach ( self::columns() as $name => $title ) {
			$item->update_meta_data( $title, $seat['names'][ $name ] );
		}
		$item->update_meta_data( self::EVENT, $seat['event'] );
		$item->update_meta_data( self::SEAT, (int) $seat['seat'] );
		$item->update_meta_data( self::GROUP, (int) $seat['group'] );
	}

	/**
	 * Order lines with seats that are not returned yet.
	 *
	 * @param \WC_Order $order Order.
	 * @return array<string,array<int,\WC_Order_Item_Product>>
	 */
	private static function seats( $order ) {
		$events = array();
		foreach ( $order->get_items() as $item ) {
			$seat_id = (int) $item->get_meta( self::SEAT );
			if ( $seat_id && ! $item->get_meta( self::RELEASED ) ) {
				$events[ (string) $item->get_meta( self::EVENT ) ][ $seat_id ] = $item;
			}
		}
		return $events;
	}

	/**
	 * Booking sessions that sold the seats of an order.
	 *
	 * @param \WC_Order $order Order.
	 * @return array<string,array{session:string,seats:int[]}>
	 */
	private static function sessions( $order ) {
		$sessions = $order->get_meta( self::SESSIONS );
		return is_array( $sessions ) ? $sessions : array();
	}

	/**
	 * Seats that an unpaid order of this buyer already has, for example after a declined card.
	 *
	 * @param string $event_id Event ID.
	 * @return int[]
	 */
	public static function seats_of_open_order( $event_id ) {
		$order = wc_get_order( (int) WC()->session->get( self::LAST_ORDER ) );
		return $order instanceof \WC_Order && $order->has_status( self::UNPAID ) ? ( self::sessions( $order )[ $event_id ]['seats'] ?? array() ) : array();
	}

	/**
	 * Sells the seats of an order from the classic checkout.
	 *
	 * @param \WC_Order $order Order.
	 * @throws \Exception If a seat is taken. WooCommerce shows the message and takes no payment.
	 */
	public static function place_from_form( $order ) {
		try {
			self::place( $order );
		} catch ( \Exception $error ) {
			// WooCommerce has saved the order already and creates another one for the next attempt. Only an order with
			// an earlier payment attempt has a history to keep.
			if ( WC()->session && (int) WC()->session->get( 'order_awaiting_payment' ) === $order->get_id() ) {
				$order->update_status( 'cancelled', __( 'The seats could not be booked, so the buyer was not charged.', 'seatmap-pro-seating' ) );
			} else {
				$order->delete( true );
			}
			throw $error;
		}
	}

	/**
	 * Sells the seats of a new order and remembers it.
	 *
	 * @param \WC_Order $order Order.
	 * @throws \Exception If a seat is taken.
	 */
	private static function place( $order ) {
		if ( ! self::seats( $order ) ) {
			return;
		}
		$last_id = WC()->session ? (int) WC()->session->get( self::LAST_ORDER ) : 0;
		if ( $last_id && $last_id !== $order->get_id() ) {
			self::replace( wc_get_order( $last_id ), $order );
		}
		self::sell( $order );
		if ( WC()->session ) {
			WC()->session->set( self::LAST_ORDER, $order->get_id() );
		}
		self::schedule_cancel( $order );
	}

	/**
	 * Sells the seats of an order from the checkout block.
	 *
	 * @param \WC_Order $order Order.
	 * @throws \Exception If a seat is taken.
	 */
	public static function place_from_block( $order ) {
		try {
			self::place( $order );
		} catch ( \Exception $error ) {
			throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( 'seatmap_pro_seats', esc_html( $error->getMessage() ), 409 );
		}
	}

	/**
	 * Cancels the unpaid order that the buyer replaces with a new one, so it does not keep the same seats.
	 *
	 * @param mixed     $old   Previous order.
	 * @param \WC_Order $order New order.
	 */
	private static function replace( $old, $order ) {
		if ( $old instanceof \WC_Order && $old->has_status( array( 'pending', 'failed' ) ) && self::sessions( $old ) ) {
			/* translators: %s: order number. */
			$old->update_status( 'cancelled', sprintf( __( 'The buyer changed the cart and placed order %s.', 'seatmap-pro-seating' ), $order->get_order_number() ) );
		}
	}

	/**
	 * Sells all seats of an order, or none of them.
	 *
	 * @param \WC_Order $order Order.
	 * @throws \Exception If a seat is taken or Seatmap Pro does not answer.
	 */
	private static function sell( $order ) {
		$events = self::seats( $order );
		$old    = self::sessions( $order );
		if ( self::matches( $events, $old ) ) {
			return;
		}
		if ( $old ) {
			self::release( $order );
		}
		$sold = array();
		foreach ( $events as $event_id => $items ) {
			$session = null;
			try {
				$taken   = Holds::take( $event_id, array_keys( $items ) );
				$session = $taken['session'];
				foreach ( $items as $seat_id => $item ) {
					if ( ( $taken['prices'][ $seat_id ] ?? 0 ) !== (int) $item->get_meta( self::GROUP ) ) {
						throw new Api_Error( "Seat $seat_id has another price group now" );
					}
				}
				Api::confirm( $session, 'WC-' . $order->get_id() );
				$sold[ $event_id ] = array(
					'session' => $session,
					'seats'   => array_keys( $items ),
				);
			} catch ( Api_Error $error ) {
				log_error( 'Order ' . $order->get_id() . ': ' . $error->getMessage() );
				if ( $session ) {
					$sold[ $event_id ] = array(
						'session' => $session,
						'seats'   => array_keys( $items ),
					);
				}
				foreach ( $sold as $event => $sale ) {
					self::release_session( $order->get_id(), $event, $sale['session'] );
				}
				$names = array();
				foreach ( array_intersect_key( $items, array_flip( $error->seats ) ) as $item ) {
					$names[] = self::names( $item );
				}
				throw new \Exception(
					esc_html( $names ? Cart::taken_message( $names ) : __( 'The seats could not be booked. Your card was not charged. Open the cart and try again.', 'seatmap-pro-seating' ) )
				);
			}
		}
		$order->update_meta_data( self::SESSIONS, $sold );
		$order->save_meta_data();
	}

	/**
	 * Whether the sessions sold exactly these seats.
	 *
	 * @param array $events   Lines of each event.
	 * @param array $sessions Sessions of each event.
	 * @return bool
	 */
	private static function matches( array $events, array $sessions ) {
		if ( count( $events ) !== count( $sessions ) ) {
			return false;
		}
		foreach ( $events as $event_id => $items ) {
			$seats = $sessions[ $event_id ]['seats'] ?? array();
			if ( count( $seats ) !== count( $items ) || array_diff( array_keys( $items ), $seats ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Names of the seat of an order line.
	 *
	 * @param \WC_Order_Item_Product $item Line.
	 * @return array{section:string,row:string,seat:string}
	 */
	private static function names( $item ) {
		return array_map(
			static function ( $title ) use ( $item ) {
				return (string) $item->get_meta( $title );
			},
			self::columns()
		);
	}

	/**
	 * Plans the cancellation of an order that stays unpaid.
	 *
	 * @param \WC_Order $order Order.
	 */
	private static function schedule_cancel( $order ) {
		as_unschedule_all_actions( self::UNPAID_ACTION, array( $order->get_id() ) );
		as_schedule_single_action( time() + Settings::unpaid_minutes() * MINUTE_IN_SECONDS, self::UNPAID_ACTION, array( $order->get_id() ), 'seatmap-pro-seating' );
	}

	/**
	 * Cancels an order that is still unpaid.
	 *
	 * @param int $order_id Order ID.
	 */
	public static function cancel_unpaid( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order || ! $order->has_status( self::UNPAID ) || ! self::sessions( $order ) ) {
			return;
		}
		if ( $order->has_status( 'checkout-draft' ) ) {
			self::release( $order );
			return;
		}
		$order->update_status( 'cancelled', __( 'The order was not paid in time, so its seats returned to sale.', 'seatmap-pro-seating' ) );
	}

	/**
	 * Returns or sells the seats again when the status changes.
	 *
	 * @param int       $order_id Order ID.
	 * @param string    $from     Old status.
	 * @param string    $to       New status.
	 * @param \WC_Order $order    Order.
	 */
	public static function follow_status( $order_id, $from, $to, $order ) {
		if ( in_array( $to, array( 'cancelled', 'refunded' ), true ) ) {
			self::release( $order );
			return;
		}
		// The order comes back after a cancellation, for example because the bank reported the payment late.
		if ( 'cancelled' !== $from || self::sessions( $order ) || ! self::seats( $order ) ) {
			return;
		}
		try {
			self::sell( $order );
			$order->add_order_note( __( 'The seats of this order are booked again.', 'seatmap-pro-seating' ) );
			if ( in_array( $to, self::UNPAID, true ) ) {
				self::schedule_cancel( $order );
			}
		} catch ( \Exception $error ) {
			$note = __( 'Attention: the order is active again, but its seats are not booked. Offer the buyer other seats or a refund.', 'seatmap-pro-seating' ) . ' ' . wp_specialchars_decode( $error->getMessage(), ENT_QUOTES );
			if ( 'on-hold' === $to ) {
				$order->add_order_note( $note );
			} else {
				$order->update_status( 'on-hold', $note );
			}
		}
	}

	/**
	 * Returns the seats of refunded lines to sale. A refund of money without a line keeps the seats.
	 *
	 * @param int $order_id  Order ID.
	 * @param int $refund_id Refund ID.
	 */
	public static function refund( $order_id, $refund_id ) {
		$order  = wc_get_order( $order_id );
		$refund = wc_get_order( $refund_id );
		if ( ! $order instanceof \WC_Order || ! $refund ) {
			return;
		}
		$sessions = self::sessions( $order );
		$changed  = false;
		foreach ( $refund->get_items() as $line ) {
			$item = $order->get_item( (int) $line->get_meta( '_refunded_item_id' ) );
			if ( ! $item || 0.0 === (float) $line->get_quantity() || ! $item->get_meta( self::SEAT ) || $item->get_meta( self::RELEASED ) ) {
				continue;
			}
			$event_id = (string) $item->get_meta( self::EVENT );
			$seat_id  = (int) $item->get_meta( self::SEAT );
			if ( ! in_array( $seat_id, $sessions[ $event_id ]['seats'] ?? array(), true ) ) {
				continue;
			}
			self::release_session( $order_id, $event_id, $sessions[ $event_id ]['session'], $seat_id );
			$sessions[ $event_id ]['seats'] = array_values( array_diff( $sessions[ $event_id ]['seats'], array( $seat_id ) ) );
			if ( ! $sessions[ $event_id ]['seats'] ) {
				unset( $sessions[ $event_id ] );
			}
			$item->update_meta_data( self::RELEASED, 'yes' );
			$item->save_meta_data();
			$changed = true;
		}
		if ( $changed ) {
			$order->update_meta_data( self::SESSIONS, $sessions );
			$order->save_meta_data();
		}
	}

	/**
	 * Returns the seats of an unpaid order that is trashed or deleted. Paid orders keep them, as WooCommerce keeps the stock.
	 *
	 * @param int       $order_id Order ID.
	 * @param \WC_Order $order    Order.
	 */
	public static function forget( $order_id, $order ) {
		if ( $order instanceof \WC_Order && $order->has_status( array_merge( self::UNPAID, array( 'on-hold' ) ) ) ) {
			self::release( $order );
		}
	}

	/**
	 * Returns all seats of an order to sale.
	 *
	 * @param \WC_Order $order Order.
	 */
	private static function release( $order ) {
		$sessions = self::sessions( $order );
		if ( ! $sessions ) {
			return;
		}
		$order->delete_meta_data( self::SESSIONS );
		$order->save_meta_data();
		foreach ( $sessions as $event_id => $sale ) {
			self::release_session( $order->get_id(), $event_id, $sale['session'] );
		}
	}

	/**
	 * Returns one seat or a whole session to sale. If Seatmap Pro does not answer, tries again later.
	 *
	 * @param int    $order_id   Order ID.
	 * @param string $event_id   Event ID.
	 * @param string $session_id Session ID.
	 * @param int    $seat_id    Seat ID, or 0 for the whole session.
	 * @param int    $attempt    Number of the attempt.
	 */
	private static function release_session( $order_id, $event_id, $session_id, $seat_id = 0, $attempt = 1 ) {
		try {
			if ( $seat_id ) {
				Api::release_seats( $event_id, $session_id, array( $seat_id ) );
			} else {
				Api::release( $session_id );
			}
		} catch ( Api_Error $error ) {
			log_error( "Order $order_id: the seats were not returned to sale, attempt $attempt. " . $error->getMessage() );
			if ( $error->repeatable && $attempt < self::MAX_ATTEMPTS ) {
				as_schedule_single_action( time() + 5 * MINUTE_IN_SECONDS * $attempt, self::RELEASE_ACTION, array( $order_id, $event_id, $session_id, $seat_id, $attempt + 1 ), 'seatmap-pro-seating' );
				return;
			}
			$order = wc_get_order( $order_id );
			if ( $order instanceof \WC_Order ) {
				$order->add_order_note( self::by_hand( $order, $event_id, $seat_id ) );
			}
		}
	}

	/**
	 * Note about seats that did not return to sale. It names a refunded seat, because the rest of its order stays sold.
	 *
	 * @param \WC_Order $order    Order.
	 * @param string    $event_id Event ID.
	 * @param int       $seat_id  Seat ID, or 0 for all seats of the order.
	 * @return string
	 */
	private static function by_hand( $order, $event_id, $seat_id ) {
		if ( ! $seat_id ) {
			/* translators: %s: address of the instructions. */
			return sprintf( __( 'Attention: Seatmap Pro did not confirm that the seats of this order returned to sale. <a href="%s">Return them by hand</a>.', 'seatmap-pro-seating' ), self::GUIDE );
		}
		$seat = '';
		foreach ( $order->get_items() as $item ) {
			if ( (int) $item->get_meta( self::SEAT ) === $seat_id && (string) $item->get_meta( self::EVENT ) === $event_id ) {
				$seat = Cart::label( self::names( $item ) );
			}
		}
		/* translators: 1: name of the seat, 2: ID of the seat, 3: address of the instructions. */
		return sprintf( __( 'Attention: Seatmap Pro did not confirm that one refunded seat returned to sale: %1$s (seat ID %2$d). <a href="%3$s">Return only this seat by hand</a>.', 'seatmap-pro-seating' ), esc_html( $seat ), $seat_id, self::GUIDE );
	}

	/**
	 * Tries again to return seats to sale.
	 *
	 * @param int    $order_id   Order ID.
	 * @param string $event_id   Event ID.
	 * @param string $session_id Session ID.
	 * @param int    $seat_id    Seat ID, or 0.
	 * @param int    $attempt    Number of the attempt.
	 */
	public static function retry_release( $order_id, $event_id, $session_id, $seat_id, $attempt ) {
		self::release_session( $order_id, $event_id, $session_id, (int) $seat_id, (int) $attempt );
	}
}
