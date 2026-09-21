<?php

declare(strict_types=1);

/**
 * SpreadsheetParser.php
 *
 * Parser universal para archivos CSV y Excel (.xlsx) sin dependencias externas.
 * Soporta:
 *  - CSV con detección automática de delimitador (',', ';', '\t', '|') y codificación (UTF-8, ISO-8859-1, Windows-1252).
 *  - XLSX nativo mediante ZipArchive + SimpleXML.
 */
class SpreadsheetParser
{
    /**
     * Parsea un archivo subido y devuelve un array de filas asociativas
     * (primera fila como encabezados) o numéricas.
     *
     * @param string $filePath Ruta al archivo temporal o guardado
     * @param string $originalName Nombre original del archivo para detectar extensión
     * @return array<int, array<string, string>> Array de filas indexadas por el nombre de la columna
     */
    public static function parse(string $filePath, string $originalName = ''): array
    {
        $ext = strtolower(pathinfo($originalName ?: $filePath, PATHINFO_EXTENSION));

        if ($ext === 'xlsx') {
            return self::parseXlsx($filePath);
        }

        return self::parseCsv($filePath);
    }

    /**
     * Parsea un archivo CSV.
     *
     * @param string $filePath
     * @return array<int, array<string, string>>
     */
    public static function parseCsv(string $filePath): array
    {
        if (!file_exists($filePath) || !is_readable($filePath)) {
            throw new InvalidArgumentException("El archivo no existe o no se puede leer: {$filePath}");
        }

        $rawContent = (string) file_get_contents($filePath);
        if ($rawContent === '') {
            return [];
        }

        // Detectar y convertir codificación a UTF-8
        $encoding = mb_detect_encoding($rawContent, ['UTF-8', 'ISO-8859-1', 'Windows-1252', 'ASCII'], true);
        if ($encoding && $encoding !== 'UTF-8') {
            $rawContent = mb_convert_encoding($rawContent, 'UTF-8', $encoding);
        }

        // Quitar BOM UTF-8 si existe
        if (str_starts_with($rawContent, "\xEF\xBB\xBF")) {
            $rawContent = substr($rawContent, 3);
        }

        // Detectar delimitador analizando la primera línea
        $firstLine = strtok($rawContent, "\r\n") ?: '';
        $delimiters = [',', ';', "\t", '|'];
        $bestDelimiter = ',';
        $maxCount = 0;

        foreach ($delimiters as $delim) {
            $count = substr_count($firstLine, $delim);
            if ($count > $maxCount) {
                $maxCount = $count;
                $bestDelimiter = $delim;
            }
        }

        // Escribir temporalmente el contenido limpio en un stream de memoria
        $fp = fopen('php://temp', 'r+');
        fwrite($fp, $rawContent);
        rewind($fp);

        $headers = [];
        $rows    = [];

        while (($data = fgetcsv($fp, 0, $bestDelimiter)) !== false) {
            // Filtrar filas completamente vacías
            if (empty(array_filter($data, static fn($v) => trim((string)$v) !== ''))) {
                continue;
            }

            if (empty($headers)) {
                $headers = array_map(static fn($h) => trim((string)$h), $data);
                continue;
            }

            $row = [];
            foreach ($headers as $idx => $headerName) {
                $val = isset($data[$idx]) ? trim((string)$data[$idx]) : '';
                $row[$headerName] = $val;
            }
            $rows[] = $row;
        }

        fclose($fp);
        return $rows;
    }

    /**
     * Parsea un archivo Excel (.xlsx) usando ZipArchive y SimpleXML nativos.
     *
     * @param string $filePath
     * @return array<int, array<string, string>>
     */
    public static function parseXlsx(string $filePath): array
    {
        if (!class_exists('ZipArchive')) {
            // Si por alguna razón la extensión zip no estuviera, fallback a CSV
            return self::parseCsv($filePath);
        }

        $zip = new ZipArchive();
        if ($zip->open($filePath) !== true) {
            throw new RuntimeException("No se pudo abrir el archivo .xlsx como archivo ZIP");
        }

        // 1. Leer Shared Strings (si existen)
        $sharedStrings = [];
        $sharedXml = $zip->getFromName('xl/sharedStrings.xml');
        if ($sharedXml !== false) {
            $xml = simplexml_load_string($sharedXml);
            if ($xml && isset($xml->si)) {
                foreach ($xml->si as $val) {
                    if (isset($val->t)) {
                        $sharedStrings[] = (string) $val->t;
                    } elseif (isset($val->r)) {
                        $text = '';
                        foreach ($val->r as $r) {
                            $text .= (string) ($r->t ?? '');
                        }
                        $sharedStrings[] = $text;
                    } else {
                        $sharedStrings[] = '';
                    }
                }
            }
        }

        // 2. Leer la primera hoja (sheet1.xml)
        $sheetXml = $zip->getFromName('xl/worksheets/sheet1.xml');
        if ($sheetXml === false) {
            // Probar sheets/sheet1.xml alternativa
            $sheetXml = $zip->getFromName('xl/worksheets/sheet.xml');
        }
        $zip->close();

        if ($sheetXml === false) {
            throw new RuntimeException("No se encontró la hoja de cálculo sheet1.xml en el archivo Excel");
        }

        $xml = simplexml_load_string($sheetXml);
        if (!$xml || !isset($xml->sheetData->row)) {
            return [];
        }

        $matrix  = [];
        $maxCols = 0;

        foreach ($xml->sheetData->row as $row) {
            $rowArr = [];
            foreach ($row->c as $c) {
                $ref = (string) $c['r']; // e.g. "A1", "B2"
                $colLetters = preg_replace('/[0-9]/', '', $ref);
                $colIdx = self::colLettersToIndex($colLetters);

                $t = (string) $c['t'];
                $val = (string) ($c->v ?? '');

                if ($t === 's' && isset($sharedStrings[(int) $val])) {
                    $cellVal = $sharedStrings[(int) $val];
                } elseif ($t === 'b') {
                    $cellVal = ($val === '1') ? 'true' : 'false';
                } elseif (isset($c->is->t)) {
                    $cellVal = (string) $c->is->t;
                } else {
                    $cellVal = $val;
                }

                $rowArr[$colIdx] = trim((string) $cellVal);
                if ($colIdx + 1 > $maxCols) {
                    $maxCols = $colIdx + 1;
                }
            }

            // Normalizar índices faltantes
            $normalizedRow = [];
            for ($i = 0; $i < $maxCols; $i++) {
                $normalizedRow[$i] = $rowArr[$i] ?? '';
            }

            if (!empty(array_filter($normalizedRow, static fn($v) => $v !== ''))) {
                $matrix[] = $normalizedRow;
            }
        }

        if (empty($matrix)) {
            return [];
        }

        // Primera fila como encabezados
        $headers = array_shift($matrix);
        $headers = array_map(static fn($h) => trim((string) $h), $headers);

        $result = [];
        foreach ($matrix as $dataRow) {
            $rowObj = [];
            foreach ($headers as $idx => $headerName) {
                if ($headerName === '') {
                    $headerName = "Columna_{$idx}";
                }
                $rowObj[$headerName] = $dataRow[$idx] ?? '';
            }
            $result[] = $rowObj;
        }

        return $result;
    }

    private static function colLettersToIndex(string $col): int
    {
        $col = strtoupper($col);
        $len = strlen($col);
        $num = 0;
        for ($i = 0; $i < $len; $i++) {
            $num = $num * 26 + (ord($col[$i]) - ord('A') + 1);
        }
        return $num - 1; // 0-based
    }
}
