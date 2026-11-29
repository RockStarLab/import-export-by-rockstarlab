<?php
/** Carry the LearnPress curriculum (sections, lessons, quizzes, questions, answers) with a course (Content Sync push and pull). */
namespace RockStarLab\ImportExport\Service;

defined( 'ABSPATH' ) || exit;

/**
 * LearnPress keeps a course's sections in learnpress_sections, the lessons and quizzes of each
 * section in learnpress_section_items, the questions of a quiz in learnpress_quiz_questions and
 * the answers of a question in learnpress_question_answers. Those rows are not post meta, so a
 * synced course arrives without its curriculum. The sender adds the curriculum with the
 * lessons, quizzes and questions it holds; the receiver creates or updates those posts (found
 * again on the next sync by their source), writes the rows with the local IDs and lets
 * LearnPress rebuild its course cache.
 */
class Sync_LearnPress {
	const PAYLOAD_KEY = 'rsl_ie_learnpress_curriculum';
	const SOURCE_META = '_rsl_ie_lp_source';
	const MAX_ITEMS   = 300;

	/** Meta keys that belong to this site only. */
	const SKIP_META = array( '_edit_lock', '_edit_last', '_thumbnail_id', '_wp_old_slug', '_wp_old_date', self::SOURCE_META );

	public static function register() {
		add_filter( 'rsl_ie_sync_post_payload', array( __CLASS__, 'payload' ), 10, 2 );
		add_action( 'rsl_ie_sync_post_received', array( __CLASS__, 'received' ), 10, 2 );
	}

	private static function active() {
		return class_exists( '\LearnPress' ) && post_type_exists( 'lp_course' );
	}

	private static function table( $name ) {
		global $wpdb;
		return $wpdb->prefix . 'learnpress_' . $name;
	}

	/** Post fields and meta of a lesson, quiz or question, ready to send. */
	private static function item_data( $id ) {
		$post = get_post( $id );
		if ( ! $post || ! current_user_can( 'read_post', $id ) ) {
			return null;
		}
		$meta = array();
		foreach ( (array) get_post_meta( $id ) as $key => $values ) {
			if ( in_array( $key, self::SKIP_META, true ) || 0 === strpos( $key, '_rsl_ie_' ) ) {
				continue;
			}
			$meta[ $key ] = array_map( 'maybe_unserialize', (array) $values );
		}
		return array(
			'id'           => (int) $post->ID,
			'post_type'    => $post->post_type,
			'post_title'   => $post->post_title,
			'post_content' => $post->post_content,
			'post_excerpt' => $post->post_excerpt,
			'post_status'  => $post->post_status,
			'post_name'    => $post->post_name,
			'menu_order'   => (int) $post->menu_order,
			'meta'         => $meta,
		);
	}

