<?php
/**
 * Printable application sheet.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Pipeline;

use Vakanssi\Database\Repositories\ApplicationMetaRepository;
use Vakanssi\Database\Repositories\ApplicationRepository;
use Vakanssi\Database\Repositories\CandidateRepository;
use Vakanssi\Database\Repositories\FileRepository;
use Vakanssi\Database\Repositories\StageRepository;
use Vakanssi\Security\Capabilities;
use Vakanssi\Support\JobTitle;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A print-optimized, self-contained page for ONE application — what a recruiter
 * hands to an interviewer or saves as PDF (both buttons call window.print();
 * every browser prints to PDF natively, so no PDF library ships).
 *
 * Deliberately excluded: internal notes and evaluations. A printout
 * circulates; internal commentary on it is a liability.
 *
 * Access mirrors the drawer: VIEW_APPLICATIONS + per-object authorization.
 */
final class ApplicationSheet {

	const ACTION = 'vakanssi_application_print';

	/**
	 * Handle shared by the sheet's stylesheet and its (src-less) behaviour
	 * script. Styles and scripts live in separate registries, so one name
	 * covers both.
	 */
	const ASSET_HANDLE = 'vakanssi-application-sheet';

	/**
	 * Hook registration.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );
	}

	/**
	 * Build the nonce'd sheet URL for an application, escaped for HTML.
	 *
	 * The separators are `&amp;`, so print it in markup only. For a JS or JSON
	 * href use {@see url_raw()}: a browser following this string literally
	 * sends `amp;_wpnonce`, and the handler refuses it.
	 *
	 * @param int  $application_id Application id.
	 * @param bool $autoprint      Whether to open the print dialog on load.
	 * @return string
	 */
	public static function url( $application_id, $autoprint = false ) {
		return wp_nonce_url( add_query_arg( self::url_args( $application_id, $autoprint ), admin_url( 'admin-post.php' ) ), self::ACTION . '_' . (int) $application_id );
	}

	/**
	 * Build the nonce'd sheet URL with plain `&` separators, for a JS or JSON
	 * href (the drawer's Print / PDF button).
	 *
	 * @param int  $application_id Application id.
	 * @param bool $autoprint      Whether to open the print dialog on load.
	 * @return string
	 */
	public static function url_raw( $application_id, $autoprint = false ) {
		$args             = self::url_args( $application_id, $autoprint );
		$args['_wpnonce'] = wp_create_nonce( self::ACTION . '_' . (int) $application_id );

		return esc_url_raw( add_query_arg( $args, admin_url( 'admin-post.php' ) ) );
	}

	/**
	 * Query arguments shared by {@see url()} and {@see url_raw()}.
	 *
	 * @param int  $application_id Application id.
	 * @param bool $autoprint      Whether to open the print dialog on load.
	 * @return array<string, int|string>
	 */
	private static function url_args( $application_id, $autoprint ) {
		$args = array(
			'action' => self::ACTION,
			'id'     => (int) $application_id,
		);
		if ( $autoprint ) {
			$args['autoprint'] = 1;
		}

		return $args;
	}

	/**
	 * Render the sheet HTML into a string (no headers, no exit).
	 *
	 * The same bytes {@see handle()} sends: it buffers {@see print_html()}.
	 *
	 * @param int $application_id Application id.
	 * @return string Full HTML document, or '' when the application is missing.
	 */
	public function render_html( $application_id ) {
		ob_start();
		$printed = $this->print_html( $application_id );
		$html    = (string) ob_get_clean();

		return $printed ? $html : '';
	}

