<?php

namespace App\Controllers;

use App\Models\{UserModel, SubmissionModel, MasterDataModel, PeriodeModel};

class StudentPortalController extends BaseController
{
    public function show()
    {
        $user = (new UserModel())->select('user_id,name,email,induk,year,picture')->find(session('user_id'));
        if ($user) { $user['picture_url'] = !empty($user['picture']) ? base_url('profile/picture') : null; }
        if (!$user) {
            return $this->response->setStatusCode(401)->setJSON(['success' => false, 'message' => 'Akun tidak tersedia. Silakan masuk kembali.']);
        }
        $submission = (new SubmissionModel())->findActiveByUser((int) session('user_id'));
        $master = (new MasterDataModel())->findLatestByInduk($user['induk']);
        $db = db_connect();
        $documents = [];
        foreach (['ipk', 'skpi', 'prestasi', 'organisasi', 'bahasa'] as $table) {
            $documents[$table] = $submission ? $db->table($table)->where('sub_id', $submission['sub_id'])->get()->getRowArray() : null;
        }
        $score = $submission ? $db->table('score_result')->where('sub_id', $submission['sub_id'])->get()->getRowArray() : null;

        if ($submission && $master) {
            $subId = (int) $submission['sub_id'];
            $ipkModel = new \App\Models\IpkModel();
            $skpiModel = new \App\Models\SkpiModel();
            $needRecalc = false;

            $curIpk = $documents['ipk'];
            if (! $curIpk || (float) $curIpk['ipk_nilai'] !== (float) $master['ipk']) {
                $ipkData = ['sub_id' => $subId, 'ipk_nilai' => $master['ipk'], 'ipk_score' => $ipkModel->convertIpkScore((float) $master['ipk'])];
                if ($curIpk) {
                    $ipkModel->update($curIpk['ipk_id'], $ipkData);
                } else {
                    $ipkModel->insert($ipkData);
                }
                $documents['ipk'] = $db->table('ipk')->where('sub_id', $subId)->get()->getRowArray();
                $needRecalc = true;
            }

            $curSkpi = $documents['skpi'];
            if (! $curSkpi || (int) $curSkpi['skpi_nilai'] !== (int) $master['skpi']) {
                $skpiData = ['sub_id' => $subId, 'skpi_nilai' => $master['skpi'], 'skpi_score' => $skpiModel->convertSkpiScore((int) $master['skpi'])];
                if ($curSkpi) {
                    $skpiModel->update($curSkpi['skpi_id'], $skpiData);
                } else {
                    $skpiModel->insert($skpiData);
                }
                $documents['skpi'] = $db->table('skpi')->where('sub_id', $subId)->get()->getRowArray();
                $needRecalc = true;
            }

            if ($needRecalc || ($score && (float) $score['ipk_result'] === 0.0 && (float) $master['ipk'] > 0)) {
                $oldPv = $score['pv_result'] ?? null;
                (new \App\Models\ScoreResultModel())->calculateAllResults($subId);
                if ($oldPv !== null) {
                    (new \App\Models\ScoreResultModel())->applyPvResult($subId, (int) round((float) $oldPv / 0.15));
                }
                $score = $db->table('score_result')->where('sub_id', $subId)->get()->getRowArray();
            }
        }
        // Reviewer tokens and individual scores must never leave this endpoint.
        $reviewers = $submission ? $db->table('pv_responses')->select('reviewer,role,status')->where('sub_id', $submission['sub_id'])->get()->getResultArray() : [];
        $lecturers = [];
        foreach ([1, 2] as $index) {
            $id = $submission['lecturer_reviewer_' . $index] ?? null;
            $lecturers[] = $id ? (new UserModel())->select('user_id,name,email')->find($id) : null;
        }
        $period = (new PeriodeModel())->getCurrent();
        $stage1Rank = null;
        $finalRank = null;
        if ($submission && $score && (!empty($period['is_closed']) || in_array($submission['status'], ['top3', 'pending_reviewed', 'ranked'])) && $submission['status'] !== 'draft') {
            $stage1Rows = $db->table('score_result sr')
                ->select('s.sub_id, (COALESCE(sr.ipk_result,0)+COALESCE(sr.skpi_result,0)+COALESCE(sr.pres_result,0)+COALESCE(sr.org_result,0)+COALESCE(sr.bah_result,0)) as tahap1_score', false)
                ->join('submission s', 's.sub_id = sr.sub_id')
                ->join('users u', 'u.user_id = s.user_id')
                ->where('u.year', $user['year'])
                ->where('u.deleted_at', null)
                ->where('s.status !=', 'ditolak')
                ->where('s.rejection_notes', null)
                ->where('(s.reviewed_by IS NOT NULL OR s.status IN (\'top3\', \'pending_reviewed\', \'ranked\'))', null, false)
                ->orderBy('tahap1_score', 'DESC')
                ->orderBy('COALESCE(sr.ipk_result, 0)', 'DESC', false)
                ->orderBy('COALESCE(sr.skpi_result, 0)', 'DESC', false)
                ->orderBy('COALESCE(s.submitted_at, s.created_at)', 'ASC', false)
                ->orderBy('s.sub_id', 'ASC')
                ->get()
                ->getResultArray();

            foreach ($stage1Rows as $idx => $sRow) {
                if ((int) $sRow['sub_id'] === (int) $submission['sub_id']) {
                    $stage1Rank = $idx + 1;
                    break;
                }
            }

            if (!empty($period['is_final_published']) && $score['pv_result'] !== null) {
                $finalRows = $db->table('score_result sr')
                    ->select('s.sub_id, (COALESCE(sr.ipk_result,0)+COALESCE(sr.skpi_result,0)+COALESCE(sr.pres_result,0)+COALESCE(sr.org_result,0)+COALESCE(sr.bah_result,0)) as tahap1_score', false)
                    ->join('submission s', 's.sub_id = sr.sub_id')
                    ->join('users u', 'u.user_id = s.user_id')
                    ->where('u.year', $user['year'])
                    ->where('u.deleted_at', null)
                    ->whereIn('s.status', ['top3', 'pending_reviewed', 'ranked'])
                    ->where('sr.pv_result IS NOT NULL', null, false)
                    ->orderBy('sr.total_score', 'DESC')
                    ->orderBy('tahap1_score', 'DESC')
                    ->orderBy('COALESCE(sr.ipk_result, 0)', 'DESC', false)
                    ->orderBy('COALESCE(s.submitted_at, s.created_at)', 'ASC', false)
                    ->orderBy('s.sub_id', 'ASC')
                    ->get()
                    ->getResultArray();

                foreach ($finalRows as $idx => $fRow) {
                    if ((int) $fRow['sub_id'] === (int) $submission['sub_id']) {
                        $finalRank = $idx + 1;
                        break;
                    }
                }
            }
        }
        $finalistsByCohort = [];
        if ($period && !empty($period['is_closed']) && !empty($period['is_final_published'])) {
            $finRows = $db->table('submission s')
                ->select('s.sub_id, s.user_id, u.name, u.induk, u.year, sr.total_score, sr.pv_result, sr.ipk_result, sr.skpi_result, sr.pres_result, sr.org_result, sr.bah_result, (COALESCE(sr.ipk_result,0)+COALESCE(sr.skpi_result,0)+COALESCE(sr.pres_result,0)+COALESCE(sr.org_result,0)+COALESCE(sr.bah_result,0)) as tahap1_score', false)
                ->join('users u', 'u.user_id = s.user_id')
                ->join('score_result sr', 'sr.sub_id = s.sub_id', 'left')
                ->whereIn('s.status', ['top3', 'ranked', 'pending_reviewed'])
                ->where('u.deleted_at', null)
                ->where('sr.pv_result IS NOT NULL', null, false)
                ->orderBy('u.year', 'ASC')
                ->orderBy('sr.total_score', 'DESC')
                ->orderBy('tahap1_score', 'DESC')
                ->orderBy('COALESCE(sr.ipk_result, 0)', 'DESC', false)
                ->orderBy('COALESCE(s.submitted_at, s.created_at)', 'ASC', false)
                ->orderBy('s.sub_id', 'ASC')
                ->get()
                ->getResultArray();

            $cohortRanks = [];
            foreach ($finRows as $fr) {
                $yr = (string) ($fr['year'] ?? '');
                $cohortRanks[$yr] = ($cohortRanks[$yr] ?? 0) + 1;
                if ($cohortRanks[$yr] > 3) {
                    continue;
                }
                $t1 = (float) (($fr['ipk_result'] ?? 0) + ($fr['skpi_result'] ?? 0) + ($fr['pres_result'] ?? 0) + ($fr['org_result'] ?? 0) + ($fr['bah_result'] ?? 0));
                $pv = $fr['pv_result'] !== null ? (float) $fr['pv_result'] : null;
                $isCurrent = ((int) $fr['user_id'] === (int) session('user_id'));

                $finalistsByCohort[$yr][] = [
                    'name'              => $fr['name'],
                    'nim'               => $fr['induk'],
                    'angkatan'          => $yr,
                    'rank'              => $cohortRanks[$yr],
                    'finalScore'        => $pv !== null ? (float) ($fr['total_score'] ?? ($t1 + $pv)) : $t1,
                    'tahap1Score'       => $t1,
                    'praditaValueScore' => $pv,
                    'isCurrentStudent'  => $isCurrent,
                    'photoUrl'          => $isCurrent ? ($user['picture_url'] ?? null) : null,
                ];
            }
        }

        return $this->response->setJSON(['success' => true, 'data' => [
            'user' => $user, 'submission' => $submission, 'documents' => $documents,
            'master' => $master,
            'score' => $score, 'rank' => $stage1Rank,
            'stage1_rank' => $stage1Rank, 'final_rank' => $finalRank,
            'reviewers' => $reviewers,
            'lecturers' => $lecturers, 'period' => $period,
            'finalists' => $finalistsByCohort[(string) $user['year']] ?? [],
            'finalistsByCohort' => $finalistsByCohort,
        ]]);
    }

