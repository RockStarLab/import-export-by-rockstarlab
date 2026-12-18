<?php
/**
 * Rows of "Recent trigger runs" (page view and AJAX).
 *
 * @package RockStarLab\ImportExport\View
 *
 * @var array $rsl_ie_log_page One page of the log (Base_Controller::log_page()).
 */

defined( 'ABSPATH' ) || exit;

$rsl_ie_reasons = [
	'webhook'      => __( 'Webhook', 'import-export-by-rockstarlab' ),
	'webhook_file' => __( 'Webhook with a file URL', 'import-export-by-rockstarlab' ),
	'event'   => __( 'Event', 'import-export-by-rockstarlab' ),
	'file'    => __( 'File changed', 'import-export-by-rockstarlab' ),
	'manual'  => __( 'Run now', 'import-export-by-rockstarlab' ),
];
?>
<?php foreach ( $rsl_ie_log_page['rows'] as $rsl_ie_e ) : ?>
	<tr>
		<td><?php echo esc_html( get_date_from_gmt( $rsl_ie_e['time'], 'Y-m-d H:i:s' ) ); ?></td>
		<td><?php echo esc_html( $rsl_ie_e['name'] ); ?></td>
		<td><?php echo esc_html( $rsl_ie_reasons[ $rsl_ie_e['reason'] ] ?? $rsl_ie_e['reason'] ); ?></td>
		<td>
			<?php if ( $rsl_ie_e['ok'] ) : ?>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=rsl-ie-jobs-log&job_id=' . (int) $rsl_ie_e['job_id'] ) ); ?>">
				<?php
				/* translators: %d: job ID. */
				echo esc_html( sprintf( __( 'Started job #%d', 'import-export-by-rockstarlab' ), $rsl_ie_e['job_id'] ) );
				?>
				</a>
			<?php else : ?>
				<?php
				$rsl_ie_skip_labels = array(
					'rsl_ie_trigger_too_soon'         => __( 'Skipped: less than a minute after the previous run', 'import-export-by-rockstarlab' ),
					'rsl_ie_trigger_overlap'          => __( 'Skipped: the previous job is still running', 'import-export-by-rockstarlab' ),
					'rsl_ie_trigger_paused'           => __( 'Skipped: the trigger is paused', 'import-export-by-rockstarlab' ),
					'rsl_ie_trigger_busy'             => __( 'Skipped: the trigger was busy', 'import-export-by-rockstarlab' ),
					'rsl_ie_trigger_source'           => __( 'The source job could not be started', 'import-export-by-rockstarlab' ),
					'rsl_ie_trigger_file_unreachable' => __( 'The file could not be downloaded', 'import-export-by-rockstarlab' ),
					'rsl_ie_trigger_file_http'        => __( 'The file could not be downloaded', 'import-export-by-rockstarlab' ),
				);
				?>
				<span class="rsl-ie-trigger-skip"><?php echo esc_html( $rsl_ie_skip_labels[ $rsl_ie_e['detail'] ] ?? \RockStarLab\ImportExport\Service\Trigger_Service::result_label( (string) $rsl_ie_e['detail'] ) ); ?></span>
			<?php endif; ?>
		</td>
	</tr>
<?php endforeach; ?>
