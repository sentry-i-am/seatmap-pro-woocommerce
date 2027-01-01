<?php
/**
 * A Booking API in memory. It answers the plugin's HTTP requests and keeps the state of each seat.
 *
 * @package SeatmapPro\Seating
 */

namespace SeatmapPro\Seating\Tests;

/**
 * Follows the rules of the real service: a session holds seats, checkout freezes it, confirm sells its seats.
 */
class Fake_Api {

	const EVENT  = '11111111-1111-4111-8111-111111111111';
	const EVENT2 = '22222222-2222-4222-8222-222222222222';
	const TOKEN  = 'ORG:test:secret';

	/** @var array<string,array{event:string,state:string,seats:int[]}> Sessions. */
	public $sessions = array();

	/** @var string[] Calls as "METHOD path". */
	public $calls = array();

	/** @var string[] Parts of paths that do not answer. */
	public $down = array();

	/** @var string Part of an address whose answers break off in the middle. */
	public $cut = '';

	/** @var string Part of an address that does its work but whose answers never arrive. */
	public $lost = '';

	/** @var bool Whether the service is older than 1.77.0: without release-items, and with revertsale for any seat. */
	public $old = false;

	/** @var array<int,int> Price groups that changed, by seat. */
	public $groups = array();

	/** Starts to answer. */
	public function __construct() {
		add_filter( 'pre_http_request', array( $this, 'answer' ), 10, 3 );
	}

	/** Price group of a seat. Seat 206 has none. */
	private function group( $seat ) {
		return $this->groups[ $seat ] ?? ( $seat < 200 ? 1 : ( 206 === $seat ? 0 : 2 ) );
	}

	/** Session that has a seat, or null. */
	public function owner( $seat, $event = self::EVENT ) {
		foreach ( $this->sessions as $id => $session ) {
			if ( $event === $session['event'] && in_array( $seat, $session['seats'], true ) ) {
				return $id;
			}
		}
		return null;
	}

	/** State of a seat: free, open, frozen, or sold. */
	public function state( $seat, $event = self::EVENT ) {
		$owner = $this->owner( $seat, $event );
		return $owner ? $this->sessions[ $owner ]['state'] : 'free';
	}

	/** Another buyer takes seats. */
	public function take_by_other( array $seats, $event = self::EVENT ) {
		$this->sessions[ 'other-' . count( $this->sessions ) ] = array( 'event' => $event, 'state' => 'sold', 'seats' => $seats );
	}

	/** The time of all sessions that sold nothing runs out. */
	public function expire() {
		foreach ( $this->sessions as &$session ) {
			if ( 'sold' !== $session['state'] ) {
				$session = array( 'state' => 'dead', 'seats' => array() ) + $session;
			}
		}
	}

	/** Answers a request of WordPress. */
	public function answer( $value, $args, $url ) {
		if ( 0 !== strpos( $url, 'https://booking.seatmap.pro/' ) ) {
			return new \WP_Error( 'blocked', 'Tests do not use the network: ' . $url );
		}
		$path          = substr( $url, strlen( 'https://booking.seatmap.pro/api/' ) );
		$this->calls[] = $args['method'] . ' ' . $path;
		foreach ( $this->down as $part ) {
			if ( false !== strpos( $path, $part ) ) {
				return new \WP_Error( 'timeout', 'No answer' );
			}
		}
		if ( $this->cut && false !== strpos( $path, $this->cut ) ) {
			return array( 'body' => '{"content":[{"seatId":1' ) + $this->reply( 200, array() );
		}
		$private = 0 === strpos( $path, 'private/' );
		if ( $private !== isset( $args['headers']['X-API-Key'] ) ) {
			throw new \LogicException( "The secret key must go to private addresses only: $path" );
		}
		if ( $private && self::TOKEN !== $args['headers']['X-API-Key'] ) {
			return $this->reply( 401, array() );
		}
		list( $status, $data ) = $this->route( $args['method'], $path, isset( $args['body'] ) ? json_decode( $args['body'], true ) : null, $args['headers'] );
		if ( $this->lost && false !== strpos( $path, $this->lost ) ) {
			return new \WP_Error( 'timeout', 'No answer' );
		}
		return $this->reply( $status, $data );
	}

	/** Builds an HTTP answer. */
	private function reply( $status, $data ) {
		return array( 'headers' => array(), 'body' => wp_json_encode( $data ), 'response' => array( 'code' => $status, 'message' => '' ), 'cookies' => array(), 'filename' => null );
	}

	/** Refusal with an error code. */
	private function refuse( $status, $code, array $seats = array() ) {
		return array( $status, array( 'errorCode' => $code, 'conflicts' => array( 'seats' => $seats ) ) );
	}

