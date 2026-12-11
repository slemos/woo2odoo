<?php
/**
 * Woo2Odoo_Config Class File
 *
 * Single place that reads the integration settings that change WHAT is sent to
 * Odoo (master switch, origin prefix, fiscal data source, partner matching,
 * fee/shipping products, salesperson/team, shadow mode).
 *
 * Every getter returns the value that reproduces the historical (v1.6.1)
 * behaviour when the option is unset, so an existing installation that never
 * saved any of these settings keeps sending exactly the same payloads.
 *
 * @package Woo2Odoo
 */
namespace Woo2Odoo;

/**
 * Class Woo2Odoo_Config
 */
class Woo2Odoo_Config {

	/** Option that holds the "Export" tab settings. */
	public const OPTION_EXPORT = 'Woo2Odoo-plugin-export';

	/** Shipping product used before it became configurable. */
	public const LEGACY_SHIPPING_PRODUCT_ID = 1229;

	/** Fiscal data source: user meta for logged-in buyers, order meta for guests (v1.6.1). */
	public const FISCAL_SOURCE_LEGACY = 'legacy';

	/** Fiscal data source: order meta first, user meta as fallback. */
	public const FISCAL_SOURCE_ORDER_FIRST = 'order_first';

	/**
	 * Raw value of one "Export" tab setting.
	 *
	 * @param string $key           Setting key.
	 * @param mixed  $default_value Value when unset.
	 * @return mixed
	 */
	public static function get( string $key, $default_value = '' ) {
		$values = get_option( self::OPTION_EXPORT, array() );
		if ( is_array( $values ) && isset( $values[ $key ] ) ) {
			return $values[ $key ];
		}
		return $default_value;
	}

	/**
	 * Master switch, raw value: may the plugin talk to Odoo or to the stock service at all?
	 *
	 * Disabled ONLY when explicitly turned off, so an installation that never
	 * stored `export_order` (or stored the old checkbox value 'true') keeps
	 * syncing exactly as before:
	 *  - constant WOO2ODOO_SYNC_DISABLED === true (wp-config.php, works before
	 *    the plugin is ever configured, e.g. on a freshly activated site), or
	 *  - setting export_order === 'false'.
	 *
	 * @return bool
	 */
	private static function master_enabled(): bool {
		if ( defined( 'WOO2ODOO_SYNC_DISABLED' ) && true === constant( 'WOO2ODOO_SYNC_DISABLED' ) ) {
			return false;
		}
		return 'false' !== self::get( 'export_order', '' );
	}

	/**
	 * May orders, refunds, cancellations and customers go to Odoo?
	 *
	 * Needs the master switch ON and the orders switch ON. The orders switch is the
	 * setting `sync_orders` ('false' = off, unset = on) or, before the plugin is
	 * configured, the constant WOO2ODOO_ORDERS_DISABLED === true. A store that only
	 * wants the stock (the B2B site) turns this one off and leaves the master on.
	 * The result passes through the `woo2odoo_sync_enabled` filter.
	 *
	 * @return bool
	 */
	public static function sync_enabled(): bool {
		$enabled = self::master_enabled();
		if ( $enabled && defined( 'WOO2ODOO_ORDERS_DISABLED' ) && true === constant( 'WOO2ODOO_ORDERS_DISABLED' ) ) {
			$enabled = false;
		} elseif ( $enabled && 'false' === self::get( 'sync_orders', '' ) ) {
			$enabled = false;
		}
		return (bool) apply_filters( 'woo2odoo_sync_enabled', $enabled );
	}

	/**
	 * May the scheduled stock job update WooCommerce stock? Follows the master switch
	 * only, so it keeps running when orders are switched off. Filter: `woo2odoo_stock_enabled`.
	 *
	 * @return bool
	 */
	public static function stock_enabled(): bool {
		return (bool) apply_filters( 'woo2odoo_stock_enabled', self::master_enabled() );
	}

	/** Where the stock numbers come from: Odoo directly (default) or the stock service. */
	public const STOCK_SOURCE_ODOO    = 'odoo';
	public const STOCK_SOURCE_SERVICE = 'service';

	/**
	 * @return string One of the STOCK_SOURCE_* constants.
	 */
	public static function stock_source(): string {
		return self::STOCK_SOURCE_SERVICE === self::get( 'stock_source', self::STOCK_SOURCE_ODOO )
			? self::STOCK_SOURCE_SERVICE
			: self::STOCK_SOURCE_ODOO;
	}

	/** Cron schedule of the stock job every five minutes (only meaningful with the stock service as source). */
	public const FREQ_5MIN = 'woo2odoo_every_5_minutes';

	/**
	 * Cron schedule for the stock job from the saved export settings. The 5-minute schedule is only honoured
	 * when the stock comes from the service: reading Odoo product by product that often is not allowed.
	 *
	 * @param array $export Export settings.
	 */
	public static function stock_frequency( array $export ): string {
		$frequency = (string) ( $export['odoo_import_stocks_frequency'] ?? 'daily' );
		if ( self::FREQ_5MIN === $frequency && self::STOCK_SOURCE_SERVICE !== (string) ( $export['stock_source'] ?? '' ) ) {
			return 'hourly';
		}
		return $frequency;
	}

