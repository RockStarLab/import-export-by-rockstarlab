<?php
/**
 * Pager under a log table. src/js/modules/log-pager.js loads the other pages.
 *
 * @package RockStarLab\ImportExport\View
 *
 * @var array $rsl_ie_log_page One page of the log (Base_Controller::log_page()).
 */

defined( 'ABSPATH' ) || exit;

if ( $rsl_ie_log_page['pages'] < 2 ) {
	return;
}
?>
<div class="rsl-ie-log-pager" data-page="<?php echo esc_attr( $rsl_ie_log_page['page'] ); ?>">
	<span class="rsl-ie-log-pager-range"><?php echo esc_html( $rsl_ie_log_page['from'] . '–' . $rsl_ie_log_page['to'] . ' / ' . $rsl_ie_log_page['total'] ); ?></span>
	<span class="rsl-ie-log-pager-links">
		<button type="button" class="button" data-go="<?php echo esc_attr( $rsl_ie_log_page['page'] - 1 ); ?>" aria-label="<?php esc_attr_e( 'Previous', 'import-export-by-rockstarlab' ); ?>" <?php disabled( $rsl_ie_log_page['page'] <= 1 ); ?>>&lsaquo;</button>
		<span><?php echo esc_html( $rsl_ie_log_page['page'] . ' / ' . $rsl_ie_log_page['pages'] ); ?></span>
		<button type="button" class="button" data-go="<?php echo esc_attr( $rsl_ie_log_page['page'] + 1 ); ?>" aria-label="<?php esc_attr_e( 'Next', 'import-export-by-rockstarlab' ); ?>" <?php disabled( $rsl_ie_log_page['page'] >= $rsl_ie_log_page['pages'] ); ?>>&rsaquo;</button>
	</span>
</div>
