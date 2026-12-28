<?php

declare(strict_types=1);

namespace App\Domain\User;

use App\Core\Attributes\Route;
use App\Core\Attributes\Group;
use App\Core\Attributes\Middleware;
use App\Core\BaseController;
use App\Middleware\TenantMiddleware;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Respect\Validation\Validator as v;
use Psr\Container\ContainerInterface;

/**
 * UserController - Klinik Personel Yönetimi
 * 
 * Rotalar:
 * - GET    /api/users       - Personel listesi
 * - POST   /api/users       - Yeni personel ekle (admin only)
 * - DELETE /api/users/{id}  - Personel sil (admin only)
 */
#[Group('/api/users')]
#[Middleware(TenantMiddleware::class)]
class UserController extends BaseController
{
    private UserRepository $userRepository;

    public function __construct(ContainerInterface $container, UserRepository $userRepository)
    {
        parent::__construct($container);
        $this->userRepository = $userRepository;
    }

    /**
     * O kliniğe ait tüm personeli listeler
     */
    #[Route('GET', '')]
    public function listUsers(Request $request, Response $response): Response
    {
        $clinicId = (int) $this->getClinicId($request);
        $users = $this->userRepository->findAll($clinicId);

        return $this->success($response, [
            'count' => count($users),
            'users' => $users
        ]);
    }

    /**
     * Yeni personel ekler
     */
    #[Route('POST', '')]
    public function createUser(Request $request, Response $response): Response
    {
        // Yetki Kontrolü: Sadece admin silebilir
        $jwtPayload = $this->getJwtPayload($request);
        if (($jwtPayload->role ?? '') !== 'admin') {
            return $this->forbiddenResponse($response, 'Bu işlem için Klinik Yöneticisi (admin) yetkisi gereklidir.');
        }

        $clinicId = (int) $this->getClinicId($request);
        $data = $request->getParsedBody();

        // Validasyon
        // Kullanıcı adı: En az 2 karakter, boşluksuz
        $validator = v::key('username', v::stringType()->noWhitespace()->length(2))
            ->key('name', v::stringType()->length(2)->setName('Ad Soyad'))
            ->key('password', v::stringType()->length(4)->setName('Şifre'))
            ->key('role', v::in(['doctor', 'secretary'])->setName('Rol'))
            ->key('specialty', v::optional(v::stringType())->setName('Uzmanlık'));

        try {
            $validator->assert($data);

            // Kullanıcı adı kontrolü
            if ($this->userRepository->findByUsername($clinicId, $data['username'])) {
                return $this->error($response, 'Bu kullanıcı adı zaten kullanımda.', 409);
            }

            $userId = $this->userRepository->create($clinicId, $data);

            return $this->createdResponse($response, [
                'id' => $userId,
                'name' => $data['name']
            ], 'Kullanıcı başarıyla oluşturuldu.');

        } catch (\Respect\Validation\Exceptions\NestedValidationException $e) {
            return $this->validationErrorResponse($response, $e->getMessages());
        }
    }

    /**
     * Personeli siler
     */
    #[Route('DELETE', '/{id:[0-9]+}')]
    public function deleteUser(Request $request, Response $response, array $args): Response
    {
        // Yetki Kontrolü: Sadece admin silebilir
        $jwtPayload = $this->getJwtPayload($request);
        if (($jwtPayload->role ?? '') !== 'admin') {
            return $this->forbiddenResponse($response, 'Bu işlem için Klinik Yöneticisi (admin) yetkisi gereklidir.');
        }

        $clinicId = (int) $this->getClinicId($request);
        $userIdToDelete = (int) $args['id'];
        $currentUserId = (int) $this->getUserId($request);

        // Kendi kendini silemez
        if ($userIdToDelete === $currentUserId) {
            return $this->error($response, 'Kendi hesabınızı silemezsiniz.', 400);
        }

        // Hiyerarşi Kuralı: Admin başka bir admini silememeli (klinik bazlı izole)
        $roleToDelete = $this->userRepository->findRoleById($userIdToDelete, $clinicId);
        if ($roleToDelete === null) {
            return $this->notFoundResponse($response, 'Kullanıcı bulunamadı.');
        }
        if ($roleToDelete === 'admin') {
            return $this->error($response, 'Başka bir yöneticiyi silemezsiniz.', 403);
        }

        $this->userRepository->delete($clinicId, $userIdToDelete);

        return $this->success($response, null, 'Kullanıcı başarıyla silindi.');
    }

