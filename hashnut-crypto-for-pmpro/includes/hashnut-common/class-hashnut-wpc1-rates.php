<?php
/**
 * HashNut shared WordPress library, version 1 — store currency → US dollars.
 *
 * Same rule as the WooCommerce plugin: USD is 1:1; NGN uses HashNut's rate service (GET /v1/rates/usdt-ngn, the
 * Nigerian market rate checked against an international reference on HashNut's side). Other currencies are not
 * offered (the payment option is hidden), so a buyer is never charged at a guessed rate.
 *
 * @package HashNut_Common
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'HashNut_WPC1_Rates', false ) ) {

	/**
	 * Rates.
	 */
	class HashNut_WPC1_Rates {

		const TTL      = 60; // HashNut refreshes its rate every minute.
		const FAIL_TTL = 60; // After a failure, don't ask again for a minute (keeps checkout fast).

		/**
		 * Currencies the plugins can price.
		 *
		 * @return string[]
		 */
		public static function supported() {
			return (array) apply_filters( 'hashnut_supported_currencies', array( 'USD', 'NGN' ) );
		}

		/**
		 * Is this currency supported?
		 *
		 * @param string $currency ISO code.
		 * @return bool
		 */
		public static function is_supported( $currency ) {
			return in_array( strtoupper( (string) $currency ), self::supported(), true );
		}

		/**
		 * Plausible range for a rate (anything outside is a bad answer).
		 *
		 * @param string $currency Currency.
		 * @return float[]
		 */
		public static function sane_range( $currency ) {
			$ranges = array( 'NGN' => array( 100.0, 100000.0 ) );
			return isset( $ranges[ $currency ] ) ? $ranges[ $currency ] : array( 0.000001, 1.0e9 );
		}

		/**
		 * Parse HashNut's rate answer.
		 *
		 * @param string $body Raw JSON.
		 * @return array|null rate, source, updated
		 */
		public static function parse( $body ) {
			$data = json_decode( (string) $body, true );
			if ( ! is_array( $data ) || ! isset( $data['object'] ) || 'rate' !== $data['object'] ) {
				return null;
			}
			if ( isset( $data['status'] ) && 'unavailable' === $data['status'] ) {
				return null;
			}
			$rate = isset( $data['rate'] ) && is_numeric( $data['rate'] ) ? (float) $data['rate'] : 0.0;
			if ( ! ( $rate > 0 ) || ! is_finite( $rate ) ) {
				return null;
			}
			return array(
				'rate'    => $rate,
				'source'  => 'hashnut:' . ( isset( $data['source'] ) ? preg_replace( '/[^a-z0-9_(),:.-]/', '', strtolower( (string) $data['source'] ) ) : 'rate' ),
				'updated' => isset( $data['updated'] ) ? (int) $data['updated'] : time(),
			);
		}

		/**
		 * Rate for a currency: 1 USD = rate × currency.
		 *
		 * @param string $currency ISO code.
		 * @param string $api_base API base URL from settings.
		 * @return array ok, rate, source, updated, error
		 */
		public static function quote( $currency, $api_base ) {
			$currency = strtoupper( (string) $currency );
			if ( 'USD' === $currency ) {
				return array(
					'ok'      => true,
					'rate'    => 1.0,
					'source'  => 'usd',
					'updated' => time(),
					'error'   => '',
				);
			}
			if ( ! self::is_supported( $currency ) ) {
				return array(
					'ok'    => false,
					'error' => 'unsupported_currency',
				);
			}
			$key    = 'hashnut_wpc1_rate_' . strtolower( $currency );
			$cached = get_transient( $key );
			if ( is_array( $cached ) ) {
				return $cached;
			}
			$res  = wp_remote_get(
				HashNut_WPC1_API::api_root( $api_base ) . '/rates/usdt-' . strtolower( $currency ),
				array(
					'timeout' => 4,
					'headers' => array( 'Accept' => 'application/json' ),
				)
			);
			$data = ( ! is_wp_error( $res ) && 200 === (int) wp_remote_retrieve_response_code( $res ) ) ? self::parse( wp_remote_retrieve_body( $res ) ) : null;
			list( $min, $max ) = self::sane_range( $currency );
			if ( $data && ( $data['rate'] < $min || $data['rate'] > $max ) ) {
				$data = null;
			}
			$out = $data ? array_merge(
				array(
					'ok'    => true,
					'error' => '',
				),
				$data
			) : array(
				'ok'    => false,
				'error' => 'rate_unavailable',
			);
			set_transient( $key, $out, $data ? self::TTL : self::FAIL_TTL );
			return $out;
		}

		/**
		 * Store-currency amount → USD, rounded UP to the cent (never undercharge); at least 0.01.
		 *
		 * @param float $amount Amount in store currency.
		 * @param float $rate   Store currency per 1 USD.
		 * @return float
		 */
		public static function to_usd( $amount, $rate ) {
			if ( $rate <= 0 ) {
				return 0.0;
			}
			$cents = (int) ceil( round( (float) $amount / (float) $rate * 100, 6 ) );
			return (float) max( 1, $cents ) / 100;
		}
	}
}
