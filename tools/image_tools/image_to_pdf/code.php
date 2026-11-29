<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'rest_api_init', static function() {
	register_rest_route( 'icc-utility-tools/v1', '/image-to-pdf', array(
		'methods'             => 'POST',
		'permission_callback' => '__return_true',
		'callback'            => static function( WP_REST_Request $request ) {
			if ( ! class_exists( 'Imagick' ) || ! extension_loaded( 'imagick' ) ) {
				return new WP_Error( 'icc_image_pdf_imagick_missing', 'Image to PDF needs the PHP Imagick extension with PDF writing enabled on this server.', array( 'status' => 503 ) );
			}

			$files = $request->get_file_params();
			$upload = isset( $files['images'] ) ? $files['images'] : null;
			if ( ! is_array( $upload ) || ! isset( $upload['name'], $upload['tmp_name'], $upload['error'], $upload['size'] ) ) {
				return new WP_Error( 'icc_image_pdf_missing_images', 'Choose at least one image to create a PDF.', array( 'status' => 400 ) );
			}

			$names = is_array( $upload['name'] ) ? $upload['name'] : array( $upload['name'] );
			$tmp_names = is_array( $upload['tmp_name'] ) ? $upload['tmp_name'] : array( $upload['tmp_name'] );
			$errors = is_array( $upload['error'] ) ? $upload['error'] : array( $upload['error'] );
			$sizes = is_array( $upload['size'] ) ? $upload['size'] : array( $upload['size'] );
			$count = count( $names );
			if ( $count < 1 || $count > 10 ) {
				return new WP_Error( 'icc_image_pdf_count', 'Choose between 1 and 10 images.', array( 'status' => 400 ) );
			}

			$page_size = sanitize_key( (string) $request->get_param( 'page_size' ) );
			$orientation = sanitize_key( (string) $request->get_param( 'orientation' ) );
			$margin_mm = absint( $request->get_param( 'margin' ) );
			$quality = (int) $request->get_param( 'quality' );
			$quality = max( 60, min( 92, $quality ) );
			if ( ! in_array( $page_size, array( 'a4', 'letter', 'fit' ), true ) ) {
				return new WP_Error( 'icc_image_pdf_page_size', 'Choose A4, US Letter or Fit image page size.', array( 'status' => 400 ) );
			}
			if ( ! in_array( $orientation, array( 'auto', 'portrait', 'landscape' ), true ) ) {
				return new WP_Error( 'icc_image_pdf_orientation', 'Choose Auto, Portrait or Landscape orientation.', array( 'status' => 400 ) );
			}
			if ( ! in_array( $margin_mm, array( 0, 10, 20 ), true ) ) {
				return new WP_Error( 'icc_image_pdf_margin', 'Choose a supported page margin.', array( 'status' => 400 ) );
			}

			$remote_addr = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : 'unknown';
			$rate_key = 'icc_img_pdf_' . substr( hash( 'sha256', $remote_addr ), 0, 32 );
			$requests = (int) get_transient( $rate_key );
			if ( $requests >= 20 ) {
				return new WP_Error( 'icc_image_pdf_rate_limited', 'Too many PDF requests. Please try again in a few minutes.', array( 'status' => 429 ) );
			}
			set_transient( $rate_key, $requests + 1, 10 * MINUTE_IN_SECONDS );

			$total_bytes = 0;
			$validated_images = array();
			for ( $index = 0; $index < $count; $index++ ) {
				$error = isset( $errors[ $index ] ) ? (int) $errors[ $index ] : UPLOAD_ERR_NO_FILE;
				if ( UPLOAD_ERR_OK !== $error ) {
					$message = UPLOAD_ERR_INI_SIZE === $error || UPLOAD_ERR_FORM_SIZE === $error
						? 'An image exceeds the server upload limit.'
						: 'One or more image uploads did not complete.';
					return new WP_Error( 'icc_image_pdf_upload_error', $message, array( 'status' => 400 ) );
				}

				$tmp_name = isset( $tmp_names[ $index ] ) ? (string) $tmp_names[ $index ] : '';
				$file_size = isset( $sizes[ $index ] ) ? (int) $sizes[ $index ] : 0;
				if ( $file_size < 1 || $file_size > 10 * 1024 * 1024 || ! is_uploaded_file( $tmp_name ) ) {
					return new WP_Error( 'icc_image_pdf_invalid_upload', 'Each image must be greater than 0 and no larger than 10 MB.', array( 'status' => 400 ) );
				}
				$total_bytes += $file_size;
				if ( $total_bytes > 30 * 1024 * 1024 ) {
					return new WP_Error( 'icc_image_pdf_total_size', 'Combined image size must not exceed 30 MB.', array( 'status' => 400 ) );
				}

				$image_info = @getimagesize( $tmp_name );
				$allowed_mimes = array( 'image/jpeg', 'image/png', 'image/webp' );
				if ( false === $image_info || empty( $image_info['mime'] ) || ! in_array( $image_info['mime'], $allowed_mimes, true ) ) {
					return new WP_Error( 'icc_image_pdf_invalid_image', 'Only valid JPG, PNG and WEBP images are supported.', array( 'status' => 400 ) );
				}

				$width = isset( $image_info[0] ) ? (int) $image_info[0] : 0;
				$height = isset( $image_info[1] ) ? (int) $image_info[1] : 0;
				if ( $width < 1 || $height < 1 || $width > (int) ( 40000000 / $height ) ) {
					return new WP_Error( 'icc_image_pdf_dimensions', 'An image has dimensions too large to convert safely.', array( 'status' => 400 ) );
				}
				$validated_images[] = array( 'path' => $tmp_name, 'width' => $width, 'height' => $height );
			}

			$pdf = new Imagick();
			$page_orientations = array();
			try {
				foreach ( $validated_images as $validated_image ) {
					$source = new Imagick();
					$source->readImage( $validated_image['path'] );
					if ( $source->getNumberImages() > 1 ) {
						$source->setIteratorIndex( 0 );
						$first_frame = $source->getImage();
						$source->clear();
						$source = $first_frame;
					}
					if ( method_exists( $source, 'autoOrientImage' ) ) {
						$source->autoOrientImage();
					}

					$source_width = $source->getImageWidth();
					$source_height = $source->getImageHeight();
					if ( 'fit' === $page_size ) {
						$fit_scale = min( 1, 3000 / max( $source_width, $source_height ) );
						$fit_width = max( 1, (int) round( $source_width * $fit_scale ) );
						$fit_height = max( 1, (int) round( $source_height * $fit_scale ) );
						if ( 'landscape' === $orientation && $fit_height > $fit_width ) {
							$page_width = $fit_height;
							$page_height = $fit_width;
						} elseif ( 'portrait' === $orientation && $fit_width > $fit_height ) {
							$page_width = $fit_height;
							$page_height = $fit_width;
						} else {
						$page_width = $fit_width;
						$page_height = $fit_height;
					}
					} else {
						if ( 'letter' === $page_size ) {
							$page_width = 1275;
							$page_height = 1650;
						} else {
							$page_width = 1240;
							$page_height = 1754;
						}
						$use_landscape = 'landscape' === $orientation || ( 'auto' === $orientation && $source_width > $source_height );
						if ( $use_landscape && $page_width < $page_height ) {
							$temp = $page_width;
							$page_width = $page_height;
							$page_height = $temp;
						} elseif ( ! $use_landscape && $page_width > $page_height ) {
							$temp = $page_width;
							$page_width = $page_height;
							$page_height = $temp;
						}
					}

					$margin_px = (int) round( $margin_mm * 150 / 25.4 );
					if ( 'fit' === $page_size && $margin_px > 0 ) {
						$page_width += 2 * $margin_px;
						$page_height += 2 * $margin_px;
					}
					$inner_width = max( 1, $page_width - 2 * $margin_px );
					$inner_height = max( 1, $page_height - 2 * $margin_px );
					$scale = min( $inner_width / $source_width, $inner_height / $source_height );
					$image_width = max( 1, (int) round( $source_width * $scale ) );
					$image_height = max( 1, (int) round( $source_height * $scale ) );
					if ( $image_width !== $source_width || $image_height !== $source_height ) {
						$source->resizeImage( $image_width, $image_height, Imagick::FILTER_LANCZOS, 1 );
					}

					$page = new Imagick();
					$page->newImage( $page_width, $page_height, new ImagickPixel( 'white' ), 'jpeg' );
					$page->setImageUnits( Imagick::RESOLUTION_PIXELSPERINCH );
					$page->setImageResolution( 150, 150 );
					$page->setImagePage( $page_width, $page_height, 0, 0 );
					$x = (int) floor( ( $page_width - $image_width ) / 2 );
					$y = (int) floor( ( $page_height - $image_height ) / 2 );
					$page->compositeImage( $source, Imagick::COMPOSITE_OVER, $x, $y );
					$page->setImageFormat( 'pdf' );
					$page->setImageCompression( Imagick::COMPRESSION_JPEG );
					$page->setImageCompressionQuality( $quality );
					$pdf->addImage( $page );
					$page_orientations[] = $page_width >= $page_height ? 'landscape' : 'portrait';
					$source->clear();
					$page->clear();
				}

				$pdf->setImageFormat( 'pdf' );
				$pdf->setImageCompression( Imagick::COMPRESSION_JPEG );
				$pdf->setImageCompressionQuality( $quality );
				$pdf_data = $pdf->getImagesBlob();
			} catch ( Throwable $error ) {
				error_log( 'ICC Image to PDF Imagick error: ' . $error->getMessage() );
				$pdf->clear();
				return new WP_Error( 'icc_image_pdf_encode_error', 'The server could not create the PDF. Enable Imagick PDF writing in the server ImageMagick policy and try again.', array( 'status' => 503 ) );
			}
			$pdf->clear();

			if ( empty( $pdf_data ) || 0 !== strpos( $pdf_data, '%PDF-' ) ) {
				return new WP_Error( 'icc_image_pdf_invalid_output', 'The server did not create a valid PDF. Please try again.', array( 'status' => 500 ) );
			}

			return new WP_REST_Response( array(
				'success'     => true,
				'data'        => base64_encode( $pdf_data ),
				'pages'       => count( $validated_images ),
				'settings'    => array(
					'pageSize'    => $page_size,
					'orientation' => $orientation,
					'marginMm'    => $margin_mm,
					'quality'     => $quality,
				),
				'orientations' => $page_orientations,
			), 200 );
		},
	) );
} );

add_action( 'wp_head', static function() {
	$config = array(
		'endpoint' => rest_url( 'icc-utility-tools/v1/image-to-pdf' ),
		'maxBytes' => 10 * 1024 * 1024,
	);
	echo '<script>window.ICCImageToPdf=' . wp_json_encode( $config, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT ) . ';</script>' . "\n";
}, 1 );