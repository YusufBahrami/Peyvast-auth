<?php
namespace Peyvast\Auth\Infrastructure\WordPress;

use Peyvast\Auth\Core\Config\Settings;

defined( 'ABSPATH' ) || exit;

final class Redirects {
	public static function is_public_frontend_request(): bool {
		if ( is_admin() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return false;
		}
		if ( function_exists( 'wp_is_json_request' ) && wp_is_json_request() ) {
			return false;
		}
		if ( function_exists( 'bricks_is_builder' ) && bricks_is_builder() ) {
			return false;
		}
		if ( function_exists( 'bricks_is_builder_iframe' ) && bricks_is_builder_iframe() ) {
			return false;
		}
		return true;
	}

	public static function mark_nocache( string $reason = 'Peyvast Auth' ): void {
		foreach ( array( 'DONOTCACHEPAGE', 'DONOTCDN', 'LSCACHE_NO_CACHE' ) as $constant ) {
			if ( ! defined( $constant ) ) {
				define( $constant, true );
			}
		}
		do_action( 'litespeed_control_set_nocache', $reason );
	}

	/**
	 * Shared cache-bypass headers understood by WordPress, proxies, Nginx FastCGI, LiteSpeed, and CDNs.
	 *
	 * @return array<string, string>
	 */
	public static function nocache_header_map(): array {
		return array(
			'Cache-Control'                => 'no-store, no-cache, must-revalidate, max-age=0',
			'Pragma'                       => 'no-cache',
			'Expires'                      => 'Wed, 11 Jan 1984 05:00:00 GMT',
			'X-LiteSpeed-Cache-Control'    => 'no-cache',
			'X-Accel-Expires'              => '0',
			'CDN-Cache-Control'            => 'no-store',
			'Cloudflare-CDN-Cache-Control' => 'no-store',
		);
	}

	public static function prevent_caching(): void {
		self::mark_nocache();
		if ( ! headers_sent() ) {
			nocache_headers();
			foreach ( self::nocache_header_map() as $name => $value ) {
				header( $name . ': ' . $value, true );
			}
		}
	}

	public static function logged_in_login_page() {
		if ( ! is_user_logged_in() || ! self::is_public_frontend_request() ) {
			return;
		}
		$page_id = absint( Settings::get( 'redirect.login_page_id', 0 ) );
		if ( ! $page_id || ! is_page( $page_id ) ) {
			return;
		}
		$mode = (string) Settings::get( 'redirect.logged_in_mode', 'disable' );
		if ( $mode === 'disable' ) {
			return;
		}
		$url = '';
		if ( $mode === 'home' ) {
			$url = home_url( '/' );
		} elseif ( $mode === 'page' ) {
			$url = get_permalink( absint( Settings::get( 'redirect.logged_in_page_id', 0 ) ) ) ?: '';
		} elseif ( $mode === 'custom' ) {
			$url = wp_validate_redirect( (string) Settings::get( 'redirect.logged_in_custom_url', '' ), '' );
		}
		if ( $url !== '' ) {
			self::prevent_caching();
			wp_safe_redirect( $url );
			exit;
		}
	}

	public static function nocache_auth_pages(): void {
		if ( ! self::is_public_frontend_request() ) {
			return;
		}

		$has_refresh     = isset( $_GET['peyvast_auth_refresh'] );
		$has_auth_query  = isset( $_GET['peyvast_wc_notice'] ) || isset( $_GET['peyvast_return_to'] );
		$login_page_id   = absint( Settings::get( 'redirect.login_page_id', 0 ) );
		$is_login_page   = $login_page_id > 0 && is_page( $login_page_id );
		$has_block       = function_exists( 'has_block' ) && has_block( 'peyvast-auth/auth' );
		$has_bricks_auth = self::has_bricks_auth_element();
		$is_auth_page    = $is_login_page || $has_block || $has_bricks_auth || $has_auth_query;

		if ( $has_refresh || $is_auth_page ) {
			self::prevent_caching();
		}

		// Ensure the guest nonce cookie is emitted before template output starts so unbuffered/cached hosts do not hit headers_sent().
		if ( $is_auth_page && ! is_user_logged_in() ) {
			GuestSession::ensure();
		}

		if ( $has_refresh ) {
			add_action( 'wp_head', array( self::class, 'strip_refresh_query_arg_script' ), 1 );
		}
	}

	private static function has_bricks_auth_element(): bool {
		$post_ids   = array();
		$object_id  = get_queried_object_id();
		if ( $object_id > 0 ) {
			$post_ids[] = $object_id;
		}
		if ( class_exists( '\Bricks\Database' ) && ! empty( \Bricks\Database::$active_templates ) && is_array( \Bricks\Database::$active_templates ) ) {
			foreach ( \Bricks\Database::$active_templates as $template_id ) {
				if ( absint( $template_id ) > 0 ) {
					$post_ids[] = absint( $template_id );
				}
			}
		}
		$post_ids = array_unique( array_filter( $post_ids ) );
		if ( empty( $post_ids ) ) {
			return false;
		}
		$meta_keys = array( '_bricks_page_content_2', '_bricks_page_header_2', '_bricks_page_footer_2' );
		foreach ( $post_ids as $post_id ) {
			foreach ( $meta_keys as $meta_key ) {
				$elements = get_post_meta( $post_id, $meta_key, true );
				if ( ! is_array( $elements ) ) {
					continue;
				}
				foreach ( $elements as $element ) {
					if ( is_array( $element ) && ( $element['name'] ?? '' ) === 'peyvast-auth' ) {
						return true;
					}
				}
			}
		}
		return false;
	}

	/**
	 * Exclude the configured authentication page path from plugins that honor `rocket_cache_reject_uri` (e.g. WP Rocket).
	 *
	 * @param mixed $uris Existing excluded URI regex patterns.
	 * @return array
	 */
	public static function reject_cache_uris( $uris ): array {
		if ( ! is_array( $uris ) ) {
			$uris = array();
		}
		$login_page_id = absint( Settings::get( 'redirect.login_page_id', 0 ) );
		if ( $login_page_id <= 0 ) {
			return $uris;
		}
		$permalink = get_permalink( $login_page_id );
		$path      = $permalink ? (string) wp_parse_url( $permalink, PHP_URL_PATH ) : '';
		$trimmed   = untrailingslashit( $path );
		if ( $trimmed === '' ) {
			return $uris;
		}
		$pattern = '^' . preg_quote( $trimmed, '/' ) . '/?$';
		if ( ! in_array( $pattern, $uris, true ) ) {
			$uris[] = $pattern;
		}
		return $uris;
	}

	public static function current_url(): string {
		$uri  = wp_unslash( $_SERVER['REQUEST_URI'] ?? '' );
		$host = wp_unslash( $_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? '' );
		if ( '' === $uri || '' === $host ) {
			return function_exists( 'wp_get_current_url' ) ? (string) remove_query_arg( 'peyvast_auth_refresh', \wp_get_current_url() ) : '';
		}
		$scheme = is_ssl() ? 'https://' : 'http://';
		$url    = remove_query_arg( 'peyvast_auth_refresh', $scheme . $host . $uri );
		return wp_validate_redirect( $url, '' ) ? esc_url_raw( $url ) : '';
	}

	public static function strip_refresh_query_arg_script(): void {
		echo '<script>(function(){try{var u=new URL(window.location.href);if(u.searchParams.has("peyvast_auth_refresh")){u.searchParams.delete("peyvast_auth_refresh");window.history.replaceState(window.history.state,"",u.toString());}}catch(e){}})();</script>';
	}
}
