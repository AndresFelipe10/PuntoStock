<?php

namespace App\AI\Services;

use App\AI\DTOs\AiQueryIntent;
use App\AI\Enums\AiIntent;

class DeterministicAiResolver
{
    /**
     * Resolve natural language queries deterministically with 100% availability.
     *
     * @param string $query
     * @param string|null $businessType
     * @return AiQueryIntent|null
     */
    public function resolve(string $query, ?string $businessType = null): ?AiQueryIntent
    {
        $clean = $this->normalizeQuery($query);

        // 1. Detección de Comparativas Temporales y Turnos (SALES_COMPARISON)
        if ($this->isSalesComparison($clean)) {
            $filters = $this->extractComparisonFilters($clean);
            return new AiQueryIntent(
                intent: AiIntent::SALES_COMPARISON,
                filters: $filters,
                confidence: 1.0,
                rawResponse: json_encode(['resolver' => 'deterministic', 'type' => 'sales_comparison', 'filters' => $filters])
            );
        }

        // 2. Detección de Costos de Insumos / Materias Primas (RAW_MATERIAL_COSTS)
        // Se evalúa ANTES de PRODUCT_MARGINS para evitar que "¿cuál es el insumo más costoso?" se interprete erróneamente como margen
        if ($this->isRawMaterialCosts($clean)) {
            $filters = $this->extractRawMaterialFilters($clean);
            return new AiQueryIntent(
                intent: AiIntent::RAW_MATERIAL_COSTS,
                filters: $filters,
                confidence: 1.0,
                rawResponse: json_encode(['resolver' => 'deterministic', 'type' => 'raw_material_costs', 'filters' => $filters])
            );
        }

        // 3. Detección de Costo de Recetas / Escandallo de Platos (RECIPE_COSTS)
        if ($this->isRecipeCosts($clean)) {
            $filters = $this->extractRecipeCostFilters($clean);
            return new AiQueryIntent(
                intent: AiIntent::RECIPE_COSTS,
                filters: $filters,
                confidence: 1.0,
                rawResponse: json_encode(['resolver' => 'deterministic', 'type' => 'recipe_costs', 'filters' => $filters])
            );
        }

        // 4. Detección de Márgenes y Rentabilidad (PRODUCT_MARGINS)
        if ($this->isProductMargins($clean)) {
            $filters = $this->extractMarginFilters($clean, $businessType);
            return new AiQueryIntent(
                intent: AiIntent::PRODUCT_MARGINS,
                filters: $filters,
                confidence: 1.0,
                rawResponse: json_encode(['resolver' => 'deterministic', 'type' => 'product_margins', 'filters' => $filters])
            );
        }

        // 5. Ranking de Productos Más Vendidos (TOP_SELLING_PRODUCTS)
        if ($this->isTopSelling($clean)) {
            $filters = $this->extractTopSellingFilters($clean);
            return new AiQueryIntent(
                intent: AiIntent::TOP_SELLING_PRODUCTS,
                filters: $filters,
                confidence: 1.0,
                rawResponse: json_encode(['resolver' => 'deterministic', 'type' => 'top_selling', 'filters' => $filters])
            );
        }

        // 6. Inventario Crítico / Bajo Stock / Reposición Proveedor (LOW_STOCK_PRODUCTS)
        if ($this->isLowStock($clean)) {
            return new AiQueryIntent(
                intent: AiIntent::LOW_STOCK_PRODUCTS,
                filters: [],
                confidence: 1.0,
                rawResponse: json_encode(['resolver' => 'deterministic', 'type' => 'low_stock'])
            );
        }

        // 7. Productos Completamente Agotados (OUT_OF_STOCK_PRODUCTS)
        if ($this->isOutOfStock($clean)) {
            return new AiQueryIntent(
                intent: AiIntent::OUT_OF_STOCK_PRODUCTS,
                filters: [],
                confidence: 1.0,
                rawResponse: json_encode(['resolver' => 'deterministic', 'type' => 'out_of_stock'])
            );
        }

        // 8. Valoración y Resumen de Inventario (INVENTORY_SUMMARY)
        if ($this->isInventorySummary($clean)) {
            return new AiQueryIntent(
                intent: AiIntent::INVENTORY_SUMMARY,
                filters: [],
                confidence: 1.0,
                rawResponse: json_encode(['resolver' => 'deterministic', 'type' => 'inventory_summary'])
            );
        }

        // 8.5 Resumen Tributario / IVA Discriminado (TAX_SUMMARY)
        if ($this->isTaxSummary($clean)) {
            $period = 'month';
            if (preg_match('/\b(hoy|d[ií]a\s+de\s+hoy)\b/u', $clean)) {
                $period = 'today';
            } elseif (preg_match('/\b(ayer)\b/u', $clean)) {
                $period = 'yesterday';
            } elseif (preg_match('/\b(semana)\b/u', $clean)) {
                $period = 'week';
            }

            return new AiQueryIntent(
                intent: AiIntent::TAX_SUMMARY,
                filters: ['period' => $period],
                confidence: 1.0,
                rawResponse: json_encode(['resolver' => 'deterministic', 'type' => 'tax_summary', 'period' => $period])
            );
        }

        // 8.6 Cartera y Deudores (TOP_DEBTORS evaluado antes que RECEIVABLES_SUMMARY)
        if ($this->isTopDebtors($clean)) {
            $limit = $this->extractLimit($clean, 10);

            return new AiQueryIntent(
                intent: AiIntent::TOP_DEBTORS,
                filters: ['limit' => $limit],
                confidence: 1.0,
                rawResponse: json_encode(['resolver' => 'deterministic', 'type' => 'top_debtors', 'limit' => $limit])
            );
        }

        if ($this->isReceivablesSummary($clean)) {
            return new AiQueryIntent(
                intent: AiIntent::RECEIVABLES_SUMMARY,
                filters: [],
                confidence: 1.0,
                rawResponse: json_encode(['resolver' => 'deterministic', 'type' => 'receivables_summary'])
            );
        }

        // 8.7 Cotizaciones / Proformas y Devoluciones / Notas Crédito (Retail)
        if ($this->isQuotationsSummary($clean)) {
            return new AiQueryIntent(
                intent: AiIntent::QUOTATIONS_SUMMARY,
                filters: [],
                confidence: 1.0,
                rawResponse: json_encode(['resolver' => 'deterministic', 'type' => 'quotations_summary'])
            );
        }

        if ($this->isReturnsSummary($clean)) {
            $period = 'month';
            if (preg_match('/\b(hoy|d[ií]a\s+de\s+hoy)\b/u', $clean)) {
                $period = 'today';
            } elseif (preg_match('/\b(ayer)\b/u', $clean)) {
                $period = 'yesterday';
            } elseif (preg_match('/\b(semana)\b/u', $clean)) {
                $period = 'week';
            }

            return new AiQueryIntent(
                intent: AiIntent::RETURNS_SUMMARY,
                filters: ['period' => $period],
                confidence: 1.0,
                rawResponse: json_encode(['resolver' => 'deterministic', 'type' => 'returns_summary', 'period' => $period])
            );
        }

        // 9. Resumen de Ventas (SALES_SUMMARY)
        if ($this->isSalesSummary($clean)) {
            $period = 'today';
            if (str_contains($clean, 'mes')) {
                $period = 'month';
            } elseif (str_contains($clean, 'ayer')) {
                $period = 'yesterday';
            }
            return new AiQueryIntent(
                intent: AiIntent::SALES_SUMMARY,
                filters: ['period' => $period],
                confidence: 1.0,
                rawResponse: json_encode(['resolver' => 'deterministic', 'type' => 'sales_summary', 'period' => $period])
            );
        }

        // 10. Consultas Específicas de Restaurante
        if ($businessType === 'restaurant' || $this->containsRestaurantKeywords($clean)) {
            if (preg_match('/\b(mesas?|sal[oó]n)\b/u', $clean)) {
                return new AiQueryIntent(intent: AiIntent::RESTAURANT_TABLES_STATUS, filters: [], confidence: 1.0);
            }
            if (preg_match('/\b(comandas?|pedidos?\s+abiertos?)\b/u', $clean)) {
                return new AiQueryIntent(intent: AiIntent::RESTAURANT_ORDERS_OPEN, filters: [], confidence: 1.0);
            }
            if (preg_match('/\b(domicilios?|despachos?)\b/u', $clean)) {
                return new AiQueryIntent(intent: AiIntent::RESTAURANT_DELIVERIES_TODAY, filters: [], confidence: 1.0);
            }
            if (preg_match('/\b(propinas?|servicio\s+voluntario)\b/u', $clean)) {
                return new AiQueryIntent(intent: AiIntent::RESTAURANT_TIPS_COLLECTED, filters: [], confidence: 1.0);
            }
        }

        // 8.8 Cuentas por Pagar (CxP) y Compras a Proveedores (evaluado antes de LIST_SUPPLIERS / EXPENSES_SUMMARY)
        if (preg_match('/\b(cuentas?\s+por\s+pagar|cxp|debo\s+a(\s+mis|\s+los)?\s+proveedores?|le\s+debo\s+a\s+proveedores?|facturas?\s+(de\s+proveedores?\s+)?vencidas?|saldo(\s+pendiente)?\s+con\s+proveedores?|deudas?\s+con\s+proveedores?)\b/u', $clean)) {
            return new AiQueryIntent(intent: AiIntent::PAYABLES_SUMMARY, filters: [], confidence: 1.0);
        }

        if (preg_match('/\b(resumen\s+de\s+compras?|compras?\s+a\s+proveedores?|compras?\s+(de\s+hoy|de\s+ayer|de\s+la\s+semana|de\s+esta\s+semana|del\s+mes|de\s+este\s+mes)|cu[aá]nto\s+(se\s+|he\s+)?compr([oó]|ado)|qu[eé]\s+(compr[eé]|he\s+comprado)|facturas?\s+de\s+compra|compras?\s+realizadas?|compras?)\b/u', $clean)
            && ! preg_match('/\bcompras?\s+registradas?\b/u', $clean)) {
            $period = 'month';
            if (preg_match('/\b(hoy|d[ií]a\s+de\s+hoy)\b/u', $clean)) {
                $period = 'today';
            } elseif (preg_match('/\b(ayer)\b/u', $clean)) {
                $period = 'yesterday';
            } elseif (preg_match('/\b(semana)\b/u', $clean)) {
                $period = 'week';
            }

            return new AiQueryIntent(intent: AiIntent::PURCHASES_SUMMARY, filters: ['period' => $period], confidence: 1.0);
        }

        // 9. Clientes y Proveedores
        if (preg_match('/\b(cu[aá]ntos\s+clientes|total\s+de\s+clientes|cantidad\s+de\s+clientes)\b/u', $clean)) {
            return new AiQueryIntent(intent: AiIntent::COUNT_CUSTOMERS, filters: [], confidence: 1.0);
        }
        if (preg_match('/\b(clientes?)\b/u', $clean)) {
            return new AiQueryIntent(intent: AiIntent::LIST_CUSTOMERS, filters: [], confidence: 1.0);
        }
        if (preg_match('/\b(proveedores?)\b/u', $clean)) {
            return new AiQueryIntent(intent: AiIntent::LIST_SUPPLIERS, filters: [], confidence: 1.0);
        }

        // 10. Gastos
        if (preg_match('/\b(gastos?|compras?\s+registradas?|egresos?)\b/u', $clean)) {
            return new AiQueryIntent(intent: AiIntent::EXPENSES_SUMMARY, filters: [], confidence: 1.0);
        }

        return null;
    }

