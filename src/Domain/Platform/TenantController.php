<?php

declare(strict_types=1);

namespace App\Domain\Platform;

use App\Core\Attributes\Route;
use App\Core\Attributes\Group;
use App\Core\Attributes\Middleware;
use App\Core\BaseController;
use App\Domain\Email\EmailService;
use App\Middleware\PlatformAdminMiddleware;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Throwable;
use Psr\Container\ContainerInterface;

/**
 * TenantController - Klinik (Tenant) Yönetimi
 * 
 * Rotalar:
 * - POST /admin/tenants - Yeni klinik oluştur
 * - GET  /admin/tenants - Tüm klinikleri listele
 * 
 * NOT: Bu controller PlatformAdminMiddleware ile korunur.
 * Sadece Platform (Super) Admin'ler erişebilir.
 */
#[Group('/platform-admin/tenants')]
#[Middleware(PlatformAdminMiddleware::class)]
class TenantController extends BaseController
{
    private TenantRepository $tenantRepository;
    private EmailService $emailService;

    public function __construct(
        ContainerInterface $container,
        TenantRepository $tenantRepository,
        EmailService $emailService
    ) {
        parent::__construct($container);
        $this->tenantRepository = $tenantRepository;
        $this->emailService = $emailService;
    }

    /**
     * Yeni Klinik ve Admin Oluştur
     */
    #[Route('POST', '')]
    public function create(Request $request, Response $response): Response
    {
        $body = $request->getParsedBody();
        $name = $body['name'] ?? '';
        $domain_prefix = $body['domain_prefix'] ?? '';
        $admin_username = $body['admin_username'] ?? '';
        $admin_password = $body['admin_password'] ?? '';

        // Temel validasyon
        if (empty($name) || empty($domain_prefix) || empty($admin_username) || empty($admin_password)) {
            return $this->error($response, 'Tüm alanlar (name, domain_prefix, admin_username, admin_password) gereklidir', 400);
        }

        // Domain prefix format kontrolü (küçük harf, rakam ve tire)
        if (!preg_match('/^[a-z0-9-]+$/', $domain_prefix)) {
            return $this->error($response, 'Domain prefix sadece küçük harf, rakam ve tire (-) içerebilir', 400);
        }

        // Domain prefix kontrolü
        if ($this->tenantRepository->findByDomain($domain_prefix)) {
            return $this->error($response, sprintf("Bu domain prefix ('%s') zaten kullanımda", $domain_prefix), 400);
        }

        try {
            $clinicId = $this->tenantRepository->createTenantWithAdmin(
                ['name' => $name, 'domain_prefix' => $domain_prefix],
                ['username' => $admin_username, 'password' => $admin_password]
            );

            // Yeni klinik kaydını noreply adresimizden info@globalpozitif.com.tr'ye bildir
            try {
                $safeName = htmlspecialchars((string) $name, ENT_QUOTES, 'UTF-8');
                $safePrefix = htmlspecialchars((string) $domain_prefix, ENT_QUOTES, 'UTF-8');
                $safeAdmin = htmlspecialchars((string) $admin_username, ENT_QUOTES, 'UTF-8');
                $createdAt = date('d.m.Y H:i:s');

                $mailBody = "<h2>Yeni Klinik Kaydı Oluşturuldu</h2>"
                    . "<p>Pozitif Klinik platformunda yeni bir klinik hesabı açılmıştır:</p>"
                    . "<ul>"
                    . "<li><strong>Klinik ID:</strong> {$clinicId}</li>"
                    . "<li><strong>Klinik Adı:</strong> {$safeName}</li>"
                    . "<li><strong>Alt Alan Adı:</strong> https://{$safePrefix}.pozitifklinik.tr</li>"
                    . "<li><strong>Yönetici Kullanıcı:</strong> {$safeAdmin}</li>"
                    . "<li><strong>Kayıt Tarihi:</strong> {$createdAt}</li>"
                    . "</ul>";

                $mailResult = $this->emailService->sendSystemMail(
                    'info@globalpozitif.com.tr',
                    "Yeni Klinik Kaydı: {$name}",
                    $mailBody
                );
                if (!$mailResult->success) {
                    $this->getLogger()->warning('New clinic notification email failed', [
                        'clinic_id' => $clinicId,
                        'error' => $mailResult->message,
                    ]);
                }
            } catch (Throwable $mailErr) {
                $this->getLogger()->error('New clinic notification email exception', [
                    'clinic_id' => $clinicId,
                    'error' => $mailErr->getMessage(),
                ]);
            }

            return $this->createdResponse($response, [
                'clinic_id' => $clinicId,
                'name' => $name,
                'domain_prefix' => $domain_prefix,
                'admin_username' => $admin_username
            ], 'Klinik ve Yönetici başarıyla oluşturuldu');

        } catch (Throwable $e) {
            // Detaylı hatayı loglayıp genel hata dönmek daha güvenli olabilir, 
            // ama geliştirme aşamasında hatayı görmek için fırlatıyoruz.
            throw $e;
        }
    }

