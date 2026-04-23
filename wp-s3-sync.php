<?php
/**
 * Plugin Name: WP S3 Sync
 * Plugin URI: https://www.asbid.cn
 * Description: S3 兼容对象存储集成，支持 AWS S3、MinIO、Cloudflare R2 等。自动同步上传、可选删除同步、URL 重写及批量迁移。
 * Version: 1.0.0
 * Author: jkjoy
 * Text Domain: wp-s3-sync
 * Domain Path: /languages
 * Requires at least: 5.0
 * Requires PHP: 7.2
 * License: GPL v2 or later
 */

defined( 'ABSPATH' ) || exit;

define( 'WP_S3_SYNC_VERSION', '1.0.0' );
define( 'WP_S3_SYNC_FILE', __FILE__ );
define( 'WP_S3_SYNC_PATH', plugin_dir_path( __FILE__ ) );
define( 'WP_S3_SYNC_INCLUDES', WP_S3_SYNC_PATH . 'includes/' );
define( 'WP_S3_SYNC_URL', plugin_dir_url( __FILE__ ) );

if ( ! class_exists( 'WP_S3_Sync' ) ) {
	include WP_S3_SYNC_INCLUDES . 'class-wp-s3-sync.php';
}

register_activation_hook( __FILE__, array( 'WP_S3_Sync', 'activate' ) );

WP_S3_Sync::instance();
