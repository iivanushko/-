<?php

namespace App\Security;

use App\Entity\AppUser;
use Doctrine\DBAL\Connection;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException;
use Symfony\Component\Security\Core\Exception\UnsupportedUserException;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\PasswordUpgraderInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Core\User\UserProviderInterface;

class DbUserProvider implements UserProviderInterface, PasswordUpgraderInterface
{
    public function __construct(private readonly Connection $connection)
    {
    }

    public function loadUserByIdentifier(string $identifier): UserInterface
    {
        $row = $this->connection->fetchAssociative(
            'SELECT id, username, password, full_name, roles, is_active, is_blocked, was_blocked FROM app_user WHERE username = :username',
            ['username' => $identifier]
        );

        if (!$row) {
            throw new UserNotFoundException(sprintf('Пользователь "%s" не найден.', $identifier));
        }

        if (!(bool) $row['is_active']) {
            throw new UserNotFoundException(sprintf('Пользователь "%s" не найден.', $identifier));
        }

        if ((bool) $row['is_blocked']) {
            throw new CustomUserMessageAccountStatusException('Ваш аккаунт заблокирован администратором. Обратитесь к администратору системы для выяснения причин блокировки.');
        }

        return $this->hydrateUser($row);
    }

    public function refreshUser(UserInterface $user): UserInterface
    {
        if (!$user instanceof AppUser) {
            throw new UnsupportedUserException(sprintf('Instances of "%s" are not supported.', get_class($user)));
        }

        return $this->loadUserByIdentifier($user->getUserIdentifier());
    }

    public function supportsClass(string $class): bool
    {
        return $class === AppUser::class || is_subclass_of($class, AppUser::class);
    }

    public function upgradePassword(PasswordAuthenticatedUserInterface $user, string $newHashedPassword): void
    {
        if (!$user instanceof AppUser) {
            return;
        }

        $this->connection->executeStatement(
            'UPDATE app_user SET password = :password WHERE id = :id',
            ['password' => $newHashedPassword, 'id' => $user->getId()]
        );
    }

    /**
     * Create a new user in the database.
     */
    public function createUser(string $username, string $hashedPassword, string $fullName, array $roles = ['ROLE_MANAGER']): void
    {
        $this->connection->executeStatement(
            'INSERT INTO app_user (username, password, full_name, roles) VALUES (:username, :password, :full_name, :roles::jsonb)',
            [
                'username' => $username,
                'password' => $hashedPassword,
                'full_name' => $fullName,
                'roles' => json_encode(array_values($roles)),
            ]
        );
    }

    /**
     * Check if a username (email) already exists (including inactive and blocked).
     */
    public function usernameExists(string $username): bool
    {
        return (bool) $this->connection->fetchOne(
            'SELECT 1 FROM app_user WHERE username = :username',
            ['username' => $username]
        );
    }

    /**
     * Check if a username exists among active (non-deleted) users.
     */
    public function activeUsernameExists(string $username, ?int $excludeId = null): bool
    {
        $sql = 'SELECT 1 FROM app_user WHERE username = :username AND is_active = TRUE';
        $params = ['username' => $username];
        if ($excludeId !== null) {
            $sql .= ' AND id <> :id';
            $params['id'] = $excludeId;
        }
        return (bool) $this->connection->fetchOne($sql, $params);
    }

    /**
     * Check if a username exists among blocked users (cannot re-register with blocked email).
     */
    public function blockedUsernameExists(string $username): bool
    {
        return (bool) $this->connection->fetchOne(
            'SELECT 1 FROM app_user WHERE username = :username AND is_blocked = TRUE',
            ['username' => $username]
        );
    }

    /**
     * Soft-delete a user account (mark as inactive). All actions preserved.
     */
    public function deleteUser(int $userId): void
    {
        $this->connection->executeStatement(
            'UPDATE app_user SET is_active = FALSE, is_blocked = FALSE WHERE id = :id',
            ['id' => $userId]
        );
    }

    /**
     * Block a user account.
     */
    public function blockUser(int $userId): void
    {
        $this->connection->executeStatement(
            'UPDATE app_user SET is_blocked = TRUE WHERE id = :id',
            ['id' => $userId]
        );
    }

    /**
     * Unblock a user account and set was_blocked flag.
     */
    public function unblockUser(int $userId): void
    {
        $this->connection->executeStatement(
            'UPDATE app_user SET is_blocked = FALSE, was_blocked = TRUE WHERE id = :id',
            ['id' => $userId]
        );
    }

    /**
     * @return AppUser[]
     */
    public function allUsers(): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT id, username, password, full_name, roles, is_active, is_blocked, was_blocked FROM app_user ORDER BY id'
        );

        return array_map(fn (array $row) => $this->hydrateUser($row), $rows);
    }

    /**
     * Get a single user by ID.
     */
    public function getUserById(int $id): ?AppUser
    {
        $row = $this->connection->fetchAssociative(
            'SELECT id, username, password, full_name, roles, is_active, is_blocked, was_blocked FROM app_user WHERE id = :id',
            ['id' => $id]
        );

        return $row ? $this->hydrateUser($row) : null;
    }

    /**
     * Get a single user by username (including inactive/blocked).
     */
    public function findUserByUsername(string $username): ?AppUser
    {
        $row = $this->connection->fetchAssociative(
            'SELECT id, username, password, full_name, roles, is_active, is_blocked, was_blocked FROM app_user WHERE username = :username',
            ['username' => $username]
        );

        return $row ? $this->hydrateUser($row) : null;
    }

    private function hydrateUser(array $row): AppUser
    {
        $roles = json_decode($row['roles'], true) ?? [];

        return new AppUser(
            (int) $row['id'],
            (string) $row['username'],
            (string) $row['password'],
            (string) $row['full_name'],
            $roles,
            (bool) $row['is_active'],
            (bool) $row['is_blocked'],
            (bool) ($row['was_blocked'] ?? false)
        );
    }
}
