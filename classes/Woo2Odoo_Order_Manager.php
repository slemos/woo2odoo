<?php
/**
 * Woo2Odoo_Order_Manager Class File
 *
 * This file contains the OrderManager class which add logic to manage the order integration between
 * WooCommerce and Odoo.
 *
 * @package Woo2Odoo
 */
namespace Woo2Odoo;

use Exception;

/**
 * Class Woo2odoo_Order_Manager
 */
class Woo2Odoo_Order_Manager {

	private Woo2Odoo_Client $client;

	/** Razón legible del último fallo en get_customer_data(), para surfacear en el error de sync. */
	private string $last_customer_error_detail = '';

	/**
	 * @var array an array that stores the default mapping for fields between Odoo and WooCommerce
	 */
	public $default_mapping = array(
		'processing' => 'in_payment',
		'completed'  => 'paid',
		'en-despacho' => 'paid',
		'pending'    => 'quote_order',
		'failed'     => 'cancelled',
		'on-hold'    => 'quote_only',
		'cancelled'  => 'cancelled',
		'refunded'   => 'refunded',
	);

	public $states = array(
		'quote_only'  => array(
			'order_state'    => 'sent',
			'invoice_state'  => '',
			'payment_state'  => '',
			'invoice_status' => 'to invoice',
		),
		'quote_order' => array(
			'order_state'    => 'sale',
			'invoice_state'  => '',
			'payment_state'  => '',
			'invoice_status' => 'to invoice',
		),
		'in_payment'  => array(
			'order_state'    => 'sale',
			'invoice_state'  => 'posted',
			'payment_state'  => 'in_payment',
			'invoice_status' => 'invoiced',
		),
		'paid'        => array(
			'order_state'    => 'sale',
			'invoice_state'  => 'posted',
			'payment_state'  => 'paid',
			'invoice_status' => 'invoiced',
		),
		'cancelled'   => array(
			'order_state'    => 'cancel',
			'invoice_state'  => 'posted',
			'payment_state'  => 'cancelled',
			'invoice_status' => 'no',
		),
		'refunded'    => array(
			'order_state'    => 'sale',
			'invoice_state'  => 'posted',
			'payment_state'  => 'reversed',
			'invoice_status' => 'invoiced',
			'rev_invoice'    => array(
				'state'         => 'posted',
				'payment_state' => 'paid',
			),
		),
	);

	/** Per-order lock that keeps two requests from syncing the same order at once. */
	private Woo2Odoo_Sync_Lock $lock;

	/**
	 * Shadow runs only: ignore an existing sale.order with the same origin and go
	 * through the creation path, so the full payload can be inspected/diffed.
	 * Has no effect unless the client is in shadow mode.
	 *
	 * @var bool
	 */
	public $shadow_ignore_existing = false;

	public function __construct( ?Woo2Odoo_Client $client = null, ?Woo2Odoo_Sync_Lock $lock = null ) {
		$this->client = $client ?? new Woo2Odoo_Client();
		$this->lock   = $lock ?? new Woo2Odoo_Sync_Lock();
	}

	/**
	 * Whether Odoo writes are being faked (shadow mode). WC must not be touched either.
	 *
	 * @return bool
	 */
	private function is_shadow(): bool {
		return true === $this->client->is_shadow_mode();
	}

	/**
	 * Load a WC order. In shadow mode the order is loaded as a Woo2Odoo_Shadow_Order,
	 * whose save() and add_order_note() never persist anything.
	 *
	 * @param int|string $order_id WooCommerce order id.
	 * @return \WC_Order|false
	 */
	private function load_order( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( $order && $this->is_shadow() && ! $order instanceof Woo2Odoo_Shadow_Order ) {
			return Woo2Odoo_Shadow_Order::from_order( $order );
		}
		return $order;
	}

	private function set_sync_status( int $order_id, string $status, string $error = '', ?\WC_Order $order = null ): void {
		if ( $this->is_shadow() ) {
			// Shadow runs never change the real order's sync state.
			return;
		}
		if ( ! $order ) {
			$order = wc_get_order( $order_id );
		}
		if ( ! $order ) {
			return;
		}
		$order->update_meta_data( '_woo2odoo_sync_status', $status );
		$order->update_meta_data( '_woo2odoo_sync_date', current_time( 'mysql' ) );
		if ( $error !== '' ) {
			$order->update_meta_data( '_woo2odoo_sync_error', mb_substr( $error, 0, 255 ) );
			$order->add_order_note( 'Woo2Odoo: ' . $error );
		} elseif ( 'synced' === $status ) {
			$order->delete_meta_data( '_woo2odoo_sync_error' );
		}
		$order->save();
		if ( 'synced' === $status ) {
			// Lets the stock service know Odoo now holds this order's units itself.
			do_action( 'woo2odoo_order_synced', $order_id, (int) $order->get_meta( '_odoo_sale_order_id' ) );
		}
	}

	public function order_sync( $order_id ) {
		$this->last_customer_error_detail = '';

		// Master switch (setting export_order / WOO2ODOO_SYNC_DISABLED). Authoritative for
		// every entry point; shadow runs are allowed because they never write to Odoo.
		if ( ! $this->is_shadow() && ! Woo2Odoo_Config::sync_enabled() ) {
			$this->client->log_info( 'Order sync skipped: sync disabled by the master switch', array( 'order_id' => $order_id ) );
			return false;
		}

		if ( $this->is_shadow() ) {
			// Same decision as the skip-list, but without marking the real order.
			$order = wc_get_order( $order_id );
			if ( $order && '' !== Woo2Odoo_Test_Orders::should_skip( $order, 'orders' ) ) {
				$this->client->log_info( 'Shadow sync: order matches the Test/Debug skip-list', array( 'order_id' => $order_id ) );
				return false;
			}
		} elseif ( Woo2Odoo_Test_Orders::maybe_skip( (int) $order_id, 'orders' ) ) {
			// Test / Debug skip-list, authoritative layer for every entry point (CLI, admin,
			// re-sync button...). The automatic hooks already ran the same check before even
			// building the Odoo client (see Woo2Odoo_Plugin::auto_sync_order). Returns false but
			// leaves sync status `skipped`; callers that report results check
			// Woo2Odoo_Test_Orders::is_skipped() to word it correctly.
			return false;
		}

		// Per-order lock: a gateway webhook and the customer's return page can fire the
		// status hooks for the same order concurrently; only one of them may sync.
		$lock_name = 'order_' . (int) $order_id;
		if ( ! $this->lock->acquire( $lock_name ) ) {
			$this->client->log_info( 'Order sync skipped: another sync of this order is in progress', array( 'order_id' => $order_id ) );
			return false;
		}
		try {
			return $this->do_order_sync( $order_id );
		} finally {
			$this->lock->release( $lock_name );
		}
	}

