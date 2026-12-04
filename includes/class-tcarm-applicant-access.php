<?php
if (!defined('ABSPATH')) {
    exit;
}

/** Applicant authentication only; public application numbers are not credentials. */
trait TCARM_Applicant_Access_Trait {
    private $applicant_lookup_processed = false;
    private $applicant_lookup_pending = false;
    private $applicant_lookup_error = '';
    private $applicant_confirmation_error = false;
    private $applicant_lookup_form_data = array('application_code' => '', 'contact_email' => '');

    private function applicant_access_headers() {
        if (!defined('DONOTCACHEPAGE')) {
            define('DONOTCACHEPAGE', true);
        }
        if (!headers_sent()) {
            nocache_headers();
            header('Cache-Control: no-store, private, max-age=0');
            header('Referrer-Policy: no-referrer');
            header('X-Robots-Tag: noindex, nofollow');
        }
    }

    public function prepare_applicant_access() {
        if (is_admin()) {
            return;
        }
        $post = get_queried_object();
        $needed = !empty($_COOKIE['tcarm_applicant_session']) || isset($_GET['tcarm_verify']) || isset($_GET['tcarm_token']) || isset($_GET['token']) || isset($_GET['tcarm_download']) || isset($_POST['tcarm_status_lookup']);
        if ($post instanceof WP_Post) {
            foreach (array('tcarm_form', 'tcarm_status', 'tcarm_view', 'tcarm_edit') as $shortcode) {
                $needed = $needed || has_shortcode($post->post_content, $shortcode);
            }
        }
        if ($needed) {
            $this->applicant_access_headers();
            $this->applicant_browser_secret(true);
        }
    }

    private function applicant_cookie($name, $value, $expires) {
        if (!is_ssl() || headers_sent()) {
            return false;
        }
        $path = wp_parse_url(home_url('/'), PHP_URL_PATH);
        $path = $path ? trailingslashit($path) : '/';
        $sent = setcookie($name, $value, array(
            'expires' => $expires,
            'path' => $path,
            'secure' => true,
            'httponly' => true,
            'samesite' => 'Lax',
        ));
        if ($sent) {
            $_COOKIE[$name] = $value;
        }
        return $sent;
    }

    private function applicant_browser_secret($create = false) {
        $value = isset($_COOKIE['tcarm_applicant_browser']) && is_string($_COOKIE['tcarm_applicant_browser']) ? filter_var(wp_unslash($_COOKIE['tcarm_applicant_browser']), FILTER_VALIDATE_REGEXP, array('options' => array('regexp' => '/\A[a-f0-9]{64}\z/D', 'default' => ''))) : '';
        if (preg_match('/\A[a-f0-9]{64}\z/D', $value)) {
            return $value;
        }
        if ($create) {
            $value = bin2hex(random_bytes(32));
            if ($this->applicant_cookie('tcarm_applicant_browser', $value, time() + HOUR_IN_SECONDS)) {
                return $value;
            }
        }
        return '';
    }

    private function applicant_csrf($purpose) {
        $secret = $this->applicant_browser_secret();
        return $secret !== '' ? hash_hmac('sha256', $purpose, $secret) : '';
    }

    private function applicant_valid_csrf($purpose, $value) {
        $expected = $this->applicant_csrf($purpose);
        return $expected !== '' && is_string($value) && hash_equals($expected, $value);
    }

