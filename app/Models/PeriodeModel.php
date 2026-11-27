<?php

namespace App\Models;

use CodeIgniter\Model;
use App\Libraries\OtpMailer;

class PeriodeModel extends Model
{
    protected $table         = 'periode_pendaftaran';
    protected $primaryKey    = 'periode_id';
    protected $useTimestamps = false;
    protected $allowedFields = ['tahun_ajaran', 'tanggal_mulai', 'tanggal_selesai', 'is_closed', 'created_at'];

    public function isFinalPublished(int $periodeId): bool
    {
        return is_file(WRITEPATH . "final_published_{$periodeId}.flag");
    }

    public function setFinalPublished(int $periodeId, bool $published): void
    {
        $path = WRITEPATH . "final_published_{$periodeId}.flag";
        if ($published) {
            file_put_contents($path, date('c'));
        } elseif (is_file($path)) {
            @unlink($path);
        }
    }

    public function getCurrent(): ?array
    {
        $row = $this->orderBy('periode_id', 'DESC')->first();
        if ($row) {
            $row['is_closed'] = in_array($row['is_closed'], [true, 't', '1', 1], true);
            $row['is_final_published'] = $this->isFinalPublished((int) $row['periode_id']);
        }
        return $row;
    }

    public function ensureCurrent(): array
    {
        $current = $this->getCurrent();
        if ($current) {
            return $current;
        }

        $id = $this->insert([
            'tahun_ajaran'    => '2025/2026',
            'tanggal_mulai'   => date('Y-m-d'),
            'tanggal_selesai' => date('Y-m-d', strtotime('+30 days')),
            'is_closed'       => false,
            'created_at'      => date('Y-m-d H:i:s'),
        ]);

        return $this->getCurrent() ?? [
            'periode_id'      => $id,
            'tahun_ajaran'    => '2025/2026',
            'tanggal_mulai'   => date('Y-m-d'),
            'tanggal_selesai' => date('Y-m-d', strtotime('+30 days')),
            'is_closed'       => false,
        ];
    }

    /**
     * Buka / buka kembali Periode Tahap 1 secara manual oleh Admin.
     * Selama Periode Tahap 1 dibuka, Pradita Value (Tahap 2) terkunci untuk pengajuan yang belum mulai dievaluasi.
     */
    public function openPeriodNow(?array $customData = null): array
    {
        $periode = $this->ensureCurrent();
        $db      = \Config\Database::connect();

        $updateData = [
            'is_closed' => false,
        ];

        if (! empty($customData['tahun_ajaran'])) {
            $updateData['tahun_ajaran'] = $customData['tahun_ajaran'];
        }
        if (! empty($customData['tanggal_mulai'])) {
            $updateData['tanggal_mulai'] = $customData['tanggal_mulai'];
        }
        if (! empty($customData['tanggal_selesai'])) {
            $updateData['tanggal_selesai'] = $customData['tanggal_selesai'];
        } elseif (strtotime((string) ($periode['tanggal_selesai'] ?? '')) < strtotime(date('Y-m-d'))) {
            $updateData['tanggal_selesai'] = date('Y-m-d', strtotime('+30 days'));
        }

        $this->update($periode['periode_id'], $updateData);

        // Kembalikan status 'top3' ke 'submitted' bagi pengajuan yang belum memiliki kuesioner Pradita Value aktif
        // agar Pradita Value kembali terkunci selama periode Tahap 1 masih dibuka.
        $top3Subs = $db->table('submission')->where('status', 'top3')->get()->getResultArray();
        foreach ($top3Subs as $sub) {
            $hasResponses = $db->table('pv_responses')->where('sub_id', $sub['sub_id'])->countAllResults() > 0;
            if (! $hasResponses) {
                $db->table('submission')->where('sub_id', $sub['sub_id'])->update(['status' => 'submitted']);
            }
        }

        return $this->getCurrent();
    }

