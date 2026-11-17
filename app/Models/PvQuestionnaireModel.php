<?php

namespace App\Models;

use CodeIgniter\Model;

class PvQuestionnaireModel extends Model
{
    protected $table            = 'pv_questionnaire';
    protected $primaryKey       = 'quiz_id';
    protected $allowedFields    = [
        'year',
        'head',
        'subhead',
        'is_active'
    ];

    public function getActive(): ?array
    {
        $active = $this->where('is_active', true)
            ->orderBy('quiz_id', 'DESC')
            ->first();

        if ($active) {
            return $active;
        }

        return $this->seedDefaultQuestionnaire();
    }

    /**
     * Otomatis membuat template kuesioner Pradita Value default jika belum ada di database.
     */
    public function seedDefaultQuestionnaire(): array
    {
        $year = date('Y') . '/' . (date('Y') + 1);

        $quizId = $this->insert([
            'year'      => $year,
            'head'      => 'Formulir Penilaian Sikap dan Karakter Pradita Value',
            'subhead'   => 'Penilaian penerapan nilai-nilai luhur Universitas Pradita (Tata Krama, Rasa Syukur, Saling Menghormati, Integritas, serta Kasih Sayang & Peduli Lingkungan).',
            'is_active' => true,
        ]);

        $questionModel = new PvQuestionModel();

        $defaultQuestions = [
            [
                'quiz_id'     => $quizId,
                'head'        => 'Tata Krama & Etika Berperilaku',
                'subhead'     => 'Mahasiswa senantiasa menunjukkan sikap sopan santun, tutur kata yang santun, serta etika yang baik dalam berinteraksi di lingkungan akademik maupun sosial.',
                'answer_type' => 'skala_1_5',
                'weight'      => 20,
            ],
            [
                'quiz_id'     => $quizId,
                'head'        => 'Rasa Syukur & Sikap Rendah Hati',
                'subhead'     => 'Mahasiswa menunjukkan sikap menghargai setiap kesempatan belajar, tidak sombong atas pencapaian, dan senantiasa berterima kasih atas dukungan orang lain.',
                'answer_type' => 'skala_1_5',
                'weight'      => 20,
            ],
            [
                'quiz_id'     => $quizId,
                'head'        => 'Saling Menghormati & Kolaboratif',
                'subhead'     => 'Mahasiswa mampu menghargai perbedaan latar belakang, terbuka terhadap pendapat orang lain, serta bekerja sama secara harmonis dalam tim.',
                'answer_type' => 'skala_1_5',
                'weight'      => 20,
            ],
            [
                'quiz_id'     => $quizId,
                'head'        => 'Integritas & Kejujuran Akademik',
                'subhead'     => 'Mahasiswa menjunjung tinggi kejujuran, komitmen pada kebenaran moral, dapat dipercaya dalam mengemban tugas, dan konsisten antara perkataan dan perbuatan.',
                'answer_type' => 'skala_1_5',
                'weight'      => 20,
            ],
            [
                'quiz_id'     => $quizId,
                'head'        => 'Kasih Sayang & Peduli Lingkungan',
                'subhead'     => 'Mahasiswa memiliki kepekaan sosial, empati tinggi terhadap sesama, serta kepedulian aktif terhadap kebersihan dan kelestarian lingkungan sekitar.',
                'answer_type' => 'skala_1_5',
                'weight'      => 20,
            ],
        ];

        foreach ($defaultQuestions as $q) {
            $questionModel->insert($q);
        }

        return $this->find($quizId);
    }
}
