<?php
/**
 * Seats in the cart: one line per seat.
 *
 * @package SeatmapPro\Seating
 */

namespace SeatmapPro\Seating;

defined( 'ABSPATH' ) || exit;

/**
 * Adds seats, keeps them held, and sets their price.
 */
class Cart {

	const ACTION       = 'seatmap_pro_add_seats';
	const NONCE_ACTION = 'seatmap_pro_nonce';
	const ITEM         = 'seatmap_pro';

	// WooCommerce ties a nonce to the session of a guest only if its name starts with "woocommerce".
	const NONCE = 'woocommerce-seatmap-pro-add-seats';

	/**
	 * Whether the plugin itself adds or removes lines at the moment.
	 *
	 * @var bool
	 */
	private static $internal = false;

	/**
	 * Adds the hooks.
	 */
	public static function register() {
		add_action( 'wc_ajax_' . self::ACTION, array( __CLASS__, 'add_seats' ) );
		add_action( 'wc_ajax_' . self::NONCE_ACTION, array( __CLASS__, 'send_nonce' ) );
		add_filter( 'woocommerce_add_to_cart_validation', array( __CLASS__, 'require_seat' ), 10, 2 );
		add_filter( 'woocommerce_add_cart_item_data', array( __CLASS__, 'require_seat_data' ), 10, 2 );
		add_action( 'woocommerce_before_calculate_totals', array( __CLASS__, 'set_prices' ), 20 );
		add_filter( 'woocommerce_get_item_data', array( __CLASS__, 'describe' ), 10, 2 );
		add_action( 'woocommerce_remove_cart_item', array( __CLASS__, 'drop_seat' ), 10, 2 );
		add_action( 'woocommerce_cart_emptied', array( __CLASS__, 'drop_all' ) );
		add_action( 'woocommerce_check_cart_items', array( __CLASS__, 'keep_held' ) );
		add_action( 'woocommerce_before_cart', array( __CLASS__, 'show_time' ) );
		add_action( 'woocommerce_before_checkout_form', array( __CLASS__, 'show_time' ) );
	}

	/**
	 * Seats of an event in the cart.
	 *
	 * @param string $event_id Event ID.
	 * @return array<int,string> Cart line key of each seat.
	 */
	public static function seats( $event_id ) {
		return self::by_event()[ $event_id ] ?? array();
	}

	/**
	 * All seats in the cart.
	 *
	 * @return array<string,array<int,string>>
	 */
	private static function by_event() {
		$events = array();
		foreach ( WC()->cart ? WC()->cart->get_cart() : array() as $key => $line ) {
			if ( isset( $line[ self::ITEM ] ) ) {
				$events[ $line[ self::ITEM ]['event'] ][ (int) $line[ self::ITEM ]['seat'] ] = $key;
			}
		}
		return $events;
	}

	/**
	 * Human name of a seat.
	 *
	 * @param array{section:string,row:string,seat:string} $names Names.
	 * @return string
	 */
	public static function label( array $names ) {
		$text = self::label_templates();
		return sprintf( strlen( $names['section'] ) > 3 ? $text['named'] : $text['seat'], $names['section'], $names['row'], $names['seat'] );
	}

	/**
	 * Texts for the name of a seat. A long section name, for example "Stalls Left", needs no word before it.
	 *
	 * @return array{seat:string,named:string}
	 */
	public static function label_templates() {
		return array(
			/* translators: 1: section, 2: row, 3: seat number. */
			'seat'  => __( 'Section %1$s, row %2$s, seat %3$s', 'seatmap-pro-seating' ),
			/* translators: 1: section with a full name, for example "Stalls Left", 2: row, 3: seat number. */
			'named' => __( '%1$s, row %2$s, seat %3$s', 'seatmap-pro-seating' ),
		);
	}

	/**
	 * Gives the buyer a nonce for the button under the map.
	 *
	 * It is not printed on the product page, because that page can come from a cache. A guest gets a session first, so the
	 * nonce belongs to this guest. Other sites cannot read the answer.
	 */
	public static function send_nonce() {
		if ( ! WC()->session->has_session() ) {
			WC()->session->set_customer_session_cookie( true );
		}
		wp_send_json_success( array( 'nonce' => wp_create_nonce( self::NONCE ) ) );
	}

