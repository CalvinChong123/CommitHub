<?php

declare(strict_types=1);

$_GET['action'] = 'oauth-callback';
$_GET['provider'] = 'gitlab';
require __DIR__ . '/api.php';
