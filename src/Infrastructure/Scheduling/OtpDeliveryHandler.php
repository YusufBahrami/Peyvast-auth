<?php
namespace Peyvast\Auth\Infrastructure\Scheduling;

use Peyvast\Auth\Infrastructure\Logging\Logger;
use Peyvast\Auth\Infrastructure\Persistence\OtpChallengeStore;
use Peyvast\Auth\Infrastructure\Persistence\OtpDeliveryStore;
use Peyvast\Auth\Infrastructure\Persistence\DatabaseLock;
use Peyvast\Auth\Infrastructure\Providers\ProviderManager;

defined( 'ABSPATH' ) || exit;

/**
 * OTP provider delivery.
 *
 * Two entry points share one implementation:
 *
 * - {@see self::deliver_now()} performs a single delivery attempt inside the
 *   current request. This is the 1.0.1 path for every new user-facing OTP.
 * - {@see self::deliver()} drains already-queued Action Scheduler jobs with
 *   challenge re-validation and bounded retries. New 1.0.1 OTP requests never
 *   enqueue these jobs; they exist so in-flight 1.0.0 transactions stay safe.
 */
final class OtpDeliveryHandler {

	/** Retries are scheduled as `( challenge_id, attempt )` for 0 … MAX_ATTEMPTS - 1. */
	public const MAX_ATTEMPTS    = 3;
	private const RETRY_BASE_SEC = 30;
	private const RETRY_CAP_SEC  = 10 * MINUTE_IN_SECONDS;

	/** Aggregate delivery outcome for a single synchronous attempt. */
	public const STATUS_DELIVERED = 'delivered';
	public const STATUS_FAILED    = 'failed';

	/** Machine-readable reasons, safe for internal logging and error data. */
	public const REASON_DELIVERED        = 'delivered';
	public const REASON_PROVIDER_FAILED  = 'provider_failed';
	public const REASON_CHALLENGE_INVALID = 'challenge_invalid';
	public const REASON_PAYLOAD_INVALID  = 'payload_invalid';
	public const REASON_PAYLOAD_MISSING  = 'payload_missing';
	public const REASON_CHANNELS_MISSING = 'channels_missing';
	public const REASON_LOCK_UNAVAILABLE = 'lock_unavailable';

	/**
	 * Deliver a challenge immediately, inside the current request.
	 *
	 * Exactly one attempt is made; nothing is scheduled and no retry state is
	 * persisted. The caller owns failure cleanup: on a failed result it must
	 * invalidate the challenge and delete the staging row so an undelivered
	 * code can never arrive later.
	 *
	 * @return array{success: bool, status: string, channels: string[], failed: string[], reason: string}
	 */
	public static function deliver_now( string $challenge_id ): array {
		if ( $challenge_id === '' ) {
			return self::result( false, self::REASON_CHALLENGE_INVALID );
		}
		$lock = DatabaseLock::acquire( self::lock_key( $challenge_id ), 5 );
		if ( ! $lock ) {
			return self::result( false, self::REASON_LOCK_UNAVAILABLE );
		}
		try {
			$store   = new OtpChallengeStore();
			$context = self::load_context( $challenge_id, $store );
			if ( is_string( $context ) ) {
				return self::result( false, $context );
			}
			if ( ! is_array( $context ) ) {
				return self::result( false, self::REASON_PAYLOAD_MISSING );
			}
			$channels        = $context['channels'];
			$identifier_type = (string) ( $context['challenge']->identifier_type ?? '' );
			$secondary_email = '';
			$sync_channels   = $channels;

			// Phone OTP treats the optional email copy as non-blocking secondary delivery so SMTP latency never blocks SMS UX.
			if ( in_array( 'sms', $channels, true ) && in_array( 'email', $channels, true ) ) {
				$secondary_email = (string) ( $context['payload']['channels']['email'] ?? '' );
				$sync_channels   = array_values( array_diff( $channels, array( 'email' ) ) );
			}

			$send_context = array(
				'purpose' => (string) $context['challenge']->purpose,
				'user_id' => (int) $context['challenge']->user_id,
				'async'   => false,
			);
			$outcome      = self::send_channels( $context['payload'], $sync_channels, $send_context );

			// If username login failed SMS while email fallback was configured, attempt email synchronously before failing.
			if ( ! self::delivery_satisfied( $identifier_type, $outcome['delivered'] ) && $identifier_type === 'user_login' && $secondary_email !== '' ) {
				$fallback_outcome = self::send_channels( $context['payload'], array( 'email' ), $send_context );
				$outcome['delivered'] = array_values( array_unique( array_merge( $outcome['delivered'], $fallback_outcome['delivered'] ) ) );
				$outcome['failed']    = array_values( array_unique( array_merge( $outcome['failed'], $fallback_outcome['failed'] ) ) );
				$secondary_email      = '';
			}

			if ( self::delivery_satisfied( $identifier_type, $outcome['delivered'] ) ) {
				$secondary_queued = false;
				if ( $secondary_email !== '' && self::queue_secondary_email( $challenge_id, $context['payload']['otp'], $secondary_email ) ) {
					$secondary_queued = true;
				} else {
					OtpDeliveryStore::delete( $challenge_id );
				}
				if ( $secondary_queued || $outcome['failed'] || count( $outcome['delivered'] ) < count( $channels ) ) {
					$store->update_channels( $challenge_id, $outcome['delivered'] );
				}
				Logger::notice(
					'provider',
					'otp_delivery_completed',
					$secondary_queued
						? 'Primary OTP delivery completed during the request; secondary email copy queued asynchronously.'
						: ( $outcome['failed']
							? 'Primary OTP delivery completed during the request; secondary channel delivery failed.'
							: 'OTP delivery completed during the request.' ),
					array(
						'channels'         => $outcome['delivered'],
						'secondary_queued' => $secondary_queued,
						'secondary_failed' => $outcome['failed'],
						'challenge_id'     => substr( $challenge_id, 0, 8 ),
						'sync'             => true,
					),
					(int) $context['challenge']->user_id
				);
				return self::result( true, self::REASON_DELIVERED, $outcome['delivered'], $outcome['failed'] );
			}

			// No background retry: a code reported as failed must never arrive later.
			Logger::error(
				'provider',
				'otp_delivery_failed',
				'OTP delivery failed during the request; the challenge was invalidated.',
				array(
					'challenge_id' => substr( $challenge_id, 0, 8 ),
					'failed'       => $outcome['failed'],
					'sync'         => true,
				),
				(int) $context['challenge']->user_id
			);
			return self::result( false, self::REASON_PROVIDER_FAILED, $outcome['delivered'], $outcome['failed'] );
		} finally {
			$lock->release();
		}
	}

