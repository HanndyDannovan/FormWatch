<?php
if (!defined('ABSPATH')) { exit; }

/**
 * Removes FormWatch test leads from the common form-entry stores so clients' entry lists / CRM exports stay clean.
 * Only rows whose content contains the FormWatch tag (FW-xxxxxxxxxx) are touched. Every store is optional and guarded.
 */
class FW_Cleanup {
    const TAG_RE = '/FW-[0-9a-f]{10}/i';

    /** Remove entries for one test tag (called at the end of the test request). Returns number of entries removed. */
    public static function remove_tag($tag) {
        return self::run($tag, '/' . preg_quote($tag, '/') . '/i');
    }
    /** Daily safety net: anything tagged that was stored asynchronously after the request ended. */
    public static function sweep() {
        return self::run('FW-', self::TAG_RE);
    }

    private static function run($needle, $regex) {
        $n = 0;
        foreach (array('gravity', 'wpforms', 'fluent', 'elementor', 'posts') as $store) {
            try { $n += (int) self::$store($needle, $regex); } catch (\Throwable $e) { /* never break a request over cleanup */ }
        }
        return $n;
    }

    // ---- helpers
    private static function table_exists($table) {
        global $wpdb;
        return $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)) === $table;
    }
    /** ids (of $idcol) of rows in $table whose $valcol contains the needle AND matches the regex */
    private static function ids($table, $idcol, $valcol, $needle, $regex) {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare("SELECT `$idcol` AS id, `$valcol` AS v FROM `$table` WHERE `$valcol` LIKE %s LIMIT 500", '%' . $wpdb->esc_like($needle) . '%'));
        $ids = array();
        foreach ((array) $rows as $r) { if (preg_match($regex, (string) $r->v)) { $ids[(int) $r->id] = true; } }
        return array_keys($ids);
    }
    private static function delete_in($table, $col, array $ids) {
        global $wpdb;
        if (!$ids || !self::table_exists($table)) { return; }
        $wpdb->query("DELETE FROM `$table` WHERE `$col` IN (" . implode(',', array_map('intval', $ids)) . ')');
    }

    // ---- stores
    private static function gravity($needle, $regex) {
        if (!class_exists('GFAPI')) { return 0; }
        $entries = GFAPI::get_entries(0, array('field_filters' => array(array('value' => $needle, 'operator' => 'contains'))), null, array('offset' => 0, 'page_size' => 200));
        if (is_wp_error($entries)) { return 0; }
        $n = 0;
        foreach ($entries as $e) {
            if (preg_match($regex, wp_json_encode($e))) { GFAPI::delete_entry($e['id']); $n++; }
        }
        return $n;
    }
    private static function wpforms($needle, $regex) {
        global $wpdb;
        $fields = $wpdb->prefix . 'wpforms_entry_fields';
        if (!self::table_exists($fields)) { return 0; }
        $ids = self::ids($fields, 'entry_id', 'value', $needle, $regex);
        foreach (array('wpforms_entry_fields', 'wpforms_entry_meta', 'wpforms_entry_notes', 'wpforms_entries') as $t) {
            self::delete_in($wpdb->prefix . $t, $t === 'wpforms_entries' ? 'entry_id' : 'entry_id', $ids);
        }
        return count($ids);
    }
    private static function fluent($needle, $regex) {
        global $wpdb;
        $t = $wpdb->prefix . 'fluentform_submissions';
        if (!self::table_exists($t)) { return 0; }
        $ids = self::ids($t, 'id', 'response', $needle, $regex);
        self::delete_in($wpdb->prefix . 'fluentform_entry_details', 'submission_id', $ids);
        self::delete_in($wpdb->prefix . 'fluentform_submission_meta', 'response_id', $ids);
        self::delete_in($t, 'id', $ids);
        return count($ids);
    }
    private static function elementor($needle, $regex) {
        global $wpdb;
        $values = $wpdb->prefix . 'e_submissions_values';
        if (!self::table_exists($values)) { return 0; }
        $ids = self::ids($values, 'submission_id', 'value', $needle, $regex);
        self::delete_in($values, 'submission_id', $ids);
        self::delete_in($wpdb->prefix . 'e_submissions_actions_log', 'submission_id', $ids);
        self::delete_in($wpdb->prefix . 'e_submissions', 'id', $ids);
        return count($ids);
    }
    /** Flamingo (Contact Form 7 messages) and Ninja Forms submissions are stored as posts + post meta. */
    private static function posts($needle, $regex) {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT p.ID AS id, m.meta_value AS v FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} m ON m.post_id = p.ID
             WHERE p.post_type IN ('flamingo_inbound','nf_sub') AND m.meta_value LIKE %s LIMIT 500", '%' . $wpdb->esc_like($needle) . '%'));
        $ids = array();
        foreach ((array) $rows as $r) { if (preg_match($regex, (string) $r->v)) { $ids[(int) $r->id] = true; } }
        foreach (array_keys($ids) as $id) { wp_delete_post($id, true); }
        return count($ids);
    }
}
