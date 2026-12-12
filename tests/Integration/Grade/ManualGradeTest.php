<?php
declare(strict_types=1);

namespace Tests\Integration\Grade;

final class ManualGradeTest extends GradeTestCase
{
    private function column(string $title = 'Praktik', string $max = '50'): int
    {
        $this->actingAs($this->teacher);
        $r = $this->post("/kelas/{$this->course}/nilai/kolom/baru", ['title' => $title, 'max_grade' => $max]);
        self::assertSame(302, $r->getStatusCode(), $this->body($r));
        $id = (int) $this->db->value('SELECT max(id) FROM manual_grade_items');
        self::assertSame("/kelas/{$this->course}/nilai/kolom/$id", $r->getHeaderLine('Location'));
        return $id;
    }

    private function fill(int $kid, array $grades): \Psr\Http\Message\ResponseInterface
    {
        $this->actingAs($this->teacher);
        return $this->post("/kelas/{$this->course}/nilai/kolom/$kid", ['grades' => $grades]);
    }

    private function grade(int $kid, array $user): ?float
    {
        $v = $this->db->value('SELECT grade FROM manual_grades WHERE item_id = ? AND user_id = ?', [$kid, $user['id']]);
        return $v === null || $v === false ? null : (float) $v;
    }

    public function test_create_column_fill_and_final_includes_it(): void
    {
        $kid = $this->column();
        $page = $this->body($this->get("/kelas/{$this->course}/nilai/kolom/$kid"));
        self::assertStringContainsString('Andi', $page);
        self::assertStringContainsString('Budi', $page);
        $r = $this->fill($kid, [$this->student['id'] => '40', $this->other['id'] => '']);
        self::assertSame(302, $r->getStatusCode(), $this->body($r));
        self::assertSame(40.0, $this->grade($kid, $this->student));
        self::assertNull($this->grade($kid, $this->other));
        $book = $this->body($this->get("/kelas/{$this->course}/nilai"));
        self::assertStringContainsString('Praktik', $book);
        self::assertStringContainsString('40,00', $book);
        self::assertStringContainsString("/kelas/{$this->course}/nilai/kolom/baru", $book);
        self::assertSame('74,33', $this->finalCell('Andi'));
    }

    public function test_empty_input_deletes_grade_and_out_of_range_rejected(): void
    {
        $kid = $this->column();
        $this->fill($kid, [$this->student['id'] => '40']);
        $this->fill($kid, [$this->student['id'] => '']);
        self::assertNull($this->grade($kid, $this->student));
        self::assertSame(422, $this->fill($kid, [$this->student['id'] => '51'])->getStatusCode());
        self::assertSame(422, $this->fill($kid, [$this->student['id'] => '-1'])->getStatusCode());
        self::assertSame(422, $this->fill($kid, [$this->student['id'] => 'abc', $this->other['id'] => '10'])->getStatusCode());
        self::assertNull($this->grade($kid, $this->other), 'semua atau tidak sama sekali');
        self::assertSame(302, $this->fill($kid, [$this->student['id'] => '45,5'])->getStatusCode());
        self::assertSame(45.5, $this->grade($kid, $this->student));
    }

    public function test_column_validation(): void
    {
        $this->actingAs($this->teacher);
        self::assertSame(422, $this->post("/kelas/{$this->course}/nilai/kolom/baru", ['title' => '', 'max_grade' => '100'])->getStatusCode());
        self::assertSame(422, $this->post("/kelas/{$this->course}/nilai/kolom/baru", ['title' => 'X', 'max_grade' => '0'])->getStatusCode());
        self::assertSame(422, $this->post("/kelas/{$this->course}/nilai/kolom/baru", ['title' => 'X', 'max_grade' => '1001'])->getStatusCode());
        self::assertSame(422, $this->post("/kelas/{$this->course}/nilai/kolom/baru", ['title' => str_repeat('a', 201), 'max_grade' => '100'])->getStatusCode());
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM manual_grade_items'));
        $r = $this->post("/kelas/{$this->course}/nilai/kolom/baru", ['title' => 'Tugas', 'max_grade' => '']);
        self::assertSame(302, $r->getStatusCode());
        self::assertEquals(100, $this->db->value('SELECT max_grade FROM manual_grade_items'));
    }

