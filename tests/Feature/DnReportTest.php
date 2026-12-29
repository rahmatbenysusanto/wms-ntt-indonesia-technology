<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\DnReport;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DnReportTest extends TestCase
{
    use RefreshDatabase;

    private function user(): User
    {
        return User::factory()->create([
            'username' => 'user' . User::count(),
            'role' => 'admin',
        ]);
    }

    private function report(array $attributes = []): DnReport
    {
        return DnReport::create([
            'no_dn' => 'DN-TEST-001',
            'status' => 'released',
            'created_by' => $this->user()->id,
            ...$attributes,
        ]);
    }

    public function test_store_creates_released_report(): void
    {
        $customer = Customer::create(['name' => 'PT Test', 'kota' => 'Surabaya']);

        $this->actingAs($this->user())
            ->postJson(route('inventory.dn-report.store'), [
                'no_dn' => 'DN-001',
                'no_sttb' => 'STTB-01',
                'customer_id' => $customer->id,
                'city' => $customer->kota,
            ])
            ->assertOk()
            ->assertJson(['status' => true]);

        $report = DnReport::first();
        $this->assertSame('DN-001', $report->no_dn);
        $this->assertSame('released', $report->status);
        $this->assertNotNull($report->released_at);
        $this->assertNotNull($report->released_by);
    }

    public function test_store_requires_at_least_one_document_number(): void
    {
        $this->actingAs($this->user())
            ->postJson(route('inventory.dn-report.store'), [])
            ->assertStatus(422);
    }

    public function test_status_must_advance_in_order(): void
    {
        $report = $this->report();

        $this->actingAs($this->user())
            ->postJson(route('inventory.dn-report.status'), ['id' => $report->id, 'status' => 'signed'])
            ->assertOk()
            ->assertJson(['status' => false]);

        $this->actingAs($this->user())
            ->postJson(route('inventory.dn-report.status'), ['id' => $report->id, 'status' => 'handed_to_movers'])
            ->assertOk()
            ->assertJson(['status' => true]);

        $report->refresh();
        $this->assertSame('handed_to_movers', $report->status);
        $this->assertNotNull($report->handed_to_movers_at);
    }

    public function test_signed_does_not_require_uploaded_scan(): void
    {
        Storage::fake('local');
        $report = $this->report(['status' => 'handed_to_movers']);
        $user = $this->user();

        // Scan upload is optional - advancing to signed must not require it.
        $this->actingAs($user)
            ->postJson(route('inventory.dn-report.status'), ['id' => $report->id, 'status' => 'on_delivery'])
            ->assertOk()
            ->assertJson(['status' => true]);

        $this->actingAs($user)
            ->postJson(route('inventory.dn-report.status'), ['id' => $report->id, 'status' => 'signed'])
            ->assertOk()
            ->assertJson(['status' => true]);

        $this->actingAs($user)
            ->post(route('inventory.dn-report.upload-scan'), [
                'id' => $report->id,
                'file' => UploadedFile::fake()->create('dn.pdf', 100, 'application/pdf'),
            ])
            ->assertOk()
            ->assertJson(['status' => true]);

        $dnFile = $report->files()->firstOrFail();
        $this->assertSame($report->no_dn, $dnFile->no_dn);
        Storage::disk('local')->assertExists('dn_scans/' . $dnFile->scan_file);

        $this->actingAs($user)
            ->postJson(route('inventory.dn-report.status'), ['id' => $report->id, 'status' => 'returned'])
            ->assertOk()
            ->assertJson(['status' => true]);

        $this->actingAs($user)
            ->postJson(route('inventory.dn-report.status'), ['id' => $report->id, 'status' => 'returned'])
            ->assertOk()
            ->assertJson(['status' => false]);
    }

    public function test_status_accepts_manual_date_and_pic(): void
    {
        Storage::fake('local');
        $report = $this->report(['status' => 'handed_to_movers', 'scan_file' => 'scan.pdf']);
        $user = $this->user();

        $this->actingAs($user)
            ->postJson(route('inventory.dn-report.status'), [
                'id' => $report->id,
                'status' => 'on_delivery',
                'at' => '2026-11-01 08:30',
                'pic' => 'Driver Joko',
            ])
            ->assertOk()
            ->assertJson(['status' => true]);

        $report->refresh();
        $this->assertSame('Driver Joko', $report->on_delivery_pic);

        $this->actingAs($user)
            ->postJson(route('inventory.dn-report.status'), [
                'id' => $report->id,
                'status' => 'signed',
                'at' => '2026-11-01 10:00',
                'pic' => 'Pak Budi',
            ])
            ->assertOk()
            ->assertJson(['status' => true]);

        $report->refresh();
        $this->assertSame('2026-11-01 10:00', $report->signed_at->format('Y-m-d H:i'));
        $this->assertSame('Pak Budi', $report->signed_pic);

        $this->actingAs($user)
            ->postJson(route('inventory.dn-report.status'), [
                'id' => $report->id,
                'status' => 'returned',
                'at' => '2026-11-03 15:00',
                'pic' => 'Client Jakarta',
            ])
            ->assertOk()
            ->assertJson(['status' => true]);

        $report->refresh();
        $this->assertSame('2026-11-03 15:00', $report->returned_at->format('Y-m-d H:i'));
        $this->assertSame('Client Jakarta', $report->received_by_name);
    }

    public function test_signed_pic_and_received_by_client_stage(): void
    {
        $report = $this->report(['status' => 'handed_to_movers']);
        $user = $this->user();

        $this->actingAs($user)
            ->postJson(route('inventory.dn-report.status'), ['id' => $report->id, 'status' => 'on_delivery'])
            ->assertOk()
            ->assertJson(['status' => true]);

        $this->actingAs($user)
            ->postJson(route('inventory.dn-report.status'), [
                'id' => $report->id,
                'status' => 'signed',
                'pic' => 'Pak Budi',
            ])
            ->assertOk()
            ->assertJson(['status' => true]);
        $this->assertSame('Pak Budi', $report->refresh()->signed_pic);

        foreach (['returned', 'received_by_client'] as $status) {
            $this->actingAs($user)
                ->postJson(route('inventory.dn-report.status'), ['id' => $report->id, 'status' => $status])
                ->assertOk()
                ->assertJson(['status' => true]);
        }

        $report->refresh();
        $this->assertSame('received_by_client', $report->status);
        $this->assertNotNull($report->received_by_client_at);
        $this->assertSame($user->id, $report->received_by_client_by);
        $this->assertNull($report->nextStatus());

        $this->actingAs($user)
            ->postJson(route('inventory.dn-report.status'), ['id' => $report->id, 'status' => 'received_by_client'])
            ->assertOk()
            ->assertJson(['status' => false]);
    }

    public function test_update_can_fill_pic_names(): void
    {
        $report = $this->report(['status' => 'signed']);

        $this->actingAs($this->user())
            ->postJson(route('inventory.dn-report.update'), [
                'id' => $report->id,
                'no_dn' => $report->no_dn,
                'signed_pic' => 'Bapak Bangi',
                'received_by_name' => 'Bapak Nur',
            ])
            ->assertOk()
            ->assertJson(['status' => true]);

        $report->refresh();
        $this->assertSame('Bapak Bangi', $report->signed_pic);
        $this->assertSame('Bapak Nur', $report->received_by_name);
    }

    public function test_store_accepts_manual_released_at(): void
    {
        $this->actingAs($this->user())
            ->postJson(route('inventory.dn-report.store'), [
                'no_dn' => 'DN-DATE-01',
                'released_at' => '2026-10-30 09:15',
            ])
            ->assertOk()
            ->assertJson(['status' => true]);

        $this->assertSame('2026-10-30 09:15', DnReport::first()->released_at->format('Y-m-d H:i'));
    }

    public function test_destroy_deletes_scan_files(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('dn_scans/scan-a.pdf', 'fake');
        Storage::disk('local')->put('dn_scans/scan-b.pdf', 'fake');

        $report = $this->report();
        $report->files()->create(['no_dn' => 'DN-A', 'scan_file' => 'scan-a.pdf']);
        $report->files()->create(['no_dn' => 'DN-B', 'scan_file' => 'scan-b.pdf']);

        $this->actingAs($this->user())
            ->delete(route('inventory.dn-report.destroy', ['id' => $report->id]))
            ->assertOk()
            ->assertJson(['status' => true]);

        $this->assertNull(DnReport::find($report->id));
        Storage::disk('local')->assertMissing('dn_scans/scan-a.pdf');
        Storage::disk('local')->assertMissing('dn_scans/scan-b.pdf');
    }

    public function test_uploads_two_dn_files_for_one_site(): void
    {
        Storage::fake('local');
        $report = $this->report(['no_dn' => 'DN-SITE-01']);
        $user = $this->user();

        foreach (['DN-SITE-01', 'DN-SITE-02'] as $noDn) {
            $this->actingAs($user)
                ->post(route('inventory.dn-report.upload-scan'), [
                    'id' => $report->id,
                    'no_dn' => $noDn,
                    'file' => UploadedFile::fake()->create($noDn . '.pdf', 100, 'application/pdf'),
                ])
                ->assertOk()
                ->assertJson(['status' => true]);
        }

        $this->assertSame(['DN-SITE-01', 'DN-SITE-02'], $report->files()->pluck('no_dn')->all());
        $this->assertCount(2, Storage::disk('local')->files('dn_scans'));
    }

    public function test_deletes_one_scan_keeps_others(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('dn_scans/scan-a.pdf', 'fake');
        Storage::disk('local')->put('dn_scans/scan-b.pdf', 'fake');

        $report = $this->report();
        $first = $report->files()->create(['no_dn' => 'DN-A', 'scan_file' => 'scan-a.pdf']);
        $report->files()->create(['no_dn' => 'DN-B', 'scan_file' => 'scan-b.pdf']);

        $this->actingAs($this->user())
            ->deleteJson(route('inventory.dn-report.destroy-scan'), ['id' => $first->id])
            ->assertOk()
            ->assertJson(['status' => true]);

        Storage::disk('local')->assertMissing('dn_scans/scan-a.pdf');
        Storage::disk('local')->assertExists('dn_scans/scan-b.pdf');
        $this->assertCount(1, $report->files()->get());
    }

    public function test_index_shows_completed_and_incomplete_summary(): void
    {
        $customer = Customer::create(['name' => 'PT Test', 'kota' => 'Surabaya']);
        $this->report(['no_dn' => 'DN-OPEN-1', 'customer_id' => $customer->id]);
        $this->report(['no_dn' => 'DN-OPEN-2', 'status' => 'returned']);
        $this->report(['no_dn' => 'DN-DONE-1', 'status' => 'received_by_client', 'customer_id' => $customer->id]);

        $index = fn(array $query = []) => $this->actingAs($this->user())
            ->withSession(['userHasMenu' => collect(['DN Report'])])
            ->get(route('inventory.dn-report', $query))
            ->assertOk();
        $numbers = fn($response) => $response->viewData('reports')->pluck('no_dn')->sort()->values()->all();

        $summary = $index()->viewData('summary');
        $this->assertSame([3, 1, 2], [$summary['total'], $summary['completed'], $summary['incomplete']]);
        $this->assertSame([33, 67], [$summary['completed_percent'], $summary['incomplete_percent']]);
        $this->assertSame(1, $summary['stages']['returned']);
        $this->assertSame(0, $summary['stages']['signed']);

        // Selecting a card filters the table but leaves the summary intact.
        $completed = $index(['status' => 'completed']);
        $this->assertSame(['DN-DONE-1'], $numbers($completed));
        $this->assertSame(3, $completed->viewData('summary')['total']);
        $this->assertSame(['DN-OPEN-1', 'DN-OPEN-2'], $numbers($index(['status' => 'incomplete'])));
        $this->assertSame(['DN-OPEN-2'], $numbers($index(['status' => 'returned'])));

        // Other filters narrow the summary too.
        $summary = $index(['client' => $customer->id])->viewData('summary');
        $this->assertSame([2, 1, 1], [$summary['total'], $summary['completed'], $summary['incomplete']]);
    }

    public function test_index_summary_handles_no_data(): void
    {
        $summary = $this->actingAs($this->user())
            ->withSession(['userHasMenu' => collect(['DN Report'])])
            ->get(route('inventory.dn-report'))
            ->assertOk()
            ->viewData('summary');

        $this->assertSame([0, 0, 0], [$summary['total'], $summary['completed_percent'], $summary['incomplete_percent']]);
    }
}
