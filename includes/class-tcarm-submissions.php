<?php
if (!defined('ABSPATH')) { exit; }

/** Submission receipts are NOT applicant access credentials. No background repair is performed. */
trait TCARM_Submissions_Trait {
    private $submission_token = '';

    private function submission_name() {
        $owner = $this->attachment_owner();
        return $owner !== '' ? 'tcarm_submission_' . $owner : '';
    }

    private function submission_read($name, &$raw = null) {
        global $wpdb;
        $raw = TCARM_Attachment_Storage::read($name);
        $value = is_string($raw) ? json_decode($raw, true) : null;
        if ($wpdb->last_error !== '' || !is_array($value) || ($value['version'] ?? null) !== 1) { return null; }
        foreach (array('operation', 'owner', 'token_hash', 'state', 'code', 'data_hash', 'claim') as $key) {
            if (!is_string($value[$key] ?? null)) { return null; }
        }
        if (!is_int($value['expires'] ?? null) || !is_array($value['manifest'] ?? null) || !is_int($value['application_id'] ?? null)) { return null; }
        if (!in_array($value['state'], array('draft', 'ready', 'preparing', 'inserting', 'stored', 'complete'), true) || !preg_match('/\A[a-f0-9]{64}\z/D', $value['operation']) || !preg_match('/\A[a-f0-9]{64}\z/D', $value['owner']) || $value['application_id'] < 0 || !is_bool($value['validated'] ?? null)) { return null; }
        foreach (array('token_hash', 'data_hash') as $key) { if ($value[$key] !== '' && !preg_match('/\A[a-f0-9]{64}\z/D', $value[$key])) { return null; } }
        if ($value['code'] !== '' && !preg_match('/\A[A-Za-z0-9_-]{1,32}\z/D', $value['code'])) { return null; }
        foreach ($value['manifest'] as $ref => $upload) {
            if ($this->attachment_option_name($ref) === '' || !is_array($upload) || !is_string($upload['field'] ?? null) || ($upload['owner'] ?? '') !== $value['owner'] || !is_string($upload['digest'] ?? null) || !preg_match('/\A[a-f0-9]{64}\z/D', $upload['digest']) || !is_int($upload['expires'] ?? null)) { return null; }
        }
        return $value;
    }

    private function submission_save($name, &$raw, $record) {
        global $wpdb;
        $next = wp_json_encode($record);
        // MySQL reports zero affected rows for a no-op UPDATE. Do not mistake an
        // unchanged stored receipt for a failed resume; verify it uncached instead.
        if (is_string($next) && $next === $raw) {
            $current = TCARM_Attachment_Storage::read($name);
            return $wpdb->last_error === '' && $current === $raw;
        }
        if (!is_string($next) || !TCARM_Attachment_Storage::cas($name, $raw, $next)) { return false; }
        $raw = $next;
        return true;
    }

