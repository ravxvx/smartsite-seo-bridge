<?php
if (!defined('ABSPATH')) {
    exit;
}

/** WordPress Abilities API registration (optional; skipped when the API is missing). */
final class SSB_Abilities {
    public static function register_category() {
        if (function_exists('wp_register_ability_category')) {
            wp_register_ability_category('smartsite-seo', array('label' => 'SmartSite SEO', 'description' => 'Read and edit Rank Math SEO data.'));
        }
    }

    public static function register() {
        if (!function_exists('wp_register_ability')) {
            return;
        }
        $admin = function () {
            return current_user_can('manage_options');
        };
        $meta = function ($readonly) {
            return array('show_in_rest' => true, 'annotations' => array('readonly' => $readonly, 'destructive' => false, 'idempotent' => true));
        };
        $seo_props = array();
        foreach (SSB_Fields::defs() as $field => $def) {
            $seo_props[$field] = array('type' => 'string', 'maxLength' => $def['max']);
        }
        $seo_props['robots'] = array('type' => 'array', 'items' => array('type' => 'string', 'enum' => SSB_Fields::robots_values()));
        $seo_props['advanced_robots'] = array('type' => 'object');
        $seo_props['schema'] = array('type' => 'object', 'description' => 'Keys: ' . implode(', ', SSB_Schema::types()) . '. A null value removes that schema.');
        $groups = array_keys(SSB_Settings::groups());

        $get_post = function ($input) {
            return SSB_Fields::allowed_post(absint(isset($input['id']) ? $input['id'] : 0));
        };

        try {
            wp_register_ability('smartsite-seo/list-items', array(
                'label' => 'List content with SEO data and estimated score',
                'description' => 'Lists pages, posts or other public content with Rank Math fields; set audit=true to include the estimated SEO score and failed checks.',
                'category' => 'smartsite-seo',
                'input_schema' => array('type' => 'object', 'properties' => array(
                    'post_type' => array('type' => 'string', 'default' => 'page'),
                    'status' => array('type' => 'string', 'default' => 'any'),
                    'search' => array('type' => 'string'),
                    'audit' => array('type' => 'boolean', 'default' => false),
                    'per_page' => array('type' => 'integer', 'default' => 20),
                    'page' => array('type' => 'integer', 'default' => 1),
                )),
                'execute_callback' => function ($input) { return SSB_Fields::list_items(is_array($input) ? $input : array()); },
                'permission_callback' => $admin,
                'meta' => $meta(true),
            ));
            wp_register_ability('smartsite-seo/get-item', array(
                'label' => 'Get SEO data of one item',
                'description' => 'Returns Rank Math fields, robots, schema and the estimated audit of a page or post.',
                'category' => 'smartsite-seo',
                'input_schema' => array('type' => 'object', 'properties' => array('id' => array('type' => 'integer')), 'required' => array('id')),
                'execute_callback' => function ($input) use ($get_post) {
                    $post = $get_post($input);
                    return is_wp_error($post) ? $post : SSB_Fields::item($post->ID, true);
                },
                'permission_callback' => $admin,
                'meta' => $meta(true),
            ));
            wp_register_ability('smartsite-seo/audit-item', array(
                'label' => 'Audit the SEO of one item',
                'description' => 'Estimated Rank Math style score (target 81+) with every check and a tip for each failed one.',
                'category' => 'smartsite-seo',
                'input_schema' => array('type' => 'object', 'properties' => array('id' => array('type' => 'integer')), 'required' => array('id')),
                'execute_callback' => function ($input) use ($get_post) {
                    $post = $get_post($input);
                    return is_wp_error($post) ? $post : SSB_Audit::run($post->ID);
                },
                'permission_callback' => $admin,
                'meta' => $meta(true),
            ));
            wp_register_ability('smartsite-seo/update-item', array(
                'label' => 'Update SEO data of one item',
                'description' => 'Sets Rank Math fields, robots, advanced robots and schema. An empty string removes a field. Every change is recorded in history and can be undone. Does not publish or change content.',
                'category' => 'smartsite-seo',
                'input_schema' => array('type' => 'object', 'properties' => array('id' => array('type' => 'integer'), 'seo' => array('type' => 'object', 'properties' => $seo_props)), 'required' => array('id', 'seo')),
                'execute_callback' => function ($input) use ($get_post) {
                    $post = $get_post($input);
                    return is_wp_error($post) ? $post : SSB_Fields::update_item($post->ID, isset($input['seo']) ? $input['seo'] : null, 'ability');
                },
                'permission_callback' => $admin,
                'meta' => $meta(false),
            ));
            wp_register_ability('smartsite-seo/list-history', array(
                'label' => 'List SEO change history',
                'description' => 'Recent per-item SEO changes with old and new values.',
                'category' => 'smartsite-seo',
                'input_schema' => array('type' => 'object', 'properties' => array('limit' => array('type' => 'integer', 'default' => 50))),
                'execute_callback' => function ($input) { return array('entries' => SSB_History::summarise(isset($input['limit']) ? (int) $input['limit'] : 50)); },
                'permission_callback' => $admin,
                'meta' => $meta(true),
            ));
            wp_register_ability('smartsite-seo/undo-change', array(
                'label' => 'Undo an SEO change',
                'description' => 'Restores the values from before a history entry.',
                'category' => 'smartsite-seo',
                'input_schema' => array('type' => 'object', 'properties' => array('entry' => array('type' => 'string')), 'required' => array('entry')),
                'execute_callback' => function ($input) { return SSB_History::undo((string) (isset($input['entry']) ? $input['entry'] : '')); },
                'permission_callback' => $admin,
                'meta' => $meta(false),
            ));
            wp_register_ability('smartsite-seo/get-settings', array(
                'label' => 'Get Rank Math global settings',
                'description' => 'Returns one settings group: ' . implode(', ', $groups) . '.',
                'category' => 'smartsite-seo',
                'input_schema' => array('type' => 'object', 'properties' => array('group' => array('type' => 'string', 'enum' => $groups)), 'required' => array('group')),
                'execute_callback' => function ($input) { return SSB_Settings::get((string) (isset($input['group']) ? $input['group'] : '')); },
                'permission_callback' => $admin,
                'meta' => $meta(true),
            ));
            wp_register_ability('smartsite-seo/update-settings', array(
                'label' => 'Update Rank Math global settings',
                'description' => 'Merges values into one settings group. Use dry_run=true first to preview. Each real change is backed up and can be restored.',
                'category' => 'smartsite-seo',
                'input_schema' => array('type' => 'object', 'properties' => array(
                    'group' => array('type' => 'string', 'enum' => array_values(array_diff($groups, array('modules')))),
                    'values' => array('type' => 'object'),
                    'dry_run' => array('type' => 'boolean', 'default' => false),
                ), 'required' => array('group', 'values')),
                'execute_callback' => function ($input) {
                    return SSB_Settings::update((string) (isset($input['group']) ? $input['group'] : ''), isset($input['values']) ? $input['values'] : null, !empty($input['dry_run']));
                },
                'permission_callback' => $admin,
                'meta' => $meta(false),
            ));
            wp_register_ability('smartsite-seo/create-redirect', array(
                'label' => 'Create a redirect',
                'description' => 'Creates a redirect in the Rank Math Redirections module (default 301).',
                'category' => 'smartsite-seo',
                'input_schema' => array('type' => 'object', 'properties' => array('from' => array('type' => 'string'), 'to' => array('type' => 'string'), 'code' => array('type' => 'integer', 'default' => 301)), 'required' => array('from', 'to')),
                'execute_callback' => function ($input) {
                    return SSB_Redirects::create(isset($input['from']) ? $input['from'] : '', isset($input['to']) ? $input['to'] : '', isset($input['code']) ? $input['code'] : 301);
                },
                'permission_callback' => $admin,
                'meta' => $meta(false),
            ));
            wp_register_ability('smartsite-seo/list-theme-files', array(
                'label' => 'List files of the active theme',
                'description' => 'Read-only list of template, style and script files in the active (child and parent) theme.',
                'category' => 'smartsite-seo',
                'input_schema' => array('type' => 'object', 'properties' => new stdClass()),
                'execute_callback' => function () { return SSB_SiteTools::theme_files(); },
                'permission_callback' => $admin,
                'meta' => $meta(true),
            ));
            wp_register_ability('smartsite-seo/read-theme-file', array(
                'label' => 'Read one file of the active theme',
                'description' => 'Read-only. Returns the text of a theme file (php, css, js, json, html, txt, md, up to 150 KB). Cannot read outside the theme folder.',
                'category' => 'smartsite-seo',
                'input_schema' => array('type' => 'object', 'properties' => array('theme' => array('type' => 'string'), 'path' => array('type' => 'string')), 'required' => array('path')),
                'execute_callback' => function ($input) { return SSB_SiteTools::theme_file(isset($input['theme']) ? $input['theme'] : '', isset($input['path']) ? $input['path'] : ''); },
                'permission_callback' => $admin,
                'meta' => $meta(true),
            ));
            wp_register_ability('smartsite-seo/get-additional-css', array(
                'label' => 'Read Additional CSS and its history',
                'description' => 'Returns the Customizer Additional CSS and a list of earlier versions saved by this plugin.',
                'category' => 'smartsite-seo',
                'input_schema' => array('type' => 'object', 'properties' => new stdClass()),
                'execute_callback' => function () { return SSB_SiteTools::css_get(); },
                'permission_callback' => $admin,
                'meta' => $meta(true),
            ));
            wp_register_ability('smartsite-seo/set-additional-css', array(
                'label' => 'Replace Additional CSS',
                'description' => 'Replaces the whole Additional CSS with the given text (read it first and send the complete result). The previous version is saved to history and can be restored with undo. dry_run=true only reports sizes. HTML tags are refused.',
                'category' => 'smartsite-seo',
                'input_schema' => array('type' => 'object', 'properties' => array('css' => array('type' => 'string'), 'note' => array('type' => 'string'), 'dry_run' => array('type' => 'boolean', 'default' => false)), 'required' => array('css')),
                'execute_callback' => function ($input) { return SSB_SiteTools::css_set(isset($input['css']) ? $input['css'] : '', isset($input['note']) ? $input['note'] : '', !empty($input['dry_run'])); },
                'permission_callback' => $admin,
                'meta' => $meta(false),
            ));
            wp_register_ability('smartsite-seo/undo-additional-css', array(
                'label' => 'Restore an earlier Additional CSS version',
                'description' => 'Restores a version from the history returned by get-additional-css.',
                'category' => 'smartsite-seo',
                'input_schema' => array('type' => 'object', 'properties' => array('id' => array('type' => 'string')), 'required' => array('id')),
                'execute_callback' => function ($input) { return SSB_SiteTools::css_undo(isset($input['id']) ? $input['id'] : ''); },
                'permission_callback' => $admin,
                'meta' => $meta(false),
            ));
            wp_register_ability('smartsite-seo/read-php-log', array(
                'label' => 'Read the tail of the PHP error log',
                'description' => 'Read-only. Returns the last lines (default 80, max 300) of wp-content/debug.log or the PHP error_log when readable.',
                'category' => 'smartsite-seo',
                'input_schema' => array('type' => 'object', 'properties' => array('lines' => array('type' => 'integer', 'default' => 80))),
                'execute_callback' => function ($input) { return SSB_SiteTools::php_log(isset($input['lines']) ? $input['lines'] : 80); },
                'permission_callback' => $admin,
                'meta' => $meta(true),
            ));
            wp_register_ability('smartsite-seo/plan-content-images', array(
                'label' => 'Plan: featured image into content',
                'description' => 'Read-only preview of published, indexable items whose content has no image: the featured image would be inserted with alt text containing the focus keyword.',
                'category' => 'smartsite-seo',
                'input_schema' => array('type' => 'object', 'properties' => new stdClass()),
                'execute_callback' => function () { return SSB_Images::plan(); },
                'permission_callback' => $admin,
                'meta' => $meta(true),
            ));
            wp_register_ability('smartsite-seo/apply-content-images', array(
                'label' => 'Insert featured images into content',
                'description' => 'Inserts the featured image (with keyword alt text) into the content of the given item ids, or of all planned items when ids is empty. Each change is a normal WordPress revision.',
                'category' => 'smartsite-seo',
                'input_schema' => array('type' => 'object', 'properties' => array('ids' => array('type' => 'array', 'items' => array('type' => 'integer')))),
                'execute_callback' => function ($input) { return SSB_Images::apply(isset($input['ids']) ? (array) $input['ids'] : array()); },
                'permission_callback' => $admin,
                'meta' => $meta(false),
            ));
            self::register_control($admin, $meta);
        } catch (\Throwable $e) {
            // The Abilities API changed shape: the REST routes keep working.
        }
    }