	/**
	 * Print the sheet document, each value escaped where it is printed.
	 *
	 * @param int $application_id Application id.
	 * @return bool False (and nothing printed) when the application is missing.
	 */
	public function print_html( $application_id ) {
		$application = ( new ApplicationRepository() )->find( (int) $application_id );
		if ( ! $application ) {
			return false;
		}

		$candidate = $application['candidate_id'] ? ( new CandidateRepository() )->find( (int) $application['candidate_id'] ) : null;
		$stage     = $application['stage_id'] ? ( new StageRepository() )->find( (int) $application['stage_id'] ) : null;
		$files     = ( new FileRepository() )->for_application( (int) $application_id );
		$meta      = ( new ApplicationMetaRepository() )->all_for( (int) $application_id );

		// Canonical store for LinkedIn/Country is now candidates.meta; overlay the
		// resolver's value onto this key only (cover_letter and the rest of
		// application_meta pass through untouched). Falls back to this same
		// application_meta value when candidate meta is unset.
		if ( $application['candidate_id'] ) {
			$meta['linkedin_url'] = ( new PersonEnrichment() )->resolve( (int) $application['candidate_id'] )['linkedin_url'];
		}

		$name = $candidate ? trim( $candidate['first_name'] . ' ' . $candidate['last_name'] ) : '';
		$name = '' !== $name ? $name : __( '(no name)', 'vakanssi' );

		$job_title = JobTitle::for_job( $application['job_title'], $application['job_id'] );

		$applied = $application['created_at']
			? wp_date( vakanssi_date_format(), strtotime( $application['created_at'] . ' UTC' ) )
			: '—';

		$facts = array(
			__( 'Position', 'vakanssi' ) => $job_title,
			__( 'Stage', 'vakanssi' )    => $stage ? (string) $stage['name'] : '—',
			__( 'Status', 'vakanssi' )   => ApplicationShape::status_label( (string) $application['status'] ),
			_x( 'Applied', 'date the candidate applied', 'vakanssi' ) => (string) $applied,
			// As the drawer that prints this sheet shows it (source_field()):
			// a known source by name, anything else exactly as stored.
			__( 'Source', 'vakanssi' )   => '' !== (string) $application['source'] ? ApplicationShape::source_field( (string) $application['source'] ) : '—',
			__( 'Email', 'vakanssi' )    => $candidate && $candidate['email'] ? (string) $candidate['email'] : '—',
			__( 'Phone', 'vakanssi' )    => $candidate && $candidate['phone'] ? (string) $candidate['phone'] : '—',
		);

		if ( ! empty( $meta['linkedin_url'] ) ) {
			$facts[ __( 'LinkedIn', 'vakanssi' ) ] = (string) $meta['linkedin_url'];
		}

		?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="<?php echo esc_attr( get_bloginfo( 'charset' ) ); ?>" />
<meta name="viewport" content="width=device-width, initial-scale=1" />
<meta name="robots" content="noindex" />
<title><?php echo esc_html( sprintf( /* translators: %s: candidate name. */ __( 'Application: %s', 'vakanssi' ), $name ) ); ?></title>
		<?php $this->print_styles(); ?>
</head>
<body class="vakanssi-sheet">
<div class="vakanssi-sheet-toolbar">
	<button type="button" class="vakanssi-sheet-print"><?php esc_html_e( 'Print', 'vakanssi' ); ?></button>
	<button type="button" class="vakanssi-sheet-print"><?php esc_html_e( 'Save as PDF', 'vakanssi' ); ?></button>
</div>
<header class="vakanssi-sheet-head">
	<p class="vakanssi-sheet-brand"><?php echo esc_html( get_bloginfo( 'name' ) ); ?></p>
	<h1><?php echo esc_html( $name ); ?></h1>
</header>
<dl class="vakanssi-sheet-facts">
		<?php foreach ( $facts as $label => $value ) : ?>
	<div><dt><?php echo esc_html( $label ); ?></dt><dd><?php echo esc_html( $value ); ?></dd></div>
	<?php endforeach; ?>
</dl>
		<?php if ( ! empty( $meta['cover_letter'] ) ) : ?>
<section class="vakanssi-sheet-cover">
	<h2><?php esc_html_e( 'Cover letter', 'vakanssi' ); ?></h2>
	<p><?php echo nl2br( esc_html( (string) $meta['cover_letter'] ) ); ?></p>
</section>
		<?php endif; ?>
		<?php
		/**
		 * Extra sections for the printable application sheet, between the cover
		 * letter and the CV line.
		 *
		 * Exists so another module can put its content on the sheet without
		 * this file naming a class that may be absent. Echo already-escaped HTML.
		 *
		 * @param int                  $application_id Application id.
		 * @param array<string, mixed> $meta           Application meta.
		 */
		do_action( 'vakanssi/sheet/sections', (int) $application_id, $meta );
		?>
<section class="vakanssi-sheet-cv">
		<?php if ( ! empty( $files ) ) : ?>
		<p><?php echo esc_html( sprintf( /* translators: %s: file name. */ __( 'CV on file: %s', 'vakanssi' ), $files[0]['filename'] ) ); ?></p>
	<?php else : ?>
		<p><?php esc_html_e( 'No CV on file.', 'vakanssi' ); ?></p>
	<?php endif; ?>
</section>
<footer class="vakanssi-sheet-foot">
	<p><?php echo esc_html( sprintf( /* translators: 1: site name, 2: date. */ __( 'Generated by %1$s, %2$s', 'vakanssi' ), get_bloginfo( 'name' ), wp_date( vakanssi_date_format() ) ) ); ?></p>
</footer>
		<?php
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display toggle; handle() verified the nonce.
		$autoprint = isset( $_GET['autoprint'] ) && '1' === $_GET['autoprint'];
		$this->print_behaviour_script( $autoprint );
		?>
</body>
</html>
		<?php
		return true;
	}