    private function submission_initialize_form() {
        global $wpdb;
        $is_get = isset($_SERVER['REQUEST_METHOD']) && is_string($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'GET';
        if ($this->attachment_flow !== '' || !$is_get || isset($_GET['tcarm_submit_retry']) || isset($_GET['tcarm_submission_result'])) { return; } // Only a fresh form GET can create a receipt.
        if (isset(self::get_fields()['_tcarm_submission'])) { return; }
        $this->attachment_flow = bin2hex(random_bytes(32));
        $name = $this->submission_name();
        if ($name === '') { return; }
        $record = array('version' => 1, 'operation' => bin2hex(random_bytes(32)), 'owner' => $this->attachment_owner(), 'token_hash' => '', 'state' => 'draft', 'code' => '', 'application_id' => 0, 'data_hash' => '', 'manifest' => array(), 'claim' => '', 'validated' => false, 'expires' => time() + HOUR_IN_SECONDS);
        // INSERT IGNORE, not an object-cache lock or an upsert: creation cannot overwrite another receipt.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned non-autoload receipt; atomic unique option name is required.
        $created = $wpdb->query($wpdb->prepare('INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s)', $wpdb->options, $name, wp_json_encode($record), 'no'));
        TCARM_Attachment_Storage::forget($name);
        if ($created === 1) { wp_schedule_single_event($record['expires'], 'tcarm_cleanup_submission_receipt', array($name)); }
    }

    public function cleanup_submission_receipt($name) {
        if (!is_string($name) || !preg_match('/\Atcarm_submission_[a-f0-9]{64}\z/D', $name)) { return; }
        $record = $this->submission_read($name, $raw);
        if (!$record || $record['expires'] > time()) { return; }
        // Keep unresolved writes as recovery evidence; no personal form values are stored in this receipt.
        if ($record['code'] !== '' && $record['state'] !== 'complete') { return; }
        $this->applicant_option_consume($name, $raw);
    }

    private function submission_data_hash($data) {
        // Hash the exact persisted field payload, without changing array order.
        // Consent is still checked by the existing confirm/final handlers, not a new validation flow.
        return hash('sha256', wp_json_encode($data));
    }

    private function submission_confirm_fields($data) {
        global $wpdb;
        $name = $this->submission_name();
        $record = $name !== '' ? $this->submission_read($name, $raw) : null;
        if (!$record || $record['expires'] <= time() || !in_array($record['state'], array('draft', 'ready'), true) || $record['owner'] !== $this->attachment_owner()) { return ''; }
        $manifest = array();
        foreach (self::get_fields() as $field => $config) {
            if ($config['type'] !== 'file' || empty($data[$field])) { continue; }
            foreach ($this->attachment_entries($data[$field]) as $entry) {
                $ref = $entry['upload_ref'] ?? '';
                $upload = $this->attachment_record($ref);
                if ($wpdb->last_error !== '' || !$upload || $upload['state'] !== 'pending' || !$this->resolve_attachment_reference($ref, $field)) { return ''; }
                $manifest[$ref] = array('field' => $field, 'owner' => $upload['owner'], 'digest' => $upload['digest'], 'expires' => $upload['expires']);
            }
        }
        $token = bin2hex(random_bytes(32));
        $record['token_hash'] = hash('sha256', $token);
        $record['data_hash'] = $this->submission_data_hash($data);
        $record['manifest'] = $manifest;
        $record['state'] = 'ready';
        $record['validated'] = false;
        $record['claim'] = '';
        if (!$this->submission_save($name, $raw, $record)) { return ''; }
        return '<input type="hidden" name="tcarm_submission" value="' . esc_attr($token) . '">';
    }

    private function submission_request($source, &$raw = null) {
        $this->attachment_context(0, $source);
        $token = isset($source['tcarm_submission']) && is_string($source['tcarm_submission']) ? wp_unslash($source['tcarm_submission']) : '';
        if (!preg_match('/\A[a-f0-9]{64}\z/D', $token)) { return null; }
        $name = $this->submission_name();
        $record = $name !== '' ? $this->submission_read($name, $raw) : null;
        if (!$record || $record['expires'] <= time() || !hash_equals($record['owner'], $this->attachment_owner()) || !hash_equals($record['token_hash'], hash('sha256', $token))) { return null; }
        $this->submission_token = $token;
        return $record;
    }

    private function submission_sign($meta) {
        unset($meta['signature']);
        $meta['signature'] = hash_hmac('sha256', wp_json_encode($meta), wp_salt('auth'));
        return $meta;
    }

    private function submission_metadata($item, $verify = true) {
        $data = $item && !empty($item->form_data_json) ? json_decode($item->form_data_json, true) : null;
        $meta = is_array($data) ? ($data['_tcarm_submission'] ?? null) : null;
        if (!is_array($meta) || ($meta['version'] ?? null) !== 1 || !is_string($meta['signature'] ?? null)) { return null; }
        foreach (array('operation', 'owner', 'data_hash', 'code') as $key) { if (!is_string($meta[$key] ?? null)) { return null; } }
        // Display/edit compatibility may preserve a server-stored marker after WordPress salts rotate.
        // Active submission processing ALWAYS uses the verified form of this method.
        if (!$verify) { return $meta; }
        $signed = $this->submission_sign($meta);
        return hash_equals($signed['signature'], $meta['signature']) ? $meta : null;
    }

    private function submission_json($data, $item = null, $meta = null) {
        global $wpdb;
        if ($meta === null && $item && !empty($item->id)) {
            // Do not overwrite newer completion/effect gates with a cached pre-lock object.
            $fresh = $this->attachment_item((int) $item->id);
            if ($wpdb->last_error !== '' || !$fresh) { wp_die(esc_html__('Could not update the application content.', 'shinseiflow-application-review')); }
            $meta = $this->submission_metadata($fresh, false);
        } elseif ($meta === null) { $meta = $this->submission_metadata($item, false); }
        if ($meta) { $data['_tcarm_submission'] = $meta; }
        return wp_json_encode($data);
    }

    private function submission_item($record, &$known) {
        global $wpdb;
        $known = false;
        // A durable row marker also fences a stale receipt restored from an older options backup.
        $rows = $wpdb->get_results($wpdb->prepare('SELECT * FROM %i WHERE form_data_json LIKE %s LIMIT 2', self::table_name(), '%' . $wpdb->esc_like('"operation":"' . $record['operation'] . '"') . '%'));
        if ($wpdb->last_error !== '' || !is_array($rows) || count($rows) > 1) { return null; }
        $item = $rows ? $rows[0] : null;
        if (!$item && $record['code'] !== '') {
            $item = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE application_code = %s', self::table_name(), $record['code']));
            if ($wpdb->last_error !== '') { return null; }
        }
        if (!$item) { $known = true; return null; }
        $meta = $this->submission_metadata($item);
        if (!$meta || $meta['operation'] !== $record['operation'] || $meta['owner'] !== $record['owner'] || $meta['code'] !== $item->application_code || ($record['code'] !== '' && $meta['code'] !== $record['code']) || !empty($item->deleted_at)) { return null; }
        $known = true;
        return $item;
    }

    private function submission_result($kind = 'retry', $code = '', $notification_pending = false) { return array('kind' => $kind, 'code' => $code, 'notification_pending' => $notification_pending); }

    private function execute_submission($record, $data = null) {
        global $wpdb;
        $name = $this->submission_name();
        $lock = TCARM_Attachment_Storage::lock('submission:' . $name);
        if (!$lock) { return $this->submission_result(); }
        try {
            $record = $this->submission_request(array('tcarm_submission' => $this->submission_token, 'tcarm_upload_flow' => $this->attachment_flow), $raw);
            if (!$record) { return $this->submission_result('invalid'); }
            $item = $this->submission_item($record, $known);
            if (!$known) { return $this->submission_result(); }
            if ($item) {
                if ($record['code'] === '') {
                    $meta = $this->submission_metadata($item);
                    if (empty($meta['complete']) || empty($meta['effects_claimed'])) { return $this->submission_result(); }
                    $record['code'] = $item->application_code;
                    $record['state'] = 'complete';
                }
                return $this->resume_submission($name, $raw, $record, $item);
            }
            if ($record['state'] !== 'ready' || !is_array($data) || !hash_equals($record['data_hash'], $this->submission_data_hash($data))) { return $this->submission_result(); }
            if (isset($data['_tcarm_submission']) || isset(self::get_fields()['_tcarm_submission'])) { return $this->submission_result('invalid'); }
            $record['state'] = 'preparing';
            $record['validated'] = true;
            if ($record['code'] === '') { $record['code'] = $this->generate_application_code(); }
            if (!$this->submission_save($name, $raw, $record)) { return $this->submission_result(); }
            if (!$this->claim_attachment_uploads($data)) {
                $record['state'] = 'ready';
                $this->submission_save($name, $raw, $record);
                return $this->submission_result('failed');
            }
            // The one-way inserting checkpoint is persisted BEFORE issuing INSERT.
            // A replay of an interrupted checkpoint with no provable row may never issue another INSERT.
            $record['state'] = 'inserting';
            $record['claim'] = $this->attachment_claim;
            if ($record['expires'] <= time() || !TCARM_Attachment_Storage::owns($lock) || !$this->submission_save($name, $raw, $record)) { return $this->submission_result(); }
            $meta = $this->submission_sign(array('version' => 1, 'operation' => $record['operation'], 'owner' => $record['owner'], 'data_hash' => $record['data_hash'], 'code' => $record['code'], 'complete' => false, 'effects_claimed' => false, 'effects_done' => false));
            $now = current_time('mysql');
            $insert = self::filter_db_data(array_merge($data, array('form_data_json' => $this->submission_json($data, null, $meta), 'application_code' => $record['code'], 'status' => 'pending', 'submitted_ip' => isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : '', 'user_agent' => isset($_SERVER['HTTP_USER_AGENT']) ? sanitize_textarea_field(wp_unslash($_SERVER['HTTP_USER_AGENT'])) : '', 'created_at' => $now, 'updated_at' => $now)));
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Same plugin-owned application insert; receipt and unique application code fence replays.
            $inserted = $wpdb->insert(self::table_name(), $insert, $this->application_db_formats_for($insert));
            self::flush_application_cache();
            $item = $this->submission_item($record, $known);
            if (!$known) { return $this->submission_result(); }
            if (!$item) {
                if ($inserted === false || $inserted === 0) {
                    // A known failed statement can be retried only with the SAME reserved code/operation.
                    $this->release_attachment_claims();
                    $record['state'] = 'ready';
                    $record['claim'] = '';
                    if (!$this->submission_save($name, $raw, $record)) { return $this->submission_result(); }
                    return $this->submission_result('failed');
                }
                return $this->submission_result();
            }
            return $this->resume_submission($name, $raw, $record, $item);
        } finally { TCARM_Attachment_Storage::unlock($lock); }
    }

    private function resume_submission($name, &$raw, $record, $item) {
        global $wpdb;
        $id = (int) $item->id;
        $meta = $this->submission_metadata($item);
        if (!$meta || !in_array($record['state'], array('inserting', 'stored', 'complete'), true) || ($record['application_id'] && $record['application_id'] !== $id)) { return $this->submission_result(); }
        if (!empty($meta['complete']) && !empty($meta['effects_claimed'])) {
            // Never replay mail/history, even if the final receipt write was interrupted.
            $record['state'] = 'complete'; $record['application_id'] = $id; $record['validated'] = true;
            $this->submission_save($name, $raw, $record);
            return $this->submission_result('complete', $record['code'], empty($meta['effects_done']));
        }
        if (empty($record['validated'])) { return $this->submission_result(); }
        $data = json_decode($item->form_data_json, true);
        if (!is_array($data)) { return $this->submission_result(); }
        unset($data['_tcarm_submission']);
        if ($item->status !== 'pending' || $meta['data_hash'] !== $record['data_hash'] || !hash_equals($record['data_hash'], $this->submission_data_hash($data)) || !$this->attachment_lock_application($id)) { return $this->submission_result(); }
        $locked = $this->attachment_item($id);
        if ($wpdb->last_error !== '' || !$locked || $locked->status !== 'pending' || !empty($locked->deleted_at) || $locked->form_data_json !== $item->form_data_json) { return $this->submission_result(); }
        $item = $locked;
        $record['state'] = 'stored'; $record['application_id'] = $id;
        if (!$this->submission_save($name, $raw, $record)) { return $this->submission_result(); }
        $claims = array();
        $seen = array();
        foreach (self::get_fields() as $field => $config) {
            if ($config['type'] !== 'file' || empty($data[$field])) { continue; }
            foreach ($this->attachment_entries($data[$field]) as $entry) {
                if (!is_array($entry) || count($entry) !== 1 || !is_string($entry['upload_ref'] ?? null)) { return $this->submission_result(); }
                $seen[$entry['upload_ref']] = $field;
            }
        }
        if (count($seen) !== count($record['manifest'])) { return $this->submission_result(); }
        foreach ($record['manifest'] as $ref => $expected) {
            if (($seen[$ref] ?? '') !== $expected['field']) { return $this->submission_result(); }
            $upload = $this->attachment_record($ref);
            if ($wpdb->last_error !== '' || !$upload || $upload['field'] !== $expected['field'] || $upload['owner'] !== $expected['owner'] || $upload['owner'] !== $record['owner'] || $upload['digest'] !== $expected['digest'] || $upload['target_application_id'] !== 0) { return $this->submission_result(); }
            $references = $this->attachment_referencing_items($ref, $upload);
            if ($references === null || count($references) !== 1 || (int) $references[0]->id !== $id) { return $this->submission_result(); }
            $file = $upload['version'] === 2 ? $this->encrypted_attachment_metadata($upload, $ref) : $this->attachment_file_metadata($upload['relative'], $upload['name'], $upload['digest']);
            if (!$file) { return $this->submission_result(); }
            if ($upload['state'] === 'committed') {
                if ($upload['application_id'] !== $id) { return $this->submission_result(); }
                $this->attachment_committed_refs[$ref] = $upload;
            } elseif ($upload['state'] === 'held' && $upload['application_id'] === 0 && $upload['expires'] === $expected['expires'] && $upload['expires'] > time() && $upload['claim'] === $record['claim']) {
                $claims[$ref] = $upload;
            } else { return $this->submission_result(); }
        }
        $this->attachment_claims = $claims;
        $this->attachment_claim = $record['claim'];
        $this->migrate_application_attachments($id, $data);
        if ($this->attachment_commit_failed) { return $this->submission_result(); }
        // Check every final record again; the commit flag alone is not the completion boundary.
        foreach ($record['manifest'] as $ref => $expected) {
            $upload = $this->attachment_record($ref);
            if ($wpdb->last_error !== '' || !$upload || $upload['state'] !== 'committed' || $upload['application_id'] !== $id || $this->attachment_checked_belongs($ref, $item) !== true) { return $this->submission_result(); }
        }
        $meta['complete'] = true;
        $meta = $this->submission_sign($meta);
        $json = $this->submission_json($data, null, $meta);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Complete only this proven row under the existing application lock.
        $updated = $wpdb->query($wpdb->prepare('UPDATE %i SET form_data_json = %s, updated_at = %s WHERE id = %d AND status = %s AND BINARY form_data_json = %s', self::table_name(), $json, current_time('mysql'), $id, 'pending', $item->form_data_json));
        if ($updated === false) { return $this->submission_result(); }
        $fresh = $this->submission_item($record, $known);
        if (!$known || !$fresh || $fresh->status !== 'pending' || $fresh->form_data_json !== $json) { return $this->submission_result(); }
        $this->finalize_attachment_uploads($id);
        $meta['effects_claimed'] = true;
        $meta = $this->submission_sign($meta);
        $next = $this->submission_json($data, null, $meta);
        // Claim all completion side effects BEFORE invoking mail/history. Unknown outcomes are never retried automatically.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic one-way side-effect gate in the existing row, not an output or authorization token.
        $claimed = $wpdb->query($wpdb->prepare('UPDATE %i SET form_data_json = %s WHERE id = %d AND BINARY form_data_json = %s', self::table_name(), $next, $id, $json));
        if ($claimed !== 1) { return $this->submission_result(); }
        self::flush_application_cache();
        $this->append_application_history($id, 'application_received', 'Applicant');
        $applicant_mail = $this->send_template_email($fresh->contact_email, 'received', $fresh);
        if ($applicant_mail !== false) { $this->append_application_history($id, 'applicant_auto_reply_sent', 'System'); }
        $settings = self::get_settings();
        $admin_mail = $this->send_template_email($settings['recipient_email'], 'admin', $fresh, true);
        if ($admin_mail !== false) { $this->append_application_history($id, 'admin_notification_sent', 'System'); }
        $meta['effects_done'] = $applicant_mail !== false && $admin_mail !== false;
        $done = $this->submission_json($data, null, $this->submission_sign($meta));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Preserve an unknown mail outcome if this final acknowledgement fails.
        $acknowledged = $wpdb->query($wpdb->prepare('UPDATE %i SET form_data_json = %s WHERE id = %d AND BINARY form_data_json = %s', self::table_name(), $done, $id, $next));
        $record['state'] = 'complete';
        $this->submission_save($name, $raw, $record);
        return $this->submission_result('complete', $record['code'], !$meta['effects_done'] || $acknowledged !== 1);
    }

    public function prepare_submission_result() {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Marker only disables caching, never grants applicant access.
        if (isset($_GET['tcarm_submission_result'])) { $this->applicant_access_headers(); }
    }

    private function redirect_submission_result($result, $lang) {
        $this->applicant_access_headers();
        if ($result['kind'] === 'complete') {
            $this->clear_frontend_submit_error();
            $args = array('tcarm_submitted' => '1', 'tcarm_code' => $result['code']);
            if ($result['notification_pending']) { $args['tcarm_notification_pending'] = '1'; }
        } else {
            $args = array('tcarm_submission_result' => $this->submission_token, 'tcarm_upload_flow' => $this->attachment_flow);
        }
        if ($this->should_add_lang_query($lang)) { $args['lang'] = $lang; }
        $base = remove_query_arg(array('tcarm_submitted', 'tcarm_code', 'tcarm_token', 'tcarm_submit_retry', 'tcarm_retry_flow', 'tcarm_submission_result', 'tcarm_upload_flow', 'tcarm_notification_pending'));
        wp_safe_redirect(add_query_arg($args, $base), 303);
        exit;
    }

    private function render_submission_result() {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Receipt is browser/flow-bound and only permits retrying the same submission, not reading an application.
        $source = array('tcarm_submission' => isset($_GET['tcarm_submission_result']) && is_string($_GET['tcarm_submission_result']) ? wp_unslash($_GET['tcarm_submission_result']) : '', 'tcarm_upload_flow' => isset($_GET['tcarm_upload_flow']) && is_string($_GET['tcarm_upload_flow']) ? wp_unslash($_GET['tcarm_upload_flow']) : '');
        $record = $this->submission_request($source);
        $this->applicant_access_headers();
        ob_start();
        ?>
        <div class="tcarm-front tcarm-frontend"><section class="tcarm-front-section tcarm-form-section">
            <p class="tcarm-front-notice tcarm-front-notice--error"><?php echo esc_html__('Submission processing could not be completed. Do not start another application. Retry this submission, or contact the site administrator if the problem continues.', 'shinseiflow-application-review'); ?></p>
            <?php if ($record && !empty($record['validated'])): ?>
                <form class="tcarm-form" method="post">
                    <?php wp_nonce_field('tcarm_frontend_form', 'tcarm_nonce'); ?>
                    <input type="hidden" name="tcarm_final_submit" value="1">
                    <input type="hidden" name="tcarm_submission" value="<?php echo esc_attr($this->submission_token); ?>">
                    <input type="hidden" name="tcarm_upload_flow" value="<?php echo esc_attr($this->attachment_flow); ?>">
                    <input type="hidden" name="tcarm_lang" value="<?php echo esc_attr($this->current_language()); ?>">
                    <button class="tcarm-button tcarm-front-button tcarm-front-button--primary" type="submit"><?php echo esc_html__('Retry this submission', 'shinseiflow-application-review'); ?></button>
                </form>
            <?php else: ?>
                <p><?php echo esc_html__('This submission receipt is invalid, expired, or unavailable in this browser. No new application has been created by this retry.', 'shinseiflow-application-review'); ?></p>
            <?php endif; ?>
        </section></div>
        <?php
        return ob_get_clean();
    }
}

