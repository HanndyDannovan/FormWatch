<?php
if (!defined('ABSPATH')) { exit; }

/** Lists the site's forms (per page they appear on) so the dashboard can import them with one click. */
class FW_Discovery {
    public static function active_form_plugins() {
        $p = array();
        if (defined('WPCF7_VERSION')) { $p[] = 'Contact Form 7'; }
        if (function_exists('wpforms')) { $p[] = 'WPForms'; }
        if (class_exists('GFForms')) { $p[] = 'Gravity Forms'; }
        if (defined('FLUENTFORM')) { $p[] = 'Fluent Forms'; }
        if (defined('ELEMENTOR_PRO_VERSION')) { $p[] = 'Elementor Pro Forms'; }
        if (class_exists('Ninja_Forms')) { $p[] = 'Ninja Forms'; }
        return $p;
    }

    /** @return array[] each: plugin, form_id, title, page_url, page_title, selector, supported, note */
    public static function list_forms() {
        $out = array();
        foreach (array('cf7', 'wpforms', 'gravity', 'fluent', 'elementor', 'ninja') as $m) {
            try { $out = array_merge($out, self::$m()); } catch (\Throwable $e) { /* skip a broken plugin */ }
        }
        return $out;
    }

    private static function item($plugin, $id, $title, $selector, array $pages, $supported = true, $note = '') {
        $rows = array();
        if (!$pages) { $pages = array(array('url' => '', 'title' => '(not found in any page — set the page URL when importing)')); }
        foreach ($pages as $p) {
            $rows[] = array('plugin' => $plugin, 'form_id' => (string) $id, 'title' => (string) $title, 'page_url' => $p['url'], 'page_title' => $p['title'], 'selector' => $selector, 'supported' => $supported, 'note' => $note);
        }
        return $rows;
    }

    /**
     * Find published pages that embed a form. $alternatives = list of token-lists; a post matches when ALL tokens of ANY list
     * appear in its content (or its Elementor data, where quotes are JSON-escaped).
     */
    private static function pages(array $alternatives, $limit = 6) {
        global $wpdb;
        $ids = array();
        foreach ($alternatives as $tokens) {
            $c = array(); $a1 = array(); $a2 = array();
            foreach ($tokens as $t) {
                $c[]  = $wpdb->prepare("p.post_content LIKE %s", '%' . $wpdb->esc_like($t) . '%');
                $e    = '%' . $wpdb->esc_like(str_replace('"', '\\"', $t)) . '%';
                $a1[] = $wpdb->prepare("m.meta_value LIKE %s", $e);
            }
            $sql = "SELECT DISTINCT p.ID FROM {$wpdb->posts} p WHERE p.post_status = 'publish' AND p.post_type NOT IN ('revision','nav_menu_item','wpcf7_contact_form','wpforms','elementor_library') AND (" . implode(' AND ', $c) . ") LIMIT $limit";
            foreach ((array) $wpdb->get_col($sql) as $id) { $ids[(int) $id] = true; }
            $sql = "SELECT DISTINCT p.ID FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} m ON m.post_id = p.ID WHERE p.post_status = 'publish' AND m.meta_key = '_elementor_data' AND " . implode(' AND ', $a1) . " LIMIT $limit";
            foreach ((array) $wpdb->get_col($sql) as $id) { $ids[(int) $id] = true; }
        }
        $pages = array();
        foreach (array_slice(array_keys($ids), 0, $limit) as $id) { $pages[] = array('url' => get_permalink($id), 'title' => get_the_title($id)); }
        return $pages;
    }

