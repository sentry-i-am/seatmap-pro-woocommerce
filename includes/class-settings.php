<?php
/**
 * Settings: WooCommerce > Settings > Integrations > Seatmap Pro.
 *
 * @package SeatmapPro\Seating
 */

namespace SeatmapPro\Seating;

defined( 'ABSPATH' ) || exit;

/**
 * Keys of the Seatmap Pro organization and the limits.
 */
class Settings extends \WC_Integration {

	const ID = 'seatmap_pro';

	/**
	 * Builds the settings page.
	 */
	public function __construct() {
		$this->id                 = self::ID;
		$this->method_title       = __( 'Seatmap Pro', 'seatmap-pro-seating' );
		$this->method_description = __( 'Copy both keys from the Seatmap Pro editor: open the menu under your own name and choose Organization Settings. When you save, the plugin checks the keys and turns on booking sessions for the organization, because buyers cannot hold seats without them.', 'seatmap-pro-seating' );
		$this->init_form_fields();
		$this->init_settings();
		add_action( 'woocommerce_update_options_integration_' . $this->id, array( $this, 'process_admin_options' ) );
	}

	/**
	 * Lists the fields.
	 */
	public function init_form_fields() {
		$this->form_fields = array(
			'token'          => array(
				'title'       => __( 'Secret API key', 'seatmap-pro-seating' ),
				'type'        => 'password',
				'description' => __( 'Stays on your server. Buyers never receive it.', 'seatmap-pro-seating' ),
			),
			'public_key'     => array(
				'title'       => __( 'Public API key', 'seatmap-pro-seating' ),
				'type'        => 'text',
				'description' => __( 'The venue map uses this key in the browser.', 'seatmap-pro-seating' ),
			),
			'max_seats'      => array(
				'title'             => __( 'Seats per order', 'seatmap-pro-seating' ),
				'type'              => 'number',
				'default'           => '10',
				'description'       => __( 'The most seats that a buyer can have in the cart for one event. Seatmap Pro holds up to 10 seats for one buyer, unless your own server has another limit.', 'seatmap-pro-seating' ),
				'custom_attributes' => array(
					'min' => '1',
					'max' => '100',
				),
			),
			'unpaid_minutes' => array(
				'title'             => __( 'Keep seats of unpaid orders, minutes', 'seatmap-pro-seating' ),
				'type'              => 'number',
				'default'           => '60',
				'description'       => __( 'After this time the plugin cancels an order with the status Pending payment or Failed, and its seats return to sale. Orders with the status On hold keep their seats.', 'seatmap-pro-seating' ),
				'custom_attributes' => array(
					'min' => '10',
				),
			),
		);
	}

	/**
	 * Saves the settings and checks the keys.
	 *
	 * @return bool
	 */
	public function process_admin_options() {
		$saved = parent::process_admin_options();
		if ( ! self::is_ready() ) {
			return $saved;
		}
		try {
			Api::enable_sessions();
			\WC_Admin_Settings::add_message( __( 'Seatmap Pro accepted the secret API key.', 'seatmap-pro-seating' ) );
		} catch ( Api_Error $error ) {
			log_error( $error->getMessage() );
			\WC_Admin_Settings::add_error(
				in_array( $error->getCode(), array( 401, 403 ), true )
					? __( 'Seatmap Pro rejected the secret API key. Copy it from the editor again.', 'seatmap-pro-seating' )
					: __( 'Seatmap Pro did not answer as expected. The details are in WooCommerce > Status > Logs.', 'seatmap-pro-seating' )
			);
		}
		return $saved;
	}

	/**
	 * Reads one setting.
	 *
	 * @param string $name     Name.
	 * @param string $fallback Value if it is not set.
	 * @return string
	 */
	private static function read( $name, $fallback = '' ) {
		$all = get_option( 'woocommerce_' . self::ID . '_settings', array() );
		return isset( $all[ $name ] ) && '' !== $all[ $name ] ? trim( (string) $all[ $name ] ) : $fallback;
	}

	/**
	 * Secret key of the organization.
	 *
	 * @return string
	 */
	public static function token() {
		return self::read( 'token' );
	}

	/**
	 * Public key of the organization.
	 *
	 * @return string
	 */
	public static function public_key() {
		return self::read( 'public_key' );
	}

	/**
	 * Whether both keys are set.
	 *
	 * @return bool
	 */
	public static function is_ready() {
		return '' !== self::token() && '' !== self::public_key();
	}

	/**
	 * Seat limit per event.
	 *
	 * @return int
	 */
	public static function max_seats() {
		return max( 1, (int) self::read( 'max_seats', '10' ) );
	}

	/**
	 * How long an unpaid order keeps its seats.
	 *
	 * @return int
	 */
	public static function unpaid_minutes() {
		return max( 10, (int) self::read( 'unpaid_minutes', '60' ) );
	}
}

/**
 * Writes to WooCommerce > Status > Logs.
 *
 * @param string $message Message without secrets.
 */
function log_error( $message ) {
	wc_get_logger()->error( $message, array( 'source' => 'seatmap-pro-seating' ) );
}
