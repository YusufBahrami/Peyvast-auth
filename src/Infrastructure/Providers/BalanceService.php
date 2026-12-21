<?php
namespace Peyvast\Auth\Infrastructure\Providers;

use Peyvast\Auth\Core\Config\Settings;

defined( 'ABSPATH' ) || exit;

/** Manages SMS provider account balance capability metadata, live sync, and cached snapshots. */
final class BalanceService {
	public const OPTION = 'peyvast_auth_provider_balances';

	/** Ordered provider catalog for UI presentation and capability enforcement. */
	private const PROVIDERS = array(
		'farazsms'                  => array(
			'label'     => 'FarazSMS',
			'supported' => true,
		),
		'kavenegar'                 => array(
			'label'     => 'Kavenegar',
			'supported' => true,
		),
		'smsir'                     => array(
			'label'     => 'SMS.ir',
			'supported' => true,
		),
		'ippanel'                   => array(
			'label'     => 'IPPanel',
			'supported' => true,
		),
		'ippanel_username_password' => array(
			'label'     => 'IPPanel username/password',
			'supported' => true,
		),
		'melipayamak'               => array(
			'label'     => 'Melipayamak',
			'supported' => true,
		),
		'msgway'                    => array(
			'label'     => 'Msgway',
			'supported' => false,
		),
	);

	public static function supports_balance( string $id ): bool {
		return ! empty( self::PROVIDERS[ $id ]['supported'] );
	}

	public static function is_configured( string $id, ?array $settings = null ): bool {
		$settings    = is_array( $settings ) ? $settings : Settings::all();
		$credentials = $settings['providers']['sms_credentials'][ $id ] ?? array();
		if ( ! is_array( $credentials ) ) {
			return false;
		}
		if ( in_array( $id, array( 'melipayamak', 'ippanel_username_password' ), true ) ) {
			return ! empty( $credentials['username'] ) && ! empty( $credentials['password'] );
		}
		return ! empty( $credentials['api_key'] );
	}

	/** Return normalized account balance view models keyed by provider ID. */
	public static function all(): array {
		$settings  = Settings::all();
		$active_id = (string) ( $settings['providers']['sms']['active'] ?? 'none' );
		$stored    = get_option( self::OPTION, array() );
		$stored    = is_array( $stored ) ? $stored : array();
		$out       = array();

		foreach ( self::PROVIDERS as $id => $meta ) {
			$supported  = ! empty( $meta['supported'] );
			$configured = self::is_configured( $id, $settings );
			$entry      = is_array( $stored[ $id ] ?? null ) ? $stored[ $id ] : array();
			$status     = 'not_synced';
			$balance    = null;
			$unit       = '';
			$synced_at  = (int) ( $entry['synced_at'] ?? 0 );
			$message    = '';

			if ( ! $supported ) {
				$status  = 'unsupported';
				$message = __( 'Balance API is not available in public provider docs.', 'peyvast-auth' );
			} elseif ( ! $configured ) {
				$status  = 'not_configured';
				$message = __( 'Configure provider credentials to check balance.', 'peyvast-auth' );
			} elseif ( (string) ( $entry['status'] ?? '' ) === 'ok' && isset( $entry['balance'] ) && is_numeric( $entry['balance'] ) ) {
				$status  = 'ok';
				$balance = (float) $entry['balance'];
				$unit    = sanitize_key( (string) ( $entry['unit'] ?? '' ) );
			} elseif ( (string) ( $entry['status'] ?? '' ) === 'error' ) {
				$status  = 'error';
				$message = (string) ( $entry['message'] ?? __( 'Balance sync failed.', 'peyvast-auth' ) );
			}

			$out[ $id ] = array(
				'id'                  => $id,
				'label'               => self::translated_label( $id ),
				'active'              => $active_id === $id,
				'configured'          => $configured,
				'supported'           => $supported,
				'status'              => $status,
				'balance'             => $balance,
				'formatted_balance'   => $balance !== null ? self::format_balance( $balance ) : '',
				'unit'                => $unit,
				'unit_label'          => self::unit_label( $unit ),
				'synced_at'           => $synced_at,
				'synced_at_formatted' => $synced_at > 0 ? self::format_timestamp( $synced_at ) : '',
				'message'             => $message,
			);
		}

		return $out;
	}

	/** Sync one balance-capable SMS provider or all configured supported providers. */
	public static function sync( string $target = 'all' ): array {
		$target   = sanitize_key( $target );
		$settings = Settings::all();
		$stored   = get_option( self::OPTION, array() );
		$stored   = is_array( $stored ) ? $stored : array();
		$targets  = $target === '' || $target === 'all' ? array_keys( self::PROVIDERS ) : array( $target );

		$synced_count = 0;
		$failed_count = 0;
		$single       = $target !== '' && $target !== 'all';

		foreach ( $targets as $id ) {
			if ( ! isset( self::PROVIDERS[ $id ] ) ) {
				continue;
			}
			if ( ! self::supports_balance( $id ) ) {
				if ( $single ) {
					$failed_count++;
				}
				continue;
			}
			if ( ! self::is_configured( $id, $settings ) ) {
				unset( $stored[ $id ] );
				if ( $single ) {
					$failed_count++;
				}
				continue;
			}

			$result = ProviderManager::get_balance( $id );
			if ( $result->success && isset( $result->meta['balance'] ) && is_numeric( $result->meta['balance'] ) ) {
				$stored[ $id ] = array(
					'status'    => 'ok',
					'balance'   => (float) $result->meta['balance'],
					'unit'      => sanitize_key( (string) ( $result->meta['unit'] ?? '' ) ),
					'synced_at' => time(),
					'message'   => '',
				);
				$synced_count++;
			} else {
				$stored[ $id ] = array(
					'status'    => 'error',
					'balance'   => null,
					'unit'      => '',
					'synced_at' => time(),
					'message'   => __( 'Could not retrieve balance. Check Operational Logs for details.', 'peyvast-auth' ),
				);
				$failed_count++;
			}
		}

		if ( false === get_option( self::OPTION, false ) ) {
			add_option( self::OPTION, $stored, '', false );
		} else {
			update_option( self::OPTION, $stored, false );
		}

		return array(
			'balances'     => self::all(),
			'synced_count' => $synced_count,
			'failed_count' => $failed_count,
		);
	}

	private static function translated_label( string $id ): string {
		switch ( $id ) {
			case 'farazsms':
				return __( 'FarazSMS', 'peyvast-auth' );
			case 'kavenegar':
				return __( 'Kavenegar', 'peyvast-auth' );
			case 'smsir':
				return __( 'SMS.ir', 'peyvast-auth' );
			case 'ippanel':
				return __( 'IPPanel', 'peyvast-auth' );
			case 'ippanel_username_password':
				return __( 'IPPanel username/password', 'peyvast-auth' );
			case 'melipayamak':
				return __( 'Melipayamak', 'peyvast-auth' );
			case 'msgway':
				return __( 'Msgway', 'peyvast-auth' );
			default:
				return $id;
		}
	}

	private static function unit_label( string $unit ): string {
		if ( $unit === 'rial' ) {
			return __( 'Rials', 'peyvast-auth' );
		}
		return '';
	}

	private static function format_balance( float $amount ): string {
		$has_fraction = abs( $amount - floor( $amount ) ) >= 0.005;
		return number_format_i18n( $amount, $has_fraction ? 2 : 0 );
	}

	private static function format_timestamp( int $timestamp ): string {
		$format = trim( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) );
		return wp_date( $format ?: 'Y-m-d H:i', $timestamp );
	}
}
