<?php
/**
 * A daily watch on Moyasar's payment form files.
 *
 * @package STG\Moyasar
 */

declare( strict_types = 1 );

namespace STG\Moyasar;

use STG\Moyasar\Support\Log;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Compares Moyasar's form script and stylesheet with the bytes this site
 * pinned, once a day.
 *
 * ## Why a watch and not Subresource Integrity
 *
 * The card fields Moyasar's form draws are ordinary inputs in the checkout
 * page, so whoever controls `moyasar.js` can read card numbers. The browser
 * fix for that is an `integrity` attribute, but it only works on a CORS
 * request, and `cdn.moyasar.com` sends no `Access-Control-Allow-Origin`
 * (checked 1 Dec 2026): with `integrity` set, every browser would refuse the
 * script and the checkout would show its "could not be loaded" message.
 * Serving a copy from this site would allow it, but the file is Moyasar's and
 * that is a decision for the owner, not for this class.
 *
 * So this class detects instead of blocking. A versioned file should never
 * change; if it does, either Moyasar republished it or somebody replaced it,
 * and a person needs to know before more cards are typed into it. It never
 * blocks the checkout: a false alarm that stopped payments would cost more
 * than the minutes it takes an administrator to ask Moyasar.
 *
 * An alert stays up until a later check comes back clean; an unreachable CDN
 * proves nothing either way and leaves the last answer in place.
 */
final class Form_Integrity {

	/** The one pinned form version. Changing it means updating HASHES too. */
	public const VERSION = '1.19.0';

	/** Daily cron hook. */
	public const HOOK = 'stg_moyasar_form_integrity';

	/** Last result. Not autoloaded. */
	public const OPTION = 'stg_moyasar_form_integrity';

	/** Largest download accepted (bytes). */
	private const MAX_BYTES = 1048576;

	/**
	 * SHA-384 of the pinned files, from cdn.moyasar.com on 1 Dec 2026.
	 */
	private const HASHES = array(
		'js'  => 'sha384-W+5+fmNv1e94+gxesIQyRm0c5XROMhJmYmVRZnZr7p0TAfiNntM/BtgSa9Z6u13e',
		'css' => 'sha384-YYG6w9JtIRVcbNTQ+VoJmTECoFMp4J5Ef9B4+NTbFeW4FIyM8UrTaf2mCznUd7Ry',
	);

	/**
	 * The pinned URL of one file.
	 *
	 * @param string $type 'js' or 'css'.
	 * @return string
	 */
	public static function url( string $type ): string {
		return 'https://cdn.moyasar.com/mpf/' . self::VERSION . '/moyasar.' . ( 'css' === $type ? 'css' : 'js' );
	}

	/**
	 * Whether bytes match an SRI-style `sha384-…` value.
	 *
	 * @param string $body Bytes.
	 * @param string $sri  Expected value.
	 * @return bool
	 */
	public static function matches( string $body, string $sri ): bool {
		if ( ! str_starts_with( $sri, 'sha384-' ) ) {
			return false;
		}

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- SRI digests are base64 by definition.
		return hash_equals( substr( $sri, 7 ), base64_encode( hash( 'sha384', $body, true ) ) );
	}

	/**
	 * Fetch both files and compare them with the pinned hashes.
	 *
	 * @return array{status: string, checked_at: int, changed: string[], alert: bool}
	 */
	public static function check(): array {
		$previous    = self::last();
		$changed     = array();
		$unreachable = false;

		// Both files every time: one that cannot be fetched must not hide a
		// change already seen in the other (review, 1 Dec 2026).
		foreach ( self::HASHES as $type => $sri ) {
			$response = wp_remote_get(
				self::url( $type ),
				array(
					'timeout'             => 15,
					'sslverify'           => true,
					// The real files are about 100 KB; a larger answer is wrong anyway.
					'limit_response_size' => self::MAX_BYTES,
				)
			);

			if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
				$unreachable = true;
				continue;
			}

			if ( ! self::matches( (string) wp_remote_retrieve_body( $response ), $sri ) ) {
				$changed[] = 'moyasar.' . $type;
			}
		}

		if ( $changed ) {
			$result = array(
				'status'     => 'mismatch',
				'checked_at' => time(),
				'changed'    => $changed,
				'alert'      => true,
				'version'    => self::VERSION,
			);
		} elseif ( $unreachable ) {
			// Proves nothing: keep whatever the last real answer was.
			$result = array(
				'status'     => 'unreachable',
				'checked_at' => time(),
				'changed'    => self::alert() ? (array) ( $previous['changed'] ?? array() ) : array(),
				'alert'      => self::alert(),
				'version'    => self::VERSION,
			);
		} else {
			$result = array(
				'status'     => 'ok',
				'checked_at' => time(),
				'changed'    => array(),
				'alert'      => false,
				'version'    => self::VERSION,
			);
		}

		if ( $changed && ! self::alert() ) {
			Log::critical(
				'Moyasar\'s payment form files no longer match the version this site pinned. Ask Moyasar whether they republished them before taking more payments.',
				array(
					'version' => self::VERSION,
					'files'   => implode( ',', $changed ),
				)
			);
		}

		update_option( self::OPTION, $result, false );

		return $result;
	}

	/**
	 * Cron handler. Nothing to watch while the local fake client runs.
	 *
	 * @return void
	 */
	public static function run(): void {
		if ( Mode::fake_installed() ) {
			return;
		}

		self::check();
	}

	/**
	 * The last stored result.
	 *
	 * @return array<string, mixed>
	 */
	public static function last(): array {
		$stored = get_option( self::OPTION, array() );

		return is_array( $stored ) ? $stored : array();
	}

	/**
	 * Whether the last real answer, for this pinned version, was a mismatch.
	 *
	 * @return bool
	 */
	public static function alert(): bool {
		$last = self::last();

		// A result about another pinned version says nothing about this one.
		return ! empty( $last['alert'] ) && self::VERSION === ( $last['version'] ?? '' );
	}
}
