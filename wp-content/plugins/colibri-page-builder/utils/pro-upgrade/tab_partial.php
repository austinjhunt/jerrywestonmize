<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$colibri_page_builder_upgrade_url = colibri_upgrade_url();
$colibri_page_builder_upload_url  = admin_url( 'plugin-install.php?tab=upload' );
?>
<style>
	.colibri-page-builder-upgrade-view {
		text-align: left;
		font-size: 15px;
		line-height: 1.6;
		color: #3c434a;
	}

	.colibri-page-builder-upgrade-view .intro strong {
		color: #2271b1;
	}

	.colibri-admin-panel .colibri-page-builder-upgrade-view h2 {
		text-align: left;
		margin: 30px 0 15px;
		font-size: 20px;
		font-weight: 600;
		color: #1d2327;
	}

	.colibri-page-builder-upgrade-view ol {
		margin: 0 0 40px;
		padding: 0;
		list-style: none;
		counter-reset: colibri-upgrade-step;
	}

	.colibri-page-builder-upgrade-view ol li {
		position: relative;
		margin: 0 0 15px;
		padding-left: 36px;
		counter-increment: colibri-upgrade-step;
	}

	.colibri-page-builder-upgrade-view ol li::before {
		content: counter(colibri-upgrade-step);
		position: absolute;
		top: 1px;
		left: 0;
		width: 24px;
		height: 24px;
		border-radius: 50%;
		background: #2271b1;
		color: #fff;
		font-size: 13px;
		line-height: 24px;
		text-align: center;
	}

	.colibri-page-builder-upgrade-view ol li a,
	.colibri-page-builder-upgrade-view ol li strong {
		font-weight: 600;
		color: #1d2327;
	}

	.colibri-page-builder-upgrade-view ol li a {
		color: #2271b1;
	}

	.colibri-page-builder-upgrade-view .button-hero {
		padding: 6px 36px;
	}
</style>

<div class="colibri-admin-panel">
	<div class="colibri-page-builder-upgrade-view">
		<p class="intro">
			<strong><?php esc_html_e( 'Thank you for your interest in Colibri!', 'colibri-page-builder' ); ?></strong>
			<?php esc_html_e( 'Upgrading to Colibri Page Builder PRO gives you access to advanced features and tools to create a truly professional website, effortlessly.', 'colibri-page-builder' ); ?>
		</p>

		<h2><?php esc_html_e( 'How to Upgrade in 3 Simple Steps', 'colibri-page-builder' ); ?></h2>

		<ol>
			<li>
				<a href="<?php echo esc_url( $colibri_page_builder_upgrade_url ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Purchase a Colibri Page Builder PRO License', 'colibri-page-builder' ); ?></a>
				- <?php esc_html_e( 'Select the plan that fits your needs.', 'colibri-page-builder' ); ?>
			</li>
			<li>
				<strong><?php esc_html_e( 'Download the Colibri Page Builder PRO Plugin Installer', 'colibri-page-builder' ); ?></strong>
				- <?php esc_html_e( 'A download link will be provided after purchase.', 'colibri-page-builder' ); ?>
			</li>
			<li>
				<strong><?php esc_html_e( 'Install & Activate', 'colibri-page-builder' ); ?></strong>
				- <?php esc_html_e( 'Upload the ZIP file via WordPress > Plugins >', 'colibri-page-builder' ); ?>
				<a href="<?php echo esc_url( $colibri_page_builder_upload_url ); ?>"><?php esc_html_e( 'Add New', 'colibri-page-builder' ); ?></a>,
				<?php esc_html_e( 'then enter your license key to activate PRO features instantly.', 'colibri-page-builder' ); ?>
			</li>
		</ol>

		<a class="button button-primary button-hero" href="<?php echo esc_url( $colibri_page_builder_upgrade_url ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Upgrade to Colibri Page Builder PRO', 'colibri-page-builder' ); ?></a>
	</div>
</div>
