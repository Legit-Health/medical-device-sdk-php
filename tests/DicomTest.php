<?php

namespace LegitHealth\MedicalDevice\Tests;

use LegitHealth\MedicalDevice\Arguments\{DiagnosisSupportArguments, ImageValidationArguments, MedicalDeviceArguments};
use LegitHealth\MedicalDevice\Common\BearerToken;
use LegitHealth\MedicalDevice\{MedicalDeviceClient, RequestException};
use LegitHealth\MedicalDevice\Response\Value\DicomInstance;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\{JsonMockResponse, MockResponse};
use UnexpectedValueException;

/**
 * DICOM in and DICOM out, against the agreed device contract: the device did not support DICOM when this was written.
 */
class DicomTest extends TestCase
{
    public function testAnImageRequestIsSentExactlyAsBefore(): void
    {
        $expected = '{"payload":[{"contentAttachment":{"data":"aW1hZ2U="}}]}';

        $this->assertSame($expected, json_encode(new DiagnosisSupportArguments(['aW1hZ2U='])));
        $this->assertSame($expected, json_encode(new ImageValidationArguments(['aW1hZ2U='])));
    }

    public function testADicomRequestCarriesTheContentTypeOfEveryFile(): void
    {
        $file = base64_encode((string) file_get_contents(__DIR__ . '/resources/dermoscopy_synthetic.dcm'));
        $body = null;
        $client = $this->client(function (array $options) use (&$body): MockResponse {
            $body = $options['body'];
            return new JsonMockResponse($this->answerJson(['instances' => [], 'warnings' => []]));
        });

        $client->diagnosisSupport(
            new DiagnosisSupportArguments([$file, $file], MedicalDeviceArguments::CONTENT_TYPE_DICOM),
            new BearerToken('token')
        );

        $attachment = ['contentAttachment' => ['contentType' => 'application/dicom', 'data' => $file]];
        $this->assertSame(['payload' => [$attachment, $attachment]], json_decode((string) $body, true));
    }

    public function testAnImageValidationRequestCanCarryDicomFiles(): void
    {
        $this->assertSame(
            ['payload' => [['contentAttachment' => ['contentType' => 'application/dicom', 'data' => 'ZGljb20=']]]],
            (new ImageValidationArguments(['ZGljb20='], MedicalDeviceArguments::CONTENT_TYPE_DICOM))->jsonSerialize()
        );
    }

    public function testAnAnswerWithoutTheDicomBlockHasNone(): void
    {
        $this->assertNull($this->diagnose($this->answerJson(null))->dicom);
    }

    public function testReadsTheDicomBlock(): void
    {
        $instances = [
            $this->instanceJson('structured_report', '1.2.840.10008.5.1.4.1.1.88.34'),
            $this->instanceJson('source_image', '1.2.840.10008.5.1.4.1.1.77.1.7'),
            ['description' => null] + $this->instanceJson('result_image', '1.2.840.10008.5.1.4.1.1.7'),
            $this->instanceJson('a_later_kind', '1.2.840.10008.5.1.4.1.1.104.1'),
        ];

        $dicom = $this->diagnose($this->answerJson([
            'instances' => $instances,
            'warnings' => ['DICOM_BURNED_IN_ANNOTATION'],
        ]))->dicom;

        $this->assertNotNull($dicom);
        $this->assertSame(['DICOM_BURNED_IN_ANNOTATION'], $dicom->warnings);
        $this->assertCount(4, $dicom->instances);
        $this->assertSame('a_later_kind', $dicom->instances[3]->kind, 'an unknown kind is kept, not refused');
        $this->assertNull($dicom->instances[2]->description);
        $sourceImages = $dicom->getInstancesOfKind(DicomInstance::KIND_SOURCE_IMAGE);
        $this->assertCount(1, $sourceImages);
        $this->assertSame('1.2.840.10008.5.1.4.1.1.77.1.7', $sourceImages[0]->sopClassUid);
        $this->assertSame('2.25.1', $sourceImages[0]->sopInstanceUid);
        $this->assertSame('2.25.2', $sourceImages[0]->seriesInstanceUid);
        $this->assertSame('A source_image', $sourceImages[0]->description);
        $this->assertSame('application/dicom', $sourceImages[0]->contentType);
        $this->assertSame('ZGljb20=', $sourceImages[0]->data);
    }

    /**
     * A caller that needs the DICOM objects checks for null; an answer to an image request must never fail for this.
     */
    public function testABlockWithoutInstancesIsReadAsNoBlock(): void
    {
        $this->assertNull($this->diagnose($this->answerJson([]))->dicom);
        $this->assertNull($this->diagnose($this->answerJson(['instances' => null, 'warnings' => []]))->dicom);
    }

