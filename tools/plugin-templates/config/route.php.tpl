<?php

declare(strict_types=1);

use Webman\Route;

require __DIR__ . '/route.generated.php';

Route::disableDefaultRoute('{{NAMESPACE_STEM}}');
