<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use App\Core\Database;
use App\Core\Security\CryptoService;
use App\Core\Service\LogReaderService;
use App\Core\Service\SessionService;
use App\Core\Service\StorageService;
use App\Core\Sms\Drivers\GenericHttpDriver;
use App\Domain\Activity\ActivityLogger;
use App\Domain\Document\DocumentRepository;
use App\Domain\File\FileController;
use App\Domain\File\FileService;
use App\Domain\Finance\PaymentRepository;
use App\Domain\Patient\PatientRepository;
use App\Domain\Sms\SmsRepository;
use App\Domain\Sms\SmsService;
use App\Middleware\PlatformAdminMiddleware;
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