    public function testTheOptionalFieldsOfTheBlockCanBeMissing(): void
    {
        $instance = $this->instanceJson('structured_report', '1.2');
        unset($instance['contentType'], $instance['description']);

        $dicom = $this->diagnose($this->answerJson(['instances' => [$instance]]))->dicom;

        $this->assertNotNull($dicom);
        $this->assertSame([], $dicom->warnings);
        $this->assertSame('application/dicom', $dicom->instances[0]->contentType);
        $this->assertNull($dicom->instances[0]->description);
    }

    public function testRejectsAMalformedDicomBlock(): void
    {
        $instance = $this->instanceJson('structured_report', '1.2');
        unset($instance['sopInstanceUid']);

        $this->expectException(UnexpectedValueException::class);
        $this->diagnose($this->answerJson(['instances' => [$instance], 'warnings' => []]));
    }

    /**
     * @return iterable<string, array{int, array<mixed>, ?string}>
     */
    public static function refusals(): iterable
    {
        $envelope = fn(string $type): array => ['detail' => [['type' => $type, 'loc' => ['body'], 'msg' => 'Not accepted']]];

        yield 'an unsupported file' => [422, $envelope('DICOM_UNSUPPORTED_TRANSFER_SYNTAX'), 'DICOM_UNSUPPORTED_TRANSFER_SYNTAX'];
        yield 'too large' => [413, $envelope('DICOM_TOO_LARGE'), 'DICOM_TOO_LARGE'];
        yield 'a device without DICOM' => [422, $envelope('DICOM_NOT_SUPPORTED'), 'DICOM_NOT_SUPPORTED'];
        yield 'a validation error of the request' => [422, $envelope('missing'), null];
        yield 'a type that only starts like a code' => [422, $envelope("DICOM_X\nPatient Name"), null];
        yield 'a text detail' => [502, ['detail' => 'Bad Gateway'], null];
        yield 'another body' => [500, ['message' => 'error'], null];
    }

    /**
     * @param array<mixed> $body
     */
    #[DataProvider('refusals')]
    public function testARefusalGivesTheDeviceCode(int $statusCode, array $body, ?string $code): void
    {
        $client = $this->client(fn(): MockResponse => new JsonMockResponse($body, ['http_code' => $statusCode]));

        try {
            $client->diagnosisSupport(
                new DiagnosisSupportArguments(['ZGljb20='], MedicalDeviceArguments::CONTENT_TYPE_DICOM),
                new BearerToken('token')
            );
            $this->fail('The device answered an error');
        } catch (RequestException $exception) {
            $this->assertSame($statusCode, $exception->statusCode);
            $this->assertSame($code, $exception->getDicomErrorCode());
        }
    }

    public function testAFailureWithoutAnAnswerHasNoDicomCode(): void
    {
        $this->assertNull((new RequestException('Connection refused'))->getDicomErrorCode());
    }

    /**
     * @param array<mixed> $answer
     */
    private function diagnose(array $answer): \LegitHealth\MedicalDevice\Response\DiagnosisSupportResponse
    {
        return $this->client(fn(): MockResponse => new JsonMockResponse($answer))->diagnosisSupport(
            new DiagnosisSupportArguments(['ZGljb20='], MedicalDeviceArguments::CONTENT_TYPE_DICOM),
            new BearerToken('token')
        );
    }

    private function client(\Closure $answer): MedicalDeviceClient
    {
        return MedicalDeviceClient::createWithHttpClient(new MockHttpClient(
            fn(string $method, string $url, array $options): MockResponse => $answer($options),
            'https://device.test/'
        ));
    }

    /**
     * @return array<string, mixed>
     */
    private function instanceJson(string $kind, string $sopClassUid): array
    {
        return [
            'kind' => $kind,
            'sopClassUid' => $sopClassUid,
            'sopInstanceUid' => '2.25.1',
            'seriesInstanceUid' => '2.25.2',
            'description' => 'A ' . $kind,
            'contentType' => 'application/dicom',
            'data' => 'ZGljb20=',
        ];
    }

    /**
     * @param array<string, mixed>|null $dicom
     * @return array<string, mixed>
     */
    private function answerJson(?array $dicom): array
    {
        $answer = [
            'resourceType' => 'DiagnosticReport',
            'status' => 'preliminary',
            'clinicalIndicator' => [
                'hasCondition' => 99.9,
                'pigmentedLesion' => 2.1,
                'malignancy' => 1.2,
                'urgentReferral' => 20.0,
                'highPriorityReferral' => 70.0,
            ],
            'performanceIndicator' => ['sensitivity' => 90.0, 'specificity' => 80.0, 'entropy' => 12.0],
            'conclusion' => [],
            'imagingAnalysis' => [],
            'analysisDuration' => 2.5,
            'issued' => '2026-12-30T10:00:00',
        ];
        return $dicom === null ? $answer : $answer + ['dicom' => $dicom];
    }
}