	/** Cart and order holds in the stock service: off, shadow (read-only check, logs what would be refused) or on. */
	public static function reservations_mode(): string {
		$mode = (string) self::get( 'stock_reservations', 'off' );
		return in_array( $mode, array( 'shadow', 'on' ), true ) ? $mode : 'off';
	}

	/**
	 * Seconds a cart hold lasts, from the setting in minutes. Null = let the service use its own default.
	 *
	 * @return int|null
	 */
	public static function reservation_ttl_s(): ?int {
		$minutes = (int) self::get( 'reservation_ttl_minutes', 0 );
		return $minutes > 0 ? $minutes * 60 : null;
	}

	/**
	 * Connection settings of the stock service. The secret comes from the constant
	 * WOO2ODOO_STOCK_SECRET (wp-config.php, preferred) or else the saved setting.
	 *
	 * @return array{host:string,port:int,site:string,secret:string,timeout:float}
	 */
	public static function stock_service(): array {
		$secret = defined( 'WOO2ODOO_STOCK_SECRET' ) ? (string) constant( 'WOO2ODOO_STOCK_SECRET' ) : (string) self::get( 'stock_service_secret', '' );
		$port   = (int) self::get( 'stock_service_port', 8080 );
		$timeout = (float) self::get( 'stock_service_timeout', 5 );
		return array(
			'host'    => trim( (string) self::get( 'stock_service_host', '' ) ),
			'port'    => $port > 0 ? $port : 8080,
			'site'    => trim( (string) self::get( 'stock_service_site', '' ) ),
			'secret'  => trim( $secret ),
			'timeout' => $timeout > 0 ? min( $timeout, 30.0 ) : 5.0,
		);
	}

	/**
	 * Prefix prepended to the WC order id in sale.order `origin` /
	 * `client_order_ref` and in payment references. Empty by default.
	 *
	 * @return string
	 */
	public static function origin_prefix(): string {
		$prefix = trim( (string) self::get( 'origin_prefix', '' ) );
		return (string) apply_filters( 'woo2odoo_origin_prefix', $prefix );
	}

	/**
	 * Reference that identifies a WC order in Odoo: prefix + order id.
	 *
	 * @param int|string $order_id WooCommerce order id.
	 * @return string
	 */
	public static function order_ref( $order_id ): string {
		return self::origin_prefix() . $order_id;
	}

	/**
	 * Where fiscal data (invoice type, RUTs, giro, razón social) is read from.
	 *
	 * @return string One of the FISCAL_SOURCE_* constants.
	 */
	public static function fiscal_source(): string {
		$value = (string) self::get( 'fiscal_source', self::FISCAL_SOURCE_LEGACY );
		return self::FISCAL_SOURCE_ORDER_FIRST === $value ? self::FISCAL_SOURCE_ORDER_FIRST : self::FISCAL_SOURCE_LEGACY;
	}

	/**
	 * Whether partners are matched by RUT before the email search. Off by default.
	 *
	 * @return bool
	 */
	public static function partner_match_by_rut(): bool {
		return 'true' === self::get( 'partner_match_rut', 'false' );
	}

	/**
	 * Odoo service product for WC fee lines: product id (numeric) or SKU.
	 * Empty (default) = fee lines are not sent, as before.
	 *
	 * @return string
	 */
	public static function fee_product(): string {
		return trim( (string) self::get( 'fee_product', '' ) );
	}

	/**
	 * Odoo product id used for the shipping line.
	 *
	 * @return int
	 */
	public static function shipping_product_id(): int {
		$value = (int) self::get( 'shipping_product_id', 0 );
		return $value > 0 ? $value : self::LEGACY_SHIPPING_PRODUCT_ID;
	}

	/**
	 * Odoo res.users id set as salesperson (`user_id`), 0 = leave Odoo's default.
	 *
	 * @return int
	 */
	public static function salesperson_user_id(): int {
		return max( 0, (int) apply_filters( 'woo2odoo_salesperson_user_id', (int) self::get( 'salesperson_user_id', 0 ) ) );
	}

	/**
	 * Odoo crm.team id set as sales team (`team_id`), 0 = leave Odoo's default.
	 *
	 * @return int
	 */
	public static function sales_team_id(): int {
		return max( 0, (int) apply_filters( 'woo2odoo_sales_team_id', (int) self::get( 'sales_team_id', 0 ) ) );
	}

	/**
	 * Shadow mode: Odoo writes are logged and faked, reads still hit Odoo.
	 * On with the constant WOO2ODOO_SHADOW_MODE === true or setting shadow_mode = 'true'.
	 *
	 * @return bool
	 */
	public static function shadow_mode(): bool {
		if ( defined( 'WOO2ODOO_SHADOW_MODE' ) && true === constant( 'WOO2ODOO_SHADOW_MODE' ) ) {
			return true;
		}
		return 'true' === self::get( 'shadow_mode', 'false' );
	}
}