    public function saveForm()
    {
        $model = new SubmissionModel();
        $submission = $model->findActiveByUser((int) session('user_id'));
        if (!$submission) {
            return $this->response->setStatusCode(409)->setJSON(['success' => false, 'message' => 'Form hanya dapat disimpan pada pengajuan draft.']);
        }
        $input = $this->request->getJSON(true) ?? [];
        if (!is_array($input)) {
            return $this->response->setStatusCode(422)->setJSON(['success' => false, 'message' => 'Form harus berupa objek JSON.']);
        }
        $allowed = ['hasPrestasi','namaPrestasi','tingkatPrestasi','tahunPrestasi','penyelenggara',
            'hasOrganisasi','namaOrganisasi','tingkatOrganisasi','jabatan','periode',
            'hasBahasa','bahasa','tingkatSertifikat','skor','tanggalTes','lembagaPenerbit','tanggalKedaluwarsa'];
        $form = [];
        foreach ($allowed as $key) {
            $value = $input[$key] ?? '';
            if (!is_string($value) || mb_strlen($value) > 500) {
                return $this->response->setStatusCode(422)->setJSON(['success' => false, 'message' => 'Isi form tidak valid.']);
            }
            $form[$key] = $value;
        }
        if ($submission['status'] !== 'draft') {
            $existing = json_decode($submission['form_data'] ?? '{}', true) ?: [];
            $groups = [
                'prestasi' => ['pres', ['hasPrestasi','namaPrestasi','tingkatPrestasi','tahunPrestasi','penyelenggara']],
                'organisasi' => ['org', ['hasOrganisasi','namaOrganisasi','tingkatOrganisasi','jabatan','periode']],
                'bahasa' => ['bah', ['hasBahasa','bahasa','tingkatSertifikat','skor','tanggalTes','lembagaPenerbit','tanggalKedaluwarsa']],
            ];
            foreach ($groups as $table => [$prefix, $keys]) {
                $doc = db_connect()->table($table)->where('sub_id', $submission['sub_id'])->get()->getRowArray();
                $docStatus = $doc[$prefix . '_status'] ?? '';
                $isEditableRevision = $docStatus === 'revisi'
                    || ($docStatus === 'pending' && !empty($submission['rejection_notes']));
                if (! $isEditableRevision) {
                    foreach ($keys as $key) $form[$key] = $existing[$key] ?? '';
                }
            }
        }
        $model->update($submission['sub_id'], ['form_data' => json_encode($form)]);

        // BUG-03 & BUG-14 fix: sinkronkan kategori dokumen & hitung ulang skor dengan standar OrganisasiModel::SCORES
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
            'prestasi'   => ['model' => \App\Models\PrestasiModel::class, 'prefix' => 'pres', 'cat' => $form['tingkatPrestasi'] ?? ''],
            'organisasi' => ['model' => \App\Models\OrganisasiModel::class, 'prefix' => 'org', 'cat' => $normOrg],
            'bahasa'     => ['model' => \App\Models\BahasaModel::class, 'prefix' => 'bah', 'cat' => $form['tingkatSertifikat'] ?? ''],
        ];

