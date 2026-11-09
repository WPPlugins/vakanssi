<?php
/**
 * Procedural helper functions (global, `vakanssi_` prefixed).
 *
 * These are deliberately thin wrappers around the object-oriented core so that
 * templates, extensions, and the bootstrap have a stable, convenient surface.
 *
 * @package Vakanssi
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Access the plugin singleton (and, through it, the service container).
 *
 * @return \Vakanssi\Core\Plugin
 */
function vakanssi() {
	return \Vakanssi\Core\Plugin::instance();
}

/**
 * Whether the current host meets the minimum PHP/WP requirements.
 *
 * @return bool
 */
function vakanssi_environment_supported() {
	global $wp_version;

	$php_ok = version_compare( PHP_VERSION, VAKANSSI_MIN_PHP, '>=' );
	$wp_ok  = isset( $wp_version ) ? version_compare( $wp_version, VAKANSSI_MIN_WP, '>=' ) : true;

	return $php_ok && $wp_ok;
}

/**
 * Render the admin notice shown when the environment is unsupported.
 *
 * @return void
 */
function vakanssi_environment_notice() {
	if ( ! current_user_can( 'activate_plugins' ) ) {
		return;
	}

	printf(
		'<div class="notice notice-error"><p>%s</p></div>',
		esc_html(
			sprintf(
				/* translators: 1: required PHP version, 2: required WordPress version. */
				__( 'Vakanssi is inactive: it requires PHP %1$s+ and WordPress %2$s+.', 'vakanssi' ),
				VAKANSSI_MIN_PHP,
				VAKANSSI_MIN_WP
			)
		)
	);
}

/**
 * Resolve a logical table name to its full, prefixed database table name.
 *
 * Example: `vakanssi_table( 'applications' )` => `wp_vakanssi_applications`.
 *
 * The name is always $wpdb->prefix plus the literal 'vakanssi_' plus a logical
 * name from {@see \Vakanssi\Database\Schema::known_table_names()}; no request
 * data reaches it. Callers bind the result as an identifier with `prepare()`'s
 * `%i` placeholder. The assertion below is belt and braces: `%i` is what makes
 * this safe, this is what makes it obviously safe.
 *
 * Asserted against `known_table_names()`, not the filtered `table_names()`:
 * code that deletes by table name legitimately asks for extra table names (to
 * clear data an earlier copy of the plugin left behind), so a check against the
 * filtered list would flag that legitimate call as unknown.
 *
 * @param string $name Logical table name (without prefix), or '' for the bare
 *                     prefix (e.g. `Migrator::drop_all()`'s `SHOW TABLES LIKE`).
 * @return string Fully-qualified table name.
 */
function vakanssi_table( $name ) {
	global $wpdb;

	// class_exists guard: belt-and-braces against a future early-bootstrap
	// path calling this before the autoloader registers. A missing class
	// must degrade to skipping the assertion, never fatal.
	if ( '' !== $name && class_exists( '\Vakanssi\Database\Schema' ) ) {
		$known = \Vakanssi\Database\Schema::known_table_names();
		if ( ! in_array( $name, $known, true ) ) {
			_doing_it_wrong(
				'vakanssi_table',
				esc_html( 'Unknown Vakanssi table name: ' . $name ),
				'0.37.4'
			);
		}
	}

	return $wpdb->prefix . 'vakanssi_' . $name;
}

/**
 * Build the name for a MySQL advisory lock (`GET_LOCK`).
 *
 * **MySQL named locks are global to the SERVER, not scoped to the database.**
 * `$wpdb->prefix` alone therefore does not separate two WordPress installs
 * that share one MySQL server and happen to use the same table prefix, which
 * is the normal case on shared hosting and is always true of our own phpunit
 * runs (the test library pins `wptests_`). Two such installs silently block
 * each other's background batches, email resends and interview scheduling: the loser takes the `GET_LOCK` refusal
 * branch and does nothing.
 *
 * Mixing the database name into the hash scopes the lock to one install.
 * Names are capped at 64 characters by MySQL 5.7.5+; the longest key here
 * leaves ample room.
 *
 * A lock that must exclude every site of a network (one cleanup for the whole
 * network, not one per site) passes the network's `$wpdb->base_prefix` as
 * $prefix: the default, `$wpdb->prefix`, differs per site.
 *
 * @param string      $key    Lock key, e.g. `merge` or `delivery_12`.
 * @param string|null $prefix Table prefix the lock is scoped to; null uses
 *                            `$wpdb->prefix` (the current site's).
 * @return string Fully-scoped lock name.
 */
