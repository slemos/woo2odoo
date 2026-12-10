<?php
/**
 * Woo2Odoo WP-CLI Commands
 *
 * @package Woo2Odoo
 */
namespace Woo2Odoo;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	return;
}

/**
 * Gestiona la sincronización de pedidos WooCommerce → Odoo.
 */
class Woo2Odoo_CLI {

	/**
	 * Sincroniza pedidos con Odoo.
	 *
	 * Por defecto procesa pedidos con sync_status pending, failed o sin sincronizar.
	 * Pasa un <order_id> para sincronizar un pedido específico.
	 *
	 * ## OPTIONS
	 *
	 * [<order_id>]
	 * : ID del pedido WooCommerce a sincronizar.
	 *
	 * [--status=<sync_status>]
	 * : Estados de sync a procesar: pending, failed, never, all (separados por coma).
	 * ---
	 * default: pending,failed,never
	 * ---
	 *
	 * [--wc-status=<wc_status>]
	 * : Estados WooCommerce a incluir (separados por coma).
	 * ---
	 * default: processing,on-hold
	 * ---
	 *
	 * [--limit=<N>]
	 * : Máximo de pedidos a procesar.
	 * ---
	 * default: 50
	 * ---
	 *
	 * [--dry-run]
	 * : Lista pedidos sin sincronizar.
	 *
	 * ## EXAMPLES
	 *
	 *     # Sincronizar un pedido específico
	 *     wp woo2odoo sync 17790
	 *
	 *     # Listar pedidos fallidos sin sincronizar
	 *     wp woo2odoo sync --status=failed --dry-run
	 *
	 *     # Reintentar todos los pedidos pendientes y fallidos (máx 20)
	 *     wp woo2odoo sync --status=pending,failed --limit=20
	 *
	 *     # Sincronizar pedidos que nunca se sincronizaron
	 *     wp woo2odoo sync --status=never --wc-status=processing
	 *
	 *     # Procesar todos sin filtro de sync status
	 *     wp woo2odoo sync --status=all --wc-status=processing --limit=100
	 *
	 * @when after_wp_load
	 */
	public function sync( array $args, array $assoc_args ): void {
		$order_id   = isset( $args[0] ) ? (int) $args[0] : null;
		$dry_run    = (bool) \WP_CLI\Utils\get_flag_value( $assoc_args, 'dry-run', false );
		$limit      = (int) \WP_CLI\Utils\get_flag_value( $assoc_args, 'limit', 50 );
		$status_raw = \WP_CLI\Utils\get_flag_value( $assoc_args, 'status', 'pending,failed,never' );
		$wc_status  = \WP_CLI\Utils\get_flag_value( $assoc_args, 'wc-status', 'processing,on-hold' );

		if ( $order_id ) {
			$this->sync_single( $order_id, $dry_run );
			return;
		}

		$target_statuses = array_filter( array_map( 'trim', explode( ',', $status_raw ) ) );
		$wc_statuses     = array_filter( array_map( 'trim', explode( ',', $wc_status ) ) );

		$orders = $this->get_orders( $target_statuses, $wc_statuses, $limit );

		if ( empty( $orders ) ) {
			\WP_CLI::success( 'No se encontraron pedidos para sincronizar.' );
			return;
		}

		$count = count( $orders );
		\WP_CLI::log( sprintf(
			'Encontrados %d pedido(s) [status=%s, wc-status=%s]%s',
			$count,
			$status_raw,
			$wc_status,
			$dry_run ? ' — dry-run, no se sincronizará nada.' : ''
		) );

		if ( $dry_run ) {
			$rows = array();
			foreach ( $orders as $order ) {
				$rows[] = array(
					'ID'          => $order->get_id(),
					'Cliente'     => trim( $order->get_billing_last_name() . ' ' . $order->get_billing_first_name() ),
					'WC Status'   => $order->get_status(),
					'Sync Status' => $order->get_meta( '_woo2odoo_sync_status' ) ?: 'never',
					'Sync Date'   => $order->get_meta( '_woo2odoo_sync_date' ) ?: '—',
				);
			}
			\WP_CLI\Utils\format_items( 'table', $rows, array( 'ID', 'Cliente', 'WC Status', 'Sync Status', 'Sync Date' ) );
			return;
		}

		$synced  = 0;
		$failed  = 0;
		$skipped = 0;
		$bar     = \WP_CLI\Utils\make_progress_bar( 'Sincronizando', $count );

		foreach ( $orders as $order ) {
			$oid     = $order->get_id();
			$manager = new Woo2Odoo_Order_Manager();
			$result  = $manager->order_sync( $oid );

			if ( $result ) {
				\WP_CLI::log( sprintf( '  ✓ #%d sincronizado', $oid ) );
				$synced++;
			} elseif ( Woo2Odoo_Test_Orders::is_skipped( wc_get_order( $oid ) ) ) {
				\WP_CLI::log( sprintf( '  – #%d omitido (pedido de prueba, lista Test/Debug)', $oid ) );
				$skipped++;
			} else {
				$error = $order->get_meta( '_woo2odoo_sync_error' );
				\WP_CLI::log( sprintf( '  ✗ #%d falló%s', $oid, $error ? ": $error" : '' ) );
				$failed++;
			}

			$bar->tick();
		}

		$bar->finish();
		\WP_CLI::success( sprintf( '%d sincronizados, %d fallidos, %d omitidos (prueba).', $synced, $failed, $skipped ) );
	}

