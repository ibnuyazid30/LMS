<?php
declare(strict_types=1);

namespace App\Domain\Question\Moodle;

use App\Domain\Question\ClozeSyntax;
use App\Domain\Question\Fraction;
use App\Domain\Question\QuestionTypes;
use DOMElement;

/**
 * Pembaca Moodle XML yang aman dan streaming.
 *  - validate(): satu lintasan cepat untuk memastikan XML utuh, tanpa DOCTYPE, root <quiz>.
 *  - read(): XMLReader berjalan per <question>; tiap <question> diurai dengan DOM kecil sendiri,
 *    jadi memori tidak tumbuh seiring jumlah soal.
 * Tidak ada akses DB; hasilnya data kanonik (lihat QuestionTypes).
 */
final class MoodleXmlReader
{
    private const LIBXML = LIBXML_NONET | LIBXML_COMPACT | LIBXML_PARSEHUGE;

    public function validate(string $path): void
    {
        // DOCTYPE selalu sebelum elemen utama: periksa awal file sebelum libxml mengurai DTD apa pun.
        $head = (string) @file_get_contents($path, false, null, 0, 65536);
        if (preg_match('/<!DOCTYPE/i', $head)) {
            throw new \DomainException('File XML tidak boleh berisi DOCTYPE (ditolak demi keamanan).');
        }
        $prev = libxml_use_internal_errors(true);
        libxml_clear_errors();
        $r = new \XMLReader();
        try {
            if (!@$r->open($path, null, LIBXML_NONET)) {
                throw new \DomainException('File XML tidak dapat dibuka.');
            }
            $root = null;
            while (@$r->read()) {
                if ($r->nodeType === \XMLReader::DOC_TYPE) {
                    throw new \DomainException('File XML tidak boleh berisi DOCTYPE (ditolak demi keamanan).');
                }
                if ($root === null && $r->nodeType === \XMLReader::ELEMENT) {
                    $root = $r->localName;
                    if ($root !== 'quiz') {
                        throw new \DomainException('Bukan file Moodle XML (elemen utama harus <quiz>).');
                    }
                }
            }
            $error = libxml_get_last_error();
            if ($error !== false) {
                throw new \DomainException(sprintf('XML rusak di baris %d: %s', $error->line, trim($error->message)));
            }
            if ($root === null) {
                throw new \DomainException('File XML kosong.');
            }
        } finally {
            $r->close();
            libxml_clear_errors();
            libxml_use_internal_errors($prev);
        }
    }

    /** @return \Generator<int, array<string,mixed>> */
    public function read(string $path): \Generator
    {
        $r = new \XMLReader();
        if (!$r->open($path, null, LIBXML_NONET)) {
            throw new \DomainException('File XML tidak dapat dibuka.');
        }
        $index = 0;
        try {
            $ok = $r->read();
            while ($ok) {
                if ($r->nodeType === \XMLReader::DOC_TYPE) {
                    throw new \DomainException('File XML tidak boleh berisi DOCTYPE (ditolak demi keamanan).');
                }
                if ($r->nodeType === \XMLReader::ELEMENT && $r->localName === 'question') {
                    $dom = new \DOMDocument();
                    if (!$dom->loadXML($r->readOuterXml(), self::LIBXML)) {
                        throw new \DomainException('XML rusak di soal ke-' . ($index + 1) . '.');
                    }
                    $el = $dom->documentElement;
                    if ($el->getAttribute('type') === 'category') {
                        yield $this->category($el);
                    } else {
                        yield $this->question($el, ++$index);
                    }
                    $ok = $r->next();
                    continue;
                }
                $ok = $r->read();
            }
        } finally {
            $r->close();
        }
    }

    // ------------------------------------------------------------------ kategori

    /** @return array<string,mixed> */
    private function category(DOMElement $q): array
    {
        $raw = $this->childText($q, 'category');
        $raw = (string) preg_replace('#^\$[a-z0-9]+\$/?#i', '', trim($raw));
        $segments = explode('/', str_replace('//', "\0", $raw));
        $path = [];
        foreach ($segments as $i => $seg) {
            $seg = trim(str_replace("\0", '/', $seg));
            if ($seg === '' || ($i === 0 && $seg === 'top')) {
                continue;
            }
            $path[] = $seg;
        }
        $info = $this->child($q, 'info');
        return [
            'kind' => 'category',
            'path' => $path,
            'info' => $info ? $this->textOf($info) : '',
            'infoformat' => $info?->getAttribute('format') ?: 'html',
            'idnumber' => trim($this->childText($q, 'idnumber')),
        ];
    }

