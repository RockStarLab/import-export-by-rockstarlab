<?php
/** Carry Smart Slider 3 sliders with the posts and pages that show them (Content Sync push and pull). */
namespace RockStarLab\ImportExport\Service;

defined( 'ABSPATH' ) || exit;

/**
 * A page shows a slider through [smartslider3 slider="N"] or the block
 * <!-- wp:nextend/smartslider3 {"slider":"N"} -->. The slider, its slides and its layers live in
 * Smart Slider's own tables, and its images in the uploads folder, so the page alone shows nothing on
 * the other site. The sender adds the slider as Smart Slider's own .ss3 export (slider, slides,
 * layers, images); the receiver runs Smart Slider's import. The first sync creates a slider; later
 * syncs replace that same slider in place, so its ID and every page that shows it stay the same.
 */
class Sync_Smart_Slider {
	const PAYLOAD_KEY = 'rsl_ie_smart_slider';
	const MAP_OPTION  = 'rsl_ie_smart_slider_map';
	const MAX_SLIDERS = 10;
	const MAX_BYTES   = 15728640;

	public static function register() {
		add_filter( 'rsl_ie_sync_post_payload', array( __CLASS__, 'payload' ), 10, 2 );
		add_action( 'rsl_ie_sync_post_received', array( __CLASS__, 'received' ), 10, 2 );
	}

	private static function active() {
		return class_exists( '\Nextend\SmartSlider3\BackupSlider\ExportSlider' ) && class_exists( '\Nextend\SmartSlider3\BackupSlider\ImportSlider' )
			&& class_exists( '\Nextend\SmartSlider3\Application\ApplicationSmartSlider3' ) && class_exists( '\Nextend\Framework\Misc\Zip\Reader' )
			&& class_exists( '\Nextend\Framework\Misc\Zip\Creator' ) && class_exists( '\Nextend\SmartSlider3\Application\Model\ModelSliders' );
	}

	/**
	 * Slider IDs shown by post content.
	 *
	 * @param string $content Post content.
	 * @return int[]
	 */
	public static function refs( $content ) {
		if ( ! is_string( $content ) || ( false === strpos( $content, '[smartslider3' ) && false === strpos( $content, 'wp:nextend/smartslider3' ) ) ) {
			return array();
		}
		preg_match_all( '/\[smartslider3\s[^\]]*\bslider\s*=\s*["\']?(\d+)|<!--\s+wp:nextend\/smartslider3\s+\{[^}]*"slider"\s*:\s*"?(\d+)/', $content, $m );
		$out = array();
		foreach ( array_merge( $m[1], $m[2] ) as $id ) {
			if ( '' !== $id && (int) $id > 0 ) {
				$out[] = (int) $id;
			}
		}
		return array_values( array_unique( $out ) );
	}

