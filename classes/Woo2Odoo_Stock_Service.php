<?php
/**
 * Woo2Odoo_Stock_Service Class File
 *
 * Signed HTTP client for the stock service (pm-stock, "Woo2Odoo Stock Sync"). It only
 * reads: the whole stock view of this site (`/stock`) and the site limits (`/limits`).
 *
 * Every request carries X-PM-Site, X-PM-Timestamp, X-PM-Nonce and X-PM-Signature =
 * HMAC-SHA256(secret, "timestamp\nnonce\nMETHOD\npath?query\nbody"). The secret never travels.
 *
 * @package Woo2Odoo
 */
namespace Woo2Odoo;

use RuntimeException;

/**
 * Class Woo2Odoo_Stock_Service
 */
class Woo2Odoo_Stock_Service {

	/** @var array{host:string,port:int,site:string,secret:string,timeout:float} */
	private array $cfg;

	/** @var callable(string,string,array,string,float):array{0:int,1:string} */
	private $transport;

	/**
	 * @param array|null    $cfg       Connection settings; default: Woo2Odoo_Config::stock_service().
	 * @param callable|null $transport fn( method, url, headers, body, timeout ) => [ status, body ]; tests inject a fake.
	 */
	public function __construct( ?array $cfg = null, ?callable $transport = null ) {
		$this->cfg       = $cfg ?? Woo2Odoo_Config::stock_service();
		$this->transport = $transport ?? array( $this, 'wp_transport' );
	}

	/**
	 * Signature of one request. Static and pure so the tests can pin it to the service's own.
	 */
	public static function signature( string $secret, string $timestamp, string $nonce, string $method, string $target, string $body = '' ): string {
		return hash_hmac( 'sha256', $timestamp . "\n" . $nonce . "\n" . strtoupper( $method ) . "\n" . $target . "\n" . $body, $secret );
	}

	/**
	 * Throw unless host, port, site and secret look usable.
	 *
	 * @throws \RuntimeException With a message that never contains the secret.
	 */
	public function assert_configured(): void {
		$c = $this->cfg;
		if ( '' === $c['host'] || ! preg_match( '/^[A-Za-z0-9.\-]+$/', $c['host'] ) ) {
			throw new RuntimeException( 'stock service host is missing or invalid' );
		}
		if ( $c['port'] < 1 || $c['port'] > 65535 ) {
			throw new RuntimeException( 'stock service port is invalid' );
		}
		if ( '' === $c['site'] || ! preg_match( '/^[A-Za-z0-9_\-]+$/', $c['site'] ) ) {
			throw new RuntimeException( 'stock service site id is missing or invalid' );
		}
		if ( strlen( $c['secret'] ) < 32 ) {
			throw new RuntimeException( 'stock service secret is missing (at least 32 characters)' );
		}
	}

	/**
	 * Signed request. Returns the HTTP status and the decoded JSON (null if the answer is not JSON).
	 *
	 * @param string      $method  GET or POST.
	 * @param string      $target  Path with optional query.
	 * @param string      $body    Raw JSON body (it is exactly what gets signed and sent).
	 * @param float|null  $timeout Seconds; default: the configured timeout.
	 * @param string|null $idem    Idempotency-Key for POST.
	 * @return array{0:int,1:?array}
	 * @throws \RuntimeException On configuration or transport errors.
	 */
	public function request( string $method, string $target, string $body = '', ?float $timeout = null, ?string $idem = null ): array {
		$this->assert_configured();
		$ts      = (string) time();
		$nonce   = bin2hex( random_bytes( 12 ) );
		$headers = array(
			'X-PM-Site'      => $this->cfg['site'],
			'X-PM-Timestamp' => $ts,
			'X-PM-Nonce'     => $nonce,
			'X-PM-Signature' => self::signature( $this->cfg['secret'], $ts, $nonce, $method, $target, $body ),
		);
		if ( '' !== $body ) {
			$headers['Content-Type'] = 'application/json';
		}
		if ( null !== $idem ) {
			$headers['Idempotency-Key'] = $idem;
		}
		$url = 'http://' . $this->cfg['host'] . ':' . $this->cfg['port'] . $target;

		list( $status, $raw ) = call_user_func( $this->transport, $method, $url, $headers, $body, $timeout ?? $this->cfg['timeout'] );
		$data = json_decode( (string) $raw, true );
		return array( (int) $status, is_array( $data ) ? $data : null );
	}

