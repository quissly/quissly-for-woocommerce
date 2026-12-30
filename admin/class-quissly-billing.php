<?php
/**
 * Quissly Billing: the store's plans, this month's usage and its invoices.
 *
 * @package Quissly_For_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Everything Quissly's store billing API offers a store after Setup,
 * laid out as the Shopify app's Settings billing column: a current-plan card per product
 * (search, chat) with its status, banners and the plan picker, then Usage and Extra requests;
 * invoices and the card on file on the right. A product with no plan offers the plans to
 * start one. The same page as quissly-for-magento's and quissly-for-cs-cart's (the stylesheet
 * and script in assets/ are shared copies); the plan figures come from Quissly Setup (this
 * class extends it).
 *
 * Every action posts to one AJAX endpoint (op= plus the subscription or invoice id). Previews
 * come back already in words, and anything that charges is confirmed first. Quissly checks the
 * id belongs to this store (another store's answers 404).
 */
class Quissly_Billing extends Quissly_Setup {

	/** The products a store can buy, in the order they are shown. */
	const FAMILIES = array( 'qsearch', 'qchat' );

	const NONCE = 'quissly_billing';

	/** One message for the reload after an action (user meta key prefix). */
	const FLASH = 'quissly_billing_flash';

	/** Refund refusals a person can still look at (POST /refund-claim); others need no claim. */
	const CLAIMABLE = array( 'used', 'too_old', 'carried_extras', 'unpaid', 'ended', 'review' );

	/** A refund claim's length, as Quissly accepts it. */
	const CLAIM_MIN = 10;
	const CLAIM_MAX = 4000;

	/** Automatic top-up's maximum a month: one block at least, 50 at most (Quissly refuses outside). */
	const TOPUP_MAX_BLOCKS = 50;

	/** Keepz buys top-ups in blocks of 1,000 requests, 250 at most a month. */
	const KEEPZ_BLOCK      = 1000;
	const KEEPZ_MAX_BLOCKS = 250;

	/** The maximum suggested when it is first switched on, in blocks. */
	const TOPUP_DEFAULT_BLOCKS = 3;

	/** The policies the billing screen links to. */
	const LINKS = array(
		'refund'  => 'https://quissly.com/legal/refund-policy',
		'terms'   => 'https://quissly.com/legal/terms',
		'privacy' => 'https://quissly.com/legal/privacy-policy',
	);

	/** @var Quissly_Store_Billing */
	private $billing;

	/**
	 * @param Quissly_Store_Billing|null $billing Billing client (tests pass a stand-in).
	 */
	public function __construct( $billing = null ) {
		$this->billing = $billing ? $billing : new Quissly_Store_Billing();
	}

	/**
	 * Wire the AJAX endpoint.
	 */
	public function register() {
		add_action( 'wp_ajax_quissly_billing_manage', array( $this, 'ajax_manage' ) );
	}

	/**
	 * Enqueue the shared stylesheet and script.
	 */
	public static function enqueue() {
		wp_enqueue_style( 'quissly-billing', QUISSLY_PLUGIN_URL . 'assets/css/quissly-billing.css', array(), QUISSLY_VERSION );
		wp_enqueue_script( 'quissly-billing', QUISSLY_PLUGIN_URL . 'assets/js/quissly-billing.js', array(), QUISSLY_VERSION, true );
	}

	// ---------------------------------------------------------------------------------
	// Actions.
	// ---------------------------------------------------------------------------------

	/**
	 * Run one billing action (admin-ajax.php?action=quissly_billing_manage).
	 */
	public function ajax_manage() {
		if ( ! current_user_can( Quissly_Admin::CAP ) ) {
			wp_send_json( array( 'ok' => false, 'message' => __( 'You do not have permission to do this.', 'quissly-for-woocommerce' ) ), 403 );
		}
		check_ajax_referer( self::NONCE );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked just above.
		$op      = isset( $_POST['op'] ) ? sanitize_key( wp_unslash( $_POST['op'] ) ) : '';
		$id      = isset( $_POST['id'] ) ? sanitize_text_field( wp_unslash( $_POST['id'] ) ) : '';
		$plan_id = isset( $_POST['plan_id'] ) ? sanitize_text_field( wp_unslash( $_POST['plan_id'] ) ) : '';
		$cycle   = isset( $_POST['billing_cycle'] ) ? sanitize_key( wp_unslash( $_POST['billing_cycle'] ) ) : '';
		$family  = isset( $_POST['family'] ) ? sanitize_key( wp_unslash( $_POST['family'] ) ) : '';
		$key     = isset( $_POST['idempotency_key'] ) ? sanitize_text_field( wp_unslash( $_POST['idempotency_key'] ) ) : '';
		$more    = array(
			'auto_topup_max_usd' => isset( $_POST['auto_topup_max_usd'] ) ? (float) wp_unslash( $_POST['auto_topup_max_usd'] ) : 0.0,
			'max_usd'            => isset( $_POST['max_usd'] ) ? (float) wp_unslash( $_POST['max_usd'] ) : 0.0,
			'reason'             => isset( $_POST['reason'] ) ? sanitize_textarea_field( wp_unslash( $_POST['reason'] ) ) : '',
			'pay'                => ! empty( $_POST['pay'] ),
			'invoices'           => isset( $_POST['invoices'] ) ? absint( $_POST['invoices'] ) : null,
		);
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		wp_send_json( $this->manage( $op, $id, $plan_id, $cycle, $family, $key, $more ) );
	}

