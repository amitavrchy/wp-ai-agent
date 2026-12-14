<?php
/**
 * WooCommerce reads and staged writes.
 *
 * @package WP_AI_Agent
 */

declare(strict_types=1);

namespace CodeSaucer\WpAiAgent\Features;

use CodeSaucer\WpAiAgent\UserException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Uses WooCommerce CRUD. Price and coupon changes are returned as change-set operations.
 */
class WooHelper {

	/**
	 * Whether WooCommerce is loaded.
	 */
	public function available(): bool {
		return class_exists( '\WooCommerce' ) && function_exists( 'wc_get_products' );
	}

	/**
	 * Report periods and their length in days.
	 *
	 * @var array<string, int>
	 */
	private const PERIODS = array(
		'today' => 1,
		'week'  => 7,
		'month' => 30,
		'year'  => 365,
	);

	/**
	 * Whether the checkout page is built with the woocommerce/checkout block.
	 *
	 * The block checkout ignores woocommerce_checkout_fields; fields must be
	 * registered with woocommerce_register_additional_checkout_field instead.
	 */
	public function checkout_uses_block(): bool {
		if ( ! $this->available() || ! function_exists( 'wc_get_page_id' ) ) {
			return false;
		}
		$page_id = (int) wc_get_page_id( 'checkout' );
		if ( $page_id <= 0 ) {
			return false;
		}
		$post = get_post( $page_id );
		if ( ! $post instanceof \WP_Post ) {
			return false;
		}
		return has_block( 'woocommerce/checkout', $post );
	}

	/**
	 * Validate a report period. Empty means month.
	 *
	 * @param string $period today|week|month|year.
	 */
	public static function normalize_period( string $period ): string {
		$period = strtolower( trim( $period ) );
		if ( '' === $period ) {
			return 'month';
		}
		if ( ! isset( self::PERIODS[ $period ] ) ) {
			throw new UserException( __( 'The report period must be today, week, month, or year.', 'wp-ai-agent' ) );
		}
		return $period;
	}

	/**
	 * Sales totals for a period.
	 *
	 * @param string $period today|week|month|year. Empty means month.
	 * @return array<string, mixed>
	 */
	public function report( string $period ): array {
		$period = self::normalize_period( $period );
		$this->require_woo();
		$after = $this->after( $period );
		$orders = wc_get_orders(
			array(
				'limit'        => 200,
				'status'       => array( 'wc-completed', 'wc-processing' ),
				'date_created' => '>' . $after,
				'return'       => 'objects',
			)
		);
		$revenue = 0.0;
		$counts  = array();
		if ( is_array( $orders ) ) {
			foreach ( $orders as $order ) {
				if ( ! is_object( $order ) || ! method_exists( $order, 'get_total' ) ) {
					continue;
				}
				$revenue += (float) $order->get_total();
				if ( method_exists( $order, 'get_items' ) ) {
					foreach ( $order->get_items() as $item ) {
						$name = method_exists( $item, 'get_name' ) ? (string) $item->get_name() : '';
						$qty  = method_exists( $item, 'get_quantity' ) ? (int) $item->get_quantity() : 0;
						if ( '' === $name ) {
							continue;
						}
						$counts[ $name ] = ( $counts[ $name ] ?? 0 ) + $qty;
					}
				}
			}
		}
		arsort( $counts );
		$top = array();
		foreach ( array_slice( $counts, 0, 5, true ) as $name => $qty ) {
			$top[] = array(
				'name' => (string) $name,
				'qty'  => (int) $qty,
			);
		}
		return array(
			'period'  => $period,
			'orders'  => is_array( $orders ) ? count( $orders ) : 0,
			'revenue' => round( $revenue, 2 ),
			'top'     => $top,
		);
	}

	/**
	 * Recent orders matching a search string.
	 *
	 * @param string $search Email, order number, or name.
	 * @return array<int, array<string, mixed>>
	 */
	public function orders( string $search ): array {
		$this->require_woo();
		$args = array(
			'limit'  => 10,
			'return' => 'objects',
		);
		if ( is_email( $search ) ) {
			$args['billing_email'] = $search;
		} elseif ( ctype_digit( $search ) ) {
			$args['include'] = array( (int) $search );
		}
		$rows = wc_get_orders( $args );
		$out  = array();
		if ( ! is_array( $rows ) ) {
			return array();
		}
		foreach ( $rows as $order ) {
			if ( ! is_object( $order ) || ! method_exists( $order, 'get_id' ) ) {
				continue;
			}
			$out[] = array(
				'id'     => (int) $order->get_id(),
				'status' => method_exists( $order, 'get_status' ) ? (string) $order->get_status() : '',
				'total'  => method_exists( $order, 'get_total' ) ? (string) $order->get_total() : '',
				'email'  => method_exists( $order, 'get_billing_email' ) ? (string) $order->get_billing_email() : '',
			);
		}
		return $out;
	}

	/**
	 * Product search.
	 *
	 * @param string $query Search text.
	 * @return array<int, array<string, mixed>>
	 */
	public function products( string $query ): array {
		$this->require_woo();
		$rows = wc_get_products(
			array(
				'limit'  => 10,
				'status' => array( 'publish', 'draft', 'private' ),
				's'      => $query,
			)
		);
		$out = array();
		if ( ! is_array( $rows ) ) {
			return array();
		}
		foreach ( $rows as $product ) {
			if ( ! is_object( $product ) || ! method_exists( $product, 'get_id' ) ) {
				continue;
			}
			$out[] = array(
				'id'    => (int) $product->get_id(),
				'name'  => method_exists( $product, 'get_name' ) ? (string) $product->get_name() : '',
				'price' => method_exists( $product, 'get_regular_price' ) ? (string) $product->get_regular_price() : '',
				'sku'   => method_exists( $product, 'get_sku' ) ? (string) $product->get_sku() : '',
			);
		}
		return $out;
	}

