<?php
/**
 * Woo2Odoo_Stock_Service_Sync Class File
 *
 * Scheduled stock job for a site whose stock comes from the stock service instead of
 * Odoo. It downloads the site's whole view in one call and applies it to WooCommerce.
 * No Odoo client is built: Odoo may be down and this still works.
 *
 * Safety: if the service fails, answers nothing, or its Odoo snapshot is too old, the
 * job stops WITHOUT touching any product, so the site keeps the stock it already has.
 *
 * @package Woo2Odoo
 */
namespace Woo2Odoo;

use Throwable;

/**
 * Class Woo2Odoo_Stock_Service_Sync
 */
class Woo2Odoo_Stock_Service_Sync {

	/** Oldest Odoo snapshot (seconds) the job accepts: the service reads Odoo hourly. */
	public const MAX_SNAPSHOT_AGE = 10800;

	private Woo2Odoo_Stock_Service $service;

	public function __construct( ?Woo2Odoo_Stock_Service $service = null ) {
		$this->service = $service ?? new Woo2Odoo_Stock_Service();
	}

	/**
	 * Apply the service's stock to the given products (default: every published product).
	 *
	 * @param \WC_Product[]|null $products Products to update.
	 * @return array{updated:int,unchanged:int,not_found:int,skipped:int,aborted:?string}
	 */
	public function run( ?array $products = null ): array {
		$stats = array(
			'updated'   => 0,
			'unchanged' => 0,
			'not_found' => 0,
			'skipped'   => 0,
			'aborted'   => null,
		);
		try {
			$view = $this->service->stock();
		} catch ( Throwable $e ) {
			$stats['aborted'] = $e->getMessage();
			$this->log( 'warning', 'Stock service sync aborted, stock left as it was', $stats );
			return $stats;
		}
		if ( ! $view['items'] ) {
			$stats['aborted'] = 'the service sent an empty stock list';
			$this->log( 'warning', 'Stock service sync aborted, stock left as it was', $stats );
			return $stats;
		}
		if ( null === $view['age'] || $view['age'] > self::MAX_SNAPSHOT_AGE ) {
			$stats['aborted'] = 'the Odoo snapshot of the service is too old or unknown';
			$this->log( 'warning', 'Stock service sync aborted, stock left as it was', $stats );
			return $stats;
		}

		$products = $products ?? wc_get_products(
			array(
				'status' => 'publish',
				'limit'  => -1,
				'return' => 'objects',
			)
		);
		foreach ( $products as $product ) {
			$sku = $product->get_sku();
			if ( '' === $sku ) {
				++$stats['skipped'];
				continue;
			}
			if ( ! isset( $view['items'][ $sku ] ) ) {
				++$stats['not_found'];
				continue;
			}
			$this->apply( $product, (int) $view['items'][ $sku ] ) ? ++$stats['updated'] : ++$stats['unchanged'];
		}
		if ( $stats['updated'] > 0 ) { // Runs every few minutes: only leave a trace when something changed.
			$this->log( 'info', 'Stock service sync completed', $stats + array( 'snapshot_age_s' => $view['age'] ) );
		}
		return $stats;
	}

	/**
	 * Set the stock of one product (a WC_Product). Returns false when nothing needed to change.
	 */
	private function apply( $product, int $qty ): bool {
		$status = $qty > 0 ? 'instock' : 'outofstock';
		if ( $product->get_manage_stock() && (int) $product->get_stock_quantity() === $qty && $product->get_stock_status() === $status ) {
			return false;
		}
		wc_update_product_stock( $product, $qty, 'set' );
		$product->set_stock_status( $status );
		$product->set_manage_stock( true );
		$product->save();
		return true;
	}

	private function log( string $level, string $message, array $context ): void {
		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->log( $level, $message . ' ' . wp_json_encode( $context ), array( 'source' => 'woo2odoo-stock-service' ) );
		}
	}
}
