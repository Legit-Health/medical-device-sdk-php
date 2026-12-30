<?php

namespace LegitHealth\MedicalDevice\Response;

use LegitHealth\MedicalDevice\Common\Code;
use LegitHealth\MedicalDevice\Response\Value\{
    ClinicalIndicator,
    Conclusion,
    Dicom,
    Explainability,
    FailedMedia,
    ImagingAnalysisInstance,
    ImagingAnalysisInstancePerformanceIndicator,
    Json,
    MediaValidity,
    PatientManagement,
    PerformanceIndicator
};
use DateTimeImmutable;

final readonly class DiagnosisSupportResponse
{
    /**
     * @param Conclusion[] $conclusions
     * @param ImagingAnalysisInstance[] $imagingAnalysis
     * @param PatientManagement|null $patientManagement the study's `patientManagement`, only present when the API proxies
     *                                                  a Legit.Health Plus device 0.0.0.0 or later; null otherwise
     * @param Dicom|null $dicom the DICOM objects the device returns, only for a request that carried DICOM files; null
     *                          otherwise
     */
    public function __construct(
        public string $resourceType,
        public string $status,
        public ClinicalIndicator $clinicalIndicator,
        public PerformanceIndicator $performanceIndicator,
        public array $conclusions,
        public array $imagingAnalysis,
        public float $analysisDuration,
        public DateTimeImmutable $issued,
        public ?PatientManagement $patientManagement = null,
        public ?Dicom $dicom = null
    ) {}

    public static function createFromJson(array $json): self
    {
        $clinicalIndicator = ClinicalIndicator::fromJson($json['clinicalIndicator']);
        $performanceIndicator = PerformanceIndicator::fromJson($json['performanceIndicator']);

        $finalConclusions = [];
        if (isset($json['conclusion'])) {
            foreach ($json['conclusion'] as $singleConclusion) {
                $finalConclusions[] = new Conclusion(
                    $singleConclusion['probability'],
                    Code::fromJson($singleConclusion['code'])
                );
            }
        }


        $imagingAnalysis = [];
        foreach ($json['imagingAnalysis'] as $imagingAnalysisRecord) {
            $conclusions = [];

            foreach (($imagingAnalysisRecord['conclusion'] ?? []) as $singleConclusion) {
                $conclusions[] = new Conclusion(
                    $singleConclusion['probability'],
                    Code::fromJson($singleConclusion['code']),
                    Explainability::fromJson($singleConclusion['explainability'])
                );
            }
            $imagingAnalysis[] = new ImagingAnalysisInstance(
                $conclusions,
                MediaValidity::fromJson($imagingAnalysisRecord['mediaValidity']),
                ImagingAnalysisInstancePerformanceIndicator::fromJson($imagingAnalysisRecord['performanceIndicator']),
                ClinicalIndicator::fromJson($imagingAnalysisRecord['clinicalIndicator']),
                self::patientManagementFromJson($imagingAnalysisRecord)
            );
        }

        $dicom = Json::optionalObject($json, 'dicom');

        return new self(
            $json['resourceType'],
            $json['status'],
            $clinicalIndicator,
            $performanceIndicator,
            $finalConclusions,
            $imagingAnalysis,
            $json['analysisDuration'],
            new DateTimeImmutable($json['issued']),
            self::patientManagementFromJson($json),
            ($dicom['instances'] ?? null) === null ? null : Dicom::fromJson($dicom)
        );
    }

    /**
     * @param array<string, mixed> $json
     */
    private static function patientManagementFromJson(array $json): ?PatientManagement
    {
        $patientManagement = Json::optionalObject($json, 'patientManagement');

        return $patientManagement === null ? null : PatientManagement::fromJson($patientManagement);
    }

    /**
     * @return Conclusion[]
     */
    public function getPossibleConclusions(): array
    {
        return array_filter($this->conclusions, fn($conclusion) => $conclusion->isPossible);
    }

    /**
     * @return FailedMedia[]
     */
    public function getIndexOfFailedMedias(): array
    {
        $indexes = [];
        foreach ($this->imagingAnalysis as $index => $imagingAnalysisInstance) {
            if (!$imagingAnalysisInstance->mediaValidity->isValid) {
                $indexes[] = new FailedMedia(
                    $index,
                    $imagingAnalysisInstance->mediaValidity
                );
            }
        }
        return $indexes;
    }
}
