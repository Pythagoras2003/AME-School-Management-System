<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/auth.php';

ame_require_user();
header('Location: ' . ame_app_url('index.php#users'));
exit;
