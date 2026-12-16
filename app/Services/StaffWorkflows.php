<?php

namespace App\Services;

use App\Exceptions\WriteConflict;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use stdClass;

class StaffWorkflows
{
    private const COMMANDS = [
        'api.v1.attendance.clock-in', 'api.v1.attendance.clock-out',
        'api.v1.help-desk.message', 'api.v1.help-desk.restriction',
        'api.v1.help-desk.cancel', 'api.v1.help-desk.review',
    ];

    public function __construct(private AuditTrail $audit) {}

    public static function isCommand(string $route): bool
    {
        return in_array($route, self::COMMANDS, true);
    }

    public static function resourceType(Request $request): string
    {
        return $request->routeIs('api.v1.attendance.*') ? 'staff_attendance' : 'help_desk_request';
    }

    public static function isDoctor(User $actor): bool
    {
        return $actor->roles()->where('code', 'doctor')->exists();
    }

    public function authorize(Request $request, User $actor): void
    {
        if ($request->routeIs('api.v1.help-desk.review')) {
            Gate::forUser($actor)->authorize('staff.manage');
        } elseif ($request->routeIs('api.v1.help-desk.*')) {
            abort_unless(self::isDoctor($actor), 403);
        }
    }

    public function attendance(?int $staffId, ?string $from = null, ?string $to = null, string $search = ''): Builder
    {
        $query = DB::table('staff_attendance as records')->join('users', 'users.id', '=', 'records.user_id')
            ->select('records.*', 'users.name as staff_name', 'users.staff_code');
        if ($staffId !== null) {
            $query->where('records.user_id', $staffId);
        }
        if ($from !== null) {
            $query->where('records.clock_in_at', '>=', CarbonImmutable::parse($from, 'Africa/Lagos')->utc()->format('Y-m-d H:i:s.u'));
        }
        if ($to !== null) {
            $query->where('records.clock_in_at', '<', CarbonImmutable::parse($to, 'Africa/Lagos')->addDay()->utc()->format('Y-m-d H:i:s.u'));
        }
        if ($search !== '') {
            $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($search)).'%';
            $query->where(fn (Builder $q): Builder => $q->whereRaw("LOWER(users.name) LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereRaw("LOWER(users.staff_code) LIKE ? ESCAPE '!'", [$pattern]));
        }

        return $query;
    }

    public function helpDesk(?int $staffId): Builder
    {
        $query = DB::table('staff_help_desk_requests as records')->join('users', 'users.id', '=', 'records.user_id')
            ->select('records.*', 'users.name as staff_name');

        return $staffId === null ? $query : $query->where('records.user_id', $staffId);
    }

    public function writeAttendance(Request $request, array $data): JsonResponse
    {
        $actor = $request->user('web')->id;
        $current = DB::table('staff_attendance')->where('user_id', $actor)->where('open_slot', true)->lockForUpdate()->first();
        $clockIn = $request->routeIs('api.v1.attendance.clock-in');
        $now = now('UTC');
        if ($clockIn) {
            if ($current !== null) {
                throw new WriteConflict('already_clocked_in', 'Clock out of your current shift first.');
            }
            $id = DB::table('staff_attendance')->insertGetId([
                'user_id' => $actor, 'clock_in_at' => $now->format('Y-m-d H:i:s.u'), 'open_slot' => true,
            ]);
        } else {
            if ($current === null || (int) $current->id !== (int) $data['attendance_id']) {
                throw new WriteConflict('attendance_changed', 'Reload your current shift before clocking out.');
            }
            $id = $current->id;
            $clockOut = $now->max(CarbonImmutable::parse($current->clock_in_at, 'UTC'));
            DB::table('staff_attendance')->where('id', $id)->update([
                'clock_out_at' => $clockOut->format('Y-m-d H:i:s.u'), 'open_slot' => null, 'version' => 2,
            ]);
        }
        $this->audit->record($clockIn ? 'attendance.clocked_in' : 'attendance.clocked_out', $actor, 'staff_attendance', $id);

        return response()->json(['data' => $this->attendanceRecord($this->attendance($actor)->where('records.id', $id)->firstOrFail())], $clockIn ? 201 : 200);
    }

    public function writeHelpDesk(Request $request, array $data): JsonResponse
    {
        $actor = $request->user('web')->id;
        $review = $request->routeIs('api.v1.help-desk.review');
        $cancel = $request->routeIs('api.v1.help-desk.cancel');
        $now = now('UTC')->format('Y-m-d H:i:s.u');
        if ($review || $cancel) {
            $id = $request->route('helpDeskRequest');
            $query = DB::table('staff_help_desk_requests')->where('id', $id);
            if ($cancel) {
                $query->where('user_id', $actor)->where('kind', 'restriction');
            }
            $record = $query->lockForUpdate()->firstOrFail();
            if ($record->status !== 'pending' || (int) $record->version !== (int) $data['version']) {
                throw new WriteConflict('help_desk_changed', 'This request has changed. Reload it before continuing.');
            }
            if ($review && $record->kind === 'message' && $data['status'] === 'declined') {
                throw \Illuminate\Validation\ValidationException::withMessages(['status' => ['Use Resolved for a support message.']]);
            }
            $query->update([
                'status' => $cancel ? 'cancelled' : $data['status'], 'response' => $data['response'] ?? null,
                'reviewed_by' => $review ? $actor : null, 'closed_at' => $now,
                'pending_restriction' => null, 'version' => 2,
            ]);
            $action = $cancel ? 'help_desk.cancelled' : 'help_desk.reviewed';
        } else {
            $restriction = $request->routeIs('api.v1.help-desk.restriction');
            if ($restriction && DB::table('staff_help_desk_requests')->where('user_id', $actor)->where('pending_restriction', true)->exists()) {
                throw new WriteConflict('restriction_pending', 'You already have a pending restriction request.');
            }
            $id = DB::table('staff_help_desk_requests')->insertGetId([
                'user_id' => $actor, 'kind' => $restriction ? 'restriction' : 'message', 'status' => 'pending',
                'message' => $data['message'] ?? null, 'created_at' => $now, 'pending_restriction' => $restriction ? true : null,
            ]);
            $action = $restriction ? 'help_desk.restriction_requested' : 'help_desk.message_sent';
        }
        $this->audit->record($action, $actor, 'help_desk_request', (int) $id);

        return response()->json(['data' => $this->helpDeskRecord($this->helpDesk($review ? null : $actor)->where('records.id', $id)->firstOrFail())],
            $review || $cancel ? 200 : 201);
    }

    public function replay(Request $request, User $actor, stdClass $receipt): JsonResponse
    {
        $attendance = self::resourceType($request) === 'staff_attendance';
        $query = $attendance ? $this->attendance($actor->id)
            : $this->helpDesk($request->routeIs('api.v1.help-desk.review') ? null : $actor->id);
        $record = $query->where('records.id', $receipt->resource_id)->firstOrFail();
        if ((int) $record->version !== (int) $receipt->resource_version) {
            throw new WriteConflict('idempotency_outdated', 'The original save completed. Reload the latest record.');
        }

        return response()->json(['data' => $attendance ? $this->attendanceRecord($record) : $this->helpDeskRecord($record)]);
    }

    public function attendanceRecord(stdClass $row): array
    {
        return [
            'id' => (int) $row->id, 'user_id' => (int) $row->user_id, 'staff_name' => $row->staff_name, 'staff_code' => $row->staff_code,
            'clock_in_at' => $this->timestamp($row->clock_in_at), 'clock_out_at' => $this->timestamp($row->clock_out_at),
            'version' => (int) $row->version,
        ];
    }

    public function helpDeskRecord(stdClass $row): array
    {
        return [
            'id' => (int) $row->id, 'user_id' => (int) $row->user_id, 'staff_name' => $row->staff_name,
            'kind' => $row->kind, 'status' => $row->status, 'message' => $row->message, 'response' => $row->response,
            'created_at' => $this->timestamp($row->created_at), 'closed_at' => $this->timestamp($row->closed_at),
            'version' => (int) $row->version,
        ];
    }

    private function timestamp(?string $value): ?string
    {
        return $value === null ? null : CarbonImmutable::parse($value, 'UTC')->toISOString();
    }
}
