<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use App\Core\Database;
use App\Core\Middleware\RateLimitMiddleware;
use App\Core\Security\CryptoService;
use App\Core\Service\LogReaderService;
use App\Core\Service\SessionService;
use App\Core\Service\StorageService;
use App\Core\Sms\Drivers\GenericHttpDriver;
use App\Domain\Activity\ActivityLogger;
use App\Domain\Appointment\AppointmentRepository;
use App\Domain\Clinic\SettingsController;
use App\Domain\Document\DocumentRepository;
use App\Domain\Document\DocumentService;
use App\Domain\Examination\ExaminationRepository;
use App\Domain\File\FileController;
use App\Domain\File\FileRepository;
use App\Domain\File\FileService;
use App\Domain\Finance\PaymentController;
use App\Domain\Finance\PaymentRepository;
use App\Domain\Lab\LabRepository;
use App\Domain\Patient\PatientRepository;
use App\Domain\Platform\ClinicPersonnelController;
use App\Domain\Platform\PlatformAuthController;
use App\Domain\Platform\TenantRepository;
use App\Domain\Sms\PlatformSmsController;
use App\Domain\Sms\SmsRepository;
use App\Domain\Sms\SmsService;
use App\Domain\Sms\TenantSmsController;
use App\Domain\Surgery\SurgeryRepository;
use App\Domain\User\UserController;
use App\Domain\User\UserRepository;
use App\Middleware\PlatformAdminMiddleware;
use App\Middleware\TenantMiddleware;
use Firebase\JWT\JWT;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\NullLogger;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Slim\Psr7\UploadedFile;

$allPassed = true;
$assert = function (bool $condition, string $label) use (&$allPassed): void {
    if ($condition) {
        echo "[PASS] {$label}\n";
    } else {
        echo "[FAIL] {$label}\n";
        $allPassed = false;
    }
};

$requestFactory = new ServerRequestFactory();

// ======================================================
// 1. PlatformAdminMiddleware: clinic admin cookie -> 403
// ======================================================
$_ENV['JWT_SECRET'] = str_repeat('s', 64);

$okHandler = new class implements RequestHandlerInterface {
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $res = new Response(200);
        $res->getBody()->write('ok');
        return $res;
    }
};

$makeSession = function (array $store): SessionService {
    return new class($store) extends SessionService {
        private array $store;
        public function __construct(array $store)
        {
            $this->store = $store;
        }
        public function has(string $key): bool
        {
            return array_key_exists($key, $this->store);
        }
        public function get(string $key, mixed $default = null): mixed
        {
            return $this->store[$key] ?? $default;
        }
    };
};

// 1a. Regular clinic admin cookie MUST get 403
$mwClinicAdmin = new PlatformAdminMiddleware($makeSession(['user_id' => 10, 'role' => 'admin']));
$req = $requestFactory->createServerRequest('GET', 'https://pozitifklinik.tr/platform-admin/tenants');
$res = $mwClinicAdmin->process($req, $okHandler);
$assert($res->getStatusCode() === 403, 'PlatformAdminMiddleware rejects clinic admin session cookie with 403');

// 1b. Unauthenticated request MUST get 401
$mwAnon = new PlatformAdminMiddleware($makeSession([]));
$resAnon = $mwAnon->process($req, $okHandler);
$assert($resAnon->getStatusCode() === 401, 'PlatformAdminMiddleware rejects unauthenticated request with 401');

// 1c. platform_admin session GET allowed
$mwPlat = new PlatformAdminMiddleware($makeSession(['user_id' => 1, 'role' => 'platform_admin']));
$resPlatGet = $mwPlat->process($req, $okHandler);
$assert($resPlatGet->getStatusCode() === 200, 'PlatformAdminMiddleware allows platform_admin session GET');

// 1d. platform_admin session POST without Origin/Referer -> 403 (CSRF protection)
$reqPostNoOrigin = $requestFactory->createServerRequest('POST', 'https://pozitifklinik.tr/platform-admin/tenants');
$resPostNoOrigin = $mwPlat->process($reqPostNoOrigin, $okHandler);
$assert($resPostNoOrigin->getStatusCode() === 403, 'PlatformAdminMiddleware blocks cross-site/missing-origin cookie POST with 403');

// 1e. platform_admin session POST with matching Origin -> 200
$reqPostSameOrigin = $reqPostNoOrigin->withHeader('Origin', 'https://pozitifklinik.tr');
$resPostSameOrigin = $mwPlat->process($reqPostSameOrigin, $okHandler);
$assert($resPostSameOrigin->getStatusCode() === 200, 'PlatformAdminMiddleware allows same-origin platform_admin cookie POST');

// 1f. Bearer JWT with is_super_admin=true -> 200 without Origin
$superJwt = JWT::encode(['sub' => 1, 'is_super_admin' => true, 'exp' => time() + 3600], $_ENV['JWT_SECRET'], 'HS256');
$reqJwt = $reqPostNoOrigin->withHeader('Authorization', 'Bearer ' . $superJwt);
$resJwt = $mwAnon->process($reqJwt, $okHandler);
$assert($resJwt->getStatusCode() === 200, 'PlatformAdminMiddleware allows valid super-admin Bearer JWT POST');

// 1g. Bearer JWT without is_super_admin -> 403
$clinicJwt = JWT::encode(['sub' => 10, 'clinic_id' => 1, 'role' => 'admin', 'exp' => time() + 3600], $_ENV['JWT_SECRET'], 'HS256');
$reqClinicJwt = $req->withHeader('Authorization', 'Bearer ' . $clinicJwt);
$resClinicJwt = $mwAnon->process($reqClinicJwt, $okHandler);
$assert($resClinicJwt->getStatusCode() === 403, 'PlatformAdminMiddleware rejects clinic Bearer JWT with 403');

// ======================================================
// 2. Public/storage symlink removed + StorageService + FileController
// ======================================================
$assert(!file_exists(__DIR__ . '/../Public/storage') && !is_link(__DIR__ . '/../Public/storage'), 'Public/storage symlink is removed');

$tmpRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pk_sec_test_' . bin2hex(random_bytes(4));
mkdir($tmpRoot, 0750, true);
$storage = new StorageService($tmpRoot);

$makeUploadedFile = function (string $content, string $filename, string $clientMime) use ($tmpRoot): UploadedFile {
    $tmpFile = $tmpRoot . DIRECTORY_SEPARATOR . 'up_' . bin2hex(random_bytes(6));
    file_put_contents($tmpFile, $content);
    return new UploadedFile($tmpFile, $filename, $clientMime, strlen($content), UPLOAD_ERR_OK, false);
};

// 2a. Reject dangerous extensions (.php, .phtml, .html, .svg, .js, .exe)
foreach (['shell.php', 'a.phtml', 'x.html', 'y.svg', 'z.js', 'bin.exe'] as $badName) {
    $rejected = false;
    try {
        $storage->save($makeUploadedFile('<?php echo 1; ?>', $badName, 'text/plain'), 1);
    } catch (\InvalidArgumentException $e) {
        $rejected = true;
    }
    $assert($rejected, "StorageService rejects disallowed extension: {$badName}");
}

// 2b. Reject MIME mismatch (PHP code disguised as .jpg)
$mimeMismatchRejected = false;
try {
    $storage->save($makeUploadedFile("<?php echo 'not-a-jpeg';\n", 'fake.jpg', 'image/jpeg'), 1);
} catch (\InvalidArgumentException $e) {
    $mimeMismatchRejected = true;
}
$assert($mimeMismatchRejected, 'StorageService rejects PHP payload disguised as .jpg via finfo');

// 2c. Accept valid PNG (1x1 transparent PNG)
$pngBytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=');
$savedPng = $storage->save($makeUploadedFile($pngBytes, 'xray.png', 'text/html'), 1);
$assert(str_ends_with($savedPng['path'], '.png') && $savedPng['mime_type'] === 'image/png', 'StorageService accepts valid PNG and detects server-side image/png MIME');

// 2d. Accept valid PDF
$pdfBytes = "%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF\n";
$savedPdf = $storage->save($makeUploadedFile($pdfBytes, 'rapor.pdf', 'application/octet-stream'), 1);
$assert(str_ends_with($savedPdf['path'], '.pdf') && $savedPdf['mime_type'] === 'application/pdf', 'StorageService accepts valid PDF');

// 2e. FileController::view ignores client mime_type, sets nosniff, forces attachment on HTML
$htmlFile = $tmpRoot . DIRECTORY_SEPARATOR . 'legacy.html';
file_put_contents($htmlFile, '<html><body><script>alert(1)</script></body></html>');
$pngAbsPath = $storage->getAbsolutePath($savedPng['path']);

$makeFileController = function (array $meta, string $absPath): FileController {
    $fakeService = new class($meta, $absPath) extends FileService {
        private array $meta;
        private string $absPath;
        public function __construct(array $meta, string $absPath)
        {
            $this->meta = $meta;
            $this->absPath = $absPath;
        }
        public function getFileForView(int $clinicId, string $uuid): array
        {
            return ['meta' => $this->meta, 'path' => $this->absPath];
        }
    };
    $fakeContainer = new class($fakeService) implements ContainerInterface {
        private FileService $fs;
        public function __construct(FileService $fs)
        {
            $this->fs = $fs;
        }
        public function get(string $id): mixed
        {
            return match ($id) {
                FileService::class => $this->fs,
                Database::class => (new ReflectionClass(Database::class))->newInstanceWithoutConstructor(),
                \App\Core\Service\LoggerService::class => (new ReflectionClass(\App\Core\Service\LoggerService::class))->newInstanceWithoutConstructor(),
                \Psr\Log\LoggerInterface::class => new NullLogger(),
                PatientRepository::class => (new ReflectionClass(PatientRepository::class))->newInstanceWithoutConstructor(),
                default => null,
            };
        }
        public function has(string $id): bool
        {
            return true;
        }
    };
    return new FileController($fakeContainer);
};

