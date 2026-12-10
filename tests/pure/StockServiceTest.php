<?php
/**
 * Tests for the stock-only mode of a store (orders switch) and the stock service
 * client / job. No network: the transport is a closure.
 *
 * @package Woo2Odoo
 */

// phpcs:ignoreFile

use Woo2Odoo\Woo2Odoo_Config;
use Woo2Odoo\Woo2Odoo_Plugin;
use Woo2Odoo\Woo2Odoo_Stock_Service;
use Woo2Odoo\Woo2Odoo_Stock_Service_Sync;

if ( ! function_exists( 'wc_update_product_stock' ) ) {
	function wc_update_product_stock( $product, $qty, $op = 'set' ) {
		$product->stock = $qty;
	}
}

class Fake_Stock_Product {
	public $stock;
	public $status;
	public $managed;
	public $saved = 0;
	public function __construct( public string $sku, $stock = null, $status = 'instock', $managed = true ) {
		$this->stock   = $stock;
		$this->status  = $status;
		$this->managed = $managed;
	}
	public function get_sku() { return $this->sku; }
	public function get_manage_stock() { return $this->managed; }
	public function get_stock_quantity() { return $this->stock; }
	public function get_stock_status() { return $this->status; }
	public function set_stock_status( $s ) { $this->status = $s; }
	public function set_manage_stock( $m ) { $this->managed = $m; }
	public function save() { ++$this->saved; }
}

/**
 * @covers \Woo2Odoo\Woo2Odoo_Config
 * @covers \Woo2Odoo\Woo2Odoo_Stock_Service
 * @covers \Woo2Odoo\Woo2Odoo_Stock_Service_Sync
 */
class StockServiceTest extends Woo2Odoo_Pure_TestCase {

	private const SECRET = 'sssssssssssssssssssssssssssssssss'; // 33 chars

	private function cfg( array $over = array() ): array {
		return array_merge( array( 'host' => '10.0.0.128', 'port' => 8080, 'site' => 'b2b', 'secret' => self::SECRET, 'timeout' => 5.0 ), $over );
	}

	/** Service answering $answer with $status; records the requests it receives. */
	private function service( $status, $answer, array &$seen = array(), array $cfg = array() ): Woo2Odoo_Stock_Service {
		$transport = function ( $method, $url, $headers, $body, $timeout ) use ( $status, $answer, &$seen ) {
			$seen[] = compact( 'method', 'url', 'headers', 'body', 'timeout' );
			return array( $status, is_string( $answer ) ? $answer : json_encode( $answer ) );
		};
		return new Woo2Odoo_Stock_Service( $this->cfg( $cfg ), $transport );
	}

	private function good_stock( int $age = 120 ): array {
		return array( 'ok' => true, 'snapshot_age_s' => $age, 'items' => array( array( 'sku' => 'A', 'qty' => 6 ), array( 'sku' => 'B', 'qty' => 0 ) ) );
	}

	// -- the orders switch ---------------------------------------------------------------------

	public function test_orders_are_enabled_when_nothing_is_saved(): void {
		$this->assertTrue( Woo2Odoo_Config::sync_enabled() );
		$this->assertTrue( Woo2Odoo_Config::stock_enabled() );
	}

	public function test_orders_switch_off_stops_orders_but_not_stock(): void {
		$this->set_export( array( 'sync_orders' => 'false' ) );
		$this->assertFalse( Woo2Odoo_Config::sync_enabled() );
		$this->assertFalse( Woo2Odoo_Plugin::hooks_may_sync(), 'order, refund and cancel hooks must not run' );
		$this->assertTrue( Woo2Odoo_Config::stock_enabled() );
	}

	public function test_master_switch_off_stops_both(): void {
		$this->set_export( array( 'export_order' => 'false' ) );
		$this->assertFalse( Woo2Odoo_Config::sync_enabled() );
		$this->assertFalse( Woo2Odoo_Config::stock_enabled() );
	}

	public function test_orders_switch_on_with_master_on_keeps_working(): void {
		$this->set_export( array( 'sync_orders' => 'true', 'export_order' => 'true' ) );
		$this->assertTrue( Woo2Odoo_Config::sync_enabled() );
	}

