<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

$msg = $msgType = '';

// ── Actions ──────────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_check()) {
    $act = $_POST['action'] ?? '';

    if ($act === 'save_template') {
        $id        = (int)($_POST['tpl_id'] ?? 0);
        $name      = trim($_POST['name'] ?? '');
        $subject   = trim($_POST['subject'] ?? '');
        $body_html = $_POST['body_html'] ?? '';
        $body_text = $_POST['body_text'] ?? '';
        $is_active = isset($_POST['is_active']) ? 1 : 0;

        if (!$name || !$subject) {
            $msg = 'Name and Subject are required.'; $msgType = 'danger';
        } elseif ($id) {
            dbAffect(
                "UPDATE crm_email_templates SET name=?,subject=?,body_html=?,body_text=?,is_active=?,updated_by=?,updated_at=NOW() WHERE id=?",
                [$name, $subject, $body_html, $body_text, $is_active, $admin->id, $id]
            );
            audit($admin->id, $admin->name, 'edit_email_template', 'email_template', $id, "Edited: $name");
            $_SESSION['flash'] = ['type' => 'success', 'msg' => "Template '$name' saved successfully."];
            header('Location: email_templates.php');
            exit;
        }
        // (New template creation is not exposed via UI since all keys are system-defined,
        //  but the action is here for completeness / future use)

    } elseif ($act === 'toggle_template') {
        $id  = (int)($_POST['tpl_id'] ?? 0);
        $row = dbRow("SELECT name, is_active FROM crm_email_templates WHERE id=?", [$id]);
        if ($row) {
            dbAffect("UPDATE crm_email_templates SET is_active=1-is_active, updated_at=NOW() WHERE id=?", [$id]);
            $newState = !$row->is_active;
            audit($admin->id, $admin->name, 'toggle_email_template', 'email_template', $id,
                ($newState ? 'Activated: ' : 'Deactivated: ') . $row->name);
            $msg = "Template '" . e($row->name) . "' " . ($newState ? 'activated' : 'deactivated') . '.';
            $msgType = 'success';
        }

    } elseif ($act === 'send_test') {
        $id  = (int)($_POST['tpl_id'] ?? 0);
        $tpl = dbRow("SELECT * FROM crm_email_templates WHERE id=?", [$id]);
        if ($tpl) {
            $vars = json_decode($tpl->variables ?? '[]', true) ?? [];
            // Build placeholder sample values
            $sampleMap = [];
            foreach ($vars as $v) {
                $sampleMap['{{' . $v . '}}'] = '[' . strtoupper($v) . ']';
            }
            $testHtml = strtr($tpl->body_html ?? '', $sampleMap);
            $testSubj = strtr($tpl->subject ?? '', $sampleMap) . ' [TEST]';
            $toEmail  = $admin->email ?? '';
            if ($toEmail) {
                $sent = sendEmail($toEmail, $testSubj, $testHtml, $admin->name ?? 'Admin');
                $msg = $sent
                    ? "Test email sent to <strong>" . e($toEmail) . "</strong>."
                    : "Failed to send test email. Check SMTP settings.";
                $msgType = $sent ? 'success' : 'danger';
            } else {
                $msg = 'Admin email not set — cannot send test.'; $msgType = 'danger';
            }
        }
    }
}

// ── Edit view ─────────────────────────────────────────────────────────────────
$editTpl = null;
if (isset($_GET['edit'])) {
    $editTpl = dbRow("SELECT * FROM crm_email_templates WHERE id=?", [(int)$_GET['edit']]);
    if ($editTpl) {
        $editTpl->variables_arr = json_decode($editTpl->variables ?? '[]', true) ?? [];
    }
}

// ── List ──────────────────────────────────────────────────────────────────────
$templates = dbRows("SELECT * FROM crm_email_templates ORDER BY is_system DESC, name ASC");

$pageTitle = 'Email Templates'; $pageSection = 'email_templates';
ob_start();

// ── EDIT FORM (full-page) ──────────────────────────────────────────────────────
if ($editTpl): ?>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-envelope-open-text"></i> Edit Email Template</h1>
    <div class="breadcrumb">
      <a href="email_templates" style="color:var(--acc)"><i class="fa-solid fa-arrow-left"></i> Back to Templates</a>
      &nbsp;/&nbsp; <?= e($editTpl->template_key) ?>
    </div>
  </div>
  <div style="display:flex;gap:8px">
    <button type="button" class="btn btn-outline" onclick="openPreview()">
      <i class="fa-solid fa-eye"></i> Preview
    </button>
    <form method="post" style="display:inline">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="send_test">
      <input type="hidden" name="tpl_id" value="<?= $editTpl->id ?>">
      <button type="submit" class="btn btn-outline"
        title="Send test email to <?= e($admin->email ?? 'your account email') ?>">
        <i class="fa-solid fa-paper-plane"></i> Send Test
      </button>
    </form>
  </div>
