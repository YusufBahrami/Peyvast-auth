<?php
namespace Peyvast\Auth\Presentation\Rest;
use Peyvast\Auth\Core\Config\Settings;
use Peyvast\Auth\Domain\Security\Guard;
use Peyvast\Auth\Domain\Phone\PhoneNumber;
use Peyvast\Auth\Application\Migration\PhoneMigrationService;
use Peyvast\Auth\Infrastructure\Providers\BalanceService;
defined( 'ABSPATH' ) || exit;
final class AdminSettingsController {
	public static function settings( \WP_REST_Request $request ) {
		if ( $response = RestResponse::require_nonce( $request, 'peyvast_auth_settings' ) ) {
			return $response;
		}
		$raw = $request->get_param( 'peyvast_auth_settings' );
		if ( ! is_array( $raw ) ) {
			$raw = array();
		}
		if ( ! $raw ) {
			return RestResponse::error( 'invalid_request', __( 'No settings were submitted.', 'peyvast-auth' ) );
		}
		update_option( PEYVAST_AUTH_OPTION, Settings::sanitize( $raw ), false );
		self::clear_cache();
		return RestResponse::success(
			array(
				'message'          => __( 'Settings saved successfully.', 'peyvast-auth' ),
				'migration_status' => PhoneMigrationService::status_summary(),
				'balances'         => BalanceService::all(),
			),
			'admin'
		);
	}
	public static function security_blocks( \WP_REST_Request $request ) {
		if ( $response = RestResponse::require_nonce( $request, 'peyvast_auth_settings' ) ) {
			return $response;
		} Guard::clear_all_blocks();
		return RestResponse::success( array( 'message' => __( 'All security blocks and rate-limit counters were cleared.', 'peyvast-auth' ) ), 'admin' ); }
	public static function migrate( \WP_REST_Request $request ) {
		if ( $response = RestResponse::require_nonce( $request, 'peyvast_auth_settings' ) ) {
			return $response;
		} $job = PhoneMigrationService::start();
		return RestResponse::success(
			array(
				'migration'        => $job,
				'migration_status' => PhoneMigrationService::status_summary( $job ),
			),
			'admin'
		); }
	public static function migration_status( \WP_REST_Request $request ) {
		if ( $response = RestResponse::require_nonce( $request, 'peyvast_auth_settings' ) ) {
			return $response;
		}
		$job = PhoneMigrationService::maybe_auto_resume();
		return RestResponse::success( array( 'migration_status' => PhoneMigrationService::status_summary( $job ) ), 'admin' );
	}
	public static function migration_pause( \WP_REST_Request $request ) {
		if ( $response = RestResponse::require_nonce( $request, 'peyvast_auth_settings' ) ) {
			return $response;
		}
		$seconds = absint( $request->get_param( 'duration_seconds' ) );
		$job     = PhoneMigrationService::pause( $seconds );
		return RestResponse::success(
			array(
				'migration'        => $job,
				'migration_status' => PhoneMigrationService::status_summary( $job ),
			),
			'admin'
		);
	}
	public static function migration_resume( \WP_REST_Request $request ) {
		if ( $response = RestResponse::require_nonce( $request, 'peyvast_auth_settings' ) ) {
			return $response;
		}
		$job = PhoneMigrationService::resume();
		return RestResponse::success(
			array(
				'migration'        => $job,
				'migration_status' => PhoneMigrationService::status_summary( $job ),
			),
			'admin'
		);
	}
	public static function migration_cancel( \WP_REST_Request $request ) {
		if ( $response = RestResponse::require_nonce( $request, 'peyvast_auth_settings' ) ) {
			return $response;
		}
		$job = PhoneMigrationService::cancel();
		return RestResponse::success(
			array(
				'migration'        => $job,
				'migration_status' => PhoneMigrationService::status_summary( $job ),
			),
			'admin'
		);
	}
	public static function migration_notice( \WP_REST_Request $request ) {
		if ( $response = RestResponse::require_nonce( $request, 'peyvast_auth_settings' ) ) {
			return $response;
		} PhoneMigrationService::dismiss_notice();
		return RestResponse::success(
			array(
				'dismissed'         => true,
				'migration_status' => PhoneMigrationService::status_summary(),
			),
			'admin'
		); }
	public static function validate_phone_meta( \WP_REST_Request $request ) {
		if ( $response = RestResponse::require_nonce( $request, 'peyvast_auth_settings' ) ) {
			return $response;
		}
		$key = sanitize_text_field( (string) $request->get_param( 'meta_key' ) );
		if ( $key === '' || in_array( $key, array( '_peyvast_auth_phone', '_peyvast_auth_phone_canonical' ), true ) ) {
			return RestResponse::success(
				array(
					'status'        => 'invalid',
					'sample_count'  => 0,
					'valid_count'   => 0,
					'invalid_count' => 0,
				),
				'admin'
			);
		}
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT user_id, meta_value FROM {$wpdb->usermeta} WHERE meta_key = %s AND meta_value <> '' ORDER BY user_id ASC LIMIT 200", $key ) );
		$rows = is_array( $rows ) ? $rows : array();
		if ( count( $rows ) > 20 ) {
			shuffle( $rows );
			$rows = array_slice( $rows, 0, 20 );
		} $valid = 0;
		foreach ( $rows as $row ) {
			if ( PhoneNumber::valid_input( (string) $row->meta_value ) ) {
				++$valid;
			}
		}		$count = count( $rows );
		return RestResponse::success(
			array(
				'status'        => $count > 0 && $valid === $count ? 'valid' : ( $count > 0 && $valid > 0 ? 'partial' : 'invalid' ),
				'sample_count'  => $count,
				'valid_count'   => $valid,
				'invalid_count' => max( 0, $count - $valid ),
			),
			'admin'
		);
	}

	public static function sync_provider_balance( \WP_REST_Request $request ) {
		if ( $response = RestResponse::require_nonce( $request, 'peyvast_auth_settings' ) ) {
			return $response;
		}
		$provider = sanitize_key( (string) $request->get_param( 'provider' ) );
		if ( $provider === '' ) {
			$provider = 'all';
		}
		$result = BalanceService::sync( $provider );
		$synced = (int) ( $result['synced_count'] ?? 0 );
		$failed = (int) ( $result['failed_count'] ?? 0 );
		if ( $synced > 0 && $failed === 0 ) {
			$message = __( 'Account balance synced successfully.', 'peyvast-auth' );
		} elseif ( $synced > 0 && $failed > 0 ) {
			$message = __( 'Account balance sync completed with some errors. Check Operational Logs for details.', 'peyvast-auth' );
		} elseif ( $failed > 0 ) {
			return RestResponse::error( 'balance_sync_failed', __( 'Could not sync account balance. Check provider credentials and Operational Logs.', 'peyvast-auth' ) );
		} else {
			$message = __( 'No configured SMS providers support account balance lookup.', 'peyvast-auth' );
		}
		return RestResponse::success(
			array(
				'message'  => $message,
				'balances' => $result['balances'] ?? array(),
			),
			'admin'
		);
	}
	private static function clear_cache(): void {
		delete_transient( 'peyvast_auth_phone_meta_keys' );
		wp_cache_delete( 'peyvast_auth_phone_meta_keys', 'peyvast_auth' );
		$login_page_id = absint( Settings::get( 'redirect.login_page_id', 0 ) );
		if ( $login_page_id > 0 ) {
			clean_post_cache( $login_page_id );
			if ( function_exists( 'rocket_clean_post' ) ) {
				rocket_clean_post( $login_page_id );
			}
			do_action( 'litespeed_purge_post', $login_page_id );
		}
	}
}
