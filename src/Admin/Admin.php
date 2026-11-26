<?php
/**
 * Admin shell: menu, pages, and module toggles.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Admin;

use Vakanssi\Modules\Pipeline\InboxPage;

use Vakanssi\Core\Branding;
use Vakanssi\Core\Container;
use Vakanssi\Core\DesignTokens;
use Vakanssi\Modules\Core\UnavailableScreenRedirect;
use Vakanssi\Modules\Intake\Spam\AntispamSettings;
use Vakanssi\Modules\Intake\Spam\SpamProviderResolver;
use Vakanssi\Modules\Jobs\PermalinkBase;
use Vakanssi\Modules\Jobs\SeoCoexistence;
use Vakanssi\Security\Capabilities;
use Vakanssi\Support\EmailInput;
use Vakanssi\Support\PlainText;
use Vakanssi\Support\SanitizeOnce;
use Vakanssi\Support\Svg;
use Vakanssi\Support\WordPressDirs;
use Vakanssi\Security\ProtectedStorage;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers the wp-admin surface for the plugin.
 *
 * In the foundation build this is a thin shell: a top-level menu with a
 * Dashboard (health + getting-started), a Modules screen (enable/disable feature
 * modules), and a Settings screen. Rich React screens (Kanban, candidate drawer)
 * mount inside these pages in later phases.
 */
class Admin {

	/**
	 * Top-level menu / page slug.
	 */
	const MENU_SLUG = 'vakanssi';

	/**
	 * Src-less script handle carrying the sidebar menu's inline behaviour
	 * (see {@see docs_menu_link_target()}).
	 */
	const MENU_SCRIPT_HANDLE = 'vakanssi-admin-menu';

	/**
	 * Settings option name (array).
	 */
	const SETTINGS_OPTION = 'vakanssi_settings';

	/**
	 * Settings API group the tab forms post to. Module tabs that mix
	 * `vakanssi_settings` fields with their own option register that option
	 * into this group too, so one form saves both (see AntispamSettingsPage).
	 */
	const SETTINGS_GROUP = 'vakanssi_settings_group';

	/**
	 * Which `vakanssi_settings` keys each Settings tab's form edits.
	 *
	 * The option is one array but is edited from three different tab forms;
	 * each form posts a hidden `_scope` marker naming its tab, and
	 * {@see sanitize_settings()} only rebuilds the keys listed for that scope,
	 * preserving every stored key outside it. A form that edits a key its
	 * scope does not list would silently reset it — keep this map in sync
	 * with the tab render methods.
	 */
	const SETTINGS_SCOPES = array(
		'general'     => array(
			'company_name',
			'company_logo_id',
			'purge_on_uninstall',
			'retention_months_consent',
			'retention_months_no_consent',
			'retention_note_on_form',
		),
		'jobs'        => array(
			'jobposting_schema_owner',
			'single_hide_date',
			'single_hide_author',
			'hidden_detail_fields',
			'hide_job_details',
			'hide_related',
			'hide_apply_jump',
			'careers_apply_button',
			'expired_hide_description',
			'expired_hide_closing_date',
			'permalink_base',
			'disable_archive',
			'single_template',
			'disable_frontend_css',
		),
		'application' => array(
			'cv_file_types',
			'cv_max_upload_mb',
			'enable_linkedin',
			'proxy_mode',
		),
	);

	/**
	 * Settings tabs a module contributes: tab id => the id of the module that
	 * registers it.
	 *
	 * A module that is off registers nothing, so its tab id is then unknown to
	 * the settings registry. This map is how the missing-tab notice tells "that
	 * feature is off" apart from "there is no such tab": a tab id that merely
	 * equals a module id (`notes`, `privacy`) is not a tab. Pinned against the
	 * running registry by MissingTabNoticeTest.
	 */
	const MODULE_SETTINGS_TABS = array(
		'application'      => 'intake',
		'emails'           => 'email',
		'interviews'       => 'interviews',
		'pipeline'         => 'pipeline',
	);

	/**
	 * Mime types the company logo accepts — the email-safe raster set. SVG is
	 * not rendered by Gmail/Outlook; WebP is not rendered by Outlook desktop.
	 */
	const LOGO_MIME_TYPES = array( 'image/png', 'image/jpeg', 'image/gif' );

	/**
	 * Transient key caching the Hiring menu's pending-count bubble.
	 */
	const MENU_COUNT_TRANSIENT = 'vakanssi_menu_count';

	/**
	 * Transient holding the current generation of the per-user menu counts.
	 *
	 * A new value is written on every event that clears the shared count, so
	 * every per-user count cached under an older generation stops matching.
	 */
	const MENU_COUNT_GENERATION_TRANSIENT = 'vakanssi_menu_count_gen';

	/**
	 * Prefix of the per-user transient caching a scoped reader's menu count;
	 * the user id follows it.
	 */
	const MENU_COUNT_USER_TRANSIENT_PREFIX = 'vakanssi_menu_count_u';

	/**
	 * Service container.
	 *
	 * @var Container
	 */
	private $container;

	/**
	 * Constructor.
	 *
	 * @param Container $container Service container.
	 */
	public function __construct( Container $container ) {
		$this->container = $container;
	}

	/**
	 * Hook the admin surface.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_menu', array( $this, 'register_config_menu' ), 90 );
		// Last, after every submenu (core's, the CPT's, any module's) is in place.
		add_action( 'admin_menu', array( $this, 'lead_with_hiring_hq' ), PHP_INT_MAX );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'vakanssi/settings/tabs', array( $this, 'register_core_tabs' ) );
		add_action( 'admin_post_vakanssi_toggle_module', array( $this, 'handle_toggle_module' ) );
		add_action( 'admin_post_vakanssi_compat_test', array( $this, 'handle_compat_test' ) );
		add_action( 'admin_post_vakanssi_storage_recheck', array( $this, 'handle_storage_recheck' ) );
		add_action( 'admin_post_vakanssi_storage_snooze', array( $this, 'handle_storage_snooze' ) );
		add_action( 'admin_post_vakanssi_email_test', array( $this, 'handle_email_test' ) );
		add_action( 'wp_ajax_vakanssi_antispam_test', array( $this, 'handle_antispam_test' ) );
		add_action( 'admin_post_vakanssi_reset_data', array( $this, 'handle_reset_data' ) );
		add_action( 'admin_post', array( $this, 'redirect_oversized_upload' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'admin_notices', array( $this, 'maybe_storage_notice' ) );
		add_action( 'enqueue_block_editor_assets', array( StorageNotice::class, 'enqueue_editor_notice' ) );
		add_action( 'admin_notices', array( $this, 'maybe_module_boot_failure_notice' ) );
		add_action( 'in_admin_header', array( $this, 'suppress_foreign_admin_notices' ) );
		add_action( 'admin_page_access_denied', array( $this, 'redirect_legacy_settings' ) );
		add_filter( 'plugin_action_links_' . VAKANSSI_PLUGIN_BASENAME, array( $this, 'add_settings_action_link' ) );
		add_filter( 'plugin_row_meta', array( $this, 'add_row_meta_links' ), 10, 2 );
		add_action( 'admin_enqueue_scripts', array( $this, 'docs_menu_link_target' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'docs_menu_link_style' ) );
	}

	/**
	 * Visually hidden text telling a screen-reader user that a link opens a new tab.
	 *
	 * @return string Escaped markup for the end of a link's label.
	 */
	public static function new_tab_hint() {
		return sprintf(
			' <span class="screen-reader-text">%s</span>',
			esc_html__( '(opens in a new tab)', 'vakanssi' )
		);
	}

	/**
	 * Add Documentation and Troubleshooting links to the plugin's row on the
	 * Plugins screen, in the meta line under the description.
	 *
	 * @param mixed  $meta Existing meta links (array of HTML strings).
	 * @param string $file Plugin basename the row belongs to.
	 * @return mixed Meta links, ours appended on the Vakanssi row.
	 */
	public function add_row_meta_links( $meta, $file ) {
		if ( VAKANSSI_PLUGIN_BASENAME !== $file || ! is_array( $meta ) ) {
			return $meta;
		}

		$meta[] = sprintf(
			'<a href="%s" target="_blank" rel="noopener noreferrer">%s%s</a>',
			esc_url( vakanssi_docs_url() ),
			esc_html__( 'Documentation', 'vakanssi' ),
			self::new_tab_hint()
		);
		$meta[] = sprintf(
			'<a href="%s" target="_blank" rel="noopener noreferrer">%s%s</a>',
			esc_url( vakanssi_docs_url( 'help/troubleshooting' ) ),
			esc_html__( 'Troubleshooting', 'vakanssi' ),
			self::new_tab_hint()
		);

		return $meta;
	}

	/**
	 * Add a "Settings" link to the plugin's row on the Plugins screen, beside
	 * the Activate/Deactivate action.
	 *
	 * @param mixed $links Existing action links (array of HTML strings).
	 * @return mixed Links with a Settings link prepended (and, on the wordpress.org
	 *               edition, a Pricing link appended).
	 */
	public function add_settings_action_link( $links ) {
		if ( ! is_array( $links ) || ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			return $links;
		}

		$settings_link = sprintf(
			'<a href="%s">%s</a>',
			esc_url( admin_url( 'admin.php?page=' . self::MENU_SLUG . '-settings' ) ),
			esc_html__( 'Settings', 'vakanssi' )
		);
		array_unshift( $links, $settings_link );
		$links[] = sprintf(
			'<a href="%s" target="_blank" rel="noopener noreferrer">%s%s</a>',
			esc_url( self::PRICING_URL ),
			esc_html__( 'Pricing', 'vakanssi' ),
			self::new_tab_hint()
		);

		return $links;
	}

	/**
	 * Where the separate plugin with more features is described: our own site,
	 * with no tracking parameters.
	 */
	const PRICING_URL = 'https://vakanssi.com/#pricing';

	/**
	 * Render the one static line at the foot of the Settings screen that says a
	 * separate plugin with more features exists. Not shown on any other screen,
	 * not a notice, and nothing in this plugin is locked or limited by it.
	 *
	 * @return void
	 */
	private function render_more_features_line() {
		?>
		<p class="vakanssi-more-features">
			<?php
			echo wp_kses(
				sprintf(
					/* translators: %s: link to the Vakanssi pricing page. */
					__( 'A separate plugin with more features is on the way. Everything here stays free. %s', 'vakanssi' ),
					sprintf(
						'<a href="%s" target="_blank" rel="noopener noreferrer">%s%s</a>',
						esc_url( self::PRICING_URL ),
						esc_html__( 'See what it adds', 'vakanssi' ),
						self::new_tab_hint()
					)
				),
				array(
					'a'    => array(
						'href'   => true,
						'target' => true,
						'rel'    => true,
					),
					'span' => array( 'class' => true ),
				)
			);
			?>
		</p>
		<?php
	}

	/**
	 * Hook the menu-count cache invalidation listeners.
	 *
	 * Unlike {@see register()}, this must run on EVERY request type (admin,
	 * REST, front-end, cron) — not just is_admin() ones. The mutations that
	 * invalidate the cache (a new application, a stage move, a deletion, a
	 * first view) most commonly happen via the REST API (board drag, drawer
	 * open) or other non-admin contexts, where is_admin() is false. Gating
	 * these on is_admin() left the bubble stale for up to the full 5-minute
	 * TTL after the most common mutation. The listeners are four trivial
	 * delete_transient() calls, so the cost on non-admin requests is
	 * negligible.
	 *
	 * @return void
	 */
	public function register_cache_invalidation() {
		add_action( 'vakanssi/application/created', array( $this, 'invalidate_menu_count' ), 10, 3 );
		add_action( 'vakanssi/application/stage_changed', array( $this, 'invalidate_menu_count' ), 10, 4 );
		add_action( 'vakanssi/application/deleted', array( $this, 'invalidate_menu_count' ) );
		add_action( 'vakanssi/application/viewed', array( $this, 'invalidate_menu_count' ) );
		add_action( 'vakanssi/application/updated', array( $this, 'invalidate_menu_count_on_status' ), 10, 2 );
		add_action( 'vakanssi/application/assigned', array( $this, 'invalidate_menu_count' ) );
		add_action( 'vakanssi/import/completed', array( $this, 'invalidate_menu_count' ) );
		add_action( 'vakanssi/retention/purged', array( $this, 'invalidate_menu_count' ) );
	}

	/**
	 * Invalidate the menu count when an application's status changed in place.
	 *
	 * Withdrawing or reopening an application sets its status without a stage
	 * move, so only `vakanssi/application/updated` reports it, with `status` in
	 * the changed-field list. The other field edits that action reports cannot
	 * change the count.
	 *
	 * @param int   $application_id Application id.
	 * @param mixed $changed        Changed field names.
	 * @return void
	 */
	public function invalidate_menu_count_on_status( $application_id, $changed = array() ) {
		unset( $application_id );
		if ( is_array( $changed ) && in_array( 'status', $changed, true ) ) {
			$this->invalidate_menu_count();
		}
	}

	/**
	 * Invalidate the cached Hiring menu pending-count so it recomputes on next
	 * render. Hooked on every domain event that can change unviewed(): a new
	 * application, a stage move, a deletion, a first view, a status change in
	 * place, a finished import, a retention purge, or (for scoped readers) an
	 * assignment. Writes
	 * that fire none of these (sample content, a stage changing type) wait
	 * for the 5-minute expiry.
	 *
	 * @return void
	 */
	public function invalidate_menu_count() {
		delete_transient( self::MENU_COUNT_TRANSIENT );
	}

	/**
	 * Map a retired settings/modules slug to its tabbed Settings/Tools URL.
	 *
	 * This seam only covers retired `?page=` slugs (it hooks
	 * admin_page_access_denied, which never fires for a registered page).
	 * Renamed TAB ids are aliased in-page instead — see the `$aliases` map in
	 * {@see render_settings()}.
	 *
	 * Status + Features moved out of Settings onto the Tools screen (Task 3
	 * of the Tools-screen plan), so their legacy slug(s) must resolve to a
	 * `vakanssi-tools` URL rather than tabbed Settings; every other legacy
	 * slug is unaffected and keeps mapping to Settings.
	 *
	 * The standalone CSV importer submenu (`vakanssi-import-csv`) was removed
	 * in Task 4 of the Tools-screen plan — it now hosts inline in Hiring →
	 * Tools → Import, so a bookmark to the old slug is covered here.
	 * `vakanssi-import` (the competitor-migration screen) is included too for
	 * symmetry, though in practice it still resolves directly: it keeps its
	 * hidden, parent-less `add_submenu_page()` registration (see
	 * {@see \Vakanssi\Modules\Import\ImportPage::menu()}) for deep-link
	 * stability, so `admin_page_access_denied` never fires for it — this map
	 * entry only matters if that registration is ever dropped.
	 *
	 * @param array<string, mixed> $get Sanitised request vars; only `page` is read.
	 * @return string|null Redirect URL, or null when no mapping applies.
	 */
	public static function legacy_settings_redirect_url( array $get ) {
		$map  = array(
			'vakanssi-emails'        => 'emails',
			'vakanssi-scheduling'    => 'interviews',
			'vakanssi-modules'       => 'features',
			'vakanssi-import'        => 'import',
			'vakanssi-import-csv'    => 'import',
		);
		$page = isset( $get['page'] ) ? (string) $get['page'] : '';
		if ( ! isset( $map[ $page ] ) ) {
			return null;
		}

		$tab        = $map[ $page ];
		$tools_tabs = array( 'features', 'status', 'import' );
		$base       = in_array( $tab, $tools_tabs, true ) ? self::MENU_SLUG . '-tools' : self::MENU_SLUG . '-settings';

		return add_query_arg(
			array(
				'page' => $base,
				'tab'  => $tab,
			),
			admin_url( 'admin.php' )
		);
	}

