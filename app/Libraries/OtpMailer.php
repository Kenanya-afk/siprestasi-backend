<?php

namespace App\Libraries;

/**
 * Pengirim email untuk OTP dan notifikasi akun. Memakai konfigurasi SMTP email.* di .env
 * (sama dengan PvMailer). File ini MENGGANTIKAN OtpMailer.php yang lama: sendRegistrationOtp()
 * tetap sama, ditambah sendPasswordResetOtp(), sendPasswordChangedNotice(),
 * sendStage1ApprovedNotice(), dan sendStage1PassedTop3Notice().
 */
class OtpMailer
{
    public function sendRegistrationOtp(string $to, string $otp, int $ttlMinutes): bool
    {
        return $this->sendCode(
            $to,
            'Kode verifikasi pendaftaran SIPRESTASI',
            'Verifikasi Email SIPRESTASI',
            'Gunakan kode berikut untuk melanjutkan pendaftaran akun Anda:',
            $otp,
            $ttlMinutes,
            'Jika Anda tidak merasa mendaftar, abaikan email ini.'
        );
    }

    public function sendPasswordResetOtp(string $to, string $otp, int $ttlMinutes): bool
    {
        return $this->sendCode(
            $to,
            'Kode reset password SIPRESTASI',
            'Reset Password SIPRESTASI',
            'Kami menerima permintaan untuk mengatur ulang password akun Anda. Gunakan kode berikut:',
            $otp,
            $ttlMinutes,
            'Jika Anda tidak meminta reset password, abaikan email ini. Password Anda tidak akan berubah.'
        );
    }

    /** Pemberitahuan setelah password berhasil diganti lewat reset. Kegagalan kirim tidak menggagalkan reset. */
    public function sendPasswordChangedNotice(string $to): bool
    {
        $waktu = date('d-m-Y H:i');
        $html  = <<<HTML
        <div style="font-family: Arial, sans-serif; line-height: 1.6; color: #222; max-width: 560px;">
            <h2 style="margin-bottom: 8px;">Password SIPRESTASI Diubah</h2>
            <p>Password akun Anda baru saja diubah melalui fitur lupa password pada {$waktu}.</p>
            <p style="font-size: 13px; color: #555;">
                Jika ini bukan Anda, segera hubungi admin SIPRESTASI.
            </p>
        </div>
        HTML;

        return $this->send(
            $to,
            'Password akun SIPRESTASI Anda telah diubah',
            $html,
            "Password akun SIPRESTASI Anda baru saja diubah pada {$waktu}. Jika ini bukan Anda, segera hubungi admin SIPRESTASI."
        );
    }

