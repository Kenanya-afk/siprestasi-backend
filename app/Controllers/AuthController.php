<?php

namespace App\Controllers;

use App\Models\UserModel;
use App\Libraries\OtpService;

class AuthController extends BaseController
{
    protected $userModel;

    public function __construct()
    {
        $this->userModel = new UserModel();
    }

    /**
     * Verifikasi dokumen KRS menggunakan Google Gemini REST API langsung dari backend PHP.
     * Tidak membutuhkan Python, Uvicorn, Render, atau Railway.
     * Mengembalikan array hasil evaluasi atau null jika offline / API key belum dikonfigurasi.
     */
    private function verifyKrsWithGemini(string $filePath, string $nama, string $nim): ?array
    {
        $apiKey = env('gemini.apiKey') ?: env('GEMINI_API_KEY');
        if (empty($apiKey)) {
            $apiKey = env('aiService.geminiKey');
        }

        if (empty($apiKey)) {
            log_message('notice', 'Gemini API Key belum diset di .env backend.');
            return null;
        }

        if (! file_exists($filePath)) {
            return null;
        }

        $mimeType = mime_content_type($filePath);
        $fileBytes = file_get_contents($filePath);
        if ($fileBytes === false) {
            return null;
        }

        $base64Data = base64_encode($fileBytes);
        $model = env('gemini.model') ?: 'gemini-1.5-flash';
        $url = "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent?key=" . urlencode($apiKey);

        $prompt = <<<EOT
Kamu adalah sistem validator KRS (Kartu Rencana Studi) Program Studi Sistem Informasi di Universitas Pradita.
Nama Mahasiswa pendaftar: "{$nama}"
NIM Mahasiswa pendaftar: "{$nim}"

Tugasmu: Periksa dokumen/gambar KRS yang dilampirkan, lalu berikan hasil validasi dalam format JSON murni.
Kriteria valid:
1. Dokumen merupakan Kartu Rencana Studi (KRS).
2. Program Studi tertulis Sistem Informasi (atau variasi prodi yang relevan).
3. Nama mahasiswa pada KRS sesuai/cocok dengan nama pendaftar (toleransi singkatan/gelar/variasi huruf).
4. NIM pada KRS cocok dengan NIM pendaftar.
5. Ekstrak angkatan (tahun masuk), semester (Ganjil/Genap), dan periode akademik (misal: "Ganjil 2024/2025").

Kembalikan HANYA JSON valid tanpa teks atau markdown backtick di luar JSON:
{
  "is_valid": true,
  "terdeteksi_sebagai_krs": true,
  "terdeteksi_prodi_si": true,
  "nama_cocok": true,
  "nim_cocok": true,
  "krs_data": {
    "angkatan": "2024",
    "semester": "Ganjil",
    "periode_akademik": "Ganjil 2024/2025"
  },
  "alasan": "KRS sah atas nama mahasiswa yang bersangkutan."
}

Jika dokumen BUKAN KRS, BUKAN prodi Sistem Informasi, atau Nama/NIM jelas berbeda dari pendaftar, set "is_valid": false dan tuliskan alasan singkatnya.
EOT;

        $payload = [
            'contents' => [
                [
                    'parts' => [
                        ['text' => $prompt],
                        [
                            'inlineData' => [
                                'mimeType' => $mimeType,
                                'data'     => $base64Data,
                            ],
                        ],
                    ],
                ],
            ],
            'generationConfig' => [
                'responseMimeType' => 'application/json',
                'temperature'      => 0.1,
            ],
        ];

        try {
            $client = \Config\Services::curlrequest();
            $response = $client->post($url, [
                'headers' => [
                    'Content-Type' => 'application/json',
                ],
                'body'    => json_encode($payload),
                'timeout' => 20,
            ]);

            if ($response->getStatusCode() !== 200) {
                log_message('error', 'Gemini API returned HTTP ' . $response->getStatusCode() . ': ' . $response->getBody());
                return null;
            }

            $resJson = json_decode((string) $response->getBody(), true);
            $rawText = $resJson['candidates'][0]['content']['parts'][0]['text'] ?? null;
            if (! $rawText) {
                return null;
            }

            $cleanJson = trim($rawText);
            $cleanJson = preg_replace('/^```(?:json)?\s*/i', '', $cleanJson);
            $cleanJson = preg_replace('/\s*```$/', '', $cleanJson);
            $result = json_decode($cleanJson, true);

            if (is_array($result) && isset($result['is_valid'])) {
                return $result;
            }

            return null;
        } catch (\Exception $e) {
            log_message('error', 'Panggilan Gemini API gagal: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * POST /auth/register
     * Body: nama, email, password, confirm_password, nim, no_telp, krs (file)
     */
    public function register()
    {
        $rules = [
            'registration_token' => 'required',
            'email' => [
                'rules'  => 'required|valid_email|is_unique[users.email]|regex_match[/@student\./]',
                'errors' => [
                    'regex_match' => 'Email harus menggunakan domain student.',
                ],
            ],
            'nama' => [
                'rules'  => 'required|min_length[3]|max_length[150]|regex_match[/^[A-Za-z\s]+$/]',
                'errors' => [
                    'regex_match' => 'Nama hanya boleh berisi huruf dan spasi.',
                ],
            ],
            'nim' => [
                'rules'  => 'required|min_length[10]|is_unique[users.induk]|regex_match[/^[0-9]+$/]',
                'errors' => [
                    'regex_match' => 'NIM hanya boleh berisi angka.',
                ],
            ],
            'no_telp' => [
                'rules'  => 'required|min_length[9]|max_length[15]|regex_match[/^[0-9]+$/]',
                'errors' => [
                    'regex_match' => 'Nomor telepon hanya boleh berisi angka.',
                ],
            ],
            'password' => [
                'rules'  => 'required|min_length[8]|regex_match[/^(?=.*[a-z])(?=.*[A-Z])(?=.*\d)(?=.*[\W_]).+$/]',
                'errors' => [
                    'regex_match' => 'Password harus mengandung huruf besar, huruf kecil, angka, dan karakter spesial.',
                ],
            ],
            'confirm_password' => 'required|matches[password]',
            'krs' => 'uploaded[krs]|max_size[krs,2048]|mime_in[krs,image/jpeg,image/png]',
        ];

        if (! $this->validate($rules)) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'errors'  => $this->validator->getErrors(),
            ]);
        }

        $otp   = new OtpService();
        $email = OtpService::normalizeEmail((string) $this->request->getPost('email'));

        if (! $otp->validateToken($email, (string) $this->request->getPost('registration_token'))) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'Verifikasi email diperlukan atau sudah kedaluwarsa. Silakan verifikasi email lagi.',
            ]);
        }

        // Ambil file KRS yang di-upload
        $fileKrs = $this->request->getFile('krs');
        $namaFileBaru = $fileKrs->getRandomName();
        $fileKrs->move(WRITEPATH . 'uploads/krs', $namaFileBaru);
        $pathFileKrs = WRITEPATH . 'uploads/krs/' . $namaFileBaru;

        $namaMahasiswa = (string) $this->request->getPost('nama');
        $nimMahasiswa  = (string) $this->request->getPost('nim');

        $statusVerifikasi = 'pending';
        $hasilAi = null;

        // 1. Verifikasi langsung dengan Gemini Vision API dari backend PHP
        $hasilAi = $this->verifyKrsWithGemini($pathFileKrs, $namaMahasiswa, $nimMahasiswa);

        // 2. Jika Gemini API belum diset atau offline, coba cek aiService lokal/legacy jika tersedia
        if ($hasilAi === null) {
            $aiBaseUrl = env('aiService.baseUrl');
            if (!empty($aiBaseUrl)) {
                try {
                    $client = \Config\Services::curlrequest();
                    $response = $client->post($aiBaseUrl . '/verify-krs', [
                        'headers' => [
                            'x-internal-key' => env('aiService.internalKey'),
                        ],
                        'multipart' => [
                            'file' => new \CURLFile(
                                $pathFileKrs,
                                mime_content_type($pathFileKrs),
                                $namaFileBaru
                            ),
                            'nama' => $namaMahasiswa,
                            'nim'  => $nimMahasiswa,
                        ],
                        'timeout' => 5,
                    ]);

                    $respBody = json_decode((string) $response->getBody(), true);
                    if (is_array($respBody) && isset($respBody['is_valid'])) {
                        $hasilAi = $respBody;
                    }
                } catch (\Exception $e) {
                    log_message('notice', 'aiService legacy offline: ' . $e->getMessage());
                }
            }
        }

        // 3. Evaluasi hasil AI
        if ($hasilAi !== null) {
            if ($hasilAi['is_valid'] === true) {
                // AI Berhasil & KRS VALID -> Status terverifikasi
                $statusVerifikasi = 'terverifikasi';
            } else {
                // AI Menyatakan KRS TIDAK VALID -> Tolak registrasi & hapus file
                if (file_exists($pathFileKrs)) {
                    unlink($pathFileKrs);
                }

                $pesanTolak = !empty($hasilAi['alasan']) 
                    ? 'Registrasi ditolak. KRS tidak valid: ' . $hasilAi['alasan']
                    : 'Registrasi ditolak. KRS tidak sesuai dengan ketentuan Program Studi Sistem Informasi.';

                return $this->response->setStatusCode(422)->setJSON([
                    'success' => false,
                    'message' => $pesanTolak,
                    'detail'  => $hasilAi['detail_pengecekan'] ?? null,
                ]);
            }
        } else {
            // AI gagal atau offline: Simpan dengan status 'pending', file tetap disimpan untuk ditinjau admin
            $statusVerifikasi = 'pending';
            log_message('notice', 'Verifikasi otomatis AI tidak tersedia, akun disimpan sebagai status pending.');
        }

        // Ambil 2 digit pertama NIM sebagai angkatan
        $angkatan = '20' . substr($nimMahasiswa, 0, 2);

        $data = [
            'name'              => $namaMahasiswa,
            'email'             => $email,
            'password'          => password_hash((string) $this->request->getPost('password'), PASSWORD_BCRYPT),
            'induk'             => $nimMahasiswa,
            'contact'           => (string) $this->request->getPost('no_telp'),
            'krs_path'          => $namaFileBaru,
            'status_verifikasi' => $statusVerifikasi,
            'role'              => 'mahasiswa',
            'year'              => $angkatan,
        ];

        if (! $this->userModel->insert($data)) {
            if (file_exists($pathFileKrs)) {
                unlink($pathFileKrs);
            }

            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'errors'  => $this->userModel->errors(),
            ]);
        }

        $newUserId = $this->userModel->getInsertID();
        $otp->consume($email); // token registrasi sekali pakai

        if ($statusVerifikasi === 'terverifikasi') {
            // Berhasil diverifikasi AI -> login session otomatis
            session()->regenerate(true);
            session()->set([
                'user_id'    => $newUserId,
                'nama'       => $data['name'],
                'email'      => $email,
                'role'       => $data['role'],
                'isLoggedIn' => true,
            ]);

            return $this->response->setStatusCode(201)->setJSON([
                'success'           => true,
                'status_verifikasi' => 'terverifikasi',
                'message'           => 'Registrasi berhasil dan KRS terverifikasi otomatis. Selamat datang di SIPRESTASI.',
                'data'              => [
                    'status_verifikasi' => 'terverifikasi',
                    'krs' => $hasilAi['krs_data'] ?? [
                        'angkatan'         => $angkatan,
                        'semester'         => '-',
                        'periode_akademik' => '-',
                    ],
                ],
            ]);
        } else {
            // Status PENDING -> TIDAK ADA LOGIN SESSION!
            return $this->response->setStatusCode(201)->setJSON([
                'success'           => true,
                'status_verifikasi' => 'pending',
                'message'           => 'Registrasi berhasil disimpan. Karena layanan verifikasi otomatis sedang antre atau offline, akun Anda akan ditinjau secara manual oleh Admin sebelum dapat login.',
                'data'              => [
                    'status_verifikasi' => 'pending',
                    'krs' => [
                        'angkatan'         => $angkatan,
                        'semester'         => '-',
                        'periode_akademik' => '-',
                    ],
                ],
            ]);
        }
    }

    /**
     * GET /auth/captcha
     * Menghasilkan gambar SVG CAPTCHA acak dan menyimpan kode di session (berlaku 5 menit).
     */
    public function captcha()
    {
        $chars = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $code  = '';
        for ($i = 0; $i < 5; $i++) {
            $code .= $chars[random_int(0, strlen($chars) - 1)];
        }

        session()->set('login_captcha', [
            'code'       => $code,
            'expires_at' => time() + 300,
        ]);

        $lines = '';
        $lineColors = ['#D6B4C4', '#CBD5E1', '#E2C5D3', '#94A3B8'];
        for ($i = 0; $i < 5; $i++) {
            $x1 = random_int(0, 40);
            $y1 = random_int(4, 44);
            $x2 = random_int(130, 170);
            $y2 = random_int(4, 44);
            $c  = $lineColors[array_rand($lineColors)];
            $lines .= "<line x1=\"{$x1}\" y1=\"{$y1}\" x2=\"{$x2}\" y2=\"{$y2}\" stroke=\"{$c}\" stroke-width=\"1.4\" />";
        }

        $letters = '';
        $textColors = ['#7C0E44', '#5A0A31', '#1F2937', '#881337'];
        for ($i = 0; $i < strlen($code); $i++) {
            $x     = 20 + ($i * 28) + random_int(-2, 2);
            $y     = 31 + random_int(-4, 4);
            $angle = random_int(-14, 14);
            $color = $textColors[array_rand($textColors)];
            $ch    = htmlspecialchars($code[$i], ENT_QUOTES, 'UTF-8');
            $letters .= "<text x=\"{$x}\" y=\"{$y}\" font-family=\"monospace, sans-serif\" font-size=\"23\" font-weight=\"700\" fill=\"{$color}\" transform=\"rotate({$angle} {$x} {$y})\">{$ch}</text>";
        }

        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="170" height="48" viewBox="0 0 170 48">'
             . '<rect width="170" height="48" rx="8" fill="#F9F5F7" stroke="#E5D5DD" stroke-width="1"/>'
             . $lines
             . $letters
             . '</svg>';

        return $this->response->setJSON([
            'success' => true,
            'data'    => [
                'svg' => 'data:image/svg+xml;base64,' . base64_encode($svg),
            ],
        ]);
    }

    /**
     * POST /auth/login
     * Body: email, password, captcha
     */
    public function login()
    {
        $rules = [
            'email'    => 'required|valid_email',
            'password' => 'required',
            'captcha'  => 'required',
        ];

        if (! $this->validate($rules)) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'Mohon lengkapi email, password, dan kode CAPTCHA.',
                'errors'  => $this->validator->getErrors(),
            ]);
        }

        $captchaInput   = strtoupper(trim((string) $this->request->getPost('captcha')));
        $captchaSession = session()->get('login_captcha');
        session()->remove('login_captcha');

        if (
            ! is_array($captchaSession)
            || empty($captchaSession['code'])
            || (int) ($captchaSession['expires_at'] ?? 0) < time()
            || ! hash_equals((string) $captchaSession['code'], $captchaInput)
        ) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'Kode CAPTCHA salah atau sudah kedaluwarsa. Silakan masukkan kode baru.',
            ]);
        }

        $email    = (string) $this->request->getPost('email');
        $password = (string) $this->request->getPost('password');

        $normalizedEmail = strtolower(trim($email));
        $cache           = cache();
        $lockKey         = 'login_lock_' . md5($normalizedEmail);
        $failKey         = 'login_fail_' . md5($normalizedEmail);
        $maxAttempts     = 5;
        $lockSeconds     = 3600; // 1 jam

        $lockedUntil = $cache->get($lockKey);
        if ($lockedUntil && (int) $lockedUntil > time()) {
            $remainingMinutes = (int) ceil(((int) $lockedUntil - time()) / 60);
            return $this->response->setStatusCode(429)->setJSON([
                'success' => false,
                'message' => "Terlalu banyak percobaan salah password (5 kali). Akun diblokir sementara selama 1 jam. Silakan coba lagi dalam {$remainingMinutes} menit atau hubungi Admin Prodi.",
            ]);
        }

        $user = $this->userModel->findByEmail($normalizedEmail);

        if (! $user || ! password_verify($password, $user['password'])) {
            $fails = ((int) $cache->get($failKey)) + 1;
            if ($fails >= $maxAttempts) {
                $cache->save($lockKey, time() + $lockSeconds, $lockSeconds);
                $cache->delete($failKey);

                return $this->response->setStatusCode(429)->setJSON([
                    'success' => false,
                    'message' => 'Terlalu banyak percobaan salah password (5 kali). Login diblokir sementara selama 1 jam. Silakan coba lagi nanti atau hubungi Admin Prodi.',
                ]);
            }

            $cache->save($failKey, $fails, $lockSeconds);
            $remaining = $maxAttempts - $fails;

            return $this->response->setStatusCode(401)->setJSON([
                'success' => false,
                'message' => "Email atau password salah. Sisa percobaan: {$remaining} dari {$maxAttempts} kali.",
            ]);
        }

        $cache->delete($failKey);
        $cache->delete($lockKey);

        if (! $user['is_active']) {
            return $this->response->setStatusCode(403)->setJSON([
                'success' => false,
                'message' => 'Akun tidak aktif, hubungi admin.',
            ]);
        }

        // Cek status verifikasi untuk mahasiswa: akun pending atau ditolak tidak boleh login
        if ($user['role'] === 'mahasiswa' && $user['status_verifikasi'] !== 'terverifikasi') {
            $pesan = match ($user['status_verifikasi']) {
                'pending' => 'Akun kamu masih menunggu verifikasi KRS oleh admin. Silakan coba lagi nanti.',
                'ditolak' => 'Verifikasi KRS ditolak. Pastikan KRS yang diupload sesuai dan hubungi admin.',
                default   => 'Akun belum terverifikasi.',
            };

            return $this->response->setStatusCode(403)->setJSON([
                'success' => false,
                'message' => $pesan,
            ]);
        }

        // Simpan session, jangan simpan password
        session()->regenerate(true);
        session()->set([
            'user_id'    => $user['user_id'],
            'nama'       => $user['name'],
            'email'      => $user['email'],
            'role'       => $user['role'],
            'isLoggedIn' => true,
        ]);

        return $this->response->setJSON([
            'success' => true,
            'message' => 'Login berhasil.',
            'data'    => [
                'nama' => $user['name'],
                'role' => $user['role'],
            ],
        ]);
    }

    /**
     * POST /auth/logout
     */
    public function logout()
    {
        session()->destroy();

        return $this->response->setJSON([
            'success' => true,
            'message' => 'Logout berhasil.',
        ]);
    }

    /**
     * GET /auth/me
     * Mengembalikan data user yang sedang login dari session.
     */
    public function me()
    {
        $userId = session()->get('user_id');

        if (! $userId) {
            return $this->response->setStatusCode(401)->setJSON([
                'success' => false,
                'message' => 'Belum login.',
            ]);
        }

        $user = $this->userModel->find($userId);

        if (! $user) {
            session()->destroy();
            return $this->response->setStatusCode(401)->setJSON([
                'success' => false,
                'message' => 'User tidak ditemukan.',
            ]);
        }

        unset($user['password']);

        return $this->response->setJSON([
            'success' => true,
            'data'    => $user,
        ]);
    }
}
