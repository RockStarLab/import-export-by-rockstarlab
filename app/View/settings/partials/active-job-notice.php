<?php
/**
 * Banner on step 1: the current user has an unfinished import/export job.
 *
 * Expects $rsl_ie_notice_type ('import' or 'export').
 *
 * @package RockStarLab\ImportExport\View
 */

defined( 'ABSPATH' ) || exit;

// Read-only navigation: a resumed job opens its progress step directly.
if ( isset( $_GET['resume_job'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	return;
}

$rsl_ie_active_job = ( new \RockStarLab\ImportExport\Model\Job() )->get_unfinished_for_user( get_current_user_id(), $rsl_ie_notice_type );
if ( ! $rsl_ie_active_job ) {
	return;
}
$rsl_ie_active_statuses = [
	'pending'    => __( 'Pending', 'import-export-by-rockstarlab' ),
	'processing' => __( 'Processing', 'import-export-by-rockstarlab' ),
	'paused'     => __( 'Paused', 'import-export-by-rockstarlab' ),
];
$rsl_ie_active_page = 'export' === $rsl_ie_notice_type ? 'rsl-ie-export' : 'rsl-ie-import';
?>
<div class="notice notice-info inline rsl-ie-active-job-notice">
	<p>
		<?php
		echo esc_html(
			sprintf(
				/* translators: 1: job number, 2: job status (pending, processing or paused) */
				'export' === $rsl_ie_notice_type ? __( 'Export #%1$d is running in the background (%2$s).', 'import-export-by-rockstarlab' ) : __( 'Import #%1$d is running in the background (%2$s).', 'import-export-by-rockstarlab' ),
				(int) $rsl_ie_active_job->id,
				mb_strtolower( $rsl_ie_active_statuses[ $rsl_ie_active_job->status ] ?? $rsl_ie_active_job->status )
			)
		);
		?>
		<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . $rsl_ie_active_page . '&resume_job=' . (int) $rsl_ie_active_job->id ) ); ?>"><?php esc_html_e( 'Open progress', 'import-export-by-rockstarlab' ); ?></a>
		|
		<a href="<?php echo esc_url( admin_url( 'admin.php?page=rsl-ie-jobs-log' ) ); ?>"><?php esc_html_e( 'Jobs Log', 'import-export-by-rockstarlab' ); ?></a>
	</p>
</div>
