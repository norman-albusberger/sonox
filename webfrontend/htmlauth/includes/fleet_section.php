<?php
/**
 * "Device report" section of the settings page, shared by both plugins.
 *
 * SOURCE OF TRUTH: reporter/fleet_section.php in kumkju/sonox-fleet, copied
 * with bin/sync-reporter.sh. Expects $fleet (FleetReport) and $L (language
 * strings, section FLEET). Saving is handled by settings.php: the form posts
 * fleet_save=1. Everything that comes from the server or the report is escaped.
 */

/** @var FleetReport $fleet */
/** @var array<string, string> $L */
$fleetSettings = $fleet->settings();
$fleetState = $fleet->state();
$fleetEscape = static function ($value): string {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
};
$fleetTime = static function ($iso): string {
    $time = is_string($iso) ? strtotime($iso) : false;
    return false === $time ? '' : date('Y-m-d H:i', $time);
};
$fleetResults = [
    'sent' => $L['FLEET.RESULT_SENT'],
    'rejected' => $L['FLEET.RESULT_REJECTED'],
    'rate_limited' => $L['FLEET.RESULT_RATE_LIMITED'],
    'error' => $L['FLEET.RESULT_ERROR'],
];
?>
<hr>
<form method="POST" action="settings.php" data-ajax="false" id="fleet">
    <input type="hidden" name="fleet_save" value="1">
    <h2><?= $L['FLEET.TITLE'] ?></h2>
    <p class="info-text"><?= $L['FLEET.INTRO'] ?></p>
    <p class="info-text"><?= $L['FLEET.NEVER_SENT'] ?></p>

    <p>
        <?= $L['FLEET.LAST_REPORT'] ?>:
        <b><?= $fleetEscape($fleetTime($fleetState['last_success_at'] ?? null) ?: $L['FLEET.NOT_YET']) ?></b>
        <?php if (isset($fleetState['result']) && 'sent' !== $fleetState['result']): ?>
            <br><?= $L['FLEET.LAST_ATTEMPT'] ?>:
            <?= $fleetEscape($fleetTime($fleetState['last_attempt_at'] ?? null)) ?>,
            <?= $fleetEscape($fleetResults[$fleetState['result']] ?? $fleetState['result']) ?>
            <?= isset($fleetState['error']) ? '(' . $fleetEscape($fleetState['error']) . ')' : '' ?>
        <?php endif; ?>
    </p>

    <div class="ui-field-contain">
        <label for="fleet_location_enabled"><?= $L['FLEET.LOCATION_ENABLED'] ?></label>
        <select name="fleet_location_enabled" id="fleet_location_enabled" data-role="flipswitch">
            <option value="false" <?= $fleetSettings['location_enabled'] ? '' : 'selected' ?>><?= $L['COMMON.NO'] ?></option>
            <option value="true" <?= $fleetSettings['location_enabled'] ? 'selected' : '' ?>><?= $L['COMMON.YES'] ?></option>
        </select>
    </div>
    <p class="info-text"><?= $L['FLEET.LOCATION_INFO'] ?></p>
    <div class="ui-field-contain">
        <label for="fleet_location_label"><?= $L['FLEET.LOCATION_LABEL'] ?></label>
        <input type="text" name="fleet_location_label" id="fleet_location_label" maxlength="120"
               value="<?= $fleetEscape($fleetSettings['location_label']) ?>">
    </div>

    <p>
        <button type="submit" class="btn btn-primary"><?= $L['SETTINGS.SAVE'] ?></button>
        <a href="settings.php?fleet_preview=1" data-ajax="false"><?= $L['FLEET.SHOW_REPORT'] ?></a>
    </p>
    <?php if (isset($_GET['fleet_preview'])): ?>
        <pre style="overflow-x: auto; max-height: 30em;"><?= $fleetEscape(json_encode($fleet->build(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) ?></pre>
    <?php endif; ?>
</form>
