<?php
namespace Peyvast\Auth\Infrastructure\WordPress;

use Peyvast\Auth\Core\Config\Settings;

defined( 'ABSPATH' ) || exit;

/** Optional GTM dataLayer event pushing and user_id browser persistence. */
final class DataLayer {
	private const COOKIE           = 'user_id';
	private const STORAGE_KEY      = 'user_id';
	private const TRANSIENT_PREFIX = 'peyvast_auth_dl_';
	private const PENDING_TTL      = 120;
	private static bool $booted                 = false;
	private static ?array $pending_response_event = null;

	public static function boot(): void {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;
		add_action( 'wp_head', array( self::class, 'render_head_script' ), 1 );
		add_action( 'wp_logout', array( self::class, 'clear_on_logout' ), 20, 1 );
	}

	public static function config(): array {
		$dl      = Settings::get( 'datalayer', array() );
		$dl      = is_array( $dl ) ? $dl : array();
		$enabled = ! empty( $dl['enabled'] );
		$storage = (string) ( $dl['user_id_storage'] ?? 'both' );
		if ( ! in_array( $storage, array( 'both', 'cookie', 'local_storage' ), true ) ) {
			$storage = 'both';
		}
		$timing  = (string) ( $dl['event_timing'] ?? 'immediate' );
		if ( ! in_array( $timing, array( 'immediate', 'after_redirect' ), true ) ) {
			$timing = 'immediate';
		}
		return array(
			'enabled'         => $enabled,
			'push_user_id'    => $enabled && ! empty( $dl['push_user_id'] ),
			'user_id_storage' => $storage,
			'push_login'      => $enabled && ! empty( $dl['push_login'] ),
			'push_sign_up'    => $enabled && ! empty( $dl['push_sign_up'] ),
			'event_timing'    => $timing,
		);
	}

	/** Record an authenticated login/sign_up transition and sync the user_id cookie. */
	public static function record_authentication( \WP_User $user, string $method, bool $remember ): array {
		self::$pending_response_event = null;
		$cfg                          = self::config();
		$user_id                      = (int) $user->ID;
		if ( ! $cfg['enabled'] || $user_id <= 0 ) {
			return array();
		}

		$is_signup = $method === 'registration';
		$event     = $is_signup ? 'sign_up' : 'login';
		$dl_method = $is_signup ? 'otp' : ( in_array( $method, array( 'otp', 'password', 'google' ), true ) ? $method : 'otp' );

		if ( $cfg['push_user_id'] ) {
			if ( in_array( $cfg['user_id_storage'], array( 'both', 'cookie' ), true ) ) {
				self::set_user_id_cookie( (string) $user_id, $remember ? self::remember_ttl() : 0 );
			} else {
				self::clear_user_id_cookie();
			}
		} else {
			self::clear_user_id_cookie();
		}

		if ( ( $event === 'login' && $cfg['push_login'] ) || ( $event === 'sign_up' && $cfg['push_sign_up'] ) ) {
			$event_data = array(
				'event'  => $event,
				'method' => $dl_method,
			);
			if ( $cfg['event_timing'] === 'immediate' ) {
				delete_transient( self::TRANSIENT_PREFIX . $user_id );
				self::$pending_response_event = $event_data;
			} else {
				set_transient(
					self::TRANSIENT_PREFIX . $user_id,
					$event_data,
					self::PENDING_TTL
				);
			}
		}

		return self::current_user_payload();
	}

	public static function current_user_payload(): array {
		$cfg     = self::config();
		$user_id = get_current_user_id();
		if ( ! $cfg['enabled'] || $user_id <= 0 ) {
			return array();
		}
		return self::client_payload( $user_id, $cfg );
	}

	public static function clear_on_logout( int $user_id = 0 ): void {
		self::$pending_response_event = null;
		if ( $user_id > 0 ) {
			delete_transient( self::TRANSIENT_PREFIX . $user_id );
		}
		$cfg = self::config();
		if ( $cfg['enabled'] || isset( $_COOKIE[ self::COOKIE ] ) ) {
			self::clear_user_id_cookie();
		}
	}

	public static function logout_payload(): array {
		$cfg = self::config();
		if ( ! $cfg['enabled'] ) {
			return array();
		}
		return array(
			'clear_user_id' => true,
			'storage'       => $cfg['user_id_storage'],
			'cookie_path'   => self::cookie_path(),
		);
	}

