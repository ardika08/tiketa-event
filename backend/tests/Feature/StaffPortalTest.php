<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Checkin;
use App\Models\Gate;
use App\Models\Order;
use App\Models\Staff;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithNontix;
use Tests\TestCase;

class StaffPortalTest extends TestCase
{
    use InteractsWithNontix, RefreshDatabase;

    public function test_staff_hanya_mendapatkan_daftar_event_penyelenggaranya(): void
    {
        [, $organizer] = $this->createPartner();
        [, $organizerLain] = $this->createPartner();
        $event = $this->createEvent($organizer);
        $eventLain = $this->createEvent($organizerLain);
        $gate = Gate::create(['organizer_id' => $organizer->id, 'nama_gate' => 'Pintu Umum']);
        $user = User::create([
            'nama' => 'Rina', 'email' => 'rina.staff@example.test', 'password' => 'password123',
            'peran' => Role::STAFF, 'organizer_id' => $organizer->id, 'status' => 'aktif',
        ]);
        Staff::create([
            'organizer_id' => $organizer->id, 'user_id' => $user->id, 'gate_id' => $gate->id,
            'nama' => 'Rina', 'email' => $user->email, 'status' => 'aktif',
        ]);
        Sanctum::actingAs($user);

        $response = $this->getJson('/api/staff/events')->assertOk();

        $ids = collect($response->json('data'))->pluck('id')->all();
        $this->assertContains($event->id, $ids);
        $this->assertNotContains($eventLain->id, $ids);

        $this->getJson('/api/staff/dashboard?event_id='.$event->id)
            ->assertOk()
            ->assertJsonPath('event.id', $event->id)
            ->assertJsonPath('total', 0);
        $this->getJson('/api/staff/history?event_id='.$event->id)
            ->assertOk()
            ->assertJsonPath('data', [])
            ->assertJsonStructure(['data', 'meta', 'filters' => ['gates', 'staff']]);
        $this->getJson('/api/staff/dashboard?event_id='.$eventLain->id)->assertNotFound();
        $this->getJson('/api/staff/history?event_id='.$eventLain->id)->assertNotFound();
        $this->getJson('/api/staff/scan/sessions/'.$eventLain->id)->assertForbidden();
    }

    public function test_gate_tertaut_event_membatasi_daftar_event_petugas(): void
    {
        [, $organizer] = $this->createPartner();
        $eventA = $this->createEvent($organizer);
        $eventB = $this->createEvent($organizer);
        $gate = Gate::create(['organizer_id' => $organizer->id, 'event_id' => $eventA->id, 'nama_gate' => 'Pintu A']);
        $user = User::create([
            'nama' => 'Rina', 'email' => 'rina.gate@example.test', 'password' => 'password123',
            'peran' => Role::STAFF, 'organizer_id' => $organizer->id, 'status' => 'aktif',
        ]);
        Staff::create([
            'organizer_id' => $organizer->id, 'user_id' => $user->id, 'gate_id' => $gate->id,
            'nama' => 'Rina', 'email' => $user->email, 'status' => 'aktif',
        ]);
        Sanctum::actingAs($user);

        $ids = collect($this->getJson('/api/staff/events')->assertOk()->json('data'))->pluck('id')->all();

        $this->assertContains($eventA->id, $ids);
        $this->assertNotContains($eventB->id, $ids);
        $this->getJson('/api/staff/scan/sessions/'.$eventA->id)->assertOk();
        $this->getJson('/api/staff/dashboard?event_id='.$eventB->id)->assertForbidden();
        $this->getJson('/api/staff/scan/sessions/'.$eventB->id)->assertForbidden();
    }

