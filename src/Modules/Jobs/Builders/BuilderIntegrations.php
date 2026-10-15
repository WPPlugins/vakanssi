<?php
/**
 * Page-builder integrations loader (Elementor, Divi).
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Jobs\Builders;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers the native jobs-list elements for the page builders — an Elementor
 * widget and a Divi module — without ever loading builder-dependent code on a
 * site where that builder is absent.
 *
 * Safety model: each builder class extends a base class the builder itself
 * ships (`\Elementor\Widget_Base`, `ET_Builder_Module`). The plugin
 * autoloader deny-lists those files ({@see \Vakanssi\Support\Autoloader::BUILDER_SHELLS}),
 * so a plain `class_exists()` or a stray `use` cannot fatal a site where the
 * builder is absent; the ONLY load path is the explicit require inside the
 * builder's own registration hook below, behind a presence check. On a site
 * without the builder the hook never fires (and even if a third party fired
 * it, the guard bails before the class file is touched).
 */
final class BuilderIntegrations {

	/**
	 * Hook registration. Both hooks are builder-owned: they only ever fire
	 * when that builder is installed and active.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'elementor/widgets/register', array( $this, 'register_elementor_widget' ) );
		add_action( 'elementor/elements/categories_registered', array( $this, 'register_elementor_category' ) );
		add_action( 'et_builder_ready', array( $this, 'register_divi_module' ) );
	}

	/**
	 * Register a "Vakanssi" panel category so all Vakanssi widgets group
	 * together instead of scattering through Elementor's General section. Runs
	 * on an Elementor-owned hook, so it only fires when Elementor is active.
	 *
	 * @param object $elements_manager Elementor elements manager (\Elementor\Elements_Manager).
	 * @return void
	 */
	public function register_elementor_category( $elements_manager ) {
		if ( ! is_object( $elements_manager ) || ! method_exists( $elements_manager, 'add_category' ) ) {
			return;
		}

		$elements_manager->add_category(
			'vakanssi',
			array(
				'title' => __( 'Vakanssi', 'vakanssi' ),
				'icon'  => 'eicon-briefcase',
			)
		);
	}

	/**
	 * Register the jobs widget with Elementor.
	 *
	 * Runs on `elementor/widgets/register`, which passes the widgets manager.
	 * Guarded by `did_action( 'elementor/loaded' )` plus a class check so the
	 * widget file (which extends an Elementor base class) is only declared
	 * when Elementor is genuinely booted.
	 *
	 * @param object $widgets_manager Elementor widgets manager (\Elementor\Widgets_Manager).
	 * @return void
	 */
	public function register_elementor_widget( $widgets_manager ) {
		if ( ! did_action( 'elementor/loaded' ) || ! class_exists( '\Elementor\Widget_Base' ) ) {
			return;
		}
		if ( ! is_object( $widgets_manager ) ) {
			return;
		}

		require_once __DIR__ . '/WidgetContext.php';
		require_once __DIR__ . '/ElementorJobsWidget.php';
		require_once __DIR__ . '/ElementorApplyWidget.php';
		require_once __DIR__ . '/ElementorJobDetailsWidget.php';

		$widgets = array(
			new ElementorJobsWidget(),
			new ElementorApplyWidget(),
			new ElementorJobDetailsWidget(),
		);

		foreach ( $widgets as $widget ) {
			if ( method_exists( $widgets_manager, 'register' ) ) {
				// Elementor >= 3.5.
				$widgets_manager->register( $widget );
			} elseif ( method_exists( $widgets_manager, 'register_widget_type' ) ) {
				// Elementor < 3.5.
				$widgets_manager->register_widget_type( $widget );
			}
		}
	}

	/**
	 * Register the jobs module with the Divi Builder.
	 *
	 * Runs on `et_builder_ready`; instantiating an `ET_Builder_Module`
	 * subclass during that hook is Divi's registration mechanism (the parent
	 * constructor adds the module to the builder's registry).
	 *
	 * @return void
	 */
	public function register_divi_module() {
		if ( ! class_exists( 'ET_Builder_Module' ) ) {
			return;
		}

		require_once __DIR__ . '/DiviJobsModule.php';

		new DiviJobsModule();
	}
}
