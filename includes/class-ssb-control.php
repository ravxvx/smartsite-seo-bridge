<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Site control for administrators and connected tools: Porto theme options, Elementor elements,
 * cache purge, an allow-list of WordPress / WooCommerce options and (via SSB_Performance) LiteSpeed settings.
 *
 * Every write stores the previous value in a change log that can be undone. There is deliberately
 * no way to run code, write files, run SQL, change users or switch plugins and themes.
 */
final class SSB_Control {
    const LOG = 'smartsite_seo_bridge_control_log';
    const LOG_MAX = 100;
    const PORTO_OPTION = 'porto_settings';
    const MAX_STRING = 20000;

    /* ------------------------------------------------------------------ change log */

    private static function log_all() {
        $l = get_option(self::LOG, array());
        return is_array($l) ? $l : array();
    }

    private static function log_add($kind, $target, $before, $after, $note) {
        $l = self::log_all();
        $id = wp_generate_uuid4();
        array_unshift($l, array(
            'id' => $id,
            'time' => gmdate('c'),
            'user' => get_current_user_id(),
            'kind' => $kind,
            'target' => $target,
            'note' => sanitize_text_field((string) $note),
            'before' => $before,
            'after' => $after,
        ));
        update_option(self::LOG, array_slice($l, 0, self::LOG_MAX), false);
        return $id;
    }

    /** Lets other modules (LiteSpeed settings) write to the same undoable change log. */
    public static function log_external($kind, $target, $before, $after, $note) {
        return self::log_add($kind, $target, $before, $after, $note);
    }

    public static function history($limit = 30) {
        $out = array();
        foreach (array_slice(self::log_all(), 0, max(1, min(100, (int) $limit))) as $e) {
            $out[] = array(
                'id' => $e['id'],
                'time' => $e['time'],
                'kind' => $e['kind'],
                'target' => $e['target'],
                'note' => $e['note'],
                'before' => self::preview($e['before']),
                'after' => self::preview($e['after']),
            );
        }
        return array('entries' => $out);
    }

    public static function undo($id) {
        foreach (self::log_all() as $e) {
            if ($e['id'] !== $id) {
                continue;
            }
            $note = 'undo ' . $e['id'];
            switch ($e['kind']) {
                case 'porto':
                    return self::porto_write($e['before'], $note);
                case 'elementor':
                    return self::elementor_restore((int) $e['target']['post_id'], (string) $e['target']['element_id'], $e['before'], $note);
                case 'litespeed':
                    return SSB_Performance::litespeed_restore($e['before'], $note);
                case 'option':
                    return self::option_write((string) $e['target'], $e['before'], $note, true);
                case 'theme_mod':
                    if ((string) $e['target'] !== get_stylesheet()) {
                        return new WP_Error('smartsite_seo_theme_changed', 'This change belongs to theme ' . $e['target'] . ', which is no longer active.', array('status' => 409));
                    }
                    self::log_add('theme_mod', get_stylesheet(), $e['after'], $e['before'], $note);
                    self::theme_mods_write($e['before']);
                    self::purge_all();
                    return array('saved' => true, 'restored' => true, 'keys' => array_keys((array) $e['before']));
            }
            return new WP_Error('smartsite_seo_bad_entry', 'This entry cannot be undone.', array('status' => 400));
        }
        return new WP_Error('smartsite_seo_not_found', 'Change log entry not found.', array('status' => 404));
    }

    private static function preview($v) {
        if (is_scalar($v) || $v === null) {
            $s = (string) $v;
            return strlen($s) > 300 ? substr($s, 0, 300) . '…' : $v;
        }
        $json = wp_json_encode($v);
        return strlen((string) $json) > 600 ? substr($json, 0, 600) . '…' : $v;
    }

    /* ------------------------------------------------------------------ Porto theme options */

    /** Image fields (Redux media format) that can be set from a Media Library ID. */
    public static function porto_media_keys() {
        return array('logo', 'logo-retina', 'sticky-logo', 'sticky-logo-retina', 'logo-overlay', 'footer-logo', 'favicon', 'icon-iphone', 'icon-iphone-retina', 'icon-ipad', 'icon-ipad-retina');
    }