	/** Chooses the action. */
	private function route( $method, $path, $body, $headers ) {
		if ( 'PUT private/management/v2.0/session-config/' === "$method $path" ) {
			return array( 200, $body );
		}
		if ( preg_match( '#^private/v2.0/event/[^/]+/prices/#', $path ) ) {
			return array( 200, array( 'totalPages' => 1, 'content' => array( array( 'id' => 1, 'name' => 'Stalls', 'amount' => 25 ), array( 'id' => 2, 'name' => 'Balcony', 'amount' => 40.5 ), array( 'id' => 3, 'name' => 'Box', 'amount' => null ) ) ) );
		}
		if ( preg_match( '#^private/v2.0/events/[^/]+/seats/\?.*sectionId=(\d+)#', $path, $match ) ) {
			$seats = array();
			foreach ( 10 === (int) $match[1] ? range( 101, 120 ) : ( 20 === (int) $match[1] ? range( 201, 206 ) : array() ) as $id ) {
				$seats[] = array( 'seatId' => $id, 'seatName' => (string) ( $id % 100 ), 'rowName' => 'A', 'sectionName' => 10 === (int) $match[1] ? 'Stalls' : 'Balcony' );
			}
			return array( 200, array( 'totalPages' => 1, 'content' => $seats ) );
		}
		if ( 'POST public/v2.0/session/' === "$method $path" ) {
			if ( empty( $headers['Idempotency-Key'] ) ) {
				return $this->refuse( 400, 'BAD_REQUEST' );
			}
			$id                    = 'session-' . count( $this->sessions );
			$this->sessions[ $id ] = array( 'event' => $body['eventId'], 'state' => 'open', 'seats' => array() );
			return array( 200, array( 'sessionId' => $id ) );
		}
		if ( $this->old && false !== strpos( $path, '/release-items' ) ) {
			return array( 404, array( 'status' => 404, 'title' => 'Not Found' ) );
		}
		if ( preg_match( '#^(public|private)/v2.0/session/([^/]+)/([\w-]+)$#', $path, $match ) ) {
			return isset( $this->sessions[ $match[2] ] ) ? $this->act( $match[2], $match[3], $body ) : $this->refuse( 404, 'ENTITY_NOT_FOUND' );
		}
		if ( 0 === strpos( $path, 'private/v2.0/booking/revertsale?' ) ) {
			$seats = array_column( $body['seats'], 'id' );
			if ( ! $this->old ) {
				return $this->refuse( 409, 'SESSION_SOLD', $seats );
			}
			// Like the real service, this does not ask who bought the seats.
			$returned = 0;
			foreach ( $this->sessions as &$session ) {
				if ( 'sold' === $session['state'] ) {
					$returned        += count( array_intersect( $session['seats'], $seats ) );
					$session['seats'] = array_values( array_diff( $session['seats'], $seats ) );
				}
			}
			return array( 200, $returned > 0 );
		}
		return $this->refuse( 404, 'NO_SUCH_ADDRESS' );
	}

	/** Changes a session. */
	private function act( $id, $action, $body ) {
		$session = &$this->sessions[ $id ];
		$state   = $session['state'];
		if ( 'dead' === $state ) {
			return 'release-items' === $action ? array( 200, array( 'sessionId' => $id, 'cart' => array( 'seats' => array() ) ) ) : $this->refuse( 409, 'SESSION_DEAD' );
		}
		switch ( $action ) {
			case 'lock':
			case 'checkout':
				if ( 'open' !== $state ) {
					return $this->refuse( 409, 'SESSION_FROZEN' );
				}
				$taken = array();
				foreach ( $body['seats'] as $seat ) {
					if ( ! in_array( $this->owner( $seat, $session['event'] ), array( null, $id ), true ) ) {
						$taken[] = $seat;
					}
				}
				if ( $taken ) {
					return $this->refuse( 409, 'SEAT_CONFLICT', $taken );
				}
				$session['seats'] = array_values( array_unique( array_merge( $session['seats'], $body['seats'] ) ) );
				$session['state'] = 'lock' === $action ? 'open' : 'frozen';
				break;
			case 'unlock':
				$session['seats'] = array_values( array_diff( $session['seats'], $body['seats'] ) );
				break;
			case 'confirm':
				if ( 'open' === $state ) {
					return $this->refuse( 409, 'SESSION_NOT_FROZEN' );
				}
				$session['state'] = 'sold';
				break;
			case 'release':
				if ( 'sold' !== $state ) {
					return $this->refuse( 409, 'SESSION_NOT_CONFIRMED' );
				}
				$session = array( 'state' => 'dead', 'seats' => array() ) + $session;
				break;
			case 'release-items':
				if ( 'sold' !== $state ) {
					return $this->refuse( 409, 'SESSION_NOT_CONFIRMED' );
				}
				$session['seats'] = array_values( array_diff( $session['seats'], $body['seats'] ) );
				$session['state'] = $session['seats'] ? 'sold' : 'dead';
				break;
			case 'cancel':
				$session = array( 'state' => 'dead', 'seats' => array() ) + $session;
				break;
		}
		$lines = array();
		foreach ( $session['seats'] as $seat ) {
			$lines[] = array( 'id' => $seat, 'priceId' => $this->group( $seat ) );
		}
		return array( 200, array( 'sessionId' => $id, 'expiresInSeconds' => 900, 'cart' => array( 'seats' => $lines ) ) );
	}
}
