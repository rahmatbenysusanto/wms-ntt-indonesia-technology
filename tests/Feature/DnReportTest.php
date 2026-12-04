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

    public function test_signed_requires_uploaded_scan(): void
    {
        Storage::fake('local');
        $report = $this->report(['status' => 'handed_to_movers']);
        $user = $this->user();

        $this->actingAs($user)
            ->postJson(route('inventory.dn-report.status'), ['id' => $report->id, 'status' => 'signed'])
            ->assertOk()
            ->assertJson(['status' => false]);

        $this->actingAs($user)
            ->post(route('inventory.dn-report.upload-scan'), [
                'id' => $report->id,
                'file' => UploadedFile::fake()->create('dn.pdf', 100, 'application/pdf'),
            ])
            ->assertOk()
            ->assertJson(['status' => true]);

        $report->refresh();
        $this->assertNotNull($report->scan_file);
        Storage::disk('local')->assertExists('dn_scans/' . $report->scan_file);

        $this->actingAs($user)
            ->postJson(route('inventory.dn-report.status'), ['id' => $report->id, 'status' => 'signed'])
            ->assertOk()
            ->assertJson(['status' => true]);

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
                'status' => 'signed',
                'at' => '2026-11-01 08:30',
                'pic' => 'Pak Budi',
            ])
            ->assertOk()
            ->assertJson(['status' => true]);

        $report->refresh();
        $this->assertSame('2026-11-01 08:30', $report->signed_at->format('Y-m-d H:i'));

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

    public function test_destroy_deletes_scan_file(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('dn_scans/scan.pdf', 'fake');

        $report = $this->report(['scan_file' => 'scan.pdf']);

        $this->actingAs($this->user())
            ->delete(route('inventory.dn-report.destroy', ['id' => $report->id]))
            ->assertOk()
            ->assertJson(['status' => true]);

        $this->assertNull(DnReport::find($report->id));
        Storage::disk('local')->assertMissing('dn_scans/scan.pdf');
    }
}
