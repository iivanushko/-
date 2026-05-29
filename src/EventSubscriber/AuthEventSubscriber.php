<?php

namespace App\EventSubscriber;

use App\Entity\AppUser;
use App\Service\AdminService;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;
use Symfony\Component\Security\Http\Event\LogoutEvent;

class AuthEventSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly AdminService $adminService
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            LoginSuccessEvent::class => 'onLoginSuccess',
            LogoutEvent::class => 'onLogout',
        ];
    }

    public function onLoginSuccess(LoginSuccessEvent $event): void
    {
        $user = $event->getUser();
        if (!$user instanceof AppUser) {
            return;
        }

        $this->adminService->log(
            'LOGIN',
            'app_user',
            $user->getId(),
            sprintf('Пользователь %s (%s) вошёл в систему', $user->getFullName(), $user->getUserIdentifier()),
            $user->getUserIdentifier(),
            $user->getFullName()
        );

        // Create automatic backup on admin session start
        if ($user->isAdmin()) {
            $this->adminService->createAutoBackup($user->getUserIdentifier(), 'Начало сессии администратора');
        }
    }

    public function onLogout(LogoutEvent $event): void
    {
        $token = $event->getToken();
        if ($token === null) {
            return;
        }

        $user = $token->getUser();
        if (!$user instanceof AppUser) {
            return;
        }

        $this->adminService->log(
            'LOGOUT',
            'app_user',
            $user->getId(),
            sprintf('Пользователь %s (%s) вышел из системы', $user->getFullName(), $user->getUserIdentifier()),
            $user->getUserIdentifier(),
            $user->getFullName()
        );

        // Create automatic backup on admin session end
        if ($user->isAdmin()) {
            $this->adminService->createAutoBackup($user->getUserIdentifier(), 'Окончание сессии администратора');
        }
    }
}
