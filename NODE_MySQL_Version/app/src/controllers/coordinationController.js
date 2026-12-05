'use strict';

const salesTargetService = require('../services/salesTargetService'); // D-378
const { todayIst } = require('../helpers/dbDateTime');

const flash = require('../helpers/flash');
const auditLogRepository = require('../repositories/auditLogRepository');
const departmentRepository = require('../repositories/departmentRepository');
const departmentTaskRepository = require('../repositories/departmentTaskRepository');
const notificationRepository = require('../repositories/notificationRepository');
const orderRepository = require('../repositories/orderRepository');
const userRepository = require('../repositories/userRepository');
const activeDepartmentService = require('../services/activeDepartmentService');
const orderAccessService = require('../services/orderAccessService');

// Port of App\Controllers\CoordinationController. Owner decision D-214
// (2026-10-31), phase 4: the system coordinates — "My tasks" (the
// department's queue), one owner per department per order, the management
// cockpit, and the task due days in Admin.

/** The department codes whose work this person sees (null = every department). */
async function departmentsFor(req, userId) {
  return departmentTaskRepository.scopeFor(await activeDepartmentService.current(req, userId));
}

/**
 * D-268: a staff member with no current department membership (and no
 * Admin "Preview as") sees only the tasks on orders they own — never every
 * department's queue. Management (the cockpit permission: Admin, MD/ED,
 * directors, Order Coordinator) keeps the company-wide view.
 */
async function ownTasksOnly(req, userId) {
  if ((await activeDepartmentService.current(req, userId)) !== null || (await activeDepartmentService.preview(req)) !== null) return false;
  return !(req.permissions || {}).view_cockpit;
}

/** Only tasks on orders this person can open. */
/**
 * Only tasks on orders this person can open, whose page they can open (QA Round 11, R11-N12: a procurement page needs
 * Manage purchasing or Approve purchases), and — for "Approve the award" — only when this person may approve that award
 * (Approve purchases within the designation limit, or See purchase limits above the D-441 price limit; D-214 phase 3–4).
 */
async function visible(req, tasks) {
  const mayOpen = await orderAccessService.orderLinkChecker(req.user.id, req.permissions);
  const p = req.permissions || {};
  const out = [];
  for (const t of tasks) {
    if (!mayOpen(t.order_id)) continue;
    const m = String(t.link || '').match(/^\/procurement\/(\d+)/);
    if (!m) { out.push(t); continue; }
    if (t.task_key !== 'approve_purchase') {
      if (p.manage_purchasing || p.approve_purchases) out.push(t);
      continue;
    }
    if (!(p.manage_purchasing || p.approve_purchases || p.see_purchase_limits)) continue;
    const purchasingRepository = require('../repositories/purchasingRepository');
    const purchasingService = require('../services/purchasingService');
    const r = await purchasingRepository.find(Number(m[1]));
    if (!r || r.awarded_quote_id === null) continue;
    const value = purchasingService.awardValue({ unit_price_inr: r.awarded_unit_price_inr, gst_percent: r.awarded_gst_percent }, r.quantity);
    if ((await purchasingService.approvalRefusal(req, r, value)) === null) out.push(t);
  }
  return out;
}

/**
 * Owner decision D-320 (point 26): "My tasks (n)" in the left menu — the
 * number of tasks the My tasks page opens on for this person (the same
 * department scope, own-orders-only rule and order visibility). A failing
 * query never breaks the page around the menu.
 */
async function myTaskCount(req) {
  try {
    let tasks = await visible(req, await departmentTaskRepository.open(await departmentsFor(req, req.user.id)));
    if (await ownTasksOnly(req, req.user.id)) {
      tasks = tasks.filter((t) => Number(t.owner_id || 0) === Number(req.user.id));
    }
    return tasks.length;
  } catch (e) {
    require('../helpers/logger').error('MY_TASKS_COUNT', e);
    return 0;
  }
}

