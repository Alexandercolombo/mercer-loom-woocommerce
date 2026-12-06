<?php
/**
 * Plugin Name:       Mercer & Loom Trade-Spec Cart & HPOS Freight
 * Plugin URI:        https://mercerandloom.example
 * Description:       Custom architectural lighting specification configurator, quantity-based trade discounts, and deterministic zone freight estimator built for WooCommerce HPOS. Concept portfolio specimen.
 * Version:           1.1.0
 * Requires at least: 6.6
 * Requires PHP:      8.1
 * Author:            Alexander Colombo
 * License:           GPL-2.0-or-later
 * Text Domain:       mercer-loom-spec-cart
 * Requires Plugins:  woocommerce
 * WC requires at least: 8.5
 * WC tested up to:   9.4
 */

declare(strict_types=1);

namespace MercerLoom\SpecCart;

use Automattic\WooCommerce\Utilities\FeaturesUtil;
use WC_Cart;
use WC_Order;
use WC_Order_Item_Product;
use WC_Product;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * Declare WooCommerce High-Performance Order Storage (HPOS) compatibility.
 */
add_action(
	'before_woocommerce_init',
	static function (): void {
		if ( class_exists( FeaturesUtil::class ) ) {
			FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
		}
	}
);

/**
 * Core trade-spec configurator, cart pricing engine, and HPOS order metadata bridge.
 */
final class Spec_Cart_Plugin {

	public const NONCE_ACTION      = 'ml_spec_add_to_cart';
	public const NONCE_FIELD       = 'ml_spec_nonce';
	public const REST_NAMESPACE    = 'mercer-loom/v1';
	public const CART_ITEM_KEY     = 'ml_spec';
	public const BASE_PRICE_KEY    = '_ml_base_price';
	public const BASE_LEAD_WEEKS   = 3;
	public const FREIGHT_WAIVER    = 6500.0;

	/**
	 * Allowlisted hardware finishes with price adjustments and lead-time offsets.
	 *
	 * @var array<string, array{label: string, code: string, delta: float, lead_offset: int}>
	 */
	private const FINISH_CATALOG = array(
		'aged-brass'        => array(
			'label'       => 'Aged Brass',
			'code'        => 'AB',
			'delta'       => 0.0,
			'lead_offset' => 0,
		),
		'oil-rubbed-bronze' => array(
			'label'       => 'Oil-Rubbed Bronze',
			'code'        => 'OB',
			'delta'       => 45.0,
			'lead_offset' => 1,
		),
		'satin-nickel'      => array(
			'label'       => 'Satin Nickel',
			'code'        => 'SN',
			'delta'       => 35.0,
			'lead_offset' => 0,
		),
	);

	/**
	 * Allowlisted regional voltage assemblies.
	 *
	 * @var array<string, array{label: string, code: string, delta: float, lead_offset: int}>
	 */
	private const VOLTAGE_CATALOG = array(
		'120v-ul' => array(
			'label'       => '120V UL',
			'code'        => '120',
			'delta'       => 0.0,
			'lead_offset' => 0,
		),
		'240v-ce' => array(
			'label'       => '240V CE',
			'code'        => '240',
			'delta'       => 40.0,
			'lead_offset' => 1,
		),
	);

	/**
	 * Allowlisted dimming drivers.
	 *
	 * @var array<string, array{label: string, code: string, delta: float}>
	 */
	private const DIMMING_CATALOG = array(
		'elv-triac'        => array(
			'label' => 'ELV / Triac',
			'code'  => 'ELV',
			'delta' => 0.0,
		),
		'0-10v-commercial' => array(
			'label' => '0-10V Commercial',
			'code'  => '010V',
			'delta' => 65.0,
		),
	);

	/**
	 * Allowlisted freight zones with crate base fees and per-unit handling.
	 *
	 * @var array<string, array{label: string, base_fee: float, per_unit: float, transit_days: string}>
	 */
	private const FREIGHT_ZONES = array(
		'northeast'       => array(
			'label'        => 'Northeast Studio Delivery',
			'base_fee'     => 65.0,
			'per_unit'     => 14.0,
			'transit_days' => '2 to 3 business days',
		),
		'midwest-south'   => array(
			'label'        => 'Midwest & South LTL Crate',
			'base_fee'     => 110.0,
			'per_unit'     => 18.0,
			'transit_days' => '4 to 6 business days',
		),
		'west-coast'      => array(
			'label'        => 'West Coast LTL Crate',
			'base_fee'     => 145.0,
			'per_unit'     => 22.0,
			'transit_days' => '6 to 8 business days',
		),
		'commercial-dock' => array(
			'label'        => 'Brooklyn Foundry Dock Pickup',
			'base_fee'     => 0.0,
			'per_unit'     => 0.0,
			'transit_days' => 'Ready at completion',
		),
	);