    /**
     * Notifikasi email saat berkas pendaftaran Tahap 1 mahasiswa diminta revisi oleh Admin.
     */
    public function sendStage1RevisionNotice(string $to, string $studentName, string $notes, array $categories = []): bool
    {
        if ($to === '') {
            return false;
        }

        $nama        = esc($studentName);
        $catatanSafe = nl2br(esc($notes));
        $catatanText = strip_tags($notes);
        $catStr      = count($categories) > 0 ? implode(', ', $categories) : 'Seluruh Dokumen Pengajuan';
        $catStrEsc   = esc($catStr);
        $baseUrl     = rtrim((string) env('app.frontendUrl', 'https://siprestasi.ispradita.id'), '/');
        $portalUrl   = esc($baseUrl . '/login', 'attr');

        $html = <<<HTML
        <div style="font-family: Arial, sans-serif; line-height: 1.6; color: #222; max-width: 580px; border: 1px solid #eadce3; border-radius: 12px; overflow: hidden;">
            <div style="background: linear-gradient(135deg, #5a0a31 0%, #7C0E44 100%); color: #ffffff; padding: 20px 24px;">
                <div style="font-size: 11px; letter-spacing: 1.5px; text-transform: uppercase; opacity: 0.85; font-weight: bold;">SIPRESTASI • PRADITA UNIVERSITY</div>
                <h2 style="margin: 6px 0 0; font-size: 20px; color: #ffffff;">Permintaan Revisi Berkas Tahap 1</h2>
            </div>
            <div style="padding: 24px; background: #ffffff;">
                <p style="margin-top: 0;">Halo <strong>{$nama}</strong>,</p>
                <p>
                    Berkas pendaftaran <strong>Seleksi Mahasiswa Berprestasi Tahap 1</strong> Anda telah diperiksa oleh Admin / Reviewer Program Studi Sistem Informasi.
                </p>
                <div style="background: #fdf2f4; border: 1px solid #fecdd3; border-radius: 8px; padding: 12px 16px; margin: 16px 0;">
                    <div style="font-size: 11px; color: #9f1239; font-weight: bold; text-transform: uppercase; letter-spacing: 0.5px;">Dokumen yang Perlu Diperbaiki:</div>
                    <div style="margin-top: 4px; font-size: 14px; font-weight: bold; color: #7C0E44;">
                        {$catStrEsc}
                    </div>
                </div>
                <div style="background: #fff8f8; border: 1px solid #fecdd3; border-left: 4px solid #be123c; border-radius: 8px; padding: 14px 18px; margin: 16px 0;">
                    <div style="font-size: 11px; color: #9f1239; font-weight: bold; text-transform: uppercase; letter-spacing: 0.5px;">Catatan Revisi dari Admin:</div>
                    <div style="margin-top: 8px; font-size: 14px; color: #1f2937; line-height: 1.6;">
                        {$catatanSafe}
                    </div>
                </div>
                <p style="font-size: 14px; color: #374151;">
                    Mohon segera masuk ke portal SIPRESTASI, periksa bagian dokumen tersebut, dan unggah kembali berkas perbaikan Anda sebelum periode pendaftaran berakhir.
                </p>
                <p style="margin: 22px 0;">
                    <a href="{$portalUrl}"
                       style="display: inline-block; padding: 11px 20px; background: #7C0E44; color: #ffffff; text-decoration: none; border-radius: 8px; font-weight: bold; font-size: 14px;">
                        Masuk &amp; Perbaiki Berkas Pengajuan
                    </a>
                </p>
                <p style="font-size: 12px; color: #6b7280; margin-bottom: 0;">
                    Email ini dikirim otomatis oleh sistem SIPRESTASI Universitas Pradita. Jika membutuhkan bantuan, silakan hubungi tim prodi.
                </p>
            </div>
        </div>
        HTML;

        $alt = "Halo {$studentName}, Berkas Seleksi Tahap 1 SIPRESTASI Anda memerlukan revisi pada bagian: {$catStr}. Catatan dari Admin: {$catatanText}. Silakan perbaiki dokumen Anda melalui portal di {$baseUrl}/login sebelum batas waktu seleksi berakhir.";

        return $this->send(
            $to,
            'Perhatian: Permintaan Revisi Berkas Seleksi Tahap 1 - SIPRESTASI',
            $html,
            $alt
        );
    }