    /** Keys that may be written. Extend with the ssb_porto_writable_keys filter. */
    public static function porto_writable($key) {
        $key = (string) $key;
        if (in_array($key, self::porto_media_keys(), true)) {
            return true;
        }
        $prefixes = (array) apply_filters('ssb_porto_writable_prefixes', array('logo-width', 'share-', 'header-social-', 'footer-social-', 'social-'));
        foreach ($prefixes as $p) {
            if ($p !== '' && strpos($key, $p) === 0) {
                return true;
            }
        }
        return in_array($key, (array) apply_filters('ssb_porto_writable_keys', array('logo-type', 'logo-text', 'show-sticky-logo', 'show-header-top')), true);
    }

    private static function porto_all() {
        $s = get_option(self::PORTO_OPTION, null);
        return is_array($s) ? $s : null;
    }

    public static function porto_get($keys = array(), $search = '') {
        $s = self::porto_all();
        if ($s === null) {
            return new WP_Error('smartsite_seo_no_porto', 'Porto theme options were not found on this site.', array('status' => 404));
        }
        $keys = array_values(array_filter(array_map('strval', (array) $keys)));
        $search = strtolower((string) $search);
        if (!$keys) {
            $list = array();
            foreach ($s as $k => $v) {
                if ($search !== '' && strpos(strtolower($k), $search) === false) {
                    continue;
                }
                $list[] = array('key' => $k, 'type' => gettype($v), 'writable' => self::porto_writable($k), 'value' => self::preview($v));
            }
            return array('count' => count($list), 'options' => $list, 'media_keys' => self::porto_media_keys());
        }
        $out = array();
        foreach ($keys as $k) {
            $out[$k] = array_key_exists($k, $s) ? $s[$k] : null;
        }
        return array('values' => $out);
    }

    private static function media_value($id) {
        $id = absint($id);
        if (!$id || get_post_type($id) !== 'attachment' || strpos((string) get_post_mime_type($id), 'image/') !== 0) {
            return new WP_Error('smartsite_seo_bad_media', 'Media ID ' . $id . ' is not an image in the Media Library.', array('status' => 400));
        }
        $full = wp_get_attachment_image_src($id, 'full');
        $thumb = wp_get_attachment_image_src($id, 'thumbnail');
        return array(
            'url' => $full ? $full[0] : wp_get_attachment_url($id),
            'id' => (string) $id,
            'height' => $full ? (string) $full[2] : '',
            'width' => $full ? (string) $full[1] : '',
            'thumbnail' => $thumb ? $thumb[0] : '',
        );
    }

    /**
     * Sets Porto options. $values: key => value. For image keys pass a Media Library ID (integer)
     * or an object with media_id. Unknown or protected keys are refused.
     */
    public static function porto_set($values, $note = '', $dry_run = false) {
        $s = self::porto_all();
        if ($s === null) {
            return new WP_Error('smartsite_seo_no_porto', 'Porto theme options were not found on this site.', array('status' => 404));
        }
        if (!is_array($values) || !$values) {
            return new WP_Error('smartsite_seo_bad_input', 'Give at least one key and value.', array('status' => 400));
        }
        $new = $s;
        $before = array();
        $after = array();
        foreach ($values as $k => $v) {
            $k = (string) $k;
            if (!self::porto_writable($k)) {
                return new WP_Error('smartsite_seo_not_writable', 'Porto option "' . $k . '" is not on the writable list.', array('status' => 403));
            }
            if (in_array($k, self::porto_media_keys(), true)) {
                $mid = is_array($v) && isset($v['media_id']) ? $v['media_id'] : $v;
                if ($mid === '' || $mid === 0 || $mid === null) {
                    $v = array('url' => '', 'id' => '', 'height' => '', 'width' => '', 'thumbnail' => '');
                } else {
                    $v = self::media_value($mid);
                    if (is_wp_error($v)) {
                        return $v;
                    }
                }
            } elseif (is_string($v)) {
                $v = substr(wp_kses_post($v), 0, self::MAX_STRING);
            } elseif (!is_scalar($v) && !is_array($v)) {
                return new WP_Error('smartsite_seo_bad_input', 'Unsupported value for "' . $k . '".', array('status' => 400));
            }
            $before[$k] = array_key_exists($k, $s) ? $s[$k] : null;
            $after[$k] = $v;
            $new[$k] = $v;
        }
        if ($dry_run) {
            return array('dry_run' => true, 'before' => $before, 'after' => $after);
        }
        $id = self::log_add('porto', 'porto_settings', $before, $after, $note);
        $res = self::porto_write($after, '', false);
        if (is_wp_error($res)) {
            return $res;
        }
        $res['log_id'] = $id;
        $res['before'] = $before;
        return $res;
    }

