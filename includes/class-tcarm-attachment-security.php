<?php
if (!defined('ABSPATH')) { exit; }

trait TCARM_Attachment_Security_Trait {
    private $attachment_actor = '';
    private $attachment_write_lock = null;
    private $attachment_snapshot = null;
    private $attachment_lock_id = 0;

    private function attachment_unavailable_text() {
        $messages = array(
            'ja' => '安全な添付ファイル機能を利用できません。サイト管理者にお問い合わせください。',
            'en' => 'Secure attachments are unavailable. Please contact the site administrator.',
            'zh-Hant' => '安全附件功能目前無法使用，請聯絡網站管理員。',
            'zh-Hans' => '安全附件功能目前无法使用，请联系网站管理员。',
            'ko' => '보안 첨부 기능을 사용할 수 없습니다. 사이트 관리자에게 문의해 주세요.',
        );
        return $messages[$this->current_language()] ?? $messages['en'];
    }

    private function attachment_endpoint_url($ref, $legacy = '') {
        $args = array('tcarm_attachment' => $ref, 'application' => $this->attachment_application_id);
        if ($legacy !== '') { $args['legacy'] = $legacy; }
        if ($this->attachment_flow !== '') { $args['flow'] = $this->attachment_flow; }
        return add_query_arg($args, home_url('/'));
    }

    private function encrypted_attachment_metadata($record, $ref) {
        $path = TCARM_Attachment_Storage::path($record['relative']);
        if (!$path || !is_file($path) || !is_readable($path) || !in_array($record['type'] ?? '', array('image/jpeg', 'image/png', 'image/gif', 'image/webp', 'application/pdf'), true) || !is_int($record['size'] ?? null) || $record['size'] < 1 || $record['size'] > TCARM_Attachment_Crypto::MAX) { return null; }
        return array('name' => $record['name'], 'original_name' => $record['name'], 'stored_name' => basename($path), 'url' => $this->attachment_endpoint_url($ref), 'file' => $path, 'type' => $record['type'], 'size' => $record['size'], 'digest' => $record['digest'], 'verified' => true, 'upload_ref' => $ref, 'blob' => $record['blob']);
    }