    public function test_lowering_max_below_existing_grade_is_rejected(): void
    {
        $kid = $this->column();
        $this->fill($kid, [$this->student['id'] => '40']);
        $r = $this->post("/kelas/{$this->course}/nilai/kolom/$kid/ubah", ['title' => 'Praktik', 'max_grade' => '30']);
        self::assertSame(422, $r->getStatusCode());
        self::assertStringContainsString('Andi', $this->body($r));
        self::assertEquals(50, $this->db->value('SELECT max_grade FROM manual_grade_items WHERE id = ?', [$kid]));
        $r = $this->post("/kelas/{$this->course}/nilai/kolom/$kid/ubah", ['title' => 'Praktik Lab', 'max_grade' => '40']);
        self::assertSame(302, $r->getStatusCode());
        self::assertSame('Praktik Lab', $this->db->value('SELECT title FROM manual_grade_items WHERE id = ?', [$kid]));
    }

    public function test_delete_column_removes_grades_and_weight(): void
    {
        $kid = $this->column();
        $this->fill($kid, [$this->student['id'] => '40']);
        $this->post("/kelas/{$this->course}/nilai/pengaturan", ['weights' => ["manual:$kid" => '2'], 'kkm' => '75']);
        self::assertSame(1, (int) $this->db->value("SELECT count(*) FROM grade_weights WHERE item_type = 'manual'"));
        $r = $this->post("/kelas/{$this->course}/nilai/kolom/$kid/hapus");
        self::assertSame(302, $r->getStatusCode());
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM manual_grades'));
        self::assertSame(0, (int) $this->db->value("SELECT count(*) FROM grade_weights WHERE item_type = 'manual'"));
        self::assertStringNotContainsString('Praktik', $this->body($this->get("/kelas/{$this->course}/nilai")));
        self::assertSame('71,50', $this->finalCell('Andi'));
    }

    public function test_grades_for_non_member_are_ignored_not_saved(): void
    {
        $kid = $this->column();
        $outsider = $this->createUser('student');
        $r = $this->fill($kid, [$outsider['id'] => '10', $this->teacher['id'] => '10', $this->student['id'] => '20']);
        self::assertSame(302, $r->getStatusCode());
        self::assertSame(1, (int) $this->db->value('SELECT count(*) FROM manual_grades'));
    }

    public function test_column_of_other_course_is_404(): void
    {
        $kid = $this->column();
        $this->setUpCourse('LAIN');
        $this->actingAs($this->teacher);
        self::assertSame(404, $this->get("/kelas/{$this->course}/nilai/kolom/$kid")->getStatusCode());
        self::assertSame(404, $this->post("/kelas/{$this->course}/nilai/kolom/$kid/hapus")->getStatusCode());
        self::assertSame(1, (int) $this->db->value('SELECT count(*) FROM manual_grade_items'));
    }

    public function test_export_has_manual_column(): void
    {
        $kid = $this->column();
        $this->fill($kid, [$this->student['id'] => '40']);
        $lines = $this->csv();
        self::assertSame(['Nama', 'Username', 'Kuis Satu (maks 100)', 'Kuis Dua (maks 10)', 'Praktik (maks 50)', 'Nilai akhir', 'Keterangan (KKM 75)'], $lines[0]);
        self::assertSame(['Andi', 'andi', '80.50', '6.25', '40.00', '74.33', 'Belum tuntas'], $lines[1]);
    }

    public function test_student_sees_manual_and_final_only_when_enabled(): void
    {
        $kid = $this->column();
        $this->fill($kid, [$this->student['id'] => '40']);
        $this->actingAs($this->student);
        $page = $this->body($this->get("/kelas/{$this->course}/nilai"));
        self::assertStringNotContainsString('Praktik', $page);
        self::assertStringNotContainsString('Nilai akhir', $page);
        $this->actingAs($this->teacher);
        $this->post("/kelas/{$this->course}/nilai/pengaturan", ['weights' => [], 'kkm' => '75', 'show_final' => '1']);
        $this->actingAs($this->student);
        $page = $this->body($this->get("/kelas/{$this->course}/nilai"));
        self::assertStringContainsString('Praktik', $page);
        self::assertStringContainsString('40,00', $page);
        self::assertStringContainsString('Nilai akhir', $page);
        self::assertStringContainsString('74,33', $page);
        self::assertStringContainsString('KKM 75', $page);
        self::assertStringContainsString('Belum tuntas', $page);
    }

    public function test_student_cannot_manage_columns(): void
    {
        $kid = $this->column();
        $this->actingAs($this->student);
        self::assertSame(403, $this->get("/kelas/{$this->course}/nilai/kolom/$kid")->getStatusCode());
        self::assertSame(403, $this->post("/kelas/{$this->course}/nilai/kolom/$kid", ['grades' => [$this->student['id'] => '50']])->getStatusCode());
        self::assertNull($this->grade($kid, $this->student));
    }
}
