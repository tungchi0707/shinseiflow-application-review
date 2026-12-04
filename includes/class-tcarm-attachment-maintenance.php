<?php
if (!defined('ABSPATH')) { exit; }

/** Bounded, restartable maintenance. Files are never inferred from submitted paths. */
trait TCARM_Attachment_Maintenance_Trait {
    /** Null means unknown, never permission to retire or unlink an attachment. */
    private function attachment_referencing_items($ref, $record = null) {
        global $wpdb;
        if ($this->attachment_option_name($ref) === '') { return null; }
        $rows = $wpdb->get_results($wpdb->prepare('SELECT * FROM %i WHERE form_data_json LIKE %s LIMIT 2', self::table_name(), '%' . $wpdb->esc_like($ref) . '%'));
        if ($wpdb->last_error !== '' || !is_array($rows) || count($rows) >= 2) { return null; }
        $items = array();
        foreach ($rows as $item) {
            $belongs = $this->attachment_checked_belongs($ref, $item);
            if ($belongs === null) { return null; }
            if ($belongs) { $items[(int) $item->id] = $item; }
        }
        $maps = $wpdb->get_results($wpdb->prepare('SELECT option_name FROM %i WHERE option_name LIKE %s AND BINARY option_value = %s LIMIT 2', $wpdb->options, $wpdb->esc_like('tcarm_attachment_legacy_') . '%', $ref));
        if ($wpdb->last_error !== '' || !is_array($maps) || count($maps) >= 2) { return null; }
        $ids = array();
        foreach ($maps as $map) {
            if (!preg_match('/\Atcarm_attachment_legacy_([1-9][0-9]*)_[a-f0-9]{64}\z/D', $map->option_name, $match)) { return null; }
            $ids[] = (int) $match[1];
        }
        if (is_array($record) && !empty($record['application_id'])) { $ids[] = (int) $record['application_id']; }
        foreach (array_unique($ids) as $id) {
            $item = $this->attachment_item($id);
            if ($wpdb->last_error !== '') { return null; }
            if (!$item) { if ($maps) { return null; } continue; }
            $belongs = $this->attachment_checked_belongs($ref, $item);
            if ($belongs === null || (!$belongs && ($record['state'] ?? '') === 'committed')) { return null; }
            if ($belongs) { $items[$id] = $item; }
        }
        if (is_array($record)) {
            foreach ($items as $item) {
                $meta = $this->submission_metadata($item, false);
                if ($meta && $meta['owner'] !== ($record['owner'] ?? '')) { return null; }
                foreach ($this->attachment_saved_entries($item) as $saved) {
                    if (($saved['entry']['upload_ref'] ?? '') === $ref && $saved['field'] !== ($record['field'] ?? '')) { return null; }
                }
            }
        }
        return count($items) > 1 ? null : array_values($items);
    }

    private function attachment_checked_belongs($ref, $item) {
        global $wpdb;
        if (!$item) { return false; }
        if (!empty($item->form_data_json)) {
            $data = json_decode($item->form_data_json, true);
            if (json_last_error() !== JSON_ERROR_NONE || !is_array($data)) { return null; }
        }
        foreach ($this->attachment_saved_entries($item) as $saved) {
            if (isset($saved['entry']['upload_ref'])) {
                if ($saved['entry']['upload_ref'] === $ref) { return true; }
                continue;
            }
            $mapped = TCARM_Attachment_Storage::read($this->attachment_legacy_map_name($item->id, $saved['entry']));
            if ($wpdb->last_error !== '') { return null; }
            if ($mapped === $ref) { return true; }
        }
        return false;
    }

    private function attachment_records_for_application($id) {
        global $wpdb;
        $records = array(); $after = '';
        do {
            $rows = TCARM_Attachment_Storage::rows('tcarm_upload_record_', $after, 200);
            if ($wpdb->last_error !== '' || !is_array($rows)) { return null; }
            foreach ($rows as $row) {
                if (!is_object($row) || !isset($row->option_name, $row->option_value) || !is_string($row->option_name) || !is_string($row->option_value) || strcmp($row->option_name, $after) <= 0) { return null; }
                $after = $row->option_name;
                $record = json_decode($row->option_value, true);
                if (!is_array($record)) { return null; }
                if (is_array($record) && ((int) ($record['application_id'] ?? 0) === $id || (int) ($record['target_application_id'] ?? 0) === $id)) { $records[$row->option_name] = $record; }
            }
        } while (count($rows) === 200);
        return $records;
    }

    private function attachment_cleanup_descriptor($record) {
        $path = TCARM_Attachment_Storage::path($record['relative']);
        if (!$path) { return null; }
        if (!file_exists($path)) { return array('relative' => $record['relative'], 'digest' => ''); }
        if (TCARM_Attachment_Storage::shared_file($path)) { return null; }
        if ($record['version'] === 1 && !$this->attachment_file_metadata($record['relative'], $record['name'], $record['digest'])) { return null; }
        $digest = hash_file('sha256', $path);
        return is_string($digest) ? array('relative' => $record['relative'], 'digest' => $digest) : null;
    }

    private function queue_attachment_record_cleanup($ref, $record) {
        $descriptor = $this->attachment_cleanup_descriptor($record);
        if (!$descriptor) { return false; }
        return TCARM_Attachment_Storage::job(array('kind' => 'record', 'ref' => $ref, 'files' => array($descriptor))) !== '';
    }