	/**
	 * Operation for a product field change. The pipeline applies it.
	 *
	 * @param int                  $product_id Product id.
	 * @param array<string, mixed> $fields Fields to change.
	 * @return array<string, mixed>
	 */
	public function product_operation( int $product_id, array $fields ): array {
		$this->require_woo();
		$product = wc_get_product( $product_id );
		if ( ! is_object( $product ) ) {
			throw new UserException( __( 'That product does not exist.', 'wp-ai-agent' ) );
		}
		$allowed = array( 'name', 'regular_price', 'sale_price', 'stock_quantity', 'status' );
		$before  = array();
		$after   = array();
		foreach ( $allowed as $key ) {
			if ( ! array_key_exists( $key, $fields ) ) {
				continue;
			}
			$getter = 'get_' . $key;
			$before[ $key ] = method_exists( $product, $getter ) ? $product->$getter() : null;
			$after[ $key ]  = $fields[ $key ];
		}
		if ( ! $after ) {
			throw new UserException( __( 'Name a product field to change, such as regular_price.', 'wp-ai-agent' ) );
		}
		return array(
			'type'       => 'update_product',
			'product_id' => $product_id,
			'fields'     => $after,
			'before'     => $before,
			'diff'       => sprintf( "product %d\n%s\n", $product_id, (string) wp_json_encode( $after ) ),
		);
	}

	/**
	 * Operation for a coupon. The pipeline creates it.
	 *
	 * @param array<string, mixed> $args Coupon fields.
	 * @return array<string, mixed>
	 */
	public function coupon_operation( array $args ): array {
		$this->require_woo();
		$code = strtolower( sanitize_text_field( (string) ( $args['code'] ?? '' ) ) );
		if ( ! preg_match( '/^[a-z0-9_-]{3,40}$/', $code ) ) {
			throw new UserException( __( 'Use a coupon code of letters, numbers, _ or -.', 'wp-ai-agent' ) );
		}
		$amount = isset( $args['amount'] ) ? (string) $args['amount'] : '';
		if ( ! is_numeric( $amount ) || (float) $amount <= 0 ) {
			throw new UserException( __( 'The discount amount has to be greater than zero.', 'wp-ai-agent' ) );
		}
		$type = (string) ( $args['discount_type'] ?? 'percent' );
		if ( ! in_array( $type, array( 'percent', 'fixed_cart', 'fixed_product' ), true ) ) {
			$type = 'percent';
		}
		return array(
			'type'          => 'create_coupon',
			'code'          => $code,
			'amount'        => $amount,
			'discount_type' => $type,
			'diff'          => sprintf( "+ coupon %s %s %s\n", $code, $type, $amount ),
		);
	}

	/**
	 * Apply a WooCommerce operation. Used by the pipeline.
	 *
	 * @param array<string, mixed> $op Operation.
	 */
	public function apply( array $op ): void {
		$this->require_woo();
		if ( 'update_product' === ( $op['type'] ?? '' ) ) {
			$product = wc_get_product( (int) $op['product_id'] );
			if ( ! is_object( $product ) ) {
				throw new UserException( __( 'That product does not exist.', 'wp-ai-agent' ) );
			}
			foreach ( (array) ( $op['fields'] ?? array() ) as $key => $value ) {
				$setter = 'set_' . $key;
				if ( method_exists( $product, $setter ) ) {
					$product->$setter( $value );
				}
			}
			$product->save();
			return;
		}
		if ( 'create_coupon' === ( $op['type'] ?? '' ) ) {
			$coupon = new \WC_Coupon();
			$coupon->set_code( (string) $op['code'] );
			$coupon->set_amount( (string) $op['amount'] );
			$coupon->set_discount_type( (string) $op['discount_type'] );
			$coupon->save();
		}
	}

	/**
	 * Restore product fields or delete a coupon this change created.
	 *
	 * @param array<string, mixed> $op Operation.
	 */
	public function rollback( array $op ): void {
		if ( ! $this->available() ) {
			return;
		}
		if ( 'update_product' === ( $op['type'] ?? '' ) ) {
			$product = wc_get_product( (int) $op['product_id'] );
			if ( ! is_object( $product ) ) {
				return;
			}
			foreach ( (array) ( $op['before'] ?? array() ) as $key => $value ) {
				$setter = 'set_' . $key;
				if ( method_exists( $product, $setter ) ) {
					$product->$setter( $value );
				}
			}
			$product->save();
		}
		if ( 'create_coupon' === ( $op['type'] ?? '' ) ) {
			$id = wc_get_coupon_id_by_code( (string) $op['code'] );
			if ( $id ) {
				wp_delete_post( $id, true );
			}
		}
	}

	/**
	 * @param string $period Period key.
	 */
	private function after( string $period ): string {
		$days = self::PERIODS[ $period ] ?? self::PERIODS['month'];
		return (string) ( time() - $days * DAY_IN_SECONDS );
	}

	/**
	 * Fail when WooCommerce is not active.
	 */
	private function require_woo(): void {
		if ( ! $this->available() ) {
			throw new UserException( __( 'WooCommerce is not active.', 'wp-ai-agent' ) );
		}
	}
}
