<?php
/**
 * Connects a simple product with a Seatmap Pro event and shows the map on its page.
 *
 * @package SeatmapPro\Seating
 */

namespace SeatmapPro\Seating;

defined( 'ABSPATH' ) || exit;

/**
 * Product settings and the product page.
 */
class Product {

	const EVENT  = '_seatmap_pro_event_id';
	const PRICES = '_seatmap_pro_prices';

	/**
	 * Adds the hooks.
	 */
	public static function register() {
		add_filter( 'woocommerce_product_data_tabs', array( __CLASS__, 'add_tab' ) );
		add_action( 'woocommerce_product_data_panels', array( __CLASS__, 'render_panel' ) );
		add_action( 'woocommerce_admin_process_product_object', array( __CLASS__, 'save' ) );

		add_filter( 'woocommerce_is_sold_individually', array( __CLASS__, 'one_line_per_seat' ), 10, 2 );
		add_filter( 'woocommerce_product_has_options', array( __CLASS__, 'has_options' ), 10, 2 );
		add_filter( 'woocommerce_product_supports', array( __CLASS__, 'no_ajax_add' ), 10, 3 );
		add_filter( 'woocommerce_product_add_to_cart_url', array( __CLASS__, 'link' ), 10, 2 );
		add_filter( 'woocommerce_product_add_to_cart_text', array( __CLASS__, 'button_text' ), 10, 2 );
		add_filter( 'woocommerce_get_price_html', array( __CLASS__, 'price_html' ), 10, 2 );
		add_action( 'woocommerce_simple_add_to_cart', array( __CLASS__, 'render_map' ), 1 );
	}

	/**
	 * Event of a product, or an empty string if it is an ordinary product.
	 *
	 * @param \WC_Product|false|null $product Product.
	 * @return string
	 */
	public static function event_id( $product ) {
		return $product instanceof \WC_Product && $product->is_type( 'simple' ) ? (string) $product->get_meta( self::EVENT ) : '';
	}

	/**
	 * Price groups that are on sale.
	 *
	 * @param \WC_Product $product Product.
	 * @return array<int,array{name:string,price:string}>
	 */
	public static function prices( $product ) {
		$prices = $product->get_meta( self::PRICES );
		return array_filter(
			is_array( $prices ) ? $prices : array(),
			static function ( $price ) {
				return '' !== $price['price'];
			}
		);
	}

	/**
	 * Adds the tab.
	 *
	 * @param array $tabs Tabs.
	 * @return array
	 */
	public static function add_tab( $tabs ) {
		$tabs['seatmap_pro'] = array(
			'label'    => __( 'Seating plan', 'seatmap-pro-seating' ),
			'target'   => 'seatmap_pro_data',
			'class'    => array( 'show_if_simple' ),
			'priority' => 15,
		);
		return $tabs;
	}

	/**
	 * Prints the tab.
	 */
	public static function render_panel() {
		global $product_object;
		$event_id = self::event_id( $product_object );
		$prices   = $product_object->get_meta( self::PRICES );
		echo '<div id="seatmap_pro_data" class="panel woocommerce_options_panel hidden"><div class="options_group">';
		if ( ! Settings::is_ready() ) {
			echo '<p>' . esc_html__( 'First enter the keys in WooCommerce > Settings > Integrations > Seatmap Pro.', 'seatmap-pro-seating' ) . '</p>';
		}
		woocommerce_wp_text_input(
			array(
				'id'          => 'seatmap_pro_event_id',
				'label'       => __( 'Seatmap Pro event ID', 'seatmap-pro-seating' ),
				'value'       => $event_id,
				'desc_tip'    => true,
				'description' => __( 'The last part of the event address in the Seatmap Pro editor. Save the product to load the price groups.', 'seatmap-pro-seating' ),
			)
		);
		echo '</div>';
		if ( $event_id && is_array( $prices ) && $prices ) {
			echo '<div class="options_group"><p>' . esc_html__( 'Set a price for each group. A group without a price is not on sale.', 'seatmap-pro-seating' ) . '</p>';
			foreach ( $prices as $id => $price ) {
				woocommerce_wp_text_input(
					array(
						'id'        => 'seatmap_pro_price_' . (int) $id,
						'name'      => 'seatmap_pro_price[' . (int) $id . ']',
						'label'     => $price['name'] . ' (' . get_woocommerce_currency_symbol() . ')',
						'value'     => $price['price'],
						'data_type' => 'price',
					)
				);
			}
			echo '</div>';
		}
		echo '</div>';
	}

