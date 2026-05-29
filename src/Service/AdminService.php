<?php

namespace App\Service;

use Doctrine\DBAL\Connection;
use App\Security\DbUserProvider;

class AdminService
{
    public function __construct(
        private readonly Connection $connection,
        private readonly DbUserProvider $userProvider
    ) {
    }

    /* ── LOGS ── */

    /**
     * Get all operation logs with user information.
     */
    public function getAllLogs(int $page = 1, int $limit = 50): array
    {
        $offset = max(0, ($page - 1) * $limit);
        $limitInt = max(1, (int) $limit);
        $offsetInt = max(0, (int) $offset);

        $items = $this->connection->fetchAllAssociative(
            "SELECT log_id, operation_date, operation_type, table_name, record_id, description, user_info, username, user_full_name
             FROM operation_log
             ORDER BY operation_date DESC
             LIMIT $limitInt OFFSET $offsetInt"
        );

        $total = (int) $this->connection->fetchOne('SELECT COUNT(*) FROM operation_log');

        return ['items' => $items, 'total' => $total, 'pages' => max(1, (int) ceil($total / $limit))];
    }

    /**
     * Log an event with user information.
     */
    public function log(string $operationType, string $tableName, ?int $recordId, string $description, string $username = '', string $userFullName = ''): void
    {
        $this->connection->executeStatement(
            'INSERT INTO operation_log (operation_type, table_name, record_id, description, username, user_full_name)
             VALUES (:operation_type, :table_name, :record_id, :description, :username, :user_full_name)',
            [
                'operation_type' => $operationType,
                'table_name' => $tableName,
                'record_id' => $recordId ?? 0,
                'description' => $description,
                'username' => $username,
                'user_full_name' => $userFullName,
            ]
        );
    }

    /* ── USERS MANAGEMENT ── */

    /**
     * Get all users including deleted/blocked.
     */
    public function getAllUsers(): array
    {
        return $this->userProvider->allUsers();
    }

    /**
     * Block a user.
     */
    public function blockUser(int $userId, string $adminUsername, string $adminFullName): void
    {
        $user = $this->userProvider->getUserById($userId);
        if (!$user) {
            throw new \RuntimeException('Пользователь не найден.');
        }
        if ($user->isAdmin()) {
            throw new \RuntimeException('Нельзя заблокировать администратора.');
        }
        if ($user->isBlocked()) {
            throw new \RuntimeException('Пользователь уже заблокирован.');
        }
        if (!$user->isActive()) {
            throw new \RuntimeException('Нельзя заблокировать удалённый аккаунт.');
        }

        $this->userProvider->blockUser($userId);
        $this->log(
            'BLOCK_USER',
            'app_user',
            $userId,
            sprintf('Пользователь %s (%s) заблокирован администратором %s', $user->getUsername(), $user->getFullName(), $adminFullName),
            $adminUsername,
            $adminFullName
        );
        $this->createAutoBackup($adminUsername, 'Блокировка пользователя ' . $user->getUsername());
    }

    /**
     * Unblock a user.
     */
    public function unblockUser(int $userId, string $adminUsername, string $adminFullName): void
    {
        $user = $this->userProvider->getUserById($userId);
        if (!$user) {
            throw new \RuntimeException('Пользователь не найден.');
        }
        if (!$user->isBlocked()) {
            throw new \RuntimeException('Пользователь не заблокирован.');
        }

        $this->userProvider->unblockUser($userId);
        $this->log(
            'UNBLOCK_USER',
            'app_user',
            $userId,
            sprintf('Пользователь %s (%s) разблокирован администратором %s', $user->getUsername(), $user->getFullName(), $adminFullName),
            $adminUsername,
            $adminFullName
        );
        $this->createAutoBackup($adminUsername, 'Разблокировка пользователя ' . $user->getUsername());
    }

    /* ── BACKUP ── */

    /**
     * Get all backups ordered by creation date.
     */
    public function getAllBackups(): array
    {
        return $this->connection->fetchAllAssociative(
            'SELECT id, created_at, is_manual, label FROM backup ORDER BY created_at DESC'
        );
    }