    /** Merges $values into the Porto options, refreshes Porto's generated CSS and purges caches. */
    private static function porto_write($values, $note = '', $log = true) {
        $s = self::porto_all();
        if ($s === null) {
            return new WP_Error('smartsite_seo_no_porto', 'Porto theme options were not found on this site.', array('status' => 404));
        }
        $new = $s;
        foreach ((array) $values as $k => $v) {
            if ($v === null) {
                unset($new[$k]);
            } else {
                $new[$k] = $v;
            }
        }
        if ($log) {
            $prev = array();
            foreach ((array) $values as $k => $v) {
                $prev[$k] = array_key_exists($k, $s) ? $s[$k] : null;
            }
            self::log_add('porto', 'porto_settings', $prev, $values, $note);
        }
        update_option(self::PORTO_OPTION, $new);
        $GLOBALS['porto_settings'] = $new;
        $regen = false;
        try {
            // Porto listens to the Redux "saved" action to rebuild its dynamic CSS.
            do_action('redux/options/' . self::PORTO_OPTION . '/saved', $new, array());
            $regen = true;
        } catch (\Throwable $e) {
            $regen = false;
        }
        $purge = self::purge_all();
        return array('saved' => true, 'keys' => array_keys((array) $values), 'css_regenerated' => $regen, 'purged' => $purge['ran']);
    }

    /* ------------------------------------------------------------------ any theme: Customizer theme mods */

    /** Theme mods that are never changed here (internal pointers WordPress manages itself). */
    private static function theme_mod_blocked($key) {
        return in_array((string) $key, array('custom_css_post_id', 'sidebars_widgets', '0'), true);
    }

    /** Image theme mods that take a Media Library ID. */
    public static function theme_mod_media_keys() {
        return (array) apply_filters('ssb_theme_mod_media_keys', array('custom_logo', 'header_image_data', 'background_image'));
    }

    public static function theme_mods_get($keys = array(), $search = '') {
        $mods = get_theme_mods();
        $mods = is_array($mods) ? $mods : array();
        $keys = array_values(array_filter(array_map('strval', (array) $keys)));
        if ($keys) {
            $out = array();
            foreach ($keys as $k) {
                $out[$k] = array_key_exists($k, $mods) ? $mods[$k] : null;
            }
            return array('theme' => get_stylesheet(), 'values' => $out);
        }
        $search = strtolower((string) $search);
        $list = array();
        foreach ($mods as $k => $v) {
            if ($search !== '' && strpos(strtolower((string) $k), $search) === false) {
                continue;
            }
            $list[] = array('key' => (string) $k, 'type' => gettype($v), 'writable' => !self::theme_mod_blocked($k), 'value' => self::preview($v));
        }
        return array('theme' => get_stylesheet(), 'count' => count($list), 'mods' => $list, 'media_keys' => self::theme_mod_media_keys());
    }

