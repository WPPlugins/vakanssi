<?php
/**
 * Warn when a block theme on WordPress below 6.7 leaves the careers archive
 * unbranded.
 *
 * The reasoning is long and lives on the class below, so the direct-access guard
 * is near the top of the file where a reader expects it.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Jobs;

use Vakanssi\Security\Capabilities;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Detects, reports and explains the WP < 6.7 block-theme archive gap.
 *
 * WHY THIS EXISTS
 * ---------------
 * The front end forks on `wp_is_block_theme()`. Block themes get Site Editor
 * templates registered through `register_block_template()`, which is **WP 6.7+**.
 * The plugin supports WP 6.6, so on 6.6 with a block theme:
 *
 *   1. CareersArchive::archive_template() correctly declines to force the
 *      classic PHP template, which on a block theme would destroy the Site
 *      Editor shell.
 *   2. register_block_template() does not exist, so nothing is registered.
 *   3. Nothing is left, and WordPress falls through to the THEME's archive.html.
 *
 * The visitor then gets the theme's generic post loop instead of the Vakanssi
 * listing: no search, no department or remote filters, no sort.
 *
 * Two things this comment used to claim, and the notice with it, turned out to
 * be false when the band was finally driven on a real WordPress 6.6. Both are
 * worth stating because they are the difference between a warning people act on
 * and a warning people stop believing:
 *
 * - Expired roles do NOT leak, and the page size IS capped. CareersArchive's
 *   `archive_query()` shapes the main query on `pre_get_posts` whatever the
 *   theme kind, and a stock block theme's archive template uses an inheriting
 *   Query Loop, so both the 20-per-page cap and the open-jobs meta query still
 *   apply. Measured on 6.6 + Twenty Twenty-Four: 20 roles on page 1, 8 on page
 *   2, page 3 a 404, and none of the three expired fixtures anywhere. (A theme
 *   whose archive uses a NON-inheriting query loop would escape that, so the
 *   claim was over-general rather than always wrong.)
 * - Job PAGES are not fine either. The single is branded through
 *   `register_block_template()` too, the same 6.7+ API, so on this band it
 *   falls back to the theme's `single.html` and loses `vakanssi-single-job`,
 *   `__title` and `__body`. What survives is everything riding `the_content`:
 *   the details, the apply form, related roles and the JobPosting schema. So a
 *   site keeps working and quietly loses the Custom CSS hung on those wrappers,
 *   which is bug class #258 all over again.
 *
 * Building a second rendering path for that band was considered and rejected
 * (see issue #261): it is ~4% of WordPress and falling, most of whom run
 * classic themes, and a fork that serves so few sites is exactly the kind of
 * code that rots unnoticed. Raising `Requires at least` to 6.7 was rejected
 * too: it would cut every one of those sites off from updates, security fixes
 * included.
 *
 * So the site is told, once, in the place where it can be fixed in one click:
 * a careers PAGE (the wizard's default, and what the shortcode and block are
 * for) renders identically on every WordPress version and every theme.
 *
 * Not `final`, and the environment probes are `protected static` called through
 * `static::`, so the test suite can subclass it and force the affected state.
 * The suite runs on a modern WordPress by definition, so without that seam the
 * only branch reachable in a test is the one where nothing is wrong, and a
 * warning that cannot be proven to fire is not worth shipping.
 */
class LegacyBlockThemeArchive {

	/**
	 * Dismissal flag, stored per user.
	 */
	const DISMISSED_META = 'vakanssi_dismissed_legacy_block_archive';

	/**
	 * Query arg the dismiss link carries.
	 */
	const DISMISS_ARG = 'vakanssi-dismiss-legacy-block-archive';

	/**
	 * Hook the notice and the Site Health test.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'admin_notices', array( $this, 'notice' ) );
		add_action( 'admin_init', array( $this, 'maybe_dismiss' ) );
		add_filter( 'site_status_tests', array( $this, 'site_health_tests' ) );
	}

	/**
	 * Whether this site is in the affected configuration.
	 *
	 * All three have to hold. A classic theme is fine (it gets the PHP
	 * template), WP 6.7+ is fine (the block template registers), and a site in
	 * page mode never renders the archive at all, which is both the wizard's
	 * default and the recommended fix below.
	 *
	 * @return bool
	 */
	public static function affected() {
		return static::missing_block_template_api()
			&& static::running_block_theme()
			&& empty( vakanssi_setting( 'disable_archive', false ) );
	}

	/**
	 * Whether this WordPress predates `register_block_template()` (< 6.7).
	 *
	 * Split out, and called through `static::`, purely so the test suite can
	 * reach the affected branch: the suite necessarily runs on a WordPress that
	 * HAS this function, which is the one condition no fixture can undo. A
	 * warning nobody can prove will fire is a warning nobody should trust, so
	 * LegacyBlockThemeArchiveTest overrides this in a subclass and asserts the
	 * notice and the Site Health result really do appear.
	 *
	 * @return bool
	 */
	protected static function missing_block_template_api() {
		return ! function_exists( 'register_block_template' );
	}