async function myTasks(req, res) {
  const ownOnly = await ownTasksOnly(req, req.user.id);
  const mine = ownOnly || req.query.show === 'mine';
  const all = await visible(req, await departmentTaskRepository.open(await departmentsFor(req, req.user.id)));
  const own = all.filter((t) => Number(t.owner_id || 0) === Number(req.user.id));
  const m = await activeDepartmentService.current(req, req.user.id);
  const p = await activeDepartmentService.preview(req);
  // App audit 5 Dec 2026 (owner "approve all", mockup a01): a Find box (order or task text) and a task-type
  // picker, the same on the list and the board. PHP twin: CoordinationController::myTasks.
  const f = filterTasks(mine ? own : all, typeof req.query.q === 'string' ? req.query.q : '', typeof req.query.type === 'string' ? req.query.type : '');
  const tasks = f.tasks;
  const common = {
    mine,
    ownOnly,
    acting: p ? `Preview: ${p.title} · ${p.department_name}` : (m ? activeDepartmentService.label(m) : null),
    counts: { department: all.length, mine: own.length },
    find: f.find,
    type: f.type,
    typeOptions: f.options,
  };
  // The Kanban UI template shows the queue as a board: escalated, overdue, due today, coming up.
  if (await require('../services/uiTemplateService').showsBoard(req)) {
    const today = require('../helpers/dbDateTime').todayIst();
    const columns = [
      { key: 'escalated', label: 'Escalated', rows: [] }, { key: 'overdue', label: 'Overdue', rows: [] },
      { key: 'today', label: 'Due today', rows: [] }, { key: 'upcoming', label: 'Coming up', rows: [] },
    ];
    for (const t of tasks) {
      const key = Number(t.escalated) === 1 ? 'escalated' : (Number(t.overdue) === 1 ? 'overdue' : (String(t.due_on) === today ? 'today' : 'upcoming'));
      columns.find((c) => c.key === key).rows.push(t);
    }
    res.renderView('coordination/my_tasks_kanban', { ...common, columns }, 'layout/base');
    return;
  }
  res.renderView('coordination/my_tasks', {
    ...common,
    tasks,
    groups: dueGroups(tasks, require('../helpers/dbDateTime').todayIst()),
    // Owner hard rule 2026-11-01: a Kanban user who switched to the list can switch back.
    kanbanUser: (await require('../services/uiTemplateService').resolve(req.user.ui_template_preference_id || null)) === 'kanban',
  }, 'layout/base');
}

/**
 * App audit 5 Dec 2026: keeps the tasks whose order, task, detail, department or owner holds every typed word,
 * and (when picked) only one kind of task. The picker lists the kinds of task in the queue shown.
 * Returns { tasks, find, type, options: [{ key, title }] } sorted by title.
 */
function filterTasks(tasks, find, type) {
  const text = String(find || '').slice(0, 100).trim();
  const byKey = {};
  for (const t of tasks) byKey[String(t.task_key)] = String(t.title);
  const options = Object.keys(byKey).map((key) => ({ key, title: byKey[key] }))
    .sort((a, b) => a.title.localeCompare(b.title, 'en', { numeric: true, sensitivity: 'base' }));
  const picked = Object.prototype.hasOwnProperty.call(byKey, String(type || '')) ? String(type) : '';
  const words = text.toLowerCase().split(/\s+/).filter(Boolean);
  const kept = tasks.filter((t) => {
    if (picked !== '' && String(t.task_key) !== picked) return false;
    const hay = [t.order_reference, t.title, t.subject, t.department_name, t.owner_name].map((v) => String(v || '')).join(' ').toLowerCase();
    return words.every((w) => hay.includes(w));
  });
  return { tasks: kept, find: text, type: picked, options };
}

/**
 * App audit 5 Dec 2026 (mockup a01): the list in three folds — Overdue (escalated too), Due this week (the next
 * 7 days) and Later — each still earliest due first.
 */
function dueGroups(tasks, today) {
  const end = new Date(`${today}T00:00:00`);
  end.setDate(end.getDate() + 6);
  const weekEnd = require('../helpers/dbDateTime').ymd(end);
  const groups = [
    { key: 'overdue', label: 'Overdue', rows: [] },
    { key: 'week', label: 'Due this week', rows: [] },
    { key: 'later', label: 'Later', rows: [] },
  ];
  for (const t of tasks) {
    const due = String(t.due_on || '').slice(0, 10);
    const key = (Number(t.overdue) === 1 || Number(t.escalated) === 1) ? 'overdue' : (due <= weekEnd ? 'week' : 'later');
    groups.find((g) => g.key === key).rows.push(t);
  }
  return groups;
}