	/**
	 * Body of order_sync(), run while holding the per-order lock.
	 *
	 * @param int $order_id WooCommerce order id.
	 * @return bool
	 */
	private function do_order_sync( $order_id ) {
		if ( !$this->client->authenticate() ) {
			$this->set_sync_status( (int) $order_id, 'failed', 'No se pudo autenticar con Odoo — verifica la API key en la configuración del plugin.' );
			return false;
		}

		try {
			$order = $this->load_order( $order_id );
			if ( !$order ) {
				$this->client->log_warning( 'Odoo order_sync failed: Order not found', array( 'order_id' => $order_id ) );
				return false;
			}

			$this->set_sync_status( (int) $order_id, 'pending', '', $order );

			// Pre-flight: reject orders with invalid line quantities BEFORE touching Odoo.
			// A line with qty <= 0 (data corruption, e.g. an external REST PUT that zeroed
			// quantities) would otherwise divide-by-zero in add_order_line_items and leave
			// an orphan empty sale.order in Odoo. Fail cleanly so the order can be fixed.
			foreach ( $order->get_items() as $item ) {
				if ( (float) $item->get_quantity() <= 0 ) {
					$sku = $item->get_product() ? $item->get_product()->get_sku() : $item->get_name();
					$msg = "Línea con cantidad 0 o inválida ({$sku}) — datos del pedido corruptos. Corrige las cantidades antes de sincronizar.";
					$order->add_order_note( "Woo2Odoo: sincronización abortada — {$msg}" );
					$this->client->log_warning( 'Sync aborted: order line with qty <= 0', array( 'order_id' => $order_id, 'sku' => $sku ) );
					$this->set_sync_status( (int) $order_id, 'failed', $msg, $order );
					return false;
				}
			}

			$odoo_order_state = $this->odoo_states( $this->default_mapping[ $order->get_status() ], 'order_state' );
			// Get the customer data
			$customer_data = $this->get_customer_data( $order );
			if ( !$customer_data ) {
				// Surface the real Odoo cause (e.g. "RUT inválido") instead of a generic
				// message — otherwise a bad-RUT failure looks identical to an auth failure.
				$detail = $this->last_customer_error_detail ?: $this->client->get_last_error();
				$msg    = 'No se pudo crear/obtener el cliente en Odoo' . ( $detail ? ": {$detail}" : '' );
				$this->client->log_error( 'Error getting customer data', array( 'order_id' => $order_id, 'detail' => $detail ) );
				$this->set_sync_status( (int) $order_id, 'failed', $msg, $order );
				return false;
			}
			// Search if the order exists in Odoo. `origin` is prefix + WC order id; the
			// match is exact, so a prefixed site never picks up another site's
			// unprefixed sale order for the same numeric id (and vice versa).
			$order_ref = Woo2Odoo_Config::order_ref( $order_id );
			if ( $this->is_shadow() && $this->shadow_ignore_existing ) {
				$odoo_order = null;
			} else {
				$odoo_order = $this->client->search_read(
					'sale.order',
					array(
						array(
							'origin',
							'=',
							$order_ref,
						),
						array(
							'state',
							'!=',
							'cancel',
						),
					),
					array( 'id', 'amount_total', 'state', 'invoice_status', 'invoice_ids' ),
					null,
					1,
					null,
					array( 'single' => true )
				);
			}
			$is_new_order = false;
			if ( $odoo_order ) {
				// SO already exists in Odoo — link WC meta to it instead of blocking.
				$order->update_meta_data( '_odoo_sale_order_id', $odoo_order->id );
				$order->save();

				// Si el pedido pasó a processing/completed pero el SO sigue en draft/sent
				// (típico de BACS: se creó durante on-hold), confirmarlo ahora para que
				// Odoo genere el albarán de entrega — igual que ocurre cuando MP/Transbank
				// crean el SO directamente en estado 'sale'.
				if ( in_array( $order->get_status(), array( 'processing', 'completed' ), true )
					&& in_array( $odoo_order->state, array( 'draft', 'sent' ), true ) ) {
					$this->client->execute( 'sale.order', 'action_confirm', array( array( $odoo_order->id ) ) );
					$order->add_order_note( "Woo2Odoo: Pedido de venta confirmado en Odoo — entrega generada." );
					$this->client->log_info(
						'Sync: SO confirmed in Odoo to trigger delivery creation',
						array( 'order_id' => $order_id, 'odoo_order_id' => $odoo_order->id )
					);
				}

				$invoice_ids = isset( $odoo_order->invoice_ids ) ? (array) $odoo_order->invoice_ids : array();
				if ( ! empty( $invoice_ids ) ) {
					$inv = $this->client->search_read(
						'account.move',
						array( array( 'id', '=', (int) $invoice_ids[0] ) ),
						array( 'id' ),
						null, 1, null,
						array( 'single' => true )
					);
					if ( $inv ) {
						$order->update_meta_data( '_woo2odoo_invoice_id', $inv->id );
						$order->save();

						$payment = $this->client->search_read(
							'account.payment',
							array( array( 'invoice_ids', 'in', array( (int) $inv->id ) ) ),
							array( 'id' ),
							null, 1, null,
							array( 'single' => true )
						);
						if ( $payment ) {
							$order->update_meta_data( '_woo2odoo_payment_id', $payment->id );
							$order->save();
						}

						// Si el pedido pasó a "processing" y aún no tiene payment (ej. transferencia
						// bancaria confirmada por Sigrid), crearlo ahora.
						if ( ! $order->get_meta( '_woo2odoo_payment_id' )
							&& in_array( $order->get_status(), array( 'processing', 'completed' ), true ) ) {
							$payment_info = $this->get_payment_info_from_wc_order( $order );
							if ( $payment_info ) {
								$new_payment_id = $this->create_outstanding_payment(
									$inv->id, (int) $customer_data['id'], $payment_info, $order
								);
								if ( $new_payment_id ) {
									$order->update_meta_data( '_woo2odoo_payment_id', $new_payment_id );
									$order->save();
								}
							} else {
								$method = $order->get_payment_method();
								$razon  = $method
									? "método de pago '{$method}' no reconocido"
									: 'sin método de pago configurado';
								$order->add_order_note(
									"Woo2Odoo: boleta (ID {$inv->id}) sincronizada sin pago — {$razon}. Regístralo manualmente en Odoo si corresponde."
								);
							}
						}
					}
				}

				$order->add_order_note(
					"Woo2Odoo: Pedido vinculado a SO existente en Odoo (ID {$odoo_order->id}, estado: {$odoo_order->state}). No se creó un nuevo pedido."
				);
				$this->client->log_info(
					'Sync: linked WC order to existing active SO in Odoo',
					array(
						'order_id'      => $order_id,
						'odoo_order_id' => $odoo_order->id,
						'odoo_state'    => $odoo_order->state,
					)
				);
				$this->set_sync_status( (int) $order_id, 'synced', '', $order );
				return true;
			}
			if ( !$odoo_order ) {
				// Create the order in Odoo
				$order_data = array(
					'partner_id'          => (int) $customer_data['id'],
					'partner_invoice_id'  => (int) $customer_data['invoice_id'],
					'partner_shipping_id' => (int) $customer_data['shipping_id'],
					'state'               => $odoo_order_state,
					'note'                => __( 'Woo Order Id : ', 'woo2odoo-plugin' ) . $order_ref,
					'payment_term_id'     => 1,
					// Unprefixed: keep sending the raw id exactly as v1.6.1 did.
					'origin'              => '' === Woo2Odoo_Config::origin_prefix() ? $order_id : $order_ref,
					'date_order'          => date_format( $order->get_date_created(), 'Y-m-d H:i:s' ),
				);
				if ( '' !== Woo2Odoo_Config::origin_prefix() ) {
					$order_data['client_order_ref'] = $order_ref;
				}
				$salesperson = Woo2Odoo_Config::salesperson_user_id();
				if ( $salesperson > 0 ) {
					$order_data['user_id'] = $salesperson;
				}
				$team = Woo2Odoo_Config::sales_team_id();
				if ( $team > 0 ) {
					$order_data['team_id'] = $team;
				}

				/**
				 * Filters the sale.order create values (user_id, team_id, warehouse_id,
				 * pricelist_id, ... overrides).
				 *
				 * @param array     $order_data    Values passed to sale.order create.
				 * @param \WC_Order $order         WooCommerce order.
				 * @param array     $customer_data Resolved Odoo partner ids (id, invoice_id, shipping_id, ...).
				 */
				$order_data = (array) apply_filters( 'woo2odoo_sale_order_vals', $order_data, $order, $customer_data );

				$odoo_order_id = $this->client->create_record( 'sale.order', $order_data );

				// Check if creation went ok
				if ( !$odoo_order_id ) {
					$odoo_err = $this->client->get_last_error();
					$msg      = 'No se pudo crear el pedido de venta en Odoo' . ( $odoo_err ? ": {$odoo_err}" : '' );
					$this->client->log_error( 'Failed to create order in Odoo', $order_data );
					$this->set_sync_status( (int) $order_id, 'failed', $msg, $order );
					return false;
				}
				$is_new_order = true;

				$order->update_meta_data( '_odoo_sale_order_id', $odoo_order_id );
				$order->save();

				$so_read = $this->client->execute( 'sale.order', 'read', array( array( $odoo_order_id ), array( 'name' ) ) );
				$so_name = ! empty( $so_read ) ? $so_read[0]->name : "ID {$odoo_order_id}";
				$order->add_order_note( "Woo2Odoo: Pedido de venta {$so_name} creado en Odoo." );

			} else {
				if ( $odoo_order->state !== $odoo_order_state ) {
					$this->client->log_info(
						'Order status mismatch',
						array(
							'order_id'     => $order_id,
							'order_status' => $order->get_status(),
							'odoo_status'  => $odoo_order->state,
						)
					);
				}
				if ( $odoo_order->invoice_status === 'invoiced' ) {
					$this->client->log_info(
						'Order already invoiced, cannot continue',
						array(
							'order_id' => $order_id,
						)
					);
					return true;
				}
				$odoo_order_id = $odoo_order->id;
			}
			// Add order line items
			$this->add_order_line_items( $order, $odoo_order_id, (int) $customer_data['id'] );

			// Add shipping line if applicable
			$this->add_shipping_line( $order, $odoo_order_id, (int) $customer_data['id'] );

			// Add fee lines (only when a fee product is configured; no-op otherwise)
			$this->add_fee_lines( $order, $odoo_order_id, (int) $customer_data['id'] );

			if ( ! empty( $order->get_customer_note() ) ) {
				$order_line    = array(
					'order_partner_id' => (int) $customer_data['id'],
					'order_id'         => $odoo_order_id,
					'product_uom_qty'  => false,
					'product_id'       => false,
					'display_type'     => 'line_note',
					'name'             => $order->get_customer_note(),
				);
				$order_line_id = $this->client->create_record( 'sale.order.line', $order_line );

				if ( !$order_line_id ) {
					$this->client->log_error( 'Error creating order line item in Odoo', array( 'Order Line Data' => $order_line ) );
					return false;
				}
			}

			// Create invoice in Odoo (only for new orders)
			if ( $is_new_order ) {
				$invoice_id = $this->create_invoice_for_so( $odoo_order_id, $order_id, $customer_data );

				if ( $invoice_id ) {
					// Store invoice ID on the WC order object so it survives WC's subsequent
					// save() call (which syncs wp_postmeta from the order object via HPOS backfill).
					// update_post_meta() alone gets wiped by OrdersTableDataStore::backfill_post_record().
					$order->update_meta_data( '_woo2odoo_invoice_id', $invoice_id );
					$order->save();
					$order->add_order_note( "Woo2Odoo: Boleta en borrador creada en Odoo (ID {$invoice_id})." );

					$payment_info = $this->get_payment_info_from_wc_order( $order );
					if ( $payment_info ) {
						$payment_id = $this->create_outstanding_payment( $invoice_id, (int) $customer_data['id'], $payment_info, $order );
						if ( $payment_id ) {
							$order->update_meta_data( '_woo2odoo_payment_id', $payment_id );
							$order->save();
						}
					}
				}
			}

		} catch (\Throwable $e) {
			// \Throwable (not just Exception) so PHP Errors mid-sync (e.g. a
			// DivisionByZeroError on bad line data) set status=failed instead of
			// fataling and leaving partially-created Odoo records behind.
			$this->client->log_exception( 'Odoo order_sync failed', $e );
			$this->set_sync_status( (int) $order_id, 'failed', $e->getMessage() );
			return false;
		}

		$this->set_sync_status( (int) $order_id, 'synced', '', $order );
		return true;
	}

	/**
	 * Backfill: link an OLD WC order to its already-existing Odoo Sale Order + Invoice
	 * WITHOUT creating anything in Odoo and WITHOUT a payment.
	 *
	 * For legacy orders that were reconciled manually (or by the old wc2odoo plugin):
	 * finds the sale.order by origin, records `_odoo_sale_order_id` and
	 * `_woo2odoo_invoice_id`, and marks the WC order as `synced`. No account.payment
	 * is created — reconciliation was done by hand. Idempotent and read-only on Odoo.
	 *
	 * @param int  $order_id WooCommerce order ID.
	 * @param bool $dry_run  When true, only reports what would be linked (no writes).
	 * @return array{result:string, so?:int, so_name?:string, invoice?:int, msg?:string}
	 */
	public function backfill_from_odoo( $order_id, $dry_run = false ) {
		if ( ! $this->client->authenticate() ) {
			return array( 'result' => 'error', 'msg' => 'Odoo auth failed' );
		}

		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order ) {
			return array( 'result' => 'error', 'msg' => 'Pedido WC no encontrado' );
		}

		// The Sale Order is matched by `origin` (= prefix + WC order id), which is the authoritative
		// link in Odoo. This is deliberately NOT trusting any existing `_odoo_sale_order_id`
		// meta: some testing-era orders were left with a WRONG (off-by-one) SO id, and
		// re-linking by origin corrects it. Falls back to skipped when no SO exists.
		$so = $this->client->search_read(
			'sale.order',
			array(
				array( 'origin', '=', Woo2Odoo_Config::order_ref( $order_id ) ),
				array( 'state', '!=', 'cancel' ),
			),
			array( 'id', 'name', 'state', 'invoice_ids', 'amount_total' ),
			null, 1, null,
			array( 'single' => true )
		);
		if ( ! $so ) {
			return array( 'result' => 'skipped', 'msg' => 'sin Sale Order en Odoo' );
		}

		// Pick the invoice to link. Prefer the invoice the legacy wc2odoo meta pointed to
		// (that is the one that was reconciled), as long as it belongs to this SO;
		// otherwise fall back to the SO's first linked invoice.
		$invoice_ids = isset( $so->invoice_ids ) ? array_map( 'intval', (array) $so->invoice_ids ) : array();
		$legacy_inv  = (int) $order->get_meta( '_odoo_invoice_id' );
		$invoice_id  = 0;
		if ( $legacy_inv && in_array( $legacy_inv, $invoice_ids, true ) ) {
			$invoice_id = $legacy_inv;
		} elseif ( ! empty( $invoice_ids ) ) {
			$invoice_id = $invoice_ids[0];
		}

		if ( $dry_run ) {
			return array( 'result' => 'would-link', 'so' => (int) $so->id, 'so_name' => (string) $so->name, 'invoice' => (int) $invoice_id );
		}

		$order->update_meta_data( '_odoo_sale_order_id', $so->id );
		if ( $invoice_id ) {
			$order->update_meta_data( '_woo2odoo_invoice_id', $invoice_id );
		}

		// Mark synced, NO payment (manual reconciliation).
		$order->update_meta_data( '_woo2odoo_sync_status', 'synced' );
		$order->update_meta_data( '_woo2odoo_sync_date', current_time( 'mysql' ) );
		$order->delete_meta_data( '_woo2odoo_sync_error' );
		$order->add_order_note(
			"Woo2Odoo backfill: vinculado a Sale Order {$so->name} (ID {$so->id})"
			. ( $invoice_id ? " y boleta ID {$invoice_id}" : '' )
			. " existentes en Odoo. Marcado como sincronizado SIN crear pago (conciliación manual)."
		);
		$order->save();

