<?php
defined( 'ABSPATH' ) || exit;

class WP_S3_Sync_Settings {

	public function __construct() {
		add_action( 'admin_menu', array( $this, 'add_page' ) );
		add_action( 'admin_init', array( $this, 'register' ) );
		add_action( 'wp_ajax_wp_s3_sync_test_connection', array( $this, 'ajax_test_connection' ) );
		add_action( 'wp_ajax_wp_s3_sync_setup_cors', array( $this, 'ajax_setup_cors' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'admin_notices', array( $this, 'admin_notices' ) );
	}

	public function add_page() {
		add_options_page(
			__( 'S3 存储同步设置', 'wp-s3-sync' ),
			__( 'S3 存储同步', 'wp-s3-sync' ),
			'manage_options',
			'wp-s3-sync',
			array( $this, 'render' )
		);
	}

	public function enqueue( $hook ) {
		if ( 'settings_page_wp-s3-sync' !== $hook ) {
			return;
		}
		wp_enqueue_style( 'wp-s3-sync-admin', WP_S3_SYNC_URL . 'assets/css/admin.css', array(), WP_S3_SYNC_VERSION );
		wp_enqueue_script( 'wp-s3-sync-settings', WP_S3_SYNC_URL . 'assets/js/admin.js', array( 'jquery' ), WP_S3_SYNC_VERSION, true );
		wp_localize_script( 'wp-s3-sync-settings', 'wpS3Sync', array(
			'ajaxUrl' => admin_url( 'admin-ajax.php' ),
			'nonce'   => wp_create_nonce( 'wp_s3_sync_nonce' ),
			'i18n'    => array(
				'testing'    => __( '正在测试连接...', 'wp-s3-sync' ),
				'success'    => __( '连接成功！', 'wp-s3-sync' ),
				'fail'       => __( '连接失败：', 'wp-s3-sync' ),
			),
		) );
	}

	public function register() {
		register_setting( 'wp_s3_sync', 'wp_s3_sync_settings', array( $this, 'sanitize' ) );

		add_settings_section( 'wp_s3_sync_connection', __( 'S3 连接配置', 'wp-s3-sync' ), null, 'wp-s3-sync' );
		add_settings_section( 'wp_s3_sync_upload', __( '上传与同步配置', 'wp-s3-sync' ), null, 'wp-s3-sync' );

		$this->add_field( 'endpoint', __( 'S3 端点 URL', 'wp-s3-sync' ), 'text', 'wp_s3_sync_connection', 'https://s3.amazonaws.com' );
		$this->add_field( 'region', __( '区域', 'wp-s3-sync' ), 'text', 'wp_s3_sync_connection', 'us-east-1' );
		$this->add_field( 'bucket', __( '存储桶名称', 'wp-s3-sync' ), 'text', 'wp_s3_sync_connection' );
		$this->add_field( 'access_key', __( 'Access Key', 'wp-s3-sync' ), 'text', 'wp_s3_sync_connection' );
		$this->add_field( 'secret_key', __( 'Secret Key', 'wp-s3-sync' ), 'password', 'wp_s3_sync_connection' );

		add_settings_field(
			'use_path_style',
			__( '路径风格访问', 'wp-s3-sync' ),
			array( $this, 'render_checkbox' ),
			'wp-s3-sync',
			'wp_s3_sync_connection',
			array(
				'key'   => 'use_path_style',
				'label' => __( '使用路径风格（Path-Style）访问（MinIO 必选）', 'wp-s3-sync' ),
			)
		);

		add_settings_field(
			'skip_ssl_verify',
			__( '本地调试模式', 'wp-s3-sync' ),
			array( $this, 'render_checkbox' ),
			'wp-s3-sync',
			'wp_s3_sync_connection',
			array(
				'key'   => 'skip_ssl_verify',
				'label' => __( '跳过 SSL 证书验证（仅限本地开发环境，生产环境请勿开启）', 'wp-s3-sync' ),
			)
		);

		add_settings_field(
			'upload_mode',
			__( '上传模式', 'wp-s3-sync' ),
			array( $this, 'render_upload_mode' ),
			'wp-s3-sync',
			'wp_s3_sync_upload'
		);

		add_settings_field(
			'delete_from_s3',
			__( '删除同步', 'wp-s3-sync' ),
			array( $this, 'render_checkbox' ),
			'wp-s3-sync',
			'wp_s3_sync_upload',
			array(
				'key'   => 'delete_from_s3',
				'label' => __( '从 WordPress 删除媒体文件时同时从 S3 删除', 'wp-s3-sync' ),
			)
		);

		$this->add_field( 'cdn_domain', __( '自定义 CDN 域名', 'wp-s3-sync' ), 'text', 'wp_s3_sync_upload', 'https://cdn.example.com' );
		$this->add_field( 's3_prefix', __( 'S3 路径前缀', 'wp-s3-sync' ), 'text', 'wp_s3_sync_upload', 'wp-content/uploads' );
	}

	private function add_field( $key, $title, $type, $section, $placeholder = '' ) {
		add_settings_field(
			$key,
			$title,
			array( $this, 'render_input' ),
			'wp-s3-sync',
			$section,
			array(
				'key'         => $key,
				'type'        => $type,
				'placeholder' => $placeholder,
			)
		);
	}

	public function render_input( $args ) {
		$settings = WP_S3_Sync::get_settings();
		$key      = $args['key'];
		$type     = $args['type'];
		$value    = isset( $settings[ $key ] ) ? $settings[ $key ] : '';

		if ( 'password' === $type && ! empty( $value ) ) {
			$display_value = '';
			$placeholder   = __( '已保存（留空保持不变）', 'wp-s3-sync' );
		} else {
			$display_value = esc_attr( $value );
			$placeholder   = esc_attr( $args['placeholder'] );
		}

		printf(
			'<input type="%s" name="wp_s3_sync_settings[%s]" value="%s" placeholder="%s" class="regular-text" />',
			esc_attr( $type ),
			esc_attr( $key ),
			$display_value,
			$placeholder
		);
	}

	public function render_checkbox( $args ) {
		$settings = WP_S3_Sync::get_settings();
		$key      = $args['key'];
		$checked  = ! empty( $settings[ $key ] ) ? 'checked' : '';

		printf(
			'<label><input type="checkbox" name="wp_s3_sync_settings[%s]" value="1" %s /> %s</label>',
			esc_attr( $key ),
			$checked,
			esc_html( $args['label'] )
		);
	}

	public function render_upload_mode() {
		$settings = WP_S3_Sync::get_settings();
		$mode     = $settings['upload_mode'];

		echo '<fieldset>';
		printf(
			'<label><input type="radio" name="wp_s3_sync_settings[upload_mode]" value="sync" %s /> %s</label><br/>',
			checked( 'sync', $mode, false ),
			esc_html__( '同步模式 — 上传到 S3 并保留本地副本', 'wp-s3-sync' )
		);
		printf(
			'<label><input type="radio" name="wp_s3_sync_settings[upload_mode]" value="offload" %s /> %s</label><br/>',
			checked( 'offload', $mode, false ),
			esc_html__( '转移模式 — 上传到 S3 并删除本地文件', 'wp-s3-sync' )
		);
		printf(
			'<label><input type="radio" name="wp_s3_sync_settings[upload_mode]" value="direct" %s /> %s</label><br/>',
			checked( 'direct', $mode, false ),
			esc_html__( '直传模式 — 文件经服务器中转上传到 S3，不保留本地副本', 'wp-s3-sync' )
		);
		echo '</fieldset>';
	}

	public function sanitize( $input ) {
		$old      = WP_S3_Sync::get_settings();
		$output   = array();

		$output['endpoint']       = isset( $input['endpoint'] ) ? esc_url_raw( rtrim( $input['endpoint'], '/' ) ) : '';
		$output['region']         = isset( $input['region'] ) ? sanitize_text_field( $input['region'] ) : 'us-east-1';
		$output['bucket']         = isset( $input['bucket'] ) ? sanitize_text_field( $input['bucket'] ) : '';
		$output['access_key']     = isset( $input['access_key'] ) ? sanitize_text_field( $input['access_key'] ) : '';
		$output['use_path_style']  = ! empty( $input['use_path_style'] ) ? 1 : 0;
		$output['skip_ssl_verify'] = ! empty( $input['skip_ssl_verify'] ) ? 1 : 0;
		$output['upload_mode']    = isset( $input['upload_mode'] ) && in_array( $input['upload_mode'], array( 'sync', 'offload', 'direct' ), true ) ? $input['upload_mode'] : 'sync';
		$output['delete_from_s3'] = ! empty( $input['delete_from_s3'] ) ? 1 : 0;
		$output['cdn_domain']     = isset( $input['cdn_domain'] ) ? esc_url_raw( rtrim( $input['cdn_domain'], '/' ) ) : '';
		$output['s3_prefix']      = isset( $input['s3_prefix'] ) ? trim( sanitize_text_field( $input['s3_prefix'] ), '/' ) : 'wp-content/uploads';

		if ( ! empty( $input['secret_key'] ) ) {
			$output['secret_key'] = sanitize_text_field( $input['secret_key'] );
		} else {
			$output['secret_key'] = $old['secret_key'];
		}

		return $output;
	}

	public function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		?>
		<div class="wrap">
			<h1><?php echo esc_html( get_admin_page_title() ); ?></h1>
			<form method="post" action="options.php">
				<?php
				settings_fields( 'wp_s3_sync' );
				do_settings_sections( 'wp-s3-sync' );
				?>
				<table class="form-table">
					<tr>
						<th scope="row"><?php esc_html_e( '测试连接', 'wp-s3-sync' ); ?></th>
						<td>
							<button type="button" id="wp-s3-sync-test" class="button button-secondary">
								<?php esc_html_e( '测试 S3 连接', 'wp-s3-sync' ); ?>
							</button>
							<span id="wp-s3-sync-test-result" class="wp-s3-sync-test-result"></span>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'CORS 配置', 'wp-s3-sync' ); ?></th>
						<td>
							<button type="button" id="wp-s3-sync-cors" class="button button-secondary">
								<?php esc_html_e( '自动配置 CORS（直传模式必需）', 'wp-s3-sync' ); ?>
							</button>
							<span id="wp-s3-sync-cors-result" class="wp-s3-sync-test-result"></span>
						</td>
					</tr>
				</table>
				<?php submit_button( __( '保存设置', 'wp-s3-sync' ) ); ?>
			</form>
		</div>
		<?php
	}

	public function ajax_test_connection() {
		check_ajax_referer( 'wp_s3_sync_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( __( '权限不足', 'wp-s3-sync' ) );
		}

		$client = WP_S3_Sync_S3_Client::from_settings();
		if ( ! $client ) {
			wp_send_json_error( __( '请先完成 S3 连接配置', 'wp-s3-sync' ) );
		}

		$result = $client->head_bucket();
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( esc_html( $result->get_error_message() ) );
		}

		wp_send_json_success( __( '连接成功', 'wp-s3-sync' ) );
	}

	public function ajax_setup_cors() {
		check_ajax_referer( 'wp_s3_sync_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( __( '权限不足', 'wp-s3-sync' ) );
		}

		$client = WP_S3_Sync_S3_Client::from_settings();
		if ( ! $client ) {
			wp_send_json_error( __( '请先完成 S3 连接配置', 'wp-s3-sync' ) );
		}

		$origin = site_url();
		$result = $client->put_bucket_cors( $origin );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( esc_html( $result->get_error_message() ) );
		}

		wp_send_json_success( __( 'CORS 配置成功', 'wp-s3-sync' ) );
	}

	public function admin_notices() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		if ( ! WP_S3_Sync::is_configured() ) {
			$url = admin_url( 'options-general.php?page=wp-s3-sync' );
			printf(
				'<div class="notice notice-warning"><p>%s <a href="%s">%s</a></p></div>',
				esc_html__( 'WP S3 Sync：S3 存储尚未配置。', 'wp-s3-sync' ),
				esc_url( $url ),
				esc_html__( '前往设置', 'wp-s3-sync' )
			);
		}

		$s = WP_S3_Sync::get_settings();
		if ( ! empty( $s['skip_ssl_verify'] ) && ( ! defined( 'WP_DEBUG' ) || ! WP_DEBUG ) ) {
			printf(
				'<div class="notice notice-error"><p>%s</p></div>',
				esc_html__( 'WP S3 Sync 警告：SSL 证书验证已关闭，但当前不是调试模式（WP_DEBUG 未开启）。请在生产环境中关闭此选项以防止中间人攻击。', 'wp-s3-sync' )
			);
		}

		$error = get_transient( 'wp_s3_sync_last_error' );
		if ( $error ) {
			delete_transient( 'wp_s3_sync_last_error' );
			printf(
				'<div class="notice notice-error"><p>%s %s</p></div>',
				esc_html__( 'WP S3 Sync 上传错误：', 'wp-s3-sync' ),
				esc_html( $error )
			);
		}
	}
}
