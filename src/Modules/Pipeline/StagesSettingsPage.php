<?php
/**
 * Pipeline stage editor (Settings → Pipeline).
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Pipeline;

use Vakanssi\Admin\SettingsUi;
use Vakanssi\Database\Repositories\ApplicationRepository;
use Vakanssi\Security\Capabilities;
use Vakanssi\Support\Svg;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A "Pipeline" settings tab that lets an admin edit the global pipeline stages
 * — rename, recolor, retype (open / won / lost), reorder, add, and delete — the
 * first UI over the stages table (which was previously fixed at the six seeded
 * defaults). Save integrity (keep an entry stage, never orphan a stage's
 * applications) lives in {@see StageService::save_stages()}.
 *
 * Every row carries a plain "Order" number and a blank row sits at the bottom,
 * so the whole editor works with JavaScript off; `settings-pipeline.js` layers
 * arrows, an "Add stage" button and the retype warning on top and hides the two
 * fallbacks. Nothing it adds is load-bearing.
 *
 * The screen also shows how many applications sit in each stage. That count is
 * not decoration: it is the same question {@see StageService::save_stages()}
 * asks before allowing a delete, so the editor can refuse up front instead of
 * erroring after the save.
 */
final class StagesSettingsPage {

	const ACTION = 'vakanssi_save_stages';

	/**
	 * Order value for the blank "add a stage" row, past any real one, so a
	 * stage typed into it always lands at the end of the pipeline.
	 */
	const BLANK_ROW_ORDER = 9999;

	/**
	 * Hook registration.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'vakanssi/settings/tabs', array( $this, 'register_tab' ) );
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle_save' ) );
	}

	/**
	 * Add the "Pipeline" tab to the settings registry.
	 *
	 * @param object $registry Settings tab registry (has add()).
	 * @return void
	 */
	public function register_tab( $registry ) {
		$registry->add(
			array(
				'id'         => 'pipeline',
				'label'      => __( 'Pipeline', 'vakanssi' ),
				'capability' => Capabilities::MANAGE_PIPELINE,
				// 45 (not 50) so the Pipeline tab sorts deterministically ahead
				// of a tab registered at 50 or 55 instead of tying.
				'priority'   => 45,
				'render'     => array( $this, 'render_tab' ),
			)
		);
	}

	/**
	 * The settings tab URL (redirect target after save).
	 *
	 * @param string $status Optional status flag.
	 * @return string
	 */
	private function tab_url( $status = '' ) {
		$args = array(
			'page' => 'vakanssi-settings',
			'tab'  => 'pipeline',
		);
		if ( '' !== $status ) {
			$args['stages'] = $status;
		}

		return add_query_arg( $args, admin_url( 'admin.php' ) );
	}

