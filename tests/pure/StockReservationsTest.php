<?php
/**
 * Tests for the cart / order holds client: modes, refusals, fail-open and request shapes.
 * The service is a closure; nothing leaves the process.
 *
 * @package Woo2Odoo
 */

// phpcs:ignoreFile

use Woo2Odoo\Woo2Odoo_Stock_Reservations;
use Woo2Odoo\Woo2Odoo_Stock_Service;

/**
 * @covers \Woo2Odoo\Woo2Odoo_Stock_Reservations
 * @covers \Woo2Odoo\Woo2Odoo_Stock_Service
 */
class StockReservationsTest extends Woo2Odoo_Pure_TestCase {

	/** @var array<int,array> */
	private array $seen = array();

	/** @param callable|array $answer fn(method,url,body) => [status, payload] or a fixed [status, payload]. */
	private function res( $answer ): Woo2Odoo_Stock_Reservations {
		$this->seen = array();
		$cfg        = array( 'host' => '10.0.0.1', 'port' => 8080, 'site' => 'b2b', 'secret' => str_repeat( 's', 40 ), 'timeout' => 5.0 );
		$transport  = function ( $method, $url, $headers, $body, $timeout ) use ( $answer ) {
			$this->seen[] = compact( 'method', 'url', 'headers', 'body', 'timeout' );
			$r            = is_callable( $answer ) ? $answer( $method, $url, $body ) : $answer;
			if ( $r instanceof \Throwable ) {
				throw $r;
			}
			return array( $r[0], json_encode( $r[1] ) );
		};
		return new Woo2Odoo_Stock_Reservations( new Woo2Odoo_Stock_Service( $cfg, $transport ) );
	}

	private function mode( string $mode ): void {
		$this->set_export( array( 'stock_reservations' => $mode ) );
	}

	public function test_off_sends_nothing(): void {
		$r = $this->res( array( 200, array( 'ok' => true ) ) );
		$this->assertTrue( $r->cart( 'u1', array( 'A' => 2 ) )['ok'] );
		$r->order( 'u1', '9', array( 'A' => 2 ) );
		$r->order_status( '9', 'cancelled' );
		$r->order_synced( '9', 5 );
		$this->assertSame( array(), $this->seen );
	}

	public function test_on_reserves_the_whole_cart_with_ttl_and_a_short_timeout(): void {
		$this->mode( 'on' );
		$this->set_export( array( 'reservation_ttl_minutes' => '90' ) );
		$r   = $this->res( array( 200, array( 'ok' => true ) ) );
		$out = $r->cart( 'u7', array( 'A' => 4, 'B' => 0 ), 'a@b.cl', '7' );
		$this->assertSame( array( true, false ), array( $out['ok'], $out['degraded'] ) );
		$sent = $this->seen[0];
		$this->assertSame( 'http://10.0.0.1:8080/reserve', $sent['url'] );
		$this->assertSame( 0.8, $sent['timeout'] );
		$this->assertSame(
			array( 'ref' => 'u7', 'items' => array( array( 'sku' => 'A', 'qty' => 4 ) ), 'ttl_s' => 5400, 'email' => 'a@b.cl', 'user_ref' => '7' ),
			json_decode( $sent['body'], true )
		);
		$expected = Woo2Odoo_Stock_Service::signature( str_repeat( 's', 40 ), $sent['headers']['X-PM-Timestamp'], $sent['headers']['X-PM-Nonce'], 'POST', '/reserve', $sent['body'] );
		$this->assertSame( $expected, $sent['headers']['X-PM-Signature'], 'the body that is signed is the body that is sent' );
	}

	public function test_without_a_ttl_setting_the_service_default_is_used(): void {
		$this->mode( 'on' );
		$this->res( array( 200, array( 'ok' => true ) ) )->cart( 'u1', array( 'A' => 1 ) );
		$this->assertArrayNotHasKey( 'ttl_s', json_decode( $this->seen[0]['body'], true ) );
	}

	public function test_a_refusal_blocks_and_carries_the_numbers(): void {
		$this->mode( 'on' );
		$short = array( array( 'sku' => 'A', 'requested' => 9, 'available' => 3, 'reason' => 'insufficient_stock' ) );
		$out   = $this->res( array( 409, array( 'ok' => false, 'error' => 'insufficient_stock', 'items' => $short ) ) )->cart( 'u1', array( 'A' => 9 ) );
		$this->assertFalse( $out['ok'] );
		$this->assertSame( $short, $out['short'] );
	}