    /** Scope every hook to this one synchronous wp_handle_upload() invocation. */
    private function encrypted_handle_upload($file, $name, $field, $mimes) {
        $key = TCARM_Attachment_Storage::key(true);
        if (!$key) { throw new RuntimeException('Secure attachment key unavailable.'); }
        $type = function_exists('wp_get_image_mime') ? wp_get_image_mime($file['tmp_name']) : false;
        if (!$type && class_exists('finfo')) { $type = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']); }
        $checked = wp_check_filetype_and_ext($file['tmp_name'], $name, $mimes);
        if (!$type && ($checked['type'] ?? '') === 'application/pdf') {
            $type = file_get_contents($file['tmp_name'], false, null, 0, 5) === '%PDF-' ? 'application/pdf' : false;
        }
        if (!$type || !isset($checked['type']) || $type !== $checked['type'] || !in_array($type, array_values($mimes), true)) { throw new RuntimeException('Attachment MIME rejected.'); }
        $blob = bin2hex(random_bytes(32));
        $ref = 'tcu_' . bin2hex(random_bytes(32));
        $relative = 'encrypted/' . substr($blob, 0, 2) . '/' . $blob . '.tcenc';
        $path = TCARM_Attachment_Storage::path($relative);
        if (!$path || !wp_mkdir_p(dirname($path)) || !TCARM_Attachment_Storage::path($relative)) { throw new RuntimeException('Attachment directory unavailable.'); }
        $job = TCARM_Attachment_Storage::job(array('kind' => 'write', 'relative' => $relative, 'ref' => $ref, 'expires' => time() + DAY_IN_SECONDS));
        if (!$job) { throw new RuntimeException('Attachment recovery index unavailable.'); }
        $metadata = null;
        $original_tmp = $file['tmp_name'];
        $directory = static function ($uploads) use ($path) {
            $uploads['path'] = dirname($path);
            $uploads['url'] = ''; // No usable public attachment URL is returned to other filters.
            $uploads['subdir'] = '';
            return $uploads;
        };
        $filename = static function ($candidate, $ext, $dir) use ($path) { return wp_normalize_path($dir) === wp_normalize_path(dirname($path)) ? basename($path) : $candidate; };
        $move = static function ($pre, $upload, $new_file) use ($path, $original_tmp, $blob, $key, &$metadata) {
            if ($upload['tmp_name'] !== $original_tmp || $new_file !== $path || $pre !== null) { throw new RuntimeException('Attachment move intercepted.'); }
            // Throw on failure: false/non-null alone makes core skip its error path.
            $metadata = TCARM_Attachment_Crypto::encrypt($original_tmp, $path, $key['key'], $blob);
            return true;
        };
        $uploaded = static function ($result) use ($path) {
            if (($result['file'] ?? '') === $path) { $result['type'] = 'application/octet-stream'; $result['url'] = ''; }
            return $result;
        };
        add_filter('upload_dir', $directory, PHP_INT_MAX);
        add_filter('wp_unique_filename', $filename, PHP_INT_MAX, 3);
        add_filter('pre_move_uploaded_file', $move, PHP_INT_MAX, 3);
        add_filter('wp_handle_upload', $uploaded, PHP_INT_MIN);
        try {
            $result = wp_handle_upload($file, array('test_form' => false, 'mimes' => $mimes));
            if (isset($result['error']) || !$metadata || ($result['file'] ?? '') !== $path) { throw new RuntimeException('Attachment upload failed.'); }
            $owner = $this->attachment_owner();
            if ($owner === '') { throw new RuntimeException('Attachment owner unavailable.'); }
            $record = $metadata + array('version' => 2, 'ref' => $ref, 'state' => 'pending', 'field' => $field, 'owner' => $owner, 'target_application_id' => $this->attachment_application_id, 'application_id' => 0, 'relative' => $relative, 'name' => sanitize_file_name($name), 'type' => $type, 'expires' => time() + DAY_IN_SECONDS);
            if (!add_option($this->attachment_option_name($ref), wp_json_encode($record), '', false)) { throw new RuntimeException('Attachment registration failed.'); }
            $index = 'tcarm_upload_pending_' . sprintf('%012d', $record['expires']) . '_' . substr($ref, 4);
            if (!add_option($index, $ref, '', false)) {
                $expired = $record; $expired['state'] = 'expired';
                $this->attachment_cas($ref, wp_json_encode($record), $expired);
                throw new RuntimeException('Attachment expiry index failed.');
            }
            $this->registered_attachment_refs[$ref] = true;
            delete_option($job);
            return array('upload_ref' => $ref, 'file' => $path);
        } finally {
            remove_filter('upload_dir', $directory, PHP_INT_MAX);
            remove_filter('wp_unique_filename', $filename, PHP_INT_MAX);
            remove_filter('pre_move_uploaded_file', $move, PHP_INT_MAX);
            remove_filter('wp_handle_upload', $uploaded, PHP_INT_MIN);
            // Failed writes remain indexed, including hard termination before registration.
        }
    }

    private function attachment_item($id) {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE id = %d', self::table_name(), absint($id)));
    }

    private function attachment_legacy_fingerprint($entry) { return hash('sha256', wp_json_encode($entry)); }

    private function attachment_legacy_map_name($id, $entry) { return 'tcarm_attachment_legacy_' . absint($id) . '_' . $this->attachment_legacy_fingerprint($entry); }

    /** Includes historical fields removed from the current Form Builder configuration. */
    private function attachment_saved_entries($item) {
        $result = array();
        if (!$item) { return $result; }
        $data = json_decode($item->form_data_json ?? '', true);
        $columns = get_object_vars($item);
        unset($columns['form_data_json'], $columns['history_json']);
        $values = (is_array($data) ? $data : array()) + $columns;
        foreach ($values as $field => $value) {
            foreach ($this->attachment_entries($value) as $entry) {
                if (is_array($entry) && (isset($entry['upload_ref']) || isset($entry['file']) || isset($entry['url']))) { $result[] = array('field' => $field, 'entry' => $entry); }
            }
        }
        return $result;
    }

    private function attachment_record_belongs($ref, $record, $item) {
        foreach ($this->attachment_saved_entries($item) as $saved) {
            $entry = $saved['entry'];
            if (($entry['upload_ref'] ?? '') === $ref) { return true; }
            if (!isset($entry['upload_ref']) && TCARM_Attachment_Storage::read($this->attachment_legacy_map_name($item->id, $entry)) === $ref) { return true; }
        }
        return false;
    }

    public function handle_attachment_read() {
        if (!isset($_GET['tcarm_attachment'])) { return; }
        $this->applicant_access_headers();
        $method = isset($_SERVER['REQUEST_METHOD']) ? sanitize_key($_SERVER['REQUEST_METHOD']) : '';
        if (!in_array($method, array('get', 'head'), true)) { status_header(405); header('Allow: GET, HEAD'); exit; }
        $ref = is_string($_GET['tcarm_attachment']) ? sanitize_text_field(wp_unslash($_GET['tcarm_attachment'])) : '';
        $id = isset($_GET['application']) ? absint($_GET['application']) : 0;
        $this->attachment_application_id = $id;
        $flow = isset($_GET['flow']) && is_string($_GET['flow']) ? filter_var(wp_unslash($_GET['flow']), FILTER_VALIDATE_REGEXP, array('options' => array('regexp' => '/\A[a-f0-9]{64}\z/D', 'default' => ''))) : '';
        $this->attachment_flow = preg_match('/\A[a-f0-9]{64}\z/D', $flow) ? $flow : '';
        $admin = is_user_logged_in() && $this->current_user_can_manage_tcarm();
        if ($admin) { $this->attachment_actor = 'admin:' . get_current_user_id(); }
        $record = $this->attachment_record($ref);
        $item = $id ? $this->attachment_item($id) : null;
        $allowed = false; $metadata = null;
        if ($record && $record['state'] === 'committed') {
            $allowed = $item && (int) $record['application_id'] === $id && $this->attachment_record_belongs($ref, $record, $item) && ($admin || (empty($item->deleted_at) && $this->applicant_has_access($item))) && !TCARM_Attachment_Storage::read('tcarm_attachment_delete_' . $id);
            if ($allowed) { $metadata = $record['version'] === 2 ? $this->encrypted_attachment_metadata($record, $ref) : $this->attachment_file_metadata($record['relative'], $record['name'], $record['digest']); }
        } elseif ($record && $record['state'] === 'pending') {
            $owner = $this->attachment_owner();
            $allowed = $record['expires'] > time() && $record['target_application_id'] === $id && $owner !== '' && hash_equals($record['owner'], $owner) && (!$id || ($item && empty($item->deleted_at) && ($admin || $this->applicant_has_access($item))));
            if (!$allowed && $admin) {
                $this->attachment_actor = 'applicant'; $owner = $this->attachment_owner();
                $allowed = $record['expires'] > time() && $record['target_application_id'] === $id && $owner !== '' && hash_equals($record['owner'], $owner);
            }
            if ($allowed) { $metadata = $record['version'] === 2 ? $this->encrypted_attachment_metadata($record, $ref) : $this->attachment_file_metadata($record['relative'], $record['name'], $record['digest']); }
        } elseif ($ref === 'legacy' && $item && ($admin || (empty($item->deleted_at) && $this->applicant_has_access($item))) && !TCARM_Attachment_Storage::read('tcarm_attachment_delete_' . $id)) {
            $fingerprint = isset($_GET['legacy']) && is_string($_GET['legacy']) ? filter_var(wp_unslash($_GET['legacy']), FILTER_VALIDATE_REGEXP, array('options' => array('regexp' => '/\A[a-f0-9]{64}\z/D', 'default' => ''))) : '';
            foreach ($this->attachment_saved_entries($item) as $saved) {
                if ($this->attachment_legacy_fingerprint($saved['entry']) === $fingerprint) { $metadata = $this->resolve_legacy_attachment($saved['entry'], $saved['field']); break; }
            }
        }
        $this->attachment_actor = '';
        if (!$metadata) { status_header(403); exit; }
        if (!$record && !empty($metadata['upload_ref'])) { $record = $this->attachment_record($metadata['upload_ref']); }
        $range = isset($_SERVER['HTTP_RANGE']) && is_string($_SERVER['HTTP_RANGE']) && !isset($_SERVER['HTTP_IF_RANGE']) ? $_SERVER['HTTP_RANGE'] : null;
        try {
            if ($record && $record['version'] === 2) {
                $key = TCARM_Attachment_Storage::key();
                if (!$key || $key['key_id'] !== $record['key_id']) { throw new RuntimeException('Attachment key unavailable.'); }
                TCARM_Attachment_Crypto::respond($metadata['file'], $key['key'], $metadata + array('blob' => $record['blob']), $range, strtoupper($method));
            } else {
                // Transitional legacy reads are authorized too. Public originals still require migration.
                $input = fopen($metadata['file'], 'rb');
                if (!$input || !flock($input, LOCK_SH)) { throw new RuntimeException('Attachment unavailable.'); }
                try {
                    if (!hash_equals($metadata['digest'], hash_file('sha256', $metadata['file']))) { throw new RuntimeException('Attachment changed.'); }
                    TCARM_Attachment_Crypto::headers($metadata, $range, strtoupper($method), $status, $start, $end);
                    if ($method !== 'head' && $status !== 416) {
                        fseek($input, $start); $left = $end - $start + 1;
                        $output = fopen('php://output', 'wb');
                        try { while ($left > 0) { $chunk = fread($input, min(65536, $left)); if ($chunk === false || $chunk === '') { break; } TCARM_Attachment_Crypto::write_all($output, $chunk); $left -= strlen($chunk); } }
                        finally { fclose($output); }
                    }
                } finally { fclose($input); }
            }
        } catch (Throwable $error) { if (!headers_sent()) { status_header(503); header('Content-Length: 0'); } }
        exit;
    }

    private function attachment_lock_application($id) {
        if (!TCARM_Attachment_Storage::enter_lifecycle()) { return false; }
        if (!$id) { return true; }
        if (TCARM_Attachment_Storage::read('tcarm_attachment_delete_' . absint($id))) { return false; }
        if ($this->attachment_lock_id === absint($id) && TCARM_Attachment_Storage::owns($this->attachment_write_lock)) { return true; }
        TCARM_Attachment_Storage::unlock($this->attachment_write_lock);
        $this->attachment_write_lock = TCARM_Attachment_Storage::lock('application:' . absint($id));
        if (!$this->attachment_write_lock) { return false; }
        $this->attachment_lock_id = absint($id);
        $lock = $this->attachment_write_lock;
        register_shutdown_function(static function () use ($lock) { TCARM_Attachment_Storage::unlock($lock); });
        return true;
    }
}
