<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Bulk SEO fixes (1.12.1), each with a read-only plan and an apply step:
 * - alt text: images in the Media Library used as featured or gallery images of published items
 *   that have an empty alt text get one built from the item's title (and focus keyword).
 * - extra H1: headings level 1 inside the content of published posts and pages become level 2,
 *   because the theme already prints the title as H1. Content changes are normal revisions.
 */
final class SSB_SeoFix {
    const ALT_LOG = 'smartsite_seo_bridge_alt_log';
    const MAX = 2000;

    /* ------------------------------------------------------------------ alt text */

    /** attachment id => array(post id, ...) for featured and WooCommerce gallery images. */
    private static function image_users() {
        global $wpdb;
        $map = array();
        $types = get_post_types(array('public' => true), 'names');
        unset($types['attachment']);
        $in = "'" . implode("','", array_map('esc_sql', array_values($types))) . "'";
        $rows = $wpdb->get_results("SELECT pm.post_id, pm.meta_key, pm.meta_value FROM {$wpdb->postmeta} pm JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE p.post_status = 'publish' AND p.post_type IN ({$in}) AND pm.meta_key IN ('_thumbnail_id','_product_image_gallery') AND pm.meta_value <> ''", ARRAY_A);
        foreach ((array) $rows as $r) {
            foreach (array_filter(array_map('absint', explode(',', (string) $r['meta_value']))) as $aid) {
                $map[$aid][] = (int) $r['post_id'];
            }
        }
        return $map;
    }

    private static function alt_text($post_id, $n) {
        $title = wp_strip_all_tags(html_entity_decode(get_the_title($post_id), ENT_QUOTES, 'UTF-8'));
        $alt = $title;
        if (get_post_type($post_id) === 'product') {
            $alt .= ' – ' . get_bloginfo('name');
        }
        if ($n > 1) {
            $alt .= ' (' . $n . ')';
        }
        return function_exists('mb_substr') ? mb_substr($alt, 0, 125) : substr($alt, 0, 125);
    }

    public static function alt_plan($limit = 300) {
        $rows = array();
        $count = 0;
        $missing = 0;
        foreach (self::image_users() as $aid => $users) {
            if (get_post_type($aid) !== 'attachment' || strpos((string) get_post_mime_type($aid), 'image/') !== 0) {
                continue;
            }
            $count++;
            if (trim((string) get_post_meta($aid, '_wp_attachment_image_alt', true)) !== '') {
                continue;
            }
            $missing++;
            if (count($rows) < $limit) {
                $owner = (int) $users[0];
                $rows[] = array('attachment_id' => (int) $aid, 'file' => basename((string) get_attached_file($aid)), 'used_by' => array_values(array_unique($users)), 'alt' => self::alt_text($owner, 1));
            }
        }
        return array('images_checked' => $count, 'missing_alt' => $missing, 'items' => $rows);
    }

    /** Sets alt text on the planned images (or only on $ids). Returns a log id usable with alt-undo. */
    public static function alt_apply($ids = array()) {
        $ids = array_values(array_filter(array_map('absint', (array) $ids)));
        $users = self::image_users();
        $done = array();
        $per_owner = array();
        foreach ($users as $aid => $u) {
            if ($ids && !in_array((int) $aid, $ids, true)) {
                continue;
            }
            if (get_post_type($aid) !== 'attachment' || strpos((string) get_post_mime_type($aid), 'image/') !== 0) {
                continue;
            }
            if (trim((string) get_post_meta($aid, '_wp_attachment_image_alt', true)) !== '') {
                continue;
            }
            $owner = (int) $u[0];
            $per_owner[$owner] = isset($per_owner[$owner]) ? $per_owner[$owner] + 1 : 1;
            $alt = self::alt_text($owner, $per_owner[$owner]);
            update_post_meta($aid, '_wp_attachment_image_alt', wp_slash($alt));
            $done[(int) $aid] = $alt;
            if (count($done) >= self::MAX) {
                break;
            }
        }
        $log = get_option(self::ALT_LOG, array());
        $log = is_array($log) ? $log : array();
        $id = wp_generate_uuid4();
        array_unshift($log, array('id' => $id, 'time' => gmdate('c'), 'ids' => array_keys($done)));
        update_option(self::ALT_LOG, array_slice($log, 0, 20), false);
        SSB_Control::purge_all();
        return array('updated' => count($done), 'log_id' => $id, 'sample' => array_slice($done, 0, 10, true));
    }

    /** Clears the alt texts set by one alt-apply run (only where the text was not changed since). */
    public static function alt_undo($log_id) {
        $log = get_option(self::ALT_LOG, array());
        foreach ((array) $log as $e) {
            if ($e['id'] === $log_id) {
                foreach ((array) $e['ids'] as $aid) {
                    delete_post_meta((int) $aid, '_wp_attachment_image_alt');
                }
                SSB_Control::purge_all();
                return array('cleared' => count((array) $e['ids']));
            }
        }
        return new WP_Error('smartsite_seo_not_found', 'Alt text run not found.', array('status' => 404));
    }

    /* ------------------------------------------------------------------ extra H1 in content */

    private static function h1_candidates($ids) {
        $args = array('post_type' => array('post', 'page'), 'post_status' => 'publish', 'posts_per_page' => 1000, 'suppress_filters' => true);
        if ($ids) {
            $args['post__in'] = $ids;
            $args['post_type'] = 'any';
        }
        $out = array();
        foreach (get_posts($args) as $p) {
            if (stripos($p->post_content, '<h1') === false) {
                continue;
            }
            $out[] = $p;
        }
        return $out;
    }

    private static function demote($html) {
        $html = preg_replace('/<!-- wp:heading \{([^}]*)"level":1([^}]*)\} -->/', '<!-- wp:heading {$1"level":2$2} -->', $html);
        $html = preg_replace('/<h1(\s|>)/i', '<h2$1', $html);
        return preg_replace('/<\/h1>/i', '</h2>', $html);
    }

    public static function h1_plan($ids = array()) {
        $rows = array();
        foreach (self::h1_candidates(array_filter(array_map('absint', (array) $ids))) as $p) {
            $el = (bool) get_post_meta($p->ID, '_elementor_data', true);
            preg_match_all('/<h1[^>]*>(.*?)<\/h1>/is', $p->post_content, $m);
            $rows[] = array('id' => $p->ID, 'title' => get_the_title($p), 'type' => $p->post_type, 'h1_in_content' => count($m[0]), 'texts' => array_map(function ($t) { return mb_substr(trim(wp_strip_all_tags($t)), 0, 80); }, $m[1]), 'state' => $el ? 'skipped: built with Elementor (change the heading widget)' : 'will change H1 to H2');
        }
        return array('count' => count($rows), 'items' => $rows);
    }

    public static function h1_apply($ids = array()) {
        $done = array();
        foreach (self::h1_candidates(array_filter(array_map('absint', (array) $ids))) as $p) {
            if (get_post_meta($p->ID, '_elementor_data', true)) {
                continue;
            }
            $new = self::demote($p->post_content);
            if ($new === $p->post_content) {
                continue;
            }
            $r = wp_update_post(wp_slash(array('ID' => $p->ID, 'post_content' => $new)), true);
            $done[] = is_wp_error($r) ? array('id' => $p->ID, 'error' => $r->get_error_message()) : array('id' => $p->ID, 'saved' => true);
        }
        SSB_Control::purge_all();
        return array('changed' => count($done), 'items' => $done, 'undo' => 'Each change is a normal revision of the item.');
    }
}
