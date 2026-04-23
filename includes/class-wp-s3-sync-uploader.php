<?php
defined( 'ABSPATH' ) || exit;

class WP_S3_Sync_Uploader {

	private static $uploading = false;
	private $client = null;

	public function __construct() {
		add_filter( 'wp_generate_attachment_metadata', array( $this, 'upload_to_s3' ), 10, 3 );
		add_action( 'delete_attachment', array( $this, 'delete_from_s3' ), 10, 2 );
		add_action( 'wp_ajax_wp_s3_sync_direct_upload', array( $this, 'ajax_direct_upload' ) );
	}

	public function upload_to_s3( $metadata, $attachment_id, $context = '' ) {
		if ( self::$uploading ) {
			return $metadata;
		}

		if ( ! WP_S3_Sync::is_configured() ) {
			return $metadata;
		}

		$client = $this->get_client();
		if ( ! $client ) {
			return $metadata;
		}

		self::$uploading = true;

		$settings  = WP_S3_Sync::get_settings();

		if ( 'direct' === $settings['upload_mode'] ) {
			self::$uploading = false;
			return $metadata;
		}

		$file      = get_post_meta( $attachment_id, '_wp_attached_file', true );
		$upload    = wp_get_upload_dir();
		$base_dir  = $upload['basedir'];
		$local_file = $base_dir . '/' . $file;

		$s3_key = $this->build_key( $file, $settings['s3_prefix'] );
		$mime   = get_post_mime_type( $attachment_id );
		if ( ! $mime ) {
			$type = wp_check_filetype( $local_file );
			$mime = $type['type'] ? $type['type'] : 'application/octet-stream';
		}

		$all_ok = true;

		if ( file_exists( $local_file ) ) {
			$result = $client->put_object( $s3_key, $local_file, $mime );
			if ( is_wp_error( $result ) ) {
				set_transient( 'wp_s3_sync_last_error', $result->get_error_message(), 60 );
				$all_ok = false;
			}
		}

		if ( $all_ok && ! empty( $metadata['sizes'] ) && is_array( $metadata['sizes'] ) ) {
			$file_dir = dirname( $file );
			foreach ( $metadata['sizes'] as $size => $info ) {
				$thumb_file  = $file_dir . '/' . $info['file'];
				$thumb_local = $base_dir . '/' . $thumb_file;
				$thumb_key   = $this->build_key( $thumb_file, $settings['s3_prefix'] );
				$thumb_mime  = ! empty( $info['mime-type'] ) ? $info['mime-type'] : 'application/octet-stream';

				if ( file_exists( $thumb_local ) ) {
					$result = $client->put_object( $thumb_key, $thumb_local, $thumb_mime );
					if ( is_wp_error( $result ) ) {
						set_transient( 'wp_s3_sync_last_error', $result->get_error_message(), 60 );
						$all_ok = false;
						break;
					}
				}
			}
		}

		if ( $all_ok ) {
			update_post_meta( $attachment_id, '_wp_s3_sync_uploaded', '1' );

			if ( 'offload' === $settings['upload_mode'] ) {
				$this->delete_local_files( $attachment_id, $metadata, $base_dir, $file );
			}
		}

		self::$uploading = false;

		return $metadata;
	}

	public function delete_from_s3( $post_id, $post = null ) {
		$settings = WP_S3_Sync::get_settings();
		if ( empty( $settings['delete_from_s3'] ) ) {
			return;
		}

		$uploaded = get_post_meta( $post_id, '_wp_s3_sync_uploaded', true );
		if ( '1' !== $uploaded ) {
			return;
		}

		$client = $this->get_client();
		if ( ! $client ) {
			return;
		}

		$file     = get_post_meta( $post_id, '_wp_attached_file', true );
		$metadata = wp_get_attachment_metadata( $post_id );
		$s3_key   = $this->build_key( $file, $settings['s3_prefix'] );

		$client->delete_object( $s3_key );

		if ( ! empty( $metadata['sizes'] ) && is_array( $metadata['sizes'] ) ) {
			$file_dir = dirname( $file );
			foreach ( $metadata['sizes'] as $size => $info ) {
				$thumb_key = $this->build_key( $file_dir . '/' . $info['file'], $settings['s3_prefix'] );
				$client->delete_object( $thumb_key );
			}
		}

		delete_post_meta( $post_id, '_wp_s3_sync_uploaded' );
	}

	public function upload_single_attachment( $attachment_id ) {
		$metadata = wp_get_attachment_metadata( $attachment_id );
		if ( ! $metadata ) {
			$metadata = array();
		}
		$this->upload_to_s3( $metadata, $attachment_id, 'bulk' );
	}

