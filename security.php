<?php

declare(strict_types=1);

use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use PragmaRX\Google2FA\Google2FA;

function dataDirectory(): string
{
    return getenv('COMMIT_HUB_DATA_DIR') ?: dirname(__DIR__, 2) . '/usr/commithub';
}

function accountStore(): AccountStore
{
    static $store;
    return $store ??= new AccountStore(dataDirectory() . '/accounts');
}

function ownerName(): ?string
{
    return accountStore()->read('!owner')['username'] ?? null;
}

function accountRole(string $username, array $account): string
{
    return ownerName() === $username ? 'owner' : ($account['role'] ?? 'member');
}

function validUsername(mixed $value): string
{
    $username = is_string($value) ? strtolower(trim($value)) : '';
    return preg_match('/^[a-z0-9][a-z0-9_.-]{2,31}$/D', $username) ? $username : '';
}

function validPassword(mixed $value): bool
{
    return is_string($value) && $value !== '' && strlen($value) <= 72 && !str_contains($value, "\0");
}

function newAccount(string $username, mixed $password, string $role = 'member', array $connections = []): void
{
    if ($username === '' || !validPassword($password) || !preg_match('/^.{12,}$/su', $password)) {
        throw new AppError('Use a 3–32 character username and a password of at least 12 characters (72 bytes maximum).', 422);
    }
    $hash = password_hash($password, defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT);
    accountStore()->update($username, static function (?array $account) use ($hash, $role, $connections): array {
        if ($account !== null) {
            throw new AppError('That CommitHub username is already in use.', 409);
        }
        return ['passwordHash' => $hash, 'connections' => $connections, 'role' => $role];
    });
}

function passwordMatches(mixed $password, ?array $account): bool
{
    $dummy = '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.';
    return validPassword($password) && password_verify($password, $account['passwordHash'] ?? $dummy) && $account !== null;
}

function bootstrapOwner(array $data): void
{
    $username = validUsername($data['username'] ?? null);
    $password = $data['password'] ?? null;
    $code = $data['setupCode'] ?? null;
    $path = dataDirectory() . '/owner-setup.txt';
    $signedIn = $_SESSION['username'] ?? null;
    if ($username === '' || ($signedIn !== null && $signedIn !== $username)) {
        throw new AppError('Use your current CommitHub username or choose the first owner username.', 422);
    }
    accountStore()->update('!owner', static function (?array $owner) use ($username, $password, $code, $path): array {
        if ($owner !== null) {
            throw new AppError('The CommitHub owner has already been set up.', 409);
        }
        $stored = is_file($path) ? trim((string) file_get_contents($path)) : '';
        if ($stored === '' || !is_string($code) || !hash_equals($stored, trim($code))) {
            throw new AppError('Run the local owner setup command and enter its setup code.', 403);
        }
        $existing = accountStore()->read($username);
        if ($existing === null) {
            newAccount($username, $password, 'member', $_SESSION['connections'] ?? []);
        } elseif (!passwordMatches($password, $existing)) {
            throw new AppError('That account already exists. Enter its current password.', 422);
        }
        return ['username' => $username];
    });
    if (is_file($path)) {
        @unlink($path);
    }
    userSession($username, (int) (accountStore()->read($username)['authVersion'] ?? 0));
}

function sessionAccount(): ?array
{
    $username = $_SESSION['username'] ?? null;
    $account = $username !== null ? accountStore()->read($username) : null;
    return $account !== null && (int) ($account['authVersion'] ?? 0) === (int) ($_SESSION['authVersion'] ?? 0)
        ? $account : null;
}

function verifiedMfa(array $account): bool
{
    return !empty($account['mfaSecret']) && ($_SESSION['mfaVerified'] ?? false);
}

function requireMfa(array $account, bool $admin = false): void
{
    if ($admin && !in_array(accountRole($_SESSION['username'], $account), ['owner', 'admin'], true)) {
        throw new AppError('Only a CommitHub owner or admin can do that.', 403);
    }
    if (!verifiedMfa($account)) {
        throw new AppError('Set up two-factor authentication in Security to continue.', 428);
    }
}

function beginMfa(string $username, array $account, mixed $password): array
{
    if (!empty($account['mfaSecret']) || !passwordMatches($password, $account)) {
        throw new AppError('Enter your current password to set up two-factor authentication.', 422);
    }
    $totp = new Google2FA();
    $secret = $totp->generateSecretKey(32);
    $uri = $totp->getQRCodeUrl('CommitHub', $username, $secret);
    $renderer = new ImageRenderer(new RendererStyle(220, 3), new SvgImageBackEnd());
    $qr = (new Writer($renderer))->writeString($uri);
    $_SESSION['mfaSetup'] = ['secret' => $secret, 'expires' => time() + 600];
    return ['secret' => $secret, 'qr' => 'data:image/svg+xml;base64,' . base64_encode($qr)];
}

function confirmMfa(mixed $value, bool $enroll): void
{
    $username = $_SESSION['username'];
    $pending = $_SESSION['mfaSetup'] ?? null;
    if ($enroll && (!$pending || $pending['expires'] < time())) {
        throw new AppError('Start authenticator setup again.', 422);
    }
    $validCode = is_string($value) && preg_match('/^\d{6}$/D', $value);
    $outcome = null;
    accountStore()->update($username, static function (?array $account) use ($validCode, $value, $enroll, $pending, &$outcome): array {
        if ($account === null || (int) ($account['authVersion'] ?? 0) !== (int) ($_SESSION['authVersion'] ?? 0)) {
            throw new AppError('Sign in again before verifying the authenticator.', 401);
        }
        $secret = $enroll ? $pending['secret'] : ($account['mfaSecret'] ?? null);
        if (!$secret || ($enroll && !empty($account['mfaSecret']))) {
            throw new AppError('This authenticator request is no longer available.', 422);
        }
        $attempts = $account['mfaAttempts'] ?? ['count' => 0, 'until' => 0];
        if ($attempts['until'] <= time()) {
            $attempts = ['count' => 0, 'until' => time() + 60];
        }
        if ($attempts['count'] >= 5) {
            $outcome = new AppError('Too many attempts. Wait a minute and try again.', 429);
            return $account;
        }
        $counter = $validCode
            ? (new Google2FA())->verifyKeyNewer($secret, $value, $account['mfaCounter'] ?? 0, 1)
            : false;
        if ($counter === false) {
            $attempts['count']++;
            $account['mfaAttempts'] = $attempts;
            $outcome = new AppError('The six-digit code is invalid or has already been used.', 422);
            return $account;
        }
        $account['mfaSecret'] = $secret;
        $account['mfaCounter'] = $counter;
        unset($account['mfaAttempts']);
        return $account;
    });
    if ($outcome !== null) {
        throw $outcome;
    }
    unset($_SESSION['mfaSetup']);
    if (!session_regenerate_id(true)) {
        throw new AppError('Could not open the verified session. Sign in again.', 500);
    }
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
    $_SESSION['mfaVerified'] = true;
    if (!$enroll) {
        $_SESSION['expiresAt'] = time() + SESSION_LIFETIME_SECONDS;
    }
}