    /**
     * Create an automatic backup with a descriptive label.
     */
    public function createAutoBackup(string $adminUsername, string $reason): int
    {
        $data = $this->collectBackupData();
        $label = sprintf('Авто: %s (%s)', $reason, date('d.m.Y H:i:s'));

        return (int) $this->connection->fetchOne(
            'INSERT INTO backup (is_manual, label, data) VALUES (FALSE, :label, :data::jsonb) RETURNING id',
            ['label' => $label, 'data' => json_encode($data, JSON_UNESCAPED_UNICODE)]
        );
    }

    /**
     * Create a manual backup initiated by admin.
     */
    public function createManualBackup(string $adminUsername, string $label = ''): int
    {
        $data = $this->collectBackupData();
        $finalLabel = $label ?: sprintf('Ручное резервное копирование (%s)', date('d.m.Y H:i:s'));

        $id = (int) $this->connection->fetchOne(
            'INSERT INTO backup (is_manual, label, data) VALUES (TRUE, :label, :data::jsonb) RETURNING id',
            ['label' => $finalLabel, 'data' => json_encode($data, JSON_UNESCAPED_UNICODE)]
        );

        $this->log(
            'CREATE_BACKUP',
            'backup',
            $id,
            sprintf('Создана резервная копия: %s (администратор: %s)', $finalLabel, $adminUsername),
            $adminUsername,
            ''
        );

        return $id;
    }

