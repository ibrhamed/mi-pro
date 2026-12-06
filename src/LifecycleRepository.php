<?php
declare(strict_types=1);

namespace MiPro;

use PDO;

/**
 * End-to-End Financial Lifecycle Repository:
 * Certificate (الشهادة) -> Extract (المستخلص) -> Collection (التحصيل)
 * Keeps every event date independent and never fabricates zeros for blank inputs.
 */
final class LifecycleRepository
{
    public const STATUSES = [
        'pending'             => 'بانتظار الشهادة',
        'certified'           => 'تم إصدار الشهادة',
        'invoiced'            => 'تم رفع المستخلص',
        'partially_collected' => 'تحصيل جزئي',
        'collected'           => 'محصّل بالكامل',
    ];

    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByOrder(int $workOrderId): ?array
    {
        $stmt = $this->pdo->prepare("
            SELECT l.*, u.name AS updater_name
            FROM wo_financial_lifecycle l
            LEFT JOIN users u ON u.id = l.updated_by
            WHERE l.work_order_id = :wo_id
            LIMIT 1
        ");
        $stmt->execute([':wo_id' => $workOrderId]);
        $row = $stmt->fetch();
        return is_array($row) ? $row : null;
    }

    /**
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    public function save(int $workOrderId, array $post, int $userId): array
    {
        $cleanDate = static function (string $key) use ($post): ?string {
            $v = trim((string)($post[$key] ?? ''));
            return ($v !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) ? $v : null;
        };

        $certNo   = trim((string)($post['certificate_no'] ?? '')) ?: null;
        $certDate = $cleanDate('certificate_date');
        $certAmt  = CalculationEngine::parseNullableNumber((string)($post['certificate_amount'] ?? ''));

        $extNo    = trim((string)($post['extract_no'] ?? '')) ?: null;
        $extDate  = $cleanDate('extract_date');
        $extAmt   = CalculationEngine::parseNullableNumber((string)($post['extract_amount'] ?? ''));

        $vatRate   = CalculationEngine::parseNullableNumber((string)($post['vat_rate'] ?? '')) ?? CalculationEngine::DEFAULT_VAT_RATE;
        $deduction = CalculationEngine::parseNullableNumber((string)($post['deduction_amount'] ?? '')) ?? 0.0;

        $baseForCalc = $extAmt ?? $certAmt;
        $calc = CalculationEngine::computeExtractTotals($baseForCalc, $vatRate, $deduction);

        $colAmt  = CalculationEngine::parseNullableNumber((string)($post['collected_amount'] ?? ''));
        $colDate = $cleanDate('collection_date');
        $notes   = trim((string)($post['notes'] ?? '')) ?: null;

        // Derive collection status strictly from real recorded facts
        $status = 'pending';
        if ($colAmt !== null && $colAmt > 0) {
            if ($calc['net_payable'] !== null && $colAmt + 0.01 >= $calc['net_payable']) {
                $status = 'collected';
            } else {
                $status = 'partially_collected';
            }
        } elseif ($extNo !== null || $extAmt !== null) {
            $status = 'invoiced';
        } elseif ($certNo !== null || $certAmt !== null) {
            $status = 'certified';
        }

        $stmt = $this->pdo->prepare("
            INSERT INTO wo_financial_lifecycle (
                work_order_id, certificate_no, certificate_date, certificate_amount,
                extract_no, extract_date, extract_amount,
                vat_rate, deduction_amount, vat_amount, net_payable,
                collected_amount, collection_date, collection_status, notes, updated_by
            ) VALUES (
                :wo_id, :cno, :cdate, :camt,
                :eno, :edate, :eamt,
                :vat_r, :ded, :vat_a, :net,
                :col_a, :col_d, :cst, :notes, :uid
            )
            ON DUPLICATE KEY UPDATE
                certificate_no = VALUES(certificate_no),
                certificate_date = VALUES(certificate_date),
                certificate_amount = VALUES(certificate_amount),
                extract_no = VALUES(extract_no),
                extract_date = VALUES(extract_date),
                extract_amount = VALUES(extract_amount),
                vat_rate = VALUES(vat_rate),
                deduction_amount = VALUES(deduction_amount),
                vat_amount = VALUES(vat_amount),
                net_payable = VALUES(net_payable),
                collected_amount = VALUES(collected_amount),
                collection_date = VALUES(collection_date),
                collection_status = VALUES(collection_status),
                notes = VALUES(notes),
                updated_by = VALUES(updated_by)
        ");
        $stmt->execute([
            ':wo_id' => $workOrderId,
            ':cno'   => $certNo !== null ? Helpers::strSub($certNo, 0, 80) : null,
            ':cdate' => $certDate,
            ':camt'  => $certAmt !== null ? round($certAmt, 2) : null,
            ':eno'   => $extNo !== null ? Helpers::strSub($extNo, 0, 80) : null,
            ':edate' => $extDate,
            ':eamt'  => $extAmt !== null ? round($extAmt, 2) : null,
            ':vat_r' => round(max(0.0, min(100.0, $vatRate)), 2),
            ':ded'   => round(max(0.0, $deduction), 2),
            ':vat_a' => $calc['vat_amount'],
            ':net'   => $calc['net_payable'],
            ':col_a' => $colAmt !== null ? round($colAmt, 2) : null,
            ':col_d' => $colDate,
            ':cst'   => $status,
            ':notes' => $notes !== null ? Helpers::strSub($notes, 0, 1000) : null,
            ':uid'   => $userId,
        ]);

        // Also sync VAT rate & deduction on work_orders so web/Excel/PDF stay in sync
        $this->pdo->prepare('UPDATE work_orders SET vat_rate = :vr, deduction_amount = :da WHERE id = :id')
            ->execute([
                ':vr' => round(max(0.0, min(100.0, $vatRate)), 2),
                ':da' => round(max(0.0, $deduction), 2),
                ':id' => $workOrderId,
            ]);

        return $this->findByOrder($workOrderId) ?? [];
    }

    public static function statusLabel(string $status): string
    {
        return self::STATUSES[$status] ?? 'غير محدد';
    }
}