	/**
	 * One billing action, as the answer the page reads.
	 *
	 * @param string $op      Operation.
	 * @param string $id      Subscription (or invoice) id.
	 * @param string $plan_id Plan id (checkout, change).
	 * @param string $cycle   monthly|annual (checkout).
	 * @param string $family  qsearch|qchat (check).
	 * @param string $key     Idempotency key (topup).
	 * @param array  $more    auto_topup_max_usd (checkout), max_usd (auto_topup), reason (refund_claim), pay (change, topup: paid on a page to open), invoices (check: how many there were before).
	 * @return array
	 */
	public function manage( $op, $id, $plan_id = '', $cycle = '', $family = '', $key = '', array $more = array() ) {
		switch ( $op ) {
			case 'checkout':
				$checkout = $this->billing->checkout( $plan_id, $cycle, max( 0.0, isset( $more['auto_topup_max_usd'] ) ? (float) $more['auto_topup_max_usd'] : 0.0 ) );
				if ( $checkout['ok'] && 'free_activated' === $checkout['kind'] ) {
					self::flash( __( 'The free plan is on.', 'quissly-for-woocommerce' ) );
					return array( 'ok' => true, 'done' => true );
				}
				return $checkout['ok']
					? array( 'ok' => true, 'pay_url' => $checkout['pay_url'] )
					: array( 'ok' => false, 'message' => $checkout['message'] );

			case 'check':
				$subscriptions = $this->billing->subscriptions();
				Quissly_Plan_Gate::remember( $subscriptions, time() );
				if ( isset( $more['invoices'] ) ) {
					// Extra requests paid on a page: their payment is the invoice that was not there before.
					$invoices = null !== $subscriptions ? $this->billing->invoices( 1 ) : null;
					$active   = isset( $invoices['total'] ) && (int) $invoices['total'] > (int) $more['invoices'];
					$message  = __( 'Payment received - your extra requests are added.', 'quissly-for-woocommerce' );
				} else {
					$live    = null !== $subscriptions ? $this->billing->live_plans( $subscriptions ) : array();
					$sub     = isset( $live[ $family ]['subscription'] ) ? $live[ $family ]['subscription'] : null;
					$active  = null !== $sub;
					$message = __( 'Payment received - your plan is on.', 'quissly-for-woocommerce' );
					if ( $active && '' !== $plan_id ) {
						// A plan change: done when the plan is the new one, or is set to become it.
						$later   = isset( $sub['pending_plan_id'] ) && $plan_id === (string) $sub['pending_plan_id'];
						$active  = $later || $plan_id === (string) $sub['plan_id'];
						$message = $this->change_done( array( 'kind' => $later ? 'scheduled' : 'upgraded', 'subscription' => $sub ) );
					}
				}
				if ( $active ) {
					self::flash( $message );
				}
				return array( 'ok' => true, 'active' => $active );

			case 'change_preview':
				$result = $this->billing->manage( $op, $id, array( 'plan_id' => $plan_id ) );
				return $result['ok']
					? array( 'ok' => true, 'summary' => $this->change_summary( $result['data'], ! empty( $more['pay'] ) ), 'confirm' => empty( $more['pay'] ) ? __( 'Change plan', 'quissly-for-woocommerce' ) : __( 'Continue to payment', 'quissly-for-woocommerce' ) )
					: array( 'ok' => false, 'message' => $result['message'] );

			case 'change':
				$result = $this->billing->manage( $op, $id, array( 'plan_id' => $plan_id ) + self::pay_links( $more ) );
				if ( $result['ok'] && isset( $result['data']['pay_url'] ) ) {
					return array( 'ok' => true, 'pay_url' => (string) $result['data']['pay_url'], 'check' => array( 'op' => 'check', 'family' => $family, 'plan_id' => $plan_id ) );
				}
				if ( $result['ok'] ) {
					self::flash( $this->change_done( $result['data'] ) );
				}
				return $this->done( $result );

			case 'topup_preview':
				$result = $this->billing->manage( $op, $id );
				$data   = $result['data'];
				return $result['ok']
					? array(
						'ok'      => true,
						'confirm' => empty( $more['pay'] ) ? __( 'Buy now', 'quissly-for-woocommerce' ) : __( 'Continue to payment', 'quissly-for-woocommerce' ),
						'summary' => sprintf(
							empty( $more['pay'] )
								/* translators: 1: number of requests, 2: price. */
								? __( '%1$s extra requests for %2$s, charged to your saved card now. They carry over to next month while the plan continues.', 'quissly-for-woocommerce' )
								/* translators: 1: number of requests, 2: price. */
								: __( '%1$s extra requests for %2$s, VAT included. You pay on the page that opens. They carry over to next month while the plan continues.', 'quissly-for-woocommerce' ),
							number_format_i18n( isset( $data['requests'] ) ? (int) $data['requests'] : 0 ),
							$this->amount( isset( $data['charge_now'] ) ? $data['charge_now'] : 0, isset( $data['currency'] ) ? (string) $data['currency'] : 'USD' )
						),
					)
					: array( 'ok' => false, 'message' => $result['message'] );

			case 'topup':
				$before = null;
				if ( ! empty( $more['pay'] ) ) {
					// Counted before paying, so the page can tell when this payment is in.
					$invoices = $this->billing->invoices( 1 );
					if ( ! isset( $invoices['total'] ) ) {
						return array( 'ok' => false, 'message' => $this->billing->message( 0, '' ) );
					}
					$before = (int) $invoices['total'];
				}
				$result = $this->billing->manage( $op, $id, array( 'idempotency_key' => $key ) + self::pay_links( $more ) );
				if ( $result['ok'] && isset( $result['data']['pay_url'] ) ) {
					return array( 'ok' => true, 'pay_url' => (string) $result['data']['pay_url'], 'check' => array( 'op' => 'check', 'invoices' => $before ) );
				}
				if ( $result['ok'] ) {
					self::flash(
						isset( $result['data']['kind'] ) && 'processing' === $result['data']['kind']
							? __( 'Payment is being confirmed; the extra requests are added as soon as it lands.', 'quissly-for-woocommerce' )
							/* translators: %s: number of requests. */
							: sprintf( __( '%s extra requests added.', 'quissly-for-woocommerce' ), number_format_i18n( isset( $result['data']['requests'] ) ? (int) $result['data']['requests'] : 0 ) )
					);
				}
				return $this->done( $result );

			case 'cancel':
			case 'resume':
			case 'abort':
				$result = $this->billing->manage( $op, $id );
				if ( $result['ok'] ) {
					$done = array(
						'cancel' => __( 'Your plan is cancelled and ends at the end of the paid period.', 'quissly-for-woocommerce' ),
						'resume' => __( 'Your plan continues.', 'quissly-for-woocommerce' ),
						'abort'  => __( 'The scheduled change is undone.', 'quissly-for-woocommerce' ),
					);
					self::flash( $done[ $op ] );
				}
				return $this->done( $result );

			case 'pay_unpaid':
			case 'restart':
				// paid | declined | processing | cancelled, or PAID | FAILED | PROCESSING.
				$result = $this->billing->manage( $op, $id );
				$status = strtolower( isset( $result['data']['status'] ) ? (string) $result['data']['status'] : '' );
				if ( $result['ok'] && in_array( $status, array( 'declined', 'failed' ), true ) ) {
					return array( 'ok' => false, 'message' => __( 'The card was declined and nothing was charged. Add money to it and try again.', 'quissly-for-woocommerce' ) );
				}
				if ( $result['ok'] ) {
					$done = array(
						'paid'      => __( 'Payment received. Your plan continues.', 'quissly-for-woocommerce' ),
						'cancelled' => __( 'The card was declined on the last attempt, so the plan has ended.', 'quissly-for-woocommerce' ),
					);
					self::flash( isset( $done[ $status ] ) ? $done[ $status ] : __( 'Payment is being confirmed. Reload this page in a minute.', 'quissly-for-woocommerce' ) );
				}
				return $this->done( $result );

			case 'auto_topup':
				$max    = max( 0.0, round( isset( $more['max_usd'] ) ? (float) $more['max_usd'] : 0.0, 2 ) );
				$result = $this->billing->manage( $op, $id, array( 'max_usd' => $max ) );
				if ( $result['ok'] ) {
					self::flash(
						$max > 0
							/* translators: %s: monthly maximum. */
							? sprintf( __( 'Automatic top-up is on: up to %s a month.', 'quissly-for-woocommerce' ), $this->amount( $max, 'USD' ) )
							: __( 'Automatic top-up is off.', 'quissly-for-woocommerce' )
					);
				}
				return $this->done( $result );

			case 'refund_preview':
				$result = $this->billing->manage( $op, $id );
				$data   = $result['data'];
				$reason = isset( $data['reason'] ) ? (string) $data['reason'] : '';
				return $result['ok']
					? array(
						'ok'       => true,
						'eligible' => ! empty( $data['eligible'] ),
						'claim'    => empty( $data['eligible'] ) && in_array( $reason, self::CLAIMABLE, true ),
						'summary'  => $this->refund_summary( $data ),
					)
					: array( 'ok' => false, 'message' => $result['message'] );

			case 'refund':
				$result = $this->billing->manage( $op, $id );
				if ( $result['ok'] ) {
					$data   = $result['data'];
					$amount = $this->amount( isset( $data['amount'] ) ? $data['amount'] : 0, isset( $data['currency'] ) ? (string) $data['currency'] : 'USD' );
					self::flash(
						! empty( $data['ends_plan'] )
							/* translators: %s: amount refunded. */
							? sprintf( __( 'Refund requested: %s goes back to your card within a few days. The plan has ended.', 'quissly-for-woocommerce' ), $amount )
							/* translators: %s: amount refunded. */
							: sprintf( __( 'Refund requested: %s goes back to your card within a few days. The extra requests it paid for were removed.', 'quissly-for-woocommerce' ), $amount )
					);
				}
				return $this->done( $result );

			case 'refund_claim':
				$reason = trim( isset( $more['reason'] ) ? (string) $more['reason'] : '' );
				$length = function_exists( 'mb_strlen' ) ? mb_strlen( $reason ) : strlen( $reason );
				if ( $length < self::CLAIM_MIN || $length > self::CLAIM_MAX ) {
					/* translators: 1: fewest characters, 2: most characters. */
					return array( 'ok' => false, 'message' => sprintf( __( 'Tell us what happened in %1$d to %2$d characters.', 'quissly-for-woocommerce' ), self::CLAIM_MIN, self::CLAIM_MAX ) );
				}
				$result = $this->billing->manage( $op, $id, array( 'reason' => $reason ) );
				if ( $result['ok'] ) {
					$data = $result['data'];
					self::flash(
						sprintf(
							/* translators: 1: ticket number, 2: business days. */
							__( 'Your refund request was sent (ticket %1$s). A person replies within %2$d business days.', 'quissly-for-woocommerce' ),
							isset( $data['ticket_number'] ) ? (string) $data['ticket_number'] : ( isset( $data['ticket_id'] ) ? (string) $data['ticket_id'] : '' ),
							isset( $data['reply_within_business_days'] ) ? (int) $data['reply_within_business_days'] : 3
						)
					);
				}
				return $this->done( $result );

			case 'payment_method':
			case 'invoice_pdf':
				$result = $this->billing->manage( $op, $id );
				$data   = $result['data'];
				return $result['ok']
					? array( 'ok' => true, 'url' => isset( $data['url'] ) ? (string) $data['url'] : (string) ( isset( $data['pay_url'] ) ? $data['pay_url'] : '' ) )
					: array( 'ok' => false, 'message' => $result['message'] );
		}

		return array( 'ok' => false, 'message' => __( 'Unknown request.', 'quissly-for-woocommerce' ) );
	}

