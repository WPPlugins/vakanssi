<?php
/**
 * Escaping for list-table bulk-action labels.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * WP_List_Table::bulk_actions() prints each label between `<option>` tags
 * without escaping it (wp-admin/includes/class-wp-list-table.php). The plugin's
 * bulk-action menus end in public filters, and stage names and teammate names
 * reach their labels, so the labels are escaped before they are handed to core.
 */
final class BulkActionLabels {

	/**
	 * Escape every label; an optgroup (an array value, core since 5.6) is
	 * escaped one level down, its key being core's own esc_attr()'d group label.
	 *
	 * @param mixed $actions Action key => label, or group label => (key => label).
	 * @return array<int|string, string|array<int|string, string>>
	 */
	public static function escape( $actions ) {
		$escaped = array();
		foreach ( (array) $actions as $key => $label ) {
			if ( is_array( $label ) ) {
				$escaped[ $key ] = self::escape( $label );
				continue;
			}
			if ( is_scalar( $label ) ) {
				$escaped[ $key ] = esc_html( (string) $label );
			}
		}

		return $escaped;
	}
}