	public function test_stock_source_defaults_to_odoo_and_ignores_garbage(): void {
		$this->assertSame( 'odoo', Woo2Odoo_Config::stock_source() );
		$this->set_export( array( 'stock_source' => 'nonsense' ) );
		$this->assertSame( 'odoo', Woo2Odoo_Config::stock_source() );
		$this->set_export( array( 'stock_source' => 'service' ) );
		$this->assertSame( 'service', Woo2Odoo_Config::stock_source() );
	}

	public function test_service_settings_have_safe_defaults(): void {
		$this->set_export( array( 'stock_service_host' => ' 10.0.0.128 ', 'stock_service_port' => '', 'stock_service_timeout' => '999' ) );
		$c = Woo2Odoo_Config::stock_service();
		$this->assertSame( array( '10.0.0.128', 8080, 30.0 ), array( $c['host'], $c['port'], $c['timeout'] ) );
	}

	// -- signing and the client ----------------------------------------------------------------

	public function test_signature_matches_the_one_the_service_computes(): void {
		// Vectors produced by pm_stock.auth.signature (the service side) with a 32 x "s" secret.
		$s = str_repeat( 's', 32 );
		$this->assertSame( '9c37f4431ea7e0c20a02fea0ff89a7332b563231e83aa78ce5b6d49b88c6ce47', Woo2Odoo_Stock_Service::signature( $s, '1700000000', 'nonce-12345678', 'GET', '/stock' ) );
		$this->assertSame( 'c1a87324af7ed05caed6744b4c40d70dfcf57863c452f75ba3bf02daaa78e35d', Woo2Odoo_Stock_Service::signature( $s, '1700000000', 'nonce-12345678', 'get', '/available?sku=A&ref=c1' ) );
	}

	public function test_request_is_signed_and_goes_to_the_configured_address(): void {
		$seen = array();
		$this->service( 200, $this->good_stock(), $seen )->stock();
		$r = $seen[0];
		$this->assertSame( 'http://10.0.0.128:8080/stock', $r['url'] );
		$this->assertSame( 'b2b', $r['headers']['X-PM-Site'] );
		$expected = Woo2Odoo_Stock_Service::signature( self::SECRET, $r['headers']['X-PM-Timestamp'], $r['headers']['X-PM-Nonce'], 'GET', '/stock' );
		$this->assertSame( $expected, $r['headers']['X-PM-Signature'] );
		$this->assertStringNotContainsString( self::SECRET, json_encode( $r ) );
	}

	public function test_each_request_uses_a_new_nonce(): void {
		$seen = array();
		$svc  = $this->service( 200, $this->good_stock(), $seen );
		$svc->stock();
		$svc->stock();
		$this->assertNotSame( $seen[0]['headers']['X-PM-Nonce'], $seen[1]['headers']['X-PM-Nonce'] );
	}

	public function test_stock_returns_sku_to_qty_and_age(): void {
		$v = $this->service( 200, $this->good_stock( 77 ) )->stock();
		$this->assertSame( array( 'A' => 6, 'B' => 0 ), $v['items'] );
		$this->assertSame( 77, $v['age'] );
	}

