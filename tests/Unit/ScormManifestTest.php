<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\Material\Scorm\ScormManifest;
use PHPUnit\Framework\TestCase;
use Tests\Support\FileFixtures as F;

final class ScormManifestTest extends TestCase
{
    protected function tearDown(): void
    {
        F::cleanup();
    }

    public function test_scorm12_manifest_gives_version_and_launch(): void
    {
        self::assertSame(['version' => '1.2', 'base' => '', 'launch' => 'index_lms.html', 'query' => ''], ScormManifest::fromZip(F::scorm('1.2')));
    }

    public function test_scorm2004_detected_from_schemaversion(): void
    {
        self::assertSame('2004', ScormManifest::fromZip(F::scorm('2004'))['version']);
    }

    public function test_manifest_inside_single_top_folder(): void
    {
        $m = ScormManifest::fromZip(F::scorm('1.2', prefix: 'Paket/'));
        self::assertSame('Paket/', $m['base']);
        self::assertSame('Paket/index_lms.html', $m['launch']);
    }

    public function test_first_sco_of_default_organization_is_launched(): void
    {
        $org = '<organization identifier="ORG0"><title>Lain</title><item identifier="X" identifierref="R1"/></organization>'
            . '<organization identifier="ORG1"><title>Utama</title><item identifier="I2" identifierref="R2"/><item identifier="I1" identifierref="R1"/></organization>';
        $res = '<resource identifier="R0" type="webcontent" adlcp:scormtype="asset" href="aset.html"/>'
            . '<resource identifier="R1" type="webcontent" adlcp:scormtype="sco" href="satu.html"/>'
            . '<resource identifier="R2" type="webcontent" adlcp:scormtype="sco" href="dua.html"/>';
        $zip = F::scorm('1.2', manifest: F::scormManifest('1.2', organization: $org, resources: $res));
        self::assertSame('dua.html', ScormManifest::fromZip($zip)['launch']);
    }

    public function test_href_with_query_is_split(): void
    {
        $m = ScormManifest::fromZip(F::scorm('2004', manifest: F::scormManifest('2004', 'player.html?mode=lms')));
        self::assertSame('player.html', $m['launch']);
        self::assertSame('mode=lms', $m['query']);
    }

    public function test_missing_manifest_rejected(): void
    {
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('Paket SCORM harus berisi imsmanifest.xml.');
        ScormManifest::fromZip(F::zip(['index.html' => '<p>']));
    }

    public function test_manifest_without_sco_rejected(): void
    {
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('Paket SCORM tidak berisi SCO yang bisa dimainkan.');
        $res = '<resource identifier="R1" type="webcontent" adlcp:scormtype="asset" href="a.html"/>';
        ScormManifest::fromZip(F::scorm('1.2', manifest: F::scormManifest('1.2', resources: $res)));
    }

    public function test_doctype_rejected(): void
    {
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('File imsmanifest.xml tidak valid.');
        $bad = '<?xml version="1.0"?><!DOCTYPE m [<!ENTITY x "y">]><manifest>&x;</manifest>';
        ScormManifest::fromZip(F::scorm('1.2', manifest: $bad));
    }
}
