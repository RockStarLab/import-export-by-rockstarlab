<?php
/**
 * Dry run contract for importers.
 *
 * @package RockStarLab\ImportExport\Model\Import
 */

namespace RockStarLab\ImportExport\Model\Import;

defined( 'ABSPATH' ) || exit;

/**
 * An importer that can run a row through the same decisions as the import without writing.
 *
 * A dry run calls import_item() with the dry run flag on. The importer must stop before every
 * write (content, users, terms, files, mail, remote requests) and return what the row would do:
 * 'created', 'updated', 'skipped' or a WP_Error with the same message as the import. An importer
 * that does not implement this interface, or returns false from supports_dry_run(), is never run
 * in a dry run: without the flag it would import for real.
 */
interface Dry_Run_Importer {

	/**
	 * Whether this exact class handles the dry run flag. A subclass that changes how rows are
	 * written must declare its own support.
	 *
	 * @return bool
	 */
	public function supports_dry_run();

	/**
	 * Turn the dry run on or off.
	 *
	 * @param bool $enabled Dry run.
	 * @return void
	 */
	public function set_dry_run( $enabled );

	/**
	 * What the last row would change, then forget it.
	 *
	 * @return array|null ['action' => created|updated, 'target_id' => int, 'title' => string,
	 *                    'fields' => [ ['field' => string, 'old' => string|null, 'new' => string, 'changed' => bool], ... ]]
	 */
	public function take_dry_run_change();

	/**
	 * State that later batches of the same dry run need (rows the run would have created).
	 *
	 * @return array
	 */
	public function get_dry_run_state();

	/**
	 * Restore the state saved by get_dry_run_state().
	 *
	 * @param array $state State.
	 * @return void
	 */
	public function set_dry_run_state( array $state );
}
