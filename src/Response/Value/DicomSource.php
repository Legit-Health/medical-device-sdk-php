<?php

declare(strict_types=1);

namespace LegitHealth\MedicalDevice\Response\Value;

/**
 * One DICOM file of the request, as the device read it.
 */
final readonly class DicomSource
{
    /**
     * @param string|null $imageIdentifier always null on the Base device
     */
    public function __construct(
        public ?string $imageIdentifier,
        public string $sopInstanceUid
    ) {}

    /**
     * @param array<string, mixed> $json
     */
    public static function fromJson(array $json): self
    {
        return new self(
            Json::optionalString($json, 'imageIdentifier'),
            Json::string($json, 'sopInstanceUid')
        );
    }
}
