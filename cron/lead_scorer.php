<?php
/**
 * Cron: Lead Scorer
 * Automatically scores all leads against crm_lead_scoring_rules and fires
 * crm_lead_scoring_triggers. Mirrors the manual "Recalculate All" in the admin UI.
 *
 * Schedule: every 15 minutes or hourly via system cron
 * Usage:  php cron/lead_scorer.php [--dry-run] [--lead=ID]
 */
if (php_sapi_name() !== 'cli') { http_response_code(403); echo 'CLI only'; exit(1); }
define('RUNNING_CRON', true);
require_once dirname(__DIR__) . '/config.php';
set_time_limit(0);

$opts    = getopt('', ['dry-run', 'lead::', 'verbose']);
$dryRun  = isset($opts['dry-run']);
$onlyLead = isset($opts['lead']) ? (int)$opts['lead'] : 0;
$verbose  = isset($opts['verbose']) || $dryRun;

function _slog(string $msg): void { echo '['.date('H:i:s').'] '.$msg.PHP_EOL; }

// ── Load rules and triggers ────────────────────────────────────────────────────
$rules    = dbRows("SELECT * FROM crm_lead_scoring_rules WHERE is_active=1 ORDER BY id");
$triggers = dbRows("SELECT * FROM crm_lead_scoring_triggers WHERE is_active=1 ORDER BY threshold DESC");

if (!$rules) { _slog("No active scoring rules. Exiting."); exit(0); }
_slog("Loaded ".count($rules)." rule(s) and ".count($triggers)." trigger(s)".($dryRun ? " [DRY RUN]" : ''));

// ── Load leads ────────────────────────────────────────────────────────────────
$leadWhere  = "status NOT IN ('converted','archived')";
$leadParams = [];
if ($onlyLead) { $leadWhere .= " AND id=?"; $leadParams[] = $onlyLead; }

$leads = dbRows("SELECT * FROM crm_leads WHERE $leadWhere ORDER BY id", $leadParams);
_slog("Processing ".count($leads)." lead(s)...");

$updated = $triggered = 0;

foreach ($leads as $lead) {
    // ── Score calculation ──────────────────────────────────────────────────────
    $score = 0;
    foreach ($rules as $rule) {
        $fieldVal = $lead->{$rule->field} ?? null;
        $ruleVal  = $rule->value;
        $matched  = false;
        switch ($rule->operator) {
            case 'equals':     $matched = (string)$fieldVal === (string)$ruleVal; break;
            case 'not_equals': $matched = (string)$fieldVal !== (string)$ruleVal; break;
            case 'contains':   $matched = $ruleVal !== '' && str_contains((string)$fieldVal, (string)$ruleVal); break;
            case 'filled':     $matched = $fieldVal !== null && $fieldVal !== ''; break;
            case 'empty':      $matched = $fieldVal === null || $fieldVal === ''; break;
            case 'gte':        $matched = (float)$fieldVal >= (float)$ruleVal; break;
            case 'lte':        $matched = (float)$fieldVal <= (float)$ruleVal; break;
        }
        if ($matched) $score += (int)$rule->points;
    }
    $score = max(0, min(100, $score));

    if ((int)$lead->score === $score) continue; // No change — skip

    if ($verbose) _slog("  Lead #{$lead->id} '{$lead->email}': {$lead->score} → {$score}");

    if (!$dryRun) {
        dbAffect("UPDATE crm_leads SET score=?, score_updated_at=NOW() WHERE id=?", [$score, $lead->id]);
        $updated++;
    }

    // ── Trigger evaluation ─────────────────────────────────────────────────────
    foreach ($triggers as $trigger) {
        $threshold   = (int)$trigger->threshold;
        $direction   = $trigger->direction; // above / below
        $wasTriggered = (
            ($direction === 'above' && (int)$lead->score < $threshold && $score >= $threshold) ||
            ($direction === 'below' && (int)$lead->score > $threshold && $score <= $threshold)
        );
        if (!$wasTriggered) continue;

        // Fire-once check
        if ($trigger->fire_once) {
            $alreadyFired = dbVal("SELECT COUNT(*) FROM crm_lead_trigger_log WHERE lead_id=? AND trigger_id=?",
                [$lead->id, $trigger->id]);
            if ($alreadyFired) continue;
        }

        if ($verbose) _slog("    Trigger fired: '{$trigger->label}' (score {$score} {$direction} {$threshold})");

        if (!$dryRun) {
            // Log trigger firing
            dbExec("INSERT INTO crm_lead_trigger_log (lead_id,trigger_id,fired_at,score_at_fire) VALUES (?,?,NOW(),?)",
                [$lead->id, $trigger->id, $score]);
            $triggered++;

            // Execute action
            switch ($trigger->action_type) {
                case 'change_status':
                    $newStatus = $trigger->action_data;
                    if ($newStatus) dbAffect("UPDATE crm_leads SET status=? WHERE id=?", [$newStatus, $lead->id]);
                    break;

                case 'assign_manager':
                    $mgId = (int)$trigger->action_data;
                    if ($mgId) dbAffect("UPDATE crm_leads SET assigned_to=? WHERE id=?", [$mgId, $lead->id]);
                    break;

                case 'send_email':
                    $tplId = (int)$trigger->action_data;
                    if ($tplId && $lead->email) {
                        try {
                            $tpl = dbRow("SELECT * FROM crm_email_templates WHERE id=?", [$tplId]);
                            if ($tpl) {
                                $body = str_replace(
                                    ['{name}', '{email}', '{score}'],
                                    [$lead->first_name ?? 'there', $lead->email, $score],
                                    $tpl->body ?? ''
                                );
                                sendEmail($lead->email, $tpl->subject ?? 'Update', emailTemplate($tpl->subject ?? 'Update', $body));
                            }
                        } catch (\Throwable $e) {}
                    }
                    break;

                case 'notify_admin':
                    try {
                        notify('admin', 0, 'Lead Score Trigger',
                            "Lead #{$lead->id} {$lead->email} scored {$score} — trigger: {$trigger->label}",
                            'leads.php');
                    } catch (\Throwable $e) {}
                    break;
            }
        }
    }
}

_slog("Done. Updated: $updated lead(s), triggered: $triggered action(s)".($dryRun ? " [DRY RUN]" : ''));
