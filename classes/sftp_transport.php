<?php
// Stream migration files into the Destination SFTP inbox.

namespace local_coursemigrator_origin;

use phpseclib4\Crypt\PublicKeyLoader;
use phpseclib4\Net\SFTP;

defined('MOODLE_INTERNAL') || die();

final class sftp_transport {
    /** @var array Server-side SFTP settings. */
    private $config;

    public function __construct(array $config) {
        if (PHP_VERSION_ID < 80100 || PHP_INT_SIZE < 8) {
            throw new \RuntimeException('SFTP transfer requires 64-bit PHP 8.1 or later.');
        }
        foreach (['host', 'username', 'keypath', 'hostfingerprint', 'directory'] as $setting) {
            if (!isset($config[$setting]) || !is_string($config[$setting]) || trim($config[$setting]) === '') {
                throw new \RuntimeException('Missing Origin SFTP configuration: ' . $setting);
            }
        }
        if (!preg_match('~^SHA256:[A-Za-z0-9+/]{43}$~D', $config['hostfingerprint'])) {
            throw new \RuntimeException('Set the verified Destination SSH host key fingerprint in SHA256 format.');
        }
        if ($config['directory'][0] !== '/' || !is_file($config['keypath']) || !is_readable($config['keypath'])) {
            throw new \RuntimeException('Configure an absolute SFTP inbox and a readable private key file.');
        }
        $config['port'] = $config['port'] ?? 22;
        $config['timeout'] = $config['timeout'] ?? 3600;
        if (!is_int($config['port']) || $config['port'] < 1 || $config['port'] > 65535
                || !is_int($config['timeout']) || $config['timeout'] < 1) {
            throw new \RuntimeException('Configure a valid SFTP port and positive timeout in seconds.');
        }
        $this->config = $config;
    }

    /**
     * Send a local file and return the descriptor for the metadata POST.
     *
     * @param string $localfile Path to an immutable, readable file
     * @return array Transfer ID, size in bytes and lowercase SHA-256 digest
     */
    public function upload(string $localfile): array {
        require_once(__DIR__ . '/../thirdparty/phpseclib/vendor/autoload.php');

        if (!is_file($localfile) || !is_readable($localfile)) {
            throw new \RuntimeException('The local file for SFTP transfer is not readable.');
        }
        clearstatcache(true, $localfile);
        $size = filesize($localfile);
        $checksum = hash_file('sha256', $localfile);
        if ($size === false || $checksum === false) {
            throw new \RuntimeException('Could not calculate the local file size and SHA-256 checksum.');
        }

        $id = bin2hex(random_bytes(16));
        $remote = rtrim($this->config['directory'], '/') . '/' . $id;
        $stage = 'connect to Destination';
        $sftp = new SFTP($this->config['host'], $this->config['port'], 30);
        try {
            $this->authenticate($sftp, $stage);

            $stage = 'upload the staged file to ' . $this->config['directory'];
            $sftp->setTimeout($this->config['timeout']);
            $sftp->put($remote . '.part', $localfile, SFTP::SOURCE_LOCAL_FILE);

            $stage = 'verify the staged file size';
            $sftp->clearStatCache();
            $remotesize = $sftp->filesize($remote . '.part');
            if ($remotesize !== $size) {
                throw new \RuntimeException("Expected $size bytes, found $remotesize bytes.");
            }

            $stage = 'finalize the staged file';
            if (!$sftp->rename($remote . '.part', $remote . '.mbz')) {
                throw new \RuntimeException('Could not rename the staged backup.');
            }
        } catch (\Throwable $e) {
            if (str_starts_with($stage, 'upload') || $stage === 'verify the staged file size'
                    || $stage === 'finalize the staged file') {
                $detail = preg_replace('/[\x00-\x1f\x7f]/', ' ', $e->getMessage());
                throw new \RuntimeException('SFTP could not ' . $stage . ' (transfer ' . $id . '). '
                    . substr($detail, 0, 300), 0, $e);
            }
            throw new \RuntimeException('SFTP could not ' . $stage . ' (transfer ' . $id . ').', 0, $e);
        } finally {
            $sftp->disconnect();
        }

        return ['id' => $id, 'size' => $size, 'sha256' => $checksum];
    }

    private function authenticate(SFTP $sftp, string &$stage): void {
        if (!empty($this->config['hostkeyalgorithm'])) {
            $sftp->setPreferredAlgorithms(['hostkey' => [$this->config['hostkeyalgorithm']]]);
        }
        $stage = 'verify the Destination SSH host key';
        $key = $sftp->getServerPublicHostKey();
        $parts = is_string($key) ? preg_split('/\s+/', trim($key)) : [];
        $blob = base64_decode($parts[1] ?? '', true);
        if ($blob === false || $blob === '' || !hash_equals(
            $this->config['hostfingerprint'],
            'SHA256:' . rtrim(base64_encode(hash('sha256', $blob, true)), '=')
        )) {
            throw new \RuntimeException('SSH host key mismatch.');
        }

        $stage = 'authenticate with the Origin SSH key';
        $privatekey = file_get_contents($this->config['keypath']);
        if ($privatekey === false || !$sftp->login(
            $this->config['username'],
            PublicKeyLoader::loadPrivateKey($privatekey, $this->config['passphrase'] ?? false)
        )) {
            throw new \RuntimeException('SSH public-key authentication failed.');
        }
        unset($privatekey);
    }

    public function remove_completed(string $id): void {
        if (!preg_match('/\A[a-f0-9]{32}\z/', $id)) {
            throw new \InvalidArgumentException('Invalid completed transfer ID.');
        }
        require_once(__DIR__ . '/../thirdparty/phpseclib/vendor/autoload.php');
        $sftp = new SFTP($this->config['host'], $this->config['port'], 30);
        try {
            $stage = 'connect to Destination';
            $this->authenticate($sftp, $stage);
            $path = rtrim($this->config['directory'], '/') . '/' . $id . '.mbz';
            if ($sftp->file_exists($path) && !$sftp->delete($path, false)) {
                throw new \RuntimeException('Could not remove the staged backup.');
            }
        } finally {
            $sftp->disconnect();
        }
    }

    public static function cleanup_acknowledged(string $id, array $receipt): bool {
        if ($id === '' || ($receipt['transfer_id'] ?? null) !== $id || ($receipt['archive_retained'] ?? false) !== true) {
            return false;
        }
        try {
            (new self(migration_settings::sftp()))->remove_completed($id);
            mtrace('SFTP staging file cleared for transfer ' . $id . '.');
            return true;
        } catch (\Throwable $e) {
            mtrace('SFTP staging cleanup failed for transfer ' . $id . '. The archive was retained.');
            return false;
        }
    }
}
