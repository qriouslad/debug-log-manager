<?php
/**
 * R12 + R13: admin surfaces per role, without creating accounts.
 *
 * For an existing administrator, editor and subscriber (whichever exist) this
 * records whether each sees: the Tools submenu entry, the "View Debug Log"
 * action link, the admin bar icon and the dashboard widget (with its entries).
 */

require_once ABSPATH . 'wp-admin/includes/plugin.php';
require_once ABSPATH . 'wp-admin/includes/template.php';
require_once ABSPATH . 'wp-admin/includes/dashboard.php';
require_once ABSPATH . 'wp-admin/includes/class-wp-screen.php';
require_once ABSPATH . 'wp-admin/includes/screen.php';
require_once ABSPATH . 'wp-includes/class-wp-admin-bar.php';

$dlm      = \Debug_Log_Manager::get_instance();
$orig_uid = get_current_user_id();
$roles    = array();

foreach ( array( 'administrator', 'editor', 'subscriber' ) as $role ) {
	$uid = dlmr_user_by_role( $role );
	if ( ! $uid ) {
		$roles[ $role ] = 'no user with this role';
		continue;
	}
	wp_set_current_user( $uid );
	$row = array();

	// Tools submenu.
	global $submenu, $_wp_submenu_nopriv, $_registered_pages;
	$saved_submenu      = isset( $submenu ) ? $submenu : array();
	$submenu            = array( 'tools.php' => array() );
	$_wp_submenu_nopriv = array();
	$dlm->register_admin_menu();
	$row['menu'] = ! empty( array_filter( $submenu['tools.php'], function ( $item ) {
		return 'debug-log-manager' === $item[2];
	} ) );
	$submenu = $saved_submenu;

	// Plugins screen action link.
	$links            = $dlm->action_links( array( 'deactivate' => '<a href="#">Deactivate</a>' ) );
	$row['action_link'] = (bool) preg_grep( '/View Debug Log/', $links );
	if ( $row['action_link'] ) {
		$first = reset( $links );
		$row['action_link_target'] = preg_match( '/href="([^"]+)"/', $first, $m ) ? preg_replace( '#^.*?/wp-admin/#', '', html_entity_decode( $m[1] ) ) : '';
	}

	// Admin bar icon (only registered while logging is enabled).
	$bar = new WP_Admin_Bar();
	$bar->initialize();
	// The plugin registers the callback at load time only while logging is
	// enabled, so call it only if this request registered it.
	$row['admin_bar_hooked'] = false !== has_action( 'admin_bar_menu', array( $dlm, 'admin_bar_icon' ) );
	if ( $row['admin_bar_hooked'] ) {
		$dlm->admin_bar_icon( $bar );
	}
	$node              = $bar->get_node( 'debug-log-manager' );
	$row['admin_bar']  = (bool) $node;
	if ( $node ) {
		$row['admin_bar_href'] = preg_replace( '#^.*?/wp-admin/#', '', $node->href );
	}

	// Dashboard widget.
	global $wp_meta_boxes;
	$wp_meta_boxes = array();
	try {
		set_current_screen( 'dashboard' );
		$dlm->add_dashboard_widget();
		$box = isset( $wp_meta_boxes['dashboard']['normal']['core']['debug_log_manager_widget'] ) ? $wp_meta_boxes['dashboard']['normal']['core']['debug_log_manager_widget'] : null;
		$row['widget'] = (bool) $box;
		if ( $box ) {
			ob_start();
			call_user_func( $box['callback'] );
			$html = ob_get_clean();
			$row['widget_entries'] = substr_count( $html, 'class="dlm-dashboard-widget-entry"' );
			$row['widget_links_to_page'] = false !== strpos( $html, 'tools.php?page=debug-log-manager' );
			$row['widget_title'] = wp_strip_all_tags( $box['title'] );
		}
	} catch ( Throwable $e ) {
		$row['widget'] = 'error: ' . $e->getMessage();
	}

	$roles[ $role ] = $row;
}

wp_set_current_user( $orig_uid );

$admin = is_array( $roles['administrator'] ) ? $roles['administrator'] : array();
dlmr_expect( 'Administrator sees the menu', ! empty( $admin['menu'] ) );
dlmr_expect( 'Administrator sees the widget with up to 5 entries', ! empty( $admin['widget'] ) && isset( $admin['widget_entries'] ) && $admin['widget_entries'] <= 5 );
$logging_on = 'enabled' === dlmr_db_option( 'debug_log_manager' )['status'];
dlmr_expect( 'Administrator sees the admin bar icon only while logging is enabled', ! empty( $admin['admin_bar'] ) === $logging_on );
foreach ( array( 'editor', 'subscriber' ) as $role ) {
	if ( is_array( $roles[ $role ] ) ) {
		dlmr_expect( "$role does not see the menu", empty( $roles[ $role ]['menu'] ) );
		dlmr_expect( "$role does not see the widget", empty( $roles[ $role ]['widget'] ) );
		dlmr_expect( "$role does not see the admin bar icon", empty( $roles[ $role ]['admin_bar'] ) );
	}
}

dlmr_set( 'logging_status', dlmr_db_option( 'debug_log_manager' )['status'] );
dlmr_set( 'roles', $roles );

return dlmr_finish( defined( 'DLMR_LABEL' ) ? DLMR_LABEL : '' );
