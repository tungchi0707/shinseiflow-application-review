<?php
if (!defined('ABSPATH')) {
    exit;
}

trait TCARM_Shortcodes_Trait {
    private $invalid_radio_fields = array();
    private $invalid_checkbox_group_fields = array();

    public function shortcode_application_form($atts = array()) {
        $this->set_current_form_options_from_shortcode($atts);
        $request_method = isset($_SERVER['REQUEST_METHOD']) && is_string($_SERVER['REQUEST_METHOD']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'])) : '';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- This read-only result is protected by its browser-bound receipt; retrying uses a nonce-checked POST.
        if ($request_method === 'GET' && isset($_GET['tcarm_submission_result'])) {
            return $this->render_submission_result();
        }
        // Recovery is a one-time GET, not another submission of the failed POST.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- A random credential, browser binding and atomic consumption protect this read.
        if ($request_method === 'GET' && isset($_GET['tcarm_submit_retry'])) {
            $this->applicant_access_headers();
            $saved = $this->consume_frontend_submit_error();
            $errors = array(__('The failed submission could not be restored. The saved form has expired, has already been restored, or is unavailable in this browser. Please enter your information again.', 'shinseiflow-application-review'));
            if ($saved) {
                $this->attachment_context(0, array('tcarm_upload_flow' => $saved['flow']));
                $errors = $saved['errors'];
                $data = $this->frontend_retry_data($saved['data'], $saved['data'], $errors);
                return $this->render_frontend_form($data, array_values(array_unique($errors)), $saved['consents']);
            }
            return $this->render_frontend_form(array(), $errors);
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Step only selects the frontend form state; confirm submissions verify the frontend nonce immediately below.
        $step = isset($_POST['tcarm_step']) ? sanitize_key(wp_unslash($_POST['tcarm_step'])) : 'form';
        $errors = array();
        $data = array();
        if (isset($_POST['tcarm_back_to_form'])) {
            check_admin_referer('tcarm_frontend_form', 'tcarm_nonce');
            $data = $this->sanitize_application_data($_POST);
            return $this->render_frontend_form($data, $this->attachment_validation_errors());
        }
        if ($step === 'confirm') {
            check_admin_referer('tcarm_frontend_form', 'tcarm_nonce');
            $settings = self::get_settings();
            if ($settings['honeypot_enabled'] === '1' && $this->posted_honeypot_has_value()) {
                $this->log_blocked_submission('Application submission', 'honeypot', 'Hidden field was filled in', $this->extract_contact_from_post());
                return $this->render_frontend_form(array(), array(__('Could not verify your input. Please wait a moment and try again.', 'shinseiflow-application-review')));
            }
            if ($settings['honeypot_enabled'] === '1' && $this->is_too_fast_submission()) {
                $this->log_blocked_submission('Application submission', 'too_fast', 'Submission time was too short', $this->extract_contact_from_post());
                return $this->render_frontend_form(array(), array(__('The submission was too fast. Please check your input and try again.', 'shinseiflow-application-review')));
            }
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Full form payload is sanitized by sanitize_application_data() immediately after nonce verification.
            $data = $this->sanitize_application_data($_POST);
            $errors = array_merge($this->validate_application_data($data, false), $this->validate_consent_items_from_post());
            if ($this->turnstile_enabled_for('form') && !$this->verify_turnstile_response()) {
                $errors[] = __('Robot prevention verification failed. Please try again.', 'shinseiflow-application-review');
            }
            if ($errors) {
                return $this->render_frontend_form($data, $errors);
            }
            $request_uploads = array();
            if ($this->request_has_new_file_uploads() && !$this->check_frontend_upload_rate_limit($data)) {
                $this->log_blocked_submission('Application submission', 'upload_rate_limit', 'Repeated file uploads in a short time', $data);
                return $this->render_frontend_form($data, array(__('Too many submissions were made. Please wait a while and try again.', 'shinseiflow-application-review')));
            }
            $file_errors = $this->process_file_uploads($data, 0, $request_uploads);
            $errors = array_merge($this->validate_application_data($data), $file_errors);
            if ($errors) {
                $this->cleanup_request_uploads($request_uploads);
                $this->clear_request_upload_values($data, $request_uploads);
                return $this->render_frontend_form($data, $errors);
            }
            return $this->render_confirm($data);
        }
        return $this->render_frontend_form(array(), array());
    }

    public function handle_frontend_submit() {
        if (isset($_POST['tcarm_back_to_form'])) {
            return;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Submit marker only routes to the edit handler; the handler verifies its own nonce.
        if (isset($_POST['tcarm_edit_final_submit'])) {
            $this->handle_frontend_edit_submit();
            return;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Submit marker only detects whether this request belongs to the frontend form; nonce is verified immediately below.
        if (!isset($_POST['tcarm_final_submit'])) {
            return;
        }
        if (!isset($_POST['tcarm_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['tcarm_nonce'])), 'tcarm_frontend_form')) {
            wp_die(esc_html__('Invalid request.', 'shinseiflow-application-review'));
        }
        // Keep missing/non-string input distinct from a supplied but unsupported language.
        $redirect_lang = isset($_POST['tcarm_lang']) && is_string($_POST['tcarm_lang']) ? $this->normalize_language_code(sanitize_text_field(wp_unslash($_POST['tcarm_lang']))) : null;
        $settings = self::get_settings();
        if ($settings['honeypot_enabled'] === '1' && $this->posted_honeypot_has_value()) {
            $this->log_blocked_submission('Application submission', 'honeypot', 'Hidden field was filled in', $this->extract_contact_from_post());
            wp_die(esc_html__('Invalid request.', 'shinseiflow-application-review'));
        }
        if ($settings['honeypot_enabled'] === '1' && $this->is_too_fast_submission()) {
            $this->log_blocked_submission('Application submission', 'too_fast', 'Submission time was too short', $this->extract_contact_from_post());
            wp_die(esc_html__('The submission was too fast. Please check your input and try again.', 'shinseiflow-application-review'));
        }
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- submission_request() validates only the random receipt, flow and server-side browser binding.
        $submission = $this->submission_request($_POST);
        if (!$submission) {
            wp_die(esc_html__('This submission receipt is invalid, expired, or unavailable in this browser. No new application has been created by this retry.', 'shinseiflow-application-review'));
        }
        if ($submission['state'] !== 'ready') {
            $this->redirect_submission_result($this->execute_submission($submission), $redirect_lang ?? $this->current_language());
        }
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Full form payload is sanitized by sanitize_application_data() immediately after nonce verification.
        $data = $this->sanitize_application_data($_POST);
        $errors = array_merge($this->validate_application_data($data), $this->validate_consent_items_from_post());
        if ($this->turnstile_enabled_for('form')) {
            $verified = isset($_POST['tcarm_turnstile_verified']) ? sanitize_text_field(wp_unslash($_POST['tcarm_turnstile_verified'])) : '';
            if (!$verified || !wp_verify_nonce($verified, 'tcarm_turnstile_verified_' . $this->application_data_hash($data))) {
                $errors[] = __('Robot prevention verification failed. Please try again.', 'shinseiflow-application-review');
            }
        }
        if (!$errors) {
            $ip = $this->get_request_ip();
            if (!$this->check_rate_limit_if_enabled('submit_ip', $ip, 5, 10 * MINUTE_IN_SECONDS) || !$this->check_rate_limit_if_enabled('submit_email', strtolower($data['contact_email']), 3, 10 * MINUTE_IN_SECONDS)) {
                $this->log_blocked_submission('Application submission', 'rate_limit', 'Repeated submissions in a short time', $data);
                wp_die(esc_html__('Too many submissions were made. Please wait a while and try again.', 'shinseiflow-application-review'));
            }
            $result = $this->execute_submission($submission, $data);
            if ($result['kind'] !== 'failed') {
                $this->redirect_submission_result($result, $redirect_lang ?? $this->current_language());
            }
            $errors = array(__('Your application could not be saved. Please review the form and try again.', 'shinseiflow-application-review'));
        }
        // Prepare recovery only for a failed, nonce-verified submission.
        $consents = array();
        if ($this->frontend_submit_error_name($this->attachment_flow) !== '') {
            foreach (self::get_consent_items() as $key => $item) {
                if ($item['enabled'] === '1' && (!isset($item['show_checkbox']) || $item['show_checkbox'] === '1') && isset($_POST['tcarm_consents'][$key]) && $_POST['tcarm_consents'][$key] === '1') {
                    $consents[$key] = '1';
                }
            }
            // Only file references are collected, then checked individually against server records.
            $source = array();
            foreach (self::get_fields() as $key => $field) {
                if ($field['type'] === 'file' && isset($_POST[$key])) {
                    // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- frontend_retry_data() accepts only server-verified pending references.
                    $source[$key] = wp_unslash($_POST[$key]);
                }
            }
            $data = $this->frontend_retry_data($data, $source, $errors);
        }
        $this->redirect_frontend_submit_error($data, $errors, $redirect_lang ?? '', $consents);
    }

    public function prepare_frontend_submit_error() {
        // Set response/cache protection before the theme outputs headers or form contents.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- A query marker only disables caching; it does not disclose or authorize data.
        if (isset($_GET['tcarm_submit_retry'])) {
            $this->applicant_access_headers();
        }
    }

    private function frontend_submit_error_name($flow) {
        $browser = $this->attachment_browser();
        if ($browser === '' || !is_string($flow) || !preg_match('/\A[a-f0-9]{64}\z/D', $flow)) {
            return '';
        }
        return 'tcarm_last_errors_' . hash_hmac('sha256', $browser . '|' . $flow, wp_salt('auth'));
    }

    private function frontend_retry_data($data, $source, &$errors) {
        $safe = array();
        foreach (self::get_fields() as $key => $field) {
            if ($field['type'] !== 'file') {
                // These values have already passed sanitize_application_data(); do not unslash them twice.
                $safe[$key] = isset($data[$key]) ? $data[$key] : '';
                continue;
            }
            $value = isset($source[$key]) ? $source[$key] : '';
            $refs = array();
            if ($value !== '' && $value !== array()) {
                $entries = $this->attachment_entries($value);
                if (!$entries || count($entries) > $this->upload_settings()['max_uploads']) {
                    $errors[] = __('Some attachments are no longer available. Please select those files again.', 'shinseiflow-application-review');
                    $entries = array();
                }
                foreach ($entries as $entry) {
                    $ref = is_array($entry) && count($entry) === 1 && isset($entry['upload_ref']) ? $entry['upload_ref'] : '';
                    $record = $this->attachment_record($ref);
                    if (!$record || $record['state'] !== 'pending' || !$this->resolve_attachment_reference($ref, $key)) {
                        $errors[] = __('Some attachments are no longer available. Please select those files again.', 'shinseiflow-application-review');
                        continue;
                    }
                    $refs[$ref] = array('upload_ref' => $ref);
                }
            }
            $safe[$key] = $refs ? wp_json_encode(array_values($refs)) : '';
        }
        return $safe;
    }

    private function redirect_frontend_submit_error($data, $errors, $lang, $consents) {
        $this->applicant_access_headers();
        $flow = $this->attachment_flow;
        $name = $this->frontend_submit_error_name($flow);
        $args = array('tcarm_submit_retry' => 'unavailable');
        if ($name !== '') {
            $token = bin2hex(random_bytes(32));
            $expires = time() + 10 * MINUTE_IN_SECONDS;
            $raw = wp_json_encode(array('flow' => $flow, 'token_hash' => hash('sha256', $token), 'expires' => $expires, 'data' => $data, 'consents' => $consents, 'errors' => array_values(array_unique($errors))));
            if (is_string($raw)) {
                // One short-lived, non-autoload record per browser/flow; a later failure replaces the old credential.
                if (!add_option($name, $raw, '', false)) {
                    update_option($name, $raw, false);
                }
                $scheduled = wp_next_scheduled('tcarm_cleanup_frontend_submit_error', array($name)) || wp_schedule_single_event($expires, 'tcarm_cleanup_frontend_submit_error', array($name));
                if ($scheduled && $this->applicant_option_read($name) === $raw) {
                    $args = array('tcarm_submit_retry' => $token, 'tcarm_retry_flow' => $flow);
                } else {
                    $this->applicant_option_consume($name, $raw);
                }
            }
        }
        if ($this->should_add_lang_query($lang)) {
            $args['lang'] = $lang;
        }
        wp_safe_redirect(add_query_arg($args, remove_query_arg(array('tcarm_submitted', 'tcarm_code', 'tcarm_token', 'tcarm_submit_retry', 'tcarm_retry_flow', 'tcarm_submission_result', 'tcarm_upload_flow', 'tcarm_notification_pending'))), 303);
        exit;
    }

    private function consume_frontend_submit_error() {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- This is a browser-bound single-use recovery credential, not a WordPress authentication token.
        $token = isset($_GET['tcarm_submit_retry']) && is_string($_GET['tcarm_submit_retry']) ? filter_var(wp_unslash($_GET['tcarm_submit_retry']), FILTER_VALIDATE_REGEXP, array('options' => array('regexp' => '/\A[a-f0-9]{64}\z/D', 'default' => ''))) : '';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Flow is checked against the browser-bound server record below.
        $flow = isset($_GET['tcarm_retry_flow']) && is_string($_GET['tcarm_retry_flow']) ? filter_var(wp_unslash($_GET['tcarm_retry_flow']), FILTER_VALIDATE_REGEXP, array('options' => array('regexp' => '/\A[a-f0-9]{64}\z/D', 'default' => ''))) : '';
        $name = $this->frontend_submit_error_name($flow);
        if ($name === '' || !preg_match('/\A[a-f0-9]{64}\z/D', $token)) {
            return null;
        }
        $raw = $this->applicant_option_read($name);
        $saved = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($saved) || !isset($saved['expires'], $saved['flow'], $saved['token_hash'], $saved['data'], $saved['consents'], $saved['errors']) || $saved['expires'] <= time() || $saved['flow'] !== $flow || !is_string($saved['token_hash']) || !hash_equals($saved['token_hash'], hash('sha256', $token)) || !is_array($saved['data']) || !is_array($saved['consents']) || !is_array($saved['errors']) || !$saved['errors']) {
            return null;
        }
        return $this->applicant_option_consume($name, $raw) ? $saved : null;
    }

    private function clear_frontend_submit_error() {
        $name = $this->frontend_submit_error_name($this->attachment_flow);
        if ($name !== '') {
            $raw = $this->applicant_option_read($name);
            if (is_string($raw)) {
                $this->applicant_option_consume($name, $raw);
            }
        }
    }

    public function cleanup_frontend_submit_error($name) {
        if (!is_string($name) || !preg_match('/\Atcarm_last_errors_[a-f0-9]{64}\z/D', $name)) {
            return;
        }
        $raw = $this->applicant_option_read($name);
        if (!is_string($raw)) {
            return;
        }
        $saved = json_decode($raw, true);
        if (is_array($saved) && isset($saved['expires']) && $saved['expires'] > time()) {
            wp_schedule_single_event($saved['expires'], 'tcarm_cleanup_frontend_submit_error', array($name));
        } elseif (!$this->applicant_option_consume($name, $raw)) {
            wp_schedule_single_event(time() + MINUTE_IN_SECONDS, 'tcarm_cleanup_frontend_submit_error', array($name));
        }
    }

    private function handle_frontend_edit_submit() {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Public edit submit reads sanitized code first to identify the application-specific nonce action verified immediately below.
        $code = isset($_POST['application_code']) ? sanitize_text_field(wp_unslash($_POST['application_code'])) : '';
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Public edit submit reads sanitized token first to resolve the application before verifying the application-specific nonce.
        $token = isset($_POST['tcarm_token']) ? sanitize_text_field(wp_unslash($_POST['tcarm_token'])) : '';
        $item = $this->get_application_by_code($code);
        $item = $item ? $this->applicant_fresh_application($item->id) : null;
        if (!$item || !$this->verify_access_token($item, $token)) {
            wp_die(esc_html__('Invalid request.', 'shinseiflow-application-review'));
        }
        if ($item->status !== 'rejected') {
            wp_die(esc_html__('This application cannot be edited.', 'shinseiflow-application-review'));
        }
        if (!isset($_POST['tcarm_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['tcarm_nonce'])), 'tcarm_frontend_edit_' . $item->application_code)) {
            wp_die(esc_html__('Invalid request.', 'shinseiflow-application-review'));
        }
        $settings = self::get_settings();
        if ($settings['honeypot_enabled'] === '1' && $this->posted_honeypot_has_value()) {
            $this->log_blocked_submission('Resubmission', 'honeypot', 'Hidden field was filled in', $this->extract_contact_from_post());
            wp_die(esc_html__('Invalid request.', 'shinseiflow-application-review'));
        }
        if ($settings['honeypot_enabled'] === '1' && $this->is_too_fast_submission()) {
            $this->log_blocked_submission('Resubmission', 'too_fast', 'Submission time was too short', $this->extract_contact_from_post());
            wp_die(esc_html__('The submission was too fast. Please check your input and try again.', 'shinseiflow-application-review'));
        }
        if ($this->turnstile_enabled_for('edit') && !$this->verify_turnstile_response()) {
            wp_die(esc_html__('Robot prevention verification failed.', 'shinseiflow-application-review'));
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Application-specific nonce is verified above; the full edit payload is sanitized by sanitize_application_data().
        $data = $this->sanitize_application_data($_POST, (int) $item->id);
        $request_uploads = array();
        $errors = array_merge($this->validate_application_data($data, false), $this->validate_consent_items_from_post());
        if (!$errors && $this->request_has_new_file_uploads() && !$this->check_frontend_upload_rate_limit($data)) {
            $this->log_blocked_submission('Resubmission', 'upload_rate_limit', 'Repeated file uploads in a short time', $data);
            $errors[] = __('Too many submissions were made. Please wait a while and try again.', 'shinseiflow-application-review');
        }
        if (!$errors) {
            $file_errors = $this->process_file_uploads($data, (int) $item->id, $request_uploads);
            $errors = array_merge($this->validate_application_data($data), $file_errors);
        }
        if ($errors) {
            $this->cleanup_request_uploads($request_uploads);
            set_transient('tcarm_edit_errors_' . $item->application_code, $errors, 60);
            $edit_error_args = array('tcarm_edit_error' => '1');
            $edit_lang = isset($_POST['tcarm_lang']) ? $this->normalize_language_code(sanitize_text_field(wp_unslash($_POST['tcarm_lang']))) : '';
            if ($this->should_add_lang_query($edit_lang)) {
                $edit_error_args['lang'] = $edit_lang;
            }
            wp_safe_redirect(add_query_arg($edit_error_args, remove_query_arg(array('tcarm_edit_updated', 'tcarm_submitted', 'tcarm_code', 'code', 'token'))));
            exit;
        }
        if (!$this->check_rate_limit_if_enabled('edit_ip', $this->get_request_ip(), 5, 30 * MINUTE_IN_SECONDS)) {
            $this->cleanup_request_uploads($request_uploads);
            $this->log_blocked_submission('Resubmission', 'rate_limit', 'Repeated submissions in a short time', $data);
            wp_die(esc_html__('Too many submissions were made. Please wait a while and try again.', 'shinseiflow-application-review'));
        }
        if (!$this->claim_attachment_uploads($data)) {
            $this->cleanup_request_uploads($request_uploads);
            wp_die(esc_html($this->attachment_error_text()));
        }
        $data = $this->migrate_application_attachments((int) $item->id, $data);
        if ($this->attachment_commit_failed) {
            $this->cleanup_request_uploads($request_uploads);
            wp_die(esc_html($this->attachment_error_text()));
        }
        global $wpdb;
        $update = array_merge($data, array(
            'form_data_json' => $this->submission_json($data, $item),
            'status' => 'pending',
            'reviewed_at' => null,
            'last_resubmitted_at' => current_time('mysql'),
            'last_status_changed_at' => current_time('mysql'),
            'resubmit_count' => (int) $item->resubmit_count + 1,
            'updated_at' => current_time('mysql'),
        ));
        $filtered_update = self::filter_db_data($update);
        $access_revoked = strtolower($data['contact_email']) === strtolower($item->contact_email) || $this->revoke_applicant_access($item->id) === true;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Required plugin-owned custom application table resubmission update; WordPress core APIs do not apply.
        $updated_rows = $access_revoked ? $wpdb->update(self::table_name(), $filtered_update, array('id' => (int) $item->id), $this->application_db_formats_for($filtered_update), array('%d')) : false;
        if ($updated_rows === false) {
            $this->cleanup_request_uploads($request_uploads);
            set_transient('tcarm_edit_errors_' . $item->application_code, array($access_revoked ? __('Could not update the application content.', 'shinseiflow-application-review') : __('Applicant access could not be safely revoked. The operation was stopped. Please try again.', 'shinseiflow-application-review')), 60);
            $edit_error_args = array('tcarm_edit_error' => '1');
            $edit_lang = isset($_POST['tcarm_lang']) ? $this->normalize_language_code(sanitize_text_field(wp_unslash($_POST['tcarm_lang']))) : '';
            if ($this->should_add_lang_query($edit_lang)) {
                $edit_error_args['lang'] = $edit_lang;
            }
            wp_safe_redirect(add_query_arg($edit_error_args, remove_query_arg(array('tcarm_edit_updated', 'tcarm_submitted', 'tcarm_code', 'code', 'token'))));
            exit;
        }
        self::flush_application_cache();
        $updated = $this->get_application((int) $item->id);
        $this->cleanup_replaced_attachments((int) $item->id);
        if ($updated) {
            $this->append_application_history((int) $item->id, 'resubmitted', 'Applicant');
            $settings = self::get_settings();
            $this->send_template_email($settings['recipient_email'], 'resubmitted', $updated, true);
        }
        $edit_success_args = array('tcarm_edit_updated' => '1');
        $edit_lang = isset($_POST['tcarm_lang']) ? $this->normalize_language_code(sanitize_text_field(wp_unslash($_POST['tcarm_lang']))) : '';
        if ($this->should_add_lang_query($edit_lang)) {
            $edit_success_args['lang'] = $edit_lang;
        }
        wp_safe_redirect(add_query_arg($edit_success_args, remove_query_arg(array('tcarm_edit_error', 'code', 'token'))));
        exit;
    }

    private function posted_honeypot_has_value() {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Honeypot value is read inside nonce-protected frontend submit and lookup flows.
        $honeypot_value = isset($_POST['tcarm_website']) ? sanitize_text_field(wp_unslash($_POST['tcarm_website'])) : '';
        return trim($honeypot_value) !== '';
    }

    private function check_frontend_upload_rate_limit($data) {
        $email = isset($data['contact_email']) ? sanitize_email((string) $data['contact_email']) : '';
        if (!$this->check_rate_limit_if_enabled('upload_ip', $this->get_request_ip(), 5, 10 * MINUTE_IN_SECONDS)) {
            return false;
        }
        if ($email === '' || !is_email($email)) {
            return true;
        }
        return $this->check_rate_limit_if_enabled('upload_email', strtolower($email), 3, 10 * MINUTE_IN_SECONDS);
    }

    private function sanitize_application_data($source, $application_id = 0) {
        $this->attachment_context($application_id, $source);
        $fields = self::get_fields();
        $data = array();
        $this->invalid_radio_fields = array();
        $this->invalid_checkbox_group_fields = array();
        foreach ($fields as $key => $field) {
            $has_raw_value = is_array($source) && array_key_exists($key, $source);
            $raw = $has_raw_value ? wp_unslash($source[$key]) : '';
            $type = isset($field['type']) ? $field['type'] : 'text';
            if ($type === 'checkbox_group') {
                $data[$key] = array();
                if (!$has_raw_value) {
                    continue;
                }
                if (!is_array($raw)) {
                    $this->invalid_checkbox_group_fields[$key] = true;
                    continue;
                }
                $choices = $this->dropdown_choice_values($field);
                if (count($raw) > count($choices)) {
                    $this->invalid_checkbox_group_fields[$key] = true;
                }
                foreach ($raw as $raw_value) {
                    if (!is_string($raw_value)) {
                        $this->invalid_checkbox_group_fields[$key] = true;
                        continue;
                    }
                    $choice_value = sanitize_title($raw_value);
                    if (!in_array($choice_value, $choices, true)) {
                        $this->invalid_checkbox_group_fields[$key] = true;
                        continue;
                    }
                    if (!in_array($choice_value, $data[$key], true)) {
                        $data[$key][] = $choice_value;
                    }
                }
            } elseif ($type === 'radio') {
                if (is_array($raw)) {
                    $this->invalid_radio_fields[$key] = true;
                    $data[$key] = '';
                } else {
                    $data[$key] = sanitize_title($raw);
                }
            } elseif ($type === 'dropdown') {
                $data[$key] = sanitize_title($raw);
            } elseif ($type === 'file') {
                $data[$key] = $this->sanitize_file_value($has_raw_value ? $raw : '', $key);
            } elseif ($type === 'email') {
                $data[$key] = sanitize_email($raw);
            } elseif ($type === 'url') {
                $data[$key] = esc_url_raw($raw);
            } elseif ($type === 'tel') {
                $data[$key] = sanitize_text_field($raw);
            } elseif ($type === 'date') {
                $data[$key] = sanitize_text_field($raw);
            } elseif ($type === 'textarea') {
                $data[$key] = sanitize_textarea_field($raw);
            } else {
                $data[$key] = sanitize_text_field($raw);
            }
        }
        return $data;
    }

    private function validate_application_data($data, $validate_file_fields = true) {
        $errors = $this->attachment_validation_errors();
        $fields = self::get_fields();
        foreach ($fields as $key => $field) {
            $field = $this->apply_field_translation($field);
            $type = isset($field['type']) ? $field['type'] : 'text';
            $invalid_radio_value = $type === 'radio' && !empty($this->invalid_radio_fields[$key]);
            $invalid_checkbox_group_value = $type === 'checkbox_group' && !empty($this->invalid_checkbox_group_fields[$key]);
            if (isset($field['enabled']) && $field['enabled'] !== '1') {
                continue;
            }
            if (!$validate_file_fields && $type === 'file') {
                continue;
            }
            if ($field['required'] === '1') {
                $is_empty = empty($data[$key]);
                if ($type === 'checkbox_group') {
                    $is_empty = !is_array($data[$key]) || empty($data[$key]);
                } elseif ($type === 'radio' && $invalid_radio_value) {
                    $is_empty = false;
                } elseif ($type === 'file') {
                    $is_empty = empty($this->decode_file_attachments(isset($data[$key]) ? $data[$key] : ''));
                    if ($is_empty && (!TCARM_Attachment_Crypto::available() || (TCARM_Attachment_Storage::read(TCARM_Attachment_Storage::GUARD) !== null && !TCARM_Attachment_Storage::key()))) { $errors[] = $this->attachment_unavailable_text(); }
                }
                if ($is_empty) {
                    /* translators: %s: field label. */
                    $errors[] = sprintf(__('%s is required.', 'shinseiflow-application-review'), $field['label']);
                }
            }
            if ($invalid_radio_value || (!empty($data[$key]) && in_array($type, array('dropdown', 'radio'), true) && !in_array((string) $data[$key], $this->dropdown_choice_values($field), true))) {
                /* translators: %s: field label. */
                $errors[] = sprintf(__('The selected value for %s is invalid.', 'shinseiflow-application-review'), $field['label']);
            }
            if ($invalid_checkbox_group_value || ($type === 'checkbox_group' && (!is_array($data[$key]) || count($data[$key]) > count($this->dropdown_choice_values($field)) || array_diff($data[$key], $this->dropdown_choice_values($field))))) {
                /* translators: %s: field label. */
                $errors[] = sprintf(__('The selected value for %s is invalid.', 'shinseiflow-application-review'), $field['label']);
            }
            if (!empty($data[$key]) && isset($field['type']) && $field['type'] === 'email' && !is_email($data[$key])) {
                /* translators: %s: field label. */
                $errors[] = sprintf(__('%s has an invalid format.', 'shinseiflow-application-review'), $field['label']);
            }
            if (!empty($data[$key]) && isset($field['type']) && $field['type'] === 'url' && !filter_var($data[$key], FILTER_VALIDATE_URL)) {
                /* translators: %s: field label. */
                $errors[] = sprintf(__('%s has an invalid format.', 'shinseiflow-application-review'), $field['label']);
            }
            if (!empty($data[$key]) && isset($field['type']) && $field['type'] === 'tel' && !preg_match('/^[0-9+()\-\s]+$/', $data[$key])) {
                /* translators: %s: field label. */
                $errors[] = sprintf(__('Please enter %s using numbers, hyphens, plus signs, parentheses, and spaces.', 'shinseiflow-application-review'), $field['label']);
            }
            if (!empty($data[$key]) && isset($field['type']) && $field['type'] === 'date' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $data[$key])) {
                /* translators: %s: field label. */
                $errors[] = sprintf(__('Please enter %s in YYYY-MM-DD format.', 'shinseiflow-application-review'), $field['label']);
            }
        }
        return $errors;
    }

    private function render_frontend_steps($current = 'input') {
        if (!$this->should_show_frontend_steps()) {
            return '';
        }
        $steps = array(
            'input' => array('label_key' => 'steps.step1.label', 'title_key' => 'steps.step1.title', 'label' => 'STEP 1', 'title' => 'Input', 'icon' => 'edit_document'),
            'confirm' => array('label_key' => 'steps.step2.label', 'title_key' => 'steps.step2.title', 'label' => 'STEP 2', 'title' => 'Review', 'icon' => 'grading'),
            'complete' => array('label_key' => 'steps.step3.label', 'title_key' => 'steps.step3.title', 'label' => 'STEP 3', 'title' => 'Submission Complete', 'icon' => 'forward_to_inbox'),
            'review' => array('label_key' => 'steps.step4.label', 'title_key' => 'steps.step4.title', 'label' => 'STEP 4', 'title' => 'Administrator Review', 'icon' => 'check_circle'),
        );
        $html = '<div class="tcarm-front-steps" aria-label="' . esc_attr($this->t('steps.aria_label', 'Application steps')) . '">';
        $index = 1;
        foreach ($steps as $key => $step) {
            $classes = array('tcarm-front-step', 'tcarm-front-step-' . sanitize_html_class($key));
            if ($key === $current) {
                $classes[] = 'is-active';
            }
            $html .= '<div class="' . esc_attr(implode(' ', $classes)) . '" data-step="' . esc_attr($key) . '">';
            $html .= '<span class="tcarm-front-step-icon" aria-hidden="true">' . $this->render_frontend_step_icon($step['icon']) . '</span>';
            $html .= '<span class="tcarm-front-step-body">';
            $html .= '<span class="tcarm-front-step-number">' . esc_html($this->t($step['label_key'], $step['label'])) . '</span>';
            $html .= '<span class="tcarm-front-step-label">' . esc_html($this->t($step['title_key'], $step['title'])) . '</span>';
            $html .= '</span>';
            $html .= '</div>';
            $index++;
        }
        $html .= '</div>';
        return wp_kses($html, $this->frontend_shortcode_allowed_tags());
    }

    private function render_frontend_step_icon($type) {
        $icons = array(
            'edit_document' => 'edit_document',
            'grading' => 'grading',
            'forward_to_inbox' => 'forward_to_inbox',
            'check_circle' => 'check_circle',
        );
        $icon = isset($icons[$type]) ? $icons[$type] : 'edit_document';
        return wp_kses(
            '<span class="tcarm-front-step-symbol material-symbols-outlined" aria-hidden="true">' . esc_html($icon) . '</span>',
            array(
                'span' => array(
                    'class' => true,
                    'aria-hidden' => true,
                ),
            )
        );
    }

    private function frontend_shortcode_allowed_tags() {
        $tags = $this->attachment_html_allowed_tags();

        $tags['div'] = array(
            'class' => true,
            'aria-hidden' => true,
            'aria-label' => true,
            'data-step' => true,
            'data-sitekey' => true,
            'data-theme' => true,
            'data-size' => true,
        );
        $tags['section'] = array(
            'class' => true,
        );
        $tags['h1'] = array(
            'class' => true,
        );
        $tags['h2'] = array(
            'class' => true,
        );
        $tags['h3'] = array(
            'class' => true,
        );
        $tags['p'] = array(
            'class' => true,
        );
        $tags['ul'] = array(
            'class' => true,
        );
        $tags['li'] = array(
            'class' => true,
        );
        $tags['span'] = array(
            'class' => true,
            'aria-hidden' => true,
        );
        $tags['strong'] = array(
            'class' => true,
        );
        $tags['br'] = array();
        $tags['form'] = array(
            'class' => true,
            'method' => true,
            'enctype' => true,
            'action' => true,
        );
        $tags['label'] = array(
            'class' => true,
            'for' => true,
        );
        $tags['input'] = array(
            'id' => true,
            'class' => true,
            'type' => true,
            'name' => true,
            'value' => true,
            'placeholder' => true,
            'tabindex' => true,
            'autocomplete' => true,
            'checked' => true,
            'required' => true,
            'multiple' => true,
            'accept' => true,
            'data-tcarm-validate' => true,
            'data-tcarm-required' => true,
            'aria-required' => true,
        );
        $tags['textarea'] = array(
            'class' => true,
            'name' => true,
            'rows' => true,
            'placeholder' => true,
            'required' => true,
            'data-tcarm-validate' => true,
        );
        $tags['select'] = array(
            'class' => true,
            'name' => true,
            'required' => true,
            'data-tcarm-validate' => true,
        );
        $tags['option'] = array(
            'value' => true,
            'selected' => true,
        );
        $tags['button'] = array(
            'class' => true,
            'type' => true,
            'name' => true,
            'value' => true,
            'formnovalidate' => true,
        );
        $tags['table'] = array(
            'class' => true,
        );
        $tags['tbody'] = array();
        $tags['tr'] = array(
            'class' => true,
        );
        $tags['th'] = array(
            'class' => true,
        );
        $tags['td'] = array(
            'class' => true,
        );
        $tags['noscript'] = array();

        return $tags;
    }

    private function group_application_fields_by_section($item) {
        $fields = self::get_fields();
        $sections = self::get_sections();
        $grouped = array();

        foreach ($sections as $section_key => $section) {
            $normalized = self::normalize_section_key($section_key);
            $grouped[$normalized] = array(
                'label' => $this->translated_section_label($normalized),
                'description' => isset($section['description']) ? $section['description'] : '',
                'enabled' => isset($section['enabled']) ? $section['enabled'] : '1',
                'fields' => array(),
            );
        }

        foreach ($fields as $key => $field) {
            $current_value = $this->application_value($item, $key);
            if (isset($field['enabled']) && $field['enabled'] !== '1' && $current_value === '') {
                continue;
            }
            $section = !empty($field['section']) ? self::normalize_section_key($field['section']) : 'event';
            if (!isset($grouped[$section])) {
                $grouped[$section] = array(
                    'label' => $this->translated_section_label($section),
                    'description' => '',
                    'enabled' => '1',
                    'fields' => array(),
                );
            }
            if (isset($grouped[$section]['enabled']) && $grouped[$section]['enabled'] !== '1' && $current_value === '') {
                continue;
            }
            $grouped[$section]['fields'][$key] = $field;
        }

        return $grouped;
    }

    private function render_application_confirm_cards($item) {
        $grouped = $this->group_application_fields_by_section($item);
        ob_start();
        foreach ($grouped as $section => $section_data):
            if (empty($section_data['fields'])) {
                continue;
            }
            ?>
            <section class="tcarm-front-section tcarm-front-section--confirm tcarm-confirm-section tcarm-confirm-section-<?php echo esc_attr($section); ?>">
                <h2 class="tcarm-front-section-title tcarm-form-section-title"><?php echo esc_html($section_data['label']); ?></h2>
                <?php if (!empty($section_data['description'])): ?><p class="tcarm-front-section-description tcarm-form-section-description"><?php echo nl2br(esc_html($section_data['description'])); ?></p><?php endif; ?>
                <div class="tcarm-front-summary tcarm-confirm-grid">
                    <?php foreach ($section_data['fields'] as $key => $field): $value = $this->application_value($item, $key); ?>
                        <?php
                        $is_file_field = isset($field['type']) && $field['type'] === 'file';
                        $value_html = $is_file_field ? $this->render_file_value_html($value) : nl2br(esc_html($this->format_field_value($value, $field)));
                        ?>
                        <div class="tcarm-front-summary-row tcarm-confirm-row">
                            <div class="tcarm-front-summary-label tcarm-confirm-label"><?php echo esc_html($field['label']); ?></div>
                            <div class="tcarm-front-summary-value tcarm-confirm-value"><?php echo wp_kses($value_html, $this->application_field_value_allowed_tags()); ?></div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </section>
        <?php endforeach;
        $enabled_consents = array();
        foreach (self::get_consent_items() as $consent_key => $consent) {
            $show_checkbox = isset($consent['show_checkbox']) ? $consent['show_checkbox'] === '1' : true;
            if ($consent['enabled'] === '1' && $show_checkbox) {
                $enabled_consents[$consent_key] = $this->apply_consent_translation($consent);
            }
        }
        if ($enabled_consents): ?>
            <section class="tcarm-front-section tcarm-front-section--confirm tcarm-front-section--agreements-confirm tcarm-confirm-section tcarm-confirm-section-consents">
                <h2 class="tcarm-front-section-title tcarm-form-section-title"><?php echo esc_html($this->t('common.consent_items', 'Consent Items')); ?></h2>
                <div class="tcarm-front-summary tcarm-confirm-grid">
                    <?php foreach ($enabled_consents as $consent): ?>
                        <div class="tcarm-front-summary-row tcarm-confirm-row">
                            <div class="tcarm-front-summary-label tcarm-confirm-label"><?php echo esc_html($consent['label']); ?></div>
                            <div class="tcarm-front-summary-value tcarm-confirm-value"><?php echo esc_html($this->t('common.consent_agreed', 'Agreed')); ?></div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </section>
        <?php endif;
        return ob_get_clean();
    }

    private function render_frontend_form($data = array(), $errors = array(), $consents = array()) {
        $this->attachment_context(0);
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public completion state is read-only and values are sanitized before display.
        if (!$errors && isset($_GET['tcarm_submitted']) && sanitize_text_field(wp_unslash($_GET['tcarm_submitted'])) === '1') {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public completion page displays sanitized redirected values after successful submission.
            $code = isset($_GET['tcarm_code']) ? sanitize_text_field(wp_unslash($_GET['tcarm_code'])) : '';
            $completion_description = $this->t('complete.received_description', 'A confirmation email has been sent. An administrator will review the content and contact you again.');
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only notification disclaimer, not an authorization or delivery receipt.
            if (isset($_GET['tcarm_notification_pending'])) {
                $completion_description = __('The application has been saved. Notification delivery could not be confirmed. Contact the site administrator if needed.', 'shinseiflow-application-review');
            }
            $buttons = '<a class="tcarm-button-secondary tcarm-front-button tcarm-front-button--secondary" href="' . esc_url($this->applicant_page_url('status')) . '">' . esc_html($this->t('common.check_status', 'Check application status')) . '</a>';
            return '<div class="tcarm-front tcarm-frontend tcarm-front--result tcarm-frontend-result tcarm-complete-message"><div class="tcarm-form tcarm-front-form tcarm-complete-form">' . wp_kses($this->render_frontend_steps('complete'), $this->frontend_shortcode_allowed_tags()) . '<section class="tcarm-front-section tcarm-form-section tcarm-complete-section"><h2 class="tcarm-front-section-title tcarm-form-section-title">' . esc_html($this->t('complete.received_title', 'Application received')) . '</h2><p class="tcarm-application-number-box"><span class="tcarm-application-number-label">' . esc_html($this->t('common.application_number', 'Application Number')) . '：</span><strong class="tcarm-application-number">' . esc_html($code) . '</strong></p><p>' . esc_html($completion_description) . '</p><div class="tcarm-actions tcarm-front-actions tcarm-result-actions tcarm-complete-actions">' . wp_kses($buttons, $this->frontend_shortcode_allowed_tags()) . '</div></section></div></div>';
        }
        $fields = self::get_fields();
        $settings = self::get_settings();
        if (empty($fields)) {
            return '<div class="tcarm-front tcarm-frontend tcarm-front--form tcarm-front-application-form tcarm-application-form-page tcarm-application-form"><div class="tcarm-form tcarm-front-form"><section class="tcarm-front-section tcarm-form-section"><p class="tcarm-front-notice tcarm-front-notice--info">' . esc_html__('No form fields have been configured.', 'shinseiflow-application-review') . '</p></section></div></div>';
        }
        $this->submission_initialize_form();
        ob_start();
        ?>
        <div class="tcarm-front tcarm-frontend tcarm-front--form tcarm-front-application-form tcarm-application-form-page tcarm-application-form"><form class="tcarm-form" method="post" enctype="multipart/form-data">
            <?php echo wp_kses($this->attachment_flow_field(), $this->frontend_shortcode_allowed_tags()); ?>
            <div class="tcarm-front-header tcarm-front-heading">
                <h1 class="tcarm-front-title"><?php echo esc_html($this->t('form.title', 'Application')); ?></h1>
                <p class="tcarm-front-description"><?php echo esc_html($this->t('form.description', 'Enter the required information, review it, and submit the application.')); ?></p>
            </div>
            <?php echo wp_kses($this->render_frontend_steps('input'), $this->frontend_shortcode_allowed_tags()); ?>
            <input type="hidden" name="tcarm_step" value="confirm">
            <input type="hidden" name="tcarm_lang" value="<?php echo esc_attr($this->current_language()); ?>">
            <?php wp_nonce_field('tcarm_frontend_form', 'tcarm_nonce'); ?>
            <input type="hidden" name="tcarm_form_loaded_at" value="<?php echo esc_attr(time()); ?>">
            <?php if ($settings['honeypot_enabled'] === '1'): ?><div class="tcarm-hp" aria-hidden="true"><label>Website <input type="text" name="tcarm_website" value="" tabindex="-1" autocomplete="off"></label></div><?php endif; ?>
            <?php if ($errors): ?>
                <div class="tcarm-message tcarm-front-notice tcarm-front-notice--error tcarm-error tcarm-alert tcarm-alert-error"><ul><?php foreach ($errors as $error): ?><li><?php echo esc_html($error); ?></li><?php endforeach; ?></ul></div>
            <?php endif; ?>
            <?php echo wp_kses($this->render_form_sections($fields, $data), $this->frontend_shortcode_allowed_tags()); ?>
            <?php echo wp_kses($this->render_consent_items($consents), $this->frontend_shortcode_allowed_tags()); ?>
            <?php echo wp_kses($this->render_turnstile_widget('form'), $this->frontend_shortcode_allowed_tags()); ?>
            <div class="tcarm-actions tcarm-front-actions tcarm-form-actions"><button type="submit" class="tcarm-button tcarm-front-button tcarm-front-button--primary tcarm-submit-button"><?php echo esc_html($this->t('common.review_input', 'Review your input')); ?></button> <a class="tcarm-button-secondary tcarm-front-button tcarm-front-button--secondary" href="<?php echo esc_url($this->get_frontend_page_url('top')); ?>"><?php echo esc_html($this->t('common.back', 'Back')); ?></a></div>
        </form></div>
        <?php
        return ob_get_clean();
    }

    private function render_form_sections($fields, $data) {
        $sections = self::get_sections();
        $grouped = array();
        foreach ($sections as $section_key => $section) {
            if (isset($section['enabled']) && $section['enabled'] !== '1') {
                continue;
            }
            $grouped[self::normalize_section_key($section_key)] = array();
        }
        foreach ($fields as $key => $field) {
            if (isset($field['enabled']) && $field['enabled'] !== '1') {
                continue;
            }
            $section = !empty($field['section']) ? self::normalize_section_key($field['section']) : 'event';
            if (isset($sections[$section]) && $sections[$section]['enabled'] !== '1') {
                continue;
            }
            if (!isset($grouped[$section])) {
                $grouped[$section] = array();
            }
            $grouped[$section][$key] = $field;
        }
        ob_start();
        foreach ($grouped as $section => $section_fields):
            if (empty($section_fields)) {
                continue;
            }
            ?>
            <section class="tcarm-front-section tcarm-form-section tcarm-front-section--<?php echo esc_attr($section); ?> tcarm-form-section-<?php echo esc_attr($section); ?>">
                <h2 class="tcarm-front-section-title tcarm-form-section-title"><?php echo esc_html($this->translated_section_label($section)); ?></h2>
                <div class="tcarm-front-section-body tcarm-section-fields">
                    <?php foreach ($section_fields as $key => $field): ?>
                        <?php echo wp_kses($this->field_input($key, $fields, $data), $this->frontend_shortcode_allowed_tags()); ?>
                    <?php endforeach; ?>
                </div>
            </section>
        <?php endforeach;
        return ob_get_clean();
    }

    private function field_input($key, $fields, $data, $type = null) {
        $field = isset($fields[$key]) ? $fields[$key] : array('label' => $key, 'required' => '0', 'type' => 'text', 'enabled' => '1');
        $field = $this->apply_field_translation($field);
        if (isset($field['enabled']) && $field['enabled'] !== '1') {
            return '';
        }
        $value = isset($data[$key]) ? $data[$key] : '';
        $type = $type ? $type : (isset($field['type']) ? $field['type'] : 'text');
        $required = $field['required'] === '1';
        $placeholder = isset($field['placeholder']) ? $field['placeholder'] : '';
        $validation_type = in_array($type, array('email', 'url', 'tel', 'date'), true) ? $type : ($type === 'dropdown' ? 'select' : 'text');
        ob_start();
        ?>
        <div class="<?php echo esc_attr('tcarm-front-field tcarm-field tcarm-form-field' . ($required ? ' tcarm-form-field-required' : '') . ' tcarm-front-field--' . $type . ' tcarm-field-' . $key); ?>">
            <label class="tcarm-front-label tcarm-form-label"><?php echo esc_html($field['label']); ?><?php if ($required): ?> <span class="tcarm-required tcarm-front-required tcarm-required-mark">*</span><?php endif; ?></label>
            <?php if ($type === 'textarea'): ?>
                <textarea class="tcarm-front-textarea tcarm-form-control" name="<?php echo esc_attr($key); ?>" rows="5" placeholder="<?php echo esc_attr($placeholder); ?>" data-tcarm-validate="text"<?php if ($required): ?> required<?php endif; ?>><?php echo esc_textarea($value); ?></textarea>
            <?php elseif ($type === 'checkbox_group'): ?>
                <?php
                static $checkbox_group_instance = 0;
                $checkbox_group_instance++;
                $checkbox_group_values = array();
                if (is_array($value)) {
                    foreach ($value as $selected_value) {
                        if (is_string($selected_value)) {
                            $checkbox_group_values[] = $selected_value;
                        }
                    }
                }
                ?>
                <span class="tcarm-checkbox-group-field tcarm-choice-group">
                    <?php foreach ($this->dropdown_choices($field) as $choice_index => $choice): $choice_id = 'tcarm-checkbox-group-' . sanitize_html_class($key) . '-' . $checkbox_group_instance . '-' . $choice_index; ?>
                        <label class="tcarm-checkbox-group-choice" for="<?php echo esc_attr($choice_id); ?>"><input id="<?php echo esc_attr($choice_id); ?>" class="tcarm-front-checkbox tcarm-choice-item" type="checkbox" name="<?php echo esc_attr($key); ?>[]" value="<?php echo esc_attr($choice['value']); ?>" data-tcarm-validate="checkbox_group"<?php if ($required): ?> data-tcarm-required="1" aria-required="true"<?php endif; ?> <?php checked(in_array((string) $choice['value'], $checkbox_group_values, true)); ?>> <?php echo esc_html($choice['label']); ?></label>
                    <?php endforeach; ?>
                </span>
            <?php elseif ($type === 'radio'): ?>
                <?php static $radio_group_instance = 0; $radio_group_instance++; $radio_value = is_scalar($value) ? (string) $value : ''; ?>
                <span class="tcarm-radio-field tcarm-choice-group">
                    <?php foreach ($this->dropdown_choices($field) as $choice_index => $choice): $choice_id = 'tcarm-radio-' . sanitize_html_class($key) . '-' . $radio_group_instance . '-' . $choice_index; ?>
                        <label class="tcarm-radio-choice" for="<?php echo esc_attr($choice_id); ?>"><input id="<?php echo esc_attr($choice_id); ?>" class="tcarm-front-radio tcarm-choice-item" type="radio" name="<?php echo esc_attr($key); ?>" value="<?php echo esc_attr($choice['value']); ?>" data-tcarm-validate="radio" <?php checked($radio_value, (string) $choice['value']); ?><?php if ($required && $choice_index === 0): ?> required<?php endif; ?>> <?php echo esc_html($choice['label']); ?></label>
                    <?php endforeach; ?>
                </span>
            <?php elseif ($type === 'dropdown'): ?>
                <select class="tcarm-front-select tcarm-form-control tcarm-choice-group" name="<?php echo esc_attr($key); ?>" data-tcarm-validate="select"<?php if ($required): ?> required<?php endif; ?>>
                    <option value=""><?php echo esc_html($this->t('common.select_placeholder', 'Select')); ?></option>
                    <?php foreach ($this->dropdown_choices($field) as $choice): ?>
                        <option value="<?php echo esc_attr($choice['value']); ?>" <?php selected((string) $value, (string) $choice['value']); ?>><?php echo esc_html($choice['label']); ?></option>
                    <?php endforeach; ?>
                </select>
            <?php elseif ($type === 'file'): ?>
                <?php $upload_settings = $this->upload_settings(); $accept = '.' . implode(',.', $upload_settings['extensions']); ?>
                <?php if (!empty($value)): ?><input type="hidden" name="<?php echo esc_attr($key); ?>" value="<?php echo esc_attr($this->client_attachment_value($value)); ?>"><?php echo wp_kses($this->render_file_value_html($value), $this->attachment_html_allowed_tags()); ?><?php endif; ?>
                <input class="tcarm-front-input tcarm-front-input--file tcarm-form-control" type="file" name="<?php echo esc_attr($key); ?>[]" accept="<?php echo esc_attr($accept); ?>" multiple data-tcarm-validate="file"<?php if ($required && empty($value)): ?> required<?php endif; ?>>
                <p class="tcarm-file-help tcarm-field-help"><?php echo esc_html($this->t('form.upload_help_prefix', 'Allowed uploads')); ?>：<?php echo esc_html(implode(', ', $upload_settings['extensions'])); ?> ／ <?php echo esc_html($this->t('form.upload_help_max', 'Maximum')); ?> <?php echo esc_html(size_format($upload_settings['max_size'])); ?> ／ <?php echo esc_html($upload_settings['max_uploads']); ?> <?php echo esc_html($this->t('form.upload_help_until', 'files')); ?></p>
            <?php elseif ($type === 'date'): ?>
                <input class="tcarm-front-input tcarm-form-control" type="date" name="<?php echo esc_attr($key); ?>" value="<?php echo esc_attr($value); ?>" placeholder="<?php echo esc_attr($placeholder); ?>" data-tcarm-validate="date"<?php if ($required): ?> required<?php endif; ?>>
            <?php else: ?>
                <input class="tcarm-front-input tcarm-form-control" type="<?php echo esc_attr(in_array($type, array('email', 'url', 'tel'), true) ? ($type === 'tel' ? 'tel' : $type) : 'text'); ?>" name="<?php echo esc_attr($key); ?>" value="<?php echo esc_attr($value); ?>" placeholder="<?php echo esc_attr($placeholder); ?>" data-tcarm-validate="<?php echo esc_attr($validation_type); ?>"<?php if ($required): ?> required<?php endif; ?>>
            <?php endif; ?>
            <?php if (!empty($field['description'])): ?><p class="tcarm-field-help"><?php echo nl2br(esc_html($field['description'])); ?></p><?php endif; ?>
        </div>
        <?php
        return ob_get_clean();
    }

    private function render_confirm($data) {
        $submission_field = $this->submission_confirm_fields($data);
        if ($submission_field === '') {
            return $this->render_frontend_form($data, array(__('This submission receipt is invalid, expired, or unavailable in this browser. No new application has been created by this retry.', 'shinseiflow-application-review')));
        }
        $fields = self::get_fields();
        $settings = self::get_settings();
        ob_start();
        ?>
        <div class="tcarm-front tcarm-frontend tcarm-front--confirm tcarm-front-application-confirm tcarm-application-confirm-page"><form class="tcarm-form tcarm-confirm-form" method="post">
            <?php echo wp_kses($submission_field, $this->frontend_shortcode_allowed_tags()); ?>
            <?php echo wp_kses($this->attachment_flow_field(), $this->frontend_shortcode_allowed_tags()); ?>
            <div class="tcarm-front-header tcarm-front-heading">
                <h1 class="tcarm-front-title"><?php echo esc_html($this->t('common.application_view', 'View Application Content')); ?></h1>
                <p class="tcarm-front-description"><?php echo esc_html($this->t('confirm.description', 'Please review your information and submit it if everything is correct.')); ?></p>
            </div>
            <?php echo wp_kses($this->render_frontend_steps('confirm'), $this->frontend_shortcode_allowed_tags()); ?>
            <?php echo wp_kses($this->render_application_confirm_cards((object) $data), $this->frontend_shortcode_allowed_tags()); ?>
            <?php foreach ($fields as $key => $field): $hidden_value = isset($data[$key]) ? $data[$key] : ''; if (isset($field['type']) && $field['type'] === 'file') { $hidden_value = $this->client_attachment_value($hidden_value); } ?>
                <?php if (isset($field['type']) && $field['type'] === 'checkbox_group'): ?>
                    <?php if (is_array($hidden_value)): foreach ($hidden_value as $selected_value): ?>
                        <input type="hidden" name="<?php echo esc_attr($key); ?>[]" value="<?php echo esc_attr($selected_value); ?>">
                    <?php endforeach; endif; ?>
                <?php else: ?>
                    <input type="hidden" name="<?php echo esc_attr($key); ?>" value="<?php echo esc_attr($hidden_value); ?>">
                <?php endif; ?>
            <?php endforeach; ?>
            <?php foreach (self::get_consent_items() as $consent_key => $consent): $show_checkbox = isset($consent['show_checkbox']) ? $consent['show_checkbox'] === '1' : true; if ($consent['enabled'] !== '1' || !$show_checkbox) { continue; } ?>
                <input type="hidden" name="tcarm_consents[<?php echo esc_attr($consent_key); ?>]" value="1">
            <?php endforeach; ?>
            <?php wp_nonce_field('tcarm_frontend_form', 'tcarm_nonce'); ?>
            <input type="hidden" name="tcarm_form_loaded_at" value="<?php echo esc_attr(time() - 10); ?>">
            <?php if ($this->turnstile_enabled_for('form')): ?><input type="hidden" name="tcarm_turnstile_verified" value="<?php echo esc_attr(wp_create_nonce('tcarm_turnstile_verified_' . $this->application_data_hash($data))); ?>"><?php endif; ?>
            <input type="hidden" name="tcarm_lang" value="<?php echo esc_attr($this->current_language()); ?>">
            <input type="hidden" name="tcarm_final_submit" value="1">
            <div class="tcarm-actions tcarm-front-actions tcarm-form-actions"><button type="submit" name="tcarm_back_to_form" value="1" class="tcarm-button-secondary tcarm-front-button tcarm-front-button--secondary" formnovalidate><?php echo esc_html($this->t('common.edit_content', 'Edit')); ?></button> <button type="submit" class="tcarm-button tcarm-front-button tcarm-front-button--primary"><?php echo esc_html($this->t('common.submit', 'Submit')); ?></button></div>
        </form></div>
        <?php
        return ob_get_clean();
    }

    public function shortcode_application_status($atts = array()) {
        $this->set_current_language_from_shortcode($atts);
        return $this->render_lookup_interface('status');
    }

    public function shortcode_application_view($atts = array()) {
        $this->set_current_language_from_shortcode($atts);
        return $this->render_lookup_interface('view');
    }

    public function shortcode_application_edit($atts = array()) {
        $this->set_current_language_from_shortcode($atts);
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public edit completion state is read-only and resolved through the applicant lookup token flow.
        if (isset($_GET['tcarm_edit_updated']) && sanitize_text_field(wp_unslash($_GET['tcarm_edit_updated'])) === '1') {
            $item = $this->resolve_frontend_application_from_request();
            $code = $item ? $item->application_code : '';
            $token = $item ? $this->current_lookup_token_for_item($item) : '';
            if (!$item) {
                $buttons = '<a class="tcarm-button-secondary tcarm-front-button tcarm-front-button--secondary" href="' . esc_url($this->get_frontend_page_url('status')) . '">' . esc_html($this->t('common.recheck_status', 'Check application status again')) . '</a>';
                return '<div class="tcarm-front tcarm-frontend tcarm-front--edit tcarm-front--result">' . wp_kses($this->token_expired_notice(), $this->frontend_shortcode_allowed_tags()) . '<div class="tcarm-actions tcarm-front-actions tcarm-result-actions tcarm-complete-actions">' . wp_kses($buttons, $this->frontend_shortcode_allowed_tags()) . '</div></div>';
            }
            $buttons = '<a class="tcarm-button-secondary tcarm-front-button tcarm-front-button--secondary" href="' . esc_url($this->build_frontend_url('status', $code, $token)) . '">' . esc_html($this->t('common.back_to_status', 'Back to application status')) . '</a>';
            if ($this->get_frontend_page_url('view', false)) {
                $buttons = '<a class="tcarm-button tcarm-front-button tcarm-front-button--primary" href="' . esc_url($this->build_frontend_url('view', $code, $token)) . '">' . esc_html($this->t('common.view_submitted_content', 'View submitted content')) . '</a>' . $buttons;
            }
            return '<div class="tcarm-front tcarm-frontend tcarm-front--edit tcarm-front--result tcarm-complete-message tcarm-edit-complete-message"><div class="tcarm-form tcarm-front-form tcarm-complete-form tcarm-edit-complete-form">' . wp_kses($this->render_frontend_steps('complete'), $this->frontend_shortcode_allowed_tags()) . '<section class="tcarm-front-section tcarm-form-section tcarm-complete-section tcarm-edit-complete-section"><h2 class="tcarm-front-section-title tcarm-form-section-title">' . esc_html($this->t('complete.resubmitted_title', 'Resubmission received')) . '</h2><p class="tcarm-application-number-box"><span class="tcarm-application-number-label">' . esc_html($this->t('common.application_number', 'Application Number')) . '：</span><strong class="tcarm-application-number">' . esc_html($code) . '</strong></p><p>' . esc_html($this->t('complete.resubmitted_description', 'The content has been updated and returned to pending review.')) . '</p><div class="tcarm-actions tcarm-front-actions tcarm-result-actions tcarm-complete-actions">' . wp_kses($buttons, $this->frontend_shortcode_allowed_tags()) . '</div></section></div></div>';
        }
        $item = $this->resolve_frontend_application_from_request();
        if (isset($_POST['tcarm_status_lookup']) || isset($_GET['tcarm_verify']) || isset($_POST['tcarm_auth_confirm'])) {
            return $this->render_lookup_interface('edit');
        }
        if (!$item) {
            return $this->render_lookup_interface('edit');
        }
        return $this->render_edit_form($item);
    }

    private function render_edit_form($item) {
        $this->attachment_context((int) $item->id);
        $token = $this->current_lookup_token_for_item($item);
        if ($item->status !== 'rejected') {
            return '<div class="tcarm-front tcarm-frontend tcarm-front--edit"><div class="tcarm-message tcarm-front-notice tcarm-front-notice--error tcarm-error tcarm-alert tcarm-alert-error">' . esc_html($this->t('edit.cannot_edit', 'This application cannot be edited at this time.')) . '</div>' . wp_kses($this->render_application_summary($item, true), $this->frontend_shortcode_allowed_tags()) . '</div>';
        }
        $errors = get_transient('tcarm_edit_errors_' . $item->application_code);
        delete_transient('tcarm_edit_errors_' . $item->application_code);
        $data = array_merge((array) $item, $this->get_application_extra_data($item));
        if ($this->submission_metadata($item, false)) { $data['form_data_json'] = wp_json_encode($this->get_application_extra_data($item)); }
        $fields = self::get_fields();
        $settings = self::get_settings();
        ob_start();
        ?>
        <div class="tcarm-front tcarm-frontend tcarm-front--edit tcarm-front-application-edit tcarm-application-edit-page tcarm-application-edit"><form class="tcarm-form tcarm-edit-form" method="post" enctype="multipart/form-data">
            <div class="tcarm-front-header tcarm-front-heading">
                <h1 class="tcarm-front-title"><?php echo esc_html($this->t('common.application_edit', 'Edit Application Content')); ?></h1>
                <p class="tcarm-front-description"><?php echo esc_html($this->t('edit.description', 'You can edit and resubmit a rejected application. After submission, the status returns to pending review.')); ?></p>
            </div>
            <?php echo wp_kses($this->render_frontend_steps('input'), $this->frontend_shortcode_allowed_tags()); ?>
            <?php if (!empty($item->reject_reason)): ?><div class="tcarm-reject-reason-card tcarm-status-box__reason tcarm-edit-reason-card"><strong><?php echo esc_html($this->t('common.rejection_reason', 'Rejection Reason')); ?>：</strong><div><?php echo nl2br(esc_html($item->reject_reason)); ?></div></div><?php endif; ?>
            <?php if (!empty($item->request_note)): ?><div class="tcarm-message tcarm-front-notice tcarm-front-notice--warning tcarm-warning tcarm-alert tcarm-alert-warning"><strong><?php echo esc_html($this->t('edit.confirmation_note', 'Confirmation Notes')); ?>：</strong><br><?php echo nl2br(esc_html($item->request_note)); ?></div><?php endif; ?>
            <?php if ($errors): ?>
                <div class="tcarm-message tcarm-front-notice tcarm-front-notice--error tcarm-error tcarm-alert tcarm-alert-error"><ul><?php foreach ((array) $errors as $error): ?><li><?php echo esc_html($error); ?></li><?php endforeach; ?></ul></div>
            <?php endif; ?>
            <?php echo wp_kses($this->render_form_sections($fields, $data), $this->frontend_shortcode_allowed_tags()); ?>
            <?php echo wp_kses($this->render_consent_items(), $this->frontend_shortcode_allowed_tags()); ?>
            <?php if ($settings['honeypot_enabled'] === '1'): ?><div class="tcarm-hp" aria-hidden="true"><label>Website <input type="text" name="tcarm_website" value="" tabindex="-1" autocomplete="off"></label></div><?php endif; ?>
            <?php echo wp_kses($this->render_turnstile_widget('edit'), $this->frontend_shortcode_allowed_tags()); ?>
            <?php wp_nonce_field('tcarm_frontend_edit_' . $item->application_code, 'tcarm_nonce'); ?>
            <?php echo wp_kses($this->attachment_flow_field(), $this->frontend_shortcode_allowed_tags()); ?>
            <input type="hidden" name="tcarm_form_loaded_at" value="<?php echo esc_attr(time()); ?>">
            <input type="hidden" name="tcarm_edit_final_submit" value="1">
            <input type="hidden" name="tcarm_lang" value="<?php echo esc_attr($this->current_language()); ?>">
            <input type="hidden" name="application_code" value="<?php echo esc_attr($item->application_code); ?>">
            <input type="hidden" name="tcarm_token" value="<?php echo esc_attr($token); ?>">
            <div class="tcarm-actions tcarm-front-actions tcarm-form-actions"><button type="submit" class="tcarm-button tcarm-front-button tcarm-front-button--primary tcarm-submit-button"><?php echo esc_html($this->t('common.resubmit', 'Resubmit edited content')); ?></button><a class="tcarm-button-secondary tcarm-front-button tcarm-front-button--secondary" href="<?php echo esc_url($this->build_frontend_url('status', $item->application_code, $token)); ?>"><?php echo esc_html($this->t('common.back_to_status', 'Back to application status')); ?></a></div>
        </form></div>
        <?php
        return ob_get_clean();
    }

    public function handle_frontend_lookup_redirect() {
        $method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper(sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD']))) : '';
        if (!is_admin() && $method === 'POST' && isset($_POST['tcarm_status_lookup'])) {
            $this->process_applicant_lookup();
        }
    }

    private function render_frontend_redirect($url) {
        $url = esc_url_raw($url);
        $escaped_url = esc_url($url);
        wp_enqueue_script('tcarm-frontend-redirect', self::plugin_url() . 'assets/js/frontend-redirect.js', array(), self::VERSION, true);
        wp_localize_script(
            'tcarm-frontend-redirect',
            'tcarmFrontendRedirect',
            array(
                'url' => $url,
            )
        );
        return '<div class="tcarm-front tcarm-frontend tcarm-front--redirect"><div class="tcarm-message tcarm-front-notice tcarm-front-notice--info tcarm-info tcarm-alert tcarm-alert-info"><p>' . esc_html($this->t('redirect.description', 'Redirecting. If you are not redirected automatically, press the button below.')) . '</p><div class="tcarm-actions tcarm-front-actions"><a class="tcarm-front-button tcarm-front-button--primary" href="' . $escaped_url . '">' . esc_html($this->t('common.move', 'Go')) . '</a></div></div><noscript><p><a href="' . $escaped_url . '">' . esc_html($this->t('common.move', 'Go')) . '</a></p></noscript></div>';
    }

    private function render_lookup_interface($mode = 'status') {
        $this->applicant_access_headers();
        if (isset($_GET['tcarm_verify']) || isset($_POST['tcarm_auth_confirm'])) {
            return $this->render_applicant_access_screen($mode);
        }
        if (isset($_POST['tcarm_status_lookup'])) {
            $this->process_applicant_lookup();
            if ($this->applicant_lookup_pending) {
                return $this->render_applicant_access_screen($mode);
            }
        }
        $message = $this->applicant_lookup_error !== '' ? '<div class="tcarm-message tcarm-front-notice tcarm-front-notice--error">' . esc_html($this->applicant_lookup_error) . '</div>' : '';
        $item = isset($_GET['tcarm_lookup_new']) || isset($_POST['tcarm_status_lookup']) ? null : $this->resolve_frontend_application_from_request();
        if (!$item && (isset($_GET['tcarm_token']) || isset($_GET['token']))) {
            $message = $this->token_expired_notice();
        }
        ob_start();
        ?>
        <div class="<?php echo esc_attr('tcarm-front tcarm-frontend tcarm-front--' . $mode . ' ' . ($mode === 'edit' ? 'tcarm-front-application-edit tcarm-application-edit-page' : 'tcarm-front-application-status tcarm-application-status') . ' tcarm-status-lookup'); ?>">
        <?php echo wp_kses_post($message); ?>
        <?php if ($item): ?>
            <?php echo wp_kses($this->render_application_summary($item, $mode === 'view'), $this->frontend_shortcode_allowed_tags()); ?>
            <?php if ($mode === 'status') { echo wp_kses($this->render_frontend_download_files($item), $this->frontend_shortcode_allowed_tags()); } ?>
            <?php echo wp_kses($this->render_frontend_action_buttons($item, $mode), $this->frontend_shortcode_allowed_tags()); ?>
        <?php else: ?>
            <form class="tcarm-form tcarm-front-form tcarm-front-card tcarm-status-search-form" method="post">
                <div class="tcarm-front-header tcarm-front-heading">
                    <h1 class="tcarm-front-title"><?php echo esc_html($this->t('common.application_status_check', 'Check Application Status')); ?></h1>
                    <p class="tcarm-front-description"><?php echo esc_html($this->access_text('lookup_description')); ?></p>
                </div>
                <?php wp_nonce_field('tcarm_status_lookup', 'tcarm_status_nonce'); ?>
                <input type="hidden" name="tcarm_access_csrf" value="<?php echo esc_attr($this->applicant_csrf('lookup')); ?>">
                <input type="hidden" name="tcarm_status_lookup" value="1">
                <input type="hidden" name="tcarm_lookup_mode" value="<?php echo esc_attr($mode); ?>">
                <input type="hidden" name="tcarm_lang" value="<?php echo esc_attr($this->current_language()); ?>">
                <input type="hidden" name="tcarm_form_loaded_at" value="<?php echo esc_attr(time()); ?>">
                <?php if (self::get_settings()['honeypot_enabled'] === '1'): ?><div class="tcarm-hp" aria-hidden="true"><label>Website <input type="text" name="tcarm_website" value="" tabindex="-1" autocomplete="off"></label></div><?php endif; ?>
                <div class="tcarm-status-search-fields">
                    <div class="tcarm-front-field tcarm-form-field tcarm-front-field--text"><label class="tcarm-front-label tcarm-form-label"><?php echo esc_html($this->t('common.application_number', 'Application Number')); ?></label><input class="tcarm-front-input tcarm-form-control" type="text" name="application_code" required></div>
                    <div class="tcarm-front-field tcarm-form-field tcarm-front-field--email"><label class="tcarm-front-label tcarm-form-label"><?php echo esc_html($this->t('common.contact_email', 'Contact Email Address')); ?></label><input class="tcarm-front-input tcarm-form-control" type="email" name="contact_email" required></div>
                </div>
                <?php echo wp_kses($this->render_turnstile_widget('status'), $this->frontend_shortcode_allowed_tags()); ?>
                <div class="tcarm-actions tcarm-front-actions tcarm-form-actions"><button type="submit" class="tcarm-button tcarm-front-button tcarm-front-button--primary tcarm-submit-button"><?php echo esc_html($this->t('status.check_result', 'Check result')); ?></button></div>
            </form>
        <?php endif; ?>
        </div>
        <?php
        return ob_get_clean();
    }

    private function render_frontend_download_files($item) {
        if (!$item || $item->status !== 'approved') {
            return '';
        }
        $files = self::get_download_files(true);
        if (empty($files)) {
            return '';
        }
        ob_start();
        ?>
        <div class="tcarm-front-section tcarm-download-files">
            <h2 class="tcarm-front-section-title tcarm-download-files-title"><?php echo esc_html($this->t('download.title', 'Download Files')); ?></h2>
            <p class="tcarm-download-files-description"><?php echo esc_html($this->t('download.description', 'Approved applicants can download available files.')); ?></p>
            <div class="tcarm-download-file-list">
                <?php foreach ($files as $file_key => $file): ?>
                    <div class="tcarm-download-file-item">
                        <h3 class="tcarm-download-file-title"><?php echo esc_html($file['label']); ?></h3>
                        <?php if (!empty($file['description'])): ?>
                            <p class="tcarm-download-file-description"><?php echo nl2br(esc_html($file['description'])); ?></p>
                        <?php endif; ?>
                        <a class="tcarm-button tcarm-front-button tcarm-front-button--primary tcarm-download-button" href="<?php echo esc_url($this->build_download_url($item, $file_key)); ?>"><?php echo esc_html($this->t('common.download', 'Download')); ?></a>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
        <?php
        return ob_get_clean();
    }

    private function build_download_url($item, $file_key) {
        $expires = $this->create_download_expires_timestamp();
        return add_query_arg(array(
            'tcarm_download' => '1',
            'app' => absint($item->id),
            'file' => sanitize_key($file_key),
            'expires' => $expires,
            'token' => $this->create_download_token($item, $file_key, $expires),
        ), home_url('/'));
    }

    private function get_download_link_expire_minutes() {
        $settings = self::get_settings();
        $minutes = isset($settings['download_link_expire_minutes']) ? absint($settings['download_link_expire_minutes']) : 30;
        $allowed = array(0, 10, 30, 60, 1440);
        return in_array($minutes, $allowed, true) ? $minutes : 30;
    }

    private function create_download_expires_timestamp() {
        $minutes = $this->get_download_link_expire_minutes();
        if ($minutes === 0) {
            return 0;
        }
        return time() + ($minutes * MINUTE_IN_SECONDS);
    }

    private function create_download_token($item, $file_key, $expires) {
        $file_key = sanitize_key($file_key);
        $expires = absint($expires);
        return hash_hmac('sha256', (int) $item->id . '|' . $item->application_code . '|' . strtolower($item->contact_email) . '|' . $file_key . '|' . $expires, wp_salt('auth'));
    }

    private function verify_download_token($item, $file_key, $expires, $token) {
        $expected = $this->create_download_token($item, $file_key, $expires);
        return is_string($token) && $token !== '' && hash_equals($expected, $token);
    }

    private function path_is_inside_uploads_dir($path) {
        $uploads = wp_upload_dir();
        if (empty($uploads['basedir'])) {
            return false;
        }
        $real_path = realpath($path);
        $real_base = realpath($uploads['basedir']);
        if (!$real_path || !$real_base) {
            return false;
        }
        $real_path = str_replace('\\', '/', $real_path);
        $real_base = rtrim(str_replace('\\', '/', $real_base), '/');
        return $real_path === $real_base || strpos($real_path, $real_base . '/') === 0;
    }

    public function handle_file_download() {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Secure download links use signed tokens, expiry, approval status, and file path validation instead of WordPress nonces.
        $download_requested = isset($_GET['tcarm_download']) ? sanitize_key(wp_unslash($_GET['tcarm_download'])) : '';
        if ($download_requested === '') {
            return;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Secure download endpoint validates signed token, expiry, approval status, and file path.
        $application_id = isset($_GET['app']) ? absint(wp_unslash($_GET['app'])) : 0;
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Secure download endpoint validates signed token, expiry, approval status, and file path.
        $file_key = isset($_GET['file']) ? sanitize_key(wp_unslash($_GET['file'])) : '';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Secure download endpoint validates signed token, expiry, approval status, and file path.
        $expires = isset($_GET['expires']) ? absint(wp_unslash($_GET['expires'])) : 0;
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Secure download endpoint validates signed token, expiry, approval status, and file path.
        $token = isset($_GET['token']) ? sanitize_text_field(wp_unslash($_GET['token'])) : '';
        $this->applicant_access_headers();
        $item = $application_id ? $this->applicant_fresh_application($application_id) : null;
        if (!$this->applicant_has_access($item)) {
            $this->applicant_browser_secret(true);
            $browser = $this->applicant_browser_secret();
            if ($browser !== '' && $item && $item->status === 'approved' && $this->verify_download_token($item, $file_key, $expires, $token) && $this->applicant_rate_limit('download_return_site', 'site', 100, 10 * MINUTE_IN_SECONDS) && $this->applicant_rate_limit('download_return', $this->get_request_ip(), 20, 10 * MINUTE_IN_SECONDS)) {
                $pending = $this->applicant_store_record('return', array(
                    'application_id' => $application_id,
                    'browser_hash' => hash('sha256', $browser),
                    'download' => array('file' => $file_key, 'expires' => $expires),
                ), 15 * MINUTE_IN_SECONDS);
                if ($pending !== '') {
                    $this->applicant_cookie('tcarm_applicant_return', $pending, time() + 15 * MINUTE_IN_SECONDS);
                }
            }
            wp_safe_redirect(add_query_arg('tcarm_lookup_new', '1', $this->applicant_page_url('status')), 303);
            exit;
        }
        if (!$item || $item->status !== 'approved' || $file_key === '' || !$this->verify_download_token($item, $file_key, $expires, $token)) {
            status_header(403);
            wp_die(esc_html__('This file cannot be downloaded.', 'shinseiflow-application-review'));
        }
        if ($expires > 0 && time() > $expires) {
            status_header(403);
            wp_die(esc_html__('The download link has expired. Please check again from the application status page.', 'shinseiflow-application-review'));
        }
        $file = $this->get_download_file($file_key);
        if (!$file || empty($file['enabled']) || $file['enabled'] !== '1') {
            status_header(404);
            wp_die(esc_html__('File not found.', 'shinseiflow-application-review'));
        }
        $attachment_id = !empty($file['attachment_id']) ? absint($file['attachment_id']) : 0;
        $path = $attachment_id ? get_attached_file($attachment_id) : '';
        if (!$path || !file_exists($path) || !is_readable($path)) {
            $url = !empty($file['file_url']) ? esc_url_raw($file['file_url']) : '';
            $upload_dir = wp_upload_dir();
            if ($url && !empty($upload_dir['baseurl']) && strpos($url, $upload_dir['baseurl']) === 0) {
                $relative = ltrim(substr($url, strlen($upload_dir['baseurl'])), '/');
                $candidate = trailingslashit($upload_dir['basedir']) . $relative;
                if (file_exists($candidate) && is_readable($candidate) && $this->path_is_inside_uploads_dir($candidate)) {
                    $path = $candidate;
                }
            }
        }
        if (!$path || !file_exists($path) || !is_readable($path) || !$this->path_is_inside_uploads_dir($path)) {
            status_header(404);
            wp_die(esc_html__('File not found.', 'shinseiflow-application-review'));
        }
        $filesize = filesize($path);
        if ($filesize === false) {
            status_header(404);
            wp_die(esc_html__('File not found.', 'shinseiflow-application-review'));
        }
        $this->append_application_history_entry($item->id, 'file_downloaded', 'File download: ' . sanitize_text_field($file['label']), 'Applicant');
        $filename = sanitize_file_name(wp_basename($path));
        if ($filename === '') {
            $filename = 'download';
        }
        $mime = wp_check_filetype($filename);
        nocache_headers();
        header('Content-Description: File Transfer');
        header('Content-Type: ' . (!empty($mime['type']) ? $mime['type'] : 'application/octet-stream'));
        header('Content-Disposition: attachment; filename="' . rawurlencode($filename) . '"');
        header('Content-Length: ' . (int) $filesize);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- Secure download endpoint streams a validated local file after token, status, path, existence, and readability checks.
        readfile($path);
        exit;
    }

    private function render_frontend_action_buttons($item, $context = 'status') {
        $token = $this->current_lookup_token_for_item($item);
        $buttons = array();
        if ($context !== 'view' && $item->status !== 'rejected' && $this->get_frontend_page_url('view', false)) {
            $buttons[] = '<a class="tcarm-button tcarm-front-button tcarm-front-button--primary" href="' . esc_url($this->build_frontend_url('view', $item->application_code, $token)) . '">' . esc_html($this->t('common.view_submitted_content', 'View submitted content')) . '</a>';
        }
        if ($item->status === 'rejected' && $context !== 'edit' && $this->get_frontend_page_url('edit', false)) {
            $buttons[] = '<a class="tcarm-button tcarm-front-button tcarm-front-button--primary tcarm-front-button--resubmit" href="' . esc_url($this->build_frontend_url('edit', $item->application_code, $token)) . '">' . esc_html($this->t('common.edit_and_resubmit', 'Edit and resubmit')) . '</a>';
        }
        if ($context !== 'status') {
            $buttons[] = '<a class="tcarm-button-secondary tcarm-front-button tcarm-front-button--secondary" href="' . esc_url($this->build_frontend_url('status', $item->application_code, $token)) . '">' . esc_html($this->t('common.back_to_status', 'Back to application status')) . '</a>';
        }
        if ($context === 'status') {
            $buttons[] = '<a class="tcarm-button-secondary tcarm-front-button tcarm-front-button--secondary" href="' . esc_url(add_query_arg('tcarm_lookup_new', '1', $this->applicant_page_url('status'))) . '">' . esc_html($this->t('common.check_other_status', 'Check another application status')) . '</a>';
        }
        return '<div class="tcarm-actions tcarm-front-actions tcarm-status-actions">' . wp_kses(implode('', $buttons), $this->frontend_shortcode_allowed_tags()) . '</div>';
    }

    private function frontend_status_badge_class($status) {
        $status = sanitize_key((string) $status);
        if ($status === 'approved' || $status === 'published') {
            return 'tcarm-status-badge-approved tcarm-front-status-approved';
        }
        if ($status === 'rejected') {
            return 'tcarm-status-badge-rejected tcarm-front-status-rejected';
        }
        if ($status === 'needs_more') {
            return 'tcarm-status-badge-need-confirmation tcarm-front-status-needs-confirmation';
        }
        return 'tcarm-status-badge-pending tcarm-front-status-pending';
    }

    private function render_application_summary($item, $show_full = true) {
        $this->attachment_context((int) $item->id);
        $token = $this->create_access_token($item);
        ob_start();
        ?>
        <div class="tcarm-front-section tcarm-front-section--application-summary tcarm-application-card tcarm-status-result">
            <h2 class="tcarm-front-section-title tcarm-form-section-title tcarm-status-result-title"><?php echo esc_html($this->t('common.application_status', 'Application Status')); ?></h2>
            <div class="<?php echo esc_attr('tcarm-front-status-box tcarm-status-box' . (($item->status === 'rejected' && !empty($item->reject_reason)) ? ' tcarm-status-box--rejected-with-reason' : '')); ?>">
                <div class="tcarm-status-box__row"><span><?php echo esc_html($this->t('common.current_status', 'Current Status')); ?></span><strong class="tcarm-status-badge tcarm-front-status-badge <?php echo esc_attr($this->frontend_status_badge_class($item->status)); ?>"><?php echo esc_html($this->frontend_status_label($item->status)); ?></strong></div>
                <?php if (!empty($item->reject_reason) && $item->status === 'rejected'): ?>
                    <div class="tcarm-reject-reason-card tcarm-status-box__reason"><strong><?php echo esc_html($this->t('common.rejection_reason', 'Rejection Reason')); ?>：</strong><div><?php echo nl2br(esc_html($item->reject_reason)); ?></div></div>
                <?php endif; ?>
            </div>
            <p class="tcarm-application-number-box"><span class="tcarm-application-number-label"><?php echo esc_html($this->t('common.application_number', 'Application Number')); ?>：</span><strong class="tcarm-application-number"><?php echo esc_html($item->application_code); ?></strong></p>
            <?php if (!empty($item->request_note) && $item->status === 'needs_more'): ?>
                <div class="tcarm-message tcarm-front-notice tcarm-front-notice--warning tcarm-warning tcarm-alert tcarm-alert-warning"><strong><?php echo esc_html($this->t('edit.confirmation_note', 'Confirmation Notes')); ?>：</strong><br><?php echo nl2br(esc_html($item->request_note)); ?></div>
            <?php endif; ?>
            <?php if ($show_full): ?>
                <h3 class="tcarm-front-subtitle"><?php echo esc_html($this->t('common.submitted_content', 'Submitted Content')); ?></h3>
                <?php echo wp_kses($this->render_application_meta_table($item), $this->frontend_shortcode_allowed_tags()); ?>
                <?php echo wp_kses($this->render_application_confirm_cards($item), $this->frontend_shortcode_allowed_tags()); ?>
            <?php endif; ?>
        </div>
        <?php
        return ob_get_clean();
    }

    private function render_application_meta_table($item) {
        if (!isset($item->application_code)) {
            return '';
        }
        ob_start();
        ?>
        <table class="tcarm-front-table tcarm-confirm-table tcarm-application-table tcarm-status-detail-list tcarm-application-meta-table"><tbody>
            <tr class="tcarm-status-detail-item"><th><?php echo esc_html($this->t('common.application_number', 'Application Number')); ?></th><td><?php echo esc_html($item->application_code); ?></td></tr>
            <tr class="tcarm-status-detail-item"><th><?php echo esc_html($this->t('common.sent_at', 'Submitted At')); ?></th><td><?php echo esc_html(isset($item->created_at) ? $item->created_at : ''); ?></td></tr>
            <?php if (!empty($item->updated_at)): ?><tr class="tcarm-status-detail-item"><th><?php echo esc_html($this->t('common.updated_at', 'Updated At')); ?></th><td><?php echo esc_html($item->updated_at); ?></td></tr><?php endif; ?>
            <?php if (!empty($item->resubmit_count)): ?><tr class="tcarm-status-detail-item"><th><?php echo esc_html($this->t('common.resubmit_count', 'Edit Resubmission')); ?></th><td><?php echo esc_html($item->resubmit_count . $this->t('common.times', ' time(s)')); ?><?php if (!empty($item->last_resubmitted_at)): ?>（<?php echo esc_html($item->last_resubmitted_at); ?>）<?php endif; ?></td></tr><?php endif; ?>
        </tbody></table>
        <?php
        return ob_get_clean();
    }

    private function render_application_table($item, $include_meta = true) {
        $this->attachment_context(isset($item->id) ? (int) $item->id : 0);
        $fields = self::get_fields();
        ob_start();
        ?>
        <table class="tcarm-front-table tcarm-confirm-table tcarm-application-table tcarm-status-detail-list"><tbody>
            <?php if ($include_meta && isset($item->application_code)): ?>
                <tr class="tcarm-status-detail-item"><th><?php echo esc_html($this->t('common.application_number', 'Application Number')); ?></th><td><?php echo esc_html($item->application_code); ?></td></tr>
                <tr class="tcarm-status-detail-item"><th><?php echo esc_html($this->t('common.sent_at', 'Submitted At')); ?></th><td><?php echo esc_html(isset($item->created_at) ? $item->created_at : ''); ?></td></tr>
                <?php if (!empty($item->updated_at)): ?><tr class="tcarm-status-detail-item"><th><?php echo esc_html($this->t('common.updated_at', 'Updated At')); ?></th><td><?php echo esc_html($item->updated_at); ?></td></tr><?php endif; ?>
                <?php if (!empty($item->resubmit_count)): ?><tr class="tcarm-status-detail-item"><th><?php echo esc_html($this->t('common.resubmit_count', 'Edit Resubmission')); ?></th><td><?php echo esc_html($item->resubmit_count . $this->t('common.times', ' time(s)')); ?><?php if (!empty($item->last_resubmitted_at)): ?>（<?php echo esc_html($item->last_resubmitted_at); ?>）<?php endif; ?></td></tr><?php endif; ?>
            <?php endif; ?>
            <?php foreach ($fields as $key => $field): ?>
                <?php $current_value = $this->application_value($item, $key); if (isset($field['enabled']) && $field['enabled'] !== '1' && $current_value === '') { continue; } ?>
                <?php $field = $this->apply_field_translation($field); $value = $this->application_value($item, $key); ?>
                <?php
                $is_file_field = isset($field['type']) && $field['type'] === 'file';
                $value_html = $is_file_field ? $this->render_file_value_html($value) : nl2br(esc_html($this->format_field_value($value, $field)));
                ?>
                <tr class="tcarm-status-detail-item"><th><?php echo esc_html($field['label']); ?></th><td><?php echo wp_kses($value_html, $this->application_field_value_allowed_tags()); ?></td></tr>
            <?php endforeach; ?>
        </tbody></table>
        <?php
        return ob_get_clean();
    }

    private function get_current_frontend_url() {
        $scheme = is_ssl() ? 'https://' : 'http://';
        $host = isset($_SERVER['HTTP_HOST']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_HOST'])) : wp_parse_url(home_url(), PHP_URL_HOST);
        $uri = isset($_SERVER['REQUEST_URI']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_URI'])) : '/';
        return remove_query_arg(array('code', 'token', 'tcarm_submitted', 'tcarm_code', 'tcarm_token', 'tcarm_edit_updated', 'tcarm_edit_error'), $scheme . $host . $uri);
    }

    private function get_frontend_page_url($type, $fallback = true, $lang = '') {
        $settings = self::get_settings();
        $lang = $this->normalize_language_code($lang ?: $this->current_language());
        $page_map = isset($settings['frontend_pages_by_lang']) && is_array($settings['frontend_pages_by_lang']) ? $settings['frontend_pages_by_lang'] : array();
        $page_map = $this->normalize_frontend_pages_by_lang($page_map, $settings);
        foreach (array($lang, 'ja') as $candidate_lang) {
            if (!$candidate_lang || empty($page_map[$candidate_lang][$type])) {
                continue;
            }
            $url = get_permalink(absint($page_map[$candidate_lang][$type]));
            if ($url) {
                return $this->add_lang_to_url($url, $lang);
            }
        }
        $page_key = $type . '_page_id';
        if (!empty($settings[$page_key])) {
            $url = get_permalink(absint($settings[$page_key]));
            if ($url) {
                return $this->add_lang_to_url($url, $lang);
            }
        }
        if ($type === 'top') {
            if (!empty($settings['top_page_url'])) {
                return $this->add_lang_to_url(esc_url_raw($settings['top_page_url']), $lang);
            }
            return $fallback ? $this->add_lang_to_url(home_url('/'), $lang) : '';
        }
        $url_key = $type . '_page_url';
        if (!empty($settings[$url_key])) {
            return $this->add_lang_to_url(esc_url_raw($settings[$url_key]), $lang);
        }
        if (!$fallback) {
            return '';
        }
        if ($type === 'status') {
            return $this->add_lang_to_url(home_url('/'), $lang);
        }
        return $this->add_lang_to_url(home_url('/'), $lang);
    }

    private function build_frontend_url($type, $code = '', $token = '') {
        // Applicant credentials are never transported by navigation URLs.
        return $this->applicant_page_url($type);
    }

    private function create_access_token($item) {
        // Legacy HMAC credentials no longer grant access.
        return '';
    }

    private function create_lookup_token($item) {
        // Compatibility only: cannot mint access without a verified session.
        return $this->current_lookup_token_for_item($item);
    }

    private function get_lookup_token_payload($token) {
        return false;
    }

    private function verify_access_token($item, $token) {
        $expected = $this->current_lookup_token_for_item($item);
        return $expected !== '' && is_string($token) && hash_equals($expected, $token);
    }

    private function resolve_frontend_application_from_request() {
        // Old mla_ and code/token links never authenticate applicants.
        if (isset($_GET['tcarm_token']) || isset($_GET['token'])) {
            return null;
        }
        $item = $this->applicant_current_session();
        $requested = isset($_GET['tcarm_app']) ? absint($_GET['tcarm_app']) : 0;
        return $item && (!$requested || $requested === (int) $item->id) ? $item : null;
    }

    private function current_lookup_token_for_item($item) {
        if (!$this->applicant_has_access($item)) {
            return '';
        }
        // Form-only CSRF proof, not a standalone access token.
        return hash_hmac('sha256', 'edit|' . (int) $item->id, wp_unslash($_COOKIE['tcarm_applicant_session']));
    }

    private function token_expired_notice() {
        return '<div class="tcarm-message tcarm-front-notice tcarm-front-notice--warning"><p>' . esc_html($this->access_text('invalid_body')) . '</p></div>';
    }

    private function get_application_by_code($code) {
        global $wpdb;
        $cache_key = self::application_cache_key(array('application_code', $code));
        $found = false;
        $cached = wp_cache_get($cache_key, self::application_cache_group(), false, $found);
        if ($found) {
            return $cached;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin-owned custom application table code lookup with object cache.
        $item = $wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE application_code = %s", self::table_name(), $code));
        wp_cache_set($cache_key, $item, self::application_cache_group(), self::application_cache_ttl());
        return $item;
    }

}
