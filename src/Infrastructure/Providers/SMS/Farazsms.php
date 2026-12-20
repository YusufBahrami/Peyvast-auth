<?php
namespace Peyvast\Auth\Infrastructure\Providers\SMS;

use Peyvast\Auth\Domain\Phone\PhoneNumber;
use Peyvast\Auth\Core\Config\Settings;
use Peyvast\Auth\Infrastructure\Providers\ProviderInterface;
use Peyvast\Auth\Infrastructure\Providers\ProviderResult;

defined( 'ABSPATH' ) || exit;

final class Farazsms implements ProviderInterface {
	public function id(): string {
		return 'farazsms'; }

	public function send( string $recipient, string $otp, array $context = array() ): ProviderResult {
		$c = Settings::get( 'providers.sms_credentials.farazsms', array() );
		if ( empty( $c['api_key'] ) || empty( $c['line_number'] ) ) {
			return new ProviderResult( false, $this->id(), 'Not configured' );
		}

		$phone           = PhoneNumber::storage_value( PhoneNumber::canonical_value( $recipient ), 'leading_zero' );
		$pattern_code    = trim( (string) ( $c['pattern_code'] ?? '' ) );
		$parameter_name  = trim( (string) ( $c['parameter_name'] ?? '' ) );
		$parameter_name  = $parameter_name !== '' ? $parameter_name : 'code';
		$request_headers = array(
			'Content-Type' => 'application/json',
			'Accept'       => 'application/json',
			'Api-Key'      => (string) $c['api_key'],
		);
		$safe_headers    = $request_headers;
		$safe_headers['Api-Key'] = '[redacted]';

		if ( $pattern_code !== '' ) {
			$request_url = 'https://api.iranpayamak.com/ws/v1/sms/pattern';
			$body        = array(
				'code'          => $pattern_code,
				'recipient'     => $phone,
				'attributes'    => array( $parameter_name => (string) $otp ),
				'line_number'   => (string) $c['line_number'],
				'number_format' => 'english',
			);
			$safe_body   = $body;
			$safe_body['attributes'] = array( $parameter_name => '[redacted]' );
		} else {
			$request_url = 'https://api.iranpayamak.com/ws/v1/sms/simple';
			$template    = trim( (string) ( $c['message'] ?? '' ) );
			if ( $template === '' ) {
				$template = 'Verification code: {otp}';
			}
			$text      = str_replace( '{otp}', (string) $otp, $template );
			$body      = array(
				'text'          => $text,
				'recipients'    => array( $phone ),
				'line_number'   => (string) $c['line_number'],
				'number_format' => 'english',
			);
			$safe_body = $body;
			$safe_body['text'] = str_replace( (string) $otp, '[redacted]', $text );
		}

		$response = wp_remote_post(
			$request_url,
			array(
				'timeout' => (int) Settings::get( 'providers.sms.timeout', 10 ),
				'headers' => $request_headers,
				'body'    => wp_json_encode( $body ),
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
						'body'    => $safe_body,
					),
					'transport_error' => array(
						'code'    => $response->get_error_code(),
						'message' => $response->get_error_message(),
					),
				)
			);
		}

		$status  = wp_remote_retrieve_response_code( $response );
		$raw     = wp_remote_retrieve_body( $response );
		$json    = json_decode( $raw, true );
		$success = $status >= 200 && $status < 300 && is_array( $json ) && ( ( $json['status'] ?? '' ) === 'success' );
		$message = null;
		$provider_code = null;
		if ( is_array( $json ) ) {
			if ( isset( $json['message'] ) && is_scalar( $json['message'] ) ) {
				$message = sanitize_text_field( (string) $json['message'] );
			} elseif ( isset( $json['messages'] ) && is_scalar( $json['messages'] ) ) {
				$message = sanitize_text_field( (string) $json['messages'] );
			}
			if ( isset( $json['data'] ) && is_array( $json['data'] ) ) {
				$provider_code = $json['data']['id'] ?? $json['status'] ?? null;
			} elseif ( isset( $json['data'] ) && is_scalar( $json['data'] ) ) {
				$provider_code = $json['data'];
			} else {
				$provider_code = $json['status'] ?? null;
			}
		}

		return new ProviderResult(
			$success,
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
				'provider_code'    => $provider_code,
				'provider_message' => $message,
				'response_length'  => strlen( $raw ),
				'response_hash'    => hash( 'sha256', $raw ),
			)
		);
	}
}
