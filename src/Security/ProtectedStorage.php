<?php
/**
 * Host-agnostic protected file storage.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Security;

use Vakanssi\Support\WordPressDirs;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Manages the private directory where candidate CVs are stored.
 *
 * By default the directory is `uploads/vakanssi`, resolved at runtime
 * with wp_upload_dir(); a site owner may point storage elsewhere with
 * VAKANSSI_STORAGE_DIR in wp-config.php.
 *
 * Protection is layered:
 *   1. files are only ever served through an authenticated, capability-checked
 *      endpoint, so even a reachable file still needs authorisation;
 *   2. stored files get random 128-bit names and 0600 permissions, so there is
 *      no URL to guess and no listing to read;
 *   3. the folder carries an `.htaccess` (Apache) deny rule, `index.php` and
 *      `index.html` guards, and a generated Nginx rule;
 *   4. the plugin fetches the folder over HTTP to prove the deny rule actually
 *      works, and warns in Site Health and on its own screens when it does not.
 *
 * Two states are tracked separately: whether the guard files were written
 * ({@see OPTION}) and the measured outcome of the direct-HTTP-access check
 * ({@see HTTP_OPTION}) — the second is the one that actually matters.
 *
 * That second state has three values, not two ({@see verification_state()}).
 * "Could not measure" is its own answer and must never be reported as
 * protection: the check is the only thing standing between a misconfigured
 * Nginx and a directory full of candidate CVs, so every path that cannot
 * actually prove the files are blocked records {@see STATE_UNVERIFIED}.
 */
class ProtectedStorage {

	/**
	 * Directory name used for private storage: the plugin's slug, as the
	 * plugin directory asks of a folder a plugin creates in uploads.
	 */
	const SUBDIR = 'vakanssi';

	/**
	 * Option flag recording whether the guard files were written.
	 */
	const OPTION = 'storage_protected';

	/**
	 * Option recording the outcome of the direct-HTTP-access check. Holds one of
	 * {@see STATE_PROTECTED}, {@see STATE_EXPOSED} or {@see STATE_UNVERIFIED}.
	 *
	 * This is deliberately a three-value state, not a boolean. "We could not
	 * measure this" is a different fact from "we measured it and the files are
	 * blocked", and collapsing the two is how CVs came to be reported protected
	 * on servers that were serving them.
	 */
	const HTTP_OPTION = 'storage_http_verified';

	/**
	 * Direct HTTP access was measured and is blocked.
	 */
	const STATE_PROTECTED = 'protected';

	/**
	 * Direct HTTP access was measured and the files came back. The site owner
	 * must act: add the server rule, or move storage with VAKANSSI_STORAGE_DIR.
	 */
	const STATE_EXPOSED = 'exposed';

	/**
	 * The check could not be performed or did not complete: no public URL could
	 * be derived, or the loopback request failed. NOT a claim in either
	 * direction, and never to be treated as protection.
	 */
	const STATE_UNVERIFIED = 'unverified';

	/**
	 * Option recording when the HTTP verification last ran (Unix timestamp).
	 */
	const VERIFIED_AT_OPTION = 'storage_verified_at';

	/**
	 * How long a successful HTTP verification stays fresh. ensure() runs on
	 * every CV upload, and the verification is a blocking loopback request
	 * when storage sits inside the web root — so it must not run per upload.
	 */
	const VERIFY_TTL = DAY_IN_SECONDS;

	/**
	 * How long before an unverified/failed result is rechecked. Shorter than
	 * {@see VERIFY_TTL} so a transient network error or a just-fixed server
	 * rule does not leave the admin warning up for a whole day.
	 */
	const VERIFY_RETRY_TTL = 15 * MINUTE_IN_SECONDS;

	/**
	 * Ownership sentinel file written into directories we create. Its presence is
	 * required before any recursive deletion (e.g. uninstall purge).
	 *
	 * Deliberately NOT the HTTP probe target — see {@see PROBE_FILE}.
	 */
	const SENTINEL = '.vakanssi-storage';

	/**
	 * The generated Nginx reference snippet, and the file
	 * {@see verify_http_protection()} fetches to test direct access.
	 *
	 * It has to be a file whose name does NOT start with a dot. Stock Nginx
	 * ships `location ~ /\. { deny all; }`, which answers 403 for any dotfile
	 * regardless of whether our own rule is present — so probing {@see SENTINEL}
	 * proved only that Nginx blocks dotfiles, while every `<hex>.pdf` next to it
	 * was served 200. Our generated rule is path-prefix based
	 * (`location ^~ /wp-content/uploads/vakanssi/`), so it blocks this
	 * file too: a 200 here means the rule is genuinely absent.
	 *
	 * It is also already written into the directory by {@see ensure()} whenever
	 * a public URL exists, which is exactly when a probe is possible — so the
	 * check needs no file of its own to create and clean up on the anonymous CV
	 * upload path.
	 */
	const PROBE_FILE = 'nginx.conf.txt';

	/**
	 * A harmless file with a CV's extension, fetched alongside {@see PROBE_FILE}.
	 *
	 * Behind Nginx-in-front-of-Apache hosting, Nginx serves a list of static
	 * extensions itself and never reads `.htaccess`. If `.pdf` is on that list
	 * and `.txt` is not, the text probe reaches Apache, gets 403, and the folder
	 * reads as protected while every CV beside it is served. Fetching a `.pdf`
	 * too closes that gap. Not a CV: it holds no candidate data.
	 *
	 * Deliberately left at the host's default file mode, not narrowed to 0600
	 * like a CV: it must never be less readable than a CV beside it, so when
	 * file permissions are what blocks the canary, they block the CVs too. The
	 * looser mode can only err toward a warning, never toward a false
	 * "protected".
	 */
	const CANARY_FILE = 'vakanssi-probe.pdf';

	/**
	 * Every file {@see ensure()} writes into the storage directory besides the
	 * CVs themselves: the deny rule, the two index guards, the Nginx reference
	 * and the ownership sentinel. Code that counts or sizes stored CVs skips
	 * these.
	 */
	const GUARD_FILES = array( '.htaccess', 'index.php', 'index.html', self::PROBE_FILE, self::CANARY_FILE, self::SENTINEL );

	/**
	 * Directory-name prefix for a site's own storage inside {@see storage_root()}
	 * on multisite. The blog id is appended (`site-2`).
	 */
	const SITE_PREFIX = 'site-';

	/**
	 * Option remembering the VAKANSSI_STORAGE_DIR roots this site has used:
	 * `array( 'current' => string, 'previous' => string, 'site' => string )`,
	 * each root absolute and before any multisite segment, '' for none, and
	 * `site` the install it was recorded for ({@see install_identity()}).
	 * Written only when the constant's value changes
	 * ({@see track_custom_root()}), so a CV stored under the custom folder used
	 * before the current one can still be found ({@see previous_dirs()}). Read
	 * as untrusted input, and ignored on a copy of the site (a staging clone
	 * carries the option but must never reach the live site's folder).
	 */
	const ROOTS_OPTION = 'storage_roots';

	/**
	 * The most entries {@see previous_location_counts()} reads in one previous
	 * folder. It runs on Site Health and the Tools status card, so it must stay
	 * cheap on a folder holding thousands of CVs; past this it reports "more".
	 */
	const PREVIOUS_COUNT_LIMIT = 1000;

	/**
	 * Outcomes of {@see classify_dir()} and of a delete
	 * ({@see delete_storage()}'s `reason`, {@see purge_deleted_site_dir()}).
	 *
	 * - `absent`: the folder is proven not to exist.
	 * - `never_ours`: a link, an unsafe target, the current site's own folder
	 *   (when asked about another site's), or a readable folder without the
	 *   storage marker. Never deleted.
	 * - `ours`: proven to be the plugin's folder for that site.
	 * - `unknown`: none of the above could be proven.
	 * - `deleted` / `partial`: after a delete of an `ours` folder, nothing
	 *   left / something survived.
	 */
	const OUTCOME_ABSENT     = 'absent';
	const OUTCOME_NEVER_OURS = 'never_ours';
	const OUTCOME_OURS       = 'ours';
	const OUTCOME_UNKNOWN    = 'unknown';
	const OUTCOME_DELETED    = 'deleted';
	const OUTCOME_PARTIAL    = 'partial';

	/**
	 * Absolute path to the protected directory.
	 *
	 * @return string
	 */
	public function base_dir() {
		$dir = $this->storage_root();

		// On multisite every site gets its own subdirectory. Core already gives
		// each site its own uploads (`uploads/sites/<id>`), but a plugin can make
		// sites share one uploads directory, and a VAKANSSI_STORAGE_DIR constant
		// is one path for the whole network: without the segment, an uninstall
		// purge on ONE site would recursively delete EVERY site's CVs.
		//
		// Never onto a filesystem root: a VAKANSSI_STORAGE_DIR of `/` trims to
		// '' (and `C:\` to `C:`), and the segment would make it `/site-<id>`
		// (`C:/site-<id>`), a folder at the root that reads as a valid absolute
		// path. Left as it is, it is refused as on a single site.
		$segment = $this->site_segment();
		if ( '' !== $segment && ! self::is_filesystem_root( $dir ) ) {
			$dir = trailingslashit( $dir ) . $segment;
		}

		/**
		 * Filter the protected storage directory.
		 *
		 * On multisite this is the per-site directory, so a filter that returns a
		 * fixed path will make every site share it again: include the blog id if
		 * you override it there.
		 *
		 * @param string $dir Absolute directory path.
		 */
		return apply_filters( 'vakanssi/storage/base_dir', $dir );
	}

	/**
	 * The storage location before any multisite per-site segment is applied:
	 * the VAKANSSI_STORAGE_DIR constant when the site owner set one, otherwise
	 * the plugin's folder in uploads.
	 *
	 * Resolved on every request, never remembered, so a site that moves to
	 * another path or host keeps finding its files under its own uploads.
	 *
	 * @return string
	 */
	public function storage_root() {
		if ( $this->uses_custom_dir() ) {
			return untrailingslashit( $this->configured_dir() );
		}

		return $this->default_base_dir();
	}

	/**
	 * The raw VAKANSSI_STORAGE_DIR value, '' when the constant is not defined.
	 *
	 * The one place the constant is read, so a test can stand in for a
	 * wp-config.php value (a constant cannot be redefined inside one process).
	 *
	 * @return string
	 */
	protected function configured_dir() {
		return defined( 'VAKANSSI_STORAGE_DIR' ) ? (string) \VAKANSSI_STORAGE_DIR : '';
	}

	/**
	 * Whether a path names one fixed place on disk, as opposed to one that
	 * resolves against the process's working directory.
	 *
	 * A relative storage path is dangerous: WP-CLI resolves it against its own
	 * working directory and a web request against wp-admin/, so CVs landed
	 * inside the website where the web server could serve them. Core's
	 * path_is_absolute() is not used because it only knows `C:\` (not `C:/`),
	 * and because it reports a Windows drive path as absolute on any host, where
	 * on Linux or macOS `C:\cvs` is a relative file name that would be created in
	 * the working directory, the exact failure being closed.
	 *
	 * Accepted: a leading `/` everywhere; on Windows also `C:\` or `C:/` and the
	 * `\\server\share` and `//server/share` forms. Anything else, an empty
	 * value, a stream wrapper and a value with a NUL byte included, is not.
	 *
	 * @param string    $path    Path to test.
	 * @param bool|null $windows Treat the host as Windows. Null: decide from
	 *                           DIRECTORY_SEPARATOR (a parameter for tests).
	 * @return bool
	 */
	public static function is_absolute_path( $path, $windows = null ) {
		$path = (string) $path;
		if ( '' === $path || false !== strpos( $path, "\0" ) ) {
			return false;
		}
		if ( null === $windows ) {
			$windows = '\\' === DIRECTORY_SEPARATOR;
		}
		if ( '/' === $path[0] ) {
			return true;
		}
		if ( ! $windows ) {
			return false;
		}

		// UNC (`\\server\share`) and `C:\` / `C:/`.
		return 1 === preg_match( '#^(?:\\\\\\\\|[A-Za-z]:[\\\\/])#', $path );
	}

	/**
	 * Whether a path is a filesystem root and nothing more: `/` (or empty,
	 * which is what `/` trims to), a bare drive root (`C:`, `C:\`, `C:/`), or
	 * one of those spelt with `.` and `..` segments that resolve back to it
	 * (`/.`, `/tmp/..`, `C:\.`).
	 * A drive root is treated as one on any host: off Windows `C:` is not an
	 * absolute path anyway, so the answer changes nothing there.
	 *
	 * @param string $path Path to test.
	 * @return bool
	 */
	public static function is_filesystem_root( $path ) {
		$path  = (string) $path;
		$drive = '';
		if ( 1 === preg_match( '#^([A-Za-z]:)(.*)$#s', $path, $m ) ) {
			$drive = $m[1];
			$path  = $m[2];
		}

		// Resolve `.` and `..` the way the filesystem would, without touching
		// it: `/.`, `/./` and `/tmp/..` name the root as surely as `/` does.
		$depth = 0;
		foreach ( preg_split( '#[/\\\\]+#', $path ) as $segment ) {
			if ( '' === $segment || '.' === $segment ) {
				continue;
			}
			$depth = '..' === $segment ? max( 0, $depth - 1 ) : $depth + 1;
		}

		return 0 === $depth && ( '' !== $drive || '' === $path || 1 === preg_match( '#^[/\\\\]#', $path ) );
	}

	/**
	 * Whether this host takes Windows paths, as {@see is_absolute_path()}
	 * decides when it is not told. A seam so a test can stand in for one.
	 *
	 * @return bool
	 */
	protected function on_windows() {
		return '\\' === DIRECTORY_SEPARATOR;
	}

	/**
	 * Whether the storage location is usable at all: an absolute path (or, for
	 * the default folder only, a registered stream wrapper), after the
	 * `vakanssi/storage/base_dir` filter. A relative VAKANSSI_STORAGE_DIR is
	 * invalid storage: uploads fail closed instead of being written wherever the
	 * working directory happens to be, and nothing reports it as protected.
	 *
	 * @return bool
	 */
	public function has_valid_location() {
		$dir = (string) $this->base_dir();

		// The filesystem root itself is never a storage folder, however it is
		// spelt (`/.`, `/tmp/..`, `C:\.`): see is_filesystem_root().
		if ( self::is_absolute_path( $dir, $this->on_windows() ) ) {
			return ! self::is_filesystem_root( $dir );
		}

		// The default folder follows WordPress's own uploads location, which a
		// cloud-storage plugin may put behind a stream wrapper. A value the site
		// owner typed is never given that latitude.
		return ! $this->uses_custom_dir() && '' !== $dir && false === strpos( $dir, "\0" ) && wp_is_stream( $dir );
	}

	/**
	 * Whether the site owner pointed storage somewhere else with the
	 * VAKANSSI_STORAGE_DIR constant.
	 *
	 * @return bool
	 */
	private function uses_custom_dir() {
		return '' !== trim( $this->configured_dir() );
	}

	/**
	 * The effective (filtered) storage location with any multisite `site-<id>`
	 * segment removed.
	 *
	 * Derived from base_dir() rather than storage_root() so a
	 * `vakanssi/storage/base_dir` filter moves the network root's guards along
	 * with the live directory.
	 *
	 * @return string
	 */
	private function unsegmented_base_dir() {
		$dir = untrailingslashit( $this->base_dir() );

		if ( is_multisite() && preg_match( '#/' . preg_quote( self::SITE_PREFIX, '#' ) . '\d+$#', $dir ) ) {
			$dir = dirname( $dir );
		}

		return $dir;
	}

	/**
	 * The default storage directory: a folder named after the plugin inside this
	 * site's uploads directory, resolved at runtime with wp_upload_dir().
	 *
	 * @return string
	 */
	private function default_base_dir() {
		$uploads = wp_upload_dir();

		return trailingslashit( $uploads['basedir'] ) . self::SUBDIR;
	}

	/**
	 * The plain-text explanation of an invalid storage location, for Site
	 * Health, the Tools status card and the admin notice. Not escaped.
	 *
	 * Names the value the owner actually typed (the raw constant, not the
	 * filtered, per-site, slash-trimmed path), and, when a folder an earlier
	 * version created from a relative value still exists, where it is.
	 *
	 * @return string
	 */
	public function invalid_location_message() {
		if ( ! $this->uses_custom_dir() || $this->configured_value_usable() ) {
			// The constant is absent or fine, so a `vakanssi/storage/base_dir`
			// filter produced the unusable path: do not blame the constant.
			$returned = (string) $this->base_dir();
			if ( '' === trim( $returned ) ) {
				return __( 'The vakanssi/storage/base_dir filter returned an empty path, so Vakanssi will not store candidate files until it is changed.', 'vakanssi' );
			}

			return sprintf(
				/* translators: %s: the path the vakanssi/storage/base_dir filter returned. */
				__( 'The vakanssi/storage/base_dir filter returned %s, which is not an absolute path to a folder, so Vakanssi will not store candidate files until it is changed.', 'vakanssi' ),
				$returned
			);
		}

		$form = '\\' === DIRECTORY_SEPARATOR
			? __( 'one that starts with / or with a drive letter such as C:\\', 'vakanssi' )
			: __( 'one that starts with /', 'vakanssi' );

		$message = sprintf(
			/* translators: 1: what an absolute path starts with on this server, 2: the value of VAKANSSI_STORAGE_DIR as configured. */
			__( 'VAKANSSI_STORAGE_DIR must be an absolute path, %1$s. The current value (%2$s) is not an absolute path to a folder, so Vakanssi will not store candidate files until it is changed.', 'vakanssi' ),
			$form,
			$this->configured_dir()
		);

		$earlier = $this->earlier_relative_folders();
		if ( array() !== $earlier ) {
			$message .= ' ' . sprintf(
				/* translators: %s: comma-separated folder paths. */
				_n(
					'Earlier CVs were stored in %s. Move them into the new absolute folder, or delete them.',
					'Earlier CVs were stored in these folders: %s. Move them into the new absolute folder, or delete them.',
					count( $earlier ),
					'vakanssi'
				),
				implode( ', ', $earlier )
			);
		}

		return $message;
	}