	/**
	 * Whether a block theme is active.
	 *
	 * Also overridable for the same reason: pinning a block theme mid-test does
	 * not flip every flag WordPress derives at boot.
	 *
	 * @return bool
	 */
	protected static function running_block_theme() {
		return function_exists( 'wp_is_block_theme' ) && wp_is_block_theme();
	}

	/**
	 * Whether the owner chose "My theme's template" for job pages.
	 *
	 * Those job pages use the theme's template on 6.7+ as well, so updating
	 * WordPress changes only the listing for them, and no job-page copy here
	 * applies.
	 *
	 * @return bool
	 */
	protected static function theme_layout_chosen() {
		return 'vakanssi' !== vakanssi_setting( 'single_template', 'vakanssi' );
	}

	/**
	 * Register the Site Health test.
	 *
	 * @param array $tests Registered tests.
	 * @return array
	 */
	public function site_health_tests( $tests ) {
		$tests['direct']['vakanssi_legacy_block_archive'] = array(
			'label' => __( 'Vakanssi careers archive works with your theme', 'vakanssi' ),
			'test'  => array( $this, 'archive_test' ),
		);

		return $tests;
	}

	/**
	 * Site Health result.
	 *
	 * @return array
	 */
	public function archive_test() {
		$badge = array(
			'label' => __( 'Vakanssi', 'vakanssi' ),
			'color' => 'blue',
		);

		if ( ! static::affected() ) {
			return array(
				'label'       => __( 'Vakanssi careers archive works with your theme', 'vakanssi' ),
				'status'      => 'good',
				'badge'       => $badge,
				'description' => '<p>' . esc_html__( 'Your open-positions page renders with Vakanssi\'s own listing, including the search and filter controls.', 'vakanssi' ) . '</p>',
				'test'        => 'vakanssi_legacy_block_archive',
			);
		}

		return array(
			'label'       => __( 'Your open-positions page is missing the Vakanssi listing', 'vakanssi' ),
			'status'      => 'recommended',
			'badge'       => $badge,
			'description' => '<p>' . sprintf(
				static::theme_layout_chosen()
					/* translators: %s: current WordPress version. */
					? esc_html__( 'You are running a block theme on WordPress %s. Vakanssi can only supply its own templates to a block theme on WordPress 6.7 or later, so your open-positions URL falls back to your theme\'s generic post list: no search box, no department or remote filters, and no sort. Closed roles are still hidden and the page size is still capped.', 'vakanssi' )
					/* translators: %s: current WordPress version. */
					: esc_html__( 'You are running a block theme on WordPress %s. Vakanssi can only supply its own templates to a block theme on WordPress 6.7 or later, so your open-positions URL falls back to your theme\'s generic post list: no search box, no department or remote filters, and no sort. Closed roles are still hidden and the page size is still capped. Job pages keep their details and application form, but lose the Vakanssi wrapper classes, so Custom CSS written against those stops applying there.', 'vakanssi' ),
				esc_html( get_bloginfo( 'version' ) )
			) . '</p><p>' . esc_html__( 'Either update WordPress to 6.7 or later, or use a careers page instead: a page holding the Job Listings block renders the full listing on every WordPress version and every theme.', 'vakanssi' ) . '</p>',
			'actions'     => '<p><a href="' . esc_url( self::settings_url() ) . '">' . esc_html__( 'Open Jobs and Careers settings', 'vakanssi' ) . '</a></p>',
			'test'        => 'vakanssi_legacy_block_archive',
		);
	}

	/**
	 * The Jobs & Careers settings tab, where the archive toggle lives.
	 *
	 * @return string
	 */
	private static function settings_url() {
		return admin_url( 'admin.php?page=vakanssi-settings&tab=jobs' );
	}

	/**
	 * Whether job pages use the theme's single-post template.
	 *
	 * The archive setting does not matter here: a careers page fixes the
	 * listing, but job pages are branded through register_block_template() on
	 * a block theme whatever the listing mode. The setup wizard reads this too,
	 * so its Finish screen does not promise a branded layout it cannot give.
	 *
	 * @return bool
	 */
	public static function job_pages_unbranded() {
		return static::missing_block_template_api() && static::running_block_theme();
	}

	/**
	 * Dismissal flag for the page-mode notice, per user. Separate from
	 * {@see DISMISSED_META} so dismissing the job-pages notice never hides
	 * the listing warning if the built-in archive is switched on later.
	 */
	const DISMISSED_PAGES_META = 'vakanssi_dismissed_legacy_block_job_pages';

	/**
	 * Query arg the page-mode notice's dismiss link carries.
	 */
	const DISMISS_PAGES_ARG = 'vakanssi-dismiss-legacy-block-job-pages';

