<?php

use Bitrix\Timeclock\ScheduleService;
use Bitrix\Timeclock\Settings;
use Bitrix\Main\Loader;

IncludeModuleLangFile(__FILE__);
Loader::includeModule('bitrix.timeclock');

$module_id = 'bitrix.timeclock';

if ($APPLICATION->GetGroupRight($module_id) < 'S' && ! \Bitrix\Timeclock\Permissions::canManageSettings()) {
    $APPLICATION->AuthForm('Nu aveți acces la setările TimeClock ACSM.');
}

$saved = false;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && check_bitrix_sessid()) {
    $workDays = array_values(array_filter(array_map('intval', (array) ($_POST['WORK_DAYS'] ?? [])), static fn (int $day) => $day >= 1 && $day <= 7));

    $optStart = ScheduleService::normalizeTime((string) ($_POST['DEFAULT_START_TIME'] ?? '09:00'), '09:00');
    $optEnd = ScheduleService::normalizeTime((string) ($_POST['DEFAULT_END_TIME'] ?? '18:00'), '18:00');
    $optBreak = max(0, min(240, (int) ($_POST['BREAK_MINUTES'] ?? 60)));
    $optPaid = ! empty($_POST['BREAK_PAID']);
    $optSpan = ScheduleService::spanMinutes($optStart, $optEnd);
    $autoNorm = $optBreak === 0
        ? min($optSpan, ScheduleService::DEFAULT_REQUIRED)
        : max(60, $optSpan - ($optPaid ? 0 : $optBreak));

    Settings::save([
        'DEFAULT_START_TIME' => $optStart,
        'DEFAULT_END_TIME' => $optEnd,
        'REQUIRED_MINUTES' => max(60, min(1440, (int) ($_POST['REQUIRED_MINUTES'] ?? $autoNorm))),
        'BREAK_PAID' => $optPaid ? 'Y' : 'N',
        'BREAK_MINUTES' => $optBreak,
        'TOLERANCE_MINUTES' => max(0, min(120, (int) ($_POST['TOLERANCE_MINUTES'] ?? 10))),
        'PAUSE_THRESHOLD_MINUTES' => max(0, min(240, (int) ($_POST['PAUSE_THRESHOLD_MINUTES'] ?? 30))),
        'WORK_DAYS' => implode(',', $workDays ?: [1, 2, 3, 4, 5]),
    ]);

    $saved = true;
}

$days = [1 => 'Luni', 2 => 'Marți', 3 => 'Miercuri', 4 => 'Joi', 5 => 'Vineri', 6 => 'Sâmbătă', 7 => 'Duminică'];
$workDays = Settings::workDays();

$APPLICATION->SetTitle('TimeClock ACSM — setări modul');
require_once $_SERVER['DOCUMENT_ROOT'].'/bitrix/modules/main/include/prolog_admin_after.php';

$tabControl = new CAdminTabControl('tabControl', [
    ['DIV' => 'edit1', 'TAB' => 'Parametrii TimeClock', 'TITLE' => 'Parametrii globali de calcul'],
]);

if ($saved) {
    CAdminMessage::ShowMessage(['MESSAGE' => 'Setările au fost salvate.', 'TYPE' => 'OK']);
}
?>
<form method="post" action="<?= $APPLICATION->GetCurPage() ?>?mid=<?= htmlspecialchars($module_id) ?>&lang=<?= LANGUAGE_ID ?>">
    <?= bitrix_sessid_post() ?>
    <?php $tabControl->Begin(); ?>
    <?php $tabControl->BeginNextTab(); ?>
    <tr>
        <td width="40%">Ora implicită de start:</td>
        <td><input type="time" name="DEFAULT_START_TIME" value="<?= htmlspecialchars(Settings::startTime()) ?>"></td>
    </tr>
    <tr>
        <td>Ora implicită de sfârșit:</td>
        <td><input type="time" name="DEFAULT_END_TIME" value="<?= htmlspecialchars(Settings::endTime()) ?>"></td>
    </tr>
    <tr>
        <td>Ore obligatorii pe zi (minute):</td>
        <td><input type="number" name="REQUIRED_MINUTES" value="<?= Settings::requiredMinutes() ?>" min="60" max="1440"></td>
    </tr>
    <tr>
        <td>Pauză (minute):</td>
        <td><input type="number" name="BREAK_MINUTES" value="<?= Settings::breakMinutes() ?>" min="0" max="240"></td>
    </tr>
    <tr>
        <td>Pauză plătită:</td>
        <td><input type="checkbox" name="BREAK_PAID" value="1" <?= Settings::breakPaid() ? 'checked' : '' ?>></td>
    </tr>
    <tr>
        <td>Toleranță întârziere (minute):</td>
        <td><input type="number" name="TOLERANCE_MINUTES" value="<?= Settings::toleranceMinutes() ?>" min="0" max="120"></td>
    </tr>
    <tr>
        <td>Prag pauză lungă (minute, absență scăzută din Lucrat):</td>
        <td><input type="number" name="PAUSE_THRESHOLD_MINUTES" value="<?= Settings::pauseThresholdMinutes() ?>" min="0" max="240"></td>
    </tr>
    <tr>
        <td>Zile lucrătoare:</td>
        <td>
            <?php foreach ($days as $value => $label): ?>
                <label style="display:inline-flex;align-items:center;gap:4px;margin-right:10px;">
                    <input type="checkbox" name="WORK_DAYS[]" value="<?= $value ?>" <?= in_array($value, $workDays, true) ? 'checked' : '' ?>>
                    <?= $label ?>
                </label>
            <?php endforeach; ?>
        </td>
    </tr>
    <tr>
        <td colspan="2">
            <div class="adm-info-message">
                Importul, potrivirea angajaților, orarele și rapoartele se administrează din
                <a href="/bitrix/admin/bitrix_timeclock_admin.php?lang=<?= LANGUAGE_ID ?>">TimeClock ACSM → Administrare</a>.
            </div>
        </td>
    </tr>
    <?php $tabControl->Buttons(); ?>
    <input type="submit" name="save" value="Salvează" class="adm-btn-save">
    <?php $tabControl->End(); ?>
</form>
<?php
require_once $_SERVER['DOCUMENT_ROOT'].'/bitrix/modules/main/include/epilog_admin.php';
