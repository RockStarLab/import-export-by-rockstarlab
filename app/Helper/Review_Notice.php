<?php
/**
 * Review Notice Helper
 *
 * Asks for an honest review on WordPress.org, only on plugin pages: after the first
 * import, export or sync that finished without errors, or a week after installation.
 * "Later" hides it for two weeks and until the next successful job.
 *
 * @package RockStarLab\ImportExport\Helper
 */

namespace RockStarLab\ImportExport\Helper;

defined( 'ABSPATH' ) or exit;

class Review_Notice {

	/**
	 * Option key — stores whether the notice was dismissed.
	 */
	const OPTION_DISMISSED = 'rsl_ie_review_dismissed';

	/**
	 * Option key — stores the Unix timestamp of first activation.
	 */
	const OPTION_INSTALL_DATE = 'rsl_ie_install_date';

	/**
	 * Option key: "Later" was pressed. Array with `until` (timestamp) and `job` (last job ID then).
	 */
	const OPTION_SNOOZED = 'rsl_ie_review_snoozed';

	/**
	 * How long "Later" hides the notice.
	 */
	const SNOOZE_SECONDS = 2 * WEEK_IN_SECONDS;

	/**
	 * WordPress.org support forum of this plugin.
	 */
	const SUPPORT_URL = 'https://wordpress.org/support/plugin/import-export-by-rockstarlab/#new-topic-0';

	/**
	 * WordPress.org review URL for this plugin.
	 */
	const REVIEW_URL = 'https://wordpress.org/support/plugin/import-export-by-rockstarlab/reviews/#new-post';

	/**
	 * All admin page slugs that belong to this plugin.
	 *
	 * @var string[]
	 */
	private static array $plugin_pages = [
		'import-export-by-rockstarlab',
		'rsl-ie-import',
		'rsl-ie-export',
		'rsl-ie-content-sync',
		'rsl-ie-jobs-log',
		'rsl-ie-media-sync',
		'rsl-ie-ai-url-importer',
		'rsl-ie-plugin-options',
		'rsl-ie-site-migration',
		'rsl-ie-content-updater',
		'rsl-ie-table-editor',
		'rsl-ie-schedules',
		'rsl-ie-tools',
	];

	/**
	 * Register all hooks.
	 */
	public static function init(): void {
		add_action( 'admin_notices', [ __CLASS__, 'maybe_show_notice' ] );
		add_action( 'wp_ajax_rsl_ie_dismiss_review_notice', [ __CLASS__, 'handle_dismiss' ] );
		add_action( 'wp_ajax_rsl_ie_review_notice_after_job', [ __CLASS__, 'handle_after_job' ] );
	}

	/**
	 * Save the install timestamp on first activation (call from activation hook).
	 * Uses add_option so it only writes once and never overwrites an existing value.
	 */
	public static function set_install_date(): void {
		if ( ! get_option( self::OPTION_INSTALL_DATE ) ) {
			add_option( self::OPTION_INSTALL_DATE, time(), '', false );
		}
	}

	// ── Private helpers ───────────────────────────────────────────────────────

	/**
	 * Check whether the current admin screen belongs to this plugin.
	 */
	private static function is_plugin_page(): bool {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$page   = $screen && ! empty( $screen->id ) ? (string) $screen->id : '';

		foreach ( self::$plugin_pages as $plugin_page ) {
			if ( false !== strpos( $page, $plugin_page ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether the notice may be shown to the current user at all.
	 */
	private static function is_allowed(): bool {
		return current_user_can( 'manage_options' ) && ! get_option( self::OPTION_DISMISSED );
	}

	/**
	 * The current user's latest finished import, export or sync, when it is newer than $after_id.
	 *
	 * @param int $after_id Only look at jobs newer than this one.
	 * @return string 'success' (something done, no errors), 'other' (errors, cancelled, nothing done), '' for no job.
	 */
	private static function last_job_outcome( int $after_id = 0 ): string {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin table, one indexed lookup on plugin screens only.
		$job = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT status, success_items, failed_items, error_items FROM %i WHERE user_id = %d AND id > %d AND status IN ('completed','failed','cancelled') AND type IN ('import','export','content_sync_push','content_sync_pull') ORDER BY id DESC LIMIT 1",
				$wpdb->prefix . 'rsl_ie_jobs',
				get_current_user_id(),
				$after_id
			)
		);
		if ( ! $job ) {
			return '';
		}

		return 'completed' === $job->status && $job->success_items > 0 && ! (int) $job->failed_items && ! (int) $job->error_items ? 'success' : 'other';
	}

	/**
	 * Why the notice should be shown now.
	 *
	 * @return string 'success' after a job without errors, 'week' a week after installation when there are no jobs, '' to stay hidden.
	 */
	private static function reason(): string {
		$snoozed = get_option( self::OPTION_SNOOZED );

		if ( is_array( $snoozed ) ) {
			if ( time() < (int) ( $snoozed['until'] ?? 0 ) ) {
				return '';
			}
			return 'success' === self::last_job_outcome( (int) ( $snoozed['job'] ?? 0 ) ) ? 'success' : '';
		}

		$outcome = self::last_job_outcome();
		if ( '' !== $outcome ) {
			return 'success' === $outcome ? 'success' : '';
		}

		$install_date = (int) get_option( self::OPTION_INSTALL_DATE, 0 );

		return $install_date && ( time() - $install_date ) >= WEEK_IN_SECONDS ? 'week' : '';
	}

	// ── Public callbacks ──────────────────────────────────────────────────────

	/**
	 * Conditionally render the notice.
	 */
	public static function maybe_show_notice(): void {
		if ( ! self::is_allowed() || ! self::is_plugin_page() ) {
			return;
		}

		$reason = self::reason();
		if ( '' !== $reason ) {
			self::render( $reason );
		}
	}

	/**
	 * AJAX handler: an import or export just finished on this screen. Returns the notice
	 * HTML when that job finished without errors, else an empty string.
	 */
	public static function handle_after_job(): void {
		check_ajax_referer( 'rsl_ie_dismiss_review', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => 'Unauthorized' ], 403 );
			return;
		}

		$html = '';
		if ( self::is_allowed() && 'success' === self::reason() ) {
			ob_start();
			self::render( 'success' );
			$html = ob_get_clean();
		}
		wp_send_json_success( [ 'html' => $html ] );
	}

