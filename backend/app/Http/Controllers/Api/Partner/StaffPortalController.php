<?php

namespace App\Http\Controllers\Api\Partner;

use App\Models\Checkin;
use App\Models\Event;
use App\Models\EventSession;
use App\Models\Gate;
use App\Models\Staff;
use App\Models\TicketType;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class StaffPortalController extends PartnerController
{
    public function events(Request $request)
    {
        $staff = $this->staff($request);
        abort_if($staff->gate && $staff->gate->status->value !== 'aktif', 403, 'Gate petugas sedang nonaktif.');
        $query = Event::query()
            ->where('organizer_id', $staff->organizer_id)
            ->orderByDesc('tanggal_mulai');
        if ($staff->gate?->event_id) {
            $query->whereKey($staff->gate->event_id);
        }
        $events = $query->get(['id', 'nama_event', 'tanggal_mulai', 'tanggal_selesai', 'lokasi', 'status']);

        return response()->json(['data' => $events]);
    }

    public function profile(Request $request)
    {
        $staff = $this->staff($request)->load([
            'gate:id,nama_gate', 'sessions:id,event_id,label,nama_session', 'sessions.event:id,nama_event',
        ]);

        return response()->json(['data' => [
            'nama' => $staff->nama,
            'email_login' => $request->user()->email,
            'peran' => $staff->peran,
            'gate' => $staff->gate,
            'sessions' => $staff->sessions->each->unsetRelation('pivot'),
        ]]);
    }

    public function dashboard(Request $request)
    {
        $staff = $this->staff($request);
        $data = $request->validate([
            'event_id' => ['required', 'integer'],
            'session_id' => ['nullable', 'integer'],
        ]);
        $event = Event::where('organizer_id', $staff->organizer_id)->findOrFail($data['event_id']);
        $this->authorizeStaffEvent($staff, $event);
        $sessionId = $data['session_id'] ?? null;
        if ($sessionId !== null) {
            EventSession::where('event_id', $event->id)->findOrFail($sessionId);
        }

        $rows = DB::table('ticket_passes')
            ->join('tickets', 'tickets.id', '=', 'ticket_passes.ticket_id')
            ->join('orders', 'orders.id', '=', 'tickets.order_id')
            ->where('orders.event_id', $event->id)
            ->where('orders.status', 'lunas')
            ->whereNull('ticket_passes.cancelled_at')
            ->when($sessionId, fn ($q) => $q->where('ticket_passes.event_session_id', $sessionId))
            ->groupBy('tickets.ticket_type_id')
            ->selectRaw('tickets.ticket_type_id, COUNT(*) as total, SUM(CASE WHEN ticket_passes.status_kehadiran = ? THEN 1 ELSE 0 END) as hadir', ['hadir'])
            ->get()
            ->keyBy('ticket_type_id');

        $kategori = TicketType::where('event_id', $event->id)->orderBy('nama_tiket')->get(['id', 'nama_tiket'])
            ->map(function (TicketType $type) use ($rows) {
                $row = $rows->get($type->id);
                $total = (int) ($row->total ?? 0);
                $hadir = (int) ($row->hadir ?? 0);

                return ['id' => $type->id, 'nama_tiket' => $type->nama_tiket, 'total' => $total,
                    'hadir' => $hadir, 'belum_hadir' => max(0, $total - $hadir)];
            });

        return response()->json([
            'event' => ['id' => $event->id, 'nama_event' => $event->nama_event],
            'session_id' => $sessionId,
            'total' => (int) $kategori->sum('total'),
            'hadir' => (int) $kategori->sum('hadir'),
            'belum_hadir' => (int) $kategori->sum('belum_hadir'),
            'kategori' => $kategori->values(),
        ]);
    }

    public function attendance(Request $request)
    {
        $staff = $this->staff($request);
        $data = $request->validate([
            'event_id' => ['required', 'integer'],
            'session_id' => ['nullable', 'integer'],
            'date' => ['nullable', 'date_format:Y-m-d'],
            'gate_id' => ['nullable', 'integer'],
            'staff_id' => ['nullable', 'integer'],
        ]);
        $event = Event::where('organizer_id', $staff->organizer_id)->findOrFail($data['event_id']);
        $this->authorizeStaffEvent($staff, $event);
        if (! empty($data['session_id'])) {
            EventSession::where('event_id', $event->id)->findOrFail($data['session_id']);
        }
        abort_if(isset($data['gate_id']) && (int) $data['gate_id'] !== (int) $staff->gate_id, 403, 'Gate ini tidak ditugaskan ke akunmu.');
        abort_if(isset($data['staff_id']) && ! Staff::whereKey($data['staff_id'])->where('gate_id', $staff->gate_id)->exists(), 403, 'Petugas ini tidak berada di gate tugasmu.');

        $query = Checkin::query()
            ->where('event_id', $event->id)
            ->where('gate_id', $staff->gate_id)
            ->where('status', 'berhasil')
            ->when($data['session_id'] ?? null, fn ($q, $v) => $q->where('event_session_id', $v))
            ->when($data['date'] ?? null, fn ($q, $v) => $q->whereDate('checked_in_at', $v))
            ->when($data['gate_id'] ?? null, fn ($q, $v) => $q->where('gate_id', $v))
            ->when($data['staff_id'] ?? null, fn ($q, $v) => $q->where('staff_id', $v))
            ->with(['ticketPass.ticket.ticketType:id,nama_tiket', 'session:id,label,nama_session', 'gate:id,nama_gate', 'staff:id,nama'])
            ->orderByDesc('checked_in_at');

        $page = $query->paginate(50, [
            'id', 'ticket_pass_id', 'event_session_id', 'gate_id', 'staff_id', 'nama_pemegang', 'status', 'checked_in_at',
        ]);
        $page->getCollection()->transform(fn (Checkin $checkin) => [
            'id' => $checkin->id,
            'nama_pemegang' => $checkin->nama_pemegang,
            'ticket_type' => $checkin->ticketPass?->ticket?->ticketType?->only(['id', 'nama_tiket']),
            'status' => $checkin->status->value,
            'checked_in_at' => $checkin->checked_in_at,
            'session' => $checkin->session ? ['id' => $checkin->session->id, 'label' => $checkin->session->label,
                'nama_session' => $checkin->session->nama_session] : null,
            'gate' => $checkin->gate ? ['id' => $checkin->gate->id, 'nama_gate' => $checkin->gate->nama_gate] : null,
            'staff' => $checkin->staff ? ['id' => $checkin->staff->id, 'nama' => $checkin->staff->nama] : null,
        ]);

        $gates = Gate::whereKey($staff->gate_id)
            ->where('organizer_id', $staff->organizer_id)
            ->where(fn ($q) => $q->whereNull('event_id')->orWhere('event_id', $event->id))
            ->get(['id', 'nama_gate']);
        $petugas = Staff::where('organizer_id', $staff->organizer_id)
            ->where('gate_id', $staff->gate_id)
            ->where('status', 'aktif')->orderBy('nama')->get(['id', 'nama']);

        return response()->json([
            'data' => $page->items(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(), 'total' => $page->total()],
            'filters' => ['gates' => $gates, 'staff' => $petugas],
        ]);
    }

    private function authorizeStaffEvent(Staff $staff, Event $event): void
    {
        $gate = $staff->gate;
        abort_if($gate && $gate->status->value !== 'aktif', 403, 'Gate petugas sedang nonaktif.');
        abort_if($gate?->event_id && $gate->event_id !== $event->id, 403, 'Event ini tidak ditugaskan ke gate petugas.');
    }

    private function staff(Request $request): Staff
    {
        $staff = Staff::where('user_id', $request->user()->id)
            ->where('organizer_id', $request->user()->organizer_id)
            ->where('status', 'aktif')
            ->first();

        abort_if(! $staff, 403, 'Akun petugas tidak aktif atau belum terhubung.');
        abort_if(! $staff->gate, 403, 'Petugas belum ditugaskan ke gate.');

        return $staff;
    }
}