	/** Curriculum of a course: sections with their items, quizzes with their questions and answers. */
	public static function curriculum( $course_id ) {
		global $wpdb;
		$out      = array();
		$count    = 0;
		$sections = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table( 'sections' ) . ' WHERE section_course_id = %d ORDER BY section_order, section_id', $course_id ), ARRAY_A ); // phpcs:ignore WordPress.DB
		foreach ( (array) $sections as $section ) {
			$items = array();
			$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table( 'section_items' ) . ' WHERE section_id = %d ORDER BY item_order, section_item_id', $section['section_id'] ), ARRAY_A ); // phpcs:ignore WordPress.DB
			foreach ( (array) $rows as $row ) {
				if ( ++$count > self::MAX_ITEMS ) {
					break 2;
				}
				$item = self::item_data( (int) $row['item_id'] );
				if ( ! $item ) {
					continue;
				}
				$item['item_type'] = (string) $row['item_type'];
				if ( 'lp_quiz' === $item['post_type'] ) {
					$item['questions'] = array();
					$questions         = $wpdb->get_results( $wpdb->prepare( 'SELECT question_id FROM ' . self::table( 'quiz_questions' ) . ' WHERE quiz_id = %d ORDER BY question_order, quiz_question_id', $item['id'] ), ARRAY_A ); // phpcs:ignore WordPress.DB
					foreach ( (array) $questions as $q ) {
						$question = self::item_data( (int) $q['question_id'] );
						if ( ! $question ) {
							continue;
						}
						$question['answers'] = array();
						$answers             = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table( 'question_answers' ) . ' WHERE question_id = %d ORDER BY `order`, question_answer_id', $question['id'] ), ARRAY_A ); // phpcs:ignore WordPress.DB
						foreach ( (array) $answers as $answer ) {
							$answer_meta = $wpdb->get_results( $wpdb->prepare( 'SELECT meta_key, meta_value FROM ' . self::table( 'question_answermeta' ) . ' WHERE learnpress_question_answer_id = %d', $answer['question_answer_id'] ), ARRAY_A ); // phpcs:ignore WordPress.DB
							$question['answers'][] = array(
								'title'   => (string) $answer['title'],
								'value'   => (string) $answer['value'],
								'order'   => (int) $answer['order'],
								'is_true' => (string) $answer['is_true'],
								'meta'    => (array) $answer_meta,
							);
						}
						$item['questions'][] = $question;
					}
				}
				$items[] = $item;
			}
			$out[] = array(
				'name'        => (string) $section['section_name'],
				'description' => (string) $section['section_description'],
				'order'       => (int) $section['section_order'],
				'items'       => $items,
			);
		}
		return $out;
	}

	/**
	 * Sender: add the curriculum to a course's payload.
	 *
	 * @param array    $post_data Post payload.
	 * @param \WP_Post $post      Post.
	 * @return array
	 */
	public static function payload( $post_data, $post ) {
		if ( ! self::active() || ! $post instanceof \WP_Post || 'lp_course' !== $post->post_type ) {
			return $post_data;
		}
		$post_data[ self::PAYLOAD_KEY ] = array(
			'site'     => untrailingslashit( home_url() ),
			'sections' => self::curriculum( (int) $post->ID ),
		);
		return $post_data;
	}

	/**
	 * Receiver: rebuild the course's curriculum from the received one.
	 *
	 * @param int   $post_id   Local course.
	 * @param array $post_data Received course.
	 */
	public static function received( $post_id, $post_data ) {
		$curriculum = is_array( $post_data ) ? ( $post_data[ self::PAYLOAD_KEY ] ?? null ) : null;
		if ( ! is_array( $curriculum ) || ! isset( $curriculum['sections'] ) || ! self::active() || 'lp_course' !== get_post_type( $post_id ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		self::import( (int) $post_id, (array) $curriculum['sections'], untrailingslashit( esc_url_raw( (string) ( $curriculum['site'] ?? '' ) ) ) );
	}

	/**
	 * Replace a course's sections with the received ones.
	 *
	 * @param int    $course_id Local course.
	 * @param array  $sections  Received sections.
	 * @param string $site      Source site.
	 * @return array Counts: sections, items, questions.
	 */
	public static function import( $course_id, array $sections, $site ) {
		global $wpdb;
		$counts = array(
			'sections'  => 0,
			'items'     => 0,
			'questions' => 0,
		);
		$old = $wpdb->get_col( $wpdb->prepare( 'SELECT section_id FROM ' . self::table( 'sections' ) . ' WHERE section_course_id = %d', $course_id ) ); // phpcs:ignore WordPress.DB
		foreach ( $old as $section_id ) {
			$wpdb->delete( self::table( 'section_items' ), array( 'section_id' => (int) $section_id ) ); // phpcs:ignore WordPress.DB
		}
		$wpdb->delete( self::table( 'sections' ), array( 'section_course_id' => (int) $course_id ) ); // phpcs:ignore WordPress.DB
		$total = 0;
		foreach ( $sections as $s => $section ) {
			if ( ! is_array( $section ) ) {
				continue;
			}
			$wpdb->insert( // phpcs:ignore WordPress.DB
				self::table( 'sections' ),
				array(
					'section_name'        => sanitize_text_field( (string) ( $section['name'] ?? '' ) ),
					'section_course_id'   => (int) $course_id,
					'section_order'       => (int) ( $section['order'] ?? ( $s + 1 ) ),
					'section_description' => wp_kses_post( (string) ( $section['description'] ?? '' ) ),
				)
			);
			$section_id = (int) $wpdb->insert_id;
			if ( ! $section_id ) {
				continue;
			}
			++$counts['sections'];
			foreach ( array_values( (array) ( $section['items'] ?? array() ) ) as $i => $item ) {
				if ( ++$total > self::MAX_ITEMS || ! is_array( $item ) || ! in_array( $item['post_type'] ?? '', array( 'lp_lesson', 'lp_quiz' ), true ) ) {
					continue;
				}
				$local = self::upsert( $item, $site );
				if ( ! $local ) {
					continue;
				}
				$wpdb->insert( // phpcs:ignore WordPress.DB
					self::table( 'section_items' ),
					array(
						'section_id' => $section_id,
						'item_id'    => $local,
						'item_order' => $i + 1,
						'item_type'  => $item['post_type'],
					)
				);
				++$counts['items'];
				if ( 'lp_quiz' === $item['post_type'] ) {
					$counts['questions'] += self::quiz_questions( $local, (array) ( $item['questions'] ?? array() ), $site );
				}
			}
		}
		self::refresh( $course_id );
		return $counts;
	}

	/** Questions and answers of a local quiz from the received ones. */
	private static function quiz_questions( $quiz_id, array $questions, $site ) {
		global $wpdb;
		$wpdb->delete( self::table( 'quiz_questions' ), array( 'quiz_id' => (int) $quiz_id ) ); // phpcs:ignore WordPress.DB
		$count = 0;
		foreach ( array_values( $questions ) as $q => $question ) {
			if ( ! is_array( $question ) || 'lp_question' !== ( $question['post_type'] ?? '' ) ) {
				continue;
			}
			$local = self::upsert( $question, $site );
			if ( ! $local ) {
				continue;
			}
			$answer_ids = $wpdb->get_col( $wpdb->prepare( 'SELECT question_answer_id FROM ' . self::table( 'question_answers' ) . ' WHERE question_id = %d', $local ) ); // phpcs:ignore WordPress.DB
			foreach ( $answer_ids as $answer_id ) {
				$wpdb->delete( self::table( 'question_answermeta' ), array( 'learnpress_question_answer_id' => (int) $answer_id ) ); // phpcs:ignore WordPress.DB
			}
			$wpdb->delete( self::table( 'question_answers' ), array( 'question_id' => $local ) ); // phpcs:ignore WordPress.DB
			foreach ( (array) ( $question['answers'] ?? array() ) as $a => $answer ) {
				if ( ! is_array( $answer ) ) {
					continue;
				}
				$wpdb->insert( // phpcs:ignore WordPress.DB
					self::table( 'question_answers' ),
					array(
						'question_id' => $local,
						'title'       => wp_kses_post( (string) ( $answer['title'] ?? '' ) ),
						'value'       => substr( sanitize_text_field( (string) ( $answer['value'] ?? '' ) ), 0, 32 ),
						'order'       => (int) ( $answer['order'] ?? ( $a + 1 ) ),
						'is_true'     => 'yes' === ( $answer['is_true'] ?? '' ) ? 'yes' : '',
					)
				);
				$answer_id = (int) $wpdb->insert_id;
				foreach ( (array) ( $answer['meta'] ?? array() ) as $meta ) {
					if ( $answer_id && is_array( $meta ) && isset( $meta['meta_key'] ) ) {
						$wpdb->insert( self::table( 'question_answermeta' ), array( 'learnpress_question_answer_id' => $answer_id, 'meta_key' => (string) $meta['meta_key'], 'meta_value' => (string) ( $meta['meta_value'] ?? '' ) ) ); // phpcs:ignore WordPress.DB
					}
				}
			}
			$wpdb->insert( self::table( 'quiz_questions' ), array( 'quiz_id' => (int) $quiz_id, 'question_id' => $local, 'question_order' => $q + 1 ) ); // phpcs:ignore WordPress.DB
			++$count;
		}
		return $count;
	}

	/** Create or update the local copy of a received lesson, quiz or question. */
	private static function upsert( array $item, $site ) {
		$source = (int) ( $item['id'] ?? 0 );
		$type   = (string) $item['post_type'];
		$local  = self::find( $source, $type, $site );
		$status = in_array( $item['post_status'] ?? '', array( 'publish', 'draft', 'private', 'pending', 'future' ), true ) ? $item['post_status'] : 'publish';
		$data   = array(
			'post_type'    => $type,
			'post_title'   => (string) ( $item['post_title'] ?? '' ),
			'post_content' => (string) ( $item['post_content'] ?? '' ),
			'post_excerpt' => (string) ( $item['post_excerpt'] ?? '' ),
			'post_status'  => $status,
			'post_name'    => sanitize_title( (string) ( $item['post_name'] ?? '' ) ),
			'menu_order'   => (int) ( $item['menu_order'] ?? 0 ),
		);
		if ( $local ) {
			if ( ! current_user_can( 'edit_post', $local ) ) {
				return $local;
			}
			$data['ID'] = $local;
			$saved      = wp_update_post( wp_slash( $data ), true );
		} else {
			$saved = wp_insert_post( wp_slash( $data ), true );
		}
		if ( is_wp_error( $saved ) || ! $saved ) {
			return 0;
		}
		$local = (int) $saved;
		foreach ( (array) ( $item['meta'] ?? array() ) as $key => $values ) {
			$key = (string) $key;
			if ( '' === $key || in_array( $key, self::SKIP_META, true ) || 0 === strpos( $key, '_rsl_ie_' ) || is_protected_meta( $key, 'post' ) && 0 !== strpos( $key, '_lp_' ) ) {
				continue;
			}
			delete_post_meta( $local, $key );
			foreach ( (array) $values as $value ) {
				add_post_meta( $local, $key, wp_slash( $value ) );
			}
		}
		if ( $source && '' !== $site ) {
			update_post_meta( $local, self::SOURCE_META, $site . '|' . $source );
		}
		return $local;
	}

	/** Local copy of a source item: synced earlier from that site, or the same post on a loopback. */
	private static function find( $source, $type, $site ) {
		if ( ! $source ) {
			return 0;
		}
		$ids = get_posts(
			array(
				'post_type'      => $type,
				'post_status'    => 'any',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'meta_key'       => self::SOURCE_META, // phpcs:ignore WordPress.DB.SlowDBQuery -- Bounded identity lookup.
				'meta_value'     => $site . '|' . $source, // phpcs:ignore WordPress.DB.SlowDBQuery
			)
		);
		if ( $ids ) {
			return (int) $ids[0];
		}
		if ( untrailingslashit( home_url() ) === $site && get_post_type( $source ) === $type ) {
			return $source;
		}
		return 0;
	}

	/** Let LearnPress rebuild the cached curriculum of the course. */
	private static function refresh( $course_id ) {
		if ( ! class_exists( '\LearnPress\Models\CourseModel' ) ) {
			return;
		}
		try {
			$course = \LearnPress\Models\CourseModel::find( (int) $course_id, true );
			if ( $course ) {
				$course->sections_items = null;
				$course->total_items    = null;
				$course->save( true );
			}
		} catch ( \Throwable $e ) {
			// The rows are written; LearnPress rebuilds the cache on the next course save.
			unset( $e );
		}
	}
}