	public function test_an_empty_cart_releases(): void {
		$this->mode( 'on' );
		$this->res( array( 200, array( 'ok' => true ) ) )->cart( 'u1', array() );
		$this->assertSame( array( '/release', array( 'ref' => 'u1' ) ), array( substr( $this->seen[0]['url'], strlen( 'http://10.0.0.1:8080' ) ), json_decode( $this->seen[0]['body'], true ) ) );
	}

	/** @dataProvider failing_answers */
	public function test_when_the_service_fails_the_customer_is_never_blocked( $answer ): void {
		$this->mode( 'on' );
		$out = $this->res( $answer )->cart( 'u1', array( 'A' => 9 ) );
		$this->assertTrue( $out['ok'] );
		$this->assertTrue( $out['degraded'] );
	}

	public static function failing_answers(): array {
		return array(
			'timeout/unreachable' => array( new \RuntimeException( 'stock service unreachable: http_request_failed' ) ),
			'server error'        => array( array( 500, array( 'ok' => false, 'error' => 'internal' ) ) ),
			'bad signature'       => array( array( 401, array( 'ok' => false, 'error' => 'unauthorized' ) ) ),
			'no snapshot'         => array( array( 503, array( 'ok' => false, 'error' => 'no_snapshot' ) ) ),
		);
	}

	public function test_shadow_only_reads_and_never_blocks(): void {
		$this->mode( 'shadow' );
		$r   = $this->res( fn( $m, $url ) => array( 200, array( 'ok' => true, 'sku' => 'A', 'view' => 3, 'reservable' => 3, 'mine' => 0 ) ) );
		$out = $r->cart( 'u1', array( 'A' => 9 ) );
		$this->assertTrue( $out['ok'] );
		$this->assertSame( 'GET', $this->seen[0]['method'] );
		$this->assertStringContainsString( '/available?sku=A&ref=u1', $this->seen[0]['url'] );
		$this->assertCount( 1, $this->seen );
		$r->order( 'u1', '5', array( 'A' => 9 ) );
		$r->order_status( '5', 'cancelled' );
		$this->assertCount( 1, $this->seen, 'shadow writes nothing' );
	}

	public function test_shadow_survives_a_dead_service(): void {
		$this->mode( 'shadow' );
		$out = $this->res( new \RuntimeException( 'unreachable' ) )->cart( 'u1', array( 'A' => 1 ) );
		$this->assertSame( array( true, true ), array( $out['ok'], $out['degraded'] ) );
	}

	public function test_order_uses_an_idempotency_key_and_refusal_is_reported(): void {
		$this->mode( 'on' );
		$r = $this->res( array( 409, array( 'ok' => false, 'error' => 'insufficient_stock', 'items' => array( array( 'sku' => 'A', 'available' => 0 ) ) ) ) );
		$out = $r->order( 'u1', '55', array( 'A' => 2 ), 'a@b.cl' );
		$this->assertFalse( $out['ok'] );
		$this->assertSame( 'order-55', $this->seen[0]['headers']['Idempotency-Key'] );
		$this->assertSame( 'http://10.0.0.1:8080/order', $this->seen[0]['url'] );
	}

	public function test_status_and_synced_notifications_never_throw(): void {
		$this->mode( 'on' );
		$r = $this->res( new \RuntimeException( 'unreachable' ) );
		$r->order_status( '5', 'cancelled' );
		$r->order_synced( '5', 77 );
		$this->assertCount( 2, $this->seen );
		$r = $this->res( array( 200, array( 'ok' => true ) ) );
		$r->order_synced( '5', 77 );
		$this->assertSame( array( 'order_id' => '5', 'odoo_order_id' => '77' ), json_decode( $this->seen[0]['body'], true ) );
	}

	public function test_renewal_is_skipped_while_nothing_changed(): void {
		$this->assertTrue( Woo2Odoo_Stock_Reservations::should_send( null, 'h', 1000, 3600 ) );
		$this->assertTrue( Woo2Odoo_Stock_Reservations::should_send( array( 'hash' => 'old', 'at' => 1000 ), 'h', 1001, 3600 ) );
		$this->assertFalse( Woo2Odoo_Stock_Reservations::should_send( array( 'hash' => 'h', 'at' => 1000 ), 'h', 1500, 3600 ) );
		$this->assertTrue( Woo2Odoo_Stock_Reservations::should_send( array( 'hash' => 'h', 'at' => 1000 ), 'h', 2300, 3600 ), 'renewed after a third of the hold' );
	}

