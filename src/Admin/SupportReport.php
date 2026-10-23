<?php
/**
 * Support-report collector.
 *
 * Assembles a plain-text snapshot of the site environment and Vakanssi's own
 * state so a user can copy or download it and send it to support. This is the
 * single source of truth behind the "Support report" card on Settings → Status.
 *
 * Two hard rules, enforced by SupportReportTest:
 *  - No candidate PII. Everything about candidate data is a *count*, never a
 *    name, email, or file.
 *  - No secrets. Tokens, API keys, passwords and other credentials are never
 *    emitted.
 *
 * Everything is gathered defensively ({@see safe()}) — a support report is most
 * needed exactly when the install is half-broken, so one failing probe must not
 * take the whole report down.
 *
 * @package Vakanssi\Admin
 */

namespace Vakanssi\Admin;

use Vakanssi\Database\Schema;
use Vakanssi\Database\Repositories\EmailRepository;
use Vakanssi\Modules\Jobs\ExpiryPurge;
use Vakanssi\Modules\Jobs\JobPostType;
use Vakanssi\Modules\Jobs\PermalinkBase;
use Vakanssi\Modules\Privacy\PrivacyModule;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Builds the copy/download support report.
 */
final class SupportReport {

	/**
	 * Placeholder for a value that is not configured.
	 */
	const NOT_SET = '(not set)';

	/**
	 * Ordered report sections: `[ 'Title' => [ 'Label' => 'value', ... ] ]`.
	 *
	 * @return array<string, array<string, string>>
	 */
	public function sections() {
		return array(
			__( 'Vakanssi', 'vakanssi' )               => $this->vakanssi_section(),
			__( 'Environment', 'vakanssi' )            => $this->environment_section(),
			__( 'Database', 'vakanssi' )               => $this->database_section(),
			__( 'Storage & files', 'vakanssi' )        => $this->storage_section(),
			__( 'Jobs & careers', 'vakanssi' )         => $this->jobs_section(),
			__( 'Email', 'vakanssi' )                  => $this->email_section(),
			$this->maintenance_title()                 => $this->maintenance_section(),
			__( 'Active plugins & theme', 'vakanssi' ) => $this->plugins_section(),
		);
	}

	/**
	 * Render the whole report as a plain-text block, suitable for a textarea,
	 * clipboard, or a downloaded .txt file.
	 *
	 * @return string
	 */
	public function to_text() {
		$host  = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$lines = array();

		$lines[] = sprintf(
			/* translators: 1: site host, 2: UTC timestamp. */
			__( 'Vakanssi support report: %1$s, %2$s UTC', 'vakanssi' ),
			'' !== $host ? $host : home_url(),
			gmdate( 'Y-m-d H:i:s' )
		);
		$lines[] = str_repeat( '=', 60 );

		foreach ( $this->sections() as $title => $rows ) {
			$lines[] = '';
			$lines[] = '## ' . $title;
			foreach ( $rows as $label => $value ) {
				$lines[] = $label . ': ' . $value;
			}
		}

		$lines[] = '';
		return implode( "\n", $lines ) . "\n";
	}

	/**
	 * Vakanssi version, schema, and enabled modules.
	 *
	 * @return array<string, string>
	 */
	private function vakanssi_section() {
		$rows = array();

		$rows[ __( 'Plugin version', 'vakanssi' ) ]    = VAKANSSI_VERSION;
		$rows[ __( 'Installed version', 'vakanssi' ) ] = $this->str( vakanssi_option( 'version', '' ) );
		$rows[ __( 'Schema version', 'vakanssi' ) ]    = sprintf(
			/* translators: 1: schema version the code expects, 2: schema version stored in the database. */
			__( 'code %1$s / db %2$s', 'vakanssi' ),
			Schema::VERSION,
			$this->str( vakanssi_option( 'schema_version', '' ) )
		);
		$rows[ __( 'Roles version', 'vakanssi' ) ] = $this->str( vakanssi_option( 'roles_version', '' ) );
		// Stored by the activator as a MySQL UTC datetime string, not a timestamp.
		$rows[ __( 'Installed at', 'vakanssi' ) ] = $this->str( vakanssi_option( 'installed_at', '' ) );
		$rows[ __( 'Onboarded', 'vakanssi' ) ]    = $this->bool( (bool) vakanssi_option( 'onboarded', false ) );

		$rows[ __( 'Enabled modules', 'vakanssi' ) ] = $this->safe(
			function () {
				// The modules that booted in this request, not the stored
				// toggles: those list only modules someone switched (a fresh
				// site has none, so this said "(not set)"), and can name an id
				// that is off because a dependency is off, or that no longer
				// exists. Module ids only, never settings.
				$registry = vakanssi()->get( 'modules' );
				$on       = $registry ? $registry->booted() : array();
				return array() === $on ? __( 'none', 'vakanssi' ) : implode( ', ', array_map( 'strval', $on ) );
			}
		);

		return $rows;
	}