$reqView = $requestFactory->createServerRequest('GET', '/api/files/view/test-uuid')->withAttribute('clinic_id', 1);

$fcHtml = $makeFileController(['mime_type' => 'text/html', 'original_name' => 'xss.html'], $htmlFile);
$resHtml = $fcHtml->view($reqView, new Response(), ['uuid' => 'test-uuid']);
$assert(
    $resHtml->getHeaderLine('X-Content-Type-Options') === 'nosniff'
    && str_starts_with($resHtml->getHeaderLine('Content-Disposition'), 'attachment;'),
    'FileController::view forces attachment + nosniff for HTML file (prevents Stored XSS)'
);

$fcPng = $makeFileController(['mime_type' => 'text/html', 'original_name' => 'img.png'], $pngAbsPath);
$resPng = $fcPng->view($reqView, new Response(), ['uuid' => 'test-uuid']);
$assert(
    $resPng->getHeaderLine('Content-Type') === 'image/png'
    && $resPng->getHeaderLine('X-Content-Type-Options') === 'nosniff'
    && str_starts_with($resPng->getHeaderLine('Content-Disposition'), 'inline;'),
    'FileController::view ignores spoofed text/html DB mime, serves image/png inline + nosniff'
);

// ======================================================
// 3. LogReaderService path traversal protection
// ======================================================
$logDir = $tmpRoot . DIRECTORY_SEPARATOR . 'logs';
mkdir($logDir, 0750, true);
file_put_contents($logDir . DIRECTORY_SEPARATOR . 'app-2026-12-27.log', "[2026-12-27T10:00:00+03:00] app.INFO: Hello {\"a\":1}\n");
file_put_contents($tmpRoot . DIRECTORY_SEPARATOR . 'secret.log', "[2026-12-27T10:00:00+03:00] app.ERROR: SECRET {\"a\":1}\n");

$logReader = new LogReaderService($logDir);
$assert(count($logReader->getLogs('2026-12-27')) === 1, 'LogReaderService reads valid YYYY-MM-DD log');
$assert(count($logReader->getLogs('../secret')) === 0, 'LogReaderService blocks ../ traversal');
$assert(count($logReader->getLogs('2026-02-31')) === 0, 'LogReaderService rejects invalid calendar date');
$assert(count($logReader->getLogs('2026-12-27/../../.env')) === 0, 'LogReaderService blocks mixed traversal');

// ======================================================
// 4. SMS template override protection + GenericHttpDriver SSRF & log redaction
// ======================================================
$smsSvc = new SmsService(
    (new ReflectionClass(SmsRepository::class))->newInstanceWithoutConstructor(),
    (new ReflectionClass(CryptoService::class))->newInstanceWithoutConstructor()
);
$merged = $smsSvc->mergeWithTemplateConfig(
    ['url' => 'https://api.trusted-sms.test/send', 'method' => 'POST', 'headers' => 'X-Api: {{api_key}}'],
    ['url' => 'http://169.254.169.254/latest/meta-data/', 'method' => 'GET', 'api_key' => 'secret123']
);
$assert(
    $merged['url'] === 'https://api.trusted-sms.test/send'
    && $merged['method'] === 'POST'
    && $merged['api_key'] === 'secret123',
    'SmsService::mergeWithTemplateConfig prevents user config from overriding template url/method'
);

$driver = new GenericHttpDriver();
$ssrfTargets = [
    'http://example.com/sms',
    'https://127.0.0.1/sms',
    'https://169.254.169.254/latest/meta-data/',
    'https://10.0.0.1/internal',
    'https://192.168.1.1/admin',
    'https://172.16.0.5/internal',
    'https://[::1]/loopback',
    'https://localhost/admin',
];
foreach ($ssrfTargets as $badUrl) {
    $blocked = false;
    try {
        $driver->send('5551234567', 'test', ['url' => $badUrl, 'method' => 'POST']);
    } catch (\RuntimeException $e) {
        $blocked = true;
    }
    $assert($blocked, "GenericHttpDriver blocks SSRF/non-HTTPS URL: {$badUrl}");
}

// Placeholder host injection test
$hostInjectBlocked = false;
try {
    $driver->send('5551234567', 'test', [
        'url' => 'https://api.example.com{{inj}}/sms',
        'method' => 'POST',
        'inj' => '@127.0.0.1'
    ]);
} catch (\RuntimeException $e) {
    $hostInjectBlocked = true;
}
$assert($hostInjectBlocked, 'GenericHttpDriver blocks host injection via template placeholder');

// Log URL redaction test
$sanitizeRef = new ReflectionMethod(GenericHttpDriver::class, 'sanitizeUrlForLog');
$sanitizeRef->setAccessible(true);
$redacted = $sanitizeRef->invoke($driver, 'https://user:pass@sms.provider.com/v1/send?username=abc&password=xyz&token=secret');
$assert(
    $redacted === 'https://sms.provider.com/v1/send'
    && !str_contains($redacted, 'pass')
    && !str_contains($redacted, 'token'),
    'GenericHttpDriver::sanitizeUrlForLog strips credentials and query parameters'
);

// ======================================================
// 5. Cross-tenant scoping in PaymentRepository, PatientRepository, DocumentRepository
// ======================================================
$fakeDb = new class extends Database {
    public array $queries = [];
    public array $fetchQueue = [];
    public function __construct()
    {
    }
    public function fetch(string $sql, array $params = []): array|false
    {
        $this->queries[] = ['type' => 'fetch', 'sql' => $sql, 'params' => $params];
        return array_shift($this->fetchQueue) ?? false;
    }
    public function fetchAll(string $sql, array $params = []): array
    {
        $this->queries[] = ['type' => 'fetchAll', 'sql' => $sql, 'params' => $params];
        return array_shift($this->fetchQueue) ?? [];
    }
    public function query(string $sql, array $params = []): \PDOStatement
    {
        $this->queries[] = ['type' => 'query', 'sql' => $sql, 'params' => $params];
        return new class extends \PDOStatement {
            public function rowCount(): int { return 1; }
        };
    }
};

// 5a. PaymentRepository::create blocks foreign patient_id
$fakeDb->queries = [];
$fakeDb->fetchQueue = [false];
$payRepo = new PaymentRepository($fakeDb, (new ReflectionClass(CryptoService::class))->newInstanceWithoutConstructor());
$foreignPayBlocked = false;
try {
    $payRepo->create(1, ['patient_id' => 999, 'amount' => 100, 'payment_type' => 'cash']);
} catch (\InvalidArgumentException $e) {
    $foreignPayBlocked = true;
}
$assert($foreignPayBlocked && count($fakeDb->queries) === 1, 'PaymentRepository::create rejects cross-tenant patient_id before INSERT');

// 5b. PaymentRepository::getTransactionDetailWithServices scopes cln_appointments by clinic_id
$fakeDb->queries = [];
$fakeDb->fetchQueue = [false];
$detail = $payRepo->getTransactionDetailWithServices(1, 555);
$assert(
    empty($detail['services'])
    && str_contains($fakeDb->queries[0]['sql'], 'clinic_id = ?')
    && $fakeDb->queries[0]['params'] === [1, 555],
    'PaymentRepository::getTransactionDetailWithServices scopes appointment lookup by clinic_id'
);

// 5c. PaymentRepository::updateAppointmentPaymentStatus respects discounts + epicrisis + clinic_id
$fakeDb->queries = [];
$fakeDb->fetchQueue = [
    ['id' => 77, 'general_discount_amount' => 50], // appointment belongs to clinic 1
    ['total' => 250], // items net (after item discount) -> net debt = 200
    ['total' => 200], // paid = 200 -> paid!
    ['examination_count' => 1, 'epicrisis_count' => 0], // has exam, no epicrisis -> must NOT mark completed
];
$payRepo->updateAppointmentPaymentStatus(1, 77);
$lastQuery = end($fakeDb->queries);
$assert(
    str_contains($lastQuery['sql'], 'clinic_id = ?')
    && !str_contains($lastQuery['sql'], "status = 'completed'")
    && $lastQuery['params'] === ['paid', 1, 77],
    'PaymentRepository::updateAppointmentPaymentStatus scopes by clinic_id, applies discount, preserves epicrisis guard'
);

// 5d. PatientRepository::update and delete do NOT touch search_index for foreign patient
$fakeDb->queries = [];
$fakeDb->fetchQueue = [false];
$ptRepo = new PatientRepository(
    $fakeDb,
    (new ReflectionClass(CryptoService::class))->newInstanceWithoutConstructor(),
    (new ReflectionClass(ActivityLogger::class))->newInstanceWithoutConstructor()
);
$updRes = $ptRepo->update(1, 888, ['name' => 'Hack']);
$assert($updRes === false && count($fakeDb->queries) === 1, 'PatientRepository::update returns false without deleting search_index for foreign patient');

$fakeDb->queries = [];
$fakeDb->fetchQueue = [false];
$delRes = $ptRepo->delete(1, 888, 1);
$assert($delRes === false && count($fakeDb->queries) === 1, 'PatientRepository::delete returns false without deleting search_index for foreign patient');

// 5e. DocumentRepository::getTemplateById scopes by clinic_id OR clinic_id IS NULL
$fakeDb->queries = [];
$fakeDb->fetchQueue = [false];
$docRepo = new DocumentRepository($fakeDb);
$docRepo->getTemplateById(42, 7);
$assert(
    str_contains($fakeDb->queries[0]['sql'], '(clinic_id = ? OR clinic_id IS NULL)')
    && $fakeDb->queries[0]['params'] === [42, 7],
    'DocumentRepository::getTemplateById scopes template lookup to clinic_id or system (NULL)'
);