	/**
	 * This site's own folder name inside a shared storage root on multisite
	 * (`site-2`), '' on a single site. A seam so a test can stand in for a
	 * network.
	 *
	 * @return string
	 */
	protected function site_segment() {
		return is_multisite() ? self::SITE_PREFIX . get_current_blog_id() : '';
	}

	/**
	 * Whether the VAKANSSI_STORAGE_DIR value itself names a usable folder: an
	 * absolute path that is more than the filesystem root.
	 *
	 * @return bool
	 */
	private function configured_value_usable() {
		$value = $this->configured_dir();

		return self::is_absolute_path( $value, $this->on_windows() ) && ! self::is_filesystem_root( $value );
	}

	/**
	 * Folders where an earlier version may have put CVs when the constant was a
	 * relative path: the value resolved against the places PHP runs from (a web
	 * request to wp-admin/, one to the site root, the current working directory
	 * such as WP-CLI's). Only a folder that exists AND carries this plugin's
	 * storage sentinel is named, so nothing unrelated is ever pointed at.
	 * Read-only: nothing is created, moved or deleted.
	 *
	 * @return array<int, string> Real paths, no duplicates.
	 */
	private function earlier_relative_folders() {
		$value = trim( $this->configured_dir() );
		if ( '' === $value || self::is_absolute_path( $value ) || false !== strpos( $value, "\0" ) || false !== strpos( $value, '://' ) ) {
			return array();
		}

		$bases = array( trailingslashit( ABSPATH ) . 'wp-admin', untrailingslashit( ABSPATH ) );
		$cwd   = getcwd();
		if ( false !== $cwd ) {
			$bases[] = $cwd;
		}

		$found = array();
		foreach ( $bases as $base ) {
			$folder = trailingslashit( $base ) . untrailingslashit( $value );
			$probes = array( $folder );
			// On multisite 1.0.0 wrote the sentinel into the per-site folder
			// (`<value>/site-<id>`): this site's own only, never another site's.
			if ( '' !== $this->site_segment() ) {
				$probes[] = $folder . '/' . $this->site_segment();
			}
			foreach ( $probes as $probe ) {
				$real = realpath( $probe );
				if ( false !== $real && is_dir( $real ) && $this->owns_dir( $real ) ) {
					$found[ $real ] = $real;
				}
			}
		}

		return array_values( $found );
	}

	/**
	 * The public URL of the storage directory, or '' when it has none.
	 *
	 * The default folder is in uploads, so it always has one, and the HTTP check
	 * fetches it to prove the deny rule works. A VAKANSSI_STORAGE_DIR folder may
	 * sit outside every served directory, which is what '' means; it may also
	 * sit under the WordPress root or the web server's document root, which is
	 * why those are mapped too: a custom folder there is web-served and must be
	 * checked, not trusted.
	 *
	 * @return string
	 */
	private function public_url() {
		if ( ! $this->has_valid_location() ) {
			return '';
		}

		return $this->public_url_of( (string) $this->base_dir() );
	}

	/**
	 * The public URL a folder would be served at, or '' when it sits outside
	 * every served directory. {@see public_url()} for the storage folder.
	 *
	 * @param string $folder        Absolute folder path.
	 * @param bool   $resolve_roots Also match the folder against each served
	 *                              directory's realpath(). For a folder that is
	 *                              itself a realpath() (a previous folder), on a
	 *                              host where uploads or the docroot is a
	 *                              symlink; the storage folder keeps the exact
	 *                              comparison its HTTP check was built on.
	 * @return string
	 */
	private function public_url_of( $folder, $resolve_roots = false ) {
		$dir = trailingslashit( wp_normalize_path( $folder ) );

		$roots   = array();
		$uploads = wp_upload_dir();
		if ( empty( $uploads['error'] ) ) {
			$roots[] = array( $uploads['basedir'], $uploads['baseurl'] );
		}
		// The content directory, for a custom folder under it but outside uploads.
		// Named through the theme root, whose URL is known, and only when that
		// root is the standard content/themes pair: a relocated theme root would
		// map the folder to a URL that does not serve it, a 404 the check would
		// read as "blocked".
		if ( untrailingslashit( get_theme_root_uri() ) === untrailingslashit( content_url( 'themes' ) ) ) {
			$roots[] = array( dirname( get_theme_root() ), content_url() );
		}
		// The WordPress directory answers at site_url(), on a subfolder install
		// too. Found from core's own files (WordPressDirs), not a path constant.
		$wordpress = WordPressDirs::install_dir();
		if ( '' !== $wordpress ) {
			$roots[] = array( $wordpress, site_url() );
		}

		// On a layout where the docroot is not the WordPress directory (Bedrock:
		// WordPress in /srv/web/wp/, the docroot /srv/web/), a custom folder under
		// the docroot but outside WordPress is still served. Unset under WP-CLI,
		// which is fine: the default folder is matched by the uploads pair above.
		//
		// The docroot answers at the site's origin (scheme, host, port), not at
		// home_url(): on a WordPress-in-a-subfolder site home_url() carries the
		// subfolder, and mapping to it produced a URL the server does not serve,
		// a 404 the check would never trust but a wrong Nginx rule too.
		if ( ! empty( $_SERVER['DOCUMENT_ROOT'] ) ) {
			$home    = wp_parse_url( home_url() );
			$origin  = ( isset( $home['scheme'] ) ? $home['scheme'] : 'http' ) . '://' . ( isset( $home['host'] ) ? $home['host'] : '' ) . ( isset( $home['port'] ) ? ':' . $home['port'] : '' );
			$roots[] = array( wp_normalize_path( sanitize_text_field( wp_unslash( $_SERVER['DOCUMENT_ROOT'] ) ) ), $origin );
		}

		foreach ( $roots as $root ) {
			$bases = array( trailingslashit( wp_normalize_path( $root[0] ) ) );
			if ( $resolve_roots && false !== realpath( $root[0] ) ) {
				$bases[] = trailingslashit( wp_normalize_path( (string) realpath( $root[0] ) ) );
			}
			foreach ( $bases as $base ) {
				if ( '' !== trim( $base, '/' ) && 0 === strpos( $dir, $base ) ) {
					return untrailingslashit( trailingslashit( $root[1] ) . substr( $dir, strlen( $base ) ) );
				}
			}
		}

		return '';
	}

	/**
	 * Whether chmod() on this directory can succeed for the PHP user.
	 *
	 * Only the owner (or root) may change a mode. With the POSIX extension the
	 * owner is compared directly. Without it, a directory this request just
	 * created is ours; any other is checked with a probe file (see
	 * {@see owns_by_probe()}).
	 *
	 * @param string $dir     Directory path.
	 * @param bool   $created Whether this request created it.
	 * @return bool
	 */
	private function may_chmod( $dir, $created ) {
		if ( $this->posix_available() ) {
			$euid  = posix_geteuid();
			$owner = fileowner( $dir );

			return 0 === $euid || ( false !== $owner && $euid === $owner );
		}

		return $created || $this->owns_by_probe( $dir );
	}

	/**
	 * Whether the POSIX extension can name the PHP process's user.
	 *
	 * TEST SEAM. A test overrides this to take the no-POSIX path on a host
	 * that has the extension.
	 *
	 * @return bool
	 */
	protected function posix_available() {
		return function_exists( 'posix_geteuid' );
	}

	/**
	 * Without POSIX, learn whether this process owns $dir from a file it creates.
	 *
	 * Nothing else names the process's user: the files already in the folder
	 * say who wrote them (a deploy user, a restore tool), not who is running.
	 * A file this request creates is owned by it, so its owner is compared
	 * with the folder's. The probe is removed straight away. Only reached when
	 * the folder's mode is not already 0700 and the folder was not created in
	 * this request. Where it can never be narrowed (another user owns it), that
	 * is every ensure(): each CV upload, and each Vakanssi screen a settings
	 * manager opens.
	 *
	 * @param string $dir Directory path.
	 * @return bool False when the probe cannot be created or either owner is unknown.
	 */
	private function owns_by_probe( $dir ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';

		$owner_probe = wp_tempnam( 'vakanssi-owner-probe', trailingslashit( $dir ) );
		if ( ! is_string( $owner_probe ) || '' === $owner_probe || ! file_exists( $owner_probe ) ) {
			return false;
		}

		$mine  = fileowner( $owner_probe );
		$owner = fileowner( $dir );
		wp_delete_file( $owner_probe );

		return false !== $mine && false !== $owner && ( 0 === $mine || $mine === $owner );
	}

	/**
	 * Create the directory and write all protection guards. Idempotent, and
	 * cheap when everything is already in place: guard files are only written
	 * when missing, and the HTTP verification is throttled ({@see VERIFY_TTL})
	 * because this runs on every CV upload.
	 *
	 * @param bool $force_verify Re-run the HTTP verification even when fresh
	 *                           (an explicit health check).
	 * @return bool Whether the directory exists and guards are in place.
	 */
	public function ensure( $force_verify = false ) {
		$protected = $this->write_guards();
		if ( null === $protected ) {
			return false;
		}

		// Confirm direct HTTP access is actually blocked (the state that matters).
		if ( $force_verify || ( $this->verification_expired() && $this->may_verify_now() ) ) {
			$this->verify_http_protection();
		}

		return $protected;
	}

	/**
	 * {@see ensure()} without the HTTP verification: create the directory and
	 * write the guards, and make no request. Activation uses this, and so does
	 * the lazy provisioning that stands in for it on a site where activation
	 * never ran, so neither makes a loopback request; the check runs on the
	 * first {@see ensure()} of a request allowed to make it
	 * ({@see may_verify_now()}), since it has never run
	 * ({@see verification_expired()}).
	 *
	 * @return bool Whether the directory exists and guards are in place.
	 */
	public function ensure_guards() {
		return true === $this->write_guards();
	}

	/**
	 * Create the directory and write every guard file that is missing.
	 *
	 * @return bool|null Whether the guards are in place, or null when the
	 *                   directory could not be created.
	 */
	private function write_guards() {
		// Every CV upload and plugin screen passes here, so a changed
		// VAKANSSI_STORAGE_DIR is noticed before anything is stored under it.
		$this->track_custom_root();

		$dir = $this->base_dir();

		// A relative path would be created next to wherever PHP is running.
		if ( ! $this->has_valid_location() ) {
			vakanssi_update_option( self::OPTION, false );
			vakanssi_update_option( self::HTTP_OPTION, self::STATE_UNVERIFIED );
			return null;
		}

		$created = ! is_dir( $dir );

		if ( ! wp_mkdir_p( $dir ) ) {
			vakanssi_update_option( self::OPTION, false );
			// The directory does not exist, so nothing was measured. Not
			// "exposed" — there is no directory to be exposed.
			vakanssi_update_option( self::HTTP_OPTION, self::STATE_UNVERIFIED );
			return null;
		}

		// wp_mkdir_p() uses FS_CHMOD_DIR (typically 0755). Restrict to owner
		// rwx (0700) so other system users cannot list the random filenames.
		//
		// Only when the mode actually needs changing, and only when chmod() can
		// succeed. This runs on EVERY CV upload from the public apply form, and
		// chmod() on a directory the PHP user does not own (a dir created by a
		// deploy, or by the pre-rebrand build under another user) raises
		// `chmod(): Operation not permitted`, which would fire once per
		// applicant, land in debug.log, and on a host with display_errors on
		// leak the storage path into the applicant's response. may_chmod() asks
		// POSIX who owns what, or, without POSIX, creates one probe file in the
		// folder and compares owners. A directory this user cannot narrow is
		// still covered by the per-file 0600 mode.
		$perms = fileperms( $dir );
		if ( false !== $perms && 0700 !== ( $perms & 0777 ) && $this->may_chmod( $dir, $created ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- narrows the storage directory itself (base_dir()) to 0700; WP_Filesystem would need credentials on the public apply path.
			chmod( $dir, 0700 );
		}

		// On multisite the per-site dir is nested one level inside the root. If that root is web-reachable, an
		// unguarded root would expose a directory listing of the site folders,
		// so guard it too; the per-site guards below still do the real work.
		$root = trailingslashit( $this->unsegmented_base_dir() );
		if ( is_multisite() && trailingslashit( $dir ) !== $root && is_dir( $root ) ) {
			if ( ! file_exists( $root . '.htaccess' ) ) {
				$this->write_htaccess( untrailingslashit( $root ) );
			}
			if ( ! file_exists( $root . 'index.php' ) ) {
				$this->write_index_guard( untrailingslashit( $root ) );
			}
			if ( ! file_exists( $root . 'index.html' ) ) {
				$this->write_index_html( untrailingslashit( $root ) );
			}
		}

		$base = trailingslashit( $dir );
		if ( ! file_exists( $base . self::SENTINEL ) ) {
			$this->put_contents( $base . self::SENTINEL, "Vakanssi protected storage. Do not remove.\n" );
		}
		if ( ! file_exists( $base . '.htaccess' ) ) {
			$this->write_htaccess( $dir );
		}
		if ( ! file_exists( $base . 'index.php' ) ) {
			$this->write_index_guard( $dir );
		}
		if ( ! file_exists( $base . 'index.html' ) ) {
			$this->write_index_html( $dir );
		}
		if ( ! file_exists( $base . self::PROBE_FILE ) ) {
			$this->write_nginx_reference( $dir );
		}
		if ( ! file_exists( $base . self::CANARY_FILE ) && '' !== $this->public_url() ) {
			$this->put_contents( $base . self::CANARY_FILE, "%PDF-1.4\n% Vakanssi storage probe. Not a CV; holds no candidate data.\n%%EOF\n" );
		}

		$protected = file_exists( $base . '.htaccess' );
		vakanssi_update_option( self::OPTION, $protected );

		return $protected;
	}

	/**
	 * Whether storage can actually take bytes right now: {@see ensure()} the
	 * directory, then prove writability with a create/delete round-trip of a
	 * randomly named probe file. `is_dir()` + `wp_is_writable()` alone can lie
	 * (ACLs, quotas, full disks); an actual write cannot.
	 *
	 * Used by Site Health and the synthetic compatibility probe — the two
	 * admin surfaces that previously reported healthy while every CV upload
	 * failed, because a storage path that resolves nowhere also has no public
	 * URL and therefore counted as safely "outside the web root".
	 *
	 * @return bool
	 */
	public function accepts_writes() {
		if ( ! $this->ensure() ) {
			return false;
		}

		$probe = trailingslashit( $this->base_dir() ) . '.probe-' . bin2hex( random_bytes( 8 ) ) . '.tmp';

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.PHP.NoSilencedErrors.Discouraged -- probing the plugin's own private dir; a write failure IS the signal being measured, not an error to surface.
		if ( false === @file_put_contents( $probe, 'vakanssi storage probe' ) ) {
			return false;
		}

		wp_delete_file( $probe );

		return true;
	}

	/**
	 * Whether this request may run the routine (unforced) HTTP re-check.
	 *
	 * Never during an applicant's request: every CV upload calls ensure(), and
	 * on a host that cannot request its own URLs the check waits out its full
	 * timeout, so an applicant would sit through it. Site owners, cron and
	 * WP-CLI run it instead; the plugin's own screens, Site Health and the
	 * "check again" button all reach it.
	 *
	 * @return bool
	 */
	private function may_verify_now() {
		return ( defined( 'WP_CLI' ) && WP_CLI ) || wp_doing_cron() || current_user_can( Capabilities::MANAGE_SETTINGS );
	}

	/**
	 * Whether the last HTTP verification is stale and should run again: never
	 * ran, older than {@see VERIFY_TTL}, or — when it did not confirm
	 * protection — older than the shorter {@see VERIFY_RETRY_TTL}.
	 *
	 * @return bool
	 */
	private function verification_expired() {
		$verified_at = (int) vakanssi_option( self::VERIFIED_AT_OPTION, 0 );

		if ( $verified_at <= 0 ) {
			return true;
		}

		$ttl = $this->is_http_verified() ? self::VERIFY_TTL : self::VERIFY_RETRY_TTL;

		return ( time() - $verified_at ) > $ttl;
	}

	/**
	 * Measure whether the storage directory can be fetched directly over HTTP.
	 *
	 * Fetches {@see PROBE_FILE} and {@see CANARY_FILE} (never the dotfile
	 * sentinel: stock Nginx blocks dotfiles regardless of our rule). Either one
	 * answering 200 means the folder is served: {@see STATE_EXPOSED}.
	 *
	 * Protection is recorded only when both answer 401 or 403 AND a file the
	 * plugin ships publicly answers 200 over the same loopback. Without that
	 * control a firewall that blocks the site's request to itself, or a
	 * challenge page, would read as a blocked folder.
	 *
	 * A 404 counts as protection only for a folder inside uploads (see
	 * {@see in_uploads()}). For a custom folder the URL is inferred, a folder
	 * mapped to the wrong address answers 404 too, and calling that protected
	 * is how a public folder could pass; it records {@see STATE_UNVERIFIED},
	 * which still warns the site owner.
	 *
	 * Anything we could not actually measure records {@see STATE_UNVERIFIED},
	 * never {@see STATE_PROTECTED}: no public URL, a transport error, or any
	 * other status.
	 *
	 * Records {@see HTTP_OPTION} and {@see VERIFIED_AT_OPTION}.
	 *
	 * @return string One of {@see STATE_PROTECTED}, {@see STATE_EXPOSED},
	 *                {@see STATE_UNVERIFIED}.
	 */
	public function verify_http_protection() {
		vakanssi_update_option( self::VERIFIED_AT_OPTION, time() );

		$url = $this->public_url();

		if ( '' === $url ) {
			return $this->record_verification( self::STATE_UNVERIFIED );
		}

		$codes = array();
		foreach ( array( self::PROBE_FILE, self::CANARY_FILE ) as $file ) {
			$code = $this->fetch_status( trailingslashit( $url ) . $file );
			if ( 200 === $code ) {
				return $this->record_verification( self::STATE_EXPOSED );
			}
			if ( 0 === $code ) {
				// The request itself failed (a hung or refused loopback): the
				// next one would only wait out the same timeout.
				return $this->record_verification( self::STATE_UNVERIFIED );
			}
			$codes[] = $code;
		}

		// 404 counts as blocked only for a folder inside uploads, whose URL is
		// WordPress's own address for it: there a 404 means the server does not
		// hand the file out (measured on Cloudways' Nginx stack, where the
		// folder's 0700 mode hides it and the request falls through to
		// WordPress's 404 page). For a custom folder the URL is inferred, and a
		// wrong address answers 404 too.
		$blocked = $this->in_uploads() ? array( 401, 403, 404 ) : array( 401, 403 );
		if ( array() !== array_diff( $codes, $blocked ) ) {
			return $this->record_verification( self::STATE_UNVERIFIED );
		}

		// The control: the loopback itself works and is not being refused. It
		// only proves that for the host the probe went to, so uploads served
		// from another host (a CDN) cannot be confirmed this way. Given the
		// probe's scheme: under WP-CLI and cron the plugin URL is built as
		// http://, and a site that redirects to https would answer it with a 302.
		if ( ! defined( 'VAKANSSI_PLUGIN_URL' ) || strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ) !== strtolower( (string) wp_parse_url( VAKANSSI_PLUGIN_URL, PHP_URL_HOST ) ) ) {
			return $this->record_verification( self::STATE_UNVERIFIED );
		}
		$control = $this->fetch_status( set_url_scheme( VAKANSSI_PLUGIN_URL . 'assets/css/careers.css', (string) wp_parse_url( $url, PHP_URL_SCHEME ) ) );

		return $this->record_verification( 200 === $control ? self::STATE_PROTECTED : self::STATE_UNVERIFIED );
	}

