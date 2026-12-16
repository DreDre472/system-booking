<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Task;
use App\Models\TaskMonitoring;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReportAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_reports_expenses_and_catalog_are_admin_only(): void
    {
        $staff = User::factory()->create(['role' => User::ROLE_REQUESTER]);

        $this->actingAs($staff)->get(route('reports.index'))->assertForbidden();
        $this->actingAs($staff)->get(route('reports.export', ['type' => 'clients']))->assertForbidden();
        $this->actingAs($staff)->get(route('reports.export.pdf', ['type' => 'clients']))->assertForbidden();
        $this->actingAs($staff)->get(route('expenses.index'))->assertForbidden();
        $this->actingAs($staff)->get(route('expenses.pdf'))->assertForbidden();
        $this->actingAs($staff)->get(route('expense-catalog.index'))->assertForbidden();
        $this->actingAs($staff)->post(route('expense-catalog.store'), [
            'name' => 'Restricted Item',
            'default_amount' => '1.00',
        ])->assertForbidden();

        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $this->actingAs($admin)->get(route('reports.index'))->assertOk();
        $this->actingAs($admin)->get(route('expenses.index'))->assertOk();
        $this->actingAs($admin)->get(route('expense-catalog.index'))->assertOk();
    }

    public function test_booking_report_date_filter_uses_received_date_and_rejects_reversed_ranges(): void
    {
        [$client, $task] = $this->createClientAndTask();
        $otherClient = Client::create([
            'client_name' => 'Created Date Client',
            'address' => 'Test Address',
            'tin' => '987654321',
            'tel_phone_number' => '09123456780',
        ]);
        TaskMonitoring::create([
            'date_task_received' => '2026-03-15',
            'client_id' => $client->id,
            'task_id' => $task->id,
            'assigned_responsible_person_id' => $client->id,
            'submission_status' => 'pending',
            'created_at' => '2026-05-01 10:00:00',
        ]);
        TaskMonitoring::create([
            'date_task_received' => '2026-04-15',
            'client_id' => $otherClient->id,
            'task_id' => $task->id,
            'assigned_responsible_person_id' => $otherClient->id,
            'submission_status' => 'pending',
            'created_at' => '2026-03-01 10:00:00',
        ]);
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $this->actingAs($admin)
            ->get(route('reports.index', [
                'type' => 'bookings',
                'from' => '2026-03-01',
                'to' => '2026-03-31',
            ]))
            ->assertOk()
            ->assertSee('Booking Records')
            ->assertSee('Received Date Client')
            ->assertDontSee('Created Date Client');

        $this->actingAs($admin)
            ->get(route('reports.index', [
                'type' => 'bookings',
                'from' => '2026-04-01',
                'to' => '2026-03-01',
            ]))
            ->assertStatus(422);
    }

    public function test_responsible_contact_report_counts_the_client_contact_assignment(): void
    {
        [$client, $task] = $this->createClientAndTask();
        TaskMonitoring::create([
            'date_task_received' => '2026-03-15',
            'client_id' => $client->id,
            'task_id' => $task->id,
            'assigned_responsible_person_id' => $client->id,
            'submission_status' => 'pending',
        ]);
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $this->actingAs($admin)
            ->get(route('reports.index', ['type' => 'staff']))
            ->assertOk()
            ->assertSee('Responsible Contact Workload')
            ->assertSee('Client Contact')
            ->assertSee('1');
    }

    public function test_csv_export_prefixes_cells_that_could_be_spreadsheet_formulas(): void
    {
        Client::create([
            'client_name' => '=HYPERLINK("https://example.invalid","open")',
            'address' => 'Test Address',
            'tin' => '123456789',
            'tel_phone_number' => '09123456789',
        ]);
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $response = $this->actingAs($admin)
            ->get(route('reports.export', ['type' => 'clients']))
            ->assertDownload();

        $this->assertStringContainsString(
            "'=HYPERLINK",
            $response->streamedContent(),
        );
    }

    /**
     * @return array{Client, Task}
     */
    private function createClientAndTask(): array
    {
        $client = Client::create([
            'client_name' => 'Received Date Client',
            'contact_person' => 'Client Contact',
            'address' => 'Test Address',
            'tin' => '123456789',
            'tel_phone_number' => '09123456789',
        ]);
        $task = Task::create([
            'agency' => 'Test Agency',
            'task_name' => 'Test Task',
        ]);

        return [$client, $task];
    }
}
