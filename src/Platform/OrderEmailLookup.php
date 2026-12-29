<?php
/**
 * Optional adapter capability: list the orders placed with an email address.
 *
 * Used by the guest lookup to match the number the shop prints on the order (which
 * may not be the internal ID) among the orders of the email the guest typed.
 * Kept separate from OrderDataSource so adapters written by third parties keep working.
 *
 * @package WebWakeUpWdb\WithdrawalButton
 */

declare( strict_types=1 );

namespace WebWakeUpWdb\WithdrawalButton\Platform;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Adapters that can list orders by email.
 */
interface OrderEmailLookup {

	/**
	 * Internal order references placed with an email address, newest first.
	 *
	 * @param string $email Customer email (billing email).
	 * @param int    $limit Maximum number of references to return.
	 * @return string[]
	 */
	public function find_order_refs_by_email( string $email, int $limit ): array;
}