	/**
	 * Whether the storage directory sits inside this site's uploads directory,
	 * so its URL is the one WordPress itself gives that folder.
	 *
	 * @return bool
	 */
	private function in_uploads() {
		$uploads = wp_upload_dir();
		if ( ! empty( $uploads['error'] ) ) {
			return false;
		}
		$base = trailingslashit( wp_normalize_path( $uploads['basedir'] ) );
		$dir  = trailingslashit( wp_normalize_path( $this->base_dir() ) );

		return 0 === strpos( $dir, $base );
	}

	/**
	 * The HTTP status a loopback GET of a URL answers, or 0 when the request
	 * failed.
	 *
	 * @param string $url URL.
	 * @return int
	 */
	private function fetch_status( $url ) {
		$response = wp_remote_get(
			$url,
			array(
				'timeout'     => 5,
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's own loopback filter, applied as wp-includes/cron.php applies it; the URL is this site's.
				'sslverify'   => apply_filters( 'https_local_ssl_verify', false, $url ),
				'redirection' => 0,
			)
		);

		return is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
	}

	/**
	 * Forget when the HTTP check last ran, so the next site-owner, cron or
	 * WP-CLI request checks again. Hooked on `vakanssi/upgraded`: a result an
	 * older version recorded (a 404 counted as protected before 0.37.10, and
	 * the folder itself has moved) must not stand for up to a day.
	 *
	 * @return void
	 */
	public function forget_verification() {
		delete_option( 'vakanssi_' . self::VERIFIED_AT_OPTION );
	}

	/**
	 * Persist a verification outcome and hand it back.
	 *
	 * @param string $state One of the STATE_* constants.
	 * @return string The same state.
	 */
	private function record_verification( $state ) {
		vakanssi_update_option( self::HTTP_OPTION, $state );

		return $state;
	}

	/**
	 * Whether storage sits outside the web root (no public URL). Only a
	 * VAKANSSI_STORAGE_DIR folder can; the default folder in uploads never does,
	 * so it is protected only once the HTTP check confirms it.
	 *
	 * @return bool
	 */
	public function is_outside_web_root() {
		// A relative path has no public URL either, but it is not outside the
		// web root: it is wherever the working directory is.
		return $this->has_valid_location() && '' === $this->public_url();
	}

	/**
	 * The recorded outcome of the last direct-HTTP-access check.
	 *
	 * Anything not explicitly recorded as protected reads as
	 * {@see STATE_UNVERIFIED}, so a missing, empty or unrecognised option value
	 * fails towards "we do not know" rather than towards "it is fine".
	 *
	 * @return string One of the STATE_* constants.
	 */
	public function verification_state() {
		$state = (string) vakanssi_option( self::HTTP_OPTION, self::STATE_UNVERIFIED );

		if ( ! in_array( $state, array( self::STATE_PROTECTED, self::STATE_EXPOSED, self::STATE_UNVERIFIED ), true ) ) {
			return self::STATE_UNVERIFIED;
		}

		return $state;
	}

	/**
	 * Whether direct HTTP access has been positively confirmed blocked.
	 *
	 * Strict on purpose. This was `(bool) vakanssi_option( HTTP_OPTION )`, which
	 * means any truthy value — including a state string this method does not
	 * understand — would read as "protected". A cast is the wrong tool for a
	 * safety check: it can only ever fail open.
	 *
	 * @return bool
	 */
	public function is_http_verified() {
		return self::STATE_PROTECTED === $this->verification_state();
	}

	/**
	 * Whether the check ran and found the directory reachable. Distinct from
	 * `! is_http_verified()`, which is also true when nothing could be measured.
	 *
	 * @return bool
	 */
	public function is_http_exposed() {
		return self::STATE_EXPOSED === $this->verification_state();
	}

	/**
	 * Build the recommended Nginx location block for this install's directory.
	 *
	 * Shown in the admin (and saved to a reference file) so operators on Nginx can
	 * harden direct access, since `.htaccess` does nothing there.
	 *
	 * @return string
	 */
	public function nginx_snippet() {
		$url = $this->public_url();
		if ( '' === $url ) {
			// Outside the web root — no Nginx rule is needed.
			return '';
		}

		$path = wp_parse_url( $url, PHP_URL_PATH );
		// Fallback of a fallback: only reached if wp_parse_url() fails to read a
		// path out of the URL public_url() built just above. Derived from
		// content_url( 'uploads' ) rather than hardcoded, so a site whose
		// uploads directory is remapped still gets a real path, not a guess.
		$path = $path ? $path : trailingslashit( (string) wp_parse_url( content_url( 'uploads' ), PHP_URL_PATH ) ) . self::SUBDIR;

		return "location ^~ {$path}/ {\n    deny all;\n    return 403;\n}";
	}

	/**
	 * The public address of the storage folder, '' when it has none (outside
	 * the web root, or an invalid location). For the note a site owner sends
	 * their host; {@see nginx_snippet()} builds its rule from the same URL.
	 *
	 * @return string
	 */
	public function folder_url() {
		$url = $this->public_url();

		return '' === $url ? '' : trailingslashit( $url );
	}

