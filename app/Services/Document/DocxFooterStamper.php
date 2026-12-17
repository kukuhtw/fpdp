<?php

declare(strict_types=1);

namespace App\Services\Document;

use DOMDocument;
use DOMElement;
use DOMXPath;
use RuntimeException;
use ZipArchive;

/**
 * Adds one line of text to the footer of every page of a .docx, in pure PHP
 * (ZipArchive + DOM), so the PDF converted from it carries the line. Existing
 * footers are appended to; sections without a footer get a new one.
 */
final class DocxFooterStamper
{
    private const NS_W = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
    private const NS_R = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    private const NS_REL = 'http://schemas.openxmlformats.org/package/2006/relationships';
    private const NS_CT = 'http://schemas.openxmlformats.org/package/2006/content-types';
    private const REL_FOOTER = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/footer';
    private const CT_FOOTER = 'application/vnd.openxmlformats-officedocument.wordprocessingml.footer+xml';

    /** True when the bytes are a zip holding word/document.xml. */
    public static function isDocx(string $bytes): bool
    {
        if (!str_starts_with($bytes, "PK\x03\x04") || !class_exists(ZipArchive::class)) {
            return false;
        }
        $path = tempnam(sys_get_temp_dir(), 'fpdp-docx');
        if ($path === false) {
            return false;
        }
        try {
            file_put_contents($path, $bytes);
            $zip = new ZipArchive();
            if ($zip->open($path) !== true) {
                return false;
            }
            $ok = $zip->locateName('word/document.xml') !== false && $zip->locateName('[Content_Types].xml') !== false;
            $zip->close();

            return $ok;
        } finally {
            @unlink($path);
        }
    }

    public function stamp(string $docxBytes, string $text): string
    {
        if (!class_exists(ZipArchive::class)) {
            throw new RuntimeException('The PHP zip extension is required to watermark DOCX files.');
        }
        $path = tempnam(sys_get_temp_dir(), 'fpdp-docx');
        if ($path === false || file_put_contents($path, $docxBytes) === false) {
            throw new RuntimeException('Unable to create a temporary DOCX file.');
        }

        try {
            $zip = new ZipArchive();
            if ($zip->open($path) !== true) {
                throw new RuntimeException('The DOCX file could not be opened.');
            }

            $document = $this->loadPart($zip, 'word/document.xml');
            $rels = $this->loadPart($zip, 'word/_rels/document.xml.rels');
            $types = $this->loadPart($zip, '[Content_Types].xml');
            $evenOdd = false;
            if ($zip->locateName('word/settings.xml') !== false) {
                $settings = $this->loadPart($zip, 'word/settings.xml');
                $evenOdd = $this->withW($settings)->query('//w:evenAndOddHeaders')->length > 0;
            }

            $xp = $this->withW($document);
            $relXp = new DOMXPath($rels);
            $relXp->registerNamespace('r', self::NS_REL);

            $stamped = [];
            $running = [];
            $newParts = [];
            $sections = $xp->query('//w:body/w:sectPr | //w:body//w:pPr/w:sectPr[not(ancestor::w:pPrChange)]');
            if ($sections === false || $sections->length === 0) {
                throw new RuntimeException('The DOCX has no page section to stamp.');
            }

            foreach ($sections as $sect) {
                /** @var DOMElement $sect */
                $needed = ['default'];
                if ($xp->query('w:titlePg', $sect)->length > 0) {
                    $needed[] = 'first';
                }
                if ($evenOdd) {
                    $needed[] = 'even';
                }

                $present = [];
                foreach ($xp->query('w:footerReference', $sect) as $ref) {
                    /** @var DOMElement $ref */
                    $type = $ref->getAttributeNS(self::NS_W, 'type') ?: 'default';
                    $present[$type] = true;
                    $running[$type] = true;
                    $target = $this->resolveTarget($relXp, $ref->getAttributeNS(self::NS_R, 'id'));
                    if ($target !== null && !isset($stamped[$target])) {
                        $stamped[$target] = true;
                        $this->stampPart($zip, $target, $text);
                    }
                }

                foreach ($needed as $type) {
                    if (isset($present[$type]) || isset($running[$type])) {
                        continue;
                    }
                    $index = count($newParts) + 1;
                    $partName = 'word/footer-fpdp-' . $index . '.xml';
                    $relId = 'rIdFpdpFooter' . $index;
                    $newParts[] = $partName;
                    $running[$type] = true;

                    $zip->addFromString($partName, $this->footerXml($text));

                    $rel = $rels->createElementNS(self::NS_REL, 'Relationship');
                    $rel->setAttribute('Id', $relId);
                    $rel->setAttribute('Type', self::REL_FOOTER);
                    $rel->setAttribute('Target', basename($partName));
                    $rels->documentElement->appendChild($rel);

                    $override = $types->createElementNS(self::NS_CT, 'Override');
                    $override->setAttribute('PartName', '/' . $partName);
                    $override->setAttribute('ContentType', self::CT_FOOTER);
                    $types->documentElement->appendChild($override);

                    $ref = $document->createElementNS(self::NS_W, 'w:footerReference');
                    $ref->setAttributeNS(self::NS_W, 'w:type', $type);
                    $ref->setAttributeNS(self::NS_R, 'r:id', $relId);
                    $sect->insertBefore($ref, $sect->firstChild);
                }
            }

            $zip->addFromString('word/document.xml', (string) $document->saveXML());
            $zip->addFromString('word/_rels/document.xml.rels', (string) $rels->saveXML());
            $zip->addFromString('[Content_Types].xml', (string) $types->saveXML());
            $zip->close();

            $result = file_get_contents($path);
            if ($result === false) {
                throw new RuntimeException('Unable to read the stamped DOCX.');
            }

            return $result;
        } finally {
            @unlink($path);
        }
    }

