<?php
/**
 * Plugin Name: FormWatch Spoke
 * Description: Lets your FormWatch dashboard monitor this site's forms safely: accepts signed test submissions (bypassing CAPTCHA/spam checks only for them), keeps test leads out of your inbox/CRM, reports email-sending results, and lists the site's forms.
 * Version: 1.0.0
 * Requires at least: 5.8
 * Requires PHP: 7.4
 * License: GPL-2.0-or-later
 * Text Domain: formwatch-spoke
 */

if (!defined('ABSPATH')) { exit; }

define('FW_SPOKE_VERSION', '1.0.0');
define('FW_SPOKE_FILE', __FILE__);

require_once __DIR__ . '/includes/bypass.php';
require_once __DIR__ . '/includes/cleanup.php';
require_once __DIR__ . '/includes/discovery.php';

class FW_Spoke {
    const OPT = 'fw_spoke_settings';
    /** @var array Report collected during one signed test request, sent to the dashboard at shutdown. */
    public static $report = array('mails' => array(), 'captcha_bypassed' => array());
    private static $started = 0.0;

    public static function defaults() {
        return array('app_url' => '', 'site_id' => '', 'secret' => '', 'mail_mode' => 'redirect', 'mailbox' => '', 'cleanup' => 1, 'report_real' => 1);
    }
    public static function settings() {
        $s = get_option(self::OPT, array());
        return array_merge(self::defaults(), is_array($s) ? $s : array());
    }

    // ------------------------------------------------------------------ test-mode detection
    /**
     * Returns the test tag (e.g. FW-0123456789) when THIS request carries a valid FormWatch signature, otherwise null.
     * Signature = HMAC-SHA256(secret, "<tag>.<unix timestamp>"), valid for 10 minutes, usable at most 8 times per tag.
     */
    public static function test_tag() {
        static $tag = false;
        if ($tag !== false) { return $tag; }
        $tag = null;
        $s = self::settings();
        if ($s['secret'] === '') { return null; }
        $t   = isset($_SERVER['HTTP_X_FORMWATCH_TEST']) ? (string) $_SERVER['HTTP_X_FORMWATCH_TEST'] : '';
        $ts  = isset($_SERVER['HTTP_X_FORMWATCH_TIMESTAMP']) ? (string) $_SERVER['HTTP_X_FORMWATCH_TIMESTAMP'] : '';
        $sig = isset($_SERVER['HTTP_X_FORMWATCH_SIGNATURE']) ? strtolower((string) $_SERVER['HTTP_X_FORMWATCH_SIGNATURE']) : '';
        if (!preg_match('/^FW-[0-9a-f]{10}$/i', $t) || !ctype_digit($ts) || abs(time() - (int) $ts) > 600) { return null; }
        if (!hash_equals(hash_hmac('sha256', $t . '.' . $ts, $s['secret']), $sig)) { return null; }
        $key  = 'fw_tag_' . strtolower(substr($t, 3));
        $uses = (int) get_transient($key);
        if ($uses >= 8) { return null; }
        set_transient($key, $uses + 1, 900);
        $tag = 'FW-' . strtolower(substr($t, 3));
        self::$started = microtime(true);
        return $tag;
    }

    // ------------------------------------------------------------------ signed REST (dashboard -> plugin)
    public static function rest_auth(WP_REST_Request $req) {
        $s = self::settings();
        if ($s['secret'] === '') { return new WP_Error('fw_unpaired', 'Plugin is not configured', array('status' => 403)); }
        $ts  = (string) $req->get_header('x_formwatch_timestamp');
        $sig = strtolower((string) $req->get_header('x_formwatch_signature'));
        $route = substr($req->get_route(), strlen('/formwatch/v1'));
        if (!ctype_digit($ts) || abs(time() - (int) $ts) > 600) { return new WP_Error('fw_stale', 'Stale or missing timestamp', array('status' => 401)); }
        if (!hash_equals(hash_hmac('sha256', $ts . '.GET.' . $route, $s['secret']), $sig)) { return new WP_Error('fw_sig', 'Bad signature', array('status' => 401)); }
        return true;
    }