    /**
     * Tutup Periode Tahap 1 & Buka Pradita Value (Tahap 2) secara manual oleh Admin:
     * 1. Menetapkan Top 3 per angkatan (berdasarkan skor Tahap 1 tertinggi dari berkas yang telah disetujui)
     * 2. Mengubah status Top 3 menjadi 'top3' sehingga menu Pradita Value terbuka bagi mereka
     * 3. Mengirimkan email notifikasi kelulusan Tahap 1 ke masing-masing Finalis Top 3
     */
    public function closePeriodNow(): array
    {
        $periode = $this->ensureCurrent();
        $db      = \Config\Database::connect();

        // Reset dulu pengajuan 'top3' yang belum punya pv_responses ke 'submitted' agar perhitungan Top 3 akurat
        $existingTop3 = $db->table('submission')->where('status', 'top3')->get()->getResultArray();
        foreach ($existingTop3 as $sub) {
            $hasResponses = $db->table('pv_responses')->where('sub_id', $sub['sub_id'])->countAllResults() > 0;
            if (! $hasResponses) {
                $db->table('submission')->where('sub_id', $sub['sub_id'])->update(['status' => 'submitted']);
            }
        }

        // Pastikan seluruh skor terhitung mutakhir
        $scoreResultModel = new ScoreResultModel();
        $activeSubs       = $db->table('submission')
            ->whereIn('status', ['submitted', 'top3', 'pending_reviewed', 'ranked'])
            ->get()
            ->getResultArray();

        foreach ($activeSubs as $s) {
            $scoreResultModel->calculateAllResults((int) $s['sub_id']);
        }

        $angkatanList = $db->table('users')
            ->distinct()
            ->select('year')
            ->where('year IS NOT NULL', null, false)
            ->where('deleted_at', null)
            ->orderBy('year', 'ASC')
            ->get()
            ->getResultArray();

        $mailer            = new OtpMailer();
        $selectedFinalists = [];
        $emailsSent        = 0;

        foreach ($angkatanList as $yrRow) {
            $year = $yrRow['year'];
            if (! $year) {
                continue;
            }

            $candidates = $db->table('submission s')
                ->select('s.sub_id, s.status, s.reviewed_by, s.rejection_notes, u.user_id, u.name, u.induk, u.email, u.year, sr.total_score, (COALESCE(sr.ipk_result,0)+COALESCE(sr.skpi_result,0)+COALESCE(sr.pres_result,0)+COALESCE(sr.org_result,0)+COALESCE(sr.bah_result,0)) as tahap1_score', false)
                ->join('users u', 'u.user_id = s.user_id')
                ->join('score_result sr', 'sr.sub_id = s.sub_id', 'left')
                ->where('u.year', $year)
                ->where('u.deleted_at', null)
                ->where('s.rejection_notes', null)
                ->whereIn('s.status', ['submitted', 'top3', 'pending_reviewed', 'ranked'])
                ->orderBy('tahap1_score', 'DESC')
                ->orderBy('COALESCE(sr.ipk_result, 0)', 'DESC', false)
                ->orderBy('COALESCE(sr.skpi_result, 0)', 'DESC', false)
                ->orderBy('COALESCE(s.submitted_at, s.created_at)', 'ASC', false)
                ->orderBy('s.sub_id', 'ASC')
                ->get()
                ->getResultArray();

            // Hanya kandidat yang berkas Tahap 1-nya sudah diverifikasi / disetujui Admin
            $verifiedCandidates = [];

            foreach ($candidates as $cand) {
                $subId = (int) $cand['sub_id'];
                $pres  = $db->table('prestasi')->where('sub_id', $subId)->get()->getRowArray();
                $org   = $db->table('organisasi')->where('sub_id', $subId)->get()->getRowArray();
                $bah   = $db->table('bahasa')->where('sub_id', $subId)->get()->getRowArray();

                $hasRevisiOrDitolak = ! empty($cand['rejection_notes'])
                    || ($pres && in_array($pres['pres_status'], ['revisi', 'ditolak'], true))
                    || ($org && in_array($org['org_status'], ['revisi', 'ditolak'], true))
                    || ($bah && in_array($bah['bah_status'], ['revisi', 'ditolak'], true));

                if ($hasRevisiOrDitolak) {
                    continue;
                }

                $uploadedStatuses = array_values(array_filter([
                    $pres ? $pres['pres_status'] : null,
                    $org  ? $org['org_status']  : null,
                    $bah  ? $bah['bah_status']  : null,
                ]));

                $isApproved = ! empty($cand['reviewed_by'])
                    || (count($uploadedStatuses) > 0 && count(array_filter($uploadedStatuses, fn($st) => $st === 'verified')) === count($uploadedStatuses))
                    || in_array($cand['status'], ['top3', 'pending_reviewed', 'ranked'], true);

                if ($isApproved) {
                    $verifiedCandidates[] = $cand;
                }
            }

            $top3 = array_slice($verifiedCandidates, 0, 3);

            foreach ($top3 as $idx => $winner) {
                $rank  = $idx + 1;
                $subId = (int) $winner['sub_id'];

                if ($winner['status'] === 'submitted') {
                    $db->table('submission')->where('sub_id', $subId)->update(['status' => 'top3']);
                }

                $emailOk = false;
                try {
                    if (! empty($winner['email'])) {
                        $emailOk = $mailer->sendStage1PassedTop3Notice(
                            (string) $winner['email'],
                            (string) $winner['name'],
                            $rank,
                            (string) $winner['year'],
                            (float) ($winner['total_score'] ?? 0)
                        );
                        if ($emailOk) {
                            $emailsSent++;
                        }
                    }
                } catch (\Throwable $e) {
                    log_message('error', 'Gagal kirim email kelulusan Top 3 ke ' . ($winner['email'] ?? '-') . ': ' . $e->getMessage());
                }

                $selectedFinalists[] = [
                    'sub_id'      => $subId,
                    'name'        => $winner['name'],
                    'nim'         => $winner['induk'],
                    'email'       => $winner['email'],
                    'year'        => $winner['year'],
                    'rank'        => $rank,
                    'total_score' => (float) ($winner['total_score'] ?? 0),
                    'email_sent'  => $emailOk,
                ];
            }
        }

        $this->update($periode['periode_id'], ['is_closed' => true]);

        return [
            'periode'     => $this->getCurrent(),
            'finalists'   => $selectedFinalists,
            'emails_sent' => $emailsSent,
        ];
    }

    /**
     * Dibiarkan aman agar tidak menutup periode secara diam-diam tanpa aksi Admin.
     */
    public function closeIfDeadlinePassed(): void
    {
        // Penutupan periode dan pembukaan Pradita Value kini dikontrol secara eksplisit oleh Admin melalui tombol Buka/Tutup Periode.
    }
}
