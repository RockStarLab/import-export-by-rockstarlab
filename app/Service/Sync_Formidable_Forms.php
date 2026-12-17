<?php
/** Carry Formidable Forms forms with the posts and pages that show them (Content Sync push and pull). */
namespace RockStarLab\ImportExport\Service;

defined( 'ABSPATH' ) || exit;

/**
 * A page shows a form through [formidable id="N"] (or id="form-key") or the block
 * <!-- wp:formidable/simple-form {"formId":"N"} /-->. The form, its fields and its actions (emails,
 * confirmations) live in Formidable's own tables and posts, so copying the page alone leaves the other
 * site without the form or pointing at another form with the same ID. The sender adds the form as
 * Formidable's own XML export (form, fields, actions); the receiver runs Formidable's XML import, which
 * updates the form with the same form key or creates it and maps field IDs in actions, then re-points
 * numeric shortcodes and blocks. A shortcode by form key keeps working as it is. Entries are not sent.
 */
class Sync_Formidable_Forms {
	const PAYLOAD_KEY = 'rsl_ie_formidable_forms';
	const MAX_FORMS   = 20;
	const MAX_BYTES   = 2097152;

	public static function register() {
		add_filter( 'rsl_ie_sync_post_payload', array( __CLASS__, 'payload' ), 10, 2 );
		add_action( 'rsl_ie_sync_post_received', array( __CLASS__, 'received' ), 10, 2 );
	}

	private static function active() {
		return class_exists( '\FrmForm' ) && class_exists( '\FrmXMLHelper' ) && class_exists( '\FrmAppHelper' ) && class_exists( '\FrmFormActionsController' ) && class_exists( '\FrmDb' );
	}

	/**
	 * Form IDs or keys shown by post content.
	 *
	 * @param string $content Post content.
	 * @return array Numeric IDs as int, keys as string.
	 */
	public static function refs( $content ) {
		if ( ! is_string( $content ) || ( false === strpos( $content, '[formidable' ) && false === strpos( $content, 'wp:formidable/simple-form' ) ) ) {
			return array();
		}
		preg_match_all( '/\[formidable\s[^\]]*\bid\s*=\s*["\']?([A-Za-z0-9_-]+)|<!--\s+wp:formidable\/simple-form\s+\{[^}]*"formId"\s*:\s*"?(\d+)/', $content, $m );
		$out = array();
		foreach ( array_merge( $m[1], $m[2] ) as $ref ) {
			if ( '' === $ref ) {
				continue;
			}
			$out[] = ctype_digit( $ref ) ? (int) $ref : $ref;
		}
		return array_values( array_unique( $out, SORT_REGULAR ) );
	}

	/** A top-level form that exists here, or null. */
	private static function form( $ref ) {
		$form = \FrmForm::getOne( $ref );
		return ( $form && empty( $form->parent_form_id ) && 'trash' !== $form->status ) ? $form : null;
	}

	/**
	 * Formidable's own XML export of one form (with repeater child forms) and its actions, without
	 * sending download headers (the payload is built inside a REST or AJAX request).
	 *
	 * @param int $form_id Form.
	 * @return string
	 */
	public static function export_xml( $form_id ) {
		global $wpdb;
		$type    = array( 'forms', 'actions' );
		$args    = array( 'ids' => array( (int) $form_id ) );
		$tables  = array(
			'forms'   => $wpdb->prefix . 'frm_forms',
			'actions' => $wpdb->posts,
		);
		$records = array(
			'forms'   => \FrmDb::get_col(
				$tables['forms'],
				array(
					'or'                              => 1,
					$tables['forms'] . '.id'             => $args['ids'],
					$tables['forms'] . '.parent_form_id' => $args['ids'],
				),
				$tables['forms'] . '.id'
			),
			'actions' => \FrmDb::get_col(
				$tables['actions'],
				array(
					'post_type'  => \FrmFormActionsController::$action_post_type,
					'menu_order' => $args['ids'],
				),
				$tables['actions'] . '.ID'
			),
		);
		$view = \FrmAppHelper::plugin_path() . '/classes/views/xml/xml.php';
		if ( ! $records['forms'] || ! is_readable( $view ) ) {
			return '';
		}
		ob_start();
		echo '<?xml version="1.0" encoding="' . esc_attr( get_bloginfo( 'charset' ) ) . "\" ?>\n";
		include $view;
		return (string) ob_get_clean();
	}

	/**
	 * Sender: add the forms a post shows to its payload.
	 *
	 * @param array    $post_data Post payload.
	 * @param \WP_Post $post      Post.
	 * @return array
	 */
	public static function payload( $post_data, $post ) {
		if ( ! self::active() || ! $post instanceof \WP_Post || ! current_user_can( 'manage_options' ) ) {
			return $post_data;
		}
		$forms = array();
		foreach ( array_slice( self::refs( $post->post_content ), 0, self::MAX_FORMS ) as $ref ) {
			$form = self::form( $ref );
			if ( ! $form || isset( $forms[ (int) $form->id ] ) ) {
				continue;
			}
			$xml = self::export_xml( (int) $form->id );
			if ( '' === $xml || strlen( $xml ) > self::MAX_BYTES ) {
				continue;
			}
			$forms[ (int) $form->id ] = array(
				'id'  => (int) $form->id,
				'key' => (string) $form->form_key,
				'xml' => $xml,
			);
		}
		if ( $forms ) {
			$post_data[ self::PAYLOAD_KEY ] = $forms;
		}
		return $post_data;
	}

