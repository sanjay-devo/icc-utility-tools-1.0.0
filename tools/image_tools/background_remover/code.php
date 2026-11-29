<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'ICC_BG_REMOVER_API_KEY' ) ) {
	define( 'ICC_BG_REMOVER_API_KEY', 'TsegyPYhPPHdXWAvEreuy4mR' );
}

add_action( 'admin_menu', static function() {
	add_options_page(
		'Background Remover API',
		'Background Remover API',
		'manage_options',
		'icc-bg-remover-settings',
		static function() {
			if ( ! current_user_can( 'manage_options' ) ) {
				return;
			}
			$configured = '' !== (string) get_option( 'icc_bg_remover_api_key', '' ) || ( defined( 'ICC_BG_REMOVER_API_KEY' ) && '' !== ICC_BG_REMOVER_API_KEY );
			?>
			<div class="wrap">
				<h1>Background Remover API</h1>
				<p><?php echo $configured ? 'An API key is configured. Enter a new key to replace it, or remove the saved key.' : 'Add the API key here. It is stored server-side and never sent to visitors.'; ?></p>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="icc_bg_remover_save_key">
					<?php wp_nonce_field( 'icc_bg_remover_save_key' ); ?>
					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><label for="icc-bg-remover-api-key">API key</label></th>
							<td><input id="icc-bg-remover-api-key" name="api_key" type="password" class="regular-text" value="" autocomplete="new-password" spellcheck="false"><p class="description">The saved key is never displayed. Leave blank to keep it unchanged.</p></td>
						</tr>
					</table>
					<p><label><input type="checkbox" name="remove_api_key" value="1"> Remove the saved API key</label></p>
					<?php submit_button( 'Save API key' ); ?>
				</form>
			</div>
			<?php
		}
	);
} );

add_action( 'admin_post_icc_bg_remover_save_key', static function() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You do not have permission to change this setting.', 'icc-utility-tools' ) );
	}
	check_admin_referer( 'icc_bg_remover_save_key' );
	if ( ! empty( $_POST['remove_api_key'] ) ) {
		delete_option( 'icc_bg_remover_api_key' );
	} elseif ( isset( $_POST['api_key'] ) ) {
		$key = trim( sanitize_text_field( wp_unslash( $_POST['api_key'] ) ) );
		if ( '' !== $key ) {
			update_option( 'icc_bg_remover_api_key', $key, false );
		}
	}
	wp_safe_redirect( add_query_arg( 'updated', '1', admin_url( 'options-general.php?page=icc-bg-remover-settings' ) ) );
	exit;
} );

