<?php

declare(strict_types=1);

namespace VaAcars;

use RuntimeException;

final class VamsysTokenCipher
{
    public const OPS_SESSION = 'vamsys-ops-session:';
    public const NEXT_GRANT = 'vamsys-pilot:';
    private ?string $key = null;

    public function __construct(private Config $config, private string $purpose)
    {
    }

    public function seal(array $credentials): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return base64_encode($nonce . sodium_crypto_secretbox(
            json_encode($credentials, JSON_THROW_ON_ERROR), $nonce, $this->key()));
    }

    public function open(string $sealed): ?array
    {
        $data = base64_decode($sealed, true);
        $size = SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;
        if ($data === false || strlen($data) < $size + SODIUM_CRYPTO_SECRETBOX_MACBYTES) {
            return null;
        }
        $plain = sodium_crypto_secretbox_open(substr($data, $size), substr($data, 0, $size), $this->key());
        $credentials = $plain === false ? null : json_decode($plain, true);
        return is_array($credentials) ? $credentials : null;
    }

    private function key(): string
    {
        if ($this->key !== null) {
            return $this->key;
        }
        $directory = $this->config->databaseDirectory();
        $path = $directory . '/vamsys.key';
        if (!is_file($path)) {
            $temporary = tempnam($directory, 'pilot-token-');
            if ($temporary === false) {
                throw new RuntimeException('Could not create the vAMSYS token key.');
            }
            try {
                $secret = sodium_crypto_secretbox_keygen();
                if (file_put_contents($temporary, $secret) !== strlen($secret)) {
                    throw new RuntimeException('Could not write the vAMSYS token key.');
                }
                // Publish a complete key without replacing a key created by another request or worker.
                if (!@link($temporary, $path) && !is_file($path)) {
                    throw new RuntimeException('Could not install the vAMSYS token key.');
                }
            } finally {
                @unlink($temporary);
            }
        }
        $mode = @fileperms($path);
        if (is_link($path) || $mode === false || ($mode & 0077) !== 0) {
            throw new RuntimeException('The vAMSYS token key must be a private local file.');
        }
        $length = SODIUM_CRYPTO_SECRETBOX_KEYBYTES;
        $secret = @file_get_contents($path, length: $length + 1);
        if ($secret === false || strlen($secret) !== $length) {
            throw new RuntimeException('Could not read the vAMSYS token key.');
        }
        return $this->key = hash_hmac('sha256', $this->purpose . $this->config->get('VAMSYS_PILOT_CLIENT_ID'), $secret, true);
    }
}
