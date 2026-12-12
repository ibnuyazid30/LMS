<?php
declare(strict_types=1);

namespace Tests\Integration\Grade;

use Tests\Support\HttpTestCase;
use Tests\Support\QuizFixtures;

/** Kelas dengan dua kuis (maks 100 dan maks 10) dan dua siswa: Andi (80,5 dan 6,25) dan Budi (tanpa nilai). */
abstract class GradeTestCase extends HttpTestCase
{
    use QuizFixtures;

    protected int $q1;
    protected int $q2;
    protected array $other;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCourse();
        $this->db->update('users', ['name' => 'Andi', 'username' => 'andi'], ['id' => $this->student['id']]);
        $this->student['username'] = 'andi';
        $this->other = $this->enrolStudent();
        $this->db->update('users', ['name' => 'Budi', 'username' => 'budi'], ['id' => $this->other['id']]);
        $this->other['username'] = 'budi';
        $this->q1 = $this->quiz(['title' => 'Kuis Satu']);
        $this->q2 = $this->quiz(['title' => 'Kuis Dua', 'max_grade' => '10']);
        $this->db->exec('INSERT INTO quiz_grades (quiz_id, user_id, grade) VALUES (?, ?, 80.5), (?, ?, 6.25)',
            [$this->q1, $this->student['id'], $this->q2, $this->student['id']]);
    }

    /** Sel "Nilai akhir" baris siswa di halaman buku nilai guru. */
    protected function finalCell(string $name): string
    {
        $this->actingAs($this->teacher);
        $html = $this->body($this->get("/kelas/{$this->course}/nilai"));
        self::assertMatchesRegularExpression('#<tr[^>]*>\s*<td>' . preg_quote($name, '#') . '\b#', $html);
        preg_match('#<tr[^>]*>\s*<td>' . preg_quote($name, '#') . '\b.*?</tr>#s', $html, $m);
        preg_match('#data-final>(.*?)</td>#s', $m[0], $f);
        return isset($f[1]) ? trim(strip_tags($f[1])) : '(tidak ada sel nilai akhir)';
    }

    protected function remarkCell(string $name): string
    {
        $this->actingAs($this->teacher);
        preg_match('#<tr[^>]*>\s*<td>' . preg_quote($name, '#') . '\b.*?</tr>#s', $this->body($this->get("/kelas/{$this->course}/nilai")), $m);
        preg_match('#data-remark>(.*?)</td>#s', $m[0] ?? '', $f);
        return isset($f[1]) ? trim(strip_tags($f[1])) : '(tidak ada sel keterangan)';
    }

    /** @return list<list<string>> */
    protected function csv(): array
    {
        $this->actingAs($this->teacher);
        $csv = $this->body($this->get("/kelas/{$this->course}/nilai/ekspor?format=csv"));
        return array_map('str_getcsv', preg_split('/\r?\n/', trim(substr($csv, 3))));
    }
}