    /**
     * Personel bilgilerini günceller
     */
    #[Route('PUT', '/{id:[0-9]+}')]
    public function updateUser(Request $request, Response $response, array $args): Response
    {
        // Yetki Kontrolü: Sadece admin güncelleyebilir
        $jwtPayload = $this->getJwtPayload($request);
        if (($jwtPayload->role ?? '') !== 'admin') {
            return $this->forbiddenResponse($response, 'Bu işlem için Klinik Yöneticisi (admin) yetkisi gereklidir.');
        }

        $clinicId = (int) $this->getClinicId($request);
        $userId = (int) $args['id'];
        $currentUserId = (int) $this->getUserId($request);
        $data = $request->getParsedBody();

        // Mevcut kullanıcıyı kontrol et
        $existingUser = $this->userRepository->findById($clinicId, $userId);
        if (!$existingUser) {
            return $this->notFoundResponse($response, 'Kullanıcı bulunamadı.');
        }

        // Hiyerarşi Kuralı: Admin başka bir admini güncelleyemez
        if (($existingUser['role'] ?? '') === 'admin' && $userId !== $currentUserId) {
            return $this->forbiddenResponse($response, 'Başka bir yöneticiyi güncelleyemezsiniz.');
        }

        // Hiyerarşi Kuralı: Yönetici olmayan kullanıcı admin rolüne yükseltilemez
        if (is_array($data) && ($existingUser['role'] ?? '') !== 'admin' && ($data['role'] ?? null) === 'admin') {
            return $this->forbiddenResponse($response, 'Kullanıcıya Klinik Yöneticisi (admin) rolü atayamazsınız.');
        }

        // Kendi hesabını kilitleme koruması (rol düşürme veya pasifleştirme engeli)
        if ($userId === $currentUserId && is_array($data)) {
            if (array_key_exists('role', $data) && $data['role'] !== 'admin') {
                return $this->error($response, 'Kendi yönetici yetkinizi düşüremezsiniz.', 400);
            }
            if (array_key_exists('is_active', $data) && $data['is_active'] !== null && $data['is_active'] !== '' && ($data['is_active'] === false || (int) $data['is_active'] === 0)) {
                return $this->error($response, 'Kendi hesabınızı pasif hale getiremezsiniz.', 400);
            }
        }

        // Validasyon - şifre opsiyonel
        // Kullanıcı adı: En az 2 karakter, boşluksuz
        $validator = v::key('username', v::stringType()->noWhitespace()->length(2))
            ->key('name', v::stringType()->length(2))
            ->key('role', v::in(['admin', 'doctor', 'secretary']))
            ->key('specialty', v::optional(v::stringType()))
            ->key('is_active', v::optional(v::intVal()));

        // Şifre verisi hazırlığı ve validasyon
        if (isset($data['password'])) {
            $password = trim($data['password']);

            if ($password !== '') {
                // Şifre doluysa güncelle listesine hazırlanmış halini ekle ve kural koy
                $data['password'] = $password;
                $validator = $validator->key('password', v::stringType()->length(4)->setName('Şifre'));
            } else {
                // Şifre boş veya sadece boşluksa, güncelleme listesinden çıkar
                unset($data['password']);
            }
        }

        try {
            $validator->assert($data);

            // Kendi yönetici yetkisini düşürme engeli
            if ($userId === $currentUserId && $data['role'] !== 'admin') {
                return $this->error($response, 'Kendi yönetici yetkinizi düşüremezsiniz.', 400);
            }

            // Kullanıcı adı değiştiyse mükerrer kontrolü
            if ($data['username'] !== $existingUser['username']) {
                $duplicateUser = $this->userRepository->findByUsername($clinicId, $data['username']);
                if ($duplicateUser) {
                    return $this->error($response, 'Bu kullanıcı adı zaten kullanımda.', 409);
                }
            }

            $this->userRepository->update($clinicId, $userId, $data);

            return $this->success($response, null, 'Kullanıcı bilgileri güncellendi.');

        } catch (\Respect\Validation\Exceptions\NestedValidationException $e) {
            return $this->validationErrorResponse($response, $e->getMessages());
        }
    }
}
