<?php
/**
 * Authenticated CV download endpoint.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Intake;

use Vakanssi\Audit\AuditLogger;
use Vakanssi\Database\Repositories\FileRepository;
use Vakanssi\Security\AuthorizationPolicy;
use Vakanssi\Security\ProtectedStorage;
use Vakanssi\Support\RateCounter;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Streams candidate CVs only through an authenticated, capability- and
 * object-checked endpoint — never a direct, guessable URL. This is the real
 * protection for stored files (the directory deny rules are only defence in
 * depth).
 *
 * Each request is verified by nonce, authorised via {@see AuthorizationPolicy}
 * against the owning application, rate-limited, resolved through a
 * path-containment check, audited, and served with a safe content type and
 * nosniff header.
 */
class DownloadEndpoint {

	const ACTION = 'vakanssi_download_cv';

	/**
	 * @var FileRepository
	 */
	private $files;

	/**
	 * @var ProtectedStorage
	 */
	private $storage;

	/**
	 * @var AuthorizationPolicy
	 */
	private $authz;

	/**
	 * @var AuditLogger
	 */
	private $audit;

	/**
	 * Constructor.
	 *
	 * @param FileRepository      $files   File repository.
	 * @param ProtectedStorage    $storage Storage.
	 * @param AuthorizationPolicy $authz   Authorization policy.
	 * @param AuditLogger         $audit   Audit logger.
	 */
	public function __construct( FileRepository $files, ProtectedStorage $storage, AuthorizationPolicy $authz, AuditLogger $audit ) {
		$this->files   = $files;
		$this->storage = $storage;
		$this->authz   = $authz;
		$this->audit   = $audit;
	}