// ======================================================
// 6. config/settings.php LOG_LEVEL match()
// ======================================================
foreach (['DEBUG' => \Monolog\Level::Debug, 'INFO' => \Monolog\Level::Info, 'WARNING' => \Monolog\Level::Warning, 'ERROR' => \Monolog\Level::Error, 'UNKNOWN' => \Monolog\Level::Warning] as $lvl => $expected) {
    $_ENV['LOG_LEVEL'] = $lvl;
    $_ENV['DB_HOST'] = 'localhost';
    $_ENV['DB_NAME'] = 'test';
    $_ENV['DB_USER'] = 'root';
    $_ENV['DB_PASS'] = '';
    $cfg = require __DIR__ . '/../config/settings.php';
    $assert($cfg['settings']['logger']['level'] === $expected, "config/settings.php maps LOG_LEVEL={$lvl} correctly");
}

// ======================================================
// 7. Cycle #7 P0: Cross-tenant FK write validation + scoped JOINs
// ======================================================
$noCrypto = (new ReflectionClass(CryptoService::class))->newInstanceWithoutConstructor();
$noActivity = (new ReflectionClass(ActivityLogger::class))->newInstanceWithoutConstructor();

// 7a. AppointmentRepository rejects foreign patient_id / doctor_id / type_id on create & update, and scopes JOINs
$apptRepo = new AppointmentRepository($fakeDb, $noCrypto, $noActivity);

$fakeDb->queries = [];
$fakeDb->fetchQueue = [false]; // patient not in clinic 1
$apptForeignPatient = false;
try {
    $apptRepo->createAppointment(1, ['patient_id' => 999, 'type_id' => 1, 'appointment_date' => '2026-12-29 10:00:00']);
} catch (\InvalidArgumentException $e) {
    $apptForeignPatient = true;
}
$assert($apptForeignPatient && count($fakeDb->queries) === 1, 'AppointmentRepository::createAppointment rejects cross-tenant patient_id before INSERT');

$fakeDb->queries = [];
$fakeDb->fetchQueue = [['id' => 10], ['id' => 2], false]; // patient ok, type ok, doctor foreign
$apptForeignDoctor = false;
try {
    $apptRepo->createAppointment(1, ['patient_id' => 10, 'type_id' => 2, 'doctor_id' => 888, 'appointment_date' => '2026-12-29 10:00:00']);
} catch (\InvalidArgumentException $e) {
    $apptForeignDoctor = true;
}
$assert($apptForeignDoctor && count($fakeDb->queries) === 3, 'AppointmentRepository::createAppointment rejects cross-tenant doctor_id before INSERT');

$fakeDb->queries = [];
$fakeDb->fetchQueue = [false]; // foreign type on update
$apptForeignTypeUpd = false;
try {
    $apptRepo->updateAppointment(1, 50, ['type_id' => 777, 'appointment_date' => '2026-12-29 11:00:00']);
} catch (\InvalidArgumentException $e) {
    $apptForeignTypeUpd = true;
}
$assert($apptForeignTypeUpd && count($fakeDb->queries) === 1, 'AppointmentRepository::updateAppointment rejects cross-tenant type_id before UPDATE');

$fakeDb->queries = [];
$fakeDb->fetchQueue = [false];
$apptRepo->findById(1, 50);
$assert(
    str_contains($fakeDb->queries[0]['sql'], 'p.clinic_id = a.clinic_id')
    && str_contains($fakeDb->queries[0]['sql'], 'u.clinic_id = a.clinic_id'),
    'AppointmentRepository::findById scopes ptn_cards and sys_users JOINs by clinic_id'
);

// 7b. SurgeryRepository rejects foreign patient_id / doctor_id on create & update, and scopes JOINs
$surgRepo = new SurgeryRepository($fakeDb, $noCrypto, $noActivity);

$fakeDb->queries = [];
$fakeDb->fetchQueue = [false];
$surgForeignPatient = false;
try {
    $surgRepo->create(1, ['patient_id' => 999, 'doctor_id' => 5, 'surgery_date' => '2026-12-29 10:00:00']);
} catch (\InvalidArgumentException $e) {
    $surgForeignPatient = true;
}
$assert($surgForeignPatient && count($fakeDb->queries) === 1, 'SurgeryRepository::create rejects cross-tenant patient_id before INSERT');

$fakeDb->queries = [];
$fakeDb->fetchQueue = [['id' => 10], false];
$surgForeignDoctor = false;
try {
    $surgRepo->update(1, 3, ['patient_id' => 10, 'doctor_id' => 888, 'surgery_date' => '2026-12-29 10:00:00']);
} catch (\InvalidArgumentException $e) {
    $surgForeignDoctor = true;
}
$assert($surgForeignDoctor && count($fakeDb->queries) === 2, 'SurgeryRepository::update rejects cross-tenant doctor_id before UPDATE');

$fakeDb->queries = [];
$fakeDb->fetchQueue = [false, []];
$surgRepo->findById(1, 3);
$surgRepo->list(1);
$assert(
    str_contains($fakeDb->queries[0]['sql'], 'p.clinic_id = s.clinic_id')
    && str_contains($fakeDb->queries[0]['sql'], 'u.clinic_id = s.clinic_id')
    && str_contains($fakeDb->queries[1]['sql'], 'p.clinic_id = s.clinic_id')
    && str_contains($fakeDb->queries[1]['sql'], 'u.clinic_id = s.clinic_id'),
    'SurgeryRepository::findById and list scope ptn_cards and sys_users JOINs by clinic_id'
);

// 7c. LabRepository validates FKs and scopes getPanelItems by clinic_id
$labRepo = new LabRepository($fakeDb, $noCrypto);

$fakeDb->queries = [];
$fakeDb->fetchQueue = [false];
$labForeignPatient = false;
try {
    $labRepo->createResult(['clinic_id' => 1, 'patient_id' => 999, 'doctor_id' => 2, 'result_date' => '2026-12-28']);
} catch (\InvalidArgumentException $e) {
    $labForeignPatient = true;
}
$assert($labForeignPatient && count($fakeDb->queries) === 1, 'LabRepository::createResult rejects cross-tenant patient_id');

$fakeDb->queries = [];
$fakeDb->fetchQueue = [['id' => 10], ['id' => 2], false]; // foreign panel_id
$labForeignPanel = false;
try {
    $labRepo->createResult(['clinic_id' => 1, 'patient_id' => 10, 'doctor_id' => 2, 'panel_id' => 777, 'result_date' => '2026-12-28']);
} catch (\InvalidArgumentException $e) {
    $labForeignPanel = true;
}
$assert($labForeignPanel && count($fakeDb->queries) === 3, 'LabRepository::createResult rejects cross-tenant panel_id');

$fakeDb->queries = [];
$fakeDb->fetchQueue = [[]];
$labRepo->getPanelItems(55, 1);
$assert(
    str_contains($fakeDb->queries[0]['sql'], 'cln_lab_test_panels')
    && str_contains($fakeDb->queries[0]['sql'], 'tp.clinic_id = ?')
    && $fakeDb->queries[0]['params'] === [55, 1],
    'LabRepository::getPanelItems scopes panel lookup by cln_lab_test_panels.clinic_id'
);

// 7d. ExaminationRepository rejects foreign patient_id / appointment_id on create & update
$examRepo = new ExaminationRepository($fakeDb, $noCrypto);

$fakeDb->queries = [];
$fakeDb->fetchQueue = [false];
$examForeignPatient = false;
try {
    $examRepo->create(['clinic_id' => 1, 'patient_id' => 999, 'doctor_user_id' => 2]);
} catch (\InvalidArgumentException $e) {
    $examForeignPatient = true;
}
$assert($examForeignPatient && count($fakeDb->queries) === 1, 'ExaminationRepository::create rejects cross-tenant patient_id');

$fakeDb->queries = [];
$fakeDb->fetchQueue = [['id' => 10], false];
$examForeignAppt = false;
try {
    $examRepo->update(1, 5, ['patient_id' => 10, 'appointment_id' => 888]);
} catch (\InvalidArgumentException $e) {
    $examForeignAppt = true;
}
$assert($examForeignAppt && count($fakeDb->queries) === 2, 'ExaminationRepository::update rejects cross-tenant appointment_id');

// 7e. FileService / FileRepository validates related_id ownership BEFORE saving file
$fileRepo = new FileRepository($fakeDb);
$fileSvc = new FileService($storage, $fileRepo, $noCrypto);
$fakeDb->queries = [];
$fakeDb->fetchQueue = [false];
$fileForeignRejected = false;
try {
    $fileSvc->upload($makeUploadedFile($pngBytes, 'doc.png', 'image/png'), 1, 'patient', 999, 1);
} catch (\InvalidArgumentException $e) {
    $fileForeignRejected = true;
}
$assert($fileForeignRejected && count($fakeDb->queries) === 1, 'FileService::upload rejects cross-tenant related_id before disk/DB write');

$fakeDb->queries = [];
$fileRepo->assertRelatedRecordBelongsToClinic(1, 'patient', null);
$assert(count($fakeDb->queries) === 0, 'FileRepository::assertRelatedRecordBelongsToClinic allows null related_id');

// 7f. UserRepository::findRoleById scoped by clinic_id (no cross-tenant admin oracle on DELETE /api/users/{id})
$userRepo = new UserRepository($fakeDb, new NullLogger());
$fakeDb->queries = [];
$fakeDb->fetchQueue = [false];
$roleOracle = $userRepo->findRoleById(99, 1);
$assert(
    $roleOracle === null
    && str_contains($fakeDb->queries[0]['sql'], 'clinic_id = ?')
    && $fakeDb->queries[0]['params'] === [99, 1],
    'UserRepository::findRoleById scopes lookup by clinic_id'
);