    /** Durable tombstone is saved BEFORE the database row may be removed. */
    private function prepare_attachment_application_delete($id, $uninstall = false) {
        global $wpdb;
        if (!$this->attachment_lock_application($id)) { return false; }
        $item = $this->attachment_item($id);
        if ($wpdb->last_error !== '' || !$item || (!$uninstall && empty($item->deleted_at))) { return false; }
        $this->attachment_application_id = $id;
        $files = array(); $names = array();
        $records = $this->attachment_records_for_application($id);
        if ($records === null) { return false; }
        foreach ($records as $name => $record) {
            $descriptor = $this->attachment_cleanup_descriptor($record);
            if (!$descriptor) { return false; }
            $files[$descriptor['relative']] = $descriptor;
            $names[] = $name;
        }
        foreach ($this->attachment_saved_entries($item) as $saved) {
            if (isset($saved['entry']['upload_ref'])) {
                $ref = $saved['entry']['upload_ref']; $record = $this->attachment_record($ref);
                if ($wpdb->last_error !== '' || !$record || ($record['application_id'] && $record['application_id'] !== $id) || ($record['target_application_id'] && $record['target_application_id'] !== $id)) { return false; }
                $descriptor = $this->attachment_cleanup_descriptor($record);
                if (!$descriptor) { return false; }
                $files[$descriptor['relative']] = $descriptor;
                $names[] = $this->attachment_option_name($ref);
                continue;
            }
            $metadata = $this->resolve_legacy_attachment($saved['entry'], $saved['field']);
            if ($wpdb->last_error !== '') { return false; }
            if (!$metadata) {
                // Unknown historical local paths require review; never discard their only owner.
                $uploads = wp_upload_dir();
                $prefix = trailingslashit($uploads['basedir']) . 'tcarm-applications/';
                if (!empty($saved['entry']['file']) && is_string($saved['entry']['file']) && strpos($saved['entry']['file'], $prefix) === 0) {
                    $safe = TCARM_Attachment_Storage::path(substr($saved['entry']['file'], strlen($prefix)));
                    if (!$safe || file_exists($safe)) { return false; }
                }
                continue;
            }
            $uploads = wp_upload_dir();
            $relative = substr($metadata['file'], strlen(trailingslashit($uploads['basedir']) . 'tcarm-applications/'));
            if (!TCARM_Attachment_Storage::path($relative) || TCARM_Attachment_Storage::shared_file($metadata['file'])) { return false; }
            $files[$relative] = array('relative' => $relative, 'digest' => hash_file('sha256', $metadata['file']));
        }
        // Migration may have switched records but still own an original awaiting unlink.
        $after = '';
        do {
            $rows = TCARM_Attachment_Storage::rows('tcarm_attachment_job_', $after, 200);
            if ($wpdb->last_error !== '' || !is_array($rows)) { return false; }
            foreach ($rows as $row) {
                if (!is_object($row) || !isset($row->option_name, $row->option_value) || !is_string($row->option_name) || !is_string($row->option_value) || strcmp($row->option_name, $after) <= 0) { return false; }
                $after = $row->option_name; $job = json_decode($row->option_value, true);
                if (!is_array($job)) { return false; }
                if (($job['application_id'] ?? 0) === $id && ($job['kind'] ?? '') === 'plaintext') {
                    if (!isset($job['files']) || !is_array($job['files'])) { return false; }
                    foreach ($job['files'] as $file) { $files[$file['relative']] = $file; }
                    $names[] = $row->option_name;
                }
            }
        } while (count($rows) === 200);
        if (!TCARM_Attachment_Storage::owns($this->attachment_write_lock)) { return false; }
        return add_option('tcarm_attachment_delete_' . $id, wp_json_encode(array('application_id' => $id, 'files' => array_values($files), 'records' => $names, 'created' => time(), 'attempts' => 0)), '', false);
    }

    private function finish_attachment_application_delete($id) {
        global $wpdb;
        $item = $this->attachment_item($id);
        if ($wpdb->last_error !== '' || $item) { return false; }
        $name = 'tcarm_attachment_delete_' . $id;
        $raw = TCARM_Attachment_Storage::read($name);
        if ($wpdb->last_error !== '') { return false; }
        $job = is_string($raw) ? json_decode($raw, true) : null;
        if (!$job || !isset($job['files'], $job['records'])) { return false; }
        $failed = array();
        foreach ($job['files'] as $file) {
            if (!TCARM_Attachment_Storage::remove_file($file['relative'], $file['digest'])) { $failed[] = $file; }
        }
        if ($failed) {
            $job['files'] = $failed; $job['attempts']++;
            TCARM_Attachment_Storage::cas($name, $raw, wp_json_encode($job));
            return false;
        }
        foreach ($job['records'] as $record_name) { delete_option($record_name); $remaining = TCARM_Attachment_Storage::read($record_name); if ($wpdb->last_error !== '' || $remaining !== null) { return false; } }
        do {
            $aliases = TCARM_Attachment_Storage::rows('tcarm_attachment_legacy_' . $id . '_', '', 200);
            if ($wpdb->last_error !== '' || !is_array($aliases)) { return false; }
            foreach ($aliases as $row) { delete_option($row->option_name); $remaining = TCARM_Attachment_Storage::read($row->option_name); if ($wpdb->last_error !== '' || $remaining !== null) { return false; } }
        } while (count($aliases) === 200);
        delete_option($name);
        $remaining = TCARM_Attachment_Storage::read($name);
        return $wpdb->last_error === '' && $remaining === null;
    }

    private function delete_application_with_attachments($id) {
        global $wpdb;
        if (!$this->attachment_lock_application($id)) { return false; }
        $item = $this->attachment_item($id);
        if ($wpdb->last_error !== '' || !$item || empty($item->deleted_at) || $this->revoke_applicant_access($id) !== true) { return false; }
        if (!$this->prepare_attachment_application_delete($id)) { return false; }
        if (!TCARM_Attachment_Storage::owns($this->attachment_write_lock)) { return false; }
        $deleted = $wpdb->delete(self::table_name(), array('id' => $id), array('%d'));
        if (!$deleted) {
            // Keep the manifest for inspection; retry must explicitly resolve the row first.
            return false;
        }
        return $this->finish_attachment_application_delete($id);
    }

