<?php

namespace LegitHealth\MedicalDevice\Tests;

use LegitHealth\MedicalDevice\Response\DiagnosisSupportResponse;
use LegitHealth\MedicalDevice\Response\Value\PatientManagement;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

class DiagnosisSupportParsingTest extends TestCase
{
    public function testBaseDeviceAnswerHasNoPatientManagement(): void
    {
        $response = DiagnosisSupportResponse::createFromJson($this->answerJson(null));

        $this->assertSame(99.9, $response->clinicalIndicator->hasCondition);
        $this->assertSame(1.2, $response->clinicalIndicator->malignancy);
        $this->assertNull($response->patientManagement);
        $this->assertNull($response->imagingAnalysis[0]->patientManagement);
    }

    public function testExplicitNullPatientManagementIsNull(): void
    {
        $json = $this->answerJson(null);
        $json['patientManagement'] = null;
        $json['imagingAnalysis'][0]['patientManagement'] = null;

        $response = DiagnosisSupportResponse::createFromJson($json);

        $this->assertNull($response->patientManagement);
        $this->assertNull($response->imagingAnalysis[0]->patientManagement);
    }

    public function testReadsACertainMelanomaInTheStudyAndEachImage(): void
    {
        $response = DiagnosisSupportResponse::createFromJson($this->answerJson($this->patientManagementJson(97.0, 1.0, true)));

        foreach ([$response->patientManagement, $response->imagingAnalysis[0]->patientManagement] as $patientManagement) {
            $this->assertInstanceOf(PatientManagement::class, $patientManagement);
            $this->assertSame(99.5, $patientManagement->condition->probability);
            $this->assertSame(97.5, $patientManagement->condition->category('neoplasm', 'malignant')?->probability);
            $this->assertSame(97.0, $patientManagement->condition->category('neoplasm', 'malignant', 'melanoma')?->probability);
            $this->assertCount(7, $patientManagement->condition->categories);
            $this->assertSame([], $patientManagement->condition->category('infectious')?->categories);
            $this->assertNull($patientManagement->condition->category('neoplasm', 'pigmented'));
            $this->assertSame($patientManagement->condition, $patientManagement->condition->category());
            $this->assertSame(1.0, $patientManagement->referral->urgencyDays);
            $this->assertTrue($patientManagement->referral->isRecommended);
        }
    }

    public function testReadsANullUrgencyWhenNothingNeedsReferral(): void
    {
        $response = DiagnosisSupportResponse::createFromJson($this->answerJson($this->patientManagementJson(0.0, null, false)));

        $this->assertNull($response->patientManagement?->referral->urgencyDays);
        $this->assertFalse($response->patientManagement?->referral->isRecommended);
        $this->assertNull($response->imagingAnalysis[0]->patientManagement?->referral->urgencyDays);
    }

    public function testRejectsAMalformedPatientManagement(): void
    {
        $patientManagement = $this->patientManagementJson(1.0, 13.1, true);
        unset($patientManagement['referral']['isRecommended']);

        $this->expectException(UnexpectedValueException::class);
        DiagnosisSupportResponse::createFromJson($this->answerJson($patientManagement));
    }

    /**
     * The legacy answer, as the Base device sends it, with `patientManagement` next to `clinicalIndicator` when given.
     */
    private function answerJson(?array $patientManagement): array
    {
        $clinicalIndicator = [
            'hasCondition' => 99.9,
            'pigmentedLesion' => 2.1,
            'malignancy' => 1.2,
            'urgentReferral' => 20.0,
            'highPriorityReferral' => 70.0,
        ];
        $item = fn(string $text) => ['value' => 50.0, 'code' => ['text' => $text], 'interpretation' => $text];
        $image = [
            'mediaValidity' => [
                'quality' => ['acceptable' => true, 'score' => 75.0, 'interpretation' => 'Good'],
                'domain' => ['isDermatological' => true, 'additionalData' => ['aiConfidence' => $item('dermatological')]],
                'modality' => [
                    'value' => 'Clinical',
                    'additionalData' => ['aiConfidenceClinical' => $item('pass'), 'aiConfidenceDermoscopic' => $item('fail')],
                ],
                'isValid' => true,
            ],
            'performanceIndicator' => ['entropy' => 12.0],
            'clinicalIndicator' => $clinicalIndicator,
            'conclusion' => [],
        ];
        $json = [
            'resourceType' => 'DiagnosticReport',
            'status' => 'preliminary',
            'clinicalIndicator' => $clinicalIndicator,
            'performanceIndicator' => ['sensitivity' => 90.0, 'specificity' => 80.0, 'entropy' => 12.0],
            'conclusion' => [],
            'imagingAnalysis' => [$image],
            'analysisDuration' => 2.0,
            'issued' => '2026-12-21T10:00:00',
        ];
        if ($patientManagement !== null) {
            $json['patientManagement'] = $patientManagement;
            $json['imagingAnalysis'][0]['patientManagement'] = $patientManagement;
        }

        return $json;
    }

    /**
     * The shape Legit.Health Plus device 0.0.0.0 sends.
     */
    private function patientManagementJson(float $melanoma, ?float $urgencyDays, bool $isRecommended): array
    {
        return [
            'condition' => [
                'probability' => 99.5,
                'categories' => [
                    'infectious' => ['probability' => 0.4],
                    'inflammatory' => ['probability' => 0.6],
                    'neoplasm' => [
                        'probability' => $melanoma + 1.0,
                        'categories' => [
                            'malignant' => [
                                'probability' => $melanoma + 0.5,
                                'categories' => [
                                    'melanoma' => ['probability' => $melanoma],
                                    'otherMalignant' => ['probability' => 0.5],
                                ],
                            ],
                            'preMalignant' => ['probability' => 0.3],
                            'benign' => ['probability' => 0.2],
                        ],
                    ],
                    'autoimmune' => ['probability' => 0.1],
                    'vascular' => ['probability' => 0.1],
                    'genodermatoses' => ['probability' => 0.05],
                    'other' => ['probability' => 0.05],
                ],
            ],
            'referral' => ['urgencyDays' => $urgencyDays, 'isRecommended' => $isRecommended],
        ];
    }
}