async function cockpit(req, res) {
  // Owner decision D-379: Department = the rows of the viewer's departments only; Own = their departments'
  // rows with only the work they own; All = every department (as before).
  const reportAccess = require('../services/reportAccess');
  const level = await reportAccess.level('cockpit');
  const me = Number((req.user && req.user.id) || 0);
  const codes = (level === reportAccess.OWN || level === reportAccess.DEPARTMENT) ? await reportAccess.departmentCodes(me) : null;
  let tasks = await visible(req, await departmentTaskRepository.open(codes));
  if (level === reportAccess.OWN) {
    tasks = tasks.filter((t) => t.owner_id !== null && t.owner_id !== undefined && Number(t.owner_id) === me);
  }
  // D-269: every active department has a row, with zeros when it has no open work.
  const byDepartment = {};
  for (const d of await departmentRepository.departments(true)) {
    if (codes !== null && !codes.includes(String(d.code))) continue;
    byDepartment[String(d.name)] = { color: d.color, open: 0, overdue: 0, escalated: 0, unowned: 0 };
  }
  for (const t of tasks) {
    const key = String(t.department_name);
    byDepartment[key] = byDepartment[key] || { color: t.department_color, open: 0, overdue: 0, escalated: 0, unowned: 0 };
    byDepartment[key].open += 1;
    byDepartment[key].overdue += Number(t.overdue);
    byDepartment[key].escalated += Number(t.escalated);
    byDepartment[key].unowned += t.owner_id === null ? 1 : 0;
  }
  res.renderView('coordination/cockpit', {
    byDepartment,
    escalated: tasks.filter((t) => Number(t.escalated) === 1),
    supplierDelays: tasks.filter((t) => t.task_key === 'chase_supplier' && Number(t.overdue) === 1),
    ordersByStatus: await departmentTaskRepository.ordersByStatus(codes !== null ? await reportAccess.scopeSql('cockpit', 'o') : null),
    // Owner decision D-378: the sales target box — company target ON and manage_sales_targets;
    // its money lines only with view_price_buildup as well.
    // D-379: and only at the cockpit's All level (the company target is company-wide).
    salesTargets: salesTargetService.canManage(req.permissions) && codes === null ? await salesTargetService.cockpitBox(todayIst()) : null,
    salesTargetsMoney: salesTargetService.canSeeMoney(req.permissions),
  }, 'layout/base');
}

async function taskTypes(req, res) {
  res.renderView('coordination/task_types', { types: await departmentTaskRepository.types() }, 'layout/base');
}

async function updateTaskTypes(req, res) {
  const standard = (req.body && req.body.standard_days) || {};
  const escalate = (req.body && req.body.escalate_after_days) || {};
  const changes = [];
  for (const t of await departmentTaskRepository.types()) {
    const key = String(t.task_key);
    const s = String(standard[key] ?? '').trim();
    const e = String(escalate[key] ?? '').trim();
    if (!/^\d+$/.test(s) || !/^\d+$/.test(e) || Number(s) > 90 || Number(e) > 90) {
      flash.set(req, 'error', `Enter whole days from 0 to 90 for "${t.title}".`);
      res.redirect('/admin/task-types');
      return;
    }
    if (Number(s) !== Number(t.standard_days) || Number(e) !== Number(t.escalate_after_days)) {
      changes.push([key, Number(s), Number(e), t]);
    }
  }
  for (const [key, s, e, t] of changes) {
    await departmentTaskRepository.updateType(key, s, e);
    await auditLogRepository.log(req.user.id, 'TASK_TYPE_DAYS_UPDATED', 'department_task_types', null, key,
      `${t.standard_days} days, escalate after ${t.escalate_after_days}`, `${s} days, escalate after ${e}`);
  }
  flash.set(req, 'success', changes.length === 0 ? 'Nothing changed.' : `Task days saved (${changes.length} changed).`);
  res.redirect('/admin/task-types');
}

/** A department's manager (or MD/ED, Admin, the Order Coordinator) chooses who owns the order for that department. */
async function setOwner(req, res) {
  const orderId = parseInt(req.params.id, 10);
  const back = `/orders/${orderId}#department-owners`;
  const order = await orderRepository.find(orderId);
  if (!order) {
    res.status(404).send('Order not found.');
    return;
  }
  const department = await departmentRepository.findDepartment(parseInt(req.body.department_id, 10) || 0);
  const owner = await userRepository.findById(parseInt(req.body.user_id, 10) || 0);
  const mayFor = await departmentsFor(req, req.user.id);
  const candidates = department ? (await departmentTaskRepository.candidates(Number(department.id))).map((c) => Number(c.id)) : [];
  let error = null;
  if (!department) error = 'Choose the department.';
  else if (mayFor !== null && !mayFor.includes(String(department.code))) error = `You assign owners for your own department only — not ${department.name}.`;
  else if (!owner || !candidates.includes(Number(owner.id))) error = `Choose a person who works in ${department.name}.`;
  if (error !== null) {
    flash.set(req, 'error', error);
    res.redirect(back);
    return;
  }
  await departmentTaskRepository.setOwner(orderId, Number(department.id), Number(owner.id), req.user.id);
  await auditLogRepository.log(req.user.id, 'ORDER_DEPARTMENT_OWNER_SET', 'orders', orderId, department.code, null, String(owner.name));
  await notificationRepository.create(Number(owner.id), null, 'order_department_owner', orderId,
    `You now own order ${order.order_reference} for ${department.name} — its ${department.name} tasks are in My tasks.`);
  flash.set(req, 'success', `${owner.name} now owns this order for ${department.name}.`);
  res.redirect(back);
}

module.exports = { myTasks, myTaskCount, cockpit, taskTypes, updateTaskTypes, setOwner, filterTasks, dueGroups };