	/**
	 * Vincula pedidos VIEJOS con su Sale Order + Boleta ya existentes en Odoo,
	 * SIN crear nada y SIN generar pago (para pedidos conciliados manualmente).
	 *
	 * Solo procesa pedidos que aún NO tienen `_odoo_sale_order_id` (idempotente).
	 * Los que no tengan una Sale Order en Odoo (búsqueda por origin) se omiten.
	 *
	 * ## OPTIONS
	 *
	 * [<order_id>]
	 * : ID de un pedido específico a vincular.
	 *
	 * [--before=<date>]
	 * : Solo pedidos creados antes de esta fecha (YYYY-MM-DD). Recomendado para acotar a pedidos viejos.
	 *
	 * [--wc-status=<status>]
	 * : Estados WooCommerce a incluir (separados por coma).
	 * ---
	 * default: completed,processing
	 * ---
	 *
	 * [--limit=<N>]
	 * : Máximo de pedidos a procesar.
	 * ---
	 * default: 200
	 * ---
	 *
	 * [--missing-invoice]
	 * : En vez de pedidos sin Sale Order, procesa los que YA tienen Sale Order pero les
	 *   falta la boleta (`_woo2odoo_invoice_id`). Útil para pedidos que una versión previa
	 *   sincronizó a medias (registró el SO pero no la boleta).
	 *
	 * [--dry-run]
	 * : Solo muestra qué se vincularía, sin escribir nada.
	 *
	 * ## EXAMPLES
	 *
	 *     # Previsualizar pedidos anteriores al cutover
	 *     wp woo2odoo backfill --before=2026-06-20 --dry-run
	 *
	 *     # Vincular (real) en tandas de 500
	 *     wp woo2odoo backfill --before=2026-06-20 --limit=500
	 *
	 *     # Completar la boleta faltante en pedidos con SO ya registrado
	 *     wp woo2odoo backfill --missing-invoice --dry-run
	 *     wp woo2odoo backfill --missing-invoice
	 *
	 *     # Un pedido específico
	 *     wp woo2odoo backfill 1427
	 *
	 * @when after_wp_load
	 */
	public function backfill( array $args, array $assoc_args ): void {
		$order_id        = isset( $args[0] ) ? (int) $args[0] : null;
		$dry_run         = (bool) \WP_CLI\Utils\get_flag_value( $assoc_args, 'dry-run', false );
		$limit           = (int) \WP_CLI\Utils\get_flag_value( $assoc_args, 'limit', 200 );
		$before          = \WP_CLI\Utils\get_flag_value( $assoc_args, 'before', '' );
		$wc_status       = \WP_CLI\Utils\get_flag_value( $assoc_args, 'wc-status', 'completed,processing' );
		$missing_invoice = (bool) \WP_CLI\Utils\get_flag_value( $assoc_args, 'missing-invoice', false );

		if ( $order_id ) {
			$order  = wc_get_order( $order_id );
			$orders = ( $order instanceof \WC_Order ) ? array( $order ) : array();
		} else {
			$wc_statuses = array_map(
				fn( $s ) => str_starts_with( $s, 'wc-' ) ? $s : 'wc-' . $s,
				array_filter( array_map( 'trim', explode( ',', $wc_status ) ) )
			);
			$meta_query = $missing_invoice
				? array(
					'relation' => 'AND',
					array( 'key' => '_odoo_sale_order_id', 'compare' => 'EXISTS' ),
					array( 'key' => '_woo2odoo_invoice_id', 'compare' => 'NOT EXISTS' ),
				)
				: array( array( 'key' => '_odoo_sale_order_id', 'compare' => 'NOT EXISTS' ) );

			$query = array(
				'type'       => 'shop_order',
				'limit'      => $limit,
				'status'     => $wc_statuses,
				'orderby'    => 'date',
				'order'      => 'ASC',
				'meta_query' => $meta_query,
			);
			if ( $before ) {
				$query['date_created'] = '<' . $before;
			}
			$orders = wc_get_orders( $query );
		}

		if ( empty( $orders ) ) {
			\WP_CLI::success( 'No hay pedidos sin vincular para procesar.' );
			return;
		}

		\WP_CLI::log( sprintf(
			'%d pedido(s) a procesar%s%s.',
			count( $orders ),
			$before ? " (antes de $before)" : '',
			$dry_run ? ' — DRY RUN, sin escribir' : ''
		) );

		$manager = new Woo2Odoo_Order_Manager();
		$linked  = 0;
		$skipped = 0;
		$errors  = 0;
		$rows    = array();

		foreach ( $orders as $order ) {
			$oid = $order->get_id();
			$res = $manager->backfill_from_odoo( $oid, $dry_run );

			switch ( $res['result'] ) {
				case 'linked':
				case 'would-link':
					$linked++;
					break;
				case 'skipped':
					$skipped++;
					break;
				default:
					$errors++;
			}

			$rows[] = array(
				'ID'      => $oid,
				'Result'  => $res['result'],
				'SO'      => $res['so_name'] ?? ( isset( $res['so'] ) ? '#' . $res['so'] : '—' ),
				'Boleta'  => ! empty( $res['invoice'] ) ? $res['invoice'] : '—',
				'Detalle' => $res['msg'] ?? '',
			);
		}

		\WP_CLI\Utils\format_items( 'table', $rows, array( 'ID', 'Result', 'SO', 'Boleta', 'Detalle' ) );
		\WP_CLI::success( sprintf(
			'%s: %d vinculados, %d omitidos (sin SO), %d errores.',
			$dry_run ? 'DRY RUN' : 'Backfill',
			$linked,
			$skipped,
			$errors
		) );
	}