    /**
     * Notifikasi email saat berkas pendaftaran Tahap 1 mahasiswa disetujui (diverifikasi) oleh Admin.
     */
    public function sendStage1ApprovedNotice(string $to, string $studentName, float $totalScore): bool
    {
        if ($to === '') {
            return false;
        }

        $nama      = esc($studentName);
        $skor      = number_format($totalScore, 2);
        $baseUrl   = rtrim((string) env('app.frontendUrl', 'https://siprestasi.ispradita.id'), '/');
        $portalUrl = esc($baseUrl . '/login', 'attr');

        $html = <<<HTML
        <div style="font-family: Arial, sans-serif; line-height: 1.6; color: #222; max-width: 580px; border: 1px solid #eadce3; border-radius: 12px; overflow: hidden;">
            <div style="background: linear-gradient(135deg, #5a0a31 0%, #7C0E44 100%); color: #ffffff; padding: 20px 24px;">
                <div style="font-size: 11px; letter-spacing: 1.5px; text-transform: uppercase; opacity: 0.85; font-weight: bold;">SIPRESTASI • PRADITA UNIVERSITY</div>
                <h2 style="margin: 6px 0 0; font-size: 20px; color: #ffffff;">Berkas Seleksi Tahap 1 Disetujui</h2>
            </div>
            <div style="padding: 24px; background: #ffffff;">
                <p style="margin-top: 0;">Halo <strong>{$nama}</strong>,</p>
                <p>
                    Selamat! Berkas pendaftaran <strong>Seleksi Mahasiswa Berprestasi Tahap 1</strong> Anda telah diperiksa dan <strong>Disetujui (Terverifikasi)</strong> oleh Admin Program Studi Sistem Informasi.
                </p>
                <div style="background: #fdf6f9; border: 1px solid #f2d5e3; border-radius: 10px; padding: 14px 18px; margin: 18px 0;">
                    <div style="font-size: 12px; color: #7C0E44; font-weight: bold; text-transform: uppercase;">Ringkasan Verifikasi Tahap 1</div>
                    <div style="margin-top: 6px; font-size: 14px; color: #1f2937;">
                        Status Berkas: <strong style="color: #15803d;">Terverifikasi (Disetujui)</strong><br>
                        Skor Sementara Tahap 1: <strong>{$skor} Poin</strong>
                    </div>
                </div>
                <p style="font-size: 14px; color: #374151;">
                    Saat ini Anda berada dalam daftar pemeringkatan Tahap 1. Tahap selanjutnya (<strong>Tahap 2: Pradita Value</strong>) akan dibuka secara otomatis bagi <strong>Top 3 Mahasiswa per Angkatan</strong> setelah periode seleksi Tahap 1 resmi ditutup oleh Admin.
                </p>
                <p style="margin: 22px 0;">
                    <a href="{$portalUrl}"
                       style="display: inline-block; padding: 11px 20px; background: #7C0E44; color: #ffffff; text-decoration: none; border-radius: 8px; font-weight: bold; font-size: 14px;">
                        Pantau Status di Portal SIPRESTASI
                    </a>
                </p>
                <p style="font-size: 12px; color: #6b7280; margin-bottom: 0;">
                    Email ini dikirim otomatis oleh sistem SIPRESTASI Universitas Pradita.
                </p>
            </div>
        </div>
        HTML;

        $alt = "Halo {$studentName}, Berkas Seleksi Tahap 1 SIPRESTASI Anda telah diverifikasi dan disetujui (Skor Tahap 1: {$skor}). Tahap 2 (Pradita Value) akan dibuka bagi Top 3 per angkatan setelah periode Tahap 1 ditutup. Login di {$baseUrl}/login";

        return $this->send(
            $to,
            'Berkas Seleksi Tahap 1 Anda Telah Disetujui - SIPRESTASI',
            $html,
            $alt
        );
    }