	/**
	 * Handles the button under the map. Any visitor can buy, so there is no capability to check.
	 */
	public static function add_seats() {
		if ( ! check_ajax_referer( self::NONCE, 'nonce', false ) ) {
			self::refuse( __( 'The shop could not confirm your request. Allow cookies for this site and try again.', 'seatmap-pro-seating' ) );
		}
		$product = wc_get_product( isset( $_POST['product_id'] ) ? absint( $_POST['product_id'] ) : 0 );
		$posted  = isset( $_POST['seats'] ) ? json_decode( sanitize_text_field( wp_unslash( $_POST['seats'] ) ), true ) : null;
		$event_id = Product::event_id( $product );
		if ( '' === $event_id || ! is_array( $posted ) || ! $posted || ! $product->is_purchasable() || ! $product->is_in_stock() || 'publish' !== $product->get_status() ) {
			self::refuse( __( 'Tickets are not on sale.', 'seatmap-pro-seating' ) );
		}
		$wanted = array();
		foreach ( $posted as $seat ) {
			if ( is_array( $seat ) && ! empty( $seat['id'] ) && ! empty( $seat['section'] ) ) {
				$wanted[ absint( $seat['id'] ) ] = absint( $seat['section'] );
			}
		}
		if ( self::seats( $event_id ) ) {
			self::keep_held();
		}
		$in_cart = self::seats( $event_id );
		$wanted  = array_diff_key( $wanted, $in_cart );
		if ( count( $wanted ) + count( $in_cart ) > Settings::max_seats() ) {
			/* translators: %s: number of seats. */
			self::refuse( sprintf( __( 'You can choose up to %s seats.', 'seatmap-pro-seating' ), Settings::max_seats() ) );
		}
		if ( ! $wanted ) {
			wp_send_json_success( array( 'cartUrl' => wc_get_cart_url() ) );
		}

		$names = array();
		$held  = false;
		try {
			foreach ( $wanted as $seat_id => $section_id ) {
				$section = Api::seat_names( $event_id, $section_id );
				if ( ! isset( $section[ $seat_id ] ) ) {
					self::refuse( __( 'This seat is not on sale.', 'seatmap-pro-seating' ), array( $seat_id ) );
				}
				$names[ $seat_id ] = $section[ $seat_id ];
			}
			$to_hold = array_diff( array_keys( $in_cart ), Orders::seats_of_open_order( $event_id ) );
			$groups  = Holds::hold( $event_id, array_merge( $to_hold, array_keys( $wanted ) ) );
			$held    = true;
		} catch ( Api_Error $error ) {
			$taken = array_values( array_intersect( $error->seats, array_keys( $wanted ) ) );
			if ( $taken ) {
				self::refuse( self::taken_message( array_intersect_key( $names, array_flip( $taken ) ) ), $taken );
			}
			log_error( $error->getMessage() );
			self::refuse( __( 'The seats were not added to the cart. Try again.', 'seatmap-pro-seating' ) );
		}

		$prices  = Product::prices( $product );
		$no_sale = array();
		foreach ( array_keys( $wanted ) as $seat_id ) {
			if ( ! isset( $groups[ $seat_id ], $prices[ $groups[ $seat_id ] ] ) ) {
				$no_sale[] = $seat_id;
			}
		}
		if ( $held && $no_sale ) {
			Holds::drop( $event_id, array_keys( $wanted ) );
			self::refuse( __( 'This seat is not on sale.', 'seatmap-pro-seating' ), $no_sale );
		}

		foreach ( array_keys( $wanted ) as $seat_id ) {
			self::$internal = true;
			$added          = WC()->cart->add_to_cart(
				$product->get_id(),
				1,
				0,
				array(),
				array(
					self::ITEM => array(
						'event' => $event_id,
						'seat'  => $seat_id,
						'group' => $groups[ $seat_id ],
						'names' => $names[ $seat_id ],
					),
				)
			);
			self::$internal = false;
			if ( ! $added ) {
				Holds::drop( $event_id, array_diff( array_keys( $wanted ), array_keys( self::seats( $event_id ) ) ) );
				self::refuse( __( 'The seats were not added to the cart. Try again.', 'seatmap-pro-seating' ) );
			}
		}
		wp_send_json_success( array( 'cartUrl' => wc_get_cart_url() ) );
	}

	/**
	 * Ends the request with a message.
	 *
	 * @param string $message Message for the buyer.
	 * @param int[]  $taken   Seats to remove from the map.
	 */
	private static function refuse( $message, array $taken = array() ) {
		wp_send_json_error(
			array(
				'message' => $message,
				'taken'   => $taken,
			)
		);
	}

	/**
	 * Message about seats that another buyer took.
	 *
	 * @param array $names Names of the seats.
	 * @return string
	 */
	public static function taken_message( array $names ) {
		/* translators: %s: list of seats. */
		return sprintf( __( 'Another buyer has taken these seats: %s. Choose other seats.', 'seatmap-pro-seating' ), implode( '; ', array_map( array( __CLASS__, 'label' ), $names ) ) );
	}

