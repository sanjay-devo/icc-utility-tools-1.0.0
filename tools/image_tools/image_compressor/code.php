<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'rest_api_init', static function() {
	register_rest_route( 'icc-utility-tools/v1', '/image-compress', array(
		'methods'             => 'POST',
		'permission_callback' => '__return_true',
		'callback'            => static function( WP_REST_Request $request ) {
			$max_bytes = 10 * 1024 * 1024;
			$max_pixels = 40000000;
			$quality = (int) $request->get_param( 'quality' );
			$quality = max( 35, min( 85, $quality ) );
			$max_dimension = absint( $request->get_param( 'max_dimension' ) );
			$format = strtolower( sanitize_key( (string) $request->get_param( 'format' ) ) );
			$output_formats = array(
				'jpg'  => array( 'mime' => 'image/jpeg', 'function' => 'imagejpeg' ),
				'png'  => array( 'mime' => 'image/png', 'function' => 'imagepng' ),
				'webp' => array( 'mime' => 'image/webp', 'function' => 'imagewebp' ),
			);

			if ( ! isset( $output_formats[ $format ] ) ) {
				return new WP_Error( 'icc_compressor_invalid_format', 'Choose JPG, PNG or WEBP as the output format.', array( 'status' => 400 ) );
			}
			if ( ! in_array( $max_dimension, array( 0, 1280, 1920 ), true ) ) {
				return new WP_Error( 'icc_compressor_invalid_dimensions', 'Choose a supported maximum image dimension.', array( 'status' => 400 ) );
			}
			if ( ! function_exists( 'imagecreatefromstring' ) || ! function_exists( $output_formats[ $format ]['function'] ) ) {
				return new WP_Error( 'icc_compressor_gd_unavailable', 'Image compression is unavailable because the server does not have the required GD image support.', array( 'status' => 503 ) );
			}

			$remote_addr = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : 'unknown';
			$rate_key = 'icc_img_comp_' . substr( hash( 'sha256', $remote_addr ), 0, 32 );
			$requests = (int) get_transient( $rate_key );
			if ( $requests >= 20 ) {
				return new WP_Error( 'icc_compressor_rate_limited', 'Too many compression requests. Please try again in a few minutes.', array( 'status' => 429 ) );
			}
			set_transient( $rate_key, $requests + 1, 10 * MINUTE_IN_SECONDS );

			$files = $request->get_file_params();
			$file = isset( $files['image'] ) ? $files['image'] : null;
			if ( ! is_array( $file ) || ! isset( $file['error'], $file['tmp_name'], $file['size'] ) ) {
				return new WP_Error( 'icc_compressor_missing_image', 'Choose an image to compress.', array( 'status' => 400 ) );
			}
			if ( UPLOAD_ERR_OK !== (int) $file['error'] ) {
				$message = UPLOAD_ERR_INI_SIZE === (int) $file['error'] || UPLOAD_ERR_FORM_SIZE === (int) $file['error']
					? 'The uploaded image exceeds the server upload limit.'
					: 'The image upload did not complete. Please try again.';
				return new WP_Error( 'icc_compressor_upload_error', $message, array( 'status' => 400 ) );
			}

			$tmp_name = (string) $file['tmp_name'];
			$original_bytes = (int) $file['size'];
			if ( $original_bytes < 1 || $original_bytes > $max_bytes || ! is_uploaded_file( $tmp_name ) ) {
				return new WP_Error( 'icc_compressor_invalid_upload', 'Image size must be greater than 0 and must not exceed 10 MB.', array( 'status' => 400 ) );
			}

			$image_data = file_get_contents( $tmp_name );
			if ( false === $image_data || strlen( $image_data ) > $max_bytes ) {
				return new WP_Error( 'icc_compressor_read_error', 'The uploaded image could not be read.', array( 'status' => 400 ) );
			}

			$image_info = getimagesizefromstring( $image_data );
			$allowed_mimes = array( 'image/jpeg', 'image/png', 'image/webp' );
			if ( false === $image_info || empty( $image_info['mime'] ) || ! in_array( $image_info['mime'], $allowed_mimes, true ) ) {
				return new WP_Error( 'icc_compressor_invalid_image', 'The uploaded file is not a supported JPG, PNG or WEBP image.', array( 'status' => 400 ) );
			}

			$width = isset( $image_info[0] ) ? (int) $image_info[0] : 0;
			$height = isset( $image_info[1] ) ? (int) $image_info[1] : 0;
			if ( $width < 1 || $height < 1 || $width > (int) ( $max_pixels / $height ) ) {
				return new WP_Error( 'icc_compressor_image_too_large', 'The image dimensions are too large to compress safely.', array( 'status' => 400 ) );
			}
			$original_width = $width;
			$original_height = $height;

			$image = imagecreatefromstring( $image_data );
			unset( $image_data );
			if ( false === $image ) {
				return new WP_Error( 'icc_compressor_decode_error', 'The image could not be decoded by the server.', array( 'status' => 400 ) );
			}

			if ( $max_dimension > 0 && max( $width, $height ) > $max_dimension ) {
				$scale = $max_dimension / max( $width, $height );
				$width = max( 1, (int) round( $width * $scale ) );
				$height = max( 1, (int) round( $height * $scale ) );
				$resized = imagecreatetruecolor( $width, $height );
				if ( false === $resized ) {
					imagedestroy( $image );
					return new WP_Error( 'icc_compressor_resize_error', 'The server could not resize this image.', array( 'status' => 500 ) );
				}
				imagealphablending( $resized, false );
				imagesavealpha( $resized, true );
				$transparent = imagecolorallocatealpha( $resized, 0, 0, 0, 127 );
				imagefill( $resized, 0, 0, $transparent );
				imagecopyresampled( $resized, $image, 0, 0, 0, 0, $width, $height, $original_width, $original_height );
				imagedestroy( $image );
				$image = $resized;
			}

			$temp_path = wp_tempnam( 'icc-image-compressor' );
			if ( ! $temp_path ) {
				imagedestroy( $image );
				return new WP_Error( 'icc_compressor_temp_error', 'The server could not prepare the compressed image.', array( 'status' => 500 ) );
			}

			if ( 'jpg' === $format ) {
				$flattened = imagecreatetruecolor( $width, $height );
				if ( false === $flattened ) {
					imagedestroy( $image );
					@unlink( $temp_path );
					return new WP_Error( 'icc_compressor_memory_error', 'The server could not prepare the compressed image.', array( 'status' => 500 ) );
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
				imageinterlace( $image, true );
				$written = imagejpeg( $image, $temp_path, $quality );
			} elseif ( 'webp' === $format ) {
				$written = imagewebp( $image, $temp_path, $quality );
			} else {
				$png_compression = (int) round( 9 - ( $quality / 100 * 9 ) );
				$written = imagepng( $image, $temp_path, $png_compression );
			}
			imagedestroy( $image );

			$compressed_data = $written ? file_get_contents( $temp_path ) : false;
			@unlink( $temp_path );
			if ( false === $compressed_data || '' === $compressed_data ) {
				return new WP_Error( 'icc_compressor_encode_error', 'The server could not compress the image in the selected format. Please check that GD supports this format.', array( 'status' => 500 ) );
			}

			return new WP_REST_Response( array(
				'success'         => true,
				'data'            => base64_encode( $compressed_data ),
				'mime'            => $output_formats[ $format ]['mime'],
				'format'          => $format,
				'originalBytes'   => $original_bytes,
				'compressedBytes' => strlen( $compressed_data ),
				'originalWidth'   => $original_width,
				'originalHeight'  => $original_height,
				'outputWidth'     => $width,
				'outputHeight'    => $height,
			), 200 );
		},
	) );
} );

add_action( 'wp_head', static function() {
	$config = array(
		'endpoint' => rest_url( 'icc-utility-tools/v1/image-compress' ),
		'maxBytes' => 10 * 1024 * 1024,
	);
	echo '<script>window.ICCImageCompressor=' . wp_json_encode( $config, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT ) . ';</script>' . "\n";
}, 1 );