    /**
     * Tüm Klinikleri Listele
     */
    #[Route('GET', '')]
    public function list(Request $request, Response $response): Response
    {
        $tenants = $this->tenantRepository->findAll();
        return $this->success($response, $tenants);
    }

    /**
     * Klinik Güncelle (İsim, Durum ve Yönetici Bilgileri)
     */
    #[Route('PUT', '/{id:[0-9]+}')]
    public function update(Request $request, Response $response, array $args): Response
    {
        $id = (int) $args['id'];
        $body = $request->getParsedBody();

        $name = $body['name'] ?? '';
        $isActive = isset($body['is_active']) ? (int) $body['is_active'] : 1;

        // Yönetici güncelleme bilgileri (opsiyonel)
        $adminId = $body['admin_id'] ?? null;
        $adminUsername = $body['admin_username'] ?? null;
        $adminPassword = $body['admin_password'] ?? null;

        if (empty($name)) {
            return $this->error($response, 'Klinik adı zorunludur.', 400);
        }

        // Klinik var mı?
        $existing = $this->tenantRepository->findById($id);
        if (!$existing) {
            return $this->error($response, 'Klinik bulunamadı.', 404);
        }

        $tenantData = [
            'name' => $name,
            'is_active' => $isActive
        ];

        $adminData = [];
        if (!empty($adminId)) {
            $adminData['id'] = $adminId;
        }
        if (!empty($adminUsername)) {
            $adminData['username'] = $adminUsername;
        }
        if (!empty($adminPassword)) {
            $adminData['password'] = $adminPassword;
        }

        // Güncelle
        $this->tenantRepository->update($id, $tenantData, $adminData);

        return $this->success($response, null, 'Klinik bilgileri başarıyla güncellendi.');
    }

    /**
     * Dashboard İstatistiklerini Getir
     */
    #[Route('GET', '/stats')]
    public function stats(Request $request, Response $response): Response
    {
        $stats = $this->tenantRepository->getStats();
        return $this->success($response, $stats);
    }

    /**
     * Klinik Temel Bilgilerini Getir (Genel Ayarlar Sekmesi)
     */
    #[Route('GET', '/{id:[0-9]+}/basic-info')]
    public function getBasicInfo(Request $request, Response $response, array $args): Response
    {
        $id = (int) $args['id'];
        $info = $this->tenantRepository->getBasicInfo($id);

        if (!$info) {
            return $this->error($response, 'Klinik bulunamadı.', 404);
        }

        return $this->success($response, $info);
    }

    /**
     * Klinik Temel Bilgilerini Güncelle (Genel Ayarlar Sekmesi)
     */
    #[Route('PUT', '/{id:[0-9]+}/basic-info')]
    public function updateBasicInfo(Request $request, Response $response, array $args): Response
    {
        $id = (int) $args['id'];
        $body = $request->getParsedBody();

        // Klinik var mı?
        $existing = $this->tenantRepository->findById($id);
        if (!$existing) {
            return $this->error($response, 'Klinik bulunamadı.', 404);
        }

        // İzin verilen alanları filtrele
        $allowedFields = [
            'name',
            'phone',
            'email',
            'website',
            'address',
            'province_id',
            'district_id',
            'tax_office',
            'tax_number',
            'working_hours',
            'description'
        ];

        $data = [];
        foreach ($allowedFields as $field) {
            if (array_key_exists($field, $body)) {
                $data[$field] = $body[$field];
            }
        }

        if (empty($data)) {
            return $this->error($response, 'Güncellenecek alan bulunamadı.', 400);
        }

        // Klinik adı zorunlu
        if (isset($data['name']) && empty(trim($data['name']))) {
            return $this->error($response, 'Klinik adı boş olamaz.', 400);
        }

        $this->tenantRepository->updateBasicInfo($id, $data);

        return $this->success($response, null, 'Klinik bilgileri başarıyla güncellendi.');
    }
}