    /** Site control: Porto options, Elementor elements, cache and allow-listed options (1.11.0). */
    private static function register_control($admin, $meta) {

        wp_register_ability('smartsite-seo/porto-get-options', array(
            'label' => 'Read Porto theme options',
            'description' => 'Without keys: lists every Porto Theme Options key with type, a short value and whether it is writable (search filters by key). With keys: returns their full values. Logo and favicon are image keys in Redux media format.',
            'category' => 'smartsite-seo',
            'input_schema' => array('type' => 'object', 'properties' => array('keys' => array('type' => 'array', 'items' => array('type' => 'string')), 'search' => array('type' => 'string'))),
            'execute_callback' => function ($input) { return SSB_Control::porto_get(isset($input['keys']) ? $input['keys'] : array(), isset($input['search']) ? $input['search'] : ''); },
            'permission_callback' => $admin,
            'meta' => $meta(true),
        ));
        wp_register_ability('smartsite-seo/porto-set-options', array(
            'label' => 'Change Porto theme options',
            'description' => 'Sets allow-listed Porto Theme Options: image keys (' . implode(', ', SSB_Control::porto_media_keys()) . ') take a Media Library ID (0 clears), plus logo-width*, share-*, social keys. Previous values are logged for control-undo; Porto CSS is rebuilt and caches purged. Use dry_run=true to preview.',
            'category' => 'smartsite-seo',
            'input_schema' => array('type' => 'object', 'properties' => array('values' => array('type' => 'object'), 'note' => array('type' => 'string'), 'dry_run' => array('type' => 'boolean', 'default' => false)), 'required' => array('values')),
            'execute_callback' => function ($input) { return SSB_Control::porto_set(isset($input['values']) ? $input['values'] : null, isset($input['note']) ? $input['note'] : '', !empty($input['dry_run'])); },
            'permission_callback' => $admin,
            'meta' => $meta(false),
        ));
        wp_register_ability('smartsite-seo/theme-get-mods', array(
            'label' => 'Read Customizer theme settings (any theme)',
            'description' => 'Works with any theme (Astra, Kadence, GeneratePress, Blocksy, OceanWP, Twenty* and others): without keys lists the active theme\'s Customizer settings (theme mods) with a short value; with keys returns full values. custom_logo is the logo Media Library ID.',
            'category' => 'smartsite-seo',
            'input_schema' => array('type' => 'object', 'properties' => array('keys' => array('type' => 'array', 'items' => array('type' => 'string')), 'search' => array('type' => 'string'))),
            'execute_callback' => function ($input) { return SSB_Control::theme_mods_get(isset($input['keys']) ? $input['keys'] : array(), isset($input['search']) ? $input['search'] : ''); },
            'permission_callback' => $admin,
            'meta' => $meta(true),
        ));
        wp_register_ability('smartsite-seo/theme-set-mods', array(
            'label' => 'Change Customizer theme settings (any theme)',
            'description' => 'Sets theme mods of the active theme (logo via custom_logo = Media Library ID, colours, header and footer options). null removes a setting. Previous values are logged for control-undo and caches are purged. Use dry_run=true to preview.',
            'category' => 'smartsite-seo',
            'input_schema' => array('type' => 'object', 'properties' => array('values' => array('type' => 'object'), 'note' => array('type' => 'string'), 'dry_run' => array('type' => 'boolean', 'default' => false)), 'required' => array('values')),
            'execute_callback' => function ($input) { return SSB_Control::theme_mods_set(isset($input['values']) ? $input['values'] : null, isset($input['note']) ? $input['note'] : '', !empty($input['dry_run'])); },
            'permission_callback' => $admin,
            'meta' => $meta(false),
        ));
        wp_register_ability('smartsite-seo/elementor-outline', array(
            'label' => 'Read an Elementor page or template',
            'description' => 'Outline of the Elementor element tree of a page, post, product or Porto/Elementor template: element id, widget type and its text, link and image settings. search keeps only elements containing the text; element_id returns that element with all settings.',
            'category' => 'smartsite-seo',
            'input_schema' => array('type' => 'object', 'properties' => array('post_id' => array('type' => 'integer'), 'search' => array('type' => 'string'), 'element_id' => array('type' => 'string')), 'required' => array('post_id')),
            'execute_callback' => function ($input) { return SSB_Control::elementor_outline(isset($input['post_id']) ? $input['post_id'] : 0, isset($input['search']) ? $input['search'] : '', isset($input['element_id']) ? $input['element_id'] : ''); },
            'permission_callback' => $admin,
            'meta' => $meta(true),
        ));
        wp_register_ability('smartsite-seo/elementor-update-element', array(
            'label' => 'Change one Elementor element',
            'description' => 'Merges settings into one element (only the given keys change; null removes a key), e.g. title, subtitle, editor, html, link {url}, image {id,url}, icon_list. The previous settings are logged for control-undo; Elementor CSS and caches are cleared. Use dry_run=true to preview.',
            'category' => 'smartsite-seo',
            'input_schema' => array('type' => 'object', 'properties' => array('post_id' => array('type' => 'integer'), 'element_id' => array('type' => 'string'), 'settings' => array('type' => 'object'), 'note' => array('type' => 'string'), 'dry_run' => array('type' => 'boolean', 'default' => false)), 'required' => array('post_id', 'element_id', 'settings')),
            'execute_callback' => function ($input) {
                return SSB_Control::elementor_update(isset($input['post_id']) ? $input['post_id'] : 0, isset($input['element_id']) ? $input['element_id'] : '', isset($input['settings']) ? $input['settings'] : null, isset($input['note']) ? $input['note'] : '', !empty($input['dry_run']));
            },
            'permission_callback' => $admin,
            'meta' => $meta(false),
        ));
        wp_register_ability('smartsite-seo/purge-cache', array(
            'label' => 'Purge page caches',
            'description' => 'Without url: purges LiteSpeed (and WP Rocket, W3TC, WP Super Cache when present), Elementor CSS and the object cache. With url: purges only that page on this site.',
            'category' => 'smartsite-seo',
            'input_schema' => array('type' => 'object', 'properties' => array('url' => array('type' => 'string'))),
            'execute_callback' => function ($input) { return !empty($input['url']) ? SSB_Control::purge_url($input['url']) : SSB_Control::purge_all(); },
            'permission_callback' => $admin,
            'meta' => $meta(false),
        ));
        wp_register_ability('smartsite-seo/get-options', array(
            'label' => 'Read WordPress / WooCommerce options',
            'description' => 'Returns the values of the named options and whether each is writable. Secrets, keys and core URLs are never returned.',
            'category' => 'smartsite-seo',
            'input_schema' => array('type' => 'object', 'properties' => array('names' => array('type' => 'array', 'items' => array('type' => 'string'))), 'required' => array('names')),
            'execute_callback' => function ($input) { return SSB_Control::option_get(isset($input['names']) ? $input['names'] : array()); },
            'permission_callback' => $admin,
            'meta' => $meta(true),
        ));
        wp_register_ability('smartsite-seo/set-options', array(
            'label' => 'Change WordPress / WooCommerce options',
            'description' => 'Sets allow-listed options (site title, tagline, icon, logo, reading settings, WooCommerce store address, currency format, store notice, email sender, shop pages, catalogue layout). Site URLs, admin email, registration, roles, plugins, themes and secrets are refused. Previous values are logged for control-undo. Use dry_run=true to preview.',
            'category' => 'smartsite-seo',
            'input_schema' => array('type' => 'object', 'properties' => array('values' => array('type' => 'object'), 'note' => array('type' => 'string'), 'dry_run' => array('type' => 'boolean', 'default' => false)), 'required' => array('values')),
            'execute_callback' => function ($input) { return SSB_Control::option_set(isset($input['values']) ? $input['values'] : null, isset($input['note']) ? $input['note'] : '', !empty($input['dry_run'])); },
            'permission_callback' => $admin,
            'meta' => $meta(false),
        ));
        wp_register_ability('smartsite-seo/control-history', array(
            'label' => 'List site control changes',
            'description' => 'Recent Porto, Elementor and option changes made through this plugin, with old and new values.',
            'category' => 'smartsite-seo',
            'input_schema' => array('type' => 'object', 'properties' => array('limit' => array('type' => 'integer', 'default' => 30))),
            'execute_callback' => function ($input) { return SSB_Control::history(isset($input['limit']) ? $input['limit'] : 30); },
            'permission_callback' => $admin,
            'meta' => $meta(true),
        ));
        wp_register_ability('smartsite-seo/control-undo', array(
            'label' => 'Undo a site control change',
            'description' => 'Restores the value from before one control-history entry (the undo itself is logged too).',
            'category' => 'smartsite-seo',
            'input_schema' => array('type' => 'object', 'properties' => array('id' => array('type' => 'string')), 'required' => array('id')),
            'execute_callback' => function ($input) { return SSB_Control::undo(isset($input['id']) ? (string) $input['id'] : ''); },
            'permission_callback' => $admin,
            'meta' => $meta(false),
        ));

        wp_register_ability('smartsite-seo/performance-report', array(
            'label' => 'Speed and server report',
            'description' => 'Read-only: PHP and OPcache, object cache (drop-in, Redis/Memcached reachable on localhost), autoloaded options size, revisions, Action Scheduler backlog, key LiteSpeed settings and anything that looks like a development mode (constants, LiteSpeed debug, admin bar entries). probe=true also times a few uncached pages from the server itself.',
            'category' => 'smartsite-seo',
            'input_schema' => array('type' => 'object', 'properties' => array('probe' => array('type' => 'boolean', 'default' => false))),
            'execute_callback' => function ($input) { return SSB_Performance::report(!empty($input['probe'])); },
            'permission_callback' => $admin,
            'meta' => $meta(true),
        ));
        wp_register_ability('smartsite-seo/litespeed-get', array(
            'label' => 'Read LiteSpeed Cache settings',
            'description' => 'Without keys: lists LiteSpeed Cache settings (keys without the litespeed.conf. prefix), whether each is writable, and its value (search filters by key). With keys: returns those values. Credentials and CDN/QUIC.cloud settings are hidden.',
            'category' => 'smartsite-seo',
            'input_schema' => array('type' => 'object', 'properties' => array('search' => array('type' => 'string'), 'keys' => array('type' => 'array', 'items' => array('type' => 'string')))),
            'execute_callback' => function ($input) { return SSB_Performance::litespeed_get(isset($input['search']) ? $input['search'] : '', isset($input['keys']) ? $input['keys'] : array()); },
            'permission_callback' => $admin,
            'meta' => $meta(true),
        ));
        wp_register_ability('smartsite-seo/litespeed-set', array(
            'label' => 'Change LiteSpeed Cache settings',
            'description' => 'Sets LiteSpeed Cache settings: cache-*, object (object cache) and object-*, crawler*, optm-* (CSS/JS/HTML optimisation), media-* (lazy load), guest, esi, debug and debug-disable_all. Saved through LiteSpeed\'s own settings API so the object-cache drop-in and .htaccess rules update as in wp-admin. Values are cast to the current type. Previous values are logged for control-undo and caches are purged. Use dry_run=true to preview.',
            'category' => 'smartsite-seo',
            'input_schema' => array('type' => 'object', 'properties' => array('values' => array('type' => 'object'), 'note' => array('type' => 'string'), 'dry_run' => array('type' => 'boolean', 'default' => false)), 'required' => array('values')),
            'execute_callback' => function ($input) { return SSB_Performance::litespeed_set(isset($input['values']) ? $input['values'] : null, isset($input['note']) ? $input['note'] : '', !empty($input['dry_run'])); },
            'permission_callback' => $admin,
            'meta' => $meta(false),
        ));
        wp_register_ability('smartsite-seo/search-options', array(
            'label' => 'Find options by name',
            'description' => 'Read-only: lists option names containing the search text (at least 3 characters) with size, autoload, whether set-options may change it, and a short value. Values of anything that looks like a secret are hidden.',
            'category' => 'smartsite-seo',
            'input_schema' => array('type' => 'object', 'properties' => array('search' => array('type' => 'string'), 'limit' => array('type' => 'integer', 'default' => 50)), 'required' => array('search')),
            'execute_callback' => function ($input) { return SSB_Performance::options_search(isset($input['search']) ? $input['search'] : '', isset($input['limit']) ? $input['limit'] : 50); },
            'permission_callback' => $admin,
            'meta' => $meta(true),
        ));

        wp_register_ability('smartsite-seo/alt-plan', array(
            'label' => 'Plan: alt text for images without one',
            'description' => 'Read-only: featured and product gallery images of published items whose alt text is empty, with the alt text that alt-apply would set (item title, plus the site name for products).',
            'category' => 'smartsite-seo',
            'input_schema' => array('type' => 'object', 'properties' => array('limit' => array('type' => 'integer', 'default' => 300))),
            'execute_callback' => function ($input) { return SSB_SeoFix::alt_plan(isset($input['limit']) ? (int) $input['limit'] : 300); },
            'permission_callback' => $admin,
            'meta' => $meta(true),
        ));
        wp_register_ability('smartsite-seo/alt-apply', array(
            'label' => 'Set alt text on images without one',
            'description' => 'Sets the planned alt texts (all, or only the given attachment ids). Images that already have alt text are never changed. Returns a log_id for alt-undo.',
            'category' => 'smartsite-seo',
            'input_schema' => array('type' => 'object', 'properties' => array('ids' => array('type' => 'array', 'items' => array('type' => 'integer')))),
            'execute_callback' => function ($input) { return SSB_SeoFix::alt_apply(isset($input['ids']) ? (array) $input['ids'] : array()); },
            'permission_callback' => $admin,
            'meta' => $meta(false),
        ));
        wp_register_ability('smartsite-seo/alt-undo', array(
            'label' => 'Undo an alt text run',
            'description' => 'Clears the alt texts set by one alt-apply run.',
            'category' => 'smartsite-seo',
            'input_schema' => array('type' => 'object', 'properties' => array('log_id' => array('type' => 'string')), 'required' => array('log_id')),
            'execute_callback' => function ($input) { return SSB_SeoFix::alt_undo(isset($input['log_id']) ? (string) $input['log_id'] : ''); },
            'permission_callback' => $admin,
            'meta' => $meta(false),
        ));
        wp_register_ability('smartsite-seo/h1-plan', array(
            'label' => 'Plan: extra H1 headings in content',
            'description' => 'Read-only: published posts and pages (or the given ids) whose content contains H1 headings, which duplicate the H1 title printed by the theme.',
            'category' => 'smartsite-seo',
            'input_schema' => array('type' => 'object', 'properties' => array('ids' => array('type' => 'array', 'items' => array('type' => 'integer')))),
            'execute_callback' => function ($input) { return SSB_SeoFix::h1_plan(isset($input['ids']) ? (array) $input['ids'] : array()); },
            'permission_callback' => $admin,
            'meta' => $meta(true),
        ));
        wp_register_ability('smartsite-seo/h1-apply', array(
            'label' => 'Change extra H1 headings in content to H2',
            'description' => 'Changes H1 headings inside the content of the planned items (or the given ids) to H2. Elementor items are skipped. Each change is a normal WordPress revision.',
            'category' => 'smartsite-seo',
            'input_schema' => array('type' => 'object', 'properties' => array('ids' => array('type' => 'array', 'items' => array('type' => 'integer')))),
            'execute_callback' => function ($input) { return SSB_SeoFix::h1_apply(isset($input['ids']) ? (array) $input['ids'] : array()); },
            'permission_callback' => $admin,
            'meta' => $meta(false),
        ));

    }
}
