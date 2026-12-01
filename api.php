<?php

declare(strict_types=1);

require_once __DIR__ . '/providers.php';
require_once __DIR__ . '/sync.php';
require_once __DIR__ . '/local-git.php';
require_once __DIR__ . '/accounts.php';
require_once __DIR__ . '/security.php';
require_once __DIR__ . '/vendor/autoload.php';

const SESSION_LIFETIME_SECONDS = 24 * 60 * 60;

ini_set('display_errors', '0');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");

final class AppError extends RuntimeException
{
    public function __construct(string $message, public readonly int $status = 400, public readonly bool $sessionChanged = false)
    {
        parent::__construct($message);
    }
}

function reply(array $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    exit;
}

function beginSession(bool $https): void
{
    $directory = dataDirectory() . '/sessions';
    if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
        throw new AppError('CommitHub could not create its private session directory.', 500);
    }
    $directory = realpath($directory);
    $documentRoot = realpath($_SERVER['DOCUMENT_ROOT'] ?? __DIR__);
    if (!$directory || !$documentRoot || str_starts_with(
        strtolower($directory . DIRECTORY_SEPARATOR), strtolower($documentRoot . DIRECTORY_SEPARATOR)
    )) {
        throw new AppError('CommitHub needs a session directory outside the web root.', 500);
    }
    session_save_path($directory);
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.gc_maxlifetime', (string) SESSION_LIFETIME_SECONDS);
    ini_set('session.gc_probability', '1');
    ini_set('session.gc_divisor', '100');
    session_name('CommitHubSession');
    session_set_cookie_params([
        'lifetime' => SESSION_LIFETIME_SECONDS, 'path' => applicationPath(),
        'secure' => $https, 'httponly' => true, 'samesite' => 'Lax',
    ]);
    if (!session_start()) {
        throw new AppError('CommitHub could not start its local session.', 500);
    }
    if (isset($_SESSION['username']) && ($_SESSION['expiresAt'] ?? 0) <= time()) {
        userSession(null);
    }
    $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
}

function applicationPath(): string
{
    return rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/api.php'), '/\\') . '/';
}

function appConfig(): array
{
    // The Laragon project lives at <Laragon>/www/commithub.
    $path = getenv('COMMIT_HUB_CONFIG') ?: dirname(__DIR__, 2) . '/usr/commithub/config.php';
    $config = accountStore()->read('!oauth')['providers'] ?? [];
    if (is_file($path)) {
        $resolved = realpath($path);
        $root = realpath($_SERVER['DOCUMENT_ROOT'] ?? __DIR__);
        if (!$resolved || !$root || str_starts_with(strtolower($resolved), strtolower($root . DIRECTORY_SEPARATOR))) {
            throw new AppError('Place the CommitHub OAuth configuration outside the web root.', 500);
        }
        $fileConfig = require $resolved;
        if (!is_array($fileConfig)) {
            throw new AppError('CommitHub OAuth configuration must return a PHP array.', 500);
        }
        $config += $fileConfig;
    }
    return $config;
}

function oauthApp(array $config, string $provider): ?array
{
    $app = $config[$provider] ?? [];
    return !empty($app['client_id']) && !empty($app['client_secret']) ? $app : null;
}

function callbackUrl(string $origin, string $provider): string
{
    return $origin . applicationPath() . 'oauth-' . $provider . '.php';
}

function userSession(?string $username, int $version = 0): void
{
    $_SESSION = ['csrf' => bin2hex(random_bytes(32))];
    if ($username !== null) {
        $_SESSION['username'] = $username;
        $_SESSION['authVersion'] = $version;
        $_SESSION['expiresAt'] = time() + SESSION_LIFETIME_SECONDS;
    }
    if (!session_regenerate_id(true)) {
        $_SESSION = [];
        throw new AppError('CommitHub could not open a new login session.', 500);
    }
}

