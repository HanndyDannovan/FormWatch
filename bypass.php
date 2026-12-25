<?php
if (!defined('ABSPATH')) { exit; }

/**
 * CAPTCHA / anti-spam bypass, ONLY for requests carrying a valid FormWatch signature.
 *
 * Form plugins validate CAPTCHAs by calling the provider's server-side "siteverify" API with wp_remote_post(). For signed test
 * requests we answer those calls locally with "success", so every form plugin and CAPTCHA plugin works without per-plugin code.
 * Visitors and bots never carry a valid signature, so protection is unchanged for them.
 */
class FW_Bypass {
    public static function init() {
        add_filter('pre_http_request', array(__CLASS__, 'intercept'), 1, 3);
        // Contact Form 7 also has a spam filter chain (Akismet, disallowed words, CAPTCHAs); let signed tests skip it.
        add_filter('wpcf7_spam', function ($spam) { return FW_Spoke::test_tag() ? false : $spam; }, 99999);
    }

    public static function intercept($pre, $args, $url) {
        if ($pre !== false || !FW_Spoke::test_tag()) { return $pre; }
        $host = strtolower((string) wp_parse_url($url, PHP_URL_HOST));
        $path = (string) wp_parse_url($url, PHP_URL_PATH);
        $ts   = gmdate('Y-m-d\TH:i:s\Z');
        $site = (string) wp_parse_url(home_url(), PHP_URL_HOST);
        $label = null; $body = null;

        if (self::host_is($host, array('google.com', 'recaptcha.net')) && strpos($path, '/recaptcha/') === 0) {
            $label = 'reCAPTCHA';
            $body = array('success' => true, 'score' => 0.9, 'action' => self::guess_action($args), 'challenge_ts' => $ts, 'hostname' => $site);
        } elseif ($host === 'challenges.cloudflare.com' && strpos($path, '/turnstile/') === 0) {
            $label = 'Cloudflare Turnstile';
            $body = array('success' => true, 'challenge_ts' => $ts, 'hostname' => $site, 'error-codes' => array(), 'action' => '', 'cdata' => '');
        } elseif (self::host_is($host, array('hcaptcha.com')) && substr($path, -strlen('/siteverify')) === '/siteverify') {
            $label = 'hCaptcha';
            $body = array('success' => true, 'challenge_ts' => $ts, 'hostname' => $site);
        } elseif (self::host_is($host, array('akismet.com'))) {
            $label = 'Akismet';
            $body = (strpos($path, 'verify-key') !== false) ? 'valid' : 'false';
        } elseif (self::host_is($host, array('cleantalk.org'))) {
            $label = 'CleanTalk';
            $body = array('allow' => 1, 'spam' => 0, 'comment' => '', 'stop_queue' => 0, 'inactive' => 0, 'account_status' => 1, 'codes' => array());
        }
        if ($label === null) { return $pre; }

        FW_Spoke::$report['captcha_bypassed'][] = $label;
        return array(
            'headers' => array('content-type' => 'application/json'),
            'body' => is_string($body) ? $body : wp_json_encode($body),
            'response' => array('code' => 200, 'message' => 'OK'),
            'cookies' => array(), 'filename' => null, 'http_response' => null,
        );
    }

    private static function host_is($host, array $domains) {
        foreach ($domains as $d) { if ($host === $d || substr($host, -strlen('.' . $d)) === '.' . $d) { return true; } }
        return false;
    }
    /** reCAPTCHA v3 plugins compare the returned "action" with the one they expect; allow a filter to set it. */
    private static function guess_action($args) {
        return apply_filters('fw_spoke_recaptcha_action', 'submit', $args);
    }

    public static function active_captcha_plugins() {
        $found = array();
        $map = array(
            'Contact Form 7 (built-in reCAPTCHA/Turnstile)' => class_exists('WPCF7_RECAPTCHA') || class_exists('WPCF7_Turnstile'),
            'WPForms CAPTCHA' => function_exists('wpforms'), 'Fluent Forms' => defined('FLUENTFORM'), 'Gravity Forms' => class_exists('GFForms'),
            'Elementor Pro reCAPTCHA' => defined('ELEMENTOR_PRO_VERSION'), 'Simple Cloudflare Turnstile' => function_exists('cfturnstile_is_block_xmlrpc') || defined('CFTURNSTILE_PATH'),
            'hCaptcha for WP' => defined('HCAPTCHA_VERSION') || class_exists('HCaptcha\\Main'), 'CleanTalk' => defined('APBCT_VERSION'), 'Akismet' => defined('AKISMET_VERSION'),
        );
        foreach ($map as $label => $on) { if ($on) { $found[] = $label; } }
        return $found;
    }
}
