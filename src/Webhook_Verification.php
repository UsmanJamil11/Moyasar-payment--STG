<?php
/**
 * The code Moyasar sends to verify a new webhook.
 *
 * @package STG\Moyasar
 */

declare( strict_types = 1 );

namespace STG\Moyasar;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Keeps the 6-digit code from a `webhook_verification` event.
 *
 * When a webhook is created in the Moyasar dashboard, Moyasar sends one event,
 * once and never retried, whose `data.verification_code` must be typed back
 * into the dashboard within 30 minutes. That request body is the only place
 * the code exists, so it is kept here and shown to administrators on the
 * Webhooks tab.
 *
 * The code only proves to Moyasar that this site receives the webhook. It
 * grants nothing here and moves no money, so it is stored like any other
 * short-lived value: one transient, gone after 30 minutes or when a new code
 * arrives (a resent code replaces the previous one at Moyasar too).
 */
final class Webhook_Verification {

	/**
	 * Transient key.
	 */
	public const KEY = 'stg_moyasar_webhook_verification';

	/**
	 * How long Moyasar accepts the code.
	 */
	public const TTL = 30 * MINUTE_IN_SECONDS;

	/**
	 * Keep a code.
	 *
	 * @param string $code       Code from the event.
	 * @param string $webhook_id Moyasar webhook id.
	 * @param string $mode       Which secret the event matched.
	 * @return bool False when the code is not six digits.
	 */
	public static function store( string $code, string $webhook_id, string $mode ): bool {
		$code = trim( $code );

		if ( ! preg_match( '/^\d{6}$/', $code ) ) {
			return false;
		}

		$webhook_id = preg_match( '/^[A-Za-z0-9-]{1,64}$/', $webhook_id ) ? $webhook_id : '';

		return set_transient(
			self::KEY,
			array(
				'code'       => $code,
				'webhook_id' => $webhook_id,
				'mode'       => Mode::normalise( $mode ),
				'expires'    => time() + self::TTL,
			),
			self::TTL
		);
	}

	/**
	 * The code waiting to be entered, if any.
	 *
	 * @return array{code:string,webhook_id:string,mode:string,expires:int}|null
	 */
	public static function pending(): ?array {
		$value = get_transient( self::KEY );

		if ( ! is_array( $value ) || ! isset( $value['code'] ) || (int) ( $value['expires'] ?? 0 ) < time() ) {
			return null;
		}

		return array(
			'code'       => (string) $value['code'],
			'webhook_id' => (string) ( $value['webhook_id'] ?? '' ),
			'mode'       => (string) ( $value['mode'] ?? '' ),
			'expires'    => (int) $value['expires'],
		);
	}

	/**
	 * Forget the code.
	 *
	 * @return void
	 */
	public static function clear(): void {
		delete_transient( self::KEY );
	}
}