    // ------------------------------------------------------------------ soal

    /** @return array<string,mixed> */
    private function question(DOMElement $q, int $index): array
    {
        $qtype = $q->getAttribute('type');
        $name = trim($this->childText($q, 'name'));
        $skip = fn (string $reason) => ['kind' => 'skipped', 'index' => $index, 'qtype' => $qtype, 'name' => $name, 'reason' => $reason];
        if ($qtype === '') {
            return $skip('Elemen <question> tanpa atribut tipe.');
        }
        if ($qtype === 'random') {
            return $skip("Soal acak (random) tidak diimpor; atur pengambilan soal acak di pengaturan kuis.");
        }
        if (!QuestionTypes::has($qtype)) {
            return $skip("Tipe soal '$qtype' belum didukung.");
        }
        $files = [];
        $clozeGrade = null;
        try {
            $defaults = QuestionTypes::get($qtype)->defaults();
            [$questiontext, $qformat] = $this->text($q, 'questiontext', 'questiontext', $files, 'html');
            [$generalfeedback, $gformat] = $this->text($q, 'generalfeedback', 'generalfeedback', $files, 'html');
            $data = match ($qtype) {
                'multichoice' => $this->multichoice($q, $files),
                'truefalse' => $this->truefalse($q, $files),
                'shortanswer' => ['usecase' => $this->bool($q, 'usecase', false), 'answers' => $this->answers($q, $files)],
                'numerical' => $this->numerical($q, $files),
                'matching' => $this->matching($q, $files),
                'essay' => $this->essay($q, $files),
                'description' => [],
                'cloze' => [],
            };
            if ($qtype === 'cloze') {
                $parsed = ClozeSyntax::parse($questiontext);
                if ($parsed['subquestions'] === []) {
                    return $skip('Soal cloze tanpa isian yang dikenali.');
                }
                $questiontext = $parsed['text'];
                $data = ['subquestions' => $parsed['subquestions']];
                $clozeGrade = (float) array_sum(array_column($parsed['subquestions'], 'weight'));
            }
            $data['hints'] = $this->hints($q, $files);
            $data['tags'] = $this->tags($q);
        } catch (\DomainException $e) {
            return $skip($e->getMessage());
        }
        if ($name === '') {
            $plain = trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($questiontext), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
            $name = rtrim(mb_substr($plain, 0, 50));
            $name = $name === '' ? 'Soal tanpa nama' : $name;
        }
        return ['kind' => 'question', 'index' => $index, 'question' => [
            'qtype' => $qtype,
            'name' => mb_substr($name, 0, 255),
            'questiontext' => $questiontext,
            'questiontextformat' => $qformat,
            'generalfeedback' => $generalfeedback,
            'generalfeedbackformat' => $gformat,
            // Nilai cloze di Moodle selalu jumlah bobot isiannya.
            'defaultgrade' => $clozeGrade ?? $this->float($q, 'defaultgrade', $defaults['defaultgrade']),
            'penalty' => $this->float($q, 'penalty', $defaults['penalty']),
            'hidden' => $this->bool($q, 'hidden', false),
            'idnumber' => trim($this->childText($q, 'idnumber')),
            'data' => $data,
            'files' => $files,
        ]];
    }

    private function multichoice(DOMElement $q, array &$files): array
    {
        $answers = $this->answers($q, $files);
        if ($answers === []) {
            throw new \DomainException('Soal pilihan ganda tanpa pilihan jawaban.');
        }
        return [
            'single' => $this->bool($q, 'single', true),
            'shuffleanswers' => $this->bool($q, 'shuffleanswers', true),
            'answernumbering' => trim($this->childText($q, 'answernumbering')) ?: 'abc',
            'showstandardinstruction' => $this->bool($q, 'showstandardinstruction', true),
            ...$this->combinedFeedback($q, $files),
            'answers' => $answers,
        ];
    }

    private function truefalse(DOMElement $q, array &$files): array
    {
        $byText = [];
        foreach ($this->answers($q, $files) as $a) {
            $byText[strtolower(trim(strip_tags($a['text'])))] = $a;
        }
        $empty = ['text' => '', 'format' => 'html'];
        $out = [];
        foreach (['true', 'false'] as $v) {
            $a = $byText[$v] ?? null;
            $out[] = ['text' => $v, 'format' => 'moodle_auto_format', 'fraction' => $a['fraction'] ?? 0.0, 'feedback' => $a['feedback'] ?? $empty];
        }
        return ['answers' => $out];
    }

