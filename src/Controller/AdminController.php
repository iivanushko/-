<?php

namespace App\Controller;

use App\Entity\AppUser;
use App\Security\DbUserProvider;
use App\Service\AdminService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/admin', name: 'admin_')]
#[IsGranted('ROLE_ADMIN')]
class AdminController extends AbstractController
{
    #[Route('', name: 'index', methods: ['GET'])]
    public function index(): Response
    {
        return $this->redirectToRoute('admin_logs');
    }

    /* ── LOGS ── */

    #[Route('/logs', name: 'logs', methods: ['GET'])]
    public function logs(Request $request, AdminService $adminService): Response
    {
        $page = max(1, $request->query->getInt('page', 1));

        return $this->render('admin/logs.html.twig', [
            'result' => $adminService->getAllLogs($page, 50),
            'page' => $page,
        ]);
    }

    /* ── USERS ── */

    #[Route('/users', name: 'users', methods: ['GET'])]
    public function users(AdminService $adminService): Response
    {
        return $this->render('admin/users.html.twig', [
            'users' => $adminService->getAllUsers(),
        ]);
    }

    #[Route('/users/{id}/block', name: 'user_block', methods: ['POST'])]
    public function blockUser(int $id, Request $request, AdminService $adminService): RedirectResponse
    {
        if (!$this->isCsrfTokenValid('default', $request->request->get('_csrf_token'))) {
            $this->addFlash('danger', 'Неверный CSRF-токен.');
            return $this->redirectToRoute('admin_users');
        }

        try {
            /** @var AppUser $admin */
            $admin = $this->getUser();
            $adminService->blockUser($id, $admin->getUserIdentifier(), $admin->getFullName());
            $this->addFlash('success', 'Пользователь заблокирован.');
        } catch (\Throwable $e) {
            $this->addFlash('danger', $e->getMessage());
        }

        return $this->redirectToRoute('admin_users');
    }

    #[Route('/users/{id}/unblock', name: 'user_unblock', methods: ['POST'])]
    public function unblockUser(int $id, Request $request, AdminService $adminService): RedirectResponse
    {
        if (!$this->isCsrfTokenValid('default', $request->request->get('_csrf_token'))) {
            $this->addFlash('danger', 'Неверный CSRF-токен.');
            return $this->redirectToRoute('admin_users');
        }

        try {
            /** @var AppUser $admin */
            $admin = $this->getUser();
            $adminService->unblockUser($id, $admin->getUserIdentifier(), $admin->getFullName());
            $this->addFlash('success', 'Пользователь разблокирован.');
        } catch (\Throwable $e) {
            $this->addFlash('danger', $e->getMessage());
        }

        return $this->redirectToRoute('admin_users');
    }

    /* ── BACKUPS ── */

    #[Route('/backups', name: 'backups', methods: ['GET'])]
    public function backups(AdminService $adminService): Response
    {
        return $this->render('admin/backups.html.twig', [
            'backups' => $adminService->getAllBackups(),
        ]);
    }

    #[Route('/backups/create', name: 'backup_create', methods: ['POST'])]
    public function createBackup(Request $request, AdminService $adminService): RedirectResponse
    {
        if (!$this->isCsrfTokenValid('default', $request->request->get('_csrf_token'))) {
            $this->addFlash('danger', 'Неверный CSRF-токен.');
            return $this->redirectToRoute('admin_backups');
        }

        try {
            /** @var AppUser $admin */
            $admin = $this->getUser();
            $label = trim((string) $request->request->get('label', ''));
            $id = $adminService->createManualBackup($admin->getUserIdentifier(), $label);
            $this->addFlash('success', sprintf('Резервная копия #%d успешно создана.', $id));
        } catch (\Throwable $e) {
            $this->addFlash('danger', 'Ошибка при создании резервной копии: ' . $e->getMessage());
        }

        return $this->redirectToRoute('admin_backups');
    }

    #[Route('/backups/{id}/restore', name: 'backup_restore', methods: ['POST'])]
    public function restoreBackup(int $id, Request $request, AdminService $adminService): RedirectResponse
    {
        if (!$this->isCsrfTokenValid('default', $request->request->get('_csrf_token'))) {
            $this->addFlash('danger', 'Неверный CSRF-токен.');
            return $this->redirectToRoute('admin_backups');
        }

        try {
            /** @var AppUser $admin */
            $admin = $this->getUser();
            $adminService->restoreBackup($id, $admin->getUserIdentifier());
            $this->addFlash('success', sprintf('Резервная копия #%d успешно восстановлена.', $id));
        } catch (\Throwable $e) {
            $this->addFlash('danger', 'Ошибка при восстановлении резервной копии: ' . $e->getMessage());
        }

        return $this->redirectToRoute('admin_backups');
    }

    #[Route('/backups/{id}/delete', name: 'backup_delete', methods: ['POST'])]
    public function deleteBackup(int $id, Request $request, AdminService $adminService): RedirectResponse
    {
        if (!$this->isCsrfTokenValid('default', $request->request->get('_csrf_token'))) {
            $this->addFlash('danger', 'Неверный CSRF-токен.');
            return $this->redirectToRoute('admin_backups');
        }

        try {
            /** @var AppUser $admin */
            $admin = $this->getUser();
            $adminService->deleteBackup($id, $admin->getUserIdentifier());
            $this->addFlash('success', 'Резервная копия удалена.');
        } catch (\Throwable $e) {
            $this->addFlash('danger', 'Ошибка при удалении резервной копии: ' . $e->getMessage());
        }

        return $this->redirectToRoute('admin_backups');
    }
}
