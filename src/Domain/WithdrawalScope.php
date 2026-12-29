<?php
/**
 * Remaining quantities under the existing product-name statement contract.
 *
 * @package WebWakeUpWdb\WithdrawalButton
 */

declare( strict_types=1 );

namespace WebWakeUpWdb\WithdrawalButton\Domain;

use WebWakeUpWdb\WithdrawalButton\Platform\NormalizedOrder;
use WebWakeUpWdb\WithdrawalButton\Platform\OrderDataSource;
use WebWakeUpWdb\WithdrawalButton\Storage\LogRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Reconcile confirmed statements only. Pending statements never consume stock. */
final class WithdrawalScope {

	/**
	 * Quantities already withdrawn by name.
	 *
	 * @var array
	 */
	private $used = array();

	/**
	 * Remaining line items.
	 *
	 * @var array
	 */
	public $items = array();

	/**
	 * Names of the remaining products the right does not cover, when others are still covered.
	 *
	 * @var string[]
	 */
	public $exempt = array();

	/**
	 * An explicit whole-order request also closes orders with unknown lines.
	 *
	 * @var bool
	 */
	public $exhausted = false;

	/**
	 * Read the running totals, reconstructing pre-upgrade requests from evidence.
	 *
	 * @param OrderDataSource $adapter Order storage.
	 * @param NormalizedOrder $order   Original order.
	 */
	public function __construct( OrderDataSource $adapter, NormalizedOrder $order ) {
		$ref    = $order->order_ref;
		$totals = $adapter->get_meta( $ref, 'withdrawn' );
		if ( is_array( $totals ) ) {
			$this->used      = $totals;
			$this->exhausted = empty( $totals );
		} elseif ( 'wb-requested' === $order->status || $adapter->get_meta( $ref, 'status' ) || $adapter->get_meta( $ref, 'confirmed_uid' ) ) {
			$this->exhausted = true;
			foreach ( ( new LogRepository() )->for_order( $order->platform, $ref ) as $row ) {
				if ( 'confirmed' !== $row['event'] ) {
					continue;
				}
				$payload         = json_decode( $row['payload_json'], true );
				$statement       = $payload['statement'] ?? array();
				$this->exhausted = empty( $statement['products'] );
				if ( $this->exhausted ) {
					break;
				}
				foreach ( $statement['products'] as $name ) {
					$qty = $statement['product_quantities'][ $name ] ?? $statement['product_qty'][ $name ] ?? null;
					// Legacy missing quantities meant the entire line.
					$this->used[ $name ] = null === $qty ? PHP_INT_MAX : ( $this->used[ $name ] ?? 0 ) + (int) $qty;
				}
			}
		}
		if ( $this->exhausted ) {
			return;
		}

		$used = $this->used;
		foreach ( $order->items as $item ) {
			$name          = WithdrawalRequest::product_name( (string) $item['name'] );
			$qty           = (int) ( $item['qty'] ?? 1 );
			$taken         = min( $qty, $used[ $name ] ?? 0 );
			$used[ $name ] = ( $used[ $name ] ?? 0 ) - $taken;
			if ( $qty > $taken ) {
				$item['qty']   = $qty - $taken;
				$this->items[] = $item;
			}
		}
		$this->exhausted = ! empty( $this->used ) && empty( $this->items );
		$this->set_exempt_aside( $order );
	}

	/**
	 * In a mixed order, keep only the lines the right of withdrawal still covers (Art. 59).
	 *
	 * An order with no covered line is left as it is: the applicability decision hides the function
	 * and explains why.
	 *
	 * @param NormalizedOrder $order Original order.
	 * @return void
	 */
	private function set_exempt_aside( NormalizedOrder $order ): void {
		$evaluator = new ArticleFiftyNineEvaluator();
		$covered   = array();
		$exempt    = array();
		foreach ( $this->items as $item ) {
			if ( $evaluator->item_is_withdrawable( $item, $order ) ) {
				$covered[] = $item;
			} else {
				$exempt[] = WithdrawalRequest::product_name( (string) $item['name'] );
			}
		}
		if ( $covered && $exempt ) {
			$this->items  = $covered;
			$this->exempt = array_values( array_unique( $exempt ) );
		}
	}

	/**
	 * Group identical display names because the public quantity map has one key per name.
	 *
	 * @return array
	 */
	public function choices(): array {
		$choices = array();
		foreach ( $this->items as $item ) {
			$name = WithdrawalRequest::product_name( (string) $item['name'] );
			if ( isset( $choices[ $name ] ) ) {
				$choices[ $name ]['qty'] += $item['qty'];
			} else {
				$choices[ $name ] = $item;
			}
		}
		return $choices;
	}

	/**
	 * Bound the selection and make implicit remaining quantities explicit.
	 *
	 * @param WithdrawalRequest $request Statement to normalize.
	 * @return bool False for exhausted, invalid or stale selections.
	 */
	public function normalize( WithdrawalRequest $request ): bool {
		if ( $this->exhausted || ! $request->is_valid() || ! $request->valid_selection ) {
			return false;
		}
		$choices = $this->choices();
		if ( empty( $request->products ) && ( $this->used || $this->exempt ) ) {
			$request->products = array_map( 'strval', array_keys( $choices ) );
		}
		$quantities = array();
		foreach ( $request->products as $name ) {
			if ( ! isset( $choices[ $name ] ) ) {
				return false;
			}
			$max = $choices[ $name ]['qty'];
			$qty = $request->product_quantities[ $name ] ?? $max;
			if ( ! is_int( $qty ) || $qty < 1 ) {
				return false;
			}
			$quantities[ $name ] = min( $qty, $max );
		}
		$request->product_quantities = $quantities;
		return true;
	}

	/**
	 * An empty map is a confirmed whole-order withdrawal, distinct from absent meta.
	 *
	 * @param WithdrawalRequest $request Normalized selection.
	 * @return array
	 */
	public function totals( WithdrawalRequest $request ): array {
		$used = $this->used;
		foreach ( $request->product_quantities as $name => $qty ) {
			$used[ $name ] = ( $used[ $name ] ?? 0 ) + $qty;
		}
		return $used;
	}
}
