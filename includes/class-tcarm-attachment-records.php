<?php
if (!defined('ABSPATH')) {
    exit;
}

/** Server-owned attachment provenance. Client fields contain references, never metadata. */
trait TCARM_Attachment_Records_Trait {
    private $attachment_application_id = 0;
    private $attachment_flow = '';
    private $attachment_claim = '';
    private $attachment_claims = array();
    private $invalid_attachment_fields = array();
    private $attachment_commit_failed = false;
    private $registered_attachment_refs = array();
    private $attachment_committed_refs = array();

    private static function attachment_translation_strings($lang) {
        $messages = array(
            'en' => 'The attachment could not be verified. Please upload it again.',
            'ja' => '添付ファイルを確認できませんでした。もう一度アップロードしてください。',
            'zh-Hant' => '無法驗證附件，請重新上傳。',
            'zh-Hans' => '无法验证附件，请重新上传。',
            'ko' => '첨부 파일을 확인할 수 없습니다. 다시 업로드해 주세요.',
        );
        return array('form.attachment_verification_failed' => isset($messages[$lang]) ? $messages[$lang] : $messages['en']);
    }

    private function attachment_error_text() {
        $defaults = self::attachment_translation_strings($this->current_language());
        return $this->t('form.attachment_verification_failed', $defaults['form.attachment_verification_failed']);
    }

    private function attachment_validation_errors() {
        return $this->invalid_attachment_fields ? array($this->attachment_error_text()) : array();
    }

    public function prepare_attachment_browser() {
        $needed = false;
        if (is_admin()) {
            $page = isset($_GET['page']) && is_string($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
            $needed = $page === 'tcarm_applications' && $this->current_user_can_manage_tcarm();
        } else {
            $post = get_queried_object();
            if ($post instanceof WP_Post) {
                $needed = has_shortcode($post->post_content, 'tcarm_form') || has_shortcode($post->post_content, 'tcarm_edit');
            }
        }
        if ($needed) {
            $this->attachment_browser(true);
        }
    }

    private function attachment_browser($create = false) {
        $cookie = isset($_COOKIE['tcarm_upload_browser']) && is_string($_COOKIE['tcarm_upload_browser']) ? filter_var(wp_unslash($_COOKIE['tcarm_upload_browser']), FILTER_VALIDATE_REGEXP, array('options' => array('regexp' => '/\A[a-f0-9]{64}\z/D', 'default' => ''))) : '';
        if (preg_match('/\A[a-f0-9]{64}\z/D', $cookie)) {
            return $cookie;
        }
        if ($create && !headers_sent()) {
            $cookie = bin2hex(random_bytes(32));
            $path = wp_parse_url(home_url('/'), PHP_URL_PATH);
            $path = $path ? trailingslashit($path) : '/';
            $admin_path = wp_parse_url(admin_url('/'), PHP_URL_PATH);
            // Home and the WordPress admin may live in different subdirectories.
            while ($path !== '/' && strpos((string) $admin_path, $path) !== 0) {
                $path = trailingslashit(dirname(rtrim($path, '/')));
            }
            if (setcookie('tcarm_upload_browser', $cookie, array('expires' => time() + DAY_IN_SECONDS, 'path' => $path, 'secure' => is_ssl(), 'httponly' => true, 'samesite' => 'Lax'))) {
                $_COOKIE['tcarm_upload_browser'] = $cookie;
                return $cookie;
            }
        }
        return '';
    }

    private function attachment_context($application_id = 0, $source = null) {
        $this->attachment_application_id = absint($application_id);
        if (is_array($source)) {
            $item = $this->attachment_application_id ? $this->attachment_item($this->attachment_application_id) : null;
            $this->attachment_snapshot = $item ? $item->form_data_json : null;
            $flow = isset($source['tcarm_upload_flow']) && is_string($source['tcarm_upload_flow']) ? wp_unslash($source['tcarm_upload_flow']) : '';
            $this->attachment_flow = preg_match('/\A[a-f0-9]{64}\z/D', $flow) ? $flow : '';
            $this->invalid_attachment_fields = array();
        }
    }

    private function attachment_flow_field() {
        if ($this->attachment_flow === '') {
            $this->attachment_flow = bin2hex(random_bytes(32));
        }
        return '<input type="hidden" name="tcarm_upload_flow" value="' . esc_attr($this->attachment_flow) . '">';
    }

    private function attachment_owner() {
        $browser = $this->attachment_browser();
        if ($browser === '' || $this->attachment_flow === '') {
            return '';
        }
        $actor = $this->attachment_actor !== '' ? $this->attachment_actor : (is_admin() ? 'admin:' . get_current_user_id() : 'applicant');
        return hash_hmac('sha256', $browser . '|' . $this->attachment_flow . '|' . $this->attachment_application_id . '|' . $actor, wp_salt('auth'));
    }

    private function attachment_option_name($ref) {
        return is_string($ref) && preg_match('/\Atcu_[a-f0-9]{64}\z/D', $ref) ? 'tcarm_upload_record_' . hash('sha256', $ref) : '';
    }

    private function attachment_record($ref, &$raw = null) {
        $name = $this->attachment_option_name($ref);
        $raw = $name !== '' ? $this->applicant_option_read($name) : null;
        $record = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($record) || !isset($record['version'], $record['state'], $record['field'], $record['owner'], $record['target_application_id'], $record['application_id'], $record['relative'], $record['name'], $record['digest'], $record['expires']) || !in_array($record['version'], array(1, 2), true)) {
            return null;
        }
        foreach (array('state', 'field', 'owner', 'relative', 'name', 'digest') as $key) {
            if (!is_string($record[$key])) {
                return null;
            }
        }
        if (!in_array($record['state'], array('pending', 'held', 'committed', 'expired'), true) || !is_int($record['expires']) || !is_int($record['application_id']) || !is_int($record['target_application_id']) || !preg_match('/\A[a-f0-9]{64}\z/D', $record['digest']) || ($record['state'] === 'held' && (!isset($record['claim']) || !is_string($record['claim'])))) {
            return null;
        }
        if ($record['version'] === 2 && (!is_string($record['blob'] ?? null) || !preg_match('/\A[a-f0-9]{64}\z/D', $record['blob']) || ($record['relative'] !== 'encrypted/' . substr($record['blob'], 0, 2) . '/' . $record['blob'] . '.tcenc') || !is_string($record['key_id'] ?? null) || !preg_match('/\A[a-f0-9]{64}\z/D', $record['key_id']))) { return null; }
        return $record;
    }

