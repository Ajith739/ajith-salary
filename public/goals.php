<?php
/**
 * GOALS — Financial Goals & Wishlist Tracker
 */
define('PAGE_TITLE', 'Goals');
define('PAGE_ID', 'goals');

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/finance.php';

startSecureSession();
requireAuth();

$userId = getCurrentUserId();
$db = getDB();

$successMsg = '';
$errorMsg = '';

$allowedPriorities = ['low', 'medium', 'high', 'critical'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCSRF()) {
        $errorMsg = 'Security token expired. Please try again.';
    } else {
        $action = $_POST['action'] ?? '';

        if ($action === 'add_goal') {
            $name = sanitize($_POST['name'] ?? '');
            $targetAmount = (float)($_POST['target_amount'] ?? 0);
            $savedAmount = max(0.0, (float)($_POST['saved_amount'] ?? 0));
            $monthlyContrib = max(0.0, (float)($_POST['monthly_contribution'] ?? 0));
            $targetDate = !empty($_POST['target_date']) && isValidDate(trim($_POST['target_date'])) ? trim($_POST['target_date']) : null;
            $priority = in_array($_POST['priority'] ?? '', $allowedPriorities, true) ? $_POST['priority'] : 'medium';
            $icon = sanitize($_POST['icon'] ?? 'fa-bullseye');
            $color = preg_match('/^#[a-f0-9]{6}$/i', $_POST['color'] ?? '') ? $_POST['color'] : '#4F46E5';
            $notes = sanitize($_POST['notes'] ?? '');

            if (!consumeIdempotencyKey($_POST['idempotency_key'] ?? null)) {
                $successMsg = 'This goal was already created.';
            } elseif (empty($name) || $targetAmount <= 0) {
                $errorMsg = 'Goal name and target amount are required.';
            } else {
                $stmt = $db->prepare(
                    'INSERT INTO financial_goals
                     (user_id, name, target_amount, saved_amount, monthly_contribution, target_date, priority, icon, color, notes)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                );
                $stmt->execute([$userId, $name, $targetAmount, $savedAmount, $monthlyContrib, $targetDate, $priority, $icon, $color, $notes]);
                invalidateFinanceCache($userId);
                $successMsg = "Goal '{$name}' created successfully.";
            }
        } elseif ($action === 'add_contribution') {
            $goalId = (int)($_POST['goal_id'] ?? 0);
            $amount = (float)($_POST['amount'] ?? 0);
            $date = trim($_POST['contribution_date'] ?? date('Y-m-d'));
            $notes = sanitize($_POST['notes'] ?? '');

            $ownStmt = $db->prepare('SELECT id FROM financial_goals WHERE id = ? AND user_id = ? LIMIT 1');
            $ownStmt->execute([$goalId, $userId]);

            if (!consumeIdempotencyKey($_POST['idempotency_key'] ?? null)) {
                $successMsg = 'This contribution was already recorded.';
            } elseif (!$ownStmt->fetch() || $amount <= 0 || !isValidDate($date)) {
                $errorMsg = 'Please enter a valid contribution amount and date.';
            } else {
                $db->beginTransaction();
                try {
                    $stmt = $db->prepare(
                        'INSERT INTO goal_contributions (goal_id, user_id, amount, contribution_date, notes) VALUES (?, ?, ?, ?, ?)'
                    );
                    $stmt->execute([$goalId, $userId, $amount, $date, $notes]);

                    $stmt = $db->prepare('UPDATE financial_goals SET saved_amount = saved_amount + ? WHERE id = ? AND user_id = ?');
                    $stmt->execute([$amount, $goalId, $userId]);
                    $db->commit();
                    invalidateFinanceCache($userId);
                    $successMsg = 'Contribution of ' . formatINR($amount) . ' saved to goal.';
                } catch (Throwable $e) {
                    if ($db->inTransaction()) $db->rollBack();
                    $errorMsg = 'Unable to save contribution. Please try again.';
                }
            }
        } elseif ($action === 'edit_goal') {
            $goalId = (int)($_POST['goal_id'] ?? 0);
            $name = sanitize($_POST['name'] ?? '');
            $targetAmount = (float)($_POST['target_amount'] ?? 0);
            $savedAmount = max(0.0, (float)($_POST['saved_amount'] ?? 0));
            $monthlyContrib = max(0.0, (float)($_POST['monthly_contribution'] ?? 0));
            $targetDate = !empty($_POST['target_date']) && isValidDate(trim($_POST['target_date'])) ? trim($_POST['target_date']) : null;
            $priority = in_array($_POST['priority'] ?? '', $allowedPriorities, true) ? $_POST['priority'] : 'medium';
            $icon = sanitize($_POST['icon'] ?? 'fa-bullseye');
            $color = preg_match('/^#[a-f0-9]{6}$/i', $_POST['color'] ?? '') ? $_POST['color'] : '#4F46E5';
            $notes = sanitize($_POST['notes'] ?? '');

            if ($goalId <= 0 || empty($name) || $targetAmount <= 0) {
                $errorMsg = 'Goal name and target amount are required.';
            } else {
                $stmt = $db->prepare(
                    'UPDATE financial_goals SET
                     name = ?, target_amount = ?, saved_amount = ?, monthly_contribution = ?,
                     target_date = ?, priority = ?, icon = ?, color = ?, notes = ?
                     WHERE id = ? AND user_id = ?'
                );
                $stmt->execute([$name, $targetAmount, $savedAmount, $monthlyContrib, $targetDate, $priority, $icon, $color, $notes, $goalId, $userId]);
                invalidateFinanceCache($userId);
                $successMsg = "Goal '{$name}' updated successfully.";
            }
        } elseif ($action === 'delete_goal') {
            $goalId = (int)($_POST['goal_id'] ?? 0);
            $stmt = $db->prepare('DELETE FROM financial_goals WHERE id = ? AND user_id = ?');
            $stmt->execute([$goalId, $userId]);
            invalidateFinanceCache($userId);
            $successMsg = 'Goal removed.';
        }
    }
}

