<?php
/**
 * Woo2Odoo_Deferred Class File
 *
 * Runs small jobs after the page has been delivered to the visitor, so a slow or dead stock service
 * never makes a cart update or a checkout wait. Jobs are queued during the request and run on the
 * `shutdown` action: under PHP-FPM `fastcgi_finish_request()` first hands the response to the visitor;
 * elsewhere (CLI, cron) the jobs simply run at the end of the request.
 *
 * Best effort by design: a job that throws is logged and dropped, never retried.
 *
 * @package Woo2Odoo
 */
namespace Woo2Odoo;

use Throwable;

/**
 * Class Woo2Odoo_Deferred
 */
class Woo2Odoo_Deferred {

	/** @var array<int,callable> */
	private static array $queue = array();

	private static bool $hooked = false;

	/** Queue a job for the end of the request. */
	public static function defer( callable $job ): void {
		self::$queue[] = $job;
		if ( ! self::$hooked ) {
			self::$hooked = true;
			// Late, so WooCommerce has already saved the session and the visitor's cookie is out.
			add_action( 'shutdown', array( __CLASS__, 'flush' ), PHP_INT_MAX );
		}
	}

	/** Deliver the response, then run the queued jobs. Public so tests can run the queue. */
	public static function flush(): void {
		if ( ! self::$queue ) {
			return;
		}
		$jobs        = self::$queue;
		self::$queue = array();
		if ( function_exists( 'ignore_user_abort' ) ) {
			ignore_user_abort( true );
		}
		if ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
		}
		foreach ( $jobs as $job ) {
			try {
				$job();
			} catch ( Throwable $e ) {
				if ( function_exists( 'wc_get_logger' ) ) {
					wc_get_logger()->log( 'warning', 'deferred stock job failed: ' . $e->getMessage(), array( 'source' => 'woo2odoo-reservations' ) );
				}
			}
		}
	}

	/** Number of queued jobs (tests). */
	public static function pending(): int {
		return count( self::$queue );
	}
}
