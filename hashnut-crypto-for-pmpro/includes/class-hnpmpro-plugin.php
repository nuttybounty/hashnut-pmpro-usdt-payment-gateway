<?php
/**
 * HashNut for Paid Memberships Pro: settings, starting payments, webhook, renewals.
 *
 * Checkout: PMPro creates a "token" order → this plugin saves the checkout data on it, creates a HashNut order and
 * sends the member to the HashNut page → the signed webhook (or the member's return) completes the checkout only when
 * the HashNut order is paid and its id, amount and PMPro order id match.
 *
 * Renewals: crypto can't be charged automatically. A recurring level gets an end date one billing cycle ahead; 7 days
 * before it, a renewal invoice (a pending PMPro order) is created and the member gets an email with a payment link on
 * this site. Opening the link creates a fresh HashNut order (HashNut orders only live for minutes); paying it extends
 * the membership by one cycle. Unpaid → PMPro expires the membership on the end date as usual.
 *
 * @package HashNut_Crypto_For_PMPro
 */

defined( 'ABSPATH' ) || exit;

/**
 * Plugin.
 */
class HNPMPro_Plugin {

	const ID   = 'hashnut';
	const CRON = 'hnpmpro_daily';

	/**
	 * True while this plugin completes a checkout (PMPro fires the "before change level" hook again then).
	 *
	 * @var bool
	 */
	public static $completing = false;

	/**
	 * Load once PMPro is there.
	 */
	public static function load() {
		if ( ! class_exists( 'PMProGateway' ) ) {
			return;
		}
		require_once __DIR__ . '/class-pmprogateway-hashnut.php';
		PMProGateway_hashnut::init();
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_action( 'admin_init', array( __CLASS__, 'maybe_checkin' ) );
		add_action( 'template_redirect', array( __CLASS__, 'on_request' ) );
		add_action( self::CRON, array( __CLASS__, 'renewals' ) );
		add_action( 'pmpro_account_bullets_bottom', array( __CLASS__, 'account_link' ) );
		HashNut_WPC1_Webhook::add_handler(
			'pmpro',
			static function () {
				return array(
					'sandbox'    => self::opt( 'sandbox_webhook_secret' ),
					'production' => self::opt( 'production_webhook_secret' ),
				);
			},
			array( __CLASS__, 'on_event' ),
			array( __CLASS__, 'log' )
		);
		if ( ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_event( time() + 300, 'daily', self::CRON );
		}
	}

	/**
	 * Activation: schedule the daily renewal check.
	 */
	public static function activate() {
		if ( ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_event( time() + 300, 'daily', self::CRON );
		}
	}

	/**
	 * Deactivation.
	 */
	public static function deactivate() {
		wp_clear_scheduled_hook( self::CRON );
	}

	// ---------------------------------------------------------------- settings

	/**
	 * Option value.
	 *
	 * @param string $key Key without "pmpro_hashnut_".
	 * @return string
	 */
	public static function opt( $key ) {
		return trim( (string) get_option( 'pmpro_hashnut_' . $key, '' ) );
	}

	/**
	 * API base URL.
	 *
	 * @return string
	 */
	public static function api_base() {
		$b = self::opt( 'api_base' );
		return '' !== $b ? $b : 'https://api.hashnut.com/lite';
	}

	/**
	 * PMPro "Gateway environment": sandbox → HashNut Sandbox, live → Production.
	 *
	 * @param string|null $env PMPro environment (null = current setting).
	 * @return string sandbox|production
	 */
	public static function mode( $env = null ) {
		$env = null === $env ? get_option( 'pmpro_gateway_environment' ) : $env;
		return 'live' === $env ? 'production' : 'sandbox';
	}

	/**
	 * Check in once after the plugin is activated or updated, so HashNut's Apps page shows this site as connected
	 * (saving the settings checks in too). Only the first admin page load per version; no key = nothing is sent.
	 */
	public static function maybe_checkin() {
		if ( get_option( 'hnpmpro_checked_in' ) === HNPMPRO_VERSION ) {
			return;
		}
		update_option( 'hnpmpro_checked_in', HNPMPRO_VERSION, false );
		$api = self::api( self::mode() );
		if ( $api ) {
			$api->ping();
		}
	}

