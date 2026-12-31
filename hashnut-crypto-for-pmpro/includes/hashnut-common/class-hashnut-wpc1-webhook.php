<?php
/**
 * HashNut shared WordPress library, version 1 — webhook signature and payload.
 *
 * Header "HashNut-Signature: t=<unix>,v1=<hex>", hex = HMAC-SHA256(secret, "<t>.<raw body>"). Older than 5 minutes = rejected.
 *
 * @package HashNut_Common
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'HashNut_WPC1_Webhook', false ) ) {

	/**
	 * Signature check and event parsing. Platform plugins decide what an event means for their records.
	 */
	class HashNut_WPC1_Webhook {

		const TOLERANCE = 300;

		/**
		 * Plugins sharing /wp-json/hashnut/v1/webhook (HashNut allows one webhook URL per environment, so a site
		 * running several HashNut plugins needs one address that hands each event to the right plugin).
		 *
		 * @var array prefix => [ secrets callable, handler callable, logger ]
		 */
		private static $handlers = array();

		/**
		 * Register a plugin on the shared endpoint.
		 *
		 * @param string   $prefix  Reference prefix this plugin owns ("edd", "give", "pmpro").
		 * @param callable $secrets Returns the plugin's webhook secrets keyed by environment.
		 * @param callable $handler Same signature as receive()'s handler.
		 * @param callable $logger  Logger.
		 */
		public static function add_handler( $prefix, $secrets, $handler, $logger = null ) {
			self::$handlers[ $prefix ] = array( $secrets, $handler, $logger );
			if ( ! has_action( 'rest_api_init', array( __CLASS__, 'shared_route' ) ) ) {
				add_action( 'rest_api_init', array( __CLASS__, 'shared_route' ) );
			}
		}

		/**
		 * The shared webhook URL.
		 *
		 * @return string
		 */
		public static function shared_url() {
			return rest_url( 'hashnut/v1/webhook' );
		}

		/**
		 * Register the shared route.
		 */
		public static function shared_route() {
			register_rest_route(
				'hashnut/v1',
				'/webhook',
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'shared_receive' ),
					'permission_callback' => '__return_true', // Authenticated by the HMAC signature.
				)
			);
		}

		/**
		 * Shared endpoint: find the plugin from the order reference, then verify with that plugin's secrets.
		 *
		 * @param WP_REST_Request $request Request.
		 * @return WP_REST_Response
		 */
		public static function shared_receive( $request ) {
			$evt    = json_decode( (string) $request->get_body(), true );
			$ref    = is_array( $evt ) && isset( $evt['data']['object']['metadata']['ref'] ) ? (string) $evt['data']['object']['metadata']['ref'] : '';
			$prefix = (string) strtok( $ref, ':' );
			if ( '' !== $ref && isset( self::$handlers[ $prefix ] ) ) {
				list( $secrets, $handler, $logger ) = self::$handlers[ $prefix ];
				return self::receive( $request, (array) call_user_func( $secrets ), $handler, $logger );
			}
			// No order of ours (test.ping, another site's order, …): still check the signature against every plugin.
			foreach ( self::$handlers as $h ) {
				$envs = self::verify( (string) $request->get_body(), (string) $request->get_header( 'hashnut_signature' ), (array) call_user_func( $h[0] ) );
				if ( ! is_wp_error( $envs ) ) {
					return new WP_REST_Response(
						array(
							'received' => true,
							'result'   => 'unknown order',
						),
						200
					);
				}
			}
			return new WP_REST_Response( array( 'error' => 'bad_signature' ), 400 );
		}

		/**
		 * Which environments' secrets signed this body?
		 *
		 * @param string   $raw     Raw body.
		 * @param string   $header  HashNut-Signature header.
		 * @param array    $secrets Secrets keyed by environment ("sandbox" / "production"); empty secrets are skipped.
		 * @param int|null $now     Current time (tests).
		 * @return string[]|WP_Error Matching environments.
		 */
		public static function verify( $raw, $header, array $secrets, $now = null ) {
			$now  = null === $now ? time() : (int) $now;
			$t    = null;
			$sigs = array();
			foreach ( explode( ',', (string) $header ) as $part ) {
				$kv = explode( '=', trim( $part ), 2 );
				if ( 2 !== count( $kv ) ) {
					continue;
				}
				if ( 't' === $kv[0] && ctype_digit( $kv[1] ) ) {
					$t = (int) $kv[1];
				} elseif ( 'v1' === $kv[0] ) {
					$sigs[] = strtolower( $kv[1] );
				}
			}
			if ( null === $t || ! $sigs ) {
				return new WP_Error( 'bad_signature', 'Missing or malformed HashNut-Signature header.' );
			}
			if ( abs( $now - $t ) > self::TOLERANCE ) {
				return new WP_Error( 'stale_signature', 'Signature timestamp is outside the 5-minute window.' );
			}
			$envs = array();
			foreach ( $secrets as $env => $secret ) {
				if ( '' === (string) $secret ) {
					continue;
				}
				$expected = hash_hmac( 'sha256', $t . '.' . $raw, (string) $secret );
				foreach ( $sigs as $s ) {
					if ( hash_equals( $expected, $s ) ) {
						$envs[] = $env;
						break;
					}
				}
			}
			if ( ! $envs ) {
				return new WP_Error( 'bad_signature', 'Signature does not match.' );
			}
			return $envs;
		}

		/**
		 * Parse a verified body.
		 *
		 * @param string $raw      Raw body.
		 * @param string $event_id HashNut-Event-Id header (fallback when the body has no id).
		 * @return array|WP_Error type, id, object
		 */
		public static function parse( $raw, $event_id = '' ) {
			$evt = json_decode( (string) $raw, true );
			if ( ! is_array( $evt ) || empty( $evt['type'] ) || ! isset( $evt['data']['object'] ) || ! is_array( $evt['data']['object'] ) ) {
				return new WP_Error( 'bad_payload', 'Not a HashNut event.' );
			}
			return array(
				'type'   => sanitize_text_field( (string) $evt['type'] ),
				'id'     => isset( $evt['id'] ) ? sanitize_text_field( (string) $evt['id'] ) : sanitize_text_field( (string) $event_id ),
				'object' => $evt['data']['object'],
			);
		}

		/**
		 * Receive a delivery: verify, parse, then hand order events to the platform.
		 *
		 * @param WP_REST_Request $request Request.
		 * @param array           $secrets Webhook secrets keyed by environment.
		 * @param callable        $handler function ( array $event, string[] $envs ): array [ int status, string result ].
		 * @param callable|null   $logger  Logger.
		 * @return WP_REST_Response
		 */
		public static function receive( $request, array $secrets, $handler, $logger = null ) {
			$log = function ( $m, $l ) use ( $logger ) {
				if ( is_callable( $logger ) ) {
					call_user_func( $logger, $m, $l );
				}
			};
			$raw = (string) $request->get_body();
			if ( ! array_filter( $secrets, 'strlen' ) ) {
				$log( 'Webhook rejected: no webhook secret configured.', 'warning' );
				return new WP_REST_Response( array( 'error' => 'not_configured' ), 400 );
			}
			$envs = self::verify( $raw, (string) $request->get_header( 'hashnut_signature' ), $secrets );
			if ( is_wp_error( $envs ) ) {
				$log( 'Webhook rejected: ' . $envs->get_error_message(), 'warning' );
				return new WP_REST_Response( array( 'error' => $envs->get_error_code() ), 400 );
			}
			$evt = self::parse( $raw, (string) $request->get_header( 'hashnut_event_id' ) );
			if ( is_wp_error( $evt ) ) {
				return new WP_REST_Response( array( 'error' => 'bad_payload' ), 400 );
			}
			if ( 'test.ping' === $evt['type'] ) {
				return new WP_REST_Response( array( 'received' => true ), 200 );
			}
			if ( 0 !== strpos( $evt['type'], 'order.' ) ) {
				return new WP_REST_Response(
					array(
						'received' => true,
						'result'   => 'ignored type',
					),
					200
				);
			}
			list( $status, $result ) = call_user_func( $handler, $evt, $envs );
			$log( sprintf( 'Webhook %s %s → %s', $evt['type'], $evt['id'], $result ), 'debug' );
			return new WP_REST_Response(
				200 === $status ? array(
					'received' => true,
					'result'   => $result,
				) : array( 'error' => $result ),
				$status
			);
		}
	}
}
