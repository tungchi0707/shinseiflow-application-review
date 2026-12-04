<?php
if (!defined('ABSPATH')) { exit; }

/** Versioned, bounded-memory native Sodium container. Not an alternative cipher. */
final class TCARM_Attachment_Crypto {
    const MAGIC = 'SFV51E01';
    const CHUNK = 65536;
    const MAX = 52428800;

    public static function available() {
        if (!extension_loaded('sodium')) { return false; }
        foreach (array('init_push', 'push', 'init_pull', 'pull', 'keygen') as $suffix) {
            $name = 'sodium_crypto_secretstream_xchacha20poly1305_' . $suffix;
            if (!function_exists($name) || !(new ReflectionFunction($name))->isInternal()) { return false; }
        }
        return true;
    }

    private static function read_exact($stream, $length) {
        $bytes = '';
        while (strlen($bytes) < $length) {
            $piece = fread($stream, $length - strlen($bytes));
            if ($piece === false || $piece === '') { throw new RuntimeException('Attachment read failed.'); }
            $bytes .= $piece;
        }
        return $bytes;
    }

    private static function open($path, $mode) {
        set_error_handler(static function () { throw new RuntimeException('Attachment storage unavailable.'); }, E_WARNING);
        try { $stream = fopen($path, $mode); }
        finally { restore_error_handler(); }
        if (!$stream) { throw new RuntimeException('Attachment storage unavailable.'); }
        return $stream;
    }

    public static function write_all($stream, $bytes) {
        $offset = 0;
        while ($offset < strlen($bytes)) {
            set_error_handler(static function () { throw new RuntimeException('Attachment write failed.'); }, E_WARNING);
            try { $written = fwrite($stream, substr($bytes, $offset)); }
            finally { restore_error_handler(); }
            if (!$written) { throw new RuntimeException('Attachment write failed.'); }
            $offset += $written;
        }
    }

    public static function encrypt($source, $destination, $key, $blob) {
        if (!self::available() || strlen($key) !== 32 || !preg_match('/\A[a-f0-9]{64}\z/D', $blob)) { throw new RuntimeException('Attachment encryption unavailable.'); }
        $input = self::open($source, 'rb');
        if (!$input) { throw new RuntimeException('Attachment unavailable.'); }
        $output = null;
        $part = $destination . '.part';
        try {
            if (!flock($input, LOCK_SH)) { throw new RuntimeException('Attachment source lock failed.'); }
            $size = fstat($input)['size'];
            if ($size < 1 || $size > self::MAX || file_exists($destination)) { throw new RuntimeException('Attachment size or destination rejected.'); }
            $output = self::open($part, 'x+b');
            if (!$output) { throw new RuntimeException('Attachment storage unavailable.'); }
            list($state, $header) = sodium_crypto_secretstream_xchacha20poly1305_init_push($key);
            $manifest = wp_json_encode(array('version' => 1, 'chunk' => self::CHUNK, 'blob' => $blob, 'key_id' => hash('sha256', $key)));
            $aad = self::MAGIC . pack('N', strlen($manifest)) . $manifest;
            self::write_all($output, $aad . $header);
            $hash = hash_init('sha256');
            $count = 0;
            while ($count < $size) {
                $plain = self::read_exact($input, min(self::CHUNK, $size - $count));
                hash_update($hash, $plain);
                $count += strlen($plain);
                $tag = $count === $size ? SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL : SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE;
                self::write_all($output, sodium_crypto_secretstream_xchacha20poly1305_push($state, $plain, $aad, $tag));
            }
            if (!fflush($output) || (function_exists('fsync') && !fsync($output))) { throw new RuntimeException('Attachment flush failed.'); }
            fclose($output); $output = null;
            $digest = hash_final($hash);
            $verified = self::verify($part, $key, $blob, $digest, $size);
            if (!rename($part, $destination)) { throw new RuntimeException('Attachment publication failed.'); }
            return $verified + array('blob' => $blob, 'key_id' => hash('sha256', $key));
        } finally {
            fclose($input);
            if (is_resource($output)) { fclose($output); }
            // A durable write job owns .part and destination, including after process death.
        }
    }

