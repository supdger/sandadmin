<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db;

/** 数据库拓扑故障与写入结果不明分类。 */
final class DatabaseFailure extends \RuntimeException
{
    public function __construct(
        string $category,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($category, 0, $previous);
        $this->category = $category;
    }

    public readonly string $category;

    public static function dependencyUnavailable(?\Throwable $previous = null): self
    {
        return new self('DEPENDENCY_UNAVAILABLE', $previous);
    }

    public static function writeOutcomeUnknown(?\Throwable $previous = null): self
    {
        return new self('WRITE_OUTCOME_UNKNOWN', $previous);
    }

    public static function isConnectionFailure(\Throwable $error): bool
    {
        $previous = $error;
        while ($previous instanceof \Throwable) {
            if ($previous instanceof \PDOException && PdoError::isConnectionFailure($previous)) {
                return true;
            }
            $previous = $previous->getPrevious();
        }

        return false;
    }

    public static function isReadOnlyFailure(\Throwable $error): bool
    {
        $previous = $error;
        while ($previous instanceof \Throwable) {
            if ($previous instanceof \PDOException && PdoError::isReadOnlyFailure($previous)) {
                return true;
            }
            $previous = $previous->getPrevious();
        }

        return false;
    }

    public static function conflictOrTimeout(\Throwable $error): bool
    {
        $previous = $error;
        while ($previous instanceof \Throwable) {
            if ($previous instanceof \PDOException && PdoError::isConflictOrTimeout($previous)) {
                return true;
            }
            $previous = $previous->getPrevious();
        }

        return false;
    }
}
