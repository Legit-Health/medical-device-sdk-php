<?php

namespace LegitHealth\MedicalDevice\Response\Value;

final readonly class ImagingAnalysisInstance
{
    /**
     * @param Conclusion[] $conclusions
     * @param PatientManagement|null $patientManagement the image's `patientManagement`, only present when the API proxies
     *                                                  a Legit.Health Plus device 0.0.0.0 or later; null otherwise
     */
    public function __construct(
        public array $conclusions,
        public MediaValidity $mediaValidity,
        public ImagingAnalysisInstancePerformanceIndicator $performanceIndicator,
        public ClinicalIndicator $clinicalIndicator,
        public ?PatientManagement $patientManagement = null
    ) {}
}