    /** Called only after the replacement's database write has succeeded. */
    private function cleanup_replaced_attachments($id) {
        $item = $this->attachment_item($id);
        if (!$item || !TCARM_Attachment_Storage::owns($this->attachment_write_lock)) { return; }
        $this->finalize_attachment_uploads($id);
        $records = $this->attachment_records_for_application($id);
        if ($records === null) { return; }
        foreach ($records as $name => $record) {
            if ($record['state'] !== 'committed') { continue; }
            $ref = $record['ref'] ?? '';
            if (!$ref) {
                // Old records do not store the reference. Find current references before retiring.
                foreach ($this->attachment_saved_entries($item) as $saved) {
                    $candidate = $saved['entry']['upload_ref'] ?? TCARM_Attachment_Storage::read($this->attachment_legacy_map_name($id, $saved['entry']));
                    if (is_string($candidate) && $this->attachment_option_name($candidate) === $name) { $ref = $candidate; break; }
                }
            }
            if ($ref && $this->attachment_record_belongs($ref, $record, $item)) { continue; }
            if ($this->attachment_has_unfinished_intent($ref, $name)) { continue; }
            $descriptor = $this->attachment_cleanup_descriptor($record);
            if (!$descriptor) { continue; }
            $job = TCARM_Attachment_Storage::job(array('kind' => 'retired', 'record_name' => $name, 'application_id' => $id, 'files' => array($descriptor)));
            if ($job) {
                $old = TCARM_Attachment_Storage::read($name); $record['state'] = 'expired';
                if (!TCARM_Attachment_Storage::cas($name, $old, wp_json_encode($record))) { delete_option($job); }
            }
        }
        // Historical metadata removed by a replacement is retained in a cleanup manifest.
        $old_item = clone $item; $old_item->form_data_json = $this->attachment_snapshot;
        foreach ($this->attachment_saved_entries($old_item) as $saved) {
            if (isset($saved['entry']['upload_ref'])) { continue; }
            $still_saved = false;
            foreach ($this->attachment_saved_entries($item) as $current) { if ($current['entry'] === $saved['entry']) { $still_saved = true; break; } }
            if ($still_saved) { continue; }
            $metadata = $this->legacy_metadata_from_saved_item($old_item, $saved['entry']);
            if ($metadata) {
                TCARM_Attachment_Storage::job(array('kind' => 'retired', 'application_id' => $id, 'files' => array(array('relative' => $metadata['relative'], 'digest' => $metadata['digest']))));
            }
        }
    }

    private function finalize_attachment_uploads($id) {
        $item = $this->attachment_item($id);
        foreach ($this->attachment_committed_refs as $ref => $record) {
            if ($item && $this->attachment_record_belongs($ref, $record, $item)) { delete_option('tcarm_upload_pending_' . sprintf('%012d', $record['expires']) . '_' . substr($ref, 4)); unset($this->attachment_committed_refs[$ref]); }
        }
    }

    private function recover_attachment_claim($ref, $record, $raw) {
        if ($record['state'] !== 'held') { return false; }
        $items = $this->attachment_referencing_items($ref, $record);
        if ($items === null) { return null; }
        if (!$items) { return false; }
        $item = $items[0]; $id = (int) $item->id;
        // New submissions may only resume through their verified receipt/claim manifest.
        // Expiry cleanup must not guess ownership or resurrect an expired v58 submission.
        if ($this->submission_metadata($item, false)) { return null; }
        if ($record['target_application_id'] && $record['target_application_id'] !== $id) { return null; }
        $lock = TCARM_Attachment_Storage::lock('application:' . $id);
        if (!$lock) { return null; }
        try {
            $current = $this->attachment_referencing_items($ref, $record);
            if ($current === null || count($current) !== 1 || (int) $current[0]->id !== $id) { return null; }
            $record['state'] = 'committed'; $record['application_id'] = $id; unset($record['claim']);
            return $this->attachment_cas($ref, $raw, $record) ? true : null;
        } finally { TCARM_Attachment_Storage::unlock($lock); }
    }

    private function prepare_attachment_replacement($item, $data) {
        foreach ($this->attachment_saved_entries($item) as $saved) {
            if (isset($saved['entry']['upload_ref']) || !array_key_exists($saved['field'], $data) || $data[$saved['field']] === $this->stored_attachment_value($item->id, $saved['field'])) { continue; }
            $metadata = $this->legacy_metadata_from_saved_item($item, $saved['entry']);
            if (!$metadata) { continue; }
            if (!TCARM_Attachment_Storage::job(array('kind' => 'replacement', 'application_id' => (int) $item->id, 'entry' => $saved['entry'], 'files' => array(array('relative' => $metadata['relative'], 'digest' => $metadata['digest']))))) { return false; }
        }
        return true;
    }

    private function legacy_metadata_from_saved_item($item, $entry) {
        $belongs = false;
        foreach ($this->attachment_saved_entries($item) as $saved) { if ($saved['entry'] === $entry) { $belongs = true; break; } }
        if (!$belongs) { return null; }
        $uploads = wp_upload_dir();
        $prefix = trailingslashit($uploads['basedir']) . 'tcarm-applications/';
        $file = isset($entry['file']) && is_string($entry['file']) ? $entry['file'] : '';
        $relative = strpos($file, $prefix) === 0 ? substr($file, strlen($prefix)) : '';
        if ($relative === '' && isset($entry['url']) && is_string($entry['url'])) {
            $url_prefix = trailingslashit($uploads['baseurl']) . 'tcarm-applications/';
            if (strpos($entry['url'], $url_prefix) === 0) { $relative = rawurldecode(substr($entry['url'], strlen($url_prefix))); }
        }
        if (!preg_match('#\A[0-9]{4}/[0-9]{2}/application-' . absint($item->id) . '/[^/]+\z#D', $relative)) { return null; }
        $name = $entry['original_name'] ?? ($entry['name'] ?? 'attachment');
        $metadata = $this->attachment_file_metadata($relative, is_string($name) ? $name : 'attachment');
        return $metadata ? $metadata + array('relative' => $relative) : null;
    }

