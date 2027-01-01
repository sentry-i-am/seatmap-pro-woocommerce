<?php
/**
 * Client for the Seatmap Pro Booking API.
 *
 * @package SeatmapPro\Seating
 */

namespace SeatmapPro\Seating;

defined( 'ABSPATH' ) || exit;

/**
 * Sends the organization token only to the address that the site administrator controls, and never follows redirects.
 */
class Api {

	const DEFAULT_URL = 'https://booking.seatmap.pro';
	const TIMEOUT     = 10;
	const PAGE_SIZE   = 2000;

	/**
	 * Address of the Booking API. An on-premise installation sets SEATMAP_PRO_API_URL in wp-config.php.
	 *
	 * The address is not a setting on purpose: a shop manager must not be able to send the token to another host.
	 *
	 * @return string
	 */
	public static function url() {
		$url = defined( 'SEATMAP_PRO_API_URL' ) ? (string) SEATMAP_PRO_API_URL : self::DEFAULT_URL;
		return untrailingslashit( $url );
	}

	/**
	 * Calls a public endpoint. The session ID is the credential, so no token is sent.
	 *
	 * @param string $method HTTP method.
	 * @param string $path   Path after /api/public/v2.0/.
	 * @param mixed  $body   Body, or null.
	 * @param array  $headers Extra headers.
	 * @return array
	 */
	private static function call_public( $method, $path, $body = null, array $headers = array() ) {
		return self::send( $method, '/api/public/v2.0/' . $path, $body, $headers );
	}

	/**
	 * Calls a private endpoint with the organization token.
	 *
	 * @param string $method HTTP method.
	 * @param string $path   Path after /api/private/.
	 * @param mixed  $body   Body, or null.
	 * @return array
	 */
	private static function call_private( $method, $path, $body = null ) {
		return self::send( $method, '/api/private/' . $path, $body, array( 'X-API-Key' => Settings::token() ) );
	}