$goals = getGoalProjections($userId);

$totalTarget = array_sum(array_column($goals, 'target_amount'));
$totalSaved = array_sum(array_column($goals, 'saved_amount'));
$overallProgress = $totalTarget > 0 ? calcPercentage($totalSaved, $totalTarget) : 0;
$totalMonthlyAllocated = array_sum(array_column($goals, 'monthly_contribution'));

include __DIR__ . '/../includes/header.php';
?>

<!-- ─── PAGE HEADER & ACTIONS ─── -->
<div class="page-header-actions">
    <div>
        <h2 class="page-heading">Financial Goals</h2>
        <p class="page-lead">Target purchases, emergency reserves, and savings milestones</p>
    </div>
    <div>
        <button type="button" class="btn-primary-custom" onclick="openAddGoalModal()">
            <i class="fas fa-plus" aria-hidden="true"></i> Create New Goal
        </button>
    </div>
</div>

<!-- ─── FEEDBACK ALERTS ─── -->
<?php if ($successMsg): ?>
<div class="alert-item alert-success" role="status">
    <i class="fas fa-check-circle" aria-hidden="true"></i>
    <span><?= e($successMsg) ?></span>
</div>
<?php endif; ?>

<?php if ($errorMsg): ?>
<div class="alert-item alert-danger" role="alert">
    <i class="fas fa-exclamation-circle" aria-hidden="true"></i>
    <span><?= e($errorMsg) ?></span>
</div>
<?php endif; ?>

