=== ICC Utility Tools ===
Contributors: indiacybercafe
Tags: image tools, pdf tools, utility tools
Requires at least: 5.8
Tested up to: 6.8
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later

Manage Image Tools and PDF Tools with HTML, inline CSS, JavaScript and server-side PHP. Also provides the shared ICC PLUGINS parent menu and submenu registry.

== Installation ==
1. Upload the ICC Utility Tools plugin via Plugins > Add New > Upload Plugin.
2. Activate ICC Utility Tools. It creates the `ICC PLUGINS` sidebar parent with slug `icc-plugins`.
3. Open ICC PLUGINS > Utility Tools.

No separate ICC Plugins Core plugin is required.

== Important security note ==
The PHP editor executes administrator-authored PHP code on the server. Only trusted site administrators should add or publish PHP snippets. A PHP snippet can modify or damage the site if it is unsafe. The HTML/JavaScript editor also publishes executable frontend code.

== Shortcode ==
[icc_utility_tool id="123"]

== ICC plugin registry ==
ICC Utility Tools owns the shared parent menu and registry. The permanent IDs, priorities, and slugs are:

1. `utility-tools` - Utility Tools - `icc-utility-tools`
2. `html-block` - HTML Block - `icc-html-block`
3. `visitor-analytics` - Visitor Analytics - `iccva`
4. `call-request` - Call Request - `icc-call-request`
5. `smartmember` - SmartMember - `icc-smartmember`

Only active, installed ICC plugins that register successfully are shown. Registered items are sorted by permanent sequence, so gaps close automatically without renumbering. Core validates duplicate IDs, slugs, and sequence numbers, and removes known legacy standalone ICC menus.

Register plugin pages after all plugins load. The plugin file must bundle a copy of `icc-plugins-registry.php` and include it before registering, so the shared parent and API remain available when Utility Tools is inactive. The guarded class and API ensure only one registry instance is created when several ICC plugins bundle the helper.

`require_once __DIR__ . '/icc-plugins-registry.php';`

`add_action( 'plugins_loaded', 'icc_html_block_register_menu', 20 );`

`function icc_html_block_register_menu() {`

`    icc_plugins_registry_register_v1( 'html-block', __FILE__, 'icc_html_block_admin_page' );`

`}`

V1 is `icc_plugins_registry_register_v1( $plugin_id, $plugin_file, $callback, $capability = 'manage_options' )`; it keeps the original fixed metadata and signature. The unversioned `icc_plugins_registry_register()` remains a backward-compatible V1 wrapper.

New plugins use V2 and provide their own permanent metadata, without changing the existing built-in manifest:

`icc_plugins_registry_register_v2( 'new-plugin', __FILE__, 'New Plugin', 'icc-new-plugin', 6, 'icc_new_plugin_admin_page' );`

V2 accepts new lowercase IDs/slugs and a permanent unique integer sequence starting at 6. The reserved built-in IDs, slugs, and priorities 1-5 cannot be changed. Active registrations are sorted by sequence, and conflicts return `WP_Error`. Bundled helper copies guard the manager and API functions; when mixed with the previous unversioned helper, V2 reuses its manager and appends extension submenus after built-ins instead of creating another parent.

== Migration ==
Update ICC Utility Tools in place; its database table and `icc-utility-tools` admin URL are unchanged. Deactivate and remove the old standalone ICC Plugins plugin after updating. If it is temporarily still active during an upgrade, Utility Tools can use its existing API until the old plugin is removed.

== Version 1.0.0 ==
- Image Tools and PDF Tools management tabs.
- Add, edit, delete, draft and publish tools.
- HTML/CSS/JavaScript and PHP code editors.
- HTML live preview with desktop, tablet and mobile widths.
- Optional WordPress page creation and SEO fields.
- Register the existing dashboard through the embedded ICC Plugins registry, retaining its admin URL, database and frontend behavior.
- Keep published PHP bootstrapping, duplicate-function protection, preview isolation and asset cache-busting.
- Bootstrap the shared ICC menu from another bundled registry copy when Utility Tools is inactive.
