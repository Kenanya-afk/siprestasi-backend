<?php

namespace App\Filters;

use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;

class AuthFilter implements FilterInterface
{
    /**
     * Cek apakah user sudah login.
     * Kalau butuh role tertentu, pass di route: 'auth:admin,prodi'
     */
    public function before(RequestInterface $request, $arguments = null)
    {
        $session = session();
        $userId  = (int) $session->get('user_id');

        if (! $session->get('isLoggedIn') || $userId <= 0) {
            return service('response')
                ->setStatusCode(401)
                ->setJSON([
                    'success' => false,
                    'message' => 'Silakan login terlebih dahulu.',
                ]);
        }

        $db   = \Config\Database::connect();
        $user = $db->table('users')
            ->select('user_id, role, is_active, status_verifikasi, deleted_at')
            ->where('user_id', $userId)
            ->get()
            ->getRowArray();

        $isActive = $user && in_array($user['is_active'], [true, 't', '1', 1], true);
        $notDeleted = $user && empty($user['deleted_at']);
        $verifiedMahasiswa = ! $user || $user['role'] !== 'mahasiswa' || $user['status_verifikasi'] === 'terverifikasi';

        if (! $user || ! $isActive || ! $notDeleted || ! $verifiedMahasiswa) {
            $session->destroy();
            return service('response')
                ->setStatusCode(401)
                ->setJSON([
                    'success' => false,
                    'message' => 'Sesi berakhir atau akun Anda dinonaktifkan. Silakan login kembali.',
                ]);
        }

        if ($user['role'] !== $session->get('role')) {
            $session->set('role', $user['role']);
        }

        if ($arguments) {
            $allowedRoles = $arguments; // contoh: ['admin', 'prodi']
            $userRole     = $user['role'];

            if (! in_array($userRole, $allowedRoles, true)) {
                return service('response')
                    ->setStatusCode(403)
                    ->setJSON([
                        'success' => false,
                        'message' => 'Anda tidak memiliki akses ke resource ini.',
                    ]);
            }
        }
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
        // Tidak dipakai
    }
}
