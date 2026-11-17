<?php

namespace App\Commands;

use App\Libraries\PvMailer;
use App\Models\SubmissionModel;
use App\Models\UserModel;
use CodeIgniter\CLI\BaseCommand;

class SendPvMail extends BaseCommand
{
    protected $group       = 'Email';
    protected $name        = 'mail:pv';
    protected $description = 'Kirim email kuesioner Pradita Value secara asynchronous.';
    protected $usage       = 'mail:pv <subId>';
    protected $arguments   = [
        'subId' => 'ID Submission mahasiswa',
    ];

    public function run(array $params)
    {
        $subId = (int) ($params[0] ?? 0);
        if ($subId <= 0) {
            log_message('error', '[SendPvMail] subId tidak valid');
            return;
        }

        $db = \Config\Database::connect();
        $responses = $db->table('pv_responses')->where('sub_id', $subId)->get()->getResultArray();
        $submission = (new SubmissionModel())->find($subId);
        $student = (new UserModel())->find($submission['user_id'] ?? 0);
        $mailer = new PvMailer();

        $sent = 0;
        foreach ($responses as $resp) {
            if ($resp['status'] === 'pending') {
                $ok = $mailer->sendEvaluatorLink(
                    $resp['reviewer'],
                    $resp['role'],
                    $student['name'] ?? 'Mahasiswa',
                    $resp['token']
                );
                if ($ok) {
                    $sent++;
                    log_message('info', "[SendPvMail] Terkirim ke {$resp['reviewer']}");
                } else {
                    log_message('error', "[SendPvMail] Gagal kirim ke {$resp['reviewer']}");
                }
            }
        }
    }
}