	public function test_a_synced_order_announces_itself_once_with_its_sale_order_id(): void {
		$this->set_export( array( 'payment_journal_id' => '14' ) );
		$this->make_order( 701 );
		$manager = new \Woo2Odoo\Woo2Odoo_Order_Manager( $this->client( new FakeOdooRpc() ) );
		$manager->order_sync( 701 );
		$events = array_values( array_filter( WP_Stub_State::$actions, fn( $a ) => 'woo2odoo_order_synced' === $a[0] ) );
		$this->assertCount( 1, $events );
		$this->assertSame( 701, $events[0][1][0] );
		$this->assertGreaterThan( 0, $events[0][1][1] );
	}

	public function test_a_store_with_orders_off_never_announces(): void {
		$this->set_export( array( 'sync_orders' => 'false' ) );
		$this->make_order( 702 );
		( new \Woo2Odoo\Woo2Odoo_Order_Manager( $this->client( new FakeOdooRpc() ) ) )->order_sync( 702 );
		$this->assertSame( array(), WP_Stub_State::$actions );
	}

	public function test_shadow_reads_with_the_short_timeout_and_keeps_checking_after_an_unknown_sku(): void {
		$this->mode( 'shadow' );
		$r = $this->res(
			fn( $m, $url ) => str_contains( $url, 'sku=UNKNOWN' )
				? array( 404, array( 'ok' => false, 'error' => 'unknown_sku' ) )
				: array( 200, array( 'ok' => true, 'sku' => 'B', 'view' => 1, 'reservable' => 1, 'mine' => 0 ) )
		);
		$r->cart( 'u1', array( 'UNKNOWN' => 1, 'B' => 5 ) );
		$this->assertCount( 2, $this->seen, 'the second line is still checked' );
		$this->assertSame( array( 0.8, 0.8 ), array( $this->seen[0]['timeout'], $this->seen[1]['timeout'] ) );
	}

	public function test_shadow_stops_and_reports_degraded_on_a_server_error(): void {
		$this->mode( 'shadow' );
		$out = $this->res( array( 500, array( 'ok' => false, 'error' => 'internal' ) ) )->cart( 'u1', array( 'A' => 1, 'B' => 1 ) );
		$this->assertCount( 1, $this->seen );
		$this->assertTrue( $out['degraded'] );
	}

	public function test_deferred_jobs_run_once_in_order_and_a_failing_job_does_not_stop_the_rest(): void {
		$ran = array();
		\Woo2Odoo\Woo2Odoo_Deferred::defer( function () use ( &$ran ) { $ran[] = 'a'; } );
		\Woo2Odoo\Woo2Odoo_Deferred::defer( function () { throw new \RuntimeException( 'boom' ); } );
		\Woo2Odoo\Woo2Odoo_Deferred::defer( function () use ( &$ran ) { $ran[] = 'c'; } );
		$this->assertSame( array(), $ran, 'nothing runs while the request is still being served' );
		$this->assertSame( 3, \Woo2Odoo\Woo2Odoo_Deferred::pending() );
		\Woo2Odoo\Woo2Odoo_Deferred::flush();
		\Woo2Odoo\Woo2Odoo_Deferred::flush();
		$this->assertSame( array( 'a', 'c' ), $ran );
		$this->assertSame( 0, \Woo2Odoo\Woo2Odoo_Deferred::pending() );
	}

	public function test_the_five_minute_schedule_needs_the_stock_service(): void {
		$five = \Woo2Odoo\Woo2Odoo_Config::FREQ_5MIN;
		$this->assertSame( $five, \Woo2Odoo\Woo2Odoo_Config::stock_frequency( array( 'odoo_import_stocks_frequency' => $five, 'stock_source' => 'service' ) ) );
		$this->assertSame( 'hourly', \Woo2Odoo\Woo2Odoo_Config::stock_frequency( array( 'odoo_import_stocks_frequency' => $five, 'stock_source' => 'odoo' ) ) );
		$this->assertSame( 'hourly', \Woo2Odoo\Woo2Odoo_Config::stock_frequency( array( 'odoo_import_stocks_frequency' => $five ) ) );
		$this->assertSame( 'daily', \Woo2Odoo\Woo2Odoo_Config::stock_frequency( array() ) );
		$this->assertSame( 'twicedaily', \Woo2Odoo\Woo2Odoo_Config::stock_frequency( array( 'odoo_import_stocks_frequency' => 'twicedaily', 'stock_source' => 'service' ) ) );
	}

	public function test_the_order_note_says_what_is_missing(): void {
		$text = \Woo2Odoo\Woo2Odoo_Stock_Reservations_Hooks::describe( array( array( 'sku' => 'A', 'requested' => 3, 'available' => 1 ) ) );
		$this->assertSame( 'A: pedido 3, disponible 1', $text );
	}
}
