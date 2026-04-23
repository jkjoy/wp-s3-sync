<?php
defined( 'ABSPATH' ) || exit;

class WP_S3_Sync_S3_Client {

	private $endpoint;
	private $region;
	private $bucket;
	private $access_key;
	private $secret_key;
	private $use_path_style;
	private $skip_ssl_verify;

	public function __construct( $endpoint, $region, $bucket, $access_key, $secret_key, $use_path_style = true, $skip_ssl_verify = false ) {
		$this->endpoint        = rtrim( $endpoint, '/' );
		$this->region          = $region;
		$this->bucket          = $bucket;
		$this->access_key      = $access_key;
		$this->secret_key      = $secret_key;
		$this->use_path_style  = (bool) $use_path_style;
		$this->skip_ssl_verify = (bool) $skip_ssl_verify;
	}

	public static function from_settings() {
		$s = WP_S3_Sync::get_settings();
		if ( empty( $s['endpoint'] ) || empty( $s['bucket'] ) || empty( $s['access_key'] ) || empty( $s['secret_key'] ) ) {
			return null;
		}
		return new self(
			$s['endpoint'],
			$s['region'],
			$s['bucket'],
			$s['access_key'],
			$s['secret_key'],
			! empty( $s['use_path_style'] ),
			! empty( $s['skip_ssl_verify'] )
		);
	}

	public function head_bucket() {
		$url  = $this->build_url( '' );
		$host = $this->get_host( '' );
		return $this->request( 'HEAD', $url, $host, '', '' );
	}

	public function head_object( $key ) {
		$url  = $this->build_url( $key );
		$host = $this->get_host( $key );
		return $this->request( 'HEAD', $url, $host, '', $key );
	}

	public function put_object( $key, $file_path, $content_type = 'application/octet-stream' ) {
		if ( ! file_exists( $file_path ) || ! is_readable( $file_path ) ) {
			return new WP_Error( 'file_not_found', sprintf( 'File not found: %s', $file_path ) );
		}

		$file_size = filesize( $file_path );
		$url       = $this->build_url( $key );
		$host      = $this->get_host( $key );

		if ( $file_size > 5 * 1024 * 1024 ) {
			return $this->put_object_streamed( $key, $file_path, $file_size, $content_type, $url, $host );
		}

		$body         = file_get_contents( $file_path );
		$payload_hash = hash( 'sha256', $body );

		$now     = gmdate( 'Ymd\THis\Z' );
		$date    = substr( $now, 0, 8 );
		$headers = array(
			'Host'                 => $host,
			'x-amz-date'          => $now,
			'x-amz-content-sha256' => $payload_hash,
			'Content-Type'        => $content_type,
			'Content-Length'      => strlen( $body ),
		);

		$headers['Authorization'] = $this->sign( 'PUT', $this->get_canonical_uri( $key ), '', $headers, $payload_hash, $now, $date );

		return $this->send( 'PUT', $url, $headers, $body );
	}

	public function delete_object( $key ) {
		$url  = $this->build_url( $key );
		$host = $this->get_host( $key );
		return $this->request( 'DELETE', $url, $host, '', $key );
	}

	private function request( $method, $url, $host, $body, $key ) {
		$payload_hash = hash( 'sha256', $body );
		$now          = gmdate( 'Ymd\THis\Z' );
		$date         = substr( $now, 0, 8 );

		$headers = array(
			'Host'                 => $host,
			'x-amz-date'          => $now,
			'x-amz-content-sha256' => $payload_hash,
		);

		$headers['Authorization'] = $this->sign( $method, $this->get_canonical_uri( $key ), '', $headers, $payload_hash, $now, $date );

		return $this->send( $method, $url, $headers, $body );
	}

	private function put_object_streamed( $key, $file_path, $file_size, $content_type, $url, $host ) {
		$payload_hash = 'UNSIGNED-PAYLOAD';
		$now          = gmdate( 'Ymd\THis\Z' );
		$date         = substr( $now, 0, 8 );

		$headers = array(
			'Host'                 => $host,
			'x-amz-date'          => $now,
			'x-amz-content-sha256' => $payload_hash,
			'Content-Type'        => $content_type,
			'Content-Length'      => $file_size,
		);

		$headers['Authorization'] = $this->sign( 'PUT', $this->get_canonical_uri( $key ), '', $headers, $payload_hash, $now, $date );

		$fh = fopen( $file_path, 'rb' );
		if ( ! $fh ) {
			return new WP_Error( 'file_open_failed', sprintf( 'Cannot open file: %s', $file_path ) );
		}

		$curl_headers = array();
		foreach ( $headers as $k => $v ) {
			$curl_headers[] = $k . ': ' . $v;
		}

		$ch = curl_init();
		curl_setopt_array( $ch, array(
			CURLOPT_URL            => $url,
			CURLOPT_CUSTOMREQUEST  => 'PUT',
			CURLOPT_HTTPHEADER     => $curl_headers,
			CURLOPT_INFILE         => $fh,
			CURLOPT_INFILESIZE     => $file_size,
			CURLOPT_UPLOAD         => true,
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_CONNECTTIMEOUT => 10,
			CURLOPT_TIMEOUT        => 300,
			CURLOPT_HEADER         => true,
			CURLOPT_SSL_VERIFYPEER => ! $this->skip_ssl_verify,
			CURLOPT_SSL_VERIFYHOST => $this->skip_ssl_verify ? 0 : 2,
		) );

		$response = curl_exec( $ch );
		$err      = curl_error( $ch );
		$code     = (int) curl_getinfo( $ch, CURLINFO_HTTP_CODE );
		curl_close( $ch );
		fclose( $fh );

		if ( false === $response ) {
			return new WP_Error( 'curl_error', $err );
		}

		if ( $code < 200 || $code >= 300 ) {
			return $this->parse_error( $response, $code );
		}

		return true;
	}