    private function withW(DOMDocument $document): DOMXPath
    {
        $xp = new DOMXPath($document);
        $xp->registerNamespace('w', self::NS_W);

        return $xp;
    }

    private function loadPart(ZipArchive $zip, string $name): DOMDocument
    {
        $xml = $zip->getFromName($name);
        if ($xml === false) {
            throw new RuntimeException("The DOCX is missing {$name}.");
        }
        $document = new DOMDocument();
        $document->preserveWhiteSpace = true;
        // LIBXML_NONET: never fetch anything while parsing an uploaded file.
        if (!$document->loadXML($xml, LIBXML_NONET)) {
            throw new RuntimeException("The DOCX part {$name} is not valid XML.");
        }

        return $document;
    }

    private function resolveTarget(DOMXPath $relXp, string $id): ?string
    {
        if ($id === '') {
            return null;
        }
        foreach ($relXp->query('//r:Relationship') as $rel) {
            /** @var DOMElement $rel */
            if ($rel->getAttribute('Id') === $id) {
                $target = $rel->getAttribute('Target');

                return str_starts_with($target, '/') ? ltrim($target, '/') : 'word/' . $target;
            }
        }

        return null;
    }

    private function stampPart(ZipArchive $zip, string $name, string $text): void
    {
        $footer = $this->loadPart($zip, $name);
        $paragraph = $this->paragraph($footer, $text);
        $footer->documentElement->appendChild($paragraph);
        $zip->addFromString($name, (string) $footer->saveXML());
    }

    private function paragraph(DOMDocument $document, string $text): DOMElement
    {
        $p = $document->createElementNS(self::NS_W, 'w:p');
        $pPr = $document->createElementNS(self::NS_W, 'w:pPr');
        $jc = $document->createElementNS(self::NS_W, 'w:jc');
        $jc->setAttributeNS(self::NS_W, 'w:val', 'center');
        $pPr->appendChild($jc);
        $p->appendChild($pPr);

        $r = $document->createElementNS(self::NS_W, 'w:r');
        $rPr = $document->createElementNS(self::NS_W, 'w:rPr');
        $color = $document->createElementNS(self::NS_W, 'w:color');
        $color->setAttributeNS(self::NS_W, 'w:val', '666666');
        $size = $document->createElementNS(self::NS_W, 'w:sz');
        $size->setAttributeNS(self::NS_W, 'w:val', '16');
        $rPr->appendChild($color);
        $rPr->appendChild($size);
        $r->appendChild($rPr);

        $t = $document->createElementNS(self::NS_W, 'w:t');
        $t->setAttributeNS('http://www.w3.org/XML/1998/namespace', 'xml:space', 'preserve');
        // createTextNode escapes &, <, > — the buyer's email can't inject markup.
        $t->appendChild($document->createTextNode($text));
        $r->appendChild($t);
        $p->appendChild($r);

        return $p;
    }

    private function footerXml(string $text): string
    {
        $document = new DOMDocument('1.0', 'UTF-8');
        $root = $document->createElementNS(self::NS_W, 'w:ftr');
        $root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:r', self::NS_R);
        $document->appendChild($root);
        $root->appendChild($this->paragraph($document, $text));

        return (string) $document->saveXML();
    }
}