	/**
	 * Tell Quissly this page can open the payment page a Keepz plan answers with.
	 *
	 * @param array $more The action's extras.
	 * @return array
	 */
	private static function pay_links( array $more ) {
		return empty( $more['pay'] ) ? array() : array( 'pay_links' => true );
	}

	/**
	 * What a plan change does, before it is made.
	 *
	 * @param array $preview {kind, charge_now, currency, effective_at, monthly}.
	 * @param bool  $pay     The card is entered again on the provider's page (Keepz).
	 * @return string
	 */
	private function change_summary( array $preview, $pay = false ) {
		$kind = isset( $preview['kind'] ) ? (string) $preview['kind'] : '';
		if ( $pay ) {
			$currency = isset( $preview['currency'] ) ? (string) $preview['currency'] : 'USD';
			$monthly  = $this->amount( isset( $preview['monthly'] ) ? $preview['monthly'] : 0, $currency );
			$date     = $this->date( isset( $preview['effective_at'] ) ? (string) $preview['effective_at'] : '' );

			return 'upgrade' === $kind
				/* translators: 1: amount charged now, 2: new monthly amount, 3: date. */
				? sprintf( __( 'You enter your card on the page that opens. %1$s is charged for the rest of this period and the new plan starts at once, then %2$s a month from %3$s. VAT is included.', 'quissly-for-woocommerce' ), $this->amount( isset( $preview['charge_now'] ) ? $preview['charge_now'] : 0, $currency ), $monthly, $date )
				/* translators: 1: date the plan changes, 2: new monthly amount. */
				: sprintf( __( 'You confirm your card on the page that opens; nothing is charged now. Your plan changes on %1$s and costs %2$s a month from then, VAT included.', 'quissly-for-woocommerce' ), $date, $monthly );
		}
		if ( 'upgrade' === $kind ) {
			return sprintf(
				/* translators: %s: amount charged now. */
				__( '%s is charged to your saved card now (the rest of this period), and the new plan starts at once.', 'quissly-for-woocommerce' ),
				$this->amount( isset( $preview['charge_now'] ) ? $preview['charge_now'] : 0, isset( $preview['currency'] ) ? (string) $preview['currency'] : 'USD' )
			);
		}
		if ( 'downgrade' === $kind ) {
			/* translators: %s: date the plan changes. */
			return sprintf( __( 'Nothing is charged or refunded. Your plan changes on %s.', 'quissly-for-woocommerce' ), $this->date( isset( $preview['effective_at'] ) ? (string) $preview['effective_at'] : '' ) );
		}
		if ( 'trial_swap' === $kind ) {
			return __( 'Free during your trial. The plan changes now.', 'quissly-for-woocommerce' );
		}

		return __( 'Your plan changes.', 'quissly-for-woocommerce' );
	}

	/**
	 * What a refund would do now, or why it cannot be made automatically. Quissly's preview
	 * carries the sentence itself; the claim's offer is added when a person can still look at it.
	 *
	 * @param array $preview {eligible, reason, message, amount, currency, ends_plan}.
	 * @return string
	 */
	private function refund_summary( array $preview ) {
		$message = trim( isset( $preview['message'] ) ? (string) $preview['message'] : '' );
		if ( ! empty( $preview['eligible'] ) ) {
			return '' !== $message ? $message : sprintf(
				/* translators: %s: amount refunded. */
				__( '%s goes back to your card.', 'quissly-for-woocommerce' ),
				$this->amount( isset( $preview['amount'] ) ? $preview['amount'] : 0, isset( $preview['currency'] ) ? (string) $preview['currency'] : 'USD' )
			);
		}
		if ( isset( $preview['reason'] ) && 'review' === $preview['reason'] ) {
			return __( 'A person reviews refunds of this payment. Tell us what happened, and we reply within 3 business days.', 'quissly-for-woocommerce' );
		}
		if ( in_array( isset( $preview['reason'] ) ? (string) $preview['reason'] : '', self::CLAIMABLE, true ) ) {
			return trim( $message . ' ' . __( 'You can still ask for a refund: tell us what happened, and a person replies within 3 business days.', 'quissly-for-woocommerce' ) );
		}

		return '' !== $message ? $message : __( 'This plan cannot be refunded.', 'quissly-for-woocommerce' );
	}

