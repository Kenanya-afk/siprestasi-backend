<?php

namespace App\Controllers;

use App\Models\IpkModel;
use App\Models\MasterDataModel;
use App\Models\SkpiModel;
use App\Models\SubmissionModel;
use App\Models\UserModel;
use App\Models\PrestasiModel;
use App\Models\BahasaModel;
use App\Models\OrganisasiModel;
use App\Models\LogModel;
use App\Models\ScoreResultModel;
use App\Models\PeriodeModel;
use App\Models\PvQuestionnaireModel;
use App\Models\PvResponseModel;

class PengajuanController extends BaseController
{
    private function checkPeriodOpenForRegistration(bool $allowRevision = false): ?string
    {
        $periode = (new PeriodeModel())->getCurrent();
        if (! $periode) {
            return null;
        }

        $isClosed = in_array($periode['is_closed'], [true, 't', '1', 1], true);
        if ($isClosed) {
            return 'Periode pendaftaran Tahap 1 telah ditutup oleh pengelola.';
        }

        $today = date('Y-m-d');
        if (! empty($periode['tanggal_mulai']) && $today < $periode['tanggal_mulai']) {
            $tglMulai = date('d M Y', strtotime($periode['tanggal_mulai']));
            return "Pendaftaran belum dibuka. Seleksi baru akan dibuka pada {$tglMulai}.";
        }

        if (! $allowRevision && ! empty($periode['tanggal_selesai']) && $today > $periode['tanggal_selesai']) {
            $tglSelesai = date('d M Y', strtotime($periode['tanggal_selesai']));
            return "Batas waktu pendaftaran telah berakhir pada {$tglSelesai}.";
        }

        return null;
    }

    /**
     * POST /pengajuan
     * Buat submission baru (status draft) + tarik IPK & SKPI dari master_data.
     * Route dipasang dengan filter auth:mahasiswa
     */
    public function create()
    {
        if ($periodError = $this->checkPeriodOpenForRegistration()) {
            return $this->response->setStatusCode(403)->setJSON([
                'success' => false,
                'message' => $periodError,
            ]);
        }

        $userId = session()->get('user_id');

        $user = (new UserModel())->find($userId);
        if (! $user) {
            return $this->response->setStatusCode(404)->setJSON([
                'success' => false,
                'message' => 'User tidak ditemukan.',
            ]);
        }

        $submissionModel = new SubmissionModel();
        if ($submissionModel->findActiveByUser($userId)) {
            return $this->response->setStatusCode(409)->setJSON([
                'success' => false,
                'message' => 'Kamu sudah memiliki pengajuan aktif.',
            ]);
        }

        $master = (new MasterDataModel())->findLatestByInduk($user['induk']);
        // === SEMENTARA: validasi master data IPK/SKPI dinonaktifkan (aktif kembali 30-01) ===
        // Data IPK/SKPI opsional; jika belum ada dari kaprodi, mahasiswa tetap bisa mendaftar
        // if (! $master) {
        //     return $this->response->setStatusCode(404)->setJSON([
        //         'success' => false,
        //         'message' => 'Data IPK/SKPI kamu belum tersedia. Hubungi Kaprodi.',
        //     ]);
        // }

        $ipkModel  = new IpkModel();
        $skpiModel = new SkpiModel();

        $ipkNilai  = $master['ipk'] ?? 0;
        $skpiNilai = $master['skpi'] ?? 0;
        $ipkScore  = $master ? $ipkModel->convertIpkScore((float) $master['ipk']) : 0;
        $skpiScore = $master ? $skpiModel->convertSkpiScore((int) $master['skpi']) : 0;

        $db = \Config\Database::connect();
        $db->transStart();

        $subId = $submissionModel->insert([
            'user_id' => $userId,
            'status'  => 'draft',
        ]);

        $ipkModel->insert([
            'sub_id'    => $subId,
            'ipk_nilai' => $ipkNilai,
            'ipk_score' => $ipkScore,
        ]);

        $skpiModel->insert([
            'sub_id'     => $subId,
            'skpi_nilai' => $skpiNilai,
            'skpi_score' => $skpiScore,
        ]);

        $db->transComplete();

        if (! $db->transStatus()) {
            return $this->response->setStatusCode(500)->setJSON([
                'success' => false,
                'message' => 'Gagal membuat pengajuan.',
            ]);
        }

        return $this->response->setStatusCode(201)->setJSON([
            'success' => true,
            'message' => 'Pengajuan berhasil dibuat.',
            'data'    => [
                'sub_id' => $subId,
                'status' => 'draft',
                'ipk'    => ['nilai' => $ipkNilai, 'score' => $ipkScore],
                'skpi'   => ['nilai' => $skpiNilai, 'score' => $skpiScore],
            ],
        ]);
    }
        /**
     * GET /pengajuan/me
     * Route dipasang dengan filter auth:mahasiswa
     */
    public function me()
    {
        $userId = session()->get('user_id');

        $submission = (new SubmissionModel())->findActiveByUser($userId);
        if (! $submission) {
            return $this->response->setStatusCode(404)->setJSON([
                'success' => false,
                'message' => 'Kamu belum memiliki pengajuan.',
            ]);
        }

        $subId = $submission['sub_id'];
        $db    = \Config\Database::connect();

        return $this->response->setJSON([
            'success' => true,
            'data'    => [
                'sub_id'          => $subId,
                'status'          => $submission['status'],
                'peer_reviewer_1' => $submission['peer_reviewer_1'],
                'peer_reviewer_2' => $submission['peer_reviewer_2'],
                'peer_reviewer_3' => $submission['peer_reviewer_3'],
                'ipk'             => $db->table('ipk')->where('sub_id', $subId)->get()->getRowArray(),
                'skpi'            => $db->table('skpi')->where('sub_id', $subId)->get()->getRowArray(),
                'prestasi'        => $db->table('prestasi')->where('sub_id', $subId)->get()->getRowArray(),
                'organisasi'      => $db->table('organisasi')->where('sub_id', $subId)->get()->getRowArray(),
                'bahasa'          => $db->table('bahasa')->where('sub_id', $subId)->get()->getRowArray(),
            ],
        ]);   
    }

        /**
     * POST /pengajuan/prestasi
     * Body (form-data): pres_cat, pres_file (file)
     * Route dipasang dengan filter auth:mahasiswa
     */
    /** POST /pengajuan/prestasi (form-data: pres_cat, pres_file) */
    public function uploadPrestasi()
    {
        return $this->saveCategoryUpload(PrestasiModel::class, 'pres', 'prestasi', 'Prestasi');
    }

    /** POST /pengajuan/organisasi (form-data: org_cat, org_file) */
    public function uploadOrganisasi()
    {
        return $this->saveCategoryUpload(OrganisasiModel::class, 'org', 'organisasi', 'Organisasi');
    }

    /** POST /pengajuan/bahasa (form-data: bah_cat, bah_file) */
    public function uploadBahasa()
    {
        return $this->saveCategoryUpload(BahasaModel::class, 'bah', 'bahasa', 'Sertifikat bahasa');
    }

    private function categoryConfig(string $category): ?array
    {
        $map = [
            'prestasi'   => [PrestasiModel::class, 'pres', 'prestasi', 'Prestasi'],
            'organisasi' => [OrganisasiModel::class, 'org', 'organisasi', 'Organisasi'],
            'bahasa'     => [BahasaModel::class, 'bah', 'bahasa', 'Sertifikat bahasa'],
        ];

        return $map[$category] ?? null;
    }

    private function stageDir(int $userId, string $txId): ?string
    {
        if (! preg_match('/^[a-zA-Z0-9_-]{8,64}$/', $txId)) {
            return null;
        }

        return WRITEPATH . 'uploads/_staging/' . $userId . '/' . $txId;
    }

    private function removeDir(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }

        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (is_dir($path)) {
                $this->removeDir($path);
            } elseif (is_file($path)) {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }

