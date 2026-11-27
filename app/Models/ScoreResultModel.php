<?php

namespace App\Models;

use CodeIgniter\Model;

class ScoreResultModel extends Model
{
    protected $table         = 'score_result';
    protected $primaryKey    = 'result_id';
    protected $allowedFields = [
        'sub_id', 'ipk_result', 'pres_result', 'skpi_result',
        'pv_result', 'org_result', 'bah_result', 'total_score',
        'status', 'calculated_at',
    ];

    // Bobot resmi Tahap 1: IPK=0.30, SKPI=0.20, Pres=0.20, Org=0.10, Bah=0.05 (Total 0.85 + PV 0.15 = 1.00)
    private const WEIGHT_IPK  = 0.30;
    private const WEIGHT_PRES = 0.20;
    private const WEIGHT_SKPI = 0.20;
    private const WEIGHT_ORG  = 0.10;
    private const WEIGHT_BAH  = 0.05;

    public function calculateAllResults(int $subId): array
    {
        $db = \Config\Database::connect();

        $ipk  = $db->table('ipk')->select('ipk_score')->where('sub_id', $subId)->get()->getRowArray();
        $skpi = $db->table('skpi')->select('skpi_score')->where('sub_id', $subId)->get()->getRowArray();
        $pres = $db->table('prestasi')->select('pres_score')->where('sub_id', $subId)->get()->getRowArray();
        $org  = $db->table('organisasi')->select('org_score')->where('sub_id', $subId)->get()->getRowArray();
        $bah  = $db->table('bahasa')->select('bah_score')->where('sub_id', $subId)->get()->getRowArray();

        $ipkResult  = round((float) ($ipk['ipk_score'] ?? 0) * self::WEIGHT_IPK, 2);
        $skpiResult = round((float) ($skpi['skpi_score'] ?? 0) * self::WEIGHT_SKPI, 2);
        $presResult = round((float) ($pres['pres_score'] ?? 0) * self::WEIGHT_PRES, 2);
        $orgResult  = round((float) ($org['org_score'] ?? 0) * self::WEIGHT_ORG, 2);
        $bahResult  = round((float) ($bah['bah_score'] ?? 0) * self::WEIGHT_BAH, 2);

        $existing   = $this->where('sub_id', $subId)->first();
        $existingPv = ($existing && $existing['pv_result'] !== null) ? (float) $existing['pv_result'] : null;
        $totalScore = $ipkResult + $skpiResult + $presResult + $orgResult + $bahResult + ($existingPv ?? 0);

        $data = [
            'sub_id'        => $subId,
            'ipk_result'    => $ipkResult,
            'skpi_result'   => $skpiResult,
            'pres_result'   => $presResult,
            'org_result'    => $orgResult,
            'bah_result'    => $bahResult,
            'pv_result'     => $existingPv,
            'total_score'   => $totalScore,
            'status'        => 'pending_review',
            'calculated_at' => date('Y-m-d H:i:s'),
        ];

        if ($existing) {
            $this->update($existing['result_id'], $data);
        } else {
            $this->insert($data);
        }

        return $data;
    }

    public function applyPvResult(int $subId, int $pvScore): void
    {
        $existing = $this->where('sub_id', $subId)->first();
        if (! $existing) {
            return;
        }

        $pvResult = round($pvScore * 0.15, 2);
        $totalScore = $existing['ipk_result'] + $existing['pres_result'] + $existing['skpi_result']
            + $existing['org_result'] + $existing['bah_result'] + $pvResult;

        $this->update($existing['result_id'], [
            'pv_result'   => $pvResult,
            'total_score' => $totalScore,
            'status'      => 'pending_review',
        ]);
    }
}