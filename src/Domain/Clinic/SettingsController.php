<?php

declare(strict_types=1);

namespace App\Domain\Clinic;

use App\Core\Attributes\Route;
use App\Core\Attributes\Group;
use App\Core\Attributes\Middleware;
use App\Core\BaseController;
use App\Domain\Email\EmailService;
use App\Middleware\TenantMiddleware;
use App\Domain\Platform\TenantRepository; // Reusing the repository
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Respect\Validation\Validator as v;
use Psr\Container\ContainerInterface;

/**
 * SettingsController - Klinik Kendi Ayarları
 * 
 * Rotalar:
 * - GET /api/clinic/settings - Klinik ayarlarını getir
 * - PUT /api/clinic/settings - Klinik ayarlarını güncelle
 */
#[Group('/api/clinic/settings')]
#[Middleware(TenantMiddleware::class)]
class SettingsController extends BaseController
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
     * Klinik ayarlarını getir
     */
    #[Route('GET', '')]
    public function getSettings(Request $request, Response $response): Response
    {
        $clinicId = (int) $this->getClinicId($request);

        // TenantRepository'deki getBasicInfo metodu tam olarak ihtiyacımız olan veriyi dönüyor
        $settings = $this->tenantRepository->getBasicInfo($clinicId);

        if (!$settings) {
            return $this->notFoundResponse($response, 'Klinik ayarları bulunamadı.');
        }

        return $this->success($response, $settings);
    }

    /**
     * Klinik ayarlarını güncelle
     */
    #[Route('PUT', '')]
    public function updateSettings(Request $request, Response $response): Response
    {
        if (($this->getJwtPayload($request)->role ?? '') !== 'admin') {
            return $this->forbiddenResponse($response, 'Bu işlem için Klinik Yöneticisi (admin) yetkisi gereklidir.');
        }

        $clinicId = (int) $this->getClinicId($request);
        $body = $request->getParsedBody();

        // Validasyon Kuralları
        $validator = v::key('name', v::optional(v::stringType()->length(3)))
            ->key('phone', v::optional(v::stringType()))
            ->key('email', v::optional(v::email()))
            ->key('website', v::optional(v::url()))
            ->key('address', v::optional(v::stringType()))
            ->key('province_id', v::optional(v::numericVal())) // string "123" is accepted
            ->key('district_id', v::optional(v::numericVal())) // string "456" is accepted
            ->key('tax_office', v::optional(v::stringType()))
            ->key('tax_number', v::optional(v::stringType()))
            ->key('description', v::optional(v::stringType()))
            ->key('working_hours', v::optional(v::arrayType()));

        try {
            $validator->assert($body);

            // TenantRepository->updateBasicInfo kullanacağız.
            $this->tenantRepository->updateBasicInfo($clinicId, $body);

            return $this->success($response, null, 'Klinik ayarları başarıyla güncellendi.');
        } catch (\Respect\Validation\Exceptions\NestedValidationException $e) {
            return $this->validationErrorResponse($response, $e->getMessages());
        } catch (\Throwable $e) {
            $this->getLogger($clinicId)->error('Clinic settings update failed', ['error' => $e->getMessage()]);
            return $this->error($response, 'Klinik ayarları güncellenirken bir hata oluştu.', 500);
        }
    }

    /**
     * Görünüm ve Erişim Ayarlarını Getir
     */
    #[Route('GET', '/display')]
    public function getDisplaySettings(Request $request, Response $response): Response
    {
        $clinicId = (int) $request->getAttribute('clinic_id');
        // Note: The original code used $this->getClinicId($request) but I don't see BaseController content yet. 
        // Safer to use getAttribute if TenantMiddleware sets it. 
        // But let's stick to existing pattern if getClinicId exists. 
        // Assuming getClinicId extracts from Attribute or Token.
        // Let's use getClinicId since it's used above.
        $clinicId = (int) $this->getClinicId($request);

        $config = $this->tenantRepository->getDisplayConfig($clinicId);

        if (empty($config)) {
            $config = [
                'modules' => [
                    'surgery' => ['doctor' => true, 'secretary' => true],
                    'finance' => ['doctor' => true, 'admin' => true],
                    'personnel' => ['admin' => true]
                ],
                'patient_detail' => [
                    'show_finance' => ['admin' => true, 'secretary' => true],
                    'show_vitals' => ['doctor' => true, 'secretary' => true]
                ]
            ];
        }

        return $this->success($response, $config);
    }

    /**
     * Görünüm Ayarlarını Güncelle
     */
    #[Route('PUT', '/display')]
    public function updateDisplaySettings(Request $request, Response $response): Response
    {
        if (($this->getJwtPayload($request)->role ?? '') !== 'admin') {
            return $this->forbiddenResponse($response, 'Bu işlem için Klinik Yöneticisi (admin) yetkisi gereklidir.');
        }

        $clinicId = (int) $this->getClinicId($request);
        $body = $request->getParsedBody();

        $this->tenantRepository->updateDisplayConfig($clinicId, $body);

        return $this->success($response, null, 'Görünüm ayarları başarıyla güncellendi.');
    }

    /**
     * Klinik geliştirme / destek talebini destek@globalpozitif.com.tr adresine iletir.
     */
    #[Route('POST', '/development-request')]
    public function submitDevelopmentRequest(Request $request, Response $response): Response
    {
        $clinicId = (int) $this->getClinicId($request);
        $body = $request->getParsedBody() ?? [];

        $subject = trim((string) ($body['subject'] ?? ''));
        $category = trim((string) ($body['category'] ?? 'Yeni Özellik'));
        $priority = trim((string) ($body['priority'] ?? 'Normal'));
        $description = trim((string) ($body['description'] ?? ''));

        if ($subject === '' || mb_strlen($subject) < 3) {
            return $this->error($response, 'Lütfen en az 3 karakterlik bir talep başlığı girin.', 400);
        }

        if ($description === '' || mb_strlen($description) < 10) {
            return $this->error($response, 'Lütfen geliştirme talebinizi en az 10 karakterle detaylandırın.', 400);
        }

        $clinic = $this->tenantRepository->getBasicInfo($clinicId) ?? [];
        $clinicName = $clinic['name'] ?? ("Klinik #{$clinicId}");
        $clinicPrefix = $clinic['domain_prefix'] ?? '-';
        $clinicEmail = $clinic['email'] ?? null;
        $clinicPhone = $clinic['phone'] ?? '-';

        $userAttr = $request->getAttribute('user');
        $senderUser = is_array($userAttr) ? ($userAttr['username'] ?? $userAttr['name'] ?? '-') : '-';

        $safeClinic = htmlspecialchars((string) $clinicName, ENT_QUOTES, 'UTF-8');
        $safePrefix = htmlspecialchars((string) $clinicPrefix, ENT_QUOTES, 'UTF-8');
        $safePhone = htmlspecialchars((string) $clinicPhone, ENT_QUOTES, 'UTF-8');
        $safeEmail = htmlspecialchars((string) ($clinicEmail ?? '-'), ENT_QUOTES, 'UTF-8');
        $safeUser = htmlspecialchars((string) $senderUser, ENT_QUOTES, 'UTF-8');
        $safeCategory = htmlspecialchars($category, ENT_QUOTES, 'UTF-8');
        $safePriority = htmlspecialchars($priority, ENT_QUOTES, 'UTF-8');
        $safeSubject = htmlspecialchars($subject, ENT_QUOTES, 'UTF-8');
        $safeDesc = nl2br(htmlspecialchars($description, ENT_QUOTES, 'UTF-8'));
        $sentAt = date('d.m.Y H:i:s');

        $mailBody = "<h2>Pozitif Klinik — Geliştirme Talebi</h2>"
            . "<p>Bir klinikten yeni geliştirme / iyileştirme talebi iletildi:</p>"
            . "<ul>"
            . "<li><strong>Klinik:</strong> {$safeClinic} (ID: {$clinicId} / {$safePrefix}.pozitifklinik.tr)</li>"
            . "<li><strong>Klinik E-posta / Telefon:</strong> {$safeEmail} / {$safePhone}</li>"
            . "<li><strong>Gönderen Kullanıcı:</strong> {$safeUser}</li>"
            . "<li><strong>Kategori:</strong> {$safeCategory}</li>"
            . "<li><strong>Öncelik:</strong> {$safePriority}</li>"
            . "<li><strong>Tarih:</strong> {$sentAt}</li>"
            . "</ul>"
            . "<p><strong>Konu:</strong> {$safeSubject}</p>"
            . "<p><strong>Açıklama:</strong><br>{$safeDesc}</p>";

        $mailResult = $this->emailService->sendSystemMail(
            'destek@globalpozitif.com.tr',
            "[Pozitif Klinik Geliştirme Talebi] {$clinicName} — {$subject}",
            $mailBody,
            is_string($clinicEmail) ? $clinicEmail : null
        );

        if (!$mailResult->success) {
            return $this->error($response, 'Talebiniz şu anda iletilemedi. Lütfen daha sonra tekrar deneyin.', 500);
        }

        $this->getLogger()->info('Clinic development request sent', [
            'clinic_id' => $clinicId,
            'category' => $category,
            'priority' => $priority,
            'subject' => $subject,
        ]);

        return $this->success($response, null, 'Geliştirme talebiniz destek ekibimize iletildi.');
    }
}