	/**
	 * Render the stage-editor form.
	 *
	 * @return void
	 */
	public function render_tab() {
		if ( ! current_user_can( Capabilities::MANAGE_PIPELINE ) ) {
			echo '<p>' . esc_html__( 'You do not have permission to edit the pipeline.', 'vakanssi' ) . '</p>';
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only status flag for the notice below.
		$status = isset( $_GET['stages'] ) ? sanitize_key( wp_unslash( $_GET['stages'] ) ) : '';
		if ( 'saved' === $status ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Pipeline stages saved.', 'vakanssi' ) . '</p></div>';
		} elseif ( '' !== $status ) {
			echo '<div class="notice notice-error is-dismissible"><p>' . esc_html( $this->error_message( $status ) ) . '</p></div>';
		}

		$stages = ( new StageService() )->for_job( 0 );
		$counts = ( new ApplicationRepository() )->counts_by_stage();
		$types  = array(
			StageService::TYPE_OPEN => __( 'Open (active)', 'vakanssi' ),
			StageService::TYPE_WON  => __( 'Won (hired)', 'vakanssi' ),
			StageService::TYPE_LOST => __( 'Lost (rejected)', 'vakanssi' ),
		);
		?>
		<p class="hp-set-intro"><?php esc_html_e( 'New applications land in the first stage on their own. Rename, reorder, recolor, add or remove stages so the board reads the way your team talks about hiring.', 'vakanssi' ); ?></p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="vakanssi-stages-form" data-vakanssi-guard="1">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>" />
			<?php
			wp_nonce_field( self::ACTION );
			SettingsUi::grid_open();
			SettingsUi::card_open(
				'columns',
				__( 'Pipeline stages', 'vakanssi' ),
				__( 'The columns on your hiring board, in the order candidates move through them.', 'vakanssi' ),
				'is-wide',
				'',
				'stages',
				'guide/applications#the-stages'
			);
			// The wrapper scrolls the table sideways inside the card on a narrow
			// screen. The card clips (overflow: hidden), so without it the end of
			// the table was cut off on a phone with no way to reach it.
			?>
			<div class="hp-set-scroller">
			<table class="widefat striped vakanssi-stages-table">
				<thead>
					<tr>
						<th class="vakanssi-stages-table__order"><?php esc_html_e( 'Order', 'vakanssi' ); ?></th>
						<th><?php esc_html_e( 'Stage', 'vakanssi' ); ?></th>
						<th class="vakanssi-stages-table__type"><?php esc_html_e( 'Type', 'vakanssi' ); ?></th>
						<th class="vakanssi-stages-table__count"><?php esc_html_e( 'In this stage', 'vakanssi' ); ?></th>
						<th class="vakanssi-stages-table__delete"><?php esc_html_e( 'Delete', 'vakanssi' ); ?></th>
					</tr>
				</thead>
				<tbody class="vakanssi-stages-body">
					<?php
					$i = 0;
					foreach ( $stages as $stage ) {
						$id = (int) $stage['id'];
						$this->render_row(
							$i,
							$types,
							array(
								'id'       => $id,
								'name'     => (string) $stage['name'],
								'type'     => (string) $stage['type'],
								'color'    => (string) $stage['color'],
								'order'    => ( $i + 1 ) * 10,
								'count'    => isset( $counts[ $id ] ) ? (int) $counts[ $id ] : 0,
								'is_entry' => 0 === $i,
							)
						);
						++$i;
					}
					// One blank row so the editor still adds a stage with
					// JavaScript off; with it on this row is hidden and reused
					// as the template the "Add stage" button clones. Its order
					// sits far past any real row's: the JS renumbers only the
					// rows it can see, so a shared number here would tie with a
					// freshly added stage.
					$this->render_row(
						$i,
						$types,
						array(
							'order'    => self::BLANK_ROW_ORDER,
							'is_blank' => true,
						)
					);
					?>
				</tbody>
			</table>
			</div>
			<p class="vakanssi-stages-add">
				<button type="button" class="button" id="vakanssi-add-stage"><?php esc_html_e( 'Add stage', 'vakanssi' ); ?></button>
			</p>
			<p class="description vakanssi-stages-note"><?php esc_html_e( 'Type decides what a stage does, not its name. Open keeps an application in play, Won closes it as hired, and Lost closes it as rejected. Reports and automatic candidate emails both read the type.', 'vakanssi' ); ?></p>
			<p class="description vakanssi-stages-note"><?php esc_html_e( 'A stage that still holds applications cannot be deleted; move them to another stage first.', 'vakanssi' ); ?></p>
			<?php
			SettingsUi::card_close();
			SettingsUi::grid_close();
			SettingsUi::savebar( __( 'Saves the pipeline only; other tabs are untouched.', 'vakanssi' ) );
			?>
		</form>
		<?php
	}

	/**
	 * Render one editor row.
	 *
	 * @param int                   $index Row index (input grouping only; the
	 *                                     handler orders by the position field,
	 *                                     not by this, so JS can reorder rows
	 *                                     without re-indexing every input).
	 * @param array<string, string> $types Type options.
	 * @param array<string, mixed>  $row   id, name, type, color, order, count,
	 *                                     is_entry, is_blank (all optional).
	 * @return void
	 */
	private function render_row( $index, array $types, array $row ) {
		$base     = 'stages[' . (int) $index . ']';
		$id       = isset( $row['id'] ) ? (int) $row['id'] : 0;
		$name     = isset( $row['name'] ) ? (string) $row['name'] : '';
		$type     = isset( $row['type'] ) ? (string) $row['type'] : StageService::TYPE_OPEN;
		$color    = ! empty( $row['color'] ) ? (string) $row['color'] : StageService::DEFAULT_COLOR;
		$order    = isset( $row['order'] ) ? (int) $row['order'] : 0;
		$count    = isset( $row['count'] ) ? (int) $row['count'] : 0;
		$is_entry = ! empty( $row['is_entry'] );
		$is_blank = ! empty( $row['is_blank'] );
		$classes  = 'vakanssi-stage-row' . ( $is_blank ? ' vakanssi-stage-row--blank' : '' );
		?>
		<tr class="<?php echo esc_attr( $classes ); ?>" data-count="<?php echo esc_attr( (string) $count ); ?>">
			<td class="vakanssi-stage-row__order">
				<input type="hidden" name="<?php echo esc_attr( $base . '[id]' ); ?>" value="<?php echo esc_attr( (string) $id ); ?>" />
				<input type="number" class="vakanssi-stage-row__position" name="<?php echo esc_attr( $base . '[position]' ); ?>" value="<?php echo esc_attr( (string) $order ); ?>" min="0" step="1" aria-label="<?php esc_attr_e( 'Order', 'vakanssi' ); ?>" />
				<span class="vakanssi-stage-row__moves" hidden>
					<button type="button" class="button-link vakanssi-stage-move" data-dir="up">
						<span aria-hidden="true">&uarr;</span>
						<span class="screen-reader-text">
							<?php
							/* translators: %s: stage name. */
							printf( esc_html__( 'Move %s up', 'vakanssi' ), esc_html( '' !== $name ? $name : __( 'this stage', 'vakanssi' ) ) );
							?>
						</span>
					</button>
					<button type="button" class="button-link vakanssi-stage-move" data-dir="down">
						<span aria-hidden="true">&darr;</span>
						<span class="screen-reader-text">
							<?php
							/* translators: %s: stage name. */
							printf( esc_html__( 'Move %s down', 'vakanssi' ), esc_html( '' !== $name ? $name : __( 'this stage', 'vakanssi' ) ) );
							?>
						</span>
					</button>
				</span>
			</td>
			<td class="vakanssi-stage-row__name">
				<div class="vakanssi-stage-row__stage">
					<input type="color" class="vakanssi-stage-row__color" name="<?php echo esc_attr( $base . '[color]' ); ?>" value="<?php echo esc_attr( $color ); ?>" aria-label="<?php esc_attr_e( 'Stage color on the board', 'vakanssi' ); ?>" />
					<input type="text" name="<?php echo esc_attr( $base . '[name]' ); ?>" value="<?php echo esc_attr( $name ); ?>" class="regular-text" placeholder="<?php esc_attr_e( 'Stage name', 'vakanssi' ); ?>" aria-label="<?php esc_attr_e( 'Stage name', 'vakanssi' ); ?>" />
					<span class="vakanssi-stage-row__entry"<?php echo $is_entry ? '' : ' hidden'; ?>>
						<?php esc_html_e( 'Entry', 'vakanssi' ); ?>
						<span class="screen-reader-text"><?php esc_html_e( 'New applications land here.', 'vakanssi' ); ?></span>
					</span>
				</div>
			</td>
			<td class="vakanssi-stage-row__type">
				<?php
				// The entry row of a pipeline an older version let a closed stage
				// lead: named here, next to the field, because the save is
				// refused until it changes. settings-pipeline.js keeps this in
				// step as rows move and types change.
				$type_error    = $is_entry && ! $is_blank && StageService::TYPE_OPEN !== $type;
				$type_error_id = 'vakanssi-stage-typeerror-' . (int) $index;
				?>
				<select name="<?php echo esc_attr( $base . '[type]' ); ?>" class="vakanssi-stage-row__typeselect" data-was="<?php echo esc_attr( $type ); ?>" aria-label="<?php esc_attr_e( 'Stage type', 'vakanssi' ); ?>"<?php echo $type_error ? ' aria-invalid="true" aria-describedby="' . esc_attr( $type_error_id ) . '"' : ''; ?>>
					<?php foreach ( $types as $value => $label ) : ?>
						<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $type, $value ); ?>><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select>
				<p class="vakanssi-stage-row__typeerror" id="<?php echo esc_attr( $type_error_id ); ?>"<?php echo $type_error ? '' : ' hidden'; ?>>
					<?php echo esc_html( StageService::entry_type_error() ); ?>
				</p>
				<p class="vakanssi-stage-row__warn" role="status" hidden></p>
			</td>
			<td class="vakanssi-stage-row__count"><?php echo esc_html( number_format_i18n( $count ) ); ?></td>
			<td class="vakanssi-stage-row__delete">
				<?php
				if ( $id > 0 && 0 === $count ) {
					printf(
						'<input type="checkbox" name="%1$s" value="1" aria-label="%2$s" />',
						esc_attr( $base . '[delete]' ),
						/* translators: %s: stage name. */
						esc_attr( sprintf( __( 'Delete the stage %s', 'vakanssi' ), $name ) )
					);
				} elseif ( $id > 0 ) {
					// Refused up front rather than after the save: save_stages()
					// asks the same question and rejects the whole save, so an
					// enabled box here would only teach the user that ticking it
					// loses every other edit on the screen.
					$reason = sprintf(
						/* translators: %s: number of applications. */
						_n(
							'Holds %s application. Move it out before deleting this stage.',
							'Holds %s applications. Move them out before deleting this stage.',
							$count,
							'vakanssi'
						),
						number_format_i18n( $count )
					);
					// Deliberately NOT a `title` attribute: the browser sits on
					// one for about a second before showing it, and "why is
					// there no delete box here" is a question you want answered
					// the moment you look. The bubble beside it is CSS-only and
					// near-instant. Nothing is hover-only, though: the count in
					// the previous cell and the note under the table already
					// carry the same fact for anyone who never hovers.
					printf(
						'<span class="vakanssi-stage-row__locked">%1$s<span class="vakanssi-stage-row__why" aria-hidden="true">%2$s</span><span class="screen-reader-text">%3$s</span></span>',
						wp_kses( SettingsUi::icon( 'lock' ), Svg::icons() ),
						esc_html( $reason ),
						esc_html( $reason )
					);
				}
				?>
			</td>
		</tr>
		<?php
	}

