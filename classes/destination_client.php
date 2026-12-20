<?php
// Send migration metadata and query the Destination receiver.

namespace local_coursemigrator_origin;

defined('MOODLE_INTERNAL') || die();

final class destination_client {
    public const RECEIVER = 'https://lmsarchive.siu.edu.in/local/coursemigrator/receive.php';
    private const STATUS = 'https://lmsarchive.siu.edu.in/local/coursemigrator/status.php';

    public static function submit(string $metadata): array {
        return self::post(self::RECEIVER, ['metadata' => $metadata], 1800);
    }

    public static function upload(string $path, string $filename, string $metadata): array {
        return self::post(self::RECEIVER, [
            'mbz' => new \CURLFile($path, 'application/octet-stream', $filename),
            'metadata' => $metadata,
        ], 1800, true);
    }

    public static function status(array $identity): array {
        return self::post(self::STATUS, $identity, 30)['response'];
    }

    private static function post(string $url, array $fields, int $timeout, bool $multipart = false): array {
        $token = trim(\core\encryption::decrypt((string)get_config('local_coursemigrator_origin', 'receivetoken')));
        if (trim($token) === '' || preg_match('/[\r\n]/', $token)) {
            throw new \RuntimeException(get_string('missingreceivetoken', 'local_coursemigrator_origin'));
        }

        $headers = ['X-Course-Migrator-Token: ' . $token];
        if (!$multipart) {
            $headers[] = 'Content-Type: application/x-www-form-urlencoded';
        }
        $curl = curl_init($url);
        try {
            curl_setopt_array($curl, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $multipart ? $fields : http_build_query($fields, '', '&', PHP_QUERY_RFC3986),
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => $timeout,
                CURLOPT_CONNECTTIMEOUT => min(60, $timeout),
            ]);
            $body = curl_exec($curl);
            $httpcode = curl_getinfo($curl, CURLINFO_HTTP_CODE);
            if ($body === false) {
                throw new \RuntimeException('Destination connection failed: ' . curl_error($curl));
            }
        } finally {
            curl_close($curl);
        }

        $response = json_decode($body, true);
        if (!is_array($response) || $httpcode < 200 || $httpcode >= 300
                || (array_key_exists('success', $response) && !$response['success'])) {
            $message = $response['message'] ?? $response['state'] ?? 'Invalid response';
            throw new \RuntimeException('Destination error (HTTP ' . $httpcode . '): ' . $message);
        }
        return ['response' => $response, 'httpcode' => $httpcode];
    }
}
