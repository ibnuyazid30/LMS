<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\Question\Moodle\MoodleXmlReader;
use PHPUnit\Framework\TestCase;

final class MoodleXmlReaderTest extends TestCase
{
    public const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';
    public const GIF = 'R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7';

    public static function fixture(string $name): string
    {
        return dirname(__DIR__) . '/fixtures/moodle/' . $name;
    }

    /** @return list<array> */
    private function items(string $name): array
    {
        $reader = new MoodleXmlReader();
        $reader->validate(self::fixture($name));
        return iterator_to_array($reader->read(self::fixture($name)), false);
    }

    /** @return list<array> soal kanonik saja */
    private function questions(string $name): array
    {
        return array_values(array_map(fn ($i) => $i['question'], array_filter($this->items($name), fn ($i) => $i['kind'] === 'question')));
    }

    private static function t(string $text, string $format = 'html'): array
    {
        return ['text' => $text, 'format' => $format];
    }

    public function test_multichoice_single_all_fields(): void
    {
        [$q, $m] = $this->questions('multichoice.xml');
        self::assertSame('multichoice', $q['qtype']);
        self::assertSame('MC Tunggal', $q['name']);
        self::assertSame('<p>Ibu kota Indonesia?</p>', $q['questiontext']);
        self::assertSame('html', $q['questiontextformat']);
        self::assertSame('<p>Jakarta adalah ibu kota.</p>', $q['generalfeedback']);
        self::assertSame(2.0, $q['defaultgrade']);
        self::assertSame(0.3333333, $q['penalty']);
        self::assertFalse($q['hidden']);
        self::assertSame('MC-01', $q['idnumber']);
        self::assertSame([], $q['files']);
        self::assertSame([
            'single' => true, 'shuffleanswers' => true, 'answernumbering' => 'ABCD', 'showstandardinstruction' => false,
            'correctfeedback' => self::t('Benar!'), 'partiallycorrectfeedback' => self::t('Sebagian.'), 'incorrectfeedback' => self::t('Salah.'),
            'shownumcorrect' => true,
            'answers' => [
                ['text' => '<p>Jakarta</p>', 'format' => 'html', 'fraction' => 1.0, 'feedback' => self::t('Tepat')],
                ['text' => '<p>Bandung</p>', 'format' => 'html', 'fraction' => 0.0, 'feedback' => self::t('')],
                ['text' => 'Surabaya', 'format' => 'html', 'fraction' => -0.5, 'feedback' => self::t('Jauh')],
            ],
            'hints' => [
                ['text' => 'Kota terbesar', 'format' => 'html', 'shownumcorrect' => false, 'clearwrong' => false],
                ['text' => 'Di Jawa', 'format' => 'html', 'shownumcorrect' => true, 'clearwrong' => true],
            ],
            'tags' => ['geografi', 'kelas X'],
        ], $q['data']);

        self::assertFalse($m['data']['single']);
        self::assertFalse($m['data']['shuffleanswers']);
        self::assertSame('123', $m['data']['answernumbering']);
        self::assertTrue($m['data']['showstandardinstruction']);
        self::assertFalse($m['data']['shownumcorrect']);
        self::assertTrue($m['hidden']);
        self::assertSame(0.1, $m['penalty']);
        self::assertSame([0.3333333, 0.3333333, 0.3333333, -1.0], array_column($m['data']['answers'], 'fraction'));
        self::assertSame('4 bukan prima', $m['data']['answers'][3]['feedback']['text']);
    }

    public function test_truefalse(): void
    {
        [$q] = $this->questions('truefalse.xml');
        self::assertSame([
            ['text' => 'true', 'format' => 'moodle_auto_format', 'fraction' => 0.0, 'feedback' => self::t('Matahari terbit dari timur.')],
            ['text' => 'false', 'format' => 'moodle_auto_format', 'fraction' => 1.0, 'feedback' => self::t('Benar.')],
        ], $q['data']['answers']);
        self::assertSame(1.0, $q['penalty']);
    }

    public function test_shortanswer(): void
    {
        [$q] = $this->questions('shortanswer.xml');
        self::assertTrue($q['data']['usecase']);
        self::assertSame([['Soekarno', 1.0], ['Sukarno', 0.9], ['*', 0.0]], array_map(fn ($a) => [$a['text'], $a['fraction']], $q['data']['answers']));
        self::assertSame('moodle_auto_format', $q['data']['answers'][0]['format']);
    }

