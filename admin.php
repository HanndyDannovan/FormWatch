<?php
if (!defined('ABSPATH')) { exit; }

class FW_Admin {
    public static function boot() {
        add_action('admin_menu', function () {
            add_options_page('FormWatch', 'FormWatch', 'manage_options', 'formwatch-spoke', array(__CLASS__, 'page'));
        });
        add_action('admin_post_fw_spoke_save', array(__CLASS__, 'save'));
        add_filter('plugin_action_links_' . plugin_basename(FW_SPOKE_FILE), function ($l) {
            array_unshift($l, '<a href="' . esc_url(admin_url('options-general.php?page=formwatch-spoke')) . '">Settings</a>');
            return $l;
        });
    }

    public static function save() {
        if (!current_user_can('manage_options')) { wp_die('Forbidden', 403); }
        check_admin_referer('fw_spoke_save');
        $old = FW_Spoke::settings();
        $p = wp_unslash($_POST);
        $secret = isset($p['secret']) ? trim((string) $p['secret']) : '';
        $new = array(
            'app_url'     => esc_url_raw(trim(isset($p['app_url']) ? $p['app_url'] : '')),
            'site_id'     => preg_replace('/\D/', '', isset($p['site_id']) ? $p['site_id'] : ''),
            'secret'      => ($secret === '' || preg_match('/^•+$/u', $secret)) ? $old['secret'] : preg_replace('/[^0-9a-zA-Z]/', '', $secret),
            'mail_mode'   => in_array(isset($p['mail_mode']) ? $p['mail_mode'] : '', array('redirect', 'block', 'normal'), true) ? $p['mail_mode'] : 'redirect',
            'mailbox'     => sanitize_email(isset($p['mailbox']) ? $p['mailbox'] : ''),
            'cleanup'     => empty($p['cleanup']) ? 0 : 1,
            'report_real' => empty($p['report_real']) ? 0 : 1,
        );
        update_option(FW_Spoke::OPT, $new, false);
        FW_Spoke::activate();
        $r = isset($p['test']) ? FW_Spoke::heartbeat() : null;
        $q = array('page' => 'formwatch-spoke', 'saved' => 1);
        if ($r !== null) { $q['conn'] = $r === true ? 'ok' : rawurlencode($r); }
        wp_safe_redirect(add_query_arg($q, admin_url('options-general.php')));
        exit;
    }

    public static function page() {
        if (!current_user_can('manage_options')) { return; }
        $s = FW_Spoke::settings();
        $secret_shown = $s['secret'] !== '' ? str_repeat('•', 12) : '';
        echo '<div class="wrap"><h1>FormWatch</h1>';
        if (isset($_GET['saved'])) { echo '<div class="notice notice-success"><p>Settings saved.</p></div>'; }
        if (isset($_GET['conn'])) {
            $c = wp_unslash($_GET['conn']);
            echo $c === 'ok' ? '<div class="notice notice-success"><p>✅ Connected to your FormWatch dashboard.</p></div>' : '<div class="notice notice-error"><p>❌ Could not reach the dashboard: ' . esc_html($c) . '</p></div>';
        }
        echo '<p>Copy the three connection values from your FormWatch dashboard (Sites page → “Connect plugin”).</p>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="fw_spoke_save">';
        wp_nonce_field('fw_spoke_save');
        echo '<table class="form-table" role="presentation">';
        self::row('Dashboard URL', '<input class="regular-text" name="app_url" value="' . esc_attr($s['app_url']) . '" placeholder="https://monitor.youragency.com">');
        self::row('Site ID', '<input class="small-text" name="site_id" value="' . esc_attr($s['site_id']) . '" inputmode="numeric">');
        self::row('Secret', '<input class="regular-text" type="password" name="secret" value="' . esc_attr($secret_shown) . '" autocomplete="new-password"><p class="description">Keep it private. Anyone with it can send signed test submissions to this site.</p>');
        echo '</table><h2>Test emails</h2><table class="form-table" role="presentation">';
        $m = function ($v, $label) use ($s) { return '<label style="display:block;margin:4px 0"><input type="radio" name="mail_mode" value="' . $v . '" ' . checked($s['mail_mode'], $v, false) . '> ' . $label . '</label>'; };
        self::row('When FormWatch tests a form', $m('redirect', '<b>Redirect</b> the notification email to the monitoring mailbox below (recommended — the client never receives test leads)')
            . $m('block', '<b>Block</b> the email (WordPress reports success, nothing is sent)') . $m('normal', '<b>Send normally</b> to the form’s real recipients (tests real delivery, but the client receives test emails)'));
        self::row('Monitoring mailbox', '<input class="regular-text" type="email" name="mailbox" value="' . esc_attr($s['mailbox']) . '" placeholder="leads-monitor@youragency.com"><p class="description">Test emails arrive as name+FW-xxxx@domain. If empty while “Redirect” is selected, test emails are blocked.</p>');
        self::row('Clean up', '<label><input type="checkbox" name="cleanup" value="1" ' . checked($s['cleanup'], 1, false) . '> Delete FormWatch test entries from form entry lists after each test</label>');
        self::row('Real visitors', '<label><input type="checkbox" name="report_real" value="1" ' . checked($s['report_real'], 1, false) . '> Tell the dashboard when WordPress fails to send an email for a real visitor</label>');
        echo '</table><p><button class="button button-primary" name="save" value="1">Save</button> <button class="button" name="test" value="1">Save &amp; test connection</button></p></form>';

        $st = FW_Spoke::status();
        echo '<h2>Detected on this site</h2><ul style="list-style:disc;margin-left:20px">';
        echo '<li>Form plugins: ' . esc_html($st['form_plugins'] ? implode(', ', $st['form_plugins']) : 'none found') . '</li>';
        echo '<li>CAPTCHA / spam tools: ' . esc_html($st['captcha_plugins'] ? implode(', ', $st['captcha_plugins']) : 'none found') . '</li>';
        echo '<li>Pretty permalinks: ' . ($st['permalinks'] ? 'yes' : 'no (the dashboard will use ?rest_route=)') . '</li></ul>';
        echo '<p class="description">Plugin version ' . esc_html(FW_SPOKE_VERSION) . '. FormWatch only bypasses CAPTCHA/spam checks for requests signed with your secret.</p></div>';
    }

    private static function row($label, $html) {
        echo '<tr><th scope="row">' . esc_html($label) . '</th><td>' . $html . '</td></tr>';
    }
}