    /**
     * Restore database from a backup.
     *
     * Rewritten from scratch to fix critical issues:
     *
     * 1. FK violations during DELETE — tables are now deleted in strict
     *    child-first order so no RESTRICT constraint is violated.
     *
     * 2. TRUNCATE / DISABLE TRIGGER require table-ownership privileges
     *    which the application DB user does not have.  Both commands are
     *    eliminated in favor of DELETE + smart data-manipulation to bypass
     *    triggers.  This also avoids the "current transaction is aborted"
     *    cascade that masked the real permission error.
     *
     * 3. trg_order_date_check blocks INSERT of orders with past dates and
     *    active status.  Solution: insert all orders with status='Выполнен'
     *    (past dates are allowed for terminal statuses), then UPDATE each
     *    order to its real status BEFORE inserting reserved_products —
     *    this way trg_close_order_reservations has no rows to damage.
     *
     * 4. trg_payment_status overrides status/is_fully_paid on INSERT.
     *    Solution: the post-INSERT UPDATE also restores these columns.
     *
     * 5. BOOLEAN columns receive explicit ::boolean cast; string booleans
     *    from old backups are normalised to native PHP bool first.
     *    JSONB columns receive explicit ::jsonb cast.
     *
     * 6. collectBackupData() now preserves native PHP types instead of
     *    casting everything to string (which turned false → "", an
     *    invalid PostgreSQL boolean literal).
     *
     * 7. A safety auto-backup is created before each restore.
     */
    public function restoreBackup(int $backupId, string $adminUsername): void
    {
        /* ── Step 1: Fetch the backup record ── */
        $backup = $this->connection->fetchAssociative(
            'SELECT id, label, data FROM backup WHERE id = :id',
            ['id' => $backupId]
        );
        if (!$backup) {
            throw new \RuntimeException('Резервная копия не найдена.');
        }

        $data = json_decode($backup['data'], true);
        if (!is_array($data)) {
            throw new \RuntimeException('Данные резервной копии повреждены.');
        }

        /* ── Step 2: Create a safety auto-backup before restore ── */
        $this->createAutoBackup(
            $adminUsername,
            sprintf('Автокопия перед восстановлением #%d', $backupId)
        );

        /* ── Step 3: Retrieve column type metadata for SQL type casting ── */
        $columnTypes = $this->getColumnTypes();

        /* ── Step 4: Perform the restore inside a transaction ── */
        $this->connection->transactional(function () use ($data, $columnTypes) {

            // 4a. Delete all data in strict child-first order.
            //     This guarantees no ON DELETE RESTRICT constraint is violated.
            //     (ON DELETE CASCADE children are also deleted explicitly for clarity.)
            foreach (self::DELETE_ORDER as $table) {
                $this->connection->executeStatement('DELETE FROM ' . $table);
            }

            // 4b. Insert independent parent tables (no FK dependencies).
            foreach (self::PARENT_TABLES as $table) {
                if (!isset($data[$table]) || !is_array($data[$table])) {
                    continue;
                }
                foreach ($data[$table] as $row) {
                    $this->insertRow($table, $row, $columnTypes[$table] ?? []);
                }
                $this->resetIdentitySequence($table);
            }

            // 4c. Insert Orders with a SAFE intermediate status.
            //
            //     The trigger trg_order_date_check rejects past event_dates
            //     when status is active ('В обработке', 'Забронирован').
            //     But past dates ARE allowed when status IN ('Выполнен','Отменен').
            //     → We INSERT with status='Выполнен' so the date check always passes.
            //
            //     The trigger trg_payment_status may then override status
            //     to 'Забронирован' (if prepayment > 0) and recalculate
            //     is_fully_paid.  Both are corrected in step 4d.
            if (isset($data['orders']) && is_array($data['orders'])) {
                foreach ($data['orders'] as $row) {
                    $safeRow = $row;
                    $safeRow['status'] = 'Выполнен';
                    $this->insertRow('orders', $safeRow, $columnTypes['orders'] ?? []);
                }
                $this->resetIdentitySequence('orders');

                // 4d. Fix Orders — restore the real status and is_fully_paid.
                //
                //     This UPDATE runs BEFORE reserved_products are inserted,
                //     so trg_close_order_reservations has nothing to delete
                //     or modify in product_stock.
                //
                //     trg_order_date_check: only fires when event_date changes
                //       — we keep the date, so the check is skipped.
                //     trg_prevent_edit_cancelled_order: only blocks if
                //       OLD.status = 'Отменен' — our intermediate status is
                //       'Выполнен' or 'Забронирован', so the guard passes.
                //     trg_payment_status: only fires on UPDATE OF
                //       prepayment_amount, total_cost — we don't touch those,
                //       so the trigger does not fire.
                //     trg_log_order_status_change: logs the change (harmless).
                //     trg_close_order_reservations: fires for transitions
                //       to 'Выполнен' or 'Отменен', but no reserved_products
                //       exist yet → no side effects.
                foreach ($data['orders'] as $row) {
                    $this->connection->executeStatement(
                        'UPDATE orders SET status = :status, is_fully_paid = :is_fully_paid::boolean WHERE order_id = :order_id',
                        [
                            'status'        => $row['status'] ?? 'В обработке',
                            'is_fully_paid' => (int) $this->normalizeBoolean($row['is_fully_paid'] ?? false),
                            'order_id'      => $row['order_id'],
                        ]
                    );
                }
            }

            // 4e. Insert remaining child tables (after Orders are fully set up).
            foreach (self::CHILD_TABLES as $table) {
                if (!isset($data[$table]) || !is_array($data[$table])) {
                    continue;
                }
                foreach ($data[$table] as $row) {
                    $this->insertRow($table, $row, $columnTypes[$table] ?? []);
                }
                $this->resetIdentitySequence($table);
            }
        });

        /* ── Step 5: Log the operation ── */
        $this->log(
            'RESTORE_BACKUP',
            'backup',
            $backupId,
            sprintf('Восстановлена резервная копия ID:%d (администратор: %s)', $backupId, $adminUsername),
            $adminUsername,
            ''
        );
    }

    /**
     * Delete a backup.
     */
    public function deleteBackup(int $backupId, string $adminUsername): void
    {
        $backup = $this->connection->fetchAssociative(
            'SELECT id, label FROM backup WHERE id = :id',
            ['id' => $backupId]
        );
        if (!$backup) {
            throw new \RuntimeException('Резервная копия не найдена.');
        }

        $this->connection->executeStatement(
            'DELETE FROM backup WHERE id = :id',
            ['id' => $backupId]
        );

        $this->log(
            'DELETE_BACKUP',
            'backup',
            $backupId,
            sprintf('Удалена резервная копия: %s (администратор: %s)', $backup['label'], $adminUsername),
            $adminUsername,
            ''
        );
    }

    /* ────────────────────────────────────────────────────────────────
     *  PRIVATE HELPERS — backup/restore internals
     * ──────────────────────────────────────────────────────────────── */

