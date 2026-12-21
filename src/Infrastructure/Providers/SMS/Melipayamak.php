<?php
namespace Peyvast\Auth\Infrastructure\Providers\SMS;

use Peyvast\Auth\Domain\Phone\PhoneNumber;
use Peyvast\Auth\Core\Config\Settings;
use Peyvast\Auth\Infrastructure\Providers\BalanceProviderInterface;
use Peyvast\Auth\Infrastructure\Providers\ProviderInterface;
use Peyvast\Auth\Infrastructure\Providers\ProviderManager;
use Peyvast\Auth\Infrastructure\Providers\ProviderResult;

defined( 'ABSPATH' ) || exit;

final class Melipayamak implements ProviderInterface, BalanceProviderInterface {
	public function id(): string {
		return 'melipayamak';
	}

	public function send( string $recipient, string $otp, array $context = array() ): ProviderResult {
		$c = Settings::get( 'providers.sms_credentials.melipayamak', array() );
		if ( empty( $c['username'] ) || empty( $c['password'] ) || empty( $c['template_id'] ) ) {
			return new ProviderResult( false, $this->id(), 'Not configured' );
		}
		if ( ! class_exists( 'SoapClient' ) ) {
			return new ProviderResult( false, $this->id(), 'SOAP extension unavailable' );
		}

		$phone     = PhoneNumber::storage_value( PhoneNumber::canonical_value( $recipient ), 'leading_zero' );
		$wsdl      = 'https://api.payamak-panel.com/post/Send.asmx?wsdl';
		$resultKey = 'SendByBaseNumber';
		$data      = array();

		try {
			$timeout = max( 1, (int) Settings::get( 'providers.sms.timeout', 10 ) );
			$context = stream_context_create(
				array(
					'http' => array( 'timeout' => $timeout ),
					'ssl'  => array( 'verify_peer' => true, 'verify_peer_name' => true ),
				)
			);
			$client  = new \SoapClient(
				$wsdl,
				array(
					'encoding'           => 'UTF-8',
					'exceptions'         => true,
					'trace'              => true,
					'connection_timeout' => $timeout,
					'cache_wsdl'         => defined( 'WSDL_CACHE_DISK' ) ? WSDL_CACHE_DISK : 1,
					'stream_context'     => $context,
				)
			);

			// Melipayamak's official SendByBaseNumber (method 1) contract:
			// username, password, text[] variables, one recipient, bodyId.
			$data = array(
				'username' => $c['username'],
				'password' => $c['password'],
				'text'     => array( $otp ),
				'to'       => $phone,
				'bodyId'   => (int) $c['template_id'],
			);

			$response = $client->{$resultKey}( $data );
			$raw      = is_object( $response ) && isset( $response->{$resultKey . 'Result'} ) ? (string) $response->{$resultKey . 'Result'} : (string) ( $response->Result ?? '' );
			$success  = ctype_digit( $raw ) && strlen( $raw ) > 15;

			$safe_data = $data;
			$safe_data['username'] = '[redacted]';
			$safe_data['password'] = '[redacted]';

			return new ProviderResult(
				$success,
				$this->id(),
				$success ? '' : 'Provider rejected request',
				array(
					'request'         => array(
						'method'     => 'SOAP ' . $resultKey,
						'url'        => $wsdl,
						'parameters' => $safe_data,
					),
					'response'        => array(),
					'provider_code'   => $raw,
					'response_length' => strlen( $raw ),
					'response_hash'   => hash( 'sha256', $raw ),
				)
			);
		} catch ( \Throwable $e ) {
			$safe_data = $data;
			$safe_data['username'] = '[redacted]';
			$safe_data['password'] = '[redacted]';
			return new ProviderResult(
				false,
				$this->id(),
				'SOAP request failed',
				array(
					'request' => array(
						'method'     => 'SOAP ' . $resultKey,
						'url'        => $wsdl,
						'parameters' => $safe_data,
					),
					'transport_error' => array(
						'exception_class' => get_class( $e ),
						'message'         => $e->getMessage(),
					),
				)
			);
		}
	}

