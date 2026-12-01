<?php

declare(strict_types=1);

final class AccountStore
{
    private const CIPHER = 'aes-256-gcm';
    private const KEY_BYTES = 32;
    private const NONCE_BYTES = 12;
    private const TAG_BYTES = 16;

    public function __construct(private readonly string $directory)
    {
        if (!is_dir($directory) && !@mkdir($directory, 0700) && !is_dir($directory)) {
            throw new RuntimeException('Cannot create the local account directory.');
        }
    }

    public function read(string $username): ?array
    {
        $path = $this->path($username);
        return is_file($path) ? $this->locked($path . '.lock', fn () => $this->readRecord($path)) : null;
    }

    private function readRecord(string $path): ?array
    {
        if (!is_file($path)) {
            return null;
        }
        $encrypted = file_get_contents($path);
        if (!$encrypted || strlen($encrypted) <= self::NONCE_BYTES + self::TAG_BYTES) {
            throw new RuntimeException('Cannot read the local account record.');
        }
        $nonce = substr($encrypted, 0, self::NONCE_BYTES);
        $tag = substr($encrypted, self::NONCE_BYTES, self::TAG_BYTES);
        $ciphertext = substr($encrypted, self::NONCE_BYTES + self::TAG_BYTES);
        $plain = openssl_decrypt($ciphertext, self::CIPHER, $this->key(), OPENSSL_RAW_DATA, $nonce, $tag, basename($path));
        if ($plain === false) {
            throw new RuntimeException('Cannot open the local account record.');
        }
        return json_decode($plain, true, 512, JSON_THROW_ON_ERROR);
    }

    public function update(string $username, callable $change): array
    {
        $path = $this->path($username);
        return $this->locked($path . '.lock', function () use ($path, $change): array {
            $account = $this->readRecord($path);
            $updated = $change($account);
            if ($updated !== $account) {
                $nonce = random_bytes(self::NONCE_BYTES);
                $ciphertext = openssl_encrypt(json_encode($updated, JSON_THROW_ON_ERROR), self::CIPHER,
                    $this->key(), OPENSSL_RAW_DATA, $nonce, $tag, basename($path), self::TAG_BYTES);
                if ($ciphertext === false) {
                    throw new RuntimeException('Cannot encrypt the local account record.');
                }
                $encrypted = $nonce . $tag . $ciphertext;
                $temporary = tempnam($this->directory, 'account-');
                if ($temporary === false) {
                    throw new RuntimeException('Cannot prepare the local account record.');
                }
                try {
                    if (file_put_contents($temporary, $encrypted) !== strlen($encrypted) || !rename($temporary, $path)) {
                        throw new RuntimeException('Cannot save the local account record.');
                    }
                } finally {
                    if (is_file($temporary)) {
                        unlink($temporary);
                    }
                }
            }
            return $updated;
        });
    }

    private function path(string $username): string
    {
        $prefix = hash('sha256', $username);
        return $this->directory . DIRECTORY_SEPARATOR . $prefix . '.account';
    }

    private function key(): string
    {
        $path = $this->directory . DIRECTORY_SEPARATOR . 'encryption.key';
        return $this->locked($path . '.lock', static function () use ($path): string {
            if (!is_file($path)) {
                $key = random_bytes(self::KEY_BYTES);
                if (file_put_contents($path, $key) !== strlen($key)) {
                    throw new RuntimeException('Cannot create the local account encryption key.');
                }
            }
            $key = file_get_contents($path);
            if ($key === false || strlen($key) !== self::KEY_BYTES) {
                throw new RuntimeException('Cannot read the local account encryption key.');
            }
            return $key;
        });
    }

    private function locked(string $path, callable $operation): mixed
    {
        $handle = fopen($path, 'c');
        if ($handle === false) {
            throw new RuntimeException('Cannot open the local account lock.');
        }
        try {
            if (!flock($handle, LOCK_EX)) {
                throw new RuntimeException('Cannot lock the local account record.');
            }
            return $operation();
        } finally {
            fclose($handle);
        }
    }
}
