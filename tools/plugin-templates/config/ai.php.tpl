<?php

declare(strict_types=1);

use {{NAMESPACE}}\AiExtension;

return [
    'extensions' => [
        static fn (): AiExtension => new AiExtension(),
    ],
];