    public function test_riwayat_staf_dibatasi_ke_gate_yang_ditugaskan(): void
    {
        [, $organizer] = $this->createPartner();
        $event = $this->createEvent($organizer);
        $gateA = Gate::create(['organizer_id' => $organizer->id, 'event_id' => $event->id, 'nama_gate' => 'Gate A']);
        $gateB = Gate::create(['organizer_id' => $organizer->id, 'event_id' => $event->id, 'nama_gate' => 'Gate B']);
        $user = User::create([
            'nama' => 'Rina', 'email' => 'rina.scope@example.test', 'password' => 'password123',
            'peran' => Role::STAFF, 'organizer_id' => $organizer->id, 'status' => 'aktif',
        ]);
        $staff = Staff::create([
            'organizer_id' => $organizer->id, 'user_id' => $user->id, 'gate_id' => $gateA->id,
            'nama' => 'Rina', 'email' => $user->email, 'status' => 'aktif',
        ]);
        $staffLain = Staff::create([
            'organizer_id' => $organizer->id, 'gate_id' => $gateB->id,
            'nama' => 'Budi', 'email' => 'budi.scope@example.test', 'status' => 'aktif',
        ]);
        Checkin::create(['event_id' => $event->id, 'gate_id' => $gateA->id, 'staff_id' => $staff->id, 'kode_qr' => 'QR-GATE-A', 'nama_pemegang' => 'Tamu A', 'status' => 'berhasil', 'checked_in_at' => now()]);
        Checkin::create(['event_id' => $event->id, 'gate_id' => $gateB->id, 'staff_id' => $staffLain->id, 'kode_qr' => 'QR-GATE-B', 'nama_pemegang' => 'Tamu B', 'status' => 'berhasil', 'checked_in_at' => now()]);
        Sanctum::actingAs($user);

        $response = $this->getJson('/api/staff/history?event_id='.$event->id)->assertOk();

        $this->assertSame(['Tamu A'], collect($response->json('data'))->pluck('nama_pemegang')->all());
        $this->assertNull($response->json('data.0.ticket_type'));
        $this->assertSame([$gateA->id], collect($response->json('filters.gates'))->pluck('id')->all());
        $this->assertSame([$staff->id], collect($response->json('filters.staff'))->pluck('id')->all());
        $this->getJson('/api/staff/history?event_id='.$event->id.'&gate_id='.$gateB->id)->assertForbidden();
        $this->getJson('/api/staff/history?event_id='.$event->id.'&staff_id='.$staffLain->id)->assertForbidden();
    }

    public function test_riwayat_menyertakan_jenis_tiket(): void
    {
        Queue::fake();
        [, $organizer] = $this->createPartner();
        $event = $this->createEvent($organizer);
        $ticketType = $this->createTicketType($event, ['nama_tiket' => 'Tiket VIP']);
        $gate = Gate::create(['organizer_id' => $organizer->id, 'event_id' => $event->id, 'nama_gate' => 'Gate VIP']);
        $user = User::create([
            'nama' => 'Rina', 'email' => 'rina.ticket-type@example.test', 'password' => 'password123',
            'peran' => Role::STAFF, 'organizer_id' => $organizer->id, 'status' => 'aktif',
        ]);
        $staff = Staff::create([
            'organizer_id' => $organizer->id, 'user_id' => $user->id, 'gate_id' => $gate->id,
            'nama' => 'Rina', 'email' => $user->email, 'status' => 'aktif',
        ]);

        $kodeOrder = $this->postJson('/api/orders', [
            'event_id' => $event->id,
            'nama' => 'Tamu VIP',
            'email' => 'tamu-vip@example.test',
            'whatsapp' => '08123456789',
            'items' => [['ticket_type_id' => $ticketType->id, 'jumlah' => 1]],
        ])->assertSuccessful()->json('data.kode_order');
        $this->assertNotEmpty($kodeOrder);
        $this->getJson("/api/payments/{$kodeOrder}/fake")->assertOk();
        $pass = Order::where('kode_order', $kodeOrder)->with('tickets.passes')->firstOrFail()
            ->tickets->flatMap->passes->firstOrFail();

        Checkin::create([
            'ticket_pass_id' => $pass->id,
            'event_id' => $event->id,
            'gate_id' => $gate->id,
            'staff_id' => $staff->id,
            'kode_qr' => $pass->kode_qr,
            'nama_pemegang' => 'Tamu VIP',
            'status' => 'berhasil',
            'checked_in_at' => now(),
        ]);
        Sanctum::actingAs($user);

        $this->getJson('/api/staff/history?event_id='.$event->id)
            ->assertOk()
            ->assertJsonPath('data.0.nama_pemegang', 'Tamu VIP')
            ->assertJsonPath('data.0.ticket_type.nama_tiket', 'Tiket VIP');
    }

    public function test_partner_tidak_bisa_menggunakan_api_portal_staff(): void
    {
        [$partner] = $this->createPartner();
        Sanctum::actingAs($partner);

        $this->getJson('/api/staff/events')->assertForbidden();
        $this->getJson('/api/staff/dashboard')->assertForbidden();
        $this->getJson('/api/staff/history')->assertForbidden();
    }

    public function test_staff_tanpa_record_staff_tidak_bisa_membuka_portal(): void
    {
        [, $organizer] = $this->createPartner();
        $this->createEvent($organizer);
        $user = User::create([
            'nama' => 'Orphan', 'email' => 'orphan.staff@example.test', 'password' => 'password123',
            'peran' => Role::STAFF, 'organizer_id' => $organizer->id, 'status' => 'aktif',
        ]);
        Sanctum::actingAs($user);

        $this->getJson('/api/staff/events')->assertForbidden();
    }
}