    private function attachment_cas($ref, $old, $record) {
        global $wpdb;
        $name = $this->attachment_option_name($ref);
        if ($name === '' || !is_string($old)) {
            return false;
        }
        // State transitions must not use read-then-update or object-cache locks.
        $changed = $wpdb->query($wpdb->prepare('UPDATE %i SET option_value = %s WHERE option_name = %s AND BINARY option_value = %s', $wpdb->options, wp_json_encode($record), $name, $old));
        $this->applicant_option_forget_cache($name);
        return $changed === 1;
    }

    private function attachment_entries($value) {
        $entries = is_array($value) ? $value : (is_string($value) ? json_decode($value, true) : null);
        return is_array($entries) && count($entries) <= 1000 ? $entries : array();
    }

    private function stored_attachment_value($application_id, $field_key) {
        global $wpdb;
        $item = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE id = %d', self::table_name(), absint($application_id)));
        if (!$item) {
            return '';
        }
        $data = !empty($item->form_data_json) ? json_decode($item->form_data_json, true) : array();
        $value = isset($data[$field_key]) ? $data[$field_key] : (isset($item->{$field_key}) ? $item->{$field_key} : '');
        return is_string($value) ? $value : '';
    }

    private function attachment_in_application($ref, $field) {
        $record = $this->attachment_record($ref);
        if ($record && $this->attachment_record_belongs($ref, $record, $this->attachment_item($this->attachment_application_id))) { return true; }
        foreach ($this->attachment_entries($this->stored_attachment_value($this->attachment_application_id, $field)) as $entry) {
            if (is_array($entry) && isset($entry['upload_ref']) && $entry['upload_ref'] === $ref) {
                return true;
            }
        }
        return false;
    }

