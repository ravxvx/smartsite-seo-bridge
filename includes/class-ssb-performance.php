<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Speed tools for administrators and connected tools (1.12.0):
 * a read-only performance report, LiteSpeed Cache settings with undo,
 * and a search of option names so plugin settings can be found.
 *
 * LiteSpeed writes go through LiteSpeed's own settings API when it is available, so related files
 * (object-cache.php drop-in, .htaccess rules) are updated exactly as when saving in wp-admin.
 * Every write is logged in the site control change log and can be undone with control-undo.
 */
final class SSB_Performance {
    const LS_PREFIX = 'litespeed.conf.';

    /* ------------------------------------------------------------------ report */

    public static function report($probe = false) {
        global $wpdb;
        $out = array(
            'php' => array(
                'version' => PHP_VERSION,
                'memory_limit' => ini_get('memory_limit'),
                'max_execution_time' => ini_get('max_execution_time'),
                'wp_memory_limit' => defined('WP_MEMORY_LIMIT') ? WP_MEMORY_LIMIT : null,
                'extensions' => array(
                    'redis' => class_exists('Redis'),
                    'memcached' => class_exists('Memcached'),
                    'apcu' => function_exists('apcu_fetch'),
                    'imagick' => extension_loaded('imagick'),
                ),
                'opcache' => self::opcache(),
            ),
            'wordpress' => array(
                'version' => get_bloginfo('version'),
                'environment' => function_exists('wp_get_environment_type') ? wp_get_environment_type() : null,
                'wp_debug' => defined('WP_DEBUG') && WP_DEBUG,
                'wp_debug_log' => defined('WP_DEBUG_LOG') && WP_DEBUG_LOG,
                'script_debug' => defined('SCRIPT_DEBUG') && SCRIPT_DEBUG,
                'disable_wp_cron' => defined('DISABLE_WP_CRON') && DISABLE_WP_CRON,
                'active_plugins' => count((array) get_option('active_plugins', array())),
                'external_object_cache' => (bool) wp_using_ext_object_cache(),
                'object_cache_dropin' => file_exists(WP_CONTENT_DIR . '/object-cache.php'),
                'advanced_cache_dropin' => file_exists(WP_CONTENT_DIR . '/advanced-cache.php'),
            ),
            'object_cache_servers' => array(
                'redis_127.0.0.1:6379' => self::port_open('127.0.0.1', 6379),
                'memcached_127.0.0.1:11211' => self::port_open('127.0.0.1', 11211),
            ),
            'database' => self::db_report(),
            'litespeed' => self::litespeed_summary(),
            'dev_mode_flags' => self::dev_mode_flags(),
        );
        if ($probe) {
            $out['self_probe'] = self::self_probe();
        }
        return $out;
    }

    private static function opcache() {
        if (!function_exists('opcache_get_status')) {
            return array('available' => false);
        }
        try {
            $s = @opcache_get_status(false);
        } catch (\Throwable $e) {
            $s = false;
        }
        if (!is_array($s)) {
            return array('available' => true, 'enabled' => false, 'note' => 'opcache_get_status returned nothing (disabled or restricted).');
        }
        $mem = isset($s['memory_usage']) ? $s['memory_usage'] : array();
        $st = isset($s['opcache_statistics']) ? $s['opcache_statistics'] : array();
        return array(
            'available' => true,
            'enabled' => !empty($s['opcache_enabled']),
            'used_mb' => isset($mem['used_memory']) ? round($mem['used_memory'] / 1048576, 1) : null,
            'free_mb' => isset($mem['free_memory']) ? round($mem['free_memory'] / 1048576, 1) : null,
            'hit_rate' => isset($st['opcache_hit_rate']) ? round($st['opcache_hit_rate'], 1) : null,
            'cached_scripts' => isset($st['num_cached_scripts']) ? (int) $st['num_cached_scripts'] : null,
        );
    }