function vakanssi_lock_name( $key, $prefix = null ) {
	global $wpdb;

	// wpdb::$dbname is protected and set only by wpdb's own constructor; a
	// db.php drop-in (HyperDB, LudicrousDB) may leave it unset, which would
	// collapse the scope back to the prefix; DB_NAME is wp-config's own
	// constant (guarded anyway, so a config without it still gets a name).
	$dbname = ! empty( $wpdb->dbname ) ? (string) $wpdb->dbname : ( defined( 'DB_NAME' ) ? (string) DB_NAME : '' );

	$prefix = null === $prefix ? (string) $wpdb->prefix : (string) $prefix;

	return 'vk_' . substr( md5( $dbname . '|' . $prefix ), 0, 12 ) . '_' . $key;
}

/**
 * Namespaced option getter.
 *
 * All plugin options live under the `vakanssi_` prefix to avoid collisions and
 * keep uninstall cleanup simple.
 *
 * @param string $key     Option key without the `vakanssi_` prefix.
 * @param mixed  $default Default value when the option is absent.
 * @return mixed
 */
function vakanssi_option( $key, $default = false ) {
	return get_option( 'vakanssi_' . $key, $default );
}

/**
 * Read a single value from the `vakanssi_settings` option array.
 *
 * The plugin's admin Settings screen stores its fields in one array option
 * (unlike the discrete `vakanssi_*` options accessed via {@see vakanssi_option()}).
 *
 * @param string $key     Setting key within the array.
 * @param mixed  $default Default when the key is absent.
 * @return mixed
 */
function vakanssi_setting( $key, $default = false ) {
	$settings = get_option( 'vakanssi_settings', array() );

	return is_array( $settings ) && array_key_exists( $key, $settings ) ? $settings[ $key ] : $default;
}

/**
 * Namespaced option setter.
 *
 * @param string $key      Option key without the `vakanssi_` prefix.
 * @param mixed  $value    Value to store.
 * @param bool   $autoload Whether to autoload the option. Defaults to false
 *                         to keep the autoloaded-options footprint small.
 * @return bool
 */
function vakanssi_update_option( $key, $value, $autoload = false ) {
	return update_option( 'vakanssi_' . $key, $value, $autoload );
}

/**
 * Whether a feature module is currently active (toggle + gate + deps).
 *
 * The guard a CALL SITE uses when it reaches into another module's surface
 * but must keep working without it. Preferred over declaring the reference
 * in `dependencies()`: the registry refuses to boot a module whose declared
 * dependency is inactive, so a declaration turns "one feature off" into
 * "everything downstream off" — and a mutual pair of declarations is a
 * cycle, which disables BOTH.
 *
 * **Fails open on purpose.** When the plugin singleton or the `modules`
 * service is not resolvable — the WP-free unit bootstrap, a
 * `register_activation_hook` context, anything running before
 * `Plugin::boot()` — this returns true, so a guard added here can never
 * silently switch a feature off because of boot ordering. Absence of an
 * answer is not evidence the module is disabled.
 *
 * @param string $id Module id, e.g. `email`, `intake`, `pipeline`.
 * @return bool
 */
function vakanssi_module_active( $id ) {
	if ( ! class_exists( '\Vakanssi\Core\Plugin' ) ) {
		return true;
	}

	$container = \Vakanssi\Core\Plugin::instance()->container();
	if ( ! $container instanceof \Vakanssi\Core\Container || ! $container->has( 'modules' ) ) {
		return true;
	}

	$modules = $container->get( 'modules' );
	if ( ! is_object( $modules ) || ! method_exists( $modules, 'is_active' ) ) {
		return true;
	}

	return (bool) $modules->is_active( (string) $id );
}

/**
 * The date format for Vakanssi's human-facing dates.
 *
 * Defaults to WordPress's own Settings → General date format, and is
 * filterable so a site can present Vakanssi dates differently without
 * changing the global setting.
 *
 * @return string A PHP/WordPress date-format string.
 */