	/** @dataProvider bad_configs */
	public function test_a_bad_configuration_never_sends_anything( array $over ): void {
		$seen = array();
		try {
			$this->service( 200, $this->good_stock(), $seen, $over )->stock();
			$this->fail( 'expected an exception' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( array(), $seen );
			$this->assertStringNotContainsString( self::SECRET, $e->getMessage() );
		}
	}

	public static function bad_configs(): array {
		return array(
			'no host'       => array( array( 'host' => '' ) ),
			'host with url' => array( array( 'host' => 'http://x/y' ) ),
			'bad port'      => array( array( 'port' => 70000 ) ),
			'no site'       => array( array( 'site' => '' ) ),
			'short secret'  => array( array( 'secret' => 'short' ) ),
		);
	}

	public function test_service_errors_become_exceptions_without_the_body(): void {
		foreach ( array( array( 401, array( 'ok' => false, 'error' => 'unauthorized' ) ), array( 503, array( 'ok' => false, 'error' => 'no_snapshot' ) ), array( 200, 'not json' ), array( 200, array( 'ok' => true ) ) ) as $case ) {
			try {
				$this->service( $case[0], $case[1] )->stock();
				$this->fail( 'expected an exception' );
			} catch ( \RuntimeException $e ) {
				$this->assertNotSame( '', $e->getMessage() );
			}
		}
	}

	public function test_a_malformed_item_is_refused(): void {
		$this->expectException( \RuntimeException::class );
		$this->service( 200, array( 'ok' => true, 'snapshot_age_s' => 1, 'items' => array( array( 'sku' => 'A', 'qty' => '5' ) ) ) )->stock();
	}

	// -- the stock job -------------------------------------------------------------------------

	public function test_job_sets_stock_and_status_from_the_service(): void {
		$a = new Fake_Stock_Product( 'A', 100 );
		$b = new Fake_Stock_Product( 'B', 3 );
		$n = new Fake_Stock_Product( '' );
		$x = new Fake_Stock_Product( 'ZZZ', 9 );
		$stats = ( new Woo2Odoo_Stock_Service_Sync( $this->service( 200, $this->good_stock() ) ) )->run( array( $a, $b, $n, $x ) );
		$this->assertSame( array( 6, 'instock' ), array( $a->stock, $a->status ) );
		$this->assertSame( array( 0, 'outofstock' ), array( $b->stock, $b->status ) );
		$this->assertSame( 9, $x->stock, 'a product the service does not know is left alone' );
		$this->assertSame( array( 2, 0, 1, 1, null ), array( $stats['updated'], $stats['unchanged'], $stats['not_found'], $stats['skipped'], $stats['aborted'] ) );
	}

	public function test_unchanged_products_are_not_saved_again(): void {
		$a = new Fake_Stock_Product( 'A', 6, 'instock' );
		$stats = ( new Woo2Odoo_Stock_Service_Sync( $this->service( 200, $this->good_stock() ) ) )->run( array( $a ) );
		$this->assertSame( array( 0, 1, 0 ), array( $stats['updated'], $stats['unchanged'], $a->saved ) );
	}

	/** @dataProvider failing_services */
	public function test_when_the_service_fails_no_product_changes( int $status, $answer ): void {
		$a     = new Fake_Stock_Product( 'A', 100 );
		$stats = ( new Woo2Odoo_Stock_Service_Sync( $this->service( $status, $answer ) ) )->run( array( $a ) );
		$this->assertNotNull( $stats['aborted'] );
		$this->assertSame( array( 100, 0 ), array( $a->stock, $a->saved ) );
	}

	public static function failing_services(): array {
		return array(
			'server error'   => array( 500, array( 'ok' => false, 'error' => 'internal' ) ),
			'no snapshot'    => array( 503, array( 'ok' => false, 'error' => 'no_snapshot' ) ),
			'empty list'     => array( 200, array( 'ok' => true, 'snapshot_age_s' => 10, 'items' => array() ) ),
			'stale snapshot' => array( 200, array( 'ok' => true, 'snapshot_age_s' => 99999, 'items' => array( array( 'sku' => 'A', 'qty' => 0 ) ) ) ),
			'unknown age'    => array( 200, array( 'ok' => true, 'items' => array( array( 'sku' => 'A', 'qty' => 0 ) ) ) ),
		);
	}

	public function test_a_transport_failure_changes_nothing(): void {
		$svc = new Woo2Odoo_Stock_Service( $this->cfg(), function () {
			throw new \RuntimeException( 'stock service unreachable: http_request_failed' );
		} );
		$a = new Fake_Stock_Product( 'A', 100 );
		$stats = ( new Woo2Odoo_Stock_Service_Sync( $svc ) )->run( array( $a ) );
		$this->assertStringContainsString( 'unreachable', $stats['aborted'] );
		$this->assertSame( 100, $a->stock );
	}
}
