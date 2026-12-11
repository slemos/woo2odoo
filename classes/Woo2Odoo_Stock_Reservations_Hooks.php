<?php
/**
 * Woo2Odoo_Stock_Reservations_Hooks Class File
 *
 * The WooCommerce side of the cart and order holds: reads the cart / order and hands plain arrays to
 * Woo2Odoo_Stock_Reservations, which holds all the rules (and the tests). Nothing is registered while
 * the mode is "off".
 *
 * Every call to the service is deferred until the page has been delivered (Woo2Odoo_Deferred), and nothing
 * here refuses a customer: there is no checkout gate. If the service says an order did not fit, the order
 * is kept and gets a note.
 *
 * @package Woo2Odoo
 */
namespace Woo2Odoo;

/**
 * Class Woo2Odoo_Stock_Reservations_Hooks
 */
class Woo2Odoo_Stock_Reservations_Hooks {

	private const SESSION_KEY = 'woo2odoo_hold';

	/** Register the hooks (once, from the plugin constructor). */
	public static function register(): void {
		if ( 'off' === Woo2Odoo_Config::reservations_mode() ) {
			return;
		}
		$self = new self();
		add_action( 'woocommerce_cart_updated', array( $self, 'on_cart_updated' ) );
		add_action( 'woocommerce_checkout_order_processed', array( $self, 'on_order_created' ), 10, 1 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $self, 'on_store_api_order_created' ), 10, 1 );
		add_action( 'woocommerce_order_status_changed', array( $self, 'on_status_changed' ), 10, 3 );
		add_action( 'woo2odoo_order_synced', array( $self, 'on_order_synced' ), 10, 2 );
	}

	/**
	 * Stable id of the cart: the user for logged-in customers, the WC session for guests.
	 * Null when there is neither: nothing is held then (a shared "s" would mix all such visitors).
	 */
	private function cart_ref(): ?string {
		$user = get_current_user_id();
		if ( $user > 0 ) {
			return 'u' . $user;
		}
		$sid = ( function_exists( 'WC' ) && WC()->session ) ? (string) WC()->session->get_customer_id() : '';
		return '' !== $sid ? 's' . $sid : null;
	}

	/** @return array<string,int> sku => quantity of the cart lines that have an SKU. */
	private function cart_items(): array {
		$items = array();
		if ( ! WC()->cart ) {
			return $items;
		}
		foreach ( WC()->cart->get_cart() as $line ) {
			$sku = isset( $line['data'] ) ? (string) $line['data']->get_sku() : '';
			if ( '' !== $sku ) {
				$items[ $sku ] = ( $items[ $sku ] ?? 0 ) + (int) $line['quantity'];
			}
		}
		return $items;
	}

	/** @return array<string,int> */
	private function order_items( $order ): array {
		$items = array();
		foreach ( $order->get_items() as $line ) {
			$product = $line->get_product();
			$sku     = $product ? (string) $product->get_sku() : '';
			if ( '' !== $sku ) {
				$items[ $sku ] = ( $items[ $sku ] ?? 0 ) + (int) $line->get_quantity();
			}
		}
		return $items;
	}

	private function email(): ?string {
		$user = wp_get_current_user();
		return ( $user && $user->exists() && $user->user_email ) ? (string) $user->user_email : null;
	}

	/** The cart changed (cheap: sends only when the contents changed or the hold needs renewing). */
	public function on_cart_updated(): void {
		if ( is_admin() && ! wp_doing_ajax() ) {
			return;
		}
		$ref = $this->cart_ref();
		if ( null === $ref ) {
			return;
		}
		$items = $this->cart_items();
		ksort( $items );
		$hash  = md5( (string) wp_json_encode( $items ) );
		$state = WC()->session ? WC()->session->get( self::SESSION_KEY ) : null;
		$ttl   = Woo2Odoo_Config::reservation_ttl_s() ?? 3600;
		if ( ! Woo2Odoo_Stock_Reservations::should_send( is_array( $state ) ? $state : null, $hash, time(), $ttl ) ) {
			return;
		}
		$email = $this->email();
		$user  = (string) get_current_user_id();
		Woo2Odoo_Deferred::defer( static fn() => ( new Woo2Odoo_Stock_Reservations() )->cart( $ref, $items, $email, $user ) );
		if ( WC()->session ) {
			WC()->session->set(
				self::SESSION_KEY,
				array(
					'hash' => $hash,
					'at'   => time(),
				)
			);
		}
	}

	/** The order exists: its holds replace the cart's. */
	public function on_order_created( $order_id ): void {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}
		$this->hold_order( $order );
	}

	public function on_store_api_order_created( $order ): void {
		$this->hold_order( $order );
	}

	private function hold_order( $order ): void {
		$order_id = (int) $order->get_id();
		$ref      = $this->cart_ref() ?? 'order:' . $order_id; // no cart to convert: the order is held on its own.
		$items    = $this->order_items( $order );
		$email    = (string) $order->get_billing_email();
		$user     = (string) $order->get_customer_id();
		Woo2Odoo_Deferred::defer(
			static function () use ( $ref, $order_id, $items, $email, $user ) {
				$r = ( new Woo2Odoo_Stock_Reservations() )->order( $ref, (string) $order_id, $items, $email, $user );
				if ( ! $r['ok'] ) {
					// The order stays; a person decides what to do with the shortfall.
					$order = wc_get_order( $order_id );
					if ( $order ) {
						$order->add_order_note( 'Woo2Odoo: el servicio de stock indica que no alcanzaba para este pedido: ' . self::describe( $r['short'] ) );
					}
				}
			}
		);
	}

	public function on_status_changed( $order_id, $from, $to ): void {
		$id = (string) $order_id;
		$to = (string) $to;
		Woo2Odoo_Deferred::defer( static fn() => ( new Woo2Odoo_Stock_Reservations() )->order_status( $id, $to ) );
	}

	public function on_order_synced( $order_id, $odoo_order_id ): void {
		$id   = (string) $order_id;
		$odoo = (int) $odoo_order_id;
		Woo2Odoo_Deferred::defer( static fn() => ( new Woo2Odoo_Stock_Reservations() )->order_synced( $id, $odoo ) );
	}

	/** Text for an order note: what the service says is missing. @param array $short Items from the service. */
	public static function describe( array $short ): string {
		$parts = array();
		foreach ( $short as $row ) {
			$parts[] = sprintf( '%s: pedido %d, disponible %d', $row['sku'] ?? '?', (int) ( $row['requested'] ?? 0 ), (int) ( $row['available'] ?? 0 ) );
		}
		return implode( '; ', $parts );
	}
}
