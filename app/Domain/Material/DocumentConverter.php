<?php
declare(strict_types=1);

namespace App\Domain\Material;

/** Konversi dokumen kantor (DOC/DOCX/PPT/PPTX/ODT/ODP) ke PDF untuk pratinjau. */
interface DocumentConverter
{
    public function available(): bool;

    /**
     * @return string path PDF hasil (di dalam $outDir)
     * @throws ConversionTimeout jika melebihi batas waktu (tidak dicoba ulang)
     * @throws \RuntimeException jika gagal
     */
    public function convert(string $inputPath, string $outDir): string;
}
