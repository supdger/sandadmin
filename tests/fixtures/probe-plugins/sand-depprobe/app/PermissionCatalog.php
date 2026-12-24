<?php

declare(strict_types=1);

namespace plugin\sanddepprobe\app;

// 宿主构建期只扫描 app/ 里的权限注解；业务控制器仍在 src/。
final class PermissionCatalog
{
    #[Permission('示例记录', 'sand_depprobe:record:read')]
    public function recordRead(): void
    {
    }
}