	/**
	 * Refuses a product with a seating plan that is added without a seat, for example with ?add-to-cart= or "Order again".
	 *
	 * @param bool $valid      Value.
	 * @param int  $product_id Product ID.
	 * @return bool
	 */
	public static function require_seat( $valid, $product_id ) {
		if ( self::$internal || '' === Product::event_id( wc_get_product( $product_id ) ) ) {
			return $valid;
		}
		wc_add_notice( __( 'Choose seats on the map.', 'seatmap-pro-seating' ), 'error' );
		return false;
	}

	/**
	 * Does the same for code that adds to the cart directly.
	 *
	 * @param array $data       Line data.
	 * @param int   $product_id Product ID.
	 * @return array
	 * @throws \Exception If no seat is chosen. WooCommerce shows the message.
	 */
	public static function require_seat_data( $data, $product_id ) {
		if ( ! self::$internal && '' !== Product::event_id( wc_get_product( $product_id ) ) ) {
			throw new \Exception( esc_html__( 'Choose seats on the map.', 'seatmap-pro-seating' ) );
		}
		return $data;
	}

	/**
	 * Sets the price of each seat by its price group.
	 *
	 * @param \WC_Cart $cart Cart.
	 */
	public static function set_prices( $cart ) {
		foreach ( $cart->get_cart() as $line ) {
			if ( isset( $line[ self::ITEM ] ) ) {
				$prices = Product::prices( wc_get_product( $line['product_id'] ) );
				$group  = $line[ self::ITEM ]['group'];
				if ( isset( $prices[ $group ] ) ) {
					$line['data']->set_price( $prices[ $group ]['price'] );
				}
			}
		}
	}

	/**
	 * Shows the seat in the cart and at checkout.
	 *
	 * @param array $data Lines to show.
	 * @param array $line Cart line.
	 * @return array
	 */
	public static function describe( $data, $line ) {
		if ( isset( $line[ self::ITEM ] ) ) {
			foreach ( Orders::columns() as $name => $title ) {
				$data[] = array(
					'key'   => $title,
					'value' => $line[ self::ITEM ]['names'][ $name ],
				);
			}
		}
		return $data;
	}

	/**
	 * Returns a removed seat to sale.
	 *
	 * @param string   $key  Cart line key.
	 * @param \WC_Cart $cart Cart.
	 */
	public static function drop_seat( $key, $cart ) {
		$seat = $cart->cart_contents[ $key ][ self::ITEM ] ?? null;
		if ( $seat && ! self::$internal ) {
			Holds::drop( $seat['event'], array( (int) $seat['seat'] ) );
		}
	}

	/**
	 * Returns the seats of an emptied cart to sale. The seats of a placed order are not among them.
	 */
	public static function drop_all() {
		if ( WC()->session ) {
			Holds::drop_all();
		}
	}

	/**
	 * Holds the seats again if the time ran out, and removes the seats that somebody took.
	 */
	public static function keep_held() {
		foreach ( self::by_event() as $event_id => $lines ) {
			$lines    = array_diff_key( $lines, array_flip( Orders::seats_of_open_order( $event_id ) ) );
			$seat_ids = array_keys( $lines );
			if ( ! $seat_ids || Holds::covers( $event_id, $seat_ids ) ) {
				continue;
			}
			try {
				Holds::hold( $event_id, $seat_ids );
			} catch ( Api_Error $error ) {
				$taken = array_intersect_key( $lines, array_flip( $error->seats ) );
				if ( ! $taken ) {
					// The seats are checked again when the order is placed.
					log_error( $error->getMessage() );
					continue;
				}
				self::remove_taken( $taken );
				$rest = array_keys( array_diff_key( $lines, $taken ) );
				if ( $rest ) {
					try {
						Holds::hold( $event_id, $rest );
					} catch ( Api_Error $second ) {
						log_error( $second->getMessage() );
					}
				}
			}
		}
	}

	/**
	 * Removes the seats that somebody took and tells the buyer.
	 *
	 * @param array<int,string> $lines Cart line key of each seat.
	 */
	private static function remove_taken( array $lines ) {
		$names          = array();
		self::$internal = true;
		foreach ( $lines as $key ) {
			$names[] = WC()->cart->cart_contents[ $key ][ self::ITEM ]['names'];
			WC()->cart->remove_cart_item( $key );
		}
		self::$internal = false;
		wc_add_notice( self::taken_message( $names ), 'error' );
	}

	/**
	 * Tells the buyer how long the seats are held.
	 */
	public static function show_time() {
		$until = Holds::until();
		if ( $until > time() && self::by_event() ) {
			/* translators: %s: time of day. */
			wc_print_notice( esc_html( sprintf( __( 'Your seats are held until %s.', 'seatmap-pro-seating' ), wp_date( get_option( 'time_format' ), $until ) ) ), 'notice' );
		}
	}
}
