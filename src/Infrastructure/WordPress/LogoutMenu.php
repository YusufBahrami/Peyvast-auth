<?php
namespace Peyvast\Auth\Infrastructure\WordPress;

use Peyvast\Auth\Core\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Native WordPress Navigation Menu integration for the Logout link.
 *
 * Registers a "Peyvast Auth" meta box on Appearance -> Menus with a native "Logout" item,
 * supports optional per-item custom redirect URLs, removes the item for logged-out visitors,
 * and replaces the placeholder URL with a live WordPress-nonced logout URL on frontend output.
 */
final class LogoutMenu {
	public const HASH_PREFIX    = '#peyvast-auth-logout';
	private const LEGACY_MARKER = '#peyvast_auth_logout#';
	private const META_REDIRECT = '_peyvast_auth_logout_redirect';
	private static bool $booted = false;

	public static function boot(): void {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;

		add_action( 'admin_head-nav-menus.php', array( self::class, 'register_meta_box' ) );
		add_action( 'wp_nav_menu_item_custom_fields', array( self::class, 'render_custom_fields' ), 10, 4 );
		add_action( 'wp_update_nav_menu_item', array( self::class, 'save_custom_fields' ), 10, 3 );
		add_filter( 'wp_setup_nav_menu_item', array( self::class, 'setup_nav_menu_item' ) );
		add_filter( 'wp_nav_menu_objects', array( self::class, 'filter_menu_objects' ), 20, 2 );
		add_filter( 'wp_get_nav_menu_items', array( self::class, 'filter_get_menu_items' ), 20, 3 );
		add_filter( 'render_block_core/navigation-link', array( self::class, 'render_navigation_link_block' ), 20, 2 );
	}

	public static function register_meta_box(): void {
		add_meta_box(
			'peyvast-auth-nav-menu',
			__( 'Peyvast Auth', 'peyvast-auth' ),
			array( self::class, 'render_meta_box' ),
			'nav-menus',
			'side',
			'default'
		);
	}

	public static function render_meta_box(): void {
		?>
		<div id="posttype-peyvast-auth" class="posttypediv">
			<div id="tabs-panel-peyvast-auth" class="tabs-panel tabs-panel-active">
				<ul id="peyvast-auth-checklist" class="categorychecklist form-no-clear">
					<li>
						<label class="menu-item-title">
							<input type="checkbox" class="menu-item-checkbox" name="menu-item[-1][menu-item-object-id]" value="-1" />
							<?php echo esc_html__( 'Logout', 'peyvast-auth' ); ?>
						</label>
						<input type="hidden" class="menu-item-type" name="menu-item[-1][menu-item-type]" value="custom" />
						<input type="hidden" class="menu-item-title" name="menu-item[-1][menu-item-title]" value="<?php echo esc_attr__( 'Logout', 'peyvast-auth' ); ?>" />
						<input type="hidden" class="menu-item-url" name="menu-item[-1][menu-item-url]" value="<?php echo esc_attr( self::HASH_PREFIX ); ?>" />
						<input type="hidden" class="menu-item-classes" name="menu-item[-1][menu-item-classes]" value="peyvast-auth-logout-link" />
					</li>
				</ul>
			</div>
			<p class="button-controls wp-clearfix">
				<span class="add-to-menu">
					<input type="submit" class="button submit-add-to-menu right" value="<?php echo esc_attr__( 'Add to Menu', 'peyvast-auth' ); ?>" name="add-post-type-menu-item" id="submit-posttype-peyvast-auth" />
					<span class="spinner"></span>
				</span>
			</p>
		</div>
		<?php
	}

	public static function render_custom_fields( $item_id, $menu_item, $depth = 0, $args = null ): void {
		if ( ! self::is_logout_item( $menu_item ) ) {
			return;
		}
		$item_id  = absint( $item_id );
		$redirect = (string) get_post_meta( $item_id, self::META_REDIRECT, true );
		?>
		<p class="field-peyvast-auth-logout-redirect description description-wide">
			<label for="edit-menu-item-peyvast-logout-redirect-<?php echo esc_attr( (string) $item_id ); ?>">
				<?php echo esc_html__( 'Logout custom redirect URL (optional)', 'peyvast-auth' ); ?><br />
				<input type="text"
					id="edit-menu-item-peyvast-logout-redirect-<?php echo esc_attr( (string) $item_id ); ?>"
					class="widefat code edit-menu-item-peyvast-logout-redirect"
					name="peyvast-auth-logout-redirect[<?php echo esc_attr( (string) $item_id ); ?>]"
					value="<?php echo esc_attr( $redirect ); ?>"
					placeholder="<?php echo esc_attr__( 'Leave empty to use Peyvast Auth logout settings', 'peyvast-auth' ); ?>" />
			</label>
		</p>
		<?php
	}

