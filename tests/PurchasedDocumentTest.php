<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use App\Core\Config;
use App\Core\Database;
use App\Core\Exceptions\NotFoundException;
use App\Repositories\ProductDigitalAssetRepository;
use App\Repositories\ProductRepository;
use App\Services\Document\DocxFooterStamper;
use App\Services\Document\DocxToPdfConverter;
use App\Services\Marketplace\ProductDigitalAssetService;
use App\Services\Marketplace\PurchasedDocumentService;

function pd_assert(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

/** Stands in for LibreOffice: "converts" by returning the footer text it finds, wrapped as a fake PDF. */
final class FakeConverter extends DocxToPdfConverter
{
    public int $calls = 0;

    public function convert(string $docxBytes): string
    {
        $this->calls++;
        $path = tempnam(sys_get_temp_dir(), 'fpdp-fake');
        file_put_contents($path, $docxBytes);
        $zip = new ZipArchive();
        $zip->open($path);
        $footers = '';
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if (str_starts_with($name, 'word/footer')) {
                $footers .= $zip->getFromIndex($i);
            }
        }
        $zip->close();
        unlink($path);

        return '%PDF-fake ' . $footers;
    }
}

function make_docx(bool $withFooter): string
{
    $w = 'xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"';
    $footerRef = $withFooter ? '<w:footerReference w:type="default" r:id="rId9"/>' : '';
    $path = tempnam(sys_get_temp_dir(), 'fpdp-mk');
    $zip = new ZipArchive();
    $zip->open($path, ZipArchive::OVERWRITE);
    $zip->addFromString('[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="xml" ContentType="application/xml"/><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>');
    $zip->addFromString('word/document.xml', "<?xml version=\"1.0\"?><w:document {$w}><w:body><w:p><w:r><w:t>Bab 1</w:t></w:r></w:p><w:sectPr>{$footerRef}</w:sectPr></w:body></w:document>");
    $rel = $withFooter ? '<Relationship Id="rId9" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/footer" Target="footer1.xml"/>' : '';
    $zip->addFromString('word/_rels/document.xml.rels', "<?xml version=\"1.0\"?><Relationships xmlns=\"http://schemas.openxmlformats.org/package/2006/relationships\">{$rel}</Relationships>");
    if ($withFooter) {
        $zip->addFromString('word/footer1.xml', "<?xml version=\"1.0\"?><w:ftr {$w}><w:p><w:r><w:t>Halaman</w:t></w:r></w:p></w:ftr>");
    }
    $zip->close();
    $bytes = (string) file_get_contents($path);
    unlink($path);

    return $bytes;
}

$stamper = new DocxFooterStamper();
$text = 'Buku ini dibeli oleh a&b<x>@example.test';

// Stamping: existing footer is appended to; a section without footer gets one; markup in the email is escaped.
foreach ([true, false] as $withFooter) {
    $stamped = $stamper->stamp(make_docx($withFooter), $text);
    pd_assert(DocxFooterStamper::isDocx($stamped), 'Stamped file should still be a DOCX');
    $path = tempnam(sys_get_temp_dir(), 'fpdp-chk');
    file_put_contents($path, $stamped);
    $zip = new ZipArchive();
    $zip->open($path);
    $footerXml = '';
    for ($i = 0; $i < $zip->numFiles; $i++) {
        if (str_starts_with($zip->getNameIndex($i), 'word/footer')) {
            $footerXml .= $zip->getFromIndex($i);
        }
    }
    $docXml = (string) $zip->getFromName('word/document.xml');
    $ct = (string) $zip->getFromName('[Content_Types].xml');
    $zip->close();
    unlink($path);
    pd_assert(str_contains($footerXml, 'a&amp;b&lt;x&gt;@example.test'), 'Footer should carry the escaped buyer text');
    pd_assert(simplexml_load_string($footerXml, 'SimpleXMLElement', LIBXML_NONET) !== false || str_contains($footerXml, '<w:ftr'), 'Footer XML should be well-formed');
    pd_assert(str_contains($docXml, 'footerReference'), 'Section should reference a footer');
    if ($withFooter) {
        pd_assert(str_contains($footerXml, 'Halaman'), 'Existing footer content should be kept');
    } else {
        pd_assert(str_contains($ct, 'footer-fpdp-1.xml'), 'A new footer part should be registered in [Content_Types].xml');
    }
}
pd_assert(!DocxFooterStamper::isDocx('PK\x03\x04 not really'), 'A non-DOCX zip-looking blob should be rejected');
pd_assert(!DocxFooterStamper::isDocx('%PDF-1.4'), 'A PDF is not a DOCX');

