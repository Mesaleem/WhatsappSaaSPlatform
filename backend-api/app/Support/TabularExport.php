<?php

namespace App\Support;

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * 2026-12-02 (owner request) - one way to download a list as CSV or Excel, and a sample file for an import.
 *
 *   ?format=csv  (default) streamed, UTF-8 with a BOM so Excel shows Hindi / ₹ correctly; up to MAX_ROWS rows.
 *   ?format=xlsx built in memory with SimpleXlsxWriter; capped at MAX_XLSX_ROWS (use CSV for more).
 *
 * Every text cell that a spreadsheet would run as a formula (=, +, -, @, tab, CR) is prefixed with an
 * apostrophe ("CSV injection"): a lead's name typed on a public form must never become a formula on the
 * school's or the agent's computer. Plain numbers (e.g. -250.00) are left alone.
 */
final class TabularExport
{
    public const MAX_ROWS = 50000;

    public const MAX_XLSX_ROWS = 10000;

    /**
     * @param list<string>               $headers
     * @param iterable<array<int, mixed>> $rows    each row in header order
     */
    public static function download(Request $request, string $basename, array $headers, iterable $rows, string $sheet = 'Sheet1'): Response
    {
        $xlsx = $request->query('format') === 'xlsx';
        $basename = preg_replace('/[^A-Za-z0-9_-]+/', '-', $basename) ?: 'export';
        $filename = $basename.'-'.now()->format('Y-m-d').($xlsx ? '.xlsx' : '.csv');

        if ($xlsx) {
            $all = [$headers];
            foreach ($rows as $row) {
                if (count($all) > self::MAX_XLSX_ROWS) {
                    break;
                }
                $all[] = array_map([self::class, 'cell'], array_values($row));
            }

            return response(SimpleXlsxWriter::write($all, $sheet), 200, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Content-Disposition' => 'attachment; filename="'.$filename.'"',
                'Cache-Control' => 'no-store',
            ]);
        }

        return new StreamedResponse(function () use ($headers, $rows) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, $headers);
            $n = 0;
            foreach ($rows as $row) {
                if (++$n > self::MAX_ROWS) {
                    break;
                }
                fputcsv($out, array_map([self::class, 'cell'], array_values($row)));
            }
            fclose($out);
        }, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'Cache-Control' => 'no-store',
        ]);
    }

    /**
     * A sample file for an import: the header row plus example rows (?format=csv for CSV, else Excel).
     *
     * @param list<string>             $headers
     * @param list<array<int, string>> $sample
     */
    public static function template(Request $request, string $basename, array $headers, array $sample, string $sheet = 'Sheet1'): Response
    {
        if ($request->query('format') === 'csv') {
            return new StreamedResponse(function () use ($headers, $sample) {
                $out = fopen('php://output', 'w');
                fwrite($out, "\xEF\xBB\xBF");
                fputcsv($out, $headers);
                foreach ($sample as $row) {
                    fputcsv($out, $row);
                }
                fclose($out);
            }, 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="'.$basename.'.csv"']);
        }

        return response(SimpleXlsxWriter::write([$headers, ...$sample], $sheet), 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="'.$basename.'.xlsx"',
        ]);
    }

    /** One cell, safe for a spreadsheet. */
    public static function cell(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if (is_bool($value)) {
            return $value ? 'Yes' : 'No';
        }
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d H:i');
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }
        if (is_array($value)) {
            $value = implode(', ', array_map(fn ($v) => is_scalar($v) ? (string) $v : '', $value));
        }
        $text = (string) $value;
        if ($text !== '' && preg_match('/^-?\d+(\.\d+)?$/', $text) !== 1 && in_array($text[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'".$text;
        }

        return $text;
    }
}
