<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/accounts.php';
require __DIR__ . '/security.php';

$action = $argv[1] ?? '';
try {
    if ($action === 'setup-owner') {
        if (ownerName() !== null) {
            throw new RuntimeException('The owner is already configured.');
        }
        $path = dataDirectory() . '/owner-setup.txt';
        $file = @fopen($path, 'x');
        if ($file !== false) {
            try {
                if (fwrite($file, bin2hex(random_bytes(24)) . PHP_EOL) === false) {
                    throw new RuntimeException('Could not write the setup code.');
                }
            } finally {
                fclose($file);
            }
        } elseif (!is_file($path)) {
            throw new RuntimeException('Could not create the setup code.');
        }
        fwrite(STDOUT, 'Open ' . $path . ' locally and use the code on the first-owner setup page.' . PHP_EOL);
    } elseif ($action === 'reset-mfa') {
        $username = validUsername($argv[2] ?? null);
        if ($username === '' || accountStore()->read($username) === null) {
            throw new RuntimeException('Provide an existing CommitHub username.');
        }
        accountStore()->update($username, static function (array $account): array {
            unset($account['mfaSecret'], $account['mfaCounter'], $account['mfaAttempts']);
            $account['authVersion'] = (int) ($account['authVersion'] ?? 0) + 1;
            return $account;
        });
        fwrite(STDOUT, 'Two-factor authentication reset. Existing sessions have been revoked.' . PHP_EOL);
    } else {
        throw new RuntimeException('Usage: php manage.php setup-owner or php manage.php reset-mfa <username>');
    }
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}