	/**
	 * Receiver: import the forms of a received post and point its content at them.
	 *
	 * @param int   $post_id   Local post.
	 * @param array $post_data Received post.
	 */
	public static function received( $post_id, $post_data ) {
		$forms = is_array( $post_data ) ? ( $post_data[ self::PAYLOAD_KEY ] ?? null ) : null;
		if ( ! is_array( $forms ) || ! $forms || ! self::active() || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$map = self::import( $forms );
		if ( ! $map ) {
			return;
		}
		$content = (string) get_post_field( 'post_content', $post_id, 'raw' );
		$fixed   = self::apply( $content, $map );
		if ( $fixed !== $content ) {
			global $wpdb;
			// Direct update: the post is mid-save, and its own hooks run when the sync finishes it.
			$wpdb->update( $wpdb->posts, array( 'post_content' => $fixed ), array( 'ID' => (int) $post_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			clean_post_cache( (int) $post_id );
		}
	}

	/**
	 * Import forms from received data with Formidable's XML import.
	 *
	 * @param array $forms Entries of [id, key, xml].
	 * @return array Source form ID => local form ID.
	 */
	public static function import( array $forms ) {
		$map = array();
		foreach ( array_slice( $forms, 0, self::MAX_FORMS, true ) as $f ) {
			$source_id = is_array( $f ) ? absint( $f['id'] ?? 0 ) : 0;
			$xml       = is_array( $f ) && is_string( $f['xml'] ?? null ) ? $f['xml'] : '';
			if ( ! $source_id || '' === $xml || strlen( $xml ) > self::MAX_BYTES || false !== stripos( $xml, '<!DOCTYPE' ) ) {
				continue;
			}
			$previous = libxml_use_internal_errors( true );
			$doc      = simplexml_load_string( $xml, 'SimpleXMLElement', LIBXML_NONET );
			libxml_clear_errors();
			libxml_use_internal_errors( $previous );
			if ( ! $doc || ! isset( $doc->form ) ) {
				continue;
			}
			// Only forms and their actions: never views, terms or other posts.
			$keep = \FrmFormActionsController::$action_post_type;
			foreach ( array( 'term' ) as $drop ) {
				unset( $doc->{$drop} );
			}
			if ( isset( $doc->view ) ) {
				for ( $i = count( $doc->view ) - 1; $i >= 0; $i-- ) {
					if ( (string) $doc->view[ $i ]->post_type !== $keep ) {
						unset( $doc->view[ $i ] );
					}
				}
			}
			// Formidable updates a form with the same key, but finds its actions only by name and date,
			// which differ on the copy: drop the copy's actions so the import makes them once.
			foreach ( $doc->form as $item ) {
				$existing = (string) $item->form_key !== '' ? \FrmForm::getOne( (string) $item->form_key ) : null;
				if ( $existing && (int) $existing->id > 0 ) {
					foreach ( get_posts( array( 'post_type' => $keep, 'menu_order' => (int) $existing->id, 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids' ) ) as $old ) {
						wp_delete_post( (int) $old, true );
					}
				}
			}
			$result = \FrmXMLHelper::import_xml_now( $doc );
			$local  = is_array( $result ) ? absint( $result['forms'][ $source_id ] ?? 0 ) : 0;
			if ( $local ) {
				$map[ $source_id ] = $local;
				\FrmForm::clear_form_cache();
			}
		}
		return $map;
	}

	/**
	 * Re-point numeric form IDs in post content.
	 *
	 * @param string $content Post content.
	 * @param array  $map     Source ID => local ID.
	 * @return string
	 */
	public static function apply( $content, array $map ) {
		if ( ! $map || ! is_string( $content ) ) {
			return $content;
		}
		$swap    = static function ( $id ) use ( $map ) { return isset( $map[ (int) $id ] ) ? (string) $map[ (int) $id ] : $id; };
		$content = preg_replace_callback( '/(\[formidable\s[^\]]*\bid\s*=\s*["\']?)(\d+)(?=["\'\s\]\/])/', static function ( $m ) use ( $swap ) { return $m[1] . $swap( $m[2] ); }, $content );
		$content = preg_replace_callback( '/(<!--\s+wp:formidable\/simple-form\s+\{[^}]*"formId"\s*:\s*"?)(\d+)/', static function ( $m ) use ( $swap ) { return $m[1] . $swap( $m[2] ); }, $content );
		return (string) $content;
	}
}
