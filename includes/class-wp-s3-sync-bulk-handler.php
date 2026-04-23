<?php
defined( 'ABSPATH' ) || exit;

class WP_S3_Sync_Bulk_Handler {

	public function __construct() {
		add_action( 'admin_menu', array( $this, 'add_page' ) );
		add_action( 'wp_ajax_wp_s3_sync_bulk_count', array( $this, 'ajax_count' ) );
		add_action( 'wp_ajax_wp_s3_sync_bulk_upload', array( $this, 'ajax_upload' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	public function add_page() {
		add_media_page(
			__( '批量迁移到 S3', 'wp-s3-sync' ),
			__( '批量迁移到 S3', 'wp-s3-sync' ),
			'manage_options',
			'wp-s3-sync-bulk',
			array( $this, 'render' )
		);
	}

	public function enqueue( $hook ) {
		if ( 'media_page_wp-s3-sync-bulk' !== $hook ) {
			return;
		}
		wp_enqueue_style( 'wp-s3-sync-admin', WP_S3_SYNC_URL . 'assets/css/admin.css', array(), WP_S3_SYNC_VERSION );
		wp_enqueue_script( 'wp-s3-sync-bulk', WP_S3_SYNC_URL . 'assets/js/admin.js', array( 'jquery' ), WP_S3_SYNC_VERSION, true );
		wp_localize_script( 'wp-s3-sync-bulk', 'wpS3Sync', array(
			'ajaxUrl' => admin_url( 'admin-ajax.php' ),
			'nonce'   => wp_create_nonce( 'wp_s3_sync_bulk_nonce' ),
			'i18n'    => array(
				'testing'    => __( '正在测试连接...', 'wp-s3-sync' ),
				'success'    => __( '连接成功！', 'wp-s3-sync' ),
				'fail'       => __( '连接失败：', 'wp-s3-sync' ),
				'uploading'  => __( '正在上传...', 'wp-s3-sync' ),
				'complete'   => __( '迁移完成！', 'wp-s3-sync' ),
				'stopped'    => __( '已停止', 'wp-s3-sync' ),
				'error'      => __( '错误', 'wp-s3-sync' ),
				'ok'         => __( '成功', 'wp-s3-sync' ),
				'skipped'    => __( '已跳过', 'wp-s3-sync' ),
			),
		) );
	}

	public function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		if ( ! WP_S3_Sync::is_configured() ) {
			printf(
				'<div class="wrap"><h1>%s</h1><div class="notice notice-error"><p>%s <a href="%s">%s</a></p></div></div>',
				esc_html__( '批量迁移到 S3', 'wp-s3-sync' ),
				esc_html__( '请先完成 S3 连接配置。', 'wp-s3-sync' ),
				esc_url( admin_url( 'options-general.php?page=wp-s3-sync' ) ),
				esc_html__( '前往设置', 'wp-s3-sync' )
			);
			return;
		}
		?>
		<div class="wrap">
			<h1><?php esc_html_e( '批量迁移到 S3', 'wp-s3-sync' ); ?></h1>
			<div class="wp-s3-sync-bulk-panel">
				<div class="wp-s3-sync-stats">
					<span id="wp-s3-sync-total">-</span> <?php esc_html_e( '个文件', 'wp-s3-sync' ); ?> |
					<span id="wp-s3-sync-uploaded">-</span> <?php esc_html_e( '已上传', 'wp-s3-sync' ); ?> |
					<span id="wp-s3-sync-pending">-</span> <?php esc_html_e( '待上传', 'wp-s3-sync' ); ?>
				</div>
				<div class="wp-s3-sync-actions">
					<button type="button" id="wp-s3-sync-start" class="button button-primary">
						<?php esc_html_e( '开始迁移', 'wp-s3-sync' ); ?>
					</button>
					<button type="button" id="wp-s3-sync-stop" class="button" style="display:none;">
						<?php esc_html_e( '停止', 'wp-s3-sync' ); ?>
					</button>
				</div>
				<div class="wp-s3-sync-progress" style="display:none;">
					<div class="wp-s3-sync-progress-bar">
						<div class="wp-s3-sync-progress-fill" id="wp-s3-sync-fill" style="width:0%"></div>
					</div>
					<div class="wp-s3-sync-progress-text" id="wp-s3-sync-progress-text">0%</div>
				</div>
				<div class="wp-s3-sync-log" id="wp-s3-sync-log" style="display:none;"></div>
			</div>
		</div>
		<?php
	}

	public function ajax_count() {
		check_ajax_referer( 'wp_s3_sync_bulk_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( __( '权限不足', 'wp-s3-sync' ) );
		}

		global $wpdb;

		$total = (int) $wpdb->get_var(
			"SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'attachment'"
		);

		$uploaded = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$wpdb->posts} p
			 INNER JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id
			 WHERE p.post_type = 'attachment'
			 AND pm.meta_key = %s AND pm.meta_value = '1'",
			'_wp_s3_sync_uploaded'
		) );