    private function attachment_directory_is_safe($relative) {
        $uploads = wp_upload_dir();
        $base = isset($uploads['basedir']) ? realpath($uploads['basedir']) : false;
        if (!$base || strpos($relative, "\0") !== false || strpos($relative, '\\') !== false) {
            return false;
        }
        $path = rtrim($uploads['basedir'], '/');
        foreach (explode('/', 'tcarm-applications' . ($relative !== '' ? '/' . trim($relative, '/') : '')) as $part) {
            if ($part === '' || $part === '.' || $part === '..') {
                return false;
            }
            $path .= '/' . $part;
            if (is_link($path)) {
                return false;
            }
            if (file_exists($path)) {
                $real = realpath($path);
                if (!$real || strpos(str_replace('\\', '/', $real), rtrim(str_replace('\\', '/', $base), '/') . '/') !== 0) {
                    return false;
                }
            }
        }
        return true;
    }

    private function attachment_file_metadata($relative, $name, $digest = '') {
        if (!is_string($relative) || !preg_match('#\A[0-9]{4}/[0-9]{2}/(?:pending/[a-f0-9]{64}|application-[1-9][0-9]*)/[^/]+\z#D', $relative) || !$this->attachment_directory_is_safe($relative)) {
            return null;
        }
        $uploads = wp_upload_dir();
        $file = trailingslashit($uploads['basedir']) . 'tcarm-applications/' . $relative;
        $root = realpath(trailingslashit($uploads['basedir']) . 'tcarm-applications');
        $real = realpath($file);
        if (!$root || !$real || !is_file($real) || !is_readable($real) || is_link($file) || strpos(str_replace('\\', '/', $real), rtrim(str_replace('\\', '/', $root), '/') . '/') !== 0) {
            return null;
        }
        $mimes = array('jpg|jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp', 'pdf' => 'application/pdf');
        $checked = wp_check_filetype_and_ext($real, basename($file), $mimes);
        $type = function_exists('wp_get_image_mime') ? wp_get_image_mime($real) : false;
        if (!$type && class_exists('finfo')) {
            $type = (new finfo(FILEINFO_MIME_TYPE))->file($real);
        }
        if (!$type && isset($checked['type']) && $checked['type'] === 'application/pdf') {
            $type = file_get_contents($real, false, null, 0, 5) === '%PDF-' ? 'application/pdf' : false;
        }
        if (empty($checked['type']) || !in_array($type, array_values($mimes), true) || $checked['type'] !== $type) {
            return null;
        }
        $hash = hash_file('sha256', $real);
        $size = filesize($real);
        if (!is_string($hash) || $size === false || ($digest !== '' && !hash_equals($digest, $hash))) {
            return null;
        }
        $url = trailingslashit($uploads['baseurl']) . 'tcarm-applications/' . implode('/', array_map('rawurlencode', explode('/', $relative)));
        return array('name' => sanitize_file_name($name), 'original_name' => sanitize_file_name($name), 'stored_name' => basename($file), 'url' => esc_url_raw($url), 'file' => $real, 'type' => $type, 'size' => $size, 'digest' => $hash, 'verified' => true);
    }

    private function resolve_attachment_reference($ref, $field = '') {
        $record = $this->attachment_record($ref);
        if (!$record || empty($record['field']) || ($field !== '' && $record['field'] !== $field)) {
            return null;
        }
        if ($record['state'] === 'committed') {
            if (!$this->attachment_application_id || (int) $record['application_id'] !== $this->attachment_application_id || !$this->attachment_in_application($ref, $record['field'])) {
                return null;
            }
        } else {
            $owner = $this->attachment_owner();
            if (!in_array($record['state'], array('pending', 'held'), true) || $record['expires'] <= time() || $record['target_application_id'] !== $this->attachment_application_id || $owner === '' || !hash_equals($record['owner'], $owner) || ($record['state'] === 'held' && $record['claim'] !== $this->attachment_claim)) {
                return null;
            }
        }
        $file = $record['version'] === 2 ? $this->encrypted_attachment_metadata($record, $ref) : $this->attachment_file_metadata($record['relative'], $record['name'], $record['digest']);
        if ($file) {
            $file['upload_ref'] = $ref;
            $file['url'] = $this->attachment_endpoint_url($ref);
        }
        return $file;
    }