    public static function theme_mods_set($values, $note = '', $dry_run = false) {
        if (!is_array($values) || !$values) {
            return new WP_Error('smartsite_seo_bad_input', 'Give at least one key and value.', array('status' => 400));
        }
        $before = array();
        $after = array();
        foreach ($values as $k => $v) {
            $k = (string) $k;
            if ($k === '' || self::theme_mod_blocked($k)) {
                return new WP_Error('smartsite_seo_not_writable', 'Theme mod "' . $k . '" cannot be changed here.', array('status' => 403));
            }
            if ($k === 'custom_logo' && $v !== null && $v !== 0 && $v !== '') {
                $m = self::media_value($v);
                if (is_wp_error($m)) {
                    return $m;
                }
                $v = absint($v);
            } elseif (is_string($v)) {
                $v = substr(wp_kses_post($v), 0, self::MAX_STRING);
            } elseif (!is_scalar($v) && !is_array($v) && $v !== null) {
                return new WP_Error('smartsite_seo_bad_input', 'Unsupported value for "' . $k . '".', array('status' => 400));
            }
            $before[$k] = get_theme_mod($k, null);
            $after[$k] = $v;
        }
        if ($dry_run) {
            return array('dry_run' => true, 'theme' => get_stylesheet(), 'before' => $before, 'after' => $after);
        }
        $log = self::log_add('theme_mod', get_stylesheet(), $before, $after, $note);
        self::theme_mods_write($after);
        $purge = self::purge_all();
        return array('saved' => true, 'theme' => get_stylesheet(), 'keys' => array_keys($after), 'log_id' => $log, 'purged' => $purge['ran']);
    }

    private static function theme_mods_write($values) {
        foreach ((array) $values as $k => $v) {
            if ($v === null) {
                remove_theme_mod($k);
            } else {
                set_theme_mod($k, $v);
            }
        }
    }

    /* ------------------------------------------------------------------ Elementor */

    public static function elementor_types() {
        return (array) apply_filters('ssb_elementor_post_types', array('page', 'post', 'product', 'porto_builder', 'elementor_library'));
    }

    private static function elementor_post($post_id) {
        $post = get_post(absint($post_id));
        if (!$post || !in_array($post->post_type, self::elementor_types(), true)) {
            return new WP_Error('smartsite_seo_bad_post', 'Post not found or its type is not allowed.', array('status' => 404));
        }
        if (!current_user_can('edit_post', $post->ID)) {
            return new WP_Error('smartsite_seo_forbidden', 'You cannot edit this item.', array('status' => 403));
        }
        return $post;
    }

    private static function elementor_data($post_id) {
        $raw = get_post_meta($post_id, '_elementor_data', true);
        if (is_array($raw)) {
            return $raw;
        }
        $data = json_decode((string) $raw, true);
        if (!is_array($data)) {
            return new WP_Error('smartsite_seo_no_elementor', 'This item has no Elementor data.', array('status' => 404));
        }
        return $data;
    }

    private static function elementor_save($post_id, $data) {
        update_post_meta($post_id, '_elementor_data', wp_slash(wp_json_encode($data)));
        delete_post_meta($post_id, '_elementor_css');
        delete_post_meta($post_id, '_elementor_element_cache');
        clean_post_cache($post_id);
        self::elementor_flush();
    }

    /** Compact outline of the element tree. With $search only elements whose settings contain it. */
    public static function elementor_outline($post_id, $search = '', $element_id = '') {
        $post = self::elementor_post($post_id);
        if (is_wp_error($post)) {
            return $post;
        }
        $data = self::elementor_data($post->ID);
        if (is_wp_error($data)) {
            return $data;
        }
        if ($element_id !== '') {
            $el = self::find_element($data, (string) $element_id);
            return $el === null ? new WP_Error('smartsite_seo_not_found', 'Element not found.', array('status' => 404)) : array('post_id' => $post->ID, 'element' => $el);
        }
        $rows = array();
        $search = strtolower((string) $search);
        self::walk($data, 0, function ($el, $depth) use (&$rows, $search) {
            $settings = isset($el['settings']) && is_array($el['settings']) ? $el['settings'] : array();
            $text = array();
            foreach ($settings as $k => $v) {
                if (is_string($v) && $v !== '' && strlen($v) < 400 && !preg_match('/^(_|.*(typography|color|padding|margin|size|width|height|border|align|position))/', $k)) {
                    $text[$k] = wp_strip_all_tags($v);
                } elseif (is_array($v) && isset($v['url']) && is_string($v['url'])) {
                    $text[$k] = $v['url'];
                }
            }
            if ($search !== '' && strpos(strtolower(wp_json_encode($settings)), $search) === false) {
                return;
            }
            $rows[] = array('depth' => $depth, 'id' => isset($el['id']) ? $el['id'] : '', 'type' => isset($el['widgetType']) ? $el['widgetType'] : (isset($el['elType']) ? $el['elType'] : ''), 'text' => $text);
        });
        return array('post_id' => $post->ID, 'post_type' => $post->post_type, 'title' => get_the_title($post), 'elements' => $rows);
    }

