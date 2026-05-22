<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

$pageTitle   = 'Tasks & Follow-ups';
$pageSection = 'tasks';

$msg = $msgType = '';

// ── Actions ────────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_check()) {
    $act = $_POST['action'] ?? '';

    if ($act === 'create_task') {
        $title    = trim($_POST['title'] ?? '');
        $desc     = trim($_POST['description'] ?? '');
        $entity   = $_POST['entity_type'] ?? 'general';
        $entityId = (int)($_POST['entity_id'] ?? 0);
        $assignTo = (int)($_POST['assigned_to'] ?? $admin->id);
        $due      = trim($_POST['due_date'] ?? '') ?: null;
        $priority = in_array($_POST['priority']??'', ['low','medium','high','urgent']) ? $_POST['priority'] : 'medium';

        if ($title) {
            dbExec("INSERT INTO crm_tasks (title,description,entity_type,entity_id,assigned_to,due_date,priority,created_by)
                    VALUES (?,?,?,?,?,?,?,?)",
                [$title,$desc,$entity,$entityId,$assignTo,$due,$priority,$admin->id]);
            $msg = 'Task created.'; $msgType = 'success';
        } else {
            $msg = 'Title is required.'; $msgType = 'danger';
        }

    } elseif ($act === 'update_status') {
        $tid    = (int)($_POST['task_id'] ?? 0);
        $status = in_array($_POST['status']??'', ['open','in_progress','done','cancelled']) ? $_POST['status'] : 'open';
        $done   = $status === 'done' ? date('Y-m-d H:i:s') : null;
        dbAffect("UPDATE crm_tasks SET status=?, completed_at=? WHERE id=?", [$status, $done, $tid]);
        $msg = 'Task updated.'; $msgType = 'success';

    } elseif ($act === 'delete_task') {
        $tid = (int)($_POST['task_id'] ?? 0);
        dbAffect("DELETE FROM crm_tasks WHERE id=?", [$tid]);
        $msg = 'Task deleted.'; $msgType = 'warning';

    } elseif ($act === 'save_task') {
        $tid      = (int)($_POST['task_id'] ?? 0);
        $title    = trim($_POST['title'] ?? '');
        $desc     = trim($_POST['description'] ?? '');
        $assignTo = (int)($_POST['assigned_to'] ?? $admin->id);
        $due      = trim($_POST['due_date'] ?? '') ?: null;
        $priority = in_array($_POST['priority']??'', ['low','medium','high','urgent']) ? $_POST['priority'] : 'medium';
        $status   = in_array($_POST['status']??'', ['open','in_progress','done','cancelled']) ? $_POST['status'] : 'open';
        if ($title && $tid) {
            dbAffect("UPDATE crm_tasks SET title=?,description=?,assigned_to=?,due_date=?,priority=?,status=? WHERE id=?",
                [$title,$desc,$assignTo,$due,$priority,$status,$tid]);
            $msg = 'Task saved.'; $msgType = 'success';
        }
    }

    if ($msgType) {
        $_SESSION['flash'] = ['msg' => $msg, 'type' => $msgType];
        header('Location: tasks'); exit;
    }
}

// ── Filters ────────────────────────────────────────────────────────────────
$fStatus   = $_GET['status'] ?? '';
$fPriority = $_GET['priority'] ?? '';
$fAssigned = (int)($_GET['assigned'] ?? 0);
$fSearch   = trim($_GET['q'] ?? '');

$where = ['1=1'];
$params = [];
// In demo mode: only show tasks that belong to demo entities (no real client data leaked)
if (isDemoMode()) {
    $where[] = "(t.entity_type IS NULL OR t.entity_type='' OR
        (t.entity_type='client' AND t.entity_id IN (SELECT id FROM crm_clients WHERE is_demo=1)) OR
        (t.entity_type='ib' AND t.entity_id IN (SELECT id FROM crm_ibs WHERE is_demo=1)))";
}
if ($fStatus)   { $where[] = 't.status=?'; $params[] = $fStatus; }
if ($fPriority) { $where[] = 't.priority=?'; $params[] = $fPriority; }
if ($fAssigned) { $where[] = 't.assigned_to=?'; $params[] = $fAssigned; }
if ($fSearch)   { $where[] = '(t.title LIKE ? OR t.description LIKE ?)'; $params[] = "%$fSearch%"; $params[] = "%$fSearch%"; }
$where = implode(' AND ', $where);