$userCtrlContainer = new class implements ContainerInterface {
    public function get(string $id): mixed
    {
        return match ($id) {
            Database::class => (new ReflectionClass(Database::class))->newInstanceWithoutConstructor(),
            default => null,
        };
    }
    public function has(string $id): bool { return true; }
};
$fakeDb->queries = [];
$fakeDb->fetchQueue = [false]; // foreign user (even if admin in clinic 2) returns null for clinic 1
$userCtrl = new UserController($userCtrlContainer, $userRepo);
$reqDelUser = $requestFactory->createServerRequest('DELETE', '/api/users/99')
    ->withAttribute('clinic_id', 1)
    ->withAttribute('jwt_payload', (object) ['sub' => 1, 'clinic_id' => 1, 'role' => 'admin']);
$resDelUser = $userCtrl->deleteUser($reqDelUser, new Response(), ['id' => '99']);
$assert($resDelUser->getStatusCode() === 404, 'UserController::deleteUser returns 404 (not 403 oracle) for foreign user ID');

// ======================================================
// 8. Cycle #7 P1: Session Cookie Flags + TenantMiddleware Same-Origin CSRF
// ======================================================
$httpsCookieParams = SessionService::getCookieParams(['HTTPS' => 'on']);
$assert(
    $httpsCookieParams['secure'] === true
    && $httpsCookieParams['httponly'] === true
    && $httpsCookieParams['samesite'] === 'Lax'
    && $httpsCookieParams['path'] === '/',
    'SessionService::getCookieParams enables Secure, HttpOnly, SameSite=Lax on HTTPS'
);
$httpCookieParams = SessionService::getCookieParams(['HTTPS' => 'off', 'SERVER_PORT' => 80]);
$assert(
    $httpCookieParams['secure'] === false
    && $httpCookieParams['httponly'] === true
    && $httpCookieParams['samesite'] === 'Lax',
    'SessionService::getCookieParams preserves HttpOnly + SameSite=Lax with secure=false on local HTTP'
);

$tenantMwCookie = new TenantMiddleware(new NullLogger(), $makeSession(['clinic_id' => 1, 'user_id' => 5, 'role' => 'admin']));
$reqApiGet = $requestFactory->createServerRequest('GET', 'https://pozitifklinik.tr/api/patients');
$assert($tenantMwCookie->process($reqApiGet, $okHandler)->getStatusCode() === 200, 'TenantMiddleware allows cookie-session GET without Origin');

$reqApiPostNoOrigin = $requestFactory->createServerRequest('POST', 'https://pozitifklinik.tr/api/patients');
$assert($tenantMwCookie->process($reqApiPostNoOrigin, $okHandler)->getStatusCode() === 403, 'TenantMiddleware blocks cookie-session POST without Origin/Referer (403)');

$reqApiPostEvilOrigin = $reqApiPostNoOrigin->withHeader('Origin', 'https://evil.example');
$assert($tenantMwCookie->process($reqApiPostEvilOrigin, $okHandler)->getStatusCode() === 403, 'TenantMiddleware blocks cross-origin cookie-session POST (403)');

$reqApiPostSameOrigin = $reqApiPostNoOrigin->withHeader('Origin', 'https://pozitifklinik.tr');
$assert($tenantMwCookie->process($reqApiPostSameOrigin, $okHandler)->getStatusCode() === 200, 'TenantMiddleware allows same-origin cookie-session POST (200)');

$reqApiPutReferer = $requestFactory->createServerRequest('PUT', 'https://pozitifklinik.tr/api/clinic/settings')
    ->withHeader('Referer', 'https://pozitifklinik.tr/admin/settings');
$assert($tenantMwCookie->process($reqApiPutReferer, $okHandler)->getStatusCode() === 200, 'TenantMiddleware allows same-origin Referer cookie-session PUT (200)');

$reqApiPostBearer = $reqApiPostNoOrigin->withHeader('Authorization', 'Bearer ' . $clinicJwt);
$assert($tenantMwCookie->process($reqApiPostBearer, $okHandler)->getStatusCode() === 200, 'TenantMiddleware leaves Bearer JWT POST untouched without Origin (200)');

// ======================================================
// 9. Cycle #7 P1: Super-Admin Login Rate Limit + Spoof-Proof Client IP
// ======================================================
$loginRef = new ReflectionMethod(PlatformAuthController::class, 'login');
$loginMiddlewareAttrs = $loginRef->getAttributes(\App\Core\Attributes\Middleware::class);
$hasPlatformRateLimit = false;
foreach ($loginMiddlewareAttrs as $attr) {
    $args = $attr->getArguments();
    if (($args[0] ?? null) === RateLimitMiddleware::class) {
        $hasPlatformRateLimit = true;
    }
}
$assert($hasPlatformRateLimit, 'PlatformAuthController::login has RateLimitMiddleware attached');

$rlMw = new RateLimitMiddleware($fakeDb, 10, 60, ['10.0.0.0/8']);

$reqSpoofDirect = $requestFactory->createServerRequest('POST', 'https://pozitifklinik.tr/platform-admin/login', [
    'REMOTE_ADDR' => '198.51.100.77',
    'HTTP_CLIENT_IP' => '1.2.3.4',
    'HTTP_X_FORWARDED_FOR' => '5.6.7.8',
    'HTTP_CF_CONNECTING_IP' => '9.9.9.9',
]);
$assert($rlMw->getClientIp($reqSpoofDirect) === '198.51.100.77', 'RateLimitMiddleware ignores spoofed headers when REMOTE_ADDR is untrusted');

$reqCf = $requestFactory->createServerRequest('POST', 'https://pozitifklinik.tr/platform-admin/login', [
    'REMOTE_ADDR' => '173.245.48.10',
    'HTTP_CLIENT_IP' => '1.1.1.1',
    'HTTP_CF_CONNECTING_IP' => '203.0.113.42',
]);
$assert($rlMw->getClientIp($reqCf) === '203.0.113.42', 'RateLimitMiddleware trusts CF-Connecting-IP when REMOTE_ADDR is Cloudflare');

$reqTrustedProxy = $requestFactory->createServerRequest('POST', 'https://pozitifklinik.tr/platform-admin/login', [
    'REMOTE_ADDR' => '10.0.0.5',
    'HTTP_CLIENT_IP' => '1.1.1.1',
    'HTTP_X_FORWARDED_FOR' => '198.51.100.1, 203.0.113.99, 10.0.0.2',
]);
$assert($rlMw->getClientIp($reqTrustedProxy) === '203.0.113.99', 'RateLimitMiddleware picks rightmost untrusted X-Forwarded-For IP behind TRUSTED_PROXIES and ignores HTTP_CLIENT_IP');

// ======================================================
// 10. Cycle #7 P1: admin Role Gate on Clinic Settings & SMS Mutations
// ======================================================
$stubTenantRepo = new class extends TenantRepository {
    public bool $throwOnUpdate = false;
    public function __construct() {}
    public function getBasicInfo(int $clinicId): ?array { return ['id' => $clinicId, 'name' => 'Demo Klinik']; }
    public function getDisplayConfig(int $clinicId): array { return ['modules' => []]; }
    public function updateBasicInfo(int $clinicId, array $data): bool
    {
        if ($this->throwOnUpdate) {
            throw new \RuntimeException('SQLSTATE[42S02]: secret_internal_table_leak');
        }
        return true;
    }
    public function updateDisplayConfig(int $clinicId, array $config): bool { return true; }
};
$stubLoggerSvc = new class extends \App\Core\Service\LoggerService {
    public function __construct() {}
    public function getLogger(?int $clinicId = null): \Psr\Log\LoggerInterface { return new NullLogger(); }
};
$ctrlContainer = new class($stubLoggerSvc) implements ContainerInterface {
    public function __construct(private \App\Core\Service\LoggerService $ls) {}
    public function get(string $id): mixed
    {
        return match ($id) {
            Database::class => (new ReflectionClass(Database::class))->newInstanceWithoutConstructor(),
            \App\Core\Service\LoggerService::class => $this->ls,
            default => null,
        };
    }
    public function has(string $id): bool { return true; }
};
$settingsCtrl = new SettingsController(
    $ctrlContainer,
    $stubTenantRepo,
    (new ReflectionClass(\App\Domain\Email\EmailService::class))->newInstanceWithoutConstructor()
);

foreach (['secretary', 'doctor'] as $nonAdminRole) {
    $reqRole = $requestFactory->createServerRequest('PUT', '/api/clinic/settings')
        ->withAttribute('clinic_id', 1)
        ->withAttribute('jwt_payload', (object) ['sub' => 2, 'clinic_id' => 1, 'role' => $nonAdminRole])
        ->withParsedBody(['name' => 'Hacked']);
    $assert($settingsCtrl->updateSettings($reqRole, new Response())->getStatusCode() === 403, "SettingsController::updateSettings blocks {$nonAdminRole} with 403");
    $assert($settingsCtrl->updateDisplaySettings($reqRole, new Response())->getStatusCode() === 403, "SettingsController::updateDisplaySettings blocks {$nonAdminRole} with 403");
    $assert($settingsCtrl->getSettings($reqRole, new Response())->getStatusCode() === 200, "SettingsController::getSettings stays open (200) for {$nonAdminRole}");
    $assert($settingsCtrl->getDisplaySettings($reqRole, new Response())->getStatusCode() === 200, "SettingsController::getDisplaySettings stays open (200) for {$nonAdminRole}");
}

$stubSmsSvc = new class extends SmsService {
    public function __construct() {}
    public function saveSettings(int $clinicId, int $providerId, array $configData): void
    {
        throw new \RuntimeException('INTERNAL_SMS_CREDENTIAL_SECRET_LEAK');
    }
    public function sendSms(int $clinicId, string $phone, string $message): bool
    {
        throw new \RuntimeException('INTERNAL_GATEWAY_TOKEN_LEAK');
    }
};
$smsCtrl = new TenantSmsController(
    $ctrlContainer,
    $stubSmsSvc,
    (new ReflectionClass(SmsRepository::class))->newInstanceWithoutConstructor()
);

