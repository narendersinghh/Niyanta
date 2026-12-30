<?php
namespace Modules\Projects\Controllers;
use Core\{Controller, Response};
use Modules\Projects\Services\Morning;

/** Morning summary: finished, late, stuck and due today for whoever manages projects or people (Morning decides what they see). */
final class SummaryController extends Controller {
  public function index(): Response {
    $r = Morning::forUser($this->user(), $this->request->str('date') ?: null, true) ?? $this->abort(403, 'The morning summary is for people who run a project or have direct reports.');
    return $this->view('projects::summary/index', ['title' => 'Morning summary', 'r' => $r, 'styles' => ['css/projects.css'], 'scripts' => ['js/projects.js']]); } }