</div>

<?php if ($msg): ?>
<div class="alert alert-<?= $msgType ?>">
  <i class="fa-solid fa-circle-info"></i> <?= $msg ?>
</div>
<?php endif; ?>

<?php if ($editTpl->is_system): ?>
<div class="alert" style="background:rgba(245,158,11,0.1);border-color:rgba(245,158,11,0.3);color:#f59e0b">
  <i class="fa-solid fa-lock"></i>
  <strong>System Template</strong> — This template is used automatically by the system. It cannot be deleted, only edited.
</div>
<?php endif; ?>

<form method="post" id="tplEditForm">
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="save_template">
  <input type="hidden" name="tpl_id" value="<?= $editTpl->id ?>">

  <div style="display:grid;grid-template-columns:1fr 280px;gap:20px;align-items:start">

    <!-- Left: main editor -->
    <div>
      <div class="card" style="margin-bottom:16px">
        <div class="card-header">
          <h2><i class="fa-solid fa-sliders"></i> Template Settings</h2>
        </div>
        <div style="padding:16px">
          <div class="form-row">
            <div class="form-group">
              <label class="form-label">Template Name <span style="color:#ef4444">*</span></label>
              <input type="text" name="name" class="form-control" required
                value="<?= e($editTpl->name) ?>"
                placeholder="Human-readable name">
            </div>
            <div class="form-group" style="display:flex;align-items:center;gap:10px;padding-top:24px">
              <label style="display:flex;align-items:center;gap:8px;cursor:pointer;font-size:14px">
                <input type="checkbox" name="is_active" value="1"
                  <?= $editTpl->is_active ? 'checked' : '' ?>>
                Active (sent to users)
              </label>
            </div>
          </div>
          <div class="form-group">
            <label class="form-label">Subject Line <span style="color:#ef4444">*</span></label>
            <input type="text" name="subject" class="form-control" required
              value="<?= e($editTpl->subject) ?>"
              placeholder="Email subject — use {{variables}} for dynamic values">
          </div>
          <div style="font-size:11px;color:var(--muted);margin-top:-8px;margin-bottom:10px">
            <span style="background:rgba(108,140,255,0.1);padding:2px 6px;border-radius:3px;font-family:monospace">Key: <?= e($editTpl->template_key) ?></span>
          </div>
        </div>
      </div>

      <div class="card" style="margin-bottom:16px">
        <div class="card-header">
          <h2><i class="fa-solid fa-code"></i> HTML Body</h2>
          <div style="font-size:12px;color:var(--muted)">Full HTML email body — use {{variables}} as placeholders</div>
        </div>
        <div style="padding:16px">
          <textarea name="body_html" id="bodyHtmlArea" class="form-control"
            rows="22"
            style="font-family:'JetBrains Mono','Fira Code',Consolas,monospace;font-size:12px;line-height:1.6;resize:vertical;tab-size:2"
            spellcheck="false"><?= htmlspecialchars($editTpl->body_html ?? '', ENT_QUOTES) ?></textarea>
        </div>
      </div>

      <div class="card" style="margin-bottom:16px">
        <div class="card-header">
          <h2><i class="fa-solid fa-align-left"></i> Plain Text Body</h2>
          <div style="font-size:12px;color:var(--muted)">Fallback plain-text version (optional but recommended)</div>
        </div>
        <div style="padding:16px">
          <textarea name="body_text" class="form-control"
            rows="10"
            style="font-family:'JetBrains Mono','Fira Code',Consolas,monospace;font-size:12px;line-height:1.6;resize:vertical"
            spellcheck="false"><?= htmlspecialchars($editTpl->body_text ?? '', ENT_QUOTES) ?></textarea>
        </div>
      </div>

      <div style="display:flex;gap:10px;justify-content:flex-end;padding-bottom:24px">
        <a href="email_templates" class="btn btn-outline">
          <i class="fa-solid fa-xmark"></i> Cancel
        </a>
        <button type="submit" class="btn btn-primary" form="tplEditForm">
          <i class="fa-solid fa-save"></i> Save Template
        </button>
      </div>
    </div>

    <!-- Right: variables panel -->
    <div style="position:sticky;top:20px">
      <div class="card" style="margin-bottom:16px">
        <div class="card-header">
          <h2><i class="fa-solid fa-tags"></i> Available Variables</h2>
        </div>
        <div style="padding:14px">
          <?php if ($editTpl->variables_arr): ?>
            <p style="font-size:12px;color:var(--muted);margin-bottom:10px">
              Click a variable to insert it at the cursor position in the HTML editor.
            </p>
            <div style="display:flex;flex-direction:column;gap:6px">
              <?php foreach ($editTpl->variables_arr as $varName): ?>
              <button type="button"
                onclick="insertVar('{{<?= e($varName) ?>}}')"
                style="background:rgba(108,140,255,0.12);border:1px solid rgba(108,140,255,0.25);color:var(--acc);padding:5px 10px;border-radius:6px;font-family:monospace;font-size:12px;cursor:pointer;text-align:left;transition:background 0.15s"
                onmouseover="this.style.background='rgba(108,140,255,0.22)'"
                onmouseout="this.style.background='rgba(108,140,255,0.12)'">
                {{<?= e($varName) ?>}}
              </button>
              <?php endforeach; ?>
            </div>
          <?php else: ?>
            <p style="font-size:12px;color:var(--muted)">No variables defined for this template.</p>
          <?php endif; ?>
        </div>
      </div>

      <div class="card">
        <div class="card-header">
          <h2><i class="fa-solid fa-circle-question"></i> Tips</h2>
        </div>
        <div style="padding:14px;font-size:12px;color:var(--fg2);line-height:1.8">
          <p><strong>Variables</strong> are replaced with real values when sent.</p>
          <p style="margin-top:8px">Use in <em>Subject</em> and <em>Body</em> — both HTML and plain text.</p>
          <p style="margin-top:8px">Example:<br>
            <code style="background:var(--glass);padding:2px 5px;border-radius:3px">Hello {{first_name}},</code>
          </p>
          <hr style="border:none;border-top:1px solid var(--bor);margin:12px 0">
          <p><strong>Preview</strong> — renders the HTML with sample values.</p>
          <p style="margin-top:8px"><strong>Send Test</strong> — delivers to<br>
            <span style="color:var(--acc)"><?= e($admin->email ?? 'your email') ?></span>
          </p>
        </div>
      </div>
    </div>

  </div>
