<?php

declare(strict_types=1);

namespace App\Domain\Lab;

use App\Core\Database;
use App\Core\Security\CryptoService;
use PDO;

class LabRepository
{
    private Database $db;
    private CryptoService $crypto;

    public function __construct(Database $db, CryptoService $crypto)
    {
        $this->db = $db;
        $this->crypto = $crypto;
    }

    /**
     * Hastanın tüm laboratuvar sonuçlarını getirir (Detayları ile birlikte)
     */
    public function findAllByPatient(int $clinicId, int $patientId): array
    {
        // Önce başlıkları al
        $sql = "SELECT r.*, u.name as doctor_name, a.appointment_date
                FROM cln_lab_results r
                LEFT JOIN sys_users u ON r.doctor_id = u.id AND u.clinic_id = r.clinic_id
                LEFT JOIN cln_appointments a ON r.appointment_id = a.id AND a.clinic_id = r.clinic_id
                WHERE r.clinic_id = ? AND r.patient_id = ?
                ORDER BY r.result_date DESC";

        $results = $this->db->fetchAll($sql, [$clinicId, $patientId]);

        if (empty($results)) {
            return [];
        }

        // Her sonuç için kalemleri (items) getir
        foreach ($results as &$result) {
            $result['items'] = $this->getItemsByResultId((int) $result['id']);
        }

        return $results;
    }

    /**
     * Belirli bir sonuç kaydına ait test kalemlerini getirir
     */
    public function getItemsByResultId(int $resultId): array
    {
        $sql = "SELECT * FROM cln_lab_result_items WHERE result_id = ? ORDER BY id ASC";
        $items = $this->db->fetchAll($sql, [$resultId]);
        return array_map([$this, 'decryptLabItem'], $items);
    }

    /**
     * ID'ye göre tekil sonuç detayı
     */
    public function findById(int $clinicId, int $resultId): ?array
    {
        $sql = "SELECT r.*, u.name as doctor_name
                FROM cln_lab_results r
                LEFT JOIN sys_users u ON r.doctor_id = u.id AND u.clinic_id = r.clinic_id
                WHERE r.clinic_id = ? AND r.id = ?";

        $result = $this->db->fetch($sql, [$clinicId, $resultId]);

        if ($result) {
            $result['items'] = $this->getItemsByResultId($resultId);
        }

        return $result;
    }
    public function assertForeignKeysBelongToClinic(
        int $clinicId,
        int $patientId,
        int $doctorId,
        ?int $appointmentId = null,
        ?int $panelId = null
    ): void {
        $patient = $this->db->fetch(
            "SELECT id FROM ptn_cards WHERE clinic_id = ? AND id = ?",
            [$clinicId, $patientId]
        );
        if (!$patient) {
            throw new \InvalidArgumentException('Hasta bu kliniğe ait değil veya bulunamadı.');
        }

        $doctor = $this->db->fetch(
            "SELECT id FROM sys_users WHERE clinic_id = ? AND id = ?",
            [$clinicId, $doctorId]
        );
        if (!$doctor) {
            throw new \InvalidArgumentException('Doktor bu kliniğe ait değil veya bulunamadı.');
        }

        if ($appointmentId !== null && $appointmentId > 0) {
            $appointment = $this->db->fetch(
                "SELECT id, patient_id FROM cln_appointments WHERE clinic_id = ? AND id = ?",
                [$clinicId, $appointmentId]
            );
            if (!$appointment || (int) $appointment['patient_id'] !== $patientId) {
                throw new \InvalidArgumentException('Randevu bu kliniğe veya hastaya ait değil.');
            }
        }

        if ($panelId !== null && $panelId > 0) {
            $panel = $this->db->fetch(
                "SELECT id FROM cln_lab_test_panels WHERE clinic_id = ? AND id = ?",
                [$clinicId, $panelId]
            );
            if (!$panel) {
                throw new \InvalidArgumentException('Test paneli bu kliniğe ait değil veya bulunamadı.');
            }
        }
    }

    /**
     * Yeni laboratuvar sonucu başlığı oluşturur
     */
    public function createResult(array $data): int
    {
        $clinicId = (int) ($data['clinic_id'] ?? 0);
        $patientId = (int) ($data['patient_id'] ?? 0);
        $doctorId = (int) ($data['doctor_id'] ?? 0);
        $appointmentId = !empty($data['appointment_id']) ? (int) $data['appointment_id'] : null;
        $panelId = !empty($data['panel_id']) ? (int) $data['panel_id'] : null;

        $this->assertForeignKeysBelongToClinic($clinicId, $patientId, $doctorId, $appointmentId, $panelId);

        $sql = "INSERT INTO cln_lab_results (clinic_id, patient_id, appointment_id, doctor_id, request_date, result_date, created_at)
                VALUES (:clinic_id, :patient_id, :appointment_id, :doctor_id, :request_date, :result_date, NOW())";

        $this->db->query($sql, [
            'clinic_id' => $clinicId,
            'patient_id' => $patientId,
            'appointment_id' => $appointmentId,
            'doctor_id' => $doctorId,
            'request_date' => $data['request_date'] ?? $data['result_date'],
            'result_date' => $data['result_date']
        ]);

        return (int) $this->db->getConnection()->lastInsertId();
    }