		wp_send_json_success( array(
			'total'    => $total,
			'uploaded' => $uploaded,
			'pending'  => $total - $uploaded,
		) );
	}

	public function ajax_upload() {
		check_ajax_referer( 'wp_s3_sync_bulk_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( __( '权限不足', 'wp-s3-sync' ) );
		}

		if ( get_transient( 'wp_s3_sync_bulk_lock' ) ) {
			wp_send_json_error( __( '已有批量迁移任务正在运行，请稍后再试', 'wp-s3-sync' ) );
		}
		set_transient( 'wp_s3_sync_bulk_lock', 1, 60 );

		global $wpdb;

		$batch_size = isset( $_POST['batch_size'] ) ? absint( $_POST['batch_size'] ) : 1;
		if ( $batch_size < 1 ) {
			$batch_size = 1;
		}
		if ( $batch_size > 5 ) {
			$batch_size = 5;
		}

		$ids = $wpdb->get_col( $wpdb->prepare(
			"SELECT p.ID FROM {$wpdb->posts} p
			 LEFT JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id AND pm.meta_key = %s
			 WHERE p.post_type = 'attachment'
			 AND (pm.meta_value IS NULL OR pm.meta_value != '1')
			 ORDER BY p.ID ASC
			 LIMIT %d",
			'_wp_s3_sync_uploaded',
			$batch_size
		) );

		if ( empty( $ids ) ) {
			wp_send_json_success( array(
				'processed' => 0,
				'results'   => array(),
				'has_more'  => false,
			) );
		}

		$uploader = new WP_S3_Sync_Uploader();
		$results  = array();

		foreach ( $ids as $id ) {
			$id    = (int) $id;
			$title = get_the_title( $id );
			$file  = get_post_meta( $id, '_wp_attached_file', true );

			$local_path = get_attached_file( $id );
			if ( ! $local_path || ! file_exists( $local_path ) ) {
				$results[] = array(
					'id'     => $id,
					'title'  => $title,
					'file'   => $file,
					'status' => 'skipped',
					'msg'    => __( '本地文件不存在', 'wp-s3-sync' ),
				);
				continue;
			}

			$uploader->upload_single_attachment( $id );

			$uploaded = get_post_meta( $id, '_wp_s3_sync_uploaded', true );
			if ( '1' === $uploaded ) {
				$results[] = array(
					'id'     => $id,
					'title'  => $title,
					'file'   => $file,
					'status' => 'ok',
					'msg'    => __( '上传成功', 'wp-s3-sync' ),
				);
			} else {
				$results[] = array(
					'id'     => $id,
					'title'  => $title,
					'file'   => $file,
					'status' => 'error',
					'msg'    => __( '上传失败', 'wp-s3-sync' ),
				);
			}
		}

		$remaining = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$wpdb->posts} p
			 LEFT JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id AND pm.meta_key = %s
			 WHERE p.post_type = 'attachment'
			 AND (pm.meta_value IS NULL OR pm.meta_value != '1')",
			'_wp_s3_sync_uploaded'
		) );

		delete_transient( 'wp_s3_sync_bulk_lock' );

		wp_send_json_success( array(
			'processed' => count( $results ),
			'results'   => $results,
			'has_more'  => $remaining > 0,
		) );
	}
}
