<?php

namespace LegitHealth\MedicalDevice;

use Exception;

final class RequestException extends Exception
{
    public function __construct(
        string $message,
        public readonly ?int $statusCode = null,
        public readonly ?array $content = null
    ) {
        parent::__construct($message);
    }

    /**
     * The device's machine code when it refused a DICOM file, such as `DICOM_UNSUPPORTED_TRANSFER_SYNTAX` or
     * `DICOM_MIXED_PATIENT_OR_STUDY`; null for every other failure. A refusal is about the file, so the same request
     * fails again.
     *
     * The device sends it as `{"detail": [{"type": "DICOM_...", "loc": [...], "msg": "..."}]}`, with a 413 for
     * `DICOM_TOO_LARGE` and a 422 for the others. Only `type` is read. This is the only place that reads that envelope.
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
}
