<?php

/**
 * -------------------------------------------------------------------------
 * assetaudit plugin for GLPI
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Assetaudit;

use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;

/**
 * Downloads (SPEC.md §9.3, §9.4, §10): the remaining list and the full results, as CSV
 * (comma-separated, UTF-8 with BOM) or XLSX. Only lines the user can see are exported.
 *
 * Spreadsheet formula injection: in CSV, a cell starting with = + - @ tab or CR is prefixed with
 * an apostrophe; in XLSX every cell is written as an explicit string (never parsed as a formula).
 */
final class Export
{
    public const WHAT_REMAINING = 'remaining';
    public const WHAT_RESULTS   = 'results';

    public const FORMAT_CSV  = 'csv';
    public const FORMAT_XLSX = 'xlsx';

    /**
     * May the current user download this export of this (visible) audit?
     */
    public static function canExport(Audit $audit, string $what): bool
    {
        if (!$audit->canViewItem()) {
            return false;
        }
        if ($what === self::WHAT_RESULTS) {
            // Final results once closed; a live preview for Manage while open.
            return (new Results($audit))->isFrozen() || Audit::canManage();
        }
        return $what === self::WHAT_REMAINING;
    }

    public static function getUrl(int $audits_id, string $what, string $format): string
    {
        /** @var array $CFG_GLPI */
        global $CFG_GLPI;

        return $CFG_GLPI['root_doc'] . '/plugins/assetaudit/front/export.php?' . http_build_query([
            'id'     => $audits_id,
            'what'   => $what,
            'format' => $format,
        ]);
    }

    /**
     * Build the file and its response.
     */
    public static function getResponse(Audit $audit, string $what, string $format): Response
    {
        $sheets = $what === self::WHAT_RESULTS ? self::getResultSheets($audit) : self::getRemainingSheets($audit);
        // The file name only carries the audit id: no user data in headers.
        $filename = sprintf('audit-%d-%s.%s', (int) $audit->getID(), $what, $format);

        return $format === self::FORMAT_XLSX
            ? self::xlsxResponse($sheets, $filename)
            : self::csvResponse($sheets, $filename);
    }

    /* ------------------------------------------------------------------ */
    /* Content                                                             */
    /* ------------------------------------------------------------------ */

    /**
     * @return array<string, array<int, array<int, string>>> sheet title => rows (first row = header)
     */
    private static function getRemainingSheets(Audit $audit): array
    {
        $drift = AuditView::getDriftLabels();
        $rows  = [[
            __('Type'), __('Name'), __('ID'), __('Serial number'), __('Inventory number'), __('User'),
            __('Expected location', 'assetaudit'), __('Current location', 'assetaudit'), __('Entity'),
            __('Note', 'assetaudit'),
        ]];
        foreach ((new AuditView($audit))->getAllRemainingRows() as $row) {
            $rows[] = [
                $row['type'], $row['name'], (string) $row['id'], $row['serial'], $row['otherserial'], $row['user'],
                $row['expected_location'], $row['current_location'], $row['entity'],
                $row['drift'] !== null ? ($drift[$row['drift']] ?? $row['drift']) : '',
            ];
        }
        return [__('Remaining', 'assetaudit') => $rows];
    }