    private function resolve_legacy_attachment($entry, $field = '') {
        if (!$this->attachment_application_id || !is_array($entry)) {
            return null;
        }
        $mapped = TCARM_Attachment_Storage::read($this->attachment_legacy_map_name($this->attachment_application_id, $entry));
        if (is_string($mapped)) { return $this->resolve_attachment_reference($mapped); }
        $fields = array();
        foreach ($this->attachment_saved_entries($this->attachment_item($this->attachment_application_id)) as $saved) { $fields[$saved['field']] = array('type' => 'file'); }
        if ($field !== '') { $fields = array($field => array('type' => 'file')); }
        $belongs = false;
        foreach ($fields as $key => $config) {
            if (!isset($config['type']) || $config['type'] !== 'file') {
                continue;
            }
            foreach ($this->attachment_entries($this->stored_attachment_value($this->attachment_application_id, $key)) as $saved) {
                if ($saved === $entry) {
                    $belongs = true;
                    break 2;
                }
            }
        }
        if (!$belongs) {
            return null;
        }
        $uploads = wp_upload_dir();
        $prefix = trailingslashit($uploads['basedir']) . 'tcarm-applications/';
        $file = isset($entry['file']) && is_string($entry['file']) ? $entry['file'] : '';
        $relative = strpos($file, $prefix) === 0 ? substr($file, strlen($prefix)) : '';
        // URL-only legacy values may identify a local file, but never supply the rendered URL.
        if ($relative === '' && isset($entry['url']) && is_string($entry['url'])) {
            $url_prefix = trailingslashit($uploads['baseurl']) . 'tcarm-applications/';
            if (strpos($entry['url'], $url_prefix) === 0) {
                $relative = rawurldecode(substr($entry['url'], strlen($url_prefix)));
            }
        }
        if (!preg_match('#\A[0-9]{4}/[0-9]{2}/application-' . $this->attachment_application_id . '/[^/]+\z#D', $relative)) {
            return null;
        }
        $name = isset($entry['original_name']) ? $entry['original_name'] : (isset($entry['name']) ? $entry['name'] : 'attachment');
        $metadata = $this->attachment_file_metadata($relative, is_string($name) ? $name : 'attachment');
        if ($metadata) { $metadata['url'] = $this->attachment_endpoint_url('legacy', $this->attachment_legacy_fingerprint($entry)); }
        return $metadata;
    }

    private function client_attachment_value($value) {
        $refs = array();
        foreach ($this->attachment_entries($value) as $entry) {
            if (is_array($entry) && isset($entry['upload_ref']) && $this->attachment_option_name($entry['upload_ref']) !== '') {
                $refs[] = array('upload_ref' => $entry['upload_ref']);
            }
        }
        return $refs ? wp_json_encode($refs) : '';
    }

    private function register_pending_attachment($relative, $name, $field) {
        $owner = $this->attachment_owner();
        $metadata = $this->attachment_file_metadata($relative, $name);
        if ($owner === '' || !$metadata) {
            return '';
        }
        $ref = 'tcu_' . bin2hex(random_bytes(32));
        $record = array('version' => 1, 'state' => 'pending', 'field' => $field, 'owner' => $owner, 'target_application_id' => $this->attachment_application_id, 'application_id' => 0, 'relative' => $relative, 'name' => $metadata['name'], 'digest' => $metadata['digest'], 'expires' => time() + DAY_IN_SECONDS);
        if (!add_option($this->attachment_option_name($ref), wp_json_encode($record), '', false)) {
            return '';
        }
        $index = 'tcarm_upload_pending_' . sprintf('%012d', $record['expires']) . '_' . substr($ref, 4);
        if (!add_option($index, $ref, '', false)) {
            delete_option($this->attachment_option_name($ref));
            return '';
        }
        $this->registered_attachment_refs[$ref] = true;
        return $ref;
    }

    private function claim_attachment_uploads($data) {
        if (!$this->attachment_lock_application($this->attachment_application_id)) { return false; }
        $current = $this->attachment_application_id ? $this->attachment_item($this->attachment_application_id) : null;
        if ($this->attachment_application_id && (!$current || !empty($current->deleted_at) || ($this->attachment_snapshot !== null && $this->attachment_snapshot !== $current->form_data_json))) { return false; }
        if ($current && !$this->prepare_attachment_replacement($current, $data)) { return false; }
        $this->attachment_claim = bin2hex(random_bytes(32));
        foreach (self::get_fields() as $field => $config) {
            if (!isset($config['type']) || $config['type'] !== 'file' || empty($data[$field])) {
                continue;
            }
            if ($this->attachment_application_id && $data[$field] === $this->stored_attachment_value($this->attachment_application_id, $field)) {
                continue;
            }
            $entries = $this->attachment_entries($data[$field]);
            if (!$entries) {
                $this->release_attachment_claims();
                return false;
            }
            foreach ($entries as $entry) {
                if (!is_array($entry) || count($entry) !== 1) {
                    $this->release_attachment_claims();
                    return false;
                }
                $ref = isset($entry['upload_ref']) ? $entry['upload_ref'] : '';
                $record = $this->attachment_record($ref, $raw);
                if (!$record || $record['state'] !== 'pending' || !$this->resolve_attachment_reference($ref, $field)) {
                    $this->release_attachment_claims();
                    return false;
                }
                $record['state'] = 'held';
                $record['claim'] = $this->attachment_claim;
                if (!$this->attachment_cas($ref, $raw, $record)) {
                    $this->release_attachment_claims();
                    return false;
                }
                $this->attachment_claims[$ref] = $record;
            }
        }
        return true;
    }