    private function saveCategoryUpload(string $modelClass, string $prefix, string $folder, string $label)
    {
        $userId     = (int) session()->get('user_id');
        $submission = (new SubmissionModel())->findActiveByUser($userId);

        if (! $submission) {
            return $this->response->setStatusCode(404)->setJSON([
                'success' => false,
                'message' => 'Kamu belum memiliki pengajuan.',
            ]);
        }

        $existingCheck = (new $modelClass())->where('sub_id', $submission['sub_id'])->first();
        $curStatus     = $existingCheck[$prefix . '_status'] ?? '';
        $sedangRevisi  = $existingCheck && ($curStatus === 'revisi' || ($curStatus === 'pending' && ! empty($submission['rejection_notes'])));

        if ($submission['status'] !== 'draft' && ! $sedangRevisi) {
            return $this->response->setStatusCode(403)->setJSON([
                'success' => false,
                'message' => 'Pengajuan sudah dikirim dan dokumen ini tidak dalam status revisi.',
            ]);
        }

        $catField  = $prefix . '_cat';
        $fileField = $prefix . '_file';

        $rules = [
            $catField  => 'required|in_list[' . implode(',', array_keys($modelClass::SCORES)) . ']',
            $fileField => "uploaded[{$fileField}]|max_size[{$fileField},2048]|mime_in[{$fileField},image/jpeg,image/png,application/pdf]",
        ];

        if (! $this->validate($rules)) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'errors'  => $this->validator->getErrors(),
            ]);
        }

        $model    = new $modelClass();
        $kategori = $this->request->getPost($catField);

        $file      = $this->request->getFile($fileField);
        $newName   = $file->getRandomName();
        $uploadDir = WRITEPATH . 'uploads/' . $folder;
        if (! is_dir($uploadDir)) {
            @mkdir($uploadDir, 0775, true);
        }
        $file->move($uploadDir, $newName);
        $newFilePath = $uploadDir . '/' . $newName;

        $data = [
            'sub_id'             => $submission['sub_id'],
            $catField            => $kategori,
            $prefix . '_score'   => 0, // default 0, nanti dihitung di ScoreResultModel
            $fileField           => $newName,
            $prefix . '_status'  => 'pending',
            'catatan'            => null,
        ];

        $db          = \Config\Database::connect();
        $existing    = $model->where('sub_id', $submission['sub_id'])->first();
        $oldFilePath = ($existing && ! empty($existing[$fileField]))
            ? WRITEPATH . 'uploads/' . $folder . '/' . basename((string) $existing[$fileField])
            : null;

        try {
            $db->transBegin();

            if ($existing) {
                $model->update($existing[$prefix . '_id'], $data);
            } else {
                $model->insert($data);
            }

            (new ScoreResultModel())->calculateAllResults((int) $submission['sub_id']);

            if (! empty($submission['rejection_notes'])) {
                (new LogModel())->recordSystemLog($userId, "Mahasiswa mengunggah ulang dokumen revisi untuk pengajuan #{$submission['sub_id']}");
            }

            if ($db->transStatus() === false) {
                throw new \RuntimeException('Transaksi database gagal saat menyimpan dokumen.');
            }

            $db->transCommit();
        } catch (\Throwable $e) {
            $db->transRollback();
            if (is_file($newFilePath)) {
                @unlink($newFilePath);
            }

            return $this->response->setStatusCode(500)->setJSON([
                'success' => false,
                'message' => 'Gagal menyimpan dokumen. Dokumen lama tetap dipertahankan.',
            ]);
        }

        // Hapus file fisik lama hanya setelah transaksi DB berhasil commit
        if ($oldFilePath && is_file($oldFilePath)) {
            @unlink($oldFilePath);
        }

        $user = (new UserModel())->find($userId);
        $this->validateDocumentWithAi($modelClass, $prefix, $folder, (int) $submission['sub_id'], $kategori, $newName, $user['name'] ?? '');

        $docTerbaru = $model->where('sub_id', $submission['sub_id'])->first();

        return $this->response->setStatusCode($existing ? 200 : 201)->setJSON([
            'success' => true,
            'message' => $label . ' berhasil disimpan dan divalidasi.',
            'data'    => [
                $catField           => $docTerbaru[$catField],
                $prefix . '_score'  => $docTerbaru[$prefix . '_score'],
                $prefix . '_status' => $docTerbaru[$prefix . '_status'],
            ],
        ]);
    }

    /**
     * POST /pengajuan/stage/{category}
     * Tahap 1 staging upload: memvalidasi & menyimpan file ke area sementara tanpa menimpa dokumen/DB lama.
     */
    public function stageDocument(string $category)
    {
        $cfg = $this->categoryConfig($category);
        if (! $cfg) {
            return $this->response->setStatusCode(404)->setJSON([
                'success' => false,
                'message' => 'Kategori dokumen tidak valid.',
            ]);
        }

        [$modelClass, $prefix, $folder, $label] = $cfg;
        $userId     = (int) session()->get('user_id');
        $submission = (new SubmissionModel())->findActiveByUser($userId);

        if (! $submission) {
            return $this->response->setStatusCode(404)->setJSON([
                'success' => false,
                'message' => 'Kamu belum memiliki pengajuan.',
            ]);
        }

        $existingCheck = (new $modelClass())->where('sub_id', $submission['sub_id'])->first();
        $sedangRevisi  = $existingCheck && ($existingCheck[$prefix . '_status'] ?? '') === 'revisi';

        if ($submission['status'] !== 'draft' && ! $sedangRevisi) {
            return $this->response->setStatusCode(403)->setJSON([
                'success' => false,
                'message' => 'Pengajuan sudah dikirim dan dokumen ini tidak dalam status revisi.',
            ]);
        }

        $txId = (string) $this->request->getPost('tx_id');
        $dir  = $this->stageDir($userId, $txId);
        if (! $dir) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'Token transaksi upload tidak valid.',
            ]);
        }

        $catField  = $prefix . '_cat';
        $fileField = $prefix . '_file';

        $rules = [
            $catField  => 'required|in_list[' . implode(',', array_keys($modelClass::SCORES)) . ']',
            $fileField => "uploaded[{$fileField}]|max_size[{$fileField},2048]|mime_in[{$fileField},image/jpeg,image/png,application/pdf]",
        ];

        if (! $this->validate($rules)) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'errors'  => $this->validator->getErrors(),
            ]);
        }

        if (! is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        $file       = $this->request->getFile($fileField);
        $stagedName = $file->getRandomName();
        $file->move($dir, $stagedName);

        file_put_contents($dir . '/' . $category . '.json', json_encode([
            'cat'  => (string) $this->request->getPost($catField),
            'file' => $stagedName,
        ]));

        return $this->response->setJSON([
            'success' => true,
            'message' => $label . ' berhasil di-stage.',
        ]);
    }

    /**
     * DELETE /pengajuan/stage/{txId}
     * Membersihkan file staging ketika salah satu upload gagal atau commit dibatalkan.
     */
    public function discardStage(string $txId)
    {
        $dir = $this->stageDir((int) session()->get('user_id'), $txId);
        if ($dir) {
            $this->removeDir($dir);
        }

        return $this->response->setJSON(['success' => true]);
    }

    /**
     * POST /pengajuan/commit
     * Menyimpan seluruh perubahan dokumen + form_data + optional submit secara transaksional,
     * menjaga file lama tetap utuh hingga transaksi berhasil commit.
     */
    public function commitApplication()
    {
        $userId          = (int) session()->get('user_id');
        $submissionModel = new SubmissionModel();
        $submission      = $submissionModel->findActiveByUser($userId);

        if (! $submission) {
            return $this->response->setStatusCode(404)->setJSON([
                'success' => false,
                'message' => 'Kamu belum memiliki pengajuan.',
            ]);
        }

        $input = $this->request->getJSON(true);
        if (! is_array($input)) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'Payload transaksi harus berupa JSON.',
            ]);
        }

        $rawForm           = $input['form_data'] ?? [];
        $stagedCategories  = array_values(array_unique(array_filter((array) ($input['staged_categories'] ?? []), 'is_string')));
        $deleteCategories  = array_values(array_unique(array_filter((array) ($input['delete_categories'] ?? []), 'is_string')));
        $txId              = (string) ($input['tx_id'] ?? '');
        $shouldSubmit      = ! empty($input['submit']);

        if (! is_array($rawForm)) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'Form harus berupa objek JSON.',
            ]);
        }

        $allowed = [
            'hasPrestasi', 'namaPrestasi', 'tingkatPrestasi', 'tahunPrestasi', 'penyelenggara',
            'hasOrganisasi', 'namaOrganisasi', 'tingkatOrganisasi', 'jabatan', 'periode',
            'hasBahasa', 'bahasa', 'tingkatSertifikat', 'skor', 'tanggalTes', 'lembagaPenerbit', 'tanggalKedaluwarsa',
        ];
        $form = [];
        foreach ($allowed as $key) {
            $value = $rawForm[$key] ?? '';
            if (! is_string($value) || mb_strlen($value) > 500) {
                return $this->response->setStatusCode(422)->setJSON([
                    'success' => false,
                    'message' => 'Isi form tidak valid.',
                ]);
            }
            $form[$key] = $value;
        }

        $db           = \Config\Database::connect();
        $existingDocs = [
            'prestasi'   => $db->table('prestasi')->where('sub_id', $submission['sub_id'])->get()->getRowArray(),
            'organisasi' => $db->table('organisasi')->where('sub_id', $submission['sub_id'])->get()->getRowArray(),
            'bahasa'     => $db->table('bahasa')->where('sub_id', $submission['sub_id'])->get()->getRowArray(),
        ];

        if ($submission['status'] !== 'draft') {
            $existingForm = json_decode((string) ($submission['form_data'] ?? '{}'), true) ?: [];
            $groups = [
                'prestasi'   => ['pres', ['hasPrestasi', 'namaPrestasi', 'tingkatPrestasi', 'tahunPrestasi', 'penyelenggara']],
                'organisasi' => ['org', ['hasOrganisasi', 'namaOrganisasi', 'tingkatOrganisasi', 'jabatan', 'periode']],
                'bahasa'     => ['bah', ['hasBahasa', 'bahasa', 'tingkatSertifikat', 'skor', 'tanggalTes', 'lembagaPenerbit', 'tanggalKedaluwarsa']],
            ];
            foreach ($groups as $table => [$prefix, $keys]) {
                $doc       = $existingDocs[$table] ?? null;
                $docStatus = $doc[$prefix . '_status'] ?? '';
                $editable  = $docStatus === 'revisi' || ($docStatus === 'pending' && ! empty($submission['rejection_notes']));
                if (! $editable) {
                    foreach ($keys as $key) {
                        $form[$key] = $existingForm[$key] ?? '';
                    }
                }
            }
        }

        foreach ($deleteCategories as $delCat) {
            if (! $this->categoryConfig($delCat)) {
                return $this->response->setStatusCode(422)->setJSON(['success' => false, 'message' => 'Kategori hapus tidak valid.']);
            }
            if ($submission['status'] !== 'draft' && ! empty($existingDocs[$delCat])) {
                return $this->response->setStatusCode(403)->setJSON(['success' => false, 'message' => 'Dokumen sudah dikirim dan tidak dapat dihapus.']);
            }
        }

        $stageBaseDir = null;
        $stagedMeta   = [];
        if (count($stagedCategories) > 0) {
            $stageBaseDir = $this->stageDir($userId, $txId);
            if (! $stageBaseDir || ! is_dir($stageBaseDir)) {
                return $this->response->setStatusCode(422)->setJSON([
                    'success' => false,
                    'message' => 'Data upload sementara tidak ditemukan. Silakan ulangi penyimpanan.',
                ]);
            }

            foreach ($stagedCategories as $catKey) {
                $cfg = $this->categoryConfig($catKey);
                if (! $cfg) {
                    return $this->response->setStatusCode(422)->setJSON(['success' => false, 'message' => 'Kategori upload tidak valid.']);
                }
                [$modelClass, $prefix] = $cfg;
                $existingDoc  = $existingDocs[$catKey] ?? null;
                $docStatus    = $existingDoc[$prefix . '_status'] ?? '';
                $sedangRevisi = $existingDoc && ($docStatus === 'revisi' || ($docStatus === 'pending' && ! empty($submission['rejection_notes'])));
                if ($submission['status'] !== 'draft' && ! $sedangRevisi) {
                    return $this->response->setStatusCode(403)->setJSON([
                        'success' => false,
                        'message' => 'Pengajuan sudah dikirim dan dokumen ini tidak dalam status revisi.',
                    ]);
                }

                $metaPath = $stageBaseDir . '/' . $catKey . '.json';
                $meta     = is_file($metaPath) ? json_decode((string) file_get_contents($metaPath), true) : null;
                $stagedFile = (is_array($meta) && ! empty($meta['file']))
                    ? $stageBaseDir . '/' . basename((string) $meta['file'])
                    : null;

                if (! $meta || empty($meta['cat']) || ! isset($modelClass::SCORES[$meta['cat']]) || ! $stagedFile || ! is_file($stagedFile)) {
                    return $this->response->setStatusCode(422)->setJSON([
                        'success' => false,
                        'message' => "Berkas sementara untuk {$catKey} tidak lengkap.",
                    ]);
                }

                $stagedMeta[$catKey] = [
                    'cat'        => $meta['cat'],
                    'stagedPath' => $stagedFile,
                ];
            }
        }

        if ($shouldSubmit) {
            $hasRevisi = ! empty($submission['rejection_notes'])
                || (($existingDocs['prestasi']['pres_status'] ?? '') === 'revisi')
                || (($existingDocs['organisasi']['org_status'] ?? '') === 'revisi')
                || (($existingDocs['bahasa']['bah_status'] ?? '') === 'revisi');

            if ($submission['status'] !== 'draft' && ! $hasRevisi) {
                return $this->response->setStatusCode(409)->setJSON([
                    'success' => false,
                    'message' => 'Pengajuan sudah pernah dikirim dan tidak dalam status revisi.',
                ]);
            }

            if ($periodError = $this->checkPeriodOpenForRegistration($hasRevisi)) {
                return $this->response->setStatusCode(403)->setJSON([
                    'success' => false,
                    'message' => $periodError,
                ]);
            }

            $willHavePres = isset($stagedMeta['prestasi']) || (! in_array('prestasi', $deleteCategories, true) && ! empty($existingDocs['prestasi']));
            $willHaveOrg  = isset($stagedMeta['organisasi']) || (! in_array('organisasi', $deleteCategories, true) && ! empty($existingDocs['organisasi']));
            $willHaveBah  = isset($stagedMeta['bahasa']) || (! in_array('bahasa', $deleteCategories, true) && ! empty($existingDocs['bahasa']));

            $submitErrors = $this->validateSubmissionCompleteness($form, $willHavePres, $willHaveOrg, $willHaveBah);
            if ($submitErrors) {
                return $this->response->setStatusCode(422)->setJSON([
                    'success' => false,
                    'message' => 'Pengajuan belum lengkap.',
                    'errors'  => $submitErrors,
                ]);
            }
        }

        // Pindahkan file baru dari staging ke folder tujuan tanpa menghapus file lama terlebih dahulu
        $movedNewFiles     = [];
        $oldFilesToUnlink  = [];
        $committedUploads  = [];

        foreach ($stagedMeta as $catKey => $info) {
            [$modelClass, $prefix, $folder] = $this->categoryConfig($catKey);
            $destDir = WRITEPATH . 'uploads/' . $folder;
            if (! is_dir($destDir)) {
                @mkdir($destDir, 0775, true);
            }
            $ext     = pathinfo($info['stagedPath'], PATHINFO_EXTENSION);
            $newName = bin2hex(random_bytes(16)) . ($ext ? '.' . $ext : '');
            $dest    = $destDir . '/' . $newName;

            if (! @rename($info['stagedPath'], $dest)) {
                if (! @copy($info['stagedPath'], $dest)) {
                    foreach ($movedNewFiles as $m) {
                        @unlink($m);
                    }

                    return $this->response->setStatusCode(500)->setJSON([
                        'success' => false,
                        'message' => 'Gagal memindahkan dokumen yang diunggah.',
                    ]);
                }
            }

            $movedNewFiles[]           = $dest;
            $committedUploads[$catKey] = [
                'modelClass' => $modelClass,
                'prefix'     => $prefix,
                'folder'     => $folder,
                'cat'        => $info['cat'],
                'fileName'   => $newName,
            ];
        }

        try {
            $db->transBegin();

            foreach ($committedUploads as $catKey => $up) {
                $prefix    = $up['prefix'];
                $fileField = $prefix . '_file';
                $existing  = $existingDocs[$catKey] ?? null;

                if ($existing && ! empty($existing[$fileField])) {
                    $oldFilesToUnlink[] = WRITEPATH . 'uploads/' . $up['folder'] . '/' . basename((string) $existing[$fileField]);
                }

                $nextDocStatus = (! $shouldSubmit && $submission['status'] !== 'draft' && (($existing[$prefix . '_status'] ?? '') === 'revisi' || ! empty($submission['rejection_notes'])))
                    ? 'revisi'
                    : 'pending';

                $rowData = [
                    'sub_id'             => $submission['sub_id'],
                    $prefix . '_cat'     => $up['cat'],
                    $prefix . '_score'   => 0,
                    $fileField           => $up['fileName'],
                    $prefix . '_status'  => $nextDocStatus,
                    'catatan'            => null,
                ];

                $model = new $up['modelClass']();
                if ($existing) {
                    $model->update($existing[$prefix . '_id'], $rowData);
                } else {
                    $model->insert($rowData);
                }
            }

            foreach ($deleteCategories as $delCat) {
                if (isset($committedUploads[$delCat])) {
                    continue;
                }
                [$modelClass, $prefix, $folder] = $this->categoryConfig($delCat);
                $existing = $existingDocs[$delCat] ?? null;
                if ($existing) {
                    $db->table($delCat)->where('sub_id', $submission['sub_id'])->delete();
                    if (! empty($existing[$prefix . '_file'])) {
                        $oldFilesToUnlink[] = WRITEPATH . 'uploads/' . $folder . '/' . basename((string) $existing[$prefix . '_file']);
                    }
                }
            }

            $submissionUpdate = ['form_data' => json_encode($form)];
            $submissionModel->update($submission['sub_id'], $submissionUpdate);

            // Sinkronkan kategori dokumen yang tidak diganti jika tingkat/jabatan form berubah
            $orgLevels = [
                'internasional' => 'internasional', 'nasional' => 'nasional',
                'provinsi' => 'lokal', 'kabupaten-kota' => 'lokal',
                'kecamatan' => 'lokal', 'kampus' => 'lokal', 'lokal' => 'lokal', 'sekolah' => 'lokal',
            ];
            $orgRoles = [
                'ketua' => 'ketua', 'wakil' => 'wakil', 'wakil-ketua' => 'wakil',
                'anggota_aktif' => 'anggota_aktif', 'anggota' => 'anggota_aktif',
                'sekretaris' => 'anggota_aktif', 'bendahara' => 'anggota_aktif',
                'koordinator-divisi' => 'anggota_aktif', 'koordinator' => 'anggota_aktif',
            ];
            $normOrg = ($orgLevels[$form['tingkatOrganisasi'] ?? ''] ?? '') . '_' . ($orgRoles[$form['jabatan'] ?? ''] ?? '');

            $catSyncMap = [
                'prestasi'   => [PrestasiModel::class, 'pres', $form['tingkatPrestasi'] ?? ''],
                'organisasi' => [OrganisasiModel::class, 'org', $normOrg],
                'bahasa'     => [BahasaModel::class, 'bah', $form['tingkatSertifikat'] ?? ''],
            ];

            foreach ($catSyncMap as $table => [$modelClass, $prefix, $newCat]) {
                if (isset($committedUploads[$table]) || in_array($table, $deleteCategories, true)) {
                    continue;
                }
                $doc = $db->table($table)->where('sub_id', $submission['sub_id'])->get()->getRowArray();
                if (! $doc) {
                    continue;
                }
                $docStatus  = $doc[$prefix . '_status'] ?? '';
                $canEditDoc = $submission['status'] === 'draft'
                    || $docStatus === 'revisi'
                    || ($docStatus === 'pending' && ! empty($submission['rejection_notes']));
                $newCat     = trim((string) $newCat);
                if ($canEditDoc && $newCat !== '' && $newCat !== ($doc[$prefix . '_cat'] ?? '') && isset($modelClass::SCORES[$newCat])) {
                    $db->table($table)->where($prefix . '_id', $doc[$prefix . '_id'])->update([
                        $prefix . '_cat'   => $newCat,
                        $prefix . '_score' => $modelClass::SCORES[$newCat],
                    ]);
                }
            }

            if ($shouldSubmit) {
                foreach (['prestasi' => 'pres', 'organisasi' => 'org', 'bahasa' => 'bah'] as $table => $prefix) {
                    $doc = $db->table($table)->where('sub_id', $submission['sub_id'])->get()->getRowArray();
                    if ($doc && ($doc[$prefix . '_status'] ?? '') === 'revisi') {
                        $db->table($table)->where($prefix . '_id', $doc[$prefix . '_id'])->update([
                            $prefix . '_status' => 'pending',
                            'catatan'           => null,
                        ]);
                    }
                }

                $submissionModel->update($submission['sub_id'], [
                    'status'          => 'submitted',
                    'rejection_notes' => null,
                    'reviewed_by'     => null,
                    'submitted_at'    => date('Y-m-d H:i:s'),
                ]);
                (new LogModel())->recordLog($submission['sub_id'], $userId, 'submitted');
            } else {
                $submissionModel->update($submission['sub_id'], [
                    'updated_at' => date('Y-m-d H:i:s'),
                ]);
            }

            (new ScoreResultModel())->calculateAllResults((int) $submission['sub_id']);

            if ($db->transStatus() === false) {
                throw new \RuntimeException('Transaksi database gagal saat menyimpan pengajuan.');
            }

            $db->transCommit();
        } catch (\Throwable $e) {
            $db->transRollback();
            foreach ($movedNewFiles as $m) {
                if (is_file($m)) {
                    @unlink($m);
                }
            }

            return $this->response->setStatusCode(500)->setJSON([
                'success' => false,
                'message' => 'Gagal menyimpan pengajuan. Perubahan dibatalkan dan dokumen lama tetap aman.',
            ]);
        }

        foreach ($oldFilesToUnlink as $oldFile) {
            if (is_file($oldFile)) {
                @unlink($oldFile);
            }
        }
        if ($stageBaseDir) {
            $this->removeDir($stageBaseDir);
        }

        if ($committedUploads) {
            $user = (new UserModel())->find($userId);
            foreach ($committedUploads as $up) {
                $this->validateDocumentWithAi($up['modelClass'], $up['prefix'], $up['folder'], (int) $submission['sub_id'], $up['cat'], $up['fileName'], $user['name'] ?? '');
            }
        }

        return $this->response->setJSON([
            'success' => true,
            'message' => $shouldSubmit ? 'Pengajuan berhasil dikirim.' : 'Perubahan pengajuan berhasil disimpan.',
        ]);
    }

        /**
     * PUT /pengajuan/peer-reviewers
     * Body (JSON): { "peer_reviewer_1": "...", "peer_reviewer_2": "..." }
     */
        /**
     * PUT /pengajuan/peer-reviewers
     * Body (JSON): { "peer_reviewer_1": "...", "peer_reviewer_2": "...", "peer_reviewer_3": "..." }
     */
    public function setPeerReviewers()
    {
        $userId     = session()->get('user_id');
        $submission = (new SubmissionModel())->findActiveByUser($userId);

        if (! $submission) {
            return $this->response->setStatusCode(404)->setJSON([
                'success' => false,
                'message' => 'Kamu belum memiliki pengajuan.',
            ]);
        }

        if ($submission['status'] !== 'top3') {
            return $this->response->setStatusCode(403)->setJSON([
                'success' => false,
                'message' => 'Pengajuan belum masuk Top 3.',
            ]);
        }

        $rawInput = $this->request->getJSON(true) ?? [];
        $input = [
            'peer_reviewer_1' => strtolower(trim((string) ($rawInput['peer_reviewer_1'] ?? ''))),
            'peer_reviewer_2' => strtolower(trim((string) ($rawInput['peer_reviewer_2'] ?? ''))),
            'peer_reviewer_3' => strtolower(trim((string) ($rawInput['peer_reviewer_3'] ?? ''))),
        ];

        $rules = [
            'peer_reviewer_1' => 'required|valid_email',
            'peer_reviewer_2' => 'required|valid_email|differs[peer_reviewer_1]',
            'peer_reviewer_3' => 'required|valid_email|differs[peer_reviewer_1]|differs[peer_reviewer_2]',
        ];

        if (! $this->validateData($input, $rules)) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'errors'  => $this->validator->getErrors(),
            ]);
        }

        $otpService = new \App\Libraries\OtpService();
        $ownEmail   = strtolower(trim((string) session()->get('email')));
        foreach (['peer_reviewer_1', 'peer_reviewer_2', 'peer_reviewer_3'] as $field) {
            if (! $otpService->isAllowedDomain($input[$field])) {
                return $this->response->setStatusCode(422)->setJSON([
                    'success' => false,
                    'errors'  => [$field => 'Email rekan sejawat harus menggunakan email student kampus (@student.pradita.ac.id).'],
                ]);
            }
            if ($input[$field] === $ownEmail) {
                return $this->response->setStatusCode(422)->setJSON([
                    'success' => false,
                    'errors'  => [$field => 'Tidak boleh memakai email sendiri.'],
                ]);
            }
        }

        (new SubmissionModel())->update($submission['sub_id'], [
            'peer_reviewer_1' => $input['peer_reviewer_1'],
            'peer_reviewer_2' => $input['peer_reviewer_2'],
            'peer_reviewer_3' => $input['peer_reviewer_3'],
        ]);
        
        $this->dispatchQuestionnairesIfReady($submission['sub_id']);

        return $this->response->setJSON([
            'success' => true,
            'message' => 'Tiga rekan sejawat berhasil disimpan.',
        ]);
    }

    private function getValidationIndicator(int $subId): string
    {
        $db = \Config\Database::connect();

        $statuses = [];
        foreach (['prestasi' => 'pres_status', 'organisasi' => 'org_status', 'bahasa' => 'bah_status'] as $table => $col) {
            $row = $db->table($table)->select($col)->where('sub_id', $subId)->get()->getRowArray();
            if ($row) {
                $statuses[] = $row[$col];
            }
        }

        if (in_array('ditolak', $statuses, true)) {
            return 'red';
        }
        if (in_array('pending', $statuses, true) || in_array('revisi', $statuses, true)) {
            return 'yellow';
        }
        return 'green';
    }

        /**
     * PUT /pengajuan/{subId}/lecturer-reviewers
     * Body (JSON): { "lecturer_reviewer_1": 5, "lecturer_reviewer_2": 8 }
     * Route dipasang dengan filter auth:admin,superadmin
     * Dipanggil setelah mahasiswa ini ditetapkan Top 3.
     */
    public function setLecturerReviewers($subId)
    {
        $submissionModel = new SubmissionModel();
        $submission      = $submissionModel->find($subId);

        if (! $submission) {
            return $this->response->setStatusCode(404)->setJSON([
                'success' => false,
                'message' => 'Pengajuan tidak ditemukan.',
            ]);
        }

        if ($submission['status'] !== 'top3') {
            return $this->response->setStatusCode(409)->setJSON([
                'success' => false,
                'message' => 'Pengajuan belum masuk Top 3.',
            ]);
        }

        $input = $this->request->getJSON(true) ?? [];

        $rules = [
            'lecturer_reviewer_1' => 'required|is_natural_no_zero',
            'lecturer_reviewer_2' => 'required|is_natural_no_zero|differs[lecturer_reviewer_1]',
        ];

        if (! $this->validateData($input, $rules)) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'errors'  => $this->validator->getErrors(),
            ]);
        }

        $userModel = new UserModel();
        $kaprodi   = $userModel->find($input['lecturer_reviewer_1']);
        $dosen2    = $userModel->find($input['lecturer_reviewer_2']);

        if (! $kaprodi || $kaprodi['role'] !== 'dosen' || ! $kaprodi['is_kaprodi']) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'errors'  => ['lecturer_reviewer_1' => 'User ini bukan Kaprodi.'],
            ]);
        }

        if (! $dosen2 || $dosen2['role'] !== 'dosen') {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'errors'  => ['lecturer_reviewer_2' => 'User ini bukan dosen.'],
            ]);
        }

        $submissionModel->update($subId, [
            'lecturer_reviewer_1' => $input['lecturer_reviewer_1'],
            'lecturer_reviewer_2' => $input['lecturer_reviewer_2'],
        ]);

        $this->dispatchQuestionnairesIfReady($subId);

        return $this->response->setJSON([
            'success' => true,
            'message' => 'Dosen penilai berhasil ditetapkan.',
        ]);
    }
    private function validateSubmissionCompleteness(array $formData, bool $hasPresDoc, bool $hasOrgDoc, bool $hasBahDoc): array
    {
        $errors        = [];
        $hasPrestasi   = $formData['hasPrestasi'] ?? '';
        $hasOrganisasi = $formData['hasOrganisasi'] ?? '';
        $hasBahasa     = $formData['hasBahasa'] ?? '';

        if (! in_array($hasPrestasi, ['ya', 'tidak'], true)) {
            $errors[] = 'Pilihan kategori Prestasi wajib diisi.';
        }
        if (! in_array($hasOrganisasi, ['ya', 'tidak'], true)) {
            $errors[] = 'Pilihan kategori Organisasi wajib diisi.';
        }
        if (! in_array($hasBahasa, ['ya', 'tidak'], true)) {
            $errors[] = 'Pilihan kategori Bahasa Asing wajib diisi.';
        }

        if ($hasPrestasi !== 'ya' && $hasOrganisasi !== 'ya' && $hasBahasa !== 'ya') {
            $errors[] = 'Minimal satu kategori (Prestasi, Organisasi, atau Bahasa Asing) harus diajukan.';
        }

        if ($hasPrestasi === 'ya') {
            if (trim((string) ($formData['namaPrestasi'] ?? '')) === ''
                || trim((string) ($formData['tingkatPrestasi'] ?? '')) === ''
                || trim((string) ($formData['tahunPrestasi'] ?? '')) === ''
                || trim((string) ($formData['penyelenggara'] ?? '')) === '') {
                $errors[] = 'Detail Prestasi (nama, tingkat, tahun, dan penyelenggara) wajib dilengkapi.';
            }
            if (! $hasPresDoc) {
                $errors[] = 'Dokumen Prestasi wajib diunggah.';
            }
        }
        if ($hasOrganisasi === 'ya') {
            if (trim((string) ($formData['namaOrganisasi'] ?? '')) === ''
                || trim((string) ($formData['tingkatOrganisasi'] ?? '')) === ''
                || trim((string) ($formData['jabatan'] ?? '')) === ''
                || trim((string) ($formData['periode'] ?? '')) === '') {
                $errors[] = 'Detail Organisasi (nama, tingkat, jabatan, dan periode) wajib dilengkapi.';
            }
            if (! $hasOrgDoc) {
                $errors[] = 'Dokumen Organisasi wajib diunggah.';
            }
        }
        if ($hasBahasa === 'ya') {
            if (trim((string) ($formData['bahasa'] ?? '')) === ''
                || trim((string) ($formData['tingkatSertifikat'] ?? '')) === ''
                || trim((string) ($formData['skor'] ?? '')) === ''
                || trim((string) ($formData['tanggalTes'] ?? '')) === ''
                || trim((string) ($formData['lembagaPenerbit'] ?? '')) === '') {
                $errors[] = 'Detail Bahasa Asing (bahasa, tingkat sertifikat, skor, tanggal tes, dan lembaga penerbit) wajib dilengkapi.';
            }
            if (! $hasBahDoc) {
                $errors[] = 'Dokumen Bahasa Asing wajib diunggah.';
            }
        }

        return $errors;
    }

    /**
     * POST /pengajuan/submit
     */
    public function submit()
    {
        $userId          = session()->get('user_id');
        $submissionModel = new SubmissionModel();
        $submission      = $submissionModel->findActiveByUser($userId);

        if (! $submission) {
            return $this->response->setStatusCode(404)->setJSON([
                'success' => false,
                'message' => 'Kamu belum memiliki pengajuan.',
            ]);
        }

        $db = \Config\Database::connect();
        $pres = $db->table('prestasi')->where('sub_id', $submission['sub_id'])->get()->getRowArray();
        $org  = $db->table('organisasi')->where('sub_id', $submission['sub_id'])->get()->getRowArray();
        $bah  = $db->table('bahasa')->where('sub_id', $submission['sub_id'])->get()->getRowArray();

        $hasRevisi = ! empty($submission['rejection_notes'])
            || ($pres && $pres['pres_status'] === 'revisi')
            || ($org && $org['org_status'] === 'revisi')
            || ($bah && $bah['bah_status'] === 'revisi');

        if ($submission['status'] !== 'draft' && ! $hasRevisi) {
            return $this->response->setStatusCode(409)->setJSON([
                'success' => false,
                'message' => 'Pengajuan sudah pernah dikirim dan tidak dalam status revisi.',
            ]);
        }

        if ($periodError = $this->checkPeriodOpenForRegistration($hasRevisi)) {
            return $this->response->setStatusCode(403)->setJSON([
                'success' => false,
                'message' => $periodError,
            ]);
        }

        $formData = json_decode((string) ($submission['form_data'] ?? '{}'), true);
        if (! is_array($formData)) {
            $formData = [];
        }

        $errors = $this->validateSubmissionCompleteness($formData, (bool) $pres, (bool) $org, (bool) $bah);

        if ($errors) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'Pengajuan belum lengkap.',
                'errors'  => $errors,
            ]);
        }

        $db->transStart();

        // Bersihkan status revisi pada dokumen jika ada
        foreach (['prestasi' => 'pres', 'organisasi' => 'org', 'bahasa' => 'bah'] as $table => $prefix) {
            $doc = $db->table($table)->where('sub_id', $submission['sub_id'])->get()->getRowArray();
            if ($doc && $doc[$prefix . '_status'] === 'revisi') {
                $db->table($table)->where($prefix . '_id', $doc[$prefix . '_id'])->update([
                    $prefix . '_status' => 'pending',
                    'catatan'           => null,
                ]);
            }
        }

        $submissionModel->update($submission['sub_id'], [
            'status'          => 'submitted',
            'rejection_notes' => null,
            'reviewed_by'     => null,
            'submitted_at'    => date('Y-m-d H:i:s'),
        ]);
        (new LogModel())->recordLog($submission['sub_id'], $userId, 'submitted');
        
        (new ScoreResultModel())->calculateAllResults($submission['sub_id']);

        $db->transComplete();

        if (! $db->transStatus()) {
            return $this->response->setStatusCode(500)->setJSON([
                'success' => false,
                'message' => 'Gagal mengirim pengajuan.',
            ]);
        }

        return $this->response->setJSON([
            'success' => true,
            'message' => 'Pengajuan berhasil dikirim.',
            'data'    => ['sub_id' => $submission['sub_id'], 'status' => 'submitted'],
        ]);
    }

     /**
     * GET /pengajuan/ranking?angkatan=2024
     * Route dipasang dengan filter auth:admin,superadmin
     */
    public function ranking()
    {
        (new PeriodeModel())->closeIfDeadlinePassed();
        
        $angkatan = $this->request->getGet('angkatan');

        if (! $angkatan) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'Parameter angkatan wajib diisi.',
            ]);
        }

        $db = \Config\Database::connect();

        // Hanya tampilkan mahasiswa yang sudah disetujui (diverifikasi) oleh Admin dengan tie-breaker resmi Tahap 1
        $rows = $db->table('score_result sr')
            ->select('sr.sub_id, sr.total_score, sr.ipk_result, sr.skpi_result, sr.status, s.status as sub_status, s.reviewed_by, s.rejection_notes, s.submitted_at, s.created_at, u.name, u.induk, u.year, (COALESCE(sr.ipk_result,0)+COALESCE(sr.skpi_result,0)+COALESCE(sr.pres_result,0)+COALESCE(sr.org_result,0)+COALESCE(sr.bah_result,0)) as tahap1_score', false)
            ->join('submission s', 's.sub_id = sr.sub_id')
            ->join('users u', 'u.user_id = s.user_id')
            ->where('u.year', $angkatan)
            ->where('u.deleted_at', null)
            ->where('s.status !=', 'ditolak')
            ->where('s.status !=', 'draft')
            ->where('s.rejection_notes', null)
            ->where('(s.reviewed_by IS NOT NULL OR s.status IN (\'top3\', \'pending_reviewed\', \'ranked\'))', null, false)
            ->orderBy('tahap1_score', 'DESC')
            ->orderBy('COALESCE(sr.ipk_result, 0)', 'DESC', false)
            ->orderBy('COALESCE(sr.skpi_result, 0)', 'DESC', false)
            ->orderBy('COALESCE(s.submitted_at, s.created_at)', 'ASC', false)
            ->orderBy('s.sub_id', 'ASC')
            ->get()
            ->getResultArray();

        $approvedRows = [];
        foreach ($rows as $row) {
            $subId = (int) $row['sub_id'];
            $pres  = $db->table('prestasi')->where('sub_id', $subId)->get()->getRowArray();
            $org   = $db->table('organisasi')->where('sub_id', $subId)->get()->getRowArray();
            $bah   = $db->table('bahasa')->where('sub_id', $subId)->get()->getRowArray();

            $hasRevisi = ($pres && $pres['pres_status'] === 'revisi')
                || ($org && $org['org_status'] === 'revisi')
                || ($bah && $bah['bah_status'] === 'revisi');

            if ($hasRevisi) {
                continue;
            }

            $row['indicator'] = $this->getValidationIndicator($subId);
            $approvedRows[]   = $row;
        }

        return $this->response->setJSON([
            'success' => true,
            'data'    => $approvedRows,
        ]);
    }

    private function dispatchQuestionnairesIfReady(int $subId): void
    {
        $submissionModel = new SubmissionModel();
        $submission      = $submissionModel->find($subId);

        $reviewersLengkap = ! empty($submission['peer_reviewer_1'])
            && ! empty($submission['peer_reviewer_2'])
            && ! empty($submission['peer_reviewer_3'])
            && ! empty($submission['lecturer_reviewer_1'])
            && ! empty($submission['lecturer_reviewer_2']);

        if (! $reviewersLengkap || $submission['status'] !== 'top3') {
            return; // masih nunggu salah satu pihak (mahasiswa/admin) lengkapi datanya
        }

        $questionnaire = (new PvQuestionnaireModel())->getActive();
        if (! $questionnaire) {
            return; // TODO: idealnya kasih notifikasi ke admin, kuesioner belum disiapkan
        }

        $userModel      = new UserModel();
        $responseModel  = new PvResponseModel();
        $kaprodi        = $userModel->find($submission['lecturer_reviewer_1']);
        $dosenLain      = $userModel->find($submission['lecturer_reviewer_2']);

        $evaluators = [
            ['reviewer' => $submission['peer_reviewer_1'], 'role' => 'sejawat'],
            ['reviewer' => $submission['peer_reviewer_2'], 'role' => 'sejawat'],
            ['reviewer' => $submission['peer_reviewer_3'], 'role' => 'sejawat'],
            ['reviewer' => $kaprodi['email'] ?? '', 'role' => 'dosen'],
            ['reviewer' => $dosenLain['email'] ?? '', 'role' => 'dosen'],
        ];

        foreach ($evaluators as $e) {
            $responseModel->insert([
                'sub_id'      => $subId,
                'quiz_id'     => $questionnaire['quiz_id'],
                'reviewer'    => $e['reviewer'],
                'role'        => $e['role'],
                'status'      => 'pending',
                'token'       => bin2hex(random_bytes(32)),
            ]);
        }

        $submissionModel->update($subId, ['status' => 'pending_reviewed']);
    }

    private function validateDocumentWithAi(string $modelClass, string $prefix, string $folder, int $subId, string $kategori, string $fileName, string $namaMahasiswa): void
    {
        $filePath = WRITEPATH . 'uploads/' . $folder . '/' . $fileName;
        if (! is_file($filePath)) {
            return;
        }

        // Jalankan validasi AI di background agar proses upload & kirim pengajuan mahasiswa instan (<100ms)
        $sparkPath      = escapeshellarg(ROOTPATH . 'spark');
        $argModelClass  = escapeshellarg($modelClass);
        $argPrefix      = escapeshellarg($prefix);
        $argFolder      = escapeshellarg($folder);
        $argSubId       = escapeshellarg((string) $subId);
        $argKategori    = escapeshellarg($kategori);
        $argFileName    = escapeshellarg($fileName);
        $argNama        = escapeshellarg($namaMahasiswa);

        $cmd = "php {$sparkPath} ai:validate {$argModelClass} {$argPrefix} {$argFolder} {$argSubId} {$argKategori} {$argFileName} {$argNama}";

        $dispatched = false;
        try {
            if (strtoupper(substr(PHP_OS, 0, 3)) === 'WIN') {
                if (function_exists('popen') && function_exists('pclose')) {
                    @pclose(@popen("start /B " . $cmd . " > nul 2>&1", 'r'));
                    $dispatched = true;
                }
            } else {
                if (function_exists('exec')) {
                    @exec($cmd . ' > /dev/null 2>&1 &');
                    $dispatched = true;
                }
            }
        } catch (\Throwable $e) {
            log_message('error', 'AI background CLI fallback: ' . $e->getMessage());
        }

        // Fallback langsung via cURL jika exec/popen dinonaktifkan di hosting
        if (! $dispatched && function_exists('curl_init') && env('aiService.baseUrl')) {
            try {
                $url = rtrim((string) env('aiService.baseUrl'), '/') . '/verify-certificate';
                $postData = [
                    'file'     => new \CURLFile($filePath, mime_content_type($filePath) ?: 'application/octet-stream', $fileName),
                    'nama'     => $namaMahasiswa,
                    'kategori' => $kategori,
                    'tipe'     => $folder,
                ];
                $ch = curl_init();
                curl_setopt($ch, CURLOPT_URL, $url);
                curl_setopt($ch, CURLOPT_POST, true);
                curl_setopt($ch, CURLOPT_POSTFIELDS, $postData);
                curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                curl_setopt($ch, CURLOPT_TIMEOUT, 25);
                curl_setopt($ch, CURLOPT_HTTPHEADER, [
                    'x-internal-key: ' . env('aiService.internalKey'),
                ]);
                $responseBody = curl_exec($ch);
                $httpCode     = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                curl_close($ch);

                if ($httpCode === 200 && $responseBody) {
                    $hasil   = json_decode((string) $responseBody, true);
                    $verdict = $hasil['verdict'] ?? 'ragu';
                    $model   = new $modelClass();
                    $doc     = $model->where('sub_id', $subId)->first();
                    if ($doc) {
                        if ($verdict === 'sesuai') {
                            $model->update($doc[$prefix . '_id'], [
                                $prefix . '_status' => 'verified',
                                $prefix . '_score'  => $modelClass::SCORES[$kategori] ?? 0,
                            ]);
                        } elseif ($verdict === 'tidak_sesuai') {
                            $model->update($doc[$prefix . '_id'], [
                                $prefix . '_status' => 'revisi',
                                $prefix . '_score'  => 0,
                            ]);
                        }
                        (new ScoreResultModel())->calculateAllResults($subId);
                    }
                }
            } catch (\Throwable $e) {
                log_message('error', 'AI direct validation error: ' . $e->getMessage());
            }
        }
    }

    /**
     * GET /admin/pengajuan
     * Filter: auth:admin,superadmin
     */
    public function indexAdmin()
    {
        $db = \Config\Database::connect();
        $year = $this->request->getGet('year');
        $status = $this->request->getGet('status');
        $q = trim((string) $this->request->getGet('q'));

        $builder = $db->table('submission s')
            ->select('s.sub_id, s.user_id, s.status, s.rejection_notes, s.reviewed_by, s.form_data, s.created_at, s.submitted_at, u.name, u.induk, u.year, u.email, sr.total_score, sr.status as score_status')
            ->join('users u', 'u.user_id = s.user_id')
            ->join('score_result sr', 'sr.sub_id = s.sub_id', 'left')
            ->where('s.status !=', 'draft')
            ->where('u.deleted_at', null);

        if ($year && $year !== 'Semua') {
            $builder->where('u.year', $year);
        }
        if ($q !== '') {
            $builder->groupStart()
                ->like('u.name', $q, 'both', null, true)
                ->orLike('u.induk', $q, 'both', null, true)
                ->groupEnd();
        }

        $allRows = $builder->orderBy('s.submitted_at', 'DESC')->get()->getResultArray();

        $prestasiDocs = $db->table('prestasi')->get()->getResultArray();
        $organisasiDocs = $db->table('organisasi')->get()->getResultArray();
        $bahasaDocs = $db->table('bahasa')->get()->getResultArray();
        $ipkDocs = $db->table('ipk')->get()->getResultArray();
        $skpiDocs = $db->table('skpi')->get()->getResultArray();

        $presBySub = []; foreach ($prestasiDocs as $p) $presBySub[$p['sub_id']] = $p;
        $orgBySub = []; foreach ($organisasiDocs as $o) $orgBySub[$o['sub_id']] = $o;
        $bahBySub = []; foreach ($bahasaDocs as $b) $bahBySub[$b['sub_id']] = $b;
        $ipkBySub = []; foreach ($ipkDocs as $i) $ipkBySub[$i['sub_id']] = $i;
        $skpiBySub = []; foreach ($skpiDocs as $s) $skpiBySub[$s['sub_id']] = $s;

        $stats = [
            'total' => count($allRows),
            'perlu_ditinjau' => 0,
            'perlu_revisi' => 0,
            'disetujui' => 0,
        ];

        $mapped = [];
        foreach ($allRows as $row) {
            $subId = (int) $row['sub_id'];
            $pres = $presBySub[$subId] ?? null;
            $org = $orgBySub[$subId] ?? null;
            $bah = $bahBySub[$subId] ?? null;
            $ipk = $ipkBySub[$subId] ?? null;
            $skpi = $skpiBySub[$subId] ?? null;

            $uploadedCount = ($ipk ? 1 : 0) + ($skpi ? 1 : 0) + ($pres ? 1 : 0) + ($org ? 1 : 0) + ($bah ? 1 : 0);
            $completeness = "{$uploadedCount}/5 Lengkap";

            $hasRevisi = ! empty($row['rejection_notes'])
                || ($pres && $pres['pres_status'] === 'revisi')
                || ($org && $org['org_status'] === 'revisi')
                || ($bah && $bah['bah_status'] === 'revisi');

            $allVerified = (! $hasRevisi && $row['status'] !== 'ditolak') && (
                ! empty($row['reviewed_by'])
                || in_array($row['status'], ['top3', 'pending_reviewed', 'ranked'], true)
            );

            if ($row['status'] === 'top3' || $row['status'] === 'ranked' || $allVerified) {
                $statusLabel = 'Disetujui';
                $statusType = 'approved';
                $action = 'Lihat Detail';
                $actionType = 'detail';
                $stats['disetujui']++;
            } elseif ($hasRevisi) {
                $statusLabel = 'Perlu Revisi';
                $statusType = 'revision';
                $action = 'Tinjau Revisi';
                $actionType = 'revisi';
                $stats['perlu_revisi']++;
            } elseif ($row['status'] === 'ditolak') {
                $statusLabel = 'Ditolak';
                $statusType = 'rejected';
                $action = 'Lihat Detail';
                $actionType = 'detail';
            } else {
                $statusLabel = 'Perlu Ditinjau';
                $statusType = 'review';
                $action = 'Verifikasi Pengajuan';
                $actionType = 'verify';
                $stats['perlu_ditinjau']++;
            }

            if ($status && $status !== 'Semua Status' && $status !== 'all') {
                if (strtolower($status) !== strtolower($statusLabel)) {
                    continue;
                }
            }

            $dateStr = $row['submitted_at'] ?: $row['created_at'];
            $timestamp = strtotime((string) $dateStr);
            $formattedDate = $timestamp ? date('d M Y, H:i', $timestamp) : '-';

            $parts = explode(' ', trim($row['name']));
            $initials = strtoupper(substr($parts[0] ?? 'M', 0, 1) . substr($parts[1] ?? '', 0, 1));

            $mapped[] = [
                'sub_id'           => $subId,
                'nim'              => $row['induk'],
                'name'             => $row['name'],
                'email'            => $row['email'],
                'initials'         => $initials,
                'prodi'            => 'S1 Informatika',
                'angkatan'         => $row['year'],
                'kelengkapan'      => $completeness,
                'completenessType' => $uploadedCount === 5 ? 'complete' : 'incomplete',
                'status'           => $statusLabel,
                'statusType'       => $statusType,
                'tanggal'          => $formattedDate,
                'action'           => $action,
                'actionType'       => $actionType,
                'total_score'      => $row['total_score'],
            ];
        }

        return $this->response->setJSON([
            'success' => true,
            'data'    => $mapped,
            'stats'   => $stats,
            'periode' => (new PeriodeModel())->ensureCurrent(),
        ]);
    }

    /**
     * GET /admin/pengajuan/{subIdOrNim}
     * Filter: auth:admin,superadmin
     */
    public function detailAdmin($idOrNim)
    {
        $db = \Config\Database::connect();
        $builder = $db->table('submission s')
            ->select('s.*, u.name, u.induk, u.year, u.email, u.contact, u.picture, sr.ipk_result, sr.skpi_result, sr.pres_result, sr.org_result, sr.bah_result, sr.pv_result, sr.total_score')
            ->join('users u', 'u.user_id = s.user_id')
            ->join('score_result sr', 'sr.sub_id = s.sub_id', 'left');

        if (is_numeric($idOrNim) && strlen((string) $idOrNim) < 6) {
            $builder->where('s.sub_id', (int) $idOrNim);
        } else {
            $builder->where('u.induk', (string) $idOrNim);
        }

        $row = $builder->get()->getRowArray();
        if (! $row) {
            return $this->response->setStatusCode(404)->setJSON([
                'success' => false,
                'message' => 'Pengajuan tidak ditemukan.',
            ]);
        }

        $subId = (int) $row['sub_id'];
        $docs = [
            'ipk'        => $db->table('ipk')->where('sub_id', $subId)->get()->getRowArray(),
            'skpi'       => $db->table('skpi')->where('sub_id', $subId)->get()->getRowArray(),
            'prestasi'   => $db->table('prestasi')->where('sub_id', $subId)->get()->getRowArray(),
            'organisasi' => $db->table('organisasi')->where('sub_id', $subId)->get()->getRowArray(),
            'bahasa'     => $db->table('bahasa')->where('sub_id', $subId)->get()->getRowArray(),
        ];

        $master = (new MasterDataModel())->findLatestByInduk((string) $row['induk']);
        if ($master) {
            $ipkModel   = new IpkModel();
            $skpiModel  = new SkpiModel();
            $needRecalc = false;

            $curIpk = $docs['ipk'];
            if (! $curIpk || (float) $curIpk['ipk_nilai'] !== (float) $master['ipk']) {
                $ipkData = ['sub_id' => $subId, 'ipk_nilai' => $master['ipk'], 'ipk_score' => $ipkModel->convertIpkScore((float) $master['ipk'])];
                if ($curIpk) {
                    $ipkModel->update($curIpk['ipk_id'], $ipkData);
                } else {
                    $ipkModel->insert($ipkData);
                }
                $docs['ipk'] = $db->table('ipk')->where('sub_id', $subId)->get()->getRowArray();
                $needRecalc  = true;
            }

            $curSkpi = $docs['skpi'];
            if (! $curSkpi || (int) $curSkpi['skpi_nilai'] !== (int) $master['skpi']) {
                $skpiData = ['sub_id' => $subId, 'skpi_nilai' => $master['skpi'], 'skpi_score' => $skpiModel->convertSkpiScore((int) $master['skpi'])];
                if ($curSkpi) {
                    $skpiModel->update($curSkpi['skpi_id'], $skpiData);
                } else {
                    $skpiModel->insert($skpiData);
                }
                $docs['skpi'] = $db->table('skpi')->where('sub_id', $subId)->get()->getRowArray();
                $needRecalc   = true;
            }

            if ($needRecalc || ((float) ($row['ipk_result'] ?? 0) === 0.0 && (float) $master['ipk'] > 0)) {
                (new ScoreResultModel())->calculateAllResults($subId);
                $freshSr = $db->table('score_result')->where('sub_id', $subId)->get()->getRowArray();
                if ($freshSr) {
                    foreach (['ipk_result', 'skpi_result', 'pres_result', 'org_result', 'bah_result', 'pv_result', 'total_score'] as $k) {
                        $row[$k] = $freshSr[$k];
                    }
                }
            }
        }

        foreach (['prestasi', 'organisasi', 'bahasa'] as $cat) {
            $prefix = ['prestasi' => 'pres', 'organisasi' => 'org', 'bahasa' => 'bah'][$cat];
            if ($docs[$cat] && ! empty($docs[$cat][$prefix . '_file'])) {
                $docs[$cat]['file_url'] = "/api/admin/document/{$subId}/{$cat}";
            }
        }

        $formData = $row['form_data'] ? json_decode($row['form_data'], true) : [];

        $pvResponses = $db->table('pv_responses')->where('sub_id', $subId)->get()->getResultArray();
        $lecturers = [];
        if ($row['lecturer_reviewer_1']) {
            $u = (new UserModel())->select('user_id, name, email, is_kaprodi')->find($row['lecturer_reviewer_1']);
            if ($u) $lecturers[] = $u;
        }
        if ($row['lecturer_reviewer_2']) {
            $u = (new UserModel())->select('user_id, name, email, is_kaprodi')->find($row['lecturer_reviewer_2']);
            if ($u) $lecturers[] = $u;
        }

        $parts = explode(' ', trim($row['name']));
        $initials = strtoupper(substr($parts[0] ?? 'M', 0, 1) . substr($parts[1] ?? '', 0, 1));

        $pres = $docs['prestasi'];
        $org  = $docs['organisasi'];
        $bah  = $docs['bahasa'];
        $hasRevisi = ! empty($row['rejection_notes'])
            || ($pres && $pres['pres_status'] === 'revisi')
            || ($org && $org['org_status'] === 'revisi')
            || ($bah && $bah['bah_status'] === 'revisi');
        $isStage1Approved = (! $hasRevisi && $row['status'] !== 'ditolak') && (
            ! empty($row['reviewed_by'])
            || in_array($row['status'], ['top3', 'pending_reviewed', 'ranked'], true)
        );

        return $this->response->setJSON([
            'success' => true,
            'data'    => [
                'sub_id'             => $subId,
                'user_id'            => (int) $row['user_id'],
                'name'               => $row['name'],
                'nim'                => $row['induk'],
                'email'              => $row['email'],
                'contact'            => $row['contact'],
                'initials'           => $initials,
                'prodi'              => 'S1 Informatika',
                'angkatan'           => $row['year'],
                'status'             => $row['status'],
                'is_stage1_approved' => $isStage1Approved,
                'has_revisi'         => $hasRevisi,
                'notes'              => $row['rejection_notes'] ?? null,
                'submitted_at'       => $row['submitted_at'],
                'form_data'    => $formData,
                'master'       => $master,
                'ipk'          => ($master && $master['ipk'] !== null)
                    ? (float) $master['ipk']
                    : (($docs['ipk'] && (float) ($docs['ipk']['ipk_nilai'] ?? 0) > 0) ? (float) $docs['ipk']['ipk_nilai'] : null),
                'skpi'         => ($master && $master['skpi'] !== null)
                    ? (int) $master['skpi']
                    : (($docs['skpi'] && (int) ($docs['skpi']['skpi_nilai'] ?? 0) > 0) ? (int) $docs['skpi']['skpi_nilai'] : null),
                'documents'    => $docs,
                'score'        => [
                    'ipk'         => $row['ipk_result'],
                    'skpi'        => $row['skpi_result'],
                    'prestasi'    => $row['pres_result'],
                    'organisasi'  => $row['org_result'],
                    'bahasa'      => $row['bah_result'],
                    'pv'          => $row['pv_result'],
                    'total_score' => $row['total_score'],
                ],
                'reviewers'    => [
                    'peer_1'      => $row['peer_reviewer_1'],
                    'peer_2'      => $row['peer_reviewer_2'],
                    'peer_3'      => $row['peer_reviewer_3'],
                    'lecturers'   => $lecturers,
                    'responses'   => $pvResponses,
                ],
            ],
        ]);
    }

    /**
     * GET /admin/document/{subId}/{category}
     * Filter: auth:admin,superadmin
     */
    public function downloadDocumentAdmin($subIdOrNim, string $category)
    {
        $prefix = ['prestasi' => 'pres', 'organisasi' => 'org', 'bahasa' => 'bah'][$category] ?? null;
        if (! $prefix) {
            return $this->response->setStatusCode(404)->setJSON(['success' => false, 'message' => 'Kategori tidak valid.']);
        }

        $db = db_connect();
        $subId = (int) $subIdOrNim;
        if (strlen((string) $subIdOrNim) >= 6) {
            $u = $db->table('users')->where('induk', (string) $subIdOrNim)->get()->getRowArray();
            if ($u) {
                $s = $db->table('submission')->where('user_id', $u['user_id'])->orderBy('sub_id', 'DESC')->get()->getRowArray();
                if ($s) {
                    $subId = (int) $s['sub_id'];
                }
            }
        }

        $doc = $db->table($category)->where('sub_id', $subId)->get()->getRowArray();
        $name = $doc[$prefix . '_file'] ?? '';
        $path = WRITEPATH . 'uploads/' . $category . '/' . basename($name);

        if (! $name || ! is_file($path)) {
            return $this->response->setStatusCode(404)->setJSON(['success' => false, 'message' => 'Dokumen tidak ditemukan di server.']);
        }

        $mime = mime_content_type($path) ?: 'application/pdf';
        return $this->response
            ->setHeader('Content-Type', $mime)
            ->setHeader('Content-Disposition', 'inline; filename="' . basename($name) . '"')
            ->setBody(file_get_contents($path));
    }

    /**
     * PUT /admin/pengajuan/{subId}/status
     * Body: { "status": "approved_tahap1|revisi|pending_reviewed|top3|ditolak", "notes": "..." }
     * Filter: auth:admin,superadmin
     */
    public function updateStatusAdmin(int $subId)
    {
        $submissionModel = new SubmissionModel();
        $submission = $submissionModel->find($subId);
        if (! $submission) {
            return $this->response->setStatusCode(404)->setJSON(['success' => false, 'message' => 'Pengajuan tidak ditemukan.']);
        }

        $input = $this->request->getJSON(true) ?? [];
        $status = $input['status'] ?? null;
        $allowed = ['draft', 'submitted', 'approved_tahap1', 'revisi', 'pending_reviewed', 'top3', 'ranked', 'ditolak'];
        if (! in_array($status, $allowed, true)) {
            return $this->response->setStatusCode(422)->setJSON(['success' => false, 'message' => 'Status tidak valid.']);
        }

        $kategoriMap = [
            'prestasi'   => ['model' => PrestasiModel::class, 'prefix' => 'pres'],
            'organisasi' => ['model' => OrganisasiModel::class, 'prefix' => 'org'],
            'bahasa'     => ['model' => BahasaModel::class, 'prefix' => 'bah'],
        ];

        $notes = $input['notes'] ?? null;

        if ($status === 'approved_tahap1') {
            // Setujui berkas Tahap 1 TANPA membuka Pradita Value (status tetap 'submitted' hingga periode Tahap 1 ditutup)
            foreach ($kategoriMap as $cfg) {
                $modelClass = $cfg['model'];
                $prefix     = $cfg['prefix'];
                $model      = new $modelClass();
                $doc        = $model->where('sub_id', $subId)->first();
                if ($doc) {
                    $score = $modelClass::SCORES[$doc[$prefix . '_cat']] ?? 0;
                    $model->update($doc[$prefix . '_id'], [
                        $prefix . '_status' => 'verified',
                        $prefix . '_score'  => $score,
                        'catatan'           => null,
                    ]);
                }
            }

            (new ScoreResultModel())->calculateAllResults($subId);

            $periode  = (new PeriodeModel())->ensureCurrent();
            $isClosed = ! empty($periode['is_closed']);

            // Selama periode Tahap 1 belum ditutup, jangan pernah ubah ke 'top3'
            $targetStatus = in_array($submission['status'], ['pending_reviewed', 'ranked'], true)
                ? $submission['status']
                : 'submitted';

            $submissionModel->update($subId, [
                'status'          => $targetStatus,
                'reviewed_by'     => session()->get('user_id'),
                'rejection_notes' => null,
            ]);

            // Jika periode sudah ditutup sebelumnya, rekalkulasi Top 3
            if ($isClosed) {
                (new PeriodeModel())->closePeriodNow();
            } else {
                // Kirim email notifikasi bahwa berkas Tahap 1 telah disetujui / diverifikasi
                try {
                    $user = (new UserModel())->find($submission['user_id']);
                    $db   = \Config\Database::connect();
                    $sr   = $db->table('score_result')->where('sub_id', $subId)->get()->getRowArray();
                    if ($user && ! empty($user['email'])) {
                        (new \App\Libraries\OtpMailer())->sendStage1ApprovedNotice(
                            (string) $user['email'],
                            (string) $user['name'],
                            (float) ($sr['total_score'] ?? 0)
                        );
                    }
                } catch (\Throwable $e) {
                    log_message('error', 'Gagal kirim email verifikasi Tahap 1: ' . $e->getMessage());
                }
            }

            (new LogModel())->recordSystemLog((int) session()->get('user_id'), "Setujui verifikasi Tahap 1 pengajuan #{$subId}");

            return $this->response->setJSON([
                'success' => true,
                'message' => 'Berkas pengajuan Tahap 1 berhasil disetujui.',
                'data'    => ['sub_id' => $subId, 'status' => $targetStatus],
            ]);
        }

        if ($status === 'revisi') {
            $catatanRevisi    = $notes ?: 'Periksa kembali kelengkapan dokumen pengajuan.';
            $rawCategories    = $input['categories'] ?? [];
            $targetCategories = ! empty($rawCategories) && is_array($rawCategories)
                ? $rawCategories
                : array_keys($kategoriMap);

            $catLabels = [
                'prestasi'   => 'Prestasi & Penghargaan',
                'organisasi' => 'Pengalaman Organisasi',
                'bahasa'     => 'Kemampuan Bahasa Asing',
            ];
            $revisedLabels = [];

            foreach ($kategoriMap as $catKey => $cfg) {
                $modelClass = $cfg['model'];
                $prefix     = $cfg['prefix'];
                $catField   = $prefix . '_cat';
                $model      = new $modelClass();
                $doc        = $model->where('sub_id', $subId)->first();
                if ($doc) {
                    if (in_array($catKey, $targetCategories, true)) {
                        $model->update($doc[$prefix . '_id'], [
                            $prefix . '_status' => 'revisi',
                            $prefix . '_score'  => 0,
                            'catatan'           => $catatanRevisi,
                        ]);
                        $revisedLabels[] = $catLabels[$catKey] ?? ucfirst($catKey);
                    } else {
                        // Dokumen ini tidak diminta revisi (tetap valid / diverifikasi)
                        if ($doc[$prefix . '_status'] !== 'verified') {
                            $score = $modelClass::SCORES[$doc[$catField]] ?? 0;
                            $model->update($doc[$prefix . '_id'], [
                                $prefix . '_status' => 'verified',
                                $prefix . '_score'  => $score,
                                'catatan'           => null,
                            ]);
                        }
                    }
                }
            }

            (new ScoreResultModel())->calculateAllResults($subId);

            $submissionModel->update($subId, [
                'status'          => 'submitted',
                'rejection_notes' => $catatanRevisi,
                'reviewed_by'     => session()->get('user_id'),
            ]);

            // Kirim email notifikasi bahwa berkas Tahap 1 perlu direvisi
            try {
                $user = (new UserModel())->find($submission['user_id']);
                if ($user && ! empty($user['email'])) {
                    (new \App\Libraries\OtpMailer())->sendStage1RevisionNotice(
                        (string) $user['email'],
                        (string) $user['name'],
                        $catatanRevisi,
                        $revisedLabels
                    );
                }
            } catch (\Throwable $e) {
                log_message('error', 'Gagal kirim email revisi Tahap 1: ' . $e->getMessage());
            }

            $logDetail = count($revisedLabels) > 0 ? ' (' . implode(', ', $revisedLabels) . ')' : '';
            (new LogModel())->recordSystemLog((int) session()->get('user_id'), "Minta revisi pengajuan #{$subId}{$logDetail}");

            return $this->response->setJSON([
                'success' => true,
                'message' => 'Permintaan revisi berhasil dikirim ke mahasiswa.',
                'data'    => [
                    'sub_id'     => $subId,
                    'status'     => 'revisi',
                    'categories' => $revisedLabels,
                ],
            ]);
        }

        $updateData = ['status' => $status];
        if (isset($input['notes'])) {
            $updateData['rejection_notes'] = $input['notes'];
        }
        $updateData['reviewed_by'] = session()->get('user_id');

        $submissionModel->update($subId, $updateData);

        (new LogModel())->recordSystemLog((int) session()->get('user_id'), "Ubah status pengajuan #{$subId} menjadi {$status}");

        return $this->response->setJSON([
            'success' => true,
            'message' => 'Status pengajuan berhasil diperbarui.',
            'data'    => ['sub_id' => $subId, 'status' => $status],
        ]);
    }

    /**
     * GET /admin/pradita-value
     * Filter: auth:admin,superadmin
     */
    public function praditaValueAdmin()
    {
        $db = \Config\Database::connect();
        $rows = $db->table('submission s')
            ->select('s.*, u.name, u.induk, u.year, u.email, sr.total_score, sr.pv_result, sr.ipk_result, sr.skpi_result, sr.pres_result, sr.org_result, sr.bah_result, (COALESCE(sr.ipk_result,0)+COALESCE(sr.skpi_result,0)+COALESCE(sr.pres_result,0)+COALESCE(sr.org_result,0)+COALESCE(sr.bah_result,0)) as tahap1_score', false)
            ->join('users u', 'u.user_id = s.user_id')
            ->join('score_result sr', 'sr.sub_id = s.sub_id', 'left')
            ->whereIn('s.status', ['top3', 'ranked', 'pending_reviewed'])
            ->where('u.deleted_at', null)
            ->orderBy('u.year', 'ASC')
            ->orderBy('sr.total_score', 'DESC')
            ->orderBy('tahap1_score', 'DESC')
            ->orderBy('COALESCE(sr.ipk_result, 0)', 'DESC', false)
            ->orderBy('COALESCE(s.submitted_at, s.created_at)', 'ASC', false)
            ->orderBy('s.sub_id', 'ASC')
            ->get()
            ->getResultArray();

        $allResponses = $db->table('pv_responses')->get()->getResultArray();
        $respBySub = [];
        foreach ($allResponses as $r) {
            $respBySub[$r['sub_id']][] = $r;
        }

        $users = (new UserModel())->findAll();
        $userMap = [];
        foreach ($users as $u) {
            $userMap[$u['user_id']] = $u;
        }

        $finalists = [];
        $rankByYear = [];

        foreach ($rows as $row) {
            $subId = (int) $row['sub_id'];
            $yr = $row['year'];
            $rankByYear[$yr] = ($rankByYear[$yr] ?? 0) + 1;
            $rank = $rankByYear[$yr];

            if ($rank > 3) {
                continue; // Hanya Top 3 dari setiap angkatan yang masuk finalis Pradita Value
            }

            $parts = explode(' ', trim($row['name']));
            $initials = strtoupper(substr($parts[0] ?? 'M', 0, 1) . substr($parts[1] ?? '', 0, 1));

            $responses = $respBySub[$subId] ?? [];
            $sentCount = count($responses);
            $submittedCount = count(array_filter($responses, fn($r) => $r['status'] === 'submitted'));

            $peersCount = ($row['peer_reviewer_1'] ? 1 : 0) + ($row['peer_reviewer_2'] ? 1 : 0) + ($row['peer_reviewer_3'] ? 1 : 0);
            $lecturerCount = ($row['lecturer_reviewer_1'] ? 1 : 0) + ($row['lecturer_reviewer_2'] ? 1 : 0);

            if ($submittedCount >= 5 && $sentCount >= 5) {
                $status = 'Selesai';
                $statusType = 'completed';
            } elseif ($sentCount > 0) {
                $status = 'Penilaian Berlangsung';
                $statusType = 'progress';
            } elseif ($peersCount === 3 && $lecturerCount === 2) {
                $status = 'Siap Dikirim';
                $statusType = 'ready';
            } else {
                $status = 'Menunggu Data Rekan Sejawat';
                $statusType = 'waiting';
            }

            $kaprodi = $userMap[$row['lecturer_reviewer_1']] ?? null;
            $dosen2 = $userMap[$row['lecturer_reviewer_2']] ?? null;

            $finalists[] = [
                'sub_id'         => $subId,
                'id'             => $subId,
                'rank'           => $rank,
                'initials'       => $initials,
                'name'           => $row['name'],
                'nim'            => $row['induk'],
                'prodi'          => 'S1 Informatika',
                'angkatan'       => $row['year'],
                'tahap1'         => (float) $row['tahap1_score'],
                'ipk_result'     => (float) ($row['ipk_result'] ?? 0),
                'submitted_at'   => $row['submitted_at'] ?: ($row['created_at'] ?? ''),
                'pv_result'      => $row['pv_result'] !== null ? (float) $row['pv_result'] : null,
                'peers'          => $peersCount,
                'lecturers'      => $lecturerCount,
                'formsSent'      => $sentCount,
                'responses'      => $submittedCount,
                'status'         => $status,
                'statusType'     => $statusType,
                'kaprodi'        => $kaprodi ? ['id' => $kaprodi['user_id'], 'name' => $kaprodi['name'], 'email' => $kaprodi['email']] : null,
                'dosen2'         => $dosen2 ? ['id' => $dosen2['user_id'], 'name' => $dosen2['name'], 'email' => $dosen2['email']] : null,
                'peer1'          => $row['peer_reviewer_1'],
                'peer2'          => $row['peer_reviewer_2'],
                'peer3'          => $row['peer_reviewer_3'],
                'evaluators'     => $responses,
            ];
        }

        return $this->response->setJSON([
            'success' => true,
            'data'    => $finalists,
            'periode' => (new PeriodeModel())->ensureCurrent(),
        ]);
    }

    /**
     * POST /admin/pengajuan/{subId}/pv-send
     * Filter: auth:admin,superadmin
     */
    public function sendPvAdmin(int $subId)
    {
        $this->dispatchQuestionnairesIfReady($subId);

        $db         = \Config\Database::connect();
        $responses  = $db->table('pv_responses')->where('sub_id', $subId)->get()->getResultArray();
        $submission = (new SubmissionModel())->find($subId);
        $student    = (new UserModel())->find($submission['user_id'] ?? 0);
        $mailer     = new \App\Libraries\PvMailer();

        $sentCount = 0;
        foreach ($responses as $resp) {
            if ($resp['status'] === 'pending') {
                $ok = $mailer->sendEvaluatorLink(
                    $resp['reviewer'],
                    $resp['role'],
                    $student['name'] ?? 'Mahasiswa',
                    $resp['token']
                );
                if ($ok) {
                    $sentCount++;
                }
            }
        }

        return $this->response->setJSON([
            'success'    => true,
            'message'    => "Form Pradita Value berhasil dikirim ({$sentCount} email terkirim).",
            'sent_count' => $sentCount,
        ]);
    }

    /**
     * GET /admin/dosen
     * Filter: auth:admin,superadmin
     */
    public function listDosen()
    {
        $dosen = (new UserModel())
            ->select('user_id, name, email, is_kaprodi')
            ->where('role', 'dosen')
            ->where('is_active', true)
            ->where('deleted_at', null)
            ->findAll();

        return $this->response->setJSON([
            'success' => true,
            'data'    => $dosen,
        ]);
    }
}

