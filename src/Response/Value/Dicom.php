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
     * @param string[] $warnings codes such as `DICOM_BURNED_IN_ANNOTATION`
     * @param DicomSource[] $sources the files of the request, in its order: `sources[i]` is the file of
     *                               `imagingAnalysis[i]`. Empty if the device does not send them.
     */
    public function __construct(
        public array $instances,
        public array $warnings,
        public array $sources = []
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

        $warnings = [];
        foreach (Json::optionalObject($json, 'warnings') ?? [] as $warning) {
            if (!\is_string($warning)) {
                throw Json::unexpected('warnings', 'a list of strings');
            }
            $warnings[] = $warning;
        }

        $sources = [];
        foreach (Json::optionalObject($json, 'sources') ?? [] as $source) {
            if (!\is_array($source)) {
                throw Json::unexpected('sources', 'a list of objects');
            }
            $sources[] = DicomSource::fromJson($source);
        }

        return new self($instances, $warnings, $sources);
    }

    /**
     * @return DicomInstance[]
     */
    public function getInstancesOfKind(string $kind): array
    {
        return array_values(array_filter($this->instances, fn(DicomInstance $instance) => $instance->kind === $kind));
    }
}
