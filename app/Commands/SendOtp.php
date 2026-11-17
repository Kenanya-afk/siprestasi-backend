<?php

namespace App\Commands;

use App\Libraries\OtpMailer;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

class SendOtp extends BaseCommand
{
    protected $group       = 'Email';
    protected $name        = 'mail:otp';
    protected $description = 'Kirim OTP ke email secara asynchronous.';
    protected $usage       = 'mail:otp <email> <otp> <ttl>';
    protected $arguments   = [
        'email' => 'Alamat email tujuan',
        'otp'   => 'Kode OTP 6 digit',
        'ttl'   => 'TTL dalam menit (default 5)',
    ];

    public function run(array $params)
    {
        $email = $params[0] ?? null;
        $otp   = $params[1] ?? null;
        $ttl   = (int) ($params[2] ?? 5);

        if (! $email || ! $otp) {
            log_message('error', '[SendOtp] Email atau OTP kosong');
            return;
        }

        try {
            $success = (new OtpMailer())->sendRegistrationOtp($email, $otp, $ttl);
            if ($success) {
                log_message('info', "[SendOtp] OTP {$otp} berhasil dikirim ke {$email}");
            } else {
                log_message('error', "[SendOtp] Gagal kirim OTP ke {$email}");
            }
        } catch (\Throwable $e) {
            log_message('error', "[SendOtp] Exception saat kirim OTP ke {$email}: " . $e->getMessage());
        }
    }
}