    protected function isSalesComparison(string $text): bool
    {
        $hasComparisonIndicator = (bool) preg_match('/\b(comparad[oa]|comparar|vs|versus|frente\s+a|respecto\s+a|diferencia|variaci[oó]n)\b/u', $text);
        $hasShift = (bool) preg_match('/\b(turno|mañana|manana|tarde|noche)\b/u', $text);
        $hasRelativeDates = (bool) preg_match('/\b(hoy\s+vs\s+ayer|semana\s+pasada|mes\s+pasado|martes\s+pasado|lunes\s+pasado|mi[eé]rcoles\s+pasado|jueves\s+pasado|viernes\s+pasado|s[aá]bado\s+pasado|domingo\s+pasado)\b/u', $text);

        return ($hasComparisonIndicator && ($hasShift || $hasRelativeDates || str_contains($text, 'ayer') || str_contains($text, 'semana')))
            || ($hasShift && (str_contains($text, 'pasad') || str_contains($text, 'ayer') || str_contains($text, 'semana') || $hasComparisonIndicator))
            || str_contains($text, 'hoy vs ayer')
            || str_contains($text, 'ventas de hoy vs ayer');
    }

    protected function extractComparisonFilters(string $text): array
    {
        $shift = null;
        if (preg_match('/\b(mañana|manana)\b/u', $text)) {
            $shift = 'morning';
        } elseif (preg_match('/\b(tarde)\b/u', $text)) {
            $shift = 'afternoon';
        } elseif (preg_match('/\b(noche)\b/u', $text)) {
            $shift = 'night';
        }

        $compareTo = 'yesterday';
        $days = [
            'lunes' => 'previous_monday',
            'martes' => 'previous_tuesday',
            'miercoles' => 'previous_wednesday',
            'miércoles' => 'previous_wednesday',
            'jueves' => 'previous_thursday',
            'viernes' => 'previous_friday',
            'sabado' => 'previous_saturday',
            'sábado' => 'previous_saturday',
            'domingo' => 'previous_sunday',
        ];

        foreach ($days as $spanishDay => $slug) {
            if (str_contains($text, $spanishDay)) {
                $compareTo = $slug;
                break;
            }
        }

        if (str_contains($text, 'semana pasada') || str_contains($text, 'semana anterior')) {
            $compareTo = 'last_week';
        } elseif (str_contains($text, 'mes pasado') || str_contains($text, 'mes anterior')) {
            $compareTo = 'last_month';
        } elseif (str_contains($text, 'ayer')) {
            $compareTo = 'yesterday';
        }

        return [
            'shift' => $shift,
            'target_date' => 'today',
            'compare_to' => $compareTo,
        ];
    }

