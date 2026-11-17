<?php

namespace App\Commands;

use App\Models\ScoreResultModel;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

class AiValidate extends BaseCommand
{
    protected $group       = 'AI';
    protected $name        = 'ai:validate';
    protected $description = 'Validasi dokumen menggunakan AI di background.';
    protected $usage       = 'ai:validate <modelClass> <prefix> <folder> <subId> <kategori> <fileName> [namaMahasiswa]';
    protected $arguments   = [
        'modelClass'    => 'Nama class model (App\\Models\\...)',
        'prefix'        => 'Prefix kolom (pres, org, bah)',
        'folder'        => 'Folder upload (prestasi, organisasi, bahasa)',
        'subId'         => 'ID submission',
        'kategori'      => 'Kategori prestasi/organisasi/bahasa',
        'fileName'      => 'Nama file di uploads/{folder}/',
        'namaMahasiswa' => 'Nama mahasiswa',
    ];

    public function run(array $params)
    {
        $modelClass    = $params[0] ?? null;
        $prefix        = $params[1] ?? null;
        $folder        = $params[2] ?? null;
        $subId         = isset($params[3]) ? (int) $params[3] : 0;
        $kategori      = $params[4] ?? null;
        $fileName      = $params[5] ?? null;
        $namaMahasiswa = $params[6] ?? '';

        if (! $modelClass || ! $prefix || ! $folder || ! $subId || ! $fileName) {
            CLI::error('Parameter tidak lengkap.');
            return;
        }

        $filePath = WRITEPATH . 'uploads/' . $folder . '/' . $fileName;
        if (! is_file($filePath)) {
            CLI::error("File tidak ditemukan: {$filePath}");
            return;
        }

        $verdict = 'ragu';
        try {
            $url = env('aiService.baseUrl') . '/verify-certificate';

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
            curl_setopt($ch, CURLOPT_TIMEOUT, 60);
            curl_setopt($ch, CURLOPT_HTTPHEADER, [
                'x-internal-key: ' . env('aiService.internalKey')
            ]);

            $responseBody = curl_exec($ch);
            $httpCode     = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlError    = curl_error($ch);
            curl_close($ch);

            if ($curlError) {
                log_message('error', 'Gagal menghubungi AI service (cURL error): ' . $curlError);
            } elseif ($httpCode !== 200) {
                log_message('error', 'AI Service Error Response (HTTP ' . $httpCode . '): ' . $responseBody);
            } else {
                $hasil   = json_decode($responseBody, true);
                $verdict = $hasil['verdict'] ?? 'ragu';
            }
        } catch (\Exception $e) {
            log_message('error', 'Gagal menghubungi AI service (Exception): ' . $e->getMessage());
        }

        $model = new $modelClass();
        $doc   = $model->where('sub_id', $subId)->first();
        if (! $doc) {
            return;
        }

        if ($verdict === 'sesuai') {
            $model->update(
                $doc[$prefix . '_id'], 
                [
                    $prefix . '_status' => 'verified',
                    $prefix . '_score'  => $modelClass::SCORES[$kategori] ?? 0,
                ]
            );
        } elseif ($verdict === 'tidak_sesuai') {
            $model->update($doc[$prefix . '_id'], [
                $prefix . '_status' => 'revisi',
                $prefix . '_score'  => 0,
            ]);
        }

        (new ScoreResultModel())->calculateAllResults($subId);
        CLI::write("Validasi AI selesai untuk {$prefix} sub_id {$subId}: verdict={$verdict}", 'green');
    }
}