	/**
	 * Handle the save POST.
	 *
	 * @return void
	 */
	public function handle_save() {
		if ( ! current_user_can( Capabilities::MANAGE_PIPELINE ) ) {
			wp_die( esc_html__( 'You do not have permission to edit the pipeline.', 'vakanssi' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::ACTION );

		// map_deep(), not Sanitizer::deep(): every leaf here is a short,
		// single-line value (row id, name, type, hex color, position, delete
		// flag) with no textarea/newline field among them, so a coarse
		// sanitize_text_field() pass up front is safe. The per-leaf
		// sanitize_text_field()/sanitize_key()/sanitize_hex_color() calls
		// below are the narrowing pass and are idempotent on top of it.
		$posted = isset( $_POST['stages'] ) && is_array( $_POST['stages'] )
			? map_deep( wp_unslash( $_POST['stages'] ), 'sanitize_text_field' )
			: array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- check_admin_referer( self::ACTION ) ran above.

		// Sort by the Order field, then drop delete-flagged and blank rows.
		usort(
			$posted,
			static function ( $a, $b ) {
				return ( isset( $a['position'] ) ? (int) $a['position'] : 0 ) <=> ( isset( $b['position'] ) ? (int) $b['position'] : 0 );
			}
		);

		$rows = array();
		foreach ( $posted as $row ) {
			if ( ! empty( $row['delete'] ) ) {
				continue; // Excluded → save_stages deletes it (guarded when non-empty).
			}
			$rows[] = array(
				'id'    => isset( $row['id'] ) ? (int) $row['id'] : 0,
				'name'  => isset( $row['name'] ) ? sanitize_text_field( $row['name'] ) : '',
				'type'  => isset( $row['type'] ) ? sanitize_key( $row['type'] ) : 'open',
				'color' => isset( $row['color'] ) ? sanitize_hex_color( $row['color'] ) : '',
			);
		}

		$result = ( new StageService() )->save_stages( 0, $rows );
		$status = is_wp_error( $result ) ? $result->get_error_code() : 'saved';

		wp_safe_redirect( $this->tab_url( $status ) );
		exit;
	}

	/**
	 * Human message for a save error code.
	 *
	 * @param string $code Error code / status flag.
	 * @return string
	 */
	private function error_message( $code ) {
		switch ( $code ) {
			case 'vakanssi_need_open':
				return __( 'Keep at least one open stage; new applicants need an entry stage.', 'vakanssi' );
			case 'vakanssi_first_stage_not_open':
				return StageService::first_stage_not_open_message();
			case 'vakanssi_no_stages':
				return __( 'A pipeline needs at least one stage.', 'vakanssi' );
			case 'vakanssi_stage_unnamed':
				return __( 'Every stage needs a name. To remove a stage, tick its Delete box instead. Nothing was saved.', 'vakanssi' );
			case 'vakanssi_stage_not_empty':
				return __( 'A stage you tried to delete still holds applications. Move them first, then delete it.', 'vakanssi' );
			default:
				return __( 'The pipeline could not be saved. Please try again.', 'vakanssi' );
		}
	}
}