	public static function render_head_script(): void {
		if ( ! Redirects::is_public_frontend_request() ) {
			return;
		}
		$cfg = self::config();
		if ( ! $cfg['enabled'] ) {
			return;
		}

		$cookie_path = self::cookie_path();
		if ( ! is_user_logged_in() ) {
			if ( ! $cfg['push_user_id'] ) {
				return;
			}
			echo '<script>(function(){try{window.localStorage.removeItem(' . wp_json_encode( self::STORAGE_KEY ) . ');}catch(e){}try{if(document.cookie.indexOf("user_id=")!==-1){document.cookie="user_id=; Max-Age=0; path="+(' . wp_json_encode( $cookie_path ) . ')+"; SameSite=Lax"+(window.location.protocol==="https:"?"; Secure":"");}}catch(e){}})();</script>';
			return;
		}

		$user_id = get_current_user_id();
		if ( $user_id <= 0 ) {
			return;
		}
		$uid_str = (string) $user_id;

		$pending = get_transient( self::TRANSIENT_PREFIX . $user_id );
		if ( is_array( $pending ) ) {
			delete_transient( self::TRANSIENT_PREFIX . $user_id );
		} else {
			$pending = null;
		}

		$event_payload = null;
		if ( is_array( $pending ) ) {
			$event  = sanitize_key( (string) ( $pending['event'] ?? '' ) );
			$method = sanitize_key( (string) ( $pending['method'] ?? 'otp' ) );
			if ( ( $event === 'login' && $cfg['push_login'] ) || ( $event === 'sign_up' && $cfg['push_sign_up'] ) ) {
				$event_payload = array(
					'event'  => $event,
					'method' => $method !== '' ? $method : 'otp',
				);
			}
		}

		$chunks = array();
		if ( $cfg['push_user_id'] ) {
			$uid_json = wp_json_encode( $uid_str );
			if ( in_array( $cfg['user_id_storage'], array( 'both', 'local_storage' ), true ) ) {
				$chunks[] = 'try{window.localStorage.setItem(' . wp_json_encode( self::STORAGE_KEY ) . ',' . $uid_json . ');}catch(e){}';
			} else {
				$chunks[] = 'try{window.localStorage.removeItem(' . wp_json_encode( self::STORAGE_KEY ) . ');}catch(e){}';
			}
			if ( in_array( $cfg['user_id_storage'], array( 'both', 'cookie' ), true ) ) {
				$max_age  = self::remember_ttl();
				$chunks[] = 'try{var cv="user_id="+encodeURIComponent(' . $uid_json . ');if(document.cookie.split("; ").indexOf(cv)===-1){document.cookie=cv+"; Max-Age=' . (int) $max_age . '; path="+(' . wp_json_encode( $cookie_path ) . ')+"; SameSite=Lax"+(window.location.protocol==="https:"?"; Secure":"");}}catch(e){}';
			}
			$chunks[] = 'window.dataLayer=window.dataLayer||[];window.dataLayer.push(' . wp_json_encode( array( 'user_id' => $uid_str ), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ) . ');';
		}

		if ( is_array( $event_payload ) ) {
			$chunks[] = 'window.dataLayer=window.dataLayer||[];window.dataLayer.push(' . wp_json_encode( $event_payload, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ) . ');';
		}

		if ( $chunks !== array() ) {
			echo '<script>(function(){' . implode( '', $chunks ) . '})();</script>';
		}
	}

	private static function client_payload( int $user_id, array $cfg ): array {
		$payload = array(
			'enabled'      => true,
			'storage'      => $cfg['user_id_storage'],
			'cookie_path'  => self::cookie_path(),
			'event_timing' => $cfg['event_timing'],
		);
		if ( $cfg['push_user_id'] ) {
			$payload['user_id'] = (string) $user_id;
		}
		if ( $cfg['event_timing'] === 'immediate' && is_array( self::$pending_response_event ) ) {
			$payload['event'] = self::$pending_response_event;
		}
		return $payload;
	}

	private static function remember_ttl(): int {
		$mode = (string) Settings::get( 'authentication.stay_signed_in.mode', 'always' );
		if ( $mode === 'never' ) {
			return 2 * DAY_IN_SECONDS;
		}
		$days = max( 1, min( 365, absint( Settings::get( 'authentication.stay_signed_in.duration_days', 30 ) ) ) );
		return $days * DAY_IN_SECONDS;
	}

	private static function cookie_path(): string {
		return defined( 'COOKIEPATH' ) && COOKIEPATH ? (string) COOKIEPATH : '/';
	}

	private static function set_user_id_cookie( string $value, int $ttl ): void {
		if ( headers_sent() ) {
			return;
		}
		$expires = $ttl > 0 ? time() + $ttl : 0;
		setcookie(
			self::COOKIE,
			$value,
			array(
				'expires'  => $expires,
				'path'     => self::cookie_path(),
				'secure'   => is_ssl(),
				'httponly' => false,
				'samesite' => 'Lax',
			)
		);
		$_COOKIE[ self::COOKIE ] = $value;
	}

	private static function clear_user_id_cookie(): void {
		if ( ! headers_sent() ) {
			setcookie(
				self::COOKIE,
				'',
				array(
					'expires'  => time() - YEAR_IN_SECONDS,
					'path'     => self::cookie_path(),
					'secure'   => is_ssl(),
					'httponly' => false,
					'samesite' => 'Lax',
				)
			);
		}
		unset( $_COOKIE[ self::COOKIE ] );
	}
}