<!-- ─── OVERVIEW STATS ─── -->
<section class="kpi-grid-4" aria-label="Goals summary">
    <div class="stat-card stat-savings">
        <div class="stat-card-top">
            <span class="stat-label">Total Target</span>
            <div class="stat-icon" aria-hidden="true"><i class="fas fa-bullseye"></i></div>
        </div>
        <div class="stat-content">
            <div class="stat-value"><?= formatINR($totalTarget) ?></div>
            <div class="stat-meta"><?= count($goals) ?> active goal(s)</div>
        </div>
    </div>

    <div class="stat-card stat-income">
        <div class="stat-card-top">
            <span class="stat-label">Saved So Far</span>
            <div class="stat-icon" aria-hidden="true"><i class="fas fa-piggy-bank"></i></div>
        </div>
        <div class="stat-content">
            <div class="stat-value"><?= formatINR($totalSaved) ?></div>
            <div class="stat-meta"><?= $overallProgress ?>% of total target</div>
        </div>
    </div>

    <div class="stat-card stat-balance">
        <div class="stat-card-top">
            <span class="stat-label">Remaining Needed</span>
            <div class="stat-icon" aria-hidden="true"><i class="fas fa-hourglass-half"></i></div>
        </div>
        <div class="stat-content">
            <div class="stat-value"><?= formatINR(max(0, $totalTarget - $totalSaved)) ?></div>
            <div class="stat-meta">To fulfill all goals</div>
        </div>
    </div>

    <div class="stat-card stat-friends">
        <div class="stat-card-top">
            <span class="stat-label">Monthly Allocation</span>
            <div class="stat-icon" aria-hidden="true"><i class="fas fa-calendar-alt"></i></div>
        </div>
        <div class="stat-content">
            <div class="stat-value"><?= formatINR($totalMonthlyAllocated) ?></div>
            <div class="stat-meta">Planned monthly savings</div>
        </div>
    </div>
</section>

<!-- ─── GOALS GRID ─── -->
<section class="cards-auto-grid" aria-label="Active financial goals">
    <?php if (empty($goals)): ?>
    <div class="table-card card-padded" style="grid-column: 1 / -1;">
        <div class="empty-state">
            <i class="fas fa-bullseye" aria-hidden="true"></i>
            <p>No financial goals set yet. Click "Create New Goal" to begin saving toward a target.</p>
        </div>
    </div>
    <?php else: foreach ($goals as $g): ?>
    <article class="widget-card">
        <div style="display: flex; justify-content: space-between; align-items: flex-start; gap: 12px; margin-bottom: 14px;">
            <div style="display: flex; align-items: center; gap: 12px; min-width: 0;">
                <div class="goal-mini-icon" style="width: 42px; height: 42px; font-size: 16px; background: <?= e($g['color']) ?>18; color: <?= e($g['color']) ?>;" aria-hidden="true">
                    <i class="fas <?= e($g['icon']) ?>"></i>
                </div>
                <div style="min-width: 0;">
                    <h3 style="font-size: 15.5px; font-weight: 700; margin: 0 0 4px 0; white-space: nowrap; overflow: hidden; text-overflow: ellipsis;"><?= e($g['name']) ?></h3>
                    <span class="badge-custom status-neutral"><?= ucfirst(e($g['priority'])) ?> Priority</span>
                </div>
            </div>
            <div class="tabular-nums" style="font-size: 18px; font-weight: 700; color: <?= e($g['color']) ?>;">
                <?= $g['percentage'] ?>%
            </div>
        </div>

        <div class="progress-bar-custom" style="height: 8px; margin-bottom: 12px;">
            <div class="progress-fill" style="width: <?= min(100, $g['percentage']) ?>%; background-color: <?= e($g['color']) ?>;"></div>
        </div>

        <div style="display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 8px; margin-bottom: 14px;">
            <div>
                <span class="text-muted" style="font-size: 11.5px; display: block;">Saved</span>
                <strong class="tabular-nums text-success" style="font-size: 14px;"><?= formatINR($g['saved_amount']) ?></strong>
            </div>
            <div class="text-center">
                <span class="text-muted" style="font-size: 11.5px; display: block;">Remaining</span>
                <strong class="tabular-nums" style="font-size: 14px;"><?= formatINR($g['remaining']) ?></strong>
            </div>
            <div class="text-right">
                <span class="text-muted" style="font-size: 11.5px; display: block;">Target</span>
                <strong class="tabular-nums text-muted" style="font-size: 14px;"><?= formatINR($g['target_amount']) ?></strong>
            </div>
        </div>

        <div class="sub-surface-box" style="margin-bottom: 14px; font-size: 12.5px; display: flex; flex-direction: column; gap: 6px;">
            <div style="display: flex; justify-content: space-between;">
                <span class="text-muted">Est. Completion</span>
                <strong><?= e($g['estimated_date']) ?></strong>
            </div>
            <?php if (!empty($g['target_date'])): ?>
            <div style="display: flex; justify-content: space-between;">
                <span class="text-muted">Target Date</span>
                <strong><?= date('d M Y', strtotime($g['target_date'])) ?></strong>
            </div>
            <?php endif; ?>
            <div style="display: flex; justify-content: space-between;">
                <span class="text-muted">Monthly Plan</span>
                <strong class="tabular-nums"><?= formatINR($g['monthly_contribution']) ?>/mo</strong>
            </div>
            <div style="display: flex; justify-content: space-between;">
                <span class="text-muted">Daily Equivalent</span>
                <strong class="tabular-nums"><?= formatINR($g['daily_savings']) ?>/day</strong>
            </div>
        </div>

        <div style="display: flex; gap: 8px; align-items: center; margin-top: auto;">
            <button type="button" class="btn-primary-custom btn-sm-custom" style="flex: 1;"
                    onclick='openAddContributionModal(<?= (int)$g['id'] ?>, <?= htmlspecialchars(json_encode($g['name']), ENT_QUOTES, "UTF-8") ?>)'>
                <i class="fas fa-plus" aria-hidden="true"></i> Add Funds
            </button>
            <button type="button" class="btn-table-action edit" title="Edit goal" aria-label="Edit goal"
                    onclick='openEditGoalModal(<?= htmlspecialchars(json_encode($g), ENT_QUOTES, "UTF-8") ?>)'>
                <i class="fas fa-edit" aria-hidden="true"></i>
            </button>
            <form method="POST" action="" onsubmit="return confirm('Delete this goal?');">
                <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                <input type="hidden" name="action" value="delete_goal">
                <input type="hidden" name="goal_id" value="<?= (int)$g['id'] ?>">
                <button type="submit" class="btn-table-action delete" title="Delete goal" aria-label="Delete goal">
                    <i class="fas fa-trash" aria-hidden="true"></i>
                </button>
            </form>
        </div>
    </article>
    <?php endforeach; endif; ?>