	/**
	 * Saves the tab and loads the price groups of the event.
	 *
	 * @param \WC_Product $product Product.
	 */
	public static function save( $product ) {
		// The same checks as in WooCommerce, so this method is safe wherever it is called from.
		$nonce = isset( $_POST['woocommerce_meta_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['woocommerce_meta_nonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'woocommerce_save_data' ) || ! current_user_can( 'edit_post', $product->get_id() ) ) {
			return;
		}
		if ( ! isset( $_POST['seatmap_pro_event_id'] ) ) {
			return;
		}
		$event_id = strtolower( sanitize_text_field( wp_unslash( $_POST['seatmap_pro_event_id'] ) ) );
		$posted   = isset( $_POST['seatmap_pro_price'] ) ? array_map( 'wc_format_decimal', array_map( 'sanitize_text_field', wp_unslash( (array) $_POST['seatmap_pro_price'] ) ) ) : array();
		if ( '' === $event_id || ! $product->is_type( 'simple' ) ) {
			$product->delete_meta_data( self::EVENT );
			$product->delete_meta_data( self::PRICES );
			return;
		}
		if ( ! wp_is_uuid( $event_id ) ) {
			\WC_Admin_Meta_Boxes::add_error( __( 'The Seatmap Pro event ID is not valid. Copy the last part of the event address in the editor.', 'seatmap-pro-seating' ) );
			return;
		}
		$is_new = $event_id !== $product->get_meta( self::EVENT );
		$saved  = $is_new ? array() : (array) $product->get_meta( self::PRICES );
		try {
			$groups = Api::prices( $event_id );
		} catch ( Api_Error $error ) {
			log_error( $error->getMessage() );
			\WC_Admin_Meta_Boxes::add_error( __( 'Seatmap Pro did not return the price groups of the event. Check the event ID and the keys. The details are in WooCommerce > Status > Logs.', 'seatmap-pro-seating' ) );
			if ( $is_new ) {
				return;
			}
			$groups = $saved;
		}
		$prices = array();
		foreach ( $groups as $id => $group ) {
			$price = $posted[ $id ] ?? $saved[ $id ]['price'] ?? $group['amount'] ?? '';
			if ( $is_new ) {
				$price = $group['amount'] ?? '';
			}
			$prices[ (int) $id ] = array(
				'name'  => $group['name'],
				'price' => (string) $price,
			);
		}
		$product->update_meta_data( self::EVENT, $event_id );
		$product->update_meta_data( self::PRICES, $prices );
		// WooCommerce sells and sorts a product by its own price, so use the lowest one.
		$on_sale = array_filter( array_column( $prices, 'price' ), 'strlen' );
		$product->set_sale_price( '' );
		$product->set_regular_price( $on_sale ? min( $on_sale ) : '' );
	}

	/**
	 * Keeps the quantity of each line at one.
	 *
	 * @param bool        $value   Value.
	 * @param \WC_Product $product Product.
	 * @return bool
	 */
	public static function one_line_per_seat( $value, $product ) {
		return $value || '' !== self::event_id( $product );
	}

	/**
	 * Sends the buyer from the catalog to the product page.
	 *
	 * @param bool        $value   Value.
	 * @param \WC_Product $product Product.
	 * @return bool
	 */
	public static function has_options( $value, $product ) {
		return $value || '' !== self::event_id( $product );
	}

	/**
	 * Turns off adding from the catalog without a seat.
	 *
	 * @param bool        $value   Value.
	 * @param string      $feature Feature.
	 * @param \WC_Product $product Product.
	 * @return bool
	 */
	public static function no_ajax_add( $value, $feature, $product ) {
		return 'ajax_add_to_cart' === $feature && '' !== self::event_id( $product ) ? false : $value;
	}

	/**
	 * Address of the catalog button.
	 *
	 * @param string      $url     Address.
	 * @param \WC_Product $product Product.
	 * @return string
	 */
	public static function link( $url, $product ) {
		return '' !== self::event_id( $product ) ? $product->get_permalink() : $url;
	}

	/**
	 * Text of the catalog button.
	 *
	 * @param string      $text    Text.
	 * @param \WC_Product $product Product.
	 * @return string
	 */
	public static function button_text( $text, $product ) {
		return '' !== self::event_id( $product ) && $product->is_purchasable() ? __( 'Choose seats', 'seatmap-pro-seating' ) : $text;
	}

