<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Ticket extends Model
{
    use HasFactory;

    protected $table = 'tickets';

    protected $fillable = [
        'ticket_number',
        'title',
        'user_id',
        'category_id',
        'department_id',
        'assigned_to',
        'disposed_by',
        'priority',
        'jenis_pengajuan',
        'status',
        'description',
        'disposition_notes',
        'disposed_at',
        'disposition_decision',
        'disposition_reason',
        'disposition_file_path',
        'disposition_file_name',
        'disposition_by',
        'disposition_at',
        'attachment_path',
        'sla_response_start_at',
        'sla_response_due_at',
        'verified_at',
        'verified_by',
        'sla_response_time_minutes',
        'sla_response_status',
        'kategori_pekerjaan',
        'skala_eselonisasi',
        'estimasi_biaya',
        'sla_resolution_hours',
        'sla_resolution_start_at',
        'sla_resolution_due_at',
        'resolved_at',
        'sla_resolution_time_minutes',
        'sla_resolution_status',
        'completed_at',
        'confirmation_deadline',
        'closed_at',
        'rating',
        'feedback',
        'custom_fields',
    ];

    protected function casts(): array
    {
        return [
            'disposed_at' => 'datetime',
            'disposition_at' => 'datetime',
            'sla_response_start_at' => 'datetime',
            'sla_response_due_at' => 'datetime',
            'verified_at' => 'datetime',
            'sla_resolution_start_at' => 'datetime',
            'sla_resolution_due_at' => 'datetime',
            'resolved_at' => 'datetime',
            'completed_at' => 'datetime',
            'confirmation_deadline' => 'datetime',
            'closed_at' => 'datetime',
            'estimasi_biaya' => 'decimal:2',
            'custom_fields' => 'array',
        ];
    }

    /**
     * Dynamic Confirmation Info for Requester.
     */
    public function getConfirmationInfoAttribute(): array
    {
        return app(\App\Services\TicketSlaService::class)->getConfirmationInfo($this);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * Get the Operator user who verified the ticket.
     */
    public function verifiedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    /**
     * Get the staff user assigned to process the ticket.
     */
    public function assignedStaff(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    /**
     * Get the Kabag user who disposed the ticket.
     */
    public function disposedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'disposed_by');
    }

    /**
     * Get the Kadiv user who gave the disposition on the ticket.
     */
    public function dispositionBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'disposition_by');
    }

    /**
     * Dynamic SLA Response Time Information.
     */
    public function getSlaResponseAttribute(): array
    {
        return app(\App\Services\TicketSlaService::class)->getSlaResponseInfo($this);
    }

    /**
     * Dynamic SLA Resolution Time Information.
     */
    public function getSlaResolutionAttribute(): array
    {
        return app(\App\Services\TicketSlaService::class)->getSlaResolutionInfo($this);
    }

    /**
     * Get the category of the ticket.
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(TicketCategory::class, 'category_id');
    }

    /**
     * Get the internal department assigned to the ticket.
     */
    public function department(): BelongsTo
    {
        return $this->belongsTo(InternalDepartment::class, 'department_id');
    }

    /**
     * Get the unit kerja assigned to the ticket.
     */
    public function unitKerja()
    {
        if (\Illuminate\Support\Facades\Schema::hasColumn('tickets', 'unit_kerja_id')) {
            return $this->belongsTo(UnitKerja::class, 'unit_kerja_id');
        }

        return $this->hasOneThrough(
            UnitKerja::class,
            User::class,
            'id',
            'id',
            'assigned_to',
            'unit_kerja_id'
        );
    }

    /**
     * Get the history records for the ticket.
     */
    public function histories(): HasMany
    {
        return $this->hasMany(TicketHistory::class, 'ticket_id');
    }

    /**
     * Get the multiple attachment files for the ticket.
     */
    public function attachments(): HasMany
    {
        return $this->hasMany(TicketAttachment::class, 'ticket_id');
    }

    /**
     * Scope a query to only include tickets visible to the given user role.
     */
    public function scopeVisibleTo($query, ?User $user = null)
    {
        $user = $user ?? auth()->user();

        if (!$user) {
            return $query->whereRaw('1 = 0');
        }

        // 1. Superadmin, Operator, Pimpinan/Kepala Divisi: melihat semua tiket
        if ($user->isSuperAdmin() || $user->isOperator() || $user->isKepalaDivisi()) {
            return $query;
        }

        // 2. Role Bagian (bagian_umum, bagian_aset, bagian_pengadaan): melihat semua tiket di bagiannya
        if ($user->isBagian() || $user->isKabag() || $user->isInternalStaff()) {
            return $query->where('department_id', $user->effectiveDepartmentId());
        }

        // 3. User Pemohon: hanya tiket miliknya sendiri
        if ($user->isUser()) {
            return $query->where('user_id', $user->id);
        }

        return $query->whereRaw('1 = 0');
    }

    public function isAwaitingBagianAcceptance(): bool
    {
        return in_array($this->status, ['Diverifikasi', 'Dialokasikan']);
    }

    public function isAwaitingKadivDisposition(): bool
    {
        return in_array($this->status, ['Menunggu Disposisi', 'Dipending']);
    }

    /**
     * Get CSS badge classes for status.
     */
    public function getStatusBadgeAttribute(): string
    {
        return match ($this->status) {
            'Menunggu Verifikasi' => 'bg-amber-50 text-amber-700 border-amber-200',
            'Menunggu Disposisi'  => 'bg-amber-50 text-amber-700 border-amber-200',
            'Dipending'           => 'bg-orange-50 text-orange-700 border-orange-200',
            'Dialokasikan'        => 'bg-blue-50 text-blue-700 border-blue-200',
            'Diverifikasi'        => 'bg-blue-50 text-blue-700 border-blue-200',
            'Didistribusikan'     => 'bg-indigo-50 text-indigo-700 border-indigo-200',
            'Dalam Proses'        => 'bg-violet-50 text-violet-700 border-violet-200',
            'Selesai'                  => 'bg-emerald-50 text-emerald-700 border-emerald-200',
            'Ditutup Pemohon'          => 'bg-teal-50 text-teal-700 border-teal-200',
            'Ditutup Otomatis (Sistem)' => 'bg-slate-100 text-slate-700 border-slate-300',
            'Ditolak'                  => 'bg-rose-50 text-rose-700 border-rose-200',
            default                    => 'bg-slate-50 text-slate-700 border-slate-200',
        };
    }

    /**
     * Map internal status to role-friendly status label based on viewer's role.
     */
    public static function mapStatusLabel(?string $status, ?User $user = null): string
    {
        if (!$status) {
            return '-';
        }

        $user = $user ?? auth()->user();

        // 1. Role Pemohon (User): gunakan label sederhana ramah pengguna
        if (!$user || $user->isUser()) {
            return match ($status) {
                'Menunggu Verifikasi'                             => 'Diajukan',
                'Menunggu Disposisi'                              => 'Menunggu Disposisi Kadiv',
                'Dipending'                                       => 'Ditunda (Menunggu Keputusan)',
                'Dialokasikan', 'Diverifikasi', 'Didistribusikan' => 'Sedang Ditangani',
                'Dalam Proses'                                    => 'Sedang Dikerjakan',
                'Selesai'                                         => 'Selesai (Menunggu Konfirmasi)',
                'Ditutup Pemohon'                                 => 'Ditutup (Dikonfirmasi)',
                'Ditutup Otomatis (Sistem)'                        => 'Ditutup Otomatis (Kedaluwarsa)',
                'Ditolak'                                         => 'Tidak Dapat Diproses',
                default                                           => $status,
            };
        }

        // 2. Role Operator: menggambarkan penerimaan & verifikasi oleh operator
        if ($user->isOperator()) {
            return match ($status) {
                'Menunggu Verifikasi'                             => 'Menunggu Verifikasi',
                'Menunggu Disposisi'                              => 'Menunggu Disposisi Kadiv',
                'Dipending'                                       => 'Dipending Kadiv',
                'Dialokasikan', 'Diverifikasi'                    => 'Diterima Operator',
                'Didistribusikan'                                 => 'Sedang Ditangani',
                'Dalam Proses'                                    => 'Sedang Dikerjakan',
                'Selesai'                                         => 'Selesai (Menunggu Konfirmasi)',
                'Ditutup Pemohon'                                 => 'Ditutup (Dikonfirmasi)',
                'Ditutup Otomatis (Sistem)'                        => 'Ditutup Otomatis (Kedaluwarsa)',
                'Ditolak'                                         => 'Ditolak',
                default                                           => $status,
            };
        }

        // 3. Role Kabag dan Staf Unit Kerja / Bagian: tindak lanjut di tingkat unit kerja
        if ($user->isBagian() || $user->isKabag() || $user->isUnitKerjaStaf() || $user->isInternalStaff()) {
            return match ($status) {
                'Menunggu Verifikasi'                             => 'Menunggu Verifikasi',
                'Menunggu Disposisi'                              => 'Menunggu Disposisi Kadiv',
                'Dipending'                                       => 'Dipending Kadiv',
                'Dialokasikan', 'Diverifikasi'                    => 'Sedang Ditindaklanjuti Kabag',
                'Didistribusikan'                                 => 'Sedang Ditindaklanjuti',
                'Dalam Proses'                                    => 'Sedang Dikerjakan',
                'Selesai'                                         => 'Selesai (Menunggu Konfirmasi)',
                'Ditutup Pemohon'                                 => 'Ditutup (Dikonfirmasi)',
                'Ditutup Otomatis (Sistem)'                        => 'Ditutup Otomatis (Kedaluwarsa)',
                'Ditolak'                                         => 'Ditolak',
                default                                           => $status,
            };
        }

        // 4. Default / Pimpinan / Admin
        return match ($status) {
            'Menunggu Verifikasi'                             => 'Menunggu Verifikasi',
            'Menunggu Disposisi'                              => 'Menunggu Disposisi',
            'Dipending'                                       => 'Dipending',
            'Dialokasikan', 'Diverifikasi'                    => 'Sedang Ditindaklanjuti Kabag',
            'Didistribusikan'                                 => 'Sedang Ditangani',
            'Dalam Proses'                                    => 'Sedang Dikerjakan',
            'Selesai'                                         => 'Selesai (Menunggu Konfirmasi)',
            'Ditutup Pemohon'                                 => 'Ditutup (Dikonfirmasi)',
            'Ditutup Otomatis (Sistem)'                        => 'Ditutup Otomatis (Kedaluwarsa)',
            'Ditolak'                                         => 'Ditolak',
            default                                           => $status,
        };
    }

    /**
     * Get role-friendly status label for this ticket instance based on given or authenticated user.
     */
    public function getRoleStatusLabel(?User $user = null): string
    {
        return self::mapStatusLabel($this->status, $user);
    }

    /**
     * Dynamic status label attribute for Blade views ($ticket->status_label).
     */
    public function getStatusLabelAttribute(): string
    {
        return $this->getRoleStatusLabel();
    }

    /**
     * Get a user-friendly status label for the ticket requester (pemohon).
     * Translates internal status names to terms that are meaningful to the end user.
     */
    public function getPemohonStatusLabelAttribute(): string
    {
        return match ($this->status) {
            'Menunggu Verifikasi'                             => 'Diajukan',
            'Menunggu Disposisi'                              => 'Menunggu Disposisi Kadiv',
            'Dipending'                                       => 'Ditunda (Menunggu Keputusan)',
            'Dialokasikan', 'Diverifikasi', 'Didistribusikan' => 'Sedang Ditangani',
            'Dalam Proses'                                    => 'Sedang Dikerjakan',
            'Selesai'                                         => 'Selesai (Menunggu Konfirmasi)',
            'Ditutup Pemohon'                                 => 'Ditutup (Dikonfirmasi)',
            'Ditutup Otomatis (Sistem)'                        => 'Ditutup Otomatis (Kedaluwarsa)',
            'Ditolak'                                         => 'Tidak Dapat Diproses',
            default                                           => $this->status,
        };
    }

    /**
     * Get CSS badge classes for priority.
     */
    public function getPriorityBadgeAttribute(): string
    {
        return match ($this->priority) {
            'Kritis'  => 'bg-rose-100 text-rose-900 font-bold ring-1 ring-rose-400',
            'Darurat' => 'bg-rose-100 text-rose-800 font-semibold',
            'Tinggi'  => 'bg-orange-100 text-orange-800',
            'Normal'  => 'bg-blue-100 text-blue-800',
            'Sedang'  => 'bg-amber-100 text-amber-800',
            'Rendah'  => 'bg-emerald-100 text-emerald-800',
            default   => 'bg-slate-100 text-slate-800',
        };
    }

    /**
     * Get CSS badge classes for jenis_pengajuan.
     */
    public function getJenisBadgeAttribute(): string
    {
        return match ($this->jenis_pengajuan) {
            'Permintaan'   => 'bg-sky-50 text-sky-700 border-sky-200',
            'Permasalahan' => 'bg-orange-50 text-orange-700 border-orange-200',
            default        => 'bg-slate-50 text-slate-500 border-slate-200',
        };
    }
}