	public function ajax_direct_upload() {
		check_ajax_referer( 'wp_s3_sync_direct_nonce' );

		if ( ! current_user_can( 'upload_files' ) ) {
			wp_send_json_error( __( '权限不足', 'wp-s3-sync' ) );
		}

		if ( empty( $_FILES['async-upload'] ) ) {
			wp_send_json_error( __( '没有收到文件', 'wp-s3-sync' ) );
		}

		$file = $_FILES['async-upload'];
		if ( $file['error'] !== UPLOAD_ERR_OK ) {
			wp_send_json_error( __( '文件上传失败', 'wp-s3-sync' ) );
		}

		$filename = sanitize_file_name( $file['name'] );
		$check    = wp_check_filetype_and_ext( $file['tmp_name'], $filename );
		if ( ! $check['type'] ) {
			wp_send_json_error( __( '不允许的文件类型', 'wp-s3-sync' ) );
		}
		$content_type = $check['type'];

		$client = $this->get_client();
		if ( ! $client ) {
			wp_send_json_error( __( 'S3 未配置', 'wp-s3-sync' ) );
		}

		$settings    = WP_S3_Sync::get_settings();
		$time        = current_time( 'mysql' );
		$y           = gmdate( 'Y', strtotime( $time ) );
		$m           = gmdate( 'm', strtotime( $time ) );
		$unique_name = $this->unique_filename( $filename, $y, $m );
		$relative    = $y . '/' . $m . '/' . $unique_name;
		$s3_key      = $this->build_key( $relative, $settings['s3_prefix'] );

		$result = $client->put_object( $s3_key, $file['tmp_name'], $content_type );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( esc_html( $result->get_error_message() ) );
		}

		$title      = preg_replace( '/\.[^.]+$/', '', $unique_name );
		$attachment = array(
			'post_mime_type' => $content_type,
			'post_title'     => sanitize_text_field( $title ),
			'post_content'   => '',
			'post_status'    => 'inherit',
		);

		$attach_id = wp_insert_attachment( $attachment, $relative, 0 );
		if ( is_wp_error( $attach_id ) ) {
			wp_send_json_error( esc_html( $attach_id->get_error_message() ) );
		}

		update_post_meta( $attach_id, '_wp_s3_sync_uploaded', '1' );

		$metadata = array(
			'file'     => $relative,
			'filesize' => $file['size'],
		);

		if ( wp_attachment_is_image( $attach_id ) ) {
			$upload   = wp_get_upload_dir();
			$base_dir = $upload['basedir'];
			$local    = $base_dir . '/' . $relative;

			wp_mkdir_p( dirname( $local ) );
			copy( $file['tmp_name'], $local );

			self::$uploading = true;
			$metadata = wp_generate_attachment_metadata( $attach_id, $local );
			self::$uploading = false;

			if ( ! empty( $metadata['sizes'] ) && is_array( $metadata['sizes'] ) ) {
				$file_dir = dirname( $relative );
				foreach ( $metadata['sizes'] as $size => $info ) {
					$thumb_file  = $file_dir . '/' . $info['file'];
					$thumb_local = $base_dir . '/' . $thumb_file;
					$thumb_key   = $this->build_key( $thumb_file, $settings['s3_prefix'] );
					$thumb_mime  = ! empty( $info['mime-type'] ) ? $info['mime-type'] : $content_type;

					if ( file_exists( $thumb_local ) ) {
						$client->put_object( $thumb_key, $thumb_local, $thumb_mime );
						wp_delete_file( $thumb_local );
					}
				}
			}

			if ( file_exists( $local ) ) {
				wp_delete_file( $local );
			}

			$dir = dirname( $local );
			if ( is_dir( $dir ) && 2 === count( scandir( $dir ) ) ) {
				rmdir( $dir );
			}
		}

		wp_update_attachment_metadata( $attach_id, $metadata );

		wp_send_json_success( wp_prepare_attachment_for_js( $attach_id ) );
	}

	private function unique_filename( $filename, $y, $m ) {
		global $wpdb;
		$relative = $y . '/' . $m . '/' . $filename;

		$exists = $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value = %s",
			$relative
		) );

		if ( ! $exists ) {
			return $filename;
		}

		$info = pathinfo( $filename );
		$name = $info['filename'];
		$ext  = isset( $info['extension'] ) ? '.' . $info['extension'] : '';
		$i    = 1;

		do {
			$filename = $name . '-' . $i . $ext;
			$relative = $y . '/' . $m . '/' . $filename;
			$exists   = $wpdb->get_var( $wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value = %s",
				$relative
			) );
			$i++;
		} while ( $exists );

		return $filename;
	}

	private function delete_local_files( $attachment_id, $metadata, $base_dir, $file ) {
		$local_file = $base_dir . '/' . $file;
		if ( file_exists( $local_file ) ) {
			wp_delete_file( $local_file );
		}

		if ( ! empty( $metadata['sizes'] ) && is_array( $metadata['sizes'] ) ) {
			$file_dir = dirname( $file );
			foreach ( $metadata['sizes'] as $size => $info ) {
				$thumb_local = $base_dir . '/' . $file_dir . '/' . $info['file'];
				if ( file_exists( $thumb_local ) ) {
					wp_delete_file( $thumb_local );
				}
			}
		}
	}

	private function build_key( $relative_path, $prefix ) {
		$prefix = trim( $prefix, '/' );
		if ( '' === $prefix ) {
			return $relative_path;
		}
		return $prefix . '/' . $relative_path;
	}

	private function get_client() {
		if ( null === $this->client ) {
			$this->client = WP_S3_Sync_S3_Client::from_settings();
		}
		return $this->client;
	}
}
