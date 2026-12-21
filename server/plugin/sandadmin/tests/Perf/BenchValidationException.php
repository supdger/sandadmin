<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Perf;

use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Domain\Exception\DomainException;
use Sandadmin\Module\Org\OrgException;

/** 把 OrgInput 的模块异常收成契约 422，供无库校验负例测量。 */
final class BenchValidationException extends DomainException
{
    public function __construct(OrgException $error)
    {
        $fields = [];
        foreach ($error->fields as $field => $messages) {
            $fields[$field] = implode('；', $messages);
        }
        parent::__construct($error->getMessage(), ErrorCodeRegistry::VALIDATION_FAILED, $fields, 422, $error);
    }
}