	/**
	 * API client, or null without a key.
	 *
	 * @param string $mode sandbox|production.
	 * @return HashNut_WPC1_API|null
	 */
	public static function api( $mode ) {
		$key = self::opt( $mode . '_key' );
		if ( '' === $key ) {
			return null;
		}
		return new HashNut_WPC1_API( self::api_base(), $key, 'HashNut-Crypto-for-PMPro/' . HNPMPRO_VERSION . '; ' . home_url( '/' ), array( __CLASS__, 'log' ) );
	}

	/**
	 * Webhook URL to paste into HashNut.
	 *
	 * @return string
	 */
	public static function webhook_url() {
		return HashNut_WPC1_Webhook::shared_url(); // One address for every HashNut plugin on this site.
	}

	/**
	 * Debug log. Keys and secrets are never passed in.
	 *
	 * @param string $message Message.
	 * @param string $level   Level.
	 */
	public static function log( $message, $level = 'info' ) {
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			error_log( 'HashNut PMPro [' . $level . '] ' . $message ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Debug only.
		}
	}

	/**
	 * Store currency.
	 *
	 * @return string
	 */
	public static function currency() {
		global $pmpro_currency;
		$c = ! empty( $pmpro_currency ) ? $pmpro_currency : get_option( 'pmpro_currency', 'USD' );
		return strtoupper( (string) $c );
	}

	// ---------------------------------------------------------------- starting a payment