    /**
     * Deletion order — children first, parents last.
     *
     * This order guarantees that no ON DELETE RESTRICT constraint is
     * violated when we issue DELETE FROM on each table sequentially.
     * Tables with ON DELETE CASCADE children are also listed explicitly
     * for clarity (the CASCADE would handle them, but being explicit
     * avoids any ambiguity).
     *
     * FK graph (RESTRICT only):
     *   client    ← Orders (RESTRICT)
     *   manager   ← Orders (RESTRICT), Supplier_Request (RESTRICT)
     *   product   ← Recipe (RESTRICT), Request_Details (RESTRICT)
     *   supplier  ← Supplier_Request (RESTRICT)
     */
    private const DELETE_ORDER = [
        'reserved_products',   // → orders, product
        'request_details',     // → supplier_request, product
        'order_details',       // → dish, orders
        'recipe',              // → product, dish
        'product_stock',       // → product
        'supplier_request',    // → manager, supplier, orders
        'operation_log',       // (no FK)
        'orders',              // → client, manager
        'dish',                // (children already deleted)
        'product',             // (children already deleted)
        'client',              // (children already deleted)
        'manager',             // (children already deleted)
        'supplier',            // (children already deleted)
        'app_user',            // (no FK references from above)
    ];

    /**
     * Parent tables — no FK dependencies, inserted first.
     *
     * Order: truly independent tables first, then those that depend
     * only on other parents already listed above them.
     */
    private const PARENT_TABLES = [
        'app_user',            // no FK
        'client',              // no FK
        'manager',             // no FK
        'supplier',            // no FK
        'product',             // no FK
        'dish',                // no FK
        'product_stock',       // → product (listed above)
    ];

    /**
     * Child tables — inserted after Orders are fully set up.
     *
     * Order respects FK dependencies:
     *   order_details      → dish, orders
     *   recipe             → product, dish
     *   supplier_request   → manager, supplier, orders
     *   request_details    → supplier_request, product
     *   reserved_products  → orders, product
     *   operation_log      → (no FK)
     */
    private const CHILD_TABLES = [
        'order_details',
        'recipe',
        'supplier_request',
        'request_details',
        'reserved_products',
        'operation_log',
    ];

    /**
     * Mapping: table → identity column name (for sequence reset).
     * Tables with composite PKs or non-identity PKs (product_stock) are omitted.
     */
    private const IDENTITY_COLUMNS = [
        'app_user'           => 'id',
        'client'             => 'client_id',
        'manager'            => 'manager_id',
        'dish'               => 'dish_id',
        'product'            => 'product_id',
        'supplier'           => 'supplier_id',
        'orders'             => 'order_id',
        'supplier_request'   => 'request_id',
        'reserved_products'  => 'reservation_id',
        'operation_log'      => 'log_id',
        'backup'             => 'id',
    ];

