<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'rest_api_init', static function() {
	register_rest_route( 'icc-utility-tools/v1', '/pdf-to-image', array(
		'methods'             => 'POST',
		'permission_callback' => '__return_true',
		'callback'            => static function( WP_REST_Request $request ) {
			if ( ! class_exists( 'Imagick' ) || ! extension_loaded( 'imagick' ) ) {
				return new WP_Error( 'icc_pdf_image_imagick_missing', 'PDF to Image requires the PHP Imagick extension with PDF/Ghostscript support enabled on this server.', array( 'status' => 503 ) );
			}

			$mode = sanitize_key( (string) $request->get_param( 'mode' ) );
			if ( ! in_array( $mode, array( 'inspect', 'convert' ), true ) ) {
				return new WP_Error( 'icc_pdf_image_invalid_mode', 'Choose a valid PDF action.', array( 'status' => 400 ) );
			}

			$files = $request->get_file_params();
			$file = isset( $files['pdf'] ) ? $files['pdf'] : null;
			if ( ! is_array( $file ) || ! isset( $file['error'], $file['tmp_name'], $file['size'] ) ) {
				return new WP_Error( 'icc_pdf_image_missing_file', 'Choose a PDF file.', array( 'status' => 400 ) );
			}
			if ( UPLOAD_ERR_OK !== (int) $file['error'] ) {
				$message = UPLOAD_ERR_INI_SIZE === (int) $file['error'] || UPLOAD_ERR_FORM_SIZE === (int) $file['error']
					? 'The PDF exceeds the server upload limit.'
					: 'The PDF upload did not complete. Please try again.';
				return new WP_Error( 'icc_pdf_image_upload_error', $message, array( 'status' => 400 ) );
			}

			$tmp_name = (string) $file['tmp_name'];
			$file_size = (int) $file['size'];
			if ( $file_size < 1 || $file_size > 20 * 1024 * 1024 || ! is_uploaded_file( $tmp_name ) ) {
				return new WP_Error( 'icc_pdf_image_invalid_file', 'PDF size must be greater than 0 and must not exceed 20 MB.', array( 'status' => 400 ) );
			}
			$signature = file_get_contents( $tmp_name, false, null, 0, 5 );
			if ( '%PDF-' !== $signature ) {
				return new WP_Error( 'icc_pdf_image_invalid_pdf', 'The selected file is not a valid PDF.', array( 'status' => 400 ) );
			}

			$remote_addr = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : 'unknown';
			$rate_key = 'icc_pdf_img_' . substr( hash( 'sha256', $remote_addr ), 0, 32 );
			$requests = (int) get_transient( $rate_key );
			if ( $requests >= 20 ) {
				return new WP_Error( 'icc_pdf_image_rate_limited', 'Too many PDF requests. Please try again in a few minutes.', array( 'status' => 429 ) );
			}
			set_transient( $rate_key, $requests + 1, 10 * MINUTE_IN_SECONDS );

			$command_page_count = 0;
			if ( function_exists( 'exec' ) && function_exists( 'escapeshellarg' ) ) {
				$command_output = array();
				$command_status = 1;
				@exec( 'pdfinfo ' . escapeshellarg( $tmp_name ) . ' 2>/dev/null', $command_output, $command_status );
				if ( 0 === $command_status && preg_match( '/^Pages:\s*(\d+)\s*$/mi', implode( "\n", $command_output ), $matches ) ) {
					$command_page_count = (int) $matches[1];
				}

				if ( ! $command_page_count ) {
					$pdf_path = str_replace( array( '\\', '(', ')' ), array( '\\\\', '\\(', '\\)' ), $tmp_name );
					$postscript = '(' . $pdf_path . ') (r) file runpdfbegin pdfpagecount = quit';
					$command_output = array();
					$command_status = 1;
					@exec( 'gs -q -dSAFER -dNODISPLAY -dBATCH -dNOPAUSE -c ' . escapeshellarg( $postscript ) . ' 2>/dev/null', $command_output, $command_status );
					if ( 0 === $command_status && preg_match( '/(?:^|\s)(\d+)\s*$/', implode( "\n", $command_output ), $matches ) ) {
						$command_page_count = (int) $matches[1];
					}
				}
			}

			$imagick_page_count = 0;
			try {
				$probe = new Imagick();
				$probe->pingImage( $tmp_name );
				$imagick_page_count = (int) $probe->getNumberImages();
				$probe->clear();

				if ( ! $command_page_count && $imagick_page_count <= 1 ) {
					$probe = new Imagick();
					$probe->setResolution( 8, 8 );
					$probe->readImage( $tmp_name );
					$imagick_page_count = max( $imagick_page_count, (int) $probe->getNumberImages() );
					$probe->clear();
				}
			} catch ( Throwable $error ) {
				if ( isset( $probe ) && $probe instanceof Imagick ) {
					$probe->clear();
				}
				if ( ! $command_page_count && ! $imagick_page_count ) {
					return new WP_Error( 'icc_pdf_image_inspect_error', 'The PDF could not be read. The server may not have Ghostscript PDF support enabled.', array( 'status' => 422 ) );
				}
				error_log( 'ICC PDF to Image Imagick page-count check: ' . $error->getMessage() );
			}

			$pdf_data = file_get_contents( $tmp_name );
			if ( false !== $pdf_data && preg_match_all( '~\/Type\s*\/Page\b~', $pdf_data, $page_objects ) ) {
				$page_counts[] = count( $page_objects[0] );
			}
			unset( $pdf_data );
			$page_object_count = false === $pdf_data ? 0 : count( $page_objects[0] );
			$page_count = $command_page_count ? $command_page_count : ( $imagick_page_count > 1 ? $imagick_page_count : ( $page_object_count ? $page_object_count : $imagick_page_count ) );
			if ( ! $command_page_count && ! $page_object_count && $imagick_page_count <= 1 ) {
				return new WP_Error( 'icc_pdf_image_page_count_unverified', 'This server only detected the first PDF frame and could not verify the total page count. Enable pdfinfo or Ghostscript and try again.', array( 'status' => 503 ) );
			}
			if ( ! $page_count ) {
				return new WP_Error( 'icc_pdf_image_page_count_error', 'Could not reliably determine the PDF page count on this server.', array( 'status' => 422 ) );
			}

			if ( $page_count < 1 || $page_count > 500 ) {
				return new WP_Error( 'icc_pdf_image_page_count', 'This PDF has an unsupported page count.', array( 'status' => 400 ) );
			}
			if ( 'inspect' === $mode ) {
				return new WP_REST_Response( array( 'success' => true, 'pages' => $page_count ), 200 );
			}

			$start_page = absint( $request->get_param( 'start_page' ) );
			$end_page = absint( $request->get_param( 'end_page' ) );
			$format = strtolower( sanitize_key( (string) $request->get_param( 'format' ) ) );
			$dpi = absint( $request->get_param( 'dpi' ) );
			$quality = max( 45, min( 95, (int) $request->get_param( 'quality' ) ) );
			$formats = array(
				'png'  => array( 'imagick' => 'png', 'mime' => 'image/png' ),
				'jpg'  => array( 'imagick' => 'jpeg', 'mime' => 'image/jpeg' ),
				'webp' => array( 'imagick' => 'webp', 'mime' => 'image/webp' ),
			);
			if ( ! isset( $formats[ $format ] ) || ! in_array( $dpi, array( 96, 150, 200 ), true ) ) {
				return new WP_Error( 'icc_pdf_image_invalid_settings', 'Choose a supported image format and resolution.', array( 'status' => 400 ) );
			}
			if ( $start_page < 1 || $end_page < $start_page || $end_page > $page_count || $end_page - $start_page + 1 > 10 ) {
				return new WP_Error( 'icc_pdf_image_invalid_range', 'Choose a valid page range of up to 10 pages.', array( 'status' => 400 ) );
			}
			if ( ! Imagick::queryFormats( strtoupper( $formats[ $format ]['imagick'] ) ) ) {
				return new WP_Error( 'icc_pdf_image_format_unavailable', 'The server cannot create the selected image format.', array( 'status' => 503 ) );
			}

			$images = array();
			$page_files = array();
			$total_output_bytes = 0;
			$temp_dir = trailingslashit( get_temp_dir() ) . 'icc-pdf-images-' . wp_generate_password( 12, false, false );
			$zip_path = wp_tempnam( 'icc-pdf-images-zip' );
			if ( ! wp_mkdir_p( $temp_dir ) || ! $zip_path ) {
				if ( $zip_path ) {
					@unlink( $zip_path );
				}
				return new WP_Error( 'icc_pdf_image_temp_error', 'The server could not prepare temporary files for the converted images.', array( 'status' => 500 ) );
			}
			$pdf_name = isset( $file['name'] ) ? sanitize_file_name( (string) $file['name'] ) : 'document.pdf';
			$archive_base = sanitize_file_name( pathinfo( $pdf_name, PATHINFO_FILENAME ) );
			if ( '' === $archive_base ) {
				$archive_base = 'converted-images';
			}
			$cleanup = static function() use ( &$page_files, $temp_dir, $zip_path ) {
				foreach ( $page_files as $path ) {
					@unlink( $path );
				}
				@rmdir( $temp_dir );
				@unlink( $zip_path );
			};
			try {
				for ( $page_number = $start_page; $page_number <= $end_page; $page_number++ ) {
					$page_image = new Imagick();
					$page_image->setResolution( $dpi, $dpi );
					$page_image->readImage( $tmp_name . '[' . ( $page_number - 1 ) . ']' );
					$page_image->setIteratorIndex( 0 );
					$page_image->setImageBackgroundColor( new ImagickPixel( 'white' ) );
					$flattened = $page_image->mergeImageLayers( Imagick::LAYERMETHOD_FLATTEN );
					$page_image->clear();
					$page_image = $flattened;

					$width = $page_image->getImageWidth();
					$height = $page_image->getImageHeight();
					if ( $width < 1 || $height < 1 || $width > (int) ( 20000000 / $height ) ) {
						$page_image->clear();
						throw new RuntimeException( 'A rendered page exceeds the 20 megapixel limit. Choose a lower resolution.' );
					}

					$page_image->setImageFormat( $formats[ $format ]['imagick'] );
					if ( 'png' === $format ) {
						$page_image->setOption( 'png:compression-level', '6' );
					} else {
						$page_image->setImageCompression( 'jpg' === $format ? Imagick::COMPRESSION_JPEG : Imagick::COMPRESSION_UNDEFINED );
						$page_image->setImageCompressionQuality( $quality );
					}

					$image_data = $page_image->getImageBlob();
					$page_image->clear();
					if ( empty( $image_data ) ) {
						throw new RuntimeException( 'The server could not encode page ' . $page_number . '.' );
					}
					$total_output_bytes += strlen( $image_data );
					if ( $total_output_bytes > 20 * 1024 * 1024 ) {
						throw new RuntimeException( 'The selected pages produce too much image data. Choose fewer pages or a lower resolution.' );
					}
					$entry_name = sprintf( '%s-page-%03d.%s', $archive_base, $page_number, $format );
					$page_path = trailingslashit( $temp_dir ) . $entry_name;
					if ( false === file_put_contents( $page_path, $image_data ) ) {
						throw new RuntimeException( 'The server could not prepare page ' . $page_number . ' for the ZIP archive.' );
					}
					$page_files[] = $page_path;
					$images[] = array(
						'page'   => $page_number,
						'format' => $format,
						'mime'   => $formats[ $format ]['mime'],
						'width'  => $width,
						'height' => $height,
						'bytes'  => strlen( $image_data ),
						'data'   => base64_encode( $image_data ),
					);
				}
			} catch ( Throwable $error ) {
				if ( isset( $page_image ) && $page_image instanceof Imagick ) {
					$page_image->clear();
				}
				if ( isset( $flattened ) && $flattened instanceof Imagick ) {
					$flattened->clear();
				}
				$cleanup();
				error_log( 'ICC PDF to Image error: ' . $error->getMessage() );
				return new WP_Error( 'icc_pdf_image_convert_error', $error->getMessage(), array( 'status' => 422 ) );
			}

			$zip_created = false;
			if ( class_exists( 'ZipArchive' ) ) {
				$zip_archive = new ZipArchive();
				if ( true === $zip_archive->open( $zip_path, ZipArchive::OVERWRITE ) ) {
					$zip_created = true;
					foreach ( $page_files as $page_path ) {
						if ( ! $zip_archive->addFile( $page_path, basename( $page_path ) ) ) {
							$zip_created = false;
							break;
						}
					}
					if ( ! $zip_archive->close() ) {
						$zip_created = false;
					}
				}
			}
			if ( ! $zip_created && file_exists( ABSPATH . 'wp-admin/includes/class-pclzip.php' ) ) {
				@unlink( $zip_path );
				require_once ABSPATH . 'wp-admin/includes/class-pclzip.php';
				$zip_archive = new PclZip( $zip_path );
				$zip_created = 0 !== $zip_archive->create( $page_files, PCLZIP_OPT_REMOVE_PATH, $temp_dir );
			}
			if ( ! $zip_created ) {
				$cleanup();
				return new WP_Error( 'icc_pdf_image_zip_error', 'The server could not create a ZIP archive. Enable PHP ZipArchive or WordPress PclZip support.', array( 'status' => 503 ) );
			}
			$zip_data = file_get_contents( $zip_path );
			if ( false === $zip_data || 0 !== strpos( $zip_data, "PK\x03\x04" ) ) {
				$cleanup();
				return new WP_Error( 'icc_pdf_image_zip_invalid', 'The server did not create a valid ZIP file.', array( 'status' => 500 ) );
			}
			$cleanup();

			return new WP_REST_Response( array(
				'success'     => true,
				'images'      => $images,
				'archiveName' => $archive_base . '.zip',
				'zip'         => base64_encode( $zip_data ),
			), 200 );
		},
	) );
} );

add_action( 'wp_head', static function() {
	$config = array(
		'endpoint' => rest_url( 'icc-utility-tools/v1/pdf-to-image' ),
		'maxBytes' => 20 * 1024 * 1024,
	);
	echo '<script>window.ICCImageToImage=' . wp_json_encode( $config, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT ) . ';</script>' . "\n";
}, 1 );