    private static function scan($stream, $key, $blob, $emit = null, $start = 0, $end = PHP_INT_MAX) {
        if (!self::available() || strlen($key) !== 32 || !rewind($stream)) { throw new RuntimeException('Attachment decryption unavailable.'); }
        $magic = self::read_exact($stream, 8);
        $length_raw = self::read_exact($stream, 4);
        $length = unpack('N', $length_raw)[1];
        if ($magic !== self::MAGIC || $length < 1 || $length > 1024) { throw new RuntimeException('Attachment container rejected.'); }
        $manifest = self::read_exact($stream, $length);
        $data = json_decode($manifest, true);
        if (!is_array($data) || ($data['version'] ?? null) !== 1 || ($data['chunk'] ?? null) !== self::CHUNK || ($data['blob'] ?? null) !== $blob || ($data['key_id'] ?? '') !== hash('sha256', $key)) { throw new RuntimeException('Attachment binding rejected.'); }
        $header = self::read_exact($stream, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES);
        $state = sodium_crypto_secretstream_xchacha20poly1305_init_pull($header, $key);
        $aad = $magic . $length_raw . $manifest;
        $remaining = fstat($stream)['size'] - ftell($stream);
        $count = 0; $final = false; $hash = hash_init('sha256');
        while ($remaining > 0) {
            $take = min(self::CHUNK + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES, $remaining);
            if ($take <= SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES) { throw new RuntimeException('Truncated attachment.'); }
            $cipher = self::read_exact($stream, $take);
            $remaining -= $take;
            $decoded = sodium_crypto_secretstream_xchacha20poly1305_pull($state, $cipher, $aad);
            if ($decoded === false) { throw new RuntimeException('Attachment authentication failed.'); }
            list($plain, $tag) = $decoded;
            if (!in_array($tag, array(SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL), true)) { throw new RuntimeException('Attachment tag rejected.'); }
            $final = $tag === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL;
            if ($final && $remaining !== 0) { throw new RuntimeException('Trailing attachment content.'); }
            if ($emit && $count + strlen($plain) > $start && $count <= $end) {
                $from = max(0, $start - $count);
                $to = min(strlen($plain) - 1, $end - $count);
                if ($to >= $from) { call_user_func($emit, substr($plain, $from, $to - $from + 1)); }
            }
            hash_update($hash, $plain);
            $count += strlen($plain);
            if ($count > self::MAX) { throw new RuntimeException('Attachment size rejected.'); }
        }
        if (!$final || !$count) { throw new RuntimeException('Attachment final tag missing.'); }
        return array('size' => $count, 'digest' => hash_final($hash));
    }

    public static function verify($path, $key, $blob, $digest = '', $size = null) {
        $stream = self::open($path, 'rb');
        if (!$stream) { throw new RuntimeException('Attachment unavailable.'); }
        try {
            if (!flock($stream, LOCK_SH)) { throw new RuntimeException('Attachment lock failed.'); }
            $meta = self::scan($stream, $key, $blob);
            if (($digest !== '' && !hash_equals($digest, $meta['digest'])) || ($size !== null && $size !== $meta['size'])) { throw new RuntimeException('Attachment metadata rejected.'); }
            return $meta;
        } finally { fclose($stream); }
    }

    public static function range($range, $size, $method) {
        if ($method === 'HEAD' || !$range || strpos($range, ',') !== false) { return array(200, 0, $size - 1); }
        if (!preg_match('/\Abytes=([0-9]{0,15})-([0-9]{0,15})\z/D', $range, $m) || ($m[1] === '' && $m[2] === '')) { return array(416, 0, -1); }
        if ($m[1] === '') { return (int) $m[2] > 0 ? array(206, max(0, $size - (int) $m[2]), $size - 1) : array(416, 0, -1); }
        $start = (int) $m[1]; $end = $m[2] === '' ? $size - 1 : min((int) $m[2], $size - 1);
        return $start >= $size || $end < $start ? array(416, 0, -1) : array(206, $start, $end);
    }

    /** Authorization must be checked by the caller before opening this descriptor. */
    public static function respond($path, $key, $meta, $range, $method) {
        $stream = self::open($path, 'rb');
        if (!$stream) { throw new RuntimeException('Attachment unavailable.'); }
        try {
            if (!flock($stream, LOCK_SH)) { throw new RuntimeException('Attachment lock failed.'); }
            $before = fstat($stream);
            $verified = self::scan($stream, $key, $meta['blob']);
            if ($verified['size'] !== $meta['size'] || !hash_equals($meta['digest'], $verified['digest'])) { throw new RuntimeException('Attachment integrity rejected.'); }
            $after = fstat($stream);
            foreach (array('dev', 'ino', 'size', 'mtime', 'ctime') as $field) { if ($before[$field] !== $after[$field]) { throw new RuntimeException('Attachment changed.'); } }
            self::headers($meta, $range, $method, $status, $start, $end);
            if ($method !== 'HEAD' && $status !== 416) {
                $output = fopen('php://output', 'wb');
                try { self::scan($stream, $key, $meta['blob'], static function ($chunk) use ($output) { self::write_all($output, $chunk); }, $start, $end); }
                finally { fclose($output); }
            }
        } finally { fclose($stream); }
    }

    public static function headers($meta, $range, $method, &$status, &$start, &$end) {
        list($status, $start, $end) = self::range($range, $meta['size'], $method);
        status_header($status);
        header('Cache-Control: private, no-store, max-age=0');
        header('X-Content-Type-Options: nosniff');
        header('Accept-Ranges: bytes');
        if ($status === 416) { header('Content-Range: bytes */' . $meta['size']); header('Content-Length: 0'); return; }
        header('Content-Type: ' . $meta['type']);
        $name = sanitize_file_name($meta['name']);
        header('Content-Disposition: inline; filename="attachment.' . ($meta['type'] === 'application/pdf' ? 'pdf' : 'image') . '"; filename*=UTF-8\'\'' . rawurlencode($name));
        header('Content-Length: ' . ($end - $start + 1));
        if ($status === 206) { header('Content-Range: bytes ' . $start . '-' . $end . '/' . $meta['size']); }
    }
}
