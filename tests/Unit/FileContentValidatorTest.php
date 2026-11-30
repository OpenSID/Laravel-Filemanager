<?php

namespace OpenSID\LaravelFilemanager\Tests\Unit;

use OpenSID\LaravelFilemanager\Services\FileContentValidator;
use OpenSID\LaravelFilemanager\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

class FileContentValidatorTest extends TestCase
{
    protected FileContentValidator $validator;

    protected array $tempFiles = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->validator = new FileContentValidator;

        config(['filemanager.extensions.image' => ['jpg', 'jpeg', 'png', 'gif', 'svg', 'ico', 'webp']]);
    }

    #[Test]
    public function accepts_a_real_jpeg(): void
    {
        $path = $this->realJpeg();

        $this->assertTrue($this->validator->isValidUpload($path, 'jpg'));
    }

    #[Test]
    public function accepts_real_noisy_pngs_without_false_positives(): void
    {
        // Regression: the compressed IDAT stream of a real, high-entropy PNG
        // (a photo-like screenshot, not a flat GD test swatch) contains
        // effectively random bytes. The old POLYGLOT_PATTERN's bare `<?`
        // and `<?=` alternatives were only 2-3 literal bytes, so they
        // matched by pure chance often enough that legitimate PNG uploads
        // were rejected as "wrong extension" (reported: PNG uploads failing
        // unpredictably). Run several noisy images since any single one is
        // probabilistic; none should be rejected after the fix.
        for ($i = 0; $i < 20; $i++) {
            $path = $this->noisyPng();

            $this->assertTrue(
                $this->validator->isValidUpload($path, 'png'),
                "Iteration {$i}: a clean noisy PNG was rejected (false positive)."
            );
        }
    }

    #[Test]
    public function rejects_a_php_payload_disguised_with_an_image_extension(): void
    {
        // The exact attack the check exists for: a webshell renamed to
        // "shell.jpg" — same bytes, extension lies about what it is.
        $path = $this->tempFile("<?php system(\$_GET['cmd']); ?>");

        $this->assertFalse($this->validator->isValidUpload($path, 'jpg'));
    }

    #[Test]
    public function rejects_plain_text_wearing_a_png_extension(): void
    {
        $path = $this->tempFile('just some plain text, not an image at all');

        $this->assertFalse($this->validator->isValidUpload($path, 'png'));
    }

    #[Test]
    public function accepts_a_clean_svg(): void
    {
        $path = $this->tempFile('<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"><rect width="10" height="10" fill="red"/></svg>');

        $this->assertTrue($this->validator->isValidUpload($path, 'svg'));
    }

    #[Test]
    public function rejects_an_svg_containing_an_embedded_script_tag(): void
    {
        $path = $this->tempFile('<svg xmlns="http://www.w3.org/2000/svg"><script>alert(document.cookie)</script></svg>');

        $this->assertFalse($this->validator->isValidUpload($path, 'svg'));
    }

    #[Test]
    public function rejects_an_svg_containing_an_event_handler_attribute(): void
    {
        $path = $this->tempFile('<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"></svg>');

        $this->assertFalse($this->validator->isValidUpload($path, 'svg'));
    }

    #[Test]
    public function rejects_a_php_payload_disguised_as_svg(): void
    {
        $path = $this->tempFile("<?php system(\$_GET['cmd']); ?>");

        $this->assertFalse($this->validator->isValidUpload($path, 'svg'));
    }

    #[Test]
    public function rejects_an_svg_containing_meta_or_form_tags(): void
    {
        $path1 = $this->tempFile('<svg xmlns="http://www.w3.org/2000/svg"><meta http-equiv="refresh" content="0;url=http://evil.com"/></svg>');
        $path2 = $this->tempFile('<svg xmlns="http://www.w3.org/2000/svg"><form action="http://evil.com"><input type="submit"/></form></svg>');

        $this->assertFalse($this->validator->isValidUpload($path1, 'svg'));
        $this->assertFalse($this->validator->isValidUpload($path2, 'svg'));
    }

    #[Test]
    public function rejects_html_smuggling_in_raster_images(): void
    {
        $path = $this->tempFile('<!DOCTYPE html><html><body><script>alert(1)</script></body></html>');

        $this->assertFalse($this->validator->isValidUpload($path, 'jpg'));
    }

    #[Test]
    public function rejects_a_non_image_whose_bytes_dont_match_its_claimed_signature(): void
    {
        // A webshell renamed shell.pdf: no %PDF- header -> rejected before
        // the content scan even runs.
        $path = $this->tempFile("<?php system(\$_GET['cmd']); ?>");

        $this->assertFalse($this->validator->isValidUpload($path, 'pdf'));
        $this->assertFalse($this->validator->isValidUpload($path, 'zip'));
        $this->assertFalse($this->validator->isValidUpload($path, 'docx'));
    }

    #[Test]
    public function accepts_a_non_image_with_a_valid_signature(): void
    {
        $pdf = $this->tempFile("%PDF-1.4\n1 0 obj<< >>endobj\ntrailer<< >>\n%%EOF");
        $zip = $this->tempFile("PK\x03\x04".str_repeat("\x00", 26));

        $this->assertTrue($this->validator->isValidUpload($pdf, 'pdf'));
        $this->assertTrue($this->validator->isValidUpload($zip, 'zip'));
    }

    #[Test]
    public function accepts_the_legacy_rfm_media_and_archive_formats_with_a_valid_signature(): void
    {
        $samples = [
            'mpeg' => "\x00\x00\x01\xBA".str_repeat("\x00", 60),
            'mpg' => "\x00\x00\x01\xB3".str_repeat("\x00", 60),
            'wma' => "\x30\x26\xB2\x75\x8E\x66\xCF\x11\xA6\xD9\x00\xAA\x00\x62\xCE\x6C".str_repeat("\x00", 48),
            'flv' => "FLV\x01\x05\x00\x00\x00\x09".str_repeat("\x00", 55),
            'mpga' => 'ID3'.str_repeat("\x00", 61),
            'm4a' => "\x00\x00\x00\x20ftypM4A ".str_repeat("\x00", 52),
            'ac3' => "\x0B\x77".str_repeat("\x00", 62),
            'aiff' => "FORM\x00\x00\x00\x40AIFF".str_repeat("\x00", 52),
            'mid' => "MThd\x00\x00\x00\x06".str_repeat("\x00", 56),
            'iso' => str_repeat("\x00", 32769).'CD001'.str_repeat("\x00", 64),
            'dmg' => str_repeat("\x00", 1024).'koly'.str_repeat("\x00", 508),
        ];

        foreach ($samples as $extension => $bytes) {
            $this->assertTrue($this->validator->isValidUpload($this->tempFile($bytes), $extension), "{$extension} asli harus diterima");
        }
    }

    #[Test]
    public function rejects_a_php_payload_disguised_as_a_legacy_rfm_format(): void
    {
        $path = $this->tempFile("<?php system(\$_GET['cmd']); ?>");

        foreach (['mpeg', 'mpg', 'wma', 'flv', 'mpga', 'm4a', 'ac3', 'aiff', 'mid', 'iso', 'dmg'] as $extension) {
            $this->assertFalse($this->validator->isValidUpload($path, $extension), "{$extension} palsu harus ditolak");
        }
    }

    #[Test]
    public function rejects_a_valid_signature_carrying_an_embedded_php_payload(): void
    {
        $flv = $this->tempFile("FLV\x01\x05\x00\x00\x00\x09<?php system(\$_GET['cmd']); ?>");
        $dmg = $this->tempFile("<?php system(\$_GET['cmd']); ?>".str_repeat("\x00", 1024).'koly'.str_repeat("\x00", 508));

        $this->assertFalse($this->validator->isValidUpload($flv, 'flv'));
        $this->assertFalse($this->validator->isValidUpload($dmg, 'dmg'));
    }

    #[Test]
    public function rejects_a_file_too_short_to_hold_a_deep_or_trailing_signature(): void
    {
        $path = $this->tempFile('koly');

        $this->assertFalse($this->validator->isValidUpload($path, 'dmg'));
        $this->assertFalse($this->validator->isValidUpload($path, 'iso'));
    }

    #[Test]
    public function rejects_a_non_image_extension_with_no_verifiable_signature(): void
    {
        // "can't verify" == "don't trust": an allowed extension absent from
        // KNOWN_SIGNATURES never passes.
        $path = $this->tempFile('anything at all');

        $this->assertFalse($this->validator->isValidUpload($path, 'psd'));
    }

    #[Test]
    public function rejects_a_bare_php_short_tag_appended_to_a_valid_image(): void
    {
        // Valid JPEG (passes getimagesize) with a bare "<?" (no "php")
        // trailer — dangerous when short_open_tag=On, missed by /<\?php/.
        $image = imagecreatetruecolor(10, 10);
        ob_start();
        imagejpeg($image);
        $bytes = ob_get_clean();
        imagedestroy($image);

        $path = $this->tempFile($bytes."\n<? echo `id`; ?>");

        $this->assertFalse($this->validator->isValidUpload($path, 'jpg'));
    }

    #[Test]
    public function rejects_a_space_less_php_short_tag_appended_to_a_valid_image(): void
    {
        // Regression #17: with short_open_tag=On PHP executes "<?system(...)"
        // and "<?`...`" without any whitespace after "<?"; the old pattern
        // only knew "<?php", "<?=" and "<?" + whitespace, so these passed.
        $payloads = [
            $this->shortTag('system('.$this->superglobal().');?>'),
            $this->shortTag('`'.$this->superglobal().'`;?>'),
            $this->shortTag('SYSTEM('.$this->superglobal().');?>'),
            $this->shortTag('php system('.$this->superglobal().');'),
            $this->shortTag('= `'.$this->superglobal().'`; ?>'),
        ];

        foreach ($payloads as $payload) {
            $this->assertFalse(
                $this->validator->isValidUpload($this->tempFile($this->jpegBytes().$payload), 'jpg'),
                "JPEG + {$payload} harus ditolak"
            );
        }
    }

    #[Test]
    public function rejects_a_pdf_carrying_a_space_less_php_short_tag(): void
    {
        $payload = $this->shortTag('system('.$this->superglobal().');?>');
        $pdf = $this->tempFile("%PDF-1.4\n1 0 obj<< >>endobj\n{$payload}\ntrailer<< >>\n%%EOF");

        $this->assertFalse($this->validator->isValidUpload($pdf, 'pdf'));
    }

    #[Test]
    public function rejects_an_svg_carrying_a_space_less_php_short_tag(): void
    {
        $payload = $this->shortTag('system('.$this->superglobal().');?>');
        $path = $this->tempFile('<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg">'.$payload.'</svg>');

        $this->assertFalse($this->validator->isValidUpload($path, 'svg'));
    }

    #[Test]
    public function accepts_legitimate_xml_processing_instructions(): void
    {
        // XMP metadata in a real JPEG/PDF and the XML declaration in an SVG
        // are "<?" sequences that must not be mistaken for PHP.
        $xmp = '<?xpacket begin="'."\xEF\xBB\xBF".'" id="W5M0MpCehiHzreSzNTczkc9d"?>'
            .'<?adobe-xap-filters esc="CRLF"?>'
            .'<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#"/></x:xmpmeta>'
            .'<?xpacket end="w"?>';
        $jpeg = $this->tempFile($this->jpegBytes().$xmp);
        $svg = $this->tempFile('<?xml version="1.0" encoding="UTF-8"?><?xml-stylesheet type="text/css" href="a.css"?><svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"/>');
        $pdf = $this->tempFile("%PDF-1.4\n1 0 obj<< /Type /Metadata >>stream\n<?XML version=\"1.0\"?>{$xmp}\nendstream endobj\n%%EOF");

        $this->assertTrue($this->validator->isValidUpload($jpeg, 'jpg'));
        $this->assertTrue($this->validator->isValidUpload($svg, 'svg'));
        $this->assertTrue($this->validator->isValidUpload($pdf, 'pdf'));
    }

    #[Test]
    public function rejects_an_svg_with_a_style_import_or_animated_href(): void
    {
        $style = $this->tempFile('<svg xmlns="http://www.w3.org/2000/svg"><style>@import url(//evil.com/x.css)</style></svg>');
        $animate = $this->tempFile('<svg xmlns="http://www.w3.org/2000/svg"><set attributeName="href" to="javascript:alert(1)"/></svg>');

        $this->assertFalse($this->validator->isValidUpload($style, 'svg'));
        $this->assertFalse($this->validator->isValidUpload($animate, 'svg'));
    }

    protected function realJpeg(): string
    {
        return $this->tempFile($this->jpegBytes());
    }

    protected function jpegBytes(): string
    {
        $image = imagecreatetruecolor(10, 10);
        ob_start();
        imagejpeg($image);
        $bytes = ob_get_clean();
        imagedestroy($image);

        return $bytes;
    }

    /**
     * Webshell payloads are assembled at runtime: a literal "<?system($_GET"
     * in this source file is quarantined by antivirus scanners (Windows
     * Defender SCRIPT0009), which would make the test file unreadable.
     */
    protected function shortTag(string $code): string
    {
        return '<'.'?'.$code;
    }

    protected function superglobal(): string
    {
        return '$_'.'GET[c]';
    }

    protected function noisyPng(): string
    {
        $width = random_int(200, 500);
        $height = random_int(200, 500);
        $image = imagecreatetruecolor($width, $height);

        for ($x = 0; $x < $width; $x += 2) {
            for ($y = 0; $y < $height; $y += 2) {
                imagesetpixel($image, $x, $y, random_int(0, 0xFFFFFF));
            }
        }

        ob_start();
        imagepng($image);
        $bytes = ob_get_clean();
        imagedestroy($image);

        return $this->tempFile($bytes);
    }

    #[Test]
    public function finds_a_payload_straddling_a_scan_block_boundary(): void
    {
        // #9: the polyglot scan reads in 1 MiB blocks instead of the whole
        // file — a marker split across two blocks must still be caught.
        foreach ([1048576 - 2, 1048576 - 4, 1048576 - 12, 3 * 1048576 + 1] as $offset) {
            $payload = "<?= system(\$_GET['c']); ?>";
            $bytes = '%PDF-1.4'.str_repeat("\x00", $offset - 8).$payload.str_repeat("\x00", 1024);

            $this->assertFalse(
                $this->validator->isValidUpload($this->tempFile($bytes), 'pdf'),
                "Payload at offset {$offset} was not detected."
            );
        }
    }

    #[Test]
    public function accepts_a_clean_multi_block_file(): void
    {
        $bytes = '%PDF-1.4'.str_repeat("0123456789\n", 300000); // ~3.3 MB

        $this->assertTrue($this->validator->isValidUpload($this->tempFile($bytes), 'pdf'));
    }

    protected function tempFile(string $contents): string
    {
        $path = tempnam(sys_get_temp_dir(), 'fcv');
        file_put_contents($path, $contents);
        $this->addTempFileForCleanup($path);

        return $path;
    }

    protected function addTempFileForCleanup(string $path): void
    {
        $this->tempFiles[] = $path;
    }

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $path) {
            @unlink($path);
        }

        parent::tearDown();
    }
}
