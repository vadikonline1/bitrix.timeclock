<?php

namespace Bitrix\Timeclock;

use Bitrix\Timeclock\EmployeeTable;
use Bitrix\Timeclock\SessionTable;
use Dompdf\Dompdf;
use Throwable;

class ReportService
{
    /**
     * @return array{rows:array<int,array<string,mixed>>,summary:array<string,int>}
     */
    public function monthData(int $employeeId, string $month): array
    {
        $from = $month.'-01';
        $to = date('Y-m-t', strtotime($from));

        $rows = SessionTable::getList([
            'select' => ['ID', 'EMPLOYEE_ID', 'SESSION_DATE', 'FIRST_IN', 'LAST_OUT', 'WORKED_MINUTES', 'EXPECTED_MINUTES', 'DELTA_MINUTES', 'STATUS', 'EVENTS_COUNT'],
            'filter' => [
                '=EMPLOYEE_ID' => $employeeId,
                '>=SESSION_DATE' => $from,
                '<=SESSION_DATE' => $to,
            ],
            'order' => ['SESSION_DATE' => 'ASC'],
        ])->fetchAll();

        $summary = [
            'worked_minutes' => 0,
            'expected_minutes' => 0,
            'delta_minutes' => 0,
            'late_days' => 0,
            'overtime_days' => 0,
            'absent_days' => 0,
            'remote_days' => 0,
            'field_days' => 0,
            'incomplete_days' => 0,
            'worked_days' => 0,
        ];

        foreach ($rows as $row) {
            $summary['worked_minutes'] += (int) $row['WORKED_MINUTES'];
            $summary['expected_minutes'] += (int) $row['EXPECTED_MINUTES'];
            $summary['delta_minutes'] += (int) $row['DELTA_MINUTES'];

            match ($row['STATUS']) {
                'late' => $summary['late_days']++,
                'overtime' => $summary['overtime_days']++,
                'absent' => $summary['absent_days']++,
                'remote' => $summary['remote_days']++,
                'field_visit' => $summary['field_days']++,
                'incomplete' => $summary['incomplete_days']++,
                default => null,
            };

            if ($row['STATUS'] !== 'absent') {
                $summary['worked_days']++;
            }
        }

        return ['rows' => $rows, 'summary' => $summary];
    }

    public function employee(int $employeeId): ?array
    {
        $row = EmployeeTable::getList([
            'filter' => ['=ID' => $employeeId],
            'limit' => 1,
        ])->fetch();

        return $row ?: null;
    }

    public function xlsx(int $employeeId, string $month): ?string
    {
        $employee = $this->employee($employeeId);
        if (! $employee) {
            return null;
        }

        ['rows' => $rows, 'summary' => $summary] = $this->monthData($employeeId, $month);

        $path = tempnam(sys_get_temp_dir(), 'acsm_csv_');
        $handle = fopen($path, 'wb');
        fwrite($handle, "\xEF\xBB\xBF");

        $L = self::labels();
        fputcsv($handle, [$L['title'], $employee['CARD_HOLDER_NAME']], ';');
        fputcsv($handle, [$L['period'], $month], ';');
        fputcsv($handle, [], ';');
        fputcsv($handle, [$L['date'], $L['in'], $L['out'], $L['worked'], $L['expected'], $L['diff'], $L['status']], ';');

        foreach ($rows as $row) {
            fputcsv($handle, [
                self::normalizeDate((string) $row['SESSION_DATE']),
                substr((string) $row['FIRST_IN'], 0, 5),
                substr((string) $row['LAST_OUT'], 0, 5),
                round(((int) $row['WORKED_MINUTES']) / 60, 2),
                round(((int) $row['EXPECTED_MINUTES']) / 60, 2),
                round(((int) $row['DELTA_MINUTES']) / 60, 2),
                self::localizedStatus($row['STATUS']),
            ], ';');
        }

        fputcsv($handle, [
            $L['total'], '', '',
            round($summary['worked_minutes'] / 60, 2),
            round($summary['expected_minutes'] / 60, 2),
            round($summary['delta_minutes'] / 60, 2),
            '',
        ], ';');

        fclose($handle);

        return $path;
    }