</section>

<script>
function openAddGoalModal() {
    const html = `
        <form method="POST" action="">
            <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
            <input type="hidden" name="action" value="add_goal">

            <div class="form-group-custom">
                <label for="addGoalName">Goal / Item Name <span class="required-mark">*</span></label>
                <div class="input-icon-wrap">
                    <i class="fas fa-bullseye" aria-hidden="true"></i>
                    <input id="addGoalName" type="text" name="name" placeholder="e.g. Emergency Fund, Laptop" required>
                </div>
            </div>

            <div class="form-grid-2">
                <div class="form-group-custom">
                    <label for="addGoalTarget">Target Amount (₹) <span class="required-mark">*</span></label>
                    <div class="input-icon-wrap">
                        <i class="fas fa-rupee-sign" aria-hidden="true"></i>
                        <input id="addGoalTarget" type="number" step="0.01" min="1" name="target_amount" placeholder="50000" required>
                    </div>
                </div>
                <div class="form-group-custom">
                    <label for="addGoalSaved">Initial Saved (₹)</label>
                    <div class="input-icon-wrap">
                        <i class="fas fa-rupee-sign" aria-hidden="true"></i>
                        <input id="addGoalSaved" type="number" step="0.01" min="0" name="saved_amount" value="0">
                    </div>
                </div>
            </div>

            <div class="form-grid-2">
                <div class="form-group-custom">
                    <label for="addGoalMonthly">Monthly Contribution (₹)</label>
                    <div class="input-icon-wrap">
                        <i class="fas fa-piggy-bank" aria-hidden="true"></i>
                        <input id="addGoalMonthly" type="number" step="0.01" min="0" name="monthly_contribution" placeholder="2500">
                    </div>
                </div>
                <div class="form-group-custom">
                    <label for="addGoalDate">Target Date</label>
                    <input id="addGoalDate" type="date" name="target_date">
                </div>
            </div>

            <div class="form-grid-2">
                <div class="form-group-custom">
                    <label for="addGoalPrio">Priority</label>
                    <select id="addGoalPrio" name="priority">
                        <option value="high">High</option>
                        <option value="medium" selected>Medium</option>
                        <option value="low">Low</option>
                        <option value="critical">Critical</option>
                    </select>
                </div>
                <div class="form-group-custom">
                    <label for="addGoalColor">Color Accent</label>
                    <select id="addGoalColor" name="color">
                        <option value="#4F46E5" selected>Indigo</option>
                        <option value="#059669">Emerald</option>
                        <option value="#D97706">Amber</option>
                        <option value="#0284C7">Sky Blue</option>
                        <option value="#7C3AED">Violet</option>
                    </select>
                </div>
            </div>

            <div class="form-group-custom">
                <label for="addGoalIcon">Icon</label>
                <select id="addGoalIcon" name="icon">
                    <option value="fa-bullseye">Target / General</option>
                    <option value="fa-tablet-alt">Tablet / Tech</option>
                    <option value="fa-laptop">Laptop</option>
                    <option value="fa-tshirt">Appliance</option>
                    <option value="fa-fire">Home Appliance</option>
                    <option value="fa-car">Vehicle</option>
                    <option value="fa-plane">Travel / Vacation</option>
                    <option value="fa-shield-alt">Emergency Fund</option>
                </select>
            </div>

            <button type="submit" class="btn-primary-custom btn-full">
                <i class="fas fa-check" aria-hidden="true"></i> Create Goal
            </button>
        </form>
    `;
    window.openModal('Create Financial Goal', html);
}

