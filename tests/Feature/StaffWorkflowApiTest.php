<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class StaffWorkflowApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_staff_can_record_one_open_shift_and_administrators_can_filter_records(): void
    {
        $this->seed(DatabaseSeeder::class);
        $staff = $this->staff('frontdesk');
        $this->travelTo(now('UTC')->setDate(2026, 12, 14)->setTime(23, 20));
        $this->getJson('/api/v1/attendance/mine')->assertUnauthorized();
        $this->actingAs($staff);
        $saved = $this->command('/attendance/clock-in', key: 'synthetic-staff-shift-1')
            ->assertCreated()->assertJsonPath('data.user_id', $staff->id)->json('data');
        $this->command('/attendance/clock-in', key: 'synthetic-staff-shift-1')->assertOk()
            ->assertHeader('Idempotency-Replayed', 'true')->assertJsonPath('data.id', $saved['id']);
        $this->command('/attendance/clock-in')->assertConflict();
        $this->command('/attendance/clock-out', ['attendance_id' => $saved['id'] + 1])->assertConflict();
        $this->getJson('/api/v1/attendance/mine')->assertOk()->assertJsonPath('current.id', $saved['id']);
        $this->getJson('/api/v1/attendance/records')->assertForbidden();

        $this->travel(6)->hours();
        $this->command('/attendance/clock-out', ['attendance_id' => $saved['id']], 'synthetic-clock-out-key')
            ->assertOk()->assertJsonPath('data.version', 2);
        $this->command('/attendance/clock-out', ['attendance_id' => $saved['id']], 'synthetic-clock-out-key')->assertOk()
            ->assertHeader('Idempotency-Replayed', 'true');
        $this->getJson('/api/v1/attendance/mine')->assertOk()->assertJsonPath('current', null);
        $replacement = $this->command('/attendance/clock-in')->assertCreated()->json('data.id');
        $this->command('/attendance/clock-out', ['attendance_id' => $saved['id']])->assertConflict();
        $this->getJson('/api/v1/attendance/mine')->assertOk()->assertJsonPath('current.id', $replacement);
        $this->assertDatabaseCount('staff_attendance', 2);

        $this->actingAs($this->staff('doctor'))->getJson('/api/v1/attendance/mine')->assertOk()->assertJsonPath('total', 0);
        $this->actingAs($this->staff('admin'));
        $this->getJson('/api/v1/attendance/records?from=2026-12-14&to=2026-12-14')->assertOk()->assertJsonPath('total', 0);
        $this->getJson('/api/v1/attendance/records?from=2026-12-15&to=2026-12-15&q='.urlencode($staff->staff_code))
            ->assertOk()->assertJsonPath('total', 2);
    }

    public function test_doctors_own_help_desk_requests_and_administrators_review_them(): void
    {
        $this->seed(DatabaseSeeder::class);
        $doctor = $this->staff('doctor');
        $this->actingAs($this->staff('frontdesk'));
        $this->command('/help-desk/messages', ['message' => 'Synthetic message'])->assertForbidden();
        $this->actingAs($doctor);
        $message = $this->command('/help-desk/messages', ['message' => 'Synthetic private support message'], 'synthetic-helpdesk-message')
            ->assertCreated()->assertJsonPath('data.kind', 'message')->json('data');
        $this->command('/help-desk/messages', ['message' => 'Synthetic private support message'], 'synthetic-helpdesk-message')
            ->assertOk()->assertHeader('Idempotency-Replayed', 'true');
        $this->command('/help-desk/messages', ['message' => 'Different message'], 'synthetic-helpdesk-message')->assertConflict();
        $restriction = $this->command('/help-desk/restrictions')->assertCreated()->json('data');
        $this->command('/help-desk/restrictions')->assertConflict();
        $this->getJson('/api/v1/help-desk/mine')->assertOk()->assertJsonPath('pending_restriction.id', $restriction['id']);
        $this->getJson('/api/v1/help-desk/queue')->assertForbidden();

        $this->actingAs($this->staff('doctor'));
        $this->getJson('/api/v1/help-desk/mine')->assertOk()->assertJsonPath('total', 0);
        $this->command('/help-desk/'.$restriction['id'].'/cancel', ['version' => 1])->assertNotFound();
        $this->actingAs($doctor);
        $this->command('/help-desk/'.$restriction['id'].'/cancel', ['version' => 1])->assertOk()->assertJsonPath('data.status', 'cancelled');
        $next = $this->command('/help-desk/restrictions')->assertCreated()->json('data');
        $this->assertTrue($doctor->fresh()->is_active);

        $this->actingAs($this->staff('admin'));
        $this->getJson('/api/v1/help-desk/queue?status=pending')->assertOk()->assertJsonPath('total', 2);
        $this->command('/help-desk/'.$message['id'].'/review', ['version' => 1, 'status' => 'resolved', 'response' => 'Synthetic reply'])
            ->assertOk()->assertJsonPath('data.response', 'Synthetic reply');
        $this->command('/help-desk/'.$next['id'].'/review', ['version' => 1, 'status' => 'declined', 'response' => 'Synthetic decision'])
            ->assertOk()->assertJsonPath('data.status', 'declined');
        $this->actingAs($doctor);
        $this->getJson('/api/v1/help-desk/mine?status=resolved')->assertOk()->assertJsonPath('data.0.response', 'Synthetic reply');
        $this->getJson('/api/v1/help-desk/mine')->assertOk()->assertJsonPath('pending_restriction', null);
        $this->assertTrue($doctor->fresh()->is_active);
        $this->assertStringNotContainsString('Synthetic private support message', DB::table('audit_events')->pluck('safe_summary')->implode(' '));
    }

    private function staff(string $role): User
    {
        $user = User::factory()->create(['staff_code' => 'TEST-'.fake()->unique()->numerify('######')]);
        $user->roles()->attach(Role::query()->where('code', $role)->firstOrFail());

        return $user;
    }

    private function command(string $path, array $body = [], ?string $key = null): TestResponse
    {
        return $this->postJson('/api/v1'.$path, $body, [
            'Idempotency-Key' => $key ?? (string) \Illuminate\Support\Str::uuid(),
        ]);
    }
}
