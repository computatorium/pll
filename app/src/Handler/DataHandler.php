<?php

namespace Handler;

use PDO, PDOException, PDOStatement, Throwable;

/**
 * This class manages the database connection and executes SQL for the handlers.
 * Handlers use {@see self::transaction()} when related changes need to be saved together.
 *
 * @see DataHandler::run()
 */
final class DataHandler
{
    private static PDO $pdo;

    /**
     * This method establishes a connection to the database using the provided configuration.
     * {@see DataHandler::run()} uses this connection for queries.
     * It opens the connection with {@link https://www.php.net/manual/en/pdo.construct.php PDO::__construct()}.
     *
     * @param array $config An associative array containing the database connection parameters:
     * - 'dsn': The Data Source Name (DSN) contains the IP/URL and protocol for the database.
     * - 'username': The username to connect to the database.
     * - 'password': The password to connect to the database.
     * @return void
     * @throws PDOException if the connection fails.
     */
    public static function connect(array $config): void
    {
        // Create a PDO instance with the provided DSN, username, and password.
        self::$pdo = new PDO($config['dsn'], $config['username'], $config['password'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
    }

    /**
     * This method prepares (binds parameters) an SQL statement and executes it against the connected database.
     * {@see DataHandler::rows()} uses this to execute a query before fetching.
     * It attaches each value to its placeholder using {@link https://www.php.net/manual/en/pdostatement.bindvalue.php bindValue()}.
     *
     * @param string $sql The SQL query to execute. For example, "SELECT * FROM users WHERE id = ?".
     * @param array $params An array of values to bind to the SQL statement's placeholders. The values will be bound in the order they appear in the array.
     * @return PDOStatement The executed statement, which can be used to fetch results.
     * @see https://www.php.net/manual/en/pdostatement.bindvalue.php
     */
    public static function run(string $sql, array $params = []): PDOStatement
    {
        $statement = self::$pdo->prepare($sql);
        foreach (array_values($params) as $index => $value) {
            // Bind integers explicitly for clauses such as LIMIT and OFFSET.
            $type = is_int($value) || is_bool($value) ? PDO::PARAM_INT : PDO::PARAM_STR;
            $statement->bindValue($index + 1, $value, $type);
        }

        $statement->execute();
        return $statement;
    }

    /**
     * This method returns all rows as associative arrays.
     * {@see DataHandler::run()} executes the query.
     * It reads the rows with {@link https://www.php.net/manual/en/pdostatement.fetchall.php fetchAll()}.
     *
     * @param string $sql The SQL query to execute.
     * @param array $params The values to bind to the query's placeholders in order.
     * @return list<array> The result rows, or an empty list if there are no rows.
     */
    public static function rows(string $sql, array $params = []): array
    {
        return self::run($sql, $params)->fetchAll();
    }

    /**
     * This method returns the first row as an associative array, or null if there are no rows.
     * {@see DataHandler::run()} executes the query.
     * It reads one row with {@link https://www.php.net/manual/en/pdostatement.fetch.php fetch()}.
     *
     * @param string $sql The SQL query to execute.
     * @param array $params The values to bind to the query's placeholders in order.
     * @return array|null The first result row, or null if there are no rows.
     */
    public static function row(string $sql, array $params = []): ?array
    {
        $row = self::run($sql, $params)->fetch();
        return $row === false ? null : $row;
    }

    /**
     * This method returns the first column of the first row, or null if there are no rows.
     * {@see DataHandler::run()} executes the query.
     * It reads the first column with {@link https://www.php.net/manual/en/pdostatement.fetchcolumn.php fetchColumn()}.
     *
     * @param string $sql The SQL query to execute.
     * @param array $params The values to bind to the query's placeholders in order.
     * @return mixed The first result value, or null if there are no rows.
     * @see https://www.php.net/manual/en/pdostatement.fetchcolumn.php
     */
    public static function value(string $sql, array $params = []): mixed
    {
        $value = self::run($sql, $params)->fetchColumn();
        return $value === false ? null : $value;
    }

    /**
     * This method returns the first column of every row.
     * {@see DataHandler::run()} executes the query.
     *
     * @param string $sql The SQL query to execute.
     * @param array $params The values to bind to the query's placeholders in order.
     * @return list<mixed> The first value from each result row.
     */
    public static function column(string $sql, array $params = []): array
    {
        return self::run($sql, $params)->fetchAll(PDO::FETCH_COLUMN);
    }

    /**
     * This method returns the last insert ID for the current connection.
     * {@see BookHandler::addCopy()} uses the ID after inserting a copy.
     * It reads the ID with {@link https://www.php.net/manual/en/pdo.lastinsertid.php PDO::lastInsertId()}.
     *
     * @return int The last generated ID for the connection.
     */
    public static function lastId(): int
    {
        return (int) self::$pdo->lastInsertId();
    }

    /**
     * This method runs the callback in a transaction and rolls back if the callback throws.
     * {@see BookHandler::addCopy()} uses a transaction to save a copy and its subjects.
     * It starts the transaction with {@link https://www.php.net/manual/en/pdo.begintransaction.php PDO::beginTransaction()}.
     *
     * @param callable $work The operation to run inside the transaction.
     * @return mixed The result of the operation after the transaction commits.
     * @see https://www.php.net/manual/en/pdo.begintransaction.php
     */
    public static function transaction(callable $work): mixed
    {
        self::$pdo->beginTransaction();

        try {
            $result = $work();
        } catch (Throwable $problem) {
            self::$pdo->rollBack();
            throw $problem;
        }

        self::$pdo->commit();
        return $result;
    }

    /**
     * This method makes one ? per value for an IN clause. Callers must handle empty lists.
     * {@see DataHandler::run()} binds the values to these placeholders.
     *
     * @param array $values The values that need placeholders.
     * @return string The comma-separated placeholders, or an empty string for an empty list.
     */
    public static function placeholders(array $values): string
    {
        return implode(', ', array_fill(0, count($values), '?'));
    }

    /**
     * This method checks whether MySQL or MariaDB reported a duplicate key.
     * {@see VolunteerHandler} uses this to handle conflicting inserts.
     *
     * @param PDOException $problem The database exception to check.
     * @return bool Whether the database reported a duplicate key.
     */
    public static function isDuplicateKey(PDOException $problem): bool
    {
        return ($problem->errorInfo[1] ?? null) === 1062;
    }
}