	/**
	 * Whether the storage folder holds at least one file the plugin did not
	 * put there as a guard or a write probe: a stored CV, or a file left
	 * behind without a database row. Stops at the first one, so a folder
	 * full of CVs costs one listing, not a walk. Sub-folders are not files
	 * and do not count.
	 *
	 * @return bool
	 */
	public function holds_candidate_files() {
		if ( ! $this->has_valid_location() ) {
			return false;
		}

		$dir     = (string) $this->base_dir();
		$entries = is_dir( $dir ) && is_readable( $dir ) ? scandir( $dir ) : false;
		if ( false === $entries ) {
			return false;
		}

		foreach ( $entries as $entry ) {
			if ( in_array( $entry, self::GUARD_FILES, true ) || 1 === preg_match( '/^\.probe-[0-9a-f]{16}\.tmp$/', $entry ) ) {
				continue;
			}
			if ( is_file( trailingslashit( $dir ) . $entry ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The curated, admin-selectable CV upload types (extension => MIME).
	 *
	 * Deliberately small: every accepted type is attack surface for whoever
	 * opens the CV, so risky formats (e.g. RTF) are intentionally excluded from
	 * the UI. Developers who accept the risk can still widen the live set via
	 * the `vakanssi/storage/allowed_mimes` filter.
	 *
	 * @var array<string, string>
	 */
	const CV_MIME_MAP = array(
		'pdf'  => 'application/pdf',
		'doc'  => 'application/msword',
		'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
	);

	/**
	 * Extensions the admin has enabled for CV upload — a non-empty subset of
	 * {@see CV_MIME_MAP}, in canonical order. Falls back to the full set when the
	 * setting is unset, and to PDF if a saved value resolves to empty, so the
	 * form is never left accepting nothing.
	 *
	 * @return array<int, string>
	 */
	public static function enabled_cv_extensions() {
		$all   = array_keys( self::CV_MIME_MAP );
		$saved = vakanssi_setting( 'cv_file_types', $all );
		if ( ! is_array( $saved ) ) {
			$saved = $all;
		}
		$enabled = array_values( array_intersect( $all, array_map( 'strval', $saved ) ) );

		return array() === $enabled ? array( 'pdf' ) : $enabled;
	}

	/**
	 * Accepted CV upload types (extension => MIME) for the current settings.
	 *
	 * Built from the admin-selected {@see enabled_cv_extensions()} and passed
	 * through the long-standing `vakanssi/storage/allowed_mimes` filter (the
	 * developer escape hatch for types the UI does not offer). Authoritative:
	 * this is what {@see store_upload()} enforces — the form's `accept` attribute
	 * is only a hint.
	 *
	 * @return array<string, string>
	 */
	public function allowed_mimes() {
		$selected = array();
		foreach ( self::enabled_cv_extensions() as $ext ) {
			if ( isset( self::CV_MIME_MAP[ $ext ] ) ) {
				$selected[ $ext ] = self::CV_MIME_MAP[ $ext ];
			}
		}

		/**
		 * Filter the accepted CV upload types.
		 *
		 * @param array<string, string> $mimes Extension => MIME map.
		 */
		return (array) apply_filters( 'vakanssi/storage/allowed_mimes', $selected );
	}

	/**
	 * Types that may be SERVED from storage — the full curated set (plus filter
	 * additions), independent of which types are currently enabled for upload.
	 *
	 * Serving is deliberately decoupled from {@see allowed_mimes()}: tightening
	 * the accepted-upload set later must never retroactively mislabel or hide
	 * CVs already on disk. A stored mime outside this set is served as a generic
	 * download.
	 *
	 * @return array<int, string>
	 */
	public function servable_mimes() {
		/** This filter documents the accepted-upload types; anything acceptable
		 * for upload is also servable, so apply it over the full curated map. */
		$mimes = (array) apply_filters( 'vakanssi/storage/allowed_mimes', self::CV_MIME_MAP );

		return array_values( $mimes );
	}

	/**
	 * The server's own hard upload ceiling in bytes — the smaller of PHP's
	 * `upload_max_filesize` and `post_max_size`. No setting can accept a file
	 * larger than this, so it caps the admin control. Returns 0 if neither is
	 * parseable. Uses `wp_convert_hr_to_bytes()` (front-end safe) rather than the
	 * admin-only `wp_max_upload_size()`.
	 *
	 * @return int
	 */
	public static function server_max_upload_bytes() {
		$limits = array_filter(
			array(
				(int) wp_convert_hr_to_bytes( (string) ini_get( 'upload_max_filesize' ) ),
				(int) wp_convert_hr_to_bytes( (string) ini_get( 'post_max_size' ) ),
			)
		);

		return array() === $limits ? 0 : (int) min( $limits );
	}

	/**
	 * Maximum accepted upload size in bytes.
	 *
	 * Reads the admin `cv_max_upload_mb` setting (default 5 MB), then clamps it
	 * to {@see server_max_upload_bytes()} so the setting can only tighten the
	 * server's real limit, never pretend to raise it. Still passes through the
	 * long-standing `vakanssi/storage/max_upload_size` filter.
	 *
	 * @return int
	 */
	public function max_upload_size() {
		$mb    = (int) vakanssi_setting( 'cv_max_upload_mb', 0 );
		$bytes = $mb > 0 ? $mb * MB_IN_BYTES : 5 * MB_IN_BYTES;

		$ceiling = self::server_max_upload_bytes();
		if ( $ceiling > 0 ) {
			$bytes = min( $bytes, $ceiling );
		}

		return (int) apply_filters( 'vakanssi/storage/max_upload_size', $bytes );
	}

	/**
	 * Whether validate_upload() is running for check_upload(), which leaves
	 * the extension veto out.
	 *
	 * @var bool
	 */
	private $veto_paused = false;

	/**
	 * Every built-in check {@see validate_upload()} makes (a genuine upload,
	 * the size cap, the type and its signature), without the
	 * `vakanssi/storage/validate_file` veto.
	 *
	 * The public apply form reports a wrong file together with the applicant's
	 * other field problems, and must not call a site's veto callback for a
	 * submission its own checks are about to refuse. It runs the veto, through
	 * validate_upload(), only once every built-in check has passed.
	 *
	 * @param array<string, mixed> $file A single $_FILES entry.
	 * @return array{ext: string, type: string}|\WP_Error Resolved ext/type, or an error.
	 */
	public function check_upload( array $file ) {
		$this->veto_paused = true;
		try {
			return $this->validate_upload( $file );
		} finally {
			$this->veto_paused = false;
		}
	}

	/**
	 * A size as the candidate reads it ("5 MB"), wrapped in Unicode
	 * left-to-right isolate marks, so it keeps its order inside a
	 * right-to-left sentence ("MB 5" otherwise). Plain text, so it works in a
	 * notice, an attribute and the browser's own validation message alike.
	 *
	 * @param int $bytes Size in bytes.
	 * @return string
	 */
	public static function size_label( $bytes ) {
		return "\u{2066}" . size_format( (int) $bytes ) . "\u{2069}";
	}

	/**
	 * The refusal for a file over {@see max_upload_size()}, naming the limit
	 * the way the apply form's label and its oversized-request notice do.
	 *
	 * @return \WP_Error
	 */
	private function too_large_error() {
		return new \WP_Error(
			'vakanssi_file_size',
			sprintf(
				/* translators: %s: the size limit, e.g. "5 MB". */
				__( 'That file is larger than the %s limit.', 'vakanssi' ),
				self::size_label( $this->max_upload_size() )
			),
			array( 'reason' => 'too_large' )
		);
	}

	/**
	 * Validate an uploaded CV without storing anything.
	 *
	 * Confirms it is a genuine PHP upload, enforces the size cap, whitelists the
	 * extension AND verifies the real content type via magic bytes
	 * ({@see wp_check_filetype_and_ext()}) — every gate {@see store_upload()}
	 * applies, with none of its side effects (no directory creation, no write).
	 *
	 * Split out so the public apply handler can run it during the validation
	 * phase, BEFORE the abuse counters increment. Attaching a JPEG or a 40 MB
	 * PDF is an ordinary applicant mistake, not abuse: it used to burn one of
	 * the five submissions that IP is allowed per hour (and a slot on the
	 * site-wide burst counter), because the file was only ever checked inside
	 * `capture()`, after the counters had already been bumped.
	 *
	 * @param array<string, mixed> $file A single $_FILES entry.
	 * @return array{ext: string, type: string}|\WP_Error Resolved ext/type, or an error.
	 */
	public function validate_upload( array $file ) {
		// The error code first. A file over PHP's own upload limit arrives with
		// UPLOAD_ERR_INI_SIZE (or FORM_SIZE) and an EMPTY tmp_name, so checking
		// the temporary file first called it "No file was uploaded." It is too
		// large, and gets the size message rather than "please try again",
		// which cannot help.
		$error = isset( $file['error'] ) ? (int) $file['error'] : UPLOAD_ERR_OK;
		if ( UPLOAD_ERR_INI_SIZE === $error || UPLOAD_ERR_FORM_SIZE === $error ) {
			return $this->too_large_error();
		}
		if ( UPLOAD_ERR_OK !== $error && UPLOAD_ERR_NO_FILE !== $error ) {
			return new \WP_Error( 'vakanssi_upload_error', __( 'The file failed to upload. Please try again.', 'vakanssi' ) );
		}
		if ( UPLOAD_ERR_NO_FILE === $error || ! isset( $file['tmp_name'], $file['name'] ) || '' === $file['tmp_name'] || ! $this->is_genuine_upload( (string) $file['tmp_name'] ) ) {
			return new \WP_Error( 'vakanssi_no_file', __( 'No file was uploaded.', 'vakanssi' ) );
		}

		// One code for both, so a caller keyed on it is unchanged; the
		// messages differ, because "empty or larger than the allowed size"
		// told the applicant neither which problem they had nor the limit.
		$size = isset( $file['size'] ) ? (int) $file['size'] : 0;
		if ( $size <= 0 ) {
			return new \WP_Error( 'vakanssi_file_size', __( 'That file is empty. Please choose another file.', 'vakanssi' ), array( 'reason' => 'empty' ) );
		}
		if ( $size > $this->max_upload_size() ) {
			return $this->too_large_error();
		}

		$name    = sanitize_file_name( (string) $file['name'] );
		$ext     = strtolower( pathinfo( $name, PATHINFO_EXTENSION ) );
		$allowed = $this->allowed_mimes();
		if ( ! isset( $allowed[ $ext ] ) ) {
			return new \WP_Error( 'vakanssi_file_type', __( 'Only PDF and Word documents are accepted.', 'vakanssi' ) );
		}

		// Verify the actual content matches an accepted type (not just the extension).
		$check = wp_check_filetype_and_ext( $file['tmp_name'], $name, $allowed );
		if ( empty( $check['ext'] ) || empty( $check['type'] ) || ! in_array( $check['type'], $allowed, true ) ) {
			return new \WP_Error( 'vakanssi_file_content', __( 'The file content does not match an accepted document type.', 'vakanssi' ) );
		}

		// wp_check_filetype_and_ext() treats application/zip and
		// application/octet-stream as nonspecific and then allows any
		// application/* extension. A ZIP named cv.pdf therefore survives that
		// helper. Re-check the real header (and OOXML membership for docx)
		// so the "magic bytes" claim is actually true.
		if ( ! $this->content_matches_ext( $file['tmp_name'], (string) $check['ext'] ) ) {
			return new \WP_Error( 'vakanssi_file_content', __( 'The file content does not match an accepted document type.', 'vakanssi' ) );
		}

		$veto = $this->veto_paused ? null : $this->apply_upload_veto_filter( (string) $file['tmp_name'], $name, (string) $check['type'] );
		if ( is_wp_error( $veto ) ) {
			return $veto;
		}

		return array(
			'ext'  => (string) $check['ext'],
			'type' => (string) $check['type'],
		);
	}

	/**
	 * Apply the `vakanssi/storage/validate_file` veto filter to an upload
	 * that has already passed every built-in check (mime allowlist, size
	 * cap, magic-byte signature verification).
	 *
	 * Public so tests can drive it directly — same rationale as
	 * {@see content_matches_ext()}: `is_uploaded_file()` is unreachable from
	 * CLI, so nothing can exercise {@see validate_upload()}'s real gate
	 * order, including this one, end-to-end outside a genuine HTTP upload.
	 *
	 * @param string $tmp_path      Temporary path of the uploaded file.
	 * @param string $original_name Sanitised original filename.
	 * @param string $mime          Resolved (verified) MIME type.
	 * @return \WP_Error|null A rejection error, or null to accept.
	 */
	public function apply_upload_veto_filter( $tmp_path, $original_name, $mime ) {
		/**
		 * Filters whether an uploaded CV should be accepted, after every
		 * built-in check (mime allowlist, size cap, magic-byte signature
		 * verification) has already passed.
		 *
		 * VETO-ONLY: a callback can reject a file the built-in checks would
		 * accept — the intended use is virus scanning or content DLP — by
		 * returning `false` or a `\WP_Error`. It can never accept a file the
		 * built-in checks already rejected, because this filter never runs
		 * for one (it sits after every built-in gate, not before). A
		 * `\WP_Error`'s message is surfaced to the applicant as the upload
		 * error; a plain `false` gets a generic rejection message.
		 *
		 * @since 0.32.0
		 *
		 * @param bool|\WP_Error $verdict       Verdict so far. `true` accepts.
		 * @param string         $tmp_path      Temporary path of the uploaded file.
		 * @param string         $original_name Sanitised original filename.
		 * @param string         $mime          Resolved (verified) MIME type.
		 */
		$verdict = apply_filters( 'vakanssi/storage/validate_file', true, $tmp_path, $original_name, $mime );

		if ( is_wp_error( $verdict ) ) {
			// The veto's own code and message stay first: the apply form shows
			// that message. Vakanssi's code is added behind them so a screen
			// that only shows its own fixed sentences (Add Application) can
			// still say the file was refused.
			if ( ! in_array( 'vakanssi_file_rejected', $verdict->get_error_codes(), true ) ) {
				$verdict->add( 'vakanssi_file_rejected', __( 'This file was rejected by an additional security check.', 'vakanssi' ) );
			}
			return $verdict;
		}

		if ( ! $verdict ) {
			return new \WP_Error( 'vakanssi_file_rejected', __( 'This file was rejected by an additional security check.', 'vakanssi' ) );
		}

		return null;
	}

	/**
	 * Extensions this class can verify by file signature. Deliberately just the
	 * curated {@see CV_MIME_MAP} set — see {@see content_matches_ext()} for why
	 * anything outside it is deferred rather than rejected.
	 *
	 * @var array<int, string>
	 */
	const SIGNED_EXTENSIONS = array( 'pdf', 'doc', 'docx' );

	/**
	 * Whether the bytes at $path match the declared extension.
	 *
	 * Public so tests can drive the header/OOXML gate without a real PHP
	 * upload (`is_uploaded_file()` is unreachable from CLI).
	 *
	 * Returns true for an extension outside {@see SIGNED_EXTENSIONS}. That is
	 * deliberate, not a hole: `vakanssi/storage/allowed_mimes` is a documented
	 * public v1 filter (the escape hatch for a developer who accepts the risk
	 * of a wider CV type set), and this check has no signature for whatever
	 * they added. Rejecting the unknown would make enabling that filter refuse
	 * every upload of the added type with a "content does not match" error —
	 * so an unsigned extension keeps exactly the protection it had before this
	 * gate existed: `wp_check_filetype_and_ext()`'s verdict in the caller.
	 *
	 * @param string $path Absolute path to the bytes.
	 * @param string $ext  Canonical extension.
	 * @return bool
	 */
	public function content_matches_ext( $path, $ext ) {
		$ext  = strtolower( (string) $ext );
		$path = (string) $path;

		if ( ! in_array( $ext, self::SIGNED_EXTENSIONS, true ) ) {
			return true;
		}

		if ( '' === $path || ! is_readable( $path ) ) {
			return false;
		}

		$handle = fopen( $path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- read-only ('rb') handle on the file being checked, to read its first 1,024 bytes; WP_Filesystem has no partial read.
		if ( false === $handle ) {
			return false;
		}
		$head = (string) fread( $handle, 1024 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- reads the first 1,024 bytes for the PDF, DOC or ZIP signature check; WP_Filesystem has no partial read.
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- closes the read-only handle opened above.

		if ( 'pdf' === $ext ) {
			if ( 0 === strpos( $head, "\xEF\xBB\xBF" ) ) {
				$head = (string) substr( $head, 3 );
			}
			$head = ltrim( $head, " \t\r\n" );
			return 0 === strpos( $head, '%PDF-' );
		}

		if ( 'doc' === $ext ) {
			return 0 === strpos( $head, "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1" );
		}

		// docx: a zip that actually carries the OOXML package marker.
		if ( 0 !== strpos( $head, "PK\x03\x04" ) && 0 !== strpos( $head, "PK\x05\x06" ) && 0 !== strpos( $head, "PK\x07\x08" ) ) {
			return false;
		}

		return self::zip_entry_name_present( $path, '[Content_Types].xml' );
	}

	/**
	 * Whether a zip carries an entry with the given name.
	 *
	 * Uses ZipArchive when the extension is present. It is NOT a WordPress
	 * requirement though (core falls back to PclZip for its own unzipping), and
	 * failing closed without it would reject every .docx — the most common CV
	 * format — with a "content does not match" error on those hosts. So the
	 * fallback scans the raw bytes for the entry name, which zip stores
	 * uncompressed in both the local file header and the central directory.
	 * Weaker (a crafted archive could carry the string inside compressed data)
	 * but it still stops the bare `PK\x03\x04` stub this gate exists for, and
	 * the extension whitelist plus `wp_check_filetype_and_ext()` still apply.
	 *
	 * Public so the fallback can be tested directly on hosts that DO have
	 * ZipArchive.
	 *
	 * @param string $path Absolute path.
	 * @param string $name Entry name to look for.
	 * @return bool
	 */
	public static function zip_entry_name_present( $path, $name ) {
		if ( class_exists( '\ZipArchive' ) ) {
			$zip = new \ZipArchive();
			if ( true !== $zip->open( $path ) ) {
				return false;
			}

			$found = false !== $zip->locateName( $name );
			$zip->close();

			return $found;
		}

		$handle = fopen( $path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- read-only ('rb') handle for the no-ZipArchive fallback, which scans the file in 64 KB chunks; WP_Filesystem has no chunked read.
		if ( false === $handle ) {
			return false;
		}

		// Carry the last strlen($name)-1 bytes into the next chunk so a name
		// straddling a chunk boundary is still matched.
		$overlap = max( 0, strlen( $name ) - 1 );
		$carry   = '';
		$found   = false;

		while ( ! feof( $handle ) ) {
			$chunk = fread( $handle, 65536 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- reads one 64 KB chunk of that scan; WP_Filesystem has no chunked read.
			if ( false === $chunk || '' === $chunk ) {
				break;
			}
			if ( false !== strpos( $carry . $chunk, $name ) ) {
				$found = true;
				break;
			}
			$carry = $overlap > 0 ? (string) substr( $chunk, -$overlap ) : '';
		}

		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- closes the read-only handle opened above.

		return $found;
	}

	/**
	 * Display filename: WordPress sanitise plus strip the invisible Unicode
	 * bidi set — the explicit overrides/isolates (U+202A..U+202E,
	 * U+2066..U+2069) AND the directional marks (U+061C, U+200E, U+200F) —
	 * so a downloaded CV cannot spoof its extension in the Content-Disposition
	 * header or wherever the name is displayed. None of them have a legitimate
	 * place in a filename; the marks are removed too because they reorder a
	 * rendered name just as effectively in a mixed RTL/LTR name.
	 *
	 * @param string $filename Original or already-sanitised name.
	 * @return string
	 */
	public static function safe_filename( $filename ) {
		$name = sanitize_file_name( (string) $filename );

		$trim = preg_replace( '/[\x{061C}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $name );
		if ( is_string( $trim ) ) {
			return $trim;
		}

		// The /u pattern returns null on invalid UTF-8, and returning $name
		// there would hand back the override untouched — a name carrying both a
		// stray byte and an override would defeat this entirely. Strip the same
		// code points by their raw UTF-8 byte sequences instead.
		$trim = preg_replace( '/\xD8\x9C|\xE2\x80[\x8E\x8F\xAA-\xAE]|\xE2\x81[\xA6-\xA9]/', '', $name );

		return is_string( $trim ) ? $trim : $name;
	}

	/**
	 * Validate and store an uploaded CV into protected storage.
	 *
	 * Defence in depth: confirms it is a genuine PHP upload, enforces a size cap,
	 * whitelists the extension AND verifies the real content type via magic bytes
	 * ({@see wp_check_filetype_and_ext()}), and writes to a RANDOMISED filename so
	 * stored files are unguessable. The original filename is returned for display
	 * only and never used on disk.
	 *
	 * The move itself is done by WordPress' own uploader, `wp_handle_upload()`,
	 * pointed at the protected directory for the duration of the call
	 * ({@see move_into_storage()}). The directory is still the plugin's own
	 * (`uploads/vakanssi` by default; only the VAKANSSI_STORAGE_DIR
	 * constant or the `vakanssi/storage/base_dir` filter moves it), the name
	 * is still random, the mode is still narrowed to 0600, and the result is
	 * verified to sit inside that directory before it is trusted.
	 *
	 * @param array<string, mixed> $file A single $_FILES entry.
	 * @return array<string, mixed>|\WP_Error Stored metadata, or an error.
	 */
	public function store_upload( array $file ) {
		$check = $this->validate_upload( $file );
		if ( is_wp_error( $check ) ) {
			return $check;
		}

		$name = self::safe_filename( (string) $file['name'] );

		$dir = $this->base_dir();
		if ( ! $this->has_valid_location() || ! wp_mkdir_p( $dir ) ) {
			return new \WP_Error( 'vakanssi_storage', __( 'The upload directory is not writable.', 'vakanssi' ) );
		}
		$this->ensure();

		$stored = bin2hex( random_bytes( 16 ) ) . '.' . $check['ext'];

		$dest = $this->move_into_storage( $file, $dir, $stored );
		if ( is_wp_error( $dest ) ) {
			return $dest;
		}

		// Restrict to owner read/write only (0600); the file is served solely
		// through the authenticated endpoint. wp_handle_upload() already set the
		// mode from the directory's (0700 => 0600), but a directory whose mode
		// could not be narrowed (see ensure()) would hand the file 0644, so
		// narrow it here regardless. On hosts that reject 0600 (e.g. some
		// group-permission setups) fall back to stripping group/other access
		// from the directory's own mode — never widening beyond it.
		// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- restricting permissions on a freshly-created private file.
		if ( ! chmod( $dest, 0600 ) ) {
			chmod( $dest, fileperms( $dir ) & 0600 );
		}
		// phpcs:enable WordPress.WP.AlternativeFunctions.file_system_operations_chmod

		return array(
			'path'     => $stored,
			'filename' => $name,
			'mime'     => $check['type'],
			'size'     => (int) $file['size'],
			'hash'     => (string) hash_file( 'sha256', $dest ),
		);
	}

	/**
	 * Move an already-validated upload into the protected directory through
	 * `wp_handle_upload()`.
	 *
	 * WordPress' uploader takes its destination from `wp_upload_dir()`, which
	 * is filterable, so the protected directory is installed as the upload dir
	 * for exactly this one call: an `upload_dir` filter at PHP_INT_MAX (so it
	 * wins over any other plugin's relocation of the media library), attached
	 * immediately before and removed in a `finally` immediately after. The
	 * uploader is told not to expect a wp-admin form post (`test_form`), to
	 * re-check the type against the SAME allowlist {@see validate_upload()}
	 * used (`test_type` + `mimes`), and to name the file with the random name
	 * generated here (`unique_filename_callback`). Its own genuine-upload test
	 * (`is_uploaded_file()`) and `move_uploaded_file()` call still run.
	 *
	 * Because this goes through core's uploader, other plugins observe the
	 * upload: `wp_handle_upload_prefilter` runs before the move and the
	 * `wp_handle_upload` filter after it, and either can alter or veto the
	 * file. So the result is NOT taken on trust: the file must resolve
	 * (realpath) inside the protected directory under the name chosen here,
	 * or the store fails closed and whatever did land in the directory is
	 * removed. Nothing outside the directory is ever deleted on the strength
	 * of a filter's return value.
	 *
	 * Any failure is reported to the caller as one generic, candidate-safe
	 * error; the uploader's own messages can name server paths and are never
	 * surfaced.
	 *
	 * @param array<string, mixed> $file   A validated $_FILES entry.
	 * @param string               $dir    The protected directory.
	 * @param string               $stored The random target filename.
	 * @return string|\WP_Error Absolute path of the stored file, or an error.
	 */
	private function move_into_storage( array $file, $dir, $stored ) {
		// The uploader lives in wp-admin; the public apply form runs on the
		// front end, where it is not loaded. Canonical WP idiom for loading it;
		// admin_url() returns a URL, not a filesystem path.
		if ( ! function_exists( 'wp_handle_upload' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		$dir  = untrailingslashit( $dir );
		$dest = $dir . '/' . $stored;

		// The protected directory has no public URL by design; the url keys
		// exist only because the uploader concatenates them.
		$scope = static function () use ( $dir ) {
			return array(
				'path'    => $dir,
				'url'     => '',
				'subdir'  => '',
				'basedir' => $dir,
				'baseurl' => '',
				'error'   => false,
			);
		};

		$overrides = array(
			'action'                   => $this->upload_action(),
			'test_form'                => false,
			'test_type'                => true,
			'mimes'                    => $this->allowed_mimes(),
			'unique_filename_callback' => static function () use ( $stored ) {
				return $stored;
			},
			'upload_error_handler'     => static function ( &$upload, $message ) {
				return array( 'error' => (string) $message );
			},
		);

		add_filter( 'upload_dir', $scope, PHP_INT_MAX );
		try {
			$result = wp_handle_upload( $file, $overrides );
		} finally {
			remove_filter( 'upload_dir', $scope, PHP_INT_MAX );
		}

		$reported = is_array( $result ) && empty( $result['error'] ) && ! empty( $result['file'] ) ? (string) $result['file'] : '';
		$landed   = $this->resolve_in( $dir, $stored );

		if ( '' !== $reported && false !== $landed && realpath( $reported ) === $landed ) {
			return $landed;
		}

		// Fail closed. Remove our own target and, if it sits inside the
		// protected directory, whatever the uploader reported; never anything
		// outside it.
		$realdir = realpath( $dir );
		foreach ( array_unique( array( $dest, $reported ) ) as $stray ) {
			$real = '' !== $stray ? realpath( $stray ) : false;
			if ( false !== $real && false !== $realdir && is_file( $real ) && 0 === strpos( $real, trailingslashit( $realdir ) ) ) {
				wp_delete_file( $real );
			}
		}

		return new \WP_Error( 'vakanssi_move', __( 'The file could not be stored.', 'vakanssi' ) );
	}

	/**
	 * The uploader action `wp_handle_upload()` runs under.
	 *
	 * `wp_handle_upload` in production: core then requires the file to be a
	 * real PHP upload (`is_uploaded_file()`) and moves it with
	 * `move_uploaded_file()`. {@see is_genuine_upload()} mirrors the same
	 * switch so {@see validate_upload()} and the uploader can never disagree.
	 *
	 * TEST SEAM. `is_uploaded_file()` can never be true outside a real HTTP
	 * upload, so nothing could drive the real write path from the test suite.
	 * A test double subclasses this class and returns `wp_handle_sideload`,
	 * under which core (and this class) accept any readable file and move it
	 * with copy + unlink. That is the only difference the double introduces;
	 * every other gate runs unchanged. This is deliberately a protected method
	 * and not a filter: production code never instantiates a subclass, and no
	 * hook can switch the running instance to the lenient action.
	 *
	 * @return string 'wp_handle_upload' or 'wp_handle_sideload'.
	 */
	protected function upload_action() {
		return 'wp_handle_upload';
	}

	/**
	 * Whether $tmp_name is a file this request may store: a genuine PHP upload
	 * in production, exactly the test `_wp_handle_upload()` applies for the
	 * same action ({@see upload_action()}).
	 *
	 * @param string $tmp_name The $_FILES tmp_name.
	 * @return bool
	 */
	private function is_genuine_upload( $tmp_name ) {
		if ( 'wp_handle_upload' === $this->upload_action() ) {
			return is_uploaded_file( $tmp_name );
		}

		return is_readable( $tmp_name );
	}

	/**
	 * Resolve a stored relative filename to a safe absolute path within storage.
	 *
	 * Looks in the current folder first, then in each previous one
	 * ({@see lookup_dirs()}), so a CV stored before VAKANSSI_STORAGE_DIR changed
	 * is still found where it was left. Rejects anything that escapes the
	 * folder it resolved in (path traversal) or does not exist.
	 *
	 * @param string $stored Stored relative filename.
	 * @return string|false Absolute path, or false when invalid.
	 */
	public function resolve_path( $stored ) {
		// Strip any directory components; only a bare filename is ever valid.
		$stored = basename( (string) $stored );
		if ( '' === $stored ) {
			return false;
		}

		$this->track_custom_root();
		if ( ! $this->has_valid_location() ) {
			return false;
		}

		// The current folder answers almost every call (each download, the
		// exporter's loop), so the previous ones are only listed when it
		// does not hold the file.
		$path = $this->resolve_in( $this->base_dir(), $stored );
		if ( false !== $path ) {
			return $path;
		}
		foreach ( $this->previous_dirs() as $dir ) {
			$path = $this->resolve_in( $dir, $stored );
			if ( false !== $path ) {
				return $path;
			}
		}

		return false;
	}

	/**
	 * Resolve a bare filename inside one base dir with realpath containment.
	 *
	 * @param string $base   Base directory.
	 * @param string $stored Bare stored filename (already basename()d).
	 * @return string|false Absolute path, or false when invalid/absent.
	 */
	private function resolve_in( $base, $stored ) {
		// realpath() throws on a NUL byte on PHP 8 (and warns on 7.4): such a
		// name, only ever from a tampered row, resolves to nothing.
		if ( false !== strpos( (string) $stored, "\0" ) ) {
			return false;
		}
		$real     = realpath( trailingslashit( $base ) . $stored );
		$realbase = realpath( $base );

		if ( false === $real || false === $realbase || 0 !== strpos( $real, trailingslashit( $realbase ) ) || ! is_file( $real ) ) {
			return false;
		}

		return $real;
	}

	/**
	 * Every copy of a stored file across the lookup folders: a site owner who
	 * copied (rather than moved) CVs into a new folder has two, and an erasure
	 * must remove both.
	 *
	 * @param array<int, string> $dirs   Folders from {@see lookup_dirs()}.
	 * @param string             $stored Bare stored filename.
	 * @return array<int, string> Real paths, no duplicates.
	 */
	private function locate_all( array $dirs, $stored ) {
		$found = array();
		foreach ( $dirs as $dir ) {
			$path = $this->resolve_in( $dir, $stored );
			if ( false !== $path ) {
				$found[ $path ] = $path;
			}
		}

		return array_values( $found );
	}

	/**
	 * Delete a stored file's bytes. Returns true when the file is confirmed gone
	 * (deleted, or not found) and its DB pointer may be dropped; false when the
	 * file still exists after the attempt (e.g. a permissions error), so callers
	 * keep the row rather than orphan the bytes.
	 *
	 * A thin boolean-contract wrapper over {@see delete_stored_status()} kept for
	 * existing callers (the intake and importer rollbacks, attach_file()'s DB
	 * failure): 'missing' and 'unresolvable' both count as "safe to drop the DB
	 * pointer" here. A caller that must tell "deleted" from "not found" (the
	 * erasure and retention paths, {@see \Vakanssi\Modules\Pipeline\ApplicationService::delete()})
	 * calls {@see delete_stored_status()} directly instead.
	 *
	 * @param string $stored_path Stored relative filename.
	 * @return bool
	 */
	public function delete_stored( $stored_path ) {
		return 'failed' !== $this->delete_stored_status( $stored_path );
	}

	/**
	 * Attempt to delete a stored file's bytes and report which of four distinct
	 * outcomes occurred — the fine-grained counterpart to {@see delete_stored()},
	 * needed because "we could not find the file" and "we found it and could not
	 * remove it" call for different caller behaviour (see
	 * {@see \Vakanssi\Modules\Pipeline\ApplicationService::delete()}).
	 *
	 * Looks in every folder {@see lookup_dirs()} names (the current one and the
	 * previous ones) and deletes every copy it finds:
	 *
	 *  - `deleted`:       every copy found was unlinked.
	 *  - `missing`:       no folder held the file, and the current folder
	 *                     exists. The bytes are not where Vakanssi stores or
	 *                     stored them: already deleted, or moved somewhere it
	 *                     does not know. NOT proof of erasure.
	 *  - `unresolvable`:  no folder held the file and the current folder does
	 *                     not exist (most likely VAKANSSI_STORAGE_DIR or a
	 *                     `vakanssi/storage/base_dir` filter changed), or the
	 *                     storage location is not valid
	 *                     ({@see has_valid_location()}), so nothing was looked
	 *                     for at all. A caller that would drop the file's row
	 *                     must not take this last case as "not found": it
	 *                     probes {@see deletability_status()} first, which
	 *                     answers `undeletable` while the location is invalid.
	 *  - `failed`:        a copy was found and unlink was attempted, but bytes
	 *                     survive (e.g. a permissions error).
	 *
	 * @param string $stored_path Stored relative filename.
	 * @return string One of 'deleted', 'missing', 'unresolvable', 'failed'.
	 */
	public function delete_stored_status( $stored_path ) {
		$stored = basename( (string) $stored_path );
		if ( '' === $stored ) {
			return 'missing';
		}

		$dirs  = $this->lookup_dirs();
		$paths = $this->locate_all( $dirs, $stored );
		if ( array() !== $paths ) {
			foreach ( $paths as $path ) {
				wp_delete_file( $path );
			}
			foreach ( $paths as $path ) {
				if ( file_exists( $path ) ) {
					return 'failed';
				}
			}

			return 'deleted';
		}

		return $this->absent_status( $dirs );
	}

	/**
	 * Non-destructively probe whether {@see delete_stored_status()} would be
	 * able to remove a stored file's bytes — WITHOUT deleting anything. Used
	 * by callers that must delete SEVERAL files as one all-or-nothing unit
	 * (see {@see \Vakanssi\Modules\Pipeline\ApplicationService::delete()}): a
	 * pre-flight pass over every file lets a permissions problem on file N
	 * abort BEFORE files 1..N-1 are destroyed, rather than discovering it only
	 * after some of them are already gone.
	 *
	 * Mirrors {@see delete_stored_status()} exactly (same {@see lookup_dirs()}
	 * and {@see locate_all()} calls, every copy in every folder) but never
	 * calls `unlink()`:
	 *
	 *  - `deletable`:    every copy found sits in a writable folder and is
	 *                    itself writable: unlink() is expected to succeed.
	 *  - `undeletable`:  at least one copy's folder (or the copy itself) is NOT
	 *                    writable: unlink() is expected to FAIL (e.g. a
	 *                    read-only previous folder). Also the answer for
	 *                    every file while the storage location is not valid
	 *                    ({@see has_valid_location()}): no folder is searched
	 *                    then, so a CV sitting in a reachable folder cannot be
	 *                    deleted, and dropping its row would lose the only
	 *                    record of where it is. Fail closed until the owner
	 *                    fixes the location.
	 *  - `missing`:      as for delete_stored_status().
	 *  - `unresolvable`: as for delete_stored_status(), with a valid location
	 *                    whose current folder does not exist.
	 *
	 * A genuine race (permissions changing between this probe and the real
	 * delete moments later) is still possible; `delete_stored_status()`'s own
	 * `'failed'` outcome remains the safety net for that residual case.
	 *
	 * @param string $stored_path Stored relative filename.
	 * @return string One of 'deletable', 'undeletable', 'missing', 'unresolvable'.
	 */
	public function deletability_status( $stored_path ) {
		$stored = basename( (string) $stored_path );
		if ( '' === $stored ) {
			return 'missing';
		}

		if ( ! $this->has_valid_location() ) {
			return 'undeletable';
		}

		$dirs  = $this->lookup_dirs();
		$paths = $this->locate_all( $dirs, $stored );
		if ( array() !== $paths ) {
			foreach ( $paths as $path ) {
				if ( ! wp_is_writable( dirname( $path ) ) || ! wp_is_writable( $path ) ) {
					return 'undeletable';
				}
			}

			return 'deletable';
		}

		return $this->absent_status( $dirs );
	}

	/**
	 * The outcome for a file no lookup folder holds: 'missing' when the
	 * current folder (the first of $dirs) exists, 'unresolvable' when it does
	 * not or the location is not valid (no folders at all). Decided by the
	 * current folder alone, so the audit row says which problem an operator
	 * has: a file gone from a working folder, or a storage folder that is not
	 * there.
	 *
	 * @param array<int, string> $dirs Folders from {@see lookup_dirs()}.
	 * @return string
	 */
	private function absent_status( array $dirs ) {
		return ( array() !== $dirs && is_dir( $dirs[0] ) ) ? 'missing' : 'unresolvable';
	}

	/**
	 * The folders {@see resolve_path()} and the delete pair look in: the
	 * current one first, then the previous ones ({@see previous_dirs()}).
	 * Nothing at all while the location is not valid: a relative path names
	 * no fixed place, so no lookup is attempted anywhere. Public so the
	 * importer's old-file cleanup can keep away from every one of them
	 * ({@see \Vakanssi\Modules\Import\LegacyFiles::folders()}).
	 *
	 * @return array<int, string>
	 */
	public function lookup_dirs() {
		$this->track_custom_root();

		if ( ! $this->has_valid_location() ) {
			return array();
		}

		return array_merge( array( $this->base_dir() ), $this->previous_dirs() );
	}

	/**
	 * Remember the VAKANSSI_STORAGE_DIR root when it changes: the value seen
	 * before becomes the previous root ({@see ROOTS_OPTION}). Only a usable
	 * value (absolute, more than `/`) is ever remembered; a relative or empty
	 * one counts as "no custom root", so the last usable root is kept as the
	 * previous one through it. One option read per call (cached), and a write
	 * only on a change. Nothing is moved or copied.
	 *
	 * A record whose `current` is this site's constant is kept even when the
	 * install identity differs ({@see roots_state()}): a site answering under
	 * a second host name must not forget its previous folder.
	 *
	 * @return void
	 */
	private function track_custom_root() {
		$now   = $this->configured_root();
		$state = $this->roots_state();

		if ( $now === $state['current'] ) {
			return;
		}

		vakanssi_update_option(
			self::ROOTS_OPTION,
			array(
				'current'  => $now,
				'previous' => '' !== $state['current'] ? $state['current'] : $state['previous'],
				'site'     => self::install_identity(),
			)
		);
	}

	/**
	 * Which install a remembered root belongs to: the site's home address
	 * without its scheme or a leading `www.` (host, port and path, lower case)
	 * and its WordPress folder. A staging copy or clone changes at least one,
	 * so the live site's previous folder recorded in a copied option is not
	 * searched or deleted from the copy; the same site moving to https, or
	 * adding or dropping `www.`, keeps its record.
	 *
	 * @return string
	 */
	private static function install_identity() {
		$home = wp_parse_url( (string) get_option( 'home' ) );
		$home = is_array( $home ) ? $home : array();
		$host = strtolower( isset( $home['host'] ) ? (string) $home['host'] : '' );
		if ( 0 === strpos( $host, 'www.' ) ) {
			$host = (string) substr( $host, 4 );
		}
		$port = isset( $home['port'] ) ? ':' . (int) $home['port'] : '';
		$path = isset( $home['path'] ) ? untrailingslashit( strtolower( (string) $home['path'] ) ) : '';

		return $host . $port . $path . '|' . untrailingslashit( wp_normalize_path( ABSPATH ) );
	}

	/**
	 * This site's VAKANSSI_STORAGE_DIR as a root that may be remembered: the
	 * configured value without a trailing slash when it is usable, else ''.
	 *
	 * @return string
	 */
	private function configured_root() {
		return $this->configured_value_usable() ? untrailingslashit( $this->configured_dir() ) : '';
	}

	/**
	 * The remembered roots, each '' unless it passes {@see usable_root_value()},
	 * and both '' when the record belongs to another install.
	 *
	 * The record is this site's when it was written under this install's
	 * identity ({@see install_identity()}), or when its `current` is this
	 * site's own constant. The identity is built from the home address, which
	 * some sites take from the request's host (several domains, or system
	 * cron through WP-CLI), so the same site can answer under another
	 * identity; its constant does not change with the host. A copy of the
	 * database on an install with a different constant, or with none, still
	 * reads nothing. A copy with the same constant on the same server already
	 * shares the live site's current folder; on another server that path,
	 * and the previous one, name that server's own folders.
	 *
	 * @return array{current: string, previous: string}
	 */
	private function roots_state() {
		$raw   = vakanssi_option( self::ROOTS_OPTION, array() );
		$state = array(
			'current'  => '',
			'previous' => '',
		);
		if ( ! is_array( $raw ) ) {
			return $state;
		}
		$ours = isset( $raw['site'] ) && self::install_identity() === $raw['site'];
		if ( ! $ours ) {
			$constant = $this->configured_root();
			$ours     = '' !== $constant
				&& isset( $raw['current'] )
				&& self::usable_root_value( $raw['current'] )
				&& untrailingslashit( $raw['current'] ) === $constant;
		}
		// Recorded for another install (a copy of this site's database): none
		// of it is this site's history.
		if ( ! $ours ) {
			return $state;
		}
		foreach ( array_keys( $state ) as $key ) {
			if ( isset( $raw[ $key ] ) && self::usable_root_value( $raw[ $key ] ) ) {
				$state[ $key ] = untrailingslashit( $raw[ $key ] );
			}
		}

		return $state;
	}

	/**
	 * Whether a remembered root value may name a folder at all: a string that
	 * is an absolute path ({@see is_absolute_path()}), more than the filesystem
	 * root, with no `..` segment.
	 *
	 * @param mixed $value Value read from the option.
	 * @return bool
	 */
	private static function usable_root_value( $value ) {
		return is_string( $value )
			&& self::is_absolute_path( $value )
			&& ! self::is_filesystem_root( $value )
			&& 1 !== preg_match( '#(?:^|[/\\\\])\.\.(?:[/\\\\]|$)#', $value );
	}

	/**
	 * Folders where this site's CVs may have been stored before the current
	 * location: the default folder (`uploads/vakanssi`) and the custom root
	 * used before the current one ({@see ROOTS_OPTION}), each with this
	 * site's own `site-<id>` segment on multisite, as {@see base_dir()} applies
	 * it, so a lookup never reaches another site's folder.
	 *
	 * On the main site of a network, also those roots WITHOUT the segment: a
	 * single site converted into a network stored its CVs in the root itself
	 * until the conversion made its folder `site-1`. Only a root carrying the
	 * storage marker counts, and only single-site storage writes the marker
	 * into a root (a network writes it into each `site-<id>` folder), so the
	 * root of a network that never was a single site is never searched.
	 * Lookups name this site's own stored files, and another site's files sit
	 * in its own `site-<id>` folder, which a lookup in the root never enters.
	 *
	 * Each is used only when {@see usable_previous_dir()} proves it is one of
	 * this plugin's storage folders. The current folder is never listed here.
	 * Read and delete only: nothing is ever copied or moved into or out of
	 * them; the site owner moves the files.
	 *
	 * @return array<int, string> Real paths, no duplicates.
	 */
	private function previous_dirs() {
		return array_values( array_filter( $this->previous_dirs_by_kind() ) );
	}

	/**
	 * {@see previous_dirs()} keyed by where each came from: `default` (this
	 * site's own uploads folder) and `custom` (the remembered root), each a
	 * real path or '' when absent, unusable or the current folder itself.
	 * On the main site of a network, `network_current`, `network_default` and
	 * `network_custom` are the same roots (the current one included) without
	 * the `site-<id>` segment: where the site stored its CVs before it became
	 * a network.
	 *
	 * @return array{default: string, custom: string, network_current: string, network_default: string, network_custom: string}
	 */
	private function previous_dirs_by_kind() {
		$dirs = array(
			'default'         => '',
			'custom'          => '',
			'network_current' => '',
			'network_default' => '',
			'network_custom'  => '',
		);
		if ( ! $this->has_valid_location() ) {
			return $dirs;
		}

		$current = realpath( (string) $this->base_dir() );
		foreach ( $this->previous_candidates() as $kind => $path ) {
			$real = $this->usable_previous_dir( $path );
			if ( false !== $real && $real !== $current && ! in_array( $real, $dirs, true ) ) {
				$dirs[ $kind ] = $real;
			}
		}

		return $dirs;
	}

	/**
	 * The paths {@see previous_dirs_by_kind()} checks, before any check:
	 * each root (not itself a link) with this site's segment, or bare for
	 * the `network_*` kinds. Empty while the location is not valid.
	 *
	 * @return array<string, string> Paths keyed by kind.
	 */
	private function previous_candidates() {
		$paths = array();
		foreach ( $this->previous_roots() as $kind => $root ) {
			list( $root, $tail ) = $root;
			if ( is_link( untrailingslashit( $root ) ) ) {
				continue;
			}
			$paths[ $kind ] = untrailingslashit( $root ) . ( '' !== $tail ? '/' . $tail : '' );
		}

		return $paths;
	}

	/**
	 * Earlier folders this site remembers that are links, or sit in a root
	 * that is one: {@see previous_candidates()} leaves them out, and nothing
	 * is deleted through an earlier root, or its site folder, that is itself
	 * a link, so CVs behind one cannot be accounted for. (A current root that
	 * is a link, or an earlier root whose parent is one, is deleted through.)
	 *
	 * @return array<int, string> Paths.
	 */
	private function previous_link_paths() {
		$paths = array();
		foreach ( $this->previous_roots() as $root ) {
			list( $root, $tail ) = $root;

			$path = untrailingslashit( $root ) . ( '' !== $tail ? '/' . $tail : '' );
			if ( is_link( untrailingslashit( $root ) ) || is_link( $path ) ) {
				$paths[] = $path;
			}
		}

		return $paths;
	}

	/**
	 * The roots {@see previous_candidates()} builds paths from, keyed by
	 * kind: `array( root, tail )`, the tail being this site's segment or ''
	 * for the `network_*` kinds. Empty while the location is not valid.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	private function previous_roots() {
		if ( ! $this->has_valid_location() ) {
			return array();
		}

		$segment = $this->site_segment();
		$state   = $this->roots_state();
		$roots   = array(
			'default' => array( $this->default_base_dir(), $segment ),
			'custom'  => array( $state['previous'], $segment ),
		);
		// Only the main site of the main network kept its uploads folder
		// through the conversion (core gives every other site
		// `uploads/sites/<id>`), so only it can have CVs in the bare root.
		if ( '' !== $segment && is_multisite() && is_main_site() && is_main_network() ) {
			$roots['network_current'] = array( $this->storage_root(), '' );
			$roots['network_default'] = array( $this->default_base_dir(), '' );
			$roots['network_custom']  = array( $state['previous'], '' );
		}

		return array_filter(
			$roots,
			static function ( $root ) {
				return '' !== $root[0];
			}
		);
	}

	/**
	 * A previous folder's real path when it is proven to be this plugin's own
	 * storage folder, false otherwise. The remembered root comes from an
	 * option, so it is checked the way the recursive delete checks its
	 * target: an absolute path ({@see usable_root_value()}) that is not itself
	 * a symlink, resolves to an existing directory, is not the filesystem root,
	 * a WordPress folder or one containing it ({@see is_unsafe_delete_target()}),
	 * and carries the storage marker ({@see owns_dir()}).
	 *
	 * @param string $dir Folder path.
	 * @return string|false
	 */
	private function usable_previous_dir( $dir ) {
		if ( ! self::usable_root_value( $dir ) || is_link( $dir ) ) {
			return false;
		}

		$real = realpath( $dir );
		if ( false === $real || ! is_dir( $real ) || $this->is_unsafe_delete_target( $real ) || ! $this->owns_dir( $real ) ) {
			return false;
		}

		return $real;
	}

	/**
	 * How many stored files are still in each previous folder, for Site Health
	 * and the Tools status card only (never on an ordinary page load). Reads at
	 * most {@see PREVIOUS_COUNT_LIMIT} entries per folder and says so with
	 * `more`. Guard files and dotfiles are not counted.
	 *
	 * @return array<int, array{path: string, count: int, more: bool}> Only
	 *         folders that still hold at least one file.
	 */
	public function previous_location_counts() {
		$found = array();
		foreach ( $this->previous_dirs() as $dir ) {
			try {
				$entries = new \FilesystemIterator( $dir, \FilesystemIterator::SKIP_DOTS );
			} catch ( \UnexpectedValueException $e ) {
				continue;
			}

			$count   = 0;
			$visited = 0;
			$more    = false;
			foreach ( $entries as $entry ) {
				if ( ++$visited > self::PREVIOUS_COUNT_LIMIT ) {
					$more = true;
					break;
				}
				$name = $entry->getFilename();
				if ( $entry->isLink() || ! $entry->isFile() || '.' === substr( $name, 0, 1 ) || in_array( $name, self::GUARD_FILES, true ) ) {
					continue;
				}
				++$count;
			}

			if ( $count > 0 ) {
				$found[] = array(
					'path'  => $dir,
					'count' => $count,
					'more'  => $more,
				);
			}
		}

		return $found;
	}

	/**
	 * One plain-text sentence per previous folder that still holds CVs, for
	 * Site Health and the Tools status card. Not escaped.
	 *
	 * @return array<int, string>
	 */
	public function previous_location_notes() {
		$notes = array();
		foreach ( $this->previous_location_counts() as $found ) {
			$number = number_format_i18n( $found['count'] ) . ( $found['more'] ? '+' : '' );
			$note   = sprintf(
				/* translators: 1: number of CV files, 2: the previous folder, 3: the current storage folder. */
				_n(
					'%1$s CV is still in the previous folder %2$s. Vakanssi still finds it there, but new CVs are stored in %3$s. Move it into that folder when you can.',
					'%1$s CVs are still in the previous folder %2$s. Vakanssi still finds them there, but new CVs are stored in %3$s. Move them into that folder when you can.',
					$found['count'],
					'vakanssi'
				),
				$number,
				$found['path'],
				untrailingslashit( (string) $this->base_dir() )
			);
			// A previous folder inside the website is served like any other
			// folder there, and the deny rule written for it only works where
			// the server reads it, so say so until the CVs are moved.
			if ( '' !== $this->public_url_of( $found['path'], true ) ) {
				$note .= ' ' . __( 'Until you move them, the files in that folder may be downloadable directly on some servers.', 'vakanssi' );
			}
			$notes[] = $note;
		}

		return $notes;
	}

	/**
	 * Write the Apache deny rule (covers 2.2 and 2.4).
	 *
	 * @param string $dir Directory path.
	 * @return void
	 */
	private function write_htaccess( $dir ) {
		$contents = "# Generated by Vakanssi. Deny direct access to candidate files.\n"
			. "<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n"
			. "<IfModule !mod_authz_core.c>\n\tOrder allow,deny\n\tDeny from all\n</IfModule>\n";

		$this->put_contents( trailingslashit( $dir ) . '.htaccess', $contents );
	}

	/**
	 * Write a silent index.php so the directory cannot be listed.
	 *
	 * @param string $dir Directory path.
	 * @return void
	 */
	private function write_index_guard( $dir ) {
		$this->put_contents( trailingslashit( $dir ) . 'index.php', "<?php\n// Silence is golden.\n" );
	}

	/**
	 * Write an empty index.html, for servers that list a directory unless it
	 * holds an index file they serve without PHP.
	 *
	 * @param string $dir Directory path.
	 * @return void
	 */
	private function write_index_html( $dir ) {
		$this->put_contents( trailingslashit( $dir ) . 'index.html', '' );
	}

	/**
	 * Write the Nginx snippet to a reference file inside the directory.
	 *
	 * @param string $dir Directory path.
	 * @return void
	 */
	private function write_nginx_reference( $dir ) {
		$snippet = $this->nginx_snippet();
		if ( '' === $snippet ) {
			return;
		}
		$this->put_contents( trailingslashit( $dir ) . self::PROBE_FILE, $snippet . "\n" );
	}

	/**
	 * Whether a directory carries our ownership sentinel (i.e. we created it).
	 *
	 * @param string $dir Directory path.
	 * @return bool
	 */
	public function owns_dir( $dir ) {
		return is_file( trailingslashit( $dir ) . self::SENTINEL );
	}

	/**
	 * What a storage folder provably is, for the site it is expected to
	 * belong to. Read-only.
	 *
	 * Two callers. When $expected_owner is the current site, the folder is
	 * that site's own (as {@see delete_storage()} asks), and `ours` is exactly
	 * the guard delete_storage() has always applied: a real path, not a link,
	 * not an unsafe target, marker present. When it is another site's id (a
	 * deleted site's folder), `ours` is stricter: the marker is listed AND is
	 * a file, every entry can be looked at, and the folder is not the current
	 * site's own folder (that one is `never_ours`).
	 *
	 * `absent` is proven, never assumed: walking up from $path to the
	 * nearest ancestor that can be listed, that listing does not hold the
	 * next path part, the ancestor can be searched, and the next part then
	 * does not resolve (`file_exists()`, `is_link()`). The filesystem's own
	 * name matching decides, not a spelling comparison of ours: a
	 * case-insensitive or normalising filesystem resolves another spelling
	 * of an existing folder, and an ancestor that can be listed but not
	 * searched cannot answer at all, so that is `unknown`; so is a listing
	 * holding an entry PHP cannot resolve (a link out of open_basedir may be
	 * the folder under another spelling). A missing
	 * `file_exists()` alone is never the proof: it is also false behind an
	 * unsearchable folder. The walk stays inside a known base
	 * ({@see known_bases()}), compared as path text, and a walk that would
	 * leave the base is `unknown`.
	 *
	 * A folder that can be listed but whose marker is not a file (a folder
	 * without the search bit, mode 0600) is `unknown`, never `never_ours`.
	 *
	 * @param string $path            Folder path.
	 * @param int    $expected_owner  Id of the site the folder belongs to.
	 * @param bool   $strict_unmarked Treat a readable folder without the marker
	 *                                as `never_ours` only when nothing but guard
	 *                                files is in it; anything else makes it
	 *                                `unknown`, naming that entry. For a
	 *                                deleted site's uploads folder, which
	 *                                core's own deletion empties of the marker
	 *                                and guards but not of a file it could not
	 *                                remove.
	 * @return array{outcome: string, path: string} `path` is the folder or
	 *         entry that left it `unknown`, '' for any other outcome.
	 */
	public function classify_dir( $path, $expected_owner, $strict_unmarked = false ) {
		$result = $this->classify( $path, $expected_owner, $strict_unmarked );
		unset( $result['real'] );

		return $result;
	}

	/**
	 * {@see classify_dir()}, plus the real path an `ours` result was proven
	 * on (`real`), so a delete acts on exactly that path.
	 *
	 * @param string $path            Folder path.
	 * @param int    $expected_owner  Id of the site the folder belongs to.
	 * @param bool   $strict_unmarked See classify_dir().
	 * @return array{outcome: string, path: string, real?: string}
	 */
	private function classify( $path, $expected_owner, $strict_unmarked ) {
		$path = untrailingslashit( (string) $path );
		if ( '' === $path || false !== strpos( $path, '://' ) || ! self::is_absolute_path( $path, $this->on_windows() ) || self::is_filesystem_root( $path ) ) {
			return $this->outcome( self::OUTCOME_UNKNOWN, $path );
		}

		$own = get_current_blog_id() === (int) $expected_owner;
		if ( $own ) {
			// The guard delete_storage() applies, unchanged.
			$real = realpath( $path );
			if ( false !== $real && ! is_link( $path ) && ! $this->is_unsafe_delete_target( $real ) && $this->owns_dir( $real ) ) {
				return $this->outcome( self::OUTCOME_OURS ) + array( 'real' => $real );
			}
		}

		if ( is_link( $path ) ) {
			return $this->outcome( self::OUTCOME_NEVER_OURS );
		}

		$entries = ( is_dir( $path ) && is_readable( $path ) ) ? scandir( $path ) : false;
		if ( false === $entries ) {
			return $this->absent_or_unknown( $path );
		}

		$real = realpath( $path );
		if ( false === $real ) {
			return $this->outcome( self::OUTCOME_UNKNOWN, $path );
		}
		if ( $this->is_unsafe_delete_target( $real ) ) {
			return $this->outcome( self::OUTCOME_NEVER_OURS );
		}
		if ( ! $own && realpath( (string) $this->base_dir() ) === $real ) {
			return $this->outcome( self::OUTCOME_NEVER_OURS );
		}

		$entries = array_values( array_diff( $entries, array( '.', '..' ) ) );
		if ( ! in_array( self::SENTINEL, $entries, true ) ) {
			if ( $strict_unmarked ) {
				foreach ( $entries as $entry ) {
					if ( ! in_array( $entry, self::GUARD_FILES, true ) ) {
						return $this->outcome( self::OUTCOME_UNKNOWN, $path . '/' . $entry );
					}
				}
			}

			return $this->outcome( self::OUTCOME_NEVER_OURS );
		}

		// Listed but not a file to PHP: the folder cannot be searched.
		if ( $own || ! is_file( $real . '/' . self::SENTINEL ) ) {
			return $this->outcome( self::OUTCOME_UNKNOWN, $path );
		}
		// No setup is known to reach this check on its own: looking at an
		// entry needs only the search bit on this folder, which the marker
		// check above already proved, and a link is caught by is_link(). It
		// stays for an entry removed or replaced between the listing and
		// here.
		foreach ( $entries as $entry ) {
			$entry_path = $real . '/' . $entry;
			if ( ! is_link( $entry_path ) && ! file_exists( $entry_path ) ) {
				return $this->outcome( self::OUTCOME_UNKNOWN, $path . '/' . $entry );
			}
		}

		return $this->outcome( self::OUTCOME_OURS ) + array( 'real' => $real );
	}

	/**
	 * `absent` only when, at the nearest ancestor of $path inside a known
	 * base that can be listed: the exact next path part is not listed, the
	 * ancestor can be searched, the next part does not resolve
	 * (`file_exists()`, `is_link()`), and every entry it lists does resolve.
	 * `unknown` otherwise.
	 *
	 * @param string $path Folder path that could not be listed.
	 * @return array{outcome: string, path: string}
	 */
	private function absent_or_unknown( $path ) {
		$base = '';
		foreach ( $this->known_bases() as $candidate ) {
			if ( 0 === strpos( $path . '/', $candidate . '/' ) && $candidate !== $path && ( '' === $base || strlen( $candidate ) < strlen( $base ) ) ) {
				$base = $candidate;
			}
		}
		if ( '' === $base ) {
			return $this->outcome( self::OUTCOME_UNKNOWN, $path );
		}

		$current = $path;
		while ( true ) {
			$parent = dirname( $current );
			if ( $parent === $current || ( $parent !== $base && 0 !== strpos( $parent . '/', $base . '/' ) ) ) {
				return $this->outcome( self::OUTCOME_UNKNOWN, $path );
			}
			$entries = ( is_dir( $parent ) && is_readable( $parent ) ) ? scandir( $parent ) : false;
			if ( false !== $entries ) {
				// Absent only when the filesystem itself says so: the exact
				// name is not listed, the ancestor can be searched (resolving
				// `<ancestor>/.` needs its search bit), and the path then does
				// not resolve. On a case-insensitive or normalising filesystem
				// its own name matching decides whether another spelling is
				// the same folder, so no folding of ours is relied on; a
				// listable but unsearchable ancestor cannot answer, so it is
				// unknown. listed_near() is only an extra reason for unknown.
				$name = basename( $current );
				if ( in_array( $name, $entries, true )
					|| ! file_exists( $parent . '/.' )
					|| file_exists( $current )
					|| is_link( $current )
					|| self::listed_near( $name, $entries )
					|| ! self::entries_resolve( $parent, $entries )
				) {
					return $this->outcome( self::OUTCOME_UNKNOWN, $path );
				}

				return $this->outcome( self::OUTCOME_ABSENT );
			}
			$current = $parent;
		}
	}

	/**
	 * Whether PHP can resolve every entry of a listing: an entry it cannot
	 * look at (a link out of open_basedir, say) may be the folder looked for
	 * under another spelling, and the filesystem cannot be asked about it.
	 *
	 * @param string             $parent  Folder that was listed.
	 * @param array<int, string> $entries Its listing.
	 * @return bool
	 */
	private static function entries_resolve( $parent, array $entries ) {
		foreach ( $entries as $entry ) {
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}
			$entry_path = $parent . '/' . $entry;
			if ( ! file_exists( $entry_path ) && ! is_link( $entry_path ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether a folder listing may hold $name under another spelling: the
	 * same after lower-casing (ASCII, and multibyte when mbstring is there)
	 * and Unicode NFC normalisation (when intl is there). Without mbstring
	 * or without intl, any non-ASCII entry next to a non-ASCII $name counts
	 * as a match. It does not find every spelling a filesystem treats as the
	 * same name (full case folding such as `ß` and `ss` is not done), so it
	 * is never the only check: {@see absent_or_unknown()} relies on the
	 * filesystem's own answer.
	 *
	 * @param string             $name    Path part looked for.
	 * @param array<int, string> $entries Folder listing.
	 * @return bool
	 */
	private static function listed_near( $name, array $entries ) {
		$normalizer = class_exists( 'Normalizer' );
		$fallback   = ! $normalizer || ! function_exists( 'mb_strtolower' );
		$fold       = static function ( $value ) use ( $normalizer ) {
			$value = (string) $value;
			if ( $normalizer ) {
				$normal = \Normalizer::normalize( $value, \Normalizer::FORM_C );
				if ( is_string( $normal ) ) {
					$value = $normal;
				}
			}
			// ASCII only: PHP 7.4's strtolower() follows the locale and can
			// rewrite the bytes of a UTF-8 character.
			$value = strtr( $value, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz' );

			return function_exists( 'mb_strtolower' ) ? mb_strtolower( $value, 'UTF-8' ) : $value;
		};

		$target    = $fold( $name );
		$non_ascii = 1 === preg_match( '/[\x80-\xff]/', (string) $name );
		foreach ( $entries as $entry ) {
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}
			if ( $fold( $entry ) === $target || ( $fallback && $non_ascii && 1 === preg_match( '/[\x80-\xff]/', (string) $entry ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The folders an `absent` proof may walk up to ({@see classify_dir()}):
	 * the network's uploads folder (this site's uploads folder without a
	 * trailing `sites/<id>`), the storage root ({@see storage_root()}) and the
	 * remembered previous root. Each an absolute path that is more than the
	 * filesystem root, without a trailing slash.
	 *
	 * @return array<int, string>
	 */
	private function known_bases() {
		$uploads = wp_upload_dir( null, false );
		$network = untrailingslashit( (string) $uploads['basedir'] );
		$suffix  = '/sites/' . get_current_blog_id();
		if ( is_multisite() && strlen( $network ) > strlen( $suffix ) && substr( $network, -strlen( $suffix ) ) === $suffix ) {
			$network = substr( $network, 0, -strlen( $suffix ) );
		}

		$state = $this->roots_state();
		$bases = array();
		foreach ( array( $network, $this->storage_root(), $state['previous'] ) as $base ) {
			$base = untrailingslashit( (string) $base );
			if ( '' !== $base && false === strpos( $base, '://' ) && self::is_absolute_path( $base, $this->on_windows() ) && ! self::is_filesystem_root( $base ) ) {
				$bases[] = $base;
			}
		}

		return array_values( array_unique( $bases ) );
	}

	/**
	 * One {@see classify_dir()} result.
	 *
	 * @param string $outcome One of the OUTCOME_* constants.
	 * @param string $path    The path that left it `unknown` or `partial`.
	 * @return array{outcome: string, path: string}
	 */
	private function outcome( $outcome, $path = '' ) {
		return array(
			'outcome' => $outcome,
			'path'    => in_array( $outcome, array( self::OUTCOME_UNKNOWN, self::OUTCOME_PARTIAL ), true ) ? (string) $path : '',
		);
	}

	/**
	 * The folders where a deleted site's CVs may still be, as seen from the
	 * current site. Pure: everything it needs about the current site comes
	 * in $context ({@see deleted_site_context()}).
	 *
	 * 1. `root`: `<storage root>/site-<id>` (the VAKANSSI_STORAGE_DIR root, or
	 *    the current site's default folder, which is the shared one when
	 *    sites share uploads). Unknown when a `vakanssi/storage/base_dir`
	 *    filter changes the location, or the location is not valid: where
	 *    the filter put the deleted site's folder cannot be derived; any
	 *    callback on that filter counts, since it may move only the deleted
	 *    site's folder. When it
	 *    is inside the current site's uploads folder and that folder is not
	 *    a per-site `sites/<current id>` one, uploads may be shared, and core's
	 *    own deletion of the site then empties this folder too (marker and
	 *    guards included), so it gets the stricter unmarked rule as well.
	 * 2. `uploads`: `<uploads>/sites/<id>/vakanssi/site-<id>`, from the current
	 *    site's uploads folder: its trailing `sites/<current id>` replaced, or,
	 *    only on the main site of the main network (whose uploads folder has
	 *    no `sites/<id>`), `sites/<id>` appended. Unknown under
	 *    `ms_files_rewriting` (old networks store uploads under
	 *    `blogs.dir/<id>/files`), when the current site has its own
	 *    `upload_path` (core builds its uploads folder from it, so the deleted
	 *    site's cannot be derived from it), when MULTISITE is not defined
	 *    (core then leaves `sites/` out, and gives the main site `<id>` too:
	 *    functions.php:2499-2515), or when the uploads folder has neither
	 *    shape. Left out of $context, each of these counts as the unknown
	 *    case. Classified
	 *    with the stricter unmarked rule ({@see classify_dir()}).
	 * 3. `previous`: `<previous root>/site-<id>` for the remembered previous
	 *    root; only the files the deleted site's files table names are ever
	 *    deleted there ({@see purge_deleted_site_dir()}).
	 *
	 * `require_named` is true when candidate 1 is a VAKANSSI_STORAGE_DIR root:
	 * then every file the files table names must be found in some candidate
	 * ({@see deleted_site_verdict()}).
	 *
	 * Limits. A `vakanssi/storage/base_dir` filter that loads only on the
	 * deleted site (its theme or a plugin active there alone) is not loaded
	 * in the request that deletes it or runs this, so neither candidate 1 nor
	 * the network-active deletion can see where it put the folder, as on
	 * 1.2.6. A network whose main site stores core's legacy `upload_path`
	 * value `wp-content/uploads` copies it to every new site, so candidate 2
	 * is unknown everywhere there and those files tables are kept until
	 * someone stops tracking them. An earlier storage root outside the
	 * network uploads folder and the current storage root, which the owner
	 * deleted entirely, cannot be proven absent, so its candidate is unknown
	 * and the deleted site stays listed until someone stops tracking it (one
	 * inside either is proven absent by the walk in classify_dir() when its
	 * nearest listable ancestor is searchable). An earlier root that is a
	 * link, or its site folder when that is one, is unknown too, and so is
	 * any candidate folder that is itself a link: nothing is deleted through
	 * an earlier root, or a candidate folder, that is itself a link.
	 *
	 * @param int                  $site_id Id of the deleted site.
	 * @param array<string, mixed> $context See {@see deleted_site_context()}.
	 * @return array{candidates: array<int, array{kind: string, path: string, unknown: bool, strict_unmarked: bool, by_name: bool}>, require_named: bool}
	 */
	public static function deleted_site_candidates( $site_id, array $context ) {
		$context = array_merge(
			array(
				'current_id'         => 0,
				'main_of_main'       => false,
				'uploads_basedir'    => '',
				'storage_root'       => '',
				'custom_root'        => false,
				'filtered'           => false,
				'ms_files_rewriting' => true,
				'custom_upload_path' => true,
				'multisite_constant' => false,
				'previous_roots'     => array(),
			),
			$context
		);
		$site_id = (int) $site_id;
		$segment = self::SITE_PREFIX . $site_id;
		$found   = array();

		$basedir  = untrailingslashit( (string) $context['uploads_basedir'] );
		$suffix   = '/sites/' . (int) $context['current_id'];
		$per_site = strlen( $basedir ) > strlen( $suffix ) && substr( $basedir, -strlen( $suffix ) ) === $suffix;

		$root = untrailingslashit( (string) $context['storage_root'] );
		if ( $site_id <= 0 || $context['filtered'] || '' === $root ) {
			$found[] = self::candidate( 'root', '' );
		} else {
			$path    = $root . '/' . $segment;
			$shared  = '' !== $basedir && ! $per_site && 0 === strpos( $path, $basedir . '/' );
			$found[] = self::candidate( 'root', $path, $shared );
		}

		$uploads = '';
		if ( $site_id > 0 && ! $context['ms_files_rewriting'] && ! $context['custom_upload_path'] && $context['multisite_constant'] && '' !== $basedir ) {
			if ( $per_site ) {
				$uploads = substr( $basedir, 0, -strlen( $suffix ) ) . '/sites/' . $site_id;
			} elseif ( $context['main_of_main'] ) {
				$uploads = $basedir . '/sites/' . $site_id;
			}
		}
		$found[] = self::candidate( 'uploads', '' !== $uploads ? $uploads . '/' . self::SUBDIR . '/' . $segment : '', true );

		if ( $site_id > 0 ) {
			foreach ( (array) $context['previous_roots'] as $previous ) {
				if ( self::usable_root_value( $previous ) ) {
					$found[] = self::candidate( 'previous', untrailingslashit( $previous ) . '/' . $segment, false, true );
				}
			}
		}

		// The same folder twice (a previous root equal to the current one)
		// is looked at once, the first way listed.
		$seen       = array();
		$candidates = array();
		foreach ( $found as $candidate ) {
			if ( '' !== $candidate['path'] && isset( $seen[ $candidate['path'] ] ) ) {
				continue;
			}
			$seen[ $candidate['path'] ] = true;
			$candidates[]               = $candidate;
		}

		return array(
			'candidates'    => $candidates,
			'require_named' => (bool) $context['custom_root'],
		);
	}

	/**
	 * One {@see deleted_site_candidates()} entry.
	 *
	 * @param string $kind            `root`, `uploads` or `previous`.
	 * @param string $path            Folder path, '' when it cannot be derived.
	 * @param bool   $strict_unmarked See {@see classify_dir()}.
	 * @param bool   $by_name         Delete only named files there.
	 * @return array{kind: string, path: string, unknown: bool, strict_unmarked: bool, by_name: bool}
	 */
	private static function candidate( $kind, $path, $strict_unmarked = false, $by_name = false ) {
		return array(
			'kind'            => $kind,
			'path'            => $path,
			'unknown'         => '' === $path,
			'strict_unmarked' => $strict_unmarked,
			'by_name'         => $by_name,
		);
	}

	/**
	 * What the current site knows that {@see deleted_site_candidates()} needs.
	 * Read-only.
	 *
	 * @return array{current_id: int, main_of_main: bool, uploads_basedir: string, storage_root: string, custom_root: bool, filtered: bool, ms_files_rewriting: bool, custom_upload_path: bool, multisite_constant: bool, previous_roots: array<int, string>}
	 */
	public function deleted_site_context() {
		$uploads = wp_upload_dir( null, false );
		$root    = untrailingslashit( (string) $this->storage_root() );
		$state   = $this->roots_state();
		// Core's own uploads setting for this site, read the way
		// _wp_upload_dir() reads it (wp-includes/functions.php:2469). Any
		// value counts as this site's own, even the one core treats as its
		// default: comparing with that path is refused by the wp.org gate,
		// and new installs store '' (wp-admin/includes/schema.php:471).
		$upload_path = trim( (string) get_option( 'upload_path' ) );

		return array(
			'current_id'         => get_current_blog_id(),
			'main_of_main'       => is_multisite() && is_main_site() && is_main_network(),
			'uploads_basedir'    => (string) $uploads['basedir'],
			'storage_root'       => $this->has_valid_location() ? $root : '',
			'custom_root'        => $this->uses_custom_dir(),
			'filtered'           => false !== has_filter( 'vakanssi/storage/base_dir' ),
			'ms_files_rewriting' => is_multisite() && (bool) get_site_option( 'ms_files_rewriting' ),
			'custom_upload_path' => '' !== $upload_path,
			'multisite_constant' => defined( 'MULTISITE' ),
			'previous_roots'     => '' !== $state['previous'] ? array( $state['previous'] ) : array(),
		);
	}

	/**
	 * Classify one {@see deleted_site_candidates()} folder of a deleted site
	 * and, when it is `ours`, delete it: recursively ({@see delete_tree()}),
	 * or for a `previous` candidate only the named files
	 * ({@see delete_known()}, which removes the guards and the folder once
	 * nothing else is left). Never the current site's own folder.
	 *
	 * @param array<string, mixed> $candidate One entry of deleted_site_candidates().
	 * @param int                  $site_id   Id of the deleted site.
	 * @param array<int, string>   $known     Stored file names its files table records.
	 * @return array{outcome: string, path: string, found: array<int, string>}
	 *         `outcome` is `deleted` or `partial` after a delete, else the
	 *         classification; `found` lists the named files that were in the
	 *         folder before the delete.
	 */
	public function purge_deleted_site_dir( array $candidate, $site_id, array $known ) {
		$path = isset( $candidate['path'] ) ? (string) $candidate['path'] : '';
		if ( ! empty( $candidate['unknown'] ) || '' === $path || (int) $site_id <= 0 || get_current_blog_id() === (int) $site_id ) {
			return $this->outcome( self::OUTCOME_UNKNOWN, $path ) + array( 'found' => array() );
		}

		// A candidate folder that is a link, or an earlier root that is one,
		// is never deleted through; what is behind it cannot be accounted
		// for, so the files table stays.
		if ( is_link( $path ) || ( isset( $candidate['kind'] ) && 'previous' === $candidate['kind'] && is_link( dirname( $path ) ) ) ) {
			return $this->outcome( self::OUTCOME_UNKNOWN, $path ) + array( 'found' => array() );
		}

		$class = $this->classify( $path, (int) $site_id, ! empty( $candidate['strict_unmarked'] ) );
		if ( self::OUTCOME_OURS !== $class['outcome'] ) {
			unset( $class['real'] );

			return $class + array( 'found' => array() );
		}
		$real = (string) $class['real'];

		$names = array_values( array_unique( array_filter( array_map( 'basename', array_map( 'strval', $known ) ) ) ) );
		$found = array();
		foreach ( $names as $name ) {
			if ( false !== $this->resolve_in( $real, $name ) ) {
				$found[] = $name;
			}
		}

		// The path proven ours, checked once more right before anything goes:
		// it must not have become a link or an unsafe target since.
		if ( is_link( $path ) || is_link( $real ) || ! is_dir( $real ) || $this->is_unsafe_delete_target( $real ) ) {
			return $this->outcome( self::OUTCOME_UNKNOWN, $path ) + array( 'found' => array() );
		}
		$survivors = empty( $candidate['by_name'] ) ? $this->delete_tree( $real ) : $this->delete_known( $real, $names );

		return $this->outcome( array() === $survivors ? self::OUTCOME_DELETED : self::OUTCOME_PARTIAL, array() === $survivors ? '' : $survivors[0] ) + array( 'found' => $found );
	}

	/**
	 * Whether a deleted site's files table may be dropped, from the result of
	 * every candidate folder ({@see purge_deleted_site_dir()}). Pure.
	 *
	 * Only when every folder is `absent`, `never_ours` or `deleted`; and, when
	 * $require_named (candidate 1 is a VAKANSSI_STORAGE_DIR root; core's own
	 * deletion empties the deleted site's uploads folder, not that root),
	 * only when every named file was found in some folder. Otherwise the
	 * table stays and `reason` says why: the first `partial` or `unknown`
	 * folder, or `unknown` with `missing` files that were found nowhere.
	 * Design R3-B2 also says "or proven absent from all of them"; that would
	 * drop the table when every folder is absent, the very case it guards
	 * (a root the clicking site never saw), so "found nowhere" keeps it.
	 *
	 * @param array<int, array<string, mixed>> $results       Per-candidate results.
	 * @param array<int, string>               $known         Stored file names the files table records.
	 * @param bool                             $require_named See above.
	 * @return array{drop_files_table: bool, reason: string, path: string, missing: int}
	 */
	public static function deleted_site_verdict( array $results, array $known, $require_named ) {
		$clean = array( self::OUTCOME_ABSENT, self::OUTCOME_NEVER_OURS, self::OUTCOME_DELETED );
		$seen  = array();
		foreach ( $results as $result ) {
			$outcome = isset( $result['outcome'] ) ? (string) $result['outcome'] : '';
			if ( ! in_array( $outcome, $clean, true ) ) {
				return array(
					'drop_files_table' => false,
					'reason'           => self::OUTCOME_PARTIAL === $outcome ? self::OUTCOME_PARTIAL : self::OUTCOME_UNKNOWN,
					'path'             => isset( $result['path'] ) ? (string) $result['path'] : '',
					'missing'          => 0,
				);
			}
			foreach ( isset( $result['found'] ) ? (array) $result['found'] : array() as $name ) {
				$seen[ (string) $name ] = true;
			}
		}

		$missing = 0;
		if ( $require_named ) {
			foreach ( array_unique( array_filter( array_map( 'basename', array_map( 'strval', $known ) ) ) ) as $name ) {
				if ( ! isset( $seen[ $name ] ) ) {
					++$missing;
				}
			}
		}

		return array(
			'drop_files_table' => 0 === $missing,
			'reason'           => 0 === $missing ? '' : self::OUTCOME_UNKNOWN,
			'path'             => '',
			'missing'          => $missing,
		);
	}

	/**
	 * How many files this site's files table names that cannot be found in
	 * its current folder or a usable previous folder ({@see resolve_path()}),
	 * counted only while VAKANSSI_STORAGE_DIR is set: core's own deletion of a
	 * site never empties that root, so a named file found nowhere may sit in
	 * an earlier root this site no longer remembers (design R3-B2). 0 without
	 * the constant. Like resolve_path() it first records a changed constant
	 * in `vakanssi_storage_roots` ({@see track_custom_root()}), the same write
	 * delete_storage() makes right after, so it searches the current folder
	 * and the recorded earlier folders the purge works in; where the purge
	 * refuses a folder, its `reason` keeps the table. A name with a NUL byte,
	 * or any name the lookup throws on, counts as missing.
	 *
	 * @param array<int, string>|null $known Stored file names; null reads them
	 *                                       from this site's files table.
	 * @return int
	 */
	public function named_files_missing( $known = null ) {
		if ( ! $this->uses_custom_dir() ) {
			return 0;
		}
		if ( null === $known ) {
			$known = ( new \Vakanssi\Database\Repositories\FileRepository() )->all_paths();
		}

		// The folders resolve_path() searches, after the same recording step,
		// resolved once rather than per name.
		$this->track_custom_root();
		$bases = array();
		if ( $this->has_valid_location() ) {
			foreach ( array_merge( array( $this->base_dir() ), $this->previous_dirs() ) as $dir ) {
				$real = realpath( (string) $dir );
				if ( false !== $real ) {
					$bases[ $real ] = $real;
				}
			}
		}

		$missing = 0;
		foreach ( array_unique( array_filter( array_map( 'basename', array_map( 'strval', (array) $known ) ) ) ) as $name ) {
			$found = false;
			if ( false === strpos( $name, "\0" ) ) {
				try {
					foreach ( $bases as $base ) {
						$real = realpath( $base . '/' . $name );
						if ( false !== $real && 0 === strpos( $real, $base . '/' ) && is_file( $real ) ) {
							$found = true;
							break;
						}
					}
				} catch ( \Throwable $e ) {
					$found = false;
				}
			}
			if ( ! $found ) {
				++$missing;
			}
		}

		return $missing;
	}

	/**
	 * Safely delete the protected storage directory and everything in it, and
	 * this site's CVs in the previous storage folders ({@see previous_dirs()}).
	 *
	 * Hardened against a hostile `vakanssi/storage/base_dir` filter: it refuses to
	 * recurse unless the resolved path is a real directory we own (sentinel
	 * present), is not a critical/root path, and is not a symlink. A previous
	 * folder is held to the same proof ({@see usable_previous_dir()}), checked
	 * again just before it is touched:
	 *
	 *  - neither the default folder (`uploads/vakanssi`) nor the remembered
	 *    custom root is ever deleted recursively: another install may use the
	 *    custom folder now, and a staging copy whose uploads folder is a
	 *    symlink to the live site's sees the live CVs in "its" default folder.
	 *    Only the files this site's table names ($known) are deleted there,
	 *    and the folder (guard files and marker included) only once nothing
	 *    else is left in it. Anything else is left in place and counted as
	 *    remaining.
	 *  - a network's bare storage root, searched on the main site for the CVs
	 *    it stored before the conversion ({@see previous_dirs()}), is treated
	 *    the same way, except that the other sites' `site-<id>` folders in it
	 *    are neither touched nor counted as remaining; while any is there, the
	 *    root and its guards stay.
	 *
	 * Used by the opt-in uninstall purge,
	 * {@see \Vakanssi\Core\Multisite::delete_site_files()} and
	 * {@see \Vakanssi\Admin\DataReset::reset()}. Nothing at all is deleted
	 * while the location is not valid ({@see has_valid_location()}).
	 *
	 * Every `unlink()`/`rmdir()` is verified with a follow-up existence check
	 * rather than trusted at face value — on a locked file or a non-writable
	 * directory, PHP's delete functions can silently fail (a permissions error
	 * that only emits a warning) — so a caller that took the attempt itself as
	 * proof could tell a GDPR erasure requester their CV bytes are gone while
	 * they still sit on disk. Any survivor is audit-logged (mirrors
	 * the `storage` entity-type convention) with
	 * its path so an operator can find and remove it manually.
	 *
	 * @param array<int, string>|null $known Stored file names this site's
	 *                                       files table records. Null reads
	 *                                       them now ({@see \Vakanssi\Database\Repositories\FileRepository::all_paths()});
	 *                                       a caller that has already emptied
	 *                                       the table passes the list it read
	 *                                       first.
	 * @return array{ok: bool, remaining: int, path: string, reason: string}
	 *              `ok` is true only
	 *              when the current folder passed the guard checks and every
	 *              file and directory in it and in each previous folder was
	 *              confirmed removed. `remaining` is how many paths survived
	 *              (0 when `ok` is true, and 0 with `ok` false when the
	 *              current folder's guard refused); `path` is one surviving
	 *              path for logging/display, `''` when none survived.
	 *              `reason` is `partial` whenever anything survived, in any
	 *              folder; else `unknown` when the current folder or a
	 *              previous one could not be classified, or an earlier root
	 *              (or its site folder) is itself a link that does not lead
	 *              to the current folder (`ok` can then be true: such a
	 *              folder is skipped, as it always was; on the main site a
	 *              current root that is a link is also an earlier bare root
	 *              of that kind, so it reports `unknown`, which nothing acts
	 *              on there); otherwise what happened to the current
	 *              folder: `deleted`, or, when the guard refused it, the
	 *              {@see classify_dir()} outcome (`absent`, `never_ours` or
	 *              `unknown`; `unknown` also for an invalid location).
	 */
	public function delete_storage( $known = null ) {
		$this->track_custom_root();

		$valid = $this->has_valid_location();
		$dir   = $this->base_dir();
		$real  = $valid ? realpath( $dir ) : false;
		// Listed before the current folder goes: it is what they are told
		// apart from.
		$previous = $this->previous_dirs_by_kind();

		// A previous folder that does not pass usable_previous_dir() is
		// skipped below; one that cannot even be classified (a 0600 folder)
		// may still hold CVs, which `reason` must say.
		$unknown = '';
		// An earlier root, or its site folder, that is itself a link is never
		// deleted through (as on 1.2.6), so what it holds cannot be accounted
		// for either. One that leads to the current folder is that folder,
		// deleted and counted above.
		foreach ( $valid ? $this->previous_link_paths() : array() as $path ) {
			$path_real = realpath( $path );
			if ( untrailingslashit( (string) $dir ) !== $path && ( false === $path_real || false === $real || $path_real !== $real ) ) {
				$unknown = $path;
				break;
			}
		}
		foreach ( ( $valid && '' === $unknown ) ? $this->previous_candidates() : array() as $path ) {
			$path_real = realpath( $path );
			if ( untrailingslashit( (string) $dir ) === $path || ( false !== $path_real && ( $path_real === $real || in_array( $path_real, $previous, true ) ) ) ) {
				continue;
			}
			$class = $this->classify_dir( $path, get_current_blog_id() );
			if ( self::OUTCOME_UNKNOWN === $class['outcome'] ) {
				$unknown = $class['path'];
				break;
			}
		}

		$current_ok = false !== $real && ! is_link( $dir ) && ! $this->is_unsafe_delete_target( $real ) && $this->owns_dir( $real );
		$survivors  = $current_ok ? $this->delete_tree( $real ) : array();

		// Why the current folder was or was not deleted, decided before the
		// previous folders add their survivors.
		if ( $current_ok ) {
			$outcome = array() === $survivors ? self::OUTCOME_DELETED : self::OUTCOME_PARTIAL;
		} elseif ( ! $valid ) {
			$outcome = self::OUTCOME_UNKNOWN;
		} else {
			$outcome = $this->classify_dir( (string) $dir, get_current_blog_id() );
			$outcome = self::OUTCOME_OURS === $outcome['outcome'] ? self::OUTCOME_UNKNOWN : $outcome['outcome'];
		}

		// Checked again before each: a previous folder inside the current one
		// is gone already, and nothing may have turned it into something unsafe.
		foreach ( $previous as $kind => $folder ) {
			if ( '' === $folder || $this->usable_previous_dir( $folder ) !== $folder ) {
				continue;
			}
			if ( null === $known ) {
				$known = ( new \Vakanssi\Database\Repositories\FileRepository() )->all_paths();
			}
			// A network root also holds the other sites' `site-<id>` folders.
			$network_root = 0 === strpos( (string) $kind, 'network_' );
			$survivors    = array_merge( $survivors, $this->delete_known( $folder, (array) $known, $network_root ) );
		}

		if ( array() !== $survivors ) {
			( new \Vakanssi\Audit\AuditLogger() )->log(
				'storage',
				0,
				'storage_delete_partial',
				array(
					'remaining' => count( $survivors ),
					'path'      => $survivors[0],
				)
			);
		}

		return array(
			'ok'        => $current_ok && array() === $survivors,
			'remaining' => count( $survivors ),
			'path'      => array() === $survivors ? '' : $survivors[0],
			'reason'    => array() !== $survivors ? self::OUTCOME_PARTIAL : ( '' !== $unknown ? self::OUTCOME_UNKNOWN : $outcome ),
		);
	}

	/**
	 * Delete the named stored files from one already-vetted folder, never
	 * anything else in it; then, only when nothing but the plugin's own guard
	 * files is left, those and the folder itself.
	 *
	 * @param string             $real          Real path of the folder.
	 * @param array<int, string> $known         Stored file names.
	 * @param bool               $network_root  Whether the folder is a network's
	 *                                          storage root: a real folder (not
	 *                                          a link) named `site-<id>` in it
	 *                                          is another site's storage, so it
	 *                                          is left alone and not counted,
	 *                                          and it keeps the guards and the
	 *                                          root in place.
	 * @return array<int, string> Paths that still exist: a named file that
	 *                            survived its delete, every entry that is not
	 *                            a named file, a guard or (in a network root)
	 *                            a site's folder, and the folder while
	 *                            anything is left in it.
	 */
	private function delete_known( $real, array $known, $network_root = false ) {
		$survivors = array();
		foreach ( array_unique( array_map( 'basename', array_map( 'strval', $known ) ) ) as $stored ) {
			$path = '' !== $stored ? $this->resolve_in( $real, $stored ) : false;
			if ( false !== $path ) {
				wp_delete_file( $path );
				if ( file_exists( $path ) ) {
					$survivors[] = $path;
				}
			}
		}

		$entries = scandir( $real );
		if ( false === $entries ) {
			return array_merge( $survivors, array( $real ) );
		}

		$ours   = array();
		$others = array();
		$sites  = array();
		foreach ( $entries as $entry ) {
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}
			$path = trailingslashit( $real ) . $entry;
			// The guards, and a write probe accepts_writes() left behind.
			if ( in_array( $entry, self::GUARD_FILES, true ) || 1 === preg_match( '/^\.probe-[0-9a-f]{16}\.tmp$/', $entry ) ) {
				$ours[] = $path;
			} elseif ( $network_root && 1 === preg_match( '/^' . preg_quote( self::SITE_PREFIX, '/' ) . '[0-9]+$/', $entry ) && ! is_link( $path ) && is_dir( $path ) ) {
				$sites[] = $path;
			} else {
				$others[] = $path;
			}
		}
		if ( array() !== $others ) {
			// Not this site's to delete, or not deleted: the guards stay so
			// whatever is left keeps its protection.
			return array_values( array_unique( array_merge( $survivors, $others ) ) );
		}
		if ( array() !== $sites ) {
			// Other sites still store here: their folders are theirs to purge,
			// and the root's guards stay to protect them.
			return $survivors;
		}

		foreach ( $ours as $path ) {
			if ( is_file( $path ) && ! is_link( $path ) ) {
				wp_delete_file( $path );
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPress.PHP.NoSilencedErrors.Discouraged -- as in delete_tree(): the follow-up is_dir() check is the real signal.
		@rmdir( $real );

		return is_dir( $real ) ? array( $real ) : array();
	}

	/**
	 * Recursively delete one already-vetted folder (a real path the caller
	 * proved is ours) and report what survived.
	 *
	 * Walked by hand rather than with a recursive iterator: that skips a folder
	 * it cannot open without yielding it, so the folder would go uncounted. An
	 * unreadable folder is a survivor here, and is named as such, without
	 * throwing out of an uninstall before its tables are dropped.
	 *
	 * When anything survives, the folder keeps its guard files and its
	 * storage marker (none counted as a survivor), so what is left stays
	 * protected and a later purge can still prove the folder is ours.
	 *
	 * @param string $real Real path of the folder.
	 * @return array<int, string> Paths that still exist after the attempt.
	 */
	private function delete_tree( $real ) {
		$entries = is_readable( $real ) ? scandir( $real ) : false;
		if ( false === $entries ) {
			return array( $real );
		}

		$survivors = array();

		// The guard files go after everything else, the storage marker last
		// of all, and every one of them stays while anything else survived:
		// the deny rule and the index files keep a CV left behind from being
		// served, and the marker is what proves the folder is ours to a later
		// purge, which refuses an unmarked folder.
		$guards  = array_values( array_diff( array_intersect( $entries, self::GUARD_FILES ), array( self::SENTINEL ) ) );
		$marker  = in_array( self::SENTINEL, $entries, true ) ? array( self::SENTINEL ) : array();
		$entries = array_merge( array_values( array_diff( $entries, self::GUARD_FILES ) ), $guards, $marker );

		foreach ( $entries as $entry ) {
			if ( '.' === $entry || '..' === $entry || ( array() !== $survivors && in_array( $entry, self::GUARD_FILES, true ) ) ) {
				continue;
			}
			$path = trailingslashit( $real ) . $entry;

			// Never follow a symlink out of the tree: remove the link itself.
			if ( is_link( $path ) ) {
				wp_delete_file( $path );
				if ( is_link( $path ) || file_exists( $path ) ) {
					$survivors[] = $path;
				}
			} elseif ( is_dir( $path ) ) {
				// Removes the folder too once it is empty, and names it when it
				// could not be emptied or opened.
				$survivors = array_merge( $survivors, $this->delete_tree( $path ) );
			} else {
				wp_delete_file( $path );
				if ( file_exists( $path ) ) {
					$survivors[] = $path;
				}
			}
		}

		// Only attempt this folder's own removal once everything in it is
		// confirmed gone: a survivor makes the rmdir() a guaranteed (and
		// pointless) "directory not empty" warning, and the survivor is what
		// gets named.
		if ( array() === $survivors ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPress.PHP.NoSilencedErrors.Discouraged -- rmdir() on a permission-denied directory emits a raw PHP warning with no WP-core wrapper to suppress it; the follow-up is_dir() check is the real signal, not the return value.
			@rmdir( $real );
			if ( is_dir( $real ) ) {
				// Still here although everything in it reports gone (a
				// permissions error on its parent, or an entry added after
				// the scan): count it rather than claim a full wipe.
				$survivors[] = $real;
			}
		}

		return $survivors;
	}

	/**
	 * Reject dangerous deletion targets: a filesystem root, any WordPress
	 * directory, or any directory that CONTAINS one of them.
	 *
	 * The ancestor test matters because the target can come from the
	 * VAKANSSI_STORAGE_DIR constant or the `vakanssi/storage/base_dir` filter.
	 * Point either at the directory holding WordPress and ensure() writes the
	 * ownership sentinel there, so owns_dir() alone would let an uninstall purge
	 * recursively delete the whole site.
	 *
	 * The target arrives realpath()ed, so each root is compared both as named
	 * and as realpath() resolves it (a symlinked uploads directory), and the
	 * comparison ignores case (macOS and Windows file systems do): either way a
	 * mismatch could only ever refuse a delete, never allow one.
	 *
	 * @param string $real Resolved absolute path.
	 * @return bool
	 */
	private function is_unsafe_delete_target( $real ) {
		$real = untrailingslashit( wp_normalize_path( $real ) );
		if ( '' === $real || '/' === $real || substr_count( $real, '/' ) < 2 ) {
			return true;
		}
		$target = strtolower( $real );

		// A denylist guarding a recursive delete of candidate PII: enumerating
		// the directories that must never be wiped is the entire point, so they
		// are compared as paths.
		$uploads = wp_upload_dir();
		$roots   = array(
			WordPressDirs::install_dir(),
			get_theme_root(),
			dirname( get_theme_root() ),
			$uploads['basedir'],
		);
		if ( defined( 'VAKANSSI_PLUGIN_DIR' ) ) {
			$roots[] = VAKANSSI_PLUGIN_DIR;
			$roots[] = dirname( untrailingslashit( VAKANSSI_PLUGIN_DIR ) );
		}

		foreach ( $roots as $root ) {
			if ( '' === (string) $root ) {
				continue;
			}
			$forms    = array( (string) $root );
			$resolved = realpath( (string) $root );
			if ( false !== $resolved ) {
				$forms[] = $resolved;
			}
			foreach ( $forms as $form ) {
				$form = strtolower( untrailingslashit( wp_normalize_path( $form ) ) );
				if ( '' !== $form && ( $form === $target || 0 === strpos( $form . '/', $target . '/' ) ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Write one of the storage folder's fixed guard or probe files (the
	 * sentinel, `.htaccess`, `index.php`, `index.html`, the Nginx reference and
	 * the canary) with file_put_contents().
	 *
	 * @param string $path     Absolute file path.
	 * @param string $contents File contents.
	 * @return void
	 */
	private function put_contents( $path, $contents ) {
		// A directory PHP cannot write to (one a deploy created read-only, or a
		// leftover owned by another user) would make file_put_contents() warn,
		// once per CV upload and on activation. Nothing can be written there
		// anyway, and callers read the outcome back with file_exists(), so the
		// guard file simply stays absent and the storage reports unprotected.
		if ( ! wp_is_writable( dirname( $path ) ) ) {
			return;
		}

		// Written only when the file is missing or its content differs.
		if ( ! file_exists( $path ) || md5_file( $path ) !== md5( $contents ) ) {
			file_put_contents( $path, $contents ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- writes one of the storage folder's fixed guard or probe files (see the callers) only when it is missing or differs; WP_Filesystem may need FTP credentials, which a public apply request cannot supply.
		}
	}
}
