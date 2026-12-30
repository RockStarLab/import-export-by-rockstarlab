<?php
/**
 * Main App Class
 *
 * Singleton class for plugin initialization and global access.
 *
 * @package RockStarLab\ImportExport
 */
namespace RockStarLab\ImportExport;

defined( 'ABSPATH' ) or exit;

class App {

	private static $instance = null;

	/**
	 * @var array Configuration array
	 */
	public $Config;

	/**
	 * @var \RockStarLab\ImportExport\View\View View instance
	 */
	public $View;

	/**
	 * @var \stdClass Controller container
	 */
	public $Controller;

	/**
	 * @var \RockStarLab\ImportExport\Model\Model_Registry Model registry instance
	 */
	public $Model;

	/**
	 * @return static
	 **/
	public static function getInstance() {
		if ( is_null( static::$instance ) ) {
			static::$instance = new static();
		}

		return static::$instance;
	}

	private function __construct() {
		// Initialize model registry
		$this->Model = new \RockStarLab\ImportExport\Model\Model_Registry();
	}

	private function __clone() {
	}

	/**
	 * Run the core
	 **/
	public function run() {
		// Check if database tables exist and create if needed
		if ( ! \RockStarLab\ImportExport\Helper\Database_Migration::tables_exist() ) {
			\RockStarLab\ImportExport\Helper\Database_Migration::create_tables();
		} else {
			// Check if database needs migration (version changed)
			$current_version = \RockStarLab\ImportExport\Helper\Database_Migration::get_version();
			$latest_version  = \RockStarLab\ImportExport\Helper\Database_Migration::DB_VERSION;

			if ( version_compare( $current_version, $latest_version, '<' ) ) {
				\RockStarLab\ImportExport\Helper\Database_Migration::create_tables();
			}
		}

		// Deleting a network site dropped only the WordPress tables: the plugin's tables stayed
		// and a new site with the same ID inherited its jobs, connections and keys.
		add_filter( 'wpmu_drop_tables', array( \RockStarLab\ImportExport\Helper\Database_Migration::class, 'add_site_tables_to_drop' ), 10, 2 );

		// Initialize Media Hash helper to add MD5 hashes to all uploads
		\RockStarLab\ImportExport\Helper\Media_Hash::init();

		// Initialize Chunk Upload handler for large file uploads
		new \RockStarLab\ImportExport\Helper\Chunk_Upload();
		\RockStarLab\ImportExport\Service\Job_Runner::register();
		\RockStarLab\ImportExport\Helper\Import_History::register();
		// Content Sync: remember edits of synced posts, so a sync does not overwrite them silently.
		\RockStarLab\ImportExport\Helper\Sync_Conflict::register();
		// WP Recipe Maker recipes travel with the posts that show them.
		\RockStarLab\ImportExport\Service\Sync_WP_Recipe_Maker::register();
		\RockStarLab\ImportExport\Service\Sync_TablePress::register();
		// MetaSlider slideshows travel with the posts that show them.
		\RockStarLab\ImportExport\Service\Sync_MetaSlider::register();
		\RockStarLab\ImportExport\Service\Sync_WPCode::register();
		// Gravity Forms forms travel with the pages that show them.
		\RockStarLab\ImportExport\Service\Sync_Gravity_Forms::register();
		// Ninja Forms forms travel with the pages that show them.
		\RockStarLab\ImportExport\Service\Sync_Ninja_Forms::register();
		\RockStarLab\ImportExport\Service\Sync_Formidable_Forms::register();
		\RockStarLab\ImportExport\Service\Sync_Ultimate_Member::register();
		\RockStarLab\ImportExport\Service\Sync_Shortcode_Posts::register();
		\RockStarLab\ImportExport\Service\Sync_Smart_Slider::register();
		\RockStarLab\ImportExport\Service\Sync_WP_Go_Maps::register();
		\RockStarLab\ImportExport\Service\Store_Locator_Fields::register();
		\RockStarLab\ImportExport\Service\Strong_Testimonials_Fields::register();
		// Envira Gallery galleries travel with the posts that show them.
		\RockStarLab\ImportExport\Service\Sync_Envira_Gallery::register();
		\RockStarLab\ImportExport\Service\Events_Calendar_Fields::register();
		\RockStarLab\ImportExport\Service\Sync_Download_Monitor::register();
		\RockStarLab\ImportExport\Service\Sync_Site_Reviews::register();
		\RockStarLab\ImportExport\Service\Sync_Easy_Accordion::register();
		\RockStarLab\ImportExport\Service\Sync_WPForms::register();
		\RockStarLab\ImportExport\Service\Sync_Forminator::register();
		\RockStarLab\ImportExport\Service\Sync_Everest_Forms::register();
		\RockStarLab\ImportExport\Service\Sync_Fluent_Forms::register();
		\RockStarLab\ImportExport\Service\Sync_Meta_Box::register();
		\RockStarLab\ImportExport\Service\Sync_Pods::register();
		\RockStarLab\ImportExport\Service\Sync_Popup_Maker::register();
		\RockStarLab\ImportExport\Service\Sync_FooGallery::register();
		\RockStarLab\ImportExport\Service\Sync_Modula::register();
		\RockStarLab\ImportExport\Service\Sync_Block_Post_Refs::register();
		\RockStarLab\ImportExport\Service\Pods_Fields::register();
		// Field plugins added with the rsl_ie_field_providers filter (Meta Box, …).
		\RockStarLab\ImportExport\Service\Field_Providers::register();
		// All in One SEO, SEOPress and The SEO Framework as field plugins (Yoast and Rank Math have their own groups).
		\RockStarLab\ImportExport\Helper\Seo_Plugin_Fields::register();
		// Events Manager events and locations (dates, location, tickets) as a field plugin.
		\RockStarLab\ImportExport\Service\Events_Manager_Fields::register();
		// WP Job Manager job listings (location, application, expiry date, job type) as a field plugin.
		\RockStarLab\ImportExport\Service\WP_Job_Manager_Fields::register();
		\RockStarLab\ImportExport\Service\Sync_LearnPress::register();
		// Events Manager rows (dates, location, tickets) of synced events.
		\RockStarLab\ImportExport\Service\Sync_Events_Manager::register();
		\RockStarLab\ImportExport\Service\Sync_BbPress::register();

		// Load core classes
		$this->_dispatch();
	}

