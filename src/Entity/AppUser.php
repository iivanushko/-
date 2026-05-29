<?php

namespace App\Entity;

use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;

class AppUser implements UserInterface, PasswordAuthenticatedUserInterface
{
    private int $id;
    private string $username;
    private string $password;
    private string $fullName;
    /** @var string[] */
    private array $roles;
    private bool $isActive;
    private bool $isBlocked;
    private bool $wasBlocked;
    private ?string $plainPassword = null;

    public function __construct(
        int $id,
        string $username,
        string $password,
        string $fullName,
        array $roles,
        bool $isActive = true,
        bool $isBlocked = false,
        bool $wasBlocked = false
    ) {
        $this->id = $id;
        $this->username = $username;
        $this->password = $password;
        $this->fullName = $fullName;
        $this->roles = $roles;
        $this->isActive = $isActive;
        $this->isBlocked = $isBlocked;
        $this->wasBlocked = $wasBlocked;
    }

    public function getId(): int
    {
        return $this->id;
    }

    public function getUserIdentifier(): string
    {
        return $this->username;
    }

    public function getUsername(): string
    {
        return $this->username;
    }

    public function getPassword(): ?string
    {
        return $this->password;
    }

    public function setPassword(string $password): self
    {
        $this->password = $password;
        return $this;
    }

    public function getFullName(): string
    {
        return $this->fullName;
    }

    public function getRoles(): array
    {
        $roles = $this->roles;
        // guarantee every user at least has ROLE_USER
        if (!in_array('ROLE_USER', $roles, true)) {
            $roles[] = 'ROLE_USER';
        }
        return array_unique($roles);
    }

    public function isActive(): bool
    {
        return $this->isActive;
    }

    public function isBlocked(): bool
    {
        return $this->isBlocked;
    }

    public function wasBlocked(): bool
    {
        return $this->wasBlocked;
    }

    public function getPlainPassword(): ?string
    {
        return $this->plainPassword;
    }

    public function setPlainPassword(?string $plainPassword): self
    {
        $this->plainPassword = $plainPassword;
        return $this;
    }

    public function isAdmin(): bool
    {
        return in_array('ROLE_ADMIN', $this->roles, true);
    }

    public function isSeniorManager(): bool
    {
        return in_array('ROLE_MANAGER', $this->roles, true) && !$this->isAdmin();
    }

    public function getRoleLabel(): string
    {
        if ($this->isAdmin()) {
            return 'Администратор';
        }
        if ($this->isSeniorManager()) {
            return 'Старший менеджер';
        }
        return 'Пользователь';
    }

    public function getStatusIndicator(): string
    {
        if (!$this->isActive) {
            return 'deleted';
        }
        if ($this->isBlocked) {
            return 'blocked';
        }
        if ($this->wasBlocked) {
            return 'previously_blocked';
        }
        return 'good';
    }

    public function getStatusLabel(): string
    {
        if (!$this->isActive) {
            return 'Аккаунт удалён';
        }
        if ($this->isBlocked) {
            return 'Заблокирован администратором';
        }
        if ($this->wasBlocked) {
            return 'Ранее подвергался временной блокировке';
        }
        return 'Добропорядочный пользователь';
    }

    public function eraseCredentials(): void
    {
        $this->plainPassword = null;
    }
}
