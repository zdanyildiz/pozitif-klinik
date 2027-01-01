<?php

declare(strict_types=1);

namespace App\Domain\Finance;

use App\Core\Attributes\Route;
use App\Core\Attributes\Group;
use App\Core\Attributes\Middleware;
use App\Core\BaseController;
use App\Middleware\RoleMiddleware;
use App\Middleware\TenantMiddleware;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Respect\Validation\Validator as v;
use Psr\Container\ContainerInterface;

/**
 * PaymentController - Ödeme ve Tahsilat İşlemleri
 * 
 * Rotalar:
 * - POST    /api/payments             - Yeni tahsilat
 * - GET     /api/payments/report      - Günlük rapor
 * - DELETE  /api/payments/{id}        - Ödeme iptali
 */
#[Group('/api/payments')]
#[Middleware(TenantMiddleware::class)]
class PaymentController extends BaseController
{
    private PaymentRepository $paymentRepository;

    public function __construct(ContainerInterface $container, PaymentRepository $paymentRepository)
    {
        parent::__construct($container);
        $this->paymentRepository = $paymentRepository;
    }

    /**
     * Yeni ödeme/tahsilat oluşturur (Tekli veya Parçalı)
     */
    #[Route('POST', '')]
    public function createPayment(Request $request, Response $response): Response
    {
        $clinicId = (int) $this->getClinicId($request);
        $data = $request->getParsedBody();
        $userId = (int) $this->getUserId($request);

        if (!is_array($data)) {
            return $this->error($response, 'Geçersiz istek verisi.', 400);
        }

        $validator = v::key('patient_id', v::intVal()->positive())
            ->key('appointment_id', v::optional(v::intVal()->positive()), false)
            ->key('amount', v::numericVal()->positive())
            ->key('payment_type', v::in(['cash', 'credit_card', 'bank_transfer', 'other']))
            ->key('payment_date', v::optional(v::dateTime()), false)
            ->key('notes', v::optional(v::stringType()), false);

        // Eğer data['payments'] varsa parçalı ödemedir
        if (array_key_exists('payments', $data)) {
            if (!is_array($data['payments']) || empty($data['payments'])) {
                return $this->validationErrorResponse($response, [
                    'payments' => 'En az bir ödeme kalemi gereklidir.'
                ]);
            }

            $normalizedPayments = [];
            foreach ($data['payments'] as $index => $payment) {
                if (!is_array($payment)) {
                    return $this->validationErrorResponse($response, [
                        "payments.{$index}" => 'Geçersiz ödeme kaydı.'
                    ]);
                }
                if (empty($payment['payment_date'])) {
                    $payment['payment_date'] = date('Y-m-d H:i:s');
                }
                try {
                    $validator->assert($payment);
                } catch (\Respect\Validation\Exceptions\NestedValidationException $e) {
                    return $this->validationErrorResponse($response, $e->getMessages());
                }
                $payment['status'] = 'completed';
                $normalizedPayments[] = $payment;
            }

            try {
                $paymentIds = $this->paymentRepository->createMultiple($clinicId, $normalizedPayments, $userId);
            } catch (\InvalidArgumentException $e) {
                return $this->error($response, $e->getMessage(), 400);
            }

            $this->getLogger($clinicId)->info('Multiple payments received', [
                'count' => count($paymentIds),
                'user_id' => $userId
            ]);

            return $this->createdResponse($response, [
                'ids' => $paymentIds
            ], 'Tahsilatlar başarıyla kaydedildi');
        }

        // Tekli ödeme validasyonu
        try {
            $validator->assert($data);

            $data['created_by'] = $userId;
            $data['status'] = 'completed';
            if (empty($data['payment_date'])) {
                $data['payment_date'] = date('Y-m-d H:i:s');
            }

            $paymentId = $this->paymentRepository->create($clinicId, $data);

            $this->getLogger($clinicId)->info('Payment received', [
                'payment_id' => $paymentId,
                'amount' => $data['amount'],
                'user_id' => $userId
            ]);

            return $this->createdResponse($response, [
                'id' => $paymentId
            ], 'Tahsilat başarıyla kaydedildi');

        } catch (\Respect\Validation\Exceptions\NestedValidationException $e) {
            return $this->validationErrorResponse($response, $e->getMessages());
        } catch (\InvalidArgumentException $e) {
            return $this->error($response, $e->getMessage(), 400);
        }
    }

    /**
     * Günlük rapor verisi döner
     */
    #[Route('GET', '/report')]
    public function getReport(Request $request, Response $response): Response
    {
        $clinicId = (int) $this->getClinicId($request);
        $date = $request->getQueryParams()['date'] ?? date('Y-m-d');

        $summary = $this->paymentRepository->getDailySummary($clinicId, $date);
        $total = $this->paymentRepository->getDailyTotal($clinicId, $date);

        return $this->success($response, [
            'date' => $date,
            'summary' => $summary,
            'total_turnover' => $total
        ]);
    }

    /**
     * Ödeme iptal eder
     */
    #[Route('DELETE', '/{id:[0-9]+}')]
    #[Middleware(RoleMiddleware::class)]
    public function cancelPayment(Request $request, Response $response, array $args): Response
    {
        $clinicId = (int) $this->getClinicId($request);
        $paymentId = (int) $args['id'];

        $this->paymentRepository->cancel($clinicId, $paymentId);

        $this->getLogger($clinicId)->warning('Payment cancelled', [
            'payment_id' => $paymentId,
            'user_id' => $this->getUserId($request)
        ]);

        return $this->success($response, null, 'Ödeme iptal edildi');
    }

    /**
     * Randevu / İşlem Detayı (Modal için)
     */
    #[Route('GET', '/transaction-detail/{appointmentId:[0-9]+}')]
    public function getTransactionDetails(Request $request, Response $response, array $args): Response
    {
        $clinicId = (int) $this->getClinicId($request);
        $appointmentId = (int) $args['appointmentId'];
        $date = $request->getQueryParams()['date'] ?? null;

        $details = $this->paymentRepository->getTransactionDetailWithServices($clinicId, $appointmentId, $date);

        return $this->success($response, $details);
    }
}
