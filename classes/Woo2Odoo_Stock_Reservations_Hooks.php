<?php
/**
 * Woo2Odoo_Stock_Reservations_Hooks Class File
 *
 * The WooCommerce side of the cart and order holds: reads the cart / order and hands plain arrays to
 * Woo2Odoo_Stock_Reservations, which holds all the rules (and the tests). Nothing is registered while
 * the mode is "off".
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
		add_action( 'woocommerce_after_checkout_validation', array( $self, 'on_checkout_validation' ), 10, 2 );
		add_action( 'woocommerce_store_api_cart_errors', array( $self, 'on_store_api_cart_errors' ), 10, 2 );
		add_action( 'woocommerce_checkout_order_processed', array( $self, 'on_order_created' ), 10, 1 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $self, 'on_store_api_order_created' ), 10, 1 );
		add_action( 'woocommerce_order_status_changed', array( $self, 'on_status_changed' ), 10, 3 );
		add_action( 'woo2odoo_order_synced', array( $self, 'on_order_synced' ), 10, 2 );
	}

	/** Stable id of the cart: the user for logged-in customers, the WC session for guests. */
	private function cart_ref(): string {
		$user = get_current_user_id();
		if ( $user > 0 ) {
			return 'u' . $user;
		}
		return 's' . ( WC()->session ? WC()->session->get_customer_id() : '' );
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
		$items = $this->cart_items();
		ksort( $items );
		$hash  = md5( (string) wp_json_encode( $items ) );
		$state = WC()->session ? WC()->session->get( self::SESSION_KEY ) : null;
		$ttl   = Woo2Odoo_Config::reservation_ttl_s() ?? 3600;
		if ( ! Woo2Odoo_Stock_Reservations::should_send( is_array( $state ) ? $state : null, $hash, time(), $ttl ) ) {
			return;
		}
		( new Woo2Odoo_Stock_Reservations() )->cart( $this->cart_ref(), $items, $this->email(), (string) get_current_user_id() );
		if ( WC()->session ) {
			WC()->session->set( self::SESSION_KEY, array( 'hash' => $hash, 'at' => time() ) );
		}
	}

	/** Classic checkout: the last gate before the order exists. */
	public function on_checkout_validation( $data, $errors ): void {
		$r = ( new Woo2Odoo_Stock_Reservations() )->cart( $this->cart_ref(), $this->cart_items(), $this->email(), (string) get_current_user_id() );
		if ( ! $r['ok'] ) {
			$errors->add( 'woo2odoo_stock', $this->message( $r['short'] ) );
		}
	}

	/** Blocks checkout: same gate. */
	public function on_store_api_cart_errors( $errors, $cart ): void {
		$r = ( new Woo2Odoo_Stock_Reservations() )->cart( $this->cart_ref(), $this->cart_items(), $this->email(), (string) get_current_user_id() );
		if ( ! $r['ok'] ) {
			$errors->add( 'woo2odoo_stock', $this->message( $r['short'] ) );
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
		$r = ( new Woo2Odoo_Stock_Reservations() )->order(
			$this->cart_ref(),
			(string) $order->get_id(),
			$this->order_items( $order ),
			(string) $order->get_billing_email(),
			(string) $order->get_customer_id()
		);
		if ( ! $r['ok'] ) {
			// The gate just before said yes, so this is a race lost by milliseconds. The order stays; a person decides.
			$order->add_order_note( 'Woo2Odoo: el servicio de stock no pudo reservar este pedido: ' . $this->message( $r['short'] ) );
		}
	}

	public function on_status_changed( $order_id, $from, $to ): void {
		( new Woo2Odoo_Stock_Reservations() )->order_status( (string) $order_id, (string) $to );
	}

	public function on_order_synced( $order_id, $odoo_order_id ): void {
		( new Woo2Odoo_Stock_Reservations() )->order_synced( (string) $order_id, (int) $odoo_order_id );
	}

	/** Customer-facing text for a refusal. @param array $short Items from the service. */
	private function message( array $short ): string {
		$parts = array();
		foreach ( $short as $row ) {
			$parts[] = sprintf( '%s: %d', $row['sku'] ?? '?', (int) ( $row['available'] ?? 0 ) );
		}
		return __( 'No hay stock suficiente para completar el pedido. Disponible ahora: ', 'woo2odoo-plugin' ) . implode( ', ', $parts ) . '.';
	}
}