    public function test_numerical_with_units(): void
    {
        [$q] = $this->questions('numerical.xml');
        self::assertSame([['3.14', 1.0, 0.005], ['3', 0.5, 0.0], ['*', 0.0, 0.0]],
            array_map(fn ($a) => [$a['text'], $a['fraction'], $a['tolerance']], $q['data']['answers']));
        self::assertSame([['unit' => 'm', 'multiplier' => 1.0], ['unit' => 'cm', 'multiplier' => 100.0]], $q['data']['units']);
        self::assertSame(1, $q['data']['unitgradingtype']);
        self::assertSame(0.2, $q['data']['unitpenalty']);
        self::assertSame(0, $q['data']['showunits']);
        self::assertFalse($q['data']['unitsleft']);
    }

    public function test_matching_with_distractor(): void
    {
        [$q] = $this->questions('matching.xml');
        self::assertSame([
            ['text' => self::t('<p>Indonesia</p>'), 'answer' => 'Jakarta'],
            ['text' => self::t('<p>Jepang</p>'), 'answer' => 'Tokyo'],
            ['text' => self::t(''), 'answer' => 'Paris'],
        ], $q['data']['subquestions']);
        self::assertSame(3.0, $q['defaultgrade']);
        self::assertSame('Semua benar.', $q['data']['correctfeedback']['text']);
        self::assertTrue($q['data']['shownumcorrect']);
    }

    public function test_essay(): void
    {
        [$q] = $this->questions('essay.xml');
        $d = $q['data'];
        self::assertSame(['editor', true, 10, 50, null, 0, 0, 0, ''],
            [$d['responseformat'], $d['responserequired'], $d['responsefieldlines'], $d['minwordlimit'], $d['maxwordlimit'], $d['attachments'], $d['attachmentsrequired'], $d['maxbytes'], $d['filetypeslist']]);
        self::assertSame(self::t('<p>Rubrik: tanggal, tokoh, tempat.</p>'), $d['graderinfo']);
        self::assertSame(10.0, $q['defaultgrade']);
    }

    public function test_description(): void
    {
        [$q] = $this->questions('description.xml');
        self::assertSame('description', $q['qtype']);
        self::assertSame(0.0, $q['defaultgrade']);
        self::assertSame(['hints' => [], 'tags' => []], $q['data']);
    }

    public function test_cloze(): void
    {
        [$q] = $this->questions('cloze.xml');
        self::assertSame('<p>Ibu kota {#1}. Pi = {#2}. Warna {#3}. Pilih {#4}. Rumus $$\frac{1}{2}$$ dan {#5}.</p>', $q['questiontext']);
        $subs = $q['data']['subquestions'];
        self::assertSame(['shortanswer', 'numerical', 'multichoice', 'multiresponse', 'shortanswer'], array_column($subs, 'type'));
        self::assertSame(2, $subs[1]['weight']);
        self::assertSame(0.01, $subs[1]['answers'][0]['tolerance']);
        self::assertSame('bukan', $subs[2]['answers'][1]['feedback']);
        self::assertTrue($subs[4]['usecase']);
        self::assertSame('A}B~C', $subs[4]['answers'][0]['text']);
        self::assertSame(6.0, $q['defaultgrade'], 'nilai cloze = jumlah bobot isian (seperti Moodle)');
    }

    public function test_categories(): void
    {
        $cats = array_values(array_filter($this->items('categories.xml'), fn ($i) => $i['kind'] === 'category'));
        self::assertSame([[], ['Bab 1', 'Sub/A'], ['Umum'], ['Lama'], ['Kuis 1'], ['Tanpa Prefix', 'Anak']], array_column($cats, 'path'));
        self::assertSame(['Info sub', 'html', 'CAT-1'], [$cats[1]['info'], $cats[1]['infoformat'], $cats[1]['idnumber']]);
    }

    public function test_images_are_decoded_with_area_and_path(): void
    {
        [$q] = $this->questions('images.xml');
        $files = array_map(fn ($f) => [$f['area'], $f['name'], base64_encode($f['content'])], $q['files']);
        self::assertSame([
            ['questiontext', 'grafik 1.png', self::PNG],
            ['questiontext', 'sub/detail.gif', self::GIF],
            ['generalfeedback', 'pembahasan.png', self::PNG],
            ['answer:0', 'pilihan.gif', self::GIF],
            ['answerfeedback:0', 'fb.png', self::PNG],
        ], $files);
        self::assertStringContainsString('@@PLUGINFILE@@/grafik%201.png', $q['questiontext']);
    }