	/**
	 * Shows the range of prices.
	 *
	 * @param string      $html    Price.
	 * @param \WC_Product $product Product.
	 * @return string
	 */
	public static function price_html( $html, $product ) {
		if ( '' === self::event_id( $product ) ) {
			return $html;
		}
		$prices = array_map(
			static function ( $price ) use ( $product ) {
				return (float) wc_get_price_to_display( $product, array( 'price' => (float) $price['price'] ) );
			},
			self::prices( $product )
		);
		if ( ! $prices || min( $prices ) === max( $prices ) ) {
			return $html;
		}
		return wc_format_price_range( min( $prices ), max( $prices ) ) . $product->get_price_suffix();
	}

	/**
	 * Prints the map in place of the ordinary button.
	 */
	public static function render_map() {
		global $product;
		$event_id = self::event_id( $product );
		if ( '' === $event_id ) {
			return;
		}
		remove_action( 'woocommerce_simple_add_to_cart', 'woocommerce_simple_add_to_cart', 30 );
		if ( ! Settings::is_ready() || ! $product->is_purchasable() || ! $product->is_in_stock() ) {
			echo '<p class="stock out-of-stock">' . esc_html__( 'Tickets are not on sale.', 'seatmap-pro-seating' ) . '</p>';
			return;
		}
		$prices = array();
		foreach ( self::prices( $product ) as $id => $price ) {
			$prices[ $id ] = array(
				'name'  => $price['name'],
				'price' => (float) wc_get_price_to_display( $product, array( 'price' => (float) $price['price'] ) ),
			);
		}
		$service = defined( 'SEATMAP_PRO_PUBLIC_API_URL' ) ? untrailingslashit( SEATMAP_PRO_PUBLIC_API_URL ) : Api::url();
		$config  = array(
			'productId' => $product->get_id(),
			'eventId'   => $event_id,
			'publicKey' => Settings::public_key(),
			'apiUrl'    => $service . '/api/public/v1.0/',
			'addUrl'    => \WC_AJAX::get_endpoint( Cart::ACTION ),
			'nonceUrl'  => \WC_AJAX::get_endpoint( Cart::NONCE_ACTION ),
			'maxSeats'  => max( 0, Settings::max_seats() - count( Cart::seats( $event_id ) ) ),
			'inCart'    => array_keys( Cart::seats( $event_id ) ),
			'prices'    => $prices,
			'currency'  => array(
				'code'     => get_woocommerce_currency(),
				'decimals' => wc_get_price_decimals(),
			),
			'text'      => Cart::label_templates() + array(
				/* translators: %s: total price. */
				'total'   => __( 'Total: %s', 'seatmap-pro-seating' ),
				'empty'   => __( 'Choose seats on the map.', 'seatmap-pro-seating' ),
				/* translators: %s: number of seats. */
				'limit'   => __( 'You can choose up to %s seats.', 'seatmap-pro-seating' ),
				'notSold' => __( 'This seat is not on sale.', 'seatmap-pro-seating' ),
				'failed'  => __( 'The seating plan did not load. Reload the page to try again.', 'seatmap-pro-seating' ),
				'error'   => __( 'The seats were not added to the cart. Try again.', 'seatmap-pro-seating' ),
			),
		);
		// The map program is a part of the Seatmap Pro service, so it comes from the same server as the map.
		wp_enqueue_script( 'seatmap-pro-map', $service . '/static/seatmap-booking-renderer.js', array(), VERSION, true );
		wp_enqueue_script_module( 'seatmap-pro-seating', plugins_url( 'assets/seat-picker.js', PLUGIN_FILE ), array(), VERSION );
		wp_enqueue_style( 'seatmap-pro-seating', plugins_url( 'assets/seat-picker.css', PLUGIN_FILE ), array(), VERSION );
		?>
		<div class="smpro-picker" data-smpro="<?php echo esc_attr( wp_json_encode( $config ) ); ?>">
			<div class="smpro-map" role="application" aria-label="<?php esc_attr_e( 'Seating plan', 'seatmap-pro-seating' ); ?>"></div>
			<p class="smpro-message" role="alert"></p>
			<ul class="smpro-seats" aria-live="polite"></ul>
			<p class="smpro-total"><?php esc_html_e( 'Choose seats on the map.', 'seatmap-pro-seating' ); ?></p>
			<button type="button" class="smpro-add button alt wp-element-button" disabled><?php echo esc_html( $product->single_add_to_cart_text() ); ?></button>
		</div>
		<?php
	}
}
