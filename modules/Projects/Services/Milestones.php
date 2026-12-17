<?php
namespace Modules\Projects\Services;
use Core\{Audit, DB, Validator};

/** Milestone create / edit shared by the web (MilestoneController) and the MCP tools; callers check ProjectAccess::canManageProject first. */
final class Milestones {
  public const STATUSES = ['pending' => 'Pending', 'in_progress' => 'In progress', 'completed' => 'Completed'];

  public static function input(array $in): array {
    $d = Validator::make($in, ['title' => 'required|max:190', 'description' => 'nullable|max:5000', 'due_date' => 'nullable|date', 'amount' => 'nullable|numeric|min:0|max:999999999999', 'status' => 'required|in:'.implode(',', array_keys(self::STATUSES))]);
    if (isset($d['amount']) && $d['amount'] === '') { $d['amount'] = null; }
    return $d; }

  /** New milestone at the end of project $pid; returns its id. */
  public static function create(int $pid, array $in): int {
    $d = self::input($in);
    $mid = DB::insert('milestones', $d + ['project_id' => $pid, 'completed_at' => $d['status'] === 'completed' ? date('Y-m-d H:i:s') : null, 'position' => (int) DB::value('SELECT IFNULL(MAX(position),0)+1 FROM milestones WHERE project_id=?', [$pid])]);
    Audit::log('projects.milestone.create', 'project', $pid, ['milestone_id' => $mid, 'title' => $d['title']]);
    return $mid; }

  /** Update milestone row $m. */
  public static function update(array $m, array $in): void {
    $d = self::input($in);
    $d['completed_at'] = $d['status'] === 'completed' ? ($m['completed_at'] ?? date('Y-m-d H:i:s')) : null;
    DB::update('milestones', $d, 'id=?', [(int) $m['id']]);
    Audit::log('projects.milestone.update', 'project', (int) $m['project_id'], ['milestone_id' => (int) $m['id']]); } }
