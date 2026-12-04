<?php

namespace Bitrix\Timeclock;

use DateTimeImmutable;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use Throwable;

/**
 * Parses the ACS "All cardholders passes" export (.xls / .xlsx).
 */
class AcsParser
{
    /**
     * @return array{events:array<int,array<string,string>>,begin:?string,end:?string,errors:array<int,string>}
     */
    public function parse(string $path): array
    {
        $reader = IOFactory::createReaderForFile($path);
        $reader->setReadDataOnly(true);
        $spreadsheet = $reader->load($path);
        $rows = $spreadsheet->getActiveSheet()->toArray(null, true, true, false);

        $layout = $this->detectLayout($rows);
        $metadata = $this->readMetadata($rows, $layout['headerRow']);

        $events = [];
        $errors = [];
        $currentDate = null;
        $currentDepartment = null;
        $currentName = null;

        foreach (array_slice($rows, $layout['headerRow'] + 1, null, true) as $index => $row) {
            $dateCell = trim((string) ($row[$layout['date']] ?? ''));
            $departmentCell = trim((string) ($row[$layout['department']] ?? ''));
            $nameCell = trim((string) ($row[$layout['name']] ?? ''));
            $timeCell = trim((string) ($row[$layout['time']] ?? ''));
            $doorCell = trim((string) ($row[$layout['door']] ?? ''));
            $directionCell = mb_strtolower(trim((string) ($row[$layout['direction']] ?? '')));

            if ($dateCell !== '') {
                $parsedDate = $this->parseDate($dateCell);
                if ($parsedDate === null) {
                    $errors[] = 'Rândul '.($index + 1).': data invalidă „'.$dateCell.'”.';
                } else {
                    $currentDate = $parsedDate;
                }
            }

            if ($departmentCell !== '') {
                $currentDepartment = $this->normalizeWhitespace($departmentCell);
            }

            if ($nameCell !== '') {
                $currentName = $this->normalizeWhitespace($nameCell);
            }

            if ($timeCell === '' && $directionCell === '') {
                continue;
            }

            if (in_array($timeCell, ['time', 'ora'], true) || in_array($directionCell, ['direction', 'direcție', 'directie'], true)) {
                continue;
            }

            if ($timeCell === '' || $directionCell === '' || $currentName === null || $currentDate === null) {
                $errors[] = 'Rândul '.($index + 1).': date, oră, direcție sau nume lipsă.';
                continue;
            }

            $time = $this->parseTime($timeCell);
            $direction = match ($directionCell) {
                'inside', 'in', 'entry', 'intrare' => 'in',
                'outside', 'out', 'exit', 'ieșire', 'iesire' => 'out',
                default => null,
            };

            if ($time === null || $direction === null) {
                $errors[] = 'Rândul '.($index + 1).': oră sau direcție invalidă ('.$timeCell.' / '.$directionCell.').';
                continue;
            }

            $events[] = [
                'card_holder_name' => $currentName,
                'acs_department' => (string) $currentDepartment,
                'date' => $currentDate,
                'time' => $time,
                'door' => $doorCell,
                'direction' => $direction,
            ];
        }

        return [
            'events' => $events,
            'begin' => $metadata['begin'],
            'end' => $metadata['end'],
            'errors' => $errors,
        ];
    }

    /**
     * @return array{headerRow:int,date:int,department:int,name:int,time:int,door:int,direction:int}
     */
    private function detectLayout(array $rows): array
    {
        $layout = [
            'headerRow' => 6,
            'date' => 0,
            'department' => 1,
            'name' => 2,
            'time' => 4,
            'door' => 5,
            'direction' => 6,
        ];

        foreach ($rows as $index => $row) {
            if ($index > 30) {
                break;
            }

            $cells = array_map(static fn ($value) => mb_strtolower(trim((string) $value)), $row);

            $dateIndex = array_search('date', $cells, true);
            if ($dateIndex === false) {
                $dateIndex = array_search('data', $cells, true);
            }

            if ($dateIndex !== false) {
                $layout['headerRow'] = (int) $index;
                $layout['date'] = (int) $dateIndex;
                $layout['department'] = $this->findColumn($cells, ['department', 'departament'], 1);
                $layout['name'] = $this->findColumn($cells, ['full name', 'name', 'nume'], 2);

                $next = $rows[$index + 1] ?? [];
                $nextCells = array_map(static fn ($value) => mb_strtolower(trim((string) $value)), $next);
                $layout['time'] = $this->findColumn($nextCells, ['time', 'ora'], 4);
                $layout['door'] = $this->findColumn($nextCells, ['door', 'ușă', 'ușa', 'usa'], 5);
                $layout['direction'] = $this->findColumn($nextCells, ['direction', 'direcție', 'directie'], 6);

                break;
            }
        }

        return $layout;
    }

    /**
     * @param  array<int,string>  $cells
     * @param  array<int,string>  $needles
     */
    private function findColumn(array $cells, array $needles, int $fallback): int
    {
        foreach ($cells as $index => $value) {
            foreach ($needles as $needle) {
                if ($value === $needle || str_contains($value, $needle)) {
                    return (int) $index;
                }
            }
        }

        return $fallback;
    }

    /**
     * @return array{begin:?string,end:?string}
     */
    private function readMetadata(array $rows, int $headerRow): array
    {
        $begin = null;
        $end = null;

        foreach (array_slice($rows, 0, $headerRow, true) as $row) {
            foreach ($row as $cellIndex => $cell) {
                $text = mb_strtolower(trim((string) $cell));

                if (str_contains($text, 'begin date')) {
                    $begin = $this->parseDate((string) ($row[$cellIndex + 1] ?? ''));
                }

                if (str_contains($text, 'end date')) {
                    $end = $this->parseDate((string) ($row[$cellIndex + 1] ?? ''));
                }
            }
        }

        return ['begin' => $begin, 'end' => $end];
    }

    private function parseDate(string $value): ?string
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }

        if (is_numeric($value)) {
            try {
                return ExcelDate::excelToDateTimeObject((float) $value)->format('Y-m-d');
            } catch (Throwable) {
                return null;
            }
        }

        foreach (['Y-m-d H:i:s', 'Y-m-d', 'd.m.Y H:i:s', 'd.m.Y', 'd/m/Y', 'm/d/Y'] as $format) {
            $date = DateTimeImmutable::createFromFormat('!'.$format, $value);
            if ($date !== false) {
                return $date->format('Y-m-d');
            }
        }

        $timestamp = strtotime($value);

        return $timestamp === false ? null : date('Y-m-d', $timestamp);
    }

    private function parseTime(string $value): ?string
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }

        if (is_numeric($value)) {
            $minutes = (int) round(((float) $value) * 24 * 60) % (24 * 60);

            return sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
        }

        if (preg_match('/^(\d{1,2}):(\d{2})(?::\d{2})?$/', $value, $matches)) {
            $hours = (int) $matches[1];
            $minutes = (int) $matches[2];
            if ($hours < 24 && $minutes < 60) {
                return sprintf('%02d:%02d', $hours, $minutes);
            }
        }

        $timestamp = strtotime($value);

        return $timestamp === false ? null : date('H:i', $timestamp);
    }

    private function normalizeWhitespace(string $value): string
    {
        return trim(preg_replace('/\s+/u', ' ', $value) ?? $value);
    }
}