    public function test_unsupported_and_invalid_questions_are_skipped_with_reason(): void
    {
        $items = $this->items('unsupported.xml');
        $skipped = array_values(array_filter($items, fn ($i) => $i['kind'] === 'skipped'));
        self::assertSame([1, 2, 3, 4, 5, 6], array_column($skipped, 'index'));
        self::assertStringContainsString("'calculated'", $skipped[0]['reason']);
        self::assertSame('Hitung luas', $skipped[0]['name']);
        self::assertStringContainsString("'ddwtos'", $skipped[1]['reason']);
        self::assertStringContainsString('acak', $skipped[2]['reason']);
        self::assertStringContainsString('pilihan jawaban', $skipped[3]['reason']);
        self::assertStringContainsString('150', $skipped[4]['reason']);
        self::assertStringContainsString('tipe', $skipped[5]['reason']);
        $ok = array_values(array_filter($items, fn ($i) => $i['kind'] === 'question'));
        self::assertCount(1, $ok);
        self::assertSame(7, $ok[0]['index']);
    }

    public function test_legacy_formats(): void
    {
        [$mc, $tf, $sa] = $this->questions('legacy.xml');
        self::assertSame('<p>Berapa <b>hasil</b> 2 &amp; 3?</p> Soal ini sangat panjang sekali sehingga namanya dipotong otomatis', $mc['questiontext']);
        self::assertSame('Berapa hasil 2 & 3? Soal ini sangat panjang sekali', $mc['name'], 'nama kosong → 50 karakter pertama teks');
        self::assertTrue($mc['data']['shuffleanswers']);
        self::assertTrue($mc['data']['single'], 'single tidak ada → true');
        self::assertSame('moodle_auto_format', $mc['data']['answers'][0]['format']);
        self::assertSame('Benar', $mc['data']['answers'][0]['feedback']['text']);
        self::assertSame(1.0, $mc['defaultgrade']);
        self::assertSame('html', $tf['questiontextformat'], 'format tidak ada → html');
        self::assertSame([['true', 1.0], ['false', 0.0]], array_map(fn ($a) => [$a['text'], $a['fraction']], $tf['data']['answers']));
        self::assertSame('Spasi di nama', $sa['name']);
        self::assertSame("Baris 1\nBaris 2", $sa['questiontext']);
        self::assertSame('moodle_auto_format', $sa['questiontextformat']);
    }

    public function test_moodle4_export_items_in_order(): void
    {
        $kinds = array_map(fn ($i) => $i['kind'] === 'question' ? $i['question']['qtype'] : $i['kind'], $this->items('moodle4-export.xml'));
        self::assertSame(['category', 'category', 'multichoice', 'category', 'shortanswer', 'numerical', 'cloze', 'category',
            'truefalse', 'matching', 'skipped', 'category', 'essay', 'description'], $kinds);
    }

    /** @return array<string,array{0:string,1:string}> */
    public static function rejected(): array
    {
        return [
            'doctype' => ['doctype.xml', 'DOCTYPE'],
            'billion laughs' => ['billion-laughs.xml', 'DOCTYPE'],
            'root bukan quiz' => ['not-quiz.xml', 'Moodle XML'],
            'rusak' => ['broken.xml', 'baris'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('rejected')]
    public function test_dangerous_or_broken_files_are_rejected(string $file, string $message): void
    {
        try {
            (new MoodleXmlReader())->validate(self::fixture($file));
            self::fail('Harus ditolak');
        } catch (\DomainException $e) {
            self::assertStringContainsString($message, $e->getMessage());
            self::assertStringNotContainsString('root:', $e->getMessage(), 'isi /etc/passwd tidak bocor');
        }
    }

    public function test_reading_large_file_uses_little_memory(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'mxml');
        $h = fopen($path, 'wb');
        fwrite($h, "<?xml version=\"1.0\"?>\n<quiz>\n");
        $q = '<question type="shortanswer"><name><text>Soal %d</text></name><questiontext format="html"><text><![CDATA[<p>%s</p>]]></text></questiontext>'
            . '<answer fraction="100"><text>ok</text></answer></question>' . "\n";
        for ($i = 1; $i <= 3000; $i++) {
            fwrite($h, sprintf($q, $i, str_repeat('teks soal panjang ', 50)));
        }
        fwrite($h, "</quiz>\n");
        fclose($h);
        $reader = new MoodleXmlReader();
        $reader->validate($path);
        gc_collect_cycles();
        $before = memory_get_usage();
        $n = 0;
        $peak = 0;
        foreach ($reader->read($path) as $item) {
            $n++;
            $peak = max($peak, memory_get_usage() - $before);
        }
        unlink($path);
        self::assertSame(3000, $n);
        self::assertLessThan(4 * 1024 * 1024, $peak, 'memori tidak tumbuh seiring jumlah soal');
    }
}
