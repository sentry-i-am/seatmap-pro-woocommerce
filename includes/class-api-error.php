<?php
/**
 * A refused or failed Booking API call.
 *
 * @package SeatmapPro\Seating
 */

namespace SeatmapPro\Seating;

defined( 'ABSPATH' ) || exit;

/**
 * Carries the HTTP status, the error code, and the seats that another buyer holds.
 */
class Api_Error extends \Exception {

	/**
	 * Error code of the Booking API, or an empty string.
	 *
	 * @var string
	 */
	public $error_code;

	/**
	 * IDs of the seats that could not be held.
	 *
	 * @var int[]
	 */
	public $seats;

	/**
	 * Whether the call can be sent again later.
	 *
	 * @var bool
	 */
	public $repeatable = true;

	/**
	 * Creates the error.
	 *
	 * @param string $message    Message for the log.
	 * @param int    $status     HTTP status, or 0 if no answer came.
	 * @param string $error_code Error code of the Booking API.
	 * @param int[]  $seats      Refused seats.
	 */
	public function __construct( $message, $status = 0, $error_code = '', array $seats = array() ) {
		parent::__construct( $message, $status );
		$this->error_code = $error_code;
		$this->seats      = $seats;
	}

	/**
	 * Whether the session can no longer hold seats, so a new one is needed.
	 *
	 * @return bool
	 */
	public function is_session_gone() {
		return in_array( $this->error_code, array( 'SESSION_DEAD', 'SESSION_FROZEN', 'ENTITY_NOT_FOUND' ), true );
	}
}