function authenticate(array $data): void
{
    $username = validUsername($data['username'] ?? null);
    $account = $username !== '' ? accountStore()->read($username) : null;
    $password = $data['password'] ?? null;
    if ($account === null) {
        passwordMatches($password, null);
        throw new AppError('The username or password is incorrect.', 401);
    }
    $error = null;
    $account = accountStore()->update($username, static function (array $current) use ($password, &$error): array {
        $attempts = $current['loginAttempts'] ?? ['count' => 0, 'until' => 0];
        if ($attempts['until'] <= time()) {
            $attempts = ['count' => 0, 'until' => time() + 60];
        }
        if ($attempts['count'] >= 5) {
            $error = new AppError('Too many sign-in attempts. Wait a minute and try again.', 429);
            return $current;
        }
        if (!passwordMatches($password, $current)) {
            $attempts['count']++;
            $current['loginAttempts'] = $attempts;
            $error = new AppError('The username or password is incorrect.', 401);
        } else {
            unset($current['loginAttempts']);
        }
        return $current;
    });
    if ($error !== null) {
        throw $error;
    }
    userSession($username, (int) ($account['authVersion'] ?? 0));
}

function statePayload(array $config, string $origin): array
{
    $username = $_SESSION['username'] ?? null;
    $account = sessionAccount();
    $ownerReady = ownerName() !== null;
    $base = ['user' => null, 'providers' => [], 'csrf' => $_SESSION['csrf'], 'notice' => null, 'ownerReady' => $ownerReady, 'challenge' => false];
    if ($account === null) {
        return $base;
    }
    if (!empty($account['mfaSecret']) && !verifiedMfa($account)) {
        return array_replace($base, ['challenge' => true]);
    }
    $providers = [];
    foreach (PROVIDERS as $id => $provider) {
        $connection = $account['connections'][$id] ?? null;
        $providers[$id] = [
            'name' => $provider['name'], 'oauth' => oauthApp($config, $id) !== null,
            'callback' => callbackUrl($origin, $id), 'login' => $connection['login'] ?? null,
            'method' => $connection['method'] ?? null, 'aliases' => $connection['aliases'] ?? [],
        ];
    }
    $notice = $_SESSION['notice'] ?? null;
    unset($_SESSION['notice']);
    $role = accountRole($username, $account);
    $mfa = verifiedMfa($account);
    return array_replace($base, ['user' => ['username' => $username, 'role' => $role, 'mfa' => $mfa],
        'providers' => $providers, 'notice' => $notice,
        'localGitRoot' => $role === 'owner' && $mfa ? localGitRoot() : null,
        'localGit' => $role === 'owner' && $mfa ? ($account['localGit'] ?? null) : null]);
}

function requireLocalGit(array $account): void
{
    if (accountRole($_SESSION['username'], $account) !== 'owner') {
        throw new AppError('Only the CommitHub owner can access local Git history.', 403);
    }
    requireMfa($account);
}

function body(): array
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        throw new AppError('Use a POST request.', 405);
    }
    if (!hash_equals($_SESSION['csrf'], $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '')) {
        throw new AppError('The local session changed. Try again.', 403, true);
    }
    $raw = file_get_contents('php://input', false, null, 0, 16385);
    $data = is_string($raw) && strlen($raw) <= 16384 ? json_decode($raw, true) : null;
    if (!is_array($data)) {
        throw new AppError('Send a valid JSON request.');
    }
    return $data;
}

function providerId(mixed $value): string
{
    if (!is_string($value) || !isset(PROVIDERS[$value])) {
        throw new AppError('Choose GitHub or GitLab.');
    }
    return $value;
}

function saveConnection(string $provider, array $tokens, string $method = 'oauth'): void
{
    $profile = connectionIdentity($provider, $tokens['token']);
    updateConnections(static function (array $connections) use ($provider, $profile, $tokens, $method): array {
        $existing = $connections[$provider] ?? null;
        $aliases = ($existing['userId'] ?? null) === $profile['userId'] ? $existing['aliases'] : [];
        $connections[$provider] = $profile + $tokens + ['method' => $method, 'aliases' => $aliases];
        return $connections;
    });
    unset($_SESSION['sync'], $_SESSION['oauth'][$provider]);
}

function updateConnections(callable $change): array
{
    $account = accountStore()->update($_SESSION['username'], static function (?array $account) use ($change): array {
        if ($account === null) {
            throw new AppError('Sign in to CommitHub again.', 401);
        }
        $account['connections'] = $change($account['connections']);
        return $account;
    });
    return $account['connections'];
}