foreach (['secretary', 'doctor'] as $nonAdminRole) {
    $reqSmsRole = $requestFactory->createServerRequest('PUT', '/api/settings/sms')
        ->withAttribute('clinic_id', 1)
        ->withAttribute('jwt_payload', (object) ['sub' => 2, 'clinic_id' => 1, 'role' => $nonAdminRole])
        ->withParsedBody(['provider_id' => 1, 'config' => ['k' => 'v'], 'phone' => '5551234567']);
    $assert($smsCtrl->updateSettings($reqSmsRole, new Response())->getStatusCode() === 403, "TenantSmsController::updateSettings blocks {$nonAdminRole} with 403");
    $assert($smsCtrl->sendTestSms($reqSmsRole, new Response())->getStatusCode() === 403, "TenantSmsController::sendTestSms blocks {$nonAdminRole} with 403");
}

// ======================================================
// 11. Cycle #7 P2: Sanitized API JSON Error Responses (No Raw Exception Leak)
// ======================================================
$stubTenantRepo->throwOnUpdate = true;
$reqAdminSettings = $requestFactory->createServerRequest('PUT', '/api/clinic/settings')
    ->withAttribute('clinic_id', 1)
    ->withAttribute('jwt_payload', (object) ['sub' => 1, 'clinic_id' => 1, 'role' => 'admin'])
    ->withParsedBody([
        'name' => 'Valid Clinic',
        'phone' => null,
        'email' => null,
        'website' => null,
        'address' => null,
        'province_id' => null,
        'district_id' => null,
        'tax_office' => null,
        'tax_number' => null,
        'description' => null,
        'working_hours' => null,
    ]);
$resSettingsErr = $settingsCtrl->updateSettings($reqAdminSettings, new Response());
$assert(
    $resSettingsErr->getStatusCode() === 500
    && !str_contains((string) $resSettingsErr->getBody(), 'secret_internal_table_leak'),
    'SettingsController::updateSettings sanitizes 500 exception message'
);

$reqAdminSms = $requestFactory->createServerRequest('PUT', '/api/settings/sms')
    ->withAttribute('clinic_id', 1)
    ->withAttribute('jwt_payload', (object) ['sub' => 1, 'clinic_id' => 1, 'role' => 'admin'])
    ->withParsedBody(['provider_id' => 1, 'config' => ['k' => 'v'], 'phone' => '5551234567']);
$resSmsSaveErr = $smsCtrl->updateSettings($reqAdminSms, new Response());
$resSmsTestErr = $smsCtrl->sendTestSms($reqAdminSms, new Response());
$assert(
    $resSmsSaveErr->getStatusCode() === 500
    && !str_contains((string) $resSmsSaveErr->getBody(), 'INTERNAL_SMS_CREDENTIAL_SECRET_LEAK')
    && $resSmsTestErr->getStatusCode() === 500
    && !str_contains((string) $resSmsTestErr->getBody(), 'INTERNAL_GATEWAY_TOKEN_LEAK'),
    'TenantSmsController sanitizes 500 exception messages on updateSettings and sendTestSms'
);

$reqBadJwt = $requestFactory->createServerRequest('GET', 'https://pozitifklinik.tr/api/patients')
    ->withHeader('Authorization', 'Bearer malformed.jwt');
$resBadTenantJwt = $tenantMwCookie->process($reqBadJwt, $okHandler);
$resBadPlatJwt = $mwAnon->process($reqBadJwt, $okHandler);
$assert(
    $resBadTenantJwt->getStatusCode() === 401
    && !str_contains((string) $resBadTenantJwt->getBody(), 'Wrong number of segments')
    && $resBadPlatJwt->getStatusCode() === 401
    && !str_contains((string) $resBadPlatJwt->getBody(), 'Wrong number of segments'),
    'TenantMiddleware and PlatformAdminMiddleware sanitize JWT exception messages'
);

// ======================================================
// 12. Cycle #12 Pass #3: Twig Sandbox SSTI, UserController Hierarchy/Self-Lockout,
//     getDoctorInfo Clinic Scoping, and Sanitized Platform Error Responses
// ======================================================

// 12a. DocumentService::renderTemplate Twig sandbox + legitimate epicrisis render
$slimTwig = new \Slim\Views\Twig(new \Twig\Loader\ArrayLoader(['app.twig' => 'app-ok']));
$docService = new DocumentService(
    $docRepo,
    $ptRepo,
    $examRepo,
    $labRepo,
    $stubTenantRepo,
    $noCrypto,
    $slimTwig,
    new NullLogger(),
    $fakeDb,
    $storage
);

$legitTemplate = [
    'css_styles' => 'body { font-size: 11pt; }',
    'header_html' => '<h1>{{ clinic.name|upper }}</h1>',
    'content_html' => '{% set count = diagnoses|length %}'
        . '{% if count > 0 %}<ul>{% for d in diagnoses %}<li>{{ d.code }} - {{ d.name }}</li>{% endfor %}</ul>{% endif %}'
        . '<p>{{ examination.anamnez|nl2br }}</p>'
        . '<p>{{ patient.name }}</p>',
    'footer_html' => '<p>{{ doctor.name|default("Belirtilmemiş") }} | {{ "2026-12-28"|date("d.m.Y") }}</p>',
];
$renderedEpicrisis = $docService->renderTemplate($legitTemplate, [
    'clinic' => ['name' => 'Pozitif Klinik'],
    'patient' => ['name' => '<script>alert(1)</script>'],
    'examination' => ['anamnez' => "Satır 1\nSatır 2"],
    'diagnoses' => [['code' => 'J00', 'name' => 'Akut nazofarenjit']],
    'doctor' => ['name' => 'Dr. Ayşe'],
]);
$assert(
    str_contains($renderedEpicrisis, 'POZITIF KLINIK') || str_contains($renderedEpicrisis, 'POZİTİF KLİNİK')
    || str_contains($renderedEpicrisis, 'POZITIF')
    ,
    'DocumentService::renderTemplate renders uppercase clinic header'
);
$assert(
    str_contains($renderedEpicrisis, '<li>J00 - Akut nazofarenjit</li>')
    && str_contains($renderedEpicrisis, "Satır 1<br />\nSatır 2")
    && str_contains($renderedEpicrisis, '&lt;script&gt;alert(1)&lt;/script&gt;')
    && !str_contains($renderedEpicrisis, '<script>alert(1)</script>')
    && str_contains($renderedEpicrisis, 'Dr. Ayşe | 28.12.2026'),
    'DocumentService::renderTemplate renders legitimate epikriz (if/for/set/length/nl2br/date/autoescape)'
);
$assert(
    !$slimTwig->getEnvironment()->hasExtension(\Twig\Extension\SandboxExtension::class),
    'DocumentService::renderTemplate does NOT globally sandbox app-wide Twig environment'
);

foreach ([
    'filter RCE' => "{{ ['id']|filter('system') }}",
    'map filter' => "{{ ['id']|map('system') }}",
    'reduce filter' => "{{ ['id']|reduce('system') }}",
    'sort filter' => "{{ ['id', 'ls']|sort('system') }}",
    'raw filter' => "{{ patient.name|raw }}",
    'function call' => "{{ constant('PHP_VERSION') }}",
] as $sstiLabel => $sstiPayload) {
    $sstiBlocked = false;
    try {
        $docService->renderTemplate(['content_html' => $sstiPayload], ['patient' => ['name' => '<b>x</b>']]);
    } catch (\Twig\Sandbox\SecurityError $e) {
        $sstiBlocked = true;
    }
    $assert($sstiBlocked, "DocumentService::renderTemplate blocks Twig SSTI ({$sstiLabel}) with SecurityError");
}

$objMethodBlocked = false;
try {
    $docService->renderTemplate(
        ['content_html' => '{{ obj.leak() }}'],
        ['obj' => new class { public function leak(): string { return 'SECRET'; } }]
    );
} catch (\Twig\Sandbox\SecurityError $e) {
    $objMethodBlocked = true;
}
$assert($objMethodBlocked, 'DocumentService::renderTemplate blocks arbitrary object method invocation');

// 12b. DocumentService::getDoctorInfo scopes sys_users query by clinic_id
$getDoctorRef = new ReflectionMethod(DocumentService::class, 'getDoctorInfo');
$getDoctorRef->setAccessible(true);
$fakeDb->queries = [];
$fakeDb->fetchQueue = [false];
$foreignDoc = $getDoctorRef->invoke($docService, 42, 7);
$assert(
    $foreignDoc['name'] === 'Belirtilmemiş'
    && str_contains($fakeDb->queries[0]['sql'], 'clinic_id = ?')
    && $fakeDb->queries[0]['params'] === [42, 7],
    'DocumentService::getDoctorInfo scopes doctor lookup by clinic_id and hides foreign doctor'
);

// 12c. UserController::updateUser hierarchy, self-lockout, and promotion guards
$reqAdminPut = function (int $targetId, array $body, int $actorId = 1, string $actorRole = 'admin') use ($requestFactory) {
    return $requestFactory->createServerRequest('PUT', "/api/users/{$targetId}")
        ->withAttribute('clinic_id', 1)
        ->withAttribute('jwt_payload', (object) ['sub' => $actorId, 'clinic_id' => 1, 'role' => $actorRole])
        ->withParsedBody($body);
};

// Block modifying another admin (403)
$fakeDb->queries = [];
$fakeDb->fetchQueue = [['id' => 2, 'clinic_id' => 1, 'username' => 'otheradmin', 'name' => 'Other Admin', 'role' => 'admin', 'specialty' => null, 'is_active' => 1]];
$resOtherAdmin = $userCtrl->updateUser($reqAdminPut(2, ['username' => 'otheradmin', 'name' => 'Hacked', 'role' => 'doctor', 'is_active' => 0], 1), new Response(), ['id' => '2']);
$assert($resOtherAdmin->getStatusCode() === 403, 'UserController::updateUser blocks modifying another admin with 403');