    /**
     * Notifikasi email saat periode Tahap 1 ditutup dan mahasiswa resmi lolos sebagai Finalis Top 3 (lanjut ke Pradita Value).
     */
    public function sendStage1PassedTop3Notice(string $to, string $studentName, int $rank, string $year, float $totalScore): bool
    {
        if ($to === '') {
            return false;
        }

        $nama      = esc($studentName);
        $angkatan  = esc($year);
        $skor      = number_format($totalScore, 2);
        $baseUrl   = rtrim((string) env('app.frontendUrl', 'https://siprestasi.ispradita.id'), '/');
        $portalUrl = esc($baseUrl . '/login', 'attr');

        $html = <<<HTML
        <div style="font-family: Arial, sans-serif; line-height: 1.6; color: #222; max-width: 580px; border: 1px solid #eadce3; border-radius: 12px; overflow: hidden;">
            <div style="background: linear-gradient(135deg, #5a0a31 0%, #7C0E44 100%); color: #ffffff; padding: 20px 24px;">
                <div style="font-size: 11px; letter-spacing: 1.5px; text-transform: uppercase; opacity: 0.85; font-weight: bold;">PENGUMUMAN HASIL TAHAP 1 • SIPRESTASI</div>
                <h2 style="margin: 6px 0 0; font-size: 20px; color: #ffffff;">Selamat! Anda Lolos Seleksi Tahap 1</h2>
            </div>
            <div style="padding: 24px; background: #ffffff;">
                <p style="margin-top: 0;">Halo <strong>{$nama}</strong>,</p>
                <p>
                    Selamat! Berdasarkan hasil verifikasi dan pemeringkatan akhir <strong>Seleksi Mahasiswa Berprestasi Tahap 1</strong>, Anda dinyatakan <strong>LOLOS TAHAP 1</strong> sebagai <strong>Finalis Top 3 Angkatan {$angkatan}</strong> dan berhak melanjutkan ke <strong>Tahap 2: Pradita Value</strong>.
                </p>
                <div style="background: #fdf6f9; border: 1px solid #f2d5e3; border-radius: 10px; padding: 14px 18px; margin: 18px 0;">
                    <div style="font-size: 12px; color: #7C0E44; font-weight: bold; text-transform: uppercase;">Hasil Seleksi Tahap 1</div>
                    <div style="margin-top: 6px; font-size: 14px; color: #1f2937;">
                        Status: <strong style="color: #15803d;">Lolos Tahap 1 (Finalis Top 3)</strong><br>
                        Peringkat Angkatan {$angkatan}: <strong>Peringkat #{$rank}</strong><br>
                        Total Skor Tahap 1: <strong>{$skor} Poin</strong>
                    </div>
                </div>
                <p style="font-size: 14px; color: #374151;">
                    <strong>Langkah Selanjutnya (Tahap 2 - Pradita Value):</strong><br>
                    Silakan masuk ke akun SIPRESTASI Anda dan buka menu <strong>Pradita Value</strong> untuk mengisi <strong>3 alamat email Rekan Sejawat (Peer Reviewers)</strong> yang akan memberikan penilaian karakter Pradita Value.
                </p>
                <p style="margin: 22px 0;">
                    <a href="{$portalUrl}"
                       style="display: inline-block; padding: 11px 20px; background: #7C0E44; color: #ffffff; text-decoration: none; border-radius: 8px; font-weight: bold; font-size: 14px;">
                        Masuk &amp; Isi Rekan Sejawat (Pradita Value)
                    </a>
                </p>
                <p style="font-size: 12px; color: #6b7280; margin-bottom: 0;">
                    Email ini dikirim otomatis oleh sistem SIPRESTASI Universitas Pradita.
                </p>
            </div>
        </div>
        HTML;

        $alt = "Selamat {$studentName}! Anda dinyatakan LOLOS Seleksi Tahap 1 SIPRESTASI sebagai Finalis Top 3 Angkatan {$year} (Peringkat #{$rank}, Skor: {$skor}). Silakan login di {$baseUrl}/login dan buka menu Pradita Value untuk mengisi 3 email Rekan Sejawat.";

        return $this->send(
            $to,
            'Selamat! Anda Lolos Seleksi Tahap 1 SIPRESTASI (Finalis Top 3)',
            $html,
            $alt
        );
    }

    private function sendCode(string $to, string $subject, string $title, string $intro, string $otp, int $ttlMinutes, string $footer): bool
    {
        $kode = esc($otp);
        $html = <<<HTML
        <div style="font-family: Arial, sans-serif; line-height: 1.6; color: #222; max-width: 560px;">
            <h2 style="margin-bottom: 8px;">{$title}</h2>
            <p>{$intro}</p>
            <p style="font-size: 32px; font-weight: bold; letter-spacing: 8px; margin: 16px 0;">{$kode}</p>
            <p>Kode berlaku selama <strong>{$ttlMinutes} menit</strong> dan hanya dapat digunakan satu kali.</p>
            <p style="font-size: 13px; color: #555;">
                Jangan bagikan kode ini kepada siapa pun, termasuk pihak yang mengaku dari SIPRESTASI.
                {$footer}
            </p>
        </div>
        HTML;

        // Versi teks biasa membantu mengurangi skor spam.
        $alt = "{$intro} {$otp}. Berlaku {$ttlMinutes} menit dan hanya bisa dipakai satu kali. "
            . 'Jangan bagikan kode ini kepada siapa pun. ' . $footer;

        return $this->send($to, $subject, $html, $alt);
    }

    private function send(string $to, string $subject, string $html, string $alt): bool
    {
        $email = \Config\Services::email();
        $email->setFrom((string) env('email.fromEmail'), (string) env('email.fromName', 'SIPRESTASI'));
        $email->setTo($to);
        $email->setSubject($subject);
        $email->setMailType('html');
        $email->setMessage($html);
        $email->setAltMessage($alt);

        if (! $email->send()) {
            // Jangan pernah mencatat isi email/OTP ke log; cukup tujuan dan header debug.
            log_message('error', "Gagal kirim email ke {$to}: " . $email->printDebugger(['headers']));

            return false;
        }

        return true;
    }
}