	/**
	 * Async delivery of an already-queued payload with bounded retries.
	 *
	 * Retained for Action Scheduler jobs created before 1.0.1. Each execution
	 * re-validates the challenge, so invalidated, replaced, expired, or consumed
	 * challenges are never delivered and duplicate executions are no-ops.
	 *
	 * @param string $challenge_id Challenge to deliver.
	 * @param int    $attempt      Zero-based delivery attempt.
	 */
	public static function deliver( string $challenge_id = '', int $attempt = 0 ): void {
		if ( $challenge_id === '' ) {
			return;
		}
		$attempt  = max( 0, (int) $attempt );
		$store = new OtpChallengeStore();
		$lock  = DatabaseLock::acquire( self::lock_key( $challenge_id ), 5 );
		if ( ! $lock ) return;
		try {
			$context = self::load_context( $challenge_id, $store );
			if ( null === $context ) {
				// No payload (already delivered or cleaned): duplicate runs are no-ops.
				return;
			}
			if ( is_string( $context ) ) {
				// A queued delivery that can never succeed is discarded, never retried forever.
				OtpDeliveryStore::delete( $challenge_id );
				return;
			}

		$challenge = $context['challenge'];
		$channels  = $context['channels'];

		// Every configured channel is mandatory; only failed channels are retried.
		$outcome = self::send_channels(
			$context['payload'],
			$channels,
			array(
				'purpose' => (string) $challenge->purpose,
				'user_id' => (int) $challenge->user_id,
				'async'   => true,
			)
		);
		$failed   = $outcome['failed'];

		if ( ! $failed ) {
			OtpDeliveryStore::delete( $challenge_id );
			Logger::notice(
				'provider',
				'otp_delivery_completed',
				'Queued OTP delivery completed.',
				array(
					'channels'     => $channels,
					'challenge_id' => substr( $challenge_id, 0, 8 ),
				),
				(int) $challenge->user_id
			);
			return;
		}

		OtpDeliveryStore::mark_attempt( $challenge_id );
		if ( $attempt >= self::MAX_ATTEMPTS - 1 ) {
			// Final attempt: a code that never reached every channel must not remain usable.
			$store->invalidate_locked( $challenge_id );
			OtpDeliveryStore::delete( $challenge_id );
			Logger::error(
				'provider',
				'otp_delivery_failed',
				'Queued OTP delivery permanently failed; the challenge was invalidated.',
				array(
					'challenge_id' => substr( $challenge_id, 0, 8 ),
					'attempts'     => $attempt + 1,
					'failed'       => $failed,
				),
				(int) $challenge->user_id
			);
			return;
		}

		// Partial success: keep only the failed channels so delivered ones are not resent.
		$remaining = array();
		foreach ( $failed as $channel ) {
			$remaining[ $channel ] = (string) ( $context['payload']['channels'][ $channel ] ?? '' );
		}
		if ( ! OtpDeliveryStore::rewrite( $challenge_id, $context['payload']['otp'], $remaining ) ) {
			$store->invalidate_locked( $challenge_id );
			OtpDeliveryStore::delete( $challenge_id );
			Logger::error( 'provider', 'otp_delivery_state_update_failed', 'OTP delivery state could not be persisted after partial delivery; the challenge was invalidated.', array( 'challenge_id' => substr( $challenge_id, 0, 8 ) ), (int) $challenge->user_id );
			return;
		}
		if ( Scheduler::schedule_single( Scheduler::HOOK_DELIVER_OTP, array( $challenge_id, $attempt + 1 ), self::backoff( $attempt ), true ) <= 0 ) {
			$store->invalidate_locked( $challenge_id );
			OtpDeliveryStore::delete( $challenge_id );
			Logger::error( 'provider', 'otp_delivery_retry_schedule_failed', 'OTP delivery retry could not be scheduled; the challenge was invalidated.', array( 'challenge_id' => substr( $challenge_id, 0, 8 ) ), (int) $challenge->user_id );
			return;
		}
		Logger::notice(
			'provider',
			'otp_delivery_partial_retry',
			'Some OTP delivery channels failed; a retry for the remaining channels was scheduled.',
			array(
				'channels'     => $failed,
				'challenge_id' => substr( $challenge_id, 0, 8 ),
			),
			(int) $challenge->user_id
		);
		} finally {
			$lock->release();
		}
	}