        $db = db_connect();
        $recalcScore = false;
        foreach ($catSyncMap as $table => $cfg) {
            $doc = $db->table($table)->where('sub_id', $submission['sub_id'])->get()->getRowArray();
            if (! $doc) {
                continue;
            }
            $prefix = $cfg['prefix'];
            $canEditDoc = $submission['status'] === 'draft'
                || ($doc[$prefix . '_status'] ?? '') === 'revisi'
                || (($doc[$prefix . '_status'] ?? '') === 'pending' && !empty($submission['rejection_notes']));
            $newCat = trim((string) $cfg['cat']);
            $modelClass = $cfg['model'];

            if ($canEditDoc && $newCat !== '' && $newCat !== ($doc[$prefix . '_cat'] ?? '') && isset($modelClass::SCORES[$newCat])) {
                $db->table($table)->where($prefix . '_id', $doc[$prefix . '_id'])->update([
                    $prefix . '_cat'   => $newCat,
                    $prefix . '_score' => $modelClass::SCORES[$newCat],
                ]);
                $recalcScore = true;
            }
        }

        if ($recalcScore) {
            (new \App\Models\ScoreResultModel())->calculateAllResults((int) $submission['sub_id']);
        }

        return $this->response->setJSON(['success' => true]);
    }

    public function publicStatus()
    {
        $period = (new PeriodeModel())->getCurrent();
        $rankings = [];

        if ($period && !empty($period['is_closed']) && !empty($period['is_final_published'])) {
            $db = db_connect();
            $rows = $db->table('submission s')
                ->select('s.sub_id, u.name, u.induk, u.year, sr.total_score, sr.pv_result, (COALESCE(sr.ipk_result,0)+COALESCE(sr.skpi_result,0)+COALESCE(sr.pres_result,0)+COALESCE(sr.org_result,0)+COALESCE(sr.bah_result,0)) as tahap1_score', false)
                ->join('users u', 'u.user_id = s.user_id')
                ->join('score_result sr', 'sr.sub_id = s.sub_id')
                ->whereIn('s.status', ['top3', 'ranked', 'pending_reviewed'])
                ->where('u.deleted_at', null)
                ->where('sr.pv_result IS NOT NULL', null, false)
                ->orderBy('sr.total_score', 'DESC')
                ->orderBy('tahap1_score', 'DESC')
                ->orderBy('COALESCE(sr.ipk_result, 0)', 'DESC', false)
                ->orderBy('COALESCE(s.submitted_at, s.created_at)', 'ASC', false)
                ->orderBy('s.sub_id', 'ASC')
                ->get()
                ->getResultArray();

            $cohortCounters = [];
            $overallRank = 0;

            foreach ($rows as $row) {
                $overallRank++;
                $cohort = (string) ($row['year'] ?? '');
                $cohortCounters[$cohort] = ($cohortCounters[$cohort] ?? 0) + 1;

                $rankings[] = [
                    'id'          => (int) $row['sub_id'],
                    'name'        => $row['name'],
                    'nim'         => $row['induk'],
                    'cohort'      => $cohort,
                    'cohortRank'  => $cohortCounters[$cohort],
                    'overallRank' => $overallRank,
                    'score'       => (float) $row['total_score'],
                ];
            }
        }

        return $this->response->setJSON(['success' => true, 'data' => [
            'period'    => $period,
            'rankings'  => $rankings,
            'published' => count($rankings) > 0,
        ]]);
    }

    public function document(string $category)
    {
        $prefix = ['prestasi' => 'pres', 'organisasi' => 'org', 'bahasa' => 'bah'][$category] ?? null;
        $sub = (new SubmissionModel())->findActiveByUser((int) session('user_id'));
        $doc = $prefix && $sub ? db_connect()->table($category)->where('sub_id', $sub['sub_id'])->get()->getRowArray() : null;
        $name = $doc[$prefix . '_file'] ?? '';
        $path = WRITEPATH . 'uploads/' . $category . '/' . basename($name);
        if (!$name || !is_file($path)) {
            return $this->response->setStatusCode(404)->setJSON(['success' => false, 'message' => 'Dokumen tidak ditemukan.']);
        }
        $mime = mime_content_type($path) ?: 'application/pdf';
        return $this->response
            ->setHeader('Content-Type', $mime)
            ->setHeader('Content-Disposition', 'inline; filename="' . basename($name) . '"')
            ->setBody(file_get_contents($path));
    }

    public function removeDocument(string $category)
    {
        $prefix = ['prestasi' => 'pres', 'organisasi' => 'org', 'bahasa' => 'bah'][$category] ?? null;
        $sub = (new SubmissionModel())->findActiveByUser((int) session('user_id'));
        if (!$prefix || !$sub || $sub['status'] !== 'draft') {
            return $this->response->setStatusCode(409)->setJSON(['success' => false, 'message' => 'Hanya dokumen draft yang dapat dihapus.']);
        }
        $db = db_connect();
        $doc = $db->table($category)->where('sub_id', $sub['sub_id'])->get()->getRowArray();
        if ($doc) {
            $db->table($category)->where('sub_id', $sub['sub_id'])->delete();
            $path = WRITEPATH . 'uploads/' . $category . '/' . basename($doc[$prefix . '_file']);
            if (is_file($path)) unlink($path);
            (new \App\Models\ScoreResultModel())->calculateAllResults((int) $sub['sub_id']);
        }
        return $this->response->setJSON(['success' => true]);
    }
}