	/**
	 * WordPress + server environment.
	 *
	 * @return array<string, string>
	 */
	private function environment_section() {
		global $wpdb, $wp_version;

		$rows = array();

		$rows[ __( 'WordPress version', 'vakanssi' ) ]     = $this->str( $wp_version );
		$rows[ __( 'PHP version', 'vakanssi' ) ]           = PHP_VERSION;
		$rows[ __( 'Database version', 'vakanssi' ) ]      = $this->safe(
			static function () use ( $wpdb ) {
				return (string) $wpdb->db_version();
			}
		);
		$rows[ __( 'Web server', 'vakanssi' ) ]            = $this->str( isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) : '' );
		$rows[ __( 'Operating system', 'vakanssi' ) ]      = PHP_OS;
		$rows[ __( 'Locale', 'vakanssi' ) ]                = get_locale();
		$rows[ __( 'Multisite', 'vakanssi' ) ]             = $this->bool( is_multisite() );
		$rows[ __( 'PHP memory limit', 'vakanssi' ) ]      = $this->str( ini_get( 'memory_limit' ) );
		$rows[ __( 'WP memory limit', 'vakanssi' ) ]       = defined( 'WP_MEMORY_LIMIT' ) ? (string) WP_MEMORY_LIMIT : self::NOT_SET;
		$rows[ __( 'Max execution time', 'vakanssi' ) ]    = $this->str( ini_get( 'max_execution_time' ) );
		$rows[ __( 'Upload max filesize', 'vakanssi' ) ]   = $this->str( ini_get( 'upload_max_filesize' ) );
		$rows[ __( 'Post max size', 'vakanssi' ) ]         = $this->str( ini_get( 'post_max_size' ) );
		$rows[ __( 'WP_DEBUG', 'vakanssi' ) ]              = $this->bool( defined( 'WP_DEBUG' ) && WP_DEBUG );
		$rows[ __( 'WP_DEBUG_LOG', 'vakanssi' ) ]          = $this->bool( defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG );
		$rows[ __( 'External object cache', 'vakanssi' ) ] = $this->bool( wp_using_ext_object_cache() );
		$rows[ __( 'WP-Cron disabled', 'vakanssi' ) ]      = $this->bool( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON );
		$rows[ __( 'Outbound HTTP blocked', 'vakanssi' ) ] = $this->bool( defined( 'WP_HTTP_BLOCK_EXTERNAL' ) && WP_HTTP_BLOCK_EXTERNAL );

