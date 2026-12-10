<?php

namespace ColibriWP\PageBuilder\Notify;

class NotificationsManager {
	const INITIALIZATION_NOTIFICATIONS_OPTION = 'cp_initialize_notifications';

	/**
	 * Remote notifications were removed ( December 2026 ).
	 * Sites that ran an earlier version still have the twice-daily fetch scheduled and the feed cached:
	 * clear both once, in wp-admin.
	 */
	public static function clearLeftovers() {
		if ( ! is_admin() || get_option( 'colibri_page_builder_remote_notifications_removed' ) ) {
			return;
		}

		wp_clear_scheduled_hook( NotificationsManager::class . '::getRemoteNotifications' );
		delete_transient( apply_filters( 'extendthemes_demo_import_transient_key', get_template() . '_notifications' ) );
		update_option( 'colibri_page_builder_remote_notifications_removed', 1 );
	}
}