// Block self-demotion (400)
$fakeDb->queries = [];
$fakeDb->fetchQueue = [['id' => 1, 'clinic_id' => 1, 'username' => 'myadmin', 'name' => 'My Admin', 'role' => 'admin', 'specialty' => null, 'is_active' => 1]];
$resSelfDemote = $userCtrl->updateUser($reqAdminPut(1, ['username' => 'myadmin', 'name' => 'My Admin', 'role' => 'doctor', 'specialty' => null, 'is_active' => 1], 1), new Response(), ['id' => '1']);
$assert(in_array($resSelfDemote->getStatusCode(), [400, 403], true), 'UserController::updateUser blocks self-demotion from admin');

// Block self-deactivation with 0 and '0' (400)
$fakeDb->queries = [];
$fakeDb->fetchQueue = [['id' => 1, 'clinic_id' => 1, 'username' => 'myadmin', 'name' => 'My Admin', 'role' => 'admin', 'specialty' => null, 'is_active' => 1]];
$resSelfDeactInt = $userCtrl->updateUser($reqAdminPut(1, ['username' => 'myadmin', 'name' => 'My Admin', 'role' => 'admin', 'specialty' => null, 'is_active' => 0], 1), new Response(), ['id' => '1']);
$assert(in_array($resSelfDeactInt->getStatusCode(), [400, 403], true), 'UserController::updateUser blocks self-deactivation (is_active=0)');

$fakeDb->queries = [];
$fakeDb->fetchQueue = [['id' => 1, 'clinic_id' => 1, 'username' => 'myadmin', 'name' => 'My Admin', 'role' => 'admin', 'specialty' => null, 'is_active' => 1]];
$resSelfDeactStr = $userCtrl->updateUser($reqAdminPut(1, ['username' => 'myadmin', 'name' => 'My Admin', 'role' => 'admin', 'specialty' => null, 'is_active' => '0'], 1), new Response(), ['id' => '1']);
$assert(in_array($resSelfDeactStr->getStatusCode(), [400, 403], true), 'UserController::updateUser blocks self-deactivation (is_active="0")');

// Permit admin updating own name/username/password/specialty while staying active admin (200)
$fakeDb->queries = [];
$fakeDb->fetchQueue = [
    ['id' => 1, 'clinic_id' => 1, 'username' => 'myadmin', 'name' => 'My Admin', 'role' => 'admin', 'specialty' => null, 'is_active' => 1],
    false, // findByUsername check for new username -> no duplicate
];
$resSelfUpdateOk = $userCtrl->updateUser($reqAdminPut(1, [
    'username' => 'myadmin2',
    'name' => 'Updated Admin',
    'role' => 'admin',
    'specialty' => 'Kardiyoloji',
    'password' => 'newpass123',
    'is_active' => 1,
], 1), new Response(), ['id' => '1']);
$assert($resSelfUpdateOk->getStatusCode() === 200, 'UserController::updateUser allows admin to update own profile/password/specialty');

// Block promoting doctor/secretary to admin (403)
foreach (['doctor', 'secretary'] as $nonAdminTargetRole) {
    $fakeDb->queries = [];
    $fakeDb->fetchQueue = [['id' => 5, 'clinic_id' => 1, 'username' => 'staff1', 'name' => 'Staff One', 'role' => $nonAdminTargetRole, 'specialty' => null, 'is_active' => 1]];
    $resPromote = $userCtrl->updateUser($reqAdminPut(5, ['username' => 'staff1', 'name' => 'Staff One', 'role' => 'admin', 'specialty' => null, 'is_active' => 1], 1), new Response(), ['id' => '5']);
    $assert($resPromote->getStatusCode() === 403, "UserController::updateUser blocks promoting {$nonAdminTargetRole} to admin with 403");
}

// Permit updating regular staff (secretary -> doctor, deactivate staff) (200)
$fakeDb->queries = [];
$fakeDb->fetchQueue = [['id' => 6, 'clinic_id' => 1, 'username' => 'sec1', 'name' => 'Sec One', 'role' => 'secretary', 'specialty' => null, 'is_active' => 1]];
$resUpdateStaff = $userCtrl->updateUser($reqAdminPut(6, ['username' => 'sec1', 'name' => 'Dr One', 'role' => 'doctor', 'specialty' => 'Dahiliye', 'is_active' => 0], 1), new Response(), ['id' => '6']);
$assert($resUpdateStaff->getStatusCode() === 200, 'UserController::updateUser permits admin updating regular staff role/status');

// 12d. Sanitized error responses in ClinicPersonnelController & PlatformSmsController
$throwingUserRepo = new class($fakeDb, new NullLogger()) extends UserRepository {
    public function findByUsername(int $clinicId, string $username): ?array { return null; }
    public function findById(int $clinicId, int $userId): ?array
    {
        return ['id' => $userId, 'clinic_id' => $clinicId, 'username' => 'u1', 'name' => 'U1', 'role' => 'secretary', 'specialty' => null, 'is_active' => 1];
    }
    public function create(int $clinicId, array $data): int
    {
        throw new \RuntimeException('SENSITIVE_DB_CREATE_LEAK_TOKEN');
    }
    public function update(int $clinicId, int $userId, array $data): bool
    {
        throw new \RuntimeException('SENSITIVE_DB_UPDATE_LEAK_TOKEN');
    }
    public function delete(int $clinicId, int $userId): bool
    {
        throw new \RuntimeException('SENSITIVE_DB_DELETE_LEAK_TOKEN');
    }
};
$clinicPersonnelCtrl = new ClinicPersonnelController($userCtrlContainer, $throwingUserRepo);

$resCpCreate = $clinicPersonnelCtrl->create(
    $requestFactory->createServerRequest('POST', '/platform-admin/tenants/1/users')
        ->withParsedBody(['username' => 'sec1', 'name' => 'Sec', 'password' => 'pass1234', 'role' => 'secretary']),
    new Response(),
    ['clinicId' => '1']
);
$resCpUpdate = $clinicPersonnelCtrl->update(
    $requestFactory->createServerRequest('PUT', '/platform-admin/tenants/1/users/5')
        ->withParsedBody(['name' => 'Updated']),
    new Response(),
    ['clinicId' => '1', 'userId' => '5']
);
$resCpDelete = $clinicPersonnelCtrl->delete(
    $requestFactory->createServerRequest('DELETE', '/platform-admin/tenants/1/users/5'),
    new Response(),
    ['clinicId' => '1', 'userId' => '5']
);
$assert(
    $resCpCreate->getStatusCode() === 500
    && !str_contains((string) $resCpCreate->getBody(), 'SENSITIVE_DB_CREATE_LEAK_TOKEN')
    && $resCpUpdate->getStatusCode() === 500
    && !str_contains((string) $resCpUpdate->getBody(), 'SENSITIVE_DB_UPDATE_LEAK_TOKEN')
    && $resCpDelete->getStatusCode() === 500
    && !str_contains((string) $resCpDelete->getBody(), 'SENSITIVE_DB_DELETE_LEAK_TOKEN'),
    'ClinicPersonnelController sanitizes exception messages in create/update/delete'
);

$throwingPlatSmsRepo = new class extends SmsRepository {
    public function __construct() {}
    public function getProvider(int $id): ?array
    {
        return ['id' => $id, 'driver_key' => 'generic', 'template_config' => json_encode(['url' => 'https://api.example.com'])];
    }
};
$throwingPlatSmsSvc = new class extends SmsService {
    public function __construct() {}
    public function updateProvider(int $id, string $name, string $driverKey, array $templateConfig, array $configSchema): void
    {
        throw new \RuntimeException('PLAT_SMS_UPDATE_SECRET_LEAK');
    }
    public function createProvider(string $name, string $driverKey, array $templateConfig, array $configSchema): int
    {
        throw new \RuntimeException('PLAT_SMS_CREATE_SECRET_LEAK');
    }
    public function testConnection(string $driverKey, array $config, string $phone): bool
    {
        throw new \RuntimeException('PLAT_SMS_TEST_SECRET_LEAK');
    }
    public function deleteProvider(int $id): void
    {
        throw new \RuntimeException('PLAT_SMS_DELETE_SECRET_LEAK');
    }
    public function saveSettings(int $clinicId, int $providerId, array $configData): void
    {
        throw new \RuntimeException('PLAT_SMS_SAVE_SECRET_LEAK');
    }
};
$platSmsCtrl = new PlatformSmsController($userCtrlContainer, $throwingPlatSmsRepo, $throwingPlatSmsSvc);

