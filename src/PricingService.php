<?php
declare(strict_types=1);

namespace MiPro;

/**
 * Unified Pricing & 2021↔2026 Crosswalk Service (Stage 2).
 * Single source of truth for resolving contract items, target year codes,
 * contractor & consultant unit prices, and official SEC lab prices.
 * Strictly preserves NULL for missing prices (NULL ≠ 0).
 */
final class PricingService
{
    /** Ordered SEC Lab Certificate codes matching the official table sequence. */
    public const LAB_CERTIFICATE_CODES = [
        '307010005', '307010001', '307010002', '307010003', '307010004',
        '307020001', '307020002', '307020003', '307020004',
        '307040001', '307040002', '307040003',
        '307050001', '307050002', '307050003',
        '307030001', '307030002',
    ];

    public function __construct(private readonly CatalogRepository $catalogRepo)
    {
    }

    /**
     * Detects authoritative contract price year (2021 vs 2026) for a work order.
     *
     * @param array<string, mixed> $order
     */
    public static function detectPriceYear(array $order): int
    {
        return CatalogRepository::detectPriceYear($order);
    }

    /**
     * Resolves a contract item (from either 2026 item_code OR 2021 code_2021)
     * into exact target code, description, unit, and NULL-safe contractor/consultant prices.
     *
     * @param array<string, mixed> $order
     * @return array{
     *   found:bool,
     *   catalog_id:?int,
     *   target_code:string,
     *   description:?string,
     *   unit:?string,
     *   contractor_price:?float,
     *   consultant_price:?float,
     *   price_year:int,
     *   catalog_row:?array<string,mixed>
     * }
     */
    public function resolveItemForOrder(string $code, array $order, ?string $fallbackDescription = null, ?string $fallbackUnit = null): array
    {
        $cleanCode = trim($code);
        $year = self::detectPriceYear($order);
        $ci = $cleanCode !== '' ? $this->catalogRepo->findByCodeForYear($cleanCode, $year) : null;

        if ($ci === null) {
            return [
                'found'            => false,
                'catalog_id'       => null,
                'target_code'      => $cleanCode,
                'description'      => $fallbackDescription,
                'unit'             => $fallbackUnit,
                'contractor_price' => null,
                'consultant_price' => null,
                'price_year'       => $year,
                'catalog_row'      => null,
            ];
        }

        $targetCode = $this->resolveTargetCodeFromRow($ci, $year, $cleanCode);
        $cPrice = CatalogRepository::resolvePriceForOrder($ci, $order);
        $sPrice = CatalogRepository::resolveConsultantPriceForOrder($ci, $order);

        return [
            'found'            => true,
            'catalog_id'       => (int)$ci['id'],
            'target_code'      => $targetCode,
            'description'      => (string)$ci['description'],
            'unit'             => (string)$ci['unit'],
            'contractor_price' => $cPrice,
            'consultant_price' => $sPrice,
            'price_year'       => $year,
            'catalog_row'      => $ci,
        ];
    }

    /**
     * Resolves a catalog item by primary ID for a given work order.
     *
     * @param array<string, mixed> $order
     * @return array{
     *   found:bool,
     *   catalog_id:?int,
     *   target_code:string,
     *   description:?string,
     *   unit:?string,
     *   contractor_price:?float,
     *   consultant_price:?float,
     *   price_year:int,
     *   catalog_row:?array<string,mixed>
     * }
     */
    public function resolveCatalogIdForOrder(int $catalogId, array $order): array
    {
        $year = self::detectPriceYear($order);
        $ci = $this->catalogRepo->findById($catalogId);
        if ($ci === null) {
            return [
                'found'            => false,
                'catalog_id'       => null,
                'target_code'      => '',
                'description'      => null,
                'unit'             => null,
                'contractor_price' => null,
                'consultant_price' => null,
                'price_year'       => $year,
                'catalog_row'      => null,
            ];
        }

        return [
            'found'            => true,
            'catalog_id'       => (int)$ci['id'],
            'target_code'      => $this->resolveTargetCodeFromRow($ci, $year, (string)$ci['item_code']),
            'description'      => (string)$ci['description'],
            'unit'             => (string)$ci['unit'],
            'contractor_price' => CatalogRepository::resolvePriceForOrder($ci, $order),
            'consultant_price' => CatalogRepository::resolveConsultantPriceForOrder($ci, $order),
            'price_year'       => $year,
            'catalog_row'      => $ci,
        ];
    }

    /**
     * Resolves the official contract-year code for MV cable VLF/PD testing (K-07 / D-07):
     * - 13.8kV: 310000020 (2026) / 311000016 (2021)
     * - 33kV:   310000023 (2026) / 311000018 (2021)
     *
     * @param array<string, mixed> $order
     */
    public static function resolveMvTestCodeForOrder(array $order, bool $is33kv = false): string
    {
        $year = self::detectPriceYear($order);
        if ($is33kv) {
            return $year === 2021 ? '311000018' : '310000023';
        }
        return $year === 2021 ? '311000016' : '310000020';
    }

    /**
     * Loads official SEC lab certificate unit prices dynamically from contract_items
     * (falling back to contract 2026/2021 price column — never arbitrary hardcoded numbers
     * if catalog values exist).
     *
     * @param array<string, mixed> $order
     * @return array<string, float>
     */
    public function labUnitPricesForOrder(array $order = ['price_year' => 2026]): array
    {
        $fallback = [
            '307010005' => 102.0, '307010001' => 168.0, '307010002' => 207.0,
            '307010003' => 401.0, '307010004' => 165.0,
            '307020001' => 54.0,  '307020002' => 52.0,  '307020003' => 58.0, '307020004' => 69.0,
            '307040001' => 119.0, '307040002' => 227.0, '307040003' => 314.0,
            '307050001' => 327.0, '307050002' => 235.0, '307050003' => 329.0,
            '307030001' => 95.0,  '307030002' => 177.0,
        ];

        $out = [];
        foreach (self::LAB_CERTIFICATE_CODES as $code) {
            $resolved = $this->resolveItemForOrder($code, $order);
            if ($resolved['contractor_price'] !== null && $resolved['contractor_price'] > 0) {
                $out[$code] = (float)$resolved['contractor_price'];
            } elseif (isset($fallback[$code])) {
                $out[$code] = $fallback[$code];
            }
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $ci
     */
    private function resolveTargetCodeFromRow(array $ci, int $year, string $fallbackCode): string
    {
        if ($year === 2021) {
            $c21 = trim((string)($ci['code_2021'] ?? ''));
            if ($c21 !== '') {
                return $c21;
            }
        }
        $c26 = trim((string)($ci['item_code'] ?? ''));
        return $c26 !== '' ? $c26 : $fallbackCode;
    }
}
