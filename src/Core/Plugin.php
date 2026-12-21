<?php
namespace Peyvast\Auth\Core;

use Peyvast\Auth\Core\Config\Settings;
use Peyvast\Auth\Infrastructure\Logging\Logger;
use Peyvast\Auth\Infrastructure\Persistence\PhoneIdentityIndex;
use Peyvast\Auth\Infrastructure\Scheduling\Scheduler;
use Peyvast\Auth\Infrastructure\WordPress\DataLayer;
use Peyvast\Auth\Infrastructure\WordPress\GuestSession;
use Peyvast\Auth\Infrastructure\WordPress\LogoutMenu;
use Peyvast\Auth\Infrastructure\WordPress\Privacy;
use Peyvast\Auth\Infrastructure\WordPress\Redirects;
use Peyvast\Auth\Presentation\Admin\Logs;
use Peyvast\Auth\Presentation\Admin\SettingsPage;
use Peyvast\Auth\Presentation\Admin\UserProfile;
use Peyvast\Auth\Presentation\Rest\RestRouter;
use Peyvast\Auth\Presentation\Frontend\Assets;
use Peyvast\Auth\Integrations\Blocks\Integration as Blocks;
use Peyvast\Auth\Integrations\Bricks\Integration as Bricks;
use Peyvast\Auth\Integrations\WooCommerce\Integration as Woo;

defined( 'ABSPATH' ) || exit;

final class Plugin {
	private static bool $booted              = false;
	private static bool $building_logout_url = false;

	public static function boot(): void {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;
		\Peyvast\Auth\Infrastructure\WordPress\Installer::register_notices();
		GuestSession::boot();
		LogoutMenu::boot();
		DataLayer::boot();
		PhoneIdentityIndex::boot();
		// The Scheduler layer owns all background work; no WP-Cron jobs are registered here.
		Scheduler::boot();
		Privacy::boot();
		Settings::boot();
		if ( function_exists( 'register_block_type' ) ) {
			Blocks::boot();
		}
		SettingsPage::boot();
		Logs::boot();
		UserProfile::boot();
		RestRouter::boot();
		Woo::boot();
		Bricks::boot();
		add_action( 'template_redirect', array( Redirects::class, 'logged_in_login_page' ), 1 );
		add_action( 'template_redirect', array( Redirects::class, 'nocache_auth_pages' ), 2 );
		add_filter( 'rocket_cache_reject_uri', array( Redirects::class, 'reject_cache_uris' ), 20 );
		add_filter( 'auth_cookie_expiration', array( self::class, 'auth_cookie_expiration' ), 20, 3 );
		add_filter( 'logout_url', array( self::class, 'filter_logout_url' ), 20, 2 );
		add_filter( 'logout_redirect', array( self::class, 'wordpress_logout_redirect' ), 20, 3 );
	}

	/**
	 * Centralized WordPress-nonced logout URL generator.
	 *
	 * Never emits a logout URL for logged-out visitors. Respects explicit custom
	 * redirects (including "current") first, then the plugin's WordPress logout settings.
	 */
	public static function logout_url( string $redirect = '' ): string {
		if ( ! is_user_logged_in() ) {
			return '';
		}
		$destination = self::resolve_logout_destination( $redirect );
		self::$building_logout_url = true;
		try {
			$raw = wp_logout_url( $destination );
		} finally {
			self::$building_logout_url = false;
		}
		return esc_url_raw( wp_specialchars_decode( (string) $raw, ENT_QUOTES ) );
	}

	/**
	 * Inject configured WordPress logout destination into native `wp_logout_url()`
	 * links when no explicit redirect argument was passed by the caller.
	 */
	public static function filter_logout_url( string $logout_url, string $redirect = '' ): string {
		if ( self::$building_logout_url || trim( $redirect ) !== '' ) {
			return $logout_url;
		}
		$destination = Settings::logout_destination( 'wordpress' );
		if ( $destination === '' ) {
			return $logout_url;
		}
		$decoded = wp_specialchars_decode( $logout_url, ENT_QUOTES );
		return esc_html( add_query_arg( 'redirect_to', urlencode( $destination ), $decoded ) );
	}

	public static function auth_cookie_expiration( $length, $user_id = 0, $remember = false ): int {
		$length = (int) $length;
		if ( ! $remember ) {
			return $length;
		}
		$mode = (string) Settings::get( 'authentication.stay_signed_in.mode', 'always' );
		if ( $mode === 'never' ) {
			return $length;
		}
		$days = max( 1, min( 365, absint( Settings::get( 'authentication.stay_signed_in.duration_days', 30 ) ) ) );
		return $days * DAY_IN_SECONDS;
	}

	public static function wordpress_logout_redirect( string $redirect_to, string $requested_redirect_to, $user ): string {
		$target = $redirect_to;
		if ( trim( $requested_redirect_to ) === '' ) {
			$destination = Settings::logout_destination( 'wordpress' );
			if ( $destination !== '' ) {
				$target = $destination;
			}
		}
		return self::with_logout_cache_refresh( $target );
	}

	private static function resolve_logout_destination( string $redirect ): string {
		$candidate = trim( $redirect );
		if ( 'current' === strtolower( $candidate ) ) {
			$candidate = Redirects::current_url();
		} elseif ( $candidate !== '' && str_starts_with( $candidate, '/' ) ) {
			$candidate = home_url( $candidate );
		}

		$destination = $candidate !== '' ? wp_validate_redirect( $candidate, '' ) : '';
		if ( $destination === '' ) {
			$destination = Settings::logout_destination( 'wordpress' );
		}

		$filtered = apply_filters( 'peyvast_auth_logout_redirect', $destination, $redirect );
		return is_string( $filtered ) && $filtered !== '' ? (string) wp_validate_redirect( $filtered, '' ) : '';
	}

	private static function with_logout_cache_refresh( string $url ): string {
		if ( $url === '' ) {
			return '';
		}
		$parts = wp_parse_url( $url );
		$site  = wp_parse_url( home_url( '/' ) );
		if ( ! is_array( $parts ) || ! is_array( $site ) || empty( $site['host'] ) ) {
			return $url;
		}
		$host = strtolower( (string) ( $parts['host'] ?? '' ) );
		if ( $host !== '' && $host !== strtolower( (string) $site['host'] ) ) {
			return $url;
		}
		$path = (string) ( $parts['path'] ?? '' );
		if ( false !== strpos( $path, 'wp-login.php' ) || false !== strpos( $path, '/wp-admin' ) ) {
			return $url;
		}
		return esc_url_raw( add_query_arg( 'peyvast_auth_refresh', '1', $url ) );
	}

}