// Paginate
$perPage = 25;
$page    = max(1, (int)($_GET['pg'] ?? 1));
$offset  = ($page - 1) * $perPage;
$total   = (int)dbVal("SELECT COUNT(*) FROM crm_tasks t WHERE $where", $params);
$tasks   = dbRows("SELECT t.*, a.name AS assignee_name,
    CASE t.entity_type
        WHEN 'client' THEN (SELECT CONCAT(first_name,' ',last_name) FROM crm_clients WHERE id=t.entity_id)
        WHEN 'lead'   THEN (SELECT CONCAT(first_name,' ',last_name) FROM crm_leads WHERE id=t.entity_id)
        WHEN 'ib'     THEN (SELECT name FROM crm_ibs WHERE id=t.entity_id)
        ELSE NULL END AS entity_name
    FROM crm_tasks t
    LEFT JOIN crm_admins a ON a.id=t.assigned_to
    WHERE $where ORDER BY
        CASE t.priority WHEN 'urgent' THEN 1 WHEN 'high' THEN 2 WHEN 'medium' THEN 3 ELSE 4 END,
        t.due_date ASC, t.created_at DESC
    LIMIT $perPage OFFSET $offset", $params);

// Stats for top strip
$taskStats = dbRow("SELECT
    SUM(status='open') AS open,
    SUM(status='in_progress') AS inprog,
    SUM(status='done') AS done,
    SUM(status='open' AND due_date < NOW() AND due_date IS NOT NULL) AS overdue,
    SUM(priority='urgent' AND status NOT IN ('done','cancelled')) AS urgent
    FROM crm_tasks");

$managers = dbRows("SELECT id, name FROM crm_admins ORDER BY name");

$priorityColors = ['urgent'=>'badge-red','high'=>'badge-orange','medium'=>'badge-info','low'=>'badge-secondary'];
$statusColors   = ['open'=>'badge-orange','in_progress'=>'badge-info','done'=>'badge-green','cancelled'=>'badge-secondary'];

ob_start();
?>
<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-check-circle"></i> Tasks & Follow-ups</h1>
    <div class="breadcrumb"><a href="index">Dashboard</a><span class="breadcrumb-sep">›</span> Tasks</div>
  </div>
  <button class="btn btn-primary" onclick="openModal('modal-new-task')">
    <i class="fa-solid fa-plus"></i> New Task
  </button>
</div>

<!-- Stats strip -->
<div class="stats-grid" style="grid-template-columns:repeat(5,1fr);margin-bottom:20px">
  <div class="stat-card orange" style="padding:14px 18px">
    <div class="val" style="font-size:22px"><?= (int)($taskStats->open ?? 0) ?></div>
    <div class="lbl">Open</div>
  </div>
  <div class="stat-card sky" style="padding:14px 18px">
    <div class="val" style="font-size:22px"><?= (int)($taskStats->inprog ?? 0) ?></div>
    <div class="lbl">In Progress</div>
  </div>
  <div class="stat-card green" style="padding:14px 18px">
    <div class="val" style="font-size:22px"><?= (int)($taskStats->done ?? 0) ?></div>
    <div class="lbl">Done</div>
  </div>
  <div class="stat-card red" style="padding:14px 18px">
    <div class="val" style="font-size:22px"><?= (int)($taskStats->overdue ?? 0) ?></div>
    <div class="lbl">Overdue</div>
  </div>
  <div class="stat-card red" style="padding:14px 18px">
    <div class="val" style="font-size:22px"><?= (int)($taskStats->urgent ?? 0) ?></div>
    <div class="lbl">Urgent</div>
  </div>
</div>

<!-- Filters -->
<div class="filter-bar">
  <form method="GET" style="display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end">
    <div class="filter-g">
      <label>Search</label>
      <div class="input-icon"><i class="fa-solid fa-magnifying-glass"></i>
        <input type="text" name="q" class="form-control" style="width:200px" placeholder="Title or description" value="<?= e($fSearch) ?>">
      </div>
    </div>
    <div class="filter-g">
      <label>Status</label>
      <select name="status" class="form-control" style="width:140px">
        <option value="">All</option>
        <?php foreach(['open'=>'Open','in_progress'=>'In Progress','done'=>'Done','cancelled'=>'Cancelled'] as $v=>$l): ?>
        <option value="<?= $v ?>" <?= $fStatus===$v?'selected':'' ?>><?= $l ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="filter-g">
      <label>Priority</label>
      <select name="priority" class="form-control" style="width:130px">
        <option value="">All</option>
        <?php foreach(['urgent','high','medium','low'] as $p): ?>
        <option value="<?= $p ?>" <?= $fPriority===$p?'selected':'' ?>><?= ucfirst($p) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="filter-g">
      <label>Assigned To</label>
      <select name="assigned" class="form-control" style="width:150px">
        <option value="0">Anyone</option>
        <option value="<?= $admin->id ?>" <?= $fAssigned===$admin->id?'selected':'' ?>>My Tasks</option>
        <?php foreach($managers as $m): ?>
        <option value="<?= $m->id ?>" <?= $fAssigned===$m->id?'selected':'' ?>><?= e($m->name) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <button type="submit" class="btn btn-primary btn-sm"><i class="fa-solid fa-filter"></i> Filter</button>
    <a href="tasks" class="btn btn-outline btn-sm">Reset</a>
  </form>
</div>

<!-- Task list -->
<div class="card" style="padding:0">
  <div class="table-wrap">
    <table class="data-table">
      <thead>
        <tr>
          <th>Task</th>
          <th>Priority</th>
          <th>Status</th>
          <th>Due Date</th>
          <th>Assigned To</th>
          <th>Related</th>
          <th>Actions</th>
        </tr>
      </thead>
      <tbody>
        <?php if (!$tasks): ?>
        <tr><td colspan="7" class="empty" style="padding:40px">
          <i class="fa-solid fa-check-circle" style="font-size:32px;opacity:.2;display:block;margin-bottom:10px"></i>
          No tasks found
        </td></tr>
        <?php endif; ?>
        <?php foreach ($tasks as $t):
          $isOverdue = $t->due_date && $t->status !== 'done' && $t->status !== 'cancelled' && strtotime($t->due_date) < time();
        ?>
        <tr style="<?= $t->status==='done'?'opacity:.6':'' ?>">
          <td>
            <div style="font-weight:600;font-size:13px;<?= $t->status==='done'?'text-decoration:line-through':'' ?>"><?= e($t->title) ?></div>
            <?php if ($t->description): ?>
            <div class="tbl-sub" style="max-width:300px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis"><?= e($t->description) ?></div>
            <?php endif; ?>
          </td>
          <td><span class="badge <?= $priorityColors[$t->priority] ?>"><?= ucfirst($t->priority) ?></span></td>
          <td>
            <form method="POST" style="display:inline">
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="update_status">
              <input type="hidden" name="task_id" value="<?= $t->id ?>">
              <select name="status" class="form-control" style="width:130px;padding:4px 10px;font-size:12px" onchange="this.form.submit()">
                <?php foreach(['open','in_progress','done','cancelled'] as $s): ?>
                <option value="<?= $s ?>" <?= $t->status===$s?'selected':'' ?>><?= ucwords(str_replace('_',' ',$s)) ?></option>
                <?php endforeach; ?>
              </select>
            </form>
          </td>
          <td style="<?= $isOverdue?'color:var(--red);font-weight:700':'' ?>">
            <?php if ($t->due_date): ?>
            <i class="fa-solid fa-<?= $isOverdue?'triangle-exclamation':'calendar' ?>" style="margin-right:4px"></i>
            <?= date('d M Y', strtotime($t->due_date)) ?>
            <?php if ($isOverdue): ?><br><small style="font-size:10px">OVERDUE</small><?php endif; ?>
            <?php else: ?><span style="color:var(--muted)">—</span><?php endif; ?>
          </td>
          <td>
            <?php if ($t->assignee_name): ?>
            <span style="font-size:12px"><i class="fa-solid fa-user" style="color:var(--acc);margin-right:4px"></i><?= e($t->assignee_name) ?></span>
            <?php else: ?><span style="color:var(--muted)">Unassigned</span><?php endif; ?>
          </td>
          <td>
            <?php if ($t->entity_name && $t->entity_type !== 'general'): ?>
            <?php
            $link = match($t->entity_type) {
                'client' => "client_view?id={$t->entity_id}",
                'lead'   => "leads#{$t->entity_id}",
                'ib'     => "ibs?id={$t->entity_id}",
                default  => ''
            };
            ?>
            <a href="<?= $link ?>" style="font-size:12px;color:var(--acc)">
              <i class="fa-solid fa-<?= $t->entity_type==='client'?'user':($t->entity_type==='lead'?'user-plus':'handshake') ?>"></i>
              <?= e($t->entity_name) ?>
            </a>
            <?php else: ?>
            <span style="color:var(--muted);font-size:12px">General</span>
            <?php endif; ?>
          </td>
          <td>
            <div class="tbl-actions">
              <button class="btn btn-outline btn-xs" onclick="editTask(<?= htmlspecialchars(json_encode($t)) ?>)">
                <i class="fa-solid fa-pen"></i>
              </button>
              <form method="POST" style="display:inline" onsubmit="return confirm('Delete this task?')">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="delete_task">
                <input type="hidden" name="task_id" value="<?= $t->id ?>">
                <button class="btn btn-danger btn-xs"><i class="fa-solid fa-trash"></i></button>
              </form>
            </div>
          </td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<!-- Pagination -->
<?php if ($total > $perPage):
  $pages = ceil($total / $perPage);
  $q = http_build_query(array_filter(['q'=>$fSearch,'status'=>$fStatus,'priority'=>$fPriority,'assigned'=>$fAssigned?:null]));
?>
<div class="pg">
  <span class="pg-info">Showing <?= $offset+1 ?>–<?= min($offset+$perPage,$total) ?> of <?= $total ?></span>
  <div class="pg-btns">
    <?php for($p=1;$p<=$pages;$p++): ?>
    <a href="?<?= $q ?>&pg=<?= $p ?>" class="pg-btn <?= $p===$page?'active':'' ?>"><?= $p ?></a>
    <?php endfor; ?>
  </div>
</div>
<?php endif; ?>

<!-- New Task Modal -->
<div class="modal-overlay" id="modal-new-task">
  <div class="modal modal-lg">
    <div class="modal-header">
      <h3><i class="fa-solid fa-plus"></i> New Task</h3>
      <button class="modal-close">&times;</button>
    </div>
    <form method="POST">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="create_task">
      <div class="form-row">
        <div class="form-group" style="grid-column:1/-1">
          <label>Task Title *</label>
          <input type="text" name="title" class="form-control" placeholder="e.g. Follow up with client about deposit" required>
        </div>
      </div>
      <div class="form-group">
        <label>Description</label>
        <textarea name="description" class="form-control" rows="3" placeholder="Additional notes or details…"></textarea>
      </div>
      <div class="form-row cols3">
        <div class="form-group">
          <label>Priority</label>
          <select name="priority" class="form-control">
            <option value="low">Low</option>
            <option value="medium" selected>Medium</option>
            <option value="high">High</option>
            <option value="urgent">Urgent</option>
          </select>
        </div>
        <div class="form-group">
          <label>Assign To</label>
          <select name="assigned_to" class="form-control">
            <option value="<?= $admin->id ?>"><?= e($admin->name) ?> (Me)</option>
            <?php foreach($managers as $m): if($m->id===$admin->id)continue; ?>
            <option value="<?= $m->id ?>"><?= e($m->name) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="form-group">
          <label>Due Date</label>
          <input type="datetime-local" name="due_date" class="form-control">
        </div>
      </div>
      <div class="form-row">
        <div class="form-group">
          <label>Related To</label>
          <select name="entity_type" class="form-control" id="entityTypeSelect" onchange="toggleEntityId(this.value)">
            <option value="general">General (no link)</option>
            <option value="client">Client</option>
            <option value="lead">Lead</option>
            <option value="ib">IB Partner</option>
          </select>
        </div>
        <div class="form-group" id="entityIdGroup" style="display:none">
          <label>Entity ID</label>
          <input type="number" name="entity_id" class="form-control" placeholder="Enter ID" min="1">
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline" onclick="closeModal('modal-new-task')">Cancel</button>
        <button type="submit" class="btn btn-primary"><i class="fa-solid fa-check"></i> Create Task</button>
      </div>
    </form>
  </div>
</div>

<!-- Edit Task Modal -->
<div class="modal-overlay" id="modal-edit-task">
  <div class="modal modal-lg">
    <div class="modal-header">
      <h3><i class="fa-solid fa-pen"></i> Edit Task</h3>
      <button class="modal-close">&times;</button>
    </div>
    <form method="POST" id="editTaskForm">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="save_task">
      <input type="hidden" name="task_id" id="editTaskId">
      <div class="form-group">
        <label>Task Title *</label>
        <input type="text" name="title" id="editTitle" class="form-control" required>
      </div>
      <div class="form-group">
        <label>Description</label>
        <textarea name="description" id="editDesc" class="form-control" rows="3"></textarea>
      </div>
      <div class="form-row cols4">
        <div class="form-group">
          <label>Priority</label>
          <select name="priority" id="editPriority" class="form-control">
            <option value="low">Low</option>
            <option value="medium">Medium</option>
            <option value="high">High</option>
            <option value="urgent">Urgent</option>
          </select>
        </div>
        <div class="form-group">
          <label>Status</label>
          <select name="status" id="editStatus" class="form-control">
            <option value="open">Open</option>
            <option value="in_progress">In Progress</option>
            <option value="done">Done</option>
            <option value="cancelled">Cancelled</option>
          </select>
        </div>
        <div class="form-group">
          <label>Assign To</label>
          <select name="assigned_to" id="editAssigned" class="form-control">
            <?php foreach($managers as $m): ?>
            <option value="<?= $m->id ?>"><?= e($m->name) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="form-group">
          <label>Due Date</label>
          <input type="datetime-local" name="due_date" id="editDue" class="form-control">
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline" onclick="closeModal('modal-edit-task')">Cancel</button>
        <button type="submit" class="btn btn-primary"><i class="fa-solid fa-save"></i> Save Changes</button>
      </div>
    </form>
  </div>
</div>

<script>
function toggleEntityId(val) {
  document.getElementById('entityIdGroup').style.display = val === 'general' ? 'none' : 'block';
}
function editTask(t) {
  document.getElementById('editTaskId').value    = t.id;
  document.getElementById('editTitle').value     = t.title;
  document.getElementById('editDesc').value      = t.description || '';
  document.getElementById('editPriority').value  = t.priority;
  document.getElementById('editStatus').value    = t.status;
  document.getElementById('editAssigned').value  = t.assigned_to || '';
  document.getElementById('editDue').value       = t.due_date ? t.due_date.replace(' ','T').substring(0,16) : '';
  openModal('modal-edit-task');
}
</script>
<?php
$content = ob_get_clean();
include __DIR__.'/_layout.php';