	/**
	 * AJAX handler — hides the notice for good, or until later, and sends JSON success.
	 */
	public static function handle_dismiss(): void {
		check_ajax_referer( 'rsl_ie_dismiss_review', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => 'Unauthorized' ], 403 );
			return;
		}

		if ( isset( $_POST['mode'] ) && 'later' === sanitize_key( wp_unslash( $_POST['mode'] ) ) ) {
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin table, one primary key lookup on click.
			$last_job = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(id) FROM %i', $wpdb->prefix . 'rsl_ie_jobs' ) );
			update_option(
				self::OPTION_SNOOZED,
				[
					'until' => time() + self::SNOOZE_SECONDS,
					'job'   => $last_job,
				],
				false
			);
			wp_send_json_success();
			return;
		}

		$result = ( new \RockStarLab\ImportExport\Service\Settings_Service() )->execute( 'preferences-update', [ 'review_notice_dismissed' => true ] );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( [ 'message' => $result->get_error_message() ], 400 );
			return;
		}
		wp_send_json_success();
	}

	// ── Rendering ─────────────────────────────────────────────────────────────

	/**
	 * Output the notice HTML.
	 *
	 * @param string $reason 'success' or 'week'.
	 */
	public static function render( string $reason = 'week' ): void {
		$nonce = wp_create_nonce( 'rsl_ie_dismiss_review' );
		$title = 'success' === $reason
			? __( 'Your last job finished without errors', 'import-export-by-rockstarlab' )
			: __( 'How is the plugin working for you?', 'import-export-by-rockstarlab' );
		?>
		<div class="rsl-ie-review-notice" id="rsl-ie-review-notice" data-nonce="<?php echo esc_attr( $nonce ); ?>">

			<div class="rsl-ie-review-notice__body">
				<h3 class="rsl-ie-review-notice__title"><?php echo esc_html( $title ); ?></h3>
				<p class="rsl-ie-review-notice__text">
					<?php esc_html_e( 'If the plugin saved you time, an honest review on WordPress.org helps other people decide. You need a free WordPress.org account for that.', 'import-export-by-rockstarlab' ); ?>
				</p>
				<div class="rsl-ie-review-notice__actions">
					<a href="<?php echo esc_url( self::REVIEW_URL ); ?>"
						target="_blank"
						rel="noopener noreferrer"
						class="rsl-ie-review-notice__btn rsl-ie-review-notice__btn--primary rsl-ie-review-dismiss">
						<?php esc_html_e( 'Write a review', 'import-export-by-rockstarlab' ); ?>
					</a>
					<button type="button"
							class="rsl-ie-review-notice__btn rsl-ie-review-notice__btn--secondary rsl-ie-review-dismiss"
							data-mode="later">
						<?php esc_html_e( 'Later', 'import-export-by-rockstarlab' ); ?>
					</button>
					<button type="button"
							class="rsl-ie-review-notice__btn rsl-ie-review-notice__btn--secondary rsl-ie-review-dismiss">
						<?php esc_html_e( "Don't show again", 'import-export-by-rockstarlab' ); ?>
					</button>
				</div>
				<p class="rsl-ie-review-notice__text">
					<?php esc_html_e( 'Something went wrong?', 'import-export-by-rockstarlab' ); ?>
					<a href="<?php echo esc_url( self::SUPPORT_URL ); ?>" target="_blank" rel="noopener noreferrer">
						<?php esc_html_e( 'Ask on the support forum', 'import-export-by-rockstarlab' ); ?>
					</a>
				</p>
			</div>

			<button type="button"
					class="rsl-ie-review-notice__close rsl-ie-review-dismiss"
					data-mode="later"
					aria-label="<?php esc_attr_e( 'Hide for two weeks', 'import-export-by-rockstarlab' ); ?>">
				<span class="dashicons dashicons-no-alt" aria-hidden="true"></span>
			</button>

		</div>
		<?php
	}
}