	public function balance(): ProviderResult {
		$c = Settings::get( 'providers.sms_credentials.melipayamak', array() );
		if ( empty( $c['username'] ) || empty( $c['password'] ) ) {
			return new ProviderResult( false, $this->id(), 'Not configured' );
		}

		$request_url  = 'https://rest.payamak-panel.com/api/SendSMS/GetCredit';
		$payload      = array(
			'username' => (string) $c['username'],
			'password' => (string) $c['password'],
		);
		$safe_payload = array(
			'username' => '[redacted]',
			'password' => '[redacted]',
		);
		$response     = ProviderManager::http_post(
			$request_url,
			array(
				'body' => $payload,
			)
		);

		if ( ! is_wp_error( $response ) ) {
			$status = wp_remote_retrieve_response_code( $response );
			$body   = wp_remote_retrieve_body( $response );
			$json   = json_decode( $body, true );
			if ( is_array( $json ) && array_key_exists( 'RetStatus', $json ) ) {
				$raw_balance = $json['Value'] ?? null;
				$success     = $status >= 200 && $status < 300 && (int) $json['RetStatus'] === 1 && is_numeric( $raw_balance );
				return new ProviderResult(
					$success,
					$this->id(),
					$success ? '' : 'Provider rejected request',
					array(
						'request'          => array(
							'method' => 'POST',
							'url'    => $request_url,
							'body'   => $safe_payload,
						),
						'response'         => array( 'http_status' => $status ),
						'http_status'      => $status,
						'balance'          => $success ? (float) $raw_balance : null,
						'unit'             => '',
						'provider_code'    => $json['RetStatus'],
						'provider_message' => isset( $json['StrRetStatus'] ) ? sanitize_text_field( (string) $json['StrRetStatus'] ) : null,
						'response_length'  => strlen( $body ),
						'response_hash'    => hash( 'sha256', $body ),
					)
				);
			}
		}

		if ( ! class_exists( 'SoapClient' ) ) {
			return new ProviderResult(
				false,
				$this->id(),
				is_wp_error( $response ) ? 'HTTP request failed' : 'Provider rejected request',
				array(
					'request' => array(
						'method' => 'POST',
						'url'    => $request_url,
						'body'   => $safe_payload,
					),
				)
			);
		}

		$wsdl = 'https://api.payamak-panel.com/post/Send.asmx?wsdl';
		try {
			$timeout = max( 1, (int) Settings::get( 'providers.sms.timeout', 10 ) );
			$context = stream_context_create(
				array(
					'http' => array( 'timeout' => $timeout ),
					'ssl'  => array( 'verify_peer' => true, 'verify_peer_name' => true ),
				)
			);
			$client  = new \SoapClient(
				$wsdl,
				array(
					'encoding'           => 'UTF-8',
					'exceptions'         => true,
					'trace'              => true,
					'connection_timeout' => $timeout,
					'cache_wsdl'         => defined( 'WSDL_CACHE_DISK' ) ? WSDL_CACHE_DISK : 1,
					'stream_context'     => $context,
				)
			);
			$soap_response = $client->GetCredit( $payload );
			$raw           = is_object( $soap_response ) && isset( $soap_response->GetCreditResult ) ? (string) $soap_response->GetCreditResult : '';
			$success       = is_numeric( $raw ) && (float) $raw > 0;
			return new ProviderResult(
				$success,
				$this->id(),
				$success ? '' : 'Provider rejected request',
				array(
					'request'         => array(
						'method'     => 'SOAP GetCredit',
						'url'        => $wsdl,
						'parameters' => $safe_payload,
					),
					'response'        => array(),
					'balance'         => $success ? (float) $raw : null,
					'unit'            => '',
					'provider_code'   => $raw,
					'response_length' => strlen( $raw ),
					'response_hash'   => hash( 'sha256', $raw ),
				)
			);
		} catch ( \Throwable $e ) {
			return new ProviderResult(
				false,
				$this->id(),
				'SOAP request failed',
				array(
					'request'         => array(
						'method'     => 'SOAP GetCredit',
						'url'        => $wsdl,
						'parameters' => $safe_payload,
					),
					'transport_error' => array(
						'exception_class' => get_class( $e ),
						'message'         => $e->getMessage(),
					),
				)
			);
		}
	}
}