</form>

<!-- Preview Modal -->
<div class="modal-overlay" id="previewModal">
  <div class="modal" style="max-width:820px;width:95vw">
    <div class="modal-header">
      <h3><i class="fa-solid fa-eye"></i> Email Preview — <?= e($editTpl->subject) ?></h3>
      <button class="modal-close" type="button">×</button>
    </div>
    <div style="padding:0;border-radius:0 0 12px 12px;overflow:hidden">
      <div style="background:var(--glass);border-bottom:1px solid var(--bor);padding:10px 18px;font-size:12px;color:var(--muted)">
        <strong>Subject:</strong> <?= e($editTpl->subject) ?> &nbsp;|&nbsp;
        <strong>To:</strong> <?= e($admin->email ?? 'recipient@example.com') ?>
      </div>
      <iframe id="previewFrame"
        style="width:100%;height:500px;border:none;background:#fff"
        srcdoc="<p style='font-family:sans-serif;color:#888;padding:20px'>Loading preview…</p>"
        sandbox="allow-same-origin">
      </iframe>
    </div>
  </div>
</div>

<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE, ENT_QUOTES) : '' ?>">
// Insert variable at cursor in the textarea
function insertVar(text) {
  var ta = document.getElementById('bodyHtmlArea');
  var start = ta.selectionStart;
  var end   = ta.selectionEnd;
  ta.value = ta.value.substring(0, start) + text + ta.value.substring(end);
  ta.selectionStart = ta.selectionEnd = start + text.length;
  ta.focus();
}

// Preview
function openPreview() {
  var html = document.getElementById('bodyHtmlArea').value;
  // Replace all {{var}} with sample values
  var preview = html.replace(/\{\{(\w+)\}\}/g, function(m, v) {
    return '[' + v.toUpperCase() + ']';
  });
  var frame = document.getElementById('previewFrame');
  frame.srcdoc = preview;
  openModal('previewModal');
}

// Keyboard shortcut: Ctrl+S saves
document.addEventListener('keydown', function(e) {
  if ((e.ctrlKey || e.metaKey) && e.key === 's') {
    e.preventDefault();
    document.getElementById('tplEditForm').submit();
  }
});
</script>

<?php

// ── LIST VIEW ─────────────────────────────────────────────────────────────────
else: ?>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-envelope-open-text"></i> Email Templates</h1>
    <div class="breadcrumb">Manage transactional email templates sent to clients and IBs</div>
  </div>
</div>

<?php if ($msg): ?>
<div class="alert alert-<?= $msgType ?>">
  <i class="fa-solid fa-circle-info"></i> <?= $msg ?>
</div>
<?php endif; ?>

