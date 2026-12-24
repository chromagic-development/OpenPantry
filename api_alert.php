<?php
// Add or delete reorder alerts. Form-encoded POST; redirects back to the
// Order Report (reports/order_report/).
require_once __DIR__ . '/common.php';
require_once __DIR__ . '/auth.php';
requireLogin();
$db = getDB();
$action = $_POST['action'] ?? '';

if ($action === 'add') {
    $name  = trim((string)($_POST['generic_name'] ?? ''));
    $lt    = max(1, (int)($_POST['lead_time_days'] ?? 0));
    $email = !empty($_POST['email']) ? 1 : 0;
    // Days of stock at which the reminder is emailed. Missing or non-numeric
    // (a stale form from before the field existed) falls back to the default 2.
    $rawDays   = trim((string)($_POST['email_days'] ?? ''));
    $emailDays = ($rawDays !== '' && is_numeric($rawDays))
        ? max(0, min(365, (int)round((float)$rawDays)))
        : 2;
    // The Ignore Unknown Items placeholder never gets an Order Report row, so an
    // alert on it could never fire anyway (op_report_alerts skips alerts with no
    // row). Refuse it outright rather than storing a reminder that sits enabled
    // and silent forever. The Order Report's own picker can't offer it — this
    // covers a stale form or a hand-posted request.
    if ($name === UNIDENTIFIED_NAME) $name = '';
    if ($name !== '' && $lt > 0) {
        $ins = $db->prepare(
            "INSERT INTO alerts (generic_name, lead_time_days, enabled, email_enabled, email_days) VALUES (?, ?, 1, ?, ?)"
        );
        $ins->execute([$name, $lt, $email, $emailDays]);
    }
}
if ($action === 'set_email') {
    // Toggle whether this alert's reorder reminder is emailed by the cron job.
    $id    = (int)($_POST['id'] ?? 0);
    $email = !empty($_POST['email']) ? 1 : 0;
    if ($id) {
        $u = $db->prepare("UPDATE alerts SET email_enabled = ? WHERE id = ?");
        $u->execute([$email, $id]);
    }
}
if ($action === 'set_lead_time') {
    // The alert's lead time: when its on-page reminder shows, and the days of
    // demand the item's order covers while the alert is On.
    $id  = (int)($_POST['id'] ?? 0);
    $raw = trim((string)($_POST['lead_time_days'] ?? ''));
    if ($id && $raw !== '' && is_numeric($raw)) {
        $lt = max(1, min(365, (int)round((float)$raw)));
        $u = $db->prepare("UPDATE alerts SET lead_time_days = ? WHERE id = ?");
        $u->execute([$lt, $id]);
    }
}
if ($action === 'set_email_days') {
    // Days of stock at which this alert's reminder is emailed by the cron job.
    $id   = (int)($_POST['id'] ?? 0);
    $raw  = trim((string)($_POST['email_days'] ?? ''));
    if ($id && $raw !== '' && is_numeric($raw)) {
        $days = max(0, min(365, (int)round((float)$raw)));
        $u = $db->prepare("UPDATE alerts SET email_days = ? WHERE id = ?");
        $u->execute([$days, $id]);
    }
}
if ($action === 'delete') {
    $id = (int)($_POST['id'] ?? 0);
    if ($id) {
        $d = $db->prepare("DELETE FROM alerts WHERE id = ?");
        $d->execute([$id]);
    }
}
// Back to the Reorder Alerts card rather than the top of the page, keeping the
// report's own query string (e.g. a Lead Time typed into the box) when the
// change came from the Order Report, so the page comes back as it was.
$back = 'reports/order_report/';
$ref  = parse_url((string)($_SERVER['HTTP_REFERER'] ?? ''));
if (preg_match('#/reports/order_report/(order_report\.php)?$#', (string)($ref['path'] ?? ''))
        && !empty($ref['query'])) {
    $back .= '?' . $ref['query'];
}
header('Location: ' . $back . '#reorder-alerts');
