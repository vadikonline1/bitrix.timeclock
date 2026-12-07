<?php

use Bitrix\Timeclock\CalculationEngine;
use Bitrix\Timeclock\ReportService;



$result = $result ?? [];
$page = $APPLICATION->GetCurPage();
$tab = $result['TAB'];
$view = $result['VIEW'] ?? 'table';
$month = $result['MONTH'];
$query = $_GET;
unset($query['export'], $query['employee_id']);

$link = static function (array $overrides = []) use ($page, $query): string {
    return $page.'?'.http_build_query(array_merge($query, $overrides));
};

$currentMonth = date('Y-m');
$isFutureMonth = $month > $currentMonth;
$canGoNext = $month < $currentMonth;

$fmt = static fn (int $minutes): string => sprintf('%dh %02dm', intdiv(abs($minutes), 60), abs($minutes) % 60);
// Difference shown as a colored arrow: ↑ green for extra time, ↓ red for missing time.
$fmtSigned = static function (int $minutes): string {
    $absolute = abs($minutes);
    $label = sprintf('%dh %02dm', intdiv($absolute, 60), $absolute % 60);

    if ($minutes === 0) {
        return '0h 00m';
    }

    $color = $minutes > 0 ? '#12805c' : '#c53030';
    $arrow = $minutes > 0 ? '↑' : '↓';

    return '<span style="color:'.$color.';font-weight:600;white-space:nowrap">'.$arrow.' '.$label.'</span>';
};
$statusClass = static fn (string $status): string => match ($status) {
    'on_time' => 'green', 'late' => 'amber', 'late_recovered' => 'amber', 'early_leave' => 'orange', 'overtime' => 'blue',
    'absent' => 'red', 'incomplete' => 'gray', 'remote' => 'violet', 'field_visit' => 'teal', 'vacation' => 'pink', default => 'gray',
};
?>
<div class="tcp">
    <div class="tcp-head">
        <div>
            <h1>TimeClock ACSM</h1>
            <p><?= htmlspecialchars((string) ($result['EMPLOYEE']['CARD_HOLDER_NAME'] ?? 'Evidența prezenței')) ?></p>
        </div>
        <div class="tcp-tabs">
            <a href="<?= htmlspecialchars($link(['tab' => 'my'])) ?>" class="<?= $tab === 'my' ? 'active' : '' ?>">Pontajul meu</a>
            <?php if ($result['CAN_TEAM']): ?>
                <a href="<?= htmlspecialchars($link(['tab' => 'team'])) ?>" class="<?= $tab === 'team' ? 'active' : '' ?>">Echipa</a>
            <?php endif; ?>
            <?php if ($result['CAN_SETTINGS']): ?>
                <a href="/bitrix/admin/bitrix_timeclock_admin.php?lang=<?= LANGUAGE_ID ?>">Administrare</a>
            <?php endif; ?>
        </div>
    </div>

    <?php foreach ($result['MESSAGES'] as $message): ?>
        <div class="tcp-alert ok"><?= htmlspecialchars($message) ?></div>
    <?php endforeach; ?>
    <?php foreach ($result['ERRORS'] as $error): ?>
        <div class="tcp-alert err"><?= htmlspecialchars($error) ?></div>
    <?php endforeach; ?>

    <?php if ($tab === 'my'): ?>
        <?php if (! $result['EMPLOYEE']): ?>
            <div class="tcp-card">
                <h2>Cont neasociat</h2>
                <p>Contul dumneavoastră nu este încă asociat cu un nume din exportul ACS. Contactați administratorul pentru potrivirea în secțiunea <b>Administrare → Potrivire angajați</b>.</p>
            </div>
        <?php else: ?>
            <?php $my = $result['MY']; $summary = $my['summary']; ?>
            <div class="tcp-toolbar">
                <div class="tcp-monthnav">
                    <a class="tcp-btn" href="<?= htmlspecialchars($link(['month' => $result['PREV_MONTH']])) ?>">←</a>
                    <span><?= htmlspecialchars($result['MONTH_LABEL']) ?></span>
                    <?php if ($canGoNext): ?>
                        <a class="tcp-btn" href="<?= htmlspecialchars($link(['month' => $result['NEXT_MONTH']])) ?>">→</a>
                    <?php else: ?>
                        <span class="tcp-btn" style="opacity:.4;cursor:default;">→</span>
                    <?php endif; ?>
                </div>
                <div class="tcp-actions">
                    <a class="tcp-btn <?= $view === 'table' ? 'primary' : '' ?>" href="<?= htmlspecialchars($link(['view' => 'table'])) ?>">Tabel</a>
                    <a class="tcp-btn <?= $view === 'calendar' ? 'primary' : '' ?>" href="<?= htmlspecialchars($link(['view' => 'calendar'])) ?>">Calendar</a>
                    <a class="tcp-btn" href="/timeclock/export.php?employee_id=<?= (int) $result['EMPLOYEE']['ID'] ?>&month=<?= htmlspecialchars($month) ?>&export=xlsx">Export CSV</a>
                    <a class="tcp-btn" href="/timeclock/export.php?employee_id=<?= (int) $result['EMPLOYEE']['ID'] ?>&month=<?= htmlspecialchars($month) ?>&export=pdf">Export PDF</a>
                </div>
            </div>

            <?php if ($isFutureMonth): ?>
                <div class="tcp-alert" style="margin-bottom:12px;">
                    <?= htmlspecialchars($result['MONTH_LABEL']) ?> este o lună viitoare — pontajul se calculează doar până la ziua curentă.
                </div>
            <?php endif; ?>
            <div class="tcp-stats">
                <div class="tcp-stat"><div class="lbl">Ore lucrate</div><div class="val"><?= $fmt($summary['worked']) ?></div><div class="hint">din <?= $fmt($summary['expected']) ?></div></div>
                <div class="tcp-stat <?= $summary['delta'] >= 0 ? 'good' : 'bad' ?>"><div class="lbl">Diferență</div><div class="val"><?= $fmtSigned($summary['delta']) ?></div><div class="hint">față de orar</div></div>
                <div class="tcp-stat"><div class="lbl">Întârzieri</div><div class="val"><?= (int) $summary['late'] ?></div></div>
                <div class="tcp-stat"><div class="lbl">Absențe</div><div class="val"><?= (int) $summary['absent'] ?></div></div>
                <div class="tcp-stat"><div class="lbl">Remote / client</div><div class="val"><?= (int) $summary['remote'] ?> / <?= (int) $summary['field'] ?></div></div>
            </div>

            <div class="tcp-card" style="<?= $view === 'table' ? 'display:none' : '' ?>">
                <div class="tcp-legend">
                    <span class="tcp-badge green">La timp</span><span class="tcp-badge amber">Întârziere</span>
                    <span class="tcp-badge orange">Plecare devreme</span><span class="tcp-badge blue">Suplimentar</span>
                    <span class="tcp-badge red">Absent</span><span class="tcp-badge gray">Incomplet</span>
                    <span class="tcp-badge violet">Remote</span><span class="tcp-badge teal">Client</span><span class="tcp-badge pink">Concediu</span>
                </div>
                <div class="tcp-calendar">
                    <?php foreach (['Luni', 'Marți', 'Miercuri', 'Joi', 'Vineri', 'Sâmbătă', 'Duminică'] as $dow): ?>
                        <div class="dow"><?= $dow ?></div>
                    <?php endforeach; ?>

                    <?php foreach ($my['weeks'] as $week): ?>
                        <?php foreach ($week as $day): ?>
                            <?php
                            $session = $day['session'];
                            $status = $session['STATUS'] ?? null;
                            ?>
                            <div class="tcp-day <?= $day['in_month'] ? '' : 'out' ?>">
                                <?php if ($status): ?><span class="bar" style="background:<?= CalculationEngine::statusColor($status) ?>"></span><?php endif; ?>
                                <div class="dn"><?= $day['day'] !== null ? (int) $day['day'] : '' ?></div>
                                <?php if ($session): ?>
                                    <div class="tm"><?= htmlspecialchars(substr((string) $session['FIRST_IN'], 0, 5) ?: '—') ?> → <?= htmlspecialchars(substr((string) $session['LAST_OUT'], 0, 5) ?: '—') ?></div>
                                    <div class="tot"><?= $fmt((int) $session['WORKED_MINUTES']) ?></div>
                                    <div><span class="tcp-badge <?= $statusClass($status) ?>"><?= htmlspecialchars(CalculationEngine::statusLabel($status)) ?></span></div>
                                <?php endif; ?>
                                <?php if (! empty($day['events'])): ?>
                                    <details>
                                        <summary><?= count($day['events']) ?> treceri</summary>
                                        <ul class="ev">
                                            <?php foreach ($day['events'] as $event): ?>
                                                <li><?= htmlspecialchars(substr((string) $event['EVENT_TIME'], 0, 5)) ?> · <?= $event['DIRECTION'] === 'in' ? 'IN' : 'OUT' ?> · <?= htmlspecialchars((string) $event['DOOR']) ?></li>
                                            <?php endforeach; ?>
                                        </ul>
                                    </details>
                                <?php endif; ?>
                                <?php foreach ($day['remotes'] as $remote): ?>
                                    <div><span class="tcp-badge <?= $remote['STATUS'] === 'approved' ? 'green' : ($remote['STATUS'] === 'rejected' ? 'red' : 'amber') ?>"><?= $remote['TYPE'] === 'remote' ? 'Remote' : 'Client' ?></span></div>
                                <?php endforeach; ?>
                            </div>
                        <?php endforeach; ?>
                    <?php endforeach; ?>
                </div>
            </div>

            <?php
            $allRemotes = [];
            foreach ($my['remotes'] as $items) {
                foreach ($items as $item) {
                    $allRemotes[] = $item;
                }
            }
            usort($allRemotes, static fn (array $a, array $b) => strcmp($b['REMOTE_DATE'], $a['REMOTE_DATE']));
            ?>

            <div class="tcp-toolbar" style="justify-content:flex-start;">
                <div class="tcp-actions">
                    <button class="tcp-btn primary" type="button" onclick="document.getElementById('remoteDialog').showModal()">+ Declară remote / deplasare</button>
                </div>
            </div>

            <dialog id="remoteDialog" class="tcp-dialog">
                <form method="post" class="tcp-form">
                    <?= bitrix_sessid_post() ?>
                    <input type="hidden" name="tcp_action" value="remote_save">
                    <div class="tcp-dialog-head">
                        <h2>Declară remote / deplasare</h2>
                        <button class="tcp-dialog-close" type="button" onclick="document.getElementById('remoteDialog').close()">&times;</button>
                    </div>
                    <p class="tcp-muted">Declarația apare managerului pentru confirmare. Zilele declarate nu sunt marcate ca absență.</p>
                    <div class="tcp-formrow">
                        <label>Data<input type="date" name="date" value="<?= date('Y-m-d') ?>" required></label>
                        <label>Tip
                            <select name="type">
                                <option value="remote">Lucru remote</option>
                                <option value="field_visit">Deplasare la client</option>
                            </select>
                        </label>
                    </div>
                    <label>Client<input type="text" name="client_name" placeholder="Denumirea companiei" required></label>
                    <label>Comentariu<textarea name="comment" rows="2"></textarea></label>
                    <button class="tcp-btn primary" type="submit">Trimite declarația</button>
                </form>
            </dialog>

            <?php if ($allRemotes !== []): ?>
            <div class="tcp-card">
                <h2>Declarațiile mele (<?= count($allRemotes) ?>)</h2>
                <div class="tcp-tablewrap">
                    <table class="tcp-table">
                        <thead><tr><th>Data</th><th>Tip</th><th>Client / comentariu</th><th>Status</th><th>Acțiuni</th></tr></thead>
                        <tbody>
                        <?php foreach ($allRemotes as $entry): ?>
                            <?php $editable = $entry['STATUS'] === 'pending'; ?>
                            <tr>
                                <td><?= htmlspecialchars(date('d.m.Y', strtotime(ReportService::normalizeDate((string) $entry['REMOTE_DATE'])))) ?></td>
                                <td><?= $entry['TYPE'] === 'remote' ? 'Remote' : 'Deplasare client' ?></td>
                                <td>
                                    <?php if ($entry['CLIENT_NAME']): ?><?= htmlspecialchars($entry['CLIENT_NAME']) ?><?php endif; ?>
                                    <?php if ($entry['COMMENT']): ?><div class="tcp-muted"><?= htmlspecialchars($entry['COMMENT']) ?></div><?php endif; ?>
                                </td>
                                <td><span class="tcp-badge <?= $entry['STATUS'] === 'approved' ? 'green' : ($entry['STATUS'] === 'rejected' ? 'red' : 'amber') ?>"><?= $entry['STATUS'] === 'approved' ? 'Aprobat' : ($entry['STATUS'] === 'rejected' ? 'Respins' : 'În așteptare') ?></span></td>
                                <td class="tcp-row">
                                    <?php if ($editable): ?>
                                        <button class="tcp-btn sm" type="button" onclick="var r=document.getElementById('remote-edit-<?= (int) $entry['ID'] ?>'); r.style.display = r.style.display === 'none' ? '' : 'none';">Editează</button>
                                        <form method="post" onsubmit="return confirm('Ștergeți declarația?')">
                                            <?= bitrix_sessid_post() ?>
                                            <input type="hidden" name="tcp_action" value="remote_delete">
                                            <input type="hidden" name="id" value="<?= (int) $entry['ID'] ?>">
                                            <button class="tcp-btn danger sm" type="submit">Șterge</button>
                                        </form>
                                    <?php else: ?>
                                        <span class="tcp-muted">—</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <?php if ($editable): ?>
                            <tr id="remote-edit-<?= (int) $entry['ID'] ?>" style="display:none;">
                                <td colspan="5">
                                    <form method="post" class="tcp-form" style="max-width:560px;">
                                        <?= bitrix_sessid_post() ?>
                                        <input type="hidden" name="tcp_action" value="remote_update">
                                        <input type="hidden" name="id" value="<?= (int) $entry['ID'] ?>">
                                        <div class="tcp-formrow">
                                            <label>Data<input type="date" name="date" value="<?= htmlspecialchars(ReportService::normalizeDate((string) $entry['REMOTE_DATE'])) ?>" required></label>
                                            <label>Tip
                                                <select name="type">
                                                    <option value="remote" <?= $entry['TYPE'] === 'remote' ? 'selected' : '' ?>>Lucru remote</option>
                                                    <option value="field_visit" <?= $entry['TYPE'] === 'field_visit' ? 'selected' : '' ?>>Deplasare la client</option>
                                                </select>
                                            </label>
                                        </div>
                                        <label>Client<input type="text" name="client_name" value="<?= htmlspecialchars((string) ($entry['CLIENT_NAME'] ?? '')) ?>" required></label>
                                        <label>Comentariu<textarea name="comment" rows="2"><?= htmlspecialchars((string) ($entry['COMMENT'] ?? '')) ?></textarea></label>
                                        <div class="tcp-row">
                                            <button class="tcp-btn primary sm" type="submit">Salvează</button>
                                        </div>
                                    </form>
                                </td>
                            </tr>
                            <?php endif; ?>
                        <?php endforeach; ?>
                        <?php if ($allRemotes === []): ?>
                            <tr><td colspan="5" class="tcp-empty">Nu există declarații.</td></tr>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <?php endif; ?>

            <div class="tcp-card" style="<?= $view === 'calendar' ? 'display:none' : '' ?>">
                <h2>Detaliul zilelor</h2>
                <div class="tcp-tablewrap">
                    <table class="tcp-table">
                        <thead><tr><th>Data</th><th>Intrare</th><th>Ieșire</th><th class="num">Lucrat</th><th class="num">Așteptat</th><th class="num">Diferență</th><th>Status</th></tr></thead>
                        <tbody>
                        <?php foreach ($my['sessions'] as $date => $session): ?>
                            <tr>
                                <td><?= htmlspecialchars(date('d.m.Y', strtotime($date))) ?></td>
                                <td><?= htmlspecialchars(substr((string) $session['FIRST_IN'], 0, 5) ?: '—') ?></td>
                                <td><?= htmlspecialchars(substr((string) $session['LAST_OUT'], 0, 5) ?: '—') ?></td>
                                <td class="num"><?= $fmt((int) $session['WORKED_MINUTES']) ?></td>
                                <td class="num"><?= $fmt((int) $session['EXPECTED_MINUTES']) ?></td>
                                <td class="num"><?= $fmtSigned((int) $session['DELTA_MINUTES']) ?></td>
                                <td><span class="tcp-badge <?= $statusClass($session['STATUS']) ?>"><?= htmlspecialchars(CalculationEngine::statusLabel($session['STATUS'])) ?></span>
                                    <?php if (tc_is_system_exit($session, $my['events'][$date] ?? [])): ?><span class="tcp-muted">Sistem exit</span><?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if ($my['sessions'] === []): ?>
                            <tr><td colspan="7" class="tcp-empty">Nu există date. Administratorul trebuie să importe exportul ACS.</td></tr>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        <?php endif; ?>

    <?php elseif ($tab === 'team'): ?>
        <?php $team = $result['TEAM']; ?>
        <div class="tcp-toolbar">
            <form method="get" class="tcp-inline">
                <input type="hidden" name="tab" value="team">
                <input type="hidden" name="month" value="<?= htmlspecialchars($month) ?>">
                <select name="employee_id" onchange="this.form.submit()">
                    <?php foreach ($team['employees'] as $employee): ?>
                        <option value="<?= (int) $employee['ID'] ?>" <?= (int) $team['selectedId'] === (int) $employee['ID'] ? 'selected' : '' ?>>
                            <?= htmlspecialchars($employee['CARD_HOLDER_NAME']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </form>
            <div class="tcp-monthnav">
                <a class="tcp-btn" href="<?= htmlspecialchars($link(['tab' => 'team', 'month' => $result['PREV_MONTH'], 'employee_id' => $team['selectedId']])) ?>">←</a>
                <span><?= htmlspecialchars($result['MONTH_LABEL']) ?></span>
                <?php if ($canGoNext): ?>
                    <a class="tcp-btn" href="<?= htmlspecialchars($link(['tab' => 'team', 'month' => $result['NEXT_MONTH'], 'employee_id' => $team['selectedId']])) ?>">→</a>
                <?php else: ?>
                    <span class="tcp-btn" style="opacity:.4;cursor:default;">→</span>
                <?php endif; ?>
            </div>
        </div>

        <?php if ($team['pending'] !== []): ?>
            <div class="tcp-card">
                <h2>Declarații în așteptare (<?= count($team['pending']) ?>)</h2>
                <div class="tcp-tablewrap">
                    <table class="tcp-table">
                        <thead><tr><th>Angajat</th><th>Data</th><th>Tip</th><th>Client / comentariu</th><th>Acțiuni</th></tr></thead>
                        <tbody>
                        <?php foreach ($team['pending'] as $entry): ?>
                            <tr>
                                <td><?= htmlspecialchars($team['employeeNames'][(int) $entry['EMPLOYEE_ID']] ?? '#'.$entry['EMPLOYEE_ID']) ?></td>
                                <td><?= htmlspecialchars($entry['REMOTE_DATE']) ?></td>
                                <td><?= $entry['TYPE'] === 'remote' ? 'Remote' : 'Deplasare client' ?></td>
                                <td class="tcp-muted"><?= htmlspecialchars((string) $entry['CLIENT_NAME']) ?> <?= htmlspecialchars((string) $entry['COMMENT']) ?></td>
                                <td class="tcp-row">
                                    <?php if ($result['CAN_APPROVE']): ?>
                                        <form method="post">
                                            <?= bitrix_sessid_post() ?>
                                            <input type="hidden" name="tcp_action" value="remote_decide">
                                            <input type="hidden" name="id" value="<?= (int) $entry['ID'] ?>">
                                            <input type="hidden" name="decision" value="approved">
                                            <button class="tcp-btn success sm" type="submit">Aprobă</button>
                                        </form>
                                        <form method="post">
                                            <?= bitrix_sessid_post() ?>
                                            <input type="hidden" name="tcp_action" value="remote_decide">
                                            <input type="hidden" name="id" value="<?= (int) $entry['ID'] ?>">
                                            <input type="hidden" name="decision" value="rejected">
                                            <button class="tcp-btn danger sm" type="submit">Respinge</button>
                                        </form>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        <?php endif; ?>

        <?php if (! $team['selected'] || ! $team['month']): ?>
            <div class="tcp-card"><div class="tcp-empty">Nu aveți angajați în departamentele pe care le gestionați.</div></div>
        <?php else: ?>
            <?php $tm = $team['month']; $summary = $tm['summary']; ?>
            <?php if ($isFutureMonth): ?>
                <div class="tcp-alert" style="margin-bottom:12px;">
                    <?= htmlspecialchars($result['MONTH_LABEL']) ?> este o lună viitoare — pontajul se calculează doar până la ziua curentă.
                </div>
            <?php elseif ((int) $summary['worked'] === 0 && (int) $summary['expected'] === 0): ?>
                <div class="tcp-alert err" style="margin-bottom:12px;">
                    Nu există pontaj calculat pentru <?= htmlspecialchars($result['MONTH_LABEL']) ?> — niciun eveniment ACS importat pentru această lună.
                    Importați exportul ACS pentru perioada respectivă (Administrare → Import), apoi apăsați <b>Recalculează tot pontajul</b>.
                </div>
            <?php endif; ?>
            <div class="tcp-stats">
                <div class="tcp-stat"><div class="lbl">Ore lucrate</div><div class="val"><?= $fmt($summary['worked']) ?></div><div class="hint">din <?= $fmt($summary['expected']) ?></div></div>
                <div class="tcp-stat <?= $summary['delta'] >= 0 ? 'good' : 'bad' ?>"><div class="lbl">Diferență</div><div class="val"><?= $fmtSigned($summary['delta']) ?></div></div>
                <div class="tcp-stat"><div class="lbl">Întârzieri</div><div class="val"><?= (int) $summary['late'] ?></div></div>
                <div class="tcp-stat"><div class="lbl">Absențe</div><div class="val"><?= (int) $summary['absent'] ?></div></div>
                <div class="tcp-stat"><div class="lbl">Remote / client</div><div class="val"><?= (int) $summary['remote'] ?> / <?= (int) $summary['field'] ?></div></div>
            </div>

            <div class="tcp-card">
                <div class="tcp-row" style="justify-content:space-between;">
                    <h2><?= htmlspecialchars($team['selected']['CARD_HOLDER_NAME']) ?> · <?= htmlspecialchars((string) $team['selected']['ACS_DEPARTMENT']) ?></h2>
                    <div class="tcp-actions">
                        <a class="tcp-btn" href="/timeclock/export.php?employee_id=<?= (int) $team['selectedId'] ?>&month=<?= htmlspecialchars($month) ?>&export=xlsx">CSV</a>
                        <a class="tcp-btn" href="/timeclock/export.php?employee_id=<?= (int) $team['selectedId'] ?>&month=<?= htmlspecialchars($month) ?>&export=pdf">PDF</a>
                    </div>
                </div>
                <div class="tcp-tablewrap">
                    <table class="tcp-table">
                        <thead><tr><th>Data</th><th>Intrare</th><th>Ieșire</th><th class="num">Lucrat</th><th class="num">Așteptat</th><th class="num">Diferență</th><th>Status</th><th>Evenimente</th></tr></thead>
                        <tbody>
                        <?php foreach ($tm['sessions'] as $date => $session): ?>
                            <tr>
                                <td><?= htmlspecialchars(date('d.m.Y', strtotime($date))) ?></td>
                                <td><?= htmlspecialchars(substr((string) $session['FIRST_IN'], 0, 5) ?: '—') ?></td>
                                <td><?= htmlspecialchars(substr((string) $session['LAST_OUT'], 0, 5) ?: '—') ?></td>
                                <td class="num"><?= $fmt((int) $session['WORKED_MINUTES']) ?></td>
                                <td class="num"><?= $fmt((int) $session['EXPECTED_MINUTES']) ?></td>
                                <td class="num"><?= $fmtSigned((int) $session['DELTA_MINUTES']) ?></td>
                                <td><span class="tcp-badge <?= $statusClass($session['STATUS']) ?>"><?= htmlspecialchars(CalculationEngine::statusLabel($session['STATUS'])) ?></span></td>
                                <td>
                                    <?php $dayEvents = $tm['events'][$date] ?? []; ?>
                                    <?php if ($dayEvents !== []): ?>
                                        <details><summary class="tcp-muted"><?= count($dayEvents) ?></summary>
                                            <ul class="ev"><?php foreach ($dayEvents as $event): ?><li><?= htmlspecialchars(substr((string) $event['EVENT_TIME'], 0, 5)) ?> · <?= $event['DIRECTION'] === 'in' ? 'IN' : 'OUT' ?> · <?= htmlspecialchars((string) $event['DOOR']) ?></li><?php endforeach; ?></ul>
                                        </details>
                                    <?php else: ?>—<?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if ($tm['sessions'] === []): ?>
                            <tr><td colspan="8" class="tcp-empty">Nu există înregistrări.</td></tr>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <?php if ($team['canEditSelected']): ?>
                <div class="tcp-grid2">
                    <div class="tcp-card">
                        <h2>Orar nou</h2>
                        <form method="post" class="tcp-form">
                            <?= bitrix_sessid_post() ?>
                            <input type="hidden" name="tcp_action" value="schedule_save">
                            <input type="hidden" name="employee_id" value="<?= (int) $team['selectedId'] ?>">
                            <div class="tcp-formrow">
                                <label>Ora start<input type="time" name="start_time" value="09:00" required></label>
                                <label>Ora sfârșit<input type="time" name="end_time" value="18:00" required></label>
                                <label>Pauză (min)<input type="number" name="break_minutes" value="60" min="0" max="240"></label>
                                <label style="display:flex;gap:6px;align-items:center;">Pauză plătită<input type="checkbox" name="break_paid" value="1"></label>
                            </div>
                            <div class="tcp-formrow">
                                <label>Valabil de la<input type="date" name="valid_from" value="<?= date('Y-m-d') ?>" required></label>
                                <label>Valabil până la<input type="date" name="valid_to"></label>
                            </div>
                            <div class="tcp-days">
                                <?php foreach ([1 => 'Luni', 2 => 'Marți', 3 => 'Miercuri', 4 => 'Joi', 5 => 'Vineri', 6 => 'Sâmbătă', 7 => 'Duminică'] as $day => $label): ?>
                                    <label><input type="checkbox" name="work_days[]" value="<?= $day ?>" <?= $day <= 5 ? 'checked' : '' ?>> <?= $label ?></label>
                                <?php endforeach; ?>
                            </div>
                            <button class="tcp-btn primary" type="submit">Salvează orarul</button>
                        </form>
                    </div>

                    <div class="tcp-card">
                        <h2>Istoric orare</h2>
                        <?php if ($team['schedules'] === []): ?>
                            <div class="tcp-empty">Se aplică orarul standard al companiei.</div>
                        <?php else: ?>
                            <table class="tcp-table">
                                <thead><tr><th>De la</th><th>Până la</th><th>Start</th><th class="num">Necesar</th><th class="num">Pauză</th><th>Zile</th><th></th></tr></thead>
                                <tbody>
                                <?php foreach ($team['schedules'] as $schedule): ?>
                                    <tr>
                                        <td><?= htmlspecialchars(ReportService::normalizeDate((string) $schedule['VALID_FROM'])) ?></td>
                                        <td><?= $schedule['VALID_TO'] ? htmlspecialchars(ReportService::normalizeDate((string) $schedule['VALID_TO'])) : 'nedeterminat' ?></td>
                                        <td><?= htmlspecialchars(substr((string) $schedule['START_TIME'], 0, 5)) ?></td>
                                        <td class="num"><?= $fmt((int) $schedule['REQUIRED_MINUTES']) ?></td>
                                        <td class="num"><?= (int) ($schedule['BREAK_MINUTES'] ?? 0) ?> min</td>
                                        <td><?= htmlspecialchars($schedule['WORK_DAYS']) ?></td>
                                        <td>
                                            <form method="post" onsubmit="return confirm('Ștergeți acest orar?')">
                                                <?= bitrix_sessid_post() ?>
                                                <input type="hidden" name="tcp_action" value="schedule_delete">
                                                <input type="hidden" name="id" value="<?= (int) $schedule['ID'] ?>">
                                                <button class="tcp-btn danger sm" type="submit">Șterge</button>
                                            </form>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endif; ?>
        <?php endif; ?>
    <?php endif; ?>
</div>
