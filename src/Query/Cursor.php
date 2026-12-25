<?php

namespace OakStack\LaravelReportBuilder\Query;

use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use PDO;
use Pdo\Mysql;

/**
 * Reads a result row by row. cursor() alone is not enough: the drivers of MySQL and PostgreSQL load
 * the whole result into memory before they return the first row.
 */
final class Cursor
{
    /** @param  callable(object): void  $row */
    public static function each(Builder $query, callable $row): void
    {
        /** @var Connection $connection */
        $connection = $query->getConnection();

        match ($connection->getDriverName()) {
            'mysql', 'mariadb' => self::unbuffered($connection, $query, $row),
            'pgsql' => self::inPortions($connection, $query, $row),
            default => self::plain($query, $row),
        };
    }

    private static function plain(Builder $query, callable $row): void
    {
        foreach ($query->cursor() as $record) {
            $row($record);
        }
    }

    private static function unbuffered(Connection $connection, Builder $query, callable $row): void
    {
        $attribute = class_exists(Mysql::class)
            ? Mysql::ATTR_USE_BUFFERED_QUERY
            : PDO::MYSQL_ATTR_USE_BUFFERED_QUERY;
        $pdo = $connection->getReadPdo();
        $before = $pdo->getAttribute($attribute);
        $pdo->setAttribute($attribute, false);

        try {
            self::plain($query, $row);
        } finally {
            $pdo->setAttribute($attribute, $before);
        }
    }

    private static function inPortions(Connection $connection, Builder $query, callable $row): void
    {
        $connection->transaction(function () use ($connection, $query, $row) {
            $name = 'report_'.bin2hex(random_bytes(4));
            $connection->statement("declare {$name} no scroll cursor for {$query->toSql()}", $connection->prepareBindings($query->getBindings()));

            while ($records = $connection->select("fetch 500 from {$name}", useReadPdo: false)) {
                array_walk($records, fn (object $record) => $row($record));
            }

            $connection->statement("close {$name}");
        });
    }
}
