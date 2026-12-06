<?php
declare(strict_types=1);

namespace MiPro;

use PDO;
use Throwable;

/**
 * Central SAP Disbursements Repository (/sap — صرفيات SAP).
 * Imports bulk SAP Excel/CSV reports and automatically matches movements to work orders by wo_number.
 */
final class SapRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * @return array{total_movements:int,distinct_orders:int,min_date:?string,max_date:?string}
     */
    public function getStats(): array
    {
        $row = $this->pdo->query("
            SELECT
                COUNT(*) AS total_movements,
                COUNT(DISTINCT wo_number) AS distinct_orders,
                MIN(movement_date) AS min_date,
                MAX(movement_date) AS max_date
            FROM sap_movements
        ")->fetch();

        return [
            'total_movements' => (int)($row['total_movements'] ?? 0),
            'distinct_orders' => (int)($row['distinct_orders'] ?? 0),
            'min_date'        => $row['min_date'] ? (string)$row['min_date'] : null,
            'max_date'        => $row['max_date'] ? (string)$row['max_date'] : null,
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listRecent(string $search = '', int $limit = 100): array
    {
        $search = trim($search);
        $limit = max(10, min(300, $limit));

        if ($search !== '') {
            $like = '%' . $search . '%';
            $stmt = $this->pdo->prepare("
                SELECT * FROM sap_movements
                WHERE wo_number LIKE :q1 OR material_code LIKE :q2 OR description LIKE :q3
                ORDER BY id DESC
                LIMIT {$limit}
            ");
            $stmt->execute([':q1' => $like, ':q2' => $like, ':q3' => $like]);
            return $stmt->fetchAll();
        }

        $stmt = $this->pdo->query("SELECT * FROM sap_movements ORDER BY id DESC LIMIT {$limit}");
        return $stmt->fetchAll();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listByWoNumber(string $woNumber): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM sap_movements WHERE wo_number = :wo ORDER BY id ASC');
        $stmt->execute([':wo' => trim($woNumber)]);
        return $stmt->fetchAll();
    }

    /**
     * Imports a bulk SAP Excel/CSV report (containing WO number + material movements).
     *
     * @param array<int, array<int, string>> $rows
     * @return array{imported:int,skipped:int}
     */
    public function importBulkRows(array $rows): array
    {
        if ($rows === []) {
            return ['imported' => 0, 'skipped' => 0];
        }

        $headerIdx = -1;
        $map = [
            'wo'        => 0,
            'code'      => 1,
            'desc'      => 2,
            'unit'      => 3,
            'disbursed' => 4,
            'returned'  => 5,
            'cost'      => 6,
            'date'      => 7,
        ];

        foreach ($rows as $rIdx => $row) {
            $joined = mb_strtolower(implode(' | ', $row), 'UTF-8');
            if (
                str_contains($joined, 'أمر')
                || str_contains($joined, 'order')
                || str_contains($joined, 'material')
                || str_contains($joined, 'مادة')
            ) {
                $headerIdx = $rIdx;
                $detected = [];
                foreach ($row as $cIdx => $cell) {
                    $c = mb_strtolower(trim($cell), 'UTF-8');
                    if (str_contains($c, 'أمر') || str_contains($c, 'order') || str_contains($c, 'wo')) {
                        $detected['wo'] = $cIdx;
                    } elseif (str_contains($c, 'رقم المادة') || str_contains($c, 'material') || str_contains($c, 'code')) {
                        $detected['code'] = $cIdx;
                    } elseif (str_contains($c, 'وصف') || str_contains($c, 'desc')) {
                        $detected['desc'] = $cIdx;
                    } elseif (str_contains($c, 'وحد') || str_contains($c, 'unit') || $c === 'uom') {
                        $detected['unit'] = $cIdx;
                    } elseif (str_contains($c, 'مصروف') || str_contains($c, 'issued') || str_contains($c, 'كمية') || str_contains($c, 'qty')) {
                        if (!isset($detected['disbursed'])) {
                            $detected['disbursed'] = $cIdx;
                        }
                    } elseif (str_contains($c, 'مرتجع') || str_contains($c, 'return')) {
                        $detected['returned'] = $cIdx;
                    } elseif (str_contains($c, 'تكلفة') || str_contains($c, 'سعر') || str_contains($c, 'cost')) {
                        $detected['cost'] = $cIdx;
                    } elseif (str_contains($c, 'تاريخ') || str_contains($c, 'date')) {
                        $detected['date'] = $cIdx;
                    }
                }
                if ($detected !== []) {
                    $map = array_merge($map, $detected);
                }
                break;
            }
        }

        $startRow = $headerIdx >= 0 ? $headerIdx + 1 : 0;
        $imported = 0;
        $skipped = 0;

        $this->pdo->beginTransaction();
        try {
            $ins = $this->pdo->prepare("
                INSERT INTO sap_movements (
                    wo_number, material_code, description, unit,
                    disbursed_qty, returned_qty, net_qty, unit_cost, movement_date
                ) VALUES (
                    :wo, :code, :desc, :unit, :disb, :ret, :net, :cost, :mdate
                )
            ");

            for ($i = $startRow; $i < count($rows); $i++) {
                $row = $rows[$i];
                $wo = preg_replace('/[^0-9]/', '', trim((string)($row[$map['wo']] ?? ''))) ?? '';
                $code = trim((string)($row[$map['code']] ?? ''));
                $desc = trim((string)($row[$map['desc']] ?? ''));

                if ($wo === '' || ($code === '' && $desc === '')) {
                    $skipped++;
                    continue;
                }

                $unit = trim((string)($row[$map['unit']] ?? '')) ?: 'EA';
                $disb = CatalogRepository::parseNumber((string)($row[$map['disbursed']] ?? '0'));
                $ret  = CatalogRepository::parseNumber((string)($row[$map['returned']] ?? '0'));
                $cost = CatalogRepository::parseNumber((string)($row[$map['cost']] ?? '0'));
                $rawDate = trim((string)($row[$map['date']] ?? ''));
                $mDate = null;
                if ($rawDate !== '' && strtotime($rawDate) !== false) {
                    $mDate = date('Y-m-d', strtotime($rawDate));
                }

                $ins->execute([
                    ':wo'    => Helpers::strSub($wo, 0, 32),
                    ':code'  => Helpers::strSub($code ?: 'SAP-' . ($i + 1), 0, 60),
                    ':desc'  => Helpers::strSub($desc ?: $code, 0, 500),
                    ':unit'  => Helpers::strSub($unit, 0, 40),
                    ':disb'  => round($disb, 3),
                    ':ret'   => round($ret, 3),
                    ':net'   => round($disb - $ret, 3),
                    ':cost'  => round($cost, 2),
                    ':mdate' => $mDate,
                ]);
                $imported++;
            }

            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        return ['imported' => $imported, 'skipped' => $skipped];
    }
}
