<?php
if (!defined('ABSPATH')) { exit; }

/** Non-autoload, database-CAS state shared by runtime and uninstall recovery. */
final class TCARM_Attachment_Storage {
    const KEY = 'tcarm_attachment_master_key';
    const GUARD = 'tcarm_attachment_key_id';
    private static $lifecycle_handle = null;
    private static $lifecycle_exclusive = false;

    /** Shared writers, exclusive uninstall. Process death releases the gate automatically. */
    public static function enter_lifecycle($exclusive = false) {
        if (is_resource(self::$lifecycle_handle)) { return !$exclusive || self::$lifecycle_exclusive; }
        $path = self::path('locks/' . hash('sha256', 'storage-lifecycle') . '.lock');
        if (!$path || !wp_mkdir_p(dirname($path)) || !self::path('locks/' . hash('sha256', 'storage-lifecycle') . '.lock')) { return false; }
        $handle = fopen($path, 'c+b');
        if (!$handle) { return false; }
        if (!flock($handle, ($exclusive ? LOCK_EX : LOCK_SH) | LOCK_NB)) { fclose($handle); return false; }
        self::$lifecycle_handle = $handle;
        self::$lifecycle_exclusive = $exclusive;
        return true;
    }

    public static function read($name) {
        global $wpdb;
        return $wpdb->get_var($wpdb->prepare('SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, $name));
    }

    public static function forget($name) {
        wp_cache_delete($name, 'options');
        wp_cache_delete('notoptions', 'options');
    }

    public static function cas($name, $old, $value) {
        global $wpdb;
        $changed = $wpdb->query($wpdb->prepare('UPDATE %i SET option_value = %s WHERE option_name = %s AND BINARY option_value = %s', $wpdb->options, $value, $name, $old));
        self::forget($name);
        return $changed === 1;
    }

    public static function rows($prefix, $after = '', $limit = 100) {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare('SELECT option_name, option_value FROM %i WHERE option_name LIKE %s AND option_name > %s ORDER BY option_name LIMIT %d', $wpdb->options, $wpdb->esc_like($prefix) . '%', $after, min(1000, max(1, $limit))));
    }

    public static function lock($scope) {
        $name = 'tcarm_attachment_lock_' . hash('sha256', $scope);
        // OS releases this gate on worker death. A timed-out lease can never be
        // stolen while its old worker still performs file or database work.
        $path = self::path('locks/' . hash('sha256', $scope) . '.lock');
        if (!$path || !wp_mkdir_p(dirname($path)) || !self::path('locks/' . hash('sha256', $scope) . '.lock')) { return null; }
        $handle = fopen($path, 'c+b');
        if (!$handle) { return null; }
        if (!flock($handle, LOCK_EX | LOCK_NB)) { fclose($handle); return null; }
        $value = wp_json_encode(array('token' => bin2hex(random_bytes(32)), 'expires' => time() + 300));
        $old = self::read($name);
        if ($old === null) {
            if (add_option($name, $value, '', false)) { return array($name, $value, $handle); }
        } else {
            if (self::cas($name, $old, $value)) { return array($name, $value, $handle); }
        }
        fclose($handle);
        return null;
    }

    public static function owns($lock) {
        if (!$lock || !isset($lock[2]) || !is_resource($lock[2]) || self::read($lock[0]) !== $lock[1]) { return false; }
        $lease = json_decode($lock[1], true);
        return is_array($lease) && $lease['expires'] > time();
    }

    public static function unlock($lock) {
        global $wpdb;
        if (!$lock) { return; }
        $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE option_name = %s AND BINARY option_value = %s', $wpdb->options, $lock[0], $lock[1]));
        self::forget($lock[0]);
        if (isset($lock[2]) && is_resource($lock[2])) { fclose($lock[2]); }
    }

    public static function path($relative) {
        if (!is_string($relative) || !preg_match('#\A(?:locks/[a-f0-9]{64}\.lock|encrypted/[a-f0-9]{2}/[a-f0-9]{64}\.tcenc(?:\.part)?|[0-9]{4}/[0-9]{2}/(?:pending/[a-f0-9]{64}|application-[1-9][0-9]*)/[^/\\\\\x00]+)\z#D', $relative)) { return ''; }
        $uploads = wp_upload_dir();
        $base = realpath($uploads['basedir']);
        if (!$base || !empty($uploads['error'])) { return ''; }
        $path = rtrim($uploads['basedir'], '/');
        foreach (explode('/', 'tcarm-applications/' . $relative) as $part) {
            if ($part === '.' || $part === '..' || $part === '') { return ''; }
            $path .= '/' . $part;
            if (is_link($path)) { return ''; }
            if (file_exists($path)) {
                $real = realpath($path);
                if (!$real || strpos(wp_normalize_path($real), trailingslashit(wp_normalize_path($base))) !== 0) { return ''; }
            }
        }
        return $path;
    }

    public static function ciphertext_exists() {
        if (self::rows('tcarm_attachment_job_', '', 1) || self::rows('tcarm_attachment_legacy_', '', 1)) { return true; }
        $after = '';
        do {
            $rows = self::rows('tcarm_upload_record_', $after, 200);
            foreach ($rows as $row) {
                $after = $row->option_name;
                $record = json_decode($row->option_value, true);
                if (is_array($record) && ($record['version'] ?? 0) === 2) { return true; }
            }
        } while (count($rows) === 200);
        return self::remaining_ciphertext();
    }

    public static function remaining_ciphertext() {
        $uploads = wp_upload_dir();
        // Inventory only: an unindexed file is never sufficient proof of ownership for deletion.
        foreach (glob(trailingslashit($uploads['basedir']) . 'tcarm-applications/encrypted/*', GLOB_ONLYDIR) ?: array() as $dir) {
            if (is_link($dir) || glob($dir . '/*.tcenc*')) { return true; }
        }
        return false;
    }

    public static function key($create = false) {
        if ($create && (!TCARM_Attachment_Crypto::available() || !self::enter_lifecycle())) { return null; }
        $raw = self::read(self::KEY);
        if ($raw !== null) {
            $key = self::decode_key($raw);
            if ($key && self::read(self::GUARD) === null && !add_option(self::GUARD, $key['key_id'], '', false) && self::read(self::GUARD) !== $key['key_id']) { return null; }
            return $key;
        }
        if (!$create || !TCARM_Attachment_Crypto::available() || self::read(self::GUARD) !== null || self::ciphertext_exists()) { return null; }
        $lock = self::lock('key-initialization');
        if (!$lock) { return null; }
        try {
            $raw = self::read(self::KEY);
            if ($raw !== null) { return self::decode_key($raw); }
            if (self::read(self::GUARD) !== null || self::ciphertext_exists()) { return null; }
            $key = sodium_crypto_secretstream_xchacha20poly1305_keygen();
            $value = wp_json_encode(array('version' => 1, 'key_id' => hash('sha256', $key), 'key' => base64_encode($key)));
            if (!add_option(self::KEY, $value, '', false)) { return self::decode_key(self::read(self::KEY)); }
            if (!add_option(self::GUARD, hash('sha256', $key), '', false) && self::read(self::GUARD) !== hash('sha256', $key)) { return null; }
            return self::decode_key($value);
        } finally { self::unlock($lock); }
    }

    public static function decode_key($raw) {
        $data = is_string($raw) ? json_decode($raw, true) : null;
        $key = is_array($data) && is_string($data['key'] ?? null) ? base64_decode($data['key'], true) : false;
        if (!is_string($key) || strlen($key) !== 32 || ($data['version'] ?? null) !== 1 || !is_string($data['key_id'] ?? null) || !hash_equals(hash('sha256', $key), $data['key_id'])) { return null; }
        $guard = self::read(self::GUARD);
        if ($guard !== null && !hash_equals($guard, $data['key_id'])) { return null; }
        return array('key' => $key, 'key_id' => $data['key_id']);
    }

    public static function job($data) {
        $name = 'tcarm_attachment_job_' . bin2hex(random_bytes(32));
        $data['created'] = time();
        $data['attempts'] = 0;
        return add_option($name, wp_json_encode($data), '', false) ? $name : '';
    }

    public static function shared_file($path) {
        global $wpdb;
        $uploads = wp_upload_dir();
        $relative = strpos($path, trailingslashit($uploads['basedir'])) === 0 ? substr($path, strlen(trailingslashit($uploads['basedir']))) : '';
        if ($relative === '') { return true; }
        $media = $wpdb->get_var($wpdb->prepare('SELECT post_id FROM %i WHERE meta_key = %s AND meta_value = %s LIMIT 1', $wpdb->postmeta, '_wp_attached_file', $relative));
        if ($wpdb->last_error !== '' || $media) { return true; }
        $media_ids = $wpdb->get_col($wpdb->prepare('SELECT post_id FROM %i WHERE meta_key = %s AND meta_value LIKE %s', $wpdb->postmeta, '_wp_attached_file', $wpdb->esc_like(trailingslashit(dirname($relative))) . '%'));
        if ($wpdb->last_error !== '' || !is_array($media_ids)) { return true; }
        foreach ($media_ids as $media_id) {
            $media = wp_get_attachment_metadata(absint($media_id));
            if ($wpdb->last_error !== '') { return true; }
            if (!is_array($media) || !isset($media['file'])) { continue; }
            $directory = trailingslashit(dirname($media['file']));
            if (isset($media['original_image']) && $directory . $media['original_image'] === $relative) { return true; }
            foreach (($media['sizes'] ?? array()) as $size) { if (isset($size['file']) && $directory . $size['file'] === $relative) { return true; } }
        }
        $settings = get_option('tcarm_settings', array());
        if ($wpdb->last_error !== '') { return true; }
        foreach (($settings['download_files'] ?? array()) as $file) {
            if (!is_array($file)) { continue; }
            foreach (array('file_url', 'url', 'file') as $key) {
                if (isset($file[$key]) && ($file[$key] === $path || $file[$key] === trailingslashit($uploads['baseurl']) . $relative)) { return true; }
                $url_path = isset($file[$key]) && is_string($file[$key]) ? wp_parse_url($file[$key], PHP_URL_PATH) : '';
                if (is_string($url_path) && substr(rawurldecode($url_path), -strlen('/' . $relative)) === '/' . $relative) { return true; }
            }
            if (!empty($file['attachment_id']) && get_attached_file(absint($file['attachment_id'])) === $path) { return true; }
        }
        return false;
    }

    public static function remove_file($relative, $digest = '') {
        $path = self::path($relative);
        if ($path === '') { return false; }
        if (!file_exists($path)) { return true; }
        if (!is_file($path) || self::shared_file($path) || ($digest !== '' && !hash_equals($digest, (string) hash_file('sha256', $path)))) { return false; }
        $handle = fopen($path, 'rb');
        if (!$handle) { return false; }
        try {
            if (!flock($handle, LOCK_EX | LOCK_NB)) { return false; }
            wp_delete_file($path);
            clearstatcache(true, $path);
            return !file_exists($path);
        } finally { fclose($handle); }
    }
}
