<?php
/**
 * List of tests: name => function.
 *
 * @package SeatmapPro\Seating
 */

namespace SeatmapPro\Seating\Tests;

use SeatmapPro\Seating\Cart;
use SeatmapPro\Seating\Holds;
use SeatmapPro\Seating\Orders;
use SeatmapPro\Seating\Product;

return array(

	'product: price groups load and the lowest price is the product price' => static function ( Shop $shop ) {
		$product = $shop->product();
		same( array( 1, 2 ), array_keys( Product::prices( $product ) ), 'groups on sale' );
		same( 25.0, (float) wc_get_product( $product->get_id() )->get_price(), 'price' );
		same( true, $product->is_sold_individually(), 'one per line' );
		has( '40', $product->get_price_html(), 'price range' );
	},

	'product: a wrong event ID keeps the saved event' => static function ( Shop $shop ) {
		$product = $shop->product();
		require_once WC_ABSPATH . 'includes/admin/class-wc-admin-meta-boxes.php';
		$shop->save( $product, array( 'seatmap_pro_event_id' => 'https://evil.example/' ) );
		same( Fake_Api::EVENT, Product::event_id( $product ), 'event' );
	},

	'product: no answer of the service keeps the prices' => static function ( Shop $shop ) {
		$product         = $shop->product();
		$shop->api->down = array( 'prices' );
		require_once WC_ABSPATH . 'includes/admin/class-wc-admin-meta-boxes.php';
		$shop->save( $product, array( 'seatmap_pro_event_id' => Fake_Api::EVENT, 'seatmap_pro_price' => array( 1 => '30' ) ) );
		same( '30', Product::prices( $product )[1]['price'], 'new price' );
		same( '40.5', Product::prices( $product )[2]['price'], 'old price' );
	},

	'product: nothing is saved without the nonce of the form or the right to edit' => static function ( Shop $shop ) {
		$product = $shop->product();
		$change  = array( 'seatmap_pro_event_id' => Fake_Api::EVENT, 'seatmap_pro_price' => array( 1 => '1' ) );
		$shop->save( $product, $change + array( 'woocommerce_meta_nonce' => 'wrong' ) );
		same( '25', Product::prices( $product )[1]['price'], 'price after a wrong nonce' );
		$shop->save( $product, $change, 0 );
		same( '25', Product::prices( $product )[1]['price'], 'price after a request of a guest' );
		$shop->save( $product, $change );
		same( '1', Product::prices( $product )[1]['price'], 'price after a right request' );
	},

	'page: the map gets the public key only' => static function ( Shop $shop ) {
		$GLOBALS['product'] = $shop->product();
		ob_start();
		Product::render_map();
		$html = ob_get_clean();
		has( 'smpro-map', $html, 'map' );
		same( false, strpos( $html, 'secret' ), 'secret key in the page' );
		same( 'https://booking.seatmap.pro/static/seatmap-booking-renderer.js', wp_scripts()->registered['seatmap-pro-map']->src, 'map program' );
	},

	'cart: seats are held and each has its price' => static function ( Shop $shop ) {
		$answer = $shop->add( $shop->product(), array( 101, 201 ) );
		same( true, $answer['success'], 'answer' );
		same( array( 101, 201 ), $shop->in_cart(), 'cart' );
		same( 'open', $shop->api->state( 101 ), 'seat' );
		WC()->cart->calculate_totals();
		same( 65.5, (float) WC()->cart->get_total( 'edit' ), 'total' );
	},

	'cart: a request without the nonce of this buyer changes nothing' => static function ( Shop $shop ) {
		$product = $shop->product();
		$seats   = '[{"id":101,"section":10}]';
		$other   = static function () {
			return 't_another_buyer';
		};
		add_filter( 'nonce_user_logged_out', $other, 99 );
		$foreign = $shop->nonce();
		remove_filter( 'nonce_user_logged_out', $other, 99 );
		foreach ( array( '', 'wrong', $foreign ) as $nonce ) {
			$answer = $shop->post( $product, $seats, $nonce );
			same( false, $answer['success'], "answer to the nonce '$nonce'" );
			has( 'could not confirm your request', $answer['data']['message'], 'message' );
		}
		same( array(), $shop->in_cart(), 'cart' );
		same( 'free', $shop->api->state( 101 ), 'seat' );
		same( true, $shop->post( $product, $seats )['success'], 'answer to the right nonce' );
	},

	'cart: the nonce of a guest belongs to a session' => static function ( Shop $shop ) {
		$nonce = $shop->nonce();
		same( true, WC()->session->has_session(), 'session' );
		add_filter( 'nonce_user_logged_out', '__return_zero', 99 );
		$shared = wp_create_nonce( Cart::NONCE );
		remove_filter( 'nonce_user_logged_out', '__return_zero', 99 );
		same( false, $nonce === $shared, 'same nonce for all guests' );
	},

	'page: the nonce is not printed, because the page can come from a cache' => static function ( Shop $shop ) {
		$GLOBALS['product'] = $shop->product();
		ob_start();
		Product::render_map();
		$html = ob_get_clean();
		has( Cart::NONCE_ACTION, $html, 'address of the nonce' );
		same( false, strpos( $html, $shop->nonce() ), 'nonce in the page' );
	},

	'cart: the price comes from the server, not from the browser' => static function ( Shop $shop ) {
		$shop->add( $shop->product(), array( 201 ), array( 'price' => 0.01, 'group' => 1, 'priceId' => 1 ) );
		WC()->cart->calculate_totals();
		same( 40.5, (float) WC()->cart->get_total( 'edit' ), 'total' );
	},

	'cart: a taken seat is refused and named' => static function ( Shop $shop ) {
		$shop->api->take_by_other( array( 102 ) );
		$answer = $shop->add( $shop->product(), array( 101, 102 ) );
		same( false, $answer['success'], 'answer' );
		same( array( 102 ), $answer['data']['taken'], 'taken' );
		has( 'row A, seat 2', $answer['data']['message'], 'message' );
		same( array(), $shop->in_cart(), 'cart' );
		same( 'free', $shop->api->state( 101 ), 'other seat' );
	},

	'cart: a seat without a price is refused and not kept' => static function ( Shop $shop ) {
		$answer = $shop->add( $shop->product(), array( 206 ) );
		same( false, $answer['success'], 'answer' );
		same( 'free', $shop->api->state( 206 ), 'seat' );
		$answer = $shop->add( $shop->product( Fake_Api::EVENT, array( 1 => '25', 2 => '' ) ), array( 201 ) );
		same( false, $answer['success'], 'group without a price' );
		same( 'free', $shop->api->state( 201 ), 'seat of the group' );
	},

	'cart: a seat of another section is refused' => static function ( Shop $shop ) {
		$answer = $shop->add( $shop->product(), array( 999 ) );
		same( false, $answer['success'], 'answer' );
		same( array(), $shop->api->sessions, 'sessions' );
	},

	'cart: the seat limit counts the seats in the cart' => static function ( Shop $shop ) {
		$product = $shop->product();
		same( true, $shop->add( $product, array( 101, 102, 103 ) )['success'], 'first' );
		same( false, $shop->add( $product, array( 104, 105, 106 ) )['success'], 'over the limit' );
		same( true, $shop->add( $product, array( 104, 105 ) )['success'], 'up to the limit' );
		same( 1, count( $shop->api->sessions ), 'sessions' );
	},

	'cart: the same seat twice makes one line' => static function ( Shop $shop ) {
		$product = $shop->product();
		$shop->add( $product, array( 101 ) );
		same( true, $shop->add( $product, array( 101 ) )['success'], 'answer' );
		same( array( 101 ), $shop->in_cart(), 'cart' );
	},

	'cart: broken requests are refused' => static function ( Shop $shop ) {
		$product = $shop->product();
		foreach ( array( '', 'x', '[]', '[1,2]', '[{"id":-5}]', '{"id":101,"section":10}', '[{"id":101,"section":[10]}]', '[{"id":"101 or 1=1","section":"x"}]' ) as $seats ) {
			same( false, $shop->post( $product, $seats )['success'] && $shop->in_cart(), $seats );
			WC()->cart->empty_cart();
		}
		same( array(), $shop->in_cart(), 'cart' );
		$ordinary = new \WC_Product_Simple();
		$ordinary->set_regular_price( '5' );
		$ordinary->save();
		same( false, $shop->add( $ordinary, array( 101 ) )['success'], 'ordinary product' );
	},

	'cart: a product cannot be added without a seat' => static function ( Shop $shop ) {
		$product = $shop->product();
		same( false, apply_filters( 'woocommerce_add_to_cart_validation', true, $product->get_id(), 1 ), 'link' );
		same( false, WC()->cart->add_to_cart( $product->get_id() ), 'code' );
		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/cart/add-item' );
		add_filter( 'woocommerce_store_api_disable_nonce_check', '__return_true' );
		$request->set_body_params( array( 'id' => $product->get_id(), 'quantity' => 1 ) );
		same( true, rest_do_request( $request )->get_status() >= 400, 'Store API' );
		same( 0, WC()->cart->get_cart_contents_count(), 'cart' );
	},

	'cart: ordinary products work as before' => static function ( Shop $shop ) {
		$ordinary = new \WC_Product_Simple();
		$ordinary->set_regular_price( '5' );
		$ordinary->save();
		same( true, (bool) WC()->cart->add_to_cart( $ordinary->get_id(), 3 ), 'added' );
		$order = $shop->order();
		same( true, $order instanceof \WC_Order, 'order' );
		same( array(), $shop->api->calls, 'calls' );
	},

	'cart: a removed seat returns to sale' => static function ( Shop $shop ) {
		$shop->add( $shop->product(), array( 101, 102 ) );
		WC()->cart->remove_cart_item( Cart::seats( Fake_Api::EVENT )[101] );
		same( 'free', $shop->api->state( 101 ), 'removed' );
		same( 'open', $shop->api->state( 102 ), 'kept' );
	},

	'cart: an undone removal holds the seat again' => static function ( Shop $shop ) {
		$shop->add( $shop->product(), array( 101, 102 ) );
		$key = Cart::seats( Fake_Api::EVENT )[101];
		WC()->cart->remove_cart_item( $key );
		WC()->cart->restore_cart_item( $key );
		same( array(), $shop->check_cart(), 'messages' );
		same( 'open', $shop->api->state( 101 ), 'seat' );
	},

	'cart: an emptied cart returns the seats to sale' => static function ( Shop $shop ) {
		$shop->add( $shop->product(), array( 101 ) );
		WC()->cart->empty_cart();
		same( 'free', $shop->api->state( 101 ), 'seat' );
	},

	'cart: seats are held again after the time runs out' => static function ( Shop $shop ) {
		$shop->add( $shop->product(), array( 101, 102 ) );
		$shop->api->expire();
		$hold = WC()->session->get( Holds::KEY );
		$hold[ Fake_Api::EVENT ]['until'] = time() - 1;
		WC()->session->set( Holds::KEY, $hold );
		same( array(), $shop->check_cart(), 'messages' );
		same( 'open', $shop->api->state( 101 ), 'seat' );
	},

	'cart: a seat taken after the time runs out leaves the cart' => static function ( Shop $shop ) {
		$shop->add( $shop->product(), array( 101, 102 ) );
		$shop->api->expire();
		$shop->api->take_by_other( array( 101 ) );
		$hold = WC()->session->get( Holds::KEY );
		$hold[ Fake_Api::EVENT ]['until'] = time() - 1;
		WC()->session->set( Holds::KEY, $hold );
		has( 'seat 1', $shop->check_cart(), 'message' );
		same( array( 102 ), $shop->in_cart(), 'cart' );
		same( 'open', $shop->api->state( 102 ), 'other seat' );
	},

	'cart: a lost seat does not stop the buyer from adding another' => static function ( Shop $shop ) {
		$product = $shop->product();
		$shop->add( $product, array( 101 ) );
		$shop->api->expire();
		$shop->api->take_by_other( array( 101 ) );
		$hold = WC()->session->get( Holds::KEY );
		$hold[ Fake_Api::EVENT ]['until'] = time() - 1;
		WC()->session->set( Holds::KEY, $hold );
		same( true, $shop->add( $product, array( 102 ) )['success'], 'answer' );
		same( array( 102 ), $shop->in_cart(), 'cart' );
	},

	'cart: an answer that breaks off is not remembered' => static function ( Shop $shop ) {
		$product        = $shop->product();
		$shop->api->cut = '/seats/';
		delete_transient( 'smpro_seats_' . md5( Fake_Api::EVENT . '|10' ) );
		has( 'Try again', $shop->add( $product, array( 101 ) )['data']['message'], 'message' );
		$shop->api->cut = '';
		same( true, $shop->add( $product, array( 101 ) )['success'], 'second attempt' );
	},

	'cart: a long section name stands alone' => static function () {
		same( 'Stalls, row A, seat 1', Cart::label( array( 'section' => 'Stalls', 'row' => 'A', 'seat' => '1' ) ), 'long' );
		same( 'Section B, row A, seat 1', Cart::label( array( 'section' => 'B', 'row' => 'A', 'seat' => '1' ) ), 'short' );
	},

	'cart: no answer of the service adds nothing' => static function ( Shop $shop ) {
		$product         = $shop->product();
		$shop->api->down = array( '/lock' );
		same( false, $shop->add( $product, array( 101 ) )['success'], 'answer' );
		same( array(), $shop->in_cart(), 'cart' );
	},

	'order: seats are sold before the payment' => static function ( Shop $shop ) {
		$shop->add( $shop->product(), array( 101, 201 ) );
		$order = $shop->order();
		same( 'sold', $shop->api->state( 101 ), 'seat' );
		same( 65.5, (float) $order->get_total(), 'total' );
		$item = array_values( $order->get_items() )[0];
		same( 'Stalls', $item->get_meta( 'Section' ), 'section' );
		same( 1, count( as_get_scheduled_actions( array( 'hook' => Orders::UNPAID_ACTION, 'args' => array( $order->get_id() ), 'status' => 'pending' ), 'ids' ) ), 'planned cancellation' );
		WC()->cart->empty_cart();
		same( 'sold', $shop->api->state( 101 ), 'seat after the cart is emptied' );
	},

	'order: the buyer does not see internal fields' => static function ( Shop $shop ) {
		$shop->add( $shop->product(), array( 101 ) );
		$item = array_values( $shop->order()->get_items() )[0];
		same( array( 'Section', 'Row', 'Seat' ), array_values( wp_list_pluck( $item->get_formatted_meta_data(), 'key' ) ), 'fields' );
	},

	'order: a seat taken at the last moment stops the order' => static function ( Shop $shop ) {
		$shop->add( $shop->product(), array( 101, 102 ) );
		$shop->api->expire();
		$shop->api->take_by_other( array( 101 ) );
		$before = count( wc_get_orders( array( 'limit' => -1, 'status' => 'pending', 'return' => 'ids' ) ) );
		has( 'seat 1', $shop->order(), 'message' );
		same( 'free', $shop->api->state( 102 ), 'other seat' );
		same( $before, count( wc_get_orders( array( 'limit' => -1, 'status' => 'pending', 'return' => 'ids' ) ) ), 'pending orders without seats' );
	},

	'order: no answer to the sale stops the order and frees the seats' => static function ( Shop $shop ) {
		$shop->add( $shop->product(), array( 101 ) );
		$shop->api->down = array( '/confirm' );
		has( 'not charged', $shop->order(), 'message' );
		same( 'free', $shop->api->state( 101 ), 'seat' );
		$shop->api->down = array();
		same( true, $shop->order() instanceof \WC_Order, 'second attempt' );
		same( 'sold', $shop->api->state( 101 ), 'seat after the second attempt' );
	},

	'order: a changed price group stops the order' => static function ( Shop $shop ) {
		$shop->add( $shop->product(), array( 101 ) );
		$shop->api->groups[101] = 2;
		same( true, is_string( $shop->order() ), 'message' );
		same( 'free', $shop->api->state( 101 ), 'seat' );
	},

	'order: the second event fails, so the first one is released' => static function ( Shop $shop ) {
		$shop->add( $shop->product(), array( 101 ) );
		$shop->add( $shop->product( Fake_Api::EVENT2 ), array( 102 ) );
		$shop->api->expire();
		$shop->api->take_by_other( array( 102 ), Fake_Api::EVENT2 );
		has( 'seat 2', $shop->order(), 'message' );
		same( 'free', $shop->api->state( 101 ), 'seat of the first event' );
	},

	'order: two events in one order' => static function ( Shop $shop ) {
		$shop->add( $shop->product(), array( 101 ) );
		$shop->add( $shop->product( Fake_Api::EVENT2 ), array( 101 ) );
		$order = $shop->order();
		same( 'sold', $shop->api->state( 101 ), 'first' );
		same( 'sold', $shop->api->state( 101, Fake_Api::EVENT2 ), 'second' );
		$order->update_status( 'cancelled' );
		same( 'free', $shop->api->state( 101 ), 'first after the cancellation' );
		same( 'free', $shop->api->state( 101, Fake_Api::EVENT2 ), 'second after the cancellation' );
	},

	'payment: a retry after a declined card keeps the same sale' => static function ( Shop $shop ) {
		$shop->add( $shop->product(), array( 101 ) );
		$order = $shop->order();
		$order->update_status( 'failed' );
		$owner = $shop->api->owner( 101 );
		same( array(), $shop->check_cart(), 'messages' );
		$again = $shop->order();
		same( $order->get_id(), $again->get_id(), 'order' );
		same( $owner, $shop->api->owner( 101 ), 'session' );
	},

	'payment: a retry for a lost seat cancels the old order and frees the rest' => static function ( Shop $shop ) {
		$shop->add( $shop->product(), array( 101, 102 ) );
		$order = $shop->order();
		$order->update_status( 'failed' );
		$shop->api->sessions[ $shop->api->owner( 101 ) ]['seats'] = array();
		$order->delete_meta_data( Orders::SESSIONS );
		$order->save();
		$shop->api->take_by_other( array( 101 ) );
		has( 'seat 1', $shop->order(), 'message' );
		same( 'cancelled', wc_get_order( $order->get_id() )->get_status(), 'status' );
		same( 'free', $shop->api->state( 102 ), 'other seat' );
	},

	'payment: a changed cart replaces the unpaid order' => static function ( Shop $shop ) {
		$product = $shop->product();
		$shop->add( $product, array( 101 ) );
		$old = $shop->order();
		same( true, $shop->add( $product, array( 102 ) )['success'], 'one more seat' );
		same( array(), $shop->check_cart(), 'messages' );
		$new = $shop->order();
		same( true, $new instanceof \WC_Order, 'new order' );
		same( 'sold', $shop->api->state( 101 ), 'seat 101' );
		same( 'sold', $shop->api->state( 102 ), 'seat 102' );
		if ( $old->get_id() !== $new->get_id() ) {
			same( 'cancelled', wc_get_order( $old->get_id() )->get_status(), 'old order' );
		}
	},

	'payment: removing a seat of the unpaid order keeps the other seats held' => static function ( Shop $shop ) {
		$product = $shop->product();
		$shop->add( $product, array( 101 ) );
		$shop->order();
		$shop->add( $product, array( 102 ) );
		WC()->cart->remove_cart_item( Cart::seats( Fake_Api::EVENT )[101] );
		same( 'open', $shop->api->state( 102 ), 'kept seat' );
		same( true, $shop->order() instanceof \WC_Order, 'new order' );
		same( 'free', $shop->api->state( 101 ), 'removed seat' );
		same( 'sold', $shop->api->state( 102 ), 'sold seat' );
	},

	'payment: a paid order is not cancelled later' => static function ( Shop $shop ) {
		$shop->add( $shop->product(), array( 101 ) );
		$order = $shop->order();
		$order->payment_complete();
		do_action( Orders::UNPAID_ACTION, $order->get_id() );
		same( 'sold', $shop->api->state( 101 ), 'seat' );
	},

	'payment: an unpaid order is cancelled and its seats return' => static function ( Shop $shop ) {
		$shop->add( $shop->product(), array( 101 ) );
		$order = $shop->order();
		do_action( Orders::UNPAID_ACTION, $order->get_id() );
		same( 'cancelled', wc_get_order( $order->get_id() )->get_status(), 'status' );
		same( 'free', $shop->api->state( 101 ), 'seat' );
	},

	'payment: a late payment books the seats again' => static function ( Shop $shop ) {
		$shop->add( $shop->product(), array( 101 ) );
		$order = $shop->order();
		$order->update_status( 'cancelled' );
		$order = wc_get_order( $order->get_id() );
		$order->update_status( 'processing' );
		same( 'sold', $shop->api->state( 101 ), 'seat' );
		same( 'processing', wc_get_order( $order->get_id() )->get_status(), 'status' );
	},

	'payment: a late payment for a taken seat puts the order on hold' => static function ( Shop $shop ) {
		$shop->add( $shop->product(), array( 101 ) );
		$order = $shop->order();
		$order->update_status( 'cancelled' );
		$shop->api->take_by_other( array( 101 ) );
		$order = wc_get_order( $order->get_id() );
		$order->update_status( 'processing' );
		same( 'on-hold', wc_get_order( $order->get_id() )->get_status(), 'status' );
		has( 'not booked', wp_json_encode( wp_list_pluck( wc_get_order_notes( array( 'order_id' => $order->get_id() ) ), 'content' ) ), 'note' );
	},

	'refund: a full refund returns all seats' => static function ( Shop $shop ) {
		$shop->add( $shop->product(), array( 101, 102 ) );
		$order = $shop->order();
		$order->payment_complete();
		wc_get_order( $order->get_id() )->update_status( 'refunded' );
		same( 'free', $shop->api->state( 101 ), 'seat 101' );
		same( 'free', $shop->api->state( 102 ), 'seat 102' );
	},

	'refund: one refunded line returns one seat' => static function ( Shop $shop ) {
		$shop->add( $shop->product(), array( 101, 102 ) );
		$order = $shop->order();
		$order->payment_complete();
		$item = array_values( $order->get_items() )[0];
		$line = array( $item->get_id() => array( 'qty' => 1, 'refund_total' => 25 ) );
		wc_create_refund( array( 'order_id' => $order->get_id(), 'amount' => 25, 'line_items' => $line ) );
		same( 'free', $shop->api->state( (int) $item->get_meta( Orders::SEAT ) ), 'refunded seat' );
		same( 'sold', $shop->api->state( 102 ), 'other seat' );
		$rest = array_values( $order->get_items() )[1];
		wc_create_refund( array( 'order_id' => $order->get_id(), 'amount' => 25, 'line_items' => array( $rest->get_id() => array( 'qty' => 1, 'refund_total' => 25 ) ) ) );
		same( 'free', $shop->api->state( 102 ), 'last seat' );
		same( array(), preg_grep( '/revertsale/', $shop->api->calls ), 'calls that a session sale refuses' );
	},

	'refund: a service before 1.77.0 returns one seat too' => static function ( Shop $shop ) {
		$shop->api->old = true;
		$order          = $shop->paid_order( array( 101, 102 ) );
		$shop->refund( $order, 101 );
		same( 'free', $shop->api->state( 101 ), 'refunded seat' );
		same( 'sold', $shop->api->state( 102 ), 'other seat' );
		same( 0, count( $shop->planned( $order ) ), 'planned attempts' );
	},

	'refund: a service before 1.77.0 is not asked twice, because the seat may have a new buyer' => static function ( Shop $shop ) {
		$shop->api->old  = true;
		$shop->api->lost = 'revertsale';
		$order           = $shop->paid_order( array( 101, 102 ) );
		$shop->refund( $order, 101 );
		same( 'free', $shop->api->state( 101 ), 'refunded seat' );
		$shop->api->take_by_other( array( 101 ) );
		foreach ( $shop->planned( $order ) as $action ) {
			do_action_ref_array( Orders::RELEASE_ACTION, $action->get_args() );
		}
		same( 'sold', $shop->api->state( 101 ), 'seat of the new buyer' );
		has( 'one refunded seat returned to sale: Stalls, row A, seat 1 (seat ID 101).', implode( wp_list_pluck( wc_get_order_notes( array( 'order_id' => $order->get_id() ) ), 'content' ) ), 'note' );
	},

	'refund: a seat without an answer is returned later, and only this seat' => static function ( Shop $shop ) {
		$order           = $shop->paid_order( array( 101, 102 ) );
		$shop->api->down = array( '/release-items' );
		$shop->refund( $order, 101 );
		same( 'sold', $shop->api->state( 101 ), 'seat before' );
		same( array(), preg_grep( '/revertsale/', $shop->api->calls ), 'calls after a lost answer' );
		$actions = $shop->planned( $order );
		same( 1, count( $actions ), 'planned attempts' );
		$shop->api->down = array();
		do_action_ref_array( Orders::RELEASE_ACTION, $actions[0]->get_args() );
		same( 'free', $shop->api->state( 101 ), 'seat after' );
		same( 'sold', $shop->api->state( 102 ), 'other seat' );
	},

	'refund: a repeated return leaves the seat to its new buyer' => static function ( Shop $shop ) {
		$order   = $shop->paid_order( array( 101, 102 ) );
		$session = $order->get_meta( Orders::SESSIONS )[ Fake_Api::EVENT ]['session'];
		$shop->refund( $order, 101 );
		$shop->api->take_by_other( array( 101 ) );
		Orders::retry_release( $order->get_id(), Fake_Api::EVENT, $session, 101, 2 );
		same( 'sold', $shop->api->state( 101 ), 'seat of the new buyer' );
		same( 0, count( $shop->planned( $order ) ), 'planned attempts' );
	},

	'refund: an unknown session is not taken for an old service' => static function ( Shop $shop ) {
		$order = $shop->paid_order( array( 101 ) );
		Orders::retry_release( $order->get_id(), Fake_Api::EVENT, 'session-unknown', 101, 1 );
		same( array(), preg_grep( '/revertsale/', $shop->api->calls ), 'calls' );
		same( 1, count( $shop->planned( $order ) ), 'planned attempts' );
	},

	'refund: money without a line keeps the seats' => static function ( Shop $shop ) {
		$shop->add( $shop->product(), array( 101 ) );
		$order = $shop->order();
		$order->payment_complete();
		wc_create_refund( array( 'order_id' => $order->get_id(), 'amount' => 5 ) );
		same( 'sold', $shop->api->state( 101 ), 'seat' );
	},

	'refund: a released seat that somebody bought stays with the new buyer' => static function ( Shop $shop ) {
		$shop->add( $shop->product(), array( 101, 102 ) );
		$order = $shop->order();
		$order->payment_complete();
		$item = array_values( $order->get_items() )[0];
		wc_create_refund( array( 'order_id' => $order->get_id(), 'amount' => 25, 'line_items' => array( $item->get_id() => array( 'qty' => 1, 'refund_total' => 25 ) ) ) );
		$shop->api->take_by_other( array( 101 ) );
		wc_get_order( $order->get_id() )->update_status( 'cancelled' );
		same( 'sold', $shop->api->state( 101 ), 'seat of the new buyer' );
		same( 'free', $shop->api->state( 102 ), 'seat of the cancelled order' );
	},

	'release: no answer is repeated later' => static function ( Shop $shop ) {
		$shop->add( $shop->product(), array( 101 ) );
		$order           = $shop->order();
		$shop->api->down = array( '/release' );
		$order->update_status( 'cancelled' );
		same( 'sold', $shop->api->state( 101 ), 'seat before' );
		$actions = array_filter(
			as_get_scheduled_actions( array( 'hook' => Orders::RELEASE_ACTION, 'status' => 'pending', 'per_page' => 50 ) ),
			static function ( $action ) use ( $order ) {
				return $action->get_args()[0] === $order->get_id();
			}
		);
		same( 1, count( $actions ), 'planned attempts' );
		$shop->api->down = array();
		do_action_ref_array( Orders::RELEASE_ACTION, reset( $actions )->get_args() );
		same( 'free', $shop->api->state( 101 ), 'seat after' );
	},

	'release: the note after the last attempt says what to return by hand' => static function ( Shop $shop ) {
		$order           = $shop->paid_order( array( 101, 102 ) );
		$session         = $order->get_meta( Orders::SESSIONS )[ Fake_Api::EVENT ]['session'];
		$shop->api->down = array( '/release' );
		$notes           = static function () use ( $order ) {
			return preg_grep( '/^Attention/', wp_list_pluck( wc_get_order_notes( array( 'order_id' => $order->get_id() ) ), 'content' ) );
		};
		Orders::retry_release( $order->get_id(), Fake_Api::EVENT, $session, 101, Orders::MAX_ATTEMPTS );
		same( 1, count( $notes() ), 'notes about one seat' );
		has( 'one refunded seat returned to sale: Stalls, row A, seat 1 (seat ID 101).', implode( $notes() ), 'note about one seat' );
		Orders::retry_release( $order->get_id(), Fake_Api::EVENT, $session, 0, Orders::MAX_ATTEMPTS );
		same( 2, count( $notes() ), 'notes' );
		has( 'the seats of this order returned to sale.', implode( $notes() ), 'note about the order' );
		same( 2, substr_count( implode( $notes() ), Orders::GUIDE ), 'links to the instructions' );
		same( 0, count( $shop->planned( $order ) ), 'planned attempts' );
	},

	'release: a trashed unpaid order returns its seats, a paid one keeps them' => static function ( Shop $shop ) {
		$product = $shop->product();
		$shop->add( $product, array( 101 ) );
		$shop->order()->delete();
		same( 'free', $shop->api->state( 101 ), 'unpaid' );
		$shop->new_buyer();
		$shop->add( $product, array( 102 ) );
		$order = $shop->order();
		$order->payment_complete();
		wc_get_order( $order->get_id() )->delete();
		same( 'sold', $shop->api->state( 102 ), 'paid' );
	},

	'block: the order sells the seats' => static function ( Shop $shop ) {
		$shop->add( $shop->product(), array( 101, 201 ) );
		$answer = $shop->order_from_block();
		same( 200, $answer->get_status(), 'answer ' . wp_json_encode( $answer->get_data() ) );
		same( 'sold', $shop->api->state( 101 ), 'seat' );
		$order = wc_get_order( $answer->get_data()['order_id'] );
		same( 65.5, (float) $order->get_total(), 'total' );
		same( 'on-hold', $order->get_status(), 'status' );
	},

	'block: a taken seat stops the order' => static function ( Shop $shop ) {
		$shop->add( $shop->product(), array( 101 ) );
		$shop->api->expire();
		$shop->api->take_by_other( array( 101 ) );
		$answer = $shop->order_from_block();
		same( 409, $answer->get_status(), 'answer ' . wp_json_encode( $answer->get_data() ) );
		has( 'seat 1', $answer->get_data()['message'], 'message' );
	},

	'block: a second attempt after a taken seat works' => static function ( Shop $shop ) {
		$shop->add( $shop->product(), array( 101, 102 ) );
		$shop->api->expire();
		$shop->api->take_by_other( array( 101 ) );
		same( 409, $shop->order_from_block()->get_status(), 'first attempt' );
		WC()->cart->remove_cart_item( Cart::seats( Fake_Api::EVENT )[101] );
		$answer = $shop->order_from_block();
		same( 200, $answer->get_status(), 'second attempt ' . wp_json_encode( $answer->get_data() ) );
		same( 'sold', $shop->api->state( 102 ), 'seat' );
	},

	'block: the quantity cannot be changed' => static function ( Shop $shop ) {
		$shop->add( $shop->product(), array( 101 ) );
		add_filter( 'woocommerce_store_api_disable_nonce_check', '__return_true' );
		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/cart/update-item' );
		$request->set_body_params( array( 'key' => Cart::seats( Fake_Api::EVENT )[101], 'quantity' => 4 ) );
		rest_do_request( $request );
		same( 1, WC()->cart->get_cart_contents_count(), 'quantity' );
	},
);