function startOAuth(string $provider, array $app, string $redirect): array
{
    $state = bin2hex(random_bytes(32));
    $pending = ['state' => $state, 'redirect' => $redirect, 'expires' => time() + 600];
    $params = [
        'client_id' => $app['client_id'], 'redirect_uri' => $redirect,
        'response_type' => 'code', 'scope' => PROVIDERS[$provider]['scope'], 'state' => $state,
    ];
    if ($provider === 'github') {
        $pending['verifier'] = bin2hex(random_bytes(32));
        $params['code_challenge'] = rtrim(strtr(base64_encode(hash('sha256', $pending['verifier'], true)), '+/', '-_'), '=');
        $params['code_challenge_method'] = 'S256';
    }
    $_SESSION['oauth'][$provider] = $pending;
    return ['url' => PROVIDERS[$provider]['authorize'] . '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986)];
}

function finishOAuth(array $config): never
{
    try {
        $provider = providerId($_GET['provider'] ?? null);
        $pending = $_SESSION['oauth'][$provider] ?? null;
        $state = $_GET['state'] ?? '';
        if (!$pending || $pending['expires'] < time() || !is_string($state) || !hash_equals($pending['state'], $state)) {
            throw new AppError('The authorization request expired or did not match this browser. Start again from Connections.');
        }
        unset($_SESSION['oauth'][$provider]);
        $app = oauthApp($config, $provider);
        $code = $_GET['code'] ?? '';
        if (!$app || !is_string($code) || $code === '' || strlen($code) > 2048 || isset($_GET['error'])) {
            throw new AppError('Authorization was not completed. You can try again from Connections.');
        }
        $options = [
            'grant_type' => 'authorization_code', 'code' => $code,
            'redirect_uri' => $pending['redirect'],
        ];
        if (isset($pending['verifier'])) {
            $options['code_verifier'] = $pending['verifier'];
        }
        $tokens = exchangeOAuthToken($provider, $app, $options);
        $tokens['redirect'] = $pending['redirect'];
        saveConnection($provider, $tokens);
        $_SESSION['notice'] = ['message' => PROVIDERS[$provider]['name'] . ' account connected.', 'error' => false];
    } catch (AppError $error) {
        $_SESSION['notice'] = ['message' => $error->getMessage(), 'error' => true];
    } catch (ProviderError) {
        $_SESSION['notice'] = ['message' => 'The provider could not verify this authorization. Check the OAuth application and try again.', 'error' => true];
    }
    header('Location: ' . applicationPath() . '#connections', true, 303);
    exit;
}

function refreshConnections(array $config, array $connections): array
{
    foreach ($connections as $provider => $connection) {
        $app = oauthApp($config, $provider);
        if (!$app || !$connection['refresh'] || !$connection['expires'] || $connection['expires'] > time() + 120) {
            continue;
        }
        try {
            $tokens = exchangeOAuthToken($provider, $app, [
                'grant_type' => 'refresh_token', 'refresh_token' => $connection['refresh'],
                'redirect_uri' => $connection['redirect'] ?? '',
            ]);
            if ($tokens['refresh'] === null) {
                $tokens['refresh'] = $connection['refresh'];
            }
            $connections = updateConnections(static function (array $current) use ($provider, $connection, $tokens): array {
                if (($current[$provider] ?? null) === $connection) {
                    $current[$provider] = array_replace($connection, $tokens);
                }
                return $current;
            });
        } catch (ProviderError) {
            // The scan reports provider authorization failures without discarding data from the other account.
        }
    }
    return $connections;
}

try {
    $host = strtolower($_SERVER['HTTP_HOST'] ?? '');
    if (!in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1', '::ffff:127.0.0.1'], true)
        || !preg_match('/^(commithub\.test|localhost|127\.0\.0\.1|\[::1\])(?::\d{1,5})?$/D', $host)) {
        throw new AppError('CommitHub uses a local browser connection.', 403);
    }
    $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    $origin = ($https ? 'https://' : 'http://') . $host;
    beginSession($https);
    $config = appConfig();
    $action = $_GET['action'] ?? 'status';
    if ($action === 'status' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
        reply(statePayload($config, $origin));
    }
    if ($action === 'oauth-callback' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
        $account = sessionAccount();
        if ($account === null || !verifiedMfa($account)) {
            header('Location: ' . applicationPath() . '#connections', true, 303);
            exit;
        }
        finishOAuth($config);
    }
    $data = body();
    if ($action === 'login') {
        if (sessionAccount() !== null) {
            throw new AppError('Sign out before switching CommitHub accounts.', 409);
        }
        authenticate($data);
        reply(statePayload($config, $origin));
    }
    if ($action === 'logout') {
        userSession(null);
        reply(statePayload($config, $origin));
    }
    if ($action === 'bootstrap-owner') {
        $account = sessionAccount();
        if ($account !== null && !empty($account['mfaSecret']) && !verifiedMfa($account)) {
            throw new AppError('Verify your authenticator first.', 428);
        }
        bootstrapOwner($data);
        reply(statePayload($config, $origin));
    }
    if ($action === 'register') {
        throw new AppError('Ask a CommitHub administrator to create an account.', 403);
    }
    $account = sessionAccount();
    if ($account === null) {
        throw new AppError('Sign in to CommitHub to continue.', 401);
    }
    if ($action === 'mfa-verify') {
        if (!verifiedMfa($account)) {
            confirmMfa($data['code'] ?? null, false);
        }
        reply(statePayload($config, $origin));
    }
    if (!empty($account['mfaSecret']) && !verifiedMfa($account)) {
        throw new AppError('Verify your authenticator first.', 428);
    }
    $connections = $account['connections'];
    switch ($action) {
        case 'mfa-start':
            reply(beginMfa($_SESSION['username'], $account, $data['password'] ?? null));
        case 'mfa-confirm':
            confirmMfa($data['code'] ?? null, true);
            reply(statePayload($config, $origin));
        case 'create-member':
            requireMfa($account, true);
            $role = $data['role'] ?? '';
            if (!in_array($role, ['member', 'admin'], true)) {
                throw new AppError('Choose Member or Admin.', 422);
            }
            newAccount(validUsername($data['username'] ?? null), $data['password'] ?? null, $role);
            reply(['created' => true], 201);
        case 'save-oauth':
            requireMfa($account, true);
            $provider = providerId($data['provider'] ?? null);
            $id = $data['clientId'] ?? null;
            $secret = $data['clientSecret'] ?? null;
            if (!is_string($id) || !is_string($secret) || !preg_match('/^[a-z0-9._-]{8,256}$/Di', trim($id)) || !validToken(trim($secret))) {
                throw new AppError('Enter the Client ID and Client Secret from the provider.', 422);
            }
            accountStore()->update('!oauth', static function (?array $settings) use ($provider, $id, $secret): array {
                $settings['providers'][$provider] = ['client_id' => trim($id), 'client_secret' => trim($secret)];
                return $settings;
            });
            reply(statePayload(appConfig(), $origin));
        case 'oauth-start':
            requireMfa($account);
            $provider = providerId($data['provider'] ?? null);
            $app = oauthApp($config, $provider);
            if (!$app) {
                throw new AppError('Ask a CommitHub administrator to configure this provider first.');
            }
            reply(startOAuth($provider, $app, callbackUrl($origin, $provider)));
        case 'github-token-connect':
            requireMfa($account);
            $token = is_string($data['token'] ?? null) ? trim($data['token']) : '';
            if (!str_starts_with($token, 'github_pat_') || !validToken($token)) {
                throw new AppError('Enter a GitHub fine-grained personal access token.', 422);
            }
            try {
                saveConnection('github', ['token' => $token, 'refresh' => null, 'expires' => null], 'token');
            } catch (ProviderError $error) {
                if (!$error->limited && in_array($error->status, [401, 403], true)) {
                    throw new AppError('GitHub rejected the token. Check that it is valid and try again.', 422);
                }
                throw $error;
            }
            reply(statePayload($config, $origin));
        case 'disconnect':
            requireMfa($account);
            $provider = providerId($data['provider'] ?? null);
            updateConnections(static function (array $current) use ($provider): array {
                unset($current[$provider]);
                return $current;
            });
            unset($_SESSION['oauth'][$provider], $_SESSION['sync']);
            reply(statePayload($config, $origin));
        case 'save-aliases':
            requireMfa($account);
            $aliases = $data['aliases'] ?? null;
            if (!isset($connections['gitlab']) || !is_string($aliases)) {
                throw new AppError('Connect GitLab before adding commit email addresses.');
            }
            $addresses = preg_split('/[,;\s]+/', trim($aliases), -1, PREG_SPLIT_NO_EMPTY);
            $validated = normalizedEmails($addresses);
            if (count($validated) > 20 || count($validated) !== count(array_unique(array_map('strtolower', $addresses)))) {
                throw new AppError('Enter up to 20 valid email addresses.');
            }
            updateConnections(static function (array $current) use ($validated): array {
                if (!isset($current['gitlab'])) {
                    throw new AppError('Connect GitLab before adding commit email addresses.');
                }
                $current['gitlab']['aliases'] = $validated;
                return $current;
            });
            unset($_SESSION['sync']);
            reply(statePayload($config, $origin));
        case 'save-local-git':
        case 'disconnect-local-git':
            requireLocalGit($account);
            $settings = $action === 'save-local-git' ? localGitSettings($data) : null;
            accountStore()->update($_SESSION['username'], static function (array $record) use ($settings): array {
                if ($settings === null) {
                    unset($record['localGit']);
                } else {
                    $record['localGit'] = $settings;
                }
                return $record;
            });
            reply(statePayload($config, $origin));
        case 'start-sync':
            $source = $data['source'] ?? 'remote';
            if ($source === 'local') {
                requireLocalGit($account);
                $settings = $account['localGit'] ?? null;
                if ($settings === null || ($directory = localGitDirectory($settings['directory'], localGitRoot())) === null) {
                    throw new AppError('Set up an available Local Git directory in Connections.', 422);
                }
                $job = newSync(['local'], $data);
                $job['source'] = 'local';
                $job['repos'] = localGitRepos($directory);
                $job['localSeen'] = [];
                $job['connectionVersion'] = hash('sha256', serialize($settings));
                $_SESSION['sync'] = $job;
                reply(['id' => $job['id']]);
            }
            if ($source !== 'remote') {
                throw new AppError('Choose a valid history source.', 422);
            }
            if (!$connections) {
                throw new AppError('Connect an account before syncing.');
            }
            $job = newSync(array_keys($connections), $data);
            $connections = refreshConnections($config, $connections);
            $job['accounts'] = array_values(array_intersect($job['accounts'], array_keys($connections)));
            if (!$job['accounts']) {
                throw new AppError('Connect an account before syncing.');
            }
            $job['connectionVersion'] = hash('sha256', serialize($connections));
            $_SESSION['sync'] = $job;
            reply(['id' => $job['id']]);
        case 'sync-step':
            $job = $_SESSION['sync'] ?? null;
            if (!$job || ($data['id'] ?? null) !== $job['id']) {
                throw new AppError('A newer sync replaced this one. Sync again to refresh the activity.', 409);
            }
            $local = ($job['source'] ?? '') === 'local';
            if ($local) {
                requireLocalGit($account);
                $connections = ['local' => $account['localGit'] ?? null];
            }
            if (($job['connectionVersion'] ?? '') !== hash('sha256', serialize($local ? $connections['local'] : $connections))) {
                throw new AppError('Your connected accounts changed. Start a new sync.', 409);
            }
            $sequence = $data['sequence'] ?? null;
            if ($job['last'] !== null && $sequence === $job['sequence'] - 1) {
                reply($job['last']);
            }
            if ($sequence !== $job['sequence'] || !$job['accounts']) {
                throw new AppError('This sync is no longer active. Start a new sync.', 409);
            }
            $accounts = $connections;
            if (isset($accounts['gitlab'])) {
                $accounts['gitlab']['emails'] = array_merge($accounts['gitlab']['emails'], $accounts['gitlab']['aliases']);
            }
            $result = syncBatch($job, $accounts, 'apiRequest');
            $job['sequence'] = $result['sequence'];
            $job['last'] = $result;
            $_SESSION['sync'] = $job;
            reply($result);
        default:
            throw new AppError('This action is unavailable.', 404);
    }
} catch (AppError $error) {
    reply(['error' => $error->getMessage(), 'sessionChanged' => $error->sessionChanged], $error->status);
} catch (InvalidArgumentException $error) {
    reply(['error' => $error->getMessage()], 422);
} catch (ProviderError $error) {
    if ($error->limited) {
        reply(['error' => 'The provider is limiting requests. Wait a little and try again.'], 429);
    }
    if (in_array($error->status, [401, 403], true)) {
        reply(['error' => 'The provider rejected the connection. Check the application settings and authorize again.'], 422);
    }
    reply(['error' => 'The provider did not return a usable response. Try again.'], 503);
} catch (Throwable $error) {
    error_log('CommitHub request failed: ' . $error::class);
    reply(['error' => 'CommitHub could not complete this request.'], 500);
}
