<?php

declare(strict_types=1);

namespace Sandadmin\Module\OpenPlatform;

use Sandadmin\Application\Error\ErrorText;

/** Webhook 订阅。secret_box 为主密钥包裹密文；failure_count 达阈值后 status 置 2 停用。 */
final class WebhookSubscription
{
    /** @param list<string> $topics */
    public function __construct(
        public readonly string $id,
        public readonly string $orgKey,
        public readonly string $targetUrl,
        public readonly array $topics,
        public readonly string $secretBox,
        public int $status,
        public int $failureCount,
    ) {
        if (preg_match('/^[a-z0-9][a-z0-9_.-]{0,63}$/', $orgKey) !== 1) {
            throw new \InvalidArgumentException(ErrorText::detail('org_key_format_invalid'));
        }
    }

    public function matches(string $topic): bool
    {
        foreach ($this->topics as $rule) {
            if ($rule === '*' || $rule === $topic) {
                return true;
            }
            if (str_ends_with($rule, '.*') && str_starts_with($topic, substr($rule, 0, -1))) {
                return true;
            }
        }
        return false;
    }
}