    private function numerical(DOMElement $q, array &$files): array
    {
        $answers = [];
        foreach ($this->answers($q, $files) as $i => $a) {
            $el = $this->children($q, 'answer')[$i];
            $a['text'] = trim($a['text']);
            $tol = trim($this->childText($el, 'tolerance'));
            $a['tolerance'] = is_numeric($tol) ? (float) $tol : 0.0;
            $answers[] = $a;
        }
        if ($answers === []) {
            throw new \DomainException('Soal numerik tanpa jawaban.');
        }
        $units = [];
        $unitsEl = $this->child($q, 'units');
        foreach ($unitsEl ? $this->children($unitsEl, 'unit') : [] as $u) {
            $mult = trim($this->childText($u, 'multiplier'));
            $units[] = ['unit' => trim($this->childText($u, 'unit_name')), 'multiplier' => is_numeric($mult) ? (float) $mult : 1.0];
        }
        return [
            'answers' => $answers,
            'units' => $units,
            'unitgradingtype' => $this->int($q, 'unitgradingtype', 0),
            'unitpenalty' => $this->float($q, 'unitpenalty', 0.1),
            'showunits' => $this->int($q, 'showunits', 3),
            'unitsleft' => $this->bool($q, 'unitsleft', false),
        ];
    }

    private function matching(DOMElement $q, array &$files): array
    {
        $subs = [];
        foreach ($this->children($q, 'subquestion') as $i => $s) {
            $subs[] = [
                'text' => ['text' => $this->textOf($s, $files, "subquestion:$i"), 'format' => $s->getAttribute('format') ?: 'html'],
                'answer' => trim($this->childText($s, 'answer')),
            ];
        }
        if ($subs === []) {
            throw new \DomainException('Soal menjodohkan tanpa pasangan.');
        }
        return ['shuffleanswers' => $this->bool($q, 'shuffleanswers', true), ...$this->combinedFeedback($q, $files), 'subquestions' => $subs];
    }

    private function essay(DOMElement $q, array &$files): array
    {
        $int = fn (string $tag, ?int $default) => trim($this->childText($q, $tag)) === '' ? $default : (int) trim($this->childText($q, $tag));
        [$graderinfo, $gf] = $this->text($q, 'graderinfo', 'graderinfo', $files, 'html');
        [$template, $tf] = $this->text($q, 'responsetemplate', 'responsetemplate', $files, 'html');
        return [
            'responseformat' => trim($this->childText($q, 'responseformat')) ?: 'editor',
            'responserequired' => $this->bool($q, 'responserequired', true),
            'responsefieldlines' => $int('responsefieldlines', 15),
            'minwordlimit' => $int('minwordlimit', null),
            'maxwordlimit' => $int('maxwordlimit', null),
            'attachments' => $int('attachments', 0),
            'attachmentsrequired' => $int('attachmentsrequired', 0),
            'maxbytes' => $int('maxbytes', 0),
            'filetypeslist' => trim($this->childText($q, 'filetypeslist')),
            'graderinfo' => ['text' => $graderinfo, 'format' => $gf],
            'responsetemplate' => ['text' => $template, 'format' => $tf],
        ];
    }

    /** @return list<array<string,mixed>> */
    private function answers(DOMElement $q, array &$files, string $defaultFormat = 'moodle_auto_format'): array
    {
        $out = [];
        foreach ($this->children($q, 'answer') as $i => $a) {
            $fraction = $a->getAttribute('fraction');
            try {
                $f = Fraction::fromPercent($fraction === '' ? '0' : $fraction);
            } catch (\DomainException) {
                throw new \DomainException("Nilai jawaban \"$fraction\" tidak valid (harus −100 sampai 100).");
            }
            $text = $this->textOf($a, $files, "answer:$i");
            [$fb, $fbFormat] = $this->text($a, 'feedback', "answerfeedback:$i", $files, 'html');
            $out[] = [
                'text' => $text,
                'format' => $a->getAttribute('format') ?: $defaultFormat,
                'fraction' => $f,
                'feedback' => ['text' => $fb, 'format' => $fbFormat],
            ];
        }
        return $out;
    }

    private function combinedFeedback(DOMElement $q, array &$files): array
    {
        $out = [];
        foreach (['correctfeedback', 'partiallycorrectfeedback', 'incorrectfeedback'] as $tag) {
            [$t, $f] = $this->text($q, $tag, $tag, $files, 'html');
            $out[$tag] = ['text' => $t, 'format' => $f];
        }
        $out['shownumcorrect'] = $this->child($q, 'shownumcorrect') !== null;
        return $out;
    }