function openAddContributionModal(goalId, goalName) {
    const html = `
        <form method="POST" action="">
            <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
            <input type="hidden" name="action" value="add_contribution">
            <input type="hidden" name="goal_id" value="${parseInt(goalId, 10) || 0}">

            <p class="text-muted" style="margin-bottom: 14px;">
                Adding funds towards <strong>${escapeHtml(goalName)}</strong>
            </p>

            <div class="form-grid-2">
                <div class="form-group-custom">
                    <label for="contribAmt">Deposit Amount (₹) <span class="required-mark">*</span></label>
                    <div class="input-icon-wrap">
                        <i class="fas fa-rupee-sign" aria-hidden="true"></i>
                        <input id="contribAmt" type="number" step="0.01" min="0.01" name="amount" placeholder="0.00" required>
                    </div>
                </div>
                <div class="form-group-custom">
                    <label for="contribDate">Date <span class="required-mark">*</span></label>
                    <input id="contribDate" type="date" name="contribution_date" value="<?= date('Y-m-d') ?>" required>
                </div>
            </div>

            <div class="form-group-custom">
                <label for="contribNote">Notes (optional)</label>
                <input id="contribNote" type="text" name="notes" placeholder="Salary savings, bonus deposit...">
            </div>

            <button type="submit" class="btn-success-custom btn-full">
                <i class="fas fa-plus" aria-hidden="true"></i> Save Contribution
            </button>
        </form>
    `;
    window.openModal('Add Savings — ' + goalName, html);
}