    private function attachment_path_referenced($relative, $exclude = '') {
        global $wpdb;
        $after = '';
        do {
            $rows = TCARM_Attachment_Storage::rows('tcarm_upload_record_', $after, 200);
            if ($wpdb->last_error !== '' || !is_array($rows)) { return true; }
            foreach ($rows as $row) {
                $after = $row->option_name;
                $record = json_decode($row->option_value, true);
                if (!is_array($record)) { return true; }
                if ($row->option_name !== $exclude && is_array($record) && ($record['relative'] ?? '') === $relative && ($record['state'] ?? '') !== 'expired') { return true; }
            }
        } while (count($rows) === 200);
        // A different historical field can still use the same original file.
        if (preg_match('#\A[0-9]{4}/[0-9]{2}/application-([1-9][0-9]*)/#', $relative, $match)) {
            $item = $this->attachment_item((int) $match[1]);
            if ($wpdb->last_error !== '' || ($item && !is_array(json_decode($item->form_data_json ?? '', true)))) { return true; }
            foreach ($this->attachment_saved_entries($item) as $saved) {
                if (isset($saved['entry']['upload_ref'])) { continue; }
                $mapped = TCARM_Attachment_Storage::read($this->attachment_legacy_map_name($item->id, $saved['entry']));
                if ($wpdb->last_error !== '') { return true; }
                if ($mapped) { continue; }
                $metadata = $this->legacy_metadata_from_saved_item($item, $saved['entry']);
                if ($metadata && $metadata['relative'] === $relative) { return true; }
            }
        }
        return false;
    }

    private function attachment_has_unfinished_intent($ref = '', $record_name = '') {
        global $wpdb;
        if ($ref === '' && $record_name === '') { return false; }
        $after = '';
        do {
            $rows = TCARM_Attachment_Storage::rows('tcarm_attachment_intent_', $after, 200);
            if ($wpdb->last_error !== '' || !is_array($rows)) { return true; }
            foreach ($rows as $row) {
                $after = $row->option_name;
                if (($ref !== '' && $row->option_value === $ref) || ($record_name !== '' && $this->attachment_option_name($row->option_value) === $record_name)) { return true; }
            }
        } while (count($rows) === 200);
        return false;
    }

    public function run_attachment_cleanup_jobs($limit = 10) {
        global $wpdb;
        if (!TCARM_Attachment_Storage::enter_lifecycle()) { return; }
        $lock = TCARM_Attachment_Storage::lock('cleanup');
        if (!$lock) { return; }
        try {
            // Rotate the cursor so a repeatedly failing job cannot starve later work.
            $cursor = (string) get_option('tcarm_attachment_cleanup_cursor', '');
            $rows = TCARM_Attachment_Storage::rows('tcarm_attachment_job_', $cursor, $limit);
            if ($wpdb->last_error !== '' || !is_array($rows)) { return; }
            if (!$rows) { $cursor = ''; $rows = TCARM_Attachment_Storage::rows('tcarm_attachment_job_', '', $limit); }
            if ($wpdb->last_error !== '' || !is_array($rows)) { return; }
            foreach ($rows as $row) {
                $cursor = $row->option_name; $job = json_decode($row->option_value, true);
                if (!is_array($job)) { continue; }
                $app_lock = !empty($job['application_id']) ? TCARM_Attachment_Storage::lock('application:' . absint($job['application_id'])) : null;
                if (!empty($job['application_id']) && !$app_lock) { continue; }
                try {
                $ok = true;
                if (($job['kind'] ?? '') !== 'plaintext' && $this->attachment_has_unfinished_intent($job['ref'] ?? '', $job['record_name'] ?? '')) { continue; }
                $ref = $job['ref'] ?? '';
                if ($ref !== '') {
                    $record = $this->attachment_record($ref);
                    if ($wpdb->last_error !== '') { continue; }
                    $references = $this->attachment_referencing_items($ref, $record);
                    if ($references === null || ($references && ($job['kind'] ?? '') !== 'plaintext')) { continue; }
                }
                if (($job['kind'] ?? '') === 'write') {
                    if (($job['expires'] ?? PHP_INT_MAX) > time()) { continue; }
                    $record = $this->attachment_record($job['ref']);
                    if ($wpdb->last_error !== '') { continue; }
                    if ($record && $record['state'] !== 'expired') {
                        $index = 'tcarm_upload_pending_' . sprintf('%012d', $record['expires']) . '_' . substr($job['ref'], 4);
                        if (add_option($index, $job['ref'], '', false) || TCARM_Attachment_Storage::read($index) === $job['ref']) { delete_option($row->option_name); }
                        continue;
                    }
                    $job['files'] = array(array('relative' => $job['relative'] . '.part', 'digest' => ''), array('relative' => $job['relative'], 'digest' => ''));
                } elseif (($job['kind'] ?? '') === 'plaintext') {
                    $record = $this->attachment_record($job['ref']);
                    $key = TCARM_Attachment_Storage::key();
                    try {
                        $item = $this->attachment_item($job['application_id'] ?? 0);
                        if (!$record || $record['version'] !== 2 || $record['state'] !== 'committed' || !$key || !$item || (int) $record['application_id'] !== (int) $item->id || !$this->attachment_record_belongs($job['ref'], $record, $item)) { throw new RuntimeException('Migration incomplete.'); }
                        TCARM_Attachment_Crypto::verify(TCARM_Attachment_Storage::path($record['relative']), $key['key'], $record['blob'], $record['digest'], $record['size']);
                        if (!empty($job['intent'])) {
                            $intent = TCARM_Attachment_Storage::read($job['intent']);
                            $complete = $intent === null || $intent === $job['ref'];
                            foreach ($this->attachment_saved_entries($item) as $saved) {
                                if (isset($saved['entry']['upload_ref'])) { continue; }
                                if (TCARM_Attachment_Storage::read($this->attachment_legacy_map_name($item->id, $saved['entry'])) === $job['ref']) { continue; }
                                $old_file = $this->legacy_metadata_from_saved_item($item, $saved['entry']);
                                if (!$old_file || $old_file['relative'] === ($job['files'][0]['relative'] ?? '')) { $complete = false; }
                            }
                            if (!$complete) { $ok = false; }
                        }
                    } catch (Throwable $error) { $ok = false; }
                } elseif (($job['kind'] ?? '') === 'replacement') {
                    $item = $this->attachment_item($job['application_id']);
                    if ($wpdb->last_error !== '' || ($item && !is_array(json_decode($item->form_data_json ?? '', true)))) { continue; }
                    foreach ($this->attachment_saved_entries($item) as $saved) {
                        if ($saved['entry'] === $job['entry']) { delete_option($row->option_name); continue 2; }
                    }
                } elseif (($job['kind'] ?? '') === 'record') {
                    $record = $this->attachment_record($job['ref']);
                    if ($wpdb->last_error !== '') { continue; }
                    if ($record && $record['state'] !== 'expired') { $ok = false; }
                } elseif (($job['kind'] ?? '') === 'retired' && isset($job['record_name'])) {
                    $record = json_decode((string) TCARM_Attachment_Storage::read($job['record_name']), true);
                    if ($wpdb->last_error !== '' || !is_array($record)) { continue; }
                    if ($record && $record['state'] !== 'expired') { $ok = false; }
                    if (!empty($record['ref'])) {
                        $references = $this->attachment_referencing_items($record['ref'], $record);
                        if ($references === null || $references) { continue; }
                    } elseif (!empty($job['application_id'])) {
                        $item = $this->attachment_item($job['application_id']);
                        if ($wpdb->last_error !== '' || ($item && !is_array(json_decode($item->form_data_json ?? '', true)))) { continue; }
                        foreach ($this->attachment_saved_entries($item) as $saved) {
                            if (isset($saved['entry']['upload_ref']) && $this->attachment_option_name($saved['entry']['upload_ref']) === $job['record_name']) { $ok = false; }
                        }
                    }
                }
                foreach (($job['files'] ?? array()) as $file) {
                    $exclude = isset($job['ref']) ? $this->attachment_option_name($job['ref']) : ($job['record_name'] ?? '');
                    if (!$ok || $this->attachment_path_referenced($file['relative'], $exclude) || !TCARM_Attachment_Storage::remove_file($file['relative'], $file['digest'])) { $ok = false; }
                }
                if ($ok) {
                    if (($job['kind'] ?? '') === 'plaintext' && !empty($job['intent'])) { delete_option($job['intent']); $remaining = TCARM_Attachment_Storage::read($job['intent']); $ok = $wpdb->last_error === '' && $remaining === null; }
                    if (($job['kind'] ?? '') === 'record') { $name = $this->attachment_option_name($job['ref']); delete_option($name); $remaining = TCARM_Attachment_Storage::read($name); $ok = $ok && $wpdb->last_error === '' && $remaining === null; }
                    if (($job['kind'] ?? '') === 'retired' && isset($job['record_name'])) { delete_option($job['record_name']); $remaining = TCARM_Attachment_Storage::read($job['record_name']); $ok = $ok && $wpdb->last_error === '' && $remaining === null; }
                    if ($ok) { delete_option($row->option_name); }
                } else { $job['attempts'] = ($job['attempts'] ?? 0) + 1; TCARM_Attachment_Storage::cas($row->option_name, $row->option_value, wp_json_encode($job)); }
                } finally { TCARM_Attachment_Storage::unlock($app_lock); }
            }
            update_option('tcarm_attachment_cleanup_cursor', $cursor, false);
            foreach (TCARM_Attachment_Storage::rows('tcarm_attachment_delete_', '', $limit) as $row) {
                $job = json_decode($row->option_value, true);
                if (!is_array($job)) { continue; }
                $id = absint($job['application_id']); $app_lock = TCARM_Attachment_Storage::lock('application:' . $id);
                if (!$app_lock) { continue; }
                try {
                    $item = $this->attachment_item($id);
                    if ($wpdb->last_error !== '') { continue; }
                    if ($item) {
                        // The database delete failed. Retain files, allow an explicit retry.
                        delete_option($row->option_name);
                    } else { $this->finish_attachment_application_delete($id); }
                } finally { TCARM_Attachment_Storage::unlock($app_lock); }
            }
        } finally { TCARM_Attachment_Storage::unlock($lock); }
    }