    public static function status() {
        $s = self::settings();
        return array(
            'plugin' => 'formwatch-spoke', 'version' => FW_SPOKE_VERSION, 'wp' => get_bloginfo('version'), 'php' => PHP_VERSION,
            'site_url' => home_url('/'), 'permalinks' => (string) get_option('permalink_structure') !== '',
            'form_plugins' => FW_Discovery::active_form_plugins(), 'captcha_plugins' => FW_Bypass::active_captcha_plugins(),
            'mail_mode' => $s['mail_mode'], 'mailbox_set' => $s['mailbox'] !== '', 'cleanup' => (bool) $s['cleanup'],
        );
    }

    // ------------------------------------------------------------------ plugin -> dashboard (signed POST)
    public static function post_to_app(array $body, $blocking = true) {
        $s = self::settings();
        if ($s['app_url'] === '' || $s['site_id'] === '' || $s['secret'] === '') { return new WP_Error('fw_unpaired', 'Plugin is not configured'); }
        $raw = wp_json_encode($body);
        $ts  = (string) time();
        return wp_remote_post(rtrim($s['app_url'], '/') . '/hook/plugin/' . rawurlencode($s['site_id']), array(
            'timeout' => $blocking ? 10 : 2, 'blocking' => $blocking, 'body' => $raw,
            'headers' => array('Content-Type' => 'application/json', 'X-FormWatch-Timestamp' => $ts, 'X-FormWatch-Signature' => hash_hmac('sha256', $ts . '.' . $raw, $s['secret'])),
        ));
    }
    public static function heartbeat() {
        $r = self::post_to_app(array('kind' => 'heartbeat', 'info' => self::status()), true);
        if (is_wp_error($r)) { return $r->get_error_message(); }
        $code = wp_remote_retrieve_response_code($r);
        return $code === 200 ? true : 'Dashboard answered HTTP ' . $code . ($code === 403 ? ' (Site ID or Secret does not match)' : '');
    }

    // ------------------------------------------------------------------ mail handling & reporting
    public static function init() {
        // Mail results are recorded for signed test requests; failures from real visitors are reported (throttled).
        add_action('wp_mail_succeeded', array(__CLASS__, 'on_mail_ok'));
        add_action('wp_mail_failed', array(__CLASS__, 'on_mail_failed'));
        add_filter('pre_wp_mail', array(__CLASS__, 'maybe_block_mail'), 10, 2);
        add_filter('wp_mail', array(__CLASS__, 'maybe_redirect_mail'), 99999);
        add_action('shutdown', array(__CLASS__, 'finish_test_request'), 99999);
        add_action('rest_api_init', function () {
            register_rest_route('formwatch/v1', '/status', array('methods' => 'GET', 'permission_callback' => array(__CLASS__, 'rest_auth'), 'callback' => function () { return self::status(); }));
            register_rest_route('formwatch/v1', '/forms', array('methods' => 'GET', 'permission_callback' => array(__CLASS__, 'rest_auth'), 'callback' => function () { return array('forms' => FW_Discovery::list_forms()); }));
        });
        add_action('fw_spoke_heartbeat', array(__CLASS__, 'heartbeat'));
        add_action('fw_spoke_sweep', array('FW_Cleanup', 'sweep'));
        if (is_admin()) { require_once __DIR__ . '/includes/admin.php'; FW_Admin::boot(); }
    }