	/**
	 * Load and validate a deliverable challenge/payload pair.
	 *
	 * Must be called while holding the per-challenge lock.
	 *
	 * @return array{challenge: object, payload: array, channels: string[]}|string|null
	 *         Delivery context, a failure reason constant, or null when there is
	 *         nothing queued to deliver.
	 */
	private static function load_context( string $challenge_id, OtpChallengeStore $store ) {
		$challenge = $store->find_challenge( $challenge_id );
		$delivery  = OtpDeliveryStore::row( $challenge_id );
		if ( ! $delivery ) {
			return null;
		}

		// Never deliver for a challenge that is no longer the live one.
		if ( ! $challenge || ! empty( $challenge->consumed_at ) || ! empty( $challenge->verified_at ) || strtotime( (string) $challenge->expires_at ) <= time() ) {
			Logger::notice(
				'provider',
				'otp_delivery_cancelled',
				'An OTP delivery was cancelled because the challenge is no longer valid.',
				array( 'challenge_id' => substr( $challenge_id, 0, 8 ) ),
				(int) ( $challenge->user_id ?? 0 )
			);
			return self::REASON_CHALLENGE_INVALID;
		}

		$payload = OtpDeliveryStore::payload_from_row( $delivery );
		if ( null === $payload || $payload['otp'] === '' ) {
			// Undecryptable payload: drop it rather than resend blind.
			Logger::error(
				'provider',
				'otp_delivery_payload_invalid',
				'OTP delivery payload could not be decrypted; the delivery was discarded.',
				array( 'challenge_id' => substr( $challenge_id, 0, 8 ) ),
				(int) $challenge->user_id
			);
			return self::REASON_PAYLOAD_INVALID;
		}

		$channels = array_values( array_filter( array_map( 'strval', array_keys( $payload['channels'] ) ) ) );
		if ( ! $channels ) {
			return self::REASON_CHANNELS_MISSING;
		}

		return array(
			'challenge' => $challenge,
			'payload'   => $payload,
			'channels'  => $channels,
		);
	}

	/**
	 * Send the payload through the existing provider abstraction, one channel
	 * at a time. All configured channels are mandatory.
	 *
	 * @return array{delivered: string[], failed: string[]}
	 */
	private static function send_channels( array $payload, array $channels, array $context ): array {
		$delivered = array();
		$failed    = array();
		foreach ( $channels as $channel ) {
			$recipient = (string) ( $payload['channels'][ $channel ] ?? '' );
			if ( $recipient === '' ) {
				$failed[] = $channel;
				continue;
			}
			$result = $channel === 'sms'
				? ProviderManager::send_sms( $recipient, $payload['otp'], $context )
				: ProviderManager::send_email( $recipient, $payload['otp'], $context );
			if ( $result->success ) {
				$delivered[] = $channel;
			} else {
				$failed[] = $channel;
			}
		}
		return array(
			'delivered' => $delivered,
			'failed'    => $failed,
		);
	}