	/**
	 * Signed GET.
	 *
	 * @param string $target Path with optional query, e.g. "/stock".
	 * @return array Decoded JSON answer (always has ok = true).
	 * @throws \RuntimeException On configuration, transport, HTTP or service errors.
	 */
	public function get( string $target ): array {
		list( $status, $data ) = $this->request( 'GET', $target );
		if ( $status < 200 || $status >= 300 || null === $data || empty( $data['ok'] ) ) {
			$code = null !== $data && isset( $data['error'] ) ? (string) $data['error'] : 'bad_answer';
			throw new \RuntimeException( sprintf( 'stock service answered HTTP %d (%s)', $status, preg_replace( '/[^a-z_]/', '', $code ) ) );
		}
		return $data;
	}

	/**
	 * Signed POST of a JSON object. Does NOT throw on a refusal (409 and friends): the caller reads the status.
	 *
	 * @param string      $target  Path.
	 * @param array       $body    Data to send.
	 * @param string|null $idem    Idempotency-Key.
	 * @param float|null  $timeout Seconds.
	 * @return array{0:int,1:?array}
	 * @throws \RuntimeException On configuration or transport errors.
	 */
	public function post( string $target, array $body, ?string $idem = null, ?float $timeout = null ): array {
		return $this->request( 'POST', $target, (string) wp_json_encode( $body ), $timeout, $idem );
	}

	/** The limits of this site; the admin "test connection" call. */
	public function limits(): array {
		return $this->get( '/limits' );
	}

	/**
	 * The whole stock view of this site.
	 *
	 * @return array{items:array<string,int>,age:?int} sku => quantity, and the age of the Odoo snapshot in seconds.
	 * @throws \RuntimeException When the answer is not a usable list.
	 */
	public function stock(): array {
		$data = $this->get( '/stock' );
		if ( ! isset( $data['items'] ) || ! is_array( $data['items'] ) ) {
			throw new RuntimeException( 'stock service answer has no items' );
		}
		$items = array();
		foreach ( $data['items'] as $row ) {
			if ( ! is_array( $row ) || ! isset( $row['sku'], $row['qty'] ) || ! is_string( $row['sku'] ) || ! is_int( $row['qty'] ) ) {
				throw new RuntimeException( 'stock service answer has a malformed item' );
			}
			$items[ $row['sku'] ] = $row['qty'];
		}
		return array(
			'items' => $items,
			'age'   => isset( $data['snapshot_age_s'] ) && is_int( $data['snapshot_age_s'] ) ? $data['snapshot_age_s'] : null,
		);
	}

	/**
	 * Default transport: wp_remote_request, no redirects (the service never redirects).
	 *
	 * @return array{0:int,1:string}
	 * @throws \RuntimeException On a transport failure (never includes headers).
	 */
	public function wp_transport( string $method, string $url, array $headers, string $body, float $timeout ): array {
		$res = wp_remote_request(
			$url,
			array(
				'method'      => $method,
				'headers'     => $headers,
				'body'        => '' === $body ? null : $body,
				'timeout'     => $timeout,
				'redirection' => 0,
			)
		);
		if ( is_wp_error( $res ) ) {
			throw new RuntimeException( 'stock service unreachable: ' . $res->get_error_code() );
		}
		return array( (int) wp_remote_retrieve_response_code( $res ), (string) wp_remote_retrieve_body( $res ) );
	}
}