	/**
	 * What a plan change did.
	 *
	 * @param array $result {kind, subscription}.
	 * @return string
	 */
	private function change_done( array $result ) {
		$kind = isset( $result['kind'] ) ? (string) $result['kind'] : '';
		if ( 'scheduled' === $kind ) {
			/* translators: %s: date the plan changes. */
			return sprintf( __( 'Your plan changes on %s.', 'quissly-for-woocommerce' ), $this->date( isset( $result['subscription']['current_period_end'] ) ? (string) $result['subscription']['current_period_end'] : '' ) );
		}
		if ( 'processing' === $kind ) {
			return __( 'Payment is being confirmed; your new plan starts as soon as it lands.', 'quissly-for-woocommerce' );
		}

		return __( 'Your plan has changed.', 'quissly-for-woocommerce' );
	}

	/**
	 * The answer to an op that is finished once it succeeds.
	 *
	 * @param array $result What Quissly_Store_Billing::manage() answered.
	 * @return array
	 */
	private function done( array $result ) {
		return $result['ok'] ? array( 'ok' => true, 'done' => true ) : array( 'ok' => false, 'message' => $result['message'] );
	}

	/**
	 * Keep a message for the page the action reloads.
	 *
	 * @param string $message Message.
	 */
	private static function flash( $message ) {
		update_user_meta( get_current_user_id(), self::FLASH, (string) $message );
	}

	/**
	 * The kept message, once.
	 *
	 * @return string
	 */
	private static function take_flash() {
		$user    = get_current_user_id();
		$message = (string) get_user_meta( $user, self::FLASH, true );
		if ( '' !== $message ) {
			delete_user_meta( $user, self::FLASH );
		}

		return $message;
	}

	// ---------------------------------------------------------------------------------
	// Page.
	// ---------------------------------------------------------------------------------

	/**
	 * The page's script configuration (data-config).
	 *
	 * @return array
	 */
	private function billing_config() {
		return array(
			'endpoint' => admin_url( 'admin-ajax.php' ),
			'params'   => array( 'action' => 'quissly_billing_manage' ),
			'reload'   => admin_url( 'admin.php?page=' . Quissly_Admin::PAGE_BILLING ),
			'csrf'     => array( '_ajax_nonce' => wp_create_nonce( self::NONCE ) ),
			'text'     => array(
				'working'       => __( 'Working...', 'quissly-for-woocommerce' ),
				'error'         => __( 'Could not reach the server. Try again in a minute.', 'quissly-for-woocommerce' ),
				'payWaiting'    => __( 'Finish the payment in the tab that opened. This page updates by itself once Quissly has it.', 'quissly-for-woocommerce' ),
				'payTimeout'    => __( 'We have not seen the payment yet. Reload this page once you have paid.', 'quissly-for-woocommerce' ),
				'close'         => __( 'Close', 'quissly-for-woocommerce' ),
				'titleChange'   => __( 'Change your plan', 'quissly-for-woocommerce' ),
				'titleTopup'    => __( 'Buy extra requests', 'quissly-for-woocommerce' ),
				'titleCancel'   => __( 'Cancel your plan?', 'quissly-for-woocommerce' ),
				'titlePay'      => __( 'Waiting for the payment', 'quissly-for-woocommerce' ),
				'titlePayNow'   => __( 'Pay with your saved card', 'quissly-for-woocommerce' ),
				'titleError'    => __( 'Something went wrong', 'quissly-for-woocommerce' ),
				'confirmCancel' => __( 'Cancel plan', 'quissly-for-woocommerce' ),
				'titleRefund'   => __( 'Request a refund', 'quissly-for-woocommerce' ),
				'titleClaim'    => __( 'Ask for a refund', 'quissly-for-woocommerce' ),
				'confirmRefund' => __( 'Refund', 'quissly-for-woocommerce' ),
				'sendClaim'     => __( 'Send request', 'quissly-for-woocommerce' ),
				/* translators: 1: fewest characters, 2: most characters. */
				'claimLength'   => sprintf( __( 'Tell us what happened in %1$d to %2$d characters.', 'quissly-for-woocommerce' ), self::CLAIM_MIN, self::CLAIM_MAX ),
				/* translators: Kept as %1 and %2: the page fills in the characters typed and the most allowed. */
				'claimCount'    => __( '%1 / %2', 'quissly-for-woocommerce' ),
				/* translators: Kept as %1 and %2: the page fills in the lowest and highest amounts. */
				'topupRange'    => __( 'Enter a monthly maximum from %1 to %2.', 'quissly-for-woocommerce' ),
			),
		);
	}

	/**
	 * Everything the page shows; null when Quissly could not be reached.
	 *
	 * @return array|null
	 */
	public function view() {
		if ( ! self::is_connected() ) {
			return null;
		}
		$plans         = $this->billing->plans();
		$subscriptions = $this->billing->subscriptions();
		Quissly_Plan_Gate::remember( $subscriptions, time() );
		if ( null === $plans || null === $subscriptions ) {
			return null;
		}
		$currency   = isset( $plans['currency'] ) ? (string) $plans['currency'] : 'USD';
		$trial_days = isset( $plans['trial_days'] ) ? (int) $plans['trial_days'] : 0;
		$terms      = Quissly_Store_Billing::terms( $plans, $subscriptions );
		$open       = $terms['open'];
		$eligible   = isset( $subscriptions['trial_eligible'] ) && is_array( $subscriptions['trial_eligible'] ) ? $subscriptions['trial_eligible'] : array();

		$cards    = array();
		$discount = 0;
		foreach ( $plans['plans'] as $plan ) {
			$card = $this->card( $plan, $currency, $trial_days, $open, $eligible, $terms['vat'] );
			$cards[ (string) $plan['id'] ] = $card + $this->card_words( $plan, $card, $trial_days, $eligible, $currency, $terms ) + array( 'raw' => $plan );
			$discount = max( $discount, isset( $plan['annual_discount_pct'] ) ? (int) $plan['annual_discount_pct'] : 0 );
		}
		$live   = $this->billing->live_plans( $subscriptions );
		$unpaid = self::may_be_unpaid( $subscriptions ) ? $this->billing->unpaid() : array();

		$families = array();
		$meters   = array();
		$extras   = array();
		$windows  = array();
		foreach ( self::FAMILIES as $family ) {
			$family_cards = array_values(
				array_filter(
					$cards,
					static function ( $c ) use ( $family ) {
						return $c['family'] === $family;
					}
				)
			);
			usort(
				$family_cards,
				static function ( $a, $b ) {
					return $a['sort'] <=> $b['sort'];
				}
			);
			$plan                = isset( $live[ $family ] ) ? $this->live_plan( $live[ $family ], $cards, $currency, $terms, $unpaid ) : null;
			$ended               = null === $plan ? $this->ended_banners( $family, $cards, $unpaid ) : array();
			// Custom plans may cover one product only: the other has nothing to offer.
			if ( null === $plan && array() === $family_cards && array() === $ended ) {
				continue;
			}
			$pickable            = array_filter(
				$family_cards,
				static function ( $c ) use ( $plan ) {
					return null === $plan || ( $c['id'] !== $plan['plan_id'] && ( ! $c['free'] || $plan['can_upgrade_free'] ) );
				}
			);
			$families[ $family ] = array(
				'label' => 'qchat' === $family ? __( 'Chat', 'quissly-for-woocommerce' ) : __( 'Search', 'quissly-for-woocommerce' ),
				'cards' => $family_cards,
				'plan'  => $plan,
				'ended' => $ended,
				'pick'  => array() !== $pickable,
			);
			if ( null === $plan ) {
				continue;
			}
			$label = 'qchat' === $family ? 'QChat' : 'QSearch';
			$usage = $this->usage( $plan['id'], $label );
			if ( null !== $usage ) {
				$meters[]  = $usage;
				$windows[] = array( $usage['from'], $plan['period_end'] );
				if ( $usage['extra'] > 0 || null !== $plan['extra'] ) {
					$extras[] = $usage + array( 'plan' => $plan );
				}
			} elseif ( null !== $plan['extra'] ) {
				$extras[] = array( 'label' => $label, 'extra' => 0, 'plan' => $plan );
			}
		}

		return array(
			'billing_open' => $open,
			'annual'       => $terms['annual'],
			'provider'     => $terms['provider'],
			'unseated'     => ! empty( $subscriptions['unseatable_orders'] ),
			'discount_pct' => $terms['annual'] ? $discount : 0,
			'families'     => $families,
			'meters'       => $meters,
			'window'       => $this->window( $windows ),
			'extras'       => $extras,
			'invoices'     => $this->invoices(),
		);
	}