    private function hints(DOMElement $q, array &$files): array
    {
        $out = [];
        foreach ($this->children($q, 'hint') as $i => $h) {
            $out[] = [
                'text' => $this->textOf($h, $files, "hint:$i"),
                'format' => $h->getAttribute('format') ?: 'html',
                'shownumcorrect' => $this->child($h, 'shownumcorrect') !== null,
                'clearwrong' => $this->child($h, 'clearwrong') !== null,
            ];
        }
        return $out;
    }

    /** @return list<string> */
    private function tags(DOMElement $q): array
    {
        $tags = $this->child($q, 'tags');
        $out = [];
        foreach ($tags ? $this->children($tags, 'tag') : [] as $t) {
            $v = trim($this->childText($t, 'text') ?: $t->textContent);
            if ($v !== '') {
                $out[] = $v;
            }
        }
        return $out;
    }

    // ------------------------------------------------------------------ helper DOM

    /** @return array{0:string,1:string} [teks, format] dari elemen anak $tag (boleh tidak ada) */
    private function text(DOMElement $parent, string $tag, string $area, array &$files, string $defaultFormat): array
    {
        $el = $this->child($parent, $tag);
        if ($el === null) {
            return ['', $defaultFormat];
        }
        return [$this->textOf($el, $files, $area), $el->getAttribute('format') ?: $defaultFormat];
    }

    /** Isi <text> milik elemen (atau isi elemen itu sendiri), sekaligus mengambil <file> lampirannya. */
    private function textOf(DOMElement $el, ?array &$files = null, string $area = ''): string
    {
        $textEl = $this->child($el, 'text');
        $text = $textEl ? $textEl->textContent : ($this->children($el, 'file') ? '' : $el->textContent);
        if ($files !== null) {
            foreach ($this->children($el, 'file') as $f) {
                $files[] = $this->file($f, $area);
            }
        }
        return trim($text);
    }

    /** @return array{area:string,name:string,content:string} */
    private function file(DOMElement $f, string $area): array
    {
        $name = $f->getAttribute('name');
        $dir = trim($f->getAttribute('path') ?: '/', '/');
        $full = ($dir === '' ? '' : "$dir/") . $name;
        foreach (explode('/', $full) as $seg) {
            if ($seg === '' || $seg === '.' || $seg === '..' || str_contains($seg, '\\') || str_contains($seg, "\0")) {
                throw new \DomainException("Nama lampiran \"$full\" tidak aman.");
            }
        }
        $content = base64_decode((string) preg_replace('/\s+/', '', $f->textContent), true);
        if ($content === false || ($f->getAttribute('encoding') ?: 'base64') !== 'base64') {
            throw new \DomainException("Lampiran \"$full\" tidak valid.");
        }
        return ['area' => $area, 'name' => mb_substr($full, 0, 255), 'content' => $content];
    }

    private function child(DOMElement $el, string $tag): ?DOMElement
    {
        foreach ($el->childNodes as $c) {
            if ($c instanceof DOMElement && $c->localName === $tag) {
                return $c;
            }
        }
        return null;
    }

    /** @return list<DOMElement> */
    private function children(DOMElement $el, string $tag): array
    {
        $out = [];
        foreach ($el->childNodes as $c) {
            if ($c instanceof DOMElement && $c->localName === $tag) {
                $out[] = $c;
            }
        }
        return $out;
    }

    private function childText(DOMElement $el, string $tag): string
    {
        $c = $this->child($el, $tag);
        if ($c === null) {
            return '';
        }
        $t = $this->child($c, 'text');
        return $t ? $t->textContent : $c->textContent;
    }

    private function bool(DOMElement $q, string $tag, bool $default): bool
    {
        $c = $this->child($q, $tag);
        if ($c === null) {
            return $default;
        }
        $v = strtolower(trim($c->textContent));
        return $v === '' ? $default : in_array($v, ['1', 'true', 'yes'], true);
    }

    private function int(DOMElement $q, string $tag, int $default): int
    {
        $v = trim($this->childText($q, $tag));
        return is_numeric($v) ? (int) $v : $default;
    }

    private function float(DOMElement $q, string $tag, float $default): float
    {
        $v = trim($this->childText($q, $tag));
        return is_numeric($v) ? round((float) $v, 7) : $default;
    }
}
