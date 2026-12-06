<?php
declare(strict_types=1);

namespace App\Domain\Question\Moodle;

use App\Domain\Question\ClozeSyntax;
use App\Domain\Question\Fraction;

/**
 * Menulis data kanonik soal ke Moodle XML (setara dengan yang dihasilkan Moodle 4.x).
 * Output di-flush ke stream setiap soal sehingga ekspor besar tidak menumpuk di memori.
 */
final class MoodleXmlWriter
{
    private \XMLWriter $w;

    /** @param resource $stream */
    public function __construct(private $stream)
    {
        $this->w = new \XMLWriter();
        $this->w->openMemory();
        $this->w->setIndent(true);
        $this->w->setIndentString('  ');
        $this->w->startDocument('1.0', 'UTF-8');
        $this->w->startElement('quiz');
        $this->flush();
    }

    /** @param list<string> $path kategori di bawah kategori teratas */
    public function category(array $path, string $info = '', string $infoformat = 'html', string $idnumber = ''): void
    {
        $w = $this->w;
        $w->startElement('question');
        $w->writeAttribute('type', 'category');
        $w->startElement('category');
        $w->writeElement('text', implode('/', ['$course$', 'top', ...array_map(fn ($s) => str_replace('/', '//', $s), $path)]));
        $w->endElement();
        $this->textElement('info', $info, $infoformat);
        $w->writeElement('idnumber', $idnumber);
        $w->endElement();
        $this->flush();
    }

    /** @param array<string,mixed> $q soal kanonik (files berisi content) */
    public function question(array $q): void
    {
        $w = $this->w;
        $d = $q['data'];
        $files = $q['files'] ?? [];
        $w->startElement('question');
        $w->writeAttribute('type', $q['qtype']);
        $w->startElement('name');
        $this->text($q['name']);
        $w->endElement();
        $questiontext = $q['qtype'] === 'cloze' ? ClozeSyntax::build($q['questiontext'], $d['subquestions']) : $q['questiontext'];
        $this->textElement('questiontext', $questiontext, $q['questiontextformat'], $files, 'questiontext');
        $this->textElement('generalfeedback', $q['generalfeedback'], $q['generalfeedbackformat'], $files, 'generalfeedback');
        $w->writeElement('defaultgrade', sprintf('%.7F', $q['defaultgrade']));
        $w->writeElement('penalty', sprintf('%.7F', $q['penalty']));
        $w->writeElement('hidden', $q['hidden'] ? '1' : '0');
        $w->writeElement('idnumber', (string) $q['idnumber']);

        match ($q['qtype']) {
            'multichoice' => $this->multichoice($d, $files),
            'truefalse' => $this->answers($d['answers'], $files),
            'shortanswer' => [$w->writeElement('usecase', $d['usecase'] ? '1' : '0'), $this->answers($d['answers'], $files)],
            'numerical' => $this->numerical($d, $files),
            'matching' => $this->matching($d, $files),
            'essay' => $this->essay($d, $files),
            default => null,
        };

        foreach ($d['hints'] ?? [] as $i => $h) {
            $w->startElement('hint');
            $w->writeAttribute('format', $h['format']);
            $this->text($h['text']);
            $this->files($files, "hint:$i");
            if ($h['shownumcorrect']) {
                $w->writeElement('shownumcorrect');
            }
            if ($h['clearwrong']) {
                $w->writeElement('clearwrong');
            }
            $w->endElement();
        }
        if (!empty($d['tags'])) {
            $w->startElement('tags');
            foreach ($d['tags'] as $tag) {
                $w->startElement('tag');
                $this->text($tag);
                $w->endElement();
            }
            $w->endElement();
        }
        $w->endElement();
        $this->flush();
    }

    public function finish(): void
    {
        $this->w->endElement();
        $this->w->endDocument();
        $this->flush();
    }

    // ------------------------------------------------------------------

    private function multichoice(array $d, array $files): void
    {
        $w = $this->w;
        $w->writeElement('single', $d['single'] ? 'true' : 'false');
        $w->writeElement('shuffleanswers', $d['shuffleanswers'] ? 'true' : 'false');
        $w->writeElement('answernumbering', $d['answernumbering']);
        $w->writeElement('showstandardinstruction', $d['showstandardinstruction'] ? '1' : '0');
        $this->combinedFeedback($d, $files);
        $this->answers($d['answers'], $files);
    }