	/**
	 * Create a HashNut order for a PMPro order (initial checkout or renewal invoice) and remember it.
	 *
	 * @param MemberOrder $order  PMPro order (saved, with id).
	 * @param string      $return Where HashNut sends the member back.
	 * @param string      $cancel "Back" link on the HashNut page.
	 * @return array|WP_Error
	 */
	public static function start( $order, $return, $cancel ) {
		$mode = self::mode( $order->gateway_environment );
		$api  = self::api( $mode );
		if ( ! $api ) {
			return new WP_Error( 'hashnut_not_configured', __( 'Crypto payments aren’t set up yet.', 'hashnut-crypto-for-pmpro' ) );
		}
		$ids = (array) get_pmpro_membership_order_meta( $order->id, '_hashnut_orders', true );
		// A previous HashNut order for this invoice that hasn't received money: cancel it so only one can be paid.
		$prev = (string) get_pmpro_membership_order_meta( $order->id, '_hashnut_order_id', true );
		if ( '' !== $prev ) {
			$old = $api->get_order( $prev );
			if ( ! is_wp_error( $old ) && isset( $old['status'] ) && 'open' === $old['status'] && (float) ( isset( $old['amount_received'] ) ? $old['amount_received'] : 0 ) <= 0 ) {
				$api->cancel_order( $prev );
			}
		}
		$attempt = count( $ids ) + 1;
		$res     = HashNut_WPC1_Core::start(
			$api,
			array(
				'amount'            => (float) $order->total,
				'currency'          => self::currency(),
				'api_base'          => self::api_base(),
				'ref'               => 'pmpro:' . $order->id,
				/* translators: %s: order code. */
				'description'       => sprintf( __( 'Membership order %s', 'hashnut-crypto-for-pmpro' ), $order->code ),
				'merchant_order_id' => 'pmpro-' . $order->code,
				'redirect_url'      => $return,
				'cancel_url'        => $cancel,
				'idem'              => sprintf( 'hnpmpro-%s-%d-%d-%d', HashNut_WPC1_Core::site_tag(), $order->id, $attempt, (int) round( (float) $order->total * 100 ) ),
				'metadata'          => array(
					'pmpro_order'   => (string) $order->code,
					'pmpro_level'   => (string) $order->membership_id,
					'pmpro_renewal' => 'pending' === $order->status ? '1' : '0',
				),
			)
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$ids[ $res['id'] ] = number_format( $res['usd'], 2, '.', '' );
		update_pmpro_membership_order_meta( $order->id, '_hashnut_orders', $ids );
		update_pmpro_membership_order_meta( $order->id, '_hashnut_order_id', $res['id'] );
		update_pmpro_membership_order_meta( $order->id, '_hashnut_mode', $mode );
		$order->add_order_note(
			sprintf(
				/* translators: 1: HashNut order id, 2: amount in USD, 3: rate, 4: environment. */
				__( 'HashNut payment started (%4$s): order %1$s for %2$s (1 USD = %3$s).', 'hashnut-crypto-for-pmpro' ),
				$res['id'],
				HashNut_WPC1_Core::money( $res['usd'] ),
				number_format( $res['rate'], 2 ) . ' ' . self::currency(),
				'production' === $mode ? 'Production' : 'Sandbox'
			)
		);
		$order->saveOrder();
		return $res;
	}

	/**
	 * Requests on the site: the member's return from HashNut, and renewal payment links.
	 */
	public static function on_request() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- The order code is the capability (random, emailed to the member); nothing changes without HashNut's answer.
		if ( isset( $_GET['hnpmpro_return'] ) ) {
			$order = self::order_by_code( sanitize_text_field( wp_unslash( $_GET['hnpmpro_return'] ) ) );
			if ( $order && in_array( $order->status, array( 'token', 'pending' ), true ) ) {
				self::sync( $order->id );
			}
			return;
		}
		if ( isset( $_GET['hnpmpro_pay'] ) ) {
			$order = self::order_by_code( sanitize_text_field( wp_unslash( $_GET['hnpmpro_pay'] ) ) );
			// phpcs:enable WordPress.Security.NonceVerification.Recommended
			if ( ! $order || 'pending' !== $order->status ) {
				wp_safe_redirect( pmpro_url( 'account' ) );
				exit;
			}
			$back = add_query_arg( 'hnpmpro_return', $order->code, pmpro_url( 'account' ) );
			$res  = self::start( $order, $back, pmpro_url( 'account' ) );
			if ( is_wp_error( $res ) ) {
				wp_die( esc_html__( 'We couldn’t start the crypto payment. Please try again in a minute.', 'hashnut-crypto-for-pmpro' ), esc_html__( 'Payment', 'hashnut-crypto-for-pmpro' ), array( 'response' => 503 ) );
			}
			wp_redirect( $res['url'] ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- The HashNut payment page is offsite by design.
			exit;
		}
	}

	/**
	 * Order by code (only HashNut orders).
	 *
	 * @param string $code Order code.
	 * @return MemberOrder|null
	 */
	public static function order_by_code( $code ) {
		if ( '' === $code ) {
			return null;
		}
		$order = new MemberOrder();
		$order->getMemberOrderByCode( $code );
		return ( ! empty( $order->id ) && self::ID === $order->gateway ) ? $order : null;
	}

	/**
	 * Read the current HashNut order of a PMPro order and apply it.
	 *
	 * @param int $order_id PMPro order id.
	 * @return string
	 */
	public static function sync( $order_id ) {
		$hid  = (string) get_pmpro_membership_order_meta( $order_id, '_hashnut_order_id', true );
		$mode = (string) get_pmpro_membership_order_meta( $order_id, '_hashnut_mode', true );
		$api  = '' !== $hid ? self::api( '' !== $mode ? $mode : self::mode() ) : null;
		if ( ! $api || get_transient( 'hnpmpro_sync_' . $order_id ) ) {
			return 'skipped';
		}
		set_transient( 'hnpmpro_sync_' . $order_id, 1, 10 );
		$obj = $api->get_order( $hid );
		if ( is_wp_error( $obj ) ) {
			return 'error';
		}
		$res = HashNut_WPC1_Core::locked(
			'pmpro_' . $order_id,
			static function () use ( $order_id, $obj ) {
				return self::apply( $order_id, $obj, 'return' );
			},
			3
		);
		return is_wp_error( $res ) ? 'busy' : $res;
	}

	// ---------------------------------------------------------------- webhook

	/**
	 * REST route.
	 */
	public static function routes() {
		register_rest_route(
			'hashnut-pmpro/v1',
			'/webhook',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'webhook' ),
				'permission_callback' => '__return_true', // Authenticated by the HMAC signature.
			)
		);
	}

	/**
	 * Handle a delivery.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function webhook( $request ) {
		return HashNut_WPC1_Webhook::receive(
			$request,
			array(
				'sandbox'    => self::opt( 'sandbox_webhook_secret' ),
				'production' => self::opt( 'production_webhook_secret' ),
			),
			array( __CLASS__, 'on_event' ),
			array( __CLASS__, 'log' )
		);
	}

	/**
	 * An order.* event.
	 *
	 * @param array    $evt  type, id, object.
	 * @param string[] $envs Environments whose secret signed it.
	 * @return array [ status, result ]
	 */
	public static function on_event( array $evt, array $envs ) {
		$obj = $evt['object'];
		$ref = isset( $obj['metadata']['ref'] ) ? (string) $obj['metadata']['ref'] : '';
		if ( ! preg_match( '/^pmpro:(\d+)$/', $ref, $m ) ) {
			return array( 200, 'unknown order' );
		}
		$order_id = (int) $m[1];
		$mode     = (string) get_pmpro_membership_order_meta( $order_id, '_hashnut_mode', true );
		if ( '' === $mode ) {
			return array( 200, 'unknown order' );
		}
		if ( ! in_array( $mode, $envs, true ) ) {
			return array( 200, 'wrong environment' );
		}
		$res = HashNut_WPC1_Core::locked(
			'pmpro_' . $order_id,
			static function () use ( $order_id, $obj, $evt ) {
				return self::apply( $order_id, $obj, 'webhook:' . $evt['type'] );
			}
		);
		return is_wp_error( $res ) ? array( 503, 'busy' ) : array( 200, $res );
	}

	/**
	 * Apply a HashNut order object to a PMPro order (caller holds the lock).
	 *
	 * @param int    $order_id PMPro order id.
	 * @param array  $obj      HashNut order.
	 * @param string $source   For logs.
	 * @return string
	 */
	public static function apply( $order_id, array $obj, $source ) {
		$order = new MemberOrder( $order_id ); // Fresh read inside the lock.
		if ( empty( $order->id ) || self::ID !== $order->gateway ) {
			return 'unknown order';
		}
		$ids = (array) get_pmpro_membership_order_meta( $order_id, '_hashnut_orders', true );
		$hid = isset( $obj['id'] ) ? (string) $obj['id'] : '';
		if ( '' === $hid || ! isset( $ids[ $hid ] ) ) {
			return 'not a HashNut order of this invoice';
		}
		if ( 'success' === $order->status ) {
			return 'already paid';
		}
		$status = isset( $obj['status'] ) ? sanitize_key( $obj['status'] ) : '';
		$why    = HashNut_WPC1_Core::check_paid(
			$obj,
			array(
				'id'  => $hid,
				'usd' => (float) $ids[ $hid ],
				'ref' => 'pmpro:' . $order_id,
			)
		);
		if ( '' === $why ) {
			$tx                             = HashNut_WPC1_Core::tx_hashes( $obj );
			$order->payment_transaction_id = $tx ? $tx[0] : $hid;
			$order->add_order_note(
				sprintf(
					/* translators: 1: amount and asset, 2: network, 3: HashNut order id, 4: transaction hashes. */
					__( 'Paid with HashNut: %1$s on %2$s (order %3$s, transaction %4$s).', 'hashnut-crypto-for-pmpro' ),
					HashNut_WPC1_Core::money( isset( $obj['amount_received'] ) ? $obj['amount_received'] : 0, isset( $obj['asset'] ) ? strtoupper( sanitize_text_field( (string) $obj['asset'] ) ) : 'USD' ),
					isset( $obj['network'] ) ? sanitize_text_field( (string) $obj['network'] ) : '—',
					$hid,
					$tx ? implode( ', ', $tx ) : '—'
				)
			);
			if ( 'pending' === $order->status ) {
				self::pay_renewal( $order );
				return 'renewed';
			}
			$order->saveOrder();
			pmpro_pull_checkout_data_from_order( $order );
			self::$completing = true;
			add_filter( 'pmpro_checkout_end_date', array( __CLASS__, 'first_end_date' ), 99, 4 );
			try {
				$ok = pmpro_complete_async_checkout( $order );
			} finally {
				remove_filter( 'pmpro_checkout_end_date', array( __CLASS__, 'first_end_date' ), 99 );
				self::$completing = false;
			}
			update_user_meta( $order->user_id, 'hnpmpro_member', (int) $order->membership_id );
			self::log( sprintf( 'Order %d paid (%s) → checkout %s', $order_id, $source, $ok ? 'completed' : 'failed' ) );
			return $ok ? 'paid' : 'paid, but PMPro couldn’t change the level';
		}
		if ( 'paid' === $status ) {
			if ( ! get_pmpro_membership_order_meta( $order_id, '_hashnut_rejected', true ) ) {
				update_pmpro_membership_order_meta( $order_id, '_hashnut_rejected', $why );
				/* translators: %s: reason. */
				$order->add_order_note( sprintf( __( 'HashNut reported a payment that doesn’t match this order (%s). Nothing was changed — check HashNut.', 'hashnut-crypto-for-pmpro' ), $why ) );
				$order->saveOrder();
			}
			return 'rejected: ' . $why;
		}
		if ( HashNut_WPC1_Core::is_dead( $obj ) && 'token' === $order->status && (string) get_pmpro_membership_order_meta( $order_id, '_hashnut_order_id', true ) === $hid ) {
			$order->status = 'error';
			$order->add_order_note( __( 'The HashNut payment expired without a payment.', 'hashnut-crypto-for-pmpro' ) );
			$order->saveOrder();
			return 'expired';
		}
		return 'waiting (' . $status . ')';
	}

	/**
	 * A recurring level paid with crypto: the membership ends one billing cycle after checkout (renewal = invoice).
	 *
	 * @param string $enddate   End date from PMPro ("NULL" or a date).
	 * @param int    $user_id   User.
	 * @param object $level     Checkout level.
	 * @param string $startdate Start date.
	 * @return string
	 */
	public static function first_end_date( $enddate, $user_id, $level, $startdate ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		if ( self::$completing && ( empty( $enddate ) || 'NULL' === $enddate ) && ! empty( $level->billing_amount ) && ! empty( $level->cycle_number ) ) {
			return gmdate( 'Y-m-d 23:59:59', self::add_cycle( current_time( 'timestamp' ), (int) $level->cycle_number, (string) $level->cycle_period ) ); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp.Requested
		}
		return $enddate;
	}

	/**
	 * Timestamp + n periods.
	 *
	 * @param int    $ts     Timestamp.
	 * @param int    $number Number.
	 * @param string $period Day|Week|Month|Year.
	 * @return int
	 */
	public static function add_cycle( $ts, $number, $period ) {
		$period = in_array( $period, array( 'Day', 'Week', 'Month', 'Year' ), true ) ? $period : 'Month';
		return (int) strtotime( '+' . max( 1, $number ) . ' ' . $period, $ts );
	}

	// ---------------------------------------------------------------- renewals

	/**
	 * Renewal invoice paid: mark it and move the end date one cycle on (from the old end date, or now if it passed).
	 *
	 * @param MemberOrder $order Pending renewal order.
	 */
	public static function pay_renewal( $order ) {
		global $wpdb;
		$order->status = 'success';
		$order->saveOrder();
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT id, enddate, cycle_number, cycle_period FROM {$wpdb->pmpro_memberships_users} WHERE user_id = %d AND membership_id = %d AND status = 'active' ORDER BY id DESC LIMIT 1", $order->user_id, $order->membership_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$now = current_time( 'timestamp' ); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp.Requested
		if ( $row ) {
			$base = $row->enddate && '0000-00-00 00:00:00' !== $row->enddate ? max( $now, strtotime( $row->enddate ) ) : $now;
			$end  = gmdate( 'Y-m-d 23:59:59', self::add_cycle( $base, (int) $row->cycle_number, (string) $row->cycle_period ) );
			$wpdb->update( $wpdb->pmpro_memberships_users, array( 'enddate' => $end ), array( 'id' => $row->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		} else {
			// The membership already expired: give the level back for one cycle from now.
			$level = pmpro_getLevel( $order->membership_id );
			$end   = gmdate( 'Y-m-d 23:59:59', self::add_cycle( $now, $level ? (int) $level->cycle_number : 1, $level ? (string) $level->cycle_period : 'Month' ) );
			pmpro_changeMembershipLevel(
				array(
					'user_id'         => $order->user_id,
					'membership_id'   => $order->membership_id,
					'initial_payment' => $order->total,
					'billing_amount'  => $level ? $level->billing_amount : 0,
					'cycle_number'    => $level ? $level->cycle_number : 0,
					'cycle_period'    => $level ? $level->cycle_period : '',
					'startdate'       => current_time( 'mysql' ),
					'enddate'         => $end,
				),
				$order->user_id
			);
		}
		delete_user_meta( $order->user_id, 'hnpmpro_open_invoice' );
		/* translators: %s: new end date. */
		$order->add_order_note( sprintf( __( 'Renewal paid; membership now runs until %s.', 'hashnut-crypto-for-pmpro' ), $end ) );
		$order->saveOrder();
	}

	/**
	 * Daily: invoices for memberships paid with HashNut that end within 7 days.
	 *
	 * @return int Invoices created.
	 */
	public static function renewals() {
		global $wpdb;
		$now  = current_time( 'mysql' );
		$soon = gmdate( 'Y-m-d H:i:s', strtotime( '+7 days', current_time( 'timestamp' ) ) ); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp.Requested
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT user_id, membership_id, enddate, billing_amount FROM {$wpdb->pmpro_memberships_users} WHERE status = 'active' AND billing_amount > 0 AND cycle_number > 0 AND enddate IS NOT NULL AND enddate > %s AND enddate <= %s", $now, $soon ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$made = 0;
		foreach ( (array) $rows as $r ) {
			if ( (int) get_user_meta( $r->user_id, 'hnpmpro_member', true ) !== (int) $r->membership_id ) {
				continue; // Not paid with HashNut.
			}
			$open = (int) get_user_meta( $r->user_id, 'hnpmpro_open_invoice', true );
			if ( $open ) {
				$o = new MemberOrder( $open );
				if ( ! empty( $o->id ) && 'pending' === $o->status ) {
					continue; // Already invoiced.
				}
			}
			$order                      = new MemberOrder();
			$order->user_id             = (int) $r->user_id;
			$order->membership_id       = (int) $r->membership_id;
			$order->subtotal            = pmpro_round_price( $r->billing_amount );
			$order->tax                 = 0;
			$order->total               = pmpro_round_price( $r->billing_amount );
			$order->gateway             = self::ID;
			$order->gateway_environment = get_option( 'pmpro_gateway_environment' );
			$order->payment_type        = 'HashNut';
			$order->status              = 'pending';
			$order->code                = $order->getRandomCode();
			$order->notes               = __( 'Renewal invoice (crypto can’t be charged automatically).', 'hashnut-crypto-for-pmpro' );
			$order->saveOrder();
			update_pmpro_membership_order_meta( $order->id, '_hashnut_mode', self::mode( $order->gateway_environment ) );
			update_user_meta( $order->user_id, 'hnpmpro_open_invoice', $order->id );
			self::mail_invoice( $order, $r->enddate );
			++$made;
		}
		return $made;
	}

	/**
	 * Payment link for a renewal invoice.
	 *
	 * @param MemberOrder $order Order.
	 * @return string
	 */
	public static function pay_link( $order ) {
		return add_query_arg( 'hnpmpro_pay', $order->code, home_url( '/' ) );
	}

	/**
	 * Email the member the renewal invoice.
	 *
	 * @param MemberOrder $order   Pending order.
	 * @param string      $enddate Current end date.
	 */
	public static function mail_invoice( $order, $enddate ) {
		$user = get_userdata( $order->user_id );
		if ( ! $user ) {
			return;
		}
		$level = pmpro_getLevel( $order->membership_id );
		/* translators: %s: site name. */
		$subject = sprintf( __( 'Your %s membership renewal', 'hashnut-crypto-for-pmpro' ), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) );
		$body    = sprintf(
			/* translators: 1: level name, 2: end date, 3: amount, 4: link. */
			__( "Your membership (%1\$s) ends on %2\$s.\n\nTo renew, pay %3\$s in USDT or USDC here:\n%4\$s\n\nThe link opens a payment page from HashNut. If you don't renew, the membership ends on that date.", 'hashnut-crypto-for-pmpro' ),
			$level ? $level->name : '#' . $order->membership_id,
			self::english_date( $enddate ),
			pmpro_formatPrice( $order->total ),
			self::pay_link( $order )
		);
		wp_mail( $user->user_email, $subject, $body );
	}

	/**
	 * "Dec 14, 2026" for a PMPro date (site time, MySQL format). Always English, like the rest of the plugin's
	 * text: mysql2date() / date_i18n() would use the site language (a Chinese site wrote "2026年12月14日").
	 *
	 * @param string $mysql Date, e.g. "2026-12-14 23:59:59".
	 * @return string
	 */
	public static function english_date( $mysql ) {
		$d = date_create_immutable( (string) $mysql, new DateTimeZone( 'UTC' ) );
		return $d ? $d->format( 'M j, Y' ) : (string) $mysql;
	}

	/**
	 * Account page: a "Pay renewal" link while an invoice is open.
	 */
	public static function account_link() {
		$open = (int) get_user_meta( get_current_user_id(), 'hnpmpro_open_invoice', true );
		if ( ! $open ) {
			return;
		}
		$o = new MemberOrder( $open );
		if ( empty( $o->id ) || 'pending' !== $o->status ) {
			return;
		}
		echo '<li class="hnpmpro-renew"><a href="' . esc_url( self::pay_link( $o ) ) . '">' . esc_html(
			sprintf(
				/* translators: %s: amount. */
				__( 'Pay your renewal (%s) with crypto', 'hashnut-crypto-for-pmpro' ),
				wp_strip_all_tags( pmpro_formatPrice( $o->total ) )
			)
		) . '</a></li>';
	}
}