	/**
	 * US state-to-zone lookup for deterministic checkout freight routing.
	 *
	 * @var array<string, string[]>
	 */
	private const STATE_ZONES = array(
		'northeast'  => array( 'CT', 'DC', 'DE', 'MA', 'MD', 'ME', 'NH', 'NJ', 'NY', 'PA', 'RI', 'VT' ),
		'west-coast' => array( 'AK', 'AZ', 'CA', 'CO', 'HI', 'ID', 'MT', 'NM', 'NV', 'OR', 'UT', 'WA', 'WY' ),
	);

	/**
	 * Request-level product meta cache to avoid repeated meta lookups during cart sweeps.
	 *
	 * @var array<int, array{lead_weeks: int, base_sku: string}>
	 */
	private array $product_meta_cache = array();

	/**
	 * Register all WordPress, WooCommerce, Store API, and REST hooks.
	 */
	public function register(): void {
		add_action( 'init', array( $this, 'register_product_meta' ) );
		add_filter( 'woocommerce_product_supports', array( $this, 'disable_archive_ajax_add_to_cart' ), 10, 3 );
		add_filter( 'woocommerce_product_add_to_cart_url', array( $this, 'route_archive_button_to_configurator' ), 10, 2 );
		add_filter( 'woocommerce_product_add_to_cart_text', array( $this, 'label_archive_configurator_button' ), 10, 2 );
		add_action( 'woocommerce_before_add_to_cart_button', array( $this, 'render_spec_fields' ) );
		add_filter( 'woocommerce_add_to_cart_validation', array( $this, 'validate_spec_submission' ), 10, 4 );
		add_filter( 'woocommerce_add_cart_item_data', array( $this, 'capture_cart_item_data' ), 10, 3 );
		add_filter( 'woocommerce_get_cart_item_from_session', array( $this, 'restore_cart_item_from_session' ), 20, 2 );
		add_filter( 'woocommerce_order_again_cart_item_data', array( $this, 'rebuild_order_again_cart_item_data' ), 10, 3 );
		add_filter( 'woocommerce_get_item_data', array( $this, 'format_cart_item_data' ), 10, 2 );
		add_action( 'woocommerce_before_calculate_totals', array( $this, 'apply_spec_pricing_and_trade_tier' ), 20, 1 );
		add_action( 'woocommerce_cart_calculate_fees', array( $this, 'apply_crate_freight_fee' ), 20, 1 );
		add_action( 'woocommerce_checkout_create_order_line_item', array( $this, 'persist_line_item_meta' ), 10, 4 );
		add_action( 'woocommerce_checkout_create_order', array( $this, 'persist_order_trade_summary' ), 10, 1 );
		add_action( 'woocommerce_store_api_checkout_update_order_meta', array( $this, 'persist_order_trade_summary' ), 10, 1 );
		add_action( 'rest_api_init', array( $this, 'register_rest_routes' ) );
	}

	/**
	 * Register architectural product meta fields for REST and admin inspection.
	 */
	public function register_product_meta(): void {
		$auth_callback = static function (): bool {
			return current_user_can( 'edit_products' );
		};

		register_post_meta(
			'product',
			'_ml_spec_enabled',
			array(
				'type'              => 'string',
				'single'            => true,
				'default'           => 'no',
				'sanitize_callback' => static fn( mixed $value ): string => 'yes' === sanitize_key( (string) $value ) ? 'yes' : 'no',
				'auth_callback'     => $auth_callback,
				'show_in_rest'      => true,
			)
		);

		register_post_meta(
			'product',
			'_ml_lead_weeks_base',
			array(
				'type'              => 'integer',
				'single'            => true,
				'default'           => self::BASE_LEAD_WEEKS,
				'sanitize_callback' => static fn( mixed $value ): int => max( 1, min( 24, absint( $value ) ) ),
				'auth_callback'     => $auth_callback,
				'show_in_rest'      => true,
			)
		);

		register_post_meta(
			'product',
			'_ml_default_finish',
			array(
				'type'              => 'string',
				'single'            => true,
				'default'           => 'aged-brass',
				'sanitize_callback' => array( $this, 'sanitize_finish_key' ),
				'auth_callback'     => $auth_callback,
				'show_in_rest'      => true,
			)
		);

		register_post_meta(
			'product',
			'_ml_default_voltage',
			array(
				'type'              => 'string',
				'single'            => true,
				'default'           => '120v-ul',
				'sanitize_callback' => array( $this, 'sanitize_voltage_key' ),
				'auth_callback'     => $auth_callback,
				'show_in_rest'      => true,
			)
		);
	}

	/**
	 * Shared eligibility check used by rendering, archive guards, validation, and cart capture.
	 */
	public function is_configurable_product( int|WC_Product $product_or_id ): bool {
		$product = $product_or_id instanceof WC_Product ? $product_or_id : wc_get_product( $product_or_id );
		if ( ! $product instanceof WC_Product ) {
			return false;
		}

		$root_product = $product;
		if ( $product->is_type( 'variation' ) && $product->get_parent_id() > 0 ) {
			$parent = wc_get_product( $product->get_parent_id() );
			if ( $parent instanceof WC_Product ) {
				$root_product = $parent;
			}
		}

		$explicit = (string) $root_product->get_meta( '_ml_spec_enabled', true );
		if ( 'no' === $explicit ) {
			$eligible = false;
		} elseif ( 'yes' === $explicit ) {
			$eligible = true;
		} else {
			$has_spec_meta = '' !== (string) $root_product->get_meta( '_ml_default_finish', true )
				|| '' !== (string) $root_product->get_meta( '_ml_default_voltage', true )
				|| (int) $root_product->get_meta( '_ml_lead_weeks_base', true ) > 0;
			$eligible      = $has_spec_meta;
		}

		return (bool) apply_filters( 'ml_spec_is_configurable_product', $eligible, $root_product );
	}

