<?php

namespace Tests\Feature;

use App\Modules\V1\Talents\Presentation\Http\Requests\ParseTalentResumeRequest;
use App\Modules\V1\Website\Presentation\Http\Requests\StoreMarketingPartnerRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;
use ZipArchive;

class FileUploadSecurityTest extends TestCase
{
    public function test_partner_logo_accepts_supported_raster_images(): void
    {
        $validator = Validator::make([
            'logo' => UploadedFile::fake()->image('partner.png', 40, 40),
        ], (new StoreMarketingPartnerRequest)->rules());

        $this->assertFalse($validator->fails());
    }

    public function test_partner_logo_rejects_active_svg_content(): void
    {
        $svg = <<<'SVG'
<svg xmlns="http://www.w3.org/2000/svg" onload="alert(document.domain)">
    <script>alert(document.cookie)</script>
</svg>
SVG;

        $validator = Validator::make([
            'logo' => UploadedFile::fake()->createWithContent('partner.svg', $svg),
        ], (new StoreMarketingPartnerRequest)->rules());

        $this->assertTrue($validator->fails());
        $this->assertArrayHasKey('logo', $validator->errors()->toArray());
    }

    public function test_partner_logo_rejects_svg_content_disguised_as_png(): void
    {
        $validator = Validator::make([
            'logo' => UploadedFile::fake()->createWithContent(
                'partner.png',
                '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>',
            ),
        ], (new StoreMarketingPartnerRequest)->rules());

        $this->assertTrue($validator->fails());
        $this->assertArrayHasKey('logo', $validator->errors()->toArray());
    }

    public function test_partner_logo_rejects_files_larger_than_five_megabytes(): void
    {
        $validator = Validator::make([
            'logo' => UploadedFile::fake()->image('large.png')->size(5121),
        ], (new StoreMarketingPartnerRequest)->rules());

        $this->assertTrue($validator->fails());
        $this->assertArrayHasKey('logo', $validator->errors()->toArray());
    }

    public function test_resume_parser_rejects_non_document_content_disguised_as_pdf(): void
    {
        $validator = Validator::make([
            'cv' => UploadedFile::fake()->createWithContent(
                'resume.pdf',
                "MZ\x90\x00this-is-an-executable-not-a-pdf",
            ),
        ], (new ParseTalentResumeRequest)->rules());

        $this->assertTrue($validator->fails());
        $this->assertArrayHasKey('cv', $validator->errors()->toArray());
    }

    public function test_resume_parser_accepts_a_pdf_with_a_real_pdf_signature(): void
    {
        $validator = Validator::make([
            'cv' => UploadedFile::fake()->createWithContent(
                'resume.pdf',
                "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF",
            ),
        ], (new ParseTalentResumeRequest)->rules());

        $this->assertFalse($validator->fails());
    }

    public function test_resume_parser_accepts_a_real_word_open_xml_container(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'qader-docx-');
        $archive = new ZipArchive;
        $archive->open($path, ZipArchive::OVERWRITE);
        $archive->addFromString('[Content_Types].xml', <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">
    <Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>
    <Default Extension="xml" ContentType="application/xml"/>
    <Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>
</Types>
XML);
        $archive->addFromString('_rels/.rels', <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
    <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>
</Relationships>
XML);
        $archive->addFromString('word/document.xml', <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body/></w:document>
XML);
        $archive->close();

        try {
            $validator = Validator::make([
                'cv' => new UploadedFile(
                    $path,
                    'resume.docx',
                    'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                    null,
                    true,
                ),
            ], (new ParseTalentResumeRequest)->rules());

            $this->assertFalse($validator->fails());
        } finally {
            @unlink($path);
        }
    }

    public function test_resume_parser_rejects_files_larger_than_ten_megabytes(): void
    {
        $validator = Validator::make([
            'cv' => UploadedFile::fake()->create('resume.pdf', 10241, 'application/pdf'),
        ], (new ParseTalentResumeRequest)->rules());

        $this->assertTrue($validator->fails());
        $this->assertArrayHasKey('cv', $validator->errors()->toArray());
    }
}
