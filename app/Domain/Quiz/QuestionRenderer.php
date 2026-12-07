<?php
declare(strict_types=1);

namespace App\Domain\Quiz;

use App\Domain\Question\QuestionService;
use App\Domain\Question\TextFormatter;

/**
 * Bagian soal untuk halaman pengerjaan — TANPA kunci jawaban, nilai, maupun umpan balik.
 * Disimpan di Redis per kuis+versi (versi soal tidak pernah berubah) dan dipakai bersama semua siswa;
 * URL file memakai penanda __ATTEMPT__ yang diganti dengan id attempt saat dibaca.
 */
final class QuestionRenderer
{
    private const TTL = 7200;
    private const PLACEHOLDER = '__ATTEMPT__';

    public function __construct(private \Redis $redis, private QuestionService $questions)
    {
    }

    public function parts(int $quizId, int $questionId, int $versionId, int $attemptId): array
    {
        $key = "quiz:$quizId:qv:$versionId";
        $json = $this->redis->get($key);
        if (!is_string($json)) {
            $json = json_encode($this->build($this->questions->load($questionId, $versionId)), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $this->redis->setex($key, self::TTL, $json);
        }
        return json_decode(str_replace(self::PLACEHOLDER, (string) $attemptId, $json), true, 512, JSON_THROW_ON_ERROR);
    }

    /** Umpan balik & jawaban benar untuk tinjauan (tidak di-cache; hanya dipanggil bila diizinkan). */
    public function feedback(array $q, int $attemptId): array
    {
        $url = self::fileUrl((int) $q['version_id'], (string) $attemptId);
        $html = fn (?array $t, string $area) => $t === null ? '' : TextFormatter::toHtml((string) $t['text'], (string) ($t['format'] ?? 'html'), fn ($n) => $url($area, $n));
        $esc = fn (string $s) => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
        $d = $q['data'];
        $out = [
            'general' => TextFormatter::toHtml((string) $q['generalfeedback'], (string) $q['generalfeedbackformat'], fn ($n) => $url('generalfeedback', $n)),
            'answers' => [],
            'combined' => [
                'correct' => $html($d['correctfeedback'] ?? null, 'correctfeedback'),
                'partial' => $html($d['partiallycorrectfeedback'] ?? null, 'partiallycorrectfeedback'),
                'incorrect' => $html($d['incorrectfeedback'] ?? null, 'incorrectfeedback'),
            ],
            'cloze' => [],
            'right' => Grader::rightAnswer($q, $url),
        ];
        foreach ($d['answers'] ?? [] as $i => $a) {
            $out['answers'][$i] = $html($a['feedback'] ?? null, "answerfeedback:$i");
        }
        foreach ($d['subquestions'] ?? [] as $k => $sq) {
            if (isset($sq['type'])) {
                // Umpan balik isian cloze adalah teks polos.
                $out['cloze'][$k + 1] = array_map(fn ($a) => $esc((string) $a['feedback']), $sq['answers']);
            }
        }
        return $out;
    }

    private function build(array $q): array
    {
        $url = self::fileUrl((int) $q['version_id'], self::PLACEHOLDER);
        $html = fn (string $text, string $format, string $area) => TextFormatter::toHtml($text, $format, fn ($n) => $url($area, $n));
        $esc = fn (string $s) => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
        $d = $q['data'];
        $p = ['qtype' => $q['qtype'], 'text' => $html($q['questiontext'], $q['questiontextformat'], 'questiontext')];
        switch ($q['qtype']) {
            case 'multichoice':
                $p['numbering'] = (string) ($d['answernumbering'] ?? 'abc');
                foreach ($d['answers'] as $i => $a) {
                    $p['answers'][$i] = $html((string) $a['text'], (string) $a['format'], "answer:$i");
                }
                break;
            case 'matching':
                foreach (Grader::matchingStems($q) as $i) {
                    $s = $d['subquestions'][$i];
                    $p['stems'][$i] = $html((string) $s['text']['text'], (string) ($s['text']['format'] ?? 'html'), "subquestion:$i");
                }
                $p['choices'] = array_map($esc, Grader::matchingChoices($q));
                break;
            case 'numerical':
                $p['units'] = array_map(fn ($u) => (string) $u['unit'], $d['units'] ?? []);
                $p['showunits'] = (int) ($d['showunits'] ?? 3);
                break;
            case 'essay':
                $p['lines'] = (int) ($d['responsefieldlines'] ?? 15);
                $p['template'] = trim(html_entity_decode(strip_tags((string) ($d['responsetemplate']['text'] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                break;
            case 'cloze':
                foreach ($d['subquestions'] as $k => $sq) {
                    $p['subs'][$k + 1] = ['type' => $sq['type'], 'layout' => (int) $sq['layout'], 'answers' => array_map(fn ($a) => $esc((string) $a['text']), $sq['answers'])];
                }
                break;
        }
        return $p;
    }

    /** @return callable(string $area, string $name):string */
    private static function fileUrl(int $versionId, string $attempt): callable
    {
        return fn (string $area, string $name) => "/attempt/$attempt/file/$versionId/" . rawurlencode($area) . '/'
            . implode('/', array_map('rawurlencode', explode('/', $name)));
    }
}
