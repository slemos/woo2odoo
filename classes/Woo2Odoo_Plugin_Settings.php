<?php
/**
 * Woo2Odoo_Plugin_Settings Class
 *
 * Text Domain: woo2odoo-plugin
 * Domain Path: /languages/
 *
 * @class Woo2Odoo_Plugin_Settings
 * @version 1.0.0
 * @since 1.0.0
 * @package Woo2Odoo_Plugin
 * @author Jeffikus
 */
namespace Woo2Odoo;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly
}

// phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
final class Woo2Odoo_Plugin_Settings {
	/**
	 * The single instance of Woo2Odoo_Plugin_Admin.
	 * @var     object
	 * @access  private
	 * @since   1.0.0
	 */
	private static $instance = null;

	/**
	 * Whether or not a 'select' field is present.
	 * @var     boolean
	 * @access  private
	 * @since   1.0.0
	 */
	private $has_select;

	private $odooclient;

	/**
	 * Main Woo2Odoo_Plugin_Settings Instance
	 *
	 * Ensures only one instance of Woo2Odoo_Plugin_Settings is loaded or can be loaded.
	 *
	 * @since 1.0.0
	 * @static
	 * @return Main Woo2Odoo_Plugin_Settings instance
	 */
	public static function instance() {
		if ( is_null( self::$instance ) ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor function.
	 * @access  public
	 * @since   1.0.0
	 */
	public function __construct() {
	}

	/**
	 * Validate the settings.
	 * @access  public
	 * @since   1.0.0
	 * @param   array $input Inputted data.
	 * @param   string $section field section.
	 * @return  array        Validated data.
	 */
	public function validate_settings( $input, $section ) {
		if ( is_array( $input ) && 0 < count( $input ) ) {
			$fields = $this->get_settings_fields( $section );

			foreach ( $input as $k => $v ) {
				if ( ! isset( $fields[ $k ] ) ) {
					continue;
				}

				// Determine if a method is available for validating this field.
				$method = 'validate_field_' . $fields[ $k ]['type'];

				if ( ! method_exists( $this, $method ) ) {
					if ( true === (bool) apply_filters( 'woo2odoo_plugin_validate_field_' . $fields[ $k ]['type'] . '_use_default', true ) ) {
						$method = 'validate_field_text';
					} else {
						$method = '';
					}
				}

				// If we have an internal method for validation, filter and apply it.
				if ( '' !== $method ) {
					add_filter( 'woo2odoo_plugin_validate_field_' . $fields[ $k ]['type'], array( $this, $method ) );
				}

				$method_output = apply_filters( 'woo2odoo_plugin_validate_field_' . $fields[ $k ]['type'], $v, $fields[ $k ] );

				if ( ! is_wp_error( $method_output ) ) {
					$input[ $k ] = $method_output;
				}
			}
		}

		// An unchecked checkbox is not submitted at all, so it would silently fall back
		// to its default on the next read. The Test / Debug tab has default-ON options
		// (e.g. "Skip refund sync") that must be switchable off, so store them explicitly.
		if ( Woo2Odoo_Test_Orders::SECTION === $section ) {
			$input = is_array( $input ) ? $input : array();
			foreach ( $this->get_settings_fields( $section ) as $k => $field ) {
				if ( 'checkbox' === $field['type'] && ! isset( $input[ $k ] ) ) {
					$input[ $k ] = 'false';
				}
			}
		}
		return $input;
	}

	/**
	 * Validate the given data, assuming it is from a text input field.
	 * @access  public
	 * @since   6.0.0
	 * @return  void
	 */
	public function validate_field_text( $v ) {
		return (string) wp_kses_post( $v );
	}

	/**
	 * Validate the given data, assuming it is from a textarea field.
	 * @access  public
	 * @since   6.0.0
	 * @return  void
	 */
	public function validate_field_textarea( $v ) {
		// Allow iframe, object and embed tags in textarea fields.
		$allowed           = wp_kses_allowed_html( 'post' );
		$allowed['iframe'] = array(
			'src'    => true,
			'width'  => true,
			'height' => true,
			'id'     => true,
			'class'  => true,
			'name'   => true,
		);
		$allowed['object'] = array(
			'src'    => true,
			'width'  => true,
			'height' => true,
			'id'     => true,
			'class'  => true,
			'name'   => true,
		);
		$allowed['embed']  = array(
			'src'    => true,
			'width'  => true,
			'height' => true,
			'id'     => true,
			'class'  => true,
			'name'   => true,
		);

		return wp_kses( $v, $allowed );
	}

	/**
	 * Validate the given data, assuming it is from a checkbox input field.
	 * @access public
	 * @since  6.0.0
	 * @param  string $v
	 * @return string
	 */
	public function validate_field_checkbox( $v ) {
		if ( 'true' !== $v ) {
			return 'false';
		} else {
			return 'true';
		}
	}

	/**
	 * Validate the Test / Debug email list: keep valid lines, drop and report the rest.
	 * @access public
	 * @param  string $v Raw textarea value.
	 * @return string    Cleaned list, one pattern per line.
	 */
	public function validate_field_email_patterns( $v ) {
		$result = Woo2Odoo_Test_Orders::sanitize_list( is_string( $v ) ? $v : '' );
		$why    = array(
			'syntax'       => __( 'invalid characters', 'woo2odoo-plugin' ),
			'no_at'        => __( 'must contain exactly one @', 'woo2odoo-plugin' ),
			'broad_domain' => __( 'wildcards are not allowed in the domain', 'woo2odoo-plugin' ),
			'broad_public' => __( 'too broad: it would match everyone on a public mail provider', 'woo2odoo-plugin' ),
		);
		foreach ( $result['rejected'] as $pattern => $problem ) {
			add_settings_error(
				'Woo2Odoo-plugin-' . Woo2Odoo_Test_Orders::SECTION,
				'woo2odoo_test_pattern_' . md5( $pattern ),
				sprintf(
					/* translators: 1: rejected pattern, 2: reason */
					__( 'Test emails: "%1$s" was not saved (%2$s).', 'woo2odoo-plugin' ),
					$pattern,
					isset( $why[ $problem ] ) ? $why[ $problem ] : $problem
				),
				'error'
			);
		}
		return implode( "\n", $result['valid'] );
	}

	/**
	 * Validate the given data, assuming it is from a URL field.
	 * @access public
	 * @since  6.0.0
	 * @param  string $v
	 * @return string
	 */
	public function validate_field_url( $v ) {
		return trim( esc_url( $v ) );
	}

	/**
	 * Render a field of a given type.
	 * @access  public
	 * @since   1.0.0
	 * @param   array $args The field parameters.
	 * @return  void
	 */
	public function render_field( $args ) {
		if ( ! in_array( $args['type'], $this->get_supported_fields(), true ) ) {
			return ''; // Supported field type sanity check.
		}

		// Make sure we have some kind of default, if the key isn't set.
		if ( ! isset( $args['default'] ) ) {
			$args['default'] = '';
		}

		$method = 'render_field_' . $args['type'];

		if ( ! method_exists( $this, $method ) ) {
			$method = 'render_field_text';
		}

		// Construct the key.
		$key = Woo2Odoo_Plugin::instance()->token . '-' . $args['section'] . '[' . $args['id'] . ']';

		echo $this->$method( $key, $args ); /* phpcs:ignore */

		// Output the description, if the current field allows it.
		if ( isset( $args['type'] ) && ! in_array( $args['type'], (array) apply_filters( 'woo2odoo_plugin_no_description_fields', array( 'checkbox' ) ), true ) ) {
			if ( isset( $args['description'] ) ) {
				$description = $args['description'];
				if ( in_array( $args['type'], (array) apply_filters( 'woo2odoo_plugin_new_line_description_fields', array( 'textarea', 'select' ) ), true ) ) {
					$description = wpautop( $description );
				}
				echo '<p class="description">' . wp_kses_post( $description ) . '</p>';
			}
		}
	}

	/**
	 * Retrieve the settings fields details
	 * @access  public
	 * @since   1.0.0
	 * @return  array        Settings fields.
	 */
	public function get_settings_sections() {
		$settings_sections = array();

		$settings_sections['connection']  = __( 'Connection', 'woo2odoo_plugin' );
		$settings_sections['export']      = __( 'Export', 'woo2odoo_plugin' );
		$settings_sections['sync-status'] = __( 'Estado Odoo', 'woo2odoo_plugin' );
		$settings_sections['tools']       = __( 'Tools', 'woo2odoo_plugin' );
		$settings_sections['testing']     = __( 'Test / Debug', 'woo2odoo_plugin' );
		// Add your new sections below here.
		// Admin tabs will be created for each section.
		// Don't forget to add fields for the section in the get_settings_fields() function below
		return (array) apply_filters( 'woo2odoo_plugin_settings_sections', $settings_sections );
	}

	/**
	 * Retrieve the settings fields details
	 * @access  public
	 * @param  string $section field section.
	 * @since   1.0.0
	 * @return  array        Settings fields.
	 */
	public function get_settings_fields( $section ) {
		$settings_fields = array();
		// Declare the default settings fields.

		switch ( $section ) {
			case 'connection':
				$settings_fields['odoo_url']       = array(
					'name'        => __( 'Odoo URL', 'woo2odoo-plugin' ),
					'type'        => 'text',
					'default'     => '',
					'section'     => 'connection',
					'description' => __( 'URL to Odoo', 'woo2odoo-plugin' ),
				);
				$settings_fields['dbname']         = array(
					'name'        => __( 'Database Name', 'woo2odoo-plugin' ),
					'type'        => 'text',
					'default'     => '',
					'section'     => 'connection',
					'description' => __( 'The Database Name for Odoo', 'woo2odoo-plugin' ),
				);
				$settings_fields['odoo_user']      = array(
					'name'        => __( 'Odoo Username', 'woo2odoo-plugin' ),
					'type'        => 'text',
					'default'     => '',
					'section'     => 'connection',
					'description' => __( 'Odoo User Name', 'woo2odoo-plugin' ),
				);
				$settings_fields['odoo_password']  = array(
					'name'        => __( 'Odoo Password', 'woo2odoo-plugin' ),
					'type'        => 'password',
					'default'     => '',
					'section'     => 'connection',
					'description' => __( 'Odoo password for user', 'woo2odoo-plugin' ),
				);
				$settings_fields['odoo_connected'] = array(
					'name'    => __( 'Connection Ok?', 'woo2odoo-plugin' ),
					'type'    => 'connection',
					'default' => '',
					'section' => 'connection',
				);

				break;
			case 'export':
				// Master switch. A select, not a checkbox: an unchecked checkbox is not
				// submitted at all, so "never saved" and "turned off" would look the same.
				// Unset or 'true' (the old checkbox value) = enabled; only 'false' disables.
				$settings_fields['export_order']         = array(
					'name'        => __( 'Sync with Odoo (master switch)', 'woo2odoo-plugin' ),
					'type'        => 'select',
					'default'     => 'true',
					'section'     => 'export',
					'description' => __( 'Disabled: nothing runs, no order, refund, cancellation, customer or stock sync, from any hook or tool. The constant WOO2ODOO_SYNC_DISABLED (wp-config.php) disables it before the plugin is configured.', 'woo2odoo-plugin' ),
					'options'     => array(
						'true'  => __( 'Enabled', 'woo2odoo-plugin' ),
						'false' => __( 'Disabled', 'woo2odoo-plugin' ),
					),
				);
				// Orders-only switch: a store that only wants stock (B2B) turns this off.
				$settings_fields['sync_orders']          = array(
					'name'        => __( 'Send orders and customers to Odoo', 'woo2odoo-plugin' ),
					'type'        => 'select',
					'default'     => 'true',
					'section'     => 'export',
					'description' => __( 'Disabled: WooCommerce orders, refunds, cancellations and customers are NOT sent to Odoo; the stock sync keeps running. Needs the master switch enabled. The constant WOO2ODOO_ORDERS_DISABLED (wp-config.php) does the same before the plugin is configured.', 'woo2odoo-plugin' ),
					'options'     => array(
						'true'  => __( 'Enabled', 'woo2odoo-plugin' ),
						'false' => __( 'Disabled (stock only)', 'woo2odoo-plugin' ),
					),
				);
				$settings_fields['shadow_mode']          = array(
					'name'        => __( 'Shadow mode', 'woo2odoo-plugin' ),
					'type'        => 'checkbox',
					'default'     => 'false',
					'section'     => 'export',
					'description' => __( 'Log every Odoo write (WC logs, source woo2odoo-shadow) and return fake ids instead of writing; reads still query Odoo. WC orders are not modified.', 'woo2odoo-plugin' ),
				);
				$settings_fields['origin_prefix']        = array(
					'name'        => __( 'Order reference prefix', 'woo2odoo-plugin' ),
					'type'        => 'text',
					'default'     => '',
					'section'     => 'export',
					'description' => __( 'Prepended to the WC order id in the sale order origin / customer reference and payment references (e.g. "B2B-"). Required when several stores share one Odoo. Changing it later breaks the lookup of already synced orders.', 'woo2odoo-plugin' ),
				);
				$settings_fields['fiscal_source']        = array(
					'name'        => __( 'Fiscal data source', 'woo2odoo-plugin' ),
					'type'        => 'select',
					'default'     => 'legacy',
					'section'     => 'export',
					'description' => __( 'Where invoice type, RUT, giro and razón social are read from for logged-in buyers.', 'woo2odoo-plugin' ),
					'options'     => array(
						'legacy'      => __( 'Account profile for logged-in buyers, order for guests (default)', 'woo2odoo-plugin' ),
						'order_first' => __( 'Order first, account profile as fallback', 'woo2odoo-plugin' ),
					),
				);
				$settings_fields['partner_match_rut']    = array(
					'name'        => __( 'Match customers by RUT', 'woo2odoo-plugin' ),
					'type'        => 'checkbox',
					'default'     => 'false',
					'section'     => 'export',
					'description' => __( 'Before matching by email, look for an existing Odoo partner with the same RUT.', 'woo2odoo-plugin' ),
				);
				$settings_fields['fee_product']          = array(
					'name'        => __( 'Fee product (id or SKU)', 'woo2odoo-plugin' ),
					'type'        => 'text',
					'default'     => '',
					'section'     => 'export',
					'description' => __( 'Odoo service product used for WC fee lines (e.g. payment surcharges). Empty: fees are not sent.', 'woo2odoo-plugin' ),
				);
				$settings_fields['shipping_product_id']  = array(
					'name'        => __( 'Shipping product id', 'woo2odoo-plugin' ),
					'type'        => 'text',
					'default'     => '',
					'section'     => 'export',
					'description' => __( 'Odoo product id for the shipping line. Empty: 1229.', 'woo2odoo-plugin' ),
				);
				$settings_fields['salesperson_user_id']  = array(
					'name'        => __( 'Salesperson (Odoo user id)', 'woo2odoo-plugin' ),
					'type'        => 'text',
					'default'     => '',
					'section'     => 'export',
					'description' => __( 'Set as user_id on new sale orders. Empty: Odoo default.', 'woo2odoo-plugin' ),
				);
				$settings_fields['sales_team_id']        = array(
					'name'        => __( 'Sales team (Odoo team id)', 'woo2odoo-plugin' ),
					'type'        => 'text',
					'default'     => '',
					'section'     => 'export',
					'description' => __( 'Set as team_id on new sale orders. Empty: Odoo default.', 'woo2odoo-plugin' ),
				);
				$settings_fields['export_order_invoice'] = array(
					'name'        => __( 'Export Invoice', 'woo2odoo-plugin' ),
					'type'        => 'checkbox',
					'default'     => '',
					'section'     => 'export',
					'description' => __( 'Export invoice for paid orders?', 'woo2odoo-plugin' ),
				);
				// Get the company list in Odoo and populate the select field
				$settings_fields['export_order_company'] = array(
					'name'        => __( 'Company', 'woo2odoo-plugin' ),
					'type'        => 'select',
					'default'     => '',
					'section'     => 'export',
					'description' => __( 'Select the company to export orders to', 'woo2odoo-plugin' ),
					'options'     => $this->get_companies_select(),
				);
				// Get the journal list in Odoo and populate the select field
				$settings_fields['export_order_journal']          = array(
					'name'        => __( 'Journal', 'woo2odoo-plugin' ),
					'type'        => 'select',
					'default'     => '',
					'section'     => 'export',
					'description' => __( 'Select the journal to export invoices to', 'woo2odoo-plugin' ),
					'options'     => $this->get_journals_select(),
				);
				$settings_fields['export_order_use_journal_zero'] = array(
					'name'        => __( 'Zero invoice journal', 'woo2odoo-plugin' ),
					'type'        => 'checkbox',
					'default'     => '',
					'section'     => 'export',
					'description' => __( 'Export zero ammount invoices to other journal?', 'woo2odoo-plugin' ),
				);
				$settings_fields['export_order_journal_zero']     = array(
					'name'        => __( 'Zero ammount invoices journal', 'woo2odoo-plugin' ),
					'type'        => 'select',
					'default'     => '',
					'section'     => 'export',
					'description' => __( 'Select the journal to export invoices to', 'woo2odoo-plugin' ),
					'options'     => $this->get_journals_select(),
				);
				$settings_fields['invoice_terms_url'] = array(
					'name'        => __( 'Invoice Terms & Conditions URL', 'woo2odoo-plugin' ),
					'type'        => 'text',
					'default'     => '',
					'section'     => 'export',
					'description' => __( 'URL shown as Terms & Conditions on customer invoices (e.g. https://pink-mask.cl/terminos-y-condiciones/). Leave empty to use Odoo default.', 'woo2odoo-plugin' ),
				);
				$settings_fields['payment_journal_id'] = array(
					'name'        => __( 'Payment Journal (Transbank / MercadoPago)', 'woo2odoo-plugin' ),
					'type'        => 'select',
					'default'     => '',
					'section'     => 'export',
					'description' => __( 'Transit journal for electronic payments (Transbank, MercadoPago). Use a dedicated transit journal — NOT the operational bank account. If not set, outstanding payments will not be created automatically.', 'woo2odoo-plugin' ),
					'options'     => $this->get_payment_journals_select(),
				);
				$settings_fields['odoo_import_update_stocks'] = array(
					'name'        => __( 'Sync Stock from Odoo', 'woo2odoo-plugin' ),
					'type'        => 'checkbox',
					'default'     => 'false',
					'section'     => 'export',
					'description' => __( 'Enable automatic stock synchronization from Odoo to WooCommerce', 'woo2odoo-plugin' ),
				);
				$settings_fields['odoo_import_stocks_frequency'] = array(
					'name'        => __( 'Stock Sync Frequency', 'woo2odoo-plugin' ),
					'type'        => 'select',
					'default'     => 'daily',
					'section'     => 'export',
					'description' => __( 'How often to synchronize product stock from Odoo', 'woo2odoo-plugin' ),
					'options'     => array(
						\Woo2Odoo\Woo2Odoo_Config::FREQ_5MIN => __( 'Every 5 minutes (stock service source only; falls back to hourly otherwise)', 'woo2odoo-plugin' ),
						'hourly'     => __( 'Every hour', 'woo2odoo-plugin' ),
						'twicedaily' => __( 'Twice daily', 'woo2odoo-plugin' ),
						'daily'      => __( 'Daily', 'woo2odoo-plugin' ),
					),
				);
				$settings_fields['stock_source']         = array(
					'name'        => __( 'Stock source', 'woo2odoo-plugin' ),
					'type'        => 'select',
					'default'     => 'odoo',
					'section'     => 'export',
					'description' => __( 'Odoo: the job reads Odoo stock product by product (default). Stock service: the job downloads this site\'s stock from the shared stock service in one call and never touches Odoo; if the service fails, stock is left as it was.', 'woo2odoo-plugin' ),
					'options'     => array(
						'odoo'    => __( 'Odoo directly', 'woo2odoo-plugin' ),
						'service' => __( 'Stock service', 'woo2odoo-plugin' ),
					),
				);
				$settings_fields['stock_service_host']   = array(
					'name'        => __( 'Stock service host', 'woo2odoo-plugin' ),
					'type'        => 'text',
					'default'     => '',
					'section'     => 'export',
					'description' => __( 'IP or name of the stock service on the private network (no http://, no port).', 'woo2odoo-plugin' ),
				);
				$settings_fields['stock_service_port']   = array(
					'name'        => __( 'Stock service port', 'woo2odoo-plugin' ),
					'type'        => 'text',
					'default'     => '8080',
					'section'     => 'export',
					'description' => __( 'TCP port of the stock service. Empty: 8080.', 'woo2odoo-plugin' ),
				);
				$settings_fields['stock_service_site']   = array(
					'name'        => __( 'Stock service site id', 'woo2odoo-plugin' ),
					'type'        => 'text',
					'default'     => '',
					'section'     => 'export',
					'description' => __( 'Name of this site in the service (for example b2b). Letters, digits, - and _.', 'woo2odoo-plugin' ),
				);
				$settings_fields['stock_service_secret'] = array(
					'name'        => __( 'Stock service secret', 'woo2odoo-plugin' ),
					'type'        => 'password',
					'default'     => '',
					'section'     => 'export',
					'description' => __( 'Shared signing secret (at least 32 characters). Better: define WOO2ODOO_STOCK_SECRET in wp-config.php, which overrides this field. Test with: wp woo2odoo stock-service test', 'woo2odoo-plugin' ),
				);
				$settings_fields['stock_reservations']    = array(
					'name'        => __( 'Cart and order holds', 'woo2odoo-plugin' ),
					'type'        => 'select',
					'default'     => 'off',
					'section'     => 'export',
					'description' => __( 'Off: nothing is sent. Shadow: read-only, logs what the service would refuse (WC logs, source woo2odoo-reservations) and never blocks a customer. On: carts hold stock in the service and checkout is refused when it is not there; if the service is down the customer is never blocked. Needs the stock service settings below. Do not turn on for a store whose orders do not reach Odoo through this plugin.', 'woo2odoo-plugin' ),
					'options'     => array(
						'off'    => __( 'Off', 'woo2odoo-plugin' ),
						'shadow' => __( 'Shadow (log only)', 'woo2odoo-plugin' ),
						'on'     => __( 'On', 'woo2odoo-plugin' ),
					),
				);
				$settings_fields['reservation_ttl_minutes'] = array(
					'name'        => __( 'Cart hold time (minutes)', 'woo2odoo-plugin' ),
					'type'        => 'text',
					'default'     => '',
					'section'     => 'export',
					'description' => __( 'How long a cart holds its units after the last change. Empty: the service default for this site. The service applies its own minimum and maximum.', 'woo2odoo-plugin' ),
				);
				$settings_fields['stock_service_timeout'] = array(
					'name'        => __( 'Stock service timeout (seconds)', 'woo2odoo-plugin' ),
					'type'        => 'text',
					'default'     => '5',
					'section'     => 'export',
					'description' => __( 'How long to wait for the service before the job gives up and leaves stock as it was. Empty: 5.', 'woo2odoo-plugin' ),
				);
				break;
			case 'testing':
				$settings_fields['skip_enabled'] = array(
					'name'        => __( 'Enable test-order skip', 'woo2odoo-plugin' ),
					'type'        => 'checkbox',
					'default'     => 'false',
					'section'     => 'testing',
					'description' => __( 'Master switch. When on, orders and refunds from the emails listed below are NOT sent to Odoo. Off = everything syncs as usual.', 'woo2odoo-plugin' ),
				);
				$settings_fields['skip_emails']  = array(
					'name'        => __( 'Test emails', 'woo2odoo-plugin' ),
					'type'        => 'email_patterns',
					'default'     => '',
					'section'     => 'testing',
					'description' => __( 'One per line. Exact email (<code>qa@example.com</code>) or a pattern with <code>*</code> / <code>?</code> (<code>qa+*@example.com</code>, <code>*@my-company.cl</code>). Lines starting with <code>#</code> are comments. Matched against the billing email and the customer account email. Wildcard-only patterns on public providers (e.g. <code>*@gmail.com</code>) and wildcards in the domain are rejected on save.', 'woo2odoo-plugin' ),
				);
				$settings_fields['skip_orders']  = array(
					'name'        => __( 'Skip order sync', 'woo2odoo-plugin' ),
					'type'        => 'checkbox',
					'default'     => 'true',
					'section'     => 'testing',
					'description' => __( 'Do not create the quotation / invoice / payment in Odoo for matching orders.', 'woo2odoo-plugin' ),
				);
				$settings_fields['skip_refunds'] = array(
					'name'        => __( 'Skip refund sync', 'woo2odoo-plugin' ),
					'type'        => 'checkbox',
					'default'     => 'true',
					'section'     => 'testing',
					'description' => __( 'Do not create credit notes in Odoo for refunds of matching orders.', 'woo2odoo-plugin' ),
				);
				$settings_fields['skip_note']    = array(
					'name'        => __( 'Add an order note', 'woo2odoo-plugin' ),
					'type'        => 'checkbox',
					'default'     => 'true',
					'section'     => 'testing',
					'description' => __( 'Leave a note on the order when it is skipped (recommended: a missing order never looks like a sync bug).', 'woo2odoo-plugin' ),
				);
				break;
			default:
				# code...
				break;
		}

		return (array) apply_filters( 'woo2odoo_plugin_settings_fields', $settings_fields );
	}

	/**
	 * Render HTML markup for the "text" field type.
	 * @access  protected
	 * @since   6.0.0
	 * @param   string $key  The unique ID of this field.
	 * @param   array $args  Arguments used to construct this field.
	 * @return  string       HTML markup for the field.
	 */
	protected function render_field_text( $key, $args ) {
		$html = '<input id="' . esc_attr( $key ) . '" name="' . esc_attr( $key ) . '" size="40" type="text" value="' . esc_attr( $this->get_value( $args['id'], $args['default'], $args['section'] ) ) . '" />' . "\n";
		return $html;
	}

	/**
	 * Render HTML markup for the "password" field type.
	 * @access  protected
	 * @since   6.0.0
	 * @param   string $key  The unique ID of this field.
	 * @param   array $args  Arguments used to construct this field.
	 * @return  string       HTML markup for the field.
	 */
	protected function render_field_password( $key, $args ) {
		$html = '<input id="' . esc_attr( $key ) . '" name="' . esc_attr( $key ) . '" size="40" type="password" value="' . esc_attr( $this->get_value( $args['id'], $args['default'], $args['section'] ) ) . '" />' . "\n";
		return $html;
	}

	/**
	 * Render HTML markup for the "radio" field type.
	 * @access  protected
	 * @since   6.0.0
	 * @param   string $key  The unique ID of this field.
	 * @param   array $args  Arguments used to construct this field.
	 * @return  string       HTML markup for the field.
	 */
	protected function render_field_radio( $key, $args ) {
		$html = '';
		if ( isset( $args['options'] ) && ( 0 < count( (array) $args['options'] ) ) ) {
			$html = '';
			foreach ( $args['options'] as $k => $v ) {
				$html .= '<input type="radio" name="' . esc_attr( $key ) . '" value="' . esc_attr( $k ) . '"' . checked( esc_attr( $this->get_value( $args['id'], $args['default'], $args['section'] ) ), $k, false ) . ' /> ' . esc_html( $v ) . '<br />' . "\n";
			}
		}
		return $html;
	}

	/**
	 * Render HTML markup for the "textarea" field type.
	 * @access  protected
	 * @since   6.0.0
	 * @param   string $key  The unique ID of this field.
	 * @param   array $args  Arguments used to construct this field.
	 * @return  string       HTML markup for the field.
	 */
	protected function render_field_textarea( $key, $args ) {
		// Explore how best to escape this data, as esc_textarea() strips HTML tags, it seems.
		$html = '<textarea id="' . esc_attr( $key ) . '" name="' . esc_attr( $key ) . '" cols="42" rows="5">' . $this->get_value( $args['id'], $args['default'], $args['section'] ) . '</textarea>' . "\n";
		return $html;
	}

	/**
	 * Render HTML markup for the "email_patterns" field type (Test / Debug list).
	 * @access  protected
	 * @param   string $key  The unique ID of this field.
	 * @param   array $args  Arguments used to construct this field.
	 * @return  string       HTML markup for the field.
	 */
	protected function render_field_email_patterns( $key, $args ) {
		$value = (string) $this->get_value( $args['id'], $args['default'], $args['section'] );
		return '<textarea id="' . esc_attr( $key ) . '" name="' . esc_attr( $key ) . '" cols="42" rows="6" class="large-text code" spellcheck="false" placeholder="qa@example.com&#10;qa+*@example.com&#10;# comments start with #">' . esc_textarea( $value ) . '</textarea>' . "\n";
	}

	/**
	 * Render HTML markup for the "checkbox" field type.
	 * @access  protected
	 * @since   6.0.0
	 * @param   string $key  The unique ID of this field.
	 * @param   array $args  Arguments used to construct this field.
	 * @return  string       HTML markup for the field.
	 */
	protected function render_field_checkbox( $key, $args ) {
		$has_description = false;
		$html            = '';
		if ( isset( $args['description'] ) ) {
			$has_description = true;
			$html           .= '<label for="' . esc_attr( $key ) . '">' . "\n";
		}
		$html .= '<input id="' . esc_attr( $key ) . '" name="' . esc_attr( $key ) . '" type="checkbox" value="true"' . checked( esc_attr( $this->get_value( $args['id'], $args['default'], $args['section'] ) ), 'true', false ) . ' />' . "\n";
		if ( $has_description ) {
			$html .= wp_kses_post( $args['description'] ) . '</label>' . "\n";
		}
		return $html;
	}

	/**
	 * Render HTML markup for the "select2" field type.
	 * @access  protected
	 * @since   6.0.0
	 * @param   string $key  The unique ID of this field.
	 * @param   array $args  Arguments used to construct this field.
	 * @return  string       HTML markup for the field.
	 */
	protected function render_field_select( $key, $args ) {
		$this->has_select = true;

		$html = '';
		if ( isset( $args['options'] ) && ( 0 < count( (array) $args['options'] ) ) ) {
			$html .= '<select id="' . esc_attr( $key ) . '" name="' . esc_attr( $key ) . '">' . "\n";
			foreach ( $args['options'] as $k => $v ) {
				$html .= '<option value="' . esc_attr( $k ) . '"' . selected( esc_attr( $this->get_value( $args['id'], $args['default'], $args['section'] ) ), $k, false ) . '>' . esc_html( $v ) . '</option>' . "\n";
			}
			$html .= '</select>' . "\n";
		}
		return $html;
	}

	/**
	 * Return an array of field types expecting an array value returned.
	 * @access public
	 * @since  1.0.0
	 * @return array
	 */
	public function get_array_field_types() {
		return array();
	}

	/**
	 * Return an array of field types where no label/header is to be displayed.
	 * @access protected
	 * @since  1.0.0
	 * @return array
	 */
	protected function get_no_label_field_types() {
		return array( 'info' );
	}

	/**
	 * Return a filtered array of supported field types.
	 * @access  public
	 * @since   1.0.0
	 * @return  array Supported field type keys.
	 */
	public function get_supported_fields() {
		return (array) apply_filters( 'woo2odoo_plugin_supported_fields', array( 'text', 'checkbox', 'radio', 'textarea', 'select', 'password', 'connection', 'email_patterns' ) );
	}

	/**
	 * Return a value, using a desired retrieval method.
	 * @access  public
	 * @param  string $key option key.
	 * @param  string $default_value default value.
	 * @param  string $section field section.
	 * @since   1.0.0
	 * @return  mixed Returned value.
	 */
	public function get_value( $key, $default_value, $section ) {
		$values = get_option( 'Woo2Odoo-plugin-' . $section, array() );

		if ( is_array( $values ) && isset( $values[ $key ] ) ) {
			$response = $values[ $key ];
		} else {
			$response = $default_value;
		}

		return $response;
	}

	/**
	 * Return all settings keys.
	 * @access  public
	 * @param  string $section field section.
	 * @since   1.0.0
	 * @return  mixed Returned value.
	 */
	public function get_settings( $section = '' ) {
		$response = false;

		$sections = array_keys( (array) $this->get_settings_sections() );

		if ( in_array( $section, $sections, true ) ) {
			$sections = array( $section );
		}

		if ( 0 < count( $sections ) ) {
			foreach ( $sections as $k => $v ) {
				$fields = $this->get_settings_fields( $v );
				$values = get_option( 'Woo2Odoo-plugin-' . $v, array() );

				if ( is_array( $fields ) && 0 < count( $fields ) ) {
					foreach ( $fields as $i => $j ) {
						// If we have a value stored, use it.
						if ( isset( $values[ $i ] ) ) {
							$response[ $i ] = $values[ $i ];
						} elseif ( isset( $fields[ $i ]['default'] ) ) {
							// Otherwise, check for a default value. If we have one, use it. Otherwise, return an empty string.
							$response[ $i ] = $fields[ $i ]['default'];
						} else {
							$response[ $i ] = '';
						}
					}
				}
			}
		}

		return $response;
	}

	/**
	 * Render HTML markup for the "connection" field type.
	 * Try to check if the client is authenticated.
	 * @access  protected
	 * @since   6.0.0
	 * @param   string $key  The unique ID of this field.
	 * @param   array $args  Arguments used to construct this field.
	 * @return  string       HTML markup for the field.
	 */
	protected function render_field_connection( $key, $args ) {
		$has_description = false;
		$html            = '';
		if ( isset( $args['description'] ) ) {
			$has_description = true;
			$html           .= '<div for="' . esc_attr( $key ) . '">' . "\n";
		}
		$authenticated = ( new Woo2Odoo_Client() )->authenticate();
		if ( $authenticated ) {
			$html .= '<span class="dashicons dashicons-yes-alt" style="color:green"></span>' . "\n";
		} else {
			$html .= '<span class="dashicons dashicons-no-alt" style="color:red"></span>' . "\n";
		}
		if ( $has_description ) {
			$html .= wp_kses_post( $args['description'] ) . '</div>' . "\n";
		}
		return $html;
	}

	private function get_companies_select() {
		$companies = ( new Woo2Odoo_Client() )->search_read( 'res.company', null, array( 'id', 'name' ), null, 5 );
		//for each company, add to the select
		foreach ($companies as $company) {
			$companies_select[ $company->id ] = $company->name;
		}

		return $companies_select;
	}

	private function get_journals_select() {
		//Check if there is a value setted for company
		$company = $this->get_value( 'export_order_company', '', 'export' );
		if (empty( $company )) {
			return array( '' => __( 'Select a company first', 'woo2odoo-plugin' ) );
		}

		$journals = ( new Woo2Odoo_Client() )->search_read(
			'account.journal',
			array(
				array(
					'company_id',
					'=',
					(int) $company,
				),
				array(
					'type',
					'=',
					'sale',
				),
			),
			array( 'id', 'name' ),
			null,
			5
		);
		//for each journal, add to the select
		foreach ($journals as $journal) {
			$journals_select[ $journal->id ] = $journal->name;
		}

		return $journals_select;
	}

	private function get_payment_journals_select() {
		$company = $this->get_value( 'export_order_company', '', 'export' );
		if ( empty( $company ) ) {
			return array( '' => __( 'Select a company first', 'woo2odoo-plugin' ) );
		}

		$journals = ( new Woo2Odoo_Client() )->search_read(
			'account.journal',
			array(
				array( 'company_id', '=', (int) $company ),
				array( 'type', 'in', array( 'bank', 'cash' ) ),
			),
			array( 'id', 'name' ),
			null,
			100
		);

		$journals_select = array( '' => __( '— Select payment journal —', 'woo2odoo-plugin' ) );
		foreach ( $journals as $journal ) {
			$journals_select[ $journal->id ] = $journal->name;
		}

		return $journals_select;
	}
}
