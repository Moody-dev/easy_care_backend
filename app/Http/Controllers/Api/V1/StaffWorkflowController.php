<?php

namespace App\Http\Controllers\Api\V1;

use App\Services\AuditTrail;
use App\Services\IdempotentCommands;
use App\Services\StaffWorkflows;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class StaffWorkflowController
{
    public function attendance(Request $request, StaffWorkflows $staff, AuditTrail $audit): JsonResponse
    {
        $report = $request->routeIs('api.v1.attendance.report');
        $filters = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1'],
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d', Rule::when($request->filled('from'), 'after_or_equal:from')],
            'q' => ['sometimes', 'nullable', 'string', 'max:100'],
        ]);
        $actor = $request->user('web')->id;
        $staffId = $report ? null : $actor;
        $rows = $staff->attendance($staffId, $filters['from'] ?? null, $filters['to'] ?? null, trim($filters['q'] ?? ''))
            ->orderByDesc('records.clock_in_at')->orderByDesc('records.id')->paginate(20)
            ->through($staff->attendanceRecord(...));
        $current = $report ? null : $staff->attendance($actor)->where('records.open_slot', true)->first();
        $audit->record('attendance.viewed', $actor, 'staff_attendance');

        return response()->json($rows->toArray() + ['current' => $current === null ? null : $staff->attendanceRecord($current)]);
    }

    public function helpDesk(Request $request, StaffWorkflows $staff, AuditTrail $audit): JsonResponse
    {
        $queue = $request->routeIs('api.v1.help-desk.queue');
        $actor = $request->user('web');
        abort_unless($queue || StaffWorkflows::isDoctor($actor), 403);
        $filters = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1'],
            'status' => ['sometimes', Rule::in(['pending', 'resolved', 'declined', 'cancelled'])],
        ]);
        $query = $staff->helpDesk($queue ? null : $actor->id);
        if (isset($filters['status'])) {
            $query->where('records.status', $filters['status']);
        }
        $rows = $query->orderByDesc('records.id')->paginate(20)->through($staff->helpDeskRecord(...));
        $pending = $queue ? null : $staff->helpDesk($actor->id)->where('records.pending_restriction', true)->first();
        $audit->record('help_desk.viewed', $actor->id, 'help_desk_request');

        return response()->json($rows->toArray() + ['pending_restriction' => $pending === null ? null : $staff->helpDeskRecord($pending)]);
    }

    public function write(Request $request, StaffWorkflows $staff, IdempotentCommands $commands): JsonResponse
    {
        $staff->authorize($request, $request->user('web'));
        $rules = match ($request->route()->getName()) {
            'api.v1.attendance.clock-out' => ['attendance_id' => ['required', 'integer', 'min:1']],
            'api.v1.help-desk.message' => ['message' => ['required', 'string', 'max:4000']],
            'api.v1.help-desk.cancel' => ['version' => ['required', 'integer', 'in:1']],
            'api.v1.help-desk.review' => [
                'version' => ['required', 'integer', 'in:1'],
                'status' => ['required', Rule::in(['resolved', 'declined'])],
                'response' => ['required', 'string', 'max:2000'],
            ],
            default => [],
        };
        $unexpected = array_diff(array_keys($request->all()), array_keys($rules));
        if ($unexpected !== []) {
            throw ValidationException::withMessages(array_fill_keys($unexpected, ['This field cannot be supplied.']));
        }
        $data = $request->validate($rules);

        return $commands->run($request, fn (): JsonResponse => $request->routeIs('api.v1.attendance.*')
            ? $staff->writeAttendance($request, $data) : $staff->writeHelpDesk($request, $data));
    }
}