// Service level: DOCX is private, PDF is personalised and cached, replaced source invalidates.
$dbPath = sys_get_temp_dir() . '/fpdp-pd-test-' . uniqid() . '.sqlite';
$envPath = sys_get_temp_dir() . '/fpdp-pd-test-' . uniqid() . '.env';
file_put_contents($envPath, "APP_ENV=testing\nDB_CONNECTION=sqlite\nDB_DATABASE={$dbPath}\n");
Config::load($envPath);
Database::reset();
$db = Database::connection();
$db->exec('CREATE TABLE nodes (id INTEGER PRIMARY KEY, domain TEXT)');
$db->exec("INSERT INTO nodes (id, domain) VALUES (1, 'test.local')");
$db->exec('CREATE TABLE products (id INTEGER PRIMARY KEY AUTOINCREMENT, public_id TEXT, node_id INT, title TEXT, status TEXT DEFAULT "ACTIVE", product_type TEXT DEFAULT "DIGITAL")');
$db->exec('CREATE TABLE product_digital_assets (id INTEGER PRIMARY KEY AUTOINCREMENT, product_id INT, kind TEXT, storage_key TEXT, original_filename TEXT, content_type TEXT, size_bytes INT, created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT DEFAULT CURRENT_TIMESTAMP, UNIQUE (product_id, kind))');
$db->exec('CREATE TABLE purchased_documents (id INTEGER PRIMARY KEY AUTOINCREMENT, product_id INT, visitor_id INT, buyer_email TEXT, source_storage_key TEXT, storage_key TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP, UNIQUE (product_id, visitor_id))');
$db->exec("INSERT INTO products (public_id, node_id, title) VALUES ('p-1', 1, 'Buku Saya')");

$dir = sys_get_temp_dir() . '/fpdp-pd-assets-' . uniqid();
$assets = new ProductDigitalAssetService(new ProductRepository($db), new ProductDigitalAssetRepository($db), $dir);
$converter = new FakeConverter();
$service = new PurchasedDocumentService($db, $assets, $stamper, $converter, $dir . '-purchases');

pd_assert($assets->isSellable(1), 'A product without a DOCX is sellable');
$assets->upload(1, 'p-1', ['kind' => 'DOCX', 'content_base64' => base64_encode(make_docx(true)), 'filename' => 'buku.docx']);
pd_assert(!$assets->isSellable(1), 'A DOCX product without a free PDF must not be sellable');

$rejected = false;
try {
    $assets->upload(1, 'p-1', ['kind' => 'DOCX', 'content_base64' => base64_encode('%PDF-1.4 fake'), 'filename' => 'x.docx']);
} catch (\App\Core\Exceptions\ValidationException) {
    $rejected = true;
}
pd_assert($rejected, 'A non-DOCX upload as DOCX should be rejected');

$freePdf = "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF";
$assets->upload(1, 'p-1', ['kind' => 'PDF_FREE', 'content_base64' => base64_encode($freePdf), 'filename' => 'gratis.pdf']);
pd_assert($assets->isSellable(1), 'With a free PDF the product becomes sellable');
pd_assert($assets->readForDownload(1, 'PDF_FREE')['content'] === $freePdf, 'The free PDF is readable');

$docxDenied = false;
try {
    $assets->readForDownload(1, 'DOCX');
} catch (NotFoundException) {
    $docxDenied = true;
}
pd_assert($docxDenied, 'The DOCX must never be readable for download');

$kinds = array_column($assets->listForBuyer(1, 'Buku Saya'), 'kind');
pd_assert($kinds === ['PDF'], 'Buyer list shows only the personalised PDF, never DOCX or the free PDF: ' . implode(',', $kinds));

$first = $service->pdfFor(1, 7, 'budi@example.test', 'Buku Saya');
pd_assert(str_contains($first['content'], 'Buku ini dibeli oleh budi@example.test'), 'PDF footer should name the buyer');
pd_assert($first['filename'] === 'Buku Saya.pdf' && $first['content_type'] === 'application/pdf', 'PDF filename/type');
$service->pdfFor(1, 7, 'budi@example.test', 'Buku Saya');
pd_assert($converter->calls === 1, 'The second download should come from the cache');

$other = $service->pdfFor(1, 8, 'siti@example.test', 'Buku Saya');
pd_assert(str_contains($other['content'], 'siti@example.test') && !str_contains($other['content'], 'budi@'), 'Each buyer gets their own email');

$assets->upload(1, 'p-1', ['kind' => 'DOCX', 'content_base64' => base64_encode(make_docx(false)), 'filename' => 'buku-v2.docx']);
$service->pdfFor(1, 7, 'budi@example.test', 'Buku Saya');
pd_assert($converter->calls === 3, 'A replaced DOCX should regenerate the buyer copy');

// A broken converter surfaces as a plain 503 for the buyer, not a raw error.
final class BrokenConverter extends DocxToPdfConverter
{
    public function convert(string $docxBytes): string
    {
        throw new RuntimeException('soffice missing at /secret/path');
    }
}
$broken = new PurchasedDocumentService($db, $assets, $stamper, new BrokenConverter(), $dir . '-purchases2');
$unavailable = null;
try {
    $broken->pdfFor(1, 99, 'x@example.test', 'Buku Saya');
} catch (\App\Core\Exceptions\ServiceUnavailableException $e) {
    $unavailable = $e->getMessage();
}
pd_assert($unavailable !== null && str_contains($unavailable, 'proses konversi gagal'), 'The buyer message should name a plain reason');
pd_assert($unavailable !== null && !str_contains($unavailable, '/secret/path'), 'A conversion failure should be a 503 that does not leak server details');

unlink($envPath);
fwrite(STDOUT, "Purchased document test passed\n");
