<?php

namespace Tests\Feature;

use App\Models\InternalDepartment;
use App\Models\Role;
use App\Models\Ticket;
use App\Models\TicketAttachment;
use App\Models\TicketCategory;
use App\Models\TicketHistory;
use App\Models\User;
use App\Notifications\TicketAllocatedNotification;
use App\Notifications\TicketDispositionRequestedNotification;
use App\Notifications\TicketPendingNotification;
use App\Notifications\TicketRejectedNotification;
use App\Services\TicketService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class TicketRefactorWorkflowTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;
    protected User $operator;
    protected User $kadiv;
    protected User $bagianUmum;
    protected TicketCategory $categoryPermintaan;
    protected TicketCategory $categoryPermasalahan;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');

        // Setup Department
        InternalDepartment::firstOrCreate(['id' => 1], [
            'name' => 'Bagian Umum & Rumah Tangga',
            'code' => 'UMUM',
        ]);

        // Setup Roles
        $roleUser = Role::firstOrCreate(['nama' => 'user'], ['label' => 'User']);
        $roleOperator = Role::firstOrCreate(['nama' => 'operator'], ['label' => 'Operator']);
        $roleKadiv = Role::firstOrCreate(['nama' => 'kepala_divisi'], ['label' => 'Kepala Divisi']);
        $roleBagianUmum = Role::firstOrCreate(['nama' => 'bagian_umum'], ['label' => 'Bagian Umum & Rumah Tangga']);

        // Setup Users
        $this->user = User::factory()->create([
            'username' => 'pemohon_test',
            'nama_lengkap' => 'Pemohon Test',
            'role_id' => $roleUser->id,
        ]);

        $this->operator = User::factory()->create([
            'username' => 'operator_test',
            'nama_lengkap' => 'Operator Test',
            'role_id' => $roleOperator->id,
        ]);

        $this->kadiv = User::factory()->create([
            'username' => 'kadiv_test',
            'nama_lengkap' => 'Kadiv Test',
            'role_id' => $roleKadiv->id,
            'department_id' => null,
        ]);

        $this->bagianUmum = User::factory()->create([
            'username' => 'bagian_umum_test',
            'nama_lengkap' => 'Staf Bagian Umum',
            'role_id' => $roleBagianUmum->id,
            'department_id' => 1,
        ]);

        $this->categoryPermintaan = TicketCategory::create([
            'name' => 'Permintaan ATK & Perlengkapan Kerja',
            'jenis_pengajuan' => 'Permintaan',
            'department_id' => 1,
            'sla_resolution_hours' => 24,
            'is_active' => true,
        ]);

        $this->categoryPermasalahan = TicketCategory::create([
            'name' => 'Kerusakan AC & Kelistrikan',
            'jenis_pengajuan' => 'Permasalahan',
            'department_id' => 1,
            'sla_resolution_hours' => 12,
            'is_active' => true,
        ]);
    }

    /**
     * Test User can view ticket create page without parse or syntax errors
     */
    public function test_user_can_view_ticket_create_page(): void
    {
        $response = $this->actingAs($this->user)->get(route('tickets.create'));
        $response->assertStatus(200);
        $response->assertSee('Buat Tiket Layanan Baru');
        $response->assertSee('Permintaan ATK & Perlengkapan Kerja', false);
    }

    /**
     * 1. Test Dynamic Category API filter by jenis_pengajuan
     */
    public function test_api_returns_categories_filtered_by_jenis_pengajuan(): void
    {
        $response = $this->actingAs($this->user)
            ->getJson(route('api.ticket-categories', ['jenis' => 'Permintaan']));

        $response->assertStatus(200);
        $response->assertJsonStructure(['success', 'data']);
        $data = $response->json('data');
        $this->assertNotEmpty($data);
        foreach ($data as $item) {
            $this->assertEquals('Permintaan', $item['jenis_pengajuan']);
            $this->assertArrayHasKey('sla_resolution_hours', $item);
        }
    }

    /**
     * 2. Test Description Validation: Rejects description under 100 characters
     */
    public function test_ticket_creation_rejects_description_under_100_characters(): void
    {
        $response = $this->actingAs($this->user)
            ->post(route('tickets.store'), [
                'title' => 'Pengujian Deskripsi Pendek',
                'jenis_pengajuan' => 'Permintaan',
                'category_id' => $this->categoryPermintaan->id,
                'description' => 'Uraian ini sengaja dibuat pendek di bawah 100 karakter.',
            ]);

        $response->assertSessionHasErrors(['description']);
    }

    /**
     * 3. Test File Upload Validation: Rejects non-PDF
     */
    public function test_ticket_creation_rejects_non_pdf_files(): void
    {
        $nonPdfFile = UploadedFile::fake()->create('dokumen.docx', 500, 'application/vnd.openxmlformats-officedocument.wordprocessingml.document');

        $response = $this->actingAs($this->user)
            ->post(route('tickets.store'), [
                'title' => 'Uji Coba Validasi Non PDF',
                'jenis_pengajuan' => 'Permintaan',
                'category_id' => $this->categoryPermintaan->id,
                'description' => 'Mencoba mengunggah file non PDF yang seharusnya ditolak oleh sistem validasi tiket layanan Bank Sulteng agar format file yang terunggah selalu berupa dokumen PDF valid.',
                'attachments' => [$nonPdfFile],
            ]);

        $response->assertSessionHasErrors(['attachments.0']);
    }

    /**
     * 4. Test File Upload: Accepts Multiple PDF files up to 100MB
     */
    public function test_ticket_creation_accepts_multiple_pdf_files(): void
    {
        $pdf1 = UploadedFile::fake()->create('lampiran_1.pdf', 1024, 'application/pdf');
        $pdf2 = UploadedFile::fake()->create('lampiran_2.pdf', 2048, 'application/pdf');

        $response = $this->actingAs($this->user)
            ->post(route('tickets.store'), [
                'title' => 'Pengadaan ATK Multi PDF',
                'jenis_pengajuan' => 'Permintaan',
                'category_id' => $this->categoryPermintaan->id,
                'description' => 'Permohonan pengadaan alat tulis kantor dan perlengkapan kerja untuk mendukung operasional harian cabang secara lengkap dan terperinci sesuai ketentuan yang berlaku.',
                'attachments' => [$pdf1, $pdf2],
            ]);

        $response->assertRedirect();
        
        $ticket = Ticket::where('title', 'Pengadaan ATK Multi PDF')->latest()->first();
        $this->assertNotNull($ticket);
        $this->assertEquals('Menunggu Verifikasi', $ticket->status);
        $this->assertEquals(24, $ticket->sla_resolution_hours);

        // Cek ticket_attachments
        $attachments = TicketAttachment::where('ticket_id', $ticket->id)->get();
        $this->assertCount(2, $attachments);
        $this->assertEquals('lampiran_1.pdf', $attachments[0]->file_name);
        $this->assertEquals('lampiran_2.pdf', $attachments[1]->file_name);
    }

    /**
     * 5. Test Streamlined Workflow End-to-End:
     * User creates -> Operator allocates -> Bagian accepts -> Bagian updates progress -> Bagian completes -> User closes
     */
    public function test_full_streamlined_ticketing_workflow(): void
    {
        $ticketService = app(TicketService::class);

        // Step 1: User creates ticket
        $ticket = $ticketService->createTicket([
            'title' => 'AC Ruang Kerja Mati Total',
            'jenis_pengajuan' => 'Permasalahan',
            'category_id' => $this->categoryPermasalahan->id,
            'description' => 'Unit AC di ruang staf operasional lantai 2 tiba-tiba mati total dan mengeluarkan bau hangus sejak pagi hari ini sehingga ruangan menjadi panas dan tidak kondusif.',
        ], $this->user);

        $this->assertEquals('Menunggu Verifikasi', $ticket->status);
        $this->assertEquals(12, $ticket->sla_resolution_hours);

        // Step 2: Operator allocates/verifies to Bagian Umum
        $ticket = $ticketService->allocateTicket($ticket, 1, null, $this->operator);
        $this->assertEquals('Diverifikasi', $ticket->status);
        $this->assertEquals(1, $ticket->department_id);

        $verifyHistory = \App\Models\TicketHistory::where('ticket_id', $ticket->id)
            ->where('new_status', 'Diverifikasi')
            ->latest('id')
            ->first();
        $this->assertNotNull($verifyHistory);
        $this->assertEquals('Tiket diterima dan langsung diproses oleh Bagian Umum & Rumah Tangga', $verifyHistory->notes);

        // Step 3: Bagian Umum accepts ticket without notes (status -> Dalam Proses, default note "Sedang diproses oleh...")
        $responseAccept = $this->actingAs($this->bagianUmum)
            ->post(route('tickets.accept', $ticket));
        $responseAccept->assertRedirect();

        $ticket->refresh();
        $this->assertEquals('Dalam Proses', $ticket->status);
        $this->assertNotNull($ticket->sla_resolution_start_at);
        $this->assertEquals($this->bagianUmum->id, $ticket->assigned_to);

        $processHistory = \App\Models\TicketHistory::where('ticket_id', $ticket->id)
            ->where('new_status', 'Dalam Proses')
            ->latest('id')
            ->first();
        $this->assertNotNull($processHistory);
        $this->assertEquals('Sedang diproses oleh Bagian Umum & Rumah Tangga', $processHistory->notes);

        // Step 4: Bagian Umum adds progress notes
        $responseProgress = $this->actingAs($this->bagianUmum)
            ->post(route('tickets.add-progress', $ticket), [
                'notes' => 'Teknisi telah membongkar unit AC dan mengganti kapasitor blower.',
            ]);
        $responseProgress->assertRedirect();

        $ticket->refresh();
        $this->assertEquals('Dalam Proses', $ticket->status);

        // Step 5: Bagian Umum completes ticket (status -> Selesai, confirmation_deadline set to 2 working days)
        $responseComplete = $this->actingAs($this->bagianUmum)
            ->post(route('tickets.complete', $ticket), [
                'notes' => 'Perbaikan selesai dan unit AC telah diuji coba dingin normal.',
            ]);
        $responseComplete->assertRedirect();

        $ticket->refresh();
        $this->assertEquals('Selesai', $ticket->status);
        $this->assertNotNull($ticket->confirmation_deadline);

        // Step 6: Requester confirms and closes ticket
        $responseClose = $this->actingAs($this->user)
            ->post(route('tickets.confirm-close', $ticket), [
                'rating' => 5,
                'feedback' => 'Penanganan sangat cepat dan memuaskan. Terima kasih!',
            ]);
        $responseClose->assertRedirect();

        $ticket->refresh();
        $this->assertEquals('Ditutup Pemohon', $ticket->status);
        $this->assertEquals(5, $ticket->rating);
        $this->assertNotNull($ticket->closed_at);
    }

    /**
     * 5. Test Auto-Close Expired Tickets (2 working days deadline passed)
     */
    public function test_auto_close_expired_tickets(): void
    {
        $ticketService = app(TicketService::class);

        $ticket = $ticketService->createTicket([
            'title' => 'Pembersihan Ruang Arsip',
            'jenis_pengajuan' => 'Permintaan',
            'category_id' => $this->categoryPermintaan->id,
            'description' => 'Mohon bantuan pembersihan ruang arsip.',
        ], $this->user);

        $ticketService->allocateTicket($ticket, 1, 'Alokasi ke bagian umum', $this->operator);
        $ticketService->acceptTicket($ticket, $this->bagianUmum);
        $ticketService->completeTicket($ticket, $this->bagianUmum);

        $ticket->refresh();
        $this->assertEquals('Selesai', $ticket->status);

        // Simulasikan deadline sudah lewat (misal 3 hari yang lalu)
        $ticket->update(['confirmation_deadline' => now()->subDay()]);

        $closedCount = $ticketService->autoCloseExpiredTickets();
        $this->assertGreaterThanOrEqual(1, $closedCount);

        $ticket->refresh();
        $this->assertEquals('Ditutup Otomatis (Sistem)', $ticket->status);
        $this->assertNotNull($ticket->closed_at);
    }

    /**
     * Helper: buat tiket lalu teruskan operator ke Kadiv.
     */
    protected function makeTicketAwaitingDisposition(TicketService $ticketService): Ticket
    {
        $ticket = $ticketService->createTicket([
            'title' => 'Permintaan Perbaikan Printer',
            'jenis_pengajuan' => 'Permasalahan',
            'category_id' => $this->categoryPermasalahan->id,
            'description' => 'Printer di ruang staf tidak bisa mencetak dan lampu indikator berkedip merah sejak pagi hari ini sehingga pekerjaan tertunda.',
        ], $this->user);

        return $ticketService->forwardToKadiv($ticket, $this->operator);
    }

    /**
     * 6. Operator meneruskan tiket ke Kadiv: timer SLA respons berhenti,
     * status menjadi 'Menunggu Disposisi', timer resolusi belum jalan.
     */
    public function test_operator_forward_stops_response_sla_and_moves_ticket_to_kadiv(): void
    {
        Notification::fake();
        $ticketService = app(TicketService::class);

        $ticket = $ticketService->createTicket([
            'title' => 'Permintaan Perbaikan Printer',
            'jenis_pengajuan' => 'Permasalahan',
            'category_id' => $this->categoryPermasalahan->id,
            'description' => 'Printer di ruang staf tidak bisa mencetak dan lampu indikator berkedip merah sejak pagi hari ini sehingga pekerjaan tertunda.',
        ], $this->user);

        $this->assertEquals('Menunggu Verifikasi', $ticket->status);
        $this->assertNull($ticket->verified_at);
        // Bagian tujuan belum ada sebelum disposisi Kadiv
        // (kategori tidak lagi mengisi department_id otomatis).
        $this->assertNull($ticket->department_id);

        $ticket = $ticketService->forwardToKadiv($ticket, $this->operator);

        $this->assertEquals('Menunggu Disposisi', $ticket->status);
        $this->assertNotNull($ticket->verified_at);
        $this->assertNotNull($ticket->sla_response_time_minutes);
        $this->assertEquals('Tepat Waktu', $ticket->sla_response_status);
        $this->assertNull($ticket->sla_resolution_start_at);

        Notification::assertSentTo($this->kadiv, TicketDispositionRequestedNotification::class);
    }

    /**
     * 7. Alur disposisi Kadiv end-to-end via HTTP:
     * User buat -> Operator teruskan ke Kadiv -> Kadiv Setuju ke Bagian ->
     * Bagian terima -> Bagian selesai -> User konfirmasi tutup.
     */
    public function test_kadiv_disposition_full_workflow_via_http(): void
    {
        $ticketService = app(TicketService::class);

        $ticket = $ticketService->createTicket([
            'title' => 'AC Ruang Kerja Mati Total',
            'jenis_pengajuan' => 'Permasalahan',
            'category_id' => $this->categoryPermasalahan->id,
            'description' => 'Unit AC di ruang staf operasional lantai 2 tiba-tiba mati total dan mengeluarkan bau hangus sejak pagi hari ini sehingga ruangan menjadi panas dan tidak kondusif.',
        ], $this->user);

        // Operator teruskan ke Kadiv (tanpa memilih bagian)
        $responseForward = $this->actingAs($this->operator)
            ->put(route('tickets.update', $ticket), [
                'notes' => 'Berkas dan isian sudah sesuai.',
            ]);
        $responseForward->assertRedirect();

        $ticket->refresh();
        $this->assertEquals('Menunggu Disposisi', $ticket->status);
        $this->assertNull($ticket->department_id);
        $this->assertNotNull($ticket->verified_at);

        // Kadiv Setuju dan teruskan ke Bagian Umum.
        // Setuju TIDAK pakai alasan, tapi file disposisi wajib dilampirkan.
        $responseDisposition = $this->actingAs($this->kadiv)
            ->post(route('tickets.disposition', $ticket), [
                'decision' => 'Setuju',
                'department_id' => 1,
                'disposition_file' => UploadedFile::fake()->create('disposisi.pdf', 100, 'application/pdf'),
            ]);
        $responseDisposition->assertRedirect();

        $ticket->refresh();
        $this->assertEquals('Didistribusikan', $ticket->status);
        $this->assertEquals(1, $ticket->department_id);
        $this->assertEquals('Setuju', $ticket->disposition_decision);
        $this->assertNull($ticket->disposition_reason);
        $this->assertNotNull($ticket->disposition_file_path);
        $this->assertEquals($this->kadiv->id, $ticket->disposition_by);
        $this->assertNotNull($ticket->sla_resolution_start_at);
        $this->assertNotNull($ticket->sla_resolution_due_at);

        // Bagian terima dan selesaikan
        $this->actingAs($this->bagianUmum)->post(route('tickets.accept', $ticket))->assertRedirect();
        $ticket->refresh();
        $this->assertEquals('Dalam Proses', $ticket->status);

        $this->actingAs($this->bagianUmum)->post(route('tickets.complete', $ticket), [
            'notes' => 'Perbaikan selesai.',
        ])->assertRedirect();
        $ticket->refresh();
        $this->assertEquals('Selesai', $ticket->status);

        $this->actingAs($this->user)->post(route('tickets.confirm-close', $ticket), [
            'rating' => 5,
        ])->assertRedirect();
        $ticket->refresh();
        $this->assertEquals('Ditutup Pemohon', $ticket->status);
    }

    /**
     * 8. Kadiv Tolak: pemohon diberi notifikasi beserta alasan,
     * timer SLA resolusi TIDAK berjalan.
     */
    public function test_kadiv_reject_notifies_pemohon_and_does_not_start_resolution_sla(): void
    {
        Notification::fake();
        $ticketService = app(TicketService::class);

        $ticket = $this->makeTicketAwaitingDisposition($ticketService);

        $ticketService->giveDisposition($ticket, $this->kadiv, [
            'decision' => 'Tolak',
            'disposition_reason' => 'Di luar kewenangan operasional.',
        ]);

        $ticket->refresh();
        $this->assertEquals('Ditolak', $ticket->status);
        $this->assertEquals('Tolak', $ticket->disposition_decision);
        $this->assertEquals('Di luar kewenangan operasional.', $ticket->disposition_reason);
        $this->assertNull($ticket->sla_resolution_start_at);

        Notification::assertSentTo($this->user, TicketRejectedNotification::class, function ($notification) {
            return str_contains($notification->reason, 'Di luar kewenangan operasional.');
        });
    }

    /**
     * 9. Kadiv Pending: pemohon diberi notifikasi beserta alasan,
     * timer SLA resolusi TIDAK berjalan.
     */
    public function test_kadiv_pending_notifies_pemohon_and_does_not_start_resolution_sla(): void
    {
        Notification::fake();
        $ticketService = app(TicketService::class);

        $ticket = $this->makeTicketAwaitingDisposition($ticketService);

        $ticketService->giveDisposition($ticket, $this->kadiv, [
            'decision' => 'Pending',
            'disposition_reason' => 'Menunggu kelengkapan data pendukung.',
        ]);

        $ticket->refresh();
        $this->assertEquals('Dipending', $ticket->status);
        $this->assertEquals('Pending', $ticket->disposition_decision);
        $this->assertNull($ticket->sla_resolution_start_at);

        Notification::assertSentTo($this->user, TicketPendingNotification::class, function ($notification) {
            return str_contains($notification->reason, 'Menunggu kelengkapan data pendukung.');
        });
    }

    /**
     * 10. Kadiv bisa disposisi ulang tiket Dipending menjadi Setuju,
     * dan timer SLA resolusi baru jalan sekali saja.
     */
    public function test_kadiv_can_re_dispose_pending_ticket(): void
    {
        $ticketService = app(TicketService::class);

        $ticket = $this->makeTicketAwaitingDisposition($ticketService);

        $ticketService->giveDisposition($ticket, $this->kadiv, [
            'decision' => 'Pending',
            'disposition_reason' => 'Menunggu kelengkapan data pendukung.',
        ]);
        $ticket->refresh();
        $this->assertEquals('Dipending', $ticket->status);
        $this->assertNull($ticket->sla_resolution_start_at);

        $ticketService->giveDisposition($ticket, $this->kadiv, [
            'decision' => 'Setuju',
            'department_id' => 1,
        ]);

        $ticket->refresh();
        $this->assertEquals('Didistribusikan', $ticket->status);
        $this->assertEquals(1, $ticket->department_id);
        // Alasan dari disposisi Pending sebelumnya ikut terhapus saat Setuju.
        $this->assertNull($ticket->disposition_reason);
        $this->assertNotNull($ticket->sla_resolution_start_at);
    }

    /**
     * 11. Operator tidak bisa memberi disposisi, Kadiv tidak bisa meneruskan tiket.
     */
    public function test_operator_cannot_dispose_and_kadiv_cannot_forward(): void
    {
        $ticketService = app(TicketService::class);

        $ticket = $this->makeTicketAwaitingDisposition($ticketService);

        // Operator mencoba disposisi -> 403
        $this->actingAs($this->operator)
            ->post(route('tickets.disposition', $ticket), [
                'decision' => 'Setuju',
                'disposition_reason' => 'Coba disposisi oleh operator.',
                'department_id' => 1,
            ])->assertForbidden();

        // Kadiv mencoba update ala operator -> 403
        $ticket2 = $ticketService->createTicket([
            'title' => 'Permintaan Perbaikan Printer',
            'jenis_pengajuan' => 'Permasalahan',
            'category_id' => $this->categoryPermasalahan->id,
            'description' => 'Printer di ruang staf tidak bisa mencetak dan lampu indikator berkedip merah sejak pagi hari ini sehingga pekerjaan tertunda.',
        ], $this->user);

        $this->actingAs($this->kadiv)
            ->put(route('tickets.update', $ticket2), [
                'status' => 'Menunggu Disposisi',
                'notes' => 'Coba teruskan oleh kadiv.',
            ])->assertForbidden();
    }

    /**
     * 12. Kadiv Setuju tanpa memilih bagian ditolak validasi.
     */
    public function test_kadiv_approve_without_department_fails_validation(): void
    {
        $ticketService = app(TicketService::class);

        $ticket = $this->makeTicketAwaitingDisposition($ticketService);

        $response = $this->actingAs($this->kadiv)
            ->post(route('tickets.disposition', $ticket), [
                'decision' => 'Setuju',
                'disposition_reason' => 'Disetujui tanpa bagian.',
                'disposition_file' => UploadedFile::fake()->create('disposisi.pdf', 50, 'application/pdf'),
            ]);

        $response->assertSessionHasErrors('department_id');

        $ticket->refresh();
        $this->assertEquals('Menunggu Disposisi', $ticket->status);
        $this->assertNull($ticket->sla_resolution_start_at);
    }

    /**
     * 12a. Kadiv Setuju tanpa file disposisi ditolak validasi
     * (file wajib saat tiket belum punya file disposisi).
     */
    public function test_kadiv_approve_without_file_fails_validation(): void
    {
        $ticketService = app(TicketService::class);

        $ticket = $this->makeTicketAwaitingDisposition($ticketService);

        $response = $this->actingAs($this->kadiv)
            ->post(route('tickets.disposition', $ticket), [
                'decision' => 'Setuju',
                'department_id' => 1,
            ]);

        $response->assertSessionHasErrors('disposition_file');

        $ticket->refresh();
        $this->assertEquals('Menunggu Disposisi', $ticket->status);
        $this->assertNull($ticket->sla_resolution_start_at);
    }

    /**
     * 12b. Kadiv Tolak tanpa alasan ditolak validasi
     * (alasan wajib jika Tolak / Pending).
     */
    public function test_kadiv_reject_without_reason_fails_validation(): void
    {
        $ticketService = app(TicketService::class);

        $ticket = $this->makeTicketAwaitingDisposition($ticketService);

        $response = $this->actingAs($this->kadiv)
            ->post(route('tickets.disposition', $ticket), [
                'decision' => 'Tolak',
                'disposition_file' => UploadedFile::fake()->create('disposisi.pdf', 50, 'application/pdf'),
            ]);

        $response->assertSessionHasErrors('disposition_reason');

        $ticket->refresh();
        $this->assertEquals('Menunggu Disposisi', $ticket->status);
        $this->assertNull($ticket->sla_resolution_start_at);
    }

    /**
     * 12c. Disposisi ulang tiket Dipending tanpa file baru tetap bisa:
     * file disposisi lama tetap dipakai, alasan lama terhapus saat Setuju.
     */
    public function test_kadiv_re_dispose_pending_without_new_file_keeps_old_file(): void
    {
        $ticketService = app(TicketService::class);

        $ticket = $this->makeTicketAwaitingDisposition($ticketService);

        $this->actingAs($this->kadiv)
            ->post(route('tickets.disposition', $ticket), [
                'decision' => 'Pending',
                'disposition_reason' => 'Menunggu kelengkapan data pendukung.',
                'disposition_file' => UploadedFile::fake()->create('disposisi-pending.pdf', 50, 'application/pdf'),
            ])->assertRedirect();

        $ticket->refresh();
        $this->assertEquals('Dipending', $ticket->status);
        $oldFilePath = $ticket->disposition_file_path;
        $this->assertNotNull($oldFilePath);

        // Disposisi ulang ke Setuju tanpa upload file baru dan tanpa alasan.
        $this->actingAs($this->kadiv)
            ->post(route('tickets.disposition', $ticket), [
                'decision' => 'Setuju',
                'department_id' => 1,
            ])->assertRedirect();

        $ticket->refresh();
        $this->assertEquals('Didistribusikan', $ticket->status);
        $this->assertEquals($oldFilePath, $ticket->disposition_file_path);
        $this->assertNull($ticket->disposition_reason);
        $this->assertNotNull($ticket->sla_resolution_start_at);
    }

    /**
     * 13. File disposisi: pemohon tidak bisa akses (403), operator bisa unduh (200).
     */
    public function test_disposition_file_hidden_from_pemohon_but_visible_to_operator(): void
    {
        $ticketService = app(TicketService::class);

        $ticket = $this->makeTicketAwaitingDisposition($ticketService);

        $file = UploadedFile::fake()->create('disposisi-kadiv.pdf', 50, 'application/pdf');

        $this->actingAs($this->kadiv)
            ->post(route('tickets.disposition', $ticket), [
                'decision' => 'Setuju',
                'disposition_reason' => 'Disetujui, file disposisi terlampir.',
                'department_id' => 1,
                'disposition_file' => $file,
            ])->assertRedirect();

        $ticket->refresh();
        $this->assertNotNull($ticket->disposition_file_path);
        $this->assertEquals('disposisi-kadiv.pdf', $ticket->disposition_file_name);
        Storage::disk('public')->assertExists($ticket->disposition_file_path);

        // Pemohon (pemilik tiket) tetap tidak bisa membuka/mengunduh
        $this->actingAs($this->user)
            ->get(route('tickets.disposition-file', $ticket))
            ->assertForbidden();
        $this->actingAs($this->user)
            ->get(route('tickets.disposition-file.download', $ticket))
            ->assertForbidden();

        // Operator bisa mengunduh
        $this->actingAs($this->operator)
            ->get(route('tickets.disposition-file.download', $ticket))
            ->assertStatus(200);
    }

    /**
     * 14. Tiket yang sudah didisposisi Kadiv (Didistribusikan) muncul di
     * antrean dashboard Kabag/Bagian (Tiket Baru + Antrean Tiket Bagian).
     */
    public function test_dispositioned_ticket_appears_in_kabag_dashboard_queue(): void
    {
        $ticketService = app(TicketService::class);

        $ticket = $this->makeTicketAwaitingDisposition($ticketService);

        $ticketService->giveDisposition($ticket, $this->kadiv, [
            'decision' => 'Setuju',
            'department_id' => 1,
        ], UploadedFile::fake()->create('disposisi.pdf', 50, 'application/pdf'));

        $ticket->refresh();
        $this->assertEquals('Didistribusikan', $ticket->status);

        $response = $this->actingAs($this->bagianUmum)
            ->get(route('kabag.dashboard'));

        $response->assertOk();
        $response->assertSee($ticket->ticket_number);
        $response->assertSee('1 Menunggu');
    }

    /**
     * 15. Operator meneruskan tiket lewat form (tanpa catatan): riwayat
     * tertulis "Tiket telah diverifikasi, sedang menunggu disposisi Kadiv",
     * dan Kadiv menerima notifikasi minta disposisi.
     */
    public function test_forward_via_http_writes_friendly_history_note_and_notifies_kadiv(): void
    {
        Notification::fake();
        $ticketService = app(TicketService::class);

        $ticket = $ticketService->createTicket([
            'title' => 'Permintaan Perbaikan Printer',
            'jenis_pengajuan' => 'Permasalahan',
            'category_id' => $this->categoryPermasalahan->id,
            'description' => 'Printer di ruang staf tidak bisa mencetak dan lampu indikator berkedip merah sejak pagi hari ini sehingga pekerjaan tertunda.',
        ], $this->user);

        $this->actingAs($this->operator)
            ->put(route('tickets.update', $ticket), [])
            ->assertRedirect();

        $ticket->refresh();
        $this->assertEquals('Menunggu Disposisi', $ticket->status);

        $history = TicketHistory::where('ticket_id', $ticket->id)->latest('id')->first();
        $this->assertNotNull($history);
        $this->assertEquals('Tiket telah diverifikasi, sedang menunggu disposisi Kadiv', $history->notes);

        Notification::assertSentTo($this->kadiv, TicketDispositionRequestedNotification::class);
    }
}
