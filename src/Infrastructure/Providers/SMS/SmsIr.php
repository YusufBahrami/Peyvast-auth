<?php
namespace Peyvast\Auth\Infrastructure\Providers\SMS;

use Peyvast\Auth\Domain\Phone\PhoneNumber;
use Peyvast\Auth\Core\Config\Settings;
use Peyvast\Auth\Infrastructure\Providers\BalanceProviderInterface;
use Peyvast\Auth\Infrastructure\Providers\ProviderInterface;
use Peyvast\Auth\Infrastructure\Providers\ProviderManager;
use Peyvast\Auth\Infrastructure\Providers\ProviderResult;

defined( 'ABSPATH' ) || exit;

final class SmsIr implements ProviderInterface, BalanceProviderInterface {
	public function id(): string {
		return 'smsir'; }
	public function send( string $recipient, string $otp, array $context = array() ): ProviderResult {
		$c = Settings::get( 'providers.sms_credentials.smsir', array() );
		if ( empty( $c['api_key'] ) || empty( $c['template_id'] ) ) {
			return new ProviderResult( false, $this->id(), 'Not configured' );
		}
		$body            = array(
			'mobile'     => PhoneNumber::storage_value( PhoneNumber::canonical_value( $recipient ), 'leading_zero' ),
			'templateId' => (int) $c['template_id'],
			'parameters' => array(
				array(
					'name'  => (string) ( $c['parameter_name'] ?: 'Code' ),
					'value' => (string) $otp,
				),
			),
		);
		$request_url     = 'https://api.sms.ir/v1/send/verify';
		$request_headers = array(
			'Content-Type' => 'application/json',
			'Accept'       => 'application/json',
			'x-api-key'    => $c['api_key'],
		);
		$safe_headers    = $request_headers;
		$safe_headers['x-api-key'] = '[redacted]';
		$safe_body       = $body;
		$safe_body['parameters'] = array( array( 'name' => $c['parameter_name'] ?: 'Code', 'value' => '[redacted]' ) );
		$r               = ProviderManager::http_post(
			$request_url,
			array(
				'headers' => $request_headers,
				'body'    => wp_json_encode( $body ),
			)
		);
		if ( is_wp_error( $r ) ) {
			return new ProviderResult(
				false,
				$this->id(),
				'HTTP request failed',
				array(
					'request'         => array(
						'method'  => 'POST',
						'url'     => $request_url,
						'headers' => $safe_headers,
						'body'    => $safe_body,
					),
					'transport_error' => array(
						'code'    => $r->get_error_code(),
						'message' => $r->get_error_message(),
					),
				)
			);
		}
		$status           = wp_remote_retrieve_response_code( $r );
		$raw              = wp_remote_retrieve_body( $r );
		$json             = json_decode( $raw, true );
		$success          = false;
		if ( $status >= 200 && $status < 300 && is_array( $json ) ) {
			$success = ( isset( $json['isSuccessful'] ) && $json['isSuccessful'] === true ) || ( isset( $json['status'] ) && (int) $json['status'] === 1 ); }
		return new ProviderResult(
			(bool) $success,
			$this->id(),
			$success ? '' : 'Provider rejected request',
			array(
				'request'          => array(
					'method'  => 'POST',
					'url'     => $request_url,
					'headers' => $safe_headers,
					'body'    => $safe_body,
				),
				'response'         => array( 'http_status' => $status ),
				'http_status'      => $status,
				'provider_code'    => $json['status'] ?? $json['code'] ?? null,
				'provider_message' => isset( $json['message'] ) ? sanitize_text_field( (string) $json['message'] ) : null,
				'response_length'  => strlen( $raw ),
				'response_hash'    => hash( 'sha256', $raw ),
			)
		);
	}

	public function balance(): ProviderResult {
		$c = Settings::get( 'providers.sms_credentials.smsir', array() );
		if ( empty( $c['api_key'] ) ) {
			return new ProviderResult( false, $this->id(), 'Not configured' );
		}
		$request_url     = 'https://api.sms.ir/v1/credit';
		$request_headers = array(
			'Accept'    => 'application/json',
			'x-api-key' => (string) $c['api_key'],
		);
		$safe_headers              = $request_headers;
		$safe_headers['x-api-key'] = '[redacted]';
		$r                         = ProviderManager::http_get(
			$request_url,
			array(
				'headers' => $request_headers,
			)
		);
		if ( is_wp_error( $r ) ) {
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
						'code'    => $r->get_error_code(),
						'message' => $r->get_error_message(),
					),
				)
			);
		}
		$status      = wp_remote_retrieve_response_code( $r );
		$raw         = wp_remote_retrieve_body( $r );
		$json        = json_decode( $raw, true );
		$raw_balance = is_array( $json ) ? ( is_numeric( $json['data'] ?? null ) ? $json['data'] : ( $json['data']['credit'] ?? null ) ) : null;
		$success     = $status >= 200
			&& $status < 300
			&& is_array( $json )
			&& ( ( isset( $json['isSuccessful'] ) && $json['isSuccessful'] === true ) || ( isset( $json['status'] ) && (int) $json['status'] === 1 ) )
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
				'provider_code'    => is_array( $json ) ? ( $json['status'] ?? $json['code'] ?? null ) : null,
				'provider_message' => isset( $json['message'] ) ? sanitize_text_field( (string) $json['message'] ) : null,
				'response_length'  => strlen( $raw ),
				'response_hash'    => hash( 'sha256', $raw ),
			)
		);
	}
}