    private function release_attachment_claims() {
        foreach ($this->attachment_claims as $ref => $record) {
            $old = wp_json_encode($record);
            $record['state'] = 'pending';
            unset($record['claim']);
            $this->attachment_cas($ref, $old, $record);
        }
        $this->attachment_claims = array();
    }

    private function commit_attachment_uploads($application_id, $data) {
        $this->attachment_commit_failed = false;
        if (!$application_id || !$this->attachment_lock_application($application_id) || ($this->attachment_application_id && $this->attachment_application_id !== absint($application_id))) {
            $this->attachment_commit_failed = true;
            return $data;
        }
        foreach ($this->attachment_claims as $ref => $record) {
            if ($record['expires'] <= time() || !$this->resolve_attachment_reference($ref, $record['field'])) {
                $this->attachment_commit_failed = true;
                break;
            }
            $old = wp_json_encode($record);
            // Immutable ciphertext is not moved. Existing plaintext keeps its storage format.
            $record['state'] = 'committed';
            $record['application_id'] = absint($application_id);
            unset($record['claim']);
            if (!TCARM_Attachment_Storage::owns($this->attachment_write_lock)) { $this->attachment_commit_failed = true; break; }
            if (!$this->attachment_cas($ref, $old, $record)) {
                $this->attachment_commit_failed = true;
                break;
            }
            // Keep recovery indexing until the application row actually contains the reference.
            $this->attachment_committed_refs[$ref] = $record;
            unset($this->attachment_claims[$ref]);
        }
        return $data;
    }

    public function cleanup_attachment_records() {
        if (!TCARM_Attachment_Storage::enter_lifecycle()) { return; }
        global $wpdb;
        $prefix = 'tcarm_upload_pending_';
        $rows = $wpdb->get_results($wpdb->prepare('SELECT option_name, option_value FROM %i WHERE option_name LIKE %s AND option_name < %s ORDER BY option_name LIMIT 500', $wpdb->options, $wpdb->esc_like($prefix) . '%', $prefix . sprintf('%012d', time()) . '_'));
        if ($wpdb->last_error !== '' || !is_array($rows)) { return; }
        foreach ($rows as $row) {
            $ref = $row->option_value;
            $record = $this->attachment_record($ref, $raw);
            if ($wpdb->last_error !== '' || !$record) { continue; }
            $references = $this->attachment_referencing_items($ref, $record);
            if ($references === null) { continue; }
            if ($record && $record['state'] === 'committed' && count($references) === 1 && (int) $references[0]->id === (int) $record['application_id']) { delete_option($row->option_name); continue; }
            if ($record && $this->attachment_has_unfinished_intent($ref)) { continue; }
            if ($record && $record['state'] === 'held' && $record['expires'] <= time()) {
                $recovered = $this->recover_attachment_claim($ref, $record, $raw);
                if ($recovered !== false) { if ($recovered === true) { delete_option($row->option_name); } continue; }
            }
            if ($references) { continue; }
            if ($record && in_array($record['state'], array('pending', 'held', 'expired', 'committed'), true) && $record['expires'] <= time()) {
                $expired = $record;
                $expired['state'] = 'expired';
                if ($record['state'] !== 'expired' && !$this->attachment_cas($ref, $raw, $expired)) {
                    continue;
                }
                if (!$this->queue_attachment_record_cleanup($ref, $expired)) { continue; }
            }
            delete_option($row->option_name);
        }
        $this->run_attachment_cleanup_jobs(10);
    }
}
