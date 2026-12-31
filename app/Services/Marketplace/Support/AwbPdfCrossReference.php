<?php

namespace App\Services\Marketplace\Support;

use setasign\Fpdi\PdfParser\CrossReference\CrossReference;
use setasign\Fpdi\PdfParser\CrossReference\CrossReferenceException;
use setasign\Fpdi\PdfParser\PdfParser;
use setasign\Fpdi\PdfParser\StreamReader;
use setasign\Fpdi\PdfParser\Type\PdfDictionary;
use setasign\Fpdi\PdfParser\Type\PdfIndirectObject;
use setasign\Fpdi\PdfParser\Type\PdfName;
use setasign\Fpdi\PdfParser\Type\PdfNumeric;
use setasign\Fpdi\PdfParser\Type\PdfStream;
use setasign\Fpdi\PdfParser\Type\PdfType;

/**
 * Adds cross-reference streams and object streams (PDF 1.5+) to the FPDI cross-reference.
 */
class AwbPdfCrossReference extends CrossReference
{
    /** @var array<int, array<int, string>> container object number => object number => raw value */
    private array $objectStreams = [];

    protected function initReaderInstance($initValue)
    {
        if ($initValue instanceof PdfIndirectObject && $initValue->value instanceof PdfStream) {
            $type = PdfDictionary::get($initValue->value->value, 'Type');
            if ($type instanceof PdfName && $type->value === 'XRef') {
                $this->checkForEncryption($initValue->value->value);

                return new AwbXrefStreamReader($initValue->value);
            }
        }

        return parent::initReaderInstance($initValue);
    }

    public function getIndirectObject($objectNumber)
    {
        foreach ($this->getReaders() as $reader) {
            if ($reader instanceof AwbXrefStreamReader) {
                $container = $reader->getObjectStreamFor($objectNumber);
                if ($container !== null) {
                    return $this->readFromObjectStream($container, $objectNumber);
                }
            }

            if ($reader->getOffsetFor($objectNumber) !== false) {
                break;
            }
        }

        return parent::getIndirectObject($objectNumber);
    }

    private function readFromObjectStream(int $container, int $objectNumber): PdfIndirectObject
    {
        $this->objectStreams[$container] ??= $this->loadObjectStream($container);

        if (! isset($this->objectStreams[$container][$objectNumber])) {
            throw new CrossReferenceException(
                sprintf('Object (id:%s) not found in object stream %s.', $objectNumber, $container),
                CrossReferenceException::OBJECT_NOT_FOUND,
            );
        }

        $parser = new PdfParser(StreamReader::createByString($this->objectStreams[$container][$objectNumber]));
        $value = $parser->readValue();
        if (! $value instanceof PdfType) {
            throw new CrossReferenceException(
                sprintf('Object (id:%s) in object stream %s is empty.', $objectNumber, $container),
                CrossReferenceException::INVALID_DATA,
            );
        }

        return PdfIndirectObject::create($objectNumber, 0, $value);
    }

    /**
     * @return array<int, string>
     */
    private function loadObjectStream(int $container): array
    {
        $stream = PdfStream::ensure(parent::getIndirectObject($container)->value);
        $count = $this->resolveInt(PdfDictionary::get($stream->value, 'N'));
        $first = $this->resolveInt(PdfDictionary::get($stream->value, 'First'));
        $data = AwbPdfStreamDecoder::decode($stream);

        $header = preg_split('/\s+/', trim(substr($data, 0, $first)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (count($header) < $count * 2) {
            throw new CrossReferenceException(
                sprintf('Object stream %s has an invalid header.', $container),
                CrossReferenceException::INVALID_DATA,
            );
        }

        $offsets = [];
        for ($i = 0; $i < $count; $i++) {
            $offsets[(int) $header[$i * 2]] = $first + (int) $header[$i * 2 + 1];
        }

        $ends = array_values($offsets);
        $ends[] = strlen($data);
        sort($ends);

        $objects = [];
        foreach ($offsets as $number => $offset) {
            $end = strlen($data);
            foreach ($ends as $candidate) {
                if ($candidate > $offset) {
                    $end = $candidate;
                    break;
                }
            }
            $objects[$number] = substr($data, $offset, $end - $offset);
        }

        return $objects;
    }

    private function resolveInt(PdfType $value): int
    {
        return (int) PdfNumeric::ensure(PdfType::resolve($value, $this->parser))->value;
    }
}
