<?php

namespace App\Controllers;

use App\Models\PeriodeModel;
use App\Models\LogModel;

class PeriodeController extends BaseController
{
    /**
     * POST /periode
     * Body (JSON): { "tahun_ajaran": "2025/2026", "tanggal_mulai": "2026-09-01", "tanggal_selesai": "2026-10-31" }
     * Route dipasang dengan filter auth:admin,superadmin
     */
    public function create()
    {
        $input = $this->request->getJSON(true) ?? [];

        $rules = [
            'tahun_ajaran'    => 'required',
            'tanggal_mulai'   => 'required|valid_date',
            'tanggal_selesai' => 'required|valid_date',
        ];

        if (! $this->validateData($input, $rules)) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'errors'  => $this->validator->getErrors(),
            ]);
        }

        if (strtotime($input['tanggal_selesai']) < strtotime($input['tanggal_mulai'])) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'errors'  => ['tanggal_selesai' => 'Harus setelah atau sama dengan tanggal_mulai.'],
            ]);
        }

        $model   = new PeriodeModel();
        $current = $model->getCurrent();

        if ($current) {
            $model->update($current['periode_id'], [
                'tahun_ajaran'    => $input['tahun_ajaran'],
                'tanggal_mulai'   => $input['tanggal_mulai'],
                'tanggal_selesai' => $input['tanggal_selesai'],
            ]);
            $periode = $model->getCurrent();
        } else {
            $id = $model->insert([
                'tahun_ajaran'    => $input['tahun_ajaran'],
                'tanggal_mulai'   => $input['tanggal_mulai'],
                'tanggal_selesai' => $input['tanggal_selesai'],
                'is_closed'       => false,
                'created_at'      => date('Y-m-d H:i:s'),
            ]);
            $periode = $model->getCurrent() ?? ['periode_id' => $id];
        }

        (new LogModel())->recordSystemLog((int) session()->get('user_id'), "Perbarui jadwal periode seleksi ({$input['tahun_ajaran']})");

        return $this->response->setStatusCode(200)->setJSON([
            'success' => true,
            'message' => 'Jadwal periode seleksi berhasil disimpan.',
            'data'    => $periode,
        ]);
    }

    /**
     * GET /periode/current
     * Route dipasang dengan filter auth (siapa saja yang login boleh lihat)
     */
    public function current()
    {
        $periode = (new PeriodeModel())->ensureCurrent();

        return $this->response->setJSON([
            'success' => true,
            'data'    => $periode,
        ]);
    }

    /**
     * POST /periode/open
     * Buka atau buka kembali Periode Tahap 1 (mengunci Pradita Value hingga periode ditutup kembali).
     * Route dipasang dengan filter auth:admin,superadmin
     */
    public function open()
    {
        $input   = $this->request->getJSON(true) ?? [];
        $periode = (new PeriodeModel())->openPeriodNow($input);

        (new LogModel())->recordSystemLog((int) session()->get('user_id'), 'Membuka periode pendaftaran Tahap 1');

        return $this->response->setJSON([
            'success' => true,
            'message' => 'Periode Tahap 1 berhasil dibuka. Tahap Pradita Value kini dikunci hingga periode Tahap 1 ditutup.',
            'data'    => $periode,
        ]);
    }

    /**
     * POST /periode/close
     * Tutup Periode Tahap 1, tetapkan Top 3 Finalis per Angkatan, buka Pradita Value (Tahap 2),
     * dan kirimkan notifikasi email kelulusan Tahap 1 ke masing-masing Finalis Top 3.
     * Route dipasang dengan filter auth:admin,superadmin
     */
    public function close()
    {
        $result = (new PeriodeModel())->closePeriodNow();

        $totalFinalis = count($result['finalists'] ?? []);
        $emailsSent   = (int) ($result['emails_sent'] ?? 0);

        (new LogModel())->recordSystemLog(
            (int) session()->get('user_id'),
            "Menutup periode Tahap 1 & membuka Pradita Value ({$totalFinalis} finalis Top 3 ditetapkan, {$emailsSent} email terkirim)"
        );

        return $this->response->setJSON([
            'success' => true,
            'message' => "Periode Tahap 1 resmi ditutup & Pradita Value (Tahap 2) telah dibuka! {$totalFinalis} Finalis Top 3 ditetapkan dan {$emailsSent} email notifikasi kelulusan telah dikirim.",
            'data'    => $result,
        ]);
    }

    /**
     * POST /periode/publish-final
     * Umumkan atau tarik pengumuman hasil akhir seleksi kepada mahasiswa.
     */
    public function publishFinal()
    {
        $input     = $this->request->getJSON(true) ?? [];
        $published = array_key_exists('published', $input) ? (bool) $input['published'] : true;

        $model   = new PeriodeModel();
        $current = $model->ensureCurrent();

        if ($published) {
            if (empty($current['is_closed'])) {
                return $this->response->setStatusCode(422)->setJSON([
                    'success' => false,
                    'message' => 'Periode Tahap 1 belum ditutup. Tutup Tahap 1 dan selesaikan penilaian Pradita Value terlebih dahulu.',
                ]);
            }

            $db        = \Config\Database::connect();
            $finalists = $db->table('submission s')
                ->select('s.sub_id, sr.pv_result')
                ->join('users u', 'u.user_id = s.user_id')
                ->join('score_result sr', 'sr.sub_id = s.sub_id', 'left')
                ->whereIn('s.status', ['top3', 'ranked', 'pending_reviewed'])
                ->where('u.deleted_at', null)
                ->get()
                ->getResultArray();

            if (count($finalists) === 0) {
                return $this->response->setStatusCode(422)->setJSON([
                    'success' => false,
                    'message' => 'Belum ada finalis Top 3 yang ditetapkan untuk diumumkan.',
                ]);
            }

            $unfinished = 0;
            foreach ($finalists as $fin) {
                if ($fin['pv_result'] === null) {
                    $unfinished++;
                }
            }

            if ($unfinished > 0) {
                return $this->response->setStatusCode(422)->setJSON([
                    'success' => false,
                    'message' => "Hasil akhir belum dapat diumumkan karena {$unfinished} finalis belum menyelesaikan penilaian Pradita Value.",
                ]);
            }
        }

        $model->setFinalPublished((int) $current['periode_id'], $published);

        $actionText = $published ? 'Mengumumkan hasil akhir seleksi' : 'Menarik kembali pengumuman hasil akhir';
        (new LogModel())->recordSystemLog((int) session()->get('user_id'), $actionText);

        return $this->response->setJSON([
            'success' => true,
            'message' => $published
                ? 'Hasil akhir seleksi resmi diumumkan kepada seluruh mahasiswa.'
                : 'Pengumuman hasil akhir ditarik kembali.',
            'data'    => $model->getCurrent(),
        ]);
    }
}
