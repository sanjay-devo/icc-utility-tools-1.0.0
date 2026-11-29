<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'rest_api_init', static function() {
	register_rest_route( 'icc-utility-tools/v1', '/image-resize', array(
		'methods'             => 'POST',
		'permission_callback' => '__return_true',
		'callback'            => static function( WP_REST_Request $request ) {
			$max_bytes = 10 * 1024 * 1024;
			$max_pixels = 20000000;
			$max_dimension = 8000;
			$width = absint( $request->get_param( 'width' ) );
			$height = absint( $request->get_param( 'height' ) );
			$lock_ratio = '1' === (string) $request->get_param( 'lock_ratio' );
			$quality = max( 35, min( 95, (int) $request->get_param( 'quality' ) ) );
			$format = strtolower( sanitize_key( (string) $request->get_param( 'format' ) ) );
			$output_formats = array(
				'jpg'  => array( 'mime' => 'image/jpeg', 'function' => 'imagejpeg' ),
				'png'  => array( 'mime' => 'image/png', 'function' => 'imagepng' ),
				'webp' => array( 'mime' => 'image/webp', 'function' => 'imagewebp' ),
			);

			if ( ! isset( $output_formats[ $format ] ) ) {
				return new WP_Error( 'icc_resizer_invalid_format', 'Choose JPG, PNG or WEBP as the output format.', array( 'status' => 400 ) );
			}
			if ( $width < 1 || $height < 1 || $width > $max_dimension || $height > $max_dimension || $width > (int) ( $max_pixels / $height ) ) {
				return new WP_Error( 'icc_resizer_invalid_dimensions', 'Dimensions must be at least 1 px, no more than 8,000 px per side, and no more than 20 megapixels.', array( 'status' => 400 ) );
			}
			if ( ! function_exists( 'imagecreatefromstring' ) || ! function_exists( $output_formats[ $format ]['function'] ) ) {
				return new WP_Error( 'icc_resizer_gd_unavailable', 'Image resizing is unavailable because the server does not have the required GD support for this format.', array( 'status' => 503 ) );
			}

			$remote_addr = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : 'unknown';
			$rate_key = 'icc_img_resize_' . substr( hash( 'sha256', $remote_addr ), 0, 32 );
			$requests = (int) get_transient( $rate_key );
			if ( $requests >= 20 ) {
				return new WP_Error( 'icc_resizer_rate_limited', 'Too many resize requests. Please try again in a few minutes.', array( 'status' => 429 ) );
			}
			set_transient( $rate_key, $requests + 1, 10 * MINUTE_IN_SECONDS );

			$files = $request->get_file_params();
			$file = isset( $files['image'] ) ? $files['image'] : null;
			if ( ! is_array( $file ) || ! isset( $file['error'], $file['tmp_name'], $file['size'] ) ) {
				return new WP_Error( 'icc_resizer_missing_image', 'Choose an image to resize.', array( 'status' => 400 ) );
			}
			if ( UPLOAD_ERR_OK !== (int) $file['error'] ) {
				$message = UPLOAD_ERR_INI_SIZE === (int) $file['error'] || UPLOAD_ERR_FORM_SIZE === (int) $file['error']
					? 'The uploaded image exceeds the server upload limit.'
					: 'The image upload did not complete. Please try again.';
				return new WP_Error( 'icc_resizer_upload_error', $message, array( 'status' => 400 ) );
			}

			$tmp_name = (string) $file['tmp_name'];
			$original_bytes = (int) $file['size'];
			if ( $original_bytes < 1 || $original_bytes > $max_bytes || ! is_uploaded_file( $tmp_name ) ) {
				return new WP_Error( 'icc_resizer_invalid_upload', 'Image size must be greater than 0 and must not exceed 10 MB.', array( 'status' => 400 ) );
			}
			$image_data = file_get_contents( $tmp_name );
			if ( false === $image_data || strlen( $image_data ) > $max_bytes ) {
				return new WP_Error( 'icc_resizer_read_error', 'The uploaded image could not be read.', array( 'status' => 400 ) );
			}

			$image_info = getimagesizefromstring( $image_data );
			$allowed_mimes = array( 'image/jpeg', 'image/png', 'image/webp' );
			if ( false === $image_info || empty( $image_info['mime'] ) || ! in_array( $image_info['mime'], $allowed_mimes, true ) ) {
				return new WP_Error( 'icc_resizer_invalid_image', 'The uploaded file is not a valid JPG, PNG or WEBP image.', array( 'status' => 400 ) );
			}
			$original_width = isset( $image_info[0] ) ? (int) $image_info[0] : 0;
			$original_height = isset( $image_info[1] ) ? (int) $image_info[1] : 0;
			if ( $original_width < 1 || $original_height < 1 || $original_width > (int) ( 40000000 / $original_height ) ) {
				return new WP_Error( 'icc_resizer_source_too_large', 'The source image exceeds the safe 40 megapixel limit.', array( 'status' => 400 ) );
			}

			$image = imagecreatefromstring( $image_data );
			unset( $image_data );
			if ( false === $image ) {
				return new WP_Error( 'icc_resizer_decode_error', 'The image could not be decoded by the server.', array( 'status' => 400 ) );
			}

			if ( 'image/jpeg' === $image_info['mime'] && function_exists( 'exif_read_data' ) ) {
				$exif = @exif_read_data( $tmp_name );
				$orientation = isset( $exif['Orientation'] ) ? (int) $exif['Orientation'] : 1;
				$rotation = array( 3 => 180, 6 => -90, 8 => 90 );
				if ( isset( $rotation[ $orientation ] ) ) {
					$rotated = imagerotate( $image, $rotation[ $orientation ], 0 );
					if ( false !== $rotated ) {
						imagedestroy( $image );
						$image = $rotated;
					}
				}
			}

			$source_width = imagesx( $image );
			$source_height = imagesy( $image );
			if ( $lock_ratio ) {
				$scale = min( $width / $source_width, $height / $source_height );
				$width = max( 1, (int) round( $source_width * $scale ) );
				$height = max( 1, (int) round( $source_height * $scale ) );
			}

			$resized = imagecreatetruecolor( $width, $height );
			if ( false === $resized ) {
				imagedestroy( $image );
				return new WP_Error( 'icc_resizer_memory_error', 'The server could not allocate memory for the requested dimensions.', array( 'status' => 500 ) );
			}

			imagealphablending( $resized, false );
			imagesavealpha( $resized, true );
			$transparent = imagecolorallocatealpha( $resized, 0, 0, 0, 127 );
			imagefill( $resized, 0, 0, $transparent );
			imagecopyresampled( $resized, $image, 0, 0, 0, 0, $width, $height, $source_width, $source_height );
			imagedestroy( $image );

			if ( 'jpg' === $format ) {
				$flattened = imagecreatetruecolor( $width, $height );
				if ( false === $flattened ) {
					imagedestroy( $resized );
					return new WP_Error( 'icc_resizer_memory_error', 'The server could not prepare the JPG output.', array( 'status' => 500 ) );
				}
				$white = imagecolorallocate( $flattened, 255, 255, 255 );
				imagefill( $flattened, 0, 0, $white );
				imagecopy( $flattened, $resized, 0, 0, 0, 0, $width, $height );
				imagedestroy( $resized );
				$resized = $flattened;
			}

			$temp_path = wp_tempnam( 'icc-image-resizer' );
			if ( ! $temp_path ) {
				imagedestroy( $resized );
				return new WP_Error( 'icc_resizer_temp_error', 'The server could not prepare the resized image.', array( 'status' => 500 ) );
			}

			if ( 'jpg' === $format ) {
				imageinterlace( $resized, true );
				$written = imagejpeg( $resized, $temp_path, $quality );
			} elseif ( 'webp' === $format ) {
				$written = imagewebp( $resized, $temp_path, $quality );
			} else {
				$written = imagepng( $resized, $temp_path, 6 );
			}
			imagedestroy( $resized );

			$output_data = $written ? file_get_contents( $temp_path ) : false;
			@unlink( $temp_path );
			if ( false === $output_data || '' === $output_data ) {
				return new WP_Error( 'icc_resizer_encode_error', 'The server could not encode the image in the selected format. Please check GD support.', array( 'status' => 500 ) );
			}

			return new WP_REST_Response( array(
				'success'        => true,
				'data'           => base64_encode( $output_data ),
				'mime'           => $output_formats[ $format ]['mime'],
				'format'         => $format,
				'originalBytes'  => $original_bytes,
				'outputBytes'    => strlen( $output_data ),
				'originalWidth'  => $source_width,
				'originalHeight' => $source_height,
				'width'          => $width,
				'height'         => $height,
			), 200 );
		},
	) );
} );

add_action( 'wp_head', static function() {
	$config = array(
		'endpoint'     => rest_url( 'icc-utility-tools/v1/image-resize' ),
		'maxBytes'     => 10 * 1024 * 1024,
		'maxDimension' => 8000,
		'maxPixels'    => 20000000,
	);
	echo '<script>window.ICCImageResizer=' . wp_json_encode( $config, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT ) . ';</script>' . "\n";
}, 1 );