	/**
	 * Disable archive AJAX quick-add on eligible configurable products so buyers cannot bypass specs.
	 */
	public function disable_archive_ajax_add_to_cart( bool $supports, string $feature, WC_Product $product ): bool {
		if ( 'ajax_add_to_cart' === $feature && $this->is_configurable_product( $product ) ) {
			return false;
		}
		return $supports;
	}

	/**
	 * Route shop/archive add-to-cart links on configurable fixtures to the single product configurator.
	 */
	public function route_archive_button_to_configurator( string $url, WC_Product $product ): string {
		if ( $this->is_configurable_product( $product ) ) {
			return $product->get_permalink();
		}
		return $url;
	}

	/**
	 * Label archive CTA clearly for configurable fixtures.
	 */
	public function label_archive_configurator_button( string $text, WC_Product $product ): string {
		if ( $this->is_configurable_product( $product ) ) {
			return esc_html__( 'Configure Specification', 'mercer-loom-spec-cart' );
		}
		return $text;
	}

	/**
	 * Output escaped product specification controls honoring saved product defaults.
	 */
	public function render_spec_fields(): void {
		global $product;

		if ( ! $product instanceof WC_Product || ! $this->is_configurable_product( $product ) ) {
			return;
		}

		$default_finish  = $this->sanitize_finish_key( $product->get_meta( '_ml_default_finish', true ) );
		$default_voltage = $this->sanitize_voltage_key( $product->get_meta( '_ml_default_voltage', true ) );

		wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD );

		echo '<div class="ml-spec-fieldset" data-product-id="' . esc_attr( (string) $product->get_id() ) . '">';

		echo '<p class="ml-spec-row"><label for="ml_finish">' . esc_html__( 'Hardware Finish', 'mercer-loom-spec-cart' ) . '</label>';
		echo '<select id="ml_finish" name="ml_finish" required>';
		foreach ( self::FINISH_CATALOG as $key => $finish ) {
			$delta_note = $finish['delta'] > 0.0
				? sprintf( ' (+$%d)', (int) $finish['delta'] )
				: '';
			echo '<option value="' . esc_attr( $key ) . '"' . selected( $key, $default_finish, false ) . '>' . esc_html( $finish['label'] . $delta_note ) . '</option>';
		}
		echo '</select></p>';

		echo '<p class="ml-spec-row"><label for="ml_voltage">' . esc_html__( 'Voltage Assembly', 'mercer-loom-spec-cart' ) . '</label>';
		echo '<select id="ml_voltage" name="ml_voltage" required>';
		foreach ( self::VOLTAGE_CATALOG as $key => $voltage ) {
			$delta_note = $voltage['delta'] > 0.0
				? sprintf( ' (+$%d)', (int) $voltage['delta'] )
				: '';
			echo '<option value="' . esc_attr( $key ) . '"' . selected( $key, $default_voltage, false ) . '>' . esc_html( $voltage['label'] . $delta_note ) . '</option>';
		}
		echo '</select></p>';

		echo '<p class="ml-spec-row"><label for="ml_dimming">' . esc_html__( 'Dimming Protocol', 'mercer-loom-spec-cart' ) . '</label>';
		echo '<select id="ml_dimming" name="ml_dimming" required>';
		foreach ( self::DIMMING_CATALOG as $key => $dimming ) {
			$delta_note = $dimming['delta'] > 0.0
				? sprintf( ' (+$%d)', (int) $dimming['delta'] )
				: '';
			echo '<option value="' . esc_attr( $key ) . '">' . esc_html( $dimming['label'] . $delta_note ) . '</option>';
		}
		echo '</select></p>';

