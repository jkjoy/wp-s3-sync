<?php
defined( 'ABSPATH' ) || exit;

class WP_S3_Sync {

	private static $instance = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		$this->includes();
		add_action( 'plugins_loaded', array( $this, 'load_textdomain' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( WP_S3_SYNC_FILE ), array( $this, 'action_links' ) );

		new WP_S3_Sync_Uploader();
		new WP_S3_Sync_URL_Rewriter();

		if ( is_admin() ) {
			new WP_S3_Sync_Settings();
			new WP_S3_Sync_Bulk_Handler();
			add_action( 'admin_enqueue_scripts', array( $this, 'maybe_enqueue_direct_upload' ) );
		}
	}

	private function includes() {
		include WP_S3_SYNC_INCLUDES . 'class-wp-s3-sync-s3-client.php';
		include WP_S3_SYNC_INCLUDES . 'class-wp-s3-sync-settings.php';
		include WP_S3_SYNC_INCLUDES . 'class-wp-s3-sync-uploader.php';
		include WP_S3_SYNC_INCLUDES . 'class-wp-s3-sync-url-rewriter.php';
		include WP_S3_SYNC_INCLUDES . 'class-wp-s3-sync-bulk-handler.php';
	}

	public function load_textdomain() {
		load_plugin_textdomain( 'wp-s3-sync', false, dirname( plugin_basename( WP_S3_SYNC_FILE ) ) . '/languages' );
	}

	public function action_links( $links ) {
		$settings_link = '<a href="' . admin_url( 'options-general.php?page=wp-s3-sync' ) . '">'
			. __( '设置', 'wp-s3-sync' ) . '</a>';
		array_unshift( $links, $settings_link );
		return $links;
	}

	public static function activate() {
		$defaults = array(
			'endpoint'       => '',
			'region'         => 'us-east-1',
			'bucket'         => '',
			'access_key'     => '',
			'secret_key'     => '',
			'use_path_style' => 1,
			'skip_ssl_verify' => 0,
			'upload_mode'    => 'sync',
			'delete_from_s3' => 0,
			'cdn_domain'     => '',
			's3_prefix'      => 'wp-content/uploads',
		);
		if ( false === get_option( 'wp_s3_sync_settings' ) ) {
			add_option( 'wp_s3_sync_settings', $defaults );
		}
	}

	public static function get_settings() {
		$settings = wp_parse_args( get_option( 'wp_s3_sync_settings', array() ), array(
			'endpoint'       => '',
			'region'         => 'us-east-1',
			'bucket'         => '',
			'access_key'     => '',
			'secret_key'     => '',
			'use_path_style' => 1,
			'skip_ssl_verify' => 0,
			'upload_mode'    => 'sync',
			'delete_from_s3' => 0,
			'cdn_domain'     => '',
			's3_prefix'      => 'wp-content/uploads',
		) );

		$constant_map = array(
			'WP_S3_SYNC_ENDPOINT'   => 'endpoint',
			'WP_S3_SYNC_REGION'     => 'region',
			'WP_S3_SYNC_BUCKET'     => 'bucket',
			'WP_S3_SYNC_ACCESS_KEY' => 'access_key',
			'WP_S3_SYNC_SECRET_KEY' => 'secret_key',
		);
		foreach ( $constant_map as $const => $key ) {
			if ( defined( $const ) && constant( $const ) ) {
				$settings[ $key ] = constant( $const );
			}
		}

		return $settings;
	}

	public static function is_configured() {
		$s = self::get_settings();
		return ! empty( $s['endpoint'] ) && ! empty( $s['bucket'] )
			&& ! empty( $s['access_key'] ) && ! empty( $s['secret_key'] );
	}

	public function maybe_enqueue_direct_upload() {
		$s = self::get_settings();
		if ( 'direct' !== $s['upload_mode'] || ! self::is_configured() ) {
			return;
		}
		wp_enqueue_script( 'wp-s3-sync-direct', WP_S3_SYNC_URL . 'assets/js/direct-upload.js', array( 'jquery', 'plupload' ), WP_S3_SYNC_VERSION, true );
		wp_localize_script( 'wp-s3-sync-direct', 'wpS3SyncDirect', array(
			'ajaxUrl' => admin_url( 'admin-ajax.php' ),
			'nonce'   => wp_create_nonce( 'wp_s3_sync_direct_nonce' ),
		) );
	}
}
