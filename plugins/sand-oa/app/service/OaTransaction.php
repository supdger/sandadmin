<?php

declare(strict_types=1);

namespace plugin\sandoa\app\service;

use PDO;

/** 事务边界：已在外层事务内时加入同事务，不提前提交。 */
final class OaTransaction
{
    /** @template T @param callable():T $work @return T */
    public static function run(PDO $pdo, callable $work): mixed
    {
        if ($pdo->inTransaction()) {
            return $work();
        }
        $pdo->beginTransaction();
        try {
            $result = $work();
            $pdo->commit();

            return $result;
        } catch (\Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $error;
        }
    }
}
