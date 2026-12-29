<?php
/**
 * OpenTimestamps provider (free, Bitcoin-anchored).
 *
 * No PHP OTS library exists, so we call the calendar-server HTTP API directly.
 * A 16-byte random nonce is appended before submission to prevent the calendar
 * from correlating identical digests (privacy best practice from the official
 * client). Anchoring is asynchronous (≈30 min–2 h, one Bitcoin block); the
 * upgrade poller completes the proof later.
 *
 * @package WebWakeUpWdb\WithdrawalButton
 */

declare( strict_types=1 );

namespace WebWakeUpWdb\WithdrawalButton\Timestamp;

use WebWakeUpWdb\WithdrawalButton\Debug\Debug;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * OpenTimestamps HTTP provider.
 */
final class OpenTimestampsProvider implements TimestampProvider {

	/**
	 * Public calendar servers (free, no auth).
	 *
	 * @var string[]
	 */
	private const CALENDARS = array(
		'https://a.pool.opentimestamps.org',
		'https://b.pool.opentimestamps.org',
		'https://a.pool.eternitywall.com',
		'https://ots.btc.catallaxy.com',
	);

	/**
	 * {@inheritDoc}
	 */
	public function key(): string {
		return 'opentimestamps';
	}

	/**
	 * Resolve the configured calendar list (filterable).
	 *
	 * @return string[]
	 */
	private function calendars(): array {
		/**
		 * Filter the OpenTimestamps calendar servers.
		 *
		 * @param string[] $calendars Calendar base URLs.
		 */
		return (array) apply_filters( 'webwakeupwdb_ots_calendars', self::CALENDARS );
	}

	/**
	 * {@inheritDoc}
	 */
	public function stamp( string $sha256_hex ): ?array {
		$digest = @hex2bin( $sha256_hex ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( false === $digest || 32 !== strlen( $digest ) ) {
			return null;
		}

		try {
			$nonce = random_bytes( 16 );
		} catch ( \Exception $e ) {
			$nonce = wp_generate_password( 16, true, true );
		}
		$commitment = hash( 'sha256', $digest . $nonce, true ); // 32 raw bytes.

		foreach ( $this->calendars() as $base ) {
			$url = trailingslashit( $base ) . 'digest';
			// SSRF guard: a filter (webwakeupwdb_ots_calendars) can repoint the calendar list,
			// so re-validate at request time and never follow redirects (parity with the
			// webhook + RFC 3161 callers).
			if ( ! \WebWakeUpWdb\WithdrawalButton\Security\OutboundUrlGuard::is_safe_url( $url ) ) {
				continue;
			}
			$response = wp_remote_post(
				$url,
				array(
					'body'               => $commitment,
					'headers'            => array(
						'Accept'       => 'application/vnd.opentimestamps.v1',
						'Content-Type' => 'application/octet-stream',
					),
					'timeout'            => 10,
					'redirection'        => 0,
					'reject_unsafe_urls' => true,
				)
			);
			if ( ! is_wp_error( $response ) && 200 === wp_remote_retrieve_response_code( $response ) ) {
				return array(
					'nonce_hex'  => bin2hex( $nonce ),
					'proof_blob' => (string) wp_remote_retrieve_body( $response ),
					'pending'    => true,
				);
			}
		}

		Debug::warn( 'timestamp', 'ots.stamp_failed', array() );
		return null;
	}

	/**
	 * {@inheritDoc}
	 */
	public function upgrade( array $stamp ): ?array {
		$sha256_hex = (string) ( $stamp['sha256_hex'] ?? '' );
		$nonce_hex  = (string) ( $stamp['nonce_hex'] ?? '' );
		$digest     = @hex2bin( $sha256_hex ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		$nonce      = @hex2bin( $nonce_hex );  // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( false === $digest || false === $nonce ) {
			return null;
		}

		$commitment_hex = strtolower( bin2hex( hash( 'sha256', $digest . $nonce, true ) ) );

		foreach ( $this->calendars() as $base ) {
			$url = trailingslashit( $base ) . 'timestamp/' . $commitment_hex;
			if ( ! \WebWakeUpWdb\WithdrawalButton\Security\OutboundUrlGuard::is_safe_url( $url ) ) {
				continue;
			}
			$response = wp_remote_get(
				$url,
				array(
					'headers'            => array( 'Accept' => 'application/vnd.opentimestamps.v1' ),
					'timeout'            => 10,
					'redirection'        => 0,
					'reject_unsafe_urls' => true,
				)
			);
			if ( is_wp_error( $response ) ) {
				continue;
			}
			if ( 200 === wp_remote_retrieve_response_code( $response ) ) {
				$blob   = (string) wp_remote_retrieve_body( $response );
				$height = self::bitcoin_height( $blob );
				if ( null !== $height ) {
					return array(
						'proof_blob'    => $blob,
						'bitcoin_block' => $height,
					);
				}
				// 200 without a Bitcoin attestation: the calendar only returned a pending or
				// another-calendar attestation. Not confirmed: stay pending.
			}
			// 404 = still pending; try the next calendar / next cron tick.
		}

		return null;
	}

	/**
	 * Bitcoin block height of the first Bitcoin attestation in an OpenTimestamps proof.
	 *
	 * Looks for the Bitcoin block-header attestation tag (05 88 96 0d 73 d7 19 01), then reads
	 * its length-prefixed payload, a varint height. This only reads what the calendar says: it
	 * does not walk the Merkle path or check the block header, so the result is "attested by
	 * the calendar", not "independently verified". Returns null when there is no such attestation.
	 *
	 * @param string $blob Proof bytes returned by the calendar.
	 * @return int|null
	 */
	public static function bitcoin_height( string $blob ): ?int {
		$tag = "\x05\x88\x96\x0d\x73\xd7\x19\x01";
		$pos = strpos( $blob, $tag );
		if ( false === $pos ) {
			return null;
		}
		$pos += strlen( $tag );
		$len  = strlen( $blob );

		// Payload length (varint), then the height (varint) inside the payload.
		$read = static function ( int &$at ) use ( $blob, $len ): ?int {
			$value = 0;
			$shift = 0;
			while ( $at < $len && $shift < 35 ) {
				$byte   = ord( $blob[ $at++ ] );
				$value |= ( $byte & 0x7f ) << $shift;
				if ( 0 === ( $byte & 0x80 ) ) {
					return $value;
				}
				$shift += 7;
			}
			return null;
		};
		$payload_len = $read( $pos );
		if ( null === $payload_len || $payload_len < 1 || $pos + $payload_len > $len ) {
			return null;
		}
		$height = $read( $pos );
		return ( null !== $height && $height > 0 ) ? $height : null;
	}
}
