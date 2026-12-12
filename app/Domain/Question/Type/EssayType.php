<?php
declare(strict_types=1);

namespace App\Domain\Question\Type;

final class EssayType extends AbstractType
{
    public const FORMATS = ['editor', 'editorfilepicker', 'plain', 'monospaced', 'noinline'];
    protected const DEFAULT_PENALTY = 0.0;

    public function qtype(): string
    {
        return 'essay';
    }

    public function label(): string
    {
        return 'Esai';
    }

    protected function defaultData(): array
    {
        return [
            'responseformat' => 'editor', 'responserequired' => true, 'responsefieldlines' => 15,
            'minwordlimit' => null, 'maxwordlimit' => null, 'attachments' => 0, 'attachmentsrequired' => 0,
            'maxbytes' => 0, 'filetypeslist' => '', 'graderinfo' => self::emptyText(), 'responsetemplate' => self::emptyText(),
        ];
    }

    protected function dataFromForm(array $in): array
    {
        $format = self::str($in, 'responseformat');
        $limit = fn (string $k) => self::str($in, $k) === '' ? null : max(0, (int) $in[$k]);
        return [
            'responseformat' => in_array($format, self::FORMATS, true) ? $format : 'editor',
            'responserequired' => self::bool($in, 'responserequired'),
            'responsefieldlines' => min(40, max(5, (int) ($in['responsefieldlines'] ?? 15))),
            'minwordlimit' => $limit('minwordlimit'),
            'maxwordlimit' => $limit('maxwordlimit'),
            'attachments' => min(3, max(-1, (int) ($in['attachments'] ?? 0))),
            'attachmentsrequired' => max(0, (int) ($in['attachmentsrequired'] ?? 0)),
            'maxbytes' => 0,
            'filetypeslist' => self::str($in, 'filetypeslist'),
            'graderinfo' => self::textField($in, 'graderinfo'),
            'responsetemplate' => self::textField($in, 'responsetemplate'),
        ];
    }

    protected function adjust(array $q): array
    {
        $q['penalty'] = 0.0;
        return $q;
    }

    protected function validateData(array $q): array
    {
        $d = $q['data'];
        if ($d['minwordlimit'] !== null && $d['maxwordlimit'] !== null && $d['minwordlimit'] > $d['maxwordlimit']) {
            return ['maxwordlimit' => 'Batas kata maksimal harus ≥ batas minimal.'];
        }
        return [];
    }
}
