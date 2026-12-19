<?php

namespace App\Services;

use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Validation\ValidationException;
use ZipArchive;

/**
 * Replace legacy OLE objects with their existing visible VML picture on an upload copy.
 */
class DocxOlePreviewNormalizer
{
    private const REL_NS = 'http://schemas.openxmlformats.org/package/2006/relationships';

    private const OFFICE_REL_NAMESPACES = [
        'http://schemas.openxmlformats.org/officeDocument/2006/relationships',
        'http://purl.oclc.org/ooxml/officeDocument/relationships',
    ];

    private const WORD_NS = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';

    private const VML_NS = 'urn:schemas-microsoft-com:vml';

    private const OFFICE_NS = 'urn:schemas-microsoft-com:office:office';

    /** @param list<string> $objects */
    public function flatten(string $path, array $objects): void
    {
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::CHECKCONS) !== true) {
            $this->unsupported();
        }

        try {
            $handled = [];
            $updates = [];
            $objectNames = array_combine(array_map('strtolower', $objects), $objects);
            if (count($objectNames) !== count($objects)) {
                $this->unsupported();
            }
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $part = $zip->getNameIndex($index);
                if (! str_ends_with(strtolower($part), '.rels')) {
                    continue;
                }
                $source = preg_replace('#/_rels/([^/]+)\.rels$#i', '/$1', $part);
                if ($part === '_rels/.rels') {
                    $source = '';
                }
                $relationships = $this->xml($zip, $part);
                $document = null;
                foreach (iterator_to_array($relationships->getElementsByTagNameNS(self::REL_NS, 'Relationship')) as $relationship) {
                    if (strcasecmp($relationship->getAttribute('TargetMode'), 'External') === 0) {
                        continue;
                    }
                    $target = $this->resolveTarget($source, $relationship->getAttribute('Target'));
                    $objectName = $objectNames[strtolower($target ?? '')] ?? null;
                    if ($objectName === null) {
                        continue;
                    }
                    if (! $this->hasRelationshipType($relationship, 'oleObject') || $source === ''
                        || $relationship->parentNode !== $relationships->documentElement) {
                        $this->unsupported();
                    }

                    $document ??= $this->xml($zip, $source);
                    $this->flattenRelationship($zip, $document, $relationships, $relationship, $source);
                    $relationships->documentElement->removeChild($relationship);
                    $handled[$objectName] = true;
                }
                if ($document !== null) {
                    $updates[$source] = $document->saveXML();
                    $updates[$part] = $relationships->saveXML();
                }
            }

            // Do not remove an attachment unless all its relationships have
            // been replaced with actual picture content.
            if (array_diff($objects, array_keys($handled)) !== []) {
                $this->unsupported();
            }
            $types = $this->xml($zip, '[Content_Types].xml');
            foreach (iterator_to_array($types->getElementsByTagName('Override')) as $type) {
                if (isset($objectNames[strtolower(ltrim(rawurldecode($type->getAttribute('PartName')), '/'))])) {
                    $type->parentNode->removeChild($type);
                }
            }
            $updates['[Content_Types].xml'] = $types->saveXML();

            foreach ($updates as $part => $xml) {
                if ($xml === false || ! $zip->addFromString($part, $xml)) {
                    throw new \RuntimeException('Salinan dokumen tidak dapat diperbarui.');
                }
            }
            foreach ($objects as $object) {
                if (! $zip->deleteName($object)) {
                    throw new \RuntimeException('Objek lama tidak dapat dilepas dari salinan dokumen.');
                }
            }
        } finally {
            if (! $zip->close()) {
                throw new \RuntimeException('Salinan dokumen tidak dapat disimpan.');
            }
        }
    }

    private function flattenRelationship(ZipArchive $zip, DOMDocument $document, DOMDocument $relationships, DOMElement $relationship, string $source): void
    {
        $id = $relationship->getAttribute('Id');
        if ($id === '') {
            $this->unsupported();
        }
        $objects = [];
        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('r', self::OFFICE_REL_NAMESPACES[0]);
        $xpath->registerNamespace('sr', self::OFFICE_REL_NAMESPACES[1]);
        foreach ($xpath->query('//@r:* | //@sr:*') as $attribute) {
            if ($attribute->value !== $id) {
                continue;
            }
            $object = $attribute->ownerElement;
            if ($attribute->localName !== 'id' || $object->namespaceURI !== self::OFFICE_NS || $object->localName !== 'OLEObject') {
                $this->unsupported();
            }
            $objects[] = $object;
        }
        if ($objects === []) {
            $this->unsupported();
        }
        foreach ($objects as $object) {
            $container = $object->parentNode;
            if (! ($container instanceof DOMElement) || $container->namespaceURI !== self::WORD_NS || $container->localName !== 'object'
                || $object->getAttribute('Type') !== 'Embed' || $object->getAttribute('DrawAspect') !== 'Content') {
                $this->unsupported();
            }

            $shape = null;
            foreach ($container->childNodes as $child) {
                if (! ($child instanceof DOMElement) || $child === $object) {
                    continue;
                }
                if ($child->namespaceURI !== self::VML_NS || ! in_array($child->localName, ['shapetype', 'shape'], true)) {
                    $this->unsupported();
                }
                if ($child->localName === 'shape') {
                    if ($shape !== null || $child->getAttribute('id') === '' || $child->getAttribute('id') !== $object->getAttribute('ShapeID')) {
                        $this->unsupported();
                    }
                    $shape = $child;
                }
            }
            $images = $shape?->getElementsByTagNameNS(self::VML_NS, 'imagedata');
            if ($images === null || $images->length !== 1) {
                $this->unsupported();
            }
            $this->assertPreviewImage($zip, $relationships, $images->item(0), $source);

            // Preserve the existing VML geometry, wrap, image and shape type.
            $shape->removeAttributeNS(self::OFFICE_NS, 'ole');
            $picture = $document->createElementNS(self::WORD_NS, 'w:pict');
            $container->removeChild($object);
            while ($container->firstChild !== null) {
                $picture->appendChild($container->firstChild);
            }
            $container->parentNode->replaceChild($picture, $container);
        }
    }

    private function assertPreviewImage(ZipArchive $zip, DOMDocument $relationships, DOMElement $image, string $source): void
    {
        $id = '';
        foreach (self::OFFICE_REL_NAMESPACES as $namespace) {
            $id = $id ?: $image->getAttributeNS($namespace, 'id');
        }
        if ($id === '') {
            $this->unsupported();
        }
        foreach ($relationships->getElementsByTagNameNS(self::REL_NS, 'Relationship') as $relationship) {
            if ($relationship->getAttribute('Id') !== $id) {
                continue;
            }
            if (! $this->hasRelationshipType($relationship, 'image') || strcasecmp($relationship->getAttribute('TargetMode'), 'External') === 0) {
                $this->unsupported();
            }
            $target = $this->resolveTarget($source, $relationship->getAttribute('Target'));
            $bytes = $target !== null ? $zip->getFromName($target) : false;
            if (! is_string($bytes) || $bytes === '') {
                $this->unsupported();
            }

            // getimagesize does not support the WMF/EMF preview images Word
            // uses for many legacy drawings and pasted Excel ranges.
            $extension = strtolower(pathinfo($target, PATHINFO_EXTENSION));
            $valid = match ($extension) {
                'wmf' => str_starts_with($bytes, hex2bin('d7cdc69a'))
                    || in_array(substr($bytes, 0, 6), [hex2bin('010009000003'), hex2bin('020009000003'), hex2bin('010009000001'), hex2bin('020009000001')], true),
                'emf' => str_starts_with($bytes, "\x01\x00\x00\x00") && substr($bytes, 40, 4) === ' EMF',
                'png', 'jpg', 'jpeg', 'gif', 'bmp', 'tif', 'tiff', 'webp' => @getimagesizefromstring($bytes) !== false,
                default => false,
            };
            if (! $valid) {
                $this->unsupported();
            }

            return;
        }
        $this->unsupported();
    }

    private function hasRelationshipType(DOMElement $relationship, string $kind): bool
    {
        foreach (self::OFFICE_REL_NAMESPACES as $namespace) {
            if ($relationship->getAttribute('Type') === $namespace.'/'.$kind) {
                return true;
            }
        }

        return false;
    }

    private function resolveTarget(string $source, string $target): ?string
    {
        $target = rawurldecode($target);
        if ($target === '' || strpbrk($target, '\\:?#') !== false) {
            return null;
        }
        $relative = str_starts_with($target, '/') ? $target : dirname($source).'/'.$target;
        $segments = [];
        foreach (explode('/', $relative) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                if ($segments === []) {
                    return null;
                }
                array_pop($segments);
            } else {
                $segments[] = $segment;
            }
        }

        return implode('/', $segments);
    }

    private function xml(ZipArchive $zip, string $part): DOMDocument
    {
        $contents = $zip->getFromName($part);
        $document = new DOMDocument;
        if (! is_string($contents) || $contents === ''
            || ! $document->loadXML($contents, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING) || $document->doctype !== null) {
            $this->unsupported();
        }

        return $document;
    }

    private function unsupported(): never
    {
        throw ValidationException::withMessages([
            'file_dokumen' => 'Dokumen memuat objek tertanam lama yang tidak memiliki gambar isi yang dapat digunakan. Salin objek sebagai tabel Word atau gambar, lalu unggah kembali.',
        ]);
    }
}