	/**
	 * Hook registration. No `nopriv` action — anonymous users cannot reach this.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );
	}

	/**
	 * Build a nonce-protected download URL for a stored file.
	 *
	 * @param int $file_id File row id.
	 * @return string
	 */
	public static function url( $file_id ) {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action' => self::ACTION,
					'file'   => (int) $file_id,
				),
				admin_url( 'admin-post.php' )
			),
			self::ACTION . '_' . (int) $file_id
		);
	}

	/**
	 * Build the download URL as a RAW (non-HTML-escaped) string.
	 *
	 * {@see url()} runs through wp_nonce_url(), which HTML-escapes the URL (`&amp;`)
	 * — correct when echoed into markup, but broken when the URL is placed in a JSON
	 * REST payload and used as a JavaScript href: the entity is not decoded, so the
	 * `file`/`_wpnonce` params never parse and the nonce check reports the link as
	 * expired. Use this variant for JSON/JS contexts (e.g. the candidate drawer).
	 *
	 * @param int  $file_id File row id.
	 * @param bool $inline  Whether to request inline disposition (honoured only for
	 *                      stored PDFs; see {@see disposition_header()}). Default false.
	 * @return string
	 */
	public static function url_raw( $file_id, $inline = false ) {
		$args = array(
			'action'   => self::ACTION,
			'file'     => (int) $file_id,
			'_wpnonce' => wp_create_nonce( self::ACTION . '_' . (int) $file_id ),
		);

		if ( $inline ) {
			$args['disposition'] = 'inline';
		}

		return esc_url_raw( add_query_arg( $args, admin_url( 'admin-post.php' ) ) );
	}

	/**
	 * Handle a download request.
	 *
	 * @return void
	 */
	public function handle() {
		$file_id = isset( $_GET['file'] ) ? absint( wp_unslash( $_GET['file'] ) ) : 0;

		check_admin_referer( self::ACTION . '_' . $file_id );

		$row = $file_id ? $this->files->find( $file_id ) : null;
		if ( ! $row ) {
			wp_die( esc_html__( 'File not found.', 'vakanssi' ), '', array( 'response' => 404 ) );
		}

		// Authorise against the owning application (capability + object policy).
		if ( ! $this->authz->can( get_current_user_id(), 'view_applications', (int) $row['application_id'] ) ) {
			wp_die( esc_html__( 'You do not have permission to download this file.', 'vakanssi' ), '', array( 'response' => 403 ) );
		}

		if ( $this->is_rate_limited() ) {
			wp_die( esc_html__( 'Too many download requests. Please slow down.', 'vakanssi' ), '', array( 'response' => 429 ) );
		}

		$path = $this->storage->resolve_path( $row['path'] );
		if ( false === $path ) {
			wp_die( esc_html__( 'File not found.', 'vakanssi' ), '', array( 'response' => 404 ) );
		}

		$this->verify_integrity( $row, $path );

		$this->audit->log( 'file', (int) $row['id'], 'cv_downloaded', array( 'application_id' => (int) $row['application_id'] ) );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce already verified above via check_admin_referer(); this only selects the response's Content-Disposition.
		$requested = isset( $_GET['disposition'] ) ? sanitize_key( wp_unslash( $_GET['disposition'] ) ) : '';

		$this->stream( $path, $row, $requested );
	}

	/**
	 * Verify the stored bytes still match the sha256 hash recorded at upload
	 * time, before streaming.
	 *
	 * A blank stored hash means the row predates hashing (a legacy upload) and
	 * is not verifiable — treated as OK rather than flagged, so this only
	 * catches confirmed corruption/tampering, never an upgrade gap. On a
	 * mismatch: audit-log `file_integrity_failed` and wp_die(404) rather than
	 * stream bytes that no longer match what was recorded.
	 *
	 * Public (not private) so it is unit-testable independent of stream()'s
	 * exit() tail — see {@see stream()}'s equivalent split for disposition
	 * decisions in {@see disposition_header()}.
	 *
	 * @param array<string, mixed> $row  File row (id, hash, application_id).
	 * @param string               $path Resolved absolute path to the stored bytes.
	 * @return void
	 */
	public function verify_integrity( array $row, $path ) {
		$hash = isset( $row['hash'] ) ? (string) $row['hash'] : '';
		if ( '' === $hash || hash_file( 'sha256', $path ) === $hash ) {
			return;
		}

		$this->audit->log( 'file', (int) $row['id'], 'file_integrity_failed', array( 'application_id' => (int) $row['application_id'] ) );
		wp_die( esc_html__( 'File not found.', 'vakanssi' ), '', array( 'response' => 404 ) );
	}

	/**
	 * Stream the file to the browser and exit.
	 *
	 * @param string               $path      Absolute file path (validated).
	 * @param array<string, mixed> $row       File row.
	 * @param string               $requested Requested disposition (e.g. 'inline'), already sanitized.
	 * @return void
	 */
	private function stream( $path, array $row, $requested = '' ) {
		// Validate the stored mime against the full servable set (not the
		// currently-enabled upload subset), so tightening accepted types later
		// never downgrades CVs already received under the old set.
		$allowed = $this->storage->servable_mimes();
		$mime    = in_array( $row['mime'], $allowed, true ) ? $row['mime'] : 'application/octet-stream';
		$name    = '' !== $row['filename'] ? $row['filename'] : ( 'cv-' . (int) $row['id'] );

		nocache_headers();
		\Vakanssi\Support\PageCache::bypass();
		header( 'Content-Type: ' . $mime );
		header( 'Content-Disposition: ' . self::disposition_header( $mime, $requested, $name ) );
		header( 'Content-Length: ' . (string) filesize( $path ) );
		header( 'X-Content-Type-Options: nosniff' );

		while ( ob_get_level() ) {
			ob_end_clean();
		}

		readfile( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- streams the CV after the per-file nonce (check_admin_referer()), the object-level permission check and the sha256 integrity check; $path comes from ProtectedStorage::resolve_path(); WP_Filesystem has no streaming read.
		exit;
	}

	/**
	 * Build the Content-Disposition header value.
	 *
	 * Pure helper split out from {@see stream()} so tests can assert the
	 * disposition decision without the request lifecycle's `exit`. Inline
	 * disposition is honoured only when the STORED mime (never a client-supplied
	 * value) is `application/pdf`; every other case — including a PDF-labelled
	 * request for a non-PDF stored mime — falls back to `attachment`.
	 *
	 * @param string $mime      Stored (trusted) mime type of the file.
	 * @param string $requested Requested disposition, e.g. 'inline'. Anything else is ignored.
	 * @param string $filename  Unsanitized filename to place in the header.
	 * @return string Full header value, e.g. `inline; filename="cv.pdf"`.
	 */
	public static function disposition_header( $mime, $requested, $filename ) {
		$inline = 'inline' === $requested && 'application/pdf' === $mime;

		return ( $inline ? 'inline' : 'attachment' ) . '; filename="' . ProtectedStorage::safe_filename( $filename ) . '"';
	}

	/**
	 * Per-user download rate limiting: at most `vakanssi/intake/download_rate_limit`
	 * downloads (default 30) per user in a one-minute window.
	 *
	 * @return bool Whether this request is over the limit.
	 */
	private function is_rate_limited() {
		$max = (int) apply_filters( 'vakanssi/intake/download_rate_limit', 30 );

		// Count first, then judge the count this request produced: a
		// get_transient() / set_transient() pair let a parallel burst all read
		// the same under-limit value and all be served.
		return RateCounter::increment( 'download_' . get_current_user_id(), MINUTE_IN_SECONDS ) > $max;
	}
}
