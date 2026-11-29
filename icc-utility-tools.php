<?php
/**
 * Plugin Name: ICC Utility Tools
 * Plugin URI: https://indiacybercafe.com/
 * Description: Manage Image Tools and PDF Tools with HTML, CSS, JavaScript and server-side PHP.
 * Version: 1.0.0
 * Author: India Cyber Cafe
 * Author URI: https://indiacybercafe.com/
 * License: GPL-2.0-or-later
 * Text Domain: icc-utility-tools
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'ICC_UT_VERSION', '1.0.0' );
define( 'ICC_UT_FILE', __FILE__ );
define( 'ICC_UT_DIR', plugin_dir_path( __FILE__ ) );
define( 'ICC_UT_URL', plugin_dir_url( __FILE__ ) );
require_once ICC_UT_DIR . 'icc-plugins-registry.php';

final class ICC_Utility_Tools {
	const DB_VERSION = '1.1.0';
	const BUNDLED_TOOLS_VERSION = '25';
	const TABLE_SUFFIX = 'icc_utility_tools';
	const CAPABILITY = 'manage_options';
	const NONCE_ACTION = 'icc_ut_save_tool';

	private static $instance = null;
	private static $executed_tool_ids = array();
	private static $tool_php_output = array();
	private static $declared_php_symbols = array();

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		register_activation_hook( ICC_UT_FILE, array( __CLASS__, 'activate' ) );
		add_action( 'plugins_loaded', array( $this, 'maybe_upgrade_schema' ), -1 );
		add_action( 'plugins_loaded', array( $this, 'sync_bundled_image_tools' ), -1 );
		// Bootstrap-scoped snippets can register REST routes and WordPress hooks before init.
		add_action( 'plugins_loaded', array( $this, 'bootstrap_published_tool_php' ), 0 );
		add_action( 'init', array( $this, 'publish_bundled_image_tool_pages' ), 20 );
		add_action( 'plugins_loaded', array( $this, 'register_core_menu' ), 20 );
		add_action( 'admin_enqueue_scripts', array( $this, 'admin_assets' ) );
		add_action( 'admin_post_icc_ut_save_tool', array( $this, 'handle_save' ) );
		add_action( 'admin_post_icc_ut_delete_tool', array( $this, 'handle_delete' ) );
		add_shortcode( 'icc_utility_tool', array( $this, 'render_shortcode' ) );
		add_filter( 'the_content', array( $this, 'render_tool_page_content' ), 20 );
		add_action( 'wp_head', array( $this, 'output_tool_seo' ), 5 );
	}

	public static function table_name() {
		global $wpdb;
		return $wpdb->prefix . self::TABLE_SUFFIX;
	}

	public static function activate() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table = self::table_name();
		$charset = $wpdb->get_charset_collate();
		$sql = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			category varchar(20) NOT NULL DEFAULT 'image',
			title varchar(190) NOT NULL,
			slug varchar(190) NOT NULL,
			html_code longtext NOT NULL,
			php_code longtext NOT NULL,
			php_scope varchar(20) NOT NULL DEFAULT 'bootstrap',
			status varchar(20) NOT NULL DEFAULT 'draft',
			page_id bigint(20) unsigned NOT NULL DEFAULT 0,
			seo_title text NULL,
			seo_description text NULL,
			seo_keywords text NULL,
			seo_robots varchar(50) NOT NULL DEFAULT 'index,follow',
			favicon_url text NULL,
			featured_image_url text NULL,
			canonical_url text NULL,
			og_title text NULL,
			og_description text NULL,
			og_image_url text NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY slug (slug),
			KEY category (category),
			KEY status (status)
		) {$charset};";
		dbDelta( $sql );
		update_option( 'icc_ut_db_version', self::DB_VERSION );
		self::seed_default_tools();
	}

	public function maybe_upgrade_schema() {
		if ( version_compare( (string) get_option( 'icc_ut_db_version', '0' ), self::DB_VERSION, '>=' ) ) {
			return;
		}
		global $wpdb;
		$table = self::table_name();
		$columns = $wpdb->get_col( "SHOW COLUMNS FROM {$table}", 0 );
		if ( ! is_array( $columns ) ) {
			return;
		}
		if ( ! in_array( 'php_scope', $columns, true ) ) {
			if ( false === $wpdb->query( "ALTER TABLE {$table} ADD php_scope varchar(20) NOT NULL DEFAULT 'bootstrap' AFTER php_code" ) ) {
				return;
			}
		}
		update_option( 'icc_ut_db_version', self::DB_VERSION );
	}

	private static function seed_default_tools() {
		global $wpdb;
		$defaults = array(
			'image' => array( 'Image Format Converter', 'Image Compressor', 'Image Resizer', 'Image Cropper', 'Image to PDF', 'PDF to Image', 'Background Remover' ),
			'pdf' => array( 'PDF Compressor', 'Merge PDF', 'Split PDF', 'PDF to Word', 'Word to PDF', 'PDF to Excel', 'Excel to PDF', 'PDF to JPG', 'JPG to PDF', 'Protect PDF', 'Unlock PDF', 'Rotate PDF', 'Delete PDF Pages', 'Organize PDF Pages', 'Add Watermark to PDF' ),
		);
		foreach ( $defaults as $category => $titles ) {
			foreach ( $titles as $title ) {
				$slug = sanitize_title( $title );
				$exists = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . self::table_name() . ' WHERE category = %s AND slug = %s LIMIT 1', $category, $slug ) );
				if ( ! $exists ) {
					$wpdb->insert( self::table_name(), array( 'category' => $category, 'title' => $title, 'slug' => $slug, 'html_code' => '', 'php_code' => '', 'status' => 'draft', 'created_at' => current_time( 'mysql' ), 'updated_at' => current_time( 'mysql' ) ) );
				}
			}
		}
	}

	public function sync_bundled_image_tools() {
		if ( self::BUNDLED_TOOLS_VERSION === get_option( 'icc_ut_bundled_image_tools_version' ) ) {
			return;
		}

		$files = glob( ICC_UT_DIR . 'tools/image_tools/*/code.html' );
		if ( ! is_array( $files ) || empty( $files ) ) {
			return;
		}

		global $wpdb;
		$tool_ids = array();
		$now = current_time( 'mysql' );
		foreach ( $files as $html_file ) {
			$php_file = dirname( $html_file ) . '/code.php';
			if ( ! is_readable( $html_file ) || ! is_readable( $php_file ) ) {
				continue;
			}

			$html_code = file_get_contents( $html_file );
			$php_code = file_get_contents( $php_file );
			if ( false === $html_code || false === $php_code || '' === trim( $html_code ) || '' === trim( $php_code ) ) {
				continue;
			}

			$tool_folder = basename( dirname( $html_file ) );
			$slug = sanitize_title( str_replace( '_', ' ', $tool_folder ) );
			$title = ucwords( str_replace( '_', ' ', $tool_folder ) );
			if ( 'image-to-pdf' === $slug ) {
				$title = 'Image to PDF';
			}
			if ( 'image-resizer' === $slug ) {
				$title = 'Image Resizer';
			}
			if ( 'image-cropper' === $slug ) {
				$title = 'Image Cropper';
			}
			if ( 'pdf-to-image' === $slug ) {
				$title = 'PDF to Image';
			}
			if ( 'background-remover' === $slug ) {
				$title = 'Background Remover';
			}
			$data = array(
				'category' => 'image',
				'title' => $title,
				'slug' => $slug,
				'html_code' => $html_code,
				'php_code' => $php_code,
				'php_scope' => 'bootstrap',
				'status' => 'publish',
				'seo_title' => $title . ' Online',
				'seo_description' => 'Use ' . $title . ' online with ICC Utility Tools.',
				'seo_keywords' => '',
				'seo_robots' => 'index,follow',
				'favicon_url' => '',
				'featured_image_url' => '',
				'canonical_url' => '',
				'og_title' => $title . ' Online',
				'og_description' => 'Use ' . $title . ' online with ICC Utility Tools.',
				'og_image_url' => '',
				'updated_at' => $now,
			);

			if ( 'image-format-converter' === $slug ) {
				$data['seo_title'] = 'Image Format Converter Online | JPG, PNG & WEBP';
				$data['seo_description'] = 'Convert images online to PNG, JPG or WEBP. Upload JPG, PNG, WEBP, GIF or BMP files up to 10 MB and download your converted image in seconds.';
				$data['seo_keywords'] = 'image format converter, convert image online, JPG to PNG, PNG to JPG, WEBP converter';
				$data['og_title'] = $data['seo_title'];
				$data['og_description'] = $data['seo_description'];
			}
			if ( 'image-to-pdf' === $slug ) {
				$data['seo_title'] = 'Image to PDF Converter Online | JPG, PNG & WEBP';
				$data['seo_description'] = 'Convert JPG, PNG and WEBP images into a PDF online. Combine multiple images, choose page size and orientation, and download one clean PDF file.';
				$data['seo_keywords'] = 'image to PDF, JPG to PDF, PNG to PDF, WEBP to PDF, combine images into PDF';
				$data['og_title'] = $data['seo_title'];
				$data['og_description'] = $data['seo_description'];
			}
			if ( 'image-resizer' === $slug ) {
				$data['seo_title'] = 'Image Resizer Online | Resize JPG, PNG & WEBP';
				$data['seo_description'] = 'Resize JPG, PNG and WEBP images online by setting exact dimensions or choosing a preset. Keep the aspect ratio, preserve transparency, and download the resized image.';
				$data['seo_keywords'] = 'image resizer, resize image online, resize JPG, resize PNG, resize WEBP, change image dimensions';
				$data['og_title'] = $data['seo_title'];
				$data['og_description'] = $data['seo_description'];
			}
			if ( 'image-cropper' === $slug ) {
				$data['seo_title'] = 'Image Cropper Online | Crop JPG, PNG & WEBP';
				$data['seo_description'] = 'Crop JPG, PNG and WEBP images online. Select an area, move or resize the crop box, choose an aspect ratio, and download the cropped image in its original format.';
				$data['seo_keywords'] = 'image cropper, crop image online, crop JPG, crop PNG, crop WEBP, image crop tool';
				$data['og_title'] = $data['seo_title'];
				$data['og_description'] = $data['seo_description'];
			}
			if ( 'pdf-to-image' === $slug ) {
				$data['seo_title'] = 'PDF to Image Converter Online | PNG, JPG & WEBP';
				$data['seo_description'] = 'Convert PDF pages into PNG, JPG or WEBP images online. Preview page count, choose a page range and resolution, then download each converted page.';
				$data['seo_keywords'] = 'PDF to image, PDF to PNG, PDF to JPG, PDF to WEBP, convert PDF pages to images';
				$data['og_title'] = $data['seo_title'];
				$data['og_description'] = $data['seo_description'];
			}
			if ( 'background-remover' === $slug ) {
				$data['seo_title'] = 'Background Remover Online | Remove Image Background';
				$data['seo_description'] = 'Remove the background from JPG, PNG and WEBP photos online. Preview the transparent result and download it as a PNG image.';
				$data['seo_keywords'] = 'background remover, remove image background, transparent PNG, photo background remover';
				$data['og_title'] = $data['seo_title'];
				$data['og_description'] = $data['seo_description'];
			}

			$tool_id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . self::table_name() . ' WHERE category = %s AND slug = %s LIMIT 1', 'image', $slug ) );
			if ( $tool_id ) {
				if ( false === $wpdb->update( self::table_name(), $data, array( 'id' => $tool_id ) ) ) {
					continue;
				}
			} else {
				$data['created_at'] = $now;
				if ( false === $wpdb->insert( self::table_name(), $data ) ) {
					continue;
				}
				$tool_id = (int) $wpdb->insert_id;
			}

			if ( $tool_id ) {
				$tool_ids[] = $tool_id;
			}
		}

		if ( empty( $tool_ids ) ) {
			return;
		}

		update_option( 'icc_ut_bundled_image_tool_ids', array_values( array_unique( $tool_ids ) ) );
		update_option( 'icc_ut_bundled_image_tools_version', self::BUNDLED_TOOLS_VERSION );
	}

	public function publish_bundled_image_tool_pages() {
		if ( self::BUNDLED_TOOLS_VERSION === get_option( 'icc_ut_bundled_image_pages_version' ) ) {
			return;
		}

		$tool_ids = get_option( 'icc_ut_bundled_image_tool_ids', array() );
		if ( empty( $tool_ids ) || ! is_array( $tool_ids ) ) {
			return;
		}

		global $wpdb;
		$all_pages_published = true;
		foreach ( $tool_ids as $tool_id ) {
			$tool = $this->get_tool( absint( $tool_id ) );
			if ( ! $tool || 'publish' !== $tool->status ) {
				$all_pages_published = false;
				continue;
			}

			$page_id = $this->create_or_update_page( absint( $tool_id ), (array) $tool, 'publish' );
			if ( is_wp_error( $page_id ) || ! $page_id ) {
				$all_pages_published = false;
				continue;
			}

			$permalink = get_permalink( $page_id );
			$page_data = array( 'page_id' => absint( $page_id ) );
			if ( $permalink ) {
				$page_data['canonical_url'] = esc_url_raw( $permalink );
			}
			if ( false === $wpdb->update( self::table_name(), $page_data, array( 'id' => absint( $tool_id ) ) ) ) {
				$all_pages_published = false;
			}
		}

		if ( $all_pages_published ) {
			update_option( 'icc_ut_bundled_image_pages_version', self::BUNDLED_TOOLS_VERSION );
		}
	}

	public function register_core_menu() {
		if ( function_exists( 'icc_plugins_register' ) ) {
			icc_plugins_register( 'utility-tools', ICC_UT_FILE, array( $this, 'admin_page' ), self::CAPABILITY );
			return;
		}
		if ( function_exists( 'icc_plugins_registry_register_v1' ) ) {
			icc_plugins_registry_register_v1( 'utility-tools', ICC_UT_FILE, array( $this, 'admin_page' ), self::CAPABILITY );
		} elseif ( function_exists( 'icc_plugins_registry_register' ) ) {
			icc_plugins_registry_register( 'utility-tools', ICC_UT_FILE, array( $this, 'admin_page' ), self::CAPABILITY );
		} else {
			error_log( 'ICC Utility Tools: no compatible ICC Plugins Registry API is available.' );
		}
	}

	public function admin_assets( $hook ) {
		if ( false === strpos( (string) $hook, 'icc-utility-tools' ) ) {
			return;
		}
		wp_enqueue_style( 'icc-ut-admin', ICC_UT_URL . 'assets/admin.css', array(), file_exists( ICC_UT_DIR . 'assets/admin.css' ) ? filemtime( ICC_UT_DIR . 'assets/admin.css' ) : ICC_UT_VERSION );
		wp_enqueue_script( 'icc-ut-admin', ICC_UT_URL . 'assets/admin.js', array(), file_exists( ICC_UT_DIR . 'assets/admin.js' ) ? filemtime( ICC_UT_DIR . 'assets/admin.js' ) : ICC_UT_VERSION, true );
		wp_localize_script( 'icc-ut-admin', 'ICC_UT', array(
			'previewTitle' => 'Live Preview',
			'emptyPreview' => 'Enter HTML code to see the preview.',
		) );
	}

	private function get_tool( $id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table_name() . ' WHERE id = %d', absint( $id ) ) );
	}

	private function get_tools( $category ) {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table_name() . ' WHERE category = %s ORDER BY id DESC', $category ) );
	}

	public function admin_page() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'icc-utility-tools' ) );
		}
		$category = isset( $_GET['category'] ) && 'pdf' === sanitize_key( wp_unslash( $_GET['category'] ) ) ? 'pdf' : 'image';
		$action = isset( $_GET['action'] ) ? sanitize_key( wp_unslash( $_GET['action'] ) ) : 'list';
		$id = isset( $_GET['tool_id'] ) ? absint( $_GET['tool_id'] ) : 0;
		$tool = ( 'edit' === $action && $id ) ? $this->get_tool( $id ) : null;
		if ( 'edit' === $action && ! $tool ) {
			$action = 'list';
		}
		$base = admin_url( 'admin.php?page=icc-utility-tools' );
		?>
		<div class="wrap icc-ut-wrap">
			<h1 class="wp-heading-inline">Utility Tools</h1>
			<?php if ( 'form' !== $action && 'edit' !== $action ) : ?>
				<hr class="wp-header-end">
				<nav class="nav-tab-wrapper icc-ut-tabs">
					<a class="nav-tab <?php echo 'image' === $category ? 'nav-tab-active' : ''; ?>" href="<?php echo esc_url( add_query_arg( 'category', 'image', $base ) ); ?>">Image Tools</a>
					<a class="nav-tab <?php echo 'pdf' === $category ? 'nav-tab-active' : ''; ?>" href="<?php echo esc_url( add_query_arg( 'category', 'pdf', $base ) ); ?>">PDF Tools</a>
				</nav>
				<div class="icc-ut-toolbar">
					<h2><?php echo 'image' === $category ? 'Image Tools' : 'PDF Tools'; ?></h2>
					<a class="page-title-action" href="<?php echo esc_url( add_query_arg( array( 'category' => $category, 'action' => 'add' ), $base ) ); ?>">+ Add <?php echo 'image' === $category ? 'Image' : 'PDF'; ?> Tool</a>
				</div>
				<?php $this->render_list( $category, $base ); ?>
			<?php else : ?>
				<hr class="wp-header-end">
				<?php $this->render_form( $category, $tool, $base ); ?>
			<?php endif; ?>
		</div>
		<?php
	}

	private function render_list( $category, $base ) {
		$tools = $this->get_tools( $category );
		?>
		<table class="widefat striped icc-ut-table">
			<thead><tr><th>Tool Title</th><th>Page</th><th>Status</th><th>Actions</th></tr></thead>
			<tbody>
			<?php if ( empty( $tools ) ) : ?>
				<tr><td colspan="4">No tools found. Use the button above to add your first tool.</td></tr>
			<?php else : foreach ( $tools as $item ) : ?>
				<tr>
					<td><strong><?php echo esc_html( $item->title ); ?></strong></td>
					<td><?php if ( $item->page_id && get_post_status( $item->page_id ) ) : ?><a href="<?php echo esc_url( get_permalink( $item->page_id ) ); ?>" target="_blank" rel="noopener">View Page</a><?php else : ?><span class="description">No page</span><?php endif; ?></td>
					<td><span class="icc-ut-status <?php echo 'publish' === $item->status ? 'is-published' : 'is-draft'; ?>"><?php echo esc_html( ucfirst( $item->status ) ); ?></span></td>
					<td>
						<a href="<?php echo esc_url( add_query_arg( array( 'category' => $category, 'action' => 'edit', 'tool_id' => $item->id ), $base ) ); ?>">Edit</a>
						<span class="sep">|</span>
						<a class="icc-ut-delete" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=icc_ut_delete_tool&tool_id=' . absint( $item->id ) ), 'icc_ut_delete_' . $item->id ) ); ?>">Delete</a>
					</td>
				</tr>
			<?php endforeach; endif; ?>
			</tbody>
		</table>
		<?php
	}

	private function render_form( $category, $tool, $base ) {
		$is_edit = $tool && ! empty( $tool->id );
		$category = $tool ? $tool->category : $category;
		$value = function( $key, $default = '' ) use ( $tool ) {
			return $tool && isset( $tool->$key ) ? $tool->$key : $default;
		};
		?>
		<div class="icc-ut-form-head">
			<a href="<?php echo esc_url( add_query_arg( 'category', $category, $base ) ); ?>" class="button">← All <?php echo 'image' === $category ? 'Image' : 'PDF'; ?> Tools</a>
			<h2><?php echo $is_edit ? 'Edit' : 'Add New'; ?> <?php echo 'image' === $category ? 'Image' : 'PDF'; ?> Tool</h2>
			<p>Add code, preview it and choose how to publish it.</p>
		</div>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="icc-ut-editor-form">
			<input type="hidden" name="action" value="icc_ut_save_tool">
			<input type="hidden" name="category" value="<?php echo esc_attr( $category ); ?>">
			<input type="hidden" name="tool_id" value="<?php echo esc_attr( $value( 'id', 0 ) ); ?>">
			<?php wp_nonce_field( self::NONCE_ACTION ); ?>
			<section class="icc-ut-panel">
				<h3>Tool Information</h3>
				<label for="icc-ut-title">Tool Name</label>
				<input id="icc-ut-title" name="title" type="text" class="regular-text" required value="<?php echo esc_attr( $value( 'title' ) ); ?>" placeholder="e.g. Image Compressor">
			</section>
			<section class="icc-ut-panel">
				<div class="icc-ut-code-heading"><h3>HTML Code</h3><div><button type="button" class="button icc-ut-copy" data-target="icc-ut-html">Copy Code</button> <button type="button" class="button icc-ut-clear" data-target="icc-ut-html">Clear</button></div></div>
				<textarea id="icc-ut-html" name="html_code" class="icc-ut-code" spellcheck="false" placeholder="Paste HTML with inline CSS and JavaScript here..."><?php echo esc_textarea( $value( 'html_code' ) ); ?></textarea>
				<p class="description">Supports HTML, inline CSS and JavaScript. Only trusted administrators should publish executable code.</p>
			</section>
			<section class="icc-ut-panel">
				<div class="icc-ut-code-heading"><h3>PHP Code</h3><div><button type="button" class="button icc-ut-copy" data-target="icc-ut-php">Copy Code</button> <button type="button" class="button icc-ut-clear" data-target="icc-ut-php">Clear</button></div></div>
				<textarea id="icc-ut-php" name="php_code" class="icc-ut-code icc-ut-code-php" spellcheck="false" placeholder="Paste PHP processing code here. Do not include opening or closing PHP tags."><?php echo esc_textarea( $value( 'php_code' ) ); ?></textarea>
				<p class="description">PHP is evaluated as server-side code, not in a secure sandbox. New tools run PHP only when the tool renders; existing tools keep their previous early execution scope until changed. Use only trusted administrator-authored code. PHP is not executed in Live Preview.</p>
				<label for="icc-ut-php-scope">PHP Execution Scope</label>
				<select id="icc-ut-php-scope" name="php_scope">
					<option value="bootstrap" <?php selected( $value( 'php_scope', 'render' ), 'bootstrap' ); ?>>Every request, early (needed to register REST routes or WordPress hooks)</option>
					<option value="frontend" <?php selected( $value( 'php_scope', 'render' ), 'frontend' ); ?>>Frontend requests only, early</option>
					<option value="render" <?php selected( $value( 'php_scope', 'render' ), 'render' ); ?>>Only when this tool renders (too late to register early hooks)</option>
				</select>
				<div class="notice notice-info inline"><p><strong>PHP Preview:</strong> PHP code runs on the server and cannot be executed in this HTML preview.</p></div>
			</section>
			<section class="icc-ut-panel">
				<div class="icc-ut-code-heading"><h3>Live Preview</h3><div class="icc-ut-preview-controls"><button type="button" class="button is-active" data-size="desktop">Desktop</button><button type="button" class="button" data-size="tablet">Tablet</button><button type="button" class="button" data-size="mobile">Mobile</button><button type="button" class="button icc-ut-refresh">Refresh</button></div></div>
				<div class="icc-ut-preview-shell"><iframe id="icc-ut-preview" title="Tool live preview" sandbox="allow-scripts allow-forms allow-modals allow-downloads"></iframe></div>
			</section>
			<section class="icc-ut-panel">
				<h3>Publishing Options</h3>
				<label class="icc-ut-checkbox"><input type="checkbox" name="create_page" value="1" <?php checked( $is_edit ? (bool) $value( 'page_id' ) : true ); ?>> <span><strong>Create WordPress Page</strong><small>Create or update a standalone page using this tool.</small></span></label>
			</section>
			<section class="icc-ut-panel">
				<h3>Page &amp; SEO Settings</h3>
				<p class="description">Used when Create WordPress Page is enabled.</p>
				<div class="icc-ut-seo-grid">
					<p><label>Page Title</label><input type="text" name="seo_title" value="<?php echo esc_attr( $value( 'seo_title' ) ); ?>"></p>
					<p><label>Permalink Slug</label><input type="text" name="slug" value="<?php echo esc_attr( $value( 'slug' ) ); ?>" placeholder="auto-generated-from-tool-name"></p>
					<p class="full"><label>Meta Description</label><textarea name="seo_description" rows="3"><?php echo esc_textarea( $value( 'seo_description' ) ); ?></textarea></p>
					<p><label>Meta Keywords</label><input type="text" name="seo_keywords" value="<?php echo esc_attr( $value( 'seo_keywords' ) ); ?>"></p>
					<p><label>Robots</label><select name="seo_robots"><option value="index,follow" <?php selected( $value( 'seo_robots', 'index,follow' ), 'index,follow' ); ?>>index, follow</option><option value="noindex,nofollow" <?php selected( $value( 'seo_robots' ), 'noindex,nofollow' ); ?>>noindex, nofollow</option></select></p>
					<p class="full"><label>Favicon URL</label><input type="url" name="favicon_url" value="<?php echo esc_attr( $value( 'favicon_url' ) ); ?>" placeholder="https://example.com/favicon.png"></p>
					<p><label>Featured Image URL</label><input type="url" name="featured_image_url" value="<?php echo esc_attr( $value( 'featured_image_url' ) ); ?>"></p>
					<p><label>Canonical URL</label><input type="url" name="canonical_url" value="<?php echo esc_attr( $value( 'canonical_url' ) ); ?>"></p>
					<p><label>Open Graph Title</label><input type="text" name="og_title" value="<?php echo esc_attr( $value( 'og_title' ) ); ?>"></p>
					<p><label>Open Graph Description</label><input type="text" name="og_description" value="<?php echo esc_attr( $value( 'og_description' ) ); ?>"></p>
					<p class="full"><label>Open Graph Image URL</label><input type="url" name="og_image_url" value="<?php echo esc_attr( $value( 'og_image_url' ) ); ?>"></p>
				</div>
			</section>
			<div class="icc-ut-form-actions"><a class="button" href="<?php echo esc_url( add_query_arg( 'category', $category, $base ) ); ?>">Cancel</a><button type="submit" name="status" value="draft" class="button button-secondary">Save Draft</button><button type="submit" name="status" value="publish" class="button button-primary">Publish</button></div>
		</form>
		<?php
	}

	public function handle_save() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'icc-utility-tools' ) );
		}
		check_admin_referer( self::NONCE_ACTION );
		global $wpdb;
		$id = isset( $_POST['tool_id'] ) ? absint( $_POST['tool_id'] ) : 0;
		$category = isset( $_POST['category'] ) && 'pdf' === sanitize_key( wp_unslash( $_POST['category'] ) ) ? 'pdf' : 'image';
		$title = isset( $_POST['title'] ) ? sanitize_text_field( wp_unslash( $_POST['title'] ) ) : '';
		if ( '' === $title ) {
			wp_die( 'Tool Name is required.' );
		}
		$slug_input = isset( $_POST['slug'] ) ? sanitize_title( wp_unslash( $_POST['slug'] ) ) : '';
		$slug = $slug_input ? $slug_input : sanitize_title( $title );
		$slug_base = $slug;
		$suffix = 2;
		while ( $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . self::table_name() . ' WHERE slug = %s AND id != %d LIMIT 1', $slug, $id ) ) ) {
			$slug = $slug_base . '-' . $suffix;
			$suffix++;
		}
		$status = isset( $_POST['status'] ) && 'publish' === sanitize_key( wp_unslash( $_POST['status'] ) ) ? 'publish' : 'draft';
		$create_page = ! empty( $_POST['create_page'] );
		$now = current_time( 'mysql' );
		$data = array(
			'category' => $category,
			'title' => $title,
			'slug' => $slug,
			'html_code' => isset( $_POST['html_code'] ) ? wp_unslash( $_POST['html_code'] ) : '',
				'php_code' => isset( $_POST['php_code'] ) ? wp_unslash( $_POST['php_code'] ) : '',
				'php_scope' => isset( $_POST['php_scope'] ) && in_array( sanitize_key( wp_unslash( $_POST['php_scope'] ) ), array( 'bootstrap', 'frontend', 'render' ), true ) ? sanitize_key( wp_unslash( $_POST['php_scope'] ) ) : 'render',
			'status' => $status,
			'seo_title' => isset( $_POST['seo_title'] ) ? sanitize_text_field( wp_unslash( $_POST['seo_title'] ) ) : '',
			'seo_description' => isset( $_POST['seo_description'] ) ? sanitize_textarea_field( wp_unslash( $_POST['seo_description'] ) ) : '',
			'seo_keywords' => isset( $_POST['seo_keywords'] ) ? sanitize_text_field( wp_unslash( $_POST['seo_keywords'] ) ) : '',
			'seo_robots' => isset( $_POST['seo_robots'] ) && 'noindex,nofollow' === sanitize_text_field( wp_unslash( $_POST['seo_robots'] ) ) ? 'noindex,nofollow' : 'index,follow',
			'favicon_url' => isset( $_POST['favicon_url'] ) ? esc_url_raw( wp_unslash( $_POST['favicon_url'] ) ) : '',
			'featured_image_url' => isset( $_POST['featured_image_url'] ) ? esc_url_raw( wp_unslash( $_POST['featured_image_url'] ) ) : '',
			'canonical_url' => isset( $_POST['canonical_url'] ) ? esc_url_raw( wp_unslash( $_POST['canonical_url'] ) ) : '',
			'og_title' => isset( $_POST['og_title'] ) ? sanitize_text_field( wp_unslash( $_POST['og_title'] ) ) : '',
			'og_description' => isset( $_POST['og_description'] ) ? sanitize_text_field( wp_unslash( $_POST['og_description'] ) ) : '',
			'og_image_url' => isset( $_POST['og_image_url'] ) ? esc_url_raw( wp_unslash( $_POST['og_image_url'] ) ) : '',
			'updated_at' => $now,
		);
		if ( $id ) {
			$wpdb->update( self::table_name(), $data, array( 'id' => $id ) );
		} else {
			$data['created_at'] = $now;
			$wpdb->insert( self::table_name(), $data );
			$id = (int) $wpdb->insert_id;
		}
		if ( $id && $create_page ) {
			$tool_page_id = $this->create_or_update_page( $id, $data, $status );
			if ( $tool_page_id ) {
				$wpdb->update( self::table_name(), array( 'page_id' => $tool_page_id ), array( 'id' => $id ) );
			}
		} elseif ( $id && ! $create_page ) {
			$existing = $this->get_tool( $id );
			if ( $existing && $existing->page_id ) {
				wp_update_post( array( 'ID' => $existing->page_id, 'post_status' => 'draft' ) );
			}
		}
		$redirect = add_query_arg( array( 'page' => 'icc-utility-tools', 'category' => $category, 'saved' => 1 ), admin_url( 'admin.php' ) );
		wp_safe_redirect( $redirect );
		exit;
	}

	private function create_or_update_page( $id, $data, $status ) {
		$title = ! empty( $data['seo_title'] ) ? $data['seo_title'] : $data['title'];
		$postarr = array(
			'post_title' => $title,
			'post_name' => $data['slug'],
			'post_content' => '[icc_utility_tool id="' . absint( $id ) . '"]',
			'post_status' => $status,
			'post_type' => 'page',
		);
		$existing = $this->get_tool( $id );
		if ( $existing && $existing->page_id && get_post( $existing->page_id ) ) {
			$postarr['ID'] = $existing->page_id;
			return wp_update_post( $postarr, true );
		}
		return wp_insert_post( $postarr, true );
	}

	public function handle_delete() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'icc-utility-tools' ) );
		}
		$id = isset( $_GET['tool_id'] ) ? absint( $_GET['tool_id'] ) : 0;
		check_admin_referer( 'icc_ut_delete_' . $id );
		$tool = $this->get_tool( $id );
		if ( $tool ) {
			if ( $tool->page_id ) {
				wp_delete_post( $tool->page_id, true );
			}
			global $wpdb;
			$wpdb->delete( self::table_name(), array( 'id' => $id ), array( '%d' ) );
		}
		$category = $tool ? $tool->category : 'image';
		wp_safe_redirect( add_query_arg( array( 'page' => 'icc-utility-tools', 'category' => $category, 'deleted' => 1 ), admin_url( 'admin.php' ) ) );
		exit;
	}

	public function output_tool_seo() {
		if ( ! is_page() ) {
			return;
		}
		global $post;
		if ( ! $post || ! has_shortcode( $post->post_content, 'icc_utility_tool' ) ) {
			return;
		}
		if ( ! preg_match( '/\[icc_utility_tool\s+id=[\"\'](\d+)[\"\']/', $post->post_content, $matches ) ) {
			return;
		}
		$tool = $this->get_tool( absint( $matches[1] ) );
		if ( ! $tool || 'publish' !== $tool->status ) {
			return;
		}
		if ( $tool->seo_description ) { echo '<meta name="description" content="' . esc_attr( $tool->seo_description ) . '">' . "\n"; }
		if ( $tool->seo_keywords ) { echo '<meta name="keywords" content="' . esc_attr( $tool->seo_keywords ) . '">' . "\n"; }
		if ( $tool->seo_robots ) { echo '<meta name="robots" content="' . esc_attr( $tool->seo_robots ) . '">' . "\n"; }
		if ( $tool->canonical_url ) { echo '<link rel="canonical" href="' . esc_url( $tool->canonical_url ) . '">' . "\n"; }
		$og_title = $tool->og_title ? $tool->og_title : $tool->seo_title;
		if ( $og_title ) { echo '<meta property="og:title" content="' . esc_attr( $og_title ) . '">' . "\n"; }
		if ( $tool->og_description ) { echo '<meta property="og:description" content="' . esc_attr( $tool->og_description ) . '">' . "\n"; }
		if ( $tool->og_image_url ) { echo '<meta property="og:image" content="' . esc_url( $tool->og_image_url ) . '">' . "\n"; }
		if ( $tool->favicon_url ) { echo '<link rel="icon" href="' . esc_url( $tool->favicon_url ) . '">' . "\n"; }
	}

	public function render_shortcode( $atts ) {
		$atts = shortcode_atts( array( 'id' => 0 ), $atts, 'icc_utility_tool' );
		$tool = $this->get_tool( absint( $atts['id'] ) );
		if ( ! $tool || 'publish' !== $tool->status ) {
			return '';
		}
		return $this->render_tool_output( $tool );
	}

	public function render_tool_page_content( $content ) {
		if ( ! is_page() || ! in_the_loop() || ! is_main_query() ) {
			return $content;
		}
		global $post;
		if ( ! $post || ! has_shortcode( $content, 'icc_utility_tool' ) ) {
			return $content;
		}
		return do_shortcode( $content );
	}

	/**
	 * Bootstrap tools whose selected scope allows early request execution.
	 */
	public function bootstrap_published_tool_php() {
		static $bootstrapped = false;
		if ( $bootstrapped ) {
			return;
		}
		$bootstrapped = true;

		global $wpdb;
		$table = self::table_name();
		$tools = $wpdb->get_results( "SELECT * FROM {$table} WHERE status = 'publish' AND php_code <> '' ORDER BY id ASC" );
		if ( empty( $tools ) || ! is_array( $tools ) ) {
			return;
		}

		foreach ( $tools as $tool ) {
			$scope = isset( $tool->php_scope ) ? $tool->php_scope : 'bootstrap';
			if ( 'bootstrap' === $scope || ( 'frontend' === $scope && $this->is_frontend_request() ) ) {
				$this->execute_tool_php_once( $tool );
			}
		}
	}

	/**
	 * Return top-level global declarations that can be checked before eval.
	 */
	private function get_snippet_declarations( $code ) {
		$declarations = array( 'function' => array(), 'class' => array(), 'interface' => array(), 'trait' => array(), 'enum' => array(), 'constant' => array() );
		if ( ! function_exists( 'token_get_all' ) ) {
			return $declarations;
		}
		$tokens = token_get_all( "<?php\n" . $code );
		$count = count( $tokens );
		$depth = 0;
		for ( $i = 0; $i < $count; $i++ ) {
			$token = $tokens[ $i ];
			if ( '}' === $token ) {
				$depth--;
			}
			if ( ! is_array( $token ) || 0 !== $depth ) {
				if ( '{' === $token ) {
					$depth++;
				}
				continue;
			}
			if ( T_CONST === $token[0] ) {
				$j = $i + 1;
				while ( $j < $count && is_array( $tokens[ $j ] ) && in_array( $tokens[ $j ][0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
					$j++;
				}
				if ( isset( $tokens[ $j ] ) && is_array( $tokens[ $j ] ) && T_STRING === $tokens[ $j ][0] ) {
					$declarations['constant'][] = $tokens[ $j ][1];
				}
				continue;
			}
			$type = null;
			if ( T_FUNCTION === $token[0] ) {
				$type = 'function';
			} elseif ( T_CLASS === $token[0] || T_INTERFACE === $token[0] || T_TRAIT === $token[0] || ( defined( 'T_ENUM' ) && T_ENUM === $token[0] ) ) {
				$type = T_CLASS === $token[0] ? 'class' : ( T_INTERFACE === $token[0] ? 'interface' : ( T_TRAIT === $token[0] ? 'trait' : 'enum' ) );
			}
			if ( null === $type ) {
				if ( '{' === $token ) {
					$depth++;
				}
				continue;
			}
			$j = $i + 1;
			while ( $j < $count && is_array( $tokens[ $j ] ) && in_array( $tokens[ $j ][0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
				$j++;
			}
			if ( 'function' === $type && isset( $tokens[ $j ] ) && '&' === $tokens[ $j ] ) {
				$j++;
			}
			if ( isset( $tokens[ $j ] ) && is_array( $tokens[ $j ] ) && T_STRING === $tokens[ $j ][0] ) {
				$declarations[ $type ][] = $tokens[ $j ][1];
			}
			if ( '{' === $token ) {
				$depth++;
			}
		}
		for ( $i = 0; $i < $count; $i++ ) {
			if ( ! is_array( $tokens[ $i ] ) || T_STRING !== $tokens[ $i ][0] || 0 !== strcasecmp( $tokens[ $i ][1], 'define' ) ) {
				continue;
			}
			$j = $i + 1;
			while ( $j < $count && is_array( $tokens[ $j ] ) && T_WHITESPACE === $tokens[ $j ][0] ) {
				$j++;
			}
			if ( ! isset( $tokens[ $j ] ) || '(' !== $tokens[ $j ] ) {
				continue;
			}
			$j++;
			while ( $j < $count && is_array( $tokens[ $j ] ) && T_WHITESPACE === $tokens[ $j ][0] ) {
				$j++;
			}
			if ( isset( $tokens[ $j ] ) && is_array( $tokens[ $j ] ) && T_CONSTANT_ENCAPSED_STRING === $tokens[ $j ][0] ) {
				$name = trim( $tokens[ $j ][1], "'\"" );
				if ( preg_match( '/^[A-Za-z_][A-Za-z0-9_]*$/', $name ) ) {
					$declarations['constant'][] = $name;
				}
			}
		}
		return $declarations;
	}

	private function is_frontend_request() {
		$request_uri = isset( $_SERVER['REQUEST_URI'] ) ? (string) $_SERVER['REQUEST_URI'] : '';
		$is_rest_request = ( defined( 'REST_REQUEST' ) && REST_REQUEST )
			|| ( function_exists( 'wp_is_serving_rest_request' ) && wp_is_serving_rest_request() )
			|| isset( $_GET['rest_route'] )
			|| (bool) preg_match( '#/(?:wp-json)(?:/|$)#', $request_uri );
		return ! is_admin()
			&& ( ! function_exists( 'wp_doing_ajax' ) || ! wp_doing_ajax() )
			&& ! $is_rest_request
			&& ( ! defined( 'DOING_CRON' ) || ! DOING_CRON );
	}

	private function snippet_symbol_exists( $type, $name ) {
		$key = 'constant' === $type ? $name : strtolower( $name );
		if ( isset( self::$declared_php_symbols[ $type ][ $key ] ) ) {
			return true;
		}
		switch ( $type ) {
			case 'function':
				return function_exists( $name );
			case 'class':
				return class_exists( $name, false );
			case 'interface':
				return interface_exists( $name, false );
			case 'trait':
				return trait_exists( $name, false );
			case 'enum':
				return function_exists( 'enum_exists' ) && enum_exists( $name, false );
			case 'constant':
				return defined( $name );
		}
		return false;
	}

	private function snippet_mutates_output_buffers( $code ) {
		if ( ! function_exists( 'token_get_all' ) ) {
			return false;
		}
		$mutators = array( 'ob_clean', 'ob_end_clean', 'ob_end_flush', 'ob_flush', 'ob_get_clean', 'ob_get_flush', 'ob_implicit_flush', 'ob_start' );
		foreach ( token_get_all( "<?php\n" . $code ) as $token ) {
			if ( ! is_array( $token ) ) {
				continue;
			}
			if ( T_STRING === $token[0] && in_array( strtolower( $token[1] ), $mutators, true ) ) {
				return true;
			}
			if ( ( defined( 'T_NAME_FULLY_QUALIFIED' ) && T_NAME_FULLY_QUALIFIED === $token[0] ) || ( defined( 'T_NAME_QUALIFIED' ) && T_NAME_QUALIFIED === $token[0] ) || ( defined( 'T_NAME_RELATIVE' ) && T_NAME_RELATIVE === $token[0] ) ) {
				$name_parts = explode( '\\', strtolower( ltrim( $token[1], '\\' ) ) );
				if ( in_array( end( $name_parts ), $mutators, true ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Execute one published tool's PHP snippet once per request.
	 * Output is buffered for shortcode rendering; hooks remain registered.
	 */
	private function execute_tool_php_once( $tool ) {
		$id = isset( $tool->id ) ? absint( $tool->id ) : 0;
		if ( ! $id || isset( self::$executed_tool_ids[ $id ] ) || empty( $tool->php_code ) || 'publish' !== $tool->status ) {
			return;
		}

		// Mark before execution to prevent re-entrant duplicate execution.
		self::$executed_tool_ids[ $id ] = true;
		$code = trim( (string) $tool->php_code );
		$code = preg_replace( '/^\s*<\?php\s*/i', '', $code );
		$code = preg_replace( '/\s*\?>\s*$/', '', $code );
		if ( '' === trim( $code ) ) {
			self::$tool_php_output[ $id ] = '';
			return;
		}
		if ( $this->snippet_mutates_output_buffers( $code ) ) {
			error_log( sprintf( 'ICC Utility Tools: skipped PHP for tool #%d (%s) because it directly manipulates output buffers.', $id, $tool->title ) );
			self::$tool_php_output[ $id ] = '';
			return;
		}

		$declarations = $this->get_snippet_declarations( $code );
		$seen_symbols = array();
		foreach ( $declarations as $type => $names ) {
			foreach ( $names as $name ) {
				$key = 'constant' === $type ? $name : strtolower( $name );
				if ( isset( $seen_symbols[ $type ][ $key ] ) || $this->snippet_symbol_exists( $type, $name ) ) {
					error_log( sprintf( 'ICC Utility Tools: skipped PHP for tool #%d (%s) because %s "%s" is already declared.', $id, $tool->title, $type, $name ) );
					self::$tool_php_output[ $id ] = '';
					return;
				}
				$seen_symbols[ $type ][ $key ] = true;
			}
		}

		$base_level = ob_get_level();
		ob_start();
		$owned_level = ob_get_level();
		try {
			$icc_utility_tool = $tool;
			// Only manage_options users can author code; published snippets are intentionally run publicly.
			eval( $code );
		} catch ( Throwable $error ) {
			error_log( sprintf( 'ICC Utility Tools PHP error in tool #%d (%s): %s', $id, $tool->title, $error->getMessage() ) );
			if ( current_user_can( self::CAPABILITY ) ) {
				echo '<div class="icc-ut-runtime-error">Tool PHP error: ' . esc_html( $error->getMessage() ) . '</div>';
			}
		}

		$output = '';
		if ( ob_get_level() === $owned_level ) {
			$chunk = ob_get_clean();
			$output = false === $chunk ? '' : $chunk;
		} elseif ( ob_get_level() > $base_level ) {
			error_log( sprintf( 'ICC Utility Tools: left output buffers untouched after tool #%d changed buffer nesting.', $id ) );
		}
		self::$tool_php_output[ $id ] = $output;
		foreach ( $declarations as $type => $names ) {
			foreach ( $names as $name ) {
				$key = 'constant' === $type ? $name : strtolower( $name );
				self::$declared_php_symbols[ $type ][ $key ] = $id;
			}
		}
	}

	private function render_tool_output( $tool ) {
		$id = absint( $tool->id );
		// Fallback for non-standard execution environments; normal WP requests
		// have already bootstrapped all published snippets on plugins_loaded.
		$scope = isset( $tool->php_scope ) ? $tool->php_scope : 'bootstrap';
		if ( ! isset( self::$executed_tool_ids[ $id ] ) && 'render' === $scope ) {
			$this->execute_tool_php_once( $tool );
		}
		$php_output = isset( self::$tool_php_output[ $id ] ) ? self::$tool_php_output[ $id ] : '';
		return '<div class="icc-utility-tool" data-tool-id="' . $id . '">' . $php_output . $tool->html_code . '</div>';
	}
}

ICC_Utility_Tools::instance();