$resPsUpd = $platSmsCtrl->updateProvider(
    $requestFactory->createServerRequest('PUT', '/platform-admin/sms/providers/1')
        ->withParsedBody(['name' => 'N', 'driver_key' => 'generic', 'template_config' => ['url' => 'https://a'], 'config_schema' => [['key' => 'k']]]),
    new Response(),
    ['id' => '1']
);
$resPsCr = $platSmsCtrl->createProvider(
    $requestFactory->createServerRequest('POST', '/platform-admin/sms/providers')
        ->withParsedBody(['name' => 'N', 'driver_key' => 'generic', 'template_config' => ['url' => 'https://a'], 'config_schema' => [['key' => 'k']]]),
    new Response()
);
$resPsVal = $platSmsCtrl->validateProvider(
    $requestFactory->createServerRequest('POST', '/platform-admin/sms/validate-provider')
        ->withParsedBody(['driver_key' => 'generic', 'template_config' => ['url' => 'https://a'], 'test_values' => ['k' => 'v'], 'test_phone' => '5551234567']),
    new Response()
);
$resPsTest = $platSmsCtrl->testClinicSms(
    $requestFactory->createServerRequest('POST', '/platform-admin/sms/test/1')
        ->withParsedBody(['provider_id' => 1, 'phone' => '5551234567', 'config' => ['k' => 'v']]),
    new Response(),
    ['clinicId' => '1']
);
$resPsDel = $platSmsCtrl->deleteProvider(
    $requestFactory->createServerRequest('DELETE', '/platform-admin/sms/providers/1'),
    new Response(),
    ['id' => '1']
);
$resPsSet = $platSmsCtrl->updateClinicSettings(
    $requestFactory->createServerRequest('PUT', '/platform-admin/sms/settings/1')
        ->withParsedBody(['provider_id' => 1, 'config' => ['k' => 'v']]),
    new Response(),
    ['clinicId' => '1']
);
$assert(
    $resPsUpd->getStatusCode() === 500 && !str_contains((string) $resPsUpd->getBody(), 'PLAT_SMS_UPDATE_SECRET_LEAK')
    && $resPsCr->getStatusCode() === 500 && !str_contains((string) $resPsCr->getBody(), 'PLAT_SMS_CREATE_SECRET_LEAK')
    && $resPsVal->getStatusCode() === 400 && !str_contains((string) $resPsVal->getBody(), 'PLAT_SMS_TEST_SECRET_LEAK')
    && $resPsTest->getStatusCode() === 400 && !str_contains((string) $resPsTest->getBody(), 'PLAT_SMS_TEST_SECRET_LEAK')
    && $resPsDel->getStatusCode() === 500 && !str_contains((string) $resPsDel->getBody(), 'PLAT_SMS_DELETE_SECRET_LEAK')
    && $resPsSet->getStatusCode() === 500 && !str_contains((string) $resPsSet->getBody(), 'PLAT_SMS_SAVE_SECRET_LEAK'),
    'PlatformSmsController sanitizes exception messages across all 6 endpoints'
);

// ======================================================
// 13. Cycle #17 HIGH: PaymentRepository discount/cancelled-payment accounting
//     and split-payment validation + DB transaction atomicity
// ======================================================

// 13a. Real in-memory SQLite execution for PaymentRepository accounting & transaction rollback
$sqlitePdo = new \PDO('sqlite::memory:');
$sqlitePdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
$sqlitePdo->setAttribute(\PDO::ATTR_DEFAULT_FETCH_MODE, \PDO::FETCH_ASSOC);
$sqlitePdo->sqliteCreateFunction('GREATEST', fn($a, $b) => max((float) $a, (float) $b));
$sqlitePdo->sqliteCreateFunction('DATE', fn($v) => $v === null ? null : substr((string) $v, 0, 10));

