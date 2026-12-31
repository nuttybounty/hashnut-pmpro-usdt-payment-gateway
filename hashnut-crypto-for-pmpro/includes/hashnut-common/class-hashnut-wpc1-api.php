<?php
/**
 * HashNut shared WordPress library, version 1 — API client (/v1).
 *
 * The same file ships inside each HashNut WordPress plugin (Easy Digital Downloads, GiveWP, Paid Memberships Pro).
 * Class names carry the library version, so two plugins bundling the same version load it once and never clash.
 *
 * @package HashNut_Common
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'HashNut_WPC1_API', false ) ) {

	/**
	 * Talks to the HashNut merchant API with a secret key. The key is never logged.
	 */
	class HashNut_WPC1_API {

		/**
		 * API root ending in /v1.
		 *
		 * @var string
		 */
		private $base;

		/**
		 * Secret key (sk_test_… / sk_live_…).
		 *
		 * @var string
		 */
		private $key;

		/**
		 * User-Agent ("HashNut-Crypto-for-EDD/0.1.0; https://shop.example/").
		 *
		 * @var string
		 */
		private $ua;

		/**
		 * Optional logger: function ( string $message, string $level ).
		 *
		 * @var callable|null
		 */
		private $logger;

		/**
		 * Constructor.
		 *
		 * @param string        $base_url API base URL from settings.
		 * @param string        $key      Secret key.
		 * @param string        $ua       User-Agent.
		 * @param callable|null $logger   Logger.
		 */
		public function __construct( $base_url, $key, $ua, $logger = null ) {
			$this->base   = self::api_root( $base_url );
			$this->key    = (string) $key;
			$this->ua     = (string) $ua;
			$this->logger = $logger;
		}

		/**
		 * Normalize the base URL to the /v1 root: "https://host" → "https://host/v1"; "…/v1" stays.
		 *
		 * @param string $base_url Base URL.
		 * @return string
		 */
		public static function api_root( $base_url ) {
			$base = untrailingslashit( trim( (string) $base_url ) );
			if ( ! preg_match( '#/v1$#', $base ) ) {
				$base .= '/v1';
			}
			return $base;
		}

		/**
		 * Create an order.
		 *
		 * @param array  $body            Request body.
		 * @param string $idempotency_key Idempotency-Key header (same key → same order).
		 * @return array|WP_Error
		 */
		public function create_order( array $body, $idempotency_key ) {
			return $this->request( 'POST', '/orders', $body, $idempotency_key );
		}

		/**
		 * Get an order.
		 *
		 * @param string $id HashNut order id.
		 * @return array|WP_Error
		 */
		public function get_order( $id ) {
			return $this->request( 'GET', '/orders/' . rawurlencode( $id ) );
		}

		/**
		 * Cancel an order that hasn't received money.
		 *
		 * @param string $id HashNut order id.
		 * @return array|WP_Error
		 */
		public function cancel_order( $id ) {
			return $this->request( 'POST', '/orders/' . rawurlencode( $id ) . '/cancel', array() );
		}

		/**
		 * Cheap read-only request so HashNut's Apps page shows the site as connected. Failures are ignored.
		 *
		 * @return void
		 */
		public function ping() {
			wp_remote_get(
				$this->base . '/orders?limit=1',
				array(
					'timeout' => 3,
					'headers' => $this->headers(),
				)
			);
		}

		/**
		 * Common headers.
		 *
		 * @return array
		 */
		private function headers() {
			return array(
				'Authorization' => 'Bearer ' . $this->key,
				'Accept'        => 'application/json',
				'User-Agent'    => $this->ua,
			);
		}

		/**
		 * Log through the plugin's logger.
		 *
		 * @param string $message Message.
		 * @param string $level   Level.
		 */
		private function log( $message, $level ) {
			if ( is_callable( $this->logger ) ) {
				call_user_func( $this->logger, $message, $level );
			}
		}

		/**
		 * Send a request.
		 *
		 * @param string      $method HTTP method.
		 * @param string      $path   Path under /v1.
		 * @param array|null  $body   JSON body.
		 * @param string|null $idem   Idempotency key.
		 * @return array|WP_Error Decoded JSON on 2xx.
		 */
		private function request( $method, $path, $body = null, $idem = null ) {
			$args = array(
				'method'  => $method,
				'timeout' => 20,
				'headers' => $this->headers(),
			);
			if ( null !== $body ) {
				$args['headers']['Content-Type'] = 'application/json';
				$args['body']                    = wp_json_encode( $body );
			}
			if ( $idem ) {
				$args['headers']['Idempotency-Key'] = $idem;
			}
			$res = wp_remote_request( $this->base . $path, $args );
			if ( is_wp_error( $res ) ) {
				$this->log( sprintf( 'API %s %s failed: %s', $method, $path, $res->get_error_message() ), 'error' );
				return new WP_Error( 'hashnut_unreachable', $res->get_error_message() );
			}
			$code = (int) wp_remote_retrieve_response_code( $res );
			$data = json_decode( wp_remote_retrieve_body( $res ), true );
			if ( $code < 200 || $code >= 300 ) {
				$err     = is_array( $data ) && isset( $data['error'] ) && is_array( $data['error'] ) ? $data['error'] : array();
				$message = isset( $err['message'] ) ? (string) $err['message'] : 'HTTP ' . $code;
				$ecode   = isset( $err['code'] ) ? (string) $err['code'] : 'http_' . $code;
				$this->log( sprintf( 'API %s %s → %d %s: %s', $method, $path, $code, $ecode, $message ), 'error' );
				return new WP_Error(
					'hashnut_api_error',
					$message,
					array(
						'status' => $code,
						'code'   => $ecode,
					)
				);
			}
			if ( ! is_array( $data ) ) {
				return new WP_Error( 'hashnut_bad_response', 'Unexpected response from HashNut.' );
			}
			return $data;
		}
	}
}
