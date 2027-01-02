<?php

declare(strict_types=1);

namespace LegitHealth\MedicalDevice\Response\Value;

/**
 * The device's `dicom` block, which it adds to its answer only when the request carried DICOM files.
 */
final readonly class Dicom
{
    /**
     * @param DicomInstance[] $instances
     * @param string[] $warnings codes: `DICOM_FILING_ATTRIBUTE_OMITTED`, `DICOM_ATTRIBUTE_OMITTED`,
     *                           `DICOM_PATIENT_IDENTITY_EMPTY`, `DICOM_COLOUR_PROFILE_DROPPED`, and
     *                           `DICOM_BURNED_IN_ANNOTATION` only on a device set to warn about it instead of refusing it
     * @param DicomSource[] $sources the files of the request, in its order: `sources[i]` is the file of
     *                               `imagingAnalysis[i]`. Empty if the device does not send them.
     * @param string[] $omittedAttributes the DICOM keywords, such as `AccessionNumber`, of the attributes that the two
     *                                    `..._OMITTED` warnings are about, never their values. Empty if the device does
     *                                    not send them.
     * @param string[] $emptyAttributes which of `PatientID` and `PatientName` are absent or empty in a file of the
     *                                  request, the attributes that `DICOM_PATIENT_IDENTITY_EMPTY` is about. Empty if
     *                                  the device does not send them.
     */
    public function __construct(
        public array $instances,
        public array $warnings,
        public array $sources = [],
        public array $omittedAttributes = [],
        public array $emptyAttributes = []
    ) {}

    /**
     * @param array<string, mixed> $json
     */
    public static function fromJson(array $json): self
    {
        $instances = [];
        foreach (Json::object($json, 'instances') as $instance) {
            if (!\is_array($instance)) {
                throw Json::unexpected('instances', 'a list of objects');
            }
            $instances[] = DicomInstance::fromJson($instance);
        }

        $sources = [];
        foreach (Json::optionalObject($json, 'sources') ?? [] as $source) {
            if (!\is_array($source)) {
                throw Json::unexpected('sources', 'a list of objects');
            }
            $sources[] = DicomSource::fromJson($source);
        }

        return new self(
            $instances,
            self::strings($json, 'warnings'),
            $sources,
            self::strings($json, 'omittedAttributes'),
            self::strings($json, 'emptyAttributes')
        );
    }

    /**
     * @param array<string, mixed> $json
     * @return string[]
     */
    private static function strings(array $json, string $key): array
    {
        $strings = [];
        foreach (Json::optionalObject($json, $key) ?? [] as $string) {
            if (!\is_string($string)) {
                throw Json::unexpected($key, 'a list of strings');
            }
            $strings[] = $string;
        }
        return $strings;
    }

    /**
     * @return DicomInstance[]
     */
    public function getInstancesOfKind(string $kind): array
    {
        return array_values(array_filter($this->instances, fn(DicomInstance $instance) => $instance->kind === $kind));
    }
}
