<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Migration;

/** 迁移 SQL 的词法单元；text 保留原始字节，顺序拼接可还原整份 SQL。 */
final readonly class SqlToken
{
    public const SPACE = 'space';
    public const COMMENT = 'comment';
    /** MySQL 的感叹号注释会被服务器当作语句执行，必须与普通注释区分。 */
    public const EXECUTABLE = 'executable';
    public const STRING = 'string';
    public const QUOTED = 'quoted';
    public const WORD = 'word';
    public const NUMBER = 'number';
    public const SYMBOL = 'symbol';

    public function __construct(
        public string $kind,
        public string $text,
    ) {
    }

    public function isBlank(): bool
    {
        return $this->kind === self::SPACE || $this->kind === self::COMMENT;
    }

    public function isSymbol(string $symbol): bool
    {
        return $this->kind === self::SYMBOL && $this->text === $symbol;
    }

    public function isWord(string $word): bool
    {
        return $this->kind === self::WORD && strcasecmp($this->text, $word) === 0;
    }
}
