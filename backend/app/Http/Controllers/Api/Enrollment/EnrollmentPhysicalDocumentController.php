<?php

namespace App\Http\Controllers\Api\Enrollment;

use App\Http\Controllers\Controller;
use App\Services\Enrollment\EnrollmentPhysicalDocumentService;
use Illuminate\Http\Request;

/** Registrar: schedules for first-time applicants to hand in original documents, and the check-in. */
class EnrollmentPhysicalDocumentController extends Controller
{
    public function __construct(private EnrollmentPhysicalDocumentService $physical) {}

    private function ok($data, int $status = 200)
    {
        return response()->json(['success' => true, 'data' => $data], $status);
    }

    public function index(Request $r)
    {
        $in = $r->validate(['period_id' => 'nullable|integer']);

        return $this->ok($this->physical->overview($r->user(), isset($in['period_id']) ? (int) $in['period_id'] : null));
    }

    public function store(Request $r)
    {
        return $this->ok($this->physical->saveSession($r->user(), $r->all()), 201);
    }

    public function update(Request $r, int $id)
    {
        return $this->ok($this->physical->saveSession($r->user(), $r->except('period_id'), $id));
    }

    public function cancel(Request $r, int $id)
    {
        return $this->ok($this->physical->cancelSession($r->user(), $id, $r->all()));
    }

    public function roster(Request $r, int $id)
    {
        return $this->ok($this->physical->roster($r->user(), $id));
    }

    public function assign(Request $r, int $id)
    {
        return $this->ok($this->physical->assign($r->user(), $id, $r->all()));
    }

    public function unassign(Request $r, int $application)
    {
        $this->physical->unassign($r->user(), $application, $r->all());

        return $this->ok(['removed' => true]);
    }

    public function receive(Request $r, int $application)
    {
        return $this->ok($this->physical->receive($r->user(), $application, $r->all()));
    }
}
