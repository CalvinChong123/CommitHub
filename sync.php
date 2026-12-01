<?php

declare(strict_types=1);

function syncDate(mixed $value, DateTimeZone $zone): DateTimeImmutable
{
    $date = is_string($value) ? DateTimeImmutable::createFromFormat('!Y-m-d', $value, $zone) : false;
    if (!$date || $date->format('Y-m-d') !== $value || $value < '1970-01-01' || $value > '2099-12-31') {
        throw new InvalidArgumentException('Choose valid dates between 1970 and 2099.');
    }
    return $date;
}

function newSync(array $accountIds, array $options): array
{
    $timezone = $options['timezone'] ?? null;
    if (!is_string($timezone) || !in_array($timezone, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) {
        throw new InvalidArgumentException('Choose a valid time zone.');
    }
    $zone = new DateTimeZone($timezone);
    $start = syncDate($options['start'] ?? null, $zone);
    $end = syncDate($options['end'] ?? null, $zone);
    if ($start > $end) {
        throw new InvalidArgumentException('The end date must be on or after the start date.');
    }
    $startTimestamp = $start->getTimestamp();
    $endTimestamp = $end->modify('+1 day')->getTimestamp();
    return [
        'id' => bin2hex(random_bytes(16)), 'sequence' => 0, 'last' => null,
        'timezone' => $zone->getName(), 'start' => $startTimestamp, 'end' => $endTimestamp,
        'searchWindows' => in_array('github', $accountIds, true) ? [[$startTimestamp, $endTimestamp, 1]] : [],
        'accounts' => array_values($accountIds), 'repoPage' => 1, 'repos' => [],
        'refType' => 'branches', 'refPage' => 1, 'tips' => [], 'seenTips' => [], 'commitPage' => 1, 'seenCommits' => [],
        'scanned' => 0, 'skipped' => 0,
    ];
}

function projectFromProvider(string $provider, array $item): ?array
{
    $github = $provider === 'github';
    $path = $item[$github ? 'full_name' : 'path_with_namespace'] ?? '';
    if (!is_string($path) || !str_contains($path, '/') || empty($item['id'])) {
        throw new ProviderError(502);
    }
    if (!$github && ($item['empty_repo'] ?? false)) {
        return null;
    }
    $parts = explode('/', $path);
    $name = $item['name'] ?? end($parts);
    $url = 'https://' . PROVIDERS[$provider]['host'] . '/' . implode('/', array_map('rawurlencode', $parts));
    return ['id' => (string) $item['id'], 'provider' => PROVIDERS[$provider]['name'],
        'name' => $name, 'namespace' => $path, 'url' => $url,
        'api' => $github ? '/repos/' . implode('/', array_map('rawurlencode', $parts)) : '/projects/' . rawurlencode((string) $item['id'])];
}

function normalizeCommit(string $provider, array $account, array $project, array $item, array $job): ?array
{
    if ($provider === 'github') {
        if (isset($item['author']['id']) && (string) $item['author']['id'] !== $account['userId']) {
            return null;
        }
        $stamp = $item['commit']['committer']['date'] ?? '';
        $message = $item['commit']['message'] ?? '';
        $sha = $item['sha'] ?? '';
        $base = '/commit/';
    } else {
        $email = strtolower(trim($item['author_email'] ?? ''));
        if (!in_array($email, $account['emails'], true)) {
            return null;
        }
        $stamp = $item['committed_date'] ?? '';
        $message = $item['title'] ?? $item['message'] ?? '';
        $sha = $item['id'] ?? '';
        $base = '/-/commit/';
    }
    $timestamp = strtotime($stamp);
    if ($timestamp === false || !preg_match('/^[a-f0-9]{40,64}$/Di', $sha)) {
        throw new ProviderError(502);
    }
    if ($timestamp < $job['start'] || $timestamp >= $job['end']) {
        return null;
    }
    $date = (new DateTimeImmutable('@' . $timestamp))->setTimezone(new DateTimeZone($job['timezone']));
    return [
        'date' => $date->format('Y-m-d'), 'timestamp' => $timestamp, 'sha' => $sha,
        'message' => trim(strtok($message, "\n") ?: '') ?: '(No commit message)',
        'url' => $project['url'] . $base . $sha,
    ];
}

function finishProject(array &$job, bool $skipped = false): void
{
    array_shift($job['repos']);
    resetProjectCursor($job);
    $job['scanned']++;
    if ($skipped) {
        $job['skipped']++;
    }
}

function resetProjectCursor(array &$job): void
{
    $job['refType'] = 'branches';
    $job['refPage'] = 1;
    $job['tips'] = [];
    $job['seenTips'] = [];
    $job['commitPage'] = 1;
    $job['seenCommits'] = [];
}

function finishProvider(array &$job): void
{
    array_shift($job['accounts']);
    $job['repoPage'] = 1;
    $job['repos'] = [];
    resetProjectCursor($job);
}

function searchGitHubCommits(array &$job, array $account, callable $api, array &$warnings): array
{
    [$start, $end, $page] = $job['searchWindows'][0];
    $range = gmdate('Y-m-d\TH:i:s\Z', $start) . '..' . gmdate('Y-m-d\TH:i:s\Z', $end - 1);
    $result = $api('github', $account['token'], '/search/commits', [
        'q' => 'author:' . $account['login'] . ' committer-date:' . $range,
        'sort' => 'committer-date', 'order' => 'desc', 'per_page' => 100, 'page' => $page,
    ]);
    $data = $result['data'];
    if (!isset($data['total_count'], $data['incomplete_results'], $data['items']) || !array_is_list($data['items'])) {
        throw new ProviderError(502);
    }
    $overLimit = $data['total_count'] > 1000;
    $incomplete = $data['incomplete_results'];
    $split = $page === 1 && (($overLimit && $end - $start > 1) || ($incomplete && $end - $start > 86400));
    if (!$split && ($incomplete || $overLimit)) {
        $warnings[] = 'GitHub returned incomplete account search results for part of the selected range.';
    }

    $chunks = [];
    foreach ($data['items'] as $item) {
        $project = projectFromProvider('github', $item['repository']);
        $commit = normalizeCommit('github', $account, $project, $item, $job);
        if ($commit !== null) {
            unset($project['api']);
            $id = $project['id'];
            $chunks[$id] ??= ['project' => $project, 'commits' => []];
            $chunks[$id]['commits'][] = $commit;
        }
    }
    if ($split) {
        $midpoint = $start + intdiv($end - $start, 2);
        array_splice($job['searchWindows'], 0, 1, [[$midpoint, $end, 1], [$start, $midpoint, 1]]);
    } elseif ($page < 10 && str_contains($result['headers']['link'] ?? '', 'rel="next"')) {
        $job['searchWindows'][0][2]++;
    } else {
        array_shift($job['searchWindows']);
    }
    return array_values($chunks);
}

function syncPage(array &$job, array $connections, callable $api): ?array
{
    $provider = $job['accounts'][0];
    $account = $connections[$provider];
    $token = $account['token'];
    $github = $provider === 'github';
    $project = $job['repos'][0] ?? null;
    if ($project === null) {
        if ($job['repoPage'] === null) {
            finishProvider($job);
            return null;
        }
        [$items, $next] = listPage($api, $provider, $token, $github ? '/user/repos' : '/projects', $job['repoPage'], $github
            ? ['affiliation' => 'owner,collaborator,organization_member', 'sort' => 'full_name']
            : ['membership' => 'true', 'order_by' => 'id', 'sort' => 'asc']);
        foreach ($items as $item) {
            $repo = projectFromProvider($provider, $item);
            if ($repo !== null) {
                $job['repos'][] = $repo;
            }
        }
        $job['repoPage'] = $next ? $job['repoPage'] + 1 : null;
        return null;
    }

    if ($github && !$job['tips']) {
        if ($job['refPage'] === null) {
            finishProject($job);
            return null;
        }
        [$refs, $next] = listPage($api, $provider, $token, $project['api'] . '/' . $job['refType'], $job['refPage']);
        foreach ($refs as $ref) {
            $sha = $ref['commit']['sha'] ?? '';
            if (!preg_match('/^[a-f0-9]{40,64}$/Di', $sha)) {
                throw new ProviderError(502);
            }
            if (!isset($job['seenTips'][$sha])) {
                $job['tips'][] = $sha;
                $job['seenTips'][$sha] = true;
            }
        }
        if ($next) {
            $job['refPage']++;
        } elseif ($job['refType'] === 'branches') {
            $job['refType'] = 'tags';
            $job['refPage'] = 1;
        } else {
            $job['refPage'] = null;
        }
        return null;
    }

    $params = [
        'since' => gmdate('Y-m-d\TH:i:s\Z', $job['start'] - 1),
        'until' => gmdate('Y-m-d\TH:i:s\Z', $job['end']),
    ];
    $commitsPath = $project['api'] . ($github ? '/commits' : '/repository/commits');
    $params += $github ? ['author' => $account['login'], 'sha' => $job['tips'][0]] : ['all' => 'true'];
    [$items, $next] = listPage($api, $provider, $token, $commitsPath, $job['commitPage'], $params);
    $commits = [];
    foreach ($items as $item) {
        $commit = normalizeCommit($provider, $account, $project, $item, $job);
        if ($commit !== null && !isset($job['seenCommits'][$commit['sha']])) {
            $job['seenCommits'][$commit['sha']] = true;
            $commits[] = $commit;
        }
    }
    if ($next) {
        $job['commitPage']++;
    } elseif ($github) {
        array_shift($job['tips']);
        $job['commitPage'] = 1;
        if (!$job['tips'] && $job['refPage'] === null) {
            finishProject($job);
        }
    } else {
        finishProject($job);
    }
    unset($project['api']);
    return $commits ? ['project' => $project, 'commits' => $commits] : null;
}

function syncBatch(array &$job, array $connections, callable $api): array
{
    $chunks = [];
    $warnings = [];
    $stop = microtime(true) + 2;
    for ($i = 0; $i < 6 && $job['accounts'] && microtime(true) < $stop; $i++) {
        $provider = $job['accounts'][0];
        if ($provider === 'local') {
            if (!$job['repos']) {
                finishProvider($job);
                continue;
            }
            $chunk = scanLocalGit($job, $connections['local'], $warnings);
            if ($chunk !== null) {
                $chunks[] = $chunk;
            }
            continue;
        }
        $project = $job['repos'][0] ?? null;
        $searching = $provider === 'github' && $job['searchWindows'];
        try {
            if ($searching) {
                array_push($chunks, ...searchGitHubCommits($job, $connections[$provider], $api, $warnings));
                continue;
            }
            if ($connections[$provider]['token'] === null) {
                finishProvider($job);
                continue;
            }
            $chunk = syncPage($job, $connections, $api);
            if ($chunk !== null) {
                $chunks[] = $chunk;
            }
        } catch (ProviderError $error) {
            $name = PROVIDERS[$provider]['name'];
            if ($searching && ($error->limited || in_array($error->status, [403, 422], true))) {
                $warnings[] = $error->limited
                    ? 'GitHub account search reached its request limit. Try again after GitHub resets it.'
                    : 'GitHub did not return the account search results for this range.';
                $job['searchWindows'] = [];
                if ($connections[$provider]['token'] === null) {
                    finishProvider($job);
                }
            } elseif ($error->limited) {
                $warnings[] = $name . ' reached its request limit. Sync again when the limit resets.';
                finishProvider($job);
            } elseif ($error->status === 401) {
                $warnings[] = $name . ' rejected the connection. Reconnect the account and sync again.';
                finishProvider($job);
            } elseif ($project !== null && $error->status === 409 && $provider === 'github') {
                finishProject($job);
            } elseif (in_array($error->status, [403, 404, 451], true)) {
                $warnings[] = $project === null
                    ? $name . ' did not grant access to the repository list.'
                    : 'Could not read ' . $project['namespace'] . ' on ' . $name . '.';
                if ($project === null) {
                    finishProvider($job);
                } else {
                    finishProject($job, true);
                }
            } else {
                throw $error;
            }
        }
    }
    $nextProvider = $job['accounts'][0] ?? null;
    return [
        'sequence' => $job['sequence'] + 1, 'chunks' => $chunks, 'warnings' => $warnings,
        'scanned' => $job['scanned'], 'skipped' => $job['skipped'], 'done' => !$job['accounts'],
        'provider' => $nextProvider === 'local' ? 'Local Git' : (PROVIDERS[$nextProvider]['name'] ?? null),
        'searching' => $nextProvider === 'github' && (bool) $job['searchWindows'],
    ];
}
