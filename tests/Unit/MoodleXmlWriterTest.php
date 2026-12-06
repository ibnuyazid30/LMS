<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\Question\Moodle\MoodleXmlReader;
use App\Domain\Question\Moodle\MoodleXmlWriter;
use App\Domain\Question\QuestionTypes;
use PHPUnit\Framework\TestCase;

final class MoodleXmlWriterTest extends TestCase
{
    /** @var list<string> */
    private array $tmp = [];

    protected function tearDown(): void
    {
        foreach ($this->tmp as $f) {
            @unlink($f);
        }
    }

    /** @return list<array> item tanpa 'skipped' dan tanpa nomor urut */
    private function read(string $path): array
    {
        $reader = new MoodleXmlReader();
        $reader->validate($path);
        $out = [];
        foreach ($reader->read($path) as $item) {
            if ($item['kind'] !== 'skipped') {
                unset($item['index']);
                $out[] = $item;
            }
        }
        return $out;
    }

    /** @param list<array> $items */
    private function write(array $items): string
    {
        $path = tempnam(sys_get_temp_dir(), 'mxw');
        $this->tmp[] = $path;
        $h = fopen($path, 'wb');
        $w = new MoodleXmlWriter($h);
        foreach ($items as $item) {
            $item['kind'] === 'category'
                ? $w->category($item['path'], $item['info'], $item['infoformat'], $item['idnumber'])
                : $w->question($item['question']);
        }
        $w->finish();
        fclose($h);
        return $path;
    }

    /** @return list<array{0:string}> */
    public static function fixtures(): array
    {
        return array_map(fn ($f) => [$f], ['multichoice.xml', 'truefalse.xml', 'shortanswer.xml', 'numerical.xml', 'matching.xml',
            'essay.xml', 'description.xml', 'cloze.xml', 'categories.xml', 'images.xml', 'legacy.xml', 'moodle4-export.xml', 'unsupported.xml']);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('fixtures')]
    public function test_round_trip_is_identical(string $fixture): void
    {
        $first = $this->read(MoodleXmlReaderTest::fixture($fixture));
        self::assertNotEmpty($first);
        $second = $this->read($this->write($first));
        self::assertSame($first, $second);
        $third = $this->read($this->write($second));
        self::assertSame($second, $third, 'stabil pada putaran kedua');
    }

    public function test_cdata_terminator_and_control_chars_survive(): void
    {
        $q = QuestionTypes::get('description')->defaults();
        $q['name'] = 'Tes ]]> nama';
        $q['questiontext'] = '<p>a ]]> b ]]]]> c</p>';
        $q['data'] = ['hints' => [], 'tags' => []];
        $items = $this->read($this->write([['kind' => 'question', 'question' => $q]]));
        self::assertSame('<p>a ]]> b ]]]]> c</p>', $items[0]['question']['questiontext']);
        self::assertSame('Tes ]]> nama', $items[0]['question']['name']);

        $q['questiontext'] = "ada\x01kontrol\x0Bkarakter";
        $items = $this->read($this->write([['kind' => 'question', 'question' => $q]]));
        self::assertSame('adakontrolkarakter', $items[0]['question']['questiontext'], 'karakter terlarang XML dibuang');
    }

    public function test_output_format_matches_moodle(): void
    {
        $xml = (string) file_get_contents($this->write($this->read(MoodleXmlReaderTest::fixture('multichoice.xml'))));
        self::assertStringContainsString('fraction="33.33333"', $xml);
        self::assertStringContainsString('fraction="-50"', $xml);
        self::assertStringContainsString('fraction="100"', $xml);
        self::assertStringContainsString('<defaultgrade>2.0000000</defaultgrade>', $xml);
        self::assertStringContainsString('<text><![CDATA[<p>Ibu kota Indonesia?</p>]]></text>', $xml);
        $cats = (string) file_get_contents($this->write($this->read(MoodleXmlReaderTest::fixture('categories.xml'))));
        self::assertStringContainsString('<text>$course$/top/Bab 1/Sub//A</text>', $cats);
        $cloze = (string) file_get_contents($this->write($this->read(MoodleXmlReaderTest::fixture('cloze.xml'))));
        self::assertStringContainsString('{2:NUMERICAL:=3.14:0.01}', $cloze);
        self::assertStringContainsString('{1:SHORTANSWER_C:=A\}B\~C}', $cloze);
    }
}
