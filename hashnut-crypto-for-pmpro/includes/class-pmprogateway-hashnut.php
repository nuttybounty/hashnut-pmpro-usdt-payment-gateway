<?php
/**
 * PMPro gateway class (PMPro loads "PMProGateway_" . gateway id).
 *
 * @package HashNut_Crypto_For_PMPro
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.PropertyNotSnakeCase, Squiz.Commenting.FunctionComment.Missing -- Follows PMPro's gateway class conventions.

/**
 * Gateway.
 */
class PMProGateway_hashnut extends PMProGateway { // phpcs:ignore Generic.Classes.OpeningBraceSameLine.ContentAfterBrace, PEAR.NamingConventions.ValidClassName.Invalid

	/**
	 * Constructor.
	 *
	 * @param string|null $gateway Gateway id.
	 */
	public function __construct( $gateway = null ) {
		$this->gateway = $gateway;
		return $this->gateway;
	}

	/**
	 * Hooks.
	 */
	public static function init() {
		add_filter( 'pmpro_gateways', array( __CLASS__, 'pmpro_gateways' ) );
		if ( 'hashnut' === pmpro_getGateway() ) {
			add_filter( 'pmpro_include_billing_address_fields', '__return_false' );
			add_filter( 'pmpro_include_payment_information_fields', '__return_false' );
			add_filter( 'pmpro_required_billing_fields', array( __CLASS__, 'required_billing_fields' ) );
			add_filter( 'pmpro_checkout_before_change_membership_level', array( __CLASS__, 'send_to_hashnut' ), 10, 2 );
		}
	}

	/**
	 * Add to the gateway list.
	 *
	 * @param array $gateways Gateways.
	 * @return array
	 */
	public static function pmpro_gateways( $gateways ) {
		$gateways['hashnut'] = __( 'HashNut (USDT / USDC)', 'hashnut-crypto-for-pmpro' );
		return $gateways;
	}

	/**
	 * No card or billing fields at checkout.
	 *
	 * @param array $fields Required fields.
	 * @return array
	 */
	public static function required_billing_fields( $fields ) {
		foreach ( array( 'bfirstname', 'blastname', 'baddress1', 'bcity', 'bstate', 'bzipcode', 'bphone', 'bemail', 'bcountry', 'CardType', 'AccountNumber', 'ExpirationMonth', 'ExpirationYear', 'CVV' ) as $f ) {
			unset( $fields[ $f ] );
		}
		return $fields;
	}

	/**
	 * Settings fields (Memberships → Settings → Payment gateway → HashNut → Edit).
	 */
	public static function show_settings_fields() {
		$rows = array(
			'sandbox_key'               => array( __( 'Sandbox secret key', 'hashnut-crypto-for-pmpro' ), __( 'HashNut → Developers → API keys (Sandbox).', 'hashnut-crypto-for-pmpro' ), 'password' ),
			'sandbox_webhook_secret'    => array( __( 'Sandbox webhook signing secret', 'hashnut-crypto-for-pmpro' ), __( 'HashNut → Developers → Webhooks (Sandbox) → Signing secret.', 'hashnut-crypto-for-pmpro' ), 'password' ),
			'production_key'            => array( __( 'Production secret key', 'hashnut-crypto-for-pmpro' ), __( 'HashNut → Developers → API keys (Production).', 'hashnut-crypto-for-pmpro' ), 'password' ),
			'production_webhook_secret' => array( __( 'Production webhook signing secret', 'hashnut-crypto-for-pmpro' ), __( 'HashNut → Developers → Webhooks (Production) → Signing secret.', 'hashnut-crypto-for-pmpro' ), 'password' ),
			'api_base'                  => array( __( 'API address', 'hashnut-crypto-for-pmpro' ), __( 'Leave as is unless HashNut support asks you to change it.', 'hashnut-crypto-for-pmpro' ), 'text' ),
		);
		?>
		<div id="pmpro_hashnut" class="pmpro_section" data-visibility="shown" data-activated="true">
			<div class="pmpro_section_inside">
				<p>
					<?php
					printf(
						/* translators: %s: webhook URL. */
						esc_html__( 'Members pay in USDT or USDC on the HashNut payment page; the money goes to your own wallet. In HashNut → Developers → Webhooks, set the endpoint to %s. The Sandbox environment above uses your HashNut Sandbox keys. Recurring levels renew by invoice: 7 days before the end date the member gets an email with a payment link.', 'hashnut-crypto-for-pmpro' ),
						'<code>' . esc_html( HNPMPro_Plugin::webhook_url() ) . '</code>'
					);
					?>
				</p>
				<table class="form-table">
					<tbody>
					<?php foreach ( $rows as $key => $row ) : ?>
						<tr>
							<th scope="row"><label for="hashnut_<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $row[0] ); ?></label></th>
							<td>
								<input type="<?php echo esc_attr( $row[2] ); ?>" id="hashnut_<?php echo esc_attr( $key ); ?>" name="hashnut_<?php echo esc_attr( $key ); ?>" value="<?php echo esc_attr( 'api_base' === $key ? HNPMPro_Plugin::api_base() : get_option( 'pmpro_hashnut_' . $key, '' ) ); ?>" class="regular-text code" autocomplete="off" />
								<p class="description"><?php echo esc_html( $row[1] ); ?></p>
							</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			</div>
		</div>
		<?php
	}