    private static function port_open($host, $port) {
        $errno = 0;
        $errstr = '';
        $fp = @fsockopen($host, (int) $port, $errno, $errstr, 0.5);
        if ($fp) {
            fclose($fp);
            return true;
        }
        return false;
    }

    private static function db_report() {
        global $wpdb;
        $autoload_where = "autoload IN ('yes','on','auto-on','auto')";
        $size = (int) $wpdb->get_var("SELECT SUM(LENGTH(option_value)) FROM {$wpdb->options} WHERE {$autoload_where}");
        $top = $wpdb->get_results("SELECT option_name, LENGTH(option_value) AS bytes FROM {$wpdb->options} WHERE {$autoload_where} ORDER BY bytes DESC LIMIT 12", ARRAY_A);
        $transients = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_%'");
        $out = array(
            'autoload_kb' => round($size / 1024, 1),
            'autoload_largest' => array_map(function ($r) {
                return array('option' => $r['option_name'], 'kb' => round(((int) $r['bytes']) / 1024, 1));
            }, (array) $top),
            'transients' => $transients,
            'posts' => (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts}"),
            'revisions' => (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'revision'"),
            'postmeta' => (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->postmeta}"),
        );
        $as = $wpdb->prefix . 'actionscheduler_actions';
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $as)) === $as) {
            $rows = $wpdb->get_results("SELECT status, COUNT(*) AS n FROM {$as} GROUP BY status", ARRAY_A);
            $by = array();
            foreach ((array) $rows as $r) {
                $by[$r['status']] = (int) $r['n'];
            }
            $out['action_scheduler'] = $by;
            $out['action_scheduler_past_due'] = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$as} WHERE status = 'pending' AND scheduled_date_gmt < %s", gmdate('Y-m-d H:i:s', time() - 600)));
        }
        return $out;
    }

    /** Admin bar entries and constants that look like a development / staging mode. */
    private static function dev_mode_flags() {
        $flags = array();
        if (function_exists('wp_get_environment_type') && wp_get_environment_type() !== 'production') {
            $flags[] = 'WP_ENVIRONMENT_TYPE=' . wp_get_environment_type();
        }
        foreach (array('WP_DEBUG', 'SCRIPT_DEBUG', 'JETPACK_DEV_DEBUG', 'WP_LOCAL_DEV', 'WC_GLA_DEBUG') as $c) {
            if (defined($c) && constant($c)) {
                $flags[] = $c;
            }
        }
        if (class_exists('Jetpack') && method_exists('Jetpack', 'is_development_mode')) {
            try {
                if (call_user_func(array('Jetpack', 'is_development_mode'))) {
                    $flags[] = 'jetpack_offline_mode';
                }
            } catch (\Throwable $e) {
                // ignore
            }
        }
        foreach (array('litespeed.conf.debug', 'litespeed.conf.debug-disable_all', 'litespeed.conf.optm-guest_only') as $o) {
            $v = get_option($o, null);
            if ($v !== null && $v !== '' && $v !== '0' && $v !== 0 && $v !== false) {
                $flags[] = $o . '=' . (is_scalar($v) ? (string) $v : wp_json_encode($v));
            }
        }
        $flags = array_merge($flags, self::admin_bar_dev_nodes());
        return $flags;
    }

    private static function admin_bar_dev_nodes() {
        $found = array();
        try {
            if (!class_exists('WP_Admin_Bar')) {
                require_once ABSPATH . WPINC . '/class-wp-admin-bar.php';
            }
            $bar = new WP_Admin_Bar();
            ob_start();
            $bar->initialize();
            do_action_ref_array('admin_bar_menu', array(&$bar));
            ob_end_clean();
            foreach ((array) $bar->get_nodes() as $node) {
                $text = wp_strip_all_tags((string) $node->title) . ' ' . (string) $node->id;
                if (preg_match('/develop|dev[\s_-]?mode|staging|maintenance|coming soon|debug/i', $text)) {
                    $found[] = 'admin_bar:' . $node->id . ' "' . trim(wp_strip_all_tags((string) $node->title)) . '"' . ($node->parent ? ' (parent ' . $node->parent . ')' : '');
                }
            }
        } catch (\Throwable $e) {
            if (ob_get_level()) {
                ob_end_clean();
            }
            $found[] = 'admin_bar: could not be built (' . $e->getMessage() . ')';
        }
        return $found;
    }

    /** Time to first byte of a few uncached pages, measured from the server itself. */
    private static function self_probe() {
        $urls = array(home_url('/'));
        $shop = function_exists('wc_get_page_permalink') ? wc_get_page_permalink('shop') : '';
        if ($shop) {
            $urls[] = $shop;
        }
        $p = get_posts(array('post_type' => 'product', 'numberposts' => 1, 'post_status' => 'publish'));
        if ($p) {
            $urls[] = get_permalink($p[0]);
        }
        $out = array();
        foreach ($urls as $u) {
            $u2 = add_query_arg('ssb_probe', wp_generate_password(6, false), $u);
            $t = microtime(true);
            $r = wp_remote_get($u2, array('timeout' => 20, 'sslverify' => false, 'redirection' => 0, 'headers' => array('Cache-Control' => 'no-cache')));
            $ms = (int) round((microtime(true) - $t) * 1000);
            $out[] = array(
                'url' => $u,
                'ms' => $ms,
                'status' => is_wp_error($r) ? $r->get_error_message() : wp_remote_retrieve_response_code($r),
                'cache' => is_wp_error($r) ? null : wp_remote_retrieve_header($r, 'x-litespeed-cache'),
            );
        }
        return $out;
    }

    /* ------------------------------------------------------------------ LiteSpeed Cache */

    public static function litespeed_active() {
        return defined('LSCWP_V') || class_exists('\LiteSpeed\Core');
    }

    /** Key settings that matter for speed, in one short map. */
    private static function litespeed_summary() {
        if (!self::litespeed_active()) {
            return array('active' => false);
        }
        $keys = array('cache', 'cache-priv', 'cache-mobile', 'cache-browser', 'cache-ttl_pub', 'object', 'object-kind', 'object-host', 'object-port', 'crawler', 'guest', 'optm-css_min', 'optm-css_comb', 'optm-ucss', 'optm-ccss', 'optm-css_async', 'optm-js_min', 'optm-js_comb', 'optm-js_defer', 'optm-html_min', 'optm-ggfonts_async', 'optm-emoji_rm', 'media-lazy', 'media-iframe_lazy', 'debug', 'debug-disable_all');
        $vals = array();
        foreach ($keys as $k) {
            $vals[$k] = get_option(self::LS_PREFIX . $k, null);
        }
        return array('active' => true, 'version' => defined('LSCWP_V') ? LSCWP_V : null, 'settings' => $vals);
    }

    /** Settings that may be written: cache, object cache, crawler, page optimisation, media, guest mode, debug switch. */
    public static function litespeed_writable($key) {
        $key = (string) $key;
        if ($key === '' || preg_match('/(user|pswd|pass|key|token|secret|api|cdn|qc_|quic)/i', $key)) {
            return false;
        }
        $exact = array('cache', 'esi', 'guest', 'guest_optm', 'debug', 'debug-disable_all', 'object');
        if (in_array($key, $exact, true)) {
            return true;
        }
        $prefixes = (array) apply_filters('ssb_litespeed_writable_prefixes', array('cache-', 'object-', 'crawler', 'optm-', 'media-', 'purge-', 'esi-'));
        foreach ($prefixes as $p) {
            if ($p !== '' && strpos($key, $p) === 0) {
                return true;
            }
        }
        return false;
    }

    public static function litespeed_get($search = '', $keys = array()) {
        if (!self::litespeed_active()) {
            return new WP_Error('smartsite_seo_no_litespeed', 'LiteSpeed Cache is not active on this site.', array('status' => 404));
        }
        global $wpdb;
        $keys = array_values(array_filter(array_map('strval', (array) $keys)));
        if ($keys) {
            $out = array();
            foreach ($keys as $k) {
                $out[$k] = array('value' => get_option(self::LS_PREFIX . $k, null), 'writable' => self::litespeed_writable($k));
            }
            return array('values' => $out);
        }
        $rows = $wpdb->get_results($wpdb->prepare("SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_name", $wpdb->esc_like(self::LS_PREFIX) . '%'), ARRAY_A);
        $search = strtolower((string) $search);
        $list = array();
        foreach ((array) $rows as $r) {
            $k = substr($r['option_name'], strlen(self::LS_PREFIX));
            if ($search !== '' && strpos(strtolower($k), $search) === false) {
                continue;
            }
            $w = self::litespeed_writable($k);
            $v = get_option($r['option_name']);
            $list[] = array('key' => $k, 'writable' => $w, 'value' => $w ? self::short($v) : '(hidden)');
        }
        return array('count' => count($list), 'settings' => $list);
    }

    private static function short($v) {
        if (is_scalar($v) || $v === null) {
            $s = (string) $v;
            return strlen($s) > 200 ? substr($s, 0, 200) . '…' : $v;
        }
        $j = (string) wp_json_encode($v);
        return strlen($j) > 400 ? substr($j, 0, 400) . '…' : $v;
    }

    /**
     * Sets LiteSpeed settings (keys without the "litespeed.conf." prefix).
     * Values are cast to the type of the current value. Logged for control-undo.
     */
    public static function litespeed_set($values, $note = '', $dry_run = false) {
        if (!self::litespeed_active()) {
            return new WP_Error('smartsite_seo_no_litespeed', 'LiteSpeed Cache is not active on this site.', array('status' => 404));
        }
        if (!is_array($values) || !$values) {
            return new WP_Error('smartsite_seo_bad_input', 'Give at least one setting and value.', array('status' => 400));
        }
        $before = array();
        $after = array();
        foreach ($values as $k => $v) {
            $k = (string) $k;
            if (strpos($k, self::LS_PREFIX) === 0) {
                $k = substr($k, strlen(self::LS_PREFIX));
            }
            if (!self::litespeed_writable($k)) {
                return new WP_Error('smartsite_seo_not_writable', 'LiteSpeed setting "' . $k . '" is not on the writable list.', array('status' => 403));
            }
            $cur = get_option(self::LS_PREFIX . $k, null);
            if ($cur === null) {
                return new WP_Error('smartsite_seo_unknown_setting', 'LiteSpeed setting "' . $k . '" does not exist on this site. Use litespeed-get to list the keys.', array('status' => 404));
            }
            $before[$k] = $cur;
            $after[$k] = self::cast_like($v, $cur);
        }
        if ($dry_run) {
            return array('dry_run' => true, 'before' => $before, 'after' => $after);
        }
        $log = SSB_Control::log_external('litespeed', 'litespeed', $before, $after, $note);
        $how = self::litespeed_apply($after);
        $purge = SSB_Control::purge_all();
        $check = array();
        foreach (array_keys($after) as $k) {
            $check[$k] = get_option(self::LS_PREFIX . $k, null);
        }
        return array('saved' => true, 'method' => $how, 'log_id' => $log, 'now' => $check, 'purged' => $purge['ran'], 'object_cache_dropin' => file_exists(WP_CONTENT_DIR . '/object-cache.php'));
    }

    /** Used by control-undo. */
    public static function litespeed_restore($values, $note) {
        $cur = array();
        foreach ((array) $values as $k => $v) {
            $cur[$k] = get_option(self::LS_PREFIX . $k, null);
        }
        SSB_Control::log_external('litespeed', 'litespeed', $cur, $values, $note);
        $how = self::litespeed_apply((array) $values);
        SSB_Control::purge_all();
        return array('saved' => true, 'restored' => true, 'method' => $how, 'keys' => array_keys((array) $values));
    }

    private static function cast_like($v, $cur) {
        if (is_bool($cur)) {
            return (bool) $v;
        }
        if (is_int($cur)) {
            return (int) $v;
        }
        if (is_array($cur)) {
            if (is_array($v)) {
                return array_values(array_map('sanitize_text_field', array_map('strval', $v)));
            }
            return array_values(array_filter(array_map('trim', preg_split('/[\r\n,]+/', (string) $v))));
        }
        if (is_bool($v)) {
            return $v ? 1 : 0;
        }
        if (is_array($v)) {
            return array_values(array_map('sanitize_text_field', array_map('strval', $v)));
        }
        return sanitize_text_field((string) $v);
    }

    /** Saves through LiteSpeed's settings API (updates drop-ins and rules); falls back to update_option. */
    private static function litespeed_apply($values) {
        try {
            if (class_exists('\LiteSpeed\Conf')) {
                $c = \LiteSpeed\Conf::cls();
                if (method_exists($c, 'update_confs')) {
                    $c->update_confs($values);
                    return 'litespeed_api';
                }
            }
        } catch (\Throwable $e) {
            // fall through
        }
        foreach ($values as $k => $v) {
            update_option(self::LS_PREFIX . $k, $v);
        }
        do_action('litespeed_update_confs', $values);
        return 'update_option';
    }

    /* ------------------------------------------------------------------ option search */

    /** Option names containing $search, with short values; secrets are hidden. */
    public static function options_search($search, $limit = 50) {
        global $wpdb;
        $search = (string) $search;
        if (strlen($search) < 3) {
            return new WP_Error('smartsite_seo_bad_input', 'Search needs at least 3 characters.', array('status' => 400));
        }
        $limit = max(1, min(200, (int) $limit));
        $rows = $wpdb->get_results($wpdb->prepare("SELECT option_name, autoload, LENGTH(option_value) AS bytes FROM {$wpdb->options} WHERE option_name LIKE %s AND option_name NOT LIKE %s ORDER BY option_name LIMIT %d", '%' . $wpdb->esc_like($search) . '%', $wpdb->esc_like('_transient') . '%', $limit), ARRAY_A);
        $out = array();
        foreach ((array) $rows as $r) {
            $n = $r['option_name'];
            $secret = (bool) preg_match('/(key|secret|token|password|passwd|salt|license|credential|private|auth)/i', $n);
            $out[] = array(
                'option' => $n,
                'autoload' => $r['autoload'],
                'kb' => round(((int) $r['bytes']) / 1024, 1),
                'writable' => SSB_Control::option_allowed($n),
                'value' => $secret ? '(hidden)' : self::short(get_option($n)),
            );
        }
        return array('count' => count($out), 'options' => $out);
    }

    /* ------------------------------------------------------------------ allow-list additions */

    /** Speed-related options that set-options may change (Site Kit modules, WooCommerce extras). */
    public static function extra_writable_options($list) {
        $extra = array(
            'googlesitekit_active_modules',
            'woocommerce_feature_order_attribution_enabled',
            'woocommerce_allow_tracking',
            'woocommerce_cart_redirect_after_add',
            'woocommerce_enable_ajax_add_to_cart',
            'WPLANG',
        );
        return array_merge((array) $list, $extra);
    }

    /** Option-name prefixes that set-options may change (settings arrays of plugins, never secrets). */
    public static function prefix_writable($allowed, $name) {
        if ($allowed) {
            return true;
        }
        $prefixes = (array) apply_filters('ssb_control_writable_prefixes', array('googlesitekit_sign-in-with-google', 'googlesitekit_siwg'));
        foreach ($prefixes as $p) {
            if ($p !== '' && strpos($name, $p) === 0) {
                return true;
            }
        }
        return false;
    }
}
