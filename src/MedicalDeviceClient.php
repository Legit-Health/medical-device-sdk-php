<?php

namespace LegitHealth\MedicalDevice;

use LegitHealth\MedicalDevice\Common\BearerToken;
use LegitHealth\MedicalDevice\Arguments\{
    DiagnosisSupportArguments,
    ImageValidationArguments,
    MedicalDeviceArguments,
    RequestOptions,
    SeverityAssessmentAutomaticLocalArguments,
    SeverityAssessmentManualArguments
};
use LegitHealth\MedicalDevice\Response\{AccessToken, DiagnosisSupportResponse, ImageValidationResponse, SeverityAssessmentResponse};
use DateTimeImmutable;
use DateTimeZone;
use Throwable;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\Exception\{DecodingExceptionInterface, TransportExceptionInterface};
use Symfony\Contracts\HttpClient\{HttpClientInterface, ResponseInterface};

final class MedicalDeviceClient
{
    private const SEVERITY_ASSESSMENT_MANUAL = 'severity-assessment/manual';
    private const SEVERITY_ASSESSMENT_AUTOMATIC_LOCAL = 'severity-assessment/automatic/local';
    private const DIAGNOSIS_SUPPORT_ENDPOINT = 'diagnosis-support';
    private const IMAGE_VALIDATION_ENDPOINT = 'image-validation';
    private const DEVICE_INFORMATION = 'device-information';
    private const LOGIN = 'login';

    public function __construct(private HttpClientInterface $httpClient) {}

    public static function createWithBaseUri(string $baseUri): self
    {
        return new self(HttpClient::createForBaseUri($baseUri));
    }

    public static function createWithHttpClient(HttpClientInterface $httpClient): self
    {
        return new self($httpClient);
    }

    public function login(string $username, string $password): AccessToken
    {
        $loginResponse = $this->httpClient->request(
            'POST',
            self::LOGIN,
            [
                'headers' => [
                    'Content-Type' => 'application/x-www-form-urlencoded'
                ],
                'body' => [
                    "username" => $username,
                    "password" => $password
                ]
            ]
        );
        if ($loginResponse->getStatusCode() !== 200) {
            throw new LoginException('Error while logging in the user', $loginResponse->getStatusCode());
        }
        $json = $loginResponse->toArray(false);

        return new AccessToken($json['access_token'], $json['token_type'], $json['expires_in_minutes']);
    }

    public function deviceInformation(BearerToken $bearerToken): array
    {
        try {
            $response = $this->httpClient->request('GET', self::DEVICE_INFORMATION, [
                'headers' => [
                    'Authorization' => $bearerToken->asAuthorizationHeader()
                ]
            ]);

            $statusCode = $response->getStatusCode();
            if ($statusCode !== 200) {
                throw $this->requestFailed($response, $statusCode, self::DEVICE_INFORMATION);
            }
            return $response->toArray();
        } catch (Throwable $exception) {
            if ($exception instanceof RequestException) {
                throw $exception;
            }
            throw new RequestException(
                sprintf('An error occurred while sending the request: %s', $exception->getMessage())
            );
        }
    }


    /**
     * @throws RequestException
     */
    public function severityAssessmentAutomaticLocal(SeverityAssessmentAutomaticLocalArguments $arguments, BearerToken $bearerToken, ?RequestOptions $requestOptions = null): SeverityAssessmentResponse
    {
        $json = $this->send($arguments, self::SEVERITY_ASSESSMENT_AUTOMATIC_LOCAL, $bearerToken, $requestOptions);
        return SeverityAssessmentResponse::fromJson($json);
    }

    /**
     * @throws RequestException
     */
    public function severityAssessmentManual(SeverityAssessmentManualArguments $arguments, BearerToken $bearerToken, ?RequestOptions $requestOptions = null): SeverityAssessmentResponse
    {
        $json = $this->send($arguments, self::SEVERITY_ASSESSMENT_MANUAL, $bearerToken, $requestOptions);
        return SeverityAssessmentResponse::fromJson($json);
    }

    /**
     * @throws RequestException
     */
    public function diagnosisSupport(DiagnosisSupportArguments $arguments, BearerToken $bearerToken, ?RequestOptions $requestOptions = null): DiagnosisSupportResponse
    {
        $json = $this->send($arguments, self::DIAGNOSIS_SUPPORT_ENDPOINT, $bearerToken, $requestOptions);
        return DiagnosisSupportResponse::createFromJson($json);
    }

    /**
     * @throws RequestException
     */
    public function imageValidation(ImageValidationArguments $arguments, BearerToken $bearerToken, ?RequestOptions $requestOptions = null): ImageValidationResponse
    {
        $json = $this->send($arguments, self::IMAGE_VALIDATION_ENDPOINT, $bearerToken, $requestOptions);
        return ImageValidationResponse::createFromJson($json);
    }

    /**
     * @throws RequestException
     */
    private function send(MedicalDeviceArguments $arguments, string $path, BearerToken $bearerToken, ?RequestOptions $requestOptions = null): array
    {
        try {
            $response = $this->httpClient->request('POST', $path, [
                'json' => $arguments,
                'headers' => [
                    'Authorization' => $bearerToken->asAuthorizationHeader()
                ],
                ...($requestOptions?->asArray() ?? [])
            ]);

            $statusCode = $response->getStatusCode();
            if ($statusCode !== 200) {
                throw $this->requestFailed($response, $statusCode, $path);
            }
            return $response->toArray();
        } catch (Throwable $exception) {
            if ($exception instanceof RequestException) {
                throw $exception;
            }
            throw new RequestException(
                sprintf('An error occurred while sending the request: %s', $exception->getMessage())
            );
        }
    }

    /**
     * The status is known before the body is read, so a body that is not JSON (a proxy in front of the device answers
     * in HTML) or that breaks halfway does not hide it. Nothing of such a body is kept.
     */
    private function requestFailed(ResponseInterface $response, int $statusCode, string $path): RequestException
    {
        try {
            $content = $response->toArray(false);
        } catch (DecodingExceptionInterface | TransportExceptionInterface) {
            $content = null;
        }
        return new RequestException(
            sprintf('Request failed with status code %d for path %s', $statusCode, $path),
            statusCode: $statusCode,
            content: $content,
            retryAfter: $this->retryAfter($response)
        );
    }

    /**
     * `Retry-After` is a number of seconds or a date (RFC 9110, 10.2.3). Any other value is ignored.
     */
    private function retryAfter(ResponseInterface $response): ?int
    {
        try {
            $value = trim($response->getHeaders(false)['retry-after'][0] ?? '');
        } catch (TransportExceptionInterface) {
            return null;
        }
        if (preg_match('/^\d{1,9}$/D', $value) === 1) {
            return (int) $value;
        }
        // The format has `GMT` as plain text, so without a time zone the date would be read in the one of this server.
        $date = DateTimeImmutable::createFromFormat(DATE_RFC7231, $value, new DateTimeZone('UTC'));
        return $date === false ? null : max(0, $date->getTimestamp() - time());
    }
}