    protected function isProductMargins(string $text): bool
    {
        return (bool) preg_match('/\b(m[aá]rgen|rentabilidad|rentables?|ganancia)\b/u', $text);
    }

    protected function extractMarginFilters(string $text, ?string $businessType): array
    {
        $order = 'asc';
        if (preg_match('/\b(mayor|alt[oa]s?|m[aá]s\s+rentables?|mejores)\b/u', $text)) {
            $order = 'desc';
        }

        $limit = $this->extractLimit($text, 5);

        $productType = null;
        if (preg_match('/\b(platos?|men[uú]|comida)\b/u', $text) || $businessType === 'restaurant') {
            $productType = 'dish';
        }

        return [
            'order' => $order,
            'limit' => $limit,
            'product_type' => $productType,
        ];
    }

    /**
     * Normalizar consulta eliminando acentos, puntuación y corrigiendo errores tipográficos comunes.
     */
    public function normalizeQuery(string $text): string
    {
        $normalized = mb_strtolower(trim($text), 'UTF-8');
        // Quitar tildes / diacríticos
        $unaccented = strtr($normalized, [
            'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u',
            'ü' => 'u', 'ñ' => 'n',
        ]);
        $clean = trim($unaccented, "¡!¿?.,;:()[]{}\"'\r\n");

        // Tolerancia a errores tipográficos (typos)
        // Insumos: inusmo, inusmos, insumso, insumsos, insumo, insumos
        $clean = preg_replace('/\b(inusm[oa]s?|insums[oa]s?|insum[oa]s?)\b/u', 'insumo', $clean);
        // Mercancía: mercacia, mercacias, mercanica, mercanicas, mercancia, mercancias
        $clean = preg_replace('/\b(merca[nc]i[ac]s?|mercanicas?)\b/u', 'mercancia', $clean);
        // Platos: platos -> plato
        $clean = preg_replace('/\b(platos)\b/u', 'plato', $clean);

        return $clean;
    }