    private static function walk($els, $depth, $cb) {
        foreach ((array) $els as $el) {
            if (!is_array($el)) {
                continue;
            }
            $cb($el, $depth);
            if (!empty($el['elements'])) {
                self::walk($el['elements'], $depth + 1, $cb);
            }
        }
    }

    private static function find_element($els, $id) {
        foreach ((array) $els as $el) {
            if (isset($el['id']) && (string) $el['id'] === $id) {
                return $el;
            }
            if (!empty($el['elements'])) {
                $f = self::find_element($el['elements'], $id);
                if ($f !== null) {
                    return $f;
                }
            }
        }
        return null;
    }

    /** Applies $fn to the element with $id. Returns true when found. */
    private static function map_element(&$els, $id, $fn) {
        foreach ($els as &$el) {
            if (isset($el['id']) && (string) $el['id'] === $id) {
                $el = $fn($el);
                return true;
            }
            if (!empty($el['elements']) && self::map_element($el['elements'], $id, $fn)) {
                return true;
            }
        }
        return false;
    }

    private static function clean_settings($settings) {
        $out = array();
        foreach ((array) $settings as $k => $v) {
            $k = preg_replace('/[^A-Za-z0-9_\-]/', '', (string) $k);
            if ($k === '') {
                continue;
            }
            if (is_string($v)) {
                $v = substr(current_user_can('unfiltered_html') ? $v : wp_kses_post($v), 0, self::MAX_STRING);
            } elseif (is_array($v)) {
                $v = self::clean_settings($v);
            } elseif (!is_scalar($v) && $v !== null) {
                continue;
            }
            $out[$k] = $v;
        }
        return $out;
    }

    /**
     * Merges $settings into one element's settings (only the keys given change).
     * A null value removes a setting. The element's previous settings are logged for undo.
     */
    public static function elementor_update($post_id, $element_id, $settings, $note = '', $dry_run = false) {
        $post = self::elementor_post($post_id);
        if (is_wp_error($post)) {
            return $post;
        }
        $data = self::elementor_data($post->ID);
        if (is_wp_error($data)) {
            return $data;
        }
        if (!is_array($settings) || !$settings) {
            return new WP_Error('smartsite_seo_bad_input', 'Give at least one setting.', array('status' => 400));
        }
        $settings = self::clean_settings($settings);
        $element_id = (string) $element_id;
        $before = null;
        $after = null;
        $found = self::map_element($data, $element_id, function ($el) use ($settings, &$before, &$after) {
            $cur = isset($el['settings']) && is_array($el['settings']) ? $el['settings'] : array();
            $before = $cur;
            foreach ($settings as $k => $v) {
                if ($v === null) {
                    unset($cur[$k]);
                } else {
                    $cur[$k] = $v;
                }
            }
            $el['settings'] = $cur;
            $after = $cur;
            return $el;
        });
        if (!$found) {
            return new WP_Error('smartsite_seo_not_found', 'Element ' . $element_id . ' not found in item ' . $post->ID . '.', array('status' => 404));
        }
        if ($dry_run) {
            return array('dry_run' => true, 'post_id' => $post->ID, 'element_id' => $element_id, 'before' => $before, 'after' => $after);
        }
        $log = self::log_add('elementor', array('post_id' => $post->ID, 'element_id' => $element_id), $before, $after, $note);
        self::elementor_save($post->ID, $data);
        $purge = self::purge_all();
        return array('saved' => true, 'post_id' => $post->ID, 'element_id' => $element_id, 'log_id' => $log, 'purged' => $purge['ran']);
    }

