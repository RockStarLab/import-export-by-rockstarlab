<?php
/**
 * A plugin of custom fields (Meta Box and others) as a source of import and export columns.
 *
 * @package RockStarLab\ImportExport
 */

namespace RockStarLab\ImportExport\Service;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One field plugin. Add an instance with the filter `rsl_ie_field_providers`.
 *
 * A provider lists the fields of an object type with their labels (step 4 of the import,
 * step 3 of the export), turns a stored value into one portable cell (URLs for media, slugs
 * for related posts and terms, logins for users, JSON for repeating values) and back.
 *
 * Every method gets a target: [ 'object_type' => 'post'|'term'|'user', 'subtype' => post type
 * or taxonomy, 'id' => object ID, 0 for an object the dry run would create ].
 */
abstract class Field_Provider {

	/** A field with one plain value (text, number, date, URL). */
	const KIND_TEXT = 'text';

	/** A field whose value must be one of its options (select, radio, checkbox list). */
	const KIND_CHOICE = 'choice';

	/** A field that stores attachment IDs: exported as file URLs. */
	const KIND_MEDIA = 'media';

	/** A field that stores IDs of posts, terms or users: exported as slugs or logins. */
	const KIND_RELATION = 'relation';

	/** A field with repeating values or rows: exported as a JSON list in one cell. */
	const KIND_REPEATER = 'repeater';

	/**
	 * Short ID, letters, digits and "_" (also the start of its column names).
	 *
	 * @return string
	 */
	abstract public function id();

	/**
	 * Name shown to people (the plugin name).
	 *
	 * @return string
	 */
	abstract public function label();

	/**
	 * Whether the field plugin is installed and active.
	 *
	 * @return bool
	 */
	abstract public function is_active();

	/**
	 * Whether the current site may use this provider (a license, for example).
	 *
	 * @return bool
	 */
	public function is_allowed() {
		return true;
	}

	/**
	 * Object types this provider has fields for.
	 *
	 * @return string[]
	 */
	public function object_types() {
		return [ 'post' ];
	}

	/**
	 * Start of the column names of this provider, such as "metabox_".
	 *
	 * @return string
	 */
	public function column_prefix() {
		return sanitize_key( $this->id() ) . '_';
	}

	/**
	 * Whether a column name (without the prefix) is one of this provider's fields on some
	 * object of the site. Used to refuse a misspelled column in an export field list.
	 * The default accepts every name (field plugins with fields that cannot all be listed).
	 *
	 * @param string $name Field name without the prefix.
	 * @return bool
	 */
	public function knows_column( $name ) {
		return '' !== (string) $name;
	}

	/**
	 * Field groups of a target, in the order the field plugin shows them.
	 *
	 * @param array $target Target (object_type, subtype).
	 * @return array List of [ 'id', 'title', 'fields' => list of [ 'name', 'label', 'type', 'kind', 'clone', 'multiple' ] ].
	 */
	abstract public function groups( array $target );

	/**
	 * Stored value of a field as one cell.
	 *
	 * @param array  $target Target (object_type, subtype, id).
	 * @param string $name   Field name (without the column prefix).
	 * @return string|null Null when the field is not one of this provider.
	 */
	abstract public function export_value( array $target, $name );

	/**
	 * Current value as the dry run shows it in "Now". Same as the export cell unless the provider
	 * hides it (a password hash, for example).
	 *
	 * @param array  $target Target (object_type, subtype, id).
	 * @param string $name   Field name.
	 * @return string|null
	 */
	public function dry_run_old( array $target, $name ) {
		return $this->export_value( $target, $name );
	}

	/**
	 * Turn a cell into the value the field plugin stores, without writing it.
	 * In a dry run nothing may be created or downloaded: a media URL stays a URL.
	 *
	 * @param array  $target  Target (object_type, subtype, id).
	 * @param string $name    Field name.
	 * @param string $cell    Cell of the file.
	 * @param bool   $dry_run Dry run.
	 * @return array|\WP_Error [ 'value' => stored value, 'display' => text for the dry run, 'warnings' => string[], 'skip' => bool,
	 *                         'retry' => bool: a related object is missing and may be a later row of the file; the import
	 *                         calls prepare_value() again when the job's rows are done ].
	 */
	abstract public function prepare_value( array $target, $name, $cell, $dry_run );

	/**
	 * Write a value prepared by prepare_value().
	 *
	 * @param array  $target Target (object_type, subtype, id).
	 * @param string $name   Field name.
	 * @param mixed  $value  Prepared value.
	 * @return true|\WP_Error
	 */
	abstract public function save_value( array $target, $name, $value );
}