	private function sign( $method, $canonical_uri, $query_string, $headers, $payload_hash, $now, $date ) {
		$signed_header_names = array();
		$canonical_headers   = '';

		$lower_headers = array();
		foreach ( $headers as $k => $v ) {
			$lower_headers[ strtolower( $k ) ] = trim( $v );
		}
		ksort( $lower_headers );

		foreach ( $lower_headers as $k => $v ) {
			$signed_header_names[] = $k;
			$canonical_headers    .= $k . ':' . $v . "\n";
		}

		$signed_headers = implode( ';', $signed_header_names );

		$canonical_request = implode( "\n", array(
			$method,
			$canonical_uri,
			$query_string,
			$canonical_headers,
			$signed_headers,
			$payload_hash,
		) );

		$scope          = $date . '/' . $this->region . '/s3/aws4_request';
		$string_to_sign = "AWS4-HMAC-SHA256\n" . $now . "\n" . $scope . "\n" . hash( 'sha256', $canonical_request );

		$date_key    = hash_hmac( 'sha256', $date, 'AWS4' . $this->secret_key, true );
		$region_key  = hash_hmac( 'sha256', $this->region, $date_key, true );
		$service_key = hash_hmac( 'sha256', 's3', $region_key, true );
		$signing_key = hash_hmac( 'sha256', 'aws4_request', $service_key, true );

		$signature = hash_hmac( 'sha256', $string_to_sign, $signing_key );

		return sprintf(
			'AWS4-HMAC-SHA256 Credential=%s/%s, SignedHeaders=%s, Signature=%s',
			$this->access_key,
			$scope,
			$signed_headers,
			$signature
		);
	}

	private function send( $method, $url, $headers, $body ) {
		$curl_headers = array();
		foreach ( $headers as $k => $v ) {
			$curl_headers[] = $k . ': ' . $v;
		}

		$ch = curl_init();
		$opts = array(
			CURLOPT_URL            => $url,
			CURLOPT_CUSTOMREQUEST  => $method,
			CURLOPT_HTTPHEADER     => $curl_headers,
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_CONNECTTIMEOUT => 10,
			CURLOPT_TIMEOUT        => 300,
			CURLOPT_HEADER         => true,
			CURLOPT_SSL_VERIFYPEER => ! $this->skip_ssl_verify,
			CURLOPT_SSL_VERIFYHOST => $this->skip_ssl_verify ? 0 : 2,
		);

		if ( '' !== $body ) {
			$opts[ CURLOPT_POSTFIELDS ] = $body;
		}

		if ( 'HEAD' === $method ) {
			$opts[ CURLOPT_NOBODY ] = true;
		}

		curl_setopt_array( $ch, $opts );
		$response = curl_exec( $ch );
		$err      = curl_error( $ch );
		$code     = (int) curl_getinfo( $ch, CURLINFO_HTTP_CODE );
		curl_close( $ch );

		if ( false === $response ) {
			return new WP_Error( 'curl_error', $err );
		}

		if ( $code < 200 || $code >= 300 ) {
			return $this->parse_error( $response, $code );
		}

		return true;
	}

	private function parse_error( $response, $code ) {
		$header_size = strpos( $response, "\r\n\r\n" );
		$body        = ( false !== $header_size ) ? substr( $response, $header_size + 4 ) : $response;

		$s3_code    = $code;
		$s3_message = 'S3 Error (HTTP ' . $code . ')';

		if ( preg_match( '/<Code>(.+?)<\/Code>/s', $body, $m ) ) {
			$s3_code = $m[1];
		}
		if ( preg_match( '/<Message>(.+?)<\/Message>/s', $body, $m ) ) {
			$s3_message = $m[1];
		}

		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			error_log( '[WP S3 Sync] S3 error: ' . $s3_code . ' - ' . $s3_message );
		}