function vakanssi_date_format() {
	/**
	 * Filter the date format used for Vakanssi's human-facing dates.
	 *
	 * @param string $format Default: the WordPress `date_format` option.
	 */
	$format = (string) get_option( 'date_format' );

	return \Vakanssi\Support\FilteredString::of( 'vakanssi/date_format', apply_filters( 'vakanssi/date_format', $format ), $format );
}

/**
 * The site's own time format (Settings → General → Time Format), for a time
 * printed next to a date Vakanssi formats itself. 'g:i a' only when the option
 * is empty, so a time is never dropped.
 *
 * @return string A PHP/WordPress date-format string.
 */
function vakanssi_time_format() {
	$format = (string) get_option( 'time_format' );

	return '' !== trim( $format ) ? $format : 'g:i a';
}

/**
 * The date-and-time format for Vakanssi's human-facing timestamps.
 *
 * Defaults to the (filtered) Vakanssi date format plus WordPress's own time
 * format, and is independently filterable.
 *
 * @return string A PHP/WordPress date-format string.
 */
function vakanssi_datetime_format() {
	$default = trim( vakanssi_date_format() . ' · ' . (string) get_option( 'time_format' ) );

	/**
	 * Filter the date-and-time format used for Vakanssi's human-facing timestamps.
	 *
	 * @param string $format Default: the Vakanssi date format + WordPress `time_format`.
	 */
	return \Vakanssi\Support\FilteredString::of( 'vakanssi/datetime_format', apply_filters( 'vakanssi/datetime_format', $default ), $default );
}

/**
 * A stored UTC datetime as a date in the site's time zone, ready to print.
 *
 * Admin screens built in the browser show dates from this, sent in their
 * REST payloads, rather than formatting the raw UTC value themselves: a
 * browser only knows its own time zone, so an application stored at 21:30
 * UTC read as the next day in a browser at +07 while the printed sheet, in
 * the site's zone, showed the day before.
 *
 * @param string $mysql_utc A `Y-m-d H:i:s` value in UTC, as the plugin stores it.
 * @param string $format    Date format. Default: {@see vakanssi_date_format()}.
 * @return string The formatted date, or '' when there is no usable value.
 */
function vakanssi_site_date( $mysql_utc, $format = '' ) {
	$mysql_utc = trim( (string) $mysql_utc );
	if ( '' === $mysql_utc || 0 === strpos( $mysql_utc, '0000-00-00' ) ) {
		return '';
	}

	$ts = strtotime( $mysql_utc . ' UTC' );
	if ( false === $ts ) {
		return '';
	}

	return (string) wp_date( '' === (string) $format ? vakanssi_date_format() : (string) $format, $ts );
}

/**
 * URL of a page on the public docs site.
 *
 * @param string $path Docs path relative to the site root, with an optional
 *                     `#fragment` targeting a section heading — e.g.
 *                     'security/server-compatibility' or
 *                     'admin/settings#application-form'. Empty for the
 *                     docs home page. `bin/check-docs-links.php` verifies
 *                     every literal path used in the plugin against the
 *                     docs site's real pages and heading anchors.
 * @return string
 */
function vakanssi_docs_url( $path = '' ) {
	$path   = (string) $path;
	$anchor = '';
	if ( false !== strpos( $path, '#' ) ) {
		list( $path, $anchor ) = explode( '#', $path, 2 );
		$anchor                = sanitize_key( $anchor );
	}

	// Keep every non-empty sanitized segment — a plain array_filter()
	// would also drop a legitimate '0' segment.
	$segments = array_filter(
		array_map( 'sanitize_key', explode( '/', $path ) ),
		static function ( $segment ) {
			return '' !== $segment;
		}
	);

	// The docs site serves every page with a trailing slash.
	$url = 'https://docs.vakanssi.com/';
	if ( array() !== $segments ) {
		$url .= implode( '/', $segments ) . '/';
	}

	// The filter sees the page URL only; the fragment is appended after,
	// so a callback appending a query string can never land it inside the
	// fragment. Callbacks that care about the section get $anchor as-is.
	$url = \Vakanssi\Support\FilteredString::of( 'vakanssi/docs_url', apply_filters( 'vakanssi/docs_url', $url, $path, $anchor ), $url );
	if ( '' !== $anchor ) {
		$url .= '#' . $anchor;
	}

	return $url;
}
