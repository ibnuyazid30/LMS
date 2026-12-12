<?php
declare(strict_types=1);

namespace Tests\Integration\Grade;

final class FinalGradeHttpTest extends GradeTestCase
{
    private function saveSettings(array $form): \Psr\Http\Message\ResponseInterface
    {
        $this->actingAs($this->teacher);
        return $this->post("/kelas/{$this->course}/nilai/pengaturan", $form);
    }

    public function test_default_weights_average_normalized_scores(): void
    {
        $this->actingAs($this->teacher);
        $html = $this->body($this->get("/kelas/{$this->course}/nilai"));
        self::assertStringContainsString('Nilai akhir', $html);
        self::assertStringContainsString("/kelas/{$this->course}/nilai/pengaturan", $html);
        self::assertSame('71,50', $this->finalCell('Andi'));
        self::assertSame('Belum tuntas', $this->remarkCell('Andi'));
        self::assertSame('–', $this->finalCell('Budi'));
    }

    public function test_settings_save_weights_kkm_and_flags(): void
    {
        $r = $this->saveSettings(['weights' => ["quiz:{$this->q1}" => '3', "quiz:{$this->q2}" => '1'], 'kkm' => '70', 'empty_as_zero' => '1']);
        self::assertSame(302, $r->getStatusCode(), $this->body($r));
        self::assertSame('76,00', $this->finalCell('Andi'));
        self::assertSame('Tuntas', $this->remarkCell('Andi'));
        self::assertSame('0,00', $this->finalCell('Budi'));
        self::assertSame('Belum tuntas', $this->remarkCell('Budi'));
        $html = $this->body($this->get("/kelas/{$this->course}/nilai/pengaturan"));
        self::assertStringContainsString('75%', $html);
        self::assertStringContainsString('25%', $html);
        self::assertStringContainsString('value="70"', $html);
    }

    public function test_decimal_comma_weight_is_accepted(): void
    {
        $this->saveSettings(['weights' => ["quiz:{$this->q1}" => '1,5', "quiz:{$this->q2}" => '0,5'], 'kkm' => '75']);
        self::assertEquals(1.5, (float) $this->db->value("SELECT weight FROM grade_weights WHERE item_type = 'quiz' AND item_id = ?", [$this->q1]));
    }

    public function test_all_weights_zero_shows_dash(): void
    {
        $this->saveSettings(['weights' => ["quiz:{$this->q1}" => '0', "quiz:{$this->q2}" => '0'], 'kkm' => '75']);
        self::assertSame('–', $this->finalCell('Andi'));
        self::assertSame('', $this->remarkCell('Andi'));
    }

    public function test_settings_validation(): void
    {
        self::assertSame(422, $this->saveSettings(['weights' => [], 'kkm' => '101'])->getStatusCode());
        self::assertSame(422, $this->saveSettings(['weights' => ["quiz:{$this->q1}" => '-1'], 'kkm' => '75'])->getStatusCode());
        self::assertSame(422, $this->saveSettings(['weights' => ["quiz:{$this->q1}" => 'abc'], 'kkm' => '75'])->getStatusCode());
        self::assertSame(422, $this->saveSettings(['weights' => ["quiz:{$this->q1}" => '1001'], 'kkm' => '75'])->getStatusCode());
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM grade_weights'));
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM grade_settings'));
    }

    public function test_weight_for_foreign_quiz_is_ignored(): void
    {
        $other = $this->db->insert('courses', ['code' => 'LAIN', 'name' => 'Lain']);
        $this->saveSettings(['weights' => ["quiz:{$this->q1}" => '2', 'quiz:999999' => '5', "scorm:$other" => '5'], 'kkm' => '75']);
        self::assertSame(1, (int) $this->db->value('SELECT count(*) FROM grade_weights'));
    }

    public function test_export_has_final_and_remark_columns(): void
    {
        $lines = $this->csv();
        self::assertSame(['Nama', 'Username', 'Kuis Satu (maks 100)', 'Kuis Dua (maks 10)', 'Nilai akhir', 'Keterangan (KKM 75)'], $lines[0]);
        self::assertSame(['Andi', 'andi', '80.50', '6.25', '71.50', 'Belum tuntas'], $lines[1]);
        self::assertSame(['Budi', 'budi', '', '', '', ''], $lines[2]);
    }

    public function test_student_cannot_open_settings(): void
    {
        $this->actingAs($this->student);
        self::assertSame(403, $this->get("/kelas/{$this->course}/nilai/pengaturan")->getStatusCode());
        self::assertSame(403, $this->post("/kelas/{$this->course}/nilai/pengaturan", ['kkm' => '10'])->getStatusCode());
    }

    public function test_deleted_quiz_weight_is_ignored(): void
    {
        $this->saveSettings(['weights' => ["quiz:{$this->q1}" => '1', "quiz:{$this->q2}" => '5'], 'kkm' => '75']);
        $this->db->exec('DELETE FROM course_items WHERE quiz_id = ?', [$this->q2]);
        $this->db->exec('DELETE FROM quizzes WHERE id = ?', [$this->q2]);
        self::assertSame('80,50', $this->finalCell('Andi'));
    }
}
