<?php
/**
 * Tells Quissly that a store installed the plugin, turned it off or deleted it.
 *
 * @package Quissly_For_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The first activation on a store is told to Quissly (POST /v2beta/integrations/lifecycle), which
 * posts it in its team's Slack. It carries the store's address, name and contact email, the email
 * of the admin who activated the plugin, and versions. It is sent before the store is connected,
 * so with Quissly's integrations token, which is not a secret, and no store key.
 *
 * Sent at the end of the activating request; when Quissly does not take it, tried again an hour
 * later at the end of an admin page. Updates and re-activations send nothing: the activation hook
 * marks a store only when no version was ever recorded on it (quissly_installed_version).
 *
 * Turning the plugin off and deleting it are told the same way, once, with no second try. WordPress
 * does not run the deactivation hook when it updates a plugin.
 *
 * The same address takes a request to pay a plan by invoice (invoice(), from Setup's plan step).
 *
 * due(), after(), days() and body() are pure (unit-tested).
 */
final class Quissly_Install_Notice {

	const URL = 'https://api.quissly.com/v2beta/integrations/lifecycle';
	/** Not a secret: Quissly gives the same one to every plugin, for these reports only. */
	const TOKEN = '3wej2Q6Rfb3c79GvneDPhj1FDhB9oz_dxgNWqpehCE4';
	const INSTALLED  = 'installed';
	const TURNED_OFF = 'turned_off';
	const REMOVED    = 'removed';
	const INVOICE    = 'invoice_requested';
	/** {pending, tried_at, admin_email, installed_at} */
	const OPTION = 'quissly_install_notice';
	const RETRY  = HOUR_IN_SECONDS;
	/** An invoice request Quissly has not taken yet: {plan, price, admin_email, tried_at} */
	const OPTION_INVOICE = 'quissly_invoice_notice';

	/** @var bool Whether this request deletes the plugin. */
	private static $removed = false;

	/**
	 * Try again on admin pages while the notice is not delivered.
	 */
	public static function register() {
		add_action( 'admin_init', array( __CLASS__, 'retry' ) );
	}

	/**
	 * First activation: remember who did it, and send at the end of this request.
	 */
	public static function mark() {
		update_option(
			self::OPTION,
			array(
				'pending'      => true,
				'tried_at'     => 0,
				'admin_email'  => self::admin_email(),
				'installed_at' => time(),
			),
			false
		);
		add_action( 'shutdown', array( __CLASS__, 'send' ) );
	}

	/**
	 * `admin_init`: a notice still to be delivered is sent after the page.
	 */
	public static function retry() {
		if ( self::due( (array) get_option( self::OPTION, array() ), time() ) ) {
			add_action( 'shutdown', array( __CLASS__, 'send' ) );
		}
		$invoice = (array) get_option( self::OPTION_INVOICE, array() );
		if ( isset( $invoice['plan'] ) && self::due( array( 'pending' => true ) + $invoice, time() ) ) {
			add_action(
				'shutdown',
				static function () use ( $invoice ) {
					self::send_invoice( $invoice );
				}
			);
		}
	}

	/**
	 * Send it when due. A few seconds at most; never throws.
	 */
	public static function send() {
		try {
			$state = (array) get_option( self::OPTION, array() );
			if ( ! self::due( $state, time() ) ) {
				return;
			}
			// Before the call, so two admin pages at once send one notice.
			$state['tried_at'] = time();
			update_option( self::OPTION, $state, false );
			$status = self::post( self::body( self::facts( (string) ( $state['admin_email'] ?? '' ) ) ) );
			update_option( self::OPTION, self::after( $state, $status ), false );
		} catch ( Throwable $e ) {
			return; // Never in the merchant's way.
		}
	}

	/**
	 * The deactivation hook: told at the end of the request, if the plugin is still off then.
	 */
	public static function turned_off() {
		$body = self::goodbye( self::TURNED_OFF );
		add_action(
			'shutdown',
			static function () use ( $body ) {
				// WP-CLI can turn off and delete in one run: the removal says it all.
				if ( ! self::$removed && ! is_plugin_active( plugin_basename( QUISSLY_PLUGIN_FILE ) ) ) {
					self::post( $body );
				}
			}
		);
	}

	/**
	 * What to say when the plugin goes. Read before its data is deleted.
	 *
	 * @param string $event TURNED_OFF or REMOVED.
	 * @return array
	 */
	public static function goodbye( $event ) {
		self::$removed = self::REMOVED === $event;

		return self::body( self::facts( self::admin_email() ), $event, self::days( (array) get_option( self::OPTION, array() ), time() ) );
	}

	/**
	 * The merchant asks to pay a plan by invoice: Quissly's team sends it and switches the plan on
	 * by hand, so they are told now, and again an hour later when this did not reach them.
	 *
	 * @param string $plan  The plan, e.g. "QSearch Growth".
	 * @param string $price Its price in words, e.g. "$89 / month".
	 */
	public static function invoice( $plan, $price ) {
		self::send_invoice( array( 'plan' => (string) $plan, 'price' => (string) $price, 'admin_email' => self::admin_email() ) );
	}