    /** Puts an element's whole settings object back (used by undo). */
    private static function elementor_restore($post_id, $element_id, $settings, $note) {
        $post = self::elementor_post($post_id);
        if (is_wp_error($post)) {
            return $post;
        }
        $data = self::elementor_data($post->ID);
        if (is_wp_error($data)) {
            return $data;
        }
        $prev = null;
        $found = self::map_element($data, $element_id, function ($el) use ($settings, &$prev) {
            $prev = isset($el['settings']) ? $el['settings'] : array();
            $el['settings'] = is_array($settings) ? $settings : array();
            return $el;
        });
        if (!$found) {
            return new WP_Error('smartsite_seo_not_found', 'Element not found any more.', array('status' => 404));
        }
        self::log_add('elementor', array('post_id' => $post->ID, 'element_id' => $element_id), $prev, $settings, $note);
        self::elementor_save($post->ID, $data);
        self::purge_all();
        return array('saved' => true, 'restored' => true, 'post_id' => $post->ID, 'element_id' => $element_id);
    }

    public static function elementor_flush() {
        $done = false;
        try {
            if (class_exists('\Elementor\Plugin') && isset(\Elementor\Plugin::$instance->files_manager)) {
                \Elementor\Plugin::$instance->files_manager->clear_cache();
                $done = true;
            }
        } catch (\Throwable $e) {
            $done = false;
        }
        return $done;
    }

    /* ------------------------------------------------------------------ cache */

    public static function purge_all() {
        $ran = array();
        if (has_action('litespeed_purge_all')) {
            do_action('litespeed_purge_all', 'SmartSite SEO Bridge');
            $ran[] = 'litespeed';
        }
        if (function_exists('rocket_clean_domain')) {
            rocket_clean_domain();
            $ran[] = 'wp-rocket';
        }
        if (function_exists('w3tc_flush_all')) {
            w3tc_flush_all();
            $ran[] = 'w3-total-cache';
        }
        if (function_exists('wp_cache_clear_cache')) {
            wp_cache_clear_cache();
            $ran[] = 'wp-super-cache';
        }
        if (self::elementor_flush()) {
            $ran[] = 'elementor-css';
        }
        wp_cache_flush();
        $ran[] = 'object-cache';
        return array('purged' => true, 'ran' => $ran);
    }

    public static function purge_url($url) {
        $url = esc_url_raw((string) $url);
        $host = wp_parse_url(home_url(), PHP_URL_HOST);
        if ($url === '' || wp_parse_url($url, PHP_URL_HOST) !== $host) {
            return new WP_Error('smartsite_seo_bad_url', 'Give a full URL on this site.', array('status' => 400));
        }
        $ran = array();
        if (has_action('litespeed_purge_url')) {
            do_action('litespeed_purge_url', $url);
            $ran[] = 'litespeed';
        }
        $post_id = url_to_postid($url);
        if ($post_id) {
            clean_post_cache($post_id);
            if (has_action('litespeed_purge_post')) {
                do_action('litespeed_purge_post', $post_id);
            }
            $ran[] = 'post-cache';
        }
        return array('purged' => true, 'url' => $url, 'ran' => $ran);
    }

    /* ------------------------------------------------------------------ WordPress / WooCommerce options */

    /** Options that may never be changed here, whatever the filters say. */
    private static function option_blocked($name) {
        $hard = array('siteurl', 'home', 'admin_email', 'new_admin_email', 'users_can_register', 'default_role', 'active_plugins', 'active_sitewide_plugins', 'template', 'stylesheet', 'wp_user_roles', 'cron', 'auth_key', 'secure_auth_key', 'logged_in_key', 'nonce_key', self::LOG, self::PORTO_OPTION);
        if (in_array($name, $hard, true)) {
            return true;
        }
        return (bool) preg_match('/(key|secret|token|password|passwd|salt|license|api_|_api|credential|private)/i', $name);
    }

