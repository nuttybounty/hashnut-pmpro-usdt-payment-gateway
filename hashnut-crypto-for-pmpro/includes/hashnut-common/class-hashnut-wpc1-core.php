<?php
/**
 * HashNut shared WordPress library, version 1 — starting a payment, checking a paid order, locking.
 *
 * Every platform plugin (EDD, GiveWP, PMPro) uses these, so the money rules live in one place:
 *  - a HashNut order is created for the store amount converted to USD, with the platform record id in metadata;
 *  - a payment only counts when the HashNut order is paid AND its id, amount and record id all match what this
 *    site stored when it created the order (signature alone is not enough);
 *  - a record is changed under a lock, once per webhook event.
 *
 * @package HashNut_Common
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'HashNut_WPC1_Core', false ) ) {

	/**
	 * Core helpers.
	 */
	class HashNut_WPC1_Core {

		/**
		 * Start a payment: convert, create the HashNut order.
		 *
		 * @param HashNut_WPC1_API $api  API client.
		 * @param array            $args amount (store currency), currency, api_base, ref ("edd:123"), description,
		 *                               merchant_order_id, redirect_url, cancel_url, idem (unique per record + attempt),
		 *                               metadata (extra, strings).
		 * @return array|WP_Error id, url, usd, rate, rate_source, status
		 */
		public static function start( $api, array $args ) {
			$q = HashNut_WPC1_Rates::quote( $args['currency'], $args['api_base'] );
			if ( empty( $q['ok'] ) ) {
				return new WP_Error( 'hashnut_' . $q['error'], 'unsupported_currency' === $q['error'] ? 'This currency is not supported by HashNut.' : 'The exchange rate is not available right now. Please try again in a minute.' );
			}
			$usd = HashNut_WPC1_Rates::to_usd( $args['amount'], $q['rate'] );
			if ( $usd <= 0 ) {
				return new WP_Error( 'hashnut_amount', 'Nothing to pay.' );
			}
			$meta = array_merge(
				isset( $args['metadata'] ) ? (array) $args['metadata'] : array(),
				array(
					'ref'      => (string) $args['ref'],
					'total'    => (string) $args['amount'],
					'currency' => strtoupper( (string) $args['currency'] ),
					'rate'     => (string) round( $q['rate'], 6 ),
					'rate_src' => (string) $q['source'],
					'store'    => (string) wp_parse_url( home_url(), PHP_URL_HOST ),
				)
			);
			$body = array(
				'amount'            => $usd,
				'description'       => substr( (string) $args['description'], 0, 200 ),
				'merchant_order_id' => substr( preg_replace( '/[^A-Za-z0-9_-]/', '-', (string) $args['merchant_order_id'] ), 0, 64 ),
				'redirect_url'      => (string) $args['redirect_url'],
				'cancel_url'        => (string) $args['cancel_url'],
				'metadata'          => array_map( 'strval', $meta ),
			);
			$res  = $api->create_order( $body, (string) $args['idem'] );
			if ( is_wp_error( $res ) ) {
				return $res;
			}
			if ( empty( $res['id'] ) || empty( $res['url'] ) || ! preg_match( '#^https?://#i', (string) $res['url'] ) ) {
				return new WP_Error( 'hashnut_bad_response', 'HashNut did not return a payment page.' );
			}
			return array(
				'id'          => sanitize_text_field( (string) $res['id'] ),
				'url'         => esc_url_raw( (string) $res['url'] ),
				'usd'         => $usd,
				'rate'        => (float) $q['rate'],
				'rate_source' => (string) $q['source'],
				'status'      => isset( $res['status'] ) ? sanitize_key( $res['status'] ) : 'open',
			);
		}

		/**
		 * Does this HashNut order object pay this record?
		 *
		 * @param array $obj      HashNut order (webhook data.object or GET /v1/orders/:id).
		 * @param array $expected id (HashNut order id we stored), usd (amount we created it for), ref ("edd:123").
		 * @return string '' when it does; otherwise the reason (for notes and logs).
		 */
		public static function check_paid( array $obj, array $expected ) {
			$status = isset( $obj['status'] ) ? sanitize_key( $obj['status'] ) : '';
			if ( 'paid' !== $status ) {
				return 'not paid (' . ( '' !== $status ? $status : 'no status' ) . ')';
			}
			$id = isset( $obj['id'] ) ? (string) $obj['id'] : '';
			if ( '' === $id || ! hash_equals( (string) $expected['id'], $id ) ) {
				return 'order id mismatch';
			}
			$amount = isset( $obj['amount'] ) && is_numeric( $obj['amount'] ) ? (float) $obj['amount'] : -1.0;
			if ( abs( $amount - (float) $expected['usd'] ) > 0.005 ) {
				return 'amount mismatch';
			}
			$ref = isset( $obj['metadata']['ref'] ) ? (string) $obj['metadata']['ref'] : '';
			if ( ! hash_equals( (string) $expected['ref'], $ref ) ) {
				return 'reference mismatch';
			}
			return '';
		}

		/**
		 * Is the HashNut order finished without payment?
		 *
		 * @param array $obj HashNut order.
		 * @return bool
		 */
		public static function is_dead( array $obj ) {
			$status = isset( $obj['status'] ) ? sanitize_key( $obj['status'] ) : '';
			$got    = isset( $obj['amount_received'] ) ? (float) $obj['amount_received'] : 0.0;
			return in_array( $status, array( 'expired', 'canceled', 'cancelled' ), true ) && $got <= 0;
		}

		/**
		 * Transaction hashes of a HashNut order.
		 *
		 * @param array $obj HashNut order.
		 * @return string[]
		 */
		public static function tx_hashes( array $obj ) {
			$out = array();
			foreach ( isset( $obj['transactions'] ) && is_array( $obj['transactions'] ) ? $obj['transactions'] : array() as $t ) {
				if ( is_array( $t ) && ! empty( $t['hash'] ) ) {
					$out[] = sanitize_text_field( (string) $t['hash'] );
				}
			}
			return $out;
		}

		/**
		 * "12.50 USD" for notes.
		 *
		 * @param float  $amount Amount.
		 * @param string $unit   Unit.
		 * @return string
		 */
		public static function money( $amount, $unit = 'USD' ) {
			return number_format( (float) $amount, 2, '.', ',' ) . ' ' . $unit;
		}

		/**
		 * Run $callback while holding a lock named $name (atomic INSERT IGNORE into wp_options; stale after 30 s).
		 *
		 * @param string   $name     Lock name (plugin prefix + record id).
		 * @param callable $callback Work.
		 * @param int      $wait     Seconds to wait.
		 * @return mixed|WP_Error Callback result, or WP_Error('busy') when the lock wasn't free.
		 */
		public static function locked( $name, $callback, $wait = 5 ) {
			global $wpdb;
			$name = substr( 'hashnut_lock_' . $name, 0, 191 );
			$end  = microtime( true ) + $wait;
			$got  = false;
			do {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				$got = 1 === (int) $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off')", $name, (string) time() ) );
				if ( $got ) {
					break;
				}
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				$since = (int) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
				if ( $since && time() - $since > 30 ) {
					$wpdb->delete( $wpdb->options, array( 'option_name' => $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
					continue;
				}
				usleep( 200000 );
			} while ( microtime( true ) < $end );
			if ( ! $got ) {
				return new WP_Error( 'busy', 'Busy, try again.' );
			}
			try {
				return call_user_func( $callback );
			} finally {
				$wpdb->delete( $wpdb->options, array( 'option_name' => $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			}
		}

		/**
		 * Short site tag for idempotency keys (two sites on one HashNut account must not collide).
		 *
		 * @return string
		 */
		public static function site_tag() {
			return substr( md5( home_url() ), 0, 8 );
		}
	}
}