	/**
	 * Send an invoice request; kept while Quissly has not taken it.
	 *
	 * @param array $request {plan, price, admin_email, tried_at}
	 */
	private static function send_invoice( array $request ) {
		$request['tried_at'] = time();
		update_option( self::OPTION_INVOICE, $request, false );
		$body   = self::body( self::facts( (string) $request['admin_email'] ), self::INVOICE ) + array(
			'plan'  => mb_substr( (string) $request['plan'], 0, 255 ),
			'price' => mb_substr( (string) $request['price'], 0, 100 ),
		);
		$status = self::post( $body );
		if ( ( $status >= 200 && $status < 300 ) || 422 === $status ) {
			delete_option( self::OPTION_INVOICE );
		}
	}

	/**
	 * One call to Quissly, a few seconds at most.
	 *
	 * @param array $body The request's body.
	 * @return int The answer's HTTP status, 0 for none.
	 */
	public static function post( array $body ) {
		$answer = wp_remote_post(
			self::URL,
			array(
				'timeout' => 5,
				'headers' => array(
					'Content-Type'         => 'application/json',
					'X-Platform'           => 'woocommerce',
					'X-Integrations-Token' => self::TOKEN,
				),
				'body'    => (string) wp_json_encode( $body ),
			)
		);

		return is_wp_error( $answer ) ? 0 : (int) wp_remote_retrieve_response_code( $answer );
	}

	/**
	 * The signed-in admin's email, '' from the command line.
	 *
	 * @return string
	 */
	private static function admin_email() {
		$user = wp_get_current_user();

		return $user instanceof WP_User ? (string) $user->user_email : '';
	}

	/**
	 * Whole days since the installation, null when it was before that was recorded. PURE.
	 *
	 * @param array $state The stored record.
	 * @param int   $now   Now.
	 * @return int|null
	 */
	public static function days( array $state, $now ) {
		$at = (int) ( $state['installed_at'] ?? 0 );

		return $at > 0 ? max( 0, intdiv( (int) $now - $at, DAY_IN_SECONDS ) ) : null;
	}

	/**
	 * Whether the notice is to be sent now. PURE.
	 *
	 * @param array $state The stored record.
	 * @param int   $now   Now.
	 * @return bool
	 */
	public static function due( array $state, $now ) {
		return ! empty( $state['pending'] ) && (int) $now - (int) ( $state['tried_at'] ?? 0 ) >= self::RETRY;
	}

	/**
	 * The record after a try: done when Quissly took it, or said it never will (422). PURE.
	 *
	 * @param array $state  The stored record.
	 * @param int   $status The answer's HTTP status, 0 for none.
	 * @return array
	 */
	public static function after( array $state, $status ) {
		if ( ( $status >= 200 && $status < 300 ) || 422 === $status ) {
			return array( // The admin's email is not kept.
				'pending'      => false,
				'installed_at' => (int) ( $state['installed_at'] ?? 0 ),
			);
		}

		return $state;
	}

	/**
	 * The request's body: every fact as a string within Quissly's limits. PURE.
	 *
	 * @param array    $facts Name => value.
	 * @param string   $event INSTALLED, TURNED_OFF, REMOVED or INVOICE.
	 * @param int|null $days  Days since the installation, when known.
	 * @return array
	 */
	public static function body( array $facts, $event = self::INSTALLED, $days = null ) {
		$limits = array(
			'shop'             => 255,
			'store_name'       => 255,
			'email'            => 255,
			'admin_email'      => 255,
			'version'          => 50,
			'platform_version' => 100,
			'php_version'      => 50,
			'country'          => 100,
			'language'         => 50,
		);
		$body   = array(
			'platform'       => 'woocommerce',
			'event'          => $event,
			'installed_days' => $days,
		);
		foreach ( $limits as $name => $limit ) {
			$body[ $name ] = mb_substr( (string) ( $facts[ $name ] ?? '' ), 0, $limit );
		}

		return $body;
	}

	/**
	 * What the store says about itself.
	 *
	 * @param string $admin_email Who did it.
	 * @return array
	 */
	private static function facts( $admin_email ) {
		return array(
			'shop'             => strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ),
			'store_name'       => wp_specialchars_decode( (string) get_option( 'blogname' ), ENT_QUOTES ),
			'email'            => (string) get_option( 'admin_email' ),
			'admin_email'      => $admin_email,
			'version'          => QUISSLY_VERSION,
			'platform_version' => (string) get_option( 'woocommerce_version', '' ),
			'php_version'      => PHP_VERSION,
			'country'          => (string) strtok( (string) get_option( 'woocommerce_default_country', '' ), ':' ),
			'language'         => (string) get_locale(),
		);
	}
}