	/**
	 * Sends the request.
	 *
	 * @param string $method  HTTP method.
	 * @param string $path    Path with the query.
	 * @param mixed  $body    Body, or null.
	 * @param array  $headers Headers.
	 * @return array Decoded answer.
	 * @throws Api_Error If the call fails or is refused.
	 */
	private static function send( $method, $path, $body, array $headers ) {
		$url = self::url();
		if ( ! preg_match( '#^(https://|http://(localhost|127\.0\.0\.1)(:|/|$))#', $url ) ) {
			throw new Api_Error( 'SEATMAP_PRO_API_URL must start with https://' );
		}
		$args = array(
			'method'      => $method,
			'timeout'     => self::TIMEOUT,
			'redirection' => 0,
			'headers'     => $headers + array( 'Accept' => 'application/json' ),
		);
		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $body );
		}
		$response = wp_remote_request( $url . $path, $args );
		if ( is_wp_error( $response ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message goes to the log only.
			throw new Api_Error( 'Seatmap Pro is not reachable: ' . $response->get_error_message() );
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		$data   = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( $status < 200 || $status > 299 ) {
			$code  = is_array( $data ) && isset( $data['errorCode'] ) ? (string) $data['errorCode'] : '';
			$seats = is_array( $data ) && isset( $data['conflicts']['seats'] ) ? array_map( 'intval', (array) $data['conflicts']['seats'] ) : array();
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message goes to the log only.
			throw new Api_Error( trim( "Seatmap Pro returned HTTP $status for $method " . strtok( $path, '?' ) . " $code" ), $status, $code, $seats );
		}
		if ( ! is_array( $data ) && 'GET' === $method ) {
			throw new Api_Error( 'Seatmap Pro sent an answer that is not complete.' );
		}
		return is_array( $data ) ? $data : array();
	}

	/**
	 * Lets buyers' sessions open in the organization.
	 */
	public static function enable_sessions() {
		self::call_private( 'PUT', 'management/v2.0/session-config/', array( 'publicSessionsEnabled' => true ) );
	}

	/**
	 * Reads an event.
	 *
	 * @param string $event_id Event ID.
	 * @return array
	 */
	public static function event( $event_id ) {
		return self::call_private( 'GET', 'v2.0/events/' . rawurlencode( $event_id ) );
	}

	/**
	 * Reads the price groups of an event.
	 *
	 * @param string $event_id Event ID.
	 * @return array<int,array{name:string,amount:?string}>
	 */
	public static function prices( $event_id ) {
		$prices = array();
		$page   = 0;
		do {
			$data = self::call_private( 'GET', 'v2.0/event/' . rawurlencode( $event_id ) . '/prices/?size=200&page=' . $page );
			$rows = $data['content'] ?? array();
			foreach ( $rows as $price ) {
				$prices[ (int) $price['id'] ] = array(
					'name'   => (string) $price['name'],
					'amount' => isset( $price['amount'] ) ? wc_format_decimal( $price['amount'] ) : null,
				);
			}
			++$page;
		} while ( $rows && $page < (int) ( $data['totalPages'] ?? 1 ) );
		return $prices;
	}

	/**
	 * Reads the names of the seats of one section. The names change rarely, so they are cached.
	 *
	 * @param string $event_id   Event ID.
	 * @param int    $section_id Section ID.
	 * @return array<int,array{section:string,row:string,seat:string}>
	 */
	public static function seat_names( $event_id, $section_id ) {
		$key   = 'smpro_seats_' . md5( $event_id . '|' . $section_id );
		$names = get_transient( $key );
		if ( is_array( $names ) ) {
			return $names;
		}
		$names = array();
		$page  = 0;
		do {
			$data = self::call_private(
				'GET',
				'v2.0/events/' . rawurlencode( $event_id ) . '/seats/?size=' . self::PAGE_SIZE . '&page=' . $page . '&sectionId=' . (int) $section_id
			);
			$rows = $data['content'] ?? array();
			foreach ( $rows as $seat ) {
				$names[ (int) $seat['seatId'] ] = array(
					'section' => (string) ( $seat['sectionName'] ?? '' ),
					'row'     => (string) ( $seat['rowName'] ?? '' ),
					'seat'    => (string) ( $seat['seatName'] ?? '' ),
				);
			}
			++$page;
		} while ( $rows && $page < (int) ( $data['totalPages'] ?? 1 ) );
		if ( $names ) {
			set_transient( $key, $names, 10 * MINUTE_IN_SECONDS );
		}
		return $names;
	}

	/**
	 * Opens a booking session.
	 *
	 * @param string $event_id Event ID.
	 * @return string Session ID.
	 */
	public static function open_session( $event_id ) {
		$data = self::call_public(
			'POST',
			'session/',
			array(
				'eventId'   => $event_id,
				'publicKey' => Settings::public_key(),
			),
			array( 'Idempotency-Key' => 'woocommerce-' . wp_generate_uuid4() )
		);
		if ( empty( $data['sessionId'] ) ) {
			throw new Api_Error( 'Seatmap Pro opened no session.' );
		}
		return (string) $data['sessionId'];
	}

	/**
	 * Holds seats, or changes nothing if one of them is taken.
	 *
	 * @param string $session_id Session ID.
	 * @param int[]  $seat_ids   Seat IDs.
	 * @return array Session.
	 */
	public static function lock( $session_id, array $seat_ids ) {
		return self::call_public( 'POST', "session/$session_id/lock", array( 'seats' => array_values( $seat_ids ) ) );
	}

	/**
	 * Returns held seats to sale.
	 *
	 * @param string $session_id Session ID.
	 * @param int[]  $seat_ids   Seat IDs.
	 * @return array Session.
	 */
	public static function unlock( $session_id, array $seat_ids ) {
		return self::call_public( 'POST', "session/$session_id/unlock", array( 'seats' => array_values( $seat_ids ) ) );
	}

	/**
	 * Holds the seats that are not held yet and freezes the session.
	 *
	 * @param string $session_id Session ID.
	 * @param int[]  $seat_ids   Seat IDs.
	 * @return array Session.
	 */
	public static function checkout( $session_id, array $seat_ids ) {
		return self::call_public( 'POST', "session/$session_id/checkout", array( 'seats' => array_values( $seat_ids ) ) );
	}

	/**
	 * Sells the seats of a frozen session.
	 *
	 * @param string $session_id Session ID.
	 * @param string $reference  Order reference.
	 * @return array Session.
	 */
	public static function confirm( $session_id, $reference ) {
		return self::call_private( 'POST', "v2.0/session/$session_id/confirm", array( 'reference' => $reference ) );
	}

	/**
	 * Returns every seat of a session to sale, whether it holds them or has sold them.
	 *
	 * @param string $session_id Session ID.
	 * @throws Api_Error If the state of the seats is unknown.
	 */
	public static function release( $session_id ) {
		try {
			self::call_private( 'POST', "v2.0/session/$session_id/release" );
		} catch ( Api_Error $error ) {
			if ( 'SESSION_DEAD' === $error->error_code ) {
				return;
			}
			if ( 'SESSION_NOT_CONFIRMED' !== $error->error_code ) {
				throw $error;
			}
			self::call_private( 'POST', "v2.0/session/$session_id/cancel" );
		}
	}

	/**
	 * Returns single seats that a session sold to sale. Its other seats stay sold.
	 *
	 * @param string $event_id   Event ID.
	 * @param string $session_id Session ID that sold them.
	 * @param int[]  $seat_ids   Seat IDs.
	 * @throws Api_Error If the state of the seats is unknown.
	 */
	public static function release_seats( $event_id, $session_id, array $seat_ids ) {
		try {
			// Returns only what the session still owns, so a repeat never touches the seat of another buyer.
			self::call_private( 'POST', "v2.0/session/$session_id/release-items", array( 'seats' => array_values( $seat_ids ) ) );
		} catch ( Api_Error $error ) {
			// Seatmap Pro before 1.77.0 does not have this address. It answers 404 without an error code.
			if ( 404 !== $error->getCode() || '' !== $error->error_code ) {
				throw $error;
			}
			self::revert_sale( $event_id, $session_id, $seat_ids );
		}
	}

	/**
	 * Returns single sold seats to sale in Seatmap Pro before 1.77.0. Later versions refuse this for seats of a session.
	 *
	 * This call does not check who bought the seats. If its answer is lost, a seat may be free already and have a new
	 * buyer soon, so it must not be sent again.
	 *
	 * @param string $event_id   Event ID.
	 * @param string $session_id Session ID that sold them.
	 * @param int[]  $seat_ids   Seat IDs.
	 * @throws Api_Error If the state of the seats is unknown.
	 */
	private static function revert_sale( $event_id, $session_id, array $seat_ids ) {
		$seats = array_map(
			static function ( $id ) {
				return array( 'id' => (int) $id );
			},
			array_values( $seat_ids )
		);
		try {
			self::call_private(
				'POST',
				'v2.0/booking/revertsale?eventId=' . rawurlencode( $event_id ),
				array(
					'sessionId' => $session_id,
					'seats'     => $seats,
				)
			);
		} catch ( Api_Error $error ) {
			$error->repeatable = false;
			throw $error;
		}
	}
}