    private function numerical(array $d, array $files): void
    {
        $w = $this->w;
        $this->answers($d['answers'], $files, true);
        if ($d['units']) {
            $w->startElement('units');
            foreach ($d['units'] as $u) {
                $w->startElement('unit');
                $w->writeElement('multiplier', self::num($u['multiplier']));
                $w->writeElement('unit_name', $u['unit']);
                $w->endElement();
            }
            $w->endElement();
        }
        $w->writeElement('unitgradingtype', (string) $d['unitgradingtype']);
        $w->writeElement('unitpenalty', sprintf('%.7F', $d['unitpenalty']));
        $w->writeElement('showunits', (string) $d['showunits']);
        $w->writeElement('unitsleft', $d['unitsleft'] ? '1' : '0');
    }

    private function matching(array $d, array $files): void
    {
        $w = $this->w;
        $w->writeElement('shuffleanswers', $d['shuffleanswers'] ? 'true' : 'false');
        $this->combinedFeedback($d, $files);
        foreach ($d['subquestions'] as $i => $s) {
            $w->startElement('subquestion');
            $w->writeAttribute('format', $s['text']['format']);
            $this->text($s['text']['text']);
            $this->files($files, "subquestion:$i");
            $w->startElement('answer');
            $this->text($s['answer']);
            $w->endElement();
            $w->endElement();
        }
    }

    private function essay(array $d, array $files): void
    {
        $w = $this->w;
        $w->writeElement('responseformat', $d['responseformat']);
        $w->writeElement('responserequired', $d['responserequired'] ? '1' : '0');
        $w->writeElement('responsefieldlines', (string) $d['responsefieldlines']);
        $w->writeElement('minwordlimit', $d['minwordlimit'] === null ? '' : (string) $d['minwordlimit']);
        $w->writeElement('maxwordlimit', $d['maxwordlimit'] === null ? '' : (string) $d['maxwordlimit']);
        $w->writeElement('attachments', (string) $d['attachments']);
        $w->writeElement('attachmentsrequired', (string) $d['attachmentsrequired']);
        $w->writeElement('maxbytes', (string) $d['maxbytes']);
        $w->writeElement('filetypeslist', $d['filetypeslist']);
        $this->textElement('graderinfo', $d['graderinfo']['text'], $d['graderinfo']['format'], $files, 'graderinfo');
        $this->textElement('responsetemplate', $d['responsetemplate']['text'], $d['responsetemplate']['format'], $files, 'responsetemplate');
    }

    private function combinedFeedback(array $d, array $files): void
    {
        foreach (['correctfeedback', 'partiallycorrectfeedback', 'incorrectfeedback'] as $tag) {
            $this->textElement($tag, $d[$tag]['text'], $d[$tag]['format'], $files, $tag);
        }
        if ($d['shownumcorrect']) {
            $this->w->writeElement('shownumcorrect');
        }
    }

    /** @param list<array<string,mixed>> $answers */
    private function answers(array $answers, array $files, bool $tolerance = false): void
    {
        $w = $this->w;
        foreach ($answers as $i => $a) {
            $w->startElement('answer');
            $w->writeAttribute('fraction', Fraction::toPercent((float) $a['fraction']));
            $w->writeAttribute('format', $a['format']);
            $this->text((string) $a['text']);
            $this->files($files, "answer:$i");
            $this->textElement('feedback', $a['feedback']['text'], $a['feedback']['format'], $files, "answerfeedback:$i");
            if ($tolerance) {
                $w->writeElement('tolerance', self::num((float) $a['tolerance']));
            }
            $w->endElement();
        }
    }

    private function textElement(string $tag, string $text, string $format, array $files = [], ?string $area = null): void
    {
        $this->w->startElement($tag);
        $this->w->writeAttribute('format', $format);
        $this->text($text);
        if ($area !== null) {
            $this->files($files, $area);
        }
        $this->w->endElement();
    }

    /** <text> dengan CDATA; "]]>" di dalam teks dipecah agar XML tetap sah. */
    private function text(string $text): void
    {
        $text = (string) preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $text);
        $this->w->startElement('text');
        if ($text !== '') {
            $this->w->writeRaw('<![CDATA[' . str_replace(']]>', ']]]]><![CDATA[>', $text) . ']]>');
        }
        $this->w->endElement();
    }

    private function files(array $files, string $area): void
    {
        foreach ($files as $f) {
            if ($f['area'] !== $area) {
                continue;
            }
            $dir = dirname('/' . $f['name']);
            $this->w->startElement('file');
            $this->w->writeAttribute('name', basename($f['name']));
            $this->w->writeAttribute('path', $dir === '/' ? '/' : $dir . '/');
            $this->w->writeAttribute('encoding', 'base64');
            $this->w->text(base64_encode($f['content']));
            $this->w->endElement();
        }
    }

    private function flush(): void
    {
        fwrite($this->stream, $this->w->flush());
    }

    private static function num(float $f): string
    {
        return rtrim(rtrim(sprintf('%.7F', $f), '0'), '.');
    }
}