	/**
	 * Redirect retired settings/modules URLs to the tabbed Settings screen.
	 *
	 * Hooked on admin_page_access_denied because the menu access-check wp_die
	 * (wp-admin/includes/menu.php) fires BEFORE admin_init for an unregistered
	 * ?page= slug.
	 *
	 * @return void
	 */
	public function redirect_legacy_settings() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only redirect of a bookmarked URL.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		$url  = self::legacy_settings_redirect_url( array( 'page' => $page ) );
		if ( null !== $url ) {
			wp_safe_redirect( $url );
			exit;
		}
	}

	/**
	 * Warn (on the plugin's own screens) when candidate files are web-reachable.
	 *
	 * Shown only when storage is inside the web root AND direct HTTP access was not
	 * confirmed blocked — typically a default Nginx host missing the deny rule.
	 * How loud it is depends on whether anything is at stake yet: see
	 * {@see StorageNotice}.
	 *
	 * @return void
	 */
	public function maybe_storage_notice() {
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			return;
		}
		// Only on our screens, to avoid nagging across all of wp-admin.
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || false === strpos( (string) $screen->id, self::MENU_SLUG ) ) {
			return;
		}

		$storage = $this->container->get( 'storage' );
		if ( ! $storage->has_valid_location() ) {
			echo '<div class="notice notice-error"><p><strong>'
				. esc_html__( 'Vakanssi: candidate files cannot be stored', 'vakanssi' ) . '</strong> '
				. esc_html( $storage->invalid_location_message() )
				. '</p></div>';
			return;
		}
		// Refresh a stale check here, for a site owner, rather than during an
		// applicant's upload (see ProtectedStorage::may_verify_now()).
		$storage->ensure();
		StorageNotice::render( $storage );
	}

	/**
	 * Warn admins when one or more modules threw during boot() this request.
	 *
	 * A broken module is isolated (see ModuleRegistry::load()) so the rest of
	 * the site keeps working, but the failure is otherwise silent apart from
	 * the error log — surface it here so it gets noticed and fixed. Shown across
	 * wp-admin (not just our own screens) since the failure can affect any part
	 * of the site.
	 *
	 * @return void
	 */
	public function maybe_module_boot_failure_notice() {
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			return;
		}

		$failures = $this->container->get( 'modules' )->boot_failures();
		if ( empty( $failures ) ) {
			return;
		}

		foreach ( array_keys( $failures ) as $module_id ) {
			echo '<div class="notice notice-error"><p>' . esc_html(
				sprintf(
					/* translators: %s: module id. */
					__( 'The Vakanssi module “%s” failed to load and was disabled for this request. Check the error log.', 'vakanssi' ),
					$module_id
				)
			) . '</p></div>';
		}
	}

	/**
	 * Give Vakanssi's own admin screens a distraction-free surface by removing
	 * other plugins' admin notices there.
	 *
	 * WordPress admin-notice hooks (`admin_notices`, `all_admin_notices`) are
	 * global: they fire on every admin page, so any other plugin can print review
	 * nags, upsells, and warnings onto our pipeline and settings screens. On our
	 * OWN screens we remove only third-party notices — every WordPress CORE notice
	 * (update nag, maintenance/recovery nags, paused plugins, privacy policy) and
	 * every Vakanssi notice (import prompts, permalink/SEO conflict warnings,
	 * storage) is preserved, so we never hide a message the admin
	 * needs to act on. See is_protected_notice_callback(). Runs on
	 * `in_admin_header`, which fires after every notice is registered but before
	 * any is printed. Filterable so a site can opt out.
	 *
	 * @return void
	 */
	public function suppress_foreign_admin_notices() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || false === strpos( (string) $screen->id, self::MENU_SLUG ) ) {
			return;
		}

		/**
		 * Filter whether Vakanssi hides other plugins' admin notices on its own screens.
		 *
		 * @param bool       $suppress Whether to remove foreign admin notices. Default true.
		 * @param \WP_Screen $screen   The current admin screen.
		 */
		if ( ! apply_filters( 'vakanssi/admin/suppress_foreign_notices', true, $screen ) ) {
			return;
		}

		// Resolved once for the whole sweep, not once per callback.
		$own   = $this->normalised_dir( VAKANSSI_SRC_DIR );
		$roots = $this->theme_roots();
		$core  = $this->core_dirs();

		foreach ( array( 'admin_notices', 'all_admin_notices' ) as $hook ) {
			$this->remove_foreign_notice_callbacks( $hook, $roots, $own, $core );
		}
	}

	/**
	 * Remove third-party callbacks from an admin-notice hook, leaving every
	 * WordPress-core and Vakanssi notice intact.
	 *
	 * @param string             $hook  Notice hook name.
	 * @param array<int, string> $roots Theme roots, from theme_roots().
	 * @param string             $own   This plugin's own `src/` directory.
	 * @param array<int, string> $core  Core directories, from core_dirs().
	 * @return void
	 */
	private function remove_foreign_notice_callbacks( $hook, array $roots, $own, array $core ) {
		global $wp_filter;

		if ( empty( $wp_filter[ $hook ] ) || ! ( $wp_filter[ $hook ] instanceof \WP_Hook ) ) {
			return;
		}

		// Snapshot before removing: remove_action() mutates $wp_filter mid-iteration.
		$foreign = array();
		foreach ( $wp_filter[ $hook ]->callbacks as $priority => $callbacks ) {
			foreach ( $callbacks as $callback ) {
				if ( ! $this->is_protected_notice_callback( $callback['function'], $roots, $own, $core ) ) {
					$foreign[] = array( $callback['function'], $priority );
				}
			}
		}

		foreach ( $foreign as $entry ) {
			remove_action( $hook, $entry[0], $entry[1] );
		}
	}

	/**
	 * Whether an admin-notice callback must be preserved.
	 *
	 * Protected = declared inside WordPress core, or inside Vakanssi. Removed =
	 * declared inside a plugin, a must-use plugin or a theme, which is where the
	 * third-party marketing clutter this feature exists to hide comes from.
	 * Anything attributable to neither is kept: see the note on drop-ins below.
	 *
	 * The test is written the other way round, and only through WordPress's own
	 * directory FUNCTIONS, because the handbook page this review finding comes
	 * from lists `WP_CONTENT_DIR` and `WP_PLUGIN_DIR` among the constants that
	 * "should not be used directly by plugins or themes":
	 *
	 * - `plugin_basename()` strips `WP_PLUGIN_DIR` and `WPMU_PLUGIN_DIR`, and
	 *   first maps a real path back through core's own symlink registry
	 *   (`$wp_plugin_paths`). A return value that differs from the path handed
	 *   in therefore means "this file lives in a plugin or a must-use plugin",
	 *   including a symlinked one, which a hardcoded path comparison gets wrong
	 *   (the same handbook page warns about exactly that).
	 * - `get_theme_roots()` plus `get_theme_root()` give every REGISTERED theme
	 *   root absolutely, not just the default one, so a theme in a directory
	 *   added by `register_theme_directory()` is attributed too.
	 *
	 * Core is decided FIRST, and separately, from the directories {@see core_dirs()}
	 * reports: `wp-includes` and `wp-admin`, both found by reflecting core
	 * functions rather than by building a path out of `ABSPATH`. Letting core
	 * notices fall through the plugin and theme tests instead is exactly what
	 * hid them: `plugin_basename()` rewrites any path that merely begins with a
	 * registered real directory, so with a plugin symlinked above the install
	 * core's own files came back looking like plugin files. No path into a core
	 * directory is built anywhere in this file.
	 *
	 * What this gives up: a drop-in (`db.php`, `object-cache.php`,
	 * `advanced-cache.php`) sits directly in the content directory, and
	 * WordPress exposes no function returning that directory. A drop-in's
	 * notice is therefore kept. That is the safe direction, and the plugin that
	 * installed the drop-in prints its own notices from its plugin directory.
	 *
	 * Attribution is by the callback's DECLARING FILE, not by name or namespace,
	 * because the previous name-based rule could only attribute array callbacks
	 * and `Class::method` strings. Core registers its most important nags as
	 * PLAIN FUNCTIONS — `update_nag`, `maintenance_nag`, `wp_recovery_mode_nag`,
	 * `paused_plugins_notice` — so every one of them evaluated as foreign, and an
	 * admin sitting on a Vakanssi screen could not see "WordPress X.Y is
	 * available" or that a plugin had been paused by a fatal error. Core's
	 * notices are never ours to suppress.
	 *
	 * The `Vakanssi\` namespace check is kept as a fallback for callbacks whose
	 * file cannot be resolved (e.g. a class defined at runtime).
	 *
	 * @param mixed              $function The registered callback.
	 * @param array<int, string> $roots    Theme roots, from theme_roots().
	 * @param string             $own      This plugin's own `src/` directory.
	 * @param array<int, string> $core     Core directories, from core_dirs().
	 * @return bool True to keep the callback.
	 */
	private function is_protected_notice_callback( $function, array $roots, $own, array $core ) {
		$class = '';

		if ( is_array( $function ) && isset( $function[0] ) ) {
			$class = is_object( $function[0] ) ? get_class( $function[0] ) : (string) $function[0];
		} elseif ( is_string( $function ) && false !== strpos( $function, '::' ) ) {
			$class = strstr( $function, '::', true );
		}

		if ( '' !== $class && 0 === strpos( ltrim( $class, '\\' ), 'Vakanssi\\' ) ) {
			return true;
		}

		$file = $this->callback_file( $function );
		if ( '' === $file ) {
			// Unattributable — keep the previous, conservative behaviour and treat
			// it as foreign so the decluttering intent still holds.
			return false;
		}

		$normalised = wp_normalize_path( $file );

		if ( '' !== $own && 0 === strpos( $normalised, $own ) ) {
			return true;
		}

		// WordPress's own code, located by reflection rather than by building a
		// path into a core directory. This has to be decided BEFORE the plugin
		// test below, which cannot be trusted about core files: see
		// is_plugin_file().
		foreach ( $core as $dir ) {
			if ( 0 === strpos( $normalised, $dir ) ) {
				return true;
			}
		}

		if ( $this->is_plugin_file( $normalised ) ) {
			return false;
		}

		foreach ( $roots as $root ) {
			if ( 0 === strpos( $normalised, $root ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether a file lives in a plugin or a must-use plugin.
	 *
	 * `plugin_basename()` strips `WP_PLUGIN_DIR` and `WPMU_PLUGIN_DIR` and
	 * first maps a real path back through core's symlink registry
	 * (`$wp_plugin_paths`), which is what makes a symlinked plugin directory
	 * attributable at all. It is a FORMATTER for paths already known to be
	 * plugin files, though, so on its own it is not a test: it rewrites any
	 * path that merely begins with a registered real directory, with no path
	 * boundary. A plugin symlinked to an ancestor of the WordPress install
	 * (`wp-content/plugins/mono` -> `/srv/app`, WordPress in `/srv/app/wp`)
	 * makes core's own files come back rewritten, and every core notice was
	 * hidden: the exact bug this feature was fixed for. A registered real
	 * directory that is a plain string prefix of the install path does the
	 * same.
	 *
	 * That is why the caller settles core FIRST, from {@see core_dirs()}. This
	 * is only ever asked about a file already known not to be core, which is
	 * the question plugin_basename() can answer.
	 *
	 * Known and accepted: a symlinked SINGLE-FILE plugin is kept rather than
	 * hidden, because core's `wp_register_plugin_realpath()` declines to
	 * register a real path when the file sits directly in the plugins
	 * directory. That fails in the safe direction.
	 *
	 * @param string $normalised `wp_normalize_path()`ed absolute file path.
	 * @return bool
	 */
	private function is_plugin_file( $normalised ) {
		return plugin_basename( $normalised ) !== trim( $normalised, '/' );
	}

	/**
	 * Every registered theme root, absolute and trailing-slashed.
	 *
	 * `get_theme_roots()` returns the string `/themes` when only one theme
	 * directory is registered and a map of theme directory to root when more
	 * are, so the keys are fed back through `get_theme_root()` to get absolute
	 * paths, and the no-argument call covers the single-root case.
	 *
	 * `theme_root` is a public filter and nothing validates what comes back, so
	 * a root pointing at WordPress itself is possible. That is handled by the
	 * caller settling core first, from {@see core_dirs()}, rather than by
	 * second-guessing the filter here.
	 *
	 * Resolved once per sweep by the caller and passed down, rather than per
	 * callback: is_protected_notice_callback() runs for every callback on both
	 * notice hooks, and each root costs a realpath() syscall. The class holds no
	 * state, so this is a parameter rather than a cached property.
	 *
	 * @return array<int, string> Normalised, trailing-slashed absolute paths.
	 */
	private function theme_roots() {
		$candidates = array();

		if ( function_exists( 'get_theme_roots' ) ) {
			$registered = get_theme_roots();
			if ( is_array( $registered ) ) {
				foreach ( array_keys( $registered ) as $theme_dir ) {
					$candidates[] = get_theme_root( (string) $theme_dir );
				}
			}
		}

		if ( function_exists( 'get_theme_root' ) ) {
			$candidates[] = get_theme_root();
		}

		$roots = array();
		foreach ( $candidates as $candidate ) {
			// realpath, because callback_file() returns a resolved path: a
			// symlinked themes directory would otherwise never match.
			$root = $this->normalised_dir( $candidate );

			if ( '' === $root || '/' === $root || in_array( $root, $roots, true ) ) {
				continue;
			}

			$roots[] = $root;
		}

		return $roots;
	}

	/**
	 * The directories WordPress's own code lives in, trailing-slashed.
	 *
	 * Found by reflecting core FUNCTIONS, so no path is ever built out of
	 * `ABSPATH` or `WPINC`. BOTH core directories have to be represented, and
	 * each to its proper depth:
	 *
	 * - `wp-includes`, from `add_action`. Not optional: `new_user_email_admin_notice()`
	 *   is a real `admin_notices` callback declared in `wp-includes/user.php`,
	 *   and an admin has to act on it.
	 * - `wp-admin`, from the PARENT of the directory `get_plugin_data` and
	 *   `update_nag` are declared in. The nags themselves live in
	 *   `wp-admin/includes`, but stopping there left `wp-admin/*.php`,
	 *   `wp-admin/network`, `wp-admin/user` and `wp-admin/maint` outside core,
	 *   so a notice declared in any of them could be suppressed under an
	 *   unusual layout.
	 *
	 * The only parent ever taken is one named `wp-admin`, reached from a
	 * directory named `includes` inside it. Walking up unconditionally would
	 * reach the WordPress ROOT from `wp-includes`, and the root holds
	 * `wp-content/plugins`: treating it as core would make every plugin's
	 * notice look like core's and the feature would suppress nothing at all.
	 * Checking the names is what makes the walk safe, rather than any guess
	 * about where this plugin happens to live, which on a symlinked install is
	 * not under the WordPress root at all.
	 *
	 * Both names are checked, not just the parent's: with only the parent
	 * checked, a WordPress install whose own root directory happened to be
	 * named `wp-admin` reached the root through `wp-includes` and silently
	 * disabled suppression altogether. No supported layout produces that, since
	 * `wp-includes` cannot be relocated, but the second check costs nothing.
	 *
	 * `add_action` is always loaded. The admin includes are loaded on every
	 * wp-admin request, and `in_admin_header` fires nowhere else, so in
	 * practice all three resolve; whichever does contributes.
	 *
	 * @return array<int, string>
	 */
	private function core_dirs() {
		$dirs = array();

		foreach ( array( 'add_action', 'get_plugin_data', 'update_nag' ) as $function ) {
			$dir = WordPressDirs::declaring_dir( $function );
			if ( '' === $dir ) {
				continue;
			}

			$parent     = wp_normalize_path( dirname( $dir ) );
			$candidates = array( $dir );

			// Only ever `wp-admin` itself, and only from an `includes`
			// directory inside it: see the docblock on why walking up without
			// checking both names would be unsafe.
			if ( 'includes' === basename( $dir ) && 'wp-admin' === basename( $parent ) ) {
				$candidates[] = $parent;
			}

			foreach ( $candidates as $candidate ) {
				$candidate = trailingslashit( $candidate );

				if ( '/' === $candidate || in_array( $candidate, $dirs, true ) ) {
					continue;
				}

				$dirs[] = $candidate;
			}
		}

		return $dirs;
	}

	/**
	 * Resolve a directory to the form callback_file() returns, or '' if missing.
	 *
	 * Both sides of the comparison must be resolved the same way, because
	 * callback_file() hands back a `realpath()` result: without this, a
	 * symlinked directory would never match. Separators are normalised to `/`
	 * so the result is comparable with `wp_normalize_path()` output on Windows.
	 *
	 * @param string $path Directory path.
	 * @return string Trailing-slashed absolute path, or ''.
	 */
	private function normalised_dir( $path ) {
		$real = realpath( (string) $path );

		return false !== $real ? trailingslashit( wp_normalize_path( $real ) ) : '';
	}

	/**
	 * The file a callback is declared in, or '' when it cannot be resolved.
	 *
	 * @param mixed $function The registered callback.
	 * @return string
	 */
	private function callback_file( $function ) {
		try {
			if ( is_array( $function ) && isset( $function[0], $function[1] ) ) {
				$reflection = new \ReflectionMethod( $function[0], (string) $function[1] );
			} elseif ( is_string( $function ) && false !== strpos( $function, '::' ) ) {
				$reflection = new \ReflectionMethod( $function );
			} elseif ( is_object( $function ) && ! ( $function instanceof \Closure ) && method_exists( $function, '__invoke' ) ) {
				$reflection = new \ReflectionMethod( $function, '__invoke' );
			} elseif ( is_callable( $function ) ) {
				$reflection = new \ReflectionFunction( $function );
			} else {
				return '';
			}
		} catch ( \ReflectionException $e ) {
			return '';
		}

		$file = $reflection->getFileName();
		if ( ! is_string( $file ) || '' === $file ) {
			return ''; // Internal PHP function — not core, not ours.
		}

		$real = realpath( $file );

		return false !== $real ? $real : $file;
	}

	/**
	 * Register the menu and submenus.
	 *
	 * @return void
	 */
	public function register_menu() {
		// The Hiring menu + Dashboard are visible to anyone who can view
		// applications (recruiters, hiring managers, HR) — not just admins.
		// Modules and Settings remain administrator-level.
		$view = Capabilities::VIEW_APPLICATIONS;

		// Only ask for the badge if this reader will be shown the menu it sits
		// on. This runs on EVERY wp-admin request, before core has looked at the
		// capability below, so a reader who cannot see the menu never reaches
		// menu_count() or, on a cache miss, its query over the applications table.
		$count = current_user_can( $view ) ? $this->menu_count() : 0;
		// WordPress prints the menu title as given, so its text parts are
		// escaped here; the badge markup around them is fixed.
		$label = esc_html__( 'Hiring', 'vakanssi' );
		if ( $count > 0 ) {
			$count_i18n = number_format_i18n( $count );
			/* translators: %s: Number of new applications. */
			$count_text = sprintf( _n( '%s new application', '%s new applications', $count, 'vakanssi' ), $count_i18n );
			$label     .= sprintf(
				' <span class="awaiting-mod count-%1$d"><span class="pending-count" aria-hidden="true">%2$s</span><span class="screen-reader-text">%3$s</span></span>',
				(int) $count,
				esc_html( $count_i18n ),
				esc_html( $count_text )
			);
		}

		add_menu_page(
			__( 'Hiring HQ (Vakanssi)', 'vakanssi' ),
			$label,
			$view,
			self::MENU_SLUG,
			array( $this, 'render_dashboard' ),
			'dashicons-groups',
			26
		);

		add_submenu_page(
			self::MENU_SLUG,
			__( 'Hiring HQ', 'vakanssi' ),
			__( 'Hiring HQ', 'vakanssi' ),
			$view,
			self::MENU_SLUG,
			array( $this, 'render_dashboard' )
		);
	}

	/**
	 * Count for the Hiring menu's pending-count bubble: active applications
	 * nobody has opened yet (unviewed). The Dashboard's 'Needs review' figure
	 * stays stage-based — the two are deliberately different notions of new.
	 *
	 * Cached for 5 minutes in a transient because register_menu() runs on every
	 * wp-admin request; PipelineStats::unviewed() is only reached on a cache
	 * miss. Zero is a valid, cacheable result, so it is stored as the string '0'
	 * — get_transient() returns false for both a missing key and a stored `false`,
	 * and only a string survives that ambiguity without a sentinel.
	 *
	 * @return int
	 */
	public function menu_count() {
		$cached = get_transient( self::MENU_COUNT_TRANSIENT );
		if ( false !== $cached ) {
			return (int) $cached;
		}

		$count = $this->unviewed_count();
		set_transient( self::MENU_COUNT_TRANSIENT, (string) $count, 5 * MINUTE_IN_SECONDS );

		return $count;
	}

	/**
	 * Unviewed active applications, uncached; 0 while the pipeline module is off.
	 *
	 * @return int
	 */
	private function unviewed_count() {
		$modules = $this->container->get( 'modules' );

		return ( $modules && $modules->is_active( 'pipeline' ) )
			? ( new \Vakanssi\Modules\Pipeline\PipelineStats() )->unviewed()
			: 0;
	}

	/**
	 * Put Hiring HQ first in the Hiring submenu, so the top-level "Hiring" link
	 * opens it.
	 *
	 * WordPress points a top-level menu's link at its first submenu entry. The
	 * Jobs CPT nests under this menu (`show_in_menu`), and core adds its "All
	 * Jobs" entry from `_add_post_type_submenus()`, hooked on admin_menu at the
	 * same priority as register_menu() but earlier, so All Jobs came first and
	 * "Hiring" opened the jobs list instead of Hiring HQ, the menu's own page
	 * (and where HiringWorkspace lands hiring-only staff after login). Only the
	 * entry moves; everything else keeps its order.
	 *
	 * @return void
	 */
	public function lead_with_hiring_hq() {
		global $submenu;

		if ( empty( $submenu[ self::MENU_SLUG ] ) || ! is_array( $submenu[ self::MENU_SLUG ] ) ) {
			return;
		}

		$items = array_values( $submenu[ self::MENU_SLUG ] );
		foreach ( $items as $index => $item ) {
			if ( isset( $item[2] ) && self::MENU_SLUG === $item[2] ) {
				if ( 0 === $index ) {
					return;
				}
				array_splice( $items, $index, 1 );
				array_unshift( $items, $item );
				$submenu[ self::MENU_SLUG ] = $items; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- reordering the plugin's own submenu is the supported way to choose its landing entry.
				return;
			}
		}
	}

	/**
	 * Register the configuration submenu (Settings) last in the Hiring menu.
	 *
	 * Split from register_menu() and hooked at a late admin_menu priority (90) so
	 * these administrative screens sort after the day-to-day work screens (Jobs,
	 * Candidates, Pipeline, and any other module's screens).
	 *
	 * @return void
	 */
	public function register_config_menu() {
		$manage = Capabilities::MANAGE_SETTINGS;

		add_submenu_page(
			self::MENU_SLUG,
			__( 'Settings', 'vakanssi' ),
			__( 'Settings', 'vakanssi' ),
			$manage,
			self::MENU_SLUG . '-settings',
			array( $this, 'render_settings' )
		);

		add_submenu_page(
			self::MENU_SLUG,
			__( 'Tools', 'vakanssi' ),
			__( 'Tools', 'vakanssi' ),
			$manage,
			self::MENU_SLUG . '-tools',
			array( $this, 'render_tools' )
		);

		// External link, appended to the $submenu global directly rather than
		// through add_submenu_page(): that function passes the slug through
		// plugin_basename() → wp_normalize_path(), which collapses 'https://'
		// to 'https:/' whenever the https stream wrapper is unregistered
		// (allow_url_fopen=0, common on hardened hosts). A raw slug that has
		// no registered page hook and matches no file is rendered as the href
		// verbatim, and core's menu loader still enforces the capability in
		// position 1. Visible to everyone who can see the Hiring menu — the
		// docs serve recruiters, not just admins.
		global $submenu;
		if ( current_user_can( Capabilities::VIEW_APPLICATIONS ) && isset( $submenu[ self::MENU_SLUG ] ) ) {
			$submenu[ self::MENU_SLUG ][] = array( // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- appending a submenu entry is the supported pattern for external links.
				__( 'Documentation', 'vakanssi' ) . ' <span class="dashicons dashicons-external vakanssi-menu-external" aria-hidden="true"></span>',
				Capabilities::VIEW_APPLICATIONS,
				// Core prints an external submenu slug into href='…' as is
				// (wp-admin/menu-header.php), and the URL ends in a public filter.
				esc_url( vakanssi_docs_url() ),
			);
		}
	}

	/**
	 * Size the external-link glyph on the Documentation menu item.
	 *
	 * Attached to core's own `admin-menu` stylesheet rather than enqueued as a
	 * sheet of its own: the rule is three declarations and the menu it styles is
	 * on every admin screen, so a dedicated file would cost a request everywhere
	 * to deliver 90 bytes.
	 *
	 * @return void
	 */
	public function docs_menu_link_style() {
		if ( ! current_user_can( Capabilities::VIEW_APPLICATIONS ) ) {
			return;
		}
		wp_add_inline_style(
			'admin-menu',
			'#adminmenu .vakanssi-menu-external{font-size:12px;height:12px;width:12px;vertical-align:middle;opacity:.7}'
		);
	}

	/**
	 * Open the sidebar Documentation link in a new tab.
	 *
	 * WordPress renders external-URL submenu items as plain same-tab links with
	 * no way to pass a target, so a small script retrofits it. The href is
	 * computed from vakanssi_docs_url() so a filtered docs base keeps working.
	 * Runs on every admin page (the sidebar does too), but only for users who
	 * can actually see the menu item.
	 *
	 * The script rides the enqueue API as inline data on a src-less footer
	 * handle of its own rather than being printed as a raw <script> tag: it is
	 * one statement, so a file would cost every admin page a request to fetch
	 * ~120 bytes, and a src-less handle still gives core the tag (where a CSP
	 * nonce or a concatenation filter would attach). Footer placement is what
	 * guarantees the menu is already in the DOM when it runs.
	 *
	 * @return void
	 */
	public function docs_menu_link_target() {
		if ( ! current_user_can( Capabilities::VIEW_APPLICATIONS ) ) {
			return;
		}
		$selector = '#adminmenu a[href^="' . vakanssi_docs_url() . '"]';

		wp_register_script( self::MENU_SCRIPT_HANDLE, false, array(), VAKANSSI_VERSION, true );
		wp_enqueue_script( self::MENU_SCRIPT_HANDLE );
		wp_add_inline_script(
			self::MENU_SCRIPT_HANDLE,
			'document.querySelectorAll(' . wp_json_encode( $selector ) . ').forEach(function(a){a.target="_blank";a.rel="noopener noreferrer";});'
		);
	}

	/**
	 * Contribute the always-present Settings tabs (General, Features).
	 *
	 * @param SettingsRegistry $registry Tab registry.
	 * @return void
	 */
	public function register_core_tabs( $registry ) {
		$manage = Capabilities::MANAGE_SETTINGS;
		$registry->add(
			array(
				'id'         => 'general',
				'label'      => __( 'General', 'vakanssi' ),
				'capability' => $manage,
				'priority'   => 10,
				'render'     => array( $this, 'render_general_tab' ),
			)
		);
		// Registered here rather than from JobsModule: the Jobs module is
		// pinned always-on (JobsModule::is_togglable() is false) so module
		// gating would be meaningless, and the fields' storage, sanitizer,
		// and renderers all live on this class already.
		$registry->add(
			array(
				'id'         => 'jobs',
				'label'      => __( 'Jobs & Careers', 'vakanssi' ),
				'capability' => $manage,
				'priority'   => 20,
				'render'     => array( $this, 'render_jobs_tab' ),
			)
		);
		// Features + Status moved to the Tools screen (Task 3 of the
		// Tools-screen plan) — no longer registered as Settings tabs. The
		// render methods (render_modules / render_status_tab) stay on this
		// class; render_tools() dispatches to them directly.
	}

	/**
	 * Register the settings options with the Settings API.
	 *
	 * Options only. This screen deliberately does NOT call
	 * `add_settings_section()` / `add_settings_field()`: nothing in the plugin
	 * calls `do_settings_sections()` or `do_settings_fields()`, so a field
	 * registered that way renders nowhere. Fields are declared through
	 * {@see SettingsRegistry} (tabs) and rendered by {@see SettingsUi::row()}
	 * from the `render_*_tab()` methods, and the key must also be listed in the
	 * tab's {@see SETTINGS_SCOPES} entry or {@see sanitize_settings()} drops it
	 * on save. 29 such calls lived here until they were removed as dead code;
	 * they had never rendered anything, and their only effect was to make the
	 * canonical WordPress way look supported.
	 *
	 * `register_setting()` below IS load-bearing: it attaches the sanitize
	 * callbacks and lets `options.php` accept a POST for this group, which
	 * {@see settings_form_open()}'s `settings_fields()` nonce points at.
	 *
	 * @return void
	 */
	public function register_settings() {
		SettingsRegistry::let_settings_managers_save( self::SETTINGS_GROUP );
		register_setting(
			self::SETTINGS_GROUP,
			self::SETTINGS_OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize_settings' ),
				'default'           => array( 'purge_on_uninstall' => false ),
			)
		);

		// The careers page lives in its own option (the wizard writes it via
		// vakanssi_update_option), registered into the same group so the
		// Settings screen can repoint it without re-running the wizard.
		// Pre-seed the row non-autoloaded: options.php's bare update_option()
		// would otherwise create it autoloaded, unlike every other
		// vakanssi_* option.
		add_option( 'vakanssi_' . OnboardingWizard::CAREERS_OPTION, 0, '', false );
		register_setting(
			self::SETTINGS_GROUP,
			'vakanssi_' . OnboardingWizard::CAREERS_OPTION,
			array(
				'type'              => 'integer',
				'sanitize_callback' => array( __CLASS__, 'sanitize_careers_page_id' ),
				'default'           => 0,
			)
		);
	}

	/**
	 * Sanitize the settings array.
	 *
	 * @param mixed $input Raw input.
	 * @return array<string, mixed>
	 */
	public function sanitize_settings( $input ) {
		// WordPress can run this twice on the option's first save, the second
		// time on its own output, which has no `_scope` marker ({@see SanitizeOnce}).
		if ( SanitizeOnce::is_repeat( self::SETTINGS_OPTION, $input ) ) {
			return $input;
		}

		return SanitizeOnce::remember( self::SETTINGS_OPTION, $this->sanitize_settings_input( $input ) );
	}

	/**
	 * Sanitize one Settings form submission into the stored settings array.
	 *
	 * @param mixed $input Raw input.
	 * @return array<string, mixed>
	 */
	private function sanitize_settings_input( $input ) {
		// options.php calls update_option( <option>, null ) for every registered
		// option in the group that is absent from the POST body — a save of a
		// group form that does not include this option must preserve it, exactly
		// like sanitize_careers_page_id() does for the careers page.
		if ( ! is_array( $input ) ) {
			return (array) get_option( self::SETTINGS_OPTION, array() );
		}

		$owner = isset( $input['jobposting_schema_owner'] ) ? $input['jobposting_schema_owner'] : 'vakanssi';
		if ( ! in_array( $owner, array( 'vakanssi', 'defer', 'off' ), true ) ) {
			$owner = 'vakanssi';
		}

		$proxy_mode = isset( $input['proxy_mode'] ) ? $input['proxy_mode'] : 'off';
		if ( ! in_array( $proxy_mode, array( 'off', 'cloudflare', 'forwarded' ), true ) ) {
			$proxy_mode = 'off';
		}

		// Which template renders a single job page: Vakanssi's branded layout
		// (default) or the theme's own single template. A pure render choice —
		// no rewrite rules change, so no flush flag. {@see SingleJobTemplate}.
		$single_template = isset( $input['single_template'] ) ? $input['single_template'] : 'vakanssi';
		if ( ! in_array( $single_template, array( 'vakanssi', 'theme' ), true ) ) {
			$single_template = 'vakanssi';
		}

		$base = isset( $input['permalink_base'] ) ? sanitize_title( (string) $input['permalink_base'] ) : '';
		if ( '' === $base ) {
			$base = PermalinkBase::DEFAULT_BASE;
		}

		$disable_archive = ! empty( $input['disable_archive'] );

		// Attachment ID of the company logo; must be an email-safe raster image
		// (LOGO_MIME_TYPES) or it resets — visibly, via a settings error, since a
		// silent reset already confused a real user who picked an SVG.
		$logo_id = isset( $input['company_logo_id'] ) ? absint( $input['company_logo_id'] ) : 0;
		if ( $logo_id && ( ! wp_attachment_is_image( $logo_id ) || ! in_array( (string) get_post_mime_type( $logo_id ), self::LOGO_MIME_TYPES, true ) ) ) {
			$logo_id = 0;
			add_settings_error(
				self::SETTINGS_OPTION,
				'company_logo_mime',
				__( 'The company logo must be a PNG, JPEG, or GIF image. SVG and other formats are not displayed by email clients.', 'vakanssi' )
			);
		}

		// Accepted CV file types: keep only curated extensions, in canonical
		// order. An unchecked-everything Settings submit (marked by the hidden
		// field) falls back to PDF with a visible notice; a partial-merge flow
		// that never touched this field (wizard, permalink fix — no marker)
		// preserves the stored value, or the full default when nothing was ever
		// saved, so those flows never silently shrink the set.
		$cv_default    = array_keys( ProtectedStorage::CV_MIME_MAP );
		$cv_types_in   = ( isset( $input['cv_file_types'] ) && is_array( $input['cv_file_types'] ) ) ? array_map( 'strval', $input['cv_file_types'] ) : array();
		$cv_file_types = array_values( array_intersect( $cv_default, $cv_types_in ) );
		if ( array() === $cv_file_types ) {
			if ( ! empty( $input['cv_file_types_submitted'] ) ) {
				$cv_file_types = array( 'pdf' );
				add_settings_error(
					self::SETTINGS_OPTION,
					'cv_file_types_empty',
					__( 'Select at least one accepted CV file type; defaulted to PDF.', 'vakanssi' )
				);
			} else {
				$cv_file_types = $cv_default;
			}
		}

		// Maximum CV upload size (MB). Default 5, floor 1, clamped to the
		// server's real ceiling so the value can never over-promise. A merge flow
		// that never set it carries the stored value through $input, so it is not
		// reset here.
		$server_mb        = max( 1, (int) floor( ProtectedStorage::server_max_upload_bytes() / MB_IN_BYTES ) );
		$max_mb_in        = isset( $input['cv_max_upload_mb'] ) ? (int) $input['cv_max_upload_mb'] : 0;
		$cv_max_upload_mb = max( 1, min( $max_mb_in > 0 ? $max_mb_in : 5, $server_mb ) );

		// Data-retention windows (months), stamped onto NEW applications at
		// capture time ({@see \Vakanssi\Modules\Intake\CaptureService}) —
		// changing them does not retroactively move existing deadlines.
		// Clamped to 1–120 months; defaults 24 with consent, 6 without.
		$retention_consent    = isset( $input['retention_months_consent'] ) ? (int) $input['retention_months_consent'] : 0;
		$retention_consent    = max( 1, min( 120, $retention_consent > 0 ? $retention_consent : 24 ) );
		$retention_no_consent = isset( $input['retention_months_no_consent'] ) ? (int) $input['retention_months_no_consent'] : 0;
		$retention_no_consent = max( 1, min( 120, $retention_no_consent > 0 ? $retention_no_consent : 6 ) );

		// Optional job-detail fields: the form submits the SHOWN keys, so hidden
		// is the whitelist minus what was checked (all shown when none submitted).
		$detail_fields        = \Vakanssi\Modules\Jobs\JobFields::DETAIL_FIELDS;
		$detail_shown_in      = ( isset( $input['detail_fields_shown'] ) && is_array( $input['detail_fields_shown'] ) ) ? array_map( 'strval', $input['detail_fields_shown'] ) : array();
		$hidden_detail_fields = array_values( array_diff( $detail_fields, array_intersect( $detail_fields, $detail_shown_in ) ) );

		$clean = array(
			'company_name'                => sanitize_text_field( isset( $input['company_name'] ) ? $input['company_name'] : '' ),
			'company_logo_id'             => $logo_id,
			'retention_months_consent'    => $retention_consent,
			'retention_months_no_consent' => $retention_no_consent,
			'retention_note_on_form'      => ! empty( $input['retention_note_on_form'] ),
			'cv_file_types'               => $cv_file_types,
			'cv_max_upload_mb'            => $cv_max_upload_mb,
			'enable_linkedin'             => ! empty( $input['enable_linkedin'] ),
			'single_hide_date'            => ! empty( $input['single_hide_date'] ),
			'single_hide_author'          => ! empty( $input['single_hide_author'] ),
			'hidden_detail_fields'        => $hidden_detail_fields,
			'hide_job_details'            => ! empty( $input['hide_job_details'] ),
			'hide_related'                => ! empty( $input['hide_related'] ),
			'hide_apply_jump'             => ! empty( $input['hide_apply_jump'] ),
			'careers_apply_button'        => ! empty( $input['careers_apply_button'] ),
			'expired_hide_description'    => ! empty( $input['expired_hide_description'] ),
			'expired_hide_closing_date'   => ! empty( $input['expired_hide_closing_date'] ),
			'purge_on_uninstall'          => ! empty( $input['purge_on_uninstall'] ),
			'jobposting_schema_owner'     => $owner,
			'proxy_mode'                  => $proxy_mode,
			'permalink_base'              => $base,
			'disable_archive'             => $disable_archive,
			'single_template'             => $single_template,
			'disable_frontend_css'        => ! empty( $input['disable_frontend_css'] ),
		);

		// Each Settings-tab form posts a hidden `_scope` marker naming the tab
		// it edits ({@see SETTINGS_SCOPES}); keys outside that scope keep their
		// stored values so saving one tab can never wipe another tab's fields.
		// In-scope keys keep the full form semantics above (absent checkbox =
		// unchecked). An ABSENT marker keeps the historical full rebuild; a
		// PRESENT but malformed/unrecognized marker (version skew, crafted
		// POST) fails closed and preserves the stored option — a caller that
		// opted into scoped semantics never gets the destructive rebuild.
		if ( array_key_exists( '_scope', $input ) ) {
			$scope  = is_string( $input['_scope'] ) ? $input['_scope'] : '';
			$stored = (array) get_option( self::SETTINGS_OPTION, array() );
			if ( ! isset( self::SETTINGS_SCOPES[ $scope ] ) ) {
				return $stored;
			}
			if ( 'general' === $scope ) {
				self::save_brand_color( $input );
			}
			foreach ( array_keys( $clean ) as $key ) {
				if ( in_array( $key, self::SETTINGS_SCOPES[ $scope ], true ) ) {
					continue;
				}
				// Out-of-scope: keep the stored value; when the key was never
				// stored, drop it entirely so readers keep their own defaults —
				// the empty-input rebuild above would otherwise invent a value
				// (e.g. hidden_detail_fields' empty form means "hide every
				// field", the inverse of its shipped show-all default).
				if ( array_key_exists( $key, $stored ) ) {
					$clean[ $key ] = $stored[ $key ];
				} else {
					unset( $clean[ $key ] );
				}
			}
		}

		// A changed base or archive toggle means the registered rewrite rules
		// are stale; flag the one-shot flush consumed by
		// JobsModule::maybe_flush_rewrites() on the next init. Compare the
		// FINAL values (post scope-merge, canonicalized; absent key = kept
		// current) against the stored ones so an out-of-scope save can never
		// spuriously flag a flush.
		$current_base = sanitize_title( (string) vakanssi_setting( 'permalink_base', PermalinkBase::DEFAULT_BASE ) );
		if ( '' === $current_base ) {
			$current_base = PermalinkBase::DEFAULT_BASE;
		}
		$final_base = array_key_exists( 'permalink_base', $clean ) ? sanitize_title( (string) $clean['permalink_base'] ) : $current_base;
		if ( '' === $final_base ) {
			$final_base = PermalinkBase::DEFAULT_BASE;
		}
		$current_archive = ! empty( vakanssi_setting( 'disable_archive', false ) );
		$final_archive   = array_key_exists( 'disable_archive', $clean ) ? ! empty( $clean['disable_archive'] ) : $current_archive;
		if ( $current_base !== $final_base || $current_archive !== $final_archive ) {
			vakanssi_update_option( 'flush_rewrites', '1' );
		}

		return $clean;
	}

	/**
	 * Merge a partial settings array into `vakanssi_settings` WITHOUT the
	 * registered Settings API sanitizer.
	 *
	 * {@see register_settings()} attaches sanitize_settings() to the
	 * `sanitize_option_vakanssi_settings` filter via register_setting(), and
	 * that filter runs on ANY update_option( 'vakanssi_settings', … ) made in
	 * admin context — not just a Settings-screen save through options.php.
	 * Two admin-post flows (the onboarding wizard's company step, the
	 * permalink-conflict one-click fix) merge the FULL stored array and
	 * sanitize only the field(s) they themselves set; letting the registered
	 * sanitizer run there would silently re-validate every untouched stored
	 * value too — e.g. clearing a company logo that was stored before the mime
	 * allowlist existed — and the resulting settings error is never rendered,
	 * since those flows redirect through admin-post.php rather than the
	 * Settings screen that calls settings_errors(). Callers MUST sanitize the
	 * field(s) they pass; this seam does not sanitize anything itself.
	 *
	 * Registration adds the filter with the default priority (10) and default
	 * accepted-arg count (1), using the exact `array( $this, … )` callable of
	 * the Admin singleton that was registered on `admin_init` (only when
	 * is_admin() — see Plugin::boot()). remove_filter() matches only an
	 * identical callable, so the same singleton instance is resolved here via
	 * the container to reconstruct that callable; a mismatched instance would
	 * make the removal fail silently and defeat the whole point of this seam.
	 * The filter is only ever attached in admin context — on the front end or
	 * during cron/WP-CLI, remove_filter() returns false, and the callback is
	 * deliberately NOT re-added in that case, since it was never attached to
	 * begin with.
	 *
	 * @param array<string, mixed> $partial Sanitized fields to merge over the stored settings.
	 * @return void
	 */
	public static function update_settings_raw( array $partial ) {
		$settings = array_merge( (array) get_option( self::SETTINGS_OPTION, array() ), $partial );

		$callback = array( vakanssi()->container()->get( 'admin' ), 'sanitize_settings' );
		$had      = remove_filter( 'sanitize_option_' . self::SETTINGS_OPTION, $callback );

		update_option( self::SETTINGS_OPTION, $settings );

		if ( $had ) {
			add_filter( 'sanitize_option_' . self::SETTINGS_OPTION, $callback );
		}
	}

	/**
	 * Merge a partial into `vakanssi_email_settings` WITHOUT running the
	 * Settings API sanitizer registered for that option.
	 *
	 * The Emails tab registers EmailSettingsPage::sanitize() on
	 * `sanitize_option_vakanssi_email_settings`, and it rebuilds the whole
	 * array from a full Emails form: any template absent from the input
	 * becomes `enabled => false`. A one-key write through it would switch off
	 * every candidate email. Mirrors {@see update_settings_raw()}; callers
	 * MUST sanitize what they pass.
	 *
	 * @param array<string, mixed> $partial Sanitized keys to merge over the stored option.
	 * @return void
	 */
	public static function update_email_settings_raw( array $partial ) {
		$option   = Branding::OPTION;
		$settings = array_merge( (array) get_option( $option, array() ), $partial );
		$hook     = 'sanitize_option_' . $option;

		// Park the hook's callbacks (whoever registered them) for the one write.
		$hook_obj = isset( $GLOBALS['wp_filter'][ $hook ] ) && $GLOBALS['wp_filter'][ $hook ] instanceof \WP_Hook ? $GLOBALS['wp_filter'][ $hook ] : null;
		$parked   = null !== $hook_obj ? $hook_obj->callbacks : null;
		if ( null !== $hook_obj ) {
			$hook_obj->callbacks = array();
		}

		update_option( $option, $settings );

		if ( null !== $hook_obj ) {
			$hook_obj->callbacks = $parked;
		}
	}

	/**
	 * Store the brand colour a General tab save posted.
	 *
	 * The colour has ONE stored value, `vakanssi_email_settings['accent_color']`,
	 * read by {@see Branding::accent()} for every candidate page and email.
	 * It is edited on the General tab (beside the company name and logo, and
	 * there whether or not the Email module is on), so this writes the posted
	 * hex into that option and never into `vakanssi_settings`. The Emails tab
	 * no longer edits it and carries the stored value through its own saves.
	 * Anything that is not a hex colour leaves the stored value alone.
	 *
	 * @param array<string, mixed> $input The General form's `vakanssi_settings` input.
	 * @return void
	 */
	private static function save_brand_color( array $input ) {
		if ( ! isset( $input['accent_color'] ) || ! is_string( $input['accent_color'] ) ) {
			return;
		}
		$hex = Branding::normalize_hex( sanitize_text_field( $input['accent_color'] ) );
		if ( null !== $hex ) {
			self::update_email_settings_raw( array( 'accent_color' => $hex ) );
		}
	}

	/**
	 * Render the brand colour field (General → Company).
	 *
	 * Shows the colour {@see Branding::accent()} uses, and the same legibility
	 * note as the setup wizard when a pale pick will be darkened.
	 *
	 * @return void
	 */
	public function render_brand_color_field() {
		$accent = Branding::accent();
		$used   = Branding::palette( $accent )['accent'];
		?>
		<input type="color" id="vakanssi-brand-color" name="<?php echo esc_attr( self::SETTINGS_OPTION ); ?>[accent_color]" value="<?php echo esc_attr( $accent ); ?>" />
		<p class="description"><?php esc_html_e( 'Used on your careers page, job pages, the application form and every candidate email.', 'vakanssi' ); ?></p>
		<?php if ( $used !== $accent ) : ?>
			<p class="description">
				<?php
				/* translators: %s: hex colour that will be used. */
				echo esc_html( sprintf( __( 'We’ll use %s so button text stays readable.', 'vakanssi' ), $used ) );
				?>
			</p>
		<?php endif; ?>
		<?php
	}

	/**
	 * Render the company-name field.
	 *
	 * @return void
	 */
	public function render_company_name_field() {
		$name = (string) vakanssi_setting( 'company_name', '' );
		?>
		<input type="text" id="vakanssi-company-name" class="regular-text" name="<?php echo esc_attr( self::SETTINGS_OPTION ); ?>[company_name]" value="<?php echo esc_attr( $name ); ?>" placeholder="<?php echo esc_attr( get_bloginfo( 'name' ) ); ?>" />
		<p class="description"><?php esc_html_e( 'Used in job structured data and the {company} email tag. Defaults to the site title.', 'vakanssi' ); ?></p>
		<?php
	}

	/**
	 * Render the company-logo media picker (preview + choose/remove buttons).
	 *
	 * The wp.media wiring lives in assets/js/settings-logo.js; without JS the
	 * hidden input simply keeps its saved value.
	 *
	 * @return void
	 */
	public function render_company_logo_field() {
		$logo_id = absint( vakanssi_setting( 'company_logo_id', 0 ) );
		// The 'medium' size is uncropped (unlike 'thumbnail', which is a hard
		// 150x150 square crop); combined with the fit-to-box styling below it
		// shows the WHOLE logo, scaled down to fit, never cropped.
		$thumb         = $logo_id ? (string) wp_get_attachment_image_url( $logo_id, 'medium' ) : '';
		$preview_style = 'max-width:160px;max-height:160px;height:auto;margin-bottom:8px;display:' . ( '' !== $thumb ? 'block' : 'none' );
		$remove_style  = $logo_id ? '' : 'display:none';
		?>
		<div id="vakanssi-logo-field">
			<img id="vakanssi-logo-preview" src="<?php echo esc_url( $thumb ); ?>" alt="" style="<?php echo esc_attr( $preview_style ); ?>" />
			<input type="hidden" id="vakanssi-company-logo-id" name="<?php echo esc_attr( self::SETTINGS_OPTION ); ?>[company_logo_id]" value="<?php echo esc_attr( (string) $logo_id ); ?>" />
			<button type="button" class="button" id="vakanssi-logo-choose" data-title="<?php esc_attr_e( 'Choose a company logo', 'vakanssi' ); ?>"><?php esc_html_e( 'Choose logo', 'vakanssi' ); ?></button>
			<button type="button" class="button" id="vakanssi-logo-remove" style="<?php echo esc_attr( $remove_style ); ?>"><?php esc_html_e( 'Remove', 'vakanssi' ); ?></button>
			<p class="description"><?php esc_html_e( 'PNG, JPEG, or GIF. Shown at the top of candidate emails when Emails → Branding allows it, and in job structured data.', 'vakanssi' ); ?></p>
			<?php if ( $logo_id && ! in_array( (string) get_post_mime_type( $logo_id ), self::LOGO_MIME_TYPES, true ) ) : ?>
				<p class="description" style="color:#b32d2e"><?php esc_html_e( 'This logo is in an unsupported format (for example SVG); email clients will not display it. Choose a PNG, JPEG, or GIF.', 'vakanssi' ); ?></p>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Render the job URL base field, with an inline warning when the current
	 * base is claimed by something else on the site.
	 *
	 * @return void
	 */
	public function render_permalink_base_field() {
		$base      = PermalinkBase::base();
		$conflicts = PermalinkBase::conflicts( $base );
		?>
		<input type="text" id="vakanssi-permalink-base" class="regular-text code" name="<?php echo esc_attr( self::SETTINGS_OPTION ); ?>[permalink_base]" value="<?php echo esc_attr( $base ); ?>" />
		<p class="description">
			<?php
			if ( ! empty( vakanssi_setting( 'disable_archive', false ) ) ) {
				printf(
					/* translators: %s: example single job URL. */
					esc_html__( 'Job pages live under this base, e.g. %s (the archive is disabled below). Changing it updates every job URL.', 'vakanssi' ),
					'<code>' . esc_html( home_url( '/' . $base . '/job-title/' ) ) . '</code>'
				);
			} else {
				printf(
					/* translators: %s: example job archive URL. */
					esc_html__( 'Your jobs archive: %s. Changing it updates every job URL.', 'vakanssi' ),
					'<code>' . esc_html( home_url( '/' . $base . '/' ) ) . '</code>'
				);
			}
			?>
		</p>
		<?php if ( array() !== $conflicts ) : ?>
			<p class="description" style="color:#b32d2e">
				<?php
				printf(
					/* translators: %s: conflicting plugin/page label(s). */
					esc_html__( 'Warning: “%s” also uses this base, so job links currently 404. Pick a different base.', 'vakanssi' ),
					esc_html( implode( ', ', wp_list_pluck( $conflicts, 'label' ) ) )
				);
				?>
			</p>
			<?php
		endif;
	}

	/**
	 * Sanitize the careers-page assignment: a published page id, or 0 to unset.
	 *
	 * @param mixed $value Raw submitted value.
	 * @return int
	 */
	public static function sanitize_careers_page_id( $value ) {
		// options.php passes null for every registered option in the group
		// that is absent from the POST body — preserve the assignment instead
		// of letting an unrelated save wipe it.
		if ( null === $value ) {
			return (int) vakanssi_option( OnboardingWizard::CAREERS_OPTION, 0 );
		}

		$page_id = absint( $value );
		if ( 0 === $page_id ) {
			return 0;
		}

		// Re-posting the CURRENT assignment is preservation, whatever the
		// page's status: the render side posts it back via a hidden field
		// precisely when the page is a draft or in the trash, and rejecting
		// it here would wipe the assignment on an unrelated settings save.
		$current = (int) vakanssi_option( OnboardingWizard::CAREERS_OPTION, 0 );
		if ( $page_id === $current ) {
			return $current;
		}

		$page = get_post( $page_id );
		if ( ! $page instanceof \WP_Post || 'page' !== $page->post_type || 'publish' !== $page->post_status ) {
			add_settings_error(
				'vakanssi_' . OnboardingWizard::CAREERS_OPTION,
				'vakanssi_careers_page_invalid',
				__( 'The careers page must be a published page.', 'vakanssi' )
			);
			return $current;
		}

		return $page_id;
	}

	/**
	 * Render the careers-page selector.
	 *
	 * @return void
	 */
	public function render_careers_page_field() {
		$current = (int) vakanssi_option( OnboardingWizard::CAREERS_OPTION, 0 );
		$status  = $current ? get_post_status( $current ) : false;

		// A stored page that isn't published can't appear in the dropdown
		// (wp_dropdown_pages lists published pages only) — keep the
		// assignment instead of silently posting 0 on an unrelated save.
		// Trash included: wiping the id here would break the wizard's
		// "Restore your previous careers page" offer.
		if ( $current > 0 && false !== $status && 'publish' !== $status ) {
			?>
			<input type="hidden" name="vakanssi_<?php echo esc_attr( OnboardingWizard::CAREERS_OPTION ); ?>" value="<?php echo esc_attr( (string) $current ); ?>" />
			<p>
				<?php
				if ( 'trash' === $status ) {
					printf(
						/* translators: %s: page title. */
						esc_html__( 'Your careers page “%s” is in the trash. Restore it (Pages → Trash, or the setup wizard) to make it live again.', 'vakanssi' ),
						esc_html( get_the_title( $current ) )
					);
				} else {
					printf(
						/* translators: %s: page title. */
						esc_html__( 'Your careers page “%s” is not published right now. Publish it to make it selectable and live again.', 'vakanssi' ),
						esc_html( get_the_title( $current ) )
					);
				}
				?>
			</p>
			<?php
			return;
		}

		// Fallback posted when the dropdown renders empty (no published
		// pages), so options.php never null-wipes the option. When the
		// dropdown does render, it comes later in the POST body and wins.
		?>
		<input type="hidden" name="vakanssi_<?php echo esc_attr( OnboardingWizard::CAREERS_OPTION ); ?>" value="<?php echo esc_attr( (string) $current ); ?>" />
		<?php
		// Core's wp_dropdown_pages filter can add markup, so strip script-like
		// elements with their contents before wp_kses().
		echo wp_kses(
			Svg::strip_unsafe_elements(
				wp_dropdown_pages(
					array(
						'name'              => 'vakanssi_' . OnboardingWizard::CAREERS_OPTION,
						'id'                => 'vakanssi_careers_page_id',
						'selected'          => $current,
						'show_option_none'  => __( 'No careers page', 'vakanssi' ),
						'option_none_value' => '0',
						'echo'              => 0,
					)
				)
			),
			Svg::form()
		);
		?>
		<p class="description"><?php esc_html_e( 'Where candidates browse your open roles. It needs the [vakanssi_jobs] shortcode or the Job Listings block to list them.', 'vakanssi' ); ?></p>
		<?php
	}

	/**
	 * Render the "disable archive page" checkbox.
	 *
	 * @return void
	 */
	public function render_disable_archive_field() {
		$checked = ! empty( vakanssi_setting( 'disable_archive', false ) );
		?>
		<label>
			<input type="checkbox" name="<?php echo esc_attr( self::SETTINGS_OPTION ); ?>[disable_archive]" value="1" <?php checked( $checked ); ?> />
			<?php esc_html_e( 'Disable the jobs archive page.', 'vakanssi' ); ?>
		</label>
		<p class="description"><?php esc_html_e( 'Single job pages stay live, and the archive URL is freed for a regular page such as your careers page.', 'vakanssi' ); ?></p>
		<?php
	}

	/**
	 * Render the "disable front-end stylesheet" checkbox.
	 *
	 * @return void
	 */
	public function render_disable_css_field() {
		$checked = ! empty( vakanssi_setting( 'disable_frontend_css', false ) );
		?>
		<label>
			<input type="checkbox" name="<?php echo esc_attr( self::SETTINGS_OPTION ); ?>[disable_frontend_css]" value="1" <?php checked( $checked ); ?> />
			<?php esc_html_e( "Don't load Vakanssi's front-end stylesheet (careers.css).", 'vakanssi' ); ?>
		</label>
		<p class="description"><?php esc_html_e( 'Turn on only if your theme fully styles the careers and job markup.', 'vakanssi' ); ?></p>
		<?php
	}

	/**
	 * Point at WordPress's own Additional CSS editor.
	 *
	 * Vakanssi used to carry its own Custom CSS textarea. Core already ships a
	 * CSS editor with syntax checking and revision history, and the wordpress.org
	 * directory does not allow a plugin to store arbitrary CSS of its own, so the
	 * field is gone and this row says where the equivalent lives. The plugin no
	 * longer stores or prints any operator CSS; rules written in core's editor
	 * still target the plugin's `vakanssi-` classes exactly as before.
	 *
	 * @return void
	 */
	public function render_additional_css_link() {
		?>
		<p class="description">
			<?php
			printf(
				/* translators: %s: link to the WordPress Additional CSS editor. */
				esc_html__( 'Add your own styles under %s. Match the weight of Vakanssi\'s selectors, such as .vakanssi-apply-form .vakanssi-apply-button for the Submit button or :root p.vakanssi-apply a.vakanssi-apply-button for a job\'s Apply link, and style :hover, :focus and :active too, since Vakanssi sets those as well.', 'vakanssi' ),
				'<a href="' . esc_url( admin_url( 'customize.php?autofocus[section]=custom_css' ) ) . '">' . esc_html__( 'Appearance, Customize, Additional CSS', 'vakanssi' ) . '</a>'
			);
			?>
		</p>
		<?php
	}

	/**
	 * Render the JobPosting schema-owner control.
	 *
	 * @return void
	 */
	public function render_schema_owner_field() {
		$settings = (array) get_option( self::SETTINGS_OPTION, array() );
		$owner    = isset( $settings['jobposting_schema_owner'] ) ? $settings['jobposting_schema_owner'] : 'vakanssi';
		$choices  = array(
			'vakanssi' => __( 'Vakanssi owns it (recommended): other plugins\' JobPosting is suppressed on jobs', 'vakanssi' ),
			'defer'    => __( 'Defer to my SEO plugin: Vakanssi outputs no JobPosting', 'vakanssi' ),
			'off'      => __( 'Off: no JobPosting from any plugin on job pages', 'vakanssi' ),
		);
		?>
		<select id="vakanssi-schema-owner" name="<?php echo esc_attr( self::SETTINGS_OPTION ); ?>[jobposting_schema_owner]">
			<?php foreach ( $choices as $value => $label ) : ?>
				<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $owner, $value ); ?>><?php echo esc_html( $label ); ?></option>
			<?php endforeach; ?>
		</select>
		<p class="description"><?php esc_html_e( 'Only one plugin should output JobPosting for a job, or Google sees duplicates.', 'vakanssi' ); ?></p>
		<?php
		/*
		 * "Defer to my SEO plugin" promises something the free builds of every
		 * SEO plugin we support cannot keep. Verified by setting defer and
		 * refetching a real job page: Yoast 28.3 emitted no JobPosting, Rank
		 * Math 1.0.276 emitted no JSON-LD on the post type at all, and All in
		 * One SEO 5.0.0.1 has no JobPosting class anywhere in the plugin. Only
		 * Rank Math can produce one, and only from a schema template the
		 * operator builds by hand.
		 *
		 * So an owner picking this to "avoid duplicates" silently drops the
		 * site out of Google for Jobs, and nothing anywhere said so. The check
		 * is cheap and this screen already knows which plugin is active.
		 */
		if ( 'defer' === $owner && $this->seo_plugin_active() ) {
			printf(
				'<p class="description" style="color:#b32d2e;"><strong>%s</strong> %s</p>',
				esc_html__( 'Check your SEO plugin really outputs this.', 'vakanssi' ),
				esc_html__( 'The free versions of Yoast, Rank Math and All in One SEO do not produce job posting data at all, so this setting can leave your jobs with none and drop them out of Google for Jobs. Open a job page, view source, and search for JobPosting to confirm before leaving this set.', 'vakanssi' )
			);
		}
	}

	/**
	 * Whether a known SEO plugin is active.
	 *
	 * Protected, and called through `$this`, so the test suite can subclass and
	 * force it -- the same seam LegacyBlockThemeArchive uses, and for the same
	 * reason. SeoCoexistence answers by looking at constants, and a constant
	 * cannot be undefined once set, so a test that defines WPSEO_VERSION to
	 * exercise this branch changes every test that runs after it in the same
	 * process. That is not hypothetical: the first version of this test did
	 * exactly that and broke an assertion in SeoCoexistenceTest, which had
	 * carried a comment claiming it did not depend on suite order.
	 *
	 * @return bool
	 */
	protected function seo_plugin_active() {
		return ( new SeoCoexistence() )->seo_plugin_active();
	}

	/**
	 * Render the trusted-proxy mode select.
	 *
	 * @return void
	 */
	public function render_proxy_mode_field() {
		$settings = (array) get_option( self::SETTINGS_OPTION, array() );
		$mode     = isset( $settings['proxy_mode'] ) ? $settings['proxy_mode'] : 'off';
		$choices  = array(
			'off'        => __( 'Not behind a proxy (use the direct connection IP)', 'vakanssi' ),
			'cloudflare' => __( 'Cloudflare (trust CF-Connecting-IP)', 'vakanssi' ),
			'forwarded'  => __( 'Reverse proxy (trust X-Forwarded-For)', 'vakanssi' ),
		);
		?>
		<select id="vakanssi-proxy-mode" name="<?php echo esc_attr( self::SETTINGS_OPTION ); ?>[proxy_mode]">
			<?php foreach ( $choices as $value => $label ) : ?>
				<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $mode, $value ); ?>><?php echo esc_html( $label ); ?></option>
			<?php endforeach; ?>
		</select>
		<p class="description"><?php esc_html_e( 'Used to find the visitor’s real IP for rate limiting. Pick a proxy mode only if your site is behind that proxy; otherwise leave it off.', 'vakanssi' ); ?></p>
		<?php
	}

	/**
	 * Render the purge-on-uninstall checkbox.
	 *
	 * @return void
	 */
	public function render_purge_field() {
		$settings = (array) get_option( self::SETTINGS_OPTION, array() );
		$checked  = ! empty( $settings['purge_on_uninstall'] );
		?>
		<label>
			<input type="checkbox" name="<?php echo esc_attr( self::SETTINGS_OPTION ); ?>[purge_on_uninstall]" value="1" <?php checked( $checked ); ?> />
			<?php esc_html_e( 'Permanently delete all applications, candidates, and stored CV files when the plugin is deleted.', 'vakanssi' ); ?>
		</label>
		<p class="description"><?php esc_html_e( 'Also clears the Vakanssi fields on your job posts and moves the careers page the setup wizard created to the Trash. Job posts, their departments and locations, and pages you made yourself stay.', 'vakanssi' ); ?></p>
		<?php
	}

	/**
	 * Render a retention-window number field (months, 1–120).
	 *
	 * @param string $key         Settings key.
	 * @param int    $default     Shipped default (months).
	 * @param string $description Field description.
	 * @return void
	 */
	private function render_retention_months_field( $key, $default, $description ) {
		$months = (int) vakanssi_setting( $key, $default );
		?>
		<input type="number" id="vakanssi-<?php echo esc_attr( str_replace( '_', '-', $key ) ); ?>" class="small-text" min="1" max="120" step="1"
			name="<?php echo esc_attr( self::SETTINGS_OPTION ); ?>[<?php echo esc_attr( $key ); ?>]"
			value="<?php echo esc_attr( (string) $months ); ?>" />
		<?php esc_html_e( 'months', 'vakanssi' ); ?>
		<p class="description"><?php echo esc_html( $description ); ?></p>
		<?php
	}

	/**
	 * Render the with-consent retention window field.
	 *
	 * @return void
	 */
	public function render_retention_consent_field() {
		$this->render_retention_months_field(
			'retention_months_consent',
			24,
			__( 'Candidates who agreed to be kept on file for future roles. Default: 24 months.', 'vakanssi' )
		);
	}

	/**
	 * Render the "state the retention window on the apply form" toggle.
	 *
	 * Off by default: the retention statement belongs to the site's own
	 * privacy policy, which the consent checkbox already links to. Turning
	 * this on prints the with-consent window as a footnote beneath that
	 * checkbox for sites that want it stated inline.
	 *
	 * @return void
	 */
	public function render_retention_note_on_form_field() {
		$checked = ! empty( vakanssi_setting( 'retention_note_on_form', false ) );
		?>
		<label>
			<input type="checkbox" name="<?php echo esc_attr( self::SETTINGS_OPTION ); ?>[retention_note_on_form]" value="1" <?php checked( $checked ); ?> />
			<?php esc_html_e( 'State the retention window on the apply form.', 'vakanssi' ); ?>
		</label>
		<p class="description"><?php esc_html_e( 'Adds a line of fine print under the Submit button, for example "We keep your application for up to 24 months, then delete it." Uses the with-consent window above.', 'vakanssi' ); ?></p>
		<?php
	}

	/**
	 * Render the without-consent retention window field.
	 *
	 * @return void
	 */
	public function render_retention_no_consent_field() {
		$this->render_retention_months_field(
			'retention_months_no_consent',
			6,
			__( 'Candidates who applied to one role only. Default: 6 months.', 'vakanssi' )
		);
	}

	/**
	 * Render the accepted-CV-file-types checkbox group.
	 *
	 * The curated set (PDF/DOC/DOCX) is the same one {@see ProtectedStorage}
	 * enforces on upload; the hidden marker lets the sanitizer tell an
	 * all-unchecked save from a merge flow that never touched this field.
	 *
	 * @return void
	 */
	public function render_cv_file_types_field() {
		$enabled = ProtectedStorage::enabled_cv_extensions();
		?>
		<fieldset>
			<legend class="screen-reader-text"><?php esc_html_e( 'Accepted CV file types', 'vakanssi' ); ?></legend>
			<input type="hidden" name="<?php echo esc_attr( self::SETTINGS_OPTION ); ?>[cv_file_types_submitted]" value="1" />
			<?php foreach ( array_keys( ProtectedStorage::CV_MIME_MAP ) as $ext ) : ?>
				<label>
					<input type="checkbox" name="<?php echo esc_attr( self::SETTINGS_OPTION ); ?>[cv_file_types][]" value="<?php echo esc_attr( $ext ); ?>" <?php checked( in_array( $ext, $enabled, true ) ); ?> />
					<?php echo esc_html( strtoupper( $ext ) ); ?>
				</label>
				<br />
			<?php endforeach; ?>
			<p class="description"><?php esc_html_e( 'At least one is required. PDF is the safest and most consistent choice.', 'vakanssi' ); ?></p>
		</fieldset>
		<?php
	}

	/**
	 * Render the maximum-CV-upload-size field.
	 *
	 * A number input in MB, capped at the server's real upload ceiling (which is
	 * surfaced in the help text) so the value can only tighten, never mislead.
	 *
	 * @return void
	 */
	public function render_cv_max_upload_field() {
		$server_mb = max( 1, (int) floor( ProtectedStorage::server_max_upload_bytes() / MB_IN_BYTES ) );
		$current   = (int) vakanssi_setting( 'cv_max_upload_mb', 0 );
		$value     = min( $current > 0 ? $current : 5, $server_mb );
		?>
		<input type="number" id="vakanssi-cv-max-upload" min="1" max="<?php echo esc_attr( (string) $server_mb ); ?>" step="1" class="small-text" name="<?php echo esc_attr( self::SETTINGS_OPTION ); ?>[cv_max_upload_mb]" value="<?php echo esc_attr( (string) $value ); ?>" />
		<span><?php esc_html_e( 'MB', 'vakanssi' ); ?></span>
		<p class="description">
			<?php
			printf(
				/* translators: %d: the server's maximum upload size, in MB. */
				esc_html__( 'Your server accepts at most %d MB.', 'vakanssi' ),
				(int) $server_mb
			);
			?>
		</p>
		<?php
	}

	/**
	 * Render the "LinkedIn profile field on the apply form" toggle.
	 *
	 * @return void
	 */
	public function render_enable_linkedin_field() {
		$checked = ! empty( vakanssi_setting( 'enable_linkedin', true ) );
		?>
		<label>
			<input type="checkbox" name="<?php echo esc_attr( self::SETTINGS_OPTION ); ?>[enable_linkedin]" value="1" <?php checked( $checked ); ?> />
			<?php esc_html_e( 'Ask applicants for their LinkedIn profile URL.', 'vakanssi' ); ?>
		</label>
		<p class="description"><?php esc_html_e( 'Adds an optional field; applicants can leave it blank.', 'vakanssi' ); ?></p>
		<?php
	}

	/**
	 * Render the single-job page-layout selector: Vakanssi's branded template
	 * (default) or the theme's own single template. {@see SingleJobTemplate}.
	 *
	 * @return void
	 */
	public function render_single_template_field() {
		$settings = (array) get_option( self::SETTINGS_OPTION, array() );
		$mode     = isset( $settings['single_template'] ) ? $settings['single_template'] : 'vakanssi';
		$choices  = array(
			'vakanssi' => __( 'Vakanssi layout (recommended)', 'vakanssi' ),
			'theme'    => __( "My theme's template", 'vakanssi' ),
		);
		?>
		<select id="vakanssi-single-template" name="<?php echo esc_attr( self::SETTINGS_OPTION ); ?>[single_template]">
			<?php foreach ( $choices as $value => $label ) : ?>
				<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $mode, $value ); ?>><?php echo esc_html( $label ); ?></option>
			<?php endforeach; ?>
		</select>
		<p class="description"><?php esc_html_e( 'Vakanssi layout works on any theme with no setup; an Elementor Pro Single template still takes over automatically. Choose your theme’s template only if your theme or page builder should own the whole page (it needs a single-vakanssi_job.php template).', 'vakanssi' ); ?></p>
		<?php
	}

	/**
	 * Render the "hide published date on job pages" toggle.
	 *
	 * @return void
	 */
	public function render_single_hide_date_field() {
		$checked = ! empty( vakanssi_setting( 'single_hide_date', false ) );
		?>
		<label>
			<input type="checkbox" name="<?php echo esc_attr( self::SETTINGS_OPTION ); ?>[single_hide_date]" value="1" <?php checked( $checked ); ?> />
			<?php esc_html_e( 'Hide the published date on job pages.', 'vakanssi' ); ?>
		</label>
		<p class="description"><?php esc_html_e( 'Removes the date your theme prints on job pages (block themes only).', 'vakanssi' ); ?></p>
		<?php
	}

	/**
	 * Render the "hide author byline on job pages" toggle.
	 *
	 * @return void
	 */
	public function render_single_hide_author_field() {
		$checked = ! empty( vakanssi_setting( 'single_hide_author', false ) );
		?>
		<label>
			<input type="checkbox" name="<?php echo esc_attr( self::SETTINGS_OPTION ); ?>[single_hide_author]" value="1" <?php checked( $checked ); ?> />
			<?php esc_html_e( 'Hide the author byline on job pages.', 'vakanssi' ); ?>
		</label>
		<p class="description"><?php esc_html_e( 'Removes the author byline your theme prints on job pages (block themes only).', 'vakanssi' ); ?></p>
		<?php
	}

	/**
	 * Render the optional job-detail field visibility checkboxes. Unchecking a
	 * field drops it from the page AND the JobPosting structured data, so the
	 * two stay in sync (see JobFields::detail_field_visibility()).
	 *
	 * @return void
	 */
	public function render_detail_fields_field() {
		$labels = array(
			'salary'     => __( 'Salary', 'vakanssi' ),
			'employment' => __( 'Employment type', 'vakanssi' ),
			'closing'    => __( 'Closing date', 'vakanssi' ),
		);
		$hidden = (array) vakanssi_setting( 'hidden_detail_fields', array() );
		?>
		<fieldset>
			<legend class="screen-reader-text"><?php esc_html_e( 'Job detail fields to show', 'vakanssi' ); ?></legend>
			<?php foreach ( $labels as $key => $label ) : ?>
				<label>
					<input type="checkbox" name="<?php echo esc_attr( self::SETTINGS_OPTION ); ?>[detail_fields_shown][]" value="<?php echo esc_attr( $key ); ?>" <?php checked( ! in_array( $key, $hidden, true ) ); ?> />
					<?php echo esc_html( $label ); ?>
				</label>
				<br />
			<?php endforeach; ?>
			<p class="description"><?php esc_html_e( 'Unchecking a fact also removes it from the job structured data. Location and workplace always show; Google requires them.', 'vakanssi' ); ?></p>
		</fieldset>
		<?php
	}

	/**
	 * Render the "don't auto-add the details block" toggle.
	 *
	 * @return void
	 */
	public function render_hide_job_details_field() {
		$checked = ! empty( vakanssi_setting( 'hide_job_details', false ) );
		?>
		<label>
			<input type="checkbox" name="<?php echo esc_attr( self::SETTINGS_OPTION ); ?>[hide_job_details]" value="1" <?php checked( $checked ); ?> />
			<?php esc_html_e( 'Do not add the job details block to job pages automatically.', 'vakanssi' ); ?>
		</label>
		<p class="description"><?php esc_html_e( 'Google for Jobs needs these facts visible on the page. If you hide the block, place it yourself with [vakanssi_job_details] or write the details into the job description.', 'vakanssi' ); ?></p>
		<?php
	}

	/**
	 * Render the "hide Other open roles" toggle.
	 *
	 * @return void
	 */
	public function render_hide_related_field() {
		$checked = ! empty( vakanssi_setting( 'hide_related', false ) );
		?>
		<label>
			<input type="checkbox" name="<?php echo esc_attr( self::SETTINGS_OPTION ); ?>[hide_related]" value="1" <?php checked( $checked ); ?> />
			<?php esc_html_e( 'Do not show the "Other open roles" cross-links beneath the apply block.', 'vakanssi' ); ?>
		</label>
		<p class="description"><?php esc_html_e( 'Display only; structured data is not affected.', 'vakanssi' ); ?></p>
		<?php
	}

	/**
	 * Render the "hide the Apply button at the top of a job page" toggle.
	 *
	 * @return void
	 */
	public function render_hide_apply_jump_field() {
		// Never saved = hidden, as JobDetails reads it, so the box starts ticked.
		$checked = ! empty( vakanssi_setting( 'hide_apply_jump', true ) );
		?>
		<label>
			<input type="checkbox" name="<?php echo esc_attr( self::SETTINGS_OPTION ); ?>[hide_apply_jump]" value="1" <?php checked( $checked ); ?> />
			<?php esc_html_e( 'Do not show the "Apply for this position" button under the job title.', 'vakanssi' ); ?>
		</label>
		<p class="description"><?php esc_html_e( 'The application form or Apply link further down the page stays.', 'vakanssi' ); ?></p>
		<?php
	}

	/**
	 * Render the "Apply button on the careers listing" toggle.
	 *
	 * This is the only lever for sites on the plugin's own /jobs/ archive, whose
	 * template renders `[vakanssi_jobs archive="main"]` with no attributes. A page
	 * that embeds the shortcode can override it with `apply_button`; the Jobs
	 * block has no such attribute, so a block listing always follows this.
	 *
	 * @return void
	 */
	public function render_careers_apply_button_field() {
		$checked = ! empty( vakanssi_setting( 'careers_apply_button', false ) );
		?>
		<label>
			<input type="checkbox" name="<?php echo esc_attr( self::SETTINGS_OPTION ); ?>[careers_apply_button]" value="1" <?php checked( $checked ); ?> />
			<?php esc_html_e( 'Show an Apply button on every role in the careers listing.', 'vakanssi' ); ?>
		</label>
		<p class="description"><?php esc_html_e( 'Closed roles never show it. To change this for one listing, add apply_button="true" or apply_button="false" to the [vakanssi_jobs] shortcode.', 'vakanssi' ); ?></p>
		<?php
	}

	/**
	 * Render the "hide description on expired jobs" toggle.
	 *
	 * @return void
	 */
	public function render_expired_hide_description_field() {
		$checked = ! empty( vakanssi_setting( 'expired_hide_description', false ) );
		?>
		<label>
			<input type="checkbox" name="<?php echo esc_attr( self::SETTINGS_OPTION ); ?>[expired_hide_description]" value="1" <?php checked( $checked ); ?> />
			<?php esc_html_e( 'Hide the job description once the position has closed.', 'vakanssi' ); ?>
		</label>
		<p class="description"><?php esc_html_e( 'The page then shows only a “position is now closed” notice.', 'vakanssi' ); ?></p>
		<?php
	}

	/**
	 * Render the "hide closing date on expired jobs" toggle.
	 *
	 * @return void
	 */
	public function render_expired_hide_closing_date_field() {
		$checked = ! empty( vakanssi_setting( 'expired_hide_closing_date', false ) );
		?>
		<label>
			<input type="checkbox" name="<?php echo esc_attr( self::SETTINGS_OPTION ); ?>[expired_hide_closing_date]" value="1" <?php checked( $checked ); ?> />
			<?php esc_html_e( 'Hide the date on expired job pages.', 'vakanssi' ); ?>
		</label>
		<p class="description"><?php esc_html_e( 'Otherwise expired jobs show “Closed on <date>”.', 'vakanssi' ); ?></p>
		<?php
	}

	/**
	 * Enqueue the shared card chrome + Getting-started checklist stylesheet.
	 *
	 * Three screens draw the same card block and the same setup checklist:
	 * Hiring HQ ({@see render_dashboard()}), Settings and Tools. cards.css is
	 * the base both dashboard.css and settings.css build on, so it must load
	 * before either of them; both name it as a dependency rather than relying
	 * on enqueue order.
	 *
	 * @return void
	 */
	private function enqueue_card_styles() {
		$cards = VAKANSSI_PLUGIN_DIR . 'assets/css/cards.css';
		if ( file_exists( $cards ) ) {
			wp_enqueue_style( 'vakanssi-cards', VAKANSSI_PLUGIN_URL . 'assets/css/cards.css', array( 'vakanssi-admin' ), (string) filemtime( $cards ) );
		}
	}

	/**
	 * Enqueue admin assets only on the plugin's screens.
	 *
	 * @param string $hook_suffix Current admin page hook.
	 * @return void
	 */
	public function enqueue_assets( $hook_suffix ) {
		if ( false === strpos( (string) $hook_suffix, self::MENU_SLUG ) ) {
			return;
		}

		// Brand canvas marker: admin.css scopes the Paper background and the
		// admin-theme-color re-point to this class. Registered here, behind
		// the same guard as the stylesheet, so the class can never drift from
		// where the sheet loads (admin_enqueue_scripts runs before
		// admin-header.php applies admin_body_class).
		add_filter(
			'admin_body_class',
			static function ( $classes ) {
				// Escaped on the way out: core prints this inside class="…".
				return esc_attr( $classes . ' vakanssi-screen' );
			}
		);

		$css = VAKANSSI_PLUGIN_DIR . 'assets/css/admin.css';
		if ( file_exists( $css ) ) {
			wp_enqueue_style( 'vakanssi-admin', VAKANSSI_PLUGIN_URL . 'assets/css/admin.css', array( DesignTokens::HANDLE ), VAKANSSI_VERSION );
		}

		// The command-center dashboard styles + Dashicons, only on the Dashboard
		// (top-level) screen. Hiring HQ shares the card chrome (hp-set-card*) and
		// the Getting-started checklist with the config screens, so it loads
		// cards.css, and dashboard.css depends on it: that cascade order is what
		// lets rules like `.vakanssi-dash .hp-set-card__title` win. Hiring HQ used
		// to pull the whole of settings.css for those two blocks, and got the tab
		// bar, split field rows, toggles, save bar, provider cards and code
		// editors it never renders along with them.
		if ( 'toplevel_page_' . self::MENU_SLUG === $hook_suffix ) {
			$this->enqueue_card_styles();

			$dash = VAKANSSI_PLUGIN_DIR . 'assets/css/dashboard.css';
			if ( file_exists( $dash ) ) {
				wp_enqueue_style( 'vakanssi-dashboard', VAKANSSI_PLUGIN_URL . 'assets/css/dashboard.css', array( 'vakanssi-admin', 'vakanssi-cards', 'dashicons' ), (string) filemtime( $dash ) );
			}
		}

		// The Company-logo media picker needs the media modal, only on Settings —
		// and, since Status/Features moved there, on the Tools screen too (the
		// Status ▸ Support report card needs settings.css + settings-support.js).
		$is_config_screen = false !== strpos( (string) $hook_suffix, self::MENU_SLUG . '-settings' )
			|| false !== strpos( (string) $hook_suffix, self::MENU_SLUG . '-tools' );
		if ( $is_config_screen ) {
			// Same base as Hiring HQ, and settings.css depends on it so its card
			// modifiers (is-danger, is-wide, is-status, __docs) still land after
			// the base block they modify.
			$this->enqueue_card_styles();

			$settings_css = VAKANSSI_PLUGIN_DIR . 'assets/css/settings.css';
			if ( file_exists( $settings_css ) ) {
				wp_enqueue_style( 'vakanssi-settings', VAKANSSI_PLUGIN_URL . 'assets/css/settings.css', array( 'vakanssi-admin', 'vakanssi-cards' ), (string) filemtime( $settings_css ) );
			}

			wp_enqueue_media();
			$logo_js = VAKANSSI_PLUGIN_DIR . 'assets/js/settings-logo.js';
			if ( file_exists( $logo_js ) ) {
				wp_enqueue_script(
					'vakanssi-settings-logo',
					VAKANSSI_PLUGIN_URL . 'assets/js/settings-logo.js',
					array(),
					(string) filemtime( $logo_js ),
					true
				);
			}

			// Unsaved-changes warning + Save-button pending state for the
			// per-tab settings forms.
			$guard_js = VAKANSSI_PLUGIN_DIR . 'assets/js/settings-guard.js';
			if ( file_exists( $guard_js ) ) {
				wp_enqueue_script(
					'vakanssi-settings-guard',
					VAKANSSI_PLUGIN_URL . 'assets/js/settings-guard.js',
					array(),
					(string) filemtime( $guard_js ),
					true
				);
				wp_localize_script(
					'vakanssi-settings-guard',
					'vakanssiSettingsGuard',
					array( 'saving' => __( 'Saving…', 'vakanssi' ) )
				);
			}

			// Anti-spam card: collapse non-selected providers, and fetch a real
			// challenge token for the "Test these keys" button.
			$antispam_js = VAKANSSI_PLUGIN_DIR . 'assets/js/settings-antispam.js';
			if ( file_exists( $antispam_js ) ) {
				wp_enqueue_script(
					'vakanssi-settings-antispam',
					VAKANSSI_PLUGIN_URL . 'assets/js/settings-antispam.js',
					array(),
					(string) filemtime( $antispam_js ),
					true
				);
				wp_localize_script(
					'vakanssi-settings-antispam',
					'vakanssiAntispam',
					array(
						'test'         => __( 'Test these keys', 'vakanssi' ),
						'testing'      => __( 'Testing…', 'vakanssi' ),
						'badSiteKey'   => __( 'The provider rejected the site key, or this domain is not allowed for it.', 'vakanssi' ),
						'noToken'      => __( 'Could not load the challenge. Check the site key and your connection.', 'vakanssi' ),
						'timedOut'     => __( 'The test timed out. If a checkbox or puzzle appeared, finish it within the time, then test again.', 'vakanssi' ),
						/* translators: %s: reason the last key test failed. */
						'failedStatus' => __( 'Last test failed: %s', 'vakanssi' ),
						// Built from the providers actually registered, so
						// the shipped JavaScript never names a third-party endpoint
						// (or a vendor) at all: each entry says what to load, which
						// global the vendor API lands on and which call shape drives
						// it. See SpamProviderResolver::widget_scripts().
						'vendors'      => \Vakanssi\Modules\Intake\Spam\SpamProviderResolver::widget_scripts(),
					)
				);
			}

			// Pipeline tab: arrows instead of order numbers, an "Add stage"
			// button instead of a blank row, and a warning before a retype
			// restates the applications already in that stage. Every one of
			// those is an enhancement — the tab works without this file.
			$pipeline_js = VAKANSSI_PLUGIN_DIR . 'assets/js/settings-pipeline.js';
			if ( file_exists( $pipeline_js ) ) {
				wp_enqueue_script(
					'vakanssi-settings-pipeline',
					VAKANSSI_PLUGIN_URL . 'assets/js/settings-pipeline.js',
					array(),
					(string) filemtime( $pipeline_js ),
					true
				);
				wp_localize_script(
					'vakanssi-settings-pipeline',
					'vakanssiPipelineSettings',
					array(
						/* translators: %s: number of applications. */
						'open'      => __( '%s applications in this stage go back to active.', 'vakanssi' ),
						/* translators: %s: number of applications. */
						'won'       => __( '%s applications in this stage will be marked hired.', 'vakanssi' ),
						/* translators: %s: number of applications. */
						'lost'      => __( '%s applications in this stage will be marked rejected.', 'vakanssi' ),
						'unnamed'   => __( 'Give this stage a name, or tick Delete to remove it.', 'vakanssi' ),
						'entryType' => \Vakanssi\Modules\Pipeline\StageService::entry_type_error(),
					)
				);
			}

			// Copy / download buttons for the Status ▸ Support report card. Both
			// operate purely on the rendered textarea text — no server round-trip.
			$support_js = VAKANSSI_PLUGIN_DIR . 'assets/js/settings-support.js';
			if ( file_exists( $support_js ) ) {
				wp_enqueue_script(
					'vakanssi-settings-support',
					VAKANSSI_PLUGIN_URL . 'assets/js/settings-support.js',
					array(),
					(string) filemtime( $support_js ),
					true
				);
				wp_localize_script(
					'vakanssi-settings-support',
					'vakanssiSupportReport',
					array(
						'copied'   => __( 'Copied to clipboard.', 'vakanssi' ),
						'copyFail' => __( 'Could not copy. Select the text and copy manually.', 'vakanssi' ),
						'filename' => 'vakanssi-support-' . sanitize_file_name( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ),
					)
				);
			}
		}
	}

	/**
	 * Render the Dashboard page.
	 *
	 * @return void
	 */
	public function render_dashboard() {
		if ( ! current_user_can( Capabilities::VIEW_APPLICATIONS ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'vakanssi' ), '', array( 'response' => 403 ) );
		}

		$modules = $this->container->get( 'modules' );

		// One stage service and one stats service for the whole screen. Both
		// memoize per instance, and this page asks each of them the same question
		// from two places: the setup checklist wants the active total to decide
		// whether it starts collapsed, and the command center wants it again for
		// its header, while the "Offers out" tile and PipelineStats both want the
		// template pipeline. Two instances meant two full aggregates and two
		// reads of the same six stage rows. Built here rather than shared through
		// the container because `StageService::flush_cache()` is private and only
		// clears the instance a write went through: a request-scoped instance
		// could outlive somebody else's stage save and serve pre-save rows.
		$stages = new \Vakanssi\Modules\Pipeline\StageService();
		$stats  = new \Vakanssi\Modules\Pipeline\PipelineStats( null, $stages );
		?>
		<div class="wrap vakanssi-wrap">
			<h1><?php esc_html_e( 'Hiring HQ', 'vakanssi' ); ?></h1>
			<?php
			// Where core's common.js moves admin notices to. Without it the
			// fallback takes over and it relocates every div.notice after the
			// first h1 or h2 it can find, which on this screen is a band
			// heading well down the page.
			?>
			<hr class="wp-header-end">

			<?php if ( isset( $_GET['vakanssi_welcome'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only success notice. ?>
				<div class="notice notice-success"><p><?php esc_html_e( 'Setup complete. Vakanssi is ready to receive applications.', 'vakanssi' ); ?></p></div>
			<?php endif; ?>

			<?php
			// Landing notice for a request rescued by UnavailableScreenRedirect:
			// the screen the user asked for belongs to a module that is switched
			// off. Say which one and where to switch it back on, rather than the
			// bare "not allowed" WordPress would otherwise have shown.
			$explained = $this->render_unavailable_module_notice( $modules );
			?>

			<?php
			// Onboarding checklist: front-and-center for a new site (its pipeline is
			// still empty), gone once every step is done — see the design spec.
			$gs = $this->getting_started_items();
			if ( ! $gs['all_done'] ) {
				$this->render_getting_started_panel( $gs, $stats );
			}
			?>

			<?php
			if ( $modules && $modules->is_active( 'pipeline' ) ) {
				( new RecruiterDashboard( $modules, $stages, $stats ) )->render();
			} else {
				$this->render_pipeline_off_card( $modules, $explained );
			}
			?>
		</div>
		<?php
	}

	/**
	 * Say why Hiring HQ is empty when Applications is switched off.
	 *
	 * Everything on this screen reports on the pipeline, so gating the body on
	 * the module is right; rendering nothing in its place was not. A site that
	 * had finished setup and switched Applications off got literally
	 * `<h1>Hiring HQ</h1>` and no other content, on the very screen
	 * {@see UnavailableScreenRedirect} routes rescued links to. Same "switched
	 * off" grammar and capability split as
	 * {@see render_unavailable_module_notice()}, in the page body where the eye
	 * lands.
	 *
	 * @param \Vakanssi\Core\Modules\ModuleRegistry|null $modules   Module registry.
	 * @param string                                     $explained Module id the landing notice already explained, or ''.
	 * @return void
	 */
	private function render_pipeline_off_card( $modules, $explained ) {
		$module = $modules ? $modules->get( 'pipeline' ) : null;
		if ( null === $module ) {
			return;
		}

		// The dashboard wrapper carries the card-chrome overrides (see
		// dashboard.css), so the off-state card sits at the same width and
		// padding as the cards it replaces.
		echo '<div class="vakanssi-dash">';

		// 'file' is the glyph this module already wears on Tools, Features (see
		// render_module_row()'s icon map): a feature that is off should not be
		// wearing a different face from the switch that turns it back on.
		SettingsUi::card_open( 'file', $module->label(), '' );

		if ( $module->id() === $explained ) {
			// One explanation per page. Arriving through the rescue redirect
			// already printed "that screen belongs to X, which is switched off"
			// and the link to the switch, a few pixels above this; repeating
			// both here reads as a stutter, so the card only has to answer the
			// second question, which is why THIS screen is bare.
			printf(
				'<p class="vakanssi-dash-empty">%s</p>',
				esc_html__( 'Hiring HQ reports on your candidate pipeline, so there is nothing to show here.', 'vakanssi' )
			);
		} else {
			printf(
				'<p class="vakanssi-dash-empty">%1$s %2$s</p>',
				esc_html(
					sprintf(
						// Kept identical to the twin in RecruiterDashboard: one
						// msgid emitted from two places reaches the translator as
						// a single entry carrying both notes, so two different
						// examples would read as a contradiction.
						/* translators: %s: Feature name, as shown under Tools, Features. */
						__( '%s is switched off, so there is nothing to show here.', 'vakanssi' ),
						$module->label()
					)
				),
				wp_kses_post( self::features_link_html() )
			);
		}

		SettingsUi::card_close();
		echo '</div>';
	}

	/**
	 * The "here is the switch" half of a switched-off explanation: a link to
	 * Tools, Features for whoever can flip it, and who to ask for everyone else.
	 *
	 * One implementation because the sentence has to read the same wherever a
	 * switched-off feature is met: the landing notice here, and the Hiring HQ
	 * cards in {@see RecruiterDashboard}.
	 *
	 * @return string Escaped markup.
	 */
	public static function features_link_html() {
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			return esc_html__( 'Ask an administrator to turn it back on.', 'vakanssi' );
		}

		return sprintf(
			'<a href="%s">%s</a>',
			esc_url(
				add_query_arg(
					array(
						'page' => self::MENU_SLUG . '-tools',
						'tab'  => 'features',
					),
					admin_url( 'admin.php' )
				)
			),
			esc_html__( 'Turn it back on under Tools, Features.', 'vakanssi' )
		);
	}

	/**
	 * Say so when a bookmarked tab is not there any more.
	 *
	 * A module that is switched off registers no settings tab, which is
	 * correct. What was not correct is what happened next: the tab dispatcher
	 * could not find the requested `?tab=`, silently rendered the FIRST tab
	 * instead, and returned HTTP 200. Nothing anywhere said the requested tab
	 * had been skipped, so a bookmark quietly started showing different
	 * settings, which is the worst kind of dead link because it does not look
	 * like one.
	 *
	 * Deliberately a notice rather than a redirect: the admin asked for a
	 * specific screen and is entitled to know it was not honoured.
	 *
	 * Several different things look alike here, and each gets its own
	 * sentence: a tab that exists but this account cannot open; a tab whose
	 * feature(s) are not running, named, and split by why (the operator
	 * switched them off, or they are on but cannot run: a feature they need is
	 * off, or it is not available on this site); and an address that names no
	 * tab any feature could bring back. A tab id that merely equals a module
	 * id (`?tab=notes`) used to be read as "switched off", which told the
	 * admin a feature had a tab it never has.
	 *
	 * @param string                         $tab      The requested tab id, or '' when nothing was missing.
	 * @param array<string, string|string[]> $owners   Tab id => the module id(s) that register it; any one of them running brings it back.
	 * @param string                         $fallback Label of the tab shown instead.
	 * @param bool                           $hidden   Whether the tab exists but this user cannot open it.
	 * @return void
	 */
	private function render_missing_tab_notice( $tab, array $owners, $fallback, $hidden = false ) {
		if ( '' === $tab ) {
			return;
		}

		if ( $hidden ) {
			printf(
				'<div class="notice notice-warning"><p>%s</p></div>',
				esc_html(
					sprintf(
						/* translators: %s: label of the tab shown instead, e.g. "General". */
						__( 'Your account cannot open that tab, so you are on %s instead.', 'vakanssi' ),
						$fallback
					)
				)
			);
			return;
		}

		$not_running = $this->owners_not_running( $tab, $owners );
		if ( array() === $not_running ) {
			printf(
				'<div class="notice notice-warning"><p>%s</p></div>',
				esc_html(
					sprintf(
						/* translators: %s: label of the tab shown instead, e.g. "General". */
						__( 'That tab does not exist, so you are on %s instead.', 'vakanssi' ),
						$fallback
					)
				)
			);
			return;
		}

		// "Switched off" only when the operator turned every one of them off;
		// a module whose own switch is on but cannot run (a feature it needs
		// is off, or it is not available) is "not running", and turning it
		// "back on" would change nothing.
		$labels  = array();
		$all_off = true;
		$modules = $this->container->get( 'modules' );
		foreach ( $not_running as $module ) {
			$labels[] = $module->label();
			if ( \Vakanssi\Core\Modules\ModuleState::REASON_DISABLED !== $modules->state( $module->id() )->reason() ) {
				$all_off = false;
			}
		}
		$names = self::or_list( $labels );
		$count = count( $labels );

		if ( $all_off ) {
			$lede = sprintf(
				/* translators: 1: feature name(s), e.g. "Interviews" or "CSV Import or Import", 2: label of the tab shown instead, e.g. "General". */
				_n(
					'That tab needs %1$s, which is switched off, so you are on %2$s instead.',
					'That tab needs %1$s, which are switched off, so you are on %2$s instead.',
					$count,
					'vakanssi'
				),
				$names,
				$fallback
			);
		} else {
			$lede = sprintf(
				/* translators: 1: feature name(s), e.g. "Interviews" or "CSV Import or Import", 2: label of the tab shown instead, e.g. "General". */
				_n(
					'That tab needs %1$s, which is not running, so you are on %2$s instead.',
					'That tab needs %1$s, which are not running, so you are on %2$s instead.',
					$count,
					'vakanssi'
				),
				$names,
				$fallback
			);
		}

		// One neutral pointer for every case: "Turn it back on" is wrong for a
		// list (any one of them is enough), and not enough for a switched-off
		// module that also needs another feature (its state reads "disabled"
		// first; see ModuleRegistry::effective_reason()). The Features screen
		// says what each one needs.
		$more = current_user_can( Capabilities::MANAGE_SETTINGS )
			? sprintf(
				'<a href="%s">%s</a>',
				esc_url(
					add_query_arg(
						array(
							'page' => self::MENU_SLUG . '-tools',
							'tab'  => 'features',
						),
						admin_url( 'admin.php' )
					)
				),
				esc_html__( 'See which features are on under Tools, Features.', 'vakanssi' )
			)
			: '';

		printf(
			'<div class="notice notice-warning"><p>%s %s</p></div>',
			esc_html( $lede ),
			wp_kses_post( $more )
		);
	}

	/**
	 * Feature names joined with "or": any one of them brings the tab back.
	 *
	 * @param string[] $labels Feature names.
	 * @return string
	 */
	private static function or_list( array $labels ) {
		$last = (string) array_pop( $labels );
		if ( array() === $labels ) {
			return $last;
		}

		return sprintf(
			/* translators: 1: feature names separated by commas, 2: the last feature name. Example: "CSV Import or Import". */
			__( '%1$s or %2$s', 'vakanssi' ),
			implode( ', ', $labels ),
			$last
		);
	}

	/**
	 * The modules that register a tab and are not running now: the ones that
	 * would bring it back.
	 *
	 * A module that did not boot never registered its tab, so the settings
	 * registry cannot answer this; {@see MODULE_SETTINGS_TABS} (and the Tools
	 * screen's own list, which counts Import only while a rival plugin's data
	 * is on the site) can. Empty when the tab has no owner, or when every
	 * owner is running: then the tab is missing for some other reason, and no
	 * feature is to blame.
	 *
	 * @param string                         $tab    Tab id.
	 * @param array<string, string|string[]> $owners Tab id => module id(s).
	 * @return array<int, \Vakanssi\Core\Modules\ModuleInterface>
	 */
	private function owners_not_running( $tab, array $owners ) {
		$modules = $this->container->has( 'modules' ) ? $this->container->get( 'modules' ) : null;
		if ( ! $modules || ! isset( $owners[ $tab ] ) ) {
			return array();
		}

		$not_running = array();
		foreach ( (array) $owners[ $tab ] as $id ) {
			$module = $modules->get( $id );
			if ( null !== $module && ! $modules->is_active( $id ) ) {
				$not_running[] = $module;
			}
		}

		return $not_running;
	}

	/**
	 * Explain a request that {@see UnavailableScreenRedirect} rescued.
	 *
	 * The module id arrives in the URL, so it is treated as untrusted: it is
	 * only ever used after resolving to a real registered module, and the
	 * module's own label is printed rather than anything from the request.
	 * An unknown id renders nothing.
	 *
	 * Nor does a module that is actually running. The id had only to name a
	 * real module, never to be switched off, so anyone who could open this
	 * screen could append `?vakanssi_unavailable=jobs` and be told that Jobs
	 * was switched off; `?vakanssi_unavailable=pipeline` printed "Applications
	 * is switched off" directly above the working dashboard. The redirect that
	 * sets this argument only ever fires for an inactive module, so re-checking
	 * costs nothing real and makes the sentence true by construction rather
	 * than by trusting the URL that carried it.
	 *
	 * Returns the module it explained so the caller can avoid saying the same
	 * thing twice on one page: {@see render_pipeline_off_card()} covers exactly
	 * the same ground when the rescued module is the one gating this screen.
	 *
	 * @param \Vakanssi\Core\Modules\ModuleRegistry|null $modules Module registry.
	 * @return string Module id explained, or '' when nothing was printed.
	 */
	private function render_unavailable_module_notice( $modules ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only landing notice.
		if ( ! $modules || ! isset( $_GET[ UnavailableScreenRedirect::QUERY_ARG ] ) ) {
			return '';
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only landing notice.
		$id     = sanitize_key( wp_unslash( $_GET[ UnavailableScreenRedirect::QUERY_ARG ] ) );
		$module = $modules->get( $id );
		if ( null === $module || $modules->is_active( $id ) ) {
			return '';
		}

		printf(
			'<div class="notice notice-warning"><p>%1$s %2$s</p></div>',
			esc_html(
				sprintf(
					/* translators: %s: Module name, e.g. "Applications". */
					__( 'That screen belongs to %s, which is switched off, so it is not available right now.', 'vakanssi' ),
					$module->label()
				)
			),
			wp_kses_post( self::features_link_html() )
		);

		return $module->id();
	}

	/**
	 * The Getting-started checklist items with live completion, plus whether
	 * every step is done. Single source of truth for the board gate and the
	 * Settings ▸ Status re-entry.
	 *
	 * Every item is filtered by the capability its LINK needs, not by the one
	 * that gets you onto the screen. Hiring HQ is gated on VIEW_APPLICATIONS and
	 * {@see HiringWorkspace} deliberately lands hiring-only staff there at login,
	 * but three of these steps go to MANAGE_SETTINGS screens and one to the job
	 * editor (MANAGE_JOBS) — so a Hiring Manager (neither) was shown four links
	 * that all `wp_die()`, and a Recruiter (no MANAGE_SETTINGS) three. An item
	 * nobody can act on is not a checklist entry, it is a dead end; with none
	 * left the caller drops the panel entirely.
	 *
	 * @return array{items: array<int, array<string, mixed>>, all_done: bool, real_job: bool}
	 */
	private function getting_started_items() {
		$progress     = self::setup_progress();
		$wizard_done  = $progress['wizard'];
		$company_done = $progress['company'];
		$careers_done = $progress['careers'];
		$real_job     = $progress['first_job'];

		$storage_state = StorageNotice::state( $this->container->get( 'storage' ) );

		$items = array(
			array(
				'check' => 'wizard',
				'cap'   => Capabilities::MANAGE_SETTINGS,
				'done'  => $wizard_done,
				'url'   => admin_url( 'admin.php?page=' . OnboardingWizard::SLUG ),
				'label' => __( 'Run the setup wizard', 'vakanssi' ),
				'hint'  => __( 'company, sender email, careers page, and sample data.', 'vakanssi' ),
			),
			array(
				'check' => 'company',
				'cap'   => Capabilities::MANAGE_SETTINGS,
				'done'  => $company_done,
				'url'   => admin_url( 'admin.php?page=' . self::MENU_SLUG . '-settings' ),
				'label' => __( 'Set your company name', 'vakanssi' ),
				'hint'  => __( 'used in Google-for-Jobs data and candidate emails.', 'vakanssi' ),
			),
			array(
				'check' => 'careers',
				'cap'   => Capabilities::MANAGE_SETTINGS,
				'done'  => $careers_done,
				'url'   => admin_url( 'admin.php?page=' . OnboardingWizard::SLUG . '&step=3' ),
				'label' => __( 'Publish a careers page', 'vakanssi' ),
				'hint'  => __( 'a public home for your open positions.', 'vakanssi' ),
			),
			// Before the first job: the deny rule has to be in place before an
			// applicant can upload. Same state as the storage notice and the
			// System status card ({@see StorageNotice::state()}).
			array(
				'check'  => 'storage',
				'cap'    => Capabilities::MANAGE_SETTINGS,
				'done'   => StorageNotice::STATE_PROTECTED === $storage_state,
				'blocks' => self::storage_step_blocks( $storage_state ),
				'url'    => StorageNotice::status_url(),
				'label'  => __( 'Protect candidate files', 'vakanssi' ),
				'hint'   => $this->storage_step_hint( $storage_state ),
			),
			array(
				'check' => 'first_job',
				'cap'   => Capabilities::MANAGE_JOBS,
				'done'  => $real_job,
				'url'   => admin_url( 'post-new.php?post_type=vakanssi_job' ),
				'label' => __( 'Publish your first job', 'vakanssi' ),
				'hint'  => __( 'with location, salary, and Google-for-Jobs structured data.', 'vakanssi' ),
			),
		);

		$visible = array();
		foreach ( $items as $item ) {
			if ( current_user_can( $item['cap'] ) ) {
				$visible[] = $item;
			}
		}
		$items = array_values( $visible );

		// An empty list reports "all done" so every caller drops the panel: the
		// alternative is an eternally-incomplete checklist for someone with no
		// way to complete it.
		//
		// A step that does not block (see storage_step_blocks()) stays on the
		// list while the list is open, but does not hold it open by itself.
		$all_done = true;
		foreach ( $items as $item ) {
			if ( ! $item['done'] && ( ! isset( $item['blocks'] ) || $item['blocks'] ) ) {
				$all_done = false;
				break;
			}
		}

		return array(
			'items'    => $items,
			'all_done' => $all_done,
			// Kept beside the items rather than read back from the first_job
			// item, which a user without the jobs capability never receives.
			'real_job' => $real_job,
		);
	}

	/**
	 * The four Getting-started steps other than storage, done or not. Read by
	 * the checklist and, once, by the install and upgrade decision below
	 * ({@see decide_storage_step_exemption()}), which runs outside wp-admin
	 * too, so it is static and needs no capability.
	 *
	 * @return array{wizard: bool, company: bool, careers: bool, first_job: bool}
	 */
	public static function setup_progress() {
		$careers_id = (int) vakanssi_option( OnboardingWizard::CAREERS_OPTION, 0 );

		// A published job that is NOT sample content.
		$real_job = new \WP_Query(
			array(
				'post_type'      => 'vakanssi_job',
				'post_status'    => 'publish',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- single NOT EXISTS check on an admin screen.
					array(
						'key'     => SampleContent::JOB_FLAG,
						'compare' => 'NOT EXISTS',
					),
				),
			)
		);

		return array(
			'wizard'    => (bool) vakanssi_option( 'onboarded' ),
			'company'   => '' !== (string) vakanssi_setting( 'company_name', '' ),
			'careers'   => $careers_id > 0 && 'publish' === get_post_status( $careers_id ),
			'first_job' => array() !== $real_job->posts,
		);
	}

	/**
	 * Option recording, once per site, whether setup was already complete
	 * when the Getting-started storage step arrived: 'yes' on a site upgraded
	 * from a version without the step whose other four steps were all done
	 * then, 'no' on a fresh install or any other site. Written only by
	 * {@see decide_storage_step_exemption()}, at install or upgrade time,
	 * never while a screen renders; missing reads as 'no'.
	 */
	const STORAGE_STEP_EXEMPT_OPTION = 'checklist_storage_exempt';

	/**
	 * Decide, once, whether the storage step may hold this site's checklist
	 * open. A fresh install never is exempt: its owner may well publish the
	 * first job from the wizard before opening Hiring HQ, and that is exactly
	 * when the step matters. An existing site is exempt when its other four
	 * steps were already done, so a checklist that had gone away does not come
	 * back after an upgrade; the storage notice and Site Health carry the
	 * warning there. A decision already recorded is never changed.
	 *
	 * Called by Activator::provision() (with $fresh true when the site has no
	 * install record yet) and on `vakanssi/upgraded`.
	 *
	 * @param bool $fresh Whether this is the site's first install.
	 * @return void
	 */
	public static function decide_storage_step_exemption( $fresh = false ) {
		if ( false !== vakanssi_option( self::STORAGE_STEP_EXEMPT_OPTION ) ) {
			return;
		}

		$exempt = false;
		if ( ! $fresh ) {
			$exempt = ! in_array( false, self::setup_progress(), true );
		}

		vakanssi_update_option( self::STORAGE_STEP_EXEMPT_OPTION, $exempt ? 'yes' : 'no' );
	}

	/**
	 * The `vakanssi/upgraded` listener for {@see decide_storage_step_exemption()}:
	 * an upgrade is never a fresh install.
	 *
	 * @return void
	 */
	public static function decide_storage_step_exemption_on_upgrade() {
		self::decide_storage_step_exemption( false );
	}

	/**
	 * Whether the unprotected storage step keeps the Getting-started
	 * checklist open on its own.
	 *
	 * An unusable storage location always does: candidate files cannot be
	 * stored, so setup is not done. Otherwise only a measured exposure does:
	 * "could not confirm" may never resolve on a host that cannot request its
	 * own URLs, and a checklist that can never finish teaches people to
	 * ignore it. And not on a site recorded as exempt
	 * ({@see decide_storage_step_exemption()}). Reads only; never writes.
	 *
	 * @param string $state StorageNotice::state() answer.
	 * @return bool
	 */
	private static function storage_step_blocks( $state ) {
		if ( StorageNotice::STATE_INVALID === $state ) {
			return true;
		}

		if ( 'yes' === vakanssi_option( self::STORAGE_STEP_EXEMPT_OPTION, 'no' ) ) {
			return false;
		}

		return StorageNotice::STATE_SETUP_EXPOSED === $state || StorageNotice::STATE_LIVE_EXPOSED === $state;
	}

	/**
	 * The storage step's hint, in the same state the storage notice shows.
	 *
	 * @param string $state StorageNotice::state() answer.
	 * @return string
	 */
	private function storage_step_hint( $state ) {
		if ( StorageNotice::STATE_INVALID === $state ) {
			return __( 'candidate files cannot be stored: fix the storage folder setting.', 'vakanssi' );
		}
		if ( StorageNotice::STATE_LIVE_EXPOSED === $state ) {
			return __( 'needed now: CVs can be downloaded directly.', 'vakanssi' );
		}
		if ( StorageNotice::STATE_LIVE_UNVERIFIED === $state ) {
			return __( 'not confirmed: add the server rule, then check again.', 'vakanssi' );
		}

		return __( 'one server setting, so CVs cannot be downloaded directly.', 'vakanssi' );
	}

	/**
	 * Whether the site is plainly already hiring, so the setup checklist can
	 * start collapsed rather than pushing the operational screen below the fold.
	 *
	 * A site with published roles and applications in the pipeline does not need
	 * four setup steps as the first thing it sees every morning. The panel stays
	 * on the page, and stays open while there is nothing else to show. Sample
	 * content does not count: a site whose only jobs or active applications are
	 * the sample set is still being set up, so the steps stay open there too.
	 *
	 * The stats service is passed in rather than built here so this shares the
	 * one the command center below is about to use: `active_total()` is memoized
	 * per instance, and a second instance simply re-ran the aggregate. The
	 * real-job answer comes from the checklist, which already asked it, so the
	 * only query this adds is the real-application one, and only on a site
	 * that has a real job and active applications.
	 *
	 * @param \Vakanssi\Modules\Pipeline\PipelineStats $stats    Pipeline stats for this render.
	 * @param bool                                     $real_job Whether a published job that is not sample content exists.
	 * @return bool
	 */
	private function site_is_operating( $stats, $real_job ) {
		if ( ! $real_job ) {
			return false;
		}

		if ( $stats->active_total() < 1 ) {
			return false;
		}

		return ( new SampleContent() )->has_real_active_application();
	}

	/**
	 * Render the Getting-started checklist as the board panel (a collapsible card
	 * shown above the operational bands while setup is incomplete). The Settings ▸
	 * Status re-entry uses a SettingsUi card instead — see render_getting_started_card().
	 *
	 * @param array{items: array<int, array<string, mixed>>, all_done: bool, real_job: bool} $gs    Checklist data.
	 * @param \Vakanssi\Modules\Pipeline\PipelineStats                                       $stats Pipeline stats for this render.
	 * @return void
	 */
	private function render_getting_started_panel( array $gs, $stats ) {
		// The heading below sits outside the <details>, not inside the <summary>
		// where it used to be. A summary is exposed as a button, and several
		// screen readers do not surface a heading nested in one, so "Getting
		// started" could be missing from the heading list of the screen it opens.
		// Visually hidden because the summary already prints those words where
		// the eye needs them: the same two-copies-two-audiences split the
		// tooltips on this screen use.
		?>
		<h2 class="screen-reader-text"><?php esc_html_e( 'Getting started', 'vakanssi' ); ?></h2>
		<details class="vakanssi-dash-card vakanssi-panel"<?php echo $this->site_is_operating( $stats, ! empty( $gs['real_job'] ) ) ? '' : ' open'; ?>>
			<summary class="vakanssi-panel-summary">
				<span class="vakanssi-panel-title"><?php esc_html_e( 'Getting started', 'vakanssi' ); ?></span>
			</summary>

			<div class="vakanssi-panel-body">
				<?php $this->render_getting_started_body( $gs ); ?>
			</div>
		</details>
		<?php
	}

	/**
	 * Render the Getting-started checklist body: the setup step timeline plus the
	 * "review next" action row. Shared by the board panel and the Settings ▸
	 * Status card so both stay in lock-step. (Sample-content cleanup is its own
	 * card on the Status tab now — see {@see render_remove_sample_card()}.)
	 *
	 * @param array{items: array<int, array<string, mixed>>, all_done: bool, real_job: bool} $gs Checklist data.
	 * @return void
	 */
	private function render_getting_started_body( array $gs ) {
		// The first still-incomplete step is spotlighted as the "next action":
		// a hollow marker with the amber V-person dot and a "Next" badge.
		// A step that does not hold the list open is not offered as "Next".
		$next_index = -1;
		foreach ( $gs['items'] as $i => $item ) {
			if ( empty( $item['done'] ) && ( ! isset( $item['blocks'] ) || $item['blocks'] ) ) {
				$next_index = $i;
				break;
			}
		}
		?>
		<ul class="vakanssi-checklist">
			<?php
			foreach ( $gs['items'] as $i => $item ) :
				$is_next = ( $i === $next_index );
				$state   = $item['done'] ? 'is-done' : ( $is_next ? 'is-next' : 'is-pending' );
				?>
				<li class="vakanssi-check <?php echo esc_attr( $state ); ?>" data-check="<?php echo esc_attr( $item['check'] ); ?>">
					<span class="vakanssi-check-marker" aria-hidden="true">
						<?php if ( $item['done'] ) : ?>
							<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" focusable="false"><path d="m5 12 5 5L20 6"/></svg>
						<?php elseif ( $is_next ) : ?>
							<span class="vakanssi-check-dot"></span>
						<?php endif; ?>
					</span>
					<span class="vakanssi-check-text">
						<span class="vakanssi-check-label">
							<a href="<?php echo esc_url( $item['url'] ); ?>"><?php echo esc_html( $item['label'] ); ?></a>
							<?php if ( $is_next ) : ?>
								<span class="vakanssi-next-tag"><?php esc_html_e( 'Next', 'vakanssi' ); ?></span>
							<?php elseif ( $item['done'] ) : ?>
								<span class="screen-reader-text"><?php esc_html_e( '(done)', 'vakanssi' ); ?></span>
							<?php endif; ?>
						</span>
						<span class="vakanssi-check-hint"><?php echo esc_html( $item['hint'] ); ?></span>
					</span>
				</li>
			<?php endforeach; ?>
		</ul>

		<?php
		// Both sentences below lead with "Open Applications", so neither can be
		// shown when Applications is switched off: the screen is not registered,
		// and telling someone their next step is to open a feature they have
		// turned off is worse than saying nothing. The checklist above still
		// renders; only this next-step line goes.
		//
		// The whole row goes with it, wrapper included. Testing this inside the
		// markup left the arrow behind on its own: a decorative glyph in a
		// bordered box pointing at nothing, which on a pipeline-off Hiring HQ was
		// one of only two things on the page.
		if ( ! vakanssi_module_active( 'pipeline' ) ) {
			return;
		}
		?>

		<div class="vakanssi-setup-next">
			<span class="vakanssi-setup-next__icon" aria-hidden="true">
				<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg>
			</span>
			<span class="vakanssi-setup-next__text">
				<?php
				// The email-settings half of this line is a MANAGE_SETTINGS screen,
				// so a Recruiter or Hiring Manager reading this panel gets the
				// inbox sentence on its own rather than a link that wp_die()s.
				if ( current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
					printf(
						/* translators: 1: opening link to the Applications inbox, 2: closing link, 3: opening link to email settings, 4: closing link. */
						esc_html__( '%1$sOpen Applications%2$s to review applicants and move them through your stages, or %3$scustomise candidate emails%4$s.', 'vakanssi' ),
						'<a href="' . esc_url( admin_url( 'admin.php?page=' . InboxPage::SLUG ) ) . '">',
						'</a>',
						'<a href="' . esc_url( admin_url( 'admin.php?page=' . self::MENU_SLUG . '-settings&tab=emails' ) ) . '">',
						'</a>'
					);
				} else {
					printf(
						/* translators: 1: opening link to the Applications inbox, 2: closing link. */
						esc_html__( '%1$sOpen Applications%2$s to review applicants and move them through your stages.', 'vakanssi' ),
						'<a href="' . esc_url( admin_url( 'admin.php?page=' . InboxPage::SLUG ) ) . '">',
						'</a>'
					);
				}
				?>
			</span>
		</div>
		<?php
	}

	/**
	 * Render the Settings ▸ Status tab: install health, and (added in the setup
	 * re-entry) the Getting-started checklist. Admin-only via the tab capability.
	 *
	 * @return void
	 */
	public function render_status_tab() {
		?>
		<?php if ( isset( $_GET['vakanssi-sample-removed'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only success notice. ?>
			<div class="notice notice-success"><p><?php esc_html_e( 'Sample content removed.', 'vakanssi' ); ?></p><?php $this->render_kept_sample_jobs(); ?></div>
		<?php endif; ?>
		<p class="hp-set-intro"><?php esc_html_e( 'Your setup progress and install health, at a glance.', 'vakanssi' ); ?></p>
		<?php
		// Full width and first, but only while something failed: a candidate
		// who never got their email is the one problem on this tab that needs
		// action today. Site Health links here ({@see SiteHealth::email_test()}).
		$this->render_failed_emails_card();

		// Two column stacks (not a row-flowed grid): the right column packs its
		// short cards together — System status, Email test, then the conditional
		// Sample-content cleanup — beside the tall Support report on the left, so
		// nothing floats away from the card above it. Both columns start at the
		// top, so Getting-started and System status still read as the top "row".
		echo '<div class="vakanssi-card-cols">';
		echo '<div class="vakanssi-card-cols__col">';
		$this->render_getting_started_card( $this->getting_started_items() );
		$this->render_support_report_card();
		echo '</div>';
		echo '<div class="vakanssi-card-cols__col">';
		$this->render_system_status();
		$this->render_email_test_card();
		$this->render_remove_sample_card();
		echo '</div>';
		echo '</div>';
	}

	/**
	 * Render the "Support report" card: a read-only snapshot of the site
	 * environment and Vakanssi's own state, with client-side Copy and Download
	 * buttons so the user can send it to support. The report itself is built by
	 * {@see SupportReport}, which guarantees no candidate PII and no secrets.
	 *
	 * @return void
	 */
	private function render_support_report_card() {
		SettingsUi::card_open(
			'clipboard',
			__( 'Support report', 'vakanssi' ),
			__( 'A snapshot of your environment and Vakanssi setup to send to support. No candidate personal data is included.', 'vakanssi' ),
			'',
			'',
			'support-report',
			'help/troubleshooting'
		);
		$report   = new SupportReport();
		$sections = $report->sections();
		$text     = $report->to_text();
		$host     = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		?>
		<div class="vakanssi-report">
			<div class="vakanssi-report__bar">
				<div class="vakanssi-report__meta">
					<?php if ( '' !== $host ) : ?>
						<code><?php echo esc_html( $host ); ?></code>
					<?php endif; ?>
					<code>v<?php echo esc_html( VAKANSSI_VERSION ); ?></code>
					<span>
						<?php
						printf(
							/* translators: %s: report generation timestamp (UTC). */
							esc_html__( 'Generated %s UTC', 'vakanssi' ),
							esc_html( gmdate( 'Y-m-d H:i' ) )
						);
						?>
					</span>
				</div>
				<div class="vakanssi-report__actions">
					<button type="button" class="button button-primary" data-vakanssi-support-copy>
						<?php esc_html_e( 'Copy report', 'vakanssi' ); ?>
					</button>
					<button type="button" class="button" data-vakanssi-support-download>
						<?php esc_html_e( 'Download .txt', 'vakanssi' ); ?>
					</button>
					<span class="vakanssi-report__feedback" role="status" aria-live="polite"></span>
				</div>
			</div>

			<div class="vakanssi-report__console" tabindex="0" role="group" aria-label="<?php esc_attr_e( 'Support report preview', 'vakanssi' ); ?>">
				<?php foreach ( $sections as $title => $rows ) : ?>
					<section class="vakanssi-report__section">
						<h4 class="vakanssi-report__eyebrow"><?php echo esc_html( $title ); ?></h4>
						<dl class="vakanssi-report__rows">
							<?php foreach ( $rows as $label => $value ) : ?>
								<div class="vakanssi-report__row">
									<dt><?php echo esc_html( $label ); ?></dt>
									<dd><?php echo esc_html( $value ); ?></dd>
								</div>
							<?php endforeach; ?>
						</dl>
					</section>
				<?php endforeach; ?>
			</div>

			<p class="vakanssi-report__note"><?php esc_html_e( 'Copies and downloads as plain text. No candidate personal data is included.', 'vakanssi' ); ?></p>

			<?php // Plain-text source of truth for copy / download; kept off-screen. ?>
			<textarea
				id="vakanssi-support-report"
				class="vakanssi-support-report screen-reader-text"
				readonly="readonly"
				rows="14"
				aria-hidden="true"
				tabindex="-1"
			><?php echo esc_textarea( $text ); ?></textarea>
		</div>
		<?php
		SettingsUi::card_close();
	}

	/**
	 * Render the "Run compatibility test" card: a button that POSTs to the
	 * {@see handle_compat_test()} admin-post handler, plus the last stored
	 * results (if any).
	 *
	 * @return void
	 */
	/**
	 * Render the "Email test" card: send a test message through the site's real
	 * mail path to confirm candidate notifications will actually be delivered.
	 * The send is handled by {@see handle_email_test()} / the shared
	 * {@see OnboardingWizard::send_test_email()}.
	 *
	 * @return void
	 */
	private function render_email_test_card() {
		$settings   = (array) get_option( \Vakanssi\Modules\Email\EmailTemplates::OPTION, array() );
		$default_to = isset( $settings['notify_email'] ) && is_email( $settings['notify_email'] )
			? (string) $settings['notify_email']
			: (string) get_option( 'admin_email' );

		SettingsUi::card_open(
			'mail',
			__( 'Email test', 'vakanssi' ),
			// "can send", not "can deliver": this proves the handoff to the mail
			// transport, which is what the result copy below already says. Only
			// the inbox you send it to can answer the delivery half.
			__( 'Sends one real email so you can check it arrives. If it fails, or lands in spam, you likely need an SMTP plugin or mail service.', 'vakanssi' ),
			'',
			'',
			'email-test',
			'help/emails-not-arriving'
		);
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="vakanssi-email-test">
			<input type="hidden" name="action" value="vakanssi_email_test" />
			<?php wp_nonce_field( 'vakanssi_email_test' ); ?>
			<label for="vakanssi_test_to" class="screen-reader-text"><?php esc_html_e( 'Recipient email address', 'vakanssi' ); ?></label>
			<input type="email" id="vakanssi_test_to" name="vakanssi_test_to" value="<?php echo esc_attr( $default_to ); ?>" class="regular-text" placeholder="you@example.com" />
			<?php submit_button( __( 'Send test email', 'vakanssi' ), 'secondary', 'submit', false ); ?>
		</form>
		<?php $this->render_email_test_result(); ?>
		<?php
		SettingsUi::card_close();
	}

	/**
	 * Render the outcome of the last email test, if one just ran.
	 *
	 * @return void
	 */
	private function render_email_test_result() {
		if ( ! isset( $_GET['vakanssi-email-test'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display flag.
			return;
		}
		$result = get_transient( 'vakanssi_email_test_' . get_current_user_id() );
		if ( ! is_array( $result ) ) {
			return;
		}
		$to = isset( $result['to'] ) ? (string) $result['to'] : '';

		echo '<ul class="vakanssi-check-list">';
		if ( ! empty( $result['sent'] ) ) {
			printf(
				'<li class="vakanssi-check-row is-ok">%s<span class="vakanssi-check-row__body"><strong>%s</strong><span>%s</span></span></li>',
				wp_kses( SettingsUi::icon( 'check' ), Svg::icons() ),
				esc_html__( 'Test email sent', 'vakanssi' ),
				sprintf(
					/* translators: %s: recipient email address. */
					esc_html__( 'Sent to %s. Check that inbox, including its spam folder.', 'vakanssi' ),
					'<code>' . esc_html( $to ) . '</code>'
				)
			);
		} elseif ( 'invalid_address' === ( isset( $result['reason'] ) ? (string) $result['reason'] : '' ) ) {
			printf(
				'<li class="vakanssi-check-row is-warn">%s<span class="vakanssi-check-row__body"><strong>%s</strong><span>%s</span></span></li>',
				wp_kses( SettingsUi::icon( 'info' ), Svg::icons() ),
				esc_html__( 'Not a valid email address', 'vakanssi' ),
				esc_html__( 'Nothing was sent. Check the address for typos or stray characters, then try again.', 'vakanssi' )
			);
		} else {
			printf(
				'<li class="vakanssi-check-row is-warn">%s<span class="vakanssi-check-row__body"><strong>%s</strong><span>%s</span></span></li>',
				wp_kses( SettingsUi::icon( 'info' ), Svg::icons() ),
				esc_html__( 'Could not send', 'vakanssi' ),
				esc_html__( 'Your site refused to send the email. That usually means the host has no mail transport configured; an SMTP plugin (or your host’s mail service) fixes it.', 'vakanssi' )
			);
		}
		echo '</ul>';
	}

	/**
	 * Render stored probe results, if any.
	 *
	 * @return void
	 */
	private function render_compat_results() {
		if ( ! isset( $_GET['vakanssi-compat-test'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display flag.
			return;
		}
		$results = get_transient( 'vakanssi_compat_results_' . get_current_user_id() );
		if ( ! is_array( $results ) ) {
			return;
		}
		$labels      = array(
			'apply'     => __( 'Application form (public POST)', 'vakanssi' ),
			'rest'      => __( 'REST API (admin boards)', 'vakanssi' ),
			'careers'   => __( 'Open positions and job pages', 'vakanssi' ),
			'challenge' => __( 'Anti-spam challenge', 'vakanssi' ),
		);
		$explain     = array(
			'pass'                 => __( 'Working.', 'vakanssi' ),
			'skipped'              => __( 'Skipped.', 'vakanssi' ),
			'pass_no_challenge'    => __( 'The form itself is reachable and working. This test does not complete the anti-spam challenge, so see the row below for that.', 'vakanssi' ),
			'challenge_unverified' => __( 'Not confirmed working. Until it is, applicants may be refused by a challenge they cannot complete. Use "Test these keys" on the Application form tab.', 'vakanssi' ),
			'blocked'              => __( 'Blocked before reaching WordPress. Check your firewall, security plugin, or wp-admin protection.', 'vakanssi' ),
			'unreachable'          => __( 'The server could not reach itself over HTTP (loopback blocked).', 'vakanssi' ),
			'stripped'             => __( 'Query strings are being dropped by a cache or CDN.', 'vakanssi' ),
			'storage_unwritable'   => __( 'The folder for uploaded CVs cannot be created or written, so applications with a CV are failing. Check its permissions and, if set, the VAKANSSI_STORAGE_DIR constant.', 'vakanssi' ),
			'form_error'           => __( 'The request arrived but the form rejected it. Please report this.', 'vakanssi' ),
			'theme_conflict'       => __( 'The page loaded, but not the way it should. See the details below.', 'vakanssi' ),
			'unexpected'           => __( 'Unexpected response; see details.', 'vakanssi' ),
		);
		$any_warning = false;
		echo '<ul class="vakanssi-check-list">';
		foreach ( $labels as $key => $label ) {
			$row    = isset( $results[ $key ] ) ? $results[ $key ] : array(
				'status' => 'unexpected',
				'detail' => '',
			);
			$status = isset( $row['status'] ) ? $row['status'] : 'unexpected';
			// `pass_no_challenge` is still a pass: the form is reachable, and the
			// caveat it carries is answered by the challenge row below it, which
			// raises its own warning when that half is unverified.
			$good = in_array( $status, array( 'pass', 'skipped', 'pass_no_challenge' ), true );
			if ( ! $good ) {
				$any_warning = true;
			}
			printf(
				'<li class="vakanssi-check-row %s">%s<span class="vakanssi-check-row__body"><strong>%s</strong><span>%s</span>%s</span></li>',
				$good ? 'is-ok' : 'is-warn',
				wp_kses( SettingsUi::icon( $good ? 'check' : 'info' ), Svg::icons() ),
				esc_html( $label ),
				esc_html( isset( $explain[ $status ] ) ? $explain[ $status ] : $status ),
				empty( $row['detail'] ) ? '' : '<code>' . esc_html( $row['detail'] ) . '</code>'
			);
		}
		echo '</ul>';
		// Only when there is something to fix. This link was printed on every
		// run, so a site where all four rows said "Working." was still told it
		// had issues. The per-row verdict was already computed above; nothing
		// carried it down here. It is wrong only when everything PASSES, which
		// is why every earlier pass that deliberately broke a check to exercise
		// the failure path saw it behave correctly.
		if ( $any_warning ) {
			echo '<p><a href="' . esc_url( vakanssi_docs_url( 'security/server-compatibility' ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'How to fix these issues', 'vakanssi' ) . '</a></p>';
		}
	}

	/**
	 * Render the Getting-started card for the Settings ▸ Status tab: the checklist
	 * in a SettingsUi card, a progress badge in the header, and the sample-cleanup
	 * control while sample content is still installed.
	 *
	 * @param array{items: array<int, array<string, mixed>>, all_done: bool, real_job: bool} $gs Checklist data.
	 * @return void
	 */
	private function render_getting_started_card( array $gs ) {
		$total = count( $gs['items'] );
		$done  = 0;
		foreach ( $gs['items'] as $item ) {
			if ( $item['done'] ) {
				++$done;
			}
		}

		// Every listed step, not all_done: a step that does not hold the Hiring
		// HQ panel open (see storage_step_blocks()) is still not done.
		$badge = $done === $total
			? array(
				'type' => 'badge',
				'tone' => 'ok',
				'icon' => 'check',
				'text' => __( 'All set', 'vakanssi' ),
			)
			: array(
				'type' => 'badge',
				'tone' => 'neutral',
				'text' => sprintf(
					/* translators: 1: number of completed setup steps, 2: total number of steps. */
					__( '%1$d of %2$d done', 'vakanssi' ),
					(int) $done,
					(int) $total
				),
			);

		SettingsUi::card_open(
			'clipboard',
			__( 'Getting started', 'vakanssi' ),
			__( 'Finish setting up Vakanssi. Reflects your live progress.', 'vakanssi' ),
			'is-status',
			array(
				$badge,
				// The wizard's menu item disappears once setup is complete; this
				// card is the permanent way back in, so it says so plainly even
				// when the badge reads "All set".
				array(
					'type'  => 'button',
					'small' => true,
					'href'  => admin_url( 'admin.php?page=' . OnboardingWizard::SLUG ),
					'text'  => __( 'Run setup again', 'vakanssi' ),
				),
			),
			'getting-started',
			'getting-started/setup-wizard'
		);
		$this->render_getting_started_body( $gs );
		SettingsUi::card_close();
	}

	/**
	 * Part of the removal result notice: the sample jobs the removal kept
	 * because real people applied to them, each linked to its editor. Data is
	 * sacred, and "removed" alone would hide that one survived and where it is.
	 *
	 * @return void
	 */
	private function render_kept_sample_jobs() {
		$jobs = SampleContent::take_kept_jobs();
		if ( array() === $jobs ) {
			return;
		}

		$links = array();
		foreach ( $jobs as $job ) {
			$title   = PlainText::from_html( get_the_title( $job ) );
			$url     = current_user_can( 'edit_post', $job->ID ) ? (string) get_edit_post_link( $job->ID, 'raw' ) : '';
			$links[] = '' !== $url
				? '<a href="' . esc_url( $url ) . '">' . esc_html( $title ) . '</a>'
				: esc_html( $title );
		}

		echo '<p>';
		echo wp_kses(
			sprintf(
				/* translators: %s: comma-separated list of job titles (links). */
				_n(
					'A sample job was kept as a draft because a real person applied to it, so their application still has its job: %s. It is no longer marked as sample.',
					'Some sample jobs were kept as drafts because real people applied to them, so their applications still have their jobs: %s. They are no longer marked as sample.',
					count( $links ),
					'vakanssi'
				),
				implode( ', ', $links )
			),
			array( 'a' => array( 'href' => array() ) )
		);
		echo '</p>';
	}

	/**
	 * The emails that failed in the last 7 days, newest first.
	 *
	 * Site Health counts failures over the same window; this says which ones,
	 * so an owner can fix delivery and resend each from its application. A
	 * row where a later email with the same subject reached the same address
	 * says so ({@see EmailRepository::recent_failures()}), so nobody resends
	 * blind. Rendered only when something failed.
	 *
	 * @return void
	 */
	private function render_failed_emails_card() {
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			return;
		}

		$limit  = 20;
		$since  = gmdate( 'Y-m-d H:i:s', time() - WEEK_IN_SECONDS );
		$emails = new \Vakanssi\Database\Repositories\EmailRepository();
		$rows   = $emails->recent_failures( $since, $limit );
		if ( array() === $rows ) {
			return;
		}

		$total    = count( $rows ) < $limit ? count( $rows ) : $emails->count_recent_failures( $since );
		$modules  = $this->container->has( 'modules' ) ? $this->container->get( 'modules' ) : null;
		$can_open = $modules && $modules->is_active( 'pipeline' );

		SettingsUi::card_open(
			'mail',
			__( 'Failed emails', 'vakanssi' ),
			__( 'Emails from the last 7 days that did not go out. Fix delivery first, then open each application and send what is missing again: templated emails have Resend in the Activity tab, interview invites in the Interviews tab, and anything else you send again yourself.', 'vakanssi' ),
			'is-danger',
			'',
			'failed-emails',
			'help/emails-not-arriving'
		);

		if ( $total > count( $rows ) ) {
			echo '<p>' . esc_html(
				sprintf(
					/* translators: 1: number of emails listed, 2: number from the last 7 days that did not go out. */
					__( 'Showing the %1$d most recent of %2$d.', 'vakanssi' ),
					count( $rows ),
					$total
				)
			) . '</p>';
		}

		echo '<div class="vakanssi-failed-emails-wrap"><table class="widefat striped vakanssi-failed-emails"><thead><tr>';
		echo '<th scope="col">' . esc_html__( 'When', 'vakanssi' ) . '</th>';
		echo '<th scope="col">' . esc_html_x( 'To', 'failed emails table: recipient column', 'vakanssi' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Subject', 'vakanssi' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'What happened', 'vakanssi' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Application', 'vakanssi' ) . '</th>';
		echo '</tr></thead><tbody>';

		foreach ( $rows as $row ) {
			$error  = (string) $row['error'];
			$cut    = 'sending' === (string) $row['status'] || \Vakanssi\Database\Repositories\EmailRepository::ERROR_ABANDONED === $error;
			$reason = $cut
				? __( 'Cut short: the request ended before the send finished, so it may have arrived.', 'vakanssi' )
				: __( 'Refused by the mail transport.', 'vakanssi' );
			$name   = trim( (string) $row['first_name'] . ' ' . (string) $row['last_name'] );

			echo '<tr>';
			echo '<td>' . esc_html( vakanssi_site_date( (string) $row['created_at'], vakanssi_datetime_format() ) ) . '</td>';
			echo '<td>' . esc_html( (string) $row['recipient'] ) . '</td>';
			echo '<td>' . esc_html( (string) $row['subject'] ) . '</td>';
			echo '<td>' . esc_html( $reason );
			if ( ! empty( $row['sent_later'] ) ) {
				// A fact, not a verdict: the log keeps no body, so it cannot say
				// whether the later email was this one again.
				echo '<br /><span class="description">' . esc_html__( 'A later email with the same subject went out to this address. Check before resending.', 'vakanssi' ) . '</span>';
			}
			if ( '' !== $error && ! $cut ) {
				// Cut as plain text, not with wp_html_excerpt(): that strips
				// tags, and a transport error names addresses in angle brackets
				// ("<jane@example.com>: Recipient address rejected").
				$shown = mb_strlen( $error ) > 160 ? mb_substr( $error, 0, 159 ) . '…' : $error;
				echo '<br /><span class="description">' . esc_html( $shown ) . '</span>';
			}
			echo '</td><td>';
			if ( (int) $row['application_exists'] && $can_open ) {
				$url = add_query_arg(
					array(
						'page' => InboxPage::SLUG,
						'view' => 'board',
						'open' => (int) $row['application_id'],
					),
					admin_url( 'admin.php' )
				);
				echo '<a href="' . esc_url( $url ) . '">' . esc_html( '' !== $name ? $name : __( 'Open application', 'vakanssi' ) ) . '</a>';
			} elseif ( (int) $row['application_exists'] ) {
				echo esc_html( '' !== $name ? $name : __( 'A candidate', 'vakanssi' ) );
			} elseif ( (int) $row['application_id'] > 0 ) {
				echo esc_html_x( 'Deleted', 'failed emails table: the application no longer exists', 'vakanssi' );
			} else {
				echo esc_html_x( 'None', 'failed emails table: the email belongs to no application', 'vakanssi' );
			}
			echo '</td></tr>';
		}

		echo '</tbody></table></div>';
		SettingsUi::card_close();
	}

	/**
	 * Render the "Sample content" card: a one-click cleanup of the example jobs
	 * and candidates the setup wizard installs, so an operator can go live on a
	 * clean slate. Only shown while sample content still exists (and only to
	 * users who can manage settings). Real hiring data is never touched: a
	 * sample job someone really applied to is kept as a draft.
	 *
	 * @return void
	 */
	private function render_remove_sample_card() {
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) || ! ( new SampleContent() )->exists() ) {
			return;
		}
		SettingsUi::card_open(
			'trash',
			__( 'Sample content', 'vakanssi' ),
			__( 'Example jobs and candidates from the setup wizard. Visitors never see them. Removing them keeps anything real people sent.', 'vakanssi' ),
			'',
			'',
			'sample-content',
			'getting-started/setup-wizard#what-the-wizard-writes'
		);
		$hidden = SampleContent::jobs_hidden_on_upgrade();
		if ( array() !== $hidden ) {
			$titles = array();
			foreach ( $hidden as $job ) {
				$titles[] = PlainText::from_html( get_the_title( $job ) );
			}
			echo '<p>' . esc_html(
				sprintf(
					/* translators: %s: comma-separated list of job titles. */
					__( 'Updating Vakanssi hid these sample jobs, which were published or scheduled before: %s. If one of them is a role you meant to keep live, publish it from Jobs and it becomes a real job.', 'vakanssi' ),
					wp_sprintf_l( '%l', $titles )
				)
			) . '</p>';
		}
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="return window.confirm( <?php echo esc_js( wp_json_encode( __( 'Remove the sample jobs, candidates and applications? Anything real people sent is kept: a sample job someone applied to becomes a draft.', 'vakanssi' ) ) ); ?> );">
			<input type="hidden" name="action" value="<?php echo esc_attr( SampleContent::ACTION ); ?>" />
			<?php wp_nonce_field( SampleContent::ACTION ); ?>
			<?php submit_button( __( 'Remove sample content', 'vakanssi' ), 'secondary', 'submit', false ); ?>
		</form>
		<?php
		SettingsUi::card_close();
	}

	/**
	 * Render the System status section. Admin-only via the `status` tab's
	 * registered capability; see SettingsRegistry::tabs().
	 *
	 * @return void
	 */
	private function render_system_status() {
		$migrator = $this->container->get( 'migrator' );
		$storage  = $this->container->get( 'storage' );

		$tables_ok = $migrator->all_tables_exist();

		// Tables can exist while the UNIQUE indexes that close a duplicate-row
		// race under concurrent writes silently failed to be added (DB
		// permissions, storage limits, …). Migrator::unique_indexes_exist()
		// already gates version persistence and is consulted by SupportReport,
		// so this screen must fail the same way instead of reading "All systems
		// OK" from table existence alone.
		$missing_indexes = $migrator->missing_unique_indexes();
		$indexes_ok      = array() === $missing_indexes;

		// Storage is fine when it sits outside the web root OR the HTTP check
		// positively confirmed the directory is blocked. The outside-web-root
		// half is not optional: it is the DEFAULT layout, and the HTTP check
		// deliberately records "unverified" rather than "protected" when there
		// is no public URL to fetch. Reading is_http_verified() alone here would
		// put a warning on every healthy install.
		$storage_valid = $storage->has_valid_location();
		$storage_ok    = $storage_valid && ( $storage->is_outside_web_root() || $storage->is_http_verified() );
		// A path that is not usable is a known failure, not an unmeasured one.
		$storage_known = $storage_ok || ! $storage_valid || $storage->is_http_exposed();
		$conflicts     = PermalinkBase::conflicts();
		$links_ok      = ( array() === $conflicts );
		// CVs left in a previous storage folder (the location changed). Still
		// found there, but the site owner should move them.
		$previous_notes = $storage_valid ? $storage->previous_location_notes() : array();
		// Data left by deleted sites (super admins on multisite only).
		$deleted_sites = ( new DeletedSites() )->status_for_current_user();
		$all_ok        = $tables_ok && $indexes_ok && $storage_ok && $links_ok && array() === $previous_notes && ( null === $deleted_sites || ( ! $deleted_sites['error'] && 0 === $deleted_sites['count'] ) );

		$installed_schema = vakanssi_option( \Vakanssi\Database\Migrator::OPTION, '' );

		if ( ! $storage_valid ) {
			$storage_desc = $storage->invalid_location_message();
		} elseif ( $storage->is_outside_web_root() ) {
			$storage_desc = __( 'Candidate files are stored outside the web root (not directly reachable).', 'vakanssi' );
		} elseif ( $storage_ok ) {
			$storage_desc = __( 'Direct HTTP access is confirmed blocked.', 'vakanssi' );
		} elseif ( $storage->is_http_exposed() ) {
			// Before launch nothing is stored to reach, and the storage notice
			// above says so; this line must not contradict it.
			$storage_desc = StorageNotice::is_live( StorageNotice::state( $storage ) )
				? __( 'Candidate files are reachable over the web. Add the server rule below, then check again.', 'vakanssi' )
				: __( 'The storage folder answers direct web requests. Add the server rule below, then check again.', 'vakanssi' );
		} else {
			$storage_desc = __( 'Vakanssi could not confirm whether candidate files are reachable: the site could not request its own URLs, or the folder answered "not found" rather than "forbidden". Add the server rule shown on the plugin\'s screens, then run the check again.', 'vakanssi' );
		}

		$links_desc = '';
		if ( ! $links_ok ) {
			$links_desc = sprintf(
				/* translators: 1: what uses the base, e.g. the page “Jobs”, 2: URL base. */
				__( 'The /%2$s/ URL base is already used by %1$s, so job links 404. Fix it under Settings → Jobs & Careers → Job URLs.', 'vakanssi' ),
				\Vakanssi\Modules\Jobs\PermalinkConflicts::describe( $conflicts ),
				PermalinkBase::base()
			);
		}

		$indexes_desc = '';
		if ( ! $indexes_ok ) {
			$indexes_desc = sprintf(
				/* translators: %s: comma-separated list of missing database index names. */
				__( 'Missing UNIQUE index(es): %s. Duplicate rows are possible under concurrent writes until this is fixed. Vakanssi retries the migration automatically on the next page load; if this persists, check your database user’s ALTER privileges.', 'vakanssi' ),
				implode( ', ', $missing_indexes )
			);
		}

		$badge = $all_ok
			? array(
				'type' => 'badge',
				'tone' => 'ok',
				'icon' => 'check',
				'text' => __( 'All systems OK', 'vakanssi' ),
			)
			: array(
				'type' => 'badge',
				'tone' => 'warn',
				'icon' => 'info',
				'text' => __( 'Needs attention', 'vakanssi' ),
			);

		SettingsUi::card_open(
			'gear',
			__( 'System status', 'vakanssi' ),
			__( 'Install health: database, protected storage, and job links.', 'vakanssi' ),
			'is-status',
			array( $badge ),
			'system-status',
			'security/server-compatibility'
		);
		?>
		<div class="vakanssi-stat-grid">
			<?php
			$this->stat_tile( __( 'Database tables', 'vakanssi' ), $this->status_pill( $tables_ok ) );
			$this->stat_tile( __( 'Unique indexes', 'vakanssi' ), $this->status_pill( $indexes_ok ) );
			$this->stat_tile( __( 'Protected storage', 'vakanssi' ), $this->status_pill( $storage_ok, $storage_known ) );
			$this->stat_tile( __( 'Job links', 'vakanssi' ), $this->status_pill( $links_ok ) );
			$this->stat_tile( __( 'Version', 'vakanssi' ), '<code>' . esc_html( VAKANSSI_VERSION ) . '</code>' );
			$this->stat_tile(
				__( 'Schema', 'vakanssi' ),
				'<code>' . esc_html(
					sprintf(
						// Mirrors SupportReport's "code X / db Y" idiom for the same
						// comparison, so the two surfaces read consistently.
						/* translators: 1: schema version the code expects, 2: schema version stored in the database. */
						__( 'code %1$s / db %2$s', 'vakanssi' ),
						\Vakanssi\Database\Schema::VERSION,
						'' === $installed_schema ? __( 'none', 'vakanssi' ) : (string) $installed_schema
					)
				) . '</code>'
			);
			?>
		</div>
		<?php
		// Actionable notes only when something needs attention, so the tiles stay
		// uniform when the install is healthy.
		if ( ! $indexes_ok ) {
			$this->status_note( $indexes_desc );
		}
		if ( ! $storage_ok ) {
			$this->status_note( $storage_desc );
			// The result is cached (a day on success, 15 minutes otherwise) and
			// nothing else in the admin refreshes it, so without this a site
			// owner who has just added the server rule has no way to ask again.
			// Not while the location itself is invalid: the web check is not
			// run for it, so the button would change nothing. The fix there is
			// the constant, and the page shows the same message after a reload.
			// The same actions as the storage notice, which the Getting-started
			// item and the setup wizard link here.
			if ( $storage_valid ) {
				StorageNotice::render_actions( $storage, false, true );
			}
		}
		foreach ( $previous_notes as $previous_note ) {
			$this->status_note( $previous_note );
		}
		// CV files an imported plugin still keeps in its own uploads folder.
		if ( vakanssi_module_active( 'import' ) ) {
			foreach ( ( new \Vakanssi\Modules\Import\LegacyFiles() )->pending() as $legacy ) {
				$this->status_note( \Vakanssi\Modules\Import\LegacyFiles::pending_message( $legacy ) );
			}
		}
		DeletedSites::render_status_row( $deleted_sites );
		if ( ! $links_ok && '' !== $links_desc ) {
			$this->status_note( $links_desc );
		}

		// The compatibility test lives inside System status: it answers the same
		// question the tiles do — "is this install actually working end to end?" —
		// by driving the real candidate-facing flow.
		$probe_copy = __( 'Sends one synthetic application through your real form (nothing is stored) and checks the REST API for firewalls, caching, or server rules that block candidates.', 'vakanssi' );
		?>
		<div class="vakanssi-status-subsection" id="card-compatibility-test">
			<h3 class="vakanssi-status-subhead"><?php esc_html_e( 'Compatibility test', 'vakanssi' ); ?></h3>
			<p class="hp-set-text"><?php echo esc_html( $probe_copy ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="vakanssi_compat_test" />
				<?php wp_nonce_field( 'vakanssi_compat_test' ); ?>
				<?php submit_button( __( 'Run compatibility test', 'vakanssi' ), 'secondary', 'submit', false ); ?>
			</form>
			<?php $this->render_compat_results(); ?>
		</div>
		<?php
		SettingsUi::card_close();
	}

	/**
	 * Echo one System-status tile: an uppercase label above a value (a status
	 * pill or a mono chip).
	 *
	 * @param string $label      Tile label.
	 * @param string $value_html Value markup (a pill or a <code> chip); every
	 *                            caller escapes its own dynamic piece before
	 *                            composing this string.
	 * @return void
	 */
	private function stat_tile( $label, $value_html ) {
		printf(
			'<div class="vakanssi-stat"><span class="vakanssi-stat__label">%s</span><span class="vakanssi-stat__value">%s</span></div>',
			esc_html( $label ),
			wp_kses( $value_html, Svg::rich() )
		);
	}

	/**
	 * Build an OK / Needs-attention pill reusing the shared settings badge style.
	 *
	 * A check that could not be run reads "Not confirmed", not "Needs
	 * attention": telling someone their storage is broken when we simply could
	 * not measure it is its own kind of wrong answer, and it trains people to
	 * ignore the tile.
	 *
	 * @param bool $ok    Whether the check passed.
	 * @param bool $known Whether the check produced an answer at all. Defaults
	 *                    to true, so binary checks call this unchanged.
	 * @return string HTML.
	 */
	private function status_pill( $ok, $known = true ) {
		if ( $ok ) {
			return '<span class="hp-set-badge is-ok">' . SettingsUi::icon( 'check' ) . esc_html__( 'OK', 'vakanssi' ) . '</span>';
		}
		if ( ! $known ) {
			return '<span class="hp-set-badge is-warn">' . SettingsUi::icon( 'info' ) . esc_html__( 'Not confirmed', 'vakanssi' ) . '</span>';
		}
		return '<span class="hp-set-badge is-warn">' . SettingsUi::icon( 'info' ) . esc_html__( 'Needs attention', 'vakanssi' ) . '</span>';
	}

	/**
	 * Echo an amber note under the status grid explaining a problem.
	 *
	 * @param string $text Plain-text explanation.
	 * @return void
	 */
	private function status_note( $text ) {
		printf(
			'<p class="vakanssi-status-note">%s<span>%s</span></p>',
			wp_kses( SettingsUi::icon( 'info' ), Svg::icons() ),
			esc_html( $text )
		);
	}

	/**
	 * Render the Modules page.
	 *
	 * @return void
	 */
	public function render_modules() {
		$this->guard();

		$registry = $this->container->get( 'modules' );

		echo '<p class="hp-set-intro">' . esc_html__( 'Turn Vakanssi features on or off.', 'vakanssi' ) . '</p>';

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only success flag.
		if ( isset( $_GET['updated'] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Module updated.', 'vakanssi' ) . '</p></div>';
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only error flag.
		if ( isset( $_GET['error'] ) && 'not_togglable' === sanitize_key( wp_unslash( $_GET['error'] ) ) ) {
			echo '<div class="notice notice-error is-dismissible"><p>' . esc_html__( 'That feature cannot be switched off, so nothing changed.', 'vakanssi' ) . '</p></div>';
		}

		$diagnostics = $registry->diagnostics();
		if ( ! empty( $diagnostics ) ) {
			echo '<div class="notice notice-warning"><p><strong>' . esc_html__( 'Module configuration issues:', 'vakanssi' ) . '</strong></p><ul style="list-style:disc;margin-inline-start:2em">';
			foreach ( $diagnostics as $diagnostic ) {
				echo '<li>' . esc_html( $diagnostic ) . '</li>';
			}
			echo '</ul></div>';
		}

		$this->render_module_section( '', $registry->all(), $registry );
	}

	/**
	 * Render one grouped section (heading + table), or nothing when empty.
	 *
	 * @param string                                                $title    Section heading ('' = no heading).
	 * @param array<string, \Vakanssi\Core\Modules\ModuleInterface> $modules Modules in this group.
	 * @param \Vakanssi\Core\Modules\ModuleRegistry                 $registry Module registry.
	 * @return void
	 */
	private function render_module_section( $title, array $modules, $registry ) {
		if ( empty( $modules ) ) {
			return;
		}
		if ( '' !== (string) $title ) {
			echo '<div class="hp-set-grouplabel">' . esc_html( $title ) . '</div>';
		}
		echo '<div class="hp-set-mods">';
		foreach ( $modules as $id => $module ) {
			$this->render_module_row( $id, $module, $registry->state( $id ) );
		}
		echo '</div>';
	}

	/**
	 * The one line on a feature card that explains the dependency graph.
	 *
	 * Two states, and each used to be invisible:
	 *
	 * BLOCKED. The switch renders from `is_configured_enabled()` (the stored
	 * preference) while the badge renders from `is_active()` (the effective
	 * state), so a module held down by an inactive dependency showed a switch
	 * that reads ON above a badge that reads "Off", with the reason available
	 * only by hovering a `title` attribute. Both halves are right and the card
	 * contradicts itself. Keeping the preference honest is deliberate, which is
	 * why ModuleState tracks the dimensions separately, so the fix is to say
	 * out loud what is holding it down rather than to fake the switch.
	 *
	 * LOAD-BEARING. Nothing warned that switching a feature off takes others
	 * with it. Applications is on by default, and turning it off disables
	 * Notes, Interviews and Import with it. An
	 * operator deserves to know that before the click, not after.
	 *
	 * @param string                                 $id     Module id.
	 * @param \Vakanssi\Core\Modules\ModuleInterface $module Module.
	 * @param \Vakanssi\Core\Modules\ModuleState     $state  Resolved state.
	 * @return void
	 */
	private function render_module_dependency_note( $id, $module, $state ) {
		$registry = $this->container->has( 'modules' ) ? $this->container->get( 'modules' ) : null;
		if ( ! $registry || ! method_exists( $registry, 'blocking_dependencies' ) ) {
			return;
		}

		$labels = static function ( array $ids ) use ( $registry ) {
			$out = array();
			foreach ( $ids as $dep_id ) {
				$dep   = $registry->get( $dep_id );
				$out[] = null === $dep ? $dep_id : $dep->label();
			}
			return $out;
		};

		// Blocked: switched on, but a dependency is not running.
		$blocked = $state->is_configured_enabled() && ! $state->dependencies_met();
		if ( $blocked ) {
			$blocking = $labels( $registry->blocking_dependencies( $id ) );
			if ( array() !== $blocking ) {
				printf(
					'<p class="hp-set-mod__dep is-blocked">%s</p>',
					esc_html(
						sprintf(
							/* translators: %s: comma-separated feature names, e.g. "Notes". */
							__( 'Waiting on %s. Turn that back on to use this.', 'vakanssi' ),
							implode( ', ', $blocking )
						)
					)
				);
			}
			return;
		}

		// Load-bearing: this one is running and others are riding on it. Name
		// only the dependents that are actually active, so the warning
		// describes what would really change, and cap the list: Applications
		// carries twelve and a full list would be noise, not information.
		if ( ! $state->is_active() || ! $module->is_togglable() ) {
			return;
		}

		$riders = array();
		foreach ( $registry->dependents( $id ) as $dependent_id ) {
			if ( $registry->is_active( $dependent_id ) ) {
				$riders[] = $dependent_id;
			}
		}
		if ( array() === $riders ) {
			return;
		}

		$names     = $labels( array_slice( $riders, 0, 3 ) );
		$remaining = count( $riders ) - count( $names );
		$list      = implode( ', ', $names );
		if ( $remaining > 0 ) {
			$list = sprintf(
				/* translators: 1: comma-separated feature names, 2: how many further features. */
				_n( '%1$s and %2$d other feature', '%1$s and %2$d other features', $remaining, 'vakanssi' ),
				$list,
				$remaining
			);
		}

		printf(
			'<p class="hp-set-mod__dep">%s</p>',
			esc_html(
				sprintf(
					/* translators: %s: comma-separated feature names. */
					__( 'Switching this off also switches off %s.', 'vakanssi' ),
					$list
				)
			)
		);
	}

	/**
	 * Render a single module row.
	 *
	 * @param string                                 $id     Module id.
	 * @param \Vakanssi\Core\Modules\ModuleInterface $module Module.
	 * @param \Vakanssi\Core\Modules\ModuleState     $state  Resolved state.
	 * @return void
	 */
	private function render_module_row( $id, $module, $state ) {
		$icons = array(
			'core'          => 'gear',
			'jobs'          => 'briefcase',
			'intake'        => 'inbox',
			'pipeline'      => 'file',
			'email'         => 'mail',
			'privacy'       => 'shield',
			'import'        => 'inbox',
			'interviews'    => 'calendar',
		);
		$icon = isset( $icons[ $id ] ) ? $icons[ $id ] : 'grid';

		echo '<div class="hp-set-mod">';

		echo '<div class="hp-set-mod__top">';
		echo '<span class="hp-set-mod__icon">' . wp_kses( SettingsUi::icon( $icon ), Svg::icons() ) . '</span>';
		echo '<span class="hp-set-mod__head">';
		echo '<span class="hp-set-mod__name">' . esc_html( $module->label() ) . '</span>';
		echo '</span></div>';

		echo '<p class="hp-set-mod__desc">' . esc_html( $module->description() ) . '</p>';

		$this->render_module_dependency_note( $id, $module, $state );

		echo '<div class="hp-set-mod__foot">';

		// Status badge.
		if ( $state->is_active() ) {
			echo '<span class="hp-set-badge is-ok">' . wp_kses( SettingsUi::icon( 'check' ), Svg::icons() ) . esc_html__( 'Active', 'vakanssi' ) . '</span>';
		} else {
			echo '<span class="hp-set-badge is-free" title="' . esc_attr( $state->label() ) . '">' . esc_html__( 'Off', 'vakanssi' ) . '</span>';
		}

		// Action.
		if ( ! $module->is_togglable() ) {
			echo '<span class="description">' . esc_html__( 'Always on', 'vakanssi' ) . '</span>';
		} else {
			$on    = $state->is_configured_enabled();
			$label = $on ? __( 'Disable', 'vakanssi' ) : __( 'Enable', 'vakanssi' );
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin:0">';
			echo '<input type="hidden" name="action" value="vakanssi_toggle_module" />';
			echo '<input type="hidden" name="module" value="' . esc_attr( $id ) . '" />';
			echo '<input type="hidden" name="enabled" value="' . ( $on ? '0' : '1' ) . '" />';
			wp_nonce_field( 'vakanssi_toggle_module_' . $id );
			printf(
				'<button type="submit" class="hp-set-switch-btn %1$s" role="switch" aria-checked="%2$s" aria-label="%3$s"><span class="hp-set-switch-btn__track"></span></button>',
				$on ? 'is-on' : '',
				$on ? 'true' : 'false',
				esc_attr( $label . ' ' . $module->label() )
			);
			echo '</form>';
		}

		echo '</div></div>';
	}

	/**
	 * Open a `vakanssi_settings` tab form: form tag, Settings API fields, the
	 * hidden `_scope` marker, and the card grid.
	 *
	 * The marker names the tab this form edits; {@see sanitize_settings()}
	 * preserves every stored `vakanssi_settings` key outside that scope, so
	 * each tab's form only ever writes its own fields. Close with
	 * {@see settings_form_close()}.
	 *
	 * Public because module tabs hosting `vakanssi_settings` fields alongside
	 * their own option render through this same wrapper (the Application form
	 * tab — {@see \Vakanssi\Modules\Intake\Spam\AntispamSettingsPage}).
	 *
	 * @param string $scope Scope id — a SETTINGS_SCOPES key.
	 * @return void
	 */
	public function settings_form_open( $scope, $with_grid = true ) {
		echo '<form method="post" action="options.php">';
		settings_fields( self::SETTINGS_GROUP );
		printf(
			'<input type="hidden" name="%s[_scope]" value="%s" />',
			esc_attr( self::SETTINGS_OPTION ),
			esc_attr( $scope )
		);
		if ( $with_grid ) {
			SettingsUi::grid_open();
		}
	}

	/**
	 * Close a tab form opened by {@see settings_form_open()}: grid, savebar,
	 * form tag.
	 *
	 * @return void
	 */
	public function settings_form_close( $with_grid = true ) {
		if ( $with_grid ) {
			SettingsUi::grid_close();
		}
		SettingsUi::savebar();
		echo '</form>';
	}

	/**
	 * General tab: company identity, data & privacy, and retention.
	 *
	 * @return void
	 */
	public function render_general_tab() {
		echo '<p class="hp-set-intro">' . esc_html__( 'How your organization presents itself, and what happens to candidate data.', 'vakanssi' ) . '</p>';
		$this->settings_form_open( 'general' );

		SettingsUi::card_open( 'building', __( 'Company', 'vakanssi' ), __( 'How your organization appears to candidates and search engines.', 'vakanssi' ), '', '', 'company', 'admin/settings#general' );
		SettingsUi::row( __( 'Company name', 'vakanssi' ), array( $this, 'render_company_name_field' ), '', 'vakanssi-company-name' );
		SettingsUi::row( __( 'Company logo', 'vakanssi' ), array( $this, 'render_company_logo_field' ), 'is-stack' );
		SettingsUi::row( __( 'Brand color', 'vakanssi' ), array( $this, 'render_brand_color_field' ), '', 'vakanssi-brand-color' );
		SettingsUi::card_close();

		SettingsUi::card_open( 'clock', __( 'Data retention', 'vakanssi' ), __( 'How long candidate data is kept before it is anonymized. Changes apply to applications submitted afterwards.', 'vakanssi' ), '', '', 'retention', 'guide/privacy#the-automatic-retention-purge' );
		SettingsUi::row( __( 'With consent to keep data', 'vakanssi' ), array( $this, 'render_retention_consent_field' ), '', 'vakanssi-retention-months-consent' );
		SettingsUi::row( __( 'Without consent', 'vakanssi' ), array( $this, 'render_retention_no_consent_field' ), '', 'vakanssi-retention-months-no-consent' );
		SettingsUi::row( __( 'Show on the apply form', 'vakanssi' ), array( $this, 'render_retention_note_on_form_field' ), 'is-toggle' );
		SettingsUi::card_close();

		SettingsUi::card_open( 'shield', __( 'Data & privacy', 'vakanssi' ), __( 'What happens to candidate data when the plugin is removed.', 'vakanssi' ), 'is-danger is-wide', '', 'privacy', 'guide/privacy#deleting-everything-on-uninstall' );
		SettingsUi::row( __( 'Delete all data on uninstall', 'vakanssi' ), array( $this, 'render_purge_field' ), 'is-toggle is-danger' );
		SettingsUi::card_close();

		$this->settings_form_close();
	}

	/**
	 * Jobs & Careers tab: everything about the public job pages — SEO,
	 * page content, expiry behavior, URLs, and styling.
	 *
	 * @return void
	 */
	public function render_jobs_tab() {
		echo '<p class="hp-set-intro">' . esc_html__( 'Your public job pages: what they show, their URLs, structured data, and styling.', 'vakanssi' ) . '</p>';
		$this->settings_form_open( 'jobs', false );

		echo '<div class="vakanssi-card-stack">';

		// Top section: the tall "Job page" card in the left column, with the two
		// short cards (Expired jobs, Job search & SEO) stacked in the right column
		// beside it — filling the space that would otherwise sit empty next to it.
		echo '<div class="vakanssi-card-cols">';

		echo '<div class="vakanssi-card-cols__col">';
		SettingsUi::card_open( 'doc', __( 'Job page', 'vakanssi' ), __( 'What shows on a single job’s page.', 'vakanssi' ), '', '', 'job-page', 'guide/page-builders' );
		SettingsUi::row( __( 'Page layout', 'vakanssi' ), array( $this, 'render_single_template_field' ), 'is-stack', 'vakanssi-single-template' );
		SettingsUi::row( __( 'Hide published date', 'vakanssi' ), array( $this, 'render_single_hide_date_field' ), 'is-toggle' );
		SettingsUi::row( __( 'Hide author', 'vakanssi' ), array( $this, 'render_single_hide_author_field' ), 'is-toggle' );
		SettingsUi::row( __( 'Job details', 'vakanssi' ), array( $this, 'render_detail_fields_field' ), 'is-stack' );
		SettingsUi::row( __( 'Hide details block', 'vakanssi' ), array( $this, 'render_hide_job_details_field' ), 'is-toggle' );
		SettingsUi::row( __( 'Hide other open roles', 'vakanssi' ), array( $this, 'render_hide_related_field' ), 'is-toggle' );
		SettingsUi::row( __( 'Hide apply button at the top', 'vakanssi' ), array( $this, 'render_hide_apply_jump_field' ), 'is-toggle' );
		SettingsUi::card_close();
		echo '</div>';

		echo '<div class="vakanssi-card-cols__col">';
		SettingsUi::card_open( 'clock', __( 'Expired jobs', 'vakanssi' ), __( 'How a job page behaves once its closing date has passed.', 'vakanssi' ), '', '', 'expired-jobs', 'admin/settings#jobs--careers' );
		SettingsUi::row( __( 'Expired job page', 'vakanssi' ), array( $this, 'render_expired_hide_description_field' ), 'is-toggle' );
		SettingsUi::row( __( 'Closing date', 'vakanssi' ), array( $this, 'render_expired_hide_closing_date_field' ), 'is-toggle' );
		SettingsUi::card_close();

		SettingsUi::card_open( 'columns', __( 'Careers listing', 'vakanssi' ), __( 'What each role shows in the list of open positions.', 'vakanssi' ), '', '', 'careers-listing', 'guide/careers-page#where-your-jobs-appear' );
		SettingsUi::row( __( 'Apply button', 'vakanssi' ), array( $this, 'render_careers_apply_button_field' ), 'is-toggle' );
		SettingsUi::card_close();

		SettingsUi::card_open( 'search', __( 'Job search & SEO', 'vakanssi' ), __( 'Google-for-Jobs structured data and how it coexists with SEO plugins.', 'vakanssi' ), '', '', 'seo', 'seo/google-for-jobs#deciding-who-publishes-the-markup' );
		SettingsUi::row( __( 'JobPosting structured data', 'vakanssi' ), array( $this, 'render_schema_owner_field' ), 'is-stack', 'vakanssi-schema-owner' );
		SettingsUi::card_close();
		echo '</div>';

		echo '</div>';

		// Full-width cards below the two-column section.
		SettingsUi::card_open( 'link', __( 'Job URLs', 'vakanssi' ), __( 'The URL base your job pages and archive live under. Must be unique on this site.', 'vakanssi' ), '', '', 'job-urls', 'guide/careers-page#where-your-jobs-appear' );
		SettingsUi::row( __( 'Job URL base', 'vakanssi' ), array( $this, 'render_permalink_base_field' ), 'is-stack', 'vakanssi-permalink-base' );
		SettingsUi::row( __( 'Archive page', 'vakanssi' ), array( $this, 'render_disable_archive_field' ), 'is-toggle' );
		SettingsUi::row( __( 'Careers page', 'vakanssi' ), array( $this, 'render_careers_page_field' ), 'is-stack', 'vakanssi_careers_page_id' );
		SettingsUi::card_close();

		SettingsUi::card_open( 'palette', __( 'Appearance', 'vakanssi' ), __( 'Front-end styling for the careers, job, and apply pages.', 'vakanssi' ), '', '', 'appearance', 'admin/settings#jobs--careers' );
		SettingsUi::row( __( 'Front-end stylesheet', 'vakanssi' ), array( $this, 'render_disable_css_field' ), 'is-toggle' );
		SettingsUi::row( __( 'Custom CSS', 'vakanssi' ), array( $this, 'render_additional_css_link' ), 'is-stack' );
		SettingsUi::card_close();

		echo '</div>';

		$this->settings_form_close( false );
	}

	/**
	 * The "Application form" card (uploads, applicant profile fields, visitor
	 * IP source) — card only, no form wrapper.
	 *
	 * Rendered at the top of the Application form tab inside the tab's single
	 * shared form ({@see \Vakanssi\Modules\Intake\Spam\AntispamSettingsPage::render_tab()}),
	 * which posts these `vakanssi_settings` fields together with the
	 * `vakanssi_antispam` option in one submit.
	 *
	 * @return void
	 */
	public function render_application_form_card() {
		SettingsUi::card_open( 'file', __( 'Application form', 'vakanssi' ), __( 'What the form asks applicants for.', 'vakanssi' ), 'is-wide', '', 'application-form', 'guide/receiving-applications#what-the-form-asks-for' );
		// One band of three: the file-type checklist, the size limit and the
		// LinkedIn toggle are each a fraction of a row wide, and all three
		// answer "what does the form ask for". Stacked, the checklist alone
		// spent a full-width row on three checkboxes.
		SettingsUi::pair_open( 'is-trio' );
		SettingsUi::row( __( 'Accepted CV file types', 'vakanssi' ), array( $this, 'render_cv_file_types_field' ), 'is-stack' );
		SettingsUi::row( __( 'Maximum CV file size', 'vakanssi' ), array( $this, 'render_cv_max_upload_field' ), '', 'vakanssi-cv-max-upload' );
		SettingsUi::row( __( 'LinkedIn profile', 'vakanssi' ), array( $this, 'render_enable_linkedin_field' ), 'is-toggle' );
		SettingsUi::pair_close();
		SettingsUi::row( __( 'Visitor IP source', 'vakanssi' ), array( $this, 'render_proxy_mode_field' ), 'is-stack', 'vakanssi-proxy-mode' );
		SettingsUi::card_close();
	}

	/**
	 * Which conceptual group a settings tab belongs to, derived from its
	 * priority band so the flat tab strip reads as two clusters (Setup →
	 * Workflow) without threading a group key through every module's tab
	 * descriptor. Status + Features — previously the only tabs at priority
	 * ≥ 70, i.e. the former one-tab "System" cluster — moved to the Tools
	 * screen (Task 3 of the Tools-screen plan), so that band collapsed into
	 * Workflow: Setup < 30, Workflow ≥ 30 (matches the current ordering —
	 * general/jobs/application · emails/interviews/pipeline and any later
	 * module tabs).
	 *
	 * @param int $priority Tab priority.
	 * @return string One of 'setup', 'workflow'.
	 */
	private static function settings_tab_group( $priority ) {
		return $priority < 30 ? 'setup' : 'workflow';
	}

	/**
	 * Render the tabbed Settings screen.
	 *
	 * @return void
	 */
	public function render_settings() {
		$this->guard();
		$registry = $this->container->get( 'settings_tabs' );
		$tabs     = $registry->tabs();

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only tab selection.
		$active = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';

		// Renamed tab ids: keep old bookmarks/deep links landing on the same
		// content ('spam' became 'application' when the Applications card
		// joined the anti-spam cards on one Application-form tab).
		$aliases = array( 'spam' => 'application' );
		if ( isset( $aliases[ $active ] ) ) {
			$active = $aliases[ $active ];
		}

		$missing = ( '' !== $active && ! isset( $tabs[ $active ] ) ) ? $active : '';
		if ( '' === $active || ! isset( $tabs[ $active ] ) ) {
			$active = (string) array_key_first( $tabs );
		}
		$fallback = isset( $tabs[ $active ]['label'] ) ? (string) $tabs[ $active ]['label'] : '';

		?>
		<div class="wrap vakanssi-wrap vakanssi-settings-screen">
			<h1><?php esc_html_e( 'Settings', 'vakanssi' ); ?></h1>
			<?php settings_errors(); ?>
			<?php $this->render_missing_tab_notice( $missing, self::MODULE_SETTINGS_TABS, $fallback, '' !== $missing && $registry->has( $missing ) ); ?>
			<?php
			$tab_icons = array(
				'general'       => 'gear',
				'jobs'          => 'briefcase',
				'application'   => 'file',
				'emails'        => 'mail',
				'interviews'    => 'calendar',
				'pipeline'      => 'columns',
			);
			$this->render_tab_shell(
				$tabs,
				$active,
				self::MENU_SLUG . '-settings',
				array(
					'group_dividers' => true,
					'icons'          => $tab_icons,
				)
			);
			$this->render_more_features_line();
			?>
		</div>
		<?php
	}

	/**
	 * Render a tab strip + active panel shared by Settings and Tools.
	 *
	 * Renders the `<nav class="vakanssi-settings-tabs">` strip (one `<a>` per
	 * tab, with an optional group-divider between priority bands) followed by
	 * the `#hp-set-active-panel` body that dispatches the active tab's render
	 * callback (capability-gated).
	 *
	 * @param array<string, array<string, mixed>> $tabs      Tab descriptors keyed by id: each carries
	 *                                                       'label', 'capability', 'render', 'priority'
	 *                                                       (optional).
	 * @param string                              $active    The active tab id (must exist in $tabs).
	 * @param string                              $page_slug The `?page=` slug used to build each tab's URL.
	 * @param array<string, mixed>                $opts      Optional: 'group_dividers' (bool, default false)
	 *                                                       renders a divider each time the priority band
	 *                                                       changes (see settings_tab_group()); 'icons'
	 *                                                       (array<string,string>) maps a tab id to an
	 *                                                       icon key (see SettingsUi::icon()), falling back
	 *                                                       to 'grid' when a tab has no mapped icon.
	 * @return void
	 */
	private function render_tab_shell( array $tabs, $active, $page_slug, array $opts = array() ) {
		$icons          = isset( $opts['icons'] ) ? $opts['icons'] : array();
		$group_dividers = ! empty( $opts['group_dividers'] );
		$aria_label     = isset( $opts['aria_label'] ) ? $opts['aria_label'] : __( 'Settings sections', 'vakanssi' );
		?>
		<nav class="vakanssi-settings-tabs" aria-label="<?php echo esc_attr( $aria_label ); ?>">
			<?php
			$prev_group = '';
			foreach ( $tabs as $id => $tab ) :
				$tab_url = add_query_arg(
					array(
						'page' => $page_slug,
						'tab'  => $id,
					),
					admin_url( 'admin.php' )
				);
				$icon    = isset( $icons[ $id ] ) ? $icons[ $id ] : 'grid';
				if ( $group_dividers ) {
					$group = self::settings_tab_group( (int) $tab['priority'] );
					// A thin divider each time the priority band changes, so the flat
					// strip reads as Setup · Workflow clusters.
					if ( '' !== $prev_group && $group !== $prev_group ) {
						echo '<span class="hp-set-tabdiv" aria-hidden="true"></span>';
					}
					$prev_group = $group;
				}
				?>
				<a class="hp-set-tab <?php echo $id === $active ? 'is-active' : ''; ?>" href="<?php echo esc_url( $tab_url ); ?>"<?php echo $id === $active ? ' aria-current="page"' : ''; ?>>
					<?php echo wp_kses( SettingsUi::icon( $icon ), Svg::icons() ); ?>
					<span><?php echo esc_html( $tab['label'] ); ?></span>
				</a>
			<?php endforeach; ?>
		</nav>
		<div class="vakanssi-settings-body" id="hp-set-active-panel">
			<?php
			$tab = $tabs[ $active ];
			if ( current_user_can( $tab['capability'] ) ) {
				call_user_func( $tab['render'] );
			} else {
				echo '<p>' . esc_html__( 'You do not have permission to access this settings section.', 'vakanssi' ) . '</p>';
			}
			?>
		</div>
		<?php
	}

	/**
	 * Tab descriptors for the Tools screen (Status / Import / Features).
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function tools_tabs() {
		$manage = Capabilities::MANAGE_SETTINGS;
		$tabs   = array(
			'status'   => array(
				'label'      => __( 'Status', 'vakanssi' ),
				'capability' => $manage,
				'render'     => array( $this, 'render_status_tab' ),
			),
			'features' => array(
				'label'      => __( 'Features', 'vakanssi' ),
				'capability' => $manage,
				'render'     => array( $this, 'render_modules' ),
			),
			'data'     => array(
				'label'      => __( 'Data', 'vakanssi' ),
				'capability' => $manage,
				'render'     => array( $this, 'render_tools_data' ),
			),
		);

		// Import is the one Tools tab whose content belongs to togglable
		// modules, so it is the one that can legitimately not exist. Both
		// importers register their admin-post handlers from their own boot(),
		// so with them off this tab used to render working-looking upload
		// forms that posted to an action with no listener: admin-post.php
		// answers 400 with an empty body, which reads as "nothing happened".
		// Offer the tab only when at least one importer is actually running.
		$importers = $this->import_cards();
		if ( array() !== $importers ) {
			$tabs = array_slice( $tabs, 0, 1, true )
				+ array(
					'import' => array(
						'label'      => __( 'Import', 'vakanssi' ),
						'capability' => $manage,
						'render'     => array( $this, 'render_tools_import' ),
					),
				)
				+ array_slice( $tabs, 1, null, true );
		}

		return $tabs;
	}

	/**
	 * The Import tab's cards, one per importer module that is actually running.
	 *
	 * Declared in one place so the tab's existence ({@see tools_tabs()}) and
	 * its contents ({@see render_tools_import()}) can never disagree: an empty
	 * list means no tab, rather than a tab holding an empty grid.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function import_cards() {
		$modules = $this->container->has( 'modules' ) ? $this->container->get( 'modules' ) : null;
		$cards   = array();

		if ( $modules && $modules->is_active( 'csv_import' ) ) {
			$cards['csv'] = array(
				'icon'   => 'inbox',
				'title'  => __( 'Import jobs (CSV)', 'vakanssi' ),
				'lede'   => __( 'Upload a spreadsheet of jobs to create them in bulk.', 'vakanssi' ),
				'anchor' => 'import-csv',
				'doc'    => 'admin/import-csv',
				'render' => static function () {
					( new \Vakanssi\Modules\Import\CsvImportPage() )->render_body();
				},
			);
		}

		// Candidates from another applicant tracking system's CSV export. Its
		// handlers are registered by the Import module's boot(), so the card
		// exists exactly when that module runs.
		if ( $modules && $modules->is_active( 'import' ) ) {
			$cards['ats'] = array(
				'icon'   => 'inbox',
				'title'  => __( 'From another ATS (CSV)', 'vakanssi' ),
				'lede'   => __( 'Bring candidates and their applications over from Workable or another applicant tracking system.', 'vakanssi' ),
				'anchor' => 'import-ats',
				'doc'    => 'admin/import-ats',
				'render' => static function () {
					( new \Vakanssi\Modules\Import\Ats\AtsImportPage() )->render_body();
				},
			);
		}

		// The migration card additionally depends on there being something to
		// migrate, or a finished import whose old plugin's uploads folder still
		// needs its cleanup. That stays a data check, not a module check.
		if ( $modules && $modules->is_active( 'import' ) && ( array() !== \Vakanssi\Modules\Import\SourceRegistry::detect_all() || array() !== ( new \Vakanssi\Modules\Import\LegacyFiles() )->review_sources() ) ) {
			$cards['migrate'] = array(
				'icon'   => 'plug',
				'title'  => __( 'Migrate from another plugin', 'vakanssi' ),
				'lede'   => __( 'We found jobs from another plugin you can import.', 'vakanssi' ),
				'anchor' => 'import-migrate',
				'doc'    => 'admin/import',
				'render' => static function () {
					( new \Vakanssi\Modules\Import\ImportPage() )->render_body();
				},
			);
		}

		return $cards;
	}

	/**
	 * Render the Tools screen: Status / Import / Features tabs sharing the
	 * same tab-shell chrome as Settings (see render_tab_shell()).
	 *
	 * @return void
	 */
	public function render_tools() {
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'vakanssi' ), '', array( 'response' => 403 ) );
		}
		$tabs = $this->tools_tabs();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only tab selection.
		$active = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';
		// Same honesty rule as the Settings screen: an explicitly requested tab
		// that is not there must be reported, not silently swapped for another.
		$missing = ( '' !== $active && ! isset( $tabs[ $active ] ) ) ? $active : '';
		if ( '' === $active || ! isset( $tabs[ $active ] ) ) {
			$active = 'status';
		}
		$icons = array(
			'status'   => 'check',
			'import'   => 'inbox',
			'features' => 'grid',
			'data'     => 'gear',
		);
		?>
		<div class="wrap vakanssi-wrap vakanssi-settings-screen">
			<h1><?php esc_html_e( 'Tools', 'vakanssi' ); ?></h1>
			<?php settings_errors(); ?>
			<?php
			// Import is the only Tools tab a module owns. import_cards() shows
			// the CSV card while CSV Import runs, and the ATS import card
			// whenever Import runs, so either module brings the tab back.
			$import_owners = array( 'csv_import', 'import' );
			$this->render_missing_tab_notice( $missing, array( 'import' => $import_owners ), (string) $tabs['status']['label'] );
			?>
			<?php
			$this->render_tab_shell(
				$tabs,
				$active,
				self::MENU_SLUG . '-tools',
				array(
					'group_dividers' => false,
					'icons'          => $icons,
					'aria_label'     => __( 'Tools sections', 'vakanssi' ),
				)
			);
			?>
		</div>
		<?php
	}

	/**
	 * Render the Tools ▸ Import tab body: the CSV job importer, plus a
	 * competitor-migration card when this site has data from another plugin.
	 *
	 * Both importers are default-constructible (see
	 * {@see \Vakanssi\Modules\Import\Csv\CsvImportModule::boot()} and
	 * {@see \Vakanssi\Modules\Import\ImportModule::boot()}, which instantiate
	 * them the same way) — no container wiring needed.
	 *
	 * @return void
	 */
	public function render_tools_import() {
		$cards = $this->import_cards();
		if ( array() === $cards ) {
			// Unreachable through the tab nav, which drops the tab entirely in
			// this state, but a bookmarked ?tab=import must not render an empty
			// grid either.
			return;
		}

		SettingsUi::grid_open();
		foreach ( $cards as $card ) {
			SettingsUi::card_open( $card['icon'], $card['title'], $card['lede'], 'is-wide', '', $card['anchor'], $card['doc'] );
			call_user_func( $card['render'] );
			SettingsUi::card_close();
		}
		SettingsUi::grid_close();
	}

	/**
	 * Render the Tools ▸ Data tab body: a read-only "Data summary" card
	 * ({@see DataSummary}) and a "Danger zone" card holding the typed-`DELETE`
	 * confirmation form that posts to {@see handle_reset_data()}.
	 *
	 * @return void
	 */
	public function render_tools_data() {
		// Leftovers of deleted sites (super admins on multisite only): a
		// waiting confirm screen replaces the tab for that one view.
		$deleted_sites = new DeletedSites();
		if ( $deleted_sites->render_confirm() ) {
			return;
		}
		$deleted_sites->render_result();
		$this->render_reset_notice();

		$counts = ( new DataSummary() )->counts();
		SettingsUi::grid_open();

		SettingsUi::card_open(
			'gear',
			__( 'Data summary', 'vakanssi' ),
			__( 'How much hiring data this site holds.', 'vakanssi' ),
			'is-status',
			'',
			'data-summary',
			'admin/backups-data#where-vakanssi-stores-data'
		);
		// is-quad: exactly four tiles, pinned to one row (see settings.css).
		echo '<div class="vakanssi-stat-grid is-quad">';
		$this->stat_tile( __( 'Jobs', 'vakanssi' ), esc_html( (string) $counts['jobs'] ) );
		$this->stat_tile( __( 'Applications', 'vakanssi' ), esc_html( (string) $counts['applications'] ) );
		$this->stat_tile( __( 'Candidates', 'vakanssi' ), esc_html( (string) $counts['candidates'] ) );
		$this->stat_tile( __( 'CV files', 'vakanssi' ), esc_html( $counts['files'] . ' (' . $counts['storage'] . ')' ) );
		echo '</div>';
		SettingsUi::card_close();

		SettingsUi::card_open(
			'shield',
			__( 'Danger zone', 'vakanssi' ),
			__( 'Permanently delete applicant data. This cannot be undone.', 'vakanssi' ),
			'is-danger',
			'',
			'danger-zone',
			'admin/backups-data#deleting-all-applicant-data'
		);
		$wipes = __( 'Deletes all applicant data (applications, candidates, CV files, notes, interviews, emails and the activity log) and resets your pipeline to the default stages.', 'vakanssi' );
		echo '<p>' . esc_html( $wipes ) . '</p>';
		echo '<p><strong>' . esc_html__( 'Keeps your job postings and all settings.', 'vakanssi' ) . '</strong></p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="vakanssi_reset_data" />';
		wp_nonce_field( 'vakanssi_reset_data' );
		printf(
			'<p><label>%s<br><input type="text" name="confirm" autocomplete="off" placeholder="DELETE" class="regular-text" /></label></p>',
			esc_html__( 'Type DELETE to confirm:', 'vakanssi' )
		);
		echo '<p>';
		submit_button( __( 'Reset data', 'vakanssi' ), 'delete', 'submit', false );
		echo '</p>';
		echo '</form>';
		SettingsUi::card_close();

		$deleted_sites->render_card();

		SettingsUi::grid_close();
	}

	/**
	 * Render the success/error notice for the Data tab based on the
	 * `vakanssi-reset` query flag {@see handle_reset_data()} redirects with.
	 *
	 * @return void
	 */
	private function render_reset_notice() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display flag, no state change.
		$flag = isset( $_GET['vakanssi-reset'] ) ? sanitize_key( wp_unslash( $_GET['vakanssi-reset'] ) ) : '';
		if ( 'done' === $flag ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display counts, no state change.
			$apps = isset( $_GET['removed-apps'] ) ? absint( wp_unslash( $_GET['removed-apps'] ) ) : 0;
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display counts, no state change.
			$candidates = isset( $_GET['removed-candidates'] ) ? absint( wp_unslash( $_GET['removed-candidates'] ) ) : 0;
			echo '<div class="notice notice-success"><p>' . esc_html(
				sprintf(
					/* translators: 1: number of applications removed, 2: number of candidates removed. */
					__( 'All applicant data has been deleted: %1$d applications and %2$d candidates removed. Your jobs and settings were kept.', 'vakanssi' ),
					$apps,
					$candidates
				)
			) . '</p></div>';
		} elseif ( 'partial' === $flag ) {
			// The DB wipe committed (rows ARE gone), but some stored CV bytes
			// survived the on-disk delete — see ProtectedStorage::delete_storage()
			// and DataReset::reset(). Must never be worded like the full-success
			// notice above: an operator relying on it for a GDPR erasure needs to
			// know bytes still need manual removal.
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display counts, no state change.
			$apps = isset( $_GET['removed-apps'] ) ? absint( wp_unslash( $_GET['removed-apps'] ) ) : 0;
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display counts, no state change.
			$candidates = isset( $_GET['removed-candidates'] ) ? absint( wp_unslash( $_GET['removed-candidates'] ) ) : 0;
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display count, no state change.
			$remaining = isset( $_GET['storage-remaining'] ) ? absint( wp_unslash( $_GET['storage-remaining'] ) ) : 0;
			echo '<div class="notice notice-warning"><p>' . esc_html(
				sprintf(
					/* translators: 1: number of applications removed, 2: number of candidates removed, 3: number of stored files that could not be removed. */
					__( 'Applicant data was deleted from the database (%1$d applications and %2$d candidates removed), but %3$d stored file(s) could not be removed from disk and must be deleted manually. Check your server error log for the file path(s).', 'vakanssi' ),
					$apps,
					$candidates,
					$remaining
				)
			) . '</p></div>';
		} elseif ( 'confirm' === $flag ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'Data was not deleted. You must type DELETE exactly to confirm.', 'vakanssi' ) . '</p></div>';
		} elseif ( 'storage' === $flag ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'Data was not deleted because the storage location for candidate files is not valid, so the CV files could not be removed. Fix it (see Tools, Site Health), then try again.', 'vakanssi' ) . '</p></div>';
		} elseif ( 'failed' === $flag ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'The data reset failed and was rolled back; no data was deleted. Please try again; if this keeps happening, contact support.', 'vakanssi' ) . '</p></div>';
		} elseif ( 'failed-partial' === $flag ) {
			// The transaction wrapping the wipe was never genuinely
			// transaction-backed (see Support\Transaction::supported()) — a
			// non-transactional table engine gives no real rollback — so rows
			// deleted before the failure point are genuinely gone even though
			// the operation as a whole reported failure. Must never reuse the
			// 'failed' copy above, which would be false here.
			echo '<div class="notice notice-error"><p>' . esc_html__( 'The data reset failed partway through and could not be fully rolled back on this server. Some data may already have been deleted before the failure. Review your data and re-run the reset if needed; if this keeps happening, contact support.', 'vakanssi' ) . '</p></div>';
		}
	}

	/**
	 * Handle the Tools ▸ Data "Reset data" submission: a destructive action
	 * gated by capability, nonce, AND a typed `DELETE` confirmation — in that
	 * order, so an attacker (or a mis-clicked form) can never reach
	 * {@see DataReset::reset()} without every guard passing.
	 *
	 * @return void
	 */
	public function handle_reset_data() {
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'vakanssi' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'vakanssi_reset_data' );

		$confirm = isset( $_POST['confirm'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['confirm'] ) ) ) : '';
		$target  = add_query_arg(
			array(
				'page' => self::MENU_SLUG . '-tools',
				'tab'  => 'data',
			),
			admin_url( 'admin.php' )
		);

		if ( 'DELETE' !== $confirm ) {
			wp_safe_redirect( add_query_arg( 'vakanssi-reset', 'confirm', $target ) );
			exit;
		}

		$removed = ( new DataReset() )->reset();

		if ( ! empty( $removed['storage_invalid'] ) ) {
			wp_safe_redirect( add_query_arg( 'vakanssi-reset', 'storage', $target ) );
			exit;
		}

		if ( empty( $removed['success'] ) ) {
			// A missing 'atomic' key (e.g. the DELETE_ORDER/schema mismatch
			// guard, which fails before any Transaction is even opened)
			// defaults to the genuine-rollback copy — nothing was ever
			// attempted, so "no data was deleted" is still true.
			$atomic = ! isset( $removed['atomic'] ) || $removed['atomic'];
			wp_safe_redirect( add_query_arg( 'vakanssi-reset', $atomic ? 'failed' : 'failed-partial', $target ) );
			exit;
		}

		$args = array(
			'removed-apps'       => (int) ( isset( $removed['applications'] ) ? $removed['applications'] : 0 ),
			'removed-candidates' => (int) ( isset( $removed['candidates'] ) ? $removed['candidates'] : 0 ),
		);

		// The DB rows are gone either way — this only distinguishes whether the
		// CV bytes on disk actually followed them, so the notice never claims a
		// full wipe that did not happen.
		if ( empty( $removed['storage_ok'] ) ) {
			$args['vakanssi-reset']    = 'partial';
			$args['storage-remaining'] = (int) ( isset( $removed['storage_remaining'] ) ? $removed['storage_remaining'] : 0 );
		} else {
			$args['vakanssi-reset'] = 'done';
		}

		wp_safe_redirect( add_query_arg( $args, $target ) );
		exit;
	}

	/**
	 * Handle a module enable/disable submission.
	 *
	 * @return void
	 */
	public function handle_toggle_module() {
		$module = isset( $_POST['module'] ) ? sanitize_key( wp_unslash( $_POST['module'] ) ) : '';

		check_admin_referer( 'vakanssi_toggle_module_' . $module );

		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			wp_die( esc_html__( 'You do not have permission to manage modules.', 'vakanssi' ), '', array( 'response' => 403 ) );
		}

		$registry = $this->container->get( 'modules' );

		// Validate BEFORE acting. An unknown id, or a pinned module (core,
		// jobs, privacy), writes nothing, and this used to flag a rewrite flush
		// and redirect with "Module updated." anyway. Checked here rather than
		// by branching on set_active()'s return, which cannot tell "refused"
		// from "already in that state" (update_option() returns false for an
		// unchanged value), so a double submit would report a false failure.
		if ( ! $registry->can_toggle( $module ) ) {
			wp_safe_redirect(
				add_query_arg(
					array(
						'page'  => self::MENU_SLUG . '-tools',
						'tab'   => 'features',
						'error' => 'not_togglable',
					),
					admin_url( 'admin.php' )
				)
			);
			exit;
		}

		$enabled = isset( $_POST['enabled'] ) && '1' === sanitize_key( (string) wp_unslash( $_POST['enabled'] ) );
		$registry->set_active( $module, $enabled );

		// A newly-active module may register rewrite rules (a front-end route of
		// its own). Flag a one-shot flush so JobsModule::maybe_flush_rewrites
		// rebuilds them on the next init without a manual permalink save.
		vakanssi_update_option( 'flush_rewrites', '1' );

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'    => self::MENU_SLUG . '-tools',
					'tab'     => 'features',
					'updated' => '1',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Re-run the storage protection check on demand.
	 *
	 * The result is cached for a day on success and 15 minutes otherwise, and
	 * nothing in the admin refreshed it: a site owner who had just added the
	 * server rule had no way to ask again, and kept seeing a warning that was
	 * no longer true. Forces the check rather than waiting for the TTL.
	 *
	 * Returns to the screen the button was on (the storage notice offers it on
	 * every Vakanssi screen), with the result kept for that screen to print
	 * once ({@see StorageNotice::render()}); Tools > Status when the referring
	 * screen is unknown.
	 *
	 * @return void
	 */
	public function handle_storage_recheck() {
		check_admin_referer( 'vakanssi_storage_recheck' );
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			wp_die( esc_html__( 'You are not allowed to run this check.', 'vakanssi' ), '', array( 'response' => 403 ) );
		}

		$state = $this->container->get( 'storage' )->verify_http_protection();
		StorageNotice::remember_result( get_current_user_id(), $state );

		wp_safe_redirect( $this->storage_action_return_url() );
		exit;
	}

	/**
	 * "Remind me later" on the storage notice before anything is at stake:
	 * hide it for this user on this site for a week. The notice ignores the
	 * snooze once a job can take applications or a CV is stored
	 * ({@see StorageNotice::render()}).
	 *
	 * @return void
	 */
	public function handle_storage_snooze() {
		check_admin_referer( StorageNotice::SNOOZE_ACTION );
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			wp_die( esc_html__( 'You are not allowed to change this notice.', 'vakanssi' ), '', array( 'response' => 403 ) );
		}

		StorageNotice::snooze( get_current_user_id() );

		wp_safe_redirect( $this->storage_action_return_url() );
		exit;
	}

	/**
	 * Where a storage-notice action returns: the screen its form was posted
	 * from (wp_get_referer() keeps it to this site), else Tools > Status.
	 *
	 * Without the one-shot arguments that screen may carry, so returning to
	 * it does not replay a message it already showed ("Setup complete",
	 * "Settings saved", a bulk result): {@see StorageNotice::ONE_SHOT_ARGS}.
	 *
	 * @return string
	 */
	private function storage_action_return_url() {
		$referer = wp_get_referer();
		if ( $referer ) {
			return remove_query_arg( StorageNotice::ONE_SHOT_ARGS, $referer );
		}

		return add_query_arg(
			array(
				'page' => self::MENU_SLUG . '-tools',
				'tab'  => 'status',
			),
			admin_url( 'admin.php' )
		);
	}

	/**
	 * Run the compatibility probes and bounce back to the Status tab.
	 *
	 * The nonce + capability check are the only gate on the loopback HTTP
	 * requests {@see CompatibilityProbe} issues; it must never be reachable
	 * any other way.
	 *
	 * @return void
	 */
	public function handle_compat_test() {
		check_admin_referer( 'vakanssi_compat_test' );
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			wp_die( esc_html__( 'You are not allowed to run this test.', 'vakanssi' ), '', array( 'response' => 403 ) );
		}
		$results = ( new CompatibilityProbe() )->run();
		set_transient( 'vakanssi_compat_results_' . get_current_user_id(), $results, 5 * MINUTE_IN_SECONDS );
		wp_safe_redirect(
			add_query_arg(
				array(
					'page'                 => self::MENU_SLUG . '-tools',
					'tab'                  => 'status',
					'vakanssi-compat-test' => '1',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Send an upload larger than PHP's post_max_size back to its form.
	 *
	 * Over post_max_size PHP drops the whole body: $_POST and $_FILES arrive
	 * empty, so admin-post.php sees no `action` and fires only `admin_post`,
	 * no handler runs, and the user was left on a blank admin-post.php. The
	 * admin upload forms are the CSV job importer and the candidate import
	 * from another ATS (both on Tools, Import) and Add application; each gets
	 * its own "too large" message. The two on Tools are told apart by the
	 * `vakanssi_form` argument the candidate import puts in its action URL,
	 * which survives because it is in the query string, not the lost body.
	 * Nothing else is read from the lost request and nothing is written: this
	 * only redirects, to a URL built here rather than the referer itself. A
	 * post from any other screen is left alone, as before.
	 *
	 * @return void
	 */
	public function redirect_oversized_upload() {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';
		$length = isset( $_SERVER['CONTENT_LENGTH'] ) ? absint( wp_unslash( $_SERVER['CONTENT_LENGTH'] ) ) : 0;
		$limit  = (int) wp_convert_hr_to_bytes( (string) ini_get( 'post_max_size' ) );
		if ( 'POST' !== $method || $limit <= 0 || $length <= $limit ) {
			return;
		}

		// Which form posted, from the action URL's query string (read only to
		// pick a fixed redirect below; never echoed or stored).
		$form   = isset( $_GET['vakanssi_form'] ) ? sanitize_key( wp_unslash( $_GET['vakanssi_form'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the body with the form's nonce is gone; this only chooses which fixed error URL to redirect to.
		$target = self::oversized_upload_target( wp_get_referer(), $form );
		if ( '' === $target ) {
			return;
		}

		wp_safe_redirect( $target );
		exit;
	}

	/**
	 * Where an oversized upload goes back to, from the page it was sent from.
	 *
	 * Only an admin.php screen of this plugin that has an upload form counts;
	 * the URL is rebuilt from scratch, so nothing else in the referer is
	 * carried over. With no referer (a browser may withhold it), a user who
	 * can open Tools is sent to the CSV importer, the likelier of the two
	 * forms for a large file.
	 *
	 * @param string|false $referer Referer, as wp_get_referer() returns it.
	 * @param string       $form    `ats` when the candidate import's form posted.
	 * @return string Redirect URL, or '' to leave the request alone.
	 */
	public static function oversized_upload_target( $referer, $form = '' ) {
		$tools = 'ats' === $form
			? add_query_arg(
				array(
					'page'      => self::MENU_SLUG . '-tools',
					'tab'       => 'import',
					'ats_error' => 'too_big',
				),
				admin_url( 'admin.php' )
			) . '#card-import-ats'
			: add_query_arg(
				array(
					'page'      => self::MENU_SLUG . '-tools',
					'tab'       => 'import',
					'csv_error' => 'too_big',
				),
				admin_url( 'admin.php' )
			);

		if ( ! is_string( $referer ) || '' === $referer ) {
			return current_user_can( Capabilities::MANAGE_SETTINGS ) ? $tools : '';
		}

		$parts = wp_parse_url( $referer );
		$admin = wp_parse_url( admin_url( 'admin.php' ) );
		if ( ! is_array( $parts ) || ! is_array( $admin ) || ( $parts['host'] ?? '' ) !== ( $admin['host'] ?? '' ) || ( $parts['path'] ?? '' ) !== ( $admin['path'] ?? '' ) ) {
			return '';
		}

		$query = array();
		wp_parse_str( (string) ( $parts['query'] ?? '' ), $query );
		$page = isset( $query['page'] ) && is_string( $query['page'] ) ? $query['page'] : '';

		if ( self::MENU_SLUG . '-tools' === $page ) {
			return $tools;
		}

		// The Applications screen in Add application mode (Pipeline module).
		if ( vakanssi_module_active( 'pipeline' ) && InboxPage::SLUG === $page && isset( $query['vakanssi_add'] ) ) {
			return add_query_arg(
				array(
					'page'         => InboxPage::SLUG,
					'vakanssi_add' => 1,
					'add_error'    => 'vakanssi_file_size',
				),
				admin_url( 'admin.php' )
			);
		}

		return '';
	}

	/**
	 * Send a test email from the Tools ▸ Status "Email test" card, then redirect
	 * back with the outcome (sent / failed + the address it went to) so the card
	 * can report it. Delegates the actual send to the shared
	 * {@see OnboardingWizard::send_test_email()}.
	 *
	 * @return void
	 */
	public function handle_email_test() {
		check_admin_referer( 'vakanssi_email_test' );
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			wp_die( esc_html__( 'You are not allowed to send a test email.', 'vakanssi' ), '', array( 'response' => 403 ) );
		}
		// Validated, not just sanitised. `sanitize_email()` silently rewrites what
		// it cannot parse, so `daña@example.test` became `daa@example.test` and
		// this screen announced a successful test to an address the admin never
		// typed — the one place where a wrong address is guaranteed to go
		// unnoticed, because "it worked" is the whole output.
		// So the field is read twice, through each of WordPress's two
		// sanitisers, and used only when they agree on a non-blank address
		// (EmailInput::agreed_or_blank()). An address the two read differently
		// (that ñ, a line break, a `%xx` sequence), a blank field and a field
		// posted as a list all leave $to null: nothing is sent, and the card
		// says the address is not valid. Junk both strip the same way, such as
		// the `<>` in `a<>@example.com`, is dropped and the cleaned address used.
		$to = null;
		if ( isset( $_POST['vakanssi_test_to'] ) && is_string( $_POST['vakanssi_test_to'] ) ) {
			$to = EmailInput::agreed_or_blank( sanitize_text_field( wp_unslash( $_POST['vakanssi_test_to'] ) ), sanitize_email( wp_unslash( $_POST['vakanssi_test_to'] ) ) );
			$to = '' === $to ? null : $to;
		}
		$sent = null !== $to && ( new OnboardingWizard() )->send_test_email( $to );
		set_transient(
			'vakanssi_email_test_' . get_current_user_id(),
			array(
				'sent'   => (bool) $sent,
				'to'     => (string) $to,
				// So the notice can say "that address is not valid" instead of
				// blaming the host's mail transport for a typo.
				'reason' => null === $to ? 'invalid_address' : '',
			),
			5 * MINUTE_IN_SECONDS
		);
		wp_safe_redirect(
			add_query_arg(
				array(
					'page'                => self::MENU_SLUG . '-tools',
					'tab'                 => 'status',
					'vakanssi-email-test' => '1',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Verify a CAPTCHA key pair by round-tripping a real challenge token.
	 *
	 * The token arrives from the widget the settings screen rendered with the
	 * SAVED site key; the secret is read from storage, never from the request.
	 * That combination is what makes a pass mean "correct AND applied" rather
	 * than "correct in this form field" — an operator who edits a key without
	 * saving is told to save first rather than shown a green badge for keys the
	 * form is not using.
	 *
	 * @return void
	 */
	public function handle_antispam_test() {
		check_admin_referer( 'vakanssi_antispam_test' );
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			wp_die( esc_html__( 'You are not allowed to test the anti-spam keys.', 'vakanssi' ), '', array( 'response' => 403 ) );
		}

		$provider_id = isset( $_POST['provider'] ) ? sanitize_key( wp_unslash( $_POST['provider'] ) ) : '';
		$token       = isset( $_POST['token'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['token'] ) ) ) : '';
		// Challenge providers issue base64url or JWT shaped tokens, so this allowlist
		// is a no-op on a real token (verified against real provider tokens,
		// including a 2400-char one) and a hard reject on anything else.
		if ( 1 !== preg_match( '/\A[A-Za-z0-9._~=-]{1,8192}\z/', $token ) ) {
			$token = '';
		}
		$providers = SpamProviderResolver::registered();

		// test_keys() is an optional provider method. Absent (missing, not
		// public, or refused by a forwarding __call()) means there is nothing
		// to test; throwing or not returning a result array means the provider
		// broke, which is logged and said as such so a real fault is not
		// reported as an absent provider.
		$provider = isset( $providers[ $provider_id ] ) ? $providers[ $provider_id ] : null;
		$raw      = null;
		$absent   = true;
		if ( null !== $provider ) {
			$raw = SpamProviderResolver::call_optional( $provider, 'test_keys', array( $token ), $error, $absent );
			if ( ! $absent && null === $error && ! is_array( $raw ) ) {
				SpamProviderResolver::log_provider_fault( $provider, 'test_keys', 'returned ' . gettype( $raw ) . ' instead of a result array' );
			}
		}
		if ( $absent ) {
			$result = array(
				'ok'      => false,
				'message' => __( 'That anti-spam provider is not available.', 'vakanssi' ),
				'detail'  => '',
			);
		} elseif ( ! is_array( $raw ) ) {
			$result = array(
				'ok'      => false,
				'message' => __( 'The key test could not run because the anti-spam provider failed. The PHP error log has the details.', 'vakanssi' ),
				'detail'  => '',
			);
		} else {
			$result = array(
				'ok'      => ! empty( $raw['ok'] ),
				'message' => isset( $raw['message'] ) && is_scalar( $raw['message'] ) ? (string) $raw['message'] : '',
				'detail'  => isset( $raw['detail'] ) && is_scalar( $raw['detail'] ) ? (string) $raw['detail'] : '',
			);
			AntispamSettings::record_verification( $provider_id, $result['ok'], $result['message'] );
		}

		$result['provider'] = $provider_id;

		// The freshly-recorded status line, so the card can update itself
		// without a reload. Answering in JSON is the whole point: the first
		// version redirected back to the settings screen, which reloaded the
		// page, jumped to an anchor, and threw away any unsaved edits on the
		// rest of the tab just to report one line of text.
		$providers_all = SpamProviderResolver::registered();
		$selected      = (string) ( AntispamSettings::current()['provider'] ?? 'none' );
		$state         = AntispamSettings::status_line(
			$provider_id,
			isset( $providers_all[ $provider_id ] ) && true === SpamProviderResolver::safe_call( $providers_all[ $provider_id ], 'is_configured', array(), 'bool' )['value'],
			$provider_id === $selected
		);

		$result['status']       = $state['text'];
		$result['status_class'] = $state['class'];

		wp_send_json_success( $result );
	}

	/**
	 * Capability guard for page renderers.
	 *
	 * @return void
	 */
	private function guard() {
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'vakanssi' ), '', array( 'response' => 403 ) );
		}
	}
}