    public function pdf(int $employeeId, string $month): ?string
    {
        $employee = $this->employee($employeeId);
        if (! $employee) {
            return null;
        }

        ['rows' => $rows, 'summary' => $summary] = $this->monthData($employeeId, $month);

        $L = self::labels();
        $html = '<html><head><meta charset="utf-8"><style>
            body{font-family:DejaVu Sans,Arial,sans-serif;font-size:11px;color:#111}
            h1{font-size:17px;margin:0 0 4px}.muted{color:#555}
            table{width:100%;border-collapse:collapse;margin-top:10px}
            th,td{border:1px solid #ccc;padding:4px 5px;text-align:left}
            th{background:#f1f3f6;font-size:10px;text-transform:uppercase}
            .num{text-align:right}
        </style></head><body>';

        $html .= '<h1>'.$L['title'].' — '.htmlspecialchars($employee['CARD_HOLDER_NAME']).'</h1>';
        $html .= '<div class="muted">'.htmlspecialchars((string) $employee['ACS_DEPARTMENT']).' · '.$month.'</div>';
        $html .= '<p><b>Lucrat:</b> '.$this->formatMinutes($summary['worked_minutes'])
            .' &nbsp; <b>Așteptat:</b> '.$this->formatMinutes($summary['expected_minutes'])
            .' &nbsp; <b>Diferență:</b> '.$this->formatSigned($summary['delta_minutes'])
            .' &nbsp; <b>Absențe:</b> '.$summary['absent_days']
            .' &nbsp; <b>Remote:</b> '.$summary['remote_days'].'</p>';

        $html .= '<table><thead><tr><th>'.$L['date'].'</th><th>'.$L['in'].'</th><th>'.$L['out'].'</th><th class="num">'.$L['worked'].'</th><th class="num">'.$L['expected'].'</th><th class="num">'.$L['diff'].'</th><th>'.$L['status'].'</th></tr></thead><tbody>';

        foreach ($rows as $row) {
            $html .= '<tr><td>'.htmlspecialchars(self::normalizeDate((string) $row['SESSION_DATE'])).'</td>'
                .'<td>'.substr((string) $row['FIRST_IN'], 0, 5).'</td>'
                .'<td>'.substr((string) $row['LAST_OUT'], 0, 5).'</td>'
                .'<td class="num">'.$this->formatMinutes((int) $row['WORKED_MINUTES']).'</td>'
                .'<td class="num">'.$this->formatMinutes((int) $row['EXPECTED_MINUTES']).'</td>'
                .'<td class="num">'.$this->formatSigned((int) $row['DELTA_MINUTES']).'</td>'
                .'<td>'.self::localizedStatus($row['STATUS']).'</td></tr>';
        }

        $html .= '</tbody></table><p class="muted">Generat de TimeClock ACSM la '.date('d.m.Y H:i').'.</p></body></html>';

        $dompdf = new Dompdf(['isRemoteEnabled' => false]);
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();

        return $dompdf->output();
    }

    public function teamXlsx(string $month): ?string
    {
        $employees = EmployeeTable::getList([
            'filter' => ['=ACTIVE' => 'Y'],
            'order' => ['CARD_HOLDER_NAME' => 'ASC'],
        ])->fetchAll();

        $path = tempnam(sys_get_temp_dir(), 'acsm_team_csv_');
        $handle = fopen($path, 'wb');
        fwrite($handle, "\xEF\xBB\xBF");

        $L = self::labels();
        fputcsv($handle, [$L['team'], $month], ';');
        fputcsv($handle, [], ';');
        fputcsv($handle, [$L['employee'], $L['department'], $L['worked'], $L['expected'], $L['diff'], $L['absent'], $L['remote'], $L['client'], $L['late']], ';');

        foreach ($employees as $employee) {
            $data = $this->monthData((int) $employee['ID'], $month);
            $summary = $data['summary'];
            fputcsv($handle, [
                $employee['CARD_HOLDER_NAME'],
                $employee['ACS_DEPARTMENT'],
                round($summary['worked_minutes'] / 60, 2),
                round($summary['expected_minutes'] / 60, 2),
                round($summary['delta_minutes'] / 60, 2),
                $summary['absent_days'],
                $summary['remote_days'],
                $summary['field_days'],
                $summary['late_days'],
            ], ';');
        }

        fclose($handle);

        return $path;
    }

    private static function lang(): string
    {
        $lang = defined('LANGUAGE_ID') ? strtolower((string) LANGUAGE_ID) : 'ro';

        return in_array($lang, ['ro', 'ru', 'en'], true) ? $lang : 'ro';
    }

    /**
     * @return array<string,string>
     */
    private static function labels(): array
    {
        return match (self::lang()) {
            'ru' => [
                'title' => 'Табель TimeClock', 'period' => 'Период', 'employee' => 'Сотрудник',
                'date' => 'Дата', 'in' => 'Вход', 'out' => 'Выход', 'worked' => 'Отработано',
                'expected' => 'Планово', 'diff' => 'Отклонение', 'status' => 'Статус', 'total' => 'Итого',
                'department' => 'Отдел ACS', 'absent' => 'Отсутствия', 'remote' => 'Удалённо',
                'client' => 'Клиент', 'late' => 'Опоздания', 'team' => 'Табель команды',
            ],
            'en' => [
                'title' => 'TimeClock timesheet', 'period' => 'Period', 'employee' => 'Employee',
                'date' => 'Date', 'in' => 'In', 'out' => 'Out', 'worked' => 'Worked',
                'expected' => 'Expected', 'diff' => 'Difference', 'status' => 'Status', 'total' => 'Total',
                'department' => 'ACS department', 'absent' => 'Absences', 'remote' => 'Remote',
                'client' => 'Client', 'late' => 'Late', 'team' => 'Team timesheet',
            ],
            default => [
                'title' => 'Pontaj TimeClock', 'period' => 'Perioada', 'employee' => 'Angajat',
                'date' => 'Data', 'in' => 'Intrare', 'out' => 'Ieșire', 'worked' => 'Ore lucrate',
                'expected' => 'Ore așteptate', 'diff' => 'Diferență', 'status' => 'Status', 'total' => 'Total',
                'department' => 'Departament ACS', 'absent' => 'Absențe', 'remote' => 'Remote',
                'client' => 'Client', 'late' => 'Întârzieri', 'team' => 'Pontaj echipă',
            ],
        };
    }

    private static function localizedStatus(string $status): string
    {
        return match (self::lang()) {
            'ru' => match ($status) {
                'on_time' => 'Вовремя', 'late' => 'Опоздание', 'late_recovered' => 'Опоздание + отработано',
                'early_leave' => 'Ранний уход',
                'overtime' => 'Переработка', 'absent' => 'Отсутствие', 'incomplete' => 'Неполный',
                'remote' => 'Удалённо', 'field_visit' => 'Выезд к клиенту', 'vacation' => 'Отпуск', default => $status,
            },
            'en' => match ($status) {
                'on_time' => 'On time', 'late' => 'Late', 'late_recovered' => 'Late + recovered',
                'early_leave' => 'Early leave',
                'overtime' => 'Overtime', 'absent' => 'Absent', 'incomplete' => 'Incomplete',
                'remote' => 'Remote', 'field_visit' => 'Client visit', 'vacation' => 'Vacation', default => $status,
            },
            default => CalculationEngine::statusLabel($status),
        };
    }

    public static function normalizeDate(string $value): string
    {
        $value = trim($value);

        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $value, $matches)) {
            return $matches[1].'-'.$matches[2].'-'.$matches[3];
        }

        if (preg_match('#^(\d{1,2})[./](\d{1,2})[./](\d{4})#', $value, $matches)) {
            return sprintf('%04d-%02d-%02d', (int) $matches[3], (int) $matches[2], (int) $matches[1]);
        }

        $timestamp = strtotime($value);

        return $timestamp === false ? $value : date('Y-m-d', $timestamp);
    }

    public function formatMinutes(int $minutes): string
    {
        $minutes = abs($minutes);

        return sprintf('%dh %02dm', intdiv($minutes, 60), $minutes % 60);
    }

    public function formatSigned(int $minutes): string
    {
        if ($minutes === 0) {
            return '0h 00m';
        }

        return ($minutes > 0 ? '+' : '−').$this->formatMinutes($minutes);
    }

    public static function safeFile(string $name): string
    {
        return preg_replace('/[^a-zA-Z0-9_\-]+/', '-', $name) ?: 'export';
    }

    public function streamFile(string $path, string $downloadName): void
    {
        if (! is_file($path)) {
            return;
        }

        $extension = strtolower(pathinfo($downloadName, PATHINFO_EXTENSION));
        $contentType = match ($extension) {
            'csv' => 'text/csv; charset=UTF-8',
            'xls' => 'application/vnd.ms-excel; charset=UTF-8',
            'pdf' => 'application/pdf',
            default => 'application/octet-stream',
        };

        header('Content-Type: '.$contentType);
        header('Content-Disposition: attachment; filename="'.$downloadName.'"');
        header('Content-Length: '.filesize($path));
        readfile($path);
        @unlink($path);
    }

    public static function outputPdf(string $content, string $downloadName): void
    {
        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="'.$downloadName.'"');
        header('Content-Length: '.strlen($content));
        echo $content;

        return;
    }

    public static function tryDelete(string $path): void
    {
        try {
            @unlink($path);
        } catch (Throwable) {
        }
    }
}