	/**
	 * Show the notice on Vakanssi screens only.
	 *
	 * Contextual rather than global: this is a configuration problem the site
	 * owner fixes inside Vakanssi, and a plugin that shouts on every admin page
	 * is a plugin people deactivate.
	 *
	 * @return void
	 */
	public function notice() {
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) || ! static::job_pages_unbranded() ) {
			return;
		}
		// Page mode (the archive off) gets its own notice and its own dismissal.
		$listing = static::affected();
		// An owner who chose the theme's template gets the same layout on 6.7+,
		// so updating WordPress would change nothing for them.
		if ( ! $listing && static::theme_layout_chosen() ) {
			return;
		}
		$arg = $listing ? self::DISMISS_ARG : self::DISMISS_PAGES_ARG;
		if ( get_user_meta( get_current_user_id(), $listing ? self::DISMISSED_META : self::DISMISSED_PAGES_META, true ) ) {
			return;
		}

		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || false === strpos( (string) $screen->id, 'vakanssi' ) ) {
			return;
		}

		$dismiss_url = wp_nonce_url(
			add_query_arg( $arg, '1' ),
			$arg
		);

		if ( ! $listing ) {
			$this->job_pages_notice( $dismiss_url );
			return;
		}

		?>
		<div class="notice notice-warning">
			<p>
				<strong><?php esc_html_e( 'Vakanssi: your open-positions page is missing its listing.', 'vakanssi' ); ?></strong>
				<?php
				printf(
					static::theme_layout_chosen()
						/* translators: %s: current WordPress version. */
						? esc_html__( 'You are running a block theme on WordPress %s. Vakanssi can only supply its own templates to a block theme on WordPress 6.7 or later, so that URL shows your theme\'s generic post list instead: no search, no filters, no sort. Closed roles are still hidden.', 'vakanssi' )
						/* translators: %s: current WordPress version. */
						: esc_html__( 'You are running a block theme on WordPress %s. Vakanssi can only supply its own templates to a block theme on WordPress 6.7 or later, so that URL shows your theme\'s generic post list instead: no search, no filters, no sort. Closed roles are still hidden. Job pages keep their details and application form, but lose the Vakanssi wrapper classes.', 'vakanssi' ),
					esc_html( get_bloginfo( 'version' ) )
				);
				?>
			</p>
			<p>
				<?php
				if ( static::theme_layout_chosen() ) {
					esc_html_e( 'Updating WordPress to 6.7 or later fixes this. A careers page fixes it on any version: a page holding the Job Listings block renders the listing in full on any WordPress version and any theme.', 'vakanssi' );
				} else {
					esc_html_e( 'Updating WordPress to 6.7 or later fixes both. A careers page fixes the listing on any version: a page holding the Job Listings block renders it in full on any WordPress version and any theme.', 'vakanssi' );
				}
				?>
			</p>
			<p>
				<a class="button button-primary" href="<?php echo esc_url( self::settings_url() ); ?>">
					<?php esc_html_e( 'Open Jobs and Careers settings', 'vakanssi' ); ?>
				</a>
				<a class="button" href="<?php echo esc_url( $dismiss_url ); ?>">
					<?php esc_html_e( 'Dismiss', 'vakanssi' ); ?>
				</a>
			</p>
		</div>
		<?php
	}

	/**
	 * The notice for a site in page mode: the listing is fine, job pages are not.
	 *
	 * @param string $dismiss_url Nonced dismiss link.
	 * @return void
	 */
	private function job_pages_notice( $dismiss_url ) {
		?>
		<div class="notice notice-warning">
			<p>
				<strong><?php esc_html_e( 'Vakanssi: job pages use your theme\'s post layout.', 'vakanssi' ); ?></strong>
				<?php
				printf(
					/* translators: %s: current WordPress version. */
					esc_html__( 'With a block theme on WordPress %s, job pages show your theme\'s standard post layout instead of the Vakanssi job layout; the job details and the application form still work. Update WordPress to 6.7 or later to get the Vakanssi layout.', 'vakanssi' ),
					esc_html( get_bloginfo( 'version' ) )
				);
				?>
			</p>
			<p>
				<?php if ( current_user_can( 'update_core' ) ) : ?>
					<a class="button button-primary" href="<?php echo esc_url( self_admin_url( 'update-core.php' ) ); ?>">
						<?php esc_html_e( 'Go to WordPress Updates', 'vakanssi' ); ?>
					</a>
				<?php endif; ?>
				<a class="button" href="<?php echo esc_url( $dismiss_url ); ?>">
					<?php esc_html_e( 'Dismiss', 'vakanssi' ); ?>
				</a>
			</p>
		</div>
		<?php
	}

	/**
	 * Record a dismissal against the current user.
	 *
	 * Per user rather than per site: on a multi-author site the person who
	 * dismissed it is not necessarily the person who will fix it.
	 *
	 * @return void
	 */
	public function maybe_dismiss() {
		foreach ( array( self::DISMISS_ARG, self::DISMISS_PAGES_ARG ) as $arg ) {
			if ( ! isset( $_GET[ $arg ] ) ) {
				continue;
			}
			if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
				return;
			}
			check_admin_referer( $arg );

			// Each key written through its constant, so the uninstall
			// inventory test can see both.
			if ( self::DISMISS_ARG === $arg ) {
				update_user_meta( get_current_user_id(), self::DISMISSED_META, 1 );
			} else {
				update_user_meta( get_current_user_id(), self::DISMISSED_PAGES_META, 1 );
			}

			wp_safe_redirect( remove_query_arg( array( $arg, '_wpnonce' ) ) );
			exit;
		}
	}
}