    /**
     * Sonuç kalemini (Test Satırı) ekler
     */
    public function createResultItem(int $resultId, array $item): bool
    {
        $sql = "INSERT INTO cln_lab_result_items (result_id, test_name, result_value, unit, reference_range, is_abnormal)
                VALUES (:result_id, :test_name, :result_value, :unit, :reference_range, :is_abnormal)";

        $stmt = $this->db->query($sql, [
            'result_id' => $resultId,
            'test_name' => $this->crypto->encryptSafe($item['test_name']),
            'result_value' => $this->crypto->encryptSafe($item['result_value']),
            'unit' => $this->crypto->encryptSafe($item['unit'] ?? null),
            'reference_range' => $this->crypto->encryptSafe($item['reference_range'] ?? null),
            'is_abnormal' => !empty($item['is_abnormal']) ? 1 : 0
        ]);

        return $stmt->rowCount() > 0;
    }

    /**
     * İşlem (Transaction) bazlı tam sonuç kaydı
     */
    public function saveFullResult(array $resultData, array $items): int
    {
        $clinicId = (int) ($resultData['clinic_id'] ?? 0);
        $patientId = (int) ($resultData['patient_id'] ?? 0);
        $doctorId = (int) ($resultData['doctor_id'] ?? 0);
        $appointmentId = !empty($resultData['appointment_id']) ? (int) $resultData['appointment_id'] : null;
        $panelId = !empty($resultData['panel_id']) ? (int) $resultData['panel_id'] : null;

        // Transaction başlatmadan önce cross-tenant FK sahipliğini doğrula
        $this->assertForeignKeysBelongToClinic($clinicId, $patientId, $doctorId, $appointmentId, $panelId);

        try {
            $this->db->beginTransaction();

            // 1. Ana kaydı oluştur
            $resultId = $this->createResult($resultData);

            // 2. Kalemleri ekle
            foreach ($items as $item) {
                if (empty($item['test_name']) || empty($item['result_value'])) {
                    continue;
                }
                $this->createResultItem($resultId, $item);
            }

            $this->db->commit();
            return $resultId;

        } catch (\Exception $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /**
     * Sonucu ve bağlı kalemlerini siler
     */
    public function deleteResult(int $clinicId, int $resultId): bool
    {
        // Önce sonuç var mı ve bu kliniğe mi ait kontrol et
        $check = $this->findById($clinicId, $resultId);
        if (!$check) {
            return false;
        }

        // Bağlı kalemleri sil (klinik izolasyonu ile)
        $this->db->query(
            "DELETE FROM cln_lab_result_items WHERE result_id = ? AND EXISTS (SELECT 1 FROM cln_lab_results r WHERE r.id = cln_lab_result_items.result_id AND r.clinic_id = ?)",
            [$resultId, $clinicId]
        );

        // Ana kaydı sil (klinik izolasyonu ile)
        $stmt = $this->db->query("DELETE FROM cln_lab_results WHERE id = ? AND clinic_id = ?", [$resultId, $clinicId]);

        return $stmt->rowCount() > 0;
    }

    /**
     * Aktif test panellerini (şablonları) listeler
     */
    public function getPanels(int $clinicId): array
    {
        $sql = "SELECT * FROM cln_lab_test_panels 
                WHERE clinic_id = ? AND is_active = 1 
                ORDER BY sort_order ASC, name ASC";
        return $this->db->fetchAll($sql, [$clinicId]);
    }

    /**
     * Belirli bir panele bağlı test tanımlarını getirir (klinik bazlı izole)
     */
    public function getPanelItems(int $panelId, int $clinicId): array
    {
        $sql = "SELECT d.*, pi.sort_order 
                FROM cln_lab_panel_items pi
                JOIN cln_lab_test_panels tp ON pi.panel_id = tp.id
                JOIN sys_lab_test_definitions d ON pi.test_definition_id = d.id
                WHERE pi.panel_id = ? AND tp.clinic_id = ? AND d.is_active = 1
                ORDER BY pi.sort_order ASC, d.test_name ASC";
        $items = $this->db->fetchAll($sql, [$panelId, $clinicId]);

        if (empty($items)) {
            return [];
        }

        // Her test için referans aralıklarını (normals) ekle
        foreach ($items as &$item) {
            $sqlNormals = "SELECT * FROM sys_lab_test_normals WHERE test_definition_id = ?";
            $item['normals'] = $this->db->fetchAll($sqlNormals, [(int) $item['id']]);
        }

        return $items;
    }

    /**
     * Test kütüphanesinde arama yapar
     */
    public function searchDefinitions(string $query): array
    {
        $sql = "SELECT id, test_name, test_code, default_unit, category
                FROM sys_lab_test_definitions
                WHERE is_active = 1 AND (test_name LIKE ? OR test_code LIKE ?)
                LIMIT 20";
        $searchTerm = "%$query%";
        return $this->db->fetchAll($sql, [$searchTerm, $searchTerm]);
    }

    /**
     * Bir testin detaylarını ve normal değerlerini (referans aralıklarını) getirir
     */
    public function getDefinitionDetails(int $id): ?array
    {
        $sql = "SELECT * FROM sys_lab_test_definitions WHERE id = ? AND is_active = 1";
        $def = $this->db->fetch($sql, [$id]);

        if ($def) {
            $sqlNormals = "SELECT * FROM sys_lab_test_normals WHERE test_definition_id = ?";
            $def['normals'] = $this->db->fetchAll($sqlNormals, [$id]);
        }

        return $def;
    }

    /**
     * Laboratuvar kalemi verilerini şifre çözer
     */
    private function decryptLabItem(array $item): array
    {
        $fields = ['test_name', 'result_value', 'unit', 'reference_range'];
        foreach ($fields as $field) {
            if (!empty($item[$field])) {
                $decrypted = $this->crypto->decrypt($item[$field]);
                $item[$field] = $decrypted ?? $item[$field];
            }
        }
        return $item;
    }
}