    public static function option_allowed($name) {
        $name = (string) $name;
        if ($name === '' || self::option_blocked($name)) {
            return false;
        }
        $exact = array(
            'blogname', 'blogdescription', 'site_icon', 'site_logo', 'timezone_string', 'date_format', 'time_format', 'start_of_week', 'posts_per_page', 'show_on_front', 'page_on_front', 'page_for_posts',
            'woocommerce_store_address', 'woocommerce_store_address_2', 'woocommerce_store_city', 'woocommerce_store_postcode', 'woocommerce_default_country', 'woocommerce_currency',
            'woocommerce_price_thousand_sep', 'woocommerce_price_decimal_sep', 'woocommerce_price_num_decimals', 'woocommerce_currency_pos',
            'woocommerce_demo_store', 'woocommerce_demo_store_notice', 'woocommerce_email_from_name', 'woocommerce_email_from_address', 'woocommerce_email_footer_text',
            'woocommerce_shop_page_id', 'woocommerce_cart_page_id', 'woocommerce_checkout_page_id', 'woocommerce_myaccount_page_id', 'woocommerce_terms_page_id',
            'woocommerce_catalog_rows', 'woocommerce_catalog_columns', 'woocommerce_enable_reviews', 'woocommerce_review_rating_required',
        );
        $exact = (array) apply_filters('ssb_control_writable_options', $exact);
        return (bool) apply_filters('ssb_control_option_allowed', in_array($name, $exact, true), $name);
    }

    public static function option_get($names) {
        $out = array();
        foreach ((array) $names as $n) {
            $n = (string) $n;
            if (self::option_blocked($n)) {
                $out[$n] = array('error' => 'protected');
                continue;
            }
            $out[$n] = array('value' => get_option($n, null), 'writable' => self::option_allowed($n));
        }
        return array('options' => $out);
    }

    public static function option_set($values, $note = '', $dry_run = false) {
        if (!is_array($values) || !$values) {
            return new WP_Error('smartsite_seo_bad_input', 'Give at least one option and value.', array('status' => 400));
        }
        foreach ($values as $n => $v) {
            if (!self::option_allowed((string) $n)) {
                return new WP_Error('smartsite_seo_not_writable', 'Option "' . $n . '" is not on the writable list.', array('status' => 403));
            }
        }
        if ($dry_run) {
            $plan = array();
            foreach ($values as $n => $v) {
                $plan[$n] = array('before' => get_option($n, null), 'after' => $v);
            }
            return array('dry_run' => true, 'changes' => $plan);
        }
        $done = array();
        foreach ($values as $n => $v) {
            $r = self::option_write((string) $n, $v, $note, false);
            if (is_wp_error($r)) {
                return $r;
            }
            $done[$n] = $r['log_id'];
        }
        $purge = self::purge_all();
        return array('saved' => true, 'log_ids' => $done, 'purged' => $purge['ran']);
    }

    private static function option_write($name, $value, $note, $purge) {
        if (!self::option_allowed($name)) {
            return new WP_Error('smartsite_seo_not_writable', 'Option "' . $name . '" is not on the writable list.', array('status' => 403));
        }
        if (is_string($value)) {
            $value = substr(wp_kses_post($value), 0, self::MAX_STRING);
        } elseif (!is_scalar($value) && !is_array($value) && $value !== null) {
            return new WP_Error('smartsite_seo_bad_input', 'Unsupported value.', array('status' => 400));
        }
        $before = get_option($name, null);
        $log = self::log_add('option', $name, $before, $value, $note);
        if ($value === null) {
            delete_option($name);
        } else {
            update_option($name, $value);
        }
        if ($purge) {
            self::purge_all();
        }
        return array('saved' => true, 'option' => $name, 'log_id' => $log);
    }
}
