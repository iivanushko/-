<?php

namespace App\Service;

use App\Entity\AppUser;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\SecurityBundle\Security;

class UserActionLogger
{
    public function __construct(
        private readonly Connection $connection,
        private readonly Security $security
    ) {
    }

    /**
     * Log an operation with current user information.
     */
    public function log(string $operationType, string $tableName, ?int $recordId, string $description): void
    {
        $user = $this->security->getUser();
        $username = '';
        $userFullName = '';

        if ($user instanceof AppUser) {
            $username = $user->getUserIdentifier();
            $userFullName = $user->getFullName();
        }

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

    /**
     * Get current user info for logging.
     */
    public function getCurrentUserInfo(): array
    {
        $user = $this->security->getUser();
        if ($user instanceof AppUser) {
            return [
                'username' => $user->getUserIdentifier(),
                'full_name' => $user->getFullName(),
            ];
        }
        return ['username' => '', 'full_name' => ''];
    }
}
