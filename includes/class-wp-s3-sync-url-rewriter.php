<?php
defined( 'ABSPATH' ) || exit;

class WP_S3_Sync_URL_Rewriter {

	public function __construct() {
		add_filter( 'wp_get_attachment_url', array( $this, 'rewrite_url' ), 10, 2 );
	}

	public function rewrite_url( $url, $attachment_id ) {
		$uploaded = get_post_meta( $attachment_id, '_wp_s3_sync_uploaded', true );
		if ( '1' !== $uploaded ) {
			return $url;
		}

		$settings = WP_S3_Sync::get_settings();
		$file     = get_post_meta( $attachment_id, '_wp_attached_file', true );
		if ( empty( $file ) ) {
			return $url;
		}

		$prefix = trim( $settings['s3_prefix'], '/' );
		$s3_key = ( '' !== $prefix ) ? $prefix . '/' . $file : $file;

		if ( ! empty( $settings['cdn_domain'] ) ) {
			return rtrim( $settings['cdn_domain'], '/' ) . '/' . $this->encode_key( $s3_key );
		}

		$endpoint       = rtrim( $settings['endpoint'], '/' );
		$bucket         = $settings['bucket'];
		$use_path_style = ! empty( $settings['use_path_style'] );

		$parsed = wp_parse_url( $endpoint );
		$scheme = isset( $parsed['scheme'] ) ? $parsed['scheme'] : 'https';
		$host   = isset( $parsed['host'] ) ? $parsed['host'] : $endpoint;
		$port   = isset( $parsed['port'] ) ? ':' . $parsed['port'] : '';

		$encoded_key = $this->encode_key( $s3_key );

		if ( $use_path_style ) {
			return $scheme . '://' . $host . $port . '/' . $bucket . '/' . $encoded_key;
		}

		return $scheme . '://' . $bucket . '.' . $host . $port . '/' . $encoded_key;
	}

	private function encode_key( $key ) {
		$segments = explode( '/', $key );
		$encoded  = array();
		foreach ( $segments as $segment ) {
			$encoded[] = rawurlencode( $segment );
		}
		return implode( '/', $encoded );
	}
}