    public static function on_mail_ok($mail) {
        if (!self::test_tag()) { return; }
        $to = isset($mail['to']) ? (array) $mail['to'] : array();
        self::$report['mails'][] = array('ok' => true, 'recipients' => count($to));
    }
    public static function on_mail_failed($err) {
        $msg = is_wp_error($err) ? $err->get_error_message() : 'unknown error';
        if (self::test_tag()) { self::$report['mails'][] = array('ok' => false, 'error' => substr($msg, 0, 300)); return; }
        $s = self::settings();
        if (!$s['report_real'] || $s['secret'] === '' || get_transient('fw_mailfail_sent')) { return; }
        set_transient('fw_mailfail_sent', 1, 10 * MINUTE_IN_SECONDS);   // at most one report / 10 min per site
        self::post_to_app(array('kind' => 'mail_failed', 'error' => substr($msg, 0, 300), 'test' => false), false);
    }
    /** mail_mode "block": pretend the mail was sent, deliver nothing (safest for clients). */
    public static function maybe_block_mail($pre, $atts) {
        $tag = self::test_tag();
        $s = self::settings();
        if (!$tag) { return $pre; }
        if ($s['mail_mode'] === 'block' || ($s['mail_mode'] === 'redirect' && !is_email($s['mailbox']))) {
            self::$report['mails'][] = array('ok' => true, 'recipients' => 0, 'blocked' => true);
            return true;
        }
        return $pre;
    }
    /** mail_mode "redirect": send test emails only to the monitoring mailbox (name+FW-xxxx@domain). */
    public static function maybe_redirect_mail($args) {
        $tag = self::test_tag();
        $s = self::settings();
        if (!$tag || $s['mail_mode'] !== 'redirect' || !is_email($s['mailbox'])) { return $args; }
        list($local, $domain) = explode('@', $s['mailbox'], 2);
        $args['to'] = explode('+', $local)[0] . '+' . strtolower($tag) . '@' . $domain;
        $h = isset($args['headers']) ? $args['headers'] : array();
        $h = is_array($h) ? $h : preg_split("/\r\n|\r|\n/", (string) $h);
        $args['headers'] = array_values(array_filter($h, function ($line) { return !preg_match('/^\s*(cc|bcc)\s*:/i', (string) $line); }));
        $args['subject'] = '[' . $tag . '] ' . (isset($args['subject']) ? $args['subject'] : '');
        return $args;
    }

    /** End of a signed test request: remove test entries, then tell the dashboard what happened. */
    public static function finish_test_request() {
        $tag = self::test_tag();
        if (!$tag) { return; }
        // A signed request that neither sent mail nor submitted anything (e.g. a redirected GET) has nothing to report.
        $is_post = isset($_SERVER['REQUEST_METHOD']) && strtoupper((string) $_SERVER['REQUEST_METHOD']) === 'POST';
        if (empty(self::$report['mails']) && !$is_post) { return; }
        if (function_exists('fastcgi_finish_request')) { @fastcgi_finish_request(); }
        $s = self::settings();
        $removed = $s['cleanup'] ? FW_Cleanup::remove_tag($tag) : null;
        self::post_to_app(array(
            'kind' => 'test_result', 'tag' => $tag, 'mails' => self::$report['mails'], 'captcha_bypassed' => array_values(array_unique(self::$report['captcha_bypassed'])),
            'entries_removed' => $removed, 'mail_mode' => ($s['mail_mode'] === 'redirect' && !is_email($s['mailbox'])) ? 'block' : $s['mail_mode'],
            'ms' => (int) round((microtime(true) - self::$started) * 1000), 'version' => FW_SPOKE_VERSION,
        ), true);
    }

    public static function activate() {
        if (!wp_next_scheduled('fw_spoke_heartbeat')) { wp_schedule_event(time() + 60, 'hourly', 'fw_spoke_heartbeat'); }
        if (!wp_next_scheduled('fw_spoke_sweep')) { wp_schedule_event(time() + 3600, 'daily', 'fw_spoke_sweep'); }
    }
    public static function deactivate() {
        wp_clear_scheduled_hook('fw_spoke_heartbeat');
        wp_clear_scheduled_hook('fw_spoke_sweep');
    }
}

register_activation_hook(__FILE__, array('FW_Spoke', 'activate'));
register_deactivation_hook(__FILE__, array('FW_Spoke', 'deactivate'));
FW_Bypass::init();
FW_Spoke::init();
