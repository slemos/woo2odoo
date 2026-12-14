<?php
/**
 * Woo2Odoo_Stock_Reservations Class File
 *
 * Holds stock in the shared stock service while a customer prepares a cart, turns the holds into an
 * order's holds at checkout, and frees them when the order is cancelled. The service is the gate:
 * what the shop displays is only advisory.
 *
 * Nothing here may slow down or refuse a customer: the hooks call it through Woo2Odoo_Deferred, after the
 * page has been delivered, and an answer of "not enough stock" is only logged (cart) or written as a note on
 * the order. The return values are for those logs and for the tests.
 *
 * Modes (setting `stock_reservations`):
 *  - off:    nothing is sent.
 *  - shadow: read-only. Asks the service what each cart could hold and logs what WOULD be refused. Never
 *            writes a hold and never blocks a customer, so it can run on a live shop.
 *  - on:     writes holds. A refusal by the service is reported in the result, never shown to the customer.
 *
 * Fail open: when the service is down, slow or misconfigured, the customer is never blocked; the shop
 * falls back to the stock it already shows.
 *
 * @package Woo2Odoo
 */
namespace Woo2Odoo;

use Throwable;
use RuntimeException;

/**
 * Class Woo2Odoo_Stock_Reservations
 */
class Woo2Odoo_Stock_Reservations {

	/** Seconds to wait for the service in the middle of a page load or checkout. */
	public const TIMEOUT = 0.8;

	private Woo2Odoo_Stock_Service $service;

	public function __construct( ?Woo2Odoo_Stock_Service $service = null ) {
		$this->service = $service ?? new Woo2Odoo_Stock_Service();
	}

	/**
	 * Hold or check the cart.
	 *
	 * @param string             $ref     Stable id of the cart (user or session).
	 * @param array<string,int>  $items   sku => quantity (all lines of the cart).
	 * @param string|null        $email   Customer e-mail, stored with the hold.
	 * @param string|null        $user_ref Customer id on the site.
	 * @return array{ok:bool,short:array,degraded:bool} ok=false only in mode "on" when the service said there is not enough stock.
	 */
	public function cart( string $ref, array $items, ?string $email = null, ?string $user_ref = null ): array {
		$mode   = Woo2Odoo_Config::reservations_mode();
		$result = array(
			'ok'       => true,
			'short'    => array(),
			'degraded' => false,
		);
		if ( 'off' === $mode ) {
			return $result;
		}
		$items = array_filter( $items, static fn( $q ) => $q > 0 );
		try {
			if ( 'shadow' === $mode ) {
				$short = $this->shadow_short( $ref, $items );
				if ( $short ) {
					$this->log(
						'info',
						'shadow: the service would refuse this cart',
						array(
							'ref'   => $ref,
							'short' => $short,
						)
					);
				}
				return $result;
			}
			if ( ! $items ) {
				$this->service->post( '/release', array( 'ref' => $ref ), null, self::TIMEOUT );
				return $result;
			}
			$body = array(
				'ref'   => $ref,
				'items' => $this->lines( $items ),
			);
			if ( null !== Woo2Odoo_Config::reservation_ttl_s() ) {
				$body['ttl_s'] = Woo2Odoo_Config::reservation_ttl_s();
			}
			if ( $email ) {
				$body['email'] = $email;
			}
			if ( $user_ref ) {
				$body['user_ref'] = $user_ref;
			}
			list( $status, $data ) = $this->service->post( '/reserve', $body, null, self::TIMEOUT );
			if ( 409 === $status && is_array( $data ) && 'insufficient_stock' === ( $data['error'] ?? '' ) ) {
				$result['ok']    = false;
				$result['short'] = (array) ( $data['items'] ?? array() );
				$this->log(
					'info',
					'cart not held: not enough stock',
					array(
						'ref'   => $ref,
						'short' => $result['short'],
					)
				);
			} elseif ( $status < 200 || $status >= 300 ) {
				$result['degraded'] = true; // the service said something else (limits, 5xx).
				$this->log(
					'warning',
					'reserve not applied',
					array(
						'ref'    => $ref,
						'status' => $status,
					)
				);
			}
		} catch ( Throwable $e ) {
			$result['degraded'] = true;
			$this->log(
				'warning',
				'stock service not reachable, cart not held',
				array(
					'ref' => $ref,
					'why' => $e->getMessage(),
				)
			);
		}
		return $result;
	}

