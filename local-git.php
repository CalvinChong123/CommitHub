<?php

declare(strict_types=1);

function localGitRoot(): string
{
    return dirname(__DIR__);
}

function localGitPathKey(string $path): string
{
    $path = rtrim(str_replace('\\', '/', $path), '/');
    return PHP_OS_FAMILY === 'Windows' ? strtolower($path) : $path;
}

function localGitDirectory(string $path, string $root): ?string
{
    if (str_contains($path, "\0")) {
        return null;
    }
    $resolved = realpath($path);
    if ($resolved === false || !is_dir($resolved)) {
        return null;
    }
    $key = localGitPathKey($resolved);
    $base = localGitPathKey($root);
    return $key === $base || str_starts_with($key, $base . '/') ? $resolved : null;
}

function runLocalGit(string $directory, array $args, callable $read): mixed
{
    $git = 'git';
    $laragonGit = dirname(__DIR__, 2) . '/bin/git/cmd/git.exe';
    $installedGit = (getenv('ProgramFiles') ?: 'C:/Program Files') . '/Git/cmd/git.exe';
    if (PHP_OS_FAMILY === 'Windows') {
        if (is_file($installedGit)) {
            $git = $installedGit;
        } elseif (is_file($laragonGit)) {
            $git = $laragonGit;
        }
    }
    $env = array_filter(getenv(), static fn ($key): bool => !str_starts_with(strtoupper($key), 'GIT_'), ARRAY_FILTER_USE_KEY);
    $env += ['GIT_TERMINAL_PROMPT' => '0', 'GIT_NO_LAZY_FETCH' => '1', 'GIT_OPTIONAL_LOCKS' => '0', 'GIT_ALLOW_PROTOCOL' => ''];
    $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    $process = @proc_open([$git, '--no-pager', '-C', $directory, ...$args], [
        ['file', $null, 'r'], ['pipe', 'w'], ['file', $null, 'w'],
    ], $pipes, null, $env, ['bypass_shell' => true]);
    if (!is_resource($process)) {
        return null;
    }
    try {
        $result = $read($pipes[1]);
    } finally {
        fclose($pipes[1]);
        $exit = proc_close($process);
    }
    return $exit === 0 ? $result : null;
}

function localGitRepos(string $root): array
{
    $repos = [];
    foreach (new FilesystemIterator($root, FilesystemIterator::SKIP_DOTS) as $entry) {
        $path = localGitDirectory($entry->getPathname(), $root);
        if ($path !== null && (file_exists($path . '/.git') || is_file($path . '/HEAD'))) {
            $repos[localGitPathKey($path)] = $path;
        }
    }
    ksort($repos, SORT_NATURAL | SORT_FLAG_CASE);
    if (file_exists($root . '/.git') || is_file($root . '/HEAD')) {
        array_unshift($repos, $root);
    }
    return array_values($repos);
}

function localGitSettings(array $data): array
{
    $value = $data['directory'] ?? '';
    $directory = is_string($value) ? localGitDirectory(trim($value), localGitRoot()) : null;
    if ($directory === null) {
        throw new AppError('Choose an existing directory inside ' . localGitRoot() . '.', 422);
    }
    if (runLocalGit($directory, ['--version'], 'stream_get_contents') === null) {
        throw new AppError('CommitHub could not run Git on this computer.', 422);
    }
    if (!localGitRepos($directory)) {
        throw new AppError('Choose a Git repository or a directory containing Git repositories.', 422);
    }
    $value = $data['emails'] ?? '';
    $emails = is_string($value) ? trim($value) : '';
    if ($emails === '') {
        $emails = trim(runLocalGit($directory, ['config', '--global', '--get', 'user.email'], 'stream_get_contents') ?? '');
    }
    $addresses = preg_split('/[,;\s]+/', $emails, -1, PREG_SPLIT_NO_EMPTY);
    $normalized = normalizedEmails($addresses);
    if (!$normalized || count($normalized) > 20 || array_diff(array_map('strtolower', $addresses), $normalized)) {
        throw new AppError('Enter up to 20 valid Git author email addresses, separated by commas.', 422);
    }
    return ['directory' => $directory, 'emails' => $normalized];
}

function scanLocalGit(array &$job, array $settings, array &$warnings): ?array
{
    $path = $job['repos'][0];
    $repo = localGitDirectory($path, $settings['directory']);
    $metadata = $repo === null ? null : runLocalGit($repo, ['rev-parse', '--path-format=absolute', '--git-dir', '--git-common-dir'], 'stream_get_contents');
    $dirs = $metadata === null ? [] : preg_split('/\r?\n/', trim($metadata));
    if (count($dirs) !== 2 || localGitDirectory($dirs[0], localGitRoot()) === null
        || ($common = localGitDirectory($dirs[1], localGitRoot())) === null) {
        $warnings[] = 'Could not open the local repository ' . basename($path) . '.';
        finishProject($job, true);
        return null;
    }
    $id = hash('sha256', localGitPathKey($common));
    if (isset($job['localSeen'][$id])) {
        array_shift($job['repos']);
        return null;
    }
    $zone = new DateTimeZone($job['timezone']);
    $commits = runLocalGit($repo, [
        'log', '--all', '--no-show-signature', '--no-notes', '--no-color', '--encoding=UTF-8',
        '--since-as-filter=@' . $job['start'], '--format=%H%x09%ct%x09%ae%x09%aE%x09%s', '--',
    ], static function ($stream) use ($job, $settings, $zone): array {
        $commits = [];
        while (($line = fgets($stream)) !== false) {
            $fields = explode("\t", rtrim($line, "\r\n"), 5);
            if (count($fields) !== 5) {
                continue;
            }
            [$sha, $stamp, $email, $mappedEmail, $message] = $fields;
            $timestamp = (int) $stamp;
            if ($timestamp < $job['start'] || $timestamp >= $job['end']
                || !preg_match('/^[a-f0-9]{40,64}$/D', $sha)
                || !array_intersect([strtolower($email), strtolower($mappedEmail)], $settings['emails'])) {
                continue;
            }
            $date = (new DateTimeImmutable('@' . $timestamp))->setTimezone($zone);
            $commits[] = ['date' => $date->format('Y-m-d'), 'timestamp' => $timestamp, 'sha' => $sha,
                'message' => trim($message) !== '' ? trim($message) : '(No commit message)', 'url' => null];
        }
        return $commits;
    });
    if ($commits === null) {
        $warnings[] = 'Could not read commit history in ' . basename($path) . '.';
        finishProject($job, true);
        return null;
    }
    $job['localSeen'][$id] = true;
    finishProject($job);
    $name = basename($repo);
    return $commits ? ['project' => ['id' => $id, 'provider' => 'Local Git', 'name' => $name,
        'namespace' => str_replace('\\', '/', substr($repo, strlen(localGitRoot()) + 1)) ?: $name, 'url' => null],
        'commits' => $commits] : null;
}
