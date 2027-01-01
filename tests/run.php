<?php
/**
 * Tests of the plugin inside a real WordPress with WooCommerce. No network and no keys are needed.
 *
 * Run: wp-playground-cli php ... tests/run.php (see README.md).
 *
 * @package SeatmapPro\Seating
 */

namespace SeatmapPro\Seating\Tests;

use SeatmapPro\Seating\Cart;
use SeatmapPro\Seating\Holds;
use SeatmapPro\Seating\Orders;
use SeatmapPro\Seating\Product;

$_SERVER += array( 'HTTP_HOST' => 'localhost', 'REQUEST_METHOD' => 'GET', 'REMOTE_ADDR' => '127.0.0.1', 'SERVER_NAME' => 'localhost', 'REQUEST_URI' => '/' );
require getenv( 'WP_ROOT' ) ? getenv( 'WP_ROOT' ) . '/wp-load.php' : '/wordpress/wp-load.php';
require __DIR__ . '/class-fake-api.php';

// Tests send no mail. PHP 7.4 compiled to WebAssembly also crashes while WooCommerce adds styles to a letter.
foreach ( array_keys( $GLOBALS['wp_filter'] ) as $hook ) {
	remove_action( $hook, array( 'WC_Emails', 'send_transactional_email' ), 10 );
	remove_action( $hook, array( 'WC_Emails', 'queue_transactional_email' ), 10 );
}
add_filter( 'pre_wp_mail', '__return_true' );

error_reporting( E_ALL );
$problems = array();
set_error_handler(
	static function ( $level, $text, $file, $line ) use ( &$problems ) {
		if ( false !== strpos( $file, 'seatmap-pro-seating' ) && false === strpos( $file, '/tests/' ) ) {
			$problems[] = "$text in $file:$line";
		}
		return true;
	}
);

/** Stops the script where WordPress would end the request. */
class Stop extends \Exception {}

/** Everything that a test needs. */
class Shop {

	/** @var Fake_Api */
	public $api;

	/** Starts a new buyer with an empty cart. */
	public function __construct() {
		remove_all_filters( 'pre_http_request' );
		$this->api = new Fake_Api();
		update_option( 'woocommerce_seatmap_pro_settings', array( 'token' => Fake_Api::TOKEN, 'public_key' => 'public', 'max_seats' => '5', 'unpaid_minutes' => '60' ) );
		update_option( 'woocommerce_bacs_settings', array( 'enabled' => 'yes' ) );
		update_option( 'woocommerce_cod_settings', array( 'enabled' => 'yes' ) );
		wp_set_current_user( 0 );
		wc_load_cart();
		$this->new_buyer();
	}

	/** Forgets the buyer but not the seats. */
	public function new_buyer() {
		WC()->session->set( Holds::KEY, null );
		WC()->session->set( Orders::LAST_ORDER, null );
		WC()->session->set( 'order_awaiting_payment', null );
		WC()->session->set( 'store_api_draft_order', null );
		WC()->cart->empty_cart();
		wc_clear_notices();
	}

	/** Creates a product with a seating plan through the same code as the admin page. */
	public function product( $event = Fake_Api::EVENT, array $prices = array( 1 => '25', 2 => '40.5' ) ) {
		$product = new \WC_Product_Simple();
		$product->set_name( 'Concert' );
		$product->set_status( 'publish' );
		$product->set_virtual( true );
		$product->save();
		foreach ( array( array(), $prices ) as $posted ) {
			$this->save( $product, array( 'seatmap_pro_event_id' => $event, 'seatmap_pro_price' => $posted ) );
			$product->save();
		}
		return $product;
	}

	/** Saves the tab of the plugin like the product page in the admin area. */
	public function save( $product, array $fields, $user = 1 ) {
		wp_set_current_user( $user );
		$_POST = $fields + array( 'woocommerce_meta_nonce' => wp_create_nonce( 'woocommerce_save_data' ) );
		Product::save( $product );
		$_POST = array();
		wp_set_current_user( 0 );
	}

	/** Sends the chosen seats like the button under the map. */
	public function add( $product, array $seats, array $extra = array() ) {
		$list = array();
		foreach ( $seats as $id ) {
			$list[] = array( 'id' => $id, 'section' => $id < 200 ? 10 : 20 ) + $extra;
		}
		return $this->post( $product, wp_json_encode( $list ) );
	}

	/** Sends any text as the list of seats. */
	public function post( $product, $seats, $nonce = null ) {
		$nonce = $nonce ?? $this->nonce();
		return $this->ajax( array( Cart::class, 'add_seats' ), array( 'product_id' => $product->get_id(), 'seats' => $seats, 'nonce' => $nonce ) );
	}

	/** Asks for a nonce like the button under the map. */
	public function nonce() {
		return $this->ajax( array( Cart::class, 'send_nonce' ) )['data']['nonce'];
	}

