<?php

namespace LegitHealth\MedicalDevice\Tests;

use LegitHealth\MedicalDevice\Arguments\{DiagnosisSupportArguments, ImageValidationArguments, MedicalDeviceArguments};
use LegitHealth\MedicalDevice\Common\BearerToken;
use LegitHealth\MedicalDevice\{MedicalDeviceClient, RequestException};
use LegitHealth\MedicalDevice\Response\Value\{DicomInstance, DicomSource};
use PHPUnit\Framework\Attributes\{DataProvider, TestWith};
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\{JsonMockResponse, MockResponse};
use UnexpectedValueException;

/**
 * DICOM in and DICOM out, with doubled answers in the shape the Base device gives (checked against its gateway on 2026-12-30).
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
            $this->instanceJson('structured_report', '1.2.840.10008.5.1.4.1.1.88.33'),
            $this->instanceJson('source_image', '1.2.840.10008.5.1.4.1.1.77.1.7'),
            ['description' => null] + $this->instanceJson('result_image', '1.2.840.10008.5.1.4.1.1.7'),
            $this->instanceJson('a_later_kind', '1.2.3'),
            $this->instanceJson('pdf_report', '1.2.840.10008.5.1.4.1.1.104.1'),
        ];

        $dicom = $this->diagnose($this->answerJson([
            'instances' => $instances,
            'warnings' => ['DICOM_BURNED_IN_ANNOTATION'],
        ]))->dicom;

        $this->assertNotNull($dicom);
        $this->assertSame(['DICOM_BURNED_IN_ANNOTATION'], $dicom->warnings);
        $this->assertCount(5, $dicom->instances);
        $this->assertSame('a_later_kind', $dicom->instances[3]->kind, 'an unknown kind is kept, not refused');
        $this->assertCount(1, $dicom->getInstancesOfKind(DicomInstance::KIND_PDF_REPORT));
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
     * The order matters: `sources[i]` is the file of `payload[i]` and of `imagingAnalysis[i]`.
     */
    public function testReadsTheSourcesInTheOrderOfTheRequest(): void
    {
        $dicom = $this->diagnose($this->answerJson([
            'sources' => [
                ['imageIdentifier' => null, 'sopInstanceUid' => '2.25.20'],
                ['imageIdentifier' => 'image-2', 'sopInstanceUid' => '2.25.10', 'aLaterKey' => ['x']],
                ['sopInstanceUid' => '2.25.30'],
            ],
            'instances' => [['aLaterKey' => 1] + $this->instanceJson('structured_report', '1.2')],
            'warnings' => ['DICOM_ATTRIBUTE_OMITTED'],
            'aLaterKey' => ['anything'],
        ]))->dicom;

        $this->assertNotNull($dicom);
        $this->assertSame(['2.25.20', '2.25.10', '2.25.30'], array_map(
            fn(DicomSource $source) => $source->sopInstanceUid,
            $dicom->sources
        ));
        $this->assertNull($dicom->sources[0]->imageIdentifier);
        $this->assertSame('image-2', $dicom->sources[1]->imageIdentifier);
        $this->assertNull($dicom->sources[2]->imageIdentifier);
        $this->assertSame(['DICOM_ATTRIBUTE_OMITTED'], $dicom->warnings);
    }

    public function testABlockWithoutSourcesHasAnEmptyList(): void
    {
        $instances = [$this->instanceJson('structured_report', '1.2')];

        $this->assertSame([], $this->diagnose($this->answerJson(['instances' => $instances]))->dicom?->sources);
        $this->assertSame([], $this->diagnose($this->answerJson(['sources' => null, 'instances' => $instances]))->dicom?->sources);
    }

    /**
     * Only the DICOM keywords of the attributes, never their values. An older device does not send the list.
     */
    public function testReadsTheOmittedAttributes(): void
    {
        $block = ['instances' => [$this->instanceJson('structured_report', '1.2')], 'warnings' => ['DICOM_FILING_ATTRIBUTE_OMITTED', 'DICOM_ATTRIBUTE_OMITTED']];

        $dicom = $this->diagnose($this->answerJson($block + ['omittedAttributes' => ['AccessionNumber', 'PatientWeight']]))->dicom;

        $this->assertSame(['DICOM_FILING_ATTRIBUTE_OMITTED', 'DICOM_ATTRIBUTE_OMITTED'], $dicom?->warnings);
        $this->assertSame(['AccessionNumber', 'PatientWeight'], $dicom->omittedAttributes);
        $this->assertSame([], $this->diagnose($this->answerJson($block))->dicom?->omittedAttributes);
        $this->assertSame([], $this->diagnose($this->answerJson($block + ['omittedAttributes' => null]))->dicom?->omittedAttributes);
    }

    public function testRejectsAnOmittedAttributeThatIsNotAText(): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->diagnose($this->answerJson(['instances' => [], 'omittedAttributes' => [['AccessionNumber' => 'value']]]));
    }

    /**
     * Only the DICOM keywords of the attributes. An older device does not send the list.
     */
    public function testReadsTheEmptyAttributes(): void
    {
        $block = ['instances' => [$this->instanceJson('structured_report', '1.2')], 'warnings' => ['DICOM_PATIENT_IDENTITY_EMPTY', 'DICOM_COLOUR_PROFILE_DROPPED']];

        $dicom = $this->diagnose($this->answerJson($block + ['omittedAttributes' => [], 'emptyAttributes' => ['PatientID', 'PatientName']]))->dicom;

        $this->assertSame(['DICOM_PATIENT_IDENTITY_EMPTY', 'DICOM_COLOUR_PROFILE_DROPPED'], $dicom?->warnings);
        $this->assertSame(['PatientID', 'PatientName'], $dicom->emptyAttributes);
        $this->assertSame([], $dicom->omittedAttributes);
        $this->assertSame([], $this->diagnose($this->answerJson($block))->dicom?->emptyAttributes);
        $this->assertSame([], $this->diagnose($this->answerJson($block + ['emptyAttributes' => null]))->dicom?->emptyAttributes);
    }

    public function testRejectsAnEmptyAttributeThatIsNotAText(): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->diagnose($this->answerJson(['instances' => [], 'emptyAttributes' => [['PatientID' => 'value']]]));
    }

    public function testRejectsASourceWithoutItsUid(): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->diagnose($this->answerJson(['sources' => [['imageIdentifier' => null]], 'instances' => []]));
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
        yield 'the same file twice' => [422, $envelope('DICOM_DUPLICATE_INSTANCE'), 'DICOM_DUPLICATE_INSTANCE'];
        yield 'only the type is read' => [422, ['detail' => [['type' => 'DICOM_INVALID_VALUE', 'loc' => 'x', 'msg' => null, 'later' => 1]]], 'DICOM_INVALID_VALUE'];
        yield 'text burned into the image' => [422, $envelope('DICOM_BURNED_IN_ANNOTATION'), 'DICOM_BURNED_IN_ANNOTATION'];
        yield 'no free slot' => [503, $envelope('DICOM_BUSY'), 'DICOM_BUSY'];
        yield 'neither loc nor msg' => [413, ['detail' => [['type' => 'DICOM_TOO_LARGE']]], 'DICOM_TOO_LARGE'];
        yield 'a device that could not build the objects' => [500, ['detail' => 'The results could not be converted to DICOM.'], null];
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
        $exception = new RequestException('Connection refused');

        $this->assertNull($exception->getDicomErrorCode());
        $this->assertFalse($exception->isDicomRefusal());
        $this->assertFalse($exception->isDicomBusy());
        $this->assertNull($exception->retryAfter);
    }

    /**
     * @return iterable<string, array{int, string|null, bool, bool}>
     */
    public static function dicomFailures(): iterable
    {
        yield 'a refused file' => [422, 'DICOM_MULTIFRAME', true, false];
        yield 'a file that is too large' => [413, 'DICOM_TOO_LARGE', true, false];
        yield 'no free slot' => [503, 'DICOM_BUSY', false, true];
        yield 'a device that is down' => [503, null, false, false];
        yield 'a body that is too large, with no code' => [413, null, false, false];
        yield 'a code with the status of a failure' => [500, 'DICOM_UNREADABLE', false, false];
    }

    /**
     * The status tells them apart: the same file fails again after a refusal, and can work later on a busy device.
     */
    #[DataProvider('dicomFailures')]
    public function testARefusalIsNotABusyDevice(int $statusCode, ?string $code, bool $isRefusal, bool $isBusy): void
    {
        $exception = $this->failure(new JsonMockResponse(
            ['detail' => $code === null ? 'Error' : [['type' => $code, 'loc' => ['body'], 'msg' => 'Error']]],
            ['http_code' => $statusCode]
        ));

        $this->assertSame($isRefusal, $exception->isDicomRefusal());
        $this->assertSame($isBusy, $exception->isDicomBusy());
    }

    /**
     * @return iterable<string, array{string|null, int|null}>
     */
    public static function retryAfterHeaders(): iterable
    {
        yield 'seconds' => ['5', 5];
        yield 'no header' => [null, null];
        yield 'a date in the past' => ['Wed, 21 Oct 2015 07:28:00 GMT', 0];
        yield 'not valid' => ['soon', null];
        yield 'negative' => ['-5', null];
        yield 'empty' => ['', null];
    }

    #[DataProvider('retryAfterHeaders')]
    public function testReadsHowLongABusyDeviceAsksToWait(?string $header, ?int $seconds): void
    {
        $exception = $this->failure(new JsonMockResponse(
            ['detail' => [['type' => 'DICOM_BUSY', 'loc' => ['body', 'payload'], 'msg' => 'Try again later.']]],
            ['http_code' => 503, 'response_headers' => $header === null ? [] : ['retry-after' => $header]]
        ));

        $this->assertSame($seconds, $exception->retryAfter);
        $this->assertTrue($exception->isDicomBusy());
    }

    public function testReadsADateInRetryAfter(): void
    {
        $exception = $this->failure(new MockResponse('', [
            'http_code' => 503,
            'response_headers' => ['retry-after' => gmdate(DATE_RFC7231, time() + 60)],
        ]));

        $this->assertEqualsWithDelta(60, $exception->retryAfter, 5);
    }

    /**
     * What a proxy in front of the device, or a broken device, answers.
     */
    #[TestWith([413, '<html><body>413 Request Entity Too Large: Patient Name</body></html>'])]
    #[TestWith([500, 'Internal Server Error: Patient Name'])]
    #[TestWith([502, ''])]
    #[TestWith([504, '"Patient Name"'])]
    public function testAnAnswerThatIsNotJsonKeepsItsStatusAndNothingOfItsBody(int $statusCode, string $body): void
    {
        $exception = $this->failure(new MockResponse($body, ['http_code' => $statusCode]));

        $this->assertSame($statusCode, $exception->statusCode);
        $this->assertNull($exception->content);
        $this->assertNull($exception->getDicomErrorCode());
        $this->assertSame(sprintf('Request failed with status code %d for path diagnosis-support', $statusCode), $exception->getMessage());
        $this->assertNull($exception->getPrevious());
    }

    public function testAnAnswerThatBreaksHalfwayKeepsItsStatus(): void
    {
        $exception = $this->failure(new MockResponse(['{"detail"', new \RuntimeException('The connection was reset')], ['http_code' => 503]));

        $this->assertSame(503, $exception->statusCode);
        $this->assertNull($exception->content);
    }

    public function testTheDeviceInformationKeepsTheStatusOfAnAnswerThatIsNotJson(): void
    {
        try {
            $this->client(fn(): MockResponse => new MockResponse('<html>', ['http_code' => 502]))->deviceInformation(new BearerToken('token'));
            $this->fail('The device answered an error');
        } catch (RequestException $exception) {
            $this->assertSame(502, $exception->statusCode);
            $this->assertNull($exception->content);
        }
    }

    private function failure(MockResponse $answer): RequestException
    {
        try {
            $this->client(fn(): MockResponse => $answer)->diagnosisSupport(
                new DiagnosisSupportArguments(['ZGljb20='], MedicalDeviceArguments::CONTENT_TYPE_DICOM),
                new BearerToken('token')
            );
        } catch (RequestException $exception) {
            return $exception;
        }
        $this->fail('The device answered an error');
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