    protected function isRawMaterialCosts(string $text): bool
    {
        // Debe mencionar explícitamente "insumo"
        $hasInsumo = (bool) preg_match('/\b(insumo|materia\s+prima)\b/u', $text);
        if (!$hasInsumo) {
            return false;
        }

        // Si se trata de bajo stock o agotado, delegar a LOW_STOCK_PRODUCTS o OUT_OF_STOCK_PRODUCTS
        if (preg_match('/\b(bajo\s+stock|stock\s+bajo|stock\s+cr[ií]tico|agotad[oa]s?|sin\s+stock)\b/u', $text)) {
            return false;
        }

        // Preguntas sobre costos, precios, insumo más caro/barato/ranking
        return (bool) preg_match('/\b(costos?|costos[oa]s?|car[oa]s?|barat[oa]s?|econ[oó]mic[oa]s?|precios?|cu[aá]nto\s+cuesta|cu[aá]nto\s+valen?|valor|ranking)\b/u', $text);
    }

    protected function extractRawMaterialFilters(string $text): array
    {
        $order = 'desc'; // Por defecto el más costoso o ranking descendente
        if (preg_match('/\b(barat[oa]s?|econ[oó]mic[oa]s?|menor\s+costo|m[aá]s\s+barat[oa]s?)\b/u', $text)) {
            $order = 'asc';
        }

        $limit = $this->extractLimit($text, 10);

        return [
            'order' => $order,
            'limit' => $limit,
        ];
    }

    protected function isRecipeCosts(string $text): bool
    {
        $hasRecipeSubject = (bool) preg_match('/\b(plato|carta|men[uú]|receta|escandallo|comida)\b/u', $text);
        if (!$hasRecipeSubject) {
            return false;
        }

        // Frases de costo de receta o elaboración
        return (bool) preg_match('/\b(costos[oa]\s+de\s+(producir|elaborar|preparar)|costo\s+de\s+(receta|producci[oó]n|elaboraci[oó]n|preparaci[oó]n)|escandallo|m[aá]s\s+car[oa]\s+de\s+(hacer|preparar|elaborar|producir)|cu[aá]nto\s+cuesta\s+(hacer|producir|elaborar|preparar))\b/u', $text);
    }