	/**
	 * Whether a Keepz plan may have an unpaid month, worth a second question to Quissly.
	 *
	 * @param array $subscriptions What subscriptions() answered.
	 * @return bool
	 */
	private static function may_be_unpaid( array $subscriptions ) {
		foreach ( $subscriptions['subscriptions'] as $row ) {
			$sub = isset( $row['subscription'] ) ? $row['subscription'] : array();
			if ( isset( $sub['channel'], $sub['status'] ) && 'keepz' === $sub['channel'] && in_array( $sub['status'], array( 'past_due', 'cancelled' ), true ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * For a product with no plan: the plan that ended because its month was not paid, which
	 * can go on with the card it had.
	 *
	 * @param string $family qsearch|qchat.
	 * @param array  $cards  Plan cards keyed by plan id.
	 * @param array  $unpaid What unpaid() answered.
	 * @return array Banners.
	 */
	private function ended_banners( $family, array $cards, array $unpaid ) {
		foreach ( $unpaid as $id => $item ) {
			$plan_id = isset( $item['plan_id'] ) ? (string) $item['plan_id'] : '';
			if ( 'cancelled' !== $item['state'] || empty( $item['card_usable'] ) || ! isset( $cards[ $plan_id ] ) || $family !== $cards[ $plan_id ]['family'] ) {
				continue;
			}
			return array(
				array(
					'tone'    => 'critical',
					'id'      => $id,
					'op'      => 'restart',
					'action'  => __( 'Continue this plan', 'quissly-for-woocommerce' ),
					/* translators: %s: plan name. */
					'text'    => sprintf( __( 'Your %s plan ended because its payment failed. Continue it with the same card, or choose a plan.', 'quissly-for-woocommerce' ), $cards[ $plan_id ]['name'] ),
					'summary' => $this->saved_card_charge( $item ),
				),
			);
		}

		return array();
	}

	/**
	 * What paying an unpaid month charges, and which card.
	 *
	 * @param array $item One of unpaid()'s.
	 * @return string
	 */
	private function saved_card_charge( array $item ) {
		$amount = $this->amount( isset( $item['amount'] ) ? $item['amount'] : 0, isset( $item['currency'] ) ? (string) $item['currency'] : 'USD' );
		$last4  = isset( $item['card_last4'] ) ? (string) $item['card_last4'] : '';

		return '' !== $last4
			/* translators: 1: amount, 2: last four digits of the card. */
			? sprintf( __( '%1$s is charged now to your card ending in %2$s, VAT included.', 'quissly-for-woocommerce' ), $amount, $last4 )
			/* translators: %s: amount. */
			: sprintf( __( '%s is charged now to your saved card, VAT included.', 'quissly-for-woocommerce' ), $amount );
	}

	/**
	 * What a full plan card says, as Shopify's Settings cards do: the note under the price for
	 * each cadence, the trial pill and the checklist.
	 *
	 * @param array  $plan       Plan from GET /plans.
	 * @param array  $card       Setup's card for it.
	 * @param int    $trial_days Trial length.
	 * @param array  $eligible   Per-family trial eligibility.
	 * @param string $currency   Currency code.
	 * @param array  $terms      How the store buys (Quissly_Store_Billing::terms()).
	 * @return array
	 */
	private function card_words( array $plan, array $card, $trial_days, array $eligible, $currency, array $terms ) {
		$family   = (string) $plan['family'];
		$free     = $card['free'];
		$quota    = isset( $plan['quotas'][0] ) ? $plan['quotas'][0] : array();
		$requests = isset( $quota['requests_per_month'] ) ? (int) $quota['requests_per_month'] : 0;
		$extra    = isset( $quota['extra_block'] ) ? $quota['extra_block'] : null;

		$feats = array( 'qchat' === $family ? __( 'Includes QChat', 'quissly-for-woocommerce' ) : __( 'Includes QSearch', 'quissly-for-woocommerce' ) );
		if ( 'qchat' === $family && 0 === $requests ) {
			$feats[] = __( 'Human agents only - no AI messages', 'quissly-for-woocommerce' );
		} else {
			$feats[] = 'qchat' === $family
				/* translators: %s: number of AI messages. */
				? sprintf( __( '%s AI messages / month', 'quissly-for-woocommerce' ), number_format_i18n( $requests ) )
				/* translators: %s: number of search requests. */
				: sprintf( __( '%s search requests / month', 'quissly-for-woocommerce' ), number_format_i18n( $requests ) );
		}
		if ( is_array( $extra ) ) {
			/* translators: 1: price, 2: number of requests. */
			$feats[] = sprintf( __( 'Extra requests: %1$s per %2$s', 'quissly-for-woocommerce' ), $this->money( (float) $extra['price'], $currency ), number_format_i18n( (int) $extra['requests'] ) );
			if ( '' !== $this->rate( $extra, $family, $currency ) ) {
				$feats[] = $this->rate( $extra, $family, $currency );
			}
			$feats[] = __( 'Unused extra requests carry over', 'quissly-for-woocommerce' );
		} else {
			$feats[] = __( 'No extra requests', 'quissly-for-woocommerce' );
		}
		$free_note = __( 'Free forever - no card required', 'quissly-for-woocommerce' );

		return array(
			'note_month' => $free ? $free_note : ( '' !== $terms['vat']
				/* translators: %s: VAT percentage. */
				? sprintf( __( 'Billed monthly, plus %s%% VAT', 'quissly-for-woocommerce' ), $terms['vat'] )
				: __( 'Billed monthly', 'quissly-for-woocommerce' ) ),
			'note_year'  => $free
				? $free_note
				/* translators: 1: monthly price, 2: yearly saving. */
				: ( '' !== $card['saving'] ? sprintf( __( '%1$s/mo billed monthly · save %2$s/yr', 'quissly-for-woocommerce' ), $card['monthly'], $card['saving'] ) : __( 'Billed yearly', 'quissly-for-woocommerce' ) ),
			'trial'      => ( ! $free && $trial_days > 0 && ( ! isset( $eligible[ $family ] ) || $eligible[ $family ] ) )
				/* translators: %d: trial length in days. */
				? sprintf( __( '%d-day free trial', 'quissly-for-woocommerce' ), $trial_days )
				: '',
			'feats'      => $feats,
			'topup'      => $free ? null : $this->topup( $extra, $family, $currency, null, 'keepz' === $terms['provider'] ),
		);
	}

	/**
	 * Automatic top-up's limits and words for a plan that sells blocks; null for one that does not.
	 *
	 * @param mixed      $extra    The quota's extra_block.
	 * @param string     $family   qsearch|qchat.
	 * @param string     $currency Currency code.
	 * @param float|null $current  The live plan's maximum, when it is on.
	 * @param bool       $keepz    Bought through Keepz, in its own block size and VAT on top.
	 * @return array|null {min, max, default, min_text, max_text, rate, hint}
	 */
	private function topup( $extra, $family, $currency, $current = null, $keepz = false ) {
		$price   = is_array( $extra ) && isset( $extra['price'] ) ? (float) $extra['price'] : 0.0;
		$default = $price * self::TOPUP_DEFAULT_BLOCKS;
		$size    = isset( $extra['requests'] ) ? (int) $extra['requests'] : 0;
		$blocks  = self::TOPUP_MAX_BLOCKS;
		if ( $keepz ) {
			$price  = round( ( isset( $extra['rate'] ) ? (float) $extra['rate'] : 0.0 ) * self::KEEPZ_BLOCK, 2 );
			$size   = self::KEEPZ_BLOCK;
			$blocks = self::KEEPZ_MAX_BLOCKS;
		}
		if ( $price <= 0 ) {
			return null;
		}
		$max = $price * $blocks;

		return array(
			'min'      => self::number( $price ),
			'max'      => self::number( $max ),
			'default'  => self::number( null !== $current ? (float) $current : $default ),
			'min_text' => $this->money( $price, $currency ),
			'max_text' => $this->money( $max, $currency ),
			'rate'     => $this->rate( $extra, $family, $currency ),
			'hint'     => sprintf(
				$keepz
					/* translators: 1: number of requests in a block, 2: block price. */
					? __( 'One block of %1$s requests (%2$s plus VAT) at a time, up to this much a month before VAT.', 'quissly-for-woocommerce' )
					/* translators: 1: number of requests in a block, 2: block price. */
					: __( 'One block of %1$s requests (%2$s) at a time, up to this much a month.', 'quissly-for-woocommerce' ),
				number_format_i18n( $size ),
				$this->money( $price, $currency )
			),
		);
	}

	/**
	 * What one extra request costs: "$0.003 per search", "$0.012 per AI message"; '' when unknown.
	 *
	 * @param mixed  $extra    The quota's extra_block.
	 * @param string $family   qsearch|qchat.
	 * @param string $currency Currency code.
	 * @return string
	 */
	private function rate( $extra, $family, $currency ) {
		$rate = is_array( $extra ) && isset( $extra['rate'] ) ? (float) $extra['rate'] : 0.0;
		if ( $rate <= 0 ) {
			return '';
		}
		$digits  = rtrim( number_format( $rate, 4, '.', '' ), '0' );
		$digits  = strlen( substr( (string) strrchr( $digits, '.' ), 1 ) ) < 2 ? number_format( $rate, 2, '.', '' ) : $digits;
		$symbols = array( 'USD' => '$', 'EUR' => '€', 'GBP' => '£' );
		$amount  = isset( $symbols[ $currency ] ) ? $symbols[ $currency ] . $digits : $currency . ' ' . $digits;

		return 'qchat' === $family
			/* translators: %s: price of one AI message. */
			? sprintf( __( '%s per AI message', 'quissly-for-woocommerce' ), $amount )
			/* translators: %s: price of one search. */
			: sprintf( __( '%s per search', 'quissly-for-woocommerce' ), $amount );
	}

	/**
	 * A dollar figure for an input: "45", "15.5".
	 *
	 * @param float $value Amount.
	 * @return string
	 */
	private static function number( $value ) {
		return rtrim( rtrim( number_format( (float) $value, 2, '.', '' ), '0' ), '.' );
	}

	/**
	 * One live plan, in words, with the actions it allows.
	 *
	 * @param array  $row      {subscription, plan} from GET /subscriptions.
	 * @param array  $cards    Plan cards keyed by plan id.
	 * @param string $currency Currency code.
	 * @param array  $terms    How the store buys (Quissly_Store_Billing::terms()).
	 * @param array  $unpaid   What unpaid() answered.
	 * @return array
	 */
	private function live_plan( array $row, array $cards, $currency, array $terms, array $unpaid ) {
		$sub        = $row['subscription'];
		$plan_id    = isset( $sub['plan_id'] ) ? (string) $sub['plan_id'] : '';
		$card       = isset( $cards[ $plan_id ] ) ? $cards[ $plan_id ] : null;
		$status     = isset( $sub['status'] ) ? (string) $sub['status'] : '';
		$channel    = isset( $sub['channel'] ) ? (string) $sub['channel'] : '';
		$paddle     = 'paddle' === $channel;
		$annual     = isset( $sub['billing_cycle'] ) && 'annual' === $sub['billing_cycle'];
		$free       = null !== $card && $card['free'];
		// Keepz sells a subscription (its own channel) or, where those are off, one month at a time
		// ('direct', which is also the free plan and a plan Quissly gave).
		$one_month  = 'direct' === $channel && 'keepz' === $terms['provider'] && null !== $card && ! $free && empty( $sub['admin_granted'] );
		$keepz      = 'keepz' === $channel || $one_month;
		$period_end = isset( $sub['current_period_end'] ) ? (string) $sub['current_period_end'] : '';
		$ends       = $this->date( $period_end );
		$cancelling = ! empty( $sub['cancel_after_period_end'] );
		$pending_id = isset( $sub['pending_plan_id'] ) ? (string) $sub['pending_plan_id'] : '';
		$pending    = isset( $cards[ $pending_id ] ) ? $cards[ $pending_id ] : null;
		$extra      = isset( $card['raw']['quotas'][0]['extra_block'] ) ? $card['raw']['quotas'][0]['extra_block'] : null;
		$id         = isset( $sub['id'] ) ? (string) $sub['id'] : '';
		$family     = isset( $row['plan']['family'] ) ? (string) $row['plan']['family'] : ( null !== $card ? $card['family'] : '' );
		$budget     = isset( $sub['overage_budget_usd'] ) ? (float) $sub['overage_budget_usd'] : 0.0;
		$auto_on    = ! empty( $sub['auto_refill_enabled'] ) && $budget > 0;

		$meta = array();
		if ( $free ) {
			$meta[] = __( 'Free · no card needed', 'quissly-for-woocommerce' );
		} elseif ( null !== $card ) {
			/* translators: %s: price. */
			$meta[] = $annual ? sprintf( __( '%s / year', 'quissly-for-woocommerce' ), $card['annual_total'] ) : sprintf( __( '%s / month', 'quissly-for-woocommerce' ), $card['monthly'] );
			if ( $keepz && '' !== $terms['vat'] ) {
				/* translators: %s: VAT percentage. */
				$meta[] = sprintf( __( 'plus %s%% VAT', 'quissly-for-woocommerce' ), $terms['vat'] );
			}
		}
		if ( $auto_on ) {
			/* translators: %s: monthly maximum. */
			$meta[] = sprintf( __( 'auto top-up up to %s a month', 'quissly-for-woocommerce' ), $this->money( $budget, $currency ) );
		}
		if ( '' !== $ends && ! $free ) {
			if ( $cancelling ) {
				/* translators: %s: date. */
				$meta[] = sprintf( __( 'ends %s', 'quissly-for-woocommerce' ), $ends );
			} else {
				/* translators: %s: date. */
				$meta[] = 'trial' === $status ? sprintf( __( 'trial ends %s', 'quissly-for-woocommerce' ), $ends ) : sprintf( __( 'renews %s', 'quissly-for-woocommerce' ), $ends );
			}
		}

		$banners = array();
		if ( 'trial' === $status && ! $cancelling ) {
			/* translators: %s: date the trial ends. */
			$banners[] = array( 'tone' => 'info', 'text' => sprintf( __( 'You are in a free trial. Charges begin when it ends, on %s.', 'quissly-for-woocommerce' ), $ends ) );
		}
		if ( 'past_due' === $status && $keepz ) {
			$banners[] = $this->unpaid_banner( isset( $unpaid[ $id ] ) ? $unpaid[ $id ] : null );
		} elseif ( 'past_due' === $status ) {
			$banners[] = array( 'tone' => 'critical', 'text' => __( 'Your last payment failed. Update your card to keep the plan.', 'quissly-for-woocommerce' ), 'op' => 'payment_method', 'action' => __( 'Update card', 'quissly-for-woocommerce' ) );
		}
		if ( $cancelling ) {
			// Keepz ends a subscription for good, so there is no cancel to undo.
			$banners[] = $keepz
				/* translators: %s: date the plan ends. */
				? array( 'tone' => 'warning', 'text' => sprintf( __( 'Your plan ends on %s. Nothing more is charged. You can choose a plan again after that.', 'quissly-for-woocommerce' ), $ends ) )
				/* translators: %s: date the plan ends. */
				: array( 'tone' => 'warning', 'text' => sprintf( __( 'Your plan ends on %s. Nothing more is charged.', 'quissly-for-woocommerce' ), $ends ), 'op' => 'resume', 'action' => __( 'Keep my plan', 'quissly-for-woocommerce' ) );
		}
		if ( null !== $pending ) {
			/* translators: 1: new plan name, 2: date. */
			$banners[] = array( 'tone' => 'info', 'text' => sprintf( __( 'Your plan changes to %1$s on %2$s. You keep your current plan until then.', 'quissly-for-woocommerce' ), $pending['name'], $ends ) ) + ( $keepz ? array() : array( 'op' => 'abort', 'action' => __( 'Undo the change', 'quissly-for-woocommerce' ) ) );
		}
		$promo = isset( $sub['promo_code'] ) ? (string) $sub['promo_code'] : '';
		if ( '' !== $promo && isset( $sub['promo_discount_amount'] ) ) {
			/* translators: 1: promo code, 2: discount. */
			$banners[] = array( 'tone' => 'success', 'text' => sprintf( __( 'Promo %1$s: %2$s off each payment.', 'quissly-for-woocommerce' ), $promo, $this->money( (float) $sub['promo_discount_amount'], $currency ) ) );
		}

		$labels = array(
			'trial'    => __( 'Trial', 'quissly-for-woocommerce' ),
			'active'   => __( 'Active', 'quissly-for-woocommerce' ),
			'past_due' => __( 'Payment failed', 'quissly-for-woocommerce' ),
		);
		$chips  = array( 'trial' => 'running', 'active' => 'done' );

		return array(
			'id'               => $id,
			'name'             => null !== $card ? $card['name'] : $this->plan_name( isset( $row['plan']['family'] ) ? (string) $row['plan']['family'] : '', isset( $row['plan']['tier'] ) ? (string) $row['plan']['tier'] : '', isset( $row['plan']['name'] ) ? (string) $row['plan']['name'] : '' ),
			'plan_id'          => $plan_id,
			'status_label'     => isset( $labels[ $status ] ) ? $labels[ $status ] : ucfirst( $status ),
			'chip'             => isset( $chips[ $status ] ) ? $chips[ $status ] : 'failed',
			'meta'             => implode( ' · ', $meta ),
			'banners'          => $banners,
			'period_end'       => $period_end,
			'pays_on_page'     => $keepz,
			'cancel_summary'   => $keepz
				? __( 'Your plan stays until the end of the paid month, then ends. Nothing is refunded, and this cannot be undone; you can choose a plan again after that.', 'quissly-for-woocommerce' )
				: __( 'Your plan stays until the end of the paid period, then ends. Nothing is refunded, and you can keep it any time before then.', 'quissly-for-woocommerce' ),
			'can_change'       => ( $paddle || 'keepz' === $channel ) && null === $pending && ! $cancelling && 'past_due' !== $status,
			'can_upgrade_free' => ! $paddle && ! $keepz,
			'can_cancel'       => ( $paddle || $keepz ) && ! $cancelling,
			'can_card'         => $paddle,
			'can_topup'        => ( $paddle || $keepz ) && is_array( $extra ) && 'active' === $status,
			// On a trial, active or past-due plan (Keepz: active only); never bought for one set to cancel.
			'can_auto_topup'   => ( $paddle || ( $keepz && 'active' === $status ) ) && is_array( $extra ) && in_array( $status, array( 'trial', 'active', 'past_due' ), true ) && ! $cancelling,
			'auto_topup'       => array(
				'on'    => $auto_on,
				'label' => $auto_on
					/* translators: %s: monthly maximum. */
					? sprintf( __( 'Automatic top-up: up to %s a month.', 'quissly-for-woocommerce' ), $this->money( $budget, $currency ) )
					: __( 'Automatic top-up is off.', 'quissly-for-woocommerce' ),
			) + (array) $this->topup( $extra, $family, $currency, $auto_on ? $budget : null, $keepz ),
			'can_refund'       => ( $paddle || $keepz ) && in_array( $status, array( 'active', 'past_due' ), true ),
			'extra'            => is_array( $extra ) ? array(
				'price'    => $this->money( (float) $extra['price'], $currency ),
				'requests' => number_format_i18n( (int) $extra['requests'] ),
				/* translators: 1: number of requests, 2: price. */
				'label'    => sprintf( __( 'Buy %1$s more for %2$s', 'quissly-for-woocommerce' ), number_format_i18n( (int) $extra['requests'] ), $this->money( (float) $extra['price'], $currency ) ),
			) : null,
		);
	}

	/**
	 * A Keepz month the card did not pay: how much, when it is tried again, and paying it now.
	 *
	 * @param array|null $item One of unpaid()'s, or null when it could not be read.
	 * @return array Banner.
	 */
	private function unpaid_banner( $item ) {
		if ( null === $item ) {
			return array( 'tone' => 'critical', 'text' => __( 'Your last payment failed. Reload this page in a minute to pay it.', 'quissly-for-woocommerce' ) );
		}
		$next = $this->date( isset( $item['next_attempt_at'] ) ? (string) $item['next_attempt_at'] : '' );
		/* translators: %s: amount. */
		$text = sprintf( __( 'This month\'s payment of %s failed.', 'quissly-for-woocommerce' ), $this->amount( isset( $item['amount'] ) ? $item['amount'] : 0, isset( $item['currency'] ) ? (string) $item['currency'] : 'USD' ) );
		if ( '' !== $next ) {
			$text .= ' ' . sprintf(
				empty( $item['last_warning'] )
					/* translators: %s: date. */
					? __( 'Your card is tried again on %s.', 'quissly-for-woocommerce' )
					/* translators: %s: date. */
					: __( 'Your card is tried for the last time on %s; if that fails, the plan ends.', 'quissly-for-woocommerce' ),
				$next
			);
		}
		$banner = array( 'tone' => 'critical', 'text' => $text );
		if ( ! empty( $item['card_usable'] ) && ( ! isset( $item['attempts_left'] ) || $item['attempts_left'] > 0 ) ) {
			$banner += array( 'op' => 'pay_unpaid', 'action' => __( 'Pay now', 'quissly-for-woocommerce' ), 'summary' => $this->saved_card_charge( $item ) );
		}

		return $banner;
	}

	/**
	 * One usage meter, as Shopify's UsageMeter draws it; null when it could not be read.
	 *
	 * @param string $subscription_id Subscription id.
	 * @param string $label           Service name.
	 * @return array|null
	 */
	private function usage( $subscription_id, $label ) {
		$usage   = '' === $subscription_id ? null : $this->billing->usage( $subscription_id );
		$service = isset( $usage['services'][0] ) && is_array( $usage['services'][0] ) ? $usage['services'][0] : null;
		if ( null === $service ) {
			return null;
		}
		$limit = isset( $service['limit'] ) ? (int) $service['limit'] : 0;
		// granted is the plan's requests plus any bought this period.
		$granted   = max( $limit, isset( $service['granted'] ) ? (int) $service['granted'] : $limit );
		$used      = isset( $service['used'] ) ? (int) $service['used'] : 0;
		$remaining = isset( $service['remaining'] ) ? (int) $service['remaining'] : max( 0, $granted - $used );
		$pct       = $granted > 0 ? min( 100, $used / $granted * 100 ) : 0;
		$over      = $granted > 0 && $remaining <= 0;
		$near      = ! $over && $granted > 0 && $pct >= 80;
		$note      = '';
		if ( $over ) {
			$note = __( 'This month\'s requests are used up. Buy extra requests to keep answering.', 'quissly-for-woocommerce' );
		} elseif ( $near ) {
			$note = __( 'Approaching your included requests for this period.', 'quissly-for-woocommerce' );
		}

		return array(
			'label'    => $label,
			'used'     => number_format_i18n( $used ),
			'used_raw' => $used,
			'of'       => $granted > 0 ? number_format_i18n( $granted ) : '',
			'of_raw'   => $granted,
			/* translators: %s: requests left. */
			'left'     => $granted > 0 ? sprintf( __( '%s left', 'quissly-for-woocommerce' ), number_format_i18n( $remaining ) ) : '',
			'out'      => $remaining <= 0,
			'pct'      => round( $pct, 1 ),
			'tone'     => $over ? 'is-over' : ( $near ? 'is-near' : '' ),
			'note'     => $note,
			'extra'    => max( 0, $granted - $limit ),
			'from'     => isset( $service['period_start'] ) ? (string) $service['period_start'] : '',
		);
	}

	/**
	 * "Current window: 2 Oct → 2 Nov", when the plans agree on one; '' otherwise.
	 *
	 * @param array $windows [period start, period end] per plan.
	 * @return string
	 */
	private function window( array $windows ) {
		$windows = array_unique(
			array_map(
				static function ( $w ) {
					return implode( '|', $w );
				},
				$windows
			)
		);
		if ( 1 !== count( $windows ) ) {
			return '';
		}
		list( $from, $to ) = explode( '|', reset( $windows ) );
		$from              = $this->date( $from, 'j M' );
		$to                = $this->date( $to, 'j M' );

		/* translators: 1: start date, 2: end date. */
		return ( '' !== $from && '' !== $to ) ? sprintf( __( 'Current window: %1$s → %2$s', 'quissly-for-woocommerce' ), $from, $to ) : '';
	}

	/**
	 * The store's last invoices, newest first; null when they could not be read.
	 *
	 * @return array|null
	 */
	private function invoices() {
		$list = $this->billing->invoices();
		if ( null === $list ) {
			return null;
		}
		$rows = array();
		foreach ( $list['invoices'] as $invoice ) {
			$issued = isset( $invoice['issued_at'] ) ? (string) $invoice['issued_at'] : ( isset( $invoice['period_start'] ) ? (string) $invoice['period_start'] : '' );
			// A payment through Keepz has our own invoice page; its VAT is kept beside the price.
			$charged = isset( $invoice['amount_charged'] ) ? (float) $invoice['amount_charged'] : 0.0;
			$channel = isset( $invoice['channel'] ) ? (string) $invoice['channel'] : '';
			$keepz   = in_array( $channel, array( 'keepz', 'direct' ), true ) && 0.0 !== $charged;
			$rows[]  = array(
				'id'     => isset( $invoice['id'] ) ? (string) $invoice['id'] : '',
				'date'   => $this->date( $issued ),
				/* translators: 1: period start, 2: period end. */
				'period' => sprintf( __( '%1$s - %2$s', 'quissly-for-woocommerce' ), $this->date( isset( $invoice['period_start'] ) ? (string) $invoice['period_start'] : '' ), $this->date( isset( $invoice['period_end'] ) ? (string) $invoice['period_end'] : '' ) ),
				'amount' => $this->money( $charged + ( $keepz && isset( $invoice['tax_amount'] ) ? (float) $invoice['tax_amount'] : 0.0 ), isset( $invoice['currency'] ) ? (string) $invoice['currency'] : 'USD' ),
				'status' => ucfirst( str_replace( '_', ' ', isset( $invoice['status'] ) ? (string) $invoice['status'] : '' ) ),
				'pdf'    => 'paddle' === $channel || $keepz,
				'open'   => $keepz ? __( 'View', 'quissly-for-woocommerce' ) : __( 'PDF', 'quissly-for-woocommerce' ),
			);
		}

		return $rows;
	}

	/**
	 * "$50.00".
	 *
	 * @param mixed  $value    Amount.
	 * @param string $currency Currency code.
	 * @return string
	 */
	private function amount( $value, $currency ) {
		$symbols = array( 'USD' => '$', 'EUR' => '€', 'GBP' => '£' );
		$number  = number_format_i18n( (float) $value, 2 );

		return isset( $symbols[ $currency ] ) ? $symbols[ $currency ] . $number : $currency . ' ' . $number;
	}

	/**
	 * A date as the admin reads it ("2 Nov 2026"), '' when there is none.
	 *
	 * @param string $iso    ISO 8601 timestamp.
	 * @param string $format Date format.
	 * @return string
	 */
	private function date( $iso, $format = 'j M Y' ) {
		$time = '' === $iso ? false : strtotime( $iso );

		return false === $time ? '' : date_i18n( $format, $time );
	}

	/**
	 * Render the Billing page (inside the admin page's .wrap).
	 */
	public function render() {
		$view   = $this->view();
		$config = $this->billing_config();
		$flash  = self::take_flash();

		include QUISSLY_PLUGIN_DIR . 'admin/views/billing.php';
	}
}