    /**
     * Normalise a value to a PHP boolean.
     *
     * Handles both native PHP booleans (new backups) and string
     * representations from old backups:  "", "0", "f", "false" → false;
     * "1", "t", "true", "yes" → true.
     */
    private function normalizeBoolean(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_string($value)) {
            return in_array(strtolower($value), ['1', 'true', 't', 'yes'], true);
        }
        return (bool) $value;
    }

    /**
     * Query PostgreSQL information_schema for column data types.
     *
     * Results are cached in a static variable for the lifetime of the PHP
     * request so that repeated calls do not hit the DB again.
     *
     * @return array<string, array<string, string>>  [table => [column => data_type]]
     */
    private function getColumnTypes(): array
    {
        static $cache = null;
        if ($cache !== null) {
            return $cache;
        }

        $rows = $this->connection->fetchAllAssociative(
            "SELECT table_name, column_name, data_type
             FROM information_schema.columns
             WHERE table_schema = 'public'
             ORDER BY table_name, ordinal_position"
        );

        $cache = [];
        foreach ($rows as $row) {
            $cache[$row['table_name']][$row['column_name']] = $row['data_type'];
        }
        return $cache;
    }

    /**
     * Insert a single row into a table with proper SQL type casting.
     *
     * - JSONB/JSON columns: explicit ::jsonb cast so string params are
     *   interpreted as JSON.
     * - BOOLEAN columns: value is normalised (handles legacy string
     *   booleans from old backups) and cast with ::boolean.
     * - All other types: PostgreSQL implicit coercion (works for
     *   INTEGER, NUMERIC, VARCHAR, DATE, TIMESTAMP).
     */
    private function insertRow(string $table, array $row, array $columnTypes): void
    {
        $columns      = [];
        $placeholders = [];
        $params       = [];

        $paramIndex = 0;
        foreach ($row as $col => $value) {
            $columns[] = '"' . $col . '"';

            if ($value === null) {
                $placeholders[] = 'NULL';
            } else {
                $dataType  = $columnTypes[$col] ?? null;
                $paramName = 'p' . $paramIndex++;
                $cast      = '';

                if ($dataType === 'jsonb' || $dataType === 'json') {
                    $cast = '::jsonb';
                } elseif ($dataType === 'boolean') {
                    // Normalise legacy string booleans from old backups,
                    // then convert to integer 0/1 so that PDO/Doctrine DBAL
                    // does not turn PHP false → "" (empty string) which
                    // PostgreSQL rejects as invalid boolean syntax.
                    $value = (int) $this->normalizeBoolean($value);
                    $cast = '::boolean';
                }

                $placeholders[] = ':' . $paramName . $cast;
                $params[$paramName] = $value;
            }
        }

        $sql = sprintf(
            'INSERT INTO %s (%s) OVERRIDING SYSTEM VALUE VALUES (%s)',
            $table,
            implode(', ', $columns),
            implode(', ', $placeholders)
        );

        $this->connection->executeStatement($sql, $params);
    }

    /**
     * Reset the identity sequence for a table to MAX(pk) after data insertion.
     *
     * If the table is empty the sequence is set so that the next INSERT
     * receives id = 1 (setval with is_called = false).
     */
    private function resetIdentitySequence(string $table): void
    {
        $pkCol = self::IDENTITY_COLUMNS[$table] ?? null;
        if ($pkCol === null) {
            return;
        }

        $maxId = (int) $this->connection->fetchOne(
            sprintf('SELECT COALESCE(MAX(%s), 0) FROM %s', $pkCol, $table)
        );

        $seqName = $table . '_' . $pkCol . '_seq';

        if ($maxId > 0) {
            $this->connection->executeStatement(
                sprintf("SELECT setval('%s', :max)", $seqName),
                ['max' => $maxId]
            );
        } else {
            // Empty table — next nextval() should return 1
            $this->connection->executeStatement(
                sprintf("SELECT setval('%s', 1, false)", $seqName)
            );
        }
    }

    /**
     * Collect all database data for backup.
     *
     * Preserves native PHP types (bool, int, float, string, null) instead of
     * casting everything to string.  This is critical for:
     *  - BOOLEAN columns: (string) false === "" which is NOT a valid
     *    PostgreSQL boolean literal; preserving native bool fixes this.
     *  - JSONB columns: native string value is kept as-is for accurate
     *    round-trip through json_encode → json_decode → INSERT … ::jsonb.
     */
    private function collectBackupData(): array
    {
        $tables = [
            'app_user',
            'client',
            'manager',
            'dish',
            'product',
            'supplier',
            'orders',
            'order_details',
            'recipe',
            'supplier_request',
            'request_details',
            'product_stock',
            'reserved_products',
            'operation_log',
        ];

        $data = [];
        foreach ($tables as $table) {
            try {
                $rows = $this->connection->fetchAllAssociative("SELECT * FROM $table");
                $data[$table] = array_map(function ($row) {
                    $converted = [];
                    foreach ($row as $key => $value) {
                        // Preserve native PHP types — do NOT cast to string.
                        // Doctrine DBAL returns: bool → bool, int → int,
                        // numeric → string (precision-safe), jsonb → string,
                        // date/timestamp → string, null → null.
                        $converted[$key] = $value;
                    }
                    return $converted;
                }, $rows);
            } catch (\Throwable $e) {
                $data[$table] = [];
            }
        }

        return $data;
    }
}