		return new WP_Error( 's3_error_' . $s3_code, $s3_message );
	}

	private function build_url( $key ) {
		$parsed = wp_parse_url( $this->endpoint );
		$scheme = isset( $parsed['scheme'] ) ? $parsed['scheme'] : 'https';
		$host   = isset( $parsed['host'] ) ? $parsed['host'] : $this->endpoint;
		$port   = isset( $parsed['port'] ) ? ':' . $parsed['port'] : '';

		if ( $this->use_path_style ) {
			$path = '/' . $this->bucket;
			if ( '' !== $key ) {
				$path .= '/' . $this->encode_key( $key );
			}
			return $scheme . '://' . $host . $port . $path;
		}

		$path = '/';
		if ( '' !== $key ) {
			$path .= $this->encode_key( $key );
		}
		return $scheme . '://' . $this->bucket . '.' . $host . $port . $path;
	}

	private function get_host( $key ) {
		$parsed = wp_parse_url( $this->endpoint );
		$host   = isset( $parsed['host'] ) ? $parsed['host'] : $this->endpoint;
		$port   = isset( $parsed['port'] ) ? ':' . $parsed['port'] : '';

		if ( $this->use_path_style ) {
			return $host . $port;
		}

		return $this->bucket . '.' . $host . $port;
	}

	private function get_canonical_uri( $key ) {
		if ( $this->use_path_style ) {
			$uri = '/' . $this->bucket;
			if ( '' !== $key ) {
				$uri .= '/' . $this->encode_key( $key );
			}
			return $uri;
		}

		if ( '' === $key ) {
			return '/';
		}
		return '/' . $this->encode_key( $key );
	}

	private function encode_key( $key ) {
		$segments = explode( '/', $key );
		$encoded  = array();
		foreach ( $segments as $segment ) {
			$encoded[] = rawurlencode( $segment );
		}
		return implode( '/', $encoded );
	}

	public function get_object_url( $key ) {
		$s = WP_S3_Sync::get_settings();

		if ( ! empty( $s['cdn_domain'] ) ) {
			return rtrim( $s['cdn_domain'], '/' ) . '/' . $this->encode_key( $key );
		}

		return $this->build_url( $key );
	}

	public function create_presigned_url( $key, $content_type, $expires = 3600 ) {
		$now  = gmdate( 'Ymd\THis\Z' );
		$date = substr( $now, 0, 8 );

		$credential = $this->access_key . '/' . $date . '/' . $this->region . '/s3/aws4_request';

		$params = array(
			'X-Amz-Algorithm'     => 'AWS4-HMAC-SHA256',
			'X-Amz-Credential'    => $credential,
			'X-Amz-Date'          => $now,
			'X-Amz-Expires'       => (string) $expires,
			'X-Amz-SignedHeaders'  => 'content-type;host',
		);
		ksort( $params );

		$query_parts = array();
		foreach ( $params as $k => $v ) {
			$query_parts[] = rawurlencode( $k ) . '=' . rawurlencode( $v );
		}
		$canonical_query = implode( '&', $query_parts );

		$host              = $this->get_host( $key );
		$canonical_headers = 'content-type:' . $content_type . "\n" . 'host:' . $host . "\n";
		$signed_headers    = 'content-type;host';

		$canonical_request = implode( "\n", array(
			'PUT',
			$this->get_canonical_uri( $key ),
			$canonical_query,
			$canonical_headers,
			$signed_headers,
			'UNSIGNED-PAYLOAD',
		) );

		$scope          = $date . '/' . $this->region . '/s3/aws4_request';
		$string_to_sign = "AWS4-HMAC-SHA256\n" . $now . "\n" . $scope . "\n" . hash( 'sha256', $canonical_request );

		$date_key    = hash_hmac( 'sha256', $date, 'AWS4' . $this->secret_key, true );
		$region_key  = hash_hmac( 'sha256', $this->region, $date_key, true );
		$service_key = hash_hmac( 'sha256', 's3', $region_key, true );
		$signing_key = hash_hmac( 'sha256', 'aws4_request', $service_key, true );

		$signature = hash_hmac( 'sha256', $string_to_sign, $signing_key );

		return $this->build_url( $key ) . '?' . $canonical_query . '&X-Amz-Signature=' . $signature;
	}

	public function put_bucket_cors( $allowed_origin ) {
		$body = '<?xml version="1.0" encoding="UTF-8"?>'
			. '<CORSConfiguration>'
			. '<CORSRule>'
			. '<AllowedOrigin>' . esc_html( $allowed_origin ) . '</AllowedOrigin>'
			. '<AllowedMethod>PUT</AllowedMethod>'
			. '<AllowedHeader>*</AllowedHeader>'
			. '<ExposeHeader>ETag</ExposeHeader>'
			. '</CORSRule>'
			. '</CORSConfiguration>';

		$md5          = base64_encode( md5( $body, true ) );
		$payload_hash = hash( 'sha256', $body );
		$now          = gmdate( 'Ymd\THis\Z' );
		$date         = substr( $now, 0, 8 );

		$url  = $this->build_url( '' ) . '?cors';
		$host = $this->get_host( '' );

		$headers = array(
			'Content-MD5'          => $md5,
			'Content-Type'         => 'application/xml',
			'Host'                 => $host,
			'x-amz-content-sha256' => $payload_hash,
			'x-amz-date'           => $now,
		);

		$headers['Authorization'] = $this->sign( 'PUT', $this->get_canonical_uri( '' ), 'cors=', $headers, $payload_hash, $now, $date );

		return $this->send( 'PUT', $url, $headers, $body );
	}
}
