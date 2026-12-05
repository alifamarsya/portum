<?php

namespace App\Http\Controllers;

use App\Concerns\LogsAudit;
use App\Models\InternalDepartment;
use App\Models\Ticket;
use App\Models\TicketAttachment;
use App\Models\TicketCategory;
use App\Models\UnitKerja;
use App\Services\TicketService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class TicketController extends Controller
{
    use LogsAudit;

    protected TicketService $ticketService;

    public function __construct(TicketService $ticketService)
    {
        $this->ticketService = $ticketService;
    }

    /**
     * Display a listing of tickets based on user role.
     */
    public function index(Request $request)
    {
        $user = auth()->user();
        $baseQuery = Ticket::visibleTo($user);

        // Overview counts for current user's visible tickets
        $stats = [
            'total' => (clone $baseQuery)->count(),
            'menunggu' => (clone $baseQuery)->where('status', 'Menunggu Verifikasi')->count(),
            'menunggu_disposisi' => (clone $baseQuery)->where('status', 'Menunggu Disposisi')->count(),
            'dipending' => (clone $baseQuery)->where('status', 'Dipending')->count(),
            'diverifikasi' => (clone $baseQuery)->whereIn('status', ['Diverifikasi', 'Dialokasikan'])->count(),
            'dalam_proses' => (clone $baseQuery)->whereIn('status', ['Didistribusikan', 'Dalam Proses'])->count(),
            'selesai' => (clone $baseQuery)->whereIn('status', ['Selesai', 'Ditutup Pemohon', 'Ditutup Otomatis (Sistem)'])->count(),
            'ditolak' => (clone $baseQuery)->where('status', 'Ditolak')->count(),
        ];

        $query = (clone $baseQuery)->with(['user', 'category', 'department', 'attachments'])->latest();

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        // Filter tiket overdue SLA resolusi (dipakai dashboard pimpinan):
        // tiket aktif yang batas waktu penyelesaiannya telah lewat.
        if ($request->filled('overdue') && $request->overdue == '1') {
            $query->whereIn('status', ['Menunggu Verifikasi', 'Dialokasikan', 'Diverifikasi', 'Didistribusikan', 'Dalam Proses'])
                ->whereNotNull('sla_resolution_due_at')
                ->where('sla_resolution_due_at', '<', now());
        }

        if ($request->filled('category_id')) {
            $query->where('category_id', $request->category_id);
        }

        if ($request->filled('department_id')) {
            $query->where('department_id', $request->department_id);
        }

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('ticket_number', 'LIKE', "%{$search}%")
                  ->orWhere('description', 'LIKE', "%{$search}%")
                  ->orWhereHas('user', fn ($u) => $u->where('nama_lengkap', 'LIKE', "%{$search}%"));
            });
        }

        if ($request->filled('jenis_pengajuan')) {
            $query->where('jenis_pengajuan', $request->jenis_pengajuan);
        }

        $tickets = $query->paginate(15)->withQueryString();
        $categories = TicketCategory::active()->orderBy('name')->get();
        $departments = InternalDepartment::all();
        $tableFields = \App\Models\TicketField::forList()->get();

        return view('tickets.index', compact('tickets', 'categories', 'departments', 'stats', 'tableFields'));
    }

    /**
     * Show the form for creating a new ticket.
     */
    public function create()
    {
        if (!auth()->user()->isUser()) {
            abort(403, 'Hanya role User (Pemohon Layanan) yang berwenang membuat tiket baru. Role lainnya hanya dapat memantau dan memproses tiket.');
        }

        $categories = TicketCategory::active()->with('department')->orderBy('sort_order')->orderBy('name')->get();
        $formFields = \App\Models\TicketField::forForm()->get();

        return view('tickets.create', compact('categories', 'formFields'));
    }

    /**
     * Store a newly created ticket in storage with multiple PDF attachments.
     */
    public function store(Request $request)
    {
        if (!auth()->user()->isUser()) {
            abort(403, 'Hanya role User (Pemohon Layanan) yang berwenang membuat tiket baru.');
        }

        $validated = $request->validate([
            'title'           => 'nullable|string|max:255',
            'jenis_pengajuan' => 'required|in:Permintaan,Permasalahan',
            'category_id'     => 'required|exists:ticket_categories,id',
            'description'     => 'required|string|min:100',
            'attachments'     => 'nullable|array',
            'attachments.*'   => 'file|mimes:pdf|max:102400', // Hanya PDF, max 100MB per file
        ], [
            'description.required' => 'Deskripsi atau uraian lengkap permohonan wajib diisi.',
            'description.min'      => 'Deskripsi / uraian lengkap minimal 100 karakter agar informasi kendala atau kebutuhan layanan jelas.',
            'attachments.*.mimes'  => 'Semua lampiran wajib berupa file dokumen PDF (.pdf).',
            'attachments.*.max'    => 'Ukuran tiap file lampiran tidak boleh melebihi 100 MB.',
            'category_id.required' => 'Silakan pilih Kategori Tiket yang sesuai.',
        ]);

        // Simpan custom dynamic fields jika ada
        $customFieldDefs = \App\Models\TicketField::where('is_system', false)->where('is_active', true)->get();
        $customValues = [];
        foreach ($customFieldDefs as $cf) {
            if ($request->has($cf->field_name)) {
                $customValues[$cf->field_name] = $request->input($cf->field_name);
            }
        }
        if (!empty($customValues)) {
            $validated['custom_fields'] = $customValues;
        }

        // Cek total ukuran attachment jika diunggah
        $files = $request->file('attachments') ?? [];
        if (!is_array($files) && $files) {
            $files = [$files];
        }

        $ticket = $this->ticketService->createTicket(
            $validated,
            auth()->user(),
            $files
        );

        $this->audit(
            'CREATE',
            'Ticketing',
            'Ticket',
            $ticket->id,
            "Membuat tiket baru {$ticket->ticket_number} (Kategori: {$ticket->category?->name})"
        );

        return redirect()->route('tickets.show', $ticket)
            ->with('status', "Tiket {$ticket->ticket_number} berhasil dibuat dan sedang menunggu verifikasi Operator Helpdesk.");
    }

    /**
     * Display the specified ticket with details, attachments, and history timeline.
     */
    public function show(Ticket $ticket)
    {
        $user = auth()->user();

        // Check view authorization
        $userDeptId = $user->effectiveDepartmentId();
        if (!is_null($userDeptId) && !$user->isSuperAdmin() && !$user->isOperator() && !$user->isKepalaDivisi() && $ticket->department_id !== $userDeptId) {
            abort(403, 'Tiket ini tidak ditugaskan ke bagian Anda.');
        }

        if ($user->isUser() && $ticket->user_id !== $user->id) {
            abort(403, 'Anda tidak memiliki akses untuk melihat tiket ini.');
        }

        $ticket->load([
            'user',
            'category',
            'department',
            'assignedStaff',
            'disposedBy',
            'dispositionBy',
            'attachments',
            'histories' => function ($q) {
                $q->with('user')->latest();
            }
        ]);

        $departments = InternalDepartment::all();

        // Audit: Pemohon membuka detail tiket miliknya
        if ($user->isUser() && $ticket->user_id === $user->id) {
            $this->audit(
                'VIEW',
                'Ticketing',
                'Ticket',
                $ticket->id,
                "Pemohon membuka detail tiket {$ticket->ticket_number}"
            );
        }

        $unitKerjaList = UnitKerja::where('is_active', true)->get();

        return view('tickets.show', compact('ticket', 'departments', 'unitKerjaList'));
    }

    /**
     * Aksi Role Bagian: Menerima Tiket (Accept).
     * Mengubah status menjadi 'Dalam Proses' dan memulai timer SLA Resolusi.
     */
    public function accept(Request $request, Ticket $ticket)
    {
        $user = auth()->user();

        $isAuthorized = ($user->isBagian() && $user->effectiveDepartmentId() == $ticket->department_id)
            || $user->isSuperAdmin();

        if (!$isAuthorized) {
            abort(403, 'Hanya anggota Bagian penanggung jawab yang berwenang menerima tiket ini.');
        }

        if ($ticket->status !== 'Dialokasikan' && $ticket->status !== 'Diverifikasi' && $ticket->status !== 'Didistribusikan') {
            return back()->with('error', 'Tiket ini tidak dalam status menunggu penerimaan.');
        }

        $notes = $request->input('notes');
        $this->ticketService->acceptTicket($ticket, $user, $notes);

        $this->audit(
            'ACCEPT',
            'Ticketing',
            'Ticket',
            $ticket->id,
            "Bagian {$user->role?->label} ({$user->nama_lengkap}) menerima tiket {$ticket->ticket_number} untuk langsung diproses."
        );

        return redirect()->route('tickets.show', $ticket)
            ->with('status', "Tiket {$ticket->ticket_number} berhasil diterima. Status kini 'Dalam Proses' dan timer SLA resolusi telah berjalan.");
    }

    /**
     * Aksi Role Bagian: Menambahkan update progres berkala.
     */
    public function addProgress(Request $request, Ticket $ticket)
    {
        $user = auth()->user();

        $isAuthorized = ($user->isBagian() && $user->effectiveDepartmentId() == $ticket->department_id)
            || $user->isOperator()
            || $user->isSuperAdmin();

        if (!$isAuthorized) {
            abort(403, 'Anda tidak berwenang menambahkan catatan progres pada tiket ini.');
        }

        $validated = $request->validate([
            'notes' => 'required|string|min:3|max:1000',
        ], [
            'notes.required' => 'Uraian progres pengerjaan wajib diisi.',
            'notes.min'      => 'Uraian progres minimal 3 karakter.',
        ]);

        $this->ticketService->addProgress($ticket, $user, $validated['notes']);

        $this->audit(
            'UPDATE_PROGRESS',
            'Ticketing',
            'Ticket',
            $ticket->id,
            "Menambahkan catatan progres pengerjaan pada tiket {$ticket->ticket_number}: {$validated['notes']}"
        );

        return redirect()->route('tickets.show', $ticket)
            ->with('status', "Catatan progres pengerjaan berhasil ditambahkan ke riwayat tiket.");
    }

    /**
     * Aksi Role Bagian: Konfirmasi Selesai Pengerjaan Tiket.
     * Mengubah status menjadi 'Selesai', mencatat SLA resolusi, dan menyalakan batas waktu 2 hari konfirmasi pemohon.
     */
    public function complete(Request $request, Ticket $ticket)
    {
        $user = auth()->user();

        $isAuthorized = ($user->isBagian() && $user->effectiveDepartmentId() == $ticket->department_id)
            || $user->isSuperAdmin();

        if (!$isAuthorized) {
            abort(403, 'Hanya anggota Bagian penanggung jawab yang berwenang mengonfirmasi penyelesaian tiket ini.');
        }

        $notes = $request->input('notes');
        $this->ticketService->completeTicket($ticket, $user, $notes);

        $this->audit(
            'COMPLETE',
            'Ticketing',
            'Ticket',
            $ticket->id,
            "Bagian {$user->nama_lengkap} mengonfirmasi pekerjaan tiket {$ticket->ticket_number} telah selesai."
        );

        return redirect()->route('tickets.show', $ticket)
            ->with('status', "Tiket {$ticket->ticket_number} telah ditandai Selesai. Sistem kini menunggu konfirmasi dari pemohon layanan.");
    }

    /**
     * Penolakan tiket oleh Bagian atau Operator.
     */
    public function reject(Request $request, Ticket $ticket)
    {
        $user = auth()->user();

        $isAuthorized = ($user->isBagian() && $user->effectiveDepartmentId() == $ticket->department_id)
            || $user->isOperator()
            || $user->isSuperAdmin();

        if (!$isAuthorized) {
            abort(403, 'Anda tidak berwenang menolak tiket ini.');
        }

        $validated = $request->validate([
            'notes' => 'required|string|min:5|max:1000',
        ], [
            'notes.required' => 'Alasan penolakan tiket wajib diisi.',
            'notes.min'      => 'Alasan penolakan minimal 5 karakter.',
        ]);

        $this->ticketService->rejectTicket($ticket, $user, $validated['notes']);

        $this->audit(
            'REJECT',
            'Ticketing',
            'Ticket',
            $ticket->id,
            "Menolak tiket {$ticket->ticket_number}. Alasan: {$validated['notes']}"
        );

        return redirect()->route('tickets.show', $ticket)
            ->with('status', "Tiket {$ticket->ticket_number} telah ditolak.");
    }

    /**
     * Show the form for editing/updating ticket status or assignment (Operator).
     */
    public function edit(Ticket $ticket)
    {
        $user = auth()->user();
        $isOperator = $user->isOperator() || $user->isSuperAdmin();
        $isInternal = !is_null($user->effectiveDepartmentId());

        if (!$isOperator && !$isInternal) {
            abort(403, 'Hanya Operator dan Bagian Internal yang berwenang mengubah tiket.');
        }

        if ($isInternal && !$isOperator && $ticket->department_id !== $user->effectiveDepartmentId()) {
            abort(403, 'Tiket ini tidak ditugaskan ke bagian Anda.');
        }

        $categories = TicketCategory::active()->orderBy('name')->get();
        $departments = InternalDepartment::all();

        $ticket->load(['user', 'category', 'department', 'attachments', 'histories' => fn($q) => $q->with('user')->latest()]);

        return view('tickets.edit', compact('ticket', 'categories', 'departments'));
    }

    /**
     * Update the specified ticket in storage (Operator Alokasi / Verifikasi).
     */
    public function update(Request $request, Ticket $ticket)
    {
        $user = auth()->user();
        $isOperator = $user->isOperator() || $user->isSuperAdmin();
        $isInternal = !is_null($user->effectiveDepartmentId());

        if (!$isOperator && !$isInternal) {
            abort(403, 'Anda tidak memiliki hak akses untuk mengubah tiket.');
        }

        if ($isInternal && !$isOperator && $ticket->department_id !== $user->effectiveDepartmentId()) {
            abort(403, 'Tiket ini tidak ditugaskan ke bagian Anda.');
        }

        $rules = [
            'status' => 'required|string|in:Menunggu Verifikasi,Menunggu Disposisi,Dipending,Diverifikasi,Didistribusikan,Dialokasikan,Dalam Proses,Selesai,Ditolak,Ditutup Pemohon',
            'notes'  => 'nullable|string|max:1000',
        ];

        // Operator verifikasi berkas + isian, lalu teruskan ke Kadiv untuk disposisi:
        // status menjadi 'Menunggu Disposisi' (bagian dituju dipilih Kadiv, bukan operator).
        if ($isOperator) {
            $request->merge(['status' => 'Menunggu Disposisi']);
            $rules['category_id']      = 'nullable|exists:ticket_categories,id';
            $rules['jenis_pengajuan']  = 'nullable|in:Permintaan,Permasalahan';
            $rules['priority']         = 'nullable|in:Rendah,Sedang,Tinggi,Kritis';
        }

        $validated = $request->validate($rules);

        // Sinkronisasi SLA dan auto-derive priority jika kategori diubah
        if (!empty($validated['category_id'])) {
            $cat = TicketCategory::find($validated['category_id']);
            if ($cat) {
                $validated['sla_resolution_hours'] = $cat->sla_resolution_hours;

                // Auto-derive priority dari SLA jam jika tidak dipilih secara eksplisit
                if (empty($validated['priority'])) {
                    $slaHours = $cat->sla_resolution_hours;
                    $validated['priority'] = match (true) {
                        $slaHours <= 8  => 'Kritis',
                        $slaHours <= 12 => 'Tinggi',
                        $slaHours <= 48 => 'Sedang',
                        default         => 'Rendah',
                    };
                }
            }
        }

        $oldStatus = $ticket->status;
        $this->ticketService->updateTicket($ticket, $validated, $user);

        $this->audit(
            'UPDATE',
            'Ticketing',
            'Ticket',
            $ticket->id,
            "Memperbarui tiket {$ticket->ticket_number} (Status: {$oldStatus} -> {$ticket->status})"
        );

        return redirect()->route('tickets.show', $ticket)
            ->with('status', "Tiket {$ticket->ticket_number} berhasil diperbarui.");
    }

    /**
     * Disposisi tiket oleh Kadiv (Setuju / Tolak / Pending).
     * Setuju: tiket langsung ke bagian yang dituju dan timer SLA Resolution
     * mulai berjalan. Tolak / Pending: pemohon diberi notifikasi beserta
     * alasannya, timer SLA Resolution tidak berjalan.
     */
    public function disposition(Request $request, Ticket $ticket)
    {
        $user = auth()->user();

        if (!$user->isKepalaDivisi() && !$user->isSuperAdmin()) {
            abort(403, 'Hanya Kadiv yang berwenang memberi disposisi pada tiket ini.');
        }

        if (!in_array($ticket->status, ['Menunggu Disposisi', 'Dipending'])) {
            return back()->with('error', 'Disposisi hanya bisa diberikan untuk tiket berstatus Menunggu Disposisi atau Dipending.');
        }

        // File disposisi wajib diisi, kecuali tiket sudah punya file disposisi
        // dari disposisi sebelumnya (file lama tetap dipakai jika tidak upload baru).
        $fileRule = $ticket->disposition_file_path
            ? 'nullable|file|mimes:pdf|max:102400'
            : 'required|file|mimes:pdf|max:102400';

        $validated = $request->validate([
            'decision'           => 'required|in:Setuju,Tolak,Pending',
            'disposition_reason' => 'nullable|required_if:decision,Tolak,Pending|string|min:5|max:1000',
            'department_id'      => 'required_if:decision,Setuju|nullable|exists:internal_departments,id',
            'disposition_file'   => $fileRule,
        ], [
            'decision.required'           => 'Pilih keputusan disposisi: Setuju, Tolak, atau Pending.',
            'decision.in'                 => 'Keputusan disposisi hanya boleh Setuju, Tolak, atau Pending.',
            'disposition_reason.required_if' => 'Alasan disposisi wajib diisi jika keputusan Tolak atau Pending.',
            'disposition_reason.min'      => 'Alasan disposisi minimal 5 karakter.',
            'department_id.required_if'   => 'Pilih bagian yang dituju jika keputusan Setuju.',
            'disposition_file.required'   => 'File disposisi wajib diunggah (PDF, maks 100 MB).',
            'disposition_file.mimes'      => 'File disposisi wajib berupa dokumen PDF (.pdf).',
            'disposition_file.max'        => 'Ukuran file disposisi tidak boleh melebihi 100 MB.',
        ]);

        $this->ticketService->giveDisposition(
            $ticket,
            $user,
            $validated,
            $request->file('disposition_file')
        );

        $decisionLabel = match ($validated['decision']) {
            'Setuju' => 'disetujui dan diteruskan ke ' . ($ticket->fresh()->department?->name ?? 'bagian terkait'),
            'Tolak'  => 'ditolak',
            default  => 'dipending',
        };

        $auditNote = "Disposisi Kadiv pada tiket {$ticket->ticket_number}: {$decisionLabel}";
        if (!empty($validated['disposition_reason'])) {
            $auditNote .= ". Alasan: {$validated['disposition_reason']}";
        }

        $this->audit(
            'DISPOSITION',
            'Ticketing',
            'Ticket',
            $ticket->id,
            $auditNote
        );

        return redirect()->route('tickets.show', $ticket)
            ->with('status', "Disposisi Kadiv berhasil disimpan: tiket {$ticket->ticket_number} {$decisionLabel}.");
    }

    /**
     * Konfirmasi penutupan tiket oleh pemohon saat status 'Selesai'.
     */
    public function confirmClose(Request $request, Ticket $ticket)
    {
        $user = auth()->user();

        if ($ticket->user_id !== $user->id) {
            abort(403, 'Anda bukan pemilik tiket ini.');
        }

        if ($ticket->status !== 'Selesai') {
            return back()->with('error', 'Tiket hanya dapat dikonfirmasi jika sudah berstatus Selesai dari bagian yang menangani.');
        }

        $validated = $request->validate([
            'rating'   => 'nullable|integer|min:1|max:5',
            'feedback' => 'nullable|string|max:1000',
        ]);

        $this->ticketService->updateTicket($ticket, [
            'status'   => 'Ditutup Pemohon',
            'notes'    => 'Pemohon mengonfirmasi bahwa kendala telah terselesaikan dengan baik dan menutup tiket ini.',
            'closed_at'=> now(),
        ], $user);

        // Simpan rating dan feedback jika diisi
        $ticket->update(array_filter([
            'rating'   => $validated['rating'] ?? null,
            'feedback' => $validated['feedback'] ?? null,
        ], fn ($v) => !is_null($v)));

        // Tandai notifikasi "pekerjaan selesai" untuk tiket ini sebagai sudah dibaca,
        // supaya card konfirmasi tidak muncul lagi di dashboard pemohon.
        $user->unreadNotifications()->get()->filter(function ($n) use ($ticket) {
            return ($n->data['type'] ?? '') === 'ticket_completed'
                && (int) ($n->data['ticket_id'] ?? 0) === (int) $ticket->id;
        })->markAsRead();

        $this->audit(
            'CONFIRM_CLOSE',
            'Ticketing',
            'Ticket',
            $ticket->id,
            "Pemohon mengkonfirmasi penutupan tiket {$ticket->ticket_number} — masalah telah terselesaikan."
        );

        return redirect()->route('tickets.show', $ticket)
            ->with('status', 'Terima kasih! Tiket berhasil dikonfirmasi sebagai selesai dan telah ditutup.');
    }

    /**
     * Pemohon melaporkan kendala belum tuntas pada tiket berstatus Selesai/Tertutup.
     */
    public function reportIncomplete(Request $request, Ticket $ticket)
    {
        $user = auth()->user();

        if ($ticket->user_id !== $user->id) {
            abort(403, 'Anda bukan pemilik tiket ini.');
        }

        $validated = $request->validate([
            'reason' => 'required|string|min:5|max:1000',
        ]);

        $oldStatus = $ticket->status;

        // Tutup tiket lama: status -> 'Ditutup Pemohon' supaya tidak lagi
        // tampil "Menunggu Konfirmasi". Tindak lanjut berjalan di tiket baru.
        $ticket->update([
            'status'    => 'Ditutup Pemohon',
            'closed_at' => now(),
        ]);

        \App\Models\TicketHistory::create([
            'ticket_id' => $ticket->id,
            'user_id'   => $user->id,
            'old_status'=> $oldStatus,
            'new_status'=> 'Ditutup Pemohon',
            'notes'     => "Pemohon melaporkan bahwa pekerjaan belum selesai: \"{$validated['reason']}\". Tiket ditutup; tindak lanjut dibuat sebagai tiket baru sesuai SOP.",
        ]);

        $this->audit(
            'REPORT_INCOMPLETE',
            'Ticketing',
            'Ticket',
            $ticket->id,
            "Pemohon menyatakan pekerjaan belum selesai pada tiket {$ticket->ticket_number}: {$validated['reason']}"
        );

        // Tandai notifikasi "pekerjaan selesai" untuk tiket ini sebagai sudah dibaca,
        // supaya card "Butuh Konfirmasi" tidak muncul lagi di dashboard pemohon
        // padahal tiketnya sudah dilaporkan belum selesai.
        $user->unreadNotifications()->get()->filter(function ($n) use ($ticket) {
            return ($n->data['type'] ?? '') === 'ticket_completed'
                && (int) ($n->data['ticket_id'] ?? 0) === (int) $ticket->id;
        })->markAsRead();

        $newTicketDescription = "[Tindak Lanjut dari Tiket {$ticket->ticket_number}]\n\nKendala yang masih belum terselesaikan:\n{$validated['reason']}\n\nUraian tiket sebelumnya:\n{$ticket->description}";

        return redirect()->route('tickets.create', [
            'jenis_pengajuan' => $ticket->jenis_pengajuan ?? 'Permasalahan',
            'category_id'     => $ticket->category_id,
            'description'     => $newTicketDescription,
        ])->with('status', "Tiket {$ticket->ticket_number} tercatat membutuhkan tindak lanjut. Silakan lengkapi dan kirim formulir tiket pengajuan baru di bawah ini.");
    }

    /**
     * View specific attachment file.
     */
    public function viewAttachmentFile(TicketAttachment $attachment)
    {
        $ticket = $attachment->ticket;
        $user = auth()->user();

        $userDeptId = $user->effectiveDepartmentId();
        if (!is_null($userDeptId) && !$user->isSuperAdmin() && !$user->isOperator() && !$user->isKepalaDivisi() && $ticket->department_id !== $userDeptId) {
            abort(403, 'Akses ditolak.');
        }

        if ($user->isUser() && $ticket->user_id !== $user->id) {
            abort(403, 'Anda tidak berwenang mengakses lampiran ini.');
        }

        if (!Storage::disk('public')->exists($attachment->file_path)) {
            abort(404, 'Berkas lampiran tidak ditemukan pada server.');
        }

        return response()->file(Storage::disk('public')->path($attachment->file_path));
    }

    /**
     * Download specific attachment file.
     */
    public function downloadAttachmentFile(TicketAttachment $attachment)
    {
        $ticket = $attachment->ticket;
        $user = auth()->user();

        $userDeptId = $user->effectiveDepartmentId();
        if (!is_null($userDeptId) && !$user->isSuperAdmin() && !$user->isOperator() && !$user->isKepalaDivisi() && $ticket->department_id !== $userDeptId) {
            abort(403, 'Akses ditolak.');
        }

        if ($user->isUser() && $ticket->user_id !== $user->id) {
            abort(403, 'Anda tidak berwenang mengunduh lampiran ini.');
        }

        if (!Storage::disk('public')->exists($attachment->file_path)) {
            abort(404, 'Berkas lampiran tidak ditemukan pada server.');
        }

        return Storage::disk('public')->download($attachment->file_path, $attachment->file_name);
    }

    /**
     * View legacy ticket attachment in browser.
     */
    public function viewAttachment(Ticket $ticket)
    {
        $firstAttachment = $ticket->attachments()->first();
        if ($firstAttachment) {
            return $this->viewAttachmentFile($firstAttachment);
        }

        if (!$ticket->attachment_path || !Storage::disk('public')->exists($ticket->attachment_path)) {
            abort(404, 'Berkas lampiran tidak ditemukan pada server.');
        }

        return response()->file(Storage::disk('public')->path($ticket->attachment_path));
    }

    /**
     * Download legacy ticket attachment directly.
     */
    public function downloadAttachment(Ticket $ticket)
    {
        $firstAttachment = $ticket->attachments()->first();
        if ($firstAttachment) {
            return $this->downloadAttachmentFile($firstAttachment);
        }

        if (!$ticket->attachment_path || !Storage::disk('public')->exists($ticket->attachment_path)) {
            abort(404, 'Berkas lampiran tidak ditemukan pada server.');
        }

        $extension = pathinfo($ticket->attachment_path, PATHINFO_EXTENSION);
        $cleanFileName = 'Lampiran-' . $ticket->ticket_number . ($extension ? '.' . $extension : '');

        return Storage::disk('public')->download($ticket->attachment_path, $cleanFileName);
    }

    /**
     * Lihat file disposisi Kadiv di browser.
     * Bisa diakses semua role KECUALI role User (pemohon).
     */
    public function viewDispositionFile(Ticket $ticket)
    {
        if (auth()->user()->isUser()) {
            abort(403, 'File disposisi hanya bisa diakses oleh petugas internal.');
        }

        if (!$ticket->disposition_file_path || !Storage::disk('public')->exists($ticket->disposition_file_path)) {
            abort(404, 'Berkas disposisi tidak ditemukan pada server.');
        }

        return response()->file(Storage::disk('public')->path($ticket->disposition_file_path));
    }

    /**
     * Unduh file disposisi Kadiv.
     * Bisa diakses semua role KECUALI role User (pemohon).
     */
    public function downloadDispositionFile(Ticket $ticket)
    {
        if (auth()->user()->isUser()) {
            abort(403, 'File disposisi hanya bisa diakses oleh petugas internal.');
        }

        if (!$ticket->disposition_file_path || !Storage::disk('public')->exists($ticket->disposition_file_path)) {
            abort(404, 'Berkas disposisi tidak ditemukan pada server.');
        }

        $cleanFileName = $ticket->disposition_file_name
            ?: 'Disposisi-' . $ticket->ticket_number . '.pdf';

        return Storage::disk('public')->download($ticket->disposition_file_path, $cleanFileName);
    }
}
