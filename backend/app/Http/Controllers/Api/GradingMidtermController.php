<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\GradeSheet;
use App\Services\Grading\GradingMidtermService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/** Midterm grade submission (Professor) and review/publication (Registrar or Admin). */
class GradingMidtermController extends Controller
{
    public function __construct(private readonly GradingMidtermService $midterms) {}

    public function submit(Request $request, GradeSheet $gradeSheet)
    {
        $input = $request->validate(['version' => 'required|integer|min:1']);

        return $this->ok($this->midterms->submit($request->user(), $gradeSheet, (int) $input['version']));
    }

    public function index(Request $request)
    {
        $input = $request->validate(['midterm_status' => 'nullable|in:submitted,approved,published']);

        return $this->ok($this->midterms->list($input));
    }

    public function review(Request $request, GradeSheet $gradeSheet, string $action)
    {
        abort_unless(in_array($action, ['approve', 'return'], true), 404);
        $input = $request->validate(['version' => 'required|integer|min:1', 'reason' => $action === 'return' ? 'required|string|min:3|max:2000' : 'nullable|string|max:2000']);

        return $this->ok($this->midterms->review($request->user(), $gradeSheet, $action, (int) $input['version'], $input['reason'] ?? null));
    }

    public function publish(Request $request, GradeSheet $gradeSheet)
    {
        $input = $request->validate(['version' => 'required|integer|min:1', 'release_at' => 'nullable|date']);

        return $this->ok($this->midterms->publish($request->user(), $gradeSheet, (int) $input['version'], isset($input['release_at']) ? Carbon::parse($input['release_at']) : null));
    }

    private function ok(mixed $data)
    {
        return response()->json(['success' => true, 'data' => $data])->header('Cache-Control', 'private, no-store');
    }
}