    public function handle_attachment_maintenance() {
        if (!current_user_can('manage_options') || !is_ssl()) { wp_die(esc_html__('HTTPS and administrator permission are required.', 'shinseiflow-application-review')); }
        $is_post = isset($_SERVER['REQUEST_METHOD']) && is_string($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'POST';
        if (!$is_post) { status_header(405); header('Allow: POST'); exit; }
        check_admin_referer('tcarm_attachment_maintenance');
        $operation = isset($_POST['operation']) && is_string($_POST['operation']) ? sanitize_key(wp_unslash($_POST['operation'])) : '';
        if (!in_array($operation, array('backup', 'restore', 'retry'), true)) { wp_die(esc_html__('Unsupported attachment maintenance operation.', 'shinseiflow-application-review'), '', array('response' => 400)); }
        if (!TCARM_Attachment_Storage::enter_lifecycle()) { wp_die(esc_html__('Attachment maintenance is in progress. Please retry.', 'shinseiflow-application-review')); }
        $this->applicant_access_headers();
        if ($operation === 'backup') {
            $key = TCARM_Attachment_Storage::key();
            if (!$key) { wp_die(esc_html__('The attachment key is unavailable.', 'shinseiflow-application-review')); }
            header('Content-Type: application/json'); header('Content-Disposition: attachment; filename="shinseiflow-attachment-key.json"');
            wp_send_json(array('version' => 1, 'key_id' => $key['key_id'], 'key' => base64_encode($key['key'])));
        }
        if ($operation === 'restore') {
            $file = $_FILES['key_backup'] ?? array();
            $valid = ($file['error'] ?? -1) === UPLOAD_ERR_OK && is_uploaded_file($file['tmp_name'] ?? '') && filesize($file['tmp_name']) <= 8192;
            $raw = $valid ? file_get_contents($file['tmp_name']) : '';
            $key = TCARM_Attachment_Storage::decode_key($raw);
            $lock = TCARM_Attachment_Storage::lock('key-initialization');
            $valid = $key && $lock && TCARM_Attachment_Crypto::available();
            $after = ''; $found = false; $verified = false; $tried = 0;
            try {
                do {
                    $rows = $valid ? TCARM_Attachment_Storage::rows('tcarm_upload_record_', $after, 100) : array();
                    foreach ($rows as $row) {
                        $after = $row->option_name; $record = json_decode($row->option_value, true);
                        if (!is_array($record) || ($record['version'] ?? 0) !== 2) { continue; }
                        if (($record['key_id'] ?? '') !== $key['key_id']) { $valid = false; break; }
                        $path = TCARM_Attachment_Storage::path($record['relative']);
                        if (!$path || !is_file($path)) { continue; }
                        $found = true;
                        if (!$verified && $tried < 3) {
                            $tried++;
                            try { TCARM_Attachment_Crypto::verify($path, $key['key'], $record['blob'], $record['digest'], $record['size']); $verified = true; }
                            catch (Throwable $error) { /* A damaged sample must not overwrite the key. Try another sample. */ }
                        }
                    }
                } while ($valid && count($rows) === 100);
                if ($found && !$verified) { $valid = false; }
                // Ciphertext without trusted attachment records requires database recovery first.
                if (!$found && TCARM_Attachment_Storage::remaining_ciphertext()) { $valid = false; }
                if ($valid && !TCARM_Attachment_Storage::owns($lock)) { $valid = false; }
                if ($valid) {
                    $current = TCARM_Attachment_Storage::read(TCARM_Attachment_Storage::KEY);
                    $existing = TCARM_Attachment_Storage::decode_key($current);
                    if ($existing && $existing['key_id'] !== $key['key_id']) { throw new RuntimeException('An existing usable key cannot be replaced.'); }
                    $valid = $current === null ? add_option(TCARM_Attachment_Storage::KEY, $raw, '', false) : TCARM_Attachment_Storage::cas(TCARM_Attachment_Storage::KEY, $current, $raw);
                    if ($current === $raw) { $valid = true; }
                    if ($valid && TCARM_Attachment_Storage::read(TCARM_Attachment_Storage::GUARD) === null) { $valid = add_option(TCARM_Attachment_Storage::GUARD, $key['key_id'], '', false); }
                }
            } catch (Throwable $error) { $valid = false; }
            finally { TCARM_Attachment_Storage::unlock($lock); }
            if (!$valid) { wp_die(esc_html__('Key recovery failed. Existing files and recovery records were retained.', 'shinseiflow-application-review')); }
        } elseif ($operation === 'retry') { $this->cleanup_attachment_records(); }
        wp_safe_redirect(admin_url('admin.php?page=tcarm_privacy_settings')); exit;
    }

    private function render_attachment_security_card() {
        if (!current_user_can('manage_options')) { return; }
        $available = TCARM_Attachment_Crypto::available();
        $key = TCARM_Attachment_Storage::key();
        $http_protection = $this->initialize_attachment_http_protection();
        $cleanup_jobs = TCARM_Attachment_Storage::rows('tcarm_attachment_job_', '', 1000);
        $delete_jobs = TCARM_Attachment_Storage::rows('tcarm_attachment_delete_', '', 1000);
        $cleanup_unknown = !is_array($cleanup_jobs) || !is_array($delete_jobs);
        if (!$cleanup_unknown) { $cleanup_unknown = count($cleanup_jobs) === 1000 || count($delete_jobs) === 1000; }
        $cleanup_attention = $cleanup_unknown || $delete_jobs || TCARM_Attachment_Storage::read('tcarm_attachment_uninstall_incomplete');
        foreach (is_array($cleanup_jobs) ? $cleanup_jobs : array() as $row) {
            $job = json_decode($row->option_value, true);
            if (!is_array($job)) { $cleanup_unknown = true; $cleanup_attention = true; }
            elseif (!empty($job['attempts'])) { $cleanup_attention = true; }
        }
        $key_missing = !$key && TCARM_Attachment_Storage::read(TCARM_Attachment_Storage::KEY) === null && TCARM_Attachment_Storage::read(TCARM_Attachment_Storage::GUARD) === null;
        $status = __('Working Normally', 'shinseiflow-application-review');
        $status_class = 'tcarm-status-approved';
        if (!$available || (!$key && !$key_missing)) {
            $status = __('Unavailable', 'shinseiflow-application-review');
            $status_class = 'tcarm-status-rejected';
        } elseif (!$key || $cleanup_attention || $http_protection['status'] !== 'configured') {
            $status = __('Attention Required', 'shinseiflow-application-review');
            $status_class = 'tcarm-status-needs_more';
        }
        ?>
        <div class="tcarm-panel tcarm-card-panel tcarm-settings-card tcarm-admin-card tcarm-attachment-security-card">
            <div class="tcarm-panel-header">
                <h2><?php echo esc_html__('Attachment Protection Status', 'shinseiflow-application-review'); ?></h2>
                <span class="tcarm-status tcarm-attachment-protection-status <?php echo esc_attr($status_class); ?>"><?php echo esc_html($status); ?></span>
            </div>
            <div class="tcarm-settings-card-body">
                <p><strong><?php echo esc_html__('Attachment HTTP Direct Access', 'shinseiflow-application-review'); ?></strong><br>
                    <?php if ($http_protection['status'] === 'configured') : ?>
                        <?php echo esc_html__('Protection rules are configured. HTTP blocking has not been verified.', 'shinseiflow-application-review'); ?>
                    <?php else : ?>
                        <?php echo esc_html__('Attention required: attachment HTTP protection could not be configured safely.', 'shinseiflow-application-review'); ?>
                        <?php if ($http_protection['reason'] === 'rules') : ?>
                            <?php echo esc_html__('The configuration contains incomplete markers or potentially conflicting rules. Existing custom rules have not been overwritten.', 'shinseiflow-application-review'); ?>
                        <?php elseif ($http_protection['reason'] === 'path') : ?>
                            <?php echo esc_html__('The attachment directory or configuration file could not be verified as a safe local path.', 'shinseiflow-application-review'); ?>
                        <?php elseif ($http_protection['reason'] === 'changed') : ?>
                            <?php echo esc_html__('The configuration changed during the update. Review the custom rules and reload this page to retry.', 'shinseiflow-application-review'); ?>
                        <?php else : ?>
                            <?php echo esc_html__('The protection file could not be locked, written or verified. Check filesystem permissions and reload this page to retry.', 'shinseiflow-application-review'); ?>
                        <?php endif; ?>
                    <?php endif; ?>
                </p>
                <p class="description"><?php echo esc_html__('An administrator must verify anonymous HTTP GET, HEAD and Range requests are denied while authorized previews still work. Apache-compatible rules may be ignored by the server; Nginx and cached copies may require hosting-provider action. A successful file write is not a passed HTTP test.', 'shinseiflow-application-review'); ?></p>
                <?php if ($available && $key) : ?>
                    <p class="description"><?php echo esc_html__('Newly uploaded attachments are encrypted automatically. No additional setup is required.', 'shinseiflow-application-review'); ?></p>
                <?php elseif (!$available) : ?>
                    <p class="description"><?php echo esc_html__('Attachment encryption is unavailable on this server. New attachments are disabled; forms without attachments continue to work.', 'shinseiflow-application-review'); ?></p>
                <?php elseif ($key_missing) : ?>
                    <p class="description"><?php echo esc_html__('No encryption key is available yet. A key is created automatically on the first upload when safe to do so. If this site already has encrypted attachments, restore the original key backup.', 'shinseiflow-application-review'); ?></p>
                <?php else : ?>
                    <p class="description"><?php echo esc_html__('The encryption key is missing or cannot be used. Restore the original key backup to access existing encrypted attachments.', 'shinseiflow-application-review'); ?></p>
                <?php endif; ?>
                <?php if ($cleanup_attention) : ?>
                    <p class="description"><?php echo esc_html__('Attachment cleanup needs attention. Open Advanced Management to review or retry cleanup. Recovery records have been retained.', 'shinseiflow-application-review'); ?></p>
                <?php endif; ?>
                <div class="tcarm-attachment-key-backup">
                    <h3><?php echo esc_html__('Encryption Key Backup', 'shinseiflow-application-review'); ?></h3>
                    <p class="description"><?php echo esc_html__('Keep a secure backup of your encryption key for future site migration or recovery.', 'shinseiflow-application-review'); ?></p>
                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                        <input type="hidden" name="action" value="tcarm_attachment_maintenance"><input type="hidden" name="operation" value="backup">
                        <?php wp_nonce_field('tcarm_attachment_maintenance'); ?>
                        <button type="submit" class="button" <?php disabled(!is_ssl() || !$key); ?>><?php echo esc_html__('Download Key Backup', 'shinseiflow-application-review'); ?></button>
                    </form>
                </div>
                <details class="tcarm-attachment-security-advanced">
                    <summary><?php echo esc_html__('Advanced Management', 'shinseiflow-application-review'); ?></summary>
                    <div class="tcarm-attachment-security-advanced-body">
                        <?php if (!$available) : ?>
                            <p><?php echo esc_html__('Native Sodium is unavailable. New attachments are disabled; no plaintext fallback is used.', 'shinseiflow-application-review'); ?></p>
                        <?php endif; ?>
                        <?php if (!$key) : ?>
                            <p><?php echo esc_html__('The key cannot currently be used. Check the encryption environment and restore the original key if needed.', 'shinseiflow-application-review'); ?></p>
                        <?php endif; ?>
                        <?php if ($cleanup_attention) : ?>
                            <p><?php echo esc_html__('Cleanup only removes files whose ownership and safe removal can be confirmed. Unfinished historical conversions keep their files and recovery records when completion cannot be verified.', 'shinseiflow-application-review'); ?></p>
                            <?php if ($cleanup_unknown) : ?>
                                <p><?php echo esc_html__('The full cleanup status could not be confirmed. Review the server and database status if retrying does not resolve the warning.', 'shinseiflow-application-review'); ?></p>
                            <?php endif; ?>
                        <?php endif; ?>
                        <p><?php echo esc_html__('Existing attachments keep their original storage format. Older plaintext files may remain accessible through previously known public URLs or cached copies. New uploads do not convert them.', 'shinseiflow-application-review'); ?></p>
                        <p><?php echo esc_html__('Back up the key separately and securely together with your database and uploads. Losing the key makes encrypted attachments unrecoverable. Backups contain a secret; never share them publicly.', 'shinseiflow-application-review'); ?></p>
                        <form method="post" enctype="multipart/form-data" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                            <input type="hidden" name="action" value="tcarm_attachment_maintenance"><input type="hidden" name="operation" value="restore"><?php wp_nonce_field('tcarm_attachment_maintenance'); ?>
                            <label><?php echo esc_html__('Restore Encryption Key Backup', 'shinseiflow-application-review'); ?> <input type="file" name="key_backup" accept="application/json,.json" required></label>
                            <p><button type="submit" class="button" <?php disabled(!is_ssl()); ?>><?php echo esc_html__('Restore Key', 'shinseiflow-application-review'); ?></button></p>
                        </form>
                        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                            <input type="hidden" name="action" value="tcarm_attachment_maintenance"><input type="hidden" name="operation" value="retry">
                            <?php wp_nonce_field('tcarm_attachment_maintenance'); ?>
                            <p><button type="submit" class="button" <?php disabled(!is_ssl()); ?>><?php echo esc_html__('Retry Attachment Cleanup', 'shinseiflow-application-review'); ?></button></p>
                        </form>
                        <p class="description"><?php echo esc_html__('These operations require a secure HTTPS connection and administrator permission.', 'shinseiflow-application-review'); ?></p>
                    </div>
                </details>
            </div>
        </div>
        <?php
    }

    public function attachment_security_notices() {
        if (!$this->current_user_can_manage_tcarm()) { return; }
        if (!function_exists('get_current_screen') || !function_exists('get_plugin_page_hook')) { return; }
        $screen = get_current_screen();
        if (!$screen || !isset($screen->id) || !is_string($screen->id)) { return; }
        $is_tcarm_screen = false;
        foreach (array('tcarm_dashboard', 'tcarm_applications', 'tcarm_form_settings', 'tcarm_download_files_settings', 'tcarm_mail_settings', 'tcarm_security_settings', 'tcarm_settings', 'tcarm_translation_settings', 'tcarm_privacy_settings') as $page) {
            $page_hook = get_plugin_page_hook($page, 'tcarm_dashboard');
            if ($page_hook && $screen->id === $page_hook) { $is_tcarm_screen = true; break; }
        }
        if (!$is_tcarm_screen) { return; }
        $incomplete = TCARM_Attachment_Storage::rows('tcarm_attachment_delete_', '', 1) || TCARM_Attachment_Storage::read('tcarm_attachment_uninstall_incomplete');
        $missing = !TCARM_Attachment_Crypto::available() || (TCARM_Attachment_Storage::read(TCARM_Attachment_Storage::GUARD) !== null && !TCARM_Attachment_Storage::key());
        if (!$missing && !$incomplete) { return; }
        ?>
        <div class="notice notice-warning"><p><?php echo esc_html($missing ? __('Secure attachment storage is unavailable. Check Native Sodium and the attachment key.', 'shinseiflow-application-review') : __('Attachment cleanup is incomplete. Application rows may already be deleted; ownership manifests and the encryption key were retained. Review and retry cleanup in Privacy settings.', 'shinseiflow-application-review')); ?></p></div>
        <?php
    }

    /** Uninstall is allowed to retain recovery data instead of silently losing ownership. */
    public function cleanup_attachments_for_uninstall() {
        global $wpdb;
        if (!TCARM_Attachment_Storage::enter_lifecycle(true)) { return false; }
        $started = microtime(true);
        $uninstall_lock = TCARM_Attachment_Storage::lock('uninstall');
        if (!$uninstall_lock) { return false; }
        try {
            add_option('tcarm_attachment_uninstall_incomplete', '1', '', false);
            $after = 0;
            do {
                $items = $wpdb->get_results($wpdb->prepare('SELECT id FROM %i WHERE id > %d ORDER BY id LIMIT 20', self::table_name(), $after));
                if ($wpdb->last_error !== '' || !is_array($items)) { return false; }
                foreach ($items as $item) {
                    if (!is_object($item) || !isset($item->id) || (!is_int($item->id) && !is_string($item->id)) || !ctype_digit((string) $item->id) || (int) $item->id <= $after) { return false; }
                    $id = (int) $item->id; $after = $id;
                    $name = 'tcarm_attachment_delete_' . $id;
                    $job_raw = TCARM_Attachment_Storage::read($name);
                    if ($wpdb->last_error !== '') { return false; }
                    if ($job_raw === null && !$this->prepare_attachment_application_delete($id, true)) { return false; }
                    $job_raw = TCARM_Attachment_Storage::read($name);
                    if ($wpdb->last_error !== '' || !is_string($job_raw)) { return false; }
                    $job = json_decode($job_raw, true);
                    if (!is_array($job) || ($job['application_id'] ?? 0) !== $id || !isset($job['files'], $job['records']) || !is_array($job['files']) || !is_array($job['records'])) { return false; }
                    foreach ($job['files'] as $file) {
                        if (!is_array($file) || !isset($file['relative'], $file['digest']) || !is_string($file['relative']) || !is_string($file['digest']) || !TCARM_Attachment_Storage::remove_file($file['relative'], $file['digest'])) { return false; }
                    }
                    if (microtime(true) - $started > 20) { return false; }
                }
            } while (count($items) === 20);
            // Pending/orphan ciphertext and trusted .part files are also accounted for.
            $after_name = '';
            do {
                $rows = TCARM_Attachment_Storage::rows('tcarm_upload_record_', $after_name, 100);
                if ($wpdb->last_error !== '' || !is_array($rows)) { return false; }
                foreach ($rows as $row) {
                    if (!is_object($row) || !isset($row->option_name, $row->option_value) || !is_string($row->option_name) || !is_string($row->option_value) || strcmp($row->option_name, $after_name) <= 0) { return false; }
                    $after_name = $row->option_name; $record = json_decode($row->option_value, true);
                    if (!is_array($record) || !isset($record['version'], $record['relative'], $record['name'], $record['digest']) || !in_array($record['version'], array(1, 2), true) || !is_string($record['relative']) || !is_string($record['name']) || !is_string($record['digest'])) { return false; }
                    $file = $this->attachment_cleanup_descriptor($record);
                    if (!$file || !TCARM_Attachment_Storage::remove_file($file['relative'], $file['digest'])) { return false; }
                    if (microtime(true) - $started > 20) { return false; }
                }
            } while (count($rows) === 100);
            $after_name = '';
            do {
                $rows = TCARM_Attachment_Storage::rows('tcarm_attachment_job_', $after_name, 100);
                if ($wpdb->last_error !== '' || !is_array($rows)) { return false; }
                foreach ($rows as $row) {
                    if (!is_object($row) || !isset($row->option_name, $row->option_value) || !is_string($row->option_name) || !is_string($row->option_value) || strcmp($row->option_name, $after_name) <= 0) { return false; }
                    $after_name = $row->option_name; $job = json_decode($row->option_value, true);
                    if (!is_array($job)) { return false; }
                    if (($job['kind'] ?? '') === 'write') {
                        if (!isset($job['relative'], $job['expires']) || !is_string($job['relative']) || !is_int($job['expires'])) { return false; }
                        if (($job['expires'] ?? PHP_INT_MAX) > time()) { return false; }
                        $job['files'] = array(array('relative' => $job['relative'] . '.part', 'digest' => ''), array('relative' => $job['relative'], 'digest' => ''));
                    }
                    if (!isset($job['files']) || !is_array($job['files'])) { return false; }
                    foreach ($job['files'] as $file) {
                        if (!is_array($file) || !isset($file['relative'], $file['digest']) || !is_string($file['relative']) || !is_string($file['digest']) || !TCARM_Attachment_Storage::remove_file($file['relative'], $file['digest'])) { return false; }
                    }
                }
            } while (count($rows) === 100);
            if (TCARM_Attachment_Storage::remaining_ciphertext()) { return false; }
            return true;
        } catch (Throwable $error) { return false; }
        finally { TCARM_Attachment_Storage::unlock($uninstall_lock); }
    }
}
