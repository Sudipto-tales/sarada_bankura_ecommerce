<?php

namespace App\Services\Catalog;

/**
 * What is in one box of tiles (docs/tile-boxes.md): pieces per box × sq ft per piece.
 * Every writer of product_pricing / product_variants box fields goes through normalise(),
 * so pack_qty (the number the rest of the code reads) always matches the two inputs.
 */
final class BoxContents
{
    /** sq mm in one sq ft (304.8²). */
    public const SQMM_PER_SQFT = 92903.04;

    public const MAX_PIECES = 999;

    /**
     * Sq ft of one piece from a size text such as "600 × 600 mm", "600x1200", "300 X 450 mm".
     * Returns null when the text has no two sizes in mm.
     */
    public static function pieceAreaFromSize(?string $size): ?float
    {
        $size = trim((string) $size);
        if ($size === '' || !preg_match('/(\d+(?:\.\d+)?)\s*(?:mm)?\s*[x×*]\s*(\d+(?:\.\d+)?)\s*(mm|cm)?/iu', $size, $m)) {
            return null;
        }
        $w = (float) $m[1];
        $h = (float) $m[2];
        if (strtolower($m[3] ?? '') === 'cm') {
            $w *= 10;
            $h *= 10;
        }
        if ($w <= 0 || $h <= 0) {
            return null;
        }

        return round($w * $h / self::SQMM_PER_SQFT, 4);
    }

    public static function packQty(int $pieces, float $area): float
    {
        return round($pieces * $area, 3);
    }

    /**
     * Check and fill box fields. Input keys: pieces_per_box, piece_area, pack_qty, pack_unit
     * (each null or a number/string). When both piece fields are set, pack_qty and pack_unit
     * are recomputed. Returns [clean fields, error or null].
     *
     * @param array<string, mixed> $in
     * @return array{0: array{pieces_per_box: ?int, piece_area: ?float, pack_qty: ?float, pack_unit: ?string}, 1: ?string}
     */
    public static function normalise(array $in): array
    {
        $num = static fn ($v): ?float => ($v === null || $v === '' || !is_numeric($v)) ? null : (float) $v;
        $pieces = $num($in['pieces_per_box'] ?? null);
        $area = $num($in['piece_area'] ?? null);
        $packQty = $num($in['pack_qty'] ?? null);
        $packUnit = trim((string) ($in['pack_unit'] ?? '')) ?: null;
        $error = null;

        if ($pieces !== null && ($pieces < 1 || $pieces > self::MAX_PIECES || floor($pieces) !== $pieces)) {
            $error = 'Pieces per box must be a whole number from 1 to ' . self::MAX_PIECES . '.';
            $pieces = null;
        }
        if ($area !== null && $area <= 0) {
            $error = 'Sq ft per piece must be more than 0.';
            $area = null;
        }
        $pieces = $pieces !== null ? (int) $pieces : null;
        $area = $area !== null ? round($area, 4) : null;

        if ($pieces !== null && $area !== null) {
            $packQty = self::packQty($pieces, $area);
            $packUnit = 'sq ft';
        }
        if ($packQty === null) {
            $packUnit = null;
        }

        return [['pieces_per_box' => $pieces, 'piece_area' => $area, 'pack_qty' => $packQty, 'pack_unit' => $packUnit], $error];
    }

    /**
     * The piece count that applies to a variant: its own when set, else the product's, but only
     * when the variant doesn't have its own sq ft per box (that would be a different box).
     *
     * @param array<string,mixed>|null $variant
     * @param array<string,mixed>|null $product
     * @return array{pieces_per_box: ?int, piece_area: ?float}
     */
    public static function pick(?array $variant, ?array $product): array
    {
        $int = static fn($x): ?int => $x !== null && $x !== '' && (int) $x > 0 ? (int) $x : null;
        $flt = static fn($x): ?float => $x !== null && $x !== '' && (float) $x > 0 ? (float) $x : null;
        if ($variant !== null && $int($variant['pieces_per_box'] ?? null) !== null) {
            return ['pieces_per_box' => $int($variant['pieces_per_box']), 'piece_area' => $flt($variant['piece_area'] ?? null)];
        }
        if ($variant !== null && $flt($variant['pack_qty'] ?? null) !== null) {
            return ['pieces_per_box' => null, 'piece_area' => null];
        }

        return ['pieces_per_box' => $int($product['pieces_per_box'] ?? null), 'piece_area' => $flt($product['piece_area'] ?? null)];
    }

    /**
     * Order line note for a quantity of boxes: "16 pcs, 62.00 sq ft", "43.04 sq ft" without a
     * piece count, or null when the product isn't sold in sq ft packs.
     */
    public static function note(int $productId, int $variantId, float $qty): ?string
    {
        $p = \Vayu\Database\DB::selectOne('SELECT unit, pack_qty, pack_unit, pieces_per_box, piece_area FROM product_pricing WHERE product_id = ? ORDER BY id LIMIT 1', [$productId]);
        $v = $variantId > 0 ? \Vayu\Database\DB::selectOne('SELECT unit, pack_qty, pack_unit, pieces_per_box, piece_area FROM product_variants WHERE id = ?', [$variantId]) : null;
        $pack = (float) (($v['pack_qty'] ?? null) ?: ($p['pack_qty'] ?? 0));
        $packUnit = (string) (($v['pack_unit'] ?? null) ?: ($p['pack_unit'] ?? ''));
        $unit = strtolower(trim((string) (($v['unit'] ?? null) ?: ($p['unit'] ?? ''))));
        if ($pack <= 0 || strtolower(trim($packUnit)) !== 'sq ft' || $unit === '' || $unit === 'sq ft' || $qty <= 0) {
            return null;
        }
        $pieces = self::pick($v, $p)['pieces_per_box'];
        $area = number_format($qty * $pack, 2, '.', ',') . ' sq ft';

        return $pieces ? rtrim(rtrim(number_format($qty * $pieces, 3, '.', ''), '0'), '.') . ' pcs, ' . $area : $area;
    }

    /** "4 pcs × 3.875 sq ft = 15.50 sq ft", or null when the piece count is unknown. */
    public static function label(?int $pieces, ?float $area, ?float $packQty): ?string
    {
        if (!$pieces || !$area) {
            return null;
        }
        $a = rtrim(rtrim(number_format($area, 4, '.', ''), '0'), '.');

        return $pieces . ' pcs × ' . $a . ' sq ft = ' . number_format($packQty ?? self::packQty($pieces, $area), 2) . ' sq ft';
    }
}
