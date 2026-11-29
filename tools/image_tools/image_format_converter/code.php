<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'rest_api_init', static function() {
	register_rest_route( 'icc-utility-tools/v1', '/image-convert', array(
		'methods'             => 'POST',
		'permission_callback' => '__return_true',
		'callback'            => static function( WP_REST_Request $request ) {
			$max_bytes = 10 * 1024 * 1024;
			$max_pixels = 40000000;
			$format = strtolower( (string) $request->get_param( 'format' ) );
			$output_formats = array(
				'png'  => array( 'mime' => 'image/png', 'function' => 'imagepng' ),
				'jpg'  => array( 'mime' => 'image/jpeg', 'function' => 'imagejpeg' ),
				'webp' => array( 'mime' => 'image/webp', 'function' => 'imagewebp' ),
			);

			if ( ! isset( $output_formats[ $format ] ) ) {
				return new WP_Error( 'icc_invalid_format', 'Choose PNG, JPG or WEBP as the output format.', array( 'status' => 400 ) );
			}

			if ( ! function_exists( 'imagecreatefromstring' ) || ! function_exists( $output_formats[ $format ]['function'] ) ) {
				return new WP_Error( 'icc_gd_unavailable', 'Image conversion is unavailable because the server does not have the required GD image support.', array( 'status' => 503 ) );
			}

			$remote_addr = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : 'unknown';
			$rate_key = 'icc_ifc_' . substr( hash( 'sha256', $remote_addr ), 0, 32 );
			$requests = (int) get_transient( $rate_key );
			if ( $requests >= 20 ) {
				return new WP_Error( 'icc_rate_limited', 'Too many conversion requests. Please try again in a few minutes.', array( 'status' => 429 ) );
			}
			set_transient( $rate_key, $requests + 1, 10 * MINUTE_IN_SECONDS );

			$files = $request->get_file_params();
			$file = isset( $files['image'] ) ? $files['image'] : null;
			if ( ! is_array( $file ) || ! isset( $file['error'], $file['tmp_name'], $file['size'] ) ) {
				return new WP_Error( 'icc_missing_image', 'Choose an image to convert.', array( 'status' => 400 ) );
			}

			if ( UPLOAD_ERR_OK !== (int) $file['error'] ) {
				$message = UPLOAD_ERR_INI_SIZE === (int) $file['error'] || UPLOAD_ERR_FORM_SIZE === (int) $file['error']
					? 'The uploaded image exceeds the server upload limit.'
					: 'The image upload did not complete. Please try again.';
				return new WP_Error( 'icc_upload_error', $message, array( 'status' => 400 ) );
			}

			$tmp_name = (string) $file['tmp_name'];
			$file_size = (int) $file['size'];
			if ( $file_size < 1 || $file_size > $max_bytes || ! is_uploaded_file( $tmp_name ) ) {
				return new WP_Error( 'icc_invalid_upload', 'Image size must be greater than 0 and must not exceed 10 MB.', array( 'status' => 400 ) );
			}

			$image_data = file_get_contents( $tmp_name );
			if ( false === $image_data || strlen( $image_data ) > $max_bytes ) {
				return new WP_Error( 'icc_read_error', 'The uploaded image could not be read.', array( 'status' => 400 ) );
			}

			$image_info = getimagesizefromstring( $image_data );
			$allowed_mimes = array( 'image/jpeg', 'image/png', 'image/webp', 'image/gif', 'image/bmp', 'image/x-ms-bmp' );
			if ( false === $image_info || empty( $image_info['mime'] ) || ! in_array( $image_info['mime'], $allowed_mimes, true ) ) {
				return new WP_Error( 'icc_invalid_image', 'The uploaded file is not a supported JPG, PNG, WEBP, GIF or BMP image.', array( 'status' => 400 ) );
			}

			$width = isset( $image_info[0] ) ? (int) $image_info[0] : 0;
			$height = isset( $image_info[1] ) ? (int) $image_info[1] : 0;
			if ( $width < 1 || $height < 1 || $width > (int) ( $max_pixels / $height ) ) {
				return new WP_Error( 'icc_image_too_large', 'The image dimensions are too large to convert safely.', array( 'status' => 400 ) );
			}

			$image = imagecreatefromstring( $image_data );
			unset( $image_data );
			if ( false === $image ) {
				return new WP_Error( 'icc_decode_error', 'The image could not be decoded by the server.', array( 'status' => 400 ) );
			}

			$temp_path = wp_tempnam( 'icc-image-converter' );
			if ( ! $temp_path ) {
				imagedestroy( $image );
				return new WP_Error( 'icc_temp_file_error', 'The server could not prepare the converted image.', array( 'status' => 500 ) );
			}

			if ( 'jpg' === $format ) {
				$flattened = imagecreatetruecolor( $width, $height );
				if ( false === $flattened ) {
					imagedestroy( $image );
					@unlink( $temp_path );
					return new WP_Error( 'icc_memory_error', 'The server could not prepare the converted image.', array( 'status' => 500 ) );
				}
				$white = imagecolorallocate( $flattened, 255, 255, 255 );
				imagefill( $flattened, 0, 0, $white );
				imagecopy( $flattened, $image, 0, 0, 0, 0, $width, $height );
				imagedestroy( $image );
				$image = $flattened;
			} else {
				imagealphablending( $image, false );
				imagesavealpha( $image, true );
			}

			if ( 'jpg' === $format ) {
				$written = imagejpeg( $image, $temp_path, 90 );
			} elseif ( 'webp' === $format ) {
				$written = imagewebp( $image, $temp_path, 85 );
			} else {
				$written = imagepng( $image, $temp_path, 6 );
			}
			imagedestroy( $image );

			$converted_data = $written ? file_get_contents( $temp_path ) : false;
			@unlink( $temp_path );
			if ( false === $converted_data || '' === $converted_data ) {
				return new WP_Error( 'icc_encode_error', 'The server could not encode the image in the selected format.', array( 'status' => 500 ) );
			}

			return new WP_REST_Response( array(
				'success' => true,
				'data'    => base64_encode( $converted_data ),
				'mime'    => $output_formats[ $format ]['mime'],
			), 200 );
		},
	) );
} );

add_action( 'wp_head', static function() {
	$config = array(
		'endpoint' => rest_url( 'icc-utility-tools/v1/image-convert' ),
		'maxBytes' => 10 * 1024 * 1024,
	);
	echo '<script>window.ICCImageConverter=' . wp_json_encode( $config, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT ) . ';</script>' . "\n";
}, 1 );