	/**
	 * Load and instantiate all application
	 * classes neccessary for this theme
	 **/
	private function _dispatch() {

		$this->Config = require_once RSL_IE_PATH . '/app/config.php';

		$this->Controller = new \stdClass();
		$this->View       = new \RockStarLab\ImportExport\View\View();

		// Load controllers manually
		$controllers = [
			'Abilities_Controller',
			'Agent_Controller',
			'Files_Controller',
			'Init',
		];

		$this->_load_controllers( $controllers );
	}

	/**
	 * Autoload core modules in a specific directory
	 *
	 * @param string
	 * @param string
	 * @param bool
	 **/
	private function _load_modules( $layer, $dir = '/' ) {

		$directory = RSL_IE_PATH . '/app/' . $layer . $dir;
		$handle    = opendir( $directory );

		if ( count( glob( "$directory/*" ) ) === 0 ) {
			return false;
		}

		while ( false !== ( $file = readdir( $handle ) ) ) {

			if ( is_file( $directory . $file ) ) {

				// Figure out class name from file name
				$class = str_replace( '.php', '', $file );

				// Avoid recursion
				if ( $class !== get_class( $this ) ) {
					$classPath            = "\\RockStarLab\ImportExport\\{$layer}\\{$class}";
					$this->$layer->$class = new $classPath();
				}
			}
		}
	}

	/**
	 * Autoload controllers in specific order
	 */
	private function _load_controllers( $list ) {

		$directory = RSL_IE_PATH . '/app/Controller/';

		foreach ( $list as $controller_name ) {

			if ( is_file( $directory . $controller_name . '.php' ) ) {
				// Convert controller name to class name (first letter uppercase)
				$class = ucfirst( $controller_name );

				// Avoid recursion
				if ( $class !== get_class( $this ) ) {
					$classPath                          = "\\RockStarLab\ImportExport\\Controller\\{$class}";
					$this->Controller->$controller_name = new $classPath();
				}
			}
		}
	}

	/**
	 * Deactivate plugin hook
	 */
	public static function deactivate_cleanup() {
	}
}