	/**
	 * Save the settings (PMPro checks the nonce before calling this).
	 */
	public static function save_settings_fields() {
		foreach ( array( 'sandbox_key', 'sandbox_webhook_secret', 'production_key', 'production_webhook_secret', 'api_base' ) as $key ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Nonce verified in PMPro's adminpages/paymentsettings.php.
			if ( isset( $_REQUEST[ 'hashnut_' . $key ] ) ) {
				update_option( 'pmpro_hashnut_' . $key, sanitize_text_field( wp_unslash( $_REQUEST[ 'hashnut_' . $key ] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			}
		}
		$api = HNPMPro_Plugin::api( HNPMPro_Plugin::mode() );
		if ( $api ) {
			$api->ping();
		}
	}

	/**
	 * Checkout: record the order as waiting for payment ("token"); the member is sent to HashNut next.
	 *
	 * @param MemberOrder $order Order.
	 * @return bool
	 */
	public function process( &$order ) {
		if ( ! HashNut_WPC1_Rates::is_supported( HNPMPro_Plugin::currency() ) ) {
			$order->error      = __( 'Crypto payments aren’t available in this currency.', 'hashnut-crypto-for-pmpro' );
			$order->error_type = 'pmpro_error';
			return false;
		}
		if ( ! HNPMPro_Plugin::api( HNPMPro_Plugin::mode() ) ) {
			$order->error      = __( 'Crypto payments aren’t set up yet.', 'hashnut-crypto-for-pmpro' );
			$order->error_type = 'pmpro_error';
			return false;
		}
		if ( empty( $order->code ) ) {
			$order->code = $order->getRandomCode();
		}
		$order->payment_type = 'HashNut';
		$order->cardtype     = '';
		$order->status       = 'token';
		$order->saveOrder();
		return true;
	}

	/**
	 * Instead of changing the level now, send the member to HashNut (the level changes when the payment is confirmed).
	 *
	 * @param int         $user_id User.
	 * @param MemberOrder $order   Order.
	 */
	public static function send_to_hashnut( $user_id, $order ) {
		if ( empty( $order ) || 'hashnut' !== $order->gateway || HNPMPro_Plugin::$completing || 'token' !== $order->status ) {
			return;
		}
		$order->user_id = $user_id;
		$order->saveOrder();
		pmpro_save_checkout_data_to_order( $order );
		$back   = add_query_arg(
			array(
				'pmpro_level'    => $order->membership_id,
				'hnpmpro_return' => $order->code,
			),
			pmpro_url( 'confirmation' )
		);
		$cancel = pmpro_url( 'checkout', '?pmpro_level=' . $order->membership_id );
		$res    = HNPMPro_Plugin::start( $order, $back, $cancel );
		if ( is_wp_error( $res ) ) {
			$order->status = 'error';
			/* translators: %s: error from HashNut. */
			$order->add_order_note( sprintf( __( 'HashNut couldn’t start the payment: %s', 'hashnut-crypto-for-pmpro' ), $res->get_error_message() ) );
			$order->saveOrder();
			wp_die( esc_html__( 'We couldn’t start the crypto payment. Please go back and try again, or choose another payment method.', 'hashnut-crypto-for-pmpro' ), esc_html__( 'Payment', 'hashnut-crypto-for-pmpro' ), array( 'response' => 503 ) );
		}
		wp_redirect( $res['url'] ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- The HashNut payment page is offsite by design.
		exit;
	}
}