	public static function save_custom_fields( $menu_id, $menu_item_db_id, $args ): void {
		if ( ! current_user_can( 'edit_theme_options' ) ) {
			return;
		}
		$menu_item_db_id = absint( $menu_item_db_id );
		if ( $menu_item_db_id <= 0 ) {
			return;
		}
		$url = is_array( $args ) && isset( $args['menu-item-url'] )
			? (string) $args['menu-item-url']
			: (string) get_post_meta( $menu_item_db_id, '_menu_item_url', true );
		if ( ! self::is_logout_url_marker( $url ) ) {
			return;
		}
		if ( ! isset( $_POST['peyvast-auth-logout-redirect'] ) || ! is_array( $_POST['peyvast-auth-logout-redirect'] ) ) {
			return;
		}
		$raw = isset( $_POST['peyvast-auth-logout-redirect'][ $menu_item_db_id ] )
			? trim( sanitize_text_field( wp_unslash( (string) $_POST['peyvast-auth-logout-redirect'][ $menu_item_db_id ] ) ) )
			: '';
		if ( $raw === '' ) {
			delete_post_meta( $menu_item_db_id, self::META_REDIRECT );
			return;
		}
		$sanitized = ( 'current' === strtolower( $raw ) || str_starts_with( $raw, '/' ) ) ? $raw : esc_url_raw( $raw );
		if ( $sanitized !== '' ) {
			update_post_meta( $menu_item_db_id, self::META_REDIRECT, $sanitized );
		} else {
			delete_post_meta( $menu_item_db_id, self::META_REDIRECT );
		}
	}

	public static function setup_nav_menu_item( $menu_item ) {
		if ( is_admin() && self::is_logout_item( $menu_item ) ) {
			$menu_item->type_label = __( 'Peyvast Auth', 'peyvast-auth' );
		}
		return $menu_item;
	}

	public static function filter_menu_objects( array $items, $args ): array {
		if ( is_admin() ) {
			return $items;
		}
		return self::transform_menu_items( $items );
	}

	public static function filter_get_menu_items( $items, $menu, $args ) {
		if ( ! is_array( $items ) || is_admin() || wp_doing_ajax() || ( function_exists( 'wp_is_serving_rest_request' ) && wp_is_serving_rest_request() ) ) {
			return $items;
		}
		return self::transform_menu_items( $items );
	}

	public static function render_navigation_link_block( string $block_content, array $block ): string {
		$raw_url = isset( $block['attrs']['url'] ) && is_string( $block['attrs']['url'] ) ? trim( $block['attrs']['url'] ) : '';
		if ( $raw_url === '' || ! self::is_logout_url_marker( $raw_url ) ) {
			return $block_content;
		}
		if ( ! is_user_logged_in() ) {
			return '';
		}
		$logout_url = Plugin::logout_url( self::redirect_from_marker( $raw_url ) );
		if ( $logout_url === '' ) {
			return '';
		}
		return str_replace(
			array( esc_attr( $raw_url ), esc_url( $raw_url ), $raw_url ),
			esc_url( $logout_url ),
			$block_content
		);
	}

	private static function transform_menu_items( array $items ): array {
		$logged_in = is_user_logged_in();
		foreach ( $items as $key => $item ) {
			if ( ! self::is_logout_item( $item ) ) {
				continue;
			}
			if ( ! $logged_in ) {
				unset( $items[ $key ] );
				continue;
			}
			$redirect = self::redirect_for_item( $item );
			$url      = Plugin::logout_url( $redirect );
			if ( $url === '' ) {
				unset( $items[ $key ] );
				continue;
			}
			$item->url = $url;
		}
		return $items;
	}

	private static function is_logout_item( $item ): bool {
		return is_object( $item ) && isset( $item->url ) && is_string( $item->url ) && self::is_logout_url_marker( $item->url );
	}

	private static function is_logout_url_marker( string $url ): bool {
		$url = trim( $url );
		return str_starts_with( $url, self::HASH_PREFIX ) || false !== stripos( $url, self::LEGACY_MARKER );
	}

	private static function redirect_for_item( $item ): string {
		$item_id = isset( $item->ID ) ? absint( $item->ID ) : 0;
		if ( $item_id > 0 ) {
			$meta = trim( (string) get_post_meta( $item_id, self::META_REDIRECT, true ) );
			if ( $meta !== '' ) {
				return $meta;
			}
		}
		return self::redirect_from_marker( (string) ( $item->url ?? '' ) );
	}

	private static function redirect_from_marker( string $url ): string {
		$query = (string) wp_parse_url( $url, PHP_URL_QUERY );
		if ( $query === '' && false !== strpos( $url, '?' ) ) {
			$query = substr( $url, strpos( $url, '?' ) + 1 );
		}
		if ( $query === '' ) {
			return '';
		}
		wp_parse_str( $query, $params );
		return isset( $params['redirect_to'] ) && is_scalar( $params['redirect_to'] ) ? trim( (string) $params['redirect_to'] ) : '';
	}
}