	/** Sends a request and returns the answer. */
	private function ajax( callable $handler, array $fields = array() ) {
		$_POST    = wp_slash( $fields );
		$_REQUEST = $_POST;
		$ajax     = static function () {
			return static function () {
				throw new Stop();
			};
		};
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', $ajax );
		ob_start();
		try {
			$handler();
		} catch ( Stop $stop ) {
			unset( $stop );
		} finally {
			$answer = ob_get_clean();
			remove_filter( 'wp_doing_ajax', '__return_true' );
			remove_filter( 'wp_die_ajax_handler', $ajax );
			$_POST    = array();
			$_REQUEST = array();
		}
		return json_decode( $answer, true );
	}

	/** Seats in the cart. */
	public function in_cart( $event = Fake_Api::EVENT ) {
		$seats = array_keys( Cart::seats( $event ) );
		sort( $seats );
		return $seats;
	}

	/** Opens the cart page. */
	public function check_cart() {
		wc_clear_notices();
		do_action( 'woocommerce_check_cart_items' );
		return wp_list_pluck( wc_get_notices( 'error' ), 'notice' );
	}

	/** Places an order in the classic checkout. Returns the order or the message for the buyer. */
	public function order() {
		WC()->cart->calculate_totals();
		$result = WC()->checkout()->create_order( array( 'billing_first_name' => 'Ann', 'billing_last_name' => 'Lee', 'billing_email' => 'ann@example.com', 'payment_method' => 'bacs' ) );
		if ( is_wp_error( $result ) ) {
			return $result->get_error_message();
		}
		WC()->session->set( 'order_awaiting_payment', $result );
		return wc_get_order( $result );
	}

	/** Places an order and pays it. */
	public function paid_order( array $seats ) {
		$this->add( $this->product(), $seats );
		$order = $this->order();
		$order->payment_complete();
		return $order;
	}

	/** Refunds the line of one seat. */
	public function refund( $order, $seat ) {
		foreach ( $order->get_items() as $id => $item ) {
			if ( (int) $item->get_meta( Orders::SEAT ) === $seat ) {
				wc_create_refund( array( 'order_id' => $order->get_id(), 'amount' => 25, 'line_items' => array( $id => array( 'qty' => 1, 'refund_total' => 25 ) ) ) );
			}
		}
	}

	/** Attempts to return seats of an order that are planned for later. */
	public function planned( $order ) {
		return array_values(
			array_filter(
				as_get_scheduled_actions( array( 'hook' => Orders::RELEASE_ACTION, 'status' => 'pending', 'per_page' => 50 ) ),
				static function ( $action ) use ( $order ) {
					return $action->get_args()[0] === $order->get_id();
				}
			)
		);
	}

	/** Places an order in the checkout block. */
	public function order_from_block() {
		add_filter( 'woocommerce_store_api_disable_nonce_check', '__return_true' );
		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/checkout' );
		$request->set_header( 'content-type', 'application/json' );
		$address = array( 'first_name' => 'Ann', 'last_name' => 'Lee', 'address_1' => 'Main street 1', 'city' => 'Berlin', 'postcode' => '10115', 'country' => 'DE', 'email' => 'ann@example.com', 'phone' => '1' );
		$request->set_body( wp_json_encode( array( 'billing_address' => $address, 'shipping_address' => array_diff_key( $address, array( 'email' => 1 ) ), 'payment_method' => 'bacs' ) ) );
		return rest_do_request( $request );
	}
}

/** Fails a test. */
function same( $expected, $actual, $what ) {
	if ( $expected !== $actual ) {
		throw new \Exception( "$what: expected " . wp_json_encode( $expected ) . ', got ' . wp_json_encode( $actual ) );
	}
}

/** Fails a test if a text has no such part. */
function has( $part, $text, $what ) {
	if ( false === strpos( is_string( $text ) ? $text : wp_json_encode( $text ), $part ) ) {
		throw new \Exception( "$what: no \"$part\" in " . wp_json_encode( $text ) );
	}
}

$tests = require __DIR__ . '/tests.php';
$only  = $argv[1] ?? '';
$bad   = 0;
$count = 0;
foreach ( $tests as $name => $test ) {
	if ( $only && ! preg_match( "/$only/i", $name ) ) {
		continue;
	}
	++$count;
	$problems = array();
	try {
		$test( new Shop() );
		if ( $problems ) {
			throw new \Exception( implode( '; ', array_unique( $problems ) ) );
		}
		echo "ok   $name\n";
	} catch ( \Throwable $error ) {
		++$bad;
		echo "FAIL $name\n     ", $error->getMessage(), $error instanceof \Error ? ' at ' . basename( $error->getFile() ) . ':' . $error->getLine() : '', "\n";
	}
}
$orders = class_exists( \Automattic\WooCommerce\Utilities\OrderUtil::class ) && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ? 'HPOS' : 'posts';
echo sprintf( "%d tests, %d failed. PHP %s, WordPress %s, WooCommerce %s, orders in %s\n", $count, $bad, PHP_VERSION, get_bloginfo( 'version' ), WC()->version, $orders );
exit( $bad || ! $count ? 1 : 0 );
