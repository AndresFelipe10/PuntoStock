<?php

namespace App\Services\Barcode;

/**
 * Generador puro de códigos de barras Code 128B (ISO/IEC 15417) en SVG vectorial.
 * Sin dependencias externas ni acceso a red, compatible con CSP estricta e impresión térmica/láser.
 */
class Code128SvgGenerator
{
    /**
     * Tabla completa de patrones de módulos (Bar/Space alternados) para Code 128 (valores 0..106).
     * Los símbolos 0..105 suman 11 módulos; el símbolo Stop (106) suma 13 módulos.
     *
     * @var array<int, string>
     */
    private const PATTERNS = [
        0 => '212222', 1 => '222122', 2 => '222221', 3 => '121223', 4 => '121322',
        5 => '131222', 6 => '122213', 7 => '122312', 8 => '132212', 9 => '221213',
        10 => '221312', 11 => '231212', 12 => '112232', 13 => '122132', 14 => '122231',
        15 => '113222', 16 => '123122', 17 => '123221', 18 => '223211', 19 => '221132',
        20 => '221231', 21 => '213212', 22 => '223112', 23 => '312131', 24 => '311222',
        25 => '321122', 26 => '321221', 27 => '312212', 28 => '322112', 29 => '322211',
        30 => '212123', 31 => '212321', 32 => '232121', 33 => '111323', 34 => '131123',
        35 => '131321', 36 => '112313', 37 => '132113', 38 => '132311', 39 => '211313',
        40 => '231113', 41 => '231311', 42 => '112133', 43 => '112331', 44 => '132131',
        45 => '113123', 46 => '113321', 47 => '133121', 48 => '313121', 49 => '211331',
        50 => '231131', 51 => '213113', 52 => '213311', 53 => '213131', 54 => '311123',
        55 => '311321', 56 => '331121', 57 => '312113', 58 => '312311', 59 => '332111',
        60 => '314111', 61 => '221411', 62 => '431111', 63 => '111224', 64 => '111422',
        65 => '121124', 66 => '121421', 67 => '141122', 68 => '141221', 69 => '112214',
        70 => '112412', 71 => '122114', 72 => '122411', 73 => '142112', 74 => '142211',
        75 => '241211', 76 => '221114', 77 => '413111', 78 => '241112', 79 => '134111',
        80 => '111242', 81 => '121142', 82 => '121241', 83 => '114212', 84 => '124112',
        85 => '124211', 86 => '411212', 87 => '421112', 88 => '421211', 89 => '212141',
        90 => '214121', 91 => '412121', 92 => '111143', 93 => '111341', 94 => '131141',
        95 => '114113', 96 => '114311', 97 => '411113', 98 => '411311', 99 => '113141',
        100 => '114131', 101 => '311141', 102 => '411131', 103 => '211412', 104 => '211214',
        105 => '211232', 106 => '2331112',
    ];

    public const START_CODE_B = 104;
    public const STOP_CODE = 106;

    /**
     * Normaliza un texto a caracteres ASCII imprimibles soportados por Code 128B (ASCII 32..126).
     */
    public function sanitize(string $text): string
    {
        $replaced = strtr(trim($text), [
            'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n',
            'Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ü' => 'U', 'Ñ' => 'N',
        ]);

        $filtered = preg_replace('/[^\x20-\x7E]/', '', $replaced) ?? '';
        $filtered = trim($filtered);

        return $filtered !== '' ? $filtered : 'SKU';
    }

    /**
     * Calcula el dígito de verificación Code 128B módulo 103.
     */
    public function computeChecksum(string $text): int
    {
        $clean = $this->sanitize($text);
        $sum = self::START_CODE_B;
        $len = strlen($clean);

        for ($i = 0; $i < $len; $i++) {
            $value = ord($clean[$i]) - 32;
            $sum += ($i + 1) * $value;
        }

        return $sum % 103;
    }

    /**
     * Devuelve la secuencia completa de símbolos Code 128B [Start B, ...datos, Checksum, Stop].
     *
     * @return array<int, int>
     */
    public function encodeValues(string $text): array
    {
        $clean = $this->sanitize($text);
        $values = [self::START_CODE_B];
        $sum = self::START_CODE_B;
        $len = strlen($clean);

        for ($i = 0; $i < $len; $i++) {
            $value = ord($clean[$i]) - 32;
            $values[] = $value;
            $sum += ($i + 1) * $value;
        }

        $values[] = $sum % 103;
        $values[] = self::STOP_CODE;

        return $values;
    }

    /**
     * Genera el elemento SVG vectorial del código de barras Code 128B con quiet zone mínima de 10 módulos.
     */
    public function generateSvg(string $code, array $options = []): string
    {
        $clean = $this->sanitize($code);
        $values = $this->encodeValues($clean);

        $moduleWidth = max(1, (int) ($options['module_width'] ?? 2));
        $height = max(24, (int) ($options['height'] ?? 54));
        $quietModules = max(10, (int) ($options['quiet_modules'] ?? 10));
        $class = htmlspecialchars((string) ($options['class'] ?? 'barcode-svg'), ENT_QUOTES, 'UTF-8');

        $bars = [];
        $xModules = $quietModules;

        foreach ($values as $symbol) {
            $pattern = self::PATTERNS[$symbol] ?? '';
            $patternLen = strlen($pattern);
            for ($j = 0; $j < $patternLen; $j++) {
                $widthModules = (int) $pattern[$j];
                // Posiciones pares (0, 2, 4, 6) son barras negras; impares son espacios blancos
                if ($j % 2 === 0) {
                    $bars[] = [
                        'x' => $xModules * $moduleWidth,
                        'w' => $widthModules * $moduleWidth,
                    ];
                }
                $xModules += $widthModules;
            }
        }

        $totalModules = $xModules + $quietModules;
        $totalWidth = $totalModules * $moduleWidth;
        $escapedLabel = htmlspecialchars($clean, ENT_QUOTES, 'UTF-8');

        $rects = '';
        foreach ($bars as $bar) {
            $rects .= '<rect x="' . $bar['x'] . '" y="0" width="' . $bar['w'] . '" height="' . $height . '" fill="#000000"/>';
        }

        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $totalWidth . ' ' . $height . '" '
            . 'class="' . $class . '" width="100%" height="100%" preserveAspectRatio="xMidYMid meet" '
            . 'shape-rendering="crispEdges" role="img" aria-label="Código de barras ' . $escapedLabel . '">'
            . '<rect x="0" y="0" width="' . $totalWidth . '" height="' . $height . '" fill="#ffffff"/>'
            . $rects
            . '</svg>';
    }
}