	/**
	 * Print the sheet's stylesheet into this document's <head>.
	 *
	 * A registered handle printed on demand, not an inline <style> block. This
	 * is a standalone document printed by print_html() from the admin-post
	 * handler with its own Content-Type and an exit, so it never runs
	 * wp_head() and nothing would flush the enqueue queue for it. Registering
	 * and printing explicitly keeps the stylesheet a real, cacheable asset while
	 * still working outside the normal page lifecycle.
	 *
	 * @return void
	 */
	private function print_styles() {
		$handle = self::ASSET_HANDLE;
		$file   = VAKANSSI_PLUGIN_DIR . 'assets/css/application-sheet.css';

		if ( ! wp_style_is( $handle, 'registered' ) ) {
			wp_register_style(
				$handle,
				VAKANSSI_PLUGIN_URL . 'assets/css/application-sheet.css',
				array(),
				file_exists( $file ) ? (string) filemtime( $file ) : VAKANSSI_VERSION
			);
		}

		// print_html() may run more than once per process; the dependency
		// registry would otherwise print the sheet once and mark it done for
		// every later render.
		wp_styles()->done = array_values( array_diff( (array) wp_styles()->done, array( $handle ) ) );
		wp_print_styles( $handle );
	}

	/**
	 * Print the sheet's behaviour: the toolbar buttons, and auto-print on request.
	 *
	 * Same pattern as {@see print_styles()}, on the script side: the behaviour
	 * is inline data on a src-less registered handle and printed on demand with
	 * wp_print_scripts(), so it goes through the enqueue API (where a CSP nonce
	 * or a concatenation filter would attach) even though this document never
	 * runs wp_footer(). It is two statements, which is why it rides a src-less
	 * handle instead of costing a file request. The toolbar buttons are bound
	 * here instead of carrying onclick attributes, for the same reason.
	 *
	 * The handle is re-registered on every render so the inline data is exactly
	 * this render's: wp_add_inline_script() appends, and a stale autoprint flag
	 * from a previous render in the same process would otherwise open the print
	 * dialog on a sheet that did not ask for it.
	 *
	 * @param bool $autoprint Whether to open the print dialog on load.
	 * @return void
	 */
	private function print_behaviour_script( $autoprint ) {
		$handle = self::ASSET_HANDLE;

		$js = 'document.querySelectorAll(".vakanssi-sheet-print").forEach(function(b){'
			. 'b.addEventListener("click",function(){window.print();});});';

		if ( $autoprint ) {
			$js .= 'window.addEventListener("load",function(){window.print();});';
		}

		$scripts = wp_scripts();
		$scripts->remove( $handle );
		$scripts->done = array_values( array_diff( (array) $scripts->done, array( $handle ) ) );

		wp_register_script( $handle, false, array(), VAKANSSI_VERSION, true );
		wp_add_inline_script( $handle, $js );
		wp_print_scripts( array( $handle ) );
	}


	/**
	 * Serve the sheet (admin-post handler).
	 *
	 * @return void
	 */
	public function handle() {
		if ( ! current_user_can( Capabilities::VIEW_APPLICATIONS ) ) {
			wp_die( esc_html__( 'You do not have permission.', 'vakanssi' ), '', array( 'response' => 403 ) );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified on the next line.
		$id = isset( $_GET['id'] ) ? absint( wp_unslash( $_GET['id'] ) ) : 0;
		check_admin_referer( self::ACTION . '_' . $id );

		if ( ! vakanssi()->get( 'authz' )->can( get_current_user_id(), 'view_applications', $id ) ) {
			wp_die( esc_html__( 'You do not have permission.', 'vakanssi' ), '', array( 'response' => 403 ) );
		}

		// Checked before any header is sent, so a missing application still gets
		// wp_die()'s own 404 page.
		if ( ! ( new ApplicationRepository() )->find( $id ) ) {
			wp_die( esc_html__( 'Application not found.', 'vakanssi' ), '', array( 'response' => 404 ) );
		}

		nocache_headers();
		\Vakanssi\Support\PageCache::bypass();
		header( 'Content-Type: text/html; charset=utf-8' );
		$this->print_html( $id );
		exit;
	}
}