add_action( 'rest_api_init', static function() {
	register_rest_route( 'icc-utility-tools/v1', '/remove-background', array(
		'methods'             => 'POST',
		'permission_callback' => '__return_true',
		'callback'            => static function( WP_REST_Request $request ) {
			$api_key = (string) get_option( 'icc_bg_remover_api_key', '' );
			if ( '' === trim( $api_key ) && defined( 'ICC_BG_REMOVER_API_KEY' ) ) {
				$api_key = (string) ICC_BG_REMOVER_API_KEY;
			}
			$api_key = trim( $api_key );
			if ( '' === $api_key ) {
				return new WP_Error( 'icc_bg_api_key_missing', 'Background Remover API key is not configured. Add it under WordPress Settings → Background Remover API.', array( 'status' => 503 ) );
			}

			$remote_addr = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : 'unknown';
			$rate_key = 'icc_bg_remove_' . substr( hash( 'sha256', $remote_addr ), 0, 32 );
			$requests = (int) get_transient( $rate_key );
			if ( $requests >= 8 ) {
				return new WP_Error( 'icc_bg_rate_limited', 'Too many background removal requests. Please try again in a few minutes.', array( 'status' => 429 ) );
			}

			$files = $request->get_file_params();
			$file = isset( $files['image'] ) ? $files['image'] : null;
			if ( ! is_array( $file ) || ! isset( $file['error'], $file['tmp_name'], $file['size'] ) ) {
				return new WP_Error( 'icc_bg_missing_image', 'Choose an image to remove its background.', array( 'status' => 400 ) );
			}
			if ( UPLOAD_ERR_OK !== (int) $file['error'] ) {
				return new WP_Error( 'icc_bg_upload_error', 'The image upload did not complete. Please try again.', array( 'status' => 400 ) );
			}

			$tmp_name = (string) $file['tmp_name'];
			$file_size = (int) $file['size'];
			if ( $file_size < 1 || $file_size > 10 * 1024 * 1024 || ! is_uploaded_file( $tmp_name ) ) {
				return new WP_Error( 'icc_bg_invalid_size', 'Image size must be greater than 0 and must not exceed 10 MB.', array( 'status' => 400 ) );
			}
			$image_info = @getimagesize( $tmp_name );
			$allowed_mimes = array( 'image/jpeg', 'image/png', 'image/webp' );
			if ( false === $image_info || empty( $image_info['mime'] ) || ! in_array( $image_info['mime'], $allowed_mimes, true ) ) {
				return new WP_Error( 'icc_bg_invalid_image', 'Choose a valid JPG, PNG or WEBP image.', array( 'status' => 400 ) );
			}
			$width = isset( $image_info[0] ) ? (int) $image_info[0] : 0;
			$height = isset( $image_info[1] ) ? (int) $image_info[1] : 0;
			if ( $width < 1 || $height < 1 || $width > (int) ( 40000000 / $height ) ) {
				return new WP_Error( 'icc_bg_image_too_large', 'Image dimensions exceed the safe 40 megapixel limit.', array( 'status' => 400 ) );
			}

			$image_data = file_get_contents( $tmp_name );
			if ( false === $image_data || strlen( $image_data ) > 10 * 1024 * 1024 ) {
				return new WP_Error( 'icc_bg_read_error', 'The uploaded image could not be read.', array( 'status' => 400 ) );
			}

			$filename = isset( $file['name'] ) ? sanitize_file_name( (string) $file['name'] ) : 'image';
			$filename = str_replace( '"', '_', $filename );
			$boundary = 'icc-bg-' . wp_generate_password( 24, false, false );
			$body = '--' . $boundary . "\r\n";
			$body .= 'Content-Disposition: form-data; name="image_file"; filename="' . $filename . '"' . "\r\n";
			$body .= 'Content-Type: ' . $image_info['mime'] . "\r\n\r\n";
			$body .= $image_data . "\r\n";
			unset( $image_data );
			$fields = array( 'size' => 'auto', 'format' => 'png', 'channels' => 'rgba' );
			foreach ( $fields as $field_name => $field_value ) {
				$body .= '--' . $boundary . "\r\n";
				$body .= 'Content-Disposition: form-data; name="' . $field_name . '"' . "\r\n\r\n";
				$body .= $field_value . "\r\n";
			}
			$body .= '--' . $boundary . "--\r\n";

			set_transient( $rate_key, $requests + 1, 10 * MINUTE_IN_SECONDS );
			$response = wp_remote_post( 'https://api.remove.bg/v1.0/removebg', array(
				'timeout'             => 90,
				'redirection'         => 0,
				'limit_response_size' => 25 * 1024 * 1024,
				'headers'             => array(
					'X-Api-Key'    => $api_key,
					'Content-Type' => 'multipart/form-data; boundary=' . $boundary,
					'Accept'       => 'image/png, application/json',
				),
				'body'                => $body,
			) );
			unset( $body );
			if ( is_wp_error( $response ) ) {
				return new WP_Error( 'icc_bg_provider_connection', 'Could not connect to the background removal service. Please try again.', array( 'status' => 502 ) );
			}

			$status_code = (int) wp_remote_retrieve_response_code( $response );
			$output = wp_remote_retrieve_body( $response );
			$content_type = strtolower( (string) wp_remote_retrieve_header( $response, 'content-type' ) );
			if ( 200 !== $status_code || false === strpos( $content_type, 'image/png' ) || '' === $output ) {
				$provider_message = '';
				$error_data = json_decode( $output, true );
				if ( isset( $error_data['errors'][0]['title'] ) ) {
					$provider_message = sanitize_text_field( $error_data['errors'][0]['title'] );
				} elseif ( isset( $error_data['errors'][0]['detail'] ) ) {
					$provider_message = sanitize_text_field( $error_data['errors'][0]['detail'] );
				}
				if ( 401 === $status_code || 403 === $status_code ) {
					$provider_message = 'The API key is invalid or does not have permission. Check it in WordPress Settings → Background Remover API.';
				}
				if ( 402 === $status_code ) {
					$provider_message = 'The background removal API account has no remaining credits.';
				}
				return new WP_Error( 'icc_bg_provider_error', $provider_message ? $provider_message : 'The background removal service returned an error. Please try again.', array( 'status' => $status_code >= 400 && $status_code < 600 ? $status_code : 502 ) );
			}

			return new WP_REST_Response( array(
				'success' => true,
				'data'    => base64_encode( $output ),
			), 200 );
		},
	) );
} );

add_action( 'wp_head', static function() {
	$config = array(
		'endpoint' => rest_url( 'icc-utility-tools/v1/remove-background' ),
		'maxBytes' => 10 * 1024 * 1024,
	);
	echo '<script>window.ICCBackgroundRemover=' . wp_json_encode( $config, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT ) . ';</script>' . "\n";
}, 1 );