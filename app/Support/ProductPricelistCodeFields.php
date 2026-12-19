<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ProductPricelistCodeFields
{
    public const ALL = ['pricelist_code', 'pricelist_code2'];

    /**
     * Resolve the pricelist columns the user wants to search.
     */
    public static function selected(Request $request): array
    {
        $raw = $request->input('pricelist_code_fields');

        if ($raw === null) {
            $raw = $request->query('pricelist_code_fields');
        }

        if (is_string($raw)) {
            $raw = [$raw];
        }

        if (!is_array($raw)) {
            return self::ALL;
        }

        $fields = array_values(array_intersect(self::ALL, $raw));

        return $fields ?: self::ALL;
    }

    /**
     * Extract explicit multi-selected pricelist codes for Catalog / Price List reports.
     *
     * @param  Request|array<string, mixed>  $source
     * @return array<int, string>
     */
    public static function reportSelectedCodes(Request|array $source): array
    {
        $multiRaw = $source instanceof Request
            ? ($source->input('pricelist_codes') ?? $source->query('pricelist_codes'))
            : ($source['pricelist_codes'] ?? null);

        $singleRaw = $source instanceof Request
            ? ($source->input('pricelist_code') ?? $source->query('pricelist_code'))
            : ($source['pricelist_code'] ?? null);

        $candidates = [];
        if (is_array($multiRaw)) {
            $candidates = array_merge($candidates, $multiRaw);
        } elseif (is_string($multiRaw) && trim($multiRaw) !== '') {
            $candidates[] = $multiRaw;
        }

        if (is_array($singleRaw)) {
            $candidates = array_merge($candidates, $singleRaw);
        }

        $normalized = [];
        $seen = [];
        foreach ($candidates as $item) {
            if (!is_scalar($item)) {
                continue;
            }
            $trimmed = trim((string) $item);
            if ($trimmed === '') {
                continue;
            }
            $key = mb_strtolower($trimmed);
            if (!isset($seen[$key])) {
                $seen[$key] = true;
                $normalized[] = $trimmed;
            }
        }

        return $normalized;
    }

    /**
     * Apply single-term (LIKE) or multi-checkbox (exact trimmed IN) pricelist code
     * filtering across products.pricelist_code, products.pricelist_code2, and
     * product_price_codes.price_code on the masterlist database.
     *
     * @param  mixed  $query
     * @param  Request|array<string, mixed>  $source
     */
    public static function applyReportFilter($query, Request|array $source, string $connection = 'masterlist')
    {
        $selectedCodes = self::reportSelectedCodes($source);
        if ($selectedCodes !== []) {
            $placeholders = implode(', ', array_fill(0, count($selectedCodes), '?'));
            $idsWithPriceCode = DB::connection($connection)
                ->table('product_price_codes')
                ->whereRaw("TRIM(price_code) IN ({$placeholders})", $selectedCodes)
                ->distinct()
                ->pluck('product_id')
                ->all();

            return $query->where(function ($sub) use ($placeholders, $selectedCodes, $idsWithPriceCode) {
                $sub->whereRaw("TRIM(pricelist_code) IN ({$placeholders})", $selectedCodes)
                    ->orWhereRaw("TRIM(pricelist_code2) IN ({$placeholders})", $selectedCodes);
                if ($idsWithPriceCode !== []) {
                    $sub->orWhereIn('id', $idsWithPriceCode);
                }
            });
        }

        $rawSingle = $source instanceof Request
            ? ($source->input('pricelist_code') ?? $source->query('pricelist_code'))
            : ($source['pricelist_code'] ?? null);

        $searchTerm = is_scalar($rawSingle) ? trim((string) $rawSingle) : '';
        if ($searchTerm === '') {
            return $query;
        }

        $safeCode = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $searchTerm);
        $idsWithPriceCode = DB::connection($connection)
            ->table('product_price_codes')
            ->where('price_code', 'like', '%' . $safeCode . '%')
            ->distinct()
            ->pluck('product_id')
            ->all();

        return $query->where(function ($sub) use ($safeCode, $idsWithPriceCode) {
            $sub->where('pricelist_code', 'like', '%' . $safeCode . '%')
                ->orWhere('pricelist_code2', 'like', '%' . $safeCode . '%');
            if ($idsWithPriceCode !== []) {
                $sub->orWhereIn('id', $idsWithPriceCode);
            }
        });
    }

    /**
     * Search a term across one or both pricelist columns.
     */
    public static function like($query, string $term, array $fields)
    {
        $fields = $fields ?: self::ALL;
        $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term);

        return $query->where(function ($nested) use ($fields, $escaped) {
            foreach ($fields as $field) {
                $nested->orWhere($field, 'like', '%'.$escaped.'%');
            }
        });
    }

    /**
     * Match a full pricelist code across one or both pricelist columns.
     */
    public static function exact($query, string $code, array $fields)
    {
        $fields = $fields ?: self::ALL;
        $code = trim($code);

        return $query->where(function ($nested) use ($fields, $code) {
            foreach ($fields as $field) {
                $nested->orWhereRaw("TRIM({$field}) = ?", [$code]);
            }
        });
    }
}