$sqlitePdo->exec("
    CREATE TABLE ptn_cards (id INTEGER PRIMARY KEY, clinic_id INTEGER, name TEXT, tc_no TEXT, phone TEXT);
    CREATE TABLE sys_users (id INTEGER PRIMARY KEY, clinic_id INTEGER, name TEXT);
    CREATE TABLE cln_services (id INTEGER PRIMARY KEY, name TEXT);
    CREATE TABLE cln_appointments (
        id INTEGER PRIMARY KEY,
        clinic_id INTEGER,
        patient_id INTEGER,
        doctor_id INTEGER,
        appointment_date TEXT,
        status TEXT DEFAULT 'pending',
        payment_status TEXT DEFAULT 'unpaid',
        general_discount_amount REAL DEFAULT 0
    );
    CREATE TABLE cln_appointment_items (
        id INTEGER PRIMARY KEY,
        clinic_id INTEGER,
        appointment_id INTEGER,
        service_id INTEGER,
        item_name TEXT,
        total_price REAL,
        discount_amount REAL DEFAULT 0,
        performer_id INTEGER
    );
    CREATE TABLE cln_payments (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        clinic_id INTEGER,
        patient_id INTEGER,
        appointment_id INTEGER,
        payment_type TEXT,
        amount REAL,
        currency TEXT DEFAULT 'TRY',
        payment_date TEXT,
        notes TEXT,
        status TEXT DEFAULT 'completed',
        created_by INTEGER
    );
    CREATE TABLE cln_examinations (id INTEGER PRIMARY KEY, clinic_id INTEGER, appointment_id INTEGER);
    CREATE TABLE cln_patient_documents (id INTEGER PRIMARY KEY, clinic_id INTEGER, appointment_id INTEGER, document_type TEXT);
");

$sqlitePdo->exec("
    INSERT INTO ptn_cards (id, clinic_id, name, tc_no, phone) VALUES (1, 1, 'Ali Veli', '', '');
    INSERT INTO ptn_cards (id, clinic_id, name, tc_no, phone) VALUES (2, 1, 'Ayse Yilmaz', '', '');
    INSERT INTO sys_users (id, clinic_id, name) VALUES (10, 1, 'Dr. Test');
    INSERT INTO cln_services (id, name) VALUES (1, 'Muayene');

    -- Patient 1, Appointment 100: gross 500, item discount 100, general discount 50 => net debt 350; paid 350 => 0 remaining
    INSERT INTO cln_appointments (id, clinic_id, patient_id, doctor_id, appointment_date, status, general_discount_amount)
        VALUES (100, 1, 1, 10, '2026-12-28 09:00:00', 'pending', 50);
    INSERT INTO cln_appointment_items (id, clinic_id, appointment_id, service_id, item_name, total_price, discount_amount, performer_id)
        VALUES (1, 1, 100, 1, 'Muayene', 500, 100, 10);
    INSERT INTO cln_payments (clinic_id, patient_id, appointment_id, payment_type, amount, payment_date, status, created_by)
        VALUES (1, 1, 100, 'cash', 350, '2026-12-28 09:30:00', 'completed', 10);
    -- Cancelled payment must NOT count toward total_paid
    INSERT INTO cln_payments (clinic_id, patient_id, appointment_id, payment_type, amount, payment_date, status, created_by)
        VALUES (1, 1, 100, 'credit_card', 200, '2026-12-28 09:35:00', 'cancelled', 10);

    -- Patient 2, Appointment 200: gross 100, general discount 250 (excess!) => clamped net debt 0
    INSERT INTO cln_appointments (id, clinic_id, patient_id, doctor_id, appointment_date, status, general_discount_amount)
        VALUES (200, 1, 2, 10, '2026-12-28 10:00:00', 'pending', 250);
    INSERT INTO cln_appointment_items (id, clinic_id, appointment_id, service_id, item_name, total_price, discount_amount, performer_id)
        VALUES (2, 1, 200, 1, 'Kontrol', 100, 0, 10);

    -- Patient 2, Appointment 201: gross 400, item discount 50, general discount 30 => net debt 320; paid 100 (+ cancelled 500) => 220 remaining
    INSERT INTO cln_appointments (id, clinic_id, patient_id, doctor_id, appointment_date, status, general_discount_amount)
        VALUES (201, 1, 2, 10, '2026-12-28 11:00:00', 'pending', 30);
    INSERT INTO cln_appointment_items (id, clinic_id, appointment_id, service_id, item_name, total_price, discount_amount, performer_id)
        VALUES (3, 1, 201, 1, 'Islem', 400, 50, 10);
    INSERT INTO cln_payments (clinic_id, patient_id, appointment_id, payment_type, amount, payment_date, status, created_by)
        VALUES (1, 2, 201, 'cash', 100, '2026-12-28 11:15:00', 'completed', 10);
    INSERT INTO cln_payments (clinic_id, patient_id, appointment_id, payment_type, amount, payment_date, status, created_by)
        VALUES (1, 2, 201, 'bank_transfer', 500, '2026-12-28 11:20:00', 'cancelled', 10);
");

$sqliteDb = new class($sqlitePdo) extends Database {
    public function __construct(private \PDO $pdo) {}
    public function getConnection(): \PDO { return $this->pdo; }
    public function query(string $sql, array $params = []): \PDOStatement
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    }
    public function fetch(string $sql, array $params = []): array|false
    {
        return $this->query($sql, $params)->fetch();
    }
    public function fetchAll(string $sql, array $params = []): array
    {
        return $this->query($sql, $params)->fetchAll();
    }
    public function beginTransaction(): bool { return $this->pdo->beginTransaction(); }
    public function commit(): bool { return $this->pdo->commit(); }
    public function rollBack(): bool { return $this->pdo->rollBack(); }
};
$passthroughCrypto = new class extends CryptoService {
    public function __construct() {}
    public function decrypt(?string $data): ?string { return $data; }
};
$realPayRepo = new PaymentRepository($sqliteDb, $passthroughCrypto);

// Discounted fully-paid appointment (100) and over-discounted (200) must NOT appear in getPendingPayments()
$pending = $realPayRepo->getPendingPayments(1);
$pendingIds = array_map(fn($r) => (int) $r['appointment_id'], $pending);
$assert(
    $pendingIds === [201]
    && abs((float) $pending[0]['total_debt'] - 320.0) < 0.001
    && abs((float) $pending[0]['total_paid'] - 100.0) < 0.001
    && abs((float) $pending[0]['remaining_amount'] - 220.0) < 0.001,
    'PaymentRepository::getPendingPayments excludes discounted fully-paid appointments and applies item/general discounts'
);

// Patient 1 balance must be exactly 0 (net debt 350 - completed paid 350; cancelled 200 excluded)
$bal1 = $realPayRepo->getPatientBalance(1, 1);
$assert(
    abs($bal1['total_debt'] - 350.0) < 0.001
    && abs($bal1['total_paid'] - 350.0) < 0.001
    && abs($bal1['balance'] - 0.0) < 0.001,
    'PaymentRepository::getPatientBalance shows 0 balance for discounted fully-paid appointment'
);

// Patient 2: Appointment 200 excess discount (-150) MUST NOT reduce Appointment 201 debt (320)
$bal2 = $realPayRepo->getPatientBalance(1, 2);
$assert(
    abs($bal2['total_debt'] - 320.0) < 0.001
    && abs($bal2['total_paid'] - 100.0) < 0.001
    && abs($bal2['balance'] - 220.0) < 0.001,
    'PaymentRepository::getPatientBalance clamps discount per appointment so Appt A discount cannot offset Appt B debt'
);

// getTransactionDetailWithServices excludes cancelled payment from totalPaid and deducts item + general discounts
$txDetail = $realPayRepo->getTransactionDetailWithServices(1, 201);
$assert(
    abs($txDetail['summary']['total_debt'] - 320.0) < 0.001
    && abs($txDetail['summary']['total_paid'] - 100.0) < 0.001
    && abs($txDetail['summary']['balance'] - 220.0) < 0.001
    && count($txDetail['payments']) === 1
    && ($txDetail['payments'][0]['status'] ?? '') === 'completed',
    'PaymentRepository::getTransactionDetailWithServices excludes cancelled payments and deducts item/general discounts'
);

// 13b. PHP-level guard in getTransactionDetailWithServices excludes cancelled payment even if DB mock returns it
$fakeDb->queries = [];
$fakeDb->fetchQueue = [['patient_id' => 1, 'app_date' => '2026-12-28', 'general_discount_amount' => 50]];
$fakeDb->fetchQueue[] = [['total_price' => 300, 'discount_amount' => 40]];
$fakeDb->fetchQueue[] = [
    ['amount' => 100, 'status' => 'completed'],
    ['amount' => 999, 'status' => 'cancelled'],
];
$mockTx = $payRepo->getTransactionDetailWithServices(1, 300);
$assert(
    abs($mockTx['summary']['total_debt'] - 210.0) < 0.001
    && abs($mockTx['summary']['total_paid'] - 100.0) < 0.001
    && abs($mockTx['summary']['balance'] - 110.0) < 0.001,
    'PaymentRepository::getTransactionDetailWithServices guards cancelled status in PHP aggregation too'
);

// 13c. createMultiple rejects empty array & rolls back atomically on mid-loop failure
$emptyMultiRejected = false;
try {
    $realPayRepo->createMultiple(1, [], 10);
} catch (\InvalidArgumentException $e) {
    $emptyMultiRejected = true;
}
$assert($emptyMultiRejected, 'PaymentRepository::createMultiple rejects empty payments array');

$beforeCount = (int) $sqlitePdo->query("SELECT COUNT(*) FROM cln_payments")->fetchColumn();
$multiRollbackTriggered = false;
try {
    $realPayRepo->createMultiple(1, [
        ['patient_id' => 1, 'appointment_id' => 100, 'payment_type' => 'cash', 'amount' => 50, 'status' => 'cancelled'],
        ['patient_id' => 999, 'appointment_id' => 100, 'payment_type' => 'cash', 'amount' => 25], // foreign patient -> throws
    ], 10);
} catch (\InvalidArgumentException $e) {
    $multiRollbackTriggered = true;
}
$afterRollbackCount = (int) $sqlitePdo->query("SELECT COUNT(*) FROM cln_payments")->fetchColumn();
$assert(
    $multiRollbackTriggered && $afterRollbackCount === $beforeCount && !$sqlitePdo->inTransaction(),
    'PaymentRepository::createMultiple rolls back transaction atomically on mid-loop failure'
);

// createMultiple forces status='completed' even if called directly with status='cancelled'
$createdMultiIds = $realPayRepo->createMultiple(1, [
    ['patient_id' => 2, 'appointment_id' => 201, 'payment_type' => 'cash', 'amount' => 20, 'status' => 'cancelled'],
    ['patient_id' => 2, 'appointment_id' => 201, 'payment_type' => 'credit_card', 'amount' => 30, 'status' => 'cancelled'],
], 10);
$savedStatuses = $sqlitePdo->query(
    "SELECT status FROM cln_payments WHERE id IN (" . implode(',', array_map('intval', $createdMultiIds)) . ")"
)->fetchAll(\PDO::FETCH_COLUMN);
$assert(
    count($createdMultiIds) === 2 && $savedStatuses === ['completed', 'completed'],
    'PaymentRepository::createMultiple commits atomically and forces status=completed'
);

// 13d. PaymentController::createPayment split & single validation + server-side status forcing
$payCtrl = new PaymentController($ctrlContainer, $realPayRepo);
$makePayReq = fn(mixed $body) => $requestFactory->createServerRequest('POST', '/api/payments')
    ->withAttribute('clinic_id', 1)
    ->withAttribute('jwt_payload', (object) ['sub' => 10, 'clinic_id' => 1, 'role' => 'admin'])
    ->withParsedBody($body);

$resEmptySplit = $payCtrl->createPayment($makePayReq(['payments' => []]), new Response());
$assert($resEmptySplit->getStatusCode() === 422, 'PaymentController rejects empty payments[] with 422');

$resNullSplit = $payCtrl->createPayment($makePayReq(['payments' => null]), new Response());
$assert($resNullSplit->getStatusCode() === 422, 'PaymentController rejects null payments with 422');

$resZeroAmt = $payCtrl->createPayment($makePayReq([
    'payments' => [['patient_id' => 2, 'amount' => 0, 'payment_type' => 'cash']]
]), new Response());
$assert($resZeroAmt->getStatusCode() === 422, 'PaymentController rejects zero amount in split payment with 422');

$resNegAmt = $payCtrl->createPayment($makePayReq([
    'payments' => [
        ['patient_id' => 2, 'amount' => 10, 'payment_type' => 'cash'],
        ['patient_id' => 2, 'amount' => -5, 'payment_type' => 'cash'],
    ]
]), new Response());
$assert($resNegAmt->getStatusCode() === 422, 'PaymentController rejects negative amount in split payment with 422');

$resBadType = $payCtrl->createPayment($makePayReq([
    'payments' => [['patient_id' => 2, 'amount' => 50, 'payment_type' => 'crypto']]
]), new Response());
$assert($resBadType->getStatusCode() === 422, 'PaymentController rejects invalid payment_type in split payment with 422');

$resBadPatient = $payCtrl->createPayment($makePayReq([
    'payments' => [['patient_id' => 0, 'amount' => 50, 'payment_type' => 'cash']]
]), new Response());
$assert($resBadPatient->getStatusCode() === 422, 'PaymentController rejects non-positive patient_id in split payment with 422');

$resSplitCancelledStatus = $payCtrl->createPayment($makePayReq([
    'payments' => [
        ['patient_id' => 2, 'appointment_id' => 201, 'amount' => 15, 'payment_type' => 'cash', 'status' => 'cancelled'],
    ]
]), new Response());
$splitBody = json_decode((string) $resSplitCancelledStatus->getBody(), true);
$splitId = (int) ($splitBody['data']['ids'][0] ?? 0);
$splitStatus = $sqlitePdo->query("SELECT status FROM cln_payments WHERE id = {$splitId}")->fetchColumn();
$assert(
    $resSplitCancelledStatus->getStatusCode() === 201 && $splitStatus === 'completed',
    'PaymentController split payment ignores client-supplied status and forces completed'
);

$resSingleCancelledStatus = $payCtrl->createPayment($makePayReq([
    'patient_id' => 2,
    'appointment_id' => 201,
    'amount' => 25,
    'payment_type' => 'bank_transfer',
    'status' => 'cancelled',
]), new Response());
$singleBody = json_decode((string) $resSingleCancelledStatus->getBody(), true);
$singleId = (int) ($singleBody['data']['id'] ?? 0);
$singleStatus = $sqlitePdo->query("SELECT status FROM cln_payments WHERE id = {$singleId}")->fetchColumn();
$assert(
    $resSingleCancelledStatus->getStatusCode() === 201 && $singleStatus === 'completed',
    'PaymentController single payment ignores client-supplied status and forces completed'
);

// ======================================================
// 14. c67_klinik_platform_specialties_no_auth: SpecialtyController auth gate
// ======================================================
$specRef = new ReflectionClass(\App\Web\Controllers\Platform\SpecialtyController::class);
$specMwAttrs = $specRef->getAttributes(\App\Core\Attributes\Middleware::class);
$hasSpecPlatformAdminMw = false;
foreach ($specMwAttrs as $attr) {
    $args = $attr->getArguments();
    if (($args[0] ?? null) === PlatformAdminMiddleware::class) {
        $hasSpecPlatformAdminMw = true;
    }
}
$assert($hasSpecPlatformAdminMw, 'SpecialtyController has class-level #[Middleware(PlatformAdminMiddleware::class)]');

$reqSpec = $requestFactory->createServerRequest('GET', 'https://pozitifklinik.tr/platform/specialties');
$resSpecAnon = $mwAnon->process($reqSpec, $okHandler);
$assert($resSpecAnon->getStatusCode() === 401, 'GET /platform/specialties unauthenticated request is blocked with 401');

$resSpecClinicAdmin = $mwClinicAdmin->process($reqSpec, $okHandler);
$assert($resSpecClinicAdmin->getStatusCode() === 403, 'GET /platform/specialties non-platform_admin session is blocked with 403');

$resSpecPlatformAdmin = $mwPlat->process($reqSpec, $okHandler);
$assert($resSpecPlatformAdmin->getStatusCode() === 200, 'GET /platform/specialties platform_admin session is allowed (200)');

// Cleanup temp test dir
$it = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($tmpRoot, FilesystemIterator::SKIP_DOTS),
    RecursiveIteratorIterator::CHILD_FIRST
);
foreach ($it as $file) {
    $file->isDir() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
}
@rmdir($tmpRoot);

echo $allPassed ? "\nALL SECURITY TESTS PASSED!\n" : "\nSOME SECURITY TESTS FAILED!\n";
exit($allPassed ? 0 : 1);
