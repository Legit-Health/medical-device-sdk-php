<?php

namespace LegitHealth\MedicalDevice\Arguments;

use InvalidArgumentException;

readonly class DiagnosisSupportArguments implements MedicalDeviceArguments
{
    /**
     * @param string[] $medias the images in base64
     * @param string|null $contentType the MIME type of every image, sent as `contentAttachment.contentType`; null sends
     *                                 none. DICOM files need `MedicalDeviceArguments::CONTENT_TYPE_DICOM`.
     */
    public function __construct(
        public array $medias,
        public ?string $contentType = null
    ) {
        if (\count($medias) > 3) {
            throw new InvalidArgumentException('The maximum lenght of the medias array is 3');
        }
    }

    public function jsonSerialize(): mixed
    {
        $json = [
            "payload" => array_map(fn($attachment) => [
                "contentAttachment" => $this->contentType === null
                    ? ["data" => $attachment]
                    : ["contentType" => $this->contentType, "data" => $attachment]
            ], $this->medias)

        ];
        return $json;
    }
}