		$notice_html = wp_kses_post(
			__( '<strong>Trade tier:</strong> 4 to 7 fixtures receive 10% off; 8 or more receive 15% off automatically in cart.', 'mercer-loom-spec-cart' )
		);
		echo '<p class="ml-spec-tier-note">' . $notice_html . '</p>';
		echo '</div>';
	}

	/**
	 * Strictly enforce nonce and all 3 allowlisted string options for eligible products.
	 */
	public function validate_spec_submission( bool $passed, int $product_id, int $quantity, int $variation_id = 0 ): bool {
		if ( ! $passed || $product_id <= 0 || $quantity <= 0 ) {
			return false;
		}

		$target_id = $variation_id > 0 ? $variation_id : $product_id;
		if ( ! $this->is_configurable_product( $target_id ) ) {
			return $passed;
		}

		$raw_nonce = $_POST[ self::NONCE_FIELD ] ?? null;
		$nonce     = is_string( $raw_nonce ) ? sanitize_text_field( wp_unslash( $raw_nonce ) ) : '';

		if ( '' === $nonce || ! wp_verify_nonce( $nonce, self::NONCE_ACTION ) ) {
			wc_add_notice(
				esc_html__( 'Specification session expired. Please refresh and submit again.', 'mercer-loom-spec-cart' ),
				'error'
			);
			return false;
		}

		$parsed = $this->extract_strict_posted_specs();
		if ( null === $parsed ) {
			wc_add_notice(
				esc_html__( 'Please select a valid hardware finish, voltage assembly, and dimming protocol.', 'mercer-loom-spec-cart' ),
				'error'
			);
			return false;
		}

		return true;
	}

	/**
	 * Attach sanitized specification metadata and server-generated Spec SKU to eligible cart items.
	 *
	 * @param array<string, mixed> $cart_item_data Existing cart item data.
	 * @param int                  $product_id     Product ID.
	 * @param int                  $variation_id   Variation ID.
	 * @return array<string, mixed>
	 */
	public function capture_cart_item_data( array $cart_item_data, int $product_id, int $variation_id ): array {
		$target_id = $variation_id > 0 ? $variation_id : $product_id;
		$product   = wc_get_product( $target_id );

		if ( ! $product instanceof WC_Product || ! $this->is_configurable_product( $product ) ) {
			return $cart_item_data;
		}

		$raw_nonce = $_POST[ self::NONCE_FIELD ] ?? null;
		$nonce     = is_string( $raw_nonce ) ? sanitize_text_field( wp_unslash( $raw_nonce ) ) : '';
		if ( '' === $nonce || ! wp_verify_nonce( $nonce, self::NONCE_ACTION ) ) {
			return $cart_item_data;
		}

		$parsed = $this->extract_strict_posted_specs();
		if ( null === $parsed ) {
			return $cart_item_data;
		}

		$meta = $this->get_cached_product_meta( $product );
		$spec = $this->build_spec_payload(
			$parsed['finish'],
			$parsed['voltage'],
			$parsed['dimming'],
			$meta['base_sku'],
			$meta['lead_weeks']
		);

		$cart_item_data[ self::CART_ITEM_KEY ] = $spec;
		$cart_item_data['ml_spec_hash']        = md5( $spec['spec_sku'] );

		return $cart_item_data;
	}

	/**
	 * Re-validate specification metadata when WooCommerce restores cart sessions.
	 * Clears per-request base price snapshot so live catalog/sale price is captured freshly.
	 *
	 * @param array<string, mixed> $cart_item Cart item array.
	 * @param array<string, mixed> $values    Session payload.
	 * @return array<string, mixed>
	 */
	public function restore_cart_item_from_session( array $cart_item, array $values ): array {
		unset( $cart_item[ self::BASE_PRICE_KEY ] );

		if ( ! isset( $values[ self::CART_ITEM_KEY ] ) || ! is_array( $values[ self::CART_ITEM_KEY ] ) ) {
			return $cart_item;
		}

		$raw         = $values[ self::CART_ITEM_KEY ];
		$finish_key  = $this->sanitize_finish_key( $raw['finish_key'] ?? 'aged-brass' );
		$voltage_key = $this->sanitize_voltage_key( $raw['voltage_key'] ?? '120v-ul' );
		$dimming_key = $this->sanitize_dimming_key( $raw['dimming_key'] ?? 'elv-triac' );

		$product = isset( $cart_item['data'] ) && $cart_item['data'] instanceof WC_Product ? $cart_item['data'] : null;
		$meta    = $this->get_cached_product_meta( $product );

		$cart_item[ self::CART_ITEM_KEY ] = $this->build_spec_payload(
			$finish_key,
			$voltage_key,
			$dimming_key,
			$meta['base_sku'],
			$meta['lead_weeks']
		);

		return $cart_item;
	}

	/**
	 * Rebuild validated ml_spec payload when a buyer clicks WooCommerce "Order again".
	 *
	 * @param array<string, mixed>  $cart_item_data Cart item data for re-order.
	 * @param WC_Order_Item_Product $item           Original order line item.
	 * @param WC_Order              $order          Original order object.
	 * @return array<string, mixed>
	 */
	public function rebuild_order_again_cart_item_data(
		array $cart_item_data,
		WC_Order_Item_Product $item,
		WC_Order $order
	): array {
		$finish_raw  = $item->get_meta( '_ml_finish_key', true );
		$voltage_raw = $item->get_meta( '_ml_voltage_key', true );
		$dimming_raw = $item->get_meta( '_ml_dimming_key', true );

		if ( ! is_string( $finish_raw ) || ! is_string( $voltage_raw ) || ! is_string( $dimming_raw ) ) {
			return $cart_item_data;
		}

		$finish_key  = sanitize_key( $finish_raw );
		$voltage_key = sanitize_key( $voltage_raw );
		$dimming_key = sanitize_key( $dimming_raw );

		if (
			! isset( self::FINISH_CATALOG[ $finish_key ] ) ||
			! isset( self::VOLTAGE_CATALOG[ $voltage_key ] ) ||
			! isset( self::DIMMING_CATALOG[ $dimming_key ] )
		) {
			return $cart_item_data;
		}

		$target_id = $item->get_variation_id() > 0 ? $item->get_variation_id() : $item->get_product_id();
		$product   = wc_get_product( $target_id );
		if ( ! $product instanceof WC_Product || ! $this->is_configurable_product( $product ) ) {
			return $cart_item_data;
		}

		$meta = $this->get_cached_product_meta( $product );
		$spec = $this->build_spec_payload(
			$finish_key,
			$voltage_key,
			$dimming_key,
			$meta['base_sku'],
			$meta['lead_weeks']
		);

		$cart_item_data[ self::CART_ITEM_KEY ] = $spec;
		$cart_item_data['ml_spec_hash']        = md5( $spec['spec_sku'] );

		return $cart_item_data;
	}

	/**
	 * Display escaped configuration attributes in cart and checkout summaries.
	 *
	 * @param array<int, array{key: string, value: string}> $item_data Existing display rows.
	 * @param array<string, mixed>                          $cart_item Cart item array.
	 * @return array<int, array{key: string, value: string}>
	 */
	public function format_cart_item_data( array $item_data, array $cart_item ): array {
		if ( empty( $cart_item[ self::CART_ITEM_KEY ] ) || ! is_array( $cart_item[ self::CART_ITEM_KEY ] ) ) {
			return $item_data;
		}

		$spec = $cart_item[ self::CART_ITEM_KEY ];

		$item_data[] = array(
			'key'   => esc_html__( 'Finish', 'mercer-loom-spec-cart' ),
			'value' => esc_html( (string) $spec['finish_label'] ),
		);
		$item_data[] = array(
			'key'   => esc_html__( 'Voltage', 'mercer-loom-spec-cart' ),
			'value' => esc_html( (string) $spec['voltage_label'] ),
		);
		$item_data[] = array(
			'key'   => esc_html__( 'Dimming', 'mercer-loom-spec-cart' ),
			'value' => esc_html( (string) $spec['dimming_label'] ),
		);
		$item_data[] = array(
			'key'   => esc_html__( 'Spec SKU', 'mercer-loom-spec-cart' ),
			'value' => esc_html( (string) $spec['spec_sku'] ),
		);
		$item_data[] = array(
			'key'   => esc_html__( 'Lead Time', 'mercer-loom-spec-cart' ),
			'value' => esc_html( (string) $spec['lead_label'] ),
		);

		return $item_data;
	}

	/**
	 * Re-entry safe pricing sweep that preserves active sale prices and $0 items.
	 * Captures the immutable catalog base price on _ml_base_price before the first set_price().
	 */
	public function apply_spec_pricing_and_trade_tier( WC_Cart $cart ): void {
		if ( is_admin() && ! wp_doing_ajax() ) {
			return;
		}

		$cart_contents = $cart->get_cart();
		if ( empty( $cart_contents ) ) {
			return;
		}

		$qualifying_units = 0;
		foreach ( $cart_contents as $cart_item ) {
			if ( ! empty( $cart_item[ self::CART_ITEM_KEY ] ) ) {
				$qualifying_units += (int) ( $cart_item['quantity'] ?? 0 );
			}
		}

		$discount_rate = $this->resolve_trade_discount_rate( $qualifying_units );

		foreach ( $cart_contents as $cart_item_key => $cart_item ) {
			if ( empty( $cart_item[ self::CART_ITEM_KEY ] ) || ! isset( $cart_item['data'] ) || ! $cart_item['data'] instanceof WC_Product ) {
				continue;
			}

			$product = $cart_item['data'];
			$spec    = $cart_item[ self::CART_ITEM_KEY ];

			if ( ! array_key_exists( self::BASE_PRICE_KEY, $cart->cart_contents[ $cart_item_key ] ) ) {
				$active_price = $product->get_price( 'edit' );
				$cart->cart_contents[ $cart_item_key ][ self::BASE_PRICE_KEY ] = is_numeric( $active_price )
					? max( 0.0, (float) $active_price )
					: 0.0;
			}

			$base_price      = (float) $cart->cart_contents[ $cart_item_key ][ self::BASE_PRICE_KEY ];
			$configured_unit = $base_price + (float) $spec['surcharge'];
			$final_unit      = round( max( 0.0, $configured_unit * ( 1.0 - $discount_rate ) ), 2 );

			$product->set_price( $final_unit );
		}
	}

	/**
	 * Apply deterministic crated freight fee using checkout destination and net cart total.
	 */
	public function apply_crate_freight_fee( WC_Cart $cart ): void {
		if ( is_admin() && ! wp_doing_ajax() ) {
			return;
		}

		$unit_count = 0;
		foreach ( $cart->get_cart() as $cart_item ) {
			if ( ! empty( $cart_item[ self::CART_ITEM_KEY ] ) ) {
				$unit_count += (int) ( $cart_item['quantity'] ?? 0 );
			}
		}

		if ( $unit_count <= 0 ) {
			return;
		}

		$shipping_state = '';
		$chosen_methods = array();

		if ( function_exists( 'WC' ) ) {
			if ( null !== WC()->customer ) {
				$shipping_state = (string) WC()->customer->get_shipping_state();
				if ( '' === $shipping_state ) {
					$shipping_state = (string) WC()->customer->get_billing_state();
				}
			}
			if ( null !== WC()->session ) {
				$methods = WC()->session->get( 'chosen_shipping_methods' );
				if ( is_array( $methods ) ) {
					$chosen_methods = array_values( array_filter( $methods, 'is_string' ) );
				}
			}
		}

		$zone_key     = $this->resolve_freight_zone( $shipping_state, $chosen_methods );
		$net_subtotal = (float) $cart->get_cart_contents_total();
		$estimate     = $this->calculate_trade_freight( $unit_count, $zone_key, $net_subtotal );

		if ( $estimate['freight_fee'] > 0.0 ) {
			$cart->add_fee(
				sprintf(
					/* translators: %s: freight zone label */
					esc_html__( 'Insured Fixture Freight (%s)', 'mercer-loom-spec-cart' ),
					$estimate['zone_label']
				),
				$estimate['freight_fee'],
				true
			);
		}
	}

	/**
	 * Persist visible labels and raw option keys on the HPOS WC_Order_Item_Product record.
	 *
	 * @param WC_Order_Item_Product $item          Order line item.
	 * @param string                $cart_item_key Cart item key.
	 * @param array<string, mixed>  $values        Cart item values.
	 * @param WC_Order              $order         Parent order object.
	 */
	public function persist_line_item_meta(
		WC_Order_Item_Product $item,
		string $cart_item_key,
		array $values,
		WC_Order $order
	): void {
		if ( empty( $values[ self::CART_ITEM_KEY ] ) || ! is_array( $values[ self::CART_ITEM_KEY ] ) ) {
			return;
		}

		$spec = $values[ self::CART_ITEM_KEY ];

		$item->add_meta_data( 'Finish', sanitize_text_field( (string) $spec['finish_label'] ), true );
		$item->add_meta_data( 'Voltage', sanitize_text_field( (string) $spec['voltage_label'] ), true );
		$item->add_meta_data( 'Dimming', sanitize_text_field( (string) $spec['dimming_label'] ), true );
		$item->add_meta_data( 'Spec SKU', sanitize_text_field( (string) $spec['spec_sku'] ), true );
		$item->add_meta_data( 'Lead Time', sanitize_text_field( (string) $spec['lead_label'] ), true );

		// Raw allowlisted keys support deterministic "Order again" reconstruction.
		$item->add_meta_data( '_ml_finish_key', sanitize_key( (string) $spec['finish_key'] ), true );
		$item->add_meta_data( '_ml_voltage_key', sanitize_key( (string) $spec['voltage_key'] ), true );
		$item->add_meta_data( '_ml_dimming_key', sanitize_key( (string) $spec['dimming_key'] ), true );
	}

	/**
	 * Store or clear trade-tier summary on the WC_Order CRUD object (HPOS-native).
	 * Hooked to both Classic Checkout and WooCommerce Block Checkout (Store API).
	 */
	public function persist_order_trade_summary( WC_Order $order ): void {
		$total_units = 0;

		foreach ( $order->get_items() as $item ) {
			if ( $item instanceof WC_Order_Item_Product && '' !== (string) $item->get_meta( 'Spec SKU', true ) ) {
				$total_units += $item->get_quantity();
			}
		}

		if ( $total_units <= 0 ) {
			$order->delete_meta_data( '_ml_trade_tier' );
			$order->delete_meta_data( '_ml_trade_discount_rate' );
			$order->delete_meta_data( '_ml_configured_unit_count' );
			return;
		}

		$rate = $this->resolve_trade_discount_rate( $total_units );
		$tier = $rate >= 0.15 ? 'trade-15' : ( $rate >= 0.10 ? 'trade-10' : 'standard' );

		$order->update_meta_data( '_ml_trade_tier', $tier );
		$order->update_meta_data( '_ml_trade_discount_rate', (string) $rate );
		$order->update_meta_data( '_ml_configured_unit_count', $total_units );
	}

	/**
	 * Register nonce-protected REST endpoint using native WP REST JSON Schema validation.
	 */
	public function register_rest_routes(): void {
		register_rest_route(
			self::REST_NAMESPACE,
			'/freight-estimate',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'handle_freight_estimate_request' ),
				'permission_callback' => array( $this, 'verify_rest_nonce' ),
				'args'                => array(
					'unit_count'     => array(
						'required'          => true,
						'type'              => 'integer',
						'minimum'           => 1,
						'maximum'           => 200,
						'sanitize_callback' => static fn( mixed $val ): int => max( 1, min( 200, absint( $val ) ) ),
					),
					'zone'           => array(
						'required'          => false,
						'type'              => 'string',
						'enum'              => array_keys( self::FREIGHT_ZONES ),
						'sanitize_callback' => static fn( mixed $val ): string => sanitize_key( (string) $val ),
					),
					'shipping_state' => array(
						'required'          => false,
						'type'              => 'string',
						'minLength'         => 2,
						'maxLength'         => 2,
						'pattern'           => '^[A-Za-z]{2}$',
						'sanitize_callback' => static fn( mixed $val ): string => strtoupper( sanitize_text_field( (string) $val ) ),
					),
					'subtotal'       => array(
						'required'          => true,
						'type'              => 'number',
						'minimum'           => 0,
						'sanitize_callback' => static fn( mixed $val ): float => round( max( 0.0, (float) $val ), 2 ),
					),
				),
			)
		);
	}

	/**
	 * Verify REST request nonce via X-WP-Nonce header.
	 *
	 * @return bool|WP_Error
	 */
	public function verify_rest_nonce( WP_REST_Request $request ): bool|WP_Error {
		$nonce = (string) $request->get_header( 'X-WP-Nonce' );

		if ( '' === $nonce || ! wp_verify_nonce( $nonce, 'wp_rest' ) ) {
			return new WP_Error(
				'ml_invalid_nonce',
				esc_html__( 'Invalid or missing REST security nonce.', 'mercer-loom-spec-cart' ),
				array( 'status' => 403 )
			);
		}

		return true;
	}

	/**
	 * Handle POST /mercer-loom/v1/freight-estimate using the same zone resolver as checkout.
	 */
	public function handle_freight_estimate_request( WP_REST_Request $request ): WP_REST_Response {
		$unit_count = (int) $request->get_param( 'unit_count' );
		$subtotal   = (float) $request->get_param( 'subtotal' );
		$explicit   = $request->get_param( 'zone' );
		$state      = (string) ( $request->get_param( 'shipping_state' ) ?? '' );

		$zone_key = is_string( $explicit ) && isset( self::FREIGHT_ZONES[ $explicit ] )
			? $explicit
			: $this->resolve_freight_zone( $state, array() );

		$estimate = $this->calculate_trade_freight( $unit_count, $zone_key, $subtotal );

		return new WP_REST_Response( $estimate, 200 );
	}

	/**
	 * Deterministic zone resolver shared by checkout freight calculation and REST estimates.
	 *
	 * @param string   $shipping_state         Two-letter destination state code.
	 * @param string[] $chosen_shipping_methods Selected WooCommerce shipping rate IDs.
	 */
	public function resolve_freight_zone( string $shipping_state, array $chosen_shipping_methods = array() ): string {
		foreach ( $chosen_shipping_methods as $method_id ) {
			if ( str_starts_with( $method_id, 'local_pickup' ) ) {
				return 'commercial-dock';
			}
		}

		$state = strtoupper( trim( sanitize_text_field( $shipping_state ) ) );
		if ( '' === $state || in_array( $state, self::STATE_ZONES['northeast'], true ) ) {
			return 'northeast';
		}
		if ( in_array( $state, self::STATE_ZONES['west-coast'], true ) ) {
			return 'west-coast';
		}

		return 'midwest-south';
	}

	/**
	 * Pure deterministic trade-tier and freight estimator (zero database queries).
	 *
	 * @return array{
	 *   zone_key: string,
	 *   zone_label: string,
	 *   transit_days: string,
	 *   unit_count: int,
	 *   discount_rate: float,
	 *   discount_label: string,
	 *   freight_fee: float,
	 *   freight_waived: bool
	 * }
	 */
	public function calculate_trade_freight( int $unit_count, string $zone_key, float $net_subtotal ): array {
		$safe_units = max( 1, $unit_count );
		$safe_zone  = isset( self::FREIGHT_ZONES[ $zone_key ] ) ? $zone_key : 'northeast';
		$zone       = self::FREIGHT_ZONES[ $safe_zone ];

		$discount_rate  = $this->resolve_trade_discount_rate( $safe_units );
		$discount_label = $discount_rate >= 0.15
			? 'Trade Tier II (15% off 8+ fixtures)'
			: ( $discount_rate >= 0.10 ? 'Trade Tier I (10% off 4 to 7 fixtures)' : 'Standard Studio Rate' );

		// Commercial dock pickup and large trade orders ($6,500+ net after coupons) waive freight.
		$waived = 'commercial-dock' === $safe_zone || $net_subtotal >= self::FREIGHT_WAIVER;
		$fee    = $waived
			? 0.0
			: round( $zone['base_fee'] + ( $safe_units * $zone['per_unit'] ), 2 );

		return array(
			'zone_key'       => $safe_zone,
			'zone_label'     => $zone['label'],
			'transit_days'   => $zone['transit_days'],
			'unit_count'     => $safe_units,
			'discount_rate'  => $discount_rate,
			'discount_label' => $discount_label,
			'freight_fee'    => $fee,
			'freight_waived' => $waived,
		);
	}

	/**
	 * Extract and strictly validate all 3 posted specification strings against allowlists.
	 *
	 * @return array{finish: string, voltage: string, dimming: string}|null
	 */
	private function extract_strict_posted_specs(): ?array {
		$raw_finish  = $_POST['ml_finish'] ?? null;
		$raw_voltage = $_POST['ml_voltage'] ?? null;
		$raw_dimming = $_POST['ml_dimming'] ?? null;

		if ( ! is_string( $raw_finish ) || ! is_string( $raw_voltage ) || ! is_string( $raw_dimming ) ) {
			return null;
		}

		$finish  = sanitize_key( wp_unslash( $raw_finish ) );
		$voltage = sanitize_key( wp_unslash( $raw_voltage ) );
		$dimming = sanitize_key( wp_unslash( $raw_dimming ) );

		if (
			! isset( self::FINISH_CATALOG[ $finish ] ) ||
			! isset( self::VOLTAGE_CATALOG[ $voltage ] ) ||
			! isset( self::DIMMING_CATALOG[ $dimming ] )
		) {
			return null;
		}

		return array(
			'finish'  => $finish,
			'voltage' => $voltage,
			'dimming' => $dimming,
		);
	}

	/**
	 * Resolve deterministic trade discount tier by total qualifying fixture count.
	 */
	private function resolve_trade_discount_rate( int $unit_count ): float {
		if ( $unit_count >= 8 ) {
			return 0.15;
		}
		if ( $unit_count >= 4 ) {
			return 0.10;
		}
		return 0.0;
	}

	/**
	 * Build a normalized specification payload for cart and order storage.
	 *
	 * @return array<string, mixed>
	 */
	private function build_spec_payload(
		string $finish_key,
		string $voltage_key,
		string $dimming_key,
		string $base_sku,
		int $base_lead_weeks
	): array {
		$finish  = self::FINISH_CATALOG[ $finish_key ];
		$voltage = self::VOLTAGE_CATALOG[ $voltage_key ];
		$dimming = self::DIMMING_CATALOG[ $dimming_key ];

		$surcharge  = $finish['delta'] + $voltage['delta'] + $dimming['delta'];
		$min_weeks  = $base_lead_weeks + $finish['lead_offset'] + $voltage['lead_offset'];
		$max_weeks  = $min_weeks + 1;
		$spec_sku   = sprintf( '%s-%s-%s-%s', $base_sku, $finish['code'], $voltage['code'], $dimming['code'] );
		$lead_label = sprintf( '%d to %d weeks', $min_weeks, $max_weeks );

		return array(
			'finish_key'    => $finish_key,
			'finish_label'  => $finish['label'],
			'voltage_key'   => $voltage_key,
			'voltage_label' => $voltage['label'],
			'dimming_key'   => $dimming_key,
			'dimming_label' => $dimming['label'],
			'surcharge'     => $surcharge,
			'lead_weeks'    => $min_weeks,
			'lead_label'    => $lead_label,
			'spec_sku'      => $spec_sku,
		);
	}

	/**
	 * Resolve lead time (variation -> parent -> BASE_LEAD_WEEKS) and unique fallback SKU per product ID.
	 *
	 * @return array{lead_weeks: int, base_sku: string}
	 */
	private function get_cached_product_meta( ?WC_Product $product ): array {
		if ( null === $product ) {
			return array(
				'lead_weeks' => self::BASE_LEAD_WEEKS,
				'base_sku'   => 'ML-ITEM-0',
			);
		}

		$id = $product->get_id();
		if ( isset( $this->product_meta_cache[ $id ] ) ) {
			return $this->product_meta_cache[ $id ];
		}

		$lead_weeks = (int) $product->get_meta( '_ml_lead_weeks_base', true );
		if ( $lead_weeks <= 0 && $product->is_type( 'variation' ) && $product->get_parent_id() > 0 ) {
			$parent = wc_get_product( $product->get_parent_id() );
			if ( $parent instanceof WC_Product ) {
				$lead_weeks = (int) $parent->get_meta( '_ml_lead_weeks_base', true );
			}
		}
		if ( $lead_weeks <= 0 ) {
			$lead_weeks = self::BASE_LEAD_WEEKS;
		}

		$raw_sku  = $product->get_sku();
		$base_sku = '' !== $raw_sku
			? strtoupper( sanitize_text_field( $raw_sku ) )
			: sprintf( 'ML-ITEM-%d', $id );

		$this->product_meta_cache[ $id ] = array(
			'lead_weeks' => $lead_weeks,
			'base_sku'   => $base_sku,
		);

		return $this->product_meta_cache[ $id ];
	}

	public function sanitize_finish_key( mixed $value ): string {
		$key = sanitize_key( (string) $value );
		return isset( self::FINISH_CATALOG[ $key ] ) ? $key : 'aged-brass';
	}

	public function sanitize_voltage_key( mixed $value ): string {
		$key = sanitize_key( (string) $value );
		return isset( self::VOLTAGE_CATALOG[ $key ] ) ? $key : '120v-ul';
	}

	public function sanitize_dimming_key( mixed $value ): string {
		$key = sanitize_key( (string) $value );
		return isset( self::DIMMING_CATALOG[ $key ] ) ? $key : 'elv-triac';
	}
}

add_action(
	'plugins_loaded',
	static function (): void {
		if ( class_exists( 'WooCommerce' ) ) {
			( new Spec_Cart_Plugin() )->register();
		}
	}
);