    private function applicant_option_read($name) {
        global $wpdb;
        // Authentication reads deliberately bypass potentially stale persistent object caches.
        return $wpdb->get_var($wpdb->prepare('SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, $name));
    }

    private function applicant_option_forget_cache($name) {
        wp_cache_delete($name, 'options');
        wp_cache_delete('notoptions', 'options');
    }

    private function applicant_option_consume($name, $value) {
        global $wpdb;
        // Compare-and-delete is the single-use boundary. Exactly one concurrent request can win.
        $deleted = $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE option_name = %s AND BINARY option_value = %s', $wpdb->options, $name, $value));
        $this->applicant_option_forget_cache($name);
        return $deleted === 1;
    }

    private function applicant_record_name($kind, $credential) {
        if (!is_string($credential) || !preg_match('/\A([0-9]{12})\.([a-f0-9]{64})\z/D', $credential, $match)) {
            return '';
        }
        return 'tcarm_auth_' . $kind . '_' . $match[1] . '_' . hash('sha256', $credential);
    }

    private function applicant_store_record($kind, $record, $seconds) {
        $expires = time() + $seconds;
        $credential = sprintf('%012d', $expires) . '.' . bin2hex(random_bytes(32));
        $record['expires'] = $expires;
        $record['protocol'] = 2;
        $name = $this->applicant_record_name($kind, $credential);
        return add_option($name, wp_json_encode($record), '', false) ? $credential : '';
    }

    private function applicant_read_record($kind, $credential, &$raw = null) {
        $name = $this->applicant_record_name($kind, $credential);
        $raw = $name !== '' ? $this->applicant_option_read($name) : null;
        $record = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($record) || !isset($record['protocol'], $record['expires']) || $record['protocol'] !== 2 || $record['expires'] <= time()) {
            return null;
        }
        return $record;
    }

    private function applicant_fresh_application($id) {
        global $wpdb;
        $item = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE id = %d AND deleted_at IS NULL', self::table_name(), absint($id)));
        return $item && is_email($item->contact_email) ? $item : null;
    }

    private function applicant_email_hash($email) {
        return hash_hmac('sha256', strtolower((string) $email), wp_salt('auth'));
    }

    private function applicant_epoch($id) {
        $name = 'tcarm_auth_epoch_' . absint($id);
        $epoch = $this->applicant_option_read($name);
        if ($epoch === null) {
            add_option($name, bin2hex(random_bytes(32)), '', false);
            $epoch = $this->applicant_option_read($name);
        }
        return is_string($epoch) && preg_match('/\A[a-f0-9]{64}\z/D', $epoch) ? $epoch : '';
    }

    /** true: new epoch active; false: not active; null: database outcome unknown. */
    private function revoke_applicant_access($id) {
        global $wpdb;
        $id = absint($id);
        if (!$id) { return false; }
        $name = 'tcarm_auth_epoch_' . $id;
        $epoch = bin2hex(random_bytes(32));
        if (!add_option($name, $epoch, '', false)) {
            $updated = $wpdb->query($wpdb->prepare('UPDATE %i SET option_value = %s WHERE option_name = %s', $wpdb->options, $epoch, $name));
            $write_error = $wpdb->last_error;
            if ($updated === false || $write_error !== '' || !is_int($updated) || $updated < 0) {
                $this->applicant_option_forget_cache($name);
                return null;
            }
        }
        $this->applicant_option_forget_cache($name);
        // A zero-row UPDATE may be a no-op. Only an authoritative read-back can
        // establish that this request's new epoch, not the old one, is active.
        $stored = $this->applicant_option_read($name);
        if ($wpdb->last_error !== '' || (!is_string($stored) && $stored !== null)) { return null; }
        return is_string($stored) && hash_equals($epoch, $stored);
    }

    private function applicant_record_application($record) {
        if (!is_array($record) || empty($record['application_id']) || empty($record['email_hash']) || empty($record['epoch'])) {
            return null;
        }
        $item = $this->applicant_fresh_application($record['application_id']);
        if (!$item || !hash_equals($this->applicant_email_hash($item->contact_email), (string) $record['email_hash']) || !hash_equals($this->applicant_epoch($item->id), (string) $record['epoch'])) {
            return null;
        }
        return $item;
    }

    private function applicant_current_session(&$record = null) {
        if (!is_ssl()) {
            return null;
        }
        $credential = isset($_COOKIE['tcarm_applicant_session']) && is_string($_COOKIE['tcarm_applicant_session']) ? filter_var(wp_unslash($_COOKIE['tcarm_applicant_session']), FILTER_VALIDATE_REGEXP, array('options' => array('regexp' => '/\A([0-9]{12})\.([a-f0-9]{64})\z/D', 'default' => ''))) : '';
        $record = $this->applicant_read_record('session', $credential);
        $item = $this->applicant_record_application($record);
        if ($item) {
            $this->applicant_access_headers();
        }
        return $item;
    }

    private function applicant_has_access($item) {
        $current = $this->applicant_current_session();
        return $current && $item && (int) $current->id === (int) $item->id;
    }

    private function applicant_rate_limit($scope, $identifier, $limit, $seconds) {
        global $wpdb;
        if (!is_int($limit) || !is_int($seconds) || $limit < 1 || $seconds < 1) { return false; }
        $expires = ((int) floor(time() / $seconds) + 1) * $seconds;
        $name = 'tcarm_auth_rate_' . sprintf('%012d', $expires) . '_' . hash_hmac('sha256', $scope . '|' . $identifier, wp_salt('auth'));
        try {
            $created = $wpdb->query($wpdb->prepare('INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s)', $wpdb->options, $name, '1', 'no'));
            $error = $wpdb->last_error;
            $this->applicant_option_forget_cache($name);
            if ($error !== '' || ($created !== 0 && $created !== 1)) { return false; }
            if ($created === 1) { return true; }
            $value = $this->applicant_option_read($name);
            if ($wpdb->last_error !== '' || !is_string($value) || !preg_match('/\A[0-9]{1,10}\z/D', $value)) { return false; }
            // The conditional increment remains atomic within the original fixed window.
            $changed = $wpdb->query($wpdb->prepare('UPDATE %i SET option_value = CAST(option_value AS UNSIGNED) + 1 WHERE option_name = %s AND CAST(option_value AS UNSIGNED) < %d', $wpdb->options, $name, $limit));
            $error = $wpdb->last_error;
            $this->applicant_option_forget_cache($name);
            return $error === '' && $changed === 1;
        } catch (Throwable $error) {
            return false;
        }
    }

    private function applicant_resend_cooldown($identifier) {
        global $wpdb;
        $name = 'tcarm_auth_cooldown_' . hash_hmac('sha256', $identifier, wp_salt('auth'));
        $next = (string) (time() + 60);
        try {
            $created = $wpdb->query($wpdb->prepare('INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s)', $wpdb->options, $name, $next, 'no'));
            $error = $wpdb->last_error;
            $this->applicant_option_forget_cache($name);
            if ($error !== '' || ($created !== 0 && $created !== 1)) { return false; }
            if ($created === 1) { return true; }
            $value = $this->applicant_option_read($name);
            if ($wpdb->last_error !== '' || !is_string($value) || !preg_match('/\A[0-9]{1,12}\z/D', $value)) { return false; }
            $changed = $wpdb->query($wpdb->prepare('UPDATE %i SET option_value = %s WHERE option_name = %s AND CAST(option_value AS UNSIGNED) <= %d', $wpdb->options, $next, $name, time()));
            $error = $wpdb->last_error;
            $this->applicant_option_forget_cache($name);
            return $error === '' && $changed === 1;
        } catch (Throwable $error) {
            return false;
        }
    }

    private function applicant_page_url($mode = 'status', $lang = '') {
        $mode = in_array($mode, array('status', 'view', 'edit'), true) ? $mode : 'status';
        $url = $this->get_frontend_page_url($mode, true, $lang);
        $home = home_url('/');
        if (wp_parse_url($url, PHP_URL_HOST) !== wp_parse_url($home, PHP_URL_HOST) || wp_parse_url($url, PHP_URL_SCHEME) !== 'https') {
            $url = $home;
        }
        return remove_query_arg(array('tcarm_verify', 'tcarm_token', 'token', 'code', 'tcarm_auth_confirm', 'tcarm_auth_sent'), $url);
    }

    private function applicant_create_ticket($item, $mode, $lang, $download = array()) {
        $epoch = $this->applicant_epoch($item->id);
        if ($epoch === '') {
            return '';
        }
        return $this->applicant_store_record('ticket', array(
            'application_id' => (int) $item->id,
            'email_hash' => $this->applicant_email_hash($item->contact_email),
            'epoch' => $epoch,
            'mode' => in_array($mode, array('status', 'view', 'edit'), true) ? $mode : 'status',
            'lang' => $this->normalize_language_code($lang),
            'download' => $download,
        ), 15 * MINUTE_IN_SECONDS);
    }

    private function applicant_exchange_ticket($ticket) {
        $record = $this->applicant_read_record('ticket', $ticket, $raw);
        $item = $this->applicant_record_application($record);
        if (!$item || !$this->applicant_option_consume($this->applicant_record_name('ticket', $ticket), $raw)) {
            return null;
        }
        // Recheck after winning the atomic exchange (including concurrent email changes/revocation).
        if (!$this->applicant_record_application($record)) {
            return null;
        }
        $session = $this->applicant_store_record('session', array(
            'application_id' => (int) $item->id,
            'email_hash' => $record['email_hash'],
            'epoch' => $record['epoch'],
        ), HOUR_IN_SECONDS);
        if ($session === '' || !$this->applicant_cookie('tcarm_applicant_session', $session, time() + HOUR_IN_SECONDS)) {
            if ($session !== '') {
                $name = $this->applicant_record_name('session', $session);
                $value = $this->applicant_option_read($name);
                $this->applicant_option_consume($name, $value);
            }
            return null;
        }
        return $record;
    }

    public function handle_applicant_access_confirmation() {
        if (is_admin() || !isset($_POST['tcarm_auth_confirm'])) {
            return;
        }
        $this->applicant_access_headers();
        $ticket = isset($_POST['tcarm_ticket']) && is_string($_POST['tcarm_ticket']) ? sanitize_text_field(wp_unslash($_POST['tcarm_ticket'])) : '';
        $csrf = isset($_POST['tcarm_access_csrf']) && is_string($_POST['tcarm_access_csrf']) ? sanitize_text_field(wp_unslash($_POST['tcarm_access_csrf'])) : '';
        $nonce = isset($_POST['tcarm_access_nonce']) && is_string($_POST['tcarm_access_nonce']) ? sanitize_text_field(wp_unslash($_POST['tcarm_access_nonce'])) : '';
        if (!is_ssl() || !$this->applicant_valid_csrf('confirm|' . $ticket, $csrf) || !wp_verify_nonce($nonce, 'tcarm_access_confirm') || !$this->applicant_rate_limit('redeem_ip', $this->get_request_ip(), 30, 10 * MINUTE_IN_SECONDS)) {
            $this->applicant_confirmation_error = true;
            return;
        }
        $record = $this->applicant_exchange_ticket($ticket);
        if (!$record) {
            $this->applicant_confirmation_error = true;
            return;
        }
        $this->current_frontend_lang = $record['lang'];
        $url = add_query_arg('tcarm_app', (int) $record['application_id'], $this->applicant_page_url($record['mode'], $record['lang']));
        if (!empty($record['download']) && is_array($record['download'])) {
            $item = $this->applicant_current_session();
            if ($item && isset($record['download']['file'], $record['download']['expires'])) {
                $file = sanitize_key($record['download']['file']);
                $expires = absint($record['download']['expires']);
                $url = add_query_arg(array('tcarm_download' => '1', 'app' => (int) $item->id, 'file' => $file, 'expires' => $expires, 'token' => $this->create_download_token($item, $file, $expires)), home_url('/'));
            }
        }
        wp_safe_redirect($url, 303);
        exit;
    }

    private function process_applicant_lookup() {
        if ($this->applicant_lookup_processed) {
            return;
        }
        $this->applicant_lookup_processed = true;
        $this->applicant_access_headers();
        $nonce = isset($_POST['tcarm_status_nonce']) && is_string($_POST['tcarm_status_nonce']) ? sanitize_text_field(wp_unslash($_POST['tcarm_status_nonce'])) : '';
        $csrf = isset($_POST['tcarm_access_csrf']) && is_string($_POST['tcarm_access_csrf']) ? sanitize_text_field(wp_unslash($_POST['tcarm_access_csrf'])) : '';
        if (!wp_verify_nonce($nonce, 'tcarm_status_lookup') || !$this->applicant_valid_csrf('lookup', $csrf)) {
            $this->applicant_lookup_error = $this->t('status.retry_later', 'Please try again later.');
            return;
        }
        $settings = self::get_settings();
        if (($settings['honeypot_enabled'] === '1' && ($this->posted_honeypot_has_value() || $this->is_too_fast_submission()))) {
            $this->applicant_lookup_error = $this->t('status.retry_later', 'Please try again later.');
            return;
        }
        if ($this->turnstile_enabled_for('status') && !$this->verify_turnstile_response()) {
            $this->applicant_lookup_error = $this->t('status.turnstile_failed', 'Robot prevention verification failed. Please try again.');
            return;
        }
        // Match, mismatch, application-specific throttling and SMTP failure share the same public result.
        $this->applicant_lookup_pending = true;
        $code = isset($_POST['application_code']) && is_string($_POST['application_code']) ? sanitize_text_field(wp_unslash($_POST['application_code'])) : '';
        $email = isset($_POST['contact_email']) && is_string($_POST['contact_email']) ? sanitize_email(wp_unslash($_POST['contact_email'])) : '';
        // Presentation data is captured only after nonce/browser-CSRF validation.
        // Matching and non-matching applications keep the same public response.
        if ($code !== '' && is_email($email)) {
            $this->applicant_lookup_form_data = array('application_code' => $code, 'contact_email' => $email);
        }
        $mode = isset($_POST['tcarm_lookup_mode']) && is_string($_POST['tcarm_lookup_mode']) ? sanitize_key(wp_unslash($_POST['tcarm_lookup_mode'])) : 'status';
        $lang = isset($_POST['tcarm_lang']) && is_string($_POST['tcarm_lang']) ? $this->normalize_language_code(sanitize_text_field(wp_unslash($_POST['tcarm_lang']))) : $this->current_language();
        $this->current_frontend_lang = $lang;
        // These public limits are evaluated before any application lookup.
        if (!$this->applicant_rate_limit('issue_site', 'site', 100, 10 * MINUTE_IN_SECONDS) || !$this->applicant_rate_limit('issue_ip', $this->get_request_ip(), 10, 10 * MINUTE_IN_SECONDS)) {
            $this->applicant_lookup_error = $this->t('status.retry_later', 'Please try again later.');
            return;
        }
        if (!$this->applicant_rate_limit('issue_email', strtolower($email), 5, 15 * MINUTE_IN_SECONDS) || !$this->applicant_resend_cooldown(strtolower($email) . '|' . $code)) {
            $this->applicant_lookup_error = $this->t('status.retry_later', 'Please try again later.');
            return;
        }
        if (!is_ssl() || $code === '' || !is_email($email)) {
            return;
        }
        $item = $this->get_application_by_code_email($code, $email);
        $item = $item ? $this->applicant_fresh_application($item->id) : null;
        if (!$item || !$this->applicant_rate_limit('issue_application', (string) $item->id, 3, 15 * MINUTE_IN_SECONDS)) {
            return;
        }
        if (!$this->applicant_resend_cooldown('application:' . (int) $item->id)) {
            return;
        }
        $download = array();
        $browser = $this->applicant_browser_secret();
        $pending = $this->applicant_read_record('return', isset($_COOKIE['tcarm_applicant_return']) && is_string($_COOKIE['tcarm_applicant_return']) ? filter_var(wp_unslash($_COOKIE['tcarm_applicant_return']), FILTER_VALIDATE_REGEXP, array('options' => array('regexp' => '/\A([0-9]{12})\.([a-f0-9]{64})\z/D', 'default' => ''))) : '');
        if ($pending && $browser !== '' && isset($pending['browser_hash'], $pending['application_id'], $pending['download']) && (int) $pending['application_id'] === (int) $item->id && hash_equals($pending['browser_hash'], hash('sha256', $browser))) {
            $download = $pending['download'];
        }
        // Keep SMTP latency/failure outside the public lookup response. No raw credential is queued.
        $scheduled = wp_schedule_single_event(time(), 'tcarm_send_applicant_verification', array(array(
            'application_id' => (int) $item->id,
            'email_hash' => $this->applicant_email_hash($item->contact_email),
            'epoch' => $this->applicant_epoch($item->id),
            'mode' => $mode,
            'lang' => $lang,
            'download' => $download,
            'requested_at' => time(),
        )));
        if ($scheduled && (!defined('DISABLE_WP_CRON') || !DISABLE_WP_CRON)) {
            // This job was queued after wp_loaded: ask core to start its nonblocking loopback now.
            spawn_cron(time());
        }
    }

    public function dispatch_applicant_verification($request) {
        if (!is_array($request) || empty($request['requested_at']) || $request['requested_at'] < time() - 15 * MINUTE_IN_SECONDS) {
            return;
        }
        $item = $this->applicant_record_application($request);
        if (!$item) {
            return;
        }
        $ticket = $this->applicant_create_ticket($item, $request['mode'], $request['lang'], $request['download']);
        if ($ticket === '') {
            return;
        }
        if (!$this->send_applicant_verification_email($item, $ticket, $request['lang'])) {
            $name = $this->applicant_record_name('ticket', $ticket);
            $this->applicant_option_consume($name, $this->applicant_option_read($name));
        }
    }

    private function render_applicant_access_screen($mode) {
        $this->applicant_access_headers();
        $confirm = isset($_GET['tcarm_verify']) || isset($_POST['tcarm_auth_confirm']);
        $ticket = isset($_GET['tcarm_verify']) && is_string($_GET['tcarm_verify']) ? sanitize_text_field(wp_unslash($_GET['tcarm_verify'])) : '';
        if ($confirm) {
            $record = $this->applicant_read_record('ticket', $ticket);
            if (!$this->applicant_confirmation_error && $this->applicant_record_application($record)) {
                $this->current_frontend_lang = $record['lang'];
            } else {
                $this->applicant_confirmation_error = true;
            }
        }
        ob_start();
        ?>
        <div class="tcarm-front tcarm-frontend tcarm-front--status"><section class="tcarm-form tcarm-front-card tcarm-front-section tcarm-access-card">
            <span class="tcarm-access-email-icon" aria-hidden="true"><?php echo wp_kses($this->render_frontend_step_icon('forward_to_inbox'), $this->frontend_shortcode_allowed_tags()); ?></span>
            <h1 class="tcarm-front-title"><?php echo esc_html($this->access_text($confirm ? ($this->applicant_confirmation_error ? 'invalid_title' : 'confirm_title') : 'sent_title')); ?></h1>
            <?php if (!$confirm && $this->applicant_lookup_error !== ''): ?><div class="tcarm-message tcarm-front-notice tcarm-front-notice--warning" role="alert"><?php echo esc_html($this->applicant_lookup_error); ?></div><?php endif; ?>
            <p><?php echo esc_html($this->access_text($confirm ? ($this->applicant_confirmation_error ? 'invalid_body' : 'confirm_body') : 'sent_body')); ?></p>
            <?php if (!$confirm): ?><p><?php echo esc_html($this->access_text('delivery_help')); ?></p><?php endif; ?>
            <p><?php echo esc_html($this->access_text('expires')); ?></p>
            <?php if ($confirm && !$this->applicant_confirmation_error): ?>
                <form method="post" action="<?php echo esc_url(add_query_arg('tcarm_verify', $ticket, $this->applicant_page_url('status'))); ?>">
                    <?php wp_nonce_field('tcarm_access_confirm', 'tcarm_access_nonce'); ?>
                    <input type="hidden" name="tcarm_auth_confirm" value="1">
                    <input type="hidden" name="tcarm_ticket" value="<?php echo esc_attr($ticket); ?>">
                    <input type="hidden" name="tcarm_access_csrf" value="<?php echo esc_attr($this->applicant_csrf('confirm|' . $ticket)); ?>">
                    <button type="submit" class="tcarm-button tcarm-front-button tcarm-front-button--primary"><?php echo esc_html($this->access_text('continue')); ?></button>
                </form>
            <?php elseif (!$confirm): ?>
                <p><?php echo esc_html($this->access_text('cooldown')); ?></p>
                <form method="post" action="<?php echo esc_url($this->applicant_page_url($mode)); ?>">
                    <?php wp_nonce_field('tcarm_status_lookup', 'tcarm_status_nonce'); ?>
                    <input type="hidden" name="tcarm_status_lookup" value="1">
                    <input type="hidden" name="tcarm_lookup_mode" value="<?php echo esc_attr($mode); ?>">
                    <input type="hidden" name="tcarm_lang" value="<?php echo esc_attr($this->current_language()); ?>">
                    <input type="hidden" name="tcarm_access_csrf" value="<?php echo esc_attr($this->applicant_csrf('lookup')); ?>">
                    <input type="hidden" name="tcarm_form_loaded_at" value="<?php echo esc_attr(time()); ?>">
                    <input type="hidden" name="application_code" value="<?php echo esc_attr($this->applicant_lookup_form_data['application_code']); ?>">
                    <input type="hidden" name="contact_email" value="<?php echo esc_attr($this->applicant_lookup_form_data['contact_email']); ?>">
                    <?php echo wp_kses($this->render_turnstile_widget('status'), $this->frontend_shortcode_allowed_tags()); ?>
                    <button type="submit" class="tcarm-button tcarm-front-button tcarm-front-button--primary"><?php echo esc_html($this->access_text('resend')); ?></button>
                </form>
            <?php endif; ?>
            <div class="tcarm-actions tcarm-front-actions"><a class="tcarm-button-secondary tcarm-front-button tcarm-front-button--secondary" href="<?php echo esc_url(add_query_arg('tcarm_lookup_new', '1', $this->applicant_page_url('status'))); ?>"><?php echo esc_html($this->access_text('back')); ?></a></div>
        </section></div>
        <?php
        return ob_get_clean();
    }

    private function access_text($key, $lang = '') {
        $defaults = self::applicant_access_strings($lang ?: $this->current_language());
        return $this->t('access.' . $key, isset($defaults['access.' . $key]) ? $defaults['access.' . $key] : '', $lang);
    }

    private static function applicant_access_strings($lang) {
        $keys = array('sent_title', 'sent_body', 'delivery_help', 'expires', 'cooldown', 'resend', 'back', 'confirm_title', 'confirm_body', 'continue', 'invalid_title', 'invalid_body', 'email_subject', 'email_body');
        $messages = array(
            'en' => array('Check your email', 'If the application number and email address match our records, we will send an email containing a verification link.', 'If the email does not arrive, check your spam folder and wait a while before trying again.', 'The verification link is valid for 15 minutes. After verification, access lasts for one hour.', 'Please wait at least 60 seconds before requesting another email.', 'Resend verification email', 'Back to lookup', 'Confirm access', 'Press the button below to verify your email and continue. Only continue if you requested access.', 'Confirm and continue', 'Verification required', 'This link or access session is invalid, expired, or already used. Request a new verification email.', 'Verify your ShinseiFlow application access', "To access your application, open the link below and press Confirm and continue.\n\n{verification_url}\n\nThis link expires in 15 minutes and can only be used once. If you did not request this email, ignore it."),
            'ja' => array('メールをご確認ください', '入力された申請番号とメールアドレスが登録情報と一致する場合、確認用リンクを記載したメールをお送りします。', 'メールが届かない場合は、迷惑メールフォルダをご確認のうえ、しばらく経ってから再度お試しください。', '確認用リンクの有効期限は15分です。確認後は1時間アクセスできます。', '再送信する場合は、60秒以上お待ちください。', '確認メールを再送信', '照会画面に戻る', 'アクセスの確認', 'メールアドレスを確認して続行します。ご自身で照会を行った場合のみ、下のボタンを押してください。', '確認して続行', 'メールでの確認が必要です', 'リンクまたはアクセスの有効期限が切れているか、使用済み・無効です。確認メールを再度お申し込みください。', 'ShinseiFlow 申請アクセスの確認', "申請にアクセスするには、次のリンクを開き「確認して続行」を押してください。\n\n{verification_url}\n\nリンクの有効期限は15分で、一度だけ使用できます。お心当たりがない場合は、このメールを破棄してください。"),
            'zh-Hant' => array('請確認您的電子郵件', '若輸入的申請編號及電子郵件與登記資料一致，我們將寄送包含驗證連結的郵件。', '若未收到郵件，請檢查垃圾郵件資料夾，稍候再試。', '驗證連結有效期限為15分鐘，驗證後可存取1小時。', '重新寄送前，請至少等候60秒。', '重新寄送驗證信', '返回查詢畫面', '確認存取', '按下按鈕以驗證電子郵件並繼續。僅在您本人要求查詢時繼續。', '確認並繼續', '需要電子郵件驗證', '此連結或工作階段已失效、過期或使用完畢，請重新申請驗證信。', '驗證您的 ShinseiFlow 申請存取', "如需存取申請，請開啟以下連結並按下「確認並繼續」。\n\n{verification_url}\n\n連結有效期限為15分鐘，且只能使用一次。若您未提出要求，請忽略此郵件。"),
            'zh-Hans' => array('请查收电子邮件', '若输入的申请编号及电子邮件与登记信息一致，我们将发送包含验证链接的邮件。', '若未收到邮件，请检查垃圾邮件文件夹，稍后重试。', '验证链接有效期为15分钟，验证后可访问1小时。', '重新发送前，请至少等待60秒。', '重新发送验证邮件', '返回查询页面', '确认访问', '点击按钮验证电子邮件并继续。仅在您本人请求查询时继续。', '确认并继续', '需要电子邮件验证', '此链接或会话已失效、过期或使用完毕，请重新申请验证邮件。', '验证您的 ShinseiFlow 申请访问', "如需访问申请，请打开以下链接并点击“确认并继续”。\n\n{verification_url}\n\n链接有效期为15分钟，且只能使用一次。若您未提出请求，请忽略此邮件。"),
            'ko' => array('이메일을 확인해 주세요', '입력한 신청 번호와 이메일 주소가 등록 정보와 일치하면 확인 링크가 포함된 이메일을 보내 드립니다.', '메일이 도착하지 않으면 스팸 폴더를 확인하고 잠시 후 다시 시도해 주세요.', '확인 링크는 15분 동안 유효하며, 확인 후 1시간 동안 접근할 수 있습니다.', '다시 보내려면 60초 이상 기다려 주세요.', '확인 이메일 다시 보내기', '조회 화면으로 돌아가기', '접근 확인', '버튼을 눌러 이메일을 확인하고 계속하세요. 직접 조회를 요청한 경우에만 진행하세요.', '확인하고 계속', '이메일 확인이 필요합니다', '링크 또는 세션이 만료되었거나 이미 사용되었거나 유효하지 않습니다. 확인 이메일을 다시 요청해 주세요.', 'ShinseiFlow 신청 접근 확인', "신청에 접근하려면 아래 링크를 열고 확인하고 계속 버튼을 눌러 주세요.\n\n{verification_url}\n\n링크는 15분 동안 유효하며 한 번만 사용할 수 있습니다. 요청하지 않았다면 이 메일을 무시해 주세요."),
        );
        $out = array();
        foreach ($keys as $index => $key) {
            $out['access.' . $key] = $messages[isset($messages[$lang]) ? $lang : 'en'][$index];
        }
        $lookup = array(
            'en' => 'Enter your application number and email address to request a verification email.',
            'ja' => '申請番号とメールアドレスを入力して、確認メールをお申し込みください。',
            'zh-Hant' => '請輸入申請編號及電子郵件，以申請驗證信。',
            'zh-Hans' => '请输入申请编号及电子邮件，以申请验证邮件。',
            'ko' => '신청 번호와 이메일 주소를 입력하여 확인 이메일을 요청해 주세요.',
        );
        $out['access.lookup_description'] = isset($lookup[$lang]) ? $lookup[$lang] : $lookup['en'];
        return $out;
    }

    public function schedule_applicant_access_cleanup() {
        if (!wp_next_scheduled('tcarm_cleanup_applicant_access')) {
            wp_schedule_event(time() + HOUR_IN_SECONDS, 'hourly', 'tcarm_cleanup_applicant_access');
        }
    }

    public function cleanup_applicant_access() {
        global $wpdb;
        foreach (array('ticket', 'session', 'rate', 'return') as $kind) {
            $prefix = 'tcarm_auth_' . $kind . '_';
            $rows = $wpdb->get_results($wpdb->prepare('SELECT option_name, option_value FROM %i WHERE option_name LIKE %s AND option_name < %s ORDER BY option_name LIMIT 2000', $wpdb->options, $wpdb->esc_like($prefix) . '%', $prefix . sprintf('%012d', time()) . '_'));
            foreach ($rows as $row) {
                $this->applicant_option_consume($row->option_name, $row->option_value);
            }
        }
        $rows = $wpdb->get_results($wpdb->prepare('SELECT option_name, option_value FROM %i WHERE option_name LIKE %s AND CAST(option_value AS UNSIGNED) <= %d LIMIT 2000', $wpdb->options, $wpdb->esc_like('tcarm_auth_cooldown_') . '%', time()));
        foreach ($rows as $row) {
            $this->applicant_option_consume($row->option_name, $row->option_value);
        }
    }
}
