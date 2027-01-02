<?php

namespace LegitHealth\MedicalDevice;

use Exception;

final class RequestException extends Exception
{
    /** The device has no free slot for DICOM files now. It says nothing about the file. */
    public const string DICOM_BUSY = 'DICOM_BUSY';

    /**
     * @param int|null $statusCode null when the device did not answer
     * @param array|null $content the decoded JSON of the answer; null when it is not JSON, as the page of a proxy is
     * @param int|null $retryAfter the seconds to wait before the next try, from the `Retry-After` header
     */
    public function __construct(
        string $message,
        public readonly ?int $statusCode = null,
        public readonly ?array $content = null,
        public readonly ?int $retryAfter = null
    ) {
        parent::__construct($message);
    }

    /**
     * The device's machine code for a failed DICOM request, such as `DICOM_UNSUPPORTED_TRANSFER_SYNTAX`,
     * `DICOM_MIXED_PATIENT_OR_STUDY` or `DICOM_BUSY`; null for every other failure. The code alone does not say whose
     * fault it is: see `isDicomRefusal()` and `isDicomBusy()`.
     *
     * The device sends it as `{"detail": [{"type": "DICOM_...", "loc": [...], "msg": "..."}]}`, with a 413 for
     * `DICOM_TOO_LARGE`, a 503 for `DICOM_BUSY` and a 422 for the others. Only `type` is read. This is the only place
     * that reads that envelope.
     */
    public function getDicomErrorCode(): ?string
    {
        $detail = $this->content['detail'] ?? null;
        if (!\is_array($detail)) {
            return null;
        }
        foreach ($detail as $error) {
            $type = \is_array($error) ? ($error['type'] ?? null) : null;
            if (\is_string($type) && preg_match('/^DICOM_[A-Z0-9_]+$/D', $type) === 1) {
                return $type;
            }
        }
        return null;
    }

    /**
     * The device refused the DICOM files (422, or 413 for the size), so the same request fails again.
     */
    public function isDicomRefusal(): bool
    {
        return \in_array($this->statusCode, [413, 422], true) && $this->getDicomErrorCode() !== null;
    }

    /**
     * The device cannot take DICOM files now (503 with `DICOM_BUSY`). The same request can work after `$retryAfter`
     * seconds.
     */
    public function isDicomBusy(): bool
    {
        return $this->statusCode === 503 && $this->getDicomErrorCode() === self::DICOM_BUSY;
    }
}
