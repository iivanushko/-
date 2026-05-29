<?php

namespace App\Controller;

use App\Entity\AppUser;
use App\Security\DbUserProvider;
use App\Service\AdminService;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;

class SecurityController extends AbstractController
{
    #[Route(path: '/login', name: 'app_login')]
    public function login(AuthenticationUtils $authenticationUtils): Response
    {
        $error = $authenticationUtils->getLastAuthenticationError();
        $lastUsername = $authenticationUtils->getLastUsername();

        $errorMessage = null;
        if ($error) {
            $messageKey = $error->getMessageKey();
            $messageData = $error->getMessageData();

            // Translate common Symfony security messages to Russian
            if ($messageKey === 'Invalid credentials.') {
                $errorMessage = 'Неверный логин или пароль. Проверьте введённые данные и попробуйте ещё раз.';
            } elseif ($messageKey === 'The presented password is invalid.') {
                $errorMessage = 'Неверный пароль. Проверьте введённый пароль и попробуйте ещё раз.';
            } elseif ($messageKey === 'Username could not be found.') {
                $errorMessage = 'Пользователь с таким логином не найден. Проверьте адрес электронной почты или зарегистрируйтесь.';
            } elseif ($messageKey === 'Account is locked.' || $messageKey === 'Account is disabled.') {
                $errorMessage = 'Ваш аккаунт заблокирован администратором. Обратитесь к администратору системы для выяснения причин блокировки.';
            } else {
                $errorMessage = $error->getMessage() ?: 'Произошла ошибка при входе. Попробуйте ещё раз.';
            }
        }

        return $this->render('security/login.html.twig', [
            'last_username' => $lastUsername,
            'error' => $error,
            'error_message' => $errorMessage,
        ]);
    }

    #[Route(path: '/logout', name: 'app_logout')]
    public function logout(): void
    {
        throw new \LogicException('This method can be blank - it will be intercepted by the logout key on your firewall.');
    }

