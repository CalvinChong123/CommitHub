<?php

declare(strict_types=1);

const PROVIDERS = [
    'github' => [
        'name' => 'GitHub', 'api' => 'https://api.github.com', 'host' => 'github.com',
        'authorize' => 'https://github.com/login/oauth/authorize',
        'token' => 'https://github.com/login/oauth/access_token', 'scope' => 'repo read:user',
    ],
    'gitlab' => [
        'name' => 'GitLab', 'api' => 'https://gitlab.com/api/v4', 'host' => 'gitlab.com',
        'authorize' => 'https://gitlab.com/oauth/authorize',
        'token' => 'https://gitlab.com/oauth/token', 'scope' => 'read_api',
    ],
];

final class ProviderError extends RuntimeException
{
    public function __construct(public readonly int $status, public readonly bool $limited = false)
    {
        parent::__construct('Provider request failed.');
    }
}

function providerRequest(string $url, array $headers, ?array $form = null): array
{
    $responseHeaders = [];
    $handle = curl_init($url);
    curl_setopt_array($handle, [
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 12,
        CURLOPT_USERAGENT => 'CommitHub',
        CURLOPT_HTTPHEADER => array_merge(['Accept: application/json'], $headers),
        CURLOPT_HEADERFUNCTION => function ($handle, string $line) use (&$responseHeaders): int {
            if (str_contains($line, ':')) {
                [$name, $value] = explode(':', $line, 2);
                $responseHeaders[strtolower($name)] = trim($value);
            }
            return strlen($line);
        },
    ]);
    if ($form !== null) {
        curl_setopt($handle, CURLOPT_POSTFIELDS, http_build_query($form));
    }
    $body = curl_exec($handle);
    $status = curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    curl_close($handle);
    if ($body === false || $status < 200 || $status >= 300) {
        $limited = $status === 429 || ($status === 403 &&
            (($responseHeaders['x-ratelimit-remaining'] ?? null) === '0' || isset($responseHeaders['retry-after'])
                || (is_string($body) && stripos($body, 'rate limit') !== false)));
        throw new ProviderError($status, $limited);
    }
    $json = json_decode($body, true);
    if (!is_array($json)) {
        throw new ProviderError(502);
    }
    return ['data' => $json, 'headers' => $responseHeaders];
}

function apiRequest(string $provider, ?string $token, string $path, array $params = []): array
{
    $headers = $token === null ? [] : ['Authorization: Bearer ' . $token];
    if ($provider === 'github') {
        $headers[] = 'X-GitHub-Api-Version: 2022-11-28';
    }
    $query = $params ? '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986) : '';
    return providerRequest(PROVIDERS[$provider]['api'] . $path . $query, $headers);
}

function listPage(callable $api, string $provider, string $token, string $path, int $page, array $params = []): array
{
    $result = $api($provider, $token, $path, $params + ['per_page' => 100, 'page' => $page]);
    if (!array_is_list($result['data'])) {
        throw new ProviderError(502);
    }
    $headers = $result['headers'];
    $next = str_contains($headers['link'] ?? '', 'rel="next"');
    if ($provider === 'gitlab' && !isset($headers['link'])) {
        $next = isset($headers['x-next-page'])
            ? $headers['x-next-page'] !== ''
            : count($result['data']) === 100;
    }
    return [$result['data'], $next];
}

function normalizedEmails(array $emails): array
{
    return array_values(array_unique(array_filter(array_map(
        static fn ($value): string => is_string($value) ? strtolower(trim($value)) : '',
        $emails
    ), static fn (string $value): bool => filter_var($value, FILTER_VALIDATE_EMAIL) !== false)));
}

function connectionIdentity(string $provider, string $token): array
{
    $user = apiRequest($provider, $token, '/user')['data'];
    $login = $user[$provider === 'github' ? 'login' : 'username'] ?? null;
    if (!is_string($login) || $login === '' || empty($user['id'])) {
        throw new ProviderError(502);
    }
    $emails = [];
    if ($provider === 'gitlab') {
        $emails = [$user['email'] ?? '', $user['public_email'] ?? '', $user['commit_email'] ?? '',
            $user['id'] . '-' . $login . '@users.noreply.gitlab.com'];
        try {
            $page = 1;
            do {
                [$items, $next] = listPage('apiRequest', $provider, $token, '/user/emails', $page++);
                foreach ($items as $item) {
                    if (!empty($item['confirmed_at'])) {
                        $emails[] = $item['email'] ?? '';
                    }
                }
            } while ($next);
        } catch (ProviderError $error) {
            if (!in_array($error->status, [403, 404], true) || $error->limited) {
                throw $error;
            }
        }
    }
    return ['login' => $login, 'userId' => (string) $user['id'], 'emails' => normalizedEmails($emails)];
}

function exchangeOAuthToken(string $provider, array $app, array $options): array
{
    $result = providerRequest(PROVIDERS[$provider]['token'], [], [
        'client_id' => $app['client_id'],
        'client_secret' => $app['client_secret'],
    ] + $options)['data'];
    if (!isset($result['access_token']) || !validToken($result['access_token'])) {
        throw new ProviderError(401);
    }
    return [
        'token' => $result['access_token'],
        'refresh' => validToken($result['refresh_token'] ?? null) ? $result['refresh_token'] : null,
        'expires' => isset($result['expires_in']) ? time() + (int) $result['expires_in'] : null,
    ];
}

function validToken(mixed $value): bool
{
    return is_string($value) && preg_match('/^[A-Za-z0-9._~+\/-]{8,1024}={0,2}$/D', $value) === 1;
}