		return array( 'result' => 'linked', 'so' => (int) $so->id, 'so_name' => (string) $so->name, 'invoice' => (int) $invoice_id );
	}

	/**
	 * Create a Odoo Invoice.
	 *
	 * @param \WC_Order $order order from WooCommerce.
	 * @param array     $customer_data from get_customer_data().
	 * 
	 * @return bool|int $invoice_id return invoice id if created successfully else false.
	 * 
	 */
	/**
	 * Create an invoice (account.move) in Odoo for a given sale.order.
	 * Called after order_sync creates the SO. Invoice is left in draft state.
	 *
	 * @param int   $odoo_order_id Odoo sale.order ID.
	 * @param int   $wc_order_id   WooCommerce order ID (for logging/origin).
	 * @param array $customer_data From get_customer_data(): keys id, invoice_id, shipping_id.
	 * @return int|false Invoice ID or false on failure.
	 */
	private function create_invoice_for_so( $odoo_order_id, $wc_order_id, $customer_data ) {
		// Get SO details to use as invoice origin
		$so = $this->client->search_read(
			'sale.order',
			array( array( 'id', '=', $odoo_order_id ) ),
			array( 'id', 'name', 'date_order' ),
			null, 1, null,
			array( 'single' => true )
		);
		$order_ref = Woo2Odoo_Config::order_ref( $wc_order_id );
		$so_name   = $so ? $so->name : "WC#$order_ref";

		// Get journal from plugin export settings (falls back to journal 9)
		$export_settings = get_option( 'Woo2Odoo-plugin-export', array() );
		$journal_id      = isset( $export_settings['invoiceJournal'] ) ? (int) $export_settings['invoiceJournal'] : 9;

		// Determine document type: (33) Factura when the order requires one, else (39) Boleta.
		// Legacy fiscal source (default): always the ORDER meta _billing_invoice_type, as in
		// v1.6.1. order_first: the same resolved fiscal data the partner was built from.
		if ( Woo2Odoo_Config::FISCAL_SOURCE_LEGACY === Woo2Odoo_Config::fiscal_source() || ! isset( $customer_data['requires_factura'] ) ) {
			$wc_order         = wc_get_order( $wc_order_id );
			$requires_factura = $wc_order && $wc_order->get_meta( '_billing_invoice_type' ) === '1';
		} else {
			$requires_factura = (bool) $customer_data['requires_factura'];
		}
		$latam_document_type_id  = $requires_factura ? 1 : 5;

		// Payment reference: WC order number (set before action_post so Odoo doesn't replace it with invoice name)
		$payment_reference = 'WC#' . $order_ref;

		// Terms & conditions: use configured URL if set, otherwise clear Odoo's default
		$terms_url = isset( $export_settings['invoice_terms_url'] ) ? trim( $export_settings['invoice_terms_url'] ) : '';
		$narration = $terms_url
			? '<p>Términos y condiciones: <a href="' . esc_url( $terms_url ) . '">' . esc_html( $terms_url ) . '</a></p>'
			: '';

		// Create account.move header (draft invoice).
		// partner_id must be the commercial master (not the invoice-address child).
		// Odoo's l10n_cl uses commercial_partner_id for the legal document — using a child
		// causes the boleta/factura to appear under the wrong account.
		$invoice_id = $this->client->create_record( 'account.move', array(
			'move_type'                    => 'out_invoice',
			'partner_id'                   => (int) $customer_data['id'],
			'partner_shipping_id'          => (int) $customer_data['shipping_id'],
			'invoice_origin'               => $so_name,
			'journal_id'                   => $journal_id,
			'invoice_date'                 => date( 'Y-m-d' ),
			'currency_id'                  => 44, // CLP
			'l10n_latam_document_type_id'  => $latam_document_type_id,
			'payment_reference'            => $payment_reference,
			'narration'                    => $narration,
		) );

		if ( !$invoice_id ) {
			$this->client->log_error( 'Failed to create invoice for SO', array( 'so_id' => $odoo_order_id, 'wc_order_id' => $wc_order_id ) );
			return false;
		}

		// Get SO lines to create invoice lines
		$so_lines = $this->client->search_read(
			'sale.order.line',
			array( array( 'order_id', '=', $odoo_order_id ) ),
			array( 'id', 'product_id', 'product_uom_qty', 'price_unit', 'display_type', 'name' ),
			null, null, null
		);

		if ( $so_lines ) {
			foreach ( $so_lines as $line ) {
				// Skip section/note display lines
				if ( !empty( $line->display_type ) ) {
					continue;
				}
				if ( empty( $line->product_id ) ) {
					continue;
				}
				$this->client->create_record( 'account.move.line', array(
					'move_id'       => $invoice_id,
					'product_id'    => (int) $line->product_id[0],
					'quantity'      => $line->product_uom_qty,
					'price_unit'    => $line->price_unit,
					'sale_line_ids' => array( array( 6, 0, array( (int) $line->id ) ) ),
				) );
			}
		}

		$this->client->log_info( 'Invoice created in Odoo (draft)', array(
			'invoice_id'   => $invoice_id,
			'so_id'        => $odoo_order_id,
			'wc_order_id'  => $wc_order_id,
		) );
		return $invoice_id;
	}


	/**
	 * Create_invoice description.
	 *
	 * @param  [array] $odoo_customer [customer ids array].
	 * @param  [int]   $odoo_order_id    [order id].
	 *
	 * @return [int]                   [invoice Id]
	 */
	public function create_invoice_data( $odoo_customer, $odoo_order_id, $order_total ) {
		$odoo_api = $this->get_odoo_api();
		$order    = $odoo_api->fetch_record_by_id( 'sale.order', array( $odoo_order_id ), array( 'id', 'name', 'date_order' ) );
		$odoo_api->add_log( 'Preparing invoice data for order: ' . print_r( $order, true ) );
		$data              = array(
			'partner_id'               => (int) $odoo_customer['id'],
			'invoice_origin'           => $order['name'],
			'state'                    => 'draft',
			'type_name'                => 'Invoice',
			'invoice_payment_term_id'  => 1,
			'partner_shipping_id'      => (int) $odoo_customer['shipping_id'],
			'invoice_date'             => gmdate( 'Y-m-d', strtotime( $order['date_order'] ) ),
			'invoice_date_due'         => gmdate( 'Y-m-d', strtotime( $order['date_order'] ) ),
			'invoice_cash_rounding_id' => 1,
			// Rounding CLP.
			'currency_id'              => 44,
		);

		if ( 0 < $order_total) {
			$data['journal_id'] = $this->odoo_settings['invoiceJournal'];
		}
		else {
			$data['journal_id'] = 19;
		}

		$data['move_type']  = 'out_invoice';
		$odoo_api->add_log( 'Invoice data: ' . print_r( $data, true ) );
		return $data;
	}

	/**
	 * Add shipping line to the order in Odoo
	 *
	 * @param WC_Order $order
	 * @param int $odoo_order
	 * @param int $customer_id
	 *
	 * @return bool true if the shipping line was added successfully
	 */
	private function add_shipping_line( $order, $odoo_order, $customer_id ) {

		$retval = true;

		if ( $order->get_shipping_total() > 0 ) {
			// Shipping product: setting shipping_product_id, falling back to the historical id 1229.
			$shipping_product_id = Woo2Odoo_Config::shipping_product_id();

			// Search and validate if the shipping line already exists
			$shipping_line = $this->client->search_read(
				'sale.order.line',
				array(
					array( 'order_id', '=', $odoo_order ),
					array( 'product_id', '=', $shipping_product_id ),
				),
				array( 'id' ),
				null,
				1,
				null,
				array( 'single' => true )
			);

			$shipping_data = array(
				'order_partner_id' => $customer_id,
				'order_id'         => $odoo_order,
				'product_id'       => $shipping_product_id,
				'product_uom_qty'  => 1,
				'price_unit'       => $this->shipping_net_amount( $order ),
			);

			if ( $shipping_line ) {
				if (!$this->client->update_record( 'sale.order.line', $shipping_line->id, $shipping_data )) {
					$this->client->log_error( 'Error updating shipping line in Odoo', array( 'Shipping Line Data' => $shipping_data ) );
					$retval = false;
				}
			} elseif (!$this->client->create_record( 'sale.order.line', $shipping_data )) {
					$this->client->log_error( 'Error creating shipping line in Odoo', array( 'Shipping Line Data' => $shipping_data ) );
					$retval = false;
			}
		}

		return $retval;
	}

	/**
	 * Net (tax-exclusive) shipping amount sent to Odoo, which applies IVA on its own.
	 *
	 * - WC reports a separate shipping tax (get_shipping_tax() > 0): the shipping
	 *   total is already net, send it as is.
	 * - No separate shipping tax (the B2C setup): the shipping total is the
	 *   IVA-inclusive price, so divide by 1.19, exactly as v1.5.2+ did.
	 *
	 * @param \WC_Order $order WooCommerce order.
	 * @return float
	 */
	public function shipping_net_amount( $order ): float {
		$shipping_total = $order->get_shipping_total();
		if ( (float) $order->get_shipping_tax() > 0 ) {
			return round( (float) $shipping_total, 2 );
		}
		return round( $shipping_total / 1.19, 2 );
	}

	/**
	 * Resolve the Odoo product id configured for fee lines (setting fee_product:
	 * a numeric product id, or a SKU looked up as product.product default_code).
	 *
	 * @return int 0 when not configured or not found.
	 */
	private function resolve_fee_product_id(): int {
		$configured = Woo2Odoo_Config::fee_product();
		if ( '' === $configured ) {
			return 0;
		}
		if ( ctype_digit( $configured ) ) {
			return (int) $configured;
		}
		$product = $this->client->search_read(
			'product.product',
			array( array( 'default_code', '=', $configured ) ),
			array( 'id' ),
			null,
			1,
			null,
			array( 'single' => true, 'cache' => true )
		);
		return $product ? (int) $product->id : 0;
	}

	/**
	 * Send WC fee items (e.g. a payment-method surcharge) as lines of the
	 * configured Odoo service product. No-op when no fee product is configured,
	 * which is the historical behaviour (fees were ignored).
	 *
	 * Price = the fee's net total (WC_Order_Item_Fee::get_total() excludes tax);
	 * IVA is applied when the fee itself carries tax, like product lines.
	 *
	 * @param \WC_Order $order       WooCommerce order.
	 * @param int       $odoo_order  Odoo sale.order id.
	 * @param int       $customer_id Odoo partner id.
	 * @return bool True when every fee line was written (or nothing to do).
	 */
	public function add_fee_lines( $order, $odoo_order, $customer_id ) {
		if ( '' === Woo2Odoo_Config::fee_product() ) {
			return true;
		}
		$fees = $order->get_fees();
		if ( empty( $fees ) ) {
			return true;
		}

		$product_id = $this->resolve_fee_product_id();
		if ( ! $product_id ) {
			$msg = 'Producto de recargos (fee) configurado no encontrado en Odoo: ' . Woo2Odoo_Config::fee_product();
			$this->client->log_error( 'Fee product not found in Odoo', array( 'fee_product' => Woo2Odoo_Config::fee_product() ) );
			$order->add_order_note( "Woo2Odoo: {$msg}. Los recargos no se enviaron." );
			return false;
		}

		$all_success = true;
		foreach ( $fees as $fee ) {
			$net = round( (float) $fee->get_total(), 2 );
			if ( 0.0 === $net ) {
				continue;
			}
			$line_data = array(
				'order_partner_id' => $customer_id,
				'order_id'         => $odoo_order,
				'product_id'       => $product_id,
				'product_uom_qty'  => 1,
				'price_unit'       => $net,
				'name'             => (string) $fee->get_name(),
				'tax_id'           => abs( (float) $fee->get_total_tax() ) > 0
					? array( array( 6, 0, array( 3 ) ) ) // IVA, same hardcoded tax id as product lines
					: array( array( 6, 0, array() ) ),
			);

			$existing = $this->client->search_read(
				'sale.order.line',
				array(
					array( 'order_id', '=', $odoo_order ),
					array( 'product_id', '=', $product_id ),
					array( 'name', '=', $line_data['name'] ),
				),
				array( 'id' ),
				null,
				1,
				null,
				array( 'single' => true )
			);
			$ok = $existing
				? $this->client->update_record( 'sale.order.line', (int) $existing->id, $line_data )
				: $this->client->create_record( 'sale.order.line', $line_data );
			if ( ! $ok ) {
				$this->client->log_error( 'Error writing fee line in Odoo', array( 'Fee Line Data' => $line_data ) );
				$all_success = false;
			}
		}
		return $all_success;
	}

	/**
	 * Fiscal data of the buyer: invoice type, RUTs, giro and razón social.
	 *
	 * Sources:
	 *  - ORDER meta (what the checkout wrote for THIS order; b2b uses the same keys):
	 *      _billing_invoice_type, _wc_other/pinkmask/rut_empresa, _wc_other/pinkmask/rut_personal,
	 *      _wc_other/pinkmask/giro, _wc_other/pinkmask/razon_social (or billing company), _billing_rut
	 *  - USER meta (the buyer's account profile):
	 *      billing_invoice_type, billing_rut_empresa, billing_rut_personal, billing_giro,
	 *      billing_company, billing_rut
	 *
	 * fiscal_source = legacy (default, v1.6.1 behaviour): logged-in buyer -> user meta
	 * only; guest -> order meta only. fiscal_source = order_first: order meta per field,
	 * falling back to user meta when the order has no value. For the invoice type, the
	 * order wins whenever it stores the key at all (an empty value means boleta).
	 *
	 * Values are returned raw; callers apply the same fallbacks as before
	 * (legacy _billing_rut, default giro, contact name as razón social).
	 *
	 * @param \WC_Order          $order WooCommerce order.
	 * @param \WP_User|false|null $user  Buyer account, if any.
	 * @return array{invoice_type:string, rut_empresa:string, rut_personal:string, giro:string, razon_social:string, legacy_rut:string}
	 */
	public function get_fiscal_data( $order, $user = null ): array {
		$from_order = array(
			'invoice_type' => (string) $order->get_meta( '_billing_invoice_type' ),
			'rut_empresa'  => (string) $order->get_meta( '_wc_other/pinkmask/rut_empresa' ),
			'rut_personal' => (string) $order->get_meta( '_wc_other/pinkmask/rut_personal' ),
			'giro'         => (string) $order->get_meta( '_wc_other/pinkmask/giro' ),
			'razon_social' => (string) $order->get_billing_company(),
			'legacy_rut'   => (string) $order->get_meta( '_billing_rut' ),
		);

		$order_first = Woo2Odoo_Config::FISCAL_SOURCE_ORDER_FIRST === Woo2Odoo_Config::fiscal_source();
		if ( $order_first ) {
			// The b2b checkout stores the razón social explicitly; prefer it over billing company.
			$order_razon = (string) $order->get_meta( '_wc_other/pinkmask/razon_social' );
			if ( '' !== $order_razon ) {
				$from_order['razon_social'] = $order_razon;
			}
			if ( '' === $from_order['invoice_type'] && 'factura' === (string) $order->get_meta( '_wc_other/pinkmask/tipo_documento' ) ) {
				$from_order['invoice_type'] = '1';
			}
		}

		if ( ! $user ) {
			return $from_order;
		}

		$from_user = array(
			'invoice_type' => (string) get_user_meta( $user->ID, 'billing_invoice_type', true ),
			'rut_empresa'  => (string) get_user_meta( $user->ID, 'billing_rut_empresa', true ),
			'rut_personal' => (string) get_user_meta( $user->ID, 'billing_rut_personal', true ),
			'giro'         => (string) get_user_meta( $user->ID, 'billing_giro', true ),
			'razon_social' => (string) get_user_meta( $user->ID, 'billing_company', true ),
			'legacy_rut'   => (string) get_user_meta( $user->ID, 'billing_rut', true ),
		);

		if ( ! $order_first ) {
			return $from_user;
		}

		$merged = array();
		foreach ( $from_order as $key => $value ) {
			$merged[ $key ] = '' !== $value ? $value : $from_user[ $key ];
		}
		// The order's own choice wins whenever the checkout recorded one, even when it is
		// empty (= boleta): an account profile saying "factura" must not override it.
		if ( $this->order_has_meta( $order, '_billing_invoice_type' ) || $this->order_has_meta( $order, '_wc_other/pinkmask/tipo_documento' ) ) {
			$merged['invoice_type'] = $from_order['invoice_type'];
		}
		return $merged;
	}

	/**
	 * Whether the order stores a meta key at all (even with an empty value).
	 *
	 * @param \WC_Order $order WooCommerce order.
	 * @param string    $key   Meta key.
	 * @return bool
	 */
	private function order_has_meta( $order, string $key ): bool {
		if ( method_exists( $order, 'meta_exists' ) ) {
			return (bool) $order->meta_exists( $key );
		}
		return '' !== (string) $order->get_meta( $key );
	}

	/**
	 * Find an existing Odoo partner by RUT (setting partner_match_rut).
	 *
	 * Factura: a company (is_company=True) with that RUT; boleta: a top-level
	 * person. Returns the partner's commercial partner id, or 0 when no match.
	 *
	 * @param array $customer Resolved customer data (see get_customer_data()).
	 * @return int
	 */
	private function find_partner_by_rut( array $customer ): int {
		$requires_factura = ! empty( $customer['requires_factura'] );
		$raw              = $requires_factura
			? ( $customer['rut_empresa'] ?: $customer['legacy_rut'] )
			: ( $customer['rut_personal'] ?: $customer['legacy_rut'] );
		$rut              = $this->format_rut( $raw );
		if ( strlen( $rut ) < 3 ) {
			return 0;
		}
		// Odoo may store the vat as typed (12345678-9), with dots or with the CL prefix.
		$body     = substr( $rut, 0, -2 );
		$dotted   = number_format( (int) $body, 0, ',', '.' ) . substr( $rut, -2 );
		$variants = array_values( array_unique( array( $rut, $dotted, 'CL' . str_replace( '-', '', $rut ) ) ) );

		$partner = $this->client->search_read(
			'res.partner',
			array(
				array( 'vat', 'in', $variants ),
				array( 'parent_id', '=', false ),
				array( 'is_company', '=', $requires_factura ),
			),
			array( 'id', 'commercial_partner_id' ),
			null,
			1,
			'id asc',
			array( 'single' => true )
		);
		if ( ! $partner ) {
			return 0;
		}
		if ( ! empty( $partner->commercial_partner_id ) && is_array( $partner->commercial_partner_id ) ) {
			return (int) $partner->commercial_partner_id[0];
		}
		return (int) $partner->id;
	}

	/**
	 * Manage Customer Data.
	 *
	 * @param WC_Order $order order objects data.
	 *
	 * @return array|false $customer_data return customer data or false if error is found
	 */
	public function get_customer_data( $order ) {
		if ( !$this->client->authenticate() ) {
			return false;
		}

		$customer_data         = array();
		$billing_address_order = $order->get_address( 'billing' );
		$user                  = $order->get_user();

		if ( $user ) {
			$email = $user->user_email;
		} else {
			$email = $billing_address_order['email'];
		}

		if ( empty( $email ) ) {
			$this->last_customer_error_detail = 'el pedido no tiene email de facturación';
			$this->client->log_error( 'get_customer_data: missing billing email', array( 'order_id' => $order->get_id() ) );
			return false;
		}

		// Resolve the fiscal data once (fiscal_source setting) and let integrators adjust it.
		$customer = array_merge(
			array(
				'email'   => $email,
				'user_id' => $user ? (int) $user->ID : 0,
			),
			$this->get_fiscal_data( $order, $user )
		);
		$customer['requires_factura'] = '1' === $customer['invoice_type'];

		/**
		 * Filters the buyer data used to find/create the Odoo partner.
		 *
		 * @param array               $customer email, user_id, invoice_type, requires_factura,
		 *                                      rut_empresa, rut_personal, giro, razon_social, legacy_rut.
		 * @param \WC_Order           $order    WooCommerce order.
		 * @param \WP_User|false|null $user     Buyer account, if any.
		 */
		$customer = (array) apply_filters( 'woo2odoo_customer_data', $customer, $order, $user );
		$email    = (string) $customer['email'];

		// Determine whether this order requires a company (factura) or person (boleta) partner
		// so the Odoo search only returns a partner of the correct is_company type.
		// A boleta order must never reuse a company partner from a prior factura order.
		$requiere_factura = (bool) $customer['requires_factura'];

		/**
		 * Lets an integrator supply the Odoo partner id explicitly (e.g. a B2B account
		 * linked to a known commercial partner). Checked before any search or creation.
		 *
		 * @param int|null  $partner_id Null to let the plugin resolve it.
		 * @param \WC_Order $order      WooCommerce order.
		 * @param array     $customer   Resolved buyer data (see woo2odoo_customer_data).
		 */
		$explicit_partner = apply_filters( 'woo2odoo_partner_id', null, $order, $customer );
		$rut_partner      = 0;
		if ( ! ( is_numeric( $explicit_partner ) && (int) $explicit_partner > 0 ) && Woo2Odoo_Config::partner_match_by_rut() ) {
			$rut_partner = $this->find_partner_by_rut( $customer );
		}

		if ( is_numeric( $explicit_partner ) && (int) $explicit_partner > 0 ) {
			$customer_id = (int) $explicit_partner;
		} elseif ( $rut_partner > 0 ) {
			$customer_id = $rut_partner;
		} else {
			$customer_id = 0;
		}

		if ( $customer_id > 0 ) {
			$customer_data['id']               = $customer_id;
			$customer_data['requires_factura'] = $requiere_factura;
			$customer_data['invoice_id']       = $this->get_or_create_address( 'invoice', $billing_address_order, $customer_id );
			$shipping_address_order            = $order->get_address( 'shipping' );
			if ( empty( $shipping_address_order['address_1'] ) && empty( $shipping_address_order['city'] ) ) {
				$shipping_address_order = $billing_address_order;
			}
			$customer_data['shipping_id'] = $this->get_or_create_address( 'delivery', $shipping_address_order, $customer_id );
			return $customer_data;
		}

		if ( $email ) {
			$customer_id = $this->client->search_read(
				'res.partner',
				array(
					array(
						'email',
						'=',
						$email,
					),
					array(
						'type',
						'=',
						'contact',
					),
					array( 'is_company', '=', $requiere_factura ),
				),
				array( 'id' ),
				null,
				1,
				null,
				array( 'single' => true )
			);

			// If user not exists in Odoo then Create New Customer in odoo.
			if ( empty( $customer_id ) || false === $customer_id ) {
				$this->client->log_info( 'User not found in Odoo, creating new', array( 'User Email' => $email ) );
				// Registered users build the partner from WP_User + user meta. Guest
				// orders have no WP_User ($order->get_user() === false), so build the
				// partner from the order's billing address instead. Without this,
				// guest checkouts fail with "Customer data is empty" and never sync.
				$customer_id = $user
					? $this->create_or_update_customer( $user, null, $customer )
					: $this->create_customer_from_order( $order, null, $customer );
			} else {
				// Remove std class object from the result to match the create return value.
				$customer_id = (int) $customer_id->id;
			}

			if ( is_numeric( $customer_id ) ) {
				$customer_data['id']               = $customer_id;
				$customer_data['requires_factura'] = $requiere_factura;
				$customer_data['invoice_id']  = $this->get_or_create_address( 'invoice', $billing_address_order, $customer_id );
				$shipping_address_order = $order->get_address( 'shipping' );
				// Fall back to billing address if shipping is empty (e.g. "ship to same address")
				if ( empty( $shipping_address_order['address_1'] ) && empty( $shipping_address_order['city'] ) ) {
					$shipping_address_order = $billing_address_order;
				}
				$customer_data['shipping_id'] = $this->get_or_create_address( 'delivery', $shipping_address_order, $customer_id );
			}
		}

		return $customer_data;
	}

	/**
	 * Create or update customer in Odoo from a registered WP user.
	 *
	 * Boleta: creates person partner (is_company=False) with RUT Personal.
	 * Factura: creates company partner (is_company=True) + contact child.
	 * Falls back to legacy billing_rut meta for pre-migration users.
	 *
	 * @param WP_User    $customer_data WP user object.
	 * @param int|null   $customer_id   Existing Odoo partner id to update, or null to create.
	 * @param array|null $fiscal        Resolved fiscal data (get_customer_data()); null = user meta.
	 */
	public function create_or_update_customer( $customer_data, $customer_id, ?array $fiscal = null ) {

		if ( ! $customer_data ) {
			$this->client->log_error( 'Error creating customer in Odoo', array( 'msg' => 'Customer data is empty' ) );
			return false;
		}

		$all_meta     = get_user_meta( $customer_data->ID ) ?: array();
		$meta         = function ( $key ) use ( $all_meta ) {
			return isset( $all_meta[ $key ][0] ) ? $all_meta[ $key ][0] : '';
		};
		if ( null === $fiscal ) {
			$fiscal = array(
				'invoice_type' => (string) $meta( 'billing_invoice_type' ),
				'rut_empresa'  => (string) $meta( 'billing_rut_empresa' ),
				'rut_personal' => (string) $meta( 'billing_rut_personal' ),
				'giro'         => (string) $meta( 'billing_giro' ),
				'razon_social' => (string) $meta( 'billing_company' ),
				'legacy_rut'   => (string) $meta( 'billing_rut' ),
			);
		}

		$billing_state   = $meta( 'billing_state' );
		$billing_country = $meta( 'billing_country' ) ?: 'CL';
		$state_county    = $this->get_state_and_country_codes( $billing_state, $billing_country );

		$first_name = trim( get_user_meta( $customer_data->ID, 'first_name', true ) ) ?: trim( $meta( 'billing_first_name' ) );
		$last_name  = trim( get_user_meta( $customer_data->ID, 'last_name', true ) ) ?: trim( $meta( 'billing_last_name' ) );
		$contact_name = trim( $first_name . ' ' . $last_name ) ?: $customer_data->display_name ?: $customer_data->user_login;

		$requiere_factura = isset( $fiscal['requires_factura'] )
			? (bool) $fiscal['requires_factura']
			: ( $fiscal['invoice_type'] ?? '' ) === '1';

		if ( $requiere_factura ) {
			// Factura: company (is_company=True) + contact child.
			$rut_empresa  = $fiscal['rut_empresa'] ?: $fiscal['legacy_rut']; // fallback legacy
			$giro         = $fiscal['giro'] ?: 'Manicurista';
			$razon_social = $fiscal['razon_social'] ?: $contact_name;

			$company_data = array(
				'name'                              => $razon_social,
				'display_name'                      => $razon_social,
				'email'                             => $customer_data->user_email,
				'is_company'                        => true,
				'customer_rank'                     => 1,
				'type'                              => 'contact',
				'phone'                             => $meta( 'billing_phone' ),
				'street'                            => $meta( 'billing_address_1' ),
				'city'                              => $meta( 'billing_city' ),
				'state_id'                          => $state_county['state'],
				'country_id'                        => $state_county['country'],
				'zip'                               => $meta( 'billing_postcode' ),
				'l10n_latam_identification_type_id' => 4,
				'vat'                               => $this->format_rut( $rut_empresa ),
				'l10n_cl_sii_taxpayer_type'         => '1',
				'l10n_cl_dte_email'                 => $meta( 'billing_email' ) ?: $customer_data->user_email,
				'l10n_cl_activity_description'      => $giro,
			);

			$company_id = $customer_id
				? $this->client->update_record( 'res.partner', $customer_id, $company_data )
				: $this->client->create_record( 'res.partner', $company_data );

			if ( ! $company_id ) {
				$this->last_customer_error_detail = 'no se pudo crear la empresa en Odoo';
				return false;
			}

			// Contact child (person linked to the company).
			$rut_personal = (string) $fiscal['rut_personal'];
			$contact_data = array(
				'name'                              => $contact_name,
				'email'                             => $customer_data->user_email,
				'type'                              => 'contact',
				'parent_id'                         => (int) $company_id,
				'customer_rank'                     => 0,
				'l10n_latam_identification_type_id' => 4,
				'l10n_cl_sii_taxpayer_type'         => '1',
			);
			if ( $rut_personal !== '' ) {
				$contact_data['vat'] = $this->format_rut( $rut_personal );
			}
			$this->client->create_record( 'res.partner', $contact_data );

			return $company_id;

		} else {
			// Boleta: single person partner (is_company=False).
			$rut_personal = $fiscal['rut_personal'] ?: $fiscal['legacy_rut']; // fallback legacy
			$giro         = $fiscal['giro'] ?: 'Manicurista';

			$data = array(
				'name'                              => $contact_name,
				'display_name'                      => $contact_name,
				'email'                             => $customer_data->user_email,
				'is_company'                        => false,
				'customer_rank'                     => 1,
				'type'                              => 'contact',
				'phone'                             => $meta( 'billing_phone' ),
				'street'                            => $meta( 'billing_address_1' ),
				'city'                              => $meta( 'billing_city' ),
				'state_id'                          => $state_county['state'],
				'country_id'                        => $state_county['country'],
				'zip'                               => $meta( 'billing_postcode' ),
				'l10n_latam_identification_type_id' => 4,
				'vat'                               => $this->format_rut( $rut_personal ),
				'l10n_cl_sii_taxpayer_type'         => '1',
				'l10n_cl_dte_email'                 => $meta( 'billing_email' ) ?: $customer_data->user_email,
				'l10n_cl_activity_description'      => $giro,
			);

			$response = $customer_id
				? $this->client->update_record( 'res.partner', $customer_id, $data )
				: $this->client->create_record( 'res.partner', $data );

			return $response;
		}
	}

	/**
	 * Create (or update) an Odoo partner from a guest order's billing address.
	 *
	 * Boleta: creates a person partner (is_company=False) with RUT Personal.
	 * Factura: creates a company partner (is_company=True) + a contact child.
	 * Returns the company ID for factura, person ID for boleta.
	 *
	 * @param WC_Order   $order       The guest order.
	 * @param int|null   $customer_id Existing Odoo partner id to update, or null to create.
	 * @param array|null $fiscal      Resolved fiscal data (get_customer_data()); null = order meta.
	 */
	public function create_customer_from_order( $order, $customer_id, ?array $fiscal = null ) {

		$billing = $order->get_address( 'billing' );

		if ( empty( $billing['email'] ) ) {
			$this->last_customer_error_detail = 'el pedido no tiene email de facturación';
			$this->client->log_error( 'Error creating customer in Odoo', array( 'msg' => 'Guest order has no billing email' ) );
			return false;
		}

		$billing_state   = isset( $billing['state'] ) ? $billing['state'] : '';
		$billing_country = ! empty( $billing['country'] ) ? $billing['country'] : 'CL';
		$state_county    = $this->get_state_and_country_codes( $billing_state, $billing_country );

		$contact_name = trim( $billing['first_name'] . ' ' . $billing['last_name'] );
		if ( empty( $contact_name ) ) {
			$contact_name = $billing['email'];
		}

		if ( null === $fiscal ) {
			$fiscal = $this->get_fiscal_data( $order, null );
		}
		$requiere_factura = isset( $fiscal['requires_factura'] )
			? (bool) $fiscal['requires_factura']
			: ( $fiscal['invoice_type'] ?? '' ) === '1';

		if ( $requiere_factura ) {
			// Factura: company (is_company=True) + contact child.
			$rut_empresa  = (string) $fiscal['rut_empresa'];
			if ( empty( $rut_empresa ) ) {
				$rut_empresa = (string) $fiscal['legacy_rut']; // legacy fallback
			}
			$giro         = (string) $fiscal['giro'];
			if ( empty( $giro ) ) {
				$giro = 'Manicurista';
			}
			$razon_social = $fiscal['razon_social'];
			if ( empty( $razon_social ) ) {
				$razon_social = $contact_name; // last resort
			}

			$company_data = array(
				'name'                              => $razon_social,
				'display_name'                      => $razon_social,
				'email'                             => $billing['email'],
				'is_company'                        => true,
				'customer_rank'                     => 1,
				'type'                              => 'contact',
				'phone'                             => $billing['phone'] ?? '',
				'street'                            => $billing['address_1'] ?? '',
				'city'                              => $billing['city'] ?? '',
				'state_id'                          => $state_county['state'],
				'country_id'                        => $state_county['country'],
				'zip'                               => $billing['postcode'] ?? '',
				'l10n_latam_identification_type_id' => 4,
				'vat'                               => $this->format_rut( $rut_empresa ),
				'l10n_cl_sii_taxpayer_type'         => '1',
				'l10n_cl_dte_email'                 => $billing['email'],
				'l10n_cl_activity_description'      => $giro,
			);

			$company_id = $customer_id
				? $this->client->update_record( 'res.partner', $customer_id, $company_data )
				: $this->client->create_record( 'res.partner', $company_data );

			if ( ! $company_id ) {
				$this->last_customer_error_detail = 'no se pudo crear la empresa en Odoo';
				return false;
			}

			// Contact child (person linked to the company).
			$rut_personal = (string) $fiscal['rut_personal'];
			$contact_data = array(
				'name'                              => $contact_name,
				'email'                             => $billing['email'],
				'type'                              => 'contact',
				'parent_id'                         => (int) $company_id,
				'customer_rank'                     => 0,
				'l10n_latam_identification_type_id' => 4,
				'l10n_cl_sii_taxpayer_type'         => '1',
			);
			if ( $rut_personal !== '' ) {
				$contact_data['vat'] = $this->format_rut( $rut_personal );
			}
			$contact_id = $this->client->create_record( 'res.partner', $contact_data );

			// Store Odoo partner/contact IDs on the order for future bidirectional sync.
			$order->update_meta_data( '_odoo_partner_id', $company_id );
			if ( $contact_id ) {
				$order->update_meta_data( '_odoo_contact_id', $contact_id );
			}
			$order->save();

			return $company_id; // sale.order.partner_id must be the company for factura

		} else {
			// Boleta: single person partner (is_company=False).
			$rut_personal = (string) $fiscal['rut_personal'];
			if ( empty( $rut_personal ) ) {
				$rut_personal = (string) $fiscal['legacy_rut']; // legacy fallback
			}
			// Guest boleta partners always used the default giro; order_first honours the order's.
			$guest_giro = Woo2Odoo_Config::FISCAL_SOURCE_ORDER_FIRST === Woo2Odoo_Config::fiscal_source() && '' !== (string) $fiscal['giro']
				? (string) $fiscal['giro']
				: 'Manicurista';

			$data = array(
				'name'                              => $contact_name,
				'display_name'                      => $contact_name,
				'email'                             => $billing['email'],
				'is_company'                        => false,
				'customer_rank'                     => 1,
				'type'                              => 'contact',
				'phone'                             => $billing['phone'] ?? '',
				'street'                            => $billing['address_1'] ?? '',
				'city'                              => $billing['city'] ?? '',
				'state_id'                          => $state_county['state'],
				'country_id'                        => $state_county['country'],
				'zip'                               => $billing['postcode'] ?? '',
				'l10n_latam_identification_type_id' => 4,
				'vat'                               => $this->format_rut( $rut_personal ),
				'l10n_cl_sii_taxpayer_type'         => '1',
				'l10n_cl_dte_email'                 => $billing['email'],
				'l10n_cl_activity_description'      => $guest_giro,
			);

			$partner_id = $customer_id
				? $this->client->update_record( 'res.partner', $customer_id, $data )
				: $this->client->create_record( 'res.partner', $data );

			if ( $partner_id ) {
				$order->update_meta_data( '_odoo_partner_id', $partner_id );
				$order->save();
			}

			return $partner_id;
		}
	}

	public function format_rut( $rut ) {
		// Keep digits AND the check digit K (uppercased). The previous version stripped
		// everything non-numeric, which turned a valid K-ending RUT (e.g. 14501736-K,
		// ~9% of Chilean RUTs) into a different, wrong RUT (14501736 → 1450173-6).
		$rut = strtoupper( preg_replace( '/[^0-9kK]/', '', (string) $rut ) );

		if ( strlen( $rut ) < 2 ) {
			return $rut; // too short to split into body + check digit
		}

		// The check digit is the last char (0-9 or K); the body is digits only.
		$dv   = substr( $rut, -1 );
		$body = preg_replace( '/[^0-9]/', '', substr( $rut, 0, -1 ) );

		$formatted_rut = $body . '-' . $dv;

		return $formatted_rut;
	}

	/**
	 * Get the state ID based on the state code and country code.
	 *
	 * @param string $state_code The state code.
	 * @param string $country_code The country code.
	 * @return array The state ID.
	 */
	public function get_state_and_country_codes( $state_code, $country_code ) {
		if ( !$this->client->authenticate() ) {
			return false;
		}
		$state_codes = array();

		$country = $this->client->search_read( 'res.country', array( array( 'code', '=', $country_code ) ), array( 'id' ), null, 1, null, array( 'single' => true, 'cache' => true ) );
		if ( $country ) {
			$state_codes['country'] = $country->id;

			if ( 'Región Metropolitana de Santiago' === $state_code ) {
				$state_code = 'Metropolitana';
			}
			$states = $this->client->search_read( 'res.country.state', array( array( 'name', 'like', "%{$state_code}%" ), array( 'country_id', '=', $country->id ) ), array( 'id' ), null, 1, null, array( 'single' => true, 'cache' => true ) );
			if ( $states ) {
				$state_codes['state'] = $states->id;
			} else {
				$state_codes['state'] = false;
			}
		} else {
			$state_codes['country'] = false;
			$state_codes['state']   = false;
		}

		return $state_codes;
	}

	public function prepare_order_data( $order ) {
		$order_data          = $order->get_data();
		$order_lines         = $order->get_items();
		$order_data['lines'] = array();
		foreach ($order_lines as $line) {
			$order_data['lines'][] = $line->get_data();
		}
		return $order_data;
	}

	public function get_or_create_address( $type, $address_order, $customer_id ) {
		if ( !$this->client->authenticate() ) {
			return false;
		}
		$is_new_address = true;
		$odoo_address   = $this->client->search_read(
			'res.partner',
			array(
				array( 'parent_id', '=', $customer_id ),
				array( 'type', '=', $type ),
				array( 'street', '=ilike', $address_order['address_1'] ),
				array( 'zip', '=', $address_order['postcode'] ),
			),
			array( 'id' ),
			null,
			1,
			null,
			array( 'single' => true )
		);
		if ( $odoo_address ) {
			$is_new_address = false;
			// Update existing address with current order data (name/phone/city may have changed)
			$update_data = $this->create_address_data( $type, $address_order, $customer_id );
			$this->client->update_record( 'res.partner', (int) $odoo_address->id, $update_data );
			return $odoo_address->id;
		}
		if ( $is_new_address ) {
			$address    = $this->create_address_data( $type, $address_order, $customer_id );
			$address_id = $this->client->create_record( 'res.partner', $address );
			if ( $address_id && !isset( $address_id['faultString'] ) ) {
				return $address_id;
			} else {
				$this->client->log_error( 'Error creating address for customer', array( 'Address' => $address ) );
				return false;
			}
		}
	}

		/**
	 * Create data for the odoo customer address.
	 *
	 * @param  string  $address_type address type delivery/invoice.
	 * @param  array   $userdata    [user data].
	 * @param  integer $parent_id   [user_id ].
	 *
	 * @return array              [formated address data for the customer]
	 */
	public function create_address_data( $address_type, $userdata, $parent_id ) {
		$data = array(
			'name'      => $userdata['first_name'] . ' ' . $userdata['last_name'],
			'email'     => $userdata['email'] ?? '',
			'street'    => $userdata['address_1'],
			'street2'   => $userdata['address_2'],
			'zip'       => $userdata['postcode'],
			'city'      => $userdata['city'] ?? '',
			'type'      => $address_type,
			'parent_id' => (int) $parent_id,
			'phone'     => $userdata['phone'] ?? false,
		);

		if ( ! empty( $userdata['state'] ) || ! empty( $userdata['country'] ) ) {
			$state_county = $this->get_state_and_country_codes( $userdata['state'], $userdata['country'] );
			if ( ! empty( $state_county ) ) {
				$data['state_id']   = $state_county['state'];
				$data['country_id'] = $state_county['country'];
			}
		}

		return $data;
	}

	/**
	 * Get all the SKUs in Odoo for a given order
	 *
	 * @param WC_Order $order
	 * @return array
	 *
	 */
	public function get_odoo_skus( $order ) {
		$skus        = array();
		$order_items = $order->get_items();
		foreach ($order_items as $item) {
			$skus[] = $item->get_product()->get_sku();
		}
		// Query Odoo for the products
		$products = $this->client->search_read( 'product.product', array( array( 'default_code', 'in', $skus ) ), array( 'default_code', 'id' ), null, 1000, null, array( 'indexBy' => 'default_code', 'cache' => true ) );
		return $products;
	}


	/**
	 * Add order line item to Odoo
	 *
	 * @param WC_Order $order
	 * @param array $odoo_order
	 * @param int $customer_id
	 *
	 * @return bool true if the order lines was added successfully
	 */
	public function add_order_line_items( $order, $odoo_order, $customer_id ) {
		$order_items   = $order->get_items();
		$odoo_products = $this->get_odoo_skus( $order );
		$all_success   = true;
		// sale.order.line ids created by THIS call, so a SKU that appears twice in the same
		// WC order gets its own line instead of overwriting the first one.
		$created_lines = array();

		foreach ($order_items as $item) {
			$product      = $item->get_product();
			$odoo_product = $odoo_products[ $product->get_sku() ] ?? false;
			if ( $odoo_product ) {
				$unit_price = number_format( (float) ( $item->get_total() / $item->get_quantity() ), 2, '.', '' );

				$line_data = array(
					'order_partner_id' => $customer_id,
					'order_id'         => $odoo_order,
					'product_id'       => $odoo_product->id,
					'product_uom_qty'  => $item->get_quantity(),
					'price_unit'       => $unit_price,
				);
				if ( $item->get_total_tax() > 0 ) {
					//Hardcoded IVA tax id, check if the array( 6, 0, array (3) ) is correct
					$line_data['tax_id'] = array( array( 6, 0, array( 3 ) ) );
				} else {
					$line_data['tax_id'] = array( array( 6, 0, array() ) );
				}
				// Check if the order line was already created
				$odoo_order_line = $this->client->search_read(
					'sale.order.line',
					array(
						array( 'order_id', '=', $odoo_order ),
						array( 'product_id.id', '=', $odoo_product->id ),
					),
					array( 'id' ),
					null,
					1,
					null,
					array( 'single' => true )
				);
				if ( $odoo_order_line && ! isset( $created_lines[ (int) $odoo_order_line->id ] ) ) {
					// Update the LINE found above. v1.6.1 passed the sale.order id here, which
					// wrote this line's values onto whatever sale.order.line had that id.
					$retval = $this->client->update_record( 'sale.order.line', (int) $odoo_order_line->id, $line_data );
				} else {
					$retval = $this->client->create_record( 'sale.order.line', $line_data );
					if ( $retval && is_numeric( $retval ) ) {
						$created_lines[ (int) $retval ] = true;
					}
				}
				if ( !$retval ) {
					$this->client->log_error( 'Error creating order line item in Odoo', array( 'Order Line Data' => $line_data ) );
					$all_success = false;
				}
			} else {
				$this->client->log_error( 'Product not found in Odoo', array( 'Product SKU' => $product->get_sku() ) );
				$all_success = false;
			}
		}

		return $all_success;
	}

	/**
	 * Get the last l10n_latam_document_number of a l10n_latam_document_type_id.
	 *
	 * @param int $l10n_latam_document_type_id The ID of the document type. 5 or 1 are valid values.
	 * @return string The last l10n_latam_document_number formated with 000000.
	 */
	public function get_last_l10n_latam_document_number( $l10n_latam_document_type_id ) {
		$journal_id = ( new Woo2Odoo_Plugin_Settings() )->get_value( 'export_order_journal', '', 'export' );

		$last_number = $this->client->search_read(
			'account.move',
			array(
				array( 'l10n_latam_document_type_id', '=', $l10n_latam_document_type_id ),
				array( 'name', 'not like', 'False%' ),
				array( 'state', '!=', 'cancel' ),
				array( 'journal_id', '=', (int) $journal_id ),
			),
			array( 'l10n_latam_document_number' ),
			null,
			1,
			'name DESC',
			array( 'single' => true )
		);

		if ( !isset( $last_number ) || !isset( $last_number->l10n_latam_document_number ) ) {
			$this->client->log_error( 'Unable to get Last Document Number For Document', array( 'document type id' => $l10n_latam_document_type_id, 'last_number' => $last_number ) );

			return '000000';
		}
		$new_number = (int) $last_number->l10n_latam_document_number;
		++$new_number;

		// Return a string with 6 digits, filled with zero to the left.
		return str_pad( $new_number, 6, '0', STR_PAD_LEFT );
	}


	/**
	 * Extract payment info from WooCommerce order if paid via Transbank or MercadoPago.
	 *
	 * @param \WC_Order $order WooCommerce order.
	 * @return array|false Array with keys 'amount', 'date', 'memo' if confirmed payment, false otherwise.
	 */
	private function get_payment_info_from_wc_order( \WC_Order $order ) {
		$payment_method = $order->get_payment_method();

		if ( 'transbank_webpay_plus_rest' === $payment_method ) {
			$status = $order->get_meta( 'transactionStatus' );
			if ( 'Autorizada' !== $status ) {
				return false;
			}

			$amount = $order->get_meta( 'amount' );
			if ( empty( $amount ) ) {
				$amount = $order->get_total();
			}
			$amount = (float) $amount;

			$date_str = $order->get_meta( 'transactionDate' );
			$date = $this->parse_transbank_date( $date_str );

			$memo = 'Pedido WC#' . Woo2Odoo_Config::order_ref( $order->get_id() );

			return array(
				'amount' => $amount,
				'date'   => $date,
				'memo'   => $memo,
			);
		} elseif ( 'woo-mercado-pago-basic' === $payment_method ) {
			$payment_ids = $order->get_meta( '_Mercado_Pago_Payment_IDs' );

			if ( empty( $payment_ids ) ) {
				return false;
			}

			$amount = (float) $order->get_total();

			$paid_date = $order->get_meta( '_paid_date' );
			if ( empty( $paid_date ) ) {
				$date_paid = $order->get_date_paid();
				$paid_date = $date_paid ? $date_paid->format( 'Y-m-d H:i:s' ) : '';
			}

			$date = $this->parse_mercadopago_date( $paid_date );

			$memo = 'Pedido WC#' . Woo2Odoo_Config::order_ref( $order->get_id() );

			return array(
				'amount' => $amount,
				'date'   => $date,
				'memo'   => $memo,
			);
		} elseif ( 'bacs' === $payment_method ) {
			// Transferencia bancaria: el admin confirma el pago manualmente al pasar el pedido
			// a "processing". Sin meta del gateway, la única señal fiable es el status de WC.
			// Devolver false en on-hold evita crear el payment antes de la confirmación.
			if ( ! in_array( $order->get_status(), array( 'processing', 'completed' ), true ) ) {
				return false;
			}
			$amount    = (float) $order->get_total();
			$date_paid = $order->get_date_paid();
			$date      = $date_paid ? $date_paid->format( 'Y-m-d' ) : date( 'Y-m-d' );
			$memo      = 'Pedido WC#' . Woo2Odoo_Config::order_ref( $order->get_id() ) . ' - Transferencia Bancaria';

			return array(
				'amount' => $amount,
				'date'   => $date,
				'memo'   => $memo,
			);
		}

		return false;
	}

	/**
	 * Parse Transbank date format (d-m-Y H:i:s P) to Y-m-d.
	 *
	 * @param string $date_str Date string from Transbank metadata.
	 * @return string Date in Y-m-d format.
	 */
	private function parse_transbank_date( $date_str ) {
		if ( empty( $date_str ) ) {
			return date( 'Y-m-d' );
		}

		$date = \DateTime::createFromFormat( 'd-m-Y H:i:s P', $date_str );
		if ( false === $date ) {
			return date( 'Y-m-d' );
		}

		return $date->format( 'Y-m-d' );
	}

	/**
	 * Parse MercadoPago date format (Y-m-d H:i:s) to Y-m-d.
	 *
	 * @param string $date_str Date string from MercadoPago metadata.
	 * @return string Date in Y-m-d format.
	 */
	private function parse_mercadopago_date( $date_str ) {
		if ( empty( $date_str ) ) {
			return date( 'Y-m-d' );
		}

		$date = \DateTime::createFromFormat( 'Y-m-d H:i:s', $date_str );
		if ( false === $date ) {
			return date( 'Y-m-d' );
		}

		return $date->format( 'Y-m-d' );
	}

	/**
	 * Create an outstanding credit in Odoo for electronic payments (Transbank, MercadoPago).
	 *
	 * Creates an account.payment (inbound customer payment) linked to the invoice.
	 *
	 * Uses account.payment + action_post so Odoo manages the journal entry automatically.
	 * The journal configured in payment_journal_id must be the bank journal that corresponds
	 * to the actual bank account where the payment gateway (e.g. Transbank) deposits funds
	 * (e.g. Scotiabank). That journal must have payment_account_id set on its inbound
	 * payment method line (account.payment.method.line) — this is what triggers journal
	 * entry creation: Dr outstanding_receipts_account / Cr receivable.
	 *
	 * With l10n_cl, action_post puts the payment in "in_process" state (not "posted").
	 * Success is verified by checking that move_id was assigned (journal entry exists),
	 * not by checking state == "posted".
	 *
	 * Invoice payment_state will become "in_payment" once the payment is linked and posted.
	 * Final "paid" status occurs when the bank reconciliation step matches the outstanding
	 * receipts line against the actual bank deposit (done manually by the accountant).
	 *
	 * @param int            $invoice_id   Odoo account.move ID (invoice).
	 * @param int            $partner_id   Odoo res.partner ID (customer, any contact — commercial master resolved here).
	 * @param array          $payment_info Array with keys: amount (float), date (Y-m-d), memo (string).
	 * @param \WC_Order|null $order        WC order to add a sync note to (optional).
	 * @return int|false Payment ID on success, false on failure.
	 */
	private function create_outstanding_payment( $invoice_id, $partner_id, $payment_info, ?\WC_Order $order = null ) {
		$export_settings = get_option( 'Woo2Odoo-plugin-export', array() );
		$journal_id      = isset( $export_settings['payment_journal_id'] ) ? (int) $export_settings['payment_journal_id'] : 0;
		if ( ! $journal_id ) {
			wc_get_logger()->error( 'woo2odoo: payment_journal_id not configured — skipping payment creation' );
			return false;
		}

		// Resolve to commercial master so the payment partner matches the invoice.
		$partner_rows = $this->client->execute( 'res.partner', 'read', array(
			array( $partner_id ),
			array( 'commercial_partner_id' ),
		) );
		if ( ! empty( $partner_rows[0]->commercial_partner_id ) ) {
			$partner_id = (int) $partner_rows[0]->commercial_partner_id[0];
		}

		// Create account.payment linked to the invoice via invoice_ids (many2many add).
		// Odoo will reconcile the payment's receivable line with the invoice on action_post,
		// setting invoice payment_state = "in_payment".
		$payment_id = $this->client->create_record( 'account.payment', array(
			'payment_type' => 'inbound',
			'partner_type' => 'customer',
			'partner_id'   => $partner_id,
			'journal_id'   => $journal_id,
			'amount'       => $payment_info['amount'],
			'date'         => $payment_info['date'],
			'memo'         => $payment_info['memo'],
			'currency_id'  => 44,
			'invoice_ids'  => array( array( 4, $invoice_id, 0 ) ),
		) );

		if ( ! $payment_id ) {
			$this->client->log_error( 'Failed to create account.payment', array(
				'invoice_id' => $invoice_id,
				'partner_id' => $partner_id,
				'journal_id' => $journal_id,
			) );
			return false;
		}

		// Post the payment. With l10n_cl the resulting state is "in_process" (not "posted"),
		// but the journal entry IS created when the journal has payment_account_id configured.
		$this->client->execute( 'account.payment', 'action_post', array( array( $payment_id ) ) );

		// Verify success via move_id — journal entry must have been created.
		$pay_rows  = $this->client->execute( 'account.payment', 'read', array(
			array( $payment_id ),
			array( 'name', 'state', 'move_id' ),
		) );
		$pay_name  = ! empty( $pay_rows ) ? $pay_rows[0]->name : "ID {$payment_id}";
		$pay_state = ! empty( $pay_rows ) ? $pay_rows[0]->state : 'draft';
		$move_id   = ! empty( $pay_rows ) && ! empty( $pay_rows[0]->move_id )
			? (int) $pay_rows[0]->move_id[0]
			: 0;

		if ( ! $move_id ) {
			$this->client->log_error(
				'Payment posted but no journal entry created — verify journal payment_account_id config',
				array(
					'payment_id' => $payment_id,
					'pay_state'  => $pay_state,
					'journal_id' => $journal_id,
					'invoice_id' => $invoice_id,
				)
			);
			return false;
		}

		$this->client->log_info( 'Customer payment created and linked to invoice', array(
			'payment_id' => $payment_id,
			'pay_name'   => $pay_name,
			'pay_state'  => $pay_state,
			'move_id'    => $move_id,
			'invoice_id' => $invoice_id,
			'partner_id' => $partner_id,
			'amount'     => $payment_info['amount'],
		) );

		if ( $order ) {
			$order->add_order_note( "Woo2Odoo: Pago {$pay_name} registrado en Odoo ({$pay_state})." );
		}

		return $payment_id;
	}

	/**
	 * Returns the Odoo states.
	 *
	 * @param string $value current Woo Order status.
	 * @param string $context Odoo context (order_state, invoice_state, payment_state, invoice_status, rev_invoice).
	 *
	 * @return string|array the requested state.
	 */
	public function odoo_states( $value, $context ) {

		return $this->states[ $value ][ $context ];
	}

	/**
	 * Create a credit note (nota de crédito) in Odoo when WC registers a refund.
	 *
	 * @param int $order_id  WooCommerce order ID being refunded.
	 * @param int $refund_id WooCommerce refund post ID.
	 * @return int|false Credit note Odoo ID or false on failure.
	 */
	public function refund_sync( $order_id, $refund_id ) {
		// Test / Debug skip-list: no credit note for orders that were never sent to Odoo.
		if ( ! $this->is_shadow() && ! Woo2Odoo_Config::sync_enabled() ) {
			$this->client->log_info( 'Refund sync skipped: sync disabled by the master switch', array( 'order_id' => $order_id ) );
			return false;
		}
		if ( ! $this->is_shadow() && Woo2Odoo_Test_Orders::maybe_skip( (int) $order_id, 'refunds' ) ) {
			return false;
		}

		if ( ! $this->client->authenticate() ) {
			return false;
		}

		try {
			// Skip if already exported (read via WC API to survive HPOS backfill)
			$wc_refund = new \WC_Order_Refund( $refund_id );
			$existing  = $wc_refund->get_meta( '_woo2odoo_return_invoice_id' );
			if ( $existing ) {
				$this->client->log_info( 'Refund already exported to Odoo', array( 'refund_id' => $refund_id, 'return_inv_id' => $existing ) );
				return (int) $existing;
			}

			// Find the original Odoo invoice (read via WC API)
			$wc_order        = $this->load_order( $order_id );
			$odoo_invoice_id = (int) $wc_order->get_meta( '_woo2odoo_invoice_id' );
			if ( ! $odoo_invoice_id ) {
				$this->client->log_warning( 'Original Odoo invoice not found for order — refund not exported', array( 'order_id' => $order_id ) );
				return false;
			}

			// Fetch invoice details from Odoo
			$odoo_invoice = $this->client->search_read(
				'account.move',
				array( array( 'id', '=', $odoo_invoice_id ) ),
				array( 'id', 'name', 'partner_id', 'invoice_origin' ),
				null, 1, null,
				array( 'single' => true )
			);
			if ( ! $odoo_invoice ) {
				$this->client->log_error( 'Odoo invoice not found by ID', array( 'invoice_id' => $odoo_invoice_id, 'order_id' => $order_id ) );
				return false;
			}

			$customer_data = $this->get_customer_data( $wc_order );
			if ( ! $customer_data ) {
				$this->client->log_error( 'Error getting customer data for refund', array( 'order_id' => $order_id ) );
				return false;
			}

			$export_settings        = get_option( 'Woo2Odoo-plugin-export', array() );
			$journal_id             = isset( $export_settings['invoiceJournal'] ) ? (int) $export_settings['invoiceJournal'] : 9;
			// Chile: Odoo record id=3 → code 61 "Electronic Credit Note" (Nota de Crédito)
			// Applies to both Boleta (39) and Factura (33) refunds.
			$latam_document_type_id = 3;

			$credit_note_id = $this->client->create_record( 'account.move', array(
				'move_type'                   => 'out_refund',
				'partner_id'                  => (int) $customer_data['id'],
				'partner_shipping_id'         => (int) $customer_data['shipping_id'],
				'reversed_entry_id'           => $odoo_invoice_id,
				'invoice_origin'              => $odoo_invoice->name ?? ( 'WC#' . Woo2Odoo_Config::order_ref( $order_id ) ),
				'journal_id'                  => $journal_id,
				'invoice_date'                => date( 'Y-m-d' ),
				'currency_id'                 => 44, // CLP
				'l10n_latam_document_type_id' => $latam_document_type_id,
				'payment_reference'           => 'Refund WC#' . Woo2Odoo_Config::order_ref( $order_id ),
			) );

			if ( ! $credit_note_id ) {
				$this->client->log_error( 'Failed to create credit note in Odoo', array( 'order_id' => $order_id, 'invoice_id' => $odoo_invoice_id ) );
				return false;
			}

			// Gather SKUs for all refunded items
			$refund_items = $wc_refund->get_items();
			$skus         = array();
			foreach ( $refund_items as $item ) {
				$product = $item->get_product();
				if ( $product && $product->get_sku() ) {
					$skus[] = $product->get_sku();
				}
			}

			$odoo_products = array();
			if ( ! empty( $skus ) ) {
				$odoo_products = $this->client->search_read(
					'product.product',
					array( array( 'default_code', 'in', $skus ) ),
					array( 'id', 'default_code' ),
					null, 1000, null,
					array( 'indexBy' => 'default_code', 'cache' => true )
				) ?: array();
			}

			foreach ( $refund_items as $item ) {
				$product = $item->get_product();
				if ( ! $product ) {
					continue;
				}
				$sku          = $product->get_sku();
				$odoo_product = $odoo_products[ $sku ] ?? false;
				if ( ! $odoo_product ) {
					$this->client->log_warning( 'Product not found in Odoo for refund line', array( 'sku' => $sku, 'order_id' => $order_id ) );
					continue;
				}

				$qty        = absint( $item->get_quantity() );
				$total      = abs( $item->get_total() );
				$unit_price = $qty > 0 ? round( $total / $qty, 2 ) : 0;

				$line_data = array(
					'move_id'    => $credit_note_id,
					'product_id' => (int) $odoo_product->id,
					'quantity'   => $qty,
					'price_unit' => $unit_price,
				);

				if ( abs( $item->get_total_tax() ) > 0 ) {
					$line_data['tax_ids'] = array( array( 6, 0, array( 3 ) ) ); // IVA 19%
				} else {
					$line_data['tax_ids'] = array( array( 6, 0, array() ) );
				}

				if ( ! $this->client->create_record( 'account.move.line', $line_data ) ) {
					$this->client->log_warning( 'Failed to create credit note line', array( 'sku' => $sku, 'order_id' => $order_id ) );
				}
			}

			// Store on WC refund object to survive HPOS backfill sync
			if ( ! $this->is_shadow() ) {
				$wc_refund->update_meta_data( '_woo2odoo_return_invoice_id', $credit_note_id );
				$wc_refund->save();
			}

			$this->client->log_info( 'Credit note created in Odoo (draft)', array(
				'credit_note_id' => $credit_note_id,
				'order_id'       => $order_id,
				'refund_id'      => $refund_id,
			) );

			return $credit_note_id;

		} catch ( \Throwable $e ) {
			$this->client->log_exception( 'refund_sync failed', $e );
			return false;
		}
	}

	/**
	 * Propagate a WooCommerce order cancellation to Odoo.
	 *
	 * Cancels the linked sale.order. Children are handled conservatively:
	 *  - a DRAFT boleta (account.move, state=draft) is cancelled too — nothing
	 *    was legally issued yet, so this is safe.
	 *  - a POSTED (or otherwise non-draft) boleta is NEVER auto-cancelled and no
	 *    credit note is auto-created — it is a legally meaningful tax document.
	 *    We only log it and leave an order note asking for manual review.
	 *  - a DRAFT payment is cancelled too; a posted/reconciled payment is left
	 *    untouched for the same reason (reversing real money movement
	 *    automatically is out of scope here).
	 *
	 * No-op (returns true) when the order was never synced to Odoo
	 * (`_odoo_sale_order_id` missing) or when this method already ran for the
	 * order (idempotent — safe to call again, e.g. a manual re-trigger).
	 *
	 * @param int $order_id WooCommerce order ID.
	 * @return bool True on success or no-op, false on failure.
	 */
	public function cancel_sync( $order_id ) {
		if ( ! $this->is_shadow() && ! Woo2Odoo_Config::sync_enabled() ) {
			$this->client->log_info( 'Cancel sync skipped: sync disabled by the master switch', array( 'order_id' => $order_id ) );
			return false;
		}
		$order = $this->load_order( $order_id );
		if ( ! $order ) {
			$this->client->log_warning( 'Odoo cancel_sync failed: Order not found', array( 'order_id' => $order_id ) );
			return false;
		}

		$so_id = (int) $order->get_meta( '_odoo_sale_order_id' );
		if ( ! $so_id ) {
			// Never synced to Odoo — nothing to cancel.
			$this->client->log_info( 'Cancel sync skipped: order has no linked Odoo SO', array( 'order_id' => $order_id ) );
			return true;
		}

		// Idempotency guard — a second cancel (or a manual re-run) must not
		// double-act (re-cancel an already-cancelled SO, duplicate notes, etc.).
		if ( 'yes' === $order->get_meta( '_woo2odoo_cancel_synced' ) ) {
			$this->client->log_info( 'Cancel sync skipped: already processed for this order', array( 'order_id' => $order_id ) );
			return true;
		}

		if ( ! $this->client->authenticate() ) {
			$this->set_sync_status( (int) $order_id, 'failed', 'No se pudo autenticar con Odoo al cancelar el pedido — verifica la API key en la configuración del plugin.', $order );
			return false;
		}

		try {
			$notes = array();

			$so = $this->client->search_read(
				'sale.order',
				array( array( 'id', '=', $so_id ) ),
				array( 'id', 'name', 'state' ),
				null, 1, null,
				array( 'single' => true )
			);

			if ( ! $so ) {
				$msg = "No se encontró el pedido de venta (SO ID {$so_id}) en Odoo — puede haber sido eliminado manualmente.";
				$order->add_order_note( "Woo2Odoo: {$msg}" );
				$this->client->log_warning( 'Cancel sync: SO not found in Odoo', array( 'order_id' => $order_id, 'so_id' => $so_id ) );
				$this->set_sync_status( (int) $order_id, 'failed', $msg, $order );
				return false;
			}

			if ( 'cancel' === $so->state ) {
				$notes[] = "El pedido de venta {$so->name} ya estaba cancelado en Odoo.";
			} else {
				// sale.order::action_cancel does NOT cancel when an invoice exists:
				// it returns an ir.actions.act_window opening the "Cancel Quotation"
				// wizard, which is truthy and so reads as success. Drive the wizard
				// Odoo itself would open, then confirm against the record's state.
				$wizard_id = $this->client->create_record( 'sale.order.cancel', array( 'order_id' => $so_id ) );
				if ( $wizard_id ) {
					$this->client->execute( 'sale.order.cancel', 'action_cancel', array( array( (int) $wizard_id ) ) );
				}
				$cancelled = $this->record_has_state( 'sale.order', $so_id, 'cancel' );
				if ( ! $cancelled ) {
					$odoo_err = $this->client->get_last_error();
					$msg      = "No se pudo cancelar el pedido de venta {$so->name} en Odoo" . ( $odoo_err ? ": {$odoo_err}" : '.' );
					$order->add_order_note( "Woo2Odoo: {$msg}" );
					$this->client->log_error( 'Cancel sync: failed to cancel SO', array( 'order_id' => $order_id, 'so_id' => $so_id ) );
					$this->set_sync_status( (int) $order_id, 'failed', $msg, $order );
					return false;
				}
				$notes[] = "Pedido de venta {$so->name} cancelado en Odoo.";
				$this->client->log_info( 'Cancel sync: SO cancelled', array( 'order_id' => $order_id, 'so_id' => $so_id ) );
			}

			// Draft boleta: safe to cancel automatically. Posted: leave for a human.
			$invoice_id = (int) $order->get_meta( '_woo2odoo_invoice_id' );
			if ( $invoice_id ) {
				$invoice = $this->client->search_read(
					'account.move',
					array( array( 'id', '=', $invoice_id ) ),
					array( 'id', 'name', 'state' ),
					null, 1, null,
					array( 'single' => true )
				);

				if ( ! $invoice ) {
					$notes[] = "La boleta (ID {$invoice_id}) ya no existe en Odoo.";
				} elseif ( 'cancel' === $invoice->state ) {
					$notes[] = "La boleta {$invoice->name} ya estaba cancelada en Odoo.";
				} elseif ( 'draft' === $invoice->state ) {
					// button_cancel returns a falsy value even on success, so the
					// record's own state is the only reliable signal.
					$this->client->execute( 'account.move', 'button_cancel', array( array( $invoice_id ) ) );
					$inv_cancelled = $this->record_has_state( 'account.move', $invoice_id, 'cancel' );
					if ( $inv_cancelled ) {
						$notes[] = "Boleta en borrador {$invoice->name} cancelada en Odoo.";
						$this->client->log_info( 'Cancel sync: draft invoice cancelled', array( 'order_id' => $order_id, 'invoice_id' => $invoice_id ) );
					} else {
						$odoo_err = $this->client->get_last_error();
						$notes[]  = "No se pudo cancelar la boleta en borrador {$invoice->name} en Odoo" . ( $odoo_err ? ": {$odoo_err}" : '.' ) . ' Revisar manualmente en Odoo.';
						$this->client->log_warning( 'Cancel sync: failed to cancel draft invoice', array( 'order_id' => $order_id, 'invoice_id' => $invoice_id ) );
					}
				} else {
					// Posted (or any other non-draft) boleta: a legally meaningful tax
					// document. Never auto-cancel and never auto-create a credit note here.
					$notes[] = "La boleta {$invoice->name} ya está contabilizada (estado: {$invoice->state}) — NO se canceló automáticamente. Revisar manualmente si corresponde emitir una nota de crédito.";
					$this->client->log_warning(
						'Cancel sync: posted invoice left untouched, needs manual review',
						array( 'order_id' => $order_id, 'invoice_id' => $invoice_id, 'state' => $invoice->state )
					);
				}
			}

			// Payment: only a still-draft payment is safe to auto-cancel; anything
			// posted/reconciled is left for a human — reversing real money movement
			// automatically is out of scope.
			$payment_id = (int) $order->get_meta( '_woo2odoo_payment_id' );
			if ( $payment_id ) {
				$payment = $this->client->search_read(
					'account.payment',
					array( array( 'id', '=', $payment_id ) ),
					array( 'id', 'name', 'state' ),
					null, 1, null,
					array( 'single' => true )
				);

				if ( ! $payment ) {
					$notes[] = "El pago (ID {$payment_id}) ya no existe en Odoo.";
				// This Odoo runs l10n_cl, where account.payment spells the cancelled
				// state "canceled"; older versions use "cancelled" and some models
				// use "cancel". Accept all three so the branch is reachable.
				} elseif ( in_array( $payment->state, array( 'cancel', 'canceled', 'cancelled' ), true ) ) {
					$notes[] = "El pago {$payment->name} ya estaba cancelado en Odoo.";
				} elseif ( 'draft' === $payment->state ) {
					$this->client->execute( 'account.payment', 'action_cancel', array( array( $payment_id ) ) );
					$pay_cancelled = $this->record_has_state( 'account.payment', $payment_id, array( 'cancel', 'canceled', 'cancelled' ) );
					if ( $pay_cancelled ) {
						$notes[] = "Pago en borrador {$payment->name} cancelado en Odoo.";
						$this->client->log_info( 'Cancel sync: draft payment cancelled', array( 'order_id' => $order_id, 'payment_id' => $payment_id ) );
					} else {
						$notes[] = "No se pudo cancelar el pago en borrador {$payment->name} en Odoo. Revisar manualmente en Odoo.";
						$this->client->log_warning( 'Cancel sync: failed to cancel draft payment', array( 'order_id' => $order_id, 'payment_id' => $payment_id ) );
					}
				} else {
					// Posted/reconciled payment: real money already moved — never touch automatically.
					$notes[] = "El pago {$payment->name} ya está contabilizado/conciliado (estado: {$payment->state}) — NO se modificó automáticamente. Revisar manualmente en Odoo.";
					$this->client->log_warning(
						'Cancel sync: posted/reconciled payment left untouched, needs manual review',
						array( 'order_id' => $order_id, 'payment_id' => $payment_id, 'state' => $payment->state )
					);
				}
			}

			$order->add_order_note( "Woo2Odoo: Cancelación propagada a Odoo.\n" . implode( "\n", $notes ) );
			$order->update_meta_data( '_woo2odoo_cancel_synced', 'yes' );
			$order->save();

			$this->set_sync_status( (int) $order_id, 'cancelled', '', $order );
			return true;

		} catch ( \Throwable $e ) {
			// \Throwable so an unexpected PHP Error mid-cancellation degrades
			// gracefully (status=failed + order note) instead of fataling the
			// order status transition.
			$this->client->log_exception( 'cancel_sync failed', $e );
			$this->set_sync_status( (int) $order_id, 'failed', $e->getMessage(), $order );
			return false;
		}
	}

	/**
	 * Whether an Odoo record currently has one of the expected states.
	 *
	 * Odoo's cancel methods are not usable as success signals: `action_cancel`
	 * on sale.order can return a wizard action (truthy) without cancelling,
	 * and `button_cancel` on account.move returns falsy on success. Re-reading
	 * the record is the only dependable check.
	 *
	 * @param string       $model    Odoo model name.
	 * @param int          $id       Record ID.
	 * @param string|array $expected Accepted state value(s).
	 * @return bool
	 */
	private function record_has_state( string $model, int $id, $expected ): bool {
		$rec = $this->client->search_read(
			$model,
			array( array( 'id', '=', $id ) ),
			array( 'id', 'state' ),
			null, 1, null,
			array( 'single' => true )
		);
		if ( ! $rec || ! isset( $rec->state ) ) {
			return false;
		}
		return in_array( $rec->state, (array) $expected, true );
	}
}
