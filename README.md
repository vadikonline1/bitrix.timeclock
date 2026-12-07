# TimeClock ACSM — Bitrix24 On-Prem module

Local Bitrix24 on-premise module for employee attendance based on ACS access-control
exports. Same layout and conventions as `bitrix.inventar`.

- **Module ID:** `bitrix.timeclock`
- **Class:** `bitrix_timeclock` (`install/index.php`)
- **Namespace:** `Bitrix\Timeclock`
- **Tables:** `b_bitrix_timeclock_*`
- **Version:** 1.1.0

## Calculation model (single source of truth)

`ScheduleService` decides the active schedule for every employee-day:

- custom schedule (versioned by `VALID_FROM`/`VALID_TO`) only when the employee has
  `USE_CUSTOM_SCHEDULE = 'Y'`, otherwise the company default (09:00–18:00, 60m break, 8h norm);
- the row valid **on that date** is used, so changing a schedule never rewrites history.

`CalculationEngine` then computes:

| Term | Formula |
|---|---|
| presence | last out − max(first in, schedule start) |
| breaks | recorded gaps above the pause threshold, else the planned unpaid break (never both) |
| effective worked | presence − breaks |
| norm | `required_minutes` = schedule span − unpaid break |
| balance | effective worked − norm |

Status: short hours → *Plecare devreme*; late arrival with full hours → *Întrâziere*;
over norm → *Ore suplimentare*; otherwise *La timp*. Arriving before the shift start is
reported separately and never creates overtime by itself.

## Structure

```
bitrix.timeclock/
├── .description.php
├── include.php                 # globals + Loader::registerAutoLoadClasses
├── admin/
│   ├── menu.php                # Bitrix admin menu
│   └── pages/
│       ├── admin.php           # dashboard + all tabs
│       └── admin.css
├── install/
│   ├── index.php               # CModule installer
│   ├── version.php
│   ├── step.php / unstep.php
│   └── db/install.sql|uninstall.sql
├── lib/
│   ├── EmployeeTable.php ... PermissionTable.php
│   ├── AcsParser.php, CalculationEngine.php, Calculator.php
│   ├── ImportService.php, ReportService.php, NameMatcher.php
│   ├── Permissions.php, Settings.php, Schema.php
│   └── vendor/                 # PhpSpreadsheet + Dompdf
├── public/
│   ├── index.php               # employee + team page
│   ├── _view.php, style.css
│   └── export.php              # XLSX / PDF download
├── options.php
└── tests/run-tests.php
```

The module can live in `/local/modules/bitrix.timeclock` (standard) or
`/bitrix/modules/bitrix.timeclock` (legacy). Admin/public stubs detect the location.

Requirements: **PHP 8.1–8.5** (vendor is built for PHP 8.2+, tested on 8.2.36),
MySQL/MariaDB, extensions `mbstring`, `xml`, `dom`, `zip` (for XLSX export), `gd`
(PhpSpreadsheet).

## Install

1. Copy `bitrix.timeclock` to `/local/modules/bitrix.timeclock`
   (preferred) or upload the archive from **Marketplace → Installed → Upload**.
2. Open **Marketplace / Settings → Modules** and install **TimeClock ACSM**.
   The installer:
   - creates tables `b_bitrix_timeclock_*`;
   - creates a Bitrix group **TimeClock ACSM** (`BITRIX_TIMECLOCK_GROUP`) with module access;
   - writes admin stub `/bitrix/admin/bitrix_timeclock_admin.php`;
   - writes public stubs `/timeclock/index.php` and `/timeclock/export.php`;
   - registers default options.
3. Add a link to **/timeclock/** in the public site menu.
4. Open **Services → TimeClock ACSM** in the admin panel.

Deinstall removes the tables, stubs and the `/timeclock/` folder.

## Roles

- **Administrators** (Bitrix admins, group 1): full access.
- **TimeClock group** (created on install) and any group granted rights in
  **Settings → Access by Bitrix groups**: settings access or view-only.
- **Manager:** sees employees from departments where they are head, including
  subdepartments (`CIntranetUtils::GetSubordinateDepts`);
  can approve/reject remote declarations and edit team schedules.
- **Employee:** sees own calendar, declares remote / client visits, exports own month.

## Features

- XLS/XLSX import of the ACS "All cardholders passes" export;
- merged-cell reconstruction, idempotent events, batch history and rollback;
- ACS name ↔ Bitrix user matching with suggestions and conservative auto-match;
- ACS department → Bitrix department mapping;
- per-employee and per-department schedules with validity history;
- sessions calculated per employee/day: first inside, last outside, worked minutes,
  expected minutes, delta, status (on time, late, early leave, overtime, absent,
  incomplete, remote, field visit);
- remote / field-visit declarations with manager approval;
- monthly reports, XLSX and PDF export.

## Calculation rules

- worked = last outside − first inside; breaks stay informative and are not deducted;
- reference = arrival + required minutes (default 9h = 8h work + 1h break);
- late = arrival > start + tolerance;
- early leave = departure < start + required − tolerance;
- remote/field days are not absences;
- schedule resolution: employee → department → global.

## Tests

```bash
php tests/run-tests.php
ACSM_SAMPLE_XLS=/path/to/report.xls php tests/run-tests.php
```

Verified on the supplied sample: **3954 events, 100 card holders, 8 dates, 0 parse errors**.
