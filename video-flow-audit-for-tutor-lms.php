<?php
/**
 * Plugin Name:       Video Flow Audit for Tutor LMS
 * Plugin URI:        https://wpvideoflow.com/video-flow-audit-for-tutor-lms/
 * Description:       Audit Tutor LMS course videos and images and identify configuration and usage issues.
 * Version:           1.1.1
 * Requires at least: 6.5
 * Requires PHP:      8.0
 * Author:            Bekk Digital Studio
 * Author URI:        https://wpvideoflow.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       video-flow-audit-for-tutor-lms
 * Requires Plugins:  tutor
 */

defined( 'ABSPATH' ) || exit;

define( 'VFAUDIT_VERSION', '1.1.1' );
define( 'VFAUDIT_PLUGIN_FILE', __FILE__ );
define( 'VFAUDIT_MENU_SLUG', 'tutor-video-flow-audit' );

require_once plugin_dir_path( __FILE__ ) . 'includes/compat.php';

// The commercial "Video Flow for Tutor LMS" already includes this audit view (and a
// full Course Media manager). When it is active, stay completely dormant —
// don't load Core, don't register a menu — and point the user at it once.
if ( vfaudit_companion_plugin_active() ) {
	add_action( 'admin_notices', 'vfaudit_render_dormant_notice' );
	return;
}

require_once plugin_dir_path( __FILE__ ) . 'lib/video-flow-core/video-flow-core.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/adapters/tutor.php';

if ( is_admin() ) {
	require_once plugin_dir_path( __FILE__ ) . 'includes/admin-audit-page.php';
}

/**
 * Register the "Course Media Audit" screen under the Tutor LMS menu.
 */
add_action(
	'admin_menu',
	function () {
		$hook = add_submenu_page(
			'tutor',
			__( 'Video Flow Audit for Tutor LMS', 'video-flow-audit-for-tutor-lms' ),
			__( 'Course Media Audit', 'video-flow-audit-for-tutor-lms' ),
			'manage_options',
			VFAUDIT_MENU_SLUG,
			'vfaudit_render_page'
		);
		if ( $hook ) {
			$GLOBALS['vfaudit_page_hook'] = $hook;
		}
	},
	99
);

/*
|--------------------------------------------------------------------------
| Scan cache invalidation
|--------------------------------------------------------------------------
*
* Core caches each course's video and image list for 5 minutes. A change to
* a lesson / topic must refresh its course — including the course it was
* just moved away from, and the course of a lesson that is being deleted
* permanently (the post and its meta are gone by the time `deleted_post`
* fires). The course is remembered beforehand for both.
*/

// Course a lesson / topic belonged to just before it was saved or deleted
// (post ID => course ID).
$GLOBALS['vfaudit_course_before_save'] = array();

/**
 * Remember a lesson's / topic's course before it is saved or deleted.
 *
 * @param int $post_id Post about to be updated / deleted.
 */
function vfaudit_remember_course( $post_id ): void {
	if ( ! function_exists( 'vfaudit_core_adapter_resolve_course_id' ) ) {
		return;
	}
	if ( in_array( get_post_type( (int) $post_id ), array( 'lesson', 'topics' ), true ) ) {
		$GLOBALS['vfaudit_course_before_save'][ (int) $post_id ] = vfaudit_core_adapter_resolve_course_id( (int) $post_id );
	}
}
add_action( 'pre_post_update', 'vfaudit_remember_course' );
add_action( 'before_delete_post', 'vfaudit_remember_course' );

/**
 * Bust Core's video + image caches for the course a saved / deleted course,
 * lesson or topic belongs to (and belonged to), plus the course-list
 * roll-up, so the audit view never shows a stale list.
 *
 * @param int $post_id Saved / deleted post ID.
 */
function vfaudit_bust_scan_caches( $post_id ): void {
	$post_id = (int) $post_id;
	if ( ! function_exists( 'vfaudit_core_invalidate_course_counts_cache' ) ) {
		return;
	}

	$type       = get_post_type( $post_id );
	$remembered = $GLOBALS['vfaudit_course_before_save'][ $post_id ] ?? null;
	unset( $GLOBALS['vfaudit_course_before_save'][ $post_id ] );

	if ( 'courses' === $type ) {
		$courses = array( $post_id );
	} elseif ( in_array( $type, array( 'lesson', 'topics' ), true ) ) {
		$courses = array( vfaudit_core_adapter_resolve_course_id( $post_id ), (int) $remembered );
	} elseif ( null !== $remembered ) {
		// A lesson / topic that was just deleted: the post and its meta are gone.
		$courses = array( (int) $remembered );
	} else {
		return;
	}

	foreach ( array_unique( array_filter( $courses ) ) as $course_id ) {
		delete_transient( 'vfaudit_course_videos_' . $course_id );
		delete_transient( vfaudit_core_course_images_cache_key( $course_id ) );
	}
	vfaudit_core_invalidate_course_counts_cache();
}
add_action( 'save_post', 'vfaudit_bust_scan_caches' );
add_action( 'deleted_post', 'vfaudit_bust_scan_caches' );
add_action( 'trashed_post', 'vfaudit_bust_scan_caches' );
add_action( 'untrashed_post', 'vfaudit_bust_scan_caches' );

/**
 * Invalidate every cached course image list when a Media Library item
 * changes (alt text, delete) — one image may be used in many courses. Bumps
 * the version that Core puts in every image cache key, which also works with
 * a persistent object cache (where transients never reach wp_options); the
 * old entries simply expire. A microsecond timestamp instead of old + 1, so
 * two concurrent bumps can never write the same version.
 */
function vfaudit_bust_image_caches(): void {
	update_option( 'vfaudit_course_images_cache_ver', (int) ( microtime( true ) * 1000000 ), false );
}
add_action( 'edit_attachment', 'vfaudit_bust_image_caches' );
add_action( 'delete_attachment', 'vfaudit_bust_image_caches' );
