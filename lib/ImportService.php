<?php

namespace Bitrix\Timeclock;

use Bitrix\Timeclock\BatchTable;
use Bitrix\Timeclock\EmployeeTable;
use Bitrix\Timeclock\EventTable;
use Bitrix\Main\Application;
use Bitrix\Main\UserTable;
use Bitrix\Main\Type\DateTime;
use Throwable;

class ImportService
{
    public static ?int $lastBatchId = null;

    private array $departmentCache = [];

    public function __construct(
        private readonly AcsParser $parser = new AcsParser,
        private readonly Calculator $calculator = new Calculator,
    ) {
    }

    /**
     * @return array<string,mixed>
     */
    public function import(string $path, string $fileName, ?int $userId, bool $replace = false): array
    {
        [$fileNameFrom, $fileNameTo] = self::periodFromFileName($fileName);

        $batchId = $this->dbInsert('b_bitrix_timeclock_batch', [
            'UPLOADED_BY' => $userId,
            'FILE_NAME' => $fileName,
            'PERIOD_FROM' => $fileNameFrom,
            'PERIOD_TO' => $fileNameTo,
            'ROWS_IMPORTED' => 0,
            'ROWS_SKIPPED' => 0,
            'ROWS_FAILED' => 0,
            'ERRORS' => json_encode([], JSON_UNESCAPED_UNICODE),
            'CREATED_AT' => date('Y-m-d H:i:s'),
        ]);

        self::$lastBatchId = $batchId;

        try {
            $parsed = $this->parser->parse($path);
        } catch (Throwable $exception) {
            $this->dbUpdate('b_bitrix_timeclock_batch', [
                'ROWS_FAILED' => 1,
                'ERRORS' => json_encode([
                    'Parser: '.$exception->getMessage(),
                    'File: '.$exception->getFile().':'.$exception->getLine(),
                ], JSON_UNESCAPED_UNICODE),
            ], 'ID = '.(int) $batchId);

            throw $exception;
        }

        $events = [];
        foreach ($parsed['events'] as $parsedEvent) {
            $parsedEvent['date'] = VacationService::normalizeDate((string) $parsedEvent['date']);
            if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $parsedEvent['date'])) {
                continue;
            }
            $events[] = $parsedEvent;
        }

        if ($parsed['errors'] !== []) {
            $this->dbUpdate('b_bitrix_timeclock_batch', [
                'ROWS_FAILED' => count($parsed['errors']),
                'ERRORS' => json_encode(array_slice($parsed['errors'], 0, 50), JSON_UNESCAPED_UNICODE),
            ], 'ID = '.(int) $batchId);
        }

        if ($events === []) {
            $this->dbUpdate('b_bitrix_timeclock_batch', [
                'ROWS_FAILED' => max(1, count($parsed['errors'])),
                'ERRORS' => json_encode(array_merge($parsed['errors'], ['Parserul nu a găsit niciun eveniment în fișier.']), JSON_UNESCAPED_UNICODE),
            ], 'ID = '.(int) $batchId);

            return $this->loadBatch($batchId);
        }

        $dates = array_column($events, 'date');
        $periodFrom = min($dates);
        $periodTo = max($dates);

        $employees = [];
        foreach (EmployeeTable::getList([
            'select' => ['ID', 'CARD_HOLDER_NAME', 'ACS_DEPARTMENT', 'DEPARTMENT_ID'],
        ])->fetchAll() as $row) {
            $employees[$row['CARD_HOLDER_NAME']] = $row;
        }

        $employeeIds = [];
        foreach ($events as $event) {
            $name = $event['card_holder_name'];
            if (isset($employees[$name])) {
                $employee = $employees[$name];
                if ($employee['ACS_DEPARTMENT'] !== $event['acs_department'] && $event['acs_department'] !== '') {
                    $this->dbUpdate('b_bitrix_timeclock_employee', ['ACS_DEPARTMENT' => $event['acs_department']], 'ID = '.(int) $employee['ID']);
                    $employees[$name]['ACS_DEPARTMENT'] = $event['acs_department'];
                }
            } else {
                $departmentId = $this->resolveDepartmentId($event['acs_department']);
                $id = $this->dbInsert('b_bitrix_timeclock_employee', [
                    'CARD_HOLDER_NAME' => $name,
                    'ACS_DEPARTMENT' => $event['acs_department'],
                    'DEPARTMENT_ID' => $departmentId,
                    'ACTIVE' => 'Y',
                ]);

                $employees[$name] = [
                    'ID' => $id,
                    'CARD_HOLDER_NAME' => $name,
                    'ACS_DEPARTMENT' => $event['acs_department'],
                    'DEPARTMENT_ID' => $departmentId,
                ];
            }

            $employeeIds[$employees[$name]['ID']] = true;
        }

        $employeeIds = array_map('intval', array_keys($employeeIds));

        try {
            $this->autoMatchAtHundredPercent($employeeIds);
        } catch (Throwable) {
            // User matching must never block the import.
        }

        if ($replace && $employeeIds !== []) {
            // Legacy rows may still hold dd.mm.yyyy, so the period must be matched
            // in PHP after normalization - a SQL BETWEEN would miss them and the
            // "replace" import would then skip every row as a duplicate.
            DateRepair::run();
            $this->deleteRowsInPeriod('b_bitrix_timeclock_event', 'EVENT_DATE', $employeeIds, $periodFrom, $periodTo);
            $this->deleteRowsInPeriod('b_bitrix_timeclock_session', 'SESSION_DATE', $employeeIds, $periodFrom, $periodTo);
        }

        // Compare against existing rows by hand: EVENT_DATE is a string column,
        // so a 'Between' filter must never decide what "already exists" means.
        $existing = [];
        $existingRes = \Bitrix\Main\Application::getConnection()->query(
            'SELECT EMPLOYEE_ID, EVENT_DATE, EVENT_TIME, DOOR, DIRECTION FROM b_bitrix_timeclock_event'
            .' WHERE EMPLOYEE_ID IN ('.implode(',', array_map('intval', $employeeIds)).')'
        );
        while ($existingRow = $existingRes->fetch()) {
            $eventDate = VacationService::normalizeDate((string) $existingRow['EVENT_DATE']);
            if ($eventDate < $periodFrom || $eventDate > $periodTo) {
                continue;
            }
            $existingRow['EVENT_DATE'] = $eventDate;
            $existing[$this->eventKey($existingRow)] = true;
        }

        $rows = [];
        $skipped = 0;

        foreach ($events as $event) {
            $employeeId = (int) $employees[$event['card_holder_name']]['ID'];
            $row = [
                'EMPLOYEE_ID' => $employeeId,
                'EVENT_DATE' => $event['date'],
                'EVENT_TIME' => $event['time'],
                'DOOR' => (string) $event['door'],
                'DIRECTION' => $event['direction'],
            ];

            $key = $this->eventKey($row);
            if (isset($existing[$key])) {
                $skipped++;
                if (count(self::$duplicateExamples) < 8) {
                    self::$duplicateExamples[] = $event['card_holder_name']
                        .' — '.$event['date'].' '.$event['time']
                        .' — '.$event['direction']
                        .($event['door'] !== '' ? ' — '.$event['door'] : '');
                }
                continue;
            }

            $existing[$key] = true;
            $rows[] = $row + [
                'SOURCE' => 'acs_import',
                'IMPORT_BATCH_ID' => $batchId,
            ];
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            $this->dbInsertMany('b_bitrix_timeclock_event', $chunk);
        }

        $errors = $parsed['errors'];

        $actualInserted = (int) \Bitrix\Main\Application::getConnection()->queryScalar(
            'SELECT COUNT(*) FROM b_bitrix_timeclock_event WHERE IMPORT_BATCH_ID = '.(int) $batchId
        );

        if ($actualInserted === 0 && $rows !== []) {
            // Retry without the ID column so the batch id can never sink the whole import.
            $retryRows = array_map(static function (array $row): array {
                unset($row['IMPORT_BATCH_ID']);
                return $row;
            }, $rows);

            foreach (array_chunk($retryRows, 500) as $chunk) {
                $this->dbInsertMany('b_bitrix_timeclock_event', $chunk);
            }

            $actualInserted = (int) \Bitrix\Main\Application::getConnection()->queryScalar(
                'SELECT COUNT(*) FROM b_bitrix_timeclock_event WHERE IMPORT_BATCH_ID = '.(int) $batchId
            );
        }

        if ($actualInserted === 0 && $rows !== []) {
            $errors[] = 'Evenimentele au fost parsate, dar nu au putut fi salvate în baza de date.';
        }

        $this->dbUpdate('b_bitrix_timeclock_batch', [
            'PERIOD_FROM' => $periodFrom,
            'PERIOD_TO' => $periodTo,
            'ROWS_IMPORTED' => $actualInserted,
            'ROWS_SKIPPED' => $skipped,
            'ROWS_FAILED' => count($errors),
            'ERRORS' => json_encode(array_slice($errors, 0, 50), JSON_UNESCAPED_UNICODE),
        ], 'ID = '.(int) $batchId);

        $sessionCount = $this->calculator->recalculateRange($periodFrom, $periodTo, $employeeIds);

        try {
            LateNotifier::run($periodFrom, $periodTo);
        } catch (\Throwable) {
            // Notifications must never break an import.
        }

        if ($sessionCount === 0) {
            $errors[] = 'Nu s-au putut calcula sesiuni din evenimentele importate.';
            $this->dbUpdate('b_bitrix_timeclock_batch', [
                'ROWS_FAILED' => count($errors),
                'ERRORS' => json_encode(array_slice($errors, 0, 50), JSON_UNESCAPED_UNICODE),
            ], 'ID = '.(int) $batchId);
        }

        $batch = $this->loadBatch($batchId);
        if ($batch !== null) {
            $batch['DUPLICATE_EXAMPLES'] = self::$duplicateExamples;
        }

        return $batch;
    }

    /**
     * @return array<string,mixed>|null
     */
    public function loadBatch(int $batchId): ?array
    {
        $row = BatchTable::getList([
            'filter' => ['=ID' => $batchId],
            'limit' => 1,
        ])->fetch();

        return $row ?: null;
    }

    public function deleteBatch(int $batchId): void
    {
        $batch = $this->loadBatch($batchId);
        if (! $batch) {
            return;
        }

        EventTable::getList([
            'select' => ['ID'],
            'filter' => ['=IMPORT_BATCH_ID' => $batchId],
        ]);

        $connection = Application::getConnection();
        $connection->queryExecute('DELETE FROM b_bitrix_timeclock_event WHERE IMPORT_BATCH_ID = '.(int) $batchId);
        BatchTable::delete($batchId);

        if (! empty($batch['PERIOD_FROM']) && ! empty($batch['PERIOD_TO'])) {
            $this->calculator->recalculateRange(
                VacationService::normalizeDate((string) $batch['PERIOD_FROM']),
                VacationService::normalizeDate((string) $batch['PERIOD_TO'])
            );
        }
    }

    /**
     * Extracts "23.11 - 30.11" from a file name. Year defaults to the current year.
     *
     * @return array{0:?string,1:?string}
     */
    public static function periodFromFileName(string $fileName): array
    {
        if (! preg_match('/(\d{1,2})[.\/](\d{1,2})\s*[-–—]\s*(\d{1,2})[.\/](\d{1,2})(?:[.\/](\d{4}))?/u', $fileName, $matches)) {
            return [null, null];
        }

        $startDay = (int) $matches[1];
        $startMonth = (int) $matches[2];
        $endDay = (int) $matches[3];
        $endMonth = (int) $matches[4];
        $year = ! empty($matches[5]) ? (int) $matches[5] : (int) date('Y');

        if (! checkdate($startMonth, $startDay, $year) || ! checkdate($endMonth, $endDay, $year)) {
            return [null, null];
        }

        $endYear = $endMonth < $startMonth ? $year + 1 : $year;

        return [
            sprintf('%04d-%02d-%02d', $year, $startMonth, $startDay),
            sprintf('%04d-%02d-%02d', $endYear, $endMonth, $endDay),
        ];
    }

    /**
     * @param  array<int, int>  $employeeIds
     */
    private function deleteRowsInPeriod(string $table, string $dateColumn, array $employeeIds, string $from, string $to): void
    {
        $connection = \Bitrix\Main\Application::getConnection();
        $res = $connection->query(
            'SELECT ID, '.$dateColumn.' FROM '.$table
            .' WHERE EMPLOYEE_ID IN ('.implode(',', array_map('intval', $employeeIds)).')'
        );

        $deleteIds = [];
        while ($row = $res->fetch()) {
            $date = VacationService::normalizeDate((string) $row[$dateColumn]);
            if ($date === '' || $date < $from || $date > $to) {
                continue;
            }
            $deleteIds[] = (int) $row['ID'];
        }

        foreach (array_chunk($deleteIds, 500) as $chunk) {
            $connection->queryExecute('DELETE FROM '.$table.' WHERE ID IN ('.implode(',', $chunk).')');
        }
    }

    /** @var array<int,string> */
    public static array $duplicateExamples = [];

    private function eventKey(array $row): string
    {
        return implode('|', [
            (int) $row['EMPLOYEE_ID'],
            VacationService::normalizeDate((string) $row['EVENT_DATE']),
            substr((string) $row['EVENT_TIME'], 0, 5),
            trim(preg_replace('/\s*\(\d+\)\s*$/u', '', (string) ($row['DOOR'] ?? '')) ?? ''),
            $row['DIRECTION'],
        ]);
    }

    /**
     * Assigns users whose normalized full name matches the ACS card holder 100%.
     *
     * @param  array<int>  $employeeIds
     */
    private function autoMatchAtHundredPercent(array $employeeIds): void
    {
        if ($employeeIds === []) {
            return;
        }

        $users = [];
        foreach (UserTable::getList([
            'select' => ['ID', 'NAME', 'LAST_NAME', 'EMAIL'],
            'filter' => ['=ACTIVE' => 'Y'],
        ])->fetchAll() as $user) {
            $name = trim(($user['NAME'] ?? '').' '.($user['LAST_NAME'] ?? ''));
            $users[] = [
                'ID' => (int) $user['ID'],
                'NAME' => $name !== '' ? $name : ('#'.$user['ID']),
                'EMAIL' => (string) ($user['EMAIL'] ?? ''),
            ];
        }

        if ($users === []) {
            return;
        }

        $linked = array_map('intval', array_column(EmployeeTable::getList([
            'select' => ['BITRIX_USER_ID'],
            'filter' => ['!BITRIX_USER_ID' => false],
        ])->fetchAll(), 'BITRIX_USER_ID'));

        $matcher = new NameMatcher;

        $employees = EmployeeTable::getList([
            'select' => ['ID', 'CARD_HOLDER_NAME', 'BITRIX_USER_ID'],
            'filter' => ['@ID' => $employeeIds],
        ])->fetchAll();

        foreach ($employees as $employee) {
            if (! empty($employee['BITRIX_USER_ID'])) {
                continue;
            }

            $suggestions = $matcher->suggestions((string) $employee['CARD_HOLDER_NAME'], $users, 2);
            if ($suggestions === []) {
                continue;
            }

            $best = $suggestions[0];
            $second = $suggestions[1]['score'] ?? 0;

            if ((int) $best['score'] === 100 && $second < 100 && ! in_array((int) $best['user']['ID'], $linked, true)) {
                EmployeeTable::update((int) $employee['ID'], ['BITRIX_USER_ID' => (int) $best['user']['ID']]);
                $linked[] = (int) $best['user']['ID'];
            }
        }
    }

    private function dbInsert(string $table, array $fields): int
    {
        global $DB;

        $columns = [];
        $values = [];
        foreach ($fields as $column => $value) {
            $columns[] = $column;
            $values[] = $value === null ? 'NULL' : "'".$DB->ForSql((string) $value)."'";
        }

        $DB->Query('INSERT INTO '.$table.' ('.implode(', ', $columns).') VALUES ('.implode(', ', $values).')');

        return (int) $DB->LastID();
    }

    private function dbUpdate(string $table, array $fields, string $where): void
    {
        global $DB;

        $set = [];
        foreach ($fields as $column => $value) {
            $set[] = $column.' = '.($value === null ? 'NULL' : "'".$DB->ForSql((string) $value)."'");
        }

        $DB->Query('UPDATE '.$table.' SET '.implode(', ', $set).' WHERE '.$where);
    }

    private function dbInsertMany(string $table, array $rows): void
    {
        global $DB;

        if ($rows === []) {
            return;
        }

        $columns = array_keys($rows[0]);
        $values = [];

        foreach ($rows as $row) {
            $line = [];
            foreach ($columns as $column) {
                $value = $row[$column] ?? null;
                $line[] = $value === null ? 'NULL' : "'".$DB->ForSql((string) $value)."'";
            }
            $values[] = '('.implode(', ', $line).')';
        }

        $sql = 'INSERT INTO '.$table.' ('.implode(', ', $columns).') VALUES '.implode(', ', $values);

        if ($table === 'b_bitrix_timeclock_event') {
            $sql .= ' ON DUPLICATE KEY UPDATE IMPORT_BATCH_ID = VALUES(IMPORT_BATCH_ID), SOURCE = VALUES(SOURCE)';
        }

        $DB->Query($sql);
    }

    private function resolveDepartmentId(string $name): ?int
    {
        if ($name === '') {
            return null;
        }

        if (array_key_exists($name, $this->departmentCache)) {
            return $this->departmentCache[$name];
        }

        try {
            $connection = Application::getConnection();
            $helper = $connection->getSqlHelper();
            $value = $connection->queryScalar(
                'SELECT ID FROM b_intranet_department WHERE UPPER(NAME) = UPPER(\''.$helper->forSql($name).'\') LIMIT 1'
            );

            return $this->departmentCache[$name] = $value ? (int) $value : null;
        } catch (Throwable) {
            return $this->departmentCache[$name] = null;
        }
    }
}