<!-- Stats strip -->
<?php
$totalActive   = count(array_filter((array)$templates, fn($t) => $t->is_active ?? false));
$totalInactive = count($templates) - $totalActive;
$totalSystem   = count(array_filter((array)$templates, fn($t) => $t->is_system ?? false));
?>
<div style="display:flex;gap:12px;margin-bottom:18px;flex-wrap:wrap">
  <div style="background:var(--glass);border:1px solid var(--bor);border-radius:8px;padding:12px 20px;display:flex;align-items:center;gap:10px">
    <i class="fa-solid fa-envelope" style="color:var(--acc);font-size:18px"></i>
    <div>
      <div style="font-size:22px;font-weight:700"><?= count($templates) ?></div>
      <div style="font-size:11px;color:var(--muted)">Total Templates</div>
    </div>
  </div>
  <div style="background:var(--glass);border:1px solid var(--bor);border-radius:8px;padding:12px 20px;display:flex;align-items:center;gap:10px">
    <i class="fa-solid fa-circle-check" style="color:#22c55e;font-size:18px"></i>
    <div>
      <div style="font-size:22px;font-weight:700;color:#22c55e"><?= $totalActive ?></div>
      <div style="font-size:11px;color:var(--muted)">Active</div>
    </div>
  </div>
  <div style="background:var(--glass);border:1px solid var(--bor);border-radius:8px;padding:12px 20px;display:flex;align-items:center;gap:10px">
    <i class="fa-solid fa-lock" style="color:var(--muted);font-size:18px"></i>
    <div>
      <div style="font-size:22px;font-weight:700"><?= $totalSystem ?></div>
      <div style="font-size:11px;color:var(--muted)">System Templates</div>
    </div>
  </div>
</div>

<div class="card">
  <div class="card-header">
    <h2><i class="fa-solid fa-list"></i> All Templates</h2>
    <span style="font-size:12px;color:var(--muted)">
      <i class="fa-solid fa-circle-info"></i>
      System templates cannot be deleted — only edited.
    </span>
  </div>
  <?php if (!$templates): ?>
    <div class="empty"><i class="fa-solid fa-envelope"></i><p>No email templates found.</p></div>
  <?php else: ?>
  <div class="table-wrap">
    <table class="data-table">
      <thead>
        <tr>
          <th style="width:160px">Template Key</th>
          <th>Name</th>
          <th>Subject</th>
          <th style="width:90px">Type</th>
          <th style="width:90px">Status</th>
          <th style="width:130px">Last Updated</th>
          <th style="width:160px">Actions</th>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($templates as $tpl): ?>
      <tr>
        <td>
          <code style="font-size:12px;background:var(--glass);padding:2px 6px;border-radius:4px;white-space:nowrap">
            <?= e($tpl->template_key) ?>
          </code>
        </td>
        <td>
          <strong><?= e($tpl->name) ?></strong>
        </td>
        <td style="font-size:13px;color:var(--fg2);max-width:240px">
          <?= e(mb_strimwidth($tpl->subject, 0, 55, '…')) ?>
        </td>
        <td>
          <?php if ($tpl->is_system): ?>
            <span class="badge badge-orange"><i class="fa-solid fa-lock" style="font-size:9px"></i> System</span>
          <?php else: ?>
            <span class="badge" style="background:rgba(255,255,255,0.08)">Custom</span>
          <?php endif; ?>
        </td>
        <td>
          <form method="post" style="display:inline">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="toggle_template">
            <input type="hidden" name="tpl_id" value="<?= $tpl->id ?>">
            <button type="submit"
              class="badge <?= $tpl->is_active ? 'badge-green' : 'badge-red' ?>"
              style="border:none;cursor:pointer;font-size:11px"
              title="Click to <?= $tpl->is_active ? 'deactivate' : 'activate' ?>">
              <?= $tpl->is_active ? 'Active' : 'Inactive' ?>
            </button>
          </form>
        </td>
        <td style="font-size:12px;color:var(--muted)">
          <?= $tpl->updated_at ? date('d M Y', strtotime($tpl->updated_at)) : date('d M Y', strtotime($tpl->created_at)) ?>
        </td>
        <td>
          <div style="display:flex;gap:6px;flex-wrap:wrap">
            <a href="?edit=<?= $tpl->id ?>" class="btn btn-sm btn-primary">
              <i class="fa-solid fa-pen"></i> Edit
            </a>
            <form method="post" style="display:inline">
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="send_test">
              <input type="hidden" name="tpl_id" value="<?= $tpl->id ?>">
              <button type="submit" class="btn btn-sm btn-outline"
                title="Send test to <?= e($admin->email ?? '') ?>">
                <i class="fa-solid fa-paper-plane"></i>
              </button>
            </form>
          </div>
        </td>
      </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>
</div>

<?php endif; // end list vs edit ?>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