    /**
     * @return array<string, array<int, array<int, string>>>
     */
    private static function getResultSheets(Audit $audit): array
    {
        $groups   = Results::getGroupLabels();
        $drift    = AuditView::getDriftLabels();
        $warnings = CountManager::getWarningLabels();
        $view     = new AuditView($audit);

        $rows = [[
            __('Result', 'assetaudit'), __('Detail', 'assetaudit'), __('Type'), __('Name'), __('ID'),
            __('Serial number'), __('Inventory number'), __('User'), __('Expected location', 'assetaudit'),
            __('Counted in', 'assetaudit'), __('Previous location', 'assetaudit'), __('Counted by', 'assetaudit'),
            __('Date counted', 'assetaudit'), __('Manual', 'assetaudit'), __('Warnings', 'assetaudit'),
            __('Restored', 'assetaudit'),
        ]];
        $lines = (new Results($audit))->getGroupLines(null)['lines'];
        foreach (array_chunk($lines, 1000) as $chunk) {
            foreach ($view->describeLines($chunk, false) as $row) {
                $detail = $row['result_detail'];
                if ($row['result'] === Results::MISSING_GONE) {
                    $detail = $drift[$detail] ?? $detail;
                }
                $rows[] = [
                    $groups[$row['result']] ?? $row['result'],
                    $detail,
                    $row['type'], $row['name'], (string) $row['id'], $row['serial'], $row['otherserial'], $row['user'],
                    $row['expected_location'],
                    $row['counted_location'],
                    $row['relocated'] ? $row['prev_location'] : '',
                    $row['counter'],
                    $row['date_counted'],
                    $row['method'] === CountManager::METHOD_MANUAL ? __('Yes') : '',
                    implode('; ', array_map(static fn(string $code) => $warnings[$code] ?? $code, $row['warnings'])),
                    $row['restored'] ? __('Yes') : '',
                ];
            }
        }

        $unknown = [[__('Code', 'assetaudit'), __('Location'), __('Scanned by', 'assetaudit'), __('Date')]];
        foreach ($view->getAllUnknownRows() as $row) {
            $unknown[] = [$row['code'], $row['location'], $row['user'], $row['date']];
        }

        return [
            __('Results', 'assetaudit')       => $rows,
            __('Unknown codes', 'assetaudit') => $unknown,
        ];
    }

    /* ------------------------------------------------------------------ */
    /* Formats                                                             */
    /* ------------------------------------------------------------------ */

    /**
     * Neutralise spreadsheet formulas in a CSV cell.
     */
    public static function escapeCsvCell(string $value): string
    {
        return $value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'" . $value : $value;
    }

    /**
     * @param array<string, array<int, array<int, string>>> $sheets
     */
    private static function csvResponse(array $sheets, string $filename): Response
    {
        $handle = fopen('php://temp', 'w+');
        fwrite($handle, "\xEF\xBB\xBF"); // UTF-8 BOM, so spreadsheet apps detect the encoding
        $first = true;
        foreach ($sheets as $title => $rows) {
            if (!$first) {
                // Further sheets (unknown codes) follow after an empty line and their title.
                fputcsv($handle, [], ',', '"', '');
                fputcsv($handle, [self::escapeCsvCell($title)], ',', '"', '');
            }
            foreach ($rows as $row) {
                fputcsv($handle, array_map(static fn($cell) => self::escapeCsvCell((string) $cell), $row), ',', '"', '');
            }
            $first = false;
        }
        rewind($handle);
        $content = stream_get_contents($handle);
        fclose($handle);

        $response = new Response($content);
        $response->headers->set('Content-Type', 'text/csv; charset=UTF-8');
        $response->headers->set('Content-Disposition', HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $filename));
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        return $response;
    }

    /**
     * @param array<string, array<int, array<int, string>>> $sheets
     */
    private static function xlsxResponse(array $sheets, string $filename): Response
    {
        $spreadsheet = new Spreadsheet();
        $spreadsheet->removeSheetByIndex(0);
        foreach ($sheets as $title => $rows) {
            $sheet = $spreadsheet->createSheet();
            // Sheet titles: at most 31 characters, none of : \ / ? * [ ]
            $sheet->setTitle(mb_substr(str_replace([':', '\\', '/', '?', '*', '[', ']'], ' ', $title), 0, 31));
            foreach ($rows as $r => $row) {
                foreach (array_values($row) as $c => $cell) {
                    $sheet->setCellValueExplicit([$c + 1, $r + 1], (string) $cell, DataType::TYPE_STRING);
                }
            }
            $sheet->getStyle([1, 1, max(1, count($rows[0] ?? [])), 1])->getFont()->setBold(true);
            $sheet->freezePane('A2');
        }
        $spreadsheet->setActiveSheetIndex(0);

        $path = GLPI_TMP_DIR . '/assetaudit_' . bin2hex(random_bytes(8)) . '.xlsx';
        (new Xlsx($spreadsheet))->save($path);
        $spreadsheet->disconnectWorksheets();

        $response = new BinaryFileResponse($path);
        $response->deleteFileAfterSend(true);
        $response->headers->set('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $response->setContentDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $filename);
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        return $response;
    }
}
