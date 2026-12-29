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
	 * The remaining products are listed only to explain why none of them can be withdrawn.
	 *
	 * @var bool
	 */
	public $all_exempt = false;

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
	 * @param string          $except  Request UID to leave out of a reconstruction: a confirmation recorded but not stored yet.
	 */
	public function __construct( OrderDataSource $adapter, NormalizedOrder $order, string $except = '' ) {
		$ref    = $order->order_ref;
		$totals = $adapter->get_meta( $ref, 'withdrawn' );
		if ( is_array( $totals ) ) {
			$this->used      = $totals;
			$this->exhausted = empty( $totals );
		} elseif ( 'wb-requested' === $order->status || $adapter->get_meta( $ref, 'status' ) || $adapter->get_meta( $ref, 'confirmed_uid' ) ) {
			$this->exhausted = true;
			foreach ( ( new LogRepository() )->for_order( $order->platform, $ref ) as $row ) {
				if ( 'confirmed' !== $row['event'] || ( '' !== $except && $except === $row['request_uid'] ) ) {
					continue;
				}
				$payload         = (array) json_decode( (string) $row['payload_json'], true );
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

		$evaluator = new ArticleFiftyNineEvaluator();
		$covered   = array();
		$exempt    = array();
		foreach ( $order->items as $item ) {
			if ( $evaluator->item_is_withdrawable( $item, $order ) ) {
				$covered[] = $item;
			} else {
				$exempt[] = $item;
			}
		}
		// Statements name products, not lines. Of two lines with the same name, the withdrawn units
		// come from the one the right covers (Art. 59): the other one cannot be withdrawn.
		$used    = $this->used;
		$covered = self::remaining( $covered, $used );
		$exempt  = self::remaining( $exempt, $used );
		if ( $covered && $exempt ) {
			$this->exempt = array_values( array_unique( array_map( array( WithdrawalRequest::class, 'product_name' ), array_column( $exempt, 'name' ) ) ) );
		}
		// With nothing covered left the applicability decision hides the function and explains why.
		$this->items      = $covered ? $covered : $exempt;
		$this->all_exempt = ! $covered && $exempt;
		$this->exhausted  = ! empty( $this->used ) && empty( $this->items );
	}

	/**
	 * Subtract the withdrawn units from some lines.
	 *
	 * @param array $lines Line items.
	 * @param array $used  Withdrawn units by product name; what is subtracted is taken off.
	 * @return array Lines with units left.
	 */
	private static function remaining( array $lines, array &$used ): array {
		$left = array();
		foreach ( $lines as $item ) {
			$name          = WithdrawalRequest::product_name( (string) $item['name'] );
			$qty           = (int) ( $item['qty'] ?? 1 );
			$taken         = min( $qty, $used[ $name ] ?? 0 );
			$used[ $name ] = ( $used[ $name ] ?? 0 ) - $taken;
			if ( $qty > $taken ) {
				$item['qty'] = $qty - $taken;
				$left[]      = $item;
			}
		}
		return $left;
	}

	/**
	 * Identify the lines of a statement, to notice an order edited before its confirmation.
	 *
	 * "The whole order" is every line with its units; a selection is the lines it names, whose
	 * units the statement carries itself.
	 *
	 * @param WithdrawalRequest $request Normalized statement.
	 * @return string
	 */
	public function fingerprint( WithdrawalRequest $request ): string {
		$lines = array();
		foreach ( $this->items as $item ) {
			$line = array( (int) ( $item['line_id'] ?? 0 ), (int) ( $item['product_id'] ?? 0 ), (string) $item['name'] );
			if ( ! $request->products ) {
				$line[] = (int) $item['qty'];
			} elseif ( ! in_array( WithdrawalRequest::product_name( (string) $item['name'] ), $request->products, true ) ) {
				continue;
			}
			$lines[] = $line;
		}
		return md5( (string) wp_json_encode( $lines ) );
	}

	/**
	 * The order reduced to the products of a statement.
	 *
	 * @param NormalizedOrder   $order   Original order.
	 * @param WithdrawalRequest $request Normalized statement.
	 * @return NormalizedOrder
	 */
	public function chosen_order( NormalizedOrder $order, WithdrawalRequest $request ): NormalizedOrder {
		$chosen = clone $order;
		$lines  = array();
		foreach ( $this->items as $item ) {
			if ( ! $request->products || in_array( WithdrawalRequest::product_name( (string) $item['name'] ), $request->products, true ) ) {
				$lines[] = $item;
			}
		}
		if ( $lines ) {
			$chosen->items = $lines;
		}
		return $chosen;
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