	private static function admin_app() {
		if ( ! function_exists( 'wp_tempnam' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		return \Nextend\SmartSlider3\Application\ApplicationSmartSlider3::getInstance()->getApplicationTypeAdmin();
	}

	/** The slider row, or null when there is none with this ID. */
	private static function slider( $id ) {
		$model  = new \Nextend\SmartSlider3\Application\Model\ModelSliders( self::admin_app() );
		$slider = $model->get( (int) $id );
		return is_array( $slider ) && ! empty( $slider['id'] ) ? $slider : null;
	}

	/**
	 * Smart Slider's own .ss3 export of one slider, as a string.
	 *
	 * @param int $id Slider ID.
	 * @return string
	 */
	public static function export( $id ) {
		$export = new \Nextend\SmartSlider3\BackupSlider\ExportSlider( self::admin_app(), (int) $id );
		$file   = $export->create( true );
		if ( ! is_string( $file ) || ! is_file( $file ) ) {
			return '';
		}
		$data = filesize( $file ) <= self::MAX_BYTES ? (string) file_get_contents( $file ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions
		\Nextend\SmartSlider3\BackupSlider\ExportSlider::deleteFile( $file );
		return $data;
	}

	/**
	 * Sender: add the sliders a post shows to its payload.
	 *
	 * @param array    $post_data Post payload.
	 * @param \WP_Post $post      Post.
	 * @return array
	 */
	public static function payload( $post_data, $post ) {
		if ( ! self::active() || ! $post instanceof \WP_Post || ! current_user_can( 'manage_options' ) ) {
			return $post_data;
		}
		$sliders = array();
		foreach ( array_slice( self::refs( $post->post_content ), 0, self::MAX_SLIDERS ) as $id ) {
			$slider = self::slider( $id );
			if ( ! $slider || 'group' === ( $slider['type'] ?? '' ) ) {
				continue;
			}
			$data = self::export( $id );
			if ( '' === $data ) {
				continue;
			}
			$sliders[ $id ] = array(
				'id'    => $id,
				'title' => (string) ( $slider['title'] ?? '' ),
				'site'  => untrailingslashit( home_url() ),
				'ss3'   => base64_encode( $data ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
			);
		}
		if ( $sliders ) {
			$post_data[ self::PAYLOAD_KEY ] = $sliders;
		}
		return $post_data;
	}

	/**
	 * Receiver: import the sliders of a received post and point its content at them.
	 *
	 * @param int   $post_id   Local post.
	 * @param array $post_data Received post.
	 */
	public static function received( $post_id, $post_data ) {
		$sliders = is_array( $post_data ) ? ( $post_data[ self::PAYLOAD_KEY ] ?? null ) : null;
		if ( ! is_array( $sliders ) || ! $sliders || ! self::active() || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$map = self::import( $sliders );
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
	 * The .ss3 data with the slider ID inside set to $id, so Smart Slider's replace mode overwrites that
	 * slider. Empty when the file is not a valid export.
	 *
	 * @param string $ss3 Export file content.
	 * @param int    $id  Local slider ID.
	 * @return string
	 */
	private static function with_slider_id( $ss3, $id ) {
		$tmp = wp_tempnam( 'rsl-ie-ss3' );
		file_put_contents( $tmp, $ss3 ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$files = \Nextend\Framework\Misc\Zip\Reader::read( $tmp );
		wp_delete_file( $tmp );
		if ( ! is_array( $files ) || ! isset( $files['data'] ) || ! is_string( $files['data'] ) ) {
			return '';
		}
		$parser = new \Nextend\SmartSlider3\BackupSlider\Serialize\Parser();
		if ( ! $parser->isValidData( $files['data'] ) ) {
			return '';
		}
		// Only the classes Smart Slider's own import allows.
		$backup = unserialize( $files['data'], array( 'allowed_classes' => array( \Nextend\SmartSlider3\BackupSlider\BackupData::class, \Nextend\SmartSlider3\Slider\SliderParams::class ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
		if ( ! $backup instanceof \Nextend\SmartSlider3\BackupSlider\BackupData || ! is_array( $backup->slider ) ) {
			return '';
		}
		$backup->slider['id'] = (int) $id;
		$zip = new \Nextend\Framework\Misc\Zip\Creator();
		foreach ( (array) ( $files['images'] ?? array() ) as $name => $content ) {
			if ( is_string( $content ) ) {
				$zip->addFile( $content, 'images/' . basename( (string) $name ) );
			}
		}
		$zip->addFile( serialize( $backup ), 'data' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
		return (string) $zip->file();
	}

	/**
	 * Import sliders from received data with Smart Slider's own import.
	 *
	 * @param array $sliders Entries of [id, title, site, ss3].
	 * @return array Source slider ID => local slider ID.
	 */
	public static function import( array $sliders ) {
		$known = get_option( self::MAP_OPTION, array() );
		$known = is_array( $known ) ? $known : array();
		$map   = array();
		foreach ( array_slice( $sliders, 0, self::MAX_SLIDERS, true ) as $item ) {
			$source = is_array( $item ) ? absint( $item['id'] ?? 0 ) : 0;
			$ss3    = is_array( $item ) && is_string( $item['ss3'] ?? null ) ? base64_decode( $item['ss3'], true ) : false; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
			if ( ! $source || ! is_string( $ss3 ) || '' === $ss3 || strlen( $ss3 ) > self::MAX_BYTES ) {
				continue;
			}
			$site = untrailingslashit( esc_url_raw( (string) ( $item['site'] ?? '' ) ) );
			if ( $site === untrailingslashit( home_url() ) ) {
				// Pulled back to the site it came from: the slider is this site's own.
				if ( self::slider( $source ) ) {
					$map[ $source ] = $source;
				}
				continue;
			}
			$key    = md5( $site ) . ':' . $source;
			$local  = isset( $known[ $key ] ) ? (int) $known[ $key ] : 0;
			$import = new \Nextend\SmartSlider3\BackupSlider\ImportSlider( self::admin_app() );
			if ( $local && self::slider( $local ) ) {
				$ss3 = self::with_slider_id( $ss3, $local );
				if ( '' === $ss3 ) {
					continue;
				}
				$import->enableReplace();
			}
			try {
				$new = $import->import( $ss3, 0, 'clone', 1, false );
			} catch ( \Throwable $e ) {
				$new = false;
			}
			if ( ! $new ) {
				continue;
			}
			$known[ $key ]  = (int) $new;
			$map[ $source ] = (int) $new;
			if ( class_exists( '\Nextend\SmartSlider3\PublicApi\Project' ) ) {
				\Nextend\SmartSlider3\PublicApi\Project::clearCache( (int) $new );
			}
		}
		update_option( self::MAP_OPTION, $known, false );
		return $map;
	}

	/**
	 * Point slider shortcodes and blocks at the local sliders.
	 *
	 * @param string $content Post content.
	 * @param array  $map     Source slider ID => local slider ID.
	 * @return string
	 */
	public static function apply( $content, array $map ) {
		if ( ! $map || ! is_string( $content ) ) {
			return $content;
		}
		$swap    = static function ( $id ) use ( $map ) { return isset( $map[ (int) $id ] ) ? (string) $map[ (int) $id ] : $id; };
		$content = preg_replace_callback( '/(\[smartslider3\s[^\]]*\bslider\s*=\s*["\']?)(\d+)/', static function ( $m ) use ( $swap ) { return $m[1] . $swap( $m[2] ); }, $content );
		$content = preg_replace_callback( '/(<!--\s+wp:nextend\/smartslider3\s+\{[^}]*"slider"\s*:\s*"?)(\d+)/', static function ( $m ) use ( $swap ) { return $m[1] . $swap( $m[2] ); }, $content );
		return (string) $content;
	}
}