	/**
	 * The cart became order $order_id: its holds become the order's.
	 *
	 * @return array{ok:bool,short:array,degraded:bool}
	 */
	public function order( string $ref, string $order_id, array $items, ?string $email = null, ?string $user_ref = null ): array {
		$result = array(
			'ok'       => true,
			'short'    => array(),
			'degraded' => false,
		);
		if ( 'on' !== Woo2Odoo_Config::reservations_mode() || ! $items ) {
			return $result;
		}
		$body = array(
			'ref'      => $ref,
			'order_id' => $order_id,
			'items'    => $this->lines( $items ),
		);
		if ( $email ) {
			$body['email'] = $email;
		}
		if ( $user_ref ) {
			$body['user_ref'] = $user_ref;
		}
		try {
			list( $status, $data ) = $this->service->post( '/order', $body, 'order-' . $order_id, self::TIMEOUT );
			if ( 409 === $status ) {
				$result['ok']    = false;
				$result['short'] = (array) ( $data['items'] ?? array() );
				$this->log(
					'info',
					'order not held: not enough stock',
					array(
						'order_id' => $order_id,
						'short'    => $result['short'],
					)
				);
			} elseif ( $status < 200 || $status >= 300 ) {
				$result['degraded'] = true;
				// A rejected hold (bad signature 401, disabled site 403, limits, 5xx) used to leave no trace.
				$this->log(
					'warning',
					'order not held: the service answered with an error',
					array(
						'order_id' => $order_id,
						'status'   => $status,
					)
				);
			}
		} catch ( Throwable $e ) {
			$result['degraded'] = true;
			$this->log(
				'warning',
				'stock service not reachable, order not held',
				array(
					'order_id' => $order_id,
					'why'      => $e->getMessage(),
				)
			);
		}
		return $result;
	}

	/** The order changed status on the site: cancelled, failed, refunded or trashed orders free their units. */
	public function order_status( string $order_id, string $status ): void {
		$this->notify(
			'/order/status',
			array(
				'order_id' => $order_id,
				'status'   => $status,
			),
			'status'
		);
	}

	/** Odoo now has the order: tell the service so it can stop counting the hold once Odoo's own numbers include it. */
	public function order_synced( string $order_id, int $odoo_order_id ): void {
		$body = array( 'order_id' => $order_id );
		if ( $odoo_order_id > 0 ) {
			$body['odoo_order_id'] = (string) $odoo_order_id;
		}
		$this->notify( '/order/synced', $body, 'synced' );
	}

	/** Best-effort notification; never throws. Only in mode "on". */
	private function notify( string $target, array $body, string $what ): void {
		if ( 'on' !== Woo2Odoo_Config::reservations_mode() ) {
			return;
		}
		try {
			list( $status ) = $this->service->post( $target, $body, null, self::TIMEOUT );
			if ( $status < 200 || $status >= 300 ) {
				$this->log(
					'warning',
					'service did not accept the order ' . $what,
					array(
						'order_id' => $body['order_id'],
						'status'   => $status,
					)
				);
			}
		} catch ( Throwable $e ) {
			$this->log(
				'warning',
				'stock service not reachable (order ' . $what . ')',
				array(
					'order_id' => $body['order_id'],
					'why'      => $e->getMessage(),
				)
			);
		}
	}

	/**
	 * Read-only: what would the service refuse for this cart? Uses GET /available, which writes nothing.
	 *
	 * @param array<string,int> $items sku => qty.
	 * @return array<int,array{sku:string,requested:int,reservable:int}>
	 */
	private function shadow_short( string $ref, array $items ): array {
		$short = array();
		foreach ( $items as $sku => $qty ) {
			list( $status, $data ) = $this->service->request( 'GET', '/available?sku=' . rawurlencode( (string) $sku ) . '&ref=' . rawurlencode( $ref ), '', self::TIMEOUT );
			if ( 404 === $status ) {
				continue; // The service does not know this SKU: nothing to compare, keep checking the other lines.
			}
			if ( $status < 200 || $status >= 300 || ! is_array( $data ) ) {
				throw new RuntimeException( 'stock service answered HTTP ' . $status );
			}
			if ( isset( $data['reservable'] ) && $qty > (int) $data['reservable'] ) {
				$short[] = array(
					'sku'        => (string) $sku,
					'requested'  => $qty,
					'reservable' => (int) $data['reservable'],
				);
			}
		}
		return $short;
	}

	/**
	 * @param array<string,int> $items
	 * @return array<int,array{sku:string,qty:int}>
	 */
	private function lines( array $items ): array {
		$out = array();
		foreach ( $items as $sku => $qty ) {
			$out[] = array(
				'sku' => (string) $sku,
				'qty' => (int) $qty,
			);
		}
		return $out;
	}

	/**
	 * Skip the call when nothing changed and the hold is still young. State is kept by the caller (the WC session).
	 *
	 * @param array|null $state  Last state: ['hash' => string, 'at' => int].
	 * @param string     $hash   Hash of the cart contents.
	 * @param int        $now    Now.
	 * @param int        $ttl_s  Cart hold life; the hold is renewed after a third of it.
	 */
	public static function should_send( ?array $state, string $hash, int $now, int $ttl_s ): bool {
		if ( null === $state || ( $state['hash'] ?? '' ) !== $hash ) {
			return true;
		}
		return ( $now - (int) ( $state['at'] ?? 0 ) ) >= max( 30, intdiv( $ttl_s, 3 ) );
	}

	private function log( string $level, string $message, array $context ): void {
		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->log( $level, $message . ' ' . wp_json_encode( $context ), array( 'source' => 'woo2odoo-reservations' ) );
		}
	}
}