		return $rows;
	}

	/**
	 * Per-table existence + row counts, and index/migration health.
	 *
	 * @return array<string, string>
	 */
	private function database_section() {
		global $wpdb;

		$rows = array();

		foreach ( Schema::table_names() as $name ) {
			$rows[ $name ] = $this->safe(
				static function () use ( $wpdb, $name ) {
					$table = $wpdb->prefix . 'vakanssi_' . $name;
					$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- SHOW TABLES for one custom table in the support report; no WordPress API reports whether a table exists, and a diagnostic must read the live schema, not a cache.
					if ( null === $found ) {
						return __( 'MISSING', 'vakanssi' );
					}
					// Fixed whitelist of table names, bound as an identifier via %i.
					$count = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- row count of a custom table in the support report; no WordPress API reads plugin tables, and a diagnostic must read the live table, not a cache.
					return sprintf(
						/* translators: %d: number of rows. */
						_n( '%d row', '%d rows', $count, 'vakanssi' ),
						$count
					);
				}
			);
		}

		$rows[ __( 'All tables present', 'vakanssi' ) ]     = $this->safe(
			static function () {
				return vakanssi()->get( 'migrator' )->all_tables_exist() ? __( 'yes', 'vakanssi' ) : __( 'no', 'vakanssi' );
			}
		);
		$rows[ __( 'Unique indexes present', 'vakanssi' ) ] = $this->safe(
			static function () {
				return vakanssi()->get( 'migrator' )->unique_indexes_exist() ? __( 'yes', 'vakanssi' ) : __( 'no', 'vakanssi' );
			}
		);
		$rows[ __( 'All tables InnoDB', 'vakanssi' ) ]      = $this->safe(
			static function () {
				return vakanssi()->get( 'migrator' )->all_tables_innodb() ? __( 'yes', 'vakanssi' ) : __( 'no', 'vakanssi' );
			}
		);
		$rows[ __( 'Published jobs', 'vakanssi' ) ]         = $this->safe(
			static function () {
				$counts = wp_count_posts( JobPostType::POST_TYPE );
				return (string) ( isset( $counts->publish ) ? (int) $counts->publish : 0 );
			}
		);

		return $rows;
	}

	/**
	 * Candidate-file protection + CV upload configuration.
	 *
	 * @return array<string, string>
	 */
	private function storage_section() {
		$rows = array();

		$rows[ __( 'Stored outside web root', 'vakanssi' ) ]            = $this->safe(
			function () {
				return $this->bool( (bool) vakanssi()->get( 'storage' )->is_outside_web_root() );
			}
		);
		$rows[ __( 'Direct download blocked (verified)', 'vakanssi' ) ] = $this->safe(
			function () {
				// The raw three-value state, not a yes/no: a support report
				// exists to say what actually happened, and "we never got an
				// answer" is the most useful thing to know when a site reports
				// candidate files going missing or being readable.
				return vakanssi()->get( 'storage' )->verification_state();
			}
		);
		$rows[ __( 'Last verified', 'vakanssi' ) ]                      = $this->safe(
			function () {
				$ts = (int) vakanssi_option( 'storage_verified_at', 0 );
				return $ts ? gmdate( 'Y-m-d H:i', $ts ) : self::NOT_SET;
			}
		);
		$rows[ __( 'Custom storage dir', 'vakanssi' ) ]                 = $this->bool( defined( 'VAKANSSI_STORAGE_DIR' ) );
		// Yes or no only: the path itself is not in the report.
		$rows[ __( 'Storage path valid', 'vakanssi' ) ] = $this->safe(
			function () {
				return $this->bool( (bool) vakanssi()->get( 'storage' )->has_valid_location() );
			}
		);

		$server = min( wp_convert_hr_to_bytes( (string) ini_get( 'upload_max_filesize' ) ), wp_convert_hr_to_bytes( (string) ini_get( 'post_max_size' ) ) );
		$mb     = (int) vakanssi_setting( 'cv_max_upload_mb', 5 );
		$rows[ __( 'CV size limit (setting)', 'vakanssi' ) ] = sprintf(
			/* translators: %d: megabytes. */
			__( '%d MB', 'vakanssi' ),
			$mb
		);
		$rows[ __( 'Server allows CV limit', 'vakanssi' ) ] = $this->bool( $server >= $mb * MB_IN_BYTES );

		$types                                        = vakanssi_setting( 'cv_file_types', '' );
		$rows[ __( 'Allowed CV types', 'vakanssi' ) ] = is_array( $types ) ? implode( ', ', array_map( 'strval', $types ) ) : $this->str( $types );

		return $rows;
	}

	/**
	 * Careers page + job-link routing.
	 *
	 * @return array<string, string>
	 */
	private function jobs_section() {
		$rows = array();

		$page_id = (int) get_option( 'vakanssi_careers_page_id', 0 );
		if ( $page_id > 0 ) {
			$status                                   = get_post_status( $page_id );
			$rows[ __( 'Careers page', 'vakanssi' ) ] = sprintf(
				/* translators: 1: page ID, 2: post status (e.g. publish). */
				__( 'ID %1$d (%2$s)', 'vakanssi' ),
				$page_id,
				$status ? (string) $status : __( 'missing', 'vakanssi' )
			);
		} else {
			$rows[ __( 'Careers page', 'vakanssi' ) ] = self::NOT_SET;
		}

		$rows[ __( 'Job URL base', 'vakanssi' ) ]       = $this->safe(
			static function () {
				return '/' . PermalinkBase::base() . '/';
			}
		);
		$rows[ __( 'Job-link conflicts', 'vakanssi' ) ] = $this->safe(
			static function () {
				$conflicts = PermalinkBase::conflicts();
				if ( array() === $conflicts ) {
					return __( 'none', 'vakanssi' );
				}
				return implode( ', ', wp_list_pluck( $conflicts, 'label' ) );
			}
		);

		return $rows;
	}

	/**
	 * Sender identity + recent delivery failures. The from-address is the site's
	 * own sending identity (useful for deliverability debugging), not candidate
	 * PII. No candidate address is ever included.
	 *
	 * @return array<string, string>
	 */
	private function email_section() {
		$rows     = array();
		$settings = get_option( 'vakanssi_email_settings', array() );
		$settings = is_array( $settings ) ? $settings : array();

		$rows[ __( 'From address', 'vakanssi' ) ]       = $this->str( isset( $settings['from_email'] ) ? $settings['from_email'] : '' );
		$rows[ __( 'From name', 'vakanssi' ) ]          = $this->str( isset( $settings['from_name'] ) ? $settings['from_name'] : '' );
		$rows[ __( 'Notify address set', 'vakanssi' ) ] = $this->bool( ! empty( $settings['notify_email'] ) );

		// Split for the same reason Site Health splits them: a refused send and a
		// send cut short by a dying request are different problems with different
		// fixes, and one number told support the wrong story about both.
		$rows[ __( 'Failed sends (last 7 days)', 'vakanssi' ) ]    = $this->safe(
			static function () {
				return (string) ( new EmailRepository() )->count_failed_since( gmdate( 'Y-m-d H:i:s', time() - WEEK_IN_SECONDS ) );
			}
		);
		$rows[ __( 'Sends cut short (last 7 days)', 'vakanssi' ) ] = $this->safe(
			static function () {
				return (string) ( new EmailRepository() )->count_abandoned_since( gmdate( 'Y-m-d H:i:s', time() - WEEK_IN_SECONDS ) );
			}
		);
		$rows[ __( 'SMTP/mailer plugin', 'vakanssi' ) ]            = $this->safe(
			function () {
				return $this->detect_mailer_plugin();
			}
		);

		return $rows;
	}

	/**
	 * The title of the cron and maintenance section.
	 *
	 * @return string
	 */
	public function maintenance_title() {
		$title = __( 'Cron & maintenance', 'vakanssi' );
		return $title;
	}

	/**
	 * Cron freshness and proxy mode.
	 *
	 * @return array<string, string>
	 */
	private function maintenance_section() {
		$rows = array();

		$rows[ __( 'Retention purge', 'vakanssi' ) ] = $this->cron_line( PrivacyModule::CRON_HOOK, 'cron_last_purge' );

		// A stalled expiry sweep is what leaves a closed role indexed, listed and
		// still taking applications, so it belongs here with the other cron rows.
		$rows[ __( 'Job expiry sweep', 'vakanssi' ) ] = $this->cron_line( ExpiryPurge::CRON_HOOK, ExpiryPurge::LAST_RUN_OPTION );

		$rows[ __( 'Visitor IP source', 'vakanssi' ) ] = $this->str( vakanssi_setting( 'proxy_mode', 'off' ) );

		return $rows;
	}

	/**
	 * Active theme + active plugins (name + version) — the prime conflict signal.
	 * Contains no secrets.
	 *
	 * @return array<string, string>
	 */
	private function plugins_section() {
		$rows = array();

		$rows[ __( 'Active theme', 'vakanssi' ) ] = $this->safe(
			static function () {
				$theme = wp_get_theme();
				return $theme->get( 'Name' ) . ' ' . $theme->get( 'Version' );
			}
		);

		$rows[ __( 'Must-use plugins', 'vakanssi' ) ] = $this->safe(
			static function () {
				if ( ! function_exists( 'get_mu_plugins' ) ) {
					// Canonical WP idiom for loading get_mu_plugins(); admin_url() returns a URL, not a filesystem path.
					require_once ABSPATH . 'wp-admin/includes/plugin.php';
				}
				return (string) count( get_mu_plugins() );
			}
		);

		$rows[ __( 'Active plugins', 'vakanssi' ) ] = $this->safe(
			static function () {
				if ( ! function_exists( 'get_plugins' ) ) {
					// Canonical WP idiom for loading get_plugins(); admin_url() returns a URL, not a filesystem path.
					require_once ABSPATH . 'wp-admin/includes/plugin.php';
				}
				$all    = get_plugins();
				$active = (array) get_option( 'active_plugins', array() );
				if ( is_multisite() ) {
					$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
				}
				$lines = array();
				foreach ( $active as $file ) {
					if ( isset( $all[ $file ] ) ) {
						$lines[] = $all[ $file ]['Name'] . ' ' . $all[ $file ]['Version'];
					} else {
						$lines[] = (string) $file;
					}
				}
				return array() === $lines ? __( 'none', 'vakanssi' ) : "\n  - " . implode( "\n  - ", $lines );
			}
		);

		return $rows;
	}

	/**
	 * One cron row: whether it's scheduled and when it last ran.
	 *
	 * @param string $hook        Cron hook name.
	 * @param string $last_option Option key (without the `vakanssi_` prefix) holding the last-run timestamp.
	 * @return string
	 */
	private function cron_line( $hook, $last_option ) {
		return $this->safe(
			function () use ( $hook, $last_option ) {
				$next = wp_next_scheduled( $hook );
				$last = (int) vakanssi_option( $last_option, 0 );

				$next_txt = $next ? gmdate( 'Y-m-d H:i', $next ) : __( 'not scheduled', 'vakanssi' );
				$last_txt = $last ? gmdate( 'Y-m-d H:i', $last ) : __( 'never', 'vakanssi' );

				return sprintf(
					/* translators: 1: next-run time, 2: last-run time. */
					__( 'next %1$s, last ran %2$s', 'vakanssi' ),
					$next_txt,
					$last_txt
				);
			}
		);
	}

	/**
	 * Best-effort detection of a known SMTP/API mailer plugin among active plugins.
	 *
	 * @return string
	 */
	private function detect_mailer_plugin() {
		$known  = array(
			'wp-mail-smtp'   => 'WP Mail SMTP',
			'fluent-smtp'    => 'FluentSMTP',
			'post-smtp'      => 'Post SMTP',
			'easy-wp-smtp'   => 'Easy WP SMTP',
			'wp-ses'         => 'WP Offload SES',
			'gmail-smtp'     => 'Gmail SMTP',
			'sendgrid-email' => 'SendGrid',
		);
		$active = (array) get_option( 'active_plugins', array() );
		foreach ( $active as $file ) {
			$slug = strtok( (string) $file, '/' );
			if ( isset( $known[ $slug ] ) ) {
				return $known[ $slug ];
			}
		}
		return __( 'none detected (PHP mail())', 'vakanssi' );
	}

	/**
	 * Run a probe, returning a safe placeholder if it throws — a support report
	 * must render even on a broken install.
	 *
	 * @param callable $fn Probe returning a string.
	 * @return string
	 */
	private function safe( callable $fn ) {
		try {
			$value = $fn();
			return '' === (string) $value ? self::NOT_SET : (string) $value;
		} catch ( \Throwable $e ) {
			return __( '(unavailable)', 'vakanssi' );
		}
	}

	/**
	 * Normalise a scalar to a display string, mapping empty to {@see NOT_SET}.
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	private function str( $value ) {
		$value = is_scalar( $value ) ? (string) $value : '';
		return '' === trim( $value ) ? self::NOT_SET : $value;
	}

	/**
	 * yes/no label.
	 *
	 * @param bool $value Flag.
	 * @return string
	 */
	private function bool( $value ) {
		return $value ? __( 'yes', 'vakanssi' ) : __( 'no', 'vakanssi' );
	}
}