    #[Route(path: '/register', name: 'app_register')]
    public function register(Request $request, DbUserProvider $userProvider, UserPasswordHasherInterface $passwordHasher, AdminService $adminService): Response
    {
        if ($request->isMethod('POST')) {
            $username = trim((string) $request->request->get('username', ''));
            $fullName = trim((string) $request->request->get('full_name', ''));
            $plainPassword = (string) $request->request->get('password', '');
            $confirmPassword = (string) $request->request->get('confirm_password', '');

            $errors = [];

            // Email validation (username = email)
            if ($username === '') {
                $errors[] = 'Укажите адрес электронной почты.';
            } elseif (!$this->isValidEmail($username)) {
                $errors[] = 'Логин должен быть корректным адресом электронной почты (например, user@example.com).';
            } elseif (mb_strlen($username) > 100) {
                $errors[] = 'Адрес электронной почты слишком длинный (максимум 100 символов).';
            } elseif ($userProvider->usernameExists($username)) {
                // Check if blocked user exists with this email
                if ($userProvider->blockedUsernameExists($username)) {
                    $errors[] = 'Аккаунт с данным адресом электронной почты заблокирован администратором. Регистрация невозможна.';
                } elseif ($userProvider->activeUsernameExists($username)) {
                    $errors[] = 'Пользователь с таким адресом электронной почты уже зарегистрирован. Войдите в систему или используйте другой email.';
                } else {
                    $errors[] = 'Пользователь с таким адресом электронной почты уже существует.';
                }
            }

            // Full name validation
            if ($fullName === '') {
                $errors[] = 'Укажите ваше полное имя (ФИО).';
            } elseif (mb_strlen($fullName) < 5) {
                $errors[] = 'ФИО должно содержать не менее 5 символов.';
            } elseif (mb_strlen($fullName) > 200) {
                $errors[] = 'ФИО слишком длинное (максимум 200 символов).';
            } elseif (!preg_match('/^[а-яА-ЯёЁa-zA-Z\s\-\.]+$/u', $fullName)) {
                $errors[] = 'ФИО может содержать только буквы, пробелы, дефисы и точки.';
            }

            // Password validation
            if ($plainPassword === '') {
                $errors[] = 'Укажите пароль.';
            } elseif (mb_strlen($plainPassword) < 6) {
                $errors[] = 'Пароль должен содержать не менее 6 символов.';
            } elseif (mb_strlen($plainPassword) > 128) {
                $errors[] = 'Пароль слишком длинный (максимум 128 символов).';
            } elseif (!preg_match('/[A-Za-z]/', $plainPassword)) {
                $errors[] = 'Пароль должен содержать хотя бы одну букву латинского алфавита.';
            } elseif (!preg_match('/[0-9]/', $plainPassword)) {
                $errors[] = 'Пароль должен содержать хотя бы одну цифру.';
            }

            // Confirm password
            if ($plainPassword !== $confirmPassword) {
                $errors[] = 'Пароли не совпадают. Пожалуйста, введите одинаковый пароль в оба поля.';
            }

            if ($errors === []) {
                try {
                    // Create a temporary user object for password hashing
                    $tempUser = new AppUser(0, $username, '', $fullName, ['ROLE_MANAGER']);
                    $hashedPassword = $passwordHasher->hashPassword($tempUser, $plainPassword);

                    $userProvider->createUser($username, $hashedPassword, $fullName, ['ROLE_MANAGER']);

                    // Log the registration event
                    $adminService->log(
                        'USER_REGISTER',
                        'app_user',
                        null,
                        sprintf('Зарегистрирован новый старший менеджер: %s (email: %s)', $fullName, $username),
                        $username,
                        $fullName
                    );

                    // Create automatic backup on user creation
                    $adminService->createAutoBackup('system', 'Регистрация нового пользователя ' . $username);

                    $this->addFlash('success', sprintf('Регистрация прошла успешно! Пользователь "%s" зарегистрирован как старший менеджер. Теперь вы можете войти в систему.', $username));

                    return $this->redirectToRoute('app_login');
                } catch (\Throwable $e) {
                    $errors[] = 'Произошла ошибка при регистрации. Попробуйте ещё раз. Если проблема повторяется, обратитесь к администратору.';
                }
            }

            foreach ($errors as $error) {
                $this->addFlash('danger', $error);
            }

            return $this->render('security/register.html.twig', [
                'last_username' => $username,
                'last_fullname' => $fullName,
            ]);
        }

        return $this->render('security/register.html.twig', [
            'last_username' => '',
            'last_fullname' => '',
        ]);
    }

    #[Route(path: '/account/delete', name: 'app_account_delete', methods: ['POST'])]
    public function deleteAccount(Request $request, DbUserProvider $userProvider, AdminService $adminService): Response
    {
        /** @var AppUser $user */
        $user = $this->getUser();
        if (!$user instanceof AppUser) {
            return $this->redirectToRoute('app_login');
        }

        if ($user->isAdmin()) {
            $this->addFlash('danger', 'Администратор не может удалить свой аккаунт.');
            return $this->redirectToRoute('dashboard');
        }

        if (!$this->isCsrfTokenValid('delete_account', $request->request->get('_csrf_token'))) {
            $this->addFlash('danger', 'Неверный CSRF-токен. Попробуйте ещё раз.');
            return $this->redirectToRoute('dashboard');
        }

        $username = $user->getUsername();
        $fullName = $user->getFullName();
        $userId = $user->getId();

        // Log the deletion before actually deleting
        $adminService->log(
            'USER_DELETE',
            'app_user',
            $userId,
            sprintf('Старший менеджер %s (%s) удалил свой аккаунт', $fullName, $username),
            $username,
            $fullName
        );

        // Soft-delete the user (mark as inactive)
        $userProvider->deleteUser($userId);

        // Create automatic backup on user deletion
        $adminService->createAutoBackup('system', 'Удаление аккаунта пользователя ' . $username);

        // Logout the user
        return $this->redirectToRoute('app_logout');
    }

    /**
     * Validate email format.
     */
    private function isValidEmail(string $email): bool
    {
        return (bool) filter_var($email, FILTER_VALIDATE_EMAIL);
    }
}