	/**
	 * Async secondary email copy delivery (never blocks or invalidates the primary SMS challenge).
	 *
	 * Reads the OTP from encrypted staging so plaintext codes never enter Action Scheduler arguments,
	 * and shares the originating request_id so SMS and email provider logs stay on the same timeline.
	 */
	public static function deliver_secondary_email( string $challenge_id = '', string $request_id = '' ): void {
		if ( $challenge_id === '' ) {
			return;
		}
		$lock = DatabaseLock::acquire( self::lock_key( $challenge_id ), 5 );
		if ( ! $lock ) {
			return;
		}
		try {
			$context = self::load_context( $challenge_id, new OtpChallengeStore() );
			if ( null === $context || is_string( $context ) ) {
				OtpDeliveryStore::delete( $challenge_id );
				return;
			}
			$email = (string) ( $context['payload']['channels']['email'] ?? '' );
			$otp   = (string) ( $context['payload']['otp'] ?? '' );
			OtpDeliveryStore::delete( $challenge_id );
			if ( $email === '' || $otp === '' ) {
				return;
			}
			$result = ProviderManager::send_email(
				$email,
				$otp,
				array(
					'purpose'    => (string) $context['challenge']->purpose,
					'user_id'    => (int) $context['challenge']->user_id,
					'request_id' => sanitize_text_field( $request_id ),
					'async'      => true,
					'secondary'  => true,
				)
			);
			if ( $result->success ) {
				Logger::notice(
					'provider',
					'otp_secondary_email_completed',
					'Secondary OTP email copy delivered asynchronously.',
					array(
						'challenge_id' => substr( $challenge_id, 0, 8 ),
					),
					(int) $context['challenge']->user_id,
					'WordPress',
					sanitize_text_field( $request_id )
				);
			}
		} finally {
			$lock->release();
		}
	}

	private static function queue_secondary_email( string $challenge_id, string $otp, string $email ): bool {
		if ( $challenge_id === '' || $otp === '' || $email === '' ) {
			return false;
		}
		if ( ! OtpDeliveryStore::rewrite( $challenge_id, $otp, array( 'email' => $email ) ) ) {
			return false;
		}
		if ( Scheduler::schedule_async( Scheduler::HOOK_DELIVER_EMAIL_COPY, array( $challenge_id, Logger::request_id() ), true, 12 ) <= 0 ) {
			Logger::warning(
				'provider',
				'otp_secondary_email_schedule_failed',
				'Secondary OTP email copy could not be queued asynchronously; primary SMS remains valid.',
				array( 'challenge_id' => substr( $challenge_id, 0, 8 ) )
			);
			return false;
		}
		return true;
	}

	/**
	 * Determine whether the primary delivery requirement was satisfied.
	 *
	 * Phone identifiers require SMS (email copy is secondary and best-effort);
	 * email identifiers require email; username logins require at least one channel.
	 */
	private static function delivery_satisfied( string $identifier_type, array $delivered ): bool {
		if ( empty( $delivered ) ) {
			return false;
		}
		if ( $identifier_type === 'phone' ) {
			return in_array( 'sms', $delivered, true );
		}
		if ( $identifier_type === 'email' ) {
			return in_array( 'email', $delivered, true );
		}
		return true;
	}

	/** Shared per-challenge lifecycle lock key (delivery and verification agree). */
	private static function lock_key( string $challenge_id ): string {
		return 'otp-challenge:' . hash( 'sha256', $challenge_id );
	}

	private static function result( bool $success, string $reason, array $delivered = array(), array $failed = array() ): array {
		return array(
			'success'  => $success,
			'status'   => $success ? self::STATUS_DELIVERED : self::STATUS_FAILED,
			'channels' => array_values( $delivered ),
			'failed'   => array_values( $failed ),
			'reason'   => $reason,
		);
	}

	/** Exponential backoff capped at 10 minutes: 30s, 1m, 2m, 4m, ... */
	private static function backoff( int $attempt ): int {
		return min( self::RETRY_CAP_SEC, self::RETRY_BASE_SEC * ( 2 ** max( 0, $attempt ) ) );
	}
}