function openEditGoalModal(goal) {
    if (!goal) return;
    const priorities = ['critical', 'high', 'medium', 'low'];
    const prioOptions = priorities.map(p => `<option value="${p}" ${goal.priority === p ? 'selected' : ''}>${p.charAt(0).toUpperCase() + p.slice(1)}</option>`).join('');

    const colors = [
        { val: '#4F46E5', label: 'Indigo' },
        { val: '#3b82f6', label: 'Blue' },
        { val: '#059669', label: 'Emerald' },
        { val: '#10b981', label: 'Green' },
        { val: '#D97706', label: 'Amber' },
        { val: '#f59e0b', label: 'Gold' },
        { val: '#0284C7', label: 'Sky Blue' },
        { val: '#7C3AED', label: 'Violet' }
    ];
    const colorOptions = colors.map(c => `<option value="${c.val}" ${goal.color && goal.color.toLowerCase() === c.val.toLowerCase() ? 'selected' : ''}>${c.label}</option>`).join('');

    const icons = [
        { val: 'fa-bullseye', label: 'Target / General' },
        { val: 'fa-tablet-alt', label: 'Tablet / Tech' },
        { val: 'fa-laptop', label: 'Laptop' },
        { val: 'fa-tshirt', label: 'Appliance' },
        { val: 'fa-fire', label: 'Home Appliance' },
        { val: 'fa-car', label: 'Vehicle' },
        { val: 'fa-plane', label: 'Travel / Vacation' },
        { val: 'fa-shield-alt', label: 'Emergency Fund' }
    ];
    const iconOptions = icons.map(i => `<option value="${i.val}" ${goal.icon === i.val ? 'selected' : ''}>${i.label}</option>`).join('');

    const html = `
        <form method="POST" action="">
            <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
            <input type="hidden" name="action" value="edit_goal">
            <input type="hidden" name="goal_id" value="${parseInt(goal.id, 10) || 0}">

            <div class="form-group-custom">
                <label for="editGoalName">Goal / Item Name <span class="required-mark">*</span></label>
                <div class="input-icon-wrap">
                    <i class="fas fa-bullseye" aria-hidden="true"></i>
                    <input id="editGoalName" type="text" name="name" value="${escapeHtml(goal.name || '')}" required>
                </div>
            </div>

            <div class="form-grid-2">
                <div class="form-group-custom">
                    <label for="editGoalTarget">Target Amount (₹) <span class="required-mark">*</span></label>
                    <div class="input-icon-wrap">
                        <i class="fas fa-rupee-sign" aria-hidden="true"></i>
                        <input id="editGoalTarget" type="number" step="0.01" min="1" name="target_amount" value="${escapeHtml(goal.target_amount)}" required>
                    </div>
                </div>
                <div class="form-group-custom">
                    <label for="editGoalSaved">Saved Amount (₹)</label>
                    <div class="input-icon-wrap">
                        <i class="fas fa-rupee-sign" aria-hidden="true"></i>
                        <input id="editGoalSaved" type="number" step="0.01" min="0" name="saved_amount" value="${escapeHtml(goal.saved_amount)}">
                    </div>
                </div>
            </div>

            <div class="form-grid-2">
                <div class="form-group-custom">
                    <label for="editGoalMonthly">Monthly Contribution (₹)</label>
                    <div class="input-icon-wrap">
                        <i class="fas fa-piggy-bank" aria-hidden="true"></i>
                        <input id="editGoalMonthly" type="number" step="0.01" min="0" name="monthly_contribution" value="${escapeHtml(goal.monthly_contribution)}">
                    </div>
                </div>
                <div class="form-group-custom">
                    <label for="editGoalDate">Target Date</label>
                    <input id="editGoalDate" type="date" name="target_date" value="${escapeHtml(goal.target_date || '')}">
                </div>
            </div>

            <div class="form-grid-2">
                <div class="form-group-custom">
                    <label for="editGoalPrio">Priority</label>
                    <select id="editGoalPrio" name="priority">${prioOptions}</select>
                </div>
                <div class="form-group-custom">
                    <label for="editGoalColor">Color Accent</label>
                    <select id="editGoalColor" name="color">${colorOptions}</select>
                </div>
            </div>

            <div class="form-group-custom">
                <label for="editGoalIcon">Icon</label>
                <select id="editGoalIcon" name="icon">${iconOptions}</select>
            </div>

            <div class="form-group-custom">
                <label for="editGoalNotes">Notes (optional)</label>
                <textarea id="editGoalNotes" name="notes" rows="2">${escapeHtml(goal.notes || '')}</textarea>
            </div>

            <button type="submit" class="btn-primary-custom btn-full">
                <i class="fas fa-save" aria-hidden="true"></i> Update Goal
            </button>
        </form>
    `;
    window.openModal('Edit Financial Goal', html);
}
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>