    protected function extractRecipeCostFilters(string $text): array
    {
        $order = 'desc';
        if (preg_match('/\b(barat[oa]s?|econ[oó]mic[oa]s?|menor|m[aá]s\s+barat[oa]s?)\b/u', $text)) {
            $order = 'asc';
        }

        $limit = $this->extractLimit($text, 10);

        return [
            'order' => $order,
            'limit' => $limit,
        ];
    }

    protected function isTopSelling(string $text): bool
    {
        return (bool) preg_match('/\b(m[aá]s\s+vendid[oa]s?|top\s+ventas|producto\s+estrella|plato\s+estrella|mercanc[ií]a\s+estrella|top\s+\d+)\b/u', $text);
    }

    protected function extractTopSellingFilters(string $clean): array
    {
        $limit = $this->extractLimit($clean, 5);
        $productType = null;
        if (preg_match('/\b(mercanc[ií]as?|art[ií]culos?|mostrador)\b/u', $clean)) {
            $productType = 'standard';
        } elseif (preg_match('/\b(platos?|carta|men[uú]|comida)\b/u', $clean)) {
            $productType = 'dish';
        }

        $filters = ['limit' => $limit];
        if ($productType !== null) {
            $filters['product_type'] = $productType;
        }

        return $filters;
    }

    protected function isLowStock(string $text): bool
    {
        return (bool) preg_match('/\b(bajo\s+stock|stock\s+bajo|stock\s+cr[ií]tico|cr[ií]tico|reposici[oó]n|por\s+agotarse|pedir\s+al\s+proveedor|proveedor)\b/u', $text);
    }

    protected function isOutOfStock(string $text): bool
    {
        return (bool) preg_match('/\b(agotados?|sin\s+stock|stock\s+cero|cero\s+existencias?)\b/u', $text);
    }

    protected function isInventorySummary(string $text): bool
    {
        return (bool) preg_match('/\b(valor\s+(total\s+)?(del\s+)?inventario|resumen\s+de\s+inventario|cu[aá]nto\s+vale\s+el\s+inventario|valoraci[oó]n)\b/u', $text);
    }

    protected function isSalesSummary(string $text): bool
    {
        return (bool) preg_match('/\b(ventas\s+de\s+hoy|resumen\s+de\s+ventas|ventas\s+del\s+mes|balance\s+de\s+ventas|cu[aá]nto\s+vendimos)\b/u', $text);
    }

    protected function isTaxSummary(string $text): bool
    {
        return (bool) preg_match('/\b(iva|impuestos?|base\s+gravable|tributari[oa]s?|recaud[oó]\s+de\s+iva)\b/u', $text);
    }

    protected function isTopDebtors(string $text): bool
    {
        return (bool) preg_match('/\b(moros[oa]s?|deudor(?:es)?|qui[eé]n(?:es)?\s+me\s+debe[n]?|clientes?\s+(?:que\s+)?(?:me\s+)?deben(?:\s+m[aá]s)?|me\s+deben\s+m[aá]s)\b/u', $text);
    }

    protected function isReceivablesSummary(string $text): bool
    {
        return (bool) preg_match('/\b(cartera(?:\s+vencida)?|cuentas?\s+por\s+cobrar|cu[aá]nto\s+(?:me\s+)?deben|fiados?|saldos?\s+pendientes?|abonos?\s+(?:recaudados?|del\s+mes))\b/u', $text);
    }

    protected function isQuotationsSummary(string $text): bool
    {
        return (bool) preg_match('/\b(cotizaci[oó]n(?:es)?|proformas?)\b/u', $text);
    }

    protected function isReturnsSummary(string $text): bool
    {
        return (bool) preg_match('/\b(devoluci[oó]n(?:es)?|notas?\s+cr[eé]dito|cambios?\s+de\s+mercanc[ií]a)\b/u', $text);
    }

    protected function containsRestaurantKeywords(string $text): bool
    {
        return (bool) preg_match('/\b(mesas?|comandas?|domicilios?|propinas?)\b/u', $text);
    }

    protected function extractLimit(string $text, int $default = 5): int
    {
        if (preg_match('/\b(\d+)\b/', $text, $matches)) {
            $num = (int) $matches[1];
            if ($num >= 1 && $num <= 20) {
                return $num;
            }
        }

        return $default;
    }
}
