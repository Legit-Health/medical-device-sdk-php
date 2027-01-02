<?php

declare(strict_types=1);

namespace LegitHealth\MedicalDevice\Response\Value;

use LegitHealth\MedicalDevice\Arguments\MedicalDeviceArguments;

/**
 * One DICOM object of the device's answer to a DICOM request.
 */
final readonly class DicomInstance
{
    public const string KIND_STRUCTURED_REPORT = 'structured_report';
    /** The report for the clinician, as a PDF inside a DICOM object. The device makes it by default. */
    public const string KIND_PDF_REPORT = 'pdf_report';
    public const string KIND_SOURCE_IMAGE = 'source_image';
    public const string KIND_RESULT_IMAGE = 'result_image';

    /**
     * @param string $kind one of the `KIND_*` constants, or a kind that a later device version adds
     * @param string $data the whole DICOM Part 10 file in base64. It carries patient data: do not log it.
     */
    public function __construct(
        public string $kind,
        public string $sopClassUid,
        public string $sopInstanceUid,
        public string $seriesInstanceUid,
        public ?string $description,
        public string $contentType,
        public string $data
    ) {}

    /**
     * @param array<string, mixed> $json
     */
    public static function fromJson(array $json): self
    {
        return new self(
            Json::string($json, 'kind'),
            Json::string($json, 'sopClassUid'),
            Json::string($json, 'sopInstanceUid'),
            Json::string($json, 'seriesInstanceUid'),
            Json::optionalString($json, 'description'),
            Json::optionalString($json, 'contentType') ?? MedicalDeviceArguments::CONTENT_TYPE_DICOM,
            Json::string($json, 'data')
        );
    }
}
