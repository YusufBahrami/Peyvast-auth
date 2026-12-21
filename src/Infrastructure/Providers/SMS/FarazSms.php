<?php
namespace Peyvast\Auth\Infrastructure\Providers\SMS;

use Peyvast\Auth\Core\Config\Settings;
use Peyvast\Auth\Domain\Phone\PhoneNumber;
use Peyvast\Auth\Infrastructure\Providers\BalanceProviderInterface;
use Peyvast\Auth\Infrastructure\Providers\ProviderInterface;
use Peyvast\Auth\Infrastructure\Providers\ProviderManager;
use Peyvast\Auth\Infrastructure\Providers\ProviderResult;

defined( 'ABSPATH' ) || exit;

/** FarazSMS (IranPayamak) pattern-based OTP provider adapter (`POST /ws/v1/sms/pattern`). */
final class FarazSms implements ProviderInterface, BalanceProviderInterface {
	public function id(): string {
		return 'farazsms';
	}

	public function send( string $recipient, string $otp, array $context = array() ): ProviderResult {
		$c = Settings::get( 'providers.sms_credentials.farazsms', array() );
		if ( empty( $c['api_key'] ) || empty( $c['pattern_code'] ) || empty( $c['line_number'] ) ) {
			return new ProviderResult( false, $this->id(), 'Not configured' );
		}

		$phone          = PhoneNumber::storage_value( PhoneNumber::canonical_value( $recipient ), 'leading_zero' );
		$parameter_name = (string) ( ! empty( $c['parameter_name'] ) ? $c['parameter_name'] : 'code' );

		$payload = array(
			'code'          => (string) $c['pattern_code'],
			'recipient'     => $phone,
			'line_number'   => (string) $c['line_number'],
			'number_format' => 'english',
			'attributes'    => array( $parameter_name => (string) $otp ),
		);

		$request_url     = 'https://api.iranpayamak.com/ws/v1/sms/pattern';
		$request_headers = array(
			'Content-Type' => 'application/json',
			'Accept'       => 'application/json',
			'Api-Key'      => (string) $c['api_key'],
		);

		$safe_headers            = $request_headers;
		$safe_headers['Api-Key'] = '[redacted]';
		$safe_payload            = $payload;
		$safe_payload['attributes'] = array( $parameter_name => '[redacted]' );

		$response = ProviderManager::http_post(
			$request_url,
			array(
				'headers' => $request_headers,
				'body'    => wp_json_encode( $payload ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return new ProviderResult(
				false,
				$this->id(),
				'HTTP request failed',
				array(
					'request'         => array(
						'method'  => 'POST',
						'url'     => $request_url,
						'headers' => $safe_headers,
						'body'    => $safe_payload,
					),
					'transport_error' => array(
						'code'    => $response->get_error_code(),
						'message' => $response->get_error_message(),
					),
				)
			);
		}

		$status  = wp_remote_retrieve_response_code( $response );
		$body    = wp_remote_retrieve_body( $response );
		$json    = json_decode( $body, true );
		$success = $status >= 200
			&& $status < 300
			&& is_array( $json )
			&& strtolower( (string) ( $json['status'] ?? '' ) ) === 'success';

		return new ProviderResult(
			$success,
			$this->id(),
			$success ? '' : 'Provider rejected request',
			array(
				'request'          => array(
					'method'  => 'POST',
					'url'     => $request_url,
					'headers' => $safe_headers,
					'body'    => $safe_payload,
				),
				'response'         => array( 'http_status' => $status ),
				'http_status'      => $status,
				'provider_code'    => is_array( $json ) ? ( $json['data']['id'] ?? $json['status'] ?? null ) : null,
				'provider_message' => is_array( $json ) && isset( $json['message'] ) ? sanitize_text_field( (string) $json['message'] ) : null,
				'response_length'  => strlen( $body ),
				'response_hash'    => hash( 'sha256', $body ),
			)
		);
	}

	public function balance(): ProviderResult {
		$c = Settings::get( 'providers.sms_credentials.farazsms', array() );
		if ( empty( $c['api_key'] ) ) {
			return new ProviderResult( false, $this->id(), 'Not configured' );
		}

		$request_url     = 'https://api.iranpayamak.com/ws/v1/account/balance';
		$request_headers = array(
			'Accept'  => 'application/json',
			'Api-Key' => (string) $c['api_key'],
		);
		$safe_headers            = $request_headers;
		$safe_headers['Api-Key'] = '[redacted]';

		$response = ProviderManager::http_get(
			$request_url,
			array(
				'headers' => $request_headers,
			)
		);
		if ( is_wp_error( $response ) ) {
			return new ProviderResult(
				false,
				$this->id(),
				'HTTP request failed',
				array(
					'request'         => array(
						'method'  => 'GET',
						'url'     => $request_url,
						'headers' => $safe_headers,
					),
					'transport_error' => array(
						'code'    => $response->get_error_code(),
						'message' => $response->get_error_message(),
					),
				)
			);
		}

		$status      = wp_remote_retrieve_response_code( $response );
		$body        = wp_remote_retrieve_body( $response );
		$json        = json_decode( $body, true );
		$raw_balance = is_array( $json ) ? ( $json['data']['balance'] ?? $json['data']['credit'] ?? null ) : null;
		$success     = $status >= 200
			&& $status < 300
			&& is_array( $json )
			&& strtolower( (string) ( $json['status'] ?? '' ) ) === 'success'
			&& is_numeric( $raw_balance );

		return new ProviderResult(
			$success,
			$this->id(),
			$success ? '' : 'Provider rejected request',
			array(
				'request'          => array(
					'method'  => 'GET',
					'url'     => $request_url,
					'headers' => $safe_headers,
				),
				'response'         => array( 'http_status' => $status ),
				'http_status'      => $status,
				'balance'          => $success ? (float) $raw_balance : null,
				'unit'             => '',
				'provider_code'    => is_array( $json ) ? ( $json['status'] ?? null ) : null,
				'provider_message' => is_array( $json ) && isset( $json['message'] ) && is_scalar( $json['message'] ) ? sanitize_text_field( (string) $json['message'] ) : null,
				'response_length'  => strlen( $body ),
				'response_hash'    => hash( 'sha256', $body ),
			)
		);
	}
}