    private static function cf7() {
        if (!defined('WPCF7_VERSION')) { return array(); }
        $out = array();
        foreach (get_posts(array('post_type' => 'wpcf7_contact_form', 'numberposts' => 200, 'post_status' => 'publish')) as $f) {
            $hash = (string) get_post_meta($f->ID, '_hash', true);
            $alts = array(array('contact-form-7', 'id="' . $f->ID . '"'));
            if ($hash !== '') { $alts[] = array('contact-form-7', 'id="' . substr($hash, 0, 7) . '"'); $alts[] = array('contact-form-7', 'id="' . $hash . '"'); }
            $out = array_merge($out, self::item('Contact Form 7', $f->ID, $f->post_title, 'field=_wpcf7:' . $f->ID, self::pages($alts)));
        }
        return $out;
    }
    private static function wpforms() {
        if (!function_exists('wpforms')) { return array(); }
        $out = array();
        foreach (get_posts(array('post_type' => 'wpforms', 'numberposts' => 200, 'post_status' => 'publish')) as $f) {
            $alts = array(array('[wpforms', 'id="' . $f->ID . '"'), array('wpforms', '"formId":"' . $f->ID . '"'));
            $out = array_merge($out, self::item('WPForms', $f->ID, $f->post_title, 'field=wpforms[id]:' . $f->ID, self::pages($alts)));
        }
        return $out;
    }
    private static function gravity() {
        if (!class_exists('GFAPI')) { return array(); }
        $out = array();
        foreach ((array) GFAPI::get_forms() as $f) {
            $alts = array(array('[gravityform', 'id="' . $f['id'] . '"'), array('gravityforms/form', '"formId":"' . $f['id'] . '"'));
            $out = array_merge($out, self::item('Gravity Forms', $f['id'], $f['title'], '#gform_' . $f['id'], self::pages($alts)));
        }
        return $out;
    }
    private static function fluent() {
        global $wpdb;
        if (!defined('FLUENTFORM')) { return array(); }
        $t = $wpdb->prefix . 'fluentform_forms';
        $out = array();
        foreach ((array) $wpdb->get_results("SELECT id, title FROM `$t` WHERE status = 'published' LIMIT 200") as $f) {
            $alts = array(array('[fluentform', 'id="' . $f->id . '"'), array('fluentfom/guten-block', '"formId":"' . $f->id . '"'));
            $out = array_merge($out, self::item('Fluent Forms', $f->id, $f->title, '#fluentform_' . $f->id, self::pages($alts)));
        }
        return $out;
    }
    private static function elementor() {
        global $wpdb;
        if (!defined('ELEMENTOR_PRO_VERSION')) { return array(); }
        $out = array();
        $rows = $wpdb->get_results("SELECT p.ID, p.post_type, p.post_title, m.meta_value FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id
                                    WHERE m.meta_key = '_elementor_data' AND p.post_status = 'publish' AND m.meta_value LIKE '%\"widgetType\":\"form\"%' LIMIT 200");
        foreach ((array) $rows as $r) {
            $tree = json_decode($r->meta_value, true);
            $found = array();
            $walk = function ($els) use (&$walk, &$found) {
                foreach ((array) $els as $el) {
                    if (isset($el['widgetType']) && $el['widgetType'] === 'form') { $found[] = $el; }
                    if (!empty($el['elements'])) { $walk($el['elements']); }
                }
            };
            $walk($tree);
            foreach ($found as $el) {
                $name = isset($el['settings']['form_name']) && $el['settings']['form_name'] !== '' ? $el['settings']['form_name'] : 'Elementor form';
                $is_tpl = $r->post_type === 'elementor_library';
                $page = $is_tpl ? array('url' => home_url('/'), 'title' => 'Site template “' . $r->post_title . '” (shown on the home page)') : array('url' => get_permalink($r->ID), 'title' => $r->post_title);
                $out = array_merge($out, self::item('Elementor Forms', $el['id'], $name, 'field=form_id:' . $el['id'], array($page)));
            }
        }
        return $out;
    }
    private static function ninja() {
        global $wpdb;
        if (!class_exists('Ninja_Forms')) { return array(); }
        $t = $wpdb->prefix . 'nf3_forms';
        $out = array();
        foreach ((array) $wpdb->get_results("SELECT id, title FROM `$t` LIMIT 100") as $f) {
            $out = array_merge($out, self::item('Ninja Forms', $f->id, $f->title, '', self::pages(array(array('[ninja_form', 'id=' . $f->id))), false, 'Ninja Forms renders with JavaScript, so the standard checker cannot submit it.'));
        }
        return $out;
    }
}