	/**
	 * Run one WC order through the sync in SHADOW mode: nothing is written to Odoo
	 * and the WC order is not modified. Odoo writes are printed (and logged to the
	 * WC log source woo2odoo-shadow); reads (partner/product lookups) query Odoo.
	 *
	 * By default an existing sale order with the same origin is ignored, so the full
	 * creation payload is always shown. With --diff, that existing sale order (found
	 * by origin, prefix-aware) is compared with the shadow payload.
	 *
	 * ## OPTIONS
	 *
	 * <order_id>
	 * : WooCommerce order id.
	 *
	 * [--diff]
	 * : Compare the shadow sale.order and lines with the existing Odoo sale order of the same origin.
	 *
	 * [--respect-existing]
	 * : Follow the real code path when a sale order already exists (link instead of create).
	 *
	 * [--format=<format>]
	 * : Output format for the payloads.
	 * ---
	 * default: json
	 * options:
	 *   - json
	 *   - table
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp woo2odoo shadow 12345
	 *     wp woo2odoo shadow 12345 --diff
	 *
	 * @when after_wp_load
	 */
	public function shadow( array $args, array $assoc_args ): void {
		$order_id = (int) ( $args[0] ?? 0 );
		if ( ! $order_id || ! wc_get_order( $order_id ) ) {
			\WP_CLI::error( "Order #{$order_id} not found." );
			return;
		}
		$diff   = (bool) \WP_CLI\Utils\get_flag_value( $assoc_args, 'diff', false );
		$format = (string) \WP_CLI\Utils\get_flag_value( $assoc_args, 'format', 'json' );

		$client = new Woo2Odoo_Client( null, true );
		if ( ! $client->is_shadow_mode() ) {
			\WP_CLI::error( 'Could not enable shadow mode; aborting before any Odoo call.' );
			return;
		}
		$manager                         = new Woo2Odoo_Order_Manager( $client );
		$manager->shadow_ignore_existing = ! (bool) \WP_CLI\Utils\get_flag_value( $assoc_args, 'respect-existing', false );

		$result = $manager->order_sync( $order_id );
		$log    = $client->get_shadow_log();

		\WP_CLI::log( sprintf( 'Shadow run of #%d (origin %s): result=%s, %d Odoo write(s) captured.', $order_id, Woo2Odoo_Config::order_ref( $order_id ), $result ? 'ok' : 'failed', count( $log ) ) );
		if ( 'table' === $format ) {
			$rows = array();
			foreach ( $log as $entry ) {
				$rows[] = array(
					'seq'     => $entry['seq'],
					'call'    => $entry['op'] . ' ' . $entry['model'] . '.' . $entry['method'],
					'result'  => is_scalar( $entry['result'] ) ? (string) $entry['result'] : wp_json_encode( $entry['result'] ),
					'payload' => wp_json_encode( $entry['args'] ),
				);
			}
			\WP_CLI\Utils\format_items( 'table', $rows, array( 'seq', 'call', 'result', 'payload' ) );
		} else {
			\WP_CLI::log( (string) wp_json_encode( $log, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
		}

		if ( $diff ) {
			$rows = Woo2Odoo_Shadow_Diff::compare( $client, $log, Woo2Odoo_Config::order_ref( $order_id ) );
			if ( null === $rows ) {
				\WP_CLI::warning( 'No existing (non-cancelled) Odoo sale order with origin ' . Woo2Odoo_Config::order_ref( $order_id ) . '; nothing to diff.' );
				return;
			}
			\WP_CLI\Utils\format_items( 'table', $rows, array( 'field', 'shadow', 'odoo', 'match' ) );
			$mismatches = count( array_filter( $rows, static fn( $r ) => 'yes' !== $r['match'] ) );
			if ( $mismatches ) {
				\WP_CLI::warning( "{$mismatches} difference(s)." );
			} else {
				\WP_CLI::success( 'Shadow payload matches the existing sale order.' );
			}
		}
	}

	/**
	 * Compara el total de Woo con el total del pedido de venta de Odoo.
	 *
	 * Solo lectura por defecto: lista los pedidos cuyo total difiere en más de la tolerancia
	 * (2 pesos, filtrable con `woo2odoo_total_tolerance`). Con --apply deja la nota y la marca
	 * "Con diferencia de total" en cada pedido (igual que el aviso automático). No corrige,
	 * no re-sincroniza y no toca Odoo.
	 *
	 * ## OPTIONS
	 *
	 * [<order_id>]
	 * : Revisar solo este pedido.
	 *
	 * [--since=<fecha>]
	 * : Solo pedidos creados desde esta fecha (YYYY-MM-DD).
	 * ---
	 * default: 90 days ago
	 * ---
	 *
	 * [--wc-status=<wc_status>]
	 * : Estados WooCommerce a incluir (separados por coma).
	 * ---
	 * default: on-hold,processing,completed,en-despacho
	 * ---
	 *
	 * [--limit=<N>]
	 * : Máximo de pedidos a revisar.
	 * ---
	 * default: 1000
	 * ---
	 *
	 * [--apply]
	 * : Escribir la nota y la marca en los pedidos con diferencia (y limpiar las resueltas).
	 *
	 * [--format=<format>]
	 * : table, csv o json.
	 * ---
	 * default: table
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     # Auditoría de 9 meses, solo lectura
	 *     wp woo2odoo check-totals --since=2026-02-10 --format=csv
	 *
	 *     # Un pedido
	 *     wp woo2odoo check-totals 18603
	 *
	 * @when after_wp_load
	 */
	public function check_totals( array $args, array $assoc_args ): void {
		$order_id = isset( $args[0] ) ? (int) $args[0] : 0;
		$apply    = (bool) \WP_CLI\Utils\get_flag_value( $assoc_args, 'apply', false );
		$limit    = (int) \WP_CLI\Utils\get_flag_value( $assoc_args, 'limit', 1000 );
		$format   = (string) \WP_CLI\Utils\get_flag_value( $assoc_args, 'format', 'table' );
		$since    = (string) \WP_CLI\Utils\get_flag_value( $assoc_args, 'since', '90 days ago' );
		$statuses = array_filter( array_map( 'trim', explode( ',', (string) \WP_CLI\Utils\get_flag_value( $assoc_args, 'wc-status', implode( ',', Woo2Odoo_Total_Check::CHECK_STATUSES ) ) ) ) );

		if ( $order_id ) {
			$order  = wc_get_order( $order_id );
			$orders = $order ? array( $order ) : array();
		} else {
			$ts = strtotime( $since );
			if ( false === $ts ) {
				\WP_CLI::error( "Fecha inválida en --since: $since" );
				return;
			}
			$orders = wc_get_orders( array(
				'limit'        => $limit,
				'status'       => array_map( fn( $s ) => str_starts_with( $s, 'wc-' ) ? $s : 'wc-' . $s, $statuses ),
				'date_created' => '>=' . $ts,
				'orderby'      => 'date',
				'order'        => 'ASC',
				'meta_query'   => array(
					array( 'key' => '_woo2odoo_sync_status', 'value' => 'synced' ),
					array( 'key' => '_odoo_sale_order_id', 'compare' => 'EXISTS' ),
				),
			) );
		}
		$orders = array_values( array_filter( $orders, array( Woo2Odoo_Total_Check::class, 'is_checkable' ) ) );
		if ( empty( $orders ) ) {
			\WP_CLI::success( 'No hay pedidos sincronizados para revisar.' );
			return;
		}

		$by_so = array();
		try {
			$client = $this->make_client();
			foreach ( array_chunk( array_map( fn( $o ) => (int) $o->get_meta( '_odoo_sale_order_id' ), $orders ), 100 ) as $chunk ) {
				foreach ( (array) $client->execute( 'sale.order', 'read', array( $chunk, array( 'name', 'state', 'amount_total' ) ) ) as $so ) {
					$by_so[ (int) $so->id ] = $so;
				}
			}
		} catch ( \Throwable $e ) {
			\WP_CLI::error( 'No se pudo leer Odoo: ' . $e->getMessage() );
			return;
		}

		$rows     = array();
		$missing  = 0;
		$resolved = 0;
		foreach ( $orders as $order ) {
			$so = $by_so[ (int) $order->get_meta( '_odoo_sale_order_id' ) ] ?? null;
			if ( ! $so || 'cancel' === $so->state ) {
				++$missing;
				continue;
			}
			$woo      = (float) $order->get_total();
			$odoo     = (float) $so->amount_total;
			$decision = Woo2Odoo_Total_Check::apply( $order, $woo, $odoo, (string) $so->name, $apply );
			if ( 'resolved' === $decision ) {
				++$resolved;
			}
			if ( 'none' === $decision || 'resolved' === $decision ) {
				continue;
			}
			$rows[] = array(
				'order'     => $order->get_id(),
				'wc_status' => $order->get_status(),
				'so'        => (string) $so->name,
				'woo_total' => (int) round( $woo ),
				'odoo_total' => (int) round( $odoo ),
				'diff'      => (int) round( $woo - $odoo ),
				'marked'    => $apply ? 'sí' : ( '' !== (string) $order->get_meta( Woo2Odoo_Total_Check::META_DIFF ) ? 'ya marcado' : 'no' ),
			);
		}

		if ( $rows ) {
			\WP_CLI\Utils\format_items( $format, $rows, array( 'order', 'wc_status', 'so', 'woo_total', 'odoo_total', 'diff', 'marked' ) );
		}
		\WP_CLI::log( sprintf(
			'Revisados %d pedido(s): %d con diferencia, %d sin pedido de venta activo en Odoo%s.',
			count( $orders ),
			count( $rows ),
			$missing,
			$apply ? sprintf( ', %d marca(s) resuelta(s) limpiada(s)', $resolved ) : ' (solo lectura; usa --apply para marcar)'
		) );
	}

	/** Odoo client for check-totals (overridable in tests). */
	protected function make_client() {
		return new Woo2Odoo_Client();
	}

	private function sync_single( int $order_id, bool $dry_run ): void {
		if ( ! Woo2Odoo_Config::sync_enabled() ) {
			\WP_CLI::warning( 'Sync is disabled by the master switch (export_order / WOO2ODOO_SYNC_DISABLED); nothing will be sent. Use `wp woo2odoo shadow` to preview payloads.' );
		}
		$order = wc_get_order( $order_id );

		if ( ! $order ) {
			\WP_CLI::error( "Pedido #$order_id no encontrado." );
			return;
		}

		$sync_status = $order->get_meta( '_woo2odoo_sync_status' ) ?: 'never';
		$sync_error  = $order->get_meta( '_woo2odoo_sync_error' );

		\WP_CLI::log( sprintf(
			'Pedido #%d | Cliente: %s | WC: %s | Sync: %s%s',
			$order_id,
			trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ),
			$order->get_status(),
			$sync_status,
			$sync_error ? " ($sync_error)" : ''
		) );

		if ( $dry_run ) {
			\WP_CLI::log( '(dry-run) No se ejecutó la sincronización.' );
			return;
		}

		$manager = new Woo2Odoo_Order_Manager();
		$result  = $manager->order_sync( $order_id );

		if ( $result ) {
			$order = wc_get_order( $order_id ); // reload to get updated meta
			$so_id = $order->get_meta( '_odoo_sale_order_id' );
			\WP_CLI::success( sprintf( '#%d sincronizado. SO Odoo ID: %s', $order_id, $so_id ?: '(ver log)' ) );
		} elseif ( Woo2Odoo_Test_Orders::is_skipped( wc_get_order( $order_id ) ) ) {
			\WP_CLI::warning( sprintf( '#%d omitido a propósito: coincide con la lista Test/Debug (no se envía a Odoo).', $order_id ) );
		} else {
			$order = wc_get_order( $order_id );
			$error = $order->get_meta( '_woo2odoo_sync_error' );
			\WP_CLI::warning( sprintf( '#%d falló%s', $order_id, $error ? ": $error" : '. Revisa WC > Estado > Logs > plugin-woo2odoo.' ) );
		}
	}

	private function get_orders( array $target_statuses, array $wc_statuses, int $limit ): array {
		$wc_statuses_prefixed = array_map(
			fn( $s ) => str_starts_with( $s, 'wc-' ) ? $s : 'wc-' . $s,
			$wc_statuses
		);

		if ( in_array( 'all', $target_statuses, true ) ) {
			return wc_get_orders( array(
				'limit'   => $limit,
				'status'  => $wc_statuses_prefixed,
				'orderby' => 'date',
				'order'   => 'DESC',
			) );
		}

		$orders   = array();
		$seen_ids = array();

		foreach ( $target_statuses as $status ) {
			if ( 'never' === $status ) {
				$meta_query = array(
					array(
						'key'     => '_woo2odoo_sync_status',
						'compare' => 'NOT EXISTS',
					),
				);
			} else {
				$meta_query = array(
					array(
						'key'   => '_woo2odoo_sync_status',
						'value' => $status,
					),
				);
			}

			$batch = wc_get_orders( array(
				'limit'      => $limit,
				'status'     => $wc_statuses_prefixed,
				'orderby'    => 'date',
				'order'      => 'DESC',
				'meta_query' => $meta_query,
			) );

			foreach ( $batch as $order ) {
				$oid = $order->get_id();
				if ( ! isset( $seen_ids[ $oid ] ) ) {
					$orders[]        = $order;
					$seen_ids[ $oid ] = true;
				}
			}
		}

		return array_slice( $orders, 0, $limit );
	}

	/**
	 * Stock service: test the connection or run the stock job once.
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : `test` calls /limits (signature, address and site id are checked); `sync` runs the stock job now.
	 *
	 * ## EXAMPLES
	 *
	 *     wp woo2odoo stock-service test
	 *     wp woo2odoo stock-service sync
	 *
	 * @when after_wp_load
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative arguments.
	 */
	public function stock_service( array $args, array $assoc_args ): void {
		$action = $args[0] ?? '';
		if ( 'test' === $action ) {
			try {
				$limits = ( new Woo2Odoo_Stock_Service() )->limits();
			} catch ( \Throwable $e ) {
				\WP_CLI::error( $e->getMessage() );
			}
			\WP_CLI::success( sprintf( 'Connected as "%s". Snapshot age: %s s.', $limits['site'] ?? '?', $limits['snapshot_age_s'] ?? 'unknown' ) );
			return;
		}
		if ( 'sync' === $action ) {
			if ( ! Woo2Odoo_Config::stock_enabled() ) {
				\WP_CLI::error( 'The master switch is disabled; nothing was changed.' );
			}
			$stats = ( new Woo2Odoo_Stock_Service_Sync() )->run();
			if ( null !== $stats['aborted'] ) {
				\WP_CLI::error( 'Stock left as it was: ' . $stats['aborted'] );
			}
			\WP_CLI::success( sprintf( 'updated %d, unchanged %d, not in the service %d, no SKU %d.', $stats['updated'], $stats['unchanged'], $stats['not_found'], $stats['skipped'] ) );
			return;
		}
		\WP_CLI::error( 'Use: wp woo2odoo stock-service test|sync' );
	